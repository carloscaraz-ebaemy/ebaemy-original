@extends('marketplace.layout')

@php
    // Directorio de tiendas (MarketplaceController@stores). Responde a la
    // busqueda «ebaemy tiendas», que antes no tenia ninguna pagina propia.
    $storesUrl    = route('marketplace.stores');
    $totalProducts = $stores->sum('products');

    $bc = [
        '@context' => 'https://schema.org',
        '@type'    => 'BreadcrumbList',
        'itemListElement' => [
            ['@type' => 'ListItem', 'position' => 1, 'name' => 'Marketplace', 'item' => route('marketplace.index')],
            ['@type' => 'ListItem', 'position' => 2, 'name' => 'Tiendas'],
        ],
    ];
    $itemList = [
        '@context'        => 'https://schema.org',
        '@type'           => 'ItemList',
        'name'            => 'Tiendas de ebaemy',
        'url'             => $storesUrl,
        'numberOfItems'   => $stores->count(),
        'itemListElement' => $stores->values()->map(fn ($s, $i) => [
            '@type'    => 'ListItem',
            'position' => $i + 1,
            'item'     => array_filter([
                '@type' => 'Store',
                'name'  => $s->name,
                'url'   => route('marketplace.tenant', $s->subdomain),
                'image' => $s->logo ?: ($s->photos[0]['src'] ?? null),
                'address' => ['@type' => 'PostalAddress', 'addressCountry' => 'PE'],
            ]),
        ])->all(),
    ];
    $metaDesc = 'Conoce las ' . $stores->count() . ' tiendas peruanas que venden en ebaemy: ' . $totalProducts
              . ' productos de empresas con RUC validado, boleta o factura y envíos a todo el Perú.';
@endphp

@section('title', 'Tiendas de ebaemy — tiendas peruanas verificadas | Marketplace ebaemy')
@section('description', $metaDesc)
@section('keywords', 'ebaemy tiendas, tiendas ebaemy, tiendas online peru, tiendas verificadas, marketplace peru, ebaemy')
@section('og_title', 'Tiendas de ebaemy')
@section('og_description', $metaDesc)
@section('canonical', $storesUrl)

@push('styles')
<script type="application/ld+json">
{!! json_encode($bc, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}
</script>
<script type="application/ld+json">
{!! json_encode($itemList, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}
</script>

@endpush

@section('content')

<nav class="mp-breadcrumb" aria-label="breadcrumb">
    <a href="{{ route('marketplace.index') }}">Marketplace</a>
    <span class="sep">›</span>
    <span style="color:var(--mp-ink);font-weight:500">Tiendas</span>
</nav>

<header class="mp-stores-head">
    <h1>Tiendas de ebaemy</h1>
    <p>Empresas peruanas que venden en ebaemy. Todas tienen RUC validado ante SUNAT y te entregan boleta o factura. Entra a cada tienda para ver todos sus productos.</p>
    <div class="mp-stores-stats">
        <span class="mp-stores-stat">🏪 <b>{{ $stores->count() }}</b> {{ $stores->count() === 1 ? 'tienda' : 'tiendas' }}</span>
        <span class="mp-stores-stat">🛍️ <b>{{ number_format($totalProducts) }}</b> productos</span>
        <span class="mp-stores-stat">🚚 Envíos a todo el Perú</span>
        <span class="mp-stores-stat">↩️ <a href="{{ route('marketplace.shipping_returns') }}#garantia-7-dias">Garantía de 7 días</a></span>
    </div>
</header>

@if($stores->isEmpty())
    <div class="mp-stores-empty">Pronto verás aquí las tiendas que venden en ebaemy.</div>
@else
    <div class="mp-stores-grid">
        @foreach($stores as $s)
            <a class="mp-store" href="{{ route('marketplace.tenant', $s->subdomain) }}">
                @if(count($s->photos))
                    <div class="mp-store__photos" aria-hidden="true">
                        @foreach($s->photos as $ph)
                            <img src="{{ $ph['src'] }}" alt="" loading="{{ $loop->parent->index < 2 ? 'eager' : 'lazy' }}" width="120" height="120">
                        @endforeach
                        @for($i = count($s->photos); $i < 4; $i++)<span></span>@endfor
                    </div>
                @endif
                <div class="mp-store__body">
                    <div class="mp-store__who">
                        @if($s->logo)
                            <img class="mp-store__logo" src="{{ $s->logo }}" alt="Logo de {{ $s->name }}" loading="lazy" width="48" height="48">
                        @else
                            <span class="mp-store__logo mp-store__logo--txt" aria-hidden="true">{{ mb_strtoupper(mb_substr($s->name, 0, 1)) }}</span>
                        @endif
                        <div style="min-width:0">
                            <h2 class="mp-store__name">{{ $s->name }}</h2>
                            <div class="mp-store__meta">
                                <span>{{ $s->products }} {{ $s->products === 1 ? 'producto' : 'productos' }}</span>
                                @if($s->verified)<span class="mp-store__ok">✓ RUC verificado</span>@endif
                            </div>
                        </div>
                    </div>
                    @if(count($s->categories))
                        <div class="mp-store__cats">
                            @foreach($s->categories as $c)
                                <span class="mp-store__cat">{{ $c['name'] }}</span>
                            @endforeach
                        </div>
                    @endif
                    <span class="mp-store__go">Ver tienda →</span>
                </div>
            </a>
        @endforeach
    </div>
@endif

<section class="mp-stores-sell">
    <div>
        <h2>¿Tienes una tienda?</h2>
        <p>Publica tus productos en ebaemy gratis y llega a compradores de todo el Perú.</p>
    </div>
    <a href="{{ route('seller.register') }}">Vender en ebaemy</a>
</section>

@endsection
