<?php

namespace App\Services\Marketplace;

use App\Models\System\Client;
use Hyn\Tenancy\Environment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * A quién se le avisa en una tienda: WhatsApp y correo del dueño.
 *
 * Orden: `clients.phone_ws` / `clients.contact_email` (alta por
 * seller_applications) y, si faltan o son el alias genérico
 * admin@ebaemy.com, la «Información de contacto» que la tienda puso en su
 * configuración de ecommerce (`configuration_ecommerce`). Esa tabla vive
 * en la BD de la tienda, así que aquí se cambia el contexto y se restaura.
 *
 * Antes esta lógica estaba repetida en el dispatcher y en el recordatorio.
 */
class StoreContactResolver
{
    /** @return array{phone: ?string, email: ?string, fqdn: string} */
    public function resolve(Client $client): array
    {
        $client->loadMissing('hostname.website');
        $fqdn  = $client->hostname->fqdn ?? '';
        $phone = $this->digits($client->phone_ws ?? '');
        $email = $client->contact_email ?: ($client->email ?: null);

        $generic = $email && (
            stripos($email, 'admin@ebaemy.com') !== false
            || strtolower($email) === 'admin@' . strtolower($fqdn)
        );

        if (strlen($phone) < 9 || !$email || $generic) {
            $cfg = $this->tenantContact($client);
            if (strlen($phone) < 9 && !empty($cfg['phone'])) {
                $phone = $this->digits($cfg['phone']);
            }
            if ((!$email || $generic) && !empty($cfg['email'])
                && stripos($cfg['email'], 'admin@ebaemy.com') === false) {
                $email = $cfg['email'];
            }
        }

        return [
            'phone' => strlen($phone) >= 9 ? $phone : null,
            'email' => $email && !$generic ? $email : ($email ?: null),
            'fqdn'  => $fqdn,
        ];
    }

    private function tenantContact(Client $client): array
    {
        $website = $client->hostname->website ?? null;
        if (!$website) {
            return [];
        }
        $tenancy = app(Environment::class);
        $prev    = $tenancy->tenant();
        try {
            $tenancy->tenant($website);
            $cfg = DB::connection('tenant')->table('configuration_ecommerce')
                ->where('id', 1)
                ->first(['information_contact_email', 'phone_whatsapp', 'information_contact_phone']);
            if (!$cfg) {
                return [];
            }
            return [
                'email' => $cfg->information_contact_email ?: null,
                'phone' => $cfg->phone_whatsapp ?: ($cfg->information_contact_phone ?: null),
            ];
        } catch (\Throwable $e) {
            Log::info('StoreContactResolver: sin contacto de ecommerce', ['client' => $client->id, 'error' => $e->getMessage()]);
            return [];
        } finally {
            $tenancy->tenant($prev);
        }
    }

    private function digits(string $raw): string
    {
        $d = preg_replace('/\D+/', '', $raw);
        if (strlen($d) === 9 && $d[0] === '9') {
            $d = '51' . $d;
        }
        return $d;
    }
}
