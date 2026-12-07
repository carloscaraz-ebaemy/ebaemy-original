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
 * configuración de ecommerce (`configuration_ecommerce`) o el teléfono de su
 * establecimiento si es un celular. Esa tabla vive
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

        if (!$this->usable($phone) || !$email || $generic) {
            $cfg = $this->tenantContact($client);
            if (!$this->usable($phone) && !empty($cfg['phone'])) {
                $phone = $this->digits($cfg['phone']);
            }
            if ((!$email || $generic) && !empty($cfg['email'])
                && stripos($cfg['email'], 'admin@ebaemy.com') === false) {
                $email = $cfg['email'];
            }
        }

        return [
            'phone' => $this->usable($phone) ? $phone : null,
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
            // El primero que sirva para WhatsApp: el de la tienda virtual, su
            // teléfono de contacto y, al final, el teléfono del establecimiento
            // (muchas tiendas solo lo tienen ahí, 2026-12-07).
            $candidatos = [$cfg->phone_whatsapp ?? null, $cfg->information_contact_phone ?? null];
            try {
                foreach (DB::connection('tenant')->table('establishments')->pluck('telephone') as $tel) {
                    $candidatos[] = $tel;
                }
            } catch (\Throwable $e) {
                // sin establecimientos: se sigue con lo que haya
            }
            $phone = null;
            foreach ($candidatos as $c) {
                if ($c && $this->usable($this->digits((string) $c))) {
                    $phone = $c;
                    break;
                }
            }

            return [
                'email' => $cfg->information_contact_email ?: null,
                'phone' => $phone,
            ];
        } catch (\Throwable $e) {
            Log::info('StoreContactResolver: sin contacto de ecommerce', ['client' => $client->id, 'error' => $e->getMessage()]);
            return [];
        } finally {
            $tenancy->tenant($prev);
        }
    }

    /**
     * ¿Sirve para WhatsApp? Un fijo que empieza en 0 (el 01 505 5555 de la
     * plantilla de las tiendas nuevas) no es un celular.
     */
    private function usable(string $phone): bool
    {
        if (strlen($phone) < 9 || $phone[0] === '0') {
            return false;
        }
        // Números de relleno que quedan en plantillas y formularios de prueba.
        $core = substr($phone, -9);
        if (in_array($core, ['912345678', '987654321', '123456789', '999888777', '900000000'], true)
            || preg_match('/^(\d)\1{8}$/', $core)) {
            return false;
        }

        return true;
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
