<?php

namespace App\Services;

use App\Models\BackgroundRemovalSetting;
use App\Models\MediaItem;
use App\Models\WatermarkSetting;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * One place that stores an image, writes its library row, and optionally
 * stamps the watermark.
 *
 * Both the library screen and the picker's "Upload new" call this, so a file
 * uploaded from either screen is stored, indexed and watermarked identically.
 * Phase 2 of the spec (a second metadata mirror) is deliberately
 * NOT implemented: this class must work with no extra index, and the shop
 * must never depend on one.
 */
class MediaStoreService
{
    public const UPLOAD_ROOT = 'uploads/media';

    private const EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg'];

    /**
     * Tables and columns that can point at a stored image. Guarded by
     * Schema::hasTable/hasColumn so a project that has not run every
     * migration yet still opens the library.
     */
    public const USAGE_COLUMNS = [
        'productimages' => ['image'],
        'product_variants' => ['image'],
        'brands' => ['image'],
        'banners' => ['image'],
        'promo_banners' => ['image'],
        'campaigns' => ['image_one', 'image_two', 'image_three'],
        'landing_pages' => ['image_url'],
        'homepage_collections' => ['banner_image'],
        'categories' => ['image'],
        'subcategories' => ['image'],
        'flash_sales' => ['banner_image'],
        'general_settings' => ['white_logo', 'dark_logo', 'favicon', 'footer_payment_image', 'frontend_empty_image'],
    ];

    public function __construct(
        private WatermarkService $watermark,
        private BackgroundRemovalService $remover
    ) {}

    /**
     * Human attribute text from a file name. Every image the shop stores keeps
     * the same four attachment values the media details panel edits, so a
     * freshly uploaded row is never blank: "Red-Shoe_2.png" -> "Red Shoe 2".
     */
    public static function titleFromFileName(string $name): string
    {
        $name = pathinfo($name, PATHINFO_FILENAME);
        $name = preg_replace('/^\d{9,}-/', '', $name) ?? $name;
        $name = preg_replace('/[_\-\s]+/', ' ', $name) ?? $name;
        $name = trim($name);

        return $name !== '' ? Str::title(Str::limit($name, 200, '')) : 'Image';
    }

    public function store(UploadedFile $file, array $options = []): MediaItem
    {
        $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'jpg');

        if (! in_array($extension, self::EXTENSIONS, true)) {
            $extension = 'jpg';
        }

        $base = Str::slug(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME));
        $base = $base !== '' ? Str::limit($base, 70, '') : 'image';

        $folder = self::UPLOAD_ROOT . '/' . now()->format('Y/m');
        $absoluteFolder = public_path($folder);
        File::ensureDirectoryExists($absoluteFolder, 0755, true);

        $fileName = $base . '-' . Str::lower(Str::random(10)) . '.' . $extension;
        $file->move($absoluteFolder, $fileName);

        $relativePath = $folder . '/' . $fileName;
        $absolutePath = public_path($relativePath);

        $bgRemoved = false;
        $bgPercent = null;
        $bgRoute = null;
        $bgOriginal = null;

        // Background removal runs before the watermark, so the watermark lands
        // on the cleaned image. A weak result never replaces the upload.
        if (! empty($options['remove_bg'])) {
            $bgSettings = BackgroundRemovalSetting::current();

            if ($bgSettings->isActive()) {
                $bgRelative = $folder . '/' . $base . '-bg-' . Str::lower(Str::random(8)) . '.png';
                $result = $this->remover->process($absolutePath, public_path($bgRelative), $bgSettings);

                if ($result !== null) {
                    if ($bgSettings->keep_original) {
                        $backupRelative = 'uploads/originals/' . now()->format('Y/m') . '/' . $fileName;
                        File::ensureDirectoryExists(dirname(public_path($backupRelative)), 0755, true);

                        if (File::copy($absolutePath, public_path($backupRelative))) {
                            $bgOriginal = $backupRelative;
                        }
                    }

                    // Never swap the file when the authentic backup failed.
                    if ($bgSettings->keep_original && $bgOriginal === null) {
                        Log::warning('bg-remove: backup failed, keeping the uploaded original', ['path' => $relativePath]);
                    } else {
                        File::delete($absolutePath);

                        $relativePath = $bgRelative;
                        $absolutePath = public_path($bgRelative);
                        $extension = 'png';
                        $bgRemoved = true;
                        $bgPercent = $result['percent'];
                        $bgRoute = $result['route'];
                    }
                } else {
                    Log::info('bg-remove: upload kept the authentic original', ['path' => $relativePath]);
                }
            }
        }

        $watermarked = false;
        $watermarkOriginal = null;

        if (! empty($options['watermark'])) {
            $settings = WatermarkSetting::current();

            if ($settings->isEnabled() && $settings->coversExtension($extension)) {
                $backup = $this->watermark->apply($absolutePath, $settings);

                if ($backup !== null) {
                    $watermarked = true;
                    $watermarkOriginal = $backup !== '' ? $backup : null;
                }
            }
        }

        $hash = @hash_file('sha256', $absolutePath) ?: '';
        [$width, $height] = $this->dimensions($absolutePath);

        $mime = $bgRemoved
            ? 'image/png'
            : ($file->getClientMimeType() ?: (@mime_content_type($absolutePath) ?: null));

        $title = self::titleFromFileName($file->getClientOriginalName());

        return MediaItem::create([
            'path' => $relativePath,
            'original_name' => $file->getClientOriginalName(),
            'title' => $title,
            'alt_text' => $title,
            'caption' => $title,
            'description' => $title,
            'category_id' => ! empty($options['category_id']) ? (int) $options['category_id'] : null,
            'mime' => $mime,
            'size' => @filesize($absolutePath) ?: 0,
            'width' => $width,
            'height' => $height,
            'hash' => $hash,
            'watermarked' => $watermarked,
            'bg_removed' => $bgRemoved,
            'bg_removed_percent' => $bgPercent,
            'bg_route' => $bgRoute,
            'original_path' => $bgOriginal ?: $watermarkOriginal,
            'uploaded_by' => auth()->id(),
        ]);
    }

    /**
     * Every place a media row is referenced.
     *
     * @return array<int, array{label:string, count:int}>
     */
    public static function usages(MediaItem $item): array
    {
        $paths = array_filter([
            $item->path,
            'public/' . $item->path,
            basename($item->path),
        ]);

        $result = [];

        foreach (self::USAGE_COLUMNS as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            foreach ($columns as $column) {
                if (! Schema::hasColumn($table, $column)) {
                    continue;
                }

                try {
                    $count = DB::table($table)->whereIn($column, $paths)->count();
                } catch (\Throwable $e) {
                    continue;
                }

                if ($count > 0) {
                    $result[] = ['label' => $table . '.' . $column, 'count' => $count];
                }
            }
        }

        return $result;
    }

    /**
     * Delete the row and its files. Returns the usage list so the caller can
     * warn instead of deleting something a product still shows.
     *
     * @return array{deleted:bool, usages:array<int,array{label:string,count:int}>}
     */
    public function destroy(MediaItem $item, bool $force = false): array
    {
        $usages = self::usages($item);

        if ($usages !== [] && ! $force) {
            return ['deleted' => false, 'usages' => $usages];
        }

        File::delete(public_path($item->path));

        if ($item->original_path) {
            File::delete(public_path($item->original_path));
        }

        $item->delete();

        return ['deleted' => true, 'usages' => $usages];
    }

    /**
     * Register a file that already exists on disk (an older upload still
     * referenced by a product, brand, banner...). The path is normalised to
     * the same relative shape new uploads use, and an already-indexed path is
     * returned unchanged instead of duplicated.
     */
    public static function import(string $rawPath, ?string $source = null): ?MediaItem
    {
        $path = trim(str_replace('\\', '/', $rawPath));

        $path = preg_replace('#^https?://[^/]+/#i', '', $path) ?? $path;
        $path = preg_replace('#^public/#', '', ltrim($path, '/')) ?? $path;

        if ($path === '' || str_starts_with($path, 'http')) {
            return null;
        }

        $absolute = public_path($path);

        if (! is_file($absolute)) {
            return null;
        }

        $existing = MediaItem::query()->where('path', $path)->first();

        if ($existing !== null) {
            return $existing;
        }

        $info = @getimagesize($absolute);
        $title = self::titleFromFileName(basename($path));

        return MediaItem::create([
            'path' => $path,
            'original_name' => basename($path),
            'title' => $title,
            'alt_text' => $title,
            'caption' => $title,
            'description' => $title,
            'mime' => @mime_content_type($absolute) ?: ($info['mime'] ?? null),
            'size' => @filesize($absolute) ?: 0,
            'width' => $info ? (int) $info[0] : null,
            'height' => $info ? (int) $info[1] : null,
            'hash' => @hash_file('sha256', $absolute) ?: null,
            'watermarked' => false,
            'source' => $source,
        ]);
    }

    /**
     * Columns an admin form can store an image path in. Kept here so the
     * library sync never guesses a column name twice.
     */
    public const IMAGE_COLUMNS = [
        'image',
        'image_url',
        'image_one',
        'image_two',
        'image_three',
        'banner_image',
        'white_logo',
        'dark_logo',
        'favicon',
        'footer_payment_image',
        'frontend_empty_image',
        'thumbnail',
        'thumb',
        'cover_image',
    ];

    /**
     * Index every image a saved form row points at.
     *
     * Forms such as Category, Brand and LandingPage resize and save a file
     * themselves; without this call the library never learns about the image
     * and its title/alt/caption/description stay empty. import() is idempotent
     * and returns the existing row for an already-indexed path.
     *
     * @return array<int, MediaItem>
     */
    public static function importModelImages(Model $model, ?string $source = null): array
    {
        $imported = [];

        foreach (self::IMAGE_COLUMNS as $column) {
            $value = $model->getAttribute($column);

            if (! is_string($value) || trim($value) === '') {
                continue;
            }

            $item = static::import($value, $source ?: class_basename($model) . '.' . $column);

            if ($item !== null) {
                $imported[] = $item;
            }
        }

        return $imported;
    }

    /** Resolve one picker id to its stored path, or null. */
    public static function pathForId($id): ?string    {        $id = is_numeric($id) ? (int) $id : 0;

        if ($id <= 0) {
            return null;
        }

        return MediaItem::query()->whereKey($id)->value('path');
    }

    /**
     * Normalise the picker's hidden input. A single picker posts "12"; a
     * multiple picker posts "12,15,19". Arrays are accepted too so older
     * callers and tests keep working.
     *
     * @return array<int, int>
     */
    public static function ids($ids): array
    {
        if (is_string($ids)) {
            $ids = explode(',', $ids);
        }

        if (! is_array($ids)) {
            return [];
        }

        $ids = array_values(array_unique(array_filter(array_map(
            static fn ($id) => is_numeric($id) ? (int) $id : 0,
            $ids
        ))));

        return $ids;
    }

    /**
     * Resolve a comma-separated id list (the picker's hidden input) to paths.
     *
     * @return array<int, string>
     */
    public static function pathsForIds($ids): array
    {
        $ids = self::ids($ids);

        if ($ids === []) {
            return [];
        }

        return MediaItem::query()
            ->whereIn('id', $ids)
            ->orderByRaw('FIELD(id, ' . implode(',', $ids) . ')')
            ->pluck('path')
            ->all();
    }

    /** @return array{0:?int,1:?int} */
    private function dimensions(string $absolutePath): array
    {
        $info = @getimagesize($absolutePath);

        if (! $info) {
            return [null, null];
        }

        return [(int) $info[0], (int) $info[1]];
    }
}
