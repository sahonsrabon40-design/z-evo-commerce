<?php

namespace App\Models;

use App\Support\MediaPath;
use Illuminate\Database\Eloquent\Model;

/**
 * One row in the admin media library.
 *
 * Mirrors a WordPress attachment: the file stays on disk, the row carries the
 * title/alt/caption/description the details panel edits, and `source` records
 * where an imported row came from (for example productimages.image).
 */
class MediaItem extends Model
{
    protected $fillable = [
        'path',
        'original_name',
        'category_id',
        'title',
        'alt_text',
        'caption',
        'description',
        'mime',
        'size',
        'width',
        'height',
        'hash',
        'watermarked',
        'bg_removed',
        'bg_removed_percent',
        'bg_route',
        'original_path',
        'uploaded_by',
        'source',
    ];

    protected $casts = [
        'size' => 'integer',
        'width' => 'integer',
        'height' => 'integer',
        'watermarked' => 'boolean',
        'bg_removed' => 'boolean',
        'bg_removed_percent' => 'float',
    ];

    public function uploader()
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /** Optional category the picker matches against a product's category. */
    public function category()
    {
        return $this->belongsTo(Category::class, 'category_id');
    }

    /** Browser URL, resolved through the project's central path helper. */
    public function url(): string
    {
        return MediaPath::url($this->path);
    }

    /** Absolute path used by GD and the download route. */
    public function absolutePath(): string
    {
        return public_path($this->path);
    }

    /**
     * Find the library row that owns a stored path.
     *
     * Old forms stored either "uploads/..." or "public/uploads/..." and some
     * stored a full URL. Normalise the same way MediaStoreService::import()
     * does before looking the path up, so edit screens can preselect the
     * existing image in the shared picker.
     */
    public static function idForPath(?string $rawPath): ?int
    {
        $path = trim(str_replace('\\', '/', (string) $rawPath));
        $path = preg_replace('#^https?://[^/]+/#i', '', $path) ?? $path;
        $path = preg_replace('#^public/#', '', ltrim($path, '/')) ?? $path;

        if ($path === '') {
            return null;
        }

        $id = static::query()->where('path', $path)->value('id');

        return $id ? (int) $id : null;
    }

    public function humanSize(): string
    {
        $bytes = (int) $this->size;

        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 1) . ' MB';
        }

        if ($bytes >= 1024) {
            return number_format($bytes / 1024, 0) . ' KB';
        }

        return $bytes . ' B';
    }

    public function dimensions(): string
    {
        if (! $this->width || ! $this->height) {
            return 'unknown size';
        }

        return $this->width . ' x ' . $this->height;
    }

    /** Human label for the attachment panel, e.g. "image/jpeg". */
    public function fileType(): string
    {
        return (string) ($this->mime ?: 'application/octet-stream');
    }
}
