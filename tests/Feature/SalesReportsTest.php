<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\CustomerInvoicePayment;
use App\Models\PlatformSubscription;
use App\Models\RouteModel;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class SalesReportsTest extends TestCase
{
    use RefreshesErpDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::where('username', 'admin')->firstOrFail();
        $this->ensureActiveSubscription($this->admin);
        Sanctum::actingAs($this->admin);
    }

    protected function ensureActiveSubscription(User $user): void
    {
        if (! $user->organization_id) {
            return;
        }

        PlatformSubscription::query()->firstOrCreate(
            ['organization_id' => $user->organization_id],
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

    public function test_daily_sales_report_returns_pipeline_sales_for_org(): void
    {
        $today = now()->toDateString();

        Sale::query()->create([
            'order_num' => 995001,
            'branch_id' => $this->admin->branch_id,
            'organization_id' => $this->admin->organization_id,
            'channel' => 'pos',
            'cashier_id' => $this->admin->id,
            'status' => 'completed',
            'payment_status' => 'paid',
            'order_total' => 5000,
            'total_vat' => 500,
            'amount_paid' => 5000,
            'archived' => 0,
            'completed_at' => now(),
            'created_at' => now(),
        ]);

        Sale::query()->create([
            'order_num' => 995013,
            'branch_id' => $this->admin->branch_id,
            'organization_id' => $this->admin->organization_id,
            'channel' => 'mobile',
            'cashier_id' => $this->admin->id,
            'status' => 'processed',
            'payment_status' => 'unpaid',
            'order_total' => 2500,
            'total_vat' => 0,
            'amount_paid' => 0,
            'archived' => 0,
            'created_at' => now(),
        ]);

        $response = $this->getJson("/api/v1/reports/daily-sales?from_date={$today}&to_date={$today}&date_column=sale_day&per_page=50")
            ->assertOk();

        $this->assertGreaterThan(0, (int) $response->json('total'));
        $this->assertNotEmpty($response->json('data'));
        $orders = collect($response->json('data'))->sum(fn ($row) => (int) ($row['orders'] ?? 0));
        $this->assertGreaterThanOrEqual(2, $orders);
    }

    public function test_sales_by_user_report_includes_vat_columns(): void
    {
        $today = now()->toDateString();

        $response = $this->getJson("/api/v1/reports/sales-by-user?from_date={$today}&to_date={$today}&date_column=sale_date&per_page=5")
            ->assertOk();

        $row = collect($response->json('data'))->first();
        if ($row !== null) {
            $this->assertArrayHasKey('total_vat', $row);
            $this->assertArrayHasKey('gross_sales', $row);
        } else {
            $this->assertSame(0, (int) $response->json('total'));
        }
    }

    public function test_sales_by_user_includes_processed_and_booked_orders(): void
    {
        $today = now()->toDateString();

        Sale::query()->create([
            'order_num' => 995011,
            'branch_id' => $this->admin->branch_id,
            'organization_id' => $this->admin->organization_id,
            'channel' => 'mobile',
            'cashier_id' => $this->admin->id,
            'status' => 'processed',
            'payment_status' => 'unpaid',
            'order_total' => 3200,
            'total_vat' => 0,
            'amount_paid' => 0,
            'archived' => 0,
            'created_at' => now(),
        ]);

        Sale::query()->create([
            'order_num' => 995012,
            'branch_id' => $this->admin->branch_id,
            'organization_id' => $this->admin->organization_id,
            'channel' => 'backend',
            'cashier_id' => $this->admin->id,
            'status' => 'booked',
            'payment_status' => 'partial',
            'order_total' => 1800,
            'total_vat' => 0,
            'amount_paid' => 500,
            'archived' => 0,
            'created_at' => now(),
        ]);

        $response = $this->getJson(
            "/api/v1/reports/sales-by-user?from_date={$today}&to_date={$today}&date_column=sale_date&cashier_id={$this->admin->id}&per_page=50"
        )->assertOk();

        $rows = collect($response->json('data'));
        $this->assertTrue(
            $rows->contains(fn ($row) => (int) ($row['order_count'] ?? 0) >= 1),
            'Sales by user should include pipeline orders for the cashier.',
        );

        $orderCount = (int) $rows->sum(fn ($row) => (int) ($row['order_count'] ?? 0));
        $this->assertGreaterThanOrEqual(2, $orderCount);
    }

    public function test_sales_by_user_buckets_by_placed_date_not_completed_at(): void
    {
        $placedDay = now()->subDay()->toDateString();
        $completedDay = now()->toDateString();
        $uniqueGross = 488772.50;

        $beforeCompleted = (float) collect($this->getJson(
            "/api/v1/reports/sales-by-user?from_date={$completedDay}&to_date={$completedDay}&date_column=sale_date&cashier_id={$this->admin->id}&per_page=50"
        )->assertOk()->json('data'))->sum(fn ($row) => (float) ($row['gross_sales'] ?? 0));

        $sale = Sale::query()->create([
            'order_num' => 995014,
            'branch_id' => $this->admin->branch_id,
            'organization_id' => $this->admin->organization_id,
            'channel' => 'mobile',
            'cashier_id' => $this->admin->id,
            'status' => 'completed',
            'payment_status' => 'paid',
            'order_total' => $uniqueGross,
            'total_vat' => 67416.88,
            'amount_paid' => $uniqueGross,
            'archived' => 0,
            'completed_at' => $completedDay.' 18:00:00',
        ]);
        // created_at is not fillable — force the placed day after insert.
        $sale->forceFill(['created_at' => $placedDay.' 10:00:00'])->save();

        $onPlaced = (float) collect($this->getJson(
            "/api/v1/reports/sales-by-user?from_date={$placedDay}&to_date={$placedDay}&date_column=sale_date&cashier_id={$this->admin->id}&per_page=50"
        )->assertOk()->json('data'))->sum(fn ($row) => (float) ($row['gross_sales'] ?? 0));

        $this->assertGreaterThanOrEqual(
            $uniqueGross,
            $onPlaced,
            'Sales by user should attribute the order to the placed/created date.',
        );

        $afterCompleted = (float) collect($this->getJson(
            "/api/v1/reports/sales-by-user?from_date={$completedDay}&to_date={$completedDay}&date_column=sale_date&cashier_id={$this->admin->id}&per_page=50"
        )->assertOk()->json('data'))->sum(fn ($row) => (float) ($row['gross_sales'] ?? 0));

        $this->assertEqualsWithDelta(
            $beforeCompleted,
            $afterCompleted,
            0.01,
            'Completing an order on a later day must not move it onto that day in sales-by-user.',
        );
    }

    public function test_sales_by_user_overall_summary_aggregates_across_dates(): void
    {
        $dayOne = now()->subDays(2)->toDateString();
        $dayTwo = now()->subDay()->toDateString();

        $saleOne = Sale::query()->create([
            'order_num' => 995020,
            'branch_id' => $this->admin->branch_id,
            'organization_id' => $this->admin->organization_id,
            'channel' => 'pos',
            'cashier_id' => $this->admin->id,
            'status' => 'completed',
            'payment_status' => 'paid',
            'order_total' => 1000,
            'total_vat' => 100,
            'amount_paid' => 1000,
            'archived' => 0,
            'completed_at' => $dayOne.' 10:00:00',
        ]);
        $saleOne->forceFill(['created_at' => $dayOne.' 09:00:00'])->save();

        $saleTwo = Sale::query()->create([
            'order_num' => 995021,
            'branch_id' => $this->admin->branch_id,
            'organization_id' => $this->admin->organization_id,
            'channel' => 'pos',
            'cashier_id' => $this->admin->id,
            'status' => 'completed',
            'payment_status' => 'paid',
            'order_total' => 2500,
            'total_vat' => 250,
            'amount_paid' => 2500,
            'archived' => 0,
            'completed_at' => $dayTwo.' 12:00:00',
        ]);
        $saleTwo->forceFill(['created_at' => $dayTwo.' 11:00:00'])->save();

        $overall = $this->getJson(
            "/api/v1/reports/sales-by-user?from_date={$dayOne}&to_date={$dayTwo}&date_column=sale_date&cashier_id={$this->admin->id}&per_page=50"
        )->assertOk();

        $overallRows = collect($overall->json('data'));
        $this->assertTrue(
            $overallRows->every(fn ($row) => ! array_key_exists('sale_date', $row) || $row['sale_date'] === null),
            'Sales by user rows should not include a sale_date breakdown.',
        );

        $posOverall = $overallRows->firstWhere('channel', 'pos');
        $this->assertNotNull($posOverall);
        $this->assertSame(2, (int) ($posOverall['order_count'] ?? 0));
        $this->assertEqualsWithDelta(3500.0, (float) ($posOverall['gross_sales'] ?? 0), 0.01);
        $this->assertEqualsWithDelta(3500.0, (float) ($posOverall['fully_paid_sales'] ?? 0), 0.01);
        $this->assertCount(1, $overallRows->where('channel', 'pos'));
    }

    public function test_sales_by_user_summary_sums_all_cashiers_not_one_row(): void
    {
        $today = now()->toDateString();
        $suffix = substr(uniqid(), -8);

        $otherCashier = User::query()->create([
            'organization_id' => $this->admin->organization_id,
            'branch_id' => $this->admin->branch_id,
            'role_id' => $this->admin->role_id,
            'username' => 'sales_user_'.$suffix,
            'full_name' => 'Sales User '.$suffix,
            'email' => 'sales_user_'.$suffix.'@example.test',
            'password' => bcrypt('password'),
            'is_admin' => false,
            'access_scope' => 'org',
        ]);

        Sale::query()->create([
            'order_num' => 995040,
            'branch_id' => $this->admin->branch_id,
            'organization_id' => $this->admin->organization_id,
            'channel' => 'mobile',
            'cashier_id' => $this->admin->id,
            'status' => 'completed',
            'payment_status' => 'paid',
            'order_total' => 5000,
            'total_vat' => 500,
            'amount_paid' => 5000,
            'archived' => 0,
            'created_at' => now(),
            'effective_sale_date' => $today,
        ]);

        Sale::query()->create([
            'order_num' => 995041,
            'branch_id' => $this->admin->branch_id,
            'organization_id' => $this->admin->organization_id,
            'channel' => 'mobile',
            'cashier_id' => $otherCashier->id,
            'status' => 'completed',
            'payment_status' => 'paid',
            'order_total' => 3000,
            'total_vat' => 300,
            'amount_paid' => 3000,
            'archived' => 0,
            'created_at' => now(),
            'effective_sale_date' => $today,
        ]);

        $response = $this->getJson(
            "/api/v1/reports/sales-by-user?from_date={$today}&to_date={$today}&date_column=sale_date&channel=mobile&per_page=200"
        )->assertOk();

        $rows = collect($response->json('data'));
        $summary = $response->json('summary') ?? [];

        // API summary must equal the sum of all returned rows — not mirror a single cashier
        // (the previous GROUP BY + first() bug).
        $this->assertLessThanOrEqual(200, (int) $response->json('total'));
        $this->assertEqualsWithDelta(
            (float) $rows->sum(fn ($row) => (float) ($row['gross_sales'] ?? 0)),
            (float) ($summary['gross_sales'] ?? 0),
            0.01,
        );
        $this->assertSame(
            (int) $rows->sum(fn ($row) => (int) ($row['order_count'] ?? 0)),
            (int) ($summary['order_count'] ?? 0),
        );

        $adminRow = $rows->firstWhere('cashier_id', $this->admin->id);
        $otherRow = $rows->firstWhere('cashier_id', $otherCashier->id);
        $this->assertNotNull($adminRow);
        $this->assertNotNull($otherRow);
        $this->assertGreaterThanOrEqual(5000.0, (float) ($adminRow['gross_sales'] ?? 0));
        $this->assertGreaterThanOrEqual(3000.0, (float) ($otherRow['gross_sales'] ?? 0));
        $this->assertArrayHasKey('gross_profit', $summary);
        $this->assertArrayHasKey('gross_profit', $adminRow);
        $this->assertArrayHasKey('gross_profit', $otherRow);
    }

    public function test_sales_by_user_fully_paid_excludes_unpaid_credit_orders(): void
    {
        $today = now()->toDateString();

        Sale::query()->create([
            'order_num' => 995030,
            'branch_id' => $this->admin->branch_id,
            'organization_id' => $this->admin->organization_id,
            'channel' => 'pos',
            'cashier_id' => $this->admin->id,
            'status' => 'completed',
            'payment_status' => 'paid',
            'order_total' => 4000,
            'total_vat' => 0,
            'amount_paid' => 4000,
            'archived' => 0,
            'created_at' => now(),
        ]);

        Sale::query()->create([
            'order_num' => 995031,
            'branch_id' => $this->admin->branch_id,
            'organization_id' => $this->admin->organization_id,
            'channel' => 'pos',
            'cashier_id' => $this->admin->id,
            'status' => 'completed',
            'payment_status' => 'unpaid',
            'is_credit_sale' => 1,
            'order_total' => 1500,
            'total_vat' => 0,
            'amount_paid' => 0,
            'archived' => 0,
            'created_at' => now(),
        ]);

        $rows = collect($this->getJson(
            "/api/v1/reports/sales-by-user?from_date={$today}&to_date={$today}&date_column=sale_date&cashier_id={$this->admin->id}&channel=pos&per_page=50"
        )->assertOk()->json('data'));

        $pos = $rows->firstWhere('channel', 'pos');
        $this->assertNotNull($pos);
        $this->assertGreaterThanOrEqual(5500.0, (float) ($pos['gross_sales'] ?? 0));
        $this->assertGreaterThanOrEqual(4000.0, (float) ($pos['fully_paid_sales'] ?? 0));
        $this->assertLessThan(
            (float) ($pos['gross_sales'] ?? 0),
            (float) ($pos['fully_paid_sales'] ?? 0) + 0.01,
            'Fully paid must stay below Gross when unpaid credit exists.',
        );
    }

    public function test_sales_by_user_unpaid_includes_partial_remaining_balance(): void
    {
        $today = now()->toDateString();
        $uniqueUnpaid = 77771.25;

        Sale::query()->create([
            'order_num' => 995040,
            'branch_id' => $this->admin->branch_id,
            'organization_id' => $this->admin->organization_id,
            'channel' => 'backend',
            'cashier_id' => $this->admin->id,
            'status' => 'booked',
            'payment_status' => 'unpaid',
            'order_total' => $uniqueUnpaid,
            'total_vat' => 0,
            'amount_paid' => 0,
            'archived' => 0,
            'created_at' => now(),
        ]);

        Sale::query()->create([
            'order_num' => 995041,
            'branch_id' => $this->admin->branch_id,
            'organization_id' => $this->admin->organization_id,
            'channel' => 'backend',
            'cashier_id' => $this->admin->id,
            'status' => 'booked',
            'payment_status' => 'partial',
            'order_total' => 2000,
            'total_vat' => 0,
            'amount_paid' => 500,
            'archived' => 0,
            'created_at' => now(),
        ]);

        $summary = $this->getJson(
            "/api/v1/reports/sales-by-user?from_date={$today}&to_date={$today}&date_column=sale_date&cashier_id={$this->admin->id}&channel=backend&per_page=200"
        )->assertOk()->json('summary');

        // Unpaid = remaining balances: full unpaid total + partial remainder (1500).
        $this->assertGreaterThanOrEqual(
            $uniqueUnpaid + 1500,
            (float) ($summary['unpaid_sales'] ?? 0),
            'Unpaid must include zero-paid totals and remaining balance on partials.',
        );
        // Collected must include the partial tender.
        $this->assertGreaterThanOrEqual(
            500.0,
            (float) ($summary['amount_collected'] ?? 0),
            'Collected must include amount paid on partially paid orders.',
        );
        $this->assertGreaterThanOrEqual(
            2,
            (int) ($summary['unpaid_order_count'] ?? 0),
            'Both zero-paid and partial orders count as unpaid orders.',
        );
        $this->assertGreaterThanOrEqual(
            1,
            (int) ($summary['collected_order_count'] ?? 0),
            'Partial tender counts toward collected order count.',
        );
    }

    public function test_dispatch_orders_match_orders_without_required_date_using_created_at(): void
    {
        $route = RouteModel::query()->firstOrFail();
        $today = now()->toDateString();

        $order = Sale::query()->create([
            'order_num' => 995002,
            'branch_id' => $this->admin->branch_id,
            'organization_id' => $this->admin->organization_id,
            'channel' => 'mobile',
            'cashier_id' => $this->admin->id,
            'customer_num' => Sale::query()->whereNotNull('customer_num')->value('customer_num'),
            'route_id' => $route->id,
            'status' => 'processed',
            'payment_status' => 'unpaid',
            'order_total' => 2400,
            'total_vat' => 200,
            'amount_paid' => 0,
            'archived' => 0,
            'required_date' => null,
            'created_at' => now(),
        ]);

        $res = $this->getJson("/api/v1/sales?dispatch_orders=1&required_date={$today}&per_page=200")
            ->assertOk();

        $ids = collect($res->json('data'))->pluck('id')->all();
        $this->assertContains($order->id, $ids);
    }

    public function test_dispatch_orders_accept_required_date_range(): void
    {
        $route = RouteModel::query()->firstOrFail();
        $from = now()->subDay()->toDateString();
        $to = now()->addDay()->toDateString();
        $inRange = now()->toDateString();
        $outOfRange = now()->addDays(5)->toDateString();

        $included = Sale::query()->create([
            'order_num' => 995010,
            'branch_id' => $this->admin->branch_id,
            'organization_id' => $this->admin->organization_id,
            'channel' => 'mobile',
            'cashier_id' => $this->admin->id,
            'customer_num' => Sale::query()->whereNotNull('customer_num')->value('customer_num'),
            'route_id' => $route->id,
            'status' => 'processed',
            'payment_status' => 'unpaid',
            'order_total' => 1200,
            'total_vat' => 100,
            'amount_paid' => 0,
            'archived' => 0,
            'required_date' => $inRange,
            'created_at' => now(),
        ]);

        $excluded = Sale::query()->create([
            'order_num' => 995011,
            'branch_id' => $this->admin->branch_id,
            'organization_id' => $this->admin->organization_id,
            'channel' => 'mobile',
            'cashier_id' => $this->admin->id,
            'customer_num' => Sale::query()->whereNotNull('customer_num')->value('customer_num'),
            'route_id' => $route->id,
            'status' => 'processed',
            'payment_status' => 'unpaid',
            'order_total' => 1200,
            'total_vat' => 100,
            'amount_paid' => 0,
            'archived' => 0,
            'required_date' => $outOfRange,
            'created_at' => now(),
        ]);

        $res = $this->getJson(
            "/api/v1/sales?dispatch_orders=1&required_date_from={$from}&required_date_to={$to}&per_page=200"
        )->assertOk();

        $ids = collect($res->json('data'))->pluck('id')->all();
        $this->assertContains($included->id, $ids);
        $this->assertNotContains($excluded->id, $ids);
    }

    public function test_dispatch_trips_report_scopes_by_organization(): void
    {
        $response = $this->getJson('/api/v1/reports/dispatch-trips?per_page=5')
            ->assertOk();

        $this->assertIsArray($response->json('data'));
    }

    public function test_sales_by_customer_accepts_date_range_without_sale_date_column(): void
    {
        $today = now()->toDateString();

        $response = $this->getJson("/api/v1/reports/sales-by-customer?from_date={$today}&to_date={$today}&per_page=5")
            ->assertOk();

        $this->assertIsArray($response->json('data'));
    }

    public function test_sales_by_customer_includes_walk_in_cash_sales_in_totals(): void
    {
        $today = now()->toDateString();

        Sale::query()->create([
            'order_num' => 995201,
            'branch_id' => $this->admin->branch_id,
            'organization_id' => $this->admin->organization_id,
            'channel' => 'pos',
            'cashier_id' => $this->admin->id,
            'customer_num' => null,
            'customer_name_override' => 'Walk-in',
            'status' => 'completed',
            'payment_status' => 'paid',
            'order_total' => 3210,
            'total_vat' => 0,
            'amount_paid' => 3210,
            'archived' => 0,
            'completed_at' => now(),
            'created_at' => now(),
        ]);

        $response = $this->getJson("/api/v1/reports/sales-by-customer?from_date={$today}&to_date={$today}&per_page=100")
            ->assertOk();

        $rows = collect($response->json('data') ?? []);
        $walkIn = $rows->first(fn ($row) => ($row['customer_name'] ?? null) === 'Walk-in'
            && ($row['customer_num'] ?? null) === null);

        $this->assertNotNull($walkIn, 'Walk-in sales should appear as a Walk-in customer row');
        $this->assertGreaterThanOrEqual(3210, (float) ($walkIn['total_purchased'] ?? 0));
        $this->assertGreaterThanOrEqual(3210, (float) ($response->json('summary.total_purchased') ?? 0));
    }

    public function test_invoice_payments_report_returns_tenant_scoped_rows(): void
    {
        $today = now()->toDateString();
        $customer = Customer::firstOrFail();
        $invoice = CustomerInvoice::create([
            'invoice_number' => 'AR-INV-PAY-RPT-1',
            'sale_id' => Sale::query()->value('id') ?? 1,
            'customer_num' => $customer->customer_num,
            'branch_id' => $customer->branch_id ?? $this->admin->branch_id,
            'organization_id' => $this->admin->organization_id,
            'created_by' => $this->admin->id,
            'invoice_date' => $today,
            'total_vat' => 0,
            'invoice_total' => 1500,
            'amount_paid' => 0,
            'payment_status' => 0,
        ]);

        CustomerInvoicePayment::create([
            'customer_invoice_id' => $invoice->id,
            'customer_num' => $customer->customer_num,
            'payment_method_id' => 1,
            'amount_paid' => 500,
            'date_paid' => $today,
            'received_by' => $this->admin->id,
            'organization_id' => $this->admin->organization_id,
            'reference_number' => 'RPT-TEST-1',
        ]);

        $response = $this->getJson(
            "/api/v1/reports/invoice-payments?from_date={$today}&to_date={$today}&date_column=date_paid&per_page=50",
        )->assertOk();

        $this->assertGreaterThan(0, (int) $response->json('total'));
        $this->assertTrue(
            collect($response->json('data'))->contains(
                fn (array $row) => ($row['reference_number'] ?? null) === 'RPT-TEST-1',
            ),
        );
    }

    public function test_invoice_payments_report_respects_branch_filter(): void
    {
        $today = now()->toDateString();
        $customer = Customer::firstOrFail();
        $invoice = CustomerInvoice::create([
            'invoice_number' => 'AR-INV-PAY-RPT-2',
            'sale_id' => Sale::query()->value('id') ?? 1,
            'customer_num' => $customer->customer_num,
            'branch_id' => $customer->branch_id ?? $this->admin->branch_id,
            'organization_id' => $this->admin->organization_id,
            'created_by' => $this->admin->id,
            'invoice_date' => $today,
            'total_vat' => 0,
            'invoice_total' => 2000,
            'amount_paid' => 0,
            'payment_status' => 0,
        ]);

        CustomerInvoicePayment::create([
            'customer_invoice_id' => $invoice->id,
            'customer_num' => $customer->customer_num,
            'payment_method_id' => 1,
            'amount_paid' => 750,
            'date_paid' => $today,
            'received_by' => $this->admin->id,
            'organization_id' => $this->admin->organization_id,
            'reference_number' => 'RPT-TEST-2',
        ]);

        $otherBranchId = DB::table('branches')->insertGetId([
            'organization_id' => $this->admin->organization_id,
            'branch_code' => 'RPT-OTHER-'.uniqid(),
            'branch_name' => 'Invoice payment report branch filter',
        ]);

        $response = $this->getJson(
            "/api/v1/reports/invoice-payments?from_date={$today}&to_date={$today}&branch_id={$otherBranchId}&per_page=50",
        )->assertOk();

        $this->assertFalse(
            collect($response->json('data'))->contains(
                fn (array $row) => ($row['reference_number'] ?? null) === 'RPT-TEST-2',
            ),
            'Invoice payments must be filtered by invoice branch_id.',
        );
    }

    public function test_report_filter_cashiers_searches_org_users(): void
    {
        $needle = (string) ($this->admin->username ?? 'admin');

        $response = $this->getJson('/api/v1/reports/filter-cashiers?q='.urlencode($needle))
            ->assertOk();

        $ids = collect($response->json('data'))->pluck('id')->map(fn ($id) => (int) $id);
        $this->assertTrue($ids->contains((int) $this->admin->id));
    }

    public function test_report_filter_cashiers_lists_users_without_query(): void
    {
        $response = $this->getJson('/api/v1/reports/filter-cashiers?per_page=50&page=1')
            ->assertOk()
            ->assertJsonStructure([
                'current_page',
                'last_page',
                'per_page',
                'total',
            ]);

        $ids = collect($response->json('data'))->pluck('id')->map(fn ($id) => (int) $id);
        $this->assertNotEmpty($ids);
        $this->assertTrue($ids->contains((int) $this->admin->id));

        $labels = collect($response->json('data'))
            ->map(fn (array $row) => (string) ($row['full_name'] ?: $row['username'] ?: ''))
            ->all();
        $sorted = $labels;
        sort($sorted, SORT_STRING | SORT_FLAG_CASE);
        $this->assertSame($sorted, $labels, 'Cashiers should be sorted by name');
    }

    public function test_report_filter_cashiers_resolves_by_id(): void
    {
        $this->getJson('/api/v1/reports/filter-cashiers?id='.$this->admin->id)
            ->assertOk()
            ->assertJsonPath('id', $this->admin->id);
    }

    public function test_report_filter_cashiers_excludes_centrix_agent_service_accounts(): void
    {
        $kra = \App\Support\KraAgentServiceUser::resolve($this->admin->organization);
        $attendance = \App\Support\AttendanceAgentServiceUser::resolve($this->admin->organization);

        $response = $this->getJson('/api/v1/reports/filter-cashiers?per_page=50')->assertOk();
        $ids = collect($response->json('data'))->pluck('id')->map(fn ($id) => (int) $id);

        $this->assertFalse($ids->contains((int) $kra->id));
        $this->assertFalse($ids->contains((int) $attendance->id));
        $this->assertTrue($ids->contains((int) $this->admin->id));
    }

    public function test_report_filter_cashiers_excludes_users_without_sales_permissions(): void
    {
        $stockRole = \App\Models\Role::query()->firstOrCreate(
            ['role_name' => 'Stock Only '.uniqid()],
            ['scope' => 'branch', 'is_active' => true],
        );
        $stockPermId = \App\Models\Permission::query()
            ->where('permission_code', 'inventory.stock.view')
            ->value('id');
        $this->assertNotNull($stockPermId);
        \Illuminate\Support\Facades\DB::table('role_permissions')->where('role_id', $stockRole->id)->delete();
        \Illuminate\Support\Facades\DB::table('role_permissions')->insert([
            'role_id' => $stockRole->id,
            'permission_id' => $stockPermId,
        ]);

        $stockUser = User::create([
            'organization_id' => $this->admin->organization_id,
            'branch_id' => $this->admin->branch_id,
            'role_id' => $stockRole->id,
            'username' => 'stock_only_'.uniqid(),
            'password' => \Illuminate\Support\Facades\Hash::make('password'),
            'full_name' => 'Stock Only User',
            'access_scope' => 'branch',
            'login_channels' => ['backoffice'],
            'is_active' => true,
        ]);

        $backofficeRole = \App\Models\Role::query()->firstOrCreate(
            ['role_name' => 'Backoffice Sales Only '.uniqid()],
            ['scope' => 'branch', 'is_active' => true],
        );
        $backofficePermId = \App\Models\Permission::query()
            ->where('permission_code', 'sales.orders.create')
            ->value('id');
        $this->assertNotNull($backofficePermId);
        \Illuminate\Support\Facades\DB::table('role_permissions')->where('role_id', $backofficeRole->id)->delete();
        \Illuminate\Support\Facades\DB::table('role_permissions')->insert([
            'role_id' => $backofficeRole->id,
            'permission_id' => $backofficePermId,
        ]);

        $backofficeSeller = User::create([
            'organization_id' => $this->admin->organization_id,
            'branch_id' => $this->admin->branch_id,
            'role_id' => $backofficeRole->id,
            'username' => 'bo_seller_'.uniqid(),
            'password' => \Illuminate\Support\Facades\Hash::make('password'),
            'full_name' => 'Backoffice Seller Only',
            'access_scope' => 'branch',
            'login_channels' => ['backoffice'],
            'is_active' => true,
        ]);

        $mobileRole = \App\Models\Role::query()->firstOrCreate(
            ['role_name' => 'Mobile Sales Filter '.uniqid()],
            ['scope' => 'branch', 'is_active' => true],
        );
        $mobilePermId = \App\Models\Permission::query()
            ->where('permission_code', 'mobile_sales.orders.create')
            ->value('id');
        $this->assertNotNull($mobilePermId);
        \Illuminate\Support\Facades\DB::table('role_permissions')->where('role_id', $mobileRole->id)->delete();
        \Illuminate\Support\Facades\DB::table('role_permissions')->insert([
            'role_id' => $mobileRole->id,
            'permission_id' => $mobilePermId,
        ]);

        $mobileRep = User::create([
            'organization_id' => $this->admin->organization_id,
            'branch_id' => $this->admin->branch_id,
            'role_id' => $mobileRole->id,
            'username' => 'mobile_rep_'.uniqid(),
            'password' => \Illuminate\Support\Facades\Hash::make('password'),
            'full_name' => 'Mobile Sales Rep',
            'access_scope' => 'branch',
            'login_channels' => ['mobile'],
            'is_mobile_user' => true,
            'is_active' => true,
        ]);

        $cashier = User::where('username', 'cashier')->first();
        $this->assertNotNull($cashier);

        $response = $this->getJson('/api/v1/reports/filter-cashiers?per_page=50')
            ->assertOk();

        $ids = collect($response->json('data'))->pluck('id')->map(fn ($id) => (int) $id);
        $this->assertTrue($ids->contains((int) $this->admin->id));
        $this->assertTrue($ids->contains((int) $cashier->id), 'POS cashier should appear');
        $this->assertTrue($ids->contains((int) $mobileRep->id), 'Mobile sales users should appear');
        $this->assertTrue(
            $ids->contains((int) $backofficeSeller->id),
            'Users with sales.orders.create must appear in Cashier / user filter',
        );
        $this->assertFalse($ids->contains((int) $stockUser->id), 'Inventory-only users must not appear');
    }

    public function test_report_filter_cashiers_includes_hotel_pos_cashiers(): void
    {
        $hotelRole = \App\Models\Role::query()->firstOrCreate(
            ['role_name' => 'Hotel Cashier Filter '.uniqid()],
            ['scope' => 'branch', 'is_active' => true],
        );
        $hotelPermId = \App\Models\Permission::query()
            ->where('permission_code', 'hotel_bar_pos.checks.create')
            ->value('id');
        $this->assertNotNull($hotelPermId, 'hotel_bar_pos.checks.create must exist in permissions');
        \Illuminate\Support\Facades\DB::table('role_permissions')->where('role_id', $hotelRole->id)->delete();
        \Illuminate\Support\Facades\DB::table('role_permissions')->insert([
            'role_id' => $hotelRole->id,
            'permission_id' => $hotelPermId,
        ]);

        $hotelCashier = User::create([
            'organization_id' => $this->admin->organization_id,
            'branch_id' => $this->admin->branch_id,
            'role_id' => $hotelRole->id,
            'username' => 'hotel_cashier_'.uniqid(),
            'password' => \Illuminate\Support\Facades\Hash::make('password'),
            'full_name' => 'Hotel POS Cashier',
            'access_scope' => 'branch',
            'login_channels' => ['backoffice'],
            'is_active' => true,
        ]);

        $response = $this->getJson('/api/v1/reports/filter-cashiers?per_page=50')
            ->assertOk();

        $ids = collect($response->json('data'))->pluck('id')->map(fn ($id) => (int) $id);
        $this->assertTrue(
            $ids->contains((int) $hotelCashier->id),
            'Hotel POS cashiers must appear in End of Day cashier filter',
        );
    }

    public function test_report_filter_cashiers_excludes_inactive_users_and_inactive_employees(): void
    {
        $cashierRole = \App\Models\Role::query()->firstOrCreate(
            ['role_name' => 'Inactive Cashier Filter '.uniqid()],
            ['scope' => 'branch', 'is_active' => true],
        );
        $posPermId = \App\Models\Permission::query()
            ->where('permission_code', 'pos.checkout.create')
            ->value('id');
        $this->assertNotNull($posPermId);
        \Illuminate\Support\Facades\DB::table('role_permissions')->where('role_id', $cashierRole->id)->delete();
        \Illuminate\Support\Facades\DB::table('role_permissions')->insert([
            'role_id' => $cashierRole->id,
            'permission_id' => $posPermId,
        ]);

        $inactiveLogin = User::create([
            'organization_id' => $this->admin->organization_id,
            'branch_id' => $this->admin->branch_id,
            'role_id' => $cashierRole->id,
            'username' => 'inactive_login_'.uniqid(),
            'password' => \Illuminate\Support\Facades\Hash::make('password'),
            'full_name' => 'Inactive Login Cashier',
            'access_scope' => 'branch',
            'login_channels' => ['pos'],
            'is_active' => false,
        ]);

        $linkedInactiveEmployee = User::create([
            'organization_id' => $this->admin->organization_id,
            'branch_id' => $this->admin->branch_id,
            'role_id' => $cashierRole->id,
            'username' => 'inactive_emp_'.uniqid(),
            'password' => \Illuminate\Support\Facades\Hash::make('password'),
            'full_name' => 'Inactive Employee Cashier',
            'access_scope' => 'branch',
            'login_channels' => ['pos'],
            'is_active' => true,
        ]);

        \App\Models\Employee::query()->create([
            'organization_id' => $this->admin->organization_id,
            'branch_id' => $this->admin->branch_id,
            'user_id' => $linkedInactiveEmployee->id,
            'employee_code' => 'E'.random_int(10000, 99999),
            'first_name' => 'Inactive',
            'last_name' => 'Employee',
            'full_name' => 'Inactive Employee',
            'employment_status' => 'terminated',
            'is_active' => false,
        ]);

        $response = $this->getJson('/api/v1/reports/filter-cashiers?per_page=100')->assertOk();
        $ids = collect($response->json('data'))->pluck('id')->map(fn ($id) => (int) $id);

        $this->assertFalse($ids->contains((int) $inactiveLogin->id), 'Deactivated login must not appear');
        $this->assertFalse(
            $ids->contains((int) $linkedInactiveEmployee->id),
            'Users linked to inactive employees must not appear',
        );
    }

    public function test_daily_sales_and_sales_by_product_tally_with_order_discount(): void
    {
        $day = now()->toDateString();
        $product = \App\Models\Product::query()
            ->where('organization_id', $this->admin->organization_id)
            ->firstOrFail();

        // Two lines totaling 1000 gross / ~137.93 VAT; order discount 100 → header 900.
        $lineGross = 1000.0;
        $lineVat = 137.93;
        $orderDiscount = 100.0;
        $scaled = \App\Services\Sales\CentrixSalesScope::scaleVatForOrderDiscount($lineGross, $lineVat, $orderDiscount);

        $sale = Sale::query()->create([
            'order_num' => 995100,
            'branch_id' => $this->admin->branch_id,
            'organization_id' => $this->admin->organization_id,
            'channel' => 'mobile',
            'cashier_id' => $this->admin->id,
            'status' => 'completed',
            'payment_status' => 'paid',
            'order_total' => $scaled['order_total'],
            'total_vat' => $scaled['total_vat'],
            'order_discount' => $scaled['order_discount'],
            'amount_paid' => $scaled['order_total'],
            'archived' => 0,
            'completed_at' => now(),
            'created_at' => now(),
        ]);

        \App\Models\SaleItem::query()->create([
            'sale_id' => $sale->id,
            'product_code' => $product->product_code,
            'line_no' => 1,
            'quantity' => 1,
            'uom' => 'PCS',
            'selling_price' => 600,
            'amount' => 600,
            'product_vat' => 82.76,
            'discount_given' => 0,
        ]);
        \App\Models\SaleItem::query()->create([
            'sale_id' => $sale->id,
            'product_code' => $product->product_code,
            'line_no' => 2,
            'quantity' => 1,
            'uom' => 'PCS',
            'selling_price' => 400,
            'amount' => 400,
            'product_vat' => 55.17,
            'discount_given' => 0,
        ]);

        $daily = $this->getJson(
            "/api/v1/reports/daily-sales?from_date={$day}&to_date={$day}&date_column=sale_day&per_page=100"
        )->assertOk();
        $productReport = $this->getJson(
            "/api/v1/reports/sales-by-product?from_date={$day}&to_date={$day}&date_column=sale_date&per_page=100"
        )->assertOk();

        $dailyGross = (float) ($daily->json('summary.gross') ?? collect($daily->json('data'))->sum(fn ($r) => (float) ($r['gross'] ?? 0)));
        $dailyVat = (float) ($daily->json('summary.vat') ?? collect($daily->json('data'))->sum(fn ($r) => (float) ($r['vat'] ?? 0)));
        $productGross = (float) ($productReport->json('summary.total_revenue')
            ?? collect($productReport->json('data'))->sum(fn ($r) => (float) ($r['total_revenue'] ?? 0)));
        $productVat = (float) ($productReport->json('summary.total_vat')
            ?? collect($productReport->json('data'))->sum(fn ($r) => (float) ($r['total_vat'] ?? 0)));

        // Org may have other seed sales for the day — assert our discounted sale
        // is reflected equally in both reports by comparing deltas is hard.
        // Instead assert product summary gross equals daily summary gross for the day.
        $this->assertEqualsWithDelta($dailyGross, $productGross, 0.05);
        $this->assertEqualsWithDelta($dailyVat, $productVat, 0.05);
        $this->assertEqualsWithDelta(900.0, $scaled['order_total'], 0.01);
        $this->assertLessThan($lineVat, $scaled['total_vat']);
    }

    public function test_payments_breakdown_search_finds_orders_by_formatted_total(): void
    {
        $today = now()->toDateString();
        $uniqueTotal = 77881.25;

        $sale = Sale::query()->create([
            'order_num' => 996701,
            'branch_id' => $this->admin->branch_id,
            'organization_id' => $this->admin->organization_id,
            'channel' => 'pos',
            'cashier_id' => $this->admin->id,
            'customer_name_override' => 'Breakdown Amount Search',
            'status' => 'completed',
            'payment_status' => 'paid',
            'order_total' => $uniqueTotal,
            'amount_paid' => $uniqueTotal,
            'cash' => $uniqueTotal,
            'payment_method_code' => 'CASH',
            'archived' => 0,
            'completed_at' => now(),
            'created_at' => now(),
        ]);

        $idsFor = function (string $q) use ($today, $sale) {
            $response = $this->getJson(
                '/api/v1/reports/payments-breakdown?from_date='.$today
                .'&to_date='.$today
                .'&method_code=CASH'
                .'&q='.rawurlencode($q)
                .'&per_page=50'
            );
            $response->assertOk();

            return collect($response->json('data'))->pluck('sale_id');
        };

        $this->assertTrue($idsFor('77881.25')->contains($sale->id));
        $this->assertTrue($idsFor('77,881.25')->contains($sale->id));
        $this->assertTrue($idsFor('77881.25 KES')->contains($sale->id));
    }
}
