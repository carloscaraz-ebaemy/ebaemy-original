<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Servicios externos que paga la plataforma (SuperAdmin → Servicios y costos).
 *
 * Los servicios que ebaemy sabe detectar (Claude, Shalom, Google Maps…) viven
 * en el catálogo de App\Services\System\PlatformServices; aquí solo se guarda
 * lo que el SuperAdmin anota de cada uno (costo, día de cobro, notas). Los que
 * agrega a mano (key = null, is_custom = 1) se guardan enteros.
 */
return new class extends Migration
{
    protected $connection = 'system';

    public function up()
    {
        if (Schema::connection('system')->hasTable('platform_services')) {
            return;
        }

        Schema::connection('system')->create('platform_services', function (Blueprint $table) {
            $table->id();
            $table->string('key', 60)->nullable()->unique();   // clave del catálogo; null en los manuales
            $table->boolean('is_custom')->default(false);
            $table->string('name', 120)->nullable();
            $table->string('provider', 120)->nullable();
            $table->string('category', 40)->nullable();
            $table->string('purpose', 300)->nullable();
            $table->string('billing', 20)->nullable();          // mensual | anual | por_uso | campanas | gratis | ingreso
            $table->decimal('cost_amount', 10, 2)->nullable();
            $table->char('currency', 3)->default('USD');
            $table->unsignedTinyInteger('renewal_day')->nullable();
            $table->string('billing_url', 300)->nullable();
            $table->string('notes', 500)->nullable();
            $table->timestamps();
        });
    }

    public function down()
    {
        Schema::connection('system')->dropIfExists('platform_services');
    }
};
