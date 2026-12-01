<?php

namespace App\Services\Tenant;

use App\Models\Tenant\CatalogDistributionLog;
use App\Models\Tenant\CatalogDistributionTarget;
use App\Models\Tenant\Item;
use Hyn\Tenancy\Environment;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * Arma el paquete de un producto y lo envía a una tienda «hija» (PRO 9).
 *
 * Contrato del receptor (PRO 9, CatalogFeedReceiver):
 *   POST {url}/api/catalog-feed/ping
 *   POST {url}/api/catalog-feed/items         { source, item, images, options, variants }
 *   POST {url}/api/catalog-feed/items/delete  { source }
 *   Cabecera: X-Catalog-Token: <token>
 *
 * El código interno (internal_id) viaja intacto: en el hijo es el SKU con el
 * que se publica en Saga.
 */
class CatalogDistributionService
{
    const TIMEOUT = 40;

    // ───────────────────────────── envío ─────────────────────────────

    public function ping(CatalogDistributionTarget $target): array
    {
        try {
            $r = $this->request($target)->timeout(12)->post($target->baseUrl() . '/api/catalog-feed/ping', ['source' => $this->source()]);
            $j = $r->json() ?: [];
            return ['ok' => $r->successful() && !empty($j['ok']), 'status' => $r->status(), 'message' => $j['message'] ?? ($r->successful() ? 'Conexión correcta' : 'HTTP ' . $r->status()), 'data' => $j];
        } catch (\Throwable $e) {
            return ['ok' => false, 'status' => 0, 'message' => $e->getMessage()];
        }
    }

    /** Envía (crea/actualiza) un producto. Devuelve el log actualizado. */
    public function sendItem(CatalogDistributionTarget $target, Item $item): CatalogDistributionLog
    {
        $log = CatalogDistributionLog::firstOrNew(['target_id' => $target->id, 'item_id' => $item->id]);
        $log->action = 'upsert';
        $log->attempts = (int) $log->attempts + 1;

        try {
            $payload = $this->payloadFor($item, $target);
            $r = $this->request($target)->post($target->baseUrl() . '/api/catalog-feed/items', $payload);
            $this->record($target, $log, $r);
        } catch (\Throwable $e) {
            $this->recordError($target, $log, $e->getMessage());
        }
        return $log;
    }

    /** Avisa al hijo que el producto se eliminó (el hijo lo desactiva, no lo borra). */
    public function sendDelete(CatalogDistributionTarget $target, int $itemId): CatalogDistributionLog
    {
        $log = CatalogDistributionLog::firstOrNew(['target_id' => $target->id, 'item_id' => $itemId]);
        $log->action = 'delete';
        $log->attempts = (int) $log->attempts + 1;
        try {
            $r = $this->request($target)->post($target->baseUrl() . '/api/catalog-feed/items/delete', ['source' => $this->source($itemId)]);
            $this->record($target, $log, $r);
        } catch (\Throwable $e) {
            $this->recordError($target, $log, $e->getMessage());
        }
        return $log;
    }

    protected function request(CatalogDistributionTarget $target)
    {
        $req = Http::timeout(self::TIMEOUT)->acceptJson()->withHeaders(['X-Catalog-Token' => (string) $target->token]);
        // DNS aún no apunta al servidor del hijo → se conecta a la IP pero con el Host correcto.
        if ($target->ip_override) {
            $parts = parse_url($target->baseUrl());
            $host = $parts['host'] ?? '';
            $port = (int) ($parts['port'] ?? ((($parts['scheme'] ?? 'https') === 'https') ? 443 : 80));
            $req = $req->withOptions([
                'curl' => [CURLOPT_RESOLVE => array_values(array_unique([
                    "{$host}:{$port}:{$target->ip_override}", "{$host}:443:{$target->ip_override}", "{$host}:80:{$target->ip_override}",
                ]))],
            ]);
        }
        return $req;
    }

    protected function record(CatalogDistributionTarget $target, CatalogDistributionLog $log, Response $r): void
    {
        $j = $r->json() ?: [];
        $log->http_status = $r->status();
        if ($r->successful() && !empty($j['ok'])) {
            $log->status = 'sent';
            $log->message = ($j['action'] ?? 'ok') . (isset($j['item_id']) ? " · #{$j['item_id']}" : '');
            $log->sent_at = now();
            $log->save();
            $target->forceFill(['last_sent_at' => now(), 'last_ok_at' => now(), 'last_error' => null, 'sent_count' => $target->sent_count + 1])->save();
            return;
        }
        $msg = $j['message'] ?? ('HTTP ' . $r->status() . ' ' . mb_substr(strip_tags((string) $r->body()), 0, 300));
        $this->recordError($target, $log, $msg);
        if (in_array($r->status(), [401, 404, 422], true)) {
            // error de configuración o de datos: no tiene sentido reintentar a ciegas
            throw new \RuntimeException($msg, $r->status());
        }
        throw new \RuntimeException($msg);
    }

    protected function recordError(CatalogDistributionTarget $target, CatalogDistributionLog $log, string $msg): void
    {
        $log->status = 'error';
        $log->message = mb_substr($msg, 0, 1000);
        $log->save();
        $target->forceFill(['last_sent_at' => now(), 'last_error' => mb_substr($msg, 0, 1000)])->save();
    }

    // ───────────────────────────── paquete ─────────────────────────────

    /** Stock que se envía a la hija: el real menos la reserva de seguridad, nunca negativo. */
    protected function stockToSend(float $stock, ?CatalogDistributionTarget $target): float
    {
        $reserve = $target ? (float) ($target->stock_reserve ?? 0) : 0.0;
        return max(0.0, round($stock - $reserve, 4));
    }

    public function source(?int $itemId = null, ?Item $item = null): array
    {
        $host = $this->hostname();
        $scheme = (str_ends_with($host, '.test') || str_contains($host, 'localhost')) ? 'http' : 'https';
        $src = ['hostname' => $host, 'callback_url' => $scheme . '://' . $host];
        if ($item) {
            $src['item_id'] = (int) $item->id;
            $src['updated_at'] = optional($item->updated_at)->toDateTimeString();
        } elseif ($itemId) {
            $src['item_id'] = $itemId;
        }
        return $src;
    }

    public function hostname(): string
    {
        try {
            $env = app(Environment::class);
            $h = $env->hostname();
            if ($h && $h->fqdn) {
                return $h->fqdn;
            }
            $w = $env->tenant();
            if ($w) {
                $first = $w->hostnames()->orderBy('id')->first();
                return $first ? $first->fqdn : $w->uuid;
            }
        } catch (\Throwable $e) {
        }
        return request()->getHost() ?: 'desconocido';
    }

    public function payloadFor(Item $item, ?CatalogDistributionTarget $target = null): array
    {
        $item->loadMissing(['category', 'brand', 'images']);
        $sendStock = !$target || $target->send_stock;
        $sendPrice = !$target || $target->send_price;

        $data = [
            'name'        => $item->name ?: $item->description,
            'description' => $item->description ?: $item->name,
            'second_name' => $item->second_name,
            'model'       => $item->model,
            'factory_code' => $item->factory_code,
            'technical_specifications' => $item->technical_specifications,
            'internal_id' => $item->internal_id,
            'item_code'   => $item->item_code,
            'barcode'     => $item->barcode,
            'item_code_gs1' => $item->item_code_gs1,
            'unit_type_id' => $item->unit_type_id ?: 'NIU',
            'currency_type_id' => $item->currency_type_id ?: 'PEN',
            'has_igv'     => (bool) $item->has_igv,
            'purchase_has_igv' => (bool) $item->purchase_has_igv,
            'sale_affectation_igv_type_id' => $item->sale_affectation_igv_type_id ?: '10',
            'purchase_affectation_igv_type_id' => $item->purchase_affectation_igv_type_id ?: '10',
            'category'    => optional($item->category)->name,
            'category_path' => $this->categoryPath($item->category),   // [Principal, Subcategoría]
            'category_meta' => $this->categoryMeta($item->category),
            'brand'       => optional($item->brand)->name,
            'active'      => (bool) $item->active,
            'apply_store' => (bool) $item->apply_store,
            'has_variants' => (bool) $item->has_variants,
            'use_parent_image_for_variants' => (bool) ($item->use_parent_image_for_variants ?? false),
            'stock_min'   => $item->stock_min !== null ? (float) $item->stock_min : null,
            'image_url'   => $this->imageUrl($item->image),
            'description_long' => $item->mp_notes ?: null,
        ];
        if ($sendPrice) {
            $data['sale_unit_price'] = (float) $item->sale_unit_price;
            $data['purchase_unit_price'] = (float) $item->purchase_unit_price;
            $data['compare_at_price'] = $item->compare_at_price !== null ? (float) $item->compare_at_price : null;
        }
        if ($sendStock) {
            $data['stock'] = $this->stockToSend((float) $item->stock, $target);
        }

        $images = [];
        foreach ($item->images as $img) {
            if (!empty($img->item_variant_id)) {
                continue;
            }
            if ($u = $this->imageUrl($img->image)) {
                $images[] = $u;
            }
        }

        $options = [];
        $variants = [];
        if ($item->has_variants) {
            foreach ($item->itemOptions()->with('values')->orderBy('position')->get() as $pos => $o) {
                $options[] = [
                    'name' => $o->name,
                    'position' => (int) ($o->position ?? $pos),
                    'values' => $o->values->map(fn ($v, $i) => ['value' => $v->value, 'color_hex' => $v->color_hex, 'position' => (int) ($v->position ?? $i)])->values()->all(),
                ];
            }
            foreach ($item->allVariants()->with(['optionValues.option'])->get() as $v) {
                $row = [
                    'source_variant_id' => (int) $v->id,
                    // Sin SKU propio, se manda uno estable (código del padre + id de la variante) para que Saga tenga el mismo código.
                    'sku'          => $v->sku ?: (($item->internal_id ?: 'ITEM-' . $item->id) . '-' . $v->id),
                    'barcode'      => $v->barcode,
                    'display_name' => $v->display_name,
                    'is_active'    => (bool) $v->is_active,
                    'is_primary'   => (bool) $v->is_primary,
                    'image_url'    => $this->imageUrl($v->image),
                    'option_values' => $v->optionValues->map(fn ($ov) => ['option' => optional($ov->option)->name, 'value' => $ov->value])->values()->all(),
                ];
                if ($sendPrice) {
                    $row['sale_unit_price'] = $v->sale_unit_price !== null ? (float) $v->sale_unit_price : null;
                    $row['purchase_unit_price'] = $v->purchase_unit_price !== null ? (float) $v->purchase_unit_price : null;
                }
                if ($sendStock) {
                    $row['stock'] = $this->stockToSend((float) $v->stock, $target);
                }
                $variants[] = $row;
            }
        }

        return [
            'source'   => $this->source(null, $item),
            'item'     => $data,
            'images'   => $images,
            'options'  => $options,
            'variants' => $variants,
        ];
    }

    /** Nombres desde la categoría principal hasta la del producto (máximo 3 niveles). */
    protected function categoryPath($category): array
    {
        $chain = [];
        $guard = 0;
        while ($category && $guard++ < 3) {
            array_unshift($chain, (string) $category->name);
            $category = (isset($category->parent_id) && $category->parent_id) ? $category->parent : null;
        }
        return $chain;
    }

    /** Orden y visibilidad de cada nivel, en el mismo orden que categoryPath(). */
    protected function categoryMeta($category): array
    {
        $chain = [];
        $guard = 0;
        while ($category && $guard++ < 3) {
            array_unshift($chain, ['sort_order' => (int) ($category->sort_order ?? 0), 'visible' => (bool) ($category->visible_ecommerce ?? true)]);
            $category = (isset($category->parent_id) && $category->parent_id) ? $category->parent : null;
        }
        return $chain;
    }

    /** URL pública absoluta de una imagen de producto, o null si no hay. */
    public function imageUrl(?string $file): ?string
    {
        $file = trim((string) $file);
        if ($file === '' || $file === 'imagen-no-disponible.jpg') {
            return null;
        }
        if (preg_match('#^https?://#i', $file)) {
            return $file;
        }
        $disk = class_exists(ImageProcessingService::class) ? ImageProcessingService::disk() : 'public';
        if ($disk !== 'public') {
            try {
                return Storage::disk($disk)->url('uploads/items/' . $file);
            } catch (\Throwable $e) {
            }
        }
        $host = $this->hostname();
        $scheme = (str_ends_with($host, '.test') || str_contains($host, 'localhost')) ? 'http' : 'https';
        return $scheme . '://' . $host . '/storage/uploads/items/' . $file;
    }
}
