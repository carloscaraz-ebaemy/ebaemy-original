<?php

namespace App\Services\Tenant;

use App\Jobs\Marketplace\DistributeCatalogItemJob;
use App\Models\Tenant\CatalogDistributionLog;
use App\Models\Tenant\CatalogDistributionSale;
use App\Models\Tenant\CatalogDistributionTarget;
use App\Models\Tenant\Item;
use App\Models\Tenant\Warehouse;
use Hyn\Tenancy\Environment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Inventory\Models\Inventory;
use Modules\Inventory\Models\InventoryTransaction;

/**
 * Aplica en esta tienda (padre) un aviso de venta de una tienda hija:
 * descuenta el stock con un movimiento de inventario normal (deja kardex) y
 * reenvía el stock actualizado a todas las hijas.
 *
 * Una anulación ('reversal') hace el movimiento inverso.
 * Idempotente: el uuid del aviso se aplica una sola vez.
 */
class CatalogDistributionSalesService
{
    /** @return array{ok:bool,status:string,message:string,sale:?CatalogDistributionSale} */
    public function apply(CatalogDistributionTarget $target, array $payload): array
    {
        $uuid = (string) data_get($payload, 'notice.uuid', '');
        $direction = data_get($payload, 'notice.direction') === 'reversal' ? 'reversal' : 'sale';
        $lines = (array) ($payload['lines'] ?? []);
        if ($uuid === '' || !$lines) {
            return ['ok' => false, 'status' => 'error', 'message' => 'Falta notice.uuid o lines', 'sale' => null];
        }

        if ($prev = CatalogDistributionSale::where('uuid', $uuid)->first()) {
            return ['ok' => true, 'status' => $prev->status, 'message' => 'Aviso ya aplicado antes', 'sale' => $prev];
        }

        $warehouse = Warehouse::orderBy('id')->first();
        $tx = $this->transaction($direction === 'sale' ? 'output' : 'input');
        $results = [];
        $applied = 0;
        $failed = 0;
        $touched = [];

        foreach ($lines as $l) {
            $qty = (float) ($l['qty'] ?? 0);
            $row = [
                'source_item_id' => (int) ($l['source_item_id'] ?? 0),
                'sku'  => (string) ($l['sku'] ?? ''),
                'name' => mb_substr((string) ($l['name'] ?? ''), 0, 120),
                'qty'  => $qty,
                'applied' => false,
                'message' => null,
            ];
            try {
                $item = $row['source_item_id'] ? Item::withoutGlobalScopes()->find($row['source_item_id']) : null;
                if (!$item && $row['sku'] !== '') {
                    $item = Item::withoutGlobalScopes()->where('internal_id', $row['sku'])->first();
                }
                if (!$item) {
                    throw new \RuntimeException('Producto no encontrado en el padre');
                }
                if ($qty <= 0) {
                    throw new \RuntimeException('Cantidad inválida');
                }
                if (!$warehouse || !$tx) {
                    throw new \RuntimeException('Sin almacén o tipo de movimiento de inventario');
                }

                $label = (string) data_get($payload, 'notice.reference.label', '');
                $host = (string) data_get($payload, 'source.hostname', $target->name);
                $inv = new Inventory();
                $inv->type = null; // el observer decide por el tipo de la transacción (input/output)
                $inv->description = $tx->name;
                $inv->item_id = $item->id;
                $inv->warehouse_id = $warehouse->id;
                $inv->quantity = $qty;
                $inv->inventory_transaction_id = $tx->id;
                $inv->comments = ($direction === 'sale' ? 'Venta en ' : 'Anulación en ') . $host . ($label ? " · {$label}" : '') . " · aviso {$uuid}";
                $inv->date_of_issue = now()->format('Y-m-d');
                $inv->save(); // Inventory::created → kardex + stock (variantes: a la variante principal)

                $row['applied'] = true;
                $applied++;
                $touched[$item->id] = true;
            } catch (\Throwable $e) {
                $row['message'] = mb_substr($e->getMessage(), 0, 300);
                $failed++;
                Log::warning('CatalogDistributionSales: línea no aplicada', ['uuid' => $uuid, 'line' => $row, 'error' => $e->getMessage()]);
            }
            $results[] = $row;
        }

        $status = $failed === 0 ? 'applied' : ($applied > 0 ? 'partial' : 'error');
        $sale = CatalogDistributionSale::create([
            'target_id'       => $target->id,
            'uuid'            => $uuid,
            'hostname'        => mb_substr((string) data_get($payload, 'source.hostname', ''), 0, 150),
            'direction'       => $direction,
            'reference_type'  => mb_substr((string) data_get($payload, 'notice.reference.type', ''), 0, 20),
            'reference_label' => mb_substr((string) data_get($payload, 'notice.reference.label', ''), 0, 40),
            'reference_date'  => data_get($payload, 'notice.reference.date') ?: null,
            'lines'           => $results,
            'status'          => $status,
            'message'         => $failed ? "{$failed} línea(s) no aplicada(s)" : "{$applied} línea(s) aplicada(s)",
        ]);

        // Devolver el stock actualizado a TODAS las hijas (la que vendió incluida).
        $this->redistribute(array_keys($touched));

        return [
            'ok'      => $applied > 0,
            'status'  => $status,
            'message' => $sale->message,
            'sale'    => $sale,
        ];
    }

    /** Transacción de inventario por tipo; crea una genérica si el catálogo está vacío. */
    protected function transaction(string $type): ?InventoryTransaction
    {
        $preferred = $type === 'output' ? ['01'] : ['24', '05'];
        foreach ($preferred as $id) {
            if ($t = InventoryTransaction::find($id)) return $t;
        }
        if ($t = InventoryTransaction::where('type', $type)->orderBy('id')->first()) return $t;
        try {
            return InventoryTransaction::create([
                'id'   => $type === 'output' ? '01' : '24',
                'name' => $type === 'output' ? 'Venta nacional' : 'Entrada por devolución del cliente',
                'type' => $type,
            ]);
        } catch (\Throwable $e) {
            return null;
        }
    }

    protected function redistribute(array $itemIds): void
    {
        if (!$itemIds) return;
        try {
            $uuid = optional(app(Environment::class)->tenant())->uuid;
            if (!$uuid) return;
            $targets = CatalogDistributionTarget::active()->get();
            foreach ($targets as $t) {
                foreach ($itemIds as $id) {
                    CatalogDistributionLog::markPending($t->id, (int) $id);
                    DistributeCatalogItemJob::dispatch($uuid, (int) $t->id, (int) $id, false)->delay(now()->addSeconds(5));
                }
            }
        } catch (\Throwable $e) {
            Log::warning('CatalogDistributionSales: no se pudo reenviar stock', ['error' => $e->getMessage()]);
        }
    }
}
