{{--
    Fila de confianza bajo el grid de productos (marketplace ofertas/home).
    Partial reutilizable: incluir con @include('marketplace.partials.grid-trust-row')
    debajo del grid en cualquier vista de listado que lo necesite (hoy: index).
    Self-contained: trae su markup + estilo. No es una card → no va en
    listing-card-styles.
--}}
{{-- tabindex: en móvil es una fila deslizable y con teclado hay que poder
     llegar a ella (axe scrollable-region-focusable). --}}
<div class="mp-grid-trust" role="list" tabindex="0" aria-label="Garantías de compra en el marketplace">
    <div class="mp-grid-trust__item" role="listitem">
        <span class="mp-grid-trust__icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="1" y="3" width="15" height="13" rx="1"/><path d="M16 8h4l3 4v4h-7V8z"/><circle cx="5.5" cy="18.5" r="2.5"/><circle cx="18.5" cy="18.5" r="2.5"/></svg>
        </span>
        <span class="mp-grid-trust__txt">
            <strong>Envíos a Lima y provincias</strong>
            <small>Costo y plazo según cada tienda</small>
        </span>
    </div>
    <div class="mp-grid-trust__item" role="listitem">
        <span class="mp-grid-trust__icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
        </span>
        <span class="mp-grid-trust__txt">
            <strong>Compra 100% segura</strong>
            <small>Protegemos tus datos</small>
        </span>
    </div>
    <div class="mp-grid-trust__item" role="listitem">
        <span class="mp-grid-trust__icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 18v-6a9 9 0 0 1 18 0v6"/><path d="M21 19a2 2 0 0 1-2 2h-1a2 2 0 0 1-2-2v-3a2 2 0 0 1 2-2h3zM3 19a2 2 0 0 0 2 2h1a2 2 0 0 0 2-2v-3a2 2 0 0 0-2-2H3z"/></svg>
        </span>
        <span class="mp-grid-trust__txt">
            <strong>Soporte 24/7</strong>
            <small>Te ayudamos siempre</small>
        </span>
    </div>
    <div class="mp-grid-trust__item" role="listitem">
        <span class="mp-grid-trust__icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><polyline points="9 11 12 14 16 9"/></svg>
        </span>
        <span class="mp-grid-trust__txt">
            <strong>Garantía de satisfacción</strong>
            <small>O te devolvemos tu dinero</small>
        </span>
    </div>
</div>


