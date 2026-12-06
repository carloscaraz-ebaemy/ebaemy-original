<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Postventa centralizada del marketplace (2026-12-06): el comprador reporta
 * un problema con su pedido MP desde ebaemy.com (devolución en 7 días,
 * reclamo, otro) sin buscar la tienda; queda registrado aquí, se avisa a la
 * tienda y al SuperAdmin, y la tienda responde por su canal.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('marketplace_claims')) {
            return;
        }
        Schema::create('marketplace_claims', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('marketplace_order_id')->index();
            $table->unsignedBigInteger('tenant_marketplace_order_id')->nullable()->index();
            $table->unsignedInteger('hostname_id')->nullable()->index();
            $table->string('type', 20)->comment('return | claim | other');
            $table->text('description');
            $table->string('contact_phone', 30)->nullable();
            $table->string('contact_email', 190)->nullable();
            $table->string('status', 20)->default('open')->comment('open | answered | closed');
            $table->text('admin_notes')->nullable();
            $table->timestamp('answered_at')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketplace_claims');
    }
};
