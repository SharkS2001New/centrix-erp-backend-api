<?php

namespace Tests\Feature;

use App\Models\CustomerInvoice;
use App\Models\CustomerReturn;
use App\Models\Organization;
use App\Models\PlatformSubscription;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\User;
use App\Services\Accounting\CustomerInvoiceService;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class CustomerReturnTest extends TestCase
{
    use RefreshesErpDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::where('username', 'admin')->firstOrFail();
        $this->ensureActiveSubscription($this->user);
        Sanctum::actingAs($this->user);
    }

    protected function ensureActiveSubscription(User $user): void
    {
        $org = Organization::query()->find($user->organization_id);
        if (! $org) {
            return;
        }

        PlatformSubscription::query()->firstOrCreate(
            ['organization_id' => $org->id],
            [
                'status' => 'active',
                'seat_count' => 5,
                'current_period_start' => now()->toDateString(),
                'current_period_end' => now()->addYear()->toDateString(),
                'is_trial' => false,
            ],
        );
    }

    public function test_create_and_approve_customer_return_restock(): void
    {
        $product = Product::firstOrFail();
        $sale = Sale::query()->where('status', 'completed')->first();
        if (! $sale) {
            $sale = Sale::query()->firstOrFail();
            $sale->update(['status' => 'completed']);
        }

        SaleItem::query()->updateOrInsert(
            ['sale_id' => $sale->id, 'product_code' => $product->product_code],
            [
                'line_no' => 1,
                'quantity' => 5,
                'selling_price' => 100,
                'amount' => 500,
                'product_vat' => 0,
                'discount_given' => 0,
            ],
        );
        $sale->update(['order_total' => 500, 'amount_paid' => 500, 'payment_status' => 'paid']);

        DB::table('current_stock')->updateOrInsert(
            ['product_code' => $product->product_code, 'branch_id' => $sale->branch_id],
            ['shop_quantity' => 10, 'store_quantity' => 20],
        );
        $stockBefore = DB::table('current_stock')
            ->where('product_code', $product->product_code)
            ->where('branch_id', $sale->branch_id)
            ->first();

        $created = $this->postJson('/api/v1/customer-returns', [
            'sale_id' => $sale->id,
            'return_date' => '2026-06-11',
            'refund_method' => 'CASH',
            'reason' => 'Damaged Product',
            'lines' => [
                [
                    'product_code' => $product->product_code,
                    'product_name' => $product->product_name,
                    'quantity_sold' => 5,
                    'return_qty' => 2,
                    'unit_price' => 100,
                    'amount' => 200,
                ],
            ],
        ])->assertCreated();

        $returnId = $created->json('id');
        $this->assertSame('pending', $created->json('status'));
        $this->assertStringStartsWith('RET-', $created->json('return_no'));

        $this->postJson("/api/v1/customer-returns/{$returnId}/approve")->assertOk()
            ->assertJsonPath('status', 'approved');

        $this->assertDatabaseHas('returns', [
            'sale_id' => $sale->id,
            'product_code' => $product->product_code,
            'quantity' => 2,
        ]);

        $this->assertDatabaseHas('inventory_transactions', [
            'product_code' => $product->product_code,
            'transaction_type' => 'RETURN',
            'reference_type' => 'customer_return',
            'reference_id' => $returnId,
        ]);
        $returnLocation = DB::table('inventory_transactions')
            ->where('reference_type', 'customer_return')
            ->where('reference_id', $returnId)
            ->value('stock_location');
        $stockColumn = $returnLocation === 'store' ? 'store_quantity' : 'shop_quantity';
        $this->assertSame(
            (float) $stockBefore->{$stockColumn} + 2.0,
            (float) DB::table('current_stock')
                ->where('product_code', $product->product_code)
                ->where('branch_id', $sale->branch_id)
                ->value($stockColumn),
        );

        $line = \App\Models\CustomerReturnLine::query()
            ->where('customer_return_id', $returnId)
            ->where('product_code', $product->product_code)
            ->first();
        $this->assertNotNull($line?->legacy_return_id);

        $saleItem = SaleItem::query()
            ->where('sale_id', $sale->id)
            ->where('product_code', $product->product_code)
            ->first();
        $this->assertSame(3.0, (float) $saleItem->quantity);
        $this->assertSame(300.0, (float) $saleItem->amount);

        $sale->refresh();
        $this->assertSame(300.0, (float) $sale->order_total);
        $this->assertSame(300.0, (float) $sale->amount_paid);

        $this->postJson("/api/v1/customer-returns/{$returnId}/reject", [
            'reason' => 'Reversing approved return',
        ])->assertOk()->assertJsonPath('status', 'rejected');

        $this->assertDatabaseHas('inventory_transactions', [
            'product_code' => $product->product_code,
            'transaction_type' => 'RETURN',
            'reference_type' => 'customer_return_reversal',
            'reference_id' => $returnId,
            'quantity_change' => -2,
        ]);
        $this->assertSame(
            (float) $stockBefore->{$stockColumn},
            (float) DB::table('current_stock')
                ->where('product_code', $product->product_code)
                ->where('branch_id', $sale->branch_id)
                ->value($stockColumn),
        );
    }

    public function test_legacy_return_record_endpoint_restocks_inventory(): void
    {
        $product = Product::query()
            ->where('organization_id', $this->user->organization_id)
            ->firstOrFail();
        $product->update(['manage_stock' => true]);
        $branchId = (int) $this->user->branch_id;

        DB::table('current_stock')->updateOrInsert(
            ['product_code' => $product->product_code, 'branch_id' => $branchId],
            ['shop_quantity' => 10, 'store_quantity' => 20],
        );

        $this->postJson('/api/v1/returns', [
            'branch_id' => $branchId,
            'product_code' => $product->product_code,
            'quantity' => 2,
            'amount' => 200,
            'reason' => 'Customer return',
            'return_type' => 'PREVIOUS',
            'returned_by' => $this->user->id,
            'stock_location' => 'shop',
        ])->assertCreated();

        $this->assertSame(
            12.0,
            (float) DB::table('current_stock')
                ->where('product_code', $product->product_code)
                ->where('branch_id', $branchId)
                ->value('shop_quantity'),
        );
        $this->assertDatabaseHas('inventory_transactions', [
            'product_code' => $product->product_code,
            'branch_id' => $branchId,
            'transaction_type' => 'RETURN',
            'reference_type' => 'return',
            'quantity_change' => 2,
        ]);
    }

    public function test_full_return_cancels_the_related_sale(): void
    {
        $product = Product::firstOrFail();
        $sale = Sale::query()->where('status', 'completed')->first();
        if (! $sale) {
            $sale = Sale::query()->firstOrFail();
            $sale->update(['status' => 'completed']);
        }

        SaleItem::query()->updateOrInsert(
            ['sale_id' => $sale->id, 'product_code' => $product->product_code],
            [
                'line_no' => 1,
                'quantity' => 5,
                'selling_price' => 100,
                'amount' => 500,
                'product_vat' => 0,
                'discount_given' => 0,
            ],
        );
        SaleItem::query()
            ->where('sale_id', $sale->id)
            ->where('product_code', '!=', $product->product_code)
            ->delete();
        $sale->update(['order_total' => 500, 'amount_paid' => 500, 'payment_status' => 'paid']);

        $created = $this->postJson('/api/v1/customer-returns', [
            'sale_id' => $sale->id,
            'return_date' => '2026-06-13',
            'refund_method' => 'CASH',
            'reason' => 'Full order return',
            'lines' => [
                [
                    'product_code' => $product->product_code,
                    'product_name' => $product->product_name,
                    'quantity_sold' => 5,
                    'return_qty' => 5,
                    'unit_price' => 100,
                    'amount' => 500,
                ],
            ],
        ])->assertCreated();

        $this->postJson("/api/v1/customer-returns/{$created->json('id')}/approve")
            ->assertOk()
            ->assertJsonPath('status', 'approved');

        $sale->refresh();
        $this->assertSame(0.0, (float) $sale->order_total);
        $this->assertSame('cancelled', (string) $sale->status);

        // Full return = cancel order → AR invoice must be voided / hidden from Accounting.
        $invoice = \App\Models\CustomerInvoice::query()
            ->where('sale_id', $sale->id)
            ->orderByDesc('id')
            ->first();
        if ($invoice) {
            $this->assertNotNull($invoice->deleted_at, 'Full-return AR invoice should be soft-deleted');
        }

        $listed = $this->getJson('/api/v1/customer-invoices?per_page=200')
            ->assertOk()
            ->json('data');
        $listedSaleIds = collect($listed)->pluck('sale_id')->map(fn ($id) => (int) $id)->all();
        $this->assertNotContains((int) $sale->id, $listedSaleIds);
    }

    public function test_approve_customer_return_restocks_even_when_shop_stock_is_negative(): void
    {
        $product = Product::firstOrFail();
        $sale = Sale::query()->where('status', 'completed')->first();
        if (! $sale) {
            $sale = Sale::query()->firstOrFail();
            $sale->update(['status' => 'completed']);
        }

        SaleItem::query()->updateOrInsert(
            ['sale_id' => $sale->id, 'product_code' => $product->product_code],
            [
                'line_no' => 1,
                'quantity' => 5,
                'selling_price' => 100,
                'amount' => 500,
                'product_vat' => 0,
                'discount_given' => 0,
            ],
        );
        $sale->update(['order_total' => 500, 'amount_paid' => 500, 'payment_status' => 'paid']);

        \Illuminate\Support\Facades\DB::table('current_stock')->updateOrInsert(
            ['product_code' => $product->product_code, 'branch_id' => $this->user->branch_id],
            ['shop_quantity' => -10, 'store_quantity' => 0],
        );

        $created = $this->postJson('/api/v1/customer-returns', [
            'sale_id' => $sale->id,
            'return_date' => '2026-06-12',
            'refund_method' => 'CASH',
            'reason' => 'Customer changed mind',
            'lines' => [
                [
                    'product_code' => $product->product_code,
                    'product_name' => $product->product_name,
                    'quantity_sold' => 5,
                    'return_qty' => 2,
                    'unit_price' => 100,
                    'amount' => 200,
                ],
            ],
        ])->assertCreated();

        $returnId = $created->json('id');

        $this->postJson("/api/v1/customer-returns/{$returnId}/approve")
            ->assertOk()
            ->assertJsonPath('status', 'approved');

        $this->assertDatabaseHas('inventory_transactions', [
            'product_code' => $product->product_code,
            'transaction_type' => 'RETURN',
            'reference_type' => 'customer_return',
            'reference_id' => $returnId,
            'quantity_change' => 2,
        ]);
    }

    public function test_cannot_return_more_than_remaining_quantity(): void
    {
        $product = Product::firstOrFail();
        $sale = Sale::query()->where('status', 'completed')->first() ?? Sale::query()->firstOrFail();
        $sale->update(['status' => 'completed']);

        SaleItem::query()->updateOrInsert(
            ['sale_id' => $sale->id, 'product_code' => $product->product_code],
            [
                'line_no' => 1,
                'quantity' => 3,
                'selling_price' => 100,
                'amount' => 300,
                'product_vat' => 0,
                'discount_given' => 0,
            ],
        );
        $sale->update(['order_total' => 300, 'amount_paid' => 300, 'payment_status' => 'paid']);

        $first = $this->postJson('/api/v1/customer-returns', [
            'sale_id' => $sale->id,
            'reason' => 'Damaged Product',
            'lines' => [
                [
                    'product_code' => $product->product_code,
                    'quantity_sold' => 3,
                    'return_qty' => 2,
                    'unit_price' => 100,
                    'amount' => 200,
                ],
            ],
        ])->assertCreated();

        $this->postJson("/api/v1/customer-returns/{$first->json('id')}/approve")->assertOk();

        $this->postJson('/api/v1/customer-returns', [
            'sale_id' => $sale->id,
            'reason' => 'Damaged Product',
            'lines' => [
                [
                    'product_code' => $product->product_code,
                    'quantity_sold' => 3,
                    'return_qty' => 2,
                    'unit_price' => 100,
                    'amount' => 200,
                ],
            ],
        ])->assertStatus(422);
    }

    public function test_pack_uom_return_expands_single_carton_qty_when_line_amount_is_multi_pack(): void
    {
        $product = Product::query()->whereNotNull('unit_id')->first() ?? Product::firstOrFail();
        $originalUnitId = $product->unit_id;

        $uom = \App\Models\Uom::query()->create([
            'organization_id' => $product->organization_id,
            'conversion_factor' => 18,
            'full_name' => 'Carton',
            'measure_name' => 'piece',
            'small_packaging_label' => 'piece',
            'uses_small_packaging' => true,
            'uom_type' => 'carton',
            'is_base_unit' => false,
            'is_active' => true,
            'created_by' => $this->user->id,
        ]);
        $product->update(['unit_id' => $uom->id]);
        $product->unsetRelation('unit');
        $product->load('unit');

        $sale = Sale::query()->where('status', 'completed')->first() ?? Sale::query()->firstOrFail();
        $sale->update(['status' => 'completed']);

        // Corrupt/legacy storage: qty looks like one carton in pieces, but money is 10 cartons.
        SaleItem::query()->updateOrInsert(
            ['sale_id' => $sale->id, 'product_code' => $product->product_code],
            [
                'line_no' => 1,
                'quantity' => 18,
                'selling_price' => 50.5556,
                'display_unit_price' => 910,
                'amount' => 9100,
                'product_vat' => 0,
                'discount_given' => 0,
                'on_wholesale_retail' => 0,
                'uom' => 'Carton',
            ],
        );
        $sale->update(['order_total' => 9100, 'amount_paid' => 9100, 'payment_status' => 'paid']);

        try {
            $lines = $this->getJson('/api/v1/sales/'.$sale->id.'/return-lines')
                ->assertOk()
                ->json('lines');

            $line = collect($lines)->firstWhere('product_code', $product->product_code);
            $this->assertNotNull($line);
            $this->assertEqualsWithDelta(180.0, (float) $line['max_return_qty'], 0.01);
            $this->assertEqualsWithDelta(910.0, (float) $line['unit_price'], 0.01);

            $created = $this->postJson('/api/v1/customer-returns', [
                'sale_id' => $sale->id,
                'return_date' => '2026-07-17',
                'refund_method' => 'CASH',
                'reason' => 'Damaged Product',
                'lines' => [
                    [
                        'sale_item_id' => $line['sale_item_id'],
                        'product_code' => $product->product_code,
                        'product_name' => $product->product_name,
                        'quantity_sold' => 180,
                        'return_qty' => 162,
                        'unit_price' => 910,
                        'amount' => 8190,
                    ],
                ],
            ])->assertCreated();

            $this->assertEqualsWithDelta(8190.0, (float) $created->json('total_amount'), 0.01);
        } finally {
            $product->update(['unit_id' => $originalUnitId]);
        }
    }

    public function test_pack_uom_return_expands_pack_count_qty_for_multi_carton_line(): void
    {
        $product = Product::query()->whereNotNull('unit_id')->first() ?? Product::firstOrFail();
        $originalUnitId = $product->unit_id;

        $uom = \App\Models\Uom::query()->create([
            'organization_id' => $product->organization_id,
            'conversion_factor' => 18,
            'full_name' => 'Carton',
            'measure_name' => 'piece',
            'small_packaging_label' => 'piece',
            'uses_small_packaging' => true,
            'uom_type' => 'carton',
            'is_base_unit' => false,
            'is_active' => true,
            'created_by' => $this->user->id,
        ]);
        $product->update(['unit_id' => $uom->id, 'unit_price' => 1000]);
        $product->unsetRelation('unit');
        $product->load('unit');

        $sale = Sale::query()->where('status', 'completed')->first() ?? Sale::query()->firstOrFail();
        $sale->update(['status' => 'completed']);

        // Legacy/POS storage: quantity is pack count (3 cartons), not base pieces.
        SaleItem::query()->updateOrInsert(
            ['sale_id' => $sale->id, 'product_code' => $product->product_code],
            [
                'line_no' => 1,
                'quantity' => 3,
                'selling_price' => 1000,
                'display_unit_price' => 1000,
                'amount' => 3000,
                'product_vat' => 0,
                'discount_given' => 0,
                'on_wholesale_retail' => 0,
                'uom' => 'Carton',
            ],
        );
        $sale->update(['order_total' => 3000, 'amount_paid' => 3000, 'payment_status' => 'paid']);

        try {
            $lines = $this->getJson('/api/v1/sales/'.$sale->id.'/return-lines')
                ->assertOk()
                ->json('lines');

            $line = collect($lines)->firstWhere('product_code', $product->product_code);
            $this->assertNotNull($line);
            $this->assertEqualsWithDelta(54.0, (float) $line['quantity_sold'], 0.01);
            $this->assertEqualsWithDelta(54.0, (float) $line['max_return_qty'], 0.01);
            $this->assertEqualsWithDelta(1000.0, (float) $line['unit_price'], 0.01);
        } finally {
            $product->update(['unit_id' => $originalUnitId]);
        }
    }

    public function test_pack_uom_return_rejects_over_qty_for_true_single_carton_line(): void
    {
        $product = Product::query()->whereNotNull('unit_id')->first() ?? Product::firstOrFail();
        $originalUnitId = $product->unit_id;

        $uom = \App\Models\Uom::query()->create([
            'organization_id' => $product->organization_id,
            'conversion_factor' => 18,
            'full_name' => 'Carton',
            'measure_name' => 'piece',
            'small_packaging_label' => 'piece',
            'uses_small_packaging' => true,
            'uom_type' => 'carton',
            'is_base_unit' => false,
            'is_active' => true,
            'created_by' => $this->user->id,
        ]);
        $product->update(['unit_id' => $uom->id]);
        $product->unsetRelation('unit');
        $product->load('unit');

        $sale = Sale::query()->where('status', 'completed')->first() ?? Sale::query()->firstOrFail();
        $sale->update(['status' => 'completed']);

        SaleItem::query()->updateOrInsert(
            ['sale_id' => $sale->id, 'product_code' => $product->product_code],
            [
                'line_no' => 1,
                'quantity' => 18,
                'selling_price' => 50.5556,
                'display_unit_price' => 910,
                'amount' => 910,
                'product_vat' => 0,
                'discount_given' => 0,
                'on_wholesale_retail' => 0,
                'uom' => 'Carton',
            ],
        );
        $sale->update(['order_total' => 910, 'amount_paid' => 910, 'payment_status' => 'paid']);

        try {
            $this->postJson('/api/v1/customer-returns', [
                'sale_id' => $sale->id,
                'reason' => 'Damaged Product',
                'lines' => [
                    [
                        'product_code' => $product->product_code,
                        'quantity_sold' => 18,
                        'return_qty' => 162,
                        'unit_price' => 910,
                        'amount' => 8190,
                    ],
                ],
            ])->assertStatus(422)
                ->assertJsonValidationErrors(['lines']);
        } finally {
            $product->update(['unit_id' => $originalUnitId]);
        }
    }

    public function test_reject_pending_return(): void
    {
        $product = Product::query()->skip(1)->first() ?? Product::firstOrFail();
        $sale = Sale::query()->firstOrFail();
        $sale->update(['status' => 'completed']);

        SaleItem::query()->updateOrInsert(
            ['sale_id' => $sale->id, 'product_code' => $product->product_code],
            [
                'line_no' => 99,
                'quantity' => 1,
                'selling_price' => 50,
                'amount' => 50,
                'product_vat' => 0,
                'discount_given' => 0,
            ],
        );

        $created = $this->postJson('/api/v1/customer-returns', [
            'sale_id' => $sale->id,
            'reason' => 'Damaged Product',
            'lines' => [
                [
                    'product_code' => $product->product_code,
                    'quantity_sold' => 1,
                    'return_qty' => 1,
                    'unit_price' => 50,
                    'amount' => 50,
                ],
            ],
        ])->assertCreated();

        $returnId = $created->json('id');

        $this->postJson("/api/v1/customer-returns/{$returnId}/reject", [
            'reason' => 'Not eligible',
        ])->assertOk()->assertJsonPath('status', 'rejected');
    }

    public function test_returns_report_uses_friendly_detail_columns(): void
    {
        $product = Product::firstOrFail();
        $sale = Sale::query()->where('status', 'completed')->first() ?? Sale::query()->firstOrFail();
        $sale->update(['status' => 'completed']);

        SaleItem::query()->updateOrInsert(
            ['sale_id' => $sale->id, 'product_code' => $product->product_code],
            [
                'line_no' => 1,
                'quantity' => 2,
                'selling_price' => 100,
                'amount' => 200,
                'product_vat' => 0,
                'discount_given' => 0,
            ],
        );
        $sale->update(['order_total' => 200, 'amount_paid' => 200, 'payment_status' => 'paid']);

        $created = $this->postJson('/api/v1/customer-returns', [
            'sale_id' => $sale->id,
            'return_date' => '2026-06-28',
            'reason' => 'Damaged Product',
            'lines' => [
                [
                    'product_code' => $product->product_code,
                    'product_name' => $product->product_name,
                    'quantity_sold' => 2,
                    'return_qty' => 1,
                    'unit_price' => 100,
                    'amount' => 100,
                ],
            ],
        ])->assertCreated();

        $this->postJson("/api/v1/customer-returns/{$created->json('id')}/approve")->assertOk();

        $response = $this->getJson('/api/v1/reports/returns?from_date=2026-06-28&to_date=2026-06-28&date_column=return_date&per_page=10')
            ->assertOk();

        $row = collect($response->json('data'))
            ->first(fn ($item) => ($item['product_code'] ?? null) === $product->product_code);

        $this->assertNotNull($row, 'Expected approved return line in report');
        $this->assertArrayHasKey('return_date', $row);
        $this->assertArrayHasKey('customer_name', $row);
        $this->assertArrayHasKey('product_name', $row);
        $this->assertArrayHasKey('quantity', $row);
        $this->assertArrayHasKey('uom_name', $row);
        $this->assertArrayHasKey('returned_by', $row);
        $this->assertArrayNotHasKey('sale_id', $row);
        $this->assertArrayNotHasKey('return_type', $row);
        $this->assertSame($this->user->username, $row['returned_by']);
    }

    public function test_credit_return_does_not_treat_return_as_payment_or_flip_invoice_to_partial(): void
    {
        $product = Product::firstOrFail();
        $sale = Sale::query()->where('status', 'completed')->whereNotNull('customer_num')->first()
            ?? Sale::query()->whereNotNull('customer_num')->firstOrFail();

        SaleItem::query()->updateOrInsert(
            ['sale_id' => $sale->id, 'product_code' => $product->product_code],
            [
                'line_no' => 1,
                'quantity' => 10,
                'selling_price' => 100,
                'amount' => 1000,
                'product_vat' => 0,
                'discount_given' => 0,
            ],
        );
        SaleItem::query()
            ->where('sale_id', $sale->id)
            ->where('product_code', '!=', $product->product_code)
            ->delete();
        $sale->update([
            'status' => 'completed',
            'order_total' => 1000,
            'amount_paid' => 1000,
            'payment_status' => 'paid',
        ]);

        $invoice = app(CustomerInvoiceService::class)->ensureForSale($sale->fresh(), $this->user);
        $this->assertNotNull($invoice);
        $this->assertSame(1000.0, (float) $invoice->invoice_total);
        $this->assertSame(2, (int) $invoice->payment_status);

        $created = $this->postJson('/api/v1/customer-returns', [
            'sale_id' => $sale->id,
            'return_date' => now()->toDateString(),
            'refund_method' => 'CREDIT',
            'reason' => 'Credit return — not a cash refund',
            'lines' => [
                [
                    'product_code' => $product->product_code,
                    'product_name' => $product->product_name,
                    'quantity_sold' => 10,
                    'return_qty' => 2,
                    'unit_price' => 100,
                    'amount' => 200,
                ],
            ],
        ])->assertCreated();

        $this->postJson('/api/v1/customer-returns/'.$created->json('id').'/approve')->assertOk();

        $sale->refresh();
        $this->assertSame(800.0, (float) $sale->order_total);
        // Credit return must not unwind cash collected — that made AR look Partial.
        $this->assertSame(1000.0, (float) $sale->amount_paid);
        $this->assertSame('paid', $sale->payment_status);

        $invoice = CustomerInvoice::query()->where('sale_id', $sale->id)->whereNull('deleted_at')->firstOrFail();
        $balances = app(CustomerInvoiceService::class)->presentInvoiceBalances($invoice);
        $this->assertGreaterThanOrEqual(1000.0, (float) $balances['amount_paid']);
        $this->assertEqualsWithDelta(200.0, (float) $balances['return_credit_total'], 0.01);
        $this->assertEqualsWithDelta(0.0, (float) $balances['balance_due'], 0.01);
        $this->assertSame(2, (int) $balances['payment_status'], 'Credit return must leave invoice Paid, not Partial');
        $this->assertEqualsWithDelta(1000.0, (float) $invoice->fresh()->invoice_total, 0.01);
    }

    public function test_netted_invoice_plus_return_credit_does_not_double_deduct(): void
    {
        $product = Product::firstOrFail();
        $sale = Sale::query()->where('status', 'completed')->whereNotNull('customer_num')->first()
            ?? Sale::query()->whereNotNull('customer_num')->firstOrFail();

        SaleItem::query()->updateOrInsert(
            ['sale_id' => $sale->id, 'product_code' => $product->product_code],
            [
                'line_no' => 1,
                'quantity' => 10,
                'selling_price' => 100,
                'amount' => 1000,
                'product_vat' => 0,
                'discount_given' => 0,
            ],
        );
        SaleItem::query()
            ->where('sale_id', $sale->id)
            ->where('product_code', '!=', $product->product_code)
            ->delete();

        // Legacy corruption: sale + invoice already netted, credit note still on file.
        $sale->update([
            'status' => 'completed',
            'order_total' => 800,
            'amount_paid' => 700,
            'payment_status' => 'partial',
        ]);

        $invoice = app(CustomerInvoiceService::class)->ensureForSale($sale->fresh(), $this->user);
        $this->assertNotNull($invoice);
        $invoice->update([
            'invoice_total' => 800,
            'amount_paid' => 700,
            'payment_status' => 1,
        ]);

        $returnId = \Illuminate\Support\Facades\DB::table('customer_returns')->insertGetId([
            'return_no' => 'RTN-DOUBLE-'.$sale->id,
            'return_seq' => (int) $sale->id + 900000,
            'organization_id' => $this->user->organization_id,
            'branch_id' => $this->user->branch_id,
            'sale_id' => $sale->id,
            'customer_num' => $sale->customer_num,
            'return_date' => now()->toDateString(),
            'refund_method' => 'CREDIT',
            'reason' => 'Return already netted into invoice_total',
            'status' => 'approved',
            'total_amount' => 200,
            'returned_by' => $this->user->id,
            'approved_by' => $this->user->id,
            'approved_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        \Illuminate\Support\Facades\DB::table('credit_notes')->insert([
            'credit_note_no' => 'CN-DOUBLE-'.$sale->id,
            'customer_return_id' => $returnId,
            'organization_id' => $this->user->organization_id,
            'branch_id' => $this->user->branch_id,
            'sale_id' => $sale->id,
            'customer_num' => $sale->customer_num,
            'credit_date' => now()->toDateString(),
            'total_amount' => 200,
            'refund_method' => 'CREDIT',
            'reason' => 'Return already netted into invoice_total',
            'kra_status' => 'skipped',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $balances = app(CustomerInvoiceService::class)->presentInvoiceBalances($invoice->fresh());

        // Gross must be restored: 800 net + 200 credit = 1000 (not left at 800).
        $this->assertEqualsWithDelta(1000.0, (float) $balances['invoice_total'], 0.01);
        $this->assertEqualsWithDelta(200.0, (float) $balances['return_credit_total'], 0.01);
        // Single deduction: 1000 − 700 − 200 = 100 (NOT 800 − 700 − 200 = 0).
        $this->assertEqualsWithDelta(100.0, (float) $balances['balance_due'], 0.01);
        $this->assertSame(1, (int) $balances['payment_status']);
        $this->assertEqualsWithDelta(1000.0, (float) $invoice->fresh()->invoice_total, 0.01);
    }
}
