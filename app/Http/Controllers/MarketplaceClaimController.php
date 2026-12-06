<?php

namespace App\Http\Controllers;

use App\Models\System\Client;
use App\Models\System\MarketplaceClaim;
use App\Models\System\MarketplaceOrder;
use App\Models\System\TenantMarketplaceOrder;
use App\Services\Marketplace\MarketplaceNotifier;
use App\Services\Marketplace\StoreContactResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * «Tuve un problema» con un pedido del marketplace, desde ebaemy.com.
 *
 * Antes la página legal remitía al Libro de Reclamaciones de cada tienda; el
 * comprador tenía que saber cuál era y no quedaba nada registrado en la
 * plataforma. Ahora: formulario con el número MP (mismo acceso que la
 * confirmación: sesión, token o dueño), registro central, aviso a la tienda
 * por WhatsApp y correo, alerta al SuperAdmin y acuse al comprador.
 */
class MarketplaceClaimController extends Controller
{
    public function create(string $number, Request $request)
    {
        $order = $this->authorizedOrder($number, $request);
        $packages = $order->tenantOrders;

        return view('marketplace.claim', [
            'order'    => $order,
            'packages' => $packages,
            'types'    => MarketplaceClaim::TYPES,
            'token'    => $request->query('t'),
            'done'     => session('mp_claim_done'),
        ]);
    }

    public function store(string $number, Request $request, MarketplaceNotifier $notifier, StoreContactResolver $contacts)
    {
        $order = $this->authorizedOrder($number, $request);

        $data = $request->validate([
            'type'        => 'required|in:return,claim,other',
            'sub_id'      => 'nullable|integer',
            'description' => 'required|string|min:10|max:2000',
            'phone'       => 'nullable|string|max:30',
            'email'       => 'nullable|email|max:190',
        ]);

        $sub = null;
        if (!empty($data['sub_id'])) {
            $sub = TenantMarketplaceOrder::where('marketplace_order_id', $order->id)->where('id', (int) $data['sub_id'])->first();
        }
        if (!$sub && $order->tenantOrders->count() === 1) {
            $sub = $order->tenantOrders->first();
        }

        // Un reporte por pedido y paquete cada 24 h: evita el doble clic y el spam.
        $reciente = MarketplaceClaim::where('marketplace_order_id', $order->id)
            ->where('tenant_marketplace_order_id', $sub?->id)
            ->where('created_at', '>=', now()->subDay())->exists();
        if ($reciente) {
            return redirect()->route('marketplace.order.claim', ['number' => $number, 't' => $request->input('t')])
                ->with('mp_claim_done', 'Ya recibimos tu reporte de hoy para este pedido. La tienda y ebaemy están avisados.');
        }

        $claim = MarketplaceClaim::create([
            'marketplace_order_id'        => $order->id,
            'tenant_marketplace_order_id' => $sub?->id,
            'hostname_id'                 => $sub?->hostname_id,
            'type'                        => $data['type'],
            'description'                 => trim($data['description']),
            'contact_phone'               => $data['phone'] ?: $order->customer_phone,
            'contact_email'               => $data['email'] ?: $order->customer_email,
            'ip'                          => $request->ip(),
        ]);

        $storeContact = null;
        if ($sub) {
            $client = Client::with('hostname.website')->where('hostname_id', $sub->hostname_id)->first();
            if ($client) {
                $storeContact = $contacts->resolve($client);
            }
        }
        $notifier->claimToStore($claim, $order, $sub, $storeContact);
        $notifier->claimToBuyer($claim, $order);
        $notifier->adminAlert(
            'claim',
            ($claim->type === 'return' ? 'Devolución' : ($claim->type === 'claim' ? 'Reclamo' : 'Consulta')) . " en pedido {$order->order_number}",
            [
                ($sub ? "Tienda: {$sub->tenant_fqdn}. " : '') . "Comprador: {$order->customer_name} · {$claim->contact_phone}.",
                mb_substr($claim->description, 0, 300),
            ],
            $order,
            $sub
        );

        return redirect()->route('marketplace.order.claim', ['number' => $number, 't' => $request->input('t')])
            ->with('mp_claim_done', 'Recibimos tu reporte. La tienda y ebaemy ya están avisados; te responderán por WhatsApp o correo.');
    }

    /** Mismo criterio de acceso que la confirmación del pedido. */
    private function authorizedOrder(string $number, Request $request): MarketplaceOrder
    {
        $order = MarketplaceOrder::with('tenantOrders')->where('order_number', $number)->firstOrFail();

        $allowed = collect(session('mp_orders_placed', []))->contains($number)
            || Auth::guard('admin')->check()
            || ($order->marketplace_user_id && Auth::guard('marketplace')->id() === $order->marketplace_user_id)
            || $order->acceptsToken($request->input('t'));

        if (!$allowed) {
            abort(403);
        }
        return $order;
    }
}
