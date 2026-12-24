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

No commit, push, production database query, or deployment is authorized by this
work log.
