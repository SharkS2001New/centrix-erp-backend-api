# Work Log: Casual company loans

Date: 2026-12-23

Cross-reference: `docs/operations/WORKLOG_2026-12-23_CASUAL-PAY.md`.

## Scope

Casuals can take a company loan and repay it from later wage payouts.

- A loan records principal, installment per casual payment, optional interest
  (monthly or yearly), and the expected total payable by the end of repayment.
- Interest is quoted as simple interest. The estimate assumes two casual
  payouts a week and iterates until the payment count stabilizes.
- New installment loans open with balance equal to the expected total.
  Legacy loans issued without an installment keep balance equal to principal
  and are not auto-deducted.
- Casual payout `amount` stays the gross wages settled, so unpaid-wage FIFO
  stays the same. Cash/expense is net of the loan deduction.
- Default deduction is the installment, capped by wages and remaining balance.
  The cashier can enter a larger deduction up to wages and balance, or waive
  the deduction for that payment period.
- Rejecting a pending payout restores the deducted loan balance.
- Web Casuals and Casual payments, plus the mobile casual screens, can give a
  loan, show the expected total, and choose waive or a custom deduction.

## Compatibility

- Existing loan issue without `installment_amount` still works.
- Payout request fields `waive_loan_deduction`, `loan_deduction_amount`, and
  `laborer_loan_deductions` are optional. Omitting them uses the installment
  when an installment loan is open.
- Weekly `week_start` payout APIs stay in place. Payment-list rows add
  `loan_balance`, `loan_installment`, and `loan_expected_total`.
- Migrations `2026_12_29_000001_create_service_laborer_loans.php`,
  `2026_12_30_000001_add_casual_loan_installments_and_interest.php`, and
  `2026_12_30_000002_add_casual_loan_expense_links.php` are additive and
  reversible.
- Giving a loan still posts an expense for the cash advanced (principal).
  The amount recovered from later wages is the expected total when interest
  is enabled.

## Verification

- PHP syntax checks passed on the loan service, statement service, account
  and payment controllers, expense rejection handler, loan migrations, and
  `CasualLoanAndStatementTest`.
- `php artisan test --filter=CasualLoanAndStatementTest` from
  `/tmp/centrix-casual-loans` passed: 2 tests, 59 assertions.
  Quote coverage: 5000 at 500 per payment expects 5000 over 10 payments;
  10% monthly expects 6000 over 12 payments; 12% yearly expects 5100 over
  11 payments. Payout coverage: default 500 deduction on 1200 wages posts a
  700 expense; waive leaves the 5500 balance; custom 1500 deduction posts a
  500 expense and leaves 4000.
- `CasualLevelsAndPayoutPeriodTest` passed: 1 test, 22 assertions.
- `ServiceLaborerPaymentsTest` passed 9 tests. The remaining failure is
  `test_org_admin_can_use_one_shared_payment_method_for_all_branches`: the
  test inserts two branch methods named `Shared M-Pesa tender`, and the
  existing unique index `uq_org_payment_method_name` rejects the second name
  in the same organization. That index predates the loan work.
- Web lint on `labourers.jsx` was clean. `dart analyze` on the changed
  mobile casual files reported only the pre-existing warnings in
  `erp_api.dart` around lines 3949–3971.
- Mobile widget tests were not rerun: `flutter test` failed to compile
  because the machine had no space left on device (`errno = 28`). The
  backend loan and casual payment suites above are the verification for
  this pass.

## 2026-12-24 — Casual statement layout

- Restyled the individual and period casual statements on mobile and web.
  Opening and closing balances are paired cards, activity is a dated ledger
  with wage/payment/loan labels and running unpaid/loan figures, and the
  period statement shows summary totals above the casual rows.
- Export CSV/PDF payloads are unchanged.
- `flutter test test/casual_statement_screen_test.dart` passed. Web lint on
  `labourers.jsx` was clean. The live web statement modal was not opened
  here because the local app redirected to login.

## Deploy

- Not committed or pushed.
- Apply the additive loan migrations before serving the new loan and
  deduction fields.
