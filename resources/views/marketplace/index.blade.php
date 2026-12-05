@extends('marketplace.layout')

{{-- El <title> de la portada sale de /admin/marketplace/seo.

     Antes estaba escrito a mano aqui, y eso hacia que el campo «titulo» del
     panel NO controlara el titular azul del resultado de Google: solo se
     usaba al compartir el enlace (og:title). Google mostraba «Marketplace
     ebaemy» mientras el panel tenia configurado un titulo con propuesta de
     valor que nadie veia.

     Al no declarar la seccion, el layout aplica su default, que es
     marketplace_og_title. Las paginas de busqueda si llevan titulo propio
     porque el termino buscado es lo unico que las distingue. --}}
@if($q)
    @section('title', 'Buscar "'.$q.'" — Marketplace ebaemy')
    {{-- Resultados de busqueda interna: Google pide no indexarlos (contenido
         que cambia con cada termino y miles de URLs sin valor propio). Se usa
         noindex y no robots.txt para que pueda leer la directiva y seguir
         los enlaces a las fichas. --}}
    @section('robots', 'noindex, follow')
@elseif($listings->currentPage() > 1)
    {{-- La pagina 2+ del catalogo es canonica de si misma: el layout tomaba
         url()->current(), que quita el ?page y la apuntaba a la portada. --}}
    @section('canonical', route('marketplace.index') . '?page=' . $listings->currentPage())
    @if($listings->isEmpty())
        @section('robots', 'noindex, follow')
    @endif
@endif

@section('content')

@php
    $baseQs = array_filter([
        'q'         => $q,
        'sort'      => $sort,
        'price_min' => $priceMin,
        'price_max' => $priceMax,
        'shop'      => $shopSubdomain ?? null,
        'on_offer'  => !empty($onOfferOnly) ? 1 : null,
        'verified'  => !empty($verifiedOnly) ? 1 : null,
        'in_stock'  => !empty($inStockOnly) ? 1 : null,
        'packs'     => !empty($packsOnly) ? 1 : null,
        'brand'     => $brand ?? null,
        'official_category_id' => $officialCatId ?? null,
    ], fn($v) => $v !== null && $v !== '');

    $hasBooleanFilter = !empty($onOfferOnly) || !empty($verifiedOnly) || !empty($inStockOnly) || !empty($packsOnly);
    $hasFilters = !empty($q) || !empty($category) || !empty($officialCatId) || !empty($brand) || $priceMin !== null || $priceMax !== null || !empty($shopSubdomain) || $hasBooleanFilter;
    $isHome = empty($q) && empty($category) && empty($officialCatId) && $priceMin === null && $priceMax === null && empty($shopSubdomain) && !$hasBooleanFilter;
    $isShowcaseHome = !empty($isShowcaseHome);

    // Helper para alternar un filtro booleano en el query string actual.
    // Si el filtro está activo lo quita, si no lo agrega.
    $toggleQs = function(string $key) use ($baseQs) {
        $qs = $baseQs;
        if (isset($qs[$key])) unset($qs[$key]);
        else $qs[$key] = 1;
        return $qs;
    };

    // Tiendas únicas derivadas del listado actual (para la sección "Tiendas destacadas").
    // Usamos la data que el listing ya carga — cero cambios al controller.
    $featuredShops = collect();
    if ($isHome && !$listings->isEmpty()) {
        $featuredShops = collect($listings->items())
            ->filter(fn ($l) => !empty($l->tenant_fqdn))
            ->groupBy('tenant_fqdn')
            ->map(fn ($items) => $items->first())
            ->take(6)
            ->values();
    }
@endphp

{{-- Hero removido: el cliente ve trust bar + categorías + productos sin
     interferencia. Cero scroll antes del primer producto en móvil. --}}

{{-- Trust bar movida al footer (layout.blade.php) — antes ocupaba espacio
     arriba del fold sin necesidad. Ahora aparece como reaseguro al pie. --}}

{{-- Carrusel de categorías removido del home: la navegación de categorías
     vive en el mega menú del header (botón "Categorías" de la search bar)
     y en la barra de chips superior. Evita duplicación visual. --}}

{{-- Tiendas destacadas se muestran DESPUÉS del listado de productos para no
     desplazar la fila de productos por debajo del fold (UX 2026: productos primero). --}}

{{-- ═══════════════════════ BANNER DE URGENCIA (al filtrar por ofertas) ═══════════════════════
     Cuando el cliente esta viendo /marketplace?on_offer=1, mostramos un
     banner sticky arriba del grid con countdown a la oferta mas pronta.
     Aumenta urgencia y conversion. --}}
@php
    $soonestOfferEnd = null;
    if (!empty($onOfferOnly) && !$listings->isEmpty()) {
        $soonestOfferEnd = collect($listings->items())
            ->filter(fn ($l) => !empty($l->offer_ends_at))
            ->map(fn ($l) => \Carbon\Carbon::parse($l->offer_ends_at))
            ->filter(fn ($d) => $d->isFuture())
            ->sort()
            ->first();
    }
@endphp
{{-- La portada no tenia <h1>: el encabezado principal es lo primero que
     Google lee para saber de que trata la pagina, y aqui debe decir «tiendas»
     junto a la marca, que es como nos buscan («ebaemy tiendas»). Oculto a la
     vista (el diseno ya tiene su cabecera) pero presente para buscadores y
     lectores de pantalla. --}}
<h1 style="position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0">
    @if($q)
        Resultados para «{{ $q }}» en ebaemy
    @else
        ebaemy: tiendas peruanas verificadas en un solo marketplace
    @endif
</h1>
{{-- Banner de cupones por vencer (item 8 roadmap visibilidad).
     Solo se renderiza si el comprador logueado tiene cupones que
     vencen en <=72h. Muestra los 3 ms prximos como pills con
     contador. --}}
@if(isset($expiringCoupons) && $expiringCoupons->isNotEmpty())
    <a href="{{ route('marketplace.account.coupons') }}" class="mp-coupons-expiring-banner">
        <span class="mp-coupons-expiring-banner__icon">⏰</span>
        <span class="mp-coupons-expiring-banner__body">
            <strong>{{ $expiringCoupons->count() === 1 ? 'Tienes 1 cupn que vence pronto' : 'Tienes ' . $expiringCoupons->count() . ' cupones por vencer' }}</strong>
            <span class="mp-coupons-expiring-banner__list">
                @foreach($expiringCoupons as $ec)
                    @php
                        $vLabel = $ec->type === 'percent' ? '-' . (int) $ec->value . '%' : '-S/ ' . number_format($ec->value, 0);
                        $hoursLeft = \Carbon\Carbon::parse($ec->expires_at)->diffInHours(now());
                    @endphp
                    <span class="mp-coupons-expiring-pill">
                        <code>{{ $ec->code }}</code>
                        <em>{{ $vLabel }}</em>
                        <small>{{ $hoursLeft }}h</small>
                    </span>
                @endforeach
            </span>
        </span>
        <span class="mp-coupons-expiring-banner__arrow"></span>
    </a>

@endif

@if($soonestOfferEnd)
    <div class="mp-offers-urgency-banner" data-ends-at="{{ $soonestOfferEnd->toIso8601String() }}">
        <span class="mp-offers-urgency-banner__icon">⏰</span>
        <span class="mp-offers-urgency-banner__text">
            La oferta más próxima termina en
            <strong class="mp-offers-urgency-banner__countdown" data-countdown>—</strong>
            — ¡aprovecha antes que se acabe!
        </span>
    </div>


@endif

{{-- ═══════════════════════ MODO SELECCION MULTIPLE (solo en ofertas) ═══════════════════════
     Al filtrar por ofertas, ofrecemos un toggle que activa checkboxes en
     las cards. Sticky bar abajo muestra contador + ahorro total + boton
     'Agregar al carrito'. Bulk add en un solo POST. --}}
@if(!empty($onOfferOnly) && !$listings->isEmpty())
    <div class="mp-bulk-toggle-row">
        <button type="button" id="mpBulkToggle" class="mp-bulk-toggle" aria-pressed="false">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><polyline points="9 11 12 14 22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>
            <span data-bulk-label>Comprar varias a la vez</span>
        </button>
        <span class="mp-bulk-toggle-hint">Selecciona varias ofertas y agrégalas al carrito de un click.</span>
    </div>

    {{-- Sticky bar abajo cuando hay items seleccionados --}}
    <div class="mp-bulk-bar" id="mpBulkBar" hidden role="region" aria-label="Resumen seleccion">
        <div class="mp-bulk-bar__info">
            <strong id="mpBulkCount">0</strong> seleccionados
            <span class="mp-bulk-bar__savings">· Ahorras <strong id="mpBulkSavings">S/ 0.00</strong></span>
        </div>
        <div class="mp-bulk-bar__actions">
            <button type="button" id="mpBulkClear" class="mp-bulk-bar__clear">Limpiar</button>
            <button type="button" id="mpBulkAdd" class="mp-bulk-bar__add">
                Agregar al carrito
                <span id="mpBulkAddTotal" class="mp-bulk-bar__add-total"></span>
            </button>
        </div>
    </div>




@endif

{{-- ═══════════════════════ OFERTAS DEL DÍA (solo home, ≥4 ofertas) ═══════════════════════
     Ocultar cuando el visitante ya esta filtrando por ofertas (?on_offer=1) —
     el listado de abajo ya muestra los mismos productos, evitar duplicado.
     El carrusel + modal viven en el partial compartido con la página de tienda. --}}
{{-- ═══════════════════════ VITRINA DEL INICIO (fase 2 del rediseño) ═══════════════════════
     Portada de temporada (configurable en /admin/marketplace/portada),
     «Compra por categoría» con foto real y un carrusel de productos por cada
     categoría con más productos. Solo en el inicio limpio, página 1: al
     buscar o filtrar el comprador ya sabe lo que quiere. Los datos salen de
     App\Services\Marketplace\HomeShowcase (cache de 10 min). --}}
@if($isShowcaseHome)
    @include('marketplace.partials.home-hero', ['hero' => $hero ?? null])
    @include('marketplace.partials.home-categories', ['tiles' => $categoryTiles ?? collect(), 'eagerTiles' => empty($hero) ? 3 : 0])
    {{-- Solo el PRIMER carrusel va en el HTML: el resto de carruseles,
         «Míralo en video» y «Ofertas del día» llegan al acercarse con el
         scroll (partials/showcase-deferred, 2026-11-19). --}}
    @include('marketplace.partials.category-reels', ['reels' => $categoryReels ?? collect()])
    @include('marketplace.partials.showcase-deferred', ['sections' => $deferredSections ?? []])
@endif

@php
    // En el inicio con vitrina las ofertas van diferidas (arriba).
    $mpOffersRail = !$isShowcaseHome && isset($dailyOffers) && $dailyOffers->count() >= 4 && empty($onOfferOnly);
@endphp
@if($mpOffersRail)
    @php
        $offerTenantsCount = collect($dailyOffers)->pluck('hostname_id')->unique()->count();
    @endphp
    @include('marketplace.partials.daily-offers', [
        'offers'       => $dailyOffers,
        'seeAllUrl'    => route('marketplace.index', ['on_offer' => 1]),
        'modalSeenKey' => 'mp_offers_modal_seen',
        'offersSub'    => 'Descuentos vigentes de ' . $offerTenantsCount . ' tienda' . ($offerTenantsCount === 1 ? '' : 's') . ' verificada' . ($offerTenantsCount === 1 ? '' : 's') . '. Aprovecha mientras duren.',
        // Con la vitrina encima, el carril de ofertas queda bajo el primer
        // pliegue: sus fotos ya no corren prisa.
        'offersEager'  => $isShowcaseHome ? 0 : 3,
    ])
@endif

{{-- ═══════════════════════ BREADCRUMB (resultados filtrados) ═══════════════════════ --}}
@if($q || $category)
    <nav class="mp-breadcrumb">
        <a href="{{ route('marketplace.index') }}">Marketplace</a>
        @if($category)
            <span class="sep">›</span>
            <span>{{ $category }}</span>
        @endif
        @if($q)
            <span class="sep">›</span>
            <span>Resultados para "{{ $q }}"</span>
        @endif
    </nav>
@endif

{{-- ═══════════════════════ LAYOUT LISTADO ═══════════════════════ --}}
<div class="mp-list-layout" id="productos">

    {{-- Barra horizontal mobile con [Ordenar] [Filtros] juntos.
         Solo visible en mobile (CSS abajo en mp-mobile-topbar). En desktop
         el ordenar vive dentro de .mp-toolbar y los filtros estn en el sidebar.

         El select de ordenar usa los mismos hidden inputs que la versin
         desktop pero hace submit nativo (el browser muestra el picker
         nativo en mobile, mejor UX que un custom dropdown). --}}
    {{-- Fila de chips «como app» (tanda 3 del rediseño, 2026-12-05). Solo
         celular (≤768 px): Ordenar, Filtros y tres atajos que se prenden y
         apagan con un toque. Va en el flujo y se queda pegada bajo la
         cabecera al bajar. En el inicio con vitrina no sale: ahí no hay nada
         que filtrar todavía. Reemplaza a la barra .mp-mobile-topbar. --}}
    @unless($isShowcaseHome)
    @php
        $chipQuery = request()->except(['page']);
        $chipToggle = function (string $key) use ($chipQuery) {
            $p = $chipQuery;
            if (!empty($p[$key])) unset($p[$key]); else $p[$key] = 1;
            return route('marketplace.index', $p);
        };
        $chipSortLabels = ['relevance' => 'Relevancia', 'price_asc' => 'Menor precio', 'price_desc' => 'Mayor precio', 'newest' => 'Más recientes'];
        $chipFilterCount = (int) !empty($category) + (int) !empty($officialCatId) + (int) !empty($brand)
            + (int) ($priceMin !== null || $priceMax !== null) + (int) !empty($shopSubdomain) + (int) !empty($packsOnly);
    @endphp
    <div class="mp-chipbar" role="toolbar" aria-label="Ordenar y filtrar">
        <form method="GET" action="{{ route('marketplace.index') }}" class="mp-chip mp-chip--sort {{ ($sort && $sort !== 'relevance') ? 'is-on' : '' }}">
            @foreach($chipQuery as $k => $v)
                @if($k !== 'sort' && !is_array($v))<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endif
            @endforeach
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M3 6h18M6 12h12M10 18h4"/></svg>
            <span>{{ $chipSortLabels[$sort] ?? 'Relevancia' }}</span>
            <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" aria-hidden="true"><polyline points="6 9 12 15 18 9"/></svg>
            <select name="sort" onchange="this.form.submit()" aria-label="Ordenar">
                @foreach($chipSortLabels as $val => $lab)
                    <option value="{{ $val }}" {{ ($sort ?: 'relevance') === $val ? 'selected' : '' }}>{{ $lab }}</option>
                @endforeach
            </select>
        </form>
        <button type="button" class="mp-chip {{ $chipFilterCount ? 'is-on' : '' }}"
                onclick="document.getElementById('mpFilters').classList.add('is-open'); document.body.style.overflow='hidden';">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><line x1="4" y1="21" x2="4" y2="14"/><line x1="4" y1="10" x2="4" y2="3"/><line x1="12" y1="21" x2="12" y2="12"/><line x1="12" y1="8" x2="12" y2="3"/><line x1="20" y1="21" x2="20" y2="16"/><line x1="20" y1="12" x2="20" y2="3"/><line x1="1" y1="14" x2="7" y2="14"/><line x1="9" y1="8" x2="15" y2="8"/><line x1="17" y1="16" x2="23" y2="16"/></svg>
            <span>Filtros{{ $chipFilterCount ? ' (' . $chipFilterCount . ')' : '' }}</span>
        </button>
        <a href="{{ $chipToggle('on_offer') }}" class="mp-chip {{ !empty($onOfferOnly) ? 'is-on' : '' }}" @if(!empty($onOfferOnly)) aria-pressed="true" @endif>Ofertas</a>
        <a href="{{ $chipToggle('in_stock') }}" class="mp-chip {{ !empty($inStockOnly) ? 'is-on' : '' }}" @if(!empty($inStockOnly)) aria-pressed="true" @endif>Con stock</a>
        <a href="{{ $chipToggle('verified') }}" class="mp-chip {{ !empty($verifiedOnly) ? 'is-on' : '' }}" @if(!empty($verifiedOnly)) aria-pressed="true" @endif>Tiendas verificadas</a>
    </div>
    @endunless


    <aside class="mp-filters-card" id="mpFilters">
        <div class="mp-filters-header">
            <h3>Filtrar productos</h3>
            @if($hasFilters)
                <a href="{{ route('marketplace.index') }}" class="mp-filters-clear">Limpiar</a>
            @endif
            <button type="button" class="mp-filters-close"
                    onclick="document.getElementById('mpFilters').classList.remove('is-open'); document.body.style.overflow='';"
                    style="display:none" id="mpFiltersClose">×</button>
        </div>

        {{-- Bloque "Categorías" del sidebar removido: mostraba las categorías
             internas del tenant (Macetas, OFERTA/SALE, etc.) que se mezclaban
             con la taxonomía oficial del marketplace de los chips de arriba.
             La taxonomía oficial sigue activa vía /marketplace/c/{slug}. --}}

        {{-- (filtro de tiendas movido al final del panel) --}}

        {{-- Categoría: las raíces OFICIALES con su número (fase 2). Sin otros
             filtros, cada una lleva a su página de categoría (la URL que
             posiciona, ver project_decision_seo_marketplace_gana); con una
             búsqueda o filtros activos, filtra ESOS resultados con
             ?official_category_id= y conserva lo demás. Siempre <a href>:
             rastreable y sin JS. --}}
        @if(!empty($categoryFacet) && $categoryFacet->count() > 0)
            @php
                $catFacetQs   = array_diff_key($baseQs, ['official_category_id' => null, 'sort' => null]);
                $catFacetPage = empty($catFacetQs);   // nada más que filtrar → página de categoría
                $catFacetBase = array_diff_key($baseQs, ['official_category_id' => null]);
                if (($catFacetBase['sort'] ?? null) === 'relevance') unset($catFacetBase['sort']);   // es el orden por defecto
            @endphp
            <div class="mp-filter-group">
                <div class="mp-filter-label">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/></svg>
                    Categoría
                </div>
                <ul class="mp-facet-list" id="mpCatFacet">
                    @if(!empty($officialCatId))
                        <li>
                            <a href="{{ route('marketplace.index', $catFacetBase) }}" class="mp-facet-link">
                                <span class="mp-facet-link__name">‹ Todas las categorías</span>
                            </a>
                        </li>
                    @endif
                    @foreach($categoryFacet as $cf)
                        @php
                            $cfHref = $catFacetPage
                                ? route('marketplace.category_official', ['fullSlug' => $cf->full_slug])
                                : route('marketplace.index', array_merge($catFacetBase, ['official_category_id' => $cf->id]));
                        @endphp
                        <li @if($loop->index >= 8 && (int) ($officialCatId ?? 0) !== (int) $cf->id) class="mp-facet-more" hidden @endif>
                            <a href="{{ $cfHref }}"
                               class="mp-facet-link {{ (int) ($officialCatId ?? 0) === (int) $cf->id ? 'is-active' : '' }}"
                               @if((int) ($officialCatId ?? 0) === (int) $cf->id) aria-current="true" @endif>
                                <span class="mp-facet-link__name">{{ $cf->name }}</span>
                                <span class="mp-facet-link__count">{{ $cf->count }}</span>
                            </a>
                        </li>
                    @endforeach
                </ul>
                @if($categoryFacet->count() > 8)
                    <button type="button" class="mp-facet-toggle" aria-controls="mpCatFacet" aria-expanded="false"
                            onclick="var x=this.getAttribute('aria-expanded')==='true';document.querySelectorAll('#mpCatFacet .mp-facet-more').forEach(function(li){li.hidden=x;});this.setAttribute('aria-expanded',x?'false':'true');this.textContent=x?'Ver todas ({{ $categoryFacet->count() }})':'Ver menos';">
                        Ver todas ({{ $categoryFacet->count() }})
                    </button>
                @endif
            </div>
        @endif

        <div class="mp-filter-group">
            <div class="mp-filter-label">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
                Precio (S/)
            </div>
            {{-- Rangos rápidos (fase 2): los mismos price_min/price_max del
                 Desde/Hasta de abajo, a un toque. Tocar el rango activo lo quita. --}}
            @php
                $priceChipBase = array_diff_key($baseQs, ['price_min' => null, 'price_max' => null]);
                if (($priceChipBase['sort'] ?? null) === 'relevance') unset($priceChipBase['sort']);   // es el orden por defecto
                $priceChips = [
                    ['label' => 'Hasta S/ 30',  'min' => null, 'max' => 30],
                    ['label' => 'S/ 30–100',    'min' => 30,   'max' => 100],
                    ['label' => 'S/ 100–300',   'min' => 100,  'max' => 300],
                    ['label' => '+ S/ 300',     'min' => 300,  'max' => null],
                ];
            @endphp
            <div class="mp-price-chips">
                @foreach($priceChips as $pc)
                    @php
                        $pcActive = (float) ($priceMin ?? -1) === (float) ($pc['min'] ?? -1)
                                 && (float) ($priceMax ?? -1) === (float) ($pc['max'] ?? -1);
                        $pcQs = $pcActive ? $priceChipBase : array_merge($priceChipBase, array_filter(['price_min' => $pc['min'], 'price_max' => $pc['max']], fn ($v) => $v !== null));
                    @endphp
                    <a href="{{ route('marketplace.index', $pcQs) }}" rel="nofollow"
                       class="mp-price-chip {{ $pcActive ? 'is-active' : '' }}"
                       @if($pcActive) aria-current="true" @endif>{{ $pc['label'] }}</a>
                @endforeach
            </div>
            <form method="GET" action="{{ route('marketplace.index') }}">
                @if($q)             <input type="hidden" name="q"        value="{{ $q }}">             @endif
                @if($category)      <input type="hidden" name="category" value="{{ $category }}">      @endif
                @if(!empty($officialCatId)) <input type="hidden" name="official_category_id" value="{{ $officialCatId }}"> @endif
                @if($sort && $sort !== 'relevance') <input type="hidden" name="sort" value="{{ $sort }}"> @endif
                @if($shopSubdomain) <input type="hidden" name="shop"     value="{{ $shopSubdomain }}"> @endif
                {{-- Preservar filtros booleanos al aplicar precio --}}
                @if(!empty($onOfferOnly))  <input type="hidden" name="on_offer" value="1"> @endif
                @if(!empty($verifiedOnly)) <input type="hidden" name="verified" value="1"> @endif
                @if(!empty($inStockOnly))  <input type="hidden" name="in_stock" value="1"> @endif
                @if(!empty($packsOnly))    <input type="hidden" name="packs"    value="1"> @endif
                @if(!empty($brand))        <input type="hidden" name="brand"    value="{{ $brand }}"> @endif
                <div class="mp-price-range">
                    <input type="number" name="price_min" min="0" step="0.01" placeholder="Desde" value="{{ $priceMin !== null ? $priceMin : '' }}">
                    <span class="mp-price-range-sep">—</span>
                    <input type="number" name="price_max" min="0" step="0.01" placeholder="Hasta" value="{{ $priceMax !== null ? $priceMax : '' }}">
                </div>
                <button type="submit" class="mp-filter-apply">Aplicar</button>
            </form>
        </div>

        @if(isset($brands) && $brands->count() > 0)
        <div class="mp-filter-group">
            <div class="mp-filter-label">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"/><line x1="7" y1="7" x2="7.01" y2="7"/></svg>
                Marca
            </div>
            <form method="GET" action="{{ route('marketplace.index') }}">
                @if($q)             <input type="hidden" name="q"        value="{{ $q }}">             @endif
                @if($category)      <input type="hidden" name="category" value="{{ $category }}">      @endif
                @if(!empty($officialCatId)) <input type="hidden" name="official_category_id" value="{{ $officialCatId }}"> @endif
                @if($sort && $sort !== 'relevance') <input type="hidden" name="sort" value="{{ $sort }}"> @endif
                @if($shopSubdomain) <input type="hidden" name="shop"     value="{{ $shopSubdomain }}"> @endif
                @if($priceMin !== null) <input type="hidden" name="price_min" value="{{ $priceMin }}"> @endif
                @if($priceMax !== null) <input type="hidden" name="price_max" value="{{ $priceMax }}"> @endif
                @if(!empty($onOfferOnly))  <input type="hidden" name="on_offer" value="1"> @endif
                @if(!empty($verifiedOnly)) <input type="hidden" name="verified" value="1"> @endif
                @if(!empty($inStockOnly))  <input type="hidden" name="in_stock" value="1"> @endif
                @if(!empty($packsOnly))    <input type="hidden" name="packs"    value="1"> @endif
                <select name="brand" class="mp-filter-select" aria-label="Filtrar por marca" onchange="this.form.submit()" style="width:100%;padding:8px 10px;border:1px solid #e5e7eb;border-radius:8px;font-size:13px;background:#fff;color:#374151">
                    <option value="">Todas las marcas</option>
                    @foreach($brands as $b)
                        <option value="{{ $b }}" {{ ($brand ?? null) === $b ? 'selected' : '' }}>{{ $b }}</option>
                    @endforeach
                </select>
            </form>
        </div>
        @endif

        <div class="mp-filter-group">
            <div class="mp-filter-label">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M20 12V2H4v10l8 10 8-10z"/></svg>
                Ofertas
            </div>
            <a href="{{ route('marketplace.index', $toggleQs('on_offer')) }}"
               class="mp-filter-checkbox {{ !empty($onOfferOnly) ? 'is-active' : '' }}">
                <input type="checkbox" {{ !empty($onOfferOnly) ? 'checked' : '' }} onclick="return false" aria-hidden="true" tabindex="-1">
                Con descuento
            </a>
            <a href="{{ route('marketplace.index', $toggleQs('packs')) }}"
               class="mp-filter-checkbox {{ !empty($packsOnly) ? 'is-active' : '' }}">
                <input type="checkbox" {{ !empty($packsOnly) ? 'checked' : '' }} onclick="return false" aria-hidden="true" tabindex="-1">
                📦 Solo packs / combos
            </a>
            {{-- 'Envío gratis' removido hasta que la feature este implementada.
                 Lo dejamos comentado para reactivar cuando este lista. --}}
        </div>

        <div class="mp-filter-group">
            <div class="mp-filter-label">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M12 2l2.39 5.42L20 8.27l-4 4.15.94 5.58L12 15.77l-4.94 2.23L8 12.42 4 8.27l5.61-.85L12 2z"/></svg>
                Confianza
            </div>
            <a href="{{ route('marketplace.index', $toggleQs('verified')) }}"
               class="mp-filter-checkbox {{ !empty($verifiedOnly) ? 'is-active' : '' }}">
                <input type="checkbox" {{ !empty($verifiedOnly) ? 'checked' : '' }} onclick="return false" aria-hidden="true" tabindex="-1">
                Solo tiendas verificadas
            </a>
            <a href="{{ route('marketplace.index', $toggleQs('in_stock')) }}"
               class="mp-filter-checkbox {{ !empty($inStockOnly) ? 'is-active' : '' }}">
                <input type="checkbox" {{ !empty($inStockOnly) ? 'checked' : '' }} onclick="return false" aria-hidden="true" tabindex="-1">
                Con stock disponible
            </a>
        </div>
        {{-- Tienda: selector compacto AL FINAL de los filtros (fase 1 del rediseño).
             Antes era una lista con todas las tiendas arriba, que crecía con cada
             tienda nueva. Es opcional: el marketplace se recorre por producto. --}}
        @if(!empty($shops) && $shops->count() > 0)
            @php $shopBaseQs = array_diff_key($baseQs, ['shop' => null, 'q' => null]); @endphp
            <div class="mp-filter-group">
                <label class="mp-filter-label" for="mpShopSelect">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 9h18"/><path d="m3 9 1.5-6h15L21 9"/><path d="M3 9v10a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V9"/></svg>
                    Tienda
                </label>
                <select id="mpShopSelect" class="mp-shop-select" onchange="if (this.value) window.location.href = this.value;">
                    <option value="{{ route('marketplace.index', $shopBaseQs) }}" @selected(empty($shopSubdomain))>Todas las tiendas</option>
                    @foreach($shops->sortByDesc('products_count') as $shop)
                        <option value="{{ route('marketplace.index', array_merge($shopBaseQs, ['shop' => $shop->subdomain])) }}" @selected($shopSubdomain === $shop->subdomain)>{{ $shop->name }} ({{ $shop->products_count }})</option>
                    @endforeach
                </select>
            </div>
        @endif
    </aside>

    <div class="mp-main-col">
        <div class="mp-toolbar">
            <div>
                <div class="mp-toolbar-count {{ $isHome ? 'mp-toolbar-count--home' : '' }}">
                    <strong>{{ $listings->total() }}</strong>
                    producto{{ $listings->total() === 1 ? '' : 's' }}
                    @if($q) para "{{ $q }}"@endif
                </div>
                @if($isHome && $listings->total() > 0)
                    <div class="mp-toolbar-subtitle">🔥 Productos destacados de nuestro marketplace</div>
                @endif
            </div>
            <form method="GET" action="{{ route('marketplace.index') }}" style="margin:0">
                @if($q)        <input type="hidden" name="q"        value="{{ $q }}">        @endif
                @if($category) <input type="hidden" name="category" value="{{ $category }}"> @endif
                @if(!empty($officialCatId)) <input type="hidden" name="official_category_id" value="{{ $officialCatId }}"> @endif
                @if($priceMin !== null) <input type="hidden" name="price_min" value="{{ $priceMin }}"> @endif
                @if($priceMax !== null) <input type="hidden" name="price_max" value="{{ $priceMax }}"> @endif
                @if($shopSubdomain)        <input type="hidden" name="shop"     value="{{ $shopSubdomain }}"> @endif
                @if(!empty($onOfferOnly))  <input type="hidden" name="on_offer" value="1"> @endif
                @if(!empty($verifiedOnly)) <input type="hidden" name="verified" value="1"> @endif
                @if(!empty($inStockOnly))  <input type="hidden" name="in_stock" value="1"> @endif
                @if(!empty($packsOnly))    <input type="hidden" name="packs"    value="1"> @endif
                <select name="sort" class="mp-sort-dropdown" onchange="this.form.submit()" aria-label="Ordenar">
                    <option value="relevance" {{ $sort === 'relevance'  ? 'selected' : '' }}>Relevancia</option>
                    <option value="price_asc" {{ $sort === 'price_asc'  ? 'selected' : '' }}>Precio: menor a mayor</option>
                    <option value="price_desc"{{ $sort === 'price_desc' ? 'selected' : '' }}>Precio: mayor a menor</option>
                    <option value="newest"    {{ $sort === 'newest'     ? 'selected' : '' }}>Más recientes</option>
                </select>
            </form>
        </div>

        {{-- ── Pills de filtros activos ────────────────────────────────────
             Muestra arriba del grid TODO lo aplicado. Cada pill tiene su X
             que quita SOLO ese filtro; "Limpiar todo" reset completo.
             Mobile-first: scroll horizontal con fade gradient hint. --}}
        @php
            $activeFilters = [];
            $currentParams = array_filter([
                'q'                    => $q,
                'category'             => $category,
                'official_category_id' => $officialCatId,
                'price_min'            => $priceMin,
                'price_max'            => $priceMax,
                'shop'                 => $shopSubdomain,
                'on_offer'             => $onOfferOnly ? 1 : null,
                'verified'             => $verifiedOnly ? 1 : null,
                'in_stock'             => $inStockOnly ? 1 : null,
                'packs'                => $packsOnly ? 1 : null,
                'brand'                => $brand ?? null,
                'sort'                 => ($sort && $sort !== 'relevance') ? $sort : null,
            ], fn($v) => $v !== null && $v !== '' && $v !== false);

            $removeUrl = function (string ...$keys) use ($currentParams) {
                $kept = $currentParams;
                foreach ($keys as $k) { unset($kept[$k]); }
                return route('marketplace.index', $kept);
            };

            if ($q) {
                $activeFilters[] = ['label' => '🔍 "' . $q . '"', 'url' => $removeUrl('q')];
            }
            if ($shopSubdomain) {
                $shopName = optional($shops->firstWhere('subdomain', $shopSubdomain))->name ?? $shopSubdomain;
                $activeFilters[] = ['label' => '🏪 ' . $shopName, 'url' => $removeUrl('shop')];
            }
            if ($officialCatId) {
                $catName = optional($officialRoots->firstWhere('id', $officialCatId))->name ?? 'Categoría';
                $activeFilters[] = ['label' => '🏷️ ' . $catName, 'url' => $removeUrl('official_category_id')];
            }
            if ($category) {
                $activeFilters[] = ['label' => '🏷️ ' . $category, 'url' => $removeUrl('category')];
            }
            if ($priceMin !== null || $priceMax !== null) {
                $priceLabel = '💰 ';
                if ($priceMin !== null && $priceMax !== null) {
                    $priceLabel .= 'S/ ' . (int)$priceMin . ' - S/ ' . (int)$priceMax;
                } elseif ($priceMin !== null) {
                    $priceLabel .= 'Desde S/ ' . (int)$priceMin;
                } else {
                    $priceLabel .= 'Hasta S/ ' . (int)$priceMax;
                }
                $activeFilters[] = ['label' => $priceLabel, 'url' => $removeUrl('price_min', 'price_max')];
            }
            if ($onOfferOnly)  $activeFilters[] = ['label' => '⚡ Oferta',    'url' => $removeUrl('on_offer'), 'chip' => true];
            if ($verifiedOnly) $activeFilters[] = ['label' => '✓ Verificada', 'url' => $removeUrl('verified'), 'chip' => true];
            if ($inStockOnly)  $activeFilters[] = ['label' => '📦 Con stock', 'url' => $removeUrl('in_stock'), 'chip' => true];
            if ($packsOnly)    $activeFilters[] = ['label' => '🎁 Pack',      'url' => $removeUrl('packs')];
            if (!empty($brand)) $activeFilters[] = ['label' => '🔖 ' . $brand, 'url' => $removeUrl('brand')];
            if ($sort && $sort !== 'relevance') {
                $sortLabels = ['price_asc' => 'Precio ↑', 'price_desc' => 'Precio ↓', 'newest' => 'Más recientes'];
                $activeFilters[] = ['label' => '↕ ' . ($sortLabels[$sort] ?? $sort), 'url' => $removeUrl('sort'), 'chip' => true];
            }
        @endphp

        @if(!empty($activeFilters))
            <div class="mp-active-filters" role="region" aria-label="Filtros activos">
                <span class="mp-active-filters__label">Filtros:</span>
                <div class="mp-active-filters__pills">
                    @foreach($activeFilters as $f)
                        {{-- 'chip' = ya lo muestra la fila de chips del celular (se oculta ahí). --}}
                        <a href="{{ $f['url'] }}" class="mp-pill {{ !empty($f['chip']) ? 'mp-pill--chip' : '' }}" title="Quitar este filtro">
                            <span class="mp-pill__text">{{ $f['label'] }}</span>
                            <svg class="mp-pill__x" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" aria-hidden="true">
                                <line x1="6" y1="6" x2="18" y2="18"/>
                                <line x1="6" y1="18" x2="18" y2="6"/>
                            </svg>
                        </a>
                    @endforeach
                </div>
                @if(count($activeFilters) >= 2)
                    <a href="{{ route('marketplace.index') }}" class="mp-active-filters__clear">Limpiar todo</a>
                @endif
            </div>
        @endif

        {{-- La busqueda original no devolvia nada y se corrigio una errata.
             Se dice SIEMPRE, y se deja volver al termino exacto: el comprador
             tiene que saber que esta viendo otra cosa de lo que escribio. --}}
        @if(request('rescued_from'))
            <div class="mp-rescued" role="status">
                Mostrando resultados para <strong>{{ $q }}</strong>.
                <a href="{{ route('marketplace.index', array_merge(request()->except(['page', 'rescued_from', 'q']), ['q' => request('rescued_from'), 'exact' => 1])) }}">
                    Buscar «{{ request('rescued_from') }}» tal cual
                </a>
            </div>
        @endif

        {{-- Busqueda flexible: ningun producto tenia TODAS las palabras y se
             muestran los que tienen al menos la mitad. Se dice siempre, por
             la misma razon que el rescate de erratas. --}}
        @if(!empty($looseSearch) && $listings->isNotEmpty())
            <div class="mp-rescued" role="status">
                No encontramos "<strong>{{ $q }}</strong>" exacto; te mostramos productos parecidos.
            </div>
        @endif

        @if($listings->isEmpty())
            <div class="mp-empty">
                <div class="mp-empty-icon">
                    <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/><line x1="11" y1="8" x2="11" y2="14"/><line x1="8" y1="11" x2="14" y2="11"/></svg>
                </div>
                <h3>
                    No encontramos resultados
                    @if($q) para "{{ $q }}" @endif
                </h3>
                <p>
                    Sugerencias:
                </p>
                <ul style="margin:8px 0 16px;padding-left:20px;font-size:13.5px;color:#4b5563;line-height:1.7;text-align:left;display:inline-block">
                    <li>Verifica que las palabras estén bien escritas</li>
                    <li>Usa términos más generales (ej. "planta" en lugar de "ficus lyrata 200cm")</li>
                    <li>Prueba sin filtros: <a href="{{ route('marketplace.index', ['q' => $q]) }}" style="color:var(--mp-primary-dark);font-weight:600">buscar "{{ $q ?: 'sin filtros' }}" sin filtros</a></li>
                </ul>
                {{-- Rescate con el asistente: solo se muestra si el bot está encendido
                     (la burbuja define window.mpAiAsk cuando /asistente/estado dice sí). --}}
                @if($q)
                    <div>
                        <button type="button" class="mp-empty__ai" id="mpEmptyAi" hidden
                                data-q="{{ 'Busco ' . mb_substr($q, 0, 120) . '. ¿Qué tienes parecido?' }}">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
                            Pregúntale al asistente
                        </button>
                    </div>

                @endif
                <p style="margin-top:8px">
                    O explora <a href="{{ route('marketplace.index') }}" style="color:var(--mp-primary-dark);font-weight:600">todo el marketplace</a>
                    @if(isset($officialRoots) && $officialRoots->count() > 0)
                        — categorías populares:
                        @foreach($officialRoots->take(4) as $root)
                            <a href="{{ route('marketplace.category_official', ['fullSlug' => $root->full_slug]) }}"
                               style="display:inline-block;margin:4px 4px 0 0;padding:4px 10px;background:#f3f4f6;border-radius:999px;font-size:12px;color:#374151;text-decoration:none">{{ $root->icon ?: '' }} {{ $root->name }}</a>
                        @endforeach
                    @endif
                </p>
            </div>
        @else
            {{-- El preload apunta SIEMPRE a la rejilla, tambien cuando el
                 carrusel de ofertas va por encima. Medido con Lighthouse el
                 2026-10-08: el elemento LCP es una tarjeta de la rejilla
                 (~48vw en movil), no una del carrusel (200 px fijos), porque
                 lo que cuenta es el tamano pintado y no el orden. Precargar
                 la del carrusel dejaba el LCP con 1,47 s de «Load Delay»:
                 adelantabamos una foto que no era la que se medía. --}}
            {{-- En el inicio con vitrina la rejilla queda muy por debajo del
                 primer pliegue: el LCP es la primera tarjeta del primer
                 carrusel y su preload lo pone partials/category-reels
                 (2026-11-19). Adelantar aqui fotos que nadie ve aun solo le
                 robaria ancho de banda a esa. --}}
            @if(!$isShowcaseHome)
                @include('marketplace.partials.listing-preload', [
                    'items'      => $listings,
                    'withSrcset' => true,
                ])
            @endif
            @php
                // Cuantas tarjetas se cargan sin diferir. Dos filas de movil
                // (2 columnas) y la primera de escritorio caben de sobra en 6;
                // el resto sigue siendo lazy. Lo lee partials/listing-card.
                $cardEagerCount = $isShowcaseHome ? 0 : 6;
            @endphp
            {{-- En el inicio con vitrina la rejilla queda muy abajo: con
                 content-visibility:auto (.mp-cv-grid) no se maqueta ni pinta
                 hasta acercarse (TBT y «Style & Layout», 2026-11-19). --}}
            <div class="mp-grid {{ $isShowcaseHome ? 'mp-cv-grid' : '' }}">
                @foreach($listings as $idx => $listing)
                    @php
                        // Badges del loop — solo en home en la primera página.
                        $showTopBadge  = $isHome && $idx === 0 && $listings->currentPage() === 1;
                        $showBestBadge = $isHome && $idx === 1 && $listings->currentPage() === 1;
                        $showNewBadge  = !$showTopBadge && !$showBestBadge
                                         && isset($listing->created_at)
                                         && \Carbon\Carbon::parse($listing->created_at)->gt(now()->subDays(14));
                    @endphp
                    @include('marketplace.partials.listing-card', [
                        'listing'       => $listing,
                        'showTopBadge'  => $showTopBadge,
                        'showBestBadge' => $showBestBadge,
                        'showNewBadge'  => $showNewBadge,
                    ])
                @endforeach
            </div>

            {{-- «Ver más productos» + paginador visible (antes scroll infinito). --}}
            @include('marketplace.partials.load-more', ['listings' => $listings, 'lmKeepUrl' => $isShowcaseHome])

            {{-- Fila de confianza bajo el grid (envíos / compra segura / soporte /
                 garantía). Partial reutilizable; replicar el @include en
                 category/tenant si se quiere también ahí. --}}
            @include('marketplace.partials.grid-trust-row')
        @endif
    </div>
</div>


{{-- «Tiendas destacadas» se quitó del final del inicio (fase 1 del rediseño:
     solo productos). Las tiendas siguen en /marketplace/tiendas, en el menú y el pie. --}}


{{-- Estilos de cards/grid/paginador del marketplace viven en
     marketplace.partials.listing-card-styles, incluido por el layout
     para que las 4 vistas (home, categoría oficial, categoría legacy,
     tienda) compartan exactamente el mismo CSS. --}}



{{-- Sticky bottom mobile: solo Carrito.
     El botn Filtrar y el dropdown Ordenar viven ahora en
     mp-mobile-topbar arriba, lo que evita redundancia y libera espacio
     visual. --}}
<div class="mp-mobile-actionbar" aria-hidden="true">
    <a href="{{ route('marketplace.cart') }}" class="mp-mab-btn mp-mab-btn--primary mp-mab-btn--full">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="9" cy="21" r="1"/><circle cx="20" cy="21" r="1"/><path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"/></svg>
        <span>Ver carrito</span>
        <span class="mp-mab-count" id="mpMabCount"></span>
        <span class="mp-mab-total" id="mpMabTotal"></span>
    </a>
</div>

{{-- El bottom sheet del detalle del producto ahora vive en
     marketplace.partials.product-sheet, incluido por layout.blade.php.
     Funciona en TODAS las vistas con cards sin duplicacin. --}}






@include('marketplace.partials.recommended', ['recommendedForYou' => $recommendedForYou ?? collect()])

{{-- 'deferred': la seccion sale vacia y la rellena el navegador. Lo que
     este visitante vio es suyo, y dentro del HTML haria la pagina distinta
     para cada uno — que es lo que impide cachearla. --}}
@include('marketplace.partials.recently-viewed', [
    'recentlyViewed' => $recentlyViewed ?? collect(),
    'deferred'       => true,
])
@include('marketplace.partials.personalization')

@endsection
