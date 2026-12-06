<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp del SuperAdmin con proveedor a elegir (system.configurations).
 *
 *   whatsapp_driver    qr | qr_api | evolution | meta_cloud | none (NULL = automático)
 *   whatsapp_qr_*      número de la plataforma vinculado por QR (Evolution propio,
 *                      el mismo del WhatsApp de las tiendas)
 *   whatsapp_meta_*    Meta Cloud API oficial
 *
 * Las columnas qr_api_url / qr_api_token / qr_api_instance se mantienen para
 * el gateway del Pro 8 y para un Evolution externo con instancia manual.
 */
return new class extends Migration {
    private array $cols = [
        'whatsapp_driver', 'whatsapp_qr_instance', 'whatsapp_qr_state', 'whatsapp_qr_phone',
        'whatsapp_qr_name', 'whatsapp_qr_connected_at', 'whatsapp_meta_token', 'whatsapp_meta_phone_id',
    ];

    public function up(): void
    {
        if (!Schema::hasTable('configurations')) {
            return;
        }
        Schema::table('configurations', function (Blueprint $table) {
            if (!Schema::hasColumn('configurations', 'whatsapp_driver')) {
                $table->string('whatsapp_driver', 20)->nullable();
            }
            if (!Schema::hasColumn('configurations', 'whatsapp_qr_instance')) {
                $table->string('whatsapp_qr_instance', 100)->nullable();
            }
            if (!Schema::hasColumn('configurations', 'whatsapp_qr_state')) {
                $table->string('whatsapp_qr_state', 30)->nullable();
            }
            if (!Schema::hasColumn('configurations', 'whatsapp_qr_phone')) {
                $table->string('whatsapp_qr_phone', 30)->nullable();
            }
            if (!Schema::hasColumn('configurations', 'whatsapp_qr_name')) {
                $table->string('whatsapp_qr_name', 120)->nullable();
            }
            if (!Schema::hasColumn('configurations', 'whatsapp_qr_connected_at')) {
                $table->timestamp('whatsapp_qr_connected_at')->nullable();
            }
            if (!Schema::hasColumn('configurations', 'whatsapp_meta_token')) {
                $table->text('whatsapp_meta_token')->nullable();
            }
            if (!Schema::hasColumn('configurations', 'whatsapp_meta_phone_id')) {
                $table->string('whatsapp_meta_phone_id', 60)->nullable();
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('configurations')) {
            return;
        }
        $drop = array_values(array_filter($this->cols, fn ($c) => Schema::hasColumn('configurations', $c)));
        if ($drop) {
            Schema::table('configurations', fn (Blueprint $table) => $table->dropColumn($drop));
        }
    }
};
