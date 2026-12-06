<?php

namespace App\Http\Controllers;

use App\Jobs\Marketplace\SyncMarketplaceSubOrderState;
use App\Models\System\Client;
use App\Models\System\MarketplaceOrder;
use App\Models\System\MarketplaceOrderItem;
use App\Models\System\TenantMarketplaceOrder;
use App\Models\Tenant\Order as TenantOrder;
use App\Services\Tenant\OrderService;
use Hyn\Tenancy\Environment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * «Confirmar pedido» / «No tengo stock» en un toque, desde el WhatsApp que
 * recibe la tienda. Sin entrar al panel: el enlace lleva un token de 40
 * caracteres propio del subpedido.
 *
 * Confirmar = el pedido pasa a «Verificado» (status 2) en la tienda, el
 * comprador recibe el aviso y el reloj del SLA se detiene.
 * No tengo stock = se anula en la tienda (OrderService::cancelEcommerceOrder,
 * que devuelve el stock comprometido), el subpedido queda `cancelled` y el
 * comprador recibe el aviso.
 */
class MarketplaceStoreConfirmController extends Controller
{
    public function show(int $sub, string $token)
    {
        [$sub, $order, $items, $client] = $this->resolve($sub, $token);
        $estado = $this->tenantStatus($client, $sub);

        return view('marketplace.store_confirm', [
            'sub'     => $sub,
            'order'   => $order,
            'items'   => $items,
            'client'  => $client,
            'estado'  => $estado,
            'token'   => $token,
            'done'    => session('mp_store_done'),
        ]);
    }

    public function confirm(Request $request, int $sub, string $token)
    {
        [$sub, $order, $items, $client] = $this->resolve($sub, $token);
        $estado = $this->tenantStatus($client, $sub);
        if ($estado !== 1) {
            return $this->back($sub, $token, $estado === null ? 'No encontramos el pedido en la tienda.' : 'Este pedido ya fue atendido.');
        }

        $ok = $this->inTenant($client, function () use ($sub) {
            $o = TenantOrder::find($sub->tenant_order_id);
            if (!$o || (int) $o->status_order_id !== 1) {
                return false;
            }
            $o->status_order_id = 2;
            $o->save(); // el hook del modelo sincroniza el subpedido y avisa al comprador
            return true;
        });

        if ($ok) {
            // Por si el hook no corrió (modelo guardado sin evento), se asegura.
            SyncMarketplaceSubOrderState::dispatch($sub->hostname_id, (int) $sub->tenant_order_id, 2, 'enlace')->onQueue('default');
            TenantMarketplaceOrder::where('id', $sub->id)->whereNull('store_confirmed_at')->update(['store_confirmed_at' => now()]);
        }

        return $this->back($sub, $token, $ok ? 'confirmado' : 'No se pudo confirmar. Inténtalo desde tu panel.');
    }

    public function reject(Request $request, int $sub, string $token)
    {
        [$sub, $order, $items, $client] = $this->resolve($sub, $token);
        $estado = $this->tenantStatus($client, $sub);
        if ($estado !== 1) {
            return $this->back($sub, $token, $estado === null ? 'No encontramos el pedido en la tienda.' : 'Este pedido ya fue atendido.');
        }

        $ok = $this->inTenant($client, function () use ($sub) {
            $o = TenantOrder::find($sub->tenant_order_id);
            if (!$o || (int) $o->status_order_id !== 1) {
                return false;
            }
            app(OrderService::class)->cancelEcommerceOrder($o, 'La tienda indicó que no tiene stock (enlace de confirmación)');
            return true;
        });

        if ($ok) {
            SyncMarketplaceSubOrderState::dispatch($sub->hostname_id, (int) $sub->tenant_order_id, 5, 'enlace')->onQueue('default');
            $this->refreshListings($order, $sub);
        }

        return $this->back($sub, $token, $ok ? 'anulado' : 'No se pudo anular. Inténtalo desde tu panel.');
    }

    // ── internos ───────────────────────────────────────────────────────────

    private function resolve(int $subId, string $token): array
    {
        $sub = TenantMarketplaceOrder::find($subId);
        if (!$sub || empty($sub->confirm_token) || !hash_equals((string) $sub->confirm_token, $token)) {
            abort(404);
        }
        $order  = MarketplaceOrder::findOrFail($sub->marketplace_order_id);
        $items  = MarketplaceOrderItem::where('marketplace_order_id', $order->id)->where('hostname_id', $sub->hostname_id)->get();
        $client = Client::with('hostname.website')->where('hostname_id', $sub->hostname_id)->first();
        if (!$client || !$client->hostname || !$client->hostname->website) {
            abort(404);
        }
        return [$sub, $order, $items, $client];
    }

    /** status_order_id actual en la tienda; null si el pedido no existe allí. */
    private function tenantStatus(Client $client, TenantMarketplaceOrder $sub): ?int
    {
        if (!$sub->tenant_order_id) {
            return null;
        }
        $v = $this->inTenant($client, fn () => DB::connection('tenant')->table('orders')->where('id', $sub->tenant_order_id)->value('status_order_id'));
        return $v === null ? null : (int) $v;
    }

    private function inTenant(Client $client, callable $fn)
    {
        $tenancy = app(Environment::class);
        $prev = $tenancy->tenant();
        try {
            $tenancy->tenant($client->hostname->website);
            return $fn();
        } catch (\Throwable $e) {
            Log::warning('store confirm: tenant op failed', ['client' => $client->id, 'error' => $e->getMessage()]);
            return null;
        } finally {
            $tenancy->tenant($prev);
        }
    }

    /** El listing del marketplace vuelve a leer el stock de la tienda en el acto. */
    private function refreshListings(MarketplaceOrder $order, TenantMarketplaceOrder $sub): void
    {
        try {
            $sync = app(\App\Services\System\MarketplaceListingSyncService::class);
            MarketplaceOrderItem::where('marketplace_order_id', $order->id)
                ->where('hostname_id', $sub->hostname_id)
                ->whereNotNull('remote_item_id')
                ->pluck('remote_item_id')->unique()
                ->each(fn ($id) => $sync->syncItem((int) $sub->hostname_id, (int) $id));
        } catch (\Throwable $e) {
            Log::info('store confirm: listing refresh failed', ['error' => $e->getMessage()]);
        }
    }

    private function back(TenantMarketplaceOrder $sub, string $token, string $msg)
    {
        return redirect()->route('marketplace.store.confirm', ['sub' => $sub->id, 'token' => $token])
            ->with('mp_store_done', $msg);
    }
}
