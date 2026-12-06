<?php

namespace App\Services\Marketplace;

use App\Models\Tenant\MarketplaceChannel;
use App\Models\Tenant\MarketplaceProduct;
use App\Models\Tenant\MarketplaceSyncLog;
use App\Models\Tenant\Item;
use Illuminate\Support\Facades\Storage;

/**
 * Meta Commerce — Facebook/Instagram Shopping
 *
 * Genera feeds XML/CSV para catálogos de productos
 * Compatible con: Facebook Catalog, Instagram Shopping, WhatsApp Commerce
 *
 * Campos obligatorios Meta:
 * id, title, description, availability, condition, price, link, image_link, brand
 */
class MetaFeedService
{
    protected MarketplaceChannel $channel;
    protected string $baseUrl;

    public function __construct(MarketplaceChannel $channel)
    {
        $this->channel = $channel;
        // La URL de la TIENDA, no la del dominio central: el cron corre en
        // ebaemy.com y `url('/ecommerce')` daba enlaces que respondían 500
        // (auditoría 2026-12-05: 14 filas, todas rotas).
        $this->baseUrl = rtrim($channel->getCredential('store_url', '') ?: $this->storefrontUrl(), '/');
    }

    // ══════════════════════════════════════════════════════════════
    // SYNC — Auto-mapear productos y regenerar feeds
    // ══════════════════════════════════════════════════════════════

    /**
     * "Sync productos" para Meta = auto-mapear items + regenerar feeds.
     */
    public function syncProducts(): array
    {
        // 1. Auto-mapear todos los items con apply_store=1
        $items = Item::where('apply_store', 1)
            ->whereNotNull('internal_id')
            ->with(['variants'])
            ->get();

        $mapped = 0;

        foreach ($items as $item) {
            if ($item->has_variants && $item->variants->where('is_active', true)->count() > 0) {
                foreach ($item->variants->where('is_active', true) as $variant) {
                    MarketplaceProduct::updateOrCreate([
                        'channel_id'      => $this->channel->id,
                        'item_id'         => $item->id,
                        'item_variant_id' => $variant->id,
                    ], [
                        'external_sku' => $variant->sku ?: "{$item->internal_id}-V{$variant->id}",
                        'sync_status'  => 'synced',
                    ]);
                    $mapped++;
                }
            } else {
                MarketplaceProduct::updateOrCreate([
                    'channel_id' => $this->channel->id,
                    'item_id'    => $item->id,
                ], [
                    'external_sku' => $item->internal_id,
                    'sync_status'  => 'synced',
                ]);
                $mapped++;
            }
        }

        // 2. Regenerar feeds XML y CSV
        $this->generateXmlFeed();
        $this->generateCsvFeed();

        // 3. Actualizar last_synced_at del canal
        $this->channel->markSynced();

        return [
            'success'   => true,
            'processed' => $mapped,
            'message'   => "{$mapped} productos sincronizados y feeds regenerados.",
            'feeds'     => [
                'xml' => asset('storage/' . $this->feedPath('xml')),
                'csv' => asset('storage/' . $this->feedPath('csv')),
            ],
        ];
    }

    /**
     * "Sync stock" para Meta = regenerar feeds (el stock va incluido).
     */
    public function syncStock(): array
    {
        $this->generateXmlFeed();
        $this->generateCsvFeed();

        $productCount = MarketplaceProduct::where('channel_id', $this->channel->id)
            ->where('sync_status', 'synced')
            ->count();

        $this->channel->markSynced();

        return [
            'success'   => true,
            'processed' => $productCount,
            'message'   => "Stock actualizado en feeds ({$productCount} productos).",
        ];
    }

    // ══════════════════════════════════════════════════════════════
    // XML FEED — Compatible con Facebook/Instagram Catalog
    // ══════════════════════════════════════════════════════════════

    /**
     * Generar feed XML completo para Meta Commerce
     */
    public function generateXmlFeed(): string
    {
        $items = Item::where('apply_store', 1)
            ->whereNotNull('internal_id')
            ->with(['currency_type', 'category', 'brand', 'variants', 'variants.optionValues', 'variants.optionValues.option:id,name', 'images', 'warehouses'])
            ->get();

        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xml .= '<feed xmlns="http://www.w3.org/2005/Atom" xmlns:g="http://base.google.com/ns/1.0">' . "\n";
        $xml .= "  <title>Catálogo de productos</title>\n";
        $xml .= "  <link href=\"{$this->baseUrl}\" rel=\"alternate\" type=\"text/html\"/>\n";
        $xml .= "  <updated>" . now()->toIso8601String() . "</updated>\n";

        foreach ($this->feedEntries($items) as [$item, $variant]) {
            $xml .= $this->buildEntry($item, $variant);
        }

        $xml .= "</feed>\n";

        // Guardar en storage público
        // Un archivo POR TIENDA: antes todas escribían el mismo nombre en el
        // storage del sistema y se pisaban.
        $path = $this->feedPath('xml');
        Storage::disk('public')->put($path, $xml);

        // Log
        MarketplaceSyncLog::log($this->channel->id, 'generate_feed', 'push', function ($log) use ($items) {
            return ['processed' => $items->count(), 'success' => $items->count(), 'failed' => 0];
        });

        return $xml;
    }

    /**
     * Qué entra al catálogo: [item, variante|null]. Sin foto no se anuncia
     * (antes viajaba el placeholder «imagen no disponible»). La variante
     * necesita foto propia; si ninguna la tiene, va el padre con la suya.
     * Misma regla que ProductFeedRowBuilder y el feed del marketplace.
     */
    protected function feedEntries($items): array
    {
        $conFoto = fn ($img) => $img && $img !== 'imagen-no-disponible.jpg';
        $entries = [];

        foreach ($items as $item) {
            $variants = $item->has_variants ? $item->variants->where('is_active', true) : collect();
            $withImage = $variants->filter(fn ($v) => $conFoto($v->image));

            if ($withImage->isNotEmpty()) {
                foreach ($withImage as $variant) {
                    $entries[] = [$item, $variant];
                }
            } elseif ($conFoto($item->image)) {
                $entries[] = [$item, null];
            }
        }

        return $entries;
    }

    protected function buildEntry(Item $item, $variant = null): string
    {
        $id = $variant ? "{$item->internal_id}-{$variant->sku}" : $item->internal_id;
        $title = $variant ? "{$item->description} - {$variant->display_name}" : $item->description;
        $price = $variant ? ($variant->sale_unit_price ?: $item->sale_unit_price) : $item->sale_unit_price;
        $stock = $variant ? (int) $variant->stock : (int) $item->stock;
        $availability = $stock > 0 ? 'in stock' : 'out of stock';
        $currency = $item->currency_type->id ?? 'PEN';
        $link = "{$this->baseUrl}/item/" . ($item->slug ?: $item->id);
        // El clic del anuncio de una variante debe caer en esa variante.
        if ($variant) {
            $link .= '?variant=' . $variant->id;
        }
        // Meta exige marca: sin marca propia va el nombre de la tienda, igual
        // que en el feed del marketplace.
        $brand = $item->brand->name ?: ($this->storeName() ?: 'Sin marca');
        $category = $item->category->name ?: 'General';
        [$color, $size] = $this->variantColorSize($variant);

        // Imagen
        $image = $item->image && $item->image !== 'imagen-no-disponible.jpg'
            ? url("storage/uploads/items/{$item->image}")
            : url('logo/imagen-no-disponible.jpg');

        if ($variant && $variant->image) {
            $image = url("storage/uploads/items/{$variant->image}");
        }

        // Imágenes adicionales
        $additionalImages = '';
        if ($item->images && $item->images->count() > 0) {
            foreach ($item->images->take(5) as $img) {
                if ($img->image && $img->image !== 'imagen-no-disponible.jpg') {
                    $imgUrl = url("storage/uploads/items/{$img->image}");
                    $additionalImages .= "    <g:additional_image_link>" . e($imgUrl) . "</g:additional_image_link>\n";
                }
            }
        }

        $description = strip_tags($item->name ?: $item->description);
        $description = substr($description, 0, 5000);

        return "  <entry>\n"
             . "    <g:id>" . e($id) . "</g:id>\n"
             . "    <g:title>" . e(substr($title, 0, 150)) . "</g:title>\n"
             . "    <g:description>" . e($description) . "</g:description>\n"
             . "    <g:link>" . e($link) . "</g:link>\n"
             . "    <g:image_link>" . e($image) . "</g:image_link>\n"
             . $additionalImages
             . "    <g:availability>{$availability}</g:availability>\n"
             . "    <g:price>" . number_format($price, 2, '.', '') . " {$currency}</g:price>\n"
             . "    <g:brand>" . e($brand) . "</g:brand>\n"
             . "    <g:condition>new</g:condition>\n"
             . "    <g:product_type>" . e($category) . "</g:product_type>\n"
             . "    <g:item_group_id>" . e($item->internal_id) . "</g:item_group_id>\n"
             . ($color ? "    <g:color>" . e($color) . "</g:color>\n" : '')
             . ($size  ? "    <g:size>"  . e($size)  . "</g:size>\n"  : '')
             . "    <g:inventory>" . $stock . "</g:inventory>\n"
             . "  </entry>\n";
    }

    /**
     * Color y talla de una variante a partir de sus opciones.
     *
     * Meta sólo agrupa variantes por `color` y `size`; mandar "Rojo / M" entero
     * dentro de `g:size` —como se hacía— deja al catálogo sin poder ofrecer el
     * selector y trata cada combinación como un producto suelto.
     *
     * @return array{0:?string,1:?string}
     */
    protected function variantColorSize($variant): array
    {
        if (!$variant || !$variant->relationLoaded('optionValues')) {
            return [null, null];
        }

        $color = null;
        $size  = null;
        $otros = [];

        foreach ($variant->optionValues as $value) {
            $name = mb_strtolower((string) ($value->option->name ?? ''));

            if (str_contains($name, 'color')) {
                $color = $value->value;
            } elseif (str_contains($name, 'talla') || str_contains($name, 'size')
                   || str_contains($name, 'tama')  || str_contains($name, 'medida')) {
                $size = $value->value;
            } else {
                $otros[] = $value->value;
            }
        }

        // Los nombres de opción los escribe cada tienda: «medias», «Modelo»…
        // Lo que no se reconoce va a `size` antes que perderlo.
        if ($size === null && $otros) {
            $size = implode(' / ', $otros);
        }

        return [$color, $size];
    }

    // ══════════════════════════════════════════════════════════════
    // CSV FEED — Alternativa para importación directa
    // ══════════════════════════════════════════════════════════════

    public function generateCsvFeed(): string
    {
        $items = Item::where('apply_store', 1)
            ->whereNotNull('internal_id')
            ->with(['currency_type', 'category', 'brand', 'variants', 'variants.optionValues', 'variants.optionValues.option:id,name', 'warehouses'])
            ->get();

        $header = "id,item_group_id,title,description,availability,condition,price,link,image_link,brand,product_type,color,size,inventory\n";
        $rows = '';

        foreach ($this->feedEntries($items) as [$item, $variant]) {
            $rows .= $this->buildCsvRow($item, $variant);
        }

        $csv = $header . $rows;
        Storage::disk('public')->put($this->feedPath('csv'), $csv);
        return $csv;
    }

    protected function buildCsvRow(Item $item, $variant = null): string
    {
        $id = $variant ? "{$item->internal_id}-{$variant->sku}" : $item->internal_id;
        $title = $variant ? "{$item->description} - {$variant->display_name}" : $item->description;
        $price = $variant ? ($variant->sale_unit_price ?: $item->sale_unit_price) : $item->sale_unit_price;
        $stock = $variant ? (int) $variant->stock : (int) $item->stock;
        $availability = $stock > 0 ? 'in stock' : 'out of stock';
        $link = "{$this->baseUrl}/item/" . ($item->slug ?: $item->id);
        if ($variant) {
            $link .= '?variant=' . $variant->id;
        }

        // La variante manda su propia foto; sin esto todas las tallas y colores
        // llegaban al catálogo con la misma imagen del padre.
        $imageFile = ($variant && $variant->image) ? $variant->image : $item->image;
        $image = $imageFile ? url("storage/uploads/items/{$imageFile}") : '';

        $brand = $item->brand->name ?: '';
        $category = $item->category->name ?: '';
        [$color, $size] = $this->variantColorSize($variant);

        return '"' . str_replace('"', '""', $id) . '",'
             . '"' . str_replace('"', '""', (string) $item->internal_id) . '",'
             . '"' . str_replace('"', '""', substr($title, 0, 150)) . '",'
             . '"' . str_replace('"', '""', substr($item->description, 0, 500)) . '",'
             . '"' . $availability . '",'
             . '"new",'
             . '"' . number_format($price, 2, '.', '') . ' PEN",'
             . '"' . $link . '",'
             . '"' . $image . '",'
             . '"' . str_replace('"', '""', $brand) . '",'
             . '"' . str_replace('"', '""', $category) . '",'
             . '"' . str_replace('"', '""', (string) $color) . '",'
             . '"' . str_replace('"', '""', (string) $size) . '",'
             . $stock . "\n";
    }

    /** https://{tienda}.ebaemy.com/ecommerce, resuelto desde el tenant activo. */
    protected function storefrontUrl(): string
    {
        try {
            $website = app(\Hyn\Tenancy\Environment::class)->tenant();
            $fqdn = $website ? optional($website->hostnames()->orderBy('id')->first())->fqdn : null;
            if ($fqdn) {
                return 'https://' . $fqdn . '/ecommerce';
            }
        } catch (\Throwable $_) {}
        return url('/ecommerce');
    }

    protected function storeName(): ?string
    {
        try {
            return trim((string) optional(\App\Models\Tenant\Company::first())->trade_name) ?: null;
        } catch (\Throwable $_) {
            return null;
        }
    }

    /** feeds/meta-catalog-{tienda}.{ext}: un archivo por tienda. */
    protected function feedPath(string $ext): string
    {
        $host = parse_url($this->baseUrl, PHP_URL_HOST) ?: 'tienda';
        $slug = preg_replace('/[^a-z0-9]+/', '-', strtolower(explode('.', $host)[0] ?: $host));
        return 'feeds/meta-catalog-' . trim($slug, '-') . '.' . $ext;
    }
}
