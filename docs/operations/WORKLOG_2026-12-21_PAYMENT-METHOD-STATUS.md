# Work Log: Payment Method and Order Status

Date: 2026-12-21

## Finding

- Order payment state is based on collected amounts, not the selected
  `payment_method_code`. `SalePaymentStatus::derive` returns unpaid when
  `amount_paid` is effectively zero, partial for an amount below the order
  total, and paid when the order total is covered.
- Checkout sends the method code separately from `pay_now`. The backend records
  payment rows when a positive tender is submitted and resolves to an
  organization payment method. A displayed method code alone does not establish
  that a payment was recorded.
- Both the mobile checkout request and web POS checkout request carry the
  payment amount separately from the method code. Order lists consume the
  backend payment status/amount; the method label is presentation data.
- The focused backend test
  `CustomerInvoiceFromCheckoutTest::test_custom_payment_method_marks_fully_paid_pos_checkout_as_paid`
  passed (1 test, 7 assertions), confirming that a full custom-method POS
  tender is marked paid in the normal checkout path.

## Remaining uncertainty

- The screenshots show order numbers and method labels but not the saved
  `amount_paid`, `status`, or payment rows. No production data was queried, so
  the exact record-level cause cannot be confirmed.
- If an affected order has zero/short `amount_paid`, the client or save-only
  path did not record the full tender. If it has a full amount but workflow
  status `unpaid`, the sale's status/settlement records are inconsistent and
  need record-specific investigation.
- Do not infer full payment from a non-credit method code alone; that can
  incorrectly mark unpaid save-only orders as paid.

## AS Mobile order badge follow-up

- In `centrixerpasmobileapp`, `SaleRecord.workflowStatusLabel` preferred the
  workflow `status_name` over `payment_status`. This could display `UNPAID`
  when the order's workflow label was Unpaid but its payment status was Paid.
- Updated the mobile label to prefer Paid/Partially Paid only when overriding
  an Unpaid workflow label. Pending and other workflow labels are unchanged.
- Added a regression test in `test/sale_record_status_test.dart`.
  `flutter test test/sale_record_status_test.dart` passed (6 tests).
- The user's `kanairobiz` order (#11 / SO011) was not queried directly. This
  fixes the client-side mismatch when the API reports `payment_status=paid`;
  whether the API reports that value for the exact order remains unverified.

## Web unpaid queue follow-up — 2026-12-21

- The web unpaid page requests `/sales` with `filter[payment_status]=unpaid`.
  The shared backend bucket filter treated every workflow `status=unpaid` row
  as payment-unpaid and excluded it from Paid, even when both `sales.amount_paid`
  and real `sale_payments` rows covered the order total.
- Updated payment bucket filtering and summaries to treat a consistent full
  recorded tender as Paid despite a stale Unpaid workflow stage. Rows with a
  phantom `amount_paid` and no matching full tender remain in the Unpaid bucket;
  workflow status itself is not changed.
- Added a regression test for a fully paid KopoKopo sale remaining in the
  workflow `unpaid` stage. It verifies removal from Unpaid, inclusion in Paid,
  and the All Orders summary. The existing phantom-tender test still passes.
- Verification: PHP syntax checks passed for all changed PHP files;
  `SaleOrderListDateFilterTest` targeted cases passed (2 tests, 12 assertions).
- `vendor/bin/pint --test` reported file-wide style fixers for the touched PHP
  files; no auto-fix was applied to avoid unrelated formatting churn.
- No production order was queried. If SO011 lacks a full `amount_paid` value or
  matching `sale_payments` rows, the payment-recording path still needs
  record-specific investigation.
