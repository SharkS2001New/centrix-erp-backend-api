<?php

namespace Tests\Feature;

use App\Models\CurrentStock;
use App\Models\Damage;
use App\Models\InAppNotification;
use App\Models\InventoryTransaction;
use App\Models\InventoryTransactionLotAllocation;
use App\Models\Organization;
use App\Models\Product;
use App\Models\StockReceipt;
use App\Models\StockReceiptLotBalance;
use App\Models\User;
use App\Services\Inventory\StockReceiptLotService;
use App\Services\Inventory\StockTransferService;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class ExpiringBatchTest extends TestCase
{
    use RefreshesErpDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($this->user);
    }

    protected function setBatchTracking(bool $on): void
    {
        $org = Organization::query()->findOrFail((int) $this->user->organization_id);
        $settings = is_array($org->module_settings) ? $org->module_settings : [];
        $inventory = is_array($settings['inventory'] ?? null) ? $settings['inventory'] : [];
        $inventory['enable_receive_batch_tracking'] = $on;
        $settings['inventory'] = $inventory;
        $org->module_settings = $settings;
        $org->save();
    }

    public function test_lists_expired_and_expiring_batches_and_clears_with_write_off(): void
    {
        $this->setBatchTracking(true);

        $product = Product::query()->whereNull('deleted_at')->firstOrFail();
        $orgId = (int) $this->user->organization_id;
        $branchId = (int) $this->user->branch_id;

        CurrentStock::query()->updateOrCreate(
            ['product_code' => $product->product_code, 'branch_id' => $branchId],
            ['shop_quantity' => 0, 'store_quantity' => 20],
        );

        $expired = StockReceipt::create([
            'product_code' => $product->product_code,
            'branch_id' => $branchId,
            'organization_id' => $orgId,
            'units_received' => 5,
            'stock_location' => 'store',
            'invoice_number' => 'GRN-EXP-1',
            'batch_no' => 'LOT-EXPIRED',
            'expiry_date' => Carbon::today()->subDays(3)->toDateString(),
            'cost_price' => 10,
            'received_by' => $this->user->id,
            'created_at' => now(),
        ]);
        StockReceiptLotBalance::create([
            'stock_receipt_id' => $expired->id,
            'organization_id' => $orgId,
            'product_code' => $product->product_code,
            'branch_id' => $branchId,
            'stock_location' => 'store',
            'quantity_on_hand' => 5,
        ]);

        $soon = StockReceipt::create([
            'product_code' => $product->product_code,
            'branch_id' => $branchId,
            'organization_id' => $orgId,
            'units_received' => 4,
            'stock_location' => 'store',
            'invoice_number' => 'GRN-EXP-2',
            'batch_no' => 'LOT-SOON',
            'expiry_date' => Carbon::today()->addDays(10)->toDateString(),
            'cost_price' => 12,
            'received_by' => $this->user->id,
            'created_at' => now(),
        ]);
        StockReceiptLotBalance::create([
            'stock_receipt_id' => $soon->id,
            'organization_id' => $orgId,
            'product_code' => $product->product_code,
            'branch_id' => $branchId,
            'stock_location' => 'store',
            'quantity_on_hand' => 4,
        ]);

        $list = $this->getJson('/api/v1/inventory/expiring-batches?status=open&within_days=30')
            ->assertOk()
            ->json('data');

        $this->assertGreaterThanOrEqual(2, count($list));
        $codes = collect($list)->pluck('batch_no')->all();
        $this->assertContains('LOT-EXPIRED', $codes);
        $this->assertContains('LOT-SOON', $codes);

        $expiredRow = collect($list)->firstWhere('batch_no', 'LOT-EXPIRED');
        $this->assertSame(5.0, (float) $expiredRow['on_hand']);

        $before = (float) CurrentStock::query()
            ->where('product_code', $product->product_code)
            ->where('branch_id', $branchId)
            ->value('store_quantity');

        $clear = $this->postJson("/api/v1/inventory/expiring-batches/{$expiredRow['id']}/clear", [
            'quantity' => 5,
        ])->assertOk()->json();

        $this->assertSame('cleared', $clear['receipt']['status'] ?? null);
        $this->assertNotNull($clear['damage']['id'] ?? null);

        $after = (float) CurrentStock::query()
            ->where('product_code', $product->product_code)
            ->where('branch_id', $branchId)
            ->value('store_quantity');

        $this->assertEqualsWithDelta($before - 5, $after, 0.001);
        $this->assertTrue(
            Damage::query()->whereKey($clear['damage']['id'])->exists(),
        );

        $this->assertNotNull(
            StockReceiptLotBalance::query()
                ->where('stock_receipt_id', $expired->id)
                ->value('cleared_at'),
        );
    }

    public function test_expiring_filter_supports_one_two_and_three_calendar_months(): void
    {
        $this->setBatchTracking(true);
        $product = Product::query()->whereNull('deleted_at')->firstOrFail();
        $orgId = (int) $this->user->organization_id;
        $branchId = (int) $this->user->branch_id;

        foreach ([1, 2, 3] as $month) {
            $receipt = StockReceipt::create([
                'product_code' => $product->product_code,
                'branch_id' => $branchId,
                'organization_id' => $orgId,
                'units_received' => 1,
                'stock_location' => 'store',
                'invoice_number' => "GRN-EXP-{$month}-MONTH",
                'batch_no' => "LOT-EXP-{$month}-MONTH",
                'expiry_date' => Carbon::today()->addMonthsNoOverflow($month)->toDateString(),
                'cost_price' => 10,
                'received_by' => $this->user->id,
                'created_at' => now(),
            ]);
            StockReceiptLotBalance::create([
                'stock_receipt_id' => $receipt->id,
                'organization_id' => $orgId,
                'product_code' => $product->product_code,
                'branch_id' => $branchId,
                'stock_location' => 'store',
                'quantity_on_hand' => 1,
            ]);
        }

        $batchesForHorizon = fn (int $months) => collect(
            $this->getJson("/api/v1/inventory/expiring-batches?status=expiring&within_months={$months}")
                ->assertOk()
                ->json('data'),
        )->pluck('batch_no')->all();

        $this->assertContains('LOT-EXP-1-MONTH', $batchesForHorizon(1));
        $this->assertNotContains('LOT-EXP-2-MONTH', $batchesForHorizon(1));
        $this->assertContains('LOT-EXP-2-MONTH', $batchesForHorizon(2));
        $this->assertNotContains('LOT-EXP-3-MONTH', $batchesForHorizon(2));
        $this->assertContains('LOT-EXP-3-MONTH', $batchesForHorizon(3));

        $this->getJson('/api/v1/inventory/expiring-batches?within_months=4')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['within_months']);
    }

    public function test_deleted_products_are_excluded_before_expiring_batch_pagination(): void
    {
        $this->setBatchTracking(true);
        $active = Product::query()->where('organization_id', $this->user->organization_id)->firstOrFail();
        $deleted = $active->replicate(['id']);
        $deleted->product_code = 'EXPIRY-DELETED-TEST';
        $deleted->save();

        foreach ([$active, $deleted] as $index => $product) {
            $receipt = StockReceipt::create([
                'product_code' => $product->product_code,
                'branch_id' => $this->user->branch_id,
                'organization_id' => $this->user->organization_id,
                'units_received' => 1,
                'stock_location' => 'store',
                'invoice_number' => "EXPIRY-DELETE-TEST-{$index}",
                'batch_no' => "EXPIRY-DELETE-TEST-{$index}",
                'expiry_date' => Carbon::today()->addDays($index + 1)->toDateString(),
                'cost_price' => 10,
                'received_by' => $this->user->id,
            ]);
            StockReceiptLotBalance::create([
                'stock_receipt_id' => $receipt->id,
                'organization_id' => $this->user->organization_id,
                'product_code' => $product->product_code,
                'branch_id' => $this->user->branch_id,
                'stock_location' => 'store',
                'quantity_on_hand' => 1,
            ]);
        }
        $deleted->delete();

        foreach (['open', 'all'] as $status) {
            $this->getJson("/api/v1/inventory/expiring-batches?status={$status}&q=EXPIRY-DELETE-TEST&per_page=1")
                ->assertOk()
                ->assertJsonPath('total', 1)
                ->assertJsonPath('last_page', 1)
                ->assertJsonPath('data.0.batch_no', 'EXPIRY-DELETE-TEST-0');
        }
        $deleted->restore();
        $this->getJson('/api/v1/inventory/expiring-batches?status=open&q=EXPIRY-DELETE-TEST&per_page=1')
            ->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('last_page', 2);
    }

    public function test_lot_balances_follow_stock_transfers_and_stock_outflows(): void
    {
        $this->setBatchTracking(true);
        $product = Product::query()->whereNull('deleted_at')->firstOrFail();
        $branchId = (int) $this->user->branch_id;
        CurrentStock::query()->updateOrCreate(
            ['product_code' => $product->product_code, 'branch_id' => $branchId],
            ['shop_quantity' => 0, 'store_quantity' => 0],
        );

        $receipt = $this->postJson('/api/v1/inventory/receive', [
            'product_code' => $product->product_code,
            'branch_id' => $branchId,
            'units_received' => 10,
            'cost_price' => 10,
            'stock_location' => 'store',
            'invoice_number' => 'GRN-LOT-MOVEMENT',
            'batch_no' => 'LOT-MOVE-1',
            'expiry_date' => Carbon::today()->addDays(8)->toDateString(),
        ])->assertCreated()->json();

        $initialLocation = (string) $receipt['stock_location'];
        $otherLocation = $initialLocation === 'store' ? 'shop' : 'store';
        $initialQuantityColumn = $initialLocation === 'store' ? 'store_quantity' : 'shop_quantity';
        $this->assertEqualsWithDelta(
            10,
            (float) CurrentStock::query()
                ->where('product_code', $product->product_code)
                ->where('branch_id', $branchId)
                ->value($initialQuantityColumn),
            0.001,
        );

        $lots = app(StockTransferService::class);
        $lots->transfer($branchId, $product->product_code, 4, $initialLocation, $otherLocation, $this->user);
        $lots->transfer($branchId, $product->product_code, 1, $otherLocation, 'internal_use', $this->user);

        $balances = StockReceiptLotBalance::query()
            ->where('stock_receipt_id', $receipt['id'])
            ->get()
            ->keyBy('stock_location');
        $this->assertEqualsWithDelta(6, (float) $balances[$initialLocation]->quantity_on_hand, 0.001);
        $this->assertEqualsWithDelta(3, (float) $balances[$otherLocation]->quantity_on_hand, 0.001);

        $listed = $this->getJson('/api/v1/inventory/expiring-batches?status=open&within_days=30')
            ->assertOk()
            ->json('data');
        $lotRows = collect($listed)->where('batch_no', 'LOT-MOVE-1');
        $this->assertCount(2, $lotRows);
        $this->assertEqualsCanonicalizing([3.0, 6.0], $lotRows->pluck('on_hand')->map(fn ($qty) => (float) $qty)->all());
    }

    public function test_stock_adjustment_tracks_and_reduces_the_selected_batch(): void
    {
        $this->setBatchTracking(true);
        $product = Product::query()->whereNull('deleted_at')->firstOrFail();
        $branchId = (int) $this->user->branch_id;
        CurrentStock::query()->updateOrCreate(
            ['product_code' => $product->product_code, 'branch_id' => $branchId],
            ['shop_quantity' => 5, 'store_quantity' => 0],
        );

        $adjustment = [
            'branch_id' => $branchId,
            'product_code' => $product->product_code,
            'stock_location' => 'shop',
            'batch_no' => 'COUNT-LOT-1',
            'expiry_date' => Carbon::today()->addMonths(3)->toDateString(),
        ];

        $this->postJson('/api/v1/inventory/adjust', [
            ...$adjustment,
            'quantity_change' => 5,
        ])->assertCreated();

        $receipt = StockReceipt::query()
            ->where('product_code', $product->product_code)
            ->where('batch_no', 'COUNT-LOT-1')
            ->firstOrFail();
        $balance = StockReceiptLotBalance::query()
            ->where('stock_receipt_id', $receipt->id)
            ->firstOrFail();
        $this->assertEqualsWithDelta(5, (float) $balance->quantity_on_hand, 0.001);
        $this->assertEqualsWithDelta(10, (float) CurrentStock::query()
            ->where('product_code', $product->product_code)
            ->where('branch_id', $branchId)
            ->value('shop_quantity'), 0.001);

        $this->postJson('/api/v1/inventory/adjust', [
            ...$adjustment,
            'quantity_change' => -2,
        ])->assertCreated();

        $this->assertEqualsWithDelta(3, (float) $balance->fresh()->quantity_on_hand, 0.001);
        $this->assertEqualsWithDelta(8, (float) CurrentStock::query()
            ->where('product_code', $product->product_code)
            ->where('branch_id', $branchId)
            ->value('shop_quantity'), 0.001);

        $this->postJson('/api/v1/inventory/adjust', [
            ...array_diff_key($adjustment, [
                'batch_no' => true,
                'expiry_date' => true,
            ]),
            'quantity_change' => 1,
        ])->assertUnprocessable()->assertJsonValidationErrors([
            'batch_no',
            'expiry_date',
        ]);

        $this->postJson('/api/v1/inventory/adjust', [
            ...$adjustment,
            'quantity_change' => -4,
        ])->assertUnprocessable()->assertJsonValidationErrors(['batch_no']);

        $this->assertEqualsWithDelta(3, (float) $balance->fresh()->quantity_on_hand, 0.001);
        $this->assertEqualsWithDelta(8, (float) CurrentStock::query()
            ->where('product_code', $product->product_code)
            ->where('branch_id', $branchId)
            ->value('shop_quantity'), 0.001);
    }

    public function test_daily_expiry_alerts_are_sent_once_only_for_batches_with_stock(): void
    {
        $this->setBatchTracking(true);
        $product = Product::query()->whereNull('deleted_at')->firstOrFail();
        $orgId = (int) $this->user->organization_id;
        $branchId = (int) $this->user->branch_id;
        $receipt = StockReceipt::create([
            'product_code' => $product->product_code,
            'branch_id' => $branchId,
            'organization_id' => $orgId,
            'units_received' => 3,
            'stock_location' => 'store',
            'invoice_number' => 'GRN-ALERT-1',
            'batch_no' => 'LOT-ALERT-1',
            'expiry_date' => Carbon::today()->subDay()->toDateString(),
            'cost_price' => 10,
            'received_by' => $this->user->id,
        ]);
        StockReceiptLotBalance::create([
            'stock_receipt_id' => $receipt->id,
            'organization_id' => $orgId,
            'product_code' => $product->product_code,
            'branch_id' => $branchId,
            'stock_location' => 'store',
            'quantity_on_hand' => 2,
        ]);

        $this->artisan('erp:notify-expiring-stock', ['--organization' => $orgId])
            ->assertExitCode(0);
        $this->artisan('erp:notify-expiring-stock', ['--organization' => $orgId])
            ->assertExitCode(0);

        $alerts = InAppNotification::query()
            ->where('organization_id', $orgId)
            ->where('title', 'Inventory expiry alert')
            ->where('action_url', '/inventory/expiring')
            ->get();
        $this->assertNotEmpty($alerts);
        $this->assertSame(
            1,
            InAppNotification::query()
                ->where('organization_id', $orgId)
                ->where('user_id', $this->user->id)
                ->where('title', 'Inventory expiry alert')
                ->whereDate('created_at', Carbon::today())
                ->count(),
        );
        $this->assertStringContainsString('1 expired', $alerts->first()->message);
    }

    public function test_partial_transaction_restores_cannot_restore_more_than_the_original_lot_deduction(): void
    {
        $product = Product::query()->whereNull('deleted_at')->firstOrFail();
        $orgId = (int) $this->user->organization_id;
        $branchId = (int) $this->user->branch_id;
        $receipt = StockReceipt::create([
            'product_code' => $product->product_code,
            'branch_id' => $branchId,
            'organization_id' => $orgId,
            'units_received' => 4,
            'stock_location' => 'shop',
            'invoice_number' => 'GRN-LOT-RESTORE',
            'batch_no' => 'LOT-RESTORE-1',
            'expiry_date' => Carbon::today()->addDays(8)->toDateString(),
            'cost_price' => 10,
            'received_by' => $this->user->id,
        ]);
        $balance = StockReceiptLotBalance::create([
            'stock_receipt_id' => $receipt->id,
            'organization_id' => $orgId,
            'product_code' => $product->product_code,
            'branch_id' => $branchId,
            'stock_location' => 'shop',
            'quantity_on_hand' => 0,
        ]);
        $source = InventoryTransaction::create([
            'organization_id' => $orgId,
            'branch_id' => $branchId,
            'product_code' => $product->product_code,
            'stock_location' => 'shop',
            'transaction_type' => 'TRANSFER',
            'reference_type' => 'transfer',
            'quantity_change' => -4,
            'quantity_before' => 4,
            'quantity_after' => 0,
            'created_by' => $this->user->id,
        ]);
        InventoryTransactionLotAllocation::create([
            'inventory_transaction_id' => $source->id,
            'stock_receipt_id' => $receipt->id,
            'organization_id' => $orgId,
            'product_code' => $product->product_code,
            'branch_id' => $branchId,
            'stock_location' => 'shop',
            'quantity_change' => -4,
        ]);

        $lots = app(StockReceiptLotService::class);
        foreach ([1, 2] as $index) {
            $restore = InventoryTransaction::create([
                'organization_id' => $orgId,
                'branch_id' => $branchId,
                'product_code' => $product->product_code,
                'stock_location' => 'shop',
                'transaction_type' => 'RETURN',
                'reference_type' => 'supplier_return_reversal',
                'quantity_change' => 3,
                'quantity_before' => ($index - 1) * 3,
                'quantity_after' => $index * 3,
                'created_by' => $this->user->id,
            ]);
            $lots->apply($restore, ['lot_source_transaction_id' => $source->id]);
        }

        $this->assertEqualsWithDelta(4, (float) $balance->fresh()->quantity_on_hand, 0.001);
    }

    public function test_sales_can_use_untracked_stock_without_consuming_expired_batches(): void
    {
        $product = Product::query()->whereNull('deleted_at')->firstOrFail();
        $orgId = (int) $this->user->organization_id;
        $branchId = (int) $this->user->branch_id;
        $receipt = StockReceipt::create([
            'product_code' => $product->product_code,
            'branch_id' => $branchId,
            'organization_id' => $orgId,
            'units_received' => 2,
            'stock_location' => 'shop',
            'batch_no' => 'EXPIRED',
            'expiry_date' => Carbon::today()->subDay()->toDateString(),
            'received_by' => $this->user->id,
        ]);
        $balance = StockReceiptLotBalance::create([
            'stock_receipt_id' => $receipt->id,
            'organization_id' => $orgId,
            'product_code' => $product->product_code,
            'branch_id' => $branchId,
            'stock_location' => 'shop',
            'quantity_on_hand' => 2,
        ]);
        $sale = InventoryTransaction::create([
            'organization_id' => $orgId,
            'branch_id' => $branchId,
            'product_code' => $product->product_code,
            'stock_location' => 'shop',
            'transaction_type' => 'MOBILE_SALE',
            'reference_type' => 'sale',
            'quantity_change' => -3,
            'quantity_before' => 5,
            'quantity_after' => 2,
            'created_by' => $this->user->id,
        ]);

        app(StockReceiptLotService::class)->apply($sale, []);
        $this->assertEqualsWithDelta(2, (float) $balance->fresh()->quantity_on_hand, 0.001);
        $this->assertFalse(InventoryTransactionLotAllocation::where('inventory_transaction_id', $sale->id)->exists());
    }

    public function test_sales_use_unexpired_batches_and_block_when_only_expired_stock_could_cover_them(): void
    {
        $product = Product::query()->whereNull('deleted_at')->firstOrFail();
        $organizationId = (int) $this->user->organization_id;
        $branchId = (int) $this->user->branch_id;
        $expiredReceipt = StockReceipt::create([
            'product_code' => $product->product_code,
            'branch_id' => $branchId,
            'organization_id' => $organizationId,
            'units_received' => 2,
            'stock_location' => 'shop',
            'invoice_number' => 'GRN-EXPIRED-SALE',
            'batch_no' => 'LOT-EXPIRED-SALE',
            'expiry_date' => Carbon::today()->subDay()->toDateString(),
            'cost_price' => 10,
            'received_by' => $this->user->id,
        ]);
        $expiredBalance = StockReceiptLotBalance::create([
            'stock_receipt_id' => $expiredReceipt->id,
            'organization_id' => $organizationId,
            'product_code' => $product->product_code,
            'branch_id' => $branchId,
            'stock_location' => 'shop',
            'quantity_on_hand' => 2,
        ]);
        $validReceipt = StockReceipt::create([
            'product_code' => $product->product_code,
            'branch_id' => $branchId,
            'organization_id' => $organizationId,
            'units_received' => 3,
            'stock_location' => 'shop',
            'invoice_number' => 'GRN-VALID-SALE',
            'batch_no' => 'LOT-VALID-SALE',
            'expiry_date' => Carbon::today()->addDays(10)->toDateString(),
            'cost_price' => 10,
            'received_by' => $this->user->id,
        ]);
        $validBalance = StockReceiptLotBalance::create([
            'stock_receipt_id' => $validReceipt->id,
            'organization_id' => $organizationId,
            'product_code' => $product->product_code,
            'branch_id' => $branchId,
            'stock_location' => 'shop',
            'quantity_on_hand' => 3,
        ]);

        $sale = InventoryTransaction::create([
            'organization_id' => $organizationId,
            'branch_id' => $branchId,
            'product_code' => $product->product_code,
            'stock_location' => 'shop',
            'transaction_type' => 'MOBILE_SALE',
            'reference_type' => 'sale',
            'quantity_change' => -2,
            'quantity_before' => 5,
            'quantity_after' => 3,
            'created_by' => $this->user->id,
        ]);
        app(StockReceiptLotService::class)->apply($sale, []);

        $allocation = InventoryTransactionLotAllocation::query()
            ->where('inventory_transaction_id', $sale->id)
            ->firstOrFail();
        $this->assertSame((int) $validReceipt->id, (int) $allocation->stock_receipt_id);
        $this->assertEqualsWithDelta(-2, (float) $allocation->quantity_change, 0.001);
        $this->assertEqualsWithDelta(1, (float) $validBalance->fresh()->quantity_on_hand, 0.001);
        $this->assertEqualsWithDelta(2, (float) $expiredBalance->fresh()->quantity_on_hand, 0.001);

        $blockedSale = InventoryTransaction::create([
            'organization_id' => $organizationId,
            'branch_id' => $branchId,
            'product_code' => $product->product_code,
            'stock_location' => 'shop',
            'transaction_type' => 'MOBILE_SALE',
            'reference_type' => 'sale',
            'quantity_change' => -2,
            'quantity_before' => 3,
            'quantity_after' => 1,
            'created_by' => $this->user->id,
        ]);

        try {
            app(StockReceiptLotService::class)->apply($blockedSale, []);
            $this->fail('Sales must not consume expired batches.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString(
                'expired batch stock',
                $exception->errors()['batch_no'][0] ?? '',
            );
        }

        $explicitBatchSale = InventoryTransaction::create([
            'organization_id' => $organizationId,
            'branch_id' => $branchId,
            'product_code' => $product->product_code,
            'stock_location' => 'shop',
            'transaction_type' => 'MOBILE_SALE',
            'reference_type' => 'sale',
            'quantity_change' => -1,
            'quantity_before' => 3,
            'quantity_after' => 2,
            'created_by' => $this->user->id,
        ]);
        try {
            app(StockReceiptLotService::class)->apply($explicitBatchSale, [
                'stock_lot_balance_id' => $expiredBalance->id,
            ]);
            $this->fail('Sales must not explicitly consume an expired batch.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString(
                'expired batch stock',
                $exception->errors()['batch_no'][0] ?? '',
            );
        }

        $this->assertEqualsWithDelta(1, (float) $validBalance->fresh()->quantity_on_hand, 0.001);
        $this->assertEqualsWithDelta(2, (float) $expiredBalance->fresh()->quantity_on_hand, 0.001);
    }
}
