<?php

namespace App\Http\Controllers\Api\V1\Spa;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\EmployeeCashAdvance;
use App\Models\EmployeeDeduction;
use App\Models\PayPeriod;
use App\Models\PayrollLine;
use App\Models\PayrollRun;
use App\Models\SaleItem;
use App\Models\Spa\SpaService;
use App\Models\Spa\SpaStaffPayout;
use App\Services\Auth\UserAccessService;
use App\Services\Hr\HrPayrollSettingsResolver;
use App\Services\Payroll\PayrollEarningsService;
use App\Http\Controllers\Api\V1\Operations\PayrollOperationsController;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SpaPayrollController extends Controller
{
    public function __construct(protected UserAccessService $access) {}

    protected function canViewPayrollSalary(Request $request): bool
    {
        $user = $request->user();
        if (! $user) {
            return false;
        }
        if ($user->is_admin || $user->is_super_admin) {
            return true;
        }

        $permissions = app(\App\Services\Auth\UserPermissionService::class);

        return $permissions->hasPermission($user, 'spa.staff.edit')
            || $permissions->hasPermission($user, 'hr.payroll.view')
            || $permissions->hasPermission($user, 'hr.manage');
    }

    public function show(Request $request)
    {
        $daily = $request->input('scope') === 'day';
        if (! $daily) {
            $this->assertReady();
        }
        $orgId = (int) $this->access->organizationId($request->user(), $request);
        if ($daily) {
            $day = Carbon::parse((string) $request->input('day', now()->toDateString()))->startOfDay();
            $period = $day->toDateString();
            $start = $day;
            $end = $day->copy()->endOfDay();
        } else {
            $period = $this->period($request);
            [$start, $end] = $this->periodBounds($period);
        }

        $staff = Employee::query()
            ->where('organization_id', $orgId)
            ->where('is_active', true)
            ->orderBy('full_name')
            ->get(['id', 'full_name', 'user_id', 'base_salary', 'branch_id']);

        $services = SpaService::query()
            ->where('organization_id', $orgId)
            ->get(['id', 'commission_percent', 'staff_ids'])
            ->keyBy('id');

        $byUser = [];
        foreach ($staff as $employee) {
            if ($employee->user_id) {
                $byUser[(int) $employee->user_id] = (int) $employee->id;
            }
        }

        $earned = [];
        $takings = [];
        $unassigned = 0.0;
        $unassignedTakings = 0.0;
        if (Schema::hasTable('sale_items') && Schema::hasTable('sales')) {
            $lines = SaleItem::query()
                ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
                ->where('sales.organization_id', $orgId)
                ->whereBetween('sales.created_at', [$start, $end])
                ->where(function ($query) {
                    $query->where('sale_items.product_code', 'like', 'svc-%')
                        ->orWhere('sale_items.product_code', 'spa-tip');
                })
                ->where(function ($query) {
                    $query->whereNull('sales.status')
                        ->orWhereNotIn('sales.status', ['cancelled', 'void', 'voided']);
                })
                ->get(['sale_items.product_code', 'sale_items.amount', 'sales.cashier_id', 'sales.fulfillment_meta']);

            foreach ($lines as $line) {
                $code = (string) $line->product_code;
                $meta = is_string($line->fulfillment_meta)
                    ? json_decode($line->fulfillment_meta, true)
                    : (array) $line->fulfillment_meta;
                $metaStaff = (int) ($meta['spa']['staff_id'] ?? 0);
                $amount = round((float) $line->amount, 2);
                $isTip = strcasecmp($code, 'spa-tip') === 0;
                $service = null;
                $commission = 0.0;
                if (! $isTip && preg_match('/^svc-(\d+)$/i', $code, $match)) {
                    $service = $services->get((int) $match[1]);
                    $percent = $service ? (float) $service->commission_percent : 0.0;
                    $commission = round($amount * $percent / 100, 2);
                } elseif (! $isTip) {
                    continue;
                }
                $assigned = array_values(array_filter(array_map('intval', (array) ($service->staff_ids ?? []))));
                $staffId = $metaStaff > 0
                    ? $metaStaff
                    : (count($assigned) === 1
                        ? $assigned[0]
                        : ($byUser[(int) $line->cashier_id] ?? null));
                if ($staffId) {
                    $takings[$staffId] = round(($takings[$staffId] ?? 0) + $amount, 2);
                    if ($commission > 0) {
                        $earned[$staffId] = round(($earned[$staffId] ?? 0) + $commission, 2);
                    }
                } else {
                    $unassignedTakings = round($unassignedTakings + $amount, 2);
                    if ($commission > 0) {
                        $unassigned = round($unassigned + $commission, 2);
                    }
                }
            }
        }

        $paid = (! $daily && Schema::hasTable('spa_staff_payouts'))
            ? SpaStaffPayout::query()
                ->where('organization_id', $orgId)
                ->where('period', $period)
                ->get()
                ->groupBy(fn (SpaStaffPayout $row) => $row->staff_id.'|'.$row->kind)
            : collect();

        $canViewSalary = $this->canViewPayrollSalary($request);
        $rows = $staff->map(function (Employee $employee) use ($earned, $takings, $paid, $canViewSalary) {
            $salary = round((float) $employee->base_salary, 2);
            $commission = round((float) ($earned[$employee->id] ?? 0), 2);
            $made = round((float) ($takings[$employee->id] ?? 0), 2);
            $salaryPaid = round((float) ($paid->get($employee->id.'|salary')?->sum('amount') ?? 0), 2);
            $commissionPaid = round((float) ($paid->get($employee->id.'|commission')?->sum('amount') ?? 0), 2);

            return [
                'id' => (int) $employee->id,
                'name' => (string) $employee->full_name,
                'takings' => $made,
                'salary' => $canViewSalary ? $salary : null,
                'salary_paid' => $canViewSalary ? $salaryPaid : null,
                'salary_due' => $canViewSalary ? round(max(0, $salary - $salaryPaid), 2) : null,
                'commission' => $commission,
                'commission_paid' => $commissionPaid,
                'commission_due' => round(max(0, $commission - $commissionPaid), 2),
            ];
        })->values();

        return response()->json(['data' => [
            'period' => $period,
            'scope' => $daily ? 'day' : 'month',
            'unassigned_commission' => $unassigned,
            'unassigned_takings' => $unassignedTakings,
            'staff' => $rows,
        ]]);
    }

    public function pay(Request $request)
    {
        $this->assertReady();
        $orgId = (int) $this->access->organizationId($request->user(), $request);
        $data = $request->validate([
            'staff_id' => ['required', 'integer', Rule::exists('employees', 'id')->where('organization_id', $orgId)],
            'period' => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'kind' => ['required', Rule::in(['salary', 'commission'])],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $payout = SpaStaffPayout::query()->create([
            'organization_id' => $orgId,
            'branch_id' => $request->filled('branch_id') ? (int) $request->input('branch_id') : null,
            'staff_id' => (int) $data['staff_id'],
            'period' => $data['period'],
            'kind' => $data['kind'],
            'amount' => round((float) $data['amount'], 2),
            'note' => $data['note'] ?? null,
            'paid_by' => $request->user()?->id,
            'paid_at' => now(),
        ]);

        return response()->json(['data' => [
            'id' => (int) $payout->id,
            'amount' => (float) $payout->amount,
            'kind' => $payout->kind,
            'period' => $payout->period,
        ]], 201);
    }

    protected function assertReady(): void
    {
        if (! Schema::hasTable('spa_staff_payouts')) {
            throw ValidationException::withMessages([
                'payroll' => 'Staff pay is not ready yet. Run the latest database migration.',
            ]);
        }
    }

    protected function period(Request $request): string
    {
        $period = (string) $request->input('period', now()->format('Y-m'));
        if (! preg_match('/^\d{4}-\d{2}$/', $period)) {
            throw ValidationException::withMessages(['period' => 'Use a month in YYYY-MM form.']);
        }

        return $period;
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    protected function periodBounds(string $period): array
    {
        $start = Carbon::createFromFormat('Y-m-d', $period.'-01')->startOfMonth();

        return [$start, $start->copy()->endOfMonth()];
    }

    /** GET /spa/payroll-sheet?from=&to= — salary and commission for the dates that are open. */
    public function sheet(Request $request)
    {
        $canViewSalary = $this->canViewPayrollSalary($request);
        [$start, $end] = $this->openedRange($request);
        $orgId = (int) $this->access->organizationId($request->user(), $request);
        $branchId = $this->branchId($request);
        $staff = $this->staffForBranch($orgId, $branchId);
        $earnings = app(PayrollEarningsService::class);
        $from = $start->toDateString();
        $to = $end->toDateString();
        $run = $this->runForRange($orgId, $branchId, $from, $to);

        if ($run && in_array($run->status, ['processed', 'paid'], true)) {
            $rows = PayrollLine::query()
                ->with('employee:id,full_name,base_salary')
                ->where('payroll_run_id', $run->id)
                ->when($branchId !== null, fn ($query) => $query->whereHas('employee', fn ($employee) => $employee
                    ->where('branch_id', $branchId)
                    ->orWhereNull('branch_id')))
                ->get()
                ->map(function (PayrollLine $line) {
                $employee = $line->employee;
                $payroll = data_get($line->statutory_meta, 'payroll', []);
                $details = collect($payroll['deductions_detail'] ?? []);
                $advanceRows = $details
                    ->where('type', 'cash_advance')
                    ->map(fn (array $row) => [
                        'id' => (int) ($row['id'] ?? 0),
                        'amount' => round((float) ($row['balance_before'] ?? $row['amount'] ?? 0), 2),
                        'balance' => round((float) ($row['balance_before'] ?? 0), 2),
                        'status' => 'deducted',
                        'date' => $row['advance_date'] ?? null,
                        'notes' => $row['name'] ?? null,
                        'deducts' => round((float) ($row['amount'] ?? 0), 2),
                    ])
                    ->values();
                $deductionRows = $details
                    ->where('type', '!=', 'cash_advance')
                    ->map(fn (array $row) => [
                        'id' => (int) ($row['id'] ?? 0),
                        'name' => (string) ($row['name'] ?? 'Deduction'),
                        'amount' => round((float) ($row['amount'] ?? 0), 2),
                    ])
                    ->values();

                return [
                    'id' => (int) $line->employee_id,
                    'name' => (string) ($employee?->full_name ?? 'Staff'),
                    'monthly_salary' => (float) ($employee?->base_salary ?? 0),
                    'salary' => round((float) ($payroll['period_basic'] ?? $payroll['basic_salary'] ?? 0), 2),
                    'commission' => round((float) ($payroll['service_commission'] ?? 0), 2),
                    'gross_pay' => round((float) $line->gross_pay, 2),
                    'deductions' => round((float) $deductionRows->sum('amount'), 2),
                    'cash_advances' => round((float) $advanceRows->sum('deducts'), 2),
                    'statutory_deductions' => round(
                        (float) $line->nssf + (float) $line->shif
                            + (float) $line->housing_levy + (float) $line->paye,
                        2,
                    ),
                    'nssf' => round((float) $line->nssf, 2),
                    'shif' => round((float) $line->shif, 2),
                    'housing_levy' => round((float) $line->housing_levy, 2),
                    'paye' => round((float) $line->paye, 2),
                    'net' => round((float) $line->net_pay, 2),
                    'deduction_rows' => $deductionRows,
                    'advance_rows' => $advanceRows,
                ];
            })->values();
        } else {
            $hr = HrPayrollSettingsResolver::forOrganizationId($orgId);
            $includeOtherDeductions = (bool) ($hr['include_other_deductions_in_payroll'] ?? true);
            $deductAdvances = (bool) ($hr['enable_cash_advance_deductions'] ?? false)
                && (bool) ($hr['deduct_cash_advances_on_payroll'] ?? false);

            $deductions = $staff->isEmpty() || ! $includeOtherDeductions
                ? collect()
                : EmployeeDeduction::query()
                    ->whereIn('employee_id', $staff->pluck('id'))
                    ->where('is_active', true)
                    ->get()
                    ->groupBy('employee_id');
            $advances = $staff->isEmpty()
                ? collect()
                : EmployeeCashAdvance::query()
                    ->whereIn('employee_id', $staff->pluck('id'))
                    ->whereIn('status', ['pending', 'open'])
                    ->whereDate('advance_date', '<=', $to)
                    ->orderByDesc('advance_date')
                    ->get()
                    ->groupBy('employee_id');

            $rows = $staff->map(function (Employee $employee) use ($earnings, $deductions, $advances, $from, $to, $deductAdvances) {
                $monthly = round((float) $employee->base_salary, 2);
                $salary = $earnings->openedRangeSalary($monthly, $from, $to);
                $commission = $earnings->serviceCommissionForEmployee($employee, $from, $to);
                $deductionRows = ($deductions->get($employee->id) ?? collect())
                    ->map(function (EmployeeDeduction $row) use ($monthly, $commission) {
                        $amount = $row->payrollDeductionAmount($monthly + $commission);

                        return [
                            'id' => (int) $row->id,
                            'name' => (string) $row->name,
                            'amount' => $amount,
                        ];
                    })
                    ->filter(fn (array $row) => $row['amount'] > 0)
                    ->values();
                $advanceRows = ($advances->get($employee->id) ?? collect())
                    ->map(fn (EmployeeCashAdvance $row) => [
                        'id' => (int) $row->id,
                        'amount' => round((float) $row->amount, 2),
                        'balance' => round((float) $row->balance, 2),
                        'status' => (string) $row->status,
                        'date' => $row->advance_date?->toDateString(),
                        'notes' => $row->notes,
                        'deducts' => $deductAdvances && $row->status === 'open'
                            ? $row->payrollDeductionAmount()
                            : 0.0,
                    ])
                    ->values();
                $deductionTotal = round((float) $deductionRows->sum('amount'), 2);
                $advanceTotal = round((float) $advanceRows->sum('deducts'), 2);

                return [
                    'id' => (int) $employee->id,
                    'name' => (string) $employee->full_name,
                    'monthly_salary' => $monthly,
                    'salary' => $salary,
                    'commission' => $commission,
                    'deductions' => $deductionTotal,
                    'cash_advances' => $advanceTotal,
                    'net' => round($salary + $commission - $deductionTotal - $advanceTotal, 2),
                    'deduction_rows' => $deductionRows,
                    'advance_rows' => $advanceRows,
                ];
            })->values();

            if (! $canViewSalary) {
                $rows = $rows->map(function (array $row): array {
                    $row['monthly_salary'] = null;
                    $row['salary'] = null;
                    $row['net'] = null;
                    return $row;
                });
            }
        }

        if (! $canViewSalary) {
            $rows = $rows->map(function (array $row): array {
                foreach ([
                    'monthly_salary',
                    'salary',
                    'salary_paid',
                    'salary_due',
                    'gross_pay',
                    'statutory_deductions',
                    'nssf',
                    'shif',
                    'housing_levy',
                    'paye',
                    'commission',
                    'commission_paid',
                    'commission_due',
                    'deductions',
                    'cash_advances',
                    'net',
                    'deduction_rows',
                    'advance_rows',
                ] as $key) {
                    $row[$key] = null;
                }
                return $row;
            });
        }

        return response()->json(['data' => [
            'from' => $from,
            'to' => $to,
            'run' => $run ? [
                'id' => (int) $run->id,
                'status' => (string) $run->status,
                'total_gross' => $canViewSalary ? round((float) $run->total_gross, 2) : null,
                'total_net' => $canViewSalary ? round((float) $run->total_net, 2) : null,
            ] : null,
            'staff' => $rows,
            'totals' => [
                'salary' => $canViewSalary ? round((float) $rows->sum('salary'), 2) : null,
                'commission' => $canViewSalary ? round((float) $rows->sum('commission'), 2) : null,
                'deductions' => $canViewSalary ? round((float) $rows->sum('deductions'), 2) : null,
                'cash_advances' => $canViewSalary ? round((float) $rows->sum('cash_advances'), 2) : null,
                'net' => $canViewSalary ? round((float) $rows->sum('net'), 2) : null,
            ],
        ]]);
    }

    public function history(Request $request)
    {
        $this->assertReady();
        $canViewSalary = $this->canViewPayrollSalary($request);
        $orgId = (int) $this->access->organizationId($request->user(), $request);
        $branchId = $this->branchId($request);
        $lineScope = fn ($lines) => $branchId === null
            ? null
            : $lines->whereHas('employee', fn ($employee) => $employee
                ->where('branch_id', $branchId)
                ->orWhereNull('branch_id'));
        $runs = PayrollRun::query()
            ->with('payPeriod:id,period_code,period_start,period_end')
            ->withCount(['lines as employee_count' => $lineScope])
            ->withSum(['lines as scoped_gross_total' => $lineScope], 'gross_pay')
            ->withSum(['lines as scoped_net_total' => $lineScope], 'net_pay')
            ->where('organization_id', $orgId)
            ->where('status', '!=', 'void')
            ->whereHas('payPeriod', fn ($query) => $query->where('period_code', 'like', 'spa-%'))
            ->when($branchId !== null, fn ($query) => $query->where(fn ($scope) => $scope
                ->where('branch_id', $branchId)
                ->orWhereNull('branch_id')))
            ->orderByDesc('run_date')
            ->orderByDesc('id')
            ->paginate(min(max((int) $request->input('per_page', 25), 1), 100));

        $runs->getCollection()->transform(fn (PayrollRun $run) => [
            'id' => (int) $run->id,
            'status' => (string) $run->status,
            'run_date' => $run->run_date?->toDateString(),
            'period_start' => $run->payPeriod?->period_start?->toDateString(),
            'period_end' => $run->payPeriod?->period_end?->toDateString(),
            'total_gross' => $canViewSalary ? round((float) $run->scoped_gross_total, 2) : null,
            'total_net' => $canViewSalary ? round((float) $run->scoped_net_total, 2) : null,
            'employee_count' => (int) $run->employee_count,
            'paid_at' => $run->paid_at?->toIso8601String(),
            'payment_reference' => $run->payment_reference,
        ]);

        return response()->json($runs);
    }

    public function historyDetail(Request $request, int $run)
    {
        $this->assertReady();
        $orgId = (int) $this->access->organizationId($request->user(), $request);
        $branchId = $this->branchId($request);
        $payrollRun = PayrollRun::query()
            ->with('payPeriod:id,period_code,period_start,period_end')
            ->whereKey($run)
            ->where('organization_id', $orgId)
            ->whereHas('payPeriod', fn ($query) => $query->where('period_code', 'like', 'spa-%'))
            ->when($branchId !== null, fn ($query) => $query->where(fn ($scope) => $scope
                ->where('branch_id', $branchId)
                ->orWhereNull('branch_id')))
            ->firstOrFail();

        $lines = PayrollLine::query()
            ->with('employee:id,full_name')
            ->where('payroll_run_id', $payrollRun->id)
            ->when($branchId !== null, fn ($query) => $query->whereHas('employee', fn ($employee) => $employee
                ->where('branch_id', $branchId)
                ->orWhereNull('branch_id')))
            ->get()
            ->map(function (PayrollLine $line) use ($request) {
                $payroll = data_get($line->statutory_meta, 'payroll', []);
                $canViewSalary = $this->canViewPayrollSalary($request);

                return [
                    'employee_id' => (int) $line->employee_id,
                    'employee_name' => (string) ($line->employee?->full_name ?? 'Staff'),
                    'salary' => $canViewSalary
                        ? round((float) ($payroll['period_basic'] ?? $payroll['basic_salary'] ?? 0), 2)
                        : null,
                    'commission' => $canViewSalary ? round((float) ($payroll['service_commission'] ?? 0), 2) : null,
                    'gross_pay' => $canViewSalary ? round((float) $line->gross_pay, 2) : null,
                    'nssf' => $canViewSalary ? round((float) $line->nssf, 2) : null,
                    'shif' => $canViewSalary ? round((float) $line->shif, 2) : null,
                    'housing_levy' => $canViewSalary ? round((float) $line->housing_levy, 2) : null,
                    'paye' => $canViewSalary ? round((float) $line->paye, 2) : null,
                    'other_deductions' => $canViewSalary ? round((float) $line->other_deductions, 2) : null,
                    'deductions' => $canViewSalary ? round((float) $line->deductions, 2) : null,
                    'net_pay' => $canViewSalary ? round((float) $line->net_pay, 2) : null,
                    'deductions_detail' => $canViewSalary ? ($payroll['deductions_detail'] ?? []) : null,
                ];
            })
            ->values();

        return response()->json(['data' => [
            'run' => [
                'id' => (int) $payrollRun->id,
                'status' => (string) $payrollRun->status,
                'run_date' => $payrollRun->run_date?->toDateString(),
                'period_start' => $payrollRun->payPeriod?->period_start?->toDateString(),
                'period_end' => $payrollRun->payPeriod?->period_end?->toDateString(),
                'total_gross' => $this->canViewPayrollSalary($request)
                    ? round((float) $lines->sum('gross_pay'), 2)
                    : null,
                'total_net' => $this->canViewPayrollSalary($request)
                    ? round((float) $lines->sum('net_pay'), 2)
                    : null,
                'paid_at' => $payrollRun->paid_at?->toIso8601String(),
                'payment_reference' => $payrollRun->payment_reference,
            ],
            'lines' => $lines,
        ]]);
    }

    /** POST /spa/payroll/deductions */
    public function storeDeduction(Request $request)
    {
        $orgId = (int) $this->access->organizationId($request->user(), $request);
        $data = $request->validate([
            'employee_id' => ['required', 'integer', Rule::exists('employees', 'id')->where('organization_id', $orgId)],
            'name' => ['required', 'string', 'max:200'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);
        $employee = Employee::query()->where('organization_id', $orgId)->findOrFail((int) $data['employee_id']);
        $row = EmployeeDeduction::query()->create([
            'employee_id' => $employee->id,
            'branch_id' => $employee->branch_id,
            'name' => $data['name'],
            'calc_type' => 'fixed',
            'amount' => round((float) $data['amount'], 2),
            'is_active' => true,
            'frequency' => EmployeeDeduction::FREQUENCY_ONE_TIME,
            'start_date' => now()->toDateString(),
            'notes' => $data['notes'] ?? null,
        ]);

        return response()->json(['data' => [
            'id' => (int) $row->id,
            'name' => $row->name,
            'amount' => round((float) $row->amount, 2),
        ]], 201);
    }

    /** POST /spa/payroll/cash-advances */
    public function storeAdvance(Request $request)
    {
        $orgId = (int) $this->access->organizationId($request->user(), $request);
        $hr = HrPayrollSettingsResolver::forOrganizationId($orgId);
        if (! $hr['enable_cash_advance_deductions']) {
            throw ValidationException::withMessages([
                'amount' => ['Cash advances are turned off in payroll settings.'],
            ]);
        }
        $data = $request->validate([
            'employee_id' => ['required', 'integer', Rule::exists('employees', 'id')->where('organization_id', $orgId)],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'advance_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);
        $employee = Employee::query()->where('organization_id', $orgId)->findOrFail((int) $data['employee_id']);
        $amount = round((float) $data['amount'], 2);
        $row = EmployeeCashAdvance::query()->create([
            'employee_id' => $employee->id,
            'organization_id' => $orgId,
            'branch_id' => $employee->branch_id,
            'advance_date' => $data['advance_date'] ?? now()->toDateString(),
            'amount' => $amount,
            'balance' => $amount,
            'status' => 'open',
            'repayment_mode' => 'full_next_cycle',
            'notes' => $data['notes'] ?? null,
        ]);

        return response()->json(['data' => [
            'id' => (int) $row->id,
            'amount' => $amount,
            'status' => 'open',
        ]], 201);
    }

    /** POST /spa/payroll/process — open the dates and pay the team in one payroll run. */
    public function process(Request $request)
    {
        [$start, $end] = $this->openedRange($request);
        $orgId = (int) $this->access->organizationId($request->user(), $request);
        $branchId = $this->branchId($request);
        $from = $start->toDateString();
        $to = $end->toDateString();
        $period = PayPeriod::query()->firstOrCreate(
            [
                'organization_id' => $orgId,
                'period_code' => $this->periodCode($from, $to),
            ],
            [
                'period_start' => $from,
                'period_end' => $to,
                'status' => 'open',
            ],
        );

        $run = $this->runForRange($orgId, $branchId, $from, $to);
        if ($run && $run->status === 'paid') {
            return response()->json([
                'message' => 'This date range has already been paid. Open different dates to run payroll again.',
            ], 422);
        }

        if (! $run) {
            $hr = HrPayrollSettingsResolver::forOrganizationId($orgId);
            $needsApproval = (bool) ($hr['require_payroll_approval'] ?? false);
            $run = PayrollRun::query()->create([
                'organization_id' => $orgId,
                'pay_period_id' => $period->id,
                'branch_id' => $branchId,
                'run_date' => now()->toDateString(),
                'status' => $needsApproval ? 'approved' : 'draft',
                'approved_by' => $needsApproval ? $request->user()?->id : null,
                'approved_at' => $needsApproval ? now() : null,
                'total_gross' => 0,
                'total_net' => 0,
            ]);
        }

        $request->merge([
            'sync' => true,
            'service_payroll' => true,
            'include_allowances' => true,
            'include_deductions' => true,
            'include_other_deductions' => true,
            'include_overtime' => true,
            'use_attendance_proration' => false,
        ]);

        return app(PayrollOperationsController::class)->processAuto($request, (string) $run->id);
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    protected function openedRange(Request $request): array
    {
        $data = $request->validate([
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
        ]);
        $start = Carbon::parse($data['from'])->startOfDay();
        $end = Carbon::parse($data['to'])->startOfDay();
        if ($start->diffInDays($end) > 62) {
            throw ValidationException::withMessages([
                'to' => ['Choose a range of 62 days or less.'],
            ]);
        }
        if ($end->greaterThan(now()->startOfDay())) {
            throw ValidationException::withMessages([
                'to' => ['The end date cannot be in the future.'],
            ]);
        }

        return [$start, $end];
    }

    protected function periodCode(string $from, string $to): string
    {
        return 'spa-'.$from.'-'.$to;
    }

    protected function branchId(Request $request): ?int
    {
        $user = $request->user();
        $locked = $user ? $this->access->branchId($user) : null;
        $requested = $request->filled('branch_id') ? (int) $request->input('branch_id') : null;
        if ($locked !== null) {
            if ($requested !== null && $requested !== $locked) {
                abort(403, 'You do not have access to this branch.');
            }

            return $locked;
        }
        if ($requested !== null && $user) {
            $this->access->assertBranchInOrganization($user, $requested, $request);

            return $requested;
        }

        return null;
    }

    protected function staffForBranch(int $orgId, ?int $branchId)
    {
        return Employee::query()
            ->where('organization_id', $orgId)
            ->where('is_active', true)
            ->when($branchId !== null, fn ($query) => $query->where(fn ($scope) => $scope
                ->where('branch_id', $branchId)
                ->orWhereNull('branch_id')))
            ->orderBy('full_name')
            ->get();
    }

    protected function runForRange(int $orgId, ?int $branchId, string $from, string $to): ?PayrollRun
    {
        $period = PayPeriod::query()
            ->where('organization_id', $orgId)
            ->where('period_code', $this->periodCode($from, $to))
            ->first();
        if (! $period) {
            return null;
        }

        return PayrollRun::query()
            ->where('organization_id', $orgId)
            ->where('pay_period_id', $period->id)
            ->where('status', '!=', 'void')
            ->when($branchId !== null, fn ($query) => $query->where(fn ($scope) => $scope
                ->where('branch_id', $branchId)
                ->orWhereNull('branch_id')))
            ->orderByDesc('id')
            ->first();
    }
}
