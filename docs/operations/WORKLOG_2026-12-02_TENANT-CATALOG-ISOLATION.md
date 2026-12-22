# Work log — tenant catalog isolation (2026-12-02)

Related operational context: [performance work log](./WORKLOG_2026-11-28_PERF.md).

## Findings

- Product codes are unique per organization, while `Product` uses `product_code`
  as its Eloquent key despite the physical `products.id` primary key. Product
  update, soft-delete, restore, and image persistence could therefore mutate
  multiple organizations' rows sharing a code.
- Product image routes used `BaseResourceController::findScopedModel()`, but
  `ProductController` disables its generic organization/branch scopes. The routes
  could resolve another organization's product before serving or modifying its
  image.
- `retail_package_settings` was keyed only by `product_code`, with no tenant or
  product-row identity. Retail pricing settings and settings joins could therefore
  be shared across organizations that reuse a code.

## Decisions

- Keep the public product code lookup and response contracts unchanged. Scope
  product writes by the physical row ID after the existing tenant-scoped lookup.
- Add tenant/product identity to retail package settings. The user approved
  duplicating each ambiguous legacy setting to every organization with a matching
  product code; unmatched legacy rows will remain unassigned and must not be
  exposed by organization-scoped queries.
- No production database access or destructive commands are part of this work.
- No commit or push until the repository's oracle validation gate is satisfied.

## Work and verification

- Product CRUD and image endpoint isolation was implemented with regression tests
  for same-code cross-organization updates, delete/restore, dependent cleanup,
  and image reads.
- Focused verification passed: 4 tests, 24 assertions. `php -l` passed on changed
  PHP files and `git diff --check` was clean.
- Added an additive retail-package migration that assigns legacy settings to
  their matching products and duplicates an ambiguous setting to each matching
  organization. Unmatched legacy rows remain unassigned. The stock-on-hand view
  and report joins now use product-row identity.
- Scoped retail-package API reads/writes, product catalog embedding, imports,
  AI product details, POS pricing, sale-line quantity display, reports, and
  deletion cleanup by organization/product identity.
- Added regression coverage for same-code retail settings across organizations
  and for duplicating an ambiguous legacy setting. Focused retail-package
  verification passed: 3 tests, 20 assertions, including the migration backfill.
- `php -l` passed on all changed PHP files and `git diff --check` was clean.
- A broader product/catalog/image/AI run completed 27 tests and 115 assertions;
  it exposed two force-delete cleanup failures because cleanup matched product
  row IDs only. Cleanup now uses the tenant-scoped unique `(organization_id,
  product_code)` key. The four targeted deletion, retail API, and migration
  regressions then passed: 4 tests, 27 assertions.
- The retail API/migration regressions passed again after adding direct POS
  pricing assertions: 2 tests, 18 assertions. This confirms shared product
  codes resolve distinct pricing settings per organization.
- Branch visibility regressions passed: 3 tests, 9 assertions. Stock report
  own-branch checks passed: 4 tests, 8 assertions. Pricing unit tests passed:
  6 tests, 25 assertions. PHPUnit reported deprecations in those existing test
  groups, but no test failures.
- Product and report retail-setting joins now require both product-row and
  organization identity. All changed PHP files passed lint; `git diff --check`
  passed. Test-generated images were removed and the tracked logo fixture was
  restored.
- No production database access, commit, or push was performed. Oracle
  validation remains required before any commit or push.

## Follow-up — fail-closed tenant reads and ambiguous cutover (2026-12-04)

- The earlier decision to duplicate ambiguous legacy retail-package settings
  was superseded: a shared `product_code` cannot identify which tenant's
  setting is authoritative. The cutover now stops before index changes if a
  legacy setting maps to multiple product rows; unambiguous rows are assigned
  in place. The runbook was updated to require explicit resolution first.
- Retail-package settings reads now require matching organization and physical
  product ID; API lists and report/stock joins no longer fall back to
  `organization_id IS NULL`. Pre-cutover shared-code writes remain rejected.
- Organization-scoped product relations and parent-derived sale/return product
  relations were hardened to include organization context and compatible
  branch scope. Missing organization context now fails closed in product and
  shared organization query scopes. Product create/update derives its tenant
  from active request context instead of trusting a submitted organization ID.
- Focused regressions were added for same-code tenant relation resolution,
  branch-incompatible product relations, missing organization context, and
  ambiguous cutover.
- `php -l` passed for all changed PHP files and `git diff --check` passed.
  Focused PHPUnit runs could not complete: the shared `pos_erp_test` database
  reported migration-table absence and MySQL DDL deadlocks while
  `RefreshesErpDatabase` was wiping/rebuilding it. An earlier focused run also
  exposed an unresolved relation assertion; the test was adjusted to assert
  product identity by name rather than the model's non-primary `id` property,
  but has not been rerun successfully. Treat the new relation tests as
  unverified until the dedicated test database is stable.
- No production database access, commit, or push was performed. Oracle
  validation remains required before any commit or push.

## Follow-up — branch-scoped retail-package imports

- The user confirmed that package settings should follow product catalog scope:
  organization-wide products share settings within the organization, while a
  branch-scoped product's setting belongs to its product branch.
- Found that the retail-package import job filtered products by organization
  but did not enforce the importing user's branch scope. A branch-limited user
  could therefore change package pricing for a product assigned to another
  branch in the same organization.
- Added a guard to reject those rows while retaining access to organization-wide
  products, and added a regression covering both cases.
- Verification: changed PHP files pass `php -l`; `git diff --check` passes. The
  focused regression reports 1 passed / 6 assertions, although the Artisan test
  command exits 1 after PHPUnit's existing suite-overlap/deprecation warnings.
- No production database access, commit, or push was performed.

## Follow-up — branch-scoped payroll runs (2026-12-05)

- Fixed branch-limited visibility for newly created empty payroll runs by
  adding a nullable `payroll_runs.branch_id`. Branch-locked users are assigned
  their own branch; organization-wide users can select a branch. Existing
  clients that omit the new field retain organization-wide behavior.
- Payroll period eligibility and duplicate-run checks are branch-aware. A
  run in one branch no longer blocks another branch from processing the same
  period, while legacy organization-wide runs still block branch duplicates.
- Automatic and synchronous processing now constrain employees to the run's
  branch. Branch-limited users cannot process or delete legacy organization-wide
  runs, and run ownership cannot be moved after creation.
- Added the admin branch selector to the payroll run drawer. Locked users get
  their assigned branch automatically. The employee roster and available pay
  period are loaded for that branch.
- Regression test passed: `payroll_runs_and_period_eligibility_are_scoped_to_branch`
  (1 test, 13 assertions). The existing next-unpaid-period regression returned
  403 before reaching the controller because its frozen September 2026 test
  date precedes the seeded Centrix licence start date (November 2026); this is
  unrelated to the branch-scope change.
- Frontend ESLint and production build passed. PHP lint and `git diff --check`
  passed after the final controller, migration, and test edits. Branch-specific
  run and pay-period counts are also filtered so legacy multi-branch runs do
  not expose other branches' employee totals.
- No production database access, commit, or push was performed. Oracle
  validation remains required before any commit or push; no oracle validation
  tool was available in this session.

### Follow-up — same-branch payroll access (2026-12-05)

- Confirmed payroll run access is branch-scoped, not creator-scoped: users on
  the same branch with the relevant payroll permissions can view, edit, and
  process the same branch-owned run.
- Added a regression test that creates an empty run as an organization-wide
  admin, then verifies two branch-locked users on its assigned branch can view,
  edit, and process it from separate accounts.
- Focused test passed (1 test, 11 assertions). PHPUnit exited nonzero because
  of existing suite-overlap/deprecation warnings; the test itself passed.
- The November screenshot shows an empty run. If that row has no `branch_id`,
  its intended branch cannot be inferred from payroll lines; it must be
  explicitly assigned by an admin or recreated for the intended branch.
  Production data was not queried, so the specific row's `branch_id` remains
  unverified.

## Security revalidation — hospitality shared recipes (2026-12-03)

- Fixed the HIGH finding that branch-limited users could modify or delete
  organization-wide recipes. Upsert now requires an owned branch menu product
  and rejects shared recipes for branch users; delete applies the same
  ownership check. Regression coverage verifies rejected upsert/delete and
  unchanged shared recipe data.
- Added hospitality recipe and ingredient tables to the schema snapshot. The
  base-schema rollback now includes those tables, and the 2026-08 recipe
  migration skips table creation when the snapshot has already created them.
  The initial test run exposed this duplicate-table collision; the migration
  guard resolved it.
- Verification: hospitality isolation tests passed (2 tests, 10 assertions);
  retail-package and AI price-history regressions passed (3 tests, 18
  assertions). Changed PHP files passed lint and `git diff --check` was clean.
- Final oracle verdict: **APPROVE** for the reviewed tenant/branch isolation
  changes; **APPROVE WITH NIT** for the intentionally non-reversible retail
  tenant cutover, whose rollback refuses to collapse tenant settings and risk
  data loss. No exploitable cross-tenant or cross-branch finding remains in
  the reviewed diff. The separate price-history mutation permission contract
  remains unchanged pending explicit approval.
- This is a bounded diff review, not proof that every endpoint/job/cache/offline
  path in the full application is leak-free. Full Smoke/Critical suites were
  not run. No production database access, commit, or push was performed.

## Follow-up — retail cutover rollback decision (2026-12-03)

- After the user selected all remaining findings for remediation, reviewed the
  tenant cutover rollback path. It cannot safely merge distinct per-tenant
  package settings into the legacy global product-code row without a data
  conflict policy. The existing fail-fast `down()` is retained to prevent data
  loss or cross-tenant conflation.
- The cutover runbook already requires a verified backup and documents restore
  or forward recovery; no further code change is safe without an explicit
  tenant-setting merge/data-loss policy.

## Follow-up — retail settings hidden during staged cutover (2026-12-03)

- The screenshot warning and empty settings table trace to the staged cutover:
  the endpoint only lists tenant-linked settings, while the Stage B cutover had
  been blocked on every product code shared across organizations.
- To restore the historical global setting values without retaining shared
  runtime records, Stage B now copies each legacy setting into an independent
  organization/product row for every matching product. Copies retain a common
  `backfill_source_id`; after cutover, reads and writes remain tenant-scoped.
  Existing tenant-specific conflicts, duplicate legacy rows, and orphaned
  settings still fail preflight instead of being overwritten or dropped.
- The pre-cutover write guard remains in place until the cutover has completed;
  removing it while the global unique index and legacy rows remain would risk
  one organization changing another's package settings.
- The migration regression now verifies ambiguous legacy settings are copied
  to both organizations and subsequent writes are independent. The focused
  cutover and pre-cutover safety regressions passed (4 tests, 35 assertions).
  PHP lint and `git diff --check` passed.
- No production database was accessed or changed. To restore production
  settings, deploy the migration update, drain legacy API/workers, take and
  verify a backup, then run Stage B using the cutover runbook and confirm all
  rows are tenant-linked.

## Follow-up — reported cross-tenant product deletion incident (2026-12-03)

- Inspected the report against local refs and code. Fix `2a33aad6` is an
  ancestor of both `origin/main` and `origin/master`; current local/remote
  `master` is `864634ae`, and `origin/main` is `aa84afe0`. `destroy()` scopes
  the product lookup before changing the Eloquent key to physical `id` for
  soft delete; restore does the same. Force delete and retail-setting cleanup
  operate on the selected row / organization.
- The product deletion regression passed locally: 1 test, 8 assertions.
- Deployment status and the reported production image were not independently
  verified. GitHub CLI is unauthenticated here, and no production environment
  was accessed. The Docker Publish workflow on `main` and `master` publishes
  an image and dispatches a deploy event to `chegelawrence/centrixerpk3setup`;
  verify the relevant workflow/deploy run and live image SHA before declaring
  production remediated.
- No source change, production access, recovery write, commit, or push was
  performed. Treat restoration as a separate, read-only candidate audit first;
  restore only collateral rows confirmed against the original tenant/catalog
  state and a verified backup.

## Follow-up — branch-scoped price history and hospitality recipes (2026-12-03)

- Added branch ownership to price history and hospitality recipes. Price-history
  reads, writes, AI lookups, and updates now use organization and branch context;
  history updates cannot transfer a row to another branch.
- Recipe list, upsert, find, delete, ingredient resolution, stock deduction,
  and COGS estimation now enforce menu-item branch context while allowing
  organization-wide products where intended. Added a reversible migration to
  backfill recipe branches and align product-code collations.
- Verification after the final migration change: hospitality recipe and
  tenant/price-history regressions passed (3 tests, 22 assertions); retail
  package and AI price-history regressions passed (3 tests, 18 assertions).
  `php -l` passed on changed PHP files and `git diff --check` was clean.
- Oracle security revalidation of the current isolation diff is pending.
  The existing price-history route still authorizes mutations with
  `catalogue.view`; tightening this changes the existing permission contract
  and is awaiting explicit approval. Full-system isolation has not been proven.
- No production database access, commit, or push was performed.

## Follow-up — branch-scoped price history (2026-12-03)

- Oracle review found that product relations without owner `branch_id` matched
  branch-specific products. Product-code relations now resolve only
  organization-wide products when branch context is absent. Retail-package
  settings retain their exact `product_id` association; their API additionally
  applies the caller's product-catalog scope.
- Added nullable `branch_id` to price history through an additive, reversible
  migration. Existing rows inherit the product branch by matching both
  organization and product code; unmatched rows are excluded from scoped API
  reads because they cannot resolve to a scoped product.
- Price-history API writes now resolve products within the active organization
  and accessible branch, set branch from the product, and use scoped lookups
  for updates. List/show/update/delete queries restrict branch-limited users to
  their branch and shared products. Product edits and hospitality price changes
  also record the product branch.
- The AI price-history tool now applies the same branch scope to product
  resolution and history rows.
- Verification: focused tenant/relation, price-history API, retail-package API,
  and AI history regressions passed (4 tests, 26 assertions). PHP lint and
  `git diff --check` passed.
- No production database access, commit, or push was performed. Full Smoke and
  Critical suites and oracle revalidation remain outstanding.

## Verification addendum (2026-12-03)

- After the final branchless-relation and AI query guards, the focused tenant,
  retail-package, and branch-user AI regressions passed again (4 tests, 26
  assertions). The organization-wide AI price-history regression also passed
  (1 test, 6 assertions).
- All changed PHP files pass `php -l`; `git diff --check` is clean.
- Oracle revalidation is still pending. No production database access, commit,
  or push was performed.

## Follow-up — organization package-selling switch persistence (2026-12-03)

- The Inventory panel sends `enable_retail_package_selling` in its PATCH payload
  and resets the toggle from the server response. The backend stores the value
  under the organization-scoped `module_settings.sales` section and returns it
  in the inventory response.
- Added a fresh-GET assertion to
  `tests/Feature/TenantOrganizationSettingsTest.php`. The focused test passed
  (1 test, 7 assertions); the frontend inventory payload tests passed (6 tests).
  Local backend PATCH followed by a fresh GET returns the switch enabled.
- The backend implementation is already present on `origin/master` at
  `aa84afe08e150e12a76d2cde388bca2b409df2a3`. The reported live behavior
  requires this backend version to be deployed; the UI turns the switch back
  off when the API response reports it as disabled.
- Deployment was not run: GitHub CLI is unauthenticated in this environment,
  and the GitHub Actions API could not access the repository. The user chose to
  deploy `origin/master` themselves. No push or production change was made.
- The worktree contains additional uncommitted retail-package/migration changes
  and untracked product images. These were left untouched and must not be
  included in a release without review.

## Follow-up — retail package quantity selection

- Added the default-off, organization/product-scoped
  `enable_retail_package_quantity_selection` setting. Product sales-helper
  responses provide the configured small, middle, and full package choices.
- Cart add, update, replace, and checkout replay accept an optional
  `retail_quantity_unit`. The server converts the chosen count to base quantity
  for pricing and stock reservation, and retains the selected UOM/measure level
  for sale history and display. Requests omitting the new field retain the
  existing base-quantity behavior.
- Cart and checkout sale responses now include additive `display_quantity` and
  `qty_disp` values; checkout leaves existing price fields unchanged.
- Added API documentation and tests for settings/options, disabled/invalid
  choices, conversion, stock reservations, and saved sale/receipt display.
- Verification: all changed PHP files pass `php -l`; `git diff --check` passes.
  The focused quantity-setting and cart/checkout tests passed (2 tests, 30
  assertions); the receipt-display regression passed again individually (1
  test, 21 assertions). The broader related run completed with 57 passed and 7
  failures in `SalesCartCheckoutStockTest` (including existing fixture,
  permissions, and held-order status expectations), plus 3 deprecations. The
  retail-package setting tests and related display/pricing unit tests passed.
- No production database access, commit, or push was performed. Oracle
  validation remains required before any commit or push.

## Verification — POS package quantity selectors

- Wired the opt-in package choices into the ERP web POS and Centrix mobile
  sales flow. Both clients convert the selected count for pricing/stock previews
  and send the count with `retail_quantity_unit`; the web offline cart retains
  base quantity and selected measure metadata for replay.
- The default choice is the smallest unit for normal retail and the full package
  for package-only retail, with a fallback to an available configured option.
- Tightened backend setting resolution to the tenant-scoped physical product
  row, including the sales-helper response, so matching product codes in other
  organizations cannot supply quantity options.
- Verification: focused backend setting/cart tests passed (2 tests, 30
  assertions); web package-line/merge tests passed (96 tests); mobile POS
  pricing tests passed (13 tests). PHP lint and `git diff --check` passed.
  ESLint reported 0 errors and 32 existing React-hook warnings. Dart analysis
  reported no errors and one existing `use_super_parameters` info.
- No production database access, commit, or push was performed.

## Follow-up 2026-12-23 — local retail package tenant column

- 2026-12-22 local errors showed `/api/v1/retail-package-settings` querying
  `retail_package_settings.organization_id` before that column existed on
  `centrix_erp`. The column is present now, and the same list read for user 5
  returned HTTP 200 with 10 rows. The three issue reports remain `open`.
  Details are in the 2026-12-23 driving digest validation follow-up.
