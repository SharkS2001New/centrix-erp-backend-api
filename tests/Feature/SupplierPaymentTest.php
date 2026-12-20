<?php

namespace Tests\Feature;

use App\Models\LpoMst;
use App\Models\LpoSupplierInvoice;
use App\Models\LpoTxn;
use App\Models\Branch;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class SupplierPaymentTest extends TestCase
{
    use RefreshesErpDatabase;

    protected function ensureLpoStatuses(): void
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
            DB::table('lpo_statuses')->updateOrInsert(
                ['status_code' => $code],
                ['status_name' => $name],
            );
        }
    }

    protected function createReceivedLpo(User $admin, Supplier $supplier, string $reference): LpoMst
    {
        $this->ensureLpoStatuses();
        $orgId = (int) $admin->organization_id;
        $nextSeq = (int) LpoMst::query()->where('organization_id', $orgId)->max('lpo_seq') + 1;

        $lpo = LpoMst::create([
            'organization_id' => $orgId,
            'lpo_seq' => $nextSeq,
            'supplier_id' => $supplier->id,
            'reference_number' => $reference,
            'total_amount' => 1000,
            'net_amount' => 1000,
            'created_by' => $admin->id,
            'created_at' => now(),
            'lpo_status_code' => 5,
            'cleared_flag' => 0,
        ]);

        LpoTxn::create([
            'lpo_no' => $lpo->lpo_no,
            'product_code' => '6161100100015',
            'ordered_qty' => 10,
            'received_qty' => 10,
            'cost_price' => 100,
            'uom' => 'kg',
        ]);

        return $lpo;
    }

    public function test_admin_can_record_supplier_payment_against_lpo(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $supplier = Supplier::where('supplier_code', 'SUP-001')->firstOrFail();
        $lpo = $this->createReceivedLpo($admin, $supplier, 'PO-TEST-001');

        $method = PaymentMethod::query()->firstOrFail();

        $response = $this->postJson("/api/v1/suppliers/{$supplier->id}/payments", [
            'lpo_no' => $lpo->lpo_no,
            'payment_method_id' => $method->id,
            'amount_paid' => 500,
            'manual_amount' => false,
            'amount_due_snapshot' => 1000,
            'date_paid' => '2026-06-10',
            'notes' => 'Partial test payment',
        ]);

        $response->assertCreated()
            ->assertJsonPath('amount_paid', 500)
            ->assertJsonPath('lpo_no', $lpo->lpo_no);

        $this->assertDatabaseHas('supplier_payments', [
            'supplier_id' => $supplier->id,
            'lpo_no' => $lpo->lpo_no,
            'amount_paid' => 500,
        ]);

        $this->assertDatabaseHas('journal_entries', [
            'reference_type' => 'supplier_payment',
            'status' => 'posted',
        ]);

        $summary = $this->getJson("/api/v1/suppliers/{$supplier->id}/summary")
            ->assertOk()
            ->json();

        $purchase = collect($summary['purchases'])->firstWhere('lpo_no', $lpo->lpo_no);
        $this->assertNotNull($purchase);
        $this->assertEquals(500, $purchase['amount_paid']);
        $this->assertEquals(500, $purchase['balance_due']);
    }

    public function test_unreceived_lpo_balance_uses_purchase_net_amount(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $supplier = Supplier::where('supplier_code', 'SUP-001')->firstOrFail();
        $this->ensureLpoStatuses();
        $orgId = (int) $admin->organization_id;
        $nextSeq = (int) LpoMst::query()->where('organization_id', $orgId)->max('lpo_seq') + 1;

        $lpo = LpoMst::create([
            'organization_id' => $orgId,
            'lpo_seq' => $nextSeq,
            'supplier_id' => $supplier->id,
            'reference_number' => 'PO-AWAITING-RECEIVE',
            'total_amount' => 1000,
            'net_amount' => 1000,
            'created_by' => $admin->id,
            'created_at' => now(),
            'lpo_status_code' => 3,
        ]);

        LpoTxn::create([
            'lpo_no' => $lpo->lpo_no,
            'product_code' => Product::where('organization_id', $orgId)->value('product_code'),
            'ordered_qty' => 10,
            'received_qty' => 0,
            'cost_price' => 100,
            'uom' => 'kg',
        ]);

        $method = PaymentMethod::query()->firstOrFail();
        $this->postJson("/api/v1/suppliers/{$supplier->id}/payments", [
            'lpo_no' => $lpo->lpo_no,
            'payment_method_id' => $method->id,
            'amount_paid' => 400,
            'manual_amount' => true,
            'declared_payable' => 1000,
            'date_paid' => '2026-06-10',
        ])->assertCreated();

        $summary = $this->getJson("/api/v1/suppliers/{$supplier->id}/summary")
            ->assertOk()
            ->json();

        $this->assertEquals(1000.0, (float) $summary['stats']['total_purchases']);
        $this->assertEquals(400.0, (float) $summary['stats']['total_paid']);
        $this->assertEquals(600.0, (float) $summary['supplier']['current_balance']);

        $purchase = collect($summary['purchases'])->firstWhere('lpo_no', $lpo->lpo_no);
        $this->assertEquals(600.0, (float) ($purchase['balance_due'] ?? -1));
        $this->assertArrayHasKey('lpo_status_code', $purchase);
        $this->assertArrayHasKey('vat_amount', $purchase);
    }

    public function test_full_lpo_payment_marks_lpo_cleared(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $supplier = Supplier::where('supplier_code', 'SUP-001')->firstOrFail();
        $lpo = $this->createReceivedLpo($admin, $supplier, 'PO-TEST-FULL');

        $method = PaymentMethod::query()->firstOrFail();

        $this->postJson("/api/v1/suppliers/{$supplier->id}/payments", [
            'lpo_no' => $lpo->lpo_no,
            'payment_method_id' => $method->id,
            'amount_paid' => 1000,
            'manual_amount' => false,
            'amount_due_snapshot' => 1000,
            'date_paid' => '2026-06-10',
        ])->assertCreated();

        $lpo->refresh();
        $this->assertSame(1, (int) $lpo->cleared_flag);
        $this->assertSame(6, (int) $lpo->lpo_status_code);
        $this->assertNotNull($lpo->cleared_at);
    }

    public function test_future_date_paid_is_rejected(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $supplier = Supplier::where('supplier_code', 'SUP-001')->firstOrFail();
        $method = PaymentMethod::query()->firstOrFail();

        $this->postJson("/api/v1/suppliers/{$supplier->id}/payments", [
            'payment_method_id' => $method->id,
            'amount_paid' => 100,
            'manual_amount' => true,
            'declared_payable' => 100,
            'date_paid' => now()->addDays(10)->toDateString(),
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['date_paid']);
    }

    public function test_supplier_payment_can_be_deleted(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $supplier = Supplier::where('supplier_code', 'SUP-001')->firstOrFail();
        $method = PaymentMethod::query()->firstOrFail();

        $payment = $this->postJson("/api/v1/suppliers/{$supplier->id}/payments", [
            'payment_method_id' => $method->id,
            'amount_paid' => 250,
            'manual_amount' => true,
            'declared_payable' => 250,
            'amount_due_snapshot' => 250,
            'date_paid' => now()->toDateString(),
            'notes' => 'Mistaken payment',
        ])->assertCreated()->json();

        $this->assertDatabaseHas('supplier_payments', ['id' => $payment['id']]);

        $this->deleteJson('/api/v1/supplier-payments/'.$payment['id'])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertDatabaseMissing('supplier_payments', ['id' => $payment['id']]);
    }

    public function test_supplier_payment_can_be_edited_and_its_journal_is_reversed_and_reposted(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $supplier = Supplier::where('supplier_code', 'SUP-001')->firstOrFail();
        $lpo = $this->createReceivedLpo($admin, $supplier, 'PO-EDIT-PAYMENT');
        $method = PaymentMethod::query()->firstOrFail();
        $payment = $this->postJson("/api/v1/suppliers/{$supplier->id}/payments", [
            'lpo_no' => $lpo->lpo_no,
            'payment_method_id' => $method->id,
            'amount_paid' => 300,
            'date_paid' => now()->toDateString(),
        ])->assertCreated()->json();

        $this->patchJson('/api/v1/supplier-payments/'.$payment['id'], [
            'amount_paid' => 450,
            'payment_method_id' => $method->id,
            'date_paid' => now()->toDateString(),
            'reference_number' => 'CORRECTED-REF',
        ])->assertOk()
            ->assertJsonPath('amount_paid', 450)
            ->assertJsonPath('reference_number', 'CORRECTED-REF');

        $this->assertDatabaseHas('supplier_payments', [
            'id' => $payment['id'],
            'amount_paid' => 450,
            'reference_number' => 'CORRECTED-REF',
        ]);
        $this->assertDatabaseHas('journal_entries', [
            'organization_id' => $admin->organization_id,
            'entry_number' => 'SPAY-'.$payment['id'],
            'status' => 'void',
        ]);
        $this->assertDatabaseHas('journal_entries', [
            'organization_id' => $admin->organization_id,
            'entry_number' => 'SPAY-'.$payment['id'].'-EDIT-1',
            'reference_type' => 'supplier_payment',
            'reference_id' => $payment['id'],
            'status' => 'posted',
        ]);

        $summary = $this->getJson("/api/v1/suppliers/{$supplier->id}/summary")
            ->assertOk()
            ->json();
        $purchase = collect($summary['purchases'])->firstWhere('lpo_no', $lpo->lpo_no);
        $this->assertEquals(450, $purchase['amount_paid']);
        $this->assertEquals(550, $purchase['balance_due']);
    }

    public function test_unallocated_supplier_payment_can_be_reconciled_to_an_invoice(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $supplier = Supplier::where('supplier_code', 'SUP-001')->firstOrFail();
        $lpo = $this->createReceivedLpo($admin, $supplier, 'PO-RECONCILE-PAYMENT');
        $invoice = LpoSupplierInvoice::query()->create([
            'lpo_no' => $lpo->lpo_no,
            'supplier_id' => $supplier->id,
            'supplier_invoice_number' => 'INV-RECONCILE-1',
            'invoice_date' => now()->toDateString(),
            'invoice_amount' => 1000,
            'file_path' => 'lpo/test/reconcile.pdf',
            'file_name' => 'reconcile.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 10,
            'uploaded_by' => $admin->id,
        ]);
        $method = PaymentMethod::query()->firstOrFail();
        $payment = $this->postJson("/api/v1/suppliers/{$supplier->id}/payments", [
            'payment_method_id' => $method->id,
            'amount_paid' => 250,
            'manual_amount' => true,
            'declared_payable' => 250,
            'date_paid' => now()->toDateString(),
        ])->assertCreated()->json();

        $this->postJson('/api/v1/supplier-payments/'.$payment['id'].'/reconcile', [
            'lpo_no' => $lpo->lpo_no,
            'lpo_supplier_invoice_id' => $invoice->id,
        ])->assertOk()
            ->assertJsonPath('lpo_no', $lpo->lpo_no)
            ->assertJsonPath('lpo_supplier_invoice_id', $invoice->id);

        $this->assertDatabaseHas('supplier_payments', [
            'id' => $payment['id'],
            'lpo_no' => $lpo->lpo_no,
            'lpo_supplier_invoice_id' => $invoice->id,
        ]);
        $summary = $this->getJson("/api/v1/suppliers/{$supplier->id}/summary")
            ->assertOk()
            ->json();
        $this->assertEquals(250, $summary['stats']['total_paid']);
        $purchase = collect($summary['purchases'])->firstWhere('lpo_no', $lpo->lpo_no);
        $this->assertEquals(250, $purchase['amount_paid']);
    }

    public function test_approved_supplier_credit_note_reduces_supplier_and_lpo_balances(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $supplier = Supplier::where('supplier_code', 'SUP-001')->firstOrFail();
        $lpo = $this->createReceivedLpo($admin, $supplier, 'PO-SUPPLIER-DISCOUNT');
        $branch = Branch::query()
            ->where('organization_id', $admin->organization_id)
            ->firstOrFail();

        $note = $this->postJson('/api/v1/supplier-credit-notes', [
            'supplier_id' => $supplier->id,
            'branch_id' => $branch->id,
            'lpo_no' => $lpo->lpo_no,
            'credit_date' => now()->toDateString(),
            'total_amount' => 250,
            'reason' => 'Supplier discount',
        ])->assertCreated()
            ->assertJsonPath('status', 'pending_approval')
            ->json();

        $summaryBeforeApproval = $this->getJson("/api/v1/suppliers/{$supplier->id}/summary")
            ->assertOk()
            ->json();
        $this->assertEquals(1000, $summaryBeforeApproval['supplier']['current_balance']);
        $pendingNote = collect($summaryBeforeApproval['credit_notes'])->firstWhere(
            'id',
            $note['id'],
        );
        $this->assertSame('pending_approval', $pendingNote['status']);
        $this->assertTrue($pendingNote['can_approve']);

        $this->postJson('/api/v1/supplier-credit-notes/'.$note['id'].'/approve')
            ->assertOk()
            ->assertJsonPath('status', 'approved');

        $summary = $this->getJson("/api/v1/suppliers/{$supplier->id}/summary")
            ->assertOk()
            ->json();
        $this->assertEquals(750, $summary['supplier']['current_balance']);
        $this->assertEquals(250, $summary['stats']['total_credits']);
        $this->assertSame(
            'approved',
            collect($summary['credit_notes'])->firstWhere('id', $note['id'])['status'],
        );
        $purchase = collect($summary['purchases'])->firstWhere('lpo_no', $lpo->lpo_no);
        $this->assertEquals(750, $purchase['balance_due']);

        $lpoSummary = app(\App\Services\LpoModuleService::class)
            ->summary($lpo->lpo_no, (int) $admin->organization_id);
        $this->assertEquals(750, $lpoSummary['balance_due']);
    }

    public function test_invoice_overpayment_is_recorded_without_negative_invoice_balance(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $supplier = Supplier::where('supplier_code', 'SUP-001')->firstOrFail();
        $lpo = $this->createReceivedLpo($admin, $supplier, 'PO-INV-SPLIT');
        $method = PaymentMethod::query()->firstOrFail();

        $invoiceA = LpoSupplierInvoice::query()->create([
            'lpo_no' => $lpo->lpo_no,
            'supplier_id' => $supplier->id,
            'supplier_invoice_number' => 'INV-A-100',
            'invoice_date' => '2026-06-01',
            'invoice_amount' => 400,
            'file_path' => 'lpo/test/a.pdf',
            'file_name' => 'a.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 10,
            'uploaded_by' => $admin->id,
        ]);
        LpoSupplierInvoice::query()->create([
            'lpo_no' => $lpo->lpo_no,
            'supplier_id' => $supplier->id,
            'supplier_invoice_number' => 'INV-B-200',
            'invoice_date' => '2026-06-02',
            'invoice_amount' => 600,
            'file_path' => 'lpo/test/b.pdf',
            'file_name' => 'b.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 10,
            'uploaded_by' => $admin->id,
        ]);

        $summary = $this->getJson("/api/v1/suppliers/{$supplier->id}/summary")->assertOk()->json();
        $invRow = collect($summary['invoices'])->firstWhere('id', $invoiceA->id);
        $this->assertNotNull($invRow);
        $this->assertEquals(400.0, $invRow['invoice_amount']);
        $this->assertEquals(400.0, $invRow['balance_due']);

        $this->postJson("/api/v1/suppliers/{$supplier->id}/payments", [
            'lpo_no' => $lpo->lpo_no,
            'lpo_supplier_invoice_id' => $invoiceA->id,
            'payment_method_id' => $method->id,
            'amount_paid' => 500,
            'manual_amount' => false,
            'amount_due_snapshot' => 400,
            'date_paid' => '2026-06-10',
        ])->assertCreated()
            ->assertJsonPath('lpo_supplier_invoice_id', $invoiceA->id);

        $summaryAfter = $this->getJson("/api/v1/suppliers/{$supplier->id}/summary")->assertOk()->json();
        $invAfter = collect($summaryAfter['invoices'])->firstWhere('id', $invoiceA->id);
        $this->assertEquals(0.0, (float) ($invAfter['balance_due'] ?? -1));
        $purchase = collect($summaryAfter['purchases'])->firstWhere('lpo_no', $lpo->lpo_no);
        $this->assertEquals(500.0, (float) ($purchase['balance_due'] ?? 0));
    }

    public function test_supplier_overpayment_is_reported_as_a_negative_credit_balance(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $supplier = Supplier::where('supplier_code', 'SUP-001')->firstOrFail();
        $lpo = $this->createReceivedLpo($admin, $supplier, 'PO-OVERPAY-CREDIT');
        $method = PaymentMethod::query()->firstOrFail();

        $this->postJson("/api/v1/suppliers/{$supplier->id}/payments", [
            'lpo_no' => $lpo->lpo_no,
            'payment_method_id' => $method->id,
            'amount_paid' => 1200,
            'manual_amount' => false,
            'amount_due_snapshot' => 1000,
            'date_paid' => '2026-06-10',
        ])->assertCreated();

        $summary = $this->getJson("/api/v1/suppliers/{$supplier->id}/summary")
            ->assertOk()
            ->json();

        $this->assertEquals(-200.0, (float) $summary['supplier']['current_balance']);
        $purchase = collect($summary['purchases'])->firstWhere('lpo_no', $lpo->lpo_no);
        $this->assertEquals(0.0, (float) ($purchase['balance_due'] ?? -1));
    }
}
