{{-- ════════════════ Bottom sheet del detalle del producto (mobile) ════════════════
     En vez de navegar a /marketplace/item/{slug}, en mobile interceptamos
     el click en cada .mp-card y abrimos el detalle como bottom sheet
     deslizable. Carga el HTML del show.blade va AJAX con ?embed=1,
     extrae el <main> con DOMParser y lo inyecta en el panel. Re-ejecuta
     los <script> embebidos para que galera, variantes y carrito
     funcionen dentro del sheet. En desktop el click navega normal.

     Patrn: Instagram Shopping / TikTok Shop / Shopee.

     Renderizado UNA vez en marketplace/layout.blade.php  funciona en
     todas las vistas del marketplace (home, categora, ofertas, tienda,
     favoritos, etc.) sin duplicar markup.
--}}
<div id="mpProductSheet" class="mp-sheet" aria-hidden="true" role="dialog">
    <div class="mp-sheet__overlay" data-mpsheet-close></div>
    <div class="mp-sheet__panel" role="document">
        <div class="mp-sheet__grabber" data-mpsheet-close aria-label="Cerrar"></div>
        <div class="mp-sheet__topbar">
            <button type="button" class="mp-sheet__close" data-mpsheet-close aria-label="Cerrar">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
            </button>
            <div class="mp-sheet__title" id="mpSheetTitle">Producto</div>
            <a href="#" class="mp-sheet__expand" id="mpSheetExpand" target="_blank" rel="noopener" aria-label="Abrir en pgina completa">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M15 3h6v6"/><path d="M10 14L21 3"/><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/></svg>
            </a>
        </div>
        <div class="mp-sheet__body">
            <div class="mp-sheet__loader" id="mpSheetLoader">
                <div class="mp-sheet__spinner"></div>
                <div class="mp-sheet__loader-text">Cargando producto</div>
            </div>
            <div id="mpSheetContent" class="mp-sheet__content"></div>
        </div>
    </div>
</div>


