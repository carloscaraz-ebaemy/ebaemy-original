{{--
    Armazón «como app» del marketplace en celular y tablet (≤ 899 px),
    tanda 1 del rediseño (2026-12-05). En computadora no cambia nada.

    - Cabecera compacta del color de la marca: logo, buscador redondo y
      favoritos en UNA fila + línea de envíos. Carrito y cuenta pasan a la
      barra inferior (partials/app-tabbar).
    - El botón «Categorías» del buscador se oculta: lo abre la pestaña
      Categorías de la barra inferior (sigue en el DOM, el drawer lo usa).

    Va después de marketplace.css / marketplace-ui.css / shell-styles para
    ganar sin !important salvo donde aquellos ya lo usan.
--}}
<style>
.mp-nav-ship { display: none; }

@media (max-width: 899px) {
    .mp-nav {
        background: var(--mp-primary, #0c7c75);
        box-shadow: 0 1px 0 rgba(0,0,0,.06);
    }
    .mp-nav-main {
        grid-template-columns: auto minmax(0, 1fr) auto;
        grid-template-areas: "logo search actions";
        gap: 8px;
        padding: 8px max(12px, env(safe-area-inset-right, 0px)) 4px max(12px, env(safe-area-inset-left, 0px));
    }
    .mp-logo { grid-area: logo; min-height: 40px; gap: 0; }
    .mp-logo > span:last-child { display: none; }
    .mp-logo-mark {
        width: 34px; height: 34px; font-size: 16px; border-radius: 10px;
        background: #fff; color: var(--mp-primary, #0c7c75);
        box-shadow: none;
    }

    .mp-search {
        grid-area: search;
        height: 40px;
        border: 0;
        border-radius: 999px;
        background: #fff;
        box-shadow: none;
    }
    .mp-search:focus-within { box-shadow: 0 0 0 3px rgba(255,255,255,.45); }
    .mp-search .mp-mega-toggle { display: none !important; }
    .mp-search-input-wrap { min-width: 0; }
    .mp-search-input {
        height: 40px;
        padding: 0 4px 0 16px;
        font-size: 16px; /* iOS no hace zoom con 16 px */
        border-radius: 999px 0 0 999px;
        background: transparent;
    }
    .mp-search-btn {
        width: 44px;
        border-radius: 0 999px 999px 0;
        background: #fff;
        color: var(--mp-primary, #0c7c75);
    }
    .mp-search-btn:hover { background: #fff; }

    .mp-nav-actions { grid-area: actions; gap: 0; }
    #mpCartNavLink, #mpAccountNavLink, #mpAccountMenu, #mpCouponNavLink { display: none !important; }
    #mpFavNavLink { color: #fff; padding: 8px; min-width: 40px; min-height: 40px; justify-content: center; }
    #mpFavNavLink:hover { background: rgba(255,255,255,.12); color: #fff; }

    .mp-nav-ship {
        display: flex; align-items: center; gap: 5px;
        padding: 0 max(14px, env(safe-area-inset-right, 0px)) 8px max(14px, env(safe-area-inset-left, 0px));
        color: rgba(255,255,255,.92);
        font-size: 12px; font-weight: 500; line-height: 1.2;
        white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
    }
    .mp-nav-ship svg { flex: none; }

    /* El botón flotante «🔥 Ofertas» se va: ahora es la pestaña Ofertas. */
    .mp-offers-fab { display: none !important; }
}
</style>
