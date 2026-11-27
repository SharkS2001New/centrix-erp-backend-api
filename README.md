# Centrix ERP API (Laravel 11, v3)

Modular ERP API for **Centrix ERP** by Alpac Software Solutions — small shop, wholesale/retail, and distribution deployments. Enable or disable POS, mobile, backend sales, HR, accounting, etc. per organization.

- Architecture: [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md)
- Module config: [`config/erp.php`](config/erp.php)
- Schema: [`database/sql/schema.sql`](database/sql/schema.sql)

## Schema v3 highlights

- Single auth: `users.password` (no separate mobile password)
- `vats` table (was `vat_statuses`)
- `product_code` VARCHAR(200) — barcode and internal code unified
- `temporary_carts` + `cart_lines` (replaces `temp_order` + `mobile_order_items`)
- `customer_invoices` / `customer_invoice_payments` (was credit_invoices)
- `stock_receipts`, `supplier_returns`, `lpo_supplier_invoices`
- Shop/store stock: `stock_in_shop`, `stock_in_store`, `current_stock.shop_quantity` / `store_quantity`
- Inventory ledger + trigger sync per `stock_location` (shop/store)
- Walk-in customers only via `sales.customer_name_override`
- Integration URLs on `system_settings`, not `organizations`

## Frontend (Next.js)

Sibling project: [`../pos-erp-web`](../pos-erp-web) — `npm run dev` on port 3000, connects to this API.

## Setup

```bash
composer install
cp .env.example .env
php artisan key:generate

# MySQL 8.0+
# mysql -uroot -e "CREATE DATABASE pos_erp CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci"

php artisan migrate:fresh --seed
php artisan serve
```

## Testing

Docker image builds do **not** run PHPUnit. Every push/PR runs **Smoke** (seconds) plus **Critical** (MySQL — cart/checkout, hotel POS, auth, RBAC, KRA). Full Unit remains local / nightly / manual.

Feature and unit tests that need MySQL use `pos_erp_test` (`DB_DATABASE_TEST`). Classes using `RefreshesErpDatabase` reload schema + demo seed between tests — that is what makes the full suite slow.

**Local setup**

```bash
# MySQL 8.0+ — create the test database (credentials from .env DB_*_LOCAL)
mysql -u"$DB_USERNAME_LOCAL" -p -e "CREATE DATABASE IF NOT EXISTS pos_erp_test CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;"

composer install
cp .env.example .env   # set DB_*_LOCAL for your machine
php artisan key:generate

# Same gates as CI
php artisan test --testsuite=Smoke --fail-on-skipped
php artisan test --testsuite=Critical --fail-on-skipped

# Full suites
php artisan test --testsuite=Unit
php artisan test --testsuite=Feature
php artisan test

# Single file or filter
php artisan test --filter=DiscountApprovalCheckoutTest
php artisan test tests/Feature/ApprovalCapabilitiesTest.php
```

If PHPUnit stops with memory errors, `phpunit.xml` sets `memory_limit=512M`. You can override:

```bash
php -d memory_limit=512M artisan test
```

**GitHub Actions**

| Workflow | Runs tests? |
|----------|-------------|
| `ci.yml` | Yes — `composer audit` + **Smoke** + **Critical** (always; `--fail-on-skipped`) |
| `ci-full.yml` | Yes — full **Unit** (MySQL), nightly + workflow_dispatch |
| `docker-publish.yml` | No — builds/pushes image only (`composer install --no-dev`, `tests/` excluded) |

## Capabilities (per tenant)

After login:

```bash
curl http://localhost:8000/api/v1/erp/capabilities \
  -H "Authorization: Bearer <token>"
```

Returns `deployment_profile`, enabled `modules`, allowed `channels`, and `workflows`.

## Auth

```bash
curl -X POST http://localhost:8000/api/v1/auth/login \
  -H "Content-Type: application/json" \
  -d '{"username":"admin","password":"password"}'
```

## Main endpoints (Bearer token)

| Resource | Endpoint |
|----------|----------|
| Products | `/api/v1/products/{product_code}` |
| Customers | `/api/v1/customers/{customer_num}` |
| VAT rates | `/api/v1/vats` |
| Carts | `/api/v1/temporary-carts`, `/api/v1/cart-lines` |
| Stock (per branch) | `/api/v1/current-stock?filter[branch_id]=1` |
| Customer AR | `/api/v1/customer-invoices` |
| Stock receipts | `/api/v1/stock-receipts` |
| Supplier returns | `/api/v1/supplier-returns` |

Query: `?filter[col]=value`, `?q=search`, `?per_page=50`

## Reporting

**30 SQL views** + table-backed reports. List all: `GET /api/v1/reports/`. Examples: sales-by-product, low-stock, open-lpo, profit-loss, ar-aging, payroll-summary, audit-trail. See [`docs/API_MODULES.md`](docs/API_MODULES.md).

## Operations API

Business endpoints (cart, checkout, stock, reports, payroll, journals): see [`docs/API_MODULES.md`](docs/API_MODULES.md).

```bash
GET  /api/v1/erp/capabilities
POST /api/v1/sales/carts
POST /api/v1/sales/carts/{id}/checkout
GET  /api/v1/inventory/availability?product_code=&branch_id=
GET  /api/v1/reports/stock-on-hand
```

## Postman

Import into Postman:

- `postman/POS-ERP-API.postman_collection.json` — all `/api/v1` routes (388 requests)
- `postman/Local.postman_environment.json` — `baseUrl` + `token`

```bash
php artisan serve
# In Postman: Auth → POST auth/login (saves Sanctum token), then any endpoint
composer postman   # regenerate collection after route changes
```

See [`postman/README.md`](postman/README.md).

## Before production frontends

See **Still to harden before production frontends** in [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md) (RBAC coverage, real KRA, broader tests, ops runbook).

After deploying permission registry changes:

```bash
php artisan erp:permissions-sync
php artisan erp:permissions-sync --grant-admin   # optional: grant all permissions to Administrator roles
```

Then re-save custom roles in **Admin → Roles & permissions** so new feature codes appear in the matrix.
Centrix AS Mobile has a separate `view` permission for each home card; assign the card permissions under that application to control which cards appear for a role.

Production role templates (including Centrix AS Mobile Operator) are seeded via `ProductionRoleSeeder` on `migrate:fresh --seed`. After deploying template changes to an existing environment, run `php artisan erp:sync-role-templates` to add or update the global roles.

## Production safety

Destructive database commands are **blocked when `APP_ENV=production`** unless you explicitly set `DB_ALLOW_DESTRUCTIVE_COMMANDS=true` (emergency only):

- `migrate:fresh`, `migrate:refresh`, `migrate:reset`, `migrate:rollback`, `db:wipe`

Use normal migrations on production:

```bash
php artisan migrate --pretend   # review first
php artisan migrate --force
```

Never run `migrate:fresh` or `db:wipe` against a live database.

## Production deploy (Docker / Kubernetes)

Every API container start runs `docker-bootstrap.sh` (see `docker-entrypoint.sh`):

| Step | Command | Env to skip |
|------|---------|-------------|
| Migrations | `php artisan migrate --force` | `RUN_MIGRATIONS_ON_START=false` |
| Permission registry | `php artisan erp:permissions-sync` | `RUN_PERMISSIONS_SYNC_ON_START=false` |
| Public storage link | `php artisan storage:link --force` | `RUN_STORAGE_LINK_ON_START=false` |
| Config cache | `php artisan config:cache` | — (always in entrypoint) |
| Event cache | `php artisan event:cache` | — (best-effort) |

Push to `main`/`master` builds and publishes a new image (`ghcr.io/.../centrix-erp-backend-api`) via `.github/workflows/docker-publish.yml` (image build/push only — Helm charts are not updated by this workflow).

`VERSION` is the Centrix product version displayed in platform health and POS
footers, and used for the published API image tag. Bump it as part of any release
changes intended for deployment (for example, `php artisan centrix:bump-version`).
The Docker publish workflow reads this committed value; it does not generate or
change the product version during the image build.

**Important:** migration PHP files must be **committed and pushed** before deploy — otherwise `migrate --force` has nothing to run and you can get “Unknown column” errors when new code ships first.

Optional one-time after large permission changes:

```bash
php artisan erp:permissions-sync --grant-admin
```

Separate Helm charts (`centrix-erp-queue-worker`, `centrix-erp-scheduler`) should set `RUN_MIGRATIONS_ON_START=false` on workers if only the API pod runs bootstrap — or leave defaults if all charts share the same entrypoint (migrate is idempotent).

Manual fallback on the server:

```bash
php artisan migrate --force
php artisan erp:permissions-sync
```

## Automated backups

Daily compressed SQL backups via:

```bash
php artisan erp:database-backup
```

Configure in `.env`:

| Variable | Purpose |
|----------|---------|
| `BACKUP_ENABLED` | Turn scheduled backups on/off |
| `BACKUP_NOTIFY_EMAIL` | Email recipient for backup notifications |
| `BACKUP_RETENTION_DAYS` | Auto-delete local backups older than this many days (default 7) |
| `BACKUP_SCHEDULE_TIME` | Daily run time (24h clock, `APP_TIMEZONE` / Africa-Nairobi) |
| `BACKUP_R2_ENABLED` | Optional env bootstrap — prefer Platform → Database backups UI |
| `BACKUP_R2_ACCESS_KEY_ID` / `BACKUP_R2_SECRET_ACCESS_KEY` | Optional env fallback for R2 API token credentials |
| `BACKUP_R2_BUCKET` / `BACKUP_R2_ENDPOINT` | Optional env fallback for bucket + `https://<ACCOUNT_ID>.r2.cloudflarestorage.com` |
| `BACKUP_R2_PREFIX` | Object key prefix (default `backups/database`) |
| `MAIL_*` | SMTP used to send backup emails |

Backups are stored under `storage/app/private/backups/database/` by default (gzip SQL). Super-admins configure Cloudflare R2 upload under **Platform → Database backups**. Env `BACKUP_R2_*` values remain as fallback until settings are saved in the UI. Skip R2 with `php artisan erp:database-backup --no-r2`. Files larger than `BACKUP_ATTACH_MAX_BYTES` (default 10 MB) trigger an email notification with the path only — not an attachment.

## Shared storage (API + queue workers)

Background report exports and large fetch caches write files under `BACKGROUND_EXPORT_DIRECTORY` (default `storage/app/private/backups/exports/`). The API creates export jobs; a **queue worker** (`php artisan queue:work`) generates the files and the API serves them — both processes must see the **same filesystem**.

| Path (under `storage/app/`) | Purpose |
|-----------------------------|---------|
| `private/backups/database/` | MySQL backups (`BACKUP_DISK=local`, `BACKUP_PATH=backups/database`) |
| `private/backups/exports/` | Report exports + task row cache (`BACKGROUND_EXPORT_DIRECTORY`) |

**Single server / same container:** Run `queue:work` on the same host (or in the same container) as the API — no extra setup.

**Kubernetes / multiple pods:** Mount one **shared volume** (PVC) on both the API deployment and the queue-worker deployment at `storage/app/private` (or at least `storage/app/private/backups`). Use the **same `.env`** on both so `BACKGROUND_EXPORT_DIRECTORY` and backup paths match.

**Docker Compose:** If you add a separate `queue` service, mount the same host path or named volume to `storage/app/private` on both `app` and `queue`. Alternatively, run `php artisan queue:work` inside the existing `app` container.

Recommended queue worker flags for large exports:

```bash
php artisan queue:work --queue=checkout,kra,exports,default --memory=512 --timeout=7200
```

The `--queue` list is required: KRA registration, report exports and checkout side-effects are dispatched to the `kra` / `exports` / `checkout` queues (see `config/queue.php`). A worker started without it only consumes `default` and those jobs stay `pending` forever (the UI shows "Starting…" / "Waiting for server…").

Enable the scheduler on the server:

```bash
* * * * * cd /path/to/pos-erp-api && php artisan schedule:run >> /dev/null 2>&1
```

Verify scheduled tasks:

```bash
php artisan schedule:list
```
