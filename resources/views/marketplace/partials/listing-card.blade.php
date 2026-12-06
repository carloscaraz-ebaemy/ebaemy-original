{{--
    Card del marketplace — partial compartido por:
      - marketplace.index            (home + listado general)
      - marketplace.category_official (taxonomía oficial /marketplace/c/{slug})
      - marketplace.category         (legacy categorías por nombre)
      - marketplace.tenant           (página por tienda /marketplace/tienda/{X})

    Vars esperadas:
      $listing       MarketplaceListing — con primary_image_url, color_dots,
                                          variant_thumbs, active_color_hex
                                          (los pone el controller correspondiente)

    Vars opcionales:
      $showTopBadge  bool   — primer producto de la home (badge "⭐ Top")
      $showBestBadge bool   — segundo producto de la home (badge "🔥 Más vendido")
      $showNewBadge  bool   — producto reciente (≤14d) sin top/best (badge "NUEVO")
--}}
@php
    $showTopBadge  = $showTopBadge  ?? false;
    $showBestBadge = $showBestBadge ?? false;
    $showNewBadge  = $showNewBadge  ?? false;

    // Imagen principal: variante is_primary si existe, fallback a la del padre.
    $cardPrimaryImg = $listing->primary_image_url ?? $listing->image_url;

    // Miniatura de 512px para el srcset. thumb_image_url es la version
    // reducida de `image_url` (la del producto padre), asi que solo sirve si
    // la card esta pintando ESA imagen: cuando pinta la foto de una variante
    // no hay `_medium` sincronizada para ese archivo y poner las dos en el
    // mismo srcset mostraria dos productos distintos segun la pantalla.
    $cardThumbImg = (!empty($listing->thumb_image_url) && $cardPrimaryImg === $listing->image_url)
        ? $listing->thumb_image_url
        : null;
    // Cuando pinta la foto de una VARIANTE, su propia reducida de 512 px
    // (primary_thumb_url, la arma decorateListingsWithVariantData solo si el
    // archivo existe). Es la misma foto, asi que el srcset no mezcla productos.
    if (!$cardThumbImg && !empty($listing->primary_thumb_url) && $cardPrimaryImg === ($listing->primary_image_url ?? null)) {
        $cardThumbImg = $listing->primary_thumb_url;
    }

    // Carga diferida: SI para casi todo, NO para las primeras cards.
    // Hasta 2026-10-08 todas las imagenes llevaban loading="lazy", incluida la
    // del primer pliegue — es decir, la que Google mide como LCP. El navegador
    // no la pedia hasta terminar el layout, y PageSpeed lo penaliza por su
    // nombre ("El elemento LCP tenia carga diferida"); en escritorio ni
    // siquiera conseguia identificar el elemento y la metrica salia en error.
    //
    // La rejilla que decide cuantas adelantar pone $cardEagerCount antes del
    // bucle. Donde no se pone (ficha de producto: carruseles de relacionados,
    // todos bajo la linea de flotacion) vale 0 y todo sigue siendo lazy.
    // Candidato de 384 px para celular, solo si ya se generó (fase 3).
    $cardSmallImg = $cardThumbImg ? \App\Services\Marketplace\ImageVariantUrl::sibling($cardThumbImg, ['_card']) : null;
    $cardSrcset   = $cardThumbImg
        ? (($cardSmallImg ? $cardSmallImg . ' 384w, ' : '') . $cardThumbImg . ' 512w, ' . $cardPrimaryImg . ' 1080w')
        : null;
    $cardIdx        = isset($loop) ? $loop->index : null;
    $cardEagerCount = $cardEagerCount ?? 0;
    $cardEager      = $cardIdx !== null && $cardIdx < $cardEagerCount;
    // La pista de prioridad solo para las dos primeras: marcarlas todas como
    // "high" es lo mismo que no marcar ninguna, compiten entre ellas. El
    // primer carrusel del inicio la pide solo para UNA ($cardPriorityCount=1):
    // es la que lleva el preload.
    $cardPriorityCount = $cardPriorityCount ?? 2;
    $cardPriority   = $cardEager && $cardIdx < $cardPriorityCount;

    // Enlace de la card. Si es la card de una variante concreta
    // (explodeVariantsIntoCards), la ficha se abre con esa variante elegida:
    // `?variant=` lleva el id de marketplace_listing_variants.
    $cardUrl = route('marketplace.item', $listing->slug)
        . (!empty($listing->variant_card_id) ? '?variant=' . (int) $listing->variant_card_id : '');
@endphp
{{-- Card como <div> (no <a>): los <button> de dots dentro de un <a>
     compiten con la navegacion del link y en mobile el navegador prefiere
     navegar antes de procesar el click del button. Usamos div+role+JS
     para que la navegacion al detalle sea programatica y los dots tengan
     control limpio. SEO: el <a class="mp-card__seo-link"> dentro mantiene
     el href crawleable. --}}
<div class="mp-card" data-href="{{ $cardUrl }}"
     data-hostname-id="{{ $listing->hostname_id ?? '' }}"
     role="link" tabindex="0"
     aria-label="{{ $listing->title }}"
   @if(!empty($listing->gallery_image_urls) && count($listing->gallery_image_urls) >= 2)
       data-gallery="{{ json_encode($listing->gallery_image_urls) }}"
   @endif>
    <a class="mp-card__seo-link" href="{{ $cardUrl }}" aria-hidden="true" tabindex="-1"></a>
    <div class="mp-card-img" data-has-secondary="{{ $listing->secondary_image_url ? '1' : '0' }}">
        @if($cardPrimaryImg)
            {{-- srcset: la card se pinta a ~260px en escritorio y ~48vw en
                 movil, asi que con la de 512px basta en casi todos los casos y
                 la de 1080 queda solo para pantallas muy densas. width/height
                 van explicitos para que el hueco se reserve antes de descargar
                 (sin salto de maquetado al entrar las fotos). --}}
            <img class="mp-card-img-primary"
                 src="{{ $cardThumbImg ?? $cardPrimaryImg }}"
                 @if($cardSrcset)
                     srcset="{{ $cardSrcset }}"
                     sizes="(max-width: 640px) 48vw, 260px"
                 @endif
                 alt="{{ $listing->title }}"
                 loading="{{ $cardEager ? 'eager' : 'lazy' }}"
                 decoding="{{ $cardEager ? 'sync' : 'async' }}"
                 @if($cardPriority) fetchpriority="high" @endif
                 width="512" height="512">
            @if($listing->secondary_image_url)
                {{-- La segunda foto NO lleva src: es la del hover y la galeria
                     del producto no tiene variantes reducidas, asi que son 24
                     originales a tamano completo por pagina que el visitante
                     casi nunca llega a ver. La hidrata listing-card-script al
                     primer hover/toque sobre la card. --}}
                <img class="mp-card-img-secondary" data-src="{{ $listing->secondary_image_url }}"
                     alt="" loading="lazy" decoding="async" aria-hidden="true"
                     width="512" height="512">
            @endif
        @else
            <div class="mp-card-img-empty">Sin imagen</div>
        @endif

        {{-- «▶ Video»: el producto tiene video publicado. Abajo a la izquierda
             para no pelear con las insignias de oferta. Solo la insignia: el
             video NO se reproduce en la card (20-30 a la vez castigarían el
             celular y nuestro servidor); se ve en la galería de la ficha. --}}
        @if($listing->hasPromoVideo())
            <span class="mp-card-video" aria-label="Este producto tiene video">
                <svg width="10" height="10" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M8 5.5v13a1 1 0 0 0 1.5.86l10.5-6.5a1 1 0 0 0 0-1.72L9.5 4.64A1 1 0 0 0 8 5.5z"/></svg>
                Video
            </span>
        @endif

        {{-- Corazón de favoritos: top-right de la imagen. El JS de
             listing-card-script lo hidrata con el estado actual al cargar
             la vista y maneja el toggle vía POST /marketplace/favorites/toggle. --}}
        <button type="button"
                class="mp-card-fav"
                data-listing-id="{{ $listing->id }}"
                aria-label="Guardar en favoritos"
                aria-pressed="false">
            {{-- Iconos de la card con <use>: el dibujo vive UNA vez en el
                 sprite del layout (#mpi-*), no repetido en cada tarjeta. --}}
            <svg class="mp-card-fav-icon" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><use href="#mpi-heart"/></svg>
        </button>

        @php
            // Si el producto esta en oferta, ocultamos NUEVO/Top/Best
            // para no saturar visualmente. La oferta SIEMPRE gana en
            // prominencia — es el call-to-action principal de la card.
            $cardHasOfferBadge = !empty($listing->is_on_offer) && !empty($listing->discount_pct);
        @endphp
        <div class="mp-card-badges">
            @if(!$cardHasOfferBadge)
                @if(!empty($listing->is_featured) && (empty($listing->featured_until) || \Carbon\Carbon::parse($listing->featured_until)->isFuture()))
                    <span class="mp-badge mp-badge--top" title="Producto destacado" style="background:linear-gradient(135deg,#fbbf24,#f59e0b);color:#fff">⭐ Destacado</span>
                @elseif($showTopBadge)
                    <span class="mp-badge mp-badge--top" title="Destacado">⭐ Top</span>
                @elseif($showBestBadge)
                    <span class="mp-badge mp-badge--best" title="Más vendido">🔥 Más vendido</span>
                @elseif($showNewBadge)
                    <span class="mp-badge mp-badge--new" title="Nuevo">NUEVO</span>
                @endif
            @endif
            {{-- El badge "Verificado" se removió de las cards del listado (tapaba la
                 imagen y se veía raro). La verificación de tienda se muestra en la
                 PÁGINA DEL PRODUCTO, junto al vendedor. --}}
            @if($cardHasOfferBadge)
                @if(($listing->discount_source ?? null) === 'flash_sale')
                    <span class="mp-badge mp-badge--flash" title="Oferta por tiempo limitado">⚡ Flash -{{ $listing->discount_pct }}%</span>
                @elseif(($listing->discount_source ?? null) === 'variant_partial')
                    {{-- El descuento no alcanza a todas las variantes, o no todas
                         con el mismo porcentaje: "hasta" evita prometer a todo el
                         producto el descuento que solo tiene una talla. --}}
                    <span class="mp-badge mp-badge--offer" title="Algunas opciones de este producto están en oferta">hasta -{{ $listing->discount_pct }}%</span>
                @else
                    <span class="mp-badge mp-badge--offer" title="En oferta">-{{ $listing->discount_pct }}%</span>
                @endif
            @endif
            @if(!empty($listing->price_drop_amount) && $listing->price_drop_amount > 0)
                <span class="mp-badge mp-badge--pricedrop"
                      title="Bajó S/ {{ number_format($listing->price_drop_amount, 2) }} desde que lo guardaste"
                      style="background:#bbf7d0;color:#166534;border:1px solid #86efac">
                    📉 Bajó S/ {{ number_format($listing->price_drop_amount, 2) }}
                </span>
            @endif
            @if(!empty($listing->is_pack))
                @php
                    $packCount = is_array($listing->pack_contents) ? count($listing->pack_contents) : 0;
                @endphp
                <span class="mp-badge mp-badge--pack"
                      title="Combo de {{ $packCount }} producto{{ $packCount === 1 ? '' : 's' }}"
                      style="background:#ede9fe;color:#5b21b6;border:1px solid #c4b5fd">
                    📦 Pack{{ $packCount > 0 ? ' ×' . $packCount : '' }}
                </span>
            @endif
        </div>

    </div>

    <div class="mp-card-body">
        <h3 class="mp-card-title">{{ $listing->title }}</h3>

        @if($listing->rating_count > 0)
            <div class="mp-card-rating">
                <span class="mp-card-rating-stars">
                    @for($i=1;$i<=5;$i++){{ $i <= round($listing->avg_rating) ? '★' : '☆' }}@endfor
                </span>
                <span class="mp-card-rating-count">({{ $listing->rating_count }})</span>
            </div>
        @endif

        @php
            $cardHasVariants = !empty($listing->has_variants);
            // Las cards de variante concreta (explodeVariantsIntoCards) van al
            // detalle a confirmar la variante, no quick-add del padre.
            $cardCanQuickAdd = !$cardHasVariants
                            && empty($listing->variant_card_id)
                            && empty($listing->is_pack)
                            && ($listing->display_price ?? 0) > 0
                            && ($listing->stock ?? 0) > 0;
            $cardHasDiscount = !empty($listing->is_on_offer)
                            && !empty($listing->original_price)
                            && $listing->original_price > $listing->display_price;
        @endphp
        <div class="mp-card-price-row">
            <div class="mp-card-price-info">
                @if($listing->display_price > 0)
                    @if($cardHasVariants)
                        <span class="mp-card-price-prefix">Desde</span>
                        <span class="mp-card-price">S/ {{ number_format($listing->min_price ?? $listing->display_price, 2) }}</span>
                    @else
                        {{-- Precio vigente + "-X%" juntos (nowrap) para que el chip
                             de descuento quede SIEMPRE al costado del precio, aunque
                             la card sea angosta. El precio tachado va debajo. --}}
                        <span class="mp-card-price-lead">
                            <span class="mp-card-price">S/ {{ number_format($listing->display_price, 2) }}</span>
                            @if($cardHasDiscount && !empty($listing->discount_pct))
                                <span class="mp-card-price-pct">-{{ $listing->discount_pct }}%</span>
                            @endif
                        </span>
                        @if($cardHasDiscount)
                            <span class="mp-card-price-old">S/ {{ number_format($listing->original_price, 2) }}</span>
                            @if(!empty($listing->discount_pct))
                                {{-- Ahorro en píldora verde (lo más persuasivo). El wrapper
                                     fuerza el salto de línea dentro del flex-wrap del price-info. --}}
                                <span class="mp-card-saving-line">
                                    <span class="mp-card-price-saving">Ahorras S/ {{ number_format($listing->original_price - $listing->display_price, 2) }}</span>
                                </span>
                            @endif
                        @endif
                    @endif
                    {{-- Precio personalizado: si el comprador logueado tiene un
                         cupon de plataforma aplicable, mostramos el precio que
                         pagaria al usarlo. Se aplica auto en checkout. --}}
                    @if(!empty($listing->personal_discount) && $listing->personal_discount > 0)
                        <span class="mp-card-personal" title="Cupon {{ $listing->personal_code }}">
                            Con tu cupon: <strong>S/ {{ number_format($listing->personal_price, 2) }}</strong>
                        </span>
                    @endif
                @else
                    <span style="color:#6b7280;font-size:13px;font-weight:500">Consultar precio</span>
                @endif
            </div>

            {{-- Botón quick-add al lado del precio. Si tiene precio y stock
                 sin variantes, agrega 1 al carrito directo. Si tiene
                 variantes/pack, va al detalle. --}}
            @if(($listing->display_price ?? 0) > 0 && ($listing->stock ?? 0) > 0)
                <button type="button"
                        class="mp-card-quickadd {{ $cardCanQuickAdd ? 'is-quickadd' : 'is-detail' }}"
                        data-listing-id="{{ $listing->id }}"
                        data-listing-slug="{{ $listing->slug }}"
                        data-detail-url="{{ $cardUrl }}"
                        data-has-variants="{{ $cardHasVariants ? '1' : '0' }}"
                        aria-label="{{ $cardCanQuickAdd ? 'Añadir al carrito' : 'Ver detalles' }}">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.8" stroke-linecap="round" aria-hidden="true"><use href="#mpi-plus"/></svg>
                </button>
            @endif
        </div>

        {{-- "También en N tiendas desde S/X" — el feature que distingue un
             marketplace de un escaparate. Click filtra por título para
             llevar al comprador al comparador visual. Solo se muestra si
             hay al menos otra tienda con el mismo producto. --}}
        @if(!empty($listing->also_in_count) && $listing->also_in_count > 0)
            @php
                $alsoInUrl = route('marketplace.index', ['q' => $listing->title]);
                $alsoInMin = $listing->also_in_min_price ?? null;
                $cardEffPrice = (float) ($listing->display_price ?? 0);
                // Solo destacamos precio si en otra tienda es genuinamente
                // mas barato (>1% de diferencia). Si los precios son similares
                // o el propio es el mas bajo, solo mostramos el count para
                // no inducir al comprador a hacer un click en falso.
                $alsoIsCheaper = $alsoInMin !== null && $alsoInMin > 0
                                && $cardEffPrice > 0
                                && $alsoInMin < ($cardEffPrice * 0.99);
                $alsoLabel = $listing->also_in_count === 1 ? 'otra tienda' : ($listing->also_in_count . ' tiendas más');
            @endphp
            <span class="mp-card-alsoin js-alsoin-link {{ $alsoIsCheaper ? 'is-cheaper' : '' }}"
                  role="link" tabindex="0"
                  data-href="{{ $alsoInUrl }}"
                  title="Comparar este producto en otras tiendas">
                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><use href="#mpi-store"/></svg>
                <span>
                    @if($alsoIsCheaper)
                        También en {{ $alsoLabel }} · desde
                        <strong>S/ {{ number_format($alsoInMin, 2) }}</strong>
                    @else
                        También en {{ $alsoLabel }}
                    @endif
                </span>
            </span>
        @endif

        {{-- Envío gratis: UNA etiqueta como mucho y solo si la tienda lo
             confirmó (ShippingSummaryText::badge). Más texto satura la card. --}}
        @php $cardShipBadge = \App\Services\Marketplace\ShippingSummaryText::badge(is_array($listing->shipping ?? null) ? $listing->shipping : null); @endphp
        @if($cardShipBadge)
            <span class="mp-card-ship">
                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><use href="#mpi-truck"/></svg>
                {{ $cardShipBadge }}
            </span>
        @endif

        {{-- Nombre de la tienda removido del card de listado (saturaba el grid).
             Sigue visible en la página de detalle del producto y en el cart.
             Si lo quieres reactivar para alguna vista puntual, pasa
             $showShopName=true al render del partial. --}}
        @if(!empty($showShopName))
            <div class="mp-card-shop">
                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><use href="#mpi-store"/></svg>
                @if($listing->subdomain)
                    <span class="mp-card-shop-name mp-card-shop-link js-shop-link"
                          data-href="{{ route('marketplace.tenant', ['subdomain' => $listing->subdomain]) }}"
                          title="Ver tienda {{ $listing->seller_display }}">{{ $listing->seller_display }}</span>
                @else
                    <span class="mp-card-shop-name" title="Vendido por {{ $listing->seller_display }}">{{ $listing->seller_display }}</span>
                @endif
            </div>
        @endif

        {{-- Dots de color: solo cuando el value tiene color_hex Y al menos una
             variante con stock > 0 lo usa (filtrado en el controller).
             Usamos <button type="button"> en vez de <span> para que touch
             en iOS NO active el <a> padre — los buttons se comportan como
             "no-link" nativamente. --}}
        @if(!empty($listing->color_dots) && $listing->color_dots->count())
            <div class="mp-card-colors" aria-label="Colores disponibles">
                @foreach($listing->color_dots as $cd)
                    @php
                        $isActiveDot = !empty($listing->active_color_hex)
                            && strcasecmp($cd->color_hex, $listing->active_color_hex) === 0;
                    @endphp
                    <button type="button" class="mp-card-color-dot mp-card-color-dot--hex {{ $isActiveDot ? 'is-active' : '' }}"
                            @if(!empty($cd->image_url)) data-img="{{ $cd->image_url }}" @endif
                            title="{{ $cd->value }}"
                            aria-label="Ver en {{ $cd->value }}"
                            style="background:{{ $cd->color_hex }}"></button>
                @endforeach
            </div>
        @endif

        {{-- Thumbs de variantes con imagen propia (cuando NO hay opción "color"
             pero sí imágenes por variante). --}}
        {{-- `color_dots` es una Collection: empty() de una colección VACÍA es
             false, así que la condición vieja nunca dejaba ver estas fotos. --}}
        @if((empty($listing->color_dots) || !count($listing->color_dots)) && !empty($listing->variant_thumbs) && count($listing->variant_thumbs))
            <div class="mp-card-variants" aria-label="Variantes disponibles">
                @foreach($listing->variant_thumbs as $vt)
                    {{-- data-img sigue siendo la foto completa: es la que pasa a
                         la imagen grande de la card al elegir la variante. El
                         <img> del botón (20 px) usa la `_small` si existe. --}}
                    <button type="button" class="mp-card-variant-dot"
                            data-img="{{ $vt->image_url }}"
                            title="{{ $vt->display_name }}"
                            aria-label="Ver {{ $vt->display_name }}">
                        <img src="{{ $vt->thumb_url ?? $vt->image_url }}" alt="" width="20" height="20" loading="lazy" decoding="async">
                    </button>
                @endforeach
            </div>
        @endif

    </div>
</div>
