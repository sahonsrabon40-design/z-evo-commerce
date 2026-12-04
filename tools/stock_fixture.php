<?php

/**
 * Temporarily zero the sellable stock of one product, then restore it.
 *
 * The storefront stock answer is the inventory projection:
 * product_variants + variant_stocks (available - reserved, minus live
 * reservations). This helper saves the exact rows it touches and writes them
 * to a JSON file, so restore is byte-for-byte and never depends on a hardcoded
 * number.
 *
 * Usage:
 *   php tools/stock_fixture.php pick
 *   php tools/stock_fixture.php zero    <productId> <snapshot.json>
 *   php tools/stock_fixture.php restore <productId> <snapshot.json>
 *   php tools/stock_fixture.php status  <productId>
 *
 * Prints one machine readable line per command:
 *   PICK id=1 slug=... category=...
 *   FIXTURE_ZEROED rows=N in_stock=0
 *   FIXTURE_RESTORED rows=N in_stock=1
 *   FIXTURE_STATUS in_stock=0 qty=0
 */

require __DIR__ . '/../vendor/autoload.php';

$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Product;
use Illuminate\Support\Facades\DB;

$command   = $argv[1] ?? '';
$productId = (int) ($argv[2] ?? 0);
$snapshot  = (string) ($argv[3] ?? '');

if ($command === 'pick') {
    // Product 1 is the stable seed fixture used by the storefront checks.
    // If it is gone, fall back to the oldest live product and let the caller
    // fail loudly when its card is not on the captured pages.
    $product = Product::where('status', 1)->where('id', 1)->first()
        ?? Product::where('status', 1)->orderBy('id')->first();

    if ($product === null) {
        fwrite(STDERR, "FIXTURE_ERROR no live product found\n");
        exit(3);
    }

    $category = DB::table('categories')->where('id', $product->category_id)->first();
    $slug = (string) ($category->slug ?? '');

    if ($slug === '') {
        fwrite(STDERR, "FIXTURE_ERROR product {$product->id} has no category slug\n");
        exit(3);
    }

    echo 'PICK id=' . $product->id
        . ' slug=' . $product->slug
        . ' category=' . $slug . "\n";
    exit(0);
}

if ($productId <= 0) {
    fwrite(STDERR, "FIXTURE_ERROR product id is required\n");
    exit(2);
}

$variantIds = DB::table('product_variants')
    ->where('product_id', $productId)
    ->pluck('id')
    ->all();

if ($variantIds === []) {
    fwrite(STDERR, "FIXTURE_ERROR product {$productId} has no variants\n");
    exit(3);
}

switch ($command) {
    case 'zero':
        if ($snapshot === '') {
            fwrite(STDERR, "FIXTURE_ERROR snapshot path is required\n");
            exit(2);
        }

        $rows = DB::table('variant_stocks')
            ->whereIn('variant_id', $variantIds)
            ->get()
            ->map(static fn ($row) => (array) $row)
            ->all();

        if ($rows === []) {
            fwrite(STDERR, "FIXTURE_ERROR product {$productId} has no stock rows\n");
            exit(3);
        }

        file_put_contents($snapshot, json_encode($rows, JSON_PRETTY_PRINT));

        // Only available is touched. reserved stays as the live checkout
        // holds left it, and the projection clamps at zero, so the answer is
        // out of stock without changing anyone else's rows.
        DB::table('variant_stocks')
            ->whereIn('variant_id', $variantIds)
            ->update(['available' => 0]);

        $product = Product::find($productId);
        $inStock = $product ? $product->isInStock() : null;

        echo 'FIXTURE_ZEROED rows=' . count($rows) . ' in_stock=' . (int) $inStock . "\n";
        exit($inStock === false ? 0 : 4);

    case 'restore':
        if ($snapshot === '' || ! is_file($snapshot)) {
            fwrite(STDERR, "FIXTURE_ERROR snapshot not found: {$snapshot}\n");
            exit(2);
        }

        $rows = json_decode((string) file_get_contents($snapshot), true);

        if (! is_array($rows)) {
            fwrite(STDERR, "FIXTURE_ERROR snapshot is not valid JSON\n");
            exit(2);
        }

        foreach ($rows as $row) {
            DB::table('variant_stocks')
                ->where('variant_id', (int) $row['variant_id'])
                ->update([
                    'available' => (int) $row['available'],
                    'reserved'  => (int) $row['reserved'],
                ]);
        }

        $product = Product::find($productId);
        $inStock = $product ? $product->isInStock() : null;

        echo 'FIXTURE_RESTORED rows=' . count($rows) . ' in_stock=' . (int) $inStock . "\n";
        exit($inStock === true ? 0 : 4);

    case 'status':
        $product = Product::find($productId);
        $inStock = $product ? $product->isInStock() : null;
        $qty     = $product ? $product->displayStockQuantity() : null;

        echo 'FIXTURE_STATUS in_stock=' . (int) $inStock . ' qty=' . (int) $qty . "\n";
        exit(0);

    default:
        fwrite(STDERR, "FIXTURE_ERROR unknown command: {$command}\n");
        exit(2);
}
