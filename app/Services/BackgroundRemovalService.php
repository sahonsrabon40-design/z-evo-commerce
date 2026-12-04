<?php

namespace App\Services;

use App\Models\BackgroundRemovalSetting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Background removal: PHP GD first, provider fallback only when PHP is weak.
 *
 * The PHP route is a port of work/Evo Docs/bgremove.php: sample the border
 * colour, flood-fill connected similar pixels from every border pixel, feather
 * the edge and report the removed percentage. When that percentage is below
 * the configured threshold the provider runs; when the provider also fails or
 * produces a weaker result, no output is written and the caller keeps the
 * authentic original file.
 */
class BackgroundRemovalService
{
    public const MIN_PHP_REMOVAL = 60.0; // percent

    public const DEFAULT_TOLERANCE = 32;

    /** Guard against a multi-megapixel flood fill exhausting memory. */
    private const MAX_PIXELS = 12_000_000;

    /**
     * Run the best available route and write $targetPath only when the result
     * is good enough. Returns route/percentage, or null when the original must
     * be kept.
     *
     * @return array{route:string, percent:float, php_percent:?float, path:string}|null
     */
    public function process(
        string $sourcePath,
        string $targetPath,
        ?BackgroundRemovalSetting $settings = null,
        int $tolerance = self::DEFAULT_TOLERANCE
    ): ?array {
        if (! is_file($sourcePath) || $sourcePath === $targetPath) {
            return null;
        }

        $threshold = (float) ($settings?->php_threshold ?: self::MIN_PHP_REMOVAL);

        $phpPercent = $this->removeWithPhp($sourcePath, $targetPath, $tolerance);
        $phpPercent = $phpPercent !== null ? round($phpPercent, 2) : null;

        if ($phpPercent !== null && $phpPercent >= $threshold) {
            return ['route' => 'php', 'percent' => $phpPercent, 'php_percent' => $phpPercent, 'path' => $targetPath];
        }

        $this->logInfo('bg-remove: PHP below threshold, trying provider', [
            'path' => $sourcePath,
            'php_percent' => $phpPercent,
            'threshold' => $threshold,
        ]);

        if ($settings !== null && $settings->hasProvider()) {
            $providerPercent = $this->removeWithProvider($sourcePath, $targetPath, $settings);

            if ($providerPercent !== null
                && $providerPercent >= $threshold
                && ($phpPercent === null || $providerPercent > $phpPercent)) {
                return [
                    'route' => 'provider',
                    'percent' => round($providerPercent, 2),
                    'php_percent' => $phpPercent,
                    'path' => $targetPath,
                ];
            }

            $this->logWarning('bg-remove: provider result rejected, keeping original', [
                'path' => $sourcePath,
                'provider_percent' => $providerPercent,
                'php_percent' => $phpPercent,
                'threshold' => $threshold,
            ]);
        }

        // Too weak on every route: never leave a half-cleaned file behind.
        if (is_file($targetPath)) {
            @unlink($targetPath);
        }

        return null;
    }

    /**
     * Pure-PHP removal. Returns the removed percentage, or null when the file
     * cannot be processed.
     */
    public function removeWithPhp(
        string $sourcePath,
        string $targetPath,
        int $tolerance = self::DEFAULT_TOLERANCE
    ): ?float {
        if (! extension_loaded('gd') || ! is_file($sourcePath)) {
            return null;
        }

        $bytes = @file_get_contents($sourcePath);
        $source = $bytes !== false ? @imagecreatefromstring($bytes) : false;

        if (! $source) {
            return null;
        }

        $width = imagesx($source);
        $height = imagesy($source);

        if ($width < 2 || $height < 2 || ($width * $height) > self::MAX_PIXELS) {
            imagedestroy($source);

            return null;
        }

        $tolerance = max(1, min(120, $tolerance));

        // Average border colour, sampled every seventh pixel like the script.
        $sr = $sg = $sb = $samples = 0;
        $sample = static function (int $x, int $y) use ($source, &$sr, &$sg, &$sb, &$samples): void {
            $color = imagecolorat($source, $x, $y);
            $sr += ($color >> 16) & 0xFF;
            $sg += ($color >> 8) & 0xFF;
            $sb += $color & 0xFF;
            $samples++;
        };

        for ($x = 0; $x < $width; $x += 7) {
            $sample($x, 0);
            $sample($x, $height - 1);
        }
        for ($y = 0; $y < $height; $y += 7) {
            $sample(0, $y);
            $sample($width - 1, $y);
        }

        $samples = max(1, $samples);
        $br = intdiv($sr, $samples);
        $bg = intdiv($sg, $samples);
        $bb = intdiv($sb, $samples);

        // One packed byte per pixel: the border distance, computed once. This
        // keeps the flood fill and the output pass to a single imagecolorat()
        // call per pixel instead of re-reading rows.
        $distances = str_repeat("\0", $width * $height);

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $color = imagecolorat($source, $x, $y);
                $dr = (($color >> 16) & 0xFF) - $br;
                $dg = (($color >> 8) & 0xFF) - $bg;
                $db = ($color & 0xFF) - $bb;
                $distance = (int) round(sqrt($dr * $dr + $dg * $dg + $db * $db));
                $distances[$y * $width + $x] = chr($distance > 255 ? 255 : $distance);
            }
        }

        $visited = str_repeat("\0", $width * $height);
        $queue = [];

        $push = static function (int $x, int $y) use (&$visited, &$queue, $width): void {
            $index = $y * $width + $x;
            if ($visited[$index] === "\0") {
                $visited[$index] = "\1";
                $queue[] = $index;
            }
        };

        for ($x = 0; $x < $width; $x++) {
            if (ord($distances[$x]) < $tolerance) {
                $push($x, 0);
            }
            if (ord($distances[($height - 1) * $width + $x]) < $tolerance) {
                $push($x, $height - 1);
            }
        }
        for ($y = 0; $y < $height; $y++) {
            if (ord($distances[$y * $width]) < $tolerance) {
                $push(0, $y);
            }
            if (ord($distances[$y * $width + $width - 1]) < $tolerance) {
                $push($width - 1, $y);
            }
        }

        $head = 0;

        while ($head < count($queue)) {
            $index = $queue[$head++];
            $x = $index % $width;
            $y = intdiv($index, $width);

            foreach ([[1, 0], [-1, 0], [0, 1], [0, -1]] as [$dx, $dy]) {
                $nx = $x + $dx;
                $ny = $y + $dy;

                if ($nx < 0 || $ny < 0 || $nx >= $width || $ny >= $height) {
                    continue;
                }

                $neighbour = $ny * $width + $nx;

                if ($visited[$neighbour] !== "\0") {
                    continue;
                }

                if (ord($distances[$neighbour]) < $tolerance) {
                    $push($nx, $ny);
                }
            }
        }

        $target = imagecreatetruecolor($width, $height);
        imagealphablending($target, false);
        imagesavealpha($target, true);
        imagefilledrectangle($target, 0, 0, $width, $height, imagecolorallocatealpha($target, 0, 0, 0, 127));

        $removed = 0;

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                if ($visited[$y * $width + $x] !== "\0") {
                    $removed++;
                    continue;
                }

                $color = imagecolorat($source, $x, $y);
                $red = ($color >> 16) & 0xFF;
                $green = ($color >> 8) & 0xFF;
                $blue = $color & 0xFF;

                $alpha = 0;
                $d = ord($distances[$y * $width + $x]);
                if ($d < $tolerance * 2) {
                    $alpha = (int) (127 * (1 - max(0, $d - $tolerance) / $tolerance));
                }

                imagesetpixel($target, $x, $y, imagecolorallocatealpha($target, $red, $green, $blue, $alpha));
            }
        }

        $written = @imagepng($target, $targetPath);
        imagedestroy($target);
        imagedestroy($source);

        if (! $written) {
            return null;
        }

        return 100 * $removed / ($width * $height);
    }

    /**
     * Send the image to the configured provider. Returns the transparency
     * percentage of its reply, or null when the reply is not a usable image.
     */
    public function removeWithProvider(
        string $sourcePath,
        string $targetPath,
        BackgroundRemovalSetting $settings
    ): ?float {
        $endpoint = trim((string) $settings->provider_endpoint);
        $key = trim((string) $settings->provider_key);

        if ($endpoint === '' || $key === '') {
            return null;
        }

        $bytes = @file_get_contents($sourcePath);

        if ($bytes === false) {
            return null;
        }

        try {
            $response = Http::timeout(45)
                ->withHeaders([$settings->provider_header ?: 'x-api-key' => $key])
                ->attach('image_file', $bytes, basename($sourcePath))
                ->post($endpoint);

            if (! $response->successful()) {
                $this->logWarning('bg-remove provider refused', ['status' => $response->status()]);

                return null;
            }

            $body = $response->body();
            $probe = @imagecreatefromstring($body);

            if (! $probe) {
                $this->logWarning('bg-remove provider returned a non-image body');

                return null;
            }

            imagedestroy($probe);

            if (@file_put_contents($targetPath, $body) === false) {
                return null;
            }

            return $this->transparencyPercent($targetPath);
        } catch (\Throwable $e) {
            $this->logWarning('bg-remove provider unreachable', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /** Fully transparent pixel share, used to grade a provider reply. */
    public function transparencyPercent(string $path): ?float
    {
        if (! extension_loaded('gd') || ! is_file($path)) {
            return null;
        }

        $bytes = @file_get_contents($path);
        $image = $bytes !== false ? @imagecreatefromstring($bytes) : false;

        if (! $image) {
            return null;
        }

        $width = imagesx($image);
        $height = imagesy($image);

        if ($width < 1 || $height < 1) {
            imagedestroy($image);

            return null;
        }

        $transparent = 0;

        for ($y = 0; $y < $height; $y += 2) {
            for ($x = 0; $x < $width; $x += 2) {
                $color = imagecolorat($image, $x, $y);
                $alpha = ($color >> 24) & 0x7F;

                if ($alpha >= 120) {
                    $transparent++;
                }
            }
        }

        imagedestroy($image);

        $total = (int) (ceil($width / 2) * ceil($height / 2));

        return $total > 0 ? 100 * $transparent / $total : null;
    }

    /** Laravel-free unit tests call the PHP route without a booted app. */
    private function logInfo(string $message, array $context = []): void
    {
        if ($this->canLog()) {
            Log::info($message, $context);
        }
    }

    private function logWarning(string $message, array $context = []): void
    {
        if ($this->canLog()) {
            Log::warning($message, $context);
        }
    }

    private function canLog(): bool
    {
        return class_exists(\Illuminate\Support\Facades\Facade::class)
            && \Illuminate\Support\Facades\Facade::getFacadeApplication() !== null;
    }
}
