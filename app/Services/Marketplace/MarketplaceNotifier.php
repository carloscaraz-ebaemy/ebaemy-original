<?php

namespace App\Services\Marketplace;

use App\Jobs\Marketplace\SendMarketplaceNotification;
use App\Models\System\Configuration as SystemConfiguration;
use App\Models\System\MarketplaceNotification;
use App\Models\System\MarketplaceOrder;
use App\Models\System\MarketplaceOrderItem;
use App\Models\System\TenantMarketplaceOrder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Todos los avisos del pedido del marketplace salen de aquí.
 *
 * Compone el texto (WhatsApp) y el correo de cada situación y lo ENCOLA en
 * SendMarketplaceNotification, que lo manda desde la plataforma y lo anota
 * en marketplace_notifications. Nada se envía en línea: el checkout y el
 * dispatcher ya no esperan al SMTP.
 *
 * Situaciones:
 *   - nuevo pedido → tienda (con enlace «Confirmar / No tengo stock»)
 *   - confirmación → comprador (enlace con token a su pedido)
 *   - recordatorio → tienda (2 h, 24 h, 72 h)
 *   - alerta → SuperAdmin (24 h sin atender)
 *   - «la tienda no respondió» → comprador (72 h)
 *   - vencido (7 días) → tienda y comprador
 *   - cambio de estado en la tienda → comprador (confirmado, preparando,
 *     enviado con guía, entregado, anulado)
 */
class MarketplaceNotifier
{
    // ── Tienda ─────────────────────────────────────────────────────────────

    public function newOrderToStore(MarketplaceOrder $order, TenantMarketplaceOrder $sub, Collection $items, float $total, float $discount, array $contact): void
    {
        $this->ensureConfirmToken($sub);

        $titleSummary = $items->count() === 1
            ? mb_substr((string) $items->first()->title, 0, 60)
            : $items->count() . ' productos';

        $msg  = "🛍️ *Nuevo pedido de ebaemy.com* {$order->order_number}\n\n";
        $msg .= "🛒 {$titleSummary}\n";
        if ($discount > 0) {
            $msg .= "🏷️ Descuento aplicado: -S/ " . number_format($discount, 2) . "\n";
        }
        $msg .= "💰 El cliente paga: *S/ " . number_format($total, 2) . "*\n";
        $msg .= "💳 El pago lo coordinas tú con el cliente (no pasa por ebaemy).\n\n";
        $msg .= "👤 Cliente: *{$order->customer_name}*\n";
        $msg .= "📱 {$order->customer_phone}\n";
        if ($order->customer_email) $msg .= "✉️ {$order->customer_email}\n";
        if ($order->delivery_address) {
            $addr = $order->delivery_address;
            if ($order->delivery_district) $addr .= ' — ' . $order->delivery_district;
            $msg .= "📍 " . mb_substr($addr, 0, 120) . "\n";
        }
        $msg .= "\n✅ Confirma en un toque (o avisa si no tienes stock):\n" . $this->confirmUrl($sub) . "\n";
        $msg .= "\nTu panel: https://{$contact['fqdn']}/orders";

        $this->queue([
            'audience' => MarketplaceNotification::AUDIENCE_STORE,
            'kind'     => 'new_order',
            'order_id' => $order->id,
            'sub_id'   => $sub->id,
            'phone'    => $contact['phone'] ?? null,
            'text'     => $msg,
            'email'    => $contact['email'] ?? null,
            'mail'     => ['type' => 'tenant_order'],
        ]);
    }

    public function storeReminder(MarketplaceOrder $order, TenantMarketplaceOrder $sub, array $contact, int $n, int $hours): void
    {
        $this->ensureConfirmToken($sub);
        $items = $this->itemsOf($order, $sub);

        $msg  = "⏰ *Pedido de ebaemy.com sin atender* {$order->order_number}\n\n";
        $msg .= "Llegó hace " . $this->horas($hours) . " y sigue en «Por confirmar».\n";
        $msg .= "Si en 7 días no lo confirmas o lo anulas, se anula solo y el stock vuelve.\n\n";
        $msg .= "🛒 {$items->count()} producto" . ($items->count() === 1 ? '' : 's') . " · *S/ " . number_format((float) $sub->subtotal, 2) . "*\n";
        $msg .= "👤 {$order->customer_name} · 📱 {$order->customer_phone}\n\n";
        $msg .= "✅ Confirmar o anular en un toque:\n" . $this->confirmUrl($sub) . "\n";
        $msg .= "\nTu panel: https://{$contact['fqdn']}/orders";

        $this->queue([
            'audience' => MarketplaceNotification::AUDIENCE_STORE,
            'kind'     => 'reminder',
            'order_id' => $order->id,
            'sub_id'   => $sub->id,
            'phone'    => $contact['phone'] ?? null,
            'text'     => $msg,
            'email'    => $contact['email'] ?? null,
            'mail'     => ['type' => 'tenant_order', 'reminder' => true, 'reminder_number' => $n],
        ]);
    }

    public function storeExpired(MarketplaceOrder $order, TenantMarketplaceOrder $sub, array $contact): void
    {
        $msg  = "❌ *Pedido anulado por falta de atención* {$order->order_number}\n\n";
        $msg .= "Pasaron 7 días sin que lo confirmaras ni lo anularas, así que ebaemy lo anuló y el stock reservado volvió a tu tienda.\n";
        $msg .= "El cliente ya fue avisado.\n\n";
        $msg .= "Para que no vuelva a pasar, revisa tu panel cuando llegue un pedido: https://{$contact['fqdn']}/orders";

        $this->queue([
            'audience' => MarketplaceNotification::AUDIENCE_STORE,
            'kind'     => 'expired',
            'order_id' => $order->id,
            'sub_id'   => $sub->id,
            'phone'    => $contact['phone'] ?? null,
            'text'     => $msg,
            'email'    => $contact['email'] ?? null,
            'mail'     => ['type' => 'notice',
                'subject' => "Pedido {$order->order_number} anulado por falta de atención",
                'title'   => 'Se anuló un pedido de ebaemy.com',
                'lines'   => [
                    "El pedido {$order->order_number} pasó 7 días en «Por confirmar» sin que lo confirmaras ni lo anularas.",
                    'ebaemy lo anuló y el stock reservado volvió a tu tienda. El cliente ya fue avisado.',
                ],
                'cta_text' => 'Ver mis pedidos',
                'cta_url'  => 'https://' . $contact['fqdn'] . '/orders',
            ],
        ]);
    }

    // ── Comprador ──────────────────────────────────────────────────────────

    public function confirmationToBuyer(MarketplaceOrder $order): void
    {
        $url = $order->publicUrl();
        $msg  = "✅ *Recibimos tu pedido {$order->order_number}* en ebaemy.com\n\n";
        $msg .= "La tienda te escribirá para coordinar el pago y la entrega.\n";
        $msg .= "Aquí puedes ver tu pedido y cómo pagar, desde cualquier celular:\n{$url}";

        $this->queue([
            'audience' => MarketplaceNotification::AUDIENCE_BUYER,
            'kind'     => 'confirmation',
            'order_id' => $order->id,
            'phone'    => $this->buyerPhone($order),
            'text'     => $msg,
            'email'    => $order->customer_email ?: null,
            'mail'     => ['type' => 'buyer_confirmation'],
        ]);
    }

    public function buyerStoreSilent(MarketplaceOrder $order, TenantMarketplaceOrder $sub): void
    {
        $tienda = $this->storeName($sub);
        $url = $order->publicUrl();
        $msg  = "⏳ *Tu pedido {$order->order_number}*\n\n";
        $msg .= "La tienda {$tienda} todavía no confirmó tu pedido. Ya le insistimos.\n";
        $msg .= "Si en 7 días no lo confirma, se anula solo y no tienes que hacer nada.\n";
        $msg .= "Puedes escribirle directo desde tu pedido:\n{$url}";

        $this->queue([
            'audience' => MarketplaceNotification::AUDIENCE_BUYER,
            'kind'     => 'sla_buyer',
            'order_id' => $order->id,
            'sub_id'   => $sub->id,
            'phone'    => $this->buyerPhone($order),
            'text'     => $msg,
            'email'    => $order->customer_email ?: null,
            'mail'     => ['type' => 'notice',
                'subject' => "Tu pedido {$order->order_number}: la tienda aún no confirmó",
                'title'   => 'La tienda todavía no confirmó tu pedido',
                'lines'   => [
                    "La tienda {$tienda} aún no confirmó tu pedido {$order->order_number}. Ya le insistimos de nuestra parte.",
                    'Si en 7 días no lo confirma, el pedido se anula solo y no tienes que hacer nada. También puedes escribirle directo desde tu pedido.',
                ],
                'cta_text' => 'Ver mi pedido',
                'cta_url'  => $url,
            ],
        ]);
    }

    public function buyerExpired(MarketplaceOrder $order, TenantMarketplaceOrder $sub): void
    {
        $tienda = $this->storeName($sub);
        $url = $order->publicUrl();
        $msg  = "❌ *Tu pedido {$order->order_number} fue anulado*\n\n";
        $msg .= "La tienda {$tienda} no lo confirmó en 7 días, así que lo anulamos. Si ya habías pagado algo, escríbenos a soporte@ebaemy.com.\n";
        $msg .= "Puedes volver a pedirlo en otra tienda: https://ebaemy.com/marketplace";

        $this->queue([
            'audience' => MarketplaceNotification::AUDIENCE_BUYER,
            'kind'     => 'expired',
            'order_id' => $order->id,
            'sub_id'   => $sub->id,
            'phone'    => $this->buyerPhone($order),
            'text'     => $msg,
            'email'    => $order->customer_email ?: null,
            'mail'     => ['type' => 'notice',
                'subject' => "Tu pedido {$order->order_number} fue anulado",
                'title'   => 'Anulamos tu pedido',
                'lines'   => [
                    "La tienda {$tienda} no confirmó tu pedido {$order->order_number} en 7 días, así que lo anulamos.",
                    'Si ya habías pagado algo, escríbenos a soporte@ebaemy.com y lo resolvemos.',
                ],
                'cta_text' => 'Ver mi pedido',
                'cta_url'  => $url,
            ],
        ]);
    }

    /** La tienda movió el pedido: confirmado, preparando, enviado, entregado o anulado. */
    public function buyerStatus(MarketplaceOrder $order, TenantMarketplaceOrder $sub, int $status, ?string $trackingUrl = null, ?string $trackingCode = null): void
    {
        $tienda = $this->storeName($sub);
        $url = $order->publicUrl();
        [$kind, $title, $line] = match ($status) {
            2 => ['status_confirmed', "✅ {$tienda} confirmó tu pedido", 'Ya puedes pagar como indica la tienda, si aún no lo hiciste. Guarda la constancia.'],
            3 => ['status_preparing', "📦 {$tienda} está preparando tu pedido", 'Te avisamos cuando salga.'],
            4 => ['status_shipped',   "🚚 Tu pedido ya salió de {$tienda}", $trackingCode ? "Guía {$trackingCode}." : 'Ya está en camino.'],
            5 => ['status_cancelled', "❌ {$tienda} anuló tu pedido", 'Si ya habías pagado algo, escribe a la tienda o a soporte@ebaemy.com.'],
            6 => ['status_delivered', "🎉 Tu pedido de {$tienda} fue entregado", 'Tienes 7 días para cambios por falla o error. Gracias por comprar en ebaemy.'],
            default => [null, null, null],
        };
        if (!$kind) return;

        $msg = "*{$title}* ({$order->order_number})\n\n{$line}\n";
        if ($status === 4 && $trackingUrl) $msg .= "Seguimiento: {$trackingUrl}\n";
        $msg .= "\nTu pedido: {$url}";

        $this->queue([
            'audience' => MarketplaceNotification::AUDIENCE_BUYER,
            'kind'     => $kind,
            'order_id' => $order->id,
            'sub_id'   => $sub->id,
            'phone'    => $this->buyerPhone($order),
            'text'     => $msg,
            'email'    => $order->customer_email ?: null,
            'mail'     => ['type' => 'notice',
                'subject'  => Str::of($title)->replaceMatches('/^\S+\s/', '')->toString() . " · {$order->order_number}",
                'title'    => $title,
                'lines'    => array_values(array_filter([$line, $status === 4 && $trackingUrl ? "Seguimiento: {$trackingUrl}" : null])),
                'cta_text' => 'Ver mi pedido',
                'cta_url'  => $url,
            ],
        ]);
    }

    // ── Política de envío (enforce-shipping) ───────────────────────────────

    public function storeShippingMissing(\App\Models\System\Client $client, array $contact, int $listings, int $graceDays, ?int $restan): void
    {
        $fqdn = $contact['fqdn'] ?: ($client->hostname->fqdn ?? '');
        $url  = 'https://' . $fqdn . '/items_ecommerce?envios=1';
        $plazo = $restan === null
            ? "Tienes {$graceDays} días para confirmarla."
            : ($restan <= 0 ? 'El plazo ya venció: tus productos se pausarán en ebaemy.com si no la confirmas.'
                : ($restan <= 1 ? 'Mañana se pausan tus productos en ebaemy.com si no la confirmas.' : "Quedan {$restan} días antes de que se pausen."));
        $msg  = "🚚 *Tus {$listings} productos en ebaemy.com no tienen política de envío*\n\n";
        $msg .= "El comprador no sabe cuánto cuesta ni cuándo llega, y Google no acepta el catálogo sin envío. Se confirma una sola vez (Lima, provincias, recojo) y tarda 2 minutos.\n";
        $msg .= "{$plazo}\n\n👉 {$url}";

        $this->queue([
            'audience' => MarketplaceNotification::AUDIENCE_STORE,
            'kind'     => 'shipping_missing',
            'phone'    => $contact['phone'] ?? null,
            'text'     => $msg,
            'email'    => $contact['email'] ?? null,
            'mail'     => ['type' => 'notice',
                'subject'  => 'Confirma cómo envías: tus productos en ebaemy.com lo necesitan',
                'title'    => "Tus {$listings} productos en ebaemy.com no tienen política de envío",
                'lines'    => ['El comprador no sabe cuánto cuesta ni cuándo llega el envío, y Google no acepta el catálogo sin esa información.', 'Se confirma una sola vez (Lima, provincias y recojo) y tarda dos minutos.', $plazo],
                'cta_text' => 'Confirmar envíos',
                'cta_url'  => $url,
            ],
        ]);
    }

    public function storePaused(\App\Models\System\Client $client, array $contact, int $listings): void
    {
        $fqdn = $contact['fqdn'] ?: ($client->hostname->fqdn ?? '');
        $url  = 'https://' . $fqdn . '/items_ecommerce?envios=1';
        $msg  = "⏸️ *Tus {$listings} productos en ebaemy.com quedaron pausados*\n\n";
        $msg .= "Pasó el plazo sin confirmar la política de envío. En cuanto la confirmes, vuelven a publicarse solos en menos de 30 minutos.\n\n👉 {$url}";

        $this->queue([
            'audience' => MarketplaceNotification::AUDIENCE_STORE,
            'kind'     => 'shipping_paused',
            'phone'    => $contact['phone'] ?? null,
            'text'     => $msg,
            'email'    => $contact['email'] ?? null,
            'mail'     => ['type' => 'notice',
                'subject'  => 'Tus productos en ebaemy.com quedaron pausados',
                'title'    => "Tus {$listings} productos en ebaemy.com quedaron pausados",
                'lines'    => ['Pasó el plazo sin confirmar la política de envío.', 'En cuanto la confirmes, vuelven a publicarse solos en menos de 30 minutos.'],
                'cta_text' => 'Confirmar envíos',
                'cta_url'  => $url,
            ],
        ]);
    }

    // ── Postventa (reclamos y devoluciones) ────────────────────────────────

    public function claimToStore(\App\Models\System\MarketplaceClaim $claim, MarketplaceOrder $order, ?TenantMarketplaceOrder $sub, ?array $contact): void
    {
        if (!$contact) {
            return;
        }
        $tipo = $claim->typeLabel();
        $msg  = "⚠️ *Problema reportado en el pedido {$order->order_number}*\n\n";
        $msg .= "Tipo: {$tipo}\n";
        $msg .= "Cliente: {$order->customer_name} · 📱 " . ($claim->contact_phone ?: $order->customer_phone) . "\n";
        if ($claim->contact_email) $msg .= "✉️ {$claim->contact_email}\n";
        $msg .= "\n«" . mb_substr($claim->description, 0, 600) . "»\n\n";
        $msg .= "Respóndele hoy. ebaemy también recibió copia. Tu panel: https://{$contact['fqdn']}/orders";

        $this->queue([
            'audience' => MarketplaceNotification::AUDIENCE_STORE,
            'kind'     => 'claim',
            'order_id' => $order->id,
            'sub_id'   => $sub?->id,
            'phone'    => $contact['phone'] ?? null,
            'text'     => $msg,
            'email'    => $contact['email'] ?? null,
            'mail'     => ['type' => 'notice',
                'subject'  => "Problema reportado en el pedido {$order->order_number}",
                'title'    => "El cliente reportó un problema: {$tipo}",
                'lines'    => ["Pedido {$order->order_number} · {$order->customer_name} · " . ($claim->contact_phone ?: $order->customer_phone) . ($claim->contact_email ? ' · ' . $claim->contact_email : ''), $claim->description, 'Respóndele hoy. ebaemy también recibió copia.'],
                'cta_text' => 'Ver mis pedidos',
                'cta_url'  => 'https://' . $contact['fqdn'] . '/orders',
            ],
        ]);
    }

    public function claimToBuyer(\App\Models\System\MarketplaceClaim $claim, MarketplaceOrder $order): void
    {
        $url = $order->publicUrl();
        $msg = "✅ *Recibimos tu reporte del pedido {$order->order_number}*\n\nLa tienda y ebaemy ya están avisados. Te responderán por WhatsApp o correo. Si en 48 h no tienes respuesta, escribe a soporte@ebaemy.com.\n\nTu pedido: {$url}";

        $this->queue([
            'audience' => MarketplaceNotification::AUDIENCE_BUYER,
            'kind'     => 'claim_ack',
            'order_id' => $order->id,
            'phone'    => $this->digitsPhone($claim->contact_phone ?: $order->customer_phone),
            'text'     => $msg,
            'email'    => $claim->contact_email ?: ($order->customer_email ?: null),
            'mail'     => ['type' => 'notice',
                'subject'  => "Recibimos tu reporte del pedido {$order->order_number}",
                'title'    => 'Recibimos tu reporte',
                'lines'    => ['La tienda y ebaemy ya están avisados. Te responderán por WhatsApp o correo.', 'Si en 48 horas no tienes respuesta, escribe a soporte@ebaemy.com.'],
                'cta_text' => 'Ver mi pedido',
                'cta_url'  => $url,
            ],
        ]);
    }

    private function digitsPhone(?string $raw): ?string
    {
        $d = preg_replace('/\D+/', '', (string) $raw);
        if (strlen($d) === 9 && $d[0] === '9') $d = '51' . $d;
        return strlen($d) >= 11 ? $d : null;
    }

    // ── SuperAdmin ─────────────────────────────────────────────────────────

    public function adminAlert(string $kind, string $title, array $lines, ?MarketplaceOrder $order = null, ?TenantMarketplaceOrder $sub = null): void
    {
        $phone = $this->adminPhone();
        $email = config('marketplace.admin_email') ?: null;
        if (!$phone && !$email) {
            return;
        }
        $panel = url('/admin/marketplace/orders' . ($order ? '/' . $order->id : ''));
        $msg = "🔔 *{$title}*\n\n" . implode("\n", $lines) . "\n\n{$panel}";

        $this->queue([
            'audience' => MarketplaceNotification::AUDIENCE_ADMIN,
            'kind'     => $kind,
            'order_id' => $order?->id,
            'sub_id'   => $sub?->id,
            'phone'    => $phone,
            'text'     => $msg,
            'email'    => $email,
            'mail'     => ['type' => 'notice', 'subject' => $title, 'title' => $title, 'lines' => $lines,
                           'cta_text' => 'Abrir en el panel', 'cta_url' => $panel],
        ]);
    }

    // ── Utilidades ─────────────────────────────────────────────────────────

    public function confirmUrl(TenantMarketplaceOrder $sub): string
    {
        $this->ensureConfirmToken($sub);
        return url('/marketplace/tienda/pedido/' . $sub->id . '/' . $sub->confirm_token);
    }

    public function ensureConfirmToken(TenantMarketplaceOrder $sub): void
    {
        if (empty($sub->confirm_token)) {
            $sub->confirm_token = Str::random(40);
            try {
                TenantMarketplaceOrder::where('id', $sub->id)->update(['confirm_token' => $sub->confirm_token]);
            } catch (\Throwable $_) {
                // Columna sin migrar: el enlace no se podrá validar hasta migrar.
            }
        }
    }

    private function queue(array $spec): void
    {
        if (empty($spec['phone']) && empty($spec['email'])) {
            // Sin destinatario no hay job, pero queda constancia de que no
            // había a quién avisar: es un dato de salud de la tienda.
            try {
                MarketplaceNotification::create([
                    'marketplace_order_id'        => $spec['order_id'] ?? null,
                    'tenant_marketplace_order_id' => $spec['sub_id'] ?? null,
                    'audience'                    => $spec['audience'],
                    'kind'                        => $spec['kind'],
                    'channel'                     => 'whatsapp',
                    'status'                      => 'skipped',
                    'error'                       => 'Sin teléfono ni correo del destinatario',
                ]);
            } catch (\Throwable $_) {}
            return;
        }
        SendMarketplaceNotification::dispatch($spec)->onQueue('default');
    }

    private function itemsOf(MarketplaceOrder $order, TenantMarketplaceOrder $sub): Collection
    {
        return MarketplaceOrderItem::where('marketplace_order_id', $order->id)
            ->where('hostname_id', $sub->hostname_id)->get();
    }

    private function storeName(TenantMarketplaceOrder $sub): string
    {
        $fqdn = (string) $sub->tenant_fqdn;
        return $fqdn ? explode('.', $fqdn)[0] : 'la tienda';
    }

    private function buyerPhone(MarketplaceOrder $order): ?string
    {
        $d = preg_replace('/\D+/', '', (string) $order->customer_phone);
        if (strlen($d) === 9 && $d[0] === '9') $d = '51' . $d;
        return strlen($d) >= 11 ? $d : null;
    }

    /**
     * Número que recibe los avisos del SuperAdmin, en este orden:
     * MARKETPLACE_ADMIN_PHONE → el de /admin/whatsapp → el WhatsApp del
     * perfil del administrador → el WhatsApp del footer del marketplace.
     */
    public function adminPhone(): ?string
    {
        $cfg = SystemConfiguration::firstCached();
        $candidatos = [
            config('marketplace.admin_phone'),
            $cfg->marketplace_admin_phone ?? null,
        ];
        try {
            $admin = \App\Models\System\User::query()->orderBy('id')->first();
            $candidatos[] = $admin->whatsapp_number ?? null;
            $candidatos[] = $admin->phone ?? null;
        } catch (\Throwable $_) {}
        $candidatos[] = $cfg->marketplace_whatsapp_url ?? null;

        foreach ($candidatos as $raw) {
            $d = preg_replace('/\D+/', '', (string) $raw);
            if (strlen($d) === 9 && $d[0] === '9') $d = '51' . $d;
            if (strlen($d) >= 11) return $d;
        }
        return null;
    }

    /**
     * Aviso al SuperAdmin de cada pedido nuevo: uno por tienda, para saber
     * qué tienda recibió qué y si a la tienda le llegó el aviso.
     */
    public function newOrderToAdmin(MarketplaceOrder $order, TenantMarketplaceOrder $sub, Collection $items, float $total, array $contact, bool $prueba = false): void
    {
        $cfg = SystemConfiguration::firstCached();
        if (!$prueba && isset($cfg->marketplace_admin_order_alerts) && !$cfg->marketplace_admin_order_alerts) {
            return;
        }
        $phone = $this->adminPhone();
        if (!$phone) {
            return;
        }

        $tienda = $this->storeName($sub);
        $lista = $items->take(5)->map(fn ($i) => '• ' . (int) ($i->quantity ?? 1) . ' × ' . mb_substr((string) $i->title, 0, 50))->implode("\n");
        if ($items->count() > 5) $lista .= "\n• y " . ($items->count() - 5) . ' más';

        $msg  = ($prueba ? "🧪 *PRUEBA* — así llegará cada pedido\n\n" : '');
        $msg .= "🛍️ *La tienda {$tienda} tiene un pedido nuevo*\n";
        $msg .= "Pedido {$order->order_number}" . ($sub->tenant_fqdn ? " · {$sub->tenant_fqdn}" : '') . "\n\n";
        $msg .= $lista . "\n";
        $msg .= "💰 Total: *S/ " . number_format($total, 2) . "*\n\n";
        $msg .= "👤 {$order->customer_name}";
        if ($order->delivery_district) $msg .= " · {$order->delivery_district}";
        $msg .= "\n";
        $msg .= !empty($contact['phone'])
            ? "📣 Se avisó a la tienda por WhatsApp.\n"
            : "⚠️ La tienda NO tiene WhatsApp registrado: avísale tú.\n";
        $msg .= "\n" . url('/admin/marketplace/orders/' . $order->id);

        $this->queue([
            'audience' => MarketplaceNotification::AUDIENCE_ADMIN,
            'kind'     => $prueba ? 'admin_new_order_test' : 'admin_new_order',
            'order_id' => $order->id,
            'sub_id'   => $sub->id,
            'phone'    => $phone,
            'text'     => $msg,
        ]);
    }

    private function horas(int $h): string
    {
        if ($h < 48) return $h . ' horas';
        return intdiv($h, 24) . ' días';
    }
}
