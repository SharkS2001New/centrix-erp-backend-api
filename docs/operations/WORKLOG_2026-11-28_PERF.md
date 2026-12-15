# Work log — performance pass (2026-11-28/29)

Running record of the performance investigation and fixes so the next session
can pick up without re-deriving context. Append to this file (do not rewrite
history); start a new dated work log for an unrelated effort.

## TL;DR — where to pick up

- Five perf commits are on `origin/master`. **Only `99dd92a9` is deployed** (running
  image `sha-99dd92a`); the other four are **not live yet**.
- The highest-value open thread is **checkout latency**: instrumentation shipped
  (`b63e6e8a`), but the fix is not written — it needs a post-deploy re-sample of the
  "Slow checkout" log to locate the unaccounted transaction time.
- The lock-contention capture on the DB host has been **stopped and disabled**; it
  already proved checkout is not lock-bound.

## Hard rules in force (see AGENTS.md)

1. No breaking changes — additive / result-preserving only.
2. Oracle validation before any code commit or push.
3. Fetch upstream before implementing; commit/push to **master only** (backend repo).

## Shipped (backend repo, on origin/master)

| Commit | Endpoint / area | What it did | Deployed |
|---|---|---|---|
| `05ebe48d` | POS order search, EOD till, journal cleanup, mail stats | `(organization_id, pos_order_num)` index; EOD till child-aggregate session scoping + indexed-equality date; journal lookup org-scoped; mail stats one grouped query | No |
| `8ef8a636` | `GET erp/capabilities` | Reuse already-loaded org in `PasswordExpiryService::statusForUser` (drops a per-request `Organization::find`) | No |
| `bd27ae03` | permissions N+1 (checkout / transition / capabilities) | `PermissionCatalog` auto-primes the catalog after N distinct point lookups; collation-correct SQL fallback preserves grant/deny | No |
| `b63e6e8a` | `kra/device-status` + checkout | 3s health-probe budget (was 8s, parked a worker); added `lock_ms` + `setup_ms` to the "Slow checkout" log (diagnostic only) | No |
| `99dd92a9` | `GET admin/organizations` | Per-row `allModules()` (~34 module decisions/org) replaced with one `enabled('admin')` | **Yes** |

Each was oracle-validated. `bd27ae03` was BLOCKED on first review (a collation miss
could have flipped a grant to a deny) and fixed before merge.

## Investigated, no code change (by design)

- **auth/login (~3.5s):** CPU-bound bcrypt at 12 rounds (framework default), not DB.
  No safe code fix (lowering rounds weakens password security).
- **checkout (~5.6s avg, outliers 25–33s):** NOT lock contention (capture caught 0
  relevant long holds), NOT KRA (slow samples had `pending_kra=false`, `kra_ms=0`).
  Controller self-timing (`total_ms`) never exceeded ~7.4s while middleware recorded
  up to 33.8s — the 25–33s outliers were a transient app-tier window where **every**
  endpoint was slow with the DB and node idle. Steady-state cost is ~2.2s median
  "unaccounted" time inside the transaction. Instrumentation (`b63e6e8a`) will localise
  it after deploy. Do not rewrite the 2,946-line checkout path on inference.
- **admin/organizations further cut:** after `99dd92a9` it is ~2.5–3s; the remainder is
  per-org license resolution. Two safe options were rejected: the `enabled()` reorder
  was oracle-BLOCKED (changed exception propagation + broke a call-count test), and a
  bulk license-cache warm is high-risk/low-ROI for a ~23-req/day admin screen.
- **PATCH settings/finance (listed as "21s"):** red herring — a single 142s outlier
  skewed the average; the other samples were < 1.6s.
- **Checkout stock lock (`current_stock FOR UPDATE`):** the capture's contention is
  correct same-product serialization; lock-held work is already ~70–90ms and the only
  movable step risks `products.stock_in_*` drift. Left unchanged intentionally.

## App-tier / infra findings

- Backend is **Apache mpm_prefork + mod_php** (not php-fpm), configured in the backend
  `Dockerfile`. Helm chart lives in `../centrixerpk3setup`.
- Prod overlay (`values-prod.yaml`): `replicaCount: 3`, `autoscaling.enabled: false`,
  `resources.{requests,limits}: null` (no pod CPU/memory limits). Node ~40% load, no OOM.
- The 25–33s outliers correlate with a transient app-tier stall, not a standing
  misconfig. No infra change made.
- **Security flag (not addressed, user deferred):** `centrixerpk3setup` backend
  `values.yaml` holds plaintext prod secrets (DB password, super-admin password, Reverb
  secret, APP_KEY). Recommend sealed/external secrets + rotation.

## Evidence sources (how to reproduce)

- DB host access: `infra/inventories/production/ssh_config` → `centrix-db` (ProxyJump via
  `centrix-app`), `sudo mysql` on the local socket. Read-only.
- Live telemetry: tables `platform_speed_api_minutes` (per-route latency) and
  `platform_speed_query_minutes` (query fingerprints / N+1) in the `centrix` schema.
  These became reliable only after the ERP Speed fix in `ea672dad` (recorder/tracker
  made request-scoped + query listener wired).
- Checkout self-timing: `Log::warning('Slow checkout', ...)` in `CheckoutController`
  fires when `total_ms >= 2000`; read it from the backend pods (Loki / `kubectl logs`).
  After `b63e6e8a` deploys it includes `lock_ms` and `setup_ms`.
- Slow-log / lock capture runbooks: `docs/operations/MYSQL_SLOW_QUERY_LOG.md`, and the
  lock-capture tooling/runbook on infra branch `ops/lock-contention-capture`.

## Open threads / next steps

1. **Deploy the four pending commits**, then re-sample `admin/organizations`, the
   permissions N+1 digest, and the "Slow checkout" log (for `lock_ms`/`setup_ms`).
2. **Checkout:** once instrumentation is live, localise the unaccounted `tx_ms`, then
   propose a targeted non-breaking fix (oracle-gated).
3. **infra:** two ops branches pushed and unmerged — `ops/lock-contention-capture` and
   `ops/containerd-image-prune` (daily `crictl rmi --prune` cron, applied live once and
   reclaimed ~92 GB; the cron is committed but not yet applied via Ansible). A fix branch
   `ops/prune-fact-gather-fix` is also open.
4. Reconcile `MYSQL_SLOW_QUERY_LOG.md` runbook (it documents a 1s threshold and a
   different path than the deployed 0.5s `/var/log/mysql/slow.log`).

## 2026-11-29 — Mixture sale display and stock validation

- Grouped mixture components into one display-only line across mobile receipts and
  order views, web sale/order views and printouts, customer order history, and
  offline POS restore/sync paths. Persisted sale-item components remain intact for
  stock, returns, and accounting.
- Verified the backend's existing component-level stock flow with
  `tests/Feature/ProductMixturesCartTest.php`: reservations and `POS_SALE` ledger
  movements retain component quantities (3 and 0.3), `stock_balanced` is set, and
  shop stock falls from 100 to 97 / 99.7. No inventory aggregation was introduced.
- Validation: the full mixture feature file passed (5 tests, 34 assertions);
  mobile receipt tests passed (7 tests) and targeted `flutter analyze` reported no
  issues; web mixture/print/offline tests passed (40 tests), and ESLint reported no
  errors (31 existing hook-dependency warnings in the large POS screen).
- The stock regression initially exposed strict decimal-string comparisons in the
  test; assertions now compare fractional DB values with a small numeric tolerance.
  Tests ran against the configured test DB only. No production data was queried or
  changed, and no commit or deployment was made.
- Open: before committing any code, follow the repository's oracle-validation gate.

## 2026-12-08 — Intermediary stock values

- Added additive stock-on-hand summary values for intermediary-price and retail-price
  valuation, alongside the existing purchasing-cost totals. Valuation uses the report's
  existing available-quantity and UOM conversion rules; intermediary-held stock remains
  included and active reservations remain excluded.
- Added lifetime retail sales to the intermediary settlement response without changing
  existing period fields. The mobile Stocks screen now shows three organization totals,
  or only held-stock value and lifetime sales value for an intermediary/selected account.
  The Intermediaries screen also displays current held-stock value per account and branch.
- Reviewed existing own-account scopes: product lists apply the assigned-products filter,
  mobile sales lists scope to the signed-in cashier, and non-manager delivery lists scope
  to the signed-in cashier. No access-control behavior was changed.
- PHP syntax checks and targeted Flutter analysis passed. An initial backend run overlapped
  a concurrent `ProductSizeCatalogueTest` process on `pos_erp_test` and was invalidated
  when the shared schema changed during seeding. After that process completed,
  `StockValuationSummaryTest` (11 tests) and `SalesRepStockAllocationTest` (10 tests)
  passed. The settlement file's only initial failure was an integer-vs-float JSON assertion
  on the existing held-stock value; it now compares numeric values with a small tolerance,
  and `IntermediarySettlementTest` passed (3 tests, 50 assertions) on rerun. A focused
  rerun of the stock-summary test also passed (12 assertions), including shop/store split
  values and UOM conversion.
- No production data was queried or changed. No commit or deployment was made.

## 2026-12-12 — Web receiving continuation and Store inventory recheck

- Rechecked Store stock receiving and stock-take paths across mobile, web, and
  backend. The backend receipt service posts the requested `stock_location` to
  the inventory ledger and mirrors the resulting balance into the matching
  `current_stock` location column. Stock-take completion likewise applies
  counted lines against each line's location; no backend behavior change was
  indicated by the code review.
- Found both web LPO receiving flows stopped on the first failed line, leaving
  later selected products unattempted. They now continue line-by-line, report
  partial results, refresh the LPO after successes, preserve failed line input,
  and clear already-received quantities to prevent duplicate retries. Authorization
  failures stop further requests.
- Added web helper coverage for continuation after a line failure and stopping
  after authorization failure. Added backend regression assertions for multiple
  Store receipts and multiple Store stock-take counts.
- Web receiving helper tests passed (17 tests), targeted ESLint passed with one
  pre-existing hook-dependency warning, and the production web build passed.
  Backend PHP syntax checks passed. Backend feature tests could not run because
  the explicitly selected `pos_erp_test` database is missing required tables
  (`organization_holidays`, `platform_subscriptions`, and others); no production
  database was targeted.
- No production data was queried or changed. No commit or deployment was made.

## 2026-12-10 — Intermediary POS allocation debit recheck

- Rechecked the mobile and backend allocation stock path after a completed POS sale.
- The mobile allocation-path check previously treated intermediary-card create/edit
  permissions as a reason to sell from the unassigned pool, so a cashier could sell
  allocated products without the mobile stock view following the allocation debit.
- Aligned the mobile `sellsFromOwnAllocation` check so intermediary-card permissions
  and the dedicated My Intermediary Sales view keep the user in the own-allocation
  path; only organization admins, super admins, and users without personal allocation
  scope continue to use the unassigned pool.
- Aligned the backend `sellsFromUnassignedPool` check so a user with
  `intermediary_stock.my_intermediary_sales_card.view` sells from their allocation
  even if they also have `inventory.manage`. Sale ledger posting still debits the
  cashier's allocation through `sale_debit` and physical `current_stock` through the
  existing ledger balance.
- Strengthened allocation regression coverage for the card-only and
  inventory-management-plus-my-sales-permission combinations.
- No production data was queried or changed.

## 2026-12-10 — Android 13 Nokia C22 launch compatibility

- Investigated the Centrix mobile Android release package for low-memory/Android 13
  launch failures. The release APK contained both ARM and emulator/native libraries
  and was approximately 87 MB; ARM ABI split builds now produce a 31 MB arm64-v8a
  package and a 28 MB armeabi-v7a package, with no universal requirement on the phone.
- Hardened startup against malformed cached theme/custom-theme preference data,
  while preserving the local fallback and organization-theme behavior.
- Disabled Android backup/restore of app data and enabled Android 13's back-invoked
  callback compatibility flag to reduce cross-device or restored-state startup issues.
- The exact physical restart cause could not be confirmed without an Android logcat
  process/tombstone and device event log. A device reboot is distinct from an app
  process crash and may require OEM/thermal/battery capture.
- Validated malformed-theme startup recovery with a focused Flutter test, Dart analysis,
  and the release APK build. No production data or production devices were changed.

## 2026-12-09 — Stock reconciliation workflow

- Investigated customer returns, cancellation, expiry, stock-take reconciliation,
  and receiving. The shared inventory ledger updates `current_stock`; return and
  supplier-return movements are posted on approval, cancellation/expiry reverse
  sale ledger deductions and release reservations, and receiving posts a purchase
  movement.
- Existing focused tests passed for manual receiving (including independent size
  SKU balances), stock receipts, expiry reservation release, supplier returns,
  and stock-take completion. The first combined run was invalidated by concurrent
  tests migrating the shared `pos_erp_test` database. A customer-return test then
  passed when run alone; it now also asserts the live balance changes on approval
  and is reversed on rejection.
- Added stock-on-hand regression coverage for cancellation and expiry of
  stock-balanced orders. These exercise the workflow/service path and assert both
  the restored current balance and compensating ledger movement.
- Sequential isolated verification passed: customer return approval/rejection
  (17 assertions), order cancellation restoration (4), expiry restoration (4),
  stock-take reconciliation (5), size-SKU receipt (14), stock receipt (4), and
  supplier-return deduction (5). Frontend production build and targeted ESLint
  also passed.

## 2026-12-10 — Legacy return endpoint stock posting

- Found that `POST /api/v1/returns` used the generic resource controller and
  created a `ReturnRecord` without posting an inventory-ledger movement. The
  dedicated inventory-return and approved customer-return workflows already use
  the shared ledger.
- The legacy endpoint now posts a positive `RETURN` movement in the same
  transaction as the record creation, using the requested shop/store location
  (shop by default). Ledger failure rolls back the return record; the existing
  response shape and route permissions remain unchanged.
- Added a regression test asserting a return of 2 raises shop stock from 10 to
  12 and writes the corresponding ledger entry. The new test passed (3
  assertions), and the existing customer-return approval/restock test passed
  (17 assertions). PHP lint and `git diff --check` passed. PHPUnit emitted
  existing suite-registration warnings and returned exit code 1 despite each
  targeted test reporting PASS.
- No commit or push was made.

## 2026-12-10 — Restore intermediary held stock on customer returns

- Customer-return approval now restores the original seller's allocation as well
  as physical shop/store stock when the approved return is linked to a sale.
  This updates live intermediary `held_quantity` and `held_stock_value`; the
  existing `sale_reversal` movement also keeps historical held-stock statements
  in sync. Rejecting an approved return consumes that allocation again.
- Added the originating `sale_id` to customer-return ledger movements and scoped
  their sale lookup to the organization. Return allocation restoration is limited
  to the net quantity originally debited for that sale, and serialized returns
  continue to use their existing unit-level allocation handling without a
  duplicate quantity adjustment.
- Regression test covers intermediary POS sale (allocation 10→8), approved
  return (allocation 8→9 and held value increase), and return reversal (back to
  allocation 8 and prior held value). Targeted sale/return tests passed (28
  assertions); PHP lint and `git diff --check` passed. PHPUnit still reports
  pre-existing suite-registration warnings and exits nonzero despite passing
  the selected tests.
- No commit or push was made.
- Found a frontend approval-state bug: stock-take completion can return HTTP 202
  with `pending_approval`, but the screen previously navigated away as if stock
  had been reconciled. The UI now labels approval requests, reports that balances
  remain unchanged until approval, and avoids treating the request as completion.
  Creating a customer return likewise now explains that stock updates only after
  approval.
- The broad test run also reported unrelated existing assertions about customer
  balance/cancellation policy and stock-take fixture/schema assumptions; these
  do not indicate ledger-balance failures and were not changed here.
- No production data was queried or changed. No commit or deployment was made.

## 2026-12-15 — Cross-module speed-gap review

### Scope and limits

- Read-only source review across the Flutter app's shared API/catalogue paths,
  POS, stock list, and branch-aware inventory, plus backend API telemetry,
  checkout, stock-take, report, and picker paths.
- No production or local business data was queried, and no files outside this
  work log were changed. Both worktrees had unrelated uncommitted changes; they
  were preserved.
- This establishes code-path scaling risks, not current live latency by module.
- Read-only aggregate inspection of the configured local `centrix_erp`
  telemetry found no API-route or DB-query minute rows; local flush logs also
  reported zero API/query keys. The reason is unknown (possibly no API traffic
  on this instance), so route-level ranking and current checkout latency could
  not be established.
- Its 24-hour infrastructure sample contained 629 rows: disk usage ranged
  91.5–97.4% (average 93.6%; 194 samples at or above 95%); OS load average
  peaked at 29.95 (18 samples >= 8, 4 >= 16). MySQL connected threads peaked
  at 6, queue backlog at 2, and failed jobs at 0. `disk_used_percent` measures
  the filesystem containing Laravel `storage_path()`; `load_1` is OS load,
  not CPU percentage, and cannot be classified without host CPU count. These
  local samples are a capacity warning, not proof of production impact.

### Confirmed code-path risks

1. **Stock-take completion has line-count-proportional database work.**
   `StockTakeOperationsController::completeStockTakeSession` queries the
   product for each line (around lines 669–675); each non-zero variance then
   queries that product again for its cost (around lines 737–744), in addition
   to stock locks, balance reads, and ledger writes. The prior stock-flow audit
   observed stock-take sessions with 514 lines per location, so this is a
   concrete scaling risk for large counts. Optimize only with batched,
   organization-scoped product/cost reads and preserve per-product locks and
   ledger order; measure query count and transaction duration before/after.

2. **Bulk product hydration uses serial HTTP chunks.**
   `CatalogApi::fetchProductsByCodes` awaits each request in a loop of 200
   product codes (around lines 264–290). Long orders or histories therefore
   add one sequential round trip for every 200 distinct codes. Consider bounded
   parallel chunks or a suitable bulk endpoint after measuring common and
   worst-case order sizes.

3. **All-branches stock view fans out without a concurrency bound.**
   `ProductsStockScreen::_loadAllBranches` issues one product-page request for
   every selected branch in `Future.wait` (around lines 677–688), then merges
   each branch's results locally. This is reasonable for a few branches but
   increases simultaneous API load and response memory with branch count.
   Measure with the largest-branch organizations before choosing a capped
   concurrency or aggregate API.

4. **Query telemetry sampling does not skip fingerprint work.**
   DB listening is enabled by default and the default query sample rate is 15%
   (`config/platform_speed.php`). `PlatformSpeedQueryTracker::handle` normalizes
   and hashes every query before `PlatformSpeedMetricsRecorder::recordQuery`
   applies sampling. This is a potential CPU cost on query-heavy requests;
   profile it before changing instrumentation.

### Existing unresolved measurement

- The earlier performance pass recorded checkout latency around 5.6 seconds on
  average with about 2.2 seconds of median transaction time not attributed by
  the then-current sub-timers. Checkout now logs `lock_ms`, `setup_ms`, and
  transaction phase timings, but no newer deployment samples were inspected.
  Do not assume the historical gap is still present or optimize by inference.

### Next validation

- Use the authorized read-only `platform_speed_api_minutes` and
  `platform_speed_query_minutes` telemetry to rank route p95, errors, and
  expensive query fingerprints across modules; review recent `Slow checkout`
  logs to establish whether checkout remains an outlier. First resolve why the
  configured instance is flushing zero API/query keys, or collect the same
  aggregates from the serving environment.
- Reproduce the three code-path risks with representative product counts,
  branch counts, and stock-take line counts; compare total elapsed time,
  request/query count, and response bytes.
- No code fix, production query, deployment, commit, or push was performed.

## 2026-12-15 — Speed-gap implementation follow-up

### Changes

- Stock-take completion now loads organization-scoped product metadata and
  valuation costs in chunks of at most 1,000 product codes, and reuses the
  loaded `track_imei` value in the shared ledger helper. The journal service
  likewise batches product/UOM reads for variance lines only. Per-product stock
  locks, transaction boundaries, and ledger ordering remain unchanged.
- Added a regression assertion for product SELECT count during completion. The
  initial run observed four product reads; after caching tracking metadata from
  the batch, the focused store stock-take test passed with the two-query cap.
- Bulk product-code hydration and all-branches stock-page loading now execute
  ordered batches with at most four requests in flight. Request failures still
  propagate to existing callers.
- Query sampling is now selected once per request, before SQL fingerprint
  normalization/hashing; sampled requests retain fingerprint aggregation and
  N+1 detection.

### Verification

- `StockTakeBalanceTest::test_store_stock_take_saves_and_applies_multiple_product_counts`:
  passed (10 assertions).
- `PlatformSpeedQuerySamplingTest`: passed (3 tests, 7 assertions).
- Flutter analyzer: no issues in the changed catalog, stock page, concurrency
  helper, and related tests.
- Flutter concurrency tests: passed (2 tests); product catalog tests: passed
  (16 tests).
- PHP syntax checks passed for all changed backend PHP files, and `git diff
  --check` passed in both repositories.
- No production data was queried or changed. No deployment, commit, or push was
  made.

### Remaining measurement limits

- No serving-environment route/query telemetry was available to validate
  latency changes by module. The local storage-capacity warning and previously
  observed checkout timing gap remain operational measurement items; this
  implementation does not claim to resolve either.
*** End of File
