# Work Log: Casual levels, service pay, and custom payout periods

Date: 2026-12-23

## Scope

Casual wage handling across this backend, `centrix-erp-frontend-web`, and
`centrixerpasmobileapp`.

- User-facing Labourers copy is Casuals. API paths and tables stay
  `service-laborers` / `service_laborers`.
- Casual registration collects name, phone, ID number, and level. Pro and
  Intern are seeded and extra levels can be added.
- Each service can store casual pay per level. Selling a service can assign
  more than one casual. Same-level casuals share that level’s rate; mixed
  levels use each level’s rate. The poster can override amounts when they
  still add up to the computed total. Quantity multiplies the rates.
- Completed checkout creates casual earnings when amounts exist. Cancelling a
  sale reverses unpaid sale earnings and blocks if those earnings were already
  paid out.
- Payouts accept optional `period_start` / `period_end`. Existing Monday
  `week_start` clients keep working. Payment method is chosen by the cashier.
- Casual payments can export Name, ID, Phone number, and Amount.

## Compatibility

- `phone`, `id_number`, and `level_id` stay optional on the API. The web and
  mobile registration screens require them.
- `service_laborer_id` remains the first selected casual.
- Services with no casual rates and no custom amounts keep the previous
  single-labourer checkout and do not create automatic earnings.
- Migration `2026_12_28_000001_add_casual_levels_and_payout_periods.php` is
  additive.

## Verification

- Mobile: `flutter test --no-pub test/service_laborer_payments_test.dart`,
  `test/service_laborer_branch_assignment_test.dart`,
  `test/service_laborers_screen_test.dart`, and the casual-module case in
  `test/home_theme_settings_test.dart` passed.
- Backend: `php artisan test --filter=CasualLevelsAndPayoutPeriodTest` ran
  22 assertions. PHPUnit exited with notices because iCloud returned
  `Resource deadlock avoided` while reading the result cache. A later rerun
  was blocked by the same deadlock on `composer.json`, `.env`, and
  `phpunit.xml`.
- `ServiceLaborerPaymentsTest` still needs a clean rerun after those files
  are readable again.

## Deploy

- Not committed or pushed.
- Apply the additive migration before serving the new checkout and payout
  fields.
