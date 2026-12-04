<?php

namespace Tests\Unit;

use App\Services\BackgroundRemovalService;
use PHPUnit\Framework\TestCase;

/**
 * Real GD work on generated fixtures: a solid background must clear the 60%
 * rule, a busy background must fall below it (provider off) and keep the
 * original, and a missing source is a clean null.
 */
class BackgroundRemovalServiceTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();

        if (! extension_loaded('gd')) {
            $this->markTestSkipped('GD is not loaded.');
        }

        $this->dir = sys_get_temp_dir() . '/bgremove-' . bin2hex(random_bytes(6));

        if (! is_dir($this->dir)) {
            mkdir($this->dir, 0777, true);
        }
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($this->dir);

        parent::tearDown();
    }

    public function test_solid_background_is_removed_by_the_php_route(): void
    {
        $source = $this->dir . '/solid.png';
        $target = $this->dir . '/solid-result.png';

        $image = imagecreatetruecolor(160, 160);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        imagefilledrectangle($image, 55, 55, 105, 105, imagecolorallocate($image, 200, 30, 30));
        imagepng($image, $source);
        imagedestroy($image);

        $result = (new BackgroundRemovalService())->process($source, $target);

        $this->assertNotNull($result, 'The PHP route should clear a solid background.');
        $this->assertSame('php', $result['route']);
        $this->assertGreaterThanOrEqual(60.0, $result['percent']);
        $this->assertFileExists($target);

        $output = imagecreatefrompng($target);
        $this->assertNotFalse($output);

        $corner = imagecolorat($output, 1, 1);
        $this->assertGreaterThanOrEqual(100, ($corner >> 24) & 0x7F, 'Border pixel must be transparent.');

        $center = imagecolorat($output, 80, 80);
        $this->assertSame(0, ($center >> 24) & 0x7F, 'The subject pixel must stay opaque.');

        imagedestroy($output);
    }

    public function test_weak_result_is_rejected_and_original_is_kept(): void
    {
        $source = $this->dir . '/busy.png';
        $target = $this->dir . '/busy-result.png';

        $image = imagecreatetruecolor(160, 160);
        $black = imagecolorallocate($image, 0, 0, 0);
        $white = imagecolorallocate($image, 255, 255, 255);

        for ($y = 0; $y < 160; $y += 20) {
            for ($x = 0; $x < 160; $x += 20) {
                $colour = (($x / 20 + $y / 20) % 2 === 0) ? $black : $white;
                imagefilledrectangle($image, $x, $y, $x + 19, $y + 19, $colour);
            }
        }

        imagepng($image, $source);
        imagedestroy($image);

        $result = (new BackgroundRemovalService())->process($source, $target);

        $this->assertNull($result, 'A busy background must not be accepted by the PHP route.');
        $this->assertFileDoesNotExist($target, 'No half-cleaned file may be left behind.');
        $this->assertFileExists($source, 'The authentic original must remain untouched.');
    }

    public function test_missing_source_returns_null(): void
    {
        $result = (new BackgroundRemovalService())->process(
            $this->dir . '/missing.png',
            $this->dir . '/out.png'
        );

        $this->assertNull($result);
    }
}
