<?php

namespace Tests\Feature;

use App\Models\CurrentStock;
use App\Models\DispatchTrip;
use App\Models\Organization;
use App\Models\Product;
use App\Models\RouteModel;
use App\Models\Sale;
use App\Models\StockReservation;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\Erp\ErpContext;
use App\Services\Sales\CheckoutFinalizationService;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class DeferredTripSaleStockTest extends TestCase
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
        $modules = is_array($org->enabled_modules) ? $org->enabled_modules : [];
        $modules['distribution'] = true;
        $settings = $org->module_settings ?? [];
        $settings['sales'] = array_merge($settings['sales'] ?? [], [
            'enable_retail_pricing' => true,
            'retail_shop_wholesale_store_stock' => true,
            'allow_sell_from_shop' => false,
            'allow_sell_from_store' => false,
            'stock_deduct_on' => [
                'pos' => 'trip_load',
                'mobile' => 'trip_pick',
                'backend' => 'trip_pick',
            ],
        ]);
        $settings['distribution'] = array_merge($settings['distribution'] ?? [], [
            'enable_distribution_ops' => true,
            'auto_create_trips' => true,
            'assign_on_status' => 'processed',
        ]);
        $org->forceFill([
            'enabled_modules' => $modules,
            'module_settings' => $settings,
        ])->save();
        $this->user->unsetRelation('organization');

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

    protected function openCart(): int
    {
        return (int) $this->postJson('/api/v1/sales/carts', [
            'channel' => 'backend',
            'branch_id' => $this->user->branch_id,
        ])->assertCreated()->json('id');
    }

    protected function stock(): CurrentStock
    {
        return CurrentStock::query()
            ->where('product_code', $this->productCode)
            ->where('branch_id', $this->user->branch_id)
            ->firstOrFail();
    }

    public function test_finalize_deducts_due_stock_even_when_checkout_queue_is_not_sync(): void
    {
        $this->setBranchStock(10, 10);
        config(['queue.default' => 'database']);

        $sale = Sale::query()->create([
            'organization_id' => $this->user->organization_id,
            'branch_id' => $this->user->branch_id,
            'order_num' => 981004,
            'channel' => 'backend',
            'status' => 'paid',
            'payment_status' => 'paid',
            'cashier_id' => $this->user->id,
            'order_total' => 2,
            'amount_paid' => 2,
            'stock_balanced' => 0,
            'created_at' => now(),
        ]);
        $sale->items()->create([
            'product_code' => $this->productCode,
            'quantity' => 1,
            'selling_price' => 1,
            'amount' => 1,
            'on_wholesale_retail' => 1,
            'line_no' => 1,
        ]);
        $sale->items()->create([
            'product_code' => $this->productCode,
            'quantity' => 1,
            'selling_price' => 1,
            'amount' => 1,
            'on_wholesale_retail' => 0,
            'line_no' => 2,
        ]);
        StockReservation::query()->create([
            'organization_id' => $this->user->organization_id,
            'branch_id' => $this->user->branch_id,
            'product_code' => $this->productCode,
            'stock_location' => 'shop',
            'quantity' => 1,
            'sale_id' => $sale->id,
            'reserved_by' => $this->user->id,
        ]);
        StockReservation::query()->create([
            'organization_id' => $this->user->organization_id,
            'branch_id' => $this->user->branch_id,
            'product_code' => $this->productCode,
            'stock_location' => 'store',
            'quantity' => 1,
            'sale_id' => $sale->id,
            'reserved_by' => $this->user->id,
        ]);

        app(CheckoutFinalizationService::class)->finalize($sale->fresh(['items']), $this->user, false, true);

        $stock = $this->stock();
        $this->assertEquals(9.0, (float) $stock->shop_quantity);
        $this->assertEquals(9.0, (float) $stock->store_quantity);
        $this->assertSame(1, (int) $sale->fresh()->stock_balanced);
        $this->assertDatabaseMissing('stock_reservations', [
            'sale_id' => $sale->id,
            'released_at' => null,
        ]);
    }

    public function test_completed_backend_sale_without_trip_deducts_shop_for_retail_and_store_for_wholesale(): void
    {
        $this->setBranchStock(10, 10);

        $retailCart = $this->openCart();
        $this->postJson("/api/v1/sales/carts/{$retailCart}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 4,
            'on_wholesale_retail' => 1,
        ])->assertCreated();
        $retailSale = $this->postJson("/api/v1/sales/carts/{$retailCart}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
        ])->assertCreated()->json();

        $stock = $this->stock();
        $this->assertEquals(6.0, (float) $stock->shop_quantity);
        $this->assertEquals(10.0, (float) $stock->store_quantity);
        $this->assertSame(1, (int) Sale::query()->findOrFail($retailSale['id'])->stock_balanced);

        $wholesaleCart = $this->openCart();
        $this->postJson("/api/v1/sales/carts/{$wholesaleCart}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 10,
            'on_wholesale_retail' => 0,
        ])->assertCreated();
        $this->postJson("/api/v1/sales/carts/{$wholesaleCart}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
        ])->assertCreated();

        $stock = $this->stock();
        $this->assertEquals(6.0, (float) $stock->shop_quantity);
        $this->assertEquals(0.0, (float) $stock->store_quantity);
    }

    public function test_processed_sale_on_draft_trip_keeps_hold_and_does_not_deduct_on_hand(): void
    {
        $this->setBranchStock(10, 10);
        $route = RouteModel::query()->firstOrFail();

        $sale = Sale::query()->create([
            'organization_id' => $this->user->organization_id,
            'branch_id' => $this->user->branch_id,
            'order_num' => 981000,
            'channel' => 'backend',
            'status' => 'processed',
            'payment_status' => 'paid',
            'cashier_id' => $this->user->id,
            'order_total' => 3,
            'amount_paid' => 3,
            'stock_balanced' => 0,
            'route_id' => $route->id,
            'created_at' => now(),
        ]);
        $sale->items()->create([
            'product_code' => $this->productCode,
            'quantity' => 3,
            'selling_price' => 1,
            'amount' => 3,
            'on_wholesale_retail' => 1,
            'line_no' => 1,
        ]);
        StockReservation::query()->create([
            'organization_id' => $this->user->organization_id,
            'branch_id' => $this->user->branch_id,
            'product_code' => $this->productCode,
            'stock_location' => 'shop',
            'quantity' => 3,
            'sale_id' => $sale->id,
            'reserved_by' => $this->user->id,
        ]);
        $trip = DispatchTrip::query()->create([
            'organization_id' => $this->user->organization_id,
            'branch_id' => $this->user->branch_id,
            'trip_code' => 'TRIP-TEST-DEFER-1',
            'route_id' => $route->id,
            'scheduled_date' => now()->toDateString(),
            'status' => 'draft',
        ]);
        $trip->sales()->attach($sale->id, ['stop_seq' => 1]);

        $gate = app(ErpContext::class)->gateForUser($this->user);
        $finalizer = app(CheckoutFinalizationService::class);
        $this->assertFalse($finalizer->deferredSaleStockIsDue($sale->fresh(['dispatchTrips']), $gate));
        $this->assertFalse($finalizer->deductDeferredSaleStockIfDue($sale->fresh(['items', 'dispatchTrips']), $this->user, $gate));
        $this->assertSame(0, (int) $sale->fresh()->stock_balanced);

        $stock = $this->stock();
        $this->assertEquals(10.0, (float) $stock->shop_quantity);
        $this->assertDatabaseHas('stock_reservations', [
            'sale_id' => $sale->id,
            'product_code' => $this->productCode,
            'stock_location' => 'shop',
            'released_at' => null,
        ]);

        $this->getJson('/api/v1/products/'.$this->productCode.'?sales_stock=1&branch_id='.$this->user->branch_id)
            ->assertOk();

        $nextCart = $this->openCart();
        $this->postJson("/api/v1/sales/carts/{$nextCart}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 8,
            'on_wholesale_retail' => 1,
        ])->assertStatus(422);
        $this->postJson("/api/v1/sales/carts/{$nextCart}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 7,
            'on_wholesale_retail' => 1,
        ])->assertCreated();
    }

    public function test_completed_sale_stuck_on_draft_trip_deducts_on_hand_and_unblocks_remaining_stock(): void
    {
        $this->setBranchStock(10, 10);
        $route = RouteModel::query()->firstOrFail();

        $sale = Sale::query()->create([
            'organization_id' => $this->user->organization_id,
            'branch_id' => $this->user->branch_id,
            'order_num' => 981001,
            'channel' => 'backend',
            'status' => 'completed',
            'payment_status' => 'paid',
            'cashier_id' => $this->user->id,
            'order_total' => 0,
            'amount_paid' => 0,
            'stock_balanced' => 0,
            'route_id' => $route->id,
            'created_at' => now(),
        ]);
        $sale->items()->create([
            'product_code' => $this->productCode,
            'quantity' => 8,
            'selling_price' => 1,
            'amount' => 8,
            'on_wholesale_retail' => 1,
            'line_no' => 1,
        ]);
        StockReservation::query()->create([
            'organization_id' => $this->user->organization_id,
            'branch_id' => $this->user->branch_id,
            'product_code' => $this->productCode,
            'stock_location' => 'shop',
            'quantity' => 8,
            'sale_id' => $sale->id,
            'reserved_by' => $this->user->id,
        ]);
        $trip = DispatchTrip::query()->create([
            'organization_id' => $this->user->organization_id,
            'branch_id' => $this->user->branch_id,
            'trip_code' => 'TRIP-TEST-DEFER-2',
            'route_id' => $route->id,
            'scheduled_date' => now()->toDateString(),
            'status' => 'draft',
        ]);
        $trip->sales()->attach($sale->id, ['stop_seq' => 1]);

        $gate = app(ErpContext::class)->gateForUser($this->user);
        app(CheckoutFinalizationService::class)->deductDeferredSaleStockIfDue(
            $sale->fresh(['items', 'dispatchTrips']),
            $this->user,
            $gate,
        );

        $stock = $this->stock();
        $this->assertEquals(2.0, (float) $stock->shop_quantity);
        $this->assertEquals(10.0, (float) $stock->store_quantity);
        $this->assertSame(1, (int) $sale->fresh()->stock_balanced);

        $payload = $this->getJson('/api/v1/products/'.$this->productCode.'?sales_stock=1&branch_id='.$this->user->branch_id)
            ->assertOk()
            ->json();
        $data = $payload['data'] ?? $payload;
        $this->assertEquals(2.0, (float) $data['stock_on_hand_shop']);
        $this->assertEquals(2.0, (float) $data['stock_available_shop']);
        $this->assertEquals(10.0, (float) $data['stock_available_store']);

        $retailCart = $this->openCart();
        $this->postJson("/api/v1/sales/carts/{$retailCart}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 2,
            'on_wholesale_retail' => 1,
        ])->assertCreated();

        $wholesaleCart = $this->openCart();
        $this->postJson("/api/v1/sales/carts/{$wholesaleCart}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 10,
            'on_wholesale_retail' => 0,
        ])->assertCreated();
    }

    public function test_processed_sale_on_later_in_transit_trip_is_due_even_if_older_draft_trip_exists(): void
    {
        $this->setBranchStock(10, 10);
        $route = RouteModel::query()->firstOrFail();

        $sale = Sale::query()->create([
            'organization_id' => $this->user->organization_id,
            'branch_id' => $this->user->branch_id,
            'order_num' => 981002,
            'channel' => 'backend',
            'status' => 'processed',
            'payment_status' => 'paid',
            'cashier_id' => $this->user->id,
            'order_total' => 4,
            'amount_paid' => 4,
            'stock_balanced' => 0,
            'route_id' => $route->id,
            'created_at' => now(),
        ]);
        $sale->items()->create([
            'product_code' => $this->productCode,
            'quantity' => 4,
            'selling_price' => 1,
            'amount' => 4,
            'on_wholesale_retail' => 1,
            'line_no' => 1,
        ]);
        StockReservation::query()->create([
            'organization_id' => $this->user->organization_id,
            'branch_id' => $this->user->branch_id,
            'product_code' => $this->productCode,
            'stock_location' => 'shop',
            'quantity' => 4,
            'sale_id' => $sale->id,
            'reserved_by' => $this->user->id,
        ]);

        $draftTrip = DispatchTrip::query()->create([
            'organization_id' => $this->user->organization_id,
            'branch_id' => $this->user->branch_id,
            'trip_code' => 'TRIP-TEST-DEFER-DRAFT',
            'route_id' => $route->id,
            'scheduled_date' => now()->toDateString(),
            'status' => 'draft',
        ]);
        $draftTrip->sales()->attach($sale->id, ['stop_seq' => 1]);

        $movingTrip = DispatchTrip::query()->create([
            'organization_id' => $this->user->organization_id,
            'branch_id' => $this->user->branch_id,
            'trip_code' => 'TRIP-TEST-DEFER-MOVE',
            'route_id' => $route->id,
            'scheduled_date' => now()->toDateString(),
            'status' => 'in_transit',
        ]);
        $movingTrip->sales()->attach($sale->id, ['stop_seq' => 1]);

        $gate = app(ErpContext::class)->gateForUser($this->user);
        $finalizer = app(CheckoutFinalizationService::class);
        $this->assertTrue($finalizer->deferredSaleStockIsDue($sale->fresh(['dispatchTrips']), $gate));
        $this->assertTrue($finalizer->deductDeferredSaleStockIfDue($sale->fresh(['items', 'dispatchTrips']), $this->user, $gate));

        $stock = $this->stock();
        $this->assertEquals(6.0, (float) $stock->shop_quantity);
        $this->assertEquals(10.0, (float) $stock->store_quantity);
        $this->assertSame(1, (int) $sale->fresh()->stock_balanced);

        $nextCart = $this->openCart();
        $this->postJson("/api/v1/sales/carts/{$nextCart}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 6,
            'on_wholesale_retail' => 1,
        ])->assertCreated();
    }

    public function test_finished_sale_with_one_short_line_still_deducts_other_lines_and_releases_holds(): void
    {
        $this->setBranchStock(10, 10);
        $template = Product::query()->where('product_code', $this->productCode)->firstOrFail();
        $shortCode = 'SHORT-'.uniqid();
        Product::query()->create([
            'product_code' => $shortCode,
            'product_name' => 'Short stock sibling',
            'subcategory_id' => $template->subcategory_id,
            'unit_id' => $template->unit_id,
            'unit_price' => 1,
            'vat_id' => $template->vat_id,
            'organization_id' => $this->user->organization_id,
            'branch_id' => $this->user->branch_id,
            'created_by' => $this->user->id,
            'sell_on_retail' => 1,
            'manage_stock' => 1,
        ]);
        CurrentStock::query()->updateOrCreate(
            [
                'product_code' => $shortCode,
                'branch_id' => $this->user->branch_id,
            ],
            [
                'shop_quantity' => 2,
                'store_quantity' => 0,
            ],
        );

        $sale = Sale::query()->create([
            'organization_id' => $this->user->organization_id,
            'branch_id' => $this->user->branch_id,
            'order_num' => 981003,
            'channel' => 'backend',
            'status' => 'completed',
            'payment_status' => 'paid',
            'cashier_id' => $this->user->id,
            'order_total' => 12,
            'amount_paid' => 12,
            'stock_balanced' => 0,
            'created_at' => now(),
        ]);
        $sale->items()->create([
            'product_code' => $this->productCode,
            'quantity' => 4,
            'selling_price' => 1,
            'amount' => 4,
            'on_wholesale_retail' => 1,
            'line_no' => 1,
        ]);
        $sale->items()->create([
            'product_code' => $shortCode,
            'quantity' => 8,
            'selling_price' => 1,
            'amount' => 8,
            'on_wholesale_retail' => 1,
            'line_no' => 2,
        ]);
        StockReservation::query()->create([
            'organization_id' => $this->user->organization_id,
            'branch_id' => $this->user->branch_id,
            'product_code' => $this->productCode,
            'stock_location' => 'shop',
            'quantity' => 4,
            'sale_id' => $sale->id,
            'reserved_by' => $this->user->id,
        ]);
        StockReservation::query()->create([
            'organization_id' => $this->user->organization_id,
            'branch_id' => $this->user->branch_id,
            'product_code' => $shortCode,
            'stock_location' => 'shop',
            'quantity' => 8,
            'sale_id' => $sale->id,
            'reserved_by' => $this->user->id,
        ]);

        $gate = app(ErpContext::class)->gateForUser($this->user);
        $this->assertTrue(app(CheckoutFinalizationService::class)->deductDeferredSaleStockIfDue(
            $sale->fresh(['items', 'dispatchTrips']),
            $this->user,
            $gate,
        ));

        $stock = $this->stock();
        $this->assertEquals(6.0, (float) $stock->shop_quantity);
        $this->assertEquals(10.0, (float) $stock->store_quantity);
        $shortStock = CurrentStock::query()
            ->where('product_code', $shortCode)
            ->where('branch_id', $this->user->branch_id)
            ->firstOrFail();
        $this->assertEquals(0.0, (float) $shortStock->shop_quantity);
        $this->assertSame(1, (int) $sale->fresh()->stock_balanced);
        $this->assertDatabaseMissing('stock_reservations', [
            'sale_id' => $sale->id,
            'released_at' => null,
        ]);

        $payload = $this->getJson('/api/v1/products/'.$this->productCode.'?sales_stock=1&branch_id='.$this->user->branch_id)
            ->assertOk()
            ->json();
        $data = $payload['data'] ?? $payload;
        $this->assertEquals(6.0, (float) $data['stock_available_shop']);
        $this->assertEquals(10.0, (float) $data['stock_available_store']);

        $retailCart = $this->openCart();
        $this->postJson("/api/v1/sales/carts/{$retailCart}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 6,
            'on_wholesale_retail' => 1,
        ])->assertCreated();

        $wholesaleCart = $this->openCart();
        $this->postJson("/api/v1/sales/carts/{$wholesaleCart}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 10,
            'on_wholesale_retail' => 0,
        ])->assertCreated();
    }
}
