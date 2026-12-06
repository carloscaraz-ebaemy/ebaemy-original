<?php

namespace App\Services\System;

use App\Models\System\Configuration as SystemConfiguration;
use App\Models\System\SystemWhatsAppLog;
use App\Services\Tenant\WhatsApp\Evolution\EvolutionClient;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp de la PLATAFORMA (SuperAdmin → tiendas, compradores del marketplace,
 * campañas, órdenes de pago). Cada envío queda en system_whatsapp_logs.
 *
 * Proveedores, se elige en /admin/whatsapp (system.configurations.whatsapp_driver):
 *   - qr          Número de la plataforma vinculado por QR. Usa el Evolution API
 *                 propio del servidor (.env EVOLUTION_*), el mismo de las tiendas.
 *   - qr_api      Gateway QR del Pro 8: POST {url}/api/message/send-text, Bearer.
 *   - evolution   Evolution API externo con instancia ya creada: apikey + instancia.
 *   - meta_cloud  Meta Cloud API oficial (token + phone number id).
 *   - none        Apagado.
 * Sin elección (NULL) se usa el primero que esté listo, en ese orden.
 */
class WhatsAppSystemService
{
    public const DRIVERS = ['qr', 'qr_api', 'evolution', 'meta_cloud', 'none'];

    /** Nombre fijo de la instancia QR de la plataforma (no choca con ebaemy-<uuid> de las tiendas). */
    public const QR_INSTANCE = 'ebaemy-plataforma';

    private ?string $lastError = null;

    public function send(
        string $phone,
        string $message,
        ?int $tenantHostnameId = null,
        ?string $recipientName = null,
        string $source = 'manual'
    ): bool {
        $phone = $this->normalizePhone($phone);
        $config = SystemConfiguration::first();
        $driver = $this->driver($config);

        $log = SystemWhatsAppLog::create([
            'tenant_hostname_id' => $tenantHostnameId,
            'recipient_phone'    => $phone,
            'recipient_name'     => $recipientName,
            'message'            => mb_substr($message, 0, 4000),
            'status'             => 'pending',
            'source'             => $source,
            'admin_user_id'      => Auth::guard('admin')->id(),
        ]);

        if ($driver === 'none' || !$this->ready($driver, $config)) {
            $this->lastError = $driver === 'none'
                ? 'WhatsApp de la plataforma desactivado o sin configurar (/admin/whatsapp)'
                : 'El proveedor «' . $this->label($driver) . '» no está listo (/admin/whatsapp)';
            $log->update(['status' => 'failed', 'error_message' => $this->lastError]);
            return false;
        }

        $this->lastError = null;
        try {
            $ok = match ($driver) {
                'qr'         => $this->sendQr($config, $phone, $message),
                'qr_api'     => $this->sendQrApi($config, $phone, $message),
                'evolution'  => $this->sendEvolution($config, $phone, $message),
                'meta_cloud' => $this->sendMeta($config, $phone, $message),
                default      => false,
            };
        } catch (\Throwable $e) {
            $ok = false;
            $this->lastError = 'Exception: ' . $e->getMessage();
        }

        if ($ok) {
            $log->update(['status' => 'sent', 'sent_at' => now()]);
            Log::channel('payments')->info('System WhatsApp sent', [
                'phone' => $phone, 'tenant' => $tenantHostnameId, 'source' => $source, 'driver' => $driver,
            ]);
            return true;
        }

        $log->update([
            'status'        => 'failed',
            'error_message' => mb_substr('[' . $driver . '] ' . ($this->lastError ?: 'Error desconocido'), 0, 500),
        ]);
        Log::warning('System WhatsApp send failed', ['phone' => $phone, 'driver' => $driver, 'error' => $this->lastError]);

        return false;
    }

    public function isConfigured(): bool
    {
        $config = SystemConfiguration::first();
        $driver = $this->driver($config);

        return $driver !== 'none' && $this->ready($driver, $config);
    }

    public function lastError(): ?string
    {
        return $this->lastError;
    }

    /** Proveedor en uso: el elegido, o el primero listo si no se eligió. */
    public function driver(?SystemConfiguration $config = null): string
    {
        $config = $config ?? SystemConfiguration::first();
        if (!$config) {
            return 'none';
        }
        $chosen = $this->hasDriverColumn() ? ($config->whatsapp_driver ?? null) : null;
        if ($chosen && in_array($chosen, self::DRIVERS, true)) {
            return $chosen;
        }
        foreach (['qr', 'evolution', 'qr_api', 'meta_cloud'] as $d) {
            if ($this->ready($d, $config)) {
                return $d;
            }
        }

        return 'none';
    }

    /** ¿Tiene ese proveedor lo necesario para enviar? */
    public function ready(string $driver, ?SystemConfiguration $config): bool
    {
        if (!$config) {
            return false;
        }

        return match ($driver) {
            'qr'         => $this->qrAvailable() && !empty($config->whatsapp_qr_instance) && $config->whatsapp_qr_state === 'open',
            'qr_api'     => !empty($config->qr_api_url) && !empty($config->qr_api_token),
            'evolution'  => !empty($config->qr_api_url) && !empty($config->qr_api_token) && !empty($config->qr_api_instance),
            'meta_cloud' => !empty($config->whatsapp_meta_token) && !empty($config->whatsapp_meta_phone_id),
            default      => false,
        };
    }

    /** ¿El servidor tiene Evolution propio (.env) y la BD las columnas del QR? */
    public function qrAvailable(): bool
    {
        return $this->hasDriverColumn() && EvolutionClient::available();
    }

    public function label(string $driver): string
    {
        return [
            'qr'         => 'WhatsApp por QR',
            'qr_api'     => 'Gateway QR (Pro 8)',
            'evolution'  => 'Evolution API externo',
            'meta_cloud' => 'Meta Cloud API',
            'none'       => 'Desactivado',
        ][$driver] ?? $driver;
    }

    // ── Envío por proveedor ─────────────────────────────────────────────

    private function sendQr(SystemConfiguration $c, string $phone, string $message): bool
    {
        $r = (new EvolutionClient())->sendText($c->whatsapp_qr_instance, $phone, $message);
        if (EvolutionClient::failed($r) || empty($r)) {
            $this->lastError = 'Evolution rechazó el envío: ' . mb_substr(json_encode($r, JSON_UNESCAPED_UNICODE), 0, 300);
            return false;
        }

        return true;
    }

    private function sendQrApi(SystemConfiguration $c, string $phone, string $message): bool
    {
        $r = Http::withToken($c->qr_api_token)
            ->withOptions(['verify' => false])
            ->acceptJson()
            ->timeout(15)
            ->post(rtrim($c->qr_api_url, '/') . '/api/message/send-text', [
                'number'  => $phone,
                'message' => $message,
            ]);

        return $this->okOrError($r);
    }

    private function sendEvolution(SystemConfiguration $c, string $phone, string $message): bool
    {
        $r = Http::withHeaders(['apikey' => $c->qr_api_token])
            ->withOptions(['verify' => false])
            ->acceptJson()
            ->timeout(15)
            ->post(rtrim($c->qr_api_url, '/') . '/message/sendText/' . trim($c->qr_api_instance), [
                'number' => $phone,
                'text'   => $message,
            ]);

        return $this->okOrError($r);
    }

    private function sendMeta(SystemConfiguration $c, string $phone, string $message): bool
    {
        $r = Http::withToken($c->whatsapp_meta_token)
            ->acceptJson()
            ->timeout(15)
            ->post('https://graph.facebook.com/v18.0/' . trim($c->whatsapp_meta_phone_id) . '/messages', [
                'messaging_product' => 'whatsapp',
                'to'                => $phone,
                'type'              => 'text',
                'text'              => ['body' => $message, 'preview_url' => false],
            ]);

        return $this->okOrError($r);
    }

    private function okOrError($response): bool
    {
        if ($response->successful()) {
            return true;
        }
        $this->lastError = "Respondió {$response->status()}: " . mb_substr($response->body(), 0, 400);

        return false;
    }

    private function hasDriverColumn(): bool
    {
        static $has = null;
        if ($has === null) {
            try {
                $has = Schema::connection((new SystemConfiguration())->getConnectionName())
                    ->hasColumn('configurations', 'whatsapp_driver');
            } catch (\Throwable $e) {
                $has = false;
            }
        }

        return $has;
    }

    private function normalizePhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone);
        if (strlen($digits) === 9 && $digits[0] === '9') {
            return '51' . $digits;
        }
        return $digits;
    }
}
