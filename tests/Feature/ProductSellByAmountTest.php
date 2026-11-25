<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use App\Models\Uom;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class ProductSellByAmountTest extends TestCase
{
    use RefreshesErpDatabase;

    public function test_liquid_retail_product_can_enable_sell_by_amount(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);
        $uom = $this->createLiquidUom($user);
        $code = 'AMOUNT-'.uniqid();

        $response = $this->postJson('/api/v1/products', [
            'product_code' => $code,
            'product_name' => 'Refill perfume',
            'subcategory_id' => 1,
            'unit_id' => $uom->id,
            'unit_price' => 5000,
            'vat_id' => 1,
            'sell_on_retail' => true,
            'sell_by_amount' => true,
            'reorder_point' => 75,
        ])->assertCreated();

        $response->assertJsonPath('sell_by_amount', true);
        $this->assertDatabaseHas('products', [
            'product_code' => $code,
            'sell_by_amount' => true,
            'reorder_point' => 75,
        ]);
    }

    public function test_amount_sales_reject_non_liquid_uoms(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/products', [
            'product_code' => 'AMOUNT-KG-'.uniqid(),
            'product_name' => 'Retail flour',
            'subcategory_id' => 1,
            'unit_id' => 1,
            'unit_price' => 5000,
            'vat_id' => 1,
            'sell_on_retail' => true,
            'sell_by_amount' => true,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('sell_by_amount');
    }

    public function test_amount_sales_require_retail_enabled(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);
        $uom = $this->createLiquidUom($user);

        $this->postJson('/api/v1/products', [
            'product_code' => 'AMOUNT-WHOLESALE-'.uniqid(),
            'product_name' => 'Wholesale perfume',
            'subcategory_id' => 1,
            'unit_id' => $uom->id,
            'unit_price' => 5000,
            'vat_id' => 1,
            'sell_on_retail' => false,
            'sell_by_amount' => true,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('sell_by_amount');
    }

    private function createLiquidUom(User $user): Uom
    {
        return Uom::query()->create([
            'conversion_factor' => 150,
            'full_name' => 'Bottle',
            'measure_name' => 'ml',
            'small_packaging_label' => 'ml',
            'uom_type' => 'bottle',
            'organization_id' => $user->organization_id,
            'created_by' => $user->id,
        ]);
    }
}
