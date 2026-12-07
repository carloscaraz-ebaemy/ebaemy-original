<?php

namespace App\Services\System;

use App\Models\System\Client;
use App\Models\System\ClientAddon;
use Hyn\Tenancy\Environment;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Salud de cada tienda vista desde el SuperAdmin (2026-11-27).
 *
 * Una fila por tienda con lo que hasta ahora había que mirar por consola:
 * cuántos productos tiene publicados y cuándo se sincronizó por última vez,
 * si confirmó su política de envío y sus datos de pago (sin eso el comprador
 * del marketplace no sabe cómo pagarle), si su WhatsApp está conectado, qué
 * extras tiene vigentes y si le quedan pedidos del marketplace sin atender.
 *
 * Lo del sistema sale de las tablas centrales; lo de la tienda exige entrar
 * en su base (una por una, 16 hoy), por eso el resultado se cachea 5 minutos
 * y el botón «Actualizar» lo recalcula.
 */
class StoreHealth
{
    public const CACHE_KEY = 'store_health_v1';
    public const CACHE_TTL = 300;
    /** Horas sin sincronizar a partir de las cuales se avisa. */
    public const SYNC_WARN_HOURS = 24;
    /** Días con un pedido del marketplace en «Por confirmar» a partir de los cuales se avisa. */
    public const UNATTENDED_WARN_DAYS = 2;

    public function snapshot(bool $fresh = false): array
    {
        if ($fresh) {
            Cache::forget(self::CACHE_KEY);
        }

        return Cache::remember(self::CACHE_KEY, self::CACHE_TTL, fn () => $this->compute());
    }

    public function compute(): array
    {
        $clients = Client::query()->with('hostname.website')->orderBy('name')->get()
            ->filter(fn ($c) => $c->hostname);

        $hostIds = $clients->pluck('hostname_id')->filter()->values()->all();
        $listings = $this->listingStats($hostIds);
        $orders   = $this->orderStats($hostIds);
        $addons   = ClientAddon::query()->vigente()
            ->whereIn('client_id', $clients->pluck('id'))
            ->get(['client_id', 'addon_key'])
            ->groupBy('client_id')
            ->map(fn ($g) => $g->pluck('addon_key')->unique()->values()->all());

        $rows = [];
        foreach ($clients as $c) {
            $hid = (int) $c->hostname_id;
            $fqdn = (string) $c->hostname->fqdn;
            $t = $this->tenantFacts($c);
            $l = $listings[$hid] ?? ['activos' => 0, 'con_stock' => 0, 'ultimo_sync' => null];
            $o = $orders[$hid] ?? ['mes' => 0, 'pendientes' => 0, 'fallidos' => 0, 'ultimo' => null];

            $row = [
                'client_id'     => $c->id,
                'nombre'        => $c->name,
                'fqdn'          => $fqdn,
                'subdominio'    => explode('.', $fqdn)[0] ?? $fqdn,
                'bloqueada'     => (bool) ($c->locked_tenant || $c->locked),
                'verificada'    => (bool) $c->is_verified,
                'plan'          => optional($c->plan)->name,
                'listings'      => $l,
                'pedidos'       => $o,
                'addons'        => $addons[$c->id] ?? [],
                'tienda'        => $t,
                'avisos'        => [],
            ];
            $row['avisos'] = $this->avisos($row);
            $row['nivel']  = $row['bloqueada'] ? 'off' : (collect($row['avisos'])->contains(fn ($a) => $a['nivel'] === 'bad') ? 'bad'
                : ($row['avisos'] ? 'warn' : 'ok'));
            $rows[] = $row;
        }

        $resumen = [
            'total'      => count($rows),
            'ok'         => count(array_filter($rows, fn ($r) => $r['nivel'] === 'ok')),
            'avisos'     => count(array_filter($rows, fn ($r) => in_array($r['nivel'], ['warn', 'bad'], true))),
            'bloqueadas' => count(array_filter($rows, fn ($r) => $r['nivel'] === 'off')),
            'publicando' => count(array_filter($rows, fn ($r) => $r['listings']['activos'] > 0 && $r['nivel'] !== 'off')),
            'sin_pago'   => count(array_filter($rows, fn ($r) => $r['nivel'] !== 'off' && $r['listings']['activos'] > 0 && !$r['tienda']['pago'])),
        ];

        return ['generado' => now(), 'resumen' => $resumen, 'tiendas' => $rows];
    }

    /** @return array<int, array{activos:int, con_stock:int, ultimo_sync:?string}> */
    private function listingStats(array $hostIds): array
    {
        if (!$hostIds) {
            return [];
        }
        $out = [];
        $rows = DB::connection('system')->table('marketplace_listings')
            ->selectRaw('hostname_id,
                SUM(CASE WHEN is_active = 1 AND status = "active" THEN 1 ELSE 0 END) AS activos,
                SUM(CASE WHEN is_active = 1 AND status = "active" AND stock > 0 THEN 1 ELSE 0 END) AS con_stock,
                MAX(synced_at) AS ultimo_sync')
            ->whereIn('hostname_id', $hostIds)
            ->groupBy('hostname_id')
            ->get();
        foreach ($rows as $r) {
            $out[(int) $r->hostname_id] = [
                'activos'     => (int) $r->activos,
                'con_stock'   => (int) $r->con_stock,
                'ultimo_sync' => $r->ultimo_sync,
            ];
        }

        return $out;
    }

    /** @return array<int, array{mes:int, pendientes:int, fallidos:int, ultimo:?string}> */
    private function orderStats(array $hostIds): array
    {
        if (!$hostIds || !Schema::connection('system')->hasTable('tenant_marketplace_orders')) {
            return [];
        }
        $out = [];
        $desde = now()->subDays(30)->toDateTimeString();
        $rows = DB::connection('system')->table('tenant_marketplace_orders')
            ->selectRaw('hostname_id,
                SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END) AS mes,
                SUM(CASE WHEN status = "pending" THEN 1 ELSE 0 END) AS pendientes,
                SUM(CASE WHEN status = "failed" THEN 1 ELSE 0 END) AS fallidos,
                MAX(created_at) AS ultimo', [$desde])
            ->whereIn('hostname_id', $hostIds)
            ->groupBy('hostname_id')
            ->get();
        foreach ($rows as $r) {
            $out[(int) $r->hostname_id] = [
                'mes'        => (int) $r->mes,
                'pendientes' => (int) $r->pendientes,
                'fallidos'   => (int) $r->fallidos,
                'ultimo'     => $r->ultimo,
            ];
        }

        return $out;
    }

    /**
     * Lo que solo se sabe entrando en la base de la tienda. Nunca tumba la
     * pantalla: una tienda con la base caída sale con `error` y se sigue.
     */
    private function tenantFacts(Client $c): array
    {
        $facts = [
            'envio'            => false,
            'pago'             => false,
            'pago_medios'      => [],
            'whatsapp'         => null,   // null = sin columna/instancia, 'open', 'connecting', 'disconnected'
            'whatsapp_phone'   => null,
            'whatsapp_instance'=> null,
            'cpe_produccion'   => false,
            'cpe_rechazados'   => 0,    // rechazados por SUNAT en los últimos 7 días
            'cpe_sin_enviar'   => 0,    // registrados hace 2+ días y aún sin enviar
            'cpe_sin_enviar_dias' => null,
            'cert_dias'        => null, // días para que venza el certificado digital (negativo = vencido)
            'sin_atender'      => 0,
            'sin_atender_dias' => null,
            'error'            => null,
        ];
        $website = optional($c->hostname)->website;
        if (!$website) {
            $facts['error'] = 'Sin base de datos';

            return $facts;
        }

        $env = app(Environment::class);
        $previo = $env->tenant();
        try {
            $env->tenant($website);
            $s = Schema::connection('tenant');
            $db = DB::connection('tenant');

            if ($s->hasTable('shipping_settings')) {
                $st = $db->table('shipping_settings')->first();
                if ($st) {
                    $facts['envio'] = $s->hasColumn('shipping_settings', 'shipping_confirmed_at') && !empty($st->shipping_confirmed_at);
                    if ($s->hasColumn('shipping_settings', 'pay_yape_phone')) {
                        $medios = array_keys(array_filter([
                            'Yape'          => !empty($st->pay_yape_phone),
                            'Plin'          => !empty($st->pay_plin_phone),
                            'Transferencia' => !empty($st->pay_transfer),
                            'Efectivo'      => !empty($st->pay_cash),
                            'Tarjeta'       => !empty($st->pay_card),
                        ]));
                        $facts['pago_medios'] = $medios;
                        $facts['pago'] = $medios !== [];
                    }
                }
            }

            if ($s->hasTable('configurations') && $s->hasColumn('configurations', 'qr_api_connection_state')) {
                $cfg = $db->table('configurations')->first(['qr_api_instance', 'qr_api_connection_state', 'qr_api_connected_phone']);
                if ($cfg && $cfg->qr_api_instance) {
                    $facts['whatsapp'] = $cfg->qr_api_connection_state ?: 'connecting';
                    $facts['whatsapp_phone'] = $cfg->qr_api_connected_phone;
                    $facts['whatsapp_instance'] = $cfg->qr_api_instance;
                    // El valor guardado solo se refresca cuando alguien abre la
                    // pantalla de WhatsApp de la tienda: se consulta en vivo para
                    // no dar por desconectado un WhatsApp que sí envía (o al revés).
                    $vivo = $this->liveWhatsAppState($cfg->qr_api_instance);
                    if ($vivo !== null && $vivo !== $facts['whatsapp']) {
                        $facts['whatsapp'] = $vivo;
                        try {
                            $db->table('configurations')->update(['qr_api_connection_state' => $vivo]);
                        } catch (\Throwable $e) {
                            // solo informativo
                        }
                    }
                } else {
                    $facts['whatsapp'] = 'disconnected';
                }
            }

            $this->cpeFacts($facts, $s, $db);

            if ($s->hasTable('orders') && $s->hasTable('sales_channels')) {
                $canal = $db->table('sales_channels')->where('code', 'MKP01')->value('id');
                if ($canal) {
                    $q = $db->table('orders')->where('channel_id', $canal)->where('status_order_id', 1);
                    $facts['sin_atender'] = (int) $q->count();
                    $masViejo = (clone $q)->min('created_at');
                    $facts['sin_atender_dias'] = $masViejo ? now()->diffInDays($masViejo) : null;
                }
            }
        } catch (\Throwable $e) {
            $facts['error'] = mb_substr($e->getMessage(), 0, 120);
        } finally {
            $env->tenant($previo ?: null);
        }

        return $facts;
    }

    /**
     * Facturación electrónica: solo cuenta si la empresa emite en producción
     * (soap_type_id 02). En demo los rechazos y pendientes no son reales.
     */
    private function cpeFacts(array &$facts, $s, $db): void
    {
        if (!$s->hasTable('companies')) {
            return;
        }
        $co = $db->table('companies')->first(['soap_type_id', 'certificate']);
        if (!$co || (string) $co->soap_type_id !== '02') {
            return;
        }
        $facts['cpe_produccion'] = true;

        if ($s->hasTable('documents')) {
            $facts['cpe_rechazados'] = (int) $db->table('documents')
                ->where('state_type_id', '09')
                ->where('date_of_issue', '>=', now()->subDays(7)->toDateString())
                ->count();
            $q = $db->table('documents')->where('state_type_id', '01')
                ->where('date_of_issue', '<=', now()->subDays(2)->toDateString())
                ->where('date_of_issue', '>=', now()->subDays(60)->toDateString());
            $facts['cpe_sin_enviar'] = (int) $q->count();
            $viejo = (clone $q)->min('date_of_issue');
            $facts['cpe_sin_enviar_dias'] = $viejo ? now()->startOfDay()->diffInDays($viejo) : null;
        }

        $facts['cert_dias'] = self::certificateDaysLeft($co->certificate ?? null);
    }

    /** Estado real de la instancia en Evolution; null si no se pudo consultar. */
    private function liveWhatsAppState(string $instance): ?string
    {
        try {
            if (!\App\Services\Tenant\WhatsApp\Evolution\EvolutionClient::available()) {
                return null;
            }
            $r = (new \App\Services\Tenant\WhatsApp\Evolution\EvolutionClient())->withTimeout(4)->state($instance);
            if (!$r) {
                return null;
            }
            if (\App\Services\Tenant\WhatsApp\Evolution\EvolutionClient::isConnected($r)) {
                return 'open';
            }
            $st = data_get($r, 'instance.state') ?: data_get($r, 'state');

            return is_string($st) && $st !== '' ? $st : 'close';
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Días que le quedan al certificado digital (.pem en storage/app/certificates). */
    public static function certificateDaysLeft(?string $file): ?int
    {
        if (!$file) {
            return null;
        }
        $path = storage_path('app' . DIRECTORY_SEPARATOR . 'certificates' . DIRECTORY_SEPARATOR . basename($file));
        if (!is_file($path)) {
            return null;
        }
        try {
            $info = @openssl_x509_parse((string) file_get_contents($path));
            $ts = (int) ($info['validTo_time_t'] ?? 0);
        } catch (\Throwable $e) {
            return null;
        }

        return $ts ? (int) floor(($ts - time()) / 86400) : null;
    }

    /**
     * Cada aviso lleva:
     *   code    identificador estable (registro y deduplicación en store_alerts)
     *   metric  número que, si sube, cuenta como «empeoró» y se vuelve a avisar
     *   notify  si se le manda a la tienda (false = lo atiende otro proceso o es nuestro)
     *   urgent  se avisa en el momento, no en el resumen de las 9
     *   donde   dónde lo arregla la tienda (texto + ruta del panel)
     *
     * @return array<int, array{nivel:string, texto:string}>
     */
    private function avisos(array $r): array
    {
        $a = [];
        $t = $r['tienda'];
        $publica = $r['listings']['activos'] > 0;
        $add = function (string $code, string $nivel, string $texto, int $metric = 1, bool $notify = false, bool $urgent = false, ?string $donde = null, ?string $ruta = null) use (&$a) {
            $a[] = compact('code', 'nivel', 'texto', 'metric', 'notify', 'urgent', 'donde', 'ruta');
        };

        if ($t['error']) {
            $add('db_error', 'bad', 'No se pudo leer su base: ' . $t['error']);

            return $a;
        }

        // ── Facturación electrónica (se avisa a la tienda) ──
        if ($t['cpe_rechazados'] > 0) {
            $add('cpe_rechazado', 'bad', $t['cpe_rechazados'] . ' comprobante(s) rechazado(s) por SUNAT en los últimos 7 días',
                $t['cpe_rechazados'], true, true, '«Ventas» → «Boleta/factura»: revisa el motivo del rechazo y vuelve a emitirlo', '/documents');
        }
        if ($t['cpe_sin_enviar'] > 0) {
            $add('cpe_sin_enviar', 'bad', $t['cpe_sin_enviar'] . ' comprobante(s) sin enviar a SUNAT desde hace ' . $t['cpe_sin_enviar_dias'] . ' días (el plazo legal es de 3 días)',
                $t['cpe_sin_enviar'], true, false, '«Ventas» → «Boleta/factura»: filtra por estado «Registrado» y pulsa «Reenviar»', '/documents');
        }
        if ($t['cert_dias'] !== null && $t['cert_dias'] <= 30) {
            $vencido = $t['cert_dias'] < 0;
            // metric sube por tramos (30 → 15 → 7 → vencido) para volver a avisar al acercarse.
            $tramo = $vencido ? 4 : ($t['cert_dias'] <= 7 ? 3 : ($t['cert_dias'] <= 15 ? 2 : 1));
            $add('cert_vence', $tramo >= 3 ? 'bad' : 'warn',
                $vencido ? 'Tu certificado digital venció: ya no puedes emitir boletas ni facturas'
                    : 'Tu certificado digital vence en ' . $t['cert_dias'] . ' día(s): sin él no podrás emitir boletas ni facturas',
                $tramo, true, $tramo >= 3, 'Renueva el certificado con tu proveedor y súbelo en la pantalla «Empresa» de tu panel', '/companies/create');
        }

        // ── WhatsApp de la tienda ──
        if ($t['whatsapp_instance'] && $t['whatsapp'] !== 'open') {
            $add('whatsapp_desvinculado', 'bad', 'El WhatsApp de tu tienda se desconectó: tus clientes dejaron de recibir avisos y comprobantes',
                1, true, true, '«Tienda Virtual» → «WhatsApp» → «Configuración» y pulsa «Conectar con QR»', '/whatsapp/settings');
        } elseif ($t['whatsapp'] !== null && $t['whatsapp'] !== 'open') {
            // A toda tienda activa, publique o no: se le recuerda cada día (StoreAlertService::REMIND_DAYS).
            $add('whatsapp_no_conectado', 'warn', 'Tu tienda todavía no tiene su WhatsApp conectado por QR',
                1, true, false, '«Tienda Virtual» → «WhatsApp» → «Configuración» y pulsa «Conectar con QR»', '/whatsapp/settings');
        }

        // ── Catálogo y cobro ──
        if ($publica && $t['envio'] && !$t['pago']) {
            $add('pago_sin_datos', 'warn', 'No indicaste cómo te pagan (Yape, Plin, cuenta): el comprador del marketplace no sabe cómo pagarte',
                1, true, false, '«Tienda Virtual» → «Productos» → ventana «Envíos», sección «¿Cómo te pagan?»', '/items_ecommerce?envios=1');
        }
        if ($publica && $r['listings']['con_stock'] === 0) {
            $add('todo_agotado', 'warn', 'Todo lo que publicas en ebaemy.com está agotado: nadie puede comprarte',
                1, true, false, '«Tienda Virtual» → «Productos»: actualiza el stock', '/items_ecommerce');
        }

        // ── Solo para el SuperAdmin: ya los avisa otro proceso o son nuestros ──
        if ($r['pedidos']['fallidos'] > 0) {
            $add('mkp_fallidos', 'bad', $r['pedidos']['fallidos'] . ' subpedido(s) del marketplace no llegaron a la tienda', $r['pedidos']['fallidos']);
        }
        if ($t['sin_atender'] > 0 && ($t['sin_atender_dias'] ?? 0) >= self::UNATTENDED_WARN_DAYS) {
            $add('mkp_sin_atender', 'bad', $t['sin_atender'] . ' pedido(s) del marketplace sin atender desde hace ' . $t['sin_atender_dias'] . ' días', $t['sin_atender']);
        } elseif ($t['sin_atender'] > 0) {
            $add('mkp_sin_atender', 'warn', $t['sin_atender'] . ' pedido(s) del marketplace por confirmar', $t['sin_atender']);
        }
        if ($publica && !$t['envio']) {
            // marketplace:enforce-shipping ya le escribe con plazo de gracia.
            $add('envio_sin_politica', 'warn', 'Publica sin política de envío confirmada');
        }
        if ($publica && $r['listings']['ultimo_sync']) {
            $horas = now()->diffInHours($r['listings']['ultimo_sync']);
            if ($horas >= self::SYNC_WARN_HOURS) {
                $add('sync_atrasado', 'warn', 'Sin sincronizar desde hace ' . ($horas >= 48 ? intdiv($horas, 24) . ' días' : $horas . ' h'));
            }
        }

        return $a;
    }
}
