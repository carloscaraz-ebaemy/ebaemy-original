<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\System\Client;
use App\Services\System\WhatsAppSystemService;
use Hyn\Tenancy\Environment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Celular del responsable de la tienda (2026-12-07).
 *
 * Es el número al que ebaemy avisa de lo que falla en la tienda (comprobantes
 * rechazados, certificado por vencer, pedidos sin atender…). Se guarda en el
 * registro central del cliente (system.clients.phone_ws), el mismo que usan
 * los avisos del marketplace y las órdenes de pago. Mientras falte, el panel
 * muestra una ventana que no se puede cerrar (partials/owner_phone_modal).
 */
class OwnerPhoneController extends Controller
{
    /** Usuario de soporte de ebaemy: entra a todas las tiendas y no es el dueño. */
    public const SUPPORT_EMAIL = 'admin@ebaemy.com';

    /** ¿Hay que pedirle el celular a este usuario en esta tienda? (cacheado 10 min) */
    public static function mustAsk(): bool
    {
        $user = auth()->user();
        if (!$user || ($user->type ?? null) !== 'admin' || strcasecmp((string) $user->email, self::SUPPORT_EMAIL) === 0) {
            return false;
        }
        $hostnameId = optional(app(Environment::class)->hostname())->id;
        if (!$hostnameId) {
            return false;
        }

        return Cache::remember(self::cacheKey($hostnameId), 600, function () use ($hostnameId) {
            try {
                $client = Client::where('hostname_id', $hostnameId)->first();

                return $client && !self::isMobile((string) $client->phone_ws);
            } catch (\Throwable $e) {
                return false; // nunca bloquear el panel por un fallo de la base central
            }
        });
    }

    public function store(Request $request)
    {
        $data = $request->validate(['phone' => 'required|string|max:20']);
        $digits = preg_replace('/\D+/', '', $data['phone']);
        if (strlen($digits) === 11 && str_starts_with($digits, '51')) {
            $digits = substr($digits, 2);
        }
        if (!self::isMobile($digits)) {
            return response()->json(['success' => false, 'message' => 'Escribe un celular de 9 dígitos que empiece con 9.'], 422);
        }

        $hostnameId = optional(app(Environment::class)->hostname())->id;
        $client = $hostnameId ? Client::where('hostname_id', $hostnameId)->first() : null;
        if (!$client) {
            return response()->json(['success' => false, 'message' => 'No se encontró la tienda.'], 404);
        }

        $client->phone_ws = $digits;
        $client->save();
        Cache::forget(self::cacheKey($hostnameId));

        // Confirmación por WhatsApp: así el dueño sabe que el número funciona.
        try {
            app(WhatsAppSystemService::class)->send(
                '51' . $digits,
                "Hola 👋 Te escribo de ebaemy.\n\nGuardamos este número como el WhatsApp del responsable de " . optional(app(Environment::class)->hostname())->fqdn . ". Por aquí te avisaremos si algo en tu tienda necesita tu atención.\n\nCualquier duda me escribes por aquí.",
                $hostnameId,
                $client->name,
                'owner_phone'
            );
        } catch (\Throwable $e) {
            Log::warning('[OwnerPhone] confirmación: ' . $e->getMessage());
        }

        return response()->json(['success' => true, 'message' => 'Listo, guardamos tu celular.']);
    }

    public static function isMobile(string $raw): bool
    {
        $d = preg_replace('/\D+/', '', $raw);
        if (strlen($d) === 11 && str_starts_with($d, '51')) {
            $d = substr($d, 2);
        }

        return (bool) preg_match('/^9\d{8}$/', $d);
    }

    private static function cacheKey(int $hostnameId): string
    {
        return 'owner_phone_missing_' . $hostnameId;
    }
}
