<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Inicio del plazo de gracia de una tienda que publica en el marketplace sin
 * política de envío confirmada (marketplace:enforce-shipping). Iba en Cache,
 * pero el prefijo de caché cambia al entrar y salir de cada tenant y la
 * marca se perdía entre corridas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            if (!Schema::hasColumn('clients', 'mp_shipping_grace_started_at')) {
                $table->timestamp('mp_shipping_grace_started_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            if (Schema::hasColumn('clients', 'mp_shipping_grace_started_at')) {
                $table->dropColumn('mp_shipping_grace_started_at');
            }
        });
    }
};
