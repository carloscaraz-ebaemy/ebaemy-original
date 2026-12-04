<?php

namespace App\Services\Tenant;

use App\Models\System\ShalomAgency;
use App\Models\Tenant\ShippingAuditLog;
use App\Models\Tenant\ShippingRequest;
use App\Models\Tenant\ShippingSetting;
use App\Services\System\ShalomApi;
use App\Services\System\ShalomPlan;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Cambios sobre una guía de Shalom YA creada (autogestiones del API).
 *
 * La guía no se edita: Shalom permite cambiar la clave de recojo (un paso) y,
 * con un código que manda por SMS o email, la oficina de destino o quién
 * recoge. Cada cambio confirmado se copia al envío: si Shalom lleva el
 * paquete a una oficina y el panel dice otra, el rótulo y el aviso al cliente
 * mienten. Por eso `ShalomTracking::guardChange` bloquea cambiar esos campos
 * por los formularios normales y este es el único camino.
 *
 * La cantidad de bultos NO es una autogestión: se cambia quitando la guía y
 * creándola de nuevo (solo mientras el paquete no llegó a la agencia).
 */
class ShalomGuideChanges
{
    /** Tipos que se ofrecen desde el panel. */
    public const TYPES = ['cambio_destino', 'cambiar_contacto'];

    public function __construct(private ShalomApi $api) {}

    /** Por qué no se puede gestionar esta guía, o null si se puede. */
    public static function blocker(ShippingRequest $s): ?string
    {
        if (!ShalomPlan::allowsInstances()) {
            return 'El plan de Shalom de ebaemy no incluye gestionar guías.';
        }
        if (empty(ShippingSetting::current()->shalom_instance_id)) {
            return 'Conecta tu cuenta de Shalom Pro en la política de envío.';
        }
        if (!ShalomTracking::applies($s)) {
            return 'La guía todavía no tiene número de Shalom. Aparece en unos minutos después de crearla.';
        }
        if ($s->carrier_status === 'entregado') {
            return 'El paquete ya se entregó: no hay nada que cambiar.';
        }

        return null;
    }

    /**
     * Cambio de destino que Shalom aún no permite (el paquete va en camino):
     * se guarda para avisar a la tienda cuando llegue y, mientras, no se le
     * manda al cliente el «ya llegó» de la oficina que se va a cambiar.
     */
    public static function setPendingDestino(ShippingRequest $s, ShalomAgency $office): void
    {
        $ce = $s->carrier_events ?? [];
        $ce['pending_destino'] = [
            'id'      => (int) $office->ter_id,
            'name'    => $office->name,
            'place'   => trim($office->province . ', ' . $office->department, ', '),
            'address' => $office->address,
            'at'      => now()->toDateTimeString(),
        ];
        unset($ce['pending_alerted']);
        $s->forceFill(['carrier_events' => $ce])->saveQuietly();
        ShippingAuditLog::log(ShippingAuditLog::ACTION_EDIT, $s->id, 'pending_destino', $s->agency_office_name, $office->name,
            'Cambio de destino pendiente: Shalom lo permite cuando el paquete llegue a ' . ($s->agency_office_name ?: 'su destino'));
    }

    /** Solicitud del usuario: «avísame cuando llegue» para cambiar a esta oficina. */
    public function requestWhenArrives(ShippingRequest $s, int $destino): string
    {
        $this->assertManageable($s);
        $office = ShalomAgency::selectable()->find($destino);
        if (!$office) {
            throw new RuntimeException('Elige una oficina de Shalom de la lista.');
        }
        if ((int) $office->ter_id === (int) $s->agency_office_id) {
            throw new RuntimeException('El paquete ya va a esa oficina.');
        }
        self::setPendingDestino($s, $office);

        return 'Solicitud guardada: cuando el paquete llegue a ' . ($s->agency_office_name ?: 'su destino')
            . ', el pedido subirá al inicio de la lista y te avisaremos por WhatsApp para cambiarlo a ' . $office->name . '.';
    }

    public static function cancelPendingDestino(ShippingRequest $s): void
    {
        $p = self::pendingDestino($s);
        if (!$p) {
            return;
        }
        $ce = $s->carrier_events ?? [];
        unset($ce['pending_destino'], $ce['pending_alerted']);
        $s->forceFill(['carrier_events' => $ce])->saveQuietly();
        ShippingAuditLog::log(ShippingAuditLog::ACTION_EDIT, $s->id, 'pending_destino', $p['name'], null, 'Solicitud de cambio de destino cancelada');
    }

    public static function pendingDestino(ShippingRequest $s): ?array
    {
        $p = ($s->carrier_events ?? [])['pending_destino'] ?? null;

        return is_array($p) && !empty($p['id']) ? $p : null;
    }

    /** Guías con el cambio pendiente que ya llegaron: hay que hacerlo ahora. */
    public static function pendingReadyCount(): int
    {
        try {
            return ShippingRequest::where('shipping_agency', 'Shalom')->where('carrier_status', 'destino')
                ->where('carrier_events', 'like', '%pending_destino%')
                ->get(['id', 'carrier_events'])->filter(fn ($s) => self::pendingDestino($s))->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    public function changeClave(ShippingRequest $s, string $clave): void
    {
        $this->assertManageable($s);
        $this->api->changePickupCode($this->instance(), $s->tracking_number, $s->tracking_code, $clave);

        $ce = $s->carrier_events ?? [];
        $antes = $ce['clave'] ?? null;
        $ce['clave'] = $clave;
        $s->forceFill(['carrier_events' => $ce])->save();

        ShippingAuditLog::log(ShippingAuditLog::ACTION_EDIT, $s->id, 'shalom_clave', $antes, $clave, 'Clave de recojo cambiada en Shalom');
    }

    /**
     * Primer paso: Shalom guarda el cambio y manda el código al teléfono.
     *
     * @param array{destino?:int, destinatario?:string, nombre?:string} $params
     * @return array{challenge:string, canal:string, expira:?string}
     */
    public function start(ShippingRequest $s, string $tipo, string $telefono, array $params): array
    {
        $this->assertManageable($s);
        if (!in_array($tipo, self::TYPES, true)) {
            throw new RuntimeException('Ese cambio no se puede hacer desde aquí.');
        }

        $data = ['guia' => $s->tracking_number, 'codigo' => $s->tracking_code, 'tipo' => $tipo, 'telefono' => $telefono];
        $local = [];

        if ($tipo === 'cambio_destino') {
            $office = ShalomAgency::selectable()->find((int) ($params['destino'] ?? 0));
            if (!$office) {
                throw new RuntimeException('Elige una oficina de Shalom de la lista.');
            }
            if ((int) $office->ter_id === (int) $s->agency_office_id) {
                throw new RuntimeException('El paquete ya va a esa oficina.');
            }
            $data['destino'] = (int) $office->ter_id;
            // Shalom solo lo toma solo con el envío pendiente; si el paquete ya
            // salió hay que mandarlo, o responde 400 (pasó con la guía en camino).
            // Es el documento con que se creó la guía: el del cliente, o el del
            // autorizado si el cliente es empresa.
            // `guide_recipient_doc` cuando la guía se pasó a otro pedido y el
            // cliente del envío ya no es el destinatario de la guía.
            $doc = preg_replace('/\D/', '', (string) (($s->carrier_events ?? [])['guide_recipient_doc']
                ?? ShalomGuide::recipient($s)[0]));
            if ($doc !== '') {
                $data['destinatario'] = $doc;
            }
            $local = ['destino' => (int) $office->ter_id];
        } else {
            $doc = preg_replace('/\D/', '', (string) ($params['destinatario'] ?? ''));
            if (!preg_match('/^\d{8,12}$/', $doc)) {
                throw new RuntimeException('El documento de quien recoge debe ser un DNI (8 dígitos), RUC (11) o carné de extranjería (9 a 12).');
            }
            $data['destinatario'] = $doc;
            $local = ['destinatario' => $doc, 'nombre' => trim((string) ($params['nombre'] ?? ''))];
        }

        try {
            $r = $this->api->startSelfManagement($this->instance(), $data);
        } catch (RuntimeException $e) {
            // Con el paquete en ruta Shalom no deja cambiar el destino: se hace
            // cuando llega a la oficina de destino. Su texto no lo dejaba claro.
            // Se ofrece pedir el aviso de llegada (requestWhenArrives): la
            // solicitud la hace el usuario, no se guarda sola.
            if ($tipo === 'cambio_destino' && preg_match('/no se encuentra en (el )?destino/iu', $e->getMessage())) {
                return ['wait' => true, 'message' => 'Shalom deja cambiar la oficina cuando el paquete llegue a '
                    . ($s->agency_office_name ?: 'su destino actual') . '. Ahora va en camino.'];
            }
            // Shalom Pro exige «validar la clave de seguridad» de la guía antes
            // de la autogestión (visto 2026-12-04, guía 106390842 en destino):
            // el intermediario ya le manda el código de la guía y aun así lo
            // rechaza. Se indica el camino que sí funciona: hacerlo en
            // pro.shalom.pe y traerlo con «Actualizar desde Shalom».
            if (preg_match('/clave de seguridad/iu', $e->getMessage())) {
                throw new RuntimeException('Shalom pide validar la clave de seguridad de la guía (código ' . $s->tracking_code
                    . ') y no acepta el cambio desde aquí. Hazlo en pro.shalom.pe → Envíos → Autogestión y luego pulsa '
                    . '«Actualizar desde Shalom» en este diálogo para que el pedido lo tome.');
            }
            throw $e;
        }
        if (empty($r['challengeId'])) {
            throw new RuntimeException('Shalom no envió el código: ' . ($r['message'] ?? $r['error'] ?? 'sin detalle'));
        }

        // Lo que hay que copiar al envío cuando se confirme. El challenge es de
        // Shalom; aquí solo se recuerda a qué envío y a qué cambio pertenece.
        Cache::put($this->cacheKey($r['challengeId']), ['shipment' => $s->id, 'tipo' => $tipo] + $local, now()->addMinutes(15));

        return ['challenge' => $r['challengeId'], 'canal' => $r['canal'] ?? 'sms', 'expira' => $r['expiresAt'] ?? null];
    }

    /** Segundo paso: el código recibido. Aplica en Shalom y copia al envío. */
    public function confirm(ShippingRequest $s, string $challenge, string $code): string
    {
        $pend = Cache::get($this->cacheKey($challenge));
        if (!$pend || (int) $pend['shipment'] !== (int) $s->id) {
            throw new RuntimeException('El código venció o no es de este envío. Vuelve a pedirlo.');
        }

        try {
            $r = $this->api->confirmSelfManagement($this->instance(), $challenge, strtoupper(trim($code)),
                ['guia' => $s->tracking_number, 'codigo' => $s->tracking_code]);
        } catch (RuntimeException $e) {
            if (preg_match('/clave de seguridad/iu', $e->getMessage())) {
                Cache::forget($this->cacheKey($challenge));
                throw new RuntimeException('El código era correcto, pero Shalom pide validar la clave de seguridad de la guía (código '
                    . $s->tracking_code . ') y no aplica el cambio desde el API. Hazlo en pro.shalom.pe → Envíos → Autogestión '
                    . 'y luego pulsa «Actualizar desde Shalom» aquí para que el pedido lo tome.');
            }
            throw $e;
        }
        if (isset($r['success']) && $r['success'] === false) {
            throw new RuntimeException('Shalom no aceptó el código: ' . ($r['message'] ?? $r['error'] ?? 'revísalo'));
        }
        Cache::forget($this->cacheKey($challenge));

        if ($pend['tipo'] === 'cambio_destino') {
            $office = ShalomAgency::find((int) $pend['destino']) ?: ShalomAgency::where('ter_id', (int) $pend['destino'])->first();
            $this->aplicarOficina($s, $office, (int) $pend['destino'], 'Oficina de destino cambiada en Shalom');
            $nueva = $this->adoptarGuiaNueva($s);

            return 'Listo: Shalom llevará el paquete a la oficina ' . ($office->name ?? $pend['destino']) . '.'
                . ($nueva ? " Nueva guía: {$nueva}." : '');
        }

        $antes = $s->pickup_person_dni;
        $s->forceFill(array_filter([
            'pickup_person_dni'  => $pend['destinatario'],
            'pickup_person_name' => $pend['nombre'] ?: null,
        ], fn ($v) => $v !== null))->save();
        ShippingAuditLog::log(ShippingAuditLog::ACTION_EDIT, $s->id, 'pickup_person_dni', $antes, $pend['destinatario'], 'Quien recoge cambiado en Shalom');

        return 'Listo: ahora puede recoger el paquete la persona con documento ' . $pend['destinatario'] . '.';
    }

    /** Copia al envío la oficina nueva y lo pone de nuevo «en tránsito». */
    private function aplicarOficina(ShippingRequest $s, ?ShalomAgency $office, int $terId, string $nota): void
    {
        $antes = $s->agency_office_name;
        $s->forceFill(array_filter([
            'agency_office_id'      => $terId ?: null,
            'agency_office_name'    => $office->name ?? null,
            'agency_office_address' => $office->address ?? null,
            'reference'             => $office->name ?? null,
            'destination_city'      => $office->zone ?? null,
        ], fn ($v) => $v !== null))->save();
        // Vuelve a viajar: el «llegó» de la oficina anterior ya no vale y
        // el aviso al cliente se manda cuando llegue a la nueva.
        $ce = $s->carrier_events ?? [];
        unset($ce['pending_destino'], $ce['pending_alerted'], $ce['notified_destino']);
        $ce['rerouted_at'] = now()->format('Y-m-d H:i');
        $s->forceFill(['carrier_events' => $ce, 'carrier_status' => 'transito'])->saveQuietly();
        ShippingAuditLog::log(ShippingAuditLog::ACTION_EDIT, $s->id, 'agency_office_id', $antes, $office->name ?? $terId, $nota);
    }

    /**
     * Trae al pedido los cambios hechos DIRECTAMENTE en pro.shalom.pe: cambio
     * de destino (oficina + guía nueva) y quién recoge. Para cuando Shalom no
     * acepta la autogestión desde el API («valida la clave de seguridad») y la
     * tienda la hace en la web de Shalom. Devuelve qué se tomó.
     */
    public function syncFromShalom(ShippingRequest $s): string
    {
        if (!$s->tracking_number) {
            throw new RuntimeException('Este envío no tiene guía de Shalom.');
        }
        $r = $this->api->selfManagementHistory($this->instance(), (string) $s->tracking_number);
        $hist = collect($r['data'] ?? [])->filter(fn ($x) => ($x['estado'] ?? '') !== 'Rechazada')->sortByDesc('fecha_autogestion');
        $hechos = [];

        $destino = $hist->first(fn ($x) => ($x['autogestion'] ?? '') === 'cambio_destino');
        if ($destino) {
            $nombre = trim((string) ($destino['destino']['nombre'] ?? ''));
            $office = $nombre !== '' ? ShalomAgency::whereRaw('UPPER(name) = ?', [mb_strtoupper($nombre)])->first() : null;
            if (!$office && $nombre !== '') {
                $office = ShalomAgency::where('name', 'like', $nombre . '%')
                    ->when(!empty($destino['destino']['provincia']), fn ($q) => $q->where('province', 'like', '%' . $destino['destino']['provincia'] . '%'))
                    ->first();
            }
            $distinta = $office ? ((int) $office->ter_id !== (int) $s->agency_office_id)
                                : (mb_strtoupper((string) $s->agency_office_name) !== mb_strtoupper($nombre));
            if ($distinta) {
                if ($office) {
                    $this->aplicarOficina($s, $office, (int) $office->ter_id, 'Oficina de destino tomada de pro.shalom.pe');
                } else {
                    $antes = $s->agency_office_name;
                    $s->forceFill(['agency_office_name' => $nombre, 'reference' => $nombre])->save();
                    ShippingAuditLog::log(ShippingAuditLog::ACTION_EDIT, $s->id, 'agency_office_name', $antes, $nombre, 'Oficina de destino tomada de pro.shalom.pe (sin ficha en el catálogo)');
                }
                $hechos[] = 'destino ahora ' . ($office->name ?? $nombre);
            }
            $nueva = $this->adoptarGuiaNueva($s);
            if ($nueva) {
                $hechos[] = 'guía nueva ' . $nueva;
            }
        }

        $contacto = $hist->first(fn ($x) => ($x['autogestion'] ?? '') === 'cambiar_contacto');
        if ($contacto) {
            $c = $contacto['contacto'] ?? $contacto['destinatario'] ?? [];
            $doc = preg_replace('/\D/', '', (string) ($c['documento'] ?? ''));
            if ($doc !== '' && $doc !== (string) $s->pickup_person_dni && $doc !== preg_replace('/\D/', '', (string) $s->dni)) {
                $antes = $s->pickup_person_dni;
                $s->forceFill(array_filter([
                    'pickup_person_dni'  => $doc,
                    'pickup_person_name' => trim((string) ($c['nombre'] ?? '')) ?: null,
                ], fn ($v) => $v !== null))->save();
                ShippingAuditLog::log(ShippingAuditLog::ACTION_EDIT, $s->id, 'pickup_person_dni', $antes, $doc, 'Quien recoge tomado de pro.shalom.pe');
                $hechos[] = 'recoge ' . (trim((string) ($c['nombre'] ?? '')) ?: $doc);
            }
        }

        if (!$hechos) {
            return 'Shalom no registra cambios nuevos sobre la guía ' . $s->tracking_number . '. Si acabas de hacerlo, espera un momento y vuelve a intentar.';
        }
        rescue(fn () => app(ShalomTracking::class)->refresh($s->fresh()), null, false);

        return 'Tomado de Shalom: ' . implode(', ', $hechos) . '.';
    }

    /**
     * Un cambio de destino CIERRA la guía original en Shalom (la marca
     * «entregada» a la hora del cambio) y el tramo nuevo viaja con OTRA guía.
     * Seguir mirando la vieja daba el paquete por entregado (alasitas,
     * 101957624 → 102043534, 2026-10-31). Se toma la guía nueva del historial
     * de autogestiones y la anterior queda guardada. Devuelve el número nuevo.
     */
    public function adoptarGuiaNueva(ShippingRequest $s): ?string
    {
        try {
            $r = $this->api->selfManagementHistory($this->instance(), (string) $s->tracking_number);
        } catch (\Throwable $e) {
            return null;
        }
        $cambio = collect($r['data'] ?? [])
            ->filter(fn ($x) => ($x['autogestion'] ?? '') === 'cambio_destino' && !empty($x['guia_nueva']['ose_nroguiacliente']))
            ->sortByDesc('fecha_autogestion')->first();
        if (!$cambio) {
            return null;
        }
        $nueva = (string) $cambio['guia_nueva']['ose_nroguiacliente'];
        $codigo = (string) ($cambio['guia_nueva']['ose_codigo'] ?? '');
        if ($nueva === (string) $s->tracking_number) {
            return null;
        }
        $ce = $s->carrier_events ?? [];
        $ce['guias_anteriores'] = array_values(array_merge($ce['guias_anteriores'] ?? [], [[
            'guia' => $s->tracking_number, 'codigo' => $s->tracking_code, 'ose_id' => $ce['ose_id'] ?? null,
            'hasta' => $cambio['guia_nueva']['ose_fhemision'] ?? now()->toDateTimeString(),
        ]]));
        $ce['ose_id'] = $cambio['ose_id_new'] ?? null;
        $ce['dest'] = $cambio['guia_nueva']['terminal'] ?? ($ce['dest'] ?? null);
        if (is_numeric($cambio['flete'] ?? null) && (float) $cambio['flete'] > 0) {
            $ce['reroute_flete'] = round((float) $cambio['flete'], 2);
        }
        unset($ce['events'], $ce['rerouted_at']);   // la guía nueva trae su propio recorrido
        $antes = $s->tracking_number;
        $s->forceFill([
            'tracking_number' => $nueva,
            'tracking_code'   => $codigo !== '' ? $codigo : $s->tracking_code,
            'carrier_status'  => 'registrado',
            'carrier_events'  => $ce,
        ])->saveQuietly();
        ShippingAuditLog::log(ShippingAuditLog::ACTION_EDIT, $s->id, 'tracking_number', $antes, $nueva,
            'Guía nueva de Shalom por el cambio de destino' . (isset($ce['reroute_flete']) ? ' (flete del reenvío S/ ' . number_format($ce['reroute_flete'], 2) . ')' : ''));
        rescue(fn () => app(ShalomTracking::class)->watch($s->fresh()), null, false);
        rescue(fn () => app(ShalomTracking::class)->refresh($s->fresh()), null, false);

        return $nueva;
    }

    private function assertManageable(ShippingRequest $s): void
    {
        if ($motivo = self::blocker($s)) {
            throw new RuntimeException($motivo);
        }
    }

    private function instance(): string
    {
        return (string) ShippingSetting::current()->shalom_instance_id;
    }

    private function cacheKey(string $challenge): string
    {
        return 'shalom_sm:' . $challenge;
    }
}
