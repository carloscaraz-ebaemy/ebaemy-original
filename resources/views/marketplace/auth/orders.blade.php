@extends('marketplace.layout')

@section('title', 'Mis pedidos')
@section('robots', 'noindex, follow')

@section('content')
<div class="mp-orders-wrap">
    <header class="mp-orders-head">
        <a href="{{ route('marketplace.account') }}" class="mp-orders-back">← Mi cuenta</a>
        <h1 class="mp-orders-title">Mis pedidos</h1>
    </header>

    @if($orders->isEmpty())
        <div class="mp-orders-empty">
            <p>Aun no hay pedidos confirmados en tu cuenta.</p>
            <a href="{{ route('marketplace.index') }}" class="mp-orders-cta">Explorar productos</a>
        </div>
    @else
        <div class="mp-orders-list">
            @foreach($orders as $o)
                @php
                    $sub = $o->tenant_fqdn ? strtok($o->tenant_fqdn, '.') : null;
                    $statusLabel = match($o->status) {
                        'confirmed' => 'Confirmado',
                        'completed' => 'Entregado',
                        'cancelled' => 'Cancelado',
                        default      => ucfirst($o->status),
                    };
                    $statusClass = 'is-' . $o->status;
                @endphp
                <article class="mp-order-card">
                    <div class="mp-order-card__head">
                        <div>
                            <p class="mp-order-card__store">
                                @if($sub)
                                    <a href="{{ route('marketplace.tenant', ['subdomain' => $sub]) }}">{{ $sub }}</a>
                                @else
                                    Tienda
                                @endif
                            </p>
                            <p class="mp-order-card__id">Pedido #{{ $o->order_id }}</p>
                        </div>
                        <span class="mp-order-card__status {{ $statusClass }}">{{ $statusLabel }}</span>
                    </div>
                    <div class="mp-order-card__body">
                        <p class="mp-order-card__total">{{ $o->currency }} {{ number_format((float) $o->total, 2) }}</p>
                        <p class="mp-order-card__meta">
                            {{ $o->items_count }} producto{{ $o->items_count === 1 ? '' : 's' }} ·
                            @if($o->confirmed_at)
                                {{ \Carbon\Carbon::parse($o->confirmed_at)->isoFormat('D MMM YYYY') }}
                            @elseif($o->cancelled_at)
                                {{ \Carbon\Carbon::parse($o->cancelled_at)->isoFormat('D MMM YYYY') }}
                            @endif
                        </p>
                    </div>
                </article>
            @endforeach
        </div>
    @endif
</div>


@endsection
