<?php

namespace Tests\Feature;

use App\Models\PlatformSubscription;
use App\Models\Sale;
use App\Models\User;
use App\Services\Sales\MobileCheckoutSettings;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class MobileSalesApiTest extends TestCase
{
    use RefreshesErpDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $admin = User::where('username', 'admin')->first();
        if ($admin?->organization_id) {
            PlatformSubscription::query()->firstOrCreate(
                ['organization_id' => $admin->organization_id],
                [
                    'status' => 'active',
                    'current_period_start' => now()->subMonth()->toDateString(),
                    'current_period_end' => now()->addYear()->toDateString(),
                    'renewal_price' => 0,
                    'amount' => 0,
                    'currency' => 'KES',
                ],
            );
        }
    }

    public function test_mobile_session_can_create_cart_and_add_line(): void
    {
        $user = $this->makeMobileUser();
        $product = \App\Models\Product::firstOrFail();
        $token = $this->loginMobile($user);

        $cart = $this->withToken($token)
            ->postJson('/api/v1/sales/carts', [
                'channel' => 'mobile',
                'branch_id' => $user->branch_id,
            ])
            ->assertCreated()
            ->json();

        $addLine = $this->withToken($token)
            ->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
                'product_code' => $product->product_code,
                'quantity' => 1,
                'unit_price' => 100,
                'on_wholesale_retail' => 0,
            ])
            ->assertCreated()
            ->json();

        $this->assertSame((int) $cart['id'], (int) ($addLine['id'] ?? 0));
        $this->assertNotEmpty($addLine['update_code'] ?? null);
        $this->assertArrayNotHasKey('lines', $addLine);
        $this->assertArrayNotHasKey('next_order_num', $addLine);

        $this->withToken($token)
            ->getJson("/api/v1/sales/carts/{$cart['id']}")
            ->assertOk()
            ->assertJsonPath('channel', 'mobile')
            ->assertJsonCount(1, 'lines')
            ->assertJsonMissingPath('next_order_num');
    }

    public function test_mobile_session_can_access_dashboard_orders_and_catalogue_helpers(): void
    {
        $user = $this->makeMobileUser();

        $token = $this->loginMobile($user);

        $this->withToken($token)
            ->getJson('/api/v1/mobile/dashboard')
            ->assertOk()
            ->assertJsonStructure([
                'summary' => ['NoofOrders', 'vatTotals', 'orderTotals', 'noofPaidOrders', 'noofCustomers'],
                'recent_orders',
                'weekly_sales',
                'monthly_sales',
            ]);

        $this->withToken($token)
            ->getJson('/api/v1/mobile/orders')
            ->assertOk()
            ->assertJsonStructure(['data', 'meta']);

        $this->withToken($token)
            ->getJson('/api/v1/branches')
            ->assertOk();

        $this->withToken($token)
            ->getJson('/api/v1/uoms?per_page=10')
            ->assertOk();

        $this->withToken($token)
            ->getJson('/api/v1/vats?per_page=10')
            ->assertOk();

        $this->withToken($token)
            ->getJson('/api/v1/sales/customers/lookup?q=demo&per_page=10')
            ->assertOk()
            ->assertJsonStructure(['data']);
    }

    public function test_mobile_orders_global_search_includes_customer_orders_outside_today(): void
    {
        $user = $this->makeMobileUser(['username' => 'mobile_global_search_'.uniqid()]);
        $sale = Sale::query()->where('channel', 'mobile')->firstOrFail();
        $customerName = 'Global Mobile History '.uniqid();
        $oldDate = now()->subDays(180);
        $sale->forceFill([
            'cashier_id' => $user->id,
            'branch_id' => $user->branch_id,
            'route_id' => $user->assigned_route_id,
            'customer_name_override' => $customerName,
            'status' => 'completed',
            'payment_status' => 'paid',
            'archived' => 0,
        ])->save();
        DB::table('sales')->where('id', $sale->id)->update([
            'created_at' => $oldDate,
            'completed_at' => $oldDate,
        ]);

        $token = $this->loginMobile($user);
        $query = http_build_query(['q' => $customerName, 'per_page' => 50]);

        $this->withToken($token)
            ->getJson("/api/v1/mobile/orders?{$query}")
            ->assertOk()
            ->assertJsonMissing(['id' => $sale->id]);

        $this->withToken($token)
            ->getJson("/api/v1/mobile/orders?{$query}&global_search=1")
            ->assertOk()
            ->assertJsonFragment(['id' => $sale->id]);
    }

    public function test_mobile_order_list_counts_filtered_sales_once_for_pagination_and_summary(): void
    {
        $user = $this->makeMobileUser(['username' => 'mobile_speed_'.uniqid()]);
        $token = $this->loginMobile($user);
        $salesCountQueries = 0;

        DB::listen(function (QueryExecuted $query) use (&$salesCountQueries): void {
            $sql = strtolower($query->sql);
            if (str_contains($sql, 'count(*)') && str_contains($sql, 'sales')) {
                $salesCountQueries++;
            }
        });

        $response = $this->withToken($token)
            ->getJson('/api/v1/mobile/orders?from_date=2020-01-01&to_date=2020-01-01')
            ->assertOk()
            ->assertJsonStructure(['data', 'meta' => ['total', 'summary' => ['order_count']]]);

        $this->assertSame(
            (int) $response->json('meta.total'),
            (int) $response->json('meta.summary.order_count'),
        );
        $this->assertSame(1, $salesCountQueries);
    }

    public function test_mobile_order_list_skips_exact_count_and_summary_on_later_pages(): void
    {
        $user = $this->makeMobileUser(['username' => 'mobile_page_'.uniqid()]);
        $token = $this->loginMobile($user);
        $salesCountQueries = 0;

        DB::listen(function (QueryExecuted $query) use (&$salesCountQueries): void {
            $sql = strtolower($query->sql);
            if (str_contains($sql, 'count(*)') && str_contains($sql, 'sales')) {
                $salesCountQueries++;
            }
        });

        $this->withToken($token)
            ->getJson('/api/v1/mobile/orders?from_date=2020-01-01&to_date=2020-01-01&per_page=1&page=2')
            ->assertOk()
            ->assertJsonPath('meta.current_page', 2);

        $this->assertSame(0, $salesCountQueries);
    }

    public function test_all_status_order_list_uses_selected_branch_without_today_limit(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $user = $this->makeMobileUser([
            'username' => 'mobile_branch_list_'.uniqid(),
            'access_scope' => 'org',
            'assigned_route_id' => null,
            'branch_id' => $admin->branch_id,
        ]);
        $otherBranch = \App\Models\Branch::create([
            'organization_id' => $admin->organization_id,
            'branch_name' => 'Order List Branch '.uniqid(),
            'branch_code' => 'OL'.substr(uniqid(), -4),
            'is_active' => true,
        ]);
        $template = Sale::query()->where('channel', 'mobile')->firstOrFail();
        $oldDate = now()->subDays(10);
        $targetOrderNo = random_int(800000, 899999);

        foreach ([
            [$admin->branch_id, $targetOrderNo],
            [$otherBranch->id, $targetOrderNo + 1],
        ] as [$branchId, $orderNo]) {
            Sale::create([
                'order_num' => $orderNo,
                'branch_id' => $branchId,
                'organization_id' => $admin->organization_id,
                'channel' => 'mobile',
                'cashier_id' => $user->id,
                'customer_num' => $template->customer_num,
                'status' => 'paid',
                'total_vat' => 10,
                'order_total' => 100,
                'payment_status' => 'paid',
                'amount_paid' => 100,
                'created_at' => $oldDate,
                'updated_at' => $oldDate,
            ]);
        }

        $token = $this->loginMobile($user);
        $this->withToken($token)
            ->getJson("/api/v1/mobile/orders?status=all&all_channels=1&branch_id={$admin->branch_id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.order_no', $targetOrderNo);
    }

    public function test_mobile_dashboard_scopes_orders_to_signed_in_rep(): void
    {
        $rep = $this->makeMobileUser(['username' => 'mobile_rep_'.uniqid()]);
        $otherRep = $this->makeMobileUser(['username' => 'mobile_other_'.uniqid()]);

        $template = Sale::query()
            ->where('channel', 'mobile')
            ->firstOrFail();

        Sale::create([
            'order_num' => 91001,
            'branch_id' => $template->branch_id,
            'organization_id' => $template->organization_id,
            'channel' => 'mobile',
            'cashier_id' => $rep->id,
            'customer_num' => $template->customer_num,
            'route_id' => $template->route_id,
            'status' => 'paid',
            'total_vat' => 100,
            'order_total' => 1000,
            'payment_status' => 'paid',
            'amount_paid' => 1000,
        ]);

        Sale::create([
            'order_num' => 91002,
            'branch_id' => $template->branch_id,
            'organization_id' => $template->organization_id,
            'channel' => 'mobile',
            'cashier_id' => $otherRep->id,
            'customer_num' => $template->customer_num,
            'route_id' => $template->route_id,
            'status' => 'paid',
            'total_vat' => 50,
            'order_total' => 500,
            'payment_status' => 'paid',
            'amount_paid' => 500,
        ]);

        $token = $this->loginMobile($rep);

        $this->withToken($token)
            ->getJson('/api/v1/mobile/dashboard')
            ->assertOk()
            ->assertJsonPath('summary.NoofOrders', 1)
            ->assertJsonPath('summary.orderTotals', 1000);

        $this->withToken($token)
            ->getJson('/api/v1/mobile/orders')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.order_no', 91001);
    }

    public function test_mobile_orders_ignore_all_channels_query(): void
    {
        $rep = $this->makeMobileUser(['username' => 'mobile_channels_'.uniqid()]);
        $template = Sale::query()->where('channel', 'mobile')->firstOrFail();

        Sale::create([
            'order_num' => 92001,
            'branch_id' => $template->branch_id,
            'organization_id' => $template->organization_id,
            'channel' => 'mobile',
            'cashier_id' => $rep->id,
            'customer_num' => $template->customer_num,
            'route_id' => $template->route_id,
            'status' => 'paid',
            'total_vat' => 10,
            'order_total' => 100,
            'payment_status' => 'paid',
            'amount_paid' => 100,
        ]);

        Sale::create([
            'order_num' => 92002,
            'branch_id' => $template->branch_id,
            'organization_id' => $template->organization_id,
            'channel' => 'pos',
            'cashier_id' => $rep->id,
            'customer_num' => $template->customer_num,
            'route_id' => $template->route_id,
            'status' => 'paid',
            'total_vat' => 20,
            'order_total' => 200,
            'payment_status' => 'paid',
            'amount_paid' => 200,
        ]);

        $token = $this->loginMobile($rep);

        $this->withToken($token)
            ->getJson('/api/v1/mobile/orders')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.order_no', 92001);

        $this->withToken($token)
            ->getJson('/api/v1/mobile/orders?all_channels=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.order_no', 92001);
    }

    public function test_orders_filter_by_payment_status_prioritize_unpaid_and_scope_cashiers(): void
    {
        $rep = $this->makeMobileUser(['username' => 'mobile_payment_scope_'.uniqid()]);
        $otherRep = $this->makeMobileUser([
            'username' => 'mobile_payment_other_'.uniqid(),
            'assigned_route_id' => $rep->assigned_route_id,
        ]);
        $template = Sale::query()->where('channel', 'mobile')->firstOrFail();
        $unpaidOrderNo = random_int(800000, 899999);
        $paidOrderNo = $unpaidOrderNo + 1;
        $otherCashierOrderNo = $unpaidOrderNo + 2;

        foreach ([
            [
                'order_num' => $unpaidOrderNo,
                'cashier_id' => $rep->id,
                'status' => 'unpaid',
                'payment_status' => 'unpaid',
                'amount_paid' => 0,
            ],
            [
                'order_num' => $paidOrderNo,
                'cashier_id' => $rep->id,
                'status' => 'processed',
                'payment_status' => 'paid',
                'amount_paid' => 100,
            ],
            [
                'order_num' => $otherCashierOrderNo,
                'cashier_id' => $otherRep->id,
                'status' => 'processed',
                'payment_status' => 'paid',
                'amount_paid' => 100,
            ],
        ] as $order) {
            Sale::create(array_merge([
                'branch_id' => $rep->branch_id,
                'organization_id' => $template->organization_id,
                'channel' => 'mobile',
                'customer_num' => $template->customer_num,
                'route_id' => $rep->assigned_route_id,
                'total_vat' => 0,
                'order_total' => 100,
                'created_at' => now(),
                'updated_at' => now(),
            ], $order));
        }

        $today = now()->toDateString();
        $repToken = $this->loginMobile($rep);
        $repRows = $this->withToken($repToken)
            ->getJson("/api/v1/mobile/orders?status=all&all_channels=1&all_cashiers=1&unpaid_first=1&from_date={$today}&to_date={$today}&per_page=50")
            ->assertOk()
            ->json('data');

        $repOrderNumbers = collect($repRows)->pluck('order_no')->map(fn ($id) => (int) $id);
        $this->assertSame($unpaidOrderNo, (int) $repOrderNumbers->first());
        $this->assertFalse($repOrderNumbers->contains($otherCashierOrderNo));

        $this->withToken($repToken)
            ->getJson("/api/v1/mobile/orders?payment_status=unpaid&from_date={$today}&to_date={$today}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.order_no', $unpaidOrderNo);

        $admin = User::where('username', 'admin')->firstOrFail();
        app(\App\Services\Auth\UserMobileOrderScopeService::class)
            ->syncAssignedRoutes($admin, []);
        Sanctum::actingAs($admin);
        $adminRows = $this->getJson("/api/v1/mobile/orders?status=all&all_channels=1&all_cashiers=1&from_date={$today}&to_date={$today}&per_page=50")
            ->assertOk()
            ->json('data');

        $adminOrderNumbers = collect($adminRows)->pluck('order_no')->map(fn ($id) => (int) $id);
        $this->assertTrue(
            $adminOrderNumbers->contains($otherCashierOrderNo),
            'Admin order list did not include other cashier order: '.json_encode($adminOrderNumbers->all()),
        );
    }

    public function test_scoped_mobile_user_cannot_include_other_channels(): void
    {
        $rep = $this->makeMobileUser([
            'username' => 'mobile_route_scope_'.uniqid(),
            'mobile_order_scope' => 'route_only',
        ]);
        $template = Sale::query()->where('channel', 'mobile')->firstOrFail();

        Sale::create([
            'order_num' => 92501,
            'branch_id' => $template->branch_id,
            'organization_id' => $template->organization_id,
            'channel' => 'mobile',
            'cashier_id' => $rep->id,
            'customer_num' => $template->customer_num,
            'route_id' => $template->route_id ?? 1,
            'status' => 'paid',
            'total_vat' => 10,
            'order_total' => 100,
            'payment_status' => 'paid',
            'amount_paid' => 100,
        ]);

        Sale::create([
            'order_num' => 92502,
            'branch_id' => $template->branch_id,
            'organization_id' => $template->organization_id,
            'channel' => 'pos',
            'cashier_id' => $rep->id,
            'customer_num' => $template->customer_num,
            'route_id' => $template->route_id,
            'status' => 'paid',
            'total_vat' => 20,
            'order_total' => 200,
            'payment_status' => 'paid',
            'amount_paid' => 200,
        ]);

        $token = $this->loginMobile($rep);

        $this->withToken($token)
            ->getJson('/api/v1/mobile/orders?all_channels=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.order_no', 92501);

        $this->withToken($token)
            ->getJson('/api/v1/mobile/dashboard?all_channels=1')
            ->assertOk()
            ->assertJsonPath('mobile_context.can_use_all_channels', false)
            ->assertJsonPath('mobile_context.mobile_order_scope', 'route_only');
    }

    public function test_mobile_dashboard_admin_only_sees_own_orders(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $otherRep = $this->makeMobileUser(['username' => 'mobile_admin_scope_'.uniqid()]);
        $template = Sale::query()->where('channel', 'mobile')->firstOrFail();

        Sale::create([
            'order_num' => 93001,
            'branch_id' => $template->branch_id,
            'organization_id' => $template->organization_id,
            'channel' => 'mobile',
            'cashier_id' => $otherRep->id,
            'customer_num' => $template->customer_num,
            'route_id' => $template->route_id,
            'status' => 'paid',
            'total_vat' => 10,
            'order_total' => 100,
            'payment_status' => 'paid',
            'amount_paid' => 100,
        ]);

        $token = $this->postJson('/api/v1/auth/login', [
            'company_code' => 'DEMO',
            'username' => $admin->username,
            'password' => 'password',
            'client_id' => 'MOBILE_ADMIN_'.uniqid(),
            'login_channel' => 'mobile',
        ])->assertOk()->json('token');

        $this->withToken($token)
            ->getJson('/api/v1/mobile/orders')
            ->assertOk()
            ->assertJsonMissing(['order_no' => 93001]);
    }

    public function test_mobile_order_detail_returns_line_items(): void
    {
        $rep = $this->makeMobileUser();
        $sale = Sale::query()
            ->where('channel', 'mobile')
            ->firstOrFail();

        $sale->update([
            'cashier_id' => $rep->id,
            'status' => 'paid',
        ]);

        $token = $this->loginMobile($rep);

        $this->withToken($token)
            ->getJson("/api/v1/mobile/orders/{$sale->id}")
            ->assertOk()
            ->assertJsonStructure([
                'order_no',
                'customer_name',
                'orderTotals',
                'status_name',
                'can_edit',
                'items' => [['product_code', 'product_name', 'qty', 'unit_price', 'amount']],
            ])
            ->assertJsonPath('can_edit', true);
    }

    public function test_mobile_order_responses_include_branch_receipt_details(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $branch = \App\Models\Branch::create([
            'organization_id' => $admin->organization_id,
            'branch_name' => 'Receipt Branch '.uniqid(),
            'branch_code' => 'RB'.substr(uniqid(), -4),
            'branch_address' => '45 Branch Road',
            'branch_phone' => '+254700123456',
            'branch_email' => 'branch@example.test',
            'is_active' => true,
        ]);
        $user = $this->makeMobileUser([
            'username' => 'mobile_receipt_branch_'.uniqid(),
            'access_scope' => 'org',
            'assigned_route_id' => null,
            'branch_id' => $branch->id,
        ]);
        $template = Sale::query()->where('channel', 'mobile')->firstOrFail();
        $sale = Sale::create([
            'order_num' => random_int(800000, 899999),
            'branch_id' => $branch->id,
            'organization_id' => $admin->organization_id,
            'channel' => 'mobile',
            'cashier_id' => $user->id,
            'customer_num' => $template->customer_num,
            'status' => 'paid',
            'total_vat' => 0,
            'order_total' => 100,
            'payment_status' => 'paid',
            'amount_paid' => 100,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $token = $this->loginMobile($user);

        $this->withToken($token)
            ->getJson('/api/v1/mobile/orders?status=all&per_page=200')
            ->assertOk()
            ->assertJsonFragment(['branch_name' => $branch->branch_name]);

        $this->withToken($token)
            ->getJson("/api/v1/mobile/orders/{$sale->id}")
            ->assertOk()
            ->assertJsonPath('branch.branch_name', $branch->branch_name)
            ->assertJsonPath('branch.branch_address', '45 Branch Road')
            ->assertJsonPath('branch.branch_phone', '+254700123456')
            ->assertJsonPath('branch.branch_email', 'branch@example.test');
    }

    public function test_mobile_order_receipt_only_shows_its_sale_lines_and_uses_its_product_snapshot(): void
    {
        $rep = $this->makeMobileUser();
        $sale = Sale::query()
            ->where('channel', 'mobile')
            ->whereHas('items')
            ->firstOrFail();
        $sale->forceFill([
            'cashier_id' => $rep->id,
            'status' => 'paid',
        ])->save();
        DB::table('sales')->where('id', $sale->id)->update([
            'created_at' => now()->subDay(),
        ]);
        $sale->refresh();
        $targetItem = $sale->items()->firstOrFail();
        $targetItem->forceFill(['product_name' => 'Historical sold product name'])->save();

        $product = \App\Models\Product::withTrashed()
            ->where('organization_id', $sale->organization_id)
            ->where('product_code', $targetItem->product_code)
            ->firstOrFail();
        $product->forceFill(['sell_by_amount' => true])->save();

        $orgB = \App\Models\Organization::create([
            'company_code' => 'RCPT'.substr(uniqid(), -5),
            'org_name' => 'Receipt Isolation Tenant',
            'org_email' => 'receipt-isolation-'.uniqid().'@example.com',
            'primary_tel' => '0700000123',
            'org_address' => 'Nairobi',
            'deployment_profile' => 'wholesale_retail',
        ]);
        DB::table('products')->insert([
            'product_code' => $targetItem->product_code,
            'product_name' => 'Other organization product',
            'subcategory_id' => $product->subcategory_id,
            'unit_id' => $product->unit_id,
            'vat_id' => $product->vat_id,
            'organization_id' => $orgB->id,
            'sell_by_amount' => false,
            'sell_on_retail' => false,
        ]);

        $siblingSaleId = DB::table('sales')->insertGetId([
            'order_num' => random_int(800000, 899999),
            'branch_id' => $sale->branch_id,
            'organization_id' => $sale->organization_id,
            'channel' => 'mobile',
            'cashier_id' => $rep->id,
            'customer_num' => $sale->customer_num,
            'route_id' => $sale->route_id,
            'status' => 'paid',
            'payment_status' => 'paid',
            'total_vat' => 0,
            'order_total' => $sale->order_total,
            'amount_paid' => $sale->amount_paid,
            'created_at' => now(),
        ]);
        $siblingItem = $targetItem->replicate();
        $siblingItem->sale_id = $siblingSaleId;
        $siblingItem->save();
        app(\App\Services\Cache\CompletedSalesCacheService::class)->putSaleDetail(
            (int) $sale->organization_id,
            (int) $sale->id,
            'mobile',
            [
                'items' => [[
                    'sale_item_id' => (int) $siblingItem->id,
                    'product_code' => $siblingItem->product_code,
                    'product_name' => 'Cached line from a different sale',
                ]],
            ],
        );

        $token = $this->loginMobile($rep);
        $detail = $this->withToken($token)
            ->getJson("/api/v1/mobile/orders/{$sale->id}")
            ->assertOk();
        $receiptLines = collect($detail->json('items'));

        $this->assertEqualsCanonicalizing(
            $sale->items()->pluck('id')->map(fn ($id) => (int) $id)->all(),
            $receiptLines->pluck('sale_item_id')->map(fn ($id) => (int) $id)->all(),
        );
        $targetLine = $receiptLines->firstWhere('sale_item_id', (int) $targetItem->id);
        $this->assertNotNull($targetLine);
        $this->assertSame('Historical sold product name', $targetLine['product_name']);
        $this->assertTrue($targetLine['sell_by_amount']);
    }

    public function test_mobile_order_detail_formats_sell_by_amount_lines_for_receipts(): void
    {
        $rep = $this->makeMobileUser();
        $sale = Sale::query()
            ->where('channel', 'mobile')
            ->firstOrFail();
        $sale->update([
            'cashier_id' => $rep->id,
            'status' => 'paid',
            'created_at' => now(),
        ]);
        $saleItem = $sale->items()->firstOrFail();
        $product = \App\Models\Product::query()
            ->where('product_code', $saleItem->product_code)
            ->firstOrFail();
        $product->forceFill([
            'sell_on_retail' => true,
            'sell_by_amount' => true,
            'sell_by_amount_quantity' => 300,
            'sell_by_amount_price' => 100,
        ])->save();
        $saleItem->forceFill([
            'quantity' => 300,
            'selling_price' => 0,
            'display_unit_price' => 0,
            'amount' => 120,
            'on_wholesale_retail' => 1,
        ])->save();

        $token = $this->loginMobile($rep);

        $this->withToken($token)
            ->getJson("/api/v1/mobile/orders/{$sale->id}")
            ->assertOk()
            ->assertJsonPath('items.0.sell_by_amount', true)
            ->assertJsonPath('items.0.unit_price', 0.4)
            ->assertJsonPath('items.0.amount', 120)
            ->assertJsonPath('items.0.qtyDisp', '300 ml');
    }

    public function test_mobile_checkout_without_payment_uses_save_status(): void
    {
        $user = $this->makeMobileUser();
        $product = \App\Models\Product::firstOrFail();
        $customer = \App\Models\Customer::firstOrFail();
        $token = $this->loginMobile($user);

        $cart = $this->withToken($token)
            ->postJson('/api/v1/sales/carts', [
                'channel' => 'mobile',
                'branch_id' => $user->branch_id,
            ])
            ->assertCreated()
            ->json();

        $this->withToken($token)
            ->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
                'product_code' => $product->product_code,
                'quantity' => 1,
                'unit_price' => 100,
                'on_wholesale_retail' => 0,
            ])
            ->assertCreated();

        $sale = $this->withToken($token)
            ->postJson("/api/v1/sales/carts/{$cart['id']}/checkout", [
                'customer_num' => $customer->customer_num,
                'payment_method_code' => 'CASH',
            ])
            ->assertCreated()
            ->json();

        $this->assertEquals('unpaid', $sale['status'] ?? null);
        $this->assertEquals('unpaid', $sale['payment_status'] ?? null);
        $this->assertEquals(0, (float) ($sale['amount_paid'] ?? -1));
    }

    public function test_as_mobile_new_order_pending_mode_skips_debtor_until_processed(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $organization = $admin->organization()->firstOrFail();
        $settings = $organization->module_settings ?? [];
        $settings['sales'] = array_merge($settings['sales'] ?? [], [
            'as_mobile_new_order_pending' => false,
        ]);
        $organization->update(['module_settings' => $settings]);

        $customer = \App\Models\Customer::query()
            ->where('organization_id', $organization->id)
            ->whereNull('deleted_at')
            ->firstOrFail();
        $product = \App\Models\Product::firstOrFail();
        $issued = $admin->createToken('AS_PENDING_ORDER_TEST', ['*']);
        $issued->accessToken->forceFill([
            'organization_id' => $organization->id,
            'login_channel' => 'centrix_as_mobile',
        ])->save();

        $makeCart = function () use ($admin, $product, $issued): array {
            $cart = $this->withToken($issued->plainTextToken)
                ->postJson('/api/v1/sales/carts', [
                    'channel' => 'pos',
                    'order_source' => 'mobile',
                    'branch_id' => $admin->branch_id,
                ])
                ->assertCreated()
                ->json();

            $this->withToken($issued->plainTextToken)
                ->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
                    'product_code' => $product->product_code,
                    'quantity' => 1,
                    'unit_price' => 3000,
                    'on_wholesale_retail' => 0,
                ])
                ->assertCreated();

            return $cart;
        };

        $defaultModeCart = $makeCart();
        $defaultModeSale = $this->withToken($issued->plainTextToken)
            ->postJson("/api/v1/sales/carts/{$defaultModeCart['id']}/checkout", [
                'customer_num' => $customer->customer_num,
                'sales_workspace' => 'centrix_as_mobile',
                'is_credit_sale' => true,
                'payment_method_code' => 'CREDIT',
                'save_as_pending_order' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('status', 'unpaid')
            ->json();

        $this->assertDatabaseHas('sales', [
            'id' => $defaultModeSale['id'],
            'is_credit_sale' => 1,
            'amount_paid' => 0,
        ]);
        $this->assertDatabaseHas('customer_invoices', ['sale_id' => $defaultModeSale['id']]);
        $statementUrl = "/api/v1/reports/customers/{$customer->customer_num}/statement";
        $statementDates = [
            'from_date' => now()->toDateString(),
            'to_date' => now()->toDateString(),
        ];
        $statementBeforePending = $this->getJson($statementUrl.'?'.http_build_query($statementDates))
            ->assertOk()
            ->json();
        $summaryBeforePending = $statementBeforePending['summary'];

        $settings = $organization->module_settings ?? [];
        $settings['sales'] = array_merge($settings['sales'] ?? [], [
            'as_mobile_new_order_pending' => true,
        ]);
        $organization->update(['module_settings' => $settings]);

        $pendingCart = $makeCart();
        $pendingSale = $this->withToken($issued->plainTextToken)
            ->postJson("/api/v1/sales/carts/{$pendingCart['id']}/checkout", [
                'customer_num' => $customer->customer_num,
                'sales_workspace' => 'centrix_as_mobile',
                'is_credit_sale' => true,
                'payment_method_code' => 'CREDIT',
                'save_as_pending_order' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('payment_status', 'unpaid')
            ->assertJsonPath('amount_paid', '0.00')
            ->json();

        $this->assertDatabaseHas('sales', [
            'id' => $pendingSale['id'],
            'is_credit_sale' => 0,
            'amount_paid' => 0,
        ]);
        $this->assertDatabaseMissing('customer_invoices', ['sale_id' => $pendingSale['id']]);
        $statementWhilePending = $this->getJson($statementUrl.'?'.http_build_query($statementDates))
            ->assertOk()
            ->json();
        $this->assertNotContains(
            (int) $pendingSale['id'],
            collect($statementWhilePending['invoices'])->pluck('sale_id')->map(fn ($id) => (int) $id)->all(),
        );
        $this->assertSame(
            (float) $summaryBeforePending['total_invoiced'],
            (float) $statementWhilePending['summary']['total_invoiced'],
        );
        $this->assertSame(
            (float) $summaryBeforePending['outstanding_balance'],
            (float) $statementWhilePending['summary']['outstanding_balance'],
        );
        $this->assertTrue((bool) data_get(
            \App\Models\Sale::query()->findOrFail($pendingSale['id'])->fulfillment_meta,
            'as_mobile_pending_order',
        ));

        $restored = $this->withToken($issued->plainTextToken)
            ->postJson("/api/v1/sales/orders/{$pendingSale['id']}/restore-to-cart")
            ->assertOk()
            ->json();
        $restoredCart = $restored['cart'] ?? $restored;
        $restoredCartId = (int) ($restoredCart['id'] ?? 0);
        $this->assertGreaterThan(0, $restoredCartId);

        $processedSale = $this->withToken($issued->plainTextToken)
            ->postJson("/api/v1/sales/carts/{$restoredCartId}/checkout", [
                'customer_num' => $customer->customer_num,
                'sales_workspace' => 'centrix_as_mobile',
                'status' => 'completed',
                'complete_existing_order' => true,
                'payment_method_code' => 'CASH',
                'payment_splits' => [
                    ['method_code' => 'CASH', 'amount' => (float) $pendingSale['order_total']],
                ],
                'pay_now' => (float) $pendingSale['order_total'],
                'amount_tendered' => (float) $pendingSale['order_total'],
                'till_amount_due' => (float) $pendingSale['order_total'],
            ])
            ->assertCreated()
            ->assertJsonPath('status', 'completed')
            ->assertJsonPath('payment_status', 'paid')
            ->json();
        $this->assertDatabaseHas('customer_invoices', ['sale_id' => $processedSale['id']]);
        $statementAfterPayment = $this->getJson($statementUrl.'?'.http_build_query($statementDates))
            ->assertOk()
            ->json();
        $processedInvoice = collect($statementAfterPayment['invoices'])
            ->firstWhere('sale_id', $processedSale['id']);
        $this->assertNotNull($processedInvoice);
        $this->assertEqualsWithDelta(
            (float) $processedSale['order_total'],
            (float) $processedInvoice['statement_debit'],
            0.01,
        );
        $this->assertEqualsWithDelta(
            (float) $summaryBeforePending['total_invoiced'] + (float) $processedSale['order_total'],
            (float) $statementAfterPayment['summary']['total_invoiced'],
            0.01,
        );
        $this->assertEqualsWithDelta(
            (float) $summaryBeforePending['total_paid'] + (float) $processedSale['order_total'],
            (float) $statementAfterPayment['summary']['total_paid'],
            0.01,
        );
        $this->assertEqualsWithDelta(
            (float) $summaryBeforePending['outstanding_balance'],
            (float) $statementAfterPayment['summary']['outstanding_balance'],
            0.01,
        );

        $invoiceCart = $makeCart();
        $pendingInvoiceOrder = $this->withToken($issued->plainTextToken)
            ->postJson("/api/v1/sales/carts/{$invoiceCart['id']}/checkout", [
                'customer_num' => $customer->customer_num,
                'sales_workspace' => 'centrix_as_mobile',
                'is_credit_sale' => true,
                'payment_method_code' => 'CREDIT',
                'save_as_pending_order' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('status', 'pending')
            ->json();
        $invoiceRestore = $this->withToken($issued->plainTextToken)
            ->postJson("/api/v1/sales/orders/{$pendingInvoiceOrder['id']}/restore-to-cart")
            ->assertOk()
            ->json();
        $invoiceRestoreCart = $invoiceRestore['cart'] ?? $invoiceRestore;
        $invoiceCartId = (int) ($invoiceRestoreCart['id'] ?? 0);

        $invoiceSale = $this->withToken($issued->plainTextToken)
            ->postJson("/api/v1/sales/carts/{$invoiceCartId}/checkout", [
                'customer_num' => $customer->customer_num,
                'sales_workspace' => 'centrix_as_mobile',
                'status' => 'unpaid',
                'is_credit_sale' => true,
                'payment_method_code' => 'CREDIT',
            ])
            ->assertCreated()
            ->assertJsonPath('status', 'unpaid')
            ->assertJsonPath('payment_status', 'unpaid')
            ->json();
        $this->assertDatabaseHas('customer_invoices', ['sale_id' => $invoiceSale['id']]);

        $statementAfterInvoice = $this->getJson($statementUrl.'?'.http_build_query($statementDates))
            ->assertOk()
            ->json();
        $unpaidInvoice = collect($statementAfterInvoice['invoices'])
            ->firstWhere('sale_id', $invoiceSale['id']);
        $this->assertNotNull($unpaidInvoice);
        $this->assertEqualsWithDelta(
            (float) $invoiceSale['order_total'],
            (float) $unpaidInvoice['statement_debit'],
            0.01,
        );
        $summaryAfterInvoice = $statementAfterInvoice['summary'];
        $this->assertEqualsWithDelta(
            (float) $summaryAfterInvoice['opening_balance']
                + (float) $summaryAfterInvoice['total_invoiced']
                - (float) $summaryAfterInvoice['total_credits']
                - (float) $summaryAfterInvoice['total_paid'],
            (float) $summaryAfterInvoice['period_balance'],
            0.01,
        );
        $this->assertEqualsWithDelta(
            (float) $summaryBeforePending['outstanding_balance'] + (float) $invoiceSale['order_total'],
            (float) $summaryAfterInvoice['outstanding_balance'],
            0.01,
        );
    }

    public function test_mobile_checkout_payment_mode_requires_payment(): void
    {
        $user = $this->makeMobileUser();
        $this->setMobileCheckoutMode($user, 'payment');
        $product = \App\Models\Product::firstOrFail();
        $customer = \App\Models\Customer::firstOrFail();
        $token = $this->loginMobile($user);

        $cart = $this->withToken($token)
            ->postJson('/api/v1/sales/carts', [
                'channel' => 'mobile',
                'branch_id' => $user->branch_id,
            ])
            ->assertCreated()
            ->json();

        $this->withToken($token)
            ->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
                'product_code' => $product->product_code,
                'quantity' => 1,
                'unit_price' => 100,
                'on_wholesale_retail' => 0,
            ])
            ->assertCreated();

        $this->withToken($token)
            ->postJson("/api/v1/sales/carts/{$cart['id']}/checkout", [
                'customer_num' => $customer->customer_num,
                'payment_method_code' => 'CASH',
            ])
            ->assertUnprocessable()
            ->assertJsonFragment([
                'message' => 'Enter payment details to complete this order.',
            ]);
    }

    public function test_mobile_checkout_ask_mode_honours_save_only_flag(): void
    {
        $user = $this->makeMobileUser();
        $this->setMobileCheckoutMode($user, 'ask');
        $product = \App\Models\Product::firstOrFail();
        $customer = \App\Models\Customer::firstOrFail();
        $token = $this->loginMobile($user);

        $cart = $this->withToken($token)
            ->postJson('/api/v1/sales/carts', [
                'channel' => 'mobile',
                'branch_id' => $user->branch_id,
            ])
            ->assertCreated()
            ->json();

        $this->withToken($token)
            ->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
                'product_code' => $product->product_code,
                'quantity' => 1,
                'unit_price' => 100,
                'on_wholesale_retail' => 0,
            ])
            ->assertCreated();

        $sale = $this->withToken($token)
            ->postJson("/api/v1/sales/carts/{$cart['id']}/checkout", [
                'customer_num' => $customer->customer_num,
                'save_only' => true,
            ])
            ->assertCreated()
            ->json();

        $this->assertEquals('unpaid', $sale['status'] ?? null);
        $this->assertEquals(0, (float) ($sale['amount_paid'] ?? -1));
    }

    public function test_mobile_save_only_ignores_stale_cart_mpesa_and_stays_unpaid(): void
    {
        $user = $this->makeMobileUser();
        $this->setMobileCheckoutMode($user, 'save_only');
        $product = \App\Models\Product::firstOrFail();
        $customer = \App\Models\Customer::firstOrFail();
        $token = $this->loginMobile($user);

        $cart = $this->withToken($token)
            ->postJson('/api/v1/sales/carts', [
                'channel' => 'mobile',
                'branch_id' => $user->branch_id,
            ])
            ->assertCreated()
            ->json();

        $this->withToken($token)
            ->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
                'product_code' => $product->product_code,
                'quantity' => 1,
                'unit_price' => 100,
                'on_wholesale_retail' => 0,
            ])
            ->assertCreated();

        // Stale STK tender left on the TemporaryCart must not make Save → Partially paid.
        \App\Models\TemporaryCart::query()->whereKey($cart['id'])->update([
            'mpesa_payment_amount' => 40,
            'mpesa_transaction_code' => 'STALE123',
        ]);

        $sale = $this->withToken($token)
            ->postJson("/api/v1/sales/carts/{$cart['id']}/checkout", [
                'customer_num' => $customer->customer_num,
                'save_only' => true,
                // Even if the client wrongly sends a partial pay_now under save_only mode,
                // MobileCheckoutSettings zeros it and Save must stay unpaid.
                'pay_now' => 40,
                'payment_method_code' => 'CASH',
            ])
            ->assertCreated()
            ->json();

        $this->assertEquals('unpaid', $sale['status'] ?? null);
        $this->assertEquals('unpaid', $sale['payment_status'] ?? null);
        $this->assertEquals(0, (float) ($sale['amount_paid'] ?? -1));
        $this->assertNull($sale['payment_method_code'] ?? 'sentinel');
    }

    public function test_mobile_booked_order_from_previous_day_exposes_can_edit(): void
    {
        $template = Sale::query()->where('channel', 'mobile')->firstOrFail();
        $user = $this->makeMobileUser(['assigned_route_id' => $template->route_id]);
        $product = \App\Models\Product::firstOrFail();
        $token = $this->loginMobile($user);

        $sale = Sale::create([
            'order_num' => 97001,
            'branch_id' => $template->branch_id,
            'organization_id' => $template->organization_id,
            'channel' => 'mobile',
            'cashier_id' => $user->id,
            'customer_num' => $template->customer_num,
            'route_id' => $template->route_id,
            'status' => 'booked',
            'total_vat' => 10,
            'order_total' => 100,
            'payment_status' => 'unpaid',
            'amount_paid' => 0,
            'created_at' => now()->subDay(),
        ]);

        \App\Models\SaleItem::create([
            'sale_id' => $sale->id,
            'product_code' => $product->product_code,
            'line_no' => 1,
            'item_code' => '1',
            'quantity' => 1,
            'uom' => $product->uom,
            'selling_price' => 100,
            'discount_given' => 0,
            'product_vat' => 10,
            'amount' => 100,
            'on_wholesale_retail' => 0,
        ]);

        $this->withToken($token)
            ->getJson("/api/v1/mobile/orders/{$sale->id}")
            ->assertOk()
            ->assertJsonPath('can_edit', true);

        $response = $this->withToken($token)
            ->postJson("/api/v1/sales/orders/{$sale->id}/restore-to-cart", [
                'replace' => true,
            ]);

        $this->assertNotSame(
            'Mobile orders from previous dates cannot be edited, cancelled, or returned.',
            $response->json('message'),
        );
    }

    public function test_mobile_paid_order_from_previous_day_cannot_be_restored_to_cart(): void
    {
        $template = Sale::query()->where('channel', 'mobile')->firstOrFail();
        $user = $this->makeMobileUser(['assigned_route_id' => $template->route_id]);
        $product = \App\Models\Product::firstOrFail();
        $token = $this->loginMobile($user);

        $sale = Sale::create([
            'order_num' => 97002,
            'branch_id' => $template->branch_id,
            'organization_id' => $template->organization_id,
            'channel' => 'mobile',
            'cashier_id' => $user->id,
            'customer_num' => $template->customer_num,
            'route_id' => $template->route_id,
            'status' => 'paid',
            'total_vat' => 10,
            'order_total' => 100,
            'payment_status' => 'paid',
            'amount_paid' => 100,
            'created_at' => now()->subDay(),
        ]);

        \App\Models\SaleItem::create([
            'sale_id' => $sale->id,
            'product_code' => $product->product_code,
            'line_no' => 1,
            'item_code' => '1',
            'quantity' => 1,
            'uom' => $product->uom,
            'selling_price' => 100,
            'discount_given' => 0,
            'product_vat' => 10,
            'amount' => 100,
            'on_wholesale_retail' => 0,
        ]);

        $this->withToken($token)
            ->getJson("/api/v1/mobile/orders/{$sale->id}")
            ->assertOk()
            ->assertJsonPath('can_edit', false);

        $this->withToken($token)
            ->postJson("/api/v1/sales/orders/{$sale->id}/restore-to-cart", [
                'replace' => true,
            ])
            ->assertStatus(422);
    }

    public function test_mobile_paid_order_cannot_be_restored_to_cart_for_editing(): void
    {
        $user = $this->makeMobileUser();
        $this->setMobileCheckoutMode($user, 'payment');
        $product = \App\Models\Product::firstOrFail();
        $customer = \App\Models\Customer::firstOrFail();
        $token = $this->loginMobile($user);

        $cart = $this->withToken($token)
            ->postJson('/api/v1/sales/carts', [
                'channel' => 'mobile',
                'branch_id' => $user->branch_id,
            ])
            ->assertCreated()
            ->json();

        $this->withToken($token)
            ->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
                'product_code' => $product->product_code,
                'quantity' => 1,
                'unit_price' => 100,
                'on_wholesale_retail' => 0,
            ])
            ->assertCreated();

        $sale = $this->withToken($token)
            ->postJson("/api/v1/sales/carts/{$cart['id']}/checkout", [
                'customer_num' => $customer->customer_num,
                'payment_method_code' => 'CASH',
                'pay_now' => 100,
            ])
            ->assertCreated()
            ->json();

        $this->assertEquals('paid', $sale['status'] ?? null);

        $this->withToken($token)
            ->postJson("/api/v1/sales/orders/{$sale['id']}/restore-to-cart", [
                'replace' => true,
            ])
            ->assertStatus(422);

        $this->assertEquals('paid', Sale::find($sale['id'])->status);
    }

    public function test_mobile_same_day_unpaid_order_can_be_restored_to_cart(): void
    {
        $user = $this->makeMobileUser();
        $this->setMobileCheckoutMode($user, 'save_only');
        $product = \App\Models\Product::firstOrFail();
        $customer = \App\Models\Customer::firstOrFail();
        $token = $this->loginMobile($user);

        $cart = $this->withToken($token)
            ->postJson('/api/v1/sales/carts', [
                'channel' => 'mobile',
                'branch_id' => $user->branch_id,
            ])
            ->assertCreated()
            ->json();

        $this->withToken($token)
            ->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
                'product_code' => $product->product_code,
                'quantity' => 1,
                'unit_price' => 100,
                'on_wholesale_retail' => 0,
            ])
            ->assertCreated();

        $sale = $this->withToken($token)
            ->postJson("/api/v1/sales/carts/{$cart['id']}/checkout", [
                'customer_num' => $customer->customer_num,
                'save_only' => true,
                'pay_now' => 0,
            ])
            ->assertCreated()
            ->json();

        $this->assertEquals('unpaid', $sale['status'] ?? null);

        $this->withToken($token)
            ->getJson("/api/v1/mobile/orders/{$sale['id']}")
            ->assertOk()
            ->assertJsonPath('can_edit', true);

        $restored = $this->withToken($token)
            ->postJson("/api/v1/sales/orders/{$sale['id']}/restore-to-cart", [
                'replace' => true,
            ])
            ->assertOk()
            ->json();

        $this->assertSame('mobile', $restored['channel'] ?? null);
        $this->assertSame((int) $sale['id'], (int) ($restored['superseded_sale_id'] ?? 0));
        $this->assertNotEmpty($restored['lines'] ?? []);

        // Leaving the edit (clear cart) must unlock new checkouts.
        $this->withToken($token)
            ->deleteJson("/api/v1/sales/carts/{$restored['id']}/lines")
            ->assertOk();

        $freshCart = $this->withToken($token)
            ->postJson('/api/v1/sales/carts', [
                'channel' => 'mobile',
                'branch_id' => $user->branch_id,
            ])
            ->assertCreated()
            ->json();

        $this->assertNull($freshCart['superseded_sale_id'] ?? null);
        $this->assertNull($freshCart['held_order_num'] ?? null);
    }

    public function test_mobile_paid_order_cannot_be_cancelled(): void
    {
        $user = $this->makeMobileUser();
        $product = \App\Models\Product::firstOrFail();
        $token = $this->loginMobile($user);

        $cart = $this->withToken($token)
            ->postJson('/api/v1/sales/carts', [
                'channel' => 'mobile',
                'branch_id' => $user->branch_id,
            ])
            ->assertCreated()
            ->json();

        $this->withToken($token)
            ->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
                'product_code' => $product->product_code,
                'quantity' => 2,
                'unit_price' => 100,
                'on_wholesale_retail' => 0,
            ])
            ->assertCreated();

        $sale = $this->withToken($token)
            ->postJson("/api/v1/sales/carts/{$cart['id']}/checkout", [
                'payment_method_code' => 'CASH',
                'pay_now' => 200,
            ])
            ->assertCreated()
            ->json();

        $this->withToken($token)
            ->postJson("/api/v1/sales/orders/{$sale['id']}/cancel")
            ->assertStatus(422);

        $this->assertEquals('paid', Sale::find($sale['id'])->status);
    }

    public function test_mobile_session_can_list_and_create_customers(): void
    {
        $user = $this->makeMobileUser();
        $token = $this->loginMobile($user);

        $this->withToken($token)
            ->getJson('/api/v1/mobile/customers')
            ->assertOk()
            ->assertJsonStructure(['data', 'meta']);

        $routeId = (int) (\App\Models\RouteModel::query()->value('id') ?? 1);

        $created = $this->withToken($token)
            ->postJson('/api/v1/mobile/customers', [
                'customer_name' => 'Mobile Test Customer '.uniqid(),
                'customer_type' => 'route',
                'route_id' => $routeId,
                'phone_number' => '0711'.random_int(100000, 999999),
                'town' => 'Nairobi',
                'address' => '123 Spa Road',
            ])
            ->assertCreated()
            ->json();

        $this->assertNotEmpty($created['customer_num'] ?? null);
        $this->assertSame('123 Spa Road', $created['address']);

        $listed = collect(
            $this->withToken($token)
                ->getJson('/api/v1/mobile/customers')
                ->assertOk()
                ->json('data')
        )->firstWhere('customer_num', $created['customer_num']);
        $this->assertSame('123 Spa Road', $listed['address'] ?? null);

        $this->withToken($token)
            ->putJson('/api/v1/mobile/customers/'.$created['customer_num'], [
                'address' => '456 New Spa Road',
            ])
            ->assertOk()
            ->assertJsonPath('address', '456 New Spa Road');

        $this->withToken($token)
            ->postJson('/api/v1/mobile/customers', [
                'customer_name' => 'Duplicate Phone Customer',
                'phone_number' => $created['phone_number'],
            ])
            ->assertStatus(422);
    }

    public function test_mobile_user_always_sees_route_orders_only(): void
    {
        $rep = $this->makeMobileUser([
            'username' => 'mobile_route_rep_'.uniqid(),
            'mobile_order_scope' => 'normal_only',
        ]);
        $template = Sale::query()->where('channel', 'mobile')->firstOrFail();

        Sale::create([
            'order_num' => 93001,
            'branch_id' => $template->branch_id,
            'organization_id' => $template->organization_id,
            'channel' => 'mobile',
            'cashier_id' => $rep->id,
            'customer_num' => $template->customer_num,
            'route_id' => $template->route_id ?? 1,
            'status' => 'paid',
            'total_vat' => 10,
            'order_total' => 100,
            'payment_status' => 'paid',
            'amount_paid' => 100,
        ]);

        Sale::create([
            'order_num' => 93002,
            'branch_id' => $template->branch_id,
            'organization_id' => $template->organization_id,
            'channel' => 'mobile',
            'cashier_id' => $rep->id,
            'customer_num' => $template->customer_num,
            'route_id' => null,
            'status' => 'paid',
            'total_vat' => 20,
            'order_total' => 200,
            'payment_status' => 'paid',
            'amount_paid' => 200,
        ]);

        $token = $this->loginMobile($rep);

        $this->withToken($token)
            ->getJson('/api/v1/mobile/orders')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.order_no', 93001);

        $this->withToken($token)
            ->getJson('/api/v1/mobile/dashboard')
            ->assertOk()
            ->assertJsonPath('mobile_context.mobile_order_scope', 'route_only')
            ->assertJsonPath('summary.NoofOrders', 1);
    }

    public function test_stored_normal_scope_still_applies_route_only_filtering(): void
    {
        $rep = $this->makeMobileUser([
            'username' => 'mobile_legacy_normal_'.uniqid(),
            'mobile_order_scope' => 'normal_only',
        ]);
        $template = Sale::query()->where('channel', 'mobile')->firstOrFail();

        Sale::create([
            'order_num' => 94001,
            'branch_id' => $template->branch_id,
            'organization_id' => $template->organization_id,
            'channel' => 'mobile',
            'cashier_id' => $rep->id,
            'customer_num' => $template->customer_num,
            'route_id' => $template->route_id ?? 1,
            'status' => 'paid',
            'total_vat' => 10,
            'order_total' => 100,
            'payment_status' => 'paid',
            'amount_paid' => 100,
        ]);

        Sale::create([
            'order_num' => 94002,
            'branch_id' => $template->branch_id,
            'organization_id' => $template->organization_id,
            'channel' => 'mobile',
            'cashier_id' => $rep->id,
            'customer_num' => $template->customer_num,
            'route_id' => null,
            'status' => 'paid',
            'total_vat' => 20,
            'order_total' => 200,
            'payment_status' => 'paid',
            'amount_paid' => 200,
        ]);

        $token = $this->loginMobile($rep);

        $this->withToken($token)
            ->getJson('/api/v1/mobile/orders')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.order_no', 94001);
    }

    public function test_mobile_user_cannot_create_non_route_customer(): void
    {
        $user = $this->makeMobileUser(['mobile_order_scope' => 'route_only']);
        $token = $this->loginMobile($user);

        $this->withToken($token)
            ->postJson('/api/v1/mobile/customers', [
                'customer_name' => 'Debtor Blocked Customer',
                'customer_type' => 'debtor',
            ])
            ->assertStatus(422);
    }

    public function test_mobile_user_can_create_route_customer(): void
    {
        $user = $this->makeMobileUser(['mobile_order_scope' => 'route_only']);
        $token = $this->loginMobile($user);
        $routeId = (int) (\App\Models\RouteModel::query()->value('id') ?? 1);

        $this->withToken($token)
            ->postJson('/api/v1/mobile/customers', [
                'customer_name' => 'Route Customer '.uniqid(),
                'customer_type' => 'route',
                'route_id' => $routeId,
            ])
            ->assertCreated();
    }

    public function test_mobile_user_can_list_routes_without_fulfillment_permission(): void
    {
        $user = $this->makeMobileUser();
        $token = $this->loginMobile($user);

        $this->withToken($token)
            ->getJson('/api/v1/mobile/routes')
            ->assertOk()
            ->assertJsonStructure([
                'data' => [['id', 'route_name', 'route_markup_price']],
                'route_selection_locked',
                'assigned_route_id',
            ])
            ->assertJsonPath('route_selection_locked', true)
            ->assertJsonPath('assigned_route_id', $user->assigned_route_id);
    }

    public function test_mobile_routes_endpoint_reads_assigned_routes_once(): void
    {
        $route = \App\Models\RouteModel::query()->where('is_active', true)->firstOrFail();
        $user = $this->makeMobileUser([
            'username' => 'mobile_routes_speed_'.uniqid(),
            'assigned_route_id' => $route->id,
        ]);
        $user->assignedRoutes()->sync([$route->id]);
        $token = $this->loginMobile($user);
        $assignmentQueries = 0;

        DB::listen(function (QueryExecuted $query) use (&$assignmentQueries): void {
            if (str_contains(strtolower($query->sql), 'user_assigned_routes')) {
                $assignmentQueries++;
            }
        });

        $this->withToken($token)
            ->getJson('/api/v1/mobile/routes')
            ->assertOk()
            ->assertJsonPath('route_selection_locked', true)
            ->assertJsonPath('assigned_route_ids', [$route->id])
            ->assertJsonCount(1, 'data');

        $this->assertSame(1, $assignmentQueries);
    }

    public function test_route_locked_mobile_user_sees_only_assigned_route(): void
    {
        $route = \App\Models\RouteModel::query()->where('is_active', true)->firstOrFail();
        $otherRoute = \App\Models\RouteModel::query()
            ->where('is_active', true)
            ->where('organization_id', $route->organization_id)
            ->where('id', '!=', $route->id)
            ->first();

        if (! $otherRoute) {
            $otherRoute = \App\Models\RouteModel::create([
                'organization_id' => $route->organization_id,
                'route_name' => 'Test Route '.uniqid(),
                'route_markup_price' => 0,
                'direction' => 'north',
                'is_active' => true,
            ]);
        }

        $user = $this->makeMobileUser([
            'assigned_route_id' => $route->id,
        ]);
        $token = $this->loginMobile($user);

        $this->withToken($token)
            ->getJson('/api/v1/mobile/routes')
            ->assertOk()
            ->assertJsonPath('route_selection_locked', true)
            ->assertJsonPath('assigned_route_id', $route->id)
            ->assertJsonPath('assigned_route_ids', [$route->id])
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $route->id);
    }

    public function test_route_locked_mobile_user_can_be_assigned_multiple_routes(): void
    {
        $routeA = \App\Models\RouteModel::query()->where('is_active', true)->firstOrFail();
        $routeB = \App\Models\RouteModel::query()
            ->where('is_active', true)
            ->where('organization_id', $routeA->organization_id)
            ->where('id', '!=', $routeA->id)
            ->first();

        if (! $routeB) {
            $routeB = \App\Models\RouteModel::create([
                'organization_id' => $routeA->organization_id,
                'route_name' => 'Multi Route B '.uniqid(),
                'route_markup_price' => 0,
                'direction' => 'west',
                'is_active' => true,
            ]);
        }

        $routeC = \App\Models\RouteModel::query()
            ->where('is_active', true)
            ->where('organization_id', $routeA->organization_id)
            ->whereNotIn('id', [$routeA->id, $routeB->id])
            ->first();

        if (! $routeC) {
            $routeC = \App\Models\RouteModel::create([
                'organization_id' => $routeA->organization_id,
                'route_name' => 'Multi Route C '.uniqid(),
                'route_markup_price' => 0,
                'direction' => 'east',
                'is_active' => true,
            ]);
        }

        $user = $this->makeMobileUser([
            'assigned_route_id' => $routeA->id,
        ]);
        app(\App\Services\Auth\UserMobileOrderScopeService::class)
            ->syncAssignedRoutes($user, [$routeA->id, $routeB->id]);
        $user->refresh();
        $token = $this->loginMobile($user);

        $ids = collect(
            $this->withToken($token)
                ->getJson('/api/v1/mobile/routes')
                ->assertOk()
                ->assertJsonPath('route_selection_locked', true)
                ->json('data')
        )->pluck('id')->all();

        $this->assertContains($routeA->id, $ids);
        $this->assertContains($routeB->id, $ids);
        $this->assertNotContains($routeC->id, $ids);

        $admin = User::where('username', 'admin')->firstOrFail();
        $suffix = uniqid();
        $nextNum = (int) \App\Models\Customer::query()->max('customer_num') + 1;

        $onA = \App\Models\Customer::create([
            'customer_num' => $nextNum,
            'organization_id' => $admin->organization_id,
            'branch_id' => $admin->branch_id,
            'customer_name' => 'Multi A '.$suffix,
            'customer_type' => 'route',
            'route_id' => $routeA->id,
            'phone_number' => '0704'.random_int(100000, 999999),
            'customer_status' => 0,
            'created_by' => $admin->id,
        ]);
        $onB = \App\Models\Customer::create([
            'customer_num' => $nextNum + 1,
            'organization_id' => $admin->organization_id,
            'branch_id' => $admin->branch_id,
            'customer_name' => 'Multi B '.$suffix,
            'customer_type' => 'route',
            'route_id' => $routeB->id,
            'phone_number' => '0705'.random_int(100000, 999999),
            'customer_status' => 0,
            'created_by' => $admin->id,
        ]);
        $onC = \App\Models\Customer::create([
            'customer_num' => $nextNum + 2,
            'organization_id' => $admin->organization_id,
            'branch_id' => $admin->branch_id,
            'customer_name' => 'Multi C '.$suffix,
            'customer_type' => 'route',
            'route_id' => $routeC->id,
            'phone_number' => '0706'.random_int(100000, 999999),
            'customer_status' => 0,
            'created_by' => $admin->id,
        ]);

        $names = collect(
            $this->withToken($token)
                ->getJson('/api/v1/mobile/customers')
                ->assertOk()
                ->json('data')
        )->pluck('customer_name')->all();

        $this->assertContains($onA->customer_name, $names);
        $this->assertContains($onB->customer_name, $names);
        $this->assertNotContains($onC->customer_name, $names);

        $this->withToken($token)
            ->postJson('/api/v1/sales/carts', [
                'channel' => 'mobile',
                'branch_id' => $user->branch_id,
            ])
            ->assertCreated();

        $this->withToken($token)
            ->postJson('/api/v1/mobile/customers', [
                'customer_name' => 'Outside Lock '.$suffix,
                'customer_type' => 'route',
                'route_id' => $routeC->id,
                'phone_number' => '0707'.random_int(100000, 999999),
                'town' => 'Nairobi',
            ])
            ->assertStatus(422);
    }

    public function test_route_locked_mobile_user_sees_only_assigned_route_customers(): void
    {
        $route = \App\Models\RouteModel::query()->where('is_active', true)->firstOrFail();
        $otherRoute = \App\Models\RouteModel::query()
            ->where('is_active', true)
            ->where('organization_id', $route->organization_id)
            ->where('id', '!=', $route->id)
            ->first();

        if (! $otherRoute) {
            $otherRoute = \App\Models\RouteModel::create([
                'organization_id' => $route->organization_id,
                'route_name' => 'Other Route '.uniqid(),
                'route_markup_price' => 0,
                'direction' => 'south',
                'is_active' => true,
            ]);
        }

        $admin = User::where('username', 'admin')->firstOrFail();
        $suffix = uniqid();
        $nextNum = (int) \App\Models\Customer::query()->max('customer_num') + 1;

        $mine = \App\Models\Customer::create([
            'customer_num' => $nextNum,
            'organization_id' => $admin->organization_id,
            'branch_id' => $admin->branch_id,
            'customer_name' => 'Locked Mine '.$suffix,
            'customer_type' => 'route',
            'route_id' => $route->id,
            'phone_number' => '0701'.random_int(100000, 999999),
            'customer_status' => 0,
            'created_by' => $admin->id,
        ]);

        $theirs = \App\Models\Customer::create([
            'customer_num' => $nextNum + 1,
            'organization_id' => $admin->organization_id,
            'branch_id' => $admin->branch_id,
            'customer_name' => 'Locked Theirs '.$suffix,
            'customer_type' => 'route',
            'route_id' => $otherRoute->id,
            'phone_number' => '0702'.random_int(100000, 999999),
            'customer_status' => 0,
            'created_by' => $admin->id,
        ]);

        $user = $this->makeMobileUser([
            'assigned_route_id' => $route->id,
        ]);
        $token = $this->loginMobile($user);

        $names = collect(
            $this->withToken($token)
                ->getJson('/api/v1/mobile/customers')
                ->assertOk()
                ->json('data')
        )->pluck('customer_name')->all();

        $this->assertContains($mine->customer_name, $names);
        $this->assertNotContains($theirs->customer_name, $names);

        // Client cannot bypass lock by requesting another route_id.
        $filtered = collect(
            $this->withToken($token)
                ->getJson('/api/v1/mobile/customers?route_id='.$otherRoute->id)
                ->assertOk()
                ->json('data')
        )->pluck('customer_name')->all();

        $this->assertContains($mine->customer_name, $filtered);
        $this->assertNotContains($theirs->customer_name, $filtered);

        $this->withToken($token)
            ->postJson('/api/v1/mobile/customers', [
                'customer_name' => 'Wrong Route Customer '.$suffix,
                'customer_type' => 'route',
                'route_id' => $otherRoute->id,
                'phone_number' => '0703'.random_int(100000, 999999),
                'town' => 'Nairobi',
            ])
            ->assertCreated()
            ->assertJsonPath('route_id', $route->id);
    }

    public function test_branch_locked_route_rep_cannot_see_assigned_route_customers_from_other_branches(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $route = \App\Models\RouteModel::query()
            ->where('organization_id', $admin->organization_id)
            ->where('is_active', true)
            ->firstOrFail();

        $otherBranch = \App\Models\Branch::query()
            ->where('organization_id', $admin->organization_id)
            ->where('id', '!=', $admin->branch_id)
            ->first();

        if (! $otherBranch) {
            $otherBranch = \App\Models\Branch::create([
                'organization_id' => $admin->organization_id,
                'branch_name' => 'Mobile Branch '.uniqid(),
                'branch_code' => 'MB'.substr(uniqid(), -4),
                'is_active' => true,
            ]);
        }

        $suffix = uniqid();
        $nextNum = (int) \App\Models\Customer::query()->max('customer_num') + 1;

        $otherBranchCustomer = \App\Models\Customer::create([
            'customer_num' => $nextNum,
            'organization_id' => $admin->organization_id,
            'branch_id' => $otherBranch->id,
            'customer_name' => 'Other Branch '.$suffix,
            'customer_type' => 'route',
            'route_id' => $route->id,
            'phone_number' => '0712'.random_int(100000, 999999),
            'customer_status' => 0,
            'created_by' => $admin->id,
        ]);

        $user = $this->makeMobileUser([
            'assigned_route_id' => $route->id,
            'access_scope' => 'branch',
            'branch_id' => $admin->branch_id,
        ]);
        if (\Illuminate\Support\Facades\Schema::hasTable('user_assigned_routes')) {
            $user->assignedRoutes()->sync([$route->id]);
        }

        $token = $this->loginMobile($user);
        $names = collect(
            $this->withToken($token)
                ->getJson('/api/v1/mobile/customers')
                ->assertOk()
                ->json('data')
        )->pluck('customer_name')->all();

        $this->assertNotContains($otherBranchCustomer->customer_name, $names);

        $this->withToken($token)
            ->getJson('/api/v1/mobile/customers/'.$otherBranchCustomer->customer_num)
            ->assertNotFound();
    }

    public function test_mobile_routes_list_is_scoped_to_user_organization(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $orgA = \App\Models\Organization::findOrFail($admin->organization_id);

        $orgB = \App\Models\Organization::create([
            'company_code' => 'RT'.substr(uniqid(), -4),
            'org_name' => 'Routes Isolation Tenant',
            'org_email' => 'routes-isolate@example.com',
            'primary_tel' => '0700000101',
            'org_address' => 'Nairobi',
            'deployment_profile' => 'wholesale_retail',
            'enabled_modules' => $orgA->enabled_modules,
            'module_settings' => $orgA->module_settings,
        ]);

        $routeA = \App\Models\RouteModel::query()
            ->where('organization_id', $orgA->id)
            ->where('is_active', true)
            ->firstOrFail();

        $routeB = \App\Models\RouteModel::create([
            'organization_id' => $orgB->id,
            'route_name' => 'Other Org Route '.uniqid(),
            'route_markup_price' => 0,
            'direction' => 'east',
            'is_active' => true,
        ]);

        $user = $this->makeMobileUser([
            'assigned_route_id' => null,
        ]);
        $token = $this->loginMobile($user);

        $ids = collect(
            $this->withToken($token)
                ->getJson('/api/v1/mobile/routes')
                ->assertOk()
                ->json('data'),
        )->pluck('id')->all();

        $this->assertContains($routeA->id, $ids);
        $this->assertNotContains($routeB->id, $ids);
    }

    public function test_mobile_user_cannot_patch_cart_with_route_from_other_organization(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $orgA = \App\Models\Organization::findOrFail($admin->organization_id);

        $orgB = \App\Models\Organization::create([
            'company_code' => 'RC'.substr(uniqid(), -4),
            'org_name' => 'Route Cart Isolation Tenant',
            'org_email' => 'route-cart@example.com',
            'primary_tel' => '0700000102',
            'org_address' => 'Nairobi',
            'deployment_profile' => 'wholesale_retail',
            'enabled_modules' => $orgA->enabled_modules,
            'module_settings' => $orgA->module_settings,
        ]);

        $otherRoute = \App\Models\RouteModel::create([
            'organization_id' => $orgB->id,
            'route_name' => 'Foreign Route '.uniqid(),
            'route_markup_price' => 0,
            'direction' => 'west',
            'is_active' => true,
        ]);

        $user = $this->makeMobileUser(['assigned_route_id' => null]);
        $token = $this->loginMobile($user);

        $cart = $this->withToken($token)
            ->postJson('/api/v1/sales/carts', [
                'channel' => 'mobile',
                'branch_id' => $user->branch_id,
            ])
            ->assertCreated()
            ->json();

        $this->withToken($token)
            ->patchJson("/api/v1/sales/carts/{$cart['id']}", [
                'route_id' => $otherRoute->id,
            ])
            ->assertStatus(422);
    }

    public function test_organization_preview_returns_org_name(): void
    {
        $this->getJson('/api/v1/auth/organization-preview?company_code=DEMO')
            ->assertOk()
            ->assertJsonStructure(['company_code', 'org_name'])
            ->assertJsonMissing(['organization_id']);
    }

    public function test_mobile_session_cannot_access_admin_users_api(): void
    {
        $user = $this->makeMobileUser();
        $token = $this->loginMobile($user);

        $this->withToken($token)
            ->getJson('/api/v1/users')
            ->assertStatus(403)
            ->assertJsonPath('code', 'login_channel_forbidden');
    }

    public function test_mobile_orders_list_includes_connectivity_fields(): void
    {
        $rep = $this->makeMobileUser();
        $template = Sale::query()
            ->where('channel', 'mobile')
            ->firstOrFail();

        Sale::create([
            'order_num' => 94001,
            'branch_id' => $template->branch_id,
            'organization_id' => $template->organization_id,
            'channel' => 'mobile',
            'cashier_id' => $rep->id,
            'customer_num' => $template->customer_num,
            'route_id' => $template->route_id,
            'status' => 'unpaid',
            'total_vat' => 10,
            'order_total' => 100,
            'payment_status' => 'unpaid',
            'amount_paid' => 0,
            'fulfillment_meta' => [
                'location_check' => ['offline_order' => true, 'verified' => false],
            ],
        ]);

        $token = $this->loginMobile($rep);

        $this->withToken($token)
            ->getJson('/api/v1/mobile/orders')
            ->assertOk()
            ->assertJsonFragment([
                'order_no' => 94001,
                'order_connectivity' => 'offline',
                'is_offline_order' => true,
            ]);
    }

    public function test_mobile_dashboard_recent_orders_exclude_workflow_queue_statuses(): void
    {
        $rep = $this->makeMobileUser(['username' => 'mobile_recent_'.uniqid()]);
        $template = Sale::query()->where('channel', 'mobile')->firstOrFail();

        Sale::create([
            'order_num' => 95001,
            'branch_id' => $template->branch_id,
            'organization_id' => $template->organization_id,
            'channel' => 'mobile',
            'cashier_id' => $rep->id,
            'customer_num' => $template->customer_num,
            'route_id' => $template->route_id,
            'status' => 'paid',
            'total_vat' => 10,
            'order_total' => 100,
            'payment_status' => 'paid',
            'amount_paid' => 100,
        ]);

        Sale::create([
            'order_num' => 95002,
            'branch_id' => $template->branch_id,
            'organization_id' => $template->organization_id,
            'channel' => 'mobile',
            'cashier_id' => $rep->id,
            'customer_num' => $template->customer_num,
            'route_id' => $template->route_id,
            'status' => 'pending_approval',
            'total_vat' => 20,
            'order_total' => 200,
            'payment_status' => 'unpaid',
            'amount_paid' => 0,
        ]);

        Sale::create([
            'order_num' => 95003,
            'branch_id' => $template->branch_id,
            'organization_id' => $template->organization_id,
            'channel' => 'mobile',
            'cashier_id' => $rep->id,
            'customer_num' => $template->customer_num,
            'route_id' => $template->route_id,
            'status' => 'editable',
            'total_vat' => 30,
            'order_total' => 300,
            'payment_status' => 'unpaid',
            'amount_paid' => 0,
        ]);

        $token = $this->loginMobile($rep);

        $this->withToken($token)
            ->getJson('/api/v1/mobile/dashboard')
            ->assertOk()
            ->assertJsonCount(1, 'recent_orders')
            ->assertJsonPath('recent_orders.0.order_no', 95001);
    }

    protected function setMobileCheckoutMode(User $user, string $mode): void
    {
        $org = $user->organization()->firstOrFail();
        $settings = $org->module_settings ?? [];
        $settings['sales'] = array_merge($settings['sales'] ?? [], [
            'mobile_checkout_mode' => $mode,
        ]);
        $org->update(['module_settings' => $settings]);
    }

    protected function makeMobileUser(array $overrides = []): User
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $routeId = (int) (\App\Models\RouteModel::query()->value('id') ?? 1);

        return User::create(array_merge([
            'organization_id' => $admin->organization_id,
            'branch_id' => $admin->branch_id,
            'role_id' => $admin->role_id,
            'username' => 'mobile_'.uniqid(),
            'email' => null,
            'password' => Hash::make('password'),
            'full_name' => 'Mobile Rep',
            'is_admin' => false,
            'access_scope' => 'branch',
            'login_channels' => ['mobile'],
            'mobile_order_scope' => 'route_only',
            'assigned_route_id' => $routeId,
            'is_active' => true,
        ], $overrides));
    }

    /** Cashier role with sales.create only — returns stay pending for manager approval. */
    protected function makeMobileCashierWithoutApprove(array $overrides = []): User
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $role = \App\Models\Role::query()->create([
            'role_name' => 'Mobile Cashier '.uniqid(),
            'organization_id' => $admin->organization_id,
            'scope' => 'org',
            'is_active' => true,
        ]);

        $salesCreateId = DB::table('permissions')->where('permission_code', 'sales.create')->value('id');
        if ($salesCreateId) {
            DB::table('role_permissions')->updateOrInsert(
                ['role_id' => $role->id, 'permission_id' => (int) $salesCreateId],
                [],
            );
        }

        return $this->makeMobileUser(array_merge([
            'role_id' => $role->id,
            'is_admin' => false,
        ], $overrides));
    }

    public function test_mobile_sales_cashier_filter_is_available_to_permissioned_managers(): void
    {
        $rep = $this->makeMobileCashierWithoutApprove([
            'username' => 'mobile_filter_rep_'.uniqid(),
        ]);
        $otherRep = $this->makeMobileCashierWithoutApprove([
            'username' => 'mobile_filter_other_'.uniqid(),
        ]);
        $this->grantRolePermissions($rep, [
            'sales.create',
            'mobile_sales.orders.create',
            'sales.orders.view',
        ]);
        \App\Models\Role::query()->whereKey($rep->role_id)->update([
            'role_name' => 'Cashier',
        ]);
        $this->grantRolePermissions($otherRep, ['sales.create', 'mobile_sales.orders.create']);
        $admin = $this->makeMobileUser([
            'username' => 'mobile_filter_admin_'.uniqid(),
            'is_admin' => true,
            'assigned_route_id' => null,
        ]);
        $this->grantRolePermissions($admin, ['sales.view', 'reports.view']);
        $routeScope = app(\App\Services\Auth\UserMobileOrderScopeService::class);
        $routeScope->syncAssignedRoutes($admin, []);

        $template = Sale::query()->where('channel', 'mobile')->firstOrFail();
        $repSale = $this->createMobileReportSale($template, $rep, 100);
        $otherSale = $this->createMobileReportSale($template, $otherRep, 200);
        $from = now()->toDateString();
        $adminToken = $this->loginMobile($admin);

        $adminRows = $this->withToken($adminToken)
            ->getJson('/api/v1/mobile/orders?'.http_build_query([
                'from_date' => $from,
                'to_date' => $from,
                'all_channels' => 1,
                'all_cashiers' => 1,
                'cashier_id' => $otherRep->id,
            ]))
            ->assertOk()
            ->json('data');
        $adminOrderIds = collect($adminRows)->pluck('id')->map(fn ($id) => (int) $id);
        $this->assertTrue($adminOrderIds->contains($otherSale->id));
        $this->assertFalse($adminOrderIds->contains($repSale->id));

        $manager = $this->makeMobileUser([
            'username' => 'mobile_filter_manager_'.uniqid(),
            'assigned_route_id' => null,
            'mobile_order_scope' => 'normal_only',
        ]);
        $this->grantRolePermissions($manager, [
            'sales.orders.view',
            'sales.view',
            'reports.view',
        ]);
        $routeScope->syncAssignedRoutes($manager, []);
        $this->app['auth']->forgetGuards();
        $managerToken = $this->flushHeaders()->loginMobile($manager);
        $this->app['auth']->forgetGuards();
        $managerRows = $this->flushHeaders()->withToken($managerToken)
            ->getJson('/api/v1/mobile/orders?'.http_build_query([
                'from_date' => $from,
                'to_date' => $from,
                'all_channels' => 1,
                'all_cashiers' => 1,
                'cashier_id' => $otherRep->id,
            ]))
            ->assertOk()
            ->json('data');
        $managerOrderIds = collect($managerRows)->pluck('id')->map(fn ($id) => (int) $id);
        $this->assertTrue($managerOrderIds->contains($otherSale->id));
        $this->assertFalse($managerOrderIds->contains($repSale->id));

        $this->app['auth']->forgetGuards();
        $repToken = $this->flushHeaders()->loginMobile($rep);
        $this->app['auth']->forgetGuards();
        $repRows = $this->flushHeaders()->withToken($repToken)
            ->getJson('/api/v1/mobile/orders?'.http_build_query([
                'from_date' => $from,
                'to_date' => $from,
                'all_channels' => 1,
                'all_cashiers' => 1,
                'cashier_id' => $otherRep->id,
            ]))
            ->assertOk()
            ->json('data');
        $repOrderIds = collect($repRows)->pluck('id')->map(fn ($id) => (int) $id);
        $this->assertTrue($repOrderIds->contains($repSale->id));
        $this->assertFalse($repOrderIds->contains($otherSale->id));

        $repPastSales = $this->flushHeaders()->withToken($repToken)
            ->getJson('/api/v1/sales?'.http_build_query([
                'channel' => 'mobile',
                'from_date' => $from,
                'to_date' => $from,
                'all_cashiers' => 1,
                'cashier_id' => $otherRep->id,
                'per_page' => 50,
            ]))
            ->assertOk()
            ->json('data');
        $repPastSaleIds = collect($repPastSales)->pluck('id')->map(fn ($id) => (int) $id);
        $this->assertTrue($repPastSaleIds->contains($repSale->id));
        $this->assertFalse($repPastSaleIds->contains($otherSale->id));

        $today = now()->toDateString();
        $repReportRows = $this->withToken($repToken)
            ->getJson('/api/v1/reports/sales-by-user?'.http_build_query([
                'from_date' => $today,
                'to_date' => $today,
                'cashier_id' => $otherRep->id,
                'per_page' => 50,
            ]))
            ->assertOk()
            ->json('data');
        $this->assertNotEmpty($repReportRows);
        $this->assertSame(
            [(int) $rep->id],
            collect($repReportRows)->pluck('cashier_id')->map(fn ($id) => (int) $id)->unique()->values()->all(),
            'Mobile sales users must only receive their own Sales by User row.',
        );
        $repReportOrders = $this->flushHeaders()->withToken($repToken)
            ->getJson('/api/v1/reports/sales-by-user-orders?'.http_build_query([
                'from_date' => $today,
                'to_date' => $today,
                'cashier_id' => $otherRep->id,
                'per_page' => 50,
            ]))
            ->assertOk()
            ->json('data');
        $repReportOrderIds = collect($repReportOrders)->pluck('id')->map(fn ($id) => (int) $id);
        $this->assertTrue($repReportOrderIds->contains($repSale->id));
        $this->assertFalse($repReportOrderIds->contains($otherSale->id));

        $mobileUser = $this->makeMobileUser([
            'username' => 'mobile_overview_user_'.uniqid(),
            'assigned_route_id' => null,
            'mobile_order_scope' => 'normal_only',
        ]);
        $this->grantRolePermissions($mobileUser, ['centrix_as_mobile.app.access']);
        $this->createMobileReportSale($template, $mobileUser, 300);
        $this->app['auth']->forgetGuards();
        $mobileUserToken = $this->flushHeaders()->loginMobile($mobileUser);
        $mobileUserRows = $this->flushHeaders()->withToken($mobileUserToken)
            ->getJson('/api/v1/reports/sales-by-user?'.http_build_query([
                'from_date' => $today,
                'to_date' => $today,
                'cashier_id' => $otherRep->id,
                'per_page' => 50,
            ]))
            ->assertOk()
            ->json('data');
        $this->assertNotEmpty($mobileUserRows);
        $this->assertSame(
            [(int) $mobileUser->id],
            collect($mobileUserRows)->pluck('cashier_id')->map(fn ($id) => (int) $id)->unique()->values()->all(),
            'Mobile app users must be able to see their own dashboard sales only.',
        );

        $this->app['auth']->forgetGuards();
        $adminReportRows = $this->withToken($adminToken)
            ->getJson('/api/v1/reports/sales-by-user?'.http_build_query([
                'from_date' => $today,
                'to_date' => $today,
                'cashier_id' => $otherRep->id,
                'per_page' => 50,
            ]))
            ->assertOk()
            ->json('data');
        $this->assertNotEmpty($adminReportRows);
        $this->assertSame(
            [(int) $otherRep->id],
            collect($adminReportRows)->pluck('cashier_id')->map(fn ($id) => (int) $id)->unique()->values()->all(),
            'Admins must be able to filter Sales by User to another cashier.',
        );

        $this->app['auth']->forgetGuards();
        $managerReportRows = $this->flushHeaders()->withToken($managerToken)
            ->getJson('/api/v1/reports/sales-by-user?'.http_build_query([
                'from_date' => $today,
                'to_date' => $today,
                'cashier_id' => $otherRep->id,
                'per_page' => 50,
            ]))
            ->assertOk()
            ->json('data');
        $this->assertNotEmpty($managerReportRows);
        $this->assertSame(
            [(int) $otherRep->id],
            collect($managerReportRows)->pluck('cashier_id')->map(fn ($id) => (int) $id)->unique()->values()->all(),
            'Permissioned mobile managers must be able to filter Sales by User.',
        );

        $reportOnlyUser = $this->makeMobileUser([
            'username' => 'mobile_sales_by_user_report_only_'.uniqid(),
            'assigned_route_id' => null,
            'mobile_order_scope' => 'normal_only',
        ]);
        $this->grantRolePermissions($reportOnlyUser, ['reports.sales_by_user.view']);
        $routeScope->syncAssignedRoutes($reportOnlyUser, []);
        $reportOnlySale = $this->createMobileReportSale($template, $otherRep, 400);
        $this->app['auth']->forgetGuards();
        $reportOnlyToken = $this->flushHeaders()->loginMobile($reportOnlyUser);
        $this->app['auth']->forgetGuards();

        $reportOnlyReportRows = $this->flushHeaders()->withToken($reportOnlyToken)
            ->getJson('/api/v1/reports/sales-by-user?'.http_build_query([
                'from_date' => $today,
                'to_date' => $today,
                'per_page' => 50,
            ]))
            ->assertOk()
            ->json('data');
        $this->assertContains(
            (int) $otherRep->id,
            collect($reportOnlyReportRows)->pluck('cashier_id')->map(fn ($id) => (int) $id)->all(),
        );

        $reportOnlyRows = $this->flushHeaders()->withToken($reportOnlyToken)
            ->getJson('/api/v1/reports/sales-by-user-orders?'.http_build_query([
                'from_date' => $today,
                'to_date' => $today,
                'cashier_id' => $otherRep->id,
                'per_page' => 50,
            ]))
            ->assertOk()
            ->json('data');
        $reportOnlyOrderIds = collect($reportOnlyRows)->pluck('id')->map(fn ($id) => (int) $id);
        $this->assertTrue($reportOnlyOrderIds->contains($reportOnlySale->id));
        $this->assertFalse($reportOnlyOrderIds->contains($repSale->id));

        $this->flushHeaders()->withToken($reportOnlyToken)
            ->getJson("/api/v1/reports/sales-by-user-orders/{$reportOnlySale->id}")
            ->assertOk()
            ->assertJsonPath('id', $reportOnlySale->id);
    }

    public function test_mobile_eod_and_cashier_lookup_support_permissioned_managers(): void
    {
        $rep = $this->makeMobileCashierWithoutApprove([
            'username' => 'mobile_eod_rep_'.uniqid(),
            'assigned_route_id' => null,
        ]);
        $otherRep = $this->makeMobileCashierWithoutApprove([
            'username' => 'mobile_eod_other_'.uniqid(),
            'assigned_route_id' => null,
        ]);
        $this->grantRolePermissions($rep, [
            'sales.create',
            'mobile_sales.orders.create',
            'sales.orders.view',
        ]);
        \App\Models\Role::query()->whereKey($rep->role_id)->update([
            'role_name' => 'Cashier',
        ]);
        $this->grantRolePermissions($otherRep, ['sales.create', 'mobile_sales.orders.create']);
        \App\Models\Role::query()->whereKey($otherRep->role_id)->update([
            'role_name' => 'Intermediary',
        ]);
        $admin = $this->makeMobileUser([
            'username' => 'mobile_eod_admin_'.uniqid(),
            'is_admin' => true,
            'assigned_route_id' => null,
        ]);
        $this->grantRolePermissions($admin, ['sales.view', 'reports.view']);
        $manager = $this->makeMobileUser([
            'username' => 'mobile_eod_manager_'.uniqid(),
            'assigned_route_id' => null,
        ]);
        $this->grantRolePermissions($manager, [
            'sales.orders.view',
            'sales.view',
            'reports.view',
        ]);
        $routeScope = app(\App\Services\Auth\UserMobileOrderScopeService::class);
        $routeScope->syncAssignedRoutes($rep, []);
        $routeScope->syncAssignedRoutes($otherRep, []);
        $routeScope->syncAssignedRoutes($admin, []);
        $routeScope->syncAssignedRoutes($manager, []);

        $today = now()->toDateString();
        $repToken = $this->loginMobile($rep);

        $this->withToken($repToken)
            ->getJson('/api/v1/mobile/eod-report?'.http_build_query([
                'sale_date' => $today,
                'cashier_id' => $otherRep->id,
            ]))
            ->assertOk()
            ->assertJsonPath('cashier_id', $rep->id);

        $cashiers = $this->withToken($repToken)
            ->getJson('/api/v1/mobile/filter-cashiers')
            ->assertOk()
            ->json('data');
        $this->assertNotContains(
            $otherRep->id,
            collect($cashiers)->pluck('id')->map(fn ($id) => (int) $id)->all(),
        );

        $this->app['auth']->forgetGuards();
        $adminToken = $this->flushHeaders()->loginMobile($admin);
        $this->app['auth']->forgetGuards();
        $this->flushHeaders()->withToken($adminToken)
            ->getJson('/api/v1/mobile/eod-report?'.http_build_query([
                'sale_date' => $today,
                'cashier_id' => $otherRep->id,
            ]))
            ->assertOk()
            ->assertJsonPath('cashier_id', $otherRep->id);

        $this->app['auth']->forgetGuards();
        $managerToken = $this->flushHeaders()->loginMobile($manager);
        $this->app['auth']->forgetGuards();
        $this->flushHeaders()->withToken($managerToken)
            ->getJson('/api/v1/mobile/eod-report?'.http_build_query([
                'sale_date' => $today,
                'cashier_id' => $otherRep->id,
            ]))
            ->assertOk()
            ->assertJsonPath('cashier_id', $otherRep->id);

        $managerCashiers = $this->withToken($managerToken)
            ->getJson('/api/v1/mobile/filter-cashiers')
            ->assertOk()
            ->json('data');
        $this->assertContains(
            $otherRep->id,
            collect($managerCashiers)->pluck('id')->map(fn ($id) => (int) $id)->all(),
        );
        $otherRep->load('role');
        $listedOtherRep = collect($managerCashiers)
            ->firstWhere('id', $otherRep->id);
        $this->assertSame(
            $otherRep->role?->role_name,
            $listedOtherRep['role_name'] ?? null,
        );
        $this->assertTrue(
            (bool) ($listedOtherRep['is_intermediary'] ?? false),
            json_encode($listedOtherRep),
        );
    }

    public function test_mobile_delivery_orders_are_cashier_scoped_with_manager_filtering(): void
    {
        $rep = $this->makeMobileCashierWithoutApprove([
            'username' => 'mobile_delivery_rep_'.uniqid(),
        ]);
        $this->grantRolePermissions($rep, ['sales.orders.view']);
        \App\Models\Role::query()->whereKey($rep->role_id)->update([
            'role_name' => 'Cashier',
        ]);
        $otherRep = $this->makeMobileCashierWithoutApprove([
            'username' => 'mobile_delivery_other_'.uniqid(),
        ]);
        $manager = $this->makeMobileUser([
            'username' => 'mobile_delivery_manager_'.uniqid(),
            'assigned_route_id' => null,
        ]);
        $this->grantRolePermissions($manager, [
            'sales.orders.view',
            'sales.view',
            'reports.view',
        ]);

        $organization = \App\Models\Organization::query()
            ->findOrFail($rep->organization_id);
        $settings = $organization->module_settings ?? [];
        $settings['sales'] = array_merge($settings['sales'] ?? [], [
            'sales_rep_stock_enabled' => true,
        ]);
        $organization->update(['module_settings' => $settings]);

        $template = Sale::query()
            ->where('organization_id', $rep->organization_id)
            ->where('channel', 'mobile')
            ->firstOrFail();
        $repDelivery = $this->createMobileReportSale($template, $rep, 100);
        $otherDelivery = $this->createMobileReportSale($template, $otherRep, 200);
        foreach ([$repDelivery, $otherDelivery] as $delivery) {
            $delivery->update([
                'fulfillment_meta' => [
                    'delivery_order' => true,
                    'delivery_status' => 'pending',
                ],
            ]);
        }

        $repToken = $this->loginMobile($rep);
        $repRows = $this->withToken($repToken)
            ->getJson('/api/v1/sales/delivery-orders?cashier_id='.$otherRep->id)
            ->assertOk()
            ->json('data');
        $this->assertSame(
            [$repDelivery->id],
            collect($repRows)->pluck('id')->map(fn ($id) => (int) $id)->all(),
        );

        $this->app['auth']->forgetGuards();
        $managerToken = $this->flushHeaders()->loginMobile($manager);
        $this->app['auth']->forgetGuards();
        $managerRows = $this->flushHeaders()->withToken($managerToken)
            ->getJson('/api/v1/sales/delivery-orders?cashier_id='.$otherRep->id)
            ->assertOk()
            ->json('data');
        $this->assertSame(
            [$otherDelivery->id],
            collect($managerRows)->pluck('id')->map(fn ($id) => (int) $id)->all(),
        );
        $this->assertFalse((bool) $managerRows[0]['can_process']);
    }

    protected function createMobileReportSale(Sale $template, User $cashier, float $total): Sale
    {
        return Sale::create([
            'order_num' => random_int(980000, 989999),
            'branch_id' => $template->branch_id,
            'organization_id' => $template->organization_id,
            'channel' => 'mobile',
            'cashier_id' => $cashier->id,
            'customer_num' => $template->customer_num,
            'route_id' => $cashier->assigned_route_id ?? $template->route_id,
            'status' => 'completed',
            'payment_status' => 'paid',
            'amount_paid' => $total,
            'total_vat' => 0,
            'order_total' => $total,
            'created_at' => now(),
            'completed_at' => now(),
        ]);
    }

    public function test_mobile_orders_list_includes_line_discount_in_total_discount(): void
    {
        $rep = $this->makeMobileUser(['username' => 'mobile_disc_'.uniqid()]);
        $template = Sale::query()->where('channel', 'mobile')->firstOrFail();
        $product = \App\Models\Product::query()->firstOrFail();

        $sale = Sale::create([
            'order_num' => 96001,
            'branch_id' => $template->branch_id,
            'organization_id' => $template->organization_id,
            'channel' => 'mobile',
            'cashier_id' => $rep->id,
            'customer_num' => $template->customer_num,
            'route_id' => $template->route_id,
            'status' => 'paid',
            'total_vat' => 10,
            'order_total' => 90,
            'order_discount' => 10,
            'payment_status' => 'paid',
            'amount_paid' => 90,
        ]);

        \App\Models\SaleItem::create([
            'sale_id' => $sale->id,
            'product_code' => $product->product_code,
            'line_no' => 1,
            'item_code' => '1',
            'quantity' => 1,
            'uom' => $product->uom,
            'selling_price' => 100,
            'discount_given' => 25,
            'product_vat' => 10,
            'amount' => 75,
            'on_wholesale_retail' => 0,
        ]);

        $token = $this->loginMobile($rep);

        $response = $this->withToken($token)
            ->getJson('/api/v1/mobile/orders')
            ->assertOk();

        $this->assertEqualsWithDelta(
            35.0,
            (float) $response->json('data.0.total_discount'),
            0.001,
        );
    }

    public function test_mobile_order_return_creates_pending_for_manager_approval(): void
    {
        $rep = $this->makeMobileCashierWithoutApprove(['username' => 'mobile_ret_'.uniqid()]);
        $product = \App\Models\Product::firstOrFail();
        $template = Sale::query()->where('channel', 'mobile')->firstOrFail();

        $sale = Sale::create([
            'order_num' => 97001,
            'branch_id' => $template->branch_id,
            'organization_id' => $template->organization_id,
            'channel' => 'mobile',
            'cashier_id' => $rep->id,
            'customer_num' => $template->customer_num,
            'route_id' => $template->route_id,
            'status' => 'paid',
            'total_vat' => 0,
            'order_total' => 200,
            'payment_status' => 'paid',
            'amount_paid' => 200,
            'stock_balanced' => 1,
        ]);

        \App\Models\SaleItem::create([
            'sale_id' => $sale->id,
            'product_code' => $product->product_code,
            'line_no' => 1,
            'item_code' => '1',
            'quantity' => 2,
            'uom' => $product->uom,
            'selling_price' => 100,
            'discount_given' => 0,
            'product_vat' => 0,
            'amount' => 200,
            'on_wholesale_retail' => 0,
        ]);

        $token = $this->loginMobile($rep);

        $this->withToken($token)
            ->postJson("/api/v1/mobile/orders/{$sale->id}/returns", [
                'reason' => 'Customer Rejected',
                'full_order' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('sale_id', $sale->id);

        $this->assertDatabaseHas('customer_returns', [
            'sale_id' => $sale->id,
            'status' => 'pending',
            'returned_by' => $rep->id,
        ]);
    }

    public function test_centrix_as_mobile_can_return_orders_without_field_mobile_module(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $organization = \App\Models\Organization::findOrFail($admin->organization_id);
        $modules = $organization->enabled_modules ?? [];
        $modules['sales.mobile'] = false;
        $modules['sales.backend'] = true;
        $organization->update(['enabled_modules' => $modules]);
        app(\App\Services\Platform\OrganizationLicenseService::class)
            ->forgetResolvedLicense((int) $organization->id);

        $role = \App\Models\Role::query()->create([
            'role_name' => 'AS Return Operator '.uniqid(),
            'organization_id' => $organization->id,
            'scope' => 'org',
            'is_active' => true,
        ]);
        $permissionId = DB::table('permissions')
            ->where('permission_code', 'centrix_as_mobile.app.access')
            ->value('id');
        $this->assertNotNull($permissionId);
        DB::table('role_permissions')->insert([
            'role_id' => $role->id,
            'permission_id' => (int) $permissionId,
        ]);

        $operator = $this->makeMobileUser([
            'username' => 'as_return_'.uniqid(),
            'role_id' => $role->id,
            'is_admin' => false,
            'access_scope' => 'org',
            'login_channels' => ['centrix_as_mobile'],
        ]);
        $issued = $operator->createToken('AS_RETURN_TEST', ['*']);
        $issued->accessToken->forceFill([
            'organization_id' => $organization->id,
            'login_channel' => 'centrix_as_mobile',
        ])->save();

        $product = \App\Models\Product::firstOrFail();
        $template = Sale::query()->where('channel', 'mobile')->firstOrFail();
        $sale = Sale::create([
            'order_num' => random_int(97000, 97999),
            'branch_id' => $template->branch_id,
            'organization_id' => $template->organization_id,
            'channel' => 'mobile',
            'cashier_id' => $operator->id,
            'customer_num' => $template->customer_num,
            'route_id' => $template->route_id,
            'status' => 'paid',
            'total_vat' => 0,
            'order_total' => 100,
            'payment_status' => 'paid',
            'amount_paid' => 100,
            'stock_balanced' => 1,
        ]);
        \App\Models\SaleItem::create([
            'sale_id' => $sale->id,
            'product_code' => $product->product_code,
            'line_no' => 1,
            'item_code' => '1',
            'quantity' => 1,
            'uom' => $product->uom,
            'selling_price' => 100,
            'discount_given' => 0,
            'product_vat' => 0,
            'amount' => 100,
            'on_wholesale_retail' => 0,
        ]);

        $this->withToken($issued->plainTextToken)
            ->postJson("/api/v1/mobile/orders/{$sale->id}/returns", [
                'reason' => 'AS Mobile return',
                'full_order' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('sale_id', $sale->id);
    }

    public function test_mobile_past_sales_return_can_target_another_cashiers_order(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $otherRep = $this->makeMobileCashierWithoutApprove([
            'username' => 'mobile_return_other_'.uniqid(),
        ]);
        $product = \App\Models\Product::firstOrFail();
        $template = Sale::query()->where('channel', 'mobile')->firstOrFail();
        $sale = Sale::create([
            'order_num' => 97001 + random_int(1, 10000),
            'branch_id' => $template->branch_id,
            'organization_id' => $template->organization_id,
            'channel' => 'mobile',
            'cashier_id' => $otherRep->id,
            'customer_num' => $template->customer_num,
            'route_id' => $template->route_id,
            'status' => 'paid',
            'total_vat' => 0,
            'order_total' => 100,
            'payment_status' => 'paid',
            'amount_paid' => 100,
            'stock_balanced' => 1,
        ]);

        \App\Models\SaleItem::create([
            'sale_id' => $sale->id,
            'product_code' => $product->product_code,
            'line_no' => 1,
            'item_code' => '1',
            'quantity' => 1,
            'uom' => $product->uom,
            'selling_price' => 100,
            'discount_given' => 0,
            'product_vat' => 0,
            'amount' => 100,
            'on_wholesale_retail' => 0,
        ]);

        $this->withToken($this->loginMobile($admin))
            ->postJson("/api/v1/mobile/orders/{$sale->id}/returns", [
                'reason' => 'Past sales return',
                'full_order' => true,
                'all_channels' => true,
                'all_cashiers' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('sale_id', $sale->id);
    }

    public function test_mobile_order_return_stays_pending_for_org_admin_using_rep_app(): void
    {
        $admin = $this->makeMobileUser([
            'username' => 'mobile_ret_admin_'.uniqid(),
            'is_admin' => true,
            'login_channels' => ['mobile', 'centrix_as_mobile'],
        ]);
        $product = \App\Models\Product::firstOrFail();
        $template = Sale::query()->where('channel', 'mobile')->firstOrFail();

        $sale = Sale::create([
            'order_num' => 97051 + random_int(1, 4000),
            'branch_id' => $template->branch_id,
            'organization_id' => $template->organization_id,
            'channel' => 'mobile',
            'cashier_id' => $admin->id,
            'customer_num' => $template->customer_num,
            'route_id' => $template->route_id,
            'status' => 'paid',
            'total_vat' => 0,
            'order_total' => 200,
            'payment_status' => 'paid',
            'amount_paid' => 200,
            'stock_balanced' => 1,
        ]);

        \App\Models\SaleItem::create([
            'sale_id' => $sale->id,
            'product_code' => $product->product_code,
            'line_no' => 1,
            'item_code' => '1',
            'quantity' => 2,
            'uom' => $product->uom,
            'selling_price' => 100,
            'discount_given' => 0,
            'product_vat' => 0,
            'amount' => 200,
            'on_wholesale_retail' => 0,
        ]);

        $token = $this->loginMobile($admin);

        $this->withToken($token)
            ->postJson("/api/v1/mobile/orders/{$sale->id}/returns", [
                'reason' => 'Admin self-return',
                'full_order' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('sale_id', $sale->id);

        $this->assertDatabaseHas('customer_returns', [
            'sale_id' => $sale->id,
            'status' => 'pending',
            'returned_by' => $admin->id,
        ]);
    }

    public function test_approved_return_updates_todays_order_list_and_dashboard_totals(): void
    {
        $rep = $this->makeMobileCashierWithoutApprove(['username' => 'mobile_ret_tot_'.uniqid()]);
        $product = \App\Models\Product::firstOrFail();
        $template = Sale::query()->where('channel', 'mobile')->firstOrFail();
        $today = now()->toDateString();

        $sale = Sale::create([
            'order_num' => 97101 + random_int(1, 8000),
            'branch_id' => $template->branch_id,
            'organization_id' => $template->organization_id,
            'channel' => 'mobile',
            'cashier_id' => $rep->id,
            'customer_num' => $template->customer_num,
            'route_id' => $template->route_id,
            'status' => 'paid',
            'total_vat' => 0,
            'order_total' => 200,
            'payment_status' => 'paid',
            'amount_paid' => 200,
            'stock_balanced' => 1,
        ]);

        \App\Models\SaleItem::create([
            'sale_id' => $sale->id,
            'product_code' => $product->product_code,
            'line_no' => 1,
            'item_code' => '1',
            'quantity' => 2,
            'uom' => $product->uom,
            'selling_price' => 100,
            'discount_given' => 0,
            'product_vat' => 0,
            'amount' => 200,
            'on_wholesale_retail' => 0,
        ]);

        $token = $this->loginMobile($rep);

        $warmed = $this->withToken($token)
            ->getJson('/api/v1/mobile/orders?from_date='.$today.'&to_date='.$today)
            ->assertOk();
        $this->assertEqualsWithDelta(200.0, (float) $warmed->json('meta.summary.order_total'), 0.001);
        $listedSale = collect($warmed->json('data'))->firstWhere('id', $sale->id);
        $this->assertNotNull($listedSale);
        $this->assertSame(1, (int) $listedSale['item_count']);

        $created = $this->withToken($token)
            ->postJson("/api/v1/mobile/orders/{$sale->id}/returns", [
                'reason' => 'Partial return',
                'lines' => [
                    [
                        'product_code' => $product->product_code,
                        'return_qty' => 1,
                        'unit_price' => 100,
                        'amount' => 100,
                    ],
                ],
            ])
            ->assertCreated()
            ->json();

        $this->assertSame('pending', $created['status']);
        $this->assertEqualsWithDelta(
            200.0,
            (float) $this->withToken($token)->getJson('/api/v1/mobile/orders')->json('meta.summary.order_total'),
            0.001,
        );

        $admin = User::where('username', 'admin')->firstOrFail();
        $return = \App\Models\CustomerReturn::query()->findOrFail($created['id']);
        $approved = app(\App\Services\Sales\CustomerReturnService::class)->approve($return, $admin);
        $this->assertSame('approved', $approved->status);

        $afterList = $this->withToken($token)
            ->getJson('/api/v1/mobile/orders?from_date='.$today.'&to_date='.$today)
            ->assertOk();
        $this->assertEqualsWithDelta(100.0, (float) $afterList->json('meta.summary.order_total'), 0.001);

        $dashboard = $this->withToken($token)
            ->getJson('/api/v1/mobile/dashboard')
            ->assertOk()
            ->json('summary');
        $this->assertEqualsWithDelta(100.0, (float) $dashboard['orderTotals'], 0.001);
    }

    public function test_mobile_order_partial_payment_reduces_balance_due(): void
    {
        $rep = $this->makeMobileUser(['username' => 'mobile_pay_'.uniqid()]);
        $this->setMobileCheckoutMode($rep, MobileCheckoutSettings::MODE_PAYMENT);
        $template = Sale::query()->where('channel', 'mobile')->firstOrFail();
        $method = \App\Models\PaymentMethod::query()
            ->where('organization_id', $rep->organization_id)
            ->where('is_active', 1)
            ->firstOrFail();

        $org = $rep->organization()->firstOrFail();
        $settings = $org->module_settings ?? [];
        $settings['sales'] = array_merge($settings['sales'] ?? [], [
            'allow_credit_pay_now' => true,
        ]);
        $org->update(['module_settings' => $settings]);

        $sale = Sale::create([
            'order_num' => 97002,
            'branch_id' => $template->branch_id,
            'organization_id' => $template->organization_id,
            'channel' => 'mobile',
            'cashier_id' => $rep->id,
            'customer_num' => $template->customer_num,
            'route_id' => $template->route_id,
            'status' => 'unpaid',
            'total_vat' => 0,
            'order_total' => 1000,
            'payment_status' => 'unpaid',
            'amount_paid' => 0,
            'is_credit_sale' => 1,
            'stock_balanced' => 1,
        ]);

        $token = $this->loginMobile($rep);

        $this->withToken($token)
            ->getJson("/api/v1/mobile/orders/{$sale->id}")
            ->assertOk()
            ->assertJsonPath('can_collect_payment', true)
            ->assertJsonPath('can_collect_partial_payment', true)
            ->assertJsonPath('balance_due', 1000);

        $this->withToken($token)
            ->postJson("/api/v1/mobile/orders/{$sale->id}/payments", [
                'payment_method_id' => $method->id,
                'amount' => 400,
            ])
            ->assertOk()
            ->assertJsonPath('amount_paid', 400)
            ->assertJsonPath('balance_due', 600)
            ->assertJsonPath('payment_status', 'partial');

        $orders = $this->withToken($token)
            ->getJson('/api/v1/mobile/orders?payment_status=partial')
            ->assertOk()
            ->json('data');
        $partialOrder = collect($orders)->firstWhere('id', $sale->id);
        $this->assertNotNull($partialOrder);
        $this->assertEqualsWithDelta(400.0, (float) $partialOrder['amount_paid'], 0.001);
        $this->assertEqualsWithDelta(600.0, (float) $partialOrder['balance_due'], 0.001);
    }

    public function test_mobile_order_overpayment_becomes_reusable_customer_credit(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $template = Sale::query()->where('organization_id', $admin->organization_id)->firstOrFail();
        $customer = \App\Models\Customer::query()
            ->where('organization_id', $admin->organization_id)
            ->whereNull('deleted_at')
            ->firstOrFail();
        $method = \App\Models\PaymentMethod::query()
            ->where('organization_id', $admin->organization_id)
            ->where('is_active', 1)
            ->firstOrFail();
        $organization = $admin->organization()->firstOrFail();
        $settings = $organization->module_settings ?? [];
        $settings['sales'] = array_merge($settings['sales'] ?? [], [
            'allow_credit_pay_now' => true,
            'allow_debtors_overpayment' => false,
        ]);
        $organization->update(['module_settings' => $settings]);
        $issued = $admin->createToken('AS_ACCOUNT_CREDIT_TEST', ['*']);
        $issued->accessToken->forceFill([
            'organization_id' => $organization->id,
            'login_channel' => 'centrix_as_mobile',
        ])->save();

        $makeSale = function (int $orderNum) use ($template, $admin, $customer): Sale {
            return Sale::create([
                'order_num' => $orderNum,
                'branch_id' => $template->branch_id,
                'organization_id' => $template->organization_id,
                'channel' => 'pos',
                'cashier_id' => $admin->id,
                'customer_num' => $customer->customer_num,
                'route_id' => $template->route_id,
                'status' => 'unpaid',
                'total_vat' => 0,
                'order_total' => 1000,
                'payment_status' => 'unpaid',
                'amount_paid' => 0,
                'is_credit_sale' => 1,
                'stock_balanced' => 1,
            ]);
        };

        $statementUrl = "/api/v1/reports/customers/{$customer->customer_num}/statement";
        $statementQuery = '?from_date='.now()->toDateString().'&to_date='.now()->toDateString();
        $statementBefore = $this->withToken($issued->plainTextToken)
            ->getJson($statementUrl.$statementQuery)
            ->assertOk()
            ->json();
        $firstSale = $makeSale(97003);
        $token = $issued->plainTextToken;

        $this->withToken($token)
            ->postJson("/api/v1/mobile/orders/{$firstSale->id}/payments", [
                'payment_method_id' => $method->id,
                'amount' => 1500,
                'all_channels' => true,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['amount']);

        $this->withToken($token)
            ->postJson("/api/v1/mobile/orders/{$firstSale->id}/payments", [
                'payment_method_id' => $method->id,
                'amount' => 1500,
                'store_overpayment_as_credit' => true,
                'all_channels' => true,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['store_overpayment_as_credit']);

        $settings = $organization->fresh()->module_settings ?? [];
        $settings['sales'] = array_merge($settings['sales'] ?? [], [
            'allow_debtors_overpayment' => true,
        ]);
        $organization->update(['module_settings' => $settings]);

        $this->withToken($token)
            ->postJson("/api/v1/mobile/orders/{$firstSale->id}/payments", [
                'payment_method_id' => $method->id,
                'amount' => 1500,
                'store_overpayment_as_credit' => true,
                'all_channels' => true,
            ])
            ->assertOk()
            ->assertJsonPath('amount_paid', 1000)
            ->assertJsonPath('payment_status', 'paid');

        $this->assertDatabaseHas('customer_invoice_payments', [
            'customer_num' => $customer->customer_num,
            'customer_invoice_id' => \App\Models\CustomerInvoice::query()
                ->where('sale_id', $firstSale->id)
                ->value('id'),
            'amount_paid' => 1000,
            'is_account_credit_application' => 0,
        ]);
        $this->withToken($token)
            ->getJson("/api/v1/customers/{$customer->customer_num}/account-credit")
            ->assertOk()
            ->assertJsonPath('available_credit_balance', 500);

        $secondSale = $makeSale(97004);
        $this->withToken($token)
            ->postJson("/api/v1/mobile/orders/{$secondSale->id}/payments", [
                'payment_method_id' => $method->id,
                'amount' => 500,
                'apply_customer_credit' => true,
                'all_channels' => true,
            ])
            ->assertOk()
            ->assertJsonPath('amount_paid', 1000)
            ->assertJsonPath('payment_status', 'paid');

        $this->assertDatabaseHas('customer_invoice_payments', [
            'customer_invoice_id' => \App\Models\CustomerInvoice::query()
                ->where('sale_id', $secondSale->id)
                ->value('id'),
            'amount_paid' => 500,
            'is_account_credit_application' => 1,
        ]);
        $this->withToken($token)
            ->getJson("/api/v1/customers/{$customer->customer_num}/account-credit")
            ->assertOk()
            ->assertJsonPath('available_credit_balance', 0);

        $statement = $this->withToken($token)
            ->getJson($statementUrl.$statementQuery)
            ->assertOk()
            ->json();
        $summary = $statement['summary'];
        $expectedPeriodBalance = (float) $summary['opening_balance']
            + (float) $summary['total_invoiced']
            - (float) $summary['total_credits']
            - (float) $summary['total_paid']
            - (float) $summary['account_credit_payments']
            - (float) $summary['account_credits_received']
            + (float) $summary['account_credits_applied'];
        $this->assertEqualsWithDelta(
            $expectedPeriodBalance,
            (float) $summary['period_balance'],
            0.01,
        );
        $this->assertEqualsWithDelta(
            (float) $statementBefore['summary']['period_balance'],
            (float) $summary['period_balance'],
            0.01,
        );
    }

    public function test_centrix_as_mobile_can_collect_partial_payment_for_pos_order(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $organization = $admin->organization()->firstOrFail();
        $settings = $organization->module_settings ?? [];
        $settings['sales'] = array_merge($settings['sales'] ?? [], [
            'allow_credit_pay_now' => true,
        ]);
        $organization->update(['module_settings' => $settings]);

        $role = \App\Models\Role::query()->create([
            'role_name' => 'AS Payment Operator '.uniqid(),
            'organization_id' => $organization->id,
            'scope' => 'org',
            'is_active' => true,
        ]);
        $permissionId = DB::table('permissions')
            ->where('permission_code', 'centrix_as_mobile.app.access')
            ->value('id');
        $this->assertNotNull($permissionId);
        DB::table('role_permissions')->insert([
            'role_id' => $role->id,
            'permission_id' => (int) $permissionId,
        ]);

        $operator = $this->makeMobileUser([
            'username' => 'as_payment_'.uniqid(),
            'role_id' => $role->id,
            'is_admin' => false,
            'access_scope' => 'org',
            'assigned_route_id' => null,
            'login_channels' => ['centrix_as_mobile'],
        ]);
        $issued = $operator->createToken('AS_PAYMENT_TEST', ['*']);
        $issued->accessToken->forceFill([
            'organization_id' => $organization->id,
            'login_channel' => 'centrix_as_mobile',
        ])->save();

        $template = Sale::query()->where('channel', 'mobile')->firstOrFail();
        $sale = Sale::create([
            'order_num' => random_int(98000, 98999),
            'branch_id' => $template->branch_id,
            'organization_id' => $template->organization_id,
            'channel' => 'pos',
            'cashier_id' => $operator->id,
            'customer_num' => $template->customer_num,
            'status' => 'unpaid',
            'total_vat' => 0,
            'order_total' => 1000,
            'payment_status' => 'unpaid',
            'amount_paid' => 0,
            'is_credit_sale' => 1,
            'stock_balanced' => 1,
        ]);
        $method = \App\Models\PaymentMethod::query()
            ->where('organization_id', $operator->organization_id)
            ->where('is_active', 1)
            ->firstOrFail();

        $this->withToken($issued->plainTextToken)
            ->getJson("/api/v1/mobile/orders/{$sale->id}?all_channels=1")
            ->assertOk()
            ->assertJsonPath('can_collect_payment', true)
            ->assertJsonPath('balance_due', 1000);

        $this->withToken($issued->plainTextToken)
            ->postJson("/api/v1/mobile/orders/{$sale->id}/payments", [
                'payment_method_id' => $method->id,
                'amount' => 400,
                'all_channels' => true,
            ])
            ->assertOk()
            ->assertJsonPath('amount_paid', 400)
            ->assertJsonPath('balance_due', 600)
            ->assertJsonPath('payment_status', 'partial');

    }

    public function test_manager_can_view_and_collect_payment_for_another_cashiers_order(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        app(\App\Services\Auth\UserMobileOrderScopeService::class)
            ->syncAssignedRoutes($admin, []);
        $organization = $admin->organization()->firstOrFail();
        $settings = $organization->module_settings ?? [];
        $settings['sales'] = array_merge($settings['sales'] ?? [], [
            'allow_credit_pay_now' => true,
            'mobile_checkout_mode' => 'payment',
        ]);
        $organization->update(['module_settings' => $settings]);

        $cashier = $this->makeMobileUser([
            'username' => 'manager_scope_cashier_'.uniqid(),
        ]);
        $viewer = $this->makeMobileUser([
            'username' => 'manager_scope_viewer_'.uniqid(),
            'assigned_route_id' => $cashier->assigned_route_id,
        ]);
        $template = Sale::query()->where('channel', 'mobile')->firstOrFail();
        $sale = Sale::create([
            'order_num' => random_int(99000, 99999),
            'branch_id' => $template->branch_id,
            'organization_id' => $organization->id,
            'channel' => 'mobile',
            'cashier_id' => $cashier->id,
            'customer_num' => $template->customer_num,
            'route_id' => $cashier->assigned_route_id,
            'status' => 'unpaid',
            'total_vat' => 0,
            'order_total' => 1000,
            'payment_status' => 'unpaid',
            'amount_paid' => 0,
            'is_credit_sale' => 1,
            'stock_balanced' => 1,
        ]);
        $method = \App\Models\PaymentMethod::query()
            ->where('organization_id', $organization->id)
            ->where('is_active', 1)
            ->firstOrFail();
        $query = '?all_channels=1&all_cashiers=1';
        $cashierToken = $this->loginMobile($viewer);

        $this->withToken($cashierToken)
            ->getJson("/api/v1/mobile/orders/{$sale->id}{$query}")
            ->assertNotFound();
        $this->withToken($cashierToken)
            ->postJson("/api/v1/mobile/orders/{$sale->id}/payments", [
                'payment_method_id' => $method->id,
                'amount' => 400,
                'all_channels' => true,
                'all_cashiers' => true,
            ])
            ->assertNotFound();

        $managerToken = $admin->createToken('MANAGER_ORDER_SCOPE_TEST', ['*']);
        $managerToken->accessToken->forceFill([
            'organization_id' => $organization->id,
            'login_channel' => 'centrix_as_mobile',
        ])->save();
        $this->withToken($managerToken->plainTextToken)
            ->getJson("/api/v1/mobile/orders/{$sale->id}{$query}")
            ->assertOk()
            ->assertJsonPath('balance_due', 1000);
        $this->withToken($managerToken->plainTextToken)
            ->postJson("/api/v1/mobile/orders/{$sale->id}/payments", [
                'payment_method_id' => $method->id,
                'amount' => 400,
                'all_channels' => true,
                'all_cashiers' => true,
            ])
            ->assertOk()
            ->assertJsonPath('amount_paid', 400)
            ->assertJsonPath('balance_due', 600)
            ->assertJsonPath('payment_status', 'partial');
    }

    public function test_centrix_as_mobile_can_checkout_pos_sale_with_partial_payment(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $organization = $admin->organization()->firstOrFail();
        $settings = $organization->module_settings ?? [];
        $settings['sales'] = array_merge($settings['sales'] ?? [], [
            'allow_credit_pay_now' => true,
            'enable_shop_debtors' => true,
            'enable_credit_payment' => true,
        ]);
        $organization->update(['module_settings' => $settings]);

        $role = \App\Models\Role::query()->create([
            'role_name' => 'AS Partial Checkout '.uniqid(),
            'organization_id' => $organization->id,
            'scope' => 'org',
            'is_active' => true,
        ]);
        $permissionIds = DB::table('permissions')
            ->whereIn('permission_code', [
                'centrix_as_mobile.app.access',
                'pos.checkout.create',
            ])
            ->pluck('id')
            ->all();
        $this->assertCount(2, $permissionIds);
        foreach ($permissionIds as $permissionId) {
            DB::table('role_permissions')->insert([
                'role_id' => $role->id,
                'permission_id' => (int) $permissionId,
            ]);
        }

        $operator = $this->makeMobileUser([
            'username' => 'as_partial_checkout_'.uniqid(),
            'role_id' => $role->id,
            'is_admin' => false,
            'access_scope' => 'org',
            'assigned_route_id' => null,
            'login_channels' => ['centrix_as_mobile'],
        ]);
        $issued = $operator->createToken('AS_PARTIAL_CHECKOUT_TEST', ['*']);
        $issued->accessToken->forceFill([
            'organization_id' => $organization->id,
            'login_channel' => 'centrix_as_mobile',
        ])->save();

        $product = \App\Models\Product::firstOrFail();
        $customer = \App\Models\Customer::query()
            ->where('organization_id', $organization->id)
            ->whereNull('deleted_at')
            ->firstOrFail();
        $customer->update([
            'customer_type' => 'regular',
            'credit_limit' => 100000,
        ]);

        $cart = $this->withToken($issued->plainTextToken)
            ->postJson('/api/v1/sales/carts', [
                'channel' => 'pos',
                'order_source' => 'pos',
                'branch_id' => $operator->branch_id,
            ])
            ->assertCreated()
            ->json();
        $this->withToken($issued->plainTextToken)
            ->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
                'product_code' => $product->product_code,
                'quantity' => 1,
                'unit_price' => 3000,
                'on_wholesale_retail' => 0,
            ])
            ->assertCreated();
        \App\Models\CartLine::query()
            ->where('cart_id', $cart['id'])
            ->update(['amount' => 3000, 'product_vat' => 0]);

        $sale = $this->withToken($issued->plainTextToken)
            ->postJson("/api/v1/sales/carts/{$cart['id']}/checkout", [
                'status' => 'completed',
                'customer_num' => $customer->customer_num,
                'customer_phone' => '+254712345678',
                'payment_method_code' => 'CASH',
                'payment_splits' => [
                    ['method_code' => 'CASH', 'amount' => 2000],
                ],
                'pay_now' => 2000,
                'amount_tendered' => 2000,
                'till_amount_due' => 2000,
                'is_credit_sale' => true,
                'allow_partial_payment' => true,
                'sales_workspace' => 'centrix_as_mobile',
            ])
            ->assertCreated()
            ->assertJsonPath('order_total', 3000)
            ->assertJsonPath('amount_paid', '2000.00')
            ->assertJsonPath('payment_status', 'partial')
            ->assertJsonPath('customer_phone', '+254712345678')
            ->json();

        $this->assertDatabaseHas('sales', [
            'id' => $sale['id'],
            'is_credit_sale' => 1,
            'amount_paid' => 2000,
        ]);
        $this->assertSame(
            '+254712345678',
            data_get(\App\Models\Sale::findOrFail($sale['id'])->fulfillment_meta, 'customer_phone_override'),
        );
    }

    public function test_field_mobile_cannot_collect_payment_for_pos_order(): void
    {
        $rep = $this->makeMobileUser([
            'username' => 'field_pos_block_'.uniqid(),
            'assigned_route_id' => null,
        ]);
        $template = Sale::query()->where('channel', 'mobile')->firstOrFail();
        $sale = Sale::create([
            'order_num' => random_int(99000, 99999),
            'branch_id' => $template->branch_id,
            'organization_id' => $template->organization_id,
            'channel' => 'pos',
            'cashier_id' => $rep->id,
            'customer_num' => $template->customer_num,
            'status' => 'unpaid',
            'total_vat' => 0,
            'order_total' => 1000,
            'payment_status' => 'unpaid',
            'amount_paid' => 0,
            'is_credit_sale' => 1,
            'stock_balanced' => 1,
        ]);
        $method = \App\Models\PaymentMethod::query()
            ->where('organization_id', $rep->organization_id)
            ->where('is_active', 1)
            ->firstOrFail();
        $org = $rep->organization()->firstOrFail();
        $settings = $org->module_settings ?? [];
        $settings['sales'] = array_merge($settings['sales'] ?? [], [
            'allow_credit_pay_now' => true,
        ]);
        $org->update(['module_settings' => $settings]);
        $token = $this->loginMobile($rep);

        $this->withToken($token)
            ->getJson("/api/v1/mobile/orders/{$sale->id}?all_channels=1")
            ->assertOk()
            ->assertJsonPath('can_collect_payment', false)
            ->assertJsonPath('can_collect_partial_payment', false);

        $this->withToken($token)
            ->postJson("/api/v1/mobile/orders/{$sale->id}/payments", [
                'payment_method_id' => $method->id,
                'amount' => 400,
                'all_channels' => true,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['sale_id']);
    }

    public function test_mobile_collect_payment_hidden_when_checkout_is_save_only(): void
    {
        $rep = $this->makeMobileUser(['username' => 'mobile_save_only_'.uniqid()]);
        $this->setMobileCheckoutMode($rep, MobileCheckoutSettings::MODE_SAVE_ONLY);
        $template = Sale::query()->where('channel', 'mobile')->firstOrFail();
        $method = \App\Models\PaymentMethod::query()
            ->where('organization_id', $rep->organization_id)
            ->where('is_active', 1)
            ->firstOrFail();

        $sale = Sale::create([
            'order_num' => 97003,
            'branch_id' => $template->branch_id,
            'organization_id' => $template->organization_id,
            'channel' => 'mobile',
            'cashier_id' => $rep->id,
            'customer_num' => $template->customer_num,
            'route_id' => $template->route_id,
            'status' => 'unpaid',
            'total_vat' => 0,
            'order_total' => 1000,
            'payment_status' => 'unpaid',
            'amount_paid' => 0,
            'is_credit_sale' => 1,
            'stock_balanced' => 1,
        ]);

        $token = $this->loginMobile($rep);

        $this->withToken($token)
            ->getJson("/api/v1/mobile/orders/{$sale->id}")
            ->assertOk()
            ->assertJsonPath('can_collect_payment', false);

        $this->withToken($token)
            ->postJson("/api/v1/mobile/orders/{$sale->id}/payments", [
                'payment_method_id' => $method->id,
                'amount' => 400,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['sale_id']);
    }

    protected function loginMobile(User $user): string
    {
        $response = $this->postJson('/api/v1/auth/login', [
            'company_code' => 'DEMO',
            'username' => $user->username,
            'password' => 'password',
            'client_id' => 'MOBILE_TEST_'.uniqid(),
            'login_channel' => 'mobile',
        ])->assertOk();
        $token = $response->json('token');

        if ($response->json('must_change_pin')) {
            $this->withToken($token)
                ->postJson('/api/v1/auth/set-required-pin', [
                    'pin' => '1234',
                    'pin_confirmation' => '1234',
                ])
                ->assertOk();
        }

        return $token;
    }

    /** @param list<string> $permissionCodes */
    protected function grantRolePermissions(User $user, array $permissionCodes): void
    {
        \App\Services\Erp\PermissionMatrixService::ensure();

        $role = \App\Models\Role::query()->create([
            'role_name' => 'Mobile Test Role '.uniqid(),
            'organization_id' => $user->organization_id,
            'scope' => 'org',
            'is_active' => true,
        ]);
        $permissionIds = DB::table('permissions')
            ->whereIn('permission_code', $permissionCodes)
            ->pluck('id')
            ->all();
        $this->assertCount(count($permissionCodes), $permissionIds);

        foreach ($permissionIds as $permissionId) {
            DB::table('role_permissions')->insertOrIgnore([
                'role_id' => $role->id,
                'permission_id' => (int) $permissionId,
            ]);
        }

        $user->update(['role_id' => $role->id]);
    }
}
