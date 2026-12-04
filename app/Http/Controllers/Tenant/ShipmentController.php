<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Tenant\Catalogs\Department;
use App\Models\Tenant\Catalogs\District;
use App\Models\Tenant\Catalogs\Province;
use App\Services\Tenant\UbigeoSearch;
use App\Models\System\ShalomAgency;
use App\Services\System\ShalomAgencyCatalog;
use App\Models\System\MarketplaceListing;
use App\Models\Tenant\Raffle;
use App\Models\Tenant\RaffleParticipant;
use App\Models\Tenant\Company;
use App\Models\Tenant\ShippingAuditLog;
use App\Models\Tenant\ShippingPrintBatch;
use App\Models\Tenant\ShippingPrintEvent;
use App\Models\Tenant\ShippingPayment;
use App\Models\Tenant\ShippingRequest;
use App\Models\Tenant\ShippingSetting;
use App\Services\Tenant\OrderPaymentSync;
use App\Services\Tenant\PaymentVerification;
use App\Services\Tenant\ShippingBatchService;
use Hyn\Tenancy\Environment;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * Registro y Control de Envíos (panel del tenant).
 *
 * - Formulario PÚBLICO: el cliente registra sus datos → estado "pendiente".
 * - Panel del encargado: lista/filtra los paquetes, sube la guía de envío
 *   (cambia a "enviado") e imprime el rótulo.
 */
class ShipmentController extends Controller
{
    // Los mismos traits que usa SaleNotePaymentController: destinos de pago,
    // asiento en Finanzas y adjunto del voucher.
    use \Modules\Finance\Traits\FinanceTrait;
    use \Modules\Finance\Traits\FilePaymentTrait;

    /** Filtros rápidos del tablero. */
    private const FILTERS = [
        'todos', 'sin-guia', 'con-guia', 'pendientes', 'enviados-hoy',
        // Rediseño logístico: por modalidad y por etapa del ciclo.
        'lima', 'provincias', 'recojo',
        'listos-imprimir', 'impresos', 'despachados', 'entregados', 'anulados',
    ];

    /** Etiquetas de los filtros rápidos, en el orden en que se muestran. */
    public const FILTER_LABELS = [
        'todos'           => 'Todos',
        'lima'            => 'Lima',
        'provincias'      => 'Provincias',
        'recojo'          => 'Recojo en tienda',
        'pendientes'      => 'Pendientes',
        'listos-imprimir' => 'Listos para imprimir',
        'impresos'        => 'Impresos',
        'despachados'     => 'Despachados',
        'entregados'      => 'Entregados',
        'anulados'        => 'Anulados',
    ];

    // ── Envío DENTRO del pedido (Gestión de Pedidos unificada) ─────────────
    //
    // El pedido es la entidad principal: estos dos endpoints son los que usa la
    // pestaña "Envío" del detalle del pedido. Reutilizan la misma validación
    // por modalidad que el panel clásico — un envío creado desde el pedido y
    // uno creado desde /registro-envio quedan idénticos salvo por `order_id`.

    /**
     * Estado logístico del pedido: el envío si ya existe, o el prellenado con
     * los datos que el pedido ya conoce si todavía no.
     *
     * GET /orders/{order}/envio
     */
    public function orderShipmentShow(\App\Models\Tenant\Order $order)
    {
        // El tenant puede no tener el módulo instalado (`shipping:install`):
        // se responde con un mensaje accionable, no con un error de SQL.
        if (!ShippingRequest::moduleInstalled()) {
            return response()->json([
                'success' => false,
                'message' => 'Este negocio no tiene activado el módulo de Envíos.',
            ], 422);
        }

        $linker   = app(\App\Services\Tenant\OrderShipmentLinker::class);
        $shipment = $linker->current($order);
        $setting  = ShippingSetting::current();

        return response()->json([
            'order' => [
                'id'            => $order->id,
                'code'          => $linker->orderCode($order),
                'total'         => (float) $order->total,
                'shipping_cost' => $order->shipping_cost !== null ? (float) $order->shipping_cost : null,
                'status_order_id' => $order->status_order_id,
                'channel'       => optional($order->channel)->name,
            ],
            // `exists` distingue "hay que crearlo" de "hay que editarlo": es lo
            // que decide si el botón dice "Configurar envío" o "Editar envío".
            'exists'   => (bool) $shipment,
            'shipment' => $shipment ? $this->orderShipmentPayload($shipment, $setting) : null,
            'prefill'  => $shipment ? null : $linker->prefill($order),
            'catalogs' => [
                'delivery_types' => ShippingRequest::DELIVERY_TYPES,
                'statuses'       => ShippingRequest::STATUSES,
                'agencies'       => ShippingRequest::AGENCIES,
                'doc_types'      => ShippingRequest::DOC_TYPES,
                'departments'    => Department::orderBy('description')->get(['id', 'description']),
            ],
        ]);
    }

    /**
     * Crea o actualiza el envío del pedido.
     *
     * POST /orders/{order}/envio
     *
     * Idempotente por diseño: si el pedido ya tiene envío vigente se ACTUALIZA
     * ese, nunca se crea un segundo. Es la misma regla que ya aplicaba
     * `store()`, ahora servida desde el pedido.
     */
    public function orderShipmentStore(Request $request, \App\Models\Tenant\Order $order)
    {
        if (!ShippingRequest::moduleInstalled()) {
            return response()->json([
                'success' => false,
                'message' => 'Este negocio no tiene activado el módulo de Envíos.',
            ], 422);
        }

        // Configurar un envio a un pedido anulado es crear trabajo logistico
        // para algo que ya no se va a entregar. Pero si lo anulado es el ENVIO
        // y el pedido sigue vivo, crear uno nuevo es EXACTAMENTE como se
        // corrige un envio mal hecho: por eso aqui va el guard logistico.
        if ($motivo = $order->motivoBloqueoLogistico()) {
            return response()->json(['success' => false, 'message' => $motivo], 422);
        }

        $linker = app(\App\Services\Tenant\OrderShipmentLinker::class);
        $data   = $this->validateShipment($request);

        // El pedido de la URL manda: un `order_id` en el cuerpo no puede
        // reasignar el envío a otro pedido.
        unset($data['order_id']);

        $existing = $linker->current($order);

        // Cambiar de modalidad NO es escribir un campo. `ensure()` haria un
        // `fill()` en crudo y se saltaria dos cosas que si aplica el panel de
        // Envios: el bloqueo cuando el envio ya esta en un lote impreso, y la
        // cascada que limpia los datos de la modalidad vieja —agencia, guia,
        // coordenadas— y recalcula la prioridad.
        //
        // Sin esto, desde Pedidos se podia pasar un envio a «recojo en tienda»
        // dejandole la agencia y el numero de guia puestos, y saltarse el lote.
        if ($existing
            && !empty($data['delivery_type'])
            && $data['delivery_type'] !== $existing->delivery_type) {

            $cambio = $this->changeModality(
                new Request([
                    'delivery_type' => $data['delivery_type'],
                    'reason'        => 'Cambio de modalidad desde el pedido #' . $linker->orderCode($order),
                    'force'         => $request->boolean('force'),
                ]),
                $existing
            );

            $error = optional($cambio->getSession())->get('error');

            if ($error) {
                return response()->json(['success' => false, 'message' => $error], 422);
            }

            $existing->refresh();
        }

        // Qué había antes, para que la bitácora diga QUÉ cambió (la oficina de
        // Shalom sobre todo: sin esto no se sabía si el cliente no la eligió).
        $vigilados = ['shipping_agency', 'agency_office_name', 'district_id', 'shipping_destination', 'full_name', 'phone', 'dni', 'reference'];
        $antes = $existing ? $existing->only($vigilados) : [];

        $shipment = $linker->ensure($order, $data);

        if ($existing) {
            $despues = $shipment->fresh()->only($vigilados);
            $cambios = collect($vigilados)->filter(fn ($k) => (string) ($antes[$k] ?? '') !== (string) ($despues[$k] ?? ''))->values();
            ShippingAuditLog::log(
                ShippingAuditLog::ACTION_EDIT,
                $shipment->id,
                $cambios->count() === 1 ? $cambios->first() : ($cambios->count() ? 'varios' : null),
                $cambios->count() ? $cambios->map(fn ($k) => $k . ': ' . ($antes[$k] ?? '—'))->implode(' · ') : null,
                $cambios->count() ? $cambios->map(fn ($k) => $k . ': ' . ($despues[$k] ?? '—'))->implode(' · ') : null,
                'Datos de envío actualizados desde el pedido #' . $linker->orderCode($order)
            );
        }

        return response()->json([
            'success'  => true,
            'created'  => !$existing,
            'message'  => $existing
                ? "Envío {$shipment->shipment_code} actualizado."
                : "Envío {$shipment->shipment_code} configurado para el pedido #" . $linker->orderCode($order),
            'shipment' => $this->orderShipmentPayload($shipment->fresh(), ShippingSetting::current()),
        ]);
    }

    /**
     * Guarda SOLO el contenido del paquete del envío de un pedido.
     *
     * POST /orders/{order}/envio/contenido
     *
     * Existe porque `orderShipmentStore` valida el envío entero —destino,
     * agencia, documento, ubigeo— y aquí solo se toca el texto del bulto. Con
     * aquel, guardar dos renglones exigiría reenviar el formulario completo, y
     * cualquier campo que el editor de productos no conozca se perdería.
     *
     * `package_content` NO es una linea de venta: es lo que se imprime en el
     * rotulo para que la agencia sepa que lleva la caja. No tiene item_id, no
     * mueve stock y no se factura. Por eso vive en el envio y no en
     * `orders.items`.
     */
    public function orderShipmentContent(Request $request, \App\Models\Tenant\Order $order)
    {
        if (!ShippingRequest::moduleInstalled()) {
            return response()->json([
                'success' => false,
                'message' => 'Este negocio no tiene activado el módulo de Envíos.',
            ], 422);
        }

        // El PEDIDO anulado bloquea igual que el envio anulado. Son dos cosas
        // distintas y antes solo se miraba la segunda: sobre un pedido anulado
        // con envio vigente se podia seguir editando el contenido del paquete,
        // y se guardaba.
        if ($motivo = $order->motivoBloqueoModificacion()) {
            return response()->json(['success' => false, 'message' => $motivo], 422);
        }

        $shipment = app(\App\Services\Tenant\OrderShipmentLinker::class)->current($order);

        if (!$shipment) {
            return response()->json([
                'success' => false,
                'message' => 'Este pedido todavía no tiene envío configurado, '
                    . 'que es donde vive el contenido del paquete.',
            ], 422);
        }

        if ($bloqueo = $this->blockIfCancelled($shipment, $request)) {
            return $bloqueo;
        }

        $data = $request->validate([
            'package_content' => ['present', 'nullable', 'string', 'max:2000'],
        ], [], ['package_content' => 'contenido del paquete']);

        $antes = (string) $shipment->package_content;
        $nuevo = (string) ($data['package_content'] ?? '');

        if ($antes !== $nuevo) {
            $shipment->forceFill(['package_content' => $nuevo !== '' ? $nuevo : null])->save();

            ShippingAuditLog::log(
                ShippingAuditLog::ACTION_EDIT,
                $shipment->id,
                'package_content',
                $antes,
                $nuevo,
                'Contenido del paquete editado desde los productos del pedido'
            );
        }

        return response()->json([
            'success'       => true,
            'message'       => 'Contenido del paquete guardado.',
            'content_lines' => $shipment->fresh()->contentLines(),
        ]);
    }

    /**
     * Serialización del envío para la pestaña del pedido.
     * Incluye lo derivado (etiquetas, antigüedad, bloqueos) para que el Vue no
     * tenga que reimplementar reglas que ya viven en PHP.
     */
    private function orderShipmentPayload(ShippingRequest $s, ShippingSetting $setting): array
    {
        $aging = $s->aging($setting->max_days, (bool) ($setting->aging_skip_holidays ?? true));

        return array_merge($s->toArray(), [
            'delivery_label'  => $s->delivery_label,
            'delivery_short'  => $s->delivery_short,
            'delivery_meta'   => $s->delivery_meta,
            'status_label'    => ShippingRequest::STATUSES[$s->status] ?? $s->status,
            'status_flow'     => ShippingRequest::statusOrderFor($s->delivery_type),
            'batch_label'     => $s->batch_label,
            'priority_label'  => $s->priority_label,
            'is_pickup'       => $s->is_pickup,
            'is_paid'         => $s->is_paid,
            'paid_total'      => $s->paid_total,
            // Cobro: el mismo concepto que en el panel de Envios, para que las
            // dos pantallas no cuenten cosas distintas.
            'amount_due'      => $s->amount_to_collect,
            'pending_total'   => $s->pending_total,
            'is_fully_paid'   => $s->is_fully_paid,
            'aging'           => $aging,
            'aging_meta'      => $aging['level'] !== null ? ShippingRequest::AGING_META[$aging['level']] : null,
            'locked_by_batch' => $s->isLockedByBatch(),
            'guide_url'       => $s->shipping_guide_path ? url('registro-envio/' . $s->id . '/guia') : null,
        ]);
    }

    /**
     * Crea un lote de impresión a partir de una selección de PEDIDOS.
     *
     * POST /orders/print-batch
     *
     * El operador selecciona pedidos —que es lo que ve en su pantalla— y aquí
     * se traducen a sus envíos vigentes antes de llamar al mismo servicio de
     * lotes de siempre. Las tablas `shipping_print_batches` /
     * `shipping_print_events` no cambian: cambia únicamente desde dónde se
     * inicia la operación.
     */
    public function orderPrintBatch(Request $request)
    {
        if (!ShippingRequest::moduleInstalled()) {
            return response()->json([
                'success' => false,
                'message' => 'Este negocio no tiene activado el módulo de Envíos.',
            ], 422);
        }

        $request->validate([
            'order_ids' => ['required'],
            'format'    => ['nullable', 'in:sticker,a5,a4'],
            'notes'     => ['nullable', 'string', 'max:255'],
        ]);

        $orderIds = is_array($request->input('order_ids'))
            ? $request->input('order_ids')
            : explode(',', (string) $request->input('order_ids'));

        $orderIds = collect($orderIds)->map(fn($x) => (int) trim($x))->filter()->unique();

        // Tope por lote. Se avisa en vez de recortar en silencio: antes el
        // pedido 201 en adelante desaparecía sin que nadie lo supiera.
        $overLimit = max(0, $orderIds->count() - 200);
        $orderIds  = $orderIds->take(200);

        $shipments = ShippingRequest::whereIn('order_id', $orderIds)
            ->vigente()
            ->pluck('id', 'order_id');

        // Los pedidos sin envío no pueden entrar a un lote: no hay a qué
        // ponerle rótulo. Se informan por separado para que el operador sepa
        // qué le falta configurar, en vez de ver un lote más corto sin motivo.
        $withoutShipment = $orderIds->diff($shipments->keys())->values();

        if ($shipments->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'Ninguno de los pedidos seleccionados tiene envío configurado.',
                'orders_without_shipment' => $withoutShipment,
            ], 422);
        }

        $result = (new ShippingBatchService())->createBatch(
            $shipments->values()->all(),
            $request->input('format', 'a4'),
            $request->input('notes')
        );

        if (!$result['batch']) {
            $detail = collect($result['skipped'])->map(fn($why, $code) => "{$code}: {$why}")->implode(' · ');

            return response()->json([
                'success' => false,
                'message' => 'No se pudo crear el lote. ' . ($detail ?: 'Ningún envío es elegible.'),
                'skipped' => $result['skipped'],
                'orders_without_shipment' => $withoutShipment,
            ], 422);
        }

        return response()->json([
            'success'   => true,
            'batch_id'  => $result['batch']->id,
            'batch_code'=> $result['batch']->code,
            'added'     => $result['added'],
            'skipped'   => $result['skipped'],
            'orders_without_shipment' => $withoutShipment,
            'over_limit'=> $overLimit,
            // Primero la revisión de bultos y tamaños; desde ahí se imprime.
            'print_url' => route('shipments.print_review', ['batch' => $result['batch']->id]),
            'message'   => "Lote {$result['batch']->code} creado con {$result['added']} envío(s).",
        ]);
    }

    // ── Panel del encargado ────────────────────────────────────────────────

    /**
     * Construye la consulta de la lista aplicando TODOS los filtros del panel
     * (filtro, orden, fecha/rango, tipo, prioridad, grupo de estado, búsqueda).
     * Rellena $ctx con las variables derivadas para que la reusen index() y
     * export() sin duplicar la lógica.
     */
    /**
     * Lee un parámetro del panel SIEMPRE como texto.
     *
     * Los filtros llegan por querystring y basta con que alguien recorte mal
     * una URL (o el navegador reenvíe `type[]=`) para que un array llegue a
     * `strtotime()` / `array_key_exists()` y reviente con un 500. El panel se
     * refresca por AJAX y ese 500 se veía como "el filtro no hace nada" o,
     * tras el reintento, como una salida de sesión.
     */
    private function strParam(Request $request, string $key, string $default = ''): string
    {
        $value = $request->input($key, $default);
        if (is_array($value)) {
            $value = reset($value);
        }
        if (is_bool($value) || is_null($value)) {
            return $default;
        }
        return is_scalar($value) ? trim((string) $value) : $default;
    }

    /**
     * Normaliza los campos de dinero del request antes de validarlos.
     *
     * El operador escribe "20", "20.00", "S/ 20" o "20,50" según el teclado y
     * la costumbre. `numeric` rechaza la coma y el símbolo, y el mensaje que
     * llega ("no es un número") no ayuda a entender que solo sobraba un signo.
     */
    private function normalizeMoneyInput(Request $request, array $keys): void
    {
        foreach ($keys as $key) {
            if (!$request->has($key)) {
                continue;
            }

            $raw = $this->strParam($request, $key);
            if ($raw === '') {
                continue;
            }

            // Fuera el símbolo de moneda y los espacios (incluido el duro).
            $clean = str_replace(['S/', 's/', ' ', "\xc2\xa0"], '', $raw);

            // Una sola coma y sin puntos = separador decimal ("20,50").
            // En cualquier otro caso las comas son separadores de miles.
            if (substr_count($clean, ',') === 1 && strpos($clean, '.') === false) {
                $clean = str_replace(',', '.', $clean);
            } else {
                $clean = str_replace(',', '', $clean);
            }

            $request->merge([$key => $clean]);
        }
    }

    private function buildListQuery(Request $request, array &$ctx): \Illuminate\Database\Eloquent\Builder
    {
        $filter = $this->strParam($request, 'filter', 'todos');
        if (!in_array($filter, self::FILTERS, true)) {
            $filter = 'todos';
        }

        // Parámetros del semáforo de prioridad (plazo en días hábiles).
        $setting  = ShippingSetting::current();
        $maxDays  = $setting->max_days;
        $skipHol  = (bool) ($setting->aging_skip_holidays ?? true);
        $closed   = ShippingRequest::CLOSED_STATUSES;

        // Orden: recientes (default), antiguos, o PRIORIDAD (más vencidos primero,
        // empujando al final los ya despachados/entregados/anulados).
        $sortIn = $this->strParam($request, 'sort');
        $sort   = in_array($sortIn, ['oldest', 'priority'], true) ? $sortIn : 'recent';
        $query = ShippingRequest::query();
        if ($sort === 'priority') {
            $ph = implode(',', array_fill(0, count($closed), '?'));
            $query->orderByRaw("CASE WHEN status IN ($ph) THEN 1 ELSE 0 END asc", $closed)
                  ->orderBy('created_at')->orderBy('id');
        } elseif ($sort === 'oldest') {
            $query->orderBy('created_at')->orderBy('id');
        } else {
            $query->orderByDesc('created_at')->orderByDesc('id');
        }

        switch ($filter) {
            case 'sin-guia':     $query->withoutGuide();  break;
            case 'con-guia':     $query->withGuide();     break;
            case 'pendientes':   $query->pending();       break;
            case 'enviados-hoy': $query->sentToday();     break;

            // ── Filtros rápidos del rediseño logístico ──────────────────
            case 'lima':
                $query->where('delivery_type', ShippingRequest::DELIVERY_DOMICILIO); break;
            case 'provincias':
                $query->where('delivery_type', ShippingRequest::DELIVERY_AGENCIA); break;
            case 'recojo':
                $query->where('delivery_type', ShippingRequest::DELIVERY_TIENDA); break;

            case 'listos-imprimir':
                // Sin lote, no anulados y que sí generen rótulo de transporte.
                $query->whereNull('print_batch_id')
                      ->where('status', '!=', ShippingRequest::STATUS_ANULADO)
                      ->where('delivery_type', '!=', ShippingRequest::DELIVERY_TIENDA);
                break;
            case 'impresos':
                $query->whereNotNull('printed_at'); break;
            case 'despachados':
                $query->whereIn('status', [
                    ShippingRequest::STATUS_DESPACHADO,
                    ShippingRequest::STATUS_EN_AGENCIA,
                    ShippingRequest::STATUS_EN_RUTA,
                    ShippingRequest::STATUS_EN_CAMINO,
                    'enviado',
                ]); break;
            case 'entregados':
                $query->where('status', ShippingRequest::STATUS_ENTREGADO); break;
            case 'anulados':
                $query->where('status', ShippingRequest::STATUS_ANULADO); break;
        }

        // Los anulados no aparecen mezclados con la operación viva salvo que
        // se pidan expresamente (filtro 'anulados' o búsqueda por código).
        if (!in_array($filter, ['anulados', 'todos'], true)) {
            $query->where('status', '!=', ShippingRequest::STATUS_ANULADO);
        }

        // Filtro por fecha de registro: un solo selector de RANGO (hoy, ayer,
        // últimos 7/30 días, este mes, mes pasado) que se traduce a desde/hasta.
        // Se conserva el soporte de from/to explícitos por compatibilidad.
        $range = $this->strParam($request, 'range');
        $from  = $this->strParam($request, 'from');
        $to    = $this->strParam($request, 'to');
        if (in_array($range, ['hoy', 'ayer', '7dias', '30dias', 'mes', 'mes_pasado'], true)) {
            $hoy = now();
            switch ($range) {
                case 'hoy':        $from = $to = $hoy->toDateString(); break;
                case 'ayer':       $from = $to = $hoy->copy()->subDay()->toDateString(); break;
                case '7dias':      $from = $hoy->copy()->subDays(6)->toDateString();  $to = $hoy->toDateString(); break;
                case '30dias':     $from = $hoy->copy()->subDays(29)->toDateString(); $to = $hoy->toDateString(); break;
                case 'mes':        $from = $hoy->copy()->startOfMonth()->toDateString(); $to = $hoy->toDateString(); break;
                case 'mes_pasado':
                    $lm   = $hoy->copy()->subMonthNoOverflow();
                    $from = $lm->copy()->startOfMonth()->toDateString();
                    $to   = $lm->copy()->endOfMonth()->toDateString();
                    break;
            }
        } else {
            $range = null;
            // Rango manual (del día X al día Y): si el usuario los eligió al
            // revés, los ordenamos para que igual muestre el periodo esperado.
            if ($from && $to && strtotime($from) && strtotime($to) && strtotime($from) > strtotime($to)) {
                [$from, $to] = [$to, $from];
            }
        }
        if ($from && strtotime($from)) {
            $query->whereDate('created_at', '>=', date('Y-m-d', strtotime($from)));
        }
        if ($to && strtotime($to)) {
            $query->whereDate('created_at', '<=', date('Y-m-d', strtotime($to)));
        }

        // Filtro por modalidad de entrega (Lima / Provincia / Recojo en tienda).
        $type = $this->strParam($request, 'type');
        if ($type !== '' && array_key_exists($type, ShippingRequest::DELIVERY_TYPES)) {
            $query->where('delivery_type', $type);
        }

        // Filtro por lote de impresión.
        $batchId = (int) $this->strParam($request, 'lote');
        if ($batchId > 0) {
            $query->where('print_batch_id', $batchId);
        }

        // Filtro por prioridad (antigüedad en días hábiles): 'urgentes' = naranja
        // + rojo (≥ max-1 días), 'vencidos' = rojo (≥ max días). Solo envíos
        // abiertos. Se traduce a un corte de fecha de calendario (SQL-friendly).
        $priIn = $this->strParam($request, 'pri');
        $pri   = in_array($priIn, ['urgentes', 'vencidos'], true) ? $priIn : null;
        if ($pri) {
            $k = $pri === 'vencidos' ? $maxDays : max(1, $maxDays - 1);
            $cutoff = ShippingRequest::agingCutoff($k, $skipHol)->toDateString();
            $query->agedBefore($cutoff)
                  ->whereNotIn('status', $closed);
        }

        // Grupos de estado para las tarjetas de métricas (incluyen valores legados
        // y los estados del flujo de motorizado: asignado_motorizado, en_camino).
        $groups = [
            'confirmar'  => ['recibido', 'pendiente'],
            'preparar'   => ['embalando', 'listo', 'confirmado', 'preparando', 'asignado_motorizado'],
            'transito'   => ['en_agencia', 'enviado', 'despachado', 'en_ruta', 'en_camino'],
            'entregados' => ['entregado'],
            'cancelados' => ['anulado'],
            // Claves antiguas (enlaces guardados) — no se muestran como pestaña.
            'embalaje'   => ['confirmado', 'preparando', 'embalando'],
            'despacho'   => ['embalando', 'despachado', 'listo', 'asignado_motorizado'],
        ];
        $group = $this->strParam($request, 'group');

        // Vista por defecto = "bandeja de entrada": solo los pedidos que entran
        // (recién registrados). Solo se aplica si el usuario no pidió otra cosa.
        $hasExplicit = $request->filled('group') || $request->filled('q')
            || $request->filled('from') || $request->filled('to') || $request->filled('range')
            || $request->filled('type') || $request->filled('pri') || $filter !== 'todos';
        if (!$hasExplicit) {
            $group = 'confirmar';
        }

        if ($group && $group !== 'todos' && isset($groups[$group])) {
            $query->whereIn('status', $groups[$group]);
        }

        $q = $this->strParam($request, 'q');
        if ($q !== '') {
            // El DNI/RUC y el celular son la forma natural de buscar a un
            // cliente ("me llama el 987..., que tenia un envio"), y faltaban
            // los dos. Se limpian los separadores para que "73.964.630" o
            // "978 995 189" tambien encuentren.
            $qNum = preg_replace('/\D+/', '', $q);

            $query->where(function ($w) use ($q, $qNum) {
                $w->where('full_name', 'like', "%{$q}%")
                  ->orWhere('shipment_code', 'like', "%{$q}%")
                  ->orWhere('tracking_number', 'like', "%{$q}%")
                  ->orWhere('destination_city', 'like', "%{$q}%")
                  ->orWhere('shipping_agency', 'like', "%{$q}%")
                  ->orWhere('dni', 'like', "%{$q}%")
                  ->orWhere('phone', 'like', "%{$q}%");

                if ($qNum !== '' && $qNum !== $q) {
                    $w->orWhere('dni', 'like', "%{$qNum}%")
                      ->orWhere('phone', 'like', "%{$qNum}%");
                }
            });
        }

        // Normalizar a null lo que la vista usa para pintar chips activos.
        $type  = ($type !== '' && array_key_exists($type, ShippingRequest::DELIVERY_TYPES)) ? $type : null;
        $group = $group !== '' ? $group : null;
        $from  = $from !== '' ? $from : null;
        $to    = $to !== '' ? $to : null;

        $requirePayment     = (bool) $setting->require_payment;
        $requirePaymentCode = (bool) $setting->require_payment_code;
        $ctx = compact('filter', 'sort', 'range', 'from', 'to', 'type', 'pri',
            'group', 'groups', 'maxDays', 'skipHol', 'closed', 'q',
            'requirePayment', 'requirePaymentCode');

        return $query;
    }

    public function index(Request $request)
    {
        $ctx   = [];
        $query = $this->buildListQuery($request, $ctx);
        [$filter, $sort, $range, $from, $to, $type, $pri, $group, $groups, $maxDays, $skipHol, $closed, $q] = [
            $ctx['filter'], $ctx['sort'], $ctx['range'], $ctx['from'], $ctx['to'], $ctx['type'], $ctx['pri'],
            $ctx['group'], $ctx['groups'], $ctx['maxDays'], $ctx['skipHol'], $ctx['closed'], $ctx['q'],
        ];

        // Filas por página (selector del pie de tabla).
        $perPage = (int) $this->strParam($request, 'per_page', '20');
        if (!in_array($perPage, [10, 20, 50, 100], true)) {
            $perPage = 20;
        }
        // `printBatch` se precarga: la tabla muestra el lote de cada envío.
        $shipments = $query->with('printBatch')->paginate($perPage)->withQueryString();

        // Contadores para las pastillas de filtro (una pasada por estado).
        $counts = [
            'todos'        => ShippingRequest::count(),
            'sin-guia'     => ShippingRequest::withoutGuide()->count(),
            'con-guia'     => ShippingRequest::withGuide()->count(),
            'pendientes'   => ShippingRequest::pending()->count(),
            'enviados-hoy' => ShippingRequest::sentToday()->count(),
        ];

        // Métricas por grupo de estado para el panel de tarjetas.
        $metrics = ['total' => ShippingRequest::count()];
        foreach ($groups as $k => $sts) {
            $metrics[$k] = ShippingRequest::whereIn('status', $sts)->count();
        }

        // Conteo por tipo de entrega (para las pastillas del panel).
        $metrics['domicilio'] = ShippingRequest::domicilio()->count();
        $metrics['agencia']   = ShippingRequest::agencia()->count();
        $metrics['tienda']    = ShippingRequest::where('delivery_type', ShippingRequest::DELIVERY_TIENDA)->count();
        $metrics['courier_active'] = ShippingRequest::courierActive()->count();

        // Conteo por prioridad (envíos abiertos que ya cruzaron el umbral).
        $cutU = ShippingRequest::agingCutoff(max(1, $maxDays - 1), $skipHol)->toDateString();
        $cutV = ShippingRequest::agingCutoff($maxDays, $skipHol)->toDateString();
        $metrics['urgentes'] = ShippingRequest::whereNotIn('status', $closed)
            ->agedBefore($cutU)->count();
        $metrics['vencidos'] = ShippingRequest::whereNotIn('status', $closed)
            ->agedBefore($cutV)->count();

        return view('tenant.shipments.index', [
            'shipments'   => $shipments,
            'filter'      => $filter,
            'counts'      => $counts,
            'metrics'     => $metrics,
            'group'       => $group,
            'type'        => $type,
            'q'           => $q,
            'sort'        => $sort,
            'pri'         => $pri,
            'maxDays'     => $maxDays,
            'skipHolidays'=> $skipHol,
            'perPage'     => $perPage,
            'from'        => $from,
            'to'          => $to,
            'range'       => $range,
            'statuses'    => ShippingRequest::STATUSES,
            'requirePayment'     => $ctx['requirePayment'],
            'requirePaymentCode' => $ctx['requirePaymentCode'],
            'departments' => Department::orderBy('description')->get(['id', 'description']),
            // Catálogo de métodos y destinos, los mismos que usa Nota de Venta:
            // el cobro del envío tiene que poder cuadrarse contra caja igual
            // que cualquier otro.
            // Cada metodo viaja con su bandera `requires_reference`: la
            // pantalla no vuelve a decidir cuando hace falta el codigo, solo
            // lee lo que ya resolvio `PaymentReferenceRule`. Asi el formulario
            // y el servidor no pueden discrepar.
            'paymentMethodTypes' => \App\Services\Tenant\PaymentReferenceRule::catalogo(),
            'paymentDestinations' => $this->getPaymentDestinations(),
        ] + $this->shipmentFormData());
    }

    /**
     * Exporta a CSV la lista con los MISMOS filtros del panel (Excel abre el
     * archivo con acentos gracias al BOM UTF-8).
     */
    public function export(Request $request): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $ctx   = [];
        $query = $this->buildListQuery($request, $ctx);
        $maxDays = $ctx['maxDays'];
        $skipHol = $ctx['skipHol'];

        $filename = 'envios_' . now()->format('Ymd_His') . '.csv';
        $headers = [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ];

        return response()->streamDownload(function () use ($query, $maxDays, $skipHol) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // BOM para que Excel respete UTF-8
            fputcsv($out, [
                'Código', 'Cliente', 'Documento', 'N° documento', 'Celular',
                'Recoge', 'DNI de quien recoge',
                'Tipo', 'Ciudad/Destino', 'Agencia', 'Oficina/Dirección', 'Referencia',
                'Contenido', 'Bultos', 'Peso (kg)', 'Costo envío', 'Pago', 'Código de pago',
                'Estado', 'Días hábiles', 'Registrado', 'Guía',
            ]);
            $query->chunk(500, function ($rows) use ($out, $maxDays, $skipHol) {
                foreach ($rows as $s) {
                    $age = $s->aging($maxDays, $skipHol);
                    fputcsv($out, [
                        $s->shipment_code ?: ('#' . $s->id),
                        $s->full_name,
                        $s->document_label,
                        $s->dni,
                        $s->phone,
                        $s->is_company ? $s->pickup_person_name : '',
                        $s->is_company ? $s->pickup_person_dni : '',
                        $s->is_domicilio ? 'Domicilio' : 'Agencia',
                        $s->destination_city,
                        $s->is_domicilio ? '' : $s->shipping_agency,
                        $s->is_domicilio ? ($s->shipping_destination ?: $s->formatted_address) : ($s->reference ?: $s->shipping_destination),
                        $s->is_domicilio ? $s->reference : '',
                        $s->package_content,
                        $s->package_count,
                        $s->weight,
                        $s->delivery_price !== null ? number_format($s->delivery_price, 2, '.', '') : '',
                        $s->payment_confirmed ? 'Confirmado' : '',
                        $s->payment_code,
                        $s->status_label,
                        $age['days'] === null ? '' : $age['days'],
                        optional($s->created_at)->format('d/m/Y H:i'),
                        $s->has_guide ? 'Sí' : 'No',
                    ]);
                }
            });
            fclose($out);
        }, $filename, $headers);
    }

    /**
     * Cambia el estado de VARIOS envíos a la vez (barra de selección). Salta los
     * bloqueados por pago y notifica a cada cliente por WhatsApp del cambio.
     */
    public function statusBulk(Request $request): RedirectResponse
    {
        $request->validate([
            'status' => 'required|in:' . implode(',', array_keys(ShippingRequest::STATUSES)),
        ]);
        $ids = collect(explode(',', (string) $request->input('ids', '')))
            ->map(fn ($x) => (int) trim($x))->filter()->unique()->take(200)->values();
        abort_if($ids->isEmpty(), 404);

        $status = $request->input('status');
        // `order.activeShipment` lo necesita paymentBlocks(): sin precargarlo,
        // 200 envios son 400 consultas extra solo para decidir si estan cobrados.
        $shipments = ShippingRequest::whereIn('id', $ids)
            ->with(['order.activeShipment'])
            ->get();

        $done = 0; $skipped = 0; $wrongFlow = 0;
        foreach ($shipments as $s) {
            if ($this->paymentBlocks($s) || $s->is_cancelled) { $skipped++; continue; }

            // El estado debe pertenecer al flujo de SU modalidad: "entregado a
            // agencia" no existe para un envío de Lima ni para un recojo en
            // tienda. Sin esta guarda el tablero mostraba estados imposibles.
            if (!in_array($status, ShippingRequest::statusOrderFor($s->delivery_type), true)) {
                $wrongFlow++;
                continue;
            }
            $old = $s->status;
            $update = ['status' => $status];
            $sealStatuses = [
                ShippingRequest::STATUS_EN_AGENCIA, ShippingRequest::STATUS_EN_RUTA,
                ShippingRequest::STATUS_EN_CAMINO, ShippingRequest::STATUS_ENTREGADO,
            ];
            if (in_array($status, $sealStatuses, true) && !$s->sent_at) {
                $update['sent_at'] = now();
            }
            $s->update($update);
            if ($old !== $s->status) {
                $this->notifyStatusChange($s);
                // Los cambios masivos son el camino habitual del despacho:
                // sin esto el pedido se quedaría atrás justo en el día de más
                // volumen.
                $this->syncOrder($s);
                $done++;
            }
        }

        $msg = "Estado cambiado en {$done} envío(s).";
        if ($skipped > 0) {
            $msg .= " {$skipped} se omitieron (pago pendiente o anulados).";
        }
        if ($wrongFlow > 0) {
            $msg .= " {$wrongFlow} se omitieron porque ese estado no pertenece a su modalidad de entrega.";
        }
        return back()->with($done > 0 ? 'success' : 'error', $msg);
    }

    /** Atajo /registro-envio/sin-guia → index filtrado (filtro crítico). */
    public function withoutGuide(Request $request)
    {
        $request->merge(['filter' => 'sin-guia']);
        return $this->index($request);
    }

    /** Alta manual desde el panel (el encargado registra un envío). */
    public function store(Request $request): RedirectResponse
    {
        // ── Un envío NO se duplica al editarlo ────────────────────────────
        // Si el formulario trae un ID, es una EDICIÓN aunque haya llegado a
        // esta ruta: se actualiza ese registro. El dato del cliente (DNI,
        // nombre, teléfono) es editable y jamás identifica al envío; el
        // identificador es el id, y no cambia en toda su vida.
        if ($id = $request->input('shipment_id')) {
            $existente = ShippingRequest::find($id);
            if ($existente) {
                return $this->update($request, $existente);
            }
        }

        // Un pedido no puede tener dos envíos vigentes: si ya tiene uno sin
        // anular, esto es un realta accidental y se actualiza el que existe.
        if ($orderId = $request->input('order_id')) {
            $delPedido = ShippingRequest::where('order_id', $orderId)
                                        ->vigente()->first();
            if ($delPedido) {
                return $this->update($request, $delPedido);
            }
        }

        $data = $this->validateShipment($request);
        $data['status']     = ShippingRequest::STATUS_RECIBIDO;
        $data['created_by'] = auth()->id();

        $shipment = ShippingRequest::create($data);
        $this->assignCode($shipment);
        $this->stampPriority($shipment);
        $this->ensureOrderForShipment($shipment);

        return back()->with('success', "Envío {$shipment->shipment_code} registrado.");
    }

    /**
     * Da de alta el pedido del encargo recien registrado.
     *
     * Las dos puertas de `/registro-envio` (panel y formulario publico) creaban
     * envios sueltos: en produccion habia 268 sin un solo pedido detras, y por
     * eso toda la mitad logistica del panel unificado salia a cero. El encargo
     * es un pedido aunque no lleve productos — ver `OrderShipmentLinker`.
     *
     * Best-effort A PROPOSITO: si esto falla, el envio ya esta registrado y el
     * cliente ya tiene su codigo. Tumbar el alta por no poder crear el pedido
     * espejo seria cambiar un problema de visibilidad por uno de servicio.
     */
    private function ensureOrderForShipment(ShippingRequest $shipment): void
    {
        try {
            app(\App\Services\Tenant\OrderShipmentLinker::class)->ensureOrderFor($shipment);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('No se pudo crear el pedido del envio', [
                'shipment_id'   => $shipment->id,
                'shipment_code' => $shipment->shipment_code,
                'error'         => $e->getMessage(),
            ]);
        }
    }

    /**
     * Subir la guía de envío. Guarda el N° de guía + el archivo, cambia el
     * estado a "enviado" y registra sent_at = now().
     */
    public function uploadGuide(Request $request, ShippingRequest $shipment): RedirectResponse|\Illuminate\Http\JsonResponse
    {
        if ($bloqueo = $this->blockIfCancelled($shipment, $request)) {
            return $bloqueo;
        }

        // La guía es de la agencia. Motorizado y recojo en tienda no tienen:
        // se despachan con su rótulo y el estado del envío.
        if ($shipment->delivery_type !== ShippingRequest::DELIVERY_AGENCIA) {
            return $this->rechazo($request, 'Este envío no va por agencia: no lleva guía, solo su rótulo.');
        }

        if ($this->paymentBlocks($shipment)) {
            return back()->with('error', "Confirma primero el pago de {$shipment->shipment_code} para subir la guía.");
        }

        $request->validate([
            'tracking_number' => 'required|string|max:120',
            // Código del ticket de Shalom (4 caracteres): sin él no se puede
            // rastrear la guía. Opcional para las demás agencias.
            'tracking_code'   => 'nullable|string|max:12',
            'guide_file'      => 'required|file|mimes:jpg,jpeg,png,pdf|max:8192',
            'observation'     => 'nullable|string|max:255',
        ], [], [
            'tracking_number' => 'número de guía',
            'tracking_code'   => 'código de la guía',
            'guide_file'      => 'archivo de la guía',
        ]);

        $esShalom = $shipment->shipping_agency === 'Shalom';
        if ($esShalom && $request->filled('tracking_code')
            && !preg_match('/^[A-Z0-9]{4}$/', (string) \App\Services\Tenant\ShalomTracking::normalizeCode($request->tracking_code))) {
            return $this->rechazo($request, 'El código de la guía de Shalom son 4 letras o números (está en el ticket, junto al N° de orden).');
        }
        $numero = $esShalom
            ? \App\Services\Tenant\ShalomTracking::normalizeNumber($request->tracking_number)
            : trim((string) $request->tracking_number);

        $uuid = app(Environment::class)->tenant()?->uuid ?? 'default';
        $path = $request->file('guide_file')->store("tenants/{$uuid}/shipping_guides");

        // Si reemplaza una guía anterior, borrar el archivo viejo.
        if ($shipment->shipping_guide_path && Storage::exists($shipment->shipping_guide_path)) {
            Storage::delete($shipment->shipping_guide_path);
        }

        $datosGuia = [
            'tracking_number'     => $numero,
            'shipping_guide_path' => $path,
            'observation'         => $request->filled('observation') ? $request->observation : $shipment->observation,
            'status'              => ShippingRequest::STATUS_EN_AGENCIA,
            'sent_at'             => now(),
        ];
        $rastreo = \App\Services\Tenant\ShalomTracking::supported();
        if ($rastreo) {
            $codigo = \App\Services\Tenant\ShalomTracking::normalizeCode($request->tracking_code);
            $misma = $numero === $shipment->tracking_number && $codigo === $shipment->tracking_code;
            $datosGuia['tracking_code'] = $codigo;
            if (!$misma) {
                // Guía distinta: la anterior deja de recibir avisos y lo que
                // se sabía de ella (clave, ose_id) ya no vale.
                app(\App\Services\Tenant\ShalomTracking::class)->unwatch($shipment->tracking_number, $shipment->tracking_code);
                $datosGuia['carrier_status'] = null;
                $datosGuia['carrier_events'] = null;
                $datosGuia['carrier_checked_at'] = null;
            }
        }
        $shipment->update($datosGuia);

        // Primera consulta en el momento: confirma que la guía y el código
        // existen en Shalom. Si aún no aparece, se reintenta cada 2 h.
        $avisoShalom = '';
        if ($rastreo && $esShalom && $shipment->tracking_code) {
            $tr = app(\App\Services\Tenant\ShalomTracking::class);
            $ok = $tr->refresh($shipment);
            $tr->watch($shipment);
            $avisoShalom = $ok
                ? ' Seguimiento de Shalom activado.'
                : ' Shalom todavía no muestra esa guía; la volvemos a consultar cada 2 horas.';
        }

        // Avisar al cliente por WhatsApp que su envío salió (async, best-effort).
        $this->notifyClientShipped($shipment);

        // Subir la guía ES el despacho: el pedido pasa a "Enviado".
        $this->syncOrder($shipment);

        return back()->with('success', "Guía {$shipment->tracking_number} cargada. Envío marcado como Enviado." . $avisoShalom);
    }

    /**
     * Crea la guía en Shalom (instancia de la tienda) antes de llevar el
     * paquete. No cambia el estado del envío: el paquete aún no salió.
     */
    public function createShalomGuide(Request $request, ShippingRequest $shipment): \Illuminate\Http\JsonResponse
    {
        if ($bloqueo = $this->blockIfCancelled($shipment, $request)) {
            return response()->json(['success' => false, 'message' => 'El envío está anulado.']);
        }
        $data = $request->validate([
            'content'     => 'required|string|in:' . implode(',', \App\Services\Tenant\ShalomGuide::CONTENTS),
            'clave'       => 'nullable|digits:4',
            'declaracion' => 'nullable|string|in:' . implode(',', array_merge(\App\Services\Tenant\ShalomGuide::AIR_DECLARATIONS, array_keys(\App\Services\Tenant\ShalomGuide::LEGACY_DECLARATIONS))),
            'bultos'      => 'nullable|integer|min:1|max:' . \App\Services\Tenant\ShalomGuide::MAX_BULTOS,
        ], [
            'bultos.max' => 'Shalom acepta hasta ' . \App\Services\Tenant\ShalomGuide::MAX_BULTOS . ' bultos por guía. Junta los paquetes (por ejemplo, flejando las cajas) o divide el envío en dos guías.',
        ], ['content' => 'tamaño del paquete', 'clave' => 'clave de recojo', 'declaracion' => 'declaración jurada', 'bultos' => 'bultos']);

        // Cuántos bultos salen se sabe al alistar, justo antes de crear la
        // guía. Se guarda en el envío: ShalomGuide lo manda como `cantidad` y
        // el panel y el rótulo leen el mismo número.
        if (!empty($data['bultos']) && (int) $shipment->package_count !== (int) $data['bultos']) {
            $shipment->forceFill(['package_count' => (int) $data['bultos']])->save();
        }

        try {
            $r = app(\App\Services\Tenant\ShalomGuide::class)->create($shipment, $data['content'], $data['clave'] ?? null, $data['declaracion'] ?? null);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()]);
        }

        $msg = $r['number']
            ? "Guía de Shalom {$r['number']} · código {$r['code']} · clave de recojo {$r['clave']}."
            : 'Guía creada en Shalom; su número aparecerá en unos minutos. Ya puedes imprimir el rótulo oficial.';
        if (!empty($r['recovered'])) {
            $msg = 'El intento anterior sí había creado la guía en Shalom: la unimos al pedido, sin crear otra. ' . $msg;
        }

        return response()->json(['success' => true, 'message' => $msg] + $r);
    }

    /**
     * Quitar la guía de Shalom creada desde ebaemy, porque el paquete no se
     * llevó a la agencia. Libera el envío para crear otra y queda en la
     * bitácora. La guía hay que anularla también en pro.shalom.pe.
     */
    public function removeShalomGuide(Request $request, ShippingRequest $shipment): \Illuminate\Http\JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|min:3|max:255'], [], ['reason' => 'motivo']);

        if ((auth()->user()->type ?? '') !== 'admin') {
            return response()->json(['success' => false, 'message' => 'Solo el administrador puede quitar una guía de Shalom.']);
        }
        if (!\App\Services\Tenant\ShalomTracking::removable($shipment)) {
            return response()->json(['success' => false, 'message' => $shipment->carrier_status
                ? 'Shalom ya recibió este paquete: la guía no se puede quitar.'
                : 'Este envío no tiene una guía de Shalom creada desde ebaemy.']);
        }

        $guia = $shipment->tracking_number ?: (($shipment->carrier_events ?? [])['ose_id'] ?? '—');
        app(\App\Services\Tenant\ShalomTracking::class)->detach($shipment);

        ShippingAuditLog::log(
            ShippingAuditLog::ACTION_EDIT,
            $shipment->id,
            'shalom_guide',
            $guia,
            null,
            'Guía de Shalom quitada: ' . $data['reason']
        );

        return response()->json([
            'success' => true,
            'message' => "Guía {$guia} quitada del pedido. Anúlala también en pro.shalom.pe: el sistema de Shalom no permite anularla desde aquí.",
        ]);
    }

    /**
     * Poner el pedido «en espera» (el cliente sigue agregando productos) o
     * marcarlo «listo para enviar».
     *
     * En espera el reloj de días hábiles se detiene y no se puede rotular. Al
     * quitarla, el reloj vuelve a correr DESDE AHORA (aging_from), no desde la
     * fecha de registro: los días que el cliente estuvo comprando no son
     * atraso de la tienda.
     */
    public function toggleHold(Request $request, ShippingRequest $shipment): \Illuminate\Http\JsonResponse
    {
        $data = $request->validate([
            'hold'      => 'required|boolean',
            // Postergar: ya rotulado y pagado, pero se despacha más adelante
            // (pedido 496: «de aquí a 15 días»). El reloj se detiene igual.
            'postergar' => 'nullable|boolean',
            'motivo'    => 'nullable|string|max:200',
        ]);
        $postergar = !empty($data['postergar']);
        if (!ShippingRequest::hasHoldColumns()) {
            return response()->json(['success' => false, 'message' => 'Esta tienda todavía no tiene activada la espera de pedidos.']);
        }
        if ($data['hold']) {
            if ($shipment->isOnHold()) {
                return response()->json(['success' => true, 'message' => 'El pedido ya estaba en espera.']);
            }
            if (in_array($shipment->status, ShippingRequest::LABEL_LOCKED_STATUSES, true)) {
                return response()->json(['success' => false, 'message' => 'El pedido ya salió de la tienda: no se puede poner en espera.']);
            }
            if ((int) $shipment->print_count > 0 && !$postergar) {
                return response()->json(['success' => false, 'message' => 'Su rótulo ya se imprimió: ya no se pueden agregar productos. Usa «Postergar despacho».']);
            }
            $shipment->forceFill(['on_hold_since' => now()])->save();
            $motivo = trim((string) ($data['motivo'] ?? ''));
            ShippingAuditLog::log(ShippingAuditLog::ACTION_EDIT, $shipment->id, 'on_hold_since', null, now()->toDateTimeString(),
                $postergar
                    ? 'Despacho postergado hasta nuevo aviso' . ($motivo !== '' ? ': ' . $motivo : '')
                    : 'En espera: el cliente sigue agregando productos');

            return response()->json(['success' => true, 'message' => $postergar
                ? 'Despacho postergado: los días hábiles no corren hasta que lo reanudes.'
                : 'Pedido en espera: los días hábiles no corren mientras el cliente siga agregando productos.']);
        }

        if (!$shipment->isOnHold()) {
            return response()->json(['success' => true, 'message' => 'El pedido no estaba en espera.']);
        }
        $desde = $shipment->on_hold_since;
        $shipment->forceFill(['on_hold_since' => null, 'aging_from' => now()])->save();
        $dias = $desde ? $desde->diffInDays(now()) : 0;
        $rotulado = (int) $shipment->print_count > 0;
        ShippingAuditLog::log(ShippingAuditLog::ACTION_EDIT, $shipment->id, 'on_hold_since', optional($desde)->toDateTimeString(), null,
            ($rotulado ? 'Despacho reanudado' : 'Listo para enviar: el cliente ya no agrega más') . " (estuvo {$dias} día(s) en espera)");

        return response()->json(['success' => true, 'message' => ($rotulado ? 'Despacho reanudado' : 'Listo para enviar')
            . ': los días hábiles empiezan a contar desde hoy.']);
    }

    /** Nueva clave de recojo de la guía de Shalom (un solo paso, sin código). */
    public function shalomChangeClave(Request $request, ShippingRequest $shipment): \Illuminate\Http\JsonResponse
    {
        $data = $request->validate(['clave' => 'required|digits:4'], [], ['clave' => 'clave de recojo']);
        try {
            app(\App\Services\Tenant\ShalomGuideChanges::class)->changeClave($shipment, $data['clave']);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()]);
        }

        return response()->json(['success' => true, 'message' => "Clave de recojo cambiada a {$data['clave']}. Avísale al cliente."]);
    }

    /** Pide a Shalom el código para cambiar la oficina de destino o quién recoge. */
    public function shalomChangeStart(Request $request, ShippingRequest $shipment): \Illuminate\Http\JsonResponse
    {
        $data = $request->validate([
            'tipo'         => 'required|in:' . implode(',', \App\Services\Tenant\ShalomGuideChanges::TYPES),
            // avisar = «avísame cuando llegue» (sin SMS); cancelar = quitar esa solicitud.
            'avisar'       => 'nullable|boolean',
            'cancelar'     => 'nullable|boolean',
            'telefono'     => ['required_without_all:avisar,cancelar', 'nullable', 'regex:/^9\d{8}$/'],
            'destino'      => 'required_if:tipo,cambio_destino|nullable|integer',
            'destinatario' => 'required_if:tipo,cambiar_contacto|nullable|string|max:11',
            'nombre'       => 'nullable|string|max:150',
        ], [], ['telefono' => 'celular', 'destino' => 'oficina', 'destinatario' => 'documento de quien recoge']);

        if ($data['tipo'] === 'cambio_destino' && (!empty($data['avisar']) || !empty($data['cancelar']))) {
            try {
                if (!empty($data['cancelar'])) {
                    \App\Services\Tenant\ShalomGuideChanges::cancelPendingDestino($shipment);

                    return response()->json(['success' => true, 'message' => 'Solicitud cancelada.']);
                }
                $msg = app(\App\Services\Tenant\ShalomGuideChanges::class)->requestWhenArrives($shipment, (int) ($data['destino'] ?? 0));
            } catch (\Throwable $e) {
                return response()->json(['success' => false, 'message' => $e->getMessage()]);
            }

            return response()->json(['success' => true, 'pending' => true, 'message' => $msg]);
        }

        try {
            $r = app(\App\Services\Tenant\ShalomGuideChanges::class)->start($shipment, $data['tipo'], (string) $data['telefono'], $data);
        } catch (\Throwable $e) {
            \Log::warning('Shalom rechazó el cambio de guía', ['envio' => $shipment->id, 'tipo' => $data['tipo'], 'motivo' => $e->getMessage()]);
            ShippingAuditLog::log(ShippingAuditLog::ACTION_EDIT, $shipment->id, $data['tipo'], null, null, 'Shalom no aceptó el cambio: ' . mb_substr($e->getMessage(), 0, 200));
            return response()->json(['success' => false, 'message' => $e->getMessage()]);
        }

        return response()->json(['success' => true] + $r);
    }

    /** Trae los cambios hechos directamente en pro.shalom.pe (destino, guía nueva, quién recoge). */
    public function shalomSync(Request $request, ShippingRequest $shipment): \Illuminate\Http\JsonResponse
    {
        try {
            $msg = app(\App\Services\Tenant\ShalomGuideChanges::class)->syncFromShalom($shipment);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()]);
        }

        return response()->json(['success' => true, 'message' => $msg]);
    }

    /** Confirma el cambio con el código que Shalom mandó por SMS o email. */
    public function shalomChangeConfirm(Request $request, ShippingRequest $shipment): \Illuminate\Http\JsonResponse
    {
        $data = $request->validate([
            'challenge' => 'required|string|max:64',
            'codigo'    => 'required|string|min:4|max:8',
        ], [], ['codigo' => 'código']);

        try {
            $msg = app(\App\Services\Tenant\ShalomGuideChanges::class)->confirm($shipment, $data['challenge'], $data['codigo']);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()]);
        }

        return response()->json(['success' => true, 'message' => $msg]);
    }

    /**
     * Página para imprimir el rótulo (o el ticket) de Shalom. Muestra el PDF
     * oficial y, al imprimir, registra la impresión igual que el rótulo de
     * ebaemy: contador, «rótulo impreso» y bitácora.
     */
    public function shalomPrint(Request $request, ShippingRequest $shipment)
    {
        if ($bloqueo = $this->blockIfCancelled($shipment, $request)) {
            return $bloqueo;
        }
        $doc = $request->query('doc') === 'ticket' ? 'ticket' : 'rotulo';

        return view('tenant.shipments.shalom-print', [
            'shipment' => $shipment,
            'doc'      => $doc,
            'pdfUrl'   => url('orders/envio/' . $shipment->id . ($doc === 'ticket' ? '/shalom-ticket' : '/shalom-rotulo')),
        ]);
    }

    /** Ticket oficial de Shalom (PDF con el QR que escanea la agencia). */
    public function shalomVoucher(ShippingRequest $shipment)
    {
        try {
            $pdf = app(\App\Services\Tenant\ShalomGuide::class)->voucher($shipment);
        } catch (\Throwable $e) {
            return response('<p style="font-family:system-ui;padding:24px">No se pudo bajar el ticket de Shalom: '
                . e($e->getMessage()) . '</p>', 422);
        }

        return response($pdf, 200, [
            'Content-Type'        => 'application/pdf',
            // El PDF de una guía no cambia: el navegador puede reusarlo.
            'Cache-Control'       => 'private, max-age=86400',
            'Content-Disposition' => 'inline; filename="ticket-shalom-' . ($shipment->tracking_number ?: $shipment->shipment_code) . '.pdf"',
        ]);
    }

    /** Rótulo oficial de Shalom (PDF) para imprimir y pegar en el paquete. */
    public function shalomLabel(ShippingRequest $shipment)
    {
        try {
            $pdf = app(\App\Services\Tenant\ShalomGuide::class)->label($shipment);
        } catch (\Throwable $e) {
            return response('<p style="font-family:system-ui;padding:24px">No se pudo bajar el rótulo de Shalom: '
                . e($e->getMessage()) . '</p>', 422);
        }

        return response($pdf, 200, [
            'Content-Type'        => 'application/pdf',
            // El PDF de una guía no cambia: el navegador puede reusarlo.
            'Cache-Control'       => 'private, max-age=86400',
            'Content-Disposition' => 'inline; filename="rotulo-shalom-' . ($shipment->tracking_number ?: $shipment->shipment_code) . '.pdf"',
        ]);
    }

    /** Cambiar el estado del paquete (preparando / listo / entregado / …). */
    /**
     * Un envio anulado es historia: se consulta, no se opera.
     *
     * Siete endpoints de modificacion no lo comprobaban —editar, estado,
     * modalidad, precio, monto, guia y quitar de lote—: la pantalla dejaba de
     * ofrecer los botones, pero una peticion directa entraba igual y dejaba el
     * envio anulado con datos nuevos. Restaurar (`restore`) es la unica salida,
     * y tiene su propia comprobacion.
     *
     * Devuelve `null` cuando se puede seguir; si no, la respuesta a devolver.
     * En AJAX se responde 422 con el motivo y en el panel se vuelve con el
     * aviso, que es como se comporta el resto del modulo.
     */
    /**
     * Rechaza una operacion en el formato que espera quien la pidio.
     *
     * Las guardas devolvian `back()->with('error')` siempre. Desde el panel de
     * Pedidos, que llama por AJAX, eso es un 302 que el navegador sigue: la
     * respuesta acaba siendo un 200 con HTML y la pantalla lo lee como exito.
     * El operador veia «Envio en Entregado» y el envio seguia en «Pendiente de
     * revision», sin ningun error a la vista.
     */
    private function rechazo(?Request $request, string $mensaje, ?string $motivo = null)
    {
        if ($request && $request->expectsJson()) {
            return response()->json([
                'success' => false,
                'message' => $mensaje,
                // Codigo estable para que la pantalla pueda OFRECER la salida
                // —abrir el cobro— en vez de dejar al operador releyendo el
                // mensaje. Leerlo del texto seria frustrar el primer cambio de
                // redaccion.
                'reason'  => $motivo,
            ], 422);
        }

        return back()->with('error', $mensaje);
    }

    private function blockIfCancelled(ShippingRequest $shipment, Request $request = null)
    {
        if (!$shipment->is_cancelled) {
            return null;
        }

        return $this->rechazo($request, "El envio {$shipment->shipment_code} esta anulado. "
            . 'Restauralo para poder modificarlo.');
    }

    public function updateStatus(Request $request, ShippingRequest $shipment): RedirectResponse|\Illuminate\Http\JsonResponse
    {
        if ($bloqueo = $this->blockIfCancelled($shipment, $request)) {
            return $bloqueo;
        }

        if ($this->paymentBlocks($shipment)) {
            return $this->rechazo(
                $request,
                "Confirma primero el pago de {$shipment->shipment_code} para cambiar su estado.",
                'payment_required'
            );
        }

        $request->validate([
            'status'        => 'required|in:' . implode(',', array_keys(ShippingRequest::STATUSES)),
            'courier_name'  => 'nullable|string|max:120',
            'courier_phone' => 'nullable|string|max:20',
        ]);

        // El estado tiene que existir en el flujo de SU modalidad. El select del
        // panel ya lo respeta, pero un POST directo (o una pestaña vieja con
        // otra modalidad) podía dejar un recojo en tienda "entregado a agencia".
        $flow = ShippingRequest::statusOrderFor($shipment->delivery_type);
        if (!in_array($request->status, $flow, true) && $request->status !== $shipment->status) {
            $modalidad = ShippingRequest::DELIVERY_SHORT[$shipment->delivery_type] ?? 'este envío';
            return $this->rechazo(
                $request,
                'Ese estado no pertenece al flujo de ' . $modalidad . '. Elige uno de su modalidad.'
            );
        }

        $old = $shipment->status;
        $update = ['status' => $request->status];

        // Datos del motorizado al asignarlo (entrega a domicilio).
        if ($request->status === ShippingRequest::STATUS_ASIGNADO) {
            if ($request->filled('courier_name'))  $update['courier_name']  = $request->courier_name;
            if ($request->filled('courier_phone')) $update['courier_phone'] = $request->courier_phone;
        }

        // Sellar sent_at al "salir": agencia (a la agencia/tránsito) o motorizado (en camino).
        $sealStatuses = [
            ShippingRequest::STATUS_EN_AGENCIA, ShippingRequest::STATUS_EN_RUTA,
            ShippingRequest::STATUS_EN_CAMINO, ShippingRequest::STATUS_ENTREGADO,
        ];
        if (in_array($request->status, $sealStatuses, true) && !$shipment->sent_at) {
            $update['sent_at'] = now();
        }
        // Recojo en tienda: sellar la entrega en mano.
        if ($request->status === ShippingRequest::STATUS_ENTREGADO && $shipment->is_pickup) {
            $update['picked_up_at'] = now();
            if ($request->filled('picked_up_by')) {
                $update['picked_up_by'] = mb_substr($request->input('picked_up_by'), 0, 160);
            }
        }

        $shipment->update($update);

        // WhatsApp automático al cliente por el cambio de estado.
        if ($old !== $shipment->status) {
            $this->notifyStatusChange($shipment);

            ShippingAuditLog::log(
                $this->auditActionForStatus($request->status),
                $shipment->id,
                'status',
                $old,
                $shipment->status,
                null,
                $shipment->print_batch_id
            );

            // Unificación: el pedido refleja el hito logístico (salió / llegó).
            // Best-effort — el envío ya se guardó y no puede caerse por esto.
            $this->syncOrder($shipment);
        }

        $mensaje = "Estado actualizado a «{$shipment->status_label}».";

        // Desde el panel de Pedidos esto se llama por AJAX. Sin esta rama, la
        // respuesta era un redirect que el navegador seguia por detras: el
        // cambio se aplicaba pero la pantalla no se enteraba de si habia ido
        // bien. La logica es la misma —sincronizacion al pedido, aviso al
        // cliente y bitacora—, solo cambia como se responde.
        if ($request->expectsJson()) {
            return response()->json([
                'success'      => true,
                'message'      => $mensaje,
                'status'       => $shipment->status,
                'status_label' => $shipment->status_label,
            ]);
        }

        return back()->with('success', $mensaje);
    }

    /**
     * Propaga al pedido el hito logístico del envío.
     * Aislado en try/catch: es un efecto secundario, no parte de la operación.
     */
    private function syncOrder(ShippingRequest $shipment): void
    {
        try {
            app(\App\Services\Tenant\OrderShipmentLinker::class)->syncOrderFromShipment($shipment);
        } catch (\Throwable $e) {
            Log::warning('No se pudo sincronizar el pedido desde el envío', [
                'shipment_id' => $shipment->id,
                'order_id'    => $shipment->order_id,
                'error'       => $e->getMessage(),
            ]);
        }
    }

    /** La bitácora distingue despacho / entrega / recojo de un cambio de estado común. */
    private function auditActionForStatus(string $status): string
    {
        return match ($status) {
            ShippingRequest::STATUS_DESPACHADO, ShippingRequest::STATUS_EN_AGENCIA => ShippingAuditLog::ACTION_DISPATCH,
            ShippingRequest::STATUS_ENTREGADO     => ShippingAuditLog::ACTION_DELIVER,
            ShippingRequest::STATUS_LISTO_RECOJO  => ShippingAuditLog::ACTION_PICKUP,
            default => ShippingAuditLog::ACTION_STATUS,
        };
    }

    // ── Modalidad de entrega ───────────────────────────────────────────────

    /**
     * Cambia la modalidad de entrega y arrastra todo lo que depende de ella:
     * prioridad logística, agencia, guía, ubigeo, coordenadas y precio.
     *
     * Bloqueado si el envío ya está en un lote IMPRESO. Un usuario admin
     * puede forzarlo marcando la excepción, que queda registrada como tal.
     */
    public function changeModality(Request $request, ShippingRequest $shipment): RedirectResponse|\Illuminate\Http\JsonResponse
    {
        if ($bloqueo = $this->blockIfCancelled($shipment, $request)) {
            return $bloqueo;
        }

        $request->validate([
            'delivery_type' => ['required', Rule::in(array_keys(ShippingRequest::DELIVERY_TYPES))],
            'reason'        => ['nullable', 'string', 'max:255'],
            'force'         => ['nullable', 'boolean'],
        ]);

        $new = $request->input('delivery_type');
        $old = $shipment->delivery_type;

        if ($new === $old) {
            return back()->with('error', 'El envío ya tiene esa modalidad.');
        }

        if ($motivoGuia = \App\Services\Tenant\ShalomTracking::guardChange($shipment, ['delivery_type' => $new])) {
            return $this->rechazo($request, $motivoGuia);
        }

        [$allowed, $blockReason] = $shipment->canChangeModality();
        $isException = false;

        if (!$allowed) {
            // Excepción: solo admin, y queda marcada en la bitácora.
            $isAdmin = (auth()->user()->type ?? '') === 'admin';

            if (!$request->boolean('force') || !$isAdmin) {
                return back()->with('error', $blockReason);
            }

            $isException = true;
        }

        [$changes, $cleared] = $this->modalityCascade($shipment, $new);

        $shipment->forceFill($changes)->save();

        ShippingAuditLog::log(
            ShippingAuditLog::ACTION_MODALITY,
            $shipment->id,
            'delivery_type',
            ShippingRequest::DELIVERY_TYPES[$old] ?? $old,
            ShippingRequest::DELIVERY_TYPES[$new] ?? $new,
            $request->input('reason') ?: ($isException ? 'Excepción sobre lote impreso' : null),
            $shipment->print_batch_id,
            $isException
        );

        ShippingAuditLog::log(
            ShippingAuditLog::ACTION_PRIORITY,
            $shipment->id,
            'priority',
            ShippingRequest::priorityFor($old),
            ShippingRequest::priorityFor($new),
            'Automático por cambio de modalidad',
            $shipment->print_batch_id
        );

        $msg = "Modalidad cambiada a «" . ShippingRequest::DELIVERY_TYPES[$new] . "».";
        if ($isException) {
            $msg .= ' Se registró como EXCEPCIÓN sobre un lote impreso.';
        }
        if (!empty($cleared)) {
            $msg .= ' Se limpiaron: ' . implode(', ', $cleared) . '.';
        }

        return back()->with('success', $msg);
    }

    /**
     * Calcula qué cambia al mover un envío de modalidad.
     *
     * La regla es que no queden datos huérfanos: un recojo en tienda no puede
     * conservar agencia ni guía, y un envío a provincia no debe arrastrar las
     * coordenadas del motorizado.
     *
     * @return array{0: array<string, mixed>, 1: array<int, string>} [cambios, qué se limpió]
     */
    private function modalityCascade(ShippingRequest $shipment, string $new): array
    {
        $changes = [
            'delivery_type' => $new,
            'priority'      => ShippingRequest::priorityFor($new),
        ];

        $cleared = [];

        if ($new === ShippingRequest::DELIVERY_TIENDA) {
            // Recojo en tienda: sin agencia, sin guía, sin ruta, sin cobro de envío.
            foreach (['shipping_agency', 'tracking_number', 'courier_name', 'courier_phone',
                      'latitude', 'longitude', 'google_place_id', 'google_maps_url',
                      'formatted_address', 'distance_km', 'distance_text', 'duration_text'] as $field) {
                if ($shipment->{$field} !== null && $shipment->{$field} !== '') {
                    $changes[$field] = null;
                }
            }
            $changes['delivery_price'] = null;
            $changes['print_batch_id'] = null;   // sale de la cola de rotulado
            $cleared = ['agencia', 'datos de envío', 'cola de rotulado'];
        }

        if ($new === ShippingRequest::DELIVERY_AGENCIA) {
            // Provincia: la ruta del motorizado deja de aplicar.
            foreach (['latitude', 'longitude', 'google_place_id', 'google_maps_url',
                      'distance_km', 'distance_text', 'duration_text', 'courier_name', 'courier_phone'] as $field) {
                if ($shipment->{$field} !== null && $shipment->{$field} !== '') {
                    $changes[$field] = null;
                }
            }
            $cleared[] = 'ruta del motorizado';
        }

        if ($new === ShippingRequest::DELIVERY_DOMICILIO) {
            // Lima: la agencia de provincia deja de aplicar.
            if ($shipment->shipping_agency) {
                $changes['shipping_agency'] = null;
                $cleared[] = 'agencia de transporte';
            }
        }

        // Si el estado actual no existe en el flujo de la modalidad nueva, se
        // regresa al inicio del flujo para no dejar un estado imposible.
        $flow = ShippingRequest::statusOrderFor($new);
        if ($shipment->status !== ShippingRequest::STATUS_ANULADO
            && !in_array($shipment->status, $flow, true)) {
            $changes['status'] = ShippingRequest::STATUS_RECIBIDO;
            $cleared[] = 'estado (vuelve a pendiente)';
        }

        return [$changes, array_values(array_unique($cleared))];
    }

    /**
     * Consulta RENIEC (dni) o SUNAT (ruc) vía ApiPeruDev usando el token del
     * tenant. Reemplaza al deprecado services/dni (Jne) que reventaba con
     * "Trying to access array offset on null" cuando la API libre fallaba.
     * Devuelve {success, data:{name, address, ...}} o {success:false, message}.
     */
    public function lookupDocument(string $type, string $number)
    {
        $type   = strtolower($type);
        $number = preg_replace('/\D+/', '', $number);

        if (!in_array($type, ['dni', 'ruc'], true)) {
            return response()->json(['success' => false, 'message' => 'Tipo de documento inválido.'], 200);
        }
        if (($type === 'dni' && strlen($number) !== 8) || ($type === 'ruc' && strlen($number) !== 11)) {
            return response()->json(['success' => false, 'message' => 'Número de documento inválido.'], 200);
        }

        try {
            $res = (new \Modules\ApiPeruDev\Data\ServiceData())->service($type, $number);
            if (!is_array($res) || empty($res['success'])) {
                return response()->json([
                    'success' => false,
                    'message' => is_array($res) && !empty($res['message']) ? $res['message'] : 'No se encontraron datos.',
                ], 200);
            }
            return response()->json($res, 200);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'No se pudo consultar (verifica el token de RENIEC/SUNAT).',
            ], 200);
        }
    }

    /** Ubigeo: provincias de un departamento (para la cascada). Público. */
    public function provinces(string $department)
    {
        return response()->json(
            Province::where('department_id', $department)->orderBy('description')->get(['id', 'description'])
        );
    }

    /** Ubigeo: distritos de una provincia (para la cascada). Público. */
    public function districts(string $province)
    {
        return response()->json(
            District::where('province_id', $province)->orderBy('description')->get(['id', 'description'])
        );
    }

    /**
     * Ubigeo: búsqueda por texto sobre los TRES niveles.
     *
     * Antes miraba sólo `districts`, y por eso "Talara" —que es una
     * PROVINCIA de Piura, no un distrito— devolvía "Sin resultados" y
     * obligaba al cliente a saber Piura → Talara → Pariñas antes de poder
     * elegir. Ahora la búsqueda entra por cualquier nivel y siempre termina
     * ofreciendo distritos, que es lo que el envío necesita guardar.
     *
     * `?v=2` añade las filas de provincia y departamento para agruparlas en
     * la interfaz. Sin ese flag responde sólo distritos, que es el único
     * tipo de fila que el widget actual sabe seleccionar: así el cambio de
     * backend no puede romper la pantalla que ya está en producción.
     *
     * Público.
     */
    public function searchUbigeo(Request $request)
    {
        $agrupado = $request->input('v') === '2';

        $rows = UbigeoSearch::search(
            (string) $request->input('q', ''),
            $agrupado ? 20 : UbigeoSearch::DEFAULT_LIMIT,
            $agrupado
        );

        // `?ag=shalom`: cuántas oficinas de Shalom tiene cada distrito, para
        // que el cliente vea en la lista si su ciudad tiene dónde recoger.
        if ($agrupado && $request->input('ag') === 'shalom' && $rows) {
            try {
                $ids = array_values(array_filter(array_column($rows, 'district_id')));
                $count = $ids ? ShalomAgency::selectable()->whereIn('ubigeo', $ids)
                    ->selectRaw('ubigeo, count(*) as n')->groupBy('ubigeo')->pluck('n', 'ubigeo')->all() : [];
                foreach ($rows as &$r) {
                    if (($r['type'] ?? '') === 'district') {
                        $r['shalom'] = (int) ($count[$r['district_id']] ?? 0);
                    }
                }
                unset($r);
            } catch (\Throwable $e) {
                // Sin catálogo: la búsqueda sigue igual, sin el dato.
            }
        }

        return response()->json($rows);
    }

    /**
     * Oficinas de Shalom para el distrito que eligió el cliente (o las de su
     * provincia si el distrito no tiene). Lee la copia guardada en el
     * sistema, nunca el API: la llave no llega al navegador y una llave
     * vencida no deja al cliente sin lista.
     *
     * Público.
     */
    public function shalomOffices(string $district)
    {
        return response()->json(app(ShalomAgencyCatalog::class)->forDistrict($district))
            ->header('Cache-Control', 'public, max-age=1800');
    }

    /**
     * Tiempo de viaje y flete de Shalom desde la oficina de la tienda hasta
     * la que eligió el cliente. El viaje lo define la agencia: sin oficina
     * de origen configurada no se inventa nada (available = false).
     *
     * Público.
     */
    public function shalomQuote(Request $request, int $office)
    {
        $air = $request->boolean('aereo');
        try {
            $existe = \App\Models\System\ShalomAgency::selectable()->whereKey($office)->exists();
        } catch (\Throwable $e) {
            $existe = false;
        }
        if (!$existe) {
            return response()->json(['available' => false]);
        }
        if ($air && !$this->shalomAirOffered($office)) {
            return response()->json(['available' => false]);
        }
        $q = $this->shalomQuoteFor($office, $air);
        if (!$q) {
            return response()->json(['available' => false]);
        }

        $arr = $q['hours'] ? (new \App\Services\Tenant\ShippingEta())->shalomArrival($q['hours']) : null;
        $prices = array_values($q['prices']);

        // Precio aproximado del paquete típico de la tienda (si lo configuró).
        $pkg = \App\Services\Tenant\ShalomPackage::normalize(rescue(fn () => ShippingSetting::current()->shalom_package, null, false));
        $estimate = \App\Services\Tenant\ShalomPackage::estimate($q, $pkg);

        return response()->json([
            'available' => true,
            'hours'     => $q['hours'],
            'arrive'    => $arr['date'] ?? null,
            'estimate'  => $estimate,
            'package'   => $estimate !== null ? \App\Services\Tenant\ShalomPackage::label($pkg) : null,
            'price_min' => $prices ? min($prices) : $q['price'],
            'price_max' => $prices ? max($prices) : $q['price'],
        ])->header('Cache-Control', 'private, no-store');   // la fecha depende de la hora
    }

    /**
     * ¿Se puede ofrecer vía aérea hasta esta oficina? La tienda la ofrece y
     * las dos oficinas (la suya y la del cliente) atienden aéreo.
     */
    private function shalomAirOffered(int $office): bool
    {
        try {
            $st = ShippingSetting::current();
            if (($st->shalom_air_enabled ?? true) === false || (int) ($st->shalom_air_enabled ?? 1) === 0 || !$st->shalom_origin_id) {
                return false;
            }

            return \App\Models\System\ShalomAgency::where('air', true)->whereIn('ter_id', [(int) $st->shalom_origin_id, $office])->count() === 2;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Cotización cacheada 12 h por ruta (un fallo, 10 min); null si no hay origen o el API falla. */
    private function shalomQuoteFor(int $office, bool $air = false): ?array
    {
        try {
            $origin = (int) (ShippingSetting::current()->shalom_origin_id ?? 0);
        } catch (\Throwable $e) {
            return null;
        }
        if ($origin <= 0 || $office <= 0) {
            return null;
        }

        $key = "shalom_quote2:{$origin}:{$office}" . ($air ? ':aereo' : '');
        if (Cache::has($key)) {
            $c = Cache::get($key);

            return !empty($c['fail']) ? null : $c;
        }
        try {
            $q = app(\App\Services\System\ShalomApi::class)->quote($origin, $office, $air);
        } catch (\Throwable $e) {
            Log::info('Cotización Shalom no disponible: ' . $e->getMessage());
            Cache::put($key, ['fail' => true], now()->addMinutes(10));

            return null;
        }
        Cache::put($key, $q, now()->addHours(12));

        return $q;
    }

    /** Editar los datos de un envío (mismo set de reglas que el alta). */
    /**
     * Edición tomando el ID del CUERPO del formulario.
     *
     * El modal de edición tenía `action="#"` y dependía de que un JS le
     * pusiera la URL con el id. Cuando eso no ocurría, el POST caía en
     * `store()` y nacía un envío nuevo: quedaban el viejo con el dato viejo y
     * el nuevo con el corregido. Ahora el id viaja en el formulario.
     */
    public function updateSelf(Request $request): RedirectResponse
    {
        $id = $request->input('shipment_id');

        $shipment = $id ? ShippingRequest::find($id) : null;

        if (!$shipment) {
            return back()->with('error',
                'No se pudo identificar el envío que estabas editando. '
                . 'Vuelve a abrirlo desde la tabla y guarda de nuevo.');
        }

        return $this->update($request, $shipment);
    }

    public function update(Request $request, ShippingRequest $shipment): RedirectResponse|\Illuminate\Http\JsonResponse
    {
        if ($bloqueo = $this->blockIfCancelled($shipment, $request)) {
            return $bloqueo;
        }

        $data = $this->validateShipment($request);

        // La modalidad NO se cambia por aquí: tiene su propio flujo con
        // cascada, bloqueo por lote y auditoría (changeModality).
        unset($data['delivery_type']);

        if ($motivoGuia = \App\Services\Tenant\ShalomTracking::guardChange($shipment, $data)) {
            return $this->rechazo($request, $motivoGuia);
        }

        // Se capturan los valores ANTES de guardar: la auditoría tiene que
        // poder responder "el DNI decía X y ahora dice Y", no solo "se tocó
        // el DNI". Es el historial que reemplaza al registro duplicado.
        $cambios = [];
        foreach ($data as $campo => $nuevo) {
            $anterior = $shipment->{$campo};
            if ((string) $anterior !== (string) $nuevo) {
                $cambios[$campo] = [$anterior, $nuevo];
            }
        }

        $yaImpreso = (int) $shipment->print_count > 0;

        $shipment->update($data);

        // Una fila de bitácora POR CAMPO: agrupadas en un texto no se puede
        // consultar después cuál valor tenía antes.
        foreach ($cambios as $campo => [$anterior, $nuevo]) {
            ShippingAuditLog::log(
                ShippingAuditLog::ACTION_EDIT,
                $shipment->id,
                $campo,
                $anterior,
                $nuevo,
                'Edición del registro',
                $shipment->print_batch_id
            );
        }

        if (empty($cambios)) {
            return back()->with('success', "Envío {$shipment->shipment_code} sin cambios.");
        }

        $msg = "Envío {$shipment->shipment_code} actualizado.";

        // Datos que salen impresos en el rótulo: si cambian después de
        // imprimir, el papel pegado en el paquete quedó desactualizado.
        $enElRotulo = array_intersect(array_keys($cambios), [
            'full_name', 'dni', 'phone', 'shipping_destination', 'reference',
            'destination_city', 'shipping_agency', 'package_content',
            'package_count', 'weight', 'district_id', 'province_id', 'department_id',
        ]);

        if ($yaImpreso && $enElRotulo) {
            $msg .= ' ⚠️ Este rótulo ya se imprimió: los cambios requieren una '
                  . 'nueva impresión. El historial de impresión se conserva.';
        }

        return back()->with('success', $msg);
    }

    /** Editar manualmente el precio del envío (el encargado ajusta la estimación). */
    public function updatePrice(Request $request, ShippingRequest $shipment): RedirectResponse|\Illuminate\Http\JsonResponse
    {
        if ($bloqueo = $this->blockIfCancelled($shipment, $request)) {
            return $bloqueo;
        }

        $this->normalizeMoneyInput($request, ['delivery_price']);

        $data = $request->validate([
            'delivery_price' => 'nullable|numeric|min:0|max:99999',
        ], [], ['delivery_price' => 'precio de envío']);

        $shipment->update(['delivery_price' => $request->filled('delivery_price') ? $data['delivery_price'] : null]);

        return back()->with('success', "Precio de envío actualizado ({$shipment->shipment_code}).");
    }

    /** ¿La tienda exige confirmar el pago y este envío aún no está pagado? */
    /**
     * ¿Hay que bloquear el rotulo porque el envio no esta cobrado?
     *
     * `payment_confirmed` es un FLAG, y solo lo enciende `syncPaymentState()`
     * cuando aparece una fila en `shipping_payments`. Pero un pedido con envio
     * tambien se puede cobrar desde Pedidos, y eso escribe en `order_payments`:
     * el dinero entraba, la columna Cobro lo mostraba —`sqlCobrado()` suma los
     * dos libros— y el rotulo seguia pidiendo "confirma primero el pago".
     *
     * Dos verdades distintas sobre el mismo dinero. Aqui se pasa a preguntar lo
     * mismo que muestra la fila, delegando en la definicion canonica
     * (OrderPaymentSync::estaSaldado) en vez de escribir una tercera version.
     *
     * El flag se conserva como via valida: un operador que confirma el pago a
     * mano —cobro en efectivo, contra entrega— sigue desbloqueando igual, sin
     * necesidad de registrar el detalle.
     *
     * Detectado 2026-09-15 en ENV-20260907-000280 (alasitas): 165 de producto
     * mas 20 de envio, los 185 cobrados en `order_payments`, rotulo bloqueado.
     * Habia un segundo caso identico en importacionesdeywa.
     */
    private function paymentBlocks(ShippingRequest $shipment): bool
    {
        // La regla vive en el modelo para que los lotes
        // (ShippingBatchService) pregunten exactamente lo mismo.
        return $shipment->paymentBlocksLabel();
    }

    /** Confirmar (o revertir) el pago del envío. Habilita el resto del flujo. */
    public function confirmPayment(Request $request, ShippingRequest $shipment): RedirectResponse
    {
        $request->validate([
            'payment_note'  => 'nullable|string|max:255',
            'payment_code'  => 'nullable|string|max:60',
        ], [], ['payment_code' => 'código de pago']);

        $confirm = !$shipment->payment_confirmed; // toggle
        $code    = $this->strParam($request, 'payment_code');
        $force   = $request->boolean('payment_code_force');

        // El control de códigos es OPCIONAL y lo decide cada tienda. Apagado,
        // el flujo de confirmación queda exactamente como estaba.
        $requireCode = (bool) ShippingSetting::current()->require_payment_code;

        if ($confirm && $requireCode) {
            // El código de pago identifica la operación (Yape/Plin/voucher). Si
            // ya se usó en otro envío, es el MISMO pago cobrado dos veces.
            if ($code === '') {
                return back()->with('error',
                    'Indica el código de pago para confirmar ' . $shipment->shipment_code . '.');
            }

            $dup = ShippingRequest::findByPaymentCode($code, $shipment->id);
            if ($dup && !$force) {
                return back()->with('error', $this->duplicatePaymentMessage($dup, $code))
                             ->with('payment_duplicate', [
                                 'shipment_id' => $shipment->id,
                                 'code'        => $code,
                                 'other'       => [
                                     'code'     => $dup->shipment_code ?: ('#' . $dup->id),
                                     'client'   => $dup->full_name,
                                     'date'     => optional($dup->payment_confirmed_at ?: $dup->created_at)->format('d/m/Y H:i'),
                                     'payment'  => $dup->payment_code,
                                 ],
                             ]);
            }

            if ($dup && $force) {
                // Excepción administrativa: se permite, pero queda registrada.
                ShippingAuditLog::log(
                    ShippingAuditLog::ACTION_PAYMENT,
                    $shipment->id,
                    'payment_code_duplicado',
                    $dup->shipment_code ?: ('#' . $dup->id),
                    $code,
                    'Se forzó un código de pago ya registrado.',
                    $shipment->print_batch_id,
                    true
                );
            }
        }

        $shipment->update([
            'payment_confirmed'       => $confirm,
            'payment_confirmed_at'    => $confirm ? now() : null,
            'payment_code'            => $confirm ? ($code ?: null) : null,
            'payment_code_normalized' => $confirm ? (ShippingRequest::normalizePaymentCode($code) ?: null) : null,
            'payment_note'            => $confirm ? $request->input('payment_note') : null,
        ]);

        ShippingAuditLog::log(
            ShippingAuditLog::ACTION_PAYMENT,
            $shipment->id,
            'payment_confirmed',
            !$confirm,
            $confirm,
            $request->input('payment_note'),
            $shipment->print_batch_id
        );

        // Con el pago confirmado se hace efectiva la participación que el
        // cliente pidió al registrar su envío.
        $joined = $confirm ? $this->materializeRaffleOptIn($shipment->fresh(), $request) : null;

        if ($joined) {
            return back()->with('success',
                "Pago confirmado — {$shipment->shipment_code} habilitado. 🎁 Además quedó participando en «{$joined}».");
        }

        return back()->with('success', $confirm
            ? "Pago confirmado — {$shipment->shipment_code} habilitado." . ($code !== '' ? " (código {$code})" : '')
            : "Se quitó la confirmación de pago de {$shipment->shipment_code}.");
    }

    // -- Multipago: varios cobros por envío, cada uno con monto y código ----

    /**
     * Agrega un pago al envío. Un pedido se cobra en varias operaciones (el
     * cliente paga, agrega otro producto y vuelve a pagar), así que en vez de
     * un único código el envío acumula pagos.
     *
     * El código se valida contra TODA la tienda: ni en otro envío ni repetido
     * dentro de este. La validación del navegador es solo un aviso temprano;
     * la que manda es esta.
     */
    /**
     * Carga o corrige el monto total a cobrar del envío.
     *
     * POST /registro-envio/{shipment}/monto
     *
     * Es lo que permite cobrar en varias partes: sin un total contra el que
     * restar, cada pago quedaba suelto y el panel no podía decir cuánto
     * faltaba.
     */
    public function updateAmountDue(Request $request, ShippingRequest $shipment)
    {
        if ($bloqueo = $this->blockIfCancelled($shipment, $request)) {
            return $bloqueo;
        }

        $data = $request->validate([
            'amount_due' => ['present', 'nullable', 'numeric', 'min:0', 'max:9999999'],
        ], [], ['amount_due' => 'monto a cobrar']);

        $anterior = $shipment->amount_due;
        $nuevo    = $data['amount_due'] === null || $data['amount_due'] === ''
            ? null
            : round((float) $data['amount_due'], 2);

        $shipment->forceFill(['amount_due' => $nuevo])->save();

        // Queda en la bitácora: cambiar cuánto debe un cliente es una decisión
        // de dinero y tiene que poder rastrearse a quién y cuándo.
        ShippingAuditLog::log(
            ShippingAuditLog::ACTION_EDIT,
            $shipment->id,
            'amount_due',
            $anterior !== null ? (string) $anterior : null,
            $nuevo !== null ? (string) $nuevo : null,
            'Monto a cobrar actualizado'
        );

        $shipment->refresh();

        return response()->json([
            'success'    => true,
            'has_amount' => $shipment->has_amount,
            'due'        => $shipment->amount_to_collect,
            'paid'       => round($shipment->paid_total, 2),
            'pending'    => $shipment->pending_total,
            'message'    => $nuevo === null
                ? 'Monto a cobrar borrado.'
                : 'Monto a cobrar actualizado a S/ ' . number_format($nuevo, 2),
        ]);
    }

    public function storePayment(Request $request, ShippingRequest $shipment)
    {
        $this->normalizeMoneyInput($request, ['amount']);

        // El destino del pago llega con DOS tipos segun lo que se elija:
        // `getPaymentDestinations()` da `'cash'` (string) para la caja y el id
        // numerico de la cuenta para cada banco. La regla pedia `string`, asi
        // que pagar a caja funcionaba y pagar a un banco fallaba con «El campo
        // destino debe ser una cadena de caracteres», sin que el operador
        // pudiera hacer nada.
        //
        // Se normaliza a texto en vez de relajar la regla: con `max:50` sobre
        // un numero Laravel validaria el VALOR y no la longitud, y una cuenta
        // con id 51 se rechazaria. Aguas abajo da igual — lo unico que se
        // compara es `!== 'cash'`.
        if ($request->has('payment_destination_id')) {
            $destino = $request->input('payment_destination_id');

            if (is_int($destino) || is_float($destino)) {
                $request->merge(['payment_destination_id' => (string) $destino]);
            }
        }

        $data = $request->validate([
            'amount'       => 'required|numeric|min:0.01|max:999999',
            // El codigo dejo de ser obligatorio SIEMPRE. Lo decide el metodo
            // de pago (`PaymentReferenceRule`): una transferencia lo tiene, un
            // cobro en efectivo a CAJA GENERAL no existe tal numero. Mientras
            // fue `required` no habia forma de registrar una venta al contado
            // y el operador terminaba inventando un codigo, que ensucia
            // justamente la deteccion de duplicados que el campo protege.
            'payment_code' => 'nullable|string|max:60',
            'method'       => 'nullable|string|max:30',
            'note'         => 'nullable|string|max:255',
            // Nuevos, opcionales: los pagos ya cargados no los tienen y el
            // formulario viejo sigue funcionando sin mandarlos.
            // La fecha la elige el operador: un pago que entro ayer y se carga
            // hoy tiene que quedar con la fecha real, no con la de la carga.
            'date_of_payment'        => 'nullable|date',
            'payment_method_type_id' => 'nullable|string|max:2',
            'payment_destination_id' => 'nullable|string|max:50',
            'filename'               => 'nullable|string|max:191',
            'temp_path'              => 'nullable|string|max:255',
        ], [
            'amount.required'       => 'Indica el monto del pago.',
            'amount.numeric'        => 'El monto debe ser un número: escribe 20 o 20.50, sin letras ni símbolos.',
            'amount.min'            => 'El monto debe ser mayor que cero.',
        ], [
            'amount'       => 'monto',
            'payment_code' => 'código de pago',
            'note'         => 'nota',
        ]);

        abort_if($shipment->is_cancelled, 422, 'El envío está anulado.');

        // Espacios en blanco no son un codigo: se normalizan a null ANTES de
        // decidir, para que «   » no pase por transferencia valida ni se
        // guarde como si fuera un numero de operacion.
        $code = \App\Services\Tenant\PaymentReferenceRule::normalizar($data['payment_code'] ?? null);

        if (\App\Services\Tenant\PaymentReferenceRule::requiere($data['payment_method_type_id'] ?? null)
            && $code === null) {
            return $this->paymentResponse($request, $shipment, false,
                \App\Services\Tenant\PaymentReferenceRule::MENSAJE);
        }

        // El pago no puede superar lo que falta cobrar. Igual que en Pedidos,
        // se compara contra el saldo REAL del envio y no contra lo que mande
        // el formulario: uno manipulado no puede sobrepagar.
        //
        // Solo aplica si el monto esta cargado. Un envio sin `amount_due` (los
        // historicos, y los que todavia no se tarifaron) no tiene saldo contra
        // el cual medir: ahi bloquear seria impedir cobrar.
        if ($shipment->has_amount) {
            $saldo = (float) $shipment->pending_total;
            if (round((float) $data['amount'], 2) > round($saldo, 2) + 0.001) {
                return $this->paymentResponse($request, $shipment, false,
                    'El pago (S/ ' . number_format((float) $data['amount'], 2) . ') supera el saldo pendiente (S/ '
                    . number_format($saldo, 2) . ').');
            }
        }

        $force = $request->boolean('payment_code_force');

        // Sin codigo no hay nada que comparar: dos cobros en efectivo del
        // mismo dia no son el mismo voucher, y tratarlos como duplicados
        // impediria cobrar dos veces al contado.
        $dupEnvio = null;

        if ($code !== null) {
            // Duplicado dentro del MISMO envío: siempre es un error de carga, no se
            // puede forzar (sería contar dos veces el mismo voucher en un pedido).
            $mismo = $shipment->payments()
                ->where('payment_code_normalized', ShippingRequest::normalizePaymentCode($code))
                ->first();
            if ($mismo) {
                return $this->paymentResponse($request, $shipment, false,
                    'Ese código ya está cargado en este mismo envío (pago de S/ '
                    . number_format((float) $mismo->amount, 2) . ').');
            }

            $dupPago  = ShippingRequest::findPaymentByCode($code);
            $dupEnvio = $dupPago ? $dupPago->shipment : ShippingRequest::findByPaymentCode($code, $shipment->id);

            if ($dupEnvio && !$force) {
                return $this->paymentResponse($request, $shipment, false,
                    $this->duplicatePaymentMessage($dupEnvio, $code, $dupPago));
            }
        }

        $user = auth()->user();
        $payment = $shipment->payments()->create([
            // Mismo estado inicial que un cobro de pedido: la regla la decide
            // `PaymentVerification` y no cada punto de escritura. Hay dos —este
            // y el trait de Pedidos— y no comparten codigo; si cada uno
            // decidiera por su cuenta, encender la verificacion en un modulo y
            // olvidarla en el otro seria cuestion de tiempo.
            'verification_status' => \App\Services\Tenant\PaymentVerification::estadoInicial(),
            'amount'          => $data['amount'],
            'payment_code'    => $code,
            'method'          => $data['method'] ?? null,
            'payment_method_type_id' => $data['payment_method_type_id'] ?? null,
            'payment_destination_id' => $data['payment_destination_id'] ?? null,
            'note'            => $data['note'] ?? null,
            'paid_at'         => !empty($data['date_of_payment'])
                ? \Illuminate\Support\Carbon::parse($data['date_of_payment'])
                : now(),
            'created_by'      => $user ? $user->id : null,
            'created_by_name' => $user ? $user->name : null,
        ]);

        // El cobro entra a caja y el voucher queda adjunto, igual que en nota
        // de venta. Antes la plata del envio no llegaba a Finanzas.
        $this->registerShipmentPaymentInFinance($payment, $request);

        if ($dupEnvio && $force) {
            // Excepción administrativa: se permite, pero queda registrada.
            ShippingAuditLog::log(
                ShippingAuditLog::ACTION_PAYMENT, $shipment->id, 'payment_code_duplicado',
                $dupEnvio->shipment_code ?: ('#' . $dupEnvio->id), $code,
                'Se forzó un código de pago ya registrado.', $shipment->print_batch_id, true
            );
        }

        $this->syncPaymentState($shipment);

        // Sin codigo el detalle se queda en el monto: un « · » colgando al
        // final de la bitacora parece un dato perdido.
        $detalle = 'S/ ' . number_format((float) $payment->amount, 2)
            . ($code !== null ? ' · ' . $code : '');

        ShippingAuditLog::log(
            ShippingAuditLog::ACTION_PAYMENT, $shipment->id, 'pago_agregado',
            null, $detalle,
            $data['note'] ?? null, $shipment->print_batch_id
        );

        $total = number_format($shipment->fresh()->paid_total, 2);

        return $this->paymentResponse($request, $shipment, true,
            "Pago registrado ({$detalle}). Total cobrado: S/ {$total}.");
    }

    /**
     * Lleva el pago del envío a Finanzas y le adjunta el voucher.
     *
     * Va en try/catch a propósito: si Finanzas falla (no hay caja abierta, por
     * ejemplo) el pago del envío ya está registrado y no se puede perder. Se
     * deja constancia en el log y el operador puede cuadrarlo después.
     */
    private function registerShipmentPaymentInFinance(ShippingPayment $payment, Request $request): void
    {
        try {
            $destino = $request->input('payment_destination_id');

            // Sin caja abierta getCash() devuelve null y el asiento se grababa
            // con destino nulo: basura en el arqueo y un warning que nadie ve.
            $destinoValido = $destino
                && ($destino !== 'cash' || !empty($this->getCash()['cash_id'] ?? null));

            if ($destinoValido) {
                $this->createGlobalPayment($payment, ['payment_destination_id' => $destino]);
            } elseif ($destino === 'cash') {
                \Log::info('Pago de envío a caja sin caja abierta: no se generó el asiento.', [
                    'shipping_payment_id' => $payment->id,
                ]);
            }

            if ($request->filled('temp_path')) {
                $this->saveFiles($payment, $request, 'shipments');
            }
        } catch (\Throwable $e) {
            \Log::warning('Pago de envío registrado pero no llegó a Finanzas', [
                'shipping_payment_id' => $payment->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /** Elimina un pago mal cargado. Libera su código para volver a usarlo. */
    public function destroyPayment(ShippingRequest $shipment, ShippingPayment $payment): RedirectResponse
    {
        abort_if($payment->shipment_id !== $shipment->id, 404);

        $detalle = 'S/ ' . number_format((float) $payment->amount, 2)
            . ($payment->payment_code ? ' · ' . $payment->payment_code : '');
        $payment->delete();

        $this->syncPaymentState($shipment);

        ShippingAuditLog::log(
            ShippingAuditLog::ACTION_PAYMENT, $shipment->id, 'pago_eliminado',
            $detalle, null, 'El código vuelve a quedar disponible.', $shipment->print_batch_id
        );

        return back()->with('success', "Pago eliminado ({$detalle}).");
    }

    /**
     * Mantiene el estado del envío alineado con sus pagos: con al menos un pago
     * queda confirmado; sin ninguno, vuelve a pendiente. `payment_code` conserva
     * el PRIMER código para que el rótulo, el CSV y las vistas viejas sigan
     * funcionando sin conocer la tabla de pagos.
     */
    private function syncPaymentState(ShippingRequest $shipment): void
    {
        $first = $shipment->payments()->orderBy('id')->first();

        $cambios = [
            'payment_confirmed'       => (bool) $first,
            'payment_confirmed_at'    => $first ? ($first->paid_at ?: $first->created_at) : null,
            'payment_code'            => $first ? $first->payment_code : null,
            'payment_code_normalized' => $first ? $first->payment_code_normalized : null,
        ];

        // Cobrar hace AVANZAR el envío. Antes solo marcaba `payment_confirmed`
        // y el estado se quedaba en «pendiente de revisión»: el operador tenía
        // que moverlo a mano, y si no lo hacía el envío no aparecía como
        // trabajo pendiente en ningún sitio.
        //
        // Basta el PRIMER pago, no el total. Se decidió así porque hoy 241 de
        // 247 envíos no tienen monto cargado: exigir el pago completo no
        // funcionaría para casi nadie, y un envío cobrado a medias igualmente
        // hay que prepararlo. El saldo se ve aparte, en la ficha de pagos.
        //
        // Solo avanza desde «recibido», nunca retrocede y no toca un anulado:
        // un envío ya preparado, despachado o entregado no vuelve atrás porque
        // alguien registre un segundo cobro.
        if ($first
            && $shipment->status === ShippingRequest::STATUS_RECIBIDO
            && !$shipment->cancelled_at) {
            $cambios['status'] = ShippingRequest::STATUS_CONFIRMADO;
        }

        $shipment->forceFill($cambios)->save();

        if (($cambios['status'] ?? null) === ShippingRequest::STATUS_CONFIRMADO) {
            ShippingAuditLog::log(
                ShippingAuditLog::ACTION_STATUS,
                $shipment->id,
                'status',
                ShippingRequest::STATUS_RECIBIDO,
                ShippingRequest::STATUS_CONFIRMADO,
                'Avance automático al registrarse el primer pago.',
                $shipment->print_batch_id
            );
        }
    }

    /** Pagos del envío en JSON (el modal los repinta sin recargar el panel). */
    public function listPayments(ShippingRequest $shipment)
    {
        return response()->json([
            'shipment' => $shipment->shipment_code ?: ('#' . $shipment->id),
            'client'   => $shipment->full_name,
            'total'    => round($shipment->paid_total, 2),
            // Monto a cobrar y saldo. Ambos pueden venir NULL: sin monto
            // cargado no se puede decir cuanto falta, y mostrar un saldo
            // inventado en los envios historicos seria peor que no mostrarlo.
            'has_amount' => $shipment->has_amount,
            'due'        => $shipment->amount_to_collect,
            'pending'    => $shipment->pending_total,
            // La tarifa del servicio se manda aparte, como referencia: va
            // INCLUIDA en `due`, no se suma.
            'delivery_price' => $shipment->delivery_price !== null
                ? round((float) $shipment->delivery_price, 2) : null,
            'payments' => $shipment->payments->load('payment_file', 'payment_method_type')->map(function ($p) {
                return [
                    'id'     => $p->id,
                    'amount' => number_format((float) $p->amount, 2, '.', ''),
                    'code'   => $p->payment_code,
                    'method' => $p->method_label,
                    'destination' => $this->describeShipmentDestination($p->payment_destination_id),
                    'file'   => $p->payment_file
                        ? url('/finances/payment-file/download-file/' . $p->payment_file->filename . '/shipments')
                        : null,
                    'note'   => $p->note,
                    'date'   => optional($p->paid_at ?: $p->created_at)->format('d/m/Y H:i'),
                    'user'   => $p->created_by_name,
                ];
            })->values(),
        ]);
    }

    /**
     * Responde al alta de pago segun quien pregunta.
     *
     * Desde el modal (AJAX) devuelve JSON con el estado ya recalculado, para
     * que la pantalla actualice solo lo que cambio. El redirect se conserva
     * para el envio nativo del formulario, que es el camino sin JS.
     */
    private function paymentResponse(Request $request, ShippingRequest $shipment, bool $ok, string $message)
    {
        if ($request->ajax() || $request->wantsJson()) {
            $fresh = $shipment->fresh();

            return response()->json([
                'success' => $ok,
                'message' => $message,
                'due'     => $fresh->amount_to_collect,
                'total'   => round($fresh->paid_total, 2),
                'pending' => $fresh->pending_total,
                'paid'    => $fresh->is_fully_paid,
            ], $ok ? 200 : 422);
        }

        return $ok ? back()->with('success', $message) : back()->with('error', $message);
    }

    /** "Caja" o el nombre de la cuenta bancaria donde entró el cobro. */
    private function describeShipmentDestination($destinationId): ?string
    {
        if ($destinationId === null || $destinationId === '') return null;
        if ($destinationId === 'cash') return 'Caja';

        static $cache = null;
        if ($cache === null) {
            $cache = collect($this->getPaymentDestinations())->keyBy('id');
        }

        return optional($cache->get($destinationId))['description'] ?? null;
    }

    /** Texto de la alerta de código de pago repetido (mismo dato en panel y API). */
    private function duplicatePaymentMessage(ShippingRequest $other, string $code, ?ShippingPayment $payment = null): string
    {
        $cuando = $payment
            ? ($payment->paid_at ?: $payment->created_at)
            : ($other->payment_confirmed_at ?: $other->created_at);
        $fecha = optional($cuando)->format('d/m/Y H:i');
        $ref   = $other->shipment_code ?: ('#' . $other->id);
        $monto = $payment ? (' · Monto: S/ ' . number_format((float) $payment->amount, 2)) : '';

        return "El código de pago ingresado ya se encuentra registrado. "
            . "Cliente: {$other->full_name} · Fecha de registro: {$fecha} · "
            . "Código de pago: {$code}{$monto} · Envío: {$ref}.";
    }

    /**
     * Comprueba un código de pago SIN confirmar nada (lo llama el modal antes
     * de habilitar el botón). Devuelve el envío que ya lo usó, si existe.
     */
    public function checkPaymentCode(Request $request)
    {
        $code = $this->strParam($request, 'code');
        $exceptId = (int) $this->strParam($request, 'shipment_id');

        // Si la tienda no usa códigos, no hay nada que validar.
        if (!ShippingSetting::current()->require_payment_code) {
            return response()->json(['duplicate' => false, 'disabled' => true]);
        }

        if (ShippingRequest::normalizePaymentCode($code) === '') {
            return response()->json(['duplicate' => false]);
        }

        // El pago concreto da el dato más útil de la alerta (monto y fecha del
        // cobro); si el código viene de un envío previo a la tabla de pagos,
        // se cae al envío.
        $dupPago = ShippingRequest::findPaymentByCode($code);
        $dup = $dupPago ? $dupPago->shipment : ShippingRequest::findByPaymentCode($code, $exceptId ?: null);

        // Otro pago del MISMO envío también es duplicado: es el mismo voucher
        // cargado dos veces en el pedido.
        if ($dupPago && $exceptId && $dupPago->shipment_id === $exceptId) {
            $dup = $dupPago->shipment;
        } elseif ($dup && $exceptId && $dup->id === $exceptId && !$dupPago) {
            $dup = null;
        }

        if (!$dup) {
            return response()->json(['duplicate' => false]);
        }

        return response()->json([
            'duplicate' => true,
            'message'   => $this->duplicatePaymentMessage($dup, $code, $dupPago),
            'other'     => [
                'shipment' => $dup->shipment_code ?: ('#' . $dup->id),
                'client'   => $dup->full_name,
                'date'     => optional($dupPago
                                ? ($dupPago->paid_at ?: $dupPago->created_at)
                                : ($dup->payment_confirmed_at ?: $dup->created_at))->format('d/m/Y H:i'),
                'code'     => $dupPago ? $dupPago->payment_code : $dup->payment_code,
                'amount'   => $dupPago ? number_format((float) $dupPago->amount, 2, '.', '') : null,
                'status'   => $dup->status_label,
                'same'     => $exceptId && $dup->id === $exceptId,
            ],
        ]);
    }

    /** Confirmar el pago de VARIOS envíos a la vez (barra de selección). */
    public function confirmPaymentBulk(Request $request): RedirectResponse
    {
        $ids = collect(explode(',', (string) $request->input('ids', '')))
            ->map(fn ($x) => (int) trim($x))->filter()->unique()->take(200)->values();
        abort_if($ids->isEmpty(), 404);

        $pendientes = ShippingRequest::whereIn('id', $ids)
            ->where('payment_confirmed', false)
            ->get();

        $n = ShippingRequest::whereIn('id', $pendientes->pluck('id'))
            ->update(['payment_confirmed' => true, 'payment_confirmed_at' => now()]);

        // Los que habían pedido participar en el sorteo entran ahora.
        $joined = 0;
        foreach ($pendientes as $s) {
            // La confirmación EN LOTE no captura el código de pago (cada pago
            // tiene el suyo). Queda registrado para poder auditar después qué
            // pagos entraron sin código.
            ShippingAuditLog::log(
                ShippingAuditLog::ACTION_PAYMENT,
                $s->id,
                'payment_confirmed',
                false,
                true,
                'Confirmación en lote (sin código de pago).',
                $s->print_batch_id
            );

            if ($this->materializeRaffleOptIn($s->fresh())) {
                $joined++;
            }
        }

        $msg = "Pago confirmado en {$n} envío(s).";
        if ($joined > 0) {
            $msg .= " 🎁 {$joined} de ellos quedaron participando en el sorteo.";
        }

        return back()->with('success', $msg);
    }

    /** Anular un envío (queda en estado 'anulado', no se borra). */
    /**
     * Anula el envío. NUNCA se borra: cambia de estado, guarda quién, cuándo y
     * por qué, recuerda el estado previo para poder restaurarlo y lo saca de
     * la cola de rotulado si su lote sigue abierto.
     */
    public function cancel(Request $request, ShippingRequest $shipment): RedirectResponse
    {
        if ($shipment->status === ShippingRequest::STATUS_ANULADO) {
            return back()->with('error', 'El envío ya estaba anulado.');
        }

        $request->validate(['reason' => ['nullable', 'string', 'max:255']]);

        $user = auth()->user();
        $old  = $shipment->status;

        $update = [
            'status'               => ShippingRequest::STATUS_ANULADO,
            'status_before_cancel' => $old,
            'cancelled_at'         => now(),
            'cancelled_by'         => $user?->id,
            'cancelled_by_name'    => $user?->name,
            'cancel_reason'        => $request->input('reason'),
        ];

        // Si estaba en un lote todavía abierto, se libera para no ensuciarlo.
        $batchId = $shipment->print_batch_id;
        if ($batchId && !$shipment->isLockedByBatch()) {
            $update['print_batch_id'] = null;
        }

        $shipment->forceFill($update)->save();

        ShippingAuditLog::log(
            ShippingAuditLog::ACTION_CANCEL,
            $shipment->id,
            'status',
            $old,
            ShippingRequest::STATUS_ANULADO,
            $request->input('reason'),
            $batchId
        );

        // Desde Pedidos el operador ya eligió «Solo el envío» (el pedido sigue,
        // p. ej. para rehacerlo por agencia): ahí no se toca el pedido.
        $pedido = $request->boolean('conservar_pedido')
            ? null
            : $this->anularPedidoSinEnvio($shipment, (string) $request->input('reason'));

        return back()->with('success', "Envío {$shipment->shipment_code} anulado"
            . ($pedido ? " y su pedido #{$pedido} también" : '') . '. Sigue en el historial y puede restaurarse.');
    }

    /**
     * Restaura un envío anulado: recupera su información y vuelve al estado
     * que tenía antes de anularse. Si su lote de entonces ya se imprimió, se
     * devuelve sin lote para que pueda entrar a uno nuevo.
     */
    public function restore(Request $request, ShippingRequest $shipment): RedirectResponse
    {
        if ($shipment->status !== ShippingRequest::STATUS_ANULADO) {
            return back()->with('error', 'Solo se pueden restaurar envíos anulados.');
        }

        $request->validate(['reason' => ['nullable', 'string', 'max:255']]);

        $user = auth()->user();

        // Vuelve a donde estaba; si el estado previo ya no aplica a su
        // modalidad (o no se guardó), arranca de nuevo en pendiente.
        $target = $shipment->status_before_cancel;
        $flow   = ShippingRequest::statusOrderFor($shipment->delivery_type);

        if (!$target || !in_array($target, $flow, true)) {
            $target = ShippingRequest::STATUS_RECIBIDO;
        }

        $shipment->forceFill([
            'status'          => $target,
            'restored_at'     => now(),
            'restored_by'     => $user?->id,
            'restored_by_name' => $user?->name,
            'restore_reason'  => $request->input('reason'),
            'cancelled_at'    => null,
            'cancelled_by'    => null,
            'cancelled_by_name' => null,
            'status_before_cancel' => null,
        ])->save();

        ShippingAuditLog::log(
            ShippingAuditLog::ACTION_RESTORE,
            $shipment->id,
            'status',
            ShippingRequest::STATUS_ANULADO,
            $target,
            $request->input('reason'),
            $shipment->print_batch_id
        );

        $msg = "Envío {$shipment->shipment_code} restaurado a «{$shipment->status_label}».";
        if ($pedido = $this->restaurarPedidoDelEnvio($shipment)) {
            $msg .= " Su pedido #{$pedido} volvió a estar vigente.";
        }
        if (!$shipment->print_batch_id && $shipment->needsShippingLabel()) {
            $msg .= ' Ya puede volver a imprimirse.';
        }

        return back()->with('success', $msg);
    }

    /**
     * Anular el envío anula también su pedido si era su única entrega y el
     * pedido seguía abierto (1-3). Antes el pedido quedaba vivo en «Pago
     * verificado» —25 en alasitas, anulados por doble registro o falta de
     * pago— y parecía una venta pendiente. Sin aviso al cliente: lo anuló la
     * tienda. Devuelve el número del pedido anulado o null.
     */
    private function anularPedidoSinEnvio(ShippingRequest $shipment, string $motivo): ?string
    {
        $order = $shipment->order_id ? \App\Models\Tenant\Order::find($shipment->order_id) : null;
        if (!$order || !in_array((int) $order->status_order_id, [1, 2, 3], true)) {
            return null;
        }
        // Saga y demás canales externos: su estado lo manda el portal.
        if (\App\Services\Tenant\OrderOrigin::esExterno($order)) {
            return null;
        }
        $otro = ShippingRequest::where('order_id', $order->id)->where('id', '!=', $shipment->id)
            ->where('status', '!=', ShippingRequest::STATUS_ANULADO)->exists();
        if ($otro) {
            return null;
        }
        $antes = (int) $order->status_order_id;
        try {
            app(\App\Services\Tenant\OrderService::class)->cancelEcommerceOrder($order, 'Envío anulado: ' . $motivo);
            \App\Models\Tenant\OrderStatusLog::create([
                'order_id' => $order->id, 'from_status' => $antes, 'to_status' => 5,
                'payment_status' => $order->payment_status, 'actor_id' => auth()->id(),
                'payload' => ['reason' => 'Envío anulado: ' . $motivo, 'auto_envio' => $shipment->id],
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('No se pudo anular el pedido del envío anulado', ['envio' => $shipment->id, 'error' => $e->getMessage()]);

            return null;
        }

        return str_pad((string) $order->id, 6, '0', STR_PAD_LEFT);
    }

    /** Si el pedido se anuló JUNTO con este envío, vuelve al estado que tenía. */
    private function restaurarPedidoDelEnvio(ShippingRequest $shipment): ?string
    {
        $order = $shipment->order_id ? \App\Models\Tenant\Order::find($shipment->order_id) : null;
        if (!$order || (int) $order->status_order_id !== 5) {
            return null;
        }
        // Con productos, anular liberó su stock reservado: volver a abrirlo sin
        // reservar de nuevo descuadraría el stock. Eso lo decide una persona.
        if (count((array) ($order->items ?? [])) > 0) {
            return null;
        }
        $log = \App\Models\Tenant\OrderStatusLog::where('order_id', $order->id)->where('to_status', 5)->latest('id')->first();
        $payload = $log ? (is_array($log->payload) ? $log->payload : (array) json_decode((string) $log->payload, true)) : [];
        if ((int) ($payload['auto_envio'] ?? 0) !== (int) $shipment->id) {
            return null;   // lo anuló una persona: restaurarlo es decisión aparte
        }
        $order->forceFill(['status_order_id' => (int) $log->from_status ?: 2])->save();
        \App\Models\Tenant\OrderStatusLog::create([
            'order_id' => $order->id, 'from_status' => 5, 'to_status' => (int) $order->status_order_id,
            'payment_status' => $order->payment_status, 'actor_id' => auth()->id(),
            'payload' => ['reason' => 'Envío restaurado', 'auto_envio' => $shipment->id], 'created_at' => now(),
        ]);

        return str_pad((string) $order->id, 6, '0', STR_PAD_LEFT);
    }

    /** Rótulo imprimible del envío (standalone, listo para imprimir/PDF). */
    /**
     * El rótulo no se puede imprimir: se dice por qué EN la página de impresión.
     *
     * Antes era `back()` con un aviso, y la página de impresión se abre en otra
     * pestaña o dentro del diálogo de Pedidos: el «volver» cargaba el panel
     * entero ahí dentro y el aviso se perdía.
     */
    private function rotuloBloqueado(ShippingRequest $shipment, string $motivo)
    {
        return response()->view('tenant.shipments.label-blocked', [
            'blocked' => collect([$shipment]),
            'reasons' => [$shipment->id => $motivo],
            'company' => Company::first(),
        ]);
    }

    /**
     * Paquete de Shalom sin guía: antes era un callejón sin salida («primero
     * crea su guía»), y un pedido de antes de conectar la cuenta, o uno que
     * Shalom rechaza, no se podía rotular. Ahora se elige: crear la guía aquí
     * mismo o imprimir el rótulo de la tienda y sacar la guía en el mostrador.
     */
    private function eleccionShalom(ShippingRequest $shipment)
    {
        $st = ShippingSetting::current();
        $tipico = \App\Services\Tenant\ShalomGuide::defaultContent($st);
        $bloqueo = \App\Services\Tenant\ShalomGuide::blocker($shipment, $st);
        if (!$bloqueo && !empty($shipment->shalom_air)) {
            $bloqueo = 'Va por vía aérea: Shalom pide declarar el contenido. Créala desde el pedido («Guía de Shalom»).';
        }

        return response()->view('tenant.shipments.shalom-choice', [
            'shipment' => $shipment,
            'tamanos'  => \App\Services\Tenant\ShalomPackage::SIZES,
            'tipico'   => $tipico,
            'bloqueo'  => $bloqueo,
            'crearUrl' => $shipment->order_id ? url('orders/' . $shipment->order_id . '/envio/shalom-guia') : null,
            'imprimirShalom' => url('orders/envio/' . $shipment->id . '/shalom-imprimir'),
            'tiendaUrl' => url('orders/envio/' . $shipment->id . '/rotulo-tienda'),
        ]);
    }

    /** Elegir el rótulo de la tienda para un paquete de Shalom sin guía. */
    public function useStoreLabel(Request $request, ShippingRequest $shipment)
    {
        if ($shipment->order && ($motivo = $shipment->order->motivoBloqueoModificacion())) {
            return $this->rotuloBloqueado($shipment, $motivo);
        }
        if ($shipment->shipping_agency !== 'Shalom' || $shipment->delivery_type !== ShippingRequest::DELIVERY_AGENCIA) {
            return redirect(url('orders/envio/' . $shipment->id . '/rotulo'));
        }
        if (\App\Services\Tenant\ShalomTracking::hasGuide($shipment)) {
            return redirect(url('orders/envio/' . $shipment->id . '/shalom-imprimir'));
        }
        \App\Services\Tenant\ShalomGuide::setStoreLabel($shipment, true);

        return redirect(url('orders/envio/' . $shipment->id . '/rotulo'));
    }

    public function printLabel(Request $request, ShippingRequest $shipment)
    {
        // El PEDIDO anulado bloquea el rotulo aunque su envio siga vigente: son
        // dos estados distintos y antes solo se miraba el del envio.
        if ($shipment->order && ($motivo = $shipment->order->motivoBloqueoModificacion())) {
            return $this->rotuloBloqueado($shipment, $motivo);
        }

        if ($this->paymentBlocks($shipment)) {
            return $this->rotuloBloqueado($shipment, "Confirma primero el pago de {$shipment->shipment_code} para imprimir su rótulo.");
        }

        // El recojo en tienda no lleva rótulo de transporte: se le entrega un
        // comprobante interno de entrega.
        if ($shipment->is_pickup) {
            return redirect()->route('shipments.pickup_receipt', $shipment);
        }

        // En espera: el cliente sigue agregando productos. Rotularlo ahora
        // sería mandar un paquete incompleto.
        if ($shipment->isOnHold()) {
            return $this->rotuloBloqueado($shipment, 'Está en espera: el cliente sigue agregando productos. Márcalo «Listo para enviar» desde el pedido y luego imprime el rótulo.');
        }

        // Shalom con la cuenta de la tienda: el rótulo es el oficial y sale de
        // la guía. El de ebaemy no se imprime nunca para ese paquete.
        // `tienda=1`: Shalom no entrega su PDF y el paquete tiene que salir; el
        // rótulo de la tienda lleva el N° de guía, que es lo que lee la agencia.
        $respaldo = $request->boolean('tienda') && \App\Services\Tenant\ShalomTracking::hasGuide($shipment);
        if (!$respaldo && \App\Services\Tenant\ShalomGuide::replacesLabel($shipment)) {
            if (\App\Services\Tenant\ShalomTracking::hasGuide($shipment)) {
                return redirect(url('orders/envio/' . $shipment->id . '/shalom-imprimir'));
            }

            return $this->eleccionShalom($shipment);
        }

        // Reimpresión de un rótulo suelto: exige motivo y queda en el historial.
        $reason = trim((string) $request->query('motivo'));

        // Un anulado no se rotula nunca, ni con motivo.
        if ($shipment->status === ShippingRequest::STATUS_ANULADO) {
            return $this->rotuloBloqueado($shipment,
                "{$shipment->shipment_code} está anulado: su rótulo ya no se puede imprimir. "
                . 'Restaura el envío si fue un error.');
        }

        // Ya salió de la tienda: solo con una reimpresión explícita y motivada.
        if ($reason === '' && in_array($shipment->status, ShippingRequest::LABEL_LOCKED_STATUSES, true)) {
            return $this->rotuloBloqueado($shipment,
                "{$shipment->shipment_code} figura como \"{$shipment->status_label}\": ya fue despachado. "
                . 'Si necesitas el rótulo otra vez, usa Reimprimir e indica el motivo.');
        }

        if ($shipment->print_count > 0 && $reason === '') {
            return $this->rotuloBloqueado($shipment,
                "El rótulo de {$shipment->shipment_code} ya se imprimió {$shipment->print_count} vez/veces. "
                . 'Indica el motivo para reimprimirlo.');
        }

        $company = Company::first();

        // Formato de impresión: sticker (10cm), A5 o A4. A4 por defecto: es el
        // papel que la mayoría tiene cargado en la impresora, y en A5 el rótulo
        // con muchos ítems se partía en dos hojas.
        $format = strtolower((string) $request->query('format', 'a4'));
        if (!in_array($format, ['sticker', 'a5', 'a4'], true)) {
            $format = 'a4';
        }

        // OJO: abrir esta vista ya NO cuenta como impreso. Se registraba aqui,
        // asi que mirar el rotulo para comprobar una direccion lo daba por
        // impreso, pedia motivo la siguiente vez y encendia el chip de
        // documentos de un papel que nunca salio de la impresora. Lo registra
        // `markLabelPrinted()`, que la propia vista llama cuando el navegador
        // termina de imprimir de verdad.
        return view('tenant.shipments.label', [
            'shipment' => $shipment,
            'company'  => $company,
            'ubigeo'   => $this->resolveUbigeo($shipment),
            'format'   => $format,
            'qr'       => $this->makeQr($shipment),
            'barcode'  => $this->makeBarcode($shipment),
        ]);
    }

    /**
     * Registra que el rotulo SALIO por la impresora.
     *
     * POST /registro-envio/{shipment}/impreso
     *
     * Lo llama la propia vista del rotulo en el evento `afterprint` del
     * navegador, que es la unica senal real de que el papel se mando a
     * imprimir. Antes esto ocurria al ABRIR la vista: comprobar una direccion
     * contaba como impresion, y el envio quedaba con `printed_at` de algo que
     * nunca salio.
     *
     * Idempotente dentro de lo razonable: cada llamada cuenta una impresion,
     * porque imprimir dos veces ES imprimir dos veces y el historial lo tiene
     * que reflejar.
     */
    public function markLabelPrinted(Request $request, ShippingRequest $shipment)
    {
        if ($bloqueo = $this->blockIfCancelled($shipment, $request)) {
            return $bloqueo;
        }

        $format = strtolower((string) $request->input('format', 'a4'));
        if (!in_array($format, ['sticker', 'a5', 'a4'], true)) {
            $format = 'a4';
        }

        $reason = trim((string) $request->input('motivo'));

        $event = ShippingPrintEvent::record(null, $shipment->id, 1, $format, $reason ?: null);

        $shipment->forceFill([
            'print_count' => (int) $shipment->print_count + 1,
            'printed_at'  => now(),
        ])->save();

        ShippingAuditLog::log(
            $event->is_reprint ? ShippingAuditLog::ACTION_REPRINT : ShippingAuditLog::ACTION_PRINT,
            $shipment->id,
            'print_count',
            $shipment->print_count - 1,
            $shipment->print_count,
            $reason ?: null,
            $shipment->print_batch_id
        );

        return response()->json([
            'success'     => true,
            'print_count' => (int) $shipment->print_count,
            'printed_at'  => optional($shipment->printed_at)->format('Y-m-d H:i:s'),
        ]);
    }

    /** Impresión por lote: un rótulo por hoja (A5 o A4), varios envíos seguidos. */
    public function printBatch(Request $request)
    {
        $ids = collect(explode(',', (string) $request->query('ids', '')))
            ->map(fn ($x) => (int) trim($x))->filter()->unique()->take(60)->values();

        abort_if($ids->isEmpty(), 404);

        // Formato de impresión: A5 o A4 (un rótulo por hoja).
        $format = strtolower((string) $request->query('format', 'a4'));
        if (!in_array($format, ['a5', 'a4'], true)) {
            $format = 'a4';
        }

        $all = ShippingRequest::whereIn('id', $ids)
            ->with(['order.activeShipment'])   // lo consume paymentBlocks()
            ->orderBy('id')
            ->get();
        abort_if($all->isEmpty(), 404);

        // Qué se descarta de una impresión MASIVA y por qué:
        //  - pago sin confirmar (regla `require_payment` de la tienda);
        //  - estado no apto: anulado, ya despachado/entregado, recojo en tienda.
        // Antes solo se miraba el pago, así que al "seleccionar todo" desde el
        // filtro Todos se colaban rótulos de pedidos enviados o anulados.
        $reasons = [];
        [$blocked, $printable] = $all->partition(function ($s) use (&$reasons) {
            $reason = $this->paymentBlocks($s)
                ? 'Pago sin confirmar'
                : $s->labelBlockReason(true);
            if ($reason !== null) {
                $reasons[$s->id] = $reason;
            }
            return $reason !== null;
        });

        if ($printable->isEmpty()) {
            return response()->view('tenant.shipments.label-blocked', [
                'blocked' => $blocked->values(),
                'reasons' => $reasons,
                'company' => Company::first(),
            ]);
        }

        [$shalom, $printable] = $this->splitShalom($printable);

        $items = $printable->values()->map(fn ($s) => [
            'shipment' => $s,
            'ubigeo'   => $this->resolveUbigeo($s),
            'qr'       => $this->makeQr($s),
            'barcode'  => $this->makeBarcode($s),
        ])->all();

        return view('tenant.shipments.label-batch', [
            'items'   => $items,
            'company' => Company::first(),
            'format'  => $format,
            'ids'     => $printable->pluck('id')->implode(','),
            'skipped' => $blocked->values(),
            'reasons' => $reasons,
            'shalom'  => $shalom,
        ]);
    }

    /**
     * Revisión del lote ANTES de imprimir: bultos y tamaño de cada pedido.
     *
     * Un lote mezcla recojo en tienda, motorizado y varias agencias, y cada
     * pedido tiene su cantidad de cajas y su medida. Sin este paso todo salía
     * con 1 bulto y las guías de Shalom con el mismo tamaño típico; había que
     * corregirlos uno por uno antes. Aquí se ven todos juntos, agrupados por
     * cómo salen, ya llenos con lo que tiene cada uno: solo se tocan las
     * excepciones. Al continuar se guarda, se crean las guías de Shalom que
     * falten (cada una con lo suyo) y se abre la impresión de siempre.
     *
     * Recibe `ids` (selección del panel de Envíos) o `batch` (lote creado
     * desde Pedidos). El destino final lo arma el servidor, no viaja en la URL.
     */
    public function reviewBatch(Request $request)
    {
        $batch = null;
        if ($request->filled('batch')) {
            $batch = ShippingPrintBatch::findOrFail((int) $request->query('batch'));
            // Un lote ya impreso se reimprime con motivo desde su ficha.
            if ($batch->isPrinted()) {
                return redirect()->route('shipments.batches.show', $batch);
            }
            $all = $batch->shipments()->with(['order.activeShipment'])->orderBy('priority')->orderBy('id')->get();
            $next = route('shipments.batches.print', $batch);
        } else {
            $ids = collect(explode(',', (string) $request->query('ids', '')))
                ->map(fn ($x) => (int) trim($x))->filter()->unique()->take(60)->values();
            abort_if($ids->isEmpty(), 404);
            $all = ShippingRequest::whereIn('id', $ids)->with(['order.activeShipment'])->orderBy('id')->get();
            $next = route('shipments.print_batch') . '?ids=' . $all->pluck('id')->implode(',');
        }
        abort_if($all->isEmpty(), 404);

        $st = ShippingSetting::current();
        $grupos = [];
        foreach ($all as $s) {
            $motivo = $this->paymentBlocks($s) ? 'Pago sin confirmar' : $s->labelBlockReason(true);
            // Con la cuenta conectada se agrupa en Shalom aunque se haya elegido
            // el rótulo de la tienda: ahí mismo se puede cambiar de idea.
            $shalomApi = \App\Services\Tenant\ShalomGuide::accountReady($s, $st);
            $conGuia = $shalomApi && \App\Services\Tenant\ShalomTracking::hasGuide($s);

            if ($s->delivery_type === ShippingRequest::DELIVERY_TIENDA) {
                [$clave, $titulo, $nota] = ['tienda', 'Recojo en tienda', 'No llevan rótulo: se preparan y esperan al cliente.'];
                $motivo = null;
            } elseif ($s->delivery_type === ShippingRequest::DELIVERY_DOMICILIO) {
                [$clave, $titulo, $nota] = ['moto', 'Motorizado', 'Rótulo de la tienda, uno por bulto.'];
            } elseif ($shalomApi) {
                [$clave, $titulo, $nota] = ['shalom', 'Shalom', 'Se crea su guía con los bultos y el tamaño de cada pedido, y sale el rótulo oficial de Shalom. Si alguno lo llevas al mostrador sin guía, elige «Sin guía · rótulo de la tienda».'];
            } else {
                $ag = trim((string) $s->shipping_agency) ?: 'Agencia sin elegir';
                [$clave, $titulo, $nota] = ['ag:' . mb_strtolower($ag), $ag, 'Rótulo de la tienda, uno por bulto. La guía te la da la agencia al dejar el paquete.'];
            }

            $grupos[$clave] ??= ['titulo' => $titulo, 'nota' => $nota, 'clave' => $clave, 'filas' => []];
            $grupos[$clave]['filas'][] = [
                'id'        => $s->id,
                'ref'       => $s->publicRef() ?: ('#' . $s->id),
                'cliente'   => $s->full_name,
                'destino'   => $s->is_domicilio
                    ? ($s->destination_city ?: $s->shipping_destination)
                    : trim(($s->agency_office_name ?: $s->reference ?: '') . ($s->destination_city ? ' · ' . $s->destination_city : ''), ' ·'),
                'bultos'    => max(1, (int) ($s->package_count ?: 1)),
                'peso'      => $s->weight ? (float) $s->weight : null,
                // Fuera del lote: se muestra para que se sepa por qué no sale.
                'motivo'    => $motivo,
                // Con guía ya creada, sus bultos son los de la guía: cambiarlos
                // exige anularla en Shalom y volver a crearla.
                'bloqueado' => $conGuia,
                'guia'      => $conGuia ? $s->tracking_number : null,
                'tienda'    => $shalomApi && \App\Services\Tenant\ShalomGuide::usesStoreLabel($s),
                // Lo que lista el rótulo: productos del pedido + lo escrito a mano.
                'contenido' => $s->labelContentLines(),
                'escrito'   => (string) $s->package_content,
                'productos' => count($s->labelContentLines()) - count($s->contentLines()),
            ];
        }

        // Orden: Shalom primero (lo más rápido), agencias, motorizado, recojo.
        $orden = fn ($k) => $k === 'shalom' ? 0 : ($k === 'moto' ? 2 : ($k === 'tienda' ? 3 : 1));
        uksort($grupos, fn ($a, $b) => [$orden($a), $a] <=> [$orden($b), $b]);

        return view('tenant.shipments.label-batch-review', [
            'grupos'  => array_values($grupos),
            'tamanos' => \App\Services\Tenant\ShalomPackage::SIZES,
            'tipico'  => \App\Services\Tenant\ShalomGuide::defaultContent($st),
            'next'    => $next,
            'batch'   => $batch,
        ]);
    }

    /** Guarda los bultos y el peso que se corrigieron en la revisión del lote. */
    public function saveBatchReview(Request $request): \Illuminate\Http\JsonResponse
    {
        $data = $request->validate([
            'rows'          => 'present|array|max:60',
            'rows.*.id'     => 'required|integer',
            'rows.*.bultos' => 'required|integer|min:1|max:99',
            'rows.*.peso'   => 'nullable|numeric|min:0|max:9999',
            'rows.*.tienda' => 'nullable|boolean',
            // Contenido escrito a mano para el rótulo, por envío: {id: texto}.
            'contenidos'    => 'nullable|array|max:60',
            'contenidos.*'  => 'nullable|string|max:2000',
        ]);
        $st = ShippingSetting::current();
        $porId = collect($data['rows'])->keyBy('id');
        $guardados = 0;

        foreach ((array) ($data['contenidos'] ?? []) as $id => $texto) {
            $s = ShippingRequest::find((int) $id);
            if (!$s || $s->is_cancelled) {
                continue;
            }
            $nuevo = trim((string) $texto);
            if ($nuevo !== trim((string) $s->package_content)) {
                ShippingAuditLog::log(ShippingAuditLog::ACTION_EDIT, $s->id, 'package_content', $s->package_content, $nuevo ?: null, 'Revisión del lote');
                $s->forceFill(['package_content' => $nuevo !== '' ? $nuevo : null])->save();
                $guardados++;
            }
        }

        foreach (ShippingRequest::whereIn('id', $porId->keys())->get() as $s) {
            $r = $porId[$s->id];
            // Lo que no entra al lote no se toca (salvo el recojo, que nunca
            // lleva rótulo), y una guía de Shalom ya creada manda sobre sus bultos.
            if ($s->delivery_type !== ShippingRequest::DELIVERY_TIENDA && $s->labelBlockReason(true) !== null) {
                continue;
            }
            if (\App\Services\Tenant\ShalomGuide::replacesLabel($s, $st) && \App\Services\Tenant\ShalomTracking::hasGuide($s)) {
                continue;
            }
            // Shalom sin guía: sale con el rótulo de la tienda o con la guía.
            if ($s->shipping_agency === 'Shalom' && $s->delivery_type === ShippingRequest::DELIVERY_AGENCIA
                && !\App\Services\Tenant\ShalomTracking::hasGuide($s) && array_key_exists('tienda', $r)) {
                \App\Services\Tenant\ShalomGuide::setStoreLabel($s, (bool) $r['tienda']);
            }
            $cambios = [];
            if ((int) $s->package_count !== (int) $r['bultos']) {
                $cambios['package_count'] = (int) $r['bultos'];
            }
            $peso = isset($r['peso']) && $r['peso'] !== '' && $r['peso'] !== null ? round((float) $r['peso'], 2) : null;
            if ($peso !== null && round((float) $s->weight, 2) !== $peso) {
                $cambios['weight'] = $peso;
            }
            if ($cambios) {
                foreach ($cambios as $campo => $valor) {
                    ShippingAuditLog::log(ShippingAuditLog::ACTION_EDIT, $s->id, $campo, $s->getOriginal($campo), $valor, 'Revisión del lote');
                }
                $s->forceFill($cambios)->save();
                $guardados++;
            }
        }

        return response()->json(['success' => true, 'saved' => $guardados]);
    }

    /**
     * Separa de una tanda los envíos que llevan el rótulo OFICIAL de Shalom.
     *
     * Un lote mezcla agencias y cada una tiene su procedimiento: los de Shalom
     * con la cuenta de la tienda necesitan guía antes del rótulo, y su rótulo
     * es el PDF de Shalom; el resto sigue con el de ebaemy.
     *
     * @return array{0:\Illuminate\Support\Collection, 1:\Illuminate\Support\Collection} [shalom, ebaemy]
     */
    private function splitShalom($shipments): array
    {
        $st = ShippingSetting::current();
        [$shalom, $ebaemy] = collect($shipments)->values()
            ->partition(fn ($s) => \App\Services\Tenant\ShalomGuide::replacesLabel($s, $st));

        return [$shalom->values(), $ebaemy->values()];
    }

    /**
     * Crea las guías de Shalom que faltan en una tanda (desde el lote).
     *
     * Usa el tamaño típico de la tienda y los bultos de cada envío. Lo que no
     * se puede decidir sin el operador (sin tamaño típico, vía aérea sin
     * declaración, sin oficina) se devuelve con el motivo y se resuelve en su
     * panel «Guía de Shalom». De a pocos por llamada: cada guía tarda.
     */
    public function shalomBatchCreate(Request $request): \Illuminate\Http\JsonResponse
    {
        $ids = collect((array) $request->input('ids'))->map(fn ($x) => (int) $x)->filter()->unique()->take(10);
        $st = ShippingSetting::current();
        $content = \App\Services\Tenant\ShalomGuide::defaultContent($st);
        $guide = app(\App\Services\Tenant\ShalomGuide::class);
        $out = [];

        foreach (ShippingRequest::whereIn('id', $ids)->get() as $s) {
            $code = $s->shipment_code ?: ('#' . $s->id);
            if (!\App\Services\Tenant\ShalomGuide::replacesLabel($s, $st) || \App\Services\Tenant\ShalomTracking::hasGuide($s)) {
                continue;
            }
            $why = $this->paymentBlocks($s) ? 'Pago sin confirmar' : $s->labelBlockReason(true);
            if ($why) {
                $out[] = ['id' => $s->id, 'code' => $code, 'ok' => false, 'message' => $why];
                continue;
            }
            // Tamaño elegido para ESTE pedido en la revisión del lote; si no, el típico.
            $tam = (string) $request->input('sizes.' . $s->id, '');
            $contenido = isset(\App\Services\Tenant\ShalomPackage::SIZES[$tam]) ? $tam : $content;
            if (!$contenido) {
                $out[] = ['id' => $s->id, 'code' => $code, 'ok' => false, 'message' => 'La tienda no tiene «tamaño típico» de paquete: elige el tamaño en la revisión del lote o configúralo en la política de envío.'];
                continue;
            }
            // Shalom exige la declaración jurada en toda guía desde 2026-11-18
            // (antes solo en aéreo): la misma sugerida que en el diálogo, por las
            // categorías de los productos del pedido. Sin ella el lote rebotaba.
            $items = optional($s->order)->items;
            $items = is_string($items) ? json_decode($items, true) : json_decode(json_encode($items ?: []), true);
            $itemIds = collect($items ?: [])->map(fn ($i) => $i['item_id'] ?? $i['id'] ?? null)->filter()->unique()->values()->all();
            $declaracion = \App\Services\Tenant\ShalomGuide::suggestDeclaration($itemIds)['declaracion'];
            try {
                $r = $guide->create($s, $contenido, null, $declaracion);
                $out[] = ['id' => $s->id, 'code' => $code, 'ok' => true, 'message' => 'Guía ' . ($r['number'] ?: 'creada') . ' · ' . max(1, (int) $s->package_count) . ' bulto(s)'];
            } catch (\Throwable $e) {
                $out[] = ['id' => $s->id, 'code' => $code, 'ok' => false, 'message' => $e->getMessage()];
            }
        }

        return response()->json(['success' => true, 'results' => $out]);
    }

    /**
     * Imprime juntos los rótulos (o tickets) de Shalom de una tanda, una copia
     * por bulto y en el papel que elija el operador. El PDF se arma en el
     * navegador con los PDF oficiales (partials/shalom-pdf-js).
     */
    public function shalomBatchPrint(Request $request)
    {
        $ids = collect(explode(',', (string) $request->query('ids', '')))->map(fn ($x) => (int) trim($x))->filter()->unique()->take(60);
        abort_if($ids->isEmpty(), 404);
        $doc = $request->query('doc') === 'ticket' ? 'ticket' : 'rotulo';
        $st = ShippingSetting::current();

        $listos = collect();
        $fuera = [];
        foreach (ShippingRequest::whereIn('id', $ids)->orderBy('id')->get() as $s) {
            $code = $s->shipment_code ?: ('#' . $s->id);
            $why = $this->paymentBlocks($s) ? 'Pago sin confirmar' : $s->labelBlockReason(false);
            if (!\App\Services\Tenant\ShalomGuide::replacesLabel($s, $st)) {
                $fuera[] = [$code, 'no va por Shalom con tu cuenta'];
            } elseif ($why) {
                $fuera[] = [$code, $why];
            } elseif (!\App\Services\Tenant\ShalomTracking::hasGuide($s)) {
                $fuera[] = [$code, 'todavía no tiene guía de Shalom'];
            } else {
                $listos->push($s);
            }
        }

        return view('tenant.shipments.shalom-batch-print', ['listos' => $listos, 'fuera' => $fuera, 'doc' => $doc]);
    }

    // ── Lotes de impresión ─────────────────────────────────────────────────

    /** Listado de lotes con sus totales y el estado de la ventana de corte. */
    public function batches(Request $request)
    {
        $service = new ShippingBatchService();

        $status = $this->strParam($request, 'estado');
        if (!array_key_exists($status, ShippingPrintBatch::STATUSES)) {
            $status = null;
        }

        $batches = ShippingPrintBatch::query()
            ->when($status, fn ($q) => $q->where('status', $status))
            ->withCount('shipments')
            ->orderByDesc('id')
            ->paginate(\App\Support\PerPage::resolve(20))
            ->withQueryString();

        $window = $service->currentWindow();

        return view('tenant.shipments.batches', [
            'batches'  => $batches,
            'status'   => $status,
            'window'   => $window,
            'ready'    => $service->readyForCurrentBatch(),
            'waiting'  => $service->waitingNextBatch(),
            'openCount'=> ShippingPrintBatch::open()->count(),
        ]);
    }

    /** Crea un lote con los envíos seleccionados en el panel. */
    public function storeBatch(Request $request): RedirectResponse
    {
        $request->validate([
            'ids'    => ['required'],
            'format' => ['nullable', 'in:sticker,a5,a4'],
            'notes'  => ['nullable', 'string', 'max:255'],
        ]);

        $ids = is_array($request->input('ids'))
            ? $request->input('ids')
            : explode(',', (string) $request->input('ids'));

        $result = (new ShippingBatchService())->createBatch(
            $ids,
            $request->input('format', 'a4'),
            $request->input('notes')
        );

        if (!$result['batch']) {
            $detail = collect($result['skipped'])->map(fn ($why, $code) => "{$code}: {$why}")->implode(' · ');

            return back()->with('error', 'No se pudo crear el lote. ' . ($detail ?: 'Ningún envío es elegible.'));
        }

        $msg = "Lote {$result['batch']->code} creado con {$result['added']} envío(s).";
        if (!empty($result['skipped'])) {
            $msg .= ' Quedaron fuera: '
                  . collect($result['skipped'])->map(fn ($why, $code) => "{$code} ({$why})")->implode(', ');
        }

        return redirect()->route('shipments.batches.show', $result['batch'])->with('success', $msg);
    }

    /** Ficha del lote: envíos, historial de impresiones y bitácora. */
    public function showBatch(ShippingPrintBatch $batch)
    {
        $batch->load(['shipments' => fn ($q) => $q->orderBy('priority')->orderBy('id')]);

        return view('tenant.shipments.batch-show', [
            'batch'   => $batch,
            'events'  => $batch->printEvents()->get(),
            'logs'    => $batch->auditLogs()->limit(100)->get(),
            'company' => Company::first(),
        ]);
    }

    /** Retira un envío de un lote todavía abierto. */
    public function removeFromBatch(ShippingRequest $shipment): RedirectResponse|\Illuminate\Http\JsonResponse
    {
        if ($bloqueo = $this->blockIfCancelled($shipment)) {
            return $bloqueo;
        }

        [$ok, $msg] = (new ShippingBatchService())->removeFromBatch($shipment);

        return back()->with($ok ? 'success' : 'error', $msg);
    }

    /** Descarta un lote abierto y libera sus envíos. */
    public function discardBatch(ShippingPrintBatch $batch): RedirectResponse
    {
        [$ok, $msg] = (new ShippingBatchService())->discardBatch($batch);

        return $ok
            ? redirect()->route('shipments.batches')->with('success', $msg)
            : back()->with('error', $msg);
    }

    /** Cierra un lote ya despachado. */
    public function closeBatch(ShippingPrintBatch $batch): RedirectResponse
    {
        [$ok, $msg] = (new ShippingBatchService())->closeBatch($batch);

        return back()->with($ok ? 'success' : 'error', $msg);
    }

    /**
     * Imprime el lote: devuelve los rótulos y, la primera vez, marca el lote
     * como impreso (a partir de ahí sus envíos quedan bloqueados).
     * Las siguientes veces exigen motivo y se registran como reimpresión.
     */
    public function printBatchLabels(Request $request, ShippingPrintBatch $batch)
    {
        $format = strtolower((string) $request->query('format', $batch->format ?: 'a4'));
        if (!in_array($format, ['a5', 'a4'], true)) {
            $format = 'a4';
        }

        $shipments = $batch->shipments()->orderBy('priority')->orderBy('id')->get();

        if ($shipments->isEmpty()) {
            return redirect()->route('shipments.batches.show', $batch)
                             ->with('error', 'El lote no tiene envíos que rotular.');
        }

        $service = new ShippingBatchService();

        if (!$batch->isPrinted()) {
            $service->markPrinted($batch, $shipments->count(), $format);
            $batch->refresh();
        } else {
            // Reimpresión: el motivo llega por query desde el modal del panel.
            $reason = trim((string) $request->query('motivo'));

            if ($reason === '') {
                return redirect()->route('shipments.batches.show', $batch)
                                 ->with('error', 'Indica el motivo de la reimpresión antes de volver a imprimir el lote.');
            }

            $service->registerReprint($batch, $reason, $format);
        }

        [$shalom, $ebaemy] = $this->splitShalom($shipments);

        $items = $ebaemy->map(fn ($s) => [
            'shipment' => $s,
            'ubigeo'   => $this->resolveUbigeo($s),
            'qr'       => $this->makeQr($s),
            'barcode'  => $this->makeBarcode($s),
        ])->all();

        return view('tenant.shipments.label-batch', [
            'items'   => $items,
            'company' => Company::first(),
            'format'  => $format,
            'ids'     => $ebaemy->pluck('id')->implode(','),
            'skipped' => collect(),
            'batch'   => $batch->fresh(),
            'shalom'  => $shalom,
        ]);
    }

    // ── Dashboard logístico ────────────────────────────────────────────────

    /** Indicadores de la operación: revisión, impresión, lotes y modalidades. */
    public function dashboard()
    {
        $service = new ShippingBatchService();
        $setting = ShippingSetting::current();

        $byType = ShippingRequest::where('status', '!=', ShippingRequest::STATUS_ANULADO)
                                 ->selectRaw('delivery_type, count(*) c')
                                 ->groupBy('delivery_type')
                                 ->pluck('c', 'delivery_type');

        $overdue = ShippingRequest::query()
            ->whereNotIn('status', ShippingRequest::CLOSED_STATUSES)
            ->agedBefore(ShippingRequest::agingCutoff($setting->max_days, (bool) $setting->aging_skip_holidays)->toDateString())
            ->count();

        $metrics = [
            'pending_review'   => ShippingRequest::where('status', ShippingRequest::STATUS_RECIBIDO)->count(),
            'pending_print'    => $service->readyForCurrentBatch()->count(),
            'waiting_next'     => $service->waitingNextBatch()->count(),
            'batches_open'     => ShippingPrintBatch::open()->count(),
            'batches_today'    => ShippingPrintBatch::printedToday()->count(),
            'lima'             => (int) ($byType[ShippingRequest::DELIVERY_DOMICILIO] ?? 0),
            'provincia'        => (int) ($byType[ShippingRequest::DELIVERY_AGENCIA] ?? 0),
            'tienda'           => (int) ($byType[ShippingRequest::DELIVERY_TIENDA] ?? 0),
            'cancelled'        => ShippingRequest::where('status', ShippingRequest::STATUS_ANULADO)->count(),
            'restored'         => ShippingRequest::whereNotNull('restored_at')->count(),
            'overdue'          => $overdue,
            'reprints'         => ShippingPrintEvent::reprints()->count(),
        ];

        return view('tenant.shipments.dashboard', [
            'metrics'      => $metrics,
            'window'       => $service->currentWindow(),
            'recentBatches'=> ShippingPrintBatch::orderByDesc('id')->limit(8)->get(),
            'recentLogs'   => ShippingAuditLog::orderByDesc('id')->limit(20)->get(),
            'exceptions'   => ShippingAuditLog::where('is_exception', true)->orderByDesc('id')->limit(10)->get(),
        ]);
    }

    /**
     * Buscador de productos para armar el detalle del paquete.
     *
     * El detalle se escribía a mano, con las faltas de tipeo yendo derecho al
     * rótulo. Esto permite tomar el nombre exacto del catálogo. Devuelve
     * pocos campos y limita a 15 resultados: es un autocompletado, no un
     * listado.
     */
    // ══════════════════════════════════════════════════════════════════════
    // GUÍA DE REMISIÓN
    //
    // El rótulo identifica el paquete; la guía sustenta el traslado. Son
    // documentos distintos y el envío puede tener uno, otro o ambos.
    // ══════════════════════════════════════════════════════════════════════

    /**
     * Abre el formulario de Guía de Remisión con los datos del envío ya
     * cargados. NO emite nada: el formulario es la pantalla donde el operador
     * valida y corrige antes de emitir, que es donde debe estar la decisión
     * porque la guía va a SUNAT y no se deshace con un botón.
     */
    public function generateDispatch(Request $request, ShippingRequest $shipment)
    {
        // El recojo en tienda no genera traslado a un destinatario externo.
        if ($shipment->is_pickup) {
            return back()->with('error',
                'El recojo en tienda no requiere Guía de Remisión: el paquete no viaja, '
                . 'lo retira el propio cliente.');
        }

        if ($shipment->order && ($motivo = $shipment->order->motivoBloqueoModificacion())) {
            return back()->with('error', $motivo);
        }

        if ($shipment->cancelled_at) {
            return back()->with('error', 'El envío está anulado. Restáuralo antes de generar la guía.');
        }

        // Sin duplicados: si ya tiene guía se manda a verla.
        if ($shipment->dispatch_id && !$request->boolean('forzar')) {
            return back()->with('error',
                'Este pedido ya tiene una Guía de Remisión'
                . ($shipment->dispatch_number ? ' (' . $shipment->dispatch_number . ')' : '')
                . '. Usa «Ver guía» para revisarla.');
        }

        $pre = new \App\Services\Tenant\ShipmentDispatchPrefill();

        $persona       = $pre->persona($shipment);
        $direccion     = $pre->direccionEntrega($shipment, $persona);
        $dispatcher_id = $pre->transportista($shipment);
        $items         = $pre->items($shipment);

        // La agencia faltante es bloqueante en provincia: es el dato que
        // define quién traslada, y emitir sin él obliga a anular la guía.
        if (!$dispatcher_id && $shipment->is_agencia && !$request->boolean('sin_agencia')) {
            return back()->with('error', implode(' ', $pre->avisos()));
        }

        // Se recuerda para qué envío es: al guardar, la guía se enlaza sola.
        // Va por sesión y no en el payload para no tocar lo que Facturalo
        // recibe, que es codigo legacy que emite ante SUNAT.
        $request->session()->put('sh_dispatch_for', $shipment->id);

        ShippingAuditLog::log(
            ShippingAuditLog::ACTION_GUIDE_START,
            $shipment->id,
            'dispatch_id',
            null,
            null,
            'Inicio de generación de guía',
            $shipment->print_batch_id
        );

        // La vista de la guia NO usa $items: el componente Vue los lee de
        // `document.items`. Se arma un documento minimo con esa forma, que es
        // lo mismo que hace generate() para las notas de venta.
        $document = [
            // Marca para el formulario: precargar cliente, dirección,
            // transportista y productos aunque no haya documento de origen.
            'from_shipment' => true,
            // Agencia (Shalom, Marvisur…) = transporte PÚBLICO (01): va la
            // empresa transportista. El formulario arranca en privado (02),
            // que borra el transportista y pide conductor y vehículo propios.
            'transport_mode_type_id' => $shipment->is_agencia ? '01' : '02',
            'customer_id'  => $persona->id ?? null,
            'customer'     => $persona ? $persona->toArray() : null,
            'observations' => trim('Envio ' . $shipment->shipment_code
                                   . ($shipment->destination_city ? ' - ' . $shipment->destination_city : '')),
            'items'        => $items,
        ];

        return view('tenant.dispatches.form', [
            'document'            => $document,
            'type'                => null,
            'dispatch'            => null,
            'items'               => $items,
            'sale_note'           => null,
            'parentTable'         => null,
            'parentId'            => null,
            'shipping_address_id' => $direccion,
            'dispatcher_id'       => $dispatcher_id,
            // Contexto propio: la vista lo usa para el aviso y el volver.
            'shipmentSource'      => $shipment,
            'shipmentWarnings'    => $pre->avisos(),
            'shipmentCustomerId'  => $persona->id ?? null,
        ]);
    }

    public function searchItems(Request $request)
    {
        $term = $this->strParam($request, 'q');

        if (mb_strlen($term) < 2) {
            return response()->json([]);
        }

        // Se busca por palabras y TODAS deben aparecer: "cerezo rojo" tiene que
        // traer el cerezo rojo, no todo lo que sea cerezo o todo lo que sea rojo.
        $words = array_slice(preg_split('/\s+/u', $term, -1, PREG_SPLIT_NO_EMPTY), 0, 4);

        try {
            $q = \App\Models\Tenant\Item::query();

            foreach ($words as $word) {
                $like = '%' . $word . '%';
                $q->where(function ($w) use ($like) {
                    $w->where('description', 'like', $like)
                      ->orWhere('internal_id', 'like', $like)
                      ->orWhere('name', 'like', $like);
                });
            }

            // Orden por relevancia. Sin esto, buscar "bo" devolvía primero todos
            // los "Árbol..." (á-r-BO-l): coincidencias reales pero inservibles.
            // Manda el código exacto, luego lo que EMPIEZA con lo tecleado, luego
            // lo que lo tiene al inicio de una palabra, y al final el resto.
            $q->orderByRaw(
                'CASE WHEN internal_id = ? THEN 0'
                . ' WHEN description LIKE ? THEN 1'
                . ' WHEN internal_id LIKE ? THEN 2'
                . ' WHEN description LIKE ? THEN 3'
                . ' ELSE 4 END, active DESC, description',
                [$term, $term . '%', $term . '%', '% ' . $term . '%']
            );

            $rows = $q->limit(15)->get(['id', 'description', 'internal_id', 'stock', 'active']);

            return response()->json($rows->map(fn ($i) => [
                'id'    => $i->id,
                'name'  => trim((string) $i->description) ?: 'Producto',
                'code'  => $i->internal_id,
                'stock' => $i->stock !== null ? (float) $i->stock : null,
                'off'   => ! $i->active,
            ])->values());
        } catch (\Throwable $e) {
            Log::warning('[Shipments] Búsqueda de productos falló: ' . $e->getMessage());
            return response()->json([]);
        }
    }

    /** Bitácora completa de un envío (modal del panel). */
    public function auditTrail(ShippingRequest $shipment)
    {
        return response()->json([
            'code' => $shipment->shipment_code,
            'logs' => $shipment->auditLogs()->limit(100)->get()->map(fn ($l) => [
                'action'    => $l->action_label,
                'summary'   => $l->summary,
                'notes'     => $l->notes,
                'user'      => $l->user_name,
                'exception' => $l->is_exception,
                'at'        => optional($l->created_at)->format('d/m/Y H:i'),
            ])->values(),
        ]);
    }

    /** Comprobante interno de entrega para los recojos en tienda. */
    public function pickupReceipt(ShippingRequest $shipment)
    {
        abort_unless($shipment->is_pickup, 404);

        return view('tenant.shipments.pickup-receipt', [
            'shipment' => $shipment,
            'company'  => Company::first(),
        ]);
    }

    /** Ubigeo completo (distrito/provincia/departamento) para el rótulo. */
    private function resolveUbigeo(ShippingRequest $shipment): ?array
    {
        if (!$shipment->district_id) {
            return null;
        }
        $dist = District::with('province.department')->find($shipment->district_id);
        if (!$dist) {
            return null;
        }
        $prov = $dist->province;
        $dep  = $prov ? $prov->department : null;
        return [
            'district'   => $dist->description,
            'province'   => $prov ? $prov->description : null,
            'department' => $dep ? $dep->description : null,
        ];
    }

    /**
     * QR (PNG base64) del rótulo. En domicilio → abre la NAVEGACIÓN en Google
     * Maps (para el motorizado). En agencia → la página de estado rápido.
     */
    private function makeQr(ShippingRequest $shipment): ?string
    {
        try {
            if ($shipment->is_domicilio && $shipment->has_coords) {
                $url = $shipment->courier_directions_url;
            } else {
                $url = url('registro-envio/' . $shipment->id . '/estado-rapido');
            }
            return (new \App\CoreFacturalo\Helpers\QrCode\QrCodeGenerate())->displayPNGBase64($url, 220, 'M');
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Cliente existente por documento: devuelve los datos del último envío con
     * ese DNI/RUC para autocompletar (público, throttled).
     */
    public function findClient(string $document)
    {
        $doc = preg_replace('/\D+/', '', $document);
        if (!in_array(strlen($doc), [8, 11], true)) {
            return response()->json(['found' => false]);
        }
        $s = ShippingRequest::where('dni', $doc)->latest('id')->first();
        if (!$s) {
            return response()->json(['found' => false]);
        }
        return response()->json([
            'found' => true,
            'name'  => $s->full_name,
            'data'  => [
                'full_name'            => $s->full_name,
                'phone'                => $s->phone,
                'shipping_destination' => $s->shipping_destination,
                'reference'            => $s->reference,
                'department_id'        => $s->department_id,
                'province_id'          => $s->province_id,
                'district_id'          => $s->district_id,
                'shipping_agency'      => $s->shipping_agency,
            ],
        ]);
    }

    /**
     * Guía de envío pública, por código de envío (para el seguimiento del
     * cliente). Muestra inline o descarga con ?download=1.
     */
    public function publicGuide(Request $request, string $code)
    {
        $shipment = ShippingRequest::where('shipment_code', $code)->first();
        abort_unless(
            $shipment && $shipment->shipping_guide_path && Storage::exists($shipment->shipping_guide_path),
            404
        );

        $ext  = strtolower(pathinfo($shipment->shipping_guide_path, PATHINFO_EXTENSION));
        $mime = $ext === 'pdf' ? 'application/pdf' : ($ext === 'png' ? 'image/png' : 'image/jpeg');
        $disp = $request->boolean('download') ? 'attachment' : 'inline';

        return response(Storage::get($shipment->shipping_guide_path), 200, [
            'Content-Type'        => $mime,
            'Content-Disposition' => $disp . '; filename="guia-' . ($shipment->tracking_number ?: $shipment->shipment_code) . '.' . $ext . '"',
        ]);
    }

    /** Normaliza un celular peruano a formato internacional (51XXXXXXXXX) o null. */
    private function waPhone($raw): ?string
    {
        $p = preg_replace('/\D+/', '', (string) $raw);
        if (strlen($p) === 9 && $p[0] === '9') {
            $p = '51' . $p;
        }
        return strlen($p) >= 11 ? $p : null;
    }

    /** WhatsApp automático al cliente cuando cambia el estado del envío. */
    private function notifyStatusChange(ShippingRequest $shipment): void
    {
        try {
            $body = ShippingRequest::statusWhatsappMessage($shipment->status, $shipment->delivery_type);
            if (!$body) {
                return; // este estado no notifica
            }
            $phone = $this->waPhone($shipment->phone);
            if (!$phone) {
                return;
            }
            $name     = \Illuminate\Support\Str::of($shipment->full_name)->before(' ');
            $trackUrl = url('envio/seguimiento?code=' . $shipment->shipment_code);
            $msg = "Hola {$name} 👋\n\n{$body}\n\nCódigo: *{$shipment->shipment_code}*\n🔎 Seguimiento:\n{$trackUrl}";
            dispatch(\App\Jobs\SendWhatsAppMessage::text($phone, $msg));
        } catch (\Throwable $e) {
            \Log::warning('[shipping] WhatsApp de estado no enviado: ' . $e->getMessage());
        }
    }

    /** WhatsApp "registro recibido" apenas el cliente registra su envío. */
    private function notifyClientRegistered(ShippingRequest $shipment): void
    {
        try {
            $phone = $this->waPhone($shipment->phone);
            if (!$phone) {
                return;
            }
            $name     = \Illuminate\Support\Str::of($shipment->full_name)->before(' ');
            $trackUrl = url('envio/seguimiento?code=' . $shipment->shipment_code);
            // Nombre COMERCIAL de la tienda (marca), no el nombre legal/persona:
            // title_web es la marca que configura cada tenant (ej. "Grupo Alasitas").
            $c        = Company::first();
            $tienda   = ($c->title_web ?? null) ?: ($c->trade_name ?? null) ?: ($c->name ?? null) ?: 'la tienda';

            $msg  = "Hola {$name} 👋\n\nTus datos fueron registrados correctamente.\n\n";
            if ($shipment->is_domicilio) {
                $msg .= "🏍️ Tu pedido será entregado por nuestro *motorizado* hasta tu dirección.\n\n";
            } else {
                $msg .= "📦 Tu pedido será enviado mediante *agencia de transporte*.\n";
                $msg .= "Cuando sea despachado recibirás la guía de envío.\n\n";
            }
            // El numero que se le da al cliente es el de su PEDIDO: es el que
            // el operador puede buscar en el panel y el que sale en el rotulo.
            // El ENV- baja a linea secundaria porque es el que resuelve el
            // enlace de seguimiento, pero ya no es lo que se le pide guardar.
            if ($ref = $shipment->orderRef()) {
                $msg .= "N° de pedido:\n*{$ref}*\n\n";
                $msg .= "Código de envío: {$shipment->shipment_code}\n\n";
            } else {
                $msg .= "Código:\n*{$shipment->shipment_code}*\n\n";
            }
            $msg .= "🔎 Consulta tu seguimiento aquí:\n{$trackUrl}\n\n";
            $msg .= "Gracias por comprar en {$tienda}.";
            dispatch(\App\Jobs\SendWhatsAppMessage::text($phone, $msg));
        } catch (\Throwable $e) {
            \Log::warning('[shipping] WhatsApp de registro no enviado: ' . $e->getMessage());
        }
    }

    /**
     * Aviso automático al NEGOCIO por WhatsApp con todos los datos del pedido
     * recién registrado (al número configurado en la config de tienda). Así el
     * encargado recibe el pedido sin depender de que el cliente lo reenvíe.
     */
    private function notifyStoreNewOrder(ShippingRequest $shipment): void
    {
        try {
            $to = ShippingSetting::current()->orders_wa;
            if (!$to) {
                return; // no hay número de pedidos configurado
            }
            dispatch(\App\Jobs\SendWhatsAppMessage::text($to, $this->buildOrderSummary($shipment)));
        } catch (\Throwable $e) {
            \Log::warning('[shipping] WhatsApp de pedido al negocio no enviado: ' . $e->getMessage());
        }
    }

    /** Resumen del pedido (para el aviso al negocio). Incluye datos internos. */
    private function buildOrderSummary(ShippingRequest $s): string
    {
        $c      = Company::first();
        $tienda = ($c->title_web ?? null) ?: ($c->trade_name ?? null) ?: ($c->name ?? null) ?: 'la tienda';
        $L = [];
        $L[] = "📦 *NUEVO PEDIDO* — {$tienda}";
        // El encargado busca en el panel de Pedidos, que rotula por
        // `orders.id`: darle solo el ENV- lo obligaba a traducir a mano.
        if ($ref = $s->orderRef()) {
            $L[] = "Pedido: *{$ref}*";
            $L[] = "Envío: {$s->shipment_code}";
        } else {
            $L[] = "Código: *{$s->shipment_code}*";
        }
        $L[] = "";
        $L[] = "👤 Cliente: {$s->full_name}";
        if ($s->dni)   $L[] = "🪪 {$s->document_label}: {$s->dni}";
        if ($s->phone) $L[] = "📱 Celular: {$s->phone}";
        $L[] = "";
        if ($s->is_domicilio) {
            $L[] = "🏍️ *Entrega a domicilio*";
            if ($s->formatted_address || $s->shipping_destination) $L[] = "📍 Dirección: " . ($s->formatted_address ?: $s->shipping_destination);
            if ($s->reference)      $L[] = "📌 Referencia: {$s->reference}";
            if ($s->maps_link)      $L[] = "🗺️ Ubicación: {$s->maps_link}";
            if ($s->distance_km)    $L[] = "🛵 Distancia: " . ($s->distance_text ?: ($s->distance_km . ' km')) . ($s->duration_text ? " · ~{$s->duration_text}" : '');
            if ($p = $s->priceLabel('GRATIS')) $L[] = "💵 Costo aprox. de envío: {$p}";
        } else {
            $L[] = "📦 *Envío por agencia*";
            if ($s->destination_city)     $L[] = "🏙️ Destino: {$s->destination_city}";
            if ($s->shipping_agency)      $L[] = "🏢 Agencia: {$s->shipping_agency}";
            if ($s->shipping_destination) $L[] = "📍 Dirección: {$s->shipping_destination}";
            if ($s->reference)            $L[] = "📌 Referencia: {$s->reference}";
            if ($p = $s->priceLabel('🎁 GRATIS')) $L[] = "💵 Servicio tienda→agencia: {$p}";
        }
        if ($s->package_content) $L[] = "📦 Contenido: {$s->package_content}";
        if ($s->notes)           $L[] = "📝 Nota: {$s->notes}";
        $L[] = "";
        $L[] = "🔎 Seguimiento: " . url('envio/seguimiento?code=' . $s->shipment_code);
        return implode("\n", $L);
    }

    /**
     * Notifica al cliente por WhatsApp que su envío salió (guía + agencia +
     * link de seguimiento). Async vía el job del ERP; best-effort (no rompe
     * la subida de guía si WhatsApp no está configurado o falla).
     */
    private function notifyClientShipped(ShippingRequest $shipment): void
    {
        try {
            $phone = $this->waPhone($shipment->phone);
            if (!$phone) {
                return; // sin celular válido
            }

            $name     = \Illuminate\Support\Str::of($shipment->full_name)->before(' ');
            $trackUrl = url('envio/seguimiento?code=' . $shipment->shipment_code);

            $msg  = "¡Hola {$name}! 📦\n\nTu envío *{$shipment->shipment_code}* ya salió.\n";
            if ($shipment->shipping_agency) $msg .= "🚚 Agencia: {$shipment->shipping_agency}\n";
            if ($shipment->tracking_number) $msg .= "📄 Guía: {$shipment->tracking_number}\n";
            if ($shipment->destination_city) $msg .= "📍 Destino: {$shipment->destination_city}\n";
            $msg .= "\n🔎 Sigue tu envío aquí:\n{$trackUrl}\n\n¡Gracias por tu compra!";

            dispatch(\App\Jobs\SendWhatsAppMessage::text($phone, $msg));
        } catch (\Throwable $e) {
            \Log::warning('[shipping] WhatsApp de envío no enviado: ' . $e->getMessage());
        }
    }

    /** Código de barras Code128 (PNG base64) del código del envío. */
    private function makeBarcode(ShippingRequest $shipment): ?string
    {
        try {
            $gen = new \Picqer\Barcode\BarcodeGeneratorPNG();
            return base64_encode($gen->getBarcode((string) $shipment->shipment_code, $gen::TYPE_CODE_128, 2, 45));
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Página de estado rápido (la abre el QR del rótulo). Muestra el envío y
     * botones grandes para marcar preparando / listo / enviado / entregado.
     */
    public function quickStatus(ShippingRequest $shipment)
    {
        return view('tenant.shipments.quick-status', [
            'shipment' => $shipment,
            'company'  => Company::first(),
            'statuses' => ShippingRequest::STATUSES,
        ]);
    }

    /**
     * Tablero del MOTORIZADO: lista de entregas a domicilio con nombre, celular,
     * dirección, mapa y botón "Abrir en Google Maps" (navegación directa).
     */
    public function couriers(Request $request)
    {
        $query = ShippingRequest::query()->domicilio()->latest('id');

        $view = $request->input('view', 'activos');
        if ($view === 'entregados') {
            $query->where('status', ShippingRequest::STATUS_ENTREGADO)
                  ->whereDate('sent_at', now()->toDateString());
        } elseif ($view !== 'todos') {
            $query->courierActive();
            $view = 'activos';
        }

        $s = trim((string) $request->input('q', ''));
        if ($s !== '') {
            $sNum = preg_replace('/\D+/', '', $s);

            $query->where(function ($w) use ($s, $sNum) {
                $w->where('full_name', 'like', "%{$s}%")
                  ->orWhere('shipment_code', 'like', "%{$s}%")
                  ->orWhere('phone', 'like', "%{$s}%")
                  ->orWhere('dni', 'like', "%{$s}%");

                if ($sNum !== '' && $sNum !== $s) {
                    $w->orWhere('dni', 'like', "%{$sNum}%")
                      ->orWhere('phone', 'like', "%{$sNum}%");
                }
            });
        }

        // Filas por página (selector del pie de tabla).
        $perPage = (int) $request->input('per_page', 20);
        if (!in_array($perPage, [10, 20, 50, 100], true)) {
            $perPage = 20;
        }
        $shipments = $query->paginate($perPage)->withQueryString();

        return view('tenant.shipments.couriers', [
            'company'   => Company::first(),
            'shipments' => $shipments,
            'view'      => $view,
            'q'         => $s,
            'statuses'  => ShippingRequest::STATUSES,
            'mapsKey'   => config('services.google_maps.key'),
            'counts'    => [
                'activos'    => ShippingRequest::courierActive()->count(),
                'entregados' => ShippingRequest::domicilio()->where('status', ShippingRequest::STATUS_ENTREGADO)
                                   ->whereDate('sent_at', now()->toDateString())->count(),
                'todos'      => ShippingRequest::domicilio()->count(),
            ],
        ]);
    }

    /** Descarga/streaming de la guía de envío (archivo privado del tenant). */
    public function downloadGuide(ShippingRequest $shipment)
    {
        // Un pedido anulado no expone sus documentos. Se comprueba en el
        // servidor porque la guia es un ARCHIVO con URL propia: ocultar el
        // boton no impide pegar el enlace.
        if ($shipment->order && $shipment->order->estaAnulado()) {
            abort(403, 'Este pedido está anulado y no puede modificarse.');
        }

        abort_unless($shipment->shipping_guide_path && Storage::exists($shipment->shipping_guide_path), 404);

        $ext  = strtolower(pathinfo($shipment->shipping_guide_path, PATHINFO_EXTENSION));
        $mime = $ext === 'pdf' ? 'application/pdf' : ($ext === 'png' ? 'image/png' : 'image/jpeg');

        return response(Storage::get($shipment->shipping_guide_path), 200, [
            'Content-Type'        => $mime,
            'Content-Disposition' => 'inline; filename="guia-' . ($shipment->tracking_number ?: $shipment->shipment_code) . '.' . $ext . '"',
        ]);
    }

    // ── Formulario público (lo llena el cliente) ───────────────────────────

    /**
     * Seguimiento público: el cliente consulta su envío.
     *
     * Acepta las DOS referencias, y el orden importa. Antes, un código
     * numérico se resolvía contra `shipping_requests.id`, así que teclear el
     * número de pedido -el único que el cliente ve en su confirmación- devolvía
     * el envío con ESE id, que es el de otro cliente: no daba error, daba un
     * paquete ajeno con su nombre y su ciudad.
     *
     * Ahora un número es SIEMPRE un número de pedido. El id crudo del envío
     * deja de ser consultable: nunca se le enseñó a nadie, y mantenerlo vivo
     * es justo lo que abría la fuga.
     */
    public function publicTracking(Request $request)
    {
        $code     = trim((string) $request->query('code', ''));
        $shipment = null;
        $notFound = false;

        if ($code !== '') {
            // El cliente copia y pega lo que ve: «Pedido #000297», con ceros
            // a la izquierda y con almohadilla. Se limpia antes de mirar.
            $limpio = ltrim(trim($code), '#');
            $limpio = trim(preg_replace('/^pedido\s*#?/i', '', $limpio));

            $shipment = ShippingRequest::where('shipment_code', strtoupper($limpio))->first();

            // El N° de pedido es correlativo: cualquiera puede probar 1, 2, 3…
            // Por él se muestra solo el estado; la guía, el código, la
            // ubicación y la imagen de la guía exigen el código ENV- completo.
            if (!$shipment && ctype_digit($limpio)) {
                $shipment = ShippingRequest::where('order_id', (int) $limpio)
                    ->latest('id')
                    ->first();
                $limited = (bool) $shipment;
            }

            $notFound = !$shipment;
        }
        // El estado de Shalom llega por webhook y por la consulta periódica:
        // la página pública NO llama al API (cuota compartida y 25 s de espera).

        return view('tenant.shipments.tracking', [
            'company'     => Company::first(),
            'code'        => $code,
            'shipment'    => $shipment,
            'notFound'    => $notFound,
            'limited'     => $limited ?? false,
            'statuses'    => ShippingRequest::STATUSES,
            'statusOrder' => ShippingRequest::statusOrderFor($shipment?->delivery_type),
        ]);
    }

    /**
     * Ticket oficial de Shalom (imagen con su QR) para el seguimiento público.
     *
     * El cliente lo muestra en la agencia y escanean el QR en vez de dictar.
     * Exige el código ENV- completo Y el DNI de quien recibe o recoge: el
     * código es casi correlativo y el QR sirve para retirar el paquete.
     */
    public function publicTicket(Request $request)
    {
        $code = strtoupper(trim((string) $request->query('code', '')));
        $dni = preg_replace('/\D/', '', (string) $request->query('dni', ''));
        $s = $code !== '' ? ShippingRequest::where('shipment_code', $code)->first() : null;
        $docs = $s ? array_filter([preg_replace('/\D/', '', (string) $s->dni), preg_replace('/\D/', '', (string) $s->pickup_person_dni)]) : [];

        if (!$s || strlen($dni) < 8 || !in_array($dni, $docs, true) || !\App\Services\Tenant\ShalomTracking::applies($s)) {
            abort(404);
        }
        try {
            $png = app(\App\Services\Tenant\ShalomGuide::class)->voucherImage($s);
        } catch (\Throwable $e) {
            Log::info('Ticket de Shalom no disponible para el seguimiento: ' . $e->getMessage());
            abort(404);
        }
        if (!str_starts_with($png, "\x89PNG")) {
            abort(404);
        }

        return response($png, 200, [
            'Content-Type'        => 'image/png',
            'Cache-Control'       => 'private, no-store',
            'Content-Disposition' => 'inline; filename="ticket-shalom-' . $s->tracking_number . '.png"',
        ]);
    }

    /**
     * Formulario público de datos de entrega de un PEDIDO existente.
     *
     * GET /pedido/{external_id}/datos-envio
     *
     * Es el reemplazo del alta suelta: el cliente ya compró, y aquí solo
     * completa a dónde le llega. Nunca se crea un `Order` desde el público.
     *
     * El token es el `external_id` del pedido: un UUID que ya existe, no se
     * expone en ninguna pantalla pública y no es enumerable. No hace falta una
     * columna nueva ni un token paralelo que caducar y mantener.
     */
    public function publicOrderForm(string $externalId)
    {
        $order = $this->resolvePublicOrder($externalId);

        $linker   = app(\App\Services\Tenant\OrderShipmentLinker::class);
        $shipment = $linker->current($order);

        // Si ya completó sus datos, no se le pide todo otra vez: se le muestra
        // el seguimiento de lo que ya registró.
        if ($shipment && $shipment->status !== ShippingRequest::STATUS_RECIBIDO) {
            return redirect()->route('shipments.public.tracking', ['code' => $shipment->shipment_code]);
        }

        // La lista blanca se aplica a las DOS ramas. Sin esto, el alta mandaba
        // el prellenado entero —nombre del comprador incluido— a una página
        // pública que ni siquiera puede usar esos campos.
        $campos  = $this->publicPrefillFields();
        $prefill = $shipment
            ? $shipment->only($campos)
            : array_intersect_key($linker->prefill($order), array_flip($campos));

        return $this->publicForm([
            'order'    => $order,
            'shipment' => $shipment,
            'prefill'  => $prefill,
        ]);
    }

    /**
     * Guarda los datos de entrega que el cliente completó para SU pedido.
     *
     * POST /pedido/{external_id}/datos-envio
     *
     * Nunca crea un pedido y nunca crea un segundo envío: delega en
     * OrderShipmentLinker::ensure(), que resuelve ambas cosas.
     */
    public function publicOrderStore(Request $request, string $externalId): RedirectResponse
    {
        $order  = $this->resolvePublicOrder($externalId);
        $linker = app(\App\Services\Tenant\OrderShipmentLinker::class);

        $data = $this->validateShipment($request, true);
        unset($data['order_id']);   // el pedido lo fija la URL, no el cuerpo

        $data['accepted_terms'] = true;

        $existed  = (bool) $linker->current($order);
        $shipment = $linker->ensure($order, $data);

        // Los avisos solo en el ALTA: reenviarlos cada vez que el cliente
        // corrige un dígito del teléfono seria spam para él y para la tienda.
        if (!$existed) {
            $this->notifyClientRegistered($shipment);
            $this->notifyStoreNewOrder($shipment);
        }

        $joined = $this->joinRaffleFromShipment($request, $shipment);

        return redirect()->route('shipments.public.order_form', ['external_id' => $externalId])
            ->with('shipment_code', $shipment->shipment_code)
            ->with('shipment_type', $shipment->delivery_type)
            ->with('joined_raffle', $joined)
            ->with('success', 'Registramos los datos de entrega de tu pedido.');
    }

    /**
     * Pedido del enlace público, o 404.
     *
     * Un pedido cancelado no admite datos de entrega: dejar que el cliente los
     * complete le haría creer que su compra sigue viva.
     */
    /**
     * Página mínima donde el cliente SOLO elige su oficina de Shalom.
     *
     * GET /pedido/{external_id}/oficina
     *
     * Para los envíos que llegaron sin oficina: en vez de que el supervisor
     * la elija por el cliente, el panel le manda este enlace. Mismo token que
     * datos-envio (el UUID del pedido). Lo ya despachado no se toca.
     */
    public function publicOfficeForm(string $externalId)
    {
        [$order, $shipment] = $this->resolveOfficeShipment($externalId);

        $catalog = app(ShalomAgencyCatalog::class)->forDistrict((string) $shipment->district_id);
        $company = Company::first();

        try {
            $storeColor = \App\Models\Tenant\ConfigurationEcommerce::first()->color_ecommerce ?? null;
        } catch (\Throwable $e) {
            $storeColor = null;
        }

        return view('tenant.shipments.public_office', [
            'storeName' => optional($company)->title_web ?: (optional($company)->trade_name ?: (optional($company)->name ?: 'la tienda')),
            'brand'     => \App\Services\Tenant\StoreBrandColor::palette($storeColor),
            'order'     => $order,
            'shipment'  => $shipment,
            'scope'     => $catalog['scope'],
            'offices'   => array_merge($catalog['offices'], $catalog['others'] ?? []),
            'saved'     => session('office_saved'),
        ]);
    }

    /** POST /pedido/{external_id}/oficina */
    public function publicOfficeStore(Request $request, string $externalId): RedirectResponse
    {
        [, $shipment] = $this->resolveOfficeShipment($externalId);

        $request->validate(['agency_office_id' => 'required|integer|min:1'], [
            'agency_office_id.required' => 'Toca la oficina donde recogerás tu paquete.',
        ]);

        // Misma regla que el formulario completo: oficina vigente y del
        // departamento del envío; nombre y dirección salen del catálogo.
        $data = $this->applyAgencyOffice($request, [
            'shipping_agency'  => 'Shalom',
            'district_id'      => $shipment->district_id,
            'agency_office_id' => (int) $request->input('agency_office_id'),
            'shalom_air'       => (bool) ($shipment->shalom_air ?? false),
        ], true);

        if (empty($data['agency_office_id'])) {
            return back()->withErrors(['agency_office_id' => 'Esa oficina ya no está disponible. Elige otra de la lista.']);
        }

        $antes = $shipment->agency_office_name ?: ($shipment->reference ?: null);
        $shipment->fill(array_intersect_key($data, array_flip([
            'agency_office_id', 'agency_office_name', 'agency_office_address', 'shalom_air', 'reference',
        ])))->save();

        ShippingAuditLog::log(
            ShippingAuditLog::ACTION_EDIT,
            $shipment->id,
            'agency_office_id',
            $antes,
            $shipment->agency_office_name,
            'Oficina de Shalom elegida por el cliente desde su enlace'
        );

        return back()->with('office_saved', $shipment->agency_office_name);
    }

    /**
     * Pedido + envío vigente para el enlace de oficina. 404 si no aplica:
     * sin envío, no es Shalom, ya despachado/anulado o sin destino.
     */
    private function resolveOfficeShipment(string $externalId): array
    {
        $order = $this->resolvePublicOrder($externalId);
        $shipment = app(\App\Services\Tenant\OrderShipmentLinker::class)->current($order);

        abort_if(!$shipment || !ShippingRequest::hasAgencyOffice()
            || $shipment->shipping_agency !== 'Shalom'
            || empty($shipment->district_id)
            || in_array($shipment->status, ShippingRequest::LABEL_LOCKED_STATUSES, true), 404);

        return [$order, $shipment];
    }

    private function resolvePublicOrder(string $externalId): \App\Models\Tenant\Order
    {
        abort_unless(ShippingRequest::moduleInstalled(), 404);

        $order = \App\Models\Tenant\Order::where('external_id', $externalId)->first();

        abort_if(!$order || (int) $order->status_order_id === 5, 404);

        return $order;
    }

    /**
     * Campos que el formulario público sabe prellenar.
     *
     * Corta: el formulario NO tiene campos de paquete (contenido, bultos,
     * peso, notas) —esos los carga el encargado desde el panel— y el nombre lo
     * gobierna la consulta a RENIEC/SUNAT. Mandar lo que la vista no puede
     * usar solo engorda el payload y hace creer que se prellena más de lo que
     * se prellena.
     */
    private function publicPrefillFields(): array
    {
        return ['dni', 'document_type', 'phone', 'shipping_destination', 'reference'];
    }

    /**
     * Variables que necesita la ficha de envío (partials shipment-form-*).
     *
     * La comparten el formulario público y el modal del panel. Vive en un
     * solo lugar a proposito: cuando el panel empezo a usar la misma ficha,
     * le faltaban storeAddress, agencyFee y agencyFree y la pantalla entera
     * tiraba 500.
     */
    private function shipmentFormData(): array
    {
        $store = ShippingSetting::current();

        return [
            'departments'   => Department::orderBy('description')->get(['id', 'description']),
            'mapsKey'       => config('services.google_maps.key'),
            'storeLat'      => $store->store_latitude,
            'storeLng'      => $store->store_longitude,
            'storeAddress'  => $store->store_address,
            'pricePerKm'    => $store->has_pricing ? (float) $store->price_per_km : null,
            'basePrice'     => (float) $store->base_price,
            'minPrice'      => (float) $store->min_price,
            'agencyFee'     => (float) $store->agency_fee,
            'agencyFeeMode' => $store->fee_mode,
            'agencyFree'    => $store->agency_is_free,
            'agencyShow'    => $store->shows_agency_fee,
            'maxDays'       => $store->max_days,
        ];
    }

    /**
     * @param array $orderContext Contexto del pedido cuando el formulario se
     *                            abre desde su enlace. Vacío = alta suelta
     *                            clásica, que sigue funcionando igual.
     */
    public function publicForm(array $orderContext = [])
    {
        $company = Company::first();

        $store = ShippingSetting::current();

        // En la pantalla de éxito, cargar el envío recién registrado para armar
        // el mensaje de WhatsApp con TODOS los datos que reenvía el cliente.
        $sent = session('shipment_code');
        $sentShipment = $sent ? ShippingRequest::where('shipment_code', $sent)->first() : null;

        try {
            $storeColor = \App\Models\Tenant\ConfigurationEcommerce::first()->color_ecommerce ?? null;
        } catch (\Throwable $e) {
            $storeColor = null;
        }

        return view('tenant.shipments.public', [
            'company'      => $company,
            'storeName'    => optional($company)->title_web ?: (optional($company)->trade_name ?: (optional($company)->name ?: 'la tienda')),
            // Color de la tienda, oscurecido si hace falta para que se lea.
            'brand'        => \App\Services\Tenant\StoreBrandColor::palette($storeColor),
            // Cuándo sale y cuándo llega, por modalidad (política de envío).
            'eta'          => (new \App\Services\Tenant\ShippingEta())->forForm($store),
            // ¿Se ofrece aéreo? (la tienda lo permite y su oficina lo atiende)
            'shalomAir'    => (bool) ($store->shalom_origin_id && ($store->shalom_air_enabled ?? true)
                && rescue(fn () => \App\Models\System\ShalomAgency::where('air', true)->whereKey($store->shalom_origin_id)->exists(), false, false)),
            'orderSummary' => isset($orderContext['order']) ? $this->publicOrderSummary($orderContext['order']) : null,
            // Pantalla final: llegada según Shalom para la oficina elegida.
            'sentArrival'  => ($sentShipment && ShippingRequest::hasAgencyOffice() && $sentShipment->agency_office_id
                                && ($sq = $this->shalomQuoteFor((int) $sentShipment->agency_office_id, (bool) ($sentShipment->shalom_air ?? false))) && $sq['hours'])
                ? (new \App\Services\Tenant\ShippingEta())->shalomArrival($sq['hours'], $store) + ['hours' => $sq['hours'], 'office' => $sentShipment->agency_office_name]
                : null,
            'sent'         => $sent,
            'sentType'     => session('shipment_type'),
            'sentShipment' => $sentShipment,
            'ordersWa'     => $store->orders_wa,
            'departments'  => Department::orderBy('description')->get(['id', 'description']),
            'mapsKey'      => config('services.google_maps.key'),
            'storeLat'     => $store->store_latitude,
            'storeLng'     => $store->store_longitude,
            'pricePerKm'   => $store->has_pricing ? (float) $store->price_per_km : null,
            'basePrice'    => (float) $store->base_price,
            'minPrice'     => (float) $store->min_price,
            'agencyFee'    => (float) $store->agency_fee,
            // El modo manda sobre el monto: sin esto "0" y "sin configurar"
            // llegan iguales al formulario y no se puede decir GRATIS.
            'agencyFeeMode' => $store->fee_mode,
            'agencyFree'    => $store->agency_is_free,
            'agencyShow'    => $store->shows_agency_fee,
            // Dirección de la tienda: se muestra en la rama de recojo para que
            // el cliente sepa a dónde ir.
            'storeAddress' => $store->store_address,
            'mpReel'       => $this->marketplaceReel(),
            // Sorteo vigente: si lo hay, el cliente puede sumarse desde el
            // mismo formulario sin recibir ningún enlace aparte.
            'raffle'       => Raffle::publicActive(),
            'maxDays'      => $store->max_days,
            // Contexto de pedido. Por defecto null / ruta clásica: el
            // formulario suelto no cambia en nada.
            'order'        => $orderContext['order'] ?? null,
            'orderPrefill' => $orderContext['prefill'] ?? [],
            'formAction'   => isset($orderContext['order'])
                ? route('shipments.public.order_store', ['external_id' => $orderContext['order']->external_id])
                : route('shipments.public.store'),
        ]);
    }

    /**
     * Lo que compró, para que el cliente reconozca su pedido en el formulario.
     * Solo nombre, cantidad, miniatura e importe: nada de costos ni datos
     * internos del ítem.
     */
    private function publicOrderSummary(\App\Models\Tenant\Order $order): array
    {
        $lines = [];
        foreach ((array) $order->items as $it) {
            $it = (array) $it;
            $name = trim((string) ($it['description'] ?? $it['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $img = trim((string) ($it['image_small'] ?? $it['image'] ?? ''));
            if ($img !== '' && !str_contains($img, 'imagen-no-disponible') && !preg_match('#^https?://#', $img)) {
                $img = asset('storage/uploads/items/' . $img);
            }
            $qty = (float) ($it['quantity'] ?? 1);
            $lines[] = [
                'name'  => \Illuminate\Support\Str::limit($name, 70),
                'qty'   => $qty == (int) $qty ? (int) $qty : $qty,
                'image' => ($img !== '' && !str_contains($img, 'imagen-no-disponible')) ? $img : null,
                'total' => (float) ($it['subtotal'] ?? ((float) ($it['sale_unit_price'] ?? $it['unit_price'] ?? 0) * $qty)),
            ];
        }

        return [
            'number' => str_pad($order->id, 6, '0', STR_PAD_LEFT),
            'lines'  => array_slice($lines, 0, 6),
            'more'   => max(0, count($lines) - 6),
            'total'  => (float) $order->total,
        ];
    }

    /**
     * Productos de ESTA tienda publicados en el marketplace, para el carrusel
     * de venta cruzada del formulario público.
     *
     * Se priorizan los que tienen descuento REAL (precio anterior > precio
     * actual). Ojo: hay listings marcados `is_on_offer` cuyo `original_price`
     * quedó igual al `price`; para esos NO se pinta el tachado ni el % porque
     * sería anunciar un descuento que el precio no refleja.
     *
     * @return \Illuminate\Support\Collection<int, array>
     */
    private function marketplaceReel()
    {
        try {
            $hostnameId = optional(app(Environment::class)->hostname())->id;

            if (!$hostnameId) {
                return collect();
            }

            return Cache::remember("mp_reel_{$hostnameId}", now()->addMinutes(10), function () use ($hostnameId) {
                // El marketplace vive en el dominio central: sus rutas no están
                // registradas en el dominio del tenant, así que la URL se arma
                // a mano en vez de con route()/url().
                $base = rtrim(config('app.url') ?: ('https://' . env('APP_URL_BASE')), '/');

                return MarketplaceListing::published()
                    ->where('hostname_id', $hostnameId)
                    ->orderByRaw('(original_price IS NOT NULL AND original_price > price) desc')
                    ->orderByDesc('discount_pct')
                    ->orderByDesc('is_featured')
                    ->orderByDesc('sort_score')
                    ->limit(12)
                    ->get(['slug', 'title', 'image_url', 'price', 'mp_price', 'original_price', 'discount_pct'])
                    ->map(function ($l) use ($base) {
                        $price = $l->display_price;
                        $antes = $l->original_price !== null ? (float) $l->original_price : null;
                        // Solo es descuento mostrable si el precio bajó de verdad.
                        $real  = $antes !== null && $antes > $price;

                        return [
                            'title'    => $l->title,
                            'image'    => $l->image_url,
                            'price'    => $price,
                            'before'   => $real ? $antes : null,
                            'discount' => $real ? (int) round((1 - $price / $antes) * 100) : null,
                            'url'      => $base . '/marketplace/item/' . $l->slug,
                        ];
                    });
            });
        } catch (\Throwable $e) {
            // El carrusel es un extra: si el marketplace no responde, el
            // formulario de envíos tiene que seguir funcionando igual.
            Log::warning('[Shipments] No se pudo cargar el carrusel del marketplace: ' . $e->getMessage());

            return collect();
        }
    }

    /** Configuración del módulo: fijar la ubicación (origen) de la tienda. */
    public function settings()
    {
        return view('tenant.shipments.settings', [
            'company' => Company::first(),
            'store'   => ShippingSetting::current(),
            'mapsKey' => config('services.google_maps.key'),
        ]);
    }

    /** Guarda la ubicación de la tienda (origen para el cálculo de distancia). */
    public function saveSettings(Request $request): RedirectResponse
    {
        $this->normalizeMoneyInput($request, ['price_per_km', 'base_price', 'min_price', 'agency_fee']);

        $data = $request->validate([
            'store_latitude'  => 'required|numeric|between:-90,90',
            'store_longitude' => 'required|numeric|between:-180,180',
            'store_address'   => 'nullable|string|max:500',
            'price_per_km'    => 'nullable|numeric|min:0|max:9999',
            'base_price'      => 'nullable|numeric|min:0|max:9999',
            'min_price'       => 'nullable|numeric|min:0|max:9999',
            'orders_whatsapp' => 'nullable|string|max:20',
            'agency_fee'      => 'nullable|numeric|min:0|max:99999',
            'agency_fee_mode' => 'nullable|in:amount,free,hidden',
            'require_payment' => 'nullable',
            'require_payment_code' => 'nullable',
            'max_business_days'   => 'nullable|integer|min:1|max:60',
            'aging_skip_holidays' => 'nullable',
            'cutoff_time'         => 'nullable|date_format:H:i',
        ], [], [
            'store_latitude'  => 'ubicación de la tienda',
            'store_longitude' => 'ubicación de la tienda',
            'price_per_km'    => 'tarifa por km',
            'max_business_days' => 'plazo de atención',
        ]);

        // Modo del cobro tienda->agencia. "Cobro un monto" sin monto no cobra
        // nada, asi que se corrige aca en vez de guardar un estado imposible
        // que luego habria que interpretar en cada pantalla.
        $modo = $request->input('agency_fee_mode', ShippingSetting::FEE_HIDDEN);
        if (!array_key_exists($modo, ShippingSetting::FEE_MODES)) {
            $modo = ShippingSetting::FEE_HIDDEN;
        }
        if ($modo === ShippingSetting::FEE_AMOUNT && (float) $request->input('agency_fee') <= 0) {
            $modo = ShippingSetting::FEE_HIDDEN;
        }
        // El monto se conserva aunque el modo sea gratis/oculto: no se filtra a
        // ningun lado (todo pasa por el modo) y borrarlo obligaria a retipearlo
        // al volver a cobrar, con el agravante de que un campo vacio degrada el
        // modo a "no mencionar" sin avisar.
        $data['agency_fee_mode'] = $modo;

        $data['require_payment']      = $request->boolean('require_payment');
        // Control de códigos de pago: interruptor propio de cada tienda.
        $data['require_payment_code'] = $request->boolean('require_payment_code');
        $data['max_business_days']   = (int) ($request->input('max_business_days') ?: 4);
        $data['aging_skip_holidays'] = $request->boolean('aging_skip_holidays');
        // Hora de corte vacía = sin corte (la ventana pasa a ser el día calendario).
        $data['cutoff_time'] = $request->filled('cutoff_time') ? $request->input('cutoff_time') : null;

        $store = ShippingSetting::current();
        $store->update($data);

        return back()->with('success', 'Ubicación de la tienda guardada. Ya se calculará la distancia a cada cliente.');
    }

    public function publicStore(Request $request): RedirectResponse
    {
        $data = $this->validateShipment($request, true);
        $data['status']         = ShippingRequest::STATUS_RECIBIDO;
        $data['accepted_terms'] = true;

        // Anti-duplicado: si el mismo teléfono ya registró (mismo tipo de entrega)
        // en los últimos 10 min y sigue en "recibido", reusamos ese registro en
        // vez de crear otro. Cubre el doble clic y el "creo que no funcionó,
        // reintento" sin bloquear un envío genuinamente distinto (más tarde).
        $recent = ShippingRequest::where('phone', $data['phone'])
            ->where('delivery_type', $data['delivery_type'])
            ->where('status', ShippingRequest::STATUS_RECIBIDO)
            ->where('created_at', '>=', now()->subMinutes(10))
            ->latest('id')
            ->first();

        if ($recent) {
            return redirect()->route('shipments.public.form')
                ->with('shipment_code', $recent->shipment_code)
                ->with('shipment_type', $recent->delivery_type)
                ->with('duplicate', true);
        }

        // Ya compró por el marketplace o la tienda y se registra por el enlace
        // GENERAL: sus datos van a ESE pedido. Antes nacía un pedido nuevo del
        // registro, se cobraba ahí y el del marketplace se anulaba como
        // duplicado (alasitas #520/#521): la venta dejaba de contar como del
        // marketplace.
        if ($abierto = $this->pedidoAbiertoDelCliente($data)) {
            $linker = app(\App\Services\Tenant\OrderShipmentLinker::class);
            unset($data['order_id']);
            $shipment = $linker->ensure($abierto, $data);
            ShippingAuditLog::log(ShippingAuditLog::ACTION_EDIT, $shipment->id, 'order_id', null, $abierto->id,
                'El cliente se registró por el enlace general: se unió a su pedido #' . str_pad((string) $abierto->id, 6, '0', STR_PAD_LEFT)
                . ' (' . (optional($abierto->channel)->name ?: 'tienda / marketplace') . ') en vez de crear otro');
            $this->notifyClientRegistered($shipment);
            $this->notifyStoreNewOrder($shipment);
            $joined = $this->joinRaffleFromShipment($request, $shipment);

            return redirect()->route('shipments.public.form')
                ->with('shipment_code', $shipment->shipment_code)
                ->with('shipment_type', $shipment->delivery_type)
                ->with('joined_raffle', $joined)
                ->with('success', 'Registramos los datos de entrega de tu pedido.');
        }

        $shipment = ShippingRequest::create($data);
        $this->assignCode($shipment);
        $this->stampPriority($shipment);
        $this->ensureOrderForShipment($shipment);

        // WhatsApp "registro recibido" al cliente (async, best-effort).
        $this->notifyClientRegistered($shipment);
        // Aviso automático al negocio con todos los datos del pedido (async).
        $this->notifyStoreNewOrder($shipment);

        // Participación en el sorteo desde el propio formulario (opcional).
        $joined = $this->joinRaffleFromShipment($request, $shipment);

        return redirect()->route('shipments.public.form')
            ->with('shipment_code', $shipment->shipment_code)
            ->with('shipment_type', $shipment->delivery_type)
            ->with('joined_raffle', $joined)
            ->with('success', 'Tus datos se registraron. Guarda tu referencia: ' . $shipment->publicRef());
    }

    /**
     * Registra la INTENCIÓN de participar en el sorteo.
     *
     * No lo inscribe todavía: al registrar el envío el pedido acaba de nacer
     * y su pago aún no está confirmado, así que la participación se
     * materializa después, cuando el encargado confirma el pago
     * (`materializeRaffleOptIn`). Aquí solo se guarda qué sorteo eligió.
     *
     * Nunca interrumpe el registro del envío: si algo falla, el envío ya está
     * guardado y solo se pierde la intención, que queda en el log.
     *
     * @return string|null Nombre del sorteo elegido, o null.
     */
    /**
     * Pedido de tienda virtual o marketplace del mismo cliente (mismo DNI, o
     * mismo celular si no dio DNI), abierto, de los últimos 3 días y todavía
     * sin datos de envío. Null si no hay uno claro (más de uno = no se adivina).
     */
    private function pedidoAbiertoDelCliente(array $data): ?\App\Models\Tenant\Order
    {
        $dni = preg_replace('/\D/', '', (string) ($data['dni'] ?? ''));
        $tel = substr(preg_replace('/\D/', '', (string) ($data['phone'] ?? '')), -9);
        if ($dni === '' && strlen($tel) !== 9) {
            return null;
        }
        try {
            $linker = app(\App\Services\Tenant\OrderShipmentLinker::class);
            $candidatos = \App\Models\Tenant\Order::query()
                ->whereIn('status_order_id', [1, 2, 3])
                ->where('created_at', '>=', now()->subDays(3))
                ->whereHas('channel', fn ($q) => $q->whereIn('code', ['ECOM', 'MKP01']))
                ->latest('id')->limit(50)->get()
                ->filter(function ($o) use ($dni, $tel) {
                    $c = is_array($o->customer) ? $o->customer : (array) json_decode(json_encode($o->customer), true);
                    $doc = preg_replace('/\D/', '', (string) ($c['numero_documento'] ?? $c['numero'] ?? $c['number'] ?? ''));
                    $cel = substr(preg_replace('/\D/', '', (string) ($c['telefono'] ?? $c['phone'] ?? '')), -9);

                    return $dni !== '' ? $doc === $dni : $cel === $tel;
                })
                ->filter(fn ($o) => !$linker->current($o))
                ->values();
        } catch (\Throwable $e) {
            return null;
        }

        return $candidatos->count() === 1 ? $candidatos->first() : null;
    }

    private function joinRaffleFromShipment(Request $request, ShippingRequest $shipment): ?string
    {
        if (!$request->boolean('join_raffle')) {
            return null;
        }

        try {
            $raffle = Raffle::publicActive();

            if (!$raffle || !$raffle->acceptsParticipation()) {
                return null;
            }

            $shipment->forceFill([
                'raffle_opt_in_id' => $raffle->id,
                'raffle_opt_in_at' => now(),
            ])->save();

            // Si la tienda no exige confirmar el pago, no habría un momento
            // posterior donde materializarla: se inscribe de una vez.
            if (!ShippingSetting::current()->require_payment) {
                $this->materializeRaffleOptIn($shipment, $request);
            }

            return $raffle->name;
        } catch (\Throwable $e) {
            \Log::warning('[Shipments] No se pudo registrar la intención de sorteo: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Convierte la intención en participación real. Se llama al confirmar el
     * pago del envío.
     *
     * Es idempotente (`raffle_joined_at` lo garantiza) y no revierte nada si
     * después se quita la confirmación de pago: una vez dentro del sorteo, el
     * cliente se queda dentro.
     *
     * @return string|null Nombre del sorteo, o null si no aplicaba.
     */
    private function materializeRaffleOptIn(ShippingRequest $shipment, ?Request $request = null): ?string
    {
        if (!$shipment->raffle_opt_in_id || $shipment->raffle_joined_at) {
            return null;
        }

        try {
            $raffle = Raffle::find($shipment->raffle_opt_in_id);

            // El sorteo pudo cerrarse entre el registro y la confirmación:
            // en ese caso NO se le mete a la fuerza.
            if (!$raffle || !$raffle->acceptsParticipation()) {
                return null;
            }

            $key = RaffleParticipant::dedupeKeyFor($shipment->dni, null, $shipment->phone, null);

            // Puede que ya estuviera invitado por el barrido del admin: en ese
            // caso NO se duplica, solo se marca su aceptación.
            $participant = $raffle->participants()->where('dedupe_key', $key)->first();

            if (!$participant) {
                $participant = new RaffleParticipant([
                    'raffle_id'  => $raffle->id,
                    'full_name'  => mb_substr($shipment->full_name ?: 'Cliente', 0, 200),
                    'document'   => $shipment->dni,
                    'phone'      => $shipment->phone,
                    'dedupe_key' => $key,
                    'token'      => RaffleParticipant::makeToken(),
                ]);
            }

            if ($participant->status !== RaffleParticipant::STATUS_ACCEPTED) {
                $participant->fill([
                    'status'            => RaffleParticipant::STATUS_ACCEPTED,
                    'accepted_at'       => now(),
                    'accept_ip'         => $shipment->raffle_opt_in_at ? null : optional($request)->ip(),
                    'accept_user_agent' => 'Registro de envío ' . $shipment->shipment_code,
                    'invited_via'       => 'envio',
                    'invited_at'        => $participant->invited_at ?: now(),
                ])->save();
            }

            $shipment->forceFill(['raffle_joined_at' => now()])->save();

            return $raffle->name;
        } catch (\Throwable $e) {
            \Log::warning('[Shipments] No se pudo materializar la participación: ' . $e->getMessage());
            return null;
        }
    }

    // ── Helpers ────────────────────────────────────────────────────────────

    /**
     * Reglas compartidas entre alta pública y de panel. En el público se exige
     * aceptar los términos.
     */
    private function validateShipment(Request $request, bool $public = false): array
    {
        // Discriminador de modalidad. Por defecto, agencia (retrocompat).
        $typeIn = $this->strParam($request, 'delivery_type');
        $deliveryType = array_key_exists($typeIn, ShippingRequest::DELIVERY_TYPES)
            ? $typeIn
            : ShippingRequest::DELIVERY_AGENCIA;

        $isDomicilio = $deliveryType === ShippingRequest::DELIVERY_DOMICILIO;
        $isPickup    = $deliveryType === ShippingRequest::DELIVERY_TIENDA;

        // Cliente EMPRESA (RUC): la agencia no entrega a un RUC, pide el DNI y
        // el nombre de quien recoge. Sin esto salían rótulos a nombre de una
        // razón social, sin nadie a quien entregarle el paquete.
        $esEmpresa = ShippingRequest::documentIsRuc(
            $this->strParam($request, 'document_type'),
            $this->strParam($request, 'dni')
        );

        // Reglas comunes a las tres modalidades.
        $rules = [
            'delivery_type'        => 'nullable|in:' . implode(',', array_keys(ShippingRequest::DELIVERY_TYPES)),
            'full_name'            => 'required|string|max:160',
            // DNI 8 dígitos o RUC 11. CE y pasaporte tienen otros formatos. Un
            // DNI de 7 (el 0 inicial perdido) pasaba y salía así en la guía.
            'dni'                  => ['nullable', 'string', 'max:20', function ($attr, $value, $fail) use ($request) {
                $tipo = $this->strParam($request, 'document_type') ?: 'dni';
                $n = preg_replace('/\D+/', '', (string) $value);
                if (in_array($tipo, ['dni', 'ruc'], true) && $n !== '' && strlen($n) !== 8 && strlen($n) !== 11) {
                    $fail('El DNI tiene 8 dígitos (el RUC, 11). Si empieza en 0, escríbelo también.');
                }
            }],
            'document_type'        => 'nullable|in:dni,ruc,ce,pasaporte',
            'pickup_person_name'   => ($esEmpresa ? 'required' : 'nullable') . '|string|max:160',
            'pickup_person_dni'    => ($esEmpresa ? 'required' : 'nullable') . '|string|min:8|max:20',
            'pickup_person_phone'  => 'nullable|string|max:20',
            'phone'                => 'required|string|max:20',
            // Segundo contacto DE LA ENTREGA, no del cliente: el vecino que
            // recibe, el familiar que acompaña, el número al que llamar cuando
            // el primero no contesta. Antes acababa escrito dentro de `notes`,
            // donde ni se busca ni sale en el rótulo.
            'alternate_phone'      => 'nullable|string|max:20',
            'reference'            => 'nullable|string|max:255',
            'package_content'      => 'nullable|string|max:2000',
            'package_count'        => 'nullable|integer|min:1|max:9999',
            'weight'               => 'nullable|numeric|min:0|max:999999',
            'notes'                => 'nullable|string|max:255',
            'observation'          => 'nullable|string|max:255',
            'order_id'             => 'nullable|integer',
        ];

        if ($isPickup) {
            // Recojo en tienda: el cliente pasa por su pedido, así que no hay
            // dirección, agencia, ubigeo ni cobro de envío que validar.
            $rules += [
                'shipping_destination' => 'nullable|string|max:255',
                'destination_city'     => 'nullable|string|max:120',
            ];
        } elseif ($isDomicilio) {
            // Entrega a domicilio (motorizado): dirección + Google Maps.
            $rules += [
                'shipping_destination' => 'required|string|max:500',
                'formatted_address'    => 'nullable|string|max:500',
                'destination_city'     => 'nullable|string|max:120',
                'latitude'             => 'nullable|numeric|between:-90,90',
                'longitude'            => 'nullable|numeric|between:-180,180',
                'google_place_id'      => 'nullable|string|max:255',
                'google_maps_url'      => 'nullable|string|max:500',
                'distance_km'          => 'nullable|numeric|min:0|max:9999',
                'distance_text'        => 'nullable|string|max:40',
                'duration_text'        => 'nullable|string|max:40',
                'delivery_price'       => 'nullable|numeric|min:0|max:99999',
            ];
        } else {
            // Envío por agencia (provincia): ubigeo Y agencia son obligatorios.
            // La agencia era `nullable` y por eso salían rótulos de provincia
            // sin agencia: el almacén no sabía dónde dejar el paquete.
            // Además hace falta un destino concreto: la oficina de recojo
            // (`reference`) o, si la agencia reparte, la dirección de casa.
            // La OFICINA de recojo (`reference`) y la dirección son opcionales:
            // muchos clientes no saben en qué local les toca recoger hasta que
            // la agencia les avisa, y exigirlo les trababa el registro.
            // Lo que sí es obligatorio es la agencia y el ubigeo.
            $rules += [
                'shipping_destination' => 'nullable|string|max:255',
                'destination_city'     => 'nullable|string|max:120',
                'department_id'        => 'nullable|string|max:2',
                'province_id'          => 'nullable|string|max:4',
                // El distrito tiene que EXISTIR, no sólo parecerlo. Con
                // `string|max:6` un POST manipulado guardaba `district_id`
                // inventado y, como abajo `District::find()` no encontraba
                // nada, provincia y departamento quedaban en NULL sin que
                // nadie se enterara: el rótulo salía sin destino.
                'district_id'          => ['required', 'string', 'max:6', function ($attr, $value, $fail) {
                    if (!District::find($value)) {
                        $fail('El distrito de destino no existe en el catálogo de ubigeo.');
                    }
                }],
                'shipping_agency'      => 'required|string|max:120',
                // Oficina elegida del catálogo de Shalom (ter_id). El nombre
                // y la dirección NO se aceptan del navegador: se copian del
                // catálogo más abajo.
                'agency_office_id'     => 'nullable|integer|min:1',
                'shalom_air'           => 'nullable|boolean',
            ];
        }

        if ($public) {
            $rules['accepted_terms'] = 'accepted';
        }

        $data = $request->validate($rules, [
            'pickup_person_name.required'          => 'Indica quién recoge el paquete: la agencia necesita una persona, no la empresa.',
            'pickup_person_dni.required'           => 'Indica el DNI de la persona que recoge el paquete.',
            'pickup_person_dni.min'                => 'El DNI de quien recoge debe tener al menos 8 dígitos.',
            'shipping_agency.required'             => 'Elige la agencia de transporte: sin agencia no se puede rotular el envío a provincia.',
        ], [
            'full_name'            => 'nombre completo',
            'phone'                => 'teléfono',
            'district_id'          => 'distrito de destino',
            'shipping_destination' => 'dirección de entrega',
            'shipping_agency'      => 'agencia de transporte',
            'reference'            => 'oficina de recojo',
            'pickup_person_name'   => 'persona que recoge',
            'pickup_person_dni'    => 'DNI de quien recoge',
            'accepted_terms'       => 'aceptación de términos',
        ]);

        unset($data['accepted_terms']);

        // "Detalle del producto" es interno del almacén: el cliente no puede
        // enviarlo aunque manipule el formulario público.
        if ($public) {
            unset($data['package_content']);
        }

        // Si el cliente NO es empresa, "quién recoge" es él mismo: no se guardan
        // datos sueltos que luego contradigan al destinatario del rótulo.
        if (!$esEmpresa) {
            $data['pickup_person_name']  = null;
            $data['pickup_person_dni']   = null;
            $data['pickup_person_phone'] = null;
        }

        $data['delivery_type']  = $deliveryType;
        $data['package_count']  = (int) ($request->input('package_count') ?: 1);

        // Hasta que la migración pase por los 17 tenants hay bases sin la
        // columna. Escribirla allí tumbaría el guardado entero por un dato
        // accesorio, así que se descarta y el resto del envío se guarda igual.
        if (array_key_exists('alternate_phone', $data) && !ShippingRequest::hasAlternatePhone()) {
            unset($data['alternate_phone']);
        }

        // «Shalom», «shalom » y «SHALOM» eran tres agencias distintas para los
        // filtros y los lotes. Se normaliza contra el catálogo aquí —en el
        // único sitio por el que pasan las tres puertas de alta— y no en cada
        // formulario.
        if (array_key_exists('shipping_agency', $data)) {
            $data['shipping_agency'] = ShippingRequest::normalizeAgency($data['shipping_agency']);
        }
        // La prioridad logística se deriva de la modalidad (1 Lima, 2 recojo,
        // 3 provincia) — se sella aquí para que valga desde el alta.
        $data['priority']       = ShippingRequest::priorityFor($deliveryType);

        if ($isPickup) {
            // El recojo no viaja: nada de agencia, guía, ruta ni cobro de envío.
            $data['shipping_agency'] = null;
            $data['delivery_price']  = null;
            $data['destination_city'] = $data['destination_city'] ?? 'Recojo en tienda';
        }

        if ($isDomicilio) {
            // Normalizar coordenadas y construir la URL de Maps si falta.
            $lat = $request->filled('latitude') ? (float) $request->input('latitude') : null;
            $lng = $request->filled('longitude') ? (float) $request->input('longitude') : null;
            $data['latitude']  = $lat;
            $data['longitude'] = $lng;
            if ($lat !== null && $lng !== null && empty($data['google_maps_url'])) {
                $data['google_maps_url'] = 'https://www.google.com/maps/search/?api=1&query=' . $lat . ',' . $lng;
            }
            // Distancia tienda→cliente. Si el front no la trajo (Google Distance
            // Matrix), calculamos la línea recta (haversine) desde el origen.
            $store = ShippingSetting::current();
            if (empty($data['distance_km']) && $lat !== null && $lng !== null && $store->has_origin) {
                $km = ShippingRequest::haversineKm(
                    (float) $store->store_latitude, (float) $store->store_longitude, $lat, $lng
                );
                $data['distance_km']   = $km;
                $data['distance_text'] = $km . ' km aprox.';
            }
            // Precio del servicio (base + km × tarifa, con mínimo). El front lo
            // trae calculado; si falta, lo recalculamos con la config de tarifas.
            if (empty($data['delivery_price']) && !empty($data['distance_km'])) {
                $price = $store->quotePrice((float) $data['distance_km']);
                if ($price !== null) {
                    $data['delivery_price'] = $price;
                }
            }
            // La ciudad para el tablero: locality de Google o el texto libre.
            if (empty($data['destination_city']) && !empty($data['formatted_address'])) {
                $data['destination_city'] = \Illuminate\Support\Str::of($data['formatted_address'])->before(',')->limit(120, '');
            }
            // El ubigeo por agencia no aplica a domicilio: dejar nulo.
            $data['district_id'] = null;
            $data['province_id'] = null;
            $data['department_id'] = null;
        } else {
            // Ubigeo autoritativo: derivar provincia/departamento/ciudad del distrito.
            if (!empty($data['district_id'])) {
                $dist = District::find($data['district_id']);
                if ($dist) {
                    $data['province_id']      = $dist->province_id;
                    $prov                     = Province::find($dist->province_id);
                    $data['department_id']    = $prov ? $prov->department_id : ($data['department_id'] ?? null);
                    $data['destination_city'] = $dist->description;
                }
            }
            $data = $this->applyAgencyOffice($request, $data, $public);

            // Costo del servicio tienda→agencia (fijo por envío).
            // Gratis se guarda como 0.00 y NO como null: null es "todavía no
            // se fijó precio" y el panel lo muestra como pendiente. Un 0
            // explícito deja constancia de que se decidió regalarlo.
            $charge = ShippingSetting::current()->agency_charge;
            if ($charge !== null) {
                $data['delivery_price'] = $charge;
            }
        }

        return $data;
    }

    /**
     * Oficina de la agencia elegida del catálogo de Shalom.
     *
     * Del navegador solo se acepta el ter_id; nombre y dirección se copian del
     * catálogo para que nadie pueda inventar una oficina. `reference` sigue
     * llevando el nombre: el rótulo y los listados la leen desde siempre.
     *
     * En el formulario público la oficina es OBLIGATORIA con Shalom: la guía
     * del API necesita el ter_id y, si el cliente no la elige, la tenía que
     * elegir el supervisor. Ya no hay «No encuentro mi oficina»: la lista
     * baja hasta el departamento y los 25 tienen oficinas. Solo si el
     * catálogo no responde vale el texto libre (el panel lo marca después).
     */
    private function applyAgencyOffice(Request $request, array $data, bool $public): array
    {
        $officeId = $data['agency_office_id'] ?? null;
        $quiereAereo = !empty($data['shalom_air']);
        unset($data['agency_office_id'], $data['shalom_air']);

        // Los formularios del panel no tienen el selector de oficina: editar
        // un envío desde ahí no debe borrar la que eligió el cliente.
        if (!$public && !$request->has('agency_office_id')) {
            return $data;
        }

        $office = null;
        if (($data['shipping_agency'] ?? null) === 'Shalom') {
            try {
                if ($officeId) {
                    // Vigente y del departamento elegido (la lista ofrece
                    // hasta ese nivel): un formulario viejo o manipulado no
                    // puede dejar una oficina cerrada o de otro departamento.
                    $office = ShalomAgency::selectable()->find((int) $officeId);
                    if ($office && !empty($data['district_id']) && $office->ubigeo
                        && substr($office->ubigeo, 0, 2) !== substr((string) $data['district_id'], 0, 2)) {
                        $office = null;
                    }
                }

                if (!$office && $public
                    && !empty($data['district_id'])
                    && app(ShalomAgencyCatalog::class)->forDistrict($data['district_id'])['scope'] !== 'none') {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'agency_office_id' => 'Elige en la lista la oficina de Shalom donde recogerás tu paquete.',
                    ]);
                }
            } catch (\Illuminate\Validation\ValidationException $e) {
                throw $e;
            } catch (\Throwable $e) {
                // Sin base del sistema o sin tabla: el envío se guarda igual,
                // con la oficina en texto libre como antes.
                Log::warning('Catálogo Shalom no disponible: ' . $e->getMessage());
                $office = null;
            }
        }

        if (!ShippingRequest::hasAgencyOffice()) {
            if ($office) {
                $data['reference'] = $office->name;
            }

            return $data;
        }

        $data['agency_office_id']      = $office?->ter_id;
        $data['agency_office_name']    = $office?->name;
        $data['agency_office_address'] = $office ? mb_substr((string) $office->address, 0, 500) : null;
        // Aéreo solo si se puede de verdad (tienda lo ofrece y las dos oficinas lo atienden).
        if (\Illuminate\Support\Facades\Schema::connection('tenant')->hasColumn('shipping_requests', 'shalom_air')) {
            $data['shalom_air'] = $office && $quiereAereo && $this->shalomAirOffered((int) $office->ter_id);
        }
        if ($office) {
            $data['reference'] = $office->name;
        }

        return $data;
    }

    /**
     * Cierre del alta: código legible, prioridad y asiento en bitácora.
     *
     * La lógica vive en OrderShipmentLinker porque ahora hay tres puertas de
     * entrada (panel, formulario público y pedido) y las tres deben dejar el
     * registro idéntico. Aquí quedan los dos nombres históricos para no tocar
     * los ~6 puntos de llamada del controlador.
     */
    private function assignCode(ShippingRequest $shipment): void
    {
        if (!$shipment->shipment_code) {
            $shipment->shipment_code = ShippingRequest::buildCode(
                $shipment->id,
                optional($shipment->created_at)->format('Ymd')
            );
            $shipment->save();
        }
    }

    private function stampPriority(ShippingRequest $shipment): void
    {
        app(\App\Services\Tenant\OrderShipmentLinker::class)->finalizeCreation($shipment);
    }
}
