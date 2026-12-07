<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Avisos al SuperAdmin por WhatsApp (/admin/whatsapp):
 *  - marketplace_admin_phone: número que RECIBE los avisos (el que envía es
 *    el WhatsApp de la plataforma conectado por QR).
 *  - marketplace_admin_order_alerts: avisar cada pedido nuevo del marketplace,
 *    uno por tienda («la tienda X tiene este pedido»).
 */
return new class extends Migration
{
    protected $connection = 'system';

    public function up()
    {
        Schema::connection('system')->table('configurations', function (Blueprint $table) {
            if (!Schema::connection('system')->hasColumn('configurations', 'marketplace_admin_phone')) {
                $table->string('marketplace_admin_phone', 20)->nullable();
            }
            if (!Schema::connection('system')->hasColumn('configurations', 'marketplace_admin_order_alerts')) {
                $table->boolean('marketplace_admin_order_alerts')->default(true);
            }
        });
    }

    public function down()
    {
        Schema::connection('system')->table('configurations', function (Blueprint $table) {
            foreach (['marketplace_admin_phone', 'marketplace_admin_order_alerts'] as $c) {
                if (Schema::connection('system')->hasColumn('configurations', $c)) {
                    $table->dropColumn($c);
                }
            }
        });
    }
};
