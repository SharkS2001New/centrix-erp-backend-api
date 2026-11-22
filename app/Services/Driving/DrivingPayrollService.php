<?php

namespace App\Services\Driving;

use App\Models\AttendanceClockDevice;
use App\Models\Branch;
use App\Models\Driving\DrivingPayrollLine;
use App\Models\Driving\DrivingPayrollRun;
use App\Models\Driving\DrivingSalaryPayment;
use App\Models\Driving\DrivingStaff;
use App\Models\Driving\DrivingStaffAttendance;
use App\Models\Driving\DrivingStaffPayItem;
use App\Models\HikvisionAccessEvent;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Auth\UserAccessService;
use App\Services\Auth\UserPermissionService;
use App\Services\Erp\ErpContext;
use App\Services\Payroll\KenyaStatutoryCalculator;
use App\Support\AppTimezone;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DrivingPayrollService
{
    public const ATTENDANCE_STATUSES = ['present', 'absent', 'leave', 'half_day', 'rest'];

    public const ATTENDANCE_SOURCES = ['manual', 'clock_device', 'import'];

    public function __construct(
        protected UserAccessService $access,
        protected DrivingSchoolService $driving,
        protected KenyaStatutoryCalculator $calculator,
        protected AuditLogger $audit,
        protected UserPermissionService $permissions,
        protected ErpContext $erpContext,
    ) {}

    /** @return array{data: list<array<string, mixed>>, period: string, summary: array<string, mixed>} */
    public function listStaff(User $user, Request $request): array
    {
        $canViewPayroll = $this->permissions->hasPermission(
            $user,
            'driving.payroll.view',
            $this->erpContext->gateForRequest($request),
        );
        $period = $this->periodDate($request);
        $organizationId = (int) $this->access->organizationId($user, $request);
        $staff = $this->staffQuery($user, $request)
            ->with('branch:id,branch_name')
            ->orderByDesc('is_active')
            ->orderBy('full_name')
            ->get();
        $run = $this->runForPeriod($organizationId, $period);
        $lines = $run?->lines->keyBy('staff_id') ?? collect();
        $paid = $this->paidMap($staff->modelKeys(), $period);
        $items = $this->payItemsForPeriod($organizationId, $period, $staff->modelKeys());
        $attendance = $this->attendanceSummaryForPeriod($organizationId, $period, $staff->modelKeys());
        $rows = $staff->map(fn (DrivingStaff $person) => $this->staffRow(
            $person,
            $paid,
            $lines->get($person->id),
            $period,
            $items->get($person->id, collect()),
            $attendance[$person->id] ?? null,
        ))->values();
        if (! $canViewPayroll) {
            $payrollFields = [
                'base_salary',
                'monthly_allowance',
                'pays_sha',
                'pays_nssf',
                'pays_housing_levy',
                'pays_paye',
                'overtime_pay',
                'commissions',
                'gross_pay',
                'nssf',
                'shif',
                'housing_levy',
                'paye',
                'cash_advance',
                'other_deductions',
                'deductions',
                'taxable_income',
                'net_pay',
                'salary_due',
                'paid_this_period',
                'balance_this_period',
                'payroll_line_id',
            ];
            $rows = $rows->map(function (array $row) use ($payrollFields) {
                foreach ($payrollFields as $field) {
                    unset($row[$field]);
                }

                return $row;
            });
        }

        return [
            'data' => $rows->all(),
            'period' => $period,
            'summary' => $this->summaryFor($rows->filter(
                fn (array $row) => $row['is_active'] && $row['employment_status'] === 'active',
            )),
        ];
    }

    /** @return array<string, mixed> */
    public function payrollSummary(User $user, Request $request): array
    {
        $period = $this->periodDate($request);
        $staff = $this->staffQuery($user, $request)
            ->where('is_active', true)
            ->where('employment_status', 'active')
            ->with('branch:id,branch_name')
            ->get();
        $organizationId = (int) $this->access->organizationId($user, $request);
        $run = $this->runForPeriod($organizationId, $period);
        $lines = $run?->lines->keyBy('staff_id') ?? collect();
        $paid = $this->paidMap($staff->modelKeys(), $period);
        $items = $this->payItemsForPeriod($organizationId, $period, $staff->modelKeys());
        $attendance = $this->attendanceSummaryForPeriod($organizationId, $period, $staff->modelKeys());
        $rows = $staff->map(fn (DrivingStaff $person) => $this->staffRow(
            $person,
            $paid,
            $lines->get($person->id),
            $period,
            $items->get($person->id, collect()),
            $attendance[$person->id] ?? null,
        ));

        $branchNames = Branch::query()
            ->whereIn('id', $staff->pluck('branch_id')->filter()->unique()->all())
            ->pluck('branch_name', 'id');
        $byBranch = $rows
            ->groupBy(fn (array $row) => $row['branch_id'] ?? 0)
            ->map(function (Collection $group, $branchId) use ($branchNames) {
                return [
                    'branch_id' => $branchId ? (int) $branchId : null,
                    'branch_name' => $branchId ? ($branchNames[$branchId] ?? '—') : 'Unassigned',
                    ...$this->summaryFor($group),
                ];
            })
            ->values()
            ->all();

        $summary = $this->summaryFor($rows);
        $summary['active_staff_count'] = DrivingStaff::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->where('employment_status', 'active')
            ->count();
        $summary['eligible_count'] = $this->eligibleStaffQuery($organizationId, $period)->count();
        $summary['run'] = $run ? $this->runSummary(
            $run,
            $this->access->branchId($user) === null,
        ) : null;

        return [
            'period' => $period,
            'by_branch' => $byBranch,
            ...$summary,
        ];
    }

    /** @return array{data: list<array<string, mixed>>} */
    public function payrollRuns(User $user, Request $request): array
    {
        $organizationId = (int) $this->access->organizationId($user, $request);
        $runs = DrivingPayrollRun::query()
            ->where('organization_id', $organizationId)
            ->when($request->filled('period'), fn (Builder $query) => $query->whereDate(
                'period',
                $this->periodDate($request),
            ))
            ->withCount('lines')
            ->orderByDesc('period')
            ->orderByDesc('id')
            ->get();
        $includeTotals = $this->access->branchId($user) === null;

        return [
            'data' => $runs->map(fn (DrivingPayrollRun $run) => $this->runSummary($run, $includeTotals))
                ->values()
                ->all(),
        ];
    }

    /** @return array<string, mixed> */
    public function payrollRun(User $user, int $runId, Request $request): array
    {
        $organizationId = (int) $this->access->organizationId($user, $request);
        $run = DrivingPayrollRun::query()
            ->where('organization_id', $organizationId)
            ->whereKey($runId)
            ->with(['lines.staff.branch'])
            ->firstOrFail();
        $branchId = $this->access->branchId($user);
        $lines = $run->lines
            ->filter(fn (DrivingPayrollLine $line) => $branchId === null || (int) $line->staff?->branch_id === $branchId)
            ->map(fn (DrivingPayrollLine $line) => $this->lineRow($line))
            ->values();

        return [
            'data' => $this->runSummary($run, $branchId === null),
            'lines' => $lines->all(),
        ];
    }

    public function createStaff(User $user, array $data, Request $request): DrivingStaff
    {
        $organizationId = (int) ($this->access->organizationId($user, $request) ?? 0);
        abort_unless($organizationId > 0, 403, 'No organisation is signed in.');

        $branchId = $this->driving->requireBranchId($user, $data['branch_id'] ?? null, $request);
        $fullName = trim((string) $data['full_name']);
        $status = (string) ($data['employment_status'] ?? 'active');

        return DB::transaction(function () use ($user, $request, $organizationId, $branchId, $data, $fullName, $status) {
            $this->driving->lockOrganization($organizationId);
            $staff = DrivingStaff::query()->create([
                'organization_id' => $organizationId,
                'branch_id' => $branchId,
                'staff_number' => $this->nextStaffNumber($organizationId),
                'full_name' => $fullName,
                'phone' => $this->clean($data['phone'] ?? null),
                'email' => $this->clean($data['email'] ?? null),
                'job_title' => $this->clean($data['job_title'] ?? null),
                'employment_status' => $status,
                'employment_type' => (string) ($data['employment_type'] ?? 'permanent'),
                'hire_date' => $data['hire_date'] ?? null,
                'base_salary' => round((float) ($data['base_salary'] ?? 0), 2),
                'monthly_allowance' => round((float) ($data['monthly_allowance'] ?? 0), 2),
                'pays_sha' => (bool) ($data['pays_sha'] ?? true),
                'pays_nssf' => (bool) ($data['pays_nssf'] ?? true),
                'pays_housing_levy' => (bool) ($data['pays_housing_levy'] ?? true),
                'pays_paye' => (bool) ($data['pays_paye'] ?? true),
                'is_active' => (bool) ($data['is_active'] ?? ($status === 'active')),
            ]);
            $this->audit->logModel($user, 'create', $staff, null, null, $request);

            return $staff->fresh('branch');
        });
    }

    public function updateStaff(User $user, DrivingStaff $staff, array $data, Request $request): DrivingStaff
    {
        $branchId = $staff->branch_id;
        if (array_key_exists('branch_id', $data)) {
            $branchId = $data['branch_id'] === null
                ? $this->driving->branchIdForWrite($user, null, $request)
                : $this->driving->branchIdForWrite($user, (int) $data['branch_id'], $request);
        }

        $old = $staff->getAttributes();
        $status = (string) ($data['employment_status'] ?? $staff->employment_status);
        $staff->fill([
            'branch_id' => $branchId,
            'full_name' => trim((string) ($data['full_name'] ?? $staff->full_name)),
            'phone' => array_key_exists('phone', $data) ? $this->clean($data['phone']) : $staff->phone,
            'email' => array_key_exists('email', $data) ? $this->clean($data['email']) : $staff->email,
            'job_title' => array_key_exists('job_title', $data) ? $this->clean($data['job_title']) : $staff->job_title,
            'employment_status' => $status,
            'employment_type' => (string) ($data['employment_type'] ?? $staff->employment_type),
            'hire_date' => array_key_exists('hire_date', $data) ? $data['hire_date'] : $staff->hire_date,
            'base_salary' => round((float) ($data['base_salary'] ?? $staff->base_salary), 2),
            'monthly_allowance' => round((float) ($data['monthly_allowance'] ?? $staff->monthly_allowance), 2),
            'pays_sha' => (bool) ($data['pays_sha'] ?? $staff->pays_sha),
            'pays_nssf' => (bool) ($data['pays_nssf'] ?? $staff->pays_nssf),
            'pays_housing_levy' => (bool) ($data['pays_housing_levy'] ?? $staff->pays_housing_levy),
            'pays_paye' => (bool) ($data['pays_paye'] ?? $staff->pays_paye),
            'is_active' => (bool) ($data['is_active'] ?? ($status === 'active')),
        ]);
        $staff->save();
        $this->audit->logModel($user, 'update', $staff, $old, null, $request);

        return $staff->fresh('branch');
    }

    public function deleteStaff(DrivingStaff $staff, User $user, Request $request): void
    {
        if ($staff->salaryPayments()->exists() || $staff->payrollLines()->exists()) {
            throw ValidationException::withMessages([
                'staff' => ['This staff member has payroll history. Set their employment status instead of deleting them.'],
            ]);
        }

        $this->audit->logModel($user, 'delete', $staff, $staff->getAttributes(), null, $request);
        $staff->delete();
    }

    public function staffFor(User $user, int $staffId, Request $request): DrivingStaff
    {
        $organizationId = (int) ($this->access->organizationId($user, $request) ?? 0);
        $staff = DrivingStaff::query()
            ->where('organization_id', $organizationId)
            ->whereKey($staffId)
            ->firstOrFail();
        $this->access->assertBranchAccess($user, $staff->branch_id ? (int) $staff->branch_id : null);

        return $staff;
    }

    /** @return array<string, mixed> */
    public function salaryPayments(DrivingStaff $staff, Request $request): array
    {
        $period = $this->periodDate($request);
        $payments = DrivingSalaryPayment::query()
            ->where('staff_id', $staff->id)
            ->with('payrollLine.payrollRun')
            ->orderByDesc('paid_at')
            ->orderByDesc('id')
            ->get();
        $run = $this->runForPeriod((int) $staff->organization_id, $period);
        $line = $run?->lines->firstWhere('staff_id', $staff->id);
        $paid = $this->paidMap([$staff->id], $period);
        $items = $this->payItemsForStaff($staff->id, $period);
        $attendance = $this->attendanceSummaryForStaff($staff->id, $period);
        $row = $this->staffRow($staff, $paid, $line, $period, $items, $attendance);
        $summary = $this->summaryFor(collect([$row]));

        return [
            'data' => $payments->map(fn (DrivingSalaryPayment $payment) => [
                'id' => $payment->id,
                'period' => $payment->period?->format('Y-m'),
                'amount' => (float) $payment->amount,
                'method' => $payment->method,
                'reference' => $payment->reference,
                'paid_at' => $payment->paid_at?->toIso8601String(),
                'notes' => $payment->notes,
                'can_delete' => $payment->payroll_line_id !== null
                    && $payment->payrollLine?->payrollRun?->status === 'approved',
            ])->values()->all(),
            'period' => $period,
            'summary' => $summary,
            'run' => $run ? $this->runSummary($run, false) : null,
            'line' => $line ? $this->lineRow($line) : null,
            'pay_items' => $this->payItemRows($items),
            'pay_item_totals' => $this->payItemTotals($items),
            'attendance' => $attendance,
            'locked' => $run !== null,
        ];
    }

    public function recordSalaryPayment(User $user, DrivingStaff $staff, array $data, Request $request): DrivingSalaryPayment
    {
        $period = $this->periodDate($request, 'period', $data['period'] ?? null);
        $paidAt = ! empty($data['paid_at'])
            ? CarbonImmutable::parse((string) $data['paid_at'])
            : CarbonImmutable::now();

        return DB::transaction(function () use ($user, $staff, $data, $request, $period, $paidAt) {
            $run = DrivingPayrollRun::query()
                ->where('organization_id', $staff->organization_id)
                ->whereDate('period', $period)
                ->lockForUpdate()
                ->first();
            if (! $run) {
                throw ValidationException::withMessages([
                    'period' => ['Generate the school payroll for this month before recording payments.'],
                ]);
            }
            if ($run->status !== 'approved') {
                throw ValidationException::withMessages([
                    'period' => ['The payroll must be approved before payments can be recorded.'],
                ]);
            }

            $line = DrivingPayrollLine::query()
                ->where('payroll_run_id', $run->id)
                ->where('staff_id', $staff->id)
                ->lockForUpdate()
                ->firstOrFail();
            $paid = (float) DrivingSalaryPayment::query()
                ->where('staff_id', $staff->id)
                ->whereDate('period', $period)
                ->sum('amount');
            $balance = max(0, round((float) $line->net_pay - $paid, 2));
            $amount = round((float) $data['amount'], 2);
            if ($amount > $balance) {
                throw ValidationException::withMessages([
                    'amount' => ['Payment cannot exceed the remaining net salary balance of '.number_format($balance, 2).'.'],
                ]);
            }

            $payment = DrivingSalaryPayment::query()->create([
                'organization_id' => $staff->organization_id,
                'branch_id' => $staff->branch_id,
                'staff_id' => $staff->id,
                'payroll_line_id' => $line->id,
                'period' => $period,
                'amount' => $amount,
                'method' => (string) ($data['method'] ?? 'cash'),
                'reference' => $this->clean($data['reference'] ?? null),
                'paid_at' => $paidAt,
                'notes' => $this->clean($data['notes'] ?? null),
                'created_by' => $user->id,
            ]);
            $this->audit->logModel($user, 'create', $payment, null, null, $request);

            if ($this->runIsFullyPaid($run)) {
                $old = $run->getAttributes();
                $run->update(['status' => 'paid', 'paid_at' => now()]);
                $this->audit->logModel($user, 'update', $run, $old, null, $request);
            }

            return $payment;
        });
    }

    public function deleteSalaryPayment(User $user, int $paymentId, Request $request): void
    {
        $organizationId = (int) ($this->access->organizationId($user, $request) ?? 0);
        DB::transaction(function () use ($user, $paymentId, $request, $organizationId) {
            $payment = DrivingSalaryPayment::query()
                ->where('organization_id', $organizationId)
                ->whereKey($paymentId)
                ->lockForUpdate()
                ->firstOrFail();
            $this->access->assertBranchAccess($user, $payment->branch_id ? (int) $payment->branch_id : null);
            $runId = $payment->payroll_line_id
                ? DrivingPayrollLine::query()->whereKey($payment->payroll_line_id)->value('payroll_run_id')
                : null;
            $run = $runId
                ? DrivingPayrollRun::query()->whereKey($runId)->lockForUpdate()->first()
                : null;

            if (! $run || $run->status !== 'approved') {
                throw ValidationException::withMessages([
                    'payment' => ['Historical or completed payroll payments cannot be deleted.'],
                ]);
            }

            $this->audit->logModel($user, 'delete', $payment, $payment->getAttributes(), null, $request);
            $payment->delete();
        });
    }

    /** @return array<string, mixed> */
    public function attendanceRegister(User $user, Request $request): array
    {
        $organizationId = (int) $this->access->organizationId($user, $request);
        $raw = trim((string) $request->input('date', ''));
        $date = $raw !== '' ? CarbonImmutable::parse($raw)->toDateString() : CarbonImmutable::now()->toDateString();
        $monthStart = CarbonImmutable::parse($date)->startOfMonth();
        $monthEnd = $monthStart->endOfMonth();

        $staff = $this->staffQuery($user, $request)
            ->where('is_active', true)
            ->with('branch:id,branch_name')
            ->orderBy('full_name')
            ->get();
        $staffIds = $staff->modelKeys();

        $records = DrivingStaffAttendance::query()
            ->where('organization_id', $organizationId)
            ->whereDate('work_date', $date)
            ->whereIn('staff_id', $staffIds)
            ->get()
            ->keyBy('staff_id');

        $monthRecords = DrivingStaffAttendance::query()
            ->where('organization_id', $organizationId)
            ->whereBetween('work_date', [$monthStart->toDateString(), $monthEnd->toDateString()])
            ->whereIn('staff_id', $staffIds)
            ->get()
            ->groupBy('staff_id');

        $rows = $staff->map(function (DrivingStaff $person) use ($records) {
            $record = $records->get($person->id);

            return [
                'id' => $person->id,
                'staff_id' => $person->id,
                'staff_number' => $person->staff_number,
                'full_name' => $person->full_name,
                'job_title' => $person->job_title,
                'branch_id' => $person->branch_id,
                'branch_name' => $person->branch?->branch_name,
                'attendance_id' => $record?->id,
                'status' => $record?->status ?? 'unmarked',
                'check_in' => $record?->check_in ? substr((string) $record->check_in, 0, 5) : null,
                'check_out' => $record?->check_out ? substr((string) $record->check_out, 0, 5) : null,
                'hours_worked' => $record?->hours_worked !== null ? (float) $record->hours_worked : null,
                'overtime_hours' => $record ? (float) $record->overtime_hours : 0,
                'notes' => $record?->notes,
                'source' => $record?->source ?? 'manual',
                'device_identifier' => $record?->device_identifier,
            ];
        })->values();

        $monthSummary = $staff->map(function (DrivingStaff $person) use ($monthRecords) {
            return [
                'id' => $person->id,
                'staff_number' => $person->staff_number,
                'full_name' => $person->full_name,
                'branch_id' => $person->branch_id,
                'branch_name' => $person->branch?->branch_name,
                ...$this->attendanceSummaryFromRows($monthRecords->get($person->id, collect())),
            ];
        })->values();

        return [
            'date' => $date,
            'month' => $monthStart->format('Y-m'),
            'data' => $rows->all(),
            'summary' => [
                'staff_count' => $staff->count(),
                'present' => $records->where('status', 'present')->count(),
                'absent' => $records->where('status', 'absent')->count(),
                'leave' => $records->where('status', 'leave')->count(),
                'half_day' => $records->where('status', 'half_day')->count(),
                'rest' => $records->where('status', 'rest')->count(),
                'unmarked' => max(0, $staff->count() - $records->count()),
                'overtime_hours' => round((float) $records->sum('overtime_hours'), 2),
            ],
            'month_summary' => $monthSummary->all(),
        ];
    }

    public function saveAttendance(User $user, array $data, Request $request): DrivingStaffAttendance
    {
        $staff = $this->staffFor($user, (int) $data['staff_id'], $request);
        $workDate = CarbonImmutable::parse((string) $data['date'])->toDateString();
        $status = (string) $data['status'];
        if (! in_array($status, self::ATTENDANCE_STATUSES, true)) {
            throw ValidationException::withMessages(['status' => ['Choose a valid attendance status.']]);
        }
        $organizationId = (int) $staff->organization_id;
        $this->assertAttendanceEditable($organizationId, $workDate);

        $overtime = in_array($status, ['absent', 'leave', 'rest'], true)
            ? 0.0
            : round(max(0, (float) ($data['overtime_hours'] ?? 0)), 2);
        $checkIn = $this->normaliseClockTime($data['check_in'] ?? null);
        $checkOut = $this->normaliseClockTime($data['check_out'] ?? null);
        if (in_array($status, ['absent', 'leave', 'rest'], true)) {
            $checkIn = null;
            $checkOut = null;
        }
        $hours = array_key_exists('hours_worked', $data) && $data['hours_worked'] !== null
            ? round(max(0, (float) $data['hours_worked']), 2)
            : null;
        if ($hours === null && $checkIn !== null && $checkOut !== null) {
            $in = CarbonImmutable::parse($workDate.' '.$checkIn);
            $out = CarbonImmutable::parse($workDate.' '.$checkOut);
            if ($out->lessThan($in)) {
                $out = $out->addDay();
            }
            $hours = round(min(24, $in->diffInMinutes($out) / 60), 2);
        }
        $source = in_array(($data['source'] ?? 'manual'), self::ATTENDANCE_SOURCES, true)
            ? (string) ($data['source'] ?? 'manual')
            : 'manual';

        return DB::transaction(function () use ($user, $request, $staff, $workDate, $status, $hours, $overtime, $checkIn, $checkOut, $source, $data) {
            $record = DrivingStaffAttendance::query()
                ->where('staff_id', $staff->id)
                ->whereDate('work_date', $workDate)
                ->lockForUpdate()
                ->first();
            $payload = [
                'organization_id' => $staff->organization_id,
                'branch_id' => $staff->branch_id,
                'staff_id' => $staff->id,
                'work_date' => $workDate,
                'status' => $status,
                'check_in' => $checkIn,
                'check_out' => $checkOut,
                'hours_worked' => $hours,
                'overtime_hours' => $overtime,
                'notes' => $this->clean($data['notes'] ?? null),
                'source' => $source,
                'device_identifier' => $this->clean($data['device_identifier'] ?? null) ?: null,
                'recorded_by' => $user->id,
            ];
            if ($record) {
                $old = $record->getAttributes();
                $record->update($payload);
                $this->audit->logModel($user, 'update', $record, $old, null, $request);
            } else {
                $record = DrivingStaffAttendance::query()->create($payload);
                $this->audit->logModel($user, 'create', $record, null, null, $request);
            }

            return $record->fresh();
        });
    }

    /** @param  list<array<string, mixed>>  $entries */
    public function saveAttendanceDay(User $user, string $date, array $entries, Request $request): int
    {
        $saved = 0;
        foreach ($entries as $entry) {
            $this->saveAttendance($user, [
                'staff_id' => (int) $entry['staff_id'],
                'date' => $date,
                'status' => (string) ($entry['status'] ?? 'present'),
                'check_in' => $entry['check_in'] ?? null,
                'check_out' => $entry['check_out'] ?? null,
                'hours_worked' => $entry['hours_worked'] ?? null,
                'overtime_hours' => $entry['overtime_hours'] ?? 0,
                'notes' => $entry['notes'] ?? null,
                'source' => $entry['source'] ?? 'manual',
                'device_identifier' => $entry['device_identifier'] ?? null,
            ], $request);
            $saved++;
        }

        return $saved;
    }

    /**
     * Import clock-in device punches for a day by matching terminal employee numbers
     * (or names) to Driving School staff numbers.
     *
     * @return array<string, mixed>
     */
    public function syncAttendanceFromDevices(User $user, Request $request, ?string $date = null): array
    {
        $organizationId = (int) $this->access->organizationId($user, $request);
        $date = $date !== null && trim($date) !== ''
            ? CarbonImmutable::parse($date)->toDateString()
            : AppTimezone::todayDateString();

        $events = HikvisionAccessEvent::query()
            ->where('organization_id', $organizationId)
            ->whereNotNull('employee_no')
            ->whereBetween('event_time', [$date.' 00:00:00', $date.' 23:59:59'])
            ->orderBy('event_time')
            ->get(['id', 'employee_no', 'employee_name', 'event_time', 'attendance_clock_device_id']);

        if ($events->isEmpty()) {
            return [
                'date' => $date,
                'events' => 0,
                'saved' => 0,
                'skipped' => [],
                'message' => 'No clock-in device punches found for this date. Sync the device from Administration → clock devices first.',
            ];
        }

        $devices = AttendanceClockDevice::query()
            ->whereIn('id', $events->pluck('attendance_clock_device_id')->filter()->unique()->all())
            ->pluck('device_no', 'id');

        $staff = $this->staffQuery($user, $request)
            ->where('is_active', true)
            ->get(['id', 'staff_number', 'full_name', 'branch_id', 'organization_id']);

        $saved = 0;
        $skipped = [];
        foreach ($staff as $person) {
            $number = strtoupper(trim((string) $person->staff_number));
            $name = mb_strtolower(trim((string) $person->full_name));
            $punches = $events->filter(function (HikvisionAccessEvent $event) use ($number, $name) {
                $eventNumber = strtoupper(trim((string) $event->employee_no));
                $eventName = mb_strtolower(trim((string) $event->employee_name));

                return ($number !== '' && $eventNumber === $number)
                    || ($eventName !== '' && $eventName === $name);
            })->sortBy('event_time')->values();

            if ($punches->isEmpty()) {
                continue;
            }

            try {
                $this->saveAttendance($user, [
                    'staff_id' => $person->id,
                    'date' => $date,
                    'status' => 'present',
                    'check_in' => $punches->first()->event_time?->format('H:i'),
                    'check_out' => $punches->count() > 1 ? $punches->last()->event_time?->format('H:i') : null,
                    'hours_worked' => null,
                    'overtime_hours' => 0,
                    'source' => 'clock_device',
                    'device_identifier' => $devices[$punches->last()->attendance_clock_device_id] ?? null,
                ], $request);
                $saved++;
            } catch (ValidationException $exception) {
                $skipped[] = [
                    'staff' => $person->full_name,
                    'reason' => collect($exception->errors())->flatten()->first(),
                ];
            }
        }

        $matched = $staff->filter(function (DrivingStaff $person) use ($events) {
            $number = strtoupper(trim((string) $person->staff_number));
            $name = mb_strtolower(trim((string) $person->full_name));

            return $events->contains(function (HikvisionAccessEvent $event) use ($number, $name) {
                return ($number !== '' && strtoupper(trim((string) $event->employee_no)) === $number)
                    || ($name !== '' && mb_strtolower(trim((string) $event->employee_name)) === $name);
            });
        })->count();

        return [
            'date' => $date,
            'events' => $events->count(),
            'matched' => $matched,
            'saved' => $saved,
            'skipped' => $skipped,
            'message' => $saved.' attendance record'.($saved === 1 ? '' : 's').' imported from clock-in devices.',
        ];
    }

    protected function normaliseClockTime(mixed $value): ?string
    {
        $raw = trim((string) $value);
        if ($raw === '') {
            return null;
        }
        if (preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $raw) !== 1) {
            return null;
        }

        return substr($raw, 0, 5).':00';
    }

    /** @return array<string, mixed> */
    public function staffPayItems(User $user, DrivingStaff $staff, Request $request): array
    {
        $period = $this->periodDate($request);
        $items = $this->payItemsForStaff($staff->id, $period);
        $run = $this->runForPeriod((int) $staff->organization_id, $period);

        return [
            'period' => $period,
            'data' => $this->payItemRows($items),
            'summary' => [
                ...$this->payItemTotals($items),
                'count' => $items->count(),
                'earnings_total' => round((float) ($items->whereIn('type', ['overtime', 'commission', 'bonus'])->sum('amount')), 2),
                'deductions_total' => round((float) ($items->whereIn('type', ['advance', 'deduction'])->sum('amount')), 2),
            ],
            'locked' => $run !== null,
            'run_status' => $run?->status,
        ];
    }

    public function createPayItem(User $user, DrivingStaff $staff, array $data, Request $request): DrivingStaffPayItem
    {
        $period = $this->periodDate($request, 'period', $data['period'] ?? null);
        $this->assertPayItemsEditable((int) $staff->organization_id, $period);
        $type = (string) $data['type'];
        if (! in_array($type, DrivingStaffPayItem::TYPES, true)) {
            throw ValidationException::withMessages(['type' => ['Choose a valid pay item type.']]);
        }

        $item = DrivingStaffPayItem::query()->create([
            'organization_id' => $staff->organization_id,
            'branch_id' => $staff->branch_id,
            'staff_id' => $staff->id,
            'period' => $period,
            'type' => $type,
            'amount' => round((float) $data['amount'], 2),
            'hours' => $type === 'overtime' && isset($data['hours']) ? round((float) $data['hours'], 2) : null,
            'description' => $this->clean($data['description'] ?? null),
            'created_by' => $user->id,
        ]);
        $this->audit->logModel($user, 'create', $item, null, null, $request);

        return $item;
    }

    public function deletePayItem(User $user, int $itemId, Request $request): void
    {
        $organizationId = (int) ($this->access->organizationId($user, $request) ?? 0);
        $item = DrivingStaffPayItem::query()
            ->where('organization_id', $organizationId)
            ->whereKey($itemId)
            ->firstOrFail();
        $this->access->assertBranchAccess($user, $item->branch_id ? (int) $item->branch_id : null);
        if ($item->payroll_line_id !== null) {
            throw ValidationException::withMessages([
                'item' => ['This pay item is already part of a payroll run and cannot be deleted.'],
            ]);
        }
        $this->assertPayItemsEditable((int) $item->organization_id, $item->period->toDateString());
        $this->audit->logModel($user, 'delete', $item, $item->getAttributes(), null, $request);
        $item->delete();
    }

    /** @return array<string, mixed> */
    public function validatePaymentPayload(Request $request): array
    {
        return $request->validate([
            'period' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:99999999'],
            'method' => ['nullable', 'in:cash,mpesa,bank,cheque,other'],
            'reference' => ['nullable', 'string', 'max:80'],
            'paid_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
    }

    /** @return array<string, mixed> */
    public function generatePayroll(User $user, Request $request): array
    {
        if ($this->access->branchId($user) !== null) {
            abort(403, 'Only organisation-wide payroll managers can generate school payroll.');
        }

        $data = $request->validate([
            'period' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
        ]);
        $period = $this->periodDate($request, 'period', $data['period']);
        $organizationId = (int) ($this->access->organizationId($user, $request) ?? 0);
        abort_unless($organizationId > 0, 403, 'No organisation is signed in.');

        return DB::transaction(function () use ($user, $request, $period, $organizationId) {
            $this->driving->lockOrganization($organizationId);
            if (DrivingPayrollRun::query()
                ->where('organization_id', $organizationId)
                ->whereDate('period', $period)
                ->lockForUpdate()
                ->exists()) {
                throw ValidationException::withMessages([
                    'period' => ['A payroll run already exists for this month.'],
                ]);
            }

            $run = DrivingPayrollRun::query()->create([
                'organization_id' => $organizationId,
                'period' => $period,
                'status' => 'draft',
                'created_by' => $user->id,
            ]);
            $periodStart = CarbonImmutable::parse($period)->startOfMonth();
            $grossTotal = 0.0;
            $deductionsTotal = 0.0;
            $netTotal = 0.0;

            $staffRows = $this->eligibleStaffQuery($organizationId, $period)
                ->orderBy('full_name')
                ->get();

            if ($staffRows->isEmpty()) {
                throw ValidationException::withMessages([
                    'period' => ['No employee is eligible for this month. Set the employee to Active, give them a base salary, and check the hire date.'],
                ]);
            }

            $items = $this->payItemsForPeriod($organizationId, $period, $staffRows->modelKeys());
            $attendance = $this->attendanceSummaryForPeriod($organizationId, $period, $staffRows->modelKeys());

            foreach ($staffRows as $staff) {
                $staffItems = $items->get($staff->id, collect());
                $itemTotals = $this->payItemTotals($staffItems);
                $calculation = $this->calculateStaff($staff, $period, $itemTotals);
                $line = DrivingPayrollLine::query()->create([
                    'payroll_run_id' => $run->id,
                    'staff_id' => $staff->id,
                    'base_salary' => $calculation['base_salary'],
                    'monthly_allowance' => $calculation['monthly_allowance'],
                    'overtime_pay' => $calculation['overtime_pay'],
                    'commissions' => $calculation['commissions'],
                    'gross_pay' => $calculation['gross_pay'],
                    'nssf' => $calculation['nssf'],
                    'shif' => $calculation['shif'],
                    'housing_levy' => $calculation['housing_levy'],
                    'paye' => $calculation['paye'],
                    'cash_advance' => $calculation['cash_advance'],
                    'other_deductions' => $calculation['other_deductions'],
                    'deductions' => $calculation['deductions'],
                    'net_pay' => $calculation['net_pay'],
                    'taxable_income' => $calculation['taxable_income'],
                    'payroll_meta' => [
                        ...$calculation,
                        'period' => substr($period, 0, 7),
                        'hire_date' => $staff->hire_date?->toDateString(),
                        'pay_item_ids' => $staffItems->pluck('id')->values()->all(),
                        'attendance' => $attendance[$staff->id] ?? null,
                    ],
                ]);
                if ($staffItems->isNotEmpty()) {
                    DrivingStaffPayItem::query()
                        ->whereIn('id', $staffItems->pluck('id')->all())
                        ->update(['payroll_line_id' => $line->id]);
                }
                $grossTotal += (float) $line->gross_pay;
                $deductionsTotal += (float) $line->deductions;
                $netTotal += (float) $line->net_pay;
            }

            $run->update([
                'gross_total' => round($grossTotal, 2),
                'deductions_total' => round($deductionsTotal, 2),
                'net_total' => round($netTotal, 2),
            ]);
            $this->audit->logModel($user, 'create', $run, null, null, $request);

            return [
                'data' => $this->payrollRun($user, (int) $run->id, $request)['data'],
                'message' => 'Driving School payroll generated. Review it before approval.',
            ];
        });
    }

    public function approvePayroll(User $user, int $runId, Request $request): DrivingPayrollRun
    {
        if ($this->access->branchId($user) !== null) {
            abort(403, 'Only organisation-wide payroll managers can approve school payroll.');
        }

        $organizationId = (int) ($this->access->organizationId($user, $request) ?? 0);

        return DB::transaction(function () use ($user, $runId, $request, $organizationId) {
            $run = DrivingPayrollRun::query()
                ->where('organization_id', $organizationId)
                ->whereKey($runId)
                ->lockForUpdate()
                ->firstOrFail();
            if ($run->status !== 'draft') {
                throw ValidationException::withMessages([
                    'status' => ['Only draft payroll runs can be approved.'],
                ]);
            }

            $old = $run->getAttributes();
            $run->update([
                'status' => 'approved',
                'approved_by' => $user->id,
                'approved_at' => now(),
            ]);
            if ($this->runIsFullyPaid($run)) {
                $run->update(['status' => 'paid', 'paid_at' => now()]);
            }
            $this->audit->logModel($user, 'update', $run, $old, null, $request);

            return $run->fresh();
        });
    }

    /** @param list<int> $staffIds
     * @return array<int, float>
     */
    protected function paidMap(array $staffIds, string $period): array
    {
        if ($staffIds === []) {
            return [];
        }

        return DrivingSalaryPayment::query()
            ->whereIn('staff_id', $staffIds)
            ->whereDate('period', $period)
            ->selectRaw('staff_id, SUM(amount) as paid')
            ->groupBy('staff_id')
            ->pluck('paid', 'staff_id')
            ->map(fn ($amount) => (float) $amount)
            ->all();
    }

    /** @param array<int, float> $paid
     * @param  Collection<int, DrivingStaffPayItem>|null  $items
     * @param  array<string, int|float>|null  $attendance
     * @return array<string, mixed>
     */
    protected function staffRow(
        DrivingStaff $staff,
        array $paid,
        ?DrivingPayrollLine $line,
        string $period,
        ?Collection $items = null,
        ?array $attendance = null,
    ): array {
        $items ??= $this->payItemsForStaff($staff->id, $period);
        $attendance ??= $this->attendanceSummaryForStaff($staff->id, $period);
        $salary = $line ? $line->toArray() : $this->calculateStaff($staff, $period, $this->payItemTotals($items));
        $paidAmount = round((float) ($paid[$staff->id] ?? 0), 2);
        $netPay = round((float) ($salary['net_pay'] ?? 0), 2);

        return [
            'id' => $staff->id,
            'employee_code' => $staff->staff_number,
            'staff_number' => $staff->staff_number,
            'full_name' => $staff->full_name,
            'phone' => $staff->phone,
            'email' => $staff->email,
            'job_title' => $staff->job_title,
            'employment_status' => $staff->employment_status,
            'employment_type' => $staff->employment_type,
            'hire_date' => $staff->hire_date?->toDateString(),
            'base_salary' => (float) $staff->base_salary,
            'monthly_allowance' => (float) $staff->monthly_allowance,
            'pays_sha' => (bool) $staff->pays_sha,
            'pays_nssf' => (bool) $staff->pays_nssf,
            'pays_housing_levy' => (bool) $staff->pays_housing_levy,
            'pays_paye' => (bool) $staff->pays_paye,
            'overtime_pay' => round((float) ($salary['overtime_pay'] ?? 0), 2),
            'commissions' => round((float) ($salary['commissions'] ?? 0), 2),
            'gross_pay' => round((float) ($salary['gross_pay'] ?? 0), 2),
            'nssf' => round((float) ($salary['nssf'] ?? 0), 2),
            'shif' => round((float) ($salary['shif'] ?? 0), 2),
            'housing_levy' => round((float) ($salary['housing_levy'] ?? 0), 2),
            'paye' => round((float) ($salary['paye'] ?? 0), 2),
            'cash_advance' => round((float) ($salary['cash_advance'] ?? 0), 2),
            'other_deductions' => round((float) ($salary['other_deductions'] ?? 0), 2),
            'deductions' => round((float) ($salary['deductions'] ?? 0), 2),
            'taxable_income' => round((float) ($salary['taxable_income'] ?? 0), 2),
            'net_pay' => $netPay,
            'salary_due' => $netPay,
            'paid_this_period' => $paidAmount,
            'balance_this_period' => max(0, round($netPay - $paidAmount, 2)),
            'attendance' => $attendance,
            'pay_items_count' => $items->count(),
            'is_active' => (bool) $staff->is_active,
            'branch_id' => $staff->branch_id,
            'branch_name' => $staff->branch?->branch_name,
            'payroll_line_id' => $line?->id,
        ];
    }

    /** @param Collection<int, array<string, mixed>> $rows
     * @return array<string, int|float>
     */
    /** @return Builder<DrivingStaff> */
    protected function eligibleStaffQuery(int $organizationId, string $period): Builder
    {
        $periodEnd = CarbonImmutable::parse($period)->endOfMonth();

        return DrivingStaff::query()
            ->where('organization_id', $organizationId)
            ->where('employment_status', 'active')
            ->where('is_active', true)
            ->where('base_salary', '>', 0)
            ->where(fn (Builder $query) => $query->whereNull('hire_date')->orWhereDate('hire_date', '<=', $periodEnd));
    }

    protected function summaryFor(Collection $rows): array
    {
        return [
            'staff_count' => $rows->count(),
            'gross_total' => round((float) $rows->sum('gross_pay'), 2),
            'deductions_total' => round((float) $rows->sum('deductions'), 2),
            'payroll_total' => round((float) $rows->sum('net_pay'), 2),
            'paid_total' => round((float) $rows->sum('paid_this_period'), 2),
            'outstanding_total' => round((float) $rows->sum('balance_this_period'), 2),
            'overtime_total' => round((float) $rows->sum('overtime_pay'), 2),
            'commissions_total' => round((float) $rows->sum('commissions'), 2),
            'advances_total' => round((float) $rows->sum('cash_advance'), 2),
            'other_deductions_total' => round((float) $rows->sum('other_deductions'), 2),
        ];
    }

    /** @param array<string, float> $totals
     * @return array<string, float|int>
     */
    protected function calculateStaff(DrivingStaff $staff, string $period, array $totals = []): array
    {
        $start = CarbonImmutable::parse($period)->startOfMonth();
        $end = $start->endOfMonth();
        $base = (float) $staff->base_salary;
        $allowance = (float) $staff->monthly_allowance;
        $payableDays = $end->daysInMonth;

        if ($staff->hire_date && $staff->hire_date->greaterThan($start)) {
            $payableDays = max(0, $end->diffInDays($staff->hire_date) + 1);
        }

        if ($staff->hire_date && $staff->hire_date->greaterThan($end)) {
            $payableDays = 0;
        }

        $factor = $end->daysInMonth > 0 ? $payableDays / $end->daysInMonth : 0;
        $periodBase = round($base * $factor, 2);
        $periodAllowance = round($allowance * $factor, 2);
        $overtimePay = round((float) ($totals['overtime_pay'] ?? 0), 2);
        $commissions = round((float) ($totals['commissions'] ?? 0), 2);
        $cashAdvance = round((float) ($totals['cash_advance'] ?? 0), 2);
        $otherDeductions = round((float) ($totals['other_deductions'] ?? 0), 2);
        $gross = round($periodBase + $periodAllowance + $overtimePay + $commissions, 2);
        $statutory = $this->calculator->calculateMonthly(
            $gross,
            $cashAdvance + $otherDeductions,
            0,
            (int) $staff->organization_id,
            (bool) $staff->pays_sha,
            (bool) $staff->pays_nssf,
            (bool) $staff->pays_housing_levy,
            (bool) $staff->pays_paye,
        );

        return [
            'base_salary' => $periodBase,
            'monthly_allowance' => $periodAllowance,
            'overtime_pay' => $overtimePay,
            'commissions' => $commissions,
            'gross_pay' => $gross,
            'nssf' => (float) $statutory['nssf'],
            'shif' => (float) $statutory['shif'],
            'housing_levy' => (float) $statutory['housing_levy'],
            'paye' => (float) $statutory['paye'],
            'cash_advance' => $cashAdvance,
            'other_deductions' => $otherDeductions,
            'deductions' => (float) $statutory['deductions'],
            'net_pay' => (float) $statutory['net_pay'],
            'taxable_income' => (float) $statutory['taxable_income'],
            'payable_days' => $payableDays,
            'period_days' => $end->daysInMonth,
        ];
    }

    /** @return array<string, mixed> */
    protected function lineRow(DrivingPayrollLine $line): array
    {
        $staff = $line->staff;
        $period = $line->payrollRun?->period?->toDateString();
        $paid = (float) DrivingSalaryPayment::query()
            ->where('staff_id', $line->staff_id)
            ->when($period, fn (Builder $query) => $query->whereDate('period', $period))
            ->sum('amount');

        return [
            'id' => $line->id,
            'staff_id' => $line->staff_id,
            'staff_number' => $staff?->staff_number,
            'full_name' => $staff?->full_name,
            'branch_name' => $staff?->branch?->branch_name,
            'base_salary' => (float) $line->base_salary,
            'monthly_allowance' => (float) $line->monthly_allowance,
            'overtime_pay' => (float) $line->overtime_pay,
            'commissions' => (float) $line->commissions,
            'gross_pay' => (float) $line->gross_pay,
            'nssf' => (float) $line->nssf,
            'shif' => (float) $line->shif,
            'housing_levy' => (float) $line->housing_levy,
            'paye' => (float) $line->paye,
            'cash_advance' => (float) $line->cash_advance,
            'other_deductions' => (float) $line->other_deductions,
            'deductions' => (float) $line->deductions,
            'net_pay' => (float) $line->net_pay,
            'attendance' => $line->payroll_meta['attendance'] ?? null,
            'paid_total' => round($paid, 2),
            'balance' => max(0, round((float) $line->net_pay - $paid, 2)),
        ];
    }

    protected function runForPeriod(int $organizationId, string $period): ?DrivingPayrollRun
    {
        return DrivingPayrollRun::query()
            ->where('organization_id', $organizationId)
            ->whereDate('period', $period)
            ->with('lines')
            ->first();
    }

    protected function runIsFullyPaid(DrivingPayrollRun $run): bool
    {
        $lines = $run->lines()->get();

        foreach ($lines as $line) {
            $paid = (float) DrivingSalaryPayment::query()
                ->where('staff_id', $line->staff_id)
                ->whereDate('period', $run->period)
                ->sum('amount');
            if ($paid < (float) $line->net_pay) {
                return false;
            }
        }

        return $lines->isNotEmpty();
    }

    /** @return array<string, mixed> */
    protected function runSummary(DrivingPayrollRun $run, bool $includeTotals): array
    {
        $summary = [
            'id' => $run->id,
            'period' => $run->period?->format('Y-m'),
            'status' => $run->status,
            'approved_at' => $run->approved_at?->toIso8601String(),
            'paid_at' => $run->paid_at?->toIso8601String(),
        ];

        if ($includeTotals) {
            $summary += [
                'employee_count' => $run->lines_count ?? $run->lines()->count(),
                'gross_total' => (float) $run->gross_total,
                'deductions_total' => (float) $run->deductions_total,
                'net_total' => (float) $run->net_total,
            ];
        }

        return $summary;
    }

    protected function staffQuery(User $user, Request $request): Builder
    {
        $organizationId = (int) ($this->access->organizationId($user, $request) ?? 0);
        $branchId = $this->driving->branchFilterId($user, $request);
        $query = DrivingStaff::query()->where('organization_id', $organizationId);

        if ($branchId !== null) {
            $query->where('branch_id', $branchId);
        }
        if ($q = trim((string) $request->input('q', ''))) {
            $query->where(function (Builder $inner) use ($q) {
                $inner->where('full_name', 'like', "%{$q}%")
                    ->orWhere('phone', 'like', "%{$q}%")
                    ->orWhere('staff_number', 'like', "%{$q}%")
                    ->orWhere('job_title', 'like', "%{$q}%");
            });
        }

        return $query;
    }

    protected function nextStaffNumber(int $organizationId): string
    {
        $sequence = DrivingStaff::query()->where('organization_id', $organizationId)->count() + 1;
        do {
            $number = 'DRV-'.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
            $exists = DrivingStaff::query()
                ->where('organization_id', $organizationId)
                ->where('staff_number', $number)
                ->exists();
            $sequence++;
        } while ($exists);

        return $number;
    }

    /** @return Collection<int, Collection<int, DrivingStaffPayItem>> */
    protected function payItemsForPeriod(int $organizationId, string $period, array $staffIds): Collection
    {
        if ($staffIds === []) {
            return collect();
        }

        return DrivingStaffPayItem::query()
            ->where('organization_id', $organizationId)
            ->whereDate('period', $period)
            ->whereIn('staff_id', $staffIds)
            ->orderBy('id')
            ->get()
            ->groupBy('staff_id');
    }

    /** @return Collection<int, DrivingStaffPayItem> */
    protected function payItemsForStaff(int $staffId, string $period): Collection
    {
        return DrivingStaffPayItem::query()
            ->where('staff_id', $staffId)
            ->whereDate('period', $period)
            ->orderBy('id')
            ->get();
    }

    /** @return list<array<string, mixed>> */
    protected function payItemRows(Collection $items): array
    {
        return $items->map(fn (DrivingStaffPayItem $item) => [
            'id' => $item->id,
            'staff_id' => $item->staff_id,
            'type' => $item->type,
            'label' => $this->payItemLabel($item->type),
            'amount' => (float) $item->amount,
            'hours' => $item->hours !== null ? (float) $item->hours : null,
            'description' => $item->description,
            'applied' => $item->payroll_line_id !== null,
        ])->values()->all();
    }

    /**
     * @param  Collection<int, DrivingStaffPayItem>  $items
     * @return array{overtime_pay: float, commissions: float, cash_advance: float, other_deductions: float}
     */
    protected function payItemTotals(Collection $items): array
    {
        $totals = ['overtime_pay' => 0.0, 'commissions' => 0.0, 'cash_advance' => 0.0, 'other_deductions' => 0.0];
        foreach ($items as $item) {
            $amount = (float) $item->amount;
            if ($item->type === 'overtime') {
                $totals['overtime_pay'] += $amount;
            } elseif (in_array($item->type, ['commission', 'bonus'], true)) {
                $totals['commissions'] += $amount;
            } elseif ($item->type === 'advance') {
                $totals['cash_advance'] += $amount;
            } elseif ($item->type === 'deduction') {
                $totals['other_deductions'] += $amount;
            }
        }

        return array_map(fn (float $value) => round($value, 2), $totals);
    }

    protected function payItemLabel(string $type): string
    {
        return match ($type) {
            'overtime' => 'Overtime',
            'commission' => 'Commission',
            'bonus' => 'Bonus',
            'advance' => 'Cash advance',
            'deduction' => 'Deduction',
            default => ucfirst($type),
        };
    }

    /** @return array<int, array<string, int|float>> */
    protected function attendanceSummaryForPeriod(int $organizationId, string $period, array $staffIds): array
    {
        if ($staffIds === []) {
            return [];
        }
        $start = CarbonImmutable::parse($period)->startOfMonth();
        $end = $start->endOfMonth();

        return DrivingStaffAttendance::query()
            ->where('organization_id', $organizationId)
            ->whereBetween('work_date', [$start->toDateString(), $end->toDateString()])
            ->whereIn('staff_id', $staffIds)
            ->get()
            ->groupBy('staff_id')
            ->map(fn (Collection $rows) => $this->attendanceSummaryFromRows($rows))
            ->all();
    }

    /** @return array<string, int|float> */
    protected function attendanceSummaryForStaff(int $staffId, string $period): array
    {
        $start = CarbonImmutable::parse($period)->startOfMonth();
        $end = $start->endOfMonth();
        $rows = DrivingStaffAttendance::query()
            ->where('staff_id', $staffId)
            ->whereBetween('work_date', [$start->toDateString(), $end->toDateString()])
            ->get();

        return $this->attendanceSummaryFromRows($rows);
    }

    /** @return array<string, int|float> */
    protected function attendanceSummaryFromRows(Collection $rows): array
    {
        return [
            'days_recorded' => $rows->count(),
            'present' => $rows->where('status', 'present')->count(),
            'absent' => $rows->where('status', 'absent')->count(),
            'leave' => $rows->where('status', 'leave')->count(),
            'half_day' => $rows->where('status', 'half_day')->count(),
            'rest' => $rows->where('status', 'rest')->count(),
            'overtime_hours' => round((float) $rows->sum('overtime_hours'), 2),
        ];
    }

    protected function assertAttendanceEditable(int $organizationId, string $date): void
    {
        $month = CarbonImmutable::parse($date)->startOfMonth()->toDateString();
        if (DrivingPayrollRun::query()
            ->where('organization_id', $organizationId)
            ->whereDate('period', $month)
            ->exists()) {
            throw ValidationException::withMessages([
                'date' => ['Payroll for this month has already been generated, so staff attendance is locked.'],
            ]);
        }
    }

    protected function assertPayItemsEditable(int $organizationId, string $period): void
    {
        $month = CarbonImmutable::parse($period)->startOfMonth()->toDateString();
        if (DrivingPayrollRun::query()
            ->where('organization_id', $organizationId)
            ->whereDate('period', $month)
            ->exists()) {
            throw ValidationException::withMessages([
                'period' => ['Payroll for this month has already been generated. Add adjustments before generating the run.'],
            ]);
        }
    }

    protected function periodDate(Request $request, string $field = 'period', ?string $value = null): string
    {
        $raw = trim((string) ($value ?? $request->input($field, '')));
        if ($raw === '') {
            return CarbonImmutable::now()->startOfMonth()->format('Y-m-d');
        }

        if (preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $raw, $matches) !== 1) {
            throw ValidationException::withMessages([$field => ['Choose a valid salary month.']]);
        }

        return sprintf('%s-%s-01', $matches[1], $matches[2]);
    }

    protected function clean(mixed $value): ?string
    {
        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}
