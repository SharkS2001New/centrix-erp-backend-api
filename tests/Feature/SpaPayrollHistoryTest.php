<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Organization;
use App\Models\PayPeriod;
use App\Models\PayrollLine;
use App\Models\PayrollRun;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class SpaPayrollHistoryTest extends TestCase
{
    use RefreshesErpDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($this->admin);
    }

    public function test_spa_payroll_history_lists_only_spa_runs_and_returns_saved_deduction_details(): void
    {
        $organizationId = (int) $this->admin->organization_id;
        $organization = Organization::query()->findOrFail($organizationId);
        $organization->forceFill([
            'deployment_profile' => 'spa_kinyozi',
            'enabled_modules' => config('erp.profiles.spa_kinyozi.modules'),
        ])->save();
        $period = PayPeriod::query()->create([
            'organization_id' => $organizationId,
            'period_code' => 'spa-2026-11-01-2026-11-30',
            'period_start' => '2026-11-01',
            'period_end' => '2026-11-30',
            'status' => 'closed',
        ]);
        $regularPeriod = PayPeriod::query()->create([
            'organization_id' => $organizationId,
            'period_code' => '2026-11',
            'period_start' => '2026-11-01',
            'period_end' => '2026-11-30',
            'status' => 'closed',
        ]);
        PayrollRun::query()->create([
            'organization_id' => $organizationId,
            'pay_period_id' => $regularPeriod->id,
            'branch_id' => $this->admin->branch_id,
            'run_date' => '2026-12-01',
            'status' => 'paid',
            'total_gross' => 99999,
            'total_net' => 88888,
        ]);
        $run = PayrollRun::query()->create([
            'organization_id' => $organizationId,
            'pay_period_id' => $period->id,
            'branch_id' => $this->admin->branch_id,
            'run_date' => '2026-12-01',
            'status' => 'paid',
            'total_gross' => 10000,
            'total_net' => 9000,
        ]);
        $employee = Employee::query()
            ->where('organization_id', $organizationId)
            ->where(fn ($query) => $query
                ->where('branch_id', $this->admin->branch_id)
                ->orWhereNull('branch_id'))
            ->firstOrFail();
        PayrollLine::query()->create([
            'payroll_run_id' => $run->id,
            'employee_id' => $employee->id,
            'gross_pay' => 10000,
            'nssf' => 300,
            'shif' => 200,
            'housing_levy' => 100,
            'paye' => 200,
            'other_deductions' => 700,
            'deductions' => 1500,
            'net_pay' => 8500,
            'taxable_income' => 10000,
            'employer_nssf' => 300,
            'employer_housing' => 100,
            'statutory_meta' => [
                'payroll' => [
                    'period_basic' => 9000,
                    'service_commission' => 1000,
                    'deductions_detail' => [
                        [
                            'type' => 'employee_deduction',
                            'id' => 51,
                            'name' => 'Uniform',
                            'amount' => 200,
                        ],
                        [
                            'type' => 'cash_advance',
                            'id' => 61,
                            'name' => 'Cash advance (20 Nov 2026)',
                            'advance_date' => '2026-11-20',
                            'balance_before' => 500,
                            'amount' => 500,
                        ],
                    ],
                ],
            ],
        ]);

        $this->getJson('/api/v1/spa/payroll/history')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $run->id)
            ->assertJsonPath('data.0.period_start', '2026-11-01')
            ->assertJsonPath('data.0.total_net', 8500);

        $this->getJson("/api/v1/spa/payroll/history/{$run->id}")
            ->assertOk()
            ->assertJsonPath('data.run.id', $run->id)
            ->assertJsonPath('data.lines.0.employee_name', $employee->full_name)
            ->assertJsonPath('data.lines.0.deductions_detail.0.name', 'Uniform')
            ->assertJsonPath('data.lines.0.deductions_detail.1.advance_date', '2026-11-20')
            ->assertJsonPath('data.lines.0.deductions_detail.1.balance_before', 500)
            ->assertJsonPath('data.lines.0.nssf', 300)
            ->assertJsonPath('data.lines.0.shif', 200)
            ->assertJsonPath('data.lines.0.housing_levy', 100)
            ->assertJsonPath('data.lines.0.paye', 200);
    }

    public function test_payroll_sheet_returns_saved_rows_and_totals_for_processed_run(): void
    {
        $organizationId = (int) $this->admin->organization_id;
        $organization = Organization::query()->findOrFail($organizationId);
        $organization->forceFill([
            'deployment_profile' => 'spa_kinyozi',
            'enabled_modules' => config('erp.profiles.spa_kinyozi.modules'),
        ])->save();
        $period = PayPeriod::query()->create([
            'organization_id' => $organizationId,
            'period_code' => 'spa-2026-11-01-2026-11-30',
            'period_start' => '2026-11-01',
            'period_end' => '2026-11-30',
            'status' => 'closed',
        ]);
        $run = PayrollRun::query()->create([
            'organization_id' => $organizationId,
            'pay_period_id' => $period->id,
            'branch_id' => $this->admin->branch_id,
            'run_date' => '2026-12-01',
            'status' => 'processed',
            'total_gross' => 10000,
            'total_net' => 8500,
        ]);
        $employee = Employee::query()
            ->where('organization_id', $organizationId)
            ->where(fn ($query) => $query
                ->where('branch_id', $this->admin->branch_id)
                ->orWhereNull('branch_id'))
            ->firstOrFail();
        PayrollLine::query()->create([
            'payroll_run_id' => $run->id,
            'employee_id' => $employee->id,
            'gross_pay' => 10000,
            'nssf' => 300,
            'shif' => 200,
            'housing_levy' => 100,
            'paye' => 200,
            'other_deductions' => 200,
            'deductions' => 1000,
            'net_pay' => 9000,
            'taxable_income' => 10000,
            'employer_nssf' => 300,
            'employer_housing' => 100,
            'statutory_meta' => [
                'payroll' => [
                    'period_basic' => 9000,
                    'service_commission' => 1000,
                    'deductions_detail' => [
                        [
                            'type' => 'employee_deduction',
                            'id' => 51,
                            'name' => 'Uniform',
                            'amount' => 200,
                        ],
                        [
                            'type' => 'cash_advance',
                            'id' => 61,
                            'name' => 'Cash advance',
                            'advance_date' => '2026-11-20',
                            'balance_before' => 500,
                            'amount' => 500,
                        ],
                    ],
                ],
            ],
        ]);

        $this->getJson('/api/v1/spa/payroll-sheet?from=2026-11-01&to=2026-11-30')
            ->assertOk()
            ->assertJsonPath('data.run.id', $run->id)
            ->assertJsonPath('data.staff.0.id', $employee->id)
            ->assertJsonPath('data.staff.0.salary', 9000)
            ->assertJsonPath('data.staff.0.commission', 1000)
            ->assertJsonPath('data.totals.salary', 9000)
            ->assertJsonPath('data.totals.commission', 1000)
            ->assertJsonPath('data.totals.deductions', 200)
            ->assertJsonPath('data.totals.cash_advances', 500);
    }
}
