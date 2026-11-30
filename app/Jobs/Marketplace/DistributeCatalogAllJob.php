<?php

namespace App\Jobs\Marketplace;

use App\Models\Tenant\CatalogDistributionLog;
use App\Models\Tenant\CatalogDistributionTarget;
use App\Models\Tenant\Item;
use Hyn\Tenancy\Environment;
use Hyn\Tenancy\Models\Website;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * «Enviar todo» / «Reintentar errores»: pone en cola, producto por producto,
 * el catálogo activo hacia un destino. Corre en segundo plano para que el
 * botón responda al instante aunque el catálogo sea grande.
 */
class DistributeCatalogAllJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 900;

    public function __construct(public string $tenantUuid, public int $targetId, public bool $onlyErrors = false) {}

    public function handle(): void
    {
        $website = Website::where('uuid', $this->tenantUuid)->first();
        if (!$website) {
            return;
        }
        app(Environment::class)->tenant($website);

        $t = CatalogDistributionTarget::find($this->targetId);
        if (!$t || !$t->is_active) {
            return;
        }

        $q = Item::withoutGlobalScopes()->where('active', true)->orderBy('id');
        if ($t->only_store_items) {
            $q->where('apply_store', true);
        }
        if ($this->onlyErrors) {
            $q->whereIn('id', CatalogDistributionLog::where('target_id', $t->id)->where('status', 'error')->pluck('item_id'));
        }

        $q->chunkById(300, function ($items) use ($t) {
            foreach ($items as $item) {
                $log = CatalogDistributionLog::firstOrNew(['target_id' => $t->id, 'item_id' => $item->id]);
                if ($log->exists && $log->status === 'pending' && $log->updated_at && $log->updated_at->gt(now()->subMinutes(10))) {
                    continue; // ya está en cola (doble clic en «Enviar todo»)
                }
                $log->status = 'pending';
                $log->action = 'upsert';
                $log->save();
                DistributeCatalogItemJob::dispatch($this->tenantUuid, (int) $t->id, (int) $item->id, false);
            }
        });
    }
}
