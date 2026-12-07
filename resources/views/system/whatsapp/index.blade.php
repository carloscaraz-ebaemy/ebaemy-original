@extends('system.layouts.app')

@section('content')
<div class="container-fluid py-3">

    {{-- Avisos al SuperAdmin (2026-12-07). Blade y formularios nativos, sin JS:
         el layout monta Vue sobre #main-wrapper; v-pre evita que lo compile. --}}
    @isset($adminAlerts)
    <section class="wa-admin" id="avisos" v-pre>
        <div class="wa-admin__head">
            <div>
                <h2>Avisos de pedidos para ti</h2>
                <p>Cada vez que un cliente hace un pedido en el marketplace te llega un WhatsApp por tienda: <em>«La tienda X tiene un pedido nuevo»</em>, con productos, total, cliente y si a la tienda le llegó su aviso.</p>
            </div>
            <span class="wa-pill {{ $adminAlerts['enabled'] && $adminAlerts['resolved'] ? 'is-on' : '' }}">
                {{ $adminAlerts['enabled'] && $adminAlerts['resolved'] ? 'Activos' : 'Apagados' }}
            </span>
        </div>

        @if(session('admin_alerts_message'))
            <div class="wa-msg wa-msg--ok">{{ session('admin_alerts_message') }}</div>
        @endif
        @error('marketplace_admin_phone')
            <div class="wa-msg wa-msg--err">{{ $message }}</div>
        @enderror

        <div class="wa-flow">
            <div class="wa-flow__box">
                <span class="wa-k">Envía</span>
                <strong>{{ $adminAlerts['sender'] ? '••• ' . substr(preg_replace('/\D/', '', $adminAlerts['sender']), -4) : 'Sin conectar' }}</strong>
                <span class="wa-k">WhatsApp de la plataforma {{ $adminAlerts['senderOpen'] ? '· conectado' : '· desconectado' }}</span>
            </div>
            <span class="wa-flow__arrow" aria-hidden="true">→</span>
            <div class="wa-flow__box">
                <span class="wa-k">Recibe</span>
                <strong>{{ $adminAlerts['resolved'] ? '••• ' . substr($adminAlerts['resolved'], -4) : 'Nadie' }}</strong>
                <span class="wa-k">{{ $adminAlerts['phone'] ? 'Número de avisos' : ($adminAlerts['resolved'] ? 'WhatsApp de tu perfil (por defecto)' : 'Escribe un número abajo') }}</span>
            </div>
        </div>

        @if($adminAlerts['ready'])
            <form method="POST" action="{{ route('system.whatsapp.admin_alerts.update') }}" class="wa-form">
                @csrf @method('PUT')
                <div class="wa-field">
                    <label for="wa_admin_phone">Número que recibe los avisos</label>
                    <input id="wa_admin_phone" name="marketplace_admin_phone" class="form-control" inputmode="tel"
                           value="{{ old('marketplace_admin_phone', $adminAlerts['phone']) }}" placeholder="Ej. 987 654 321 (vacío = el de tu perfil)">
                    <small>Debe ser distinto del WhatsApp de la plataforma: un número no se avisa a sí mismo.</small>
                </div>
                <label class="wa-check">
                    <input type="hidden" name="marketplace_admin_order_alerts" value="0">
                    <input type="checkbox" name="marketplace_admin_order_alerts" value="1" {{ $adminAlerts['enabled'] ? 'checked' : '' }}>
                    Avisarme de cada pedido nuevo
                </label>
                <div class="wa-actions">
                    <button type="submit" class="btn btn-primary btn-sm">Guardar</button>
                </div>
            </form>
            <form method="POST" action="{{ route('system.whatsapp.admin_alerts.test') }}" class="wa-test">
                @csrf
                <button type="submit" class="btn btn-outline-primary btn-sm" {{ $adminAlerts['resolved'] ? '' : 'disabled' }}>Enviarme una prueba</button>
                <small>Manda el aviso del último pedido real, marcado como PRUEBA.</small>
            </form>
        @else
            <div class="wa-msg wa-msg--err">Falta aplicar la migración de avisos.</div>
        @endif
    </section>
    @endisset

    <system-whatsapp-index></system-whatsapp-index>
</div>
@endsection

@push('styles')
<style>
.wa-admin { --w-card:#fff; --w-border:#e5e7eb; --w-text:#111827; --w-sub:#6b7280; --w-ok:#15803d; --w-ok-bg:#dcfce7; --w-err:#b91c1c; --w-err-bg:#fee2e2; --w-muted:#f9fafb;
    background: var(--w-card); border: 1px solid var(--w-border); border-radius: 12px; padding: 18px; margin-bottom: 18px; color: var(--w-text); font-size: 14px; }
html.dark .wa-admin { --w-card:#1a1d23; --w-border:#2b3038; --w-text:#e5e7eb; --w-sub:#9ca3af; --w-ok:#4ade80; --w-ok-bg:rgba(34,197,94,.14); --w-err:#f87171; --w-err-bg:rgba(239,68,68,.14); --w-muted:#15181d; }
.wa-admin__head { display: flex; justify-content: space-between; gap: 12px; align-items: flex-start; }
.wa-admin__head h2 { font-size: 17px; font-weight: 700; margin: 0 0 4px; color: var(--w-text); }
.wa-admin__head p { margin: 0; color: var(--w-sub); max-width: 760px; line-height: 1.5; }
.wa-pill { flex-shrink: 0; font-size: 12px; font-weight: 600; padding: 3px 10px; border-radius: 999px; background: var(--w-muted); color: var(--w-sub); border: 1px solid var(--w-border); }
.wa-pill.is-on { background: var(--w-ok-bg); color: var(--w-ok); border-color: transparent; }
.wa-msg { border-radius: 8px; padding: 8px 12px; margin-top: 12px; }
.wa-msg--ok { background: var(--w-ok-bg); color: var(--w-ok); }
.wa-msg--err { background: var(--w-err-bg); color: var(--w-err); }
.wa-flow { display: flex; align-items: center; gap: 12px; margin: 14px 0; flex-wrap: wrap; }
.wa-flow__box { display: flex; flex-direction: column; gap: 2px; padding: 10px 14px; border-radius: 10px; background: var(--w-muted); border: 1px solid var(--w-border); min-width: 200px; }
.wa-flow__box strong { font-size: 16px; font-variant-numeric: tabular-nums; }
.wa-flow__arrow { font-size: 20px; color: var(--w-sub); }
.wa-k { font-size: 12px; color: var(--w-sub); }
.wa-form { display: flex; flex-wrap: wrap; gap: 10px 16px; align-items: flex-end; }
.wa-field { display: flex; flex-direction: column; gap: 4px; min-width: 260px; flex: 1 1 260px; max-width: 420px; }
.wa-field label { font-weight: 600; margin: 0; }
.wa-field small, .wa-test small { color: var(--w-sub); font-size: 12px; }
.wa-check { display: flex; align-items: center; gap: 8px; margin: 0 0 8px; font-weight: 500; }
.wa-actions { margin-bottom: 4px; }
.wa-test { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; margin-top: 12px; padding-top: 12px; border-top: 1px solid var(--w-border); }
@media (max-width: 520px) { .wa-flow__arrow { transform: rotate(90deg); } .wa-flow__box { flex: 1 1 100%; } }
</style>
@endpush
