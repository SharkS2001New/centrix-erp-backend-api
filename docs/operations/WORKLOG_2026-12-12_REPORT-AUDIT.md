# Report Audit Work Log — 2026-12-12

Continues the inventory work documented in
[WORKLOG_2026-12-12_STOCK-FLOW-AUDIT.md](./WORKLOG_2026-12-12_STOCK-FLOW-AUDIT.md).

## Scope and status

The user requested an end-to-end accuracy and usability review of ERP reports
across the backend, web, and mobile clients. This audit is still in progress;
the checks below are confirmed fixes, not a claim that every report has been
fully audited. No production data was changed, and no commit or push was made.

## Confirmed findings and changes

- Stock Chain lifecycle dates now include history through the report end date,
  and stock value uses the shared effective-cost logic with a latest-receipt
  fallback. The web copy describes the displayed quantities as on-hand rather
  than available. The user approved these output corrections.
- HR dashboard KPIs now respect a selected or forced branch while preserving
  organization-wide totals for unfiltered organization users.
- `contracts_expiring_90d` previously counted active employees with contract
  end dates in the past. The user approved limiting the KPI to contract end
  dates from today through 90 days ahead. An additive, reversible migration
  updates `v_hr_dashboard_kpi`; `database/sql/schema.sql` and the selected-
  branch query use the same boundary.
- Mobile sales-report fallback calculations lacked server report dimensions
  and measures (including supplier identity, UOM splits, VAT, discounts, and
  complete detail rows). These fallbacks could present partial values as
  complete reports. With the user's approval, the mobile client now surfaces
  the API error instead. The existing report screen renders an error state;
  it does not display fallback totals.
- Several report test fixtures were corrected to use valid schema fields and
  deterministic timestamps, so the regressions exercise the intended date,
  branch, and module-access filters.

## Validation

- `php -l` passed for `HrReportController.php`, the new migration, and
  `HrReportsTest.php`.
- Focused `HrReportsTest` branch/expiry regression passed (14 assertions).
- Previously completed focused backend regressions passed for Stock Chain,
  Stock Valuation, Reports Dashboard, finance report filtering, invoice-payment
  branch filtering, and HR branch KPIs.
- Mobile `flutter test test/erp_api_report_cashier_filter_test.dart` passed.
- Mobile targeted `flutter analyze` reported no issues; Dart formatting and
  `git diff --check` passed.
- Broader local suites previously encountered test-environment failures from
  missing schema tables (`webauthn_credentials`, `users`, and
  `platform_subscriptions`) and an unrelated Hospitality POS fixture failure.
  Those failures were not presented as report regressions or silently ignored.

## Open work

- Continue the report-by-report calculation and tenant/branch-scope review,
  including remaining Operations, Accounting, Hospitality, and mobile report
  paths; validate summary and detail-row parity where endpoints are shared.
- Re-run broader report suites once the local test database has a consistent
  schema. Do not use destructive migration commands outside a dedicated
  `*_test` database.
- Review any newly surfaced behavior changes with the user before altering
  existing report value semantics.
- Oracle validation is still required before any commit; no oracle validation
  tool was available in this session.

## Follow-up verification

- Ran 14 backend report-focused feature files: 97 tests passed and 1 failed
  because the explicit HR report-disable fixture used a dense cascaded module
  map, which intentionally drops inherited false flags. Changed that fixture to
  the sparse override map that represents an explicit organization disable;
  the focused regression then passed (2 assertions). The entire 14-file group
  was not rerun after this test-fixture correction.
- The report-focused run also passed Stock Chain, branch-scope, mobile manager
  report catalog, dashboard, trip-load, supplier-sales, HR, sales, EOD,
  operational-permission, branch-transfer, low-stock, and KRA-receipt tests.
