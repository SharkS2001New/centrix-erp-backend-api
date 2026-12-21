# Work log — POS stock cache branch scope

Date: 2026-12-21
Topic: Prevent stale branch stock from blocking retail/wholesale orders

## Finding

- The POS IndexedDB stock overlay used a single freshness timestamp for every
  organization and branch. A recent overlay for one branch could therefore
  suppress a needed refresh after Create Order selected another branch.
- The Create Order screen did not request its branch-aware overlay immediately
  when its active branch changed. The generic offline-support timer also ran
  without the selected order branch.
- The form's Refresh button reloaded prices/search but did not refresh stock.
- An empty stock report was treated like a failed request, leaving previous
  branch quantities in the catalog.
- No production database or inventory data was accessed or changed.

## Change

- Scope stock-overlay freshness by organization and resolved branch; serialize
  refreshes across differing scopes.
- Treat a successful empty stock map as zero stock for that branch, while
  retaining cached values when the report request itself fails.
- Start the branch-aware Create Order refresh on mount/branch change and leave
  its periodic refresh to the screen that knows the selected branch.
- Make the form's Refresh action update live stock for its active branch and
  report stock-fetch failures without overwriting cached quantities.

## Verification

- `npm test -- src/lib/pos-offline-catalog-stock.test.js src/lib/pos-offline-catalog-org-scope.test.js`
  passed: 6 tests, covering branch changes within the TTL, empty stock results,
  and failed requests preserving cached quantities.
- Targeted ESLint completed with 0 errors; it reported 32 React-hook dependency
  warnings in the large POS screen.
- `git diff --check` passed in both repositories.
- No production database or inventory data was accessed or changed.

## Related operational record

- Inventory and stock-flow history is in
  [WORKLOG_2026-12-12_STOCK-FLOW-AUDIT.md](./WORKLOG_2026-12-12_STOCK-FLOW-AUDIT.md).
