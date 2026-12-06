{{--
    Preconnect + preload de las primeras imagenes que se ven al abrir la pagina.

    Por que existe:
      Las fotos NO salen de ebaemy.com, salen del subdominio de cada tienda
      (carolayimport.ebaemy.com, lia.ebaemy.com, ...). Una home mezcla cinco
      origenes distintos, asi que la imagen mas grande del primer pliegue
      —la que Google mide como LCP— esperaba a que el navegador descubriera
      el <img>, abriera conexion y negociara TLS con ese subdominio: ~600 ms
      de regalo en movil antes del primer byte.

      Desde el <head> se adelantan dos cosas:
        - preconnect a los origenes de las primeras tarjetas (el handshake va
          en paralelo con la descarga del HTML). Limitado a 4: cada conexion
          abierta de mas tambien cuesta.
        - preload de la primera imagen, la candidata a LCP.

    El preload SOLO sirve si lo que se declara aqui coincide EXACTO con el
    <img> real; si no, la foto se descarga dos veces. De ahi $withSrcset: las
    tarjetas de la rejilla llevan srcset (partials/listing-card) y las del
    carrusel de ofertas no (partials/daily-offers).

    Vars esperadas:
      $items        paginador o coleccion de MarketplaceListing
      $withSrcset   bool — true solo si esos <img> llevan srcset/sizes
--}}
@php
    $plWithSrcset = $withSrcset ?? false;
    // Cuantas tarjetas se adelantan. Lighthouse (2026-12-05) midio como LCP
    // la 2.ª/3.ª tarjeta del primer carrusel (la mas grande pintada), no la
    // primera: precargar solo una dejaba 1,0-1,2 s de «Load Delay». Los
    // carruseles piden 3; la rejilla sigue con 1.
    $plCount = max(1, (int) ($preloadCount ?? 1));

    // Pagina 2 en adelante y las tandas del scroll infinito no pintan el
    // primer pliegue: adelantar ahi solo roba ancho de banda a lo que si se ve.
    $plPage1 = ! (is_object($items ?? null)
                  && method_exists($items, 'currentPage')
                  && $items->currentPage() > 1);

    $plOrigins = [];
    $plLcp     = null;
    $plLcps    = [];

    // OJO con `collect($items)`: si $items es un paginador, Collection le
    // llama a toArray() —es Arrayable— y lo que llega es el sobre entero,
    // {current_page, data, total, ...}, no los productos. Tomar los primeros
    // devuelve enteros y la primera iteracion revienta con «Attempt to read
    // property image_url on int». Eso dejo en 500 la busqueda, las categorias
    // y las paginas de tienda el 2026-10-08; la home no lo destapaba porque
    // ahi este partial recibe la coleccion de ofertas.
    //
    // Tampoco vale `$items->all()`: en el paginador `all()` no es un metodo
    // real, lo atiende __call, asi que `method_exists()` dice que no existe y
    // un fallback basado en eso se come la lista en silencio — el segundo
    // intento del mismo dia, esta vez sin error y sin precarga.
    //
    // Recorrer el objeto tal cual SI funciona en los dos casos: el paginador
    // es IteratorAggregate sobre su coleccion de elementos.
    $plVistos = 0;

    foreach (($plPage1 && is_iterable($items ?? null)) ? $items : [] as $plItem) {
        // Solo las primeras: mas abajo ya no hay primer pliegue que adelantar,
        // y cada conexion abierta de mas tambien cuesta.
        if ($plVistos >= 6 || (count($plOrigins) >= 4 && count($plLcps) >= $plCount)) {
            break;
        }
        $plVistos++;

        if (! is_object($plItem)) {
            continue;
        }

        $plPrimary = $plItem->primary_image_url ?? $plItem->image_url;
        if (! $plPrimary) {
            continue;
        }

        // Mismo criterio que la tarjeta: la miniatura de 512 solo vale cuando
        // se esta pintando la foto del padre (ver partials/listing-card).
        $plThumb = (! empty($plItem->thumb_image_url) && $plPrimary === $plItem->image_url)
            ? $plItem->thumb_image_url
            : null;
        // ...o la reducida de la foto de variante, igual que la tarjeta.
        if (! $plThumb && ! empty($plItem->primary_thumb_url) && $plPrimary === ($plItem->primary_image_url ?? null)) {
            $plThumb = $plItem->primary_thumb_url;
        }

        $plSrc = $plThumb ?: $plPrimary;

        if (count($plLcps) < $plCount) {
            $plLcps[] = ['src' => $plSrc, 'thumb' => $plThumb, 'primary' => $plPrimary];
        }
        $plLcp = $plLcps[0] ?? null;

        $plScheme = parse_url($plSrc, PHP_URL_SCHEME);
        $plHost   = parse_url($plSrc, PHP_URL_HOST);
        if ($plScheme && $plHost && ! in_array($plScheme . '://' . $plHost, $plOrigins, true)) {
            $plOrigins[] = $plScheme . '://' . $plHost;
        }
    }
@endphp

@push('preload')
    @foreach(array_slice($plOrigins, 0, 4) as $plOrigin)
        {{-- Sin `crossorigin`: las <img> se piden en modo no-CORS y van por
             OTRA conexión; con el atributo se abría una que las fotos no usaban. --}}
        <link rel="preconnect" href="{{ $plOrigin }}">
    @endforeach
    @foreach($plLcps as $plLcp)
        <link rel="preload" as="image" fetchpriority="high"
              href="{{ $plLcp['src'] }}"
              @if($plWithSrcset && $plLcp['thumb'])
                  @php $plCard = \App\Services\Marketplace\ImageVariantUrl::sibling($plLcp['thumb'], ['_card']); @endphp
                  imagesrcset="{{ $plCard ? $plCard . ' 384w, ' : '' }}{{ $plLcp['thumb'] }} 512w, {{ $plLcp['primary'] }} 1080w"
                  imagesizes="(max-width: 640px) 48vw, 260px"
              @endif>
    @endforeach
@endpush
