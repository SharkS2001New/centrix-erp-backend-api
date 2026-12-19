<?php

namespace App\Services\Payroll;

use App\Models\Employee;
use App\Models\EmployeeAllowance;
use App\Models\EmployeeAttendance;
use App\Models\EmployeeLeaveDay;
use App\Models\EmployeeOvertime;
use App\Models\PayPeriod;
use App\Models\SaleItem;
use App\Models\Spa\SpaService;
use App\Services\Attendance\AttendanceDayPolicy;
use App\Services\Attendance\AttendanceDayReconciler;
use App\Services\Attendance\LeaveRequestCalculator;
use App\Services\Hr\HrPayrollSettingsResolver;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

class PayrollEarningsService
{
    /**
     * Early-leave / clock noise below this (minutes) is ignored for hourly holds.
     * Day pay uses full day or half day only — never a fractional "0.05 absent".
     */
    public const HOURLY_DEDUCTION_MINUTE_GRACE = 15;

    public function __construct(
        protected AttendanceDayPolicy $dayPolicy,
        protected LeaveRequestCalculator $leaveCalculator,
        protected OvertimeRateCalculator $overtimeRates,
        protected AttendanceDayReconciler $attendanceReconciler,
    ) {}

    /**
     * @param  array{
     *   include_allowances?: bool,
     *   include_other_deductions?: bool,
     *   include_overtime?: bool,
     *   use_attendance_proration?: bool,
     *   service_payroll?: bool
     * }  $options
     * @return array<string, mixed>|null null when employee should be skipped
     */
    public function buildLineInput(Employee $employee, PayPeriod $period, array $options = []): ?array
    {
        $servicePayroll = (bool) ($options['service_payroll'] ?? false);
        if (! $employee->shift_id && ! $servicePayroll) {
            return null;
        }

        $contractBasic = (float) $employee->base_salary;
        if ($contractBasic <= 0 && ! $servicePayroll) {
            return null;
        }

        $includeAllowances = (bool) ($options['include_allowances'] ?? true);
        $includeOther = (bool) ($options['include_other_deductions'] ?? false);
        $includeOvertime = (bool) ($options['include_overtime'] ?? true);
        $useProration = (bool) ($options['use_attendance_proration'] ?? true);
        $hr = HrPayrollSettingsResolver::forOrganizationId((int) $employee->organization_id);
        if ($hr['require_attendance_for_payroll']) {
            $useProration = true;
        }

        $start = $period->period_start->format('Y-m-d');
        $end = $period->period_end->format('Y-m-d');

        $attendanceSummary = $useProration
            ? $this->summarizeAttendance($employee, $start, $end)
            : null;

        if ($hr['require_attendance_for_payroll'] && $attendanceSummary) {
            $paidHours = (float) ($attendanceSummary['paid_hours'] ?? 0);
            $paidLeaveHours = (float) ($attendanceSummary['paid_leave_hours'] ?? 0);
            if ($paidHours <= 0 && $paidLeaveHours <= 0) {
                $attended = (float) ($attendanceSummary['attended_days'] ?? 0);
                $paidLeave = (float) ($attendanceSummary['paid_leave_days'] ?? 0);
                if ($attended <= 0 && $paidLeave <= 0) {
                    return null;
                }
            }
        }

        $expectedHours = (float) ($attendanceSummary['expected_hours'] ?? 0);
        $expectedDays = $attendanceSummary['expected_days'] ?? $this->expectedWorkDays($employee, $start, $end);
        if ($expectedDays <= 0 && $expectedHours <= 0) {
            return null;
        }

        $remainingDays = (float) ($attendanceSummary['remaining_days'] ?? 0);
        $paidHours = $useProration
            ? (float) ($attendanceSummary['paid_hours'] ?? $expectedHours)
            : $expectedHours;

        if ($useProration && $expectedDays > 0) {
            // Payable days: scheduled shift workdays attended or on paid leave through yesterday.
            // Off days are not paid and are not absences. Today is still open.
            $paidDays = round((float) ($attendanceSummary['paid_days'] ?? 0), 2);
            $monthDaysBasis = $this->payrollMonthDaysBasis((int) $employee->organization_id);
            if ($monthDaysBasis === 'fixed_30') {
                // Unpaid leave is excluded from absent_days in summarizeAttendance, but still unpaid.
                $unpaidDays = (float) ($attendanceSummary['absent_days'] ?? 0)
                    + (float) ($attendanceSummary['unpaid_leave_days'] ?? 0);
                $ratio = max(0, (30 - $unpaidDays) / 30);
            } else {
                $ratio = $paidDays / $expectedDays;
            }
            // Lateness / early leave: deduct by the hour after day units are set.
            // Do not fold hour shortfalls into absent_days (that created phantom 0.05 absents).
            $lateMinutes = (int) ($attendanceSummary['late_minutes_total'] ?? 0);
            $periodBasic = round($contractBasic * $ratio, 2);
            if ($lateMinutes > 0 && $expectedHours > 0) {
                $hourHold = round($contractBasic * (($lateMinutes / 60) / $expectedHours), 2);
                $periodBasic = max(0, round($periodBasic - $hourHold, 2));
            }
            $dailyRate = round($contractBasic / $this->monthDayDivisor($monthDaysBasis, $expectedDays), 2);
        } else {
            $periodBasic = $contractBasic;
            $paidDays = $expectedDays;
            $monthDaysBasis = $this->payrollMonthDaysBasis((int) $employee->organization_id);
            $dailyRate = $expectedDays > 0
                ? round($contractBasic / $this->monthDayDivisor($monthDaysBasis, $expectedDays), 2)
                : 0.0;
            $ratio = 1.0;
        }

        if ($servicePayroll) {
            $periodBasic = $this->openedRangeSalary($contractBasic, $start, $end);
            $ratio = $contractBasic > 0 ? round($periodBasic / $contractBasic, 4) : 0.0;
            $paidDays = $this->expectedWorkDays($employee, $start, $end);
        }

        $allowanceBreakdown = $this->resolveAllowances(
            $employee,
            $contractBasic,
            $paidDays,
            $expectedDays,
            $includeAllowances,
            $useProration,
            $ratio,
        );
        $allowances = $allowanceBreakdown['period'];
        $punchOvertime = $includeOvertime
            ? $this->approvedOvertimeInPeriod($employee->id, $start, $end)
            : 0.0;
        $lockedMonthlyOvertime = 0.0;
        if ($includeOvertime && (bool) ($employee->eligible_for_overtime ?? true)) {
            $lockedMonthlyOvertime = max(0, (float) ($employee->monthly_overtime_amount ?? 0));
        }
        $overtimeTotal = round($punchOvertime + $lockedMonthlyOvertime, 2);
        $commission = $this->serviceCommissionForEmployee($employee, $start, $end);
        if ($commission > 0) {
            $allowanceBreakdown['lines'][] = [
                'id' => null,
                'name' => 'Service commission',
                'amount' => $commission,
            ];
            $allowances = round($allowances + $commission, 2);
        }
        if ($servicePayroll && $periodBasic <= 0 && $commission <= 0) {
            return null;
        }

        $grossBeforeOther = round($periodBasic + $allowances + $overtimeTotal, 2);
        $contractGrossForOther = round($contractBasic + $allowanceBreakdown['monthly'] + $commission, 2);
        $other = 0.0;
        $deductionsDetail = [];

        // Cash advances must still run when "include other deductions" is off — the builder
        // already returns early after advances when include_other_deductions_in_payroll is false.
        $hrForOther = $hr;
        if (! $includeOther) {
            $hrForOther = array_merge($hr, ['include_other_deductions_in_payroll' => false]);
        }
        $built = app(PayrollOtherDeductionsBuilder::class)->build(
            $employee,
            $contractGrossForOther,
            $hrForOther,
            $period->period_end?->toDateString() ?? (string) $period->period_end,
        );
        $other = $built['total'];
        $deductionsDetail = $built['detail'];

        $absentDays = (float) ($attendanceSummary['absent_days'] ?? 0);
        $unpaidLeaveDays = (float) ($attendanceSummary['unpaid_leave_days'] ?? 0);
        $lateMinutesTotal = (int) ($attendanceSummary['late_minutes_total'] ?? 0);
        $absentAmount = round($absentDays * $dailyRate, 2);
        $unpaidLeaveAmount = round($unpaidLeaveDays * $dailyRate, 2);
        $latenessAmount = ($lateMinutesTotal > 0 && $expectedHours > 0)
            ? round($contractBasic * (($lateMinutesTotal / 60) / $expectedHours), 2)
            : 0.0;

        return [
            'employee_id' => $employee->id,
            'basic_salary' => $contractBasic,
            'allowances' => $allowances,
            'gross_pay' => $grossBeforeOther,
            'other_deductions' => round($other, 2),
            'payroll_meta' => [
                'contract_monthly_salary' => $contractBasic,
                'period_basic' => $periodBasic,
                'monthly_allowance' => $allowanceBreakdown['monthly'],
                'contract_gross_for_statutory' => $contractGrossForOther,
                'allowance_source' => $allowanceBreakdown['source'],
                'allowance_lines' => $allowanceBreakdown['lines'],
                'allowances_period' => $allowances,
                'expected_work_days' => $expectedDays,
                'scheduled_work_days' => (float) ($attendanceSummary['scheduled_work_days']
                    ?? $attendanceSummary['expected_days']
                    ?? $expectedDays),
                'paid_work_days' => $useProration ? round($paidDays, 2) : $expectedDays,
                'calendar_paid_days' => $useProration ? round($paidDays, 2) : $expectedDays,
                'remaining_days' => $useProration ? round($remainingDays, 2) : 0.0,
                'expected_hours' => round($expectedHours, 2),
                'paid_hours' => round($paidHours, 2),
                'hour_ratio' => round($ratio, 4),
                'daily_rate' => $dailyRate,
                'overtime' => $overtimeTotal,
                'service_commission' => $commission,
                'punch_overtime' => $punchOvertime,
                'locked_monthly_overtime' => $lockedMonthlyOvertime,
                'attendance' => $attendanceSummary,
                'absent_days' => $absentDays,
                'unpaid_leave_days' => $unpaidLeaveDays,
                'unpaid_leave_hours' => (float) ($attendanceSummary['unpaid_leave_hours'] ?? 0),
                'paid_leave_hours' => (float) ($attendanceSummary['paid_leave_hours'] ?? 0),
                'late_minutes_total' => $lateMinutesTotal,
                'early_leave_minutes_total' => (int) ($attendanceSummary['early_leave_minutes_total'] ?? 0),
                // Explicit holds for payroll sheet display (full contract basic − these = period basic effect).
                'absent_amount' => $absentAmount,
                'unpaid_leave_amount' => $unpaidLeaveAmount,
                'lateness_amount' => $latenessAmount,
                'attendance_deduction' => round($absentAmount + $unpaidLeaveAmount + $latenessAmount, 2),
                'deductions_detail' => $deductionsDetail,
                'other_deductions_percent_base' => $contractGrossForOther,
                'other_deductions_not_prorated' => true,
                'use_attendance_proration' => $useProration,
            ],
        ];
    }

    /**
     * @return array{
     *   expected_days: float,
     *   scheduled_work_days: float,
     *   paid_days: float,
     *   remaining_days: float,
     *   rest_days_paid: float,
     *   rest_days_off: float,
     *   attended_days: float,
     *   assumed_future_days: float,
     *   paid_leave_days: float,
     *   unpaid_leave_days: float,
     *   unpaid_leave_hours: float,
     *   absent_days: float,
     *   expected_hours: float,
     *   paid_hours: float,
     *   paid_leave_hours: float,
     *   late_minutes_total: int,
     *   clock_in_late_minutes_total: int,
     *   lunch_late_minutes_total: int,
     *   early_leave_minutes_total: int
     * }
     */
    public function summarizeAttendance(Employee $employee, string $start, string $end): array
    {
        $employee->loadMissing('shift');

        $leaves = EmployeeLeaveDay::query()
            ->where('employee_id', $employee->id)
            ->whereDate('end_date', '>=', $start)
            ->whereDate('start_date', '<=', $end)
            ->whereNull('payroll_run_id')
            ->where(function ($q) {
                $q->where('approval_status', 'approved')
                    ->orWhereNull('approval_status');
            })
            ->get();

        $attendanceByDate = EmployeeAttendance::query()
            ->where('employee_id', $employee->id)
            ->whereDate('attendance_date', '>=', $start)
            ->whereDate('attendance_date', '<=', $end)
            ->whereNull('payroll_run_id')
            ->get()
            ->keyBy(function ($a) {
                $d = $a->attendance_date;
                if ($d instanceof Carbon) {
                    return $d->toDateString();
                }

                return Carbon::parse((string) $d)->toDateString();
            });

        $expected = 0.0;
        $attended = 0.0;
        $remaining = 0.0;
        $restDaysOff = 0.0;
        $paidLeave = 0.0;
        $unpaidLeave = 0.0;
        $deductibleOffDays = 0.0;
        $nonDeductibleOffDays = 0.0;
        $expectedHours = 0.0;
        $paidHours = 0.0;
        $paidLeaveHours = 0.0;
        $unpaidLeaveHours = 0.0;
        $lateMinutesTotal = 0;
        $clockInLateMinutesTotal = 0;
        $lunchLateMinutesTotal = 0;
        $earlyLeaveMinutesTotal = 0;

        $cursor = Carbon::parse($start)->startOfDay();
        $endDay = Carbon::parse($end)->startOfDay();
        $today = Carbon::today();

        while ($cursor->lte($endDay)) {
            $date = $cursor->toDateString();
            $isWorkday = $this->dayPolicy->isScheduledWorkday($employee, $date);
            $dayExpectedHours = $isWorkday
                ? $this->attendanceReconciler->expectedPaidHours($employee, $date)
                : 0.0;

            // Off days (not on the shift / employee work week) are not paid and not absences.
            if (! $isWorkday) {
                $restDaysOff += 1.0;
                $cursor->addDay();

                continue;
            }

            $expected += 1.0;
            $expectedHours += $dayExpectedHours;

            // Today has not ended, and later scheduled days are not paid yet.
            if ($cursor->gte($today)) {
                $remaining += 1.0;
                $cursor->addDay();

                continue;
            }

            $leaveHours = 0.0;
            $leave = $leaves->first(fn (EmployeeLeaveDay $l) => $l->coversDate($date));
            if ($leave) {
                $dayFraction = $leave->dayFraction($dayExpectedHours);
                $leaveHours = $leave->hoursOnCoveredDay($dayExpectedHours);
                $isOff = ($leave->assignment_kind ?? 'leave') === 'off_day';
                if ($this->leaveIsUnpaid($leave)) {
                    $unpaidLeave += $dayFraction;
                    $unpaidLeaveHours += $leaveHours;
                    if ($isOff) {
                        $deductibleOffDays += $dayFraction;
                    }
                } else {
                    $paidLeave += $dayFraction;
                    $paidHours += $leaveHours;
                    $paidLeaveHours += $leaveHours;
                    if ($isOff) {
                        $nonDeductibleOffDays += $dayFraction;
                    }
                }
                // Full-day leave is the whole shift. Hourly / half-day still pay the hours worked.
                if (! $leave->isPartialDay()) {
                    $cursor->addDay();
                    continue;
                }
            }

            $att = $attendanceByDate->get($date);
            if ($att && $this->attendanceCountsAsPaid($att->status)) {
                $storedExpected = $att->expected_hours !== null ? (float) $att->expected_hours : 0.0;
                $dayBasisHours = $storedExpected > 0 ? $storedExpected : $dayExpectedHours;
                $leaveFraction = $dayBasisHours > 0 ? min(1.0, $leaveHours / $dayBasisHours) : 0.0;
                $remainingDay = max(0.0, round(1.0 - $leaveFraction, 2));

                // Present / late = full remaining day. Half day = 0.5. Never hours÷expected
                // fractional days (that produced "present + 0.05 absent").
                $latenessWaived = (bool) ($att->lateness_waived ?? false);
                if ($att->status === 'half_day' && ! $latenessWaived) {
                    $attended += min(0.5, $remainingDay);
                } else {
                    $attended += $remainingDay;
                }

                $dayPaidHours = (float) ($att->hours_worked ?? 0);
                if ($dayBasisHours > 0) {
                    $dayPaidHours = min($dayPaidHours, $dayBasisHours);
                }
                $dayPaidHours = min($dayPaidHours, max(0.0, round($dayBasisHours - $leaveHours, 2)));
                if ($latenessWaived && $dayBasisHours > 0) {
                    $dayPaidHours = max($dayPaidHours, max(0.0, round($dayBasisHours - $leaveHours, 2)));
                }
                $paidHours += $dayPaidHours;

                $clockInLate = (int) ($att->late_minutes ?? 0);
                $lunchLate = (int) ($att->lunch_late_minutes ?? 0);
                $earlyLeave = (int) ($att->early_leave_minutes ?? 0);
                // Early leave is an hourly hold (same bucket as lateness), but it is not
                // clock-in/lunch late — HR "lateness" screens must surface it separately.
                if (! $latenessWaived) {
                    $clockInLateMinutesTotal += $clockInLate;
                    $lunchLateMinutesTotal += $lunchLate;
                    $lateMinutesTotal += $clockInLate + $lunchLate;
                    if ($earlyLeave > self::HOURLY_DEDUCTION_MINUTE_GRACE) {
                        $earlyLeaveMinutesTotal += $earlyLeave;
                        $lateMinutesTotal += $earlyLeave;
                    }
                }
            }

            $cursor->addDay();
        }

        // Paid scheduled workdays through yesterday. Weekly rest days are excluded from expected and absent.
        $paidDays = round($attended + $paidLeave, 2);
        $scheduledDays = round($expected, 2);
        $calendarDays = (float) (Carbon::parse($start)->startOfDay()->diffInDays(Carbon::parse($end)->startOfDay()) + 1);
        // Pay divisor may be fixed_30; display / absence math still uses real scheduled workdays.
        $expectedForPay = $this->payrollMonthDaysBasis((int) $employee->organization_id) === 'fixed_30'
            ? 30.0
            : $scheduledDays;
        $absent = round(max(0, $scheduledDays - $paidDays - $unpaidLeave - $remaining), 2);

        return [
            'expected_days' => $expectedForPay,
            'scheduled_work_days' => $scheduledDays,
            'calendar_days_in_period' => $calendarDays,
            'paid_days' => $paidDays,
            'remaining_days' => round($remaining, 2),
            'rest_days_paid' => 0.0,
            'rest_days_off' => round($restDaysOff, 2),
            'attended_days' => round($attended, 2),
            'assumed_future_days' => round($remaining, 2),
            'paid_leave_days' => round($paidLeave, 2),
            'unpaid_leave_days' => round($unpaidLeave, 2),
            'unpaid_leave_hours' => round($unpaidLeaveHours, 2),
            'deductible_off_days' => round($deductibleOffDays, 2),
            'non_deductible_off_days' => round($nonDeductibleOffDays, 2),
            'absent_days' => $absent,
            'expected_hours' => round($expectedHours, 2),
            'paid_hours' => round($paidHours, 2),
            'paid_leave_hours' => round($paidLeaveHours, 2),
            'late_minutes_total' => $lateMinutesTotal,
            'clock_in_late_minutes_total' => $clockInLateMinutesTotal,
            'lunch_late_minutes_total' => $lunchLateMinutesTotal,
            'early_leave_minutes_total' => $earlyLeaveMinutesTotal,
        ];
    }

    /**
     * Monthly salary for the dates that are open. A full calendar month pays the
     * monthly salary. A shorter range in that month pays the matching share.
     */
    public function openedRangeSalary(float $monthly, string $start, string $end): float
    {
        if ($monthly <= 0) {
            return 0.0;
        }

        $startDay = Carbon::parse($start)->startOfDay();
        $endDay = Carbon::parse($end)->startOfDay();
        $days = $startDay->diffInDays($endDay) + 1;
        if ($startDay->format('Y-m') === $endDay->format('Y-m')) {
            $monthDays = max(1, $startDay->daysInMonth);
            if ($startDay->isSameDay($startDay->copy()->startOfMonth())
                && $endDay->isSameDay($startDay->copy()->endOfMonth())) {
                return round($monthly, 2);
            }

            return round($monthly * min(1, $days / $monthDays), 2);
        }

        return round($monthly * ($days / 30), 2);
    }

    public function expectedWorkDays(Employee $employee, string $start, string $end): float
    {
        if ($this->payrollMonthDaysBasis((int) $employee->organization_id) === 'fixed_30') {
            return 30.0;
        }

        // calendar = actual days in the pay period (inclusive), not scheduled shift days.
        $startDay = Carbon::parse($start)->startOfDay();
        $endDay = Carbon::parse($end)->startOfDay();

        return (float) ($startDay->diffInDays($endDay) + 1);
    }

    protected function payrollMonthDaysBasis(int $organizationId): string
    {
        $hr = HrPayrollSettingsResolver::forOrganizationId($organizationId);

        return ($hr['payroll_month_days_basis'] ?? 'calendar') === 'fixed_30' ? 'fixed_30' : 'calendar';
    }

    protected function monthDayDivisor(string $basis, float $scheduledExpectedDays): float
    {
        if ($basis === 'fixed_30') {
            return 30.0;
        }

        return max(1.0, $scheduledExpectedDays);
    }

    /**
     * @return array{period: float, monthly: float, source: string}
     */
    public function resolveAllowances(
        Employee $employee,
        float $contractBasic,
        float $paidDays,
        float $expectedDays,
        bool $includeAllowances,
        bool $useProration,
        float $hourRatio = 1.0,
    ): array {
        if (! $includeAllowances) {
            return [
                'period' => 0.0,
                'monthly' => 0.0,
                'source' => 'none',
                'lines' => [],
            ];
        }

        $lines = EmployeeAllowance::activeLines($employee->id);
        $monthly = array_sum(array_column($lines, 'amount'));
        $source = 'allowances_module';

        if ($monthly <= 0) {
            $monthly = (float) ($employee->monthly_allowance ?? 0);
            $source = 'employee_field';
            if ($monthly > 0) {
                $lines = [['id' => null, 'name' => 'Monthly allowance', 'amount' => $monthly]];
            } else {
                $source = 'none';
                $lines = [];
            }
        }

        if ($useProration) {
            $ratio = $hourRatio > 0 ? $hourRatio : (($expectedDays > 0) ? ($paidDays / $expectedDays) : 0);
            $periodLines = array_map(fn (array $line) => [
                'id' => $line['id'],
                'name' => $line['name'],
                'amount' => round($line['amount'] * $ratio, 2),
            ], $lines);
            $period = round(array_sum(array_column($periodLines, 'amount')), 2);
        } else {
            $periodLines = $lines;
            $period = round($monthly, 2);
        }

        return [
            'period' => $period,
            'monthly' => round($monthly, 2),
            'source' => $source,
            'lines' => $periodLines,
        ];
    }

    /**
     * Only approved overtime enters payroll. Pending OT must be approved first;
     * rejected/paid rows are excluded.
     */
    public function approvedOvertimeInPeriod(int $employeeId, string $start, string $end): float
    {
        return round((float) EmployeeOvertime::query()
            ->where('employee_id', $employeeId)
            ->where('status', 'approved')
            ->whereNull('pay_period_id')
            ->whereNull('payroll_run_id')
            ->whereDate('work_date', '>=', $start)
            ->whereDate('work_date', '<=', $end)
            ->sum('amount'), 2);
    }

    /**
     * Deductible offs (and unpaid leave) reduce paid days under attendance proration.
     * Non-deductible offs keep pay (counted as paid leave).
     */
    protected function leaveIsUnpaid(EmployeeLeaveDay $leave): bool
    {
        return $leave->deduct_from === 'unpaid' || $leave->leave_type === 'unpaid';
    }

    protected function attendanceCountsAsPaid(?string $status): bool
    {
        return in_array($status, ['present', 'late', 'half_day'], true);
    }

    /**
     * Service commission earned in the pay period. It is part of gross salary.
     */
    public function serviceCommissionForEmployee(Employee $employee, string $start, string $end): float
    {
        if (! Schema::hasTable('sale_items') || ! Schema::hasTable('sales') || ! Schema::hasTable('spa_services')) {
            return 0.0;
        }

        $services = SpaService::query()
            ->where('organization_id', $employee->organization_id)
            ->get(['id', 'commission_percent', 'staff_ids'])
            ->keyBy('id');
        if ($services->isEmpty()) {
            return 0.0;
        }

        $lines = SaleItem::query()
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->where('sales.organization_id', $employee->organization_id)
            ->whereDate('sales.created_at', '>=', $start)
            ->whereDate('sales.created_at', '<=', $end)
            ->where('sale_items.product_code', 'like', 'svc-%')
            ->where(function ($query) {
                $query->whereNull('sales.status')
                    ->orWhereNotIn('sales.status', ['cancelled', 'void', 'voided']);
            })
            ->get([
                'sale_items.product_code',
                'sale_items.amount',
                'sale_items.service_laborer_employee_id',
                'sales.cashier_id',
                'sales.fulfillment_meta',
            ]);

        $total = 0.0;
        foreach ($lines as $line) {
            if (! preg_match('/^svc-(\d+)$/i', (string) $line->product_code, $match)) {
                continue;
            }
            $service = $services->get((int) $match[1]);
            if (! $service) {
                continue;
            }
            $meta = is_string($line->fulfillment_meta)
                ? json_decode($line->fulfillment_meta, true)
                : (array) $line->fulfillment_meta;
            $metaStaff = (int) ($meta['spa']['staff_id'] ?? 0);
            $assigned = array_values(array_filter(array_map('intval', (array) ($service->staff_ids ?? []))));
            $lineStaff = (int) ($line->service_laborer_employee_id ?? 0);
            $staffId = $lineStaff > 0
                ? $lineStaff
                : ($metaStaff > 0
                    ? $metaStaff
                    : (count($assigned) === 1 ? $assigned[0] : null));
            if ($staffId === null && (int) ($employee->user_id ?? 0) === (int) $line->cashier_id) {
                $staffId = (int) $employee->id;
            }
            if ($staffId !== (int) $employee->id) {
                continue;
            }
            $percent = (float) $service->commission_percent;
            if ($percent <= 0) {
                continue;
            }
            $total += round(((float) $line->amount) * $percent / 100, 2);
        }

        return round($total, 2);
    }
}
