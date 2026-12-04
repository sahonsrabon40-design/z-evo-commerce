<?php

namespace Tests\Feature;

use App\Models\User;
use Tests\TestCase;

/**
 * The admin Media shell added on top of the library: the Add Media page, the
 * Media / Watermark / Flash Sale sidebar submenus, the bulk-delete busy state
 * and the product main-image picker. These are read-only page checks; the
 * upload/delete behaviour itself stays in AdminMediaLibraryTest.
 */
class AdminMediaPageTest extends TestCase
{
    private function admin(): User
    {
        $admin = User::query()->whereHas('roles', fn ($q) => $q->where('name', 'Admin'))->first()
            ?? User::query()->first();

        $this->assertNotNull($admin, 'No admin user, so this test cannot authenticate.');

        return $admin;
    }

    public function test_add_media_page_has_the_upload_form_and_watermark_choice(): void
    {
        $response = $this->actingAs($this->admin())->get(route('admin.media.create'));

        $response->assertOk();
        $response->assertSee('data-busy-form', false);
        $response->assertSee('name="watermark"', false);
        $response->assertSee('name="files[]"', false);
    }

    public function test_library_page_links_to_add_media_and_uses_a_busy_bulk_form(): void
    {
        $response = $this->actingAs($this->admin())->get(route('admin.media.index'));

        $response->assertOk();
        $response->assertSee(route('admin.media.create'), false);
        $response->assertSee('data-busy-form', false);
        $response->assertSee('spinner-border', false);
        $response->assertDontSee('admin/media/upload', false);
        $response->assertDontSee('Click an image for its attachment details');
    }

    public function test_sidebar_has_media_children_and_arrow_submenus(): void
    {
        $response = $this->actingAs($this->admin())->get(route('admin.media.index'));

        $response->assertOk();
        $response->assertSee('data-menu="media"', false);
        $response->assertSee('data-menu="watermark"', false);
        $response->assertSee('data-menu="flash-sale"', false);
        $response->assertSee('Add Media');
    }

    public function test_product_create_offers_a_main_image_from_the_library(): void
    {
        $response = $this->actingAs($this->admin())->get(route('products.create'));

        $response->assertOk();
        $response->assertSee('main_media_id', false);
        $response->assertDontSee('Library images are appended to the product gallery');
    }
}
