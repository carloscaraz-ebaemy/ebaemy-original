<?php

namespace App\Services\System;

use App\Models\System\Configuration;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Cliente de shalom-api.lat (intermediario NO oficial de Shalom).
 *
 * Una sola llave de ebaemy para todas las tiendas. Manda la que guardó el
 * SuperAdmin en /admin/shalom (cifrada en `configurations`); SHALOM_API_KEY
 * del .env solo cuenta mientras nadie haya guardado una.
 *
 * Nada del formulario del cliente llama aquí: el catálogo se copia a
 * `shalom_agencies` y se lee de ahí (ver ShalomAgencyCatalog), así una llave
 * vencida no deja al cliente sin oficinas.
 */
class ShalomApi
{
    public function key(): ?string
    {
        try {
            $key = Configuration::first()->shalom_api_key ?? null;
        } catch (\Throwable $e) {
            // Columna aún sin migrar, o APP_KEY cambiada y el cifrado ya no abre.
            $key = null;
        }

        return $key ?: (config('services.shalom.key') ?: null);
    }

    /** De dónde sale la llave en uso: 'panel', 'env' o null. */
    public function keySource(): ?string
    {
        try {
            if (Configuration::first()->shalom_api_key ?? null) {
                return 'panel';
            }
        } catch (\Throwable $e) {
        }

        return config('services.shalom.key') ? 'env' : null;
    }

    public function isConfigured(): bool
    {
        return (bool) $this->key();
    }

    /**
     * GET /validate — no consume cuota.
     * Devuelve { valid, limit, currentUsage, remaining, message }.
     */
    public function validate(?string $key = null): array
    {
        return $this->get('/validate', [], $key, 20);
    }

    /** GET /agencies — el catálogo completo (~560 oficinas) en una llamada. */
    public function agencies(): array
    {
        $body = $this->get('/agencies', [], null, 60);

        if (!isset($body['data']) || !is_array($body['data'])) {
            throw new RuntimeException('Shalom API respondió sin lista de agencias.');
        }

        return $body['data'];
    }

    /**
     * POST /account/quote — tarifa y tiempo de viaje entre dos oficinas
     * (ter_id). No necesita instancia. Devuelve:
     *   hours  tiempo de llegada que da Shalom para esa ruta (p. ej. 48)
     *   price  tarifa base; prices: por tamaño de caja (sobre, xxs… l)
     */
    public function quote(int $origin, int $destination, bool $air = false): array
    {
        // Aéreo: el destino va como texto con «0» delante del ter_id.
        $body = $this->send('post', '/account/quote', ['origin' => $origin, 'destination' => $air ? '0' . $destination : $destination], null, 25);
        $d = $body['data'] ?? [];
        $t = $d['tariff'] ?? [];

        $prices = [];
        foreach (['sobre' => 'Sobre', 'cajapaquetexxs' => 'XXS', 'cajapaquetexs' => 'XS', 'cajapaquetes' => 'S', 'cajapaquetem' => 'M', 'cajapaquetel' => 'L'] as $k => $label) {
            if (isset($t[$k]) && is_numeric($t[$k]) && $t[$k] > 0) {
                $prices[$label] = (float) $t[$k];
            }
        }

        // `lead_time` es el plazo del servicio cotizado (aéreo 24 h, terrestre
        // 48 h); `tar_tiempo_llegada` repite el terrestre aunque sea aéreo.
        $hours = preg_match('/(\d+)/', (string) ($d['lead_time'] ?? ''), $m) ? $m[1] : ($d['data_tarifa']['tar_tiempo_llegada'] ?? null);

        $dt = $d['data_tarifa'] ?? [];

        return [
            'hours'  => is_numeric($hours) && $hours > 0 ? (int) $hours : null,
            'price'  => isset($d['price']) && is_numeric($d['price']) ? (float) $d['price'] : null,
            'prices' => $prices,
            // Tarifa de carga de la ruta, para estimar bultos (ShalomPackage).
            'rates'  => [
                'kg'  => is_numeric($t['peso'] ?? null) ? (float) $t['peso'] : 0.0,
                'm3'  => is_numeric($t['volumen'] ?? null) ? (float) $t['volumen'] : 0.0,
                'min' => is_numeric($dt['tar_preminimo'] ?? null) ? (float) $dt['tar_preminimo'] : 0.0,
            ],
        ];
    }

    // ── Instancias (cuenta Shalom Pro de una tienda) ──────────────────────
    //
    // Requieren plan Pro o Business. Con el plan Básico ShalomPlan las deja
    // apagadas y aquí se corta antes de llamar: el API respondería 403.

    /** POST /instances — crea la instancia de una tienda. Devuelve su instanceId. */
    public function createInstance(string $name): string
    {
        $this->assertInstances();
        $r = $this->send('post', '/instances', ['name' => $name], null, 25);
        if (empty($r['instanceId'])) {
            throw new RuntimeException('Shalom API no devolvió instanceId.');
        }

        return $r['instanceId'];
    }

    /** POST /instances/login — conecta la cuenta Shalom Pro (usuario y contraseña de la tienda). */
    public function loginInstance(string $instanceId, string $username, string $password): array
    {
        $this->assertInstances();

        return $this->send('post', '/instances/login', compact('instanceId', 'username', 'password'), null, 90);
    }

    /** POST /instances/status — ¿sigue logueada en Shalom Pro? */
    public function instanceStatus(string $instanceId): array
    {
        $this->assertInstances();

        return $this->send('post', '/instances/status', ['instanceId' => $instanceId], null, 25);
    }

    /**
     * POST /account/register — crea la guía en la cuenta de la tienda.
     * $data: origen, destino (ter_id), documento, name, firstname, lastname,
     * phone, content (p. ej. «PAQUETE XS»), cantidad, clave.
     */
    public function registerGuide(string $instanceId, array $data): array
    {
        $this->assertInstances();

        return $this->send('post', '/account/register', ['instanceId' => $instanceId] + $data, null, 90);
    }

    /** GET /track/label — PDF del rótulo oficial de Shalom (binario). */
    public function officialLabel(string $instanceId, array $guide): string
    {
        $this->assertInstances();
        $key = $this->key();
        if (!$key) {
            throw new RuntimeException('No hay llave de Shalom API configurada.');
        }
        $res = Http::withHeaders(['x-api-key' => $key])->timeout(60)
            ->get(rtrim(config('services.shalom.url') ?: 'https://api.shalom-api.lat', '/') . '/track/label', ['instanceId' => $instanceId] + $guide);
        if ($res->failed()) {
            throw new RuntimeException('Shalom API ' . $res->status() . ': no se pudo bajar el rótulo.');
        }

        return $res->body();
    }

    /** DELETE /instances — borra la instancia (y la sesión guardada) de una tienda. */
    public function deleteInstance(string $instanceId): array
    {
        return $this->send('delete', '/instances', ['instanceId' => $instanceId], null, 25);
    }

    /** GET /track/voucher — ticket oficial de Shalom (PDF, con su QR); `png` lo da como imagen. */
    public function voucher(string $instanceId, array $guide, ?string $format = null): string
    {
        $this->assertInstances();
        $key = $this->key();
        if (!$key) {
            throw new RuntimeException('No hay llave de Shalom API configurada.');
        }
        $res = Http::withHeaders(['x-api-key' => $key])->timeout(60)
            ->get(rtrim(config('services.shalom.url') ?: 'https://api.shalom-api.lat', '/') . '/track/voucher',
                ['instanceId' => $instanceId] + $guide + ($format ? ['format' => $format] : []));
        if ($res->failed()) {
            throw new RuntimeException('Shalom API ' . $res->status() . ': no se pudo bajar el ticket.');
        }

        return $res->body();
    }

    /** GET /account/dni/{dni} — nombres y apellidos separados (RENIEC), para registrar la guía. */
    public function dni(string $dni): array
    {
        return $this->send('get', '/account/dni/' . preg_replace('/\D/', '', $dni), [], null, 20);
    }

    private function assertInstances(): void
    {
        if (!ShalomPlan::allowsInstances()) {
            throw new RuntimeException('El plan Básico de Shalom API no incluye instancias. Cámbialo en /admin/shalom al contratar Pro o Business.');
        }
    }

    // ── Autogestiones: cambiar una guía ya creada (plan Pro/Business) ─────

    /** POST /shipments/pickup-code — nueva clave de recojo, en un solo paso. */
    public function changePickupCode(string $instanceId, string $guia, ?string $codigo, string $clave): array
    {
        $this->assertInstances();

        return $this->send('post', '/shipments/pickup-code', array_filter([
            'instanceId' => $instanceId, 'guia' => $guia, 'codigo' => $codigo, 'clave' => $clave,
        ], fn ($v) => $v !== null && $v !== ''), null, 30);
    }

    /**
     * POST /shipments/self-management — deja el cambio guardado y Shalom manda
     * un código por SMS/email. Devuelve el challengeId (10 minutos, un uso).
     */
    public function startSelfManagement(string $instanceId, array $data): array
    {
        $this->assertInstances();

        return $this->send('post', '/shipments/self-management', ['instanceId' => $instanceId] + $data, null, 30);
    }

    /** POST /shipments/self-management/confirm — aplica el cambio con el código recibido. */
    public function confirmSelfManagement(string $instanceId, string $challengeId, string $code, array $guide = []): array
    {
        $this->assertInstances();

        // `guia`/`codigo` no están en la doc del confirm, pero Shalom respondió
        // «Valida la clave de seguridad de tu envío» justo en este paso
        // (2026-12-04, guía en destino): se mandan también aquí por si el
        // intermediario los necesita para aplicar el cambio. Si los ignora,
        // no estorban.
        return $this->send('post', '/shipments/self-management/confirm', array_filter([
            'instanceId' => $instanceId, 'challengeId' => $challengeId, 'clave' => $code,
            'guia' => $guide['guia'] ?? null, 'codigo' => $guide['codigo'] ?? null,
        ], fn ($v) => $v !== null && $v !== ''), null, 30);
    }

    /** GET /shipments/self-management — autogestiones hechas sobre una guía (trae la guía nueva de un cambio de destino). */
    public function selfManagementHistory(string $instanceId, string $guia): array
    {
        $this->assertInstances();

        return $this->send('get', '/shipments/self-management', ['instanceId' => $instanceId, 'guia' => $guia, 'per_page' => 20], null, 30);
    }

    /** POST /account/pending-shipments — envíos pendientes de la cuenta (espejo). */
    public function pendingShipments(string $instanceId): array
    {
        $this->assertInstances();

        return $this->send('post', '/account/pending-shipments', ['instanceId' => $instanceId], null, 60);
    }

    // ── Webhooks (plan Pro/Business) ──────────────────────────────────────

    /** PUT /webhooks — registra la URL y devuelve el secreto whsec_ (solo aquí se ve completo). */
    public function configureWebhook(string $url, bool $rotate = false): array
    {
        if (!ShalomPlan::allowsWebhooks()) {
            throw new RuntimeException('El plan Básico de Shalom API no incluye webhooks.');
        }

        return $this->send('put', '/webhooks', ['url' => $url, 'rotateSecret' => $rotate], null, 25);
    }

    public function webhookStatus(): array
    {
        return $this->send('get', '/webhooks', [], null, 20);
    }

    /** POST /tracking/subscriptions — avisar por webhook cada cambio de estado de la guía. */
    public function subscribe(string $orderNumber, string $orderCode): array
    {
        return $this->send('post', '/tracking/subscriptions', ['orderNumber' => $orderNumber, 'orderCode' => $orderCode], null, 25);
    }

    /** DELETE /tracking/subscriptions — dejar de recibir avisos de una guía. */
    public function unsubscribe(string $orderNumber, string $orderCode): array
    {
        $key = $this->key();
        if (!$key) {
            throw new RuntimeException('No hay llave de Shalom API configurada.');
        }
        $res = Http::withHeaders(['x-api-key' => $key, 'Accept' => 'application/json'])->timeout(20)
            ->delete(rtrim(config('services.shalom.url') ?: 'https://api.shalom-api.lat', '/') . '/tracking/subscriptions?'
                . http_build_query(['orderNumber' => $orderNumber, 'orderCode' => $orderCode]));

        return $res->json() ?? [];
    }

    /**
     * POST /track — búsqueda y estados de una guía (espejo de Shalom).
     *
     * Con `instanceId` (cuenta Shalom Pro de la tienda) la consulta va por
     * Shalom Pro, con detalle completo. Sin él, el API raspa el rastreo
     * público de shalom.com.pe, que desde 2026-12-03 exige reCAPTCHA y
     * responde 503 para toda guía que el API no tenga en caché.
     */
    public function track(string $orderNumber, string $orderCode, ?string $instanceId = null): array
    {
        $data = ['orderNumber' => $orderNumber, 'orderCode' => $orderCode];
        if ($instanceId) {
            $data['instanceId'] = $instanceId;
        }

        return $this->send('post', '/track', $data, null, $instanceId ? 60 : 25);
    }

    private function get(string $path, array $query, ?string $key, int $timeout): array
    {
        return $this->send('get', $path, $query, $key, $timeout);
    }

    private function send(string $method, string $path, array $data, ?string $key, int $timeout): array
    {
        $key = $key ?: $this->key();
        if (!$key) {
            throw new RuntimeException('No hay llave de Shalom API configurada.');
        }

        $res = Http::withHeaders(['x-api-key' => $key, 'Accept' => 'application/json'])
            ->timeout($timeout)
            // Con un config:cache anterior al deploy, `services.shalom` no existe.
            ->{$method}(rtrim(config('services.shalom.url') ?: 'https://api.shalom-api.lat', '/') . $path, $data);

        if ($res->failed()) {
            // 502/503/504 son del intermediario (Cloudflare o el proxy caído un
            // momento), no de Shalom ni del dato enviado: el cuerpo es «error
            // code: 502» y al usuario solo le sirve saber que debe reintentar.
            if (in_array($res->status(), [502, 503, 504], true)) {
                Log::warning('Shalom API no disponible', ['path' => $path, 'status' => $res->status(), 'body' => substr($res->body(), 0, 300)]);
                throw new RuntimeException('El servicio de Shalom no respondió (' . $res->status() . '). No se cambió nada: vuelve a intentarlo en un minuto.', $res->status());
            }
            $msg = $res->json('error') ?? $res->json('message');
            if ($msg === null) {
                // A veces responde con una página HTML (error de Shalom Pro detrás
                // del API): se guarda entera en el log y al usuario se le da el texto.
                \Log::warning('Shalom API respondió sin JSON', ['path' => $path, 'status' => $res->status(), 'body' => substr($res->body(), 0, 3000)]);
                $texto = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(preg_replace('#<(script|style).*?</>#is', ' ', $res->body())))));
                $msg = $texto !== '' ? mb_substr($texto, 0, 160) : 'respuesta vacía';
            }
            throw new RuntimeException('Shalom API ' . $res->status() . ': ' . $msg, $res->status());
        }

        return $res->json() ?? [];
    }
}
