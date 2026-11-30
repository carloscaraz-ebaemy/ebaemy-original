<?php

namespace App\Models\Tenant;

/**
 * Aviso de venta (o anulación) recibido de una tienda hija.
 * Ver migración create_catalog_distribution_sales_table.
 */
class CatalogDistributionSale extends ModelTenant
{
    protected $table = 'catalog_distribution_sales';

    protected $fillable = [
        'target_id', 'uuid', 'hostname', 'direction', 'reference_type', 'reference_label', 'reference_date',
        'lines', 'status', 'message',
    ];

    protected $casts = [
        'lines'          => 'array',
        'reference_date' => 'date',
    ];

    public function target()
    {
        return $this->belongsTo(CatalogDistributionTarget::class, 'target_id');
    }
}
