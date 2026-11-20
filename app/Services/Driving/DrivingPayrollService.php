<?php

namespace App\Services\Driving;

use App\Models\Branch;
use App\Models\Driving\DrivingSalaryPayment;
use App\Models\Employee;
use App\Models\User;
use App\Services\Auth\UserAccessService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Staff records and salary payments live inside the driving-school module.
 * Employees share the organisation employee table so users, branches, and
 * reporting stay consistent with the rest of the ERP.
 */
class DrivingPayrollService
{
    public function __construct(
        protected UserAccessService $access,
        protected DrivingSchoolService $driving,
    ) {}

    /** @return array{data: list<array<string, mixed>>, period: string, summary: array<string, mixed>} */
    public function listStaff(User $user, Request $request): array
    {
        $period = $this->periodDate($request);
        $query = $this->staffQuery($user, $request);

        if ($q = trim((string) $request->input('q', ''))) {
            $query->where(function (Builder $inner) use ($q) {
                $inner->where('full_name', 'like', "%{$q}%")
                    ->orWhere('phone', 'like', "%{$q}%")
                    ->orWhere('employee_code', 'like', "%{$q}%")
                    ->orWhere('job_title', 'like', "%{$q}%");
            });
        }

        $employees = $query
            ->with('branch:id,branch_name')
            ->orderByDesc('is_active')
            ->orderBy('full_name')
            ->get($this->employeeColumns());

        $paid = $this->paidMap($employees->pluck('id')->all(), $period);

        return [
            'data' => $employees->map(fn (Employee $employee) => $this->staffRow($employee, $paid))->values()->all(),
            'period' => $period,
            'summary' => $this->summaryFor($employees, $paid),
        ];
    }

    /** @return array<string, mixed> */
    public function payrollSummary(User $user, Request $request): array
    {
        $period = $this->periodDate($request);
        $employees = $this->staffQuery($user, $request)
            ->where('is_active', true)
            ->where('employment_status', 'active')
            ->with('branch:id,branch_name')
            ->get($this->employeeColumns());

        $paid = $this->paidMap($employees->pluck('id')->all(), $period);

        $branchNames = Branch::query()
            ->whereIn('id', $employees->pluck('branch_id')->filter()->unique()->all())
            ->pluck('branch_name', 'id');

        $byBranch = $employees
            ->groupBy(fn (Employee $employee) => $employee->branch_id ?? 0)
            ->map(function (Collection $group, $branchId) use ($paid, $branchNames) {
                $summary = $this->summaryFor($group, $paid);

                return [
                    'branch_id' => $branchId ? (int) $branchId : null,
                    'branch_name' => $branchId ? ($branchNames[$branchId] ?? '—') : 'Unassigned',
                    ...$summary,
                ];
            })
            ->values()
            ->all();

        return [
            'period' => $period,
            'by_branch' => $byBranch,
            ...$this->summaryFor($employees, $paid),
        ];
    }

    /** @return array<string, mixed> */
    public function createStaff(User $user, array $data, Request $request): Employee
    {
        $organizationId = (int) ($this->access->organizationId($user, $request) ?? 0);
        abort_unless($organizationId > 0, 403, 'No organisation is signed in.');

        $branchId = $this->driving->requireBranchId($user, $data['branch_id'] ?? null, $request);
        $fullName = trim((string) ($data['full_name'] ?? ''));
        $status = (string) ($data['employment_status'] ?? 'active');

        return DB::transaction(function () use ($organizationId, $branchId, $data, $fullName, $status) {
            $this->driving->lockOrganization($organizationId);

            $employee = Employee::create([
                'organization_id' => $organizationId,
                'branch_id' => $branchId,
                'employee_code' => $this->nextEmployeeCode($organizationId),
                'first_name' => $this->firstName($fullName),
                'last_name' => $this->lastName($fullName),
                'full_name' => $fullName,
                'phone' => $this->clean($data['phone'] ?? null),
                'email' => $this->clean($data['email'] ?? null),
                'job_title' => $this->clean($data['job_title'] ?? null),
                'employment_status' => $status,
                'employment_type' => (string) ($data['employment_type'] ?? 'permanent'),
                'hire_date' => $data['hire_date'] ?? null,
                'pay_frequency' => 'monthly',
                'base_salary' => round((float) ($data['base_salary'] ?? 0), 2),
                'monthly_allowance' => round((float) ($data['monthly_allowance'] ?? 0), 2),
                'is_active' => (bool) ($data['is_active'] ?? ($status === 'active')),
                'country' => 'Kenya',
                'created_at' => now(),
            ]);

            return $employee->fresh('branch');
        });
    }

    /** @return array<string, mixed> */
    public function updateStaff(User $user, Employee $employee, array $data, Request $request): Employee
    {
        $branchId = $employee->branch_id;
        if (array_key_exists('branch_id', $data) && $data['branch_id'] !== null && $data['branch_id'] !== '') {
            $branchId = $this->driving->branchIdForWrite($user, (int) $data['branch_id'], $request);
        } elseif (array_key_exists('branch_id', $data) && $data['branch_id'] === null) {
            $branchId = $this->driving->branchIdForWrite($user, null, $request);
        }

        $status = (string) ($data['employment_status'] ?? $employee->employment_status);
        $fullName = trim((string) ($data['full_name'] ?? $employee->full_name));

        $employee->fill([
            'branch_id' => $branchId,
            'first_name' => $this->firstName($fullName),
            'last_name' => $this->lastName($fullName),
            'full_name' => $fullName,
            'phone' => array_key_exists('phone', $data) ? $this->clean($data['phone']) : $employee->phone,
            'email' => array_key_exists('email', $data) ? $this->clean($data['email']) : $employee->email,
            'job_title' => array_key_exists('job_title', $data) ? $this->clean($data['job_title']) : $employee->job_title,
            'employment_status' => $status,
            'employment_type' => (string) ($data['employment_type'] ?? $employee->employment_type),
            'hire_date' => array_key_exists('hire_date', $data) ? $data['hire_date'] : $employee->hire_date,
            'base_salary' => round((float) ($data['base_salary'] ?? $employee->base_salary), 2),
            'monthly_allowance' => round((float) ($data['monthly_allowance'] ?? $employee->monthly_allowance), 2),
            'is_active' => (bool) ($data['is_active'] ?? ($status === 'active')),
        ]);
        $employee->save();

        return $employee->fresh('branch');
    }

    public function deleteStaff(Employee $employee): void
    {
        if (DrivingSalaryPayment::query()->where('employee_id', $employee->id)->exists()) {
            throw ValidationException::withMessages([
                'employee' => ['This staff member has salary payments. Set their employment status instead of deleting them.'],
            ]);
        }

        $employee->delete();
    }

    public function employeeFor(User $user, int $employeeId, Request $request): Employee
    {
        $organizationId = (int) ($this->access->organizationId($user, $request) ?? 0);
        $employee = Employee::query()
            ->where('organization_id', $organizationId)
            ->whereKey($employeeId)
            ->firstOrFail();

        $this->access->assertBranchAccess($user, $employee->branch_id ? (int) $employee->branch_id : null);

        return $employee;
    }

    /** @return array{data: list<array<string, mixed>>, summary: array<string, mixed>} */
    public function salaryPayments(Employee $employee, Request $request): array
    {
        $period = $this->periodDate($request);
        $payments = DrivingSalaryPayment::query()
            ->where('employee_id', $employee->id)
            ->orderByDesc('paid_at')
            ->orderByDesc('id')
            ->get();

        $paid = $this->paidMap([$employee->id], $period);

        return [
            'data' => $payments->map(fn (DrivingSalaryPayment $payment) => [
                'id' => $payment->id,
                'period' => $payment->period?->format('Y-m'),
                'amount' => (float) $payment->amount,
                'method' => $payment->method,
                'reference' => $payment->reference,
                'paid_at' => $payment->paid_at?->toIso8601String(),
                'notes' => $payment->notes,
            ])->values()->all(),
            'period' => $period,
            'summary' => $this->summaryFor(collect([$employee]), $paid),
        ];
    }

    /** @return array<string, mixed> */
    public function recordSalaryPayment(User $user, Employee $employee, array $data, Request $request): DrivingSalaryPayment
    {
        $period = $this->periodDate($request, 'period', $data['period'] ?? null);
        $paidAt = ! empty($data['paid_at'])
            ? CarbonImmutable::parse((string) $data['paid_at'])
            : CarbonImmutable::now();

        return DrivingSalaryPayment::create([
            'organization_id' => $employee->organization_id,
            'branch_id' => $employee->branch_id,
            'employee_id' => $employee->id,
            'period' => $period,
            'amount' => round((float) $data['amount'], 2),
            'method' => (string) ($data['method'] ?? 'cash'),
            'reference' => $this->clean($data['reference'] ?? null),
            'paid_at' => $paidAt,
            'notes' => $this->clean($data['notes'] ?? null),
            'created_by' => $user->id,
        ]);
    }

    public function deleteSalaryPayment(User $user, int $paymentId, Request $request): void
    {
        $organizationId = (int) ($this->access->organizationId($user, $request) ?? 0);
        $payment = DrivingSalaryPayment::query()
            ->where('organization_id', $organizationId)
            ->whereKey($paymentId)
            ->firstOrFail();

        $this->access->assertBranchAccess($user, $payment->branch_id ? (int) $payment->branch_id : null);
        $payment->delete();
    }

    /** @param  array<string, mixed>  $data */
    public function validatePaymentPayload(Request $request): array
    {
        return $request->validate([
            'period' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:99999999'],
            'method' => ['nullable', 'in:cash,mpesa,bank,cheque,other'],
            'reference' => ['nullable', 'string', 'max:80'],
            'paid_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
    }

    protected function staffQuery(User $user, Request $request): Builder
    {
        $organizationId = (int) ($this->access->organizationId($user, $request) ?? 0);
        $branchId = $this->driving->branchFilterId($user, $request);

        return Employee::query()
            ->where('organization_id', $organizationId)
            ->when($branchId !== null, fn (Builder $query) => $query->where('branch_id', $branchId));
    }

    /** @return list<string> */
    protected function employeeColumns(): array
    {
        return [
            'id',
            'organization_id',
            'branch_id',
            'user_id',
            'employee_code',
            'full_name',
            'phone',
            'email',
            'job_title',
            'employment_status',
            'employment_type',
            'hire_date',
            'base_salary',
            'monthly_allowance',
            'is_active',
        ];
    }

    /**
     * @param  list<int>  $employeeIds
     * @return array<int, float>
     */
    protected function paidMap(array $employeeIds, string $period): array
    {
        if ($employeeIds === []) {
            return [];
        }

        return DrivingSalaryPayment::query()
            ->whereIn('employee_id', $employeeIds)
            ->where('period', $period)
            ->selectRaw('employee_id, SUM(amount) as paid')
            ->groupBy('employee_id')
            ->pluck('paid', 'employee_id')
            ->map(fn ($amount) => (float) $amount)
            ->all();
    }

    /** @param  array<int, float>  $paid */
    protected function staffRow(Employee $employee, array $paid): array
    {
        $due = round((float) $employee->base_salary + (float) $employee->monthly_allowance, 2);
        $paidAmount = round((float) ($paid[$employee->id] ?? 0), 2);

        return [
            'id' => $employee->id,
            'employee_code' => $employee->employee_code,
            'full_name' => $employee->full_name,
            'phone' => $employee->phone,
            'email' => $employee->email,
            'job_title' => $employee->job_title,
            'employment_status' => $employee->employment_status,
            'employment_type' => $employee->employment_type,
            'hire_date' => $employee->hire_date,
            'base_salary' => (float) $employee->base_salary,
            'monthly_allowance' => (float) $employee->monthly_allowance,
            'salary_due' => $due,
            'paid_this_period' => $paidAmount,
            'balance_this_period' => max(0, round($due - $paidAmount, 2)),
            'is_active' => (bool) $employee->is_active,
            'branch_id' => $employee->branch_id,
            'branch_name' => $employee->branch?->branch_name,
            'user_id' => $employee->user_id,
        ];
    }

    /** @param  Collection<int, Employee>  $employees
     *  @param  array<int, float>  $paid
     */
    protected function summaryFor(Collection $employees, array $paid): array
    {
        $payroll = 0.0;
        $received = 0.0;

        foreach ($employees as $employee) {
            $payroll += (float) $employee->base_salary + (float) $employee->monthly_allowance;
            $received += (float) ($paid[$employee->id] ?? 0);
        }

        return [
            'staff_count' => $employees->count(),
            'payroll_total' => round($payroll, 2),
            'paid_total' => round($received, 2),
            'outstanding_total' => max(0, round($payroll - $received, 2)),
        ];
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

    protected function nextEmployeeCode(int $organizationId): string
    {
        $sequence = Employee::query()
            ->where('organization_id', $organizationId)
            ->where('employee_code', 'like', 'DRV-%')
            ->count() + 1;

        do {
            $code = 'DRV-'.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
            $exists = Employee::query()
                ->where('organization_id', $organizationId)
                ->where('employee_code', $code)
                ->exists();
            $sequence++;
        } while ($exists);

        return $code;
    }

    protected function firstName(string $fullName): ?string
    {
        $parts = preg_split('/\s+/', trim($fullName)) ?: [];

        return $parts[0] ?? null;
    }

    protected function lastName(string $fullName): ?string
    {
        $parts = preg_split('/\s+/', trim($fullName)) ?: [];
        array_shift($parts);

        return $parts !== [] ? implode(' ', $parts) : null;
    }

    protected function clean(mixed $value): ?string
    {
        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}
