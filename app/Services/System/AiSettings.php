<?php

namespace App\Services\System;

use App\Models\System\Configuration;
use Illuminate\Support\Facades\Http;

/**
 * Clave y modelo de Claude editables desde el SuperAdmin.
 *
 * apply() se llama al arrancar (AppServiceProvider) y sobrescribe en tiempo de
 * ejecución config('services.anthropic.*') con lo guardado en `configurations`.
 * Así ShoppingAssistant, ProductDescriptionDrafter y PlatformServices usan la
 * clave del panel sin tocarlos. Lo que esté vacío sigue saliendo del .env.
 */
class AiSettings
{
    public const MODELS = [
        'claude-haiku-5-5'  => 'Haiku 5.5 · rápido y barato',
        'claude-sonnet-5-5' => 'Sonnet 5.5 · mejor, ~3× costo',
        'claude-opus-5-5'   => 'Opus 5.5 · el más capaz',
    ];

    /** Clave del .env, leída antes de que apply() la sobrescriba. */
    private static ?string $envKey = null;
    private static ?string $envModel = null;
    private static ?bool $envEnabled = null;

    public static function apply(): void
    {
        self::$envKey ??= (string) config('services.anthropic.key');
        self::$envModel ??= (string) config('services.anthropic.assistant_model');
        self::$envEnabled ??= (bool) config('services.anthropic.assistant_enabled');
        try {
            $c = Configuration::firstCached();
        } catch (\Throwable $e) {
            return; // sin base de datos (build, instalación): se queda el .env
        }
        if (!$c) {
            return;
        }
        $key = self::safeKey($c);
        $over = [];
        if ($key !== '') {
            $over['services.anthropic.key'] = $key;
        }
        if (!empty($c->anthropic_model)) {
            $over['services.anthropic.assistant_model'] = $c->anthropic_model;
        }
        if ($c->marketplace_assistant_enabled !== null) {
            $over['services.anthropic.assistant_enabled'] = (bool) $c->marketplace_assistant_enabled;
        }
        if ($over) {
            config($over);
        }
    }

    /** Estado para el panel: de dónde sale cada valor, sin mostrar la clave. */
    public static function status(): array
    {
        $c = Configuration::first();
        $panelKey = $c ? self::safeKey($c) : '';
        $envKey = self::$envKey ?? (string) env('ANTHROPIC_API_KEY');
        $active = $panelKey !== '' ? $panelKey : $envKey;
        return [
            'source'        => $panelKey !== '' ? 'panel' : ($envKey !== '' ? 'env' : 'none'),
            'hint'          => self::hint($active),
            'env_hint'      => self::hint($envKey),
            'model'         => (string) config('services.anthropic.assistant_model'),
            'panel_model'   => $c->anthropic_model ?? null,
            'enabled'       => (bool) config('services.anthropic.assistant_enabled'),
            'panel_enabled' => $c->marketplace_assistant_enabled ?? null,
            'env_enabled'   => self::$envEnabled ?? (bool) env('MARKETPLACE_ASSISTANT_ENABLED', false),
        ];
    }

    /** sk-ant-…a1b2 */
    public static function hint(string $key): ?string
    {
        return $key === '' ? null : substr($key, 0, 7) . '…' . substr($key, -4);
    }

    /**
     * Prueba una clave y un modelo con un mensaje mínimo.
     * @return array{ok:bool,message:string}
     */
    public static function test(string $key, string $model): array
    {
        if ($key === '') {
            return ['ok' => false, 'message' => 'No hay clave para probar.'];
        }
        try {
            $r = Http::withHeaders(['x-api-key' => $key, 'anthropic-version' => '2023-06-01'])
                ->timeout(25)->acceptJson()
                ->post('https://api.anthropic.com/v1/messages', [
                    'model' => $model, 'max_tokens' => 8,
                    'messages' => [['role' => 'user', 'content' => 'Responde solo: ok']],
                ]);
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => 'No se pudo llegar a Anthropic: ' . $e->getMessage()];
        }
        if ($r->successful()) {
            return ['ok' => true, 'message' => "Conexión correcta con {$model}."];
        }
        $msg = (string) ($r->json('error.message') ?? '');
        return ['ok' => false, 'message' => match ($r->status()) {
            401 => 'Anthropic rechaza la clave (no es válida o fue revocada).',
            403 => 'La clave no tiene permiso para usar este modelo.',
            404 => "El modelo {$model} no existe para esta clave.",
            429 => 'Sin saldo o límite alcanzado: ' . $msg,
            default => 'Error ' . $r->status() . ($msg ? ': ' . $msg : ''),
        }];
    }

    /** Si APP_KEY cambió, la clave cifrada no se puede leer: mejor caer al .env que romper la página. */
    private static function safeKey(Configuration $c): string
    {
        try {
            return trim((string) $c->anthropic_api_key);
        } catch (\Throwable $e) {
            return '';
        }
    }
}
