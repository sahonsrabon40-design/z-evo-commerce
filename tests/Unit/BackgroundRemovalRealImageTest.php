<?php

namespace Tests\Unit;

use App\Services\BackgroundRemovalService;
use PHPUnit\Framework\TestCase;

/**
 * Runs the PHP route on real images already in this repository, matching the
 * baseline recorded in work/Evo Docs/BACKGROUND-REMOVAL-FALLBACK.md.
 *
 * The provider is off here (no key is passed), so a weak image must return
 * null and keep its original file.
 */
class BackgroundRemovalRealImageTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();

        if (! extension_loaded('gd')) {
            $this->markTestSkipped('GD is not loaded.');
        }

        $this->dir = sys_get_temp_dir() . '/bgremove-real-' . bin2hex(random_bytes(6));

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

    public function test_white_background_repo_image_is_cleared_by_php(): void
    {
        $source = dirname(__DIR__, 2) . '/public/branding/card-fallback.jpg';

        if (! is_file($source)) {
            $this->markTestSkipped('Baseline image is not present in this checkout.');
        }

        $target = $this->dir . '/white.png';
        $result = (new BackgroundRemovalService())->process($source, $target);

        $this->assertNotNull($result, 'The white-background baseline must clear 60%.');
        $this->assertSame('php', $result['route']);
        $this->assertGreaterThanOrEqual(60.0, $result['percent']);
        $this->assertFileExists($target);
    }

    public function test_photo_background_repo_image_is_kept_when_provider_is_off(): void
    {
        $source = dirname(__DIR__, 2) . '/public/frontend/landing/pictures/1.jpg';

        if (! is_file($source)) {
            $this->markTestSkipped('Baseline image is not present in this checkout.');
        }

        $target = $this->dir . '/photo.png';
        $result = (new BackgroundRemovalService())->process($source, $target);

        $this->assertNull($result, 'A photo background must not be accepted by PHP alone.');
        $this->assertFileDoesNotExist($target);
        $this->assertFileExists($source, 'The authentic original must remain untouched.');
    }
}
