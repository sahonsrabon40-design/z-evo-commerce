<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BusinessExpense;
use App\Models\ExpenseCategory;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Toastr;

/**
 * Expense entry, Phase 1 of docs/report-completion-plan.md.
 *
 * Every number on the dashboard is an aggregate over the database, so this
 * screen does not "push" anything into the report: a saved row is visible on
 * the next dashboard load because ReportMetricsService sums business_expenses
 * by spent_at. The independent SQL test locks that behaviour.
 */
class ExpenseController extends Controller
{
    public function index(Request $request)
    {
        [$from, $to] = $this->range($request);

        $categories = ExpenseCategory::query()
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        $query = BusinessExpense::query();
        if ($from !== null && $to !== null) {
            $query->whereBetween('spent_at', [$from->toDateString(), $to->toDateString()]);
        }

        $expenses = (clone $query)
            ->with(['category', 'creator'])
            ->orderByDesc('spent_at')
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString();

        $total = (float) (clone $query)->sum('amount');
        $entryCount = (clone $query)->count();

        // Only a range has a previous-window comparison. With no filter the
        // page is the all-time ledger and a delta would compare it to nothing.
        $comparison = ($from !== null && $to !== null)
            ? app(\App\Services\Admin\ReportPeriodComparer::class)->build(
                [$from, $to],
                ['total' => $total, 'entries' => $entryCount],
                function (\Illuminate\Support\Carbon $previousFrom, \Illuminate\Support\Carbon $previousTo) {
                    return [
                        'total' => (float) BusinessExpense::query()
                            ->whereBetween('spent_at', [$previousFrom->toDateString(), $previousTo->toDateString()])
                            ->sum('amount'),
                        'entries' => BusinessExpense::query()
                            ->whereBetween('spent_at', [$previousFrom->toDateString(), $previousTo->toDateString()])
                            ->count(),
                    ];
                }
            )
            : null;

        return view('backEnd.reports.expenses.index', compact(
            'categories',
            'expenses',
            'total',
            'entryCount',
            'comparison'
        ) + [
            'from' => $from?->toDateString(),
            'to' => $to?->toDateString(),
        ]);
    }

    /**
     * Both dates are required; a half-filled form shows the all-time ledger
     * rather than silently filtering on one end.
     *
     * @return array{0: \Illuminate\Support\Carbon|null, 1: \Illuminate\Support\Carbon|null}
     */
    private function range(Request $request): array
    {
        $start = $request->query('from');
        $end = $request->query('to');

        if (! $start || ! $end) {
            return [null, null];
        }

        try {
            $from = \Illuminate\Support\Carbon::parse($start)->startOfDay();
            $to = \Illuminate\Support\Carbon::parse($end)->endOfDay();
        } catch (\Throwable $e) {
            return [null, null];
        }

        if ($from->greaterThan($to)) {
            return [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
        }

        return [$from, $to];
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'expense_category_id' => ['required', 'integer', Rule::exists('expense_categories', 'id')],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'spent_at' => ['required', 'date'],
            'payment_method' => ['nullable', 'string', 'max:32'],
            'note' => ['nullable', 'string', 'max:191'],
        ]);

        $data['created_by'] = $request->user()->id;

        BusinessExpense::create($data);

        Toastr::success('Expense saved.', 'Success');

        return redirect()->route('admin.reports.expenses.index');
    }

    public function destroy(Request $request)
    {
        $data = $request->validate([
            'expense_id' => ['required', 'integer', Rule::exists('business_expenses', 'id')],
        ]);

        BusinessExpense::query()->whereKey($data['expense_id'])->delete();

        Toastr::success('Expense deleted.', 'Success');

        return redirect()->route('admin.reports.expenses.index');
    }
}
