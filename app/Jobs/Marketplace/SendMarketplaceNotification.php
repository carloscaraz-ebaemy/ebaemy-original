<?php

namespace App\Jobs\Marketplace;

use App\Mail\MarketplaceNoticeMail;
use App\Mail\MarketplaceOrderConfirmationMail;
use App\Mail\MarketplaceTenantOrderMail;
use App\Models\System\Client;
use App\Models\System\Configuration as SystemConfiguration;
use App\Models\System\MarketplaceNotification;
use App\Models\System\MarketplaceOrder;
use App\Models\System\MarketplaceOrderItem;
use App\Models\System\TenantMarketplaceOrder;
use App\Services\System\WhatsAppSystemService;
use Hyn\Tenancy\Environment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Manda UN aviso del marketplace por WhatsApp y/o correo y deja constancia
 * en marketplace_notifications.
 *
 * Corre en contexto SYSTEM (no es TenantAwareJob): el WhatsApp sale del
 * número de la plataforma (WhatsAppSystemService, Evolution propio) y el
 * correo del SMTP del sistema. Hasta hoy los avisos se mandaban desde el
 * contexto de la tienda, con el WhatsApp de la tienda —desconectado en las
 * 10— y de forma sincrónica en el POST del checkout.
 *
 * Fallback: si la plataforma no tiene WhatsApp configurado y el destinatario
 * es la TIENDA, se intenta con el WhatsApp de la propia tienda (lo que había
 * antes), para no perder lo poco que funcionaba.
 */
class SendMarketplaceNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $backoff = 60;

    /**
     * @param array $spec {
     *   audience: store|buyer|admin, kind: string,
     *   order_id: ?int, sub_id: ?int,
     *   phone: ?string, text: ?string,
     *   email: ?string, mail: ?array{type: tenant_order|buyer_confirmation|notice, ...}
     * }
     */
    public function __construct(public array $spec) {}

    public function handle(): void
    {
        $s = $this->spec;
        if (!empty($s['phone']) && !empty($s['text'])) {
            $this->sendWhatsApp($s);
        }
        if (!empty($s['email']) && !empty($s['mail'])) {
            $this->sendMail($s);
        }
    }

    private function sendWhatsApp(array $s): void
    {
        $log = $this->log($s, 'whatsapp', $s['phone']);
        try {
            $platform = app(WhatsAppSystemService::class);
            if ($platform->isConfigured()) {
                $ok = $platform->send($s['phone'], $s['text'], null, null, 'marketplace:' . $s['kind']);
                $log->update($ok
                    ? ['status' => 'sent', 'sent_at' => now()]
                    : ['status' => 'failed', 'error' => 'El gateway de la plataforma rechazó el envío (ver system_whatsapp_logs)']);
                return;
            }

            if (($s['audience'] ?? '') === MarketplaceNotification::AUDIENCE_STORE && !empty($s['sub_id'])) {
                $ok = $this->sendWithStoreWhatsApp((int) $s['sub_id'], $s['phone'], $s['text']);
                if ($ok === null) {
                    $log->update(['status' => 'skipped', 'error' => 'WhatsApp de plataforma sin configurar y la tienda tampoco tiene el suyo conectado']);
                } else {
                    $log->update($ok
                        ? ['status' => 'sent', 'sent_at' => now(), 'error' => 'Enviado con el WhatsApp de la tienda (plataforma sin configurar)']
                        : ['status' => 'failed', 'error' => 'El WhatsApp de la tienda falló (plataforma sin configurar)']);
                }
                return;
            }

            $log->update(['status' => 'skipped', 'error' => 'WhatsApp de plataforma sin configurar (/admin/whatsapp)']);
        } catch (\Throwable $e) {
            $log->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500)]);
            Log::warning('marketplace notification whatsapp failed', ['kind' => $s['kind'], 'error' => $e->getMessage()]);
        }
    }

    /** true/false = se intentó con el WhatsApp de la tienda; null = no estaba configurado. */
    private function sendWithStoreWhatsApp(int $subId, string $phone, string $text): ?bool
    {
        $sub = TenantMarketplaceOrder::find($subId);
        $client = $sub ? Client::with('hostname.website')->where('hostname_id', $sub->hostname_id)->first() : null;
        $website = $client->hostname->website ?? null;
        if (!$website) {
            return null;
        }
        $tenancy = app(Environment::class);
        $prev = $tenancy->tenant();
        try {
            $tenancy->tenant($website);
            $wa = app(\App\Services\Tenant\WhatsAppService::class);
            if (!$wa->isConfigured()) {
                return null;
            }
            return (bool) $wa->sendText($phone, $text);
        } finally {
            $tenancy->tenant($prev);
        }
    }

    private function sendMail(array $s): void
    {
        $log = $this->log($s, 'email', $s['email']);
        try {
            try { SystemConfiguration::setConfigSmtpMail(); } catch (\Throwable $_) {}
            $mailable = $this->buildMailable($s['mail'], $s);
            if (!$mailable) {
                $log->update(['status' => 'skipped', 'error' => 'No se pudo construir el correo (pedido borrado?)']);
                return;
            }
            Mail::to($s['email'])->send($mailable);
            $log->update(['status' => 'sent', 'sent_at' => now()]);
        } catch (\Throwable $e) {
            $log->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500)]);
            Log::warning('marketplace notification mail failed', ['kind' => $s['kind'], 'error' => $e->getMessage()]);
        }
    }

    private function buildMailable(array $m, array $s)
    {
        switch ($m['type'] ?? '') {
            case 'tenant_order':
                $sub = !empty($s['sub_id']) ? TenantMarketplaceOrder::find($s['sub_id']) : null;
                $order = $sub ? MarketplaceOrder::find($sub->marketplace_order_id) : null;
                if (!$sub || !$order) return null;
                $items = MarketplaceOrderItem::where('marketplace_order_id', $order->id)
                    ->where('hostname_id', $sub->hostname_id)->get();
                return new MarketplaceTenantOrderMail(
                    $order, $sub, $items, (float) $sub->subtotal, (string) $sub->tenant_fqdn,
                    (bool) ($m['reminder'] ?? false), (int) ($m['reminder_number'] ?? 0)
                );
            case 'buyer_confirmation':
                $order = !empty($s['order_id']) ? MarketplaceOrder::with(['items.listing', 'tenantOrders'])->find($s['order_id']) : null;
                return $order ? new MarketplaceOrderConfirmationMail($order) : null;
            case 'notice':
                return new MarketplaceNoticeMail(
                    (string) ($m['subject'] ?? 'ebaemy Marketplace'),
                    (string) ($m['title'] ?? ''),
                    (array) ($m['lines'] ?? []),
                    $m['cta_text'] ?? null,
                    $m['cta_url'] ?? null,
                    $m['footnote'] ?? null
                );
        }
        return null;
    }

    private function log(array $s, string $channel, ?string $recipient): MarketplaceNotification
    {
        return MarketplaceNotification::create([
            'marketplace_order_id'        => $s['order_id'] ?? null,
            'tenant_marketplace_order_id' => $s['sub_id'] ?? null,
            'audience'                    => $s['audience'] ?? 'store',
            'kind'                        => $s['kind'] ?? 'other',
            'channel'                     => $channel,
            'recipient'                   => $recipient ? mb_substr($recipient, 0, 190) : null,
            'status'                      => 'pending',
        ]);
    }
}
