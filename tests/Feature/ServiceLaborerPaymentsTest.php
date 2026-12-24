<?php

namespace Tests\Feature;

use App\Models\ActionRequest;
use App\Models\Branch;
use App\Models\ExpenseGroup;
use App\Models\JournalEntry;
use App\Models\Organization;
use App\Models\PaymentMethod;
use App\Models\Role;
use App\Models\ServiceLaborer;
use App\Models\ServiceLaborerPayout;
use App\Models\ServiceLaborerWeeklyPayoutGroup;
use App\Models\User;
use App\Services\Erp\PermissionMatrixService;
use App\Services\Notifications\Handlers\ExpenseActionRequestHandler;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class ServiceLaborerPaymentsTest extends TestCase
{
    use RefreshesErpDatabase;

    public function test_daily_earnings_roll_up_and_weekly_payout_posts_an_expense(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);
        $organization = Organization::query()->findOrFail($user->organization_id);
        $this->enableServiceSales($organization);
        $branchId = (int) $user->branch_id;
        $laborer = $this->createLaborer($user, 'Mike', $branchId);
        $weekStart = '2026-12-14';

        foreach ([
            ['2026-12-14', 200],
            ['2026-12-15', 300],
            ['2026-12-16', 500],
        ] as [$workDate, $amount]) {
            $this->postJson("/api/v1/sales/service-laborers/{$laborer->id}/earnings", [
                'branch_id' => $branchId,
                'work_date' => $workDate,
                'amount' => $amount,
            ])->assertCreated();
        }

        $summary = $this->getJson(
            "/api/v1/sales/service-laborer-payments?week_start={$weekStart}&branch_id={$branchId}",
        )->assertOk();
        $this->assertSame(1000.0, (float) $summary->json('summary.earned_total'));
        $this->assertSame(1000.0, (float) $summary->json('data.0.earned_total'));
        $this->assertSame($laborer->id, $summary->json('data.0.laborer_id'));
        $this->assertCount(7, $summary->json('days'));
        $this->assertSame('Monday', $summary->json('days.0.day_name'));
        $this->assertSame(200.0, (float) $summary->json('days.0.earned_total'));
        $this->assertSame(300.0, (float) $summary->json('days.1.earned_total'));
        $this->assertSame(500.0, (float) $summary->json('days.2.earned_total'));
        $this->assertSame($laborer->id, $summary->json('days.0.laborers.0.laborer_id'));

        $expenseGroupId = (int) ExpenseGroup::query()
            ->where('organization_id', $user->organization_id)
            ->value('id');
        $paymentMethodId = (int) PaymentMethod::query()
            ->where('organization_id', $user->organization_id)
            ->forBranch($branchId)
            ->value('id');
        $paymentMethodName = PaymentMethod::query()->findOrFail($paymentMethodId)->method_name;
        $this->assertGreaterThan(0, $expenseGroupId);
        $this->assertGreaterThan(0, $paymentMethodId);

        $this->postJson("/api/v1/sales/service-laborers/{$laborer->id}/payouts", [
            'branch_id' => $branchId,
            'week_start' => $weekStart,
            'paid_on' => '2026-12-20',
            'amount' => 1001,
            'expense_group_id' => $expenseGroupId,
            'payment_method_id' => $paymentMethodId,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('amount');

        $payout = $this->postJson("/api/v1/sales/service-laborers/{$laborer->id}/payouts", [
            'branch_id' => $branchId,
            'week_start' => $weekStart,
            'paid_on' => '2026-12-20',
            'amount' => 600,
            'expense_group_id' => $expenseGroupId,
            'payment_method_id' => $paymentMethodId,
        ])->assertCreated()
            ->assertJsonPath('data.status', 'paid')
            ->json('data');

        $casualCategoryId = (int) ExpenseGroup::query()
            ->where('organization_id', $user->organization_id)
            ->where('group_name', 'Casual payments')
            ->value('id');
        $this->assertGreaterThan(0, $casualCategoryId);
        $this->assertDatabaseHas('expenses', [
            'id' => $payout['expense_id'],
            'branch_id' => $branchId,
            'expense_group_id' => $casualCategoryId,
            'expense_amount' => 600,
            'payment_method_id' => $paymentMethodId,
        ]);
        $this->assertDatabaseHas('service_laborer_payouts', [
            'id' => $payout['id'],
            'expense_id' => $payout['expense_id'],
            'status' => 'paid',
        ]);

        $detail = $this->getJson(
            "/api/v1/sales/service-laborers/{$laborer->id}/payments?week_start={$weekStart}&branch_id={$branchId}",
        )->assertOk();
        $this->assertCount(3, $detail->json('earnings'));
        $this->assertCount(1, $detail->json('payouts'));
        $this->assertSame(600.0, (float) $detail->json('summary.paid_total'));
        $this->assertSame(400.0, (float) $detail->json('summary.outstanding_total'));
        $this->assertSame($paymentMethodName, $detail->json('payouts.0.payment_method_name'));
    }

    public function test_weekly_batch_payout_records_all_labourers_and_the_payment_method(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);
        $organization = Organization::query()->findOrFail($user->organization_id);
        $this->enableServiceSales($organization);
        $branchId = (int) $user->branch_id;
        $mike = $this->createLaborer($user, 'Mike batch', $branchId);
        $amina = $this->createLaborer($user, 'Amina batch', $branchId);
        $weekStart = '2026-12-14';

        foreach ([
            [$mike, '2026-12-14', 200],
            [$mike, '2026-12-15', 300],
            [$amina, '2026-12-14', 400],
        ] as [$laborer, $workDate, $amount]) {
            $this->postJson("/api/v1/sales/service-laborers/{$laborer->id}/earnings", [
                'branch_id' => $branchId,
                'work_date' => $workDate,
                'amount' => $amount,
            ])->assertCreated();
        }

        $expenseGroupId = (int) ExpenseGroup::query()
            ->where('organization_id', $user->organization_id)
            ->value('id');
        $paymentMethod = PaymentMethod::query()
            ->where('organization_id', $user->organization_id)
            ->forBranch($branchId)
            ->firstOrFail();
        $response = $this->postJson('/api/v1/sales/service-laborer-payments/payouts', [
            'branch_id' => $branchId,
            'week_start' => $weekStart,
            'week_number' => 3,
            'paid_on' => '2026-12-20',
            'expense_group_id' => $expenseGroupId,
            'payment_method_id' => $paymentMethod->id,
        ])->assertCreated()
            ->assertJsonPath('pending_approval', false)
            ->assertJsonPath('summary.payout_count', 2)
            ->assertJsonPath('summary.payout_total', 900);

        $payouts = ServiceLaborerPayout::query()
            ->where('organization_id', $user->organization_id)
            ->where('branch_id', $branchId)
            ->whereDate('week_start', $weekStart)
            ->get();
        $this->assertCount(2, $payouts);
        $this->assertSame(
            [$paymentMethod->method_name],
            $payouts->pluck('payment_method_name')->unique()->values()->all(),
        );
        $weeklyExpense = DB::table('expenses')
            ->where('organization_id', $user->organization_id)
            ->where('branch_id', $branchId)
            ->where('description', 'Casual Payment - Week 3')
            ->first();
        $this->assertNotNull($weeklyExpense);
        $this->assertSame(900.0, (float) $weeklyExpense->expense_amount);
        $casualCategoryId = (int) ExpenseGroup::query()
            ->where('organization_id', $user->organization_id)
            ->where('group_name', 'Casual payments')
            ->value('id');
        $this->assertGreaterThan(0, $casualCategoryId);
        $this->assertSame($casualCategoryId, (int) $weeklyExpense->expense_group_id);
        $this->assertSame($paymentMethod->id, (int) $weeklyExpense->payment_method_id);
        $this->assertSame(
            1,
            DB::table('expenses')
                ->where('organization_id', $user->organization_id)
                ->where('branch_id', $branchId)
                ->where('description', 'Casual Payment - Week 3')
                ->count(),
        );
        $this->assertSame(
            $weeklyExpense->id,
            $response->json('data.0.expense_id'),
        );
        $this->assertDatabaseHas('service_laborer_weekly_payout_groups', [
            'organization_id' => $user->organization_id,
            'branch_id' => $branchId,
            'week_start' => $weekStart,
            'amount' => 900,
            'expense_id' => $weeklyExpense->id,
            'status' => 'paid',
        ]);
        $this->assertSame(
            1,
            $payouts->pluck('weekly_payout_group_id')->unique()->count(),
        );
        $this->assertDatabaseHas('journal_entries', [
            'reference_type' => 'expense',
            'reference_id' => $weeklyExpense->id,
            'status' => 'posted',
        ]);
        $journalEntry = JournalEntry::query()
            ->where('reference_type', 'expense')
            ->where('reference_id', $weeklyExpense->id)
            ->where('status', 'posted')
            ->firstOrFail();
        $this->assertSame(
            900.0,
            (float) DB::table('journal_entry_lines')
                ->where('journal_entry_id', $journalEntry->id)
                ->sum('debit'),
        );

        $detail = $this->getJson(
            "/api/v1/sales/service-laborers/{$mike->id}/payments?week_start={$weekStart}&branch_id={$branchId}",
        )->assertOk();
        $this->assertSame($paymentMethod->method_name, $detail->json('payouts.0.payment_method_name'));
        $this->assertSame($weeklyExpense->id, $detail->json('payouts.0.expense_id'));

        $this->deleteJson("/api/v1/expenses/{$weeklyExpense->id}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('expense');

        $this->postJson('/api/v1/sales/service-laborer-payments/payouts', [
            'branch_id' => $branchId,
            'week_start' => $weekStart,
            'paid_on' => '2026-12-20',
            'expense_group_id' => $expenseGroupId,
            'payment_method_id' => $paymentMethod->id,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('week_start');
    }

    public function test_org_admin_can_settle_the_organization_using_a_method_per_branch(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);
        $organization = Organization::query()->findOrFail($user->organization_id);
        $this->enableServiceSales($organization);
        $firstBranchId = (int) $user->branch_id;
        $secondBranch = Branch::query()->create([
            'organization_id' => $user->organization_id,
            'branch_code' => 'CASUAL-'.substr(uniqid(), -6),
            'branch_name' => 'Second casual branch',
            'branch_type' => 'retail',
            'is_active' => true,
        ]);
        $mike = $this->createLaborer($user, 'Mike org batch', $firstBranchId);
        $amina = $this->createLaborer($user, 'Amina org batch', (int) $secondBranch->id);
        $weekStart = '2026-12-14';
        foreach ([
            [$mike, $firstBranchId, 500],
            [$amina, (int) $secondBranch->id, 400],
        ] as [$laborer, $branchId, $amount]) {
            $this->postJson("/api/v1/sales/service-laborers/{$laborer->id}/earnings", [
                'branch_id' => $branchId,
                'work_date' => $weekStart,
                'amount' => $amount,
            ])->assertCreated();
        }

        $firstPaymentMethod = PaymentMethod::query()
            ->where('organization_id', $user->organization_id)
            ->forBranch($firstBranchId)
            ->where('method_code', 'CASH')
            ->firstOrFail();
        $secondPaymentMethod = PaymentMethod::query()->create([
            'organization_id' => $user->organization_id,
            'branch_id' => $secondBranch->id,
            'method_name' => 'Branch only cash',
            'method_code' => 'BRC'.substr(uniqid(), -8),
            'is_active' => true,
        ]);
        $expenseGroupId = (int) ExpenseGroup::query()
            ->where('organization_id', $user->organization_id)
            ->value('id');

        $summary = $this->getJson(
            "/api/v1/sales/service-laborer-payments?scope=organization&week_start={$weekStart}",
        )->assertOk()
            ->assertJsonPath('scope', 'organization')
            ->assertJsonPath('summary.earned_total', 900)
            ->assertJsonPath('summary.available_to_pay', 900);
        $summaryBranchIds = collect($summary->json('branches'))->pluck('branch_id')->all();
        $this->assertContains($firstBranchId, $summaryBranchIds);
        $this->assertContains((int) $secondBranch->id, $summaryBranchIds);

        $response = $this->postJson('/api/v1/sales/service-laborer-payments/payouts', [
            'scope' => 'organization',
            'week_start' => $weekStart,
            'week_number' => 3,
            'paid_on' => '2026-12-20',
            'expense_group_id' => $expenseGroupId,
            'branch_payment_methods' => [
                ['branch_id' => $firstBranchId, 'payment_method_id' => $firstPaymentMethod->id],
                ['branch_id' => $secondBranch->id, 'payment_method_id' => $secondPaymentMethod->id],
            ],
        ])->assertCreated()
            ->assertJsonPath('summary.payout_count', 2)
            ->assertJsonPath('summary.branch_count', 2)
            ->assertJsonPath('summary.payout_total', 900);

        $payouts = collect($response->json('data'))->keyBy('branch_id');
        $this->assertSame(
            (int) $firstPaymentMethod->id,
            (int) $payouts[$firstBranchId]['payment_method_id'],
        );
        $this->assertSame(
            (int) $secondPaymentMethod->id,
            (int) $payouts[$secondBranch->id]['payment_method_id'],
        );
        $this->assertDatabaseHas('expenses', [
            'organization_id' => $user->organization_id,
            'branch_id' => $firstBranchId,
            'payment_method_id' => $firstPaymentMethod->id,
            'description' => 'Casual Payment - Week 3',
            'expense_amount' => 500,
        ]);
        $this->assertDatabaseHas('expenses', [
            'organization_id' => $user->organization_id,
            'branch_id' => $secondBranch->id,
            'payment_method_id' => $secondPaymentMethod->id,
            'description' => 'Casual Payment - Week 3',
            'expense_amount' => 400,
        ]);

        $detail = $this->getJson(
            "/api/v1/sales/service-laborers/{$amina->id}/payments?scope=organization&week_start={$weekStart}",
        )->assertOk();
        $this->assertSame('Second casual branch', $detail->json('payouts.0.branch_name'));
        $this->assertSame('Branch only cash', $detail->json('payouts.0.payment_method_name'));
    }

    public function test_org_admin_can_use_one_shared_payment_method_for_all_branches(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);
        $organization = Organization::query()->findOrFail($user->organization_id);
        $this->enableServiceSales($organization);
        $firstBranchId = (int) $user->branch_id;
        $secondBranch = Branch::query()->create([
            'organization_id' => $user->organization_id,
            'branch_code' => 'CASUAL-'.substr(uniqid(), -6),
            'branch_name' => 'Second shared-method branch',
            'branch_type' => 'retail',
            'is_active' => true,
        ]);
        $laborers = [
            [$this->createLaborer($user, 'Mike shared method', $firstBranchId), $firstBranchId],
            [$this->createLaborer($user, 'Amina shared method', (int) $secondBranch->id), (int) $secondBranch->id],
        ];
        $weekStart = '2026-12-14';
        foreach ($laborers as [$laborer, $branchId]) {
            $this->postJson("/api/v1/sales/service-laborers/{$laborer->id}/earnings", [
                'branch_id' => $branchId,
                'work_date' => $weekStart,
                'amount' => 250,
            ])->assertCreated();
        }

        $firstBranchMethod = PaymentMethod::query()->create([
            'organization_id' => $user->organization_id,
            'branch_id' => $firstBranchId,
            'method_name' => 'Shared M-Pesa tender',
            'method_code' => 'MP1'.substr(uniqid(), -7),
            'is_active' => true,
        ]);
        $secondBranchMethod = PaymentMethod::query()->create([
            'organization_id' => $user->organization_id,
            'branch_id' => $secondBranch->id,
            'method_name' => 'Shared M-Pesa tender',
            'method_code' => 'MP2'.substr(uniqid(), -7),
            'is_active' => true,
        ]);
        $expenseGroupId = (int) ExpenseGroup::query()
            ->where('organization_id', $user->organization_id)
            ->value('id');
        $response = $this->postJson('/api/v1/sales/service-laborer-payments/payouts', [
            'scope' => 'organization',
            'payment_method_mode' => 'shared',
            'branch_payment_methods' => [
                ['branch_id' => $firstBranchId, 'payment_method_id' => $firstBranchMethod->id],
                ['branch_id' => $secondBranch->id, 'payment_method_id' => $secondBranchMethod->id],
            ],
            'week_start' => $weekStart,
            'paid_on' => '2026-12-20',
            'expense_group_id' => $expenseGroupId,
        ])->assertCreated()
            ->assertJsonPath('payment_method_mode', 'shared')
            ->assertJsonPath('summary.payout_count', 2)
            ->assertJsonPath('summary.payout_total', 500);

        $this->assertEqualsCanonicalizing(
            [$firstBranchMethod->id, $secondBranchMethod->id],
            collect($response->json('data'))->pluck('payment_method_id')->all(),
        );
        $this->assertSame(
            ['Shared M-Pesa tender'],
            collect($response->json('data'))
                ->pluck('payment_method_name')
                ->unique()
                ->values()
                ->all(),
        );
    }

    public function test_non_admin_cannot_read_organization_wide_casual_payments(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $organization = Organization::query()->findOrFail($admin->organization_id);
        $this->enableServiceSales($organization);
        $requester = $this->createExpenseRequester($admin);
        Sanctum::actingAs($requester);

        $this->getJson('/api/v1/sales/service-laborer-payments?scope=organization&week_start=2026-12-14')
            ->assertForbidden();
    }

    public function test_non_admin_needs_casual_payout_permission_to_pay_wages(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $organization = Organization::query()->findOrFail($admin->organization_id);
        $this->enableServiceSales($organization);
        $requester = $this->createExpenseRequester($admin);
        Sanctum::actingAs($requester);

        $this->postJson('/api/v1/sales/service-laborer-payments/payouts', [])
            ->assertForbidden();
    }

    public function test_pending_weekly_payout_changes_status_only_after_expense_approval(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $organization = Organization::query()->findOrFail($admin->organization_id);
        $this->enableServiceSales($organization);
        $branchId = (int) $admin->branch_id;
        $laborer = $this->createLaborer($admin, 'Amina', $branchId);
        $weekStart = '2026-12-14';

        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/sales/service-laborers/{$laborer->id}/earnings", [
            'branch_id' => $branchId,
            'work_date' => $weekStart,
            'amount' => 1000,
        ])->assertCreated();

        $expenseGroupId = (int) ExpenseGroup::query()
            ->where('organization_id', $admin->organization_id)
            ->value('id');
        $paymentMethodId = (int) PaymentMethod::query()
            ->where('organization_id', $admin->organization_id)
            ->forBranch($branchId)
            ->value('id');
        $requester = $this->createExpenseRequester($admin, canPayCasuals: true);
        Sanctum::actingAs($requester);

        $response = $this->postJson(
            "/api/v1/sales/service-laborers/{$laborer->id}/payouts",
            [
                'branch_id' => $branchId,
                'week_start' => $weekStart,
                'paid_on' => '2026-12-20',
                'amount' => 450,
                'expense_group_id' => $expenseGroupId,
                'payment_method_id' => $paymentMethodId,
            ],
        )->assertStatus(202)
            ->assertJsonPath('pending_approval', true);

        $payoutId = (int) $response->json('data.id');
        $actionRequest = ActionRequest::query()
            ->whereKey($response->json('data.action_request_id'))
            ->firstOrFail();
        $this->assertDatabaseHas('service_laborer_payouts', [
            'id' => $payoutId,
            'status' => 'pending',
            'expense_id' => null,
        ]);
        $this->assertDatabaseMissing('expenses', [
            'description' => 'Casual labour payment for Amina (week starting 2026-12-14)',
        ]);

        app(ExpenseActionRequestHandler::class)->approve($actionRequest, $admin);
        $this->assertDatabaseHas('service_laborer_payouts', [
            'id' => $payoutId,
            'status' => 'paid',
        ]);
        $approvedPayout = ServiceLaborerPayout::query()->findOrFail($payoutId);
        $this->assertNotNull($approvedPayout->expense_id);

        $secondResponse = $this->postJson(
            "/api/v1/sales/service-laborers/{$laborer->id}/payouts",
            [
                'branch_id' => $branchId,
                'week_start' => $weekStart,
                'paid_on' => '2026-12-20',
                'amount' => 200,
                'expense_group_id' => $expenseGroupId,
                'payment_method_id' => $paymentMethodId,
            ],
        )->assertStatus(202)
            ->assertJsonPath('pending_approval', true);
        $secondPayoutId = (int) $secondResponse->json('data.id');
        $secondActionRequest = ActionRequest::query()
            ->whereKey($secondResponse->json('data.action_request_id'))
            ->firstOrFail();
        app(ExpenseActionRequestHandler::class)->reject(
            $secondActionRequest,
            $admin,
            'Payout was not made.',
        );
        $this->assertDatabaseHas('service_laborer_payouts', [
            'id' => $secondPayoutId,
            'status' => 'rejected',
        ]);
    }

    public function test_weekly_batch_approval_posts_one_total_expense_for_all_labourers(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $organization = Organization::query()->findOrFail($admin->organization_id);
        $this->enableServiceSales($organization);
        $branchId = (int) $admin->branch_id;
        $mike = $this->createLaborer($admin, 'Mike approved batch', $branchId);
        $amina = $this->createLaborer($admin, 'Amina approved batch', $branchId);
        $weekStart = '2026-12-14';

        Sanctum::actingAs($admin);
        foreach ([[$mike, 500], [$amina, 400]] as [$laborer, $amount]) {
            $this->postJson("/api/v1/sales/service-laborers/{$laborer->id}/earnings", [
                'branch_id' => $branchId,
                'work_date' => $weekStart,
                'amount' => $amount,
            ])->assertCreated();
        }

        $expenseGroupId = (int) ExpenseGroup::query()
            ->where('organization_id', $admin->organization_id)
            ->value('id');
        $paymentMethodId = (int) PaymentMethod::query()
            ->where('organization_id', $admin->organization_id)
            ->forBranch($branchId)
            ->value('id');
        $requester = $this->createExpenseRequester($admin, canPayCasuals: true);
        Sanctum::actingAs($requester);

        $response = $this->postJson('/api/v1/sales/service-laborer-payments/payouts', [
            'branch_id' => $branchId,
            'week_start' => $weekStart,
            'week_number' => 3,
            'paid_on' => '2026-12-20',
            'expense_group_id' => $expenseGroupId,
            'payment_method_id' => $paymentMethodId,
        ])->assertStatus(202)
            ->assertJsonPath('pending_approval', true)
            ->assertJsonPath('summary.payout_count', 2)
            ->assertJsonPath('summary.payout_total', 900);

        $weeklyGroupId = (int) $response->json('data.0.weekly_payout_group_id');
        $weeklyGroup = ServiceLaborerWeeklyPayoutGroup::query()->findOrFail($weeklyGroupId);
        $this->assertSame('pending', $weeklyGroup->status);
        $this->assertDatabaseMissing('expenses', [
            'description' => 'Casual Payment - Week 3',
        ]);
        $this->assertSame(
            2,
            ServiceLaborerPayout::query()
                ->where('weekly_payout_group_id', $weeklyGroupId)
                ->where('status', 'pending')
                ->count(),
        );

        $actionRequest = ActionRequest::query()
            ->findOrFail($weeklyGroup->action_request_id);
        app(ExpenseActionRequestHandler::class)->approve($actionRequest, $admin);

        $weeklyGroup->refresh();
        $this->assertSame('paid', $weeklyGroup->status);
        $this->assertDatabaseHas('expenses', [
            'id' => $weeklyGroup->expense_id,
            'description' => 'Casual Payment - Week 3',
            'expense_amount' => 900,
        ]);
        $this->assertSame(
            2,
            ServiceLaborerPayout::query()
                ->where('weekly_payout_group_id', $weeklyGroupId)
                ->where('status', 'paid')
                ->count(),
        );
        $this->assertDatabaseHas('journal_entries', [
            'reference_type' => 'expense',
            'reference_id' => $weeklyGroup->expense_id,
            'status' => 'posted',
        ]);

        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/sales/service-laborers/{$mike->id}/earnings", [
            'branch_id' => $branchId,
            'work_date' => '2026-12-21',
            'amount' => 100,
        ])->assertCreated();
        Sanctum::actingAs($requester);
        $rejectedResponse = $this->postJson('/api/v1/sales/service-laborer-payments/payouts', [
            'branch_id' => $branchId,
            'week_start' => '2026-12-21',
            'week_number' => 4,
            'paid_on' => '2026-12-27',
            'expense_group_id' => $expenseGroupId,
            'payment_method_id' => $paymentMethodId,
        ])->assertStatus(202);
        $rejectedGroup = ServiceLaborerWeeklyPayoutGroup::query()
            ->findOrFail($rejectedResponse->json('data.0.weekly_payout_group_id'));
        $rejectRequest = ActionRequest::query()->findOrFail($rejectedGroup->action_request_id);
        app(ExpenseActionRequestHandler::class)->reject(
            $rejectRequest,
            $admin,
            'Payout was not made.',
        );
        $this->assertDatabaseHas('service_laborer_weekly_payout_groups', [
            'id' => $rejectedGroup->id,
            'status' => 'rejected',
        ]);
        $this->assertDatabaseHas('service_laborer_payouts', [
            'weekly_payout_group_id' => $rejectedGroup->id,
            'status' => 'rejected',
        ]);
    }

    public function test_organization_wide_laborer_is_available_to_new_branches(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);
        $organization = Organization::query()->findOrFail($user->organization_id);
        $this->enableServiceSales($organization);

        $laborer = $this->postJson('/api/v1/sales/service-laborers', [
            'full_name' => 'Organization-wide casual',
            'is_org_wide' => true,
            'branch_ids' => [],
        ])->assertCreated()
            ->assertJsonPath('data.is_org_wide', true)
            ->json('data');
        $futureBranch = Branch::query()->create([
            'organization_id' => $user->organization_id,
            'branch_code' => 'CASUAL-'.substr(uniqid(), -6),
            'branch_name' => 'New casual branch',
            'branch_type' => 'retail',
            'is_active' => true,
        ]);

        $this->getJson('/api/v1/sales/service-laborers?branch_id='.$futureBranch->id)
            ->assertOk()
            ->assertJsonFragment(['id' => $laborer['id']]);
        $this->patchJson('/api/v1/sales/service-laborers/'.$laborer['id'], [
            'is_org_wide' => false,
            'branch_ids' => [$futureBranch->id],
        ])->assertOk()
            ->assertJsonPath('data.is_org_wide', false)
            ->assertJsonPath('data.branch_ids.0', $futureBranch->id);
    }

    public function test_casual_payments_are_blocked_when_platform_feature_is_disabled(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        $organization = Organization::query()->findOrFail($user->organization_id);
        $this->enableServiceSales($organization);
        $settings = $organization->module_settings;
        $settings['sales']['casual_earnings_enabled'] = false;
        $organization->update(['module_settings' => $settings]);
        Sanctum::actingAs($user);

        $this->getJson(
            '/api/v1/sales/service-laborer-payments?week_start=2026-12-14&branch_id='.$user->branch_id,
        )->assertForbidden();
    }

    private function enableServiceSales(Organization $organization): void
    {
        $enabledModules = is_array($organization->enabled_modules)
            ? $organization->enabled_modules
            : [];
        $enabledModules['service_sales'] = true;
        $settings = is_array($organization->module_settings)
            ? $organization->module_settings
            : [];
        $sales = is_array($settings['sales'] ?? null) ? $settings['sales'] : [];
        $sales['service_sales_enabled'] = true;
        $sales['casual_earnings_enabled'] = true;
        $settings['sales'] = $sales;
        $organization->update([
            'enabled_modules' => $enabledModules,
            'module_settings' => $settings,
        ]);
    }

    private function createLaborer(User $user, string $name, int $branchId): ServiceLaborer
    {
        $laborer = ServiceLaborer::query()->create([
            'organization_id' => $user->organization_id,
            'full_name' => $name,
            'is_active' => true,
            'is_org_wide' => false,
        ]);
        DB::table('service_laborer_branches')->insert([
            'service_laborer_id' => $laborer->id,
            'organization_id' => $user->organization_id,
            'branch_id' => $branchId,
        ]);

        return $laborer;
    }

    public function test_admin_weekly_payout_posts_directly_without_expense_approval_permission(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $organization = Organization::query()->findOrFail($admin->organization_id);
        $this->enableServiceSales($organization);
        $branchId = (int) $admin->branch_id;
        $laborer = $this->createLaborer($admin, 'Admin direct payout', $branchId);
        $weekStart = '2026-12-14';

        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/sales/service-laborers/{$laborer->id}/earnings", [
            'branch_id' => $branchId,
            'work_date' => $weekStart,
            'amount' => 500,
        ])->assertCreated();

        $requester = $this->createExpenseRequester($admin, canPayCasuals: true);
        $requester->update(['is_admin' => true]);
        $this->assertSame(
            0,
            DB::table('role_permissions')
                ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
                ->where('role_permissions.role_id', $requester->role_id)
                ->where('permissions.permission_code', 'accounting.manage')
                ->count(),
        );
        Sanctum::actingAs($requester);

        $expenseGroupId = (int) ExpenseGroup::query()
            ->where('organization_id', $organization->id)
            ->value('id');
        $paymentMethodId = (int) PaymentMethod::query()
            ->where('organization_id', $organization->id)
            ->forBranch($branchId)
            ->value('id');
        $response = $this->postJson('/api/v1/sales/service-laborer-payments/payouts', [
            'branch_id' => $branchId,
            'week_start' => $weekStart,
            'paid_on' => '2026-12-20',
            'expense_group_id' => $expenseGroupId,
            'payment_method_id' => $paymentMethodId,
        ])->assertCreated()
            ->assertJsonPath('pending_approval', false)
            ->assertJsonPath('data.0.status', 'paid');

        $expenseId = (int) $response->json('data.0.expense_id');
        $this->assertGreaterThan(0, $expenseId);
        $this->assertDatabaseHas('expenses', [
            'id' => $expenseId,
            'organization_id' => $organization->id,
            'branch_id' => $branchId,
            'expense_amount' => 500,
        ]);
        $this->assertDatabaseMissing('action_requests', [
            'type' => 'expense_action',
            'requested_by' => $requester->id,
        ]);
    }

    public function test_confirmed_weekly_payout_is_paid_immediately_and_can_be_undone(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $organization = Organization::query()->findOrFail($admin->organization_id);
        $this->enableServiceSales($organization);
        $branchId = (int) $admin->branch_id;
        $laborer = $this->createLaborer($admin, 'Undo weekly payout', $branchId);
        $weekStart = '2026-12-14';
        $paymentMethodId = (int) PaymentMethod::query()
            ->where('organization_id', $organization->id)
            ->forBranch($branchId)
            ->value('id');

        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/sales/service-laborers/{$laborer->id}/earnings", [
            'branch_id' => $branchId,
            'work_date' => $weekStart,
            'amount' => 500,
        ])->assertCreated();
        $loan = app(\App\Services\Sales\CasualLoanService::class)->issue(
            (int) $organization->id,
            $branchId,
            (int) $laborer->id,
            '2026-12-10',
            200,
            $paymentMethodId,
            'Test loan',
            (int) $admin->id,
            100,
        );

        $requester = $this->createExpenseRequester($admin, canPayCasuals: true);
        Sanctum::actingAs($requester);
        $response = $this->postJson('/api/v1/sales/service-laborer-payments/payouts', [
            'branch_id' => $branchId,
            'week_start' => $weekStart,
            'paid_on' => '2026-12-20',
            'payment_method_id' => $paymentMethodId,
            'confirm_paid' => true,
            'laborer_loan_deductions' => [[
                'laborer_id' => $laborer->id,
                'branch_id' => $branchId,
                'loan_deduction_amount' => 50,
            ]],
        ])->assertCreated()
            ->assertJsonPath('pending_approval', false)
            ->assertJsonPath('data.0.status', 'paid');

        $payoutId = (int) $response->json('data.0.id');
        $groupId = (int) $response->json('data.0.weekly_payout_group_id');
        $expenseId = (int) $response->json('data.0.expense_id');
        $this->assertGreaterThan(0, $groupId);
        $this->assertGreaterThan(0, $expenseId);
        $this->assertDatabaseHas('service_laborer_loan_repayments', [
            'payout_id' => $payoutId,
            'amount' => 50,
        ]);
        $this->assertSame(150.0, (float) $loan->fresh()->balance);
        $this->assertDatabaseMissing('action_requests', [
            'type' => 'expense_action',
            'requested_by' => $requester->id,
        ]);

        $summary = $this->getJson(
            "/api/v1/sales/service-laborer-payments?week_start={$weekStart}&branch_id={$branchId}",
        )->assertOk();
        $this->assertSame('weekly', $summary->json('undoable_payments.0.kind'));
        $this->assertSame($groupId, $summary->json('undoable_payments.0.id'));
        $this->assertSame(500.0, (float) $summary->json('data.0.paid_total'));

        $this->postJson(
            "/api/v1/sales/service-laborer-payments/weekly-payout-groups/{$groupId}/undo",
        )->assertOk();

        $this->assertDatabaseHas('service_laborer_weekly_payout_groups', [
            'id' => $groupId,
            'status' => 'reversed',
            'reversed_by' => $requester->id,
        ]);
        $this->assertDatabaseHas('service_laborer_payouts', [
            'id' => $payoutId,
            'status' => 'reversed',
            'reversed_by' => $requester->id,
        ]);
        $this->assertSoftDeleted('expenses', ['id' => $expenseId]);
        $this->assertDatabaseMissing('service_laborer_loan_repayments', [
            'payout_id' => $payoutId,
        ]);
        $this->assertSame(200.0, (float) $loan->fresh()->balance);

        $afterUndo = $this->getJson(
            "/api/v1/sales/service-laborer-payments?week_start={$weekStart}&branch_id={$branchId}",
        )->assertOk();
        $this->assertSame(0.0, (float) $afterUndo->json('data.0.paid_total'));
        $this->assertSame(500.0, (float) $afterUndo->json('data.0.available_to_pay'));
        $this->assertSame([], $afterUndo->json('undoable_payments'));
    }

    public function test_confirmed_individual_payout_undo_expires_after_two_hours(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $organization = Organization::query()->findOrFail($admin->organization_id);
        $this->enableServiceSales($organization);
        $branchId = (int) $admin->branch_id;
        $laborer = $this->createLaborer($admin, 'Undo individual payout', $branchId);
        $weekStart = '2026-12-14';
        $paymentMethodId = (int) PaymentMethod::query()
            ->where('organization_id', $organization->id)
            ->forBranch($branchId)
            ->value('id');

        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/sales/service-laborers/{$laborer->id}/earnings", [
            'branch_id' => $branchId,
            'work_date' => $weekStart,
            'amount' => 250,
        ])->assertCreated();

        $requester = $this->createExpenseRequester($admin, canPayCasuals: true);
        Sanctum::actingAs($requester);
        $response = $this->postJson("/api/v1/sales/service-laborers/{$laborer->id}/payouts", [
            'branch_id' => $branchId,
            'week_start' => $weekStart,
            'paid_on' => '2026-12-20',
            'amount' => 250,
            'payment_method_id' => $paymentMethodId,
            'confirm_paid' => true,
        ])->assertCreated()
            ->assertJsonPath('pending_approval', false)
            ->assertJsonPath('data.status', 'paid');

        $payoutId = (int) $response->json('data.id');
        DB::table('service_laborer_payouts')
            ->where('id', $payoutId)
            ->update(['created_at' => now()->subHours(3)]);

        $this->postJson(
            "/api/v1/sales/service-laborer-payments/payouts/{$payoutId}/undo",
        )->assertUnprocessable()
            ->assertJsonValidationErrors('payout');
        $this->assertDatabaseHas('service_laborer_payouts', [
            'id' => $payoutId,
            'status' => 'paid',
        ]);
    }

    private function createExpenseRequester(
        User $admin,
        bool $canPayCasuals = false,
    ): User
    {
        PermissionMatrixService::ensure();
        $permissionCodes = [
            'centrix_as_mobile.app.access',
            'centrix_as_mobile.orders_card.create',
        ];
        if ($canPayCasuals) {
            $permissionCodes[] = 'centrix_as_mobile.casual_payouts.create';
        }
        $role = Role::query()->create([
            'role_name' => 'Casual Expense Requester '.uniqid(),
            'scope' => 'org',
            'is_active' => true,
        ]);
        $permissionIds = DB::table('permissions')
            ->whereIn('permission_code', $permissionCodes)
            ->pluck('id')
            ->all();
        DB::table('role_permissions')->insert(array_map(
            fn (int $permissionId): array => [
                'role_id' => $role->id,
                'permission_id' => $permissionId,
            ],
            $permissionIds,
        ));
        Cache::forget('role_permission_ids:'.$role->id);

        return User::query()->create([
            'organization_id' => $admin->organization_id,
            'branch_id' => $admin->branch_id,
            'role_id' => $role->id,
            'username' => 'casual_expense_requester_'.uniqid(),
            'password' => Hash::make('password'),
            'full_name' => 'Casual Expense Requester',
            'access_scope' => 'org',
            'is_admin' => false,
            'is_active' => true,
        ]);
    }
}
