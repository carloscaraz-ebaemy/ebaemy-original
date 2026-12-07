<?php

namespace App\Support;

/**
 * HTML de vendedores (descripciones de producto) limpio para mostrarse en
 * ebaemy.com, que comparte origen con el panel SuperAdmin y la cuenta del
 * comprador. Lista BLANCA con HTMLPurifier: solo formato y enlaces http/https/
 * mailto. Reemplaza el filtro casero con strip_tags + regex, que se saltaba
 * con `<a href="javascript:…">`, `<span onmouseover=alert(1)>` o
 * `<a/onclick=…>` (auditoría de seguridad 2026-11-19).
 */
class SafeHtml
{
    private static ?\HTMLPurifier $purifier = null;

    public static function clean(?string $html): string
    {
        if ($html === null || trim($html) === '') {
            return '';
        }

        return self::purifier()->purify($html);
    }

    private static function purifier(): \HTMLPurifier
    {
        if (self::$purifier) {
            return self::$purifier;
        }

        $config = \HTMLPurifier_Config::createDefault();
        $config->set('HTML.Allowed', 'p,br,strong,em,b,i,u,small,ul,ol,li,a[href|title],h2,h3,h4,blockquote,span');
        $config->set('URI.AllowedSchemes', ['http' => true, 'https' => true, 'mailto' => true]);
        $config->set('HTML.TargetBlank', true);
        $config->set('HTML.Nofollow', true);
        $config->set('AutoFormat.RemoveEmpty', true);

        // La caché es solo velocidad: si no se puede escribir, se purifica sin
        // ella. Ojo con la subcarpeta HTML/: si la crea el usuario de consola
        // sin permiso de grupo, www-data no puede guardar el archivo cuando
        // cambia la lista de etiquetas y la ficha daba 500 (2026-12-07).
        $cache = storage_path('framework/cache/htmlpurifier');
        if (!is_dir($cache)) {
            @mkdir($cache, 0775, true);
        }
        $usable = is_dir($cache) && is_writable($cache)
            && (!is_dir($cache . '/HTML') || is_writable($cache . '/HTML'));
        $config->set('Cache.SerializerPath', $usable ? $cache : null);
        if (!$usable) {
            $config->set('Cache.DefinitionImpl', null);
        }
        // Carpetas y archivos con escritura de grupo (consola y web comparten www-data).
        $config->set('Cache.SerializerPermissions', 0775);

        return self::$purifier = new \HTMLPurifier($config);
    }
}
