<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Stripe, Mailgun, SparkPost and others. This file provides a sane
    | default location for this type of information, allowing packages
    | to have a conventional place to find your various credentials.
    |
    */

    // Sistemas externos cuyas tiendas pueden registrarse solas en el
    // marketplace (POST /api/marketplace/v1/sellers/register). La misma
    // clave/secreto va en el .env del otro sistema; `domain` limita qué
    // dominios puede registrar (sus tiendas son subdominios de él).
    'marketplace_platforms' => [
        'pro9' => [
            'key'    => env('MARKETPLACE_PRO9_KEY'),
            'secret' => env('MARKETPLACE_PRO9_SECRET'),
            'domain' => env('MARKETPLACE_PRO9_DOMAIN', 'devaemy.com'),
        ],
    ],

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
    ],

    'ses' => [
        'key' => env('SES_KEY'),
        'secret' => env('SES_SECRET'),
        'region' => env('SES_REGION', 'us-east-1'),
    ],

    'sparkpost' => [
        'secret' => env('SPARKPOST_SECRET'),
    ],

    'stripe' => [
        'model' => App\User::class,
        'key' => env('STRIPE_KEY'),
        'secret' => env('STRIPE_SECRET'),
    ],

    'google' => [
        'client_id'     => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect'      => env('GOOGLE_REDIRECT_URI', '/ecommerce/auth/google/callback'),
    ],

    // Google Maps JavaScript API (Places Autocomplete + Geocoding) usado por el
    // módulo de envíos para las entregas a domicilio (motorizado). Requiere una
    // API key con Maps JavaScript API + Places API + Geocoding API habilitadas y
    // facturación activa. Si está vacío, el formulario de domicilio degrada a
    // ingreso manual de dirección (sin mapa ni coordenadas).
    'google_maps' => [
        'key' => env('GOOGLE_MAPS_API_KEY'),
    ],

    // Validación de RUC contra SUNAT (usado por RucValidationService).
    // Sin url configurada, el service solo valida formato y marca las
    // solicitudes como requires_manual_review. Provider sugerido: apis.net.pe.
    'ruc_validation' => [
        'url'   => env('RUC_VALIDATION_API_URL'),
        'token' => env('RUC_VALIDATION_API_TOKEN'),
    ],

    // Canales de soporte expuestos en flujos públicos (form /seller/register,
    // CTA "solicitar activación de tienda virtual" para clientes preexistentes).
    // Se referencian desde vistas blade via config('services.support.*').
    'support' => [
        'email'       => env('SUPPORT_EMAIL', 'soporte@ebaemy.com'),
        'whatsapp'    => env('SUPPORT_WHATSAPP'),      // Ej: 51999999999 (solo números con código país)
        'help_url'    => env('SUPPORT_HELP_URL'),      // Opcional: https://ebaemy.com/ayuda
    ],

    // MercadoPago — pasarela del checkout marketplace (multi-vendor).
    // En sandbox: usar credenciales TEST-* del panel MP del vendedor.
    // En producción: credenciales APP_USR-* (live).
    // El webhook_secret se valida contra el header x-signature.
    'mercadopago' => [
        // Interruptor explícito. Decisión del negocio (2026-11-25): el
        // marketplace NO cobra; cada tienda coordina el pago con el comprador.
        // Sin este true, el token por sí solo no activa la pasarela.
        'enabled'         => (bool) env('MARKETPLACE_PAYMENTS_ENABLED', false),
        'access_token'    => env('MP_ACCESS_TOKEN'),
        'public_key'      => env('MP_PUBLIC_KEY'),
        'webhook_secret'  => env('MP_WEBHOOK_SECRET'),
        'sandbox'         => (bool) env('MP_SANDBOX', false),
    ],

    // Quitar el fondo de la imagen principal del producto. Apagado mientras
    // no haya clave: el boton no aparece. Ver BackgroundRemovalService.
    'background_removal' => [
        'driver'        => env('BG_REMOVAL_DRIVER', 'photoroom'),
        'photoroom_key' => env('PHOTOROOM_API_KEY'),
        // Fotos por tienda y mes: cada una se paga (~0,02 USD en Photoroom).
        'monthly_limit' => (int) env('BG_REMOVAL_MONTHLY_LIMIT', 100),
    ],

    // Shalom API (shalom-api.lat, intermediario no oficial). La llave que
    // manda es la del SuperAdmin (/admin/shalom); esta solo es el respaldo
    // mientras nadie la haya guardado alli. Ver App\Services\System\ShalomApi.
    'shalom' => [
        'url' => env('SHALOM_API_URL', 'https://api.shalom-api.lat'),
        'key' => env('SHALOM_API_KEY'),
    ],

    // Asistente de compras del marketplace (chat con Claude). Apagado por
    // defecto; requiere además el paquete anthropic-ai/sdk. Ver
    // App\Services\Marketplace\ShoppingAssistant.
    'anthropic' => [
        'key'               => env('ANTHROPIC_API_KEY'),
        'assistant_enabled' => (bool) env('MARKETPLACE_ASSISTANT_ENABLED', false),
        'assistant_model'   => env('MARKETPLACE_ASSISTANT_MODEL', 'claude-haiku-5-5'),
        // Techo diario GLOBAL de tokens (entrada+salida) del asistente; 0 = sin tope.
        // Con Haiku 5.5, 2 M tokens ≈ 0.50 USD/día en el peor caso.
        'daily_tokens'      => (int) env('MARKETPLACE_ASSISTANT_DAILY_TOKENS', 2000000),
        // Precios USD por millón de tokens, solo para la estimación del panel.
        'price_in'          => (float) env('MARKETPLACE_ASSISTANT_PRICE_IN', 0.10),
        'price_out'         => (float) env('MARKETPLACE_ASSISTANT_PRICE_OUT', 0.50),
        'price_cache'       => (float) env('MARKETPLACE_ASSISTANT_PRICE_CACHE', 0.01),
        // Borrador de «Descripción del producto» en el panel de la tienda
        // (ProductDescriptionDrafter). Usa la misma clave y el mismo tope
        // diario; se apaga con MARKETPLACE_DESCRIPTION_DRAFTS=false.
        'drafts_enabled'    => (bool) env('MARKETPLACE_DESCRIPTION_DRAFTS', true),
    ],

    // Miniatura de los Reels pegados como «video del producto». Instagram
    // exige un token de app de Meta (app_id|client_token) para su oEmbed;
    // sin él se usa la foto del producto como póster. Ver VideoLinkResolver.
    'instagram_oembed' => [
        'token' => env('INSTAGRAM_OEMBED_TOKEN'),
    ],

];
