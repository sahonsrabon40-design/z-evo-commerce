<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Remove the development fixture orders and the customers they invented.
 *
 * The report pages read the real database, so a dev fixture that lives in
 * that database is indistinguishable from a sale. This command is the only
 * supported way to take the AD-ORD-* fixture back out of a database that is
 * about to be used for real business: it deletes every dependent row in one
 * transaction, rebuilds the affected stock balances from the remaining
 * ledger, and keeps every order the seeder did not create.
 *
 * Without --force it only reports what it would delete, so it is safe to run
 * on a production database before deciding. It also cleans ledger rows whose
 * order or return no longer exists, which makes a second run after a partial
 * delete safe.
 */
class PurgeDemoData extends Command
{
    protected $signature = 'demo:purge
        {--prefix=AD-ORD- : Invoice prefix that marks an order as demo}
        {--force : Delete the rows; without this flag the command only reports the plan}';

    protected $description = 'Remove the seeded AD-ORD-* demo orders, their customers and dependent rows';

    public function handle(): int
    {
        $orderIds = $this->demoOrderIds();
        $returnIds = $this->demoReturnIds($orderIds);
        $shipmentIds = $this->demoShipmentIds($orderIds);
        $customerIds = $this->demoCustomerIds();
        $orphanMovements = $this->orphanMovementRows();

        if ($orderIds === [] && $customerIds === [] && $orphanMovements->isEmpty()) {
            $this->info('No demo orders, demo customers or orphan ledger rows found; nothing to purge.');

            return self::SUCCESS;
        }

        $this->table(['table', 'rows'], $this->plan($orderIds, $returnIds, $shipmentIds, $customerIds, $orphanMovements->count()));

        if (! $this->option('force')) {
            $this->warn('Dry run: nothing was deleted. Re-run with --force to purge.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($orderIds, $returnIds, $shipmentIds, $orphanMovements) {
            // Rebuild every affected variant from the ledger that remains, not
            // by subtracting the fixture delta: a previous test run may have
            // left a movement whose projection was already reset.
            $variants = $this->affectedVariants($orderIds, $returnIds, $orphanMovements);

            $this->deleteDependents($orderIds, $returnIds, $shipmentIds);

            DB::table('abandoned_carts')->whereIn('order_id', $orderIds)->update(['order_id' => null]);
            DB::table('orders')->whereIn('id', $orderIds)->delete();

            if ($orphanMovements->isNotEmpty()) {
                DB::table('inventory_movements')->whereIn('id', $orphanMovements->pluck('id'))->delete();
            }

            $this->rebuildStock($variants);

            // A tagged customer who placed a real order in the meantime stays.
            $customers = $this->demoCustomerIds();
            $stillUsed = $customers === [] ? [] : DB::table('orders')->whereIn('customer_id', $customers)->pluck('customer_id')->all();
            $orphans = array_values(array_diff($customers, $stillUsed));

            if ($orphans !== []) {
                DB::table('customers')->whereIn('id', $orphans)->delete();
            }
        });

        $this->info('Purged ' . count($orderIds) . ' demo orders and ' . $orphanMovements->count() . ' orphan ledger rows with their dependent rows.');
        $this->line('Orders left in the database: ' . DB::table('orders')->count() . '.');

        return self::SUCCESS;
    }

    /** Invoice prefix owned by DevOrderSeeder (docs/DEV-ORDER-SEED-2026-11-16.md). */
    private function prefix(): string
    {
        return (string) ($this->option('prefix') ?: 'AD-ORD-');
    }

    /** @return array<int, int> */
    private function demoOrderIds(): array
    {
        return DB::table('orders')
            ->where('invoice_id', 'like', $this->prefix() . '%')
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** @param array<int, int> $orderIds @return array<int, int> */
    private function demoReturnIds(array $orderIds): array
    {
        return $orderIds === [] ? [] : DB::table('order_returns')->whereIn('order_id', $orderIds)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** @param array<int, int> $orderIds @return array<int, int> */
    private function demoShipmentIds(array $orderIds): array
    {
        return $orderIds === [] ? [] : DB::table('courier_shipments')->whereIn('order_id', $orderIds)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** @return array<int, int> */
    private function demoCustomerIds(): array
    {
        return DB::table('customers')
            ->where('name', 'like', 'Adora Dev Customer%')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** @return \Illuminate\Support\Collection<int, object> */
    private function orphanMovementRows()
    {
        return DB::table('inventory_movements as m')
            ->leftJoin('orders as o', function ($join) {
                $join->on('o.id', '=', 'm.ref_id')->where('m.ref_type', '=', 'order');
            })
            ->leftJoin('order_returns as r', function ($join) {
                $join->on('r.id', '=', 'm.ref_id')->where('m.ref_type', '=', 'return');
            })
            ->where(function ($query) {
                $query->where(function ($inner) {
                    $inner->where('m.ref_type', 'order')->whereNull('o.id');
                })->orWhere(function ($inner) {
                    $inner->where('m.ref_type', 'return')->whereNull('r.id');
                });
            })
            ->get(['m.id', 'm.variant_id']);
    }

    /** @return array<int, array{0: string, 1: int}> */
    private function plan(array $orderIds, array $returnIds, array $shipmentIds, array $customerIds, int $orphanMovements): array
    {
        $counts = [
            'orders' => $orderIds === [] ? 0 : DB::table('orders')->whereIn('id', $orderIds)->count(),
            'order_details' => $orderIds === [] ? 0 : DB::table('order_details')->whereIn('order_id', $orderIds)->count(),
            'payments' => $orderIds === [] ? 0 : DB::table('payments')->whereIn('order_id', $orderIds)->count(),
            'shippings' => $orderIds === [] ? 0 : DB::table('shippings')->whereIn('order_id', $orderIds)->count(),
            'order_returns' => $returnIds === [] ? 0 : DB::table('order_returns')->whereIn('id', $returnIds)->count(),
            'order_return_items' => $returnIds === [] ? 0 : DB::table('order_return_items')->whereIn('order_return_id', $returnIds)->count(),
            'courier_shipments' => $shipmentIds === [] ? 0 : DB::table('courier_shipments')->whereIn('id', $shipmentIds)->count(),
            'courier_events' => $orderIds === [] ? 0 : DB::table('courier_events')->whereIn('order_id', $orderIds)->count(),
            'coupon_usages' => $orderIds === [] ? 0 : DB::table('coupon_usages')->whereIn('order_id', $orderIds)->count(),
            'inventory_reservations' => $orderIds === [] ? 0 : DB::table('inventory_reservations')->whereIn('order_id', $orderIds)->count(),
            'inventory_movements' => $orderIds === [] ? 0 : DB::table('inventory_movements')->where('ref_type', 'order')->whereIn('ref_id', $orderIds)->count(),
            'orphan_ledger_rows' => $orphanMovements,
            'customers' => count($customerIds),
        ];

        $rows = [];
        foreach ($counts as $table => $count) {
            $rows[] = [$table, $count];
        }

        return $rows;
    }

    /**
     * Variants whose stock could be affected by this purge: the fixture lines
     * and any movement row that already points at a missing order/return.
     *
     * @param array<int, int> $orderIds @param array<int, int> $returnIds
     * @param \Illuminate\Support\Collection<int, object> $orphanMovements
     * @return array<int, int>
     */
    private function affectedVariants(array $orderIds, array $returnIds, $orphanMovements): array
    {
        $variants = $orphanMovements->pluck('variant_id')->map(fn ($id) => (int) $id)->all();

        $query = DB::table('inventory_movements');

        if ($orderIds !== [] || $returnIds !== []) {
            $query->where(function ($inner) use ($orderIds, $returnIds) {
                if ($orderIds !== []) {
                    $inner->where(function ($order) use ($orderIds) {
                        $order->where('ref_type', 'order')->whereIn('ref_id', $orderIds);
                    });
                }

                if ($returnIds !== []) {
                    $inner->orWhere(function ($return) use ($returnIds) {
                        $return->where('ref_type', 'return')->whereIn('ref_id', $returnIds);
                    });
                }
            });

            foreach ($query->distinct()->pluck('variant_id') as $variantId) {
                $variants[] = (int) $variantId;
            }
        }

        return array_values(array_unique($variants));
    }

    /** @param array<int, int> $orderIds @param array<int, int> $returnIds @param array<int, int> $shipmentIds */
    private function deleteDependents(array $orderIds, array $returnIds, array $shipmentIds): void
    {
        if ($returnIds !== []) {
            DB::table('order_return_items')->whereIn('order_return_id', $returnIds)->delete();
            DB::table('order_returns')->whereIn('id', $returnIds)->delete();
            // The restock rows point at the return, not at the order, so they
            // would survive the order movement delete and leave the ledger
            // claiming stock that the fixture order returned.
            DB::table('inventory_movements')->where('ref_type', 'return')->whereIn('ref_id', $returnIds)->delete();
        }

        if ($shipmentIds !== []) {
            DB::table('courier_events')->whereIn('shipment_id', $shipmentIds)->delete();
            DB::table('courier_shipments')->whereIn('id', $shipmentIds)->delete();
        }

        if ($orderIds === []) {
            return;
        }

        $this->restoreCouponCounters($orderIds);

        foreach (['coupon_usages', 'order_attributions', 'courier_settlements', 'payments', 'shippings', 'order_details', 'inventory_reservations', 'courier_events'] as $table) {
            DB::table($table)->whereIn('order_id', $orderIds)->delete();
        }

        DB::table('inventory_movements')->where('ref_type', 'order')->whereIn('ref_id', $orderIds)->delete();
    }

    /** @param array<int, int> $orderIds */
    private function restoreCouponCounters(array $orderIds): void
    {
        $used = DB::table('coupon_usages')
            ->selectRaw('coupon_id, COUNT(*) AS uses')
            ->whereIn('order_id', $orderIds)
            ->groupBy('coupon_id')
            ->get();

        foreach ($used as $row) {
            DB::table('coupons')
                ->where('id', $row->coupon_id)
                ->where('used_count', '>=', (int) $row->uses)
                ->decrement('used_count', (int) $row->uses);
        }
    }

    /**
     * Rebuild variant_stocks from the ledger that remains.
     *
     * on_hand = every movement that moves goods (RESERVE/RELEASE are holds,
     * not stock); damaged = the damaged bucket; available = on_hand - damaged.
     *
     * @param array<int, int> $variantIds
     */
    private function rebuildStock(array $variantIds): void
    {
        if ($variantIds === []) {
            return;
        }

        $remaining = DB::table('inventory_movements')
            ->whereIn('variant_id', $variantIds)
            ->whereNotIn('type', ['RESERVE', 'RELEASE'])
            ->selectRaw("variant_id, SUM(qty_delta) AS on_hand, SUM(CASE WHEN bucket = 'damaged' THEN qty_delta ELSE 0 END) AS damaged")
            ->groupBy('variant_id')
            ->get()
            ->keyBy('variant_id');

        $updates = [];
        $now = now();

        foreach ($variantIds as $variantId) {
            $row = $remaining->get($variantId);
            $onHand = (int) ($row->on_hand ?? 0);
            $damaged = (int) ($row->damaged ?? 0);

            $updates[] = [
                'variant_id' => $variantId,
                'on_hand' => $onHand,
                'damaged' => $damaged,
                'available' => $onHand - $damaged,
                'updated_at' => $now,
            ];
        }

        DB::table('variant_stocks')->upsert($updates, ['variant_id'], ['on_hand', 'damaged', 'available', 'updated_at']);
    }
}
