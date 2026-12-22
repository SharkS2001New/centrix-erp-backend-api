# Work Log: Composer Audit and Route Customer Visibility

Date: 2026-12-21

## Composer security advisory

- CI reported `PKSA-wwx1-dfzk-vwf1` / `GHSA-c9fr-hwjh-j52m` for
  `mtdowling/jmespath.php` versions below 2.9.4.
- The vulnerable package was transitive through
  `league/flysystem-aws-s3-v3` and `aws/aws-sdk-php`.
- Updated the locked package from 2.9.2 to 2.11.0. No root dependency
  constraint was changed.
- Verified with `composer show mtdowling/jmespath.php` and `composer audit`;
  audit reports no advisories.

## Follow-up 2026-12-22 — league/commonmark advisory

- CI reported `PKSA-pfdn-kcbw-n4m7` / `GHSA-3jp3-hwvj-8g9p` for
  `league/commonmark` `>=2.6.0,<2.11.1`. Locked version was 2.10.12,
  pulled in by `laravel/framework` (`^2.8.1`).
- Updated the locked package from 2.10.12 to 2.11.1. No root dependency
  constraint was changed.
- Verified with `composer show league/commonmark` and `composer audit`;
  audit reports no advisories. Smoke suite: 104 passed. Critical suite:
  177 passed (1068 assertions).
- Commit `ead264ab` (`chore: upgrade league/commonmark to v2.11.1`) is on
  `master`/`origin/master`. That commit also contains 245 generated
  `storage/app/public/orgs/DEMO/products/**/*.jpg` files that are not part
  of the advisory fix.

## Route-locked customer visibility

- Investigated the correct mobile client at
  `/Users/mac/Documents/projects/centrixerpmobileapp`, not
  `centrixerpasmobileapp`. The correct client was not changed. An attempted
  edit in the similarly named repository was reverted; pre-existing unrelated
  modifications there were left untouched.
- The mobile client sends its assigned route filter when there is one assigned
  route; the backend independently enforces the rep's assigned-route allowlist.
- For a route-locked rep, backend visibility requires `customer_type='route'`,
  the same organization, a branch permitted by the rep's scope (or a shared
  customer with `branch_id=NULL`), and an assigned `route_id`. Soft-deleted
  customers are excluded.
- Existing feature tests confirm same-route customers are visible and customers
  on another route or outside the rep's branch scope are not:
  `MobileSalesApiTest` route-lock and branch-lock cases passed (2 tests,
  15 assertions).
- The correct mobile customer list is paginated. Its first unfiltered page may
  use a three-minute cache; a search query bypasses that page cache. This can
  explain a brief stale list, but does not establish the cause for a specific
  customer.
- No production records were queried. To confirm the exact cause, compare the
  customer organization, branch, type, route, and deletion state with the rep's
  organization, branch, and assigned route IDs.
