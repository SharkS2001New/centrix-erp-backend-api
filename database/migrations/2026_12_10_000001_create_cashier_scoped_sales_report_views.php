<?php

use App\Services\Sales\CentrixSalesScope;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sales') || ! Schema::hasTable('sale_items')) {
            return;
        }

        $this->createSalesLineViews();
        $this->createDailySalesView();
        $this->createCategorySalesView();
    }

    public function down(): void
    {
        foreach ([
            'v_sales_by_cashier_product',
            'v_sales_by_cashier_supplier',
            'v_sales_by_cashier_daily',
            'v_sales_by_cashier_category',
        ] as $view) {
            DB::statement("DROP VIEW IF EXISTS {$view}");
        }
    }

    private function createSalesLineViews(): void
    {
        $legacy = CentrixSalesScope::legacyExcludeSql('s');
        $statuses = CentrixSalesScope::reportPipelineStatusSql('s.status');
        $saleDate = CentrixSalesScope::reportSaleDateSql('s');
        $lineTotals = CentrixSalesScope::saleLineTotalsLateralSubquerySql('s');
        $allocGross = CentrixSalesScope::allocatedLineGrossSql('si', 's', 'ls');
        $allocVat = CentrixSalesScope::allocatedLineVatSql('si', 's', 'ls');
        $allocDiscount = CentrixSalesScope::allocatedLineDiscountSql('si', 's', 'ls');

        DB::statement(<<<SQL
CREATE VIEW v_sales_by_cashier_product AS
SELECT
    s.organization_id,
    s.cashier_id,
    si.product_code,
    COALESCE(p.product_name, si.product_code) AS product_name,
    {$saleDate} AS sale_date,
    s.branch_id,
    s.channel,
    SUM(si.quantity) AS qty_sold,
    si.uom AS sell_uom,
    MAX(uom.full_name) AS uom_name,
    MAX(uom.conversion_factor) AS conversion_factor,
    MAX(uom.small_packaging_label) AS small_packaging_label,
    MAX(uom.middle_packaging_label) AS middle_packaging_label,
    MAX(uom.middle_factor) AS middle_factor,
    MAX(uom.uom_type) AS uom_type,
    SUM({$allocGross}) AS total_revenue,
    SUM({$allocVat}) AS total_vat,
    SUM({$allocDiscount}) AS total_discount
FROM sales s
JOIN sale_items si ON si.sale_id = s.id
JOIN LATERAL {$lineTotals} ls ON TRUE
LEFT JOIN products p
    ON p.product_code = si.product_code
   AND p.organization_id = s.organization_id
LEFT JOIN uoms uom ON uom.id = p.unit_id
WHERE {$statuses}
  AND s.archived = 0
  AND {$legacy}
GROUP BY
    s.organization_id,
    s.cashier_id,
    si.product_code,
    COALESCE(p.product_name, si.product_code),
    {$saleDate},
    s.branch_id,
    s.channel,
    si.uom
SQL);

        DB::statement(<<<SQL
CREATE VIEW v_sales_by_cashier_supplier AS
SELECT
    s.organization_id,
    s.cashier_id,
    COALESCE(sup.id, 0) AS supplier_id,
    COALESCE(sup.supplier_name, 'No supplier') AS supplier_name,
    COALESCE(sup.supplier_code, '') AS supplier_code,
    si.product_code,
    COALESCE(p.product_name, si.product_code) AS product_name,
    {$saleDate} AS sale_date,
    s.branch_id,
    s.channel,
    COUNT(DISTINCT s.id) AS order_count,
    1 AS products_sold,
    SUM(si.quantity) AS qty_sold,
    MAX(uom.full_name) AS uom_name,
    MAX(uom.conversion_factor) AS conversion_factor,
    MAX(uom.small_packaging_label) AS small_packaging_label,
    MAX(uom.middle_packaging_label) AS middle_packaging_label,
    MAX(uom.middle_factor) AS middle_factor,
    MAX(uom.uom_type) AS uom_type,
    SUM({$allocGross}) AS total_revenue,
    SUM({$allocVat}) AS total_vat,
    SUM({$allocDiscount}) AS total_discount
FROM sales s
JOIN sale_items si ON si.sale_id = s.id
JOIN LATERAL {$lineTotals} ls ON TRUE
LEFT JOIN products p
    ON p.product_code = si.product_code
   AND p.organization_id = s.organization_id
LEFT JOIN suppliers sup
    ON sup.id = p.supplier_id
   AND sup.organization_id = s.organization_id
LEFT JOIN uoms uom ON uom.id = p.unit_id
WHERE {$statuses}
  AND s.archived = 0
  AND {$legacy}
GROUP BY
    s.organization_id,
    s.cashier_id,
    COALESCE(sup.id, 0),
    COALESCE(sup.supplier_name, 'No supplier'),
    COALESCE(sup.supplier_code, ''),
    si.product_code,
    COALESCE(p.product_name, si.product_code),
    {$saleDate},
    s.branch_id,
    s.channel
SQL);
    }

    private function createDailySalesView(): void
    {
        $legacy = CentrixSalesScope::legacyExcludeSql('s');
        $statuses = CentrixSalesScope::reportPipelineStatusSql('s.status');
        $saleDate = CentrixSalesScope::reportSaleDateSql('s');

        DB::statement(<<<SQL
CREATE VIEW v_sales_by_cashier_daily AS
SELECT
    s.organization_id,
    s.cashier_id,
    {$saleDate} AS sale_day,
    s.branch_id,
    b.branch_name,
    s.channel,
    COUNT(*) AS orders,
    SUM(s.order_total) AS gross,
    SUM(s.total_vat) AS vat,
    SUM(s.order_total - s.total_vat) AS net
FROM sales s
JOIN branches b ON s.branch_id = b.id
WHERE {$statuses}
  AND s.archived = 0
  AND {$legacy}
GROUP BY s.organization_id, s.cashier_id, {$saleDate}, s.branch_id, b.branch_name, s.channel
SQL);
    }

    private function createCategorySalesView(): void
    {
        $legacy = CentrixSalesScope::legacyExcludeSql('s');
        $statuses = CentrixSalesScope::reportPipelineStatusSql('s.status');
        $saleDate = CentrixSalesScope::reportSaleDateSql('s');
        $lineTotals = CentrixSalesScope::saleLineTotalsSubquerySql();
        $allocGross = CentrixSalesScope::allocatedLineGrossSql('si', 's', 'ls');
        $allocVat = CentrixSalesScope::allocatedLineVatSql('si', 's', 'ls');
        $allocDiscount = CentrixSalesScope::allocatedLineDiscountSql('si', 's', 'ls');

        DB::statement(<<<SQL
CREATE VIEW v_sales_by_cashier_category AS
SELECT
    s.organization_id,
    s.cashier_id,
    {$saleDate} AS sale_date,
    s.branch_id,
    COALESCE(c.id, 0) AS category_id,
    COALESCE(c.category_name, 'Uncategorized') AS category_name,
    COALESCE(sc.id, 0) AS sub_category_id,
    COALESCE(sc.subcategory_name, 'Uncategorized') AS subcategory_name,
    si.product_code,
    COALESCE(p.product_name, si.product_code) AS product_name,
    SUM(si.quantity) AS qty_sold,
    MAX(uom.full_name) AS uom_name,
    MAX(uom.conversion_factor) AS conversion_factor,
    MAX(uom.small_packaging_label) AS small_packaging_label,
    MAX(uom.middle_packaging_label) AS middle_packaging_label,
    MAX(uom.middle_factor) AS middle_factor,
    MAX(uom.uom_type) AS uom_type,
    SUM({$allocGross}) AS revenue,
    SUM({$allocVat}) AS vat,
    SUM({$allocDiscount}) AS discounts
FROM sale_items si
JOIN sales s ON si.sale_id = s.id
JOIN {$lineTotals} ls ON ls.sale_id = si.sale_id
LEFT JOIN products p ON si.product_code = p.product_code AND p.organization_id = s.organization_id
LEFT JOIN sub_categories sc ON p.subcategory_id = sc.id
LEFT JOIN categories c ON sc.category_id = c.id
LEFT JOIN uoms uom ON uom.id = p.unit_id
WHERE {$statuses}
  AND s.archived = 0
  AND {$legacy}
GROUP BY
    s.organization_id,
    s.cashier_id,
    {$saleDate},
    s.branch_id,
    COALESCE(c.id, 0),
    COALESCE(c.category_name, 'Uncategorized'),
    COALESCE(sc.id, 0),
    COALESCE(sc.subcategory_name, 'Uncategorized'),
    si.product_code,
    COALESCE(p.product_name, si.product_code)
SQL);
    }
};
