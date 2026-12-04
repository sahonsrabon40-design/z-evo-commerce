<?php

namespace App\Console\Commands;

use App\Models\MediaItem;
use App\Services\MediaStoreService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Index every image an existing table already points at into the media
 * library, without moving or copying a single file.
 *
 * The shop keeps reading its own columns; the library simply gains a row for
 * the same path so the admin can browse, reuse and delete those images.
 */
class ImportMediaToLibrary extends Command
{
    protected $signature = 'media:import {--dry-run : Report the counts without writing rows}';

    protected $description = 'Add images referenced by other tables (products, brands, banners, campaigns, collections) to the media library';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $paths = [];

        foreach (MediaStoreService::USAGE_COLUMNS as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            foreach ($columns as $column) {
                if (! Schema::hasColumn($table, $column)) {
                    continue;
                }

                try {
                    $values = DB::table($table)
                        ->whereNotNull($column)
                        ->where($column, '!=', '')
                        ->distinct()
                        ->pluck($column);
                } catch (\Throwable $e) {
                    continue;
                }

                foreach ($values as $value) {
                    if (is_string($value) && trim($value) !== '') {
                        $paths[trim($value)] = $table . '.' . $column;
                    }
                }
            }
        }

        $imported = 0;
        $existing = 0;
        $missing = 0;

        foreach ($paths as $raw => $source) {
            $path = $this->normalise($raw);

            if ($path === '' || ! is_file(public_path($path))) {
                $missing++;
                continue;
            }

            if (MediaItem::query()->where('path', $path)->exists()) {
                $existing++;
                continue;
            }

            if (! $dry) {
                MediaStoreService::import($raw, $source);
            }

            $imported++;
        }

        $verb = $dry ? 'would import' : 'imported';

        $this->info(sprintf(
            '%s %d images from %d referenced paths (%d already in library, %d missing on disk)',
            $verb,
            $imported,
            count($paths),
            $existing,
            $missing
        ));

        return self::SUCCESS;
    }

    /** Same normalisation MediaStoreService::import() applies. */
    private function normalise(string $raw): string
    {
        $path = trim(str_replace('\\', '/', $raw));

        $path = preg_replace('#^https?://[^/]+/#i', '', $path) ?? $path;
        $path = preg_replace('#^public/#', '', ltrim($path, '/')) ?? $path;

        return str_starts_with($path, 'http') ? '' : $path;
    }
}
