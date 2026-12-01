# Work log — serialized inventory for sales reps (2026-11-29)

Planning record only. The user explicitly requested no code yet; implementation is
paused until the design decisions below are confirmed.

Related prior stock work: [performance work log](./WORKLOG_2026-11-28_PERF.md).

## Current behavior found

- The organization-level `sales_rep_stock_enabled` setting enables the existing
  quantity-allocation flow. It is separate from product stock management.
- Sales rep allocations are keyed by branch, product code, stock location, and
  user, with an aggregate `remaining_quantity`. This is appropriate for ordinary
  stock but cannot identify which physical phone is assigned or sold.
- Product opening stock accepts aggregate Shop/Store quantities. Checkout and
  returns also work at product-code and quantity level.
- No general product IMEI/serial inventory model or sale-item serial association
  exists. Existing `sale_items` and stock-on-hand reports are quantity based.
- Relevant backend paths: [allocation service](../../app/Services/Inventory/SalesRepStockAllocationService.php),
  [allocation API](../../app/Http/Controllers/Api/V1/SalesRepStockAllocationController.php),
  [current stock API](../../app/Http/Controllers/Api/V1/CurrentStockController.php),
  [product API](../../app/Http/Controllers/Api/V1/ProductController.php), and
  [schema snapshot](../../database/sql/schema.sql). Web has a quantity-based
  [sales rep transfer dialog](../../../centrix-erp-frontend-web/src/components/inventory/sales-rep-stock-allocation-dialog.jsx);
  mobile stock views currently show aggregate balances.

## Proposed implementation direction

1. Add an opt-in product checkbox for tracking individual units by serial/IMEI;
   keep `manage_stock` and the organization sales-rep distribution setting
   independent. Default it off so existing products retain current behavior.
2. Add a tenant-scoped serialized-unit register and append-only movement history.
   The unit register is the identity/source of truth for tracked items; aggregate
   stock and existing quantity-allocation behavior remain unchanged for untracked
   products.
3. Capture identifiers on opening stock and every relevant stock-in/adjustment
   path. Block quantity-only stock changes for tracked products unless the
   corresponding units are identified and reconciled.
4. Extend rep transfers to select/scan individual available units. Record each
   transfer/release in history and show the rep's exact units, while retaining the
   current quantity transfer path for untracked products.
5. At mobile/web checkout, require the seller to select the exact available unit(s).
   In one transaction, lock and validate them, bind them to sale lines, mark them
   sold, and update aggregate stock. Reversal/return must reference the same unit
   rather than create a duplicate.
6. Add serial-level stock search and views by branch/location/rep/status, and
   include the identifier on order/receipt output. Keep all queries organization
   and branch scoped.
7. Cover duplicate IMEIs, concurrent sale attempts, rep transfer/release, opening
   stock, sale, return, and tenant isolation with focused tests.

## Confirmed decisions

- IMEIs are unique across the organization, across products.
- Each device has one required IMEI and may have one optional second IMEI.
- Existing aggregate phone stock must be registered against its actual IMEIs before
  tracking is activated.
- Show the sold unit's IMEI(s) on receipts and customer order details.

## Remaining choice before implementation

- Choose how admins will register the existing devices: bulk CSV import, scan/paste
  identifiers in the ERP form, or both. The import needs product, branch, Shop/Store,
  optional assigned sales rep, primary IMEI, and optional second IMEI.

## Implementation sequence

1. Add the default-off product flag and additive tenant-scoped unit, identifier,
   movement, cart, and sale-line storage. Reconcile existing aggregate counts and rep
   allocations before activating tracking.
2. Add serial-aware stock intake and sales-rep transfers while preserving the
   current quantity path for untracked products.
3. Enforce exact-unit selection at mobile/web checkout, prevent concurrent duplicate
   sales, and restore the same unit on cancellation or return.
4. Add ERP/mobile product controls, serial inventory/search views, rep stock
   selection, checkout selection, and receipt/order display.
5. Add focused regressions for tenant-wide uniqueness, migration reconciliation,
   stock balance, rep transfers, checkout, returns, and non-serial compatibility.

No source, migration, or database changes have been made for this feature.

No source, migration, or database changes have been made for this feature.

## 2026-11-29 — Implementation approved

- The user confirmed both bulk CSV import and scan/paste registration for existing
  stock, and approved implementation.
- Upstream `origin/master` was fetched before implementation; the backend worktree
  was otherwise clean, and the web worktree was clean. The mobile worktree already
  has user/previous-session changes in `lib/utils/sales_receipt_pdf.dart` and
  `test/receipt_builder_test.dart`; these must be preserved and integrated.
- The required performance work log was read. Its open checkout/performance threads
  are unrelated; this feature must still preserve the existing stock lock ordering.
- Implementation is beginning with additive storage and tenant-scoped reconciliation,
  followed by stock intake, rep transfers, checkout/returns, and client surfaces.

## 2026-11-29 — Implementation status and verification

The earlier planning-only status above is superseded: implementation is now present
across the backend, ERP web, and Centrix AS Mobile. Tracking remains opt-in, with
ordinary products continuing through the existing quantity-based paths.

- Added tenant-scoped serialized unit, identifier, and movement storage; product
  tracking flag; IMEI reconciliation/intake; rep transfer/release; cart validation
  and reservation; sale finalization; and return/cancellation restoration of the
  original unit.
- Added the admin reconciliation/transfer interfaces and a web POS unit picker.
  Web tracked lines are one device each, do not merge, and cannot be queued as
  offline sales.
- Added mobile serialized selection, serial IDs in checkout requests, and IMEI
  presentation in cart, sale history, order details, and receipts.
- Mobile checkout now sends its selected branch when creating a cart; serialized
  lookup follows the configured Shop/Store source and retail/wholesale split.
  Tracked devices are not allowed into mobile mixture lines.
- Web/mobile receipts and order details display both identifiers when present.
  Serialized mobile order details bypass stale immutable detail-cache entries.
- Focused backend verification: `DB_DATABASE=pos_erp_test php artisan test
  tests/Feature/SerializedInventoryTest.php` — 5 tests, 36 assertions passed.
- Focused mobile verification: 34 tests passed across POS config, product catalog,
  retail pricing, and receipt tests. `flutter analyze` reported no issues for the
  changed POS/API/config files.
- Focused web verification: 3 Vitest files, 32 tests passed. Web ESLint previously
  completed with zero errors; its warnings were limited to existing POS warnings
  and an accessibility warning in the cart table.
- PHP syntax checks passed for changed backend PHP files. `git diff --check` passed
  in all three worktrees.
- The backend Smoke gate previously reported 97 passed and one unrelated failure:
  the test database was missing `platform_licence_balances` in
  `CapabilityGateApplicationOverridesTest`. An earlier focused serialized-inventory
  run reported 5 tests and 36 assertions passed. No commit or push was made; oracle
  validation remains required before any later commit.
- Follow-up return/reversal coverage passed in an initial feature-test run. The
  cancellation assertion was moved into the existing passing checkout scenario
  after a separate setup hit an unreserved-unit error; this final test adjustment
  could not be verified reliably because another PHPUnit worker was concurrently
  refreshing the shared `pos_erp_test` database. Concurrent migrations produced
  missing-table/deadlock errors, and a later isolated attempt showed the configured
  alternate test database does not exist. Do not interpret those migration-race
  results as a feature regression or as a passing cancellation test; rerun the
  focused suite when the shared test database is idle and healthy.
- The Critical suite was started but stopped after concurrent test workers were
  observed. No Critical-suite verdict is claimed.

## 2026-11-29 — IMEI search in POS pickers

- Added IMEI search to both web and mobile device-selection dialogs. Search accepts
  partial digits and formatted input, and matches either the primary or secondary
  IMEI. Selection still submits the exact serialized-unit ID.
- Web picker tests: 2 files, 4 tests passed; ESLint reported no issues for the
  picker and its test.
- Mobile picker helper tests and the focused product/POS/receipt tests: 36 passed.
  `flutter analyze` reported no issues for the changed picker, helper, and test.
- Backend cancellation verification remains blocked by concurrent runs against
  the shared `pos_erp_test` database as noted above; no new backend test claim.

## 2026-11-29 — Organization-level IMEI controls and Excel intake

- Added the default-off Platform Admin organization setting for serialized
  inventory. It remains independent of sales-rep stock distribution; legacy
  organizations with tracked products retain the existing IMEI capability.
- Added server-side feature checks for tracking and serialized operations, and
  prevent disabling the organization setting while tracked products exist.
- Added `.xlsx` intake alongside CSV for opening stock, stock receipts, and
  serialized-stock reconciliation. Added selected product/branch/location IMEI
  lookup in the rep allocation dialog, including assigned-rep visibility.
- Focused web validation passed: 36 tests across four files; ESLint passed.
  Backend platform-config unit tests passed (12 tests, 71 assertions), as did
  the isolated platform gate/safe-disable feature test (1 test, 2 assertions).
  PHP syntax checks passed for changed backend files.
- The isolated serialized checkout test remains unresolved. One run recorded the
  unit as committed `reserved`, then `restoreSaleUnits` ran before deferred stock
  deduction and the unit was observed as `available` with no sale association.
  That restore routine is called by cancellation/expiry restoration paths, not
  normal checkout. A subsequent test attempt collided with another PHPUnit
  worker refreshing the shared `pos_erp_test` database and failed during
  migration because `till_float_sessions` was missing. Treat the checkout result
  as inconclusive until it can be repeated against an idle, isolated test DB;
  do not weaken the reservation-state validation.
- No commit or push was made. Oracle validation is still required before any
  code commit.

## 2026-11-30 — Centrix AS Mobile IMEI intake and POS search

- Added organization-setting-aware IMEI tracking on mobile product creation.
  Opening shop/store quantities are derived from the number of registered
  devices, with one unique 15-digit IMEI required per whole device.
- Mobile opening stock and stock receiving now support one-at-a-time IMEI
  capture plus CSV and `.xlsx` import. Device count and duplicate checks run
  before submission; backend organization-wide uniqueness remains authoritative.
- Added tenant- and branch-scoped available-device search to the serialized
  inventory API. Mobile POS now finds available devices from product search by
  full IMEI or the last four digits, then submits the selected unit ID through
  the existing serialized checkout flow. Sold devices remain in audit/history
  but are excluded from available-stock search and cannot be selected again.
- Blocked quantity-only mobile stock reconciliation/editing for IMEI-tracked
  products and hid mobile Stock Take when the organization IMEI setting is on.
- Added focused Flutter tests for entry, duplicate validation, CSV import, and
  the organization setting. Mobile tests passed (20 tests, including `.xlsx`
  worksheet parsing), and targeted
  `flutter analyze` reported no issues. Backend IMEI search and opening-stock
  feature tests each passed (one test, four assertions); PHP syntax and
  `git diff --check` passed.
- No commit or push was made. Oracle validation remains required before any
  code commit.

## 2026-11-30 — Shop-only IMEI stock and rep visibility

- Serialized opening-stock registration, receipt, existing-stock reconciliation,
  and rep transfer now honor the organization's enabled stock locations. A
  Shop-only organization cannot register or allocate a device in Store. The
  mobile opening-stock and receive forms expose only serialized locations
  enabled by the organization sales settings.
- Mobile now provides exact-unit transfer and release controls for IMEI-tracked
  products when sales-rep distribution is enabled. Its IMEI search results also
  show the assigned rep. Backend and web transfer paths continue to use unit
  IDs, preventing one device from being assigned to multiple reps.
- Mobile focused tests passed (21 tests); targeted `flutter analyze` reported
  no issues. Backend focused reconciliation, Shop-only restriction, checkout,
  and exact-unit transfer tests passed. The transfer/owner-search regression
  passed separately (13 assertions). PHP syntax and `git diff --check` passed.
- The full serialized inventory suite passed 10 of 11 tests. The remaining
  stocktake variance-resolution test received HTTP 404 at its resolve endpoint;
  it is unrelated to the stock-location change. No commit or push was made.

## 2026-11-30 — Shop-only mobile and retail catalog visibility

- Small-shop profile now restricts serialized stock to Shop in mobile product
  creation, receipt, and rep-transfer controls, hiding the Store IMEI entry and
  its CSV/Excel import. The backend rejects Store registration for that profile,
  even if other stock-routing settings expose Store.
- Product forms now hide the per-product “Sell on retail” checkbox and retail
  tier editor when organization retail pricing is disabled. The products list,
  column picker, and export also omit the pricing-mode column in that state.
- Verification passed: 19 focused mobile tests and targeted analysis; all six
  product-form tests and targeted frontend ESLint; and the shop-only backend
  regression (one test, seven assertions). PHP syntax checks passed.

## 2026-11-30 — IMEI receipt and stocktake workflows

- Added per-device IMEI entry and CSV/Excel import to the active manual and LPO
  receipt screen. Tracked products require one record per whole device; the
  server remains authoritative for organization-wide uniqueness. Ordinary
  quantity-based products keep their existing receipt path.
- Added serial scan counts to stocktake, persisted counted unit IDs, and added
  a variance review that requires an approver to explicitly mark missing
  registered devices Lost or Damaged. Unknown IMEIs must be received normally;
  quantity reset cannot silently remove tracked devices.
- Added a reversible nullable JSON migration for stocktake unit IDs and kept
  the baseline schema snapshot consistent.
- Added CSV import parsing that supports headers, quoted fields, and a UTF-8 BOM.
  Focused frontend import tests passed (4 tests); targeted ESLint completed with
  0 errors and 4 hook-dependency warnings in the receipt/stocktake screens.
  PHP syntax checks for changed backend files and `git diff --check` passed.
- Backend feature tests have not yet been rerun: a separate PHPUnit process
  against the shared test database was active during this validation. Re-run
  `DB_DATABASE=pos_erp_test php artisan test tests/Feature/SerializedInventoryTest.php`
  only once the shared database is idle.
- No commit or push was made.

## 2026-11-30 — Verification addendum

- Scoped stocktake IMEI hydration by the stocktake branch's organization to
  preserve tenant boundaries when returning saved scan values.
- The direct CSV-file import test now passes with the quoted-field/BOM parser
  coverage: 5 focused tests total. Frontend lint remains at 0 errors and 4
  hook-dependency warnings; PHP syntax and whitespace checks pass.
- Backend feature tests remain unrun in this pass because another PHPUnit
  process continued using the shared test database. Do not start a competing
  run; repeat the focused serialized inventory test when it is idle.

## 2026-11-30 — One-IMEI-per-device web entry

- The user approved applying this to all web IMEI entry workflows while keeping
  CSV/Excel import. Opening stock, receipts, stocktake, and existing-stock
  reconciliation now add one primary IMEI at a time; free-form paste and
  secondary-IMEI entry are removed from these web inputs.
- CSV/Excel imports remain available with one IMEI per device row. Imports with
  populated secondary-IMEI values are rejected with an actionable message, and
  duplicate IMEIs within the submitted list are rejected before saving.
- The backend/API continues to support existing secondary IMEI data for
  compatibility; no backend behavior or stored data was changed.
- Focused product-form and IMEI import tests passed: 12 tests. Targeted ESLint
  reported 0 errors and the same 4 hook-dependency warnings in the receipt and
  stocktake screens. `git diff --check` passed.

## 2026-11-30 — Hide Stock Take for IMEI-enabled organizations

- Per user clarification, Stock Take is hidden organization-wide when
  `serialized_inventory_enabled` is on, including for quantity-based products
  in that organization. Existing normal organizations retain Stock Take.
- Added the shared feature check to sidebar navigation, direct route access,
  the inventory dashboard quick links, and the stock-adjustment guide.
- Verification passed: 44 focused route/nav/product/IMEI tests and
  `git diff --check`. ESLint reported 0 errors and the same 4 existing
  hook-dependency warnings in receiving and stocktake screens.

## 2026-11-30 — End-to-end stock verification

- Traced the serialized checkout regression to deferred checkout finalization
  running after the sale had already been cancelled and its exact unit restored.
  Finalization now exits for cancelled or expired sales, so stale/replayed
  after-response work cannot deduct a restored device again.
- Full serialized inventory feature test passed: 7 tests, 53 assertions. This
  covers organization gating, opening-stock reconciliation, receipt intake,
  exact-unit rep transfer/release, checkout and cancellation, and customer
  return/reversal.
- Ordinary quantity-based checkout regression passed: 1 test, 7 assertions.
- A broader run also showed several unrelated existing fixture/permission/order
  failures in `SalesCartCheckoutStockTest`; its targeted ordinary checkout test
  passed. The full serialized suite and targeted standard checkout provide the
  focused evidence for the two inventory modes.
- No commit or push was made. Oracle validation is still required before any
  code commit.

## 2026-11-30 — Web opening IMEI quantity and create failure

- The product form now derives Shop and enabled Store opening-stock fields from
  their respective IMEI lists. The screenshot's “Full package only — pcs” UOM
  exposed a separate count conversion bug: for a full-package-only UOM with a
  conversion factor of 1, the visible full-package field was populated, but
  `stockBaseFromForm` read only the hidden small-unit field. The request thus
  saw zero quantity versus 42 IMEIs and failed client-side before the API call.
- Updated the stock conversion to include full-package-only UOMs and made the
  product-create form surface ordinary validation exceptions instead of
  replacing them with “Failed to save product.” The Store IMEI input remains
  limited to organizations with Store enabled.
- Verification passed: product form tests (8 tests), targeted frontend ESLint,
  and backend serialized opening-stock API test (1 test, 4 assertions).
- No commit or push was made.

## 2026-11-30 — Shop-only web IMEI visibility

- The web stock-location helper now enforces the `small_shop` deployment
  profile as Shop-only, even if stale or conflicting sales flags permit Store.
  It also parses string boolean flags explicitly, so `"false"` cannot enable
  Store controls. Product opening-stock quantities and serialized IMEI inputs
  both use this shared helper.
- Verification passed: inventory-settings and product-form tests (13 tests),
  targeted frontend ESLint, and `git diff --check`.
- No commit or push was made.

## 2026-11-30 — Automatic IMEI rep allocation and export

- The sales-rep quantity allocation endpoint now detects IMEI-tracked products
  server-side and automatically transfers the requested number of available,
  unassigned devices. Selection is organization-, branch-, product-, and
  location-scoped, locked in deterministic ID order, and committed with the
  aggregate rep allocation and per-device movement history in one transaction.
  Unit updates and movement inserts are batched in groups of 500. The existing
  exact-unit transfer endpoint remains available for compatibility.
- The web allocation dialog now accepts a device count instead of requiring
  IMEI checkbox selection. It no longer preloads the complete stock list;
  allocated devices are searched and paginated server-side, with a streamed CSV
  download for each rep/product/location allocation.
- The mobile allocation dialog uses the same automatic quantity transfer and
  pages/searches allocated devices server-side. Exact-device release remains
  available.
- Verification passed: auto-allocation/short-stock/export regression (1 test,
  16 assertions), existing exact transfer/release regression (1 test,
  13 assertions), PHP syntax checks, targeted web ESLint, mobile analysis, and
  `git diff --check`. The full serialized-inventory suite was not run.
- No commit or push was made. Oracle validation remains required before any
  code commit.

### Verification follow-up

- The final auto-allocation test rerun could not start because another PHPUnit
  process was concurrently running a database-reset feature test and the shared
  `pos_erp_test` database no longer had its `migrations` table. Do not run
  additional database tests until that process finishes and the test database
  is healthy. The auto-allocation/export regression had passed before the final
  query-count guard was added; PHP lint, web ESLint, and mobile analysis remain
  clean after that guard.

### Duplicate-transfer guard

- Both automatic and exact-unit transfers now conditionally update units only
  when their status is still available and they have no assigned rep. The
  transaction verifies every requested unit changed before writing transfer
  movements, so a stale or competing transfer rolls back the aggregate
  allocation as well.
- Extended the exact-transfer regression to assert that a rejected second
  transfer leaves the original rep assignment intact and records only one
  transfer movement. PHP lint and `git diff --check` passed. The test is not
  being run while the concurrent database-reset PHPUnit process is active.

## 2026-12-01 — IMEI-searchable customer returns

- Sales search now recognizes an exact 15-digit primary or secondary IMEI and
  matches only serialized units whose organization and branch match the sale.
  Invoice-number search remains available, including numeric invoice numbers.
- Return-line data now includes the original serialized unit and its IMEI.
  The web return form accepts a full IMEI in the invoice lookup, identifies the
  matching sold line, and displays its IMEI; mobile past-sales search accepts an
  IMEI and its return dialog displays the device identifier.
- Return approval continues to use the submitted original `sale_item_id` and
  restores that sale item's exact serialized unit. Extended the serialized
  return/reversal feature test to verify IMEI search and return-line identity.
- Verification passed: `SqlLikeSearchTest` (25 tests, 72 assertions), web
  return helper tests (3 tests), PHP syntax checks, targeted ESLint (0 errors;
  one existing hook-dependency warning), mobile `flutter analyze`, and
  `git diff --check`. The database-backed serialized-inventory test was not run
  because another PHPUnit process was actively resetting shared `pos_erp_test`.
- No commit or push was made.

### Verification follow-up

- After the competing reset process finished, the focused serialized return
  regression passed against `pos_erp_test` (1 test, 15 assertions), including
  finding the sale by IMEI, returning the original sale line, restoring that
  exact device, and reversing the return.

### IMEI search scope follow-up

- Tightened the sales lookup to match only the unit's current sold sale/line
  association, in the same organization and branch. Once the return is
  approved and the unit is back in stock, its old sale no longer appears as an
  IMEI search result, preventing a repeat return lookup.
- Verified both normalized and formatted full-IMEI query paths. The focused
  serialized return regression now passes with 17 assertions, including that
  an approved-return device is no longer returned by the sales IMEI search.

## 2026-11-30 — Collation-safe serialized unit search

- The reported serialized-inventory count failure was traced to the IMEI
  search filtering `serialized_inventory_units.product_code` with a
  `whereIn` subquery over `products.product_code`. These columns can inherit
  different MySQL collations in existing deployments.
- Replaced that comparison with a tenant-scoped `whereExists` that uses an
  explicit binary SKU comparison, while retaining the product's soft-delete
  scope. This is query-only; no schema or API changes were made.
- PHP syntax, `SqlLikeSearchTest` (25 tests, 74 assertions), and
  `git diff --check` pass. The serialized-inventory endpoint regression passed
  once with the binary predicate (1 test, 4 assertions). A later rerun after
  retaining the soft-delete scope failed during test DB migrations, before
  assertions, because `pos_erp_test.users` was missing. Another PHPUnit process
  is currently active, so no further DB tests are being started.

## 2026-11-30 — Expand allocated IMEIs in mobile stock list

- Tracked-product rows in Centrix AS Mobile now expand to show allocated IMEIs.
  Admins see the paginated results grouped by assigned sales rep; sales reps see
  only their own allocated devices. The app requests 100 devices at a time and
  loads more on demand rather than loading large inventories into memory.
- The mobile list uses the selected branch, or requests each accessible branch
  for organization admins viewing all branches, and respects the selected
  Shop/Store location. The existing serialized-unit API accepts an optional
  `user_id` filter for admins; non-admins remain restricted to their own units
  and receive 403 when requesting another user's devices.
- Mobile verification passed: serialized-unit grouping tests (2 tests) and
  targeted `flutter analyze` (no issues). PHP syntax and diff checks pass.
  A PHPUnit process covering `SerializedInventoryTest.php` was already active,
  so the updated feature test was not started concurrently against the shared
  test database.
- No commit or push was made.

## 2026-12-01 — Expand allocated IMEIs in ERP stock list

- Added the product IMEI-tracking flag to the stock-on-hand report response as
  an additive field. Tracked products in the ERP stock table now expand on row
  click or via an explicit control to show allocated device IMEIs.
- Admins see loaded devices grouped by assigned rep; sales reps see their own
  devices through the existing server-side ownership restriction. The UI uses
  the selected branch and enabled Shop/Store locations, loads 100 devices per
  page on demand, and preserves product navigation and allocation actions.
  Searching by at least four IMEI digits filters devices server-side across the
  selected stock locations; it is separate from the stock-allocation action.
- Verification passed: frontend grouping/search tests (3 tests), targeted ESLint,
  backend stock-report regression (1 test, 6 assertions), PHP syntax checks,
  and `git diff --check`.
- The full serialized-inventory feature suite completed with 16 tests passing
  and 1 known stocktake variance-resolution test failing at its resolve endpoint
  with HTTP 404 (`SerializedInventoryTest.php:471`), consistent with the earlier
  work-log entry. The rep-transfer and non-admin ownership checks passed.
- No commit or push was made.

## 2026-12-02 — IMEI sales rep stock transfer history

- Added an organization-scoped serialized-movement history endpoint for rep
  allocations, rep-to-rep transfers, and releases. It supports IMEI/product/rep
  search, date, branch, location, user, movement type, and pagination filters.
  Non-admin results remain limited to the actor's own movements and branch.
- Added an IMEI-history tab to the existing sales rep stock movements report,
  kept quantity movements as a second tab, and linked the report from Inventory.
  The allocation dialog no longer contains its own device list or transfer
  history; the "Show allocated IMEIs" action sits beside allocation, and
  managers can release selected devices from the inline IMEI expansion.
- Extended the serialized transfer/release feature test to verify history and
  IMEI search. The focused feature test passed with 30 assertions after the
  final tenant-scoped join tightening; PHPUnit exited 1 due to 41 existing
  duplicate-suite warnings and 5 deprecations. PHP syntax checks pass. Web
  ESLint passed on the changed UI, the report-filter tests passed with `TZ=UTC`
  (5 tests), and both repositories pass `git diff --check`.
- Oracle validation remains pending; no commit or push was made.

## 2026-12-02 — Current sales rep stock balances report

- Added a current-balance endpoint and a third tab on the existing sales rep
  stock report. It lists positive balances by branch, rep, product, and location,
  supports text/IMEI search, and returns the matching IMEI when an IMEI search
  finds a currently allocated serialized device. The result remains scoped to
  the organization and branch; non-admins only see their own balance.
- Date filters are omitted because this report describes current holdings;
  quantity and serialized movement history remains available in the sibling
  report tabs.
- Frontend ESLint and report-filter tests pass (6 tests). The quantity-balance
  feature regression passed, and the serialized IMEI balance/release regression
  passed (1 test, 37 assertions). PHPUnit exits 1 because of existing duplicate
  suite warnings/deprecations. PHP syntax and diff checks pass.
- Oracle validation remains pending; no commit or push was made.
