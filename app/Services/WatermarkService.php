<?php

namespace App\Services;

use App\Models\WatermarkSetting;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Stamps a visible watermark onto a stored image with GD.
 *
 * Design rules from the feature spec:
 *  - visible only, never hidden or steganographic;
 *  - the untouched original is kept when `backup_original` is on;
 *  - when GD is missing the upload still succeeds, untouched.
 *
 * apply() returns the relative backup path ('' when no backup was kept) on
 * success, or null when nothing was applied. The caller decides whether to
 * mark the media row.
 */
class WatermarkService
{
    private const FONT_CANDIDATES = [
        'assets/font/solaimanLipi_bold.ttf',
        'assets/font/iu.ttf',
    ];

    public function apply(string $absolutePath, WatermarkSetting $settings, bool $keepBackup = true): ?string
    {
        if (! extension_loaded('gd') || ! is_file($absolutePath) || ! $settings->isEnabled()) {
            return null;
        }

        $info = @getimagesize($absolutePath);

        if (! $info || empty($info[0]) || empty($info[1])) {
            return null;
        }

        [$width, $height, $type] = $info;

        $image = $this->createFromFile($absolutePath, $type);

        if ($image === null) {
            return null;
        }

        $backupRelative = '';

        if ($keepBackup && $settings->backup_original) {
            $backupAbsolute = dirname($absolutePath) . '/original-' . basename($absolutePath);

            if (! is_file($backupAbsolute) && @copy($absolutePath, $backupAbsolute)) {
                $backupRelative = str_replace('\\', '/', str_replace(public_path() . '/', '', $backupAbsolute));
            }
        }

        $applied = false;

        if ($settings->use_image && $settings->image_path) {
            $stamp = $this->imageStamp(public_path($settings->image_path), $width, $height, $settings);

            if ($stamp !== null) {
                $this->blend($image, $stamp, $width, $height, $settings);
                imagedestroy($stamp);
                $applied = true;
            }
        }

        if ($settings->use_text && trim((string) $settings->text) !== '') {
            $stamp = $this->textStamp($settings->text, $width, $height, $settings);

            if ($stamp !== null) {
                $this->blend($image, $stamp, $width, $height, $settings);
                imagedestroy($stamp);
                $applied = true;
            }
        }

        if (! $applied) {
            imagedestroy($image);

            return null;
        }

        $this->write($image, $absolutePath, $type, $settings->jpeg_quality);
        imagedestroy($image);

        return $backupRelative;
    }

    /**
     * Render the current settings over a sample and return the public relative
     * path. The file name is a hash of the settings, so repeated 3-second
     * polls with no change reuse the same file instead of re-rendering.
     */
    public function preview(string $sourceAbsolute, WatermarkSetting $settings): ?string
    {
        if (! extension_loaded('gd') || ! is_file($sourceAbsolute) || ! $settings->isEnabled()) {
            return null;
        }

        $signature = implode('|', [
            $sourceAbsolute,
            (string) @hash_file('sha1', $sourceAbsolute),
            $settings->type,
            $settings->text,
            $settings->image_path,
            $settings->position,
            $settings->size_percent,
            $settings->opacity,
            $settings->offset_x,
            $settings->offset_y,
            $settings->scaling_mode,
            $settings->jpeg_quality,
            (string) @filemtime($sourceAbsolute),
            (string) @filesize($sourceAbsolute),
        ]);

        $relative = 'uploads/watermark-preview/preview-' . substr(sha1($signature), 0, 20) . '.png';
        $absolute = public_path($relative);

        if (is_file($absolute)) {
            return $relative;
        }

        File::ensureDirectoryExists(dirname($absolute));
        $this->prunePreviews(dirname($absolute));

        $temp = $absolute . '.tmp-' . Str::lower(Str::random(6)) . '.png';

        if (! @copy($sourceAbsolute, $temp)) {
            return null;
        }

        if ($this->apply($temp, $settings, false) === null) {
            @unlink($temp);

            return null;
        }

        @rename($temp, $absolute);

        return is_file($absolute) ? $relative : null;
    }

    /** Keep the preview cache small; it is disposable output. */
    private function prunePreviews(string $directory): void
    {
        foreach (glob($directory . '/preview-*.png') ?: [] as $file) {
            if (is_file($file) && filemtime($file) < time() - 86400) {
                @unlink($file);
            }
        }
    }

    /** Copy a kept original back over the watermarked file. */
    public function restore(string $absolutePath, string $absoluteOriginal): bool
    {
        if (! is_file($absoluteOriginal) || ! is_file($absolutePath)) {
            return false;
        }

        return @copy($absoluteOriginal, $absolutePath);
    }

    private function createFromFile(string $path, int $type)
    {
        return match ($type) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($path) ?: null,
            IMAGETYPE_PNG => @imagecreatefrompng($path) ?: null,
            IMAGETYPE_GIF => @imagecreatefromgif($path) ?: null,
            IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? (@imagecreatefromwebp($path) ?: null) : null,
            default => null,
        };
    }

    private function write($image, string $path, int $type, int $quality): void
    {
        switch ($type) {
            case IMAGETYPE_PNG:
                imagepng($image, $path);
                break;
            case IMAGETYPE_GIF:
                imagegif($image, $path);
                break;
            case IMAGETYPE_WEBP:
                if (function_exists('imagewebp')) {
                    imagewebp($image, $path, max(1, min(100, $quality)));
                    break;
                }
                imagejpeg($image, $path, max(1, min(100, $quality)));
                break;
            default:
                imagejpeg($image, $path, max(1, min(100, $quality)));
                break;
        }
    }

    /**
     * Build the image watermark as a transparent stamp, scaled per the
     * configured mode, keeping the PNG alpha channel intact.
     */
    private function imageStamp(string $source, int $baseWidth, int $baseHeight, WatermarkSetting $settings)
    {
        if (! is_file($source)) {
            return null;
        }

        $info = @getimagesize($source);

        if (! $info) {
            return null;
        }

        $sourceImage = $this->createFromFile($source, $info[2]);

        if ($sourceImage === null) {
            return null;
        }

        $sourceWidth = imagesx($sourceImage);
        $sourceHeight = imagesy($sourceImage);
        $ratio = $sourceWidth > 0 ? $sourceHeight / $sourceWidth : 1;
        $targetWidth = max(1, (int) round($baseWidth * $settings->size_percent / 100));
        $targetHeight = max(1, (int) round($targetWidth * $ratio));

        switch ($settings->scaling_mode) {
            case 'fit_height':
                $targetHeight = max(1, (int) round($baseHeight * $settings->size_percent / 100));
                $targetWidth = max(1, (int) round($targetHeight / max($ratio, 0.0001)));
                break;
            case 'contain':
                $boxWidth = max(1, (int) round($baseWidth * $settings->size_percent / 100));
                $boxHeight = max(1, (int) round($baseHeight * $settings->size_percent / 100));
                $scale = min($boxWidth / $sourceWidth, $boxHeight / $sourceHeight);
                $targetWidth = max(1, (int) round($sourceWidth * $scale));
                $targetHeight = max(1, (int) round($sourceHeight * $scale));
                break;
            case 'none':
                $targetWidth = $sourceWidth;
                $targetHeight = $sourceHeight;
                break;
        }

        $targetWidth = min($targetWidth, $baseWidth);
        $targetHeight = min($targetHeight, $baseHeight);

        $stamp = imagecreatetruecolor($targetWidth, $targetHeight);
        imagealphablending($stamp, false);
        imagesavealpha($stamp, true);
        imagefill($stamp, 0, 0, imagecolorallocatealpha($stamp, 0, 0, 0, 127));
        imagecopyresampled($stamp, $sourceImage, 0, 0, 0, 0, $targetWidth, $targetHeight, $sourceWidth, $sourceHeight);
        imagedestroy($sourceImage);

        return $stamp;
    }

    /** Draw the text watermark onto its own transparent canvas. */
    private function textStamp(string $text, int $baseWidth, int $baseHeight, WatermarkSetting $settings)
    {
        $font = $this->fontPath();
        $fontSize = max(12, (int) round($baseWidth * ($settings->size_percent / 100) * 0.30));

        if ($font === null) {
            // No TTF on disk: fall back to GD's built-in font (ASCII only).
            $stampWidth = max(1, (int) (strlen($text) * imagefontwidth(5)));
            $stampHeight = imagefontheight(5);
            $stamp = imagecreatetruecolor($stampWidth, $stampHeight);
            imagealphablending($stamp, false);
            imagesavealpha($stamp, true);
            imagefill($stamp, 0, 0, imagecolorallocatealpha($stamp, 0, 0, 0, 127));
            imagestring($stamp, 5, 0, 0, $text, imagecolorallocate($stamp, 255, 255, 255));

            return $stamp;
        }

        $box = imagettfbbox($fontSize, 0, $font, $text);

        if ($box === false) {
            return null;
        }

        $textWidth = max(1, abs($box[2] - $box[0]));
        $textHeight = max(1, abs($box[7] - $box[1]));
        $padding = max(4, (int) round($baseWidth * 0.01));

        $stamp = imagecreatetruecolor($textWidth + $padding * 2, $textHeight + $padding * 2);
        imagealphablending($stamp, false);
        imagesavealpha($stamp, true);
        imagefill($stamp, 0, 0, imagecolorallocatealpha($stamp, 0, 0, 0, 127));
        imagealphablending($stamp, true);

        imagettftext(
            $stamp,
            $fontSize,
            0,
            $padding,
            $padding + $textHeight,
            imagecolorallocate($stamp, 255, 255, 255),
            $font,
            $text
        );

        return $stamp;
    }

    /**
     * Alpha-aware manual blend. imagecopymerge ignores the stamp's alpha
     * channel, which is exactly what a PNG watermark needs kept.
     */
    private function blend($base, $stamp, int $baseWidth, int $baseHeight, WatermarkSetting $settings): void
    {
        $stampWidth = imagesx($stamp);
        $stampHeight = imagesy($stamp);
        [$x, $y] = $this->position(
            $settings->position,
            $baseWidth,
            $baseHeight,
            $stampWidth,
            $stampHeight,
            max(0, $settings->offset_x),
            max(0, $settings->offset_y)
        );

        $opacity = max(0, min(100, $settings->opacity)) / 100;

        for ($sx = 0; $sx < $stampWidth; $sx++) {
            for ($sy = 0; $sy < $stampHeight; $sy++) {
                $rgb = imagecolorat($stamp, $sx, $sy);
                $alpha = ($rgb >> 24) & 0x7F;

                if ($alpha >= 127) {
                    continue;
                }

                $factor = (1 - $alpha / 127) * $opacity;

                if ($factor <= 0) {
                    continue;
                }

                $destX = $x + $sx;
                $destY = $y + $sy;

                if ($destX < 0 || $destY < 0 || $destX >= $baseWidth || $destY >= $baseHeight) {
                    continue;
                }

                $sourceR = ($rgb >> 16) & 0xFF;
                $sourceG = ($rgb >> 8) & 0xFF;
                $sourceB = $rgb & 0xFF;

                $destination = imagecolorat($base, $destX, $destY);
                $destR = ($destination >> 16) & 0xFF;
                $destG = ($destination >> 8) & 0xFF;
                $destB = $destination & 0xFF;

                $red = (int) round($sourceR * $factor + $destR * (1 - $factor));
                $green = (int) round($sourceG * $factor + $destG * (1 - $factor));
                $blue = (int) round($sourceB * $factor + $destB * (1 - $factor));

                imagesetpixel($base, $destX, $destY, imagecolorallocate($base, $red, $green, $blue));
            }
        }
    }

    /** @return array{0:int,1:int} */
    private function position(string $position, int $baseWidth, int $baseHeight, int $stampWidth, int $stampHeight, int $offsetX, int $offsetY): array
    {
        // A dragged preview writes the offset as an absolute source-pixel
        // top-left, so no anchor math is involved.
        if ($position === 'custom') {
            return [
                max(0, min($offsetX, max(0, $baseWidth - $stampWidth))),
                max(0, min($offsetY, max(0, $baseHeight - $stampHeight))),
            ];
        }

        $parts = explode('-', $position, 2);
        $vertical = $parts[0] ?? 'bottom';
        $horizontal = $parts[1] ?? 'right';

        $x = match ($horizontal) {
            'left' => $offsetX,
            'right' => $baseWidth - $stampWidth - $offsetX,
            default => (int) round(($baseWidth - $stampWidth) / 2),
        };

        $y = match ($vertical) {
            'top' => $offsetY,
            'bottom' => $baseHeight - $stampHeight - $offsetY,
            default => (int) round(($baseHeight - $stampHeight) / 2),
        };

        return [max(0, $x), max(0, $y)];
    }

    private function fontPath(): ?string
    {
        foreach (self::FONT_CANDIDATES as $candidate) {
            $path = public_path($candidate);

            if (is_file($path)) {
                return $path;
            }
        }

        return null;
    }
}
