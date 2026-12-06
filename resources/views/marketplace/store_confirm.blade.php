@extends('marketplace.layout')

@section('title', 'Pedido ' . $order->order_number . ' · confirmar')
@section('robots', 'noindex, nofollow')

@php
    $tienda  = explode('.', (string) ($client->hostname->fqdn ?? ''))[0];
    $panel   = 'https://' . ($client->hostname->fqdn ?? '') . '/orders';
    $total   = max(0, (float) $sub->subtotal - (float) ($sub->discount_amount ?? 0));
    $hace    = optional($sub->created_at)->diffForHumans();
    $tel     = preg_replace('/\D+/', '', (string) $order->customer_phone);
    if (strlen($tel) === 9) $tel = '51' . $tel;
    $estadoTxt = match ($estado) {
        null => 'No encontramos este pedido en tu tienda.',
        1    => null,
        2    => 'Ya lo confirmaste.',
        3    => 'Ya está en preparación.',
        4    => 'Ya salió.',
        5    => 'Está anulado.',
        6    => 'Ya se entregó.',
        default => 'Ya fue atendido.',
    };
@endphp

@section('content')
<div class="mp-ok" style="max-width:560px;margin:0 auto;padding:16px">
    <section class="mp-ok-card">
        <p style="margin:0 0 4px;font-size:12px;color:var(--mp-muted);text-transform:uppercase;letter-spacing:.05em">Pedido de ebaemy.com para <b>{{ $tienda }}</b></p>
        <h1 style="margin:0 0 4px;font-size:22px">{{ $order->order_number }}</h1>
        <p style="margin:0 0 14px;color:var(--mp-muted);font-size:13px">Llegó {{ $hace }}.</p>

        @if($done === 'confirmado')
            <div class="mp-ok-pay" style="border-color:#16a34a;background:#f0fdf4"><b>✅ Pedido confirmado.</b> El cliente ya recibió el aviso. Coordina el pago y el envío con él.</div>
        @elseif($done === 'anulado')
            <div class="mp-ok-pay" style="border-color:#dc2626;background:#fef2f2"><b>Pedido anulado.</b> El stock volvió a tu tienda y el cliente ya fue avisado.</div>
        @elseif($done)
            <div class="mp-ok-pay"><b>{{ $done }}</b></div>
        @endif

        <div style="margin:14px 0">
            @foreach($items as $item)
                <div class="mp-ok-item">
                    @if($item->image_url)<img src="{{ $item->image_url }}" alt="" loading="lazy" width="52" height="52">@endif
                    <div class="mp-ok-item__t">{{ $item->title }}{{ $item->variant_name ? ' · ' . $item->variant_name : '' }}<small>{{ $item->quantity }} {{ $item->quantity === 1 ? 'unidad' : 'unidades' }} · S/ {{ number_format($item->unit_price, 2) }} c/u</small></div>
                    <div class="mp-ok-item__p">S/ {{ number_format($item->total, 2) }}</div>
                </div>
            @endforeach
            @if(($sub->discount_amount ?? 0) > 0)
                <div class="mp-ok-row" style="color:#16a34a"><span>Cupón {{ $sub->coupon_code }}</span><span class="v">-S/ {{ number_format($sub->discount_amount, 2) }}</span></div>
            @endif
            <div class="mp-ok-row mp-ok-row--total"><span>El cliente paga</span><span class="v">S/ {{ number_format($total, 2) }}</span></div>
        </div>

        <div class="mp-ok-pay">
            <div class="mp-ok-pay__t">Cliente</div>
            <p style="margin:4px 0"><b>{{ $order->customer_name }}</b></p>
            <p style="margin:4px 0">📱 {{ $order->customer_phone }} @if($order->customer_email) · ✉️ {{ $order->customer_email }} @endif</p>
            @if($order->delivery_address)
                <p style="margin:4px 0">📍 {{ $order->delivery_address }}{{ $order->delivery_district ? ' — ' . $order->delivery_district : '' }}</p>
            @elseif($sub->agency_office_name)
                <p style="margin:4px 0">🏢 Recoge en {{ $sub->shipping_agency }} · {{ $sub->agency_office_name }}</p>
            @endif
            @if($order->delivery_notes)<p style="margin:4px 0;color:var(--mp-muted)">📝 {{ $order->delivery_notes }}</p>@endif
            <p class="mp-ok-pay__n">💳 El pago lo coordinas tú con el cliente; no pasa por ebaemy.</p>
        </div>

        @if($estado === 1 && !$done)
            <form method="POST" action="{{ route('marketplace.store.confirm.yes', ['sub' => $sub->id, 'token' => $token]) }}" style="margin-top:16px">
                @csrf
                <button type="submit" class="mp-ok-wa" style="width:100%;justify-content:center;background:#16a34a;color:#fff;border:0;font-size:16px;padding:14px">✅ Confirmar pedido</button>
            </form>
            <form method="POST" action="{{ route('marketplace.store.confirm.no', ['sub' => $sub->id, 'token' => $token]) }}" style="margin-top:10px" onsubmit="return confirm('¿Anular este pedido? El stock vuelve a tu tienda y el cliente recibe el aviso.')">
                @csrf
                <button type="submit" class="mp-ok-wa" style="width:100%;justify-content:center;background:#fff;color:#b91c1c;border:1px solid #fca5a5;font-size:15px;padding:12px">No tengo stock · anular</button>
            </form>
            <p style="margin:12px 0 0;font-size:12px;color:var(--mp-muted)">Si en 7 días no confirmas ni anulas, el pedido se anula solo y el stock vuelve.</p>
        @elseif($estadoTxt && !$done)
            <p style="margin-top:16px;font-weight:600">{{ $estadoTxt }}</p>
        @endif

        <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:16px">
            @if(strlen($tel) >= 11)
                <a class="mp-ok-wa" href="https://wa.me/{{ $tel }}?text={{ rawurlencode('Hola ' . $order->customer_name . ', soy de ' . $tienda . '. Recibimos tu pedido ' . $order->order_number . ' por ebaemy.com.') }}" target="_blank" rel="noopener">💬 Escribir al cliente</a>
            @endif
            <a class="mp-ok-wa" href="{{ $panel }}" style="background:#fff;color:var(--mp-ink,#111);border:1px solid #e5e7eb">Abrir mi panel</a>
        </div>
    </section>
</div>
@endsection
