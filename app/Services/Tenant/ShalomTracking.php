<?php

namespace App\Services\Tenant;

use App\Models\Tenant\ShippingRequest;
use App\Services\System\ShalomApi;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Estado de una guía de Shalom, guardado en el envío.
 *
 * Shalom responde con los hitos de su propio seguimiento (registrado, en
 * origen, en tránsito, en destino, reparto, entregado) y la fecha de cada uno.
 * Se guardan en `carrier_events` para que la página del cliente los muestre
 * igual que la web de Shalom, sin consultar el API en cada visita.
 *
 * `carrier_events` también guarda lo que ebaemy sabe de la guía y Shalom no
 * devuelve en su seguimiento: `ose_id`, `clave`, `created_via`, `created_at`,
 * `notified_destino`. Por eso aquí SIEMPRE se mezcla, nunca se reemplaza:
 * reemplazarlo borraba la clave y el «quitar guía» de las guías reales.
 *
 * Solo informa: no cambia el estado del envío ni del pedido.
 */
class ShalomTracking
{
    /** Hitos en orden, con el texto que ve el cliente. */
    public const STEPS = [
        'registrado' => 'Registrado en Shalom',
        'origen'     => 'En la agencia de origen',
        'transito'   => 'En camino a tu ciudad',
        'destino'    => 'Listo para recoger en tu oficina',
        'reparto'    => 'En reparto a domicilio',
        'entregado'  => 'Entregado',
    ];

    /** Días hábiles (lunes a sábado) que una guía creada puede esperar sin entregarse. */
    public const STALE_DAYS = 2;

    public function __construct(private ShalomApi $api) {}

    public static function supported(): bool
    {
        static $memo = [];
        try {
            $schema = \Illuminate\Support\Facades\Schema::connection('tenant');
            $db = $schema->getConnection()->getDatabaseName();
            if (!array_key_exists($db, $memo)) {
                $memo[$db] = $schema->hasColumn('shipping_requests', 'tracking_code');
            }

            return $memo[$db];
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function applies(ShippingRequest $s): bool
    {
        return $s->shipping_agency === 'Shalom'
            && preg_match('/^\d{6,12}$/', (string) $s->tracking_number)
            && preg_match('/^[A-Z0-9]{4}$/', (string) $s->tracking_code);
    }

    /** ¿El envío tiene una guía de Shalom (cargada a mano o creada por API)? */
    public static function hasGuide(ShippingRequest $s): bool
    {
        return !empty($s->tracking_code) || !empty(($s->carrier_events ?? [])['ose_id']);
    }

    /** Normaliza lo que escribe el operador: «sh-66479331» → 66479331, « 3kth» → 3KTH. */
    public static function normalizeNumber(?string $v): ?string
    {
        $v = trim((string) $v);
        $digits = preg_replace('/\D/', '', $v);

        return strlen($digits) >= 6 && strlen($digits) <= 12 ? $digits : ($v !== '' ? $v : null);
    }

    public static function normalizeCode(?string $v): ?string
    {
        $v = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $v));

        return $v !== '' ? substr($v, 0, 12) : null;
    }

    /**
     * Qué cambio rompería la guía ya creada. Con guía, el destino y quien
     * recoge están grabados en Shalom: cambiarlos aquí deja una guía que va a
     * otra parte. Devuelve el motivo para rechazar, o null.
     */
    public static function guardChange(ShippingRequest $s, array $data): ?string
    {
        if (!self::hasGuide($s)) {
            return null;
        }
        if (array_key_exists('shalom_air', $data) && (bool) $data['shalom_air'] !== (bool) $s->shalom_air) {
            return 'Este envío ya tiene la guía de Shalom ' . ($s->tracking_number ?: '') . ' por vía '
                . ($s->shalom_air ? 'aérea' : 'terrestre') . '. Para cambiar la vía, quita primero la guía y anúlala en pro.shalom.pe.';
        }
        foreach (['delivery_type', 'shipping_agency', 'district_id', 'agency_office_id', 'dni', 'pickup_person_dni'] as $campo) {
            if (array_key_exists($campo, $data) && (string) $data[$campo] !== (string) $s->{$campo}) {
                return 'Este envío ya tiene la guía de Shalom ' . ($s->tracking_number ?: '') . ': el destino y quien recoge ya están '
                    . 'registrados en Shalom. Cámbialos desde «Guía de Shalom» en el menú del pedido, para que Shalom y el panel digan lo mismo.';
            }
        }

        return null;
    }

    /**
     * Consulta y guarda. Devuelve false si Shalom no la encuentra todavía
     * (una guía recién emitida tarda en aparecer) o si el API falla.
     */
    public function refresh(ShippingRequest $s): bool
    {
        if (!self::applies($s)) {
            return false;
        }

        try {
            $r = $this->api->track($s->tracking_number, $s->tracking_code, self::instanceId());
        } catch (\Throwable $e) {
            self::trackFailed($s, $e->getMessage());

            return false;
        }

        $st = $r['statuses']['data'] ?? [];
        $search = $r['search']['data'] ?? [];
        if (!$st && !$search) {
            // Respuesta vacía: no se pisa lo que ya se sabía. No es falla del
            // API: Shalom todavía no conoce la guía (o no la encontró).
            $s->forceFill(['carrier_checked_at' => now(), 'carrier_events' => self::sinFalla($s->carrier_events ?? [])])->saveQuietly();

            return false;
        }

        $events = [];
        $last = null;
        foreach (array_keys(self::STEPS) as $k) {
            $fecha = $st[$k]['fecha'] ?? null;
            // Shalom Pro a veces marca el hito cumplido sin fecha
            // («destino»: completo=true, fecha=null, mensaje «En destino»).
            $cumplido = (bool) $fecha || !empty($st[$k]['completo']);
            if ($k === 'reparto' && !$cumplido) {
                continue;      // solo existe si la guía lleva reparto
            }
            try {
                $at = $fecha ? Carbon::parse($fecha)->format('Y-m-d H:i') : null;
            } catch (\Throwable $e) {
                $at = null;    // formato de fecha inesperado: el hito sin fecha
            }
            $events[] = ['key' => $k, 'at' => $at, 'done' => $cumplido];
            if ($cumplido) {
                $last = $k;
            }
        }
        // Tras cambiar la oficina, el «llegó» de la anterior no cuenta.
        $reruta = ($s->carrier_events ?? [])['rerouted_at'] ?? null;
        if ($reruta && $last === 'destino') {
            $llego = collect($events)->firstWhere('key', 'destino')['at'] ?? null;
            if ($llego && $llego <= $reruta) {
                $last = 'transito';
            }
        }

        $ce = array_merge(self::sinFalla($s->carrier_events ?? []), [
            'events'  => $events,
            'delay'   => !empty($st['demora']),
            'origin'  => $search['origen']['nombre'] ?? (($s->carrier_events ?? [])['origin'] ?? null),
            'dest'    => $search['destino']['nombre'] ?? (($s->carrier_events ?? [])['dest'] ?? null),
            'eta'     => $search['tiempo_llegada'] ?? (($s->carrier_events ?? [])['eta'] ?? null),
            'shalom_content' => $search['contenido'] ?? (($s->carrier_events ?? [])['shalom_content'] ?? null),
        ]);

        $estado = self::noRetroceder($s->carrier_status, $last);
        $ce = self::conPrecio($s, $ce, $search, $estado);
        $s->forceFill(['carrier_status' => $estado, 'carrier_events' => $ce, 'carrier_checked_at' => now()])->saveQuietly();

        self::syncShipmentStatus($s, $estado, $events);

        if ($estado === 'destino') {
            if (ShalomGuideChanges::pendingDestino($s)) {
                self::notifyStorePending($s);   // al cliente no: su oficina va a cambiar
            } else {
                self::notifyArrived($s);
            }
        }

        return true;
    }

    /**
     * Lo que Shalom confirma mueve el envío, igual que si la tienda lo
     * marcara a mano (2026-12-03: la tienda entregó el paquete y no cambió el
     * estado; Shalom ya lo tenía en destino y el panel seguía «confirmado»).
     *
     *   · Shalom lo recibió (origen o después)  → «Entregado a agencia», sent_at
     *     con la hora de recepción, y el pedido pasa a despachado.
     *   · Shalom lo entregó                      → «Entregado», y el pedido entregado.
     *
     * Solo avanza: nunca retrocede un estado que la tienda ya puso, no toca
     * anulados y deja bitácora y WhatsApp como el cambio manual.
     *
     * @param array<int,array{key:string, at:?string}> $events
     */
    public static function syncShipmentStatus(ShippingRequest $s, ?string $estado, array $events, bool $notify = true): void
    {
        if (!$estado || $estado === 'registrado' || $s->is_cancelled || $s->delivery_type !== ShippingRequest::DELIVERY_AGENCIA) {
            return;
        }
        $fecha = fn (string $k) => collect($events)->firstWhere('key', $k)['at'] ?? null;
        $parse = function (?string $v) {
            try {
                return $v ? Carbon::parse($v) : now();
            } catch (\Throwable $e) {
                return now();
            }
        };

        $old = $s->status;
        $update = [];
        if ($estado === 'entregado') {
            if ($old === ShippingRequest::STATUS_ENTREGADO) {
                return;
            }
            $update = ['status' => ShippingRequest::STATUS_ENTREGADO, 'picked_up_at' => $s->picked_up_at ?? $parse($fecha('entregado'))];
            if (!$s->sent_at) {
                $update['sent_at'] = $parse($fecha('origen'));
            }
            $accion = \App\Models\Tenant\ShippingAuditLog::ACTION_DELIVER;
            $nota = 'Shalom confirmó la entrega al cliente (seguimiento automático).';
        } else {
            // Ya salió según la tienda (en agencia, en ruta, entregado): se respeta.
            $salio = [ShippingRequest::STATUS_DESPACHADO, ShippingRequest::STATUS_EN_AGENCIA, ShippingRequest::STATUS_EN_RUTA,
                      ShippingRequest::STATUS_ENTREGADO, 'enviado'];
            if (in_array($old, $salio, true)) {
                return;
            }
            $update = ['status' => ShippingRequest::STATUS_EN_AGENCIA, 'sent_at' => $s->sent_at ?? $parse($fecha('origen'))];
            $accion = \App\Models\Tenant\ShippingAuditLog::ACTION_DISPATCH;
            $nota = 'Shalom recibió el paquete en la agencia (seguimiento automático).';
        }

        try {
            $s->forceFill($update)->save();
            \App\Models\Tenant\ShippingAuditLog::log($accion, $s->id, 'status', $old, $s->status, $nota, $s->print_batch_id);
            app(OrderShipmentLinker::class)->syncOrderFromShipment($s);
        } catch (\Throwable $e) {
            Log::warning('[shalom] no se pudo mover el estado del envío desde el seguimiento', ['shipment' => $s->id, 'error' => $e->getMessage()]);

            return;
        }

        // Al llegar a destino ya avisa notifyArrived(); el aviso de estado solo
        // va cuando Shalom recibió el paquete o lo entregó.
        if ($notify && $estado !== 'destino' && $estado !== 'reparto') {
            self::notifyStatus($s);
        }
    }

    /** WhatsApp del cambio de estado, el mismo que manda el panel al cambiarlo a mano. */
    private static function notifyStatus(ShippingRequest $s): void
    {
        try {
            $body = ShippingRequest::statusWhatsappMessage($s->status, $s->delivery_type);
            $digits = preg_replace('/\D/', '', (string) $s->phone);
            if (strlen($digits) === 9) {
                $digits = '51' . $digits;
            }
            if (!$body || strlen($digits) < 11) {
                return;
            }
            $fqdn = optional(app(\Hyn\Tenancy\Environment::class)->hostname())->fqdn;
            $name = \Illuminate\Support\Str::of((string) $s->full_name)->before(' ');
            $msg = "Hola {$name} 👋\n\n{$body}\n\nCódigo: *{$s->shipment_code}*"
                . ($s->tracking_number ? "\n📄 Guía Shalom: {$s->tracking_number} · {$s->tracking_code}" : '')
                . ($fqdn ? "\n🔎 Seguimiento:\nhttps://{$fqdn}/envio/seguimiento?code={$s->shipment_code}" : '');
            dispatch(\App\Jobs\SendWhatsAppMessage::text($digits, $msg));
        } catch (\Throwable $e) {
            Log::info('[shalom] WhatsApp de estado no enviado: ' . $e->getMessage());
        }
    }

    /** La cuenta Shalom Pro de la tienda actual, si la tiene conectada. */
    private static function instanceId(): ?string
    {
        try {
            $st = \App\Models\Tenant\ShippingSetting::currentOrNull();

            return $st && !empty($st->shalom_instance_id) ? (string) $st->shalom_instance_id : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Horas seguidas sin respuesta del API a partir de las cuales el panel avisa. */
    public const TRACK_DOWN_HOURS = 3;

    /**
     * El API no respondió (2026-12-03: `api.shalom-api.lat` devolvía 500
     * «page.goto: net::ERR_FAILED» para toda guía que no tuviera en caché,
     * durante horas, y nadie se enteraba porque aquí se tragaba el error).
     * Se guarda en el envío desde cuándo falla y el último mensaje, y se
     * escribe en el log la primera vez y luego cada 6 h por guía.
     */
    private static function trackFailed(ShippingRequest $s, string $msg): void
    {
        $ce = $s->carrier_events ?? [];
        $msg = mb_substr(trim(preg_replace('/\s+/', ' ', $msg)), 0, 200);
        $primera = empty($ce['track_fail_since']);
        $ce['track_fail_since'] = $ce['track_fail_since'] ?? now()->toDateTimeString();
        $ce['track_error'] = $msg;
        $ce['track_error_at'] = now()->toDateTimeString();
        $ultimoLog = !empty($ce['track_logged_at']) ? Carbon::parse($ce['track_logged_at']) : null;
        if ($primera || !$ultimoLog || $ultimoLog->lt(now()->subHours(6))) {
            $ce['track_logged_at'] = now()->toDateTimeString();
            Log::warning('[shalom] seguimiento sin respuesta', [
                'shipment' => $s->id, 'guia' => $s->tracking_number, 'codigo' => $s->tracking_code,
                'desde' => $ce['track_fail_since'], 'error' => $msg,
            ]);
        }
        $s->forceFill(['carrier_checked_at' => now(), 'carrier_events' => $ce])->saveQuietly();
    }

    /** El API respondió: se borra el rastro de la falla. */
    private static function sinFalla(array $ce): array
    {
        if (!empty($ce['track_fail_since'])) {
            Log::info('[shalom] seguimiento volvió a responder', ['desde' => $ce['track_fail_since'], 'ose_id' => $ce['ose_id'] ?? null]);
        }
        unset($ce['track_fail_since'], $ce['track_error'], $ce['track_error_at'], $ce['track_logged_at']);

        return $ce;
    }

    /**
     * ¿El seguimiento de esta guía lleva horas sin responder? Devuelve desde
     * cuándo y el último error, o null. Solo cuenta mientras no se sabe nada
     * de Shalom: con un hito ya leído, una falla puntual no cambia lo que ve
     * el cliente.
     *
     * @return array{since:string, error:?string, hours:int}|null
     */
    public static function trackingDown(ShippingRequest $s): ?array
    {
        $ce = $s->carrier_events ?? [];
        if (empty($ce['track_fail_since']) || $s->is_cancelled) {
            return null;
        }
        if (!in_array($s->carrier_status, [null, '', 'registrado'], true)) {
            return null;
        }
        $desde = Carbon::parse($ce['track_fail_since']);
        if ($desde->gt(now()->subHours(self::TRACK_DOWN_HOURS))) {
            return null;
        }

        return ['since' => $desde->format('Y-m-d H:i'), 'error' => $ce['track_error'] ?? null, 'hours' => (int) $desde->diffInHours(now())];
    }

    /**
     * El precio del envío según Shalom. Al crear la guía Shalom da una
     * cotización (por el tamaño declarado); al recibir el paquete en la
     * agencia lo mide y pesa y fija el monto real, que puede subir o bajar
     * (2026-10-29: paquete S a S/ 12 quedó como mini XS a S/ 10). Se guarda
     * el último monto y, desde que el paquete está en manos de Shalom, se da
     * por confirmado. El primer cambio frente a la cotización va a la bitácora.
     */
    private static function conPrecio(ShippingRequest $s, array $ce, array $search, ?string $estado): array
    {
        if (isset($search['monto']) && is_numeric($search['monto']) && (float) $search['monto'] > 0) {
            $ce['price_shalom'] = round((float) $search['monto'] + (float) ($search['montoAdicional'] ?? 0), 2);
            if ($estado && $estado !== 'registrado') {
                $ce['price_confirmed'] = true;
            }
        }
        if (!empty($search['tipo_pago'])) {
            $ce['pay_type'] = (string) $search['tipo_pago'];
        }
        $cot = self::cotizado($ce);
        if (!empty($ce['price_confirmed']) && empty($ce['price_logged']) && $cot !== null
            && abs($cot - (float) $ce['price_shalom']) >= 0.01) {
            $ce['price_logged'] = now()->toDateTimeString();
            \App\Models\Tenant\ShippingAuditLog::log(\App\Models\Tenant\ShippingAuditLog::ACTION_EDIT, $s->id, 'shalom_price',
                number_format($cot, 2), number_format((float) $ce['price_shalom'], 2),
                'Shalom ajustó el precio al recibir el paquete' . (!empty($ce['shalom_content']) ? ' (' . $ce['shalom_content'] . ')' : '') . '.');
        }
        // Precio confirmado: el registro pasa a decir lo que cobró Shalom en
        // todas partes. La cotización queda solo como historia (y en la bitácora).
        if (!empty($ce['price_confirmed']) && $cot !== null && abs($cot - (float) $ce['price_shalom']) >= 0.01) {
            $ce['price_quoted_original'] = $ce['price_quoted_original'] ?? $cot;
            $ce['price_quoted'] = (float) $ce['price_shalom'];
        }

        return $ce;
    }

    /** Cotización al crear la guía (las guías de antes la tienen solo en la respuesta guardada). */
    private static function cotizado(array $ce): ?float
    {
        if (isset($ce['price_quoted']) && is_numeric($ce['price_quoted'])) {
            return (float) $ce['price_quoted'];
        }
        $raw = !empty($ce['register_raw']) ? json_decode((string) $ce['register_raw'], true) : null;
        $p = is_array($raw) ? data_get($raw, 'data.precio') : null;

        return is_numeric($p) ? (float) $p : null;
    }

    /**
     * Precio del envío para mostrar: cotizado, el de Shalom y si el cliente
     * lo paga al recoger (contra entrega). Null si no hay ningún dato.
     *
     * @return array{quoted:?float, shalom:?float, confirmed:bool, diff:?float, pay_on_pickup:bool,
     *               content_quoted:?string, content_shalom:?string}|null
     */
    public static function price(ShippingRequest $s): ?array
    {
        if ($s->shipping_agency !== 'Shalom') {
            return null;
        }
        $ce = $s->carrier_events ?? [];
        $cot = self::cotizado($ce);
        $sh = isset($ce['price_shalom']) ? (float) $ce['price_shalom'] : null;
        if ($cot === null && $sh === null) {
            return null;
        }
        $conf = !empty($ce['price_confirmed']) && $sh !== null;
        // La diferencia se mide contra la cotización original, no contra el
        // registro ya actualizado.
        $orig = isset($ce['price_quoted_original']) && is_numeric($ce['price_quoted_original'])
            ? (float) $ce['price_quoted_original'] : $cot;

        return [
            'quoted'         => $cot,
            'shalom'         => $sh,
            'confirmed'      => $conf,
            'diff'           => $conf && $orig !== null ? round($sh - $orig, 2) : null,
            'pay_on_pickup'  => stripos((string) ($ce['pay_type'] ?? ''), 'contra') !== false,
            'content_quoted' => isset($ce['content']) ? self::tamano((string) $ce['content']) : null,
            'content_shalom' => !empty($ce['shalom_content']) ? self::tamano((string) $ce['shalom_content']) : null,
        ];
    }

    /** «1 MINI PAQUETERIA XS» → «1 Mini paqueteria XS»: legible y con la talla en mayúsculas. */
    private static function tamano(string $t): string
    {
        $t = ucfirst(mb_strtolower(trim($t)));

        return preg_replace_callback('/(xxs|xs|s|m|l|xl)/i', fn ($m) => mb_strtoupper($m[1]), $t);
    }

    /** El estado nunca vuelve atrás: un dato atrasado no deshace «entregado». */
    public static function noRetroceder(?string $actual, ?string $nuevo): ?string
    {
        if (!$nuevo) {
            return $actual;
        }
        $orden = array_keys(self::STEPS);
        $a = $actual ? array_search($actual, $orden, true) : false;
        $n = array_search($nuevo, $orden, true);

        return ($a !== false && $n !== false && $a > $n) ? $actual : $nuevo;
    }

    /**
     * WhatsApp «ya llegó a tu oficina», una sola vez por guía. Lo llaman el
     * webhook y la consulta periódica: el que se entere primero avisa.
     */
    /** WhatsApp a la tienda: llegó y ya se puede hacer el cambio de destino pendiente. */
    public static function notifyStorePending(ShippingRequest $s): void
    {
        $ce = $s->carrier_events ?? [];
        $p = ShalomGuideChanges::pendingDestino($s);
        if (!$p || !empty($ce['pending_alerted'])) {
            return;
        }
        $ce['pending_alerted'] = now()->toDateTimeString();
        $s->forceFill(['carrier_events' => $ce])->saveQuietly();

        try {
            $digits = preg_replace('/\D/', '', (string) \App\Models\Tenant\ShippingSetting::current()->orders_wa);
            if (strlen($digits) === 9) {
                $digits = '51' . $digits;
            }
            if (strlen($digits) < 11) {
                return;
            }
            $msg = "🔔 *Cambio de destino listo*\n\n"
                . "La guía {$s->tracking_number}" . ($s->order_id ? ' (pedido #' . str_pad((string) $s->order_id, 6, '0', STR_PAD_LEFT) . ')' : '')
                . " llegó a *{$s->agency_office_name}*.\n"
                . "Ya puedes cambiarla a *{$p['name']}*: Pedidos → ⋮ → Guía de Shalom → Cambiar la oficina de destino.";
            dispatch(\App\Jobs\SendWhatsAppMessage::text($digits, $msg));
        } catch (\Throwable $e) {
            Log::info('[shalom] Aviso de cambio pendiente no enviado: ' . $e->getMessage());
        }
    }

    public static function notifyArrived(ShippingRequest $s, ?string $fqdn = null): void
    {
        $ce = $s->carrier_events ?? [];
        if (!empty($ce['notified_destino']) || $s->is_cancelled) {
            return;
        }
        $ce['notified_destino'] = now()->toDateTimeString();
        $s->forceFill(['carrier_events' => $ce])->saveQuietly();

        try {
            $fqdn = $fqdn ?: optional(app(\Hyn\Tenancy\Environment::class)->hostname())->fqdn;
            $digits = preg_replace('/\D/', '', (string) $s->phone);
            if (strlen($digits) === 9) {
                $digits = '51' . $digits;
            }
            if (strlen($digits) < 11) {
                return;
            }
            $name = trim((string) \Illuminate\Support\Str::of((string) $s->full_name)->after(', ')->before(' ')) ?: 'hola';
            $msg = "¡Hola {$name}! 📦\n\nTu pedido ya llegó a *Shalom*"
                . ($s->agency_office_name ? " — oficina *{$s->agency_office_name}*" : '') . ".\n"
                . "Puedes recogerlo con tu DNI.\n"
                . (($p = self::price($s)) && $p['pay_on_pickup'] && ($p['shalom'] ?? $p['quoted'])
                    ? '💵 Pagas S/ ' . number_format((float) ($p['shalom'] ?? $p['quoted']), 2) . " del envío al recoger.\n" : '')
                . "📄 Guía: {$s->tracking_number} · Código: {$s->tracking_code}\n"
                . (!empty($ce['clave']) ? "🔑 Clave de recojo: {$ce['clave']}\n" : '')
                . ($fqdn ? "\n📲 Tu ticket con QR para mostrar en la agencia (con tu DNI):\nhttps://{$fqdn}/envio/seguimiento?code={$s->shipment_code}" : '');
            dispatch(\App\Jobs\SendWhatsAppMessage::text($digits, $msg));
        } catch (\Throwable $e) {
            Log::info('[shalom] WhatsApp de llegada no enviado: ' . $e->getMessage());
        }
    }

    /**
     * Anota la guía en el mapa del sistema (para que el webhook central sepa
     * de qué tienda y envío es) y, si el plan incluye webhooks, la suscribe.
     * Si la guía ya estaba anotada para otro envío, se reasigna a este.
     */
    public function watch(ShippingRequest $s): void
    {
        if (!self::applies($s)) {
            return;
        }
        try {
            $website = app(\Hyn\Tenancy\Environment::class)->tenant();
            if (!$website) {
                return;
            }
            $db = DB::connection('system')->table('shalom_guides');
            $key = ['order_number' => $s->tracking_number, 'order_code' => $s->tracking_code];
            $row = (clone $db)->where($key)->first();
            if (!$row) {
                $db->insert($key + ['website_id' => $website->id, 'shipping_request_id' => $s->id, 'created_at' => now(), 'updated_at' => now()]);
                $row = (clone $db)->where($key)->first();
            } elseif ((int) $row->website_id !== (int) $website->id || (int) $row->shipping_request_id !== (int) $s->id) {
                (clone $db)->where('id', $row->id)->update(['website_id' => $website->id, 'shipping_request_id' => $s->id, 'updated_at' => now()]);
            }
            if (!$row->subscribed && \App\Services\System\ShalomPlan::allowsWebhooks()) {
                $r = $this->api->subscribe($s->tracking_number, $s->tracking_code);
                if (!empty($r['success'])) {
                    (clone $db)->where('id', $row->id)->update(['subscribed' => true, 'updated_at' => now()]);
                }
            }
        } catch (\Throwable $e) {
            Log::info('[shalom] no se pudo suscribir la guía ' . $s->tracking_number . ': ' . $e->getMessage());
        }
    }

    /** Deja de seguir una guía: cancela la suscripción y la borra del mapa. */
    public function unwatch(?string $number, ?string $code): void
    {
        if (!$number || !$code) {
            return;
        }
        try {
            $this->api->unsubscribe($number, $code);
        } catch (\Throwable $e) {
        }
        try {
            DB::connection('system')->table('shalom_guides')
                ->where('order_number', $number)->where('order_code', $code)->delete();
        } catch (\Throwable $e) {
        }
    }

    /**
     * Guía creada desde ebaemy que Shalom todavía no recibió en el mostrador:
     * sin movimiento (o solo «registrado») pasados STALE_DAYS días hábiles.
     */
    public static function notDelivered(ShippingRequest $s): bool
    {
        $ce = $s->carrier_events ?? [];
        if (($ce['created_via'] ?? null) !== 'api' || empty($ce['created_at'])) {
            return false;
        }
        if (!in_array($s->carrier_status, [null, '', 'registrado'], true) || $s->is_cancelled) {
            return false;
        }
        // Sin respuesta del API no se sabe si se entregó: el aviso es otro.
        if (self::trackingDown($s)) {
            return false;
        }
        $desde = Carbon::parse($ce['created_at']);

        return $desde->diffInDaysFiltered(fn (Carbon $d) => !$d->isSunday(), now()) >= self::STALE_DAYS;
    }

    /** ¿Se puede quitar? Solo guías creadas desde ebaemy que el paquete aún no usó. */
    public static function removable(ShippingRequest $s): bool
    {
        $ce = $s->carrier_events ?? [];

        return ($ce['created_via'] ?? null) === 'api'
            && in_array($s->carrier_status, [null, '', 'registrado'], true);
    }

    /** Cuántas guías creadas siguen sin entregarse (aviso del menú Envíos). */
    public static function notDeliveredCount(): int
    {
        if (!self::supported()) {
            return 0;
        }

        return ShippingRequest::where('shipping_agency', 'Shalom')
            ->whereNotNull('tracking_code')
            ->where(fn ($q) => $q->whereNull('carrier_status')->orWhere('carrier_status', 'registrado'))
            ->where('created_at', '>=', now()->subDays(60))
            ->get(['id', 'carrier_events', 'carrier_status', 'status'])
            ->filter(fn ($s) => self::notDelivered($s))->count();
    }

    /**
     * Desvincula la guía del envío para poder crear otra. La guía sigue
     * existiendo en Shalom: hay que anularla en pro.shalom.pe (el API no
     * permite anular).
     */
    public function detach(ShippingRequest $s): void
    {
        $this->unwatch($s->tracking_number, $s->tracking_code);

        $s->forceFill([
            'tracking_number'    => null,
            'tracking_code'      => null,
            'carrier_status'     => null,
            'carrier_events'     => null,
            'carrier_checked_at' => null,
        ])->save();
    }

    /** ¿Conviene volver a consultar? Cada 30 min mientras no esté entregada. */
    public static function stale(ShippingRequest $s): bool
    {
        return $s->carrier_status !== 'entregado'
            && (!$s->carrier_checked_at || Carbon::parse($s->carrier_checked_at)->lt(now()->subMinutes(30)));
    }
}
