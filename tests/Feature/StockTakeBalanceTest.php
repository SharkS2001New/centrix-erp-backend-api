<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\Operations\StockTakeOperationsController;
use App\Http\Middleware\EnsureOrganizationLicenseActive;
use App\Models\CurrentStock;
use App\Models\InventoryTransaction;
use App\Models\Organization;
use App\Models\Product;
use App\Models\StockTakeLine;
use App\Models\StockTakeSession;
use App\Models\User;
use App\Models\Uom;
use App\Services\Catalog\ProductStyleCatalogueService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class StockTakeBalanceTest extends TestCase
{
    use RefreshesErpDatabase;

    protected User $user;

    protected Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([EnsureOrganizationLicenseActive::class]);
        $this->user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($this->user);
        $this->product = Product::query()->firstOrFail();
        $this->product->update(['last_cost_price' => 40]);
    }

    public function test_stock_take_completion_sets_on_hand_to_counted_against_live_qty(): void
    {
        CurrentStock::query()->updateOrCreate(
            ['product_code' => $this->product->product_code, 'branch_id' => $this->user->branch_id],
            ['shop_quantity' => 25, 'store_quantity' => 0],
        );

        $session = StockTakeSession::create([
            'organization_id' => $this->user->organization_id,
            'branch_id' => $this->user->branch_id,
            'session_code' => 'ST-BAL-'.uniqid(),
            'status' => 'in_progress',
            'stock_location' => 'shop',
            'started_by' => $this->user->id,
        ]);

        // Snapshot was 10, but live is 25 after later movements — counted line must leave counted qty.
        StockTakeLine::create([
            'session_id' => $session->id,
            'product_code' => $this->product->product_code,
            'stock_location' => 'shop',
            'system_quantity' => 10,
            'counted_quantity' => 18,
            'is_counted' => true,
        ]);

        $this->postJson("/api/v1/inventory/stock-take/{$session->id}/complete")->assertOk();

        $stock = CurrentStock::query()
            ->where('product_code', $this->product->product_code)
            ->where('branch_id', $this->user->branch_id)
            ->firstOrFail();

        $this->assertSame(18.0, (float) $stock->shop_quantity);

        $line = StockTakeLine::query()->where('session_id', $session->id)->firstOrFail();
        $this->assertSame(25.0, (float) $line->system_quantity);

        $txn = InventoryTransaction::query()
            ->where('reference_type', 'stock_take_session')
            ->where('reference_id', $session->id)
            ->where('product_code', $this->product->product_code)
            ->firstOrFail();

        $this->assertSame(-7.0, (float) $txn->quantity_change);
        $this->assertSame(40.0, (float) $txn->unit_cost);
    }

    public function test_generic_stock_take_updates_apply_store_count_through_completion_workflow(): void
    {
        CurrentStock::query()->updateOrCreate(
            ['product_code' => $this->product->product_code, 'branch_id' => $this->user->branch_id],
            ['shop_quantity' => 0, 'store_quantity' => 0],
        );

        $session = StockTakeSession::create([
            'organization_id' => $this->user->organization_id,
            'branch_id' => $this->user->branch_id,
            'session_code' => 'ST-STORE-'.uniqid(),
            'status' => 'in_progress',
            'stock_location' => 'store',
            'started_by' => $this->user->id,
        ]);
        $line = StockTakeLine::create([
            'session_id' => $session->id,
            'product_code' => $this->product->product_code,
            'stock_location' => 'store',
            'system_quantity' => 0,
            'counted_quantity' => 0,
            'is_counted' => false,
        ]);

        $this->patchJson("/api/v1/stock-take-lines/{$line->id}", [
            'counted_quantity' => 7,
        ])->assertOk()->assertJsonPath('is_counted', true);

        $this->patchJson("/api/v1/stock-take-sessions/{$session->id}", [
            'status' => 'completed',
        ])->assertOk()->assertJsonPath('status', 'completed');

        $this->assertSame(0.0, (float) CurrentStock::query()
            ->where('product_code', $this->product->product_code)
            ->where('branch_id', $this->user->branch_id)
            ->value('shop_quantity'));
        $this->assertSame(7.0, (float) CurrentStock::query()
            ->where('product_code', $this->product->product_code)
            ->where('branch_id', $this->user->branch_id)
            ->value('store_quantity'));
        $this->assertDatabaseHas('inventory_transactions', [
            'product_code' => $this->product->product_code,
            'branch_id' => $this->user->branch_id,
            'stock_location' => 'store',
            'transaction_type' => 'STOCK_TAKE',
            'reference_type' => 'stock_take_session',
            'reference_id' => $session->id,
            'quantity_change' => 7,
            'quantity_after' => 7,
        ]);

        $this->patchJson("/api/v1/stock-take-lines/{$line->id}", [
            'counted_quantity' => 9,
        ])->assertUnprocessable()->assertJsonValidationErrors(['session_id']);
        $this->patchJson("/api/v1/stock-take-sessions/{$session->id}", [
            'status' => 'in_progress',
        ])->assertUnprocessable()->assertJsonValidationErrors(['status']);
    }

    public function test_store_carton_count_sets_store_pieces_and_leaves_shop_unchanged(): void
    {
        $uom = Uom::query()->create([
            'full_name' => 'Carton',
            'uom_type' => 'carton',
            'conversion_factor' => 12,
            'uses_small_packaging' => true,
            'small_packaging_label' => 'piece',
            'is_active' => true,
            'organization_id' => $this->user->organization_id,
            'created_by' => $this->user->id,
        ]);
        $this->product->update([
            'unit_id' => $uom->id,
            'manage_stock' => true,
        ]);

        // 7 cartons on hand in the store (84 pieces). Shop holds a different balance.
        CurrentStock::query()->updateOrCreate(
            ['product_code' => $this->product->product_code, 'branch_id' => $this->user->branch_id],
            ['shop_quantity' => 50, 'store_quantity' => 84],
        );

        $session = StockTakeSession::create([
            'organization_id' => $this->user->organization_id,
            'branch_id' => $this->user->branch_id,
            'session_code' => 'ST-CTN-'.uniqid(),
            'status' => 'in_progress',
            'stock_location' => 'store',
            'started_by' => $this->user->id,
        ]);
        StockTakeLine::create([
            'session_id' => $session->id,
            'product_code' => $this->product->product_code,
            'stock_location' => 'store',
            'system_quantity' => 84,
            'counted_quantity' => 120,
            'is_counted' => true,
        ]);

        $this->postJson("/api/v1/inventory/stock-take/{$session->id}/complete")->assertOk();

        $stock = CurrentStock::query()
            ->where('product_code', $this->product->product_code)
            ->where('branch_id', $this->user->branch_id)
            ->firstOrFail();

        $this->assertEqualsWithDelta(50, (float) $stock->shop_quantity, 0.001);
        $this->assertEqualsWithDelta(120, (float) $stock->store_quantity, 0.001);
        $this->assertDatabaseHas('inventory_transactions', [
            'product_code' => $this->product->product_code,
            'stock_location' => 'store',
            'transaction_type' => 'STOCK_TAKE',
            'quantity_change' => 36,
            'quantity_after' => 120,
        ]);
    }

    public function test_store_stock_take_saves_and_applies_multiple_product_counts(): void
    {
        $products = Product::query()
            ->where('organization_id', $this->user->organization_id)
            ->where('manage_stock', true)
            ->limit(2)
            ->get();
        $this->assertCount(2, $products);

        $session = StockTakeSession::create([
            'organization_id' => $this->user->organization_id,
            'branch_id' => $this->user->branch_id,
            'session_code' => 'ST-STORE-MULTI-'.uniqid(),
            'status' => 'in_progress',
            'stock_location' => 'store',
            'started_by' => $this->user->id,
        ]);
        $countLines = [];
        foreach ($products->values() as $index => $product) {
            CurrentStock::query()->updateOrCreate(
                ['product_code' => $product->product_code, 'branch_id' => $this->user->branch_id],
                ['shop_quantity' => 11, 'store_quantity' => 2],
            );
            $line = StockTakeLine::create([
                'session_id' => $session->id,
                'product_code' => $product->product_code,
                'stock_location' => 'store',
                'system_quantity' => 2,
                'counted_quantity' => 2,
                'is_counted' => false,
            ]);
            $countLines[] = [
                'id' => $line->id,
                'counted_quantity' => 7 + $index,
            ];
        }

        $this->postJson("/api/v1/inventory/stock-take/{$session->id}/save-counts", [
            'lines' => $countLines,
        ])->assertOk()->assertJsonPath('updated', 2);

        $productReads = 0;
        DB::listen(function (QueryExecuted $query) use (&$productReads): void {
            if (preg_match('/^\s*select\b/i', $query->sql) &&
                preg_match('/\bfrom\s+[`"]?products[`"]?\b/i', $query->sql)) {
                $productReads++;
            }
        });
        $this->postJson("/api/v1/inventory/stock-take/{$session->id}/complete")->assertOk();
        $this->assertLessThanOrEqual(2, $productReads);

        foreach ($products->values() as $index => $product) {
            $stock = CurrentStock::query()
                ->where('product_code', $product->product_code)
                ->where('branch_id', $this->user->branch_id)
                ->firstOrFail();
            $this->assertSame(11.0, (float) $stock->shop_quantity);
            $this->assertSame((float) (7 + $index), (float) $stock->store_quantity);
        }
    }

    public function test_generic_stock_take_creation_cannot_start_as_completed(): void
    {
        $sessionCode = 'ST-DIRECT-COMPLETE-'.uniqid();

        $this->postJson('/api/v1/stock-take-sessions', [
            'branch_id' => $this->user->branch_id,
            'session_code' => $sessionCode,
            'status' => 'completed',
            'stock_location' => 'store',
            'started_by' => $this->user->id,
        ])->assertUnprocessable()->assertJsonValidationErrors(['status']);

        $this->assertDatabaseMissing('stock_take_sessions', [
            'session_code' => $sessionCode,
            'organization_id' => $this->user->organization_id,
        ]);
    }

    public function test_uncounted_lines_do_not_rewrite_live_stock_after_sales(): void
    {
        CurrentStock::query()->updateOrCreate(
            ['product_code' => $this->product->product_code, 'branch_id' => $this->user->branch_id],
            ['shop_quantity' => 80, 'store_quantity' => 0],
        );

        $session = StockTakeSession::create([
            'organization_id' => $this->user->organization_id,
            'branch_id' => $this->user->branch_id,
            'session_code' => 'ST-SKIP-'.uniqid(),
            'status' => 'in_progress',
            'stock_location' => 'shop',
            'started_by' => $this->user->id,
        ]);

        // Prefill equals opening snapshot; never saved as counted. Live moved to 80 via sales.
        StockTakeLine::create([
            'session_id' => $session->id,
            'product_code' => $this->product->product_code,
            'stock_location' => 'shop',
            'system_quantity' => 100,
            'counted_quantity' => 100,
            'is_counted' => false,
        ]);

        $this->postJson("/api/v1/inventory/stock-take/{$session->id}/complete")->assertOk();

        $stock = CurrentStock::query()
            ->where('product_code', $this->product->product_code)
            ->where('branch_id', $this->user->branch_id)
            ->firstOrFail();

        $this->assertSame(80.0, (float) $stock->shop_quantity);

        $this->assertSame(
            0,
            InventoryTransaction::query()
                ->where('reference_type', 'stock_take_session')
                ->where('reference_id', $session->id)
                ->count(),
        );
    }

    public function test_save_counts_marks_line_as_counted(): void
    {
        $session = StockTakeSession::create([
            'organization_id' => $this->user->organization_id,
            'branch_id' => $this->user->branch_id,
            'session_code' => 'ST-SAVE-'.uniqid(),
            'status' => 'in_progress',
            'stock_location' => 'shop',
            'started_by' => $this->user->id,
        ]);

        $line = StockTakeLine::create([
            'session_id' => $session->id,
            'product_code' => $this->product->product_code,
            'stock_location' => 'shop',
            'system_quantity' => 10,
            'counted_quantity' => 10,
            'is_counted' => false,
        ]);

        $this->postJson("/api/v1/inventory/stock-take/{$session->id}/save-counts", [
            'lines' => [
                ['id' => $line->id, 'counted_quantity' => 12],
            ],
        ])->assertOk();

        $line->refresh();
        $this->assertTrue((bool) $line->is_counted);
        $this->assertSame(12.0, (float) $line->counted_quantity);
    }

    public function test_receipt_stock_take_and_adjustment_keep_location_balances_in_sync(): void
    {
        CurrentStock::query()->updateOrCreate(
            ['product_code' => $this->product->product_code, 'branch_id' => $this->user->branch_id],
            ['shop_quantity' => 7, 'store_quantity' => 10],
        );

        $this->postJson('/api/v1/inventory/receive', [
            'product_code' => $this->product->product_code,
            'branch_id' => $this->user->branch_id,
            'units_received' => 5,
            'cost_price' => 40,
            'stock_location' => 'shop',
            'invoice_number' => 'GRN-STOCK-FLOW-'.uniqid(),
        ])->assertCreated();

        $stock = CurrentStock::query()
            ->where('product_code', $this->product->product_code)
            ->where('branch_id', $this->user->branch_id)
            ->firstOrFail();
        $this->assertSame(10.0, (float) $stock->store_quantity);
        $this->assertSame(12.0, (float) $stock->shop_quantity);

        $session = StockTakeSession::create([
            'organization_id' => $this->user->organization_id,
            'branch_id' => $this->user->branch_id,
            'session_code' => 'ST-FLOW-'.uniqid(),
            'status' => 'in_progress',
            'stock_location' => 'shop',
            'started_by' => $this->user->id,
        ]);
        $line = StockTakeLine::create([
            'session_id' => $session->id,
            'product_code' => $this->product->product_code,
            'stock_location' => 'shop',
            'system_quantity' => 10,
            'counted_quantity' => 10,
            'is_counted' => false,
        ]);

        $this->postJson("/api/v1/inventory/stock-take/{$session->id}/save-counts", [
            'lines' => [
                ['id' => $line->id, 'counted_quantity' => 18],
            ],
        ])->assertOk();
        $this->postJson("/api/v1/inventory/stock-take/{$session->id}/complete")->assertOk();

        $stock = CurrentStock::query()
            ->where('product_code', $this->product->product_code)
            ->where('branch_id', $this->user->branch_id)
            ->firstOrFail();
        $this->assertSame(10.0, (float) $stock->store_quantity);
        $this->assertSame(18.0, (float) $stock->shop_quantity);

        $this->postJson('/api/v1/inventory/adjust', [
            'branch_id' => $this->user->branch_id,
            'product_code' => $this->product->product_code,
            'stock_location' => 'shop',
            'quantity_change' => -2,
            'notes' => 'Stock flow reconciliation',
        ])->assertCreated();

        $stock = CurrentStock::query()
            ->where('product_code', $this->product->product_code)
            ->where('branch_id', $this->user->branch_id)
            ->firstOrFail();
        $this->assertSame(10.0, (float) $stock->store_quantity);
        $this->assertSame(16.0, (float) $stock->shop_quantity);

        $this->assertDatabaseHas('inventory_transactions', [
            'product_code' => $this->product->product_code,
            'branch_id' => $this->user->branch_id,
            'transaction_type' => 'PURCHASE',
            'quantity_change' => 5,
        ]);
        $this->assertDatabaseHas('inventory_transactions', [
            'product_code' => $this->product->product_code,
            'branch_id' => $this->user->branch_id,
            'reference_type' => 'stock_take_session',
            'reference_id' => $session->id,
            'quantity_change' => 6,
        ]);
        $this->assertDatabaseHas('inventory_transactions', [
            'product_code' => $this->product->product_code,
            'branch_id' => $this->user->branch_id,
            'transaction_type' => 'ADJUSTMENT',
            'quantity_change' => -2,
        ]);
    }

    public function test_size_skus_keep_independent_stock_take_balances(): void
    {
        $organization = Organization::query()->findOrFail($this->user->organization_id);
        $organization->product_catalogue_mode = ProductStyleCatalogueService::MODE_STYLE_SIZE;
        $organization->save();

        $otherProduct = Product::query()
            ->where('organization_id', $this->user->organization_id)
            ->where('manage_stock', true)
            ->where('product_code', '!=', $this->product->product_code)
            ->firstOrFail();
        $styleCode = 'STOCK-TAKE-'.strtoupper(uniqid());
        $this->product->forceFill([
            'manage_stock' => true,
            'style_code' => $styleCode,
            'size_label' => '22',
        ])->save();
        $otherProduct->forceFill([
            'style_code' => $styleCode,
            'size_label' => '24',
        ])->save();

        CurrentStock::query()->updateOrCreate(
            ['product_code' => $this->product->product_code, 'branch_id' => $this->user->branch_id],
            ['shop_quantity' => 7, 'store_quantity' => 3],
        );
        CurrentStock::query()->updateOrCreate(
            ['product_code' => $otherProduct->product_code, 'branch_id' => $this->user->branch_id],
            ['shop_quantity' => 17, 'store_quantity' => 6],
        );

        $session = StockTakeSession::create([
            'organization_id' => $this->user->organization_id,
            'branch_id' => $this->user->branch_id,
            'session_code' => 'ST-SIZE-'.uniqid(),
            'status' => 'in_progress',
            'stock_location' => 'both',
            'started_by' => $this->user->id,
        ]);

        $request = Request::create('/', 'POST', ['branch_id' => $this->user->branch_id]);
        $request->setUserResolver(fn () => $this->user);
        app(StockTakeOperationsController::class)->initializeStockTakeLines($session, $request);

        $this->getJson("/api/v1/stock-take-lines?filter[session_id]={$session->id}")
            ->assertOk()
            ->assertJsonFragment([
                'product_code' => $this->product->product_code,
                'size_label' => '22',
            ])
            ->assertJsonFragment([
                'product_code' => $otherProduct->product_code,
                'size_label' => '24',
            ]);

        $lines = StockTakeLine::query()
            ->where('session_id', $session->id)
            ->whereIn('product_code', [$this->product->product_code, $otherProduct->product_code])
            ->get()
            ->keyBy(fn (StockTakeLine $line) => $line->product_code.':'.$line->stock_location);

        $this->assertCount(4, $lines);
        $this->assertSame(7.0, (float) $lines[$this->product->product_code.':shop']->system_quantity);
        $this->assertSame(3.0, (float) $lines[$this->product->product_code.':store']->system_quantity);
        $this->assertSame(17.0, (float) $lines[$otherProduct->product_code.':shop']->system_quantity);
        $this->assertSame(6.0, (float) $lines[$otherProduct->product_code.':store']->system_quantity);

        $this->postJson("/api/v1/inventory/stock-take/{$session->id}/save-counts", [
            'lines' => [
                ['id' => $lines[$this->product->product_code.':shop']->id, 'counted_quantity' => 11],
            ],
        ])->assertOk();
        app(StockTakeOperationsController::class)->completeStockTakeSession($session, $this->user);

        $this->assertSame(11.0, (float) CurrentStock::query()
            ->where('product_code', $this->product->product_code)
            ->where('branch_id', $this->user->branch_id)
            ->value('shop_quantity'));
        $this->assertSame(17.0, (float) CurrentStock::query()
            ->where('product_code', $otherProduct->product_code)
            ->where('branch_id', $this->user->branch_id)
            ->value('shop_quantity'));
        $this->assertSame(6.0, (float) CurrentStock::query()
            ->where('product_code', $otherProduct->product_code)
            ->where('branch_id', $this->user->branch_id)
            ->value('store_quantity'));
    }

    public function test_complete_stock_take_session_helper_skips_uncounted_lines(): void
    {
        CurrentStock::query()->updateOrCreate(
            ['product_code' => $this->product->product_code, 'branch_id' => $this->user->branch_id],
            ['shop_quantity' => 55, 'store_quantity' => 0],
        );

        $session = StockTakeSession::create([
            'organization_id' => $this->user->organization_id,
            'branch_id' => $this->user->branch_id,
            'session_code' => 'ST-HELPER-'.uniqid(),
            'status' => 'in_progress',
            'stock_location' => 'shop',
            'started_by' => $this->user->id,
        ]);

        StockTakeLine::create([
            'session_id' => $session->id,
            'product_code' => $this->product->product_code,
            'stock_location' => 'shop',
            'system_quantity' => 100,
            'counted_quantity' => 100,
            'is_counted' => false,
        ]);

        app(StockTakeOperationsController::class)
            ->completeStockTakeSession($session, $this->user);

        $stock = CurrentStock::query()
            ->where('product_code', $this->product->product_code)
            ->where('branch_id', $this->user->branch_id)
            ->firstOrFail();

        $this->assertSame(55.0, (float) $stock->shop_quantity);
        $this->assertSame('completed', $session->fresh()->status);
    }

    public function test_admin_can_reset_stock_take_stocks_to_zero_before_counting(): void
    {
        CurrentStock::query()->updateOrCreate(
            ['product_code' => $this->product->product_code, 'branch_id' => $this->user->branch_id],
            ['shop_quantity' => 42, 'store_quantity' => 15],
        );

        $session = StockTakeSession::create([
            'organization_id' => $this->user->organization_id,
            'branch_id' => $this->user->branch_id,
            'session_code' => 'ST-RESET-'.uniqid(),
            'status' => 'in_progress',
            'stock_location' => 'both',
            'started_by' => $this->user->id,
        ]);

        $shopLine = StockTakeLine::create([
            'session_id' => $session->id,
            'product_code' => $this->product->product_code,
            'stock_location' => 'shop',
            'system_quantity' => 42,
            'counted_quantity' => 42,
            'is_counted' => false,
        ]);
        $storeLine = StockTakeLine::create([
            'session_id' => $session->id,
            'product_code' => $this->product->product_code,
            'stock_location' => 'store',
            'system_quantity' => 15,
            'counted_quantity' => 15,
            'is_counted' => false,
        ]);

        $this->postJson("/api/v1/inventory/stock-take/{$session->id}/reset-stocks")
            ->assertOk()
            ->assertJsonPath('lines_updated', 2)
            ->assertJsonPath('ledger_adjustments', 2);

        $stock = CurrentStock::query()
            ->where('product_code', $this->product->product_code)
            ->where('branch_id', $this->user->branch_id)
            ->firstOrFail();

        $this->assertSame(0.0, (float) $stock->shop_quantity);
        $this->assertSame(0.0, (float) $stock->store_quantity);

        $shopLine->refresh();
        $storeLine->refresh();
        $this->assertSame(0.0, (float) $shopLine->system_quantity);
        $this->assertSame(0.0, (float) $shopLine->counted_quantity);
        $this->assertSame(0.0, (float) $storeLine->system_quantity);
        $this->assertSame(0.0, (float) $storeLine->counted_quantity);
    }

    public function test_reset_stock_take_stocks_rejects_saved_counts(): void
    {
        $session = StockTakeSession::create([
            'organization_id' => $this->user->organization_id,
            'branch_id' => $this->user->branch_id,
            'session_code' => 'ST-RESET-BLOCK-'.uniqid(),
            'status' => 'in_progress',
            'stock_location' => 'shop',
            'started_by' => $this->user->id,
        ]);

        StockTakeLine::create([
            'session_id' => $session->id,
            'product_code' => $this->product->product_code,
            'stock_location' => 'shop',
            'system_quantity' => 10,
            'counted_quantity' => 8,
            'is_counted' => true,
        ]);

        $this->postJson("/api/v1/inventory/stock-take/{$session->id}/reset-stocks")
            ->assertStatus(422);
    }

    public function test_stock_take_balances_amount_based_products_in_small_liquid_units(): void
    {
        $uom = Uom::query()->create([
            'conversion_factor' => 150,
            'full_name' => 'Bottle',
            'measure_name' => 'ml',
            'small_packaging_label' => 'ml',
            'uses_small_packaging' => false,
            'uom_type' => 'bottle',
            'organization_id' => $this->user->organization_id,
            'created_by' => $this->user->id,
        ]);
        $this->product->update([
            'unit_id' => $uom->id,
            'sell_on_retail' => true,
            'sell_by_amount' => true,
            'sell_by_amount_quantity' => 3,
            'sell_by_amount_price' => 100,
            'manage_stock' => true,
        ]);
        CurrentStock::query()->updateOrCreate(
            ['product_code' => $this->product->product_code, 'branch_id' => $this->user->branch_id],
            ['shop_quantity' => 153, 'store_quantity' => 0],
        );

        $session = StockTakeSession::create([
            'organization_id' => $this->user->organization_id,
            'branch_id' => $this->user->branch_id,
            'session_code' => 'ST-AMOUNT-'.uniqid(),
            'status' => 'in_progress',
            'stock_location' => 'shop',
            'started_by' => $this->user->id,
        ]);
        $line = StockTakeLine::create([
            'session_id' => $session->id,
            'product_code' => $this->product->product_code,
            'stock_location' => 'shop',
            'system_quantity' => 153,
            'counted_quantity' => 153,
            'is_counted' => false,
        ]);

        $this->getJson("/api/v1/stock-take-lines?filter[session_id]={$session->id}")
            ->assertOk()
            ->assertJsonPath('data.0.sell_by_amount', true)
            ->assertJsonPath('data.0.uses_small_packaging', false);
        $this->postJson("/api/v1/inventory/stock-take/{$session->id}/save-counts", [
            'lines' => [
                ['id' => $line->id, 'counted_quantity' => 150],
            ],
        ])->assertOk();
        $this->postJson("/api/v1/inventory/stock-take/{$session->id}/complete")->assertOk();

        $stock = CurrentStock::query()
            ->where('product_code', $this->product->product_code)
            ->where('branch_id', $this->user->branch_id)
            ->firstOrFail();
        $this->assertSame(150.0, (float) $stock->shop_quantity);
        $this->assertDatabaseHas('inventory_transactions', [
            'product_code' => $this->product->product_code,
            'reference_type' => 'stock_take_session',
            'reference_id' => $session->id,
            'quantity_change' => -3,
        ]);
    }

    public function test_both_locations_reset_then_store_receipt_then_complete_sets_each_count(): void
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

        $this->product->update([
            'manage_stock' => true,
            'track_imei' => false,
            'branch_id' => $this->user->branch_id,
        ]);
        CurrentStock::query()
            ->where('product_code', $this->product->product_code)
            ->update(['shop_quantity' => 0, 'store_quantity' => 0]);
        CurrentStock::query()->updateOrCreate(
            ['product_code' => $this->product->product_code, 'branch_id' => $this->user->branch_id],
            ['shop_quantity' => 20, 'store_quantity' => 15],
        );

        $session = StockTakeSession::create([
            'organization_id' => $this->user->organization_id,
            'branch_id' => $this->user->branch_id,
            'session_code' => 'ST-BOTH-'.uniqid(),
            'status' => 'in_progress',
            'stock_location' => 'both',
            'started_by' => $this->user->id,
        ]);
        // Store line is inserted first so it is applied before the shop line.
        // A later shop alignment must not put the store back to the receipt.
        $storeLine = StockTakeLine::create([
            'session_id' => $session->id,
            'product_code' => $this->product->product_code,
            'stock_location' => 'store',
            'system_quantity' => 15,
            'counted_quantity' => 15,
            'is_counted' => false,
        ]);
        $shopLine = StockTakeLine::create([
            'session_id' => $session->id,
            'product_code' => $this->product->product_code,
            'stock_location' => 'shop',
            'system_quantity' => 20,
            'counted_quantity' => 20,
            'is_counted' => false,
        ]);

        app(StockTakeOperationsController::class)->resetStockTakeStocksSync($session, $this->user);

        $stock = CurrentStock::query()
            ->where('product_code', $this->product->product_code)
            ->where('branch_id', $this->user->branch_id)
            ->firstOrFail();
        $this->assertEqualsWithDelta(0, (float) $stock->shop_quantity, 0.001);
        $this->assertEqualsWithDelta(0, (float) $stock->store_quantity, 0.001);

        $this->postJson('/api/v1/inventory/receive', [
            'product_code' => $this->product->product_code,
            'branch_id' => $this->user->branch_id,
            'units_received' => 12,
            'cost_price' => 40,
            'stock_location' => 'store',
            'invoice_number' => 'GRN-ST-STORE-'.uniqid(),
        ])->assertCreated();

        $stock = CurrentStock::query()
            ->where('product_code', $this->product->product_code)
            ->where('branch_id', $this->user->branch_id)
            ->firstOrFail();
        $this->assertEqualsWithDelta(0, (float) $stock->shop_quantity, 0.001);
        $this->assertEqualsWithDelta(12, (float) $stock->store_quantity, 0.001);
        $this->assertEqualsWithDelta(12, (float) $this->product->fresh()->stock_in_store, 0.001);

        $this->getJson('/api/v1/stock-take-lines?'.http_build_query([
            'filter' => ['session_id' => $session->id],
            'per_page' => 1,
        ]))
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonCount(2, 'data');

        $this->postJson("/api/v1/inventory/stock-take/{$session->id}/save-counts", [
            'lines' => [
                ['id' => $shopLine->id, 'counted_quantity' => 4],
                ['id' => $storeLine->id, 'counted_quantity' => 9],
            ],
        ])->assertOk()->assertJsonPath('updated', 2);

        $this->postJson("/api/v1/inventory/stock-take/{$session->id}/complete")->assertOk();

        $stock = CurrentStock::query()
            ->where('product_code', $this->product->product_code)
            ->where('branch_id', $this->user->branch_id)
            ->firstOrFail();
        $this->assertEqualsWithDelta(4, (float) $stock->shop_quantity, 0.001);
        $this->assertEqualsWithDelta(9, (float) $stock->store_quantity, 0.001);
        $this->assertEqualsWithDelta(4, (float) $this->product->fresh()->stock_in_shop, 0.001);
        $this->assertEqualsWithDelta(9, (float) $this->product->fresh()->stock_in_store, 0.001);
        $this->assertDatabaseHas('inventory_transactions', [
            'product_code' => $this->product->product_code,
            'branch_id' => $this->user->branch_id,
            'stock_location' => 'store',
            'transaction_type' => 'STOCK_TAKE',
            'reference_type' => 'stock_take_session',
            'reference_id' => $session->id,
            'notes' => 'Stock take variance',
            'quantity_after' => 9,
        ]);

        $this->postJson('/api/v1/inventory/receive', [
            'product_code' => $this->product->product_code,
            'branch_id' => $this->user->branch_id,
            'units_received' => 2,
            'cost_price' => 40,
            'stock_location' => 'store',
            'invoice_number' => 'GRN-ST-CLOSED-'.uniqid(),
        ])->assertCreated();

        $closedSessionLines = $this->getJson('/api/v1/stock-take-lines?'.http_build_query([
            'filter' => ['session_id' => $session->id],
            'per_page' => 1,
        ]))->assertOk()->json('data');
        $closedStoreLine = collect($closedSessionLines)->firstWhere('id', $storeLine->id);
        $this->assertEqualsWithDelta(11, (float) data_get($closedStoreLine, 'live_quantity'), 0.001);
        $this->assertEqualsWithDelta(11, (float) $this->product->fresh()->stock_in_store, 0.001);
    }
}
