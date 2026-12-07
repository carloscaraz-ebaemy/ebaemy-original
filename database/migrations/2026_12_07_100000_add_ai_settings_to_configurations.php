<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Clave de IA editable desde el SuperAdmin (/admin/marketplace/asistente).
 * Hasta ahora vivía solo en el .env (ANTHROPIC_API_KEY): cambiarla exigía
 * entrar al servidor. Si estas columnas están vacías se sigue usando el .env.
 *
 *  - anthropic_api_key: cifrada (cast 'encrypted'), nunca se muestra completa.
 *  - anthropic_model: modelo del asistente y de los borradores de descripción.
 *  - marketplace_assistant_enabled: NULL = lo que diga MARKETPLACE_ASSISTANT_ENABLED.
 */
return new class extends Migration
{
    protected $connection = 'system';

    public function up()
    {
        $s = Schema::connection('system');
        $s->table('configurations', function (Blueprint $table) use ($s) {
            if (!$s->hasColumn('configurations', 'anthropic_api_key')) {
                $table->text('anthropic_api_key')->nullable();
            }
            if (!$s->hasColumn('configurations', 'anthropic_model')) {
                $table->string('anthropic_model', 60)->nullable();
            }
            if (!$s->hasColumn('configurations', 'marketplace_assistant_enabled')) {
                $table->boolean('marketplace_assistant_enabled')->nullable();
            }
        });
    }

    public function down()
    {
        $s = Schema::connection('system');
        $s->table('configurations', function (Blueprint $table) use ($s) {
            foreach (['anthropic_api_key', 'anthropic_model', 'marketplace_assistant_enabled'] as $c) {
                if ($s->hasColumn('configurations', $c)) {
                    $table->dropColumn($c);
                }
            }
        });
    }
};
