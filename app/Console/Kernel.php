<?php

namespace App\Console;

use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Illuminate\Console\Scheduling\Schedule;

class Kernel extends ConsoleKernel
{
    /**
     * The Artisan commands provided by your application.
     *
     * @var array
     */
    protected $commands = [
        //
    ];

    /**
     * Define the application's command schedule.
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule) {
        $schedule->command('tenancy:run tenant:run')
            ->everyMinute();
        // Se ejecutara por hora guardando estado de cpu y memoria (windows/linux)
        $schedule->command('status:server')->everyMinute();
        $schedule->command('order:payments')->everyMinute()->appendOutputTo(storage_path('logs/order_create.log'));
        $schedule->command('ecommerce:send-stock-notifications')->hourly();
        // Libera reservas de stock de checkouts ecommerce abandonados (cada 30 minutos)
        $schedule->command('stock:release-expired --minutes=60')
                 ->everyThirtyMinutes()
                 ->withoutOverlapping()
                 ->appendOutputTo(storage_path('logs/stock_release.log'));

        // Limpia carritos expirados (más de 7 días sin convertirse en orden)
        $schedule->command('abandoned-carts:purge')
                 ->daily()
                 ->at('03:00')
                 ->appendOutputTo(storage_path('logs/abandoned_carts.log'));

        // Marketplace: pasa a los contadores las vistas y clicks que las
        // fichas fueron apuntando en `marketplace_view_events`. Cada minuto
        // porque es lo que mantiene el buzon pequeño; si una pasada se salta,
        // la siguiente aplica el doble y no se pierde nada.
        // `runInBackground` para que no retrase al resto del scheduler, y
        // `withoutOverlapping` para que dos pasadas no sumen lo mismo.
        $schedule->command('marketplace:flush-view-events')
                 ->everyMinute()
                 ->withoutOverlapping(5)
                 ->runInBackground()
                 ->appendOutputTo(storage_path('logs/marketplace_view_events.log'));

        // Marketplace: recalcula intereses del comprador (categoria_id → score)
        // y purga views > 90 dias. Ambos diario fuera de horario pico.
        $schedule->job(new \App\Jobs\Marketplace\RecalculateMarketplaceUserInterests())
                 ->dailyAt('03:30')
                 ->withoutOverlapping()
                 ->appendOutputTo(storage_path('logs/marketplace_interests.log'));
        $schedule->job(new \App\Jobs\Marketplace\PurgeOldMarketplaceUserViews())
                 ->dailyAt('03:45')
                 ->withoutOverlapping()
                 ->appendOutputTo(storage_path('logs/marketplace_views_purge.log'));
        // Libera cupones platform redeemed cuyo pedido NUNCA llego a paid
        // en 24h (webhook MP perdido, abandono pos-redeem, etc).
        $schedule->job(new \App\Jobs\Marketplace\ReleaseStaleCouponRedemptions())
                 ->dailyAt('04:15')
                 ->withoutOverlapping()
                 ->appendOutputTo(storage_path('logs/marketplace_coupon_release.log'));
        // Sincroniza estado de pedidos del tenant al snapshot del comprador
        // (marketplace_user_orders). Cubre cambios como Despachado/Entregado/
        // Cancelado que se hacen desde el panel del tenant sin instrumentar
        // su flujo legacy.
        $schedule->job(new \App\Jobs\Marketplace\SyncTenantOrderStates())
                 ->hourly()
                 ->withoutOverlapping()
                 ->appendOutputTo(storage_path('logs/marketplace_state_sync.log'));

        // Marketplace notificaciones (con consent gating). El driver de
        // mail puede ser smtp ahora y Brevo mas adelante sin cambios.
        // Diario 09:00: detecta drops en favoritos y manda agrupado.
        $schedule->job(new \App\Jobs\Marketplace\DetectAndNotifyPriceDrops())
                 ->dailyAt('09:00')
                 ->withoutOverlapping()
                 ->appendOutputTo(storage_path('logs/marketplace_price_drops.log'));
        // Domingos 10:00: digest semanal de ofertas en categorias seguidas.
        $schedule->job(new \App\Jobs\Marketplace\SendWeeklyMarketplaceDigest())
                 ->weeklyOn(0, '10:00')
                 ->withoutOverlapping()
                 ->appendOutputTo(storage_path('logs/marketplace_weekly_digest.log'));

        // Sincroniza estado de tracking con APIs de carriers (Chazki, 99Minutos, etc.)
        // Solo actúa si hay couriers con api_driver != 'manual' configurados
        $schedule->command('carrier:sync-tracking')
                 ->everyThirtyMinutes()
                 ->withoutOverlapping()
                 ->appendOutputTo(storage_path('logs/carrier_tracking.log'));

        // Oficinas de Shalom → shalom_agencies. Cada 3 h, que es lo que tarda
        // el origen en refrescar su catálogo. Si falla, queda la última copia.
        $schedule->command('shalom:sync-agencies')
                 ->cron('17 */3 * * *')
                 ->withoutOverlapping()
                 ->appendOutputTo(storage_path('logs/shalom_agencies.log'));

        // Seguimiento de las guías de Shalom en camino (estado que ve el cliente).
        $schedule->command('shalom:sync-tracking')
                 ->cron('41 */2 * * *')
                 ->withoutOverlapping()
                 ->appendOutputTo(storage_path('logs/shalom_tracking.log'));
        // Las que aún no entregamos a Shalom, más seguido: al recibirlas pesan
        // y fijan el precio real del envío.
        $schedule->command('shalom:sync-tracking --registradas')
                 ->cron('26,56 * * * *')
                 ->withoutOverlapping()
                 ->appendOutputTo(storage_path('logs/shalom_tracking.log'));

        // Detecta divergencias de inventario (dry-run, solo reporta — no corrige)
        // Para corregir manualmente: php artisan stock:reconcile --fix
        $schedule->command('stock:reconcile --threshold=0.01')
                 ->weekly()
                 ->sundays()
                 ->at('02:00')
                 ->appendOutputTo(storage_path('logs/stock_reconcile.log'));

        // Solicita reseñas a clientes con pedidos entregados hace 3+ días
        $schedule->command('ecommerce:send-review-requests')
                 ->dailyAt('10:00')
                 ->withoutOverlapping()
                 ->appendOutputTo(storage_path('logs/review_requests.log'));

        // Campañas de WhatsApp por productos: programa el lote de hoy de las
        // que quedaron con clientes pendientes por el tope diario.
        $schedule->command('whatsapp:campaigns-continue')
                 ->dailyAt('10:30')
                 ->withoutOverlapping()
                 ->appendOutputTo(storage_path('logs/whatsapp_campaigns.log'));

        // Recordatorio de carritos abandonados: secuencia de 3 pasos (1h, 24h, 72h)
        $schedule->command('cart:send-reminders')
                 ->hourly()
                 ->withoutOverlapping()
                 ->appendOutputTo(storage_path('logs/cart_reminders.log'));

        // Reportes programados por email
        $schedule->command('reports:send-scheduled')
                 ->everyMinute()
                 ->withoutOverlapping()
                 ->appendOutputTo(storage_path('logs/scheduled_reports.log'));

        // ETL nocturno: sincroniza ventas e items de todos los tenants al warehouse analítico
        // Rango: ayer → hoy (incremental). Incluye snapshot de catálogo con --with-items.
        // Para correr manualmente: php artisan warehouse:sync-etl --from=Y-m-d --to=Y-m-d
        $schedule->command('warehouse:sync-etl --with-items')
                 ->dailyAt('02:30')
                 ->withoutOverlapping()
                 ->appendOutputTo(storage_path('logs/warehouse_etl.log'));

        // Agente de seguridad: detecta riesgos, los clasifica y notifica ALTA/CRÍTICA.
        // SOLO LEE: no bloquea IPs, no pausa publicaciones, no toca la BD.
        // Config editable: storage/app/security-agent/config.json
        $schedule->command('security:scan')
                 ->everyFifteenMinutes()
                 ->withoutOverlapping()
                 ->appendOutputTo(storage_path('logs/security_agent.log'));

        // Marketplace (Falabella/Meta): sync stock cada 15 min — recorre todos los tenants
        // Descarga de imágenes de la importación de Saga. Cola dedicada, drenada
        // cada minuto: el lote HTTP del panel sólo escribe datos y encola aquí,
        // porque descargar + reencodar 9 imágenes por producto no cabe en el
        // timeout de una petición web (tumbaba la importación a la mitad).
        $schedule->command('queue:work --queue=saga-images --stop-when-empty --tries=2 --max-time=280')
            ->everyMinute()
            ->withoutOverlapping()
            ->runInBackground()
            ->appendOutputTo(storage_path('logs/saga_images_queue.log'));

        $schedule->command('marketplace:sync stock')
                 ->everyFifteenMinutes()
                 ->withoutOverlapping()
                 ->appendOutputTo(storage_path('logs/marketplace_stock.log'));

        // Trae órdenes nuevas de los marketplaces externos cada 15 min
        $schedule->command('marketplace:sync orders')
                 ->everyFifteenMinutes()
                 ->withoutOverlapping()
                 ->appendOutputTo(storage_path('logs/marketplace_orders.log'));

        // Reconcilia el estado de los pedidos ya fetchados contra Saga (despachado/
        // cancelado/entregado) — fetchOrders solo crea nuevos, nunca actualiza.
        // Cada hora: tras la 1ª pasada quedan pocos no-terminales, es ligero.
        $schedule->command('marketplace:sync reconcile')
                 ->hourly()
                 ->withoutOverlapping()
                 ->appendOutputTo(storage_path('logs/marketplace_orders.log'));

        // Trae devoluciones/cancelaciones de Saga (GetOrders returned+canceled) y
        // restituye el stock de los pedidos devueltos. Cada 2 horas.
        $schedule->command('marketplace:sync returns')
                 ->everyTwoHours()
                 ->withoutOverlapping()
                 ->appendOutputTo(storage_path('logs/marketplace_orders.log'));

        // Resuelve el ProductCreate asíncrono (feed/QC): trae el ProductId
        // asignado y el estado de aprobación de los productos auto-publicados.
        $schedule->command('marketplace:sync feed-status')
                 ->everyThirtyMinutes()
                 ->withoutOverlapping()
                 ->appendOutputTo(storage_path('logs/marketplace_orders.log'));

        // NOTA: el sync de precios (marketplace:sync prices) NO se programa a propósito.
        // Los sellers manejan precios y OFERTAS en el panel de Saga; empujar el precio
        // desde EBAEMY sobrescribiría el precio regular con el de oferta y dañaría las
        // ofertas activas. Si en el futuro se gestionan precios desde EBAEMY, primero
        // hay que hacer que syncPrices respete SpecialPrice + fechas. Queda manual.

        // Marketplace ebaemy (agregador central): refresca el índice de
        // listings de los tenants que publicaron productos.
        $schedule->command('ebaemy-marketplace:sync')
                 ->everyThirtyMinutes()
                 ->withoutOverlapping()
                 ->appendOutputTo(storage_path('logs/ebaemy_marketplace_sync.log'));

        // Reintenta leads del marketplace central que quedaron failed/new
        // por fallos transitorios (tenant temporalmente down, timeout, etc.).
        // Backoff: solo toca leads con 2+ min de antigüedad; auto-archiva tras 5 intentos.
        $schedule->command('marketplace:retry-failed-leads')
                 ->everyFifteenMinutes()
                 ->withoutOverlapping()
                 ->appendOutputTo(storage_path('logs/marketplace_retry_leads.log'));

        // Reintenta subpedidos multi-tienda que quedaron failed (Fase 2).
        // Mismo principio que retry-failed-leads pero para tenant_marketplace_orders.
        $schedule->command('marketplace:retry-failed-orders')
                 ->everyFifteenMinutes()
                 ->withoutOverlapping()
                 ->appendOutputTo(storage_path('logs/marketplace_retry_orders.log'));

        // Recordatorios por email para pedidos marketplace abandonados
        // (status=pending + unpaid >2h). Máximo 2 envíos por pedido.
        $schedule->command('marketplace:remind-abandoned-orders')
                 ->hourly()
                 ->withoutOverlapping()
                 ->appendOutputTo(storage_path('logs/marketplace_abandoned.log'));

        // SLA del pedido en la tienda (2026-12-06): recordatorios a las 2 h,
        // 24 h (+ alerta al SuperAdmin) y 72 h (+ aviso al comprador); a los
        // 7 días sin atender se anula y vuelve el stock. Sustituye al
        // recordatorio anterior, que nunca llegó a enviar nada.
        $schedule->command('marketplace:order-sla')
                 ->hourly()
                 ->withoutOverlapping()
                 ->appendOutputTo(storage_path('logs/marketplace_order_sla.log'));

        // Publicar exige política de envío: aviso a la tienda y, tras 7 días,
        // pausa hasta que la confirme (2026-12-06).
        $schedule->command('marketplace:enforce-shipping')
                 ->dailyAt('09:30')
                 ->withoutOverlapping()
                 ->appendOutputTo(storage_path('logs/marketplace_enforce_shipping.log'));

        // Comprometido huérfano (reservas que nadie liberó): informe semanal.
        $schedule->command('stock:reconcile-committed')
                 ->weeklyOn(1, '06:30')
                 ->withoutOverlapping()
                 ->appendOutputTo(storage_path('logs/stock_reconcile.log'));

        // Marketplace: regenerar feed Meta cada 6 horas
        $schedule->command('marketplace:sync feed --platform=meta')
                 ->everySixHours()
                 ->withoutOverlapping()
                 ->appendOutputTo(storage_path('logs/marketplace_feed.log'));

        // Verificar dominios personalizados pendientes cada 30 minutos
        $schedule->command('domains:verify-pending')
                 ->everyThirtyMinutes()
                 ->withoutOverlapping()
                 ->appendOutputTo(storage_path('logs/domain_verification.log'));

        // Recordar pedidos pendientes cada minuto via WhatsApp
        // Avisos a las tiendas por WhatsApp (StoreAlertService): resumen a las
        // 9 y lo urgente cada hora en horario de atención.
        $schedule->command('stores:alerts')
                 ->dailyAt('09:00')
                 ->withoutOverlapping()
                 ->appendOutputTo(storage_path('logs/store_alerts.log'));
        $schedule->command('stores:alerts --urgent')
                 ->hourlyAt(20)
                 ->between('8:00', '21:00')
                 ->withoutOverlapping()
                 ->appendOutputTo(storage_path('logs/store_alerts.log'));

        $schedule->command('orders:remind-pending')
                 ->everyMinute()
                 ->withoutOverlapping()
                 ->appendOutputTo(storage_path('logs/pending_orders_reminder.log'));

        // Llena las tablas para libro mayor - Se desactiva CMAR - buscar opcion de url
        // $schedule->command('account_ledger:fill')->hourly();
        
        //restaurar base de datos demo para restaurant
        // $schedule->command('database:restoredemo')->dailyAt('23:50');
    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands() {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
