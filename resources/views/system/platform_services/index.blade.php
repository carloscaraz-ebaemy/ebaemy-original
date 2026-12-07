@extends('system.layouts.app')

{{--
    Servicios y costos (SuperAdmin). Sin JavaScript a propósito: el layout monta
    Vue sobre #main-wrapper y borra los listeners de la página; los formularios
    y <details> nativos funcionan igual. `v-pre` evita que Vue interprete
    llaves {{ }} que alguien escriba en las notas.
--}}

@php
    $money = fn ($n, $cur) => ($cur === 'PEN' ? 'S/ ' : 'US$ ') . number_format((float) $n, 2);
    $sumLine = function (array $byCur) use ($money) {
        if (!$byCur) return '—';
        ksort($byCur);
        return implode(' + ', array_map(fn ($cur) => $money($byCur[$cur], $cur), array_keys($byCur)));
    };
    $porCategoria = collect($services)->groupBy('category');
    $activos = collect($services)->whereIn('status', ['activo', 'configurado'])->count();
    $sinCosto = collect($services)->filter(fn ($s) => in_array($s['billing'], ['mensual', 'anual']) && !$s['cost'] && $s['status'] !== 'sin_configurar')->count();
    $billingSuffix = ['mensual' => '/ mes', 'anual' => '/ año', 'por_uso' => '/ mes aprox.', 'campanas' => '/ mes', 'ingreso' => '/ mes', 'gratis' => ''];
@endphp

@section('content')
<div class="ps-page" v-pre>

    <header class="ps-head">
        <div>
            <h1 class="ps-title">Servicios y costos</h1>
            <p class="ps-sub">Lo que la plataforma usa de terceros: si está activo, cuánto consume y cuánto se paga al mes. El estado se detecta solo; el costo lo anotas tú una vez.</p>
        </div>
    </header>

    @if(session('ps_message'))
        <div class="ps-alert ps-alert--ok" role="status">{{ session('ps_message') }}</div>
    @endif
    @if($errors->any())
        <div class="ps-alert ps-alert--err" role="alert">
            <strong>No se guardó:</strong>
            <ul>@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul>
        </div>
    @endif
    @unless($ready)
        <div class="ps-alert ps-alert--warn">Falta aplicar la migración <code>platform_services</code>: el estado se ve, pero los costos aún no se pueden guardar.</div>
    @endunless

    {{-- ═════════ Totales ═════════ --}}
    <section class="ps-stats">
        <div class="ps-stat">
            <span class="ps-stat__k">Costo fijo al mes</span>
            <span class="ps-stat__v">{{ $sumLine($totals['fixed']) }}</span>
            <span class="ps-stat__h">Suscripciones mensuales + anuales ÷ 12</span>
        </div>
        <div class="ps-stat">
            <span class="ps-stat__k">Variable estimado del mes</span>
            <span class="ps-stat__v">{{ $sumLine($totals['variable']) }}</span>
            <span class="ps-stat__h">Por uso y campañas (Claude se mide solo)</span>
        </div>
        <div class="ps-stat">
            <span class="ps-stat__k">Servicios en uso</span>
            <span class="ps-stat__v">{{ $activos }} de {{ count($services) }}</span>
            <span class="ps-stat__h">{{ $sinCosto ? $sinCosto . ' con cobro fijo sin costo anotado' : 'Todos los fijos tienen costo anotado' }}</span>
        </div>
        @if($totals['income'])
            <div class="ps-stat">
                <span class="ps-stat__k">Ingresos anotados</span>
                <span class="ps-stat__v ps-pos">{{ $sumLine($totals['income']) }}</span>
                <span class="ps-stat__h">AdSense y otros</span>
            </div>
        @endif
    </section>

    {{-- ═════════ Servicios por categoría ═════════ --}}
    @foreach(\App\Services\System\PlatformServices::CATEGORIES as $catKey => $catLabel)
        @php $items = $porCategoria->get($catKey, collect()); @endphp
        @continue($items->isEmpty())
        <section class="ps-cat">
            <h2 class="ps-cat__title">{{ $catLabel }}</h2>
            <div class="ps-grid">
                @foreach($items as $s)
                    @php $anchor = $s['key'] ? 'svc-' . $s['key'] : 'svc-c' . $s['id']; @endphp
                    <article class="ps-card ps-card--{{ $s['status'] }}" id="{{ $anchor }}">
                        <div class="ps-card__top">
                            <div class="ps-card__name">
                                <h3>{{ $s['name'] }}</h3>
                                @if($s['provider'])<span class="ps-muted">{{ $s['provider'] }}</span>@endif
                            </div>
                            <span class="ps-pill ps-pill--{{ $s['status'] }}">{{ $s['status_label'] }}</span>
                        </div>

                        @if($s['purpose'])<p class="ps-purpose">{{ $s['purpose'] }}</p>@endif

                        @if($s['metrics'])
                            <dl class="ps-kv">
                                @foreach($s['metrics'] as [$k, $val])
                                    <dt>{{ $k }}</dt><dd>{{ $val }}</dd>
                                @endforeach
                            </dl>
                        @endif

                        <div class="ps-cost">
                            <span class="ps-chip">{{ \App\Services\System\PlatformServices::BILLING[$s['billing']] ?? $s['billing'] }}</span>
                            @if($s['billing'] === 'gratis')
                                <span class="ps-cost__amt ps-muted">Sin costo</span>
                            @elseif($s['status'] === 'sin_configurar' && !$s['cost'])
                                <span class="ps-cost__amt ps-muted">No se usa</span>
                            @elseif($s['cost'])
                                <span class="ps-cost__amt {{ $s['billing'] === 'ingreso' ? 'ps-pos' : '' }}">{{ $money($s['cost'], $s['currency']) }} <small>{{ $billingSuffix[$s['billing']] ?? '' }}</small></span>
                                @if($s['cost_is_default'])<span class="ps-muted ps-small">precio de lista</span>@endif
                            @elseif($s['estimate'] !== null)
                                <span class="ps-cost__amt">{{ $money($s['estimate'], 'USD') }} <small>estimado este mes</small></span>
                            @else
                                <span class="ps-cost__amt ps-warn">Sin costo anotado</span>
                            @endif
                            @if($s['renewal_day'])<span class="ps-muted ps-small">· cobra el día {{ $s['renewal_day'] }}</span>@endif
                        </div>
                        @if($s['notes'])<p class="ps-notes">{{ $s['notes'] }}</p>@endif

                        <div class="ps-actions">
                            @if($ready)
                                <details class="ps-edit">
                                    <summary class="ps-btn ps-btn--ghost">Editar costo</summary>
                                    <form method="POST" action="{{ $s['custom'] ? route('system.platform_services.custom') : route('system.platform_services.update', $s['key']) }}" class="ps-form">
                                        @csrf @method('PUT')
                                        @if($s['custom'])
                                            <input type="hidden" name="id" value="{{ $s['id'] }}">
                                            <div class="ps-f ps-f--full"><label>Nombre</label><input name="name" class="form-control" value="{{ $s['name'] }}" required maxlength="120"></div>
                                            <div class="ps-f"><label>Proveedor</label><input name="provider" class="form-control" value="{{ $s['provider'] }}" maxlength="120"></div>
                                            <div class="ps-f"><label>Categoría</label>
                                                <select name="category" class="form-control">
                                                    @foreach(\App\Services\System\PlatformServices::CATEGORIES as $ck => $cl)<option value="{{ $ck }}" @selected($s['category'] === $ck)>{{ $cl }}</option>@endforeach
                                                </select>
                                            </div>
                                            <div class="ps-f ps-f--full"><label>Para qué se usa</label><input name="purpose" class="form-control" value="{{ $s['purpose'] }}" maxlength="300"></div>
                                        @endif
                                        <div class="ps-f"><label>Tipo de cobro</label>
                                            <select name="billing" class="form-control">
                                                @foreach(\App\Services\System\PlatformServices::BILLING as $bk => $bl)<option value="{{ $bk }}" @selected($s['billing'] === $bk)>{{ $bl }}</option>@endforeach
                                            </select>
                                        </div>
                                        <div class="ps-f ps-f--money"><label>Costo</label>
                                            <div class="ps-money">
                                                <select name="currency" class="form-control" aria-label="Moneda">
                                                    <option value="USD" @selected($s['currency'] === 'USD')>US$</option>
                                                    <option value="PEN" @selected($s['currency'] === 'PEN')>S/</option>
                                                </select>
                                                <input name="cost_amount" class="form-control" inputmode="decimal" value="{{ $s['cost'] !== null ? rtrim(rtrim(number_format($s['cost'], 2, '.', ''), '0'), '.') : '' }}" placeholder="0.00">
                                            </div>
                                        </div>
                                        <div class="ps-f"><label>Día de cobro</label><input name="renewal_day" type="number" min="1" max="31" class="form-control" value="{{ $s['renewal_day'] }}" placeholder="Ej. 5"></div>
                                        <div class="ps-f"><label>Enlace de facturación</label><input name="billing_url" type="url" class="form-control" value="{{ $s['billing_url'] }}" placeholder="https://"></div>
                                        <div class="ps-f ps-f--full"><label>Notas</label><input name="notes" class="form-control" value="{{ $s['notes'] }}" maxlength="500" placeholder="Cuenta, tarjeta, plan contratado…"></div>
                                        <div class="ps-f--full ps-form__foot">
                                            <button type="submit" class="ps-btn ps-btn--primary">Guardar</button>
                                        </div>
                                    </form>
                                </details>
                            @endif
                            @if($s['billing_url'])
                                <a href="{{ $s['billing_url'] }}" target="_blank" rel="noopener" class="ps-btn ps-btn--ghost">Facturación ↗</a>
                            @endif
                            @if($s['custom'])
                                <form method="POST" action="{{ route('system.platform_services.custom.destroy', $s['id']) }}" onsubmit="return confirm('¿Quitar este servicio de la lista?')" class="ps-inline">
                                    @csrf @method('DELETE')
                                    <button type="submit" class="ps-btn ps-btn--danger">Quitar</button>
                                </form>
                            @endif
                        </div>
                    </article>
                @endforeach
            </div>
        </section>
    @endforeach

    {{-- ═════════ Agregar un servicio ═════════ --}}
    @if($ready)
        <section class="ps-cat">
            <details class="ps-card ps-add">
                <summary><strong>+ Agregar un servicio</strong> <span class="ps-muted">— lo que no se detecta solo: hosting de correo, GitHub, Canva, un contador…</span></summary>
                <form method="POST" action="{{ route('system.platform_services.custom') }}" class="ps-form">
                    @csrf @method('PUT')
                    <div class="ps-f"><label>Nombre</label><input name="name" class="form-control" required maxlength="120" value="{{ old('name') }}"></div>
                    <div class="ps-f"><label>Proveedor</label><input name="provider" class="form-control" maxlength="120" value="{{ old('provider') }}"></div>
                    <div class="ps-f"><label>Categoría</label>
                        <select name="category" class="form-control">
                            @foreach(\App\Services\System\PlatformServices::CATEGORIES as $ck => $cl)<option value="{{ $ck }}" @selected(old('category', 'otros') === $ck)>{{ $cl }}</option>@endforeach
                        </select>
                    </div>
                    <div class="ps-f"><label>Tipo de cobro</label>
                        <select name="billing" class="form-control">
                            @foreach(\App\Services\System\PlatformServices::BILLING as $bk => $bl)<option value="{{ $bk }}" @selected(old('billing', 'mensual') === $bk)>{{ $bl }}</option>@endforeach
                        </select>
                    </div>
                    <div class="ps-f ps-f--money"><label>Costo</label>
                        <div class="ps-money">
                            <select name="currency" class="form-control" aria-label="Moneda"><option value="USD">US$</option><option value="PEN" @selected(old('currency') === 'PEN')>S/</option></select>
                            <input name="cost_amount" class="form-control" inputmode="decimal" placeholder="0.00" value="{{ old('cost_amount') }}">
                        </div>
                    </div>
                    <div class="ps-f"><label>Día de cobro</label><input name="renewal_day" type="number" min="1" max="31" class="form-control" value="{{ old('renewal_day') }}"></div>
                    <div class="ps-f ps-f--full"><label>Para qué se usa</label><input name="purpose" class="form-control" maxlength="300" value="{{ old('purpose') }}"></div>
                    <div class="ps-f"><label>Enlace de facturación</label><input name="billing_url" type="url" class="form-control" placeholder="https://" value="{{ old('billing_url') }}"></div>
                    <div class="ps-f"><label>Notas</label><input name="notes" class="form-control" maxlength="500" value="{{ old('notes') }}"></div>
                    <div class="ps-f--full ps-form__foot"><button type="submit" class="ps-btn ps-btn--primary">Agregar</button></div>
                </form>
            </details>
        </section>
    @endif
</div>
@endsection

@push('styles')
<style>
.ps-page {
    --p-card: #fff; --p-muted-bg: #f9fafb; --p-border: #e5e7eb; --p-text: #111827; --p-sub: #6b7280;
    --p-accent: #2563eb; --p-ok: #15803d; --p-ok-bg: #dcfce7; --p-info: #1d4ed8; --p-info-bg: #dbeafe;
    --p-warn: #b45309; --p-warn-bg: #fef3c7; --p-err: #b91c1c; --p-err-bg: #fee2e2; --p-off: #6b7280; --p-off-bg: #f3f4f6;
    color: var(--p-text); padding: 20px 16px 40px; max-width: 1240px; margin: 0 auto; font-size: 14px;
}
html.dark .ps-page {
    --p-card: #1a1d23; --p-muted-bg: #15181d; --p-border: #2b3038; --p-text: #e5e7eb; --p-sub: #9ca3af;
    --p-accent: #3b82f6; --p-ok: #4ade80; --p-ok-bg: rgba(34,197,94,.14); --p-info: #93c5fd; --p-info-bg: rgba(59,130,246,.16);
    --p-warn: #fbbf24; --p-warn-bg: rgba(245,158,11,.14); --p-err: #f87171; --p-err-bg: rgba(239,68,68,.14); --p-off: #9ca3af; --p-off-bg: #22262d;
}
.ps-head { margin-bottom: 18px; }
.ps-title { font-size: 24px; font-weight: 700; margin: 0 0 4px; letter-spacing: -.01em; color: var(--p-text); }
.ps-sub { margin: 0; color: var(--p-sub); max-width: 720px; line-height: 1.5; }
.ps-muted { color: var(--p-sub); } .ps-small { font-size: 12px; }
.ps-pos { color: var(--p-ok); } .ps-warn { color: var(--p-warn); }

.ps-alert { border-radius: 10px; padding: 10px 14px; margin-bottom: 12px; line-height: 1.5; }
.ps-alert ul { margin: 4px 0 0 18px; padding: 0; }
.ps-alert--ok { background: var(--p-ok-bg); color: var(--p-ok); }
.ps-alert--err { background: var(--p-err-bg); color: var(--p-err); }
.ps-alert--warn { background: var(--p-warn-bg); color: var(--p-warn); }

.ps-stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 12px; margin-bottom: 24px; }
.ps-stat { background: var(--p-card); border: 1px solid var(--p-border); border-radius: 12px; padding: 14px 16px; display: flex; flex-direction: column; gap: 3px; }
.ps-stat__k { font-size: 12px; color: var(--p-sub); }
.ps-stat__v { font-size: 20px; font-weight: 700; font-variant-numeric: tabular-nums; }
.ps-stat__h { font-size: 12px; color: var(--p-sub); }

.ps-cat { margin-bottom: 26px; }
.ps-cat__title { font-size: 13px; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; color: var(--p-sub); margin: 0 0 10px; }
.ps-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }

.ps-card { background: var(--p-card); border: 1px solid var(--p-border); border-radius: 12px; padding: 16px; display: flex; flex-direction: column; gap: 10px; scroll-margin-top: 80px; }
.ps-card--sin_configurar { background: var(--p-muted-bg); }
.ps-card--sin_configurar .ps-card__name h3 { color: var(--p-sub); }
.ps-card:target { border-color: var(--p-accent); box-shadow: 0 0 0 3px rgba(37,99,235,.15); }
.ps-card__top { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; }
.ps-card__name h3 { font-size: 15px; font-weight: 700; margin: 0; color: var(--p-text); }
.ps-card__name .ps-muted { font-size: 12.5px; }
.ps-purpose { margin: 0; color: var(--p-sub); line-height: 1.45; font-size: 13px; }

.ps-pill { flex-shrink: 0; font-size: 11.5px; font-weight: 600; padding: 3px 10px; border-radius: 999px; white-space: nowrap; background: var(--p-off-bg); color: var(--p-off); }
.ps-pill--activo { background: var(--p-ok-bg); color: var(--p-ok); }
.ps-pill--configurado { background: var(--p-info-bg); color: var(--p-info); }
.ps-pill--error { background: var(--p-err-bg); color: var(--p-err); }

.ps-kv { display: grid; grid-template-columns: auto 1fr; gap: 4px 14px; margin: 0; font-size: 12.5px; padding: 10px 12px; background: var(--p-muted-bg); border-radius: 8px; }
.ps-kv dt { font-weight: 400; color: var(--p-sub); }
.ps-kv dd { margin: 0; font-weight: 600; text-align: right; word-break: break-word; }

.ps-cost { display: flex; align-items: baseline; flex-wrap: wrap; gap: 8px; margin-top: auto; padding-top: 4px; }
.ps-chip { font-size: 11.5px; padding: 2px 8px; border-radius: 6px; border: 1px solid var(--p-border); color: var(--p-sub); }
.ps-cost__amt { font-size: 17px; font-weight: 700; font-variant-numeric: tabular-nums; }
.ps-cost__amt small { font-size: 12px; font-weight: 400; color: var(--p-sub); }
.ps-notes { margin: 0; font-size: 12.5px; color: var(--p-sub); font-style: italic; }

.ps-actions { display: flex; flex-wrap: wrap; gap: 8px; align-items: flex-start; }
.ps-inline { display: inline; margin: 0; }
.ps-edit { flex-basis: 100%; }
.ps-edit > summary { list-style: none; display: inline-flex; }
.ps-edit > summary::-webkit-details-marker { display: none; }
.ps-edit[open] > summary { border-color: var(--p-accent); color: var(--p-accent); }
.ps-edit:not([open]) { flex-basis: auto; }

.ps-form { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px 12px; margin-top: 10px; padding: 12px; border: 1px solid var(--p-border); border-radius: 10px; background: var(--p-muted-bg); }
.ps-f { display: flex; flex-direction: column; gap: 4px; min-width: 0; }
.ps-f label { font-size: 12px; font-weight: 600; margin: 0; color: var(--p-text); }
.ps-f--full { grid-column: 1 / -1; }
.ps-money { display: flex; gap: 6px; }
.ps-money select { width: 74px; flex-shrink: 0; }
.ps-form__foot { display: flex; justify-content: flex-end; }
.ps-page .form-control { border-radius: 8px; border-color: var(--p-border); background: var(--p-card); color: var(--p-text); font-size: 13.5px; }
.ps-page .form-control:focus { border-color: var(--p-accent); box-shadow: 0 0 0 3px rgba(37,99,235,.15); }

.ps-btn { display: inline-flex; align-items: center; gap: 6px; border: 1px solid var(--p-accent); background: var(--p-accent); color: #fff; border-radius: 8px; padding: 6px 12px; font-weight: 600; font-size: 13px; text-decoration: none; cursor: pointer; white-space: nowrap; line-height: 1.3; }
.ps-btn:hover { filter: brightness(1.08); color: #fff; text-decoration: none; }
.ps-btn--ghost { background: transparent; color: var(--p-text); border-color: var(--p-border); }
.ps-btn--ghost:hover { color: var(--p-accent); border-color: var(--p-accent); filter: none; }
.ps-btn--danger { background: transparent; color: var(--p-err); border-color: var(--p-border); }
.ps-btn--danger:hover { background: var(--p-err-bg); color: var(--p-err); filter: none; }
.ps-btn--primary { padding: 8px 18px; }

.ps-add > summary { cursor: pointer; list-style: none; }
.ps-add > summary::-webkit-details-marker { display: none; }
.ps-add[open] > summary { margin-bottom: 4px; }

@media (max-width: 900px) { .ps-grid { grid-template-columns: 1fr; } }
@media (max-width: 520px) {
    .ps-form { grid-template-columns: 1fr; }
    .ps-stat__v { font-size: 18px; }
    .ps-kv { grid-template-columns: 1fr; }
    .ps-kv dd { text-align: left; margin-bottom: 4px; }
}
</style>
@endpush
