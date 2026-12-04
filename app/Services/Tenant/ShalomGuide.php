<?php

namespace App\Services\Tenant;

use App\Models\Tenant\ShippingRequest;
use App\Models\Tenant\ShippingSetting;
use App\Services\System\ShalomApi;
use App\Services\System\ShalomPlan;
use RuntimeException;

/**
 * Crear la guía de Shalom desde ebaemy, en la cuenta Shalom Pro de la tienda
 * (su instancia), ANTES de llevar el paquete a la agencia.
 *
 * Origen = oficina «Despacho desde» de la tienda; destino = la oficina que
 * eligió el cliente. Shalom devuelve la guía y su código, que quedan en el
 * envío: el rótulo oficial se baja con ellos y el seguimiento arranca solo.
 *
 * La respuesta de Shalom es un «espejo» sin esquema publicado: el número, el
 * código y el ose_id se buscan por nombre en toda la respuesta, y si no
 * aparecen se buscan en los envíos pendientes de la cuenta. La respuesta
 * cruda se guarda (recortada) para poder revisar qué devolvió.
 */
class ShalomGuide
{
    /** Tamaños que Shalom reconoce en `content` (automatizan tipo y costo). */
    public const CONTENTS = ['SOBRE', 'PAQUETE XXS', 'PAQUETE XS', 'PAQUETE S', 'PAQUETE M', 'PAQUETE L'];

    /** Minutos que se espera a Shalom tras un intento sin respuesta antes de buscar la guía. */
    public const ESPERA_MIN = 3;

    public function __construct(private ShalomApi $api) {}

    /**
     * ¿Este envío lleva el rótulo OFICIAL de Shalom en vez del de ebaemy?
     *
     * Con la cuenta de la tienda conectada, la guía se crea desde ebaemy y el
     * rótulo sale de ella (trae número y código de Shalom). Imprimirle además
     * el de ebaemy era pegar dos rótulos distintos en el mismo paquete; en el
     * lote pasaba siempre, porque el lote no sabía de Shalom.
     */
    public static function replacesLabel(ShippingRequest $s, ?ShippingSetting $st = null): bool
    {
        if ($s->shipping_agency !== 'Shalom' || $s->delivery_type !== ShippingRequest::DELIVERY_AGENCIA) {
            return false;
        }
        // La tienda eligió para este paquete su propio rótulo y sacar la guía
        // en el mostrador. Si después se crea la guía desde ebaemy, vuelve a
        // mandar la guía.
        return self::accountReady($s, $st) && !self::usesStoreLabel($s);
    }

    /** ¿Se puede crear la guía de este paquete con la cuenta Shalom de la tienda? */
    public static function accountReady(ShippingRequest $s, ?ShippingSetting $st = null): bool
    {
        if ($s->shipping_agency !== 'Shalom' || $s->delivery_type !== ShippingRequest::DELIVERY_AGENCIA) {
            return false;
        }
        $st = $st ?? ShippingSetting::current();

        return ShalomPlan::allowsInstances() && !empty($st->shalom_instance_id) && !empty($st->shalom_origin_id);
    }

    /**
     * ¿Este paquete de Shalom va con el rótulo de la tienda y la guía del
     * mostrador? Pedidos de antes de conectar la cuenta, o cuando Shalom no
     * deja crear la guía (caída, datos que faltan) y el paquete tiene que salir.
     */
    public static function usesStoreLabel(ShippingRequest $s): bool
    {
        return !empty(($s->carrier_events ?? [])['store_label']) && !ShalomTracking::hasGuide($s);
    }

    /** Marca (o desmarca) el paquete para salir con el rótulo de la tienda. */
    public static function setStoreLabel(ShippingRequest $s, bool $on, ?string $nota = null): void
    {
        $ce = $s->carrier_events ?? [];
        if ((bool) ($ce['store_label'] ?? false) === $on) {
            return;
        }
        if ($on) {
            $ce['store_label'] = now()->toDateTimeString();
        } else {
            unset($ce['store_label']);
        }
        $s->forceFill(['carrier_events' => $ce])->save();
        \App\Models\Tenant\ShippingAuditLog::log(\App\Models\Tenant\ShippingAuditLog::ACTION_EDIT, $s->id, 'shalom_label',
            $on ? 'guía de Shalom' : 'rótulo de la tienda', $on ? 'rótulo de la tienda' : 'guía de Shalom',
            $nota ?: ($on ? 'Sale con el rótulo de la tienda; la guía se saca en el mostrador de Shalom.' : null));
    }

    /** Tamaño típico de la tienda para la guía, o null si no lo configuró. */
    public static function defaultContent(?ShippingSetting $st = null): ?string
    {
        $pk = ShalomPackage::normalize(($st ?? ShippingSetting::current())->shalom_package ?? null);
        if (!$pk) {
            return null;
        }

        return $pk['type'] === 'size' ? $pk['size'] : 'PAQUETE L';
    }

    /** Por qué no se puede crear la guía de este envío, o null si se puede. */
    public static function blocker(ShippingRequest $s, ?ShippingSetting $st = null): ?string
    {
        $st = $st ?? ShippingSetting::current();
        if (!ShalomPlan::allowsInstances()) {
            return 'El plan de Shalom de ebaemy no incluye crear guías.';
        }
        if ($s->shipping_agency !== 'Shalom') {
            return 'El envío no va por Shalom.';
        }
        if ($s->delivery_type !== ShippingRequest::DELIVERY_AGENCIA) {
            return 'El envío no va por agencia (es ' . ($s->delivery_type === ShippingRequest::DELIVERY_TIENDA ? 'recojo en tienda' : 'motorizado') . '): no lleva guía de Shalom.';
        }
        if (empty($st->shalom_instance_id)) {
            return 'Conecta tu cuenta de Shalom Pro en la política de envío.';
        }
        if (empty($st->shalom_origin_id)) {
            return 'Elige en la política de envío la oficina de Shalom desde donde despachas.';
        }
        if (empty($s->agency_office_id)) {
            return 'El cliente no eligió su oficina de Shalom: complétala en el envío.';
        }
        if (!empty($s->tracking_code) || !empty(($s->carrier_events ?? [])['ose_id'])) {
            return 'Este envío ya tiene guía de Shalom.';
        }
        if (empty($s->shalom_air) && (int) $s->agency_office_id === (int) $st->shalom_origin_id) {
            return 'La oficina de destino (' . ($s->agency_office_name ?: 'la elegida') . ') es la misma desde donde despachas: '
                . 'Shalom no envía a la misma oficina. Corrige la oficina del cliente en el envío.';
        }
        // Un intento que se cortó (tiempo agotado) pudo crear la guía en
        // Shalom igual. Pasados unos minutos, `recover()` la busca en la
        // cuenta antes de crear otra; antes, Shalom puede seguir registrándola.
        $intento = ($s->carrier_events ?? [])['create_attempt_at'] ?? null;
        if ($intento && \Carbon\Carbon::parse($intento)->gt(now()->subMinutes(self::ESPERA_MIN))) {
            return 'Shalom todavía puede estar registrando la guía del intento anterior. Vuelve a intentar en '
                . self::ESPERA_MIN . ' minutos: antes de crear otra, la buscaremos en tu cuenta de Shalom.';
        }

        return null;
    }

    /**
     * @return array{number:?string, code:?string, ose_id:?string, clave:string}
     */
    /**
     * Lo que Shalom acepta como declaración jurada (texto exacto de su panel).
     * Shalom cambia la lista sin aviso: el 2026-12-04 dejó de existir
     * «Artículos de uso personal» y las guías rebotaban con «Seleccione una
     * opción válida de declaración jurada». Lista según docs.shalom-api.lat
     * (crear-envio). Si vuelve a cambiar, se corrige AQUÍ: el diálogo y el
     * lote la toman de este sitio.
     */
    public const AIR_DECLARATIONS = [
        'Documentos (Uso personal)',
        'Ropa (Uso personal)',
        'Electrodomésticos (Uso personal)',
        'Calzado (Uso personal)',
        'Repuestos (Uso personal)',
        'Juguetes (Uso personal)',
        'Cosméticos / Bisutería (Uso personal)',
        'Herramientas / Ferretería (Uso personal)',
    ];

    /** Opciones viejas que Shalom ya no acepta → la equivalente actual. */
    public const LEGACY_DECLARATIONS = [
        'Documentos'        => 'Documentos (Uso personal)',
        'Ropa'              => 'Ropa (Uso personal)',
        'Electrodomésticos' => 'Electrodomésticos (Uso personal)',
    ];

    /** Traduce una opción vieja a la vigente; lo demás se devuelve igual. */
    public static function normalizeDeclaration(?string $d): ?string
    {
        $d = trim((string) $d);

        return $d === '' ? null : (self::LEGACY_DECLARATIONS[$d] ?? $d);
    }

    /**
     * Bultos máximos por guía. Shalom Pro no admite más de 2 por guía
     * (dueño, 2026-11-18; la API llegó a aceptar 3). Con más, la tienda junta
     * los paquetes o divide el envío. Único sitio: lo usan el diálogo, el lote
     * y «rehacer la guía».
     */
    public const MAX_BULTOS = 2;

    /**
     * Declaración jurada sugerida según las categorías de los productos.
     * Shalom solo acepta sus 4 opciones (AIR_DECLARATIONS): la categoría de
     * la tienda se muestra al vendedor y la categoría oficial raíz decide la
     * opción (Moda → Ropa, Tecnología → Electrodomésticos, el resto →
     * Artículos de uso personal). Desde 2026-11-18 Shalom la exige también en
     * terrestre.
     *
     * @param  array<int,int> $itemIds
     * @return array{categorias: array<int,string>, declaracion: string}
     */
    public static function suggestDeclaration(array $itemIds): array
    {
        // Raíz oficial del marketplace → opción de Shalom. Ya no hay una
        // opción «general»: lo que no encaja queda sin sugerir y el vendedor
        // elige (el diálogo no deja crear la guía sin declaración).
        $porRaiz = [
            28  => 'Ropa (Uso personal)',                     // Moda
            60  => 'Electrodomésticos (Uso personal)',        // Tecnología
            86  => 'Cosméticos / Bisutería (Uso personal)',   // Belleza
            104 => 'Juguetes (Uso personal)',                 // Niños y bebés
            188 => 'Repuestos (Uso personal)',                // Automotor
            199 => 'Herramientas / Ferretería (Uso personal)',// Industria y oficina
            171 => 'Documentos (Uso personal)',               // Libros, música y arte
            212 => 'Juguetes (Uso personal)',                 // Coleccionables y hobbies
            206 => 'Juguetes (Uso personal)',                 // Eventos y fiestas
            226 => 'Juguetes (Uso personal)',                 // Navidad
        ];
        $general = null;

        $items = \App\Models\Tenant\Item::whereIn('id', array_filter(array_map('intval', $itemIds)))
            ->get(['id', 'category_id', 'marketplace_category_id']);

        $categorias = \Modules\Item\Models\Category::whereIn('id', $items->pluck('category_id')->filter())
            ->pluck('name')->filter()->unique()->values()->all();

        $votos = [];
        foreach ($items as $it) {
            $raiz = self::officialRoot($it->marketplace_category_id);
            $op = $porRaiz[$raiz] ?? $general;
            if ($op === null) {
                continue;
            }
            $votos[$op] = ($votos[$op] ?? 0) + 1;
        }
        arsort($votos);
        $declaracion = $votos ? array_key_first($votos) : $general;
        // Empate entre opciones distintas: la general, que abarca a todas.
        if (count($votos) > 1 && count(array_unique(array_values($votos))) === 1) {
            $declaracion = $general;
        }

        return ['categorias' => $categorias, 'declaracion' => $declaracion, 'opciones' => self::AIR_DECLARATIONS];
    }

    private static function officialRoot($categoryId): ?int
    {
        $id = (int) $categoryId;
        for ($i = 0; $id && $i < 8; $i++) {
            $parent = \Illuminate\Support\Facades\DB::connection('system')
                ->table('marketplace_categories')->where('id', $id)->value('parent_id');
            if (!$parent) {
                return $id;
            }
            $id = (int) $parent;
        }

        return $id ?: null;
    }

    public function create(ShippingRequest $s, string $content, ?string $clave = null, ?string $declaracion = null): array
    {
        // Doble clic o dos operadores a la vez: una sola creación por envío.
        $lock = \Illuminate\Support\Facades\Cache::lock('shalom_guide:' . $s->getConnection()->getDatabaseName() . ':' . $s->id, 180);
        if (!$lock->get()) {
            throw new RuntimeException('Ya se está creando la guía de este envío. Espera un momento.');
        }
        try {
            return $this->createLocked($s->fresh(), $content, $clave, $declaracion);
        } finally {
            $lock->release();
        }
    }

    private function createLocked(ShippingRequest $s, string $content, ?string $clave, ?string $declaracion = null): array
    {
        $st = ShippingSetting::current();
        // Intento anterior sin respuesta clara: el 28-10 un reintento a ciegas
        // dejó dos guías reales (importacionesdeywa, pedido 177). Primero se
        // busca en la cuenta de Shalom la que pudo quedar creada.
        if (!empty(($s->carrier_events ?? [])['create_attempt_at']) && !ShalomTracking::hasGuide($s)
            && \Carbon\Carbon::parse($s->carrier_events['create_attempt_at'])->lte(now()->subMinutes(self::ESPERA_MIN))) {
            if ($rec = $this->recover($s, $st)) {
                return $rec;
            }
            $s->refresh();
        }
        if ($why = self::blocker($s, $st)) {
            throw new RuntimeException($why);
        }
        if (!in_array($content, self::CONTENTS, true)) {
            throw new RuntimeException('Elige el tamaño del paquete.');
        }
        try {
            $vigente = \App\Models\System\ShalomAgency::selectable()->find((int) $s->agency_office_id);
        } catch (\Throwable $e) {
            $vigente = true;   // sin catálogo: que decida Shalom
        }
        if (!$vigente) {
            throw new RuntimeException('La oficina ' . ($s->agency_office_name ?: '') . ' ya no recibe envíos de Shalom. Elige otra en el envío.');
        }

        // Empresa (RUC) o pasaporte: Shalom entrega a una PERSONA con DNI o CE.
        [$dni, $fullName] = self::recipient($s);
        if (!self::validRecipientDoc($dni)) {
            throw new RuntimeException($s->is_company || $s->document_type === 'pasaporte'
                ? 'Shalom no entrega a ' . ($s->is_company ? 'un RUC' : 'un pasaporte') . ': indica en el envío quién recoge, con su DNI o carné de extranjería.'
                : 'Shalom necesita el DNI (8 dígitos) o el carné de extranjería (9 a 12) de quien recoge.');
        }
        $phone = preg_replace('/\D/', '', (string) $s->phone);
        $phone = strlen($phone) > 9 ? substr($phone, -9) : $phone;
        if (strlen($phone) !== 9) {
            throw new RuntimeException('Shalom necesita un celular de 9 dígitos.');
        }

        [$nombres, $paterno, $materno] = $this->names($fullName, $dni);
        // Prioridad: la del diálogo o la clave del día (fija / alterna / del día).
        $delDialogo = preg_match('/^\d{4}$/', (string) $clave) === 1;
        $clave = $delDialogo ? $clave : self::claveDelDia($st);

        // Aéreo: destino «0» + ter_id y declaración jurada obligatoria.
        $bultos = max(1, (int) ($s->package_count ?: 1));
        if ($bultos > self::MAX_BULTOS) {
            throw new RuntimeException('Shalom acepta hasta ' . self::MAX_BULTOS . ' bultos por guía y este envío tiene '
                . $bultos . '. Junta los paquetes (por ejemplo, flejando las cajas) o divide el envío en dos guías.');
        }

        $aereo = !empty($s->shalom_air);
        $declaracion = self::normalizeDeclaration($declaracion);
        if ($aereo && !in_array($declaracion, self::AIR_DECLARATIONS, true)) {
            throw new RuntimeException('El envío es aéreo: elige qué contiene el paquete (declaración jurada).');
        }
        // Terrestre: Shalom a veces también exige declarar el contenido (p. ej.
        // Nazca, 2026-11-18: «debe seleccionar una opción de declaración
        // jurada»). Si la tienda la eligió tras ese rechazo, se envía sin aereo.
        $declaracionTerrestre = !$aereo && in_array($declaracion, self::AIR_DECLARATIONS, true);
        $extra = $aereo
            ? ['aereo' => 1, 'declaracion_jurada' => $declaracion]
            : ($declaracionTerrestre ? ['declaracion_jurada' => $declaracion] : []);

        $extraRef = new \stdClass();
        $extraRef->v = $extra;

        // Marca del intento ANTES de llamar: si se corta, no se reintenta a ciegas.
        $s->forceFill(['carrier_events' => array_merge($s->carrier_events ?? [], ['create_attempt_at' => now()->toDateTimeString()])])->saveQuietly();

        $sinRespuesta = 'La guía pudo crearse igual. Vuelve a intentar en ' . self::ESPERA_MIN
            . ' minutos: antes de crear otra, la buscaremos en tu cuenta de Shalom.';
        // `$extra` por referencia: el reintento sin declaración lo vacía después.
        $registrar = fn (string $c) => $this->api->registerGuide($st->shalom_instance_id, $extraRef->v + [
            'origen'    => (int) $st->shalom_origin_id,
            'destino'   => $aereo ? '0' . (int) $s->agency_office_id : (int) $s->agency_office_id,
            'documento' => $dni,
            'name'      => $nombres,
            'firstname' => $paterno,
            'lastname'  => $materno,
            'phone'     => (int) $phone,
            'content'   => $content,
            'cantidad'  => max(1, (int) ($s->package_count ?: 1)),
            'clave'     => $c,
            ]);
        try {
            try {
                $r = $registrar($clave);
            } catch (RuntimeException $e) {
                // «Seleccione una opción válida de declaración jurada» en un
                // envío terrestre: Shalom cambió su lista otra vez. No se creó
                // nada; se reintenta UNA vez sin declarar (antes del 2026-11-18
                // en terrestre era opcional). Si entonces la exige, el diálogo
                // muestra el selector y el usuario elige de la lista nueva.
                if ($declaracionTerrestre && (int) $e->getCode() === 400
                    && preg_match('/opci[oó]n v[aá]lida.*declaraci/iu', $e->getMessage())) {
                    \Illuminate\Support\Facades\Log::warning('[ShalomGuide] declaración rechazada; reintento sin ella', [
                        'shipment_id' => $s->id, 'declaracion' => $declaracion, 'message' => $e->getMessage(),
                    ]);
                    $extraRef->v = [];
                    $r = $registrar($clave);
                } elseif (!self::esClaveDeAyer($e->getMessage()) || !($otra = self::claveDelDia($st, [$clave]))) {
                    // «No puedes usar la clave del día anterior»: no se creó nada;
                    // se reintenta una vez con la otra clave del día.
                    throw $e;
                } else {
                    $clave = $otra;
                    $r = $registrar($clave);
                }
            }
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            // Tiempo agotado o sin conexión: no se sabe si se creó. La marca se queda.
            throw new RuntimeException('Shalom no respondió a tiempo. ' . $sinRespuesta);
        } catch (RuntimeException $e) {
            $codigo = (int) $e->getCode();
            if ($codigo >= 400 && $codigo < 500 && !in_array($codigo, [408, 429], true)) {
                // Rechazo claro: no se creó nada. Se puede corregir y reintentar ya.
                // Se registra qué se mandó (sin datos personales) para poder
                // diagnosticar rechazos nuevos de Shalom.
                \Illuminate\Support\Facades\Log::warning('[ShalomGuide] rechazo', [
                    'shipment_id' => $s->id, 'status' => $codigo, 'message' => $e->getMessage(),
                    'destino' => $aereo ? '0' . (int) $s->agency_office_id : (int) $s->agency_office_id,
                    'campos' => array_keys($extraRef->v), 'declaracion' => $declaracion, 'content' => $content,
                ]);
                $this->clearAttempt($s);
                throw new RuntimeException('Shalom rechazó la guía: ' . preg_replace('/^Shalom API \d+:\s*/', '', $e->getMessage()));
            }
            throw new RuntimeException('Shalom tuvo un problema (' . $e->getMessage() . '). ' . $sinRespuesta);
        }

        if (isset($r['success']) && $r['success'] === false) {
            $this->clearAttempt($s);
            throw new RuntimeException('Shalom rechazó la guía: ' . ($r['message'] ?? $r['error'] ?? 'sin detalle'));
        }

        $found = $this->extract($r);
        if (!$found['number'] || !$found['code']) {
            try {
                $pend = $this->api->pendingShipments($st->shalom_instance_id);
                $found = array_merge($found, array_filter($this->extract($this->matchPending($pend, $dni, $found['ose_id']))));
            } catch (\Throwable $e) {
                // Sin pendientes: queda con lo que haya (el ose_id basta para el rótulo).
            }
        }

        $ce = $s->carrier_events ?: [];
        unset($ce['create_attempt_at']);
        $ce['ose_id'] = $found['ose_id'];
        $ce['clave'] = $clave;
        $ce['content'] = $content;
        $ce['air'] = $aereo;
        $ce['created_via'] = 'api';
        $ce['created_at'] = now()->toDateTimeString();
        $ce['register_raw'] = mb_substr(json_encode($r, JSON_UNESCAPED_UNICODE), 0, 4000);
        if (is_numeric($cot = data_get($r, 'data.precio') ?? data_get($r, 'precio'))) {
            $ce['price_quoted'] = round((float) $cot, 2);
        }

        $s->forceFill([
            'tracking_number' => $found['number'] ?: $s->tracking_number,
            'tracking_code'   => $found['code'] ?: $s->tracking_code,
            'carrier_events'  => $ce,
        ])->save();

        $tr = app(ShalomTracking::class);
        $tr->watch($s);
        $tr->refresh($s);
        $this->warmPdfs($s);

        return $found + ['clave' => $clave];
    }

    /**
     * Busca en los envíos pendientes de la cuenta Shalom la guía de un intento
     * que no tuvo respuesta clara, y si hay UNA sola que calza (mismo DNI de
     * quien recoge, misma oficina de destino, registrada desde el intento) la
     * une al envío. Si hay varias, avisa cuáles anular; si no hay ninguna,
     * libera el envío para crearla de nuevo.
     *
     * @return array|null la guía recuperada, o null si no había nada que recuperar
     */
    public function recover(ShippingRequest $s, ?ShippingSetting $st = null): ?array
    {
        $st = $st ?? ShippingSetting::current();
        $ce = $s->carrier_events ?? [];
        $intento = $ce['create_attempt_at'] ?? null;
        if (!$intento || ShalomTracking::hasGuide($s) || empty($st->shalom_instance_id)) {
            return null;
        }
        $desde = \Carbon\Carbon::parse($intento)->subMinutes(5);

        try {
            $pend = $this->api->pendingShipments($st->shalom_instance_id);
        } catch (\Throwable $e) {
            // Sin poder mirar la cuenta no se crea otra a ciegas (media hora como mucho).
            if (\Carbon\Carbon::parse($intento)->gt(now()->subMinutes(30))) {
                throw new RuntimeException('No pudimos confirmar con Shalom si la guía del intento anterior se creó. '
                    . 'Revisa en pro.shalom.pe (Envíos pendientes) antes de reintentar, o prueba de nuevo en unos minutos.');
            }
            $this->clearAttempt($s);

            return null;
        }

        $dni = $this->recipientDni($s);
        $cands = collect(is_array($pend) ? $pend : [])->filter(function ($r) use ($s, $dni, $desde) {
            if (!is_array($r) || data_get($r, 'was_delete_of_empresarial') || data_get($r, 'was_deny_of_empresarial')) {
                return false;
            }
            $f = data_get($r, 'date_receive_of_empresarial');

            return (string) data_get($r, 'receiver_person.document') === $dni
                && (int) data_get($r, 'destination_station.ter_id') === (int) $s->agency_office_id
                && $f && \Carbon\Carbon::parse($f)->gte($desde);
        })->reject(fn ($r) => ShippingRequest::where('id', '!=', $s->id)
            ->where('tracking_number', (string) data_get($r, 'service_order_guia_empresarial'))->exists())
          ->values();

        if ($cands->count() > 1) {
            throw new RuntimeException('En tu cuenta de Shalom hay ' . $cands->count() . ' guías pendientes para este cliente desde el intento anterior ('
                . $cands->map(fn ($r) => data_get($r, 'service_order_guia_empresarial'))->implode(', ')
                . '). Anula en pro.shalom.pe las que sobren y vuelve a intentar.');
        }
        if ($cands->isEmpty()) {
            // No quedó creada: se puede crear de nuevo.
            $this->clearAttempt($s);

            return null;
        }

        $r = $cands->first();
        $found = [
            'number' => (string) data_get($r, 'service_order_guia_empresarial') ?: null,
            'code'   => strtoupper((string) data_get($r, 'code_service_order_empresarial')) ?: null,
            'ose_id' => (string) data_get($r, 'service_order_id_empresarial') ?: null,
        ];
        $clave = (string) (data_get($r, 'code_val') ?: ($ce['clave'] ?? ''));
        unset($ce['create_attempt_at']);
        $ce['ose_id'] = $found['ose_id'];
        $ce['clave'] = $clave;
        $ce['air'] = !empty($s->shalom_air);
        $ce['created_via'] = 'api-recuperada';
        $ce['created_at'] = now()->toDateTimeString();
        $ce['shalom_content'] = data_get($r, 'detail_service.0.type_product.name');
        $s->forceFill(['tracking_number' => $found['number'], 'tracking_code' => $found['code'], 'carrier_events' => $ce])->save();
        \App\Models\Tenant\ShippingAuditLog::log(\App\Models\Tenant\ShippingAuditLog::ACTION_EDIT, $s->id, 'shalom_guide', null, $found['number'],
            'Guía recuperada: el intento anterior sí la creó en Shalom, aunque no respondió a tiempo.');

        $tr = app(ShalomTracking::class);
        $tr->watch($s);
        $tr->refresh($s);
        $this->warmPdfs($s);

        return $found + ['clave' => $clave, 'recovered' => true];
    }

    private function clearAttempt(ShippingRequest $s): void
    {
        $ce = $s->carrier_events ?? [];
        if (array_key_exists('create_attempt_at', $ce)) {
            unset($ce['create_attempt_at']);
            $s->forceFill(['carrier_events' => $ce])->saveQuietly();
        }
    }

    /**
     * La clave de recojo de hoy. Shalom no acepta la que se usó AYER en una
     * guía nueva (las de días anteriores sí): se usa la fija si ayer no se
     * usó; si no, la alterna; si tampoco, la que ya llevan las guías de hoy
     * o una nueva. Así todas las guías del día comparten una sola clave.
     * Sin clave fija configurada: una por guía, como siempre.
     *
     * @param string[] $evitar además de las de ayer (la que acaba de rechazar)
     */
    public static function claveDelDia(ShippingSetting $st, array $evitar = []): ?string
    {
        $ok = fn ($c) => preg_match('/^\d{4}$/', (string) $c) === 1;
        $fija = $ok($st->shalom_default_clave ?? null) ? $st->shalom_default_clave : null;
        $alt = $ok($st->shalom_alt_clave ?? null) ? $st->shalom_alt_clave : null;
        $ayer = array_merge(self::clavesDelDia(now()->subDay()->toDateString()), $evitar);

        if (!$fija && !$evitar) {
            return str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
        }
        foreach ([$fija, $alt] as $c) {
            if ($c && !in_array($c, $ayer, true)) {
                return $c;
            }
        }
        foreach (array_count_values(self::clavesDelDia(now()->toDateString())) as $c => $n) {
            if (!in_array((string) $c, $ayer, true)) {
                return (string) $c;
            }
        }
        do {
            $c = str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
        } while (in_array($c, $ayer, true));

        return $c;
    }

    /** Claves de las guías creadas ese día (Y-m-d). */
    public static function clavesDelDia(string $fecha): array
    {
        try {
            return ShippingRequest::whereNotNull('tracking_number')
                ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(carrier_events, '$.created_at')) LIKE ?", [$fecha . '%'])
                ->get(['id', 'carrier_events'])
                ->map(fn ($s) => (string) (($s->carrier_events ?? [])['clave'] ?? ''))
                ->filter(fn ($c) => preg_match('/^\d{4}$/', $c))
                ->values()->all();
        } catch (\Throwable $e) {
            return [];
        }
    }

    public static function esClaveDeAyer(string $msg): bool
    {
        return (bool) preg_match('/clave.*(d[ií]a anterior|ayer)/iu', $msg);
    }

    /** Documento que Shalom acepta como destinatario: DNI (8) o carné de extranjería (9 a 12). */
    public static function validRecipientDoc(string $doc): bool
    {
        // Un RUC no llega aquí: `recipient()` ya lo cambia por quien recoge.
        return preg_match('/^\d{8,12}$/', $doc) === 1;
    }

    /**
     * Documento y nombre del destinatario de la guía. Shalom entrega a una
     * persona con DNI o carné de extranjería: un RUC o un pasaporte no le
     * sirven, y ahí va la persona autorizada a recoger (pedido 565 alasitas:
     * cliente con CE de 9 dígitos, rechazado como «DNI de 8 dígitos»).
     *
     * @return array{0:string, 1:string}
     */
    public static function recipient(ShippingRequest $s): array
    {
        $propio = !$s->is_company && $s->document_type !== 'pasaporte';

        return [
            preg_replace('/\D/', '', (string) ($propio ? $s->dni : $s->pickup_person_dni)),
            (string) ($propio ? $s->full_name : $s->pickup_person_name),
        ];
    }

    private function recipientDni(ShippingRequest $s): string
    {
        return self::recipient($s)[0];
    }

    /** Ticket oficial de Shalom (PDF con el QR que escanea la agencia). */
    public function voucher(ShippingRequest $s): string
    {
        $st = ShippingSetting::current();
        if (empty($st->shalom_instance_id)) {
            throw new RuntimeException('Conecta tu cuenta de Shalom Pro en la configuración de envíos.');
        }
        $ose = ($s->carrier_events ?? [])['ose_id'] ?? null;
        if (!$ose && (!$s->tracking_number || !$s->tracking_code)) {
            throw new RuntimeException('El envío todavía no tiene guía de Shalom.');
        }

        return $this->cached($s, 'ticket', fn () => $this->api->voucher($st->shalom_instance_id, $ose ? ['ose_id' => $ose] : ['orderNumber' => $s->tracking_number, 'orderCode' => $s->tracking_code]));
    }

    /**
     * El mismo ticket como imagen PNG: el cliente lo muestra desde el celular
     * en la agencia y escanean su QR, en vez de dictar guía y clave.
     */
    public function voucherImage(ShippingRequest $s): string
    {
        $st = ShippingSetting::current();
        if (empty($st->shalom_instance_id)) {
            throw new RuntimeException('La tienda no tiene su cuenta de Shalom Pro conectada.');
        }
        $ose = ($s->carrier_events ?? [])['ose_id'] ?? null;
        if (!$ose && (!$s->tracking_number || !$s->tracking_code)) {
            throw new RuntimeException('El envío todavía no tiene guía de Shalom.');
        }

        return $this->cached($s, 'ticket', fn () => self::sinBlancoAbajo($this->api->voucher($st->shalom_instance_id,
            $ose ? ['ose_id' => $ose] : ['orderNumber' => $s->tracking_number, 'orderCode' => $s->tracking_code], 'png')), 'png');
    }

    /** El PNG de Shalom trae media hoja en blanco debajo del ticket: se recorta. */
    private static function sinBlancoAbajo(string $png): string
    {
        if (!function_exists('imagecreatefromstring') || !str_starts_with($png, "\x89PNG")) {
            return $png;
        }
        try {
            $im = imagecreatefromstring($png);
            $w = imagesx($im); $h = imagesy($im);
            $ultima = $h - 1;
            for ($y = $h - 1; $y > 0; $y -= 2) {
                for ($x = 0; $x < $w; $x += 6) {
                    $c = imagecolorat($im, $x, $y);
                    if ((($c >> 24) & 127) > 100) {
                        continue;   // transparente = vacío
                    }
                    if ((($c >> 16) & 255) < 235 || (($c >> 8) & 255) < 235 || ($c & 255) < 235) {
                        $ultima = $y;
                        break 2;
                    }
                }
            }
            $alto = min($h, $ultima + 40);
            if ($alto >= $h - 10) {
                return $png;
            }
            $out = imagecrop($im, ['x' => 0, 'y' => 0, 'width' => $w, 'height' => $alto]);
            ob_start();
            imagepng($out, null, 6);

            return ob_get_clean() ?: $png;
        } catch (\Throwable $e) {
            return $png;
        }
    }

    /** Rótulo oficial de Shalom (PDF). */
    public function label(ShippingRequest $s): string
    {
        $st = ShippingSetting::current();
        if (empty($st->shalom_instance_id)) {
            throw new RuntimeException('Conecta tu cuenta de Shalom Pro en la política de envío.');
        }
        $ose = ($s->carrier_events ?? [])['ose_id'] ?? null;
        $guide = $ose ? ['ose_id' => $ose] : ['orderNumber' => $s->tracking_number, 'orderCode' => $s->tracking_code];
        if (!$ose && (!$s->tracking_number || !$s->tracking_code)) {
            throw new RuntimeException('El envío todavía no tiene guía de Shalom.');
        }

        return $this->cached($s, 'rotulo', fn () => $this->api->officialLabel($st->shalom_instance_id, $guide));
    }

    /**
     * El PDF de Shalom se guarda la primera vez que se baja.
     *
     * Cada apertura del rótulo lo pedía a Shalom en vivo (varios segundos por
     * envío, y en un lote se sumaban), y para una misma guía el PDF no cambia.
     * El nombre lleva la guía: si se quita y se crea otra, sale un archivo
     * nuevo y el viejo no se vuelve a servir. Solo se guarda si es un PDF.
     */
    private function cached(ShippingRequest $s, string $doc, callable $bajar, string $ext = 'pdf'): string
    {
        $ce = $s->carrier_events ?? [];
        $guia = md5(($ce['ose_id'] ?? '') . '|' . $s->tracking_number . '|' . $s->tracking_code);
        $ruta = 'shalom-pdf/' . $s->getConnection()->getDatabaseName() . '/' . $s->id . '-' . $doc . '-' . $guia . '.' . $ext;
        $disco = \Illuminate\Support\Facades\Storage::disk('local');

        if ($disco->exists($ruta)) {
            return $disco->get($ruta);
        }
        $pdf = $bajar();
        $firma = $ext === 'png' ? "\x89PNG" : '%PDF';
        if (is_string($pdf) && str_starts_with($pdf, $firma)) {
            // La copia es solo para ir más rápido: si no se puede guardar
            // (permisos de la carpeta), el PDF se entrega igual.
            rescue(fn () => $disco->put($ruta, $pdf), null, false);
        }

        return $pdf;
    }

    /**
     * Deja el rótulo y el ticket ya guardados, para que la primera vez que se
     * abran también salgan al instante. Corre después de responder: crear la
     * guía no espera por esto, y si falla, se bajan al abrirlos como antes.
     */
    public function warmPdfs(ShippingRequest $s): void
    {
        app()->terminating(function () use ($s) {
            foreach (['label', 'voucher'] as $m) {
                try {
                    $this->{$m}($s->fresh());
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::info('Shalom: no se pudo adelantar el ' . $m . ' del envío ' . $s->id . ': ' . $e->getMessage());
                }
            }
        });
    }

    /**
     * Nombres y apellidos por separado. El nombre que guarda el sistema viene
     * de RENIEC como «PATERNO MATERNO, NOMBRES»; si no tiene coma se pide a
     * Shalom (GET /account/dni) y, como último recurso, se parte por palabras.
     *
     * @return array{0:string,1:string,2:string}
     */
    private function names(string $full, string $dni): array
    {
        $full = trim(preg_replace('/\s+/', ' ', mb_strtoupper($full)));
        if (str_contains($full, ',')) {
            [$ap, $no] = array_map('trim', explode(',', $full, 2));
            $aps = explode(' ', $ap, 2);
            if ($no !== '' && $aps[0] !== '') {
                return [$no, $aps[0], $aps[1] ?? '-'];
            }
        }

        // RENIEC solo conoce DNI: un carné de extranjería se parte por palabras.
        try {
            if (strlen($dni) !== 8) {
                throw new RuntimeException('sin RENIEC');
            }
            $d = $this->api->dni($dni);
            $no = $this->find($d, ['nombres', 'name', 'nombre', 'prenombres']);
            $pa = $this->find($d, ['apellidopaterno', 'apellido_paterno', 'paterno', 'firstname', 'ape_paterno']);
            $ma = $this->find($d, ['apellidomaterno', 'apellido_materno', 'materno', 'lastname', 'ape_materno']);
            if ($no && $pa) {
                return [mb_strtoupper($no), mb_strtoupper($pa), mb_strtoupper($ma ?: '-')];
            }
        } catch (\Throwable $e) {
        }

        // «NOMBRES PATERNO MATERNO»: los dos últimos son apellidos.
        $w = explode(' ', $full);
        if (count($w) >= 3) {
            $ma = array_pop($w);
            $pa = array_pop($w);

            return [implode(' ', $w), $pa, $ma];
        }

        return [$w[0] ?? $full, $w[1] ?? '-', '-'];
    }

    /** Número de guía, código y ose_id, busquen donde busquen en la respuesta. */
    private function extract($r): array
    {
        $num = $this->find($r, ['numero_orden', 'orden_numero', 'ordernumber', 'order_number', 'nro_orden', 'numero_guia', 'guia', 'numero', 'ose_numero'], '/^\d{6,12}$/');
        $code = $this->find($r, ['codigo_orden', 'ordercode', 'order_code', 'codigo_seguridad', 'codigo', 'ose_codigo', 'code'], '/^[A-Z0-9]{4}$/i');
        $ose = $this->find($r, ['ose_id', 'service_order_id', 'serviceorderid'], '/^\d+$/');

        return ['number' => $num, 'code' => $code ? strtoupper($code) : null, 'ose_id' => $ose];
    }

    /** El envío pendiente que corresponde: por ose_id, o el último de ese DNI. */
    private function matchPending($pend, string $dni, ?string $ose): array
    {
        $rows = [];
        $walk = function ($v) use (&$walk, &$rows) {
            if (is_array($v)) {
                if ($this->find($v, ['ose_id', 'service_order_id'], null, false)) {
                    $rows[] = $v;
                }
                foreach ($v as $x) {
                    $walk($x);
                }
            }
        };
        $walk($pend);
        foreach ($rows as $row) {
            if ($ose && (string) $this->find($row, ['ose_id', 'service_order_id'], null, false) === (string) $ose) {
                return $row;
            }
        }
        // Sin ose_id no se adivina: el mismo DNI puede tener otras guías
        // pendientes y asignar la equivocada es peor que no asignar.
        return [];
    }

    /** Busca una clave (sin mayúsculas ni guiones) en todo el árbol; opcionalmente que el valor cumpla un patrón. */
    private function find($data, array $keys, ?string $pattern = null, bool $deep = true): ?string
    {
        if (!is_array($data)) {
            return null;
        }
        foreach ($data as $k => $v) {
            if (is_string($k) && in_array(strtolower(str_replace('-', '_', $k)), $keys, true) && (is_string($v) || is_int($v))) {
                $v = trim((string) $v);
                if ($v !== '' && (!$pattern || preg_match($pattern, $v))) {
                    return $v;
                }
            }
        }
        if ($deep) {
            foreach ($data as $v) {
                if (is_array($v) && ($hit = $this->find($v, $keys, $pattern, true))) {
                    return $hit;
                }
            }
        }

        return null;
    }
}
