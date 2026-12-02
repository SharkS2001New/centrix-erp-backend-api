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
