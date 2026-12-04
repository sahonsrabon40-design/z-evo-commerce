<?php

namespace Tests\Feature;

use App\Models\MediaItem;
use App\Models\User;
use App\Models\WatermarkSetting;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * The watermark page owns the settings row and the preview; the media library
 * owns images only. These tests pin the stored columns, the type exclusivity,
 * the server render and the cleanup of every row and file they create.
 */
class AdminWatermarkPreviewTest extends TestCase
{
    private array $mediaIds = [];

    private array $paths = [];

    private ?array $originalSettings = null;

    protected function setUp(): void
    {
        parent::setUp();

        $settings = WatermarkSetting::current();
        $this->originalSettings = $settings->only([
            'type', 'use_text', 'use_image', 'text', 'image_path', 'watermark_media_id',
            'position', 'size_percent', 'opacity', 'offset_x', 'offset_y', 'scaling_mode',
            'jpeg_quality', 'backup_original', 'default_apply', 'auto_apply', 'apply_types',
        ]);

        $settings->update([
            'type' => 'text',
            'use_text' => true,
            'use_image' => false,
            'text' => 'Z Evo',
            'image_path' => null,
            'watermark_media_id' => null,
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
            'apply_types' => WatermarkSetting::DEFAULT_APPLY_TYPES,
        ]);
    }

    protected function tearDown(): void
    {
        MediaItem::whereIn('id', $this->mediaIds)->delete();

        foreach ($this->paths as $path) {
            File::delete(public_path($path));
        }

        if ($this->originalSettings !== null) {
            WatermarkSetting::current()->update($this->originalSettings);
        }

        parent::tearDown();
    }

    private function admin(): User
    {
        $admin = User::query()->whereHas('roles', fn ($q) => $q->where('name', 'Admin'))->first()
            ?? User::query()->first();

        $this->assertNotNull($admin, 'No admin user, so this test cannot authenticate.');

        return $admin;
    }

    private function previewPayload(array $overrides = []): array
    {
        return array_merge([
            'sample' => 'white',
            'type' => 'text',
            'text' => 'Z Evo',
            'position' => 'top-left',
            'size_percent' => 24,
            'opacity' => 55,
            'offset_x' => 10,
            'offset_y' => 10,
            'scaling_mode' => 'fit_width',
            'jpeg_quality' => 85,
            'apply_types' => WatermarkSetting::DEFAULT_APPLY_TYPES,
        ], $overrides);
    }

    private function forgetPreview(?string $url): void
    {
        if (! $url) {
            return;
        }

        $relative = ltrim(parse_url($url, PHP_URL_PATH) ?: '', '/');

        File::delete(public_path($relative));
    }

    public function test_watermark_page_has_type_controls_and_poll_preview(): void
    {
        $this->actingAs($this->admin());

        $response = $this->get(route('admin.watermark.edit'));

        $response->assertOk();
        $response->assertSee('data-wm-type', false);
        $response->assertSee('wmPreviewImage', false);
        $response->assertDontSee('Render real preview');
        $response->assertDontSee('Apply watermark to selected');
    }

    public function test_preview_persists_columns(): void
    {
        $this->actingAs($this->admin());

        $response = $this->postJson('/admin/watermark/preview', $this->previewPayload());

        $response->assertOk()->assertJson(['applied' => true, 'type' => 'text']);

        $this->assertDatabaseHas('watermark_settings', [
            'type' => 'text',
            'use_text' => 1,
            'use_image' => 0,
            'text' => 'Z Evo',
            'position' => 'top-left',
            'size_percent' => 24,
            'opacity' => 55,
        ]);

        $url = (string) $response->json('url');
        $this->assertNotSame('', $url);

        $relative = ltrim(parse_url($url, PHP_URL_PATH) ?: '', '/');
        $absolute = public_path($relative);

        $this->assertFileExists($absolute);
        $this->assertGreaterThan(0, (int) filesize($absolute));

        File::delete($absolute);
    }

    public function test_type_is_exclusive(): void
    {
        $this->actingAs($this->admin());

        // Text mode wins and clears the image flag even if image fields leak in.
        $this->postJson('/admin/watermark/preview', $this->previewPayload([
            'type' => 'text',
            'text' => 'Only text',
            'use_image' => 1,
        ]))->assertOk();

        $settings = WatermarkSetting::current();
        $settings->refresh();

        $this->assertSame('text', $settings->type);
        $this->assertTrue((bool) $settings->use_text);
        $this->assertFalse((bool) $settings->use_image);

        // Image mode wins and clears the text flag.
        $this->postJson('/admin/watermark/preview', $this->previewPayload([
            'type' => 'image',
            'text' => 'Only text',
            'use_text' => 1,
        ]))->assertOk();

        $settings->refresh();

        $this->assertSame('image', $settings->type);
        $this->assertTrue((bool) $settings->use_image);
        $this->assertFalse((bool) $settings->use_text);
    }

    public function test_image_upload_stores_the_library_reference(): void
    {
        $this->actingAs($this->admin());

        $file = \Illuminate\Http\UploadedFile::fake()->image('__qa-wm-mark.png', 120, 60);

        $response = $this->postJson(route('admin.watermark.image'), [
            'watermark_image' => $file,
        ]);

        $response->assertOk()->assertJsonStructure(['id', 'name', 'url']);

        $item = MediaItem::query()->findOrFail((int) $response->json('id'));
        $this->mediaIds[] = $item->id;
        $this->paths[] = $item->path;

        $settings = WatermarkSetting::current();
        $settings->refresh();

        $this->assertSame('image', $settings->type);
        $this->assertSame($item->id, (int) $settings->watermark_media_id);
        $this->assertSame($item->path, $settings->image_path);
        $this->assertFalse((bool) $settings->use_text);
    }

    public function test_preview_accepts_the_last_uploaded_image_as_sample(): void
    {
        $this->actingAs($this->admin());

        $path = 'uploads/media/__qa/wm-sample-latest.png';
        $absolute = public_path($path);

        File::ensureDirectoryExists(dirname($absolute));

        $image = imagecreatetruecolor(200, 150);
        imagefilledrectangle($image, 0, 0, 200, 150, imagecolorallocate($image, 250, 250, 250));
        imagepng($image, $absolute);
        imagedestroy($image);

        $item = MediaItem::create([
            'path' => $path,
            'original_name' => '__qa-wm-sample-latest.png',
            'mime' => 'image/png',
            'size' => (int) filesize($absolute),
            'width' => 200,
            'height' => 150,
            'hash' => hash_file('sha256', $absolute),
            'watermarked' => false,
        ]);

        $this->mediaIds[] = $item->id;
        $this->paths[] = $path;

        $response = $this->postJson('/admin/watermark/preview', $this->previewPayload([
            'sample' => 'latest',
        ]));

        $response->assertOk()->assertJson(['applied' => true]);

        $this->forgetPreview((string) $response->json('url'));
    }
}
