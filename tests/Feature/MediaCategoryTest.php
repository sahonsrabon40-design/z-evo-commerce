<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\MediaItem;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Category matching for the shared media picker.
 *
 * The library is global, but a product picker must show the rows that belong
 * to the product's category first, keep uncategorised rows as a fallback, and
 * leave rows tagged with another category out. Uploads from that picker carry
 * the product category, and the Add Media page exposes the same choice.
 *
 * Rows and files carry __qa-cat in their names and are removed in tearDown.
 */
class MediaCategoryTest extends TestCase
{
    private array $mediaIds = [];

    private array $paths = [];

    protected function tearDown(): void
    {
        MediaItem::whereIn('id', $this->mediaIds)->delete();

        foreach ($this->paths as $path) {
            File::delete(public_path($path));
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

    /**
     * @return array{0:int,1:int}
     */
    private function categories(): array
    {
        $ids = Category::query()->orderBy('id')->limit(2)->pluck('id')->all();

        $this->assertCount(2, $ids, 'This test needs two categories in the project database.');

        return [(int) $ids[0], (int) $ids[1]];
    }

    private function mediaItem(string $fileName, string $path, ?int $categoryId = null): MediaItem
    {
        File::ensureDirectoryExists(public_path(dirname($path)));
        File::put(public_path($path), '__qa-category-fixture');

        $item = MediaItem::create([
            'path' => $path,
            'original_name' => $fileName,
            'category_id' => $categoryId,
            'mime' => 'image/png',
            'size' => 21,
            'width' => 41,
            'height' => 31,
            'hash' => str_repeat('b', 64),
            'watermarked' => false,
        ]);

        $this->mediaIds[] = $item->id;
        $this->paths[] = $path;

        return $item;
    }

    public function test_picker_shows_matching_category_first_and_uncategorised_fallback(): void
    {
        $this->actingAs($this->admin());

        [$categoryA, $categoryB] = $this->categories();
        $tag = '__qa-cat-' . uniqid();

        $matched = $this->mediaItem($tag . '-matched.png', 'uploads/media/__qa-cat/' . $tag . '-matched.png', $categoryA);
        $other = $this->mediaItem($tag . '-other.png', 'uploads/media/__qa-cat/' . $tag . '-other.png', $categoryB);
        $uncategorised = $this->mediaItem($tag . '-uncat.png', 'uploads/media/__qa-cat/' . $tag . '-uncat.png', null);

        $names = collect(
            $this->getJson(route('admin.media.picker', [
                'q' => $tag,
                'category_id' => $categoryA,
                'limit' => 60,
            ]))->assertOk()->json('items')
        )->pluck('name')->all();

        $this->assertContains($matched->original_name, $names, 'The category-matched image is missing.');
        $this->assertContains($uncategorised->original_name, $names, 'The uncategorised fallback is missing.');
        $this->assertNotContains($other->original_name, $names, 'An image from another category leaked into the picker.');

        $matchedIndex = array_search($matched->original_name, $names, true);
        $fallbackIndex = array_search($uncategorised->original_name, $names, true);

        $this->assertLessThan(
            $fallbackIndex,
            $matchedIndex,
            'The category-matched image must come before the uncategorised fallback.'
        );

        // Without a category the picker keeps the global newest-first library.
        $globalNames = collect(
            $this->getJson(route('admin.media.picker', ['q' => $tag, 'limit' => 60]))
                ->assertOk()
                ->json('items')
        )->pluck('name')->all();

        $this->assertContains($other->original_name, $globalNames, 'The global picker must still show every category.');
    }

    public function test_picker_upload_carries_the_product_category(): void
    {
        $this->actingAs($this->admin());

        [$categoryA] = $this->categories();
        $name = '__qa-cat-upload-' . uniqid() . '.png';

        $response = $this->postJson(route('admin.media.store'), [
            'files' => [UploadedFile::fake()->image($name, 44, 34)],
            'watermark' => 0,
            'category_id' => $categoryA,
        ]);

        $response->assertCreated()->assertJsonFragment(['category_id' => $categoryA]);

        $item = MediaItem::query()->where('original_name', $name)->first();

        $this->assertNotNull($item, 'The categorized upload did not create a media_items row.');
        $this->mediaIds[] = $item->id;
        $this->paths[] = $item->path;

        $this->assertSame($categoryA, (int) $item->category_id);
        $this->assertFalse($item->category->is(null));
    }

    public function test_add_media_page_and_product_form_expose_the_category_choice(): void
    {
        $this->actingAs($this->admin());

        $this->get(route('admin.media.create'))
            ->assertOk()
            ->assertSee('name="category_id"', false)
            ->assertSee('mediaCategory', false);

        $this->get(route('products.create'))
            ->assertOk()
            ->assertSee('category-field="#category_id"', false);
    }
}
