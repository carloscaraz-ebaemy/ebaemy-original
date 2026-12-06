<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Hace cacheable el HTML público del marketplace para visitantes anónimos.
 *
 * Fase 3 de la auditoría (2026-12-06). El HTML de la home, categorías,
 * fichas, tiendas y legales es IDÉNTICO para cualquier anónimo (lo vigila
 * `marketplace:cache-check`): lo personal (ofertas por afinidad, vistos
 * recientemente, carrito, favoritos) lo pinta el navegador después. Así que
 * la respuesta puede guardarse en una caché compartida (nginx fastcgi_cache
 * hoy, Cloudflare mañana) y servirse sin tocar PHP (~120 ms menos por página
 * y ×20 de capacidad con el mismo servidor).
 *
 * Solo marca la respuesta como cacheable cuando:
 *   - es GET, 200 y HTML;
 *   - no hay nadie autenticado (comprador, admin, usuario de tienda);
 *   - la URL no lleva parámetros salvo `page` (una búsqueda `?q=` o un
 *     `?utm_*` son personales: afinidad y atribución);
 *   - el visitante no trae cookie de sesión (si la trae, la respuesta sigue
 *     privada; nginx tampoco la cachea ni la sirve de caché).
 *
 * Al cachear se QUITAN las cookies de la respuesta (si no, nginx no la
 * guarda y una caché compartida repartiría la sesión de uno a los demás).
 * La sesión se crea igual en la primera llamada JS (/marketplace/
 * personalizacion, /marketplace/csrf), que nunca se cachean.
 */
class MarketplacePublicCache
{
    /** Segundos que vive la copia en la caché compartida. */
    public const TTL = 300;

    public function handle(Request $request, Closure $next)
    {
        // Corre dos veces: como primer middleware del grupo `web` (la pasada
        // que puede quitar las cookies, porque ve la respuesta ya terminada) y
        // como alias de ruta `mp.cache` (la marca). La pasada exterior se
        // apunta en el request; la interior solo deja pasar.
        if ($request->attributes->has('mp_cache_outer')) {
            return $next($request);
        }
        $request->attributes->set('mp_cache_outer', true);

        $response = $next($request);

        if (!$this->routeMarked($request) || !$this->cacheable($request, $response)) {
            return $response;
        }

        $response->headers->remove('Set-Cookie');
        $response->headers->set('Cache-Control', 'public, max-age=0, s-maxage=' . self::TTL . ', stale-while-revalidate=600');
        // Lo que nginx (fastcgi_cache) obedece de forma explícita.
        $response->headers->set('X-Accel-Expires', (string) self::TTL);
        $response->headers->set('X-Mp-Cacheable', '1');

        return $response;
    }

    /** ¿La ruta lleva el alias `mp.cache`? Solo esas páginas se cachean. */
    private function routeMarked(Request $request): bool
    {
        $route = $request->route();
        if (!$route) {
            return false;
        }
        foreach ((array) $route->middleware() as $m) {
            if ($m === 'mp.cache') {
                return true;
            }
        }
        return false;
    }

    private function cacheable(Request $request, $response): bool
    {
        if (!$request->isMethod('GET') || !method_exists($response, 'getStatusCode') || $response->getStatusCode() !== 200) {
            return false;
        }
        $type = (string) $response->headers->get('Content-Type', '');
        if ($type !== '' && stripos($type, 'text/html') === false) {
            return false;
        }

        // Parámetros: solo `page`.
        $params = array_keys($request->query());
        if (array_diff($params, ['page'])) {
            return false;
        }

        // Nadie autenticado en ningún guard.
        foreach (['marketplace', 'admin', 'web'] as $guard) {
            try {
                if (Auth::guard($guard)->check()) {
                    return false;
                }
            } catch (\Throwable $_) {
                // guard no configurado en este contexto
            }
        }

        // Con cookie de sesión la respuesta es suya (carrito, vistos…): privada.
        $cookie = config('session.cookie');
        if ($cookie && $request->cookies->has($cookie)) {
            return false;
        }

        // Mensajes flash (p. ej. «review_msg») hacen la página personal.
        try {
            if ($request->hasSession() && !empty($request->session()->get('_flash.old', []))) {
                return false;
            }
        } catch (\Throwable $_) {}

        return true;
    }
}
