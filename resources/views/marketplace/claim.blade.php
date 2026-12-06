@extends('marketplace.layout')

@section('title', 'Reportar un problema · ' . $order->order_number)
@section('robots', 'noindex, nofollow')

@section('content')
<div class="mp-ok" style="max-width:600px;margin:0 auto;padding:16px">
    <section class="mp-ok-card">
        <p style="margin:0 0 4px;font-size:12px;color:var(--mp-muted);text-transform:uppercase;letter-spacing:.05em">Pedido {{ $order->order_number }}</p>
        <h1 style="margin:0 0 10px;font-size:22px">¿Tuviste un problema con tu pedido?</h1>
        <p style="margin:0 0 14px;color:var(--mp-muted);font-size:14px">
            Cuéntanos qué pasó. Avisamos a la tienda y a ebaemy en el momento, y te responden por WhatsApp o correo.
            Tienes <b>7 días desde la entrega</b> para cambios por falla, daño o error, sin costo.
        </p>

        @if($done)
            <div class="mp-ok-pay" style="border-color:#16a34a;background:#f0fdf4"><b>✅ {{ $done }}</b></div>
            <p style="margin-top:14px"><a class="mp-ok-wa" href="{{ $order->publicUrl() }}" style="background:#fff;color:inherit;border:1px solid #e5e7eb">Volver a mi pedido</a></p>
        @else
            @if($errors->any())
                <div class="mp-ok-pay" style="border-color:#dc2626;background:#fef2f2">{{ $errors->first() }}</div>
            @endif
            <form method="POST" action="{{ route('marketplace.order.claim.store', ['number' => $order->order_number]) }}" style="display:grid;gap:12px;margin-top:10px">
                @csrf
                <input type="hidden" name="t" value="{{ $token }}">

                @if($packages->count() > 1)
                    <label style="display:grid;gap:4px;font-size:14px"><span>¿Con qué tienda?</span>
                        <select name="sub_id" required style="padding:10px;border:1px solid #e5e7eb;border-radius:8px">
                            @foreach($packages as $pk)
                                <option value="{{ $pk->id }}" @selected(old('sub_id') == $pk->id)>{{ explode('.', (string) $pk->tenant_fqdn)[0] }}</option>
                            @endforeach
                        </select>
                    </label>
                @endif

                <div style="display:grid;gap:6px;font-size:14px">
                    <span>¿Qué pasó?</span>
                    @foreach($types as $k => $label)
                        <label style="display:flex;gap:8px;align-items:flex-start;padding:10px;border:1px solid #e5e7eb;border-radius:8px">
                            <input type="radio" name="type" value="{{ $k }}" @checked(old('type', 'return') === $k) required>
                            <span>{{ $label }}</span>
                        </label>
                    @endforeach
                </div>

                <label style="display:grid;gap:4px;font-size:14px"><span>Cuéntanos con detalle</span>
                    <textarea name="description" rows="4" required minlength="10" maxlength="2000" placeholder="Qué producto, qué pasó y qué necesitas (cambio, devolución, respuesta)…" style="padding:10px;border:1px solid #e5e7eb;border-radius:8px">{{ old('description') }}</textarea>
                </label>

                <div style="display:grid;gap:8px;grid-template-columns:1fr 1fr">
                    <label style="display:grid;gap:4px;font-size:14px"><span>WhatsApp</span>
                        <input type="tel" name="phone" value="{{ old('phone', $order->customer_phone) }}" style="padding:10px;border:1px solid #e5e7eb;border-radius:8px">
                    </label>
                    <label style="display:grid;gap:4px;font-size:14px"><span>Correo (opcional)</span>
                        <input type="email" name="email" value="{{ old('email', $order->customer_email) }}" style="padding:10px;border:1px solid #e5e7eb;border-radius:8px">
                    </label>
                </div>

                <button type="submit" class="mp-ok-wa" style="justify-content:center;background:#0f8a82;color:#fff;border:0;font-size:16px;padding:14px">Enviar reporte</button>
                <p style="margin:0;font-size:12px;color:var(--mp-muted)">
                    Si prefieres el Libro de Reclamaciones oficial, está en la tienda online de cada vendedor. Garantía de ebaemy:
                    <a href="{{ route('marketplace.shipping_returns') }}#garantia-7-dias">cambios y devoluciones</a>.
                </p>
            </form>
        @endif
    </section>
</div>
@endsection
