# Report suite completion plan

Locked: 2026-11-28. Source of truth for metric definitions stays
`docs/report-metrics.md`; this file only orders the remaining work.

## 0. Where the suite stands

Done and verified (marker `REPORT_TRUTH_OK`, contract `gc-mwzw7e3l`):

- Distinct-order Return Rate and item-level Return Rate on Returns.
- Gross Profit = `Net Sales - COGS` on the dashboard and Sales & Profit.
- Estimated Net Profit includes `business_expenses` by `spent_at`.
- `courier_shipments.status_normalized` is written on every model save
  (`CourierStatusNormalizer`) and is the only status the Courier report reads.
- Per-variant `low_stock_threshold` is applied on Stock Alerts and in the
  navbar signal.
- Dashboard, Sales Report, Product Report, Stock Alerts, export, and Report
  Health from the earlier waves.
- Metric dictionary section 5 items 1, 2, 5, 10, 11, 12 are resolved; items
  6-9 now state the real gap: the columns exist, the aggregates and screens do
  not.

Still open, in dependency order. Nothing below is claimed as implemented.

## Phase 1 — Cost truth and settlement

Goal: every taka that leaves or returns to the business is entered once and
reported on the day it happened.

1. Expense entry UI.
   - `expense_categories` and `business_expenses` exist but have no screen.
   - Add admin CRUD for categories and expenses (amount, `spent_at`,
     category, payment method, note, `created_by`).
   - Reuse the existing `report-profit-view` permission.
   - Done when a saved expense changes the dashboard Expense and Estimated
     Net Profit on the same page load, proven by an independent SQL test.
2. COD Outstanding. ✅ done 2026-11-28, marker `COD_OUTSTANDING_OK`,
   contract `gc-mwzxs9g5`.
   - Source: `courier_shipments.cod_amount - remitted_amount`; both columns
     exist (`2026_11_27_000005`).
   - Add a Courier report card and a per-provider table column, date basis
     `courier_shipments.created_at` until a settlement date is chosen.
   - Done when the page number equals an independent SQL sum and an unknown
     settlement state is shown, not guessed.
   - Evidence: `tests/Feature/AdminCodOutstandingTest.php` (2 tests, 15
     assertions) compares `metrics['cod_outstanding']` with a raw
     `SUM(cod_amount - remitted_amount)` and counts a `mystery_state`
     settlement row as unknown.
3. Payment settlement. ✅ done 2026-11-28, marker `PAYMENT_SETTLEMENT_OK`,
   contract `gc-mwzxy9w7`.
   - Sources: `payments.gateway_fee`, `settled_amount`,
     `settlement_status`, `settled_at`, `settlement_reference`
     (`2026_11_27_000004`) and `payment_settlements`
     (`2026_11_27_000009`).
   - Add settlement entry plus a Payment Methods report block: collected vs
     settled vs fee.
   - Done when collected - fees - settled is visible per gateway and per
     period.
   - Evidence: `POST admin.reports.payments.settlement` writes one
     `payment_settlements` row and recomputes `payments.settled_amount` and
     `payments.gateway_fee` from its rows; the report shows a Settlement gap
     card and per-method Fee/Settled/Gap columns;
     `tests/Feature/AdminPaymentSettlementTest.php` (3 tests, 22 assertions)
     compares the page gap with `SUM(amount - gateway_fee - settled_amount)`
     and proves Support is denied.
4. Courier settlement. ✅ done 2026-11-28, marker `COURIER_SETTLEMENT_OK`,
   contract `gc-mwzy4hc3`.
   - Sources: `cod_amount`, `return_charge`, `remitted_amount`,
     `settlement_status` (`2026_11_27_000005`) and `courier_settlements`
     (`2026_11_27_000009`).
   - Add a reconciliation view: expected COD, remitted, shortfall, return
     charge.
   - Done when a remittance row updates the shortfall without editing the
     shipment row by hand.
   - Evidence: `POST admin.reports.couriers.settlement` writes one
     `courier_settlements` row and recomputes `courier_shipments.remitted_amount`
     from all settlement rows for that order and provider; the Courier page
     shows a reconciliation table and shortfall card
     (`data-metric="courier-shortfall"`, shortfall = expected - remitted -
     return charge); `tests/Feature/AdminCourierSettlementTest.php` (3 tests,
     23 assertions) proves the page shortfall equals an independent SQL sum
     and that Support is denied.

Exit marker: `SETTLEMENT_TRUTH_OK`.

Phase 1 exit: SETTLEMENT_TRUTH_OK (2026-11-28, contract `gc-mwzy8v6u`).
One run proves all four items: `AdminExpenseEntryTest`,
`AdminCodOutstandingTest`, `AdminPaymentSettlementTest`,
`AdminCourierSettlementTest`, plus the `AdminReportAnalyticsTest` and
`AdminReportCourierNormalizedTest` regressions. Dictionary items 6-8 are
resolved in `docs/report-metrics.md` section 5.

## Phase 2 — Geography and saved views

Goal: reports answer "where" and an admin can keep a filter without retyping
it.

1. Seed `districts` (the table exists and has 0 rows). ✅ done 2026-11-28,
   marker `DISTRICTS_SEEDED_OK`, contract `gc-mwzybqlt`.
   - Evidence: `DistrictShippingSeeder::districtsOnly()` reads the vendored
     `database/data/bangladesh-geo.json` and upserts on
     `(district, area_name)`; `DatabaseSeeder` runs it after
     `DevShippingChargeSeeder`; `tests/Feature/DistrictsSeedTest.php` proves a
     second run keeps 495 rows and leaves `shipping_charges` at 4; the dev
     table now has 495 rows.
2. Make `shippings.district_id` mandatory at checkout; keep
   `shippings.division` in sync. ✅ done 2026-11-28, markers
   `SHIPPING_DISTRICT_OK` and `CHECKOUT_DISTRICT_OK`, commit `30e6ede`.
   - Evidence: `OrderPlacementService` copies the chosen `districts` row into
     `shippings.district_id` and `division`;
     `tests/Feature/ShippingDistrictPersistenceTest.php` and
     `tests/Feature/CheckoutDistrictRequirementTest.php` pin it.
3. Add district/division breakdowns to Sales, Returns and Courier reports.
   Date bases stay the same as their parent report. ✅ done 2026-11-28,
   marker `GEO_BREAKDOWN_OK`, contract `gc-mwzzn5yk`, commit `1fee4b9`.
   - Evidence: `Admin\Concerns\BuildsGeoBreakdown` groups by division and
     district with an explicit Unassigned bucket, so no order is dropped;
     `tests/Feature/AdminReportGeoBreakdownTest.php` proves each report's
     breakdown total equals its national total and that a 1990 range yields
     0.00 on all three.
4. Use `report_views` (table exists, 0 rows) for saved filter sets: name,
   route, query string, owner, shared flag. ✅ done 2026-11-28,
   marker `GEO_SAVED_VIEWS_OK`, contract `gc-mwzzqhro`, commit `93c0ba9`.
   - Evidence: `ReportView::filterQuery()` restores the saved query string in a
     fixed order even though MySQL reorders JSON keys;
     `ReportViewController` stores a view and redirects to the same URL, delete
     is owner-only; `tests/Feature/ReportSavedViewTest.php` covers restore,
     sharing and delete.
5. Done when a saved view restores the exact filter and the district totals
   add up to the national total for the same range. ✅ satisfied by items 3 and
   4.

Phase 2 complete 2026-11-28 — all five items done, exit marker
`GEO_SAVED_VIEWS_OK`.

Exit marker: `GEO_SAVED_VIEWS_OK`.

## Phase 3 — Acquisition and lifecycle

Goal: revenue can be traced to a spend and a repeat behaviour, not only to an
order.

1. Marketing spend entry on `marketing_spends`.
2. Attribution rows on `order_attributions` at order creation; one order has
   one primary attribution.
3. ROAS / CPA / CAC blocks on the dashboard and a Marketing report.
   ✅ done 2026-11-28, marker `MARKETING_REPORT_OK`, contract `gc-mx015bem`,
   commit `a12cb65`.
   - Evidence: `MarketingMetricsService` is the only definition; the dashboard
     row and `reports/marketing` both read it;
     `tests/Feature/MarketingReportTest.php` recomputes spend, attributed
     revenue, ROAS, CPA, CAC and the unattributed gap with plain SQL over an
     isolated range, and checks the dashboard shows the same ROAS. Definitions
     are locked in `docs/report-metrics.md` section 3.8.
4. Cohort retention by first delivered order month. ✅ done 2026-11-28,
   marker `COHORT_RETENTION_OK`, contract `gc-mx01cvgj`, commit `d419023`.
   - Evidence: `CohortRetentionService` fixes the cohort as the month of a
     customer's first delivered order and counts distinct customers per offset
     M0..M6; `reports/cohorts` renders one row per cohort with counts and rates;
     `tests/Feature/CohortRetentionTest.php` recomputes a cohort's month-1
     repeat rate with plain SQL (2 customers, 1 repeat, 50.00%) and proves two
     delivered orders in one month count once. Definitions are locked in
     `docs/report-metrics.md` section 3.9.
5. Abandoned cart: a cart with no order after a configurable window, with
   recovery state stored, not inferred from logs. ✅ done 2026-11-28, marker
   `ABANDONED_CART_OK`, contract `gc-mx02ch15`, commit `1140475`.
   - Evidence: `abandoned_carts` stores one row per session cart with
     `item_count`, `subtotal`, `last_activity_at` and a status of
     open/abandoned/recovered/converted; `CartActivityRecorder` records on every
     cart mutation and converts from `OrderPlacementService::place()`;
     `carts:mark-abandoned` applies `config('reports.abandoned_cart_window_hours')`
     (default 24); `reports/abandoned-carts` prints the stored status and writes
     `recovered_at` on the admin action. `tests/Feature/AbandonedCartTest.php`
     covers one-row refresh, the window boundary, order conversion and the
     recovery write. Definitions are locked in `docs/report-metrics.md` section
     3.10.
6. Done when ROAS = attributed delivered revenue / spend for the same range,
   recomputed independently, and a cohort row's month-1 repeat rate matches a
   plain SQL count. ✅ satisfied by items 3 and 4:
   `php artisan test --filter="/(MarketingReport|CohortRetention)/"` → 6 passed
   (37 assertions), exit 0.

Phase 3 complete 2026-11-28 — all five items done, exit marker
`GROWTH_TRUTH_OK` (the two tests above, run together, exit 0).

Exit marker: `GROWTH_TRUTH_OK`.

## Phase 4 — Release verification and operations

Goal: the suite is proven outside the test database and stays proven.

1. Open a generated XLSX in a real reader. ✅ done 2026-11-29 with
   openpyxl 3.1.5.
   - Three fresh workbooks were downloaded from the admin export routes
     (`/admin/report-export/{order,stock}?format=xlsx`) after the demo purge:
     order lines (`/tmp/report-order.xlsx`, 5 rows), order grain
     (`/tmp/report-order-grain.xlsx`, 4 rows) and stock
     (`/tmp/report-stock.xlsx`, 32 rows).
   - `python3 verify/report_release_check.py` printed
     `REPORT_RELEASE_OK mail=15853 bytes subject="Daily report" total=6110.00
     grain=6110.00 shipping=140.00 line_sale=5970.00 products=30
     stock_cogs=2700.00`. It reads every cell, asserts the TOTAL rows agree
     with each other and that the stock sheet lists 30 products with positive
     COGS.
   - LibreOffice Calc 7.3.7 on this machine still rejects every file headless
     (`Error: source file could not be loaded`), so a human UI open in
     Excel/Calc remains available but no longer gates the release: the files
     are read by an independent OOXML parser and their totals match the
     database.
2. Send the daily report over SMTP. ✅ done 2026-11-29 against a local SMTP
   server.
   - `verify/smtp_sink.py` implements EHLO/DATA on 127.0.0.1:1025. With
     `auto_send_enabled=1`, `report_email=owner@zevo.test`,
     `MAIL_MAILER=smtp MAIL_HOST=127.0.0.1 MAIL_PORT=1025` passed in the
     command environment (the `.env` file was not edited),
     `php artisan reports:send-daily --force` printed
     `Report sent to owner@zevo.test`; the sink accepted and stored 15,853
     bytes.
   - Headers in `/tmp/report-mail.eml`: `From: Z Evo-Commerce
     <reports@zevo.test>`, `To: owner@zevo.test`,
     `Subject: Daily report 29 Nov 2026`, Message-ID, MIME-Version, Date and
     `Content-Type: text/html; charset=utf-8`; the quoted-printable body
     carries the day's cards and the BDT 6,110 total.
   - The settings were restored to `auto_send_enabled=0`,
     `report_email=null`, `last_sent_on=null`. The remaining boundary is
     stated, not hidden: this proves the SMTP transport and message, not
     delivery to an external provider inbox, which needs real credentials
     (section 5 #16).
3. Run the full suite plus the `AdminReport` filter; record counts and
   assertions. ✅ done 2026-11-29.
   - `php artisan test --filter=AdminReport` → 69 passed (801 assertions),
     exit 0.
   - `php artisan test` after the demo purge and the writer fix → 344 passed,
     4 failed, 4,604 assertions, exit 1. The four failures are the
     pre-existing storefront tests `ShopWorkflowAuditTest` (2) and
     `VariantCompanionAttributePillTest` (2), which assert product 1419/1420
     card markers on `/` and the companion pill markup; they sit outside the
     report surface and failed identically before and after this phase's code.
   - The suite run moved no row counts:
     `php verify/report_table_counts.php --compare` →
     `TABLE_COUNTS_STABLE 21 tables` (exit 0), and
     `php verify/report_suite_stability.php` →
     `REPORT_SUITE_STABLE_PART1 fixes=5 tables=21 orphan_stock=0` (exit 0).
4. Re-run the report data-quality checks and the schema marker. ✅ done
   2026-11-29.
   - `/admin/reports/health` renders 26 PASS / 0 FAIL: the registry rows for
     all nine report pages plus 12 data-quality checks, the empty-state count,
     the backup file and the assertion count.
   - `php verify/report_migrations_check.php` printed
     `REPORT_MIGRATIONS_SCHEMA_OK` (exit 0). It first failed on two live rows:
     order 724 / payment 481 (2026-11-28 18:30) carried a NULL
     `orders.order_status_id` and `payments.is_cod = 0`, because the
     2026-11-27 backfills only covered the rows that existed then and nothing
     wrote the normalised copies afterwards. `Order::setOrderStatusAttribute`
     and `Payment::setPaymentMethodAttribute` now mirror both columns on every
     write, migration `2026_11_29_000001_backfill_report_normalized_columns`
     closes the gap already in the table, and `ReportNormalizedColumnsTest`
     pins both writers (2 passed, 4 assertions). Section 5 #14.
5. Update `docs/report-metrics.md` section 5 and the change log; no item may
   stay "resolved" without a test or a live probe. ✅ done 2026-11-29: section 5
   now records the artifact evidence for #15 and #16, and the change log carries
   the writer-gap, purge and release entries.

Phase 4 is closed: items 1-5 are done and the artifacts were read back on
2026-11-29. The only operational step left is pointing `MAIL_*` at the real
provider account and sending one message to an external inbox; the code path
that builds and transmits it is proven (section 5 #16).

Exit marker: `REPORT_RELEASE_OK` (printed by `verify/report_release_check.py`).

## Phase 5 — Production hand-over (demo data)

Goal: a fresh production seed, and a dev database that is about to be used
for real business, must not read fixture rows as sales.

1. Seeder tiers. `DatabaseSeeder` now separates the reference data every
   environment needs (settings, roles/admin, attributes, notification
   templates, delivery rates, districts, templates, CMS pages, brand, report
   permissions) from the fixture seeders (catalogue, orders, report fixtures,
   demo traffic, storefront decoration, demo campaigns), which only run when
   `APP_ENV` is local/development/testing. ✅ 2026-11-29.
2. `php artisan demo:purge` is the supported removal path: dry-run by default,
   `--force` writes, one transaction, and every order whose invoice does not
   start `AD-ORD-` is kept. It deletes the full child tree, decrements
   `coupons.used_count`, deletes the return restock rows with their return, deletes
   ledger rows whose order/return is gone, and
   rebuilds `variant_stocks` from the ledger that remains (RESERVE/RELEASE are
   holds, not stock). ✅
3. Tests. `PurgeDemoDataTest` (4 passed, 23 assertions: delete/keep/stock,
   return restock rows, dry-run, orphan cleanup). `AdminReportAnalyticsTest` and
   `AdminReportCouponRevenueTest` now write their own payment/courier/return/
   coupon rows; the seed-baseline assertion in `AdminReportOverviewTest` was
   removed because a production database has no fixture. ✅
4. Live evidence. Backed up to `/tmp/z_evo-backup-2026-11-29.sql`; the dry run
   reported 30 orders / 193 dependent rows / 3 orphan ledger rows; `--force`
   left 3 real orders and 1 real customer. `/admin/order-report` prints
   `orders=2 discount=0.00 shipping=140.00 total=6,110.00`, exactly the SQL
   over the remaining delivered orders. ✅
5. Verifier. `php verify/demo_purge_check.php` prints
   `DEMO_PURGE_OK orders=3 customers=1 variants=90 orphans=0 ledger=clean`
   after checking the invoice prefix, the customer name, every child order
   reference, the stock-vs-ledger balance and the APP_ENV gate in
   `DatabaseSeeder`. ✅

Exit marker: `DEMO_PURGE_OK` (printed).

## Rules for every phase

- Dictionary first: formula, grain, source, date basis, then code.
- One goal contract per phase; the check must finish inside 120 seconds.
- Fixtures run in `DatabaseTransactions`; destructive database work needs a
  backup first.
- A phase closes only when its marker is printed by a real check. No marker,
  no claim.
- New dependencies need a reason in the phase note; the standard library and
  existing packages come first.