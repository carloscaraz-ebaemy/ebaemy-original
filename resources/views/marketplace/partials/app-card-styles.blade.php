{{--
    Tanda 2 del rediseño «como app» (2026-12-05), solo celular/tablet:

    1. Tarjeta de producto: el «+» pasa a la esquina inferior derecha de la
       FOTO (antes iba al lado del precio y en tarjetas angostas tapaba el
       «-60%»). El precio queda solo, grande, con el anterior debajo. El
       «-X%» del cuerpo se oculta porque la insignia de la foto ya lo dice.
       Se ubica con unidades de contenedor (100cqw = alto de la foto
       cuadrada); sin soporte, el botón se queda donde estaba.
    2. «Compra por categoría» en burbujas: círculo con foto y nombre en dos
       líneas, sin cortar («Niños y b…»).
    3. «Ofertas del día» vuelve a verse en el inicio del celular como carril.
--}}
<style>
@media (max-width: 899px) {
    /* ── 1. Tarjeta ── */
    .mp-card {
        border-radius: 12px;
        border-color: transparent;
        box-shadow: 0 1px 2px rgba(15, 31, 29, .07);
    }
    .mp-card:hover { transform: none; box-shadow: 0 1px 2px rgba(15, 31, 29, .07); border-color: transparent; }
    .mp-card:hover .mp-card-img img { transform: none; }
    .mp-card-body { padding: 8px 10px 10px; gap: 3px; }
    .mp-card-title { font-size: 12.5px; line-height: 1.3; min-height: 2.6em; color: #1b2a28; }
    .mp-card-price-row { display: block; }
    .mp-card-price-info { display: flex; flex-direction: column; align-items: flex-start; gap: 1px; }
    .mp-card-price-lead { gap: 4px; }
    .mp-card-price { font-size: 16px; font-weight: 800; letter-spacing: -.01em; }
    .mp-card-price-prefix { font-size: 10px; margin: 0; }
    .mp-card-price-old { margin-left: 0; font-size: 11.5px; }
    .mp-card-saving-line { display: none !important; }
    .mp-card-img .mp-badge, .mp-card-badges .mp-badge { font-size: 10.5px; padding: 3px 6px; border-radius: 6px; }

    @supports (container-type: inline-size) {
        .mp-card { container-type: inline-size; }
        /* La insignia roja de la foto ya muestra el -X%. */
        .mp-card-price-pct { display: none; }
        .mp-card-quickadd {
            position: absolute;
            right: 8px;
            top: calc(100cqw - 42px);
            z-index: 3;
            width: 34px; height: 34px;
            box-shadow: 0 2px 8px rgba(12, 124, 117, .35);
        }
        .mp-card-quickadd svg { width: 17px; height: 17px; }
        .mp-card-quickadd.is-detail { background: rgba(17, 28, 26, .82); }
    }

    /* ── 2. Categorías en burbujas ── */
    .mp-shopcats__rail { --mp-shopcat-gap: 4px; padding-bottom: 8px; }
    .mp-shopcats__item { flex: 0 0 76px; }
    .mp-shopcat {
        background: none; border: 0; box-shadow: none; padding: 0;
        align-items: center; text-align: center; gap: 6px;
    }
    .mp-shopcat:hover { transform: none; box-shadow: none; }
    .mp-shopcat__img {
        width: 62px; height: 62px; margin: 0 auto;
        border-radius: 50%; overflow: hidden;
        background: #fff; box-shadow: 0 0 0 1px #e3e9e7;
        aspect-ratio: auto;
    }
    .mp-shopcat__img img { width: 100%; height: 100%; object-fit: cover; }
    .mp-shopcat__name {
        display: -webkit-box;
        font-size: 11.5px; font-weight: 600; line-height: 1.2; color: #1b2a28;
        white-space: normal; overflow: hidden; text-overflow: clip;
        -webkit-line-clamp: 2; -webkit-box-orient: vertical;
        padding: 0 2px;
    }
    .mp-shopcat__count { display: none; }
}

/* ── Barra «Comprar varias a la vez» (listado de ofertas) ──
   Tiene `hidden` hasta que se elige algo, pero su `display:flex` le ganaba
   y salía siempre «0 seleccionados». Con la barra inferior, va encima. */
.mp-bulk-bar[hidden] { display: none !important; }
/* La casilla de selección iba arriba a la izquierda, encima de la insignia
   de descuento. Pasa a la derecha, donde estaba el corazón (que en este modo
   sobra, igual que el «+», que ya se ocultaba). */
.mp-bulk-mode .mp-card-fav { display: none !important; }
.mp-bulk-mode .mp-card::before { left: auto; right: 10px; }
.mp-bulk-mode .mp-card.is-bulk-selected::after { left: auto; right: 20px; }
@media (max-width: 899px) {
    .mp-bulk-bar {
        bottom: calc(58px + env(safe-area-inset-bottom, 0px));
        padding: 10px 12px; gap: 8px; z-index: 1095;
        border-radius: 14px 14px 0 0;
    }
    .mp-bulk-bar__info { font-size: 13px; }
    .mp-bulk-bar__actions { width: 100%; }
    .mp-bulk-bar__clear { flex: none; }
    .mp-bulk-bar__add { flex: 1; min-height: 44px; }
}

/* ── 4. Fila de chips de resultados y categorías (tanda 3) ── */
.mp-chipbar { display: none; }
@media (max-width: 768px) {
    .mp-chipbar {
        display: flex; gap: 8px; align-items: center;
        position: sticky; top: 74px; z-index: 40;
        margin: -4px calc(-1 * clamp(12px, 3vw, 24px)) 10px;
        padding: 8px clamp(12px, 3vw, 24px);
        background: var(--mp-bg, #f4f6f5);
        overflow-x: auto; overscroll-behavior-x: contain;
        scrollbar-width: none;
        -webkit-mask-image: linear-gradient(to right, #000 calc(100% - 24px), transparent);
                mask-image: linear-gradient(to right, #000 calc(100% - 24px), transparent);
    }
    .mp-chipbar::-webkit-scrollbar { display: none; }
    .mp-chip {
        flex: none; position: relative;
        display: inline-flex; align-items: center; gap: 5px;
        min-height: 36px; padding: 0 13px; margin: 0;
        border-radius: 999px; border: 1px solid #d9e2df; background: #fff;
        color: #1b2a28; font: inherit; font-size: 13px; font-weight: 600; line-height: 1;
        text-decoration: none; white-space: nowrap; cursor: pointer;
        -webkit-tap-highlight-color: transparent;
    }
    .mp-chip:hover { color: #1b2a28; text-decoration: none; }
    .mp-chip.is-on { background: var(--mp-primary, #0c7c75); border-color: var(--mp-primary, #0c7c75); color: #fff; }
    .mp-chip:focus-visible { outline: 2px solid var(--mp-primary, #0c7c75); outline-offset: 2px; }
    .mp-chip--sort select {
        position: absolute; inset: 0; width: 100%; height: 100%;
        opacity: 0; border: 0; font-size: 16px; cursor: pointer;
        -webkit-appearance: none; appearance: none;
    }
    .mp-chip--sort select:focus-visible { opacity: 0; }
    .mp-chip--sort:focus-within { outline: 2px solid var(--mp-primary, #0c7c75); outline-offset: 2px; }

    /* Filtros activos: sin el cuadro «FILTROS:», solo la fila de píldoras. */
    .mp-active-filters { background: none; border: 0; padding: 0; margin: 0 0 10px; box-shadow: none; }
    .mp-active-filters__label { display: none; }
    .mp-active-filters .mp-pill--chip { display: none; }
    .mp-active-filters:not(:has(.mp-pill:not(.mp-pill--chip))) { display: none; }
    .mp-active-filters__clear {
        border: 0; background: none; padding: 6px 4px; min-height: 0;
        font-size: 12.5px; font-weight: 700; color: #b91c1c; width: auto;
    }
}

/* ── 5. Ficha del producto «como app» (tanda 3) ──
   Foto a todo el ancho, precio y nombre primero, y la barra de compra
   (WhatsApp · Agregar · Comprar ahora) siempre visible. El `body` delante
   sube la especificidad sobre mp-show.css, que se carga después. */
@media (max-width: 767px) {
    body .mp-breadcrumb:has(+ .mp-detail) { display: none; }
    body .mp-container:has(> .mp-detail) { padding-top: 0; }
    body .mp-detail {
        margin: 0 calc(-1 * clamp(12px, 3vw, 24px));
        padding: 0; gap: 0;
        border: 0; border-radius: 0; box-shadow: none; background: transparent;
    }
    body .mp-detail .mp-gallery { background: #fff; gap: 8px; padding-bottom: 10px; }
    body .mp-detail .mp-gallery-main { border: 0; border-radius: 0; }
    body .mp-detail .mp-gallery-thumbs { padding: 0 12px; gap: 6px; }
    body .mp-detail .mp-gallery-thumb { width: 56px; height: 56px; flex: 0 0 56px; border-radius: 10px; }
    body .mp-detail-info {
        display: flex; flex-direction: column;
        background: #fff; margin-top: 8px; padding: 14px 14px 18px;
    }
    body .mp-detail-info > .mp-price-box { order: -2; margin-bottom: 10px; }
    body .mp-detail-info > div:has(> h1) { order: -1; }
    body .mp-detail-info > .mp-shop-link { align-self: flex-start; }

    body .mp-mobile-sticky-cta {
        display: flex !important; transform: none !important;
        gap: 8px; padding: 8px 10px calc(8px + env(safe-area-inset-bottom, 0px));
    }
    body .mp-mobile-sticky-cta__info { display: none; }
    .mp-sticky-wa {
        flex: none; width: 46px; height: 46px; border-radius: 12px;
        display: grid; place-items: center;
        border: 1.5px solid #16a34a; background: #fff; color: #15803d;
        cursor: pointer; padding: 0;
    }
    .mp-sticky-wa--chat { border-color: #d9e2df; color: #1b2a28; }
    body .mp-mobile-sticky-cta__btn {
        flex: 1 1 0; min-width: 0; min-height: 46px; padding: 0 10px; border-radius: 12px;
        background: #fff; color: var(--mp-primary, #0c7c75); border: 1.5px solid var(--mp-primary, #0c7c75);
        font-size: 14px;
    }
    body .mp-mobile-sticky-cta__btn:hover { background: #fff; }
    .mp-sticky-buy {
        flex: 1.25 1 0; min-width: 0; min-height: 46px; padding: 0 10px; border-radius: 12px;
        background: var(--mp-primary, #0c7c75); color: #fff; border: 0;
        font: inherit; font-size: 14px; font-weight: 700; cursor: pointer;
    }
    .mp-sticky-buy[hidden] { display: none; }
    .mp-sticky-buy:active, body .mp-mobile-sticky-cta__btn:active { transform: scale(.97); }
    body:has(.mp-mobile-sticky-cta) { padding-bottom: calc(64px + env(safe-area-inset-bottom, 0px)); }
    body:has(.mp-mobile-sticky-cta) .mp-ai { bottom: calc(76px + env(safe-area-inset-bottom, 0px)); }
    body:has(.mp-mobile-sticky-cta) .mp-consent { bottom: calc(64px + env(safe-area-inset-bottom, 0px)); }
}

@media (max-width: 700px) {
    /* ── 3. Ofertas del día como carril en el inicio ── */
    .mp-offers-block { display: block; }
    .mp-offers-nav-btn, .mp-offers-collapse-btn { display: none !important; }
}
</style>
