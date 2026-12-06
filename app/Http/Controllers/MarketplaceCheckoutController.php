<?php

namespace App\Http\Controllers;

use App\Models\System\MarketingContact;
use App\Models\System\MarketplaceOrder;
use App\Services\System\MarketplaceCartService;
use App\Services\System\MarketplaceCheckoutService;
use App\Services\System\MarketplaceCheckoutRules;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Checkout multi-tienda del marketplace central. Se compone de:
 *   GET  /marketplace/checkout       → vista form
 *   POST /marketplace/checkout       → procesa, crea pedido, dispatcha a tenants
 *   GET  /marketplace/order/{number} → pantalla de confirmación
 */
class MarketplaceCheckoutController extends Controller
{
    public function __construct(
        private MarketplaceCartService $cart,
        private MarketplaceCheckoutService $checkoutService,
    ) {}

    public function show()
    {
        $this->cart->refresh();
        // Limpiar cupones huérfanos (tiendas cuyos items fueron removidos)
        $this->cart->pruneOrphanCoupons();
        $stores  = $this->cart->groupedByStore();
        $summary = $this->cart->summary();

        if ($stores->isEmpty()) {
            return redirect()->route('marketplace.cart')
                ->with('mp_message', 'Tu carrito está vacío.');
        }

        // Cupones ya aplicados (sobreviven entre cargas). El blade pre-llena
        // el input y marca como "aplicado" para que el cliente no tenga que
        // re-ingresar el código si navegó y volvió.
        $appliedCoupons = $this->cart->getCoupons();

        // Cupones de PLATAFORMA disponibles para el comprador logueado.
        // Se aplican AUTOMATICAMENTE al confirmar el pedido (el mejor por
        // tienda). Aqui los mostramos para que el comprador vea el ahorro
        // antes de confirmar.
        // Estructura: [hostname_id => Collection<['coupon','discount','assignment_id']>]
        $platformCoupons = collect();
        $platformDiscountTotal = 0.0;
        $mktUser = auth('marketplace')->user();
        if ($mktUser) {
            $couponSvc = app(\App\Services\Marketplace\MarketplaceCouponService::class);
            foreach ($stores as $store) {
                $hostnameId = (int) $store['hostname_id'];
                // Subtotal "neto" tras descuento de tenant si hay.
                $subtotal   = (float) $store['subtotal'];
                $tenantDisc = (float) ($appliedCoupons[$hostnameId]['discount'] ?? 0);
                $netoStore  = max(0, $subtotal - $tenantDisc);
                $available  = $couponSvc->availableForUser($mktUser, $hostnameId, $netoStore);
                if ($available->isNotEmpty()) {
                    $platformCoupons->put($hostnameId, $available);
                    // El que se aplicara: el mejor.
                    $best = $available->sortByDesc('discount')->first();
                    $platformDiscountTotal += (float) $best['discount'];
                }
            }
        }

        // InitiateCheckout. Se arma aqui y no en la vista para que el
        // content_id salga de AdsTracking y no pueda divergir del <g:id> del
        // feed. Sin event_id: este evento solo vive en el navegador.
        $adsCheckoutPayload = \App\Services\Marketplace\AdsTracking::payload(
            'initiate_checkout',
            $stores->flatMap(fn ($store) => collect($store['items'] ?? [])
                ->map(fn ($line) => \App\Services\Marketplace\AdsTracking::itemFromCartLine($line)))
                ->values()->all(),
            (float) ($summary['total'] ?? 0)
        );

        return view('marketplace.checkout', compact(
            'stores', 'summary', 'appliedCoupons',
            'platformCoupons', 'platformDiscountTotal', 'adsCheckoutPayload'
        ));
    }

    /**
     * Validar un cupón contra una tienda específica del cart.
     * El cliente envía { hostname_id, code }. Hacemos switch al tenant,
     * construimos el cart de esa tienda y corremos PromotionEngine en
     * preview (sin alterar contadores). Si el cupón es válido devolvemos
     * el descuento aplicable; si no, mensaje de error.
     *
     * Throttle: 20/min vía ruta (evita brute force de códigos).
     */
    public function validateCoupon(Request $request)
    {
        $data = $request->validate([
            'hostname_id' => 'required|integer',
            'code'        => 'required|string|max:60',
        ]);

        $code = strtoupper(trim($data['code']));
        $hostnameId = (int) $data['hostname_id'];

        // Buscar la tienda del cart
        $this->cart->refresh();
        $store = $this->cart->groupedByStore()->firstWhere('hostname_id', $hostnameId);
        if (!$store) {
            return response()->json([
                'success' => false,
                'message' => 'Esta tienda ya no está en tu carrito.',
            ], 422);
        }

        // Resolver el tenant Website desde hostname_id
        $hostname = \Hyn\Tenancy\Models\Hostname::find($hostnameId);
        if (!$hostname || !$hostname->website) {
            return response()->json([
                'success' => false,
                'message' => 'Tienda no encontrada.',
            ], 404);
        }

        // Cart preview: armar el array de items para PromotionEngine en el
        // formato que espera (item_id, sale_unit_price, quantity, is_set,
        // etc.). El subtotal es la suma simple del store en sesión.
        $cartLines = collect($store['items'])->map(function ($line) {
            return [
                'item_id'         => (int) ($line['remote_item_id'] ?? 0),
                'sale_unit_price' => (float) $line['price'],
                'quantity'        => (int) $line['quantity'],
                'is_set'          => false,
            ];
        })->all();
        $subtotal = (float) $store['subtotal'];

        $tenancy = app(\Hyn\Tenancy\Environment::class);
        $originalTenant = $tenancy->tenant();

        try {
            $tenancy->tenant($hostname->website);

            // Verificar que el cupón exista en el tenant (mensaje más útil
            // que el genérico de PromotionEngine cuando el código no existe)
            $coupon = \App\Models\Tenant\Coupon::query()
                ->where('code', $code)
                ->where('active', true)
                ->first();
            if (!$coupon) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cupón no válido para esta tienda.',
                ], 422);
            }

            $result = \App\Services\Tenant\PromotionEngine::make($cartLines, $subtotal)
                ->withCoupon($code)
                ->withChannel(null, 'marketplace')
                ->calculate(false);

            $discount = (float) ($result['total_discount'] ?? 0);
            if ($discount <= 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'El cupón no aplica para los productos en tu carrito.',
                ], 422);
            }

            // Persistir en sesión para que sobreviva navegación/recarga.
            // Re-validamos server-side igual al confirmar el pedido.
            $this->cart->applyCoupon($hostnameId, $code, $discount);

            return response()->json([
                'success'        => true,
                'code'           => $code,
                'discount'       => round($discount, 2),
                'final_total'    => round(max(0, $subtotal - $discount), 2),
                'original_total' => round($subtotal, 2),
                'message'        => 'Cupón aplicado: -S/ ' . number_format($discount, 2),
            ]);
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        } catch (\Throwable $e) {
            \Log::warning('[MarketplaceCheckout::validateCoupon] failed', [
                'hostname_id' => $hostnameId,
                'code'        => $code,
                'error'       => $e->getMessage(),
            ]);
            return response()->json([
                'success' => false,
                'message' => 'No se pudo validar el cupón. Intenta de nuevo.',
            ], 500);
        } finally {
            $tenancy->tenant($originalTenant ?: null);
        }
    }

    /**
     * Quitar un cupón aplicado a una tienda. El cliente cambia de opinión o
     * cambió los items y ya no quiere ese código.
     */
    public function removeCoupon(int $hostnameId)
    {
        $this->cart->removeCoupon($hostnameId);
        return response()->json(['success' => true]);
    }

    /**
     * Oficinas de Shalom en la ciudad que eligió el comprador (provincia).
     * El checkout solo conoce NOMBRES (departamento / provincia / distrito):
     * se buscan las oficinas de esa provincia y primero las del distrito; si
     * la provincia no tiene ninguna, las del departamento. Público y cacheable.
     */
    public function agencyOffices(Request $request)
    {
        $fold = static fn ($v) => mb_strtoupper(trim((string) preg_replace('/\s+/u', ' ',
            strtr(\Illuminate\Support\Str::ascii((string) $v), ["'" => '']))));
        $dep  = $fold($request->query('dep'));
        $prov = $fold($request->query('prov'));
        $dist = $fold($request->query('dist'));
        if ($dep === '' || $prov === '') {
            return response()->json(['offices' => [], 'scope' => 'none']);
        }

        try {
            $all = \App\Models\System\ShalomAgency::selectable()
                ->get(['ter_id', 'name', 'department', 'province', 'zone', 'address', 'hours']);
        } catch (\Throwable $e) {
            return response()->json(['offices' => [], 'scope' => 'none']);
        }

        $inProv = $all->filter(fn ($a) => $fold($a->department) === $dep && $fold($a->province) === $prov);
        $scope  = 'province';
        $list   = $inProv;
        if ($list->isEmpty()) {
            $list  = $all->filter(fn ($a) => $fold($a->department) === $dep);
            $scope = $list->isEmpty() ? 'none' : 'department';
        }

        $offices = $list
            ->sortBy(fn ($a) => ($dist !== '' && ($fold($a->zone) === $dist || $fold($a->name) === $dist) ? '0' : '1') . $a->name)
            ->take(40)
            ->map(fn ($a) => [
                'id'       => (int) $a->ter_id,
                'name'     => \Illuminate\Support\Str::title(mb_strtolower((string) $a->name)),
                'address'  => (string) $a->address,
                'hours'    => (string) $a->hours,
                'here'     => $dist !== '' && ($fold($a->zone) === $dist || $fold($a->name) === $dist),
            ])->values();

        return response()->json(['offices' => $offices, 'scope' => $scope])
            ->header('Cache-Control', 'public, max-age=1800');
    }

    public function store(Request $request)
    {
        // Honeypot: si rellenan `website` es bot.
        if (trim((string) $request->input('website')) !== '') {
            return redirect()->route('marketplace.cart');
        }

        $data = $request->validate([
            'customer_name'        => 'required|string|max:180',
            'customer_doc_type'    => 'nullable|in:DNI,RUC,CE,Pasaporte',
            'customer_doc_number'  => 'nullable|string|max:20',
            'customer_phone'       => 'required|string|max:40',
            'customer_email'       => 'nullable|email|max:180',
            // Entrega (2026-12-05): «Lima / Callao» con el punto del mapa o
            // «Provincia» con agencia y oficina. En provincia la dirección es
            // opcional: se recoge en la agencia.
            'delivery_mode'        => 'required|in:delivery,agency',
            'delivery_address'     => 'required_if:delivery_mode,delivery|nullable|string|max:500',
            'delivery_lat'         => 'nullable|numeric|between:-19,0',
            'delivery_lng'         => 'nullable|numeric|between:-82,-68',
            'delivery_agency'      => ['required_if:delivery_mode,agency', 'nullable', \Illuminate\Validation\Rule::in(\App\Models\Tenant\ShippingRequest::AGENCIES)],
            'agency_office_id'     => 'nullable|integer',
            'package_agency'       => 'nullable|array',
            'package_agency.*'     => ['nullable', \Illuminate\Validation\Rule::in(\App\Models\Tenant\ShippingRequest::AGENCIES)],
            'delivery_department'  => 'nullable|string|max:80',
            'delivery_province'    => 'nullable|string|max:80',
            'delivery_district'    => 'nullable|string|max:80',
            'delivery_notes'       => 'nullable|string|max:1000',
            'accepts_marketing'    => 'nullable|boolean',
            'website'              => 'nullable|string',
            // Cupones por tienda: { hostname_id => code }. La key es el id
            // numérico del hostname, value el código (el server lo revalida).
            'coupons'              => 'nullable|array',
            'coupons.*'            => 'nullable|string|max:60',
        ]);

        // Mismas reglas que el navegador, ahora también en el servidor (el
        // front se puede saltar): teléfono celular, documento según su tipo y
        // distrito. Los mensajes salen en el mismo cuadro «Revisa estos puntos».
        $phone = MarketplaceCheckoutRules::normalizePhone($data['customer_phone']);
        $docError = MarketplaceCheckoutRules::docError($data['customer_doc_type'] ?? null, $data['customer_doc_number'] ?? null);
        $problems = [];
        if ($phone === null) {
            $problems['customer_phone'] = 'El teléfono debe ser un celular válido de 9 dígitos (empieza en 9).';
        }
        if ($docError !== null) {
            $problems['customer_doc_number'] = $docError;
        }
        if (trim((string) ($data['delivery_district'] ?? '')) === '') {
            $problems['delivery_district'] = $data['delivery_mode'] === 'agency'
                ? 'Escribe la ciudad o distrito de destino y elígelo de la lista.'
                : 'Escribe tu distrito y elígelo de la lista.';
        } else {
            // La modalidad tiene que casar con el destino: Lima/Callao se
            // entrega a domicilio; el resto del país, por agencia.
            $esLima = mb_strtoupper((string) ($data['delivery_province'] ?? '')) === 'LIMA'
                   || mb_strtoupper((string) ($data['delivery_department'] ?? '')) === 'CALLAO';
            if ($data['delivery_mode'] === 'delivery' && !$esLima) {
                $problems['delivery_district'] = 'Ese distrito no es de Lima ni Callao: elige «Provincia» para enviarlo por agencia.';
            } elseif ($data['delivery_mode'] === 'agency' && $esLima) {
                $problems['delivery_district'] = 'Ese distrito es de Lima o Callao: elige «Lima / Callao» para recibirlo en tu dirección.';
            }
        }
        // Oficina de Shalom: se valida contra el catálogo y se guarda su
        // nombre y dirección tal como están ahí (no lo que mande el navegador).
        $office = null;
        if (($data['delivery_mode'] ?? null) === 'agency' && ($data['delivery_agency'] ?? null) === 'Shalom') {
            if (!empty($data['agency_office_id'])) {
                $o = \App\Models\System\ShalomAgency::selectable()->find((int) $data['agency_office_id']);
                if ($o) {
                    $office = ['id' => (int) $o->ter_id, 'name' => \Illuminate\Support\Str::title(mb_strtolower((string) $o->name)), 'address' => (string) $o->address];
                } else {
                    $problems['agency_office_id'] = 'Esa oficina de Shalom ya no está disponible: elige otra.';
                }
            } elseif (\App\Models\System\ShalomAgency::selectable()
                ->whereRaw('UPPER(department) = ?', [mb_strtoupper(\Illuminate\Support\Str::ascii((string) ($data['delivery_department'] ?? '')))])
                ->exists()) {
                $problems['agency_office_id'] = 'Elige la oficina de Shalom donde vas a recoger tu pedido.';
            }
        }
        if ($problems) {
            throw \Illuminate\Validation\ValidationException::withMessages($problems);
        }
        $data['customer_phone'] = $phone;
        if (trim((string) ($data['customer_doc_number'] ?? '')) !== '') {
            $data['customer_doc_number'] = MarketplaceCheckoutRules::normalizeDocNumber(
                $data['customer_doc_type'] ?? null, $data['customer_doc_number']
            );
        }

        // Captura opt-in marketing — sólo si el comprador marcó el checkbox.
        // Sin este consent NO entra a marketing_contacts con flag activo.
        if (!empty($data['accepts_marketing'])) {
            $this->captureMarketingContact($data, $request);
        }

        $result = $this->checkoutService->process([
            'name'        => $data['customer_name'],
            'doc_type'    => $data['customer_doc_type']    ?? null,
            'doc_number'  => $data['customer_doc_number']  ?? null,
            'phone'       => $data['customer_phone'],
            'email'       => $data['customer_email']       ?? null,
            'address'     => trim((string) ($data['delivery_address'] ?? '')) !== ''
                ? $data['delivery_address']
                : ($office ? 'Recojo en agencia ' . $data['delivery_agency'] . ': ' . $office['name'] . ' — ' . $office['address']
                           : 'Recojo en agencia ' . ($data['delivery_agency'] ?? '')),
            'mode'        => $data['delivery_mode'],
            'lat'         => $data['delivery_mode'] === 'delivery' && isset($data['delivery_lat'], $data['delivery_lng']) ? (float) $data['delivery_lat'] : null,
            'lng'         => $data['delivery_mode'] === 'delivery' && isset($data['delivery_lat'], $data['delivery_lng']) ? (float) $data['delivery_lng'] : null,
            'agency'      => $data['delivery_mode'] === 'agency' ? ($data['delivery_agency'] ?? null) : null,
            'office'      => $office,
            'package_agency' => $data['delivery_mode'] === 'agency' ? array_filter((array) ($data['package_agency'] ?? [])) : [],
            'department'  => $data['delivery_department']  ?? null,
            'province'    => $data['delivery_province']    ?? null,
            'district'    => $data['delivery_district']    ?? null,
            'notes'       => $data['delivery_notes']       ?? null,
        ], $request);

        if (!($result['success'] ?? false)) {
            return back()
                ->withInput()
                ->withErrors($result['errors'] ?? ['Error procesando el pedido.']);
        }

        // Atribución: de qué campaña vino este pedido. Se escribe una sola
        // vez, al crearlo, con lo que el middleware mp.attribution guardó en
        // la primera visita. Si no hay origen (tráfico directo) no se escribe
        // nada en vez de rellenar con nulls.
        // Junto al origen se guarda lo que el comprador decidio sobre la
        // medicion: el webhook de la pasarela llega sin sesion y es el unico
        // sitio donde podra consultarlo.
        $attribution = \App\Services\Marketplace\AdsTracking::attributionColumns()
                     + \App\Services\Marketplace\AdsTracking::consentColumn();
        if (!empty($attribution)) {
            try {
                $result['order']->forceFill($attribution)->save();
            } catch (\Throwable $e) {
                // Un fallo de atribución no puede tumbar un pedido ya cobrado.
                \Log::warning('Atribución del pedido no guardada', [
                    'order' => $result['order']->order_number,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Purchase server-side. Sólo si el pedido NO pasa por MercadoPago: con
        // init_point todavía no hay pago, y medir ahí contaría como venta un
        // checkout abandonado en la pasarela. Ese caso lo cubre confirmation()
        // cuando payment_status llega a 'paid'.
        if (empty($result['init_point'])) {
            app(\App\Services\Marketplace\PurchaseConversion::class)
                ->sendOnce($result['order'], $request);
        }

        // Persistimos los order_numbers que esta sesión pagó para que sólo
        // el comprador vea su propia confirmación (mitiga IDOR — los números
        // MP-* son secuenciales y enumerables).
        $placed = collect(session('mp_orders_placed', []));
        $placed = $placed->push($result['order']->order_number)->take(-50)->values()->all();
        session(['mp_orders_placed' => $placed]);

        // Si el checkout creó preferencia MercadoPago, redirigir al init_point
        // de MP en lugar de la pantalla de confirmación. La confirmación se
        // mostrará al cliente cuando MP redirija de vuelta tras el pago.
        if (!empty($result['init_point'])) {
            return redirect()->away($result['init_point']);
        }

        return redirect()->route('marketplace.order.confirmation', [
            'number' => $result['order']->order_number,
        ]);
    }

    /**
     * Endpoint de retorno desde MercadoPago tras pago (success/failure/pending).
     * MP redirige aquí con query params: status, payment_id, external_reference.
     *
     * No confiamos en estos params como verdad — el webhook es el source of
     * truth. Aquí solo mostramos UI apropiada al cliente y redirigimos a la
     * confirmación. El estado real de payment_status se actualiza vía webhook.
     */
    public function paymentReturn(Request $request)
    {
        // Sin pasarela activa esta ruta no tiene razón de ser. Antes seguía
        // viva y, con cualquier número de pedido en `external_reference`,
        // metía ese pedido en la sesión del visitante: podía ver nombre,
        // documento, teléfono y dirección de un comprador ajeno.
        if (!MarketplaceCheckoutService::paymentsEnabled()) {
            abort(404);
        }

        $externalRef  = (string) $request->input('external_reference', '');
        $preferenceId = (string) $request->input('preference_id', '');
        if ($externalRef === '' || $preferenceId === '') {
            return redirect()->route('marketplace.cart')
                ->with('mp_message', 'No se pudo identificar el pedido. Si pagaste, revisa tu correo en unos minutos.');
        }

        // Mercado Pago devuelve el `preference_id` que ESTA orden generó al
        // crear la preferencia; solo quien pasó por la pasarela lo conoce.
        // Si no coincide, no se abre nada.
        $order = MarketplaceOrder::where('order_number', $externalRef)
            ->where('mp_preference_id', $preferenceId)
            ->first();
        if (!$order) {
            return redirect()->route('marketplace.cart')
                ->with('mp_message', 'No se pudo verificar el pago de ese pedido. Si pagaste, revisa tu correo en unos minutos.');
        }

        $placed = collect(session('mp_orders_placed', []));
        if (!$placed->contains($externalRef)) {
            $placed = $placed->push($externalRef)->take(-50)->values()->all();
            session(['mp_orders_placed' => $placed]);
        }

        return redirect()->route('marketplace.order.confirmation', [
            'number' => $externalRef,
        ])->with('mp_status', $request->input('status'));
    }

    /**
     * Webhook IPN de MercadoPago.
     * MP envía POST con body { type: 'payment', data: { id: '12345' } }.
     * Validamos vía API de MP el estado real del pago (NO confiar en body).
     */
    public function paymentWebhook(Request $request)
    {
        \Log::info('[MP Webhook] received', [
            'topic' => $request->input('type') ?? $request->input('topic'),
            'data'  => $request->input('data'),
            'ip'    => $request->ip(),
        ]);

        $type      = $request->input('type', $request->input('topic'));
        $paymentId = (string) ($request->input('data.id') ?? $request->input('id', ''));

        if ($type !== 'payment' || empty($paymentId)) {
            // MP también envía notificaciones de tipo 'merchant_order' que
            // ignoramos — solo procesamos 'payment'. Devolvemos 200 para
            // que MP no reintente.
            return response()->json(['ok' => true, 'ignored' => true], 200);
        }

        try {
            $mp = app(\App\Services\System\MercadoPagoService::class);
            $result = $mp->handleWebhook($paymentId);

            if (!($result['success'] ?? false)) {
                \Log::warning('[MP Webhook] handleWebhook failed', [
                    'payment_id' => $paymentId,
                    'message'    => $result['message'] ?? 'unknown',
                ]);
                return response()->json(['ok' => false, 'message' => $result['message'] ?? 'error'], 200);
            }

            return response()->json([
                'ok'     => true,
                'status' => $result['status'] ?? null,
                'order'  => $result['order']->order_number ?? null,
            ], 200);
        } catch (\Throwable $e) {
            \Log::error('[MP Webhook] exception', [
                'payment_id' => $paymentId,
                'error'      => $e->getMessage(),
            ]);
            // Devolvemos 200 para que MP NO reintente indefinidamente
            // (los errores de configuración nuestros no se resuelven con retries).
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 200);
        }
    }

    /**
     * Permite reintentar el pago de una orden marketplace si payment_status
     * sigue 'unpaid'. Útil cuando el cliente cerró la pestaña antes de pagar.
     */
    public function paymentRetry(string $number)
    {
        if (!MarketplaceCheckoutService::paymentsEnabled()) {
            abort(404);
        }

        $allowedNumbers = collect(session('mp_orders_placed', []));
        if (!$allowedNumbers->contains($number)) {
            abort(403);
        }

        $order = MarketplaceOrder::where('order_number', $number)->firstOrFail();

        if ($order->payment_status === 'paid') {
            return redirect()->route('marketplace.order.confirmation', ['number' => $number])
                ->with('mp_message', 'Esta orden ya está pagada.');
        }

        // Si tiene init_point vigente, reusar
        if (!empty($order->mp_init_point)) {
            return redirect()->away($order->mp_init_point);
        }

        // Si no, regenerar la preferencia
        try {
            $mp = app(\App\Services\System\MercadoPagoService::class);
            $result = $mp->createPreferenceForOrder($order);
            if (!($result['success'] ?? false)) {
                return redirect()->route('marketplace.order.confirmation', ['number' => $number])
                    ->with('mp_message', 'No se pudo iniciar el pago. Contacta soporte.');
            }
            return redirect()->away($result['init_point']);
        } catch (\Throwable $e) {
            return redirect()->route('marketplace.order.confirmation', ['number' => $number])
                ->with('mp_message', 'Error iniciando pago: ' . $e->getMessage());
        }
    }

    /**
     * Inserta o actualiza el contacto en marketing_contacts con consent=true.
     * Idempotente: si ya existe por phone/email, actualiza datos pero respeta
     * un opted_out previo (no lo reactiva sin acción explícita del contacto).
     */
    private function captureMarketingContact(array $data, Request $request): void
    {
        try {
            $phone = $data['customer_phone']  ?? null;
            $email = $data['customer_email']  ?? null;

            if (!$phone && !$email) {
                return;
            }

            $existing = MarketingContact::query()
                ->when($phone, fn ($q) => $q->orWhere('phone', $phone))
                ->when($email, fn ($q) => $q->orWhere('email', $email))
                ->first();

            if ($existing) {
                if ($existing->opted_out) {
                    // Respetar la decisión previa del contacto — no reactivar
                    return;
                }
                $existing->update([
                    'name'              => $existing->name ?: ($data['customer_name'] ?? $existing->name),
                    'phone'             => $phone ?: $existing->phone,
                    'email'             => $email ?: $existing->email,
                    'consent_marketing' => true,
                    'consent_at'        => $existing->consent_at ?: now(),
                    'consent_source'    => $existing->consent_source ?: 'checkout',
                ]);
                return;
            }

            MarketingContact::create([
                'name'              => $data['customer_name'] ?? null,
                'phone'             => $phone,
                'email'             => $email,
                'consent_marketing' => true,
                'consent_source'    => 'checkout',
                'source'            => 'marketplace_checkout',
            ]);
        } catch (\Throwable $e) {
            // Capturar contact NO debe romper el checkout
            \Log::warning('captureMarketingContact failed', ['error' => $e->getMessage()]);
        }
    }

    public function confirmation(string $number, Request $request)
    {
        // Mitigación IDOR: sólo deja ver la confirmación a:
        //   1) la sesión que generó el pedido (vía store() arriba), o
        //   2) un SuperAdmin autenticado (guard 'admin') — para soporte, o
        //   3) el marketplace_user logueado que es DUEÑO del pedido.
        // Los order_numbers MP-* son secuenciales y enumerables; sin esta guarda,
        // cualquiera con un número válido vería los datos personales del comprador.
        // BUG previo: usabamos $request->user() (guard default 'web'); al agregar
        // guard 'marketplace' eso devolvia ANY comprador logueado, permitiendole
        // ver ordenes ajenas.
        $order = MarketplaceOrder::query()
            ->with(['items.listing', 'tenantOrders'])
            ->where('order_number', $number)
            ->firstOrFail();

        $allowedNumbers = collect(session('mp_orders_placed', []));
        $isOwner   = $allowedNumbers->contains($number);
        $isStaff   = Auth::guard('admin')->check();
        $mktUser   = Auth::guard('marketplace')->user();
        $isMktOwner = $mktUser && $order->marketplace_user_id === $mktUser->id;
        //   4) el enlace con token que va en el correo/WhatsApp
        //      (MarketplaceOrder::publicUrl): 48 caracteres aleatorios, asi
        //      que no se enumera; vale desde cualquier dispositivo.
        $isTokenOwner = $order->acceptsToken($request->query('t'));

        if (!$isOwner && !$isStaff && !$isMktOwner && !$isTokenOwner) {
            abort(403);
        }

        // Quien entro por token puede seguir navegando sin el ?t= en esta sesion.
        if ($isTokenOwner && !$isOwner) {
            session()->put('mp_orders_placed', $allowedNumbers->push($number)->unique()->values()->all());
        }

        $itemsByStore = $order->items->groupBy('hostname_id');
        $subOrders    = $order->tenantOrders->keyBy('hostname_id');

        // Pagado por MercadoPago: el Purchase no se pudo mandar en store()
        // porque entonces no había pago. Es idempotente, así que no dobla con
        // el de contra entrega.
        if (($order->payment_status ?? null) === 'paid') {
            app(\App\Services\Marketplace\PurchaseConversion::class)
                ->sendOnce($order, $request);
        }

        // Purchase del navegador. Lleva event_id sembrado con el número de
        // pedido — el mismo que calcula el envío server-side — para que la
        // plataforma deduplique en vez de contar la venta dos veces.
        $adsPurchasePayload = \App\Services\Marketplace\AdsTracking::payload(
            'purchase',
            $order->items->map(fn ($i) => [
                'content_id'   => \App\Services\Marketplace\AdsTracking::catalogId($i->listing_id),
                'content_name' => (string) $i->title,
                'quantity'     => (int) $i->quantity,
                'price'        => round((float) $i->unit_price, 2),
            ])->values()->all(),
            (float) $order->total,
            $order->order_number
        );

        // Un «paquete» por tienda, con lo que el comprador necesita saber:
        // quien lo envia (nombre, no el dominio), como contactarla y cuanto
        // cuesta el envio a SU destino. Los datos de la tienda salen de la
        // ficha publicada; si el producto ya no esta, de cualquier otra suya.
        $zona = (mb_strtoupper((string) $order->delivery_province) === 'LIMA'
                 || mb_strtoupper((string) $order->delivery_department) === 'CALLAO') ? 'lima' : 'province';
        $conDestino = (bool) $order->delivery_district;
        $packages = $itemsByStore->map(function ($items, $hostnameId) use ($subOrders, $zona, $conDestino) {
            $sub = $subOrders->get($hostnameId);
            $listing = $items->pluck('listing')->filter()->first()
                ?: \App\Models\System\MarketplaceListing::where('hostname_id', $hostnameId)->latest('updated_at')->first();
            $subtotal = (float) $items->sum('total');
            $discount = (float) ($sub?->discount_amount ?? 0);
            $wa = preg_replace('/\D+/', '', (string) ($listing->seller_whatsapp ?? ''));
            if ($wa !== '' && strlen($wa) === 9) {
                $wa = '51' . $wa;
            }

            return (object) [
                'name'     => html_entity_decode((string) ($listing?->seller_display ?: $items->first()->tenant_fqdn), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'logo'     => $listing->tenant_logo_url ?? null,
                'store'    => $listing?->subdomain ? route('marketplace.tenant', $listing->subdomain) : null,
                'whatsapp' => $wa ?: null,
                'items'    => $items,
                'status'   => $sub->status ?? 'pending',
                // Lo que hizo la tienda con el paquete (confirmado, preparando,
                // enviado con guía...): lo escribe SyncMarketplaceSubOrderState.
                'label'    => $sub ? $sub->buyerStatusLabel() : ['Avisando a la tienda…', 'is-wait'],
                'tracking' => $sub?->tracking_url,
                'coupon'   => $sub?->coupon_code,
                'discount' => $discount,
                'total'    => max(0, $subtotal - $discount),
                'ship'     => $conDestino
                    ? \App\Services\Marketplace\ShippingSummaryText::forZone($listing->shipping ?? null, $zona, $subtotal)
                    : null,
                // Cómo pagarle a esta tienda (nadie cobra en el marketplace).
                'pay'      => \App\Services\Marketplace\PaymentSummaryText::instructions(
                    \App\Services\Marketplace\PaymentSummaryText::from(is_array($listing->shipping ?? null) ? $listing->shipping : null)
                ),
                'pay_notes' => \App\Services\Marketplace\PaymentSummaryText::from(is_array($listing->shipping ?? null) ? $listing->shipping : null)['notes'] ?? null,
            ];
        })->values();

        return view('marketplace.order_confirmation', compact(
            'order', 'itemsByStore', 'subOrders', 'adsPurchasePayload', 'packages'
        ));
    }
}
