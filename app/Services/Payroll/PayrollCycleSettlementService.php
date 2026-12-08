<?php

namespace App\Services\Payroll;

use App\Models\EmployeeAttendance;
use App\Models\EmployeeCashAdvance;
use App\Models\EmployeeDeduction;
use App\Models\EmployeeLeaveDay;
use App\Models\EmployeeOvertime;
use App\Models\PayPeriod;
use App\Models\PayrollDeductionType;
use App\Models\PayrollRun;
use App\Models\PayrollRunSettlement;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PayrollCycleSettlementService
{
    /**
     * Close HR items for a processed payroll run (records kept for reporting).
     *
     * @param  array<int, array<string, mixed>>  $lineInputs
     * @param  array{
     *   include_overtime?: bool,
     *   include_other_deductions?: bool
     * }  $options
     * @return array<string, int>
     */
    public function closeForRun(PayrollRun $run, PayPeriod $period, array $lineInputs, array $options = []): array
    {
        return DB::transaction(function () use ($run, $period, $lineInputs, $options) {
            $this->restoreForRun($run, deletingRun: false);

            $counts = [
                'attendance' => 0,
                'overtime' => 0,
                'cash_advance' => 0,
                'employee_deduction' => 0,
                'leave_day' => 0,
            ];

            $includeOvertime = (bool) ($options['include_overtime'] ?? true);
            $includeOther = (bool) ($options['include_other_deductions'] ?? true);

            $start = $period->period_start->format('Y-m-d');
            $end = $period->period_end->format('Y-m-d');
            $employeeIds = collect($lineInputs)->pluck('employee_id')->unique()->filter()->values()->all();
            $orgId = (int) $period->organization_id;
            $runId = (int) $run->id;

            if ($employeeIds === []) {
                return $counts;
            }

            $attendanceRows = EmployeeAttendance::query()
                ->whereIn('employee_id', $employeeIds)
                ->whereDate('attendance_date', '>=', $start)
                ->whereDate('attendance_date', '<=', $end)
                ->whereNull('payroll_run_id')
                ->get();

            foreach ($attendanceRows as $row) {
                $this->recordSettlement($runId, $orgId, PayrollRunSettlement::TYPE_ATTENDANCE, (int) $row->id, [
                    'payroll_run_id' => $row->payroll_run_id,
                ]);
                $row->update(['payroll_run_id' => $runId]);
                $counts['attendance']++;
            }

            $leaveRows = EmployeeLeaveDay::query()
                ->whereIn('employee_id', $employeeIds)
                ->whereDate('end_date', '>=', $start)
                ->whereDate('start_date', '<=', $end)
                ->whereNull('payroll_run_id')
                ->get();

            foreach ($leaveRows as $row) {
                $this->recordSettlement($runId, $orgId, PayrollRunSettlement::TYPE_LEAVE_DAY, (int) $row->id, [
                    'payroll_run_id' => $row->payroll_run_id,
                ]);
                $row->update(['payroll_run_id' => $runId]);
                $counts['leave_day']++;
            }

            if ($includeOvertime) {
                // Settle approved OT only — pending stays open until HR approves it.
                $overtimeRows = EmployeeOvertime::query()
                    ->whereIn('employee_id', $employeeIds)
                    ->where('status', 'approved')
                    ->whereNull('payroll_run_id')
                    ->whereDate('work_date', '>=', $start)
                    ->whereDate('work_date', '<=', $end)
                    ->get();

                foreach ($overtimeRows as $row) {
                    $this->recordSettlement($runId, $orgId, PayrollRunSettlement::TYPE_OVERTIME, (int) $row->id, [
                        'status' => $row->status,
                        'pay_period_id' => $row->pay_period_id,
                        'payroll_run_id' => $row->payroll_run_id,
                    ]);
                    $row->update([
                        'status' => 'paid',
                        'pay_period_id' => $period->id,
                        'payroll_run_id' => $runId,
                    ]);
                    $counts['overtime']++;
                }
            }

            // Cash advances settle whenever they appear on the payslip — not gated by
            // "include other deductions". Cap to the live open balance and treat tiny
            // leftovers as repaid so full_next_cycle actually clears the advance.
            foreach ($lineInputs as $line) {
                foreach ($line['payroll_meta']['deductions_detail'] ?? [] as $item) {
                    if (($item['type'] ?? '') !== 'cash_advance' || empty($item['id'])) {
                        continue;
                    }
                    $advance = EmployeeCashAdvance::find($item['id']);
                    if (! $advance || $advance->status !== 'open') {
                        continue;
                    }
                    $deduct = round((float) ($item['amount'] ?? 0), 2);
                    if ($deduct <= EmployeeCashAdvance::PAYROLL_BALANCE_EPSILON) {
                        continue;
                    }
                    $openBalance = round((float) $advance->balance, 2);
                    $deduct = min($deduct, $openBalance);
                    if ($deduct <= EmployeeCashAdvance::PAYROLL_BALANCE_EPSILON) {
                        continue;
                    }
                    $this->recordSettlement($runId, $orgId, PayrollRunSettlement::TYPE_CASH_ADVANCE, (int) $advance->id, [
                        'balance' => $openBalance,
                        'status' => $advance->status,
                        'amount_deducted' => $deduct,
                    ]);
                    $advance->balance = round(max(0, $openBalance - $deduct), 2);
                    if ($advance->balance <= EmployeeCashAdvance::PAYROLL_BALANCE_EPSILON) {
                        $advance->balance = 0;
                        $advance->status = 'repaid';
                    }
                    $advance->save();
                    $counts['cash_advance']++;
                }
            }

            if ($includeOther) {
                $touchedOneTimeTypeIds = [];
                foreach ($lineInputs as $line) {
                    foreach ($line['payroll_meta']['deductions_detail'] ?? [] as $item) {
                        if (($item['type'] ?? '') === 'cash_advance') {
                            continue;
                        }
                        if (($item['type'] ?? '') === 'employee_deduction' && ! empty($item['id'])) {
                            $deduction = EmployeeDeduction::find($item['id']);
                            $snapshot = [
                                'name' => $item['name'] ?? null,
                                'amount' => (float) ($item['amount'] ?? 0),
                                'employee_id' => (int) ($line['employee_id'] ?? 0),
                                'frequency' => $item['frequency'] ?? null,
                            ];
                            if ($deduction && ($item['frequency'] ?? '') === EmployeeDeduction::FREQUENCY_ONE_TIME) {
                                $snapshot['is_active'] = (bool) $deduction->is_active;
                                $snapshot['payroll_run_id'] = $deduction->payroll_run_id;
                                $snapshot['deduction_type_id'] = $deduction->deduction_type_id;
                                $deduction->update([
                                    'is_active' => false,
                                    'payroll_run_id' => $runId,
                                ]);
                                if ($deduction->deduction_type_id) {
                                    $touchedOneTimeTypeIds[(int) $deduction->deduction_type_id] = true;
                                }
                            }
                            $this->recordSettlement(
                                $runId,
                                $orgId,
                                PayrollRunSettlement::TYPE_EMPLOYEE_DEDUCTION,
                                (int) $item['id'],
                                $snapshot,
                            );
                            $counts['employee_deduction']++;
                        }
                        if (($item['type'] ?? '') === 'organization_deduction'
                            && ! empty($item['id'])
                            && ($item['frequency'] ?? '') === PayrollDeductionType::FREQUENCY_ONE_TIME) {
                            $employeeId = (int) ($line['employee_id'] ?? 0);
                            $typeId = (int) $item['id'];
                            if ($employeeId > 0) {
                                $type = PayrollDeductionType::find($typeId);
                                $marker = EmployeeDeduction::query()
                                    ->where('employee_id', $employeeId)
                                    ->where('deduction_type_id', $typeId)
                                    ->where('frequency', EmployeeDeduction::FREQUENCY_ONE_TIME)
                                    ->first();
                                if (! $marker) {
                                    $marker = EmployeeDeduction::create([
                                        'employee_id' => $employeeId,
                                        'deduction_type_id' => $typeId,
                                        'name' => $type?->name ?? ($item['name'] ?? 'Deduction'),
                                        'calc_type' => $type?->calc_type ?? 'fixed',
                                        'amount' => $type?->calc_type === 'percentage'
                                            ? 0
                                            : (float) ($type?->default_amount ?? $item['amount'] ?? 0),
                                        'percentage' => $type?->calc_type === 'percentage'
                                            ? (float) $type->default_percentage
                                            : null,
                                        'is_active' => false,
                                        'frequency' => EmployeeDeduction::FREQUENCY_ONE_TIME,
                                        'payroll_run_id' => $runId,
                                    ]);
                                } else {
                                    $marker->update([
                                        'is_active' => false,
                                        'payroll_run_id' => $runId,
                                    ]);
                                }
                                $touchedOneTimeTypeIds[$typeId] = true;
                                $this->recordSettlement(
                                    $runId,
                                    $orgId,
                                    PayrollRunSettlement::TYPE_EMPLOYEE_DEDUCTION,
                                    (int) $marker->id,
                                    [
                                        'name' => $item['name'] ?? null,
                                        'amount' => (float) ($item['amount'] ?? 0),
                                        'employee_id' => $employeeId,
                                        'frequency' => EmployeeDeduction::FREQUENCY_ONE_TIME,
                                        'from_organization_type' => true,
                                        'deduction_type_id' => $typeId,
                                        'created_marker' => true,
                                        'is_active' => false,
                                        'payroll_run_id' => null,
                                    ],
                                );
                                $counts['employee_deduction']++;
                            }
                        }
                    }
                }

                foreach (array_keys($touchedOneTimeTypeIds) as $typeId) {
                    $this->deactivateOneTimeTypeIfFullyApplied((int) $typeId);
                }
            }

            return $counts;
        });
    }

    /**
     * Undo cycle close when a payroll run is deleted or re-processed.
     *
     * @return array<string, int>
     */
    public function restoreForRun(PayrollRun $run, bool $deletingRun = true): array
    {
        return DB::transaction(function () use ($run, $deletingRun) {
            $counts = [
                'attendance' => 0,
                'overtime' => 0,
                'cash_advance' => 0,
                'employee_deduction' => 0,
                'leave_day' => 0,
            ];

            $settlements = PayrollRunSettlement::query()
                ->where('payroll_run_id', $run->id)
                ->orderByDesc('id')
                ->get();

            if ($settlements->isEmpty()) {
                return $counts;
            }

            // Batch-preload every target row once per type instead of a find()
            // per settlement (the N+1 that made this run hold its locks for ~25s).
            // Safe to cache because a unique constraint on
            // (payroll_run_id, item_type, item_id) guarantees each target appears
            // at most once per run, these models have no soft-deletes/observers/
            // triggers, and the enclosing REPEATABLE READ transaction fixes the
            // snapshot — so a keyed preload is identical to per-row find(). The
            // restore ORDER (orderByDesc('id')) is preserved.
            $targets = [
                PayrollRunSettlement::TYPE_ATTENDANCE => EmployeeAttendance::query(),
                PayrollRunSettlement::TYPE_LEAVE_DAY => EmployeeLeaveDay::query(),
                PayrollRunSettlement::TYPE_OVERTIME => EmployeeOvertime::query(),
                PayrollRunSettlement::TYPE_CASH_ADVANCE => EmployeeCashAdvance::query(),
                PayrollRunSettlement::TYPE_EMPLOYEE_DEDUCTION => EmployeeDeduction::query(),
            ];
            $preloaded = [];
            foreach ($targets as $type => $query) {
                $ids = $settlements
                    ->where('item_type', $type)
                    ->map(fn (PayrollRunSettlement $s) => (int) $s->item_id)
                    ->all();
                $preloaded[$type] = $ids === []
                    ? collect()
                    : $query->whereKey($ids)->get()->keyBy(fn ($row) => (int) $row->getKey());
            }

            foreach ($settlements as $settlement) {
                $snapshot = $settlement->snapshot ?? [];
                $itemId = (int) $settlement->item_id;
                $row = $preloaded[$settlement->item_type][$itemId] ?? null;

                match ($settlement->item_type) {
                    PayrollRunSettlement::TYPE_ATTENDANCE => $this->restoreAttendanceModel($row, $snapshot, $counts),
                    PayrollRunSettlement::TYPE_LEAVE_DAY => $this->restoreLeaveDayModel($row, $snapshot, $counts),
                    PayrollRunSettlement::TYPE_OVERTIME => $this->restoreOvertimeModel($row, $snapshot, $counts),
                    PayrollRunSettlement::TYPE_CASH_ADVANCE => $this->restoreCashAdvanceModel($row, $snapshot, $counts),
                    PayrollRunSettlement::TYPE_EMPLOYEE_DEDUCTION => $this->restoreEmployeeDeductionModel($row, $snapshot, $counts),
                    default => null,
                };
            }

            // Delete exactly the settlements loaded by this invocation, in one
            // statement, AFTER every restore succeeds. Scoped to the loaded IDs
            // (not just payroll_run_id) so a settlement inserted concurrently is
            // never removed without being restored. All restores + this delete
            // share the transaction, so any throw rolls the whole set back.
            PayrollRunSettlement::query()
                ->where('payroll_run_id', $run->id)
                ->whereKey($settlements->modelKeys())
                ->delete();

            if ($deletingRun) {
                EmployeeAttendance::query()
                    ->where('payroll_run_id', $run->id)
                    ->update(['payroll_run_id' => null]);
                EmployeeLeaveDay::query()
                    ->where('payroll_run_id', $run->id)
                    ->update(['payroll_run_id' => null]);
                EmployeeOvertime::query()
                    ->where('payroll_run_id', $run->id)
                    ->update([
                        'payroll_run_id' => null,
                        'pay_period_id' => null,
                        'status' => 'approved',
                    ]);
            }

            return $counts;
        });
    }

    /**
     * Reopen HR items for specific employees removed from a payroll run (exclude from pay).
     *
     * @param  list<int>  $employeeIds
     * @return array<string, int>
     */
    public function restoreForEmployees(PayrollRun $run, array $employeeIds): array
    {
        $employeeIds = array_values(array_unique(array_filter(array_map('intval', $employeeIds))));
        if ($employeeIds === []) {
            return [
                'attendance' => 0,
                'overtime' => 0,
                'cash_advance' => 0,
                'employee_deduction' => 0,
                'leave_day' => 0,
            ];
        }

        return DB::transaction(function () use ($run, $employeeIds) {
            $counts = [
                'attendance' => 0,
                'overtime' => 0,
                'cash_advance' => 0,
                'employee_deduction' => 0,
                'leave_day' => 0,
            ];

            $attendanceIds = EmployeeAttendance::query()
                ->where('payroll_run_id', $run->id)
                ->whereIn('employee_id', $employeeIds)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
            $leaveIds = EmployeeLeaveDay::query()
                ->where('payroll_run_id', $run->id)
                ->whereIn('employee_id', $employeeIds)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
            $overtimeIds = EmployeeOvertime::query()
                ->where('payroll_run_id', $run->id)
                ->whereIn('employee_id', $employeeIds)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
            $advanceIds = EmployeeCashAdvance::query()
                ->whereIn('employee_id', $employeeIds)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
            $deductionIds = EmployeeDeduction::query()
                ->whereIn('employee_id', $employeeIds)
                ->where('payroll_run_id', $run->id)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $settlements = PayrollRunSettlement::query()
                ->where('payroll_run_id', $run->id)
                ->orderByDesc('id')
                ->get()
                ->filter(function (PayrollRunSettlement $settlement) use (
                    $attendanceIds,
                    $leaveIds,
                    $overtimeIds,
                    $advanceIds,
                    $deductionIds,
                    $employeeIds,
                ) {
                    $itemId = (int) $settlement->item_id;
                    $snapshotEmployee = (int) ($settlement->snapshot['employee_id'] ?? 0);

                    return match ($settlement->item_type) {
                        PayrollRunSettlement::TYPE_ATTENDANCE => in_array($itemId, $attendanceIds, true),
                        PayrollRunSettlement::TYPE_LEAVE_DAY => in_array($itemId, $leaveIds, true),
                        PayrollRunSettlement::TYPE_OVERTIME => in_array($itemId, $overtimeIds, true),
                        PayrollRunSettlement::TYPE_CASH_ADVANCE => in_array($itemId, $advanceIds, true),
                        PayrollRunSettlement::TYPE_EMPLOYEE_DEDUCTION => in_array($itemId, $deductionIds, true)
                            || in_array($snapshotEmployee, $employeeIds, true),
                        default => false,
                    };
                });

            foreach ($settlements as $settlement) {
                $snapshot = $settlement->snapshot ?? [];

                match ($settlement->item_type) {
                    PayrollRunSettlement::TYPE_ATTENDANCE => $this->restoreAttendance((int) $settlement->item_id, $snapshot, $counts),
                    PayrollRunSettlement::TYPE_LEAVE_DAY => $this->restoreLeaveDay((int) $settlement->item_id, $snapshot, $counts),
                    PayrollRunSettlement::TYPE_OVERTIME => $this->restoreOvertime((int) $settlement->item_id, $snapshot, $counts),
                    PayrollRunSettlement::TYPE_CASH_ADVANCE => $this->restoreCashAdvance((int) $settlement->item_id, $snapshot, $counts),
                    PayrollRunSettlement::TYPE_EMPLOYEE_DEDUCTION => $this->restoreEmployeeDeduction((int) $settlement->item_id, $snapshot, $counts),
                    default => null,
                };

                $settlement->delete();
            }

            EmployeeAttendance::query()
                ->where('payroll_run_id', $run->id)
                ->whereIn('employee_id', $employeeIds)
                ->update(['payroll_run_id' => null]);
            EmployeeLeaveDay::query()
                ->where('payroll_run_id', $run->id)
                ->whereIn('employee_id', $employeeIds)
                ->update(['payroll_run_id' => null]);
            EmployeeOvertime::query()
                ->where('payroll_run_id', $run->id)
                ->whereIn('employee_id', $employeeIds)
                ->update([
                    'payroll_run_id' => null,
                    'pay_period_id' => null,
                    'status' => 'approved',
                ]);

            return $counts;
        });
    }

    public static function assertNotPayrollLocked(?int $payrollRunId, string $resourceLabel = 'record'): void
    {
        if ($payrollRunId) {
            throw ValidationException::withMessages([
                'payroll_run_id' => [
                    "This {$resourceLabel} is closed on a processed payroll run. Delete that payroll run first to edit it.",
                ],
            ]);
        }
    }

    protected function recordSettlement(
        int $runId,
        int $orgId,
        string $type,
        int $itemId,
        array $snapshot,
    ): void {
        PayrollRunSettlement::query()->create([
            'payroll_run_id' => $runId,
            'organization_id' => $orgId,
            'item_type' => $type,
            'item_id' => $itemId,
            'snapshot' => $snapshot,
        ]);
    }

    /** @param  array<string, int>  $counts */
    protected function restoreAttendance(int $id, array $snapshot, array &$counts): void
    {
        $this->restoreAttendanceModel(EmployeeAttendance::find($id), $snapshot, $counts);
    }

    /** @param  array<string, int>  $counts */
    protected function restoreAttendanceModel(?EmployeeAttendance $row, array $snapshot, array &$counts): void
    {
        if (! $row) {
            return;
        }
        $row->update(['payroll_run_id' => $snapshot['payroll_run_id'] ?? null]);
        $counts['attendance']++;
    }

    /** @param  array<string, int>  $counts */
    protected function restoreLeaveDay(int $id, array $snapshot, array &$counts): void
    {
        $this->restoreLeaveDayModel(EmployeeLeaveDay::find($id), $snapshot, $counts);
    }

    /** @param  array<string, int>  $counts */
    protected function restoreLeaveDayModel(?EmployeeLeaveDay $row, array $snapshot, array &$counts): void
    {
        if (! $row) {
            return;
        }
        $row->update(['payroll_run_id' => $snapshot['payroll_run_id'] ?? null]);
        $counts['leave_day']++;
    }

    /** @param  array<string, int>  $counts */
    protected function restoreOvertime(int $id, array $snapshot, array &$counts): void
    {
        $this->restoreOvertimeModel(EmployeeOvertime::find($id), $snapshot, $counts);
    }

    /** @param  array<string, int>  $counts */
    protected function restoreOvertimeModel(?EmployeeOvertime $row, array $snapshot, array &$counts): void
    {
        if (! $row) {
            return;
        }
        $row->update([
            'status' => $snapshot['status'] ?? 'approved',
            'pay_period_id' => $snapshot['pay_period_id'] ?? null,
            'payroll_run_id' => $snapshot['payroll_run_id'] ?? null,
        ]);
        $counts['overtime']++;
    }

    /** @param  array<string, int>  $counts */
    protected function restoreEmployeeDeduction(int $id, array $snapshot, array &$counts): void
    {
        $this->restoreEmployeeDeductionModel(EmployeeDeduction::find($id), $snapshot, $counts);
    }

    /** @param  array<string, int>  $counts */
    protected function restoreEmployeeDeductionModel(?EmployeeDeduction $row, array $snapshot, array &$counts): void
    {
        if (! $row) {
            return;
        }

        $typeId = (int) ($snapshot['deduction_type_id'] ?? $row->deduction_type_id ?? 0);

        if (! empty($snapshot['created_marker']) && ! empty($snapshot['from_organization_type'])) {
            $row->delete();
            $counts['employee_deduction']++;
            if ($typeId > 0) {
                $this->reactivateOneTimeType($typeId);
            }

            return;
        }

        if (($snapshot['frequency'] ?? '') === EmployeeDeduction::FREQUENCY_ONE_TIME
            || $row->isOneTime()) {
            $row->update([
                'is_active' => array_key_exists('is_active', $snapshot) ? (bool) $snapshot['is_active'] : true,
                'payroll_run_id' => $snapshot['payroll_run_id'] ?? null,
            ]);
            if ($typeId > 0) {
                $this->reactivateOneTimeType($typeId);
            }
        }

        $counts['employee_deduction']++;
    }

    /**
     * After assigned one-time deductions are fully applied, hide the type from Pending.
     * Org-wide one-time stays active so remaining employees still get it on later runs
     * (per-employee settlement markers prevent double deduction).
     */
    protected function deactivateOneTimeTypeIfFullyApplied(int $typeId): void
    {
        $type = PayrollDeductionType::find($typeId);
        if (! $type || ! $type->isOneTime() || $type->applies_to_all) {
            return;
        }

        $hasPending = EmployeeDeduction::query()
            ->where('deduction_type_id', $typeId)
            ->where('is_active', true)
            ->whereNull('payroll_run_id')
            ->exists();

        if (! $hasPending) {
            $type->update(['is_active' => false]);
        }
    }

    protected function reactivateOneTimeType(int $typeId): void
    {
        $type = PayrollDeductionType::find($typeId);
        if (! $type || ! $type->isOneTime()) {
            return;
        }
        if (! $type->is_active) {
            $type->update(['is_active' => true]);
        }
    }

    /** @param  array<string, int>  $counts */
    protected function restoreCashAdvance(int $id, array $snapshot, array &$counts): void
    {
        $this->restoreCashAdvanceModel(EmployeeCashAdvance::find($id), $snapshot, $counts);
    }

    /** @param  array<string, int>  $counts */
    protected function restoreCashAdvanceModel(?EmployeeCashAdvance $row, array $snapshot, array &$counts): void
    {
        if (! $row) {
            return;
        }
        if (array_key_exists('balance', $snapshot)) {
            $row->balance = round((float) $snapshot['balance'], 2);
        }
        $row->status = $snapshot['status'] ?? 'open';
        $row->save();
        $counts['cash_advance']++;
    }
}
