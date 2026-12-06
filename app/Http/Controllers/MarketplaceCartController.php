<?php

namespace App\Http\Controllers;

use App\Services\System\MarketplaceCartService;
use Illuminate\Http\Request;

/**
 * Endpoints REST + vista del carrito multi-tienda del marketplace central.
 * Persiste en sesión (no toca BD) hasta que el cliente confirma checkout.
 */
class MarketplaceCartController extends Controller
{
    public function __construct(private MarketplaceCartService $cart) {}

    /**
     * GET /marketplace/cart — vista HTML agrupada por tienda.
     */
    public function show()
    {
        $this->cart->refresh();
        $stores  = $this->cart->groupedByStore();
        $summary = $this->cart->summary();

        // Rediseño del carrito (2026-12-05): precio anterior y ahorro por línea
        // y «Suma al mismo paquete» (productos de la misma tienda: van en el
        // mismo envío). Solo lectura; el carrito en sesión no cambia.
        $ids = $stores->flatMap(fn ($s) => collect($s['items'])->pluck('listing_id'))->unique()->values();
        $listings = $ids->isEmpty() ? collect() : \App\Models\System\MarketplaceListing::whereIn('id', $ids)
            ->get(['id', 'is_on_offer', 'original_price', 'price', 'offer_ends_at'])->keyBy('id');
        $savings = 0.0;
        $stores = $stores->map(function ($store) use ($listings, $ids, &$savings) {
            $store['items'] = collect($store['items'])->map(function ($line) use ($listings, &$savings) {
                $l = $listings->get($line['listing_id']);
                $orig = null;
                if ($l && empty($line['listing_variant_id']) && $l->is_on_offer
                    && (!$l->offer_ends_at || $l->offer_ends_at->isFuture())
                    && (float) $l->original_price > (float) $line['price']) {
                    $orig = (float) $l->original_price;
                    $savings += ($orig - (float) $line['price']) * (int) $line['quantity'];
                }
                $line['original_price'] = $orig;
                return $line;
            })->all();
            $store['suggestions'] = self::sameStoreSuggestions((int) $store['hostname_id'], $ids->all(), 3);
            return $store;
        });
        $summary['savings'] = round($savings, 2);

        // Si el carrito está vacío, mostramos "Vistos recientemente" como
        // path de recovery: el comprador que abandonó algo en una sesión
        // anterior puede retomarlo desde aquí.
        $recentlyViewed = collect();
        if ($stores->isEmpty()) {
            $recentlyViewed = app(\App\Services\Marketplace\RecentlyViewedService::class)
                ->listings(null, 8);
        }

        return view('marketplace.cart', compact('stores', 'summary', 'recentlyViewed'));
    }

    /**
     * Hasta $n productos publicados de la misma tienda que no están en el
     * carrito, primero los que están en oferta. Para «Suma al mismo paquete».
     */
    private static function sameStoreSuggestions(int $hostnameId, array $exclude, int $n): array
    {
        if ($hostnameId <= 0) {
            return [];
        }
        try {
            return \App\Models\System\MarketplaceListing::published()
                ->where('hostname_id', $hostnameId)
                ->whereNotIn('id', $exclude ?: [0])
                ->where('has_variants', false)
                ->orderByDesc('is_on_offer')
                ->orderByDesc('view_count')
                ->limit($n)
                ->get(['id', 'slug', 'title', 'price', 'mp_price', 'image_url', 'thumb_image_url', 'is_on_offer', 'original_price'])
                // display_price = el que se ve en el marketplace (mp_price si lo hay).
                ->map(fn ($l) => [
                    'slug'  => $l->slug,
                    'title' => $l->title,
                    'price' => (float) $l->display_price,
                    'old'   => $l->is_on_offer && (float) $l->original_price > (float) $l->display_price ? (float) $l->original_price : null,
                    'image' => \App\Services\Marketplace\ImageVariantUrl::sibling($l->thumb_image_url ?: $l->image_url, ['_medium', '_small'])
                               ?: ($l->thumb_image_url ?: $l->image_url),
                    'url'   => route('marketplace.item', $l->slug),
                ])->all();
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * GET /marketplace/cart/json — para badge del nav y mini-cart.
     */
    public function summary()
    {
        return response()->json($this->cart->summary());
    }

    /**
     * GET /marketplace/cart/mini — detalle compacto para el mini-cart drawer
     * del navbar. Items agrupados por tienda + summary.
     */
    public function mini()
    {
        return response()->json($this->cart->miniDetails());
    }

    /**
     * POST /marketplace/cart — añadir producto.
     * Body: slug (string, required), quantity (int, default 1)
     */
    public function add(Request $request)
    {
        $data = $request->validate([
            'slug'     => 'required|string|max:250',
            'quantity' => 'nullable|integer|min:1|max:99',
            // tenant_variant_id de la talla/color elegida en la ficha
            'variant_id' => 'nullable|integer|min:1',
        ]);

        $line = $this->cart->add(
            $data['slug'],
            (int) ($data['quantity'] ?? 1),
            isset($data['variant_id']) ? (int) $data['variant_id'] : null
        );

        if ($line === null) {
            return response()->json([
                'success' => false,
                'message' => 'Producto no disponible.',
            ], 404);
        }

        // Id con el que el producto existe en el catálogo de Meta/TikTok, para
        // el AddToCart del navegador (AdsTracking::catalogId).
        $line['content_id'] = \App\Services\Marketplace\AdsTracking::catalogId($line['listing_id'] ?? 0);

        // Si el carrito ya tenia productos de OTRA tienda, se avisa al anadir:
        // llegara en un paquete aparte. Mejor saberlo aqui que al pagar.
        $tiendas = collect($this->cart->get()['items'])->pluck('hostname_id')->unique();
        $packageNote = $tiendas->count() > 1
            ? 'Este producto lo envía ' . ($line['tenant_name'] ?? 'otra tienda') . ': llega en un paquete aparte de tus otros productos.'
            : null;

        // Para la hoja «✓ Agregado» del celular: hasta 3 productos de la misma
        // tienda (van en el mismo paquete, sin otro envío).
        $enCarrito = collect($this->cart->get()['items'])->pluck('listing_id')->all();
        $suggestions = self::sameStoreSuggestions((int) ($line['hostname_id'] ?? 0), $enCarrito, 3);

        return response()->json([
            'success'      => true,
            'message'      => 'Producto añadido al carrito',
            'suggestions'  => $suggestions,
            'line'         => $line,
            'summary'      => $this->cart->summary(),
            'package_note' => $packageNote,
        ]);
    }

    /**
     * POST /marketplace/cart/bulk-add — agrega varios productos al carrito
     * de una sola vez. Pensado para el flujo de seleccion multiple desde
     * el listado de ofertas (modo seleccion). Body: { listing_ids: [int,...] }
     *
     * Solo procesa items SIN variantes y con stock — los que requieren
     * elegir opcion se devuelven en `skipped` para que el front avise.
     */
    public function bulkAdd(Request $request)
    {
        $data = $request->validate([
            'listing_ids'   => 'required|array|max:50',
            'listing_ids.*' => 'integer|min:1',
        ]);

        $listings = \App\Models\System\MarketplaceListing::published()
            ->whereIn('id', $data['listing_ids'])
            ->get();

        $added   = [];
        $skipped = [];

        foreach ($listings as $listing) {
            if (!empty($listing->has_variants) || !empty($listing->is_pack)) {
                $skipped[] = [
                    'id'     => $listing->id,
                    'slug'   => $listing->slug,
                    'title'  => $listing->title,
                    'reason' => 'requires_variant',
                ];
                continue;
            }
            $line = $this->cart->add($listing->slug, 1);
            if ($line === null) {
                $skipped[] = [
                    'id'     => $listing->id,
                    'slug'   => $listing->slug,
                    'title'  => $listing->title,
                    'reason' => 'unavailable',
                ];
                continue;
            }
            $added[] = [
                'id'    => $listing->id,
                'slug'  => $listing->slug,
                'title' => $listing->title,
            ];
        }

        return response()->json([
            'success'      => true,
            'added_count'  => count($added),
            'added'        => $added,
            'skipped'      => $skipped,
            'summary'      => $this->cart->summary(),
        ]);
    }

    /**
     * PATCH /marketplace/cart/{listing} — fija cantidad (0 elimina).
     */
    public function update(Request $request, string $listing)
    {
        $data = $request->validate([
            'quantity' => 'required|integer|min:0|max:99',
        ]);

        $ok = $this->cart->setQuantity($listing, (int) $data['quantity']);

        if (!$ok) {
            return response()->json([
                'success' => false,
                'message' => 'El producto no estaba en el carrito',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'summary' => $this->cart->summary(),
        ]);
    }

    /**
     * DELETE /marketplace/cart/{listing} — elimina producto del carrito.
     */
    public function destroy(string $listing)
    {
        $this->cart->remove($listing);
        return response()->json([
            'success' => true,
            'summary' => $this->cart->summary(),
        ]);
    }

    /**
     * DELETE /marketplace/cart — vaciar carrito.
     */
    public function clear()
    {
        $this->cart->clear();
        return response()->json([
            'success' => true,
            'summary' => $this->cart->summary(),
        ]);
    }
}
