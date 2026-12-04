@extends('marketplace.layout')

@section('title', 'Mis cupones')
@section('robots', 'noindex, follow')

@section('content')
<div class="mp-cpn-wrap">
    <header class="mp-cpn-head">
        <a href="{{ route('marketplace.account') }}" class="mp-cpn-back">← Mi cuenta</a>
        <h1 class="mp-cpn-title">Mis cupones</h1>
    </header>

    @if($coupons->isEmpty())
        <div class="mp-cpn-empty">
            <p>Aun no tienes cupones asignados.</p>
            <p class="mp-cpn-empty-sub">Cuando una tienda o ebaemy te envie uno, aparecera aqui.</p>
        </div>
    @else
        <div class="mp-cpn-list">
            @foreach($coupons as $c)
                @php
                    $isUsed = !empty($c->used_at);
                    $isExpired = $c->expires_at && \Carbon\Carbon::parse($c->expires_at)->isPast()
                                  || ($c->valid_until && \Carbon\Carbon::parse($c->valid_until)->isPast());
                    $isActive = !$isUsed && !$isExpired;
                @endphp
                <article class="mp-cpn-card {{ $isUsed ? 'is-used' : ($isExpired ? 'is-expired' : '') }}">
                    <div class="mp-cpn-card__head">
                        <div>
                            <p class="mp-cpn-code">{{ $c->code }}</p>
                            <p class="mp-cpn-name">{{ $c->name }}</p>
                        </div>
                        <div class="mp-cpn-value">
                            @if($c->type === 'percent')
                                <strong>{{ rtrim(rtrim(number_format($c->value, 2), '0'), '.') }}%</strong>
                                <span>off</span>
                            @else
                                <strong>S/ {{ number_format($c->value, 0) }}</strong>
                                <span>fijo</span>
                            @endif
                        </div>
                    </div>
                    @if($c->description)
                        <p class="mp-cpn-desc">{{ $c->description }}</p>
                    @endif
                    <div class="mp-cpn-meta">
                        @if($c->min_subtotal)
                            <span>· Min S/ {{ number_format($c->min_subtotal, 2) }}</span>
                        @endif
                        @if($c->scope === 'tenant')
                            <span>· Solo una tienda</span>
                        @else
                            <span>· Cualquier tienda</span>
                        @endif
                        @if($c->valid_until)
                            <span>· Vence {{ \Carbon\Carbon::parse($c->valid_until)->isoFormat('D MMM YYYY') }}</span>
                        @endif
                    </div>
                    <div class="mp-cpn-status">
                        @if($isUsed)
                            <span class="mp-cpn-pill mp-cpn-pill--used">Usado</span>
                        @elseif($isExpired)
                            <span class="mp-cpn-pill mp-cpn-pill--expired">Expirado</span>
                        @else
                            <span class="mp-cpn-pill mp-cpn-pill--active">Disponible</span>
                        @endif
                    </div>
                </article>
            @endforeach
        </div>
    @endif
</div>


@endsection
