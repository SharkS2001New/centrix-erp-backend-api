<?php

namespace Tests\Feature;

use App\Models\CurrentStock;
use App\Models\Organization;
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
            'sell_by_amount_quantity' => 3,
            'sell_by_amount_price' => 100,
        ])->assertCreated();

        $response->assertJsonPath('sell_by_amount', true);
        $response->assertJsonPath('sell_by_amount_quantity', '3.0000');
        $response->assertJsonPath('sell_by_amount_price', '100.00');
        $response->assertJsonPath('manage_stock', false);
        $response->assertJsonPath('unit_price', null);
        $this->getJson('/api/v1/products?fields=lean')
            ->assertOk()
            ->assertJsonFragment([
                'product_code' => $code,
                'sell_by_amount_quantity' => '3.0000',
                'sell_by_amount_price' => '100.00',
                'manage_stock' => false,
            ]);
        $this->assertDatabaseHas('products', [
            'product_code' => $code,
            'sell_by_amount' => true,
            'sell_by_amount_quantity' => 3,
            'sell_by_amount_price' => 100,
            'manage_stock' => false,
            'unit_price' => null,
            'last_selling_price' => null,
        ]);
    }

    public function test_amount_product_can_enable_stock_management(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);
        $uom = $this->createLiquidUom($user);

        $response = $this->postJson('/api/v1/products', [
            'product_code' => 'AMOUNT-STOCK-'.uniqid(),
            'product_name' => 'Tracked refill perfume',
            'subcategory_id' => 1,
            'unit_id' => $uom->id,
            'unit_price' => null,
            'vat_id' => 1,
            'sell_on_retail' => true,
            'sell_by_amount' => true,
            'sell_by_amount_quantity' => 3,
            'sell_by_amount_price' => 100,
            'manage_stock' => true,
        ])->assertCreated();

        $response->assertJsonPath('manage_stock', true);
        $code = $response->json('product_code');
        $this->assertDatabaseHas('products', [
            'product_code' => $code,
            'manage_stock' => true,
        ]);

        $this->putJson("/api/v1/products/{$code}", ['manage_stock' => false])
            ->assertOk()
            ->assertJsonPath('manage_stock', false);
    }

    public function test_regular_products_keep_stock_management_enabled(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);
        $uom = $this->createLiquidUom($user);

        $response = $this->postJson('/api/v1/products', [
            'product_code' => 'REGULAR-STOCK-'.uniqid(),
            'product_name' => 'Regular perfume',
            'subcategory_id' => 1,
            'unit_id' => $uom->id,
            'unit_price' => 500,
            'vat_id' => 1,
            'manage_stock' => false,
        ])->assertCreated()
            ->assertJsonPath('manage_stock', true);

        $this->assertDatabaseHas('products', [
            'product_code' => $response->json('product_code'),
            'manage_stock' => true,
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
            'sell_by_amount_quantity' => 3,
            'sell_by_amount_price' => 100,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('sell_by_amount');
    }

    public function test_amount_sales_allow_a_liquid_base_unit_without_packaging(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);
        $uom = Uom::query()->create([
            'conversion_factor' => 1,
            'full_name' => 'Millilitre',
            'measure_name' => 'ml',
            'small_packaging_label' => 'ml',
            'uom_type' => 'liquid',
            'organization_id' => $user->organization_id,
            'created_by' => $user->id,
        ]);

        $this->postJson('/api/v1/products', [
            'product_code' => 'AMOUNT-BASE-'.uniqid(),
            'product_name' => 'Refill perfume',
            'subcategory_id' => 1,
            'unit_id' => $uom->id,
            'unit_price' => null,
            'vat_id' => 1,
            'sell_on_retail' => true,
            'sell_by_amount' => true,
            'sell_by_amount_quantity' => 3,
            'sell_by_amount_price' => 100,
        ])->assertCreated()
            ->assertJsonPath('unit_price', null);
    }

    public function test_products_without_amount_sales_still_require_a_selling_price(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);
        $uom = $this->createLiquidUom($user);

        $this->postJson('/api/v1/products', [
            'product_code' => 'NO-PRICE-'.uniqid(),
            'product_name' => 'Regular perfume',
            'subcategory_id' => 1,
            'unit_id' => $uom->id,
            'unit_price' => null,
            'vat_id' => 1,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('unit_price');
    }

    public function test_amount_only_product_can_be_created_sold_and_filtered_without_retail_flag(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);
        $uom = $this->createLiquidUom($user);
        $code = 'AMOUNT-ONLY-'.uniqid();

        $this->postJson('/api/v1/products', [
            'product_code' => $code,
            'product_name' => 'Amount-only perfume',
            'subcategory_id' => 1,
            'unit_id' => $uom->id,
            'unit_price' => null,
            'vat_id' => 1,
            'sell_on_retail' => false,
            'sell_by_amount' => true,
            'sell_by_amount_quantity' => 3,
            'sell_by_amount_price' => 100,
            'branch_id' => $user->branch_id,
            'manage_stock' => true,
        ])->assertCreated()
            ->assertJsonPath('sell_on_retail', false)
            ->assertJsonPath('sell_by_amount', true)
            ->assertJsonPath('manage_stock', true);

        $this->putJson("/api/v1/products/{$code}", [
            'sell_on_retail' => false,
            'sell_by_amount' => true,
            'sell_by_amount_quantity' => 3,
            'sell_by_amount_price' => 100,
        ])->assertOk()
            ->assertJsonPath('sell_on_retail', false)
            ->assertJsonPath('sell_by_amount', true);

        $this->getJson('/api/v1/products?pricing=retail&fields=lean')
            ->assertOk()
            ->assertJsonFragment(['product_code' => $code]);
        $this->getJson('/api/v1/products?pricing=wholesale&fields=lean')
            ->assertOk()
            ->assertJsonMissing(['product_code' => $code]);

        $organization = Organization::query()->findOrFail($user->organization_id);
        $settings = $organization->module_settings ?? [];
        $settings['sales']['retail_shop_wholesale_store_stock'] = true;
        $organization->update(['module_settings' => $settings]);
        CurrentStock::query()->updateOrCreate(
            [
                'product_code' => $code,
                'branch_id' => $user->branch_id,
            ],
            ['shop_quantity' => 10, 'store_quantity' => 0],
        );

        $cart = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $user->branch_id,
        ])->assertCreated()->json();

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
            'product_code' => $code,
            'quantity' => 3,
            'on_wholesale_retail' => true,
        ])->assertCreated()
            ->assertJsonPath('lines.0.amount', 100);

        $sale = $this->postJson("/api/v1/sales/carts/{$cart['id']}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
        ])->assertCreated()
            ->assertJsonPath('items.0.amount', 100)
            ->json();

        $this->assertDatabaseHas('sale_items', [
            'sale_id' => $sale['id'],
            'product_code' => $code,
            'on_wholesale_retail' => 1,
            'amount' => 100,
        ]);
        $this->assertDatabaseHas('current_stock', [
            'product_code' => $code,
            'branch_id' => $user->branch_id,
            'shop_quantity' => 7,
            'store_quantity' => 0,
        ]);
    }

    public function test_amount_sales_require_a_reference_quantity_and_price(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);
        $uom = $this->createLiquidUom($user);

        $this->postJson('/api/v1/products', [
            'product_code' => 'AMOUNT-NO-REFERENCE-'.uniqid(),
            'product_name' => 'Refill perfume',
            'subcategory_id' => 1,
            'unit_id' => $uom->id,
            'unit_price' => 5000,
            'vat_id' => 1,
            'sell_on_retail' => true,
            'sell_by_amount' => true,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('sell_by_amount_quantity');

        $this->postJson('/api/v1/products', [
            'product_code' => 'AMOUNT-NO-PRICE-'.uniqid(),
            'product_name' => 'Refill perfume',
            'subcategory_id' => 1,
            'unit_id' => $uom->id,
            'unit_price' => 5000,
            'vat_id' => 1,
            'sell_on_retail' => true,
            'sell_by_amount' => true,
            'sell_by_amount_quantity' => 3,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('sell_by_amount_price');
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
