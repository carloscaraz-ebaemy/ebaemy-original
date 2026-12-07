<?php

namespace App\Console\Commands;

use App\Jobs\Marketplace\SyncMarketplaceSubOrderState;
use App\Models\System\Client;
use App\Models\System\MarketplaceOrder;
use App\Models\System\MarketplaceOrderItem;
use App\Models\System\TenantMarketplaceOrder;
use App\Models\Tenant\Order as TenantOrder;
use App\Services\Marketplace\MarketplaceNotifier;
use App\Services\Marketplace\StoreContactResolver;
use App\Services\Tenant\OrderService;
use Hyn\Tenancy\Environment;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * SLA de atención de los pedidos del marketplace en la tienda (2026-12-06).
 *
 * Cada hora revisa los subpedidos que la tienda YA tiene (dispatched) y que
 * siguen en «Por confirmar» (status_order_id = 1 en su BD):
 *
 *   2 h   → primer recordatorio a la tienda (WhatsApp + correo, enlace de
 *           confirmación en un toque).
 *   24 h  → segundo recordatorio + alerta al SuperAdmin.
 *   72 h  → tercer recordatorio + aviso al comprador («la tienda no
 *           respondió; en 7 días se anula solo»).
 *   7 d   → se anula en la tienda (vuelve el stock comprometido), el
 *           subpedido queda cancelled, el listing relee el stock y se avisa
 *           a tienda y comprador.
 *
 * Si la tienda ya lo movió (confirmó, preparó, envió, entregó o anuló), se
 * refleja en el subpedido y no se le insiste. Plazos en config/marketplace.php.
 *
 * Sustituye a marketplace:remind-pending-tenant-orders (que nunca llegó a
 * enviar nada: mismos canales rotos y sin vencimiento).
 */
class MarketplaceOrderSla extends Command
{
    protected $signature = 'marketplace:order-sla
                            {--dry-run : Solo lista lo que haría}
                            {--limit=100 : Máximo de subpedidos por corrida}';

    protected $description = 'Recordatorios, alerta, aviso al comprador y vencimiento (7 días) de pedidos del marketplace sin atender';

    private MarketplaceNotifier $notifier;
    private StoreContactResolver $contacts;

    public function handle(MarketplaceNotifier $notifier, StoreContactResolver $contacts): int
    {
        $this->notifier = $notifier;
        $this->contacts = $contacts;
        $dry   = (bool) $this->option('dry-run');
        $limit = max(1, (int) $this->option('limit'));
        $sla   = config('marketplace.sla');

        $first = $sla['store_first_reminder_hours'] ?? 2;
        $candidates = TenantMarketplaceOrder::query()
            ->where('status', TenantMarketplaceOrder::STATUS_DISPATCHED)
            ->whereNotNull('tenant_order_id')
            ->whereNull('expired_at')
            ->where(function ($q) {
                $q->whereNull('tenant_status')->orWhere('tenant_status', 1);
            })
            ->where('created_at', '<=', now()->subHours($first))
            ->orderBy('created_at')
            ->limit($limit)
            ->get();

        if ($candidates->isEmpty()) {
            $this->info('Sin pedidos del marketplace esperando confirmación de la tienda.');
            return 0;
        }

        $this->info(($dry ? '[DRY-RUN] ' : '') . "Revisando {$candidates->count()} subpedido(s)");
        $acciones = 0;

        foreach ($candidates as $sub) {
            $order  = MarketplaceOrder::find($sub->marketplace_order_id);
            $client = Client::with('hostname.website')->where('hostname_id', $sub->hostname_id)->first();
            if (!$order || !$client || !$client->hostname || !$client->hostname->website) {
                continue;
            }

            $estado = $this->tenantStatus($client, $sub);
            $horas  = (int) $sub->created_at->diffInHours(now());
            $linea  = sprintf('  • %s → %s · %s · %d h', $order->order_number, $sub->tenant_fqdn, 'estado tienda=' . ($estado ?? 'sin pedido'), $horas);

            // La tienda ya lo movió: se refleja y no se insiste.
            if ($estado !== null && $estado !== 1) {
                $this->line($linea . ' · ya atendido, se refleja');
                if (!$dry) {
                    SyncMarketplaceSubOrderState::dispatch($sub->hostname_id, (int) $sub->tenant_order_id, $estado, 'sla')->onQueue('default');
                }
                continue;
            }
            if ($estado === null) {
                $this->line($linea . ' · el pedido no existe en la tienda, se omite');
                continue;
            }

            // ── 7 días: vencimiento ──────────────────────────────────────
            // No se anula un pedido que la tienda nunca pudo ver: hasta
            // 2026-12-07 el correo (SMTP caído) y el WhatsApp de plataforma
            // (sin conectar) fallaban, y se anularon pedidos reales sin que
            // ninguna tienda se enterara. Sin un aviso ENTREGADO, se sigue
            // recordando (abajo) y el SuperAdmin ya recibió su alerta.
            $tiendaAvisada = \App\Models\System\MarketplaceNotification::where('tenant_marketplace_order_id', $sub->id)
                ->where('audience', \App\Models\System\MarketplaceNotification::AUDIENCE_STORE)
                ->where('status', 'sent')
                ->exists();
            if ($horas >= ($sla['expire_hours'] ?? 168) && !$tiendaAvisada) {
                $this->line($linea . ' · NO se anula: a la tienda nunca le llegó un aviso');
            } elseif ($horas >= ($sla['expire_hours'] ?? 168)) {
                $this->line($linea . ' · VENCE: se anula y vuelve el stock');
                if (!$dry) {
                    $this->expire($order, $sub, $client);
                    $acciones++;
                }
                continue;
            }

            $contact = null;
            $recordatorio = (int) ($sub->reminder_count ?? 0);

            // ── 72 h: aviso al comprador + 3er recordatorio ───────────────
            if ($horas >= ($sla['buyer_hours'] ?? 72) && !$sub->buyer_alerted_at) {
                $this->line($linea . ' · 72 h: aviso al comprador y a la tienda');
                if (!$dry) {
                    $contact = $contact ?: $this->contacts->resolve($client);
                    $this->notifier->buyerStoreSilent($order, $sub);
                    $this->notifier->storeReminder($order, $sub, $contact, $recordatorio + 1, $horas);
                    $sub->update(['buyer_alerted_at' => now(), 'reminder_sent_at' => now(), 'reminder_count' => $recordatorio + 1]);
                    $acciones++;
                }
                continue;
            }

            // ── 24 h: alerta al SuperAdmin + 2.º recordatorio ─────────────
            if ($horas >= ($sla['admin_hours'] ?? 24) && !$sub->admin_alerted_at) {
                $this->line($linea . ' · 24 h: alerta al SuperAdmin y recordatorio a la tienda');
                if (!$dry) {
                    $contact = $contact ?: $this->contacts->resolve($client);
                    $this->notifier->storeReminder($order, $sub, $contact, $recordatorio + 1, $horas);
                    $this->notifier->adminAlert(
                        'sla_admin',
                        "Pedido {$order->order_number} sin atender en {$sub->tenant_fqdn}",
                        [
                            "Lleva {$horas} horas en «Por confirmar». S/ " . number_format((float) $sub->subtotal, 2) . " · {$order->customer_name} · {$order->customer_phone}.",
                            'Tienda: ' . ($contact['phone'] ? '📱 ' . $contact['phone'] : 'sin WhatsApp') . ' · ' . ($contact['email'] ?: 'sin correo') . '.',
                            'A las 72 h se avisa al comprador; a los 7 días se anula solo.',
                        ],
                        $order,
                        $sub
                    );
                    $sub->update(['admin_alerted_at' => now(), 'reminder_sent_at' => now(), 'reminder_count' => $recordatorio + 1]);
                    $acciones++;
                }
                continue;
            }

            // ── 2 h: primer recordatorio ──────────────────────────────────
            if ($recordatorio === 0 && $horas >= $first) {
                $this->line($linea . ' · 2 h: primer recordatorio a la tienda');
                if (!$dry) {
                    $contact = $this->contacts->resolve($client);
                    $this->notifier->storeReminder($order, $sub, $contact, 1, $horas);
                    $sub->update(['reminder_sent_at' => now(), 'reminder_count' => 1]);
                    $acciones++;
                }
                continue;
            }

            $this->line($linea . ' · en plazo, sin acción');
        }

        $this->newLine();
        $this->info("Acciones: {$acciones}");
        return 0;
    }

    /** status_order_id actual en la tienda; null si el pedido no existe allí. */
    private function tenantStatus(Client $client, TenantMarketplaceOrder $sub): ?int
    {
        $v = $this->inTenant($client, fn () => DB::connection('tenant')->table('orders')->where('id', $sub->tenant_order_id)->value('status_order_id'));
        return $v === null ? null : (int) $v;
    }

    private function expire(MarketplaceOrder $order, TenantMarketplaceOrder $sub, Client $client): void
    {
        $ok = $this->inTenant($client, function () use ($sub) {
            $o = TenantOrder::find($sub->tenant_order_id);
            if (!$o) return false;
            if ((int) $o->status_order_id !== 1) return false;
            app(OrderService::class)->cancelEcommerceOrder($o, 'Vencido: 7 días sin confirmar (SLA del marketplace)');
            return true;
        });

        if ($ok !== true) {
            Log::warning('marketplace SLA: no se pudo anular en la tienda', ['sub' => $sub->id, 'order' => $order->order_number]);
            return;
        }

        $sub->update([
            'status'           => TenantMarketplaceOrder::STATUS_CANCELLED,
            'tenant_status'    => 5,
            'tenant_status_at' => now(),
            'expired_at'       => now(),
        ]);
        try { $order->refresh()->recomputeStatus(); } catch (\Throwable $_) {}

        // El listing relee el stock de la tienda en el acto.
        try {
            $sync = app(\App\Services\System\MarketplaceListingSyncService::class);
            MarketplaceOrderItem::where('marketplace_order_id', $order->id)
                ->where('hostname_id', $sub->hostname_id)
                ->whereNotNull('remote_item_id')->pluck('remote_item_id')->unique()
                ->each(fn ($id) => $sync->syncItem((int) $sub->hostname_id, (int) $id));
        } catch (\Throwable $e) {
            Log::info('marketplace SLA: listing refresh failed', ['error' => $e->getMessage()]);
        }

        $contact = $this->contacts->resolve($client);
        $this->notifier->storeExpired($order, $sub, $contact);
        // Al comprador solo si el pedido es reciente: los zombis de hace
        // meses se limpian en silencio.
        if ($sub->created_at && $sub->created_at->gt(now()->subDays(30))) {
            $this->notifier->buyerExpired($order, $sub);
        }

        Log::info('marketplace SLA: pedido vencido y anulado', ['order' => $order->order_number, 'sub' => $sub->id, 'tenant' => $sub->tenant_fqdn]);
    }

    private function inTenant(Client $client, callable $fn)
    {
        $tenancy = app(Environment::class);
        $prev = $tenancy->tenant();
        try {
            $tenancy->tenant($client->hostname->website);
            return $fn();
        } catch (\Throwable $e) {
            Log::warning('marketplace SLA: tenant op failed', ['client' => $client->id, 'error' => $e->getMessage()]);
            return null;
        } finally {
            $tenancy->tenant($prev);
        }
    }
}
