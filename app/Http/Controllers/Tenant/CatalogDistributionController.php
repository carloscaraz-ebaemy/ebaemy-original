<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Jobs\Marketplace\DistributeCatalogItemJob;
use App\Models\Tenant\CatalogDistributionLog;
use App\Models\Tenant\CatalogDistributionSale;
use App\Models\Tenant\CatalogDistributionTarget;
use App\Models\Tenant\Item;
use App\Services\Tenant\CatalogDistributionService;
use Hyn\Tenancy\Environment;
use Illuminate\Http\Request;

/**
 * Tienda Virtual → Distribuir catálogo.
 *
 * Aquí la tienda «padre» (Caroline Import) registra a qué tiendas hijas
 * (Kalu en PRO 9) envía sus productos: URL + token que generó la hija.
 */
class CatalogDistributionController extends Controller
{
    public function index()
    {
        return view('tenant.catalog_distribution.index');
    }

    public function records()
    {
        $targets = CatalogDistributionTarget::orderByDesc('id')->get()->map(fn ($t) => $this->row($t));
        $totalItems = Item::withoutGlobalScopes()->where('active', true)->count();
        return response()->json(['targets' => $targets, 'total_items' => $totalItems, 'hostname' => (new CatalogDistributionService())->hostname()]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'name'  => 'required|string|max:120',
            'url'   => 'required|url|max:255',
            'token' => 'required|string|min:20|max:200',
        ]);
        $url = rtrim(trim($request->input('url')), '/');
        if ($dup = CatalogDistributionTarget::where('url', $url)->first()) {
            return response()->json(['success' => false, 'message' => "Esa tienda ya está registrada como «{$dup->name}». Edítala en lugar de crearla de nuevo."], 422);
        }
        $t = CatalogDistributionTarget::create([
            'name'             => $request->input('name'),
            'url'              => $url,
            'token'            => trim($request->input('token')),
            'ip_override'      => trim((string) $request->input('ip_override')) ?: null,
            'is_active'        => true,
            'send_stock'       => $request->boolean('send_stock', true),
            'send_price'       => $request->boolean('send_price', true),
            'only_store_items' => $request->boolean('only_store_items', false),
            'stock_reserve'    => max(0, (float) $request->input('stock_reserve', 0)),
        ]);
        return response()->json(['success' => true, 'message' => 'Destino guardado. Probando la conexión…', 'data' => $this->row($t)]);
    }

    public function update(Request $request, int $id)
    {
        $t = CatalogDistributionTarget::findOrFail($id);
        $data = [];
        foreach (['is_active', 'send_stock', 'send_price', 'only_store_items'] as $f) {
            if ($request->has($f)) {
                $data[$f] = $request->boolean($f);
            }
        }
        if ($request->filled('name')) {
            $data['name'] = mb_substr((string) $request->input('name'), 0, 120);
        }
        if ($request->filled('url')) {
            $data['url'] = rtrim(trim($request->input('url')), '/');
        }
        if ($request->filled('token')) {
            $data['token'] = trim($request->input('token'));
        }
        if ($request->has('stock_reserve')) {
            $data['stock_reserve'] = max(0, (float) $request->input('stock_reserve', 0));
        }
        if ($request->has('ip_override')) {
            $data['ip_override'] = trim((string) $request->input('ip_override')) ?: null;
        }
        $t->update($data);
        return response()->json(['success' => true, 'data' => $this->row($t)]);
    }

    public function destroy(int $id)
    {
        $t = CatalogDistributionTarget::findOrFail($id);
        CatalogDistributionLog::where('target_id', $t->id)->delete();
        $t->delete();
        return response()->json(['success' => true, 'message' => 'Destino eliminado. Los productos ya enviados quedan en la tienda hija.']);
    }

    public function test(int $id)
    {
        $t = CatalogDistributionTarget::findOrFail($id);
        $ping = (new CatalogDistributionService())->ping($t);
        return response()->json(['success' => $ping['ok'], 'message' => $ping['message'], 'ping' => $ping]);
    }

    /** Encola todo el catálogo activo (carga inicial) o solo los errores. */
    public function resendAll(Request $request, int $id)
    {
        $t = CatalogDistributionTarget::findOrFail($id);
        $uuid = optional(app(Environment::class)->tenant())->uuid;
        if (!$uuid) {
            return response()->json(['success' => false, 'message' => 'No se pudo identificar la tienda.'], 422);
        }
        $onlyErrors = $request->boolean('errors');
        $q = Item::withoutGlobalScopes()->where('active', true)->orderBy('id');
        if ($t->only_store_items) {
            $q->where('apply_store', true);
        }
        if ($onlyErrors) {
            $q->whereIn('id', CatalogDistributionLog::where('target_id', $t->id)->where('status', 'error')->pluck('item_id'));
        }
        $n = $q->count();
        if ($n === 0) {
            return response()->json(['success' => false, 'message' => $onlyErrors ? 'No hay productos con error.' : 'No hay productos activos para enviar.'], 422);
        }
        // Encolar producto por producto tarda con catálogos grandes: se hace en segundo plano.
        \App\Jobs\Marketplace\DistributeCatalogAllJob::dispatch($uuid, (int) $t->id, $onlyErrors);
        return response()->json(['success' => true, 'message' => "{$n} producto(s) se están poniendo en cola para {$t->name}. Mira el avance en «Ver envíos»."]);
    }

    /** Envía un solo producto ahora mismo (sin cola), útil para probar. */
    public function sendOne(Request $request, int $id)
    {
        $t = CatalogDistributionTarget::findOrFail($id);
        $item = Item::withoutGlobalScopes()->findOrFail((int) $request->input('item_id'));
        $log = (new CatalogDistributionService())->sendItem($t, $item);
        return response()->json(['success' => $log->status === 'sent', 'message' => ($log->status === 'sent' ? 'Enviado: ' : 'Error: ') . $log->message, 'log' => $this->logRow($log)]);
    }

    public function logs(Request $request, int $id)
    {
        $t = CatalogDistributionTarget::findOrFail($id);
        $status = $request->input('status');
        $q = CatalogDistributionLog::where('target_id', $t->id)->with('item:id,internal_id,name')
            ->when($status, fn ($q) => $q->where('status', $status))
            ->orderByDesc('updated_at');
        $p = $q->paginate(25);
        $counts = CatalogDistributionLog::where('target_id', $t->id)->selectRaw('status, COUNT(*) c')->groupBy('status')->pluck('c', 'status');
        return response()->json([
            'data' => collect($p->items())->map(fn ($l) => $this->logRow($l)),
            'total' => $p->total(), 'page' => $p->currentPage(), 'last_page' => $p->lastPage(),
            'counts' => ['sent' => (int) ($counts['sent'] ?? 0), 'error' => (int) ($counts['error'] ?? 0), 'pending' => (int) ($counts['pending'] ?? 0)],
        ]);
    }

    /** Ventas (y anulaciones) avisadas por la tienda hija. */
    public function sales(Request $request, int $id)
    {
        $t = CatalogDistributionTarget::findOrFail($id);
        $p = CatalogDistributionSale::where('target_id', $t->id)->orderByDesc('id')->paginate(25);
        return response()->json([
            'data' => collect($p->items())->map(fn ($s) => [
                'id' => $s->id, 'direction' => $s->direction, 'reference' => $s->reference_label ?: $s->reference_type,
                'date' => optional($s->reference_date)->format('d/m/Y'), 'status' => $s->status, 'message' => $s->message,
                'lines' => collect($s->lines ?? [])->map(fn ($l) => ($l['sku'] ?: ('#' . $l['source_item_id'])) . ' x' . $l['qty'] . (empty($l['applied']) ? ' (no aplicado: ' . ($l['message'] ?? '') . ')' : ''))->implode(', '),
                'received_at' => optional($s->created_at)->format('d/m/Y H:i'),
            ]),
            'total' => $p->total(), 'page' => $p->currentPage(), 'last_page' => $p->lastPage(),
        ]);
    }

    public function searchItems(Request $request)
    {
        $s = trim((string) $request->input('q'));
        $items = Item::withoutGlobalScopes()->where('active', true)
            ->when($s !== '', fn ($q) => $q->where(fn ($w) => $w->where('internal_id', 'like', "%{$s}%")->orWhere('name', 'like', "%{$s}%")->orWhere('description', 'like', "%{$s}%")))
            ->orderBy('id', 'desc')->limit(15)->get(['id', 'internal_id', 'name', 'description']);
        return response()->json($items->map(fn ($i) => ['id' => $i->id, 'label' => trim(($i->internal_id ? $i->internal_id . ' · ' : '') . ($i->name ?: $i->description))]));
    }

    protected function row(CatalogDistributionTarget $t): array
    {
        $counts = CatalogDistributionLog::where('target_id', $t->id)->selectRaw('status, COUNT(*) c')->groupBy('status')->pluck('c', 'status');
        return [
            'id' => $t->id, 'name' => $t->name, 'url' => $t->url, 'ip_override' => $t->ip_override,
            'token_hint' => substr((string) $t->token, 0, 6) . '…' . substr((string) $t->token, -4),
            'is_active' => (bool) $t->is_active, 'send_stock' => (bool) $t->send_stock, 'send_price' => (bool) $t->send_price,
            'only_store_items' => (bool) $t->only_store_items,
            'stock_reserve'    => (float) ($t->stock_reserve ?? 0),
            'last_sent_at' => optional($t->last_sent_at)->format('d/m/Y H:i'), 'last_ok_at' => optional($t->last_ok_at)->format('d/m/Y H:i'),
            'last_error' => $t->last_error, 'sent_count' => (int) $t->sent_count,
            'counts' => ['sent' => (int) ($counts['sent'] ?? 0), 'error' => (int) ($counts['error'] ?? 0), 'pending' => (int) ($counts['pending'] ?? 0)],
        ];
    }

    protected function logRow(CatalogDistributionLog $l): array
    {
        return [
            'id' => $l->id, 'item_id' => $l->item_id,
            'internal_id' => optional($l->item)->internal_id, 'item_name' => optional($l->item)->name,
            'status' => $l->status, 'action' => $l->action, 'http_status' => $l->http_status, 'message' => $l->message,
            'attempts' => (int) $l->attempts, 'updated_at' => optional($l->updated_at)->format('d/m/Y H:i'),
        ];
    }
}
