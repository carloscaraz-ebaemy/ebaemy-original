<?php

namespace App\Observers;

use App\Jobs\Marketplace\DistributeCatalogItemJob;
use App\Models\Tenant\CatalogDistributionLog;
use App\Models\Tenant\CatalogDistributionTarget;
use App\Models\Tenant\Item;
use App\Models\Tenant\ItemImage;
use App\Models\Tenant\ItemVariant;
use Hyn\Tenancy\Environment;
use Illuminate\Support\Facades\Log;

/**
 * Cuando esta tienda guarda un producto (o una variante o una imagen suya),
 * lo encola para enviarlo a cada tienda hija activa (Distribuir catálogo).
 *
 * Nunca rompe el guardado: cualquier fallo solo se registra.
 */
class CatalogDistributionObserver
{
    /** Interruptor global (ej. importaciones masivas): se apaga y se reenvía con el comando. */
    public static bool $enabled = true;

    public static function mute(callable $fn)
    {
        $prev = self::$enabled;
        self::$enabled = false;
        try {
            return $fn();
        } finally {
            self::$enabled = $prev;
        }
    }

    // ── Item ──
    public function saved(Item $item): void
    {
        $this->enqueue((int) $item->id, false);
    }

    public function deleted(Item $item): void
    {
        $this->enqueue((int) $item->id, true);
    }

    // ── Variantes e imágenes: reenvían el producto padre ──
    public function variantSaved(ItemVariant $v): void
    {
        $this->enqueue((int) $v->item_id, false);
    }

    public function variantDeleted(ItemVariant $v): void
    {
        $this->enqueue((int) $v->item_id, false);
    }

    public function imageSaved(ItemImage $img): void
    {
        $this->enqueue((int) $img->item_id, false);
    }

    public function imageDeleted(ItemImage $img): void
    {
        $this->enqueue((int) $img->item_id, false);
    }

    protected function enqueue(int $itemId, bool $deleted): void
    {
        if (!self::$enabled || $itemId <= 0) {
            return;
        }
        try {
            $targets = CatalogDistributionTarget::active()->get();
        } catch (\Throwable $e) {
            return; // tenant sin la tabla todavía
        }
        if ($targets->isEmpty()) {
            return;
        }
        $uuid = optional(app(Environment::class)->tenant())->uuid;
        if (!$uuid) {
            return;
        }
        foreach ($targets as $t) {
            try {
                CatalogDistributionLog::markPending($t->id, $itemId, $deleted ? 'delete' : 'upsert');
                // Pequeña espera: agrupa los varios saves de una misma edición (ítem + variantes + fotos).
                DistributeCatalogItemJob::dispatch($uuid, (int) $t->id, $itemId, $deleted)->delay(now()->addSeconds(8));
            } catch (\Throwable $e) {
                Log::warning('CatalogDistributionObserver: no se pudo encolar', ['item_id' => $itemId, 'target' => $t->id, 'error' => $e->getMessage()]);
            }
        }
    }
}
