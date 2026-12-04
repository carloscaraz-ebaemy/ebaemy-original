{{--
    Reproductor «lite» de los videos de producto (2026-11-19).

    La página solo pinta una miniatura con ▶; el iframe del proveedor (que
    pesa cientos de KB y abre conexiones a terceros) se crea al TOCAR. Así el
    video nunca es el LCP ni resta PageSpeed (project_pagespeed_lcp_marketplace).

    Seguridad: el src viene del servidor ya armado desde el id validado
    (App\Services\Marketplace\VideoLink::embedUrl) y aquí se vuelve a
    comprobar contra la lista de prefijos permitidos antes de crear el iframe.

    window.mpVideoPlayer(src, opts) → el nodo (iframe o <video>) o null.
    Lo usan [data-mp-video] (ficha y bottom sheet) y el modal del inicio
    (partials/video-reels).
--}}

