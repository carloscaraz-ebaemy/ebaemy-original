<?php

namespace App\Services\System;

use App\Services\Marketplace\ShoppingAssistantLog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Inventario de los servicios externos de la plataforma: qué está activo,
 * para qué se usa, cuánto se consume y cuánto se paga al mes.
 *
 * Cada servicio del catálogo sabe detectar su propio estado leyendo la
 * configuración real (nunca muestra claves). Lo que no se puede detectar —el
 * costo, el día de cobro— lo anota el SuperAdmin y se guarda en
 * `platform_services` (conexión system).
 *
 * Estados: activo · configurado (hay clave, sin comprobar) · sin_configurar
 * · manual (no se puede detectar desde ebaemy) · error.
 */
class PlatformServices
{
    public const CATEGORIES = [
        'infra'     => 'Infraestructura',
        'ia'        => 'Inteligencia artificial',
        'envios'    => 'Envíos y mapas',
        'mensajes'  => 'Mensajería y correo',
        'datos'     => 'Datos y herramientas',
        'marketing' => 'Publicidad y analítica',
        'otros'     => 'Otros',
    ];

    public const BILLING = [
        'mensual'  => 'Mensual fijo',
        'anual'    => 'Anual',
        'por_uso'  => 'Por uso',
        'campanas' => 'Gasto en campañas',
        'gratis'   => 'Gratis',
        'ingreso'  => 'Ingreso',
    ];

    private const TABLE = 'platform_services';

    public static function available(): bool
    {
        try {
            return Schema::connection('system')->hasTable(self::TABLE);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Definición fija de cada servicio que ebaemy usa. `cost` es el valor por
     * defecto hasta que el SuperAdmin anote el suyo.
     */
    private static function catalog(): array
    {
        $shalomPlan = ShalomPlan::current();
        $shalomPrecio = ['basico' => 29, 'pro' => 59, 'business' => 69][$shalomPlan] ?? null;

        return [
            'servidor' => [
                'name' => 'Servidor (VPS)', 'provider' => 'Proveedor del VPS (OpenStack)', 'category' => 'infra',
                'purpose' => 'Aloja ebaemy, las tiendas, el marketplace, la base de datos y WhatsApp por QR.',
                'billing' => 'mensual',
            ],
            'dominio' => [
                'name' => 'Dominio ebaemy.com', 'provider' => 'Registrador del dominio', 'category' => 'infra',
                'purpose' => 'El dominio principal y los subdominios de cada tienda.',
                'billing' => 'anual',
            ],
            'ssl' => [
                'name' => 'Certificados SSL', 'provider' => "Let's Encrypt", 'category' => 'infra',
                'purpose' => 'El candado HTTPS de ebaemy.com y de todas las tiendas. Se renueva solo.',
                'billing' => 'gratis', 'billing_url' => null,
            ],
            'anthropic' => [
                'name' => 'Claude (API de Anthropic)', 'provider' => 'Anthropic', 'category' => 'ia',
                'purpose' => 'Asistente de compras del marketplace y borradores de descripción de productos.',
                'billing' => 'por_uso', 'billing_url' => 'https://console.anthropic.com/settings/billing',
            ],
            'agente_codigo' => [
                'name' => 'Agente de desarrollo (Claude Code)', 'provider' => 'Anthropic', 'category' => 'ia',
                'purpose' => 'La IA que programa, despliega y audita ebaemy. Suscripción aparte de la API.',
                'billing' => 'mensual', 'billing_url' => 'https://claude.ai/settings/billing',
            ],
            'shalom' => [
                'name' => 'Shalom API', 'provider' => 'shalom-api.lat', 'category' => 'envios',
                'purpose' => 'Oficinas, cotización, guías y rastreo de Shalom para las tiendas.',
                'billing' => 'mensual', 'cost' => $shalomPrecio, 'currency' => 'PEN',
                'billing_url' => 'https://shalom-api.lat',
            ],
            'google_maps' => [
                'name' => 'Google Maps Platform', 'provider' => 'Google Cloud', 'category' => 'envios',
                'purpose' => 'Autocompletar direcciones en el checkout del marketplace, pedidos y envíos.',
                'billing' => 'por_uso', 'billing_url' => 'https://console.cloud.google.com/google/maps-apis/metrics',
            ],
            'whatsapp_qr' => [
                'name' => 'WhatsApp por QR (Evolution API)', 'provider' => 'Instalado en el propio servidor', 'category' => 'mensajes',
                'purpose' => 'Avisos de pedidos, campañas y mensajes de la plataforma desde un número escaneado.',
                'billing' => 'gratis',
            ],
            'correo' => [
                'name' => 'Correo de la plataforma', 'provider' => 'Google (SMTP de Gmail / Workspace)', 'category' => 'mensajes',
                'purpose' => 'Correos de pedidos, confirmaciones y avisos a tiendas y compradores.',
                'billing' => 'mensual', 'billing_url' => 'https://admin.google.com/ac/billing',
            ],
            'apiperu' => [
                'name' => 'APIPeru (DNI y RUC)', 'provider' => 'apiperu.dev', 'category' => 'datos',
                'purpose' => 'Completar nombre y dirección al escribir un DNI o RUC en ventas y clientes.',
                'billing' => 'mensual', 'billing_url' => 'https://apiperu.dev',
            ],
            'photoroom' => [
                'name' => 'Photoroom (quitar fondo)', 'provider' => 'Photoroom', 'category' => 'datos',
                'purpose' => 'Botón «Quitar fondo» en las fotos de productos de las tiendas.',
                'billing' => 'por_uso', 'billing_url' => 'https://app.photoroom.com/api-dashboard',
            ],
            'meta_ads' => [
                'name' => 'Meta Ads (píxel y API de conversiones)', 'provider' => 'Meta', 'category' => 'marketing',
                'purpose' => 'Medir y optimizar los anuncios de Facebook e Instagram. La herramienta es gratis; se paga la campaña.',
                'billing' => 'campanas', 'billing_url' => 'https://business.facebook.com/billing_hub',
            ],
            'tiktok_ads' => [
                'name' => 'TikTok Ads (píxel y Events API)', 'provider' => 'TikTok', 'category' => 'marketing',
                'purpose' => 'Medir y optimizar los anuncios de TikTok. La herramienta es gratis; se paga la campaña.',
                'billing' => 'campanas', 'billing_url' => 'https://ads.tiktok.com',
            ],
            'ga4' => [
                'name' => 'Google Analytics 4', 'provider' => 'Google', 'category' => 'marketing',
                'purpose' => 'Visitas y conversiones del marketplace.',
                'billing' => 'gratis', 'billing_url' => 'https://analytics.google.com',
            ],
            'adsense' => [
                'name' => 'Google AdSense', 'provider' => 'Google', 'category' => 'marketing',
                'purpose' => 'Anuncios de Google en el marketplace. Genera ingresos, no costos.',
                'billing' => 'ingreso', 'billing_url' => 'https://adsense.google.com',
            ],
        ];
    }

    /** Todos los servicios, ya con estado, consumo y lo anotado por el SuperAdmin. */
    public static function all(): array
    {
        $saved = self::available()
            ? DB::connection('system')->table(self::TABLE)->get()
            : collect();
        $byKey = $saved->whereNotNull('key')->keyBy('key');

        $out = [];
        foreach (self::catalog() as $key => $def) {
            $row = $byKey->get($key);
            $det = self::safeDetect($key);
            $out[] = [
                'id'          => $row->id ?? null,
                'key'         => $key,
                'custom'      => false,
                'name'        => $def['name'],
                'provider'    => $def['provider'],
                'category'    => $def['category'],
                'purpose'     => $def['purpose'],
                'billing'     => $row->billing ?? $def['billing'],
                'cost'        => $row && $row->cost_amount !== null ? (float) $row->cost_amount : ($def['cost'] ?? null),
                'cost_is_default' => !($row && $row->cost_amount !== null) && isset($def['cost']),
                'currency'    => $row->currency ?? ($def['currency'] ?? 'USD'),
                'renewal_day' => $row->renewal_day ?? null,
                'billing_url' => $row->billing_url ?? ($def['billing_url'] ?? null),
                'notes'       => $row->notes ?? null,
            ] + $det;
        }

        foreach ($saved->where('is_custom', 1) as $row) {
            $out[] = [
                'id' => $row->id, 'key' => null, 'custom' => true,
                'name' => $row->name, 'provider' => $row->provider,
                'category' => array_key_exists($row->category, self::CATEGORIES) ? $row->category : 'otros',
                'purpose' => $row->purpose, 'billing' => $row->billing ?? 'mensual',
                'cost' => $row->cost_amount !== null ? (float) $row->cost_amount : null, 'cost_is_default' => false,
                'currency' => $row->currency ?? 'USD', 'renewal_day' => $row->renewal_day,
                'billing_url' => $row->billing_url, 'notes' => $row->notes,
                'status' => 'manual', 'status_label' => 'Agregado a mano', 'metrics' => [], 'estimate' => null,
            ];
        }

        return $out;
    }

    /**
     * Totales del mes por moneda. Lo anual cuenta 1/12; «por uso» cuenta lo
     * anotado o, si no hay nada anotado, la estimación medida (Claude).
     * Gratis, campañas sin monto e ingresos no suman al costo.
     */
    public static function totals(array $services): array
    {
        $fixed = []; $variable = []; $income = [];
        foreach ($services as $s) {
            if ($s['status'] === 'sin_configurar' && !$s['custom']) continue;
            $cur = $s['currency'];
            $amount = $s['cost'];

            switch ($s['billing']) {
                case 'mensual':
                    if ($amount) $fixed[$cur] = ($fixed[$cur] ?? 0) + $amount;
                    break;
                case 'anual':
                    if ($amount) $fixed[$cur] = ($fixed[$cur] ?? 0) + $amount / 12;
                    break;
                case 'por_uso':
                case 'campanas':
                    if ($amount) {
                        $variable[$cur] = ($variable[$cur] ?? 0) + $amount;
                    } elseif (!empty($s['estimate'])) {
                        $variable['USD'] = ($variable['USD'] ?? 0) + $s['estimate'];
                    }
                    break;
                case 'ingreso':
                    if ($amount) $income[$cur] = ($income[$cur] ?? 0) + $amount;
                    break;
            }
        }

        return compact('fixed', 'variable', 'income');
    }

    public static function save(?string $key, ?int $id, array $data): void
    {
        $data['updated_at'] = now();
        $t = DB::connection('system')->table(self::TABLE);

        if ($key !== null) {
            if (!array_key_exists($key, self::catalog())) {
                abort(404);
            }
            $exists = (clone $t)->where('key', $key)->exists();
            $exists
                ? (clone $t)->where('key', $key)->update($data)
                : (clone $t)->insert($data + ['key' => $key, 'is_custom' => 0, 'created_at' => now()]);
            return;
        }

        if ($id) {
            (clone $t)->where('id', $id)->where('is_custom', 1)->update($data);
        } else {
            (clone $t)->insert($data + ['is_custom' => 1, 'created_at' => now()]);
        }
    }

    public static function deleteCustom(int $id): void
    {
        DB::connection('system')->table(self::TABLE)->where('id', $id)->where('is_custom', 1)->delete();
    }

    // ───────────────────────── detección ─────────────────────────

    private static function safeDetect(string $key): array
    {
        try {
            $d = self::detect($key);
        } catch (\Throwable $e) {
            $d = ['status' => 'error', 'metrics' => [['No se pudo comprobar', mb_substr($e->getMessage(), 0, 120)]]];
        }

        $labels = [
            'activo' => 'Activo', 'configurado' => 'Configurado', 'sin_configurar' => 'Sin configurar',
            'manual' => 'Sin detección automática', 'error' => 'Con error',
        ];

        return [
            'status'       => $d['status'],
            'status_label' => $d['label'] ?? $labels[$d['status']] ?? $d['status'],
            'metrics'      => $d['metrics'] ?? [],
            'estimate'     => $d['estimate'] ?? null,
        ];
    }

    private static function detect(string $key): array
    {
        $c = \App\Models\System\Configuration::firstCached();

        switch ($key) {
            case 'servidor':
                $total = @disk_total_space('/'); $free = @disk_free_space('/');
                $m = [];
                if ($total) $m[] = ['Disco', round(($total - $free) / 1073741824) . ' de ' . round($total / 1073741824) . ' GB usados'];
                if (is_readable('/proc/meminfo') && preg_match('/MemTotal:\s+(\d+)/', (string) @file_get_contents('/proc/meminfo'), $mm)) {
                    $m[] = ['Memoria', round($mm[1] / 1048576, 1) . ' GB'];
                }
                return ['status' => 'activo', 'metrics' => $m];

            case 'dominio':
                return ['status' => 'activo', 'metrics' => [['Tiendas con subdominio', (string) self::countTenants()]]];

            case 'ssl':
                $exp = self::certExpiry('ebaemy.com');
                if (!$exp) return ['status' => 'manual', 'metrics' => []];
                $dias = (int) now()->diffInDays($exp, false);
                return [
                    'status'  => $dias > 10 ? 'activo' : 'error',
                    'label'   => $dias > 10 ? 'Vigente' : 'Por vencer',
                    'metrics' => [['Vence', $exp->format('d/m/Y') . " (en $dias días)"]],
                ];

            case 'anthropic':
                if (!config('services.anthropic.key')) return ['status' => 'sin_configurar'];
                [$in, $out, $cache, $turnos] = self::assistantTokensThisMonth();
                $dr = ShoppingAssistantLog::monthlyUsage('drafter');
                $usd = ShoppingAssistantLog::costUsd($in + $dr['in'], $out + $dr['out'], $cache);
                $asistente = (bool) config('services.anthropic.assistant_enabled', false);
                return [
                    'status'   => 'activo',
                    'estimate' => round($usd, 2),
                    'metrics'  => [
                        ['Modelo', (string) config('services.anthropic.assistant_model')],
                        ['Asistente de compras', ($asistente ? 'encendido · ' : 'apagado · ') . $turnos . ' respuestas este mes'],
                        ['Borradores de descripción', $dr['calls'] . ' este mes'],
                        ['Tokens del mes', number_format($in + $dr['in']) . ' de entrada · ' . number_format($out + $dr['out']) . ' de salida'],
                        ['Costo estimado del mes', 'US$ ' . number_format($usd, 2)],
                    ],
                ];

            case 'agente_codigo':
                return ['status' => 'manual', 'metrics' => []];

            case 'shalom':
                $api = app(ShalomApi::class);
                if (!$api->isConfigured()) return ['status' => 'sin_configurar'];
                $m = [['Plan', ShalomPlan::PLANS[ShalomPlan::current()]['label'] ?? ShalomPlan::current()]];
                // /validate no consume cuota; aun así se cachea una hora.
                try {
                    $v = Cache::remember('platform-services:shalom-validate', 3600, fn () => $api->validate());
                } catch (\Throwable $e) {
                    $v = [];
                    $m[] = ['Consultas del plan', 'Shalom no respondió ahora'];
                }
                // En Business `limit` y `remaining` llegan null: no hay tope.
                if (array_key_exists('currentUsage', $v) && ($v['limit'] ?? null) === null) {
                    $m[] = ['Consultas usadas', number_format((int) $v['currentUsage']) . ' · sin límite en este plan'];
                } elseif (isset($v['limit'])) {
                    $m[] = ['Consultas del plan', number_format((int) ($v['currentUsage'] ?? 0)) . ' usadas de ' . number_format((int) $v['limit']) . ' · quedan ' . number_format((int) ($v['remaining'] ?? 0))];
                }
                if (Schema::connection('system')->hasTable('shalom_guides')) {
                    $m[] = ['Guías creadas este mes', (string) DB::connection('system')->table('shalom_guides')->where('created_at', '>=', now()->startOfMonth())->count()];
                }
                $ok = ($v['valid'] ?? true) !== false;
                return ['status' => $ok ? 'activo' : 'error', 'label' => $ok ? null : 'Llave rechazada', 'metrics' => $m];

            case 'google_maps':
                return config('services.google_maps.key')
                    ? ['status' => 'configurado', 'metrics' => [['Consumo', 'Se ve en la consola de Google Cloud']]]
                    : ['status' => 'sin_configurar'];

            case 'whatsapp_qr':
                if (empty($c->whatsapp_qr_instance)) return ['status' => 'sin_configurar'];
                $abierto = $c->whatsapp_qr_state === 'open';
                $tel = (string) $c->whatsapp_qr_phone;
                return [
                    'status'  => $abierto ? 'activo' : 'error',
                    'label'   => $abierto ? 'Conectado' : 'Desconectado',
                    'metrics' => array_values(array_filter([
                        $tel ? ['Número', '••• ' . substr(preg_replace('/\D/', '', $tel), -4)] : null,
                        $c->whatsapp_qr_connected_at ? ['Conectado desde', \Carbon\Carbon::parse($c->whatsapp_qr_connected_at)->format('d/m/Y H:i')] : null,
                    ])),
                ];

            case 'correo':
                $host = (string) (config('mail.mailers.smtp.host') ?: config('mail.host'));
                return $host
                    ? ['status' => 'configurado', 'metrics' => [['Servidor', $host]]]
                    : ['status' => 'sin_configurar'];

            case 'apiperu':
                return !empty($c->token_apiruc) ? ['status' => 'configurado'] : ['status' => 'sin_configurar'];

            case 'photoroom':
                return config('services.background_removal.photoroom_key')
                    ? ['status' => 'configurado', 'metrics' => [['Tope por tienda', config('services.background_removal.monthly_limit') . ' fotos al mes']]]
                    : ['status' => 'sin_configurar'];

            case 'meta_ads':
                $px = $c->marketplace_meta_pixel_id ?? null;
                if (!$px) return ['status' => 'sin_configurar'];
                return [
                    'status'  => $c->marketplace_ads_enabled ? 'activo' : 'configurado',
                    'metrics' => [['Píxel', $px], ['API de conversiones', $c->marketplace_meta_capi_token ? 'con token' : 'sin token']],
                ];

            case 'tiktok_ads':
                $px = $c->marketplace_tiktok_pixel_id ?? null;
                if (!$px) return ['status' => 'sin_configurar'];
                return [
                    'status'  => $c->marketplace_ads_enabled ? 'activo' : 'configurado',
                    'metrics' => [['Píxel', $px], ['Events API', $c->marketplace_tiktok_capi_token ? 'con token' : 'sin token']],
                ];

            case 'ga4':
                return !empty($c->marketplace_ga4_id)
                    ? ['status' => 'activo', 'metrics' => [['ID', $c->marketplace_ga4_id]]]
                    : ['status' => 'sin_configurar'];

            case 'adsense':
                return !empty($c->marketplace_adsense_client)
                    ? ['status' => 'activo', 'metrics' => [['Editor', $c->marketplace_adsense_client]]]
                    : ['status' => 'sin_configurar'];
        }

        return ['status' => 'manual'];
    }

    /** [entrada, salida, caché, respuestas] del asistente en el mes actual. */
    private static function assistantTokensThisMonth(): array
    {
        if (!Schema::connection('system')->hasTable('marketplace_assistant_messages')) {
            return [0, 0, 0, 0];
        }
        $r = DB::connection('system')->table('marketplace_assistant_messages')
            ->where('created_at', '>=', now()->startOfMonth())
            ->selectRaw("COALESCE(SUM(input_tokens),0) i, COALESCE(SUM(output_tokens),0) o, COALESCE(SUM(cache_read_tokens),0) c, COALESCE(SUM(CASE WHEN role = 'assistant' THEN 1 ELSE 0 END),0) t")
            ->first();

        return [(int) $r->i, (int) $r->o, (int) $r->c, (int) $r->t];
    }

    private static function countTenants(): int
    {
        try {
            return \Hyn\Tenancy\Models\Website::count();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /** Fecha de vencimiento del certificado, cacheada medio día. */
    private static function certExpiry(string $host): ?\Carbon\Carbon
    {
        $ts = Cache::remember('platform-services:ssl:' . $host, 43200, function () use ($host) {
            $ctx = stream_context_create(['ssl' => ['capture_peer_cert' => true, 'verify_peer' => false, 'verify_peer_name' => false, 'SNI_enabled' => true, 'peer_name' => $host]]);
            $fp = @stream_socket_client("ssl://$host:443", $errno, $errstr, 5, STREAM_CLIENT_CONNECT, $ctx);
            if (!$fp) return 0;
            $cert = stream_context_get_params($fp)['options']['ssl']['peer_certificate'] ?? null;
            fclose($fp);
            $info = $cert ? openssl_x509_parse($cert) : null;
            return (int) ($info['validTo_time_t'] ?? 0);
        });

        return $ts ? \Carbon\Carbon::createFromTimestamp($ts) : null;
    }
}
