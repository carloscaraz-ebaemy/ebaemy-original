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

@media (max-width: 700px) {
    /* ── 3. Ofertas del día como carril en el inicio ── */
    .mp-offers-block { display: block; }
    .mp-offers-nav-btn, .mp-offers-collapse-btn { display: none !important; }
}
</style>
