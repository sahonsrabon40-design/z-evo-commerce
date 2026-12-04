<?php

/**
 * Production hand-over check: no demo fixture may still be readable as a sale.
 *
 *   php verify/demo_purge_check.php
 *
 * Prints DEMO_PURGE_OK and exits 0 only when:
 *   - no order carries the AD-ORD-* fixture invoice prefix,
 *   - no customer carries the 'Adora Dev Customer' fixture name,
 *   - no child row points at a missing order (the purge left no orphan),
 *   - every variant_stocks balance equals its OPENING_BALANCE plus the real
 *     SALE/RETURN movements that remain,
 *   - DatabaseSeeder still gates the fixture seeders on APP_ENV.
 */

$root = dirname(__DIR__);

$env = [];
foreach (file($root . '/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    if (preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*)$/', $line, $m)) {
        $env[$m[1]] = trim($m[2], " \t\"'");
    }
}

$pdo = new PDO(
    sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        $env['DB_HOST'] ?? '127.0.0.1',
        $env['DB_PORT'] ?? '3306',
        $env['DB_DATABASE'] ?? ''
    ),
    $env['DB_USERNAME'] ?? 'root',
    $env['DB_PASSWORD'] ?? '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$failures = [];

$demoOrders = (int) $pdo->query("SELECT COUNT(*) FROM orders WHERE invoice_id LIKE 'AD-ORD-%'")->fetchColumn();
if ($demoOrders !== 0) {
    $failures[] = "AD-ORD-* orders still present: {$demoOrders}";
}

$demoCustomers = (int) $pdo->query("SELECT COUNT(*) FROM customers WHERE name LIKE 'Adora Dev Customer%'")->fetchColumn();
if ($demoCustomers !== 0) {
    $failures[] = "demo customers still present: {$demoCustomers}";
}

$orphanTables = [
    'order_details' => ['order_id', 'orders'],
    'payments' => ['order_id', 'orders'],
    'shippings' => ['order_id', 'orders'],
    'order_returns' => ['order_id', 'orders'],
    'coupon_usages' => ['order_id', 'orders'],
    'courier_shipments' => ['order_id', 'orders'],
    'courier_events' => ['order_id', 'orders'],
    'inventory_reservations' => ['order_id', 'orders'],
    'order_attributions' => ['order_id', 'orders'],
];

$orphans = 0;
foreach ($orphanTables as $table => [$column, $parent]) {
    $sql = "SELECT COUNT(*) FROM `{$table}` t LEFT JOIN `{$parent}` p ON p.id = t.`{$column}` WHERE t.`{$column}` IS NOT NULL AND p.id IS NULL";
    $orphans += (int) $pdo->query($sql)->fetchColumn();
}

$ledgerOrphans = (int) $pdo->query("SELECT COUNT(*) FROM inventory_movements m LEFT JOIN orders o ON o.id = m.ref_id AND m.ref_type = 'order' WHERE m.ref_type = 'order' AND o.id IS NULL")->fetchColumn();
$orphans += $ledgerOrphans;

if ($orphans !== 0) {
    $failures[] = "child rows pointing at a missing order: {$orphans}";
}

$mismatched = $pdo->query(
    "SELECT COUNT(*) FROM (
        SELECT s.variant_id
        FROM variant_stocks s
        LEFT JOIN (
            SELECT variant_id,
                   SUM(CASE WHEN type = 'OPENING_BALANCE' THEN qty_delta ELSE 0 END)
                 + SUM(CASE WHEN type IN ('SALE', 'RETURN', 'RETURN_DAMAGED') THEN qty_delta ELSE 0 END) AS expected
            FROM inventory_movements
            GROUP BY variant_id
        ) m ON m.variant_id = s.variant_id
        WHERE s.on_hand <> COALESCE(m.expected, 0)
    ) x"
)->fetchColumn();

if ((int) $mismatched !== 0) {
    $failures[] = "variant_stocks rows that disagree with the ledger: {$mismatched}";
}

$seeder = (string) file_get_contents($root . '/database/seeders/DatabaseSeeder.php');
if (! str_contains($seeder, "environment(['local', 'development', 'testing'])") || ! str_contains($seeder, 'DevOrderSeeder::class')) {
    $failures[] = 'DatabaseSeeder no longer gates the fixture seeders on APP_ENV';
}

if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, "FAIL {$failure}\n");
    }
    fwrite(STDERR, "DEMO_PURGE_CHECK_FAILED\n");
    exit(1);
}

$orders = (int) $pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn();
$customers = (int) $pdo->query('SELECT COUNT(*) FROM customers')->fetchColumn();
$variants = (int) $pdo->query('SELECT COUNT(*) FROM variant_stocks')->fetchColumn();

echo "DEMO_PURGE_OK orders={$orders} customers={$customers} variants={$variants} orphans=0 ledger=clean\n";
exit(0);
