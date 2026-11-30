<?php

namespace App\Models\Tenant;

/**
 * Estado del último envío de un producto a un destino (una fila por par).
 */
class CatalogDistributionLog extends ModelTenant
{
    protected $table = 'catalog_distribution_logs';

    protected $fillable = [
        'target_id', 'item_id', 'status', 'action', 'http_status', 'message', 'attempts', 'sent_at',
    ];

    protected $casts = [
        'sent_at' => 'datetime',
    ];

    public function target()
    {
        return $this->belongsTo(CatalogDistributionTarget::class, 'target_id');
    }

    public function item()
    {
        return $this->belongsTo(Item::class, 'item_id')->withoutGlobalScopes();
    }

    /** Marca (o crea) el par como pendiente de envío. */
    public static function markPending(int $targetId, int $itemId, string $action = 'upsert'): self
    {
        $log = static::firstOrNew(['target_id' => $targetId, 'item_id' => $itemId]);
        $log->status = 'pending';
        $log->action = $action;
        $log->save();
        return $log;
    }
}
