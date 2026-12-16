<?php

namespace App\Services\Payroll;

use App\Models\Employee;
use App\Models\PayrollRun;
use App\Models\PayrollRunSettlement;
use App\Services\Attendance\AttendanceDayPolicy;

class PayrollAutoProcessService
{
    public function __construct(
        protected PayrollEarningsService $earnings,
        protected AttendanceDayPolicy $dayPolicy,
    ) {}

    /**
     * @param  array{
     *   department_id?: int|null,
     *   exclude_employee_ids?: list<int>,
     *   include_allowances?: bool,
     *   include_other_deductions?: bool,
     *   include_deductions?: bool,
     *   include_overtime?: bool,
     *   use_attendance_proration?: bool
     * }  $options
     * @param  (callable(int $done, int $total, string $employeeName): void)|null  $onProgress
     * @return array{lines: list<array<string, mixed>>, skipped: list<array<string, mixed>>}
     */
    public function buildLines(PayrollRun $run, ?int $orgId, array $options = [], ?callable $onProgress = null): array
    {
        $period = $run->payPeriod;
        if (! $period) {
            return ['lines' => [], 'skipped' => []];
        }

        // Re-open attendance/leave/OT from a prior process so earnings see current waivers.
        if (PayrollRunSettlement::query()->where('payroll_run_id', $run->id)->exists()) {
            app(PayrollCycleSettlementService::class)->restoreForRun($run, deletingRun: false);
        }

        $servicePayroll = (bool) ($options['service_payroll'] ?? false);
        $earningsOptions = [
            'include_allowances' => (bool) ($options['include_allowances'] ?? true),
            'include_other_deductions' => (bool) (
                $options['include_other_deductions']
                ?? $options['include_deductions']
                ?? true
            ),
            'include_overtime' => (bool) ($options['include_overtime'] ?? true),
            'use_attendance_proration' => $servicePayroll
                ? false
                : (bool) ($options['use_attendance_proration'] ?? true),
            'service_payroll' => $servicePayroll,
        ];

        $departmentId = $options['department_id'] ?? null;
        $excludeIds = array_values(array_unique(array_filter(array_map(
            'intval',
            is_array($options['exclude_employee_ids'] ?? null) ? $options['exclude_employee_ids'] : [],
        ))));

        $employees = Employee::query()
            ->when($orgId, fn ($q) => $q->where('organization_id', $orgId))
            ->when(
                $run->branch_id !== null && ! $servicePayroll,
                fn ($q) => $q->where('branch_id', (int) $run->branch_id),
            )
            ->where('is_driving_school_staff', false)
            ->when($departmentId, fn ($q) => $q->where('department_id', $departmentId))
            ->when($excludeIds !== [], fn ($q) => $q->whereNotIn('id', $excludeIds))
            ->when(
                $run->branch_id !== null && $servicePayroll,
                fn ($q) => $q->where(fn ($scope) => $scope
                    ->where('branch_id', (int) $run->branch_id)
                    ->orWhereNull('branch_id')),
            )
            ->where('is_active', true)
            ->when(! $servicePayroll, fn ($q) => $q
                ->where('employment_status', 'active')
                ->where('base_salary', '>', 0))
            ->when($servicePayroll, fn ($q) => $q->where(fn ($scope) => $scope
                ->where('employment_status', 'active')
                ->orWhereNull('employment_status')))
            ->orderBy('full_name')
            ->get();

        $this->dayPolicy->primeScheduleContext(
            $employees,
            $period->period_start->format('Y-m-d'),
            $period->period_end->format('Y-m-d'),
        );

        $lines = [];
        $skipped = [];
        $total = $employees->count();
        $done = 0;

        foreach ($employees as $employee) {
            $done++;
            $name = (string) ($employee->full_name ?: trim($employee->first_name.' '.$employee->last_name) ?: ('#'.$employee->id));
            if ($onProgress) {
                $onProgress($done, max(1, $total), $name);
            }

            if (! $employee->shift_id && ! $servicePayroll) {
                $skipped[] = [
                    'employee_id' => $employee->id,
                    'name' => $employee->full_name,
                    'reason' => 'No work shift assigned',
                ];

                continue;
            }

            $built = $this->earnings->buildLineInput($employee, $period, $earningsOptions);
            if ($built === null) {
                $skipped[] = [
                    'employee_id' => $employee->id,
                    'name' => $employee->full_name,
                    'reason' => $servicePayroll
                        ? 'No salary or service commission in these dates'
                        : 'No scheduled work days in pay period',
                ];

                continue;
            }

            $lines[] = $built;
        }

        $this->dayPolicy->clearScheduleContext();

        return compact('lines', 'skipped');
    }
}
