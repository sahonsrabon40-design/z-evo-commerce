<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Re-run the report column-map backfills for rows written after the original
 * 2026_11_27_* migrations. Those only covered the rows that already existed,
 * and orders.order_status_id / payments.is_cod had no writer on insert, so
 * every order placed since the migration arrived with a null normalised copy.
 * The models now mirror both columns on write (Order::setOrderStatusAttribute,
 * Payment::setPaymentMethodAttribute); this closes the gap that is already in
 * the table. Both statements are idempotent.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(
            'UPDATE orders SET order_status_id = CAST(order_status AS UNSIGNED)'
            . ' WHERE order_status REGEXP "^[0-9]+$" AND order_status_id IS NULL'
        );

        foreach (DB::table('order_statuses')->get(['id', 'slug']) as $status) {
            DB::table('orders')
                ->whereNull('order_status_id')
                ->where('order_status', $status->slug)
                ->update(['order_status_id' => (int) $status->id]);
        }

        DB::table('payments')
            ->where('payment_method', 'Cash On Delivery')
            ->where('is_cod', 0)
            ->update(['is_cod' => 1]);
    }

    public function down(): void
    {
        // Data-only backfill: there is nothing to reverse without inventing
        // which rows the original migration had already marked.
    }
};
