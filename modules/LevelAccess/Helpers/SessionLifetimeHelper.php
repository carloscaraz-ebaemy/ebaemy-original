<?php

namespace Modules\LevelAccess\Helpers;


use App\Models\Tenant\Configuration;
use Hyn\Tenancy\Contracts\CurrentHostname;
use Illuminate\Support\Facades\Cache;
use Hyn\Tenancy\Models\Hostname;


class SessionLifetimeHelper
{

    private const CACHE_KEY = 'tenant_session_lifetime';

    private const MINUTES_IN_HOURS = 60;


    /**
     *
     * @return void
     */
    public static function setTenantSessionLifetime()
    {
        // No aplicar en consola ni si la funcionalidad está deshabilitada
        if (app()->runningInConsole() || !self::isTenantSessionLifetimeEnabled()) return;

        $hostname = self::getCurrentHostname();

        if (!$hostname) return;

        try {
            $session_lifetime = self::getSessionLifetime($hostname);

            self::sessionLifetimeToMinutes($session_lifetime);

            // «Recordarme en este equipo» no puede durar mas que la sesion
            // configurada por la tienda: sin este tope Laravel deja la cookie
            // de recordatorio 400 dias y el usuario entra sin contraseña
            // aunque la tienda haya puesto 2 h.
            config([
                'session.lifetime' => $session_lifetime,
                'auth.guards.web.remember' => max(60, (int) round($session_lifetime)),
            ]);

            // Si algun provider ya resolvio el guard, el config no le llega.
            if (app()->resolved('auth') && app('auth')->hasResolvedGuards()) {
                app('auth')->guard('web')->setRememberDuration(max(60, (int) round($session_lifetime)));
            }
        } catch (\Throwable $e) {
            // Evitar romper el arranque si la conexión tenant aún no está configurada
            // Opcional: \Log::debug('SessionLifetimeHelper skip: '.$e->getMessage());
        }
    }


    /**
     *
     * @return bool
     */
    public static function isTenantSessionLifetimeEnabled()
    {
        return config('configuration.tenant_session_lifetime_enabled');
    }


    /**
     *
     * @return CurrentHostname
     */
    public static function getCurrentHostname()
    {
        return app(CurrentHostname::class);
    }


    /**
     *
     * Tiempo en minutos
     *
     * @param  float $session_lifetime
     * @return void
     */
    public static function sessionLifetimeToMinutes(&$session_lifetime)
    {
        $session_lifetime = $session_lifetime * self::MINUTES_IN_HOURS;
    }


    /**
     *
     * Tiempo en horas
     *
     * @return float
     */
    public static function getSessionLifetime(Hostname $hostname)
    {
        if(self::existTenantSessionLifetime($hostname->fqdn)) return self::getTenantSessionLifetime($hostname->fqdn);

        $session_lifetime = Configuration::getRecordIndividualColumn('session_lifetime');

        self::saveTenantSessionLifetime($session_lifetime);

        return $session_lifetime;
    }


    /**
     *
     * @param  string $fqdn
     * @return float
     */
    public static function getTenantSessionLifetime($fqdn)
    {
        return Cache::get(self::CACHE_KEY."_{$fqdn}");
    }


    /**
     *
     * @param  string $fqdn
     * @return bool
     */
    public static function existTenantSessionLifetime($fqdn)
    {
        return Cache::has(self::CACHE_KEY."_{$fqdn}");
    }


    /**
     *
     * @param  float $session_lifetime
     * @return void
     */
    public static function saveTenantSessionLifetime($session_lifetime)
    {
    $hostname = self::getCurrentHostname();
    if (!$hostname) return;

    Cache::forever(self::CACHE_KEY."_{$hostname->fqdn}", $session_lifetime);
    }

}