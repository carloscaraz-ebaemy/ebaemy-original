@extends('marketplace.layout')

@section('title', 'Mis favoritos — ebaemy Marketplace')
@section('description', 'Productos que guardaste para comprar después en ebaemy.')
@section('robots', 'noindex, follow')



@section('content')
<div class="mp-fav-page">
    <nav class="mp-breadcrumb" aria-label="breadcrumb">
        <a href="{{ route('marketplace.index') }}">Marketplace</a>
        <span class="sep">›</span>
        <span style="color:var(--mp-ink);font-weight:500">Mis favoritos</span>
    </nav>

    <div class="mp-fav-header">
        <h1>
            <svg width="26" height="26" viewBox="0 0 24 24" fill="#dc2626" stroke="#dc2626" stroke-width="1" aria-hidden="true">
                <path d="M20.84 4.61a5.5 5.5 0 0 0-7.78 0L12 5.67l-1.06-1.06a5.5 5.5 0 0 0-7.78 7.78l1.06 1.06L12 21.23l7.78-7.78 1.06-1.06a5.5 5.5 0 0 0 0-7.78z"/>
            </svg>
            Mis favoritos
        </h1>
        @if($listings->count() > 0)
            <span class="mp-fav-header__count">{{ $listings->count() }} producto{{ $listings->count() === 1 ? '' : 's' }} guardado{{ $listings->count() === 1 ? '' : 's' }}</span>
        @endif
    </div>

    {{-- Banner de bajadas de precio: si alguno de los favoritos esta mas
         barato que cuando lo agregaste, se lo señalamos. --}}
    @if(!empty($priceDropsCount) && $priceDropsCount > 0)
        <div class="mp-fav-pricedrop-banner">
            <span class="mp-fav-pricedrop-banner__icon">📉</span>
            <strong>{{ $priceDropsCount }} producto{{ $priceDropsCount === 1 ? '' : 's' }} de tus favoritos
                {{ $priceDropsCount === 1 ? 'bajó' : 'bajaron' }} de precio</strong>
            <span class="mp-fav-pricedrop-banner__text">— ¡es un buen momento para comprar!</span>
        </div>

    @endif

    @if($listings->count() === 0)
        <div class="mp-fav-empty">
            <span class="mp-fav-empty__icon">🤍</span>
            <h2>Aún no guardaste productos</h2>
            <p>Pulsa el corazón en cualquier producto del marketplace para guardarlo aquí y comprarlo más adelante.</p>
            <a href="{{ route('marketplace.index') }}" class="mp-fav-empty__cta">Explorar marketplace</a>
        </div>
    @else
        <div class="mp-grid">
            @foreach($listings as $listing)
                @include('marketplace.partials.listing-card', ['listing' => $listing])
            @endforeach
        </div>
    @endif
</div>
@endsection
