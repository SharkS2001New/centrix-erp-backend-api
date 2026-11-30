<?php

namespace Tests\Feature;

use App\Models\LpoMst;
use App\Models\LpoSupplierInvoice;
use App\Models\LpoTxn;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class LpoSupplierInvoiceTest extends TestCase
{
    use RefreshesErpDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($this->user);
        Storage::fake('public');
    }

    protected function createLpo(Supplier $supplier): LpoMst
    {
        foreach ([
            0 => 'Awaiting check',
            1 => 'Awaiting approval',
            2 => 'Awaiting send',
            3 => 'Awaiting receive',
            4 => 'Partially received',
            5 => 'Fully received',
            6 => 'Cleared',
            7 => 'Cancelled / returned',
        ] as $code => $name) {
            \Illuminate\Support\Facades\DB::table('lpo_statuses')->updateOrInsert(
                ['status_code' => $code],
                ['status_name' => $name],
            );
        }

        $orgId = (int) $this->user->organization_id;
        $nextSeq = (int) LpoMst::query()->where('organization_id', $orgId)->max('lpo_seq') + 1;

        return LpoMst::create([
            'organization_id' => $orgId,
            'lpo_seq' => $nextSeq,
            'supplier_id' => $supplier->id,
            'reference_number' => 'PO-TEST-'.$nextSeq,
            'total_amount' => 1000,
            'net_amount' => 1000,
            'created_by' => $this->user->id,
            'created_at' => now(),
            'lpo_status_code' => 1,
        ]);
    }

    public function test_user_can_search_supplier_invoices_by_document_number(): void
    {
        $supplier = Supplier::where('supplier_code', 'SUP-001')->firstOrFail();
        $lpo = $this->createLpo($supplier);

        $this->post('/api/v1/lpo-supplier-invoices', [
            'lpo_no' => $lpo->lpo_no,
            'supplier_id' => $supplier->id,
            'supplier_invoice_number' => 'INV-SEARCH-ABC-99',
            'invoice_date' => '2026-07-13',
            'invoice_amount' => 2500,
            'file' => UploadedFile::fake()->create('search-me.pdf', 40, 'application/pdf'),
        ])->assertCreated();

        $this->post('/api/v1/lpo-supplier-invoices', [
            'lpo_no' => $lpo->lpo_no,
            'supplier_id' => $supplier->id,
            'supplier_invoice_number' => 'OTHER-INV-1',
            'invoice_date' => '2026-07-14',
            'file' => UploadedFile::fake()->create('other.pdf', 40, 'application/pdf'),
        ])->assertCreated();

        $response = $this->getJson('/api/v1/lpo-supplier-invoices?q=SEARCH-ABC&per_page=15')
            ->assertOk();

        $rows = $response->json('data');
        $this->assertIsArray($rows);
        $this->assertCount(1, $rows);
        $this->assertSame('INV-SEARCH-ABC-99', $rows[0]['supplier_invoice_number']);
        $this->assertTrue($rows[0]['has_document']);
        $this->assertNotEmpty($rows[0]['supplier_name']);
        $this->assertSame((int) $lpo->lpo_no, (int) $rows[0]['lpo_no']);
    }

    public function test_user_can_upload_supplier_invoice_document(): void
    {
        $supplier = Supplier::where('supplier_code', 'SUP-001')->firstOrFail();
        $lpo = $this->createLpo($supplier);

        $file = UploadedFile::fake()->create('supplier-invoice.pdf', 120, 'application/pdf');

        $response = $this->post('/api/v1/lpo-supplier-invoices', [
            'lpo_no' => $lpo->lpo_no,
            'supplier_id' => $supplier->id,
            'supplier_invoice_number' => 'INV-2026-001',
            'invoice_date' => '2026-07-13',
            'file' => $file,
        ]);

        $response->assertCreated()
            ->assertJsonPath('supplier_invoice_number', 'INV-2026-001');

        $invoiceId = (int) $response->json('id');
        $invoice = LpoSupplierInvoice::findOrFail($invoiceId);
        $this->assertNotNull($invoice->file_path);
        Storage::disk('public')->assertExists($invoice->file_path);

        $this->get("/api/v1/lpo-supplier-invoices/{$invoiceId}/file")
            ->assertOk();
    }

    public function test_invoice_number_cannot_be_used_on_a_second_lpo(): void
    {
        $supplier = Supplier::where('supplier_code', 'SUP-001')->firstOrFail();
        $lpoA = $this->createLpo($supplier);
        $lpoB = $this->createLpo($supplier);

        $this->post('/api/v1/lpo-supplier-invoices', [
            'lpo_no' => $lpoA->lpo_no,
            'supplier_id' => $supplier->id,
            'supplier_invoice_number' => 'INV-UNIQUE-77',
            'invoice_date' => '2026-07-13',
            'file' => UploadedFile::fake()->create('a.pdf', 40, 'application/pdf'),
        ])->assertCreated();

        $this->post('/api/v1/lpo-supplier-invoices', [
            'lpo_no' => $lpoB->lpo_no,
            'supplier_id' => $supplier->id,
            'supplier_invoice_number' => 'inv-unique-77',
            'invoice_date' => '2026-07-14',
            'file' => UploadedFile::fake()->create('b.pdf', 40, 'application/pdf'),
        ], [
            'Accept' => 'application/json',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['supplier_invoice_number']);
    }

    public function test_lpo_receive_allows_quantity_over_ordered_for_offers(): void
    {
        $supplier = Supplier::where('supplier_code', 'SUP-001')->firstOrFail();
        $product = Product::firstOrFail();
        $lpo = $this->createLpo($supplier);

        $txn = LpoTxn::create([
            'lpo_no' => $lpo->lpo_no,
            'product_code' => $product->product_code,
            'ordered_qty' => 10,
            'received_qty' => 0,
            'cost_price' => 100,
            'uom' => 'kg',
        ]);

        $this->postJson('/api/v1/inventory/receive', [
            'product_code' => $product->product_code,
            'branch_id' => $this->user->branch_id,
            'units_received' => 15,
            'cost_price' => 100,
            'stock_location' => 'store',
            'invoice_number' => 'GRN-OFFER-001',
            'lpo_no' => $lpo->lpo_no,
            'lpo_txn_id' => $txn->id,
        ])->assertCreated();

        $txn->refresh();
        $this->assertSame(15.0, (float) $txn->received_qty);
        $this->assertSame(5.0, (float) $txn->offer_qty);
        // PO line keeps the original ordered unit cost for records.
        $this->assertSame(100.0, (float) $txn->cost_price);

        $product->refresh();
        // Stock value ≈ 10 × 100 across 15 units → unit cost 66.6667
        $this->assertEqualsWithDelta(66.6667, (float) $product->last_cost_price, 0.001);

        $receipt = \App\Models\StockReceipt::query()
            ->where('product_code', $product->product_code)
            ->where('invoice_number', 'GRN-OFFER-001')
            ->latest('id')
            ->first();
        $this->assertNotNull($receipt);
        $this->assertEqualsWithDelta(66.6667, (float) $receipt->cost_price, 0.001);
        if (\Illuminate\Support\Facades\Schema::hasColumn('stock_receipts', 'original_cost_price')) {
            $this->assertEqualsWithDelta(100.0, (float) $receipt->original_cost_price, 0.001);
        }
    }

    public function test_imei_lpo_receipts_reconcile_device_count_through_partial_and_full_receipt(): void
    {
        $supplier = Supplier::where('supplier_code', 'SUP-001')->firstOrFail();
        $product = Product::query()->where('manage_stock', true)->firstOrFail();
        $uom = $product->unit;
        $this->assertNotNull($uom);
        $uom->update(['conversion_factor' => 2]);
        $product->forceFill(['track_imei' => true])->save();
        $organization = $this->user->organization;
        $settings = $organization->module_settings ?? [];
        $settings['sales']['serialized_inventory_enabled'] = true;
        $organization->update(['module_settings' => $settings]);

        $lpo = $this->createLpo($supplier);
        $txn = LpoTxn::create([
            'lpo_no' => $lpo->lpo_no,
            'product_code' => $product->product_code,
            'ordered_qty' => 2,
            'received_qty' => 0,
            'cost_price' => 100,
            'uom' => $uom->full_name,
        ]);
        $makeSerialRows = static fn (int $offset): array => [
            ['imei' => (string) (700000000000000 + $offset)],
            ['imei' => (string) (700000000000000 + $offset + 1)],
        ];
        $receiptPayload = [
            'product_code' => $product->product_code,
            'branch_id' => $this->user->branch_id,
            'units_received' => 2,
            'pack_qty' => 1,
            'stock_location' => 'store',
            'cost_price' => 100,
            'invoice_number' => 'GRN-IMEI-LPO',
            'lpo_no' => $lpo->lpo_no,
            'lpo_txn_id' => $txn->id,
        ];

        $this->postJson('/api/v1/inventory/receive', [
            ...$receiptPayload,
            'pack_qty' => 2,
            'serial_units' => $makeSerialRows(1),
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['pack_qty']);
        $this->assertSame(0.0, (float) $txn->fresh()->received_qty);

        $this->postJson('/api/v1/inventory/receive', [
            ...$receiptPayload,
            'serial_units' => $makeSerialRows(1),
        ])->assertCreated();

        $txn->refresh();
        $lpo->refresh();
        $this->assertSame(1.0, (float) $txn->received_qty);
        $this->assertSame(4, (int) $lpo->lpo_status_code);

        $this->postJson('/api/v1/inventory/receive', [
            ...$receiptPayload,
            'serial_units' => $makeSerialRows(3),
            'invoice_number' => 'GRN-IMEI-LPO-2',
        ])->assertCreated();

        $txn->refresh();
        $lpo->refresh();
        $this->assertSame(2.0, (float) $txn->received_qty);
        $this->assertSame(5, (int) $lpo->lpo_status_code);
        $this->assertDatabaseCount('serialized_inventory_units', 4);
    }
}
