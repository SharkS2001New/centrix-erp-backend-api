<?php

namespace Tests\Feature;

use App\Models\CurrentStock;
use App\Models\Organization;
use App\Models\Product;
use App\Models\StockReceipt;
use App\Models\StockReceiptLotBalance;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class ProductOpeningStockTest extends TestCase
{
    use RefreshesErpDatabase;

    protected function enableBatchTracking(User $user): void
    {
        $organization = Organization::findOrFail($user->organization_id);
        $settings = $organization->module_settings ?? [];
        $settings['inventory']['enable_receive_batch_tracking'] = true;
        $organization->update(['module_settings' => $settings]);
    }

    public function test_create_product_with_opening_stock_posts_ledger_atomically(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);

        $code = 'OPEN-STK-'.uniqid();

        $response = $this->postJson('/api/v1/products', [
            'product_code' => $code,
            'product_name' => 'Opening Stock Widget',
            'subcategory_id' => 1,
            'unit_id' => 1,
            'unit_price' => 50,
            'vat_id' => 1,
            'opening_stock' => [
                'branch_id' => $user->branch_id,
                'shop_quantity' => 12,
                'store_quantity' => 8,
            ],
        ])->assertCreated();

        $productId = (int) $response->json('id');

        $this->assertDatabaseHas('inventory_transactions', [
            'product_code' => $code,
            'transaction_type' => 'ADJUSTMENT',
            'reference_type' => 'opening_balance',
            'reference_id' => $productId,
            'stock_location' => 'shop',
            'quantity_change' => 12,
        ]);

        $this->assertDatabaseHas('inventory_transactions', [
            'product_code' => $code,
            'stock_location' => 'store',
            'quantity_change' => 8,
        ]);

        $stock = CurrentStock::where('product_code', $code)
            ->where('branch_id', $user->branch_id)
            ->first();

        $this->assertNotNull($stock);
        $this->assertEquals(12.0, (float) $stock->shop_quantity);
        $this->assertEquals(8.0, (float) $stock->store_quantity);
    }

    public function test_opening_stock_failure_rolls_back_product_create(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);

        $code = 'OPEN-FAIL-'.uniqid();

        $this->postJson('/api/v1/products', [
            'product_code' => $code,
            'product_name' => 'Should Not Persist',
            'subcategory_id' => 1,
            'unit_id' => 1,
            'unit_price' => 50,
            'vat_id' => 1,
            'opening_stock' => [
                'branch_id' => 99999,
                'shop_quantity' => 5,
            ],
        ])->assertStatus(422);

        $this->assertNull(Product::withTrashed()->where('product_code', $code)->first());
    }

    public function test_create_product_opening_stock_requires_batch_and_expiry_when_tracking_is_enabled(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);
        $this->enableBatchTracking($user);
        $code = 'OPEN-BATCH-REQUIRED-'.uniqid();

        $this->postJson('/api/v1/products', [
            'product_code' => $code,
            'product_name' => 'Opening Stock Batch Required',
            'subcategory_id' => 1,
            'unit_id' => 1,
            'unit_price' => 50,
            'vat_id' => 1,
            'opening_stock' => [
                'branch_id' => $user->branch_id,
                'shop_quantity' => 12,
            ],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors([
                'opening_stock.batch_no',
                'opening_stock.expiry_date',
            ]);

        $this->assertNull(Product::withTrashed()->where('product_code', $code)->first());
    }

    public function test_product_can_disable_batch_tracking_for_opening_stock(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);
        $this->enableBatchTracking($user);
        $code = 'OPEN-NO-BATCH-'.uniqid();

        $this->postJson('/api/v1/products', [
            'product_code' => $code,
            'product_name' => 'Opening stock without expiry',
            'subcategory_id' => 1,
            'unit_id' => 1,
            'unit_price' => 50,
            'vat_id' => 1,
            'track_batch_expiry' => false,
            'opening_stock' => [
                'branch_id' => $user->branch_id,
                'shop_quantity' => 12,
            ],
        ])->assertCreated()->assertJsonPath('track_batch_expiry', false);

        $this->assertDatabaseHas('products', [
            'product_code' => $code,
            'track_batch_expiry' => false,
        ]);
        $this->assertDatabaseHas('inventory_transactions', [
            'product_code' => $code,
            'reference_type' => 'opening_balance',
            'quantity_change' => 12,
        ]);
    }

    public function test_create_product_opening_stock_records_batch_and_expiry(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);
        $this->enableBatchTracking($user);
        $code = 'OPEN-BATCH-'.uniqid();

        $response = $this->postJson('/api/v1/products', [
            'product_code' => $code,
            'product_name' => 'Opening Stock Batch',
            'subcategory_id' => 1,
            'unit_id' => 1,
            'unit_price' => 50,
            'vat_id' => 1,
            'opening_stock' => [
                'branch_id' => $user->branch_id,
                'shop_quantity' => 12,
                'batch_no' => 'OPEN-LOT-01',
                'expiry_date' => '2027-12-31',
            ],
        ])->assertCreated();

        $receiptId = (int) StockReceipt::query()
            ->where('product_code', $code)
            ->where('batch_no', 'OPEN-LOT-01')
            ->whereDate('expiry_date', '2027-12-31')
            ->value('id');
        $this->assertGreaterThan(0, $receiptId);
        $this->assertDatabaseHas('stock_receipt_lot_balances', [
            'stock_receipt_id' => $receiptId,
            'product_code' => $code,
            'branch_id' => $user->branch_id,
            'stock_location' => 'shop',
            'quantity_on_hand' => 12,
        ]);
        $this->assertSame(
            12.0,
            (float) StockReceiptLotBalance::query()
                ->where('stock_receipt_id', $receiptId)
                ->value('quantity_on_hand'),
        );
        $this->assertSame($code, $response->json('product_code'));
    }
}
