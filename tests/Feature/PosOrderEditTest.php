<?php

namespace Tests\Feature;

use App\Models\CurrentStock;
use App\Models\CreditNote;
use App\Models\CustomerReturn;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\Sale;
use App\Models\User;
use App\Services\Erp\ErpContext;
use App\Services\Kra\KraAgentBridge;
use App\Services\Sales\CreditNoteService;
use App\Services\Sales\PosOrderEditService;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class PosOrderEditTest extends TestCase
{
    use RefreshesErpDatabase;

    protected User $user;

    protected string $productCodeA;

    protected string $productCodeB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($this->user);

        $products = Product::query()->limit(2)->get();
        $this->productCodeA = $products[0]->product_code;
        $this->productCodeB = $products[1]->product_code;
    }

    public function test_completed_pos_order_restore_blocked_when_flag_off(): void
    {
        $this->setPosOrderEditEnabled(false);

        $sale = $this->completePosSale($this->productCodeA, 1);

        $this->postJson("/api/v1/sales/orders/{$sale['id']}/restore-to-cart", [
            'replace' => true,
        ])->assertStatus(422);
    }

    public function test_completed_pos_order_can_be_restored_when_flag_on(): void
    {
        $this->setPosOrderEditEnabled(true);

        $sale = $this->completePosSale($this->productCodeA, 2);

        $cart = $this->postJson("/api/v1/sales/orders/{$sale['id']}/restore-to-cart", [
            'replace' => true,
        ])->assertOk()->json();

        $this->assertCount(1, $cart['lines'] ?? []);
        $this->assertEquals(2.0, (float) ($cart['lines'][0]['quantity'] ?? 0));
        $this->assertEquals((int) $sale['id'], (int) ($cart['superseded_sale_id'] ?? 0));
        $this->assertEquals((int) $sale['order_num'], $cart['held_order_num'] ?? null);
        $this->assertEquals((int) $sale['id'], (int) ($cart['restored_from_sale']['id'] ?? 0));
    }

    public function test_offline_sync_restore_does_not_replace_sticky_till_cart(): void
    {
        $this->setPosOrderEditEnabled(true);

        $sale = $this->completePosSale($this->productCodeA, 2);

        $stickyId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
        ])->assertCreated()->json('id');

        $this->postJson("/api/v1/sales/carts/{$stickyId}/lines", [
            'product_code' => $this->productCodeB,
            'quantity' => 1,
        ])->assertCreated();

        $dedicatedId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
            'offline_sync' => true,
        ])->assertCreated()->json('id');

        $this->assertNotSame((int) $stickyId, (int) $dedicatedId);

        $restored = $this->postJson("/api/v1/sales/orders/{$sale['id']}/restore-to-cart", [
            'replace' => true,
            'offline_sync' => true,
            'cart_id' => $dedicatedId,
        ])->assertOk()->json();

        $this->assertSame((int) $dedicatedId, (int) ($restored['id'] ?? 0));
        $this->assertEquals((int) $sale['id'], (int) ($restored['superseded_sale_id'] ?? 0));
        $this->assertSame($this->productCodeA, (string) ($restored['lines'][0]['product_code'] ?? ''));

        $sticky = $this->getJson("/api/v1/sales/carts/{$stickyId}")->assertOk()->json();
        $this->assertSame($this->productCodeB, (string) ($sticky['lines'][0]['product_code'] ?? ''));
        $this->assertSame(0, (int) ($sticky['superseded_sale_id'] ?? 0));
    }

    public function test_restore_same_sale_again_resumes_without_replacing_lines(): void
    {
        $this->setPosOrderEditEnabled(true);

        $sale = $this->completePosSale($this->productCodeA, 2);

        $first = $this->postJson("/api/v1/sales/orders/{$sale['id']}/restore-to-cart", [
            'replace' => true,
        ])->assertOk()->json();

        $lineId = $first['lines'][0]['id'] ?? null;
        $this->assertNotNull($lineId);

        $second = $this->postJson("/api/v1/sales/orders/{$sale['id']}/restore-to-cart", [
            'replace' => false,
        ])->assertOk()->json();

        $this->assertCount(1, $second['lines'] ?? []);
        $this->assertEquals($lineId, $second['lines'][0]['id'] ?? null);
        $this->assertEquals((int) $sale['id'], (int) ($second['superseded_sale_id'] ?? 0));
    }

    public function test_pos_edit_swaps_product_and_restores_stock_correctly(): void
    {
        $this->setPosOrderEditEnabled(true);

        $beforeA = $this->onHandShop($this->productCodeA);
        $beforeB = $this->onHandShop($this->productCodeB);

        $sale = $this->completePosSale($this->productCodeA, 3);
        $this->assertEquals($beforeA - 3, $this->onHandShop($this->productCodeA));

        $cart = $this->postJson("/api/v1/sales/orders/{$sale['id']}/restore-to-cart", [
            'replace' => true,
        ])->assertOk()->json();

        $this->assertEquals($beforeA, $this->onHandShop($this->productCodeA));

        $lineRef = $cart['lines'][0]['update_code'] ?? $cart['lines'][0]['id'] ?? null;
        $this->assertNotEmpty($lineRef);

        $this->deleteJson("/api/v1/sales/carts/{$cart['id']}/lines/{$lineRef}")
            ->assertOk();

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
            'product_code' => $this->productCodeB,
            'quantity' => 2,
        ])->assertCreated();

        $newSale = $this->postJson("/api/v1/sales/carts/{$cart['id']}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
        ])->assertCreated()->json();

        $this->assertEquals('completed', $newSale['status']);
        $this->assertEquals((int) $sale['order_num'], (int) $newSale['order_num']);
        $this->assertEquals($beforeA, $this->onHandShop($this->productCodeA));
        $this->assertEquals($beforeB - 2, $this->onHandShop($this->productCodeB));
    }

    public function test_pos_edit_creates_kra_credit_note_when_sale_was_fiscalized(): void
    {
        $this->setPosOrderEditEnabled(true);
        $this->enableKraAgent();

        $deviceTransactionLevels = [];
        config(['testing.kra_agent_command_handler' => function () use (&$deviceTransactionLevels) {
            $deviceTransactionLevels[] = DB::transactionLevel();

            return [
                'status' => 200,
                'body' => [
                    'success' => true,
                    'message' => 'OK',
                    'invoice_number' => 'CU-EDIT-001',
                    'Receipt Signature' => 'SIG-EDIT',
                    'signature_link' => 'https://example.test/qr',
                    'serial_number' => 'DEJA02220240050',
                    'timestamp' => '2026-06-11T12:00:00',
                ],
            ];
        }]);

        $sale = $this->completePosSale($this->productCodeA, 1, ['submit_kra' => true]);

        $this->assertDatabaseHas('kra_responses', [
            'sale_id' => $sale['id'],
            'status' => 'success',
        ]);

        $this->postJson("/api/v1/sales/orders/{$sale['id']}/restore-to-cart", [
            'replace' => true,
        ])->assertOk();

        $this->assertDatabaseHas('customer_returns', [
            'sale_id' => $sale['id'],
            'return_kind' => 'pos_edit',
            'status' => 'approved',
        ]);

        $return = CustomerReturn::query()
            ->where('sale_id', $sale['id'])
            ->where('return_kind', 'pos_edit')
            ->first();

        $this->assertNotNull($return);
        $this->assertDatabaseHas('credit_notes', [
            'customer_return_id' => $return->id,
            'kra_status' => 'success',
        ]);
        $this->assertNotEmpty($deviceTransactionLevels);
        $this->assertSame(
            [0],
            array_values(array_unique($deviceTransactionLevels)),
            'KRA device I/O must not run while a database transaction holds sales locks.',
        );
    }

    public function test_pos_edit_kra_void_waits_for_outer_transaction_commit(): void
    {
        $this->setPosOrderEditEnabled(true);
        $this->enableKraAgent();

        $deviceTransactionLevels = [];
        config(['testing.kra_agent_command_handler' => function () use (&$deviceTransactionLevels) {
            $deviceTransactionLevels[] = DB::transactionLevel();

            return [
                'status' => 200,
                'body' => [
                    'success' => true,
                    'message' => 'OK',
                    'invoice_number' => 'CU-EDIT-NESTED-001',
                    'Receipt Signature' => 'SIG-EDIT-NESTED',
                    'signature_link' => 'https://example.test/qr',
                    'serial_number' => 'DEJA02220240050',
                    'timestamp' => '2026-06-11T12:00:00',
                ],
            ];
        }]);

        $sale = $this->completePosSale($this->productCodeA, 1, ['submit_kra' => true]);
        $deviceTransactionLevels = [];
        $saleModel = Sale::findOrFail($sale['id']);
        $gate = app(ErpContext::class)->gateForUser($this->user);

        DB::transaction(function () use ($saleModel, $gate): void {
            $this->assertGreaterThan(0, DB::transactionLevel());
            app(PosOrderEditService::class)->fiscalVoidBeforeEdit($saleModel, $this->user, $gate);
        });

        $this->assertNotEmpty($deviceTransactionLevels);
        $this->assertSame(
            [0],
            array_values(array_unique($deviceTransactionLevels)),
            'The checkout safety-net must defer KRA agent I/O until its outer transaction commits.',
        );
        $this->assertDatabaseHas('customer_returns', [
            'sale_id' => $sale['id'],
            'return_kind' => 'pos_edit',
            'status' => 'approved',
        ]);
        $this->assertDatabaseHas('credit_notes', [
            'kra_status' => 'success',
        ]);
    }

    public function test_inflight_credit_excludes_other_connections_and_does_not_block_cart_insert(): void
    {
        $this->setPosOrderEditEnabled(true);
        $this->enableKraAgent();
        $sale = $this->completePosSale($this->productCodeA, 1, ['submit_kra' => true]);
        $primary = DB::getDefaultConnection();
        config(['database.connections.credit_contender' => config('database.connections.'.$primary)]);
        $observed = [];
        $calls = 0;
        $error = null;

        config(['testing.kra_agent_command_handler' => function (string $path, array $body) use (&$calls, &$observed, &$error, $primary): array {
            if ($path !== '/api/complete-workflow') {
                return ['body' => ['success' => true]];
            }
            $calls++;
            if ($calls === 1) {
                try {
                    $observed['transaction_level'] = DB::transactionLevel();
                    $note = CreditNote::query()->latest('id')->firstOrFail();
                    $observed['sent_number'] = data_get($body, 'sign_structure.TraderSystemInvoiceNumber');
                    DB::setDefaultConnection('credit_contender');
                    DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
                    $observed['stored_number'] = data_get(CreditNote::findOrFail($note->id)->kra_request_payload, 'sign_structure.TraderSystemInvoiceNumber');
                    $observed['manual_status'] = app(CreditNoteService::class)->attemptKraForCreditNote((int) $note->id)->kra_status;
                    $observed['retry'] = app(CreditNoteService::class)->retryPendingKraCredits(50, (int) $note->organization_id);
                    $observed['retry_count'] = data_get(CreditNote::findOrFail($note->id)->kra_response_payload, 'auto_retry_count', 0);
                    // Same FK checks as the reported cart INSERT, while KRA is in flight.
                    $observed['cart_id'] = DB::table('temporary_carts')->insertGetId([
                        'user_id' => $this->user->id,
                        'organization_id' => $this->user->organization_id,
                        'branch_id' => $this->user->branch_id,
                        'channel' => 'mobile',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                } catch (\Throwable $e) {
                    $error = $e;
                } finally {
                    DB::setDefaultConnection($primary);
                }
            }

            return ['body' => ['success' => true, 'invoice_number' => 'CN-CONCURRENT']];
        }]);

        try {
            app(PosOrderEditService::class)->fiscalVoidBeforeEdit(
                Sale::findOrFail($sale['id']), $this->user, app(ErpContext::class)->gateForUser($this->user),
            );
            if ($error) {
                throw $error;
            }
            $this->assertSame(1, $calls);
            $this->assertSame(0, $observed['transaction_level']);
            $this->assertNotEmpty($observed['sent_number']);
            $this->assertSame($observed['sent_number'], $observed['stored_number']);
            $this->assertSame('pending', $observed['manual_status']);
            $this->assertSame(0, $observed['retry']['attempted']);
            $this->assertSame(1, $observed['retry']['skipped']);
            $this->assertSame(0, $observed['retry_count']);
            $this->assertGreaterThan(0, $observed['cart_id']);
            $note = CreditNote::query()->where('sale_id', $sale['id'])->firstOrFail();
            $this->assertSame('success', $note->kra_status);
            $key = 'kra_credit:'.substr(hash('sha256', DB::getDatabaseName()), 0, 16).':'.$note->id;
            $this->assertNull(DB::connection('credit_contender')->selectOne('SELECT IS_USED_LOCK(?) AS owner', [$key])->owner);
        } finally {
            DB::setDefaultConnection($primary);
            DB::purge('credit_contender');
        }
    }

    public function test_credit_retry_reuses_persisted_number_after_exception_and_reloads_stale_models(): void
    {
        $this->setPosOrderEditEnabled(true);
        $this->enableKraAgent();
        $sale = $this->completePosSale($this->productCodeA, 1, ['submit_kra' => true]);
        $numbers = [];
        config(['testing.kra_agent_command_handler' => function (string $path, array $body) use (&$numbers): array {
            if ($path !== '/api/complete-workflow') {
                return ['body' => ['success' => true]];
            }
            $numbers[] = data_get($body, 'sign_structure.TraderSystemInvoiceNumber');
            if (count($numbers) === 1) {
                throw new \RuntimeException('Connection timed out after sending credit');
            }

            return ['body' => ['success' => true, 'invoice_number' => 'CN-RETRY']];
        }]);
        app(PosOrderEditService::class)->fiscalVoidBeforeEdit(
            Sale::findOrFail($sale['id']), $this->user, app(ErpContext::class)->gateForUser($this->user),
        );
        $stale = CreditNote::query()->where('sale_id', $sale['id'])->firstOrFail();
        $this->assertSame('pending', $stale->kra_status);
        $this->assertNotEmpty($numbers[0]);
        $this->assertSame($numbers[0], data_get($stale->kra_request_payload, 'sign_structure.TraderSystemInvoiceNumber'));

        $stats = app(CreditNoteService::class)->retryPendingKraCredits(50, (int) $this->user->organization_id);
        $this->assertSame(1, $stats['succeeded']);
        $this->assertCount(2, $numbers);
        $this->assertSame($numbers[0], $numbers[1]);
        $this->assertSame('success', app(CreditNoteService::class)->attemptKraForCreditNote($stale)->kra_status);
        $this->assertCount(2, $numbers, 'A stale pending model must not resubmit a successful credit.');
    }

    public function test_pos_edit_outer_rollback_never_sends_credit(): void
    {
        $this->setPosOrderEditEnabled(true);
        $this->enableKraAgent();
        $sale = $this->completePosSale($this->productCodeA, 1, ['submit_kra' => true]);
        $calls = 0;
        config(['testing.kra_agent_command_handler' => function () use (&$calls): array {
            $calls++;

            return ['body' => ['success' => true]];
        }]);
        DB::beginTransaction();
        try {
            app(PosOrderEditService::class)->fiscalVoidBeforeEdit(
                Sale::findOrFail($sale['id']), $this->user, app(ErpContext::class)->gateForUser($this->user),
            );
            $this->assertSame(0, $calls);
        } finally {
            DB::rollBack();
        }
        DB::transaction(static fn () => null);
        $this->assertSame(0, $calls);
        $this->assertDatabaseMissing('customer_returns', ['sale_id' => $sale['id'], 'return_kind' => 'pos_edit']);
    }

    public function test_pos_edit_void_soft_fails_when_kra_device_is_down(): void
    {
        $this->setPosOrderEditEnabled(true);
        $this->enableKraAgent();

        $sale = $this->completePosSale($this->productCodeA, 1, ['submit_kra' => true]);
        config(['testing.kra_agent_command_handler' => static fn () => [
            'body' => ['success' => false, 'message' => 'Device offline'],
        ]]);

        $this->assertDatabaseHas('kra_responses', [
            'sale_id' => $sale['id'],
            'status' => 'success',
        ]);

        $this->postJson("/api/v1/sales/orders/{$sale['id']}/restore-to-cart", [
            'replace' => true,
        ])->assertOk();

        $return = CustomerReturn::query()
            ->where('sale_id', $sale['id'])
            ->where('return_kind', 'pos_edit')
            ->where('status', 'approved')
            ->first();

        $this->assertNotNull($return);
        $status = CreditNote::query()->where('customer_return_id', $return->id)->value('kra_status');
        $this->assertContains($status, ['pending', 'failed']);
    }

    public function test_manager_with_order_edit_permission_can_restore_another_users_booked_order(): void
    {
        $cashier = $this->createSalesUser('pos_edit_cashier', [
            'sales.orders.create',
            'pos.checkout.create',
            'pos.terminal.view',
        ]);
        $manager = $this->createSalesUser('pos_edit_manager', [
            'sales.orders.create',
            'sales.orders.edit',
            'pos.checkout.create',
            'pos.terminal.view',
        ]);

        Sanctum::actingAs($cashier);

        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'backend',
            'order_source' => 'backoffice',
            'branch_id' => $cashier->branch_id,
        ])->assertCreated()->json('id');

        $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCodeA,
            'quantity' => 2,
        ])->assertCreated();

        $sale = $this->postJson("/api/v1/sales/carts/{$cartId}/checkout", [
            'save_only' => true,
        ])->assertCreated()->json();

        $this->assertSame('booked', $sale['status']);
        $this->assertSame($cashier->id, (int) $sale['cashier_id']);

        Sanctum::actingAs($manager);

        $cart = $this->postJson("/api/v1/sales/orders/{$sale['id']}/restore-to-cart", [
            'replace' => true,
        ])->assertOk()->json();

        $this->assertCount(1, $cart['lines'] ?? []);
        $this->assertEquals((int) $sale['id'], (int) ($cart['superseded_sale_id'] ?? 0));
    }

    public function test_capabilities_expose_pos_order_edit_flag(): void
    {
        $this->setPosOrderEditEnabled(true);

        $this->getJson('/api/v1/erp/capabilities')
            ->assertOk()
            ->assertJsonPath('pos_order_edit_enabled', true)
            ->assertJsonPath('module_settings.sales.enable_pos_order_edit', true);
    }

    public function test_platform_sales_config_persists_enable_pos_order_edit(): void
    {
        config(['erp.allow_org_provisioning' => true]);

        $superAdmin = User::where('username', 'superadmin')->firstOrFail();
        Sanctum::actingAs($superAdmin);

        $orgId = (int) Organization::query()->where('company_code', 'DEMO')->value('id');

        $this->patchJson("/api/v1/admin/organizations/{$orgId}", [
            'sales_platform' => ['enable_pos_order_edit' => true],
        ])->assertOk()
            ->assertJsonPath('sales_platform.enable_pos_order_edit', true);

        $org = Organization::findOrFail($orgId);
        $this->assertTrue((bool) ($org->module_settings['sales']['enable_pos_order_edit'] ?? false));

        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/erp/capabilities')
            ->assertOk()
            ->assertJsonPath('pos_order_edit_enabled', true);
    }

    public function test_platform_sales_config_persists_append_same_day_customer_orders(): void
    {
        config(['erp.allow_org_provisioning' => true]);

        $superAdmin = User::where('username', 'superadmin')->firstOrFail();
        Sanctum::actingAs($superAdmin);

        $orgId = (int) Organization::query()->where('company_code', 'DEMO')->value('id');

        $this->patchJson("/api/v1/admin/organizations/{$orgId}", [
            'sales_platform' => [
                'append_same_day_customer_orders' => true,
                'enable_pos_order_edit' => true,
            ],
        ])->assertOk()
            ->assertJsonPath('sales_platform.append_same_day_customer_orders', true);

        $org = Organization::findOrFail($orgId);
        $this->assertTrue((bool) ($org->module_settings['sales']['append_same_day_customer_orders'] ?? false));

        // Reloading the org payload (same path as the platform UI after save) must keep the flag.
        $this->getJson("/api/v1/admin/organizations/{$orgId}")
            ->assertOk()
            ->assertJsonPath('sales_platform.append_same_day_customer_orders', true);
    }

    public function test_clearing_cart_after_completed_edit_does_not_reclaim_taken_order_num(): void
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

        $this->setPosOrderEditEnabled(true);

        $sale = $this->completePosSale($this->productCodeA, 1);
        $saleId = (int) $sale['id'];
        $orderNum = (int) $sale['order_num'];

        // Simulate successful edit checkout: original tombstoned, replacement owns the number.
        Sale::query()->whereKey($saleId)->update([
            'order_num' => 9_000_000 + $saleId,
            'status' => 'cancelled',
            'archived' => 1,
            'cancelled_at' => now(),
            'fulfillment_meta' => [
                'superseded_by_edit' => true,
                'original_order_num' => $orderNum,
                'original_status' => 'paid',
                'original_stock_balanced' => true,
                'pos_editing_in_progress' => true,
            ],
        ]);

        $replacement = Sale::query()->create([
            'order_num' => $orderNum,
            'branch_id' => $this->user->branch_id,
            'organization_id' => $this->user->organization_id,
            'channel' => 'pos',
            'cashier_id' => $this->user->id,
            'status' => 'paid',
            'payment_status' => 'paid',
            'total_vat' => 0,
            'order_total' => 100,
            'amount_paid' => 100,
            'stock_balanced' => 0,
            'archived' => 0,
            'fulfillment_meta' => [
                'supersedes_sale_id' => $saleId,
                'pos_edit' => true,
            ],
        ]);

        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
        ])->assertCreated()->json('id');

        DB::table('temporary_carts')->where('id', $cartId)->update([
            'held_order_num' => $orderNum,
            'superseded_sale_id' => $saleId,
        ]);

        $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCodeA,
            'quantity' => 1,
        ])->assertCreated();

        // Must not 500 / 1062 — replacement keeps #, tombstone stays tombstoned.
        $this->deleteJson("/api/v1/sales/carts/{$cartId}/lines")->assertOk();

        $this->assertSame(9_000_000 + $saleId, (int) Sale::query()->findOrFail($saleId)->order_num);
        $this->assertSame($orderNum, (int) Sale::query()->findOrFail($replacement->id)->order_num);
        $this->assertSame('cancelled', (string) Sale::query()->findOrFail($saleId)->status);
        $this->assertSame('paid', (string) Sale::query()->findOrFail($replacement->id)->status);
    }

    public function test_previous_order_edit_checkout_keeps_same_order_num_without_collision(): void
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

        $this->setPosOrderEditEnabled(true);

        $original = $this->completePosSale($this->productCodeA, 2);
        $originalId = (int) $original['id'];
        $orderNum = (int) $original['order_num'];

        $cart = $this->postJson("/api/v1/sales/orders/{$originalId}/restore-to-cart", [
            'replace' => true,
        ])->assertOk()->json();

        $this->assertSame($orderNum, (int) ($cart['held_order_num'] ?? 0));
        $this->assertSame($originalId, (int) ($cart['superseded_sale_id'] ?? 0));

        $revised = $this->postJson("/api/v1/sales/carts/{$cart['id']}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
        ])->assertCreated()->json();

        $this->assertNotSame($originalId, (int) $revised['id']);
        $this->assertSame($orderNum, (int) $revised['order_num']);

        $tombstone = Sale::query()->findOrFail($originalId);
        $this->assertSame(9_000_000 + $originalId, (int) $tombstone->order_num);
        $this->assertSame('cancelled', (string) $tombstone->status);
        $this->assertTrue((bool) (($tombstone->fulfillment_meta ?? [])['edit_checkout_completed'] ?? false));

        // Stale clear of a cart still pointing at the tombstone must be a no-op success.
        $staleCartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
        ])->assertCreated()->json('id');
        DB::table('temporary_carts')->where('id', $staleCartId)->update([
            'held_order_num' => $orderNum,
            'superseded_sale_id' => $originalId,
        ]);
        $this->deleteJson("/api/v1/sales/carts/{$staleCartId}/lines")->assertOk();

        $this->assertSame($orderNum, (int) Sale::query()->findOrFail((int) $revised['id'])->order_num);
        $this->assertSame(9_000_000 + $originalId, (int) Sale::query()->findOrFail($originalId)->order_num);
        $this->assertSame(
            1,
            Sale::query()->where('organization_id', $this->user->organization_id)->where('order_num', $orderNum)->count(),
        );
    }

    /** @param array<string, mixed> $checkoutExtra */
    protected function completePosSale(string $productCode, float $quantity, array $checkoutExtra = []): array
    {
        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
        ])->assertCreated()->json('id');

        $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $productCode,
            'quantity' => $quantity,
        ])->assertCreated();

        return $this->postJson("/api/v1/sales/carts/{$cartId}/checkout", array_merge([
            'status' => 'completed',
            'payment_method_code' => 'CASH',
        ], $checkoutExtra))->assertCreated()->json();
    }

    protected function setPosOrderEditEnabled(bool $enabled): void
    {
        $org = Organization::findOrFail($this->user->organization_id);
        $settings = $org->module_settings ?? [];
        $settings['sales'] = array_merge($settings['sales'] ?? [], [
            'enable_pos_order_edit' => $enabled,
        ]);
        $org->update(['module_settings' => $settings]);
    }

    protected function enableKraDevice(): void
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
    }

    protected function enableKraAgent(): void
    {
        $this->enableKraDevice();

        $org = Organization::findOrFail($this->user->organization_id);
        $settings = $org->module_settings ?? [];
        $settings['finance'] = array_merge($settings['finance'] ?? [], [
            'enable_kra_agent' => true,
        ]);
        $org->update(['module_settings' => $settings]);

        $bridge = app(KraAgentBridge::class);
        $agent = $bridge->resolveOrCreateForOrganization((int) $org->id, $settings['finance']);
        $bridge->touchAgent($agent, 'test', true, '');
    }

    protected function onHandShop(string $productCode): float
    {
        return (float) CurrentStock::where('product_code', $productCode)
            ->where('branch_id', $this->user->branch_id)
            ->value('shop_quantity');
    }

    /** @param list<string> $permissionCodes */
    protected function createSalesUser(string $username, array $permissionCodes): User
    {
        $role = Role::query()->firstOrCreate(
            ['role_name' => 'POS Edit Test '.md5($username)],
            ['scope' => 'branch', 'is_active' => true],
        );

        $permissionIds = Permission::query()
            ->whereIn('permission_code', $permissionCodes)
            ->pluck('id')
            ->all();
        $this->assertNotEmpty($permissionIds);

        DB::table('role_permissions')->where('role_id', $role->id)->delete();
        foreach ($permissionIds as $permissionId) {
            DB::table('role_permissions')->insert([
                'role_id' => $role->id,
                'permission_id' => (int) $permissionId,
            ]);
        }

        return User::query()->firstOrCreate(
            ['username' => $username],
            [
                'organization_id' => $this->user->organization_id,
                'branch_id' => $this->user->branch_id,
                'role_id' => $role->id,
                'email' => null,
                'password' => $this->user->password,
                'full_name' => $username,
                'is_admin' => false,
                'is_active' => true,
            ],
        );
    }
}
