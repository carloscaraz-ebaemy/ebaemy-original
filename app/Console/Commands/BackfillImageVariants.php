<?php

namespace App\Console\Commands;

use App\Services\Tenant\ImageProcessingService;
use Hyn\Tenancy\Environment;
use Hyn\Tenancy\Models\Website;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\ImageManagerStatic as Image;

/**
 * F6 image-pipeline: genera las versiones por canal faltantes (`_mp` 1080x1080
 * cuadrado y `_mobile` 640px) para items que ya existían antes de que esas
 * variantes formaran parte del pipeline.
 *
 * Uso:
 *   php artisan images:backfill-variants                # todos los tenants
 *   php artisan images:backfill-variants --tenant=uuid  # uno solo
 *   php artisan images:backfill-variants --dry-run      # no escribe nada
 *   php artisan images:backfill-variants --rebuild-mp   # rehace TODAS las _mp
 *
 * --rebuild-mp existe porque las `_mp` anteriores a 2026-10-13 se generaron
 * con fit(), que recortaba los bordes. Regenerarlas no cambia el nombre del
 * archivo, así que no hace falta re-sincronizar los listings.
 */
class BackfillImageVariants extends Command
{
    protected $signature = 'images:backfill-variants
                            {--tenant= : UUID de un website específico}
                            {--dry-run : No escribe archivos, solo muestra qué haría}
                            {--rebuild-mp : Regenera la _mp aunque ya exista (sin recorte)}
                            {--gallery : También _small/_medium de las fotos de galería (item_images)}
                            {--logos : Solo los logos de tienda: _small de 128 px}';

    protected $description = 'Genera variantes _mp y _mobile para items existentes (F6)';

    public function handle(): int
    {
        if ($this->option('logos')) {
            return $this->backfillLogos((bool) $this->option('dry-run'));
        }

        $dryRun    = (bool) $this->option('dry-run');
        $rebuildMp = (bool) $this->option('rebuild-mp');
        $uuid   = $this->option('tenant');

        $websites = $uuid
            ? Website::where('uuid', $uuid)->get()
            : Website::all();

        if ($websites->isEmpty()) {
            $this->error('No se encontraron tenants.');
            return self::FAILURE;
        }

        $totalProcessed = 0;
        $totalGenerated = 0;
        $totalSkipped   = 0;
        $totalFailed    = 0;

        foreach ($websites as $w) {
            $this->info("\n→ Tenant: {$w->uuid}");
            app(Environment::class)->tenant($w);

            try {
                $items = DB::connection('tenant')->table('items')
                    ->whereNotNull('image')
                    ->where('image', '!=', '')
                    ->where('image', '!=', 'imagen-no-disponible.jpg')
                    ->pluck('image', 'id');
            } catch (\Throwable $e) {
                $this->warn("  ⚠ No se pudo listar items: " . $e->getMessage());
                continue;
            }

            $disk = ImageProcessingService::disk();
            $baseDir = ImageProcessingService::BASE_DIR;

            $variants = ['marketplace' => '_mp', 'mobile' => '_mobile', 'detail' => '_detail', 'card' => '_card'];

            // Fotos de galería: la ficha pinta su miniatura de 56-72 px y, sin
            // _small, bajaba el original (~450 KB cada una). 2026-12-05.
            if ($this->option('gallery')) {
                try {
                    $gallery = DB::connection('tenant')->table('item_images')
                        ->whereNotNull('image')->where('image', '!=', '')
                        ->pluck('image', 'id');
                } catch (\Throwable $e) {
                    $gallery = collect();
                }
                foreach ($gallery as $gid => $gfile) {
                    if (!Storage::disk($disk)->exists($baseDir . '/' . $gfile)) continue;
                    $missing = [];
                    foreach (['small' => '_small', 'medium' => '_medium'] as $k => $suf) {
                        $vf = $this->injectSuffix($gfile, $suf);
                        if (!Storage::disk($disk)->exists($baseDir . '/' . $vf)) $missing[$k] = $vf;
                    }
                    if (!$missing) continue;
                    if ($dryRun) { $this->line("  [dry] galería {$gid}: " . implode(', ', array_keys($missing))); $totalGenerated += count($missing); continue; }
                    try {
                        $this->generateMissing($disk, $baseDir, $gfile, $missing);
                        $this->line("  ✓ galería {$gid}: " . count($missing) . ' variantes');
                        $totalGenerated += count($missing);
                    } catch (\Throwable $e) {
                        $this->warn("  ✗ galería {$gid}: " . $e->getMessage());
                        $totalFailed++;
                    }
                }
            }

            foreach ($items as $itemId => $filename) {
                $totalProcessed++;

                $mainPath = $baseDir . '/' . $filename;
                if (!Storage::disk($disk)->exists($mainPath)) {
                    $totalSkipped++;
                    continue;
                }

                $missingVariants = [];
                foreach ($variants as $variantKey => $suffix) {
                    $variantFile = $this->injectSuffix($filename, $suffix);
                    $rebuild = $rebuildMp && $variantKey === 'marketplace';
                    if ($rebuild || !Storage::disk($disk)->exists($baseDir . '/' . $variantFile)) {
                        $missingVariants[$variantKey] = $variantFile;
                    }
                }

                if (empty($missingVariants)) {
                    $totalSkipped++;
                    continue;
                }

                if ($dryRun) {
                    $this->line("  [dry] item {$itemId} faltan: " . implode(', ', array_keys($missingVariants)));
                    $totalGenerated += count($missingVariants);
                    continue;
                }

                try {
                    $this->generateMissing($disk, $baseDir, $filename, $missingVariants);
                    $this->line("  ✓ item {$itemId}: " . count($missingVariants) . ' variantes');
                    $totalGenerated += count($missingVariants);
                } catch (\Throwable $e) {
                    $this->warn("  ✗ item {$itemId}: " . $e->getMessage());
                    $totalFailed++;
                }
            }
        }

        $this->info("\n──────────────");
        $this->info("Items procesados : {$totalProcessed}");
        $this->info("Variantes nuevas : {$totalGenerated}" . ($dryRun ? ' (dry-run)' : ''));
        $this->info("Items skip       : {$totalSkipped} (archivos faltantes o ya con variantes)");
        $this->info("Fallos           : {$totalFailed}");

        return self::SUCCESS;
    }

    private function generateMissing(string $disk, string $baseDir, string $filename, array $missing): void
    {
        $sizes = ImageProcessingService::SIZES;

        // Descargar el archivo principal una sola vez (puede ser disco local o cloud)
        $mainBytes = Storage::disk($disk)->get($baseDir . '/' . $filename);
        $temp = tempnam(sys_get_temp_dir(), 'bf_');
        file_put_contents($temp, $mainBytes);

        try {
            foreach ($missing as $variantKey => $targetFilename) {
                $config = $sizes[$variantKey];
                $img = Image::make($temp);
                try { $img->orientate(); } catch (\Throwable $_) { /* sin EXIF */ }

                if (!empty($config['fit_square'])) {
                    ImageProcessingService::fitSquare($img, $config['width']);
                } else {
                    $img->resize($config['width'], $config['height'], function ($c) {
                        $c->aspectRatio();
                        $c->upsize();
                    });
                }

                $format  = pathinfo($targetFilename, PATHINFO_EXTENSION) ?: 'webp';
                $encoded = $img->encode($format, $config['quality']);
                $written = Storage::disk($disk)->put($baseDir . '/' . $targetFilename, (string) $encoded);
                $img->destroy();
                // put() devuelve false SIN excepción si no puede escribir: las
                // _mp son de www-data 0644 y la CLI corre como ebaemy. Sin esto
                // el comando reportaba «0 fallos» habiendo escrito nada.
                if (!$written) {
                    throw new \RuntimeException("sin permiso de escritura en {$targetFilename} (¿correr con sudo -u www-data?)");
                }
            }
        } finally {
            @unlink($temp);
        }
    }

    /** Logos de tienda: `logo_x_small.ext` de 128 px (ImageVariantUrl::smallLogo). */
    private function backfillLogos(bool $dryRun): int
    {
        $disk = ImageProcessingService::disk();
        $made = 0; $failed = 0;
        foreach (Storage::disk($disk)->files('uploads/logos') as $path) {
            $file = basename($path);
            $ext  = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            if (!in_array($ext, ['png', 'jpg', 'jpeg', 'webp'], true)) continue;
            if (str_ends_with(pathinfo($file, PATHINFO_FILENAME), '_small')) continue;
            $target = 'uploads/logos/' . $this->injectSuffix($file, '_small');
            if (Storage::disk($disk)->exists($target)) continue;
            if ($dryRun) { $this->line("  [dry] {$file}"); $made++; continue; }
            try {
                $img = Image::make(Storage::disk($disk)->get($path));
                $img->resize(128, 128, function ($c) { $c->aspectRatio(); $c->upsize(); });
                $ok = Storage::disk($disk)->put($target, (string) $img->encode($ext === 'jpg' ? 'jpeg' : $ext, 85));
                $img->destroy();
                if (!$ok) throw new \RuntimeException('sin permiso de escritura');
                $this->line("  ✓ {$file}");
                $made++;
            } catch (\Throwable $e) {
                $this->warn("  ✗ {$file}: " . $e->getMessage());
                $failed++;
            }
        }
        $this->info("Logos reducidos: {$made}" . ($dryRun ? ' (dry-run)' : '') . " · fallos: {$failed}");
        return self::SUCCESS;
    }

    private function injectSuffix(string $filename, string $suffix): string
    {
        $ext  = pathinfo($filename, PATHINFO_EXTENSION);
        $base = pathinfo($filename, PATHINFO_FILENAME);
        return $ext ? "{$base}{$suffix}.{$ext}" : "{$base}{$suffix}";
    }
}
