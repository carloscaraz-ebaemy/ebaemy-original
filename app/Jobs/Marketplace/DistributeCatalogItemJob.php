<?php

namespace App\Jobs\Marketplace;

use App\Models\Tenant\CatalogDistributionLog;
use App\Models\Tenant\CatalogDistributionTarget;
use App\Models\Tenant\Item;
use App\Services\Tenant\CatalogDistributionService;
use Hyn\Tenancy\Environment;
use Hyn\Tenancy\Models\Website;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Envía un producto (o su baja) a una tienda hija. Se encola desde
 * CatalogDistributionObserver y desde el comando catalog:distribute.
 */
class DistributeCatalogItemJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;
    public array $backoff = [30, 120, 600, 1800, 3600];

    public function __construct(
        public string $tenantUuid,
        public int $targetId,
        public int $itemId,
        public bool $deleted = false,
    ) {}

    public function handle(): void
    {
        $website = Website::where('uuid', $this->tenantUuid)->first();
        if (!$website) {
            return;
        }
        app(Environment::class)->tenant($website);

        $target = CatalogDistributionTarget::find($this->targetId);
        if (!$target || !$target->is_active) {
            return;
        }

        $svc = new CatalogDistributionService();

        if ($this->deleted) {
            $svc->sendDelete($target, $this->itemId);
            return;
        }

        $item = Item::withoutGlobalScopes()->find($this->itemId);
        if (!$item) {
            $svc->sendDelete($target, $this->itemId);
            return;
        }
        if ($target->only_store_items && !$item->apply_store) {
            // No va a la tienda hija: si antes se envió, darlo de baja allá.
            $prev = CatalogDistributionLog::where('target_id', $target->id)->where('item_id', $item->id)->first();
            if ($prev && $prev->status === 'sent' && $prev->action === 'upsert') {
                $svc->sendDelete($target, $item->id);
            }
            return;
        }

        $log = $svc->sendItem($target, $item);
        if ($log->status === 'error') {
            // 401/404/422 → configuración o datos: no reintentar; el resto sí.
            if (in_array((int) $log->http_status, [401, 404, 422], true)) {
                return;
            }
            throw new \RuntimeException($log->message ?: 'Error al enviar el producto');
        }
    }

    public function failed(\Throwable $e): void
    {
        try {
            $website = Website::where('uuid', $this->tenantUuid)->first();
            if (!$website) {
                return;
            }
            app(Environment::class)->tenant($website);
            $log = CatalogDistributionLog::firstOrNew(['target_id' => $this->targetId, 'item_id' => $this->itemId]);
            $log->status = 'error';
            $log->message = mb_substr('Agotados los reintentos: ' . $e->getMessage(), 0, 1000);
            $log->save();
        } catch (\Throwable $ignored) {
        }
    }
}
