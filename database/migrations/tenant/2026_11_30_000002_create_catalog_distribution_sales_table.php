<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Avisos de venta que llegan de las tiendas hijas (2026-11-30).
 *
 * Decisión del dueño: esta tienda (Caroline Import) maneja TODO el stock; la
 * hija (Kalu, PRO 9) emite sus boletas y solo avisa «vendí N del código X».
 * Aquí se registra cada aviso (idempotente por uuid), se descuenta el stock
 * con un movimiento de inventario normal (kardex incluido) y se reenvía el
 * stock actualizado a la hija.
 *
 *  - catalog_distribution_targets.stock_reserve: reserva de seguridad que NO
 *    se envía a la hija (evita vender dos veces la última unidad).
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('tenant');

        if ($s->hasTable('catalog_distribution_targets') && !$s->hasColumn('catalog_distribution_targets', 'stock_reserve')) {
            $s->table('catalog_distribution_targets', function (Blueprint $table) {
                $table->decimal('stock_reserve', 12, 2)->default(0);
            });
        }

        if (!$s->hasTable('catalog_distribution_sales')) {
            $s->create('catalog_distribution_sales', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('target_id')->index();
                $table->uuid('uuid')->unique();
                $table->string('hostname', 150)->nullable();
                $table->string('direction', 10)->default('sale');   // sale | reversal
                $table->string('reference_type', 20)->nullable();   // document | sale_note
                $table->string('reference_label', 40)->nullable();  // B001-123
                $table->date('reference_date')->nullable();
                $table->json('lines')->nullable();                   // [{source_item_id, sku, name, qty, applied, message}]
                $table->string('status', 10)->default('applied');   // applied | partial | error
                $table->text('message')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        $s = Schema::connection('tenant');
        $s->dropIfExists('catalog_distribution_sales');
        if ($s->hasTable('catalog_distribution_targets') && $s->hasColumn('catalog_distribution_targets', 'stock_reserve')) {
            $s->table('catalog_distribution_targets', fn (Blueprint $t) => $t->dropColumn('stock_reserve'));
        }
    }
};
