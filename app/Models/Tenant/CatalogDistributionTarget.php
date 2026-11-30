<?php

namespace App\Models\Tenant;

/**
 * Tienda «hija» a la que esta tienda reparte su catálogo.
 * Ver migración create_catalog_distribution_tables.
 */
class CatalogDistributionTarget extends ModelTenant
{
    protected $table = 'catalog_distribution_targets';

    protected $fillable = [
        'name', 'url', 'token', 'ip_override', 'is_active', 'send_stock', 'send_price', 'only_store_items',
        'last_sent_at', 'last_ok_at', 'last_error', 'sent_count', 'stock_reserve',
    ];

    protected $casts = [
        'is_active'        => 'boolean',
        'send_stock'       => 'boolean',
        'send_price'       => 'boolean',
        'only_store_items' => 'boolean',
        'last_sent_at'     => 'datetime',
        'last_ok_at'       => 'datetime',
        'stock_reserve'    => 'float',
    ];

    protected $hidden = ['token'];

    public function scopeActive($q)
    {
        return $q->where('is_active', true);
    }

    public function logs()
    {
        return $this->hasMany(CatalogDistributionLog::class, 'target_id');
    }

    /** URL base normalizada (sin barra final). */
    public function baseUrl(): string
    {
        return rtrim(trim((string) $this->url), '/');
    }
}
