<?php

namespace App\Http\Controllers\Api\V1\Operations;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Expense;
use App\Models\ServiceLaborer;
use App\Models\ServiceLaborerLoan;
use App\Services\Accounting\CasualPaymentExpenseCategoryService;
use App\Services\Accounting\ExpenseApprovalService;
use App\Services\Accounting\ExpenseJournalService;
use App\Services\Auth\UserAccessService;
use App\Services\Erp\ErpContext;
use App\Services\Sales\CasualLoanService;
use App\Services\Sales\CasualStatementService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class ServiceLaborerAccountController extends Controller
{
    public function __construct(
        private readonly ErpContext $erp,
        private readonly UserAccessService $access,
        private readonly CasualLoanService $loans,
        private readonly CasualStatementService $statements,
    ) {}

    public function periodStatement(Request $request)
    {
        $this->ensureEnabled($request);
        [$periodStart, $periodEnd, $branchIds] = $this->statementScope($request);

        return response()->json($this->statements->periodStatement(
            (int) $this->access->organizationId($request->user(), $request),
            $branchIds,
            $periodStart,
            $periodEnd,
        ));
    }

    public function laborerStatement(Request $request, int $laborerId)
    {
        $this->ensureEnabled($request);
        [$periodStart, $periodEnd, $branchIds, $organizationId] = $this->statementScope($request, true);
        $laborer = $this->laborerForScope($organizationId, $laborerId, $branchIds);

        return response()->json($this->statements->laborerStatement(
            $organizationId,
            $branchIds,
            $laborer,
            $periodStart,
            $periodEnd,
        ));
    }

    public function loans(Request $request, int $laborerId)
    {
        $this->ensureEnabled($request);
        $data = $request->validate([
            'scope' => ['sometimes', 'in:branch,organization'],
            'branch_id' => ['nullable', 'integer', 'min:1', 'prohibited_if:scope,organization'],
        ]);
        $organizationId = (int) $this->access->organizationId($request->user(), $request);
        $scope = $data['scope'] ?? 'branch';
        $branchIds = $this->branchIdsForScope($request, $organizationId, $scope, $data['branch_id'] ?? null);
        $laborer = $this->laborerForScope($organizationId, $laborerId, $branchIds);
        $rows = ServiceLaborerLoan::query()
            ->where('organization_id', $organizationId)
            ->whereIn('branch_id', $branchIds)
            ->where('service_laborer_id', $laborer->id)
            ->orderByDesc('issued_on')
            ->orderByDesc('id')
            ->get()
            ->map(fn (ServiceLaborerLoan $loan): array => $this->presentLoan($loan));

        return response()->json([
            'laborer_id' => (int) $laborer->id,
            'loan_balance' => $this->loans->outstanding($organizationId, $branchIds, (int) $laborer->id),
            'data' => $rows,
        ]);
    }

    public function quoteLoan(Request $request)
    {
        $this->ensureEnabled($request);
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01', 'max:9999999999999.99'],
            'installment_amount' => ['required', 'numeric', 'min:0.01', 'max:9999999999999.99'],
            'interest_enabled' => ['sometimes', 'boolean'],
            'interest_rate' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'interest_period' => ['nullable', 'in:monthly,yearly'],
        ]);

        return response()->json([
            'data' => $this->loans->quote(
                round((float) $data['amount'], 2),
                round((float) $data['installment_amount'], 2),
                (bool) ($data['interest_enabled'] ?? false),
                isset($data['interest_rate']) ? (float) $data['interest_rate'] : null,
                $data['interest_period'] ?? null,
            ),
        ]);
    }

    public function storeLoan(Request $request, int $laborerId)
    {
        $this->ensureEnabled($request);
        $data = $request->validate([
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'issued_on' => ['required', 'date_format:Y-m-d'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:9999999999999.99'],
            'installment_amount' => ['nullable', 'numeric', 'min:0.01', 'max:9999999999999.99'],
            'interest_enabled' => ['sometimes', 'boolean'],
            'interest_rate' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'interest_period' => ['nullable', 'in:monthly,yearly'],
            'payment_method_id' => ['required', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:200'],
        ]);
        $organizationId = (int) $this->access->organizationId($request->user(), $request);
        $branchId = $this->resolveBranchId($request, $data['branch_id'] ?? null);
        $laborer = $this->laborerForBranch($organizationId, $laborerId, $branchId);
        abort_unless((bool) $laborer->is_active, 422, 'This casual is inactive.');

        $amount = round((float) $data['amount'], 2);
        $user = $request->user();
        $categoryId = (int) app(CasualPaymentExpenseCategoryService::class)->ensure($organizationId)->id;
        $expenseData = [
            'branch_id' => $branchId,
            'expense_group_id' => $categoryId,
            'description' => sprintf('Casual loan for %s', $laborer->full_name),
            'expense_amount' => $amount,
            'expense_date' => $data['issued_on'],
            'payment_method_id' => (int) $data['payment_method_id'],
            'billable_status' => 1,
        ];
        $approval = app(ExpenseApprovalService::class);
        $approval->validateCreateDataForUser($user, $expenseData);
        $requiresApproval = ! $approval->canApprove($user)
            && ! $approval->autoApprovalEnabledForClient($request, $user);

        $loan = DB::transaction(function () use (
            $request,
            $approval,
            $organizationId,
            $branchId,
            $laborer,
            $data,
            $amount,
            $expenseData,
            $requiresApproval,
            $user,
        ): ServiceLaborerLoan {
            $loan = $this->loans->issue(
                $organizationId,
                $branchId,
                (int) $laborer->id,
                $data['issued_on'],
                $amount,
                (int) $data['payment_method_id'],
                $this->note($data['note'] ?? null),
                (int) $user->id,
                isset($data['installment_amount']) ? round((float) $data['installment_amount'], 2) : null,
                (bool) ($data['interest_enabled'] ?? false),
                isset($data['interest_rate']) ? (float) $data['interest_rate'] : null,
                $data['interest_period'] ?? null,
            );

            if ($requiresApproval) {
                $actionRequest = $approval->requestCreate($user, $expenseData);
                if (Schema::hasColumn('service_laborer_loans', 'action_request_id')) {
                    $loan->action_request_id = (int) $actionRequest->id;
                    $loan->save();
                }

                return $loan->fresh();
            }

            $expense = Expense::create([
                ...$expenseData,
                'organization_id' => $organizationId,
                'recorded_by' => (int) $user->id,
            ]);
            app(ExpenseJournalService::class)->postIfEnabled(
                $expense,
                $user,
                $this->erp->gateForUser($user),
            );
            if (Schema::hasColumn('service_laborer_loans', 'expense_id')) {
                $loan->expense_id = (int) $expense->id;
                $loan->save();
            }

            return $loan->fresh();
        });

        return response()->json([
            'message' => $requiresApproval
                ? 'Casual loan submitted for expense approval.'
                : 'Casual loan recorded and posted as an expense.',
            'pending_approval' => $requiresApproval,
            'data' => $this->presentLoan($loan),
            'loan_balance' => $this->loans->outstanding($organizationId, [$branchId], (int) $laborer->id),
        ], $requiresApproval ? 202 : 201);
    }

    public function storeRepayment(Request $request, int $laborerId)
    {
        $this->ensureEnabled($request);
        $data = $request->validate([
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'loan_id' => ['nullable', 'integer', 'min:1'],
            'repaid_on' => ['required', 'date_format:Y-m-d'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:9999999999999.99'],
            'payment_method_id' => ['required', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:200'],
        ]);
        $organizationId = (int) $this->access->organizationId($request->user(), $request);
        $branchId = $this->resolveBranchId($request, $data['branch_id'] ?? null);
        $laborer = $this->laborerForBranch($organizationId, $laborerId, $branchId);
        $repayments = $this->loans->repay(
            $organizationId,
            [$branchId],
            (int) $laborer->id,
            $data['repaid_on'],
            round((float) $data['amount'], 2),
            (int) $data['payment_method_id'],
            $this->note($data['note'] ?? null),
            (int) $request->user()->id,
            isset($data['loan_id']) ? (int) $data['loan_id'] : null,
        );

        return response()->json([
            'message' => 'Loan repayment recorded.',
            'data' => $repayments,
            'loan_balance' => $this->loans->outstanding($organizationId, [$branchId], (int) $laborer->id),
        ], 201);
    }

    /**
     * @return array{0: Carbon, 1: Carbon, 2: list<int>, 3?: int}
     */
    private function statementScope(Request $request, bool $withOrganization = false): array
    {
        $data = $request->validate([
            'week_start' => ['required_without:period_start', 'nullable', 'date_format:Y-m-d'],
            'period_start' => ['nullable', 'required_with:period_end', 'date_format:Y-m-d'],
            'period_end' => ['nullable', 'required_with:period_start', 'date_format:Y-m-d', 'after_or_equal:period_start'],
            'scope' => ['sometimes', 'in:branch,organization'],
            'branch_id' => ['nullable', 'integer', 'min:1', 'prohibited_if:scope,organization'],
        ]);
        if (! empty($data['period_start']) && ! empty($data['period_end'])) {
            $periodStart = Carbon::parse($data['period_start'])->startOfDay();
            $periodEnd = Carbon::parse($data['period_end'])->startOfDay();
        } else {
            $periodStart = Carbon::parse((string) $data['week_start'])->startOfDay();
            if ($periodStart->dayOfWeekIso !== 1) {
                throw ValidationException::withMessages([
                    'week_start' => ['Choose a Monday as the start of the week.'],
                ]);
            }
            $periodEnd = $periodStart->copy()->addDays(6);
        }
        if ($periodStart->diffInDays($periodEnd) > 366) {
            throw ValidationException::withMessages([
                'period_end' => ['Choose a statement period of 366 days or fewer.'],
            ]);
        }

        $organizationId = (int) $this->access->organizationId($request->user(), $request);
        $branchIds = $this->branchIdsForScope(
            $request,
            $organizationId,
            $data['scope'] ?? 'branch',
            $data['branch_id'] ?? null,
        );

        return $withOrganization
            ? [$periodStart, $periodEnd, $branchIds, $organizationId]
            : [$periodStart, $periodEnd, $branchIds];
    }

    private function ensureEnabled(Request $request): void
    {
        $gate = $this->erp->gateForUser($request->user());
        abort_unless($gate->serviceSalesEnabled(), 403, 'Services and Labour is not enabled for this organization.');
        abort_unless($gate->casualEarningsEnabled(), 403, 'Casual earnings are not enabled for this organization.');
    }

    private function resolveBranchId(Request $request, mixed $requestedBranchId): int
    {
        $organizationId = (int) $this->access->organizationId($request->user(), $request);
        $userBranchId = $this->access->branchId($request->user());
        $branchId = $userBranchId ?? (int) ($requestedBranchId ?? 0);
        if ($branchId <= 0) {
            throw ValidationException::withMessages([
                'branch_id' => ['Select a branch to view or record casual loans.'],
            ]);
        }
        if ($userBranchId !== null && $requestedBranchId !== null && (int) $requestedBranchId !== $userBranchId) {
            abort(403, 'You cannot view or record casual loans for another branch.');
        }
        $branch = Branch::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->find($branchId);
        abort_if($branch === null, 404, 'Branch not found.');
        $this->access->assertBranchAccess($request->user(), $branchId);

        return $branchId;
    }

    /**
     * @return list<int>
     */
    private function branchIdsForScope(
        Request $request,
        int $organizationId,
        string $scope,
        mixed $requestedBranchId,
    ): array {
        if ($scope !== 'organization') {
            return [$this->resolveBranchId($request, $requestedBranchId)];
        }
        $user = $request->user();
        abort_unless(
            $user !== null && (bool) $user->is_admin && $this->access->isOrgWide($user),
            403,
            'Only an organization administrator can view casual statements across the organization.',
        );
        $branchIds = Branch::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        if ($branchIds === []) {
            throw ValidationException::withMessages([
                'scope' => ['There are no active branches in this organization.'],
            ]);
        }

        return $branchIds;
    }

    /**
     * @param  list<int>  $branchIds
     */
    private function laborerForScope(int $organizationId, int $laborerId, array $branchIds): ServiceLaborer
    {
        return ServiceLaborer::query()
            ->where('organization_id', $organizationId)
            ->whereKey($laborerId)
            ->where(function ($query) use ($organizationId, $branchIds): void {
                $query->where('is_org_wide', true)
                    ->orWhereHas('branches', function ($branchQuery) use ($organizationId, $branchIds): void {
                        $branchQuery->where('branches.organization_id', $organizationId)
                            ->whereIn('branches.id', $branchIds);
                    });
            })
            ->firstOrFail();
    }

    private function laborerForBranch(int $organizationId, int $laborerId, int $branchId): ServiceLaborer
    {
        return $this->laborerForScope($organizationId, $laborerId, [$branchId]);
    }

    private function note(mixed $note): ?string
    {
        $value = trim((string) $note);

        return $value === '' ? null : $value;
    }

    /**
     * @return array<string, mixed>
     */
    private function presentLoan(ServiceLaborerLoan $loan): array
    {
        return [
            'id' => (int) $loan->id,
            'branch_id' => (int) $loan->branch_id,
            'issued_on' => $loan->issued_on?->toDateString(),
            'amount' => (float) $loan->amount,
            'balance' => (float) $loan->balance,
            'installment_amount' => $loan->installment_amount !== null ? (float) $loan->installment_amount : null,
            'interest_enabled' => (bool) ($loan->interest_enabled ?? false),
            'interest_rate' => $loan->interest_rate !== null ? (float) $loan->interest_rate : null,
            'interest_period' => $loan->interest_period,
            'interest_amount' => (float) ($loan->interest_amount ?? 0),
            'expected_total' => (float) ($loan->expected_total ?? $loan->amount),
            'estimated_payments' => $loan->estimated_payments !== null ? (int) $loan->estimated_payments : null,
            'status' => (string) $loan->status,
            'payment_method_name' => $loan->payment_method_name,
            'note' => $loan->note,
            'expense_id' => $loan->expense_id !== null ? (int) $loan->expense_id : null,
            'pending_approval' => $loan->action_request_id !== null && $loan->expense_id === null,
        ];
    }
}
