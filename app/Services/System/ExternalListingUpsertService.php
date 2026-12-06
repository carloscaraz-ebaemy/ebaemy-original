<?php

namespace App\Services\System;

use App\Models\System\MarketplaceCategory;
use App\Models\System\MarketplaceExternalSeller;
use App\Models\System\MarketplaceListing;
use App\Models\System\MarketplaceListingOption;
use App\Models\System\MarketplaceListingOptionValue;
use App\Models\System\MarketplaceListingVariant;
use App\Models\System\PromoVideo;
use App\Services\Marketplace\HomeShowcase;
use App\Services\Marketplace\VideoLinkException;
use App\Services\Marketplace\VideoLinkResolver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Guarda en el índice del marketplace un producto que manda un vendedor
 * externo (PRO 9). Es el equivalente a MarketplaceListingSyncService::syncItem
 * para tiendas cuya BD no está en este servidor: en lugar de leer el tenant,
 * recibe el producto ya armado.
 *
 * No se confía en lo que define la identidad del listing en ebaemy: hostname,
 * slug, texto de búsqueda y categoría se calculan aquí. Del payload solo se
 * toman los campos de LISTING_FIELDS, y las imágenes solo si viven en el
 * dominio de la propia tienda.
 */
class ExternalListingUpsertService
{
    /**
     * Estado del video del último producto guardado con upsert() (lo devuelve
     * la API al vendedor): null si no hay video; si no, ver videoState().
     */
    public ?array $lastVideo = null;

    private const LISTING_FIELDS = [
        'title', 'internal_id', 'description', 'image_url', 'thumb_image_url',
        'secondary_image_url', 'gallery_image_urls', 'category_name', 'brand_name',
        'price', 'mp_price', 'is_on_offer', 'original_price', 'offer_ends_at',
        'discount_pct', 'discount_source', 'has_variants', 'min_price', 'max_price',
        'stock', 'status',
    ];

    public function upsert(MarketplaceExternalSeller $seller, int $remoteItemId, array $payload): MarketplaceListing
    {
        $in = (array) ($payload['listing'] ?? []);
        $this->validate($in);

        $data = array_intersect_key($in, array_flip(self::LISTING_FIELDS));

        foreach (['image_url', 'thumb_image_url', 'secondary_image_url'] as $field) {
            $data[$field] = $this->ownImage($seller, $data[$field] ?? null);
        }
        $gallery = array_values(array_filter(array_map(
            fn ($url) => $this->ownImage($seller, $url),
            (array) ($data['gallery_image_urls'] ?? [])
        )));
        $data['gallery_image_urls'] = count($gallery) >= 2 ? $gallery : null;

        foreach (['category_name' => 150, 'brand_name' => 150, 'internal_id' => 80, 'discount_source' => 20] as $field => $max) {
            $data[$field] = isset($data[$field]) && $data[$field] !== '' ? Str::limit((string) $data[$field], $max, '') : null;
        }

        $brand    = (string) ($data['brand_name'] ?? '');
        $category = (string) ($data['category_name'] ?? '');
        $sellerInfo = (array) ($payload['seller'] ?? []);

        $data = array_merge($data, [
            'hostname_id'     => $seller->hostname_id,
            'tenant_fqdn'     => $seller->fqdn,
            'client_id'       => null,
            'remote_item_id'  => $remoteItemId,
            'tenant_name'     => Str::limit((string) ($sellerInfo['name'] ?? $seller->name), 150, ''),
            'tenant_logo_url' => $this->ownImage($seller, $sellerInfo['logo_url'] ?? null),
            'seller_whatsapp' => $this->digits($sellerInfo['whatsapp'] ?? null),
            'tenant_verified' => false,
            'slug'            => Str::limit(Str::slug($data['title']) ?: 'producto', 180, '')
                                 . '-t' . $seller->hostname_id . '-' . $remoteItemId,
            // Mismo índice que el sync de tiendas: medidas canónicas y
            // palabras de la descripción tras lo decisivo.
            'search_text'     => MarketplaceListingSyncService::buildSearchText(
                [$data['title'], $brand, $category],
                $data['description'] ?? null
            ),
            'marketplace_category_id' => $this->categoryId($in['category_full_slug'] ?? null),
            'status'          => ($data['status'] ?? 'active') === 'paused' ? 'paused' : 'active',
            'is_pack'         => false,
            'pack_contents'   => null,
            'pack_stock'      => null,
            // Oculto hasta que el administrador apruebe la tienda (changeStatus lo destapa).
            'is_active'       => $seller->is_active,
            'synced_at'       => now(),
        ]);

        // Si el producto cambia de categoria hay que limpiar tambien el total
        // de la categoria de la que sale, no solo el de la que entra.
        $categoriaAnterior = MarketplaceListing::where('hostname_id', $seller->hostname_id)
            ->where('remote_item_id', $remoteItemId)
            ->value('category_name');

        $listing = DB::connection('system')->transaction(function () use ($seller, $remoteItemId, $data, $payload) {
            // Mismo upsert que el sync de tiendas: `synced_at` se escribe aparte
            // y los JSON se comparan por contenido, así `updated_at` (el
            // <lastmod> del sitemap) solo se mueve con un cambio real. Con
            // updateOrCreate el push horario de PRO 9 renovaba la fecha de
            // todas sus fichas cada hora (auditoría 2026-12-05).
            $listing = MarketplaceListingSyncService::upsertListing(
                ['hostname_id' => $seller->hostname_id, 'remote_item_id' => $remoteItemId],
                $data
            );

            if (!empty($data['has_variants'])) {
                $this->syncVariants($seller, $listing, (array) ($payload['options'] ?? []), (array) ($payload['variants'] ?? []));
            } else {
                MarketplaceListingVariant::where('listing_id', $listing->id)->update(['is_active' => false]);
            }

            return $listing;
        });

        $this->olvidarCachesDelStorefront($listing, $categoriaAnterior);

        // Video del producto (2026-12-05): el enlace viaja en `listing.video_url`
        // pero NO es columna del listing; se guarda en promo_videos y queda
        // «por aprobar». Un enlace inválido no tumba el producto.
        $this->lastVideo = array_key_exists('video_url', $in)
            ? $this->syncVideo($seller, $remoteItemId, (string) $listing->title, $in['video_url'])
            : $this->videoState($this->videoOf($seller, $remoteItemId));

        return $listing;
    }

    /**
     * Video del producto de una tienda externa, a partir del enlace que mandó
     * (YouTube/TikTok/Instagram). Mismo circuito que ItemPromoVideoController
     * en las tiendas propias, sin cupo ni extra: la tienda externa no paga el
     * addon y la aprobación manual del SuperAdmin es la barrera.
     *
     *  - vacío → se quita el video que hubiera;
     *  - enlace inválido → se conserva el anterior y se responde `invalid`;
     *  - mismo video → no se vuelve a mandar a revisión;
     *  - otro video → pending_review.
     *
     * @return array|null  videoState() del video resultante (null si no hay)
     */
    public function syncVideo(MarketplaceExternalSeller $seller, int $remoteItemId, string $title, $videoUrl): ?array
    {
        $resolver = app(VideoLinkResolver::class);
        $existing = $this->videoOf($seller, $remoteItemId);
        $raw = is_string($videoUrl) ? trim($videoUrl) : '';

        if ($raw === '') {
            if ($existing && $existing->isLink()) {
                $resolver->deleteThumbnail($existing->thumbnail_url);
                $existing->delete();
                $this->olvidarVideos();
            }
            return null;
        }

        try {
            $link = $resolver->resolve(Str::limit($raw, 2000, ''));
        } catch (VideoLinkException $e) {
            return ['status' => 'invalid', 'message' => $e->getMessage(), 'rejection_reason' => null]
                + ($existing ? ['previous' => $this->videoState($existing)] : []);
        }

        if ($existing && $existing->isLink() && $existing->provider === $link->provider
            && $existing->provider_video_id === $link->id) {
            return $this->videoState($existing);
        }

        $meta  = $resolver->metadata($link);
        $thumb = $link->provider === 'youtube' ? $meta['thumbnail'] : $resolver->storeThumbnail($link, $meta['thumbnail']);
        $old   = $existing?->thumbnail_url;

        $video = $existing ?: new PromoVideo([
            'client_id'      => null,
            'hostname_id'    => $seller->hostname_id,
            'remote_item_id' => $remoteItemId,
        ]);
        $video->fill([
            'item_title'        => mb_substr($title !== '' ? $title : 'Producto', 0, 250),
            'kind'              => 'link',
            'provider'          => $link->provider,
            'provider_video_id' => $link->id,
            'source_url'        => $link->url,
            'source_title'      => $meta['title'],
            'playback_url'      => $link->embed(),
            'mp4_url'           => null,
            'thumbnail_url'     => $thumb,
            'aspect'            => $link->orientation,
            'duration_seconds'  => null,
            'width'             => null,
            'height'            => null,
            'status'            => 'pending_review',
            'rejection_reason'  => null,
            'reviewed_by'       => null,
            'reviewed_at'       => null,
            'published_at'      => null,
            'is_featured'       => false,
            'featured_until'    => null,
        ]);
        $video->save();

        if ($old && $old !== $thumb) {
            $resolver->deleteThumbnail($old);
        }
        $this->olvidarVideos();

        return $this->videoState($video);
    }

    /** Lo que se le cuenta al vendedor de su video (sin ids internos). */
    public function videoState(?PromoVideo $video): ?array
    {
        if (!$video) {
            return null;
        }
        return [
            'status'           => $video->status,
            'status_label'     => PromoVideo::ESTADOS[$video->status] ?? $video->status,
            'rejection_reason' => $video->status === 'rejected' ? $video->rejection_reason : null,
            'provider'         => $video->provider,
            'source_url'       => $video->source_url,
            'reviewed_at'      => optional($video->reviewed_at)->toIso8601String(),
        ];
    }

    public function videoOf(MarketplaceExternalSeller $seller, int $remoteItemId): ?PromoVideo
    {
        return PromoVideo::where('hostname_id', $seller->hostname_id)->where('remote_item_id', $remoteItemId)->first();
    }

    private function olvidarVideos(): void
    {
        HomeShowcase::forgetVideos();
        PromoVideo::olvidarClavesPublicas();
    }

    /**
     * Invalida las cachés del storefront que dejan de ser ciertas cuando un
     * anuncio aparece, cambia o se pausa.
     *
     * Sin esto, despublicar funcionaba en la base pero el producto seguía
     * viéndose hasta media hora en los listados (y seis horas en «comprados
     * juntos»), que es la caja donde vive cada tarjeta. La ficha individual no
     * se cachea, así que daba 404 mientras el listado seguía mostrándola: el
     * síntoma exacto que reportaba el vendedor.
     *
     * Las claves parametrizadas por categoría se calculan desde el anuncio, y
     * se acepta `$categoriaAnterior` porque al recategorizar hay que limpiar
     * también el total de donde estaba antes.
     */
    private function olvidarCachesDelStorefront(?MarketplaceListing $listing, ?string $categoriaAnterior = null): void
    {
        // Mismo reparto por franjas que usa el bloque de ofertas del día.
        $franja = (int) (now()->dayOfYear * 4 + intdiv((int) now()->hour, 6));

        $claves = [
            'mp_facet_categories_v1',
            'mp_facet_brands_v1',
            'mp_shops_top_v2',
            'mp_suggest_popular_v1',
            'marketplace_public_roots_v3',
            'mp_stores_dir_v1',
            'mp_daily_offers_v6_' . $franja,
        ];

        if ($listing) {
            $claves[] = 'mp_bought_together_' . $listing->id;
            $claves[] = 'mp_shop_total_v1_' . $listing->hostname_id;
            $claves[] = 'mp_shop_catids_v1_' . $listing->hostname_id;

            if ($listing->category_name) {
                $claves[] = 'mp_cat_total_v1_' . md5((string) $listing->category_name);
            }
            if ($listing->marketplace_category_id) {
                $claves[] = 'mp_catoff_total_v1_' . $listing->marketplace_category_id;
            }
        }

        if ($categoriaAnterior) {
            $claves[] = 'mp_cat_total_v1_' . md5($categoriaAnterior);
        }

        foreach (array_unique($claves) as $clave) {
            Cache::forget($clave);
        }
    }

    /** El vendedor despublicó o borró el producto: se pausa, no se borra (conserva histórico). */
    public function pause(MarketplaceExternalSeller $seller, int $remoteItemId): bool
    {
        // Se resuelve el anuncio antes de actualizarlo: hace falta su id,
        // tienda y categoria para saber que cachés dejan de ser ciertas. El
        // valor devuelto sigue diciendo si habia algo que pausar, que es lo
        // que PRO 9 usa para avisar de un retiro que no encontro nada.
        $listing = MarketplaceListing::where('hostname_id', $seller->hostname_id)
            ->where('remote_item_id', $remoteItemId)
            ->first();

        if (!$listing) {
            return false;
        }

        $listing->forceFill([
            'is_active' => false,
            'status'    => 'paused',
            'synced_at' => now(),
        ])->save();

        $this->olvidarCachesDelStorefront($listing);

        return true;
    }

    private function syncVariants(MarketplaceExternalSeller $seller, MarketplaceListing $listing, array $options, array $variants): void
    {
        // Opciones y valores se reconstruyen (el cascade limpia los valores) y
        // se guarda el mapa id-del-vendedor → id-local para el pivote.
        MarketplaceListingOption::where('listing_id', $listing->id)->delete();
        $valueIdMap = [];
        foreach ($options as $opt) {
            $sysOpt = MarketplaceListingOption::create([
                'listing_id'       => $listing->id,
                'tenant_option_id' => (int) ($opt['id'] ?? 0),
                'name'             => Str::limit((string) ($opt['name'] ?? ''), 80, ''),
                'position'         => (int) ($opt['position'] ?? 0),
            ]);
            foreach ((array) ($opt['values'] ?? []) as $val) {
                $sysVal = MarketplaceListingOptionValue::create([
                    'option_id'       => $sysOpt->id,
                    'tenant_value_id' => (int) ($val['id'] ?? 0),
                    'value'           => Str::limit((string) ($val['value'] ?? ''), 80, ''),
                    'color_hex'       => preg_match('/^#[0-9a-f]{3,8}$/i', (string) ($val['color_hex'] ?? '')) ? $val['color_hex'] : null,
                    'image_url'       => null,
                    'position'        => (int) ($val['position'] ?? 0),
                ]);
                $valueIdMap[(int) ($val['id'] ?? 0)] = $sysVal->id;
            }
        }

        $seen = [];
        foreach ($variants as $v) {
            $sysVar = MarketplaceListingVariant::updateOrCreate(
                ['listing_id' => $listing->id, 'tenant_variant_id' => (int) ($v['id'] ?? 0)],
                $this->variantOffer($v) + [
                    'sku'            => isset($v['sku']) ? Str::limit((string) $v['sku'], 80, '') : null,
                    'display_name'   => Str::limit((string) ($v['display_name'] ?? 'Variante'), 150, ''),
                    'image_url'      => $this->ownImage($seller, $v['image_url'] ?? null),
                    'price'          => max(0, (float) ($v['price'] ?? 0)),
                    'stock'          => max(0, (int) ($v['stock'] ?? 0)),
                    'is_active'      => true,
                    'is_primary'     => (bool) ($v['is_primary'] ?? false),
                ]
            );
            $seen[] = $sysVar->id;

            DB::connection('system')->table('marketplace_listing_variant_values')
                ->where('listing_variant_id', $sysVar->id)->delete();
            foreach ((array) ($v['value_ids'] ?? []) as $remoteValueId) {
                if ($localId = $valueIdMap[(int) $remoteValueId] ?? null) {
                    DB::connection('system')->table('marketplace_listing_variant_values')->insert([
                        'listing_variant_id' => $sysVar->id,
                        'option_value_id'    => $localId,
                        'created_at'         => now(),
                        'updated_at'         => now(),
                    ]);
                }
            }
        }

        MarketplaceListingVariant::where('listing_id', $listing->id)
            ->whereNotIn('id', $seen ?: [0])->where('is_active', true)->update(['is_active' => false]);
    }

    /**
     * Oferta de una variante tal como la manda el vendedor. Hasta 2026-12-03 se
     * guardaba siempre «sin oferta», y la ficha con variantes solo pinta la
     * oferta de la variante elegida (ignora la del padre): la oferta de la
     * Tienda virtual de PRO 9 se veía en la tienda y nunca en el marketplace.
     * Solo cuenta si de verdad hay algo que tachar.
     */
    private function variantOffer(array $v): array
    {
        $price    = max(0, (float) ($v['price'] ?? 0));
        $original = (float) ($v['original_price'] ?? 0);
        $enOferta = !empty($v['is_on_offer']) && $original > 0 && $original > $price && $price > 0;

        $hasta = null;
        if ($enOferta && !empty($v['offer_ends_at'])) {
            try {
                $hasta = \Illuminate\Support\Carbon::parse((string) $v['offer_ends_at']);
                if ($hasta->isPast()) {
                    $enOferta = false;
                }
            } catch (\Throwable $e) {
                $hasta = null;
            }
        }

        if (!$enOferta) {
            return ['original_price' => null, 'is_on_offer' => false, 'discount_pct' => null, 'offer_ends_at' => null];
        }
        return [
            'original_price' => $original,
            'is_on_offer'    => true,
            'discount_pct'   => isset($v['discount_pct'])
                ? max(0, min(100, (int) $v['discount_pct']))
                : (int) round((1 - $price / $original) * 100),
            'offer_ends_at'  => $hasta,
        ];
    }

    private function validate(array $in): void
    {
        $validator = validator($in, [
            'title'      => 'required|string|max:250',
            'price'      => 'required|numeric|min:0',
            'mp_price'   => 'nullable|numeric|min:0',
            'stock'      => 'required|integer|min:0',
            'min_price'  => 'nullable|numeric|min:0',
            'max_price'  => 'nullable|numeric|min:0',
            'original_price' => 'nullable|numeric|min:0',
            'discount_pct'   => 'nullable|integer|min:0|max:100',
            'offer_ends_at'  => 'nullable|date',
            'has_variants'   => 'boolean',
            'is_on_offer'    => 'boolean',
            'status'         => 'nullable|in:active,paused',
            'gallery_image_urls' => 'nullable|array|max:10',
            'video_url'          => 'nullable|string|max:2000',
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }
    }

    /** Solo se aceptan imágenes servidas por el dominio de la propia tienda. */
    private function ownImage(MarketplaceExternalSeller $seller, $url): ?string
    {
        if (!is_string($url) || $url === '') {
            return null;
        }
        $parts = parse_url($url);
        $ok = in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            && strcasecmp($parts['host'] ?? '', $seller->fqdn) === 0;

        return $ok ? Str::limit($url, 500, '') : null;
    }

    /** Solo categorías hoja abiertas a vendedores; una ruta desconocida deja el producto sin categoría. */
    private function categoryId($fullSlug): ?int
    {
        if (!is_string($fullSlug) || $fullSlug === '') {
            return null;
        }

        return MarketplaceCategory::where('full_slug', $fullSlug)
            ->where('is_leaf', true)->where('allow_seller_publish', true)->where('is_active', true)
            ->value('id');
    }

    private function digits($raw): ?string
    {
        // Misma regla que MarketplaceListingSyncService::normalizeWhatsapp.
        $digits = preg_replace('/\D+/', '', (string) $raw);
        if (strlen($digits) < 9 || strlen($digits) > 20) {
            return null;
        }
        if (strlen($digits) === 9 && $digits[0] === '9') {
            $digits = '51' . $digits;
        }
        return $digits;
    }
}
