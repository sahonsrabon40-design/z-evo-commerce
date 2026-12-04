<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The purge command is the supported way to take the dev fixture out of a
 * database that is about to hold real business. It must delete exactly the
 * demo order tree, restore the stock the fixture consumed, keep every real
 * order, and stay a no-op until it is told to write.
 */
class PurgeDemoDataTest extends TestCase
{
    use DatabaseTransactions;

    private int $variantId;

    private int $productId;

    private int $onHandBefore;

    private int $availableBefore;

    protected function setUp(): void
    {
        parent::setUp();

        $this->productId = (int) DB::table('product_variants')->value('product_id');
        $this->variantId = (int) DB::table('product_variants')->where('product_id', $this->productId)->value('id');

        $stock = DB::table('variant_stocks')->where('variant_id', $this->variantId)->first();

        if (! $stock) {
            DB::table('variant_stocks')->insert([
                'variant_id' => $this->variantId,
                'on_hand' => 5,
                'reserved' => 0,
                'available' => 5,
                'damaged' => 0,
                'low_stock_threshold' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $stock = DB::table('variant_stocks')->where('variant_id', $this->variantId)->first();
        $this->onHandBefore = (int) $stock->on_hand;
        $this->availableBefore = (int) $stock->available;
    }

    public function test_force_purges_one_demo_order_and_restores_its_stock(): void
    {
        [$orderId, $customerId] = $this->demoOrder('AD-PURGE-TEST-1', 'Adora Dev Customer Test');
        $realOrderId = $this->realOrder('REAL-TEST-1');

        $this->artisan('demo:purge', ['--force' => true, '--prefix' => 'AD-PURGE-TEST-'])
            ->assertExitCode(0);

        $this->assertSame(0, DB::table('orders')->where('id', $orderId)->count(), 'demo order survived');
        $this->assertSame(0, DB::table('order_details')->where('order_id', $orderId)->count());
        $this->assertSame(0, DB::table('payments')->where('order_id', $orderId)->count());
        $this->assertSame(0, DB::table('shippings')->where('order_id', $orderId)->count());
        $this->assertSame(0, DB::table('inventory_movements')->where('ref_type', 'order')->where('ref_id', $orderId)->count());
        $this->assertSame(0, DB::table('customers')->where('id', $customerId)->count(), 'demo customer survived');

        $this->assertSame(1, DB::table('orders')->where('id', $realOrderId)->count(), 'a real order was deleted');

        $stock = DB::table('variant_stocks')->where('variant_id', $this->variantId)->first();
        $this->assertSame($this->onHandBefore, (int) $stock->on_hand, 'stock was not restored');
        $this->assertSame($this->availableBefore, (int) $stock->available, 'available stock was not restored');
    }

    public function test_return_restock_rows_are_removed_with_their_return(): void
    {
        [$orderId] = $this->demoOrder('AD-PURGE-TEST-3', 'Adora Dev Customer Return');
        $detailId = (int) DB::table('order_details')->where('order_id', $orderId)->value('id');

        $returnId = (int) DB::table('order_returns')->insertGetId([
            'order_id' => $orderId,
            'status' => 'approved',
            'return_mode' => 'refund',
            'restock_condition' => 'sellable',
            'restocked' => 1,
            'refund_required' => 1,
            'refunded' => 0,
            'refund_amount' => 100,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('order_return_items')->insert([
            'order_return_id' => $returnId,
            'order_detail_id' => $detailId,
            'variant_id' => $this->variantId,
            'qty' => 1,
            'refund_amount' => 100,
            'restock_bucket' => 'sellable',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('variant_stocks')->where('variant_id', $this->variantId)->update([
            'on_hand' => DB::raw('on_hand + 1'),
            'available' => DB::raw('available + 1'),
        ]);

        $restockId = (int) DB::table('inventory_movements')->insertGetId([
            'variant_id' => $this->variantId,
            'type' => 'RETURN',
            'bucket' => 'sellable',
            'qty_delta' => 1,
            'ref_type' => 'return',
            'ref_id' => $returnId,
            'note' => 'Return restock fixture',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->artisan('demo:purge', ['--force' => true, '--prefix' => 'AD-PURGE-TEST-'])
            ->assertExitCode(0);

        $this->assertSame(0, DB::table('order_returns')->where('id', $returnId)->count(), 'return survived');
        $this->assertSame(0, DB::table('order_return_items')->where('order_return_id', $returnId)->count(), 'return item survived');
        $this->assertSame(0, DB::table('inventory_movements')->where('id', $restockId)->count(), 'restock movement survived');

        $stock = DB::table('variant_stocks')->where('variant_id', $this->variantId)->first();
        $this->assertSame($this->onHandBefore, (int) $stock->on_hand, 'stock kept the fixture return');
        $this->assertSame($this->availableBefore, (int) $stock->available);
    }

    public function test_without_force_nothing_is_deleted(): void
    {
        [$orderId] = $this->demoOrder('AD-PURGE-TEST-2', 'Adora Dev Customer Dry Run');

        $this->artisan('demo:purge', ['--prefix' => 'AD-PURGE-TEST-'])
            ->expectsOutputToContain('Dry run')
            ->assertExitCode(0);

        $this->assertSame(1, DB::table('orders')->where('id', $orderId)->count());
    }

    public function test_orphan_ledger_rows_are_removed_and_stock_rebuilt(): void
    {
        DB::table('variant_stocks')->where('variant_id', $this->variantId)->update([
            'on_hand' => DB::raw('on_hand - 1'),
            'available' => DB::raw('available - 1'),
        ]);

        $movementId = (int) DB::table('inventory_movements')->insertGetId([
            'variant_id' => $this->variantId,
            'type' => 'SALE',
            'bucket' => 'sellable',
            'qty_delta' => -1,
            'ref_type' => 'order',
            'ref_id' => 999999999,
            'note' => 'orphan fixture',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->artisan('demo:purge', ['--force' => true, '--prefix' => 'NO-SUCH-PREFIX-'])
            ->assertExitCode(0);

        $this->assertSame(0, DB::table('inventory_movements')->where('id', $movementId)->count(), 'orphan movement survived');

        $stock = DB::table('variant_stocks')->where('variant_id', $this->variantId)->first();
        $this->assertSame($this->onHandBefore, (int) $stock->on_hand, 'stock was not rebuilt after orphan cleanup');
        $this->assertSame($this->availableBefore, (int) $stock->available);
    }

    /** @return array{0: int, 1: int} */
    private function demoOrder(string $invoice, string $customerName): array
    {
        $customerId = (int) DB::table('customers')->insertGetId([
            'name' => $customerName,
            'slug' => 'demo-' . strtolower($invoice),
            'phone' => '0179999' . random_int(1000, 9999),
            'password' => bcrypt('secret'),
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $orderId = (int) DB::table('orders')->insertGetId([
            'invoice_id' => $invoice,
            'customer_id' => $customerId,
            'amount' => 100,
            'discount' => 0,
            'shipping_charge' => 0,
            'order_status' => 'delivered',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('shippings')->insert([
            'order_id' => $orderId,
            'customer_id' => $customerId,
            'name' => $customerName,
            'phone' => '01799990000',
            'address' => 'Test address',
            'area' => 'Test area',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('payments')->insert([
            'order_id' => $orderId,
            'customer_id' => $customerId,
            'amount' => 100,
            'payment_status' => 'Paid',
            'payment_method' => 'Cash On Delivery',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('order_details')->insert([
            'order_id' => $orderId,
            'product_id' => $this->productId,
            'variant_id' => $this->variantId,
            'product_name' => 'Purge fixture',
            'purchase_price' => 40,
            'sale_price' => 100,
            'qty' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('variant_stocks')->where('variant_id', $this->variantId)->update([
            'on_hand' => DB::raw('on_hand - 1'),
            'available' => DB::raw('available - 1'),
        ]);

        DB::table('inventory_movements')->insert([
            'variant_id' => $this->variantId,
            'type' => 'SALE',
            'bucket' => 'sellable',
            'qty_delta' => -1,
            'ref_type' => 'order',
            'ref_id' => $orderId,
            'note' => 'Sale for order ' . $invoice,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$orderId, $customerId];
    }

    private function realOrder(string $invoice): int
    {
        $customerId = (int) DB::table('customers')->insertGetId([
            'name' => 'Real Test Customer',
            'slug' => 'real-test-customer',
            'phone' => '0188888' . random_int(1000, 9999),
            'password' => bcrypt('secret'),
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return (int) DB::table('orders')->insertGetId([
            'invoice_id' => $invoice,
            'customer_id' => $customerId,
            'amount' => 250,
            'discount' => 0,
            'shipping_charge' => 0,
            'order_status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}