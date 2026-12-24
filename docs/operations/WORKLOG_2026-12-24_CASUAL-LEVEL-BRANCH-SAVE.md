# Work log: organization-wide casual level updates

Date: 2026-12-24

Cross-reference: [WORKLOG_2026-12-24_SERVICE-PRODUCT-UOM.md](./WORKLOG_2026-12-24_SERVICE-PRODUCT-UOM.md)

## Investigation

- The mobile casual form represents an organization-wide assignment with
  `is_org_wide: true` and an empty `branch_ids` list.
- `ServiceLaborerController::update` called `resolveBranchIds` on that empty
  list before checking `is_org_wide`, so edits failed with “Select at least one
  active branch in your organization.”
- The casual form defaults an unassigned level to the first active level. Since
  the failed update did not persist that selection, the POS quote endpoint still
  saw a casual without `level_id` and rejected the configured service pay rate.

## Decision

- Keep the API contract unchanged. For organization-wide updates, skip scoped
  branch resolution and clear branch assignments as the existing later update
  logic intends. Continue validating explicit branch assignments for
  branch-scoped casuals.
- Add a regression test covering an organization-wide casual level update and a
  successful quote using an existing level-based service payment rule.

## Verification

- `php -l` passed for the controller and feature test; `git diff --check`
  passed.
- Added a feature regression test that updates an organization-wide casual
  with an empty `branch_ids` list, persists the level, and quotes configured
  pay for that level.
- The feature test was not executed: its `RefreshesErpDatabase` setup runs
  `migrate:fresh` against the shared `pos_erp_test` database. No destructive
  database operation was run.
- `vendor/bin/pint --test` reports file-wide style fixers in the touched PHP
  files; no broad formatting was applied to avoid unrelated changes.

## Follow-up: display configured service pay rates

- The Service payments screen showed the per-service summary but only rendered
  detail subrows for `price_band` rules. Flat and per-unit level rates were
  present in the API response and PDF export but invisible on the service card.
- Updated the card subrows to show each casual level and configured amount for
  flat and per-unit rules, while retaining the existing selling-price ranges
  for `price_band` rules.
- The focused mobile service-payments test passed, including flat level rates,
  price bands, and PDF export; Flutter analysis passed for the changed screen
  and test.

## Follow-up: hide service setup for amount-sale products

- Hid the service setup section in mobile Add/Update Product and the web
  product form whenever sell-by-amount is enabled, so the two selling modes
  cannot be selected together through these forms.
- Added mobile regression coverage for enabling amount-sale on a new product
  and editing an existing amount-sale product.
- The focused Flutter test and analysis passed. Web product-form tests (27)
  and ESLint passed.

No commit, push, production database query, or deployment is authorized by this
work log.
