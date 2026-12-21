# Work log — mobile customer address schema error

Date: 2026-12-21
Topic: Restore mobile customer list/create/update when `customers.address` is absent

## Finding

- `MobileCustomerService::list()` selects `customers.address`, but the checked-in
  customer schema did not define the column. This caused the reported unknown
  column error on `GET /api/v1/mobile/customers`.
- The mobile customer form already sends and displays an address, while the
  mobile API validation and `Customer` model discarded it.
- No production database was queried or changed.

## Change

- Add a nullable `TEXT` address column with a guarded, reversible migration and
  include it in the fresh-install schema.
- Pass the optional address field through mobile customer validation,
  normalization, persistence, and existing response presenters.
- Preserve existing tenant/branch scoping and API response fields.

## Verification

- `php -l` passed for the changed controller, model, service, migration, and test.
- `APP_ENV=testing DB_DATABASE_TEST=pos_erp_test php artisan test tests/Feature/MobileSalesApiTest.php --filter=test_mobile_session_can_list_and_create_customers`
  passed: 1 test, 13 assertions.
- The regression covers customer listing (the reported failing query), and
  address persistence through mobile create and update.
- No production database was queried or changed; no commit or push was made.

## Related operational record

- Test-database safeguards are documented in
  [WORKLOG_2026-12-20_CI-INVOICE-ADJUSTMENT-FK.md](./WORKLOG_2026-12-20_CI-INVOICE-ADJUSTMENT-FK.md).
