<?php

namespace App\Console\Commands;

use App\Models\System\Client;
use App\Models\System\MarketplaceListing;
use App\Services\Marketplace\MarketplaceNotifier;
use App\Services\Marketplace\StoreContactResolver;
use Hyn\Tenancy\Environment;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Publicar en ebaemy.com exige la política de envío confirmada (costo y
 * plazo). El gate se aplica al publicar, pero dos tiendas (157 productos)
 * publicaron antes de que existiera y nada las repausaba: el comprador no
 * sabe cuánto cuesta el envío y Google rechaza el feed sin envío.
 *
 * Este comando (diario) avisa a la tienda y, pasado el plazo de gracia
 * (config marketplace.shipping_grace_days, 7), pausa sus listings hasta que
 * confirme. El sync del catálogo respeta la pausa (MarketplaceListingSyncService
 * consulta graceExpired()). Al confirmar envíos, el siguiente sync
 * los reactiva.
 */
class MarketplaceEnforceShipping extends Command
{
    protected $signature = 'marketplace:enforce-shipping {--dry-run : Solo lista lo que haría}';
    protected $description = 'Avisa y, tras el plazo de gracia, pausa los listings de tiendas sin política de envío confirmada';

    /**
     * Primer aviso a la tienda (inicio del plazo de gracia), o null. Vive en
     * clients.mp_shipping_grace_started_at: en Cache se perdía porque el
     * prefijo cambia al entrar y salir de cada tenant.
     */
    public static function graceStartedAt(int $hostnameId): ?\Illuminate\Support\Carbon
    {
        try {
            $v = \Illuminate\Support\Facades\DB::connection('system')->table('clients')
                ->where('hostname_id', $hostnameId)->value('mp_shipping_grace_started_at');
            return $v ? \Illuminate\Support\Carbon::parse($v) : null;
        } catch (\Throwable $_) {
            return null;
        }
    }

    private static function setGrace(int $hostnameId, ?string $value): void
    {
        \Illuminate\Support\Facades\DB::connection('system')->table('clients')
            ->where('hostname_id', $hostnameId)->update(['mp_shipping_grace_started_at' => $value]);
    }

    /** ¿Venció el plazo de gracia de esta tienda? (lo consulta el sync). */
    public static function graceExpired(int $hostnameId): bool
    {
        $start = self::graceStartedAt($hostnameId);
        return $start !== null && $start->addDays((int) config('marketplace.shipping_grace_days', 7))->isPast();
    }

    public function handle(MarketplaceNotifier $notifier, StoreContactResolver $contacts): int
    {
        $dry = (bool) $this->option('dry-run');
        $graceDays = (int) config('marketplace.shipping_grace_days', 7);

        $hostnames = MarketplaceListing::where('is_active', 1)->where('status', 'active')
            ->whereNotNull('client_id') // tiendas propias; las externas (PRO 9) mandan su envío por API
            ->selectRaw('hostname_id, COUNT(*) n')->groupBy('hostname_id')->pluck('n', 'hostname_id');

        $tenancy = app(Environment::class);
        foreach ($hostnames as $hostnameId => $n) {
            $client = Client::with('hostname.website')->where('hostname_id', $hostnameId)->first();
            $website = $client->hostname->website ?? null;
            if (!$website) continue;
            $fqdn = $client->hostname->fqdn;

            $confirmed = null;
            try {
                $tenancy->tenant($website);
                $ship = app(\App\Services\Tenant\StoreShipping::class);
                $confirmed = !$ship->available() ? true : $ship->isConfirmed(); // sin columna = no se le exige
            } catch (\Throwable $e) {
                $this->warn("· {$fqdn}: no se pudo leer la política ({$e->getMessage()})");
                continue;
            } finally {
                $tenancy->tenant(null);
            }

            if ($confirmed) {
                if (self::graceStartedAt((int) $hostnameId)) {
                    if (!$dry) self::setGrace((int) $hostnameId, null);
                    $this->line("· {$fqdn}: ya confirmó envíos, plazo cerrado");
                }
                continue;
            }

            $start = self::graceStartedAt((int) $hostnameId);
            if (!$start) {
                $this->info("· {$fqdn}: {$n} listings sin política de envío → primer aviso, {$graceDays} días de gracia");
                if (!$dry) {
                    self::setGrace((int) $hostnameId, now()->toDateTimeString());
                    $notifier->storeShippingMissing($client, $contacts->resolve($client), (int) $n, $graceDays, null);
                }
                continue;
            }

            $vence = $start->copy()->addDays($graceDays);
            if ($vence->isFuture()) {
                $restan = (int) ceil(now()->diffInHours($vence) / 24);
                $this->line("· {$fqdn}: en gracia, vence {$vence->toDateString()} ({$restan} día(s))");
                // Recordatorio a mitad y a un día del vencimiento.
                if (!$dry && in_array($restan, [max(1, intdiv($graceDays, 2)), 1], true)) {
                    $notifier->storeShippingMissing($client, $contacts->resolve($client), (int) $n, $graceDays, $restan);
                }
                continue;
            }

            // Seguro: no se pausa a quien no recibió NINGÚN aviso entregado
            // (SMTP caído o WhatsApp de plataforma sin configurar). En ese caso
            // se alerta al SuperAdmin y se vuelve a intentar mañana.
            $contact = $contacts->resolve($client);
            $avisado = \App\Models\System\MarketplaceNotification::where('kind', 'shipping_missing')
                ->where('status', 'sent')
                ->whereIn('recipient', array_values(array_filter([$contact['phone'] ?? null, $contact['email'] ?? null])))
                ->exists();
            if (!$avisado) {
                $this->warn("· {$fqdn}: gracia vencida pero ningún aviso llegó (canales caídos): NO se pausa, se alerta al SuperAdmin");
                if (!$dry) {
                    $notifier->adminAlert('shipping_enforce_blocked', "No se pudo avisar a {$fqdn}: publica sin política de envío",
                        ["Venció la gracia de {$graceDays} días pero ningún WhatsApp ni correo le llegó (revisa /admin/whatsapp y el SMTP).", "Sus {$n} listings siguen activos hasta que un aviso le llegue."]);
                    $notifier->storeShippingMissing($client, $contact, (int) $n, $graceDays, 0);
                }
                continue;
            }

            $this->info("· {$fqdn}: gracia vencida → se pausan {$n} listings hasta que confirme envíos");
            if (!$dry) {
                MarketplaceListing::where('hostname_id', $hostnameId)->where('is_active', 1)->update(['is_active' => 0]);
                try { \App\Services\Marketplace\HomeShowcase::forget(); } catch (\Throwable $_) {}
                $notifier->storePaused($client, $contact, (int) $n);
                Log::warning('marketplace enforce-shipping: listings pausados', ['tenant' => $fqdn, 'n' => $n]);
            }
        }

        return 0;
    }
}
