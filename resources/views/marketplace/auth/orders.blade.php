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
                    // Paquete del marketplace: estado real en la tienda, enlace al
                    // pedido (con token) y guía si ya salió.
                    $pk = ($subs ?? collect())->get($o->hostname_id . ':' . $o->order_id);
                    if ($pk) {
                        [$statusLabel, $cls] = $pk->buyerStatusLabel();
                        $statusClass = $cls === 'is-bad' ? 'is-cancelled' : ($cls === 'is-ok' ? 'is-completed' : 'is-confirmed');
                    }
                    $mpUrl = $pk && $pk->marketplaceOrder ? $pk->marketplaceOrder->publicUrl() : null;
                    $wa    = ($whatsapp ?? collect())->get($o->hostname_id);
                    $waTxt = 'Hola, soy ' . ($user->name ?? 'un comprador de ebaemy') . '. Te escribo por mi pedido '
                           . ($pk && $pk->marketplaceOrder ? $pk->marketplaceOrder->order_number : '#' . $o->order_id) . ' de ebaemy.com.';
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
                    <div class="mp-order-card__acts" style="display:flex;gap:8px;flex-wrap:wrap;padding:0 16px 14px">
                        @if($mpUrl)
                            <a class="mp-orders-cta" style="padding:8px 12px;font-size:13px" href="{{ $mpUrl }}">Ver pedido y cómo pagar</a>
                        @endif
                        @if($pk && $pk->tracking_url)
                            <a class="mp-orders-cta" style="padding:8px 12px;font-size:13px;background:#fff;color:inherit;border:1px solid #e5e7eb" href="{{ $pk->tracking_url }}" target="_blank" rel="noopener">📦 Seguir el envío</a>
                        @endif
                        @if($wa)
                            <a class="mp-orders-cta" style="padding:8px 12px;font-size:13px;background:#25d366;color:#fff" href="https://wa.me/{{ $wa }}?text={{ rawurlencode($waTxt) }}" target="_blank" rel="noopener">💬 Escribir a la tienda</a>
                        @endif
                        <a class="mp-orders-cta" style="padding:8px 12px;font-size:13px;background:#fff;color:inherit;border:1px solid #e5e7eb" href="{{ $pk && $pk->marketplaceOrder ? route('marketplace.order.claim', ['number' => $pk->marketplaceOrder->order_number]) : route('marketplace.shipping_returns') . '#garantia-7-dias' }}">Tuve un problema</a>
                    </div>
                </article>
            @endforeach
        </div>
    @endif
</div>


@endsection
