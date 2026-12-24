# Work Log: Casual levels, service pay, and custom payout periods

Date: 2026-12-23

## Scope

Casual wage handling across this backend, `centrix-erp-frontend-web`, and
`centrixerpasmobileapp`.

- User-facing Labourers copy is Casuals. API paths and tables stay
  `service-laborers` / `service_laborers`.
- Casual registration collects name, phone, ID number, and level. Pro and
  Intern are seeded and extra levels can be added.
- Each service can store casual pay per level. Selling a service can assign
  more than one casual. Same-level casuals share that level’s rate; mixed
  levels use each level’s rate. The poster can override amounts when they
  still add up to the computed total. Each service sale is one job; product
  and material quantities are separate from service labour pay.
- Completed checkout creates casual earnings when amounts exist. Cancelling a
  sale reverses unpaid sale earnings and blocks if those earnings were already
  paid out.
- Payouts accept optional `period_start` / `period_end`. Existing Monday
  `week_start` clients keep working. Payment method is chosen by the cashier.
- Casual payments can export Name, ID, Phone number, and Amount.

## Compatibility

- `phone`, `id_number`, and `level_id` stay optional on the API. The web and
  mobile registration screens require them.
- `service_laborer_id` remains the first selected casual.
- Services with no casual rates and no custom amounts keep the previous
  single-labourer checkout and do not create automatic earnings.
- Migration `2026_12_28_000001_add_casual_levels_and_payout_periods.php` is
  additive.

## Verification

- Mobile: `flutter test --no-pub test/service_laborer_payments_test.dart`,
  `test/service_laborer_branch_assignment_test.dart`,
  `test/service_laborers_screen_test.dart`, and the casual-module case in
  `test/home_theme_settings_test.dart` passed.
- Backend: an earlier combined run passed
  `CasualLevelsAndPayoutPeriodTest` and `SameDayCustomerOrderServiceTest`.
  `ProductSellByAmountTest` then failed because checkout returned the
  validation key `service_casuals` for an unassigned labourer. The later
  `ServiceLaborerPaymentsTest` cases failed after the test database lost
  tables mid-run.
- Current checkout keeps that legacy failure on `service_laborer_id`.
  `test_service_checkout_saves_dedicated_laborer_and_order_details_show_name`
  passed with 15 assertions.
- A clean `CasualLevelsAndPayoutPeriodTest` rerun passed with 22 assertions.
- A clean `SameDayCustomerOrderServiceTest` rerun passed with 8 tests.
- A clean `ServiceLaborerPaymentsTest` rerun passed 9 tests. The remaining
  failure is `test_org_admin_can_use_one_shared_payment_method_for_all_branches`:
  the test inserts two branch payment methods named `Shared M-Pesa tender`,
  and the existing unique index `uq_org_payment_method_name` rejects the
  second name in the same organization. That index predates the casual
  levels migration.

## Deploy

- Not committed or pushed.
- Apply the additive migration before serving the new checkout and payout
  fields.

## Follow-up — sticker, tint, and wrap service-pay notes (2026-12-23)

Checked the requested service-payment rules against this API,
`centrix-erp-frontend-web`, and `centrixerpasmobileapp`.

- Production web `https://app.centrixerp.co.ke` is login-gated. Production
  `GET /api/v1/sales/service-laborers` returns 401 (route exists). Production
  `GET /api/v1/sales/service-laborer-levels` returns 404, so casual levels
  and per-service rates are not live yet.
- Local commit `44672ba9` adds casual levels, `product_service_casual_rates`,
  and multi-casual checkout. Local `centrix_erp` has those tables, 0 service
  products, 0 casuals, and 0 casual rates. No local org has
  `service_sales_enabled`.
- Current setup stores one flat casual amount per service per level on the
  product form. Checkout can auto-split that amount by selected casual
  levels and quantity. There is no separate Service payments module, no
  sale-price bands, no per-mirror rule type, and no Installer level.
- The notes need a new Service payments page: pick a registered service, set
  pay rules (flat, sale-price band, per mirror, Pro/Installer/Intern split),
  then auto-calculate earnings when a casual does the job.
- Open rule questions: inclusive band edges and the 1701–1799 / 2501–2599 /
  5001–5099 gaps; whether Installer is a new casual level; Full tint
  10,000 split; Wrap labour 10,000 “Pay now” as immediate payout versus
  accrued earning.

No code change in this check.

## Follow-up — Service payments module (2026-12-23)

Implemented a generic Service payments module across this API,
`centrix-erp-frontend-web`, and `centrixerpasmobileapp`. Services stay
`products.is_service`. Pay rules are additive and optional.

- New tables: `service_payment_rules`, `service_payment_rule_lines`.
  Migration `2026_12_31_000001_create_service_payment_rules.php` is additive
  and already applied on local `centrix_erp`.
- Calc types: `flat`, `price_band`, `per_unit`. Blank `level_id` is shared
  job pay, split equally among assigned casuals. Per-level rows use the
  existing same-level split. Price bands are inclusive; a blank max is
  open-ended; overlapping bands are rejected.
- Existing `product_service_casual_rates` remain the fallback when a service
  has no active payment rule. Flat/per-unit level rows also sync into those
  rates so older clients keep a compatible fallback.
- `POST /sales/service-payment-rules/services` registers another service
  from the payments page. Optional `branch_id` is accepted. The product is
  assigned through `ProductCatalogScopeService`, so it can be sold at that
  branch. Category, unit, and VAT default from the organization.
- Web and mobile Service payments screens can register more services, then
  set or edit the pay rule. Multi-branch orgs choose the branch on register.
- Checkout auto-calculates casual amounts from the matching rule when the
  cashier leaves amounts blank. `pay_now` is stored and shown; payout still
  happens on Casual payments.
- Installer is not seeded. Add it as a casual level on Casuals when needed.

### Verification

- Local `centrix_erp` quote/checkout: take-away band at 1,200 paid 100;
  wrap labour `pay_now` paid 10,000; a second registered service appeared
  on the list. Per-unit quote for Pro 100 + Intern 50 at quantity 2 totalled
  300.
- `ServicePaymentRuleTest` passed 33 assertions. The wrap assertion expects
  10,500 because the same Pro also earned 200 on the tint sale.
- `CasualLevelsAndPayoutPeriodTest` passed 22 assertions.
- Web ESLint on the Service payments screen passed. Mobile
  `test/industry_profiles_test.dart` passed. `dart analyze` on the new
  screen reported only the existing `DropdownButtonFormField.value`
  deprecation infos, plus the pre-existing `erp_api.dart` warnings.
- Four backend migrations were iCloud `dataless` placeholders and blocked
  `migrate:fresh` / PHPUnit. They were restored from git objects:
  `2026_06_08_000002_payroll_runs_created_at.php`,
  `2026_07_03_000001_backfill_customer_invoices_from_sales.php`,
  `2026_07_15_140000_repair_cross_org_customer_name_overrides.php`,
  `2026_07_27_000001_create_supplier_credit_notes_table.php`.
- POS still requires an open till float session on this local org. Backend
  checkout was used for the local earning check.

### Deploy

- Not committed or pushed. Oracle validation is still required before commit.
- Apply `2026_12_31_000001_create_service_payment_rules.php` before serving
  the new endpoints. Enable Services and Labour for the organization.

## Follow-up — select existing services and set casual pay (2026-12-23)

The mobile Service payments screen was calling production
`https://api.centrixerp.co.ke/api/v1/sales/service-payment-rules` and got
`The route api/v1/sales/service-payment-rules could not be found.`
Unauthenticated production checks:

- `GET /api/v1/sales/service-laborers` → 401, route exists
- `GET /api/v1/sales/service-laborer-levels` → 404
- `GET /api/v1/sales/service-payment-rules` → 404

The live API does not have the casual-level or service-payment routes yet.
Those routes exist only in this uncommitted local work.

The payments page now selects an existing service product and sets casual
pay. It no longer registers a new product or asks for a price. Templates
cover the sticker bands, tyre/PSV flat pay, tint per mirror by level, and
wrap labour pay-now. Full tint is left as an editable rule that should use
the same rates as the matching tint job.

Web lint and `dart analyze` on the updated screens passed, aside from the
existing dropdown deprecation infos. Mobile industry profile tests passed.

Deploy still needs the API commit/push, the additive migration, and a new
mobile build. Nothing was committed or pushed in this pass.

## Follow-up — immediate casual payout and undo window (2026-12-24)

The mobile app now sends `confirm_paid` after the user confirms a payout.
The API records those payouts as paid immediately and creates the linked
expense without an expense-approval queue. Callers that omit the optional
field keep the prior approval behavior.

- Added two-hour, server-enforced undo for single and weekly payouts. Undo
  reverses the linked expense journal, soft-deletes the expense, restores
  casual loan deductions, marks the payout/group reversed, and makes wages
  available again.
- The payment summary now includes recent undoable payments scoped to the
  user's organization and accessible branches. The mobile app shows an Undo
  action and warns to recover money already handed out first.
- The undo action is limited to the user who recorded the payout, an admin, or
  an expense approver; branch access and organization scoping are rechecked.
- Added additive reversal audit columns/indexes in
  `2026_12_31_000002_add_reversal_tracking_to_casual_payouts.php`.
- Existing payouts already pending approval are not auto-converted: the
  system cannot infer whether money was actually handed out. New mobile
  confirmations use the direct-paid flow.

### Verification

- Mobile `flutter test test/service_laborer_payments_test.dart` passed (10
  tests), including request/UI coverage for direct-paid payouts and undo.
- Backend PHP syntax checks passed, and Pint passed for the new migration.
- The backend feature run completed with 9 passed and 4 failed. Both new
  direct-paid/undo cases passed. The failures were test-environment or existing
  fixture issues: missing `permissions` table, duplicate `cache_locks` table,
  missing S3 bucket configuration while seeding product images, and the
  existing duplicate `Shared M-Pesa tender` unique-key conflict.

### Deploy

The migration must be applied before deploying the backend code and mobile
build. No commit, push, or deployment was made. Existing payouts that are
already pending approval remain pending for explicit resolution; they are not
automatically treated as paid.

## Follow-up — POS service price and solo casual allocation (2026-12-24)

- The POS collects the final service price before opening the casual picker.
  The picker now also displays the exact selling price used to quote pay.
- When a job has configured pay for multiple levels but only one casual is
  assigned, that casual receives the sum of all configured level amounts for
  the one service. When multiple casuals are assigned, the existing
  per-level allocation remains in effect.
- Service quantity is restricted to one job per sale line; add another
  service as a separate line.
- Verification: `flutter test test/pos_category_filter_test.dart` passed.
  The focused `ServicePaymentRuleTest` passed (52 assertions), including
  quantity rejection at quote and checkout; PHP syntax and `git diff --check`
  passed.
