<?php

namespace Tests\Feature;

use App\Models\Courierapi;
use App\Models\CourierFraudCheck;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Two courier-fraud gaps, pinned from the outside.
 *
 * 1. The admin batch sync used to ask local history first and the courier APIs
 *    only when that was empty - the reverse of the checkout path. A phone with
 *    one cancelled local parcel and a 9/10 SteadFast record must come back as
 *    90% / SteadFast, not 0% / Local history.
 *
 * 2. The DataTables fallback copied only the percentage, so rows restored from
 *    courier_fraud_checks showed a number with no provider badge and no check
 *    time. The row must carry provider, time and its provenance.
 *
 * Every row is written inside a transaction and rolled back, so the live demo
 * data is never edited, even when an assertion fails.
 *
 * Marker: COURIER_SYNC_ALIGNED
 */
class CourierFraudSyncAndFallbackTest extends TestCase
{
    private function admin(): User
    {
        $admin = User::query()->whereHas('roles', fn ($q) => $q->where('name', 'Admin'))->first()
            ?? User::query()->first();

        $this->assertNotNull($admin, 'No admin user, so the courier sync cannot be authenticated.');

        return $admin;
    }

    private function uniquePhone(): string
    {
        return '019' . str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
    }

    /**
     * An order plus its shipping row, inserted below Eloquent's guard so the
     * test does not depend on either model's fillable list.
     */
    private function insertOrder(string $invoice, string $phone): int
    {
        $id = DB::table('orders')->insertGetId([
            'invoice_id'      => $invoice,
            'amount'          => 100,
            'discount'        => 0,
            'shipping_charge' => 0,
            'customer_id'     => 0,
            'order_status'    => '1',
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);

        DB::table('shippings')->insert([
            'order_id'    => $id,
            'customer_id' => 0,
            'name'        => 'Fraud test',
            'phone'       => $phone,
            'address'     => 'Test address',
            'area'        => 'Test area',
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);

        return $id;
    }

    /**
     * Point exactly one SteadFast row at the fake host, and switch Pathao off
     * so a live merchant credential cannot add a second outbound call.
     */
    private function fakeCourierCredentials(): void
    {
        $steadfasts = Courierapi::query()->where('type', 'steadfast')->get();

        if ($steadfasts->isEmpty()) {
            $steadfasts = collect([Courierapi::query()->create(['type' => 'steadfast'])]);
        }

        foreach ($steadfasts as $row) {
            $row->status = 0;
            $row->save();
        }

        $active = $steadfasts->first();
        $active->url = 'https://steadfast.test';
        $active->api_key = 'test-api-key';
        $active->secret_key = 'test-secret-key';
        $active->status = 1;
        $active->save();

        foreach (Courierapi::query()->where('type', 'pathao')->get() as $row) {
            $row->status = 0;
            $row->save();
        }
    }

    public function test_batch_sync_uses_the_checkout_courier_first_precedence(): void
    {
        DB::beginTransaction();

        try {
            $phone = $this->uniquePhone();
            $invoice = 'SYNC-' . strtoupper(bin2hex(random_bytes(4)));
            $orderId = $this->insertOrder($invoice, $phone);

            // Local history that WOULD answer first under the old precedence:
            // one cancelled parcel = 0% success, labelled "Local history".
            $historyId = $this->insertOrder(
                'HIST-' . strtoupper(bin2hex(random_bytes(4))),
                $phone
            );

            DB::table('courier_shipments')->insert([
                'order_id'       => $historyId,
                'provider'       => 'pathao',
                'current_status' => 'Cancelled',
                'raw_payload'    => json_encode(['test' => true]),
                'last_synced_at' => now(),
                'created_at'     => now(),
                'updated_at'     => now(),
            ]);

            $this->fakeCourierCredentials();

            Http::fake([
                'https://steadfast.test/*' => Http::response([
                    'total'     => 10,
                    'delivered' => 9,
                    'cancelled' => 1,
                ], 200),
            ]);

            // The batch selects every unscored order. Mark the rest scored for
            // the length of this transaction so the target is processed, while
            // both of this test's orders stay unscored.
            DB::table('orders')
                ->where('id', '<>', $orderId)
                ->where(function ($q) {
                    $q->whereNull('risk_label')
                      ->orWhereNull('risk_score_percent');
                })
                ->update(['risk_label' => 'normal', 'risk_score_percent' => 100]);

            $response = $this->actingAs($this->admin())
                ->post(route('admin.courier.sync.orders'), ['limit' => 50]);

            $response->assertOk();
            $response->assertJson(['status' => 'completed']);
            $this->assertGreaterThanOrEqual(
                1,
                (int) $response->json('processed'),
                'The batch must process the unscored order, not skip the whole run.'
            );

            $order = DB::table('orders')->where('id', $orderId)->first();

            $this->assertSame(
                90,
                (int) $order->risk_score_percent,
                'Courier 9/10 must win over the local 0% history.'
            );
            $this->assertSame('SteadFast', $order->risk_provider, 'The batch must name the courier that answered.');
            $this->assertSame('sync', $order->risk_source);
            $this->assertNotNull($order->risk_last_checked_at);

            Http::assertSent(
                fn ($request) => str_contains($request->url(), 'fraud_check/score/' . $phone)
            );
        } finally {
            DB::rollBack();
        }
    }

    public function test_datatable_fallback_carries_provider_time_and_source(): void
    {
        DB::beginTransaction();

        try {
            $phone = $this->uniquePhone();
            $invoice = 'FALL-' . strtoupper(bin2hex(random_bytes(4)));
            $orderId = $this->insertOrder($invoice, $phone);

            $check = CourierFraudCheck::query()->create([
                'phone'                => $phone,
                'provider'             => 'courier_apis',
                'success_rate_percent' => 90,
                'risk_label'           => 'normal',
                'raw_payload'          => [
                    'total_orders' => 10,
                    'delivered'    => 9,
                    'cancelled'    => 1,
                    'api_data'     => [
                        'steadfast' => ['total' => 10, 'delivered' => 9, 'cancelled' => 1, 'pending' => 0],
                    ],
                    'providers'    => ['steadfast'],
                ],
                'checked_at'           => now()->subMinutes(5),
            ]);

            $checkedAt = $check->fresh()->checked_at;

            $response = $this->actingAs($this->admin())->get(route('admin.orders.datatable', [
                'slug'   => 'all',
                'draw'   => 1,
                'start'  => 0,
                'length' => 20,
                'search' => ['value' => $invoice],
            ]));

            $response->assertOk();

            $payload = $response->json();
            $this->assertCount(1, $payload['data'] ?? [], 'The unique invoice must return exactly one row.');

            $row = implode(' ', $payload['data'][0]);

            $this->assertStringContainsString($invoice, $row);
            $this->assertStringContainsString('90%', $row);
            $this->assertStringContainsString('SteadFast', $row, 'The fallback must restore the provider badge.');
            $this->assertStringContainsString(
                'Checked ' . $checkedAt->format('d M Y, h:i A'),
                $row,
                'The fallback must restore the check time.'
            );
            $this->assertStringContainsString(
                'courier_fraud_checks',
                $row,
                'The fallback must say where the restored value came from.'
            );
        } finally {
            DB::rollBack();
        }
    }
}
