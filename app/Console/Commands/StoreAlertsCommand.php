<?php

namespace App\Console\Commands;

use App\Services\System\StoreAlertService;
use Illuminate\Console\Command;

/**
 * Avisos a las tiendas por WhatsApp. Ver App\Services\System\StoreAlertService.
 *
 *   php artisan stores:alerts                 resumen diario (todo lo nuevo o que empeoró)
 *   php artisan stores:alerts --urgent        solo lo grave (cada hora)
 *   php artisan stores:alerts --dry           muestra los mensajes sin enviar ni guardar
 *   php artisan stores:alerts --tienda=lia    solo una tienda
 */
class StoreAlertsCommand extends Command
{
    protected $signature = 'stores:alerts {--urgent : Solo avisos urgentes} {--dry : Simular sin enviar ni guardar} {--tienda= : Subdominio o dominio de una tienda}';

    protected $description = 'Avisa por WhatsApp a cada tienda lo que necesita su atención (sin repetir avisos)';

    public function handle(StoreAlertService $service): int
    {
        $mode = $this->option('urgent') ? 'urgent' : 'digest';
        $r = $service->run($mode, (bool) $this->option('dry'), $this->option('tienda') ?: null);

        $this->info(sprintf('[%s] modo=%s%s tiendas=%d abiertos=%d resueltos=%d mensajes=%d',
            now()->format('Y-m-d H:i'), $mode, $this->option('dry') ? ' (simulado)' : '',
            $r['tiendas'], $r['abiertos'], $r['resueltos'], count($r['mensajes'])));

        foreach ($r['mensajes'] as $m) {
            $this->line("· {$m['tienda']} → " . ($m['telefono'] ?: 'sin celular') . " [{$m['resultado']}] " . implode(', ', $m['avisos']));
            if ($this->option('dry') || $this->getOutput()->isVerbose()) {
                $this->line(preg_replace('/^/m', '    ', $m['texto']));
            }
        }

        return self::SUCCESS;
    }
}
