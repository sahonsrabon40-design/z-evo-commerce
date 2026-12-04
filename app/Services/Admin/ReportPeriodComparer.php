<?php

namespace App\Services\Admin;

use Illuminate\Support\Carbon;

/**
 * The previous window of the same length, and the percentage change of every
 * KPI that the page shows. One implementation so two report pages cannot
 * divide by a different number of days or round the delta differently.
 *
 * See docs/report-metrics.md 1.7: a KPI with a previous value of zero has no
 * percentage (null), never infinity.
 */
class ReportPeriodComparer
{
    /**
     * @param  array{0: Carbon, 1: Carbon}|null  $range
     * @param  array<string, float|int|null>  $current
     * @param  callable(Carbon, Carbon): array<string, float|int|null>  $previousTotals
     * @return array{from: string, to: string, label: string, totals: array<string, float|int|null>, delta: array<string, float|null>}|null
     */
    public function build(?array $range, array $current, callable $previousTotals): ?array
    {
        if ($range === null) {
            return null;
        }

        [$from, $to] = $range;

        $days = (int) $from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay()) + 1;
        $previousTo = $from->copy()->startOfDay()->subDay()->endOfDay();
        $previousFrom = $previousTo->copy()->startOfDay()->subDays($days - 1)->startOfDay();

        $totals = $previousTotals($previousFrom, $previousTo);

        $delta = [];
        foreach (array_keys($current) as $key) {
            $before = $totals[$key] ?? null;
            $now = $current[$key] ?? null;

            if (! is_numeric($before) || ! is_numeric($now) || (float) $before === 0.0) {
                $delta[$key] = null;
                continue;
            }

            $delta[$key] = round(((float) $now - (float) $before) / (float) $before * 100, 1);
        }

        return [
            'from' => $previousFrom->toDateTimeString(),
            'to' => $previousTo->toDateTimeString(),
            'label' => $previousFrom->isSameDay($previousTo)
                ? $previousFrom->format('d M Y')
                : $previousFrom->format('d M Y').' - '.$previousTo->format('d M Y'),
            'totals' => $totals,
            'delta' => $delta,
        ];
    }
}