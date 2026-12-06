<?php

namespace App\Models\System;

use Hyn\Tenancy\Traits\UsesSystemConnection;
use Illuminate\Database\Eloquent\Model;

/**
 * Subpedido por tienda dentro de un MarketplaceOrder padre. Cada tenant que
 * vendió en la compra recibe uno de estos. `tenant_order_id` apunta al Order
 * real creado dentro de la BD del tenant cuando el dispatch fue exitoso.
 */
class TenantMarketplaceOrder extends Model
{
    use UsesSystemConnection;

    protected $table = 'tenant_marketplace_orders';

    protected $fillable = [
        'marketplace_order_id',
        'hostname_id',
        'tenant_fqdn',
        'client_id',
        'subtotal',
        'coupon_code',
        'discount_amount',
        'platform_coupon_code',
        'platform_discount_amount',
        'platform_coupon_assignment_id',
        'item_count',
        // Entrega de ESTE paquete (2026-12-05).
        'shipping_mode',
        'shipping_agency',
        'agency_office_id',
        'agency_office_name',
        'agency_office_address',
        'tenant_order_id',
        'tenant_order_external_id',
        'status',
        'sync_error',
        'retry_count',
        'dispatched_at',
        'reminder_sent_at',
        'reminder_count',
        // Fase 1 (2026-12-06): enlace de confirmación, estado real en la
        // tienda, guía, y marcas del SLA.
        'confirm_token',
        'tenant_status',
        'tenant_status_at',
        'tracking_code',
        'tracking_url',
        'store_confirmed_at',
        'admin_alerted_at',
        'buyer_alerted_at',
        'expired_at',
    ];

    protected $casts = [
        'subtotal'                 => 'float',
        'discount_amount'          => 'float',
        'platform_discount_amount' => 'float',
        'item_count'               => 'integer',
        'retry_count'              => 'integer',
        'dispatched_at'            => 'datetime',
        'reminder_sent_at'         => 'datetime',
        'reminder_count'           => 'integer',
        'tenant_status'            => 'integer',
        'tenant_status_at'         => 'datetime',
        'store_confirmed_at'       => 'datetime',
        'admin_alerted_at'         => 'datetime',
        'buyer_alerted_at'         => 'datetime',
        'expired_at'               => 'datetime',
    ];

    /**
     * Qué ve el comprador de ESTE paquete. El `status` de la tabla dice si el
     * pedido llegó a la tienda (pending/dispatched/failed); `tenant_status`
     * dice qué hizo la tienda con él (status_order_id espejo). Manda el
     * segundo cuando existe.
     *
     * @return array{0: string, 1: string} [texto, clase css]
     */
    public function buyerStatusLabel(): array
    {
        if ($this->status === self::STATUS_CANCELLED || (int) $this->tenant_status === 5) {
            return [$this->expired_at ? 'Anulado: la tienda no lo confirmó a tiempo' : 'Cancelado por la tienda', 'is-bad'];
        }
        if ($this->status === self::STATUS_DELIVERED || (int) $this->tenant_status === 6) {
            return ['Entregado', 'is-ok'];
        }
        return match ((int) $this->tenant_status) {
            2 => ['Confirmado por la tienda', 'is-ok'],
            3 => ['La tienda está preparando tu pedido', 'is-ok'],
            4 => ['Enviado' . ($this->tracking_code ? ' · guía ' . $this->tracking_code : ''), 'is-ok'],
            default => match ($this->status) {
                self::STATUS_PENDING    => ['Avisando a la tienda…', 'is-wait'],
                self::STATUS_DISPATCHED => ['La tienda ya tiene tu pedido, falta que lo confirme', 'is-wait'],
                self::STATUS_FAILED     => ['No pudimos avisar a la tienda todavía; lo reintentamos en minutos', 'is-wait'],
                default                 => [ucfirst((string) $this->status), 'is-wait'],
            },
        };
    }

    public const STATUS_PENDING    = 'pending';
    public const STATUS_DISPATCHED = 'dispatched';
    public const STATUS_FAILED     = 'failed';
    public const STATUS_CANCELLED  = 'cancelled';
    public const STATUS_DELIVERED  = 'delivered';

    /**
     * Reintentos de dispatch antes de dar el subpedido por muerto.
     *
     * Vive aqui y no en la opcion del comando porque tres sitios necesitan la
     * MISMA cifra: el reintento programado, el contador del panel SuperAdmin y
     * el aviso de agotamiento. Con el numero suelto en cada uno, un subpedido
     * podia quedar fuera del reintento y a la vez no contarse como muerto.
     */
    public const MAX_DISPATCH_RETRIES = 3;

    /** Subpedidos que fallaron y ya no se van a reintentar solos. */
    public function scopeDead($q)
    {
        return $q->where('status', self::STATUS_FAILED)
                 ->where('retry_count', '>=', self::MAX_DISPATCH_RETRIES);
    }

    public function marketplaceOrder()
    {
        return $this->belongsTo(MarketplaceOrder::class, 'marketplace_order_id');
    }

    public function client()
    {
        return $this->belongsTo(Client::class, 'client_id');
    }
}
