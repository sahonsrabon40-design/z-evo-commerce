<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Payment;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * orders.order_status_id and payments.is_cod are the normalised copies the
 * report column map added. The migrations could only backfill the rows that
 * existed then, so these tests pin the writers: a new order or payment must
 * never reach a report with a null normalised copy.
 */
class ReportNormalizedColumnsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_order_mirrors_the_status_id_for_a_numeric_status_and_a_slug(): void
    {
        $order = new Order();
        $order->invoice_id = 'TEST-'.uniqid();
        $order->amount = 100;
        $order->discount = 0;
        $order->shipping_charge = 0;
        $order->customer_id = 1;
        $order->order_status = 2;
        $order->save();

        $this->assertSame(2, (int) $order->fresh()->order_status_id, 'a numeric status must mirror its id');

        $order->order_status = 'delivered';
        $order->save();

        $this->assertSame(4, (int) $order->fresh()->order_status_id, 'a slug must resolve through order_statuses.slug');
    }

    public function test_payment_flags_cash_on_delivery_and_leaves_gateway_methods_alone(): void
    {
        $cod = new Payment();
        $cod->order_id = 1;
        $cod->customer_id = 1;
        $cod->amount = 100;
        $cod->payment_method = 'Cash On Delivery';
        $cod->payment_status = 'pending';
        $cod->save();

        $this->assertSame(1, (int) $cod->fresh()->is_cod, 'COD is cash in hand, not gateway money');

        $bkash = new Payment();
        $bkash->order_id = 1;
        $bkash->customer_id = 1;
        $bkash->amount = 100;
        $bkash->payment_method = 'bkash';
        $bkash->payment_status = 'pending';
        $bkash->save();

        $this->assertSame(0, (int) $bkash->fresh()->is_cod, 'a gateway method must not be flagged as COD');
    }
}