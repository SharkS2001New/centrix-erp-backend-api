<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Sale;
use App\Models\User;
use App\Services\Sales\OrderExpiryService;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class OrderExpiryTest extends TestCase
{
    use RefreshesErpDatabase;

    protected function createStaleBookedSale(User $admin, int $orderNum): Sale
    {
        $template = Sale::query()->firstOrFail();

        $sale = Sale::create([
            'order_num' => $orderNum,
            'branch_id' => $admin->branch_id ?? $template->branch_id,
            'organization_id' => $admin->organization_id,
            'channel' => 'backend',
            'cashier_id' => $admin->id,
            'customer_num' => $template->customer_num,
            'status' => 'booked',
            'total_vat' => 0,
            'order_total' => 500,
            'payment_status' => 'unpaid',
            'amount_paid' => 0,
        ]);

        Sale::query()->whereKey($sale->id)->update([
            'created_at' => now()->subDays(6),
        ]);

        return $sale->fresh();
    }

    public function test_expire_stale_orders_command_moves_old_pipeline_orders_to_expired(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $sale = $this->createStaleBookedSale($admin, 96001);

        $exit = Artisan::call('erp:expire-stale-orders', [
            '--organization' => $admin->organization_id,
        ]);

        $this->assertSame(0, $exit);
        $sale->refresh();
        $this->assertSame('expired', $sale->status);
        $this->assertNotNull($sale->expired_at);
        $this->assertSame($admin->id, (int) $sale->expired_by);
    }

    public function test_expired_order_releases_sale_reservation_back_to_live_stock(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $product = \App\Models\Product::query()->whereNull('deleted_at')->firstOrFail();
        $branchId = (int) ($admin->branch_id ?? 1);

        \App\Models\CurrentStock::query()->updateOrCreate(
            ['branch_id' => $branchId, 'product_code' => $product->product_code],
            ['shop_quantity' => 0, 'store_quantity' => 40],
        );

        $sale = $this->createStaleBookedSale($admin, 96006);

        \App\Models\StockReservation::query()->create([
            'branch_id' => $branchId,
            'product_code' => $product->product_code,
            'stock_location' => 'store',
            'quantity' => 15,
            'sale_id' => $sale->id,
            'reserved_by' => $admin->id,
            'released_at' => null,
            'expires_at' => null,
        ]);

        $stock = app(\App\Services\Inventory\BranchStockService::class);
        $before = $stock->overlayPayload(['product_code' => $product->product_code], $branchId);
        $this->assertSame(25.0, (float) $before['stock_available_store']);

        $gate = app(\App\Services\Erp\CapabilityGate::class)->forOrganization(
            Organization::findOrFail((int) $admin->organization_id),
        );
        $expired = app(OrderExpiryService::class)->expireSale($sale, $admin, $gate);
        $this->assertTrue($expired);

        $this->assertNotNull(
            \App\Models\StockReservation::query()
                ->where('sale_id', $sale->id)
                ->whereNotNull('released_at')
                ->first(),
        );

        $after = $stock->overlayPayload(['product_code' => $product->product_code], $branchId);
        $this->assertSame(40.0, (float) $after['stock_available_store']);
        $this->assertSame(0.0, (float) $after['stock_reserved_store']);
    }

    public function test_expiring_stock_balanced_order_restores_stock_on_hand(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $product = \App\Models\Product::query()->whereNull('deleted_at')->firstOrFail();
        $branchId = (int) ($admin->branch_id ?? 1);
        $sale = $this->createStaleBookedSale($admin, 96102);
        $sale->update(['stock_balanced' => 1]);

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

        $gate = app(\App\Services\Erp\CapabilityGate::class)->forOrganization(
            Organization::findOrFail((int) $admin->organization_id),
        );
        $this->assertTrue(app(OrderExpiryService::class)->expireSale($sale, $admin, $gate));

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
        $this->assertSame(0, (int) $sale->fresh()->stock_balanced);
    }

    public function test_order_expiry_service_respects_disabled_setting(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $org = Organization::findOrFail($admin->organization_id);
        $settings = $org->module_settings ?? [];
        $settings['sales']['order_expiry_enabled'] = false;
        $org->update(['module_settings' => $settings]);

        $sale = $this->createStaleBookedSale($admin, 96002);
        $service = app(OrderExpiryService::class);

        $count = $service->expireStaleOrdersForOrganization($org->fresh());

        $this->assertSame(0, $count);
        $this->assertSame('booked', $sale->fresh()->status);
    }

    public function test_route_orders_list_excludes_cancelled_and_expired_by_default(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $route = \App\Models\RouteModel::query()->firstOrFail();
        $template = Sale::query()->firstOrFail();

        $cancelled = Sale::create([
            'order_num' => 96003,
            'branch_id' => $admin->branch_id ?? $template->branch_id,
            'organization_id' => $admin->organization_id,
            'channel' => 'mobile',
            'cashier_id' => $admin->id,
            'customer_num' => $template->customer_num,
            'route_id' => $route->id,
            'status' => 'cancelled',
            'total_vat' => 0,
            'order_total' => 400,
            'payment_status' => 'unpaid',
            'amount_paid' => 0,
            'cancelled_at' => now(),
            'cancelled_by' => $admin->id,
        ]);

        $expired = Sale::create([
            'order_num' => 96004,
            'branch_id' => $admin->branch_id ?? $template->branch_id,
            'organization_id' => $admin->organization_id,
            'channel' => 'mobile',
            'cashier_id' => $admin->id,
            'customer_num' => $template->customer_num,
            'route_id' => $route->id,
            'status' => 'expired',
            'total_vat' => 0,
            'order_total' => 450,
            'payment_status' => 'unpaid',
            'amount_paid' => 0,
            'expired_at' => now(),
            'expired_by' => $admin->id,
        ]);

        $res = $this->getJson('/api/v1/sales?route_orders=1&exclude_statuses=cancelled,expired&per_page=200');
        $res->assertOk();

        $ids = collect($res->json('data'))->pluck('id')->all();
        $this->assertNotContains($cancelled->id, $ids);
        $this->assertNotContains($expired->id, $ids);
    }

    public function test_sales_index_filters_expired_status(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $template = Sale::query()->firstOrFail();
        $expired = Sale::create([
            'order_num' => 96005,
            'branch_id' => $admin->branch_id ?? $template->branch_id,
            'organization_id' => $admin->organization_id,
            'channel' => 'backend',
            'cashier_id' => $admin->id,
            'customer_num' => $template->customer_num,
            'status' => 'expired',
            'total_vat' => 0,
            'order_total' => 300,
            'payment_status' => 'unpaid',
            'amount_paid' => 0,
            'expired_at' => now(),
            'expired_by' => $admin->id,
        ]);

        $res = $this->getJson('/api/v1/sales?filter[status]=expired&per_page=200');
        $res->assertOk();

        $ids = collect($res->json('data'))->pluck('id')->all();
        $this->assertContains($expired->id, $ids);
    }

    public function test_expired_order_can_be_restored_to_booked(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $template = Sale::query()->firstOrFail();
        $sale = Sale::create([
            'order_num' => 96099,
            'branch_id' => $admin->branch_id ?? $template->branch_id,
            'organization_id' => $admin->organization_id,
            'channel' => 'backend',
            'cashier_id' => $admin->id,
            'customer_num' => $template->customer_num,
            'status' => 'expired',
            'total_vat' => 0,
            'order_total' => 400,
            'payment_status' => 'unpaid',
            'amount_paid' => 0,
            'expired_at' => now()->subDay(),
            'expired_by' => $admin->id,
        ]);

        $controller = app(\App\Http\Controllers\Api\V1\Operations\OrderWorkflowController::class);
        $updated = $controller->transitionSaleForUser($sale, 'booked', $admin);

        $this->assertSame('booked', $updated->status);
        $this->assertNull($updated->expired_at);
        $this->assertNull($updated->expired_by);
    }

    public function test_expired_order_restore_rolls_back_partial_reservations_when_stock_runs_out(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $organization = Organization::findOrFail((int) $admin->organization_id);
        $settings = $organization->module_settings ?? [];
        $settings['sales']['allow_sell_from_shop'] = false;
        $settings['sales']['allow_sell_from_store'] = true;
        $settings['sales']['stock_deduct_on'] = ['backend' => 'order_completed'];
        $settings['sales']['order_workflow']['reserve_stock_on'] = ['backend' => 'booked'];
        $organization->update(['module_settings' => $settings]);

        \App\Models\SystemSetting::query()->updateOrCreate(
            ['organization_id' => $organization->id],
            ['allow_below_stock' => false],
        );

        $product = \App\Models\Product::query()
            ->where('organization_id', $organization->id)
            ->whereNull('deleted_at')
            ->firstOrFail();
        $branchId = (int) ($admin->branch_id ?? 1);
        $otherReservations = (float) \App\Models\StockReservation::query()
            ->where('branch_id', $branchId)
            ->where('product_code', $product->product_code)
            ->where('stock_location', 'store')
            ->whereNull('released_at')
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->sum('quantity');

        \App\Models\CurrentStock::query()->updateOrCreate(
            ['branch_id' => $branchId, 'product_code' => $product->product_code],
            ['shop_quantity' => 0, 'store_quantity' => $otherReservations + 1],
        );

        $sale = $this->createStaleBookedSale($admin, 96101);
        $sale->update([
            'status' => 'expired',
            'expired_at' => now()->subDay(),
            'expired_by' => $admin->id,
            'stock_balanced' => 0,
        ]);
        foreach ([1, 2] as $lineNo) {
            \App\Models\SaleItem::query()->create([
                'sale_id' => $sale->id,
                'product_code' => $product->product_code,
                'line_no' => $lineNo,
                'item_code' => (string) $lineNo,
                'quantity' => 1,
                'uom' => $product->uom,
                'selling_price' => 250,
                'discount_given' => 0,
                'product_vat' => 0,
                'amount' => 250,
                'on_wholesale_retail' => 0,
            ]);
        }

        $this->postJson("/api/v1/sales/orders/{$sale->id}/transition", ['status' => 'booked'])
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'Cannot reserve 1; available 0.']);

        $sale->refresh();
        $this->assertSame('expired', $sale->status);
        $this->assertNotNull($sale->expired_at);
        $this->assertSame(
            0,
            \App\Models\StockReservation::query()
                ->where('sale_id', $sale->id)
                ->whereNull('released_at')
                ->count(),
        );

        \App\Models\CurrentStock::query()
            ->where('branch_id', $branchId)
            ->where('product_code', $product->product_code)
            ->update(['store_quantity' => $otherReservations + 2]);

        $this->postJson("/api/v1/sales/orders/{$sale->id}/transition", ['status' => 'booked'])
            ->assertOk()
            ->assertJsonPath('status', 'booked');

        $this->assertSame(
            2.0,
            (float) \App\Models\StockReservation::query()
                ->where('sale_id', $sale->id)
                ->whereNull('released_at')
                ->sum('quantity'),
        );
    }
}
