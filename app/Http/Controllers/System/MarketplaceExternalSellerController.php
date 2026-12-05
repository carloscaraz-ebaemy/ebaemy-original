<?php

namespace App\Http\Controllers\System;

use App\Http\Controllers\Controller;
use App\Models\System\MarketplaceExternalSeller;
use App\Models\System\MarketplaceListing;
use Illuminate\Http\Request;

/**
 * Tiendas de PRO 9 que venden en el marketplace
 * (/admin/marketplace/tiendas-externas). Forma actual: el administrador crea
 * la tienda aquí y le entrega su API key, que la tienda pega en su PRO 9.
 * Las que se registraron antes con el botón «Publicar en ebaemy.com» (llave de
 * plataforma) siguen funcionando. Aquí se aprueban, rechazan o suspenden;
 * aprobar destapa de una vez los productos que ya enviaron.
 */
class MarketplaceExternalSellerController extends Controller
{
    public function index(Request $request)
    {
        $status = $request->query('status');
        $sellers = MarketplaceExternalSeller::query()
            ->when($status, fn ($q) => $q->where('status', $status))
            ->orderByRaw("FIELD(status, 'pending', 'approved', 'suspended', 'rejected')")
            ->orderByDesc('id')
            ->paginate(\App\Support\PerPage::resolve(30))->withQueryString();

        $counts = MarketplaceExternalSeller::query()
            ->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status');

        // Productos enviados por tienda (activos = los que el vendedor dejó a la venta).
        $products = MarketplaceListing::query()
            ->whereIn('hostname_id', $sellers->pluck('hostname_id'))
            ->selectRaw("hostname_id, COUNT(*) as total, SUM(status = 'active') as activos")
            ->groupBy('hostname_id')->get()->keyBy('hostname_id');

        return view('system.marketplace.external_sellers', compact('sellers', 'counts', 'status', 'products'));
    }

    /**
     * Alta por API key: el administrador registra la tienda (queda aprobada) y
     * recibe su API key para entregársela. La tienda la pega en su PRO 9
     * (Configuración → Canales → Marketplace ebaemy.com). Si el dominio ya
     * existía como tienda externa, se le genera una llave nueva.
     */
    public function store(Request $request, \App\Services\System\ExternalSellerRegistrar $registrar)
    {
        $data = $request->validate([
            'fqdn'          => 'required|string|max:190',
            'name'          => 'required|string|max:160',
            'contact_phone' => 'nullable|string|max:30',
            'contact_email' => 'nullable|email|max:150',
        ]);
        $fqdn = strtolower(trim(preg_replace('~^https?://~i', '', $data['fqdn']), " /"));

        try {
            $r = $registrar->register($fqdn, $data['name'], 'https://' . $fqdn, [
                'phone' => $data['contact_phone'] ?? null,
                'email' => $data['contact_email'] ?? null,
            ], 'approved');
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['fqdn' => $e->getMessage()])->withInput();
        }

        $seller = $r['seller'];
        if (!$r['created'] && $seller->status !== 'approved') {
            $seller->changeStatus('approved');
        }

        return back()
            ->with('ok', $seller->name . ': tienda lista. Copia su API key y entrégasela; no se volverá a mostrar.')
            ->with('new_key', ['id' => $seller->id, 'key' => MarketplaceExternalSeller::composeApiKey($seller->api_key, $r['secret'])]);
    }

    /** Nueva API key para una tienda: la anterior deja de funcionar al instante. */
    public function rotateKey(int $id)
    {
        $seller = MarketplaceExternalSeller::findOrFail($id);
        $key = $seller->rotateApiKey();

        return back()
            ->with('ok', $seller->name . ': nueva API key generada. La anterior ya no funciona.')
            ->with('new_key', ['id' => $seller->id, 'key' => $key]);
    }

    public function update(Request $request, int $id)
    {
        $seller = MarketplaceExternalSeller::findOrFail($id);
        $data = $request->validate([
            'status'      => 'required|in:' . implode(',', array_keys(MarketplaceExternalSeller::STATUSES)),
            'admin_notes' => 'nullable|string|max:500',
        ]);

        $seller->changeStatus($data['status'], $data['admin_notes'] ?? null);

        return back()->with('ok', $seller->name . ': ' . $seller->statusLabel() . '.');
    }
}
