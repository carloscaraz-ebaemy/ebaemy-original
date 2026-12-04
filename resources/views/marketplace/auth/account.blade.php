@extends('marketplace.layout')

@section('title', 'Mi cuenta')
@section('robots', 'noindex, follow')

@section('content')
<div class="mp-acc-wrap">
    <header class="mp-acc-head">
        <div>
            <h1 class="mp-acc-title">Hola, {{ $user->name }}</h1>
            <p class="mp-acc-email">{{ $user->email }}</p>
        </div>
        <form method="POST" action="{{ route('marketplace.auth.logout') }}" style="margin:0">
            @csrf
            <button type="submit" class="mp-acc-logout">Cerrar sesion</button>
        </form>
    </header>

    @if(session('mkt_login_ok'))
        <div class="mp-acc-note">{{ session('mkt_login_ok') }}</div>
    @endif

    {{-- Counters rapidos --}}
    <section class="mp-acc-stats">
        <div class="mp-acc-stat">
            <span class="mp-acc-stat__num">{{ $favCount }}</span>
            <span class="mp-acc-stat__lbl">Favoritos</span>
        </div>
        <div class="mp-acc-stat">
            <span class="mp-acc-stat__num">{{ $ordersCount }}</span>
            <span class="mp-acc-stat__lbl">Pedidos</span>
        </div>
        <div class="mp-acc-stat">
            <span class="mp-acc-stat__num">{{ count($interests) }}</span>
            <span class="mp-acc-stat__lbl">Categorias seguidas</span>
        </div>
    </section>

    {{-- Sigue donde lo dejaste --}}
    @if($recentViews->count() > 0)
        <section class="mp-acc-section">
            <h2 class="mp-acc-h2">Sigue donde lo dejaste</h2>
            <div class="mp-acc-recent">
                @foreach($recentViews as $rv)
                    @php
                        $effPrice = $rv->mp_price ?: $rv->price;
                    @endphp
                    <a href="{{ route('marketplace.item', $rv->slug) }}" class="mp-acc-recent__card">
                        @if($rv->image_url)
                            <img src="{{ $rv->image_url }}" alt="{{ $rv->title }}" loading="lazy">
                        @else
                            <div class="mp-acc-recent__noimg">—</div>
                        @endif
                        <div class="mp-acc-recent__body">
                            <p class="mp-acc-recent__title">{{ \Illuminate\Support\Str::limit($rv->title, 48) }}</p>
                            @if($effPrice > 0)
                                <p class="mp-acc-recent__price">S/ {{ number_format($effPrice, 2) }}</p>
                            @endif
                        </div>
                    </a>
                @endforeach
            </div>
        </section>
    @endif

    {{-- Categorias seguidas (solo si el job ya corrio al menos una vez) --}}
    @if($interests->count() > 0)
        <section class="mp-acc-section">
            <h2 class="mp-acc-h2">Tus categorias</h2>
            <div class="mp-acc-cats">
                @foreach($interests as $i)
                    <a href="{{ $i->full_slug ? route('marketplace.category_official', ['fullSlug' => $i->full_slug]) : route('marketplace.index') }}"
                       class="mp-acc-cat-chip">
                        {{ $i->name ?: 'Categoria' }}
                    </a>
                @endforeach
            </div>
        </section>
    @endif

    {{-- Accesos --}}
    <section class="mp-acc-grid">
        <a href="{{ route('marketplace.favorites') }}" class="mp-acc-tile">
            <h3>Favoritos</h3>
            <p>{{ $favCount }} producto{{ $favCount === 1 ? '' : 's' }} guardado{{ $favCount === 1 ? '' : 's' }}.</p>
        </a>
        <a href="{{ route('marketplace.cart') }}" class="mp-acc-tile">
            <h3>Mi carrito</h3>
            <p>Lo que estas por comprar ahora mismo.</p>
        </a>
        <a href="{{ route('marketplace.account.orders') }}" class="mp-acc-tile">
            <h3>Mis pedidos</h3>
            <p>{{ $ordersCount === 0 ? 'Aun no tienes compras confirmadas.' : $ordersCount . ' pedido' . ($ordersCount === 1 ? '' : 's') . ' realizados.' }}</p>
        </a>
        <a href="{{ route('marketplace.account.coupons') }}" class="mp-acc-tile">
            <h3>Mis cupones</h3>
            <p>Codigos de descuento asignados a tu cuenta.</p>
        </a>
        <a href="{{ route('marketplace.account.settings') }}" class="mp-acc-tile">
            <h3>Ajustes</h3>
            <p>Perfil, contraseña y preferencias de notificaciones.</p>
        </a>
    </section>
</div>


@endsection
