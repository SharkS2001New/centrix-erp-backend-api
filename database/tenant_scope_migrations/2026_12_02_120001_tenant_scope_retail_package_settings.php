<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TENANT_INDEX = 'uq_rps_org_product_code';

    public function up(): void
    {
        if (! Schema::hasTable('retail_package_settings')) {
            throw new RuntimeException('retail_package_settings does not exist.');
        }

        foreach (['organization_id', 'product_id', 'backfill_source_id'] as $column) {
            if (! Schema::hasColumn('retail_package_settings', $column)) {
                throw new RuntimeException(
                    "Migration A must run before tenant cutover; missing {$column}.",
                );
            }
        }

        foreach (['sell_retail_packages_only', 'enable_retail_package_quantity_selection', 'pricing_tiers'] as $column) {
            if (! Schema::hasColumn('retail_package_settings', $column)) {
                throw new RuntimeException(
                    "Deploy the latest retail-package schema before tenant cutover; missing {$column}.",
                );
            }
        }

        $this->assertNoOrphansOrCollisions();

        foreach ($this->globalProductCodeUniqueIndexes() as $index) {
            DB::statement('ALTER TABLE retail_package_settings DROP INDEX `'.$index.'`');
        }

        DB::transaction(function (): void {
            $this->duplicateLegacySettingsForMatchingProducts();

            DB::statement(<<<'SQL'
UPDATE retail_package_settings AS r
JOIN (
    SELECT p.product_code, p.id AS product_id, p.organization_id
    FROM products AS p
    JOIN (
        SELECT product_code, MIN(id) AS product_id
        FROM products
        GROUP BY product_code
    ) AS first_product ON first_product.product_id = p.id
) AS first_product ON first_product.product_code = r.product_code
SET r.organization_id = first_product.organization_id,
    r.product_id = first_product.product_id,
    r.backfill_source_id = COALESCE(r.backfill_source_id, r.id)
WHERE r.organization_id IS NULL
SQL);

            DB::statement(<<<'SQL'
UPDATE retail_package_settings AS r
JOIN products AS p
  ON p.organization_id = r.organization_id
 AND p.product_code = r.product_code
SET r.product_id = p.id
WHERE r.organization_id IS NOT NULL
  AND r.product_id IS NULL
SQL);
        });

        $this->assertNoOrphansOrCollisions(afterBackfill: true);
        $this->ensureTenantUniqueIndex();

        DB::statement('ALTER TABLE retail_package_settings MODIFY organization_id INT NOT NULL');
        DB::statement('ALTER TABLE retail_package_settings MODIFY product_id INT NOT NULL');
        $this->recreateStockOnHandView();
    }

    public function down(): void
    {
        throw new RuntimeException(
            'Tenant-scoped retail package settings cannot be safely collapsed to global rows. Restore a backup or roll forward.',
        );
    }

    private function assertNoOrphansOrCollisions(bool $afterBackfill = false): void
    {
        $orphanedLegacyRows = DB::table('retail_package_settings as r')
            ->whereNull('r.organization_id')
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('products as p')
                    ->whereColumn('p.product_code', 'r.product_code');
            })
            ->count();

        $orphanedTenantRows = DB::table('retail_package_settings as r')
            ->whereNotNull('r.organization_id')
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('products as p')
                    ->whereColumn('p.organization_id', 'r.organization_id')
                    ->whereColumn('p.product_code', 'r.product_code');
            })
            ->count();

        $duplicateLegacySettings = DB::table('retail_package_settings')
            ->whereNull('organization_id')
            ->select('product_code')
            ->groupBy('product_code')
            ->havingRaw('COUNT(*) > 1')
            ->get()
            ->count();

        $tenantRowsMissingProducts = $afterBackfill
            ? DB::table('retail_package_settings')
                ->whereNotNull('organization_id')
                ->whereNull('product_id')
                ->count()
            : 0;

        $incorrectProductLinks = DB::table('retail_package_settings as r')
            ->whereNotNull('r.organization_id')
            ->whereNotNull('r.product_id')
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('products as p')
                    ->whereColumn('p.id', 'r.product_id')
                    ->whereColumn('p.organization_id', 'r.organization_id')
                    ->whereColumn('p.product_code', 'r.product_code');
            })
            ->count();

        $duplicateProducts = DB::table('products')
            ->select('organization_id', 'product_code')
            ->groupBy('organization_id', 'product_code')
            ->havingRaw('COUNT(*) > 1')
            ->get()
            ->count();

        $duplicateSettings = DB::table('retail_package_settings')
            ->whereNotNull('organization_id')
            ->select('organization_id', 'product_code')
            ->groupBy('organization_id', 'product_code')
            ->havingRaw('COUNT(*) > 1')
            ->get()
            ->count();

        $legacyTargetCollisions = DB::table('retail_package_settings as legacy')
            ->whereNull('legacy.organization_id')
            ->whereExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('products as p')
                    ->join('retail_package_settings as target', function ($join): void {
                        $join->on('target.organization_id', '=', 'p.organization_id')
                            ->on('target.product_code', '=', 'legacy.product_code');
                    })
                    ->whereColumn('p.product_code', 'legacy.product_code');
            })
            ->count();

        if (
            $orphanedLegacyRows > 0
            || $orphanedTenantRows > 0
            || $duplicateLegacySettings > 0
            || $tenantRowsMissingProducts > 0
            || $incorrectProductLinks > 0
            || $duplicateProducts > 0
            || $duplicateSettings > 0
            || $legacyTargetCollisions > 0
        ) {
            throw new RuntimeException(sprintf(
                'Retail package tenant cutover preflight failed (legacy orphans: %d, tenant orphans: %d, duplicate legacy settings: %d, missing product links: %d, incorrect product links: %d, duplicate products: %d, duplicate settings: %d, legacy conflicts: %d).',
                $orphanedLegacyRows,
                $orphanedTenantRows,
                $duplicateLegacySettings,
                $tenantRowsMissingProducts,
                $incorrectProductLinks,
                $duplicateProducts,
                $duplicateSettings,
                $legacyTargetCollisions,
            ));
        }
    }

    private function duplicateLegacySettingsForMatchingProducts(): void
    {
        DB::statement(<<<'SQL'
INSERT INTO retail_package_settings (
    product_code,
    organization_id,
    product_id,
    backfill_source_id,
    max_qty_measure,
    markup_price,
    min_uom_measure,
    wholesale_qty_measure,
    wholesale_markup_price,
    max_uom_measure,
    pricing_tiers,
    sell_retail_packages_only,
    enable_retail_package_quantity_selection,
    created_at
)
SELECT
    legacy.product_code,
    product.organization_id,
    product.id,
    COALESCE(legacy.backfill_source_id, legacy.id),
    legacy.max_qty_measure,
    legacy.markup_price,
    legacy.min_uom_measure,
    legacy.wholesale_qty_measure,
    legacy.wholesale_markup_price,
    legacy.max_uom_measure,
    legacy.pricing_tiers,
    legacy.sell_retail_packages_only,
    legacy.enable_retail_package_quantity_selection,
    legacy.created_at
FROM retail_package_settings AS legacy
JOIN products AS product
  ON product.product_code = legacy.product_code
WHERE legacy.organization_id IS NULL
  AND legacy.product_id IS NULL
  AND product.id <> (
      SELECT MIN(first_product.id)
      FROM products AS first_product
      WHERE first_product.product_code = legacy.product_code
  )
  AND NOT EXISTS (
      SELECT 1
      FROM retail_package_settings AS existing
      WHERE existing.organization_id = product.organization_id
        AND existing.product_code = legacy.product_code
  )
SQL);
    }

    /** @return list<string> */
    private function globalProductCodeUniqueIndexes(): array
    {
        return collect(Schema::getIndexes('retail_package_settings'))
            ->filter(fn (array $index): bool => ($index['unique'] ?? false)
                && ! ($index['primary'] ?? false)
                && ($index['columns'] ?? []) === ['product_code'])
            ->pluck('name')
            ->map(fn ($index): string => (string) $index)
            ->values()
            ->all();
    }

    private function ensureTenantUniqueIndex(): void
    {
        $index = collect(Schema::getIndexes('retail_package_settings'))
            ->first(fn (array $candidate): bool => ($candidate['name'] ?? null) === self::TENANT_INDEX);

        if ($index !== null) {
            if (
                ! ($index['unique'] ?? false)
                || ($index['columns'] ?? []) !== ['organization_id', 'product_code']
            ) {
                throw new RuntimeException(self::TENANT_INDEX.' exists with an unexpected definition.');
            }

            return;
        }

        Schema::table('retail_package_settings', function (Blueprint $table): void {
            $table->unique(['organization_id', 'product_code'], self::TENANT_INDEX);
        });
    }

    private function recreateStockOnHandView(): void
    {
        DB::statement(<<<'SQL'
CREATE OR REPLACE VIEW v_stock_on_hand AS
SELECT
    b.organization_id,
    cs.branch_id,
    p.product_code,
    p.product_name,
    p.unit_price AS wholesale_price,
    u.full_name AS uom_name,
    u.conversion_factor,
    cs.shop_quantity,
    cs.store_quantity,
    (cs.shop_quantity + cs.store_quantity) AS total_base_units,
    p.reorder_point,
    p.low_stock_alert_enabled,
    CASE
        WHEN (cs.shop_quantity + cs.store_quantity) <= p.reorder_point THEN 'REORDER'
        ELSE 'OK'
    END AS product_alert,
    rps.max_qty_measure,
    rps.markup_price,
    rps.wholesale_markup_price
FROM current_stock cs
JOIN branches b ON b.id = cs.branch_id
JOIN products p ON cs.product_code = p.product_code AND p.organization_id = b.organization_id
JOIN uoms u ON p.unit_id = u.id
LEFT JOIN retail_package_settings rps
  ON p.id = rps.product_id
 AND p.organization_id = rps.organization_id
WHERE p.deleted_at IS NULL
SQL);
    }
};
