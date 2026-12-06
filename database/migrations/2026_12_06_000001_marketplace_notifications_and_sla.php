<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 1 de la auditoría del marketplace (2026-12-06): que el pedido se atienda.
 *
 * - marketplace_notifications: cada aviso que la plataforma intenta mandar
 *   (tienda, comprador o SuperAdmin; WhatsApp o correo) con su resultado.
 *   Hasta hoy la única forma de saber si un aviso salió era leer el log, y
 *   la respuesta era que en toda la historia llegó UN correo.
 * - tenant_marketplace_orders: el token del enlace «Confirmar / No tengo
 *   stock» que va en el WhatsApp a la tienda, el estado real del pedido en
 *   la tienda (status_order_id espejo) con su guía, y las marcas del SLA:
 *   aviso al SuperAdmin (24 h), aviso al comprador (72 h) y vencimiento
 *   (7 días sin atender → se anula y el stock vuelve).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('marketplace_notifications')) {
            Schema::create('marketplace_notifications', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('marketplace_order_id')->nullable()->index();
                $table->unsignedBigInteger('tenant_marketplace_order_id')->nullable()->index();
                $table->string('audience', 12)->comment('store | buyer | admin');
                $table->string('kind', 40)->comment('new_order, confirmation, reminder, sla_admin, sla_buyer, expired, status, ...');
                $table->string('channel', 12)->comment('whatsapp | email');
                $table->string('recipient', 190)->nullable();
                $table->string('status', 12)->default('pending')->comment('pending | sent | failed | skipped');
                $table->string('error', 500)->nullable();
                $table->timestamp('sent_at')->nullable();
                $table->timestamps();
                $table->index(['kind', 'status']);
            });
        }

        Schema::table('tenant_marketplace_orders', function (Blueprint $table) {
            if (!Schema::hasColumn('tenant_marketplace_orders', 'confirm_token')) {
                $table->string('confirm_token', 64)->nullable()->after('reminder_count');
            }
            if (!Schema::hasColumn('tenant_marketplace_orders', 'tenant_status')) {
                $table->unsignedTinyInteger('tenant_status')->nullable()->after('confirm_token')
                      ->comment('status_order_id del pedido en la tienda: 1 pendiente, 2 confirmado, 3 preparando, 4 enviado, 5 anulado, 6 entregado');
                $table->timestamp('tenant_status_at')->nullable()->after('tenant_status');
            }
            if (!Schema::hasColumn('tenant_marketplace_orders', 'tracking_code')) {
                $table->string('tracking_code', 60)->nullable()->after('tenant_status_at');
                $table->string('tracking_url', 255)->nullable()->after('tracking_code');
            }
            if (!Schema::hasColumn('tenant_marketplace_orders', 'store_confirmed_at')) {
                $table->timestamp('store_confirmed_at')->nullable()->after('tracking_url');
                $table->timestamp('admin_alerted_at')->nullable()->after('store_confirmed_at');
                $table->timestamp('buyer_alerted_at')->nullable()->after('admin_alerted_at');
                $table->timestamp('expired_at')->nullable()->after('buyer_alerted_at');
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketplace_notifications');
        Schema::table('tenant_marketplace_orders', function (Blueprint $table) {
            foreach (['confirm_token', 'tenant_status', 'tenant_status_at', 'tracking_code', 'tracking_url',
                      'store_confirmed_at', 'admin_alerted_at', 'buyer_alerted_at', 'expired_at'] as $col) {
                if (Schema::hasColumn('tenant_marketplace_orders', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
