<?php

namespace App\Console\Commands;

use Hyn\Tenancy\Environment;
use Hyn\Tenancy\Models\Website;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Concilia `stock_committed` con los pedidos VIVOS de cada tienda.
 *
 * El comprometido sube al reservar (checkout, marketplace, alta manual) y
 * baja al despachar o anular. Cuando un flujo reservó y nadie liberó (pedidos
 * borrados a mano, errores a medias, flujos viejos), queda comprometido
 * huérfano: disponible que se encoge sin motivo. alasitas tenía 33 u. así
 * (auditoría 2026-12-05).
 *
 * Esperado por producto = Σ cantidades de los pedidos en estado 1-3 sin
 * despachar (`orders`, items JSON, packs expandidos a componentes) + Σ de los
 * encargos logísticos pending / in_preparation. Por variante, lo mismo.
 * Actual = suma de `stock_committed` en item_warehouse / item_variant_warehouse.
 *
 * Solo REDUCE excedentes (actual > esperado); nunca sube un comprometido.
 * Sin `--fix` solo informa.
 */
class ReconcileCommittedStock extends Command
{
    protected $signature = 'stock:reconcile-committed
                            {--tenant= : UUID de un website}
                            {--fix : Aplica la corrección (sin esto solo informa)}';

    protected $description = 'Compara stock_committed con los pedidos vivos y, con --fix, libera lo huérfano';

    public function handle(): int
    {
        $fix = (bool) $this->option('fix');
        $websites = $this->option('tenant')
            ? Website::where('uuid', $this->option('tenant'))->get()
            : Website::all();

        $tenancy = app(Environment::class);
        $totalExceso = 0;

        foreach ($websites as $website) {
            try {
                $tenancy->tenant($website);
                $db = DB::connection('tenant');
                if (!$db->getSchemaBuilder()->hasTable('item_warehouse')) {
                    continue;
                }
                $fqdn = optional($website->hostnames()->orderBy('id')->first())->fqdn ?? $website->uuid;

                [$espItem, $espVar] = $this->esperado($db);

                $actItem = $db->table('item_warehouse')->where('stock_committed', '>', 0)
                    ->selectRaw('item_id, SUM(stock_committed) c')->groupBy('item_id')->pluck('c', 'item_id')->map(fn ($v) => (float) $v)->all();
                $actVar = $db->getSchemaBuilder()->hasTable('item_variant_warehouse')
                    ? $db->table('item_variant_warehouse')->where('stock_committed', '>', 0)
                        ->selectRaw('item_variant_id, SUM(stock_committed) c')->groupBy('item_variant_id')->pluck('c', 'item_variant_id')->map(fn ($v) => (float) $v)->all()
                    : [];

                $excesos = [];
                foreach ($actItem as $itemId => $actual) {
                    $exceso = $actual - ($espItem[$itemId] ?? 0);
                    if ($exceso > 0.0001) $excesos[] = ['tipo' => 'item', 'id' => (int) $itemId, 'actual' => $actual, 'esperado' => $espItem[$itemId] ?? 0, 'exceso' => $exceso];
                }
                foreach ($actVar as $varId => $actual) {
                    $exceso = $actual - ($espVar[$varId] ?? 0);
                    if ($exceso > 0.0001) $excesos[] = ['tipo' => 'variante', 'id' => (int) $varId, 'actual' => $actual, 'esperado' => $espVar[$varId] ?? 0, 'exceso' => $exceso];
                }

                if (!$excesos) {
                    $this->line("· {$fqdn}: comprometido cuadra con los pedidos vivos");
                    continue;
                }

                $suma = array_sum(array_column($excesos, 'exceso'));
                $totalExceso += $suma;
                $this->info("· {$fqdn}: " . count($excesos) . " fila(s) con exceso, {$suma} u. huérfanas" . ($fix ? ' → corrigiendo' : ''));
                foreach ($excesos as $e) {
                    $this->line(sprintf('    %s #%d: comprometido %s, pedidos vivos %s, exceso %s', $e['tipo'], $e['id'], $e['actual'] + 0, $e['esperado'] + 0, $e['exceso'] + 0));
                    if ($fix) {
                        $this->reducir($db, $e);
                    }
                }
                if ($fix) {
                    Log::info('[stock:reconcile-committed] liberado huérfano', ['tenant' => $fqdn, 'unidades' => $suma, 'filas' => count($excesos)]);
                }
            } catch (\Throwable $e) {
                $this->error("· {$website->uuid}: {$e->getMessage()}");
            } finally {
                $tenancy->tenant(null);
            }
        }

        $this->newLine();
        $this->info(($fix ? 'Liberado: ' : 'Huérfano detectado: ') . ($totalExceso + 0) . ' u.' . ($fix ? '' : ' (usa --fix para liberarlo)'));
        return 0;
    }

    /** @return array{0: array<int,float>, 1: array<int,float>} [por item, por variante] */
    private function esperado($db): array
    {
        $porItem = [];
        $porVar  = [];
        $suma = function (array &$a, $k, float $q) { $a[(int) $k] = ($a[(int) $k] ?? 0) + $q; };

        // Componentes de pack: lo reservado son ellos, no el pack.
        $packs = $db->getSchemaBuilder()->hasTable('item_sets')
            ? $db->table('item_sets')->get(['item_id', 'individual_item_id', 'quantity'])->groupBy('item_id')
            : collect();

        $orders = $db->table('orders')->whereIn('status_order_id', [1, 2, 3])->whereNull('dispatched_at')->get(['id', 'items']);
        foreach ($orders as $o) {
            $items = json_decode((string) $o->items, true);
            if (!is_array($items)) continue;
            foreach ($items as $it) {
                $it = (array) $it;
                $qty = (float) ($it['quantity'] ?? $it['cantidad'] ?? 0);
                if ($qty <= 0) continue;
                if (!empty($it['variant_id'])) { $suma($porVar, $it['variant_id'], $qty); continue; }
                $itemId = $it['item_id'] ?? $it['id'] ?? null;
                if (!$itemId) continue;
                if (isset($packs[$itemId])) {
                    foreach ($packs[$itemId] as $c) $suma($porItem, $c->individual_item_id, $qty * (float) $c->quantity);
                } else {
                    $suma($porItem, $itemId, $qty);
                }
            }
        }

        if ($db->getSchemaBuilder()->hasTable('logistic_orders')) {
            $rows = $db->table('logistic_order_items as i')
                ->join('logistic_orders as lo', 'lo.id', '=', 'i.logistic_order_id')
                ->whereIn('lo.status', ['pending', 'confirmed', 'in_preparation'])
                ->get(['i.item_id', 'i.quantity']);
            foreach ($rows as $r) {
                if ($r->item_id) $suma($porItem, $r->item_id, (float) $r->quantity);
            }
        }

        return [$porItem, $porVar];
    }

    /** Baja el exceso de las filas de almacén, primero la que más tiene. Nunca deja negativos. */
    private function reducir($db, array $e): void
    {
        $tabla = $e['tipo'] === 'item' ? 'item_warehouse' : 'item_variant_warehouse';
        $col   = $e['tipo'] === 'item' ? 'item_id' : 'item_variant_id';
        $resto = (float) $e['exceso'];
        $rows  = $db->table($tabla)->where($col, $e['id'])->where('stock_committed', '>', 0)->orderByDesc('stock_committed')->get(['id', 'stock_committed']);
        foreach ($rows as $r) {
            if ($resto <= 0) break;
            $quitar = min((float) $r->stock_committed, $resto);
            $db->table($tabla)->where('id', $r->id)->update(['stock_committed' => (float) $r->stock_committed - $quitar]);
            $resto -= $quitar;
        }
    }
}
