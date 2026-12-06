<?php

namespace App\Models\System;

use Hyn\Tenancy\Traits\UsesSystemConnection;
use Illuminate\Database\Eloquent\Model;

class MarketplaceClaim extends Model
{
    use UsesSystemConnection;

    protected $table = 'marketplace_claims';

    protected $fillable = [
        'marketplace_order_id', 'tenant_marketplace_order_id', 'hostname_id',
        'type', 'description', 'contact_phone', 'contact_email',
        'status', 'admin_notes', 'answered_at', 'ip',
    ];

    protected $casts = ['answered_at' => 'datetime'];

    public const TYPES = [
        'return' => 'Cambio o devolución (7 días por falla, daño o error)',
        'claim'  => 'Reclamo: no llegó, llegó mal, no responden',
        'other'  => 'Otra consulta sobre el pedido',
    ];

    public function order()
    {
        return $this->belongsTo(MarketplaceOrder::class, 'marketplace_order_id');
    }

    public function sub()
    {
        return $this->belongsTo(TenantMarketplaceOrder::class, 'tenant_marketplace_order_id');
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? $this->type;
    }
}
