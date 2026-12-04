<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * docs/report-metrics.md 3.2: a refund belongs to order_returns.created_at,
 * not to the delivery date of the parent order. This fixture puts the two
 * events in different months, so the old join would report zero.
 *
 * Marker: REPORT_REFUND_BASIS_OK
 */
class AdminReportRefundBasisTest extends TestCase
{
    use DatabaseTransactions;

    private function admin(): User
    {
        $admin = User::query()
            ->whereHas('roles', fn ($query) => $query->where('name', 'Admin'))
            ->first();

        $this->assertNotNull($admin, 'No Admin user, so the overview cannot be authenticated.');

        return $admin;
    }

    private function customer(): int
    {
        return (int) DB::table('customers')->insertGetId([
            'name' => 'Refund Basis Customer '.Str::random(6),
            'slug' => 'refund-basis-'.Str::random(8),
            'phone' => '017'.random_int(10000000, 99999999),
            'email' => 'refund-basis-'.Str::random(8).'@example.test',
            'balance' => 0,
            'password' => bcrypt('secret'),
            'status' => '1',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function order(int $customerId, string $deliveredAt): int
    {
        return (int) DB::table('orders')->insertGetId([
            'invoice_id' => 'REF-'.strtoupper(Str::random(10)),
            'amount' => 1000,
            'discount' => 0,
            'shipping_charge' => 0,
            'customer_id' => $customerId,
            'order_status' => 'delivered',
            'delivered_at' => $deliveredAt.' 12:00:00',
            'created_at' => $deliveredAt.' 10:00:00',
            'updated_at' => $deliveredAt.' 12:00:00',
        ]);
    }

    public function test_refund_is_selected_by_return_date_not_parent_delivery(): void
    {
        $customerId = $this->customer();

        // Parent order delivered in January, refund recorded in June.
        $oldOrderId = $this->order($customerId, '2035-01-15');
        // A delivered order inside the selected June range keeps the page open.
        $this->order($customerId, '2035-06-10');

        DB::table('order_returns')->insert([
            'order_id' => $oldOrderId,
            'status' => 'approved',
            'refund_required' => 1,
            'refunded' => 0,
            'refund_amount' => 123.45,
            'created_at' => '2035-06-10 09:00:00',
            'updated_at' => '2035-06-10 09:00:00',
        ]);

        $response = $this->actingAs($this->admin())->get(route('admin.reports.overview', [
            'start_date' => '2035-06-10',
            'end_date' => '2035-06-10',
        ]));

        $response->assertOk();
        $response->assertSee('data-metric="refund-required">BDT 123<', false);
        $response->assertSee('data-metric="refund-pending">BDT 123<', false);
    }
}