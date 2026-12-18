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
