@extends('marketplace.layout')

@section('title', 'Pedido ' . $order->order_number . ' confirmado — Marketplace ebaemy')
@section('description', 'Tu pedido fue recibido. Cada tienda te contactará para coordinar entrega.')
@section('canonical', route('marketplace.order.confirmation', ['number' => $order->order_number]))
@section('robots', 'noindex, nofollow')
@push('styles')
<link rel="stylesheet" href="{{ asset_v('css/mp-checkout.css') }}">
@endpush

@php
    $isPaid    = $order->payment_status === 'paid';
    $isUnpaid  = $order->payment_status === 'unpaid';
    $usingMP   = $order->payment_provider === 'mercadopago';
    $multi     = $packages->count() > 1;
    $firstName = \Illuminate\Support\Str::of((string) $order->customer_name)->trim()->explode(' ')->first();
    $firstName = $firstName ? mb_convert_case(mb_strtolower($firstName), MB_CASE_TITLE) : null;
    // Envio estimado: solo lo que tiene precio; lo demas se dice «por confirmar».
    $shipKnown   = $packages->sum(fn ($p) => (float) ($p->ship['amount'] ?? 0));
    $shipPending = $packages->contains(fn ($p) => !$p->ship || !empty($p->ship['pending']));
    $place = collect([$order->delivery_district, $order->delivery_province])->filter()->map(fn ($t) => mb_convert_case(mb_strtolower($t), MB_CASE_TITLE))->unique()->implode(', ');
    $statusText = [
        'pending'    => ['Avisando a la tienda…', 'is-wait'],
        'dispatched' => ['La tienda ya tiene tu pedido', 'is-ok'],
        'delivered'  => ['Entregado', 'is-ok'],
        'failed'     => ['No pudimos avisar a la tienda todavía; lo reintentamos en minutos', 'is-wait'],
        'cancelled'  => ['Cancelado por la tienda', 'is-bad'],
    ];
    // El estado REAL del pedido manda sobre el mensaje de éxito: antes un
    // pedido cancelado o que no llegó a ninguna tienda decía «¡Listo!».
    $orderCancelled = $order->status === 'cancelled';
    $orderPartial   = in_array($order->status, ['partially_cancelled', 'partially_confirmed', 'pending'], true);
    $allDelivered   = $packages->isNotEmpty() && $packages->every(fn ($p) => $p->status === 'delivered');
    $flash = session('mp_message');
@endphp



@section('content')
<div class="mp-ok">

    @if($flash)
        <div class="mp-ok-card" role="status" style="margin-bottom:12px;border-color:#fcd34d;background:#fffbeb">{{ $flash }}</div>
    @endif

    <section class="mp-ok-hero {{ ($isUnpaid && $usingMP) || $orderPartial ? 'is-wait' : '' }} {{ $orderCancelled ? 'is-bad' : '' }}">
        <div class="mp-ok-hero__icon" aria-hidden="true">{{ $orderCancelled ? '✕' : (($isUnpaid && $usingMP) || $orderPartial ? '⏳' : '✓') }}</div>
        <div>
            @if($orderCancelled)
                <h1>Tu pedido fue cancelado</h1>
                <p>{{ $multi ? 'Ninguna de las tiendas pudo tomar tu pedido' : 'La tienda no pudo tomar tu pedido' }}. No se te cobró nada. Si quieres, vuelve a intentarlo o escríbenos.</p>
            @elseif($allDelivered)
                <h1>¡Pedido entregado{{ $firstName ? ', ' . $firstName : '' }}!</h1>
                <p>{{ $multi ? 'Todas las tiendas marcaron tu pedido como entregado' : 'La tienda marcó tu pedido como entregado' }}. Si algo llegó mal, tienes 7 días para pedir cambio o devolución.</p>
            @elseif($orderPartial && !$usingMP)
                <h1>Recibimos tu pedido{{ $firstName ? ', ' . $firstName : '' }}</h1>
                <p>Estamos avisando a {{ $multi ? 'las tiendas' : 'la tienda' }}. Abajo ves el estado de cada paquete; si alguno no llega a la tienda en unos minutos, lo reintentamos solos.</p>
            @elseif($isPaid)
                <h1>¡Pago confirmado{{ $firstName ? ', ' . $firstName : '' }}!</h1>
                <p>Recibimos tu pago. {{ $multi ? 'Cada tienda ya fue avisada' : 'La tienda ya fue avisada' }} y te escribirá para coordinar la entrega.</p>
            @elseif($isUnpaid && $usingMP)
                <h1>Falta completar el pago</h1>
                <p>Si cerraste la ventana antes de tiempo, puedes retomarlo aquí. Avisaremos a {{ $multi ? 'las tiendas' : 'la tienda' }} cuando Mercado Pago lo confirme.</p>
                <a class="mp-ok-pay" href="{{ route('marketplace.payment.retry', ['number' => $order->order_number]) }}">💳 Pagar ahora con Mercado Pago</a>
            @else
                <h1>¡Listo{{ $firstName ? ', ' . $firstName : '' }}! Recibimos tu pedido</h1>
                <p>
                    @if($multi)Llega en <b>{{ $packages->count() }} paquetes</b>: cada tienda te escribirá por WhatsApp para coordinar el pago y la entrega.
                    @else La tienda te escribirá por WhatsApp para coordinar el pago y la entrega.
                    @endif
                </p>
            @endif
            <div class="mp-ok-num">
                Nº de pedido <b id="mpOrderNum">{{ $order->order_number }}</b>
                <button type="button" onclick="(function(b){var t=document.getElementById('mpOrderNum').textContent;(navigator.clipboard?navigator.clipboard.writeText(t):Promise.reject()).then(function(){b.textContent='Copiado ✓';setTimeout(function(){b.textContent='Copiar'},1500)}).catch(function(){})})(this)">Copiar</button>
            </div>
            {{-- El enlace con token vuelve a esta pagina desde cualquier celular,
                 sin cuenta y sin la sesion de este navegador. --}}
            <p class="mp-ok-sub" style="margin-top:8px;font-size:13px">
                Guarda este enlace para volver a tu pedido:
                <a id="mpOrderLink" href="{{ $order->publicUrl() }}" style="word-break:break-all">{{ $order->publicUrl() }}</a>
                <button type="button" onclick="(function(b){var t=document.getElementById('mpOrderLink').href;(navigator.clipboard?navigator.clipboard.writeText(t):Promise.reject()).then(function(){b.textContent='Copiado ✓';setTimeout(function(){b.textContent='Copiar enlace'},1500)}).catch(function(){})})(this)">Copiar enlace</button>
            </p>
        </div>
    </section>

    <div class="mp-ok-grid">
        <div>
            @unless(($isUnpaid && $usingMP) || $orderCancelled || $allDelivered)
                <section class="mp-ok-card">
                    <h2>Qué pasa ahora</h2>
                    <ol class="mp-ok-steps">
                        <li><b>{{ $multi ? 'Cada tienda te escribe' : 'La tienda te escribe' }}</b> al {{ $order->customer_phone }} para confirmar tu pedido{{ $multi ? '' : '' }}.</li>
                        <li><b>Coordinas el pago</b> {{ $isPaid ? '— ya está pagado' : 'con Yape, Plin, transferencia o contraentrega, según acepte' }}{{ $multi && !$isPaid ? ' cada una' : '' }}.</li>
                        <li><b>Recibes tu {{ $multi ? 'paquete' : 'pedido' }}</b> y tu boleta o factura{{ $multi ? ' de cada tienda' : '' }}.</li>
                    </ol>
                </section>
            @endunless

            <section class="mp-ok-card">
                <h2>{{ $multi ? 'Tus ' . $packages->count() . ' paquetes' : 'Tu pedido' }}</h2>
                @foreach($packages as $pk)
                    @php
                        [$stLabel, $stClass] = $pk->label ?? ($statusText[$pk->status] ?? ['Avisando a la tienda…', 'is-wait']);
                        $ship = $pk->ship;
                        $waText = 'Hola ' . $pk->name . ', hice el pedido ' . $order->order_number . ' en ebaemy'
                                . ($order->customer_name ? ' a nombre de ' . $order->customer_name : '') . '.';
                    @endphp
                    <article class="mp-ok-pk">
                        <header class="mp-ok-pk__head">
                            @if($pk->logo)
                                <img class="mp-ok-pk__logo" src="{{ $pk->logo }}" alt="" width="34" height="34">
                            @else
                                <span class="mp-ok-pk__logo mp-ok-pk__logo--txt" aria-hidden="true">{{ mb_strtoupper(mb_substr($pk->name, 0, 1)) }}</span>
                            @endif
                            <div class="mp-ok-pk__who">
                                @if($multi)<div class="mp-ok-pk__tag">Paquete {{ $loop->iteration }}</div>@endif
                                <div class="mp-ok-pk__name">Lo envía @if($pk->store)<a href="{{ $pk->store }}">{{ $pk->name }}</a>@else{{ $pk->name }}@endif</div>
                            </div>
                            <span class="mp-ok-st {{ $stClass }}">{{ $stLabel }}</span>
                        </header>
                        <div class="mp-ok-pk__body">
                            @foreach($pk->items as $item)
                                <div class="mp-ok-item">
                                    @if($item->image_url)<img src="{{ $item->image_url }}" alt="" loading="lazy" width="52" height="52">@endif
                                    <div class="mp-ok-item__t">{{ $item->title }}{{ $item->variant_name ? ' · ' . $item->variant_name : '' }}<small>{{ $item->quantity }} {{ $item->quantity === 1 ? 'unidad' : 'unidades' }} · S/ {{ number_format($item->unit_price, 2) }} c/u</small></div>
                                    <div class="mp-ok-item__p">S/ {{ number_format($item->total, 2) }}</div>
                                </div>
                            @endforeach
                            @if($pk->discount > 0)
                                <div class="mp-ok-row" style="color:#16a34a"><span>Cupón {{ $pk->coupon }}</span><span class="v">-S/ {{ number_format($pk->discount, 2) }}</span></div>
                            @endif
                            <div class="mp-ok-row">
                                <span>🚚 Envío{{ $place ? ' a ' . $place : '' }}</span>
                                <span class="v {{ $ship && $ship['free'] ? 'is-free' : '' }} {{ !$ship || $ship['pending'] ? 'is-pending' : '' }}">{{ $ship['text'] ?? 'Te lo confirma la tienda' }}</span>
                            </div>
                            <div class="mp-ok-row mp-ok-row--total"><span>Productos de este paquete</span><span class="v">S/ {{ number_format($pk->total, 2) }}</span></div>
                            @if(!$isPaid && $pk->status !== 'cancelled')
                                <div class="mp-ok-pay">
                                    <div class="mp-ok-pay__t">Cómo pagar a {{ $pk->name }}</div>
                                    @if(!empty($pk->pay))
                                        <ul class="mp-ok-pay__list">
                                            @foreach($pk->pay as $m)
                                                <li><b>{{ $m['method'] }}</b> <span>{{ $m['detail'] }}</span></li>
                                            @endforeach
                                        </ul>
                                        @if($pk->pay_notes)<p class="mp-ok-pay__n">{{ $pk->pay_notes }}</p>@endif
                                        <p class="mp-ok-pay__n">Paga cuando la tienda confirme tu pedido y el envío. Guarda la constancia.</p>
                                    @else
                                        <p class="mp-ok-pay__n">La tienda te indicará cómo pagar cuando te escriba (Yape, Plin, transferencia o contra entrega).</p>
                                    @endif
                                </div>
                            @endif
                            @if(!empty($pk->tracking))
                                <a class="mp-ok-wa" href="{{ $pk->tracking }}" target="_blank" rel="noopener" style="background:#fff;color:var(--mp-ink,#111);border:1px solid #e5e7eb">📦 Seguir el envío</a>
                            @endif
                            @if($pk->whatsapp)
                                <a class="mp-ok-wa" href="https://wa.me/{{ $pk->whatsapp }}?text={{ rawurlencode($waText) }}" target="_blank" rel="noopener">💬 Escribir a {{ $pk->name }}</a>
                            @endif
                        </div>
                    </article>
                @endforeach
            </section>
        </div>

        <aside>
            <section class="mp-ok-card mp-ok-sum">
                <h2>Resumen</h2>
                <p style="margin:0 0 10px;font-size:13px"><a href="{{ route('marketplace.order.claim', ['number' => $order->order_number, 't' => $order->session_token]) }}">¿Tuviste un problema con este pedido? Repórtalo aquí</a></p>
                <div class="mp-ok-row"><span>Productos ({{ $order->items_count }})</span><span class="v">S/ {{ number_format($order->subtotal ?: $order->total, 2) }}</span></div>
                @if(($order->discount_total ?? 0) > 0)
                    <div class="mp-ok-row" style="color:#16a34a"><span>Descuentos</span><span class="v">-S/ {{ number_format($order->discount_total, 2) }}</span></div>
                @endif
                <div class="mp-ok-row">
                    <span>Envío</span>
                    <span class="v {{ $shipPending ? 'is-pending' : ($shipKnown == 0 ? 'is-free' : '') }}">
                        @if($shipKnown > 0)S/ {{ number_format($shipKnown, 2) }}{{ $shipPending ? ' + por confirmar' : '' }}@else{{ $shipPending ? 'Por confirmar' : 'Gratis' }}@endif
                    </span>
                </div>
                <div class="mp-ok-big"><span>Total estimado</span><b>S/ {{ number_format((float) $order->total + $shipKnown, 2) }}</b></div>
                <p class="mp-ok-note">{{ $isPaid ? 'Los productos ya están pagados.' : 'Pagas a ' . ($multi ? 'cada tienda' : 'la tienda') . ' cuando te escriba.' }}{{ $shipPending ? ' El envío pendiente te lo confirma la tienda.' : '' }}</p>
            </section>

            <section class="mp-ok-card">
                <h2>Entrega</h2>
                <dl class="mp-ok-dl">
                    <dt>Recibe</dt><dd>{{ $order->customer_name }}</dd>
                    <dt>WhatsApp</dt><dd>{{ $order->customer_phone }}</dd>
                    <dt>Dirección</dt><dd>{{ $order->delivery_address }}{{ $place ? ' — ' . $place : '' }}</dd>
                    @if($order->delivery_notes)<dt>Referencia</dt><dd>{{ $order->delivery_notes }}</dd>@endif
                </dl>
            </section>

            <div class="mp-ok-actions">
                <a href="{{ route('marketplace.index') }}" class="mp-ok-btn mp-ok-btn--primary">Seguir comprando</a>
                @auth('marketplace')
                    <a href="{{ route('marketplace.account.orders') }}" class="mp-ok-btn mp-ok-btn--ghost">Ver mis pedidos</a>
                @endauth
                <a href="{{ route('marketplace.shipping_returns') }}#garantia-7-dias" class="mp-ok-btn mp-ok-btn--ghost">Garantía de 7 días</a>
            </div>
        </aside>
    </div>
</div>

{{-- Purchase del navegador. Lleva el mismo event_id que el envio server-side
     (sembrado con el numero de pedido), para que Meta y TikTok deduplican en
     vez de contar la venta dos veces. Si el comprador recarga esta pagina, el
     event_id es identico y la plataforma lo descarta — que es lo correcto. --}}
@isset($adsPurchasePayload)
<script>
if (window.mpTrack) window.mpTrack({!! json_encode($adsPurchasePayload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!});
</script>
@endisset

@endsection
