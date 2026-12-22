# Work log — Product sizes / style catalogue speed gaps (2026-12-07)

Cross-ref: general perf log `WORKLOG_2026-11-28_PERF.md`. This thread is the
Size-setup catalogue path (capabilities → permissions → product sizes / style form).

## Verdict (read first)

No capabilities or permission-matrix regression from the Product sizes feature.
`product_catalogue_mode` is a cheap runtime flag on the already-loaded org.
Permissions reuse existing `catalogue.products.*` / `products.manage` aliases
(no new codes, no seed churn).

Real gaps found and addressed (additive):

| Gap | Risk | Fix |
|---|---|---|
| Destroy "size in use" scans products by `(organization_id, size_label)` with only `(organization_id, style_code)` indexed | Medium on large catalogues | Migration `2026_12_07_180000_add_products_org_size_label_index` |
| `GET /product-styles/options` always ran COUNT then SELECT for sizes | Low but every style-form open | `activeSizeLabels()` now one SELECT in steady state; seed only when empty |
| `ensureDefaultSizes` used `count()` | Low | `exists()` |
| Destroy used `count()` when boolean is enough | Low | `exists()` + clearer message |
| Style edit form waited for refs before fetching the style | Low UX | Parallel `Promise.all` including style GET |

## Capabilities path

- Cached payload (`OrganizationCache::remember`) unchanged.
- `applyRuntimeCapabilityFlags` sets `product_catalogue_mode` via
  `modeForOrganization($org)` — string normalize only; **no extra DB hit**.
- FE nav gate `requireStyleSizeCatalogue` is client-side from that flag — free.

## Permissions path

- Routes mirror products/uoms: OR middleware via `EnsurePermission`.
- First matching code short-circuits; admins usually hit `catalogue.view` /
  `products.manage` early. Same pattern as existing catalogue APIs.
- No new permission rows → no matrix growth.

## Follow-up fixes (same day)

- `ProductStyleController@show` no longer calls full `listStyles`; uses indexed
  `findStyle(org, style_code)`.
- `listStyles` / `findStyle` / `sizes` select only needed columns.
- FE: `fetchProductStyleOptionsCached` (60s TTL) + invalidate on Product sizes CUD
  and custom-size POST from the style form.
- Seed-on-first-index kept as safety net (exists-only; provision already seeds).

## Next

- Oracle-validate then commit when asked.
- After deploy, optional: EXPLAIN destroy/size lookups on a large Size-setup org.

## End-to-end catalogue validation (2026-12-08)

- Completed the size-SKU flow review across backend, web, and mobile. A style
  stores one product row per size, so existing stock and sale lines remain
  keyed to the selected SKU; web already selected a size, and mobile now uses
  the same branch-aware size endpoint before adding the SKU to its cart.
- Style list/detail/size reads now honor the user's organization and selected
  branch. Updates and deletes reject styles that include rows outside that
  branch, avoiding a partial-scope mutation of a style shared across branches.
- Removing a size or deleting a style with positive on-hand shop/store stock is
  rejected; deleted SKU codes remain reserved so recreating a style does not
  collide with soft-deleted product records.
- The style registration form no longer offers organization-wide scope because
  the backend requires branch-assigned products. Web size lookups include the
  active branch.
- Unrelated in-progress worktree changes (including batch-tracking work and
  existing POS changes) were preserved; no commits were made.

### Validation

- `APP_ENV=testing DB_DATABASE=pos_erp_test php artisan test tests/Feature/ProductSizeCatalogueTest.php` —
  10 tests, 53 assertions passed. The test trait runs `migrate:fresh`; the
  explicitly selected `pos_erp_test` database is the dedicated test database.
- `php -l` passed for the changed controller, catalogue service, and feature
  test; `vendor/bin/pint --test` passed for those files.
- Mobile `flutter test test/product_item_catalog_test.dart test/style_size_picker_dialog_test.dart` —
  all tests passed; targeted `flutter analyze` reported no issues.
- Web tests previously passed (2 files, 8 tests); ESLint reported no errors
  (33 warnings).

### Remaining

- No implementation or validation blocker remains. Oracle validation and
  commit are deferred until explicitly requested, as required by repository
  workflow.

## Size-SKU stock balance follow-up (2026-12-08)

- Confirmed stock receipt and stock-take operations use the concrete size
  product code as the inventory key, with branch balances stored separately.
- The size picker fetches those concrete product codes through `/products`;
  branch-scoped product responses overlay shop/store quantities from
  `current_stock` and account for active reservations. The picker merges this
  data by SKU, so the parent style does not combine quantities across sizes.
- Extended `ManualStockReceiveTest` to verify that, after receiving two sizes,
  the branch-scoped lean product API returns each SKU's own shop and store
  available balances. Focused PHPUnit run passed (1 test, 14 assertions);
  PHP syntax checks passed for the receive and stock-take balance tests.
- No stock-accounting code change was needed; the follow-up adds regression
  coverage for the catalogue/picker balance response. No commit was made.

## Catalogue parity follow-up (2026-12-08)

- Lean product lists omitted `style_code` and `size_label`, preventing mobile
  and web catalogue consumers from consistently identifying size SKUs. Added
  both fields to the existing lean projection without changing filtering or
  authorization. Deploy this backend change with the client updates.
- The size pickers now resolve the selected branch's catalogue rows before
  use, preserving sales pricing, unit and available-stock information. Mobile
  also provides branch-scoped style creation and editing through existing APIs.
- The focused feature test against the dedicated `pos_erp_test` database passed
  with four assertions. A later full feature-suite run passed 10 tests but one
  failed during `migrate:fresh` with a MySQL foreign-key migration deadlock
  (52 assertions); that run did not complete successfully.
- Mobile focused tests passed (36 tests), including a 320 px form and picker;
  targeted analysis reported three existing POS informational notices. Web
  focused tests passed (10 tests) and targeted ESLint passed.
- No commit or push was requested; oracle validation is required before any
  later backend commit or push.

## Follow-up 2026-12-09 — intermediary price import

- The web CSV parser normalized `intermediary_wholesale_price`, and the mobile
  catalog parser already mapped that API field, but `ImportProductsJob` did not
  copy it into the product create payload. Imported intermediary prices were
  therefore lost before persistence.
- The import job now preserves and validates a non-negative intermediary price
  when the organization's intermediary pricing feature is enabled. Hospitality
  imports and organizations without the feature remain unchanged.
- Added a backend import/API regression test (1 test, 5 assertions) and extended
  the mobile catalog parser test. Both targeted test runs passed.
- A separate existing-import regression run could not initialize because
  `pos_erp_test.migrations` was missing while another backend test suite was
  active; it failed before assertions, so no rerun was attempted.

## Follow-up 2026-12-22 — optional size on single product create

- Style & size orgs can now add a size when creating a single product. Size
  stays optional: a blank size still creates an unsized product, matching the
  previous single-product path.
- When a size is supplied, `POST/PUT /products` assigns `style_code` (reusing
  an existing style with the same product name and branch when one exists) and
  stores `size_label`, so the product groups with other sizes and **Add Size**
  still works. Duplicate size on that style is rejected.
- Existing clients that omit `size_label` are unchanged. Empty size on update
  does not clear an existing size SKU.
