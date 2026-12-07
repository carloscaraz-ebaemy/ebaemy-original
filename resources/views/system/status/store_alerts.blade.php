@extends('system.layouts.app')

@php
    $codigos = [
        'cpe_rechazado' => 'Comprobante rechazado', 'cpe_sin_enviar' => 'Comprobantes sin enviar', 'cert_vence' => 'Certificado digital',
        'whatsapp_desvinculado' => 'WhatsApp desconectado', 'whatsapp_no_conectado' => 'Sin WhatsApp', 'pago_sin_datos' => 'Sin datos de cobro',
        'todo_agotado' => 'Todo agotado', 'mkp_fallidos' => 'Subpedidos fallidos', 'mkp_sin_atender' => 'Pedidos MP sin atender',
        'envio_sin_politica' => 'Sin política de envío', 'sync_atrasado' => 'Sincronización atrasada', 'db_error' => 'Base de datos',
    ];
    $resultado = ['sent' => ['ok', 'Enviado'], 'failed' => ['bad', 'Falló'], 'sin_contacto' => ['warn', 'Sin celular']];
    $fecha = fn ($d) => $d ? $d->format('d/m H:i') : '—';
@endphp

@push('styles')
<style>
.sa{--ink:#0f172a;--mut:#64748b;--line:#e2e8f0;--ok:#16a34a;--warn:#d97706;--bad:#dc2626;color:var(--ink);max-width:1200px}
.sa *{box-sizing:border-box}
.sa-head{display:flex;gap:12px;align-items:flex-start;justify-content:space-between;flex-wrap:wrap;margin-bottom:16px}
.sa .sa-head h1{font-size:22px;font-weight:700;margin:0 0 4px}
.sa-head p{color:var(--mut);font-size:13.5px;margin:0;max-width:760px;line-height:1.5}
.sa-btn{border:1px solid var(--line);background:#fff;color:var(--ink);border-radius:9px;padding:9px 14px;font-size:13px;font-weight:600;text-decoration:none;white-space:nowrap;min-height:44px;display:inline-flex;align-items:center}
.sa-btn:hover{border-color:#94a3b8;color:var(--ink);text-decoration:none}
.sa-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px;margin-bottom:16px}
.sa-card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:14px 16px}
.sa-big{font-size:26px;font-weight:700;line-height:1.1}
.sa-sub{color:var(--mut);font-size:12.5px;margin-top:4px}
.sa-tabs{display:flex;gap:6px;margin-bottom:12px;flex-wrap:wrap}
.sa-tabs a{padding:8px 14px;border-radius:999px;border:1px solid var(--line);background:#fff;color:var(--ink);font-size:13px;font-weight:600;text-decoration:none;min-height:40px;display:inline-flex;align-items:center}
.sa-tabs a.on{background:#0f172a;color:#fff;border-color:#0f172a}
.sa-pill{display:inline-block;font-size:11.5px;font-weight:700;border-radius:999px;padding:3px 10px;white-space:nowrap}
.sa-pill.ok{background:#dcfce7;color:#166534}.sa-pill.warn{background:#fef3c7;color:#92400e}.sa-pill.bad{background:#fee2e2;color:#991b1b}.sa-pill.off{background:#e2e8f0;color:#334155}
.sa-list{display:grid;gap:10px}
.sa-item{background:#fff;border:1px solid var(--line);border-radius:14px;padding:12px 14px;display:grid;grid-template-columns:1fr auto;gap:6px 12px}
.sa-item.bad{border-left:4px solid var(--bad)}.sa-item.warn{border-left:4px solid var(--warn)}
.sa-item h3{font-size:14.5px;font-weight:700;margin:0}
.sa-item h3 small{font-weight:500;color:var(--mut);font-size:12px;word-break:break-all}
.sa-item p{margin:0;font-size:13px;color:#334155;grid-column:1/-1}
.sa-meta{grid-column:1/-1;display:flex;flex-wrap:wrap;gap:6px 14px;font-size:12px;color:var(--mut)}
.sa-box{background:#fff;border:1px solid var(--line);border-radius:16px;padding:14px 16px;margin-bottom:16px}
.sa-box h2{font-size:15px;font-weight:700;margin:0 0 8px}
.sa-box ul{margin:0;padding-left:18px;font-size:13px}
.sa-pre{white-space:pre-wrap;font-family:inherit;font-size:13px;background:#f0fdf4;border:1px solid #bbf7d0;border-radius:12px;padding:12px;margin:6px 0 12px}
.sa-empty{color:var(--mut);font-size:13.5px;padding:18px;text-align:center;background:#fff;border:1px dashed var(--line);border-radius:14px}
@media (max-width:600px){.sa-item{grid-template-columns:1fr}}
</style>
@endpush

@section('content')
<div class="container-fluid py-3">
<div class="sa">
    <div class="sa-head">
        <div>
            <h1>🔔 Avisos a tiendas</h1>
            <p>Lo que «Salud de tiendas» detecta y se le avisa por WhatsApp a cada tienda. Lo urgente sale en el momento (de 8 a 21 h), lo demás en un resumen a las 9:00. Un aviso no se repite salvo que empeore, o cada 7 días si sigue siendo grave. «Solo registro» son cosas que ya avisa otro proceso o que nos tocan a nosotros.</p>
        </div>
        <a class="sa-btn" href="{{ route('system.status.store_alerts', ['previa' => 1]) }}">👁 Ver el próximo resumen</a>
    </div>

    <div class="sa-grid">
        <div class="sa-card"><div class="sa-big">{{ $resumen['abiertos'] }}</div><div class="sa-sub">problemas abiertos</div></div>
        <div class="sa-card"><div class="sa-big" style="color:var(--warn)">{{ $resumen['avisables'] }}</div><div class="sa-sub">se le avisan a la tienda</div></div>
        <div class="sa-card"><div class="sa-big" style="color:var(--ok)">{{ $resumen['enviados7'] }}</div><div class="sa-sub">mensajes enviados (7 días)</div></div>
        <div class="sa-card"><div class="sa-big">{{ $resumen['resueltos30'] }}</div><div class="sa-sub">resueltos (30 días)</div></div>
    </div>

    @if($previa !== null)
        <div class="sa-box">
            <h2>Próximo resumen (simulado, no se envió nada)</h2>
            @forelse($previa as $m)
                <div><b>{{ $m['tienda'] }}</b> → {{ $m['telefono'] ? '+' . $m['telefono'] : 'sin celular: no le llegará' }}</div>
                <div class="sa-pre">{{ $m['texto'] }}</div>
            @empty
                <div class="sa-sub">Nada nuevo que avisar.</div>
            @endforelse
        </div>
    @endif

    @if($sinCelular->count())
        <div class="sa-box">
            <h2>Tiendas activas sin celular ({{ $sinCelular->count() }})</h2>
            <div class="sa-sub" style="margin:0 0 8px">No les llega ningún aviso. Al entrar a su panel se les pide el celular del responsable.</div>
            <ul>@foreach($sinCelular as $c)<li>{{ $c['nombre'] }} · {{ $c['fqdn'] }}</li>@endforeach</ul>
        </div>
    @endif

    <div class="sa-tabs">
        <a class="{{ $estado === 'abiertos' ? 'on' : '' }}" href="{{ route('system.status.store_alerts') }}">Abiertos</a>
        <a class="{{ $estado === 'resueltos' ? 'on' : '' }}" href="{{ route('system.status.store_alerts', ['estado' => 'resueltos']) }}">Resueltos (30 días)</a>
    </div>

    <div class="sa-list">
        @forelse($alerts as $a)
            @php $res = $a->last_result ? ($resultado[$a->last_result] ?? ['off', $a->last_result]) : null; @endphp
            <article class="sa-item {{ $a->resolved_at ? '' : $a->level }}">
                <h3>{{ $codigos[$a->code] ?? $a->code }} <small>· {{ $a->fqdn }}</small></h3>
                <div>
                    @if($a->resolved_at)<span class="sa-pill ok">Resuelto {{ $fecha($a->resolved_at) }}</span>
                    @elseif(!$a->notify)<span class="sa-pill off">Solo registro</span>
                    @elseif($a->urgent)<span class="sa-pill bad">Urgente</span>
                    @else<span class="sa-pill warn">Resumen diario</span>@endif
                </div>
                <p>{{ $a->text }}</p>
                <div class="sa-meta">
                    <span>Detectado {{ $fecha($a->first_seen_at) }}</span>
                    @if($a->notify)
                        <span>Avisado {{ $a->notified_count }} {{ $a->notified_count == 1 ? 'vez' : 'veces' }}{{ $a->last_notified_at ? ', último ' . $fecha($a->last_notified_at) : '' }}</span>
                        @if($res)<span class="sa-pill {{ $res[0] }}">{{ $res[1] }}</span>@endif
                    @endif
                </div>
            </article>
        @empty
            <div class="sa-empty">{{ $estado === 'abiertos' ? 'Sin problemas abiertos. Se llena la primera vez que corre el aviso (9:00 o cada hora para lo urgente).' : 'Nada resuelto en los últimos 30 días.' }}</div>
        @endforelse
    </div>
</div>
</div>
@endsection
