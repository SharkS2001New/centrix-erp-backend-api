<?php

namespace Tests\Feature;

use App\Models\InventoryTransaction;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class StockChainReportTest extends TestCase
{
    use RefreshesErpDatabase;

    public function test_stock_chain_returns_monetary_totals_and_current_stock(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);

        $product = Product::query()->with('unit')->firstOrFail();
        $this->assertNotNull($product->unit);
        $product->unit->update(['conversion_factor' => 10]);
        $branchId = (int) $user->branch_id;

        DB::table('current_stock')->where([
            'product_code' => $product->product_code,
            'branch_id' => $branchId,
        ])->delete();

        InventoryTransaction::query()->forceCreate([
            'organization_id' => $user->organization_id,
            'branch_id' => $branchId,
            'product_code' => $product->product_code,
            'stock_location' => 'store',
            'transaction_type' => 'PURCHASE',
            'reference_type' => 'manual',
            'reference_id' => 1,
            'quantity_change' => 100,
            'quantity_before' => 0,
            'quantity_after' => 100,
            'unit_cost' => 10,
            'created_by' => $user->id,
            'created_at' => now()->subDays(3),
        ]);

        $saleId = DB::table('sales')->insertGetId([
            'organization_id' => $user->organization_id,
            'branch_id' => $branchId,
            'order_num' => 99001,
            'channel' => 'pos',
            'status' => 'completed',
            'order_total' => 50,
            'amount_paid' => 50,
            'total_vat' => 0,
            'cashier_id' => $user->id,
            'archived' => 0,
            'completed_at' => now()->subDay(),
            'created_at' => now()->subDay(),
        ]);

        DB::table('sale_items')->insert([
            'sale_id' => $saleId,
            'product_code' => $product->product_code,
            'line_no' => 1,
            'quantity' => 1,
            'selling_price' => 50,
            'discount_given' => 0,
            'product_vat' => 0,
            'amount' => 50,
        ]);

        InventoryTransaction::query()->forceCreate([
            'organization_id' => $user->organization_id,
            'branch_id' => $branchId,
            'product_code' => $product->product_code,
            'stock_location' => 'shop',
            'transaction_type' => 'POS_SALE',
            'reference_type' => 'sale',
            'reference_id' => $saleId,
            'quantity_change' => -1,
            'quantity_before' => 1,
            'quantity_after' => 0,
            'unit_cost' => 10,
            'created_by' => $user->id,
            'created_at' => now()->subDay(),
        ]);

        $from = now()->subDays(7)->toDateString();
        $to = now()->toDateString();

        $response = $this->getJson("/api/v1/reports/stock-chain?branch_id={$branchId}&from_date={$from}&to_date={$to}&q={$product->product_code}")
            ->assertOk()
            ->json();

        $row = collect($response['data'] ?? [])
            ->firstWhere('product_code', $product->product_code);

        $this->assertNotNull($row);
        $this->assertSame(100.0, (float) $row['total_received']);
        $this->assertSame(50.0, (float) $row['total_sold']);
        $this->assertSame(0.0, (float) $row['current_shop_stock']);
        $this->assertSame(100.0, (float) $row['current_store_stock']);
        $this->assertNotNull($row['first_received_at']);
        $this->assertNotNull($row['first_sold_at']);
        $this->assertNotNull($row['last_movement_at']);
    }

    public function test_stock_chain_uses_latest_receipt_cost_when_product_cost_is_zero(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);

        $product = Product::query()->with('unit')->firstOrFail();
        $product->forceFill(['last_cost_price' => 0])->save();
        $product->unit->update(['conversion_factor' => 10]);
        $branchId = (int) $user->branch_id;
        $createdAt = now()->subMinutes(1);

        DB::table('stock_receipts')->insert([
            'product_code' => $product->product_code,
            'branch_id' => $branchId,
            'organization_id' => $user->organization_id,
            'units_received' => 10,
            'stock_location' => 'store',
            'cost_price' => 80,
            'received_by' => $user->id,
            'created_at' => $createdAt,
        ]);

        DB::table('current_stock')->updateOrInsert(
            ['product_code' => $product->product_code, 'branch_id' => $branchId],
            ['shop_quantity' => 0, 'store_quantity' => 100],
        );

        InventoryTransaction::query()->create([
            'organization_id' => $user->organization_id,
            'branch_id' => $branchId,
            'product_code' => $product->product_code,
            'stock_location' => 'store',
            'transaction_type' => 'PURCHASE',
            'reference_type' => 'manual',
            'reference_id' => 10,
            'quantity_change' => 100,
            'quantity_before' => 0,
            'quantity_after' => 100,
            'unit_cost' => 80,
            'created_by' => $user->id,
            'created_at' => $createdAt,
        ]);

        $from = now()->subDays(7)->toDateString();
        $to = now()->toDateString();
        $row = collect(
            $this->getJson("/api/v1/reports/stock-chain?branch_id={$branchId}&from_date={$from}&to_date={$to}&q={$product->product_code}")
                ->assertOk()
                ->json('data') ?? [],
        )->firstWhere('product_code', $product->product_code);

        $this->assertNotNull($row);
        $this->assertSame(800.0, (float) $row['total_cost_value']);
    }

    public function test_stock_chain_shows_first_adjustment_for_opening_stock_only_product(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);

        $branchId = (int) $user->branch_id;
        $productCode = 'CHAIN-ADJ-'.uniqid();

        DB::table('products')->insert([
            'organization_id' => $user->organization_id,
            'subcategory_id' => Product::query()->value('subcategory_id'),
            'product_code' => $productCode,
            'product_name' => 'Chain Adjustment Test',
            'unit_id' => Product::query()->value('unit_id'),
            'vat_id' => Product::query()->value('vat_id'),
            'unit_price' => 100,
            'last_cost_price' => 50,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $adjustedAt = now()->subDays(10);
        InventoryTransaction::query()->forceCreate([
            'organization_id' => $user->organization_id,
            'branch_id' => $branchId,
            'product_code' => $productCode,
            'stock_location' => 'store',
            'transaction_type' => 'ADJUSTMENT',
            'reference_type' => 'opening_balance',
            'reference_id' => 1,
            'quantity_change' => 25,
            'quantity_before' => 0,
            'quantity_after' => 25,
            'unit_cost' => 50,
            'created_by' => $user->id,
            'created_at' => $adjustedAt,
        ]);

        $from = now()->subDays(30)->toDateString();
        $to = now()->toDateString();

        $row = collect(
            $this->getJson("/api/v1/reports/stock-chain?branch_id={$branchId}&from_date={$from}&to_date={$to}&q={$productCode}")
                ->assertOk()
                ->json('data') ?? [],
        )->firstWhere('product_code', $productCode);

        $this->assertNotNull($row);
        $this->assertNull($row['first_received_at']);
        $this->assertNotNull($row['first_adjustment_at']);
        $this->assertNotNull($row['first_entered_at']);
        $this->assertSame(
            $adjustedAt->toDateString(),
            substr((string) $row['first_adjustment_at'], 0, 10),
        );
    }

    public function test_stock_chain_preserves_first_receive_date_when_filtering_later_period(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);

        $product = Product::query()->firstOrFail();
        $branchId = (int) $user->branch_id;
        $firstReceiveAt = now()->subDays(90);

        InventoryTransaction::query()->forceCreate([
            'organization_id' => $user->organization_id,
            'branch_id' => $branchId,
            'product_code' => $product->product_code,
            'stock_location' => 'store',
            'transaction_type' => 'PURCHASE',
            'reference_type' => 'manual',
            'reference_id' => 2,
            'quantity_change' => 10,
            'quantity_before' => 0,
            'quantity_after' => 10,
            'unit_cost' => 5,
            'created_by' => $user->id,
            'created_at' => $firstReceiveAt,
        ]);

        InventoryTransaction::query()->forceCreate([
            'organization_id' => $user->organization_id,
            'branch_id' => $branchId,
            'product_code' => $product->product_code,
            'stock_location' => 'store',
            'transaction_type' => 'PURCHASE',
            'reference_type' => 'manual',
            'reference_id' => 3,
            'quantity_change' => 5,
            'quantity_before' => 10,
            'quantity_after' => 15,
            'unit_cost' => 5,
            'created_by' => $user->id,
            'created_at' => now()->subDays(2),
        ]);

        $from = now()->subDays(7)->toDateString();
        $to = now()->toDateString();

        $row = collect(
            $this->getJson("/api/v1/reports/stock-chain?branch_id={$branchId}&from_date={$from}&to_date={$to}&q={$product->product_code}")
                ->assertOk()
                ->json('data') ?? [],
        )->firstWhere('product_code', $product->product_code);

        $this->assertNotNull($row);
        $this->assertSame(
            $firstReceiveAt->toDateString(),
            substr((string) $row['first_received_at'], 0, 10),
        );
        $this->assertSame(25.0, (float) $row['total_received']);
    }

    public function test_stock_chain_date_window_is_inclusive_at_both_day_boundaries(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);

        $branchId = (int) $user->branch_id;
        $productCode = 'CHAIN-BOUNDARY-'.uniqid();

        // conversion_factor = 1 so total_received = qty x unit_cost (no base-unit
        // scaling), keeping the window assertion independent of UoM cost math.
        $unitId = Product::query()->value('unit_id');
        DB::table('uoms')->where('id', $unitId)->update(['conversion_factor' => 1]);

        DB::table('products')->insert([
            'organization_id' => $user->organization_id,
            'subcategory_id' => Product::query()->value('subcategory_id'),
            'product_code' => $productCode,
            'product_name' => 'Chain Boundary Test',
            'unit_id' => $unitId,
            'unit_price' => 100,
            'last_cost_price' => 10,
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $from = now()->subDays(3)->toDateString();
        $to = now()->subDays(1)->toDateString();

        // Three receipts: first instant of $from, last second of $to (both must be
        // counted), and midnight of the day after $to (must be excluded).
        foreach ([
            [$from.' 00:00:00', 10],
            [$to.' 23:59:59', 20],
            [now()->toDateString().' 00:00:00', 40], // day after $to
        ] as $index => [$createdAt, $qty]) {
            InventoryTransaction::query()->forceCreate([
                'organization_id' => $user->organization_id,
                'branch_id' => $branchId,
                'product_code' => $productCode,
                'stock_location' => 'store',
                'transaction_type' => 'PURCHASE',
                'reference_type' => 'manual',
                'reference_id' => 500 + $index,
                'quantity_change' => $qty,
                'quantity_before' => 0,
                'quantity_after' => $qty,
                'unit_cost' => 1,
                'created_by' => $user->id,
                'created_at' => $createdAt,
            ]);
        }

        $row = collect(
            $this->getJson("/api/v1/reports/stock-chain?branch_id={$branchId}&from_date={$from}&to_date={$to}&q={$productCode}")
                ->assertOk()
                ->json('data') ?? [],
        )->firstWhere('product_code', $productCode);

        $this->assertNotNull($row);
        // Only the 00:00:00-of-$from and 23:59:59-of-$to receipts fall in the window;
        // the day-after-$to receipt is excluded. total_received = (10 + 20) * cost 1
        // at conversion_factor 1.
        $this->assertSame(30.0, (float) $row['total_received']);
        $this->assertSame(
            $from,
            substr((string) $row['first_received_at'], 0, 10),
        );
        $this->assertSame(
            $to,
            substr((string) $row['last_movement_at'], 0, 10),
        );
    }

    public function test_stock_chain_accepts_non_strict_date_input_without_error(): void
    {
        // A time-bearing from_date must not 500 the endpoint: the service falls back
        // to the legacy whereDate() path for any non Y-m-d input.
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);

        $branchId = (int) $user->branch_id;

        $this->getJson("/api/v1/reports/stock-chain?branch_id={$branchId}&from_date=2026-01-01%2015:00:00&to_date=2026-12-31")
            ->assertOk();
    }
}
