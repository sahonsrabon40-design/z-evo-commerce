<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Traits\HasSeoMeta;

class ShippingCharge extends Model
{
    use HasFactory;
    use HasSeoMeta;

    /**
     * The deterministic Dhaka delivery keys.
     *
     * The label is free text an admin may rename; the key is what checkout and
     * the reports resolve against, so it never changes when the label does.
     */
    public const ZONE_INSIDE = 'inside_dhaka';
    public const ZONE_OUTSIDE = 'outside_dhaka';
    public const ZONE_KEYS = [self::ZONE_INSIDE, self::ZONE_OUTSIDE];

    /** Trim, drop the Bengali full stop, collapse whitespace, lower-case. */
    public static function normalizeName(?string $name): string
    {
        $name = trim((string) $name);
        $name = str_replace(['।', '.'], '', $name);
        $name = preg_replace('/\s+/u', ' ', $name) ?? '';

        return mb_strtolower($name);
    }

    /**
     * Map a label to its stable Dhaka key, or null for a custom zone.
     */
    public static function zoneKeyForName(?string $name): ?string
    {
        $needle = static::normalizeName($name);

        if ($needle === '') {
            return null;
        }

        if (str_contains($needle, 'ভিতরে') || str_contains($needle, 'inside')) {
            return self::ZONE_INSIDE;
        }

        if (
            str_contains($needle, 'বাহিরে')
            || str_contains($needle, 'বাইরে')
            || str_contains($needle, 'outside')
        ) {
            return self::ZONE_OUTSIDE;
        }

        return null;
    }

    /**
     * A policy row: rename and reprice are allowed, delete is not.
     */
    public function isPolicyRow(): bool
    {
        return $this->zone_key !== null;
    }

    /** Kept for call sites that only know a name. */
    public static function isReadOnlyName(?string $name): bool
    {
        return static::zoneKeyForName($name) !== null;
    }

    public function isReadOnly(): bool
    {
        return $this->isPolicyRow();
    }

        /**
     * Allow-list instead of `$guarded = []`.
     * This controller fed a request-derived array into create()/update();
     * with an open guard any posted key - including `id` - reached a column.
     *
     * Set from the live `ShippingCharge` schema: every writable column
     * except id/created_at/updated_at.
     */
    protected $fillable = [
        'name',
        'amount',
        'status',
        'zone_key',
    ];
}
