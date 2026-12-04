<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Courierapi;
use App\Models\Order;
use App\Services\CourierFraudService;
use Illuminate\Http\Request;

class CourierSettingsController extends Controller
{
    /**
     * The one courier API screen.
     *
     * Both supported providers are always rendered, even before their first
     * save: firstOrNew() gives the form empty fields instead of hiding the
     * courier behind a missing row. Saving is handled by
     * CourierController::update() - one validator and one connection tester
     * for both this page and the API.
     */
    public function index()
    {
        $couriers = collect(['steadfast', 'pathao'])
            ->map(fn (string $type) => Courierapi::query()->firstOrNew(['type' => $type]));

        return view('backEnd.courier.settings', compact('couriers'));
    }

    /**
     * Sync existing orders with courier fraud check
     */
    public function syncOrdersWithCourier(Request $request)
    {
        $request->validate([
            'limit' => 'integer|min:1|max:100',
        ]);

        $limit = $request->input('limit', 50);
        
        // Get orders that don't have fraud check data
        // The two "not scored yet" columns belong to ONE grouped condition.
        // Written as whereNull()->orWhereNull()->whereHas(), the OR escaped the
        // phone filter and every unscored order without a shipping row was
        // selected too.
        $orders = Order::query()
            ->where(function ($q) {
                $q->whereNull('risk_label')
                  ->orWhereNull('risk_score_percent');
            })
            ->whereHas('shipping', function ($q) {
                $q->whereNotNull('phone');
            })
            ->with('shipping')
            ->limit($limit)
            ->get();

        $results = [];
        $fraudService = app(CourierFraudService::class);

        foreach ($orders as $order) {
            $phone = $order->shipping->phone ?? null;
            if (!$phone) {
                continue;
            }

            /*
             * Checkout parity: courier APIs first, local history second.
             *
             * This used to ask the local delivery history first and the live
             * APIs only when that returned nothing. That is the reverse of
             * checkPhone(), which checkout runs, so the same phone could carry
             * a local-only label here and a cross-merchant courier label at
             * checkout. checkAndAttachToOrder() is the one entry point both
             * paths use, so the two can no longer disagree.
             */
            $check = $fraudService->checkAndAttachToOrder($order, $phone, null, 'sync');

            if ($check) {
                $results[] = [
                    'order_id' => $order->id,
                    'invoice_id' => $order->invoice_id,
                    'phone' => $phone,
                    'risk_label' => $check->risk_label,
                    'success_rate' => $check->success_rate_percent,
                ];
            }
        }

        return response()->json([
            'status' => 'completed',
            'processed' => count($results),
            'results' => $results,
        ]);
    }
}
