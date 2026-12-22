<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Stock valuation views: cost = catalogue last_cost_price only (retail = unit_price).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('DROP VIEW IF EXISTS v_stock_valuation');
        DB::statement(<<<'SQL'
CREATE VIEW v_stock_valuation AS
SELECT
    b.organization_id,
    cs.branch_id,
    p.product_code,
    p.product_name,
    cs.shop_quantity,
    cs.store_quantity,
    (cs.shop_quantity + cs.store_quantity) AS total_qty,
    u.conversion_factor,
    p.last_cost_price,
    COALESCE(p.last_cost_price, 0) AS effective_unit_cost,
    p.unit_price,
    (cs.shop_quantity / GREATEST(COALESCE(u.conversion_factor, 1), 1))
        * COALESCE(p.last_cost_price, 0) AS shop_cost_value,
    (cs.store_quantity / GREATEST(COALESCE(u.conversion_factor, 1), 1))
        * COALESCE(p.last_cost_price, 0) AS store_cost_value,
    ((cs.shop_quantity + cs.store_quantity) / GREATEST(COALESCE(u.conversion_factor, 1), 1))
        * COALESCE(p.last_cost_price, 0) AS cost_value,
    ((cs.shop_quantity + cs.store_quantity) / GREATEST(COALESCE(u.conversion_factor, 1), 1))
        * p.unit_price AS retail_value
FROM current_stock cs
JOIN branches b ON b.id = cs.branch_id
JOIN products p ON cs.product_code = p.product_code AND p.organization_id = b.organization_id
JOIN uoms u ON u.id = p.unit_id
WHERE p.deleted_at IS NULL
SQL);
    }

    public function down(): void
    {
        // Restored by 2026_12_23_000001 when rolled back in order.
    }
};