<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Distribuir catálogo a tiendas «hijas» (2026-11-30).
 *
 * Caso: Caroline Import (esta tienda, PRO 8) reparte sus productos a Kalu
 * (kalu.devaemy.com, PRO 9), que los publica en Saga con los mismos códigos.
 * Cada producto que aquí se guarda se envía por HTTP a cada destino activo.
 *
 *  - catalog_distribution_targets: destinos (URL + token que generó el hijo).
 *  - catalog_distribution_logs: estado del último envío por producto y destino
 *    (una fila por par), para reintentar y auditar.
 */
return new class extends Migration
{
    public function up(): void
    {
        $s = Schema::connection('tenant');

        if (!$s->hasTable('catalog_distribution_targets')) {
            $s->create('catalog_distribution_targets', function (Blueprint $table) {
                $table->id();
                $table->string('name', 120);
                $table->string('url', 255);                 // https://kalu.devaemy.com
                $table->text('token');                       // generado en el hijo
                $table->string('ip_override', 100)->nullable(); // opcional: IP si el DNS aún no apunta
                $table->boolean('is_active')->default(true);
                $table->boolean('send_stock')->default(true);
                $table->boolean('send_price')->default(true);
                $table->boolean('only_store_items')->default(false); // solo productos con apply_store
                $table->timestamp('last_sent_at')->nullable();
                $table->timestamp('last_ok_at')->nullable();
                $table->text('last_error')->nullable();
                $table->unsignedInteger('sent_count')->default(0);
                $table->timestamps();
            });
        }

        if (!$s->hasTable('catalog_distribution_logs')) {
            $s->create('catalog_distribution_logs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('target_id');
                $table->unsignedBigInteger('item_id');
                $table->string('status', 20)->default('pending'); // pending | sent | error
                $table->string('action', 20)->nullable();         // upsert | delete
                $table->unsignedSmallInteger('http_status')->nullable();
                $table->text('message')->nullable();
                $table->unsignedInteger('attempts')->default(0);
                $table->timestamp('sent_at')->nullable();
                $table->timestamps();
                $table->unique(['target_id', 'item_id']);
                $table->index(['target_id', 'status']);
            });
        }
    }

    public function down(): void
    {
        $s = Schema::connection('tenant');
        $s->dropIfExists('catalog_distribution_logs');
        $s->dropIfExists('catalog_distribution_targets');
    }
};
