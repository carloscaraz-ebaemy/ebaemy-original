{{--
    Hoja «✓ Agregado al carrito» (celular, ≤ 899 px). Rediseño del carrito
    2026-12-05. Se abre con el evento `mp:cart-added` que disparan el «+» de
    las tarjetas (marketplace-ui.js) y «Añadir al carrito» de la ficha. Trae
    la línea agregada y hasta 3 productos de la misma tienda (mismo envío),
    que POST /marketplace/cart devuelve en `suggestions`.
    En computadora no se usa: allí sigue el aviso breve de siempre.
--}}
<div class="mp-added" id="mpAdded" hidden>
    <div class="mp-added__dim" data-added-close></div>
    <div class="mp-added__sheet" role="dialog" aria-modal="true" aria-labelledby="mpAddedTitle">
        <span class="mp-added__grab" aria-hidden="true"></span>
        <div class="mp-added__ok">
            <img src="" alt="" data-added-img hidden>
            <div>
                <strong id="mpAddedTitle">✓ Agregado al carrito</strong>
                <span data-added-name></span>
            </div>
        </div>
        <div class="mp-added__btns">
            <button type="button" class="mp-added__b1" data-added-close>Seguir comprando</button>
            <a href="{{ route('marketplace.cart') }}" class="mp-added__b2">Ver carrito <span data-added-count></span></a>
        </div>
        <div class="mp-added__more" data-added-more hidden>
            <p>De la misma tienda, en el mismo envío</p>
            <div class="mp-added__grid" data-added-grid></div>
        </div>
    </div>
</div>

<style>
.mp-added { display: none; }
@media (max-width: 899px) {
    .mp-added:not([hidden]) { display: block; position: fixed; inset: 0; z-index: 1400; }
    .mp-added__dim { position: absolute; inset: 0; background: rgba(15, 31, 29, .45); }
    .mp-added__sheet {
        position: absolute; left: 0; right: 0; bottom: 0;
        background: #fff; border-radius: 18px 18px 0 0;
        padding: 10px max(16px, env(safe-area-inset-right, 0px)) calc(16px + env(safe-area-inset-bottom, 0px)) max(16px, env(safe-area-inset-left, 0px));
        animation: mpAddedUp .22s ease-out;
    }
    @keyframes mpAddedUp { from { transform: translateY(100%); } to { transform: none; } }
    .mp-added__grab { display: block; width: 38px; height: 4px; border-radius: 4px; background: #d5dedb; margin: 0 auto 12px; }
    .mp-added__ok { display: flex; align-items: center; gap: 12px; }
    .mp-added__ok img { width: 56px; height: 56px; border-radius: 10px; object-fit: contain; background: #fff; border: 1px solid #e6ebe9; flex: none; }
    .mp-added__ok strong { display: block; color: #15803d; font-size: 15px; }
    .mp-added__ok span { display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; font-size: 13px; color: #4b5563; }
    .mp-added__btns { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; margin-top: 14px; }
    .mp-added__b1, .mp-added__b2 {
        display: inline-flex; align-items: center; justify-content: center; min-height: 46px; border-radius: 12px;
        font: inherit; font-size: 14px; font-weight: 700; text-decoration: none; cursor: pointer;
    }
    .mp-added__b1 { background: #fff; color: var(--mp-primary, #0c7c75); border: 1.5px solid var(--mp-primary, #0c7c75); }
    .mp-added__b2 { background: var(--mp-primary, #0c7c75); color: #fff; border: 0; gap: 4px; }
    .mp-added__b2:hover { color: #fff; text-decoration: none; }
    .mp-added__more p { margin: 16px 0 8px; font-size: 13px; font-weight: 700; color: #111827; }
    .mp-added__grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px; }
    .mp-added__grid a { display: flex; flex-direction: column; gap: 4px; min-width: 0; text-decoration: none; color: #1f2937; border: 1px solid #eef0f3; border-radius: 12px; padding: 6px; }
    .mp-added__grid img { width: 100%; aspect-ratio: 1 / 1; object-fit: contain; border-radius: 8px; background: #f9fafb; }
    .mp-added__grid span { font-size: 11px; line-height: 1.25; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
    .mp-added__grid strong { font-size: 13px; }
}
@media (max-width: 899px) and (prefers-reduced-motion: reduce) { .mp-added__sheet { animation: none; } }
</style>

<script>
(function () {
    var box = document.getElementById('mpAdded');
    if (!box) return;
    var mq = window.matchMedia('(max-width: 899px)');
    var lastFocus = null;
    function close() {
        box.hidden = true;
        document.documentElement.style.overflow = '';
        if (lastFocus && lastFocus.focus) lastFocus.focus({ preventScroll: true });
    }
    box.querySelectorAll('[data-added-close]').forEach(function (el) { el.addEventListener('click', close); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !box.hidden) close(); });

    window.addEventListener('mp:cart-added', function (e) {
        if (!mq.matches) return;
        var d = (e && e.detail) || {};
        var line = d.line || {};
        var img = box.querySelector('[data-added-img]');
        if (line.image_url) { img.src = line.image_url; img.hidden = false; } else { img.hidden = true; }
        var price = line.price != null ? ' · S/ ' + Number(line.price).toFixed(2) : '';
        box.querySelector('[data-added-name]').textContent = (line.title || '') + (line.variant_name ? ' (' + line.variant_name + ')' : '') + price;
        var n = d.summary && d.summary.count;
        box.querySelector('[data-added-count]').textContent = n ? '(' + n + ')' : '';
        var grid = box.querySelector('[data-added-grid]');
        grid.innerHTML = '';
        var sug = Array.isArray(d.suggestions) ? d.suggestions.slice(0, 3) : [];
        sug.forEach(function (s) {
            var a = document.createElement('a'); a.href = s.url;
            var im = document.createElement('img'); im.alt = ''; im.loading = 'lazy'; if (s.image) im.src = s.image;
            var t = document.createElement('span'); t.textContent = s.title;
            var p = document.createElement('strong'); p.textContent = 'S/ ' + Number(s.price).toFixed(2);
            a.appendChild(im); a.appendChild(t); a.appendChild(p);
            grid.appendChild(a);
        });
        box.querySelector('[data-added-more]').hidden = !sug.length;
        lastFocus = document.activeElement;
        box.hidden = false;
        document.documentElement.style.overflow = 'hidden';
        var b = box.querySelector('.mp-added__b2'); if (b) b.focus({ preventScroll: true });
    });
})();
</script>
