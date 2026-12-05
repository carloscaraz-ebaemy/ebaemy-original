{{--
    Barra inferior «como app» (celular y tablet, ≤ 899 px). Tanda 1 del
    rediseño (2026-12-05).

    No sale en la ficha, el carrito ni el checkout: ahí manda su propia barra
    de compra (como en las apps, que esconden las pestañas al comprar).

    - Categorías abre el mismo drawer que el botón del buscador (#mpMegaToggle).
    - Ofertas abre el modal de ofertas del día si la página lo tiene (inicio);
      si no, lleva al listado de ofertas.
    - El número del carrito se copia del de la cabecera (#mpCartBadge), que es
      el que ya mantiene actualizado marketplace-ui.js.
--}}
@php
    $tabHide = request()->routeIs(
        'marketplace.item', 'marketplace.cart', 'marketplace.checkout',
        'marketplace.thanks', 'marketplace.order.confirmation', 'marketplace.payment.*'
    );
    $tabUser = auth('marketplace')->user();
    $tabOffers = request()->boolean('on_offer');
    $tabActive = match (true) {
        $tabOffers => 'ofertas',
        request()->routeIs('marketplace.index') && !request()->filled('q') => 'inicio',
        request()->routeIs('marketplace.category', 'marketplace.category_official', 'marketplace.stores', 'marketplace.tenant') => 'categorias',
        request()->routeIs('marketplace.account*', 'marketplace.login', 'marketplace.register', 'marketplace.favorites') => 'cuenta',
        default => null,
    };
@endphp
@unless($tabHide)
<nav class="mp-tabbar" aria-label="Navegación principal">
    <a href="{{ route('marketplace.index') }}" class="mp-tab {{ $tabActive === 'inicio' ? 'is-on' : '' }}" @if($tabActive === 'inicio') aria-current="page" @endif>
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 10.5 12 3l9 7.5V20a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z"/></svg>
        <span>Inicio</span>
    </a>
    <button type="button" class="mp-tab {{ $tabActive === 'categorias' ? 'is-on' : '' }}" data-mp-tab="categorias" aria-haspopup="true" aria-controls="mpMegaPanel">
        <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="3" width="7.5" height="7.5" rx="2"/><rect x="13.5" y="3" width="7.5" height="7.5" rx="2"/><rect x="3" y="13.5" width="7.5" height="7.5" rx="2"/><rect x="13.5" y="13.5" width="7.5" height="7.5" rx="2"/></svg>
        <span>Categorías</span>
    </button>
    <a href="{{ route('marketplace.index', ['on_offer' => 1]) }}" class="mp-tab {{ $tabActive === 'ofertas' ? 'is-on' : '' }}" data-mp-tab="ofertas" @if($tabActive === 'ofertas') aria-current="page" @endif>
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20.6 13.4 13.4 20.6a2 2 0 0 1-2.8 0L3 13V3h10l7.6 7.6a2 2 0 0 1 0 2.8z"/><circle cx="7.5" cy="7.5" r="1.6"/></svg>
        <span>Ofertas</span>
    </a>
    <a href="{{ route('marketplace.cart') }}" class="mp-tab" data-mp-tab="carrito">
        <span class="mp-tab__ico">
            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="9" cy="20" r="1.4"/><circle cx="18" cy="20" r="1.4"/><path d="M2.5 3.5h2.3l2.5 11.6a1.2 1.2 0 0 0 1.2.9h9.3a1.2 1.2 0 0 0 1.2-.9L21 7.5H6.2"/></svg>
            <span class="mp-tab__badge" id="mpTabCartBadge" hidden></span>
        </span>
        <span>Carrito</span>
    </a>
    <a href="{{ $tabUser ? route('marketplace.account') : route('marketplace.login') }}" class="mp-tab {{ $tabActive === 'cuenta' ? 'is-on' : '' }}" @if($tabActive === 'cuenta') aria-current="page" @endif>
        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></svg>
        <span>{{ $tabUser ? 'Cuenta' : 'Entrar' }}</span>
    </a>
</nav>

<style>
.mp-tabbar { display: none; }
@media (max-width: 899px) {
    .mp-tabbar {
        display: grid; grid-template-columns: repeat(5, 1fr);
        position: fixed; left: 0; right: 0; bottom: 0; z-index: 1100;
        height: calc(58px + env(safe-area-inset-bottom, 0px));
        padding: 0 env(safe-area-inset-right, 0px) env(safe-area-inset-bottom, 0px) env(safe-area-inset-left, 0px);
        background: #fff;
        border-top: 1px solid #e5ebe9;
        box-shadow: 0 -4px 16px rgba(15, 31, 29, .06);
    }
    .mp-tab {
        display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 3px;
        min-width: 0; height: 58px; padding: 0 2px;
        border: 0; background: none; cursor: pointer;
        color: #5f6f6c; font-family: inherit; font-size: 11px; font-weight: 600; line-height: 1.1; text-decoration: none;
        -webkit-tap-highlight-color: transparent;
    }
    .mp-tab > span:last-child { max-width: 100%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .mp-tab svg { width: 24px; height: 24px; fill: none; stroke: currentColor; stroke-width: 1.9; stroke-linecap: round; stroke-linejoin: round; }
    .mp-tab.is-on { color: var(--mp-primary, #0c7c75); }
    .mp-tab.is-on svg { stroke-width: 2.3; }
    .mp-tab:focus-visible { outline: 2px solid var(--mp-primary, #0c7c75); outline-offset: -4px; border-radius: 10px; }
    .mp-tab:active { transform: scale(.94); }
    .mp-tab__ico { position: relative; display: inline-flex; }
    .mp-tab__badge {
        position: absolute; top: -5px; right: -9px;
        min-width: 17px; height: 17px; padding: 0 4px; border-radius: 999px;
        background: #e11d48; color: #fff; font-size: 10px; font-weight: 700; line-height: 17px; text-align: center;
        border: 2px solid #fff; box-sizing: content-box;
    }

    /* «Ver carrito» flotante del listado: el carrito ya está en la barra. */
    .mp-mobile-actionbar { display: none !important; }
    /* Espacio para la barra y lo que flota encima de ella. */
    body { padding-bottom: calc(58px + env(safe-area-inset-bottom, 0px)); }
    .mp-ai { bottom: calc(70px + env(safe-area-inset-bottom, 0px)); right: 12px; }
    .mp-ai.is-open { bottom: calc(66px + env(safe-area-inset-bottom, 0px)); }
    .mp-consent { bottom: calc(58px + env(safe-area-inset-bottom, 0px)); padding-bottom: 10px; }
}
@media (max-width: 899px) and (prefers-reduced-motion: reduce) { .mp-tab:active { transform: none; } }
</style>

<script>
(function () {
    var bar = document.querySelector('.mp-tabbar');
    if (!bar) return;

    // Categorías: el mismo drawer que el botón del buscador.
    var cat = bar.querySelector('[data-mp-tab="categorias"]');
    var toggle = document.getElementById('mpMegaToggle');
    if (cat) {
        if (!toggle) { cat.hidden = true; }
        else cat.addEventListener('click', function () { toggle.click(); });
    }

    // Ofertas: en el inicio abre el modal del día (lo carga si hace falta).
    var off = bar.querySelector('[data-mp-tab="ofertas"]');
    if (off) off.addEventListener('click', function (e) {
        var fab = document.getElementById('mpOffersFab');
        if (window.mpOffersOpen) { e.preventDefault(); window.mpOffersOpen(); }
        else if (fab) { e.preventDefault(); fab.click(); }
    });

    // Número del carrito: copia el de la cabecera, que ya se mantiene al día.
    var src = document.getElementById('mpCartBadge');
    var dst = document.getElementById('mpTabCartBadge');
    function sync() {
        if (!src || !dst) return;
        var n = (src.textContent || '').trim();
        var visible = n && n !== '0' && src.style.display !== 'none';
        dst.textContent = n;
        dst.hidden = !visible;
        var link = dst.closest('a');
        if (link) link.setAttribute('aria-label', visible ? 'Carrito, ' + n + ' productos' : 'Carrito');
    }
    sync();
    if (src && window.MutationObserver) {
        new MutationObserver(sync).observe(src, { childList: true, characterData: true, subtree: true, attributes: true, attributeFilter: ['style'] });
    }
})();
</script>
@endunless
