<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The shop's single watermark setting row.
 *
 * `type` is the source of truth (text or image) so both layers can never be
 * active at once; use_text/use_image stay in sync for older call sites.
 * The watermark image itself is a media-library row referenced by id, and
 * image_path keeps the resolved path for the GD service.
 */
class WatermarkSetting extends Model
{
    protected $fillable = [
        'type',
        'use_text',
        'use_image',
        'text',
        'image_path',
        'watermark_media_id',
        'position',
        'size_percent',
        'opacity',
        'offset_x',
        'offset_y',
        'scaling_mode',
        'jpeg_quality',
        'backup_original',
        'default_apply',
        'auto_apply',
        'apply_types',
    ];

    protected $casts = [
        'use_text' => 'boolean',
        'use_image' => 'boolean',
        'size_percent' => 'integer',
        'opacity' => 'integer',
        'offset_x' => 'integer',
        'offset_y' => 'integer',
        'jpeg_quality' => 'integer',
        'backup_original' => 'boolean',
        'default_apply' => 'boolean',
        'auto_apply' => 'boolean',
        'apply_types' => 'array',
    ];

    public const TYPES = ['text', 'image'];

    public const POSITIONS = [
        'top-left', 'top-center', 'top-right',
        'middle-left', 'middle-center', 'middle-right',
        'bottom-left', 'bottom-center', 'bottom-right',
        'custom',
    ];

    public const SCALING_MODES = ['none', 'fit_width', 'fit_height', 'contain'];

    public const DEFAULT_APPLY_TYPES = ['jpeg', 'png', 'gif', 'webp'];

    public static function current(): self
    {
        $settings = static::query()->orderBy('id')->first();

        if ($settings === null) {
            $settings = static::query()->create([
                'type' => 'text',
                'use_text' => true,
                'use_image' => false,
                'text' => 'Z Evo',
                'position' => 'bottom-right',
                'size_percent' => 20,
                'opacity' => 60,
                'offset_x' => 12,
                'offset_y' => 12,
                'scaling_mode' => 'fit_width',
                'jpeg_quality' => 85,
                'backup_original' => true,
                'default_apply' => true,
                'auto_apply' => false,
                'apply_types' => self::DEFAULT_APPLY_TYPES,
            ]);
        }

        return $settings;
    }

    /** One type at a time: image wins only when it is the configured type. */
    public function usesImage(): bool
    {
        return $this->type === 'image' || (! $this->type && $this->use_image);
    }

    public function isEnabled(): bool
    {
        if ($this->usesImage()) {
            return $this->image_path && is_file(public_path($this->image_path));
        }

        return trim((string) $this->text) !== '';
    }

    /** Does the auto-apply rule cover this extension? */
    public function coversExtension(string $extension): bool
    {
        $types = $this->apply_types ?: self::DEFAULT_APPLY_TYPES;

        $extension = strtolower($extension === 'jpg' ? 'jpeg' : $extension);

        return in_array($extension, array_map('strtolower', $types), true);
    }
}
