<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Admin\ReportPeriodComparer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * docs/report-metrics.md 1.7: every period-based headline KPI carries a
 * previous-period change. The previous window is the same number of days,
 * immediately before the selected range, and a zero previous value has no
 * percentage (null) instead of infinity.
 *
 * Marker: REPORT_PERIOD_OK
 */
class ReportPeriodComparisonTest extends TestCase
{
    private function admin(): User
    {
        $admin = User::query()
            ->whereHas('roles', fn ($query) => $query->where('name', 'Admin'))
            ->first()
            ?? User::query()->first();

        $this->assertNotNull($admin, 'No admin user, so no report can be authenticated.');

        return $admin;
    }

    public function test_previous_window_has_the_same_length_and_a_safe_delta(): void
    {
        $comparer = app(ReportPeriodComparer::class);

        $twoDays = $comparer->build(
            [Carbon::parse('2026-01-10')->startOfDay(), Carbon::parse('2026-01-11')->endOfDay()],
            ['revenue' => 100.0],
            fn (Carbon $from, Carbon $to) => ['revenue' => 80.0]
        );

        $this->assertSame('2026-01-08 00:00:00', $twoDays['from']);
        $this->assertSame('2026-01-09 23:59:59', $twoDays['to']);
        $this->assertSame(25.0, $twoDays['delta']['revenue']);

        $zeroPrevious = $comparer->build(
            [Carbon::parse('2026-01-10')->startOfDay(), Carbon::parse('2026-01-10')->endOfDay()],
            ['revenue' => 100.0],
            fn (Carbon $from, Carbon $to) => ['revenue' => 0.0]
        );

        $this->assertNull($zeroPrevious['delta']['revenue'], 'A zero previous value must not print infinity.');
        $this->assertNull($comparer->build(null, ['revenue' => 100.0], fn () => ['revenue' => 80.0]));
    }

    public function test_each_period_report_shows_the_previous_period_badge(): void
    {
        $pages = [
            ['admin.reports.overview', 'orders', 'delivered_at', 'collected'],
            ['admin.reports.payments', 'payments', 'created_at', 'paid_amount'],
            ['admin.reports.couriers', 'courier_shipments', 'created_at', 'shipments'],
            ['admin.reports.returns', 'order_returns', 'created_at', 'refund_pending'],
            ['admin.reports.coupons', 'coupon_usages', 'created_at', 'usage_count'],
        ];

        foreach ($pages as [$route, $table, $column, $key]) {
            $first = DB::table($table)->min($column);
            $last = DB::table($table)->max($column);

            if ($first === null || $last === null) {
                continue;
            }

            // Start at the first stored event, so the previous window is
            // guaranteed to be empty and every delta must say so.
            $response = $this->actingAs($this->admin())->get(route($route, [
                'start_date' => Carbon::parse($first)->toDateString(),
                'end_date' => Carbon::parse($last)->toDateString(),
            ]));

            $response->assertOk();
            $response->assertSee('data-kpi-delta="'.$key.'"', false);
            $response->assertSee('no previous period', false);
        }
    }
}