<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockReservation;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class OrderCancellationTest extends TestCase
{
    use RefreshesErpDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([\App\Http\Middleware\EnsureOrganizationLicenseActive::class]);
    }

    public function test_cancelled_unpaid_order_is_excluded_from_unpaid_queue(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $openUnpaid = Sale::query()->create([
            'order_num' => 994001,
            'branch_id' => $admin->branch_id,
            'organization_id' => $admin->organization_id,
            'channel' => 'backend',
            'cashier_id' => $admin->id,
            'status' => 'unpaid',
            'payment_status' => 'unpaid',
            'order_total' => 500,
            'amount_paid' => 0,
        ]);

        $cancelledUnpaid = Sale::query()->create([
            'order_num' => 994002,
            'branch_id' => $admin->branch_id,
            'organization_id' => $admin->organization_id,
            'channel' => 'backend',
            'cashier_id' => $admin->id,
            'status' => 'cancelled',
            'payment_status' => 'unpaid',
            'order_total' => 800,
            'amount_paid' => 0,
            'cancelled_at' => now(),
            'cancelled_by' => $admin->id,
        ]);

        $response = $this->getJson('/api/v1/sales?filter[payment_status]=unpaid&per_page=200');

        $response->assertOk();
        $ids = collect($response->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($openUnpaid->id));
        $this->assertFalse($ids->contains($cancelledUnpaid->id));
    }

    public function test_cancel_unpaid_order_voids_customer_invoice_and_releases_reservations(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $customer = Customer::query()->firstOrFail();
        $product = Product::query()->firstOrFail();

        $cart = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'backend',
            'branch_id' => $admin->branch_id,
        ])->assertCreated()->json();

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
            'product_code' => $product->product_code,
            'quantity' => 3,
            'unit_price' => 100,
        ])->assertCreated();

        $sale = $this->postJson("/api/v1/sales/carts/{$cart['id']}/checkout", [
            'customer_num' => $customer->customer_num,
            'save_only' => true,
        ])->assertCreated()->json();

        $saleId = (int) $sale['id'];
        $this->assertEquals('unpaid', $sale['status'] ?? null);

        $this->assertDatabaseHas('customer_invoices', [
            'sale_id' => $saleId,
            'deleted_at' => null,
        ]);

        $this->assertTrue(
            StockReservation::query()
                ->where('sale_id', $saleId)
                ->whereNull('released_at')
                ->exists()
        );

        $this->postJson("/api/v1/sales/orders/{$saleId}/transition", [
            'status' => 'cancelled',
        ])->assertOk()->assertJsonPath('status', 'cancelled');

        $this->assertDatabaseHas('customer_invoices', [
            'sale_id' => $saleId,
        ]);
        $this->assertNotNull(CustomerInvoice::query()->where('sale_id', $saleId)->value('deleted_at'));

        $this->assertFalse(
            StockReservation::query()
                ->where('sale_id', $saleId)
                ->whereNull('released_at')
                ->exists()
        );

        $customer->refresh();
        $this->assertEquals(0.0, (float) $customer->current_balance);
    }

    public function test_cancelling_order_restores_stock_from_ledger_when_balance_flag_is_stale(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $product = Product::query()->whereNull('deleted_at')->firstOrFail();
        $branchId = (int) $admin->branch_id;
        $sale = Sale::query()->create([
            'order_num' => 994004,
            'branch_id' => $branchId,
            'organization_id' => $admin->organization_id,
            'channel' => 'backend',
            'cashier_id' => $admin->id,
            'status' => 'unpaid',
            'payment_status' => 'unpaid',
            'order_total' => 300,
            'amount_paid' => 0,
            'stock_balanced' => 0,
        ]);

        \Illuminate\Support\Facades\DB::table('current_stock')->updateOrInsert(
            ['product_code' => $product->product_code, 'branch_id' => $branchId],
            ['shop_quantity' => 7, 'store_quantity' => 0],
        );
        \App\Models\InventoryTransaction::query()->create([
            'organization_id' => $admin->organization_id,
            'branch_id' => $branchId,
            'product_code' => $product->product_code,
            'stock_location' => 'shop',
            'transaction_type' => 'POS_SALE',
            'reference_type' => 'sale',
            'reference_id' => $sale->id,
            'quantity_change' => -3,
            'quantity_before' => 10,
            'quantity_after' => 7,
            'created_by' => $admin->id,
        ]);

        $this->postJson("/api/v1/sales/orders/{$sale->id}/transition", [
            'status' => 'cancelled',
        ])->assertOk()->assertJsonPath('status', 'cancelled');

        $this->assertSame(
            10.0,
            (float) \Illuminate\Support\Facades\DB::table('current_stock')
                ->where('product_code', $product->product_code)
                ->where('branch_id', $branchId)
                ->value('shop_quantity'),
        );
        $this->assertDatabaseHas('inventory_transactions', [
            'product_code' => $product->product_code,
            'reference_type' => 'sale_cancel',
            'reference_id' => $sale->id,
            'quantity_change' => 3,
        ]);
    }

    public function test_deleting_order_restores_stock_before_removing_sale(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $product = Product::query()->whereNull('deleted_at')->firstOrFail();
        $branchId = (int) $admin->branch_id;
        $sale = Sale::query()->create([
            'order_num' => 994005,
            'branch_id' => $branchId,
            'organization_id' => $admin->organization_id,
            'channel' => 'backend',
            'cashier_id' => $admin->id,
            'status' => 'unpaid',
            'payment_status' => 'unpaid',
            'order_total' => 300,
            'amount_paid' => 0,
            'stock_balanced' => 1,
        ]);

        \Illuminate\Support\Facades\DB::table('current_stock')->updateOrInsert(
            ['product_code' => $product->product_code, 'branch_id' => $branchId],
            ['shop_quantity' => 7, 'store_quantity' => 0],
        );
        \App\Models\InventoryTransaction::query()->create([
            'organization_id' => $admin->organization_id,
            'branch_id' => $branchId,
            'product_code' => $product->product_code,
            'stock_location' => 'shop',
            'transaction_type' => 'POS_SALE',
            'reference_type' => 'sale',
            'reference_id' => $sale->id,
            'quantity_change' => -3,
            'quantity_before' => 10,
            'quantity_after' => 7,
            'created_by' => $admin->id,
        ]);

        $this->deleteJson("/api/v1/sales/{$sale->id}")->assertNoContent();

        $this->assertDatabaseMissing('sales', ['id' => $sale->id]);
        $this->assertSame(
            10.0,
            (float) \Illuminate\Support\Facades\DB::table('current_stock')
                ->where('product_code', $product->product_code)
                ->where('branch_id', $branchId)
                ->value('shop_quantity'),
        );
        $this->assertDatabaseHas('inventory_transactions', [
            'product_code' => $product->product_code,
            'reference_type' => 'sale_cancel',
            'reference_id' => $sale->id,
            'quantity_change' => 3,
        ]);
    }

    public function test_cancelled_order_can_be_restored_to_status_before_cancel(): void
    {
        $this->withoutMiddleware([\App\Http\Middleware\EnsureOrganizationLicenseActive::class]);
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $customer = Customer::query()->firstOrFail();
        $product = Product::query()->firstOrFail();

        $cart = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'backend',
            'branch_id' => $admin->branch_id,
        ])->assertCreated()->json();

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
            'product_code' => $product->product_code,
            'quantity' => 2,
            'unit_price' => 100,
        ])->assertCreated();

        $sale = $this->postJson("/api/v1/sales/carts/{$cart['id']}/checkout", [
            'customer_num' => $customer->customer_num,
            'save_only' => true,
        ])->assertCreated()->json();

        $saleId = (int) $sale['id'];
        $priorStatus = (string) ($sale['status'] ?? 'unpaid');

        $this->postJson("/api/v1/sales/orders/{$saleId}/transition", [
            'status' => 'cancelled',
        ])->assertOk()->assertJsonPath('status', 'cancelled');

        $cancelled = Sale::query()->findOrFail($saleId);
        $this->assertSame(
            $priorStatus,
            (string) data_get($cancelled->fulfillment_meta, 'status_before_cancel'),
        );

        $restored = $this->postJson("/api/v1/sales/orders/{$saleId}/transition", [
            'status' => $priorStatus,
        ])->assertOk()->json();

        $this->assertSame($priorStatus, $restored['status'] ?? null);
        $this->assertNull($restored['cancelled_at'] ?? null);

        $fresh = Sale::query()->findOrFail($saleId);
        $this->assertNull($fresh->cancelled_at);
        $this->assertNull($fresh->cancelled_by);
        $this->assertArrayNotHasKey('status_before_cancel', $fresh->fulfillment_meta ?? []);

        $this->assertDatabaseHas('customer_invoices', [
            'sale_id' => $saleId,
            'deleted_at' => null,
        ]);
    }

    public function test_completed_order_cannot_be_cancelled_via_workflow(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $sale = Sale::query()->create([
            'order_num' => 994003,
            'branch_id' => $admin->branch_id,
            'organization_id' => $admin->organization_id,
            'channel' => 'backend',
            'cashier_id' => $admin->id,
            'status' => 'completed',
            'payment_status' => 'paid',
            'order_total' => 1000,
            'amount_paid' => 1000,
        ]);

        $this->postJson("/api/v1/sales/orders/{$sale->id}/transition", [
            'status' => 'cancelled',
        ])->assertStatus(422);

        $this->assertEquals('completed', $sale->fresh()->status);
    }
}
