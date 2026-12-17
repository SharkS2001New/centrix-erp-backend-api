<?php

namespace Tests\Feature;

use App\Models\CurrentStock;
use App\Models\Organization;
use App\Models\Product;
use App\Models\StockReceipt;
use App\Models\User;
use App\Services\Erp\ErpContext;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class StockAdjustTest extends TestCase
{
    use RefreshesErpDatabase;

    protected User $user;

    protected string $productCode;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::where('username', 'admin')->firstOrFail();
        $this->productCode = Product::first()->product_code;
        Sanctum::actingAs($this->user);
    }

    public function test_positive_adjustment_increases_shop_stock(): void
    {
        $before = $this->onHandShop();

        $this->postJson('/api/v1/inventory/adjust', [
            'branch_id' => $this->user->branch_id,
            'product_code' => $this->productCode,
            'stock_location' => 'shop',
            'quantity_change' => 6,
            'notes' => 'Found extra units on shelf',
        ])->assertCreated();

        $this->assertDatabaseHas('inventory_transactions', [
            'product_code' => $this->productCode,
            'transaction_type' => 'ADJUSTMENT',
            'reference_type' => 'adjustment',
            'quantity_change' => 6,
        ]);

        $this->assertEquals($before + 6, $this->onHandShop());
    }

    public function test_store_adjustment_changes_store_and_leaves_shop_unchanged(): void
    {
        $organization = Organization::query()->findOrFail($this->user->organization_id);
        $settings = is_array($organization->module_settings) ? $organization->module_settings : [];
        $settings['sales']['allow_sell_from_shop'] = true;
        $settings['sales']['allow_sell_from_store'] = true;
        $settings['sales']['retail_shop_wholesale_store_stock'] = true;
        $organization->update([
            'deployment_profile' => 'wholesale_retail',
            'module_settings' => $settings,
        ]);

        CurrentStock::query()->updateOrCreate(
            ['product_code' => $this->productCode, 'branch_id' => $this->user->branch_id],
            ['shop_quantity' => 11, 'store_quantity' => 4],
        );

        $this->postJson('/api/v1/inventory/adjust', [
            'branch_id' => $this->user->branch_id,
            'product_code' => $this->productCode,
            'stock_location' => 'store',
            'quantity_change' => 6,
            'notes' => 'Store count correction',
        ])->assertCreated();

        $stock = CurrentStock::query()
            ->where('product_code', $this->productCode)
            ->where('branch_id', $this->user->branch_id)
            ->firstOrFail();
        $this->assertEquals(11.0, (float) $stock->shop_quantity);
        $this->assertEquals(10.0, (float) $stock->store_quantity);
    }

    public function test_negative_adjustment_decreases_shop_stock(): void
    {
        $before = $this->onHandShop();

        $this->postJson('/api/v1/inventory/adjust', [
            'branch_id' => $this->user->branch_id,
            'product_code' => $this->productCode,
            'stock_location' => 'shop',
            'quantity_change' => -2,
            'notes' => 'Miscounted during intake',
        ])->assertCreated();

        $this->assertEquals($before - 2, $this->onHandShop());
    }

    public function test_negative_adjustment_reduction_does_not_require_matching_entered_batch(): void
    {
        $org = Organization::findOrFail((int) $this->user->organization_id);
        $settings = is_array($org->module_settings) ? $org->module_settings : [];
        $inventory = is_array($settings['inventory'] ?? null) ? $settings['inventory'] : [];
        $inventory['enable_receive_batch_tracking'] = true;
        $settings['inventory'] = $inventory;
        $org->forceFill(['module_settings' => $settings])->save();
        app(ErpContext::class)->forgetOrganizationCache((int) $org->id);

        $product = Product::query()
            ->where('organization_id', $this->user->organization_id)
            ->where('product_code', $this->productCode)
            ->firstOrFail();
        $product->update(['track_batch_expiry' => true]);

        $this->postJson('/api/v1/inventory/receive', [
            'branch_id' => $this->user->branch_id,
            'product_code' => $this->productCode,
            'units_received' => 3,
            'cost_price' => 100,
            'stock_location' => 'shop',
            'invoice_number' => 'LOT-ADJ-TEST',
            'batch_no' => 'LOT-A',
            'expiry_date' => '2027-06-30',
        ])->assertCreated();

        $before = $this->onHandShop();

        $this->postJson('/api/v1/inventory/adjust', [
            'branch_id' => $this->user->branch_id,
            'product_code' => $this->productCode,
            'stock_location' => 'shop',
            'quantity_change' => -1,
            'notes' => 'Product edit reconciliation',
            'batch_no' => '00100',
            'expiry_date' => '2026-06-11',
        ])->assertCreated();

        $this->assertEquals($before - 1, $this->onHandShop());
        $this->assertTrue(StockReceipt::where('batch_no', 'LOT-A')->exists());
    }

    protected function onHandShop(): float
    {
        return (float) CurrentStock::where('product_code', $this->productCode)
            ->where('branch_id', $this->user->branch_id)
            ->value('shop_quantity');
    }
}
