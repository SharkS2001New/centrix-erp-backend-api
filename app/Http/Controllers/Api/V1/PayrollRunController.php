<?php
namespace App\Http\Controllers\Api\V1;

use App\Models\PayPeriod;
use App\Models\PayrollLine;
use App\Models\PayrollRun;
use App\Models\User;
use App\Services\Hr\HrPayrollSettingsResolver;
use App\Services\Notifications\ActionRequestService;
use App\Services\Payroll\PayPeriodStatusService;
use App\Services\Payroll\PayrollRunApprovalService;
use App\Services\Payroll\PayrollCycleSettlementService;
use App\Services\Payroll\PayrollRunScheduleService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PayrollRunController extends BaseResourceController
{
    protected function modelClass(): string
    {
        return PayrollRun::class;
    }

    protected function findScopedRun(Request $request, string $id): PayrollRun
    {
        $query = PayrollRun::query()->whereKey($id);
        $user = $request->user();
        if ($user) {
            $this->access()->scopeOrganization($query, $user, 'organization_id', $request);
            $this->applyEmployeeBranchScope($query, $request);
        }

        return $query->first() ?? abort(404, 'Payroll run not found.');
    }

    /**
     * Runs have no branch of their own; scope them through their employee lines.
     */
    protected function applyEmployeeBranchScope($query, Request $request): void
    {
        $user = $request->user();
        if (! $user) {
            return;
        }

        $branchId = $this->access()->branchId($user);
        if ($branchId === null) {
            $raw = $request->input('filter.branch_id', $request->input('branch_id'));
            if ($raw === null || $raw === '') {
                return;
            }
            $branchId = (int) $raw;
            $this->access()->assertBranchInOrganization($user, $branchId, $request);
        }

        $query->whereHas('lines.employee', fn ($employee) => $employee->where('branch_id', $branchId));
    }

    public function index(Request $request)
    {
        $query = PayrollRun::query()
            ->with(['payPeriod', 'approvedByUser:id,full_name,username', 'paidByUser:id,full_name,username'])
            ->withCount('lines as employee_count');

        $user = $request->user();
        if ($user) {
            $this->access()->scopeOrganization($query, $user, 'organization_id', $request);
            $this->applyEmployeeBranchScope($query, $request);
        }

        foreach ((array) $request->input('filter', []) as $col => $val) {
            if (in_array($col, $this->filterableColumns(), true)) {
                $query->where($col, $val);
            }
        }

        $perPage = min((int) $request->input('per_page', 25), 200);

        $paginator = $query->orderByDesc('run_date')->orderByDesc('id')->paginate($perPage);
        $viewer = $request->user();
        $paginator->getCollection()->transform(fn (PayrollRun $run) => $this->runWithMeta($run, $viewer));

        return response()->json($paginator);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'pay_period_id' => 'required|integer|exists:pay_periods,id',
            'run_date' => 'required|date',
            'status' => 'nullable|in:draft,pending_approval,approved,processed,paid,void',
            'total_gross' => 'nullable|numeric|min:0',
            'total_net' => 'nullable|numeric|min:0',
        ]);

        $period = PayPeriod::findOrFail((int) $data['pay_period_id']);
        $orgId = (int) ($this->access()->organizationId($request->user(), $request) ?? 0);
        if ($orgId > 0 && (int) $period->organization_id !== $orgId) {
            throw ValidationException::withMessages([
                'pay_period_id' => ['Selected pay period does not belong to this organization.'],
            ]);
        }

        app(PayrollRunScheduleService::class)->assertCanRunPayrollForPeriod($period);
        app(PayrollRunScheduleService::class)->assertEligiblePeriodForRun($period);

        if (! isset($data['status'])) {
            $hr = HrPayrollSettingsResolver::forOrganizationId((int) $period->organization_id);
            $data['status'] = ($hr['require_payroll_approval'] ?? false) ? 'pending_approval' : 'draft';
        }

        $data['organization_id'] = (int) $period->organization_id;

        $run = PayrollRun::create($data);
        if ($run->status === 'pending_approval' && $request->user()) {
            app(PayrollRunApprovalService::class)->requestApproval($request->user(), $run->fresh('payPeriod'));
        }

        return response()->json($this->runWithMeta($run->load('payPeriod'), $request->user()), 201);
    }

    public function show(Request $request, string $id)
    {
        $run = $this->findScopedRun($request, $id)->load([
            'payPeriod',
            'approvedByUser:id,full_name,username',
            'paidByUser:id,full_name,username',
            'processedByUser:id,full_name,username',
        ])->loadCount('lines as employee_count');

        return response()->json($this->runWithMeta($run, $request->user()));
    }

    /**
     * Delete run and lines; restore closed attendance, overtime, advances, etc.
     * Paid runs are locked so disbursed payroll cannot be removed by mistake.
     */
    public function destroy(Request $request, string $id)
    {
        $run = $this->findScopedRun($request, $id)->load('payPeriod');

        if ($run->status === 'paid') {
            return response()->json([
                'message' => 'Paid payroll runs cannot be deleted. Marking as paid locks the run.',
            ], 422);
        }

        return DB::transaction(function () use ($run) {
            $period = $run->payPeriod;
            $restored = app(PayrollCycleSettlementService::class)->restoreForRun($run);
            PayrollLine::query()->where('payroll_run_id', $run->id)->delete();
            $run->delete();

            if ($period) {
                app(PayPeriodStatusService::class)->sync($period);
            }

            return response()->json([
                'message' => 'Payroll run deleted. Related HR records were reopened for that period.',
                'restored' => $restored,
            ], 200);
        });
    }

    protected function runWithMeta(PayrollRun $run, ?User $viewer = null): PayrollRun
    {
        $meta = $run->deleteMeta();
        $run->setAttribute('can_delete', $meta['can_delete']);
        $run->setAttribute('delete_locked_after', $meta['delete_locked_after']);
        $run->setAttribute('delete_lock_minutes', $meta['delete_lock_minutes']);
        $run->setAttribute('delete_blocked_reason', $meta['delete_blocked_reason']);

        if ($viewer && $run->status === 'pending_approval') {
            $run->setAttribute(
                'action_request',
                app(ActionRequestService::class)->presentPendingFor(
                    $viewer,
                    'payroll_run',
                    'payroll_run',
                    (int) $run->id,
                ),
            );
        }

        return $run;
    }
}
