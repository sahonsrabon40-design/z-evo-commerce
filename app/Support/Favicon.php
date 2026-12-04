<?php

namespace App\Support;

use App\Models\GeneralSetting;
use Illuminate\Support\Facades\File;

/**
 * One favicon URL for every frontend layout.
 *
 * The classic layout resolved the admin upload with the `public/` prefix
 * stripped and a file-exists check, then fell back to the bundled icon. The
 * modern (fm) layout emitted the link only when the setting was non-empty and
 * had no fallback, so a missing upload left the tab without an icon. Both
 * layouts now call this and get the same answer.
 */
class Favicon
{
    public static function url(): string
    {
        $site = GeneralSetting::query()->where('status', 1)->first()
            ?? GeneralSetting::query()->first();

        $path = ltrim((string) preg_replace('~^public/~', '', (string) ($site?->favicon ?? '')), '/');

        if ($path !== '' && File::exists(public_path($path))) {
            return asset($path);
        }

        return asset('assets/images/logo_icon/favicon.png');
    }
}
