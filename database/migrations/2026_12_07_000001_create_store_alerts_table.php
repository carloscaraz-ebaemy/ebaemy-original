<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Avisos a tiendas (system DB, 2026-12-07): un registro por problema abierto
 * de cada tienda. Sirve para no repetir el mismo aviso cada día (solo se
 * vuelve a avisar si empeora) y para que el SuperAdmin vea qué se avisó a
 * quién y si la tienda lo resolvió.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('store_alerts')) {
            return;
        }
        Schema::create('store_alerts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('hostname_id');
            $table->string('fqdn', 190);
            $table->string('code', 40);
            $table->string('level', 10)->comment('warn|bad');
            $table->string('text', 500);
            $table->unsignedInteger('metric')->default(1)->comment('si sube = empeoró');
            $table->boolean('notify')->default(false)->comment('se le avisa a la tienda');
            $table->boolean('urgent')->default(false);
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->timestamp('resolved_at')->nullable();
            $table->unsignedInteger('notified_metric')->nullable();
            $table->string('notified_level', 10)->nullable();
            $table->timestamp('last_notified_at')->nullable();
            $table->unsignedInteger('notified_count')->default(0);
            $table->string('last_result', 30)->nullable()->comment('sent|failed|sin_contacto');
            $table->timestamps();

            $table->index(['hostname_id', 'code', 'resolved_at']);
            $table->index('resolved_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_alerts');
    }
};
