<?php

namespace Tests\Feature;

use App\Models\MediaItem;
use App\Models\Product;
use App\Models\Productimage;
use App\Models\User;
use App\Models\WatermarkSetting;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * The admin Media Library: WordPress-shaped toolbar and attachment details,
 * upload (with the optional watermark), filtering, the picker JSON, deletion
 * guarded by real usage, and the import command for images that older forms
 * already reference.
 *
 * Rows and files carry __qa in their names and are removed in tearDown. There
 * is no SQLite metadata wall in this feature, so the test runs against the
 * project's real connection like the other admin tests.
 */
class AdminMediaLibraryTest extends TestCase
{
    private array $mediaIds = [];

    private array $galleryIds = [];

    private array $paths = [];

    private ?array $originalSettings = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalSettings = WatermarkSetting::current()->only([
            'type', 'use_text', 'use_image', 'text', 'image_path', 'watermark_media_id',
            'position', 'size_percent', 'opacity', 'offset_x', 'offset_y', 'scaling_mode',
            'jpeg_quality', 'backup_original', 'default_apply', 'auto_apply', 'apply_types',
        ]);
    }

    protected function tearDown(): void
    {
        Productimage::whereIn('id', $this->galleryIds)->delete();
        MediaItem::whereIn('id', $this->mediaIds)->delete();

        foreach ($this->paths as $path) {
            File::delete(public_path($path));
            File::delete(public_path(dirname($path) . '/original-' . basename($path)));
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

    private function mediaItem(string $fileName, string $path): MediaItem
    {
        File::ensureDirectoryExists(public_path(dirname($path)));
        File::put(public_path($path), '__qa-library-fixture');

        $item = MediaItem::create([
            'path' => $path,
            'original_name' => $fileName,
            'mime' => 'image/png',
            'size' => 20,
            'width' => 40,
            'height' => 30,
            'hash' => str_repeat('a', 64),
            'watermarked' => false,
        ]);

        $this->mediaIds[] = $item->id;
        $this->paths[] = $path;

        return $item;
    }

    private function enableTextWatermark(): void
    {
        WatermarkSetting::current()->update([
            'type' => 'text',
            'use_text' => true,
            'use_image' => false,
            'text' => 'QA Mark',
            'image_path' => null,
            'watermark_media_id' => null,
            'backup_original' => true,
            'jpeg_quality' => 85,
            'position' => 'bottom-right',
            'size_percent' => 25,
            'opacity' => 70,
            'offset_x' => 4,
            'offset_y' => 4,
            'scaling_mode' => 'fit_width',
        ]);
    }

    public function test_library_page_has_the_wordpress_toolbar_and_details(): void
    {
        $this->actingAs($this->admin());

        $response = $this->get(route('admin.media.index'));

        $response->assertOk();
        $response->assertSee('Add Media File');
        $response->assertSee('Bulk select');
        $response->assertSee('File URL');
        $response->assertDontSee('name="watermark"', false);
        $response->assertSee('Attachment details');
        $response->assertDontSee('Render real preview');

        // Upload moved to its own page, which is where the watermark toggle lives.
        $this->get(route('admin.media.create'))
            ->assertOk()
            ->assertSee('name="watermark"', false);
    }

    public function test_upload_filter_and_picker_read_the_library(): void
    {
        $this->actingAs($this->admin());

        $response = $this->post(route('admin.media.store'), [
            'files' => [UploadedFile::fake()->image('__qa-library-upload.png', 40, 30)],
            'watermark' => 0,
        ]);

        $response->assertRedirect();

        $item = MediaItem::query()->where('original_name', '__qa-library-upload.png')->first();

        $this->assertNotNull($item, 'The upload did not create a media_items row.');
        $this->mediaIds[] = $item->id;
        $this->paths[] = $item->path;

        $this->assertFileExists(public_path($item->path), 'The uploaded file is not on disk.');
        $this->assertSame(40, (int) $item->width);
        $this->assertSame(30, (int) $item->height);
        $this->assertFalse((bool) $item->watermarked);

        $this->get(route('admin.media.index'))
            ->assertOk()
            ->assertSee('__qa-library-upload.png');

        $this->get(route('admin.media.index', ['q' => '__qa-library-upload']))
            ->assertOk()
            ->assertSee('__qa-library-upload.png');

        $this->getJson(route('admin.media.picker', ['q' => '__qa-library-upload']))
            ->assertOk()
            ->assertJsonFragment(['name' => '__qa-library-upload.png'])
            ->assertJsonFragment(['path' => $item->path]);
    }

    public function test_upload_with_watermark_option(): void
    {
        $this->actingAs($this->admin());
        $this->enableTextWatermark();

        $this->post(route('admin.media.store'), [
            'files' => [UploadedFile::fake()->image('__qa-library-watermarked.png', 320, 240)],
            'watermark' => 1,
        ])->assertRedirect();

        $item = MediaItem::query()->where('original_name', '__qa-library-watermarked.png')->first();

        $this->assertNotNull($item, 'The watermarked upload did not create a media_items row.');
        $this->mediaIds[] = $item->id;
        $this->paths[] = $item->path;

        $this->assertTrue((bool) $item->watermarked);
        $this->assertNotNull($item->original_path);
        $this->assertFileExists(public_path($item->path));
        $this->assertFileExists(public_path($item->original_path));
        $this->paths[] = $item->original_path;
    }

    public function test_attachment_details_update_is_saved(): void
    {
        $this->actingAs($this->admin());

        $item = $this->mediaItem('__qa-library-details.png', 'uploads/media/__qa/details.png');

        $this->post(route('admin.media.details', $item), [
            'title' => '__qa details title',
            'alt_text' => '__qa alt',
            'caption' => '__qa caption',
            'description' => '__qa description',
        ])->assertRedirect();

        $item->refresh();

        $this->assertSame('__qa details title', $item->title);
        $this->assertSame('__qa alt', $item->alt_text);
        $this->assertSame('__qa caption', $item->caption);
        $this->assertSame('__qa description', $item->description);
    }

    public function test_delete_refuses_while_a_product_gallery_uses_the_image(): void
    {
        $this->actingAs($this->admin());

        $path = 'uploads/media/__qa/blocked.png';
        $item = $this->mediaItem('__qa-library-blocked.png', $path);

        $product = Product::query()->first();
        $this->assertNotNull($product, 'No product row, so the usage check cannot be exercised.');

        $gallery = Productimage::create([
            'product_id' => $product->id,
            'image' => $path,
            'title' => '__qa-library-blocked',
        ]);
        $this->galleryIds[] = $gallery->id;

        $this->postJson(route('admin.media.destroy', $item))
            ->assertStatus(409)
            ->assertJson(['deleted' => false]);

        $this->assertDatabaseHas('media_items', ['id' => $item->id]);
        $this->assertFileExists(public_path($path));

        $this->postJson(route('admin.media.destroy', $item), ['force' => 1])
            ->assertOk()
            ->assertJson(['deleted' => true]);

        $this->assertDatabaseMissing('media_items', ['id' => $item->id]);
        $this->assertFileDoesNotExist(public_path($path));
    }

    public function test_import_command_reports_existing_images(): void
    {
        $this->artisan('media:import', ['--dry-run' => true])
            ->expectsOutputToContain('would import')
            ->assertExitCode(0);
    }

    public function test_watermark_settings_page_opens_and_stores_one_row(): void
    {
        $this->actingAs($this->admin());

        $this->get(route('admin.watermark.edit'))->assertOk();

        $this->assertSame(1, WatermarkSetting::query()->count());
    }
}
