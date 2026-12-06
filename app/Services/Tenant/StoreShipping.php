<?php

namespace App\Services\Tenant;

use App\Models\Tenant\Configuration;
use App\Models\Tenant\ShippingSetting;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * La política de envío de la tienda: UNA fuente para su tienda online, el
 * marketplace ebaemy.com y el catálogo de anuncios.
 *
 *  - quote():   cuánto cuesta y cuánto tarda el envío a un destino (checkout).
 *  - summary(): el resumen que se copia en cada listing del marketplace.
 *  - save():    valida, guarda, la marca como confirmada y la empuja al marketplace.
 *
 * Mientras la tienda no la confirma (`shipping_confirmed_at` NULL) no se
 * presenta como cierta en ningún sitio y no se puede publicar en el
 * marketplace: ver MarketplaceShippingGate.
 *
 * Lima = provincias 1501 (Lima Metropolitana) y 0701 (Callao) del ubigeo; el
 * resto del departamento de Lima (Huaral, Cañete…) es provincia.
 */
class StoreShipping
{
    public const LIMA_MODES     = ['free', 'fixed', 'quote'];
    public const PROVINCE_MODES = ['free', 'fixed', 'destination', 'quote'];
    public const MAX_AGENCIES   = 12;

    private ?ShippingSetting $settings = null;

    public function available(): bool
    {
        try {
            return Schema::connection('tenant')->hasColumn('shipping_settings', 'shipping_confirmed_at');
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function settings(): ShippingSetting
    {
        return $this->settings ??= (ShippingSetting::first() ?? new ShippingSetting());
    }

    public function isConfirmed(): bool
    {
        return $this->available() && $this->settings()->shipping_confirmed_at !== null;
    }

    public static function isLima(?string $ubigeo): bool
    {
        $u = preg_replace('/\D/', '', (string) $ubigeo);
        if (strlen($u) >= 4) {
            return in_array(substr($u, 0, 4), ['1501', '0701'], true);
        }

        return in_array($u, ['15', '07'], true);
    }

    /**
     * Envío a un destino. `cost` null = no se puede fijar ahora (a cotizar o
     * pago en destino): el checkout no lo suma y lo explica con `label`.
     *
     * @return array{type:string,mode:string,cost:?float,label:string,days_min:?int,days_max:?int,free_applied:bool}
     */
    public function quote(?string $ubigeo, bool $pickup = false, float $subtotal = 0.0): array
    {
        $st = $this->settings();

        if ($pickup && $st->pickup_enabled) {
            $h = $st->pickup_ready_hours;
            return ['type' => 'pickup', 'mode' => 'free', 'cost' => 0.0, 'label' => 'Recojo gratis',
                    'days_min' => 0, 'days_max' => $h ? (int) ceil($h / 24) : 0, 'free_applied' => false];
        }

        $lima = self::isLima($ubigeo);
        $mode = $lima ? (string) $st->lima_mode : (string) $st->province_mode;
        $cost = $lima ? $st->lima_cost : $st->province_cost;

        [$dmin, $dmax] = $lima
            ? [$st->lima_days_min, $st->lima_days_max]
            : [
                $st->province_handling_days !== null || $st->province_transit_min !== null
                    ? (int) $st->province_handling_days + (int) $st->province_transit_min : null,
                $st->province_handling_days !== null || $st->province_transit_max !== null
                    ? (int) $st->province_handling_days + (int) $st->province_transit_max : null,
            ];

        $out = ['type' => $lima ? 'lima' : 'province', 'mode' => $mode, 'cost' => null, 'label' => '',
                'days_min' => $dmin !== null ? (int) $dmin : null, 'days_max' => $dmax !== null ? (int) $dmax : null,
                'free_applied' => false];

        switch ($mode) {
            case 'free':
                $out['cost'] = 0.0;
                $out['label'] = 'Envío gratis';
                break;
            case 'fixed':
                $out['cost'] = round((float) $cost, 2);
                $out['label'] = 'Envío S/ ' . number_format($out['cost'], 2);
                break;
            case 'destination':
                // Lo que cobra la tienda es llevarlo a la agencia; el flete va aparte.
                $out['cost'] = $st->agency_charge;
                $out['label'] = 'Pago en destino a la agencia'
                    . ($st->agency_charge ? ' + S/ ' . number_format($st->agency_charge, 2) . ' de envío a agencia' : '');
                break;
            default: // quote
                $out['label'] = 'A cotizar' . ($cost ? ' desde S/ ' . number_format((float) $cost, 2) : '');
        }

        // Envío gratis por monto: solo sobre lo que cobra la tienda (no el flete en destino).
        $umbral = (float) (optional(Configuration::first())->ecommerce_free_shipping_threshold ?? 0);
        if ($umbral > 0 && $subtotal >= $umbral && in_array($mode, ['fixed', 'destination'], true) && $out['cost'] > 0) {
            $out['cost'] = 0.0;
            $out['free_applied'] = true;
            $out['label'] = $mode === 'destination' ? 'Envío a agencia gratis · flete en destino' : 'Envío gratis';
        }

        return $out;
    }

    /** Resumen para marketplace_listings.shipping; null si no está confirmada. */
    public function summary(): ?array
    {
        if (!$this->isConfirmed()) {
            return null;
        }

        return $this->buildSummary(
            $this->settings(),
            (float) (optional(Configuration::first())->ecommerce_free_shipping_threshold ?? 0)
        );
    }

    /**
     * Cómo lo vería el comprador con estos datos, SIN guardarlos: la vista
     * previa del formulario usa las mismas frases que el marketplace.
     */
    public function preview(array $d): array
    {
        $st = new ShippingSetting();
        $st->forceFill([
            'lima_mode' => $d['lima_mode'] ?? null, 'lima_cost' => $d['lima_cost'] ?? null,
            'lima_days_min' => $d['lima_days_min'] ?? null, 'lima_days_max' => $d['lima_days_max'] ?? null,
            'province_mode' => $d['province_mode'] ?? null, 'province_cost' => $d['province_cost'] ?? null,
            'province_handling_days' => $d['province_handling_days'] ?? null,
            'province_transit_min' => $d['province_transit_min'] ?? null,
            'province_transit_max' => $d['province_transit_max'] ?? null,
            'province_agencies' => $d['province_agencies'] ?? [],
            'pickup_enabled' => !empty($d['pickup_enabled']), 'pickup_district' => $d['pickup_district'] ?? null,
            'pickup_ready_hours' => $d['pickup_ready_hours'] ?? null,
            'agency_fee_mode' => $d['agency_fee_mode'] ?? null, 'agency_fee' => $d['agency_fee'] ?? null,
            'cutoff_time' => $d['cutoff_time'] ?? null,
        ] + (is_array($d['pay'] ?? null) ? $this->payAttributes($d['pay']) : []));
        $s = $this->buildSummary($st, (float) ($d['free_from'] ?? 0));

        return [
            'lines' => \App\Services\Marketplace\ShippingSummaryText::lines($s),
            'notes' => \App\Services\Marketplace\ShippingSummaryText::notes($s),
            'badge' => \App\Services\Marketplace\ShippingSummaryText::badge($s),
            'pay'   => \App\Services\Marketplace\PaymentSummaryText::short($s['pay'] ?? null),
        ];
    }

    private function buildSummary(ShippingSetting $st, float $umbral): array
    {

        $pair = fn ($a, $b) => ($a === null && $b === null) ? null : [(int) ($a ?? $b), (int) ($b ?? $a)];

        return [
            'v'    => 1,
            'lima' => $st->lima_mode ? [
                'mode' => $st->lima_mode,
                'cost' => $st->lima_cost !== null ? (float) $st->lima_cost : null,
                'days' => $pair($st->lima_days_min, $st->lima_days_max),
            ] : null,
            'province' => $st->province_mode ? [
                'mode'       => $st->province_mode,
                'cost'       => $st->province_cost !== null ? (float) $st->province_cost : null,
                'agency_fee' => $st->province_mode === 'destination' ? $st->agency_charge : null,
                'handling'   => $st->province_handling_days,
                'transit'    => $pair($st->province_transit_min, $st->province_transit_max),
                'agencies'   => array_values(array_filter((array) ($st->province_agencies ?? []))),
            ] : null,
            'pickup' => $st->pickup_enabled ? [
                'district' => $st->pickup_district,
                'hours'    => $st->pickup_ready_hours,
            ] : null,
            'free_from' => $umbral > 0 ? $umbral : null,
            'cutoff'    => $st->cutoff_hhmm,
            // Cambios y devoluciones (StoreReturnsPolicy): viaja en el mismo
            // resumen para que la ficha diga «Cambios hasta N días».
            'returns'   => $this->returnsSummary(),
            // «¿Cómo te pagan?»: en el marketplace nadie cobra, así que el
            // comprador necesita saber cómo pagarle a ESTA tienda
            // (PaymentSummaryText). null = la tienda no puso nada.
            'pay'       => $this->paySummary($st),
        ];
    }

    /** Medios de pago que acepta la tienda, o null si no marcó ninguno. */
    /**
     * ¿La tienda ya dijo cómo le pagan los compradores de ebaemy.com (Yape,
     * Plin, transferencia, efectivo o tarjeta)? Lo usa el aviso del Inicio:
     * a 2026-12-05 ninguna de las 10 tiendas lo había rellenado.
     */
    public function payConfigured(): bool
    {
        if (!$this->isConfirmed()) {
            return false;
        }
        return $this->paySummary($this->settings()) !== null;
    }

    private function paySummary(ShippingSetting $st): ?array
    {
        if (!$this->hasPayColumns()) {
            return null;
        }
        $tel = fn ($v) => $v ? preg_replace('/\D+/', '', (string) $v) : null;
        $p = array_filter([
            'yape'     => $tel($st->pay_yape_phone) ? ['phone' => $tel($st->pay_yape_phone), 'name' => $st->pay_yape_name ?: null] : null,
            'plin'     => $tel($st->pay_plin_phone) ? ['phone' => $tel($st->pay_plin_phone), 'name' => $st->pay_plin_name ?: null] : null,
            'transfer' => trim((string) $st->pay_transfer) ?: null,
            'cash'     => $st->pay_cash ? true : null,
            'card'     => $st->pay_card ? true : null,
            'notes'    => trim((string) $st->pay_notes) ?: null,
        ]);
        unset($p['notes']);
        if (!$p) {
            return null;
        }
        if (trim((string) $st->pay_notes) !== '') {
            $p['notes'] = trim((string) $st->pay_notes);
        }

        return $p;
    }

    private function hasPayColumns(): bool
    {
        static $tiene = null;
        if ($tiene === null) {
            try {
                $tiene = \Illuminate\Support\Facades\Schema::connection('tenant')->hasColumn('shipping_settings', 'pay_yape_phone');
            } catch (\Throwable $e) {
                $tiene = false;
            }
        }

        return $tiene;
    }

    /**
     * Datos de pago para el formulario. Si la tienda aún no escribió nada y
     * ya tiene Yape configurado en Pagos → Configuración (módulo Payment),
     * se proponen esos datos: el número es el mismo.
     */
    private function payFormData(ShippingSetting $st): array
    {
        $d = [
            'pay_yape_phone' => $st->pay_yape_phone,
            'pay_yape_name'  => $st->pay_yape_name,
            'pay_plin_phone' => $st->pay_plin_phone,
            'pay_plin_name'  => $st->pay_plin_name,
            'pay_transfer'   => $st->pay_transfer,
            'pay_cash'       => (bool) $st->pay_cash,
            'pay_card'       => (bool) $st->pay_card,
            'pay_notes'      => $st->pay_notes,
            'pay_suggested'  => false,
        ];
        if (!$this->hasPayColumns()) {
            return $d;
        }
        if (empty($d['pay_yape_phone']) && empty($d['pay_plin_phone']) && empty($d['pay_transfer']) && !$d['pay_cash'] && !$d['pay_card']) {
            try {
                $pc = \Modules\Payment\Models\PaymentConfiguration::first();
                if ($pc && $pc->enabled_yape && $pc->telephone_yape) {
                    $d['pay_yape_phone'] = $pc->telephone_yape;
                    $d['pay_yape_name']  = $pc->name_yape;
                    $d['pay_suggested']  = true;
                }
            } catch (\Throwable $e) {
                // Sin módulo de pagos: no se propone nada.
            }
        }

        return $d;
    }

    private function returnsSummary(): ?array
    {
        try {
            return app(StoreReturnsPolicy::class)->summary();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Guarda la cuenta Shalom Pro de la tienda y, si el plan de ebaemy ya
     * incluye instancias, la conecta (crea la instancia y hace login).
     * Con el plan Básico solo guarda: la conexión queda para cuando se active.
     *
     * @return array{saved:bool, connected:bool, message:string}
     */
    public function saveShalomAccount(?string $user, ?string $password, ?string $clave = null, bool $soloClave = false, ?string $alterna = null): array
    {
        $st = $this->settings();
        $schema = \Illuminate\Support\Facades\Schema::connection('tenant');
        if (!$schema->hasColumn('shipping_settings', 'shalom_pro_user')) {
            return ['saved' => false, 'connected' => false, 'message' => 'Falta actualizar la base de datos de la tienda.'];
        }

        // La clave fija se guarda sola, sin tocar la cuenta ni reconectar.
        if ($schema->hasColumn('shipping_settings', 'shalom_default_clave')) {
            $st->shalom_default_clave = preg_match('/^\d{4}$/', (string) $clave) ? $clave : null;
        }
        if ($schema->hasColumn('shipping_settings', 'shalom_alt_clave')) {
            $alt = preg_match('/^\d{4}$/', (string) $alterna) ? $alterna : null;
            if ($alt && $alt === $st->shalom_default_clave) {
                return ['saved' => false, 'connected' => !empty($st->shalom_instance_id), 'message' => 'La clave alterna tiene que ser distinta de la fija.'];
            }
            $st->shalom_alt_clave = $st->shalom_default_clave ? $alt : null;
        }
        if ($soloClave) {
            $st->save();

            return ['saved' => true, 'connected' => !empty($st->shalom_instance_id), 'message' => !$st->shalom_default_clave
                ? 'Sin clave fija: cada guía tendrá su propia clave.'
                : ($st->shalom_alt_clave ?? null
                    ? "Claves guardadas: {$st->shalom_default_clave} y {$st->shalom_alt_clave} se turnan, una por día."
                    : "Clave {$st->shalom_default_clave} guardada. El día después de usarla, el sistema pondrá otra sola.")];
        }

        $st->shalom_pro_user = $user ?: null;
        if ($password !== null && $password !== '') {
            $st->shalom_pro_password = $password;
        }
        if (!$user) {                        // quitar la cuenta = desconectar
            if ($st->shalom_instance_id) {
                try {
                    app(\App\Services\System\ShalomApi::class)->deleteInstance($st->shalom_instance_id);
                } catch (\Throwable $e) {
                }
            }
            $st->shalom_pro_password = null;
            $st->shalom_instance_id = null;
            $st->shalom_instance_connected_at = null;
        }
        $st->save();

        if (!$user || !\App\Services\System\ShalomPlan::allowsInstances()) {
            return ['saved' => true, 'connected' => false, 'message' => $user
                ? 'Cuenta de Shalom Pro guardada. Se conectará cuando ebaemy active la creación de guías.'
                : 'Cuenta de Shalom Pro quitada.'];
        }

        if (empty($st->getRawOriginal('shalom_pro_password'))) {
            return ['saved' => true, 'connected' => false, 'message' => 'Falta la contraseña de Shalom Pro.'];
        }

        $api = app(\App\Services\System\ShalomApi::class);
        try {
            if (!$st->shalom_instance_id) {
                $host = optional(app(\Hyn\Tenancy\Environment::class)->hostname())->fqdn ?: 'tienda';
                $st->shalom_instance_id = $api->createInstance($host);
                $st->save();
            }
            $r = $api->loginInstance($st->shalom_instance_id, $st->shalom_pro_user, $st->shalom_pro_password);
            if (empty($r['success'])) {
                return ['saved' => true, 'connected' => false, 'message' => 'Shalom Pro no aceptó el usuario o la contraseña.'];
            }
            $st->shalom_instance_connected_at = now();
            $st->save();
        } catch (\Throwable $e) {
            return ['saved' => true, 'connected' => false, 'message' => 'Guardada, pero no se pudo conectar: ' . $e->getMessage()];
        }

        return ['saved' => true, 'connected' => true, 'message' => 'Cuenta de Shalom Pro conectada.'];
    }

    /** La oficina de Shalom (catálogo del sistema) para mostrarla en el panel. */
    public function shalomOffice($terId): ?array
    {
        if (!$terId) {
            return null;
        }
        try {
            $a = \App\Models\System\ShalomAgency::find((int) $terId);
        } catch (\Throwable $e) {
            return null;
        }

        return $a ? ['id' => $a->ter_id, 'name' => $a->name, 'place' => trim($a->province . ', ' . $a->department, ', '), 'address' => $a->address] : null;
    }

    /** Datos para el formulario: lo guardado, o una propuesta a partir de lo que ya hay. */
    public function formData(): array
    {
        $st = $this->settings();
        $confirmed = $this->isConfirmed();

        return [
            'confirmed'          => $confirmed,
            'confirmed_at'       => optional($st->shipping_confirmed_at)->format('Y-m-d H:i'),
            'lima_mode'          => $st->lima_mode ?: 'fixed',
            'lima_cost'          => $st->lima_cost !== null ? (float) $st->lima_cost : null,
            'lima_days_min'      => $st->lima_days_min ?? 1,
            'lima_days_max'      => $st->lima_days_max ?? 2,
            'province_mode'      => $st->province_mode ?: 'destination',
            'province_cost'      => $st->province_cost !== null ? (float) $st->province_cost : null,
            'province_handling_days' => $st->province_handling_days ?? 1,
            'province_transit_min'   => $st->province_transit_min ?? 2,
            'province_transit_max'   => $st->province_transit_max ?? 5,
            'province_agencies'  => $st->province_agencies ?: ['Shalom'],
            'agency_fee_mode'    => $st->fee_mode,
            'agency_fee'         => $st->agency_fee !== null ? (float) $st->agency_fee : null,
            'pickup_enabled'     => (bool) $st->pickup_enabled,
            'pickup_district'    => $st->pickup_district,
            'pickup_ready_hours' => $st->pickup_ready_hours ?? 24,
            'free_from'          => (float) (optional(Configuration::first())->ecommerce_free_shipping_threshold ?? 0) ?: null,
            'cutoff_time'        => $st->cutoff_hhmm,
            'pay'                => $this->payFormData($st),
            'agencies_catalog'   => \App\Models\Tenant\ShippingRequest::AGENCIES,
            // Oficina de Shalom de origen: con ella se cotiza el viaje real.
            'shalom_origin_id'   => $st->shalom_origin_id ? (int) $st->shalom_origin_id : null,
            'shalom_origin'      => $this->shalomOffice($st->shalom_origin_id),
            'shalom_air_enabled' => $st->shalom_air_enabled === null ? true : (bool) $st->shalom_air_enabled,
            'shalom_package'     => ShalomPackage::normalize($st->shalom_package ?? null),
            // Cuenta Shalom Pro de la tienda (la contraseña nunca viaja).
            'shalom_pro'         => [
                'user'         => $st->shalom_pro_user,
                'has_password' => !empty($st->getRawOriginal('shalom_pro_password')),
                'connected'    => !empty($st->shalom_instance_id),
                'connected_at' => optional($st->shalom_instance_connected_at)->format('d/m/Y H:i'),
                'plan_allows'  => \App\Services\System\ShalomPlan::allowsInstances(),
                'clave'        => $st->shalom_default_clave,
                'clave_alterna'=> $st->shalom_alt_clave ?? null,
                // La que llevarán las guías que se creen hoy.
                'clave_hoy'    => $st->shalom_default_clave ? \App\Services\Tenant\ShalomGuide::claveDelDia($st) : null,
            ],
        ];
    }

    public static function rules(): array
    {
        return [
            'lima_mode'      => ['required', Rule::in(self::LIMA_MODES)],
            'lima_cost'      => ['nullable', 'numeric', 'min:0', 'max:9999', 'required_if:lima_mode,fixed'],
            'lima_days_min'  => ['required', 'integer', 'min:0', 'max:30'],
            'lima_days_max'  => ['required', 'integer', 'min:0', 'max:30', 'gte:lima_days_min'],
            'province_mode'  => ['required', Rule::in(self::PROVINCE_MODES)],
            'province_cost'  => ['nullable', 'numeric', 'min:0', 'max:9999', 'required_if:province_mode,fixed'],
            'province_handling_days' => ['required', 'integer', 'min:0', 'max:15'],
            'province_transit_min'   => ['required', 'integer', 'min:0', 'max:30'],
            'province_transit_max'   => ['required', 'integer', 'min:0', 'max:30', 'gte:province_transit_min'],
            // El mismo tope que el selector (`MAX_AGENCIES` en el formulario).
            // Estaba en 6 sin que el selector lo supiera: elegir 7 agencias
            // devolvia 422 y el vendedor veia «No se pudo guardar».
            'province_agencies'      => ['nullable', 'array', 'max:' . self::MAX_AGENCIES],
            'province_agencies.*'    => ['string', 'max:60'],
            'agency_fee_mode'        => ['nullable', Rule::in(array_keys(ShippingSetting::FEE_MODES))],
            'agency_fee'             => ['nullable', 'numeric', 'min:0', 'max:999', 'required_if:agency_fee_mode,amount'],
            'pickup_enabled'         => ['boolean'],
            'pickup_district'        => ['nullable', 'string', 'max:120', 'required_if:pickup_enabled,true'],
            'pickup_ready_hours'     => ['nullable', 'integer', 'min:1', 'max:720'],
            'free_from'              => ['nullable', 'numeric', 'min:0', 'max:99999'],
            'cutoff_time'            => ['nullable', 'date_format:H:i'],
            'shalom_origin_id'       => ['nullable', 'integer', 'min:1'],
            'shalom_air_enabled'     => ['nullable', 'boolean'],
            'shalom_package'         => ['nullable', 'array'],
            'shalom_package.type'    => ['nullable', 'in:size,bulto'],
            // Cada clave se declara: `validated()` descarta las que no tienen
            // regla, y sin `size` ni medidas el paquete típico se guardaba
            // vacío sin avisar (hasta 2026-10-30 ninguna tienda lo tenía).
            'shalom_package.size'    => ['nullable', 'in:' . implode(',', array_keys(ShalomPackage::SIZES))],
            'shalom_package.length'  => ['nullable', 'numeric', 'min:0', 'max:300'],
            'shalom_package.width'   => ['nullable', 'numeric', 'min:0', 'max:300'],
            'shalom_package.height'  => ['nullable', 'numeric', 'min:0', 'max:300'],
            'shalom_package.weight'  => ['nullable', 'numeric', 'min:0', 'max:500'],
            // «¿Cómo te pagan?» (todo opcional).
            'pay'                => ['nullable', 'array'],
            'pay.pay_yape_phone' => ['nullable', 'string', 'max:20', 'regex:/^[\d\s+\-]{6,20}$/'],
            'pay.pay_yape_name'  => ['nullable', 'string', 'max:80'],
            'pay.pay_plin_phone' => ['nullable', 'string', 'max:20', 'regex:/^[\d\s+\-]{6,20}$/'],
            'pay.pay_plin_name'  => ['nullable', 'string', 'max:80'],
            'pay.pay_transfer'   => ['nullable', 'string', 'max:300'],
            'pay.pay_cash'       => ['nullable', 'boolean'],
            'pay.pay_card'       => ['nullable', 'boolean'],
            'pay.pay_notes'      => ['nullable', 'string', 'max:200'],
        ];
    }

    /** Las columnas de pago, limpias, a partir de lo que mandó el formulario. */
    private function payAttributes(array $pay): array
    {
        $txt = fn ($v, int $max) => ($v = trim((string) ($v ?? ''))) !== '' ? mb_substr($v, 0, $max) : null;

        return [
            'pay_yape_phone' => $txt($pay['pay_yape_phone'] ?? null, 20),
            'pay_yape_name'  => $txt($pay['pay_yape_name'] ?? null, 80),
            'pay_plin_phone' => $txt($pay['pay_plin_phone'] ?? null, 20),
            'pay_plin_name'  => $txt($pay['pay_plin_name'] ?? null, 80),
            'pay_transfer'   => $txt($pay['pay_transfer'] ?? null, 300),
            'pay_cash'       => !empty($pay['pay_cash']),
            'pay_card'       => !empty($pay['pay_card']),
            'pay_notes'      => $txt($pay['pay_notes'] ?? null, 200),
        ];
    }

    /** Guarda y confirma la política; la empuja a los listings del marketplace. */
    public function save(array $d): void
    {
        $st = $this->settings();
        $st->fill([
            'lima_mode'              => $d['lima_mode'],
            'lima_cost'              => $d['lima_mode'] === 'free' ? null : ($d['lima_cost'] ?? null),
            'lima_days_min'          => $d['lima_days_min'],
            'lima_days_max'          => $d['lima_days_max'],
            'province_mode'          => $d['province_mode'],
            'province_cost'          => in_array($d['province_mode'], ['free', 'destination'], true) ? null : ($d['province_cost'] ?? null),
            'province_handling_days' => $d['province_handling_days'],
            'province_transit_min'   => $d['province_transit_min'],
            'province_transit_max'   => $d['province_transit_max'],
            'province_agencies'      => array_values(array_unique(array_filter($d['province_agencies'] ?? []))),
            'pickup_enabled'         => (bool) ($d['pickup_enabled'] ?? false),
            'pickup_district'        => !empty($d['pickup_enabled']) ? ($d['pickup_district'] ?? null) : null,
            'pickup_ready_hours'     => !empty($d['pickup_enabled']) ? ($d['pickup_ready_hours'] ?? null) : null,
            'cutoff_time'            => $d['cutoff_time'] ?? null,
            'shipping_confirmed_at'  => now(),
        ]);
        // Hasta que la migración pase por todas las tiendas, la columna puede
        // no existir: no se escribe y el resto de la política se guarda igual.
        if (array_key_exists('shalom_origin_id', $d)
            && \Illuminate\Support\Facades\Schema::connection('tenant')->hasColumn('shipping_settings', 'shalom_origin_id')) {
            $st->shalom_origin_id = $d['shalom_origin_id'] ?: null;
        }
        if (array_key_exists('shalom_package', $d)
            && \Illuminate\Support\Facades\Schema::connection('tenant')->hasColumn('shipping_settings', 'shalom_package')) {
            $st->shalom_package = ShalomPackage::normalize($d['shalom_package']);
        }
        if (array_key_exists('shalom_air_enabled', $d)
            && \Illuminate\Support\Facades\Schema::connection('tenant')->hasColumn('shipping_settings', 'shalom_air_enabled')) {
            $st->shalom_air_enabled = (bool) $d['shalom_air_enabled'];
        }
        if (array_key_exists('pay', $d) && is_array($d['pay']) && $this->hasPayColumns()) {
            $st->fill($this->payAttributes($d['pay']));
        }
        // La tarifa «llevarlo a la agencia» es la misma que usa el módulo de Envíos.
        if (!empty($d['agency_fee_mode'])) {
            $st->agency_fee_mode = $d['agency_fee_mode'];
            $st->agency_fee = $d['agency_fee_mode'] === ShippingSetting::FEE_AMOUNT ? ($d['agency_fee'] ?? 0) : null;
        }
        $st->save();

        $conf = Configuration::first();
        if ($conf && array_key_exists('free_from', $d)) {
            $conf->ecommerce_free_shipping_threshold = $d['free_from'] ?: null;
            $conf->save();
        }

        $this->pushToMarketplace();
    }

    /** Copia el resumen en todos los listings de esta tienda (best-effort). */
    public function pushToMarketplace(): int
    {
        try {
            $hostname = app(\Hyn\Tenancy\Contracts\CurrentHostname::class);
            if (!$hostname) {
                return 0;
            }

            return app(\App\Services\System\MarketplaceListingSyncService::class)
                ->refreshShipping((int) $hostname->id, $this->summary());
        } catch (\Throwable $e) {
            Log::warning('[StoreShipping] no se pudo empujar el envío al marketplace', ['error' => $e->getMessage()]);

            return 0;
        }
    }
}
