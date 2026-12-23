# Work log — Stock flow balance audit

Date: 2026-12-12
Topic: Stock take, receiving, sales deductions, and inventory balances

## Scope and method

- Read-only code trace of receiving, stock-take completion, checkout deduction,
  adjustments, damage write-offs, serialized stock, and the shared inventory
  ledger/current-stock synchronization path.
- Read-only aggregate checks against the configured local MySQL database
  `centrix_erp`; no product, branch, sale, or customer identifiers were
  collected in the audit output.
- Feature tests ran against the dedicated `pos_erp_test` database. No code,
  stock, or accounting records were changed.
- Prior serialized-inventory context: [2026-11-29 serial inventory work log](./WORKLOG_2026-11-29_SERIAL-INVENTORY.md).

## Findings

### Receipt journals do not convert base quantity to package quantity

`StockReceiveService` posts stock quantities in base units, while
`StockCostCalculation` documents receipt cost as per purchase/package unit and
values base quantities as `base_qty / conversion_factor * unit_cost`.
`PurchaseReceiveJournalService` currently journals
`units_received * cost_price` without that conversion. For a product with a
conversion factor greater than one, the receipt journal value is overstated by
that factor even though its debit and credit still balance each other.
`StockChainReportService` uses the same unconverted quantity-times-cost pattern
for `total_received`.

No journal or report data was changed. A correction needs focused accounting
tests for both ordinary and converted UOM receipts before release.

### Live ledger snapshots need reconciliation

Read-only aggregate checks on `centrix_erp` found:

- 575 current-stock rows; every location with a corresponding ledger movement
  matches its latest `quantity_after`.
- 9 nonzero Store balances have no Store ledger history; no nonzero Shop
  balance was missing ledger history.
- No current location balance exceeded 1,000,000; the maximum was 266,752.
- 151,371 inventory transactions contained 1,154 rows where
  `quantity_after != quantity_before + quantity_change` (tolerance 0.0001),
  and 61 rows where `quantity_before` did not match the previous movement's
  `quantity_after` for that branch/product/location.
- 202 historical snapshots exceeded 1,000,000,000, concentrated in two stock
  keys from 2026-07-25 through 2026-08-13; the maximum snapshot was about
  4.62e37. Later current-stock rows are not at those magnitudes.
- The database has movements through 2026-11; it does not establish balances
  after that point.

The latest-ledger/current-stock agreement alone is therefore insufficient to
certify the inventory history. Root cause and whether the 9 Store balances are
intentional legacy openings remain unverified. Do not repair these rows
automatically; identify the affected products/branches with an authorized
operator, compare against physical counts and source documents, then use
approved stock-take/adjustment workflows.

## Verification

Command:

```text
DB_DATABASE=pos_erp_test php artisan test tests/Feature/StockTakeBalanceTest.php tests/Feature/StockReceiptLedgerTest.php tests/Feature/ManualStockReceiveTest.php tests/Feature/DamageStockTest.php tests/Feature/StockAdjustTest.php tests/Feature/StockReceiveBranchScopeTest.php tests/Feature/SerializedInventoryTest.php
```

Result: 37 passed, 3 failed, 1 skipped. The failures were:

- Combined receipt/take/adjustment test: `CurrentStock::refresh()` queried a
  nonexistent `id` column on the composite-key table after its HTTP operations.
- Amount-product stock-take test: response encoded `sell_by_amount` as `1`,
  while the assertion requires boolean `true`.
- Damage test expected 404 for POST `/current-stock`; the route returned 405.
- One second-branch product-scope test was skipped because the seeded
  organization has no second branch.

Targeted sale command:

```text
DB_DATABASE=pos_erp_test php artisan test tests/Feature/SalesCartCheckoutStockTest.php --filter='test_checkout_completes_sale_and_deducts_ledger|test_mobile_save_order_deducts_ledger_when_timing_is_order_created'
```

The POS checkout/deduction test passed. The mobile case did not reach stock
deduction: checkout returned 422 because its fixture omitted a route required
by the current mobile workflow.

## Next steps

- Reconcile the historical ledger arithmetic/continuity anomalies and the
  9 Store balances with no movement history; retain source-document evidence.
- Correct receipt-journal and stock-chain report UOM conversion with tests.
- Fix or update the stale test assertions separately, then rerun the complete
  inventory flow gate.
- No code changes were made during the initial audit; implementation details
  from the follow-up are recorded below.

## 2026-12-12 follow-up — Store stock take and UOM valuation

### Store stock-take root cause

The configured local database contains the screenshot organization and products,
but not a stock-take session matching the screenshot title. Its latest completed
session has 514 lines per location, no lines marked counted, 124 Store lines
with a nonzero counted/system delta, and no stock-take ledger entries. Current
Store balances exist for the matching products, so Store is a supported and
populated location in this database snapshot.

The backend exposed generic resource writes alongside the intended stock-take
workflow:

- Generic session create/update accepted `status=completed`, bypassing the
  completion operation that posts variance transactions.
- Generic line writes could change `counted_quantity` without setting
  `is_counted`; completion intentionally ignores lines whose `is_counted` is
  false.

### Changes

- Generic session updates requesting completion now delegate to the normal
  stock-take completion path, preserving approval checks, async handling, and
  ledger posting. Creating a session directly as completed is rejected.
- Generic line writes that submit a count mark the line counted. Writes to
  completed sessions/lines and attempts to reopen a completed session are
  rejected. Line writes also validate the parent session against the active
  organization/branch and prevent moving a line between sessions.
- Purchase receipt journal amounts and stock-chain `total_received` now
  convert base quantity to package quantity using the product UOM factor.
- Added regressions for Store count posting/current balance, generic completion
  routing and guards, converted receipt journals, and converted stock-chain
  totals.

### Verification

`php -l` passed on all changed PHP files; `git diff --check` passed.

Focused run against `pos_erp_test`:

```text
DB_DATABASE=pos_erp_test php artisan test tests/Feature/StockTakeBalanceTest.php tests/Feature/StockReceiptLedgerTest.php tests/Feature/OperationalAutoJournalTest.php tests/Feature/StockChainReportTest.php --filter='test_generic_stock_take_updates_apply_store_count_through_completion_workflow|test_generic_stock_take_creation_cannot_start_as_completed|test_stock_receipt_crud_store_posts_inventory_ledger|test_stock_receive_posts_inventory_and_ap_journal|test_stock_chain_returns_monetary_totals_and_current_stock'
```

Result: 5 passed, 35 assertions. The earlier unfiltered inventory run still
has unrelated stale assertions recorded above.

After adding the organization/branch guard to generic line writes, the two
focused stock-take regressions were rerun: 2 passed, 17 assertions.

### Remaining

- No live stock or accounting records were changed. Previously completed
  sessions with unposted counts require an authorized physical/source-document
  reconciliation; deploy-time code cannot safely infer which old counts are
  authoritative.
- Historical ledger arithmetic/continuity anomalies and the nine Store
  balances without ledger history remain open from the initial audit.
- No commit or push was made.

## 2026-12-17 follow-up — queued stock-take completion alert

- Traced `CompleteStockTakeSessionJob` through the stock-take completion
  transaction. The supplied email identifies the job class but omits the
  exception message and stack trace required to distinguish validation,
  database, timeout, or inventory-ledger failures.
- The configured local database has no matching row in `failed_jobs` or
  `system_issue_reports`; no production database or host was queried.
- No source change is justified by the alert alone. Obtain the matching
  System errors & reports entry's `exception_class`, `exception_message`, and
  `technical_detail` (stack trace) before changing completion behavior.
- No code, stock, accounting records, or production infrastructure were
  changed.

## 2026-12-17 follow-up — multi-item inter-branch transfers

- The inter-branch transfer screen only staged one product and posted the
  legacy single-product payload. The existing bulk product-move endpoint is not
  suitable: it relocates all stock and reassigns product ownership.
- Added `POST /api/v1/inventory/branch-transfer/bulk`, accepting a list of
  product codes and base quantities with shared branch, location, and notes
  fields. It validates products within the user's organization and posts all
  lines in one database transaction; any failed line rolls the whole transfer
  back. The original single-item route and response remain unchanged.
- Updated the transfer form to stage multiple products, edit each line's
  quantity, prevent duplicate products, and clear staged lines when the source
  branch changes.

### Verification

- PHP lint, Pint on the new request, and `git diff --check` passed.
- Legacy single-item and multi-item transfer tests passed (2 tests, 15
  assertions). The rollback test initially skipped because its fixture relied
  on a second seeded branch; after making that fixture self-contained, the
  rollback test passed (1 test, 7 assertions).
- Frontend ESLint and production build passed.
- No production stock or database records were changed. No commit or push was
  made.

## 2026-12-17 follow-up — stock-take balances missing from product catalogue

- Traced the discrepancy to stock denormalization. In multi-branch
  organizations, the previous sync updated only a product row assigned to the
  active branch. Organization-wide products (`branch_id IS NULL`) were left
  stale, even though `current_stock` and the stock-take ledger had been updated.
- The current working-tree fix now syncs branch-scoped product rows from that
  branch's balance and organization-wide product rows from the sum of the
  organization's branch balances.
- Extended the end-to-end regression to use an organization-wide product and a
  second branch: receiving 12 units after a store reset updates the product's
  organization total, and completing the take with 9 store / 4 shop units
  preserves the other branch's 5 units in the product total. A further receipt
  after completion is visible both in the closed session's live count and in
  the product catalogue total.

### Verification

`DB_DATABASE=pos_erp_test php artisan test tests/Feature/StockTakeBalanceTest.php --filter=test_both_locations_reset_then_store_receipt_then_complete_sets_each_count`

Result: 1 passed, 21 assertions. PHP lint and `git diff --check` passed. No
production inventory or accounting records were touched; no commit or push was
made.

## 2026-12-17 correction — single-branch organization and locked users

- The organization in question has one branch. The preceding test setup that
  added a second branch was not representative, so the multi-branch explanation
  is not established as the cause of this report. The stock-take/receipt
  regression now uses only the user's assigned branch.
- Traced defaults: `useBranchScope` resolves a branch-limited user's
  `user.branch_id`; the receipt request fills a missing `branch_id` from that
  user and rejects a different branch; stock-take session creation applies the
  locked branch server-side. Added a feature regression for receipt and
  stock-take creation without a supplied branch ID.
- The one-branch stock-take/receipt regression passed (1 test, 21 assertions).
  The locked-branch default regression also passed once (1 test, 4
  assertions). A later attempt to verify the product detail response overlapped
  another test process running `migrate:fresh` against the shared
  `pos_erp_test`; subsequent migrations reported missing tables, so that
  response check is inconclusive and must be rerun when the test database is
  not concurrently in use.
- No production database or inventory data was accessed or changed.

### Verification follow-up — local test media

- The locked-branch regression now runs with `PUBLIC_STORAGE_DRIVER=local`,
  avoiding the test seeder's attempt to upload demo product images to the
  configured R2 disk when no test bucket is available. This is a command-only
  override; no persistent or production storage configuration was changed.
- `StockReceiveBranchScopeTest` locked-branch case passed (1 test, 8
  assertions), including Store receipt location, ledger/current-stock values,
  the product detail `stock_in_store` value, and default stock-take branch.
- `StockTakeBalanceTest.php` passed (14 tests, 109 assertions), including the
  one-branch, both-location reset/receipt/count completion scenario.
- PHP syntax checks and `git diff --check` passed for the inventory changes.
- No production database or inventory data was accessed or changed; no commit
  or push was made.

## Follow-up 2026-12-22 — Items currently in stock valued at unit price

- The web stock list (`Items currently in stock`) previously showed Shop cost /
  Store cost as available pack quantity × cost price. Products with a selling
  price and a zero cost price therefore appeared as KES 0.00.
- That screen now values the same available quantity at product unit price.
  Column labels are Shop value / Store value (Outlet / Storeroom in hotel
  catalogues). Header totals use the existing `shop_retail_value`,
  `store_retail_value`, and `total_retail_value` summary fields.
- Cost-price API fields (`shop_cost_value`, `store_cost_value`,
  `total_cost_value`) are unchanged for valuation reports, dashboard cost
  totals, and clients that still read cost. Profit margin on the stock list
  remains cost-based and still requires cost-price permission.
- No production stock or product prices were changed.

## Follow-up 2026-12-22 — Kisumu shop stock value check

- A mobile Stocks Available screenshot for Kisumu-Branch showed Shop stock
  values of purchasing cost KES 113,871 and retail value KES 461,145, with
  In stock selected. The caption matches the app: totals exclude active
  reservations; retail uses current selling price; purchasing cost uses cost
  price, falling back to the latest receipt cost when cost is zero.
- Those two totals are branch-wide for the In stock shop filter. The four
  visible product rows do not include prices, so they cannot prove the sums.
- Local databases on this machine have no Kisumu-Branch and none of product
  codes 101321, 101322, 101273, or 101170. The live totals were not recomputed.
- `212 Vip (Refillable)` showing `-` is the unmanaged-stock label
  (`manage_stock` off), not a zero quantity.

## Follow-up 2026-12-23 — stock totals and shop-only store visibility

- Web Items currently in stock now shows Total purchasing cost of goods from
  `shop_cost_value` / `store_cost_value`, and Total selling price of goods from
  `shop_retail_value` / `store_retail_value`. Cost totals still require
  cost-price permission. Selling-price totals still require stock-valuation
  permission. Row selling values stay at unit price.
- When store stock is not enabled, the web screen shows the shop amount only.
  Combined, Store quantity totals, and the location filter are omitted.
  Combined still appears when both shop and store are enabled.
- Manager app stock lists now read `enable_store_stock`. A shop-only org no
  longer gets the Store Stocks toggle, even if sales settings still allow store.
  Checkout stock-source rules are unchanged.
- AS app product list, stock level, size picker, and product performance hide
  store quantities when store stock is not enabled. The stocks screen already
  hid Store Stocks unless both locations were enabled.
- Frontend vitest for stock display, inventory settings, and catalogue labels:
  26 passed. Manager `pos_stock_display_test.dart`: 10 passed. AS
  `mobile_ui_prefs_test.dart` shop-only and store-inventory cases: 2 passed.
- Local web app was not running, so the Kisumu stock page was not opened in a
  browser. No production data was changed. No commit or push.

## Follow-up 2026-12-23 — stock totals as summary cards

- Items currently in stock no longer shows the filtered base-unit line
  `Total stocks (filtered · base units)`.
- Total purchasing cost of goods and Total selling price of goods now render
  as two summary cards in one row on desktop. Shop-only orgs still show the
  shop amount only; when both shop and store are enabled the card hint keeps
  the shop/store breakdown. Cost cards still require cost-price permission.
- Local browser check on Head Office (MOON) confirmed the base-unit line was
  gone, the cards sat on one row, and a KENSALT search updated both card
  amounts to the filtered Shop value sum (KES 21,600.00 selling). Kisumu
  amounts from the live screenshot were not reproduced locally. Temporary
  local login token used for the check was revoked. No production data was
  changed. No commit or push.

## Follow-up 2026-12-23 — sales-rep product catalog reservation crash

- Production alert for BONISO user Fida Wangui: `GET /api/v1/products`
  failed with `Undefined property: Illuminate\Database\MySqlConnection::$stock_location`
  at `SalesRepStockAllocationService.php:631`.
- Cause: commit `92dda09b` split the reservation query so
  `constrainActiveReservations()` could run, then continued the builder chain
  without assigning `->get()` back to `$reserved`. `foreach ($reserved as $row)`
  then iterated the query builder's public properties, starting with the MySQL
  connection. The same `catalogBalances()` path is used by current-stock
  responses for reps.
- Fix: assign the reservation query result again. Active holds still go through
  `constrainActiveReservations()`. Response fields are unchanged.
- Reproduction before the fix: `SalesRepStockAllocationTest::test_admin_allocates_shop_stock_and_rep_catalog_only_exposes_own_balance`
  returned 500 with the same MySqlConnection error.
- After the fix, `php artisan test tests/Feature/SalesRepStockAllocationTest.php`
  passed 18 tests and 240 assertions, including a new catalog case that keeps an
  active reservation of 2 and ignores a released hold of 1. No production data
  was changed. No commit or push.

## Follow-up 2026-12-23 — stock and allocated-stock validation

- Commit `ebc9ee58` contains the catalog reservation assignment fix.
- `SalesRepStockAllocationTest` passed again: 18 tests. Covered allocate,
  rep-only catalog balance, intermediary catalog, transfer, sale decrement and
  reversal, reservation hold, and admin inability to reserve allocated stock.
- Local `centrix_erp` has no `sales_rep_stock_allocations` rows and no org with
  `sales_rep_stock_enabled`, so allocated stock was validated in `pos_erp_test`.
- Local MOON `GET /api/v1/products`, `sales_stock=1`,
  `/reports/stock-on-hand`, and `/current-stock` returned 200 for branch 3.
  Temporary token `stock-e2e-check` was revoked.
- Local MOON `current_stock` has 357 rows; 161 have a negative shop or store
  quantity. Product `808314` showed shop `-13621.5` on the stock report and
  `0` when `sales_stock=1`. No stock quantities were changed.
- `MobileProductStockDisplayTest` first failed with 403 because mobile login
  set `must_change_pin`. After the test login clears that flag, stock cases
  passed: out-of-stock filter, split shop/store, and store-only stock. One
  remaining failure is a catalogue `COUNT(*)` assertion, not a quantity check.
  No production data was changed. No commit or push.
