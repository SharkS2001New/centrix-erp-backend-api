# API modules & endpoints

Base URL: `/api/v1` — Bearer token (Sanctum) unless noted.

## Beauty & Wellness configuration

`GET /spa/profile` returns the tenant's configured beauty business type.
`PUT /spa/profile` accepts exactly one `business_types` value (`kinyozi`,
`salon`, `spa`, or `nails`); that selection applies to the whole tenant, not
individual branches.

## Reports (`/reports/*`)

**Catalog:** `GET /reports/` — lists all report keys grouped by category (sales, inventory, finance, operations).

Shared query params (where columns exist): `branch_id`, `from_date`, `to_date`, `date_column`, `per_page` (max 200), plus report-specific filters below.

### Sales

| GET | Report |
|-----|--------|
| `/reports/sales-by-product` | Product sales (`sale_date`, `product_code`, `channel`) |
| `/reports/sales-by-user` | Cashier / salesperson |
| `/reports/sales-by-customer` | Customer purchase & AR summary |
| `/reports/sales-by-channel` | By channel + payment status |
| `/reports/daily-sales` | Day totals by branch/channel |
| `/reports/mobile-route-sales` | Route / mobile loading |
| `/reports/sales-pipeline` | Open orders not completed (`status`, `payment_status`) |
| `/reports/vat-collected` | VAT by day |
| `/reports/category-sales` | Revenue by category / sub-category |
| `/reports/discount-summary` | Discounts given |
| `/reports/payment-collection` | Collections by payment method |
| `/reports/credit-outstanding` | Unpaid / partial credit sales |
| `/reports/eod-cashier` | End of day cashier |
| `/reports/returns` | Customer returns (table) |

### Inventory & purchasing

| GET | Report |
|-----|--------|
| `/reports/stock-on-hand` | Levels + reorder alerts |
| `/reports/low-stock` | Products at/below reorder point |
| `/reports/stock-movement` | Ledger transactions |
| `/reports/stock-chain` | Receipt → sale chain |
| `/reports/stock-valuation` | Qty × cost price |
| `/reports/stock-reservations` | Active cart reservations |
| `/reports/stock-receipts` | Purchase receipts |
| `/reports/stock-transfers` | Shop ↔ store transfers |
| `/reports/open-lpo` | LPO lines pending receive |
| `/reports/purchases-by-supplier` | LPO / supplier summary |
| `/reports/damages` | Damages & write-offs |
| `/reports/supplier-returns` | Returns to suppliers |
| `/reports/price-list` | Wholesale + retail tiers |

### Finance & AR

| GET | Report |
|-----|--------|
| `/reports/profit-loss` | P&L by day/branch |
| `/reports/ar-aging` | Debtor aging buckets |
| `/reports/top-debtors` | Customers with outstanding balance |
| `/reports/invoice-payments` | AR payment history |
| `/reports/expenses` | Expenses by group |
| `/reports/journal-register` | GL journal entries |
| `/reports/kra-receipts` | KRA fiscal receipt status |

### Operations

| GET | Report |
|-----|--------|
| `/reports/till-sessions` | Till float sessions |
| `/reports/payroll-summary` | Payroll runs |
| `/reports/audit-trail` | Audit log (`user_id`, `table_name`, `action`) |
| `/reports/customers/{num}/statement` | Customer statement |

## HR & Payroll (CRUD)

Requires `hr_payroll` module where gated.

| Resource | Path |
|----------|------|
| Departments | `/departments` |
| Positions | `/positions` |
| Employees | `/employees` |
| Payroll deduction types | `/payroll-deduction-types` |
| Employee deductions | `/employee-deductions` |
| Overtime | `/employee-overtime` |
| Cash advances | `/employee-cash-advances` |
| Attendance | `/employee-attendance` |
| Employee documents | `/employees/{id}/documents` (+ `GET …/documents/{id}/file`) |
| Employee bank accounts | `/employees/{id}/bank-accounts` |
| Emergency contacts | `/employees/{id}/emergency-contacts` |
| Next of kin | `/employees/{id}/next-of-kin` |
| Pay periods | `/pay-periods` |
| Payroll runs | `/payroll-runs` |
| Payroll lines | `/payroll-lines` |

| Operation | Path |
|-----------|------|
| Kenya statutory preview | `GET /payroll/calculate?gross_pay=&other_deductions=` |
| Process payroll run | `POST /payroll/runs/{runId}/process` (auto_calculate default) |
| Process all active staff | `POST /payroll/runs/{runId}/process-auto` |
| Employee payroll history | `GET /employees/{id}/payroll-lines` |

Kenya auto-calc (2026): PAYE bands, personal relief KES 2,400, NSSF Tier I/II (6% up to KES 108k), SHIF 2.75% (min KES 300), Housing Levy 1.5% employee + employer. Rates in `config/kenya_payroll.php`.

## Sales operations

See [`ARCHITECTURE.md`](ARCHITECTURE.md) for cart/checkout flows.

| Method | Path |
|--------|------|
| POST | `/sales/carts` |
| GET | `/sales/carts/{id}` |
| POST | `/sales/carts/{id}/lines` |
| DELETE | `/sales/carts/{id}/lines` |
| POST | `/sales/carts/{id}/checkout` |
| POST | `/sales/orders/{id}/transition` |
| POST | `/sales/{id}/payments` |

### Retail package quantity selection

The organization-scoped `enable_retail_package_quantity_selection` setting is
off by default and can be managed through `POST /retail-package-settings` or
the corresponding setting update endpoint. Product sales-helper responses expose
the flag and configured `retail_package.quantity_options` for enabled products.

To add or update a retail cart line using a package count, send `quantity` as
the count and `retail_quantity_unit` as `small`, `middle`, or `full`. The API
converts it to base units for pricing and stock reservations, while returning
the selected package label, display quantity, and measure level for receipts.
Requests that omit `retail_quantity_unit` retain the existing behavior: quantity
is interpreted as base units.

### Historical sales import

`POST /sales/import-batch` queues up to 5,000 invoice-header rows. It requires
`sales.manage`, Advanced Data Import, and the per-organization **Historical sales**
import page to be enabled. In Platform Admin, enable Advanced Data Import and
the **Historical sales** page under the organization's Sales behaviour settings.
That page is available as `sales_platform.advanced_data_import_pages.sales` and
defaults to off. Rows must identify an existing customer using its
Centrix `customer_num` and include `invoice_number`, `invoice_date` (`YYYY-MM-DD`),
and `invoice_total`. Provide either `amount_paid` or `balance_due` (or both if
they reconcile); optional fields are `due_date`, `total_vat`, `branch_id`, and
`notes`.

Imports create completed historical sales and debtor invoices. `items` is optional
for backward-compatible header-only imports. When supplied, it must be a non-empty
list of lines with an existing tenant-visible `product_code`, positive `quantity`,
and `amount` or `selling_price`. Optional line fields are `discount_given`,
`product_vat`, `uom`, and `on_wholesale_retail`. If `amount` is omitted, it is
calculated as quantity × selling price − discount; if `selling_price` is omitted,
it is derived from amount and discount. Line amounts must reconcile to
`invoice_total`. Item VAT defaults to zero and must reconcile to `total_vat` when
that header value is supplied; otherwise item VAT is summed to derive it.

Imported lines are recorded for invoice history but never change current stock.
Imported sales are marked as legacy, so they do not inflate current operational
sales metrics; retrieve them from `GET /sales?include_legacy=true`.
Previously paid amounts are recorded as one inactive **Legacy import** payment
dated on the invoice date, with a note that source payment details were not
provided. Outstanding invoices remain available in customer statements and
accounts-receivable screens.

See [historical-sales-import-sample.csv](./historical-sales-import-sample.csv)
for a sample itemized invoice. The API accepts JSON in `rows`, not a CSV upload;
a client importing the sample must parse the CSV and decode the `items` cell as
a JSON array before posting it.

## POS till

Requires `sales.pos` module and `pos.till` permission (cashiers). Admin users bypass permission checks.

| Method | Path | Notes |
|--------|------|-------|
| POST | `/pos/sessions/open` | Open or resume session; body: `till_id`, `working_amount`, `payment_type` |
| POST | `/pos/sessions/{id}/add-float` | Add float entry; body: `new_float`, `payment_type` |
| POST | `/pos/sessions/{id}/cash-movement` | Safe drop / pay-in / pay-out; body: `type` (`drop`, `pay_in`, `pay_out`), `amount`, optional `reason` |
| POST | `/pos/sessions/{id}/suspend` | Pause shift (blocks checkout until resumed) |
| POST | `/pos/sessions/{id}/resume` | Resume a suspended session |
| POST | `/pos/sessions/{id}/handover` | Manager handover to another cashier; body: `to_cashier_id`, optional `notes` |
| POST | `/pos/sessions/{id}/close` | Close session; body: `closing_amount`, optional `expected_amount`, `notes`, `closing_denominations` |
| GET | `/pos/sessions/{id}/x-report` | Interim report (session stays open) |
| GET | `/pos/sessions/{id}/z-report` | End-of-day report after close |

**Expected cash** on X/Z reports: opening float + cash sales − cash movements out + movements in − session expenses (`expenses.float_session_id`).

**Settings** (organization `module_settings`): `sales.blind_till_close` hides expected cash in the close UI; `accounting.post_till_variance` posts cash over/short journals (accounts `1000` / `5100`) on close.

### Till CRUD (`/tills`, `/till-float-sessions`)

| Method | Path | Notes |
|--------|------|-------|
| GET/POST/PATCH/DELETE | `/tills` | Till setup (admin) |
| GET/PATCH | `/till-float-sessions/{id}` | Session history; `POST` store blocked — use `/pos/sessions/open`. Float correction via PATCH requires `sales.manage` or admin. |

Expenses linked to an open session (`float_session_id`) reduce expected cash on till reports.

## Payments & M-Pesa

Organization config: `GET/PATCH /erp/settings/finance` → `finance.mpesa` (consumer key/secret, paybill, till, passkey, and callback URLs). Organization admins can save settings and register their default C2B confirmation/validation URLs directly with Daraja using `POST /mpesa-paybill-accounts/register-default-c2b-urls`. The response identifies the environment, shortcode, and exact URLs Daraja accepted; verify that the environment matches the payment API being used. Saved paybill accounts have their own registration endpoint. STK callback URLs are sent with each STK push and are not registered through Daraja's C2B Register URL API. Both C2B and STK callbacks are public POST endpoints; blocked callback IPs and STK callback arrivals are recorded in the API logs. Branch overrides: `branches.settings.mpesa` (till/shortcode only).

| Method | Path | Notes |
|--------|------|-------|
| POST | `/sales/carts/{id}/payment/mpesa/stk-push` | STK push; uses org (+ branch) M-Pesa config |
| POST | `/mpesa-paybill-accounts/register-default-c2b-urls` | Save organization default C2B URLs with Daraja (admin) |
| POST | `/mpesa-paybill-accounts/{id}/register-c2b-urls` | Register a saved paybill account's C2B URLs with Daraja (admin) |
| POST | `/payments/stk/callback` | Daraja STK callback (no auth) |
| POST | `/payments/c2b/validation` | Daraja C2B validation (no auth) |
| POST | `/payments/c2b/confirmation` | Daraja C2B confirmation (no auth); org resolved by `BusinessShortCode` |
| GET | `/sales/carts/{id}/payment/mpesa/incoming` | List unmatched C2B payments for cart checkout |

`GET /erp/capabilities` includes `module_settings.finance.mpesa` with secrets masked.

| Method | Path | Notes |
|--------|------|-------|
| POST | `/kra/register-products` | Upload product PLU to on-prem KRA device; body `{ product_codes: [] }` or `{ all: true }` |

## Inventory operations

| Method | Path |
|--------|------|
| GET | `/inventory/availability` |
| POST | `/inventory/adjust` |
| POST | `/inventory/transfer` |
| POST | `/inventory/receive` |
| POST | `/inventory/returns` |
| POST | `/inventory/stock-take/{sessionId}/complete` |

## Postman

```bash
composer postman
```

Import `postman/centrix-erp-api.postman_collection.json` and `postman/Local.postman_environment.json`. Run **Auth → POST auth/login** first.

## Permissions (RBAC)

Operations routes use `erp.permission:*` middleware. Admin users (`is_admin=1`) bypass checks.

## Stock model

- **Ledger**: `inventory_transactions` (signed qty, `stock_location` shop/store)
- **Cache**: `current_stock` per branch
- **Reservations**: `stock_reservations` during open carts
- **SQL views**: 30 reporting views in `database/sql/schema.sql`
