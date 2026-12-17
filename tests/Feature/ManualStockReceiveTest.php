<?php

namespace Tests\Feature;

use App\Models\CurrentStock;
use App\Models\Organization;
use App\Models\Product;
use App\Models\StockReceipt;
use App\Models\User;
use App\Services\Catalog\ProductStyleCatalogueService;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class ManualStockReceiveTest extends TestCase
{
    use RefreshesErpDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($this->user);
    }

    public function test_manual_receive_allows_multiple_products_on_one_receipt_ref(): void
    {
        $organization = Organization::query()->findOrFail($this->user->organization_id);
        $settings = $organization->module_settings ?? [];
        $settings['sales']['allow_sell_from_shop'] = true;
        $settings['sales']['allow_sell_from_store'] = true;
        $settings['sales']['retail_shop_wholesale_store_stock'] = true;
        $organization->update([
            'deployment_profile' => 'wholesale_retail',
            'module_settings' => $settings,
        ]);

        $products = Product::query()->limit(2)->get();
        $this->assertGreaterThanOrEqual(2, $products->count(), 'Need at least two products in demo data');

        $receiptRef = 'GRN-MULTI-TEST-001';

        foreach ($products as $index => $product) {
            CurrentStock::query()->updateOrCreate(
                ['product_code' => $product->product_code, 'branch_id' => $this->user->branch_id],
                ['shop_quantity' => 0, 'store_quantity' => 0],
            );
            $this->postJson('/api/v1/inventory/receive', [
                'product_code' => $product->product_code,
                'branch_id' => $this->user->branch_id,
                'units_received' => 5 + $index,
                'cost_price' => 100,
                'stock_location' => 'store',
                'invoice_number' => $receiptRef,
            ])->assertCreated();
        }

        $rows = StockReceipt::query()
            ->where('organization_id', $this->user->organization_id)
            ->where('invoice_number', $receiptRef)
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $rows);
        $this->assertEqualsCanonicalizing(
            $products->pluck('product_code')->all(),
            $rows->pluck('product_code')->all(),
        );

        foreach ($products as $index => $product) {
            $stock = CurrentStock::query()
                ->where('product_code', $product->product_code)
                ->where('branch_id', $this->user->branch_id)
                ->firstOrFail();
            $this->assertSame(0.0, (float) $stock->shop_quantity);
            $this->assertSame((float) (5 + $index), (float) $stock->store_quantity);

            $this->assertSame(
                100.0,
                (float) Product::query()
                    ->where('organization_id', $this->user->organization_id)
                    ->where('product_code', $product->product_code)
                    ->value('last_cost_price'),
            );
        }
    }

    public function test_manual_receive_updates_stock_valuation_cost(): void
    {
        $product = Product::query()->firstOrFail();
        $product->update(['last_cost_price' => 10]);

        $this->postJson('/api/v1/inventory/receive', [
            'product_code' => $product->product_code,
            'branch_id' => $this->user->branch_id,
            'units_received' => 3,
            'cost_price' => 55.5,
            'stock_location' => 'store',
            'invoice_number' => 'GRN-COST-TEST-001',
        ])->assertCreated();

        $this->assertSame(
            55.5,
            (float) $product->fresh()->last_cost_price,
        );

        $valuation = DB::table('v_stock_valuation')
            ->where('organization_id', $this->user->organization_id)
            ->where('branch_id', $this->user->branch_id)
            ->where('product_code', $product->product_code)
            ->first();

        $this->assertNotNull($valuation);
        $this->assertSame(55.5, (float) $valuation->last_cost_price);
    }

    public function test_manual_receive_keeps_size_sku_balances_independent(): void
    {
        $organization = Organization::query()->findOrFail($this->user->organization_id);
        $organization->product_catalogue_mode = ProductStyleCatalogueService::MODE_STYLE_SIZE;
        $organization->save();

        $products = Product::query()
            ->where('organization_id', $this->user->organization_id)
            ->where('manage_stock', true)
            ->limit(2)
            ->get();
        $this->assertCount(2, $products);

        $styleCode = 'RECEIVE-SIZE-'.strtoupper(uniqid());
        foreach ($products->values() as $index => $product) {
            $product->forceFill([
                'style_code' => $styleCode,
                'size_label' => $index === 0 ? 'S' : 'M',
            ])->save();
            CurrentStock::query()->updateOrCreate(
                ['product_code' => $product->product_code, 'branch_id' => $this->user->branch_id],
                ['shop_quantity' => 1 + $index, 'store_quantity' => 5 + $index],
            );

            $this->postJson('/api/v1/inventory/receive', [
                'product_code' => $product->product_code,
                'branch_id' => $this->user->branch_id,
                'units_received' => 4 + $index,
                'cost_price' => 100,
                'stock_location' => 'shop',
                'invoice_number' => 'GRN-SIZE-'.uniqid(),
            ])->assertCreated();
        }

        foreach ($products->values() as $index => $product) {
            $stock = CurrentStock::query()
                ->where('product_code', $product->product_code)
                ->where('branch_id', $this->user->branch_id)
                ->firstOrFail();
            $this->assertSame((float) (5 + 2 * $index), (float) $stock->shop_quantity);
            $this->assertSame((float) (5 + $index), (float) $stock->store_quantity);
        }

        $catalogProducts = $this->getJson('/api/v1/products?'.http_build_query([
            'product_codes' => $products->pluck('product_code')->implode(','),
            'branch_id' => $this->user->branch_id,
            'per_page' => 2,
            'fields' => 'lean',
            'include_out_of_stock' => 1,
        ]))
            ->assertOk()
            ->json('data');
        $catalogByCode = collect($catalogProducts)->keyBy('product_code');

        foreach ($products->values() as $index => $product) {
            $catalogProduct = $catalogByCode->get($product->product_code);
            $this->assertNotNull($catalogProduct);
            $this->assertSame((float) (5 + 2 * $index), (float) $catalogProduct['stock_available_shop']);
            $this->assertSame((float) (5 + $index), (float) $catalogProduct['stock_available_store']);
        }
    }
}
