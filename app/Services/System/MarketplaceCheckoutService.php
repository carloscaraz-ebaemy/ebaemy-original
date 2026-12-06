<?php

namespace App\Services\System;

use App\Mail\MarketplaceOrderConfirmationMail;
use App\Models\System\Configuration as SystemConfiguration;
use App\Models\System\MarketplaceListing;
use App\Models\System\MarketplaceOrder;
use App\Models\System\MarketplaceOrderItem;
use App\Models\System\TenantMarketplaceOrder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Orquesta el checkout multi-tienda del marketplace central:
 *
 *   1. Validar stock contra listings publicados
 *   2. Crear MarketplaceOrder padre + MarketplaceOrderItem snapshots + TenantMarketplaceOrder por seller
 *      (todo en una transacción del sistema)
 *   3. Despachar al tenant correspondiente vía MarketplaceMultiOrderDispatcher
 *   4. Recomputar status del padre según resultado de cada hijo
 *   5. Limpiar carrito y notificar al comprador (resumen general)
 *
 * El paso 3 NO está dentro de la transacción del paso 2: si un dispatch al
 * tenant falla, el subpedido queda con status=failed pero el padre persiste
 * para que se pueda reintentar luego desde el panel SuperAdmin.
 */
class MarketplaceCheckoutService
{
    public function __construct(
        private MarketplaceCartService $cart,
        private MarketplaceMultiOrderDispatcher $dispatcher,
    ) {}

    /**
     * ¿Cobra la plataforma? Decisión del negocio (2026-11-25): en el
     * marketplace NADIE cobra; el comprador paga a cada tienda cuando esta le
     * escribe. Por eso la pasarela exige un interruptor explícito
     * (MARKETPLACE_PAYMENTS_ENABLED=true) además del token: antes bastaba con
     * que alguien pusiera MP_ACCESS_TOKEN en el .env para que el marketplace
     * empezara a cobrar por adelantado sin que nadie lo decidiera.
     */
    public static function paymentsEnabled(): bool
    {
        return (bool) config('services.mercadopago.enabled')
            && !empty(config('services.mercadopago.access_token'));
    }

    private function mercadopagoEnabled(): bool
    {
        return static::paymentsEnabled();
    }

    /**
     * Para cada tienda del cart, valida el cupón provisto (si hay) contra
     * el tenant correspondiente vía PromotionEngine en modo preview (sin
     * incrementar contadores). Devuelve un array {hostname_id => {code,
     * discount}} con los cupones aplicables.
     *
     * Re-valida server-side aunque el AJAX ya haya devuelto OK — el cliente
     * puede manipular el form, así que no podemos confiar.
     */
    private function resolveCouponsForStores($stores, array $couponsInput): array
    {
        $resolved = [];
        if (empty($couponsInput)) return $resolved;

        $tenancy = app(\Hyn\Tenancy\Environment::class);
        $originalTenant = $tenancy->tenant();

        foreach ($stores as $store) {
            $hostId = $store['hostname_id'];
            $code = trim((string) ($couponsInput[$hostId] ?? ''));
            if ($code === '') continue;
            $code = strtoupper($code);

            $hostname = \Hyn\Tenancy\Models\Hostname::find($hostId);
            if (!$hostname || !$hostname->website) continue;

            try {
                $tenancy->tenant($hostname->website);

                $cartLines = collect($store['items'])->map(function ($line) {
                    return [
                        'item_id'         => (int) ($line['remote_item_id'] ?? 0),
                        'variant_id'      => $line['tenant_variant_id'] ?? null,
                        'sale_unit_price' => (float) $line['price'],
                        'quantity'        => (int) $line['quantity'],
                        'is_set'          => false,
                    ];
                })->all();

                $result = \App\Services\Tenant\PromotionEngine::make($cartLines, (float) $store['subtotal'])
                    ->withCoupon($code)
                    ->withChannel(null, 'marketplace')
                    ->calculate(false);

                $discount = (float) ($result['total_discount'] ?? 0);
                if ($discount > 0) {
                    $resolved[$hostId] = ['code' => $code, 'discount' => $discount];
                }
            } catch (\Throwable $e) {
                Log::warning('[MarketplaceCheckout] coupon validation failed', [
                    'hostname_id' => $hostId,
                    'code' => $code,
                    'error' => $e->getMessage(),
                ]);
                // Silenciamos: si falla la validación, el cupón simplemente no aplica
            }
        }

        $tenancy->tenant($originalTenant ?: null);
        return $resolved;
    }

    /**
     * Crea el pedido + subpedidos + dispara dispatch.
     *
     * @param array $customer  keys: name, doc_type, doc_number, phone, email,
     *                                address, department, province, district, notes
     * @return array{success: bool, order?: MarketplaceOrder, errors?: array, message?: string}
     *
     * Pago: NADIE cobra en el marketplace (decisión del dueño, 2026-11-25).
     * Cada tienda coordina el pago con sus propios medios
     * (StoreShipping «¿Cómo te pagan?» → PaymentSummaryText).
     */
    public function process(array $customer, ?Request $request = null): array
    {
        $stockErrors = $this->cart->validateStock();
        if (!empty($stockErrors)) {
            return ['success' => false, 'errors' => $stockErrors];
        }

        $stores = $this->cart->groupedByStore();
        if ($stores->isEmpty()) {
            return ['success' => false, 'errors' => ['Tu carrito está vacío.']];
        }

        // Cupones enviados en el form: { hostname_id => code }. Los re-validamos
        // server-side antes de guardar (no confiar en lo que mostró el AJAX).
        // Resultado por tienda: { hostname_id => ['code', 'discount'] }.
        $couponsInput = (array) ($request?->input('coupons') ?? []);
        $couponsResolved = $this->resolveCouponsForStores($stores, $couponsInput);

        // Cupones DE PLATAFORMA del comprador logueado. Se aplican
        // automaticamente (mejor descuento por tienda). Si el subtotal
        // queda bajo el min_subtotal del cupon o se invalida, el service
        // lo filtra. Estructura: [hostname_id => ['coupon', 'discount',
        // 'assignment_id']].
        $platformResolved = [];
        $mktUser = \Illuminate\Support\Facades\Auth::guard('marketplace')->user();
        if ($mktUser) {
            $couponSvc = app(\App\Services\Marketplace\MarketplaceCouponService::class);
            foreach ($stores as $store) {
                $hostnameId = (int) $store['hostname_id'];
                $subtotal   = (float) $store['subtotal'];
                $available = $couponSvc->availableForUser($mktUser, $hostnameId, $subtotal);
                if ($available->isNotEmpty()) {
                    // El mejor (mayor descuento) en esta tienda.
                    $best = $available->sortByDesc('discount')->first();
                    $platformResolved[$hostnameId] = $best;
                }
            }
        }

        try {
            $order = DB::connection('system')->transaction(function () use ($customer, $stores, $request, $couponsResolved, $platformResolved) {
                // RE-VALIDACION CON LOCK pesimista DENTRO de la transaction.
                // Mitiga race entre el primer validateStock() (linea 118) y
                // la creacion del pedido. Si otro comprador vacio el stock
                // en ese intervalo, abortamos antes de crear nada.
                $stockErrorsLocked = $this->cart->validateStockWithLock();
                if (!empty($stockErrorsLocked)) {
                    throw new \RuntimeException(implode(' | ', $stockErrorsLocked));
                }

                // RESERVA en el marketplace: el stock del listing (y de la
                // variante) baja AHORA, con las filas aún bloqueadas, para que
                // el siguiente comprador ya no vea esas unidades. La reserva
                // de verdad la hace el dispatcher en la tienda
                // (stock_committed); la sincronización de stock, que publica
                // físico − comprometido, confirma esta cifra en minutos. Antes
                // se validaba y no se descontaba nada: dos compradores
                // simultáneos completaban los dos su pedido.
                $this->cart->reserveStock();

                $totalAll      = 0.0;
                $itemsAll      = 0;
                $discountTotal = 0.0;

                $order = MarketplaceOrder::create([
                    'order_number'         => MarketplaceOrder::generateOrderNumber(),
                    'customer_name'        => $customer['name'],
                    'customer_doc_type'    => $customer['doc_type']    ?? null,
                    'customer_doc_number'  => $customer['doc_number']  ?? null,
                    'customer_phone'       => $customer['phone'],
                    'customer_email'       => $customer['email']       ?? null,
                    // Si el comprador estaba logueado, lo asociamos para
                    // que el dispatcher pueda sincronizar el pedido al
                    // snapshot cross-tenant (marketplace_user_orders).
                    'marketplace_user_id'  => \Illuminate\Support\Facades\Auth::guard('marketplace')->id() ?: null,
                    'delivery_address'     => $customer['address'],
                    'delivery_department'  => $customer['department']  ?? null,
                    'delivery_province'    => $customer['province']    ?? null,
                    'delivery_district'    => $customer['district']    ?? null,
                    'delivery_notes'       => $customer['notes']       ?? null,
                    // Entrega elegida (2026-12-05). El enlace del mapa se arma
                    // aquí con el punto validado, nunca el que mande el navegador.
                    'delivery_mode'        => $customer['mode'] ?? null,
                    'delivery_lat'         => $customer['lat'] ?? null,
                    'delivery_lng'         => $customer['lng'] ?? null,
                    'delivery_maps_url'    => isset($customer['lat'], $customer['lng'])
                        ? 'https://www.google.com/maps/search/?api=1&query=' . $customer['lat'] . ',' . $customer['lng']
                        : null,
                    'delivery_agency'      => $customer['agency'] ?? null,
                    'agency_office_id'     => $customer['office']['id'] ?? null,
                    'agency_office_name'   => $customer['office']['name'] ?? null,
                    'agency_office_address'=> $customer['office']['address'] ?? null,
                    'status'               => MarketplaceOrder::STATUS_PENDING,
                    'payment_status'       => 'unpaid',
                    'source'               => 'web',
                    'session_token'        => Str::random(48),
                    'source_ip'            => $request?->ip(),
                    'source_ua'            => Str::limit((string) $request?->userAgent(), 250, ''),
                    'subtotal'             => 0,
                    'total'                => 0,
                    'items_count'          => 0,
                    'stores_count'         => $stores->count(),
                ]);

                foreach ($stores as $store) {
                    $storeSubtotal = 0.0;
                    $storeCount    = 0;

                    foreach ($store['items'] as $line) {
                        $unit  = (float) $line['price'];
                        $qty   = (int) $line['quantity'];
                        $total = round($unit * $qty, 2);
                        $storeSubtotal += $total;
                        $storeCount    += $qty;
                        $totalAll      += $total;
                        $itemsAll      += $qty;

                        MarketplaceOrderItem::create([
                            'marketplace_order_id' => $order->id,
                            'listing_id'           => $line['listing_id'],
                            'hostname_id'          => $line['hostname_id'],
                            'tenant_fqdn'          => $line['tenant_fqdn'],
                            'remote_item_id'       => $line['remote_item_id'],
                            'listing_variant_id'   => $line['listing_variant_id'] ?? null,
                            'tenant_variant_id'    => $line['tenant_variant_id'] ?? null,
                            'variant_name'         => $line['variant_name'] ?? null,
                            'title'                => $line['title'],
                            'slug'                 => $line['slug']      ?? null,
                            'image_url'            => $line['image_url'] ?? null,
                            'unit_price'           => $unit,
                            'quantity'             => $qty,
                            'total'                => $total,
                        ]);
                    }

                    // Aplicar cupón del tenant si aplica a esta tienda
                    $couponData = $couponsResolved[$store['hostname_id']] ?? null;
                    $storeDiscount = (float) ($couponData['discount'] ?? 0);
                    if ($storeDiscount > $storeSubtotal) $storeDiscount = $storeSubtotal;

                    // Aplicar cupón de plataforma (asignado al user) si lo hay.
                    // Se calcula sobre el subtotal RESTANTE despues del tenant
                    // coupon — evita doble descuento sobre el mismo monto y
                    // mantiene el comportamiento previsible.
                    $platCouponData = $platformResolved[$store['hostname_id']] ?? null;
                    $platDiscount = 0.0;
                    if ($platCouponData) {
                        $remainingAfterTenant = max(0, $storeSubtotal - $storeDiscount);
                        $platDiscount = $platCouponData['coupon']->discountFor($remainingAfterTenant);
                        if ($platDiscount > $remainingAfterTenant) $platDiscount = $remainingAfterTenant;
                    }

                    $discountTotal += $storeDiscount + $platDiscount;

                    $sub = TenantMarketplaceOrder::create([
                        'marketplace_order_id'           => $order->id,
                        'hostname_id'                    => $store['hostname_id'],
                        'tenant_fqdn'                    => $store['tenant_fqdn'],
                        'subtotal'                       => round($storeSubtotal, 2),
                        'coupon_code'                    => $couponData['code'] ?? null,
                        'discount_amount'                => round($storeDiscount, 2),
                        'platform_coupon_code'           => $platCouponData ? $platCouponData['coupon']->code : null,
                        'platform_discount_amount'       => round($platDiscount, 2),
                        'platform_coupon_assignment_id'  => $platCouponData ? $platCouponData['assignment_id'] : null,
                        'item_count'                     => $storeCount,
                        // Entrega de este paquete: la agencia del pedido, salvo
                        // que el comprador eligiera otra para esta tienda (no
                        // trabaja con la del pedido). La oficina elegida solo
                        // vale para la agencia del pedido.
                        'shipping_mode'                  => $customer['mode'] ?? null,
                        'shipping_agency'                => ($customer['mode'] ?? null) === 'agency'
                            ? (($customer['package_agency'][$store['hostname_id']] ?? null) ?: ($customer['agency'] ?? null))
                            : null,
                        'agency_office_id'               => ($customer['mode'] ?? null) === 'agency' && empty($customer['package_agency'][$store['hostname_id']] ?? null)
                            ? ($customer['office']['id'] ?? null) : null,
                        'agency_office_name'             => ($customer['mode'] ?? null) === 'agency' && empty($customer['package_agency'][$store['hostname_id']] ?? null)
                            ? ($customer['office']['name'] ?? null) : null,
                        'agency_office_address'          => ($customer['mode'] ?? null) === 'agency' && empty($customer['package_agency'][$store['hostname_id']] ?? null)
                            ? ($customer['office']['address'] ?? null) : null,
                        'status'                         => TenantMarketplaceOrder::STATUS_PENDING,
                        'retry_count'                    => 0,
                    ]);

                    // REDEEM ATOMICO: si el cupon platform se aplico, marcar
                    // como usado AHORA — dentro de la misma transaction que
                    // creo el sub-order. Si falla (cupon ya redimido por race),
                    // el throw aborta toda la transaction y el pedido NO se
                    // crea, evitando doble redencion.
                    if ($platCouponData) {
                        $redeemed = DB::connection('system')->table('marketplace_user_coupons')
                            ->where('id', $platCouponData['assignment_id'])
                            ->whereNull('used_at')
                            ->update([
                                'used_at'              => now(),
                                'redeemed_hostname_id' => $sub->hostname_id,
                                'redeemed_order_id'    => $sub->id, // ref al sub al menos; el tenant_order_id real lo llena el dispatcher
                            ]);
                        if ($redeemed === 0) {
                            // Race: alguien mas redimio este cupon en simultaneo,
                            // o ya esta usado. Abortamos el pedido entero.
                            throw new \RuntimeException(
                                'El cupon ' . $platCouponData['coupon']->code . ' ya fue usado. Intenta de nuevo.'
                            );
                        }
                    }
                }

                $order->update([
                    'subtotal'       => round($totalAll, 2),
                    'discount_total' => round($discountTotal, 2),
                    'total'          => round(max(0, $totalAll - $discountTotal), 2),
                    'items_count'    => $itemsAll,
                ]);

                return $order;
            });

            // ── Pasarela MercadoPago ──────────────────────────────────────
            // Si MP está activo, creamos la preferencia y devolvemos el
            // init_point para que el comprador sea redirigido al checkout MP.
            // El dispatch a tenants queda diferido hasta que el webhook
            // confirme el pago (MercadoPagoService::handleWebhook).
            //
            // Si MP NO está configurado (legacy), dispatchamos inmediato
            // como antes — preserva compatibilidad con instalaciones que
            // aún cobran fuera del sistema (transferencia, contraentrega).
            $mpResult = null;
            if ($this->mercadopagoEnabled()) {
                try {
                    $mp = app(MercadoPagoService::class);
                    $mpResult = $mp->createPreferenceForOrder($order);
                    if (!($mpResult['success'] ?? false)) {
                        Log::warning('Marketplace checkout: MP failed, falling back to manual', [
                            'order' => $order->order_number,
                            'error' => $mpResult['error'] ?? 'unknown',
                        ]);
                    }
                } catch (\Throwable $e) {
                    Log::error('MercadoPago init fail, falling back to manual', [
                        'order' => $order->order_number,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            // Si MP NO disponible o falló, dispatch inmediato (modo legacy).
            // Si MP exitoso, NO dispatchamos aún — espera el webhook.
            $dispatchResult = null;
            if (!$mpResult || !($mpResult['success'] ?? false)) {
                $dispatchResult = $this->dispatcher->dispatchOrder($order);
            }

            // Limpiar carrito SIEMPRE (el pedido ya quedó persistido —
            // si algún subpedido falló, el SuperAdmin/tenant puede atenderlo).
            $this->cart->clear();

            // (El redeem de cupones platform ya se ejecuto atomicamente
            //  DENTRO de la transaction de creacion del pedido — esta aqui
            //  como recordatorio: si MP rechaza, el webhook libera via
            //  MarketplaceCouponService::releaseAllForOrder.)

            $order->refresh();

            // Email de confirmación al comprador. Best-effort — el pedido
            // ya está persistido (y dispatchado o pendiente de pago).
            $this->safeNotifyCustomer($order);

            return [
                'success'    => true,
                'order'      => $order,
                'dispatch'   => $dispatchResult,
                'mp'         => $mpResult,
                'init_point' => $mpResult['init_point'] ?? null,
            ];
        } catch (\Throwable $e) {
            Log::error('MarketplaceCheckoutService::process failed', [
                'error' => $e->getMessage(),
            ]);
            // RuntimeException con mensajes "Stock insuficiente..." o
            // "El cupon ... ya fue usado" son problemas de usuario que
            // queremos mostrar tal cual (vienen del lock validate o del
            // race de cupon). El resto, mensaje generico.
            $isUserFacing = $e instanceof \RuntimeException
                && (str_contains($e->getMessage(), 'tock')
                    || str_contains($e->getMessage(), 'cupon')
                    || str_contains($e->getMessage(), 'disponible'));
            return [
                'success' => false,
                'errors'  => [$isUserFacing
                    ? $e->getMessage()
                    : 'Ocurrió un error procesando tu pedido. Vuelve a intentarlo.'],
                'message' => $e->getMessage(),
            ];
        }
    }

    /**
     * Envía confirmación por email al comprador. Si no dejó email o el
     * envío falla, solo se loggea — no rompe el flujo de checkout.
     */
    private function safeNotifyCustomer(MarketplaceOrder $order): void
    {
        // Encolado y por los dos canales (WhatsApp de la plataforma + correo),
        // con el enlace con token al pedido. Antes era solo correo, en linea
        // en el POST del checkout, y 7 de 31 compradores no dejaron correo.
        try {
            app(\App\Services\Marketplace\MarketplaceNotifier::class)->confirmationToBuyer($order);
        } catch (\Throwable $e) {
            Log::warning('marketplace customer confirmation notify failed', [
                'order' => $order->order_number,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
