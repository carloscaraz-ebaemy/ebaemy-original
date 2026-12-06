<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Videos de producto de las tiendas EXTERNAS (PRO 9 / devaemy.com), 2026-12-05.
 *
 * Esas tiendas no tienen Client: viven en `marketplace_external_sellers` y
 * todo el marketplace las agrupa por `hostname_id`. Para que también puedan
 * mandar el enlace de un video (TikTok/YouTube/Instagram) con su producto:
 *  - `promo_videos.client_id` pasa a NULL para ellas;
 *  - la clave «un video por producto» pasa a (hostname_id, remote_item_id),
 *    que vale para las dos clases de tienda (un Client = un hostname).
 *
 * Idempotente.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('promo_videos')) {
            return;
        }

        $nullable = DB::selectOne(
            "SELECT IS_NULLABLE AS n FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'promo_videos' AND COLUMN_NAME = 'client_id'"
        );
        if ($nullable && $nullable->n === 'NO') {
            DB::statement('ALTER TABLE promo_videos MODIFY client_id INT UNSIGNED NULL');
        }

        $idx = DB::selectOne(
            "SELECT COUNT(*) AS n FROM information_schema.STATISTICS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'promo_videos' AND INDEX_NAME = 'promo_videos_un_video_por_tienda_item'"
        );
        if (!$idx || (int) $idx->n === 0) {
            DB::statement('ALTER TABLE promo_videos ADD UNIQUE promo_videos_un_video_por_tienda_item (hostname_id, remote_item_id)');
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('promo_videos')) {
            return;
        }
        $idx = DB::selectOne(
            "SELECT COUNT(*) AS n FROM information_schema.STATISTICS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'promo_videos' AND INDEX_NAME = 'promo_videos_un_video_por_tienda_item'"
        );
        if ($idx && (int) $idx->n > 0) {
            DB::statement('ALTER TABLE promo_videos DROP INDEX promo_videos_un_video_por_tienda_item');
        }
        // client_id vuelve a NOT NULL solo si no hay filas de tiendas externas.
        if (DB::table('promo_videos')->whereNull('client_id')->doesntExist()) {
            DB::statement('ALTER TABLE promo_videos MODIFY client_id INT UNSIGNED NOT NULL');
        }
    }
};
