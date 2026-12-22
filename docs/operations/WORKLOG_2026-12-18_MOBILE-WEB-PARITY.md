# Mobile-to-web feature parity audit — 2026-12-18

## Scope

Continue the cross-platform parity request spanning `centrixerpasmobileapp`,
`centrix-erp-frontend-web`, and this backend. The web worktree already contains
uncommitted intermediary and End of Day parity changes from the previous
session; this audit adds product-level sales performance to the web product
detail screen.

## Confirmed web coverage reviewed

- Intermediary management, stock movements/allocations, and custom-date End of
  Day settlement reporting are present in the web worktree.
- Inventory has multi-product stock-take sessions for physical counts, plus
  stock adjustments, including serialized-stock handling.
- Supplier profiles expose purchases/payments and a supplier statement.
- Customer profiles and sales/debtor screens expose customer sales and credit
  orders.
- Web sales reports cover product, supplier, customer, and user aggregates.
- Product detail already exposed stock, sales, and purchase activity, but did
  not have the mobile product-performance view (date-filtered quantity sold,
  revenue, orders containing the item, average revenue per such order, and
  current stock).

## Changes and verification

- Added a Sales performance tab to the web product detail page. It uses the
  configured report date-range default and fetches date-scoped sales with their
  lines, then calculates the same KPIs as mobile. Existing product URL tabs
  remain supported.
- Added focused tests for line matching, totals, and counting each order once.
- Frontend validation: targeted ESLint passed; 2 focused Vitest tests passed;
  `npm run build` passed. The build emitted existing Next.js Cache-Control and
  Node deprecation warnings.
- Earlier in this parity effort: 54 targeted tests and the web production build
  passed for the intermediary/End of Day changes.
- No commit or push was made. Web changes remain uncommitted in
  `/Users/mac/Documents/projects/centrix-erp-frontend-web`.

## Follow-up — size catalogue and intermediary remittances

- Compared the mobile size catalogue and style-size workflows with the web
  screens. Web now waits for catalogue saves before selecting a custom size,
  matches existing labels case-insensitively, rejects invalid/negative opening
  stock quantities, reports load failures with retry, gates edit/delete
  controls by permission, and explains that existing product usage can block
  deletion.
- Added inline remittance entry to intermediary details using the existing
  remittance endpoint; it includes amount, optional reference/note, the current
  lifetime due, and refreshes the intermediary summary and statement after a
  successful save.
- Verification in the web worktree: 13 focused tests passed, ESLint passed for
  the changed size/product/intermediary files, `npm run build` passed, and
  `git diff --check` passed. The build emitted existing Next.js Cache-Control
  and Node deprecation warnings. No commit or push was made.
- The previously reported `SpaIndustryTest` failure is not reproduced locally:
  direct PHPUnit execution passed (4 tests, 25 assertions). `php artisan test
  --filter=SpaIndustryTest` also displayed all tests as passing but exited
  non-zero amid the repository's PHPUnit suite-configuration warnings.

## Remaining audit boundary

The mobile app has many industry- and role-specific screens; this pass verifies
the concrete parity candidates identified in the prior session, not every
individual mobile screen and permission combination. The mobile report-group
screen drills into filtered orders for customer, cashier, and category rows;
the web report table currently links customers to profiles but has no matching
filtered order drill-down for those report groups. Continue the parity audit
with direct screen/API comparisons; do not infer exhaustive parity from route
counts alone.

## Follow-up — Salon, Spa, and Kinyozi parity

- Added the web Spa End of Day screen using the existing daily service report,
  with date, branch, and staff filters and mobile-matching commission/shop-share
  calculations.
- Added service descriptions and catalogue-driven/free-text categories, client
  care notes, and queue-to-POS checkout for walk-ins. Checkout submits the queue
  ID so the backend completes the serving queue entry after a successful sale.
- Fixed the misplaced Spa client-care test and added focused coverage for the
  new staff API adapter. The web staff form now persists against the employee
  API, maps work-weekday settings, and preserves existing middle-name data when
  editing unrelated staff fields. The Spa staff-list API now exposes the
  additional employee fields additively; its existing organization, branch,
  and active-staff filters are unchanged.
- Frontend validation: 25 focused Vitest tests passed, targeted ESLint passed
  with one pre-existing `photoAttempts.current` cleanup warning, and the
  production build passed with existing Node/Next.js warnings. PHP syntax checks
  passed. The focused `test_tenant_and_branch_isolation` feature test passed
  (11 assertions). The broader Spa feature file initially hit a duplicate
  report-view migration in `pos_erp_test`; after clearing only the four
  migration-owned test views, the focused feature test passed.
- Remaining known gaps from the audit are real branch selection/scoping for
  most Spa web requests, server-backed Spa expense/supplier/inventory flows
  (currently local state), and organization-configured payment methods in web
  Spa POS. These need direct API/permission comparisons before claiming full
  mobile parity.
- No commit or push was made.

## Follow-up — branch-specific product attributes

- Product field definitions are managed by the organization admin per branch
  (maximum 12 per branch), while values are stored on branch-assigned products.
  The same field key may have a separate label/type/configuration in another
  branch.
- Web and Centrix AS Mobile product forms load definitions for the selected
  product branch. A branch switch reloads fields and does not carry values
  across branches; failed definition loads are surfaced, and edits omit the
  attribute payload rather than clearing existing values.
- The web catalogue requests the selected branch's definitions and uses a
  union only when viewing all branches. Mobile product list values continue to
  use the labels returned with each product.
- Product export column selection now includes configured dynamic attributes,
  and the backend export mapper adds matching `extra:<key>` row fields.
- Added branch-aware tenant settings endpoints and a branch-scoped definitions
  migration, with branch validation and product-write validation.
- Validation: web product-form tests passed (19 tests) and ESLint passed for
  changed product UI files. Mobile product/attribute tests passed (18 tests),
  and targeted Flutter analysis reported no issues. PHP syntax checks passed.
  Backend feature tests could not reach assertions because the existing
  `pos_erp_test` database already contains `product_attribute_definitions` and
  its `migrate:fresh` setup fails trying to recreate that table.
- Validation: the backend product-attribute feature tests passed (2 tests, 12
  assertions) under direct PHPUnit; the export mapper suite passed (7 tests, 29
  assertions), and PHP syntax checks passed for the changed controllers,
  service, model, migration, and mapper. `php artisan test --filter=...`
  displayed the tests as passing but exited non-zero amid the repository's
  existing PHPUnit suite-configuration warnings; direct PHPUnit completed
  successfully.
- Web focused form/export tests passed (20 tests), and ESLint passed for the
  changed product form/list/export files.
- Mobile parsing, form, API-preservation, list/grid display tests passed.
  Targeted Flutter analysis passed for the changed UI/model files; analyzing
  `erp_api.dart` also reports four existing warnings in unrelated code near
  lines 3523–3545.
- No commit or push was made.

## Follow-up — platform application checkbox for services and labour

- Added an additive platform tenant application named `Services & Labour`.
- It maps to the `service_sales` capability/module and appears for Retail &
  Distribution and SPA/Salon/Kinyozi platform configurations.
- Web and Centrix AS Mobile now hide service-product setup and labourer
  attribution controls when `service_sales` is disabled. Backend create,
  checkout, and labourer-list endpoints enforce the same capability.
- Legacy capability payloads without the new key remain enabled by default for
  backward compatibility; payloads containing `service_sales: false` disable it.
- Platform provisioning unit tests and the two focused service-product/cart
  feature tests pass after explicitly enabling `service_sales` in test tenants.

## Follow-up — service sales, labour attribution, and amount-based UOMs

- Added additive backend support for service products, per-service material
  components, and optional labourer attribution on cart/sale lines. Service
  products remain non-stock-managed while configured materials are deducted
  from the inventory ledger at checkout and reversed with the sale ledger.
- Added web POS labourer selection and service-product setup, plus mobile
  product setup/POS labourer selection and generic amount-sale UOM labels.
  Amount-based selling now accepts any configured UOM; litres remain displayed
  as millilitres and other units retain their configured small label.
- Fixed the Spa care-history migration so `organization_id` and
  `recorded_by` match the existing integer user/organization key types. This
  restores test-database migration compatibility.
- Added component reservations to sale/workflow stock reservation paths so
  configured service materials are protected before checkout and included in
  active sale reservation accounting.
- Validation: backend PHP lint passed and Spa/quantity unit tests passed.
  Focused web Vitest tests passed 80/80. Mobile focused tests passed 13/13.
  Product feature tests remain in progress/blocked only by test-database
  migration setup and are not claimed as passing yet.
- No commit or push was made.

## Follow-up — staff salary entry

- Added monthly salary and work-shift inputs to the web Spa staff form. Salary
  is stored in the existing employee `base_salary` field; an active salaried
  employee must have a work shift, matching backend payroll validation.
- Commission remains configured per service, as in the mobile app and existing
  Spa payroll calculation. The staff form now links directly to the Services
  catalogue, where that rate is entered and assigned to eligible staff.
- Extended the Spa staff-list response additively with salary and shift fields
  so values remain visible/editable in the web roster.
- Frontend validation: 28 focused tests passed; the production build passed;
  targeted ESLint had zero errors and the same pre-existing warning. Backend
  PHP syntax checks passed. The focused feature test had passed before this
  salary-field addition, but its rerun is currently blocked during test setup
  because `pos_erp_test.migrations` is missing.
- No commit or push was made.

## Follow-up — disabled service products in POS

- Added Web and mobile POS guards to reject selecting an existing service
  product when the organization's `Services & Labour` capability is disabled.
  This avoids adding a cart line that the backend will reject at checkout.
- Validation: backend `SpaIndustryTest` passed (5 tests, 28 assertions); Web
  product/cart tests passed (81 tests); mobile capability preferences passed
  (36 tests); PHP lint and `git diff --check` passed. Web ESLint reported no
  errors and 32 existing React hook warnings; Dart format check made no changes.
- No commit or push was made. Oracle validation remains unavailable as noted in
  the preceding session; no commit is attempted.

## Follow-up — required custom product fields

- Added an optional-by-default required setting to each branch-specific custom
  product field. Platform/product-field settings expose this property without
  resetting it for older clients that omit it.
- Web and Mobile mark required values in their product forms; Mobile also
  validates before save. The backend enforces required values on product
  creation and when custom attributes are included in an update, while partial
  unrelated API updates remain compatible.
- Added an additive `is_required` column migration and schema reference update.
- Validation: Web product-form tests passed (19 tests), targeted ESLint passed;
  Mobile product-form tests passed (16 tests), and targeted Flutter analysis
  reported no issues. PHP syntax checks and `git diff --check` passed.
- Backend feature tests could not reach assertions: the existing `pos_erp_test`
  database has no `migrations` table while `jobs` and
  `product_attribute_definitions` already exist, causing the test database
  refresh to error. No destructive database reset was attempted.
- No commit or push was made.

## Follow-up — custom fields in product imports

- Web product import now loads enabled custom fields for the selected branch,
  includes them in CSV/Excel templates, maps their values into
  `extra_attributes`, and prechecks required values before submitting rows.
- Mobile advanced product import templates include the selected branch's
  custom-field columns and submit into that branch. The backend batch importer
  persists custom values and reports missing required values per row; field
  definitions are cached once per branch during an import task.
- Validation: Web import mapping tests passed (5 tests), targeted ESLint passed,
  Mobile Flutter analysis reported no issues, PHP syntax checks and
  `git diff --check` passed.
- Backend `ImportProductsTest` could not complete its test database refresh:
  three tests errored on pre-existing `pos_erp_test` migration conflicts
  (including missing `personal_access_tokens` and an already-existing
  `failed_jobs` table). Six tests completed. No destructive reset was attempted.
- No commit or push was made.

## Follow-up — custom columns route and mobile available stock

- The Web product list requests `/api/v1/product-attributes` with the effective
  branch ID; the API controller returns enabled definitions for the resolved
  organization and branch. The route is registered in the local backend
  (`php artisan route:list --path=product-attributes` lists the index and
  settings routes). The screenshot's route-not-found response therefore points
  to the API deployment or configured API host, not to the Web request path.
  The backend containing this route/controller and the custom-field migration
  must be deployed to the same API host used by Web.
- The Web product list prefers branch `shop_quantity` / `store_quantity`
  (on-hand balances). Mobile sale validation uses `stock_available_shop` /
  `stock_available_store`, which subtract active reservations. The mobile
  screenshot's 270-piece request is therefore rejected when the selected
  branch/location reports zero available. The screenshots do not establish
  whether stock is reserved or Mobile is scoped to a different branch; verify
  both before changing stock or reservations.
- No production database, stock, or reservation records were changed. No
  source code change, commit, or push was made for this diagnosis.

## Follow-up — order stock restoration

- The generic `DELETE /api/v1/sales/{id}` inherited `BaseResourceController`
  deletion and bypassed reservation release and inventory ledger reversal.
  `SaleController::destroy()` now calls the shared inventory restorer inside
  the same transaction before deleting the sale, preserving its 204 response
  and existing tenant/branch-scoped lookup.
- Stock reversal previously returned immediately when `sales.stock_balanced`
  was false, even if the sale's ledger still had an unreversed deduction.
  Reversal now nets the sale's inventory ledger movements, which also keeps
  repeated restoration idempotent after the first inverse is recorded.
- Regression coverage verifies direct sale deletion restores on-hand stock and
  that cancellation restores a nonzero ledger balance when the flag is stale.
  PHP lint and `git diff --check` passed. The cancellation suite ran 6 tests;
  the new restoration cases passed, while the two previously observed failures
  remain: the customer-balance assertion expects 0 but gets 1250, and a
  completed-order cancellation assertion expects 422 but gets 200.
- Expiry stock restoration passed (8 tests, 31 assertions). No production data
  was changed. No commit or push was made; oracle validation remains
  unavailable.

## Follow-up — conditional service sale expenses (in progress)

- User confirmed the product setting and expense prompt should apply to
  Backoffice Web and Mobile, existing service products should remain enabled to
  preserve current Mobile behavior, and expense entries should be optional.
- Existing backend cart/sale-line storage and expense ledger support are
  present. Mobile currently displays expense inputs for every service;
  Backoffice POS has no service expense input, and products have no
  `uses_expenses` flag.
- Implementing an additive product flag with existing-service backfill, then
  gating optional per-sale expense entry in both POS clients. Validation
  results are pending.

### Implementation and validation — 2026-12-19

- Added the additive `products.uses_expenses` boolean with a safe `false`
  default and migration backfill enabling it for existing service products.
  New services default to disabled. The API validates, persists, and includes
  the property in lean product catalog responses; the SQL schema snapshot is
  updated.
- Added the setting to the Web and Mobile product forms. Both POS clients now
  show optional service expense entry only for flagged services, keep material
  usage available independently, validate entered expenses, and submit or
  preserve line expense data through cart edits and offline/local cart flows.
- Verification:
  - Direct PHPUnit: service expense setting round-trip passed (1 test, 12
    assertions).
  - Web Vitest: product-form and cart-merge tests passed (86 tests); ESLint
    reported zero errors and 32 existing hook-dependency warnings in the large
    POS screen.
  - Flutter catalog test passed (19 tests). Dart analysis found no errors; its
    four warnings are in the unrelated existing sales-report fallback in
    `erp_api.dart`.
  - The full `ProductSellByAmountTest` run still has unrelated existing
    failures: a `discount_value` representation assertion and missing
    `payment_methods.branch_id` in checkout-related test setup.
- The oracle validation tool was not available. No commit or push was made.

## Follow-up — service-expense foreign-key migration retry (2026-12-19)

- Diagnosed MySQL error 3780: the schema snapshot defines `sales.id` as signed
  `BIGINT`, but the service-expense migration added `expenses.service_sale_id`
  as unsigned `BIGINT`.
- New installs now create the signed column. If a failed run already added it,
  the migration normalizes it to signed `BIGINT` before creating the foreign
  key, making the retry safe after MySQL's non-transactional DDL.
- The SQL schema snapshot already has matching signed `BIGINT` definitions, so
  it required no change. No production database command was run.
- PHP lint and `git diff --check` passed. The filtered feature run reported
  15 passed and 4 failures; the service-expense setting round-trip passed.
  Failures were in service-product serialization, labourer lookup, service
  checkout details, and tenant AI settings, not the migration.
- A focused rerun of the service-expense setting test passed (1 test, 12
  assertions).
- No commit or push was made.

## Follow-up — mobile service-order and checkout errors (2026-12-19)

- Fixed service order-detail mapping by capturing the per-sale expense lookup
  in the item-mapping closure.
- Constrained the sales resource ID to numeric values so
  `GET /api/v1/sales/service-laborers` reaches its static route instead of the
  generic `sales/{sale}` route.
- MySQL error 1412 occurred while checkout read `payment_methods` inside its
  transaction. The existing bounded transaction retry now treats MySQL's
  “Table definition has changed” response as retryable and restarts the
  rolled-back transaction.
- Validation passed: `DeadlockSafeTest` (5 tests, 13 assertions) and focused
  service labourer/order-detail tests (2 tests, 24 assertions); changed PHP
  files passed lint and `git diff --check`. No production database operation
  was run; no commit or push was made.

## Validation follow-up — reported service checkout errors (2026-12-19)

- Rechecked the current `master` checkout (`b1f8489`), which matches
  `origin/master`. The journal version calculation handles an empty history;
  mobile order-item mapping captures the service-expense lookup; organization
  provisioning resolves the capability gate from the container; checkout
  treats MySQL error 1412 as retryable and runs the transaction through
  `DeadlockSafe`.
- Focused verification passed: the journal-version and service-order detail
  feature tests (2 tests, 10 assertions), the organization update test covering
  `enabled_modules` (1 test, 10 assertions), and the MySQL 1412 retry test
  (1 test, 2 assertions). All five affected PHP files passed `php -l`.
- The source fixes are present on `origin/master`; this does not establish
  which revision is running in production. Some supplied alerts postdate their
  corresponding source commits (organization provisioning and mobile
  order-item mapping), so verify the production release and reload PHP workers
  if these errors continue. No production host or database was accessed.

## Follow-up — casual labourer earnings and weekly settlements (2026-12-20)

### Scope and decisions

- Record daily labour amounts as wages earned; weekly payouts are separate
  settlements.
- A settlement must also post through the existing expense/payment accounting
  flow, including its payment method and expense approval behavior.
- Add the workflow to the Retail/Distribution web and mobile labourer screens.
  Keep organization and branch scoping on all new reads and writes.
- Existing uncommitted labourer branch-assignment work in the backend and
  mobile repositories is in scope context and must be preserved.

### Status

- Implementation and validation are in progress. No production database
  operation, commit, or push.

### Implementation and validation

- Added additive weekly-payments API endpoints for the branch-scoped weekly
  summary, each labourer's daily earnings and payout history, daily earning
  entry, and weekly settlement. A settlement creates a normal expense using
  the selected expense category and payment method; if approval is required,
  it remains pending and is only counted as paid after approval. Rejected
  requests release the reserved amount.
- Added the earnings and payout tables/models, expense approval status linkage,
  and protection against editing or deleting a linked payout expense. The
  existing branch-assignment work is preserved and its update validation is
  covered.
- Centrix AS Mobile now shows weekly earned/paid/pending/available totals,
  branch and week selection, individual daily history, daily earning entry,
  and expense-backed weekly payout entry.
- Web Sales/Retail Distribution now has the same weekly totals, person history,
  daily entry, and expense-backed settlement flow. Branch assignment controls
  are enabled on the Sales route only; the shared component defaults them off.
- Validation:
  - Direct PHPUnit passed: `ServiceLaborerPaymentsTest` (3 tests, 38
    assertions), including expense posting, approval/rejection status, and
    organization-wide branch visibility. The `artisan test` wrapper displayed
    the same passing tests but exited nonzero because of existing overlapping
    PHPUnit suite configuration warnings.
  - Mobile labourer-management and payments widget tests passed (3 tests).
    Analysis passed for the changed screen and till API; analyzing the broader
    `erp_api.dart` also reports four existing warnings in unrelated code.
  - Web targeted ESLint and the production Next.js build passed. Build output
    included the existing Cache-Control and Node deprecation warnings.
- No production database operation, commit, or push. Existing unrelated dirty
  files and untracked demo images were left untouched.

## Follow-up — platform toggle for casual earnings (2026-12-20)

- Added a platform-controlled `casual_earnings_enabled` setting and placed
  “Enable casual earnings” directly below “Enable service selling” in the
  organization Sales behaviour form. It defaults off for newly configured
  organizations and is disabled unless service selling is enabled.
- The backend exposes the setting in platform config and ERP capabilities,
  strips it from organization-manager updates, and blocks casual earning and
  payout endpoints when the platform setting is off. Mobile and web hide the
  weekly casual-pay UI in that state; labourer management and service selling
  remain unaffected.
- For backward compatibility, organizations with service selling enabled and
  no saved casual-earnings value keep the previous behavior (enabled). New
  platform configurations explicitly start disabled.
- Validation: the service-labour payment feature suite passed (4 tests, 39
  assertions); targeted CapabilityGate and new-tenant-default tests passed;
  Web platform-config tests passed (40 tests), lint and production build
  passed; Mobile analysis and focused tests passed.
- The broader `OrganizationPlatformConfigServiceTest` cannot fully run in this
  local test database because existing `pos_erp_test` lacks the `products`
  table; this is unrelated to the added setting. No production DB operation,
  commit, or push.

## Follow-up — separate casual payments module (2026-12-20)

- Casual wage tracking is now a standalone module rather than being embedded
  in Labourer management on mobile and web. Labourer management remains focused
  on worker records and branch assignments.
- Added a direct “Record daily amount” flow that selects an active labourer,
  work date, amount, and optional note. Daily totals and weekly payout history
  remain branch-scoped and use the existing earnings and expense-backed payout
  endpoints; no backend schema or API changes were needed.
- Added the Casual Payments home tile in Centrix AS Mobile and a separate Sales
  navigation route in web. Both respect the existing casual-earnings capability.
- Validation: focused mobile tests passed (10 tests), targeted Flutter analysis
  reported no issues, web capability/navigation tests passed (66 tests),
  targeted ESLint and the production Next.js build passed, and
  `git diff --check` passed across the affected repositories. No commit or
  push.

## Follow-up — monthly casual payout report (2026-12-20)

- Casual Payments now selects a month and groups the existing weekly summaries
  into whole Monday–Sunday periods, including weeks that cross month boundaries.
  Each week shows earned, paid, pending-approval, and available totals, plus
  labourer totals and their daily amounts.
- Added a weekly “Mark as Paid” action on web and mobile. It uses the existing
  expense-backed weekly payout endpoint with the selected expense category and
  payment method; approval-required payouts remain pending until approved.
  Mobile now has the matching weekly payout API wrapper and confirmation form.
- No backend schema or endpoint change was needed. Month data reuses existing
  branch-scoped weekly summaries; organization-wide web reports retain the
  existing admin and branch payment-method handling.
- Validation: web month-boundary, navigation, and settings tests passed (67
  tests), targeted ESLint and production build passed. Mobile casual-payment
  widget tests passed (2 tests), and analysis of the changed screen and test
  reported no issues. Analyzing `erp_api.dart` also reports four pre-existing
  warnings in unrelated lines (3893–3915). `git diff --check` passed.
- No commit or push.

## Follow-up — casual week ordering and status (2026-12-21)

- Casual payment weeks now display newest-first while retaining their
  chronological Week 1, Week 2, etc. labels. Week headers show Unpaid, Paid,
  Pending approval, or No payouts based on the weekly summary.
- Expanding a week shows its labourers and amounts, with the expense-backed
  “Mark as Paid” action below the list. Expanding a labourer reveals their
  Monday–Sunday daily amounts. Applied consistently on web and mobile.
- Validation: web tests passed (68 tests), targeted ESLint and production build
  passed. Mobile casual-payment widget tests passed (2 tests), Dart analysis
  reported no issues for the changed screen and test, and diff checks passed.
- No commit or push.

## Follow-up — casual payments gap audit (2026-12-21)

- Added the Labourers and Casual Payments tiles to the SPA mobile profile and
  exposed them on the home screen when service sales, casual earnings, home
  visibility, and permissions allow.
- Added organization-wide casual-payment summaries and weekly settlement for
  organization admins on mobile, using the existing API. Organization
  settlement collects a payment method per branch; daily entry remains
  branch-scoped. Labourer payment history in organization scope is read-only
  and identifies each branch.
- Preserved the API's top-level branch summaries when mapping organization
  weekly data, so branch-specific payment-method setup receives the required
  unpaid balances.
- Validation: web casual-payment/navigation tests passed (16 tests), targeted
  ESLint passed, mobile industry-profile, labourer-management, branch-
  assignment, home-tile, and targeted analysis checks passed. The mobile
  organization payout widget test passes alone; running its entire test file
  fails after the preceding tests because no organization summary request is
  observed. This test-order issue remains to be isolated. `git diff --check`
  passed in all three worktrees.
- No backend source changes, commit, or push.

## Follow-up — weekly casual expense and accounting entry (2026-12-21)

- Weekly settlement now creates one expense per branch and week, titled
  “Casual Payment - Week N,” while retaining the individual labourer payout
  rows in Casual Payments. Organization-wide settlements remain branch-
  separated so each total uses that branch's payment method and accounting
  scope.
- Added an additive weekly payout-group table and nullable payout-group link;
  existing per-labourer expense and approval references remain intact. Pending
  weekly groups create one expense approval per branch, and approval updates
  the group and its labourer payouts together. Linked aggregate expenses remain
  protected from direct edit/deletion.
- Mobile and web send the displayed week number so the expense label matches
  the monthly report, including weeks crossing month boundaries. Older API
  callers may omit it and receive a week-start date label.
- Expenses use the existing accounting journal service, so the aggregate
  amount posts once as an expense when auto-posting/accounting are enabled;
  approval-required payouts post when approved.
- Validation: three focused backend feature tests passed (64 assertions),
  covering branch and organization aggregation, journal posting, expense
  protection, and approval/rejection. Web casual-payment/navigation tests passed (16)
  and targeted lint passed. The mobile organization payout widget test passed
  alone and verifies the week number payload. Its full test file still fails
  after earlier tests at the existing organization-summary request assertion.
  Targeted Dart analysis for the changed screen and widget test passed;
  analyzing `erp_api.dart` also reports four pre-existing warnings in
  unrelated lines. PHP syntax and all diff checks passed.
- No commit or push.

## Follow-up — optional labourer checkout fields (2026-12-21)

- The checkout alert at `CheckoutController.php:1441` came from the same-day
  mobile append path: `SameDayCustomerOrderService::priorItemsAsCheckoutLines`
  builds `stdClass` lines but omitted optional service/labourer fields. Checkout
  dereferenced those fields as mandatory, so standard non-service mobile orders
  could fail when an earlier order was appended.
- Synthetic checkout lines now carry through labourer attribution, service
  components, and service expenses. Checkout also treats these properties as
  optional, so ordinary orders remain independent of the Service Sales feature.
- Added unit coverage for absent and preserved service fields, plus a feature
  test for same-day mobile append with `service_sales_enabled=false`.
- Validation passed: 2 unit tests (14 assertions), the non-service mobile
  append feature test (10 assertions), and the enabled service-labourer checkout
  feature test (15 assertions). PHP lint and `git diff --check` passed.
- `vendor/bin/pint --test` reports file-wide style fixers for the controller
  and feature test; no auto-format was run to avoid unrelated formatting churn.
- No production database was queried; no commit or push.

## Follow-up — POS discounts require approval for non-approvers (2026-12-21)

- Traced the mobile POS path: when mobile discount approval is enabled and a
  user lacks `sales.discounts.give`, a non-zero discount prompts for a reason.
  `ErpApi.checkoutPos` creates the cart without applying the order discount,
  submits the discount as deferred, then checks out with `save_only`, no tender,
  stock deduction disabled, and the approval reason.
- Added a Flutter API regression proving that request sequence and pending
  checkout response. Added a backend feature test using a POS/mobile cart and a
  role without direct discount or approval permission; it confirms the deferred
  discount creates no cart approval request, then checkout creates a
  `pending_approval` sale and pending action request with the supplied reason.
- Verification passed: the focused Flutter test (1 test), backend feature test
  (1 test, 13 assertions), Dart analysis, PHP syntax check, and diff checks.
  Backend test ran with `DB_DATABASE=pos_erp_test`; no production database was
  used. No commit or push.

## Follow-up 2026-12-23 — local product attribute table

- On 2026-12-22, local `GET /api/v1/product-attributes` failed because
  `centrix_erp.product_attribute_definitions` did not exist. The table is
  present now, and the same read for user 5 returned HTTP 200. The issue
  report remains `open`. See the 2026-12-23 driving digest validation
  follow-up.
