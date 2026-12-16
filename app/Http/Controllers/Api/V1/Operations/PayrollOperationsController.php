<?php

namespace App\Http\Controllers\Api\V1\Operations;

use App\Http\Controllers\Concerns\FindsOrganizationEmployee;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\Organization;
use App\Models\PayrollLine;
use App\Models\PayrollRun;
use App\Services\Accounting\PayrollJournalService;
use App\Services\Erp\ErpContext;
use App\Services\Auth\UserAccessService;
use App\Services\Auth\UserPermissionService;
use App\Services\Hr\HrPayrollSettingsResolver;
use App\Services\Payroll\KenyaStatutoryCalculator;
use App\Services\Payroll\KenyaStatutoryReference;
use App\Models\PayPeriod;
use App\Services\Payroll\PayPeriodStatusService;
use App\Services\Payroll\PayrollCycleSettlementService;
use App\Services\Payroll\PayrollEarningsService;
use App\Services\Payroll\PayrollAutoProcessService;
use App\Services\Payroll\PayrollCashAdvanceNetGuard;
use App\Services\Payroll\PayrollRunScheduleService;
use App\Services\Payroll\PayrollReceiptMailService;
use App\Services\Background\BackgroundTaskService;
use App\Jobs\ProcessPayrollAutoJob;
use App\Services\Notifications\ActionRequestService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PayrollOperationsController extends Controller
{
    use FindsOrganizationEmployee;

    public function __construct(
        protected KenyaStatutoryCalculator $calculator,
        protected PayrollEarningsService $earnings,
        protected PayrollAutoProcessService $autoProcess,
        protected PayrollCycleSettlementService $settlements,
        protected ErpContext $erp,
        protected BackgroundTaskService $tasks,
    ) {}

    protected function findScopedPayrollRun(Request $request, int|string $runId, array $with = ['payPeriod']): PayrollRun
    {
        $query = PayrollRun::query()->with($with)->whereKey((int) $runId);
        $user = $request->user();
        if ($user) {
            $access = app(UserAccessService::class);
            $access->scopeOrganization($query, $user, 'organization_id', $request);
            if (($branchId = $access->branchId($user)) !== null) {
                $query->where('branch_id', $branchId);
            }
        }

        $run = $query->first();
        if (! $run) {
            abort(404, 'Payroll run not found.');
        }

        return $run;
    }

    /** GET /payroll/kenya-statutory — formulas and rates for UI */
    public function kenyaStatutory()
    {
        return response()->json(KenyaStatutoryReference::describe());
    }

    /** GET /payroll/run-schedule — when payroll may run and which periods apply today */
    public function runSchedule(Request $request)
    {
        $orgId = $request->user()?->organization_id;
        $user = $request->user();
        $access = app(UserAccessService::class);
        $branchId = $user ? $access->branchId($user) : null;
        $requestedBranchId = $request->query('branch_id');
        if ($branchId !== null) {
            if ($requestedBranchId !== null && (int) $requestedBranchId !== $branchId) {
                abort(403, 'You do not have access to this branch.');
            }
        } elseif ($requestedBranchId !== null && $user) {
            validator(['branch_id' => $requestedBranchId], ['branch_id' => 'required|integer'])
                ->validate();
            $branchId = (int) $requestedBranchId;
            $access->assertBranchInOrganization($user, $branchId, $request);
        } elseif ($user && ! $access->isOrgWide($user)) {
            abort(422, 'Your account must be assigned to a branch before running payroll.');
        }

        $scheduleService = app(PayrollRunScheduleService::class);
        $schedule = $scheduleService->describe(null, $orgId ? (int) $orgId : null, $branchId);
        if ($orgId) {
            $schedule['periods'] = $scheduleService
                ->eligiblePeriodsForRun((int) $orgId, branchId: $branchId)
                ->values();
        }

        return response()->json($schedule);
    }

    /** GET /payroll/calculate — preview Kenya statutory breakdown for a gross amount */
    public function calculate(Request $request)
    {
        $data = $request->validate([
            'gross_pay' => 'required|numeric|min:0',
            'other_deductions' => 'nullable|numeric|min:0',
        ]);

        return response()->json(
            $this->calculator->calculateMonthly(
                (float) $data['gross_pay'],
                (float) ($data['other_deductions'] ?? 0),
                0,
                (int) ($request->user()?->organization_id ?? 0),
            )
        );
    }

    /**
     * POST /payroll/runs/{runId}/process
     * Lines may omit statutory fields; set auto_calculate=true to compute PAYE/NSSF/SHIF/AHL.
     */
    public function processRun(Request $request, string $runId)
    {
        $run = $this->findScopedPayrollRun($request, $runId);
        if ($run->payPeriod && ! str_starts_with((string) $run->payPeriod->period_code, 'spa-')) {
            app(PayrollRunScheduleService::class)->assertCanRunPayrollForPeriod($run->payPeriod);
        }
        $orgId = (int) ($run->organization_id ?? $request->user()?->organization_id ?? 0);
        $this->assertPayrollRunProcessable($run, $orgId);
        $payload = $request->validate([
            'auto_calculate' => 'nullable|boolean',
            'close_cycle' => 'nullable|boolean',
            'include_overtime' => 'nullable|boolean',
            'include_other_deductions' => 'nullable|boolean',
            'include_deductions' => 'nullable|boolean',
            'lines' => 'required|array',
            'lines.*.employee_id' => 'required|integer',
            'lines.*.basic_salary' => 'nullable|numeric|min:0',
            'lines.*.allowances' => 'nullable|numeric|min:0',
            'lines.*.gross_pay' => 'nullable|numeric|min:0',
            'lines.*.other_deductions' => 'nullable|numeric|min:0',
            'lines.*.payroll_meta' => 'nullable|array',
            'lines.*.nssf' => 'nullable|numeric|min:0',
            'lines.*.shif' => 'nullable|numeric|min:0',
            'lines.*.housing_levy' => 'nullable|numeric|min:0',
            'lines.*.paye' => 'nullable|numeric|min:0',
            'lines.*.deductions' => 'nullable|numeric|min:0',
        ]);

        $orgId = (int) ($run->organization_id ?? $request->user()?->organization_id ?? 0);
        $hr = HrPayrollSettingsResolver::forOrganizationId($orgId);

        $autoCalculate = (bool) ($payload['auto_calculate'] ?? $hr['auto_calculate_statutory']);
        $closeCycle = (bool) ($payload['close_cycle'] ?? $hr['close_cycle_on_process']);
        $settlementOptions = [
            'include_overtime' => (bool) ($payload['include_overtime'] ?? $hr['include_overtime_in_payroll']),
            'include_other_deductions' => (bool) (
                $payload['include_other_deductions']
                ?? $payload['include_deductions']
                ?? $hr['include_other_deductions_in_payroll']
            ),
        ];

        return DB::transaction(function () use ($request, $run, $payload, $autoCalculate, $closeCycle, $settlementOptions, $orgId) {
            PayrollLine::where('payroll_run_id', $run->id)->delete();
            $grossTotal = 0;
            $netTotal = 0;

            // Preload employees referenced by the input lines to avoid N+1 queries.
            $employeeIds = array_values(array_unique(array_map(fn($l) => (int) ($l['employee_id'] ?? 0), $payload['lines'])));
            $employeeQuery = Employee::query()
                ->where('is_driving_school_staff', false)
                ->whereIn('id', $employeeIds);
            $user = $request->user();
            if ($user) {
                $access = app(UserAccessService::class);
                $access->scopeOrganization($employeeQuery, $user, 'organization_id', $request);
                $access->scopeBranchIfLimited($employeeQuery, $user);
            }
            if ($run->branch_id !== null) {
                $employeeQuery->where('branch_id', (int) $run->branch_id);
            }
            $employees = $employeeQuery->get()->keyBy(fn ($e) => (int) $e->id);

            foreach ($payload['lines'] as $lineIndex => $lineInput) {
                $employeeId = (int) ($lineInput['employee_id'] ?? 0);
                $employee = $employees[$employeeId] ?? null;
                if (! $employee) {
                    abort(404, "Employee not found: {$employeeId}");
                }
                $basic = (float) ($lineInput['basic_salary'] ?? $employee->base_salary ?? 0);
                $allowances = (float) ($lineInput['allowances'] ?? 0);
                $meta = is_array($lineInput['payroll_meta'] ?? null) ? $lineInput['payroll_meta'] : [];
                $overtime = (float) ($meta['overtime'] ?? 0);
                $periodGross = (float) ($lineInput['gross_pay'] ?? ($basic + $allowances + $overtime));
                $other = (float) ($lineInput['other_deductions'] ?? 0);

                // PAYE / NSSF / SHIF / AHL use the employee's contract monthly basic+allowance
                // (do NOT include overtime). Overtime remains part of the period gross
                // for net-pay calculation but should not increase statutory deductions.
                $contractBasic = (float) ($meta['contract_monthly_salary'] ?? $employee->base_salary ?? $basic);
                $monthlyAllowance = (float) ($meta['monthly_allowance'] ?? 0);
                $statutoryGross = round($contractBasic + $monthlyAllowance, 2);
                if ($statutoryGross <= 0) {
                    $statutoryGross = $periodGross;
                }

                $withShif = (bool) ($employee->pays_sha ?? true);
                $withNssf = (bool) ($employee->pays_nssf ?? true);
                $withHousing = (bool) ($employee->pays_housing_levy ?? true);
                $withPaye = (bool) ($employee->pays_paye ?? true);

                if ($autoCalculate || ! isset($lineInput['paye'])) {
                    $calc = $this->calculator->calculateMonthly(
                        $statutoryGross,
                        $other,
                        0,
                        $orgId,
                        $withShif,
                        $withNssf,
                        $withHousing,
                        $withPaye,
                    );
                    $calc = $this->applyStatutoryToPeriodGross($calc, $periodGross, $other);
                } else {
                    $calc = $this->manualLine(
                        $lineInput,
                        $periodGross,
                        $other,
                        $withShif,
                        $withNssf,
                        $withHousing,
                        $withPaye,
                    );
                }

                // Take only what net can absorb; leave unpaid advance balance for the next cycle.
                $guarded = app(PayrollCashAdvanceNetGuard::class)->apply($calc, $lineInput, $periodGross);
                $calc = $guarded['calc'];
                $lineInput = $guarded['line'];
                $payload['lines'][$lineIndex] = $lineInput;

                $calc['basic_salary'] = $basic;
                $calc['allowances'] = $allowances;
                $calc['statutory_gross'] = $statutoryGross;
                $calc['period_gross'] = round($periodGross, 2);
                $calc['statutory_based_on_contract_gross'] = true;
                $meta = is_array($lineInput['payroll_meta'] ?? null) ? $lineInput['payroll_meta'] : $meta;
                if ($meta !== []) {
                    $meta['contract_gross_for_statutory'] = $statutoryGross;
                    $calc['payroll'] = $meta;
                }

                PayrollLine::create([
                    'payroll_run_id' => $run->id,
                    'employee_id' => $employee->id,
                    'gross_pay' => $calc['gross_pay'],
                    'nssf' => $calc['nssf'],
                    'shif' => $calc['shif'],
                    'housing_levy' => $calc['housing_levy'],
                    'paye' => $calc['paye'],
                    'other_deductions' => $calc['other_deductions'],
                    'deductions' => $calc['deductions'],
                    'net_pay' => $calc['net_pay'],
                    'taxable_income' => $calc['taxable_income'],
                    'employer_nssf' => $calc['employer_nssf'],
                    'employer_housing' => $calc['employer_housing'],
                    'statutory_meta' => $calc,
                ]);

                $grossTotal += $calc['gross_pay'];
                $netTotal += $calc['net_pay'];
            }

            $run->update([
                'status' => 'processed',
                'total_gross' => round($grossTotal, 2),
                'total_net' => round($netTotal, 2),
                'processed_by' => $request->user()->id,
            ]);

            $run = $run->fresh('payPeriod');
            $closed = [];
            if ($closeCycle && $run->payPeriod) {
                $closed = $this->settlements->closeForRun(
                    $run,
                    $run->payPeriod,
                    $payload['lines'],
                    $settlementOptions,
                );
            }

            $gate = $this->erp->gateForUser($request->user());
            app(PayrollJournalService::class)->postIfEnabled($run->fresh('lines'), $request->user(), $gate);

            return response()->json(array_merge($run->toArray(), [
                'cycle_closed' => $closed,
            ]));
        });
    }

    /**
     * POST /payroll/runs/{runId}/process-auto
     * Uses attendance, leave, overtime, deductions, and cash advances when enabled.
     */
    public function processAuto(Request $request, string $runId)
    {
        $run = $this->findScopedPayrollRun($request, $runId);
        $period = $run->payPeriod;
        if (! $period) {
            return response()->json(['message' => 'Payroll run has no pay period.'], 422);
        }

        $servicePayroll = str_starts_with((string) $period->period_code, 'spa-')
            && $request->boolean('service_payroll');
        if (! $servicePayroll) {
            app(PayrollRunScheduleService::class)->assertCanRunPayrollForPeriod($period);
        }

        $orgId = (int) ($run->organization_id ?? $request->user()?->organization_id ?? 0);

        $options = $request->validate([
            'department_id' => 'nullable|integer|exists:departments,id',
            'exclude_employee_ids' => 'nullable|array|max:500',
            'exclude_employee_ids.*' => 'integer|distinct',
            'include_allowances' => 'nullable|boolean',
            'include_other_deductions' => 'nullable|boolean',
            'include_deductions' => 'nullable|boolean',
            'include_overtime' => 'nullable|boolean',
            'use_attendance_proration' => 'nullable|boolean',
            'service_payroll' => 'nullable|boolean',
        ]);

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

        // Always queue (unless sync=true) so the UI can show chunk progress and avoid an empty run page.
        if (! $request->boolean('sync')) {
            $task = $this->tasks->create('payroll_process_auto', $request->user(), [
                'run_id' => (int) $runId,
                'options' => $options,
            ]);
            $this->tasks->dispatch(ProcessPayrollAutoJob::class, $task);

            return response()->json([
                'message' => 'Payroll auto-process queued.',
                'task_id' => $task->id,
                'queued' => true,
            ], 202);
        }

        $built = $this->autoProcess->buildLines($run, $orgId, $options);
        $lines = $built['lines'];
        $skipped = $built['skipped'];

        if ($lines === []) {
            $reason = collect($skipped)
                ->map(fn ($row) => trim(($row['name'] ?? 'Employee').': '.($row['reason'] ?? '')))
                ->filter()
                ->implode('; ');
            $message = $servicePayroll
                ? 'No one in these dates has a salary or service commission to pay.'
                : 'No eligible employees to process. Assign a work shift and ensure the pay period has working days.';

            return response()->json([
                'message' => $reason === '' ? $message : $message.' '.$reason,
                'skipped' => $skipped,
            ], 422);
        }

        $request->merge([
            'auto_calculate' => true,
            'close_cycle' => true,
            'include_overtime' => $earningsOptions['include_overtime'],
            'include_other_deductions' => $earningsOptions['include_other_deductions'],
            'lines' => $lines,
        ]);

        $response = $this->processRun($request, $runId);

        $data = $response->getData(true);
        if (is_array($data)) {
            $data['skipped_employees'] = $skipped;
            $data['processed_count'] = count($lines);
        }

        return response()->json($data, $response->getStatusCode());
    }

    /** POST /payroll/runs/{runId}/approve */
    public function approveRun(Request $request, string $runId)
    {
        $run = $this->findScopedPayrollRun($request, $runId);
        $orgId = (int) ($request->user()?->organization_id ?? 0);
        $this->assertPayrollApprovalPermission($request->user(), $orgId);

        if ($run->status !== 'pending_approval') {
            return response()->json(['message' => 'Only payroll runs awaiting approval can be approved.'], 422);
        }

        $run->update([
            'status' => 'approved',
            'approved_by' => $request->user()->id,
            'approved_at' => now(),
        ]);
        app(ActionRequestService::class)->markResolvedFromDomain(
            'payroll_run',
            'payroll_run',
            (int) $run->id,
            'approved',
            $request->user(),
        );

        return response()->json($run->fresh(['payPeriod', 'approvedByUser']));
    }

    /** POST /payroll/runs/{runId}/reject */
    public function rejectRun(Request $request, string $runId)
    {
        $run = $this->findScopedPayrollRun($request, $runId);
        $orgId = (int) ($request->user()?->organization_id ?? 0);
        $this->assertPayrollApprovalPermission($request->user(), $orgId);

        if ($run->status !== 'pending_approval') {
            return response()->json(['message' => 'Only payroll runs awaiting approval can be rejected.'], 422);
        }

        $run->update(['status' => 'void']);
        app(ActionRequestService::class)->markResolvedFromDomain(
            'payroll_run',
            'payroll_run',
            (int) $run->id,
            'rejected',
            $request->user(),
        );

        return response()->json($run->fresh('payPeriod'));
    }

    /** POST /payroll/runs/{runId}/mark-paid */
    public function markPaidRun(Request $request, string $runId)
    {
        $run = $this->findScopedPayrollRun($request, $runId, ['payPeriod', 'lines']);
        $orgId = (int) ($request->user()?->organization_id ?? 0);
        $this->assertPayrollApprovalPermission($request->user(), $orgId);

        if ($run->status !== 'processed') {
            return response()->json(['message' => 'Only processed payroll runs can be marked as paid.'], 422);
        }

        if ($run->lines->isEmpty()) {
            return response()->json(['message' => 'Payroll run has no lines to pay.'], 422);
        }

        $payload = $request->validate([
            'payment_reference' => 'nullable|string|max:120',
        ]);

        $run->update([
            'status' => 'paid',
            'paid_by' => $request->user()->id,
            'paid_at' => now(),
            'payment_reference' => $payload['payment_reference'] ?? null,
        ]);

        if ($run->payPeriod) {
            app(PayPeriodStatusService::class)->sync($run->payPeriod);
        }

        return response()->json($run->fresh(['payPeriod', 'paidByUser', 'approvedByUser']));
    }

    /**
     * POST /payroll/runs/{runId}/exclude-lines
     * Remove selected employees from an unpaid payroll run and reopen their HR cycle items.
     */
    public function excludeLines(Request $request, string $runId)
    {
        $run = $this->findScopedPayrollRun($request, $runId, ['lines']);

        if ($run->status === 'paid') {
            return response()->json([
                'message' => 'Paid payroll runs cannot be changed. Employees already paid cannot be excluded.',
            ], 422);
        }

        $data = $request->validate([
            'line_ids' => 'required|array|min:1|max:500',
            'line_ids.*' => 'integer|distinct',
        ]);

        $lineIds = array_map('intval', $data['line_ids']);
        $lines = PayrollLine::query()
            ->where('payroll_run_id', $run->id)
            ->whereIn('id', $lineIds)
            ->get();

        if ($lines->isEmpty()) {
            return response()->json(['message' => 'No matching payroll lines found on this run.'], 422);
        }

        $employeeIds = $lines->pluck('employee_id')->map(fn ($id) => (int) $id)->unique()->values()->all();

        return DB::transaction(function () use ($run, $lines, $employeeIds) {
            $restored = app(PayrollCycleSettlementService::class)->restoreForEmployees($run, $employeeIds);
            PayrollLine::query()
                ->where('payroll_run_id', $run->id)
                ->whereIn('id', $lines->pluck('id')->all())
                ->delete();

            $remaining = PayrollLine::query()->where('payroll_run_id', $run->id)->get();
            $run->update([
                'total_gross' => round((float) $remaining->sum('gross_pay'), 2),
                'total_net' => round((float) $remaining->sum('net_pay'), 2),
            ]);

            return response()->json([
                'message' => $lines->count() === 1
                    ? 'Employee excluded from this payroll run.'
                    : $lines->count().' employees excluded from this payroll run.',
                'excluded_count' => $lines->count(),
                'excluded_employee_ids' => $employeeIds,
                'restored' => $restored,
                'run' => $run->fresh('payPeriod')->loadCount('lines as employee_count'),
            ]);
        });
    }

    /** POST /payroll/runs/{runId}/email-receipts — email payslip PDF to each employee with an email */
    public function emailReceipts(Request $request, string $runId)
    {
        $run = $this->findScopedPayrollRun($request, $runId, ['payPeriod', 'lines.employee']);
        if (! in_array($run->status, ['processed', 'paid'], true)) {
            return response()->json(['message' => 'Only processed or paid payroll runs can email receipts.'], 422);
        }
        if ($run->lines->isEmpty()) {
            return response()->json(['message' => 'Payroll run has no lines to email.'], 422);
        }

        $organization = $request->user()?->organization;
        if (! $organization) {
            $organization = Organization::query()->find($run->organization_id);
        }
        if (! $organization) {
            return response()->json(['message' => 'Organization not found.'], 422);
        }

        $result = app(PayrollReceiptMailService::class)->emailRun($run, $organization);
        if ($result['sent'] === 0 && $result['failed'] === 0 && $result['skipped'] > 0) {
            return response()->json([
                'message' => 'No receipts sent — employees are missing email addresses.',
                'sent' => $result['sent'],
                'skipped' => $result['skipped'],
                'failed' => $result['failed'],
                'details' => $result['details'],
            ], 422);
        }
        if ($result['sent'] === 0 && $result['failed'] > 0) {
            return response()->json([
                'message' => 'Could not send payroll receipts. Check Organization → Notifications → Email setup.',
                'sent' => $result['sent'],
                'skipped' => $result['skipped'],
                'failed' => $result['failed'],
                'details' => $result['details'],
            ], 422);
        }

        $parts = ["Sent {$result['sent']}"];
        if ($result['skipped'] > 0) {
            $parts[] = "{$result['skipped']} skipped (no email)";
        }
        if ($result['failed'] > 0) {
            $parts[] = "{$result['failed']} failed";
        }

        return response()->json([
            'message' => implode(', ', $parts).'.',
            'sent' => $result['sent'],
            'skipped' => $result['skipped'],
            'failed' => $result['failed'],
            'details' => $result['details'],
        ]);
    }

    /** POST /payroll/runs/{runId}/lines/{lineId}/email-receipt */
    public function emailLineReceipt(Request $request, string $runId, string $lineId)
    {
        $run = $this->findScopedPayrollRun($request, $runId, ['payPeriod']);
        if (! in_array($run->status, ['processed', 'paid'], true)) {
            return response()->json(['message' => 'Only processed or paid payroll runs can email receipts.'], 422);
        }

        $line = PayrollLine::query()
            ->where('payroll_run_id', $run->id)
            ->whereKey((int) $lineId)
            ->with('employee')
            ->first();

        if (! $line) {
            return response()->json([
                'message' => 'Payroll line not found. It may have been excluded or the run was deleted.',
                'code' => 'payroll_line_not_found',
            ], 404);
        }

        $data = $request->validate([
            'to' => 'nullable|email',
        ]);

        $organization = $request->user()?->organization
            ?? Organization::query()->find($run->organization_id);
        if (! $organization) {
            return response()->json(['message' => 'Organization not found.'], 422);
        }

        $result = app(PayrollReceiptMailService::class)->emailLine(
            $run,
            $line,
            $organization,
            $data['to'] ?? null,
        );

        if (! $result['sent']) {
            return response()->json([
                'message' => $result['skipped_reason'] ?? 'Could not send payroll receipt.',
                'sent' => $result['sent'],
                'to' => $result['to'],
                'skipped_reason' => $result['skipped_reason'],
            ], 422);
        }

        return response()->json([
            'message' => 'Payroll receipt emailed to '.$result['to'].'.',
            'sent' => $result['sent'],
            'to' => $result['to'],
            'skipped_reason' => $result['skipped_reason'],
        ]);
    }

    protected function assertPayrollRunProcessable(PayrollRun $run, int $orgId): void
    {
        $runOrg = (int) ($run->organization_id ?: $run->payPeriod?->organization_id ?? 0);
        if ($orgId > 0 && $runOrg > 0 && $runOrg !== $orgId) {
            abort(404);
        }

        $hr = HrPayrollSettingsResolver::forOrganizationId($orgId ?: $runOrg);
        // Allow re-process of unpaid "processed" runs so statutory (e.g. PAYE) can be recalculated
        // after rate/formula fixes without deleting the run.
        if (! ($hr['require_payroll_approval'] ?? false)) {
            if (! in_array($run->status, ['draft', 'approved', 'processed'], true)) {
                abort(422, 'Payroll run cannot be processed in its current status.');
            }

            return;
        }

        if (! in_array($run->status, ['approved', 'processed'], true)) {
            abort(422, 'Payroll run must be approved before processing.');
        }
    }

    protected function assertPayrollApprovalPermission($user, int $orgId): void
    {
        if (! app(UserPermissionService::class)->canApprovePayrollRuns($user)) {
            abort(403, 'You do not have permission to approve payroll runs.');
        }
    }

    /**
     * Keep period earnings on the line, but statutory amounts computed on contract gross.
     *
     * @param  array<string, mixed>  $calc
     * @return array<string, mixed>
     */
    protected function applyStatutoryToPeriodGross(array $calc, float $periodGross, float $other): array
    {
        $periodGross = round(max(0, $periodGross), 2);
        $other = round(max(0, $other), 2);
        $statutory = round(
            (float) $calc['nssf']
            + (float) $calc['shif']
            + (float) $calc['housing_levy']
            + (float) $calc['paye'],
            2,
        );
        $deductions = round($statutory + $other, 2);

        $calc['gross_pay'] = $periodGross;
        $calc['other_deductions'] = $other;
        $calc['deductions'] = $deductions;
        $calc['net_pay'] = round(max(0, $periodGross - $deductions), 2);

        return $calc;
    }

    /** @param array<string, mixed> $lineInput */
    protected function manualLine(
        array $lineInput,
        float $gross,
        float $other,
        bool $withShif = true,
        bool $withNssf = true,
        bool $withHousing = true,
        bool $withPaye = true,
    ): array {
        $nssf = $withNssf ? (float) ($lineInput['nssf'] ?? 0) : 0.0;
        $shif = $withShif ? (float) ($lineInput['shif'] ?? 0) : 0.0;
        $housing = $withHousing ? (float) ($lineInput['housing_levy'] ?? 0) : 0.0;
        $paye = $withPaye ? (float) ($lineInput['paye'] ?? 0) : 0.0;
        $deductions = (float) ($lineInput['deductions'] ?? ($nssf + $shif + $housing + $paye + $other));
        $taxable = (float) max(0, $gross - $nssf - $shif - $housing);

        return [
            'gross_pay' => round($gross, 2),
            'nssf' => $nssf,
            'nssf_tier1' => $nssf,
            'nssf_tier2' => 0,
            'shif' => $shif,
            'housing_levy' => $housing,
            'taxable_income' => $taxable,
            'paye_before_relief' => $paye,
            'personal_relief' => 0,
            'insurance_relief' => 0,
            'paye' => $paye,
            'other_deductions' => $other,
            'deductions' => round($deductions, 2),
            'net_pay' => round($gross - $deductions, 2),
            'employer_nssf' => $nssf,
            'employer_housing' => $housing,
            'employer_total' => round($nssf + $housing, 2),
            'effective_label' => 'manual',
        ];
    }
}
