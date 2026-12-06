<?php
use App\Http\Controllers\Tenant\ConfigurationImageController;

// generate_token requires auth — moved inside the auth:api group below
$hostname = app(Hyn\Tenancy\Contracts\CurrentHostname::class);
if ($hostname) {
    Route::domain($hostname->fqdn)->group(function () {
        // Distribuir catálogo: aviso de venta de una tienda hija (token X-Catalog-Token del destino)
        Route::post('catalog-distribution/sales', 'Tenant\Api\CatalogDistributionController@sales')->middleware('throttle:600,1');
        Route::post('login', 'Tenant\Api\MobileController@login');

        Route::middleware(['auth:api', 'locked.tenant'])->group(function () {
            // Previously unprotected — now require auth
            Route::get('generate_token', 'Tenant\Api\MobileController@getSeries');
            Route::post('configurations/default-image', [ConfigurationImageController::class, 'upload']);

            //MOBILE
            Route::get('record/qrapi', 'Tenant\Api\MobileController@record_qrapi');
            Route::get('document/series', 'Tenant\Api\MobileController@getSeries');
            Route::get('document/series-dispatch', 'Tenant\Api\MobileController@getSeriesDispatch');
            Route::get('document/paymentmethod', 'Tenant\Api\MobileController@getPaymentmethod');
            Route::get('document/tables', 'Tenant\Api\MobileController@tables');
            Route::get('document/customers', 'Tenant\Api\MobileController@customers');
            Route::post('document/email', 'Tenant\Api\MobileController@document_email');
            Route::post('sale-note', 'Tenant\Api\SaleNoteController@store');
            Route::get('sale-note/series', 'Tenant\Api\SaleNoteController@series');
            Route::get('sale-note/lists', 'Tenant\Api\SaleNoteController@lists');
            Route::post('item', 'Tenant\Api\MobileController@item');
            Route::post('items/{id}/update', 'Tenant\Api\MobileController@updateItem');
            Route::get('configuration-web', 'Tenant\Api\MobileController@configWeb');
            Route::post('item/upload', 'Tenant\Api\MobileController@upload');
            Route::post('person', 'Tenant\Api\MobileController@person');
            Route::get('document/search-items', 'Tenant\Api\MobileController@searchItems');
            Route::get('document/search-customers', 'Tenant\Api\MobileController@searchCustomers');
            Route::post('sale-note/email', 'Tenant\Api\SaleNoteController@email');
            Route::post('sale-note/{id}/generate-cpe', 'Tenant\Api\SaleNoteController@generateCPE');
            Route::get('document/get-data/{id}', 'Tenant\Api\MobileController@getDataToDispatch');

            Route::get('report', 'Tenant\Api\MobileController@report');

            Route::post('documents', 'Tenant\Api\DocumentController@store');
            Route::get('documents/lists', 'Tenant\Api\DocumentController@lists');
            Route::get('documents/lists/{startDate}/{endDate}', 'Tenant\Api\DocumentController@lists');
            Route::post('documents/updatedocumentstatus', 'Tenant\Api\DocumentController@updatestatus');
            Route::post('summaries', 'Tenant\Api\SummaryController@store');
            Route::post('voided', 'Tenant\Api\VoidedController@store');
            Route::post('retentions', 'Tenant\Api\RetentionController@store');
            Route::post('dispatches', 'Tenant\Api\DispatchController@store');
            Route::post('documents/send', 'Tenant\Api\DocumentController@send');
            Route::post('summaries/status', 'Tenant\Api\SummaryController@status');
            Route::post('voided/status', 'Tenant\Api\VoidedController@status');
            Route::get('services/ruc/{number}', 'Tenant\Api\ServiceController@ruc');
            Route::get('services/dni/{number}', 'Tenant\Api\ServiceController@dni');
            Route::post('services/consult_cdr_status', 'Tenant\Api\ServiceController@consultCdrStatus');
            Route::post('services/validate_cpe', 'Tenant\Api\ServiceController@validateCpe');
            Route::post('perceptions', 'Tenant\Api\PerceptionController@store');

            Route::post('dispatches/send', 'Tenant\Api\DispatchController@send');
            Route::post('dispatches/status_ticket', 'Tenant\Api\DispatchController@statusTicket');
            Route::get('dispatches/tables', 'Tenant\Api\DispatchController@tables');
            Route::get('dispatches/records', 'Tenant\Api\DispatchController@records');

            Route::post('documents_server', 'Tenant\Api\DocumentController@storeServer');
            Route::get('document_check_server/{external_id}', 'Tenant\Api\DocumentController@documentCheckServer');

            //liquidacion de compra
            Route::post('purchase-settlements', 'Tenant\Api\PurchaseSettlementController@store');

            //Pedidos
            Route::get('orders', 'Tenant\Api\OrderController@records');
            Route::post('orders', 'Tenant\Api\OrderController@store');

            // ─── Sistema Logístico — Stock Inteligente ──────────────────────────────
            // Cola del almacenero (roles: admin, warehouse)
            Route::prefix('logistic')->group(function () {

                // Cola del almacén
                Route::get('warehouse-queue', [\App\Http\Controllers\Tenant\Logistic\WarehouseQueueController::class, 'index']);
                Route::get('warehouse-queue/{saleNote}', [\App\Http\Controllers\Tenant\Logistic\WarehouseQueueController::class, 'show']);
                Route::post('warehouse-queue/{saleNote}/start-preparation', [\App\Http\Controllers\Tenant\Logistic\WarehouseQueueController::class, 'startPreparation']);
                Route::post('warehouse-queue/{saleNote}/cancel', [\App\Http\Controllers\Tenant\Logistic\WarehouseQueueController::class, 'cancel']);
                Route::get('warehouse-queue/{saleNote}/stock-movements', [\App\Http\Controllers\Tenant\Logistic\WarehouseQueueController::class, 'stockMovements']);

                // Consulta de stock disponible (para ecommerce y POS)
                Route::get('stock-availability/{warehouseId}', [\App\Http\Controllers\Api\Ecommerce\CheckoutController::class, 'stockAvailability']);

                // Stock por ítem en todos los almacenes (para el selector multi-almacén de NVs)
                Route::get('sale-notes/stock-by-item/{item}', [\App\Http\Controllers\Tenant\Logistic\WarehouseDispatchController::class, 'stockByItem']);
            });

            // ─── Ecommerce Checkout (autenticado por token cliente) ─────────────────
            Route::prefix('ecommerce')->group(function () {
                Route::post('checkout', [\App\Http\Controllers\Api\Ecommerce\CheckoutController::class, 'store']);
                Route::get('checkout/{orderId}', [\App\Http\Controllers\Api\Ecommerce\CheckoutController::class, 'show']);
                Route::post('checkout/{orderId}/cancel', [\App\Http\Controllers\Api\Ecommerce\CheckoutController::class, 'cancel']);
            });

            //Company
            Route::get('company', 'Tenant\Api\CompanyController@record');

            // Cotizaciones
            Route::get('quotations/list', 'Tenant\Api\QuotationController@list');
            Route::post('quotations', 'Tenant\Api\QuotationController@store');
            Route::post('quotations/email', 'Tenant\Api\QuotationController@email');
            Route::get('quotations/tables', 'Tenant\Api\QuotationController@tables');

            //Caja
            Route::post('cash/restaurant', 'Tenant\Api\CashController@storeRestaurant');
            Route::post('cash/cash_document', 'Tenant\Api\CashController@cash_document');
            Route::get('cash/opening_cash', 'Tenant\Api\CashController@opening_cash');
            Route::get('cash/opening_cash_check/{cash_id}', 'Tenant\Api\CashController@opening_cash_check');
            Route::get('cash/available-restaurant', 'Tenant\Api\CashController@cash_available');
            Route::post('cash/open', 'Tenant\CashController@store');
            Route::get('cash/close/{cash}', 'Tenant\Api\CashController@close');

            //Vendeya
            Route::prefix('sellnow')->group(function () {
                Route::get('/items', 'Tenant\Api\SellnowController@items');
                Route::get('/categories', 'Tenant\Api\SellnowController@categories');
                Route::post('/favoriteitem', 'Tenant\Api\SellnowController@setFavoriteItem');
            });

            Route::prefix('consigneds')->group(function () {
                Route::get('/tables', 'Tenant\Api\ConsignedController@tables');
                Route::get('/data', 'Tenant\Api\ConsignedController@data');
                Route::get('/records', 'Tenant\Api\ConsignedController@records');
                Route::get('/record/{consigned}', 'Tenant\Api\ConsignedController@record');
                Route::post('', 'Tenant\Api\ConsignedController@store');
                Route::post('/store-document', 'Tenant\Api\ConsignedController@storeDocument');
                Route::get('/search_by_customer/{id}', 'Tenant\Api\ConsignedController@searchByCustomer');
                Route::get('/addresses', 'Tenant\Api\ConsignedController@consignedAddresses');
            });
            // ─── Endpoints movidos dentro de auth (antes estaban sin protección) ───
            Route::get('documents/search/customers', 'Tenant\DocumentController@searchCustomers');
            Route::post('documents/status', 'Tenant\Api\ServiceController@documentStatus');
            Route::get('sendserver/{document_id}/{query?}', 'Tenant\DocumentController@sendServer');
            Route::post('configurations/generateDispatch', 'Tenant\ConfigurationController@generateDispatch');

            // Certificados qz tray — requieren auth:api + locked.tenant
            Route::get('certificates-qztray/private', 'Tenant\CertificateQzTrayController@private');
            Route::get('certificates-qztray/digital', 'Tenant\CertificateQzTrayController@digital');
        });

    });
} else {
    Route::domain(env('APP_URL_BASE'))->group(function () {


        Route::middleware(['auth:system_api'])->group(function () {

            //reseller
            Route::post('reseller/detail', 'System\Api\ResellerController@resellerDetail');
            Route::post('reseller/lockedAdmin', 'System\Api\ResellerController@lockedAdmin');
            Route::post('reseller/lockedTenant', 'System\Api\ResellerController@lockedTenant');
            Route::get('reseller/detailsLimitReseller', 'System\Api\ResellerController@detailsLimitReseller');

            Route::get('restaurant/partner/list', 'System\Api\RestaurantPartnerController@list');
            Route::post('restaurant/partner/store', 'System\Api\RestaurantPartnerController@store');
            Route::post('restaurant/partner/search', 'System\Api\RestaurantPartnerController@search');

        });

        // Una tienda de un sistema externo (PRO 9) se registra sola; firmado con
        // la llave de la PLATAFORMA, no de la tienda.
        Route::post('marketplace/v1/sellers/register', 'System\Api\ExternalSellerController@register')
            ->middleware([\App\Http\Middleware\VerifyMarketplacePlatformSignature::class]);

        // Vendedores externos (PRO 9): publican su catálogo por API firmada.
        // Heredan el throttle:60,1 del grupo 'api'; el emisor reintenta los 429.
        Route::prefix('marketplace/v1')
            ->middleware([\App\Http\Middleware\VerifyExternalSellerSignature::class])
            ->group(function () {
                Route::get('ping', 'System\Api\ExternalSellerController@ping');
                Route::get('categories', 'System\Api\ExternalSellerController@categories');
                Route::post('listings/batch', 'System\Api\ExternalSellerController@batch');
                Route::put('listings/{remoteItemId}', 'System\Api\ExternalSellerController@upsert')->where('remoteItemId', '[0-9]+');
                Route::delete('listings/{remoteItemId}', 'System\Api\ExternalSellerController@destroy')->where('remoteItemId', '[0-9]+');
                Route::get('listings/{remoteItemId}/video', 'System\Api\ExternalSellerController@video')->where('remoteItemId', '[0-9]+');
                Route::post('orders/{orderNumber}/status', 'System\Api\ExternalSellerController@orderStatus');
            });

    });

}
