<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\StockReservation;
use App\Models\User;
use App\Models\CurrentStock;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class StockValuationSummaryTest extends TestCase
{
    use RefreshesErpDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($this->user);
    }

    public function test_inventory_valuation_summary_totals_are_consistent(): void
    {
        $response = $this->getJson('/api/v1/reports/inventory-valuation-summary?branch_id='.$this->user->branch_id)
            ->assertOk()
            ->assertJsonStructure(['shop_value', 'store_value', 'value', 'branch_id']);

        $shop = (float) $response->json('shop_value');
        $store = (float) $response->json('store_value');
        $total = (float) $response->json('value');

        $this->assertSame(round($shop + $store, 2), $total);
        $this->assertArrayHasKey('cost_value', $response->json());
    }

    public function test_inventory_valuation_summary_uses_selling_price_for_stock_value(): void
    {
        $product = Product::query()->with('unit')->firstOrFail();
        $branchId = (int) $this->user->branch_id;

        $this->isolateBranchStock($branchId);

        $product->unit?->update(['conversion_factor' => 1]);
        $product->update(['last_cost_price' => 80, 'unit_price' => 120]);

        CurrentStock::query()->updateOrCreate(
            [
                'product_code' => $product->product_code,
                'branch_id' => $branchId,
            ],
            [
                'shop_quantity' => 10,
                'store_quantity' => 5,
            ],
        );

        $response = $this->getJson('/api/v1/reports/inventory-valuation-summary?branch_id='.$branchId)
            ->assertOk();

        $this->assertSame(1200.0, (float) $response->json('shop_value'));
        $this->assertSame(600.0, (float) $response->json('store_value'));
        $this->assertSame(1800.0, (float) $response->json('value'));
        $this->assertSame(800.0, (float) $response->json('shop_cost_value'));
        $this->assertSame(400.0, (float) $response->json('store_cost_value'));
        $this->assertSame(1200.0, (float) $response->json('cost_value'));
    }

    public function test_stock_on_hand_includes_available_after_reservations(): void
    {
        $product = Product::query()->firstOrFail();
        $product->update(['track_imei' => true]);
        $branchId = (int) $this->user->branch_id;

        CurrentStock::query()->updateOrCreate(
            [
                'product_code' => $product->product_code,
                'branch_id' => $branchId,
            ],
            [
                'shop_quantity' => 40,
                'store_quantity' => 100,
            ],
        );

        StockReservation::query()->create([
            'branch_id' => $branchId,
            'product_code' => $product->product_code,
            'stock_location' => 'store',
            'quantity' => 10,
            'reserved_by' => $this->user->id,
            'released_at' => null,
            'expires_at' => now()->addHour(),
        ]);

        $row = $this->getJson(
            '/api/v1/reports/stock-on-hand?branch_id='.$branchId.'&product_code='.$product->product_code,
        )->json('data.0');

        $this->assertNotNull($row);
        $this->assertSame(100.0, (float) $row['store_quantity']);
        $this->assertSame(10.0, (float) $row['reserved_store_quantity']);
        $this->assertSame(90.0, (float) $row['available_store_quantity']);
        $this->assertSame(40.0, (float) $row['available_shop_quantity']);
        $this->assertSame(1, (int) $row['track_imei']);
    }

    public function test_stock_on_hand_includes_effective_unit_cost(): void
    {
        $product = Product::query()->firstOrFail();
        $product->update(['last_cost_price' => 33]);

        $response = $this->getJson(
            '/api/v1/reports/stock-on-hand?branch_id='.$this->user->branch_id.'&product_code='.$product->product_code,
        );

        $row = collect($response->json('data'))->firstWhere('product_code', $product->product_code);
        $this->assertNotNull($row);
        $this->assertSame(33.0, (float) $row['effective_unit_cost']);
    }

    public function test_stock_on_hand_summary_returns_cost_intermediary_and_retail_values(): void
    {
        $this->setSalesRepStockEnabled(true);
        $product = Product::query()->with('unit')->firstOrFail();
        $branchId = (int) $this->user->branch_id;
        $this->isolateBranchStock($branchId);

        $product->unit?->update(['conversion_factor' => 2]);
        $product->update([
            'last_cost_price' => 80,
            'intermediary_wholesale_price' => 100,
            'unit_price' => 120,
        ]);
        CurrentStock::query()->updateOrCreate(
            ['product_code' => $product->product_code, 'branch_id' => $branchId],
            ['shop_quantity' => 20, 'store_quantity' => 10],
        );

        $summary = $this->getJson(
            '/api/v1/reports/stock-on-hand?branch_id='.$branchId.'&summary_only=1',
        )->assertOk()->json('summary');

        $this->assertSame(1200.0, (float) $summary['total_cost_value']);
        $this->assertSame(1500.0, (float) $summary['total_intermediary_value']);
        $this->assertSame(1800.0, (float) $summary['total_retail_value']);

        $shopSummary = $this->getJson(
            '/api/v1/reports/stock-on-hand?branch_id='.$branchId.'&location=shop&summary_only=1',
        )->assertOk()->json('summary');
        $this->assertSame(800.0, (float) $shopSummary['total_cost_value']);
        $this->assertSame(1000.0, (float) $shopSummary['total_intermediary_value']);
        $this->assertSame(1200.0, (float) $shopSummary['total_retail_value']);

        $storeSummary = $this->getJson(
            '/api/v1/reports/stock-on-hand?branch_id='.$branchId.'&location=store&summary_only=1',
        )->assertOk()->json('summary');
        $this->assertSame(400.0, (float) $storeSummary['total_cost_value']);
        $this->assertSame(500.0, (float) $storeSummary['total_intermediary_value']);
        $this->assertSame(600.0, (float) $storeSummary['total_retail_value']);
    }

    public function test_stock_on_hand_summary_hides_intermediary_values_when_distribution_is_disabled(): void
    {
        $this->setSalesRepStockEnabled(false);

        $summary = $this->getJson(
            '/api/v1/reports/stock-on-hand?branch_id='.$this->user->branch_id.'&summary_only=1',
        )->assertOk()->json('summary');

        foreach ([
            'shop_intermediary_value',
            'store_intermediary_value',
            'total_intermediary_value',
            'intermediary_value',
        ] as $key) {
            $this->assertArrayNotHasKey($key, $summary);
        }
        $this->assertArrayHasKey('total_cost_value', $summary);
        $this->assertArrayHasKey('total_retail_value', $summary);
    }

    public function test_receive_updates_catalogue_cost_used_by_valuation(): void
    {
        $product = Product::query()->firstOrFail();
        $branchId = (int) $this->user->branch_id;

        $product->update(['last_cost_price' => null]);

        $this->postJson('/api/v1/inventory/receive', [
            'product_code' => $product->product_code,
            'branch_id' => $branchId,
            'units_received' => 2,
            'cost_price' => 80,
            'stock_location' => 'shop',
            'invoice_number' => 'GRN-VAL-SUMMARY-001',
        ])->assertCreated();

        $row = $this->getJson(
            '/api/v1/reports/stock-on-hand?branch_id='.$branchId.'&product_code='.$product->product_code,
        )->json('data.0');

        $this->assertNotNull($row);
        $this->assertSame(80.0, (float) $row['effective_unit_cost']);
        $this->assertSame(80.0, (float) $product->fresh()->last_cost_price);
    }

    public function test_explicit_zero_catalogue_cost_ignores_receipt_for_valuation(): void
    {
        $product = Product::query()->firstOrFail();
        $branchId = (int) $this->user->branch_id;

        $this->postJson('/api/v1/inventory/receive', [
            'product_code' => $product->product_code,
            'branch_id' => $branchId,
            'units_received' => 2,
            'cost_price' => 80,
            'stock_location' => 'shop',
            'invoice_number' => 'GRN-VAL-SUMMARY-ZERO',
        ])->assertCreated();

        $product->update(['last_cost_price' => 0]);

        $row = $this->getJson(
            '/api/v1/reports/stock-on-hand?branch_id='.$branchId.'&product_code='.$product->product_code,
        )->json('data.0');

        $this->assertNotNull($row);
        $this->assertSame(0.0, (float) $row['effective_unit_cost']);
        $this->assertSame(0.0, (float) $row['shop_cost_value']);
    }

    public function test_inventory_valuation_summary_uses_uom_conversion_factor(): void
    {
        $product = Product::query()->with('unit')->firstOrFail();
        $branchId = (int) $this->user->branch_id;

        $this->isolateBranchStock($branchId);

        $product->unit?->update(['conversion_factor' => 24]);
        $product->update(['last_cost_price' => 1200, 'unit_price' => 1500]);

        CurrentStock::query()->updateOrCreate(
            [
                'product_code' => $product->product_code,
                'branch_id' => $branchId,
            ],
            [
                'shop_quantity' => 48,
                'store_quantity' => 0,
            ],
        );

        $response = $this->getJson('/api/v1/reports/inventory-valuation-summary?branch_id='.$branchId)
            ->assertOk();

        $row = $this->getJson(
            '/api/v1/reports/stock-on-hand?branch_id='.$branchId.'&product_code='.$product->product_code,
        )->json('data.0');

        $this->assertNotNull($row);
        $this->assertSame(2400.0, (float) $row['shop_cost_value']);
        $this->assertSame(2400.0, (float) $row['total_cost_value']);
        $this->assertSame(3000.0, (float) $response->json('shop_value'));
        $this->assertSame(2400.0, (float) $response->json('shop_cost_value'));
    }

    public function test_stock_on_hand_cost_uses_available_qty_not_reserved(): void
    {
        $product = Product::query()->with('unit')->firstOrFail();
        $branchId = (int) $this->user->branch_id;

        $product->unit?->update(['conversion_factor' => 1]);
        $product->update(['last_cost_price' => 100, 'unit_price' => 150]);

        CurrentStock::query()->updateOrCreate(
            [
                'product_code' => $product->product_code,
                'branch_id' => $branchId,
            ],
            [
                'shop_quantity' => 0,
                'store_quantity' => 50,
            ],
        );

        StockReservation::query()->create([
            'branch_id' => $branchId,
            'product_code' => $product->product_code,
            'stock_location' => 'store',
            'quantity' => 50,
            'reserved_by' => $this->user->id,
            'released_at' => null,
            'expires_at' => now()->addHour(),
        ]);

        $row = $this->getJson(
            '/api/v1/reports/stock-on-hand?branch_id='.$branchId.'&product_code='.$product->product_code,
        )->json('data.0');

        $this->assertNotNull($row);
        $this->assertSame(50.0, (float) $row['store_quantity']);
        $this->assertSame(0.0, (float) $row['available_store_quantity']);
        $this->assertSame(0.0, (float) $row['store_cost_value']);
        $this->assertSame(0.0, (float) $row['total_cost_value']);
    }

    public function test_stock_on_hand_cost_scales_with_partial_reservation(): void
    {
        $product = Product::query()->with('unit')->firstOrFail();
        $branchId = (int) $this->user->branch_id;

        $product->unit?->update(['conversion_factor' => 1]);
        $product->update(['last_cost_price' => 100]);

        CurrentStock::query()->updateOrCreate(
            [
                'product_code' => $product->product_code,
                'branch_id' => $branchId,
            ],
            [
                'shop_quantity' => 0,
                'store_quantity' => 40,
            ],
        );

        StockReservation::query()->create([
            'branch_id' => $branchId,
            'product_code' => $product->product_code,
            'stock_location' => 'store',
            'quantity' => 10,
            'reserved_by' => $this->user->id,
            'released_at' => null,
            'expires_at' => now()->addHour(),
        ]);

        $row = $this->getJson(
            '/api/v1/reports/stock-on-hand?branch_id='.$branchId.'&product_code='.$product->product_code,
        )->json('data.0');

        $this->assertNotNull($row);
        $this->assertSame(30.0, (float) $row['available_store_quantity']);
        $this->assertSame(3000.0, (float) $row['store_cost_value']);
    }

    public function test_stock_valuation_report_shows_available_qty_and_available_value(): void
    {
        $product = Product::query()->with('unit')->firstOrFail();
        $branchId = (int) $this->user->branch_id;
        $factor = max(1.0, (float) ($product->unit?->conversion_factor ?? 1));

        $product->update(['last_cost_price' => 100]);

        CurrentStock::query()->updateOrCreate(
            [
                'product_code' => $product->product_code,
                'branch_id' => $branchId,
            ],
            [
                'shop_quantity' => 0,
                'store_quantity' => 207,
            ],
        );

        StockReservation::query()->create([
            'branch_id' => $branchId,
            'product_code' => $product->product_code,
            'stock_location' => 'store',
            'quantity' => 10,
            'reserved_by' => $this->user->id,
            'released_at' => null,
            'expires_at' => now()->addHour(),
        ]);

        $row = collect(
            $this->getJson(
                '/api/v1/reports/stock-valuation?branch_id='.$branchId.'&q='.$product->product_code,
            )->assertOk()->json('data'),
        )->firstWhere('product_code', $product->product_code);

        $this->assertNotNull($row);
        $this->assertSame(197.0, (float) $row['store_quantity']);
        $this->assertSame(197.0, (float) $row['store_qty']);
        $this->assertSame(207.0, (float) $row['store_on_hand']);
        // Value follows live available stock (not physical on-hand).
        $this->assertEqualsWithDelta((197 / $factor) * 100, (float) $row['cost_value'], 0.01);
        $this->assertEqualsWithDelta((197 / $factor) * 100, (float) $row['stock_value'], 0.01);
    }

    public function test_inventory_valuation_summary_uses_available_qty_for_cost(): void
    {
        $product = Product::query()->with('unit')->firstOrFail();
        $branchId = (int) $this->user->branch_id;

        $this->isolateBranchStock($branchId);

        $product->unit?->update(['conversion_factor' => 1]);
        $product->update(['last_cost_price' => 80, 'unit_price' => 120]);

        CurrentStock::query()->updateOrCreate(
            [
                'product_code' => $product->product_code,
                'branch_id' => $branchId,
            ],
            [
                'shop_quantity' => 10,
                'store_quantity' => 5,
            ],
        );

        StockReservation::query()->create([
            'branch_id' => $branchId,
            'product_code' => $product->product_code,
            'stock_location' => 'shop',
            'quantity' => 4,
            'reserved_by' => $this->user->id,
            'released_at' => null,
            'expires_at' => now()->addHour(),
        ]);

        $response = $this->getJson('/api/v1/reports/inventory-valuation-summary?branch_id='.$branchId)
            ->assertOk();

        // Available: shop 6, store 5 → retail 6*120 + 5*120; cost 6*80 + 5*80
        $this->assertSame(720.0, (float) $response->json('shop_value'));
        $this->assertSame(600.0, (float) $response->json('store_value'));
        $this->assertSame(1320.0, (float) $response->json('value'));
        $this->assertSame(480.0, (float) $response->json('shop_cost_value'));
        $this->assertSame(400.0, (float) $response->json('store_cost_value'));
        $this->assertSame(880.0, (float) $response->json('cost_value'));
    }

    protected function isolateBranchStock(int $branchId): void
    {
        CurrentStock::query()
            ->where('branch_id', $branchId)
            ->update([
                'shop_quantity' => 0,
                'store_quantity' => 0,
            ]);

        StockReservation::query()
            ->where('branch_id', $branchId)
            ->whereNull('released_at')
            ->update(['released_at' => now()]);
    }

    private function setSalesRepStockEnabled(bool $enabled): void
    {
        $organization = $this->user->organization;
        $settings = $organization->module_settings ?? [];
        $settings['sales']['sales_rep_stock_enabled'] = $enabled;
        $organization->update(['module_settings' => $settings]);
    }
}
