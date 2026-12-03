{{--
    «Ver más productos» + paginador visible (2026-12-03). Reemplaza el scroll
    infinito del inicio y se suma a categorías y tienda.

    Por qué no scroll infinito: cada tanda empujaba el pie (Contacto,
    Políticas, Libro de Reclamaciones, que por ley debe estar a la vista) y
    al volver de una ficha se perdía el lugar. Ahora la siguiente tanda solo
    se carga al tocar el botón; el paginador numerado queda debajo, visible
    para el comprador y rastreable para Google.

    Sin JS el botón es un enlace normal a la página siguiente.

    Vars: $listings (LengthAwarePaginator con withQueryString),
          $lmKeepUrl (bool, opcional): no tocar la URL al cargar más (el
          inicio con vitrina: ?page=2 ya no muestra la vitrina).
--}}
@php
    $lmTotal = $listings->total();
    $lmShown = min($listings->currentPage() * $listings->perPage(), $lmTotal);
@endphp
@if($listings->hasMorePages())
    <div class="mp-more" id="mpMore"
         data-next-url="{{ $listings->nextPageUrl() }}"
         data-keep-url="{{ !empty($lmKeepUrl) ? '1' : '0' }}">
        <p class="mp-more__count" id="mpMoreCount" aria-live="polite">
            Viendo <strong>{{ $lmShown }}</strong> de <strong>{{ $lmTotal }}</strong> productos
        </p>
        <div class="mp-more__bar" aria-hidden="true"><span style="width: {{ $lmTotal ? round($lmShown * 100 / $lmTotal) : 100 }}%"></span></div>
        <a class="mp-more__btn" id="mpMoreBtn" href="{{ $listings->nextPageUrl() }}" rel="next">
            <span class="mp-more__label">Ver más productos</span>
            <span class="mp-more__spin" aria-hidden="true"></span>
        </a>
    </div>
@endif

<div class="mp-pag">
    {{ $listings->links('pagination::bootstrap-4') }}
</div>

@once
@push('styles')
<style>
    .mp-more { display: flex; flex-direction: column; align-items: center; gap: 10px; margin: 26px auto 6px; max-width: 420px; text-align: center; }
    .mp-more__count { margin: 0; font-size: 14px; color: #475569; }
    .mp-more__count strong { color: #0f172a; }
    .mp-more__bar { width: 100%; max-width: 240px; height: 4px; border-radius: 999px; background: #e2e8f0; overflow: hidden; }
    .mp-more__bar span { display: block; height: 100%; background: #0c7c75; border-radius: inherit; transition: width .3s ease; }
    .mp-more__btn {
        display: inline-flex; align-items: center; justify-content: center; gap: 10px;
        width: 100%; min-height: 48px; padding: 0 22px; border-radius: 12px;
        border: 1.5px solid #0c7c75; background: #fff; color: #0c7c75;
        font-size: 15px; font-weight: 700; text-decoration: none; cursor: pointer;
        transition: background .15s ease, color .15s ease;
    }
    .mp-more__btn:hover, .mp-more__btn:focus-visible { background: #0c7c75; color: #fff; text-decoration: none; }
    .mp-more__btn:focus-visible { outline: 3px solid rgba(12,124,117,.35); outline-offset: 2px; }
    .mp-more__spin { display: none; width: 16px; height: 16px; border: 2px solid currentColor; border-right-color: transparent; border-radius: 50%; animation: mpMoreSpin .7s linear infinite; }
    .mp-more__btn.is-loading { pointer-events: none; opacity: .85; }
    .mp-more__btn.is-loading .mp-more__spin { display: inline-block; }
    @keyframes mpMoreSpin { to { transform: rotate(360deg); } }
    @media (prefers-reduced-motion: reduce) { .mp-more__spin { animation-duration: 2s; } .mp-more__bar span { transition: none; } }
    @media (min-width: 600px) { .mp-more__btn { width: auto; min-width: 280px; } }
</style>
@endpush

@push('scripts')
<script>
// «Ver más productos»: trae la página siguiente, anexa sus tarjetas a la
// rejilla y actualiza contador, botón y paginador con lo que trae la
// respuesta. La URL pasa a ?page=N (replaceState) para que, al volver de una
// ficha, se abra en esa tanda. Las tarjetas usan handlers delegados; lo
// demás se re-hidrata con 'mp:cards-appended'.
(function () {
    document.addEventListener('click', async function (e) {
        var btn = e.target.closest && e.target.closest('#mpMoreBtn');
        if (!btn || e.ctrlKey || e.metaKey || e.shiftKey || e.button === 1) return;
        var box  = document.getElementById('mpMore');
        var grid = document.querySelector('.mp-grid');
        if (!box || !grid || !window.fetch || !window.DOMParser) return;
        e.preventDefault();
        if (btn.classList.contains('is-loading')) return;

        var url = box.dataset.nextUrl;
        btn.classList.add('is-loading');
        btn.setAttribute('aria-busy', 'true');
        try {
            var resp = await fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
            if (!resp.ok) throw new Error('HTTP ' + resp.status);
            var doc = new DOMParser().parseFromString(await resp.text(), 'text/html');
            var newGrid = doc.querySelector('.mp-grid');
            if (!newGrid) throw new Error('sin rejilla');

            var before = grid.children.length;
            grid.insertAdjacentHTML('beforeend', newGrid.innerHTML);
            window.dispatchEvent(new CustomEvent('mp:cards-appended', { detail: { grid: grid } }));

            // Foco en la primera tarjeta nueva (teclado / lector de pantalla),
            // sin mover la pantalla.
            var first = grid.children[before];
            var link = first && first.querySelector('a[href]');
            if (link) link.focus({ preventScroll: true });

            var pag = document.querySelector('.mp-pag'), newPag = doc.querySelector('.mp-pag');
            if (pag && newPag) pag.innerHTML = newPag.innerHTML;

            var newBox = doc.getElementById('mpMore');
            if (newBox) {
                box.dataset.nextUrl = newBox.dataset.nextUrl;
                btn.href = newBox.dataset.nextUrl;
                var c = document.getElementById('mpMoreCount'), nc = newBox.querySelector('#mpMoreCount');
                if (c && nc) c.innerHTML = nc.innerHTML;
                var bar = box.querySelector('.mp-more__bar'), nbar = newBox.querySelector('.mp-more__bar');
                if (bar && nbar) bar.innerHTML = nbar.innerHTML;
            } else {
                box.remove();
            }

            if (box.dataset.keepUrl !== '1' && window.history && history.replaceState) {
                history.replaceState(history.state, '', url);
            }
        } catch (err) {
            // Sin red o respuesta rara: navegación normal a la página siguiente.
            window.location.href = url;
            return;
        } finally {
            btn.classList.remove('is-loading');
            btn.removeAttribute('aria-busy');
        }
    });
})();
</script>
@endpush
@endonce
