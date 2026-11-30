<?php

namespace App\Console\Commands;

use App\Jobs\Marketplace\DistributeCatalogItemJob;
use App\Models\System\Client;
use App\Models\Tenant\CatalogDistributionLog;
use App\Models\Tenant\CatalogDistributionTarget;
use App\Models\Tenant\Item;
use App\Services\Tenant\CatalogDistributionService;
use Hyn\Tenancy\Environment;
use Illuminate\Console\Command;

/**
 * Carga inicial / reenvío del catálogo a las tiendas hijas.
 *
 *   php artisan catalog:distribute --hostname=12            # todos los productos activos, por cola
 *   php artisan catalog:distribute --hostname=12 --errors   # solo los que quedaron en error
 *   php artisan catalog:distribute --hostname=12 --sync     # envía en el momento (sin worker)
 *   php artisan catalog:distribute --all                    # todos los tenants con destinos activos
 */
class CatalogDistribute extends Command
{
    protected $signature = 'catalog:distribute
        {--hostname= : ID del hostname del tenant}
        {--all : Todos los tenants}
        {--target= : Solo este destino (id)}
        {--errors : Solo productos cuyo último envío falló}
        {--pending : Solo productos pendientes o nunca enviados}
        {--sync : Enviar ahora, sin pasar por la cola}
        {--limit=0 : Máximo de productos}';

    protected $description = 'Envía el catálogo de la tienda a sus tiendas hijas (Distribuir catálogo)';

    public function handle(): int
    {
        $tenancy = app(Environment::class);
        $clients = $this->option('all')
            ? Client::with('hostname.website')->get()
            : Client::where('hostname_id', (int) $this->option('hostname'))->with('hostname.website')->get();

        if ($clients->isEmpty()) {
            $this->error('No se encontraron tenants (usa --hostname=ID o --all)');
            return self::FAILURE;
        }

        foreach ($clients as $client) {
            if (!$client->hostname || !$client->hostname->website) {
                continue;
            }
            $tenancy->tenant($client->hostname->website);
            $uuid = $client->hostname->website->uuid;

            try {
                $targets = CatalogDistributionTarget::active()
                    ->when($this->option('target'), fn ($q) => $q->where('id', (int) $this->option('target')))
                    ->get();
            } catch (\Throwable $e) {
                $tenancy->tenant(null);
                continue;
            }
            if ($targets->isEmpty()) {
                $tenancy->tenant(null);
                continue;
            }

            $this->line("→ {$client->hostname->fqdn}");
            foreach ($targets as $t) {
                $n = $this->runTarget($uuid, $t);
                $this->info("  {$t->name}: {$n} producto(s) " . ($this->option('sync') ? 'enviados' : 'encolados'));
            }
            $tenancy->tenant(null);
        }

        return self::SUCCESS;
    }

    /** Devuelve cuántos productos procesó. Reutilizado por el panel («Reenviar todo»). */
    public function runTarget(string $uuid, CatalogDistributionTarget $t): int
    {
        $q = Item::withoutGlobalScopes()->where('active', true)->orderBy('id');
        if ($t->only_store_items) {
            $q->where('apply_store', true);
        }
        if ($this->option('errors')) {
            $ids = CatalogDistributionLog::where('target_id', $t->id)->where('status', 'error')->pluck('item_id');
            $q->whereIn('id', $ids);
        } elseif ($this->option('pending')) {
            $sent = CatalogDistributionLog::where('target_id', $t->id)->where('status', 'sent')->pluck('item_id');
            $q->whereNotIn('id', $sent);
        }
        $limit = (int) $this->option('limit');

        $svc = $this->option('sync') ? new CatalogDistributionService() : null;
        $n = 0;
        $bar = $this->output->isVerbose() ? null : $this->output->createProgressBar();
        $q->chunkById(200, function ($items) use ($uuid, $t, $svc, &$n, $bar, $limit) {
            foreach ($items as $item) {
                if ($limit > 0 && $n >= $limit) {
                    return false; // chunkById ignora limit(): se corta aquí
                }
                if ($svc) {
                    $log = $svc->sendItem($t, $item);
                    if ($this->output->isVerbose()) {
                        $this->line(sprintf('    %-20s %-7s %s', $item->internal_id, $log->status, $log->message));
                    }
                } else {
                    CatalogDistributionLog::markPending($t->id, $item->id);
                    DistributeCatalogItemJob::dispatch($uuid, (int) $t->id, (int) $item->id, false);
                }
                $n++;
                $bar?->advance();
            }
        });
        $bar?->finish();
        $this->newLine();
        return $n;
    }
}
