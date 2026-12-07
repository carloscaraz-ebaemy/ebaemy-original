<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Código de prueba de la Events API de TikTok (test_event_code).
 * Es distinto del de Meta: cada plataforma da el suyo en su pantalla de
 * «Probar eventos». Con él puesto los eventos del servidor salen en esa
 * pantalla y no cuentan como conversiones.
 */
return new class extends Migration
{
    protected $connection = 'system';

    public function up()
    {
        if (!Schema::connection('system')->hasColumn('configurations', 'marketplace_tiktok_test_code')) {
            Schema::connection('system')->table('configurations', function (Blueprint $table) {
                $table->string('marketplace_tiktok_test_code', 80)->nullable();
            });
        }
    }

    public function down()
    {
        if (Schema::connection('system')->hasColumn('configurations', 'marketplace_tiktok_test_code')) {
            Schema::connection('system')->table('configurations', function (Blueprint $table) {
                $table->dropColumn('marketplace_tiktok_test_code');
            });
        }
    }
};
