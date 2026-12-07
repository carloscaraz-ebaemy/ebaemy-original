<?php

namespace App\Services\System;

use App\Models\System\Client;
use App\Models\System\StoreAlert;
use App\Services\Marketplace\StoreContactResolver;

/**
 * Avisos a las tiendas por WhatsApp (2026-12-07).
 *
 * Toma los problemas que detecta «Salud de tiendas» (StoreHealth), los guarda
 * en store_alerts y le escribe a cada tienda UN mensaje con lo suyo:
 *
 *   - modo «digest» (9:00): todo lo pendiente que sea nuevo o haya empeorado.
 *   - modo «urgent» (cada hora, de 8 a 21): solo lo grave (comprobante
 *     rechazado por SUNAT, certificado a 7 días o vencido, WhatsApp de la
 *     tienda desvinculado).
 *
 * No repite: un aviso ya enviado solo vuelve a salir si su cifra sube, si
 * pasa de «aviso» a «grave», o, si sigue grave, una vez por semana.
 * Lo que ya avisa otro proceso (pedidos del marketplace, política de envío)
 * o es problema nuestro queda en el registro con notify = false.
 */
class StoreAlertService
{
    public const REMIND_BAD_DAYS = 7;

    /**
     * Avisos que se repiten aunque no empeoren (horas mínimas desde el último). El usuario pidió
     * (2026-12-07) recordar CADA DÍA a quien no conectó su WhatsApp por QR.
     */
    public const REMIND_HOURS = ['whatsapp_no_conectado' => 12];

    /** Qué gana la tienda al conectar su WhatsApp por QR (va en el mensaje). */
    public const WHATSAPP_BENEFITS = [
        'Envías la nota de venta, boleta o factura en PDF al WhatsApp de tu cliente con el botón «Enviar».',
        'Tus clientes reciben solos los avisos de su pedido: recibido, despachado (con su guía) y entregado.',
        'Te llega al momento el aviso de cada pedido nuevo de tu tienda y del marketplace.',
        'Puedes mandar campañas con tus productos y ofertas a tus clientes desde «Tienda Virtual» → «WhatsApp» → «Campañas».',
        'Todo sale desde tu propio número, con el nombre de tu tienda.',
    ];

    public function __construct(
        private StoreHealth $health,
        private StoreContactResolver $contacts,
        private WhatsAppSystemService $wa,
    ) {}

    /**
     * @return array{tiendas:int, abiertos:int, resueltos:int, mensajes:array<int, array>}
     */
    public function run(string $mode = 'digest', bool $dry = false, ?string $only = null): array
    {
        $snap = $this->health->compute();
        $now = now();
        $report = ['tiendas' => 0, 'abiertos' => 0, 'resueltos' => 0, 'mensajes' => []];

        foreach ($snap['tiendas'] as $row) {
            if ($row['bloqueada']) {
                continue; // tienda bloqueada: no se le escribe ni se toca su registro
            }
            $client = Client::with('hostname.website')->find($row['client_id']);
            $hid = (int) optional($client)->hostname_id;
            if (!$client || !$hid) {
                continue;
            }
            if ($only && $row['subdominio'] !== $only && $row['fqdn'] !== $only) {
                continue;
            }
            $report['tiendas']++;

            // 1) Registro: abrir/actualizar lo presente, cerrar lo que ya no está.
            $open = StoreAlert::open()->where('hostname_id', $hid)->get()->keyBy('code');
            $current = collect($row['avisos'])->keyBy('code');
            $alerts = [];
            foreach ($current as $code => $a) {
                $alert = $open[$code] ?? new StoreAlert([
                    'hostname_id'   => $hid,
                    'code'          => $code,
                    'first_seen_at' => $now,
                ]);
                $alert->fill([
                    'fqdn'         => $row['fqdn'],
                    'level'        => $a['nivel'],
                    'text'         => mb_substr($a['texto'], 0, 500),
                    'metric'       => max(1, (int) $a['metric']),
                    'notify'       => (bool) $a['notify'],
                    'urgent'       => (bool) $a['urgent'],
                    'last_seen_at' => $now,
                ]);
                $alert->setAttribute('_donde', $a['donde']);
                $alert->setAttribute('_ruta', $a['ruta']);
                $alerts[] = $alert;
            }
            $report['abiertos'] += count($alerts);
            // OJO: $open es una Eloquent\Collection y su except() filtra por id
            // del modelo, no por la clave: hay que comparar por código.
            $resolver = $open->filter(fn (StoreAlert $a) => !$current->has($a->code));
            $report['resueltos'] += $resolver->count();

            if (!$dry) {
                foreach ($alerts as $alert) {
                    $this->saveWithoutExtras($alert);
                }
                if ($resolver->isNotEmpty()) {
                    StoreAlert::whereIn('id', $resolver->pluck('id'))->update(['resolved_at' => $now]);
                }
            }

            // 2) Qué se le manda ahora a esta tienda.
            $toSend = array_values(array_filter($alerts, fn (StoreAlert $a) => $a->notify
                && ($mode === 'digest' || $a->urgent)
                && $this->needsNotify($a)));
            if (!$toSend) {
                continue;
            }
            usort($toSend, fn ($x, $y) => [$y->level === 'bad', $y->urgent] <=> [$x->level === 'bad', $x->urgent]);

            $phone = null;
            try {
                $phone = $this->contacts->resolve($client)['phone'] ?? null;
            } catch (\Throwable $e) {
                $phone = null;
            }
            $text = $this->message($row['fqdn'], $toSend, $mode);
            $msg = ['tienda' => $row['fqdn'], 'telefono' => $phone, 'avisos' => array_map(fn ($a) => $a->code, $toSend), 'texto' => $text, 'resultado' => null];

            if ($dry) {
                $msg['resultado'] = $phone ? 'simulado' : 'sin_contacto';
            } elseif (!$phone) {
                $msg['resultado'] = 'sin_contacto';
                foreach ($toSend as $a) {
                    $a->last_result = 'sin_contacto';
                    $this->saveWithoutExtras($a);
                }
            } else {
                $ok = $this->wa->send($phone, $text, $hid, $client->name, 'store_alerts:' . $mode);
                $msg['resultado'] = $ok ? 'sent' : 'failed';
                foreach ($toSend as $a) {
                    if ($ok) {
                        $a->notified_metric = $a->metric;
                        $a->notified_level = $a->level;
                        $a->last_notified_at = $now;
                        $a->notified_count = (int) $a->notified_count + 1;
                    }
                    $a->last_result = $ok ? 'sent' : 'failed';
                    $this->saveWithoutExtras($a);
                }
            }
            $report['mensajes'][] = $msg;
        }

        return $report;
    }

    /** Nuevo, empeoró (cifra o nivel) o sigue grave tras una semana. */
    public function needsNotify(StoreAlert $a): bool
    {
        if ($a->notified_metric === null || !$a->last_notified_at) {
            return true;
        }
        if ((int) $a->metric > (int) $a->notified_metric) {
            return true;
        }
        if ($a->notified_level === 'warn' && $a->level === 'bad') {
            return true;
        }

        if (isset(self::REMIND_HOURS[$a->code])) {
            // «cada día»: el resumen corre una vez al día; 12 h basta para que un
            // envío manual de la tarde no se salte el resumen de la mañana siguiente.
            return $a->last_notified_at->lt(now()->subHours(self::REMIND_HOURS[$a->code]));
        }

        return $a->level === 'bad' && $a->last_notified_at->lt(now()->subDays(self::REMIND_BAD_DAYS));
    }

    /** Mismo formato que los mensajes a tiendas que ya se aceptaron. */
    public function message(string $fqdn, array $alerts, string $mode): string
    {
        $lines = ["Hola 👋 Te escribo de ebaemy.", ''];
        $lines[] = $mode === 'urgent'
            ? "Esto en tu tienda {$fqdn} necesita tu atención ahora:"
            : "Esto en tu tienda {$fqdn} necesita tu atención:";
        $lines[] = '';
        foreach ($alerts as $i => $a) {
            $lines[] = ($i + 1) . '. ' . rtrim($a->text, '.') . '.';
            if ($a->getAttribute('_donde')) {
                $lines[] = '   Dónde: ' . $a->getAttribute('_donde') . '.';
            }
            if ($a->getAttribute('_ruta')) {
                $lines[] = '   👉 https://' . $fqdn . $a->getAttribute('_ruta');
            }
            $lines[] = '';
        }
        $codes = array_map(fn ($a) => $a->code, $alerts);
        if (array_intersect($codes, ['whatsapp_no_conectado', 'whatsapp_desvinculado'])) {
            $lines[] = '¿Qué ganas al conectar tu WhatsApp por QR?';
            foreach (self::WHATSAPP_BENEFITS as $b) {
                $lines[] = '• ' . $b;
            }
            $lines[] = '';
            $lines[] = 'Se conecta en 1 minuto: abre WhatsApp en el celular de la tienda → «Dispositivos vinculados» → «Vincular un dispositivo» y escanea el código que te muestra el panel.';
            $lines[] = '';
        }
        $lines[] = 'Cualquier duda me escribes por aquí.';

        return implode("\n", $lines);
    }

    /** _donde y _ruta son solo para armar el mensaje: no son columnas. */
    private function saveWithoutExtras(StoreAlert $a): void
    {
        $donde = $a->getAttribute('_donde');
        $ruta = $a->getAttribute('_ruta');
        $attrs = $a->getAttributes();
        unset($attrs['_donde'], $attrs['_ruta']);
        $a->setRawAttributes($attrs);
        $a->save();
        $a->setAttribute('_donde', $donde);
        $a->setAttribute('_ruta', $ruta);
    }
}
