<?php

namespace App\Http\Controllers\System;

use App\Http\Controllers\Controller;
use App\Models\System\Client;
use App\Models\System\Configuration as SystemConfiguration;
use App\Models\System\SystemWhatsAppLog;
use App\Services\Marketplace\StoreContactResolver;
use App\Services\System\WhatsAppSystemService;
use App\Services\Tenant\WhatsApp\Evolution\EvolutionClient;
use Hyn\Tenancy\Models\Hostname;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * SuperAdmin → módulo WhatsApp.
 *
 * Permite al admin del SaaS:
 *   - Elegir el proveedor del WhatsApp de la PLATAFORMA (QR propio, gateway
 *     Pro 8, Evolution externo, Meta Cloud o apagado) y vincular el número por QR
 *   - Enviar un mensaje de prueba
 *   - Notificar a un tenant individual (recordatorios, anuncios, soporte)
 *   - Consultar el historial de envíos
 *
 * NO usa WhatsAppService del tenant (ese resuelve driver por hostname).
 */
class WhatsAppSystemController extends Controller
{
    public function __construct(private WhatsAppSystemService $service) {}

    public function index()
    {
        $config = SystemConfiguration::first();
        $notifier = app(\App\Services\Marketplace\MarketplaceNotifier::class);

        return view('system.whatsapp.index', [
            'adminAlerts' => [
                'phone'      => $config->marketplace_admin_phone ?? null,
                'enabled'    => (bool) ($config->marketplace_admin_order_alerts ?? true),
                'resolved'   => $notifier->adminPhone(),
                'sender'     => $config->whatsapp_qr_phone ?? null,
                'senderOpen' => ($config->whatsapp_qr_state ?? null) === 'open',
                'ready'      => \Illuminate\Support\Facades\Schema::connection('system')->hasColumn('configurations', 'marketplace_admin_phone'),
            ],
        ]);
    }

    /** Número que recibe los avisos del SuperAdmin + interruptor de pedidos nuevos. */
    public function adminAlertsUpdate(Request $request)
    {
        $data = $request->validate([
            'marketplace_admin_phone'        => ['nullable', 'string', 'max:20', 'regex:/^[\d\s+()-]*$/'],
            'marketplace_admin_order_alerts' => 'nullable|boolean',
        ], ['marketplace_admin_phone.regex' => 'El número solo puede tener dígitos, espacios, + y guiones.']);

        $config = SystemConfiguration::first();
        $d = preg_replace('/\D+/', '', (string) ($data['marketplace_admin_phone'] ?? ''));
        if (strlen($d) === 9 && $d[0] === '9') $d = '51' . $d;
        if ($d !== '' && strlen($d) < 11) {
            return back()->withErrors(['marketplace_admin_phone' => 'Escribe el celular completo (9 dígitos, o con código de país).']);
        }
        $config->marketplace_admin_phone = $d ?: null;
        $config->marketplace_admin_order_alerts = $request->boolean('marketplace_admin_order_alerts');
        $config->save();
        \Cache::forget('system_config');

        return back()->with('admin_alerts_message', 'Guardado.');
    }

    /**
     * Manda AHORA el aviso de un pedido real reciente, marcado como PRUEBA,
     * al número de avisos. Sale por la cola, igual que los de verdad.
     */
    public function adminAlertsTest()
    {
        $notifier = app(\App\Services\Marketplace\MarketplaceNotifier::class);
        if (!$notifier->adminPhone()) {
            return back()->withErrors(['marketplace_admin_phone' => 'Primero guarda el número que recibe los avisos.']);
        }
        $sub = \App\Models\System\TenantMarketplaceOrder::query()->latest('id')->first();
        $order = $sub ? \App\Models\System\MarketplaceOrder::find($sub->marketplace_order_id) : null;
        if (!$order) {
            return back()->withErrors(['marketplace_admin_phone' => 'Aún no hay pedidos del marketplace para armar la prueba.']);
        }
        $items = \App\Models\System\MarketplaceOrderItem::where('marketplace_order_id', $order->id)
            ->where('hostname_id', $sub->hostname_id)->get();
        $total = (float) $items->sum('total');

        $notifier->newOrderToAdmin($order, $sub, $items, $total, ['phone' => true], true);

        return back()->with('admin_alerts_message', 'Prueba enviada a ••• ' . substr($notifier->adminPhone(), -4) . '. Debe llegar en unos segundos.');
    }

    public function data(): JsonResponse
    {
        $config = SystemConfiguration::first();
        $active = $this->service->driver($config);

        $drivers = [];
        foreach (WhatsAppSystemService::DRIVERS as $d) {
            $drivers[] = [
                'key'       => $d,
                'label'     => $this->service->label($d),
                'ready'     => $d === 'none' ? true : $this->service->ready($d, $config),
                'available' => $d === 'qr' ? $this->service->qrAvailable() : true,
            ];
        }

        return response()->json([
            'configured' => $this->service->isConfigured(),
            'active'     => $active,
            'chosen'     => $config->whatsapp_driver ?? null,
            'drivers'    => $drivers,
            'config' => [
                'qr_api_url'             => $config->qr_api_url ?? null,
                'qr_api_instance'        => $config->qr_api_instance ?? null,
                'has_token'              => !empty($config->qr_api_token),
                'qr_api_msg'             => $config->qr_api_msg ?? null,
                'whatsapp_meta_phone_id' => $config->whatsapp_meta_phone_id ?? null,
                'has_meta_token'         => !empty($config->whatsapp_meta_token),
            ],
            'stats' => [
                'today_sent'   => SystemWhatsAppLog::whereDate('created_at', today())->where('status', 'sent')->count(),
                'today_failed' => SystemWhatsAppLog::whereDate('created_at', today())->where('status', 'failed')->count(),
                'total'        => SystemWhatsAppLog::count(),
            ],
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'whatsapp_driver'        => 'nullable|in:auto,' . implode(',', WhatsAppSystemService::DRIVERS),
            'qr_api_url'             => 'nullable|url|max:255',
            'qr_api_token'           => 'nullable|string|max:500',
            'qr_api_instance'        => 'nullable|string|max:100',
            'qr_api_msg'             => 'nullable|string|max:1000',
            'whatsapp_meta_token'    => 'nullable|string|max:1000',
            'whatsapp_meta_phone_id' => 'nullable|string|max:60',
        ]);

        $config = SystemConfiguration::first();
        if (!$config) {
            return response()->json(['success' => false, 'message' => 'Configuración no inicializada'], 422);
        }

        if (array_key_exists('whatsapp_driver', $validated)) {
            $config->whatsapp_driver = ($validated['whatsapp_driver'] ?? 'auto') === 'auto' ? null : $validated['whatsapp_driver'];
        }
        foreach (['qr_api_url', 'qr_api_instance', 'qr_api_msg', 'whatsapp_meta_phone_id'] as $field) {
            if (array_key_exists($field, $validated)) {
                $config->{$field} = $validated[$field];
            }
        }
        // Los secretos solo se cambian si vino un valor: vacío = conservar el actual.
        foreach (['qr_api_token', 'whatsapp_meta_token'] as $secret) {
            if (!empty($validated[$secret])) {
                $config->{$secret} = $validated[$secret];
            }
        }
        $config->save();

        $driver = $this->service->driver($config);
        $ready = $driver !== 'none' && $this->service->ready($driver, $config);

        return response()->json([
            'success' => true,
            'message' => $driver === 'none'
                ? 'Guardado. El WhatsApp de la plataforma queda desactivado.'
                : ($ready
                    ? 'Guardado. Se envía por «' . $this->service->label($driver) . '».'
                    : 'Guardado, pero «' . $this->service->label($driver) . '» aún no está listo para enviar.'),
        ]);
    }

    // ── Número de la plataforma por QR (Evolution propio del servidor) ──

    public function qrEstado(): JsonResponse
    {
        if (!$this->service->qrAvailable()) {
            return response()->json(['available' => false, 'connected' => false]);
        }
        $c = SystemConfiguration::first();
        $conectado = $c->whatsapp_qr_state === 'open' && $c->whatsapp_qr_instance;

        if ($c->whatsapp_qr_instance) {
            try {
                $cli = new EvolutionClient();
                $r = $cli->state($c->whatsapp_qr_instance);
                $vivo = EvolutionClient::isConnected($r);
                if ($vivo && (!$conectado || !$c->whatsapp_qr_phone)) {
                    $o = $cli->owner($c->whatsapp_qr_instance);
                    $c->whatsapp_qr_phone = $o['phone'] ?: $c->whatsapp_qr_phone;
                    $c->whatsapp_qr_name = $o['name'] ?: $c->whatsapp_qr_name;
                    $c->whatsapp_qr_connected_at = $c->whatsapp_qr_connected_at ?: now();
                }
                $c->whatsapp_qr_state = $vivo ? 'open' : (data_get($r, 'instance.state') ?: data_get($r, 'state') ?: 'connecting');
                $c->save();
                $conectado = $vivo;
            } catch (\Throwable $e) {
                Log::warning('[WhatsAppPlataforma] estado: ' . $e->getMessage());
            }
        }

        return response()->json([
            'available' => true,
            'connected' => (bool) $conectado,
            'state'     => $c->whatsapp_qr_state,
            'phone'     => $c->whatsapp_qr_phone,
            'name'      => $c->whatsapp_qr_name,
            'since'     => $c->whatsapp_qr_connected_at ? (string) $c->whatsapp_qr_connected_at : null,
        ]);
    }

    public function qrConectar(): JsonResponse
    {
        if (!$this->service->qrAvailable()) {
            return response()->json(['success' => false, 'message' => 'El servidor no tiene Evolution API configurado (.env EVOLUTION_*).'], 422);
        }
        $c = SystemConfiguration::first();
        $instancia = WhatsAppSystemService::QR_INSTANCE;

        try {
            $cli = new EvolutionClient();
            $creada = $cli->createInstance($instancia);
            $qr = EvolutionClient::extractQr($creada) ?: EvolutionClient::extractQr($cli->qr($instancia));
        } catch (\Throwable $e) {
            Log::warning('[WhatsAppPlataforma] conectar: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'No se pudo iniciar la conexión: ' . $e->getMessage()], 502);
        }

        $c->whatsapp_qr_instance = $instancia;
        $c->whatsapp_qr_state = 'connecting';
        $c->whatsapp_qr_phone = null;
        $c->whatsapp_qr_name = null;
        $c->whatsapp_qr_connected_at = null;
        $c->save();

        return response()->json(['success' => true, 'qr' => $qr]);
    }

    /** El QR caduca cada ~40 s: la pantalla lo vuelve a pedir. */
    public function qrCodigo(): JsonResponse
    {
        $c = SystemConfiguration::first();
        if (!$this->service->qrAvailable() || !$c->whatsapp_qr_instance) {
            return response()->json(['success' => false, 'message' => 'Primero pulsa «Conectar con QR».'], 422);
        }
        try {
            return response()->json(['success' => true, 'qr' => EvolutionClient::extractQr((new EvolutionClient())->qr($c->whatsapp_qr_instance))]);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => 'No se pudo obtener el QR.'], 502);
        }
    }

    public function qrDesconectar(): JsonResponse
    {
        $c = SystemConfiguration::first();
        if ($this->service->qrAvailable() && $c->whatsapp_qr_instance) {
            try {
                (new EvolutionClient())->deleteInstance($c->whatsapp_qr_instance);
            } catch (\Throwable $e) {
                Log::warning('[WhatsAppPlataforma] desconectar: ' . $e->getMessage());
            }
        }
        $c->whatsapp_qr_instance = null;
        $c->whatsapp_qr_state = 'disconnected';
        $c->whatsapp_qr_phone = null;
        $c->whatsapp_qr_name = null;
        $c->whatsapp_qr_connected_at = null;
        $c->save();

        return response()->json(['success' => true, 'message' => 'WhatsApp de la plataforma desconectado.']);
    }

    public function test(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'phone'   => 'required|string|max:32',
            'message' => 'required|string|max:1000',
        ]);

        $ok = $this->service->send(
            phone: $validated['phone'],
            message: $validated['message'],
            tenantHostnameId: null,
            source: 'manual'
        );

        return response()->json([
            'success' => $ok,
            'message' => $ok ? 'Mensaje enviado' : 'Falló el envío: ' . ($this->service->lastError() ?: 'revisa el historial'),
        ]);
    }

    /**
     * Listar tenants disponibles para el dropdown del form "Notificar tenant".
     */
    public function tenants(StoreContactResolver $contacts): JsonResponse
    {
        // El teléfono sale de clients.phone_ws o, si falta, del contacto que la
        // tienda puso en su ecommerce. Antes se usaba clients.number, que es el
        // RUC/DNI: el mensaje iba a un número que no existe.
        $tenants = Hostname::with('website')
            ->whereHas('website')
            ->orderBy('fqdn')
            ->get(['id', 'fqdn', 'website_id'])
            ->map(function ($h) use ($contacts) {
                $client = Client::where('hostname_id', $h->id)->first();
                $phone = null;
                if ($client) {
                    try {
                        $phone = $contacts->resolve($client)['phone'];
                    } catch (\Throwable $e) {
                        $phone = null;
                    }
                }
                return [
                    'id'           => $h->id,
                    'fqdn'         => $h->fqdn,
                    'client_name'  => $client?->name,
                    'client_phone' => $phone,
                ];
            });

        return response()->json($tenants);
    }

    /**
     * Notificar a un tenant específico (envía al teléfono del cliente owner).
     */
    public function notifyTenant(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'hostname_id' => 'required|integer|exists:hostnames,id',
            'phone'       => 'required|string|max:32',
            'message'     => 'required|string|max:1000',
        ]);

        $hostname = Hostname::find($validated['hostname_id']);
        $client   = Client::where('hostname_id', $hostname->id)->first();

        $ok = $this->service->send(
            phone: $validated['phone'],
            message: $validated['message'],
            tenantHostnameId: $hostname->id,
            recipientName: $client?->name,
            source: 'tenant_notification'
        );

        return response()->json([
            'success' => $ok,
            'message' => $ok
                ? "Notificación enviada a {$hostname->fqdn}"
                : 'Falló el envío — revisa el log',
        ]);
    }

    public function logs(Request $request): JsonResponse
    {
        $logs = SystemWhatsAppLog::query()
            ->orderByDesc('created_at')
            ->limit(100)
            ->get();

        return response()->json($logs);
    }
}
