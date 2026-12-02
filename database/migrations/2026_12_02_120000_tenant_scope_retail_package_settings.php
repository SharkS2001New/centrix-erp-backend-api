<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('retail_package_settings')) {
            return;
        }

        Schema::table('retail_package_settings', function (Blueprint $table): void {
            if (! Schema::hasColumn('retail_package_settings', 'organization_id')) {
                $table->integer('organization_id')->nullable()->after('product_code');
            }
            if (! Schema::hasColumn('retail_package_settings', 'product_id')) {
                $table->integer('product_id')->nullable()->after('organization_id');
            }
            if (! Schema::hasColumn('retail_package_settings', 'backfill_source_id')) {
                $table->integer('backfill_source_id')->nullable()->after('product_id');
            }
        });

        if (! $this->indexExists('rps_org_product_idx')) {
            Schema::table('retail_package_settings', function (Blueprint $table): void {
                $table->index(['organization_id', 'product_code'], 'rps_org_product_idx');
            });
        }
        if (! $this->indexExists('rps_product_id_idx')) {
            Schema::table('retail_package_settings', function (Blueprint $table): void {
                $table->index('product_id', 'rps_product_id_idx');
            });
        }

        DB::statement(<<<'SQL'
INSERT INTO retail_package_settings (
    organization_id,
    product_id,
    backfill_source_id,
    product_code,
    max_qty_measure,
    markup_price,
    min_uom_measure,
    wholesale_qty_measure,
    wholesale_markup_price,
    max_uom_measure,
    pricing_tiers,
    created_at
)
SELECT
    p.organization_id,
    p.id,
    r.id,
    r.product_code,
    r.max_qty_measure,
    r.markup_price,
    r.min_uom_measure,
    r.wholesale_qty_measure,
    r.wholesale_markup_price,
    r.max_uom_measure,
    r.pricing_tiers,
    r.created_at
FROM retail_package_settings AS r
JOIN products AS p ON p.product_code = r.product_code
WHERE r.organization_id IS NULL
  AND p.id > (
      SELECT MIN(first_product.id)
      FROM products AS first_product
      WHERE first_product.product_code = r.product_code
  )
SQL);

        DB::statement(<<<'SQL'
UPDATE retail_package_settings AS r
JOIN (
    SELECT product_code, MIN(id) AS product_id
    FROM products
    GROUP BY product_code
) AS first_product ON first_product.product_code = r.product_code
JOIN products AS p ON p.id = first_product.product_id
SET r.organization_id = p.organization_id,
    r.product_id = p.id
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

        $this->recreateStockOnHandView(tenantScoped: true);
    }

    public function down(): void
    {
        if (! Schema::hasTable('retail_package_settings')) {
            return;
        }

        if (Schema::hasColumn('retail_package_settings', 'backfill_source_id')) {
            DB::table('retail_package_settings')->whereNotNull('backfill_source_id')->delete();
        }

        foreach (['rps_org_product_idx', 'rps_product_id_idx'] as $index) {
            if ($this->indexExists($index)) {
                Schema::table('retail_package_settings', function (Blueprint $table) use ($index): void {
                    $table->dropIndex($index);
                });
            }
        }

        $columns = array_values(array_filter(
            ['backfill_source_id', 'product_id', 'organization_id'],
            fn (string $column): bool => Schema::hasColumn('retail_package_settings', $column),
        ));
        if ($columns !== []) {
            Schema::table('retail_package_settings', function (Blueprint $table) use ($columns): void {
                $table->dropColumn($columns);
            });
        }

        $this->recreateStockOnHandView(tenantScoped: false);
    }

    protected function indexExists(string $index): bool
    {
        return DB::table('information_schema.statistics')
            ->where('table_schema', DB::getDatabaseName())
            ->where('table_name', 'retail_package_settings')
            ->where('index_name', $index)
            ->exists();
    }

    protected function recreateStockOnHandView(bool $tenantScoped): void
    {
        $retailJoin = $tenantScoped
            ? 'LEFT JOIN retail_package_settings rps ON p.id = rps.product_id AND p.organization_id = rps.organization_id'
            : 'LEFT JOIN retail_package_settings rps ON p.product_code = rps.product_code';

        DB::statement(<<<SQL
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
{$retailJoin}
WHERE p.deleted_at IS NULL
SQL);
    }
};
