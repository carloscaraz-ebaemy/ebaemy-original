<?php

namespace App\Jobs\Marketplace;

use App\Models\System\Client;
use App\Models\System\MarketplaceOrder;
use App\Models\System\TenantMarketplaceOrder;
use App\Services\Marketplace\MarketplaceNotifier;
use Hyn\Tenancy\Environment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * La tienda movió un pedido del marketplace (confirmó, preparó, envió,
 * entregó o anuló): se refleja en el subpedido (tenant_status, guía) para que
 * el comprador lo vea al instante y se le avisa.
 *
 * Lo dispara el modelo Tenant\Order al cambiar `status_order_id` en un
 * pedido con `external_order_ref` MP-*. Antes el comprador dependía de un
 * sync horario que solo conocía «entregado» y «anulado»: «Enviado» nunca se
 * mostraba.
 *
 * Corre en contexto system; entra a la tienda solo para leer la guía.
 */
class SyncMarketplaceSubOrderState implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $backoff = 30;

    public function __construct(
        public int $hostnameId,
        public int $tenantOrderId,
        public int $status,
        public string $source = 'tienda'
    ) {}

    public function handle(): void
    {
        $sub = TenantMarketplaceOrder::where('hostname_id', $this->hostnameId)
            ->where('tenant_order_id', $this->tenantOrderId)
            ->first();
        if (!$sub) {
            return;
        }
        $order = MarketplaceOrder::find($sub->marketplace_order_id);
        if (!$order) {
            return;
        }

        $previous = (int) ($sub->tenant_status ?? 0);
        if ($previous === $this->status) {
            return; // ya reflejado (p. ej. lo escribió el enlace de confirmación)
        }

        [$trackingCode, $trackingUrl] = $this->status === 4 ? $this->readTracking($sub) : [$sub->tracking_code, $sub->tracking_url];

        $update = [
            'tenant_status'    => $this->status,
            'tenant_status_at' => now(),
            'tracking_code'    => $trackingCode,
            'tracking_url'     => $trackingUrl,
        ];
        if ($this->status === 2 && !$sub->store_confirmed_at) {
            $update['store_confirmed_at'] = now();
        }
        // El `status` de la tabla puente solo cambia en los finales, como ya
        // hacía SyncTenantOrderStates: recomputeStatus() del padre depende de él.
        if ($this->status === 5 && $sub->status !== TenantMarketplaceOrder::STATUS_CANCELLED) {
            $update['status'] = TenantMarketplaceOrder::STATUS_CANCELLED;
        } elseif ($this->status === 6 && $sub->status !== TenantMarketplaceOrder::STATUS_DELIVERED) {
            $update['status'] = TenantMarketplaceOrder::STATUS_DELIVERED;
        }
        $sub->update($update);

        if (isset($update['status'])) {
            try { $order->refresh()->recomputeStatus(); } catch (\Throwable $_) {}
        }

        // Avisar al comprador solo si es un paso hacia adelante que le importa
        // (no por volver atrás ni por el 1 inicial) y si el pedido es reciente:
        // reflejar en diciembre una anulación de mayo no merece un WhatsApp.
        $reciente = $sub->created_at && $sub->created_at->gt(now()->subDays(30));
        if ($reciente && in_array($this->status, [2, 3, 4, 5, 6], true)) {
            try {
                app(MarketplaceNotifier::class)->buyerStatus($order, $sub->refresh(), $this->status, $trackingUrl, $trackingCode);
            } catch (\Throwable $e) {
                Log::warning('marketplace buyer status notify failed', ['sub' => $sub->id, 'error' => $e->getMessage()]);
            }
        }

        Log::info('marketplace sub-order state synced', [
            'order' => $order->order_number, 'sub' => $sub->id, 'from' => $previous, 'to' => $this->status, 'source' => $this->source,
        ]);
    }

    /** Guía y enlace público de seguimiento del envío vigente, leídos en la tienda. */
    private function readTracking(TenantMarketplaceOrder $sub): array
    {
        $client = Client::with('hostname.website')->where('hostname_id', $sub->hostname_id)->first();
        $website = $client->hostname->website ?? null;
        if (!$website) {
            return [null, null];
        }
        $tenancy = app(Environment::class);
        $prev = $tenancy->tenant();
        try {
            $tenancy->tenant($website);
            $ship = DB::connection('tenant')->table('shipping_requests')
                ->where('order_id', $this->tenantOrderId)
                ->orderByDesc('id')
                ->first(['shipment_code', 'tracking_code', 'status']);
            if (!$ship) {
                return [null, null];
            }
            $code = $ship->tracking_code ?: $ship->shipment_code;
            $url  = $ship->shipment_code
                ? 'https://' . $client->hostname->fqdn . '/envio/seguimiento?code=' . rawurlencode($ship->shipment_code)
                : null;
            return [$code ? mb_substr($code, 0, 60) : null, $url];
        } catch (\Throwable $e) {
            Log::info('marketplace readTracking failed', ['sub' => $sub->id, 'error' => $e->getMessage()]);
            return [null, null];
        } finally {
            $tenancy->tenant($prev);
        }
    }
}
