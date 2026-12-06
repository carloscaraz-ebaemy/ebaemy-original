<?php

/**
 * Marketplace ebaemy.com — operación del pedido.
 *
 * `env()` solo aquí (nunca en rutas ni controladores: con config:cache
 * devolvería null).
 */
return [

    /*
     * SLA de atención del pedido en la tienda (horas). Decidido por el dueño
     * el 2026-12-06: a las 24 h se avisa al SuperAdmin, a las 72 h al
     * comprador, y a los 7 días, si la tienda no lo movió de «Por confirmar»
     * ni lo anuló, el pedido se anula solo y el stock vuelve.
     */
    'sla' => [
        'store_first_reminder_hours' => (int) env('MARKETPLACE_SLA_STORE_HOURS', 2),
        'admin_hours'                => (int) env('MARKETPLACE_SLA_ADMIN_HOURS', 24),
        'buyer_hours'                => (int) env('MARKETPLACE_SLA_BUYER_HOURS', 72),
        'expire_hours'               => (int) env('MARKETPLACE_SLA_EXPIRE_HOURS', 24 * 7),
    ],

    /*
     * Días de gracia para una tienda que publica sin política de envío
     * confirmada antes de pausar sus listings (marketplace:enforce-shipping).
     */
    'shipping_grace_days' => (int) env('MARKETPLACE_SHIPPING_GRACE_DAYS', 7),

    /*
     * WhatsApp del dueño de la plataforma para las alertas del SLA. Si está
     * vacío se usa el número de `marketplace_whatsapp_url` del panel SEO.
     */
    'admin_phone' => env('MARKETPLACE_ADMIN_PHONE'),

    /*
     * Correo del dueño para las mismas alertas (fallback cuando no hay
     * WhatsApp de plataforma).
     */
    'admin_email' => env('MARKETPLACE_ADMIN_EMAIL'),
];
