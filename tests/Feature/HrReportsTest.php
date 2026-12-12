<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class HrReportsTest extends TestCase
{
    use RefreshesErpDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($this->user);
    }

    public function test_hr_reports_catalog_lists_all_hr_reports(): void
    {
        $response = $this->getJson('/api/v1/reports/');
        $response->assertOk();

        $hr = $response->json('hr') ?? [];
        $keys = array_column($hr, 'key');

        $this->assertContains('leave-balance', $keys);
        $this->assertContains('payroll-summary', $keys);
        $this->assertContains('statutory-deductions', $keys);
        $this->assertContains('bank-transfer', $keys);
        $this->assertContains('nssf-remittance', $keys);
        $this->assertContains('other-deductions', $keys);
        $this->assertContains('cash-advances', $keys);
        $this->assertContains('staff-turnover', $keys);
        $this->assertContains('headcount', $keys);
        $this->assertContains('contract-expiry', $keys);
        $this->assertContains('hr-dashboard-kpi', $keys);
    }

    public function test_hr_user_can_access_leave_balance_report(): void
    {
        $this->getJson('/api/v1/reports/leave-balance')
            ->assertOk()
            ->assertJsonStructure(['data', 'current_page']);
    }

    public function test_hr_user_can_access_headcount_report(): void
    {
        $this->getJson('/api/v1/reports/headcount')
            ->assertOk()
            ->assertJsonStructure(['data', 'current_page']);
    }

    public function test_hr_user_can_access_nssf_remittance_report(): void
    {
        $this->getJson('/api/v1/reports/nssf-remittance')
            ->assertOk()
            ->assertJsonStructure(['data', 'current_page']);
    }

    public function test_hr_user_can_access_other_deductions_report(): void
    {
        $this->getJson('/api/v1/reports/other-deductions')
            ->assertOk()
            ->assertJsonStructure(['data', 'current_page']);
    }

    public function test_hr_user_can_access_cash_advances_report_with_date_range(): void
    {
        $this->getJson('/api/v1/reports/cash-advances?from_date=2026-01-01&to_date=2026-08-27')
            ->assertOk()
            ->assertJsonStructure(['data', 'current_page']);
    }

    public function test_hr_dashboard_kpis_follow_selected_and_limited_branch_scope(): void
    {
        $organizationId = (int) $this->user->organization_id;
        $branchA = DB::table('branches')->insertGetId([
            'organization_id' => $organizationId,
            'branch_code' => 'HR-KPI-A-'.uniqid(),
            'branch_name' => 'HR KPI Branch A',
        ]);
        $branchB = DB::table('branches')->insertGetId([
            'organization_id' => $organizationId,
            'branch_code' => 'HR-KPI-'.uniqid(),
            'branch_name' => 'HR KPI Branch B',
        ]);
        $departmentA = DB::table('departments')->insertGetId([
            'organization_id' => $organizationId,
            'department_code' => 'HR-KPI-A-'.uniqid(),
            'department_name' => 'HR KPI Branch A Department',
            'is_active' => 1,
        ]);
        $departmentB = DB::table('departments')->insertGetId([
            'organization_id' => $organizationId,
            'department_code' => 'HR-KPI-B-'.uniqid(),
            'department_name' => 'HR KPI Branch B Department',
            'is_active' => 1,
        ]);

        $employeeA = DB::table('employees')->insertGetId([
            'organization_id' => $organizationId,
            'branch_id' => $branchA,
            'department_id' => $departmentA,
            'employee_code' => 'HR-KPI-A-'.uniqid(),
            'full_name' => 'HR KPI Branch A Employee',
            'employment_status' => 'active',
            'employment_type' => 'permanent',
            'contract_end_date' => now()->addDays(30)->toDateString(),
            'base_salary' => 2300,
            'is_active' => 1,
        ]);
        $employeeB = DB::table('employees')->insertGetId([
            'organization_id' => $organizationId,
            'branch_id' => $branchB,
            'department_id' => $departmentB,
            'employee_code' => 'HR-KPI-B-'.uniqid(),
            'full_name' => 'HR KPI Branch B Employee',
            'employment_status' => 'active',
            'employment_type' => 'permanent',
            'contract_end_date' => now()->addDays(30)->toDateString(),
            'base_salary' => 5100,
            'is_active' => 1,
        ]);
        DB::table('employees')->insert([
            'organization_id' => $organizationId,
            'branch_id' => $branchA,
            'department_id' => $departmentA,
            'employee_code' => 'HR-KPI-EXPIRED-'.uniqid(),
            'full_name' => 'HR KPI Expired Contract Employee',
            'employment_status' => 'active',
            'employment_type' => 'permanent',
            'contract_end_date' => now()->subDays(30)->toDateString(),
            'base_salary' => 0,
            'is_active' => 1,
        ]);
        DB::table('employees')->insert([
            'organization_id' => $organizationId,
            'branch_id' => $branchB,
            'department_id' => $departmentB,
            'employee_code' => 'HR-KPI-SEP-'.uniqid(),
            'full_name' => 'HR KPI Separated Employee',
            'employment_status' => 'terminated',
            'employment_type' => 'permanent',
            'base_salary' => 0,
            'is_active' => 0,
        ]);

        $periodId = DB::table('pay_periods')->insertGetId([
            'organization_id' => $organizationId,
            'period_code' => 'HR-KPI-'.uniqid(),
            'period_start' => now()->startOfMonth()->toDateString(),
            'period_end' => now()->endOfMonth()->toDateString(),
            'status' => 'closed',
        ]);
        DB::table('payroll_runs')->insert([
            'organization_id' => $organizationId,
            'pay_period_id' => $periodId,
            'branch_id' => $branchA,
            'run_date' => now()->toDateString(),
            'status' => 'paid',
        ]);
        DB::table('payroll_runs')->insert([
            'organization_id' => $organizationId,
            'pay_period_id' => $periodId,
            'branch_id' => $branchB,
            'run_date' => now()->toDateString(),
            'status' => 'processed',
        ]);
        $globalRunId = DB::table('payroll_runs')->insertGetId([
            'organization_id' => $organizationId,
            'pay_period_id' => $periodId,
            'branch_id' => null,
            'run_date' => now()->toDateString(),
            'status' => 'processed',
        ]);
        DB::table('payroll_lines')->insert([
            'payroll_run_id' => $globalRunId,
            'employee_id' => $employeeA,
        ]);
        DB::table('payroll_lines')->insert([
            'payroll_run_id' => $globalRunId,
            'employee_id' => $employeeB,
        ]);

        $branchResponse = $this->getJson("/api/v1/reports/hr-dashboard-kpi?branch_id={$branchA}")
            ->assertOk();
        $branchRow = $branchResponse->json('data.0');
        $this->assertSame(2, (int) $branchRow['total_employees']);
        $this->assertSame(2, (int) $branchRow['active_employees']);
        $this->assertSame(1, (int) $branchRow['department_count']);
        $this->assertEqualsWithDelta(2300, (float) $branchRow['monthly_base_payroll'], 0.01);
        $this->assertSame(1, (int) $branchRow['contracts_expiring_90d']);
        $this->assertSame(0, (int) $branchRow['separated_employees']);
        $this->assertSame(2, (int) $branchRow['processed_payroll_runs']);

        $branchUser = User::create([
            'organization_id' => $organizationId,
            'branch_id' => $branchA,
            'role_id' => $this->user->role_id,
            'username' => 'hr_kpi_branch_'.uniqid(),
            'password' => bcrypt('password'),
            'full_name' => 'HR KPI Branch User',
            'access_scope' => 'branch',
            'is_active' => true,
            'is_admin' => false,
            'login_channels' => ['backoffice'],
        ]);
        Sanctum::actingAs($branchUser);

        $this->getJson('/api/v1/reports/hr-dashboard-kpi')
            ->assertOk()
            ->assertJsonPath('data.0.total_employees', 2)
            ->assertJsonPath('data.0.processed_payroll_runs', 2);

        Sanctum::actingAs($this->user);
        $this->getJson('/api/v1/reports/hr-dashboard-kpi')
            ->assertOk()
            ->assertJsonPath('data.0.total_employees', 5)
            ->assertJsonPath('data.0.contracts_expiring_90d', 2);
    }
}
