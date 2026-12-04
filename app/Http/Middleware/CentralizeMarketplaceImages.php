<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * En las páginas del marketplace (ebaemy.com/marketplace…) las fotos de los
 * productos se sirven desde ebaemy.com, no desde el subdominio de cada tienda.
 *
 * Por qué (2026-12-03): el inicio pintaba fotos de 5 tiendas distintas
 * (alasitas.ebaemy.com, carolayimport.ebaemy.com…). Cada host es una
 * conexión TLS nueva en el móvil: DNS + TCP + TLS ≈ 3 idas y vueltas, y el
 * servidor está en Arizona (≈160 ms por ida y vuelta desde Perú). La primera
 * foto de cada tienda tardaba ~0,5 s solo en abrir su conexión. Todas las
 * fotos viven en el MISMO disco (`storage/app/public/uploads/items`, ver
 * ImageVariantUrl) y ebaemy.com las sirve con la misma caché de 1 año, así
 * que basta con cambiar el host: una sola conexión HTTP/2 para todo.
 *
 * Solo toca `/storage/uploads/…` de subdominios del dominio central, solo en
 * respuestas HTML de `/marketplace*`, y quita los `preconnect` a esos
 * subdominios (abrirían conexiones que ya nadie usa). Las tiendas en su
 * propio escaparate no pasan por aquí.
 */
class CentralizeMarketplaceImages
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (!$request->is('marketplace', 'marketplace/*')) {
            return $response;
        }
        $type = (string) $response->headers->get('Content-Type', '');
        if (stripos($type, 'text/html') === false || !method_exists($response, 'getContent')) {
            return $response;
        }
        $content = $response->getContent();
        if (!is_string($content) || $content === '') {
            return $response;
        }
        $response->setContent($this->rewrite($content));

        return $response;
    }

    /** Cambia el host de las fotos y quita los preconnect a los subdominios. */
    public function rewrite(string $html): string
    {
        $central = self::centralHost();
        if ($central === '') {
            return $html;
        }
        $dom = preg_quote($central, '~');
        // También dentro de JSON embebido (data-gallery, miniaturas de
        // variantes), donde las barras van escapadas: `https:\/\/tienda…\/storage\/uploads\/`.
        $html = preg_replace_callback(
            '~https:(\\\\?/){2}[a-z0-9-]+\.' . $dom . '(\\\\?/)storage(\\\\?/)uploads(\\\\?/)~i',
            fn ($m) => 'https:' . $m[1] . $m[1] . $central . $m[2] . 'storage' . $m[3] . 'uploads' . $m[4],
            $html
        ) ?? $html;

        return preg_replace(
            '~\s*<link rel="preconnect" href="https://[a-z0-9-]+\.' . $dom . '">~i',
            '',
            $html
        ) ?? $html;
    }

    public static function centralHost(): string
    {
        static $host = null;
        if ($host === null) {
            $h = (string) parse_url((string) config('app.url'), PHP_URL_HOST);
            $host = strtolower(preg_replace('/^www\./', '', $h));
        }

        return $host;
    }
}
