<?php

namespace App\Http;

use Illuminate\Foundation\Http\Kernel as HttpKernel;

class Kernel extends HttpKernel
{
    /**
     * The application's global HTTP middleware stack.
     *
     * These middleware are run during every request to your application.
     *
     * @var array
     */
    protected $middleware = [
        \Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance::class,
        \Illuminate\Foundation\Http\Middleware\ValidatePostSize::class,
        \App\Http\Middleware\TrimStrings::class,
        \Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull::class,
        \App\Http\Middleware\TrustProxies::class,
        \Illuminate\Http\Middleware\HandleCors::class, // Laravel 10 native CORS
        \App\Http\Middleware\SecurityHeaders::class,
    ];

    /**
     * The application's route middleware groups.
     *
     * @var array
     */
    protected $middlewareGroups = [
        'web' => [
            // Va PRIMERO a propósito: las cookies de sesión y XSRF las añaden
            // StartSession/VerifyCsrfToken más adentro, y para que una página
            // pública del marketplace sea cacheable hay que quitarlas cuando
            // la respuesta ya las trae. Solo actúa en rutas marcadas con el
            // alias `mp.cache` (ver MarketplacePublicCache).
            \App\Http\Middleware\MarketplacePublicCache::class,
            \App\Http\Middleware\EncryptCookies::class,
            \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
            \Illuminate\Session\Middleware\StartSession::class,
            \App\Http\Middleware\CanonicalizeEcommerceUrl::class,
            // Una tienda, una direccion. Solo actua si el tenant tiene un
            // dominio principal marcado y el host actual pide redirigir a el;
            // mientras nadie lo marque, no hace nada.
            \App\Http\Middleware\RedirectToPrimaryDomain::class,
            \Illuminate\Session\Middleware\AuthenticateSession::class,
            \Illuminate\View\Middleware\ShareErrorsFromSession::class,
            \App\Http\Middleware\VerifyCsrfToken::class,
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            \App\Http\Middleware\LockedAdmin::class,
            // Comprador del marketplace cross-tenant: expone
            // $marketplaceUser en TODAS las views (null si anonimo).
            // No bloquea, no redirige. Costo: 1 query a system DB
            // por request (cacheable a futuro).
            \App\Http\Middleware\IdentifyMarketplaceUser::class,
            // «Filas por página» (?per_page=20|50|100) para todas las tablas.
            \App\Http\Middleware\ApplyPerPage::class,
        ],

        'api' => [
            'throttle:60,1',
            'bindings',
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
        ],
    ];

    /**
     * The application's route middleware.
     *
     * These middleware may be assigned to groups or used individually.
     *
     * @var array
     */
    protected $routeMiddleware = [
        // Origen del visitante (utm_*, fbclid, ttclid, gclid) en la sesión.
        // Va sólo en las rutas públicas del marketplace que son destino de
        // anuncios — no en el grupo web, que lo pagarían también los tenants.
        'mp.attribution' => \App\Http\Middleware\CaptureMarketplaceAttribution::class,
        // HTML público del marketplace cacheable para anónimos (fase 3, 2026-12-06).
        'mp.cache'       => \App\Http\Middleware\MarketplacePublicCache::class,
        'auth' => \App\Http\Middleware\Authenticate::class,
        'auth.basic' => \Illuminate\Auth\Middleware\AuthenticateWithBasicAuth::class,
        'bindings' => \Illuminate\Routing\Middleware\SubstituteBindings::class,
        'cache.headers' => \Illuminate\Http\Middleware\SetCacheHeaders::class,
        'can' => \Illuminate\Auth\Middleware\Authorize::class,
        'guest' => \App\Http\Middleware\RedirectIfAuthenticated::class,
        'signed' => \Illuminate\Routing\Middleware\ValidateSignature::class,
        'throttle' => \Illuminate\Routing\Middleware\ThrottleRequests::class,
        'verified' => \Illuminate\Auth\Middleware\EnsureEmailIsVerified::class,
        'input.request' => \App\CoreFacturalo\InputRequest::class,
        //'module' => \App\Http\Middleware\CheckModule::class,
        'redirect.module' => \App\Http\Middleware\RedirectModule::class,
        'redirect.level' => \App\Http\Middleware\RedirectModuleLevel::class,
        'locked.tenant' => \App\Http\Middleware\LockedTenant::class,
        //'locked.admin' => \App\Http\Middleware\LockedAdmin::class,
        'tenant.internal.mode' => \App\Http\Middleware\InternalModeTenant::class,
        'tenant.auto.login' => \Modules\MultiUser\Http\Middleware\Tenant\AutoLogin::class,
        'check.email.verified' => \Modules\LevelAccess\Http\Middleware\CheckEmailIsVerified::class,
        'enable.guest.register' => \App\Http\Middleware\EnableGuestRegister::class,
        'permission' => \App\Http\Middleware\CheckPermission::class,
        'set.theme' => \App\Http\Middleware\SetTheme::class,
        'identify.tenant' => \App\Http\Middleware\IdentifyTenant::class,
        'auth.or.signed' => \App\Http\Middleware\AuthOrSigned::class,
        'feature' => \App\Http\Middleware\CheckFeature::class,
    ];
}
