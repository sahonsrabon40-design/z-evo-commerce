<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The shop's single background-removal setting row.
 *
 * The PHP engine always runs first. A provider is called only when the PHP
 * result removes less than php_threshold percent of the image, and its result
 * is accepted only when it beats both that threshold and the PHP percentage.
 */
class BackgroundRemovalSetting extends Model
{
    public const PROVIDERS = ['none', 'poof', 'ai_engine', 'rembg'];

    protected $fillable = [
        'enabled',
        'auto_apply',
        'php_threshold',
        'provider',
        'provider_key',
        'provider_endpoint',
        'provider_header',
        'keep_original',
    ];

    protected $casts = [
        'enabled' => 'boolean',
        'auto_apply' => 'boolean',
        'php_threshold' => 'integer',
        'provider_key' => 'encrypted',
        'keep_original' => 'boolean',
    ];

    public static function current(): self
    {
        $settings = static::query()->orderBy('id')->first();

        if ($settings === null) {
            $settings = static::query()->create([
                'enabled' => true,
                'auto_apply' => false,
                'php_threshold' => 60,
                'provider' => 'none',
                'provider_header' => 'x-api-key',
                'keep_original' => true,
            ]);
        }

        return $settings;
    }

    /** The service can run, on this server, right now. */
    public function isActive(): bool
    {
        return $this->enabled && extension_loaded('gd');
    }

    /** A provider route is configured, not just selected. */
    public function hasProvider(): bool
    {
        return $this->provider !== 'none'
            && trim((string) $this->provider_key) !== ''
            && trim((string) $this->provider_endpoint) !== '';
    }
}
