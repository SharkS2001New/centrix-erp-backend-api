# Centrix ERP backend performance review

**28 November 2026 · Backend snapshot `ea672dad` · Production MySQL 8.4.13**

**Hard constraint for this review: no breaking changes.** Every recommendation below is additive — new indexes, query rewrites that return identical rows, or deferrable work. Any change that would alter an API response shape, a method contract, or the schema destructively is out of scope and must be approved separately. See [AGENTS.md](../../AGENTS.md).

**Start with the exact order-number search and the end-of-day till query.** One POS order-summary query ran a full table scan on `sales` for every lookup — 481 logged calls examining 25.0 million rows in the four-day window, about 52,000 rows per call. The end-of-day till query was next at 43.3 seconds across 278 calls, its expense and debtor sub-aggregates still scanning table-wide before the branch/date filter and the outer query still wrapping the session date in `DATE()`. Both are repeats of findings raised on 26 November that have not yet shipped. The audit-insert lock contention (Finding 2 of the prior review) also remains the single largest time sink and is confirmed again here. The per-line retail-package lookups fixed in `ea672dad` are visible in this window from before the deploy and should fall on the next sample.

## Scope and evidence

All production access was read-only over SSH to the database host (`centrix-erp-db001`, reached by ProxyJump through the app server) using the local MySQL socket. No writes, no configuration changes, no application load tests. The review used `performance_schema` digests, global status and variables, index metadata, ordinary optimizer `EXPLAIN`, and the slow-query logs.

The slow-log sample combined the live `/var/log/mysql/slow.log` with four rotated files, covering **2026-11-24 23:00:19 through 2026-11-28 06:52:17 UTC** — 39,502 logged query events across roughly 234,600 lines. Figures group matching statements after removing literal values. Counts describe **logged executions**: the slow-log threshold is 0.5 s with unindexed-query logging on and minimum examined rows 0, so fast indexed calls can be absent and raw line counts mislead on priority. Elapsed and lock times are summed statement-seconds and can overlap across connections. The deployed application revision, HTTP traces, worker profiles, and per-request connection setup at the client were outside this sample.

The codebase scan followed each hot digest back to its caller, query builder, and the indexes it can use. Table row counts below are `information_schema` estimates on the production copy at sampling time.

| Query family (4-day slow-log window) | Logged calls | Total elapsed | Rows examined | Why it matters |
|---|---:|---:|---:|---|
| Audit inserts | 103 | 124.77 s | 0 | 95.48 s recorded as lock time, worst insert 8.26 s |
| POS order-summary count (`filtered_total`) | 481 | 58.16 s | 25,003,231 | ~51,982 rows per call, full table scan on `sales` |
| End-of-day till session maths | 278 | 43.28 s | 52,180 | child aggregates scan table-wide before the outer filter |
| Single retail-package lookup (per sale line) | 4,113 | 17.10 s | 1,896,453 | ~461 rows per call; addressed in `ea672dad`, confirm next sample |
| Stock reservation inserts | 13 | 17.62 s | 0 | 17.07 s recorded as lock time, worst 5.11 s |
| Platform mailbox counts by kind | 6,616 | 14.13 s | 1,904,584 | 12 scans per summary over a 289-row table |
| `kra_responses` retry/status + JSON scan | 18 | 12.62 s | 353,124 | ~19,618 rows per call via `idx_status` then JSON filter |
| Retail-package batch lookup (`IN`) | 1,085 | 4.99 s | 500,185 | ~461 rows per call; same table as the per-line lookup |
| Journal IDs by reference (sale cleanup) | 77 | 1.64 s | 4,294,750 | ~55,776 rows per call via index skip scan |
| Attendance device poll (`provider`, `is_active`) | 6,197 | 7.58 s | 6,197 | 1-row table; cost is call frequency, not scanning |

Across the window the audit insert, the POS summary, and the till query alone account for roughly 226 seconds of logged time. The single- and batch retail-package lookups together examined 2.4 million rows; those are the path fixed in `ea672dad` and are expected to roughly halve.

## Production MySQL configuration and capacity

| Area | Observed on 28 November | Interpretation |
|---|---|---|
| Host and connections | 4 logical CPUs, 7,941 MiB RAM, 5,422 MiB free at sampling. 2 connected threads, 2 running, peak 40 of 151 connections over 15.0 days of uptime. | The sample supports fixing slow statements and the lock holder first. There is no evidence for a higher connection ceiling. |
| Buffer pool and redo | 4 GiB pool, 4 instances, 2 GiB redo capacity, I/O capacity 2,000 / max 4,000, `O_DIRECT`. 25,858 physical pool reads against 5.25 billion read requests — **99.9995% buffer-pool hit**, zero free-list waits, zero redo waits. | Data is served from memory. Scanning ~52,000 cached rows per order lookup still burns CPU. There is no I/O pressure to justify changing I/O settings. |
| Temporary tables | `tmp_table_size` and `max_heap_table_size` 64 MiB, `temptable_max_ram` 1 GiB. 351,105 internal temp tables, **zero on disk**. | No support for raising these limits. The grouped report aggregates stay in memory. |
| Commit and lock waits | `innodb_flush_log_at_trx_commit=1`, `sync_binlog=1`. 102,851 commits averaged ~20 ms in the digest. Global counters: 3,923 row-lock waits, ~952 s total wait, avg 242 ms. A later instantaneous `data_lock_waits` snapshot had zero active edges. | Preserve durability. The audit/stock insert lock time must be attributed to the blocking transaction during a live stall; the snapshot cannot identify a historical blocker. |
| Adaptive hash / old-blocks | `innodb_adaptive_hash_index=OFF`, `innodb_old_blocks_time=1000`, `innodb_flush_neighbors=0`. | Consistent with SSD-backed, scan-heavy workloads. Leave as set; revisit only with a measured regression. |
| Logging | Slow log ON, FILE at `/var/log/mysql/slow.log`, 0.5 s threshold, unindexed-query logging ON, min examined rows 0. Performance Schema ON. | Use this effective path/threshold when repeating the audit. The backend runbook still illustrates a 1 s threshold and a different path. [Slow-log runbook](MYSQL_SLOW_QUERY_LOG.md) |
| Connection setup | ~2.56 million connections since startup; schema selection and session initialization each appeared ~2.56 million times averaging ~0.56 and ~0.54 ms. | Attribute connection creation to web traffic, workers, and probes before considering pooling. Measure connections per request at the client. |

## Findings tied to production queries

### 1. Give the exact POS order-number search a usable index (repeat, still a full scan)

The sales list summary accepts a numeric search on either `order_num` or `pos_order_num` and applies `WHERE organization_id = ? AND branch_id = ? AND legacy_materialized = 0 AND order_source = 'pos' AND channel = 'pos' AND (order_num = ? OR pos_order_num = ?)`. On the production copy, `EXPLAIN` on this shape returns `type: ALL`, `key: NULL`, 51,741 estimated rows, `filtered: 0.05` — a **full table scan** of `sales` (≈53,269 rows) despite 14 candidate indexes. The `OR` across two columns defeats every single-column and composite index. The order-only predicate resolves against the tenant/order unique key; `pos_order_num` alone has no dedicated index and falls back to scanning `uq_org_order_num` (≈25,870 rows). This is the 26 November Finding 1, unshipped. [Summary builder](../../app/Http/Controllers/Api/V1/SaleController.php#L548) · [Numeric OR predicate](../../app/Http/Controllers/Api/V1/SaleController.php#L947) · [Shared search predicate](../../app/Support/SqlLikeSearch.php#L430)

Non-breaking fix: add a secondary index `(organization_id, pos_order_num)` so the POS branch of the `OR` has a selective path, and benchmark on a representative copy. If the optimizer still refuses an index merge on the `OR`, rewrite the lookup to fetch candidate sale IDs through the two individual indexes (tenant/order unique key and the new POS index) and `UNION`/deduplicate before the existing summary, filters, and pagination — same result rows, same response shape. Keep the scope-specific unique constraint. Validate a missing number, a sale matching both fields, reused POS numbers across sessions, and restricted branch access; compare rows examined for both the summary and the page.

### 2. Shorten the transactions that delay audit and stock inserts (repeat, largest time sink)

Audit inserts remain the single largest logged family: 103 calls, 124.77 s, with **95.48 s (77%) in lock acquisition** and a worst insert of 8.26 s. Stock reservation inserts show the same shape (13 calls, 17.62 s, 17.07 s lock). `audit_logs` is ≈71,500 rows (70 MiB data, 13 MiB index) and its rows carry foreign keys to users, branches, and organizations; a wait on a referenced row is one plausible explanation, but the historical logs identify only the waiting statement, not the blocker. Audit persistence runs after commit. [Audit persistence after commit](../../app/Services/Audit/AuditLogger.php#L150)

Non-breaking approach (diagnosis first, no schema change yet): during a recurrence, correlate `performance_schema.data_lock_waits` with `data_locks`, transaction age, and request/job timing to capture the blocking object, index, duration, and query shape. Inspect named-lock holders via `metadata_locks`. Then shorten the identified holder's critical section and check lock ordering across retries. Preserve post-commit audit semantics and stock-reservation atomicity. Do not raise `innodb_lock_wait_timeout` — that would lengthen the observed stalls.

### 3. Restrict the end-of-day till aggregates to the sessions shown (repeat, unshipped)

The daily till query took 43.28 s across 278 calls. Its sales sub-aggregate already applies tenant scope and the effective-date filter, but the **expense and paid-debtor sub-aggregates still `GROUP BY float_session_id` across the whole table** before the outer join to the visible sessions, and the outer session selection wraps the column in `whereDate('tfs.session_date', $date)`. `EXPLAIN` confirms both costs: `DATE(session_date)` forces `type: ALL` on `till_float_sessions` (228 rows), whereas the bare `session_date = ?` predicate uses an index intersect down to 1 row; the expense sub-aggregate scans the full `float_session_id` index (≈1,016 rows) with no session scoping pushed down. This is the 26 November Finding 3. [End-of-day session selection](../../app/Http/Controllers/Api/V1/Operations/ReportController.php#L1806) · [Expense sub-aggregate](../../app/Http/Controllers/Api/V1/Operations/ReportController.php#L1869) · [Paid-debtor sub-aggregate](../../app/Http/Controllers/Api/V1/Operations/ReportController.php#L1877)

Non-breaking fix: build the visible session-ID set once, constrain each child aggregate by those session IDs before grouping, and compare the single day with equality (`session_date = ?`, computed from the request date) instead of `DATE(session_date) = ?` so `idx_session_date` applies. Retain the existing independent sales-date and payment-attribution rules; the UI intentionally shows all sessions' maths even when one session is selected for the header totals, so keep returning the same rows. Validate daily vs monthly, multiple branches, debtor-only cashiers, cross-session collections, and branch-only expenses; measure rows and time per child aggregate on a busy and a quiet day. [Branch-scope regression coverage](../../tests/Feature/EodReportBranchScopeTest.php)

### 4. Calculate platform mailbox statistics in one grouped query (repeat)

Platform mail statistics compute all-time, seven-day, and thirty-day counts for four message kinds. Each summary call issues 12 `COUNT(*)` statements over the same `folder = 'sent' AND direction = 'outbound' AND meta->kind = ?` base; settings, stats, and mailbox responses all call it. The family logged 6,616 calls examining 1.9 million rows. The table is tiny (289 rows) and the `folder`/`direction` filter combined with a JSON `meta->kind` predicate has no covering index, so each count is a full scan (`type: ALL`). [Per-kind counts](../../app/Services/Platform/PlatformMailStats.php#L51) · [Summary assembly](../../app/Services/Platform/PlatformMailStats.php#L30) · [Controller callers](../../app/Http/Controllers/Api/V1/PlatformMailController.php#L225)

Non-breaking fix: group by kind and use conditional sums over one pair of cutoffs — one round trip per summary instead of 12 — filling absent kinds with zero and preserving the derived combined totals so the response is identical. The table is small enough that the gain is round-trip count, not scan size; defer any JSON/functional index until a larger table justifies it. Verify all-time counts for a null `sent_at`, both window boundaries, and every kind present or absent.

### 5. Use the organization-leading journal reference index during sale cleanup (repeat)

Hard-deleting a terminal sale looks up journal IDs by `reference_type = 'sale' AND reference_id = ?` inside the deletion transaction. The production composite `idx_journal_entries_reference` is `(organization_id, reference_type, reference_id, status)` — it leads with `organization_id`, which the lookup omits, so `EXPLAIN` shows an **index skip scan** (`Using index for skip scan`, ~5,084-row estimate) rather than a range seek. In the window the two-column lookup logged 77 calls examining 4.29 million rows, ~55,776 per call. This is the 26 November Finding 5. [Cleanup lookup](../../app/Services/Sales/SaleHardDeleteService.php#L130) · [Second lookup](../../app/Services/Sales/SaleHardDeleteService.php#L153) · [Reference index](../../database/migrations/2026_11_24_120000_add_journal_entries_reference_index.php#L16)

Non-breaking fix: pass the sale's `organization_id` into the helper and add it to the `WHERE` so the existing index's leading column is used, after confirming historical journal ownership and keeping handling of legacy unassigned entries explicit. This changes only an internal service method (add a parameter or read it from the sale already in scope) and returns the same linked-ID set. Compare the complete set of linked IDs on a copy before exercising deletion; measure rows examined and transaction duration on a large tenant. Low total elapsed time places this below Findings 1–3.

### 6. Confirm the per-line retail-package lookups dropped (shipped in `ea672dad`)

Two retail-package families appear this window: the single-row lookup `WHERE product_code IN (?)` per presented sale line (4,113 calls, 1.9 million rows) and the batch `IN` form (1,085 calls, 500,185 rows). `retail_package_settings` is 461 rows on `uq_product_code`, so each lookup is cheap individually but was issued twice per line before the fix. Commit `ea672dad` computes the display entry quantity once per line and shares it across the unit-price and discount derivations, halving these calls. This sample predates that deploy. [Shared entry quantity](../../app/Services/Sales/SaleOrderPresentationService.php#L98) · [Conversion lookup](../../app/Services/Sales/SaleLineQuantityDisplayService.php#L19)

Action: no further change. Re-run the digest after the deploy is live and confirm the single-row family's call count roughly halves and its rows-examined total falls proportionally. If it does not, the remaining caller is outside `presentSaleItem` and needs its own trace.

## Findings from the application code

These show avoidable repeated work. Production frequency is known from the slow log; end-to-end latency and feature settings still need per-route measurement.

| Priority and path | Cost and proposed non-breaking improvement | How to verify |
|---|---|---|
| **Medium · `kra_responses` retry selection** | The two-minute retry already filters on `status`, `document_type`, and `soft_failed` in SQL (the 26 Nov 4× over-fetch is gone) and seeks the latest row per sale via a correlated `MAX(id)`. The JSON status/retry scan still logged 18 calls over 353k rows: `EXPLAIN` uses `idx_status` (`type: ref`, ~10,349 rows) then filters the JSON in the engine. Keep the SQL filters; if volume grows, add a queryable `next_attempt_at`/eligibility column alongside the response write (additive migration) and seek on it. [Retry selection](../../app/Services/Kra/KraInvoiceUploadRetryService.php#L17) | Compare rows examined and oldest-eligible age on overlapping runs; confirm no duplicate fiscal submissions. |
| **Low · Attendance device poll** | `attendance_clock_devices` is a 1-row table filtered by `(provider, is_active)`; the only index is `(organization_id, device_no)`, so the poll is a 1-row full scan. It logged 6,197 calls — the cost is **cadence, not scanning**. No index is warranted at one row. If the poll is hotter than the work it gates, move the schedule/readiness check ahead of the per-tick query. [Provider filter](../../app/Services/Attendance/Hikvision/HikvisionAttendanceSyncService.php#L131) · [Missed-punch poll](../../app/Services/Attendance/AttendanceMissedPunchesService.php#L374) · [Schedule](../../routes/console.php#L149) | Count SQL calls on an idle tick vs a due tick; confirm device readiness still detected. |
| **Low · `permissions` full read** | `select * from permissions` logged 1,953 calls returning 1.02 million rows (~523 per call) — the full catalog hydrated per request on broad routes. This is already request-scoped in the container (`AppServiceProvider` binds `PermissionCatalog` as `scoped`), so it is one read per request by design; the slow-log volume reflects request count, not N+1. Leave as is unless a single request is shown to hydrate it more than once. [Catalog load](../../app/Services/Auth/PermissionCatalog.php#L100) | Count `permissions` reads within one traced request; expect exactly one on an admin/matrix route. |
| **Informational · Laravel schema introspection** | `information_schema.columns/tables/triggers` digests logged thousands of calls (≈220k rows total) from framework schema introspection. This is dev/boot-time reflection, not app query load; it disappears with `config:cache`/`event:cache` already run in the container entrypoint. No action beyond confirming caches are warm in production. | Confirm `php artisan config:cache` ran on the deployed image; introspection digests should be near-zero in a cached run. |

## Verification order

1. **POS order lookup and audit-lock attribution.** Add and benchmark the `(organization_id, pos_order_num)` index on a copy; capture rows examined per search before and after. Separately, catch the audit/stock insert blocker live via `data_lock_waits`/`data_locks` — reducing one query family will not account for a multi-second lock wait.
2. **End-of-day till query.** Push session scoping into the expense and debtor child aggregates and switch the outer filter to `session_date = ?`. Compare daily and monthly results across branches on a copy; the result rows must be identical.
3. **Low-risk cleanups.** Journal-reference organization scoping, one-query mail stats, and confirming the shipped per-line package fix. Each returns identical data and can be validated on a copy before deploy.

Every item above is additive or a result-preserving rewrite; none changes an API response shape, a public method contract, or the schema destructively, per the hard rule in [AGENTS.md](../../AGENTS.md). The only artifact produced by this review is this report (plus the new root `AGENTS.md`). No production data or configuration was modified.
