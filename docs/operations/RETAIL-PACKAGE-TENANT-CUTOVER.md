# Retail package tenant cutover

The retail-package tenant transition is deliberately staged. Do not run the
cutover migration while any product-code-only backend instance or queue worker
is still serving work.

## Stage A: additive deployment

Deploy the regular application release and run the normal migrations. Migration
`2026_12_02_120000_tenant_scope_retail_package_settings` only adds nullable
tenant columns and lookup indexes; it does not backfill rows or change the
global unique index.

The application in this release reads only settings linked to the exact
organization and product row. Legacy global rows remain inaccessible until the
cutover assigns them safely. Before cutover, writes for a product code shared
by multiple organizations are rejected rather than updating a shared row.

## Drain old instances

Before Stage B, confirm that all API instances, scheduled jobs, and queue
workers using product-code-only retail-package writes have been stopped or
replaced. Take and verify a restorable database backup.

## Stage B: tenant cutover

Run this migration explicitly, after the drain. It is outside Laravel's normal
`database/migrations` scan and is therefore not run by the regular deploy:

```sh
php artisan migrate --path=database/tenant_scope_migrations/2026_12_02_120001_tenant_scope_retail_package_settings.php --force
```

The migration preflights orphaned settings, invalid product links, duplicate
product/settings mappings, and collisions with already tenant-scoped rows. It
stops before changing indexes if any check fails. For a legacy global setting
whose code matches products in multiple organizations, it creates an
organization/product-linked copy for each matching product. These copies start
with the same values the old global setting supplied, then can be edited
independently per organization. The original row is assigned to one matching
product, and `backfill_source_id` records the common source row. Existing
tenant-specific settings that conflict with a legacy row still fail preflight
and require explicit resolution. The migration installs the tenant unique
index and rebuilds `v_stock_on_hand` after backfill.

Verify that no settings are left unscoped and that the tenant unique index is
present:

```sql
SELECT COUNT(*) AS unscoped_rows
FROM retail_package_settings
WHERE organization_id IS NULL OR product_id IS NULL;

SHOW INDEX FROM retail_package_settings;
```

After successful cutover, the retail-package settings table should return
tenant-linked rows and the temporary read-only warning for ambiguous codes
should no longer appear. Confirm settings under more than one organization
remain independently editable and do not change one another.

The cutover cannot safely be reversed to one global row per product code after
tenant-specific values exist. Its `down()` intentionally fails; restore a
verified backup or roll forward instead of attempting an automatic collapse.
