<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Entrega en el checkout del marketplace (2026-12-05, pedido del dueño):
 * «Lima / Callao» con la ubicación real del mapa y «Provincia» con agencia,
 * ciudad y oficina de destino. Aditiva y nullable: los pedidos anteriores
 * siguen igual.
 *
 * - marketplace_orders: modalidad elegida, punto del mapa, agencia y oficina
 *   elegidas para todo el pedido.
 * - tenant_marketplace_orders: la agencia de CADA paquete (la del pedido o
 *   la que el comprador eligió para una tienda que no trabaja con esa).
 *   `shipping_mode` y `agency_office_*` ya existen (2026_11_17_000002).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketplace_orders', function (Blueprint $table) {
            if (!Schema::hasColumn('marketplace_orders', 'delivery_mode')) {
                $table->string('delivery_mode', 12)->nullable()->after('delivery_notes')
                      ->comment('delivery (Lima/Callao) | agency (provincia)');
            }
            if (!Schema::hasColumn('marketplace_orders', 'delivery_lat')) {
                $table->decimal('delivery_lat', 10, 7)->nullable()->after('delivery_mode');
                $table->decimal('delivery_lng', 10, 7)->nullable()->after('delivery_lat');
                $table->string('delivery_maps_url', 255)->nullable()->after('delivery_lng');
            }
            if (!Schema::hasColumn('marketplace_orders', 'delivery_agency')) {
                $table->string('delivery_agency', 40)->nullable()->after('delivery_maps_url');
                $table->unsignedInteger('agency_office_id')->nullable()->after('delivery_agency');
                $table->string('agency_office_name', 180)->nullable()->after('agency_office_id');
                $table->string('agency_office_address', 500)->nullable()->after('agency_office_name');
            }
        });

        Schema::table('tenant_marketplace_orders', function (Blueprint $table) {
            if (!Schema::hasColumn('tenant_marketplace_orders', 'shipping_agency')) {
                $table->string('shipping_agency', 40)->nullable();
            }
            // Por si el entorno no tiene la migración de noviembre.
            if (!Schema::hasColumn('tenant_marketplace_orders', 'shipping_mode')) {
                $table->string('shipping_mode', 12)->nullable();
            }
            if (!Schema::hasColumn('tenant_marketplace_orders', 'agency_office_id')) {
                $table->unsignedInteger('agency_office_id')->nullable();
                $table->string('agency_office_name', 180)->nullable();
                $table->string('agency_office_address', 500)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('marketplace_orders', function (Blueprint $table) {
            foreach (['delivery_mode', 'delivery_lat', 'delivery_lng', 'delivery_maps_url', 'delivery_agency',
                      'agency_office_id', 'agency_office_name', 'agency_office_address'] as $c) {
                if (Schema::hasColumn('marketplace_orders', $c)) {
                    $table->dropColumn($c);
                }
            }
        });
        Schema::table('tenant_marketplace_orders', function (Blueprint $table) {
            if (Schema::hasColumn('tenant_marketplace_orders', 'shipping_agency')) {
                $table->dropColumn('shipping_agency');
            }
        });
    }
};
