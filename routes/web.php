<?php

use Illuminate\Support\Facades\Route;
use App\Models\System\Configuration;

$hostname = app(Hyn\Tenancy\Contracts\CurrentHostname::class);

if ($hostname) {
    Route::domain($hostname->fqdn)->group(function () {
        Auth::routes([
            'register' => false,
            'verify'   => false
        ]);

        // CSRF refresh: devuelve el token actual de la sesión activa. Lo
        // usa el JS (bootstrap.js) para refrescar el meta tag al volver
        // del background (visibilitychange) y por heartbeat cada 60s.
        // Fix iPhone Safari: el-upload envía token capturado al cargar,
        // y al abrir camara/galeria Safari pausa la pestaña → el token
        // queda obsoleto si la sesión rotó mientras tanto → 419.
        Route::get('csrf-refresh', function () {
            return response()->json(['token' => csrf_token(), 'ok' => true]);
        })->name('csrf.refresh');

        // Mensajes que LLEGAN al WhatsApp de la tienda (Evolution → aquí).
        // Público, sin login: lo llama Evolution. El token es un HMAC de la
        // instancia con la APP_KEY (ver WhatsAppInboundController::token).
        // Hoy solo atiende «BAJA» de campañas; exento de CSRF.
        Route::post('whatsapp/webhook/evolution/{token}', 'Tenant\WhatsAppInboundController@evolution')
             ->where('token', '[a-f0-9]{64}')->middleware('throttle:240,1')->name('tenant.whatsapp.webhook.evolution');

        // ── Búsqueda de documentos — requiere autenticación ─────────────
        Route::middleware('auth')->group(function () {
            Route::get('search', 'Tenant\SearchController@index')->name('search.index');
            Route::get('buscar', 'Tenant\SearchController@index');
            Route::get('search/tables', 'Tenant\SearchController@tables');
            Route::post('search', 'Tenant\SearchController@store');
        });

        // ── Impresión/descarga de documentos — auth O URL firmada ────────
        // Los links por email/WhatsApp usan URL firmada; el panel usa auth
        Route::middleware('auth.or.signed')->group(function () {
            Route::get('downloads/{model}/{type}/{external_id}/{format?}', 'Tenant\DownloadController@downloadExternal')->name('tenant.download.external_id');
            Route::get('print/{model}/{external_id}/{format}/{filename?}', 'Tenant\DownloadController@toPrint')->name('tenant.print');
            Route::get('print/{model}/{external_id}/{format?}', 'Tenant\DownloadController@toPrint');
            Route::get('printticket/{model}/{external_id}/{format?}', 'Tenant\DownloadController@toTicket')->where('external_id', '[0-9]+');
            Route::get('sale-notes/print/{external_id}/{format?}', 'Tenant\SaleNoteController@toPrint')->name('tenant.salenote.print');
            Route::get('sale-notes/ticket/{id}/{format?}', 'Tenant\SaleNoteController@toTicket')->where('id', '[0-9]+');
            Route::get('purchases/print/{external_id}/{format?}', 'Tenant\PurchaseController@toPrint');
            Route::get('quotations/print/{external_id}/{format?}', 'Tenant\QuotationController@toPrint');
        });

        // ── /marketplace en el dominio de una tienda ─────────────────────
        // Devolvia un 404 en JSON crudo: `{"success":false,...}` en pantalla.
        // En el dominio de una tienda, «marketplace» es su propio escaparate,
        // asi que se manda alli en vez de dejar al visitante —o al robot de
        // Google, que sigue el enlace desde cualquier parte— mirando un JSON.
        Route::redirect('/marketplace', '/ecommerce', 301);

        // ── Redirect raíz (/) según autenticación ────────────────────────
        // Visitantes anónimos → storefront ecommerce (/ecommerce).
        // Usuarios autenticados del panel → su dashboard (HomeController lo resuelve).
        // Si el tenant no tiene ecommerce, el EcommerceController maneja fallback a login.
        Route::get('/', function () {
            if (auth()->check()) {
                return redirect('/dashboard');
            }
            return redirect('/ecommerce');
        });

        // ── PWA del vendedor: manifest dinámico por tenant ───────────────
        // El panel admin (alasitas.ebaemy.com/dashboard) se vuelve instalable
        // como app con el nombre de la tienda. Íconos genéricos ebaemy
        // (cuadrados garantizados); el logo del tenant puede no ser cuadrado.
        // Público (sin auth) porque el navegador pide el manifest sin cookies.
        Route::get('seller-manifest.json', function () {
            $name = 'ebaemy';
            try {
                $company = \App\Models\Tenant\Company::first();
                if ($company && !empty($company->name)) {
                    $name = $company->name;
                }
            } catch (\Throwable $e) { /* fallback ebaemy */ }

            return response()->json([
                'name'             => \Illuminate\Support\Str::limit($name, 40, '') . ' · Gestión',
                'short_name'       => \Illuminate\Support\Str::limit($name, 12, ''),
                'description'      => 'Panel de gestión de tu tienda en ebaemy: productos, pedidos, stock, cupones y métricas.',
                'start_url'        => '/dashboard?utm_source=pwa',
                'scope'            => '/',
                'display'          => 'standalone',
                'background_color' => '#ffffff',
                'theme_color'      => '#2563eb',
                'orientation'      => 'portrait-primary',
                'icons'            => [
                    ['src' => '/images/icon-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
                    ['src' => '/images/icon-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
                    ['src' => '/images/icon-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'maskable'],
                    ['src' => '/images/icon-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
                ],
                'categories'       => ['business', 'productivity'],
                'lang'             => 'es',
                'dir'              => 'ltr',
            ])->header('Content-Type', 'application/manifest+json');
        })->name('tenant.seller_manifest');

        // ── Rutas públicas legítimas (rate-limited) ─────────────────────
        Route::get('/exchange_rate/ecommence/{date}', 'Tenant\Api\ServiceController@exchangeRateTest')
             ->middleware('throttle:30,1');

        // ── Tracking público de pedidos (sin auth, rate-limited) ────────
        Route::get('logistic/tracking', [\App\Http\Controllers\Tenant\Logistic\TrackingController::class, 'index'])
             ->name('logistic.tracking')
             ->middleware('throttle:20,1');

        // ── Registro de Envíos: formulario PÚBLICO del cliente ──────────
        // El cliente llena sus datos + acepta términos → crea el envío en
        // estado "pendiente". El panel del encargado (grupo auth) sube la guía.
        //
        // La URL es `R3GISTRO` a secas porque este enlace se comparte a mano
        // (WhatsApp, bio, rótulo impreso): `envio/nuevo` daba 36 caracteres de
        // path sobre el subdominio del tenant. El subdominio se mantiene — es
        // lo que identifica la tienda.
        Route::get('R3GISTRO', [\App\Http\Controllers\Tenant\ShipmentController::class, 'publicForm'])
             ->name('shipments.public.form');
        Route::post('R3GISTRO', [\App\Http\Controllers\Tenant\ShipmentController::class, 'publicStore'])
             ->name('shipments.public.store')
             ->middleware('throttle:20,1');

        // Alias de cortesía. El path de Laravel distingue mayúsculas, y quien
        // teclee el enlace en el móvil lo escribirá en minúscula o sin el 3;
        // sin estos alias vería un 404 y lo reportaría como "el enlace no
        // funciona". Redirigen a la canónica en vez de servir el formulario
        // dos veces en URLs distintas.
        foreach (['r3gistro', 'registro', 'REGISTRO'] as $aliasPath) {
            Route::redirect($aliasPath, '/R3GISTRO', 301);
        }

        // La URL vieja sigue viva: está compartida en chats y puede estar
        // impresa en rótulos. El GET redirige; el POST se mantiene servido
        // para que un formulario YA abierto en el navegador de un cliente
        // pueda enviarse — un 301 sobre POST lo perdería.
        Route::redirect('envio/nuevo', '/R3GISTRO', 301);
        Route::post('envio/nuevo', [\App\Http\Controllers\Tenant\ShipmentController::class, 'publicStore'])
             ->name('shipments.public.store_legacy')
             ->middleware('throttle:20,1');
        // ── Datos de entrega de un PEDIDO existente ─────────────────────
        // Unificación: el enlace que se le manda al cliente completa la
        // logística de SU pedido; nunca crea un pedido nuevo. El token es el
        // `external_id` del pedido (UUID no enumerable).
        Route::get('pedido/{external_id}/datos-envio', [\App\Http\Controllers\Tenant\ShipmentController::class, 'publicOrderForm'])
             ->where('external_id', '[A-Za-z0-9\-]{36}')
             ->name('shipments.public.order_form')->middleware('throttle:60,1');
        Route::post('pedido/{external_id}/datos-envio', [\App\Http\Controllers\Tenant\ShipmentController::class, 'publicOrderStore'])
             ->where('external_id', '[A-Za-z0-9\-]{36}')
             ->name('shipments.public.order_store')->middleware('throttle:20,1');
        // Solo la oficina de Shalom, para el envío que llegó sin ella: el panel
        // le manda este enlace al cliente en vez de elegirla el supervisor.
        // Mismo token (UUID del pedido); 404 si ya se despachó o no es Shalom.
        Route::get('pedido/{external_id}/oficina', [\App\Http\Controllers\Tenant\ShipmentController::class, 'publicOfficeForm'])
             ->where('external_id', '[A-Za-z0-9\-]{36}')
             ->name('shipments.public.office_form')->middleware('throttle:60,1');
        Route::post('pedido/{external_id}/oficina', [\App\Http\Controllers\Tenant\ShipmentController::class, 'publicOfficeStore'])
             ->where('external_id', '[A-Za-z0-9\-]{36}')
             ->name('shipments.public.office_store')->middleware('throttle:20,1');

        // Seguimiento público de envíos: el cliente consulta por su código ENV.
        Route::get('envio/seguimiento', [\App\Http\Controllers\Tenant\ShipmentController::class, 'publicTracking'])
             ->name('shipments.public.tracking')->middleware('throttle:60,1');
        // Ticket de Shalom (imagen con QR) del seguimiento: exige código ENV- y DNI.
        Route::get('envio/seguimiento/ticket', [\App\Http\Controllers\Tenant\ShipmentController::class, 'publicTicket'])
            ->middleware('throttle:15,1')->name('shipments.public.ticket');
        Route::get('envio/guia/{code}', [\App\Http\Controllers\Tenant\ShipmentController::class, 'publicGuide'])
             ->where('code', '[A-Za-z0-9\-]+')->name('shipments.public.guide')->middleware('throttle:60,1');

        // Ubigeo en cascada (público: lo usa el formulario del cliente y el panel).
        Route::get('envio/ubigeo/provincias/{department}', [\App\Http\Controllers\Tenant\ShipmentController::class, 'provinces'])
             ->where('department', '[0-9]+')->name('shipments.ubigeo.provinces')->middleware('throttle:120,1');
        Route::get('envio/ubigeo/distritos/{province}', [\App\Http\Controllers\Tenant\ShipmentController::class, 'districts'])
             ->where('province', '[0-9]+')->name('shipments.ubigeo.districts')->middleware('throttle:120,1');
        Route::get('envio/ubigeo/buscar', [\App\Http\Controllers\Tenant\ShipmentController::class, 'searchUbigeo'])
             ->name('shipments.ubigeo.search')->middleware('throttle:120,1');
        // Oficinas de Shalom del distrito (copia guardada en el sistema; la
        // llave del API nunca llega al navegador).
        Route::get('envio/agencias-shalom/{district}', [\App\Http\Controllers\Tenant\ShipmentController::class, 'shalomOffices'])
             ->where('district', '[0-9]{6}')->name('shipments.public.shalom_offices')->middleware('throttle:60,1');
        // Tiempo de viaje y flete de Shalom hasta la oficina elegida.
        Route::get('envio/shalom-cotizacion/{office}', [\App\Http\Controllers\Tenant\ShipmentController::class, 'shalomQuote'])
             ->where('office', '[0-9]+')->name('shipments.public.shalom_quote')->middleware('throttle:30,1');
        // Consulta DNI/RUC pública (para el formulario del cliente), con throttle estricto.
        Route::get('envio/consulta/{type}/{number}', [\App\Http\Controllers\Tenant\ShipmentController::class, 'lookupDocument'])
             ->where('type', 'dni|ruc')->where('number', '[0-9]+')
             ->name('shipments.public.lookup')->middleware('throttle:30,1');
        // Cliente existente por documento (autocompletar desde envíos previos).
        Route::get('envio/cliente/{document}', [\App\Http\Controllers\Tenant\ShipmentController::class, 'findClient'])
             ->where('document', '[0-9]+')->name('shipments.public.client')->middleware('throttle:30,1');
        // ── Sorteos: enlace único de invitación del cliente ─────────────
        // El cliente entra con su token, ve el premio y las bases, y acepta.
        // Solo después de aceptar queda registrado como participante.
        Route::get('sorteo/{token}', [\App\Http\Controllers\Tenant\RaffleController::class, 'publicShow'])
             ->where('token', '[A-Za-z0-9]+')
             ->name('raffles.public.show')->middleware('throttle:60,1');
        Route::post('sorteo/{token}', [\App\Http\Controllers\Tenant\RaffleController::class, 'publicAccept'])
             ->where('token', '[A-Za-z0-9]+')
             ->name('raffles.public.accept')->middleware('throttle:20,1');
        Route::post('sorteo/{token}/rechazar', [\App\Http\Controllers\Tenant\RaffleController::class, 'publicDecline'])
             ->where('token', '[A-Za-z0-9]+')
             ->name('raffles.public.decline')->middleware('throttle:20,1');

        // Route::get('/ecommerce/color-ecommerce', [\App\Http\Controllers\Tenant\ConfigurationController::class, 'getColorEcommerce']);

        Route::middleware(['auth', 'redirect.module', 'locked.tenant','check.email.verified'])->group(function () {
            // Route::get('catalogs', 'Tenant\CatalogController@index')->name('tenant.catalogs.index');

            // ─── Registro y Control de Envíos (panel del encargado) ─────────
            Route::prefix('registro-envio')->group(function () {
                Route::get('/', [\App\Http\Controllers\Tenant\ShipmentController::class, 'index'])
                     ->name('shipments.index');

                // ── Arquitectura logística: dashboard, lotes y auditoría ──
                Route::get('tablero', [\App\Http\Controllers\Tenant\ShipmentController::class, 'dashboard'])
                     ->name('shipments.dashboard');
                Route::get('lotes', [\App\Http\Controllers\Tenant\ShipmentController::class, 'batches'])
                     ->name('shipments.batches');
                Route::post('lotes', [\App\Http\Controllers\Tenant\ShipmentController::class, 'storeBatch'])
                     ->name('shipments.batches.store');
                Route::get('lotes/{batch}', [\App\Http\Controllers\Tenant\ShipmentController::class, 'showBatch'])
                     ->whereNumber('batch')->name('shipments.batches.show');
                Route::get('lotes/{batch}/imprimir', [\App\Http\Controllers\Tenant\ShipmentController::class, 'printBatchLabels'])
                     ->whereNumber('batch')->name('shipments.batches.print');
                Route::post('lotes/{batch}/cerrar', [\App\Http\Controllers\Tenant\ShipmentController::class, 'closeBatch'])
                     ->whereNumber('batch')->name('shipments.batches.close');
                Route::post('lotes/{batch}/descartar', [\App\Http\Controllers\Tenant\ShipmentController::class, 'discardBatch'])
                     ->whereNumber('batch')->name('shipments.batches.discard');
                Route::get('sin-guia', [\App\Http\Controllers\Tenant\ShipmentController::class, 'withoutGuide'])
                     ->name('shipments.without_guide');
                Route::get('motorizado', [\App\Http\Controllers\Tenant\ShipmentController::class, 'couriers'])
                     ->name('shipments.couriers');
                Route::get('config-tienda', [\App\Http\Controllers\Tenant\ShipmentController::class, 'settings'])
                     ->name('shipments.settings');
                Route::post('config-tienda', [\App\Http\Controllers\Tenant\ShipmentController::class, 'saveSettings'])
                     ->name('shipments.settings.save');
                Route::get('consulta/{type}/{number}', [\App\Http\Controllers\Tenant\ShipmentController::class, 'lookupDocument'])
                     ->where('type', 'dni|ruc')->where('number', '[0-9]+')
                     ->name('shipments.lookup');
                Route::get('lote-imprimir', [\App\Http\Controllers\Tenant\ShipmentController::class, 'printBatch'])
                     ->name('shipments.print_batch');
                // Revisión del lote: bultos y tamaño de cada pedido antes de imprimir.
                Route::get('lote-revisar', [\App\Http\Controllers\Tenant\ShipmentController::class, 'reviewBatch'])
                     ->name('shipments.print_review');
                Route::post('lote-revisar', [\App\Http\Controllers\Tenant\ShipmentController::class, 'saveBatchReview'])
                     ->name('shipments.print_review.save');
                // Shalom con la cuenta de la tienda, dentro de un lote: crear
                // las guías que faltan e imprimir sus rótulos oficiales juntos.
                Route::post('shalom-guias-lote', [\App\Http\Controllers\Tenant\ShipmentController::class, 'shalomBatchCreate'])
                     ->name('shipments.shalom_batch_create')->middleware('throttle:10,1');
                Route::get('shalom-lote', [\App\Http\Controllers\Tenant\ShipmentController::class, 'shalomBatchPrint'])
                     ->name('shipments.shalom_batch_print');
                Route::get('exportar', [\App\Http\Controllers\Tenant\ShipmentController::class, 'export'])
                     ->name('shipments.export');
                Route::get('buscar-productos', [\App\Http\Controllers\Tenant\ShipmentController::class, 'searchItems'])
                     ->name('shipments.search_items');
                // Verifica un código de pago antes de confirmar (anti-duplicados).
                Route::get('verificar-pago', [\App\Http\Controllers\Tenant\ShipmentController::class, 'checkPaymentCode'])
                     ->name('shipments.check_payment_code');
                // Multipago: un envío acumula varios cobros (monto + código).
                Route::get('{shipment}/pagos', [\App\Http\Controllers\Tenant\ShipmentController::class, 'listPayments'])
                     ->whereNumber('shipment')->name('shipments.payments');
                // Monto total a cobrar del envio (mercaderia + envio). Sin el,
                // los pagos parciales no tienen contra que restar.
                Route::post('{shipment}/monto', [\App\Http\Controllers\Tenant\ShipmentController::class, 'updateAmountDue'])
                     ->whereNumber('shipment')->name('shipments.amount_due');
                Route::post('{shipment}/pagos', [\App\Http\Controllers\Tenant\ShipmentController::class, 'storePayment'])
                     ->whereNumber('shipment')->name('shipments.payments.store');
                Route::post('{shipment}/pagos/{payment}/eliminar', [\App\Http\Controllers\Tenant\ShipmentController::class, 'destroyPayment'])
                     ->whereNumber('shipment')->whereNumber('payment')->name('shipments.payments.destroy');
                // Guía de Remisión precargada desde el envío (no emite: abre el
                // formulario para validar y corregir antes de mandar a SUNAT).
                Route::get('{shipment}/guia-remision', [\App\Http\Controllers\Tenant\ShipmentController::class, 'generateDispatch'])
                     ->whereNumber('shipment')->name('shipments.dispatch_generate');
                Route::post('estado-lote', [\App\Http\Controllers\Tenant\ShipmentController::class, 'statusBulk'])
                     ->name('shipments.status_bulk');
                Route::post('/', [\App\Http\Controllers\Tenant\ShipmentController::class, 'store'])
                     ->name('shipments.store');
                Route::post('{shipment}/subir-guia', [\App\Http\Controllers\Tenant\ShipmentController::class, 'uploadGuide'])
                     ->name('shipments.upload_guide');
                Route::post('{shipment}/editar', [\App\Http\Controllers\Tenant\ShipmentController::class, 'update'])
                     ->name('shipments.update');
                // Edicion que lleva el ID EN EL CUERPO. Existe porque el form
                // del modal tenia action="#": si el JS no alcanzaba a fijar la
                // URL, el POST caia en `store()` y CREABA un envio nuevo en vez
                // de actualizar (quedaban el viejo y el nuevo). Con esta ruta el
                // formulario ya no puede terminar en el alta ni por accidente.
                Route::post('editar', [\App\Http\Controllers\Tenant\ShipmentController::class, 'updateSelf'])
                     ->name('shipments.update_self');
                Route::post('{shipment}/anular', [\App\Http\Controllers\Tenant\ShipmentController::class, 'cancel'])
                     ->name('shipments.cancel');
                Route::post('{shipment}/restaurar', [\App\Http\Controllers\Tenant\ShipmentController::class, 'restore'])
                     ->name('shipments.restore');
                Route::post('{shipment}/modalidad', [\App\Http\Controllers\Tenant\ShipmentController::class, 'changeModality'])
                     ->name('shipments.modality');
                Route::post('{shipment}/quitar-lote', [\App\Http\Controllers\Tenant\ShipmentController::class, 'removeFromBatch'])
                     ->name('shipments.batch_remove');
                Route::get('{shipment}/bitacora', [\App\Http\Controllers\Tenant\ShipmentController::class, 'auditTrail'])
                     ->name('shipments.audit');
                Route::get('{shipment}/comprobante-recojo', [\App\Http\Controllers\Tenant\ShipmentController::class, 'pickupReceipt'])
                     ->name('shipments.pickup_receipt');
                Route::post('{shipment}/estado', [\App\Http\Controllers\Tenant\ShipmentController::class, 'updateStatus'])
                     ->name('shipments.status');
                Route::post('{shipment}/precio', [\App\Http\Controllers\Tenant\ShipmentController::class, 'updatePrice'])
                     ->name('shipments.price');
                Route::post('{shipment}/pago', [\App\Http\Controllers\Tenant\ShipmentController::class, 'confirmPayment'])
                     ->name('shipments.payment');
                Route::post('pago-lote', [\App\Http\Controllers\Tenant\ShipmentController::class, 'confirmPaymentBulk'])
                     ->name('shipments.payment_bulk');
                // Lo llama la vista del rotulo cuando el navegador TERMINA de
                // imprimir: abrirla ya no cuenta como impresion.
                Route::post('{shipment}/impreso', [\App\Http\Controllers\Tenant\ShipmentController::class, 'markLabelPrinted'])
                     ->name('shipments.mark_printed');
                Route::get('{shipment}/imprimir', [\App\Http\Controllers\Tenant\ShipmentController::class, 'printLabel'])
                     ->name('shipments.print');
                Route::get('{shipment}/estado-rapido', [\App\Http\Controllers\Tenant\ShipmentController::class, 'quickStatus'])
                     ->name('shipments.quick_status');
                Route::get('{shipment}/guia', [\App\Http\Controllers\Tenant\ShipmentController::class, 'downloadGuide'])
                     ->name('shipments.guide');
            });
            // ─── Sorteos (panel del administrador) ──────────────────────────
            Route::prefix('sorteos')->group(function () {
                Route::get('/', [\App\Http\Controllers\Tenant\RaffleController::class, 'index'])
                     ->name('raffles.index');
                Route::get('crear', [\App\Http\Controllers\Tenant\RaffleController::class, 'create'])
                     ->name('raffles.create');
                Route::get('buscar-productos', [\App\Http\Controllers\Tenant\RaffleController::class, 'searchItems'])
                     ->name('raffles.search_items');
                Route::post('/', [\App\Http\Controllers\Tenant\RaffleController::class, 'store'])
                     ->name('raffles.store');
                Route::get('{raffle}', [\App\Http\Controllers\Tenant\RaffleController::class, 'show'])
                     ->whereNumber('raffle')->name('raffles.show');
                Route::get('{raffle}/editar', [\App\Http\Controllers\Tenant\RaffleController::class, 'edit'])
                     ->whereNumber('raffle')->name('raffles.edit');
                Route::post('{raffle}/editar', [\App\Http\Controllers\Tenant\RaffleController::class, 'update'])
                     ->whereNumber('raffle')->name('raffles.update');
                Route::get('{raffle}/elegibles', [\App\Http\Controllers\Tenant\RaffleController::class, 'preview'])
                     ->whereNumber('raffle')->name('raffles.preview');
                Route::post('{raffle}/participantes', [\App\Http\Controllers\Tenant\RaffleController::class, 'syncParticipants'])
                     ->whereNumber('raffle')->name('raffles.sync');
                Route::post('{raffle}/invitar', [\App\Http\Controllers\Tenant\RaffleController::class, 'invite'])
                     ->whereNumber('raffle')->name('raffles.invite');
                Route::post('{raffle}/participante/{participant}/invitado', [\App\Http\Controllers\Tenant\RaffleController::class, 'markInvited'])
                     ->whereNumber('raffle')->whereNumber('participant')->name('raffles.mark_invited');
                Route::post('{raffle}/sortear', [\App\Http\Controllers\Tenant\RaffleController::class, 'draw'])
                     ->whereNumber('raffle')->name('raffles.draw');
                Route::post('{raffle}/simular', [\App\Http\Controllers\Tenant\RaffleController::class, 'simulateDraw'])
                     ->whereNumber('raffle')->name('raffles.simulate');
                Route::post('{raffle}/estado', [\App\Http\Controllers\Tenant\RaffleController::class, 'updateStatus'])
                     ->whereNumber('raffle')->name('raffles.status');
                Route::post('{raffle}/ganador/{winner}/entrega', [\App\Http\Controllers\Tenant\RaffleController::class, 'updateDelivery'])
                     ->whereNumber('raffle')->whereNumber('winner')->name('raffles.delivery');
                Route::get('{raffle}/exportar', [\App\Http\Controllers\Tenant\RaffleController::class, 'export'])
                     ->whereNumber('raffle')->name('raffles.export');
                Route::post('{raffle}/eliminar', [\App\Http\Controllers\Tenant\RaffleController::class, 'destroy'])
                     ->whereNumber('raffle')->name('raffles.destroy');
            });

            Route::get('list-reports', 'Tenant\SettingController@listReports');
            Route::get('list-extras', 'Tenant\SettingController@listExtras');
            Route::get('list-settings', 'Tenant\SettingController@indexSettings')->name('tenant.general_configuration.index');
            Route::get('list-banks', 'Tenant\SettingController@listBanks');
            Route::get('list-bank-accounts', 'Tenant\SettingController@listAccountBanks');
            Route::get('list-currencies', 'Tenant\SettingController@listCurrencies');
            Route::get('list-cards', 'Tenant\SettingController@listCards');
            Route::get('list-platforms', 'Tenant\SettingController@listPlatforms');
            Route::get('list-attributes', 'Tenant\SettingController@listAttributes');
            Route::get('list-detractions', 'Tenant\SettingController@listDetractions');
            Route::get('list-units', 'Tenant\SettingController@listUnits');
            Route::get('list-payment-methods', 'Tenant\SettingController@listPaymentMethods');
            Route::get('list-incomes', 'Tenant\SettingController@listIncomes');
            Route::get('list-payments', 'Tenant\SettingController@listPayments');
            Route::get('list-vouchers-type', 'Tenant\SettingController@listVouchersType');
            Route::get('list-transfer-reason-types', 'Tenant\SettingController@listTransferReasonTypes');
            Route::get('list-item-affectations', 'Tenant\SettingController@listItemAffectations');

            Route::get('advanced', 'Tenant\AdvancedController@index')->name('tenant.advanced.index')->middleware('redirect.level');

            Route::get('tasks', 'Tenant\TaskController@index')->name('tenant.tasks.index')->middleware('redirect.level');
            Route::post('tasks/commands', 'Tenant\TaskController@listsCommand');
            Route::post('tasks/tables', 'Tenant\TaskController@tables');
            Route::post('tasks', 'Tenant\TaskController@store');
            Route::delete('tasks/{task}', 'Tenant\TaskController@destroy');

            //Orders
            Route::get('orders', 'Tenant\OrderController@index')->name('tenant_orders_index');
            Route::get('orders/columns', 'Tenant\OrderController@columns');
            Route::get('orders/stats', 'Tenant\OrderController@stats');
            Route::get('orders/status-counts', 'Tenant\OrderController@statusCounts');
            Route::get('orders/source-counts', 'Tenant\OrderController@sourceCounts');
            Route::get('orders/channels', 'Tenant\OrderController@channels');
            Route::get('orders/channel-report', 'Tenant\OrderController@channelReport');
            Route::get('orders/search-items', 'Tenant\OrderController@searchItems');
            // Alta rapida de un producto que no esta en el catalogo, desde el
            // pedido manual. Ver `productoRapido`: se crea como SERVICIO.
            Route::post('orders/producto-rapido', 'Tenant\OrderController@productoRapido');
            Route::get('orders/search-customer', 'Tenant\OrderController@searchCustomer');
            Route::post('orders/manual', 'Tenant\OrderController@storeManual');
            // Edicion de un pedido: solo cliente y lineas, y solo antes de
            // despachar. Los pagos y los datos de envio tienen su propio camino.
            Route::post('orders/{order}/actualizar', 'Tenant\OrderController@updateManual')
                 ->whereNumber('order')->name('orders.update_manual');
            // Corregir con qué se factura el pedido. Antes lo decidía solo el
            // comprador en el checkout y no había forma de arreglarlo.
            // La UNICA modificacion que admite un pedido anulado. Endpoint
            // propio y no el cambio de estado generico: desde el estado 5 el
            // mapa de transiciones sigue sin tener salida.
            Route::post('orders/{order}/restaurar', 'Tenant\OrderController@restaurar')
                 ->whereNumber('order')->name('orders.restore');

            Route::post('orders/{order}/tipo-documento', 'Tenant\OrderController@tipoDocumento')
                 ->whereNumber('order')->name('orders.billing_type');
            // Emitir la nota de venta a mano. Hasta ahora solo se generaba sola
            // en tres flujos y no habia puerta para el resto de pedidos.
            // Venta con productos escritos a mano: propuesta de líneas para revisar.
            Route::get('orders/{order}/nota-venta/preparar', 'Tenant\OrderController@prepararNotaVenta')
                 ->whereNumber('order')->name('orders.sale_note.prepare');
            Route::post('orders/{order}/nota-venta', 'Tenant\OrderController@generarNotaVenta')
                 ->whereNumber('order')->name('orders.sale_note');
            // Verificar o rechazar un cobro. Sirve a las dos tablas de pagos
            // —pedidos y envios— porque la pregunta es la misma.
            Route::post('cobros/{tipo}/{payment}/verificar',
                [\App\Http\Controllers\Tenant\PaymentVerificationController::class, 'verificar'])
                 ->whereIn('tipo', ['order','shipment'])->whereNumber('payment')
                 ->name('payments.verify');
            Route::post('cobros/{tipo}/{payment}/rechazar',
                [\App\Http\Controllers\Tenant\PaymentVerificationController::class, 'rechazar'])
                 ->whereIn('tipo', ['order','shipment'])->whereNumber('payment')
                 ->name('payments.reject');

            // ── Cupones de plataforma (scope=tenant) — propios de este seller ────
            Route::prefix('marketplace/coupons')->name('tenant.marketplace_coupons.')->group(function () {
                Route::get('/',                'Tenant\MarketplaceCouponController@index')->name('index');
                Route::get('records',          'Tenant\MarketplaceCouponController@records')->name('records');
                Route::post('/',               'Tenant\MarketplaceCouponController@store')->name('store');
                Route::put('{id}',             'Tenant\MarketplaceCouponController@update')->name('update')->whereNumber('id');
                Route::post('{id}/toggle',     'Tenant\MarketplaceCouponController@toggle')->name('toggle')->whereNumber('id');
                Route::delete('{id}',          'Tenant\MarketplaceCouponController@destroy')->name('destroy')->whereNumber('id');
                Route::post('{id}/assign',     'Tenant\MarketplaceCouponController@assign')->name('assign')->whereNumber('id');
                Route::get('{id}/assignments', 'Tenant\MarketplaceCouponController@assignments')->name('assignments')->whereNumber('id');
            });

            // Reglas de descuento automático
            Route::get('discount-rules',                'Tenant\DiscountRuleController@index')->name('tenant.discount_rules.index');
            Route::get('discount-rules/records',        'Tenant\DiscountRuleController@records');
            Route::get('discount-rules/tables',         'Tenant\DiscountRuleController@tables');
            Route::get('discount-rules/items/search',   'Tenant\DiscountRuleController@searchItems');
            Route::post('discount-rules',               'Tenant\DiscountRuleController@store');
            Route::delete('discount-rules/{id}',        'Tenant\DiscountRuleController@destroy');
            Route::post('discount-rules/{id}/toggle',   'Tenant\DiscountRuleController@toggle');

            // Webhooks
            Route::prefix('webhooks')->group(function () {
                Route::get('/', 'Tenant\WebhookController@index');
                Route::get('/records', 'Tenant\WebhookController@records');
                Route::get('/tables', 'Tenant\WebhookController@tables');
                Route::post('/', 'Tenant\WebhookController@store');
                Route::delete('/{id}', 'Tenant\WebhookController@destroy');
                Route::post('/{id}/toggle', 'Tenant\WebhookController@toggle');
                Route::get('/{id}/logs', 'Tenant\WebhookController@logs');
                Route::post('/{id}/test', 'Tenant\WebhookController@test');
            });

            // Product Reviews
            Route::prefix('reviews')->group(function () {
                Route::get('/', 'Tenant\ProductReviewController@index');
                Route::post('/', 'Tenant\ProductReviewController@store');
                Route::get('/product/{itemId}', 'Tenant\ProductReviewController@forProduct');
                Route::post('/{id}/moderate', 'Tenant\ProductReviewController@moderate');
            });

            // Ecommerce Reports
            Route::prefix('reports/ecommerce')->group(function () {
                Route::get('/', 'Tenant\EcommerceReportController@index');
                Route::get('/kpis', 'Tenant\EcommerceReportController@kpis');
                Route::get('/daily-sales', 'Tenant\EcommerceReportController@dailySales');
                Route::get('/top-products', 'Tenant\EcommerceReportController@topProducts');
                Route::get('/channels', 'Tenant\EcommerceReportController@channelBreakdown');
                Route::get('/abandoned-carts', 'Tenant\EcommerceReportController@abandonedCartAnalysis');
                Route::get('/sales-by-hour', 'Tenant\EcommerceReportController@salesByHour');
                Route::get('/customer-ltv', 'Tenant\EcommerceReportController@customerLtv');
            });

            // CEO Dashboard
            Route::prefix('dashboard/ceo')->group(function () {
                Route::get('/kpis', function () {
                    return response()->json(app(\App\Services\Tenant\CeoDashboardService::class)->getStrategicKpis(request('establishment_id')));
                });
                Route::get('/cohorts', function () {
                    return response()->json(app(\App\Services\Tenant\CeoDashboardService::class)->getCustomerCohorts());
                });
            });

            // Recommendations
            Route::prefix('recommendations')->group(function () {
                Route::get('/fbt/{itemId}', function ($itemId) {
                    return response()->json(app(\App\Services\Tenant\RecommendationService::class)->frequentlyBoughtTogether((int)$itemId));
                });
                Route::get('/category/{itemId}', function ($itemId) {
                    return response()->json(app(\App\Services\Tenant\RecommendationService::class)->topInCategory((int)$itemId));
                });
                Route::get('/trending', function () {
                    return response()->json(app(\App\Services\Tenant\RecommendationService::class)->trending());
                });
            });

            Route::get('orders/records', 'Tenant\OrderController@records');
            // Ventas por día y por origen (tienda, marketplace, registro).
            Route::get('orders/ventas', 'Tenant\OrderSalesController@summary');
            // CSV del listado FILTRADO. Mismo patron que shipments.export.
            Route::get('orders/export', 'Tenant\OrderController@export')->name('orders.export');
            Route::get('orders/record/{order}', 'Tenant\OrderController@record');
            // UNA fila con la forma del listado, para refrescar sin recargar
            // toda la tabla. Distinta de `record`, que devuelve el formulario.
            Route::get('orders/row/{order}', 'Tenant\OrderController@row')
                 ->whereNumber('order')->name('orders.row');
            // En que pagina cae un pedido con los filtros y el orden activos.
            // La pantalla la usa para volver a poner el ojo sobre el pedido que
            // se acaba de guardar cuando el cambio lo movio de pagina.
            Route::get('orders/locate/{order}', 'Tenant\OrderController@locate')
                 ->whereNumber('order')->name('orders.locate');

            // ── Envío del pedido (Gestión de Pedidos unificada) ──────────────
            // El detalle logístico se consulta y se configura DESDE el pedido.
            // Reusan ShipmentController para no duplicar validación ni bitácora.
            Route::get('orders/{order}/envio', [\App\Http\Controllers\Tenant\ShipmentController::class, 'orderShipmentShow'])
                 ->whereNumber('order')->name('orders.shipment.show');
            Route::post('orders/{order}/envio', [\App\Http\Controllers\Tenant\ShipmentController::class, 'orderShipmentStore'])
                 ->whereNumber('order')->name('orders.shipment.store');
            // Solo el contenido del bulto, desde el editor de productos. El de
            // arriba valida el envio entero y aqui se tocan dos renglones.
            Route::post('orders/{order}/envio/contenido', [\App\Http\Controllers\Tenant\ShipmentController::class, 'orderShipmentContent'])
                 ->whereNumber('order')->name('orders.shipment.content');
            // Lote de impresión desde una selección de PEDIDOS. Las tablas de
            // lotes/impresiones no cambian: cambia desde dónde se inicia.
            // Acciones sobre el ENVIO del pedido, desde Pedidos. Adaptadores:
            // las reglas siguen en ShipmentController. Ver
            // OrderShipmentActionController.
            Route::post('orders/{order}/envio/modalidad', [\App\Http\Controllers\Tenant\OrderShipmentActionController::class, 'modalidad'])
                 ->whereNumber('order')->name('orders.shipment.modality');
            // En espera: el cliente sigue agregando productos (el reloj no corre).
            Route::post('orders/{order}/envio/espera', [\App\Http\Controllers\Tenant\OrderShipmentActionController::class, 'espera'])
                 ->whereNumber('order')->name('orders.shipping.hold');
            Route::post('orders/{order}/envio/anular', [\App\Http\Controllers\Tenant\OrderShipmentActionController::class, 'anular'])
                 ->whereNumber('order')->name('orders.shipment.cancel');
            Route::post('orders/{order}/envio/restaurar', [\App\Http\Controllers\Tenant\OrderShipmentActionController::class, 'restaurar'])
                 ->whereNumber('order')->name('orders.shipment.restore');
            // Tras anular el envío de un paquete que ya salió: reabrirlo en espera.
            Route::post('orders/{order}/envio/postergar', [\App\Http\Controllers\Tenant\OrderShipmentActionController::class, 'postergar'])
                 ->whereNumber('order')->name('orders.shipment.postpone');
            Route::post('orders/{order}/envio/guia', [\App\Http\Controllers\Tenant\OrderShipmentActionController::class, 'guia'])
                 ->whereNumber('order')->name('orders.shipment.guide');

            Route::post('orders/print-batch', [\App\Http\Controllers\Tenant\ShipmentController::class, 'orderPrintBatch'])
                 ->name('orders.print_batch');
            // Subpantalla de lotes: deja de ser un módulo suelto del menú.
            Route::get('orders/print-batches', [\App\Http\Controllers\Tenant\ShipmentController::class, 'batches'])
                 ->name('orders.print_batches');
            // ── Lo que Pedidos hace SOBRE un envio concreto ──────────────
            //
            // Segundo tramo de la mudanza. Mismo controlador —el rotulo cuenta
            // impresiones, exige motivo al reimprimir y deja bitacora; la guia
            // de remision precarga y no emite— pero con URL propia.
            //
            // Con esto Pedidos deja de nombrar `registro-envio` en ningun
            // sitio. El dia que el prefijo caiga, no hay que tocar Pedidos.
            //
            // El ubigeo se duplica bajo `orders/` a proposito: el original es
            // PUBLICO (lo usa el formulario del cliente) y este va detras de
            // `auth` como el resto del panel. Misma consulta, dos puertas con
            // permisos distintos, que es justo lo que hay que separar antes de
            // poder tocar la puerta publica.
            Route::get('orders/envio/{shipment}/rotulo', [\App\Http\Controllers\Tenant\ShipmentController::class, 'printLabel'])
                 ->whereNumber('shipment')->name('orders.shipping.label');
            // Shalom sin guía: salir con el rótulo de la tienda (guía en mostrador).
            Route::post('orders/envio/{shipment}/rotulo-tienda', [\App\Http\Controllers\Tenant\ShipmentController::class, 'useStoreLabel'])
                 ->whereNumber('shipment')->name('orders.shipping.store_label');
            Route::get('orders/envio/{shipment}/guia-remision', [\App\Http\Controllers\Tenant\ShipmentController::class, 'generateDispatch'])
                 ->whereNumber('shipment')->name('orders.shipping.dispatch');
            Route::get('orders/envio/{shipment}/guia', [\App\Http\Controllers\Tenant\ShipmentController::class, 'downloadGuide'])
                 ->whereNumber('shipment')->name('orders.shipping.guide_file');
            // Shalom con instancia (plan Pro/Business): crear la guía en la
            // cuenta de la tienda y bajar su rótulo oficial.
            Route::post('orders/{order}/envio/shalom-guia', [\App\Http\Controllers\Tenant\OrderShipmentActionController::class, 'shalomGuia'])
                 ->whereNumber('order')->name('orders.shipping.shalom_guide')->middleware('throttle:10,1');
            // Declaración jurada sugerida por las categorías del pedido (solo lectura).
            Route::get('orders/{order}/envio/shalom-declaracion', [\App\Http\Controllers\Tenant\OrderShipmentActionController::class, 'shalomDeclaracion'])
                 ->whereNumber('order')->name('orders.shipping.shalom_declaration')->middleware('throttle:30,1');
            // Cambios sobre la guía ya creada (autogestiones de Shalom).
            Route::post('orders/{order}/envio/shalom-clave', [\App\Http\Controllers\Tenant\OrderShipmentActionController::class, 'shalomClave'])
                 ->whereNumber('order')->name('orders.shipping.shalom_clave')->middleware('throttle:10,1');
            Route::post('orders/{order}/envio/shalom-cambio', [\App\Http\Controllers\Tenant\OrderShipmentActionController::class, 'shalomCambio'])
                 ->whereNumber('order')->name('orders.shipping.shalom_change')->middleware('throttle:6,1');
            Route::post('orders/{order}/envio/shalom-cambio/confirmar', [\App\Http\Controllers\Tenant\OrderShipmentActionController::class, 'shalomCambioConfirmar'])
                 ->whereNumber('order')->name('orders.shipping.shalom_change_confirm')->middleware('throttle:10,1');
            Route::post('orders/{order}/envio/shalom-sincronizar', [\App\Http\Controllers\Tenant\OrderShipmentActionController::class, 'shalomSincronizar'])
                 ->whereNumber('order')->name('orders.shipping.shalom_sync')->middleware('throttle:10,1');
            Route::get('orders/envio/{shipment}/shalom-ticket', [\App\Http\Controllers\Tenant\ShipmentController::class, 'shalomVoucher'])
                 ->whereNumber('shipment')->name('orders.shipping.shalom_voucher');
            Route::get('orders/envio/{shipment}/shalom-imprimir', [\App\Http\Controllers\Tenant\ShipmentController::class, 'shalomPrint'])
                 ->whereNumber('shipment')->name('orders.shipping.shalom_print');
            Route::get('orders/envio/{shipment}/shalom-rotulo', [\App\Http\Controllers\Tenant\ShipmentController::class, 'shalomLabel'])
                 ->whereNumber('shipment')->name('orders.shipping.shalom_label');
            Route::post('orders/{order}/envio/shalom-quitar', [\App\Http\Controllers\Tenant\OrderShipmentActionController::class, 'shalomQuitar'])
                 ->whereNumber('order')->name('orders.shipping.shalom_remove')->middleware('throttle:10,1');
            Route::get('orders/ubigeo/provincias/{department}', [\App\Http\Controllers\Tenant\ShipmentController::class, 'provinces'])
                 ->name('orders.shipping.provinces');
            Route::get('orders/ubigeo/distritos/{province}', [\App\Http\Controllers\Tenant\ShipmentController::class, 'districts'])
                 ->name('orders.shipping.districts');
            Route::get('orders/ubigeo/buscar', [\App\Http\Controllers\Tenant\ShipmentController::class, 'searchUbigeo'])
                 ->name('orders.shipping.ubigeo_search');

            // ── Las cuatro pantallas que se mudan de «Registro de Envios» ──
            //
            // Mismo controlador y mismas vistas: lo que cambia es la URL y por
            // donde se entra. El panel de Envios se retira del menu —dio de
            // alta DOS envios en toda su vida, frente a los 268 que entraron
            // por el formulario publico— pero sus cuatro pantallas de apoyo
            // siguen haciendo falta, y ahora cuelgan de Pedidos.
            //
            // Reescribirlas no aportaria nada: son las mismas reglas, la misma
            // bitacora y la misma configuracion. Lo que se mueve es la puerta.
            //
            // Las rutas viejas `registro-envio/*` SIGUEN vivas: las usa el
            // formulario publico, que no se toca, y las propias vistas para
            // sus enlaces internos.
            Route::get('orders/config-envios', [\App\Http\Controllers\Tenant\ShipmentController::class, 'settings'])
                 ->name('orders.shipping.settings');
            Route::post('orders/config-envios', [\App\Http\Controllers\Tenant\ShipmentController::class, 'saveSettings'])
                 ->name('orders.shipping.settings.save');
            Route::get('orders/reparto-domicilio', [\App\Http\Controllers\Tenant\ShipmentController::class, 'couriers'])
                 ->name('orders.shipping.couriers');
            Route::get('orders/tablero-logistico', [\App\Http\Controllers\Tenant\ShipmentController::class, 'dashboard'])
                 ->name('orders.shipping.dashboard');

            Route::get('orders/{order}/status-logs', 'Tenant\OrderController@statusLogs')->where('order', '[0-9]+');
            Route::get('orders/payment-catalogs', 'Tenant\OrderController@paymentCatalogs');

            // WhatsApp — Configuración y panel de control
            // RBAC: whatsapp.view (ver), whatsapp.config (editar), whatsapp.send_test (probar).
            // super-admin y type=admin legacy bypasean (ver CheckPermission middleware).
            Route::middleware('permission:whatsapp.view')->group(function () {
                Route::get('whatsapp/settings', 'Tenant\WhatsAppSettingsController@index');
                Route::get('whatsapp/settings/data', 'Tenant\WhatsAppSettingsController@data');
                Route::get('whatsapp/settings/templates', 'Tenant\WhatsAppSettingsController@templates');
                Route::get('whatsapp/settings/logs', 'Tenant\WhatsAppSettingsController@logs');
                Route::get('whatsapp/dashboard', 'Tenant\WhatsAppSettingsController@dashboardIndex');
                Route::get('whatsapp/dashboard/data', 'Tenant\WhatsAppSettingsController@dashboardData');
            });
            Route::middleware('permission:whatsapp.config')->group(function () {
                Route::put('whatsapp/settings', 'Tenant\WhatsAppSettingsController@update');
                // WhatsApp de la tienda por QR (Evolution, como el Pro 9).
                Route::post('whatsapp/conexion/conectar', 'Tenant\WhatsAppConnectionController@conectar');
                Route::get('whatsapp/conexion/qr', 'Tenant\WhatsAppConnectionController@qr');
                Route::post('whatsapp/conexion/desconectar', 'Tenant\WhatsAppConnectionController@desconectar');
            });
            // Estado y envío de comprobantes: los usa el botón «Enviar» de
            // nota de venta / boleta / factura, que ve cualquiera que emite.
            Route::get('whatsapp/conexion', 'Tenant\WhatsAppConnectionController@estado');
            // Celular del responsable (ventana obligatoria del panel)
            Route::post('cuenta/celular-responsable', 'Tenant\OwnerPhoneController@store')
                ->middleware('throttle:10,1')->name('tenant.owner_phone.store');
            Route::post('whatsapp/conexion/documento', 'Tenant\WhatsAppConnectionController@enviarDocumento');
            Route::middleware('permission:whatsapp.send_test')->group(function () {
                Route::post('whatsapp/settings/test', 'Tenant\WhatsAppSettingsController@test');
            });
            //Route::get('orders/print/{external_id}/{format?}', 'Tenant\OrderController@toPrint');
            Route::post('statusOrder/update/', 'Tenant\OrderController@updateStatusOrders');
            Route::get('orders/pdf/{id}', 'Tenant\OrderController@pdf')->where('id', '[0-9]+');

            //warehouse
            Route::post('orders/warehouse', 'Tenant\OrderController@searchWarehouse');
            Route::get('orders/tables', 'Tenant\OrderController@tables');

            // ─── Sistema Logístico — Cola del Almacén ──────────────────────────────
            Route::prefix('logistic')->group(function () {
                // Panel Vue del almacenero
                Route::get('warehouse-queue', function () {
                    $tenancy = app(\Hyn\Tenancy\Environment::class);
                    return view('tenant.logistic.warehouse_queue', [
                        'tenant_uuid'  => $tenancy->tenant()?->uuid ?? '',
                        'warehouse_id' => auth()->user()?->establishment?->warehouse?->id,
                    ]);
                })->name('logistic.warehouse_queue');

                // ── Cola de Notas de Venta — módulo almacén ──────────────────
                // Roles: admin, warehouse
                Route::prefix('sale-notes')->group(function () {
                    Route::get('queue', [\App\Http\Controllers\Tenant\Logistic\WarehouseDispatchController::class, 'index'])
                         ->name('logistic.sale_notes.queue');
                    Route::get('queue-count', [\App\Http\Controllers\Tenant\Logistic\WarehouseDispatchController::class, 'queueCount'])
                         ->name('logistic.sale_notes.queue_count');

                    Route::get('queue/labels/batch', [\App\Http\Controllers\Tenant\Logistic\WarehouseDispatchController::class, 'printBatchLabels'])
                         ->name('logistic.sale_notes.labels_batch');
                    Route::get('queue/{saleNote}/label-html', [\App\Http\Controllers\Tenant\Logistic\WarehouseDispatchController::class, 'labelHtml'])
                         ->name('logistic.sale_notes.label_html');

                    Route::get('queue/{saleNote}', [\App\Http\Controllers\Tenant\Logistic\WarehouseDispatchController::class, 'show'])
                         ->name('logistic.sale_notes.show');
                    Route::get('queue/{saleNote}/detail', [\App\Http\Controllers\Tenant\Logistic\WarehouseDispatchController::class, 'detail'])
                         ->name('logistic.sale_notes.detail');
                    Route::get('stock-by-item/{item}', [\App\Http\Controllers\Tenant\Logistic\WarehouseDispatchController::class, 'stockByItem'])
                         ->name('logistic.stock_by_item');

                    Route::post('queue/{saleNote}/process', [\App\Http\Controllers\Tenant\Logistic\WarehouseDispatchController::class, 'process'])
                         ->name('logistic.sale_notes.process');

                    Route::post('queue/{saleNote}/ready', [\App\Http\Controllers\Tenant\Logistic\WarehouseDispatchController::class, 'ready'])
                         ->name('logistic.sale_notes.ready');

                    Route::post('queue/{saleNote}/dispatch', [\App\Http\Controllers\Tenant\Logistic\WarehouseDispatchController::class, 'dispatchOrder'])
                         ->name('logistic.sale_notes.dispatch');
                    Route::post('queue/{saleNote}/pickup', [\App\Http\Controllers\Tenant\Logistic\WarehouseDispatchController::class, 'confirmPickup'])
                         ->name('logistic.sale_notes.pickup');
                    Route::post('queue/{saleNote}/cancel', [\App\Http\Controllers\Tenant\Logistic\WarehouseDispatchController::class, 'cancelPreparation'])
                         ->name('logistic.sale_notes.cancel');
                    Route::post('queue/{saleNote}/annul', [\App\Http\Controllers\Tenant\Logistic\WarehouseDispatchController::class, 'annulDispatch'])
                         ->name('logistic.sale_notes.annul');

                    Route::get('history', [\App\Http\Controllers\Tenant\Logistic\WarehouseDispatchController::class, 'history'])
                         ->name('logistic.sale_notes.history');
                    Route::get('queue/{saleNote}/label', [\App\Http\Controllers\Tenant\Logistic\WarehouseDispatchController::class, 'printLabel'])
                         ->name('logistic.sale_notes.label');
                    Route::get('shipping-guide/{guide}/pdf', [\App\Http\Controllers\Tenant\Logistic\WarehouseDispatchController::class, 'downloadGuidePdf'])
                         ->name('logistic.shipping_guide.pdf');
                });

                // Gestión de couriers (admin)
                Route::prefix('courier-companies')->group(function () {
                    Route::get('/', [\App\Http\Controllers\Tenant\Logistic\CourierCompanyController::class, 'index'])
                         ->name('logistic.couriers.index');
                    Route::get('/list', [\App\Http\Controllers\Tenant\Logistic\CourierCompanyController::class, 'list'])
                         ->name('logistic.couriers.list');
                    Route::post('/', [\App\Http\Controllers\Tenant\Logistic\CourierCompanyController::class, 'store'])
                         ->name('logistic.couriers.store');
                    Route::put('{courier}', [\App\Http\Controllers\Tenant\Logistic\CourierCompanyController::class, 'update'])
                         ->name('logistic.couriers.update');
                    Route::delete('{courier}', [\App\Http\Controllers\Tenant\Logistic\CourierCompanyController::class, 'destroy'])
                         ->name('logistic.couriers.destroy');
                });

                // ── Dashboard ────────────────────────────────────────────────
                Route::get('dashboard', [\App\Http\Controllers\Tenant\Logistic\DashboardController::class, 'index'])
                     ->name('logistic.dashboard');

                // ── API JSON para el Vue (usa sesión web, no token) ───────────
                Route::get('queue-json', [\App\Http\Controllers\Tenant\Logistic\WarehouseQueueController::class, 'index'])
                     ->name('logistic.queue_json');
                Route::post('queue-json/{saleNote}/start-preparation', [\App\Http\Controllers\Tenant\Logistic\WarehouseQueueController::class, 'startPreparation'])
                     ->name('logistic.queue_json.start');
                Route::post('queue-json/{saleNote}/cancel', [\App\Http\Controllers\Tenant\Logistic\WarehouseQueueController::class, 'cancel'])
                     ->name('logistic.queue_json.cancel');
                Route::patch('queue-json/{saleNote}/update-shipping', [\App\Http\Controllers\Tenant\Logistic\WarehouseQueueController::class, 'updateShipping'])
                     ->name('logistic.queue_json.update_shipping');
                Route::post('queue-json/{saleNote}/ready', [\App\Http\Controllers\Tenant\Logistic\WarehouseQueueController::class, 'markReady'])
                     ->name('logistic.queue_json.ready');
                Route::post('queue-json/{saleNote}/dispatch', [\App\Http\Controllers\Tenant\Logistic\WarehouseQueueController::class, 'dispatchOrder'])
                     ->name('logistic.queue_json.dispatch');
                Route::get('queue-json/{saleNote}/stock-movements', [\App\Http\Controllers\Tenant\Logistic\WarehouseQueueController::class, 'stockMovements'])
                     ->name('logistic.queue_json.stock_movements');

                // ── Devoluciones ─────────────────────────────────────────────
                Route::prefix('returns')->group(function () {
                    Route::get('/', [\App\Http\Controllers\Tenant\Logistic\ReturnController::class, 'index'])
                         ->name('logistic.returns.index');
                    Route::get('/create', [\App\Http\Controllers\Tenant\Logistic\ReturnController::class, 'create'])
                         ->name('logistic.returns.create');
                    Route::get('/search', [\App\Http\Controllers\Tenant\Logistic\ReturnController::class, 'searchOrder'])
                         ->name('logistic.returns.search');
                    Route::post('/', [\App\Http\Controllers\Tenant\Logistic\ReturnController::class, 'store'])
                         ->name('logistic.returns.store');
                    Route::get('/{return}', [\App\Http\Controllers\Tenant\Logistic\ReturnController::class, 'show'])
                         ->name('logistic.returns.show');
                    Route::patch('/{return}/process', [\App\Http\Controllers\Tenant\Logistic\ReturnController::class, 'process'])
                         ->name('logistic.returns.process');
                });
            });

            Route::get('orders/tables/item/{internal_id}', 'Tenant\OrderController@item');

            //Status Orders
            Route::get('statusOrder/records', 'Tenant\StatusOrdersController@records');

            //Company
            Route::get('companies/create', 'Tenant\CompanyController@create')->name('tenant.companies.create')->middleware('redirect.level');
            Route::get('companies/tables', 'Tenant\CompanyController@tables');
            Route::get('companies/record', 'Tenant\CompanyController@record');
            Route::post('companies', 'Tenant\CompanyController@store');
            Route::post('companies/uploads', 'Tenant\CompanyController@uploadFile');
            Route::post('companies/uploads', 'Tenant\CompanyController@uploadFile');
            Route::delete('companies/delete-logo', 'Tenant\CompanyController@deleteLogo');
            Route::get('companies/pse-providers', 'Tenant\CompanyController@getPseProviders');

            //configuracion envio documento a pse
            Route::post('companies/store-send-pse', 'Tenant\CompanyController@storeSendPse');
            Route::get('companies/record-send-pse', 'Tenant\CompanyController@recordSendPse');

            //configuracion WhatsApp Api
            Route::post('companies/store-whatsapp-api', 'Tenant\CompanyController@storeWhatsAppApi');
            Route::get('companies/record-whatsapp-api', 'Tenant\CompanyController@recordWhatsAppApi');


            //Card Brands
            Route::get('card_brands/records', 'Tenant\CardBrandController@records');
            Route::get('card_brands/record/{card_brand}', 'Tenant\CardBrandController@record');
            Route::post('card_brands', 'Tenant\CardBrandController@store');
            Route::delete('card_brands/{card_brand}', 'Tenant\CardBrandController@destroy');

            //Configurations
            Route::get('configurations/sale-notes', 'Tenant\SaleNoteController@SetAdvanceConfiguration')->name('tenant.sale_notes.configuration')->middleware('redirect.level');
            Route::post('configurations/sale-notes', 'Tenant\SaleNoteController@SaveSetAdvanceConfiguration');
            Route::get('configurations/addSeeder', 'Tenant\ConfigurationController@addSeeder');
            Route::get('configurations/preprinted/addSeeder', 'Tenant\ConfigurationController@addPreprintedSeeder');
            Route::get('configurations/getFormats', 'Tenant\ConfigurationController@getFormats');
            Route::get('configurations/preprinted/getFormats', 'Tenant\ConfigurationController@getPreprintedFormats');
            Route::get('configurations/create', 'Tenant\ConfigurationController@create')->name('tenant.configurations.create');
            Route::get('configurations/record', 'Tenant\ConfigurationController@record');
            Route::post('configurations', 'Tenant\ConfigurationController@store');
            Route::post('configurations/apiruc', 'Tenant\ConfigurationController@storeApiRuc');
            Route::post('configurations/icbper', 'Tenant\ConfigurationController@icbper');
            Route::post('configurations/changeFormat', 'Tenant\ConfigurationController@changeFormat');
            Route::post('configurations/saveColumnsConfig', 'Tenant\ConfigurationController@saveColumnsConfig');
            Route::get('configurations/getColumnsConfig', 'Tenant\ConfigurationController@getColumnsConfig');
            Route::get('configurations/tables', 'Tenant\ConfigurationController@tables');
            Route::get('configurations/visual_defaults', 'Tenant\ConfigurationController@visualDefaults')->name('visual_defaults');
            Route::get('configurations/visual/get_menu', 'Tenant\ConfigurationController@visualGetMenu')->name('visual_get_menu');
            Route::post('configurations/visual/set_menu', 'Tenant\ConfigurationController@visualSetMenu')->name('visual_set_menu');
            Route::post('configurations/visual_settings', 'Tenant\ConfigurationController@visualSettings')->name('visual-settings');
            Route::post('configurations/visual/upload_skin', 'Tenant\ConfigurationController@visualUploadSkin')->name('visual_upload_skin');
            Route::post('configurations/visual/delete_skin', 'Tenant\ConfigurationController@visualDeleteSkin')->name('visual_delete_skin');
            Route::get('configurations/pdf_templates', 'Tenant\ConfigurationController@pdfTemplates')->name('tenant.advanced.pdf_templates');
            Route::get('configurations/pdf_guide_templates', 'Tenant\ConfigurationController@pdfGuideTemplates')->name('tenant.advanced.pdf_guide_templates');
            Route::get('configurations/pdf_preprinted_templates', 'Tenant\ConfigurationController@pdfPreprintedTemplates')->name('tenant.advanced.pdf_preprinted_templates');
            Route::post('configurations/uploads', 'Tenant\ConfigurationController@uploadFile');
            Route::post('configurations/preprinted/generateDispatch', 'Tenant\ConfigurationController@generateDispatch');
            Route::get('configurations/preprinted/{template}', 'Tenant\ConfigurationController@show');
            Route::get('configurations/change-mode', 'Tenant\ConfigurationController@changeMode')->name('settings.change_mode');

            Route::get('configurations/templates/ticket/refresh', 'Tenant\ConfigurationController@refreshTickets');
            Route::get('configurations/pdf_templates/ticket', 'Tenant\ConfigurationController@pdfTicketTemplates')->name('tenant.advanced.pdf_ticket_templates');
            Route::get('configurations/templates/ticket/records', 'Tenant\ConfigurationController@getTicketFormats');
            Route::post('configurations/templates/ticket/update', 'Tenant\ConfigurationController@changeTicketFormat');
            Route::get('configurations/apiruc', 'Tenant\ConfigurationController@apiruc');

            Route::post('configurations/pdf-footer-images', 'Tenant\ConfigurationController@pdfFooterImages');
            Route::get('configurations/get-pdf-footer-images', 'Tenant\ConfigurationController@getPdfFooterImages');

            //Certificates
            Route::get('certificates/record', 'Tenant\CertificateController@record');
            Route::post('certificates/uploads', 'Tenant\CertificateController@uploadFile');
            Route::delete('certificates', 'Tenant\CertificateController@destroy');

            //Certificates Qz Tray
            Route::get('certificates-qztray/record', 'Tenant\CertificateQzTrayController@record');
            Route::post('certificates-qztray/uploads', 'Tenant\CertificateQzTrayController@uploadFileQzTray');
            Route::delete('certificates-qztray', 'Tenant\CertificateQzTrayController@destroy');
            Route::get('certificates-qztray/private', 'Tenant\CertificateQzTrayController@private');
            Route::get('certificates-qztray/digital', 'Tenant\CertificateQzTrayController@digital');
            Route::get('certificates-qztray/download', 'Tenant\CertificateQzTrayController@download');

            //Establishments
            Route::get('establishments', 'Tenant\EstablishmentController@index')->name('tenant.establishments.index');
            Route::get('establishments/create', 'Tenant\EstablishmentController@create');
            Route::get('establishments/tables', 'Tenant\EstablishmentController@tables');
            Route::get('establishments/record/{establishment}', 'Tenant\EstablishmentController@record');
            Route::post('establishments', 'Tenant\EstablishmentController@store');
            Route::get('establishments/records', 'Tenant\EstablishmentController@records');
            Route::delete('establishments/{establishment}', 'Tenant\EstablishmentController@destroy');
            Route::get('establishments/getEstablishmentActive', 'Tenant\EstablishmentController@getEstablishmentActive');
            Route::get('establishments/codes', 'Tenant\EstablishmentController@getCodes');

            //Bank Accounts
            Route::get('bank_accounts', 'Tenant\BankAccountController@index')->name('tenant.bank_accounts.index');
            Route::get('bank_accounts/records', 'Tenant\BankAccountController@records');
            Route::get('bank_accounts/create', 'Tenant\BankAccountController@create');
            Route::get('bank_accounts/tables', 'Tenant\BankAccountController@tables');
            Route::get('bank_accounts/record/{bank_account}', 'Tenant\BankAccountController@record');
            Route::post('bank_accounts', 'Tenant\BankAccountController@store');
            Route::delete('bank_accounts/{bank_account}', 'Tenant\BankAccountController@destroy');

            //Series
            Route::get('series/records/{establishment}/{document_type?}', 'Tenant\SeriesController@records');
            Route::get('series/create', 'Tenant\SeriesController@create');
            Route::get('series/tables', 'Tenant\SeriesController@tables');
            Route::post('series', 'Tenant\SeriesController@store');
            Route::delete('series/{series}', 'Tenant\SeriesController@destroy');

            //Users
            Route::get('users', 'Tenant\UserController@index')->name('tenant.users.index');
            Route::get('users/create', 'Tenant\UserController@create')->name('tenant.users.create');
            Route::get('users/tables', 'Tenant\UserController@tables');
            Route::get('users/record/{user}', 'Tenant\UserController@record');
            Route::post('users', 'Tenant\UserController@store');
            Route::post('users/token/{user}', 'Tenant\UserController@regenerateToken');
            Route::get('users/records', 'Tenant\UserController@records');
            Route::delete('users/{user}', 'Tenant\UserController@destroy');
            Route::post('users/change-active', 'Tenant\UserController@changeActive');

            //ChargeDiscounts
            Route::get('charge_discounts', 'Tenant\ChargeDiscountController@index')->name('tenant.charge_discounts.index');
            Route::get('charge_discounts/records/{type}', 'Tenant\ChargeDiscountController@records');
            Route::get('charge_discounts/create', 'Tenant\ChargeDiscountController@create');
            Route::get('charge_discounts/tables/{type}', 'Tenant\ChargeDiscountController@tables');
            Route::get('charge_discounts/record/{charge}', 'Tenant\ChargeDiscountController@record');
            Route::post('charge_discounts', 'Tenant\ChargeDiscountController@store');
            Route::delete('charge_discounts/{charge}', 'Tenant\ChargeDiscountController@destroy');

            //Items Ecommerce
            Route::get('items_ecommerce', 'Tenant\ItemController@index_ecommerce')->name('tenant.items_ecommerce.index');

            //Items
            Route::get('items', 'Tenant\ItemController@index')->name('tenant.items.index')->middleware('redirect.level');
            Route::get('services', 'Tenant\ItemController@indexServices')->name('tenant.services')->middleware('redirect.level');
            Route::get('items/columns', 'Tenant\ItemController@columns');
            Route::get('items/records', 'Tenant\ItemController@records');
            Route::get('items/tables', 'Tenant\ItemController@tables');
            Route::get('items/record/{item}', 'Tenant\ItemController@record');
            Route::post('items', 'Tenant\ItemController@store');
            Route::post('items/destroyMassive', 'Tenant\ItemController@destroyMassive');
            // Retirar = sacar de circulación sin borrar, para los productos que ya
            // figuran en ventas o compras y por eso no se pueden eliminar.
            Route::post('items/retireMassive', 'Tenant\ItemController@retireMassive');
            Route::post('items/{item}/retire', 'Tenant\ItemController@retire');
            Route::post('items/{item}/restore', 'Tenant\ItemController@restoreRetired');
            Route::delete('items/{item}', 'Tenant\ItemController@destroy');
            Route::delete('items/item-unit-type/{item}', 'Tenant\ItemController@destroyItemUnitType');
            Route::post('items/import', 'Tenant\ItemController@import');
            Route::post('items/import/restaurant', 'Tenant\ItemController@importRestaurant');
            Route::post('items/catalog', 'Tenant\ItemController@catalog');
            Route::get('items/import/tables', 'Tenant\ItemController@tablesImport');
            Route::post('items/upload', 'Tenant\ItemController@upload');
            // F2: pipeline async — encola job, frontend hace polling
            Route::post('items/upload-async', 'Tenant\ItemController@uploadAsync');
            Route::get('items/upload-jobs/{uuid}', 'Tenant\ItemController@uploadJobStatus');
            // Quitar el fondo de la imagen principal (Photoroom; apagado sin clave)
            Route::get('items/remove-background/status', 'Tenant\ItemBackgroundController@status');
            Route::post('items/remove-background', 'Tenant\ItemBackgroundController@remove');
            Route::post('items/visible_store', 'Tenant\ItemController@visibleStore');
            Route::post('items/quick-price', 'Tenant\ItemController@quickPrice');
            // Ajustar stock desde la Tienda virtual (mismo servicio que variantes)
            Route::get('items/quick-stock/{id}', 'Tenant\ItemController@quickStockRecord');
            Route::post('items/quick-stock', 'Tenant\ItemController@quickStock');
            // Política de envío de la tienda (tienda online + marketplace + anuncios)
            Route::get('store-shipping', 'Tenant\StoreShippingController@show');
            Route::post('store-shipping', 'Tenant\StoreShippingController@save');
            Route::post('store-shipping/preview', 'Tenant\StoreShippingController@preview');
            Route::get('store-shipping/shalom-offices', 'Tenant\StoreShippingController@shalomOffices');
            Route::post('store-shipping/shalom-account', 'Tenant\StoreShippingController@shalomAccount');
            // Política de cambios y devoluciones (datos → texto de la página pública)
            Route::get('store-returns', 'Tenant\StoreReturnsController@show');
            Route::post('store-returns', 'Tenant\StoreReturnsController@save');
            Route::post('store-returns/preview', 'Tenant\StoreReturnsController@preview');
            // Solicitar publicidad de la tienda a ebaemy (Tienda virtual → Publicidad)
            Route::get('ad-requests', 'Tenant\AdRequestController@index');
            Route::post('ad-requests', 'Tenant\AdRequestController@store');
            // Guías de novedades: ¿ya la vio este usuario? (FeatureTour.vue)
            Route::get('feature-tours/{key}', 'Tenant\FeatureTourController@show');
            Route::post('feature-tours/{key}', 'Tenant\FeatureTourController@store');
            // Distribuir catálogo a tiendas hijas (PRO 9) — Tienda Virtual → Distribuir catálogo
            Route::get('catalog-distribution', 'Tenant\CatalogDistributionController@index')->name('tenant.catalog_distribution.index');
            Route::get('catalog-distribution/records', 'Tenant\CatalogDistributionController@records');
            Route::get('catalog-distribution/search-items', 'Tenant\CatalogDistributionController@searchItems');
            Route::post('catalog-distribution/targets', 'Tenant\CatalogDistributionController@store');
            Route::put('catalog-distribution/targets/{id}', 'Tenant\CatalogDistributionController@update');
            Route::delete('catalog-distribution/targets/{id}', 'Tenant\CatalogDistributionController@destroy');
            Route::post('catalog-distribution/targets/{id}/test', 'Tenant\CatalogDistributionController@test');
            Route::post('catalog-distribution/targets/{id}/resend-all', 'Tenant\CatalogDistributionController@resendAll');
            Route::post('catalog-distribution/targets/{id}/send-one', 'Tenant\CatalogDistributionController@sendOne');
            Route::get('catalog-distribution/targets/{id}/logs', 'Tenant\CatalogDistributionController@logs');
            Route::get('catalog-distribution/targets/{id}/sales', 'Tenant\CatalogDistributionController@sales');
            Route::post('items/marketplace-toggle', 'Tenant\ItemController@marketplaceToggle');
            Route::post('items/saga-toggle',         'Tenant\ItemController@sagaToggle');
            Route::get('items/marketplace-stats',    'Tenant\ItemController@marketplaceStats');
            // Dashboard analytics del marketplace (vista completa con charts +
            // KPIs + top productos). El endpoint marketplace-stats sigue
            // existiendo para los widgets compactos del listado de productos.
            Route::get('marketplace-dashboard',                  'Tenant\ItemController@marketplaceDashboardView')->name('tenant.marketplace.dashboard');
            Route::get('items/marketplace-dashboard-data',       'Tenant\ItemController@marketplaceDashboardData');
            Route::post('items/bulk-channel',        'Tenant\ItemController@bulkChannel');
            Route::post('items/marketplace-publish-all-store', 'Tenant\ItemController@publishAllStoreToMarketplace');
            // Aviso del Inicio: «publica tus productos en el marketplace»
            Route::get('items/marketplace-invite', 'Tenant\ItemController@marketplaceInvite');
            Route::get('items/channel-stats',        'Tenant\ItemController@channelStats');
            // Aviso de Tienda virtual: pedidos en línea «Por confirmar».
            Route::get('items/pending-orders',       'Tenant\ItemController@pendingOrders');
            // Borrador de descripción redactado por Claude (no guarda nada).
            Route::post('items/describe-draft',      'Tenant\ItemController@describeDraft')->middleware('throttle:30,1,items-describe');

            // Shipping zones (configuración del tenant)
            Route::get('shipping-zones',              'Tenant\ShippingZoneController@index');
            Route::get('shipping-zones/records',      'Tenant\ShippingZoneController@records');
            Route::get('shipping-zones/tables',       'Tenant\ShippingZoneController@tables');
            Route::get('shipping-zones/record/{id}',  'Tenant\ShippingZoneController@record');
            Route::post('shipping-zones',             'Tenant\ShippingZoneController@store');
            Route::put('shipping-zones/{id}',         'Tenant\ShippingZoneController@update');
            Route::delete('shipping-zones/{id}',      'Tenant\ShippingZoneController@destroy');

            // Homologacion de marcas (obligatoria: Saga solo acepta las suyas).
            Route::get('marketplace/marcas-saga', 'Tenant\MarketplaceController@sagaBrandsPanel')->name('tenant.saga.brands_panel');

            // Atributos obligatorios por producto (varian por categoria).
            Route::get('marketplace/atributos-saga', 'Tenant\MarketplaceController@sagaAttributesPanel')->name('tenant.saga.attributes_panel');

            // Peso y medidas: el dato que frena mas publicaciones en Saga.
            Route::get('marketplace/peso-medidas',        'Tenant\MarketplaceController@sagaDimensionsPanel')->name('tenant.saga.dimensions_panel');
            Route::post('marketplace/peso-medidas',       'Tenant\MarketplaceController@saveItemDimensions')->name('tenant.saga.dimensions_save');
            Route::get('marketplace/peso-medidas/csv',    'Tenant\MarketplaceController@exportDimensions')->name('tenant.saga.dimensions_export');
            Route::post('marketplace/peso-medidas/csv',   'Tenant\MarketplaceController@importDimensions')->name('tenant.saga.dimensions_import');

            // Pantalla de homologacion de categorias (destraba los productos
            // rechazados con "Categoria X sin homologar").
            Route::get('marketplace/categorias-saga', 'Tenant\MarketplaceController@sagaCategoriesPanel')->name('tenant.saga.categories_panel');

            // Panel de pedidos del canal externo (pantalla del operador).
            Route::get('marketplace/pedidos', 'Tenant\MarketplaceController@ordersPanel')->name('tenant.saga.orders_panel');

            // Enlazar con Saga: catálogo real de Saga contra el sistema, en los dos sentidos.
            Route::get('marketplace/enlazar-saga',          'Tenant\SagaLinkController@panel')->name('tenant.saga.links_panel');
            Route::post('marketplace/enlazar-saga/enlazar', 'Tenant\SagaLinkController@link')->name('tenant.saga.links_link');
            Route::post('marketplace/enlazar-saga/quitar',  'Tenant\SagaLinkController@unlink')->name('tenant.saga.links_unlink');

            // Completar productos: marca, foto y SKU de cada variante.
            Route::get('items/completar',        'Tenant\CatalogCompletenessController@panel')->name('tenant.items.completar');
            Route::post('items/completar/marca', 'Tenant\CatalogCompletenessController@saveBrand')->name('tenant.items.completar.brand');
            Route::post('items/completar/sku',   'Tenant\CatalogCompletenessController@saveVariantSku')->name('tenant.items.completar.sku');

            // Categorías oficiales del marketplace (árbol desde system DB)
            Route::get('marketplace-categories/tree',         'Tenant\MarketplaceCategoryController@tree');
            Route::get('marketplace-categories/flat',         'Tenant\MarketplaceCategoryController@flat');
            Route::get('marketplace-categories/suggest',      'Tenant\MarketplaceCategoryController@suggest');
            Route::post('marketplace-categories/request-new', 'Tenant\MarketplaceCategoryController@requestNew');

            Route::post('items/duplicate', 'Tenant\ItemController@duplicate');
            Route::get('items/disable/{item}', 'Tenant\ItemController@disable');
            Route::post('items/disableMassive', 'Tenant\ItemController@disableMassive');
            Route::get('items/enable/{item}', 'Tenant\ItemController@enable');
            Route::post('items/enableMassive', 'Tenant\ItemController@enableMassive');
            Route::get('items/images/{item}', 'Tenant\ItemController@images');
            Route::get('items/images/delete/{id}', 'Tenant\ItemController@delete_images');
            // Fase 2 rediseño pricing — endpoints en tiempo real para el chip de margen del form
            Route::post('items/calculate-price', 'Tenant\ItemController@calculatePrice');
            Route::get('items/{item}/price-recommendation', 'Tenant\ItemController@priceRecommendation');
            // Video del producto por enlace (TikTok / YouTube / Instagram), extra de pago.
            Route::get('items/{item}/promo-video', 'Tenant\ItemPromoVideoController@show')
                 ->where('item', '[0-9]+')->middleware('throttle:60,1');
            Route::post('items/{item}/promo-video/preview', 'Tenant\ItemPromoVideoController@preview')
                 ->where('item', '[0-9]+')->middleware('throttle:20,1');
            Route::post('items/{item}/promo-video', 'Tenant\ItemPromoVideoController@store')
                 ->where('item', '[0-9]+')->middleware('throttle:10,1');
            Route::delete('items/{item}/promo-video', 'Tenant\ItemPromoVideoController@destroy')
                 ->where('item', '[0-9]+')->middleware('throttle:10,1');
            Route::get('items/without-image', 'Tenant\ItemController@withoutImage');
            Route::get('items/export', 'Tenant\ItemController@export')->name('tenant.items.export');
            Route::get('items/export/wp', 'Tenant\ItemController@exportWp')->name('tenant.items.export.wp');
            Route::get('items/export/digemid', 'Tenant\ItemController@exportDigemid');
            Route::get('items/search-items', 'Tenant\ItemController@searchItems');
            Route::get('items/search/item/{item}', 'Tenant\ItemController@searchItemById');
            Route::get('items/item/tables', 'Tenant\ItemController@item_tables');
            Route::get('items/table/{table}', 'Tenant\DocumentController@table');
            Route::get('items/export/barcode', 'Tenant\ItemController@exportBarCode')->name('tenant.items.export.barcode');
            Route::get('items/export/extra_atrributes/PDF', 'Tenant\ItemController@downloadExtraDataPdf');
            Route::get('items/export/extra_atrributes/XLSX', 'Tenant\ItemController@downloadExtraDataItemsExcel');
            Route::get('items/export/barcode_full', 'Tenant\ItemController@exportBarCodeFull');
            Route::post('items/export/bartender', 'Tenant\ItemController@exportTxtBartender');
            Route::post('items/visibleMassive', 'Tenant\ItemController@visibleMassive');
            Route::get('items/export/barcode/print', 'Tenant\ItemController@printBarCode')->name('tenant.items.export.barcode.print');
            Route::get('items/export/barcode/print_x', 'Tenant\ItemController@printBarCodeX')->name('tenant.items.export.barcode.print.x');
            Route::get('items/export/barcode/last', 'Tenant\ItemController@itemLast')->name('tenant.items.last');
            Route::post('get-items', 'Tenant\ItemController@getAllItems');

            // Toggle: usar imagen del producto padre para todas las variantes
            Route::post('items/{item}/use-parent-image',
                [\App\Http\Controllers\Tenant\ItemVariantController::class, 'setUseParentImage']);

            // CSV con una fila por variante — la salida que sirve para etiquetas
            // de código de barras por talla y para inventariar, porque la unidad
            // de conteo físico real es la variante y no el producto.
            Route::get('items/export/variants',
                [\App\Http\Controllers\Tenant\ItemController::class, 'exportVariantsCsv'])
                ->name('tenant.items.export.variants');

            // Item Variants
            Route::prefix('items/{item}/variants')->group(function () {
                Route::get('/',                   [\App\Http\Controllers\Tenant\ItemVariantController::class, 'index']);
                Route::post('/options',            [\App\Http\Controllers\Tenant\ItemVariantController::class, 'saveOptions']);
                Route::post('/generate',           [\App\Http\Controllers\Tenant\ItemVariantController::class, 'generate']);
                // Edición masiva: subir un 10 % a 24 variantes era 24 peticiones.
                // Va ANTES de /{variant} o 'bulk' se leería como un id.
                Route::patch('/bulk',              [\App\Http\Controllers\Tenant\ItemVariantController::class, 'bulkUpdate']);
                Route::patch('/{variant}',         [\App\Http\Controllers\Tenant\ItemVariantController::class, 'update']);
                Route::delete('/{variant}',        [\App\Http\Controllers\Tenant\ItemVariantController::class, 'destroy']);
                Route::post('/{variant}/stock',    [\App\Http\Controllers\Tenant\ItemVariantController::class, 'updateStock']);
                Route::post('/{variant}/image',    [\App\Http\Controllers\Tenant\ItemVariantController::class, 'uploadImage']);
                Route::delete('/{variant}/image',  [\App\Http\Controllers\Tenant\ItemVariantController::class, 'deleteImage']);
                Route::post('/{variant}/primary',  [\App\Http\Controllers\Tenant\ItemVariantController::class, 'setPrimary']);
                // Rescate de variantes desactivadas: una variante con stock nunca
                // se borra, y sin estas dos rutas su stock quedaba inaccesible.
                Route::post('/{variant}/reactivate',  [\App\Http\Controllers\Tenant\ItemVariantController::class, 'reactivate']);
                Route::post('/{variant}/move-stock',  [\App\Http\Controllers\Tenant\ItemVariantController::class, 'moveStock']);
                // Galería de la variante (fotos adicionales). /reorder va antes
                // de /{image} para que no se lea como un id.
                Route::post('/{variant}/images',                  [\App\Http\Controllers\Tenant\ItemVariantController::class, 'uploadGalleryImage']);
                Route::post('/{variant}/images/reorder',          [\App\Http\Controllers\Tenant\ItemVariantController::class, 'reorderGalleryImages']);
                Route::delete('/{variant}/images/{image}',        [\App\Http\Controllers\Tenant\ItemVariantController::class, 'deleteGalleryImage'])->whereNumber('image');
                Route::post('/{variant}/images/{image}/primary',  [\App\Http\Controllers\Tenant\ItemVariantController::class, 'promoteGalleryImage'])->whereNumber('image');
            });

            //Persons
            Route::prefix('persons')->group(function () {
                /**
                 *persons/columns
                 *persons/tables
                 *persons/{type}
                 *persons/{type}/records
                 *persons/
                 *persons/{person}
                 *persons/import
                 *persons/enabled/{type}/{person}
                 *persons/{type}/exportation
                 *persons/search-data
                 */
                Route::get('/columns', 'Tenant\PersonController@columns');
                Route::get('/tables', 'Tenant\PersonController@tables');
                Route::get('/{type}', 'Tenant\PersonController@index')->name('tenant.persons.index');
                Route::get('/{type}/records', 'Tenant\PersonController@records');
                Route::get('/record/{person}', 'Tenant\PersonController@record');
                Route::post('', 'Tenant\PersonController@store');
                Route::delete('/{person}', 'Tenant\PersonController@destroy');
                Route::post('/import', 'Tenant\PersonController@import');
                Route::get('/enabled/{type}/{person}', 'Tenant\PersonController@enabled');
                Route::get('/{type}/exportation', 'Tenant\PersonController@export')->name('tenant.persons.export');
                Route::get('/export/barcode/print', 'Tenant\PersonController@printBarCode')->name('tenant.persons.export.barcode.print');
                Route::get('/barcode/{item}', 'Tenant\PersonController@generateBarcode');
                Route::get('/search/{barcode}', 'Tenant\PersonController@getPersonByBarcode');
                Route::get('accumulated-points/{id}', 'Tenant\PersonController@getAccumulatedPoints');
                Route::get('search-data/{type}', 'Tenant\PersonController@searchData');
                Route::get('/{person}/history', 'Tenant\PersonController@history')->name('tenant.persons.history');
                Route::get('/{person}/history/pdf', 'Tenant\PersonController@historyPdf')->name('tenant.persons.history.pdf');

            });

            Route::prefix('consigneds')->group(function() {
                Route::get('/tables', 'Tenant\ConsignedController@tables');
                Route::get('/data', 'Tenant\ConsignedController@data');
                Route::get('/records', 'Tenant\ConsignedController@records');
                Route::get('/record/{consigned}', 'Tenant\ConsignedController@record');
                Route::post('', 'Tenant\ConsignedController@store');
                Route::post('/store-document', 'Tenant\ConsignedController@storeDocument');
                Route::get('/search_by_customer/{id}', 'Tenant\ConsignedController@searchByCustomer');
                Route::get('/addresses', 'Tenant\ConsignedController@consignedAddresses');
            });

            //Documents
            Route::post('documents/categories', 'Tenant\DocumentController@storeCategories');
            Route::post('documents/brands', 'Tenant\DocumentController@storeBrands');
            Route::get('documents/search/customers', 'Tenant\DocumentController@searchCustomers');
            Route::get('documents/search/customer/{id}', 'Tenant\DocumentController@searchCustomerById');
            Route::get('documents/search/externalId/{external_id}', 'Tenant\DocumentController@searchExternalId');

            Route::get('documents', 'Tenant\DocumentController@index')->name('tenant.documents.index')->middleware(['redirect.level', 'tenant.internal.mode']);
            Route::get('documents/columns', 'Tenant\DocumentController@columns');
            Route::get('documents/records', 'Tenant\DocumentController@records');
            Route::get('documents/recordsTotal', 'Tenant\DocumentController@recordsTotal');
            Route::get('documents/create', 'Tenant\DocumentController@create')->name('tenant.documents.create')->middleware(['redirect.level', 'tenant.internal.mode']);
            Route::get('documents/create_tensu', 'Tenant\DocumentController@create_tensu')->name('tenant.documents.create_tensu');
            Route::get('documents/{id}/edit', 'Tenant\DocumentController@edit')->middleware(['redirect.level', 'tenant.internal.mode']);
            Route::get('documents/{id}/show', 'Tenant\DocumentController@show');

            Route::get('documents/tables', 'Tenant\DocumentController@tables');
            Route::get('documents/record/{document}', 'Tenant\DocumentController@record');
            Route::post('documents', 'Tenant\DocumentController@store');
            Route::post('documents/{id}/update', 'Tenant\DocumentController@update');
            Route::get('documents/send/{document}', 'Tenant\DocumentController@send');
            // Route::get('documents/remove/{document}', 'Tenant\DocumentController@remove');
            // Route::get('documents/consult_cdr/{document}', 'Tenant\DocumentController@consultCdr');
            Route::post('documents/email', 'Tenant\DocumentController@email');
            Route::get('documents/note/{document}', 'Tenant\NoteController@create');
            Route::get('documents/note/record/{document}', 'Tenant\NoteController@record');
            Route::get('documents/item/tables', 'Tenant\DocumentController@item_tables');
            Route::get('documents/table/{table}', 'Tenant\DocumentController@table');
            Route::get('documents/re_store/{document}', 'Tenant\DocumentController@reStore');
            Route::get('documents/locked_emission', 'Tenant\DocumentController@messageLockedEmission');
            Route::get('documents/note/has-documents/{document}', 'Tenant\NoteController@hasDocuments');
            Route::post('documents/preview', 'Tenant\DocumentController@preview');

            Route::get('document_payments/records/{document_id}', 'Tenant\DocumentPaymentController@records');
            Route::get('document_payments/document/{document_id}', 'Tenant\DocumentPaymentController@document');
            Route::get('document_payments/tables', 'Tenant\DocumentPaymentController@tables');
            Route::post('document_payments', 'Tenant\DocumentPaymentController@store');
            Route::delete('document_payments/{document_payment}', 'Tenant\DocumentPaymentController@destroy');
            Route::get('document_payments/initialize_balance', 'Tenant\DocumentPaymentController@initialize_balance');
            Route::get('document_payments/report/{start}/{end}/{report}', 'Tenant\DocumentPaymentController@report');


            Route::get('documents/send_server/{document}/{query?}', 'Tenant\DocumentController@sendServer');
            Route::get('documents/check_server/{document}', 'Tenant\DocumentController@checkServer');
            Route::get('documents/change_to_registered_status/{document}', 'Tenant\DocumentController@changeToRegisteredStatus');

            Route::post('documents/import', 'Tenant\DocumentController@import');
            Route::post('documents/import_second_format', 'Tenant\DocumentController@importTwoFormat');
            Route::get('documents/data_table', 'Tenant\DocumentController@data_table');
            Route::get('documents/payments/excel/{month}/{anulled}', 'Tenant\DocumentController@report_payments')->name('tenant.document.payments.excel');
            Route::get('documents/payments-complete', 'Tenant\DocumentController@report_payments');


            Route::post('documents/import_excel_format', 'Tenant\DocumentController@importExcelFormat');
            Route::get('documents/import_excel_tables', 'Tenant\DocumentController@importExcelTables');


            Route::delete('documents/delete_document/{document_id}', 'Tenant\DocumentController@destroyDocument');

            Route::get('documents/data-table/items', 'Tenant\DocumentController@getDataTableItem');
            Route::get('documents/retention/{document}', 'Tenant\DocumentController@retention');
            Route::post('documents/retention', 'Tenant\DocumentController@retentionStore');
            Route::post('documents/retention/upload', 'Tenant\DocumentController@retentionUpload');

            //Contingencies
            Route::get('contingencies', 'Tenant\ContingencyController@index')->name('tenant.contingencies.index')->middleware('redirect.level', 'tenant.internal.mode');
            Route::get('contingencies/columns', 'Tenant\ContingencyController@columns');
            Route::get('contingencies/records', 'Tenant\ContingencyController@records');
            Route::get('contingencies/create', 'Tenant\ContingencyController@create')->name('tenant.contingencies.create');

            //Summaries
            Route::get('summaries', 'Tenant\SummaryController@index')->name('tenant.summaries.index')->middleware('redirect.level', 'tenant.internal.mode');
            Route::get('summaries/records', 'Tenant\SummaryController@records');
            Route::post('summaries/documents', 'Tenant\SummaryController@documents');
            Route::post('summaries', 'Tenant\SummaryController@store');
            Route::get('summaries/status/{summary}', 'Tenant\SummaryController@status');
            Route::get('summaries/columns', 'Tenant\SummaryController@columns');
            Route::delete('summaries/{summary}', 'Tenant\SummaryController@destroy');
            Route::get('summaries/record/{summary}', 'Tenant\SummaryController@record');
            Route::get('summaries/regularize/{summary}', 'Tenant\SummaryController@regularize');
            Route::get('summaries/cancel-regularize/{summary}', 'Tenant\SummaryController@cancelRegularize');
            Route::get('summaries/tables', 'Tenant\SummaryController@tables');

            //Voided
            Route::get('voided', 'Tenant\VoidedController@index')->name('tenant.voided.index')->middleware('redirect.level', 'tenant.internal.mode');
            Route::get('voided/columns', 'Tenant\VoidedController@columns');
            Route::get('voided/records', 'Tenant\VoidedController@records');
            Route::post('voided', 'Tenant\VoidedController@store');
            //            Route::get('voided/download/{type}/{voided}', 'Tenant\VoidedController@download')->name('tenant.voided.download');
            Route::get('voided/status/{voided}', 'Tenant\VoidedController@status');
            Route::get('voided/status_masive', 'Tenant\VoidedController@status_masive');

            Route::delete('voided/{voided}', 'Tenant\VoidedController@destroy');
            //            Route::get('voided/ticket/{voided_id}/{group_id}', 'Tenant\VoidedController@ticket');

            //Retentions
            Route::get('retentions', 'Tenant\RetentionController@index')->name('tenant.retentions.index');
            Route::get('retentions/columns', 'Tenant\RetentionController@columns');
            Route::get('retentions/records', 'Tenant\RetentionController@records');
            Route::get('retentions/create', 'Tenant\RetentionController@create')->name('tenant.retentions.create');
            Route::get('retentions/tables', 'Tenant\RetentionController@tables');
            Route::get('retentions/record/{retention}', 'Tenant\RetentionController@record');
            Route::post('retentions', 'Tenant\RetentionController@store');
            Route::delete('retentions/{retention}', 'Tenant\RetentionController@destroy');
            Route::get('retentions/document/tables', 'Tenant\RetentionController@document_tables');
            Route::get('retentions/table/{table}', 'Tenant\RetentionController@table');

            /** Dispatches
             * dispatches
             * dispatches/columns
             * dispatches/records
             * dispatches/create/{document?}/{type?}/{dispatch?}
             * dispatches/tables
             * dispatches
             * dispatches/record/{id}
             * dispatches/sendSunat/{document}
             * dispatches/email
             * dispatches/generate/{sale_note}
             * dispatches/record/{id}/tables
             * dispatches/record/{id}/set-document-id
             * dispatches/search/customers
             * dispatches/search/customer/{id}
             * dispatches/client/{id}
             * dispatches/items
             * dispatches/data_table
             * dispatches/search/customer/{id}
             */
            Route::prefix('dispatches')->group(function () {
                Route::get('', 'Tenant\DispatchController@index')->name('tenant.dispatches.index');
                Route::get('/columns', 'Tenant\DispatchController@columns');
                Route::get('/records', 'Tenant\DispatchController@records');
                Route::get('/create/{document?}/{type?}/{dispatch?}', 'Tenant\DispatchController@create');
                Route::post('/tables', 'Tenant\DispatchController@tables');
                Route::post('', 'Tenant\DispatchController@store');
                Route::get('/record/{id}', 'Tenant\DispatchController@record');
                Route::post('/sendSunat/{document}', 'Tenant\DispatchController@sendDispatchToSunat');
                Route::post('/email', 'Tenant\DispatchController@email');
                Route::get('/generate/{sale_note}', 'Tenant\DispatchController@generate');
                Route::get('/record/{id}/tables', 'Tenant\DispatchController@generateDocumentTables');
                Route::post('/record/{id}/set-document-id', 'Tenant\DispatchController@setDocumentId');
                Route::get('/client/{id}', 'Tenant\DispatchController@dispatchesByClient');
                Route::post('/items', 'Tenant\DispatchController@getItemsFromDispatches');
                Route::post('/getDocumentType', 'Tenant\DispatchController@getDocumentTypeToDispatches');
                Route::get('/data_table', 'Tenant\DispatchController@data_table');
                Route::get('/search/customers', 'Tenant\DispatchController@searchCustomers');
                Route::get('/search/customer/{id}', 'Tenant\DispatchController@searchClientById');
                Route::post('/status_ticket', 'Tenant\Api\DispatchController@statusTicket');
                Route::get('create_new/{table}/{id}', 'Tenant\DispatchController@createNew');
                Route::get('/get_origin_addresses/{establishment_id}', 'Tenant\DispatchController@getOriginAddresses');
                Route::get('/get_addresses_other_establishments/{establishment_id}', 'Tenant\DispatchController@getAddressesOtherEstablishments');
                Route::get('/get_delivery_addresses/{person_id}', 'Tenant\DispatchController@getDeliveryAddresses');
            });

            Route::prefix('dispatch_carrier')->group(function () {
                Route::get('', 'Tenant\DispatchCarrierController@index')->name('tenant.dispatch_carrier.index');
                Route::get('/columns', 'Tenant\DispatchCarrierController@columns');
                Route::get('/records', 'Tenant\DispatchCarrierController@records');
                Route::get('/create/{document?}/{type?}/{dispatch?}', 'Tenant\DispatchCarrierController@create');
                Route::post('/tables', 'Tenant\DispatchCarrierController@tables');
                Route::post('', 'Tenant\DispatchCarrierController@store');
                Route::get('/record/{id}', 'Tenant\DispatchCarrierController@record');
                Route::post('/sendSunat/{document}', 'Tenant\DispatchCarrierController@sendDispatchToSunat');
                Route::post('/email', 'Tenant\DispatchCarrierController@email');
                Route::get('/generate/{sale_note}', 'Tenant\DispatchCarrierController@generate');
                Route::get('/record/{id}/tables', 'Tenant\DispatchCarrierController@generateDocumentTables');
                Route::post('/record/{id}/set-document-id', 'Tenant\DispatchCarrierController@setDocumentId');
                Route::get('/client/{id}', 'Tenant\DispatchCarrierController@dispatchesByClient');
                Route::post('/items', 'Tenant\DispatchCarrierController@getItemsFromDispatches');
                Route::post('/getDocumentType', 'Tenant\DispatchCarrierController@getDocumentTypeToDispatches');
                Route::get('/data_table', 'Tenant\DispatchCarrierController@data_table');
                Route::get('/search/customers', 'Tenant\DispatchCarrierController@searchCustomers');
                Route::get('/search/customer/{id}', 'Tenant\DispatchCarrierController@searchClientById');
                Route::post('/status_ticket', 'Tenant\Api\DispatchCarrierController@statusTicket');
                Route::get('create_new/{table}/{id}', 'Tenant\DispatchCarrierController@createNew');
                Route::get('/get_origin_addresses/{establishment_id}', 'Tenant\DispatchCarrierController@getOriginAddresses');
                Route::get('/get_delivery_addresses/{person_id}', 'Tenant\DispatchCarrierController@getDeliveryAddresses');
            });

            Route::get('customers/list', 'Tenant\PersonController@clientsForGenerateCPE');
            Route::get('reports/consistency-documents', 'Tenant\ReportConsistencyDocumentController@index')->name('tenant.consistency-documents.index')->middleware('tenant.internal.mode');
            Route::post('reports/consistency-documents/lists', 'Tenant\ReportConsistencyDocumentController@lists');

            Route::post('options/delete_documents', 'Tenant\OptionController@deleteDocuments');
            Route::post('options/delete_items', 'Tenant\OptionController@deleteItems');

            // apiperu no usa estas rutas - revisar
            Route::get('services/ruc/{number}', 'Tenant\Api\ServiceController@ruc');
            Route::get('services/dni/{number}', 'Tenant\Api\ServiceController@dni');
            Route::post('services/exchange_rate', 'Tenant\Api\ServiceController@exchange_rate');
            Route::post('services/search_exchange_rate', 'Tenant\Api\ServiceController@searchExchangeRateByDate');
            Route::get('services/exchange_rate/{date}', 'Tenant\Api\ServiceController@exchangeRateTest');
            Route::get('services/exchange/{date}', 'Tenant\Api\ServiceController@exchangeRateTest');

            //BUSQUEDA DE DOCUMENTOS
            // Route::get('busqueda', 'Tenant\SearchController@index')->name('search');
            // Route::post('busqueda', 'Tenant\SearchController@index')->name('search');

            //Codes
            Route::get('codes/records', 'Tenant\Catalogs\CodeController@records');
            Route::get('codes/tables', 'Tenant\Catalogs\CodeController@tables');
            Route::get('codes/record/{code}', 'Tenant\Catalogs\CodeController@record');
            Route::post('codes', 'Tenant\Catalogs\CodeController@store');
            Route::delete('codes/{code}', 'Tenant\Catalogs\CodeController@destroy');

            //Units
            Route::get('unit_types/records', 'Tenant\UnitTypeController@records');
            Route::get('unit_types/record/{code}', 'Tenant\UnitTypeController@record');
            Route::post('unit_types', 'Tenant\UnitTypeController@store');
            Route::delete('unit_types/{code}', 'Tenant\UnitTypeController@destroy');

            //Transfer Reason Types
            Route::get('transfer-reason-types/records', 'Tenant\TransferReasonTypeController@records');
            Route::get('transfer-reason-types/record/{code}', 'Tenant\TransferReasonTypeController@record');
            Route::post('transfer-reason-types', 'Tenant\TransferReasonTypeController@store');
            Route::delete('transfer-reason-types/{code}', 'Tenant\TransferReasonTypeController@destroy');

            // Affectation IGV types 
            Route::get('item-affectations-igv/records', 'Tenant\ItemAffectationsIgvController@records');
            Route::get('item-affectations-igv/active/{id}/{active}', 'Tenant\ItemAffectationsIgvController@changeActive');


            //Detractions
            Route::get('detraction_types/records', 'Tenant\DetractionTypeController@records');
            Route::get('detraction_types/tables', 'Tenant\DetractionTypeController@tables');
            Route::get('detraction_types/record/{code}', 'Tenant\DetractionTypeController@record');
            Route::post('detraction_types', 'Tenant\DetractionTypeController@store');
            Route::delete('detraction_types/{code}', 'Tenant\DetractionTypeController@destroy');

            //Banks
            Route::get('banks/records', 'Tenant\BankController@records');
            Route::get('banks/record/{bank}', 'Tenant\BankController@record');
            Route::post('banks', 'Tenant\BankController@store');
            Route::delete('banks/{bank}', 'Tenant\BankController@destroy');

            //Exchange Rates
            Route::get('exchange_rates/records', 'Tenant\ExchangeRateController@records');
            Route::post('exchange_rates', 'Tenant\ExchangeRateController@store');

            //Currency Types
            Route::get('currency_types/records', 'Tenant\CurrencyTypeController@records');
            Route::get('currency_types/record/{currency_type}', 'Tenant\CurrencyTypeController@record');
            Route::post('currency_types', 'Tenant\CurrencyTypeController@store');
            Route::delete('currency_types/{currency_type}', 'Tenant\CurrencyTypeController@destroy');

            //Perceptions
            Route::get('perceptions', 'Tenant\PerceptionController@index')->name('tenant.perceptions.index');
            Route::get('perceptions/columns', 'Tenant\PerceptionController@columns');
            Route::get('perceptions/records', 'Tenant\PerceptionController@records');
            Route::get('perceptions/create', 'Tenant\PerceptionController@create')->name('tenant.perceptions.create');
            Route::get('perceptions/tables', 'Tenant\PerceptionController@tables');
            Route::get('perceptions/record/{perception}', 'Tenant\PerceptionController@record');
            Route::post('perceptions', 'Tenant\PerceptionController@store');
            Route::delete('perceptions/{perception}', 'Tenant\PerceptionController@destroy');
            Route::get('perceptions/document/tables', 'Tenant\PerceptionController@document_tables');
            Route::get('perceptions/table/{table}', 'Tenant\PerceptionController@table');

            //Tribute Concept Type
            Route::get('tribute_concept_types/records', 'Tenant\TributeConceptTypeController@records');
            Route::get('tribute_concept_types/record/{id}', 'Tenant\TributeConceptTypeController@record');
            Route::post('tribute_concept_types', 'Tenant\TributeConceptTypeController@store');
            Route::delete('tribute_concept_types/{id}', 'Tenant\TributeConceptTypeController@destroy');

            //purchases
            Route::get('purchases', 'Tenant\PurchaseController@index')->name('tenant.purchases.index');
            Route::get('purchases/columns', 'Tenant\PurchaseController@columns');
            Route::get('purchases/records', 'Tenant\PurchaseController@records');
            Route::get('purchases/create/{purchase_order_id?}', 'Tenant\PurchaseController@create')->name('tenant.purchases.create');
            Route::get('purchases/tables', 'Tenant\PurchaseController@tables');
            Route::get('purchases/table/{table}', 'Tenant\PurchaseController@table');
            Route::post('purchases', 'Tenant\PurchaseController@store');
            Route::post('purchases/update', 'Tenant\PurchaseController@update');
            Route::get('purchases/record/{document}', 'Tenant\PurchaseController@record');
            Route::get('purchases/edit/{id}', 'Tenant\PurchaseController@edit');
            Route::get('purchases/anular/{id}', 'Tenant\PurchaseController@anular');
            Route::post('purchases/guide/{purchase}', 'Tenant\PurchaseController@processGuides');
            Route::post('purchases/guide-file/upload', 'Tenant\PurchaseController@uploadAttached');
            Route::post('purchases/guide-file/upload', 'Tenant\PurchaseController@uploadAttached');
            Route::get('purchases/guides-file/download-file/{purchase}/{filename}', 'Tenant\PurchaseController@downloadGuide');
            Route::post('purchases/save_guide/{purchase}', 'Tenant\PurchaseController@processGuides');
            Route::get('purchases/delete/{id}', 'Tenant\PurchaseController@delete');
            Route::post('purchases/import', 'Tenant\PurchaseController@import');
            // Route::get('purchases/print/{external_id}/{format?}', 'Tenant\PurchaseController@toPrint');
            Route::get('purchases/search-items', 'Tenant\PurchaseController@searchItems');
            Route::get('purchases/search/item/{item}', 'Tenant\PurchaseController@searchItemById');
            Route::post('purchases/search/purchase_order','Tenant\PurchaseController@searchPurchaseOrder');
            // Route::get('purchases/item_resource/{id}', 'Tenant\PurchaseController@itemResource');

            // Route::get('documents/send/{document}', 'Tenant\DocumentController@send');
            // Route::get('documents/consult_cdr/{document}', 'Tenant\DocumentController@consultCdr');
            // Route::post('documents/email', 'Tenant\DocumentController@email');
            // Route::get('documents/note/{document}', 'Tenant\NoteController@create');
            Route::get('purchases/item/tables', 'Tenant\PurchaseController@item_tables');
            // Route::get('documents/table/{table}', 'Tenant\DocumentController@table');

            Route::delete('purchases/destroy_purchase_item/{purchase_item}', 'PurchaseController@destroy_purchase_item');

            //quotations
            Route::get('quotations', 'Tenant\QuotationController@index')->name('tenant.quotations.index')->middleware('redirect.level');
            Route::get('quotations/columns', 'Tenant\QuotationController@columns');
            Route::get('quotations/records', 'Tenant\QuotationController@records');
            Route::get('quotations/create/{saleOpportunityId?}', 'Tenant\QuotationController@create')->name('tenant.quotations.create')->middleware('redirect.level');
            Route::get('quotations/edit/{id}', 'Tenant\QuotationController@edit')->middleware('redirect.level');

            Route::get('quotations/state-type/{state_type_id}/{id}', 'Tenant\QuotationController@updateStateType');
            Route::get('quotations/filter', 'Tenant\QuotationController@filter');
            Route::get('quotations/tables', 'Tenant\QuotationController@tables');
            Route::get('quotations/table/{table}', 'Tenant\QuotationController@table');
            Route::post('quotations', 'Tenant\QuotationController@store');
            Route::post('quotations/update', 'Tenant\QuotationController@update');
            Route::get('quotations/record/{quotation}', 'Tenant\QuotationController@record');
            Route::get('quotations/anular/{id}', 'Tenant\QuotationController@anular');
            Route::post('quotations/{id}/generate-sale-note', 'Tenant\QuotationController@generateSaleNote')->name('tenant.quotations.generateSaleNote');
            Route::get('quotations/item/tables', 'Tenant\QuotationController@item_tables');
            Route::get('quotations/option/tables', 'Tenant\QuotationController@option_tables');
            Route::get('quotations/search/customers', 'Tenant\QuotationController@searchCustomers');
            Route::get('quotations/search/customer/{id}', 'Tenant\QuotationController@searchCustomerById');
            Route::get('quotations/download/{external_id}/{format?}', 'Tenant\QuotationController@download');
            // Route::get('quotations/print/{external_id}/{format?}', 'Tenant\QuotationController@toPrint');
            Route::post('quotations/email', 'Tenant\QuotationController@email');
            Route::post('quotations/duplicate', 'Tenant\QuotationController@duplicate');
            Route::get('quotations/record2/{quotation}', 'Tenant\QuotationController@record2');
            Route::get('quotations/changed/{quotation}', 'Tenant\QuotationController@changed');

            Route::get('quotations/search-items', 'Tenant\QuotationController@searchItems');
            Route::get('quotations/search/item/{item}', 'Tenant\QuotationController@searchItemById');
            Route::get('quotations/item-warehouses/{item}', 'Tenant\QuotationController@itemWarehouses');

            //sale-notes
            Route::get('sale-notes', 'Tenant\SaleNoteController@index')->name('tenant.sale_notes.index')->middleware('redirect.level');
            Route::get('sale-notes/columns', 'Tenant\SaleNoteController@columns');
            Route::get('sale-notes/columns2', 'Tenant\SaleNoteController@columns2');

            Route::get('sale-notes/records', 'Tenant\SaleNoteController@records');
            Route::get('sale-notes/totals', 'Tenant\SaleNoteController@totals');
            // Route::get('sale-notes/create', 'Tenant\SaleNoteController@create')->name('tenant.sale_notes.create');
            Route::get('sale-notes/create/{salenote?}', 'Tenant\SaleNoteController@create')->name('tenant.sale_notes.create')->middleware('redirect.level');

            Route::get('sale-notes/tables', 'Tenant\SaleNoteController@tables');
            Route::post('sale-notes/UpToOther', 'Tenant\SaleNoteController@EnviarOtroSitio');
            Route::post('sale-notes/getUpToOther', 'Tenant\SaleNoteController@getSaleNoteToOtherSite');
            Route::post('sale-notes/urlUpToOther', 'Tenant\SaleNoteController@getSaleNoteToOtherSiteUrl');
            Route::post('sale-notes/duplicate', 'Tenant\SaleNoteController@duplicate');
            Route::get('sale-notes/table/{table}', 'Tenant\SaleNoteController@table');
            Route::post('sale-notes', 'Tenant\SaleNoteController@store');
            Route::get('sale-notes/record/{salenote}', 'Tenant\SaleNoteController@record');
            Route::get('sale-notes/item/tables', 'Tenant\SaleNoteController@item_tables');
            Route::get('sale-notes/search/customers', 'Tenant\SaleNoteController@searchCustomers');
            Route::get('sale-notes/search/customer/{id}', 'Tenant\SaleNoteController@searchCustomerById');
            // Route::get('sale-notes/print/{external_id}/{format?}', 'Tenant\SaleNoteController@toPrint');
            Route::get('sale-notes/record2/{salenote}', 'Tenant\SaleNoteController@record2');
            Route::get('sale-notes/option/tables', 'Tenant\SaleNoteController@option_tables');
            Route::get('sale-notes/changed/{salenote}', 'Tenant\SaleNoteController@changed');
            Route::post('sale-notes/email', 'Tenant\SaleNoteController@email');
            Route::get('sale-notes/print-a5/{sale_note_id}/{format}', 'Tenant\SaleNotePaymentController@toPrint');
            Route::get('sale-notes/dispatches', 'Tenant\SaleNoteController@dispatches');
            Route::delete('sale-notes/destroy_sale_note_item/{sale_note_item}', 'Tenant\SaleNoteController@destroy_sale_note_item');
            Route::get('sale-notes/search-items', 'Tenant\SaleNoteController@searchItems');
            Route::get('sale-notes/search/item/{item}', 'Tenant\SaleNoteController@searchItemById');
            Route::get('sale-notes/list-by-client', 'Tenant\SaleNoteController@saleNotesByClient');
            Route::post('sale-notes/items', 'Tenant\SaleNoteController@getItemsFromNotes');
            Route::get('sale-notes/config-group-items', 'Tenant\SaleNoteController@getConfigGroupItems');

            // ── Pagos de pedidos ────────────────────────────────────────────
            // Mismo contrato que sale_note_payments para que la pantalla de
            // pagos sea un solo componente Vue para las tres.
            // Ver App\Http\Controllers\Tenant\Concerns\ManagesRecordPayments.
            Route::get('order_note_payments/tables',              'Tenant\OrderNotePaymentController@tables');
            Route::get('order_note_payments/summary/{order_note}','Tenant\OrderNotePaymentController@summary');
            Route::get('order_note_payments/records/{order_note}','Tenant\OrderNotePaymentController@records');
            Route::post('order_note_payments',                    'Tenant\OrderNotePaymentController@store');
            Route::post('order_note_payments/amount-due/{order_note}', 'Tenant\OrderNotePaymentController@storeAmountDue');
            Route::delete('order_note_payments/{payment}',        'Tenant\OrderNotePaymentController@destroy');

            Route::get('order_payments/tables',          'Tenant\OrderPaymentController@tables');
            Route::get('order_payments/summary/{order}', 'Tenant\OrderPaymentController@summary');
            Route::get('order_payments/records/{order}', 'Tenant\OrderPaymentController@records');
            Route::post('order_payments',                'Tenant\OrderPaymentController@store');
            Route::post('order_payments/amount-due/{order}', 'Tenant\OrderPaymentController@storeAmountDue');
            Route::delete('order_payments/{payment}',    'Tenant\OrderPaymentController@destroy');

            // Pagos de un ENVIO con el mismo contrato que el panel de Nota de
            // Venta, para poder gestionarlos desde Pedidos sin salir del
            // listado. Es un adaptador: las reglas de cobro siguen viviendo en
            // ShipmentController. Ver ShipmentPaymentController.
            Route::get('shipment_payments/tables',              'Tenant\ShipmentPaymentController@tables');
            Route::get('shipment_payments/summary/{shipment}',  'Tenant\ShipmentPaymentController@summary')->whereNumber('shipment');
            Route::get('shipment_payments/records/{shipment}',  'Tenant\ShipmentPaymentController@records')->whereNumber('shipment');
            Route::post('shipment_payments',                    'Tenant\ShipmentPaymentController@store');
            Route::post('shipment_payments/amount-due/{shipment}', 'Tenant\ShipmentPaymentController@storeAmountDue')->whereNumber('shipment');
            Route::delete('shipment_payments/{payment}',        'Tenant\ShipmentPaymentController@destroy')->whereNumber('payment');

            Route::get('sale_note_payments/records/{sale_note}', 'Tenant\SaleNotePaymentController@records');
            Route::get('sale_note_payments/document/{sale_note}', 'Tenant\SaleNotePaymentController@document');
            Route::get('sale_note_payments/tables', 'Tenant\SaleNotePaymentController@tables');
            Route::post('sale_note_payments', 'Tenant\SaleNotePaymentController@store');
            Route::delete('sale_note_payments/{sale_note_payment}', 'Tenant\SaleNotePaymentController@destroy');

            Route::post('sale-notes/enabled-concurrency', 'Tenant\SaleNoteController@enabledConcurrency');

            Route::get('sale-notes/anulate/{id}', 'Tenant\SaleNoteController@anulate');

            Route::get('sale-notes/downloadExternal/{external_id}/{format?}', 'Tenant\SaleNoteController@downloadExternal');

            Route::post('sale-notes/transform-data-order', 'Tenant\SaleNoteController@transformDataOrder');
            Route::post('sale-notes/items-by-ids', 'Tenant\SaleNoteController@getItemsByIds');
            Route::post('sale-notes/delete-relation-invoice', 'Tenant\SaleNoteController@deleteRelationInvoice');

            // Route::get('sale-notes/record-generate-document/{salenote}', 'Tenant\SaleNoteController@recordGenerateDocument');

            Route::get('sale-notes/dispatch/{id}', 'Tenant\SaleNoteController@recordsDispatch');
            Route::post('sale-notes/dispatch', 'Tenant\SaleNoteController@recordDispatch');
            Route::post('sale-notes/dispatch/statusUpdate', 'Tenant\SaleNoteController@statusUpdate');
            Route::delete('sale-notes/dispatch/delete/{id}', 'Tenant\SaleNoteController@destroyStatus');
            Route::get('sale-notes/dispatch_note/{id}', 'Tenant\SaleNoteController@recordsDispatchNote');

            //POS
            Route::get('pos', 'Tenant\PosController@index')->name('tenant.pos.index')->middleware('redirect.level');
            Route::get('pos_full', 'Tenant\PosController@index_full')->name('tenant.pos_full.index');

            Route::get('pos/search_items', 'Tenant\PosController@search_items');
            Route::get('pos/tables', 'Tenant\PosController@tables');
            Route::get('pos/table/{table}', 'Tenant\PosController@table');
            Route::get('pos/payment_tables', 'Tenant\PosController@payment_tables');
            Route::get('pos/payment', 'Tenant\PosController@payment')->name('tenant.pos.payment');
            Route::get('pos/status_configuration', 'Tenant\PosController@status_configuration');
            Route::get('pos/validate_stock/{item}/{quantity}', 'Tenant\PosController@validate_stock');
            Route::get('pos/items', 'Tenant\PosController@item');
            Route::get('pos/search_items_cat', 'Tenant\PosController@search_items_cat');

            Route::get('cash', 'Tenant\CashController@index')->name('tenant.cash.index')->middleware('redirect.level');
            Route::get('cash/columns', 'Tenant\CashController@columns');
            Route::get('cash/records', 'Tenant\CashController@records');
            Route::get('cash/create', 'Tenant\CashController@create')->name('tenant.cash.create');
            Route::get('cash/tables', 'Tenant\CashController@tables');
            Route::get('cash/opening_cash', 'Tenant\CashController@opening_cash');
            Route::get('cash/opening_cash_check/{user_id}', 'Tenant\CashController@opening_cash_check');

            Route::post('cash', 'Tenant\CashController@store');
            Route::post('cash/cash_document', 'Tenant\CashController@cash_document');
            Route::get('cash/close/{cash}', 'Tenant\CashController@close');
            Route::get('cash/report/{cash}', 'Tenant\CashController@report');
            Route::get('cash/report', 'Tenant\CashController@report_general');

            Route::get('cash/record/{cash}', 'Tenant\CashController@record');
            Route::delete('cash/{cash}', 'Tenant\CashController@destroy');
            Route::get('cash/item/tables', 'Tenant\CashController@item_tables');
            Route::get('cash/search/customers', 'Tenant\CashController@searchCustomers');
            Route::get('cash/search/customer/{id}', 'Tenant\CashController@searchCustomerById');

            Route::get('cash/report/products/{cash}/{is_garage?}', 'Tenant\CashController@report_products');
            Route::get('cash/report/products-excel/{cash}', 'Tenant\CashController@report_products_excel');
            Route::get('cash/report/cash-excel/{cash}', 'Tenant\CashController@report_cash_excel');

            //POS VENTA RAPIDA
            Route::get('pos/fast', 'Tenant\PosController@fast')->name('tenant.pos.fast');
            Route::get('pos/garage', 'Tenant\PosController@garage')->name('tenant.pos.garage');


            //Tags
            Route::get('tags', 'Tenant\TagController@index')->name('tenant.tags.index');
            Route::get('tags/columns', 'Tenant\TagController@columns');
            Route::get('tags/records', 'Tenant\TagController@records');
            Route::get('tags/record/{tag}', 'Tenant\TagController@record');
            Route::post('tags', 'Tenant\TagController@store');
            Route::delete('tags/{tag}', 'Tenant\TagController@destroy');

            //Promotion
            Route::get('promotions', 'Tenant\PromotionController@index')->name('tenant.promotion.index');
            Route::get('promotions/columns', 'Tenant\PromotionController@columns');
            Route::get('promotions/tables', 'Tenant\PromotionController@tables');
            Route::get('promotions/records', 'Tenant\PromotionController@records');
            Route::get('promotions/record/{tag}', 'Tenant\PromotionController@record');
            Route::post('promotions', 'Tenant\PromotionController@store');
            Route::delete('promotions/{promotion}', 'Tenant\PromotionController@destroy');
            Route::post('promotions/upload', 'Tenant\PromotionController@upload');

            //Promotions-list
            Route::post('promotions-list', 'Tenant\PromotionController@storePromotionList');
            Route::get('promotions-list/records', 'Tenant\PromotionController@recordsPromotionList');

            //Spot-list
            Route::post('spot-list', 'Tenant\PromotionController@storeSpotList');
            Route::put('spot-list/{id}', 'Tenant\PromotionController@storeSpotList');
            Route::get('spot-list/records', 'Tenant\PromotionController@recordsSpotList');
            Route::get('spot-list/record/{id}', 'Tenant\PromotionController@record');

            Route::get('item-sets', 'Tenant\ItemSetController@index')->name('tenant.item_sets.index')->middleware('redirect.level');
            Route::get('item-sets/columns', 'Tenant\ItemSetController@columns');
            Route::get('item-sets/records', 'Tenant\ItemSetController@records');
            Route::get('item-sets/tables', 'Tenant\ItemSetController@tables');
            Route::get('item-sets/record/{item}', 'Tenant\ItemSetController@record');
            Route::post('item-sets', 'Tenant\ItemSetController@store');
            Route::delete('item-sets/{item}', 'Tenant\ItemSetController@destroy');
            Route::delete('item-sets/item-unit-type/{item}', 'Tenant\ItemSetController@destroyItemUnitType');
            Route::post('item-sets/import', 'Tenant\ItemSetController@import');
            Route::post('item-sets/upload', 'Tenant\ItemSetController@upload');
            Route::post('item-sets/visible_store', 'Tenant\ItemSetController@visibleStore');
            Route::get('item-sets/item/tables', 'Tenant\ItemSetController@item_tables');

            Route::get('person-types/columns', 'Tenant\PersonTypeController@columns');
            Route::get('person-types', 'Tenant\PersonTypeController@index')->name('tenant.person_types.index');
            Route::get('person-types/records', 'Tenant\PersonTypeController@records');
            Route::get('person-types/record/{person}', 'Tenant\PersonTypeController@record');
            Route::post('person-types', 'Tenant\PersonTypeController@store');
            Route::delete('person-types/{person}', 'Tenant\PersonTypeController@destroy');

            //Cuenta
            Route::get('cuenta/payment_index', 'Tenant\AccountController@paymentIndex')->name('tenant.payment.index');
            Route::get('cuenta/configuration', 'Tenant\AccountController@index')->name('tenant.configuration.index');
            Route::get('cuenta/payment_records', 'Tenant\AccountController@paymentRecords');
            Route::get('cuenta/tables', 'Tenant\AccountController@tables');
            Route::post('cuenta/update_plan', 'Tenant\AccountController@updatePlan');
            Route::post('cuenta/payment_culqui', 'Tenant\AccountController@paymentCulqui')->name('tenant.account.payment_culqui');

            //Payment Methods
            Route::get('payment_method/records', 'Tenant\PaymentMethodTypeController@records');
            Route::get('payment_method/record/{code}', 'Tenant\PaymentMethodTypeController@record');
            Route::post('payment_method', 'Tenant\PaymentMethodTypeController@store');
            Route::delete('payment_method/{code}', 'Tenant\PaymentMethodTypeController@destroy');

            //formats PDF
            Route::get('templates', 'Tenant\FormatTemplateController@records');
            // Configuración del Login
            Route::get('login-page', 'Tenant\LoginConfigurationController@index')->name('tenant.login_page')->middleware('redirect.level');
            Route::post('login-page/upload-bg-image', 'Tenant\LoginConfigurationController@uploadBgImage');
            Route::post('login-page/update', 'Tenant\LoginConfigurationController@update');


            Route::post('extra_info/items', 'Tenant\ExtraInfoController@getExtraDataForItems');

            //liquidacion de compra
            Route::get('purchase-settlements', 'Tenant\PurchaseSettlementController@index')->name('tenant.purchase-settlements.index')->middleware('redirect.level');
            Route::get('purchase-settlements/columns', 'Tenant\PurchaseSettlementController@columns');
            Route::get('purchase-settlements/records', 'Tenant\PurchaseSettlementController@records');

            Route::get('purchase-settlements/create/{order_id?}', 'Tenant\PurchaseSettlementController@create')->name('tenant.purchase-settlements.create')->middleware('redirect.level');

            Route::post('purchase-settlements', 'Tenant\PurchaseSettlementController@store');
            Route::get('purchase-settlements/tables', 'Tenant\PurchaseSettlementController@tables');
            Route::get('purchase-settlements/table/{table}', 'Tenant\PurchaseSettlementController@table');
            Route::get('purchase-settlements/record/{document}', 'Tenant\PurchaseSettlementController@record');

            //Almacen de columnas por usuario
            Route::post('validate_columns','Tenant\SettingController@getColumnsToDatatable');

            Route::post('general-upload-temp-image', 'Controller@generalUploadTempImage');

            Route::get('general-get-current-warehouse', 'Controller@generalGetCurrentWarehouse');

            // ── Marketplace Integration ──
            Route::prefix('marketplace')->group(function () {
                Route::get('/channels', 'MarketplaceController@channels');
                Route::post('/channels', 'MarketplaceController@storeChannel');
                Route::put('/channels/{id}', 'MarketplaceController@updateChannel');
                Route::get('/channels/{channelId}/products', 'MarketplaceController@products');
                Route::post('/channels/{channelId}/auto-map', 'MarketplaceController@autoMapProducts');
                Route::post('/products/map', 'MarketplaceController@mapProduct');
                Route::post('/channels/{channelId}/sync/products', 'MarketplaceController@syncProducts');
                Route::post('/channels/{channelId}/sync/stock', 'MarketplaceController@syncStock');
                Route::post('/channels/{channelId}/fetch/orders', 'MarketplaceController@fetchOrders');
                // Comprobantes de pedidos externos: se emiten en EBAEMY y se
                // cargan a Saga/Falabella en un segundo paso (SetInvoicePDF).
                // Estas rutas son las que consume la pantalla Pedidos.
                Route::post('/channels/{channelId}/orders/{orderId}/invoice', 'MarketplaceController@generateInvoice');
                Route::post('/channels/{channelId}/orders/{orderId}/upload-invoice', 'MarketplaceController@uploadInvoice');
                Route::post('/channels/{channelId}/orders/{orderId}/mark-invoiced', 'MarketplaceController@markInvoiced');
                Route::post('/channels/{channelId}/generate-feed', 'MarketplaceController@generateFeed');
                Route::get('/orders', 'MarketplaceController@orders');
                Route::get('/logs', 'MarketplaceController@logs');
            });

            // test theme
            // Route::get('testtheme', function () {
            //     return view('tenant.layouts.partials.testtheme');
            // });


        });
    });
} else {
    $prefix = env('PREFIX_URL',null);
    $prefix = !empty($prefix)?$prefix.".":'';
    $app_url = $prefix. env('APP_URL_BASE');

    // ⚠ `Route::domain($app_url)` NO restringia nada: con la configuracion
    // cacheada (produccion) `env()` no lee el .env y `$app_url` quedaba vacio.
    // Asi que CUALQUIER subdominio que no fuera de un tenant servia el
    // marketplace entero con canonical propio — incluso inventados, porque el
    // DNS es `*.ebaemy.com`. Quien cierra esa puerta ahora es el middleware,
    // que puede permitir varios hosts (`ebaemy.com` y `www.`) donde
    // `Route::domain()` solo acepta uno. Ver EnsureMainDomain.
    Route::domain($app_url)->middleware([\App\Http\Middleware\EnsureMainDomain::class, \App\Http\Middleware\CentralizeMarketplaceImages::class])->group(function () {
        Route::get('login', 'System\LoginController@showLoginForm')->name('login');
        Route::post('login', 'System\LoginController@login')->middleware('throttle:10,1,admin-login');
        Route::post('logout', 'System\LoginController@logout')->name('logout');

        // CSRF refresh para el dominio principal (SuperAdmin). El JS
        // bootstrap.js hace heartbeat cada 60s y al volver del background
        // (visibilitychange) para evitar 419 en uploads. La ruta del tenant
        // est en el bloque Route::domain($hostname->fqdn) de arriba; sin
        // esta copia, el SuperAdmin vea 404 cada minuto en consola.
        Route::get('csrf-refresh', function () {
            return response()->json(['token' => csrf_token(), 'ok' => true]);
        })->name('system.csrf.refresh');

        // ── 2FA — verificación durante login (sin auth) ──────────────────────
        Route::get('2fa/verify',  'System\TwoFactorController@showVerify')->name('system.2fa.verify');
        Route::post('2fa/verify', 'System\TwoFactorController@verify')->middleware('throttle:5,1,mp.2fa.verify');

        // ── 2FA — setup y gestión (requiere auth admin) ──────────────────────
        Route::middleware(['auth:admin'])->group(function () {
            Route::get('2fa/setup',    'System\TwoFactorController@showSetup')->name('system.2fa.setup');
            Route::post('2fa/enable',  'System\TwoFactorController@enable')->name('system.2fa.enable');
            Route::post('2fa/disable', 'System\TwoFactorController@disable')->name('system.2fa.disable');
        });

        Route::get('phone', 'System\UserController@getPhone')->middleware('auth:admin');
        
        //guest-Register
        Route::prefix('guest-register')->group(function () {     
             
            Route::get('/disabled', 'System\GuestRegisterController@disabled')->name('guest.register.disabled');

            Route::middleware('enable.guest.register')->group(function () {
                Route::get('/', 'System\GuestRegisterController@index')->name('guest.register.index');
                Route::post('register', 'System\GuestRegisterController@register');
                Route::post('resend-email', 'System\GuestRegisterController@resendEmail');
                Route::get('email/verify/{id}/{hash}/{client_id}', 'System\GuestRegisterController@verifyGuestRegisteredEmail')->name('guest-register.verification.verify');
                Route::get('service/ruc/{number}', 'System\ServiceController@ruc');
            });
        });
        //guest-Register
        // Route::prefix('guest-register')->group(function () {       
        //     $config = Configuration::first();
        //     if ($config && $config->enable_guest_register) {     
        //         Route::get('/', 'System\GuestRegisterController@index')->name('guest.register.index');
        //         Route::post('register', 'System\GuestRegisterController@register');
        //         Route::post('resend-email', 'System\GuestRegisterController@resendEmail');
        //         Route::get('email/verify/{id}/{hash}/{client_id}', 'System\GuestRegisterController@verifyGuestRegisteredEmail')->name('guest-register.verification.verify');
        //         Route::get('service/ruc/{number}', 'System\ServiceController@ruc');
        //     }else{
        //         Route::get('/', 'System\GuestRegisterController@disabled')->name('guest.register.disabled');
        //     }
        // });

        // ─── Marketplace público (ebaemy.com/marketplace) ────────────────────
        // Vitrina agregadora: productos de tenants opt-in. Redirige la compra
        // a un lead que se convierte en Order dentro del tenant.
        // mp.attribution: estas cinco rutas son el destino de los anuncios.
        // El middleware guarda en sesion de donde vino el visitante para
        // poder atribuir despues el pedido a su campana.
        Route::get('marketplace',                       'MarketplaceController@index')
             ->middleware(['mp.attribution', 'mp.cache'])->name('marketplace.index');
        // PWA — pantalla offline servida por el service worker cuando no hay red
        Route::view('marketplace/offline', 'marketplace.offline')->name('marketplace.offline');
        // TWA Android — Digital Asset Links. Verifica que la app de Play Store
        // y el dominio son del mismo dueño → quita la barra del navegador en
        // la TWA. El fingerprint sale del keystore (ver TWA_README). Acepta
        // varios separados por coma (upload cert + Play App Signing cert).
        Route::get('.well-known/assetlinks.json', function () {
            $fps = array_filter(array_map('trim', explode(',', (string) env('TWA_SHA256_FINGERPRINT', ''))));
            $pkg = env('TWA_PACKAGE_NAME', 'com.ebaemy.marketplace');
            return response()->json([[
                'relation' => ['delegate_permission/common.handle_all_urls'],
                'target'   => [
                    'namespace'                => 'android_app',
                    'package_name'             => $pkg,
                    'sha256_cert_fingerprints' => array_values($fps),
                ],
            ]])->header('Content-Type', 'application/json');
        })->name('twa.assetlinks');
        // Lo que es de cada visitante y por eso no puede ir dentro del HTML:
        // el orden de las ofertas por su afinidad y sus "vistos
        // recientemente". Ver MarketplaceController::personalization.
        Route::get('marketplace/personalizacion', 'MarketplaceController@personalization')
             ->middleware('throttle:120,1,marketplace.personalization')->name('marketplace.personalization');
        // Secciones de la vitrina del inicio que van bajo el pliegue
        // (carruseles 2-5, videos, ofertas): el inicio las pide al acercarse
        // con el scroll. Ver MarketplaceController::showcaseSection.
        Route::get('marketplace/_vitrina', 'MarketplaceController@showcaseSections')
             ->middleware('throttle:180,1,marketplace.showcase_sections')->name('marketplace.showcase_sections');
        Route::get('marketplace/_vitrina/{seccion}', 'MarketplaceController@showcaseSection')
             ->where('seccion', 'reel-[0-9]+|videos|ofertas')
             ->middleware('throttle:180,1,marketplace.showcase_section')->name('marketplace.showcase_section');
        // El drawer «Categorías», pedido al primer toque (ver categoryMenu).
        Route::get('marketplace/_menu/categorias', 'MarketplaceController@categoryMenu')
             ->middleware('throttle:120,1,marketplace.category_menu')->name('marketplace.category_menu');
        // Token CSRF fuera del HTML — lo que permite que las paginas del
        // marketplace sean identicas para todos los visitantes y por tanto
        // cacheables. Ver MarketplaceController::csrf.
        Route::get('marketplace/csrf', 'MarketplaceController@csrf')
             ->middleware('throttle:60,1,marketplace.csrf')->name('marketplace.csrf');
        // PWA — Web Push (suscripción del comprador). public-key es GET público.
        Route::get('marketplace/push/public-key',  'Marketplace\PushSubscriptionController@publicKey')->name('marketplace.push.key');
        Route::post('marketplace/push/subscribe',  'Marketplace\PushSubscriptionController@subscribe')
             ->middleware('throttle:30,1,marketplace.push.subscribe')->name('marketplace.push.subscribe');
        Route::post('marketplace/push/unsubscribe','Marketplace\PushSubscriptionController@unsubscribe')
             ->middleware('throttle:30,1,marketplace.push.unsubscribe')->name('marketplace.push.unsubscribe');
        // Consentimiento de cookies de medición. Hasta que esto devuelva
        // 'granted' el partial de tracking no carga ningún píxel.
        Route::post('marketplace/ads/consent', 'Marketplace\AdsTrackingController@consent')
             ->middleware('throttle:30,1,marketplace.ads.consent')->name('marketplace.ads.consent');
        // Autocomplete del search bar — devuelve JSON con top 8 listings que
        // matchean el query (título / category_name / tenant_name). Throttle
        // alto porque el front-end dispara con cada keystroke (300ms debounce).
        Route::get('marketplace/api/search-suggest',    'MarketplaceController@searchSuggest')
             ->middleware('throttle:120,1,marketplace.search.suggest')->name('marketplace.search.suggest');
        // Asistente de compras (chat con Claude). Cada mensaje es una llamada
        // de pago a la API: throttle bajo por IP. Ver Marketplace\AssistantController.
        Route::get('marketplace/asistente/estado',      'Marketplace\AssistantController@status')
             ->middleware('throttle:60,1,marketplace.assistant.status')->name('marketplace.assistant.status');
        Route::post('marketplace/asistente',            'Marketplace\AssistantController@message')
             ->middleware('throttle:12,1,marketplace.assistant.message')->name('marketplace.assistant.message');
        Route::post('marketplace/asistente/opinion',    'Marketplace\AssistantController@feedback')
             ->middleware('throttle:30,1,marketplace.assistant.feedback')->name('marketplace.assistant.feedback');
        Route::post('marketplace/asistente/evento',     'Marketplace\AssistantController@event')
             ->middleware('throttle:60,1,marketplace.assistant.event')->name('marketplace.assistant.event');
        Route::get('marketplace/asistente/historial',   'Marketplace\AssistantController@history')
             ->middleware('throttle:30,1,marketplace.assistant.history')->name('marketplace.assistant.history');
        // Autocompletado DNI/RUC en el checkout → nombre/razón social + ubigeo.
        Route::get('marketplace/api/lookup-document',   'MarketplaceController@lookupDocument')
             ->middleware('throttle:30,1,marketplace.lookup.document')->name('marketplace.lookup.document');
        // URL canónica de categoría oficial (Fase D). fullSlug puede contener slashes (p.ej. hogar/muebles/sillas).
        Route::get('marketplace/c/{fullSlug}',          'MarketplaceController@categoryOfficial')
             ->where('fullSlug', '[a-z0-9\-/]+')
             ->middleware(['mp.attribution', 'mp.cache'])
             ->name('marketplace.category_official');
        Route::get('marketplace/categoria/{categorySlug}', 'MarketplaceController@category')
             ->middleware(['mp.attribution', 'mp.cache'])->name('marketplace.category');
        // Directorio de todas las tiendas (antes que tienda/{subdomain}).
        Route::get('marketplace/tiendas',               'MarketplaceController@stores')
             ->middleware(['mp.attribution', 'mp.cache'])->name('marketplace.stores');
        Route::get('marketplace/tienda/{subdomain}',    'MarketplaceController@tenantPage')
             ->where('subdomain', '[a-z0-9][a-z0-9\-]{1,62}')
             ->middleware(['mp.attribution', 'mp.cache'])
             ->name('marketplace.tenant');
        // Enlaces cortos para anuncios: ebaemy.com/m/t/alasitas → la tienda.
        Route::get('m',                                 'MarketplaceController@shortLink')->name('marketplace.short');
        Route::get('m/t/{path}',                        'MarketplaceController@shortLink')
             ->where('path', '[A-Za-z0-9][A-Za-z0-9\-]{1,62}')->defaults('kind', 't')->name('marketplace.short.tenant');
        Route::get('m/c/{path}',                        'MarketplaceController@shortLink')
             ->where('path', '[A-Za-z0-9\-/]+')->defaults('kind', 'c')->name('marketplace.short.category');
        // Compartir un producto: enlace corto y foto JPG para la vista previa.
        // m/i va SIN .jpg: nginx sirve como estatico todo lo que acaba en .jpg
        // y daria 404 sin llegar a PHP.
        Route::get('m/p/{id}',                          'MarketplaceController@shareProduct')
             ->whereNumber('id')->name('marketplace.share.product');
        Route::get('m/i/{id}',                          'MarketplaceController@shareImage')
             ->whereNumber('id')->name('marketplace.share.image');
        Route::get('marketplace/item/{slug}',           'MarketplaceController@show')
             ->middleware(['mp.attribution', 'mp.cache'])->name('marketplace.item');
        Route::get('marketplace/go/{slug}',       'MarketplaceController@go')->name('marketplace.go');
        Route::post('marketplace/item/{slug}/solicitar', 'MarketplaceController@lead')
             ->middleware('throttle:10,1,marketplace.lead')
             ->name('marketplace.lead');
        Route::post('marketplace/item/{slug}/review', 'MarketplaceController@review')
             ->middleware('throttle:5,1,marketplace.review')
             ->name('marketplace.review');
        Route::get('marketplace/gracias/{slug}',  'MarketplaceController@thanks')->name('marketplace.thanks');
        // ─── Páginas legales / informativas del marketplace ──────────────────
        Route::get('marketplace/faq',             'MarketplaceController@faq')->middleware('mp.cache')->name('marketplace.faq');
        Route::get('marketplace/terminos',        'MarketplaceController@terms')->middleware('mp.cache')->name('marketplace.terms');
        Route::get('marketplace/privacidad',      'MarketplaceController@privacy')->middleware('mp.cache')->name('marketplace.privacy');
        Route::get('marketplace/envios-y-devoluciones', 'MarketplaceController@shippingReturns')->middleware('mp.cache')->name('marketplace.shipping_returns');

        // ─── Auth del comprador (cross-tenant) ───────────────────────────────
        // Magic link + codigo 6 digitos. Cuenta opcional: no requerido
        // para comprar. SESSION_DOMAIN=.ebaemy.com hace que la sesion
        // de aqui sea reconocida en cualquier subdominio del tenant.
        Route::get('marketplace/login',                   'MarketplaceAuthController@showLogin')->name('marketplace.login');
        // Magic link (passwordless): rapido para usuarios nuevos.
        Route::post('marketplace/auth/request',           'MarketplaceAuthController@requestLink')
             ->middleware('throttle:10,1,marketplace.auth.request')->name('marketplace.auth.request');
        Route::get('marketplace/auth/code',               'MarketplaceAuthController@showCodeForm')->name('marketplace.auth.code_form');
        Route::post('marketplace/auth/verify-code',       'MarketplaceAuthController@verifyCode')
             ->middleware('throttle:20,1,marketplace.auth.verify_code')->name('marketplace.auth.verify_code');
        Route::get('marketplace/auth/verify',             'MarketplaceAuthController@verifyToken')->name('marketplace.auth.verify');
        // Login con password: para usuarios recurrentes.
        Route::post('marketplace/auth/login',             'MarketplaceAuthController@loginPassword')
             ->middleware('throttle:10,1,marketplace.auth.login_password')->name('marketplace.auth.login_password');
        // Login con Google (OAuth 2.0).
        Route::get('marketplace/auth/google',             'MarketplaceAuthController@googleRedirect')->name('marketplace.auth.google');
        Route::get('marketplace/auth/google/callback',    'MarketplaceAuthController@googleCallback')->name('marketplace.auth.google_callback');
        // Registro con form completo (alternativa al magic link).
        Route::get('marketplace/register',                'MarketplaceAuthController@showRegister')->name('marketplace.register');
        Route::post('marketplace/register',               'MarketplaceAuthController@register')
             ->middleware('throttle:5,1,marketplace.auth.register')->name('marketplace.auth.register');
        Route::post('marketplace/auth/logout',            'MarketplaceAuthController@logout')->name('marketplace.auth.logout');
        Route::get('marketplace/account',                 'MarketplaceAuthController@account')->name('marketplace.account');
        Route::get('marketplace/account/orders',          'MarketplaceAuthController@accountOrders')->name('marketplace.account.orders');
        Route::get('marketplace/account/coupons',         'MarketplaceAuthController@accountCoupons')->name('marketplace.account.coupons');
        Route::get('marketplace/account/coupons/count',   'MarketplaceAuthController@accountCouponsCount')->name('marketplace.account.coupons.count');
        Route::get('marketplace/account/settings',        'MarketplaceAuthController@settings')->name('marketplace.account.settings');
        Route::post('marketplace/account/settings',       'MarketplaceAuthController@saveSettings')
             ->middleware('throttle:10,1,marketplace.account.settings_save')->name('marketplace.account.settings_save');

        // ─── Favoritos / wishlist (session-based, sin login obligatorio) ─────
        Route::get('marketplace/favoritos',       'MarketplaceController@favorites')->name('marketplace.favorites');
        Route::get('marketplace/favorites/json',  'MarketplaceController@favoritesJson')->name('marketplace.favorites.json');
        Route::post('marketplace/favorites/toggle','MarketplaceController@favoritesToggle')
             ->middleware('throttle:60,1,marketplace.favorites.toggle')->name('marketplace.favorites.toggle');

        Route::get('sitemap-marketplace.xml',     'MarketplaceController@sitemap')->name('marketplace.sitemap');
        Route::get('robots.txt',                  'MarketplaceController@robots')->name('marketplace.robots');
        Route::get('ads.txt',                     'MarketplaceController@adsTxt')->name('marketplace.ads_txt');
        Route::get('feeds/meta-catalog.xml',      'MarketplaceController@metaCatalog')->name('marketplace.feed.meta');
        Route::get('feeds/google-merchant.xml',   'MarketplaceController@metaCatalog')->name('marketplace.feed.google');
        // TikTok Catalog Manager acepta el mismo XML (formato Google/RSS 2.0); URL propia para no confundir.
        Route::get('feeds/tiktok-catalog.xml',    'MarketplaceController@metaCatalog')->name('marketplace.feed.tiktok');

        // ─── Carrito multi-tienda (marketplace central) ──────────────────────
        Route::get('marketplace/cart',             'MarketplaceCartController@show')->name('marketplace.cart');
        Route::get('marketplace/cart/json',        'MarketplaceCartController@summary')->name('marketplace.cart.json');
        Route::get('marketplace/cart/mini',        'MarketplaceCartController@mini')->name('marketplace.cart.mini');
        Route::post('marketplace/cart',            'MarketplaceCartController@add')
             ->middleware('throttle:60,1,marketplace.cart.add')->name('marketplace.cart.add');
        Route::post('marketplace/cart/bulk-add',   'MarketplaceCartController@bulkAdd')
             ->middleware('throttle:20,1,marketplace.cart.bulk_add')->name('marketplace.cart.bulk_add');
        Route::patch('marketplace/cart/{listing}', 'MarketplaceCartController@update')
             ->where('listing', '[0-9]+(-[0-9]+)?')->name('marketplace.cart.update');
        Route::delete('marketplace/cart/{listing}','MarketplaceCartController@destroy')
             ->where('listing', '[0-9]+(-[0-9]+)?')->name('marketplace.cart.destroy');
        Route::delete('marketplace/cart',          'MarketplaceCartController@clear')->name('marketplace.cart.clear');

        // ─── Checkout multi-tienda ───────────────────────────────────────────
        Route::get('marketplace/checkout',         'MarketplaceCheckoutController@show')
             ->middleware('throttle:30,1,marketplace.checkout')->name('marketplace.checkout');
        // El 3.er parámetro da al límite su PROPIO contador: sin él, Laravel
        // usa uno solo por IP para todas las rutas con throttle (cupones,
        // buscador, carruseles…) y el envío del pedido daba 429 a quien
        // había navegado un poco (encontrado en una prueba, 2026-12-05).
        Route::post('marketplace/checkout',        'MarketplaceCheckoutController@store')
             ->middleware('throttle:6,1,mp-checkout-store')->name('marketplace.checkout.store');
        // Newsletter público del marketplace — captura de leads opt-in.
        // Crea/actualiza una MarketingContact con consent_marketing=true.
        // Throttle 10/min por IP para evitar abuso.
        Route::post('marketplace/newsletter',     'MarketplaceController@newsletterSubscribe')
             ->middleware('throttle:10,1,marketplace.newsletter')->name('marketplace.newsletter');

        // Validación AJAX de cupones por tienda — el cliente ingresa código,
        // el endpoint switchea al tenant correspondiente y corre PromotionEngine
        // en preview (commit=false) para retornar el descuento aplicable sin
        // alterar los contadores. Throttle agresivo para evitar fuerza bruta
        // de códigos.
        // Oficinas de la agencia en la ciudad elegida (entrega en provincia).
        Route::get('marketplace/checkout/oficinas', 'MarketplaceCheckoutController@agencyOffices')
             ->middleware('throttle:60,1,mp-checkout-offices')->name('marketplace.checkout.offices');
        Route::post('marketplace/checkout/coupon', 'MarketplaceCheckoutController@validateCoupon')
             ->middleware('throttle:20,1,marketplace.checkout.coupon')->name('marketplace.checkout.coupon');
        Route::delete('marketplace/checkout/coupon/{hostnameId}', 'MarketplaceCheckoutController@removeCoupon')
             ->middleware('throttle:30,1,marketplace.checkout.coupon.remove')->whereNumber('hostnameId')->name('marketplace.checkout.coupon.remove');
        Route::get('marketplace/order/{number}',   'MarketplaceCheckoutController@confirmation')
             ->middleware('throttle:30,1,marketplace.order.confirmation')
             ->where('number', 'MP-[A-Z0-9\-]+')->name('marketplace.order.confirmation');

        // Postventa: el comprador reporta un problema con su pedido MP (mismo
        // acceso que la confirmación: sesión, token o dueño).
        Route::get('marketplace/order/{number}/problema', 'MarketplaceClaimController@create')
             ->middleware('throttle:30,1,marketplace.order.claim')
             ->where('number', 'MP-[A-Z0-9\-]+')->name('marketplace.order.claim');
        Route::post('marketplace/order/{number}/problema', 'MarketplaceClaimController@store')
             ->middleware('throttle:6,1,marketplace.order.claim.store')
             ->where('number', 'MP-[A-Z0-9\-]+')->name('marketplace.order.claim.store');

        // La TIENDA confirma o anula un pedido del marketplace en un toque desde
        // el WhatsApp que recibe (token propio del subpedido, sin entrar al panel).
        Route::get('marketplace/tienda/pedido/{sub}/{token}', 'MarketplaceStoreConfirmController@show')
             ->middleware('throttle:60,1,marketplace.store.confirm')
             ->whereNumber('sub')->where('token', '[A-Za-z0-9]{20,64}')->name('marketplace.store.confirm');
        Route::post('marketplace/tienda/pedido/{sub}/{token}/confirmar', 'MarketplaceStoreConfirmController@confirm')
             ->middleware('throttle:20,1,marketplace.store.confirm.yes')
             ->whereNumber('sub')->where('token', '[A-Za-z0-9]{20,64}')->name('marketplace.store.confirm.yes');
        Route::post('marketplace/tienda/pedido/{sub}/{token}/anular', 'MarketplaceStoreConfirmController@reject')
             ->middleware('throttle:20,1,marketplace.store.confirm.no')
             ->whereNumber('sub')->where('token', '[A-Za-z0-9]{20,64}')->name('marketplace.store.confirm.no');

        // ─── MercadoPago: return + webhook + retry ───────────────────────────
        // Return: MP redirige aquí tras pago (success/failure/pending).
        Route::get('marketplace/payment/return',   'MarketplaceCheckoutController@paymentReturn')
             ->middleware('throttle:30,1,marketplace.payment.return')->name('marketplace.payment.return');
        // Webhook: MP envía notificación POST cuando el estado del pago cambia.
        // Sin throttle agresivo — MP reenvía si falla; pero limitamos para
        // evitar spam si alguien descubre la URL.
        Route::post('marketplace/payment/webhook', 'MarketplaceCheckoutController@paymentWebhook')
             ->middleware('throttle:60,1,marketplace.payment.webhook')->name('marketplace.payment.webhook');
        // Retry: el cliente puede reintentar pago si cerró la pestaña.
        Route::get('marketplace/payment/{number}/retry', 'MarketplaceCheckoutController@paymentRetry')
             ->middleware('throttle:10,1,marketplace.payment.retry')
             ->where('number', 'MP-[A-Z0-9\-]+')->name('marketplace.payment.retry');

        // ─── Onboarding de sellers (captación pública) ───────────────────────
        // Flujo completo:
        //   /seller                          → landing informativa
        //   /seller/register                 → form multi-paso de pre-registro
        //   /seller/register/validate-ruc    → AJAX: autocomplete desde SUNAT
        //   /seller/register/check-subdomain → AJAX: disponibilidad
        //   /seller/application/{token}      → portal de seguimiento
        // La aprobación manual la hace el SuperAdmin desde
        // /admin/seller-applications (definido arriba, bajo auth:admin).
        Route::get('seller', 'SellerLandingController@show')->name('seller.landing');
        Route::get('seller/access',  'SellerLandingController@access')->name('seller.access');
        Route::post('seller/access', 'SellerLandingController@accessGo')
             ->middleware('throttle:20,1,seller.access.go')->name('seller.access.go');
        Route::get('seller/register', 'SellerRegistrationController@create')->name('seller.register');
        Route::post('seller/register', 'SellerRegistrationController@store')
             // 5 intentos / 60min era demasiado restrictivo — sellers
             // reales con errores de validacion (RUC, subdominio en uso,
             // logo invalido) se bloqueaban antes de poder completar.
             // Subimos a 20/30min: suficiente para retries normales,
             // sigue protegiendo de spam masivo.
             ->middleware('throttle:20,30,seller.register.store')
             ->name('seller.register.store');
        Route::get('seller/register/validate-ruc', 'SellerRegistrationController@validateRuc')
             ->middleware('throttle:30,1,seller.register.validate_ruc')
             ->name('seller.register.validate_ruc');
        Route::get('seller/register/check-subdomain', 'SellerRegistrationController@checkSubdomain')
             ->middleware('throttle:30,1,seller.register.check_subdomain')
             ->name('seller.register.check_subdomain');
        Route::post('seller/upload-logo', 'SellerRegistrationController@uploadLogo')
             ->middleware('throttle:6,60,seller.upload_logo')
             ->name('seller.upload_logo');
        Route::get('seller/application/{token}', 'SellerApplicationStatusController@show')
             ->where('token', '[A-Za-z0-9]+')
             ->name('seller.application.status');
        Route::post('seller/application/resend', 'SellerRegistrationController@resendTracking')
             ->middleware('throttle:3,60,seller.application.resend')
             ->name('seller.application.resend');

        // Solicitud de ACTIVACIÓN de tienda virtual para tenants existentes
        // (clientes de facturación/POS que aún no tienen marketplace_enabled).
        Route::get('seller/request-activation', 'SellerRegistrationController@createActivation')
             ->name('seller.request_activation');
        Route::post('seller/request-activation', 'SellerRegistrationController@storeActivation')
             ->middleware('throttle:5,60,seller.request_activation.store')
             ->name('seller.request_activation.store');

        // Aliases SEO/marketing — todas redirigen 301 a /seller para no
        // dispersar autoridad de página. Los CTAs en redes sociales y ads
        // pueden apuntar a la URL más natural según la campaña.
        foreach (['vender', 'vende-en-ebaemy', 'vende', 'crear-tienda', 'crear-tienda-gratis'] as $alias) {
            Route::get($alias, function () {
                return redirect()->route('seller.landing', [], 301);
            });
        }

        // Página pública de planes y precios
        Route::get('precios', 'PricingController@show')->name('pricing');
        Route::get('planes', function () { return redirect()->route('pricing', [], 301); });

        // ─── Opt-out público (cancelar suscripción marketing) ────────────────
        // El token va incrustado en cada mensaje, no requiere login.
        Route::get('unsubscribe/{token}',  'MarketingOptOutController@show')
             ->where('token', '[A-Za-z0-9]+')->name('marketing.optout.show');
        Route::post('unsubscribe/{token}', 'MarketingOptOutController@confirm')
             ->where('token', '[A-Za-z0-9]+')->name('marketing.optout.confirm');

        // ─── Webhook inbound marketing (Meta Cloud / QR API) ─────────────────
        // El handshake de verificación es GET (Meta lo invoca al configurar el
        // webhook). Los mensajes inbound entran por POST. STOP automático.
        Route::get('webhooks/marketing/inbound',  'MarketingInboundController@verify')
             ->name('marketing.webhook.verify');
        Route::post('webhooks/marketing/inbound', 'MarketingInboundController@inbound')
             ->name('marketing.webhook.inbound');

        // ─── Webhook de Shalom (cambios de estado de guías) ──────────────────
        // Firmado con HMAC (X-Shalom-Signature); ver ShalomWebhookController.
        Route::post('webhooks/shalom', 'System\ShalomWebhookController@handle')
             ->middleware('throttle:300,1,shalom.webhook')->name('shalom.webhook');

        // Root del central: SIEMPRE redirige al marketplace público.
        // El SuperAdmin puede acceder a su dashboard manualmente vía
        // /dashboard o /login — no tiene sentido que al visitar
        // ebaemy.com vea el panel administrativo.
        //
        // 301 y no el 302 por defecto: para un buscador, un 302 significa
        // «esto es temporal, sigue teniendo en cuenta la raiz», asi que la
        // autoridad del dominio se reparte entre dos URLs en vez de
        // acumularse en la que de verdad queremos posicionar. Con 301 se
        // consolida toda en /marketplace, que es la que tiene el titulo, la
        // descripcion y el JSON-LD de la marca.
        //
        // Excepcion: los lectores de vista previa (WhatsApp, Facebook,
        // Telegram...) no siempre siguen el 301, y entonces «ebaemy.com»
        // compartido sale sin foto ni titulo. A ellos se les sirve una ficha
        // con las etiquetas del marketplace y canonical a /marketplace.
        // Google no esta en la lista: sigue viendo el 301.
        Route::get('/', function (\Illuminate\Http\Request $request) {
            if (\App\Http\Controllers\MarketplaceController::isPreviewBot($request)) {
                return response()->view('marketplace.share-card')->header('Vary', 'User-Agent');
            }
            return redirect()->route('marketplace.index', [], 301)->header('Vary', 'User-Agent');
        });

        Route::middleware('auth:admin')->group(function () {
            Route::get('logs', '\Rap2hpoutre\LaravelLogViewer\LogViewerController@index');
            Route::get('dashboard', 'System\HomeController@index')->name('system.dashboard');

            // ── Cupones de plataforma (asignables a marketplace_users) ───────
            Route::prefix('admin/marketplace/coupons')->name('system.marketplace_coupons.')->group(function () {
                Route::get('/',                'System\MarketplaceCouponController@index')->name('index');
                Route::get('records',          'System\MarketplaceCouponController@records')->name('records');
                Route::post('/',               'System\MarketplaceCouponController@store')->name('store');
                Route::put('{id}',             'System\MarketplaceCouponController@update')->name('update')->whereNumber('id');
                Route::post('{id}/toggle',     'System\MarketplaceCouponController@toggle')->name('toggle')->whereNumber('id');
                Route::delete('{id}',          'System\MarketplaceCouponController@destroy')->name('destroy')->whereNumber('id');
                Route::post('{id}/assign',     'System\MarketplaceCouponController@assign')->name('assign')->whereNumber('id');
                Route::get('{id}/assignments', 'System\MarketplaceCouponController@assignments')->name('assignments')->whereNumber('id');
            });

            // ── Categorías oficiales del marketplace (árbol global) ──────────
            Route::prefix('admin/marketplace/categories')->name('system.marketplace_categories.')->group(function () {
                Route::get('/',               'System\MarketplaceCategoryController@index')->name('index');
                Route::get('tree',            'System\MarketplaceCategoryController@tree')->name('tree');
                Route::get('records',         'System\MarketplaceCategoryController@records')->name('records');
                Route::get('unclassified',    'System\MarketplaceCategoryController@unclassifiedListings')->name('unclassified');
                Route::get('migration-stats', 'System\MarketplaceCategoryController@categoryMigrationStats')->name('migration_stats');
                Route::get('bulk-assign',     function() { return view('system.marketplace_categories.bulk-assign'); })->name('bulk_assign');
                Route::post('/',              'System\MarketplaceCategoryController@store')->name('store');
                Route::put('{id}',            'System\MarketplaceCategoryController@update')->name('update')->whereNumber('id');
                Route::post('{id}/toggle',    'System\MarketplaceCategoryController@toggle')->name('toggle')->whereNumber('id');
                Route::delete('{id}',         'System\MarketplaceCategoryController@destroy')->name('destroy')->whereNumber('id');
                Route::post('assign-bulk',    'System\MarketplaceCategoryController@assignBulk')->name('assign_bulk');
            });

            // ── Solicitudes de nuevas categorías (sellers piden) ─────────────
            Route::prefix('admin/marketplace/category-requests')->name('system.marketplace_category_requests.')->group(function () {
                Route::get('/',              'System\MarketplaceCategoryRequestController@index')->name('index');
                Route::get('records',        'System\MarketplaceCategoryRequestController@records')->name('records');
                Route::get('{id}',           'System\MarketplaceCategoryRequestController@show')->name('show')->whereNumber('id');
                Route::post('{id}/approve',  'System\MarketplaceCategoryRequestController@approve')->name('approve')->whereNumber('id');
                Route::post('{id}/reject',   'System\MarketplaceCategoryRequestController@reject')->name('reject')->whereNumber('id');
            });

            // ── Pedidos multi-tienda creados desde el marketplace central ────
            Route::prefix('admin/marketplace/orders')->name('system.marketplace_orders.')->group(function () {
                Route::get('/',              'System\MarketplaceOrderController@index')->name('index');
                Route::get('records',        'System\MarketplaceOrderController@records')->name('records');
                Route::get('{id}',           'System\MarketplaceOrderController@show')->name('show')->whereNumber('id');
                Route::post('{id}/retry',    'System\MarketplaceOrderController@retry')->name('retry')->whereNumber('id');
                Route::post('{id}/cancel',   'System\MarketplaceOrderController@cancel')->name('cancel')->whereNumber('id');
                Route::post('{id}/sub/{subId}/retry', 'System\MarketplaceOrderController@retrySubOrder')
                     ->name('sub_retry')->whereNumber('id')->whereNumber('subId');
            });

            // ── Campanita de notificaciones del SuperAdmin ─────────────────
            Route::prefix('admin/notifications')->name('system.admin_notifications.')->group(function () {
                Route::get('feed',          'System\AdminNotificationController@feed')->name('feed');
                Route::get('/',             'System\AdminNotificationController@index')->name('index');
                Route::post('{id}/read',    'System\AdminNotificationController@markRead')->name('read')->whereNumber('id');
                Route::post('read-all',     'System\AdminNotificationController@markAllRead')->name('read_all');
            });

            // ── WhatsApp SuperAdmin (notificaciones SaaS → tenants) ─────────
            Route::prefix('admin/whatsapp')->name('system.whatsapp.')->group(function () {
                Route::get('/',               'System\WhatsAppSystemController@index')->name('index');
                Route::get('data',            'System\WhatsAppSystemController@data')->name('data');
                Route::put('settings',        'System\WhatsAppSystemController@update')->name('settings.update');
                Route::put('admin-alerts',    'System\WhatsAppSystemController@adminAlertsUpdate')->name('admin_alerts.update');
                Route::post('admin-alerts/test', 'System\WhatsAppSystemController@adminAlertsTest')->name('admin_alerts.test');
                Route::post('test',           'System\WhatsAppSystemController@test')->name('test');
                Route::get('tenants',         'System\WhatsAppSystemController@tenants')->name('tenants');
                Route::post('notify-tenant',  'System\WhatsAppSystemController@notifyTenant')->name('notify_tenant');
                Route::get('logs',            'System\WhatsAppSystemController@logs')->name('logs');
                // Número de la plataforma vinculado por QR (Evolution propio)
                Route::get('qr',              'System\WhatsAppSystemController@qrEstado')->name('qr.estado');
                Route::post('qr/conectar',    'System\WhatsAppSystemController@qrConectar')->name('qr.conectar');
                Route::get('qr/codigo',       'System\WhatsAppSystemController@qrCodigo')->name('qr.codigo');
                Route::post('qr/desconectar', 'System\WhatsAppSystemController@qrDesconectar')->name('qr.desconectar');
            });

            // ── Servicios y costos: qué servicios externos se pagan ─────────
            Route::prefix('admin/servicios')->name('system.platform_services.')->group(function () {
                Route::get('/',              'System\PlatformServicesController@index')->name('index');
                Route::put('custom',         'System\PlatformServicesController@storeCustom')->name('custom');
                Route::delete('custom/{id}', 'System\PlatformServicesController@destroyCustom')->whereNumber('id')->name('custom.destroy');
                Route::put('{key}',          'System\PlatformServicesController@update')->where('key', '[a-z_]+')->name('update');
            });

            // ── Shalom: llave única de ebaemy + catálogo de oficinas ───────
            Route::prefix('admin/shalom')->name('system.shalom.')->group(function () {
                Route::get('/',      'System\ShalomSystemController@index')->name('index');
                Route::put('key',    'System\ShalomSystemController@updateKey')->name('key');
                Route::put('plan',   'System\ShalomSystemController@updatePlan')->name('plan');
                Route::post('webhook', 'System\ShalomSystemController@webhook')->name('webhook');
                Route::post('check', 'System\ShalomSystemController@check')->name('check');
                Route::post('sync',  'System\ShalomSystemController@sync')->name('sync');
            });

            // ── Marketing centralizado (campañas multicanal con opt-out) ────
            Route::prefix('admin/marketing/campaigns')->name('system.marketing.campaigns.')->group(function () {
                Route::get('/',               'System\MarketingCampaignController@index')->name('index');
                Route::get('create',          'System\MarketingCampaignController@create')->name('create');
                Route::post('/',              'System\MarketingCampaignController@store')->name('store');
                Route::get('{id}',            'System\MarketingCampaignController@show')->name('show')->whereNumber('id');
                Route::post('{id}/build',     'System\MarketingCampaignController@buildTargets')->name('build')->whereNumber('id');
                Route::post('{id}/dispatch',  'System\MarketingCampaignController@sendBatch')->name('dispatch')->whereNumber('id');
                Route::post('{id}/dispatch-async', 'System\MarketingCampaignController@sendAsync')->name('dispatch_async')->whereNumber('id');
            });

            // ── Solicitudes de sellers (onboarding con aprobación manual) ────
            Route::prefix('admin/seller-applications')->name('system.seller_applications.')->group(function () {
                Route::get('/',                       'System\SellerApplicationController@index')->name('index');
                Route::get('records',                 'System\SellerApplicationController@records')->name('records');
                Route::get('{id}',                    'System\SellerApplicationController@show')->name('show')->whereNumber('id');
                Route::post('{id}/under-review',      'System\SellerApplicationController@markUnderReview')->name('under_review')->whereNumber('id');
                Route::post('{id}/approve',           'System\SellerApplicationController@approve')->name('approve')->whereNumber('id');
                Route::post('{id}/reject',            'System\SellerApplicationController@reject')->name('reject')->whereNumber('id');
                Route::post('{id}/request-documents', 'System\SellerApplicationController@requestDocuments')->name('request_documents')->whereNumber('id');
                Route::post('{id}/notes',             'System\SellerApplicationController@addNote')->name('add_note')->whereNumber('id');
                Route::put('{id}',                    'System\SellerApplicationController@update')->name('update')->whereNumber('id');
            });

            // ── Moderación marketplace central ──────────────────────────────
            Route::prefix('admin/marketplace')->name('system.marketplace.')->group(function () {
                Route::get('/',                       'System\MarketplaceAdminController@dashboard')->name('dashboard');
                Route::get('feeds',                   'System\MarketplaceAdminController@feeds')->name('feeds');
                Route::get('listings',                'System\MarketplaceAdminController@listings')->name('listings');
                Route::post('listings/{id}/status',   'System\MarketplaceAdminController@updateListingStatus')->name('listings.status');
                Route::post('listings/{id}/featured', 'System\MarketplaceAdminController@toggleListingFeatured')->name('listings.featured');
                Route::post('tenant/{clientId}/verify', 'System\MarketplaceAdminController@toggleTenantVerified')->name('tenant.verify');
                Route::get('reviews',                   'System\MarketplaceAdminController@reviews')->name('reviews');
                Route::post('reviews/{id}/approve',     'System\MarketplaceAdminController@approveReview')->name('reviews.approve');
                Route::post('reviews/{id}/reject',      'System\MarketplaceAdminController@rejectReview')->name('reviews.reject');
                Route::get('tiendas-externas',        'System\MarketplaceExternalSellerController@index')->name('external_sellers');
                Route::post('tiendas-externas/{id}',  'System\MarketplaceExternalSellerController@update')->name('external_sellers.update')->whereNumber('id');
                // Alta por API key: el administrador crea la tienda y le entrega su llave.
                Route::post('tiendas-externas',       'System\MarketplaceExternalSellerController@store')->name('external_sellers.store');
                Route::post('tiendas-externas/{id}/llave', 'System\MarketplaceExternalSellerController@rotateKey')->name('external_sellers.rotate_key')->whereNumber('id');
                Route::get('publicidad',              'System\MarketplaceAdRequestController@index')->name('ads');
                Route::post('publicidad/{id}',        'System\MarketplaceAdRequestController@update')->name('ads.update')->whereNumber('id');
                Route::get('seo',                     'System\MarketplaceAdminController@seo')->name('seo');
                Route::post('seo',                    'System\MarketplaceAdminController@seoUpdate')->name('seo.update');
                // Portada de temporada del inicio (fase 2 del rediseño).
                Route::get('portada',                 'System\MarketplaceAdminController@hero')->name('hero');
                Route::post('portada',                'System\MarketplaceAdminController@heroUpdate')->name('hero.update');
                // Asistente de compras (chat con Claude): métricas, conversaciones y gasto.
                Route::get('asistente',               'System\MarketplaceAssistantAdminController@index')->name('assistant');
                Route::get('asistente/{id}',          'System\MarketplaceAssistantAdminController@show')->name('assistant.show')->whereNumber('id');
                Route::post('asistente/ia',           'System\MarketplaceAssistantAdminController@saveAi')->name('assistant.ai');
                Route::post('asistente/ia/probar',    'System\MarketplaceAssistantAdminController@testAi')->name('assistant.ai.test');
                Route::get('leads',                   'System\MarketplaceAdminController@leads')->name('leads');
                Route::get('leads/export',            'System\MarketplaceAdminController@exportLeads')->name('leads.export');
                Route::post('leads/{id}/retry',       'System\MarketplaceAdminController@retryLead')->name('leads.retry');
                Route::post('leads/{id}/archive',     'System\MarketplaceAdminController@archiveLead')->name('leads.archive');
            });

            //Clients
            Route::get('clients', 'System\ClientController@index')->name('system.clients.index');
            Route::get('clients/records', 'System\ClientController@records');
            Route::get('clients/record/{client}', 'System\ClientController@record');

            Route::get('clients/create', 'System\ClientController@create');
            Route::get('clients/tables', 'System\ClientController@tables');
            Route::get('clients/charts', 'System\ClientController@charts');
            Route::post('clients', 'System\ClientController@store');
            Route::post('clients/update', 'System\ClientController@update');
            Route::get('clients/search', 'System\ClientController@search');

            Route::get('clients/{client}/domains-panel', 'System\ClientController@domains')->name('system.client.domains');

            Route::delete('clients/{client}/{input_validate}', 'System\ClientController@destroy');
            // Route::delete('clients/{client}', 'System\ClientController@destroy');

            Route::post('clients/password/{client}', 'System\ClientController@password');
            Route::post('clients/locked_emission', 'System\ClientController@lockedEmission');
            Route::post('clients/locked_tenant', 'System\ClientController@lockedTenant');
            // Route::post('clients/locked_tenant', 'System\ClientController@lockedTenant'); //Linea repetida

            Route::post('clients/locked_user', 'System\ClientController@lockedUser');
            Route::post('clients/renew_plan', 'System\ClientController@renewPlan');

            Route::post('clients/set_billing_cycle', 'System\ClientController@startBillingCycle');

            Route::post('clients/locked-by-column', 'System\ClientController@lockedByColumn');
            Route::post('secret-login', 'System\SecretLoginController@secretLogin')->middleware('throttle:10,1');

            Route::post('clients/upload', 'System\ClientController@upload');
            Route::post('clients/{id}/upload-logo', 'System\ClientController@uploadTenantLogo')->whereNumber('id');
            Route::get('clients/confirm-limit-reseller', 'System\ClientController@confirmLimitReseller');

            Route::get('client_payments/records/{client_id}', 'System\ClientPaymentController@records');
            Route::get('client_payments/client/{client_id}', 'System\ClientPaymentController@client');
            Route::get('client_payments/tables', 'System\ClientPaymentController@tables');
            Route::post('client_payments', 'System\ClientPaymentController@store');
            Route::delete('client_payments/{client_payment}', 'System\ClientPaymentController@destroy');
            Route::post('client_payments/cancel_payment/{client_payment_id}', 'System\ClientPaymentController@cancel_payment');

            Route::get('client_account_status/records/{client_id}', 'System\AccountStatusController@records');
            Route::get('client_account_status/client/{client_id}', 'System\AccountStatusController@client');
            Route::get('client_account_status/tables', 'System\AccountStatusController@tables');

            //Planes
            Route::get('plans', 'System\PlanController@index')->name('system.plans.index');
            Route::get('plans/records', 'System\PlanController@records');
            Route::get('plans/tables', 'System\PlanController@tables');
            Route::get('plans/record/{plan}', 'System\PlanController@record');
            Route::post('plans', 'System\PlanController@store');
            Route::delete('plans/{plan}', 'System\PlanController@destroy');
            Route::get('plans/{plan}/features',  'System\PlanController@features');
            Route::post('plans/{plan}/features', 'System\PlanController@syncFeatures');

            // Themes
            Route::get('themes', 'System\ThemeController@index')->name('system.themes.index');
            Route::get('themes/records', 'System\ThemeController@records');
            Route::get('themes/available', 'System\ThemeController@available');
            Route::post('themes', 'System\ThemeController@store');
            Route::post('themes/toggle/{id}', 'System\ThemeController@toggleStatus');
            Route::delete('themes/{id}', 'System\ThemeController@destroy');
            Route::post('themes/{id}/install', 'System\ThemeController@installForClient');

            // Dominios de clientes
            Route::get('clients/{client}/domains', 'System\ClientDomainController@index');
            Route::post('clients/{client}/domains', 'System\ClientDomainController@store');
            Route::post('domains/{verification}/verify', 'System\ClientDomainController@verify');
            Route::get('domains/{verification}/instructions', 'System\ClientDomainController@getVerificationInstructions');
            Route::post('hostnames/{hostname}/set-primary', 'System\ClientDomainController@setPrimary');
            Route::post('hostnames/{hostname}/toggle-redirect', 'System\ClientDomainController@toggleRedirect');
            Route::post('hostnames/{hostname}/change-subdomain', 'System\ClientDomainController@changeSubdomain');
            Route::delete('hostnames/{hostname}', 'System\ClientDomainController@destroy');

            //Pagos
            Route::get('payment-orders', 'System\PaymentOrderController@index')->name('system.payments.index');
            Route::get('payment-orders/records', 'System\PaymentOrderController@records');
            Route::get('payment-orders/tables', 'System\PaymentOrderController@tables');
            Route::post('payment-orders/cancel/{id}','System\PaymentOrderController@cancel' );
            Route::post('payment-orders/pays/{id}','System\PaymentOrderController@pays' );
            Route::post('payment-orders/notify/{id}','System\PaymentOrderController@notify' );
            Route::post('payment-orders/updateTable','System\PaymentOrderController@updateTable');
            Route::post('payment-orders/create','System\PaymentOrderController@create' );
            Route::post('payment-orders/updateClient/{id}','System\PaymentOrderController@updateClient' );
            Route::get('payment-orders/client/tables','System\PaymentOrderController@clientTables' );


            //Massive Invoice
            Route::get('massive-invoice', 'System\MassiveInvoiceController@index')->name('system.massive-invoice.index');
            Route::get('massive-invoice/download-format', 'System\MassiveInvoiceController@downloadFormat')->name('system.massive-invoice.download');
            Route::post('massive-invoice/upload', 'System\MassiveInvoiceController@upload')->name('system.massive-invoice.upload');
            Route::post('massive-invoice/process', 'System\MassiveInvoiceController@process')->name('system.massive-invoice.process');
            Route::get('massive-invoice/config', 'System\MassiveInvoiceController@config');
            Route::get('massive-invoice/records', 'System\MassiveInvoiceController@records');
            Route::get('massive-invoice/download/{id}/{type}', 'System\MassiveInvoiceController@downloadFile');

            //Users
            Route::get('users/create', 'System\UserController@create')->name('system.users.create');
            Route::get('users/record', 'System\UserController@record');
            Route::post('users', 'System\UserController@store');

            Route::get('services/ruc/{number}', 'System\ServiceController@ruc');

            Route::get('certificates/record', 'System\CertificateController@record');
            Route::post('certificates/uploads', 'System\CertificateController@uploadFile');
            Route::post('certificates/saveSoapUser', 'System\CertificateController@saveSoapUser');
            Route::delete('certificates', 'System\CertificateController@destroy');
            Route::get('configurations', 'System\ConfigurationController@index')->name('system.configuration.index');
            Route::post('configurations/login', 'System\ConfigurationController@storeLoginSettings');
            Route::post('configurations/bg', 'System\ConfigurationController@storeBgLogin');
            Route::post('configurations/other-configuration', 'System\ConfigurationController@storeOtherConfiguration');
            Route::get('configurations/get-other-configuration', 'System\ConfigurationController@getOtherConfiguration');
            Route::get('configurations/seller-onboarding', 'System\ConfigurationController@getSellerOnboarding');
            Route::post('configurations/seller-onboarding', 'System\ConfigurationController@storeSellerOnboarding');
            Route::post('configurations/upload-tenant-ads', 'System\ConfigurationController@uploadTenantAds');

            Route::get('companies/record', 'System\CompanyController@record');
            Route::post('companies', 'System\CompanyController@store');

            // auto-update
            Route::get('auto-update', 'System\UpdateController@index')->name('system.update');
            Route::get('auto-update/branch', 'System\UpdateController@branch')->name('system.update.branch');
            Route::post('auto-update/pull/{branch}', 'System\UpdateController@pull')->name('system.update.pull');
            Route::post('auto-update/artisan/migrate', 'System\UpdateController@artisanMigrate')->name('system.update.artisan.migrate');
            Route::post('auto-update/artisan/migrate/tenant', 'System\UpdateController@artisanTenancyMigrate')->name('system.update.artisan.tenancy.migrate');
            Route::post('auto-update/artisan/clear', 'System\UpdateController@artisanClear')->name('system.update.artisan.clear');
            Route::post('auto-update/composer/install', 'System\UpdateController@composerInstall')->name('system.update.composer.install');
            Route::post('auto-update/keygen', 'System\UpdateController@keygen')->name('system.update.keygen');
            Route::get('auto-update/version', 'System\UpdateController@version')->name('system.update.version');
            Route::get('auto-update/changelog', 'System\UpdateController@changelog')->name('system.changelog');

            //Configuration

            Route::post('configurations', 'System\ConfigurationController@store');
            Route::get('configurations/record', 'System\ConfigurationController@record');
            
            // Visual theme configuration routes
            Route::post('configurations/visual-theme', 'System\ConfigurationController@storeVisualTheme');
            Route::get('configurations/visual-theme', 'System\ConfigurationController@getVisualTheme');
            
            Route::get('information', 'System\ConfigurationController@InfoIndex')->name('system.information');
            Route::get('status/servidor', 'System\StatusController@server')->name('system.status.server');
            Route::get('status/tiendas', 'System\StatusController@stores')->name('system.status.stores');
            Route::get('status/avisos-tiendas', 'System\StatusController@storeAlerts')->name('system.status.store_alerts');
            // Videos promocionales: extra de pago por tienda + bandeja de aprobación.
            Route::get('promo-videos', 'System\PromoVideoController@index')->name('system.promo_videos');
            Route::post('promo-videos/defaults', 'System\PromoVideoController@saveDefaults')->name('system.promo_videos.defaults');
            Route::post('promo-videos/tienda/{client}', 'System\PromoVideoController@saveClient')->name('system.promo_videos.client');
            Route::post('promo-videos/tienda/{client}/pago', 'System\PromoVideoController@registerPayment')->name('system.promo_videos.payment');
            Route::post('promo-videos/video/{video}', 'System\PromoVideoController@review')->name('system.promo_videos.review');
            Route::get('status/history', 'System\StatusController@history')->name('system.status');
            Route::get('status/memory', 'System\StatusController@memory')->name('system.status.memory');
            Route::get('status/cpu', 'System\StatusController@cpu')->name('system.status.cpu');
            Route::get('configurations/apiruc', 'System\ConfigurationController@apiruc');
            Route::get('configurations/apkurl', 'System\ConfigurationController@apkurl');
            Route::post('configurations/emails', 'System\ConfigurationController@emails');
            Route::post('configurations/qrapi', 'System\ConfigurationController@qrapi');

            Route::post('configurations/update-tenant-discount-type-base', 'System\ConfigurationController@updateTenantDiscountTypeBase');

            // ── Analytics (Data Warehouse) ─────────────────────────────────────
            Route::get('analytics', 'System\WarehouseAnalyticsController@index')->name('system.analytics');
            Route::get('analytics/global-kpis',        'System\WarehouseAnalyticsController@globalKpis');
            Route::get('analytics/daily-sales',        'System\WarehouseAnalyticsController@dailySales');
            Route::get('analytics/top-tenants',        'System\WarehouseAnalyticsController@topTenants');
            Route::get('analytics/by-doc-type',        'System\WarehouseAnalyticsController@byDocType');
            Route::get('analytics/plan-distribution',  'System\WarehouseAnalyticsController@planDistribution');
            Route::get('analytics/etl-log',            'System\WarehouseAnalyticsController@etlLog');

            // backup
            Route::get('backup', 'System\BackupController@index')->name('system.backup');
            Route::post('backup/db', 'System\BackupController@db')->name('system.backup.db');
            Route::post('backup/files', 'System\BackupController@files')->name('system.backup.files');
            Route::post('backup/upload', 'System\BackupController@upload')->name('system.backup.upload');

            Route::get('backup/last-backup', 'System\BackupController@mostRecent');
            Route::get('backup/download/{filename}', 'System\BackupController@download');

            // demo_environments
            Route::get('demo_environments/files', 'System\DemoEnvironmentController@getFiles')->name('system.demo.getfiles');
            Route::post('demo_environments/backup-create', 'System\DemoEnvironmentController@create')->name('system.demo.create');
            Route::post('demo_environments/backup-restore', 'System\DemoEnvironmentController@restore')->name('system.demo.restore');
            Route::post('demo_environments/enable-cron', 'System\DemoEnvironmentController@enableCron')->name('system.demo.cron');
            Route::get('demo_environments/client/{client_id}', 'System\DemoEnvironmentController@client');

            /*
            Route::get('ajuste_claves_mysql', function(){

                $sites = \Hyn\Tenancy\Models\Website::all();
                $passwords = [];
                foreach($sites as $site){
                    $contra =md5(sprintf(
                                     '%s.%d',
                                     \Config::get('app.key'),
                                     $site->id
                                 ));
                    $temp = [
                        'username'=>$site->uuid,
                        'password'=>$contra,
                        'query'=>"SET PASSWORD FOR '{$site->uuid}'@'%' = PASSWORD('$contra');"
                    ];
                    $passwords[] = $temp;
                    \DB::update( $temp['query'] );
                }
            });
            */


        });
    });
}
