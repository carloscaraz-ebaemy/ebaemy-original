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



@endonce
