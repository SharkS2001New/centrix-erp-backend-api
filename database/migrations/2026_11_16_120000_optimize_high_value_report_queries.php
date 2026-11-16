<?php

use App\Services\Inventory\StockCostCalculation;
use App\Services\Sales\CentrixSalesScope;
use App\Support\SalePaymentStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Remove the full-table materialization observed in the production slow log.
 *
 * - Sales line reports calculate denominators per already-filtered sale.
 * - Sales-by-user calculates header totals and COGS in one grouped pass.
 * - Payment/KRA completion-date reports get an exact indexed date expression.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sales')) {
            return;
        }

        $this->ensureCompletedSaleDate();

        if (Schema::hasTable('sale_items')) {
            $this->rebuildSalesLineViews();
            $this->rebuildSalesByUserView();
        }

        if ($this->viewExists('v_kra_receipts')) {
            $this->rebuildKraReplayView('sale.completed_sale_date');
        }

        Cache::forget('schema.sales.completed_sale_date');
    }

    public function down(): void
    {
        if (! Schema::hasTable('sales')) {
            return;
        }

        if ($this->viewExists('v_kra_receipts')) {
            $this->rebuildKraReplayView('DATE(COALESCE(sale.completed_at, sale.created_at))');
        }

        $this->dropIndexIfExists('sales', 'idx_sales_org_completed_sale_date');
        if (Schema::hasColumn('sales', 'completed_sale_date')) {
            DB::statement('ALTER TABLE sales DROP COLUMN completed_sale_date');
        }

        Cache::forget('schema.sales.completed_sale_date');

        // The LATERAL view definitions have no dependency on the generated date
        // column and remain result-compatible with the prior definitions.
    }

    protected function ensureCompletedSaleDate(): void
    {
        if (! Schema::hasColumn('sales', 'completed_sale_date')) {
            DB::statement(<<<'SQL'
ALTER TABLE sales
ADD COLUMN completed_sale_date DATE
    GENERATED ALWAYS AS (DATE(COALESCE(completed_at, created_at)))
    VIRTUAL INVISIBLE
    AFTER completed_at
SQL);
        }

        if (! $this->indexExists('sales', 'idx_sales_org_completed_sale_date')) {
            DB::statement(<<<'SQL'
CREATE INDEX idx_sales_org_completed_sale_date
ON sales (organization_id, completed_sale_date)
SQL);
        }
    }

    protected function rebuildSalesLineViews(): void
    {
        $legacy = CentrixSalesScope::legacyExcludeSql('s');
        $statuses = CentrixSalesScope::reportPipelineStatusSql('s.status');
        $saleDate = CentrixSalesScope::reportSaleDateSql('s');
        $lineTotals = CentrixSalesScope::saleLineTotalsLateralSubquerySql('s');
        $allocGross = CentrixSalesScope::allocatedLineGrossSql('si', 's', 'ls');
        $allocVat = CentrixSalesScope::allocatedLineVatSql('si', 's', 'ls');
        $allocDiscount = CentrixSalesScope::allocatedLineDiscountSql('si', 's', 'ls');

        DB::statement(<<<SQL
CREATE OR REPLACE VIEW v_sales_by_product AS
SELECT
    s.organization_id,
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
    si.product_code,
    COALESCE(p.product_name, si.product_code),
    {$saleDate},
    s.branch_id,
    s.channel,
    si.uom
SQL);

        DB::statement(<<<SQL
CREATE OR REPLACE VIEW v_sales_by_supplier AS
SELECT
    s.organization_id,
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

    protected function rebuildSalesByUserView(): void
    {
        $legacy = CentrixSalesScope::legacyExcludeSql('s');
        $statuses = CentrixSalesScope::reportPipelineStatusSql('s.status');
        $saleDate = CentrixSalesScope::reportSaleDateSql('s');
        $fullyPaid = SalePaymentStatus::isPaidSql('s.');
        $eps = SalePaymentStatus::EPSILON;
        $paidAgainst = 'LEAST(GREATEST(COALESCE(s.amount_paid, 0), 0), GREATEST(COALESCE(s.order_total, 0), 0))';
        $outstanding = 'GREATEST(COALESCE(s.order_total, 0) - COALESCE(s.amount_paid, 0), 0)';
        $hasBalance = "({$outstanding}) > {$eps}";
        $hasCollection = "COALESCE(s.amount_paid, 0) > {$eps}";
        $salesperson = "COALESCE(NULLIF(TRIM(u.full_name), ''), NULLIF(TRIM(u.username), ''), 'Unassigned')";
        $lineCogs = StockCostCalculation::costValueSqlExpression(
            'si.quantity',
            'COALESCE(p.last_cost_price, 0)',
            'uom',
        );

        DB::statement(<<<SQL
CREATE OR REPLACE VIEW v_sales_by_user AS
SELECT
    s.organization_id,
    {$saleDate} AS sale_date,
    s.branch_id,
    s.cashier_id,
    {$salesperson} AS salesperson,
    s.channel,
    COUNT(DISTINCT s.id) AS order_count,
    COUNT(DISTINCT CASE WHEN {$hasCollection} THEN s.id END) AS collected_order_count,
    COUNT(DISTINCT CASE WHEN {$hasBalance} THEN s.id END) AS unpaid_order_count,
    SUM(s.order_total) AS gross_sales,
    SUM(s.total_vat) AS total_vat,
    SUM(s.order_total - s.total_vat) AS net_sales,
    SUM({$paidAgainst}) AS amount_collected,
    SUM(CASE WHEN {$fullyPaid} THEN s.order_total ELSE 0 END) AS fully_paid_sales,
    SUM({$outstanding}) AS unpaid_sales,
    SUM({$outstanding}) AS outstanding_balance,
    SUM(COALESCE(sale_cogs.total_cost, 0)) AS cogs,
    SUM(s.order_total) - SUM(COALESCE(sale_cogs.total_cost, 0)) AS gross_profit
FROM sales s
LEFT JOIN users u ON u.id = s.cashier_id
LEFT JOIN LATERAL (
    SELECT SUM({$lineCogs}) AS total_cost
    FROM sale_items si
    LEFT JOIN products p
        ON p.product_code = si.product_code
       AND p.organization_id = s.organization_id
    LEFT JOIN uoms uom ON uom.id = p.unit_id
    WHERE si.sale_id = s.id
) sale_cogs ON TRUE
WHERE {$statuses}
  AND s.archived = 0
  AND {$legacy}
GROUP BY
    s.organization_id,
    {$saleDate},
    s.branch_id,
    s.cashier_id,
    {$salesperson},
    s.channel
SQL);
    }

    protected function rebuildKraReplayView(string $saleDateExpression): void
    {
        DB::statement(<<<SQL
CREATE OR REPLACE VIEW v_kra_receipts_replay AS
SELECT
    receipts.kra_response_id,
    receipts.sale_id,
    receipts.order_no,
    receipts.sale_order_num,
    receipts.pos_order_num,
    receipts.customer_name,
    receipts.receipt_date,
    receipts.receipt_at,
    receipts.invoice_number,
    receipts.serial_number,
    receipts.signature_link,
    receipts.receipt_signature,
    receipts.kra_timestamp,
    receipts.status,
    receipts.error_message,
    receipts.request_payload,
    receipts.response_payload,
    receipts.document_type,
    receipts.relevant_invoice_number,
    receipts.cashier_id,
    receipts.cashier_name,
    receipts.branch_id,
    receipts.branch_name,
    receipts.channel,
    receipts.sale_order_total,
    receipts.sale_total_vat,
    receipts.amount_paid,
    receipts.order_total,
    receipts.total_vat,
    sale.organization_id,
    {$saleDateExpression} AS sale_date,
    CASE
        WHEN LOWER(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(receipts.request_payload, '$.is_test')), '')) IN ('true', '1')
          OR JSON_UNQUOTE(JSON_EXTRACT(receipts.request_payload, '$.sign_structure.SignType')) = '0'
        THEN 1
        ELSE 0
    END AS is_test,
    CASE
        WHEN JSON_UNQUOTE(JSON_EXTRACT(receipts.response_payload, '$.live_replay_status')) = 'processing'
        THEN 1
        ELSE 0
    END AS is_live_replay_in_progress
FROM v_kra_receipts receipts
INNER JOIN sales sale ON sale.id = receipts.sale_id
SQL);
    }

    protected function indexExists(string $table, string $index): bool
    {
        $database = DB::getDatabaseName();

        return (bool) DB::selectOne(
            'SELECT 1 FROM information_schema.statistics
             WHERE table_schema = ? AND table_name = ? AND index_name = ?
             LIMIT 1',
            [$database, $table, $index],
        );
    }

    protected function viewExists(string $view): bool
    {
        return (bool) DB::selectOne(
            'SELECT 1 FROM information_schema.views
             WHERE table_schema = ? AND table_name = ?
             LIMIT 1',
            [DB::getDatabaseName(), $view],
        );
    }

    protected function dropIndexIfExists(string $table, string $index): void
    {
        if ($this->indexExists($table, $index)) {
            DB::statement("DROP INDEX {$index} ON {$table}");
        }
    }
};
