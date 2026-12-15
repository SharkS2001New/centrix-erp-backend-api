<?php

namespace Tests\Feature;

use App\Models\CreditNote;
use App\Models\CustomerReturn;
use App\Models\KraResponse;
use App\Models\Organization;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\User;
use App\Services\Kra\KraAgentBridge;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class CreditNoteReturnTest extends TestCase
{
    use RefreshesErpDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($this->user);
    }

    public function test_approve_return_creates_credit_note(): void
    {
        $product = Product::firstOrFail();
        $sale = Sale::query()->firstOrFail();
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
            'reason' => 'Damaged Product',
            'lines' => [
                [
                    'product_code' => $product->product_code,
                    'quantity_sold' => 2,
                    'return_qty' => 1,
                    'unit_price' => 100,
                    'amount' => 100,
                ],
            ],
        ])->assertCreated();

        $returnId = $created->json('id');

        $this->postJson("/api/v1/customer-returns/{$returnId}/approve")
            ->assertOk()
            ->assertJsonPath('credit_note.credit_note_no', fn ($v) => str_starts_with((string) $v, 'CN-'));

        $this->assertDatabaseHas('credit_notes', [
            'customer_return_id' => $returnId,
            'sale_id' => $sale->id,
            'organization_id' => $this->user->organization_id,
            'branch_id' => $sale->branch_id ?? $this->user->branch_id,
            'total_amount' => 100,
            'kra_status' => 'skipped',
        ]);
    }

    public function test_approve_return_skips_kra_when_sale_was_not_fiscalized_but_device_enabled(): void
    {
        $org = Organization::findOrFail($this->user->organization_id);
        $settings = $org->module_settings ?? [];
        $settings['finance'] = array_merge($settings['finance'] ?? [], [
            'enable_kra_device' => true,
            'kra_device_ip' => 'http://192.168.1.50:8010',
            'kra_serial_number' => 'DEJA02220240050',
            'kra_pin_number' => 'P052177271G',
            'default_submit_kra' => true,
        ]);
        $org->update(['module_settings' => $settings]);

        Http::fake([
            '192.168.1.50:8010/*' => Http::response([
                'success' => false,
                'message' => 'Device should not be called for non-fiscalized sales',
            ], 200),
        ]);

        $product = Product::firstOrFail();
        $sale = Sale::query()->firstOrFail();
        $sale->update(['status' => 'completed', 'order_total' => 200, 'amount_paid' => 200, 'payment_status' => 'paid']);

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

        $this->assertDatabaseMissing('kra_responses', [
            'sale_id' => $sale->id,
            'status' => 'success',
        ]);

        $created = $this->postJson('/api/v1/customer-returns', [
            'sale_id' => $sale->id,
            'reason' => 'Damaged Product',
            'refund_method' => 'CASH',
            'lines' => [
                [
                    'product_code' => $product->product_code,
                    'quantity_sold' => 2,
                    'return_qty' => 1,
                    'unit_price' => 100,
                    'amount' => 100,
                ],
            ],
        ])->assertCreated();

        $returnId = $created->json('id');

        $this->postJson("/api/v1/customer-returns/{$returnId}/approve")
            ->assertOk()
            ->assertJsonPath('credit_note.kra_status', 'skipped');

        $this->assertDatabaseHas('customer_returns', [
            'id' => $returnId,
            'status' => 'approved',
        ]);
        $this->assertDatabaseHas('credit_notes', [
            'customer_return_id' => $returnId,
            'kra_status' => 'skipped',
        ]);

        Http::assertNothingSent();
    }

    public function test_credit_note_numbers_restart_per_organization(): void
    {
        $service = app(\App\Services\Sales\CreditNoteService::class);
        $orgA = Organization::create([
            'company_code' => 'CNORGA',
            'org_name' => 'CN Org A',
            'org_email' => 'cnorga@test.com',
            'primary_tel' => '0700222001',
            'org_address' => 'Nairobi',
            'deployment_profile' => 'wholesale_retail',
        ]);
        $orgB = Organization::create([
            'company_code' => 'CNORGB',
            'org_name' => 'CN Org B',
            'org_email' => 'cnorgb@test.com',
            'primary_tel' => '0700222002',
            'org_address' => 'Nairobi',
            'deployment_profile' => 'wholesale_retail',
        ]);

        $returnId = \Illuminate\Support\Facades\DB::table('customer_returns')->insertGetId([
            'return_no' => 'RET-CN-A1',
            'return_seq' => 1,
            'organization_id' => $orgA->id,
            'branch_id' => $this->user->branch_id,
            'return_date' => now()->toDateString(),
            'status' => 'approved',
            'total_amount' => 10,
            'returned_by' => $this->user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        \Illuminate\Support\Facades\DB::table('credit_notes')->insert([
            'credit_note_no' => 'CN-0001',
            'customer_return_id' => $returnId,
            'organization_id' => $orgA->id,
            'branch_id' => $this->user->branch_id,
            'credit_date' => now()->toDateString(),
            'total_amount' => 10,
            'kra_status' => 'skipped',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame('CN-0001', $service->nextCreditNoteNo((int) $orgB->id));
        $this->assertSame('CN-0002', $service->nextCreditNoteNo((int) $orgA->id));
    }

    public function test_credit_note_creation_is_idempotent_for_the_same_return(): void
    {
        $return = CustomerReturn::create([
            'return_no' => 'RET-CN-IDEMPOTENT',
            'return_seq' => 9876,
            'organization_id' => $this->user->organization_id,
            'branch_id' => $this->user->branch_id,
            'return_date' => now()->toDateString(),
            'refund_method' => 'CASH',
            'reason' => 'Customer Rejected',
            'status' => 'approved',
            'total_amount' => 100,
            'returned_by' => $this->user->id,
            'return_kind' => 'credit_note',
        ]);
        $service = app(\App\Services\Sales\CreditNoteService::class);

        $first = $service->createForReturn($return, $this->user, []);
        $second = $service->createForReturn($return->fresh(), $this->user, []);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, CreditNote::query()->where('customer_return_id', $return->id)->count());
    }

    public function test_approve_return_queues_kra_credit_when_agent_offline(): void
    {
        $org = Organization::findOrFail($this->user->organization_id);
        $settings = $org->module_settings ?? [];
        $settings['finance'] = array_merge($settings['finance'] ?? [], [
            'enable_kra_device' => true,
            'kra_device_ip' => 'http://192.168.1.50:8010',
            'kra_serial_number' => 'DEJA02220240050',
            'kra_pin_number' => 'P052177271G',
        ]);
        $org->update(['module_settings' => $settings]);

        $product = Product::firstOrFail();
        $sale = Sale::query()->firstOrFail();
        $sale->update(['status' => 'completed', 'order_total' => 200, 'amount_paid' => 200, 'payment_status' => 'paid']);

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

        KraResponse::create([
            'sale_id' => $sale->id,
            'organization_id' => (int) $sale->organization_id,
            'order_no' => $sale->order_num ?? 90001,
            'invoice_number' => 'CU-ORIG-1',
            'receipt_signature' => 'SIG-ORIG',
            'status' => 'success',
            'response_payload' => [
                'cu_inv_no' => '00005678',
                'invoice_number' => 'CU-ORIG-1',
            ],
        ]);

        $created = $this->postJson('/api/v1/customer-returns', [
            'sale_id' => $sale->id,
            'reason' => 'Damaged Product',
            'refund_method' => 'CASH',
            'lines' => [
                [
                    'product_code' => $product->product_code,
                    'quantity_sold' => 2,
                    'return_qty' => 1,
                    'unit_price' => 100,
                    'amount' => 100,
                ],
            ],
        ])->assertCreated();

        $returnId = $created->json('id');

        // Agent never checked in → soft-approve + queue (no 55s hang, no rollback).
        $this->postJson("/api/v1/customer-returns/{$returnId}/approve")
            ->assertOk()
            ->assertJsonPath('status', 'approved')
            ->assertJsonPath('credit_note.kra_status', 'pending');

        $creditNote = CreditNote::query()->where('customer_return_id', $returnId)->firstOrFail();
        $this->assertSame('03', $creditNote->kra_refund_reason_code);
        $this->assertSame('5678', $creditNote->kra_relevant_invoice_number);
        $this->assertStringContainsString('queued', strtolower((string) $creditNote->kra_error_message));
    }

    public function test_approve_return_reuses_existing_kra_credit_without_resending(): void
    {
        $org = Organization::findOrFail($this->user->organization_id);
        $settings = $org->module_settings ?? [];
        $settings['finance'] = array_merge($settings['finance'] ?? [], [
            'enable_kra_device' => true,
            'kra_device_ip' => 'http://192.168.1.50:8010',
            'kra_serial_number' => 'DEJA02220240050',
            'kra_pin_number' => 'P052177271G',
        ]);
        $org->update(['module_settings' => $settings]);

        Http::fake([
            '192.168.1.50:8010/*' => Http::response([
                'success' => false,
                'message' => 'Device should not be called when sale already credited',
            ], 200),
        ]);

        $product = Product::firstOrFail();
        $sale = Sale::query()->firstOrFail();
        $sale->update(['status' => 'completed', 'order_total' => 200, 'amount_paid' => 200, 'payment_status' => 'paid']);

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

        KraResponse::create([
            'sale_id' => $sale->id,
            'organization_id' => (int) $sale->organization_id,
            'order_no' => $sale->order_num ?? 90001,
            'invoice_number' => 'CU-ORIG-2',
            'receipt_signature' => 'SIG-ORIG-2',
            'status' => 'success',
            'response_payload' => [
                'cu_inv_no' => '00005679',
                'invoice_number' => 'CU-ORIG-2',
                'document_type' => 'sale',
            ],
        ]);

        $existingCredit = KraResponse::create([
            'sale_id' => $sale->id,
            'organization_id' => (int) $sale->organization_id,
            'order_no' => $sale->order_num ?? 90001,
            'invoice_number' => 'CU-CREDIT-2',
            'receipt_signature' => 'SIG-CREDIT-2',
            'signature_link' => 'https://example.test/already-credited',
            'serial_number' => 'DEJA02220240050',
            'kra_timestamp' => '2026-06-11T15:00:00',
            'status' => 'success',
            'response_payload' => [
                'cu_inv_no' => '00009999',
                'invoice_number' => 'CU-CREDIT-2',
                'document_type' => 'credit_note',
                'source' => 'kra_invoice_credit',
                'relevant_invoice_number' => '5679',
            ],
        ]);

        $created = $this->postJson('/api/v1/customer-returns', [
            'sale_id' => $sale->id,
            'reason' => 'Damaged Product',
            'refund_method' => 'CASH',
            'lines' => [
                [
                    'product_code' => $product->product_code,
                    'quantity_sold' => 2,
                    'return_qty' => 1,
                    'unit_price' => 100,
                    'amount' => 100,
                ],
            ],
        ])->assertCreated();

        $returnId = $created->json('id');

        $this->postJson("/api/v1/customer-returns/{$returnId}/approve")
            ->assertOk()
            ->assertJsonPath('credit_note.kra_status', 'success')
            ->assertJsonPath('credit_note.kra_invoice_number', 'CU-CREDIT-2');

        $creditNote = CreditNote::query()->where('customer_return_id', $returnId)->firstOrFail();
        $this->assertSame('5679', $creditNote->kra_relevant_invoice_number);
        $this->assertSame($existingCredit->id, $creditNote->kra_response_payload['reused_kra_response_id'] ?? null);
        $this->assertSame('already_credited_on_kra', $creditNote->kra_response_payload['skip_reason'] ?? null);

        $this->assertDatabaseHas('customer_returns', [
            'id' => $returnId,
            'status' => 'approved',
        ]);

        Http::assertNothingSent();
    }

    public function test_fiscal_only_credit_agent_timeout_is_queued_instead_of_returned_as_error(): void
    {
        $org = Organization::findOrFail($this->user->organization_id);
        $settings = $org->module_settings ?? [];
        $settings['finance'] = array_merge($settings['finance'] ?? [], [
            'enable_kra_device' => true,
            'enable_kra_agent' => true,
            'kra_device_ip' => 'http://192.168.1.50:8010',
            'kra_serial_number' => 'DEJA02220240050',
            'kra_pin_number' => 'P052177271G',
        ]);
        $org->update(['module_settings' => $settings]);

        $product = Product::firstOrFail();
        $sale = Sale::query()->firstOrFail();
        $sale->update(['status' => 'completed', 'order_total' => 200, 'amount_paid' => 200, 'payment_status' => 'paid']);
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
        $source = KraResponse::query()->create([
            'sale_id' => $sale->id,
            'organization_id' => (int) $sale->organization_id,
            'order_no' => $sale->order_num ?? 90001,
            'invoice_number' => 'CU-ORIG-TIMEOUT',
            'status' => 'success',
            'request_payload' => ['sign_structure' => ['TraderSystemInvoiceNumber' => '1234567890']],
            'response_payload' => ['document_type' => 'sale', 'cu_inv_no' => '00005678'],
        ]);
        $bridge = app(KraAgentBridge::class);
        $agent = $bridge->resolveOrCreateForOrganization((int) $org->id, $settings['finance']);
        $bridge->touchAgent($agent, 'test', true, '');
        config(['testing.kra_agent_command_handler' => fn () => [
            'status' => 504,
            'body' => [
                'success' => false,
                'message' => 'Could not reach Comstore via Centrix KRA Agent. Confirm CentrixKraAgent is online and Comstore is started, then try again.',
            ],
        ]]);

        $response = $this->postJson("/api/v1/kra-responses/{$source->id}/credit", [
            'refund_reason_code' => '06',
        ]);

        $response->assertStatus(202)
            ->assertJsonPath('success', true)
            ->assertJsonPath('queued', true);
        $credit = KraResponse::query()
            ->where('sale_id', $sale->id)
            ->where('response_payload->source', 'kra_invoice_credit')
            ->firstOrFail();
        $this->assertSame('pending', $credit->status);
        $traderInvoice = data_get($credit->request_payload, 'sign_structure.TraderSystemInvoiceNumber');
        $this->assertMatchesRegularExpression('/^\d{1,10}$/', (string) $traderInvoice);

        $this->postJson("/api/v1/kra-responses/{$source->id}/credit", [
            'refund_reason_code' => '06',
        ])->assertStatus(202)->assertJsonPath('queued', true);

        $this->assertSame(1, KraResponse::query()
            ->where('sale_id', $sale->id)
            ->where('response_payload->source', 'kra_invoice_credit')
            ->count());
        $this->assertSame(
            $traderInvoice,
            data_get(KraResponse::query()
                ->where('sale_id', $sale->id)
                ->where('response_payload->source', 'kra_invoice_credit')
                ->firstOrFail()
                ->request_payload, 'sign_structure.TraderSystemInvoiceNumber'),
        );

        config(['testing.kra_agent_command_handler' => function (string $path): array {
            return [
                'success' => true,
                'body' => $path === '/api/complete-workflow'
                    ? [
                        'success' => true,
                        'message' => 'Credit note signed',
                        'invoice_number' => 'CU-CREDIT-RETRIED',
                        'cu-inv-no' => '00009901',
                        'Receipt Signature' => 'SIG-CREDIT-RETRIED',
                        'signature_link' => 'https://example.test/credit-retried',
                        'serial_number' => 'DEJA02220240050',
                        'timestamp' => now()->toIso8601String(),
                        'transmit_status' => 'Invoice has been transmitted to eTIMS.',
                    ]
                    : [
                        'Success' => true,
                        'Message' => 'Invoices queued for manual upload to ETIMS successfully',
                    ],
            ];
        }]);

        $stats = app(\App\Services\Sales\CreditNoteService::class)
            ->retryPendingKraCredits(10, (int) $sale->organization_id);
        $this->assertSame(1, $stats['succeeded']);
        $this->assertSame('success', $credit->fresh()->status);
        $this->assertSame(
            $traderInvoice,
            data_get($credit->fresh()->request_payload, 'sign_structure.TraderSystemInvoiceNumber'),
        );
        $this->assertSame((int) $sale->id, (int) Sale::query()->findOrFail($sale->id)->id);
    }

    public function test_fiscal_only_credit_retry_is_idempotent_when_already_succeeded(): void
    {
        $org = Organization::findOrFail($this->user->organization_id);
        $settings = $org->module_settings ?? [];
        $settings['finance'] = array_merge($settings['finance'] ?? [], [
            'enable_kra_device' => true,
            'kra_device_ip' => 'http://192.168.1.50:8010',
            'kra_serial_number' => 'DEJA02220240050',
            'kra_pin_number' => 'P052177271G',
        ]);
        $org->update(['module_settings' => $settings]);

        Http::fake([
            '192.168.1.50:8010/*' => Http::response([
                'success' => false,
                'message' => 'Device should not be called when sale already credited',
            ], 200),
        ]);

        $product = Product::firstOrFail();
        $sale = Sale::query()->firstOrFail();
        $sale->update(['status' => 'completed', 'order_total' => 200, 'amount_paid' => 200, 'payment_status' => 'paid']);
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

        $source = KraResponse::query()->create([
            'sale_id' => $sale->id,
            'organization_id' => (int) $sale->organization_id,
            'order_no' => $sale->order_num ?? 90001,
            'invoice_number' => 'CU-ORIG-IDEMP',
            'status' => 'success',
            'response_payload' => [
                'document_type' => 'sale',
                'cu_inv_no' => '00005679',
                'invoice_number' => 'CU-ORIG-IDEMP',
            ],
        ]);

        $existingCredit = KraResponse::query()->create([
            'sale_id' => $sale->id,
            'organization_id' => (int) $sale->organization_id,
            'order_no' => $sale->order_num ?? 90001,
            'invoice_number' => 'CU-CREDIT-IDEMP',
            'status' => 'success',
            'response_payload' => [
                'document_type' => 'credit_note',
                'source' => 'kra_invoice_credit',
                'relevant_invoice_number' => '5679',
                'source_kra_response_id' => $source->id,
                'cu_inv_no' => '00009999',
                'invoice_number' => 'CU-CREDIT-IDEMP',
            ],
        ]);

        $this->postJson("/api/v1/kra-responses/{$source->id}/credit", [
            'refund_reason_code' => '06',
        ])
            ->assertOk()
            ->assertJsonPath('already_credited', true)
            ->assertJsonPath('kra_response.id', $existingCredit->id);

        $this->assertSame(1, KraResponse::query()
            ->where('sale_id', $sale->id)
            ->where('response_payload->source', 'kra_invoice_credit')
            ->where('status', 'success')
            ->count());

        Http::assertNothingSent();
    }

    public function test_approve_return_soft_approves_when_kra_unavailable_and_queues_credit(): void
    {
        $org = Organization::findOrFail($this->user->organization_id);
        $settings = $org->module_settings ?? [];
        $settings['finance'] = array_merge($settings['finance'] ?? [], [
            'enable_kra_device' => true,
            'kra_device_ip' => 'http://192.168.1.50:8010',
            'kra_serial_number' => 'DEJA02220240050',
            'kra_pin_number' => 'P052177271G',
        ]);
        $org->update(['module_settings' => $settings]);

        $product = Product::firstOrFail();
        $sale = Sale::query()->firstOrFail();
        $sale->update(['status' => 'completed', 'order_total' => 200, 'amount_paid' => 200, 'payment_status' => 'paid']);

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

        KraResponse::create([
            'sale_id' => $sale->id,
            'organization_id' => (int) $sale->organization_id,
            'order_no' => $sale->order_num ?? 90001,
            'invoice_number' => 'CU-ORIG-2',
            'status' => 'success',
            'response_payload' => [
                'cu_inv_no' => '00009999',
                'invoice_number' => 'CU-ORIG-2',
            ],
        ]);

        $created = $this->postJson('/api/v1/customer-returns', [
            'sale_id' => $sale->id,
            'reason' => 'Damaged Product',
            'lines' => [
                [
                    'product_code' => $product->product_code,
                    'quantity_sold' => 2,
                    'return_qty' => 1,
                    'unit_price' => 100,
                    'amount' => 100,
                ],
            ],
        ])->assertCreated();

        $returnId = $created->json('id');

        $this->postJson("/api/v1/customer-returns/{$returnId}/approve")
            ->assertOk()
            ->assertJsonPath('status', 'approved')
            ->assertJsonPath('credit_note.kra_status', 'pending');

        $this->assertDatabaseHas('customer_returns', [
            'id' => $returnId,
            'status' => 'approved',
        ]);
        $this->assertDatabaseHas('credit_notes', [
            'customer_return_id' => $returnId,
            'kra_status' => 'pending',
        ]);

        $this->artisan('erp:retry-pending-kra-credit-notes', ['--force' => true])
            ->assertSuccessful();

        // Agent still offline — stays pending for the next daytime hourly run.
        $this->assertDatabaseHas('credit_notes', [
            'customer_return_id' => $returnId,
            'kra_status' => 'pending',
        ]);
    }

    public function test_create_amount_only_credit_note_without_products(): void
    {
        \App\Models\PlatformSubscription::query()->firstOrCreate(
            ['organization_id' => $this->user->organization_id],
            [
                'status' => 'active',
                'current_period_start' => now()->subMonth()->toDateString(),
                'current_period_end' => now()->addYear()->toDateString(),
                'renewal_price' => 0,
                'amount' => 0,
                'currency' => 'KES',
            ],
        );

        $sale = Sale::query()->firstOrFail();
        $sale->update([
            'status' => 'completed',
            'order_total' => 1000,
            'amount_paid' => 850,
            'payment_status' => 'partial',
        ]);

        $created = $this->postJson('/api/v1/credit-notes', [
            'sale_id' => $sale->id,
            'reason' => 'Price adjustment',
            'refund_method' => 'ACCOUNT',
            'notes' => 'Customer underpaid due to agreed price difference',
            'total_amount' => 150,
            'lines' => [],
        ])->assertCreated();

        $this->assertSame(150.0, (float) $created->json('total_amount'));
        $this->assertSame('credit_note', $created->json('return_kind'));
        $this->assertSame('pending', $created->json('status'));
        $this->assertTrue((bool) $created->json('pending_return_only'));

        $returnId = (int) $created->json('id');
        $this->assertDatabaseHas('customer_returns', [
            'id' => $returnId,
            'return_kind' => 'credit_note',
            'total_amount' => 150,
            'stock_location' => 'shop',
        ]);
        $this->assertDatabaseMissing('customer_return_lines', [
            'customer_return_id' => $returnId,
        ]);

        // Pending credit notes (without stock return) must appear on the credit-notes list.
        $listed = $this->getJson('/api/v1/credit-notes?status=pending&from_date='.now()->subDay()->toDateString().'&to_date='.now()->toDateString())
            ->assertOk();
        $this->assertTrue(
            collect($listed->json('data'))->contains(fn ($row) => (int) ($row['id'] ?? 0) === $returnId),
            'Pending credit note should appear under /credit-notes',
        );

        $approved = $this->postJson("/api/v1/credit-notes/{$returnId}/approve")
            ->assertOk();

        $this->assertSame('approved', $approved->json('status'));
        $this->assertFalse((bool) $approved->json('pending_return_only'));
        $this->assertNotEmpty($approved->json('credit_note_no'));
        $this->assertSame(850.0, (float) $sale->fresh()->order_total);
    }
}
