# Work log — invoice adjustment foreign-key CI failure

Date: 2026-12-20
Topic: Critical test failures caused by an invoice ID signedness mismatch

## Finding

- CI reported MySQL error 3780 while creating
  `customer_invoice_adjustments.customer_invoice_id`: the referencing column was
  unsigned, but `customer_invoices.id` is a signed `BIGINT`.
- `database/sql/schema.sql` defines `customer_invoices.id` and its existing
  invoice-payment reference as signed `BIGINT`.
- The migration now declares `customer_invoice_id` as `bigInteger`, matching the
  referenced key without changing the table's API or existing data.

## Verification

- PHP syntax check passed for the migration.
- The test suite's environment-scoped database setting initially resolved to
  `centrix_erp`; no tests were run against it. Tests were run only after confirming
  `APP_ENV=testing` and `DB_DATABASE_TEST=pos_erp_test` resolved to `pos_erp_test`.
- Reported picking-list, payroll, stock-reservation, backoffice cart, credit
  checkout, and order-transition groups passed: 28 tests, 104 assertions.
- The KRA checkout tests that surfaced the migration error passed: 17 tests,
  122 assertions.
- The full Critical suite has not been rerun. No commit or push was made; obtain
  oracle validation before committing code changes.
