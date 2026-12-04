<?php

namespace Tests\Feature;

use App\Models\GeneralSetting;
use App\Models\LandingPage;
use App\Models\Template;
use App\Services\FacebookTrackingService;
use App\Services\TikTokTrackingService;
use App\Support\Consent;
use Cart;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

/**
 * Regression cover for the six tracking defects fixed on 2026-11-30.
 *
 * The upstream ad APIs are mocked here: this workspace has no live Meta or
 * TikTok tokens. What is real in these tests is the application path - the
 * request the controller builds, the event_id it forwards, the Blade payload
 * the browser receives, and the tracker gate the page prints.
 */
class TrackingDeduplicationFixesTest extends TestCase
{
    private array $settingsSnapshot = [];
    private array $createdProductIds = [];
    private array $createdLandingPageIds = [];
    private ?int $createdTemplateId = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);
        Cart::instance('shopping')->destroy();

        $this->settingsSnapshot = GeneralSetting::firstOrFail()->only([
            'tiktok_pixel_id',
            'tiktok_browser_tracking',
            'tiktok_server_side_tracking',
            'tiktok_test_mode',
        ]);
    }

    protected function tearDown(): void
    {
        Cart::instance('shopping')->destroy();

        if (!empty($this->settingsSnapshot)) {
            GeneralSetting::query()->update($this->settingsSnapshot);
        }

        if (!empty($this->createdLandingPageIds)) {
            LandingPage::query()->whereIn('id', $this->createdLandingPageIds)->delete();
        }

        if ($this->createdTemplateId !== null) {
            Template::query()->whereKey($this->createdTemplateId)->delete();
        }

        if (!empty($this->createdProductIds)) {
            DB::table('products')->whereIn('id', $this->createdProductIds)->delete();
        }

        Mockery::close();
        parent::tearDown();
    }

    public function test_add_to_cart_forwards_one_shared_event_id_to_both_services(): void
    {
        $product = $this->createBaseProduct();
        $sharedId = 'shared-add-' . Str::random(16);

        $facebookId = null;
        $facebook = Mockery::mock(FacebookTrackingService::class);
        $facebook->shouldReceive('isEnabled')->andReturn(true);
        $facebook->shouldReceive('sendAddToCartEvent')->once()
            ->withArgs(function ($productData, $userData, $eventId) use (&$facebookId, $product) {
                $facebookId = $eventId;

                return (int) ($productData['product_id'] ?? 0) === (int) $product->id
                    && (int) ($productData['quantity'] ?? 0) === 2;
            })
            ->andReturn(true);
        $this->app->instance(FacebookTrackingService::class, $facebook);

        $tiktokId = null;
        $tiktok = Mockery::mock(TikTokTrackingService::class);
        $tiktok->shouldReceive('isEnabled')->andReturn(true);
        $tiktok->shouldReceive('sendAddToCartEvent')->once()
            ->withArgs(function ($productData, $userData, $eventId) use (&$tiktokId, $product) {
                $tiktokId = $eventId;

                return (int) ($productData['product_id'] ?? 0) === (int) $product->id
                    && (int) ($productData['quantity'] ?? 0) === 2;
            })
            ->andReturn(true);
        $this->app->instance(TikTokTrackingService::class, $tiktok);

        $this->postJson('/cart/store', [
            'id' => $product->id,
            'qty' => 2,
            'tracking_event_id' => $sharedId,
        ])->assertOk()->assertJson(['success' => true]);

        $this->assertSame($sharedId, $facebookId, 'Meta CAPI did not receive the browser event_id.');
        $this->assertSame($sharedId, $tiktokId, 'TikTok Events API did not receive the browser event_id.');
    }

    public function test_checkout_shares_one_event_id_between_server_events_and_view(): void
    {
        $product = $this->createBaseProduct();
        $this->addToCart($product);

        $facebookId = null;
        $facebook = Mockery::mock(FacebookTrackingService::class);
        $facebook->shouldReceive('isEnabled')->andReturn(true);
        $facebook->shouldReceive('sendInitiateCheckoutEvent')->once()
            ->withArgs(function ($checkoutData, $userData, $eventId) use (&$facebookId) {
                $facebookId = $eventId;

                return !empty($eventId);
            })
            ->andReturn(true);
        $this->app->instance(FacebookTrackingService::class, $facebook);

        $tiktokId = null;
        $tiktok = Mockery::mock(TikTokTrackingService::class);
        $tiktok->shouldReceive('isEnabled')->andReturn(true);
        $tiktok->shouldReceive('sendInitiateCheckoutEvent')->once()
            ->withArgs(function ($checkoutData, $userData, $eventId) use (&$tiktokId) {
                $tiktokId = $eventId;

                return !empty($eventId);
            })
            ->andReturn(true);
        $this->app->instance(TikTokTrackingService::class, $tiktok);

        $response = $this->get('/customer/checkout');
        $response->assertOk();

        $this->assertNotNull($facebookId, 'Checkout did not mint an event_id for Meta.');
        $this->assertSame($facebookId, $tiktokId, 'Meta and TikTok got different checkout event ids.');

        // The same id must reach the browser half, or the platforms cannot
        // deduplicate the server event against the pixel event.
        $response->assertSee($facebookId, false);
    }

    public function test_tiktok_tracker_loads_when_browser_tracking_is_on_and_server_side_is_off(): void
    {
        GeneralSetting::query()->update([
            'tiktok_pixel_id' => 'TT-PIXEL-TEST',
            'tiktok_browser_tracking' => 1,
            'tiktok_server_side_tracking' => 0,
            'tiktok_test_mode' => 0,
        ]);

        $consent = json_encode([
            'analytics' => 'denied',
            'marketing' => 'granted',
            'v' => Consent::VERSION,
            'ts' => time(),
        ]);

        $response = $this->withUnencryptedCookie('consent', $consent)->get('/');
        $response->assertOk();

        $html = $response->getContent();

        $this->assertStringContainsString('tiktok-tracking.js', $html,
            'The TikTok tracker script is not printed when only browser tracking is enabled.');
        $this->assertStringContainsString('enabled: true', $html,
            'The TikTok tracker config does not mirror the browser switch.');
        $this->assertStringContainsString('serverSideEnabled: false', $html,
            'The TikTok tracker config does not mirror the server-side switch.');
    }

    public function test_direct_landing_page_gets_campaign_context(): void
    {
        $product = $this->createBaseProduct();
        $template = $this->landingTemplate();
        $slug = 'tracking-landing-' . Str::random(10);

        $page = LandingPage::create([
            'title' => 'Tracking Landing',
            'subtitle' => 'Tracking subtitle',
            'description' => 'Tracking description',
            'cta_text' => 'Order Now',
            'cta_link' => url('/'),
            'template_id' => $template->id,
            'slug' => $slug,
            'status' => true,
            'sort_order' => 1,
            'extra_fields' => [
                'product_id' => (int) $product->id,
                'price_current' => 499,
                'price_old' => 699,
            ],
        ]);

        $this->createdLandingPageIds[] = (int) $page->id;

        $response = $this->get('/landing-pages/' . $slug);
        $response->assertOk();

        // A direct landing page must expose its own attribution to the event
        // layer; without this block the layer skips ViewContent and Lead.
        $response->assertSee('window.__CAMPAIGN__', false);
        $response->assertSee('"product_id":' . (int) $product->id, false);
        $response->assertSee($slug, false);
    }

    private function landingTemplate(): Template
    {
        $template = Template::query()->firstOrCreate(
            ['view_name' => 'ht2'],
            [
                'name' => 'Premium Collection',
                'description' => 'Test template',
                'is_active' => true,
                'config' => ['landing_template' => 'ht2', 'enabled_variables' => []],
            ]
        );

        if ($template->wasRecentlyCreated) {
            $this->createdTemplateId = (int) $template->id;
        }

        return $template;
    }

    private function addToCart(object $product): void
    {
        Cart::instance('shopping')->add([
            'id' => $product->id,
            'name' => $product->name,
            'qty' => 1,
            'price' => (float) $product->new_price,
            'options' => [
                'image' => '',
                'old_price' => (int) $product->old_price,
                'slug' => $product->slug,
                'purchase_price' => (int) $product->purchase_price,
                'product_size' => '',
                'product_color' => '',
            ],
        ]);
    }

    private function createBaseProduct(array $overrides = []): object
    {
        $id = DB::table('products')->insertGetId(array_merge([
            'name' => 'Tracking Product ' . Str::random(6),
            'slug' => 'tracking-product-' . Str::random(8),
            'category_id' => 1,
            'brand_id' => null,
            'product_code' => 'TRK-' . strtoupper(Str::random(8)),
            'purchase_price' => 100,
            'old_price' => 150,
            'new_price' => 120,
            'meta_description' => null,
            'description' => null,
            'topsale' => null,
            'feature_product' => null,
            'campaign_id' => null,
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));

        $this->createdProductIds[] = (int) $id;

        return DB::table('products')->where('id', $id)->first();
    }
}
