{{--
    Render a previous-period badge only when the page has a comparable window.
    Pages that show a current snapshot (stock, cohorts, carts) pass no
    $comparison and therefore render nothing.

    Expected: $comparison (array|null), $key (string).
--}}
@if (! empty($comparison))
    @include('backEnd.reports.partials.kpi-delta', [
        'key' => $key,
        'delta' => $comparison['delta'][$key] ?? null,
    ])
@endif