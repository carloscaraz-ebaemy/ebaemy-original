<?php

namespace App\Services\System;

use App\Models\System\Client;
use App\Models\System\MarketplaceOrder;
use App\Models\System\MarketplaceOrderItem;
use App\Models\System\TenantMarketplaceOrder;
use App\Models\Tenant\Order as TenantOrder;
use Hyn\Tenancy\Environment;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Despacha un MarketplaceOrder padre creando una Order dentro de cada tenant
 * involucrado. Una sola compra del cliente puede generar múltiples Orders en
 * varios tenants (uno por tienda).
 *
 * Diferencias con MarketplaceOrderDispatcher:
 *   - Procesa N items por tenant (no 1 por lead)
 *   - El comprador ya pasó por checkout con dirección/datos completos
 *   - Cada tenant recibe su Order propio, factura por separado
 *   - El padre vive en la BD central, los hijos en cada BD tenant
 *
 * Uso:
 *   $dispatcher->dispatchOrder($marketplaceOrder);
 */
class MarketplaceMultiOrderDispatcher
{
    /**
     * Despacha un MarketplaceOrder ya persistido (con items y subpedidos
     * tenant_marketplace_orders pre-creados en pending).
     *
     * @return array{success_count: int, failed_count: int, results: array}
     */
    public function dispatchOrder(MarketplaceOrder $order): array
    {
        $subOrders = $order->tenantOrders()
            ->where('status', TenantMarketplaceOrder::STATUS_PENDING)
            ->get();

        $items = $order->items()->get()->groupBy('hostname_id');

        $successCount = 0;
        $failedCount  = 0;
        $results      = [];

        foreach ($subOrders as $sub) {
            $tenantItems = $items->get($sub->hostname_id, collect());
            if ($tenantItems->isEmpty()) {
                // Cuenta como intento: sin esto el cron lo reintentaba cada
                // 15 min para siempre (retry_count nunca llegaba al tope).
                $sub->update([
                    'status'      => TenantMarketplaceOrder::STATUS_FAILED,
                    'sync_error'  => 'Sin items para esta tienda',
                    'retry_count' => (int) $sub->retry_count + 1,
                ]);
                $failedCount++;
                continue;
            }

            $result = $this->dispatchTenantSubOrder($order, $sub, $tenantItems);
            $results[$sub->hostname_id] = $result;

            if ($result['success'] ?? false) {
                $successCount++;
            } else {
                $failedCount++;
            }
        }

        $order->refresh();
        $order->recomputeStatus();

        return [
            'success_count' => $successCount,
            'failed_count'  => $failedCount,
            'results'       => $results,
        ];
    }

    /**
     * Crea una Order en la BD del tenant para los items de un solo seller.
     * Idéntico patrón a MarketplaceOrderDispatcher pero con N items.
     */
    private function dispatchTenantSubOrder(
        MarketplaceOrder $order,
        TenantMarketplaceOrder $sub,
        Collection $items
    ): array {
        // Vendedor externo (PRO 9): no hay BD de tenant aquí, el pedido se le
        // entrega por webhook.
        if ($externalSeller = \App\Models\System\MarketplaceExternalSeller::forHostname((int) $sub->hostname_id)) {
            return $this->dispatchExternalSubOrder($externalSeller, $order, $sub, $items);
        }

        $client = Client::where('hostname_id', $sub->hostname_id)
            ->with('hostname.website')
            ->first();

        if (!$client || !$client->hostname || !$client->hostname->website) {
            $sub->update([
                'status'      => TenantMarketplaceOrder::STATUS_FAILED,
                'sync_error'  => 'Tenant no disponible',
                'retry_count' => (int) $sub->retry_count + 1,
            ]);
            return ['success' => false, 'error' => 'Tenant no disponible'];
        }

        $tenancy = app(Environment::class);
        $previousTenant = $tenancy->tenant();

        try {
            $tenancy->tenant($client->hostname->website);

            $channel = DB::connection('tenant')->table('sales_channels')
                ->where('code', 'MKP01')->first();

            if (!$channel) {
                throw new \RuntimeException('Canal MKP01 no configurado en tenant');
            }

            if (!$channel->is_active) {
                DB::connection('tenant')->table('sales_channels')
                    ->where('id', $channel->id)
                    ->update(['is_active' => true, 'updated_at' => now()]);
            }

            // Resolver items reales en la BD del tenant para asegurar que
            // existen y tomar su precio canónico (snapshot del marketplace
            // se respeta en el JSON, pero validamos existencia).
            $remoteIds = $items->pluck('remote_item_id')->all();
            $tenantItems = DB::connection('tenant')->table('items')
                ->whereIn('id', $remoteIds)
                ->get(['id', 'description', 'sale_unit_price', 'internal_id'])
                ->keyBy('id');

            $jsonItems = [];
            $orderSubtotal = 0;
            foreach ($items as $line) {
                $remote = $tenantItems->get($line->remote_item_id);
                if (!$remote) {
                    Log::warning('marketplace dispatch: item no existe en tenant', [
                        'order_id'  => $order->id,
                        'item_id'   => $line->remote_item_id,
                        'tenant'    => $client->hostname->fqdn,
                    ]);
                    continue;
                }
                $unit  = (float) $line->unit_price;
                $qty   = (int) $line->quantity;
                $total = round($unit * $qty, 2);
                $orderSubtotal += $total;

                $jsonItems[] = [
                    'id'              => (int) $remote->id,
                    'description'     => ($remote->description ?? $line->title)
                                         . ($line->variant_name ? ' - ' . $line->variant_name : ''),
                    'sale_unit_price' => $unit,
                    'unit_price'      => $unit,
                    'quantity'        => $qty,
                    'subtotal'        => $total,
                    'internal_id'     => $remote->internal_id ?? null,
                    // Talla/color elegida (id de item_variants del tenant), la
                    // misma clave que entiende el pedido del tenant.
                    'variant_id'      => $line->tenant_variant_id ? (int) $line->tenant_variant_id : null,
                    'variant_name'    => $line->variant_name ?: null,
                ];
            }

            if (empty($jsonItems)) {
                throw new \RuntimeException('Ningún item de esta tienda existe ya en el catálogo');
            }

            $externalId = (string) Str::uuid();
            $deliveryAddr = trim(implode(', ', array_filter([
                $order->delivery_address,
                $order->delivery_district,
                $order->delivery_province,
                $order->delivery_department,
            ])));

            // El pago lo cobra la central (MercadoPago) antes de despachar; en
            // el modo legacy sin pasarela el pedido llega por cobrar.
            //
            // Aqui SI hubo pasarela, asi que `payment_status` se rellena con el
            // vocabulario de pasarela; sin ella queda NULL, que significa "este
            // cobro no paso por una pasarela" y no "sin pagar". Ver el bloque
            // «Estado del pago» en App\Models\Tenant\Order.
            $pagado = $order->payment_status === 'paid';   // 'paid' es del pedido PADRE (system)

            // Lo que el comprador vio como total de ESTA tienda: subtotal menos
            // el cupón de la tienda y menos el cupón de ebaemy. Hasta el
            // 2026-11-25 el cupón de ebaemy no llegaba al pedido de la tienda:
            // el comprador veía un total y la tienda le cobraba otro.
            $descTienda   = round((float) ($sub->discount_amount ?? 0), 2);
            $descEbaemy   = round((float) ($sub->platform_discount_amount ?? 0), 2);
            $totalCliente = round(max(0, $orderSubtotal - $descTienda - $descEbaemy), 2);
            $notasPago    = "Marketplace pedido {$order->order_number} — " . ($order->delivery_notes ?? '-');
            if ($descEbaemy > 0) {
                $notasPago .= ' | Cupón ebaemy ' . ($sub->platform_coupon_code ?: '') . ': -S/ ' . number_format($descEbaemy, 2)
                    . ' (lo asume ebaemy; el cliente paga S/ ' . number_format($totalCliente, 2) . ')';
            }

            // Eloquent y NO `insertGetId()`: con el insert crudo ningun campo
            // nuevo de `orders` llegaba jamas a los pedidos del marketplace a
            // menos que alguien recordara editar este array a mano — asi se
            // quedaron fuera `payment_status` y las fechas de negocio. El modelo
            // aplica los casts (customer/items son JSON) y los timestamps.
            $payload = [
                'external_id'       => $externalId,
                'customer'          => [
                    'apellidos_y_nombres_o_razon_social' => $order->customer_name,
                    'numero'                             => $order->customer_doc_number,
                    'tipo_documento'                     => $order->customer_doc_type,
                    'telefono'                           => $order->customer_phone,
                    'correo_electronico'                 => $order->customer_email,
                    'source'                             => 'marketplace_ebaemy',
                ],
                'shipping_address'  => $deliveryAddr ?: 'Por definir',
                'items'             => $jsonItems,
                // Si el cliente aplicó cupón en checkout del marketplace, el
                // descuento ya se calculó en TenantMarketplaceOrder.discount_amount.
                // Aquí lo propagamos al Order del tenant para que su contabilidad,
                // métricas y comprobante reflejen el descuento real.
                'total'             => $totalCliente,
                'subtotal'          => $orderSubtotal,
                'total_discount'    => round($descTienda + $descEbaemy, 2),
                'reference_payment' => 'marketplace',
                'status_order_id'   => 1, // Pendiente
                'payment_status'    => $pagado ? TenantOrder::PAYMENT_CAPTURED : null,
                'paid_at'           => $pagado ? ($order->payment_paid_at ?? now()) : null,
                'channel_id'        => $channel->id,
                'warehouse_id'      => $channel->warehouse_id,
                'seller_id'         => null,
                'marketplace_notes' => $notasPago,
                'external_order_ref'=> $order->order_number,
            ];

            // Idempotencia: si un intento anterior YA creó el pedido en la
            // tienda y falló después (correo colgado, timeout), el reintento
            // no debe crear un segundo pedido. El número MP-* es único y se
            // guarda en external_order_ref.
            $tenantOrder = TenantOrder::where('external_order_ref', $order->order_number)
                ->where('channel_id', $channel->id)
                ->orderBy('id')
                ->first();
            if ($tenantOrder) {
                Log::info('marketplace dispatch: pedido ya existía en la tienda, se reutiliza', [
                    'order'  => $order->order_number,
                    'tenant' => $client->hostname->fqdn,
                    'id'     => $tenantOrder->id,
                ]);
            } else {
                $tenantOrder = TenantOrder::crearTolerandoEsquemaViejo($payload);
                $this->reservarStockEnTienda($tenantOrder, $jsonItems, $channel->warehouse_id ? (int) $channel->warehouse_id : null, $order->order_number);
            }
            $orderId = $tenantOrder->id;

            // Destino que el comprador dio en el checkout central -> envio
            // vigente del pedido hijo (best-effort: nunca tumba el despacho).
            // El ubigeo se resuelve aquí (con el catálogo de la propia tienda) a
            // partir de los nombres elegidos, tolerando tildes y mayúsculas; si
            // el distrito es de Lima o Callao nunca queda como agencia.
            [$geoUbigeo, $geoMode] = $this->resolveCheckoutGeo(
                $order->delivery_department, $order->delivery_province, $order->delivery_district
            );
            // La modalidad que eligió el comprador manda (2026-12-05); sin ella
            // (pedidos anteriores) se deduce del distrito como antes.
            $chosenMode = in_array($order->delivery_mode ?? null, ['delivery', 'agency'], true) ? $order->delivery_mode : $geoMode;
            app(\App\Services\Tenant\OrderShipmentLinker::class)->ensureFromCheckout($tenantOrder, [
                'ubigeo'        => $geoUbigeo,
                'mode'          => $chosenMode,
                // Provincia: la agencia de ESTE paquete y, si es la del pedido,
                // la oficina elegida. Lima: el punto del mapa.
                'agency'        => $chosenMode === 'agency' ? ($sub->shipping_agency ?? $order->delivery_agency) : null,
                'agency_office' => $chosenMode === 'agency' && !empty($sub->agency_office_id)
                    ? ['id' => (int) $sub->agency_office_id, 'name' => $sub->agency_office_name, 'address' => $sub->agency_office_address]
                    : null,
                'latitude'      => $chosenMode === 'delivery' ? $order->delivery_lat : null,
                'longitude'     => $chosenMode === 'delivery' ? $order->delivery_lng : null,
                'maps_url'      => $chosenMode === 'delivery' ? $order->delivery_maps_url : null,
                'document_type' => in_array(mb_strtolower((string) $order->customer_doc_type), ['ce', 'pasaporte'], true) ? $order->customer_doc_type : null,
                'department' => $order->delivery_department,
                'province'   => $order->delivery_province,
                'district'   => $order->delivery_district,
                'address'    => $order->delivery_address,
                'reference'  => $order->delivery_notes,
                'name'       => $order->customer_name,
                'phone'      => $order->customer_phone,
                'document'   => $order->customer_doc_number,
            ]);

            // Si se usó cupón, incrementar used_count en el tenant. PromotionEngine
            // en preview no toca contadores; lo hacemos aquí cuando el subpedido se
            // confirma. Best-effort: si el cupón se borró entre checkout y dispatch,
            // no hay nada que incrementar y seguimos sin romper el flujo.
            if (!empty($sub->coupon_code)) {
                try {
                    DB::connection('tenant')->table('coupons')
                        ->where('code', $sub->coupon_code)
                        ->increment('used_count');
                } catch (\Throwable $e) {
                    Log::warning('marketplace coupon used_count increment failed', [
                        'tenant' => $client->hostname->fqdn,
                        'code'   => $sub->coupon_code,
                        'error'  => $e->getMessage(),
                    ]);
                }
            }

            try {
                $titleSummary = $items->count() === 1
                    ? $items->first()->title
                    : $items->count() . ' productos';
                dispatch(\App\Jobs\SendWhatsAppMessage::adminMarketplaceOrder(
                    $order->customer_name,
                    (string) $orderId,
                    (float) $orderSubtotal,
                    $titleSummary,
                    (int) $items->sum('quantity'),
                    $order->customer_phone
                ));
            } catch (\Throwable $e) {
                Log::warning('marketplace multi WhatsApp dispatch failed', [
                    'order' => $order->order_number,
                    'error' => $e->getMessage(),
                ]);
            }

            // CRITICO: las notificaciones (notifyTenant + notifyTenantWhatsApp)
            // usan resolveTenantAdminContact() que lee de tenant.users. Si
            // cambiamos a null ANTES, la consulta cross-DB falla y el email
            // se manda al alias generico admin@ebaemy.com (NO al seller real).
            //
            // Disparamos las notificaciones AUN dentro del contexto tenant,
            // y solo despues volvemos a sistema. La sub_update y dispatched_at
            // pueden esperar porque usan UsesSystemConnection (tabla system).

            $this->notifyTenant($client, $order, $sub, $items, $totalCliente);
            $this->notifyTenantWhatsApp($client, $order, $items, $totalCliente, $descTienda + $descEbaemy);

            // Volver a sistema central
            $tenancy->tenant(null);

            $sub->update([
                'tenant_order_id'          => $orderId,
                'tenant_order_external_id' => $externalId,
                'client_id'                => $client->id,
                'status'                   => TenantMarketplaceOrder::STATUS_DISPATCHED,
                'dispatched_at'            => now(),
                'sync_error'               => null,
            ]);

            // Sync al snapshot cross-tenant del comprador (marketplace_user_orders).
            // Solo si la orden tiene marketplace_user_id (comprador logueado).
            // Dispatch async — el push al snapshot NO debe afectar el dispatch
            // al tenant si falla.
            if ($order->marketplace_user_id) {
                try {
                    // Categorias por defecto desde los items (best-effort).
                    $cats = collect($items)->pluck('marketplace_category_id')
                        ->filter()->unique()->values()->all();
                    \App\Jobs\Marketplace\PushOrderToSystem::dispatch(
                        (int) $order->marketplace_user_id,
                        (int) $sub->hostname_id,
                        (int) $orderId,
                        (float) ($orderSubtotal - (float) $sub->discount_amount - (float) ($sub->platform_discount_amount ?? 0)),
                        'PEN',
                        'confirmed',
                        now()->toDateTimeString(),
                        null,
                        count($items),
                        $cats,
                    )->afterResponse();
                } catch (\Throwable $e) {
                    Log::warning('PushOrderToSystem dispatch failed', [
                        'order'   => $order->order_number,
                        'tenant'  => $sub->tenant_fqdn,
                        'error'   => $e->getMessage(),
                    ]);
                }
            }

            return [
                'success'        => true,
                'tenant_fqdn'    => $client->hostname->fqdn,
                'order_id'       => $orderId,
                'external_id'    => $externalId,
            ];
        } catch (\Throwable $e) {
            Log::error('MarketplaceMultiOrderDispatcher failed for tenant', [
                'order_id'    => $order->id,
                'hostname_id' => $sub->hostname_id,
                'error'       => $e->getMessage(),
            ]);
            $intentos = $sub->retry_count + 1;
            $sub->update([
                'status'      => TenantMarketplaceOrder::STATUS_FAILED,
                'sync_error'  => Str::limit($e->getMessage(), 480),
                'retry_count' => $intentos,
            ]);

            // Agotados los reintentos, el scheduler ya no vuelve a tocarlo: es
            // una venta cobrada que el seller no va a ver nunca si nadie entra
            // al panel. Ese caso merece `critical`, no el `error` de un fallo
            // transitorio que se resolvera solo en 15 minutos.
            if ($intentos >= TenantMarketplaceOrder::MAX_DISPATCH_RETRIES) {
                Log::critical('marketplace: subpedido agotó los reintentos, requiere intervención manual', [
                    'order_number' => $order->order_number,
                    'tenant_fqdn'  => $sub->tenant_fqdn,
                    'sub_id'       => $sub->id,
                    'intentos'     => $intentos,
                    'error'        => Str::limit($e->getMessage(), 200),
                ]);
            }

            return ['success' => false, 'error' => $e->getMessage()];
        } finally {
            // Restaurar el tenant que estaba activo antes (si lo había)
            $tenancy->tenant($previousTenant ?: null);
        }
    }

    /**
     * Subpedido de un vendedor externo: se le entrega por webhook
     * (ExternalSellerOrderPusher). Mismo registro de éxito/fallo y mismos
     * reintentos que el de un tenant local; las notificaciones al vendedor
     * corren por cuenta de su propio sistema.
     */
    private function dispatchExternalSubOrder(
        \App\Models\System\MarketplaceExternalSeller $seller,
        MarketplaceOrder $order,
        TenantMarketplaceOrder $sub,
        Collection $items
    ): array {
        try {
            if (!$seller->is_active) {
                throw new \RuntimeException('Vendedor externo desactivado');
            }

            $orderId = app(ExternalSellerOrderPusher::class)->push($seller, $order, $sub, $items);

            $sub->update([
                'tenant_order_id' => $orderId,
                'status'          => TenantMarketplaceOrder::STATUS_DISPATCHED,
                'dispatched_at'   => now(),
                'sync_error'      => null,
            ]);

            if ($order->marketplace_user_id) {
                try {
                    $subtotal = (float) $items->sum(fn ($l) => (float) $l->unit_price * (int) $l->quantity);
                    \App\Jobs\Marketplace\PushOrderToSystem::dispatch(
                        (int) $order->marketplace_user_id,
                        (int) $sub->hostname_id,
                        $orderId,
                        (float) ($subtotal - (float) $sub->discount_amount - (float) ($sub->platform_discount_amount ?? 0)),
                        'PEN',
                        'confirmed',
                        now()->toDateTimeString(),
                        null,
                        $items->count(),
                        [],
                    )->afterResponse();
                } catch (\Throwable $e) {
                    Log::warning('PushOrderToSystem dispatch failed (externo)', [
                        'order' => $order->order_number, 'error' => $e->getMessage(),
                    ]);
                }
            }

            return ['success' => true, 'tenant_fqdn' => $seller->fqdn, 'order_id' => $orderId];
        } catch (\Throwable $e) {
            $intentos = $sub->retry_count + 1;
            $sub->update([
                'status'      => TenantMarketplaceOrder::STATUS_FAILED,
                'sync_error'  => Str::limit($e->getMessage(), 480),
                'retry_count' => $intentos,
            ]);

            $level = $intentos >= TenantMarketplaceOrder::MAX_DISPATCH_RETRIES ? 'critical' : 'error';
            Log::$level('marketplace: no se pudo entregar el subpedido al vendedor externo', [
                'order_number' => $order->order_number,
                'seller'       => $seller->fqdn,
                'sub_id'       => $sub->id,
                'intentos'     => $intentos,
                'error'        => Str::limit($e->getMessage(), 200),
            ]);

            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Ubigeo de 6 cifras de los nombres del checkout (comparación sin tildes ni
     * mayúsculas, contra el catálogo de la conexión tenant activa) y, si no se
     * resuelve pero el destino es Lima o Callao, modalidad 'delivery' para que
     * el pedido no se marque como agencia. Nunca lanza.
     *
     * @return array{0:?string,1:?string} [ubigeo, mode]
     */
    private function resolveCheckoutGeo(?string $dep, ?string $prov, ?string $dist): array
    {
        $fold = static fn ($v) => mb_strtoupper(trim((string) preg_replace('/\s+/u', ' ',
            strtr(\Illuminate\Support\Str::ascii((string) $v), ["'" => '']))));
        $d = $fold($dep); $p = $fold($prov); $t = $fold($dist);
        $ubigeo = null;
        if ($t !== '') {
            try {
                $rows = DB::connection('tenant')->table('districts as d')
                    ->join('provinces as p', 'p.id', '=', 'd.province_id')
                    ->join('departments as dep', 'dep.id', '=', 'p.department_id')
                    ->get(['d.id as code', 'd.description as dist', 'p.description as prov', 'dep.description as dep']);
                $hits = [];
                foreach ($rows as $r) {
                    if ($fold($r->dist) !== $t) continue;
                    if ($p !== '' && $fold($r->prov) !== $p) continue;
                    if ($d !== '' && $fold($r->dep) !== $d) continue;
                    $hits[] = str_pad((string) $r->code, 6, '0', STR_PAD_LEFT);
                }
                $hits = array_values(array_unique($hits));
                $ubigeo = count($hits) === 1 ? $hits[0] : null;   // ambiguo = no se adivina
            } catch (\Throwable $e) {
                Log::info('[Dispatcher] ubigeo del checkout no resuelto', ['error' => $e->getMessage()]);
            }
        }
        $mode = null;
        if ($ubigeo === null && ($p === 'LIMA' || $p === 'CALLAO' || $d === 'CALLAO')) {
            $mode = 'delivery';
        }

        return [$ubigeo, $mode];
    }

    /**
     * Notifica al seller por WhatsApp del nuevo pedido marketplace usando el
     * número de WhatsApp registrado en clients.phone_ws (system DB). Se
     * envía DESDE el WhatsApp del system (ebaemy.com), no del tenant —
     * así funciona incluso si el seller aún no configuró su propio QR API
     * o Meta Cloud en su panel.
     *
     * Internamente ya se manda otra notif via WhatsAppService del tenant
     * (línea 222, notifyAdminMarketplaceOrder) si el tenant lo configuró.
     * Si ambos están configurados el seller recibe 2 mensajes — preferible
     * a no recibir ninguno.
     */
    /**
     * Reserva en la tienda (stock_committed) lo que el comprador se llevó, con
     * el mismo servicio que usa el checkout de la tienda online y el alta
     * manual. Hasta el 2026-11-25 el pedido nacía en «Por confirmar» sin
     * reservar nada: el marketplace publicaba físico − comprometido y volvía a
     * ofrecer las mismas unidades a los 15 min. La reserva se libera al anular
     * (OrderService::cancelEcommerceOrder) y se consume al despachar. Solo en
     * el PRIMER intento: un reintento reutiliza el pedido y no reserva dos veces.
     * Best-effort: si falla, el pedido sigue y queda en el log.
     */
    private function reservarStockEnTienda(TenantOrder $tenantOrder, array $jsonItems, ?int $warehouseId, string $orderNumber): void
    {
        try {
            $lineas = array_map(fn ($i) => [
                'item_id'    => (int) ($i['id'] ?? 0),
                'variant_id' => $i['variant_id'] ?? null,
                'quantity'   => (float) ($i['quantity'] ?? 0),
            ], $jsonItems);
            app(\App\Services\Tenant\StockReservation::class)->reservar($lineas, $warehouseId);
            Log::info('marketplace dispatch: stock reservado en la tienda', ['order' => $orderNumber, 'tenant_order_id' => $tenantOrder->id]);
        } catch (\Throwable $e) {
            Log::warning('marketplace dispatch: no se pudo reservar stock en la tienda', [
                'order' => $orderNumber, 'tenant_order_id' => $tenantOrder->id, 'error' => $e->getMessage(),
            ]);
        }
    }

    private function notifyTenantWhatsApp(
        Client $client,
        MarketplaceOrder $order,
        Collection $items,
        float $subtotal,
        float $descuento = 0.0
    ): void {
        // 1) Intentar con clients.phone_ws (flujo seller_applications nuevo).
        $phone = preg_replace('/\D+/', '', (string) ($client->phone_ws ?? ''));

        // 2) Fallback: si el client no tiene phone_ws (caso típico de tenants
        //    creados manualmente antes de 2026-04), pegamos a tenant.users
        //    type='admin' y tomamos su telephone/phone. Asi el WhatsApp
        //    llega al seller real sin tener que rellenar clients.phone_ws.
        if (empty($phone) || mb_strlen($phone) < 9) {
            $admin = $this->resolveTenantAdminContact();
            if (!empty($admin['phone'])) {
                $phone = preg_replace('/\D+/', '', (string) $admin['phone']);
            }
        }

        if (empty($phone) || mb_strlen($phone) < 9) {
            Log::info('marketplace WA: tenant sin telefono (phone_ws ni admin user), skip', [
                'order' => $order->order_number,
                'client_id' => $client->id,
            ]);
            return;
        }

        try {
            $tenantFqdn = $client->hostname->fqdn ?? '';
            $itemsCount = $items->count();
            $titleSummary = $itemsCount === 1
                ? mb_substr((string) $items->first()->title, 0, 60)
                : $itemsCount . ' productos';

            $msg  = "🛍️ *Nuevo pedido marketplace* {$order->order_number}\n\n";
            $msg .= "🏪 Tienda: {$tenantFqdn}\n";
            $msg .= "🛒 {$titleSummary}\n";
            if ($descuento > 0) {
                $msg .= "🏷️ Descuento aplicado: -S/ " . number_format($descuento, 2) . "\n";
            }
            $msg .= "💰 El cliente paga: *S/ " . number_format($subtotal, 2) . "*\n";
            $msg .= "💳 El pago lo coordinas tú con el cliente (no pasa por ebaemy).\n\n";
            $msg .= "👤 Cliente: *{$order->customer_name}*\n";
            $msg .= "📱 " . $order->customer_phone . "\n";
            if ($order->customer_email) $msg .= "✉️ {$order->customer_email}\n";
            if ($order->delivery_address) {
                $addr = $order->delivery_address;
                if ($order->delivery_district) $addr .= ' — ' . $order->delivery_district;
                $msg .= "📍 " . mb_substr($addr, 0, 120) . "\n";
            }
            $msg .= "\nRevisa tu panel: https://{$tenantFqdn}/orders";

            dispatch(\App\Jobs\SendWhatsAppMessage::text($phone, $msg));

            Log::info('marketplace WA tenant notif dispatched', [
                'order' => $order->order_number,
                'to'    => $phone,
            ]);
        } catch (\Throwable $e) {
            Log::warning('marketplace WA tenant notification failed', [
                'order' => $order->order_number,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function notifyTenant(
        Client $client,
        MarketplaceOrder $order,
        TenantMarketplaceOrder $sub,
        Collection $items,
        float $subtotal
    ): void {
        // Resolucion de destinatario con logging por paso para que sea
        // facil de auditar via storage/logs/laravel.log si algo no llega.
        $sources = [];

        $toEmail = $client->contact_email ?: null;
        if ($toEmail) $sources[] = "contact_email=$toEmail";

        if (empty($toEmail)) {
            $toEmail = $client->email ?: null;
            if ($toEmail) $sources[] = "email=$toEmail";
        }

        $isGenericAdminEmail = !empty($toEmail) && (
            stripos($toEmail, 'admin@ebaemy.com') !== false ||
            $toEmail === 'admin@' . ($client->hostname->fqdn ?? '')
        );

        // Fallback: buscar admin real del tenant.users si client.email es
        // generico o vacio. Requiere estar en contexto tenant — el caller
        // dispatchTenantSubOrder garantiza eso desde commit posterior.
        if (empty($toEmail) || $isGenericAdminEmail) {
            $admin = $this->resolveTenantAdminContact();
            if (!empty($admin['email'])) {
                $sources[] = "tenant_admin_user=" . $admin['email'];
                // Solo reemplazar si NO es tambien admin@ebaemy.com
                $adminIsGeneric = stripos($admin['email'], 'admin@ebaemy.com') !== false;
                if (!$adminIsGeneric) {
                    $toEmail = $admin['email'];
                }
            } else {
                $sources[] = "tenant_admin_user=null";
            }
        }

        Log::info('marketplace notifyTenant resolved recipient', [
            'order'        => $order->order_number,
            'client_id'    => $client->id,
            'tenant_fqdn'  => $client->hostname->fqdn ?? null,
            'final_email'  => $toEmail,
            'is_generic'   => $isGenericAdminEmail,
            'sources_tried' => $sources,
        ]);

        if (empty($toEmail)) {
            Log::warning('marketplace multi-order tenant: sin email destinatario', [
                'order' => $order->order_number,
                'tenant_fqdn' => $client->hostname->fqdn ?? '?',
                'client_id' => $client->id,
            ]);
            return;
        }

        try {
            $tenantFqdn = $client->hostname->fqdn ?? '';

            // Aseguramos config SMTP del sistema (lee mail_* de configurations
            // y los setea en config('mail.*')). Si .env ya tiene MAIL_HOST
            // valido este no-op queda silente — no hace daño.
            try { \App\Models\System\Configuration::setConfigSmtpMail(); } catch (\Throwable $_) {}

            // Patron Mailable estandar — antes usabamos Mail::send([], [], closure)
            // que en algunas configs de driver no enviaba el body. Misma forma que
            // MarketplaceOrderConfirmationMail (al comprador) que si funciona.
            Mail::to($toEmail)->send(
                new \App\Mail\MarketplaceTenantOrderMail($order, $sub, $items, $subtotal, $tenantFqdn)
            );

            Log::info('marketplace multi-order tenant notif enviada', [
                'order' => $order->order_number,
                'to'    => $toEmail,
                'tenant' => $tenantFqdn,
            ]);
        } catch (\Throwable $e) {
            Log::warning('marketplace multi-order tenant notification failed', [
                'order' => $order->order_number,
                'to'    => $toEmail ?? null,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Lee el contacto del admin del tenant actual (debe haberse cambiado
     * el contexto via Tenancy\Environment->tenant() antes de llamar).
     *
     * Sirve de fallback cuando clients.phone_ws o clients.contact_email
     * estan vacios/genericos — caso de tenants creados manualmente antes
     * del flujo seller_applications.
     *
     * Devuelve ['email' => ?, 'phone' => ?] (cualquiera puede ser null).
     */
    private function resolveTenantAdminContact(): array
    {
        try {
            // Datos REALES de contacto del seller — el tenant los configura
            // en /ecommerce/configuration → 'Informacion de Contacto'. La
            // tabla es `configuration_ecommerce` (NO `configurations` —
            // esa es la del system con smtp/sunat/etc.). Campos:
            //   - information_contact_email  (email del seller)
            //   - phone_whatsapp             (WhatsApp del seller)
            //   - information_contact_phone  (fallback telefono fijo)
            $cfg = DB::connection('tenant')->table('configuration_ecommerce')
                ->where('id', 1)
                ->first(['information_contact_email', 'phone_whatsapp', 'information_contact_phone']);

            if (!$cfg) {
                return ['email' => null, 'phone' => null];
            }

            return [
                'email' => $cfg->information_contact_email ?: null,
                'phone' => $cfg->phone_whatsapp
                        ?: ($cfg->information_contact_phone ?: null),
            ];
        } catch (\Throwable $e) {
            Log::info('resolveTenantAdminContact failed', ['error' => $e->getMessage()]);
            return ['email' => null, 'phone' => null];
        }
    }
}
