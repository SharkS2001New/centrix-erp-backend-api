<?php

namespace Tests\Feature;

use App\Models\CurrentStock;
use App\Models\Organization;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockReservation;
use App\Models\SystemSetting;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class SplitShopStoreSaleStockTest extends TestCase
{
    use RefreshesErpDatabase;

    protected User $user;

    protected string $productCode;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::where('username', 'admin')->firstOrFail();
        $this->productCode = (string) Product::query()->value('product_code');
        Sanctum::actingAs($this->user);

        SystemSetting::query()
            ->where('organization_id', $this->user->organization_id)
            ->update(['allow_below_stock' => 0]);

        $org = Organization::findOrFail($this->user->organization_id);
        $settings = $org->module_settings ?? [];
        $settings['sales'] = array_merge($settings['sales'] ?? [], [
            'enable_retail_pricing' => true,
            'retail_shop_wholesale_store_stock' => true,
            'allow_sell_from_shop' => false,
            'allow_sell_from_store' => false,
            'stock_deduct_on' => [
                'pos' => 'order_created',
                'mobile' => 'order_created',
                'backend' => 'order_created',
            ],
        ]);
        $org->update(['module_settings' => $settings]);

        Product::query()->where('product_code', $this->productCode)->update([
            'sell_on_retail' => 1,
            'manage_stock' => 1,
        ]);
    }

    protected function setBranchStock(float $shop, float $store): void
    {
        CurrentStock::query()->updateOrCreate(
            [
                'product_code' => $this->productCode,
                'branch_id' => $this->user->branch_id,
            ],
            [
                'shop_quantity' => $shop,
                'store_quantity' => $store,
            ],
        );

        StockReservation::query()
            ->where('product_code', $this->productCode)
            ->where('branch_id', $this->user->branch_id)
            ->whereNull('released_at')
            ->update(['released_at' => now()]);
    }

    protected function openCart(string $channel = 'backend'): int
    {
        return (int) $this->postJson('/api/v1/sales/carts', [
            'channel' => $channel,
            'branch_id' => $this->user->branch_id,
        ])->assertCreated()->json('id');
    }

    public function test_sales_payload_exposes_shop_and_store_sellable_qty_separately(): void
    {
        $this->setBranchStock(10, 10);

        $payload = $this->getJson('/api/v1/products/'.$this->productCode.'?sales_stock=1&branch_id='.$this->user->branch_id)
            ->assertOk()
            ->json();
        $data = $payload['data'] ?? $payload;

        $this->assertEquals(10.0, (float) $data['stock_on_hand_shop']);
        $this->assertEquals(10.0, (float) $data['stock_on_hand_store']);
        $this->assertEquals(10.0, (float) $data['stock_available_shop']);
        $this->assertEquals(10.0, (float) $data['stock_available_store']);
        $this->assertEquals(10.0, (float) $data['branch_stock']['shop_quantity']);
        $this->assertEquals(10.0, (float) $data['branch_stock']['store_quantity']);
    }

    public function test_retail_sale_of_ten_uses_shop_stock_when_shop_and_store_are_ten(): void
    {
        $this->setBranchStock(10, 10);
        $cartId = $this->openCart('backend');

        $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 10,
            'on_wholesale_retail' => 1,
        ])->assertCreated();

        $this->assertDatabaseHas('stock_reservations', [
            'cart_id' => $cartId,
            'product_code' => $this->productCode,
            'stock_location' => 'shop',
            'quantity' => 10,
            'released_at' => null,
        ]);
        $this->assertDatabaseMissing('stock_reservations', [
            'cart_id' => $cartId,
            'product_code' => $this->productCode,
            'stock_location' => 'store',
            'released_at' => null,
        ]);
    }

    public function test_wholesale_sale_of_ten_uses_store_stock_when_shop_and_store_are_ten(): void
    {
        $this->setBranchStock(10, 10);
        $cartId = $this->openCart('backend');

        $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 10,
            'on_wholesale_retail' => 0,
        ])->assertCreated();

        $this->assertDatabaseHas('stock_reservations', [
            'cart_id' => $cartId,
            'product_code' => $this->productCode,
            'stock_location' => 'store',
            'quantity' => 10,
            'released_at' => null,
        ]);
        $this->assertDatabaseMissing('stock_reservations', [
            'cart_id' => $cartId,
            'product_code' => $this->productCode,
            'stock_location' => 'shop',
            'released_at' => null,
        ]);
    }

    public function test_wholesale_sale_does_not_use_shop_stock_when_store_is_empty(): void
    {
        $this->setBranchStock(10, 0);
        $cartId = $this->openCart('backend');

        $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 1,
            'on_wholesale_retail' => 0,
        ])->assertStatus(422);

        $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 10,
            'on_wholesale_retail' => 1,
        ])->assertCreated();
    }

    public function test_retail_sale_does_not_use_store_stock_when_shop_is_empty(): void
    {
        $this->setBranchStock(0, 10);
        $cartId = $this->openCart('backend');

        $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 1,
            'on_wholesale_retail' => 1,
        ])->assertStatus(422);

        $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 10,
            'on_wholesale_retail' => 0,
        ])->assertCreated();
    }

    public function test_wholesale_checkout_deducts_store_on_hand_not_shop(): void
    {
        $this->setBranchStock(10, 10);
        $cartId = $this->openCart('backend');

        $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 4,
            'on_wholesale_retail' => 0,
        ])->assertCreated();

        $sale = $this->postJson("/api/v1/sales/carts/{$cartId}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
        ])->assertCreated()->json();

        $stock = CurrentStock::query()
            ->where('product_code', $this->productCode)
            ->where('branch_id', $this->user->branch_id)
            ->firstOrFail();

        $this->assertEquals(10.0, (float) $stock->shop_quantity);
        $this->assertEquals(6.0, (float) $stock->store_quantity);
        $this->assertNotEmpty($sale['id'] ?? null);
    }

    public function test_retail_checkout_deducts_shop_on_hand_not_store(): void
    {
        $this->setBranchStock(10, 10);
        $cartId = $this->openCart('backend');

        $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 3,
            'on_wholesale_retail' => 1,
        ])->assertCreated();

        $this->postJson("/api/v1/sales/carts/{$cartId}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
        ])->assertCreated();

        $stock = CurrentStock::query()
            ->where('product_code', $this->productCode)
            ->where('branch_id', $this->user->branch_id)
            ->firstOrFail();

        $this->assertEquals(7.0, (float) $stock->shop_quantity);
        $this->assertEquals(10.0, (float) $stock->store_quantity);
    }

    public function test_cancelled_sale_holds_do_not_block_selling_shop_or_store_stock_of_ten(): void
    {
        $this->setBranchStock(10, 10);

        $sale = Sale::query()->create([
            'organization_id' => $this->user->organization_id,
            'branch_id' => $this->user->branch_id,
            'order_num' => 980001,
            'channel' => 'backend',
            'status' => 'cancelled',
            'payment_status' => 'unpaid',
            'cashier_id' => $this->user->id,
            'order_total' => 0,
            'amount_paid' => 0,
            'created_at' => now(),
        ]);

        StockReservation::query()->create([
            'branch_id' => $this->user->branch_id,
            'product_code' => $this->productCode,
            'stock_location' => 'shop',
            'quantity' => 10,
            'sale_id' => $sale->id,
            'reserved_by' => $this->user->id,
        ]);
        StockReservation::query()->create([
            'branch_id' => $this->user->branch_id,
            'product_code' => $this->productCode,
            'stock_location' => 'store',
            'quantity' => 10,
            'sale_id' => $sale->id,
            'reserved_by' => $this->user->id,
        ]);

        $payload = $this->getJson('/api/v1/products/'.$this->productCode.'?sales_stock=1&branch_id='.$this->user->branch_id)
            ->assertOk()
            ->json();
        $data = $payload['data'] ?? $payload;
        $this->assertEquals(10.0, (float) $data['stock_available_shop']);
        $this->assertEquals(10.0, (float) $data['stock_available_store']);

        $retailCart = $this->openCart('backend');
        $this->postJson("/api/v1/sales/carts/{$retailCart}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 10,
            'on_wholesale_retail' => 1,
        ])->assertCreated();

        $wholesaleCart = $this->openCart('backend');
        $this->postJson("/api/v1/sales/carts/{$wholesaleCart}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 10,
            'on_wholesale_retail' => 0,
        ])->assertCreated();
    }
}
