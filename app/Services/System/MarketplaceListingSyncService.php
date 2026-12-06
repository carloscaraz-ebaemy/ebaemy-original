<?php

namespace App\Services\System;

use App\Models\System\Client;
use App\Models\System\MarketplaceCategory;
use App\Models\System\MarketplaceListing;
use App\Models\System\MarketplaceListingOption;
use App\Models\System\MarketplaceListingOptionValue;
use App\Models\System\MarketplaceListingVariant;
use App\Services\Tenant\PromotionEngine;
use Hyn\Tenancy\Environment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Mantiene sincronizado el índice central `marketplace_listings` con los items
 * publicables de cada tenant. Se usa desde:
 *   - ebaemy-marketplace:sync (cron cada 30 min, full sweep)
 *   - ItemController::marketplaceToggle (sync instantáneo al activar toggle)
 *
 * El servicio cambia la conexión via hyn Environment entre el tenant y el
 * central según corresponda, y siempre restaura el estado original al salir.
 */
class MarketplaceListingSyncService
{
    /**
     * Sincroniza UN item de UN tenant. Usado para feedback inmediato al
     * activar el toggle desde el tenant.
     *
     * @return MarketplaceListing|null  listing actualizado o null si se borró
     */
    public function syncItem(int $hostnameId, int $remoteItemId): ?MarketplaceListing
    {
        $client = Client::where('hostname_id', $hostnameId)->with('hostname.website')->first();
        if (!$client || !$client->hostname || !$client->hostname->website) {
            Log::warning('MarketplaceListingSyncService: tenant no encontrado', compact('hostnameId'));
            return null;
        }

        $tenancy = app(Environment::class);
        $originalTenant = $tenancy->tenant();

        try {
            $tenancy->tenant($client->hostname->website);

            $row = DB::connection('tenant')->table('items')->where('id', $remoteItemId)->first();
            if (!$row) {
                return null;
            }

            $payload = $this->buildPayload($row, $client, $hostnameId);

            $tenancy->tenant(null);

            if (!$row->marketplace_publishable || $row->active == 0 || ($row->mp_status ?? '') === 'rejected') {
                // Pausar el listing sin borrarlo para conservar histórico
                $listing = MarketplaceListing::where('hostname_id', $hostnameId)
                    ->where('remote_item_id', $remoteItemId)
                    ->first();
                if ($listing) {
                    $listing->update([
                        'is_active' => false,
                        'status'    => 'paused',
                        'synced_at' => now(),
                    ]);
                }
                return $listing;
            }

            $listing = self::upsertListing(
                ['hostname_id' => $hostnameId, 'remote_item_id' => $remoteItemId],
                $payload
            );

            // Si el item tiene variantes, espejarlas en marketplace_listing_variants.
            // Cambiamos a tenant para leer item_variants y volvemos a system para
            // upsertar — el helper se encarga de las conexiones internamente.
            if ($listing && !empty($payload['has_variants'])) {
                $tenancy->tenant($client->hostname->website);
                $this->syncVariants($listing, $row);
                $tenancy->tenant(null);

                // Subir al listing el estado de oferta agregado de sus variantes.
                //
                // Al armar el payload se salta PromotionEngine cuando el item
                // tiene variantes, porque la promo se calcula por variante. Pero
                // ese resultado no volvía nunca al listing padre, y la card del
                // listado lee `$listing->is_on_offer`: una polera con una talla
                // en oferta no mostraba badge de descuento en ninguna parte del
                // listado, y el descuento solo se descubría entrando a la ficha.
                $this->aggregateVariantOfferToListing($listing);
            } elseif ($listing) {
                // Si dejó de tener variantes (las desactivó todas en el tenant),
                // marcamos las espejadas como inactivas.
                MarketplaceListingVariant::where('listing_id', $listing->id)
                    ->update(['is_active' => false]);
            }

            return $listing;
        } catch (\Throwable $e) {
            Log::error('MarketplaceListingSyncService::syncItem failed', [
                'hostname_id'  => $hostnameId,
                'remote_item_id' => $remoteItemId,
                'error'        => $e->getMessage(),
            ]);
            return null;
        } finally {
            $tenancy->tenant($originalTenant ?: null);
        }
    }

    /**
     * updateOrCreate del listing sin que `synced_at` cuente como cambio.
     *
     * El payload siempre trae `synced_at => now()`, así que el listing quedaba
     * «sucio» en cada pasada del cron (cada 30 min) y Eloquent renovaba
     * `updated_at` aunque el producto no hubiera cambiado. Ese `updated_at` es
     * el `<lastmod>` del sitemap: Google recibía 264 de 323 fichas «modificadas»
     * cada media hora y deja de fiarse de un lastmod que siempre cambia.
     * Ahora `updated_at` solo se mueve con un cambio real y `synced_at` se
     * escribe aparte, sin tocarlo.
     *
     * Segunda trampa: las columnas JSON (`shipping`). MySQL guarda el JSON con
     * las claves reordenadas y Eloquent compara los arrays con ===, que exige
     * el mismo orden: la politica de envio salia «cambiada» en cada pasada y
     * las 104 fichas de las tiendas que la tienen seguian renovando la fecha.
     * Se comparan por contenido y, si es el mismo, no se reescriben.
     */
    public static function upsertListing(array $key, array $payload): MarketplaceListing
    {
        $syncedAt = $payload['synced_at'] ?? now();
        unset($payload['synced_at']);

        $listing = MarketplaceListing::firstOrNew($key);
        if ($listing->exists) {
            foreach ($payload as $campo => $valor) {
                if (is_array($valor) && self::mismoJson($listing->{$campo}, $valor)) {
                    unset($payload[$campo]);
                }
            }
        }
        $listing->fill($payload)->save();

        // toBase(): el update del query builder de Eloquent añadiría updated_at.
        MarketplaceListing::query()->whereKey($listing->getKey())->toBase()
            ->update(['synced_at' => $syncedAt]);
        $listing->synced_at = $syncedAt;
        $listing->syncOriginalAttribute('synced_at');

        return $listing;
    }

    /** Mismo contenido JSON sin importar el orden de las claves de los objetos. */
    private static function mismoJson($actual, array $nuevo): bool
    {
        if (!is_array($actual)) {
            return false;
        }
        $ordenar = function ($v) use (&$ordenar) {
            if (!is_array($v)) return $v;
            if (!array_is_list($v)) ksort($v);
            return array_map($ordenar, $v);
        };
        return $ordenar($actual) == $ordenar($nuevo);
    }

    /**
     * Normaliza texto para búsqueda: minúsculas + sin acentos + espacios
     * colapsados. Usado tanto al indexar (search_text) como al consultar
     * (MarketplaceListing::scopeSearch) para que ambos lados coincidan.
     */
    public static function normalizeForSearch(string $text): string
    {
        return mb_substr(static::normalizeWords($text), 0, 500, 'UTF-8');
    }

    /** Largo de `search_text` si aún no se ha ampliado la columna. */
    private const SEARCH_TEXT_LEGACY_MAX = 500;

    /** Lo que admite hoy la columna `search_text` (cacheado por proceso). */
    private static ?int $searchTextMax = null;

    /**
     * Construye `marketplace_listings.search_text`, el índice del buscador.
     *
     * `$decisivo` va en orden de importancia (título, marca, categorías,
     * variantes, nombre) y entra ENTERO y primero. Después, con lo que quede
     * hasta el largo de la columna, las palabras útiles de la descripción
     * (`mp_notes` sin HTML): sin palabras de relleno, sin las de menos de 3
     * letras y sin repetir las que ya están. Así «arbol pino verde» encuentra
     * el «Pino Americano» cuya descripción dice «color verde intenso», y una
     * descripción larga nunca empuja fuera del índice la categoría o las
     * variantes.
     *
     * Las medidas se llevan a su forma canónica (SearchMeasures): «2.1 m» y
     * «210 cm» quedan las dos como «210cm», igual que en la consulta.
     *
     * @param array<int,string|null> $decisivo
     */
    public static function buildSearchText(array $decisivo, ?string $descripcion = null): string
    {
        $max = static::searchTextMax();

        $base = SearchMeasures::normalize(static::normalizeWords(implode(' ', array_map('strval', $decisivo))));
        $base = mb_substr($base, 0, $max, 'UTF-8');

        $descripcion = trim((string) $descripcion);
        if ($descripcion === '' || mb_strlen($base) >= $max - 4) {
            return trim($base);
        }

        // Sin HTML: las etiquetas separan palabras («<p>uno</p><p>dos</p>»).
        $texto = html_entity_decode(strip_tags(preg_replace('/<[^>]*>/', ' $0 ', $descripcion)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $texto = SearchMeasures::normalize(static::normalizeWords($texto));

        $ya = array_flip(preg_split('/[^\p{L}\p{N}]+/u', $base, -1, PREG_SPLIT_NO_EMPTY));
        $relleno = array_flip(MarketplaceListing::STOPWORDS);
        $extra = '';
        foreach (preg_split('/[^\p{L}\p{N}]+/u', $texto, -1, PREG_SPLIT_NO_EMPTY) as $palabra) {
            if (mb_strlen($palabra) < 3 || isset($ya[$palabra]) || isset($relleno[$palabra])) {
                continue;
            }
            if (mb_strlen($base) + mb_strlen($extra) + mb_strlen($palabra) + 1 > $max) {
                break;
            }
            $ya[$palabra] = true;
            $extra .= ' ' . $palabra;
        }

        return trim($base . $extra);
    }

    /**
     * Largo real de la columna: 1000 tras la migración
     * 2026_11_18_000001; 500 si aún no se ha corrido. Así desplegar el código
     * antes que la migración no rompe el sync con «Data too long».
     */
    public static function searchTextMax(): int
    {
        if (static::$searchTextMax !== null) {
            return static::$searchTextMax;
        }
        try {
            $len = DB::connection('system')->selectOne(
                "SELECT CHARACTER_MAXIMUM_LENGTH AS l FROM information_schema.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'marketplace_listings' AND COLUMN_NAME = 'search_text'"
            );
            $n = (int) ($len->l ?? 0);
        } catch (\Throwable $e) {
            $n = 0;
        }

        return static::$searchTextMax = $n > 0 ? $n : self::SEARCH_TEXT_LEGACY_MAX;
    }

    /** Minúsculas, sin tildes y espacios colapsados, SIN cortar. */
    private static function normalizeWords(string $text): string
    {
        $text = mb_strtolower(trim($text), 'UTF-8');
        $map = [
            'á'=>'a','à'=>'a','ä'=>'a','â'=>'a','ã'=>'a',
            'é'=>'e','è'=>'e','ë'=>'e','ê'=>'e',
            'í'=>'i','ì'=>'i','ï'=>'i','î'=>'i',
            'ó'=>'o','ò'=>'o','ö'=>'o','ô'=>'o','õ'=>'o',
            'ú'=>'u','ù'=>'u','ü'=>'u','û'=>'u',
            'ñ'=>'n','ç'=>'c',
        ];
        $text = strtr($text, $map);
        $text = preg_replace('/\s+/', ' ', $text);
        return trim($text);
    }

    /**
     * Construye el payload para insertar/actualizar en marketplace_listings.
     * Requiere estar conectado al tenant antes de llamar.
     */
    public function buildPayload(object $item, Client $client, int $hostnameId): array
    {
        // Stock DISPONIBLE (físico − comprometido), por almacén y sin negativos,
        // igual que las variantes. Antes se sumaba la columna legacy `stock` y se
        // anunciaba como libre lo ya apartado por pedidos pendientes.
        $stock = (int) DB::connection('tenant')->table('item_warehouse')
            ->where('item_id', $item->id)
            ->selectRaw('COALESCE(SUM(GREATEST(0, COALESCE(stock_physical, 0) - COALESCE(stock_committed, 0))), 0) AS available')
            ->value('available');

        $fqdn = $client->hostname->fqdn;

        // F6: usar la variante _mp (1080x1080 cuadrado) para cards del marketplace.
        // Generada por ImageProcessingService o por el comando backfill-variants.
        // Si el archivo _mp no existe (item muy viejo nunca regenerado), el front
        // cae al main en el render — pero el sync no puede verificar el archivo
        // cross-server, así que confiamos en que el backfill ya pasó.
        $imageUrl = $item->image
            ? 'https://' . $fqdn . '/storage/uploads/items/' . \App\Services\Tenant\ImageProcessingService::variantFilename($item->image, '_mp')
            : null;

        // Miniatura de 512px (`_medium`) para el srcset de la card. La `_mp` de
        // 1080x1080 pesa 4-5 veces mas y la card la pinta a ~260px, asi que
        // servirla a pelo multiplica el peso de la home por nada. Aqui SI se
        // comprueba el archivo (el disco de imagenes es plano y compartido por
        // todos los tenants) porque los productos anteriores al pipeline no
        // tienen variantes: si no esta, la columna queda NULL y la card cae a
        // `image_url`. Ver project_imagen_estandar para el caso del guion.
        $thumbImageUrl = $item->image
            ? $this->resolveThumbUrl($fqdn, (string) $item->image)
            : null;

        // Segunda imagen para efecto hover en cards del marketplace.
        // Tomamos la primera fila de item_images (galería del producto)
        // distinta de la principal del item. Si no hay galería, queda NULL
        // y la UI cae al efecto hover normal sin cambio de imagen.
        $secondImageFile = DB::connection('tenant')->table('item_images')
            ->where('item_id', $item->id)
            ->whereNotNull('image')
            ->where('image', '!=', '')
            ->when(!empty($item->image), fn($q) => $q->where('image', '!=', $item->image))
            ->orderBy('id')
            ->value('image');
        $secondaryImageUrl = $secondImageFile
            ? 'https://' . $fqdn . '/storage/uploads/items/' . $secondImageFile
            : null;

        // Galería completa (hasta 5 fotos) para slideshow al hover en cards.
        // Tomamos TODAS las item_images, las prefijamos con el FQDN del tenant.
        $galleryFiles = DB::connection('tenant')->table('item_images')
            ->where('item_id', $item->id)
            ->whereNotNull('image')
            ->where('image', '!=', '')
            ->orderBy('id')
            ->limit(5)
            ->pluck('image');

        $galleryImageUrls = $galleryFiles
            ->map(fn($f) => 'https://' . $fqdn . '/storage/uploads/items/' . $f)
            ->values()
            ->all();
        // Incluimos también la principal al inicio para que el slideshow
        // empiece desde ella y rote hacia las extras.
        if ($item->image) {
            array_unshift(
                $galleryImageUrls,
                'https://' . $fqdn . '/storage/uploads/items/' . \App\Services\Tenant\ImageProcessingService::variantFilename($item->image, '_mp')
            );
        }
        // Deduplica preservando orden + descarta nulls/vacíos
        $galleryImageUrls = array_values(array_unique(array_filter($galleryImageUrls)));
        // Solo guardamos si hay 2+ imágenes (sin galería no tiene sentido el slideshow)
        $galleryImageUrls = count($galleryImageUrls) >= 2 ? $galleryImageUrls : null;

        $categoryName = null;
        if (!empty($item->category_id)) {
            $categoryName = DB::connection('tenant')->table('categories')
                ->where('id', $item->category_id)
                ->value('name');
        }

        $brandName = null;
        if (!empty($item->brand_id)) {
            $brandName = DB::connection('tenant')->table('brands')
                ->where('id', $item->brand_id)
                ->value('name');
        }

        // Tienda vendedora: trade_name comercial y logo desde Company del tenant
        [$tenantName, $tenantLogoUrl] = $this->resolveTenantBranding($fqdn, $client);

        // WhatsApp del vendedor — para el botón "Consultar por WhatsApp" en
        // marketplace/show. Mismo número que usa el botón de WhatsApp de la
        // tienda ecommerce, que toma `configuration_ecommerce.phone_whatsapp`.
        // Prioridad:
        //   1. whatsapp_vendor_number   (número dedicado al marketplace, si lo hay)
        //   2. phone_whatsapp           (el de la tienda ecommerce — el más usado)
        //   3. information_contact_phone (teléfono de contacto de la tienda)
        //   4. configuration.phone_whatsapp (global del tenant)
        // Si nada califica, el blade cae al formulario de consulta.
        $sellerWhatsapp = null;
        try {
            $cfg = DB::connection('tenant')->table('configuration_ecommerce')
                ->first(['whatsapp_vendor_number', 'phone_whatsapp', 'information_contact_phone']);
            $candidate = ($cfg->whatsapp_vendor_number ?? null)
                ?: ($cfg->phone_whatsapp ?? null)
                ?: ($cfg->information_contact_phone ?? null);
            // Fallback global del tenant (configuration.phone_whatsapp).
            if (!$candidate) {
                $candidate = DB::connection('tenant')->table('configuration')
                    ->value('phone_whatsapp');
            }
            $sellerWhatsapp = $this->normalizeWhatsapp($candidate);
        } catch (\Throwable $e) {
            $sellerWhatsapp = null;
        }

        // Variantes y promo: calculamos en helpers separados para mantener
        // este método legible. El orden importa — si has_variants=true,
        // saltamos PromotionEngine (las promos por variante quedan para
        // Fase 0.B con marketplace_listing_variants).
        $variantInfo = $this->resolveVariantInfo($item, (int) $stock);
        $offerInfo   = $variantInfo['has_variants']
            ? $this->emptyOfferInfo()
            : $this->resolveOfferInfo($item, (float) ($item->sale_unit_price ?? 0));

        // Packs/conjuntos: si item.is_set=true, listamos componentes con
        // cantidades. El stock real del pack es min(comp.stock / qty_in_pack)
        // así no oversold cuando un componente se queda corto.
        $packInfo = $this->resolvePackInfo($item, $fqdn);

        return [
            'hostname_id'       => $hostnameId,
            'tenant_fqdn'       => $fqdn,
            'tenant_name'       => $tenantName,
            'tenant_logo_url'   => $tenantLogoUrl,
            'tenant_verified'   => (bool) ($client->is_verified ?? false),
            'seller_whatsapp'   => $sellerWhatsapp,
            // Política de envío de la tienda (null = sin confirmar → «A coordinar»).
            'shipping'          => $this->storeShippingSummary($hostnameId),
            'client_id'         => $client->id,
            'remote_item_id'    => $item->id,
            'title'             => Str::limit((string) ($item->description ?: $item->name ?: 'Producto'), 250, ''),
            'slug'              => $this->buildSlug($item, $hostnameId),
            'internal_id'       => $item->internal_id ?? null,
            // Respaldo igual que la tienda y los feeds (ProductFeedRowBuilder):
            // mp_notes manda; si falta, `items.name` (donde muchas tiendas
            // guardan el texto) siempre que no sea un simple duplicado del
            // título. short_description lleva ese texto cuando aporta algo.
            'short_description' => $this->distinctShortText($item),
            'description'       => ($item->mp_notes ?? null) ?: $this->distinctShortText($item, 5000),
            'image_url'         => $imageUrl,
            'thumb_image_url'   => $thumbImageUrl,
            'secondary_image_url' => $secondaryImageUrl,
            'gallery_image_urls'  => $galleryImageUrls,
            'category_name'     => $categoryName,
            'marketplace_category_id' => $item->marketplace_category_id ?? null,
            'brand_name'        => $brandName,

            // Texto de búsqueda normalizado (sin acentos, minúsculas) para que el
            // buscador sea insensible a tildes/mayúsculas sin depender de la
            // colación de MySQL. Lo consume MarketplaceListing::scopeSearch.
            //
            // Lleva también el nombre corto si difiere del título y los nombres
            // de las variantes (color, talla): sin ellos «polo rojo» no
            // encontraba un «Polo básico» con variante Rojo.
            //
            // El índice tiene un largo máximo (ver buildSearchText): lo corto
            // y decisivo va antes, y la descripción solo rellena lo que sobra.
            // Hay tiendas que usan `name` para la descripción larga: como
            // nombre entra solo si es corto; si no, cuenta como descripción
            // (la misma que la ficha: mp_notes y, si falta, ese `name`).
            'search_text'       => self::buildSearchText([
                (string) ($item->description ?: $item->name ?: ''),
                (string) $brandName,
                (string) $categoryName,
                $this->officialCategoryTerms($item->marketplace_category_id ?? null),
                $variantInfo['has_variants'] ? $this->variantSearchTerms($item) : '',
                ($item->name && $item->name !== $item->description && mb_strlen($item->name) <= 120) ? $item->name : '',
            ], ($item->mp_notes ?? null) ?: $this->distinctShortText($item, 5000)),

            // Precio "principal" mostrado en cards. Para items con variantes
            // usamos el min — el cliente verá "Desde S/X" derivado de min_price.
            'price'             => $variantInfo['has_variants']
                ? (float) ($variantInfo['min_price'] ?? $item->sale_unit_price ?? 0)
                : (float) ($item->sale_unit_price ?? 0),

            // Override manual del tenant (items.mp_price) o flash_sale.
            // Si el resolveOfferInfo detecto un flash_sale activo, su
            // flash_price toma precedencia para que el marketplace muestre
            // el precio rebajado de la promo, no el sale_unit_price normal.
            'mp_price'          => isset($offerInfo['_flash_price'])
                ? (float) $offerInfo['_flash_price']
                : ((isset($item->mp_price) && (float) $item->mp_price > 0) ? (float) $item->mp_price : null),

            // ── Bloque OFERTAS ──
            'is_on_offer'       => $offerInfo['is_on_offer'],
            'original_price'    => $offerInfo['original_price'],
            'offer_ends_at'     => $offerInfo['offer_ends_at'],
            'discount_pct'      => $offerInfo['discount_pct'],
            'discount_source'   => $offerInfo['discount_source'] ?? null,

            // ── Bloque VARIANTES ──
            'has_variants'      => $variantInfo['has_variants'],
            'min_price'         => $variantInfo['min_price'],
            'max_price'         => $variantInfo['max_price'],

            // ── Bloque PACKS ──
            'is_pack'           => $packInfo['is_pack'],
            'pack_contents'     => $packInfo['contents'],
            'pack_stock'        => $packInfo['stock'],

            // Stock final: packs usan su stock armable (limitado por componente),
            // variantes la suma de variants, items normales el stock del warehouse.
            'stock'             => max(0, (int) (
                $packInfo['is_pack'] ? ($packInfo['stock'] ?? 0)
                : ($variantInfo['has_variants'] ? $variantInfo['stock'] : $stock)
            )),
            'status'            => $item->mp_status ?? 'active',
            // Tienda sin política de envío con la gracia vencida: queda pausada
            // hasta que la confirme (marketplace:enforce-shipping). El sync
            // la reactiva solo en cuanto confirma.
            'is_active'         => !$this->pausedForShipping($hostnameId),
            'synced_at'         => now(),
        ];
    }

    /** ¿Esta tienda está pausada por no confirmar envíos? (una consulta por tienda y pasada) */
    private array $shippingPause = [];
    private function pausedForShipping(int $hostnameId): bool
    {
        if (!array_key_exists($hostnameId, $this->shippingPause)) {
            $paused = false;
            try {
                if (\App\Console\Commands\MarketplaceEnforceShipping::graceExpired($hostnameId)) {
                    $ship = app(\App\Services\Tenant\StoreShipping::class);
                    $paused = $ship->available() && !$ship->isConfirmed();
                }
            } catch (\Throwable $_) {}
            $this->shippingPause[$hostnameId] = $paused;
        }
        return $this->shippingPause[$hostnameId];
    }

    /**
     * `items.name` si aporta algo distinto del título (`items.description`);
     * null si está vacío o es el mismo texto (ignorando mayúsculas/espacios).
     */
    private function distinctShortText(object $item, int $limit = 300): ?string
    {
        $name = trim((string) ($item->name ?? ''));
        if ($name === '') {
            return null;
        }
        $title = trim((string) ($item->description ?? ''));
        if (mb_strtolower(preg_replace('/\s+/', ' ', $name)) === mb_strtolower(preg_replace('/\s+/', ' ', $title))) {
            return null;
        }

        return mb_strlen($name) > $limit ? mb_substr($name, 0, $limit) : $name;
    }

    /** Nombres de categoría oficial ya resueltos en esta pasada, por id. */
    private array $officialCategoryTermsCache = [];

    /**
     * Nombre de la categoría OFICIAL del marketplace y el de su madre, para el
     * índice de búsqueda. La categoría de la tienda no basta: alasitas tiene
     * sus pinos navideños en «Navidad 2025» y titulados «🎄 Pino Americano»,
     * así que buscar «árboles» no los encontraba aunque estaban bien
     * clasificados en Navidad › Árboles de Navidad (2026-11-17).
     */
    private function officialCategoryTerms($categoryId): string
    {
        if (!$categoryId) {
            return '';
        }

        return $this->officialCategoryTermsCache[$categoryId] ??= (function () use ($categoryId) {
            $nodo = MarketplaceCategory::query()->with('parent:id,name')->find($categoryId, ['id', 'name', 'parent_id']);
            if (!$nodo) {
                return '';
            }
            return trim($nodo->name . ' ' . ($nodo->parent->name ?? ''));
        })();
    }

    /**
     * Palabras de las variantes activas para el índice de búsqueda: sus
     * nombres («Rojo / M») sin repetir. Requiere estar conectado al tenant.
     */
    private function variantSearchTerms(object $item): string
    {
        try {
            $nombres = DB::connection('tenant')->table('item_variants')
                ->where('item_id', $item->id)
                ->where('is_active', true)
                ->whereNotNull('display_name')
                ->pluck('display_name');
        } catch (\Throwable $e) {
            return '';
        }

        $palabras = preg_split('/[\s\/,\-]+/u', $nombres->implode(' '), -1, PREG_SPLIT_NO_EMPTY);

        return implode(' ', array_unique(array_map(
            fn ($p) => mb_strtolower($p, 'UTF-8'),
            $palabras
        )));
    }

    /**
     * Si el item tiene variantes activas, devuelve has_variants=true con
     * min/max/sum sobre item_variants. NULL en sale_unit_price de variante
     * = hereda del padre (lógica del modelo ItemVariant).
     */
    private function resolveVariantInfo(object $item, int $fallbackStock): array
    {
        if (empty($item->has_variants)) {
            return [
                'has_variants' => false,
                'min_price'    => null,
                'max_price'    => null,
                'stock'        => $fallbackStock,
            ];
        }

        $parentPrice = (float) ($item->sale_unit_price ?? 0);

        // El stock agregado del listing sale de item_variant_warehouse (físico −
        // comprometido), no de la columna agregada item_variants.stock, que es
        // un derivado y podía ir desfasada respecto de la tabla por almacén.
        $row = DB::connection('tenant')->table('item_variants as iv')
            ->leftJoin('item_variant_warehouse as ivw', 'ivw.item_variant_id', '=', 'iv.id')
            ->where('iv.item_id', $item->id)
            ->where('iv.is_active', true)
            ->selectRaw('
                MIN(COALESCE(NULLIF(iv.sale_unit_price, 0), ?)) AS min_p,
                MAX(COALESCE(NULLIF(iv.sale_unit_price, 0), ?)) AS max_p,
                GREATEST(0, COALESCE(SUM(ivw.stock_physical), 0) - COALESCE(SUM(ivw.stock_committed), 0)) AS sum_stock,
                COUNT(DISTINCT iv.id) AS n
            ', [$parentPrice, $parentPrice])
            ->first();

        // Si has_variants=true pero no hay variantes activas, tratamos como
        // sin variantes para no quedarnos sin precio mostrable.
        if (!$row || (int) $row->n === 0) {
            return [
                'has_variants' => false,
                'min_price'    => null,
                'max_price'    => null,
                'stock'        => $fallbackStock,
            ];
        }

        return [
            'has_variants' => true,
            'min_price'    => (float) $row->min_p,
            'max_price'    => (float) $row->max_p,
            'stock'        => (int) $row->sum_stock,
        ];
    }

    /**
     * Calcula la oferta efectiva del item para el canal `marketplace`.
     *
     * Prioridad:
     *   1. mp_price manual (override del tenant). Si está debajo del precio,
     *      es oferta sin fecha de expiración.
     *   2. PromotionEngine + DiscountRule activas con channel='marketplace':
     *      simula cart de 1 unidad, calcula con commit=false y persiste el
     *      ends_at más cercano de las reglas aplicables.
     *   3. Sin promo → todos los flags en NULL/false.
     */
    private function resolveOfferInfo(object $item, float $salePrice): array
    {
        $mpPrice = (isset($item->mp_price) && (float) $item->mp_price > 0)
            ? (float) $item->mp_price : null;

        // Casos 1 + 1.5 combinados: precio MANUAL (items.mp_price) vs FLASH SALE.
        //
        // Regla: gana el MÁS BARATO para el cliente (mejor oferta visible, no
        // vendemos por encima de la mejor promo disponible). En empate gana la
        // Flash, porque su badge ⚡ + cuenta regresiva convierte mejor. Si
        // ninguno aplica, cae al PromotionEngine (caso 2) abajo.
        //
        // flash_sale: tenant.flash_sales + flash_sale_items, promos con contador
        // que el seller crea en su panel de Marketing (ej. "Sorprende a mamá...").
        $candidates = [];

        // Candidato A: override manual del tenant (items.mp_price)
        if ($mpPrice !== null && $mpPrice < $salePrice && $salePrice > 0) {
            $candidates[] = ['price' => $mpPrice, 'source' => 'manual', 'ends_at' => null, 'is_flash' => false];
        }

        // Candidato B: flash_sale del módulo Ecommerce (el más barato si hay varias)
        try {
            $flash = DB::connection('tenant')->table('flash_sale_items as fsi')
                ->join('flash_sales as fs', 'fs.id', '=', 'fsi.flash_sale_id')
                ->where('fsi.item_id', $item->id)
                ->where('fs.active', 1)
                ->where('fs.ends_at', '>', now())
                ->where(function ($q) {
                    $q->whereNull('fs.starts_at')->orWhere('fs.starts_at', '<=', now());
                })
                ->orderBy('fsi.flash_price')
                ->select('fsi.flash_price', 'fs.ends_at', 'fs.title')
                ->first();

            if ($flash && (float) $flash->flash_price > 0 && (float) $flash->flash_price < $salePrice) {
                $candidates[] = ['price' => (float) $flash->flash_price, 'source' => 'flash_sale', 'ends_at' => $flash->ends_at, 'is_flash' => true];
            }
        } catch (\Throwable $e) {
            Log::info('MarketplaceListingSyncService: flash_sale check skipped', [
                'item_id' => $item->id,
                'error'   => $e->getMessage(),
            ]);
            // Sigue: si hay candidato manual lo usamos; si no, caso 2.
        }

        if (!empty($candidates)) {
            // Mejor precio para el cliente; en empate (±0.001) gana la Flash.
            usort($candidates, function ($a, $b) {
                if (abs($a['price'] - $b['price']) < 0.001) {
                    return $b['is_flash'] <=> $a['is_flash']; // flash primero
                }
                return $a['price'] <=> $b['price'];
            });
            $win = $candidates[0];
            $offer = [
                'is_on_offer'     => true,
                'original_price'  => $salePrice,
                'offer_ends_at'   => $win['ends_at'],
                'discount_pct'    => (int) round((1 - $win['price'] / $salePrice) * 100),
                'discount_source' => $win['source'],
            ];
            // Si gana la Flash, su precio debe reflejarse en mp_price del listing
            // (lo consume syncOneListing). Si gana el manual, mp_price ya es items.mp_price.
            if ($win['is_flash']) {
                $offer['_flash_price'] = $win['price'];
            }
            return $offer;
        }

        // Caso 2: PromotionEngine.
        //
        // Antes solo buscabamos reglas atadas al canal type='marketplace'.
        // Problema: la mayoria de sellers crea promos para su tienda virtual
        // (canal 'ecommerce') y nunca configura un canal marketplace aparte.
        // Resultado: las ofertas que el comprador ve en alasitas.ebaemy.com
        // NO se propagaban al marketplace central. Bug reportado 2026-05-14.
        //
        // Fix: aceptamos reglas de marketplace Y de ecommerce. Logica:
        // si el seller hace una promo online, aplica a sus dos ventanas
        // online (su tienda + marketplace). Si quiere marketplace-only, puede
        // crear un canal marketplace con su propia regla — toma precedencia.
        if ($salePrice > 0) {
            try {
                // Buscamos cualquier canal online activo (marketplace o ecommerce).
                // Si hay marketplace dedicado, lo usamos; si no, fallback a ecommerce.
                $channel = DB::connection('tenant')->table('sales_channels')
                    ->where('is_active', true)
                    ->whereIn('type', ['marketplace', 'ecommerce'])
                    ->orderByRaw("FIELD(type, 'marketplace', 'ecommerce')") // prioridad
                    ->first();

                if ($channel) {
                    $cart = [[
                        'id'              => $item->id,
                        'item_id'         => $item->id,
                        'sale_unit_price' => $salePrice,
                        'quantity'        => 1,
                        'subtotal'        => $salePrice,
                    ]];

                    $promo = PromotionEngine::make($cart, $salePrice)
                        ->withChannel($channel->id, $channel->type)
                        ->calculate(false); // commit=false → no incrementa used_count

                    $ruleDiscount = (float) ($promo['rule_discount'] ?? 0);
                    if ($ruleDiscount > 0) {
                        // IDs de los canales online que vamos a considerar: marketplace
                        // y ecommerce (ambos). Reglas con channel_id NULL siempre aplican.
                        $onlineChannelIds = DB::connection('tenant')->table('sales_channels')
                            ->where('is_active', true)
                            ->whereIn('type', ['marketplace', 'ecommerce'])
                            ->pluck('id')->all();

                        $earliestEnd = DB::connection('tenant')->table('discount_rules')
                            ->where('is_active', true)
                            ->whereNotNull('ends_at')
                            ->where('ends_at', '>', now())
                            ->where(function ($q) use ($onlineChannelIds) {
                                $q->whereNull('channel_id')->orWhereIn('channel_id', $onlineChannelIds);
                            })
                            ->where(function ($q) use ($item) {
                                $q->whereNull('apply_item_id')
                                  ->orWhere('apply_item_id', $item->id)
                                  ->orWhere(function ($q2) use ($item) {
                                      if (!empty($item->category_id)) {
                                          $q2->where('apply_category_id', $item->category_id);
                                      }
                                  });
                            })
                            ->min('ends_at');

                        $hasFlash = DB::connection('tenant')->table('discount_rules')
                            ->where('is_active', true)
                            ->where('type', 'flash_sale')
                            ->whereNotNull('ends_at')
                            ->where('ends_at', '>', now())
                            ->where(function ($q) use ($onlineChannelIds) {
                                $q->whereNull('channel_id')->orWhereIn('channel_id', $onlineChannelIds);
                            })
                            ->where(function ($q) use ($item) {
                                $q->whereNull('apply_item_id')
                                  ->orWhere('apply_item_id', $item->id)
                                  ->orWhere(function ($q2) use ($item) {
                                      if (!empty($item->category_id)) {
                                          $q2->where('apply_category_id', $item->category_id);
                                      }
                                  });
                            })
                            ->exists();

                        return [
                            'is_on_offer'    => true,
                            'original_price' => $salePrice,
                            'offer_ends_at'  => $earliestEnd,
                            'discount_pct'   => (int) round(($ruleDiscount / $salePrice) * 100),
                            'discount_source'=> $hasFlash ? 'flash_sale' : 'rule',
                        ];
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('MarketplaceListingSyncService: PromotionEngine fallback', [
                    'item_id' => $item->id,
                    'error'   => $e->getMessage(),
                ]);
                // Sigue al fallback sin oferta
            }
        }

        // Caso final (último recurso): oferta "tipo Saga" vía compare_at_price.
        // No interfiere con flash sales / promos (que tienen precedencia arriba):
        // solo aplica si NINGUNA otra oferta ganó. Aquí el precio que paga el
        // cliente YA es sale_unit_price; compare_at_price es el precio normal
        // tachado. Vigencia opcional [compare_at_from, compare_at_until].
        $compareAt = (float) ($item->compare_at_price ?? 0);
        if ($salePrice > 0 && $compareAt > $salePrice && $this->compareAtActive($item)) {
            $ends = null;
            if (!empty($item->compare_at_until)) {
                try { $ends = \Illuminate\Support\Carbon::parse($item->compare_at_until)->endOfDay()->toDateTimeString(); } catch (\Throwable $e) {}
            }
            return [
                'is_on_offer'    => true,
                'original_price' => $compareAt,
                'offer_ends_at'  => $ends,
                'discount_pct'   => (int) round((1 - $salePrice / $compareAt) * 100),
                'discount_source'=> 'compare_at',
            ];
        }

        return $this->emptyOfferInfo();
    }

    /**
     * Resume en el listing la oferta de sus variantes, para que la card del
     * listado pueda mostrar el badge de descuento.
     *
     * Criterio:
     *   - is_on_offer    → alguna variante activa está en oferta
     *   - discount_pct   → el descuento MÁS ALTO entre ellas, que es el gancho
     *                      («hasta -30 %»), no un promedio que no existe
     *   - original_price → el precio tachado de la variante que marca el
     *                      min_price, para que el par «desde S/ X · antes S/ Y»
     *                      sea coherente y no mezcle dos variantes distintas
     *   - offer_ends_at  → el vencimiento más próximo: es el que de verdad
     *                      limita la promesa que ve el comprador
     */
    private function aggregateVariantOfferToListing(MarketplaceListing $listing): void
    {
        try {
            $variants = MarketplaceListingVariant::where('listing_id', $listing->id)
                ->where('is_active', true)
                ->get(['price', 'original_price', 'is_on_offer', 'discount_pct', 'offer_ends_at']);

            if ($variants->isEmpty()) {
                return;
            }

            $enOferta = $variants->where('is_on_offer', true);

            if ($enOferta->isEmpty()) {
                // Se acabaron las ofertas: hay que limpiar el badge, no dejarlo
                // colgado de un sync anterior.
                $listing->update($this->emptyOfferInfo());
                return;
            }

            // La variante más barata de las que están en oferta define el precio
            // tachado que acompaña al "desde".
            $masBarata = $enOferta->sortBy('price')->first();

            // ¿El descuento vale para todo el producto o solo para algunas tallas?
            // Si son todas y con el mismo porcentaje, «-30 %» es literal. Si no,
            // decirlo a secas exagera: solo una talla lo tiene. La card usa este
            // origen para escribir «hasta -30 %» en ese caso.
            $porcentajes = $enOferta->pluck('discount_pct')->unique();
            $parcial = $enOferta->count() !== $variants->count() || $porcentajes->count() > 1;

            $listing->update([
                'is_on_offer'    => true,
                'discount_pct'   => (int) $enOferta->max('discount_pct'),
                'original_price' => $masBarata->original_price,
                'offer_ends_at'  => $enOferta->whereNotNull('offer_ends_at')->min('offer_ends_at'),
                'discount_source'=> $parcial ? 'variant_partial' : 'variant',
            ]);
        } catch (\Throwable $e) {
            // El listing ya está guardado y vendible; el badge es un adorno.
            // Perderlo no justifica tumbar el sync del producto entero.
            Log::warning('MarketplaceListingSyncService::aggregateVariantOfferToListing failed', [
                'listing_id' => $listing->id,
                'error'      => $e->getMessage(),
            ]);
        }
    }

    /**
     * ¿La oferta de compare_at_price está vigente? (rango opcional)
     */
    private function compareAtActive($item): bool
    {
        try {
            $from  = $item->compare_at_from ?? null;
            $until = $item->compare_at_until ?? null;
            if ($from  && now()->lt(\Illuminate\Support\Carbon::parse($from)->startOfDay()))  return false;
            if ($until && now()->gt(\Illuminate\Support\Carbon::parse($until)->endOfDay()))    return false;
        } catch (\Throwable $e) {}
        return true;
    }

    private function emptyOfferInfo(): array
    {
        return [
            'is_on_offer'    => false,
            'original_price' => null,
            'offer_ends_at'  => null,
            'discount_pct'   => null,
            'discount_source'=> null,
        ];
    }

    /**
     * Si el item es un bundle (item.is_set=true), arma el detalle de
     * componentes para el marketplace. Devuelve:
     *   - is_pack: bool
     *   - contents: array<{item_id, name, quantity, image_url}> o null
     *   - stock: int max armable (limitado por componente) o null
     *
     * Si no es pack, devuelve flags vacíos. Idempotente y seguro: cualquier
     * error queda silenciado y el item se sincroniza como no-pack.
     */
    private function resolvePackInfo(object $item, string $fqdn): array
    {
        $empty = ['is_pack' => false, 'contents' => null, 'stock' => null];

        if (empty($item->is_set)) return $empty;

        try {
            // Join item_sets -> items (componentes) + item_warehouse. Disponible =
            // físico − comprometido, igual que el resto del sync y que la venta
            // (antes leía la columna legacy `stock` y anunciaba packs de más).
            $rows = DB::connection('tenant')->table('item_sets')
                ->join('items', 'items.id', '=', 'item_sets.individual_item_id')
                ->leftJoin('item_warehouse', 'item_warehouse.item_id', '=', 'items.id')
                ->where('item_sets.item_id', $item->id)
                ->selectRaw('
                    items.id        AS comp_id,
                    items.description AS comp_name,
                    items.image     AS comp_image,
                    item_sets.quantity AS qty_in_pack,
                    COALESCE(SUM(GREATEST(0, COALESCE(item_warehouse.stock_physical, 0) - COALESCE(item_warehouse.stock_committed, 0))), 0) AS comp_stock
                ')
                ->groupBy('items.id', 'items.description', 'items.image', 'item_sets.quantity')
                ->get();

            if ($rows->isEmpty()) {
                // is_set=true pero sin componentes: lo marcamos pack con stock=0
                return ['is_pack' => true, 'contents' => [], 'stock' => 0];
            }

            $contents = [];
            $minArmable = PHP_INT_MAX;

            foreach ($rows as $r) {
                $qty = max(1, (int) $r->qty_in_pack);
                $compStock = max(0, (int) $r->comp_stock);
                $armable = intdiv($compStock, $qty);
                $minArmable = min($minArmable, $armable);

                $contents[] = [
                    'item_id'   => (int) $r->comp_id,
                    'name'      => (string) $r->comp_name,
                    'quantity'  => $qty,
                    'image_url' => $r->comp_image
                        ? 'https://' . $fqdn . '/storage/uploads/items/' . $r->comp_image
                        : null,
                ];
            }

            return [
                'is_pack'  => true,
                'contents' => $contents,
                'stock'    => $minArmable === PHP_INT_MAX ? 0 : $minArmable,
            ];
        } catch (\Throwable $e) {
            // Si algo falla (e.g. tabla item_sets no existe), no rompemos el sync
            return $empty;
        }
    }

    /**
     * Wrapper público para que el comando de sync masivo (que itera ya
     * dentro del contexto tenant) pueda invocar syncVariants sin tener
     * que conocer el método privado. El caller es responsable de estar
     * en contexto tenant antes de llamar.
     */
    public function syncVariantsForListing(MarketplaceListing $listing, object $item): void
    {
        $this->syncVariants($listing, $item);
    }

    /**
     * Espeja item_variants del tenant en marketplace_listing_variants.
     * Requiere estar conectado al tenant al entrar; cambia explícitamente
     * a system para los upserts y vuelve a tenant antes de salir (el caller
     * gestiona el ciclo del Environment).
     *
     * Estrategia:
     *   1. Lee variantes activas del tenant + sus precios efectivos
     *      (PromotionEngine canal 'marketplace' por cada una).
     *   2. Upsert en system por (listing_id, tenant_variant_id).
     *   3. Marca como is_active=false las variantes espejadas que ya no
     *      vinieron en este sync (variant desactivada en tenant) — sin
     *      borrar para preservar referencias en pedidos pasados.
     */
    private function syncVariants(MarketplaceListing $listing, object $item): void
    {
        $parentPrice = (float) ($item->sale_unit_price ?? 0);
        $fqdn = $listing->tenant_fqdn;

        $variants = DB::connection('tenant')->table('item_variants')
            ->where('item_id', $item->id)
            ->where('is_active', true)
            ->get();

        // Stock DISPONIBLE por variante = físico − comprometido.
        //
        // Antes se publicaba SUM(stock) —la columna legacy, ni siquiera
        // stock_physical— sin restar lo reservado por pedidos pendientes. El
        // marketplace ofrecía como disponible la última unidad que ya estaba
        // apartada para otro comprador, y la venta se caía al confirmar.
        // Ver ItemVariantService::PUBLISH_AVAILABLE.
        $variantIds = $variants->pluck('id')->all();
        $stockByVariant = [];
        if (!empty($variantIds)) {
            $rows = DB::connection('tenant')->table('item_variant_warehouse')
                ->whereIn('item_variant_id', $variantIds)
                ->select('item_variant_id', DB::raw(
                    'GREATEST(0, COALESCE(SUM(stock_physical), 0) - COALESCE(SUM(stock_committed), 0)) AS total_stock'
                ))
                ->groupBy('item_variant_id')
                ->get();
            foreach ($rows as $r) {
                $stockByVariant[$r->item_variant_id] = (int) $r->total_stock;
            }
        }

        // Calcular oferta por variante usando PromotionEngine (mismo canal)
        $channel = DB::connection('tenant')->table('sales_channels')
            ->where('type', 'marketplace')
            ->where('is_active', true)
            ->first();

        // Si el seller activó "usar imagen del producto padre", ignoramos las
        // imágenes individuales de las variantes — todas heredan la del padre.
        $useParentImage = (bool) ($item->use_parent_image_for_variants ?? false);

        // Fotos adicionales de cada variante (item_variant_images), en orden.
        // Solo si el tenant ya tiene la tabla: los 17 no se migran a la vez.
        $extraByVariant = [];
        if (!$useParentImage && !empty($variantIds)) {
            try {
                if (DB::connection('tenant')->getSchemaBuilder()->hasTable('item_variant_images')) {
                    $extraByVariant = DB::connection('tenant')->table('item_variant_images')
                        ->whereIn('item_variant_id', $variantIds)
                        ->whereNotNull('image')->where('image', '!=', '')
                        ->orderBy('position')->orderBy('id')
                        ->get(['item_variant_id', 'image'])
                        ->groupBy('item_variant_id')
                        ->map(fn ($rows) => $rows->pluck('image')->all())
                        ->all();
                }
            } catch (\Throwable $e) {
                $extraByVariant = [];
            }
        }

        $payloads = [];
        foreach ($variants as $v) {
            // 0 (lo que devuelve el input numérico) = «sin precio propio»: hereda
            // el del padre, igual que la tienda (ItemVariant usa > 0).
            $price = ($v->sale_unit_price !== null && (float) $v->sale_unit_price > 0)
                ? (float) $v->sale_unit_price
                : $parentPrice;
            $offer = $this->resolveVariantOffer($item, $v, $price, $channel);

            $imageUrl = (!$useParentImage && !empty($v->image))
                ? 'https://' . $fqdn . '/storage/uploads/items/' . $v->image
                : null; // si toggle activo o sin imagen propia, la UI cae al image_url del listing

            // Galería de la variante para la ficha: su principal y después sus
            // fotos adicionales, URLs absolutas del tenant (tamaño completo; la
            // ficha deriva las miniaturas _medium). NULL = sin galería propia y
            // la ficha se queda con la del producto.
            $galleryUrls = null;
            if (!$useParentImage) {
                $files = array_merge([$v->image ?? null], $extraByVariant[$v->id] ?? []);
                $files = array_values(array_unique(array_filter($files, fn ($f) => !empty($f) && $f !== 'imagen-no-disponible.jpg')));
                if ($files) {
                    $galleryUrls = array_map(fn ($f) => 'https://' . $fqdn . '/storage/uploads/items/' . $f, $files);
                }
            }

            // Stock: tabla item_variant_warehouse → fallback al stock global de variant
            $stock = $stockByVariant[$v->id] ?? (int) ($v->stock ?? 0);

            $payloads[] = [
                'listing_id'        => $listing->id,
                'tenant_variant_id' => (int) $v->id,
                'sku'               => $v->sku ?? null,
                'display_name'      => (string) ($v->display_name ?: 'Variante ' . $v->id),
                'image_url'         => $imageUrl,
                'gallery_image_urls'=> $galleryUrls,
                'price'             => $offer['price'],
                'original_price'    => $offer['original_price'],
                'is_on_offer'       => $offer['is_on_offer'],
                'discount_pct'      => $offer['discount_pct'],
                'offer_ends_at'     => $offer['offer_ends_at'],
                'stock'             => max(0, $stock),
                'is_active'         => true,
                // Espejo de la marca tenant: la variante "principal" decide
                // qué imagen usa la card del listing y qué dot está activo
                // por defecto. Solo una por listing — el tenant lo garantiza.
                'is_primary'        => (bool) ($v->is_primary ?? false),
            ];
        }

        // Upsert en system
        $tenancy = app(Environment::class);
        $tenancy->tenant(null);

        // La columna de la galería llega con una migración system nueva: si
        // aún no corrió, se publica todo lo demás igual (sin galería).
        if (!$this->variantGalleryColumnExists()) {
            foreach ($payloads as $i => $p) {
                unset($payloads[$i]['gallery_image_urls']);
            }
        }

        $seenIds = [];
        foreach ($payloads as $p) {
            $row = MarketplaceListingVariant::updateOrCreate(
                ['listing_id' => $p['listing_id'], 'tenant_variant_id' => $p['tenant_variant_id']],
                $p
            );
            $seenIds[] = $row->id;
        }

        // Desactivar variantes espejadas que ya no aparecen en el tenant
        MarketplaceListingVariant::where('listing_id', $listing->id)
            ->whereNotIn('id', $seenIds ?: [0])
            ->where('is_active', true)
            ->update(['is_active' => false]);

        // Sincronizar opciones (Color/Talla) y sus valores. Esto se hace
        // DESPUÉS del sync de variantes para poder mapear cada valor a la
        // imagen de la variante representativa con ese valor (ej. el thumb
        // del color "Rojo" sale de la primera variante "Rojo + cualquier talla").
        $tenancy->tenant($listing->hostname->website ?? null);
        $this->syncOptionsAndValues($listing, $item);
        $tenancy->tenant(null);
    }

    /**
     * Espeja item_options + item_option_values + item_variant_value_map del
     * tenant en las 3 tablas system equivalentes. Permite que el detalle
     * del marketplace renderice variantes agrupadas por tipo (Color como
     * thumbnails-imagen, Talla como pills) estilo Falabella/MercadoLibre.
     *
     * Requiere estar conectado al tenant al entrar.
     */
    private function syncOptionsAndValues(MarketplaceListing $listing, object $item): void
    {
        // Si el item no tiene opciones, limpiar las espejadas y salir
        $tenantOptions = DB::connection('tenant')->table('item_options')
            ->where('item_id', $item->id)
            ->orderBy('position')
            ->get();

        if ($tenantOptions->isEmpty()) {
            $tenancy = app(Environment::class);
            $tenancy->tenant(null);
            MarketplaceListingOption::where('listing_id', $listing->id)->delete();
            $tenancy->tenant($listing->hostname->website ?? null);
            return;
        }

        // Cargar todos los values del tenant
        $tenantValues = DB::connection('tenant')->table('item_option_values')
            ->whereIn('item_option_id', $tenantOptions->pluck('id'))
            ->orderBy('position')
            ->get();

        // Cargar el map variant→value del tenant
        $tenantMap = DB::connection('tenant')->table('item_variant_value_map')
            ->whereIn('item_option_value_id', $tenantValues->pluck('id'))
            ->get();

        // Resolver imagen representativa por value: tomar la 1ra variante
        // activa con stock>0 que use ese value y tenga image. Fallback a la
        // imagen del item padre si ninguna variante con ese value tiene
        // imagen propia.
        $variants = DB::connection('tenant')->table('item_variants')
            ->where('item_id', $item->id)
            ->where('is_active', true)
            ->get()
            ->keyBy('id');

        // Solo se publican los valores que usa alguna variante ACTIVA: un
        // «Rojo» sin variante activa aparecía seleccionable y daba una
        // combinación imposible. Sin variantes activas no se filtra nada
        // (comportamiento anterior) para no vaciar las opciones por error.
        if ($variants->isNotEmpty()) {
            $tenantMap = $tenantMap->filter(fn ($m) => $variants->has($m->item_variant_id))->values();
            $usedValueIds = $tenantMap->pluck('item_option_value_id')->flip();
            $tenantValues = $tenantValues->filter(fn ($val) => $usedValueIds->has($val->id))->values();
            $optionsWithValues = $tenantValues->pluck('item_option_id')->flip();
            $tenantOptions = $tenantOptions->filter(fn ($o) => $optionsWithValues->has($o->id))->values();
        }

        $valueToImage = []; // tenant_value_id => image_filename
        foreach ($tenantMap as $m) {
            $v = $variants->get($m->item_variant_id);
            if (!$v || empty($v->image)) continue;
            // Solo guardamos la primera imagen encontrada por value
            if (!isset($valueToImage[$m->item_option_value_id])) {
                $valueToImage[$m->item_option_value_id] = $v->image;
            }
        }

        $fqdn = $listing->tenant_fqdn;

        // Cambiar a system para los upserts
        $tenancy = app(Environment::class);
        $tenancy->tenant(null);

        // Upsert options (y trackear los seen para limpiar los obsoletos)
        $seenOptionIds = [];
        $optionLocalByTenantId = []; // tenant_option_id => local id
        foreach ($tenantOptions as $opt) {
            $local = MarketplaceListingOption::updateOrCreate(
                ['listing_id' => $listing->id, 'tenant_option_id' => (int) $opt->id],
                [
                    'name'     => (string) ($opt->name ?? 'Opción'),
                    'position' => (int) ($opt->position ?? 0),
                ]
            );
            $seenOptionIds[] = $local->id;
            $optionLocalByTenantId[$opt->id] = $local->id;
        }

        // Upsert values
        $seenValueIds = [];
        $valueLocalByTenantId = []; // tenant_value_id => local id
        foreach ($tenantValues as $val) {
            $localOptionId = $optionLocalByTenantId[$val->item_option_id] ?? null;
            if (!$localOptionId) continue;

            $imgFile = $valueToImage[$val->id] ?? null;
            $imgUrl  = $imgFile ? 'https://' . $fqdn . '/storage/uploads/items/' . $imgFile : null;

            $local = MarketplaceListingOptionValue::updateOrCreate(
                ['option_id' => $localOptionId, 'tenant_value_id' => (int) $val->id],
                [
                    'value'     => (string) ($val->value ?? ''),
                    'color_hex' => $val->color_hex ?? null,
                    'image_url' => $imgUrl,
                    'position'  => (int) ($val->position ?? 0),
                ]
            );
            $seenValueIds[] = $local->id;
            $valueLocalByTenantId[$val->id] = $local->id;
        }

        // Limpiar options/values obsoletos (cascade borra los values y los
        // variant_values asociados)
        MarketplaceListingOption::where('listing_id', $listing->id)
            ->whereNotIn('id', $seenOptionIds ?: [0])
            ->delete();
        MarketplaceListingOptionValue::whereHas('option', fn($q) => $q->where('listing_id', $listing->id))
            ->whereNotIn('id', $seenValueIds ?: [0])
            ->delete();

        // Re-poblar el pivote variant→value
        // Estrategia simple: borrar todos los pivotes de las variantes de
        // este listing y re-insertar. Es seguro porque el sync ya corrió
        // y dejó los listing_variants actualizados.
        $listingVariantIds = MarketplaceListingVariant::where('listing_id', $listing->id)
            ->pluck('id', 'tenant_variant_id');

        if ($listingVariantIds->isNotEmpty()) {
            DB::connection('system')->table('marketplace_listing_variant_values')
                ->whereIn('listing_variant_id', $listingVariantIds->values())
                ->delete();

            $now = now();
            $rows = [];
            foreach ($tenantMap as $m) {
                $localVariantId = $listingVariantIds->get($m->item_variant_id);
                $localValueId   = $valueLocalByTenantId[$m->item_option_value_id] ?? null;
                if (!$localVariantId || !$localValueId) continue;

                $rows[] = [
                    'listing_variant_id' => $localVariantId,
                    'option_value_id'    => $localValueId,
                    'created_at'         => $now,
                    'updated_at'         => $now,
                ];
            }

            if (!empty($rows)) {
                // chunk para no saturar inserts grandes
                foreach (array_chunk($rows, 100) as $chunk) {
                    DB::connection('system')->table('marketplace_listing_variant_values')
                        ->insert($chunk);
                }
            }
        }

        // Volver al tenant para que el caller (sync masivo) siga la iteración
        $tenancy->tenant($listing->hostname->website ?? null);
    }

    /**
     * Oferta definida en la propia variante: compare_at_price dentro de su
     * ventana de vigencia. Devuelve null si no hay ninguna vigente, para que el
     * llamador siga con las reglas de canal.
     *
     * Se lee de columnas crudas (el $variant viene de un query builder, no del
     * modelo, así que no hay casts de fecha): de ahí el Carbon::parse manual.
     */
    private function variantOwnOffer(object $variant, float $price): ?array
    {
        $compareAt = isset($variant->compare_at_price) ? (float) $variant->compare_at_price : 0.0;

        // Solo cuenta si de verdad hay algo que tachar: un compare_at por debajo
        // del precio no es una oferta, es un dato mal puesto.
        if ($compareAt <= 0 || $compareAt <= $price) {
            return null;
        }

        try {
            $desde = $variant->compare_at_from ?? null;
            $hasta = $variant->compare_at_until ?? null;

            if ($desde && now()->lt(\Illuminate\Support\Carbon::parse($desde)->startOfDay())) return null;
            if ($hasta && now()->gt(\Illuminate\Support\Carbon::parse($hasta)->endOfDay()))   return null;
        } catch (\Throwable $e) {
            // Fecha ilegible: se ignora la ventana y la oferta se considera
            // vigente. Es lo mismo que hace compareAtActive() para el padre.
        }

        return [
            'price'          => $price,
            'is_on_offer'    => true,
            'original_price' => $compareAt,
            'offer_ends_at'  => $variant->compare_at_until ?? null,
            'discount_pct'   => (int) round((1 - $price / $compareAt) * 100),
        ];
    }

    /**
     * Mismo patrón que resolveOfferInfo() pero por variante. PromotionEngine
     * recibe un cart simulado de 1 unidad de la variante con su sale_unit_price.
     */
    private function resolveVariantOffer(object $item, object $variant, float $price, ?object $channel): array
    {
        if ($price <= 0) {
            return [
                'price'          => $price,
                'is_on_offer'    => false,
                'original_price' => null,
                'offer_ends_at'  => null,
                'discount_pct'   => null,
            ];
        }

        // Oferta PROPIA de la variante (compare_at_price + ventana). Es la que
        // permite liquidar solo la talla 45 sin tocar el resto del producto, y
        // gana sobre las reglas de canal porque es una decisión explícita del
        // seller sobre esta combinación concreta. Sin esto el campo nacía muerto:
        // se podía guardar y nunca llegaba al comprador.
        $propia = $this->variantOwnOffer($variant, $price);
        if ($propia) {
            return $propia;
        }

        // Sin precio propio la variante hereda precio Y oferta del producto,
        // juntos (regla de ItemVariant::offerFor(), la misma que la tienda del
        // tenant). Antes heredaba el precio rebajado pero perdía el tachado, y
        // en ebaemy.com salía sin oferta lo que en la tienda sí la tenía.
        if (!isset($variant->compare_at_price) && (float) ($variant->sale_unit_price ?? 0) <= 0) {
            $padre = isset($item->compare_at_price) ? (float) $item->compare_at_price : 0.0;
            if ($padre > $price && $this->compareAtActive($item)) {
                return [
                    'price'          => $price,
                    'is_on_offer'    => true,
                    'original_price' => $padre,
                    'offer_ends_at'  => $item->compare_at_until ?? null,
                    'discount_pct'   => (int) round((1 - $price / $padre) * 100),
                ];
            }
        }

        if (!$channel) {
            return [
                'price'          => $price,
                'is_on_offer'    => false,
                'original_price' => null,
                'offer_ends_at'  => null,
                'discount_pct'   => null,
            ];
        }

        try {
            $cart = [[
                'id'              => $item->id,
                'item_id'         => $item->id,
                'item_variant_id' => $variant->id,
                'sale_unit_price' => $price,
                'quantity'        => 1,
                'subtotal'        => $price,
            ]];

            $promo = PromotionEngine::make($cart, $price)
                ->withChannel($channel->id, 'marketplace')
                ->calculate(false);

            $ruleDiscount = (float) ($promo['rule_discount'] ?? 0);
            if ($ruleDiscount > 0) {
                $effective = max(0, $price - $ruleDiscount);

                $earliestEnd = DB::connection('tenant')->table('discount_rules')
                    ->where('is_active', true)
                    ->whereNotNull('ends_at')
                    ->where('ends_at', '>', now())
                    ->where(function ($q) use ($channel) {
                        $q->whereNull('channel_id')->orWhere('channel_id', $channel->id);
                    })
                    ->where(function ($q) use ($item) {
                        $q->whereNull('apply_item_id')
                          ->orWhere('apply_item_id', $item->id)
                          ->orWhere(function ($q2) use ($item) {
                              if (!empty($item->category_id)) {
                                  $q2->where('apply_category_id', $item->category_id);
                              }
                          });
                    })
                    ->min('ends_at');

                return [
                    'price'          => $effective,
                    'is_on_offer'    => true,
                    'original_price' => $price,
                    'offer_ends_at'  => $earliestEnd,
                    'discount_pct'   => (int) round(($ruleDiscount / $price) * 100),
                ];
            }
        } catch (\Throwable $e) {
            Log::warning('MarketplaceListingSyncService::resolveVariantOffer fallback', [
                'item_id'    => $item->id,
                'variant_id' => $variant->id,
                'error'      => $e->getMessage(),
            ]);
        }

        return [
            'price'          => $price,
            'is_on_offer'    => false,
            'original_price' => null,
            'offer_ends_at'  => null,
            'discount_pct'   => null,
        ];
    }

    /**
     * Obtiene el nombre comercial y logo del tenant. Prioridad:
     *   1. companies.title_web (nombre SEO/web — el más cercano a la marca pública)
     *   2. companies.name (razón social — en muchos tenants coincide con la marca)
     *   3. companies.trade_name (último recurso — algunos tenants guardan aquí el
     *      nombre personal del titular por mal llenado de datos)
     *   4. $client->name → $fqdn (fallbacks externos a la BD del tenant)
     * Normaliza un teléfono a formato que wa.me acepta: solo dígitos, sin +,
     * espacios ni guiones. Antepone el código de país 51 a los móviles
     * peruanos de 9 dígitos que empiezan en 9 (formato local típico), de modo
     * que wa.me/{numero} resuelva al chat correcto. Si ya trae código de país
     * (>= 10 dígitos) se respeta tal cual. Devuelve null si no es usable.
     */
    /**
     * URL de la variante `_medium` (512px) del archivo dado, o null si no
     * existe en disco. Se consultan las dos nomenclaturas que conviven
     * (`_medium` del pipeline actual y `-medium` de un generador anterior)
     * porque los archivos con guion siguen en uso.
     */
    private function variantGalleryColumnExists(): bool
    {
        static $existe = null;
        if ($existe === null) {
            try {
                $existe = \Illuminate\Support\Facades\Schema::connection('system')
                    ->hasColumn('marketplace_listing_variants', 'gallery_image_urls');
            } catch (\Throwable $e) {
                $existe = false;
            }
        }
        return $existe;
    }

    private function resolveThumbUrl(string $fqdn, string $file): ?string
    {
        $ext  = pathinfo($file, PATHINFO_EXTENSION);
        $base = pathinfo($file, PATHINFO_FILENAME);

        foreach (['_medium', '-medium'] as $suffix) {
            $candidate = $ext ? "{$base}{$suffix}.{$ext}" : "{$base}{$suffix}";
            try {
                $exists = Storage::disk(\App\Services\Tenant\ImageProcessingService::disk())
                    ->exists(\App\Services\Tenant\ImageProcessingService::BASE_DIR . '/' . $candidate);
            } catch (\Throwable $e) {
                return null;
            }
            if ($exists) {
                return 'https://' . $fqdn . '/storage/uploads/items/' . $candidate;
            }
        }

        return null;
    }

    private function normalizeWhatsapp($raw): ?string
    {
        if (!$raw) return null;
        $digits = preg_replace('/\D+/', '', (string) $raw);
        if (strlen($digits) < 9) return null;
        // Móvil peruano local (9 dígitos, empieza en 9) → anteponer 51.
        if (strlen($digits) === 9 && $digits[0] === '9') {
            $digits = '51' . $digits;
        }
        return $digits;
    }

    /**
     * Logo: se resuelve desde companies.logo.
     */
    /**
     * Refresca SOLO el nombre y el logo de la tienda en sus anuncios ya
     * publicados, sin volver a sincronizar el catalogo entero.
     *
     * Hace falta porque `tenant_name` se copia en el momento de publicar y no
     * se vuelve a mirar: si el vendedor configura su nombre comercial despues
     * --o lo corrige-- el marketplace sigue enseñando el viejo. Se han visto
     * tiendas anunciadas con la razon social del titular y hasta con el
     * "Facturación Electrónica" de fabrica.
     *
     * @return array{nombre: string, cambiados: int}
     */
    /** @var array<int,?array> resumen de envío por hostname, una vez por petición */
    private array $shippingByHostname = [];

    /**
     * Resumen de envío de la tienda en contexto (tenant). Se calcula una vez
     * por tienda: el sync masivo llama a buildPayload() por cada producto.
     */
    private function storeShippingSummary(int $hostnameId): ?array
    {
        if (!array_key_exists($hostnameId, $this->shippingByHostname)) {
            try {
                $this->shippingByHostname[$hostnameId] = app(\App\Services\Tenant\StoreShipping::class)->summary();
            } catch (\Throwable $e) {
                $this->shippingByHostname[$hostnameId] = null;
            }
        }

        return $this->shippingByHostname[$hostnameId];
    }

    /**
     * Copia la política de envío en todos los listings de una tienda, cuando
     * la tienda la guarda (StoreShipping::save()). Mismo patrón que
     * refreshBranding(): es un dato de la tienda repetido en cada listing.
     */
    public function refreshShipping(int $hostnameId, ?array $summary): int
    {
        $this->shippingByHostname[$hostnameId] = $summary;

        return DB::connection('system')->table('marketplace_listings')
            ->where('hostname_id', $hostnameId)
            ->update([
                'shipping'   => $summary ? json_encode($summary, JSON_UNESCAPED_UNICODE) : null,
                'updated_at' => now(),
            ]);
    }

    public function refreshBranding(string $fqdn, Client $client): array
    {
        [$nombre, $logoUrl] = $this->resolveTenantBranding($fqdn, $client);

        $cambiados = DB::connection('system')->table('marketplace_listings')
            ->where('tenant_fqdn', $fqdn)
            ->where(function ($q) use ($nombre, $logoUrl) {
                $q->where('tenant_name', '!=', $nombre)
                  ->orWhere(function ($q2) use ($logoUrl) {
                      $q2->where('tenant_logo_url', '!=', $logoUrl)
                         ->orWhereNull('tenant_logo_url');
                  });
            })
            ->update([
                'tenant_name'     => $nombre,
                'tenant_logo_url' => $logoUrl,
                'updated_at'      => now(),
            ]);

        return ['nombre' => $nombre, 'cambiados' => $cambiados];
    }

    private function resolveTenantBranding(string $fqdn, Client $client): array
    {
        $name = null;
        $logoFile = null;

        try {
            $company = DB::connection('tenant')->table('companies')->first();
            if ($company) {
                // "Título web" es el nombre público configurable, PERO su valor
                // por defecto de fábrica es "Facturación Electrónica" (migración
                // tenant_add_title_web_to_companies). Casi ningún tenant lo
                // cambia, así que si sigue en ese genérico (o vacío) NO debe
                // tapar el nombre real de la empresa.
                $titleWeb = trim((string) ($company->title_web ?? ''));
                $genericTitles = ['facturación electrónica', 'facturacion electronica'];
                $customTitle = ($titleWeb !== '' && !in_array(mb_strtolower($titleWeb), $genericTitles, true))
                    ? $titleWeb
                    : null;

                // Prioridad del nombre de tienda:
                //  1) Título web propio (si el tenant lo personalizó)
                //  2) Nombre comercial que registró el seller (clients.client_name)
                //  3) Nombre comercial de la empresa (companies.trade_name)
                //  4) Razón social (companies.name)
                $name = $customTitle
                    ?: ($client->client_name ?? null)
                    ?: ($company->trade_name ?? null)
                    ?: ($company->name ?? null);
                $logoFile = $company->logo ?? null;
            }
        } catch (\Throwable $e) {
            // Si la tabla companies no existe, caer al client
        }

        $name = $name ?: ($client->client_name ?? null) ?: ($client->name ?: $fqdn);

        $logoUrl = null;
        if ($logoFile) {
            $logoUrl = 'https://' . $fqdn . '/storage/uploads/logos/' . $logoFile;
        }

        return [Str::limit($name, 140, ''), $logoUrl];
    }

    public function buildSlug(object $item, int $hostnameId): string
    {
        $base = $item->slug ?? Str::slug($item->description ?? $item->name ?? 'producto');
        return Str::limit($base, 180, '') . '-t' . $hostnameId . '-' . $item->id;
    }
}
