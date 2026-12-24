# Work log: UOM belongs to products, not services

Date: 2026-12-24

Cross-reference: `WORKLOG_2026-12-17_MOBILE-UOM-SELECTOR.md` documents the
mobile product UOM picker and reference-loading behavior.

## Finding and decision

- Product services currently share the product `unit_id` field. Mobile Add
  Product defaults it to the first factor-1 UOM, commonly Piece, and POS
  surfaced that UOM on service rows.
- `products.unit_id` is `NOT NULL`; the API's product endpoints and the
  Service payments registration path also assign/expect a UOM for services.
- The requester confirmed that existing service UOM IDs should be cleared,
  not merely hidden while retaining legacy values.

## Implementation

- Added `2026_12_24_030000_allow_services_without_product_uom.php` to back up
  existing service UOM IDs, make `products.unit_id` nullable, and clear service
  UOM IDs. Its rollback restores backed-up IDs and assigns a fallback unit to
  services created after the migration.
- Product writes now require a valid UOM for non-services and normalize service
  UOMs to `null`; model saves enforce the same invariant for direct writers.
- Spa service product creation and Service payments registration no longer
  require or generate a UOM. Spa tips continue to use normal product defaults.
- Report joins that would otherwise drop no-UOM services now use left joins.
- Mobile and web product forms hide UOM for services and submit `unit_id: null`.
  Products still require a UOM; mobile service forms remain usable even when no
  UOM reference rows exist.
- Mobile catalog parsing suppresses UOM labels for services, and POS does not
  show a unit label as service stock status.

## Verification

- `php -l` passed on all changed backend PHP files; Pint passed for the new
  migration; `git diff --check` passed in all three repositories.
- The new migration's up/down path passed an isolated in-memory SQLite exercise,
  including restoring an existing service UOM and assigning a fallback to a
  service created after migration.
- Mobile `flutter test test/product_retail_toggle_test.dart` passed (22 tests);
  `flutter test test/pos_category_filter_test.dart` passed.
- Flutter analysis passed for the changed mobile files other than
  `erp_api.dart`. Analyzing that file reports four existing warnings in report
  parsing around lines 3968-3990; none are in the changed product API code.
- Web `npm test -- src/components/products/product-form.test.js` passed (27
  tests), and ESLint passed for the changed form and test files.
- Backend feature tests were not run: their `RefreshesErpDatabase` setup runs
  `migrate:fresh` on the shared `pos_erp_test` database, which has previously
  been observed missing required tables. No database reset or production DB
  operation was performed.

No commit, push, production database query, or deployment is authorized by this
work log.
