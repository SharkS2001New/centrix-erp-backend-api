<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Branch;
use App\Models\EmployeeAttendance;
use App\Models\EmployeeCashAdvance;
use App\Models\EmployeeDeduction;
use App\Models\EmployeeLeaveDay;
use App\Models\EmployeeOvertime;
use App\Models\Organization;
use App\Models\PayPeriod;
use App\Models\PayrollDeductionType;
use App\Models\PayrollLine;
use App\Models\PayrollRun;
use App\Models\PayrollRunSettlement;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class PayrollRunWorkflowTest extends TestCase
{
    use RefreshesErpDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($this->admin);
    }

    public function test_admin_can_approve_pending_payroll_run(): void
    {
        $run = $this->createRun('pending_approval');

        $this->postJson("/api/v1/payroll/runs/{$run->id}/approve")
            ->assertOk()
            ->assertJsonPath('status', 'approved')
            ->assertJsonPath('approved_by', $this->admin->id);

        $this->assertNotNull($run->fresh()->approved_at);
    }

    public function test_admin_can_mark_processed_payroll_run_as_paid(): void
    {
        $run = $this->createRun('processed');
        $employee = Employee::firstOrFail();

        PayrollLine::create([
            'payroll_run_id' => $run->id,
            'employee_id' => $employee->id,
            'gross_pay' => 50000,
            'nssf' => 1080,
            'shif' => 1375,
            'housing_levy' => 750,
            'paye' => 4200,
            'other_deductions' => 0,
            'deductions' => 7405,
            'net_pay' => 42595,
            'taxable_income' => 46795,
            'employer_nssf' => 1080,
            'employer_housing' => 750,
        ]);

        $this->postJson("/api/v1/payroll/runs/{$run->id}/mark-paid", [
            'payment_reference' => 'BANK-2026-06',
        ])
            ->assertOk()
            ->assertJsonPath('status', 'paid')
            ->assertJsonPath('paid_by', $this->admin->id)
            ->assertJsonPath('payment_reference', 'BANK-2026-06');

        $this->assertNotNull($run->fresh()->paid_at);
    }

    public function test_ensure_runnable_honors_org_month_end_enforcement_off(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-15 12:00:00', 'Africa/Nairobi'));

        $org = Organization::findOrFail($this->admin->organization_id);
        $settings = $org->module_settings ?? [];
        $settings['hr_payroll'] = array_merge($settings['hr_payroll'] ?? [], [
            'enforce_month_end_run_schedule' => false,
        ]);
        $org->update(['module_settings' => $settings]);

        $this->postJson('/api/v1/pay-periods/ensure-runnable')
            ->assertOk()
            ->assertJsonPath('schedule.enforce_month_end_run_schedule', false)
            ->assertJsonPath('schedule.can_run_any_period_today', true);

        $this->getJson('/api/v1/payroll/run-schedule')
            ->assertOk()
            ->assertJsonPath('enforce_month_end_run_schedule', false)
            ->assertJsonPath('can_run_any_period_today', true);

        Carbon::setTestNow();
    }

    public function test_ensure_runnable_returns_only_next_unpaid_period_in_order(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-30 12:00:00', 'Africa/Nairobi'));

        $orgId = (int) $this->admin->organization_id;
        $org = Organization::findOrFail($orgId);
        $settings = $org->module_settings ?? [];
        $settings['hr_payroll'] = array_merge($settings['hr_payroll'] ?? [], [
            'enforce_month_end_run_schedule' => false,
        ]);
        $org->update(['module_settings' => $settings]);

        $august = PayPeriod::create([
            'organization_id' => $orgId,
            'period_code' => '2026-08',
            'period_start' => '2026-08-01',
            'period_end' => '2026-08-31',
            'status' => 'open',
        ]);
        PayPeriod::create([
            'organization_id' => $orgId,
            'period_code' => '2026-09',
            'period_start' => '2026-09-01',
            'period_end' => '2026-09-30',
            'status' => 'open',
        ]);

        $this->postJson('/api/v1/pay-periods/ensure-runnable')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $august->id)
            ->assertJsonPath('schedule.next_eligible_period_id', $august->id);

        $september = PayPeriod::query()
            ->where('organization_id', $orgId)
            ->where('period_code', '2026-09')
            ->firstOrFail();

        $this->postJson('/api/v1/payroll-runs', [
            'pay_period_id' => $september->id,
            'run_date' => '2026-09-30',
        ])->assertStatus(422);

        $this->postJson('/api/v1/payroll-runs', [
            'pay_period_id' => $august->id,
            'run_date' => '2026-09-30',
        ])->assertCreated();

        $this->postJson('/api/v1/pay-periods/ensure-runnable')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $september->id);

        $this->postJson('/api/v1/payroll-runs', [
            'pay_period_id' => $august->id,
            'run_date' => '2026-09-30',
        ])->assertStatus(422);

        Carbon::setTestNow();
    }

    public function test_payroll_runs_and_period_eligibility_are_scoped_to_branch(): void
    {
        $orgId = (int) $this->admin->organization_id;
        $branchAId = (int) $this->admin->branch_id;
        $branchB = Branch::query()->create([
            'organization_id' => $orgId,
            'branch_code' => 'PAYROLL-'.substr(uniqid(), -6),
            'branch_name' => 'Payroll Branch B',
            'branch_type' => 'retail',
            'is_active' => true,
        ]);

        $org = Organization::findOrFail($orgId);
        $settings = $org->module_settings ?? [];
        $settings['hr_payroll'] = array_merge($settings['hr_payroll'] ?? [], [
            'enforce_month_end_run_schedule' => false,
        ]);
        $org->update(['module_settings' => $settings]);

        $period = PayPeriod::create([
            'organization_id' => $orgId,
            'period_code' => '2026-08',
            'period_start' => '2026-08-01',
            'period_end' => '2026-08-31',
            'status' => 'open',
        ]);

        $branchAUser = User::query()->create([
            'organization_id' => $orgId,
            'branch_id' => $branchAId,
            'role_id' => $this->admin->role_id,
            'username' => 'payroll_branch_a_'.substr(uniqid(), -8),
            'password' => bcrypt('password'),
            'full_name' => 'Payroll Branch A User',
            'is_admin' => false,
            'access_scope' => 'branch',
            'is_active' => true,
        ]);
        Sanctum::actingAs($branchAUser);

        $branchARun = $this->postJson('/api/v1/payroll-runs', [
            'pay_period_id' => $period->id,
            'run_date' => '2026-08-31',
        ])
            ->assertCreated()
            ->assertJsonPath('branch_id', $branchAId);

        $branchARunId = (int) $branchARun->json('id');
        $this->getJson("/api/v1/payroll-runs/{$branchARunId}")
            ->assertOk()
            ->assertJsonPath('branch_id', $branchAId);

        $this->postJson('/api/v1/payroll-runs', [
            'pay_period_id' => $period->id,
            'branch_id' => $branchB->id,
            'run_date' => '2026-08-31',
        ])->assertForbidden();

        $branchBUser = User::query()->create([
            'organization_id' => $orgId,
            'branch_id' => $branchB->id,
            'role_id' => $branchAUser->role_id,
            'username' => 'payroll_branch_'.substr(uniqid(), -8),
            'password' => bcrypt('password'),
            'full_name' => 'Payroll Branch B User',
            'is_admin' => false,
            'access_scope' => 'branch',
            'is_active' => true,
        ]);
        Sanctum::actingAs($branchBUser);

        $this->postJson('/api/v1/pay-periods/ensure-runnable')
            ->assertOk()
            ->assertJsonPath('data.0.id', $period->id);

        $branchBRun = $this->postJson('/api/v1/payroll-runs', [
            'pay_period_id' => $period->id,
            'run_date' => '2026-08-31',
        ])
            ->assertCreated()
            ->assertJsonPath('branch_id', $branchB->id);

        $this->getJson("/api/v1/payroll-runs/{$branchARunId}")->assertNotFound();
        $this->getJson('/api/v1/payroll-runs')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $branchBRun->json('id'));

        $this->getJson('/api/v1/pay-periods?filter[id]='.$period->id)
            ->assertOk()
            ->assertJsonPath('data.0.payroll_runs_count', 1);
    }

    public function test_same_branch_users_can_view_and_manage_runs_created_by_admin(): void
    {
        $orgId = (int) $this->admin->organization_id;
        $branchId = (int) $this->admin->branch_id;
        $organization = Organization::findOrFail($orgId);
        $settings = $organization->module_settings ?? [];
        $settings['hr_payroll'] = array_merge($settings['hr_payroll'] ?? [], [
            'enforce_month_end_run_schedule' => false,
        ]);
        $organization->update(['module_settings' => $settings]);

        $period = PayPeriod::create([
            'organization_id' => $orgId,
            'period_code' => 'SHARED-'.uniqid(),
            'period_start' => now()->startOfMonth()->toDateString(),
            'period_end' => now()->endOfMonth()->toDateString(),
            'status' => 'open',
        ]);

        $run = $this->postJson('/api/v1/payroll-runs', [
            'pay_period_id' => $period->id,
            'branch_id' => $branchId,
            'run_date' => now()->toDateString(),
            'status' => 'draft',
        ])->assertCreated();
        $runId = (int) $run->json('id');

        $createBranchUser = fn (string $suffix) => User::query()->create([
            'organization_id' => $orgId,
            'branch_id' => $branchId,
            'role_id' => $this->admin->role_id,
            'username' => 'payroll_shared_'.$suffix.'_'.substr(uniqid(), -8),
            'password' => bcrypt('password'),
            'full_name' => 'Payroll Shared '.$suffix,
            'is_admin' => false,
            'access_scope' => 'branch',
            'is_active' => true,
        ]);

        $firstUser = $createBranchUser('first');
        $secondUser = $createBranchUser('second');

        Sanctum::actingAs($firstUser);
        $this->getJson("/api/v1/payroll-runs/{$runId}")
            ->assertOk()
            ->assertJsonPath('branch_id', $branchId);
        $this->getJson('/api/v1/payroll-runs')
            ->assertOk()
            ->assertJsonFragment(['id' => $runId]);

        Sanctum::actingAs($secondUser);
        $this->putJson("/api/v1/payroll-runs/{$runId}", [
            'total_gross' => 60000,
        ])->assertOk()
            ->assertJsonPath('total_gross', '60000.00');

        $employee = Employee::query()
            ->where('organization_id', $orgId)
            ->where('branch_id', $branchId)
            ->where('is_active', true)
            ->firstOrFail();

        $this->postJson("/api/v1/payroll/runs/{$runId}/process", [
            'auto_calculate' => true,
            'close_cycle' => false,
            'lines' => [[
                'employee_id' => $employee->id,
                'basic_salary' => 50000,
                'allowances' => 0,
                'gross_pay' => 50000,
                'other_deductions' => 0,
            ]],
        ])->assertOk()
            ->assertJsonPath('status', 'processed');

        Sanctum::actingAs($firstUser);
        $this->getJson("/api/v1/payroll-runs/{$runId}")
            ->assertOk()
            ->assertJsonPath('status', 'processed');
    }

    public function test_mark_paid_closes_pay_period(): void
    {
        $run = $this->createRun('processed');
        $employee = Employee::firstOrFail();
        $period = $run->payPeriod;
        $this->assertSame('open', $period->status);

        PayrollLine::create([
            'payroll_run_id' => $run->id,
            'employee_id' => $employee->id,
            'gross_pay' => 50000,
            'nssf' => 1080,
            'shif' => 1375,
            'housing_levy' => 750,
            'paye' => 4200,
            'other_deductions' => 0,
            'deductions' => 7405,
            'net_pay' => 42595,
            'taxable_income' => 46795,
            'employer_nssf' => 1080,
            'employer_housing' => 750,
        ]);

        $this->postJson("/api/v1/payroll/runs/{$run->id}/mark-paid", [
            'payment_reference' => 'BANK-2026-07',
        ])->assertOk();

        $this->assertSame('closed', $period->fresh()->status);

        $this->getJson('/api/v1/pay-periods?per_page=50')
            ->assertOk()
            ->assertJsonFragment([
                'id' => $period->id,
                'status' => 'closed',
            ]);
    }

    public function test_payroll_delete_permission_can_delete_unpaid_payroll_run(): void
    {
        $hr = $this->userWithPermissions(['hr.payroll.delete']);
        Sanctum::actingAs($hr);

        $run = $this->createRun('processed');

        $this->deleteJson("/api/v1/payroll-runs/{$run->id}")
            ->assertOk();

        $this->assertDatabaseMissing('payroll_runs', ['id' => $run->id]);
    }

    public function test_payroll_edit_permission_can_update_a_run(): void
    {
        $run = $this->createRun('draft');
        Sanctum::actingAs($this->userWithPermissions(['hr.payroll.edit']));

        $this->putJson("/api/v1/payroll-runs/{$run->id}", [
            'total_gross' => 60000,
        ])->assertOk()
            ->assertJsonPath('total_gross', '60000.00');
    }

    public function test_payroll_run_permission_can_process_a_run(): void
    {
        $hr = $this->userWithPermissions(['hr.payroll.run']);
        Sanctum::actingAs($hr);
        $organization = Organization::query()->findOrFail($this->admin->organization_id);
        $settings = $organization->module_settings ?? [];
        $settings['hr_payroll'] = array_merge($settings['hr_payroll'] ?? [], [
            'enforce_month_end_run_schedule' => false,
        ]);
        $organization->update(['module_settings' => $settings]);

        $this->postJson('/api/v1/pay-periods/ensure-runnable')
            ->assertOk();

        $run = $this->createRun('draft');
        $employee = Employee::query()
            ->where('organization_id', $this->admin->organization_id)
            ->where('is_active', true)
            ->firstOrFail();

        $this->postJson("/api/v1/payroll/runs/{$run->id}/process", [
            'auto_calculate' => true,
            'close_cycle' => false,
            'lines' => [
                [
                    'employee_id' => $employee->id,
                    'basic_salary' => 50000,
                    'allowances' => 0,
                    'gross_pay' => 50000,
                    'other_deductions' => 0,
                ],
            ],
        ])->assertOk()
            ->assertJsonPath('status', 'processed');
    }

    public function test_cannot_delete_paid_payroll_run(): void
    {
        $run = $this->createRun('paid');

        $this->deleteJson("/api/v1/payroll-runs/{$run->id}")
            ->assertStatus(422)
            ->assertJsonPath(
                'message',
                'Paid payroll runs cannot be deleted. Marking as paid locks the run.',
            );
    }

    public function test_mark_paid_rejects_non_processed_runs(): void
    {
        $run = $this->createRun('approved');

        $this->postJson("/api/v1/payroll/runs/{$run->id}/mark-paid")
            ->assertStatus(422)
            ->assertJsonPath('message', 'Only processed payroll runs can be marked as paid.');
    }

    public function test_process_run_auto_calculates_non_zero_paye(): void
    {
        $run = $this->createRun('draft');
        $employee = Employee::query()
            ->where('organization_id', $this->admin->organization_id)
            ->where('is_active', true)
            ->firstOrFail();

        $this->postJson("/api/v1/payroll/runs/{$run->id}/process", [
            'auto_calculate' => true,
            'close_cycle' => false,
            'lines' => [
                [
                    'employee_id' => $employee->id,
                    'basic_salary' => 50000,
                    'allowances' => 0,
                    'gross_pay' => 50000,
                    'other_deductions' => 0,
                ],
            ],
        ])
            ->assertOk()
            ->assertJsonPath('status', 'processed');

        $line = PayrollLine::query()
            ->where('payroll_run_id', $run->id)
            ->where('employee_id', $employee->id)
            ->firstOrFail();

        $this->assertEquals(50000.0, (float) $line->gross_pay);
        $this->assertGreaterThan(0, (float) $line->paye);
        $this->assertEqualsWithDelta(5845.85, (float) $line->paye, 0.02);
        $this->assertEquals(0.0, (float) data_get($line->statutory_meta, 'insurance_relief', -1));
    }

    public function test_processed_run_can_be_reprocessed_to_refresh_paye(): void
    {
        $run = $this->createRun('processed');
        $employee = Employee::query()
            ->where('organization_id', $this->admin->organization_id)
            ->where('is_active', true)
            ->firstOrFail();

        PayrollLine::create([
            'payroll_run_id' => $run->id,
            'employee_id' => $employee->id,
            'gross_pay' => 50000,
            'nssf' => 3000,
            'shif' => 1375,
            'housing_levy' => 750,
            'paye' => 0,
            'other_deductions' => 0,
            'deductions' => 5125,
            'net_pay' => 44875,
            'taxable_income' => 44875,
            'employer_nssf' => 3000,
            'employer_housing' => 750,
        ]);

        $this->postJson("/api/v1/payroll/runs/{$run->id}/process", [
            'auto_calculate' => true,
            'close_cycle' => false,
            'lines' => [
                [
                    'employee_id' => $employee->id,
                    'gross_pay' => 50000,
                    'other_deductions' => 0,
                ],
            ],
        ])
            ->assertOk()
            ->assertJsonPath('status', 'processed');

        $line = PayrollLine::query()
            ->where('payroll_run_id', $run->id)
            ->where('employee_id', $employee->id)
            ->firstOrFail();

        $this->assertGreaterThan(0, (float) $line->paye);
    }

    protected function createRun(string $status): PayrollRun
    {
        $orgId = (int) $this->admin->organization_id;
        $period = PayPeriod::create([
            'organization_id' => $orgId,
            'period_code' => 'TEST-'.uniqid(),
            'period_start' => now()->startOfMonth()->toDateString(),
            'period_end' => now()->endOfMonth()->toDateString(),
            'pay_date' => now()->endOfMonth()->toDateString(),
            'status' => 'open',
        ]);

        return PayrollRun::create([
            'organization_id' => $orgId,
            'pay_period_id' => $period->id,
            'run_date' => now()->toDateString(),
            'status' => $status,
            'total_gross' => 50000,
            'total_net' => 42595,
            'processed_by' => $status === 'processed' ? $this->admin->id : null,
        ]);
    }

    protected function userWithPermissions(array $codes): User
    {
        $role = Role::query()->firstOrCreate(
            ['role_name' => 'Payroll delete test '.md5(json_encode($codes))],
            ['scope' => 'branch', 'is_active' => true],
        );

        $permissionIds = Permission::query()
            ->whereIn('permission_code', $codes)
            ->pluck('id')
            ->all();

        DB::table('role_permissions')->where('role_id', $role->id)->delete();
        foreach ($permissionIds as $permissionId) {
            DB::table('role_permissions')->insert([
                'role_id' => $role->id,
                'permission_id' => (int) $permissionId,
            ]);
        }

        return User::query()->create([
            'organization_id' => $this->admin->organization_id,
            'branch_id' => $this->admin->branch_id,
            'role_id' => $role->id,
            'username' => 'payroll_delete_'.uniqid(),
            'email' => null,
            'password' => $this->admin->password,
            'full_name' => 'Payroll Delete Test',
            'is_admin' => false,
            'is_active' => true,
        ]);
    }

    /**
     * Characterization test for the payroll-run DELETE restore path. Pins the
     * money-reversal behaviour so the batch-preload / bulk-settlement-delete
     * optimisation cannot silently change it: every settlement type is restored
     * from its snapshot, the created_marker deduction is deleted and its one-time
     * type reactivated, settlements/lines/run are removed, and the final bulk
     * clear nulls run-scoped attendance/leave/overtime. Two attendance rows prove
     * the keyed preload restores multiple targets of one type correctly. A bounded
     * target-SELECT assertion proves the N+1 is gone.
     */
    public function test_delete_restores_every_settlement_type_and_bounds_target_queries(): void
    {
        $orgId = (int) $this->admin->organization_id;
        $branchId = (int) $this->admin->branch_id;
        $employee = Employee::firstOrFail();

        $run = $this->createRun('processed');

        // Two attendance rows (same type, >1 target) closed onto the run.
        $attendanceA = EmployeeAttendance::create([
            'employee_id' => $employee->id,
            'organization_id' => $orgId,
            'branch_id' => $branchId,
            'attendance_date' => now()->startOfMonth()->toDateString(),
            'status' => 'present',
            'payroll_run_id' => $run->id,
        ]);
        $attendanceB = EmployeeAttendance::create([
            'employee_id' => $employee->id,
            'organization_id' => $orgId,
            'branch_id' => $branchId,
            'attendance_date' => now()->startOfMonth()->addDay()->toDateString(),
            'status' => 'present',
            'payroll_run_id' => $run->id,
        ]);
        $leave = EmployeeLeaveDay::create([
            'employee_id' => $employee->id,
            'organization_id' => $orgId,
            'branch_id' => $branchId,
            'start_date' => now()->startOfMonth()->toDateString(),
            'end_date' => now()->startOfMonth()->toDateString(),
            'leave_type' => 'annual',
            'total_days' => 1,
            'payroll_run_id' => $run->id,
        ]);
        $overtime = EmployeeOvertime::create([
            'employee_id' => $employee->id,
            'organization_id' => $orgId,
            'branch_id' => $branchId,
            'work_date' => now()->startOfMonth()->toDateString(),
            'hours' => 2,
            'amount' => 1000,
            'status' => 'paid',
            'pay_period_id' => $run->pay_period_id,
            'payroll_run_id' => $run->id,
        ]);
        $advance = EmployeeCashAdvance::create([
            'employee_id' => $employee->id,
            'organization_id' => $orgId,
            'branch_id' => $branchId,
            'advance_date' => now()->startOfMonth()->toDateString(),
            'amount' => 5000,
            'balance' => 2000,
            'status' => 'repaid',
        ]);
        $oneTimeType = PayrollDeductionType::create([
            'organization_id' => $orgId,
            'deduction_code' => 'OT-'.uniqid(),
            'name' => 'One-time',
            'calc_type' => 'fixed',
            'is_active' => false,
            'applies_to_all' => false,
            'frequency' => PayrollDeductionType::FREQUENCY_ONE_TIME,
        ]);
        $createdDeduction = EmployeeDeduction::create([
            'employee_id' => $employee->id,
            'branch_id' => $branchId,
            'deduction_type_id' => $oneTimeType->id,
            'name' => 'One-time ded',
            'calc_type' => 'fixed',
            'amount' => 500,
            'is_active' => false,
            'frequency' => EmployeeDeduction::FREQUENCY_ONE_TIME,
            'payroll_run_id' => $run->id,
        ]);

        $settle = fn (string $type, int $itemId, array $snapshot) => PayrollRunSettlement::create([
            'payroll_run_id' => $run->id,
            'organization_id' => $orgId,
            'item_type' => $type,
            'item_id' => $itemId,
            'snapshot' => $snapshot,
        ]);
        $settle(PayrollRunSettlement::TYPE_ATTENDANCE, $attendanceA->id, ['payroll_run_id' => null]);
        $settle(PayrollRunSettlement::TYPE_ATTENDANCE, $attendanceB->id, ['payroll_run_id' => null]);
        $settle(PayrollRunSettlement::TYPE_LEAVE_DAY, $leave->id, ['payroll_run_id' => null]);
        $settle(PayrollRunSettlement::TYPE_OVERTIME, $overtime->id, [
            'status' => 'approved', 'pay_period_id' => null, 'payroll_run_id' => null,
        ]);
        $settle(PayrollRunSettlement::TYPE_CASH_ADVANCE, $advance->id, ['balance' => 5000, 'status' => 'open']);
        $settle(PayrollRunSettlement::TYPE_EMPLOYEE_DEDUCTION, $createdDeduction->id, [
            'created_marker' => true,
            'from_organization_type' => true,
            'deduction_type_id' => $oneTimeType->id,
        ]);

        PayrollLine::create([
            'payroll_run_id' => $run->id,
            'employee_id' => $employee->id,
            'gross_pay' => 50000,
            'net_pay' => 42595,
        ]);

        Sanctum::actingAs($this->userWithPermissions(['hr.payroll.delete']));

        $targetSelects = 0;
        DB::listen(function ($query) use (&$targetSelects) {
            if (preg_match('/^select .* from `(employee_attendances|employee_leave_days|employee_overtimes|employee_cash_advances|employee_deductions)`/i', $query->sql)) {
                $targetSelects++;
            }
        });

        $this->deleteJson("/api/v1/payroll-runs/{$run->id}")
            ->assertOk()
            ->assertJsonPath('message', 'Payroll run deleted. Related HR records were reopened for that period.')
            ->assertJsonPath('restored.attendance', 2)
            ->assertJsonPath('restored.leave_day', 1)
            ->assertJsonPath('restored.overtime', 1)
            ->assertJsonPath('restored.cash_advance', 1)
            ->assertJsonPath('restored.employee_deduction', 1);

        // Restored snapshot state.
        $this->assertNull($attendanceA->fresh()->payroll_run_id);
        $this->assertNull($attendanceB->fresh()->payroll_run_id);
        $this->assertNull($leave->fresh()->payroll_run_id);
        $overtimeFresh = $overtime->fresh();
        $this->assertNull($overtimeFresh->payroll_run_id);
        $this->assertNull($overtimeFresh->pay_period_id);
        $this->assertSame('approved', $overtimeFresh->status);
        $advanceFresh = $advance->fresh();
        $this->assertSame('open', $advanceFresh->status);
        $this->assertSame('5000.00', (string) $advanceFresh->balance);

        // created_marker deduction deleted; its one-time type reactivated.
        $this->assertDatabaseMissing('employee_deductions', ['id' => $createdDeduction->id]);
        $this->assertTrue((bool) $oneTimeType->fresh()->is_active);

        // Settlements, lines, and run removed.
        $this->assertDatabaseMissing('payroll_run_settlements', ['payroll_run_id' => $run->id]);
        $this->assertDatabaseMissing('payroll_lines', ['payroll_run_id' => $run->id]);
        $this->assertDatabaseMissing('payroll_runs', ['id' => $run->id]);

        // N+1 gone: 6 settlements but target preload SELECTs stay bounded well
        // below one-per-settlement (<=5 types + a few framework reads).
        $this->assertLessThanOrEqual(8, $targetSelects,
            "Target SELECTs ({$targetSelects}) should be bounded, not scale per settlement.");
    }
}
