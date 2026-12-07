@extends('system.layouts.app')

{{--
    SEO y publicidad del marketplace (SuperAdmin).

    UN SOLO formulario: seoUpdate() reescribe TODOS los campos con lo que
    llega en la petición, así que dividirlo en varios <form> borraría lo que
    no se envía. Las secciones son solo visuales (pestañas con JS); todos los
    campos viajan siempre juntos y se guardan con la barra inferior.
--}}

@php
    $c = $config;
    $v = fn ($k) => old($k, $c->{$k} ?? '');

    // ── Estado de cada bloque, para el resumen y las pestañas ──
    $ogMeta    = $c ? $c->marketplaceOgImageMeta() : null;
    $ogOk      = $ogMeta && $ogMeta['ok'];
    $ogEstado  = !$c?->marketplace_og_image ? 'off' : ($ogOk ? 'ok' : 'warn');

    $verif = [
        'marketplace_fb_domain_verification'   => !empty($c?->marketplace_fb_domain_verification),
        'marketplace_google_site_verification' => !empty($c?->marketplace_google_site_verification),
        'marketplace_tiktok_site_verification' => !empty($c?->marketplace_tiktok_site_verification),
    ];
    $verifN = count(array_filter($verif));

    $redes = array_filter([
        $c?->marketplace_facebook_url, $c?->marketplace_instagram_url,
        $c?->marketplace_whatsapp_url, $c?->marketplace_tiktok_url,
    ]);

    $adsOn    = (bool) ($c?->marketplace_ads_enabled);
    $metaSt   = $c?->marketplace_meta_pixel_id ? ($capiMasked ? 'ok' : 'warn') : 'off';
    $ttSt     = $c?->marketplace_tiktok_pixel_id ? ($c?->marketplace_tiktok_capi_token ? 'ok' : 'warn') : 'off';
    $ga4St    = $c?->marketplace_ga4_id ? 'ok' : 'off';
    $adsenseSt= $c?->marketplace_adsense_client ? 'ok' : 'off';
    $plataformas = count(array_filter([$metaSt !== 'off', $ttSt !== 'off', $ga4St !== 'off']));
    $testCode   = $c?->marketplace_ads_test_code;
    $ttTestCode = $c?->marketplace_tiktok_test_code;
    $modoPrueba = array_filter(['Meta' => $testCode, 'TikTok' => $ttTestCode]);

    $pill = [
        'ok'   => ['Conectado', 'ok'],
        'warn' => ['Incompleto', 'warn'],
        'off'  => ['Sin configurar', 'off'],
    ];

    // Pestaña a abrir si la validación falla: la del primer campo con error.
    $paneDe = [
        'marketplace_og_title' => 'compartir', 'marketplace_og_description' => 'compartir',
        'marketplace_meta_keywords' => 'compartir', 'og_image' => 'compartir',
        'marketplace_facebook_url' => 'redes', 'marketplace_instagram_url' => 'redes',
        'marketplace_whatsapp_url' => 'redes', 'marketplace_tiktok_url' => 'redes',
        'marketplace_fb_domain_verification' => 'verificacion',
        'marketplace_google_site_verification' => 'verificacion',
        'marketplace_tiktok_site_verification' => 'verificacion',
    ];
    $paneError = null;
    foreach ($errors->keys() as $k) { $paneError = $paneDe[$k] ?? 'publicidad'; break; }
    $paneInicial = $paneError ?? 'compartir';

    $mpFeeds = [
        ['Google Merchant Center', url('/feeds/google-merchant.xml'), 'Merchant Center → Productos → Añadir productos → «Añadir productos desde un archivo» → usar un enlace. País Perú, idioma español, obtención diaria.'],
        ['Meta · Commerce Manager', url('/feeds/meta-catalog.xml'), 'Commerce Manager → Catálogo → Fuentes de datos → «Feed de datos» → URL programada.'],
        ['TikTok · Catalog Manager', url('/feeds/tiktok-catalog.xml'), 'TikTok Ads Manager → Recursos → Catálogos → Crear catálogo (comercio electrónico, Perú, PEN) → Añadir productos → «Fuente de datos» → URL programada, actualización diaria.'],
    ];

    $tabs = [
        'compartir'    => ['Compartir en redes', $ogEstado === 'ok' ? 'ok' : ($ogEstado === 'warn' ? 'warn' : 'off')],
        'redes'        => ['Redes del footer', count($redes) ? 'ok' : 'off'],
        'verificacion' => ['Verificación de dominio', $verifN === 3 ? 'ok' : ($verifN ? 'warn' : 'off')],
        'publicidad'   => ['Publicidad y medición', $adsOn && $plataformas ? ($modoPrueba ? 'warn' : 'ok') : 'off'],
        'catalogos'    => ['Catálogos de productos', 'ok'],
        'historial'    => ['Historial de cambios', null],
    ];
@endphp

@section('content')
<div class="seo-page" v-pre>

    {{-- ═════════ Cabecera ═════════ --}}
    <header class="seo-head">
        <div>
            <a href="{{ route('system.marketplace.dashboard') }}" class="seo-back">← Marketplace</a>
            <h1 class="seo-title">SEO y publicidad</h1>
            <p class="seo-sub">Cómo se ve <strong>ebaemy.com/marketplace</strong> al compartirlo, cómo lo reconocen Google, Meta y TikTok, y cómo se miden las ventas que traen los anuncios.</p>
        </div>
        <a href="{{ url('/marketplace') }}" target="_blank" rel="noopener" class="seo-btn seo-btn--ghost">Ver marketplace ↗</a>
    </header>

    @if(session('mp_seo_message'))
        <div class="seo-alert seo-alert--ok" role="status">{{ session('mp_seo_message') }}</div>
    @endif
    @if($errors->any())
        <div class="seo-alert seo-alert--err" role="alert">
            <strong>No se guardó. Corrige esto:</strong>
            <ul>@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul>
        </div>
    @endif
    @if($modoPrueba)
        <div class="seo-alert seo-alert--warn" role="alert">
            <strong>Modo prueba activo en {{ implode(' y ', array_keys($modoPrueba)) }}:</strong> las ventas de esa plataforma NO cuentan como conversiones.
            Vacía el código en <a href="#publicidad" data-go="publicidad">Publicidad y medición</a> al terminar de probar.
        </div>
    @endif

    {{-- ═════════ Resumen ═════════ --}}
    <section class="seo-stats" aria-label="Resumen">
        <button type="button" class="seo-stat" data-go="compartir">
            <span class="seo-stat__k">Vista previa al compartir</span>
            <span class="seo-stat__v">{{ ['ok' => 'Lista', 'warn' => 'Revisar imagen', 'off' => 'Sin imagen'][$ogEstado] }}</span>
            <span class="seo-dot seo-dot--{{ $ogEstado }}"></span>
        </button>
        <button type="button" class="seo-stat" data-go="verificacion">
            <span class="seo-stat__k">Dominio verificado</span>
            <span class="seo-stat__v">{{ $verifN }} de 3 plataformas</span>
            <span class="seo-dot seo-dot--{{ $verifN === 3 ? 'ok' : ($verifN ? 'warn' : 'off') }}"></span>
        </button>
        <button type="button" class="seo-stat" data-go="publicidad">
            <span class="seo-stat__k">Medición de anuncios</span>
            <span class="seo-stat__v">{{ $adsOn ? 'Activa · ' . $plataformas . ' de 3' : 'Apagada' }}</span>
            <span class="seo-dot seo-dot--{{ $adsOn && $plataformas ? ($modoPrueba ? 'warn' : 'ok') : 'off' }}"></span>
        </button>
        <button type="button" class="seo-stat" data-go="publicidad">
            <span class="seo-stat__k">Google AdSense</span>
            <span class="seo-stat__v">{{ $adsenseSt === 'ok' ? 'Activo' : 'Sin configurar' }}</span>
            <span class="seo-dot seo-dot--{{ $adsenseSt }}"></span>
        </button>
    </section>

    <form method="POST" action="{{ route('system.marketplace.seo.update') }}" enctype="multipart/form-data" class="seo-layout" id="seoForm">
        @csrf

        {{-- ═════════ Navegación de secciones ═════════ --}}
        <nav class="seo-nav" role="tablist" aria-label="Secciones">
            @foreach($tabs as $id => [$label, $st])
                <a href="#{{ $id }}" class="seo-nav__item{{ $paneInicial === $id ? ' is-active' : '' }}" role="tab" data-tab="{{ $id }}" aria-controls="pane-{{ $id }}">
                    <span>{{ $label }}</span>
                    @if($st)<span class="seo-dot seo-dot--{{ $st }}" aria-hidden="true"></span>@endif
                </a>
            @endforeach
        </nav>

        <div class="seo-panes">

            {{-- ═════════ 1. Compartir en redes (Open Graph) ═════════ --}}
            <section class="seo-pane{{ $paneInicial === 'compartir' ? ' is-active' : '' }}" id="pane-compartir" role="tabpanel" data-pane="compartir">
                <div class="seo-pane__head">
                    <h2>Compartir en redes</h2>
                    <p>La tarjeta que aparece al pegar el enlace del marketplace en WhatsApp, Facebook o X. Una buena imagen y un título claro multiplican los clics.</p>
                </div>

                <div class="seo-split">
                    <div class="seo-card">
                        <div class="seo-field">
                            <label for="f_og_title">Título <span class="seo-count" data-count-for="f_og_title" data-ideal="60"></span></label>
                            <input id="f_og_title" type="text" name="marketplace_og_title" class="form-control" maxlength="120"
                                   value="{{ $v('marketplace_og_title') }}" placeholder="Marketplace ebaemy — Compra de tiendas verificadas" data-preview="title">
                            <small>Hasta 60 caracteres se ven completos. Vacío = se usa el título por defecto.</small>
                        </div>

                        <div class="seo-field">
                            <label for="f_og_desc">Descripción <span class="seo-count" data-count-for="f_og_desc" data-ideal="160"></span></label>
                            <textarea id="f_og_desc" name="marketplace_og_description" class="form-control" rows="3" maxlength="250"
                                      placeholder="Descubre productos de tiendas peruanas verificadas en un solo lugar." data-preview="desc">{{ $v('marketplace_og_description') }}</textarea>
                            <small>Hasta 160 caracteres. Es también la descripción que puede usar Google.</small>
                        </div>

                        <div class="seo-field">
                            <label for="f_og_img">Imagen para compartir</label>
                            <input id="f_og_img" type="file" name="og_image" class="form-control" accept="image/jpeg,image/png,image/webp">
                            <small>JPG, PNG o WebP de <strong>1200 × 630 px</strong>, máx. 2 MB. Logo centrado y con aire alrededor, sobre fondo liso.</small>
                        </div>

                        <div class="seo-field">
                            <label for="f_kw">Palabras clave <span class="seo-opt">opcional</span></label>
                            <input id="f_kw" type="text" name="marketplace_meta_keywords" class="form-control" maxlength="500"
                                   value="{{ $v('marketplace_meta_keywords') }}" placeholder="marketplace peru, tiendas online, compra segura">
                            <small>Separadas por coma. Google casi no las usa; no pierdas tiempo aquí.</small>
                        </div>
                    </div>

                    <aside class="seo-card seo-card--muted">
                        <h3 class="seo-h3">Vista previa</h3>
                        <div class="seo-og">
                            @if($c && $c->marketplace_og_image)
                                <img src="{{ $c->marketplace_og_image_url }}" alt="Imagen actual para compartir" id="ogImg">
                            @else
                                <div class="seo-og__noimg" id="ogImg">Sin imagen</div>
                            @endif
                            <div class="seo-og__body">
                                <div class="seo-og__url">ebaemy.com</div>
                                <div class="seo-og__title" id="ogTitle">{{ $c->marketplace_og_title ?? 'Marketplace ebaemy — Compra de tiendas verificadas' }}</div>
                                <div class="seo-og__desc" id="ogDesc">{{ $c->marketplace_og_description ?? 'Descubre productos de tiendas peruanas verificadas en un solo lugar. Envío a todo Perú, contacto directo con el vendedor.' }}</div>
                            </div>
                        </div>

                        @if($ogMeta)
                            <dl class="seo-kv">
                                <dt>Tamaño</dt><dd>{{ $ogMeta['width'] }} × {{ $ogMeta['height'] }} px</dd>
                                <dt>Proporción</dt><dd>{{ $ogMeta['ratio'] }}:1 <span class="seo-muted">(ideal 1.91:1)</span></dd>
                                <dt>Peso</dt><dd>{{ $ogMeta['bytes'] >= 1024 ? round($ogMeta['bytes'] / 1024) . ' KB' : $ogMeta['bytes'] . ' B' }}</dd>
                            </dl>
                            @unless($ogMeta['ok'])
                                <div class="seo-note seo-note--warn">
                                    <strong>La imagen se recortará al compartir.</strong>
                                    Es {{ $ogMeta['ratio'] > 2.2 ? 'mucho más alargada' : ($ogMeta['ratio'] < 1.6 ? 'más cuadrada' : 'de otra proporción') }}
                                    que la tarjeta de WhatsApp y Facebook. Sube un lienzo de 1200 × 630 con el logo centrado.
                                </div>
                            @endunless
                        @endif

                        <div class="seo-note">
                            <strong>¿Sigue saliendo la versión vieja?</strong>
                            Al guardar se refresca la caché de Facebook y WhatsApp automáticamente. Si no, fuérzalo:
                            <div class="seo-actions">
                                <a href="https://developers.facebook.com/tools/debug/?q={{ urlencode(url('/marketplace')) }}" target="_blank" rel="noopener" class="seo-btn seo-btn--sm">Facebook y WhatsApp ↗</a>
                                <a href="https://www.linkedin.com/post-inspector/inspect/{{ urlencode(url('/marketplace')) }}" target="_blank" rel="noopener" class="seo-btn seo-btn--sm seo-btn--ghost">LinkedIn ↗</a>
                            </div>
                            <span class="seo-muted">En Facebook pulsa «Volver a extraer». WhatsApp de escritorio puede guardar la vista vieja: prueba en un chat nuevo.</span>
                        </div>
                    </aside>
                </div>
            </section>

            {{-- ═════════ 2. Redes del footer ═════════ --}}
            <section class="seo-pane{{ $paneInicial === 'redes' ? ' is-active' : '' }}" id="pane-redes" role="tabpanel" data-pane="redes">
                <div class="seo-pane__head">
                    <h2>Redes del footer</h2>
                    <p>Los iconos del pie del marketplace. Solo aparecen los que tienen enlace.</p>
                </div>
                <div class="seo-card">
                    <div class="seo-grid2">
                        @foreach([
                            ['marketplace_facebook_url',  'Facebook',  'https://www.facebook.com/ebaemy', null],
                            ['marketplace_instagram_url', 'Instagram', 'https://www.instagram.com/ebaemy', null],
                            ['marketplace_whatsapp_url',  'WhatsApp',  'https://wa.me/51999999999', 'Formato https://wa.me/51 + número, sin espacios.'],
                            ['marketplace_tiktok_url',    'TikTok',    'https://www.tiktok.com/@ebaemy', null],
                        ] as [$name, $label, $ph, $help])
                            <div class="seo-field">
                                <label for="f_{{ $name }}">{{ $label }}</label>
                                <input id="f_{{ $name }}" type="url" name="{{ $name }}" class="form-control" value="{{ $v($name) }}" placeholder="{{ $ph }}">
                                @if($help)<small>{{ $help }}</small>@endif
                            </div>
                        @endforeach
                    </div>
                </div>
            </section>

            {{-- ═════════ 3. Verificación de dominio ═════════ --}}
            <section class="seo-pane{{ $paneInicial === 'verificacion' ? ' is-active' : '' }}" id="pane-verificacion" role="tabpanel" data-pane="verificacion">
                <div class="seo-pane__head">
                    <h2>Verificación de dominio</h2>
                    <p>Meta, Google y TikTok piden demostrar que ebaemy.com es tuyo. En cada plataforma elige el método «etiqueta meta» y pega aquí la etiqueta completa o solo el código.</p>
                </div>
                <div class="seo-card seo-rows">
                    @foreach([
                        ['marketplace_fb_domain_verification',   'Meta (Facebook / Instagram)', 'Business Manager → Seguridad de la marca → Dominios', 'facebook-domain-verification'],
                        ['marketplace_google_site_verification', 'Google', 'Search Console y Merchant Center', 'google-site-verification'],
                        ['marketplace_tiktok_site_verification', 'TikTok', 'TikTok for Business → Dominios', 'tiktok-developers-site-verification'],
                    ] as [$name, $label, $where, $tag])
                        <div class="seo-row">
                            <div class="seo-row__meta">
                                <label for="f_{{ $name }}">{{ $label }}</label>
                                <span class="seo-muted">{{ $where }}</span>
                                <span class="seo-pill seo-pill--{{ $verif[$name] ? 'ok' : 'off' }}">{{ $verif[$name] ? 'Etiqueta publicada' : 'Pendiente' }}</span>
                            </div>
                            <input id="f_{{ $name }}" type="text" name="{{ $name }}" class="form-control seo-mono" value="{{ $v($name) }}"
                                   placeholder='<meta name="{{ $tag }}" content="…" />'>
                        </div>
                    @endforeach
                    <small class="seo-muted">Si una plataforma no la reconoce (la portada redirige a /marketplace), usa su método por registro DNS.</small>
                </div>
            </section>

            {{-- ═════════ 4. Publicidad y medición ═════════ --}}
            <section class="seo-pane{{ $paneInicial === 'publicidad' ? ' is-active' : '' }}" id="pane-publicidad" role="tabpanel" data-pane="publicidad">
                <div class="seo-pane__head">
                    <h2>Publicidad y medición</h2>
                    <p>Los píxeles le dicen a Meta, TikTok y Google qué anuncio terminó en venta. Sin ellos, las campañas optimizan para clics y no para compradores.</p>
                </div>

                <div class="seo-card seo-switch">
                    <input type="hidden" name="marketplace_ads_enabled" value="0">
                    <label class="seo-toggle">
                        <input type="checkbox" role="switch" id="adsEnabled" name="marketplace_ads_enabled" value="1"
                               {{ old('marketplace_ads_enabled', $c->marketplace_ads_enabled ?? false) ? 'checked' : '' }}>
                        <span class="seo-toggle__track" aria-hidden="true"></span>
                        <span>
                            <strong>Medición activa</strong>
                            <span class="seo-muted d-block">Interruptor general. Apagado no se envía nada, aunque los IDs estén puestos.</span>
                        </span>
                    </label>
                </div>

                {{-- Meta --}}
                <div class="seo-card">
                    <div class="seo-card__head">
                        <h3 class="seo-h3">Meta <span class="seo-muted">· Facebook e Instagram</span></h3>
                        <span class="seo-pill seo-pill--{{ $pill[$metaSt][1] }}">{{ $pill[$metaSt][0] }}</span>
                    </div>
                    <div class="seo-grid2">
                        <div class="seo-field">
                            <label for="f_meta_px">ID del píxel</label>
                            <input id="f_meta_px" type="text" name="marketplace_meta_pixel_id" class="form-control seo-mono" inputmode="numeric"
                                   value="{{ $v('marketplace_meta_pixel_id') }}" placeholder="1234567890123456">
                            <small>Administrador de eventos → Orígenes de datos → tu píxel.</small>
                        </div>
                        <div class="seo-field">
                            <label for="f_meta_tok">Token de la API de conversiones</label>
                            <input id="f_meta_tok" type="password" name="marketplace_meta_capi_token" class="form-control seo-mono" autocomplete="new-password"
                                   value="{{ $v('marketplace_meta_capi_token') }}" placeholder="EAAG…">
                            <small class="{{ $capiMasked ? 'seo-ok' : 'seo-warn' }}">{{ $capiMasked ? '✔ Guardado: ' . $capiMasked : 'Sin token: se pierden las ventas de iPhone y con bloqueadores.' }}</small>
                        </div>
                    </div>
                    <div class="seo-field seo-field--test {{ $testCode ? 'is-on' : '' }}">
                        <label for="f_test">Código de prueba <span class="seo-opt">solo para probar</span></label>
                        <input id="f_test" type="text" name="marketplace_ads_test_code" class="form-control seo-mono"
                               value="{{ $v('marketplace_ads_test_code') }}" placeholder="TEST12345">
                        <small>Administrador de eventos → <em>Probar eventos</em>. Mientras esté puesto, los eventos salen en esa pantalla pero <strong>no cuentan como conversiones</strong>. Vacíalo al terminar.</small>
                    </div>
                </div>

                {{-- TikTok --}}
                <div class="seo-card">
                    <div class="seo-card__head">
                        <h3 class="seo-h3">TikTok</h3>
                        <span class="seo-pill seo-pill--{{ $pill[$ttSt][1] }}">{{ $pill[$ttSt][0] }}</span>
                    </div>
                    <div class="seo-grid2">
                        <div class="seo-field">
                            <label for="f_tt_px">ID del píxel</label>
                            <input id="f_tt_px" type="text" name="marketplace_tiktok_pixel_id" class="form-control seo-mono"
                                   value="{{ $v('marketplace_tiktok_pixel_id') }}" placeholder="CXXXXXXXXXXXXXXXXXXX">
                            <small>TikTok Ads Manager → Recursos → Eventos.</small>
                        </div>
                        <div class="seo-field">
                            <label for="f_tt_tok">Token de la Events API</label>
                            <input id="f_tt_tok" type="password" name="marketplace_tiktok_capi_token" class="form-control seo-mono" autocomplete="new-password"
                                   value="{{ $v('marketplace_tiktok_capi_token') }}" placeholder="—">
                            <small>Administrador de eventos → tu píxel → Configuración → Generar token. Mide la venta aunque el navegador no la reporte.</small>
                        </div>
                    </div>
                    <div class="seo-field seo-field--test {{ $ttTestCode ? 'is-on' : '' }}">
                        <label for="f_tt_test">Código de prueba <span class="seo-opt">solo para probar</span></label>
                        <input id="f_tt_test" type="text" name="marketplace_tiktok_test_code" class="form-control seo-mono"
                               value="{{ $v('marketplace_tiktok_test_code') }}" placeholder="TEST12345">
                        <small>Administrador de eventos → tu píxel → <em>Probar eventos</em>. Es distinto del de Meta. Mientras esté puesto, los eventos del servidor <strong>no cuentan como conversiones</strong>. Vacíalo al terminar.</small>
                    </div>
                    <div class="seo-note">
                        <strong>Pasos en TikTok:</strong>
                        <ol class="seo-steps">
                            <li>Verifica el dominio en <a href="#verificacion" data-go="verificacion">Verificación de dominio</a>.</li>
                            <li>TikTok Ads Manager → Recursos → Eventos → Eventos web → <em>Configurar</em> → «Píxel de TikTok + Events API» → configuración manual. Copia el ID del píxel y genera el token.</li>
                            <li>Pega ambos aquí, activa la medición y guarda. Los eventos ViewContent, AddToCart, InitiateCheckout, CompletePayment y SubmitForm ya se mandan solos.</li>
                            <li>Conecta el catálogo de <a href="#catalogos" data-go="catalogos">Catálogos de productos</a> al píxel para los anuncios de catálogo (Video Shopping Ads).</li>
                        </ol>
                    </div>
                </div>

                {{-- Google --}}
                <div class="seo-card">
                    <div class="seo-card__head">
                        <h3 class="seo-h3">Google</h3>
                    </div>
                    <div class="seo-grid2">
                        <div class="seo-field">
                            <label for="f_ga4">Google Analytics 4 <span class="seo-pill seo-pill--{{ $pill[$ga4St][1] }}">{{ $pill[$ga4St][0] }}</span></label>
                            <input id="f_ga4" type="text" name="marketplace_ga4_id" class="form-control seo-mono"
                                   value="{{ $v('marketplace_ga4_id') }}" placeholder="G-XXXXXXXXXX">
                            <small>Administrar → Flujos de datos → ID de medición.</small>
                        </div>
                        <div class="seo-field">
                            {{-- Se pega el script entero que da Google o solo el ID; se guarda únicamente ca-pub-… --}}
                            <label for="f_adsense">Google AdSense <span class="seo-pill seo-pill--{{ $adsenseSt }}">{{ $adsenseSt === 'ok' ? 'Activo' : 'Sin configurar' }}</span></label>
                            <textarea id="f_adsense" name="marketplace_adsense_client" class="form-control seo-mono" rows="2"
                                      placeholder="Código de AdSense o solo ca-pub-XXXXXXXXXXXXXXXX">{{ $v('marketplace_adsense_client') }}</textarea>
                            @if($adsenseSt === 'ok')
                                <small>Anuncios automáticos en todo el marketplace · <a href="{{ url('/ads.txt') }}" target="_blank" rel="noopener">ver ads.txt ↗</a></small>
                            @else
                                <small>Muestra anuncios de Google en el marketplace (ingresos). Al guardar se publica <code>/ads.txt</code>.</small>
                            @endif
                        </div>
                    </div>
                </div>

                <div class="seo-note">
                    <strong>Para comprobar que mide:</strong> con la extensión Meta Pixel Helper o TikTok Pixel Helper abre la ficha de un producto, el carrito y la confirmación de un pedido.
                    En el servidor, <code>php artisan ads:check --send</code> manda un evento de prueba y confirma que la plataforma lo recibe.
                </div>
            </section>

            {{-- ═════════ 5. Catálogos (feeds) ═════════ --}}
            <section class="seo-pane{{ $paneInicial === 'catalogos' ? ' is-active' : '' }}" id="pane-catalogos" role="tabpanel" data-pane="catalogos">
                <div class="seo-pane__head">
                    <h2>Catálogos de productos</h2>
                    <p>Todos los productos publicados, con variantes, ofertas y categorías, en el formato de Google y Meta. Se generan al momento en cada descarga: no hay que subir nada a mano.</p>
                </div>
                <div class="seo-card seo-rows">
                    @foreach($mpFeeds as [$nombre, $urlFeed, $ayuda])
                        <div class="seo-field">
                            <label>{{ $nombre }}</label>
                            <div class="seo-copy">
                                <input type="text" class="form-control seo-mono" value="{{ $urlFeed }}" readonly onclick="this.select()" aria-label="Enlace del catálogo para {{ $nombre }}">
                                <button type="button" class="seo-btn seo-btn--sm" data-copy="{{ $urlFeed }}">Copiar</button>
                                <a class="seo-btn seo-btn--sm seo-btn--ghost" href="{{ $urlFeed }}" target="_blank" rel="noopener">Abrir ↗</a>
                            </div>
                            <small>{{ $ayuda }}</small>
                        </div>
                    @endforeach
                    <small class="seo-muted">Para anunciar una sola tienda o categoría, añade <code>?tienda=subdominio</code> o <code>?categoria=ID</code> al enlace. Los enlaces ya armados están en <a href="{{ route('system.marketplace.feeds') }}">Catálogos por tienda y categoría</a>.</small>
                </div>
            </section>

            {{-- ═════════ 6. Historial ═════════ --}}
            <section class="seo-pane{{ $paneInicial === 'historial' ? ' is-active' : '' }}" id="pane-historial" role="tabpanel" data-pane="historial">
                <div class="seo-pane__head">
                    <h2>Historial de cambios</h2>
                    <p>Quién cambió píxeles, tokens, verificaciones o AdSense, y cuándo. Los tokens se muestran enmascarados.</p>
                </div>
                <div class="seo-card seo-card--flush">
                    @if(!empty($adsLog))
                        <div class="seo-table-wrap">
                            <table class="seo-table">
                                <thead><tr><th>Fecha</th><th>Quién</th><th>Campo</th><th>Acción</th><th>Valor</th></tr></thead>
                                <tbody>
                                @foreach($adsLog as $l)
                                    <tr>
                                        <td class="seo-nowrap">{{ \Carbon\Carbon::parse($l['when'])->format('d/m/Y H:i') }}</td>
                                        <td>{{ $l['who'] }}</td>
                                        <td>{{ $l['label'] }}</td>
                                        <td>{{ $l['action'] }}</td>
                                        <td class="seo-break">{{ $l['value'] ?? '—' }}@if($l['note'])<div class="seo-muted">{{ $l['note'] }}</div>@endif</td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>
                    @else
                        <p class="seo-muted seo-empty">Aún no hay cambios registrados.</p>
                    @endif
                </div>
            </section>
        </div>

        {{-- ═════════ Barra de guardado (un solo botón para todo) ═════════ --}}
        <div class="seo-savebar">
            <span class="seo-savebar__msg" id="saveMsg">Los cambios de todas las secciones se guardan juntos.</span>
            <button type="submit" class="seo-btn seo-btn--primary">Guardar cambios</button>
        </div>
    </form>
</div>
@endsection

@push('styles')
<style>
.seo-page {
    --s-bg: #f6f7f9; --s-card: #fff; --s-muted-bg: #f9fafb; --s-border: #e5e7eb;
    --s-text: #111827; --s-sub: #6b7280; --s-accent: #2563eb; --s-accent-ink: #fff;
    --s-ok: #15803d; --s-ok-bg: #dcfce7; --s-warn: #b45309; --s-warn-bg: #fef3c7;
    --s-err: #b91c1c; --s-err-bg: #fee2e2; --s-off: #9ca3af; --s-off-bg: #f3f4f6;
    color: var(--s-text); padding: 20px 16px 96px; max-width: 1240px; margin: 0 auto;
    font-size: 14px;
}
html.dark .seo-page {
    --s-bg: #0f1115; --s-card: #1a1d23; --s-muted-bg: #15181d; --s-border: #2b3038;
    --s-text: #e5e7eb; --s-sub: #9ca3af; --s-accent: #3b82f6;
    --s-ok: #4ade80; --s-ok-bg: rgba(34,197,94,.14); --s-warn: #fbbf24; --s-warn-bg: rgba(245,158,11,.14);
    --s-err: #f87171; --s-err-bg: rgba(239,68,68,.14); --s-off: #6b7280; --s-off-bg: #22262d;
}
.seo-page code { font-size: 12px; }

/* Cabecera */
.seo-head { display: flex; justify-content: space-between; align-items: flex-end; gap: 16px; flex-wrap: wrap; margin-bottom: 18px; }
.seo-back { font-size: 13px; color: var(--s-sub); text-decoration: none; }
.seo-back:hover { color: var(--s-accent); }
.seo-title { font-size: 24px; font-weight: 700; margin: 4px 0 4px; letter-spacing: -.01em; color: var(--s-text); }
.seo-sub { margin: 0; color: var(--s-sub); max-width: 680px; line-height: 1.5; }

/* Avisos */
.seo-alert { border-radius: 10px; padding: 10px 14px; margin-bottom: 12px; line-height: 1.5; border: 1px solid transparent; }
.seo-alert ul { margin: 4px 0 0 18px; padding: 0; }
.seo-alert--ok { background: var(--s-ok-bg); color: var(--s-ok); }
.seo-alert--err { background: var(--s-err-bg); color: var(--s-err); }
.seo-alert--warn { background: var(--s-warn-bg); color: var(--s-warn); }
.seo-alert a { color: inherit; text-decoration: underline; }

/* Resumen */
.seo-stats { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; margin-bottom: 20px; }
.seo-stat { position: relative; text-align: left; background: var(--s-card); border: 1px solid var(--s-border); border-radius: 12px; padding: 14px 16px; cursor: pointer; display: flex; flex-direction: column; gap: 4px; transition: border-color .15s; color: var(--s-text); }
.seo-stat:hover { border-color: var(--s-accent); }
.seo-stat__k { font-size: 12px; color: var(--s-sub); }
.seo-stat__v { font-size: 16px; font-weight: 600; }
.seo-stat .seo-dot { position: absolute; top: 16px; right: 16px; }

.seo-dot { width: 8px; height: 8px; border-radius: 50%; display: inline-block; flex-shrink: 0; background: var(--s-off); }
.seo-dot--ok { background: var(--s-ok); } .seo-dot--warn { background: var(--s-warn); }

/* Layout con navegación lateral */
.seo-layout { display: grid; grid-template-columns: 230px minmax(0, 1fr); gap: 24px; align-items: start; }
.seo-nav { position: sticky; top: 76px; display: flex; flex-direction: column; gap: 2px; }
.seo-nav__item { display: flex; justify-content: space-between; align-items: center; gap: 8px; padding: 9px 12px; border-radius: 8px; color: var(--s-sub); text-decoration: none; font-weight: 500; }
.seo-nav__item:hover { background: var(--s-off-bg); color: var(--s-text); text-decoration: none; }
.seo-nav__item.is-active { background: var(--s-card); color: var(--s-text); box-shadow: inset 3px 0 0 var(--s-accent), 0 0 0 1px var(--s-border); }

.seo-pane { display: none; }
.seo-pane.is-active { display: block; }
.seo-pane__head { margin-bottom: 14px; }
.seo-pane__head h2 { font-size: 18px; font-weight: 700; margin: 0 0 4px; color: var(--s-text); }
.seo-pane__head p { margin: 0; color: var(--s-sub); line-height: 1.5; max-width: 720px; }

/* Tarjetas */
.seo-card { background: var(--s-card); border: 1px solid var(--s-border); border-radius: 12px; padding: 18px; margin-bottom: 14px; }
.seo-card--muted { background: var(--s-muted-bg); }
.seo-card--flush { padding: 0; overflow: hidden; }
.seo-card__head { display: flex; justify-content: space-between; align-items: center; gap: 12px; margin-bottom: 14px; }
.seo-h3 { font-size: 15px; font-weight: 700; margin: 0 0 12px; color: var(--s-text); }
.seo-card__head .seo-h3 { margin: 0; }
.seo-split { display: grid; grid-template-columns: minmax(0, 1fr) 360px; gap: 14px; align-items: start; }
.seo-split > .seo-card { margin-bottom: 0; }
.seo-grid2 { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 0 16px; }
.seo-rows > * + * { margin-top: 14px; }

/* Campos */
.seo-field { margin-bottom: 16px; }
.seo-field:last-child { margin-bottom: 0; }
.seo-grid2 .seo-field { margin-bottom: 16px; }
.seo-field label { display: flex; align-items: center; gap: 8px; font-weight: 600; margin-bottom: 6px; color: var(--s-text); }
.seo-field small, .seo-rows > small { display: block; margin-top: 5px; color: var(--s-sub); font-size: 12.5px; line-height: 1.45; }
.seo-page .form-control { border-radius: 8px; border-color: var(--s-border); background: var(--s-card); color: var(--s-text); }
.seo-page .form-control:focus { border-color: var(--s-accent); box-shadow: 0 0 0 3px rgba(37,99,235,.15); }
.seo-mono { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 13px !important; }
.seo-opt { font-weight: 400; font-size: 12px; color: var(--s-sub); }
.seo-count { margin-left: auto; font-weight: 400; font-size: 12px; color: var(--s-sub); font-variant-numeric: tabular-nums; }
.seo-count.is-over { color: var(--s-warn); }
.seo-muted { color: var(--s-sub); }
.seo-ok { color: var(--s-ok) !important; } .seo-warn { color: var(--s-warn) !important; }
.seo-field--test { border-top: 1px dashed var(--s-border); padding-top: 14px; margin-top: 2px; }
.seo-field--test.is-on { background: var(--s-warn-bg); border: 1px solid var(--s-warn); border-radius: 10px; padding: 12px; }

/* Filas de verificación */
.seo-row { display: grid; grid-template-columns: 260px minmax(0, 1fr); gap: 16px; align-items: center; padding-bottom: 14px; border-bottom: 1px solid var(--s-border); }
.seo-row__meta { display: flex; flex-direction: column; align-items: flex-start; gap: 3px; }
.seo-row__meta label { font-weight: 600; margin: 0; }
.seo-row__meta .seo-muted { font-size: 12px; }

/* Pills */
.seo-pill { display: inline-flex; align-items: center; font-size: 11.5px; font-weight: 600; padding: 2px 9px; border-radius: 999px; white-space: nowrap; background: var(--s-off-bg); color: var(--s-sub); }
.seo-pill--ok { background: var(--s-ok-bg); color: var(--s-ok); }
.seo-pill--warn { background: var(--s-warn-bg); color: var(--s-warn); }

/* Interruptor */
.seo-switch { padding: 14px 18px; }
.seo-toggle { display: flex; align-items: flex-start; gap: 12px; cursor: pointer; margin: 0; font-weight: 400; }
.seo-toggle input { position: absolute; opacity: 0; width: 1px; height: 1px; }
.seo-toggle__track { flex-shrink: 0; width: 40px; height: 22px; border-radius: 999px; background: var(--s-off); position: relative; transition: background .15s; margin-top: 1px; }
.seo-toggle__track::after { content: ""; position: absolute; top: 3px; left: 3px; width: 16px; height: 16px; border-radius: 50%; background: #fff; transition: transform .15s; }
.seo-toggle input:checked + .seo-toggle__track { background: var(--s-ok); }
.seo-toggle input:checked + .seo-toggle__track::after { transform: translateX(18px); }
.seo-toggle input:focus-visible + .seo-toggle__track { outline: 2px solid var(--s-accent); outline-offset: 2px; }

/* Vista previa OG */
.seo-og { border: 1px solid var(--s-border); border-radius: 10px; overflow: hidden; background: var(--s-card); }
.seo-og img, .seo-og__noimg { width: 100%; aspect-ratio: 1.91 / 1; object-fit: cover; display: flex; align-items: center; justify-content: center; background: var(--s-off-bg); color: var(--s-sub); }
.seo-og__body { padding: 10px 12px; }
.seo-og__url { font-size: 11px; color: var(--s-sub); text-transform: uppercase; letter-spacing: .03em; }
.seo-og__title { font-weight: 700; font-size: 14px; line-height: 1.3; margin-top: 2px; }
.seo-og__desc { font-size: 12.5px; color: var(--s-sub); line-height: 1.4; margin-top: 3px; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
.seo-kv { display: grid; grid-template-columns: auto 1fr; gap: 4px 12px; margin: 14px 0 0; font-size: 12.5px; }
.seo-kv dt { font-weight: 400; color: var(--s-sub); }
.seo-kv dd { margin: 0; text-align: right; font-weight: 600; }

.seo-note { margin-top: 14px; padding: 12px 14px; border-radius: 10px; border: 1px solid var(--s-border); background: var(--s-card); font-size: 12.5px; line-height: 1.5; color: var(--s-text); }
.seo-note--warn { background: var(--s-warn-bg); border-color: transparent; color: var(--s-warn); }
.seo-steps { margin: 6px 0 0 18px; padding: 0; }
.seo-steps li + li { margin-top: 4px; }
.seo-actions { display: flex; flex-wrap: wrap; gap: 8px; margin: 8px 0; }

/* Copiar */
.seo-copy { display: flex; gap: 8px; }
.seo-copy .form-control { flex: 1; min-width: 0; }

/* Botones */
.seo-btn { display: inline-flex; align-items: center; justify-content: center; gap: 6px; border: 1px solid var(--s-accent); background: var(--s-accent); color: var(--s-accent-ink); border-radius: 8px; padding: 8px 16px; font-weight: 600; font-size: 14px; text-decoration: none; cursor: pointer; white-space: nowrap; line-height: 1.2; }
.seo-btn:hover { filter: brightness(1.08); color: var(--s-accent-ink); text-decoration: none; }
.seo-btn--ghost { background: transparent; color: var(--s-text); border-color: var(--s-border); }
.seo-btn--ghost:hover { color: var(--s-accent); border-color: var(--s-accent); filter: none; }
.seo-btn--sm { padding: 6px 12px; font-size: 13px; }
.seo-btn--primary { padding: 10px 22px; }

/* Tabla */
.seo-table-wrap { overflow-x: auto; }
.seo-table { width: 100%; border-collapse: collapse; font-size: 13px; }
.seo-table th { text-align: left; font-weight: 600; font-size: 12px; color: var(--s-sub); padding: 10px 14px; background: var(--s-muted-bg); border-bottom: 1px solid var(--s-border); }
.seo-table td { padding: 10px 14px; border-bottom: 1px solid var(--s-border); vertical-align: top; }
.seo-table tr:last-child td { border-bottom: 0; }
.seo-nowrap { white-space: nowrap; }
.seo-break { word-break: break-all; }
.seo-empty { padding: 18px; margin: 0; }

/* Barra de guardado */
.seo-savebar { grid-column: 1 / -1; position: sticky; bottom: 0; z-index: 5; display: flex; justify-content: flex-end; align-items: center; gap: 16px; padding: 12px 16px; margin: 4px -16px -96px; background: var(--s-card); border-top: 1px solid var(--s-border); box-shadow: 0 -4px 16px rgba(0,0,0,.05); }
.seo-savebar__msg { color: var(--s-sub); font-size: 13px; }
.seo-savebar.is-dirty .seo-savebar__msg { color: var(--s-warn); font-weight: 600; }

/* Responsive */
@media (max-width: 1100px) {
    .seo-split { grid-template-columns: 1fr; }
    .seo-stats { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@media (max-width: 860px) {
    .seo-layout { grid-template-columns: 1fr; gap: 14px; }
    .seo-nav { position: static; flex-direction: row; overflow-x: auto; gap: 6px; padding-bottom: 4px; scrollbar-width: none; }
    .seo-nav__item { flex-shrink: 0; border: 1px solid var(--s-border); background: var(--s-card); }
    .seo-nav__item.is-active { box-shadow: none; border-color: var(--s-accent); color: var(--s-accent); }
    .seo-grid2, .seo-row { grid-template-columns: 1fr; }
    .seo-row { gap: 8px; }
}
@media (max-width: 520px) {
    .seo-stats { grid-template-columns: 1fr 1fr; gap: 8px; }
    .seo-stat { padding: 12px; }
    .seo-stat__v { font-size: 14px; }
    .seo-copy { flex-wrap: wrap; }
    .seo-copy .form-control { flex-basis: 100%; }
    .seo-savebar__msg { display: none; }
    .seo-savebar .seo-btn--primary { width: 100%; }
}
</style>
@endpush

@push('scripts')
{{--
    OJO: el layout del SuperAdmin monta Vue sobre #main-wrapper DESPUÉS de este
    script y reconstruye todo el contenido: cualquier listener puesto en un
    elemento de la página se pierde (las pestañas no abrían, 2026-12-07).
    Por eso todo escucha en `document` (delegación) y el estado inicial se
    aplica también cuando la página terminó de cargar, buscando los nodos cada vez.
--}}
<script>
(function () {
    var PANE_ERROR = @json($paneError);
    var dirty = false, sending = false, defaults = null;
    var $ = function (s) { return document.querySelector(s); };
    var $$ = function (s) { return Array.prototype.slice.call(document.querySelectorAll(s)); };

    function show(id, push) {
        var panes = $$('.seo-pane');
        if (!panes.length) return;
        var ids = panes.map(function (p) { return p.getAttribute('data-pane'); });
        if (ids.indexOf(id) < 0) id = ids[0];
        panes.forEach(function (p) { p.classList.toggle('is-active', p.getAttribute('data-pane') === id); });
        $$('.seo-nav__item').forEach(function (a) {
            var on = a.getAttribute('data-tab') === id;
            a.classList.toggle('is-active', on);
            a.setAttribute('aria-selected', on ? 'true' : 'false');
        });
        if (push && history.replaceState) history.replaceState(null, '', '#' + id);
    }

    function counters() {
        $$('[data-count-for]').forEach(function (c) {
            var f = document.getElementById(c.getAttribute('data-count-for'));
            if (!f) return;
            var ideal = +c.getAttribute('data-ideal'), n = f.value.length;
            c.textContent = n + ' / ' + ideal;
            c.classList.toggle('is-over', n > ideal);
        });
    }

    function init() {
        if (!$('.seo-pane')) return;
        if (!defaults) defaults = { title: ($('#ogTitle') || {}).textContent || '', desc: ($('#ogDesc') || {}).textContent || '' };
        // Vue puede haber re-montado sin la clase: se vuelve a abrir la que toca.
        var want = PANE_ERROR || location.hash.replace('#', '');
        if (!$('.seo-pane.is-active') || (want && !$('.seo-pane.is-active[data-pane="' + want + '"]') && !init.done)) show(want, false);
        init.done = true;
        counters();
    }

    // Pestañas laterales, tarjetas del resumen, enlaces internos y «Copiar».
    document.addEventListener('click', function (e) {
        var t = e.target && e.target.closest ? e.target.closest('[data-tab], [data-go], [data-copy]') : null;
        if (!t || !t.closest('.seo-page')) return;

        if (t.hasAttribute('data-copy')) {
            var txt = t.getAttribute('data-copy');
            var done = function () { var x = t.textContent; t.textContent = '¡Copiado!'; setTimeout(function () { t.textContent = x; }, 1500); };
            if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(txt).then(done, function () { window.prompt('Copia el enlace:', txt); });
            else window.prompt('Copia el enlace:', txt);
            return;
        }

        e.preventDefault();
        show(t.getAttribute('data-tab') || t.getAttribute('data-go'), true);
        if (t.hasAttribute('data-go')) {
            var lay = $('.seo-layout');
            lay && lay.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    });
    window.addEventListener('hashchange', function () { show(location.hash.replace('#', ''), false); });

    // Contadores, vista previa en vivo y aviso de cambios sin guardar.
    function onEdit(e) {
        var f = e.target;
        if (!f || !f.closest || !f.closest('#seoForm')) return;
        init();

        if (f.hasAttribute('data-preview')) {
            var isT = f.getAttribute('data-preview') === 'title';
            var el = $(isT ? '#ogTitle' : '#ogDesc');
            if (el) el.textContent = f.value.trim() || (isT ? defaults.title : defaults.desc);
        }
        if (f.id === 'f_og_img' && f.files && f.files[0]) {
            var cur = $('#ogImg'), nu = document.createElement('img');
            nu.id = 'ogImg'; nu.alt = 'Nueva imagen'; nu.src = URL.createObjectURL(f.files[0]);
            cur && cur.parentNode.replaceChild(nu, cur);
        }
        counters();

        if (!dirty) {
            dirty = true;
            var bar = $('.seo-savebar'), msg = $('#saveMsg');
            bar && bar.classList.add('is-dirty');
            if (msg) msg.textContent = 'Tienes cambios sin guardar.';
        }
    }
    document.addEventListener('input', onEdit);
    document.addEventListener('change', onEdit);
    document.addEventListener('submit', function (e) { if (e.target && e.target.id === 'seoForm') sending = true; }, true);
    window.addEventListener('beforeunload', function (e) { if (dirty && !sending) { e.preventDefault(); e.returnValue = ''; } });

    // Estado inicial: ahora, al terminar de cargar y otra vez por si Vue monta tarde.
    init();
    document.addEventListener('DOMContentLoaded', init);
    window.addEventListener('load', function () { init(); setTimeout(init, 300); setTimeout(init, 1500); });
})();
</script>
@endpush
