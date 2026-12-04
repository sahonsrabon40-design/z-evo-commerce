<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Brian2694\Toastr\Facades\Toastr;
use App\Models\Category;
use App\Models\Subcategory;
use App\Models\Childcategory;
use App\Models\Product;
use App\Models\District;
use App\Models\Brand;
use App\Models\CreatePage;
use App\Models\Campaign;
use App\Models\Banner;
use App\Models\ShippingCharge;
use App\Models\Productcolor;
use App\Models\Productsize;
use App\Models\HomepageCollection;
use App\Models\Customer;
use App\Models\OrderDetails;
use App\Models\Payment;
use App\Models\Order;
use App\Models\Review;
use App\Models\PromoBanner;
use App\Models\FlashSale;
use App\Models\Service;
use App\Models\GeneralSetting;
use App\Services\CampaignPricing;
use App\Support\ShopFilterData;
use Illuminate\Support\Facades\DB;
use Session;
use Cart;
use Auth;

class FrontendController extends Controller
{
    private function applyProductListingSort($query, Request $request)
    {
        $sortBy = (string) $request->query('sort_by', '');

        // Sort on new_price, the column the /products route already sorts on
        // (routes/web.php) and the only selling price the products table has:
        // the columns are purchase_price, old_price and new_price. This used to
        // say 'price', which does not exist, so every price sort on the routes
        // below returned 500 instead of a sorted list - classic and modern
        // alike. latest/oldest sort on id, exactly like /products.
        if ($sortBy === 'price_htl') {
            return $query->orderBy('new_price', 'desc');
        }

        if ($sortBy === 'price_lth') {
            return $query->orderBy('new_price', 'asc');
        }

        if ($sortBy === 'latest') {
            return $query->orderBy('id', 'desc');
        }

        if ($sortBy === 'oldest') {
            return $query->orderBy('id', 'asc');
        }

        return $query;
    }

    /**
     * Sidebar data every catalog listing renders.
     *
     * /products built these inline in routes/web.php while category(), brand(),
     * the child-category and subcategory actions passed none of them, so the
     * modern sidebar on those routes displayed a category counter of 0 for a
     * category holding 9 products and gave the price slider a ceiling of
     * max="1". One definition keeps the numbers identical everywhere.
     *
     * sidecategories, brands, brandCounts and maxPrice are also supplied here.
     * shop-sidebar loops over all four, and because the partial falls back to
     * `?? collect()` an absent value renders no rows at all rather than
     * failing: the department list and the brand list came out blank instead
     * of showing the shop's own catalogue. Only categories and brands that
     * have at least one published product are listed, so a filter can never
     * offer a choice whose only outcome is "no results".
     */
    private function withListingSidebar(array $data): array
    {
        // The seven numbers live in App\Support\ShopFilterData, which the
        // sidebar/toolbar components also read. Keeping the queries there means
        // the panel renders the same counters whether the controller prepared
        // the route or the component had to fetch them itself.
        return array_merge($data, ShopFilterData::forListingSidebar());
    }

    public function campaign($slug)
    {
        $campaign = Campaign::with(['template', 'product.image', 'product.images', 'images'])
            ->where('slug', $slug)
            ->where('status', 1)
            ->firstOrFail();

        return $this->renderCampaign($campaign);
    }

    /**
     * Render one campaign with the same pricing/content contract as the public
     * page. Admin preview calls this directly so an inactive draft still opens.
     */
    public function renderCampaign(Campaign $campaign)
    {
        $generalsetting = GeneralSetting::first();
        $campaign->loadMissing(['template', 'product.image', 'product.images', 'images']);

        $templateView = null;
        if ($campaign->template && $campaign->template->view_name) {
            $templateView = 'templates.' . $campaign->template->view_name;
        }
        if (!$templateView || !view()->exists($templateView)) {
            abort(404, 'Template view not found');
        }

        $pricing = [
            'price' => optional($campaign->product)->new_price,
            'regular' => optional($campaign->product)->new_price,
            'source' => 'product',
            'reason' => null,
        ];
        if ($campaign->product) {
            $pricing = app(CampaignPricing::class)->resolve($campaign->product, null, $campaign);
        }
        $campaignActive = $pricing['source'] === 'campaign';

        $productModel = $campaign->product;
        $productImage = $productModel && $productModel->image
            ? preg_replace('~^public/~', '', (string) $productModel->image->image)
            : null;
        $gallery = $productModel
            ? $productModel->images->pluck('image')
                ->map(fn ($image) => preg_replace('~^public/~', '', (string) $image))
                ->filter()
                ->values()
                ->all()
            : [];

        $storedContent = is_array($campaign->extra_fields) ? $campaign->extra_fields : [];
        // A campaign-level gallery wins over the product gallery. Product rows
        // in this catalogue share one placeholder image, so the generated
        // campaign gallery is what keeps each landing design distinct.
        $campaignGallery = !empty($storedContent['gallery_images'])
            ? $storedContent['gallery_images']
            : $gallery;

        $extraFields = array_merge($storedContent, [
            'old_price' => $campaignActive
                ? $pricing['regular']
                : optional($campaign->product)->old_price,
            'new_price' => $campaignActive
                ? $pricing['price']
                : optional($campaign->product)->new_price,
            'campaign_id' => $campaign->id,
            'campaign_slug' => $campaign->slug,
            'campaign_name' => $campaign->name,
            'campaign_price' => $pricing['price'],
            'regular_price' => $pricing['regular'],
            'price_source' => $pricing['source'],
            'campaign_active' => $campaignActive,
            'product' => $productModel ? [
                'id' => $productModel->id,
                'name' => $productModel->name,
                'slug' => $productModel->slug,
                'description' => $productModel->description,
                'image' => $productImage,
                'images' => $gallery,
                'old_price' => $productModel->old_price,
                'new_price' => $productModel->new_price,
                'purchase_price' => $productModel->purchase_price,
                'stock' => $productModel->displayStockQuantity(),
                'pro_unit' => $productModel->pro_unit,
                'pro_video' => $productModel->pro_video,
                'meta_description' => $productModel->meta_description,
            ] : null,
            'gallery_images' => $campaignGallery,
            // The campaign window is authoritative; a stored date is only a
            // fallback for templates that show a countdown without an end date.
            'countdown_date' => $campaign->end_date
                ? $campaign->end_date->format('Y-m-d H:i:s')
                : ($storedContent['countdown_date'] ?? null),
            'contact_phone' => $storedContent['contact_phone']
                ?? ($campaign->phone ?? ($generalsetting->phone ?? null)),
            'product_id' => $campaign->product_id,
            'show_features' => (bool) $campaign->show_features,
            'show_benefits' => (bool) $campaign->show_benefits,
            'show_testimonials' => (bool) $campaign->show_testimonials,
            'show_faq' => (bool) $campaign->show_faq,
            'show_cta' => (bool) $campaign->show_cta,
        ]);

        $landingPage = (object) [
            'title' => $productModel->name ?? $campaign->name,
            'subtitle' => $campaign->short_description,
            'description' => $productModel->description ?? $campaign->description,
            'cta_text' => $campaign->hero_button_text ?? 'Order Now',
            'cta_link' => route('landing.order'),
            'image_url' => $productImage ?? $campaign->image_one,
            'extra_fields' => $extraFields,
        ];

        $campaignTracking = [
            'id' => (int) $campaign->id,
            'slug' => $campaign->slug,
            'name' => $campaign->name,
            'template' => $campaign->template->view_name ?? 'default',
            'product_id' => $campaign->product_id !== null ? (int) $campaign->product_id : null,
            'product_name' => $productModel->name ?? null,
            'price' => (float) $pricing['price'],
            'regular_price' => (float) $pricing['regular'],
            'price_source' => $pricing['source'],
            'campaign_active' => $campaignActive,
            'currency' => 'BDT',
        ];

        $tpl = \App\Support\LandingTemplateVars::make($landingPage, $campaign->template, $campaign);

        return view($templateView, compact('landingPage', 'campaign', 'campaignTracking', 'tpl'));
    }

    public function checkStock(Request $request)
    {
        $ids = (array) $request->input('variant', []);
        $ids = array_values(array_filter(array_map(function ($v) {
            $v = is_scalar($v) ? (string) $v : '';
            $v = trim($v);
            return ctype_digit($v) ? (int) $v : null;
        }, $ids), function ($v) {
            return $v !== null;
        }));

        if (count($ids) < 1) {
            return response()->json([
                'status' => 'error',
                'message' => 'Please select variants',
                'sku' => null,
            ]);
        }

        $idsSorted = $ids;
        sort($idsSorted);

        $productId = (int) $request->input('product_id', 0);
        if ($productId <= 0) {
            return response()->json([
                'status' => 'error',
                'message' => 'Invalid product',
                'sku' => null,
            ]);
        }

        $product = Product::where('status', 1)->where('id', $productId)->first();
        if (!$product) {
            return response()->json([
                'status' => 'error',
                'message' => 'Product not found',
                'sku' => null,
            ]);
        }

        $variants = DB::table('product_variants')
            ->where('product_id', $productId)
            ->where('status', 1)
            ->get(['id', 'sku', 'price_override', 'discount_price', 'image', 'attributes_json']);

        $matched = null;
        foreach ($variants as $v) {
            if (empty($v->attributes_json)) {
                continue;
            }
            $decoded = json_decode((string) $v->attributes_json, true);
            if (!is_array($decoded)) {
                continue;
            }
            $idsMap = $decoded['ids'] ?? null;
            if (!is_array($idsMap) || empty($idsMap)) {
                continue;
            }
            $variantIds = array_values(array_filter(array_map(function ($x) {
                return (is_numeric($x) ? (int) $x : null);
            }, $idsMap), function ($x) {
                return $x !== null;
            }));
            sort($variantIds);
            if ($variantIds === $idsSorted) {
                $matched = $v;
                break;
            }
        }

        if (!$matched) {
            return response()->json([
                'status' => 'error',
                'message' => 'Variant not available',
                'sku' => 'Not Available',
                'track_inventory' => true,
                'stock_quantity' => 0,
                'show_stock' => false,
                'price' => null,
                'formatted_price' => '<span>৳ ' . e($product->new_price ?? '') . '</span>',
            ]);
        }

        $stock = DB::table('variant_stocks')->where('variant_id', (int) $matched->id)->first(['available']);
        $available = (int) ($stock->available ?? 0);

        $reserved = (int) DB::table('inventory_reservations')
            ->where('variant_id', (int) $matched->id)
            ->where('expires_at', '>', now())
            ->sum('qty');
        $availableToPromise = max(0, $available - $reserved);

        $price = $matched->price_override !== null ? (float) $matched->price_override : (float) ($product->new_price ?? 0);

        /*
         * B10: a variant-level discount_price, when set and lower than the base
         * price, IS the selling price; the base price becomes the struck old
         * price (mirroring products.old_price -> products.new_price). Without
         * this the discount_price column was written but never read.
         */
        $variantDiscount = $matched->discount_price !== null && $matched->discount_price !== ''
            ? (float) $matched->discount_price
            : null;
        $basePrice = $price;
        if ($variantDiscount !== null && $variantDiscount < $price) {
            $price = $variantDiscount;
        }

        $oldOk = ($variantDiscount !== null && $variantDiscount < $basePrice)
            ? true
            : (!empty($product->old_price) && (float) $product->old_price > $price);
        $oldShown = ($variantDiscount !== null && $variantDiscount < $basePrice)
            ? $basePrice
            : (float) ($product->old_price ?? 0);
        $formatted = '৳ ' . $price;
        if ($oldOk) {
            $formatted .= ' <del>৳ ' . e($oldShown) . '</del>';
        }

        return response()->json([
            'status' => 'success',
            'message' => null,
            'sku' => $matched->sku,
            'track_inventory' => true,
            'stock_quantity' => $availableToPromise,
            'show_stock' => false,
            'price' => $price,
            'formatted_price' => $formatted,
        ]);
    }

/**
     * Resolve a whole variant in ONE request.
     *
     * The detail page used to need two round trips: products/{id}/variant-images
     * for the photo and products/check-stock for price and stock. Both resolved
     * the same variant separately, so the picture could arrive from one request
     * while the price came from another, and a shopper could momentarily see a
     * photo that did not belong to the price on screen. A variant is one thing:
     * photo, price, sku, stock and the chosen attribute values belong together,
     * so they are answered together here.
     *
     * Response shape:
     *   found false                  -> nothing matches this combination
     *   found true, variant { ... }  -> the complete bundle
     *
     * @param  int  $productId
     */
    public function variantDetail($productId, Request $request)
    {
        $productId = (int) $productId;

        // The storefront JS sends a JSON string (`[1,4]`), but a hand-written
        // URL may send real array syntax (`attribute_values[]=1&...`). Casting
        // an array to string raised "Array to string conversion" and returned a
        // 500 HTML page instead of JSON, so accept both shapes explicitly.
        $rawValues = $request->input('attribute_values', '[]');
        if (is_array($rawValues)) {
            $attributeValues = $rawValues;
        } else {
            $attributeValues = json_decode((string) $rawValues, true);
        }
        $attributeValues = is_array($attributeValues) ? $attributeValues : [];
        $attributeValues = array_values(array_filter(array_map(function ($v) {
            $v = is_scalar($v) ? (string) $v : '';
            $v = trim($v);

            return ctype_digit($v) ? (int) $v : null;
        }, $attributeValues), function ($v) {
            return $v !== null;
        }));

        $product = Product::where('status', 1)->where('id', $productId)->with('images')->first();
        if (! $product) {
            return response()->json(['found' => false, 'reason' => 'product_not_found']);
        }

        $basePrice = (float) ($product->new_price ?? 0);

        // No selection yet: answer with the product itself so the page can
        // fall back to the default variant without a second guess.
        if (count($attributeValues) < 1) {
            return response()->json([
                'found' => false,
                'reason' => 'no_selection',
                'product' => [
                    'image' => \App\Support\MediaPath::product($product),
                    'price' => $basePrice,
                    'sku' => (string) ($product->sku ?: ''),
                ],
            ]);
        }

        $wanted = $attributeValues;
        sort($wanted);

        $variants = DB::table('product_variants')
            ->where('product_id', $productId)
            ->where('status', 1)
            ->get(['id', 'sku', 'title', 'image', 'price_override', 'discount_price', 'attributes_json']);

        $matched = null;
        foreach ($variants as $v) {
            if (empty($v->attributes_json)) {
                continue;
            }
            $decoded = json_decode((string) $v->attributes_json, true);
            $idsMap = is_array($decoded) ? ($decoded['ids'] ?? null) : null;
            if (!is_array($idsMap) || empty($idsMap)) {
                continue;
            }
            $variantIds = array_values(array_filter(array_map(function ($x) {
                return is_numeric($x) ? (int) $x : null;
            }, $idsMap), function ($x) {
                return $x !== null;
            }));
            sort($variantIds);
            if ($variantIds === $wanted) {
                $matched = $v;
                break;
            }
        }

        if (!$matched) {
            return response()->json(['found' => false, 'reason' => 'combination_unavailable']);
        }

        $stock = DB::table('variant_stocks')->where('variant_id', (int) $matched->id)->first(['available']);
        $available = (int) ($stock->available ?? 0);

        $reserved = (int) DB::table('inventory_reservations')
            ->where('variant_id', (int) $matched->id)
            ->where('expires_at', '>', now())
            ->sum('qty');

        $availableToPromise = max(0, $available - $reserved);

        $basePriceVariant = $matched->price_override !== null && $matched->price_override !== ''
            ? (float) $matched->price_override
            : $basePrice;

        $price = $basePriceVariant;

        /*
         * B10: same discount rule as checkStock - a set discount_price lower
         * than the base becomes the selling price, and the base becomes the
         * struck old_price the JS renders. The variant's own old price wins
         * over the product-level one so the save badge is accurate per pick.
         */
        $variantDiscount = $matched->discount_price !== null && $matched->discount_price !== ''
            ? (float) $matched->discount_price
            : null;
        if ($variantDiscount !== null && $variantDiscount < $basePriceVariant) {
            $price = $variantDiscount;
        }

        $productOldPrice = (float) ($product->old_price ?? 0);
        $hasVariantSaving = $variantDiscount !== null && $variantDiscount < $basePriceVariant;
        $oldPrice = $hasVariantSaving ? $basePriceVariant : $productOldPrice;
        $hasSaving = $oldPrice > 0 && $oldPrice > $price;

        // Turn the stored attribute map back into labels the page can show on
        // the swatch ("Colour: Forest Green"), so a click can state the choice
        // in words and not only as a colour chip.
        $decoded = json_decode((string) $matched->attributes_json, true);
        $attrs = [];
        $ids = $decoded['ids'] ?? [];
        $labels = $decoded['attrs'] ?? [];
        if (is_array($ids)) {
            foreach ($ids as $slug => $valueId) {
                $value = DB::table('attribute_values')->where('id', (int) $valueId)->first();
                $attrs[] = [
                    'slug' => (string) $slug,
                    'label' => $value->value ?? ($labels[$slug] ?? ''),
                    'value_id' => (int) $valueId,
                ];
            }
        }

        // The price string is rendered here, with the struck old price, so the
        // storefront does not have to rebuild currency markup on the client.
        $formattedPrice = '৳ ' . $price;
        if ($hasSaving) {
            $formattedPrice .= ' <del>৳ ' . $oldPrice . '</del>';
        }

        $gallery = $this->variantGalleryPayload($product, $matched->image ? (string) $matched->image : null);

        return response()->json([
            'found' => true,
            'variant' => [
                'id' => (int) $matched->id,
                'sku' => $matched->sku,
                'title' => $matched->title,
                'image' => $matched->image
                    ? \App\Support\MediaPath::url($matched->image, 'product')
                    : \App\Support\MediaPath::product($product),
                'price' => $price,
                'old_price' => $hasSaving ? $oldPrice : null,
                'formatted_price' => $formattedPrice,
                'stock_quantity' => $availableToPromise,
                'in_stock' => $availableToPromise > 0,
                'attributes' => $attrs,
            ],
            // The gallery travels with the price and the stock, so one swatch
            // click is ONE request. Two calls meant the photo could land after
            // the price and briefly show a photo of one variant with the price
            // of another.
            'images' => $gallery['images'],
            'media_ids' => $gallery['media_ids'],
        ]);
    }

    /**
     * Build the gallery markup for one product/variant pair.
     *
     * variantDetail() and variantImages() must emit identical markup: the
     * storefront's xzoom initialiser binds to these ids and classes. One
     * builder keeps the two endpoints from drifting apart.
     *
     * @return array{images:string,media_ids:array<int,string>}
     */
    private function variantGalleryPayload(Product $product, ?string $variantImage): array
    {
        $mainImageRaw = $variantImage ?: (string) ($product->thumbnail_image ?? optional($product->image)->image ?? '');

        // MediaPath is the project's single rule for turning a stored image
        // value into a browser URL (bare filename, public path or remote CDN)
        // and for answering a missing file with the configured placeholder.
        $mainImageUrl = \App\Support\MediaPath::url($mainImageRaw !== '' ? $mainImageRaw : null, 'product');
        $mainImageOnError = "this.onerror=null;this.src='" . asset('uploads/default/no-image.png') . "';";

        $imagesHtml = '<div class="xzoom-container product-gallery">'
            . '<img class="xzoom5" id="xzoom-magnific" src="' . e($mainImageUrl) . '" xoriginal="' . e($mainImageUrl) . '" onerror="' . e($mainImageOnError) . '" width="600" height="600" style="width:100%;height:auto;aspect-ratio:1/1;object-fit:contain;" />'
            . '</div>';

        return [
            'images' => $imagesHtml,
            'media_ids' => [$variantImage ? md5($variantImage) : 'default'],
        ];
    }

    public function variantImages($productId, Request $request)
    {
        $productId = (int) $productId;
        $attributeValues = json_decode((string) $request->input('attribute_values', '[]'), true);
        $attributeValues = is_array($attributeValues) ? $attributeValues : [];
        $attributeValues = array_values(array_filter(array_map(function ($v) {
            $v = is_scalar($v) ? (string) $v : '';
            $v = trim($v);
            return ctype_digit($v) ? (int) $v : null;
        }, $attributeValues), function ($v) {
            return $v !== null;
        }));

        $product = Product::where('status', 1)->where('id', $productId)->with('images')->first();
        if (!$product) {
            return response()->json(['error' => true]);
        }

        if (count($attributeValues) < 1) {
            return response()->json(['error' => false] + $this->variantGalleryPayload($product, null));
        }

        $idsSorted = $attributeValues;
        sort($idsSorted);

        $variants = DB::table('product_variants')
            ->where('product_id', $productId)
            ->where('status', 1)
            ->get(['id', 'image', 'attributes_json']);

        $matchedImage = null;
        foreach ($variants as $v) {
            if (empty($v->attributes_json)) {
                continue;
            }
            $decoded = json_decode((string) $v->attributes_json, true);
            if (!is_array($decoded)) {
                continue;
            }
            $idsMap = $decoded['ids'] ?? null;
            if (!is_array($idsMap) || empty($idsMap)) {
                continue;
            }
            $variantIds = array_values(array_filter(array_map(function ($x) {
                return (is_numeric($x) ? (int) $x : null);
            }, $idsMap), function ($x) {
                return $x !== null;
            }));
            sort($variantIds);
            if ($variantIds === $idsSorted) {
                $matchedImage = $v->image ? (string) $v->image : null;
                break;
            }
        }

        return response()->json(['error' => false] + $this->variantGalleryPayload($product, $matchedImage));
    }

    /**
     * Areas belonging to a district, for the profile form's cascading
     * district -> area selects.
     *
     * The route (routes/web.php, name `districts`) has been declared for a
     * long time but this method was missing, so every call returned a 500 and
     * the area dropdown in the classic profile page could never repopulate.
     *
     * Response shape is { "<area_id>": "<area_name>", ... } because that is
     * what the caller has always built its <option> list from; keys are cast to
     * strings by json_encode, which is what the DOM wants.
     */
    public function districts(Request $request)
    {
        $district = trim((string) $request->query('id', ''));

        if ($district === '') {
            return response()->json([], 422);
        }

        $areas = District::where('district', $district)
            ->orderBy('area_name')
            ->get(['id', 'area_name']);

        $payload = [];

        foreach ($areas as $area) {
            $payload[$area->id] = (string) $area->area_name;
        }

        return response()->json($payload);
    }

    public function shipping_charge(Request $request)
    {
        $id = (int) $request->query('id', 0);
        if ($id <= 0) {
            return response()->json(['status' => false, 'message' => 'Invalid shipping area'], 422);
        }

        $charge = ShippingCharge::where('status', 1)->where('id', $id)->first();
        if (!$charge) {
            return response()->json(['status' => false, 'message' => 'Shipping area not found'], 404);
        }

        $amount = (float) ($charge->amount ?? 0);
        Session::put('shipping', $amount);

        return response()->json([
            'status' => true,
            'amount' => $amount,
            'label' => (string) ($charge->name ?? ''),
        ]);
    }

    public function homeSectionProducts(Request $request)
    {
        $section = (string) $request->query('section', '');
        $page = max(1, (int) $request->query('page', 1));
        $perPage = 15;
        $offset = ($page - 1) * $perPage;

        $query = null;
        $total = 0;

        if ($section === 'featured') {
            $query = Product::where(['status' => 1, 'feature_product' => 1])
                ->orderBy('id', 'desc');
            $total = (int) Product::where(['status' => 1, 'feature_product' => 1])->count();
        } elseif ($section === 'best_selling') {
            $query = Product::where(['status' => 1, 'topsale' => 1])
                ->orderBy('id', 'desc');
            $total = (int) Product::where(['status' => 1, 'topsale' => 1])->count();
        } elseif ($section === 'discount') {
            $query = Product::where('status', 1)
                ->whereNotNull('old_price')
                ->whereColumn('old_price', '>', 'new_price')
                ->orderBy('id', 'desc');
            $total = (int) Product::where('status', 1)
                ->whereNotNull('old_price')
                ->whereColumn('old_price', '>', 'new_price')
                ->count();
        } elseif ($section === 'recommended') {
            $query = Product::where(['status' => 1, 'is_recommended' => 1])
                ->orderBy('recommended_sort_order')
                ->orderBy('id', 'desc');
            $total = (int) Product::where(['status' => 1, 'is_recommended' => 1])->count();
        } else {
            return response()->json(['message' => 'Invalid section'], 422);
        }

        $products = $query
            ->with('image')
            ->withCount('reviews')
            ->withAvg('reviews', 'ratting')
            ->skip($offset)
            ->limit($perPage)
            ->get()
            ->each(function ($product) {
                $avg = (float)($product->reviews_avg_ratting ?? 0);
                $product->average_rating = (int)round($avg);
                $product->reviews_count = (int)($product->reviews_count ?? 0);
            });

        // Fallback to general products when section is empty (same behavior as homepage)
        if ($products->isEmpty() && $section !== 'discount') {
            $products = Product::where('status', 1)
                ->with('image')
                ->withCount('reviews')
                ->withAvg('reviews', 'ratting')
                ->orderBy('id', 'desc')
                ->skip($offset)
                ->limit($perPage)
                ->get()
                ->each(function ($product) {
                    $avg = (float)($product->reviews_avg_ratting ?? 0);
                    $product->average_rating = (int)round($avg);
                    $product->reviews_count = (int)($product->reviews_count ?? 0);
                });

            $total = (int) Product::where('status', 1)->count();
        }

        $hasPrev = $page > 1;
        $hasNext = ($offset + $perPage) < $total;

        // The AJAX page renders the same card partials as the first page, so
        // it must carry the same batched stock attributes or pagination would
        // silently fall back to per-card queries.
        $this->attachHomeStockAvailability($products);

        $view = $section === 'recommended'
            ? 'frontend.sections.partials._recommended-product-cards'
            : 'frontend.sections.partials._home-product-cards';

        $html = view($view, ['products' => $products])->render();

        return response()->json([
            'html' => $html,
            'page' => $page,
            'hasPrev' => $hasPrev,
            'hasNext' => $hasNext,
        ]);
    }

    /**
     * AJAX quick-view modal — route name `quickview` (GET /quick-view?id=N).
     *
     * The storefront ($(".quick_view") click handler in
     * frontend/layouts/master.blade.php) injects whatever comes back straight
     * into #custom-modal, so this MUST return HTML, never JSON.
     *
     * The partial expects $data to be a Product exposing image / category /
     * brand / reviews_count. The route existed with no method behind it, so
     * every quick-view click used to 500.
     */
    public function quickview(Request $request)
    {
        $id = $request->input('id');

        if (!$id) {
            return response('', 204);
        }

        $data = Product::where('status', 1)
            ->with(['image', 'category', 'brand'])
            ->withCount('reviews')
            ->find($id);

        if (!$data) {
            return response('', 204);
        }

        return view('frontend.layouts.ajax.quickview', compact('data'));
    }

    /**
     * Read-only CMS page — route name `page` (GET /page/{slug}).
     *
     * Content comes from the `create_pages` table the admin already manages.
     * `$cmnmenu` is shared globally by AppServiceProvider, so only $page is
     * passed. The route also existed with no method, so every page link 500'd.
     */
    public function page($slug)
    {
        $page = CreatePage::where('status', 1)->where('slug', $slug)->first();

        if (!$page) {
            abort(404);
        }

        $seoModel = $page;
        return view('frontend.pages.page', compact('page', 'seoModel'));
    }

    /**
     * Attach variant_count / available_to_promise to a set of Product models
     * in two queries, so home-page cards do not each hit the database.
     */
    private function attachHomeStockAvailability($products): void
    {
        $ids = $products->pluck('id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($ids === []) {
            return;
        }

        $rows = DB::table('product_variants as v')
            ->leftJoin('variant_stocks as s', 's.variant_id', '=', 'v.id')
            ->whereIn('v.product_id', $ids)
            ->where('v.status', 1)
            ->groupBy('v.product_id')
            ->select('v.product_id')
            ->selectRaw('COUNT(*) as variant_count')
            ->selectRaw('COUNT(s.variant_id) as stock_rows')
            ->selectRaw('COALESCE(SUM(GREATEST(COALESCE(s.available, 0) - COALESCE(s.reserved, 0), 0)), 0) as qty')
            ->get()
            ->keyBy('product_id');

        $reserved = collect();
        if (DB::getSchemaBuilder()->hasTable('inventory_reservations')) {
            $reserved = DB::table('inventory_reservations as r')
                ->join('product_variants as v', 'v.id', '=', 'r.variant_id')
                ->whereIn('v.product_id', $ids)
                ->where('v.status', 1)
                ->where('r.expires_at', '>', now())
                ->groupBy('v.product_id')
                ->select('v.product_id')
                ->selectRaw('SUM(r.qty) as qty')
                ->pluck('qty', 'v.product_id');
        }

        foreach ($products as $product) {
            $id = (int) $product->id;
            $row = $rows->get($id);
            $hasVariants = $row && (int) $row->variant_count > 0;

            $product->setAttribute('has_variants', (bool) $hasVariants);

            if (!$hasVariants || (int) $row->stock_rows === 0) {
                // No variant projection: there is no stock to promise.
                $product->setAttribute('available_to_promise', 0);
                continue;
            }

            $available = (int) $row->qty - (int) ($reserved[$id] ?? 0);
            $product->setAttribute('available_to_promise', max(0, $available));
        }
    }

    public function index()
    {
        // return "Welcome to Kenakatar.com";
        $frontcategory = Category::where(['status' => 1])
            ->select('id', 'name', 'image', 'slug', 'status')
            ->get();

        $sliders = Banner::where(['status' => 1, 'category_id' => 1])
            ->select('id', 'image', 'video', 'media_type', 'link', 'title')
            ->get();

        $sliderbottomads = Banner::where(['status' => 1, 'category_id' => 5])
            ->select('id', 'image', 'link')
            ->limit(3)
            ->get();

        $footertopads = Banner::where(['status' => 1, 'category_id' => 6])
            ->select('id', 'image', 'link')
            ->limit(2)
            ->get();

        $hotdeal_top = Product::where(['status' => 1, 'topsale' => 1])
            ->orderBy('id', 'DESC')
            ->with('image', 'prosizes', 'procolors')
            ->limit(12)
            ->get();
        // return $hotdeal_top;

        $hotdeal_bottom = Product::where(['status' => 1, 'topsale' => 1])
            ->select('id', 'name', 'slug', 'new_price', 'old_price')
            ->skip(12)
            ->limit(12)
            ->get();

        $homeproducts = Category::where('status', 1)
            ->where(function ($q) {
                $q->where('front_view', 1)->orWhere('home_page', 1);
            })
            ->orderBy('id', 'ASC')
            ->with(['products', 'products.image', 'products.prosizes', 'products.procolors'])
            ->get()
            ->map(function ($query) {
                $query->setRelation('products', $query->products->take(12));
                return $query;
            });

        $zombie_products = Product::where('status', 1)
            ->with('image', 'prosizes', 'procolors')
            ->orderBy('id', 'DESC')
            ->limit(12)
            ->get();

        $brands = Brand::where('status', 1)->get();

        // One stock query for every card on the home page. Without the batch,
        // each card's isInStock() would run its own variant + reservation
        // queries - up to a few hundred round trips on this grid.
        $homeProductPool = collect($hotdeal_top)
            ->concat($zombie_products)
            ->concat($homeproducts->flatMap(fn ($category) => $category->products ?? collect()))
            ->filter(fn ($product) => !empty($product->id))
            ->unique('id')
            ->values();

        $this->attachHomeStockAvailability($homeProductPool);

        $generalsetting = \App\Models\GeneralSetting::first();

        return view('frontend.pages.index', compact('sliders', 'frontcategory', 'hotdeal_top', 'hotdeal_bottom', 'homeproducts', 'zombie_products', 'sliderbottomads', 'footertopads', 'brands', 'generalsetting'));
    }

    public function frontendHome()
    {
        $banners = Banner::where(['status' => 1, 'category_id' => 1])
            ->select('id', 'image', 'video', 'media_type', 'link', 'title')
            ->get();

        $homePerPage = 15;
        $featuredPage = max(1, (int) request()->query('featured_page', 1));
        $bestSellingPage = max(1, (int) request()->query('best_selling_page', 1));
        $discountPage = max(1, (int) request()->query('discount_page', 1));
        $recommendedPage = max(1, (int) request()->query('recommended_page', 1));

        // The count is rendered on every category card. Without withCount the
        // card falls back to "Browse Collection", or the view has to query per
        // card - neither is acceptable on the busiest page of the shop.
        $featured_categories = Category::where('status', 1)
            ->select('id', 'name', 'slug', 'image')
            ->withCount('products')
            ->orderBy('id', 'desc')
            ->limit(12)
            ->get();

        /*
         * Six category rails used to mean six product queries. One query for
         * all six categories, grouped in PHP, is the same result with a fixed
         * query count instead of one that grows with the category limit.
         */
        $homeCategories = Category::where('status', 1)
            ->select('id', 'name', 'slug')
            ->orderBy('id', 'desc')
            ->limit(6)
            ->get();

        $homeCategoryProducts = $homeCategories->isEmpty()
            ? collect()
            : Product::where('status', 1)
                ->whereIn('category_id', $homeCategories->pluck('id'))
                ->with('image')
                ->withCount('reviews')
                ->withAvg('reviews', 'ratting')
                ->orderBy('id', 'desc')
                ->get()
                ->groupBy('category_id');

        $homeCategoryCollections = $homeCategories
            ->map(function ($category) use ($homeCategoryProducts) {
                $products = ($homeCategoryProducts->get($category->id) ?? collect())
                    ->take(12)
                    ->each(function ($product) {
                        $avg = (float)($product->reviews_avg_ratting ?? 0);
                        $product->average_rating = (int)round($avg);
                        $product->reviews_count = (int)($product->reviews_count ?? 0);
                    });

                return [
                    'title' => $category->name,
                    'slug' => $category->slug,
                    'products' => $products,
                ];
            })
            ->values();

        /*
         * Homepage collections had the same N+1 shape: one product query per
         * row. Two queries now cover every case - one for the categories the
         * collections point at, one latest-products query for the uncategorised
         * rows - and each collection slices its own limit in memory.
         */
        $homepageCollections = HomepageCollection::with('category')
            ->where('status', 1)
            ->orderBy('sort_order')
            ->orderBy('id', 'desc')
            ->get();

        $collectionCategoryIds = $homepageCollections
            ->pluck('category_id')
            ->filter()
            ->unique()
            ->values();

        $collectionProductsByCategory = $collectionCategoryIds->isEmpty()
            ? collect()
            : Product::where('status', 1)
                ->whereIn('category_id', $collectionCategoryIds)
                ->with('image')
                ->orderBy('id', 'desc')
                ->get()
                ->groupBy('category_id');

        $collectionMaxLimit = max(1, (int) $homepageCollections->max('product_limit'));

        $latestCollectionProducts = $homepageCollections->contains(fn ($collection) => ! $collection->category_id)
            ? Product::where('status', 1)
                ->with('image')
                ->orderBy('id', 'desc')
                ->limit($collectionMaxLimit)
                ->get()
            : collect();

        $collections = $homepageCollections->map(function ($collection) use ($collectionProductsByCategory, $latestCollectionProducts) {
            $limit = max(1, (int) ($collection->product_limit ?? 12));

            $products = $collection->category_id
                ? ($collectionProductsByCategory->get($collection->category_id) ?? collect())
                : $latestCollectionProducts;

            $products = $products->take($limit)->values();

            return [
                'title' => $collection->title,
                'banner_image' => $collection->banner_image,
                'products' => $products,
                'groups' => $products->chunk(2)->values(),
            ];
        });

        $featuredOffset = ($featuredPage - 1) * $homePerPage;
        $featured_products = Product::where(['status' => 1, 'feature_product' => 1])
            ->with('image')
            ->withCount('reviews')
            ->withAvg('reviews', 'ratting')
            ->orderBy('id', 'desc')
            ->skip($featuredOffset)
            ->limit($homePerPage)
            ->get()
            ->each(function ($product) {
                $avg = (float)($product->reviews_avg_ratting ?? 0);
                $product->average_rating = (int)round($avg);
                $product->reviews_count = (int)($product->reviews_count ?? 0);
            });

        $featuredTotal = (int) Product::where(['status' => 1, 'feature_product' => 1])->count();
        $featuredHasPrev = $featuredPage > 1;
        $featuredHasNext = ($featuredOffset + $homePerPage) < $featuredTotal;

        if ($featured_products->isEmpty()) {
            $featured_products = Product::where('status', 1)
                ->with('image')
                ->withCount('reviews')
                ->withAvg('reviews', 'ratting')
                ->orderBy('id', 'desc')
                ->skip($featuredOffset)
                ->limit($homePerPage)
                ->get()
                ->each(function ($product) {
                    $avg = (float)($product->reviews_avg_ratting ?? 0);
                    $product->average_rating = (int)round($avg);
                    $product->reviews_count = (int)($product->reviews_count ?? 0);
                });

            $featuredTotal = (int) Product::where('status', 1)->count();
            $featuredHasPrev = $featuredPage > 1;
            $featuredHasNext = ($featuredOffset + $homePerPage) < $featuredTotal;
        }

        $bestSellingOffset = ($bestSellingPage - 1) * $homePerPage;
        $best_selling_products = Product::where(['status' => 1, 'topsale' => 1])
            ->with('image')
            ->withCount('reviews')
            ->withAvg('reviews', 'ratting')
            ->orderBy('id', 'desc')
            ->skip($bestSellingOffset)
            ->limit($homePerPage)
            ->get()
            ->each(function ($product) {
                $avg = (float)($product->reviews_avg_ratting ?? 0);
                $product->average_rating = (int)round($avg);
                $product->reviews_count = (int)($product->reviews_count ?? 0);
            });

        $bestSellingTotal = (int) Product::where(['status' => 1, 'topsale' => 1])->count();
        $bestSellingHasPrev = $bestSellingPage > 1;
        $bestSellingHasNext = ($bestSellingOffset + $homePerPage) < $bestSellingTotal;

        $discountOffset = ($discountPage - 1) * $homePerPage;
        $discount_products = Product::where('status', 1)
            ->whereNotNull('old_price')
            ->whereColumn('old_price', '>', 'new_price')
            ->with('image')
            ->withCount('reviews')
            ->withAvg('reviews', 'ratting')
            ->orderBy('id', 'desc')
            ->skip($discountOffset)
            ->limit($homePerPage)
            ->get()
            ->each(function ($product) {
                $avg = (float)($product->reviews_avg_ratting ?? 0);
                $product->average_rating = (int)round($avg);
                $product->reviews_count = (int)($product->reviews_count ?? 0);
            });

        $discountTotal = (int) Product::where('status', 1)
            ->whereNotNull('old_price')
            ->whereColumn('old_price', '>', 'new_price')
            ->count();
        $discountHasPrev = $discountPage > 1;
        $discountHasNext = ($discountOffset + $homePerPage) < $discountTotal;

        $featured_brands = Brand::where('status', 1)
            ->select('id', 'name', 'slug', 'image')
            ->orderBy('id', 'desc')
            ->limit(12)
            ->get();

        $winter_sale_title = 'Winter Sale';
        $winter_sale_starts_at = null;
        $winter_sale_ends_at = null;
        $winter_sale_banner_url = 'javascript:void(0)';
        $winter_sale_banner_image = 'assets/images/frontend/banner/673099d36f6e71731238355.png';
        $winter_sale_products = $featured_products->take(10)->chunk(2)->values();

        // Dynamic flash sale: prefer currently running, otherwise show next upcoming active flash sale
        $flash_sale = FlashSale::running()
            ->with(['products.image'])
            ->first();

        if (!$flash_sale) {
            $flash_sale = FlashSale::active()
                ->where('start_time', '>', now())
                ->with(['products.image'])
                ->orderBy('start_time')
                ->first();
        }

        $flash_sale_products = $flash_sale ? $flash_sale->products : collect();

        // Dynamic promo banners
        $promo_banners = PromoBanner::active()
            ->ordered()
            ->limit(3)
            ->get();

        // Services section data
        $services = Service::active()
            ->ordered()
            ->get();

        $generalsetting = GeneralSetting::first();

        $recommendedOffset = ($recommendedPage - 1) * $homePerPage;
        $recommended_products = Product::where(['status' => 1, 'is_recommended' => 1])
            ->with('image')
            ->withCount('reviews')
            ->withAvg('reviews', 'ratting')
            ->orderBy('recommended_sort_order')
            ->orderBy('id', 'desc')
            ->skip($recommendedOffset)
            ->limit($homePerPage)
            ->get()
            ->each(function ($product) {
                $avg = (float)($product->reviews_avg_ratting ?? 0);
                $product->average_rating = (int)round($avg);
                $product->reviews_count = (int)($product->reviews_count ?? 0);
            });

        $recommendedTotal = (int) Product::where(['status' => 1, 'is_recommended' => 1])->count();
        $recommendedHasPrev = $recommendedPage > 1;
        $recommendedHasNext = ($recommendedOffset + $homePerPage) < $recommendedTotal;

        if ($recommended_products->isEmpty()) {
            $recommended_products = Product::where('status', 1)
                ->with('image')
                ->withCount('reviews')
                ->withAvg('reviews', 'ratting')
                ->orderBy('id', 'desc')
                ->skip($recommendedOffset)
                ->limit($homePerPage)
                ->get()
                ->each(function ($product) {
                    $avg = (float)($product->reviews_avg_ratting ?? 0);
                    $product->average_rating = (int)round($avg);
                    $product->reviews_count = (int)($product->reviews_count ?? 0);
                });

            $recommendedTotal = (int) Product::where('status', 1)->count();
            $recommendedHasPrev = $recommendedPage > 1;
            $recommendedHasNext = ($recommendedOffset + $homePerPage) < $recommendedTotal;
        }

        $sections = [
            'hero' => [
                'show' => (int)($generalsetting->home_hero_section ?? 1) === 1,
                'title' => (string)($generalsetting->home_hero_title ?? ''),
            ],
            'promo' => [
                'show' => (int)($generalsetting->home_promo_section ?? 1) === 1,
                'title' => (string)($generalsetting->home_promo_title ?? 'Promo Banners'),
            ],
            'recommended' => [
                'show' => (int)($generalsetting->home_recommended_section ?? 1) === 1,
                'title' => (string)($generalsetting->home_recommended_title ?? 'Recommended'),
            ],
            'category' => [
                'show' => (int)($generalsetting->home_category_section ?? ($generalsetting->home_page_top_categories_section ?? 1)) === 1,
                'title' => (string)($generalsetting->home_category_title ?? 'Categories'),
            ],
            'featured' => [
                'show' => (int)($generalsetting->home_featured_section ?? 1) === 1,
                'title' => (string)($generalsetting->home_featured_title ?? 'Featured Products'),
            ],
            'best_selling' => [
                'show' => (int)($generalsetting->home_best_selling_section ?? 1) === 1,
                'title' => (string)($generalsetting->home_best_selling_title ?? 'Best Selling Products'),
            ],
            'discount_products' => [
                'show' => (int)($generalsetting->home_discount_products_section ?? 1) === 1,
                'title' => (string)($generalsetting->home_discount_products_title ?? 'Discount Products'),
            ],
            'collections' => [
                'show' => (int)($generalsetting->home_collections_section ?? 1) === 1,
                'title' => (string)($generalsetting->home_collections_title ?? 'Collections'),
            ],
            'brands' => [
                'show' => (int)($generalsetting->home_brands_section ?? 1) === 1,
                'title' => (string)($generalsetting->home_brands_title ?? 'Top Brands'),
            ],
            'service' => [
                'show' => (int)($generalsetting->home_service_section ?? 1) === 1,
                'title' => (string)($generalsetting->home_service_title ?? 'Service'),
            ],
            'flash_sale' => [
                'show' => (int)($generalsetting->home_flash_sale_section ?? 1) === 1,
                'title' => (string)($generalsetting->home_flash_sale_title ?? 'FLASH SALE'),
            ],
            'footer' => [
                'show' => (int)($generalsetting->home_footer_section ?? 1) === 1,
                'title' => (string)($generalsetting->home_footer_title ?? ''),
            ],
        ];

        // Approved customer reviews, richest first. Short test rows such as
        // "hmm" or "555" are filtered out so the home page never publishes
        // meaningless quotes; when nothing survives the testimonials section
        // simply hides itself in the view.
        $testimonials = Review::with('product:id,slug,name')
            ->where('status', 'active')
            ->whereNotNull('review')
            ->whereRaw('CHAR_LENGTH(TRIM(review)) >= 20')
            ->orderByDesc('ratting')
            ->orderByDesc('id')
            ->limit(6)
            ->get();

        /*
         * Community events are CMS content, not template copy.
         *
         * The old section hardcoded three grocery events ("Farmers Market
         * Day", "Organic Harvest Fest", ...) with relative dates, so every
         * shop that installed the theme advertised a farm it did not run.
         * Campaigns are the existing CMS entity with a title, image, dates and
         * a public URL; when none are live the section hides itself.
         */
        $homeEvents = Campaign::query()
            ->where('status', 1)
            ->where(function ($query) {
                $query->whereNull('end_date')
                    ->orWhereDate('end_date', '>=', now()->toDateString());
            })
            ->orderByRaw('COALESCE(start_date, date) ASC')
            ->orderBy('id')
            ->limit(9)
            ->get([
                'id', 'name', 'slug', 'date', 'start_date', 'end_date',
                'short_description', 'campaign_type', 'image_one', 'hero_button_text',
            ]);

        // The classic name is served and the registry decides which set
        // answers: ThemeViewFinder -> FrontendTheme::resolve() rewrites it to
        // frontend.fm.pages.home when modern is active/previewing, and keeps
        // frontend.home otherwise. Never hardcode an fm* view name here: that
        // would bypass the theme switch (preview/save would not affect `/`).
        // Both views read the same variables ($sections, the product rails,
        // $banners, the collections and the brands) - frontend.home guards
        // every section with isset()/?? true, so both render from this data.
        //
        // One availability batch for every rail. Each card asks isInStock()
        // twice (badge + action); without the batch that is two variant
        // aggregate queries and one reservation query per card, on the
        // busiest page of the shop.
        $homeRailProducts = collect()
            ->concat($featured_products)
            ->concat($best_selling_products)
            ->concat($discount_products)
            ->concat($recommended_products)
            ->concat($flash_sale_products)
            ->concat($collections->flatMap(fn ($collection) => $collection['products'] ?? collect()))
            ->concat($homeCategoryCollections->flatMap(fn ($collection) => $collection['products'] ?? collect()))
            ->filter(fn ($product) => is_object($product) && (int) ($product->id ?? 0) > 0)
            ->unique('id')
            ->values();

        $this->attachHomeStockAvailability($homeRailProducts);

        return view('frontend.home', compact(
            'collections',
            'homeCategoryCollections',
            'banners',
            'featured_categories',
            'featured_products',
            'best_selling_products',
            'discount_products',
            'featured_brands',
            'recommended_products',
            'homePerPage',
            'featuredPage',
            'featuredHasPrev',
            'featuredHasNext',
            'bestSellingPage',
            'bestSellingHasPrev',
            'bestSellingHasNext',
            'discountPage',
            'discountHasPrev',
            'discountHasNext',
            'recommendedPage',
            'recommendedHasPrev',
            'recommendedHasNext',
            'sections',
            'winter_sale_title',
            'winter_sale_starts_at',
            'winter_sale_ends_at',
            'winter_sale_banner_url',
            'winter_sale_banner_image',
            'winter_sale_products',
            'flash_sale',
            'flash_sale_products',
            'promo_banners',
            'services',
            'testimonials',
            'homeEvents',
            'generalsetting'
        ));
    }

    public function campaigns()
    {
        $campaigns = Campaign::where('status', 1)
            ->orderBy('sort_order', 'asc')
            ->get();

        return view('frontend.pages.campaigns', compact('campaigns'));
    }

    public function contact(Request $request)
    {
        $generalsetting = GeneralSetting::first();
        return view('frontend.pages.contact', compact('generalsetting'));
    }

    public function category($slug, Request $request)
    {
        $generalsetting = GeneralSetting::first();

        $rawSlug = trim(urldecode((string) $slug));
        $normalizedSlug = trim(str_replace(',', '', $rawSlug));

        $category = Category::where('status', 1)
            ->where(function ($query) use ($slug, $normalizedSlug) {
                $query->where('slug', $slug)
                    ->orWhere('slug', $normalizedSlug);
                if (is_numeric($slug)) {
                    $query->orWhere('id', (int) $slug);
                }
            })
            ->first();

        $productsQuery = Product::where('status', 1)
            ->with('image')
            ->withCount('reviews');

        $pageTitle = 'Products';

        if ($category) {
            $productsQuery->where('category_id', $category->id);
            $pageTitle = (string) ($category->name ?? 'Products');
        } else {
            $subcategory = Subcategory::where('status', 1)
                ->where(function ($query) use ($slug, $normalizedSlug) {
                    $query->where('slug', $slug)
                        ->orWhere('slug', $normalizedSlug);
                    if (is_numeric($slug)) {
                        $query->orWhere('id', (int) $slug);
                    }
                })
                ->first();

            if ($subcategory) {
                $productsQuery->where('subcategory_id', $subcategory->id);
                $pageTitle = (string) ($subcategory->subcategoryName ?? 'Products');
            } else {
                $childcategory = Childcategory::where('status', 1)
                    ->where(function ($query) use ($slug, $normalizedSlug) {
                        $query->where('slug', $slug)
                            ->orWhere('slug', $normalizedSlug);
                        if (is_numeric($slug)) {
                            $query->orWhere('id', (int) $slug);
                        }
                    })
                    ->firstOrFail();

                $productsQuery->where('childcategory_id', $childcategory->id);
                $pageTitle = (string) ($childcategory->childcategoryName ?? 'Products');
            }
        }

        $productsQuery = $this->applyProductListingSort($productsQuery, $request);
        $products = $productsQuery->paginate((int) $request->get('per_page', 24))->appends($request->query());
        $metaDescription = 'Browse ' . $pageTitle;

        $seoModel = $category ?? $subcategory ?? $childcategory ?? null;
        return view('frontend.pages.products', $this->withListingSidebar(compact('generalsetting', 'products', 'pageTitle', 'metaDescription', 'seoModel')));
    }

    public function subcategory($slug, Request $request)
    {
        $generalsetting = GeneralSetting::first();

        $rawSlug = trim(urldecode((string) $slug));
        $normalizedSlug = trim(str_replace(',', '', $rawSlug));

        $subcategory = Subcategory::where('status', 1)
            ->where(function ($query) use ($slug, $normalizedSlug) {
                $query->where('slug', $slug)
                    ->orWhere('slug', $normalizedSlug);
                if (is_numeric($slug)) {
                    $query->orWhere('id', (int) $slug);
                }
            })
            ->firstOrFail();

        $productsQuery = Product::where('status', 1)
            ->where('subcategory_id', $subcategory->id)
            ->with('image')
            ->withCount('reviews');

        $productsQuery = $this->applyProductListingSort($productsQuery, $request);
        $products = $productsQuery->paginate((int) $request->get('per_page', 24))->appends($request->query());

        $pageTitle = (string) ($subcategory->subcategoryName ?? 'Products');
        $metaDescription = 'Browse ' . $pageTitle;

        $seoModel = $subcategory;
        return view('frontend.pages.products', $this->withListingSidebar(compact('generalsetting', 'products', 'pageTitle', 'metaDescription', 'seoModel')));
    }

    public function products($slug, Request $request)
    {
        $generalsetting = GeneralSetting::first();

        $rawSlug = trim(urldecode((string) $slug));
        $normalizedSlug = trim(str_replace(',', '', $rawSlug));

        $childcategory = Childcategory::where('status', 1)
            ->where(function ($query) use ($slug, $normalizedSlug) {
                $query->where('slug', $slug)
                    ->orWhere('slug', $normalizedSlug);
                if (is_numeric($slug)) {
                    $query->orWhere('id', (int) $slug);
                }
            })
            ->firstOrFail();

        $productsQuery = Product::where('status', 1)
            ->where('childcategory_id', $childcategory->id)
            ->with('image')
            ->withCount('reviews');

        $productsQuery = $this->applyProductListingSort($productsQuery, $request);
        $products = $productsQuery->paginate((int) $request->get('per_page', 24))->appends($request->query());

        $pageTitle = (string) ($childcategory->childcategoryName ?? 'Products');
        $metaDescription = 'Browse ' . $pageTitle;

        $seoModel = $childcategory;
        return view('frontend.pages.products', $this->withListingSidebar(compact('generalsetting', 'products', 'pageTitle', 'metaDescription', 'seoModel')));
    }

    public function brand($slug, Request $request)
    {
        $generalsetting = GeneralSetting::first();

        $rawSlug = trim(urldecode((string) $slug));
        $normalizedSlug = trim(str_replace(',', '', $rawSlug));

        $brand = Brand::where('status', 1)
            ->where(function ($query) use ($slug, $normalizedSlug) {
                $query->where('slug', $slug)
                    ->orWhere('slug', $normalizedSlug);
                if (is_numeric($slug)) {
                    $query->orWhere('id', (int) $slug);
                }
            })
            ->firstOrFail();

        $productsQuery = Product::where('status', 1)
            ->where('brand_id', $brand->id)
            ->with('image')
            ->withCount('reviews');

        $productsQuery = $this->applyProductListingSort($productsQuery, $request);
        $products = $productsQuery->paginate((int) $request->get('per_page', 24))->appends($request->query());

        $pageTitle = (string) ($brand->name ?? 'Products');
        $metaDescription = 'Browse ' . $pageTitle;

        $seoModel = $brand;
        return view('frontend.pages.products', $this->withListingSidebar(compact('generalsetting', 'products', 'pageTitle', 'metaDescription', 'seoModel')));
    }

    public function details($id)
    {
        $generalsetting = GeneralSetting::first();

        $product = Product::where('status', 1)
            ->where(function ($query) use ($id) {
                $query->where('id', $id)->orWhere('slug', $id);
            })
            ->with([
                'image',
                'images',
                'prosizes.size',
                'procolors.color',
                'reviews.customer',
                'category',
                'subcategory',
                'childcategory',
            ])
            ->withCount('reviews')
            ->firstOrFail();

        $normalizeMediaPath = function ($path) {
            $path = preg_replace('~^public/~', '', (string) $path);
            return ltrim((string) $path, '/');
        };

        $productImages = $product->images ? $product->images->pluck('image')->filter()->values()->all() : [];
        $product_images = array_values(array_filter(array_map($normalizeMediaPath, $productImages)));

        $product_thumbs = array_map(function ($img) {
            $img = (string) $img;
            return [
                'id' => md5($img),
                'full' => $img,
                'thumb' => $img,
            ];
        }, $product_images);

        $product_categories = [];
        if ($product->category) {
            $product_categories[] = [
                'name' => $product->category->name,
                'url' => route('category', $product->category->slug),
            ];
        }
        if ($product->subcategory) {
            $product_categories[] = [
                'name' => $product->subcategory->subcategoryName,
                'url' => route('subcategory', $product->subcategory->slug),
            ];
        }
        if ($product->childcategory) {
            $product_categories[] = [
                'name' => $product->childcategory->childcategoryName,
                'url' => route('products', $product->childcategory->slug),
            ];
        }

        $product_videos = [];
        foreach ($product_images as $img) {
            if (str_ends_with(strtolower((string) $img), '.mp4')) {
                $product_videos[] = $img;
            }
        }

        $related_products = Product::where('status', 1)
            ->where('id', '!=', $product->id)
            ->when(!empty($product->subcategory_id), function ($q) use ($product) {
                $q->where('subcategory_id', $product->subcategory_id);
            }, function ($q) use ($product) {
                if (!empty($product->category_id)) {
                    $q->where('category_id', $product->category_id);
                }
            })
            ->with('image')
            ->withCount('reviews')
            ->limit(8)
            ->get();

        $productVariants = DB::table('product_variants')
            ->where('product_id', $product->id)
            ->where('status', 1)
            ->orderBy('id', 'asc')
            ->get(['id', 'sku', 'title', 'image', 'price_override', 'weight_gram', 'attributes_json']);

        $variantAttributes = [];
        $attributeSlugToId = [];
        $attributeSlugToName = [];
        foreach ($productVariants as $v) {
            if (empty($v->attributes_json)) {
                continue;
            }
            $decoded = json_decode((string) $v->attributes_json, true);
            if (!is_array($decoded)) {
                continue;
            }
            $attrs = $decoded['attrs'] ?? $decoded;
            $ids = $decoded['ids'] ?? [];
            if (!is_array($attrs)) {
                continue;
            }
            foreach ($attrs as $slug => $label) {
                $slugKey = (string) $slug;
                if ($slugKey === '' || $slugKey === 'undefined' || $slugKey === 'null') {
                    continue;
                }

                /*
                 * VariantAttributes::buildFromRequest() stores companion
                 * metadata next to the real selection: a colour variant gets
                 * BOTH `color` (the value id) and `color_code` (the hex).
                 * Only `color` has an id entry. `color_code` is not an
                 * attribute, and creating a group for it left the storefront
                 * with an unpickable second group: the page never reached a
                 * complete selection, so clicking a colour fired no request
                 * and the detail never changed. Skip the companion key.
                 */
                if (str_ends_with($slugKey, '_code')
                    && array_key_exists(substr($slugKey, 0, -5), $ids)) {
                    continue;
                }
                if (!isset($variantAttributes[$slugKey])) {
                    // attributes_json keys are raw slugs ("weight-unit"), but the
                    // label must be the human name from the attributes table
                    // ("Weight Unit"). Cache it so N variants cost one lookup per
                    // attribute, and fall back to the slug if no row exists.
                    if (!array_key_exists($slugKey, $attributeSlugToName)) {
                        $attributeSlugToName[$slugKey] = (string) (DB::table('attributes')
                            ->where('slug', $slugKey)
                            ->value('name') ?? '');
                    }
                    $attributeName = $attributeSlugToName[$slugKey] !== ''
                        ? $attributeSlugToName[$slugKey]
                        : $slugKey;

                    $variantAttributes[$slugKey] = [
                        'slug' => $slugKey,
                        'name' => $attributeName,
                        'values' => [],
                    ];
                }
                $valueId = $ids[$slugKey] ?? null;
                if ($valueId === null) {
                    $attrId = $attributeSlugToId[$slugKey] ?? null;
                    if ($attrId === null) {
                        $attrRow = DB::table('attributes')
                            ->where('slug', $slugKey)
                            ->orWhere('name', $slugKey)
                            ->first(['id']);
                        $attrId = $attrRow ? (int) $attrRow->id : null;
                        $attributeSlugToId[$slugKey] = $attrId;
                    }

                    if ($attrId !== null) {
                        $valRow = DB::table('attribute_values')
                            ->where('attribute_id', $attrId)
                            ->where('value', (string) $label)
                            ->first(['id']);
                        if ($valRow) {
                            $valueId = (int) $valRow->id;
                        }
                    }
                }

                if ($valueId === null) {
                    continue;
                }

                // A colour swatch is only drawn when the shopkeeper actually
                // entered a colour for this value. attribute_values.code holds
                // the free-text code from the admin form; a valid hex in it is
                // treated as a colour, anything else is left as plain text so
                // the page never invents a shade the shop does not sell.
                $valueRow = DB::table('attribute_values')
                    ->where('id', $valueId)
                    ->first(['id', 'code']);
                // first() returns a stdClass, not an array. Reading it as an
                // array silently yields null and the swatch never appears.
                $hex = $valueRow ? (string) ($valueRow->code ?? '') : '';
                $isColour = (bool) preg_match('/^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i', trim($hex));

                $variantAttributes[$slugKey]['values'][] = [
                    'id' => $valueId,
                    'label' => (string) $label,
                    'colour' => $isColour ? trim($hex) : null,
                    'media_id' => null,
                ];
            }
        }

        foreach ($variantAttributes as $k => $attr) {
            $uniq = [];
            foreach ($attr['values'] as $val) {
                $uniqKey = ($val['id'] !== null ? ('id:' . $val['id']) : ('label:' . $val['label']));
                $uniq[$uniqKey] = $val;
            }
            $variantAttributes[$k]['values'] = array_values($uniq);
        }

        /*
         * A group with no resolvable value can never be picked, and the page
         * script requires one selection per group before it fetches a variant.
         * Leaving an empty group in place therefore deadlocks the whole
         * picker, so drop it here rather than trusting every caller to.
         */
        $variantAttributes = array_values(array_filter(
            $variantAttributes,
            static fn (array $attr): bool => !empty($attr['values'])
        ));

        // Product::reviews() selects only ids (it feeds the counts), so the
        // review stream runs its own query: published rows only, newest first.
        // Pending reviews wait for an administrator, exactly as before.
        $productReviews = Review::query()
            ->where('product_id', $product->id)
            ->where('status', 'active')
            ->orderByDesc('id')
            ->get(['id', 'name', 'email', 'ratting', 'review', 'customer_id', 'created_at']);

        $seoModel = $product;
        return view('frontend.pages.product-details', compact(
            'generalsetting',
            'product',
            'product_images',
            'product_thumbs',
            'product_categories',
            'product_videos',
            'related_products',
            'productVariants',
            'variantAttributes',
            'productReviews', 'seoModel'
        ));
    }



    public function offers()
    {
        return view('frontend.pages.offers');
    }

    /**
     * Hot deals listing.
     *
     * The route has always existed (web.php -> hotdeals) but the action was
     * never written, so /hot-deals returned HTTP 500. Reuses the exact same
     * query + sort pipeline as the other product listings so the frontend
     * blade gets an identical shape: a paginator plus pageTitle/metaDescription.
     */
    public function hotdeals(Request $request)
    {
        $generalsetting = GeneralSetting::first();

        $productsQuery = Product::where('status', 1)
            ->whereNotNull('old_price')
            ->whereRaw('old_price > new_price')
            ->with('image')
            ->withCount('reviews');

        $productsQuery = $this->applyProductListingSort($productsQuery, $request);

        $products = $productsQuery
            ->paginate((int) $request->get('per_page', 24))
            ->appends($request->query());

        $pageTitle = 'Hot Deals';
        $metaDescription = 'Discounted products and limited time deals';

        // The FM (modern) layout owns this page now: frontend/fm/pages/
        // hotdeals.blade.php, which is the product listing shell (same sidebar,
        // toolbar, grid and pager as /products) over this same result set. The
        // classic view - frontend/pages/hotdeals.blade.php, on the master
        // layout with its own .sh-footer-v2 footer - is still on disk; change
        // the name below back to switch this one page off the redesign.
        return view('frontend.fm.pages.hotdeals', compact('generalsetting', 'products', 'pageTitle', 'metaDescription'));
    }

    /**
     * Site search results.
     *
     * Same situation as hotdeals: routed at /search but no action existed, so
     * the page 500'd. Searches name + product_code, reuses applyProductListingSort.
     */
    public function search(Request $request)
    {
        $generalsetting = GeneralSetting::first();

        $term = trim((string) $request->query('q', $request->query('search', '')));

        $productsQuery = Product::where('status', 1)
            // A search started from inside a category keeps that scope, so the
            // results stay inside the department the visitor was browsing
            // instead of jumping to the whole catalogue. Only an explicit
            // category= is honoured; the /category/{slug} pages send their
            // scope through the path, not the query string.
            ->when($request->filled('category'), function ($query) use ($request) {
                $query->whereIn('category_id', function ($sub) use ($request) {
                    $sub->select('id')->from('categories')->where('slug', (string) $request->query('category'));
                });
            })
            ->when($term !== '', function ($query) use ($term) {
                $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $term) . '%';
                $query->where(function ($q) use ($like) {
                    $q->where('name', 'like', $like)
                        ->orWhere('product_code', 'like', $like)
                        ->orWhere('description', 'like', $like);
                });
            })
            ->with('image')
            ->withCount('reviews');

        $productsQuery = $this->applyProductListingSort($productsQuery, $request);

        $products = $productsQuery
            ->paginate((int) $request->get('per_page', 24))
            ->appends($request->query());

        $pageTitle = $term !== '' ? 'Search results for "' . $term . '"' : 'Search';

        // The search page shows the query as a removable chip. When a category
        // scope travels with the search the chip has to remove both, otherwise
        // dropping the word silently widens the search back to every category
        // the visitor had just narrowed away from.
        $searchCategorySlug = trim((string) $request->query('category', ''));
        $metaDescription = 'Search products';

        // The modern search page reuses the shop listing markup, whose sidebar
        // reads categoryCounts / priceCeiling / hasReviewData. Without them the
        // counters fall back to an empty set, which shows a "0" next to every
        // department, so the same helper the category and brand routes use is
        // applied here too.
        return view('frontend.pages.search', $this->withListingSidebar(
            compact('generalsetting', 'products', 'pageTitle', 'metaDescription', 'term', 'searchCategorySlug')
        ));
    }

    /**
     * Type-ahead suggestions for the header search box (route: /livesearch).
     * Returns JSON so the header dropdown can render without a full page load.
     */
    public function livesearch(Request $request)
    {
        $term = trim((string) $request->query('q', $request->query('search', '')));

        if ($term === '' || mb_strlen($term) < 2) {
            return response()->json(['results' => []]);
        }

        $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $term) . '%';

        $products = Product::where('status', 1)
            ->where(function ($q) use ($like) {
                $q->where('name', 'like', $like)->orWhere('product_code', 'like', $like);
            })
            ->with('image')
            ->orderBy('id', 'desc')
            ->limit(10)
            ->get()
            ->map(function ($product) {
                return [
                    'id' => $product->id,
                    'name' => $product->name,
                    'slug' => $product->slug,
                    'price' => (float) ($product->new_price ?? 0),
                    'old_price' => (float) ($product->old_price ?? 0),
                    'image' => $product->thumbnail_image,
                    'url' => route('product', $product->slug),
                ];
            });

        return response()->json(['results' => $products]);
    }
}
