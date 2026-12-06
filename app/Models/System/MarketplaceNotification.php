<?php

namespace App\Models\System;

use Hyn\Tenancy\Traits\UsesSystemConnection;
use Illuminate\Database\Eloquent\Model;

/**
 * Registro de cada aviso del marketplace (tienda, comprador, SuperAdmin) con
 * su resultado. Lo escribe SendMarketplaceNotification; lo leen Salud de
 * tiendas y el detalle del pedido multi-tienda.
 */
class MarketplaceNotification extends Model
{
    use UsesSystemConnection;

    protected $table = 'marketplace_notifications';

    protected $fillable = [
        'marketplace_order_id',
        'tenant_marketplace_order_id',
        'audience',
        'kind',
        'channel',
        'recipient',
        'status',
        'error',
        'sent_at',
    ];

    protected $casts = [
        'sent_at' => 'datetime',
    ];

    public const AUDIENCE_STORE = 'store';
    public const AUDIENCE_BUYER = 'buyer';
    public const AUDIENCE_ADMIN = 'admin';

    public function marketplaceOrder()
    {
        return $this->belongsTo(MarketplaceOrder::class, 'marketplace_order_id');
    }
}
