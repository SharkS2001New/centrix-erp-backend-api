# Work log — Driving issue triage

Date: 2026-12-17
Topic: Reported driving-school errors, SMTP failures, and frontend runtime errors

## Findings

- Read-only `php artisan migrate:status --no-interaction` against the locally
  configured `centrix_erp` database shows the migrations for
  `driving_payments.branch_id`, `driving_lesson_credits`,
  `driving_exam_settings`, `driving_staff_attendance`, and staff-attendance
  clock fields as **Ran**. No migration or database write was performed.
- The frontend student form still referenced an undeclared `hasPermission`
  and checked the vehicle-create permission. The form now obtains
  `hasPermission` from the auth context and checks `driving.students.create`.
- Current source imports `usePathname`; the reported `reminderStudent`,
  `reminderReasons`, and `adminLinks` identifiers are absent. Current
  `practicalPassed` references are locally defined or read from a state object.
- The supplied SMTP errors are connection-level DNS/TCP timeouts. No SMTP
  credentials, production settings, or host network configuration were read or
  changed. Source changes cannot establish whether the deployed host can
  resolve and reach `smtp.gmail.com:587`.
- The “Unhandled promise rejection” entry contains no stack or source location,
  so it cannot be tied to a specific current code path from the supplied data.

## Verification

- Frontend `npx eslint src/components/driving/screens.jsx` passed with zero
  errors and three existing `<img>` optimization warnings.
- The configured local database reports all five driving-related migrations
  as applied. This does not establish migration state on any deployed database.
- No production database, SMTP endpoint, or infrastructure setting was changed.

## Follow-up

- An authorized operator should check DNS resolution and outbound TCP/587 from
  the deployed application host or pod, plus the mail provider/account status.
- If an unhandled promise rejection remains, capture its complete stack,
  request/action, and timestamp to identify the failing frontend call.
- Do not replay old schema errors as current until deployed migration status is
  checked; the local database is already migrated for the named driving tables.
- No commit or push was made.

## Follow-up 2026-12-23 — digest validation against local `centrix_erp`

Read-only checks. No migration, issue-status change, mail send, commit, or push.

- Local `centrix_erp` now has `driving_exam_settings` and
  `driving_staff_attendance`. `GET /api/v1/driving-school/exam-settings`,
  `/staff/attendance`, and `/settings` returned 200 for driving user 59.
  The November missing-table reports remain `open`.
- Current driving UI source defines `hasPermission` from auth context,
  imports `usePathname`, and uses `reminderTarget` / `reminderReasonLines`.
  The old identifiers `reminderStudent` and `reminderReasons` are absent.
  ESLint on `screens.jsx` reported 0 errors and 3 existing `<img>` warnings.
  Those pages were not opened in a browser.
- `Unhandled promise rejection` from 2026-11-21 still has no stack, so it
  cannot be confirmed fixed.
- Last recorded SMTP failure is 2026-12-19. This machine currently resolves
  `smtp.gmail.com` to `142.251.127.109`. No successful send after that failure
  was found, so outbound mail is not confirmed fixed.
- The same digest also listed 2026-12-22 schema errors. Local schema now has
  `retail_package_settings.organization_id`,
  `products.intermediary_wholesale_price`, and
  `product_attribute_definitions`. Replayed reads returned 200:
  `/api/v1/retail-package-settings` for user 5 returned 10 rows,
  `/api/v1/products` returned 200, and `/api/v1/product-attributes` returned
  200. `laravel.log` has no repeat of those schema errors after
  2026-12-22 17:49:51. The matching issue reports are still `open`.
