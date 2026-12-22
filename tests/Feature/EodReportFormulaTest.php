<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

/**
 * Locks End of Day summary maths to the same sale set (ORDTTL) and formulas
 * documented on TillReportMetrics / ReportController::eodReport.
 */
class EodReportFormulaTest extends TestCase
{
    use RefreshesErpDatabase;

    public function test_summary_gross_profit_and_average_sale_match_ordttl_sale_set(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $product = Product::query()
            ->with('unit')
            ->where('organization_id', $admin->organization_id)
            ->firstOrFail();

        $product->forceFill([
            'last_cost_price' => 100,
            'unit_price' => 250,
        ])->save();

        $today = now()->toDateString();

        $baseline = $this->getJson(
            '/api/v1/reports/eod-report?sale_date='.$today.'&cashier_id='.$admin->id,
        )->assertOk()->json('summary');

        $sale = Sale::create([
            'order_num' => 887701,
            'branch_id' => $admin->branch_id,
            'organization_id' => $admin->organization_id,
            'channel' => 'pos',
            'cashier_id' => $admin->id,
            'status' => 'completed',
            'payment_status' => 'paid',
            'order_total' => 500,
            'total_vat' => 0,
            'amount_paid' => 500,
            'cash' => 500,
            'archived' => 0,
            'completed_at' => now(),
            'effective_sale_date' => $today,
            'created_at' => now(),
        ]);

        SaleItem::create([
            'sale_id' => $sale->id,
            'product_code' => $product->product_code,
            'line_no' => 1,
            'item_code' => '1',
            'quantity' => 2,
            'uom' => $product->uom ?? 'PCS',
            'selling_price' => 250,
            'discount_given' => 0,
            'product_vat' => 0,
            'amount' => 500,
            'on_wholesale_retail' => 0,
        ]);

        $payload = $this->getJson(
            '/api/v1/reports/eod-report?sale_date='.$today.'&cashier_id='.$admin->id,
        )->assertOk()->json();

        $summary = $payload['summary'] ?? [];

        $grossSales = (float) ($summary['gross_sales'] ?? 0);
        $cogs = (float) ($summary['cogs'] ?? 0);
        $grossProfit = (float) ($summary['gross_profit'] ?? 0);
        $transactions = (int) ($summary['transactions'] ?? 0);
        $averageSale = (float) ($summary['average_sale_value'] ?? 0);
        $itemsSold = (float) ($summary['items_sold'] ?? 0);

        $this->assertEqualsWithDelta($grossSales - $cogs, $grossProfit, 0.02);
        $this->assertGreaterThan(0, $transactions);
        $this->assertEqualsWithDelta($grossSales / $transactions, $averageSale, 0.02);
        $this->assertEqualsWithDelta(
            (float) ($baseline['gross_sales'] ?? 0) + 500,
            $grossSales,
            0.02,
        );
        $this->assertEqualsWithDelta(
            (float) ($baseline['items_sold'] ?? 0) + 2,
            $itemsSold,
            0.02,
        );
        $this->assertGreaterThan(
            (float) ($baseline['cogs'] ?? 0),
            $cogs,
            'COGS must increase when a costed product is sold',
        );
    }

    public function test_expected_net_sales_follows_till_closing_formula(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $today = now()->toDateString();
        $payload = $this->getJson('/api/v1/reports/eod-report?sale_date='.$today)
            ->assertOk()
            ->json();

        $summary = $payload['summary'] ?? [];
        $expected = (float) ($summary['expected_net_sales'] ?? 0);

        $this->assertEqualsWithDelta(
            max(0, (float) ($summary['net_sales'] ?? 0) - (float) ($summary['spa_deposits_applied'] ?? 0))
                + (float) ($summary['paid_debtors'] ?? 0)
                + (float) ($summary['opening_float'] ?? 0)
                - (float) ($payload['total_expenses'] ?? 0)
                - (float) ($summary['cash_movements_out'] ?? 0)
                + (float) ($summary['cash_movements_in'] ?? 0),
            $expected,
            0.02,
        );
    }

    public function test_fully_paid_credit_sale_excluded_from_gross_and_items_sold(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $product = Product::query()
            ->where('organization_id', $admin->organization_id)
            ->firstOrFail();

        $today = now()->toDateString();

        $baseline = $this->getJson(
            '/api/v1/reports/eod-report?sale_date='.$today.'&cashier_id='.$admin->id,
        )->assertOk()->json('summary');

        Sale::create([
            'order_num' => 887702,
            'branch_id' => $admin->branch_id,
            'organization_id' => $admin->organization_id,
            'channel' => 'pos',
            'cashier_id' => $admin->id,
            'status' => 'completed',
            'payment_status' => 'paid',
            'is_credit_sale' => true,
            'order_total' => 9999,
            'total_vat' => 0,
            'amount_paid' => 9999,
            'archived' => 0,
            'completed_at' => now(),
            'effective_sale_date' => $today,
            'created_at' => now(),
        ]);

        SaleItem::create([
            'sale_id' => Sale::query()->where('order_num', 887702)->value('id'),
            'product_code' => $product->product_code,
            'line_no' => 1,
            'item_code' => '1',
            'quantity' => 99,
            'uom' => $product->uom ?? 'PCS',
            'selling_price' => 9999,
            'discount_given' => 0,
            'product_vat' => 0,
            'amount' => 9999,
            'on_wholesale_retail' => 0,
        ]);

        $after = $this->getJson(
            '/api/v1/reports/eod-report?sale_date='.$today.'&cashier_id='.$admin->id,
        )->assertOk()->json('summary');

        $this->assertEqualsWithDelta(
            (float) ($baseline['gross_sales'] ?? 0),
            (float) ($after['gross_sales'] ?? 0),
            0.02,
            'Fully paid credit invoices belong in DBTTL, not ORDTTL gross_sales',
        );
        $this->assertEqualsWithDelta(
            (float) ($baseline['items_sold'] ?? 0),
            (float) ($after['items_sold'] ?? 0),
            0.02,
            'items_sold must use the same ORDTTL filter as gross_sales',
        );
    }
}