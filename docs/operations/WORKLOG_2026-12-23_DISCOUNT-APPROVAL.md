# Work Log: Org discount-for-approvals enablement

Date: 2026-12-23

Cross-reference: `WORKLOG_2026-12-23_CASUAL-PAY.md` is a separate casual-pay
effort. This log covers discount approval enablement, permissions, notifications,
and Approvals pending badges.

## Scope

Give each organization a clear **Enable discount for approvals** control.
When it is on:

- Staff without `sales.discounts.give` can still create orders, but discounts
  go to managers for approve or reject.
- Discount give / approve permissions appear in role editors.
- Managers receive in-app approval notifications.
- Approvals / Pending approval show a counter while requests are pending.

Existing per-channel flags (`discount_approval_enabled_mobile`,
`discount_approval_enabled_backoffice`) stay. Turning the org enable control
on sets both channels. Turning it off clears both. Channel toggles remain
available after enablement so an org can still run mobile-only or
backoffice-only.

## What already existed

- Checkout and cart discount requests already create `action_requests`.
- Managers with `admin.discount_approvals.approve` or legacy
  `sales.orders.approve` can approve or reject.
- `GET /notifications/unread-count` already returns `pending_approvals_count`.
- Sales settings already had buried channel toggles. Defaults remain off.

## Changes this session

- Backend: discount approval requests always create in-app notifications for
  approvers, even if the org turned off the general approval-request bell.
- Web: org enable control on Organization settings → Sales and Manager
  approvals. Discount permissions are hidden in Admin → Roles / Users until
  the org setting is on. Assigned permissions are preserved on save because
  role editors persist the full assigned-id set.
- Web badges: notification bell uses `max(unread, pending_approvals_count)`;
  Pending approval sidebar item and Pending approvals tab show the pending
  count.
- Mobile: Approvals tile appears when the platform Approvals toggle is on
  **or** the org has discount approvals enabled. The tile shows the pending
  count. Role / user permission editors hide discount give / approve until
  the org setting is on.

## Compatibility

- API response shapes are unchanged. `pending_approvals_count` keeps its
  meaning.
- Discount approval stays off until an org enables it.
- Existing channel-only orgs keep their stored channel flags unless an admin
  flips the new master control.
- No schema change.

## Verification

- Backend: `php artisan test --filter=DiscountApprovalCheckoutTest` —
  17 passed (186 assertions), including
  `test_discount_request_notifies_approver_and_increments_pending_count`.
  The runner exited 1 because PHPUnit printed existing suite-overlap
  warnings; the DiscountApprovalCheckoutTest cases themselves all passed.
- Web: `npx vitest run src/lib/permission-matrix-filters.test.js src/lib/sales-settings.test.js`
  — 56 passed.
- Mobile: `dart analyze` on the changed screens/prefs passed.
  `flutter test --no-pub test/industry_role_permissions_test.dart`,
  `test/mobile_ui_prefs_test.dart`, and `test/approvals_screen_test.dart`
  passed.

Nothing was committed or pushed. Oracle validation is still required
before any later commit.
