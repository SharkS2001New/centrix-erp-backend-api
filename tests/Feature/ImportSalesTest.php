<?php

namespace Tests\Feature;

use App\Jobs\ImportSalesJob;
use App\Models\BackgroundTask;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\CustomerInvoicePayment;
use App\Models\Organization;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\User;
use App\Services\Accounting\CustomerReceivablePaymentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class ImportSalesTest extends TestCase
{
    use RefreshesErpDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $organizationId = (int) Organization::query()
            ->where('company_code', 'DEMO')
            ->value('id');
        PaymentMethod::query()->firstOrCreate(
            [
                'organization_id' => $organizationId,
                'method_code' => 'CASH',
            ],
            [
                'method_name' => 'Cash',
                'requires_reference' => false,
                'is_active' => true,
            ],
        );
    }

    public function test_partial_invoice_import_preserves_ar_balance_for_future_collections(): void
    {
        [$admin, $customer] = $this->createImportCustomer();
        $task = $this->createSalesImportTask($admin, [[
            'invoice_number' => 'OLD-INV-1001',
            'invoice_date' => '2025-03-15',
            'customer_num' => $customer->customer_num,
            'invoice_total' => 1000,
            'amount_paid' => 250,
            'balance_due' => 750,
            'total_vat' => 0,
        ]]);

        $this->runImport($task);

        $task->refresh();
        $invoice = CustomerInvoice::query()->where('invoice_number', 'OLD-INV-1001')->firstOrFail();
        $sale = Sale::query()->findOrFail($invoice->sale_id);
        $legacyMethod = PaymentMethod::query()->where('method_code', 'LEGACY')->firstOrFail();

        $this->assertSame('completed', $task->status);
        $this->assertSame(1, $task->result['created']);
        $this->assertSame('2025-03-15', $invoice->invoice_date);
        $this->assertSame(250.0, (float) $invoice->amount_paid);
        $this->assertSame(750.0, (float) $customer->fresh()->current_balance);
        $this->assertSame(250.0, (float) $sale->amount_paid);
        $this->assertTrue((bool) data_get($sale->fulfillment_meta, 'legacy_import'));
        $this->assertSame(0, SaleItem::query()->where('sale_id', $sale->id)->count());
        $this->assertSame(1, CustomerInvoicePayment::query()->where('customer_invoice_id', $invoice->id)->count());
        $this->assertSame(
            (int) $legacyMethod->id,
            (int) CustomerInvoicePayment::query()->where('customer_invoice_id', $invoice->id)->value('payment_method_id'),
        );
        $this->assertFalse((bool) $legacyMethod->is_active);

        $cashMethod = PaymentMethod::query()->where('method_code', 'CASH')->firstOrFail();
        app(CustomerReceivablePaymentService::class)->receive($customer->fresh(), $admin, [
            'amount_paid' => 100,
            'payment_method_id' => $cashMethod->id,
            'customer_invoice_id' => $invoice->id,
            'date_paid' => '2025-03-20',
        ]);

        $this->assertSame(350.0, (float) $invoice->fresh()->amount_paid);
        $this->assertSame(650.0, (float) $customer->fresh()->current_balance);
        $this->assertSame(2, CustomerInvoicePayment::query()->where('customer_invoice_id', $invoice->id)->count());
    }

    public function test_unpaid_invoice_can_be_imported_using_balance_due_only(): void
    {
        [$admin, $customer] = $this->createImportCustomer();
        $task = $this->createSalesImportTask($admin, [[
            'invoice_number' => 'OLD-INV-1002',
            'invoice_date' => '2025-04-02',
            'customer_num' => $customer->customer_num,
            'invoice_total' => 525.50,
            'balance_due' => 525.50,
        ]]);

        $this->runImport($task);

        $invoice = CustomerInvoice::query()->where('invoice_number', 'OLD-INV-1002')->firstOrFail();
        $sale = Sale::query()->findOrFail($invoice->sale_id);

        $this->assertSame('completed', $task->fresh()->status);
        $this->assertSame(0.0, (float) $invoice->amount_paid);
        $this->assertSame(525.5, (float) $customer->fresh()->current_balance);
        $this->assertSame('CREDIT', $sale->payment_method_code);
        $this->assertSame(0, CustomerInvoicePayment::query()->where('customer_invoice_id', $invoice->id)->count());
    }

    public function test_sale_items_require_product_match_and_reconcile_without_changing_stock(): void
    {
        [$admin, $customer] = $this->createImportCustomer();
        $product = Product::query()
            ->where('organization_id', $customer->organization_id)
            ->where(function ($query) use ($customer) {
                $query->whereNull('branch_id')->orWhere('branch_id', $customer->branch_id);
            })
            ->firstOrFail();
        $stockQuery = DB::table('current_stock')
            ->where('branch_id', $customer->branch_id)
            ->where('product_code', $product->product_code);
        $stockBefore = (array) ($stockQuery->first(['shop_quantity', 'store_quantity']) ?? []);
        $movementsBefore = DB::table('inventory_transactions')
            ->where('branch_id', $customer->branch_id)
            ->where('product_code', $product->product_code)
            ->count();

        $task = $this->createSalesImportTask($admin, [
            [
                'invoice_number' => 'OLD-INV-WITH-ITEMS',
                'invoice_date' => '2025-08-01',
                'customer_num' => $customer->customer_num,
                'invoice_total' => 100,
                'amount_paid' => 0,
                'balance_due' => 100,
                'items' => [[
                    'product_code' => $product->product_code,
                    'quantity' => 2,
                    'selling_price' => 50,
                    'product_vat' => 0,
                ]],
            ],
            [
                'invoice_number' => 'OLD-INV-BAD-TOTAL',
                'invoice_date' => '2025-08-02',
                'customer_num' => $customer->customer_num,
                'invoice_total' => 101,
                'balance_due' => 101,
                'items' => [[
                    'product_code' => $product->product_code,
                    'quantity' => 2,
                    'selling_price' => 50,
                    'amount' => 100,
                ]],
            ],
            [
                'invoice_number' => 'OLD-INV-UNKNOWN-SKU',
                'invoice_date' => '2025-08-03',
                'customer_num' => $customer->customer_num,
                'invoice_total' => 50,
                'balance_due' => 50,
                'items' => [[
                    'product_code' => 'UNKNOWN-IMPORT-SKU',
                    'quantity' => 1,
                    'selling_price' => 50,
                    'amount' => 50,
                ]],
            ],
            [
                'invoice_number' => 'OLD-INV-BAD-VAT',
                'invoice_date' => '2025-08-04',
                'customer_num' => $customer->customer_num,
                'invoice_total' => 50,
                'total_vat' => 2,
                'balance_due' => 50,
                'items' => [[
                    'product_code' => $product->product_code,
                    'quantity' => 1,
                    'selling_price' => 50,
                    'amount' => 50,
                    'product_vat' => 0,
                ]],
            ],
        ]);

        $this->runImport($task);

        $task->refresh();
        $invoice = CustomerInvoice::query()->where('invoice_number', 'OLD-INV-WITH-ITEMS')->firstOrFail();
        $sale = Sale::query()->findOrFail($invoice->sale_id);
        $saleItem = SaleItem::query()->where('sale_id', $sale->id)->firstOrFail();

        $this->assertSame('completed', $task->status);
        $this->assertSame(1, $task->result['created']);
        $this->assertSame(3, $task->result['failed']);
        $this->assertSame((string) $product->product_code, $saleItem->product_code);
        $this->assertSame((string) $product->product_name, $saleItem->product_name);
        $this->assertSame(2.0, (float) $saleItem->quantity);
        $this->assertSame(100.0, (float) $saleItem->amount);
        $this->assertSame(1, (int) $sale->stock_balanced);
        $this->assertSame(
            $stockBefore,
            (array) ($stockQuery->first(['shop_quantity', 'store_quantity']) ?? []),
        );
        $this->assertSame(
            $movementsBefore,
            DB::table('inventory_transactions')
                ->where('branch_id', $customer->branch_id)
                ->where('product_code', $product->product_code)
                ->count(),
        );
        $this->assertStringContainsString('reconcile exactly', $task->result['failures'][0]['message']);
        $this->assertStringContainsString('not found', strtolower($task->result['failures'][1]['message']));
        $this->assertStringContainsString('reconcile exactly', $task->result['failures'][2]['message']);
    }

    public function test_duplicate_invoice_is_skipped_and_unknown_customer_is_reported(): void
    {
        [$admin, $customer] = $this->createImportCustomer();
        $task = $this->createSalesImportTask($admin, [
            [
                'invoice_number' => 'OLD-INV-1003',
                'invoice_date' => '2025-05-01',
                'customer_num' => $customer->customer_num,
                'invoice_total' => 50,
                'balance_due' => 50,
            ],
            [
                'invoice_number' => 'OLD-INV-1003',
                'invoice_date' => '2025-05-01',
                'customer_num' => $customer->customer_num,
                'invoice_total' => 50,
                'balance_due' => 50,
            ],
            [
                'invoice_number' => 'OLD-INV-1004',
                'invoice_date' => '2025-05-02',
                'customer_num' => 999999,
                'invoice_total' => 50,
                'balance_due' => 50,
            ],
            [
                'invoice_number' => 'OLD-INV-1007',
                'invoice_date' => '2025-05-03',
                'customer_num' => $customer->customer_num,
                'invoice_total' => 20,
                'amount_paid' => 10,
                'balance_due' => 9.99,
            ],
        ]);

        $this->runImport($task);

        $task->refresh();
        $this->assertSame('completed', $task->status);
        $this->assertSame(1, $task->result['created']);
        $this->assertSame(1, $task->result['skipped']);
        $this->assertSame(2, $task->result['failed']);
        $this->assertStringContainsString('does not exist in this organization', $task->result['failures'][0]['message']);
        $this->assertStringContainsString('must reconcile', $task->result['failures'][1]['message']);
        $this->assertSame(1, CustomerInvoice::query()->where('invoice_number', 'OLD-INV-1003')->count());

        $reimport = $this->createSalesImportTask($admin, [[
            'invoice_number' => 'OLD-INV-1003',
            'invoice_date' => '2025-05-01',
            'customer_num' => $customer->customer_num,
            'invoice_total' => 50,
            'balance_due' => 50,
        ]]);
        $this->runImport($reimport);
        $this->assertSame(0, $reimport->fresh()->result['created']);
        $this->assertSame(1, $reimport->fresh()->result['skipped']);
        $this->assertSame(1, CustomerInvoice::query()->where('invoice_number', 'OLD-INV-1003')->count());
    }

    public function test_branch_limited_user_cannot_import_another_branch_customer_invoice(): void
    {
        [$admin, $customer, $organization, $headOffice] = $this->createImportCustomer();
        $otherBranch = Branch::query()->create([
            'organization_id' => $organization->id,
            'branch_code' => 'BR-2',
            'branch_name' => 'Branch Two',
            'branch_type' => 'supermarket',
        ]);

        $admin->forceFill([
            'is_admin' => false,
            'access_scope' => 'branch',
            'branch_id' => $otherBranch->id,
        ])->save();

        $task = $this->createSalesImportTask($admin, [[
            'invoice_number' => 'OLD-INV-1005',
            'invoice_date' => '2025-06-01',
            'customer_num' => $customer->customer_num,
            'invoice_total' => 50,
            'balance_due' => 50,
        ]]);

        $this->runImport($task);

        $task->refresh();
        $this->assertSame('completed', $task->status);
        $this->assertSame(0, $task->result['created']);
        $this->assertSame(1, $task->result['failed']);
        $this->assertStringContainsString('outside the importing user', $task->result['failures'][0]['message']);
        $this->assertSame((int) $headOffice->id, (int) $customer->branch_id);
        $this->assertSame(0, CustomerInvoice::query()->where('invoice_number', 'OLD-INV-1005')->count());
    }

    public function test_endpoint_requires_sales_import_page_to_be_enabled(): void
    {
        [$admin, $customer, $organization] = $this->createImportCustomer();
        $settings = $organization->module_settings ?? [];
        $settings['admin'] = array_merge($settings['admin'] ?? [], [
            'enable_advanced_data_import' => true,
            'advanced_data_import_pages' => ['sales' => false],
        ]);
        $organization->update(['module_settings' => $settings]);
        Sanctum::actingAs($admin);

        $this->postJson('/api/v1/sales/import-batch', [
            'rows' => [[
                'invoice_number' => 'OLD-INV-1006',
                'invoice_date' => '2025-07-01',
                'customer_num' => $customer->customer_num,
                'invoice_total' => 50,
                'balance_due' => 50,
            ]],
        ])->assertForbidden();

        $settings['admin']['advanced_data_import_pages']['sales'] = true;
        $organization->update(['module_settings' => $settings]);
        Queue::fake();

        $this->postJson('/api/v1/sales/import-batch', [
            'rows' => [[
                'invoice_number' => 'OLD-INV-1006',
                'invoice_date' => '2025-07-01',
                'customer_num' => $customer->customer_num,
                'invoice_total' => 50,
                'balance_due' => 50,
            ]],
        ])->assertAccepted()
            ->assertJsonStructure(['task_id']);

        Queue::assertPushed(ImportSalesJob::class);
    }

    /**
     * @return array{User, Customer, Organization, Branch}
     */
    protected function createImportCustomer(): array
    {
        $admin = User::query()->where('username', 'admin')->firstOrFail();
        $organization = Organization::query()->where('company_code', 'DEMO')->firstOrFail();
        $branch = Branch::query()->where('organization_id', $organization->id)->firstOrFail();
        $customer = Customer::query()->create([
            'customer_num' => 5200,
            'branch_id' => $branch->id,
            'organization_id' => $organization->id,
            'customer_name' => 'Historical Import Customer',
            'customer_type' => 'debtor',
            'phone_number' => '0700520000',
            'created_by' => $admin->id,
        ]);

        return [$admin, $customer, $organization, $branch];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    protected function createSalesImportTask(User $user, array $rows): BackgroundTask
    {
        return BackgroundTask::createPending(
            'sales_import',
            (int) $user->organization_id,
            (int) $user->id,
            ['rows' => $rows],
        );
    }

    protected function runImport(BackgroundTask $task): void
    {
        $this->app->call([new ImportSalesJob($task->id), 'handle']);
    }
}
