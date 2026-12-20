<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Expense;
use App\Models\ExpenseGroup;
use App\Models\ServiceLaborerPayout;
use App\Models\ServiceLaborerWeeklyPayoutGroup;
use App\Services\Accounting\ExpenseApprovalService;
use App\Services\Accounting\ExpenseJournalService;
use App\Services\Accounting\ReferenceJournalReversalService;
use App\Services\Erp\ErpContext;
use App\Support\OrganizationIdResolver;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ExpenseController extends BaseResourceController
{
    public const DEFAULT_RANGE_DAYS = 30;

    public function __construct(protected ErpContext $erp) {}

    protected function modelClass(): string
    {
        return Expense::class;
    }

    protected function sortableColumns(): array
    {
        return [
            'expense_date',
            'expense_amount',
            'description',
            'invoice_no',
            'created_at',
        ];
    }

    public function index(Request $request)
    {
        $query = $this->baseQuery($request)->with([
            'expenseGroup:id,group_name,organization_id',
        ]);

        $status = (string) $request->input('status', 'active');
        if ($status === 'deleted') {
            $query->onlyTrashed();
        } elseif ($status === 'all') {
            $query->withTrashed();
        }

        foreach ((array) $request->input('filter', []) as $col => $val) {
            if ($val === null || $val === '') {
                continue;
            }
            if (in_array($col, $this->filterableColumns(), true)) {
                $query->where($col, $val);
            }
        }

        $q = trim((string) $request->input('q', ''));
        $hasFrom = $request->filled('from_date');
        $hasTo = $request->filled('to_date');
        if (! $hasFrom && ! $hasTo && $q === '') {
            $to = now()->toDateString();
            $from = Carbon::parse($to)->subDays(self::DEFAULT_RANGE_DAYS - 1)->toDateString();
            $query->whereDate('expense_date', '>=', $from)
                ->whereDate('expense_date', '<=', $to);
        } else {
            if ($hasFrom) {
                $query->whereDate('expense_date', '>=', $request->input('from_date'));
            }
            if ($hasTo) {
                $query->whereDate('expense_date', '<=', $request->input('to_date'));
            }
        }

        if ($q !== '') {
            $query->where(function ($inner) use ($q) {
                $inner->where('description', 'like', "%{$q}%")
                    ->orWhere('invoice_no', 'like', "%{$q}%");
            });
        }

        $perPage = min((int) $request->input('per_page', 25), 200);
        $this->applyListOrdering($request, $query, 'expense_date', 'desc');

        return response()->json($query->paginate($perPage));
    }

    /** GET /expenses/summary */
    public function summary(Request $request)
    {
        $query = $this->baseQuery($request)->whereNull('deleted_at');
        $now = now();

        return response()->json([
            'today' => (float) (clone $query)->whereDate('expense_date', $now->toDateString())->sum('expense_amount'),
            'month' => (float) (clone $query)
                ->whereYear('expense_date', $now->year)
                ->whereMonth('expense_date', $now->month)
                ->sum('expense_amount'),
            'year' => (float) (clone $query)
                ->whereYear('expense_date', $now->year)
                ->sum('expense_amount'),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'branch_id' => 'required|integer',
            'expense_group_id' => 'required|integer',
            'float_session_id' => 'nullable|integer',
            'dispatch_trip_id' => 'nullable|integer|exists:dispatch_trips,id',
            'description' => 'nullable|string|max:200',
            'expense_amount' => 'required|numeric|min:0.01',
            'expense_date' => 'required|date',
            'balance_due' => 'nullable|string|max:45',
            'invoice_no' => 'nullable|string|max:45',
            'billable_status' => 'nullable|integer',
            'payment_method_id' => 'required|integer',
        ]);

        $user = $request->user();
        abort_unless($user, 401);

        // Same org/branch checks as the approval path — never allow posting to another tenant's branch.
        app(ExpenseApprovalService::class)->validateCreateDataForUser($user, $data);
        $organizationId = (int) OrganizationIdResolver::requireForBranch(
            (int) $data['branch_id'],
        );
        $expenseGroupIsActive = ExpenseGroup::query()
            ->where('organization_id', $organizationId)
            ->whereKey((int) $data['expense_group_id'])
            ->exists();
        if (! $expenseGroupIsActive) {
            throw ValidationException::withMessages([
                'expense_group_id' => 'Select an active expense category for this organization.',
            ]);
        }

        $approval = app(ExpenseApprovalService::class);
        if (
            ! $approval->canApprove($user)
            && ! $approval->autoApprovalEnabledForClient($request, $user)
        ) {
            $actionRequest = $approval->requestCreate($user, $data);

            return response()->json([
                'message' => 'Expense submitted for admin approval.',
                'pending_approval' => true,
                'action_request_id' => (int) $actionRequest->id,
            ], 202);
        }

        $data['recorded_by'] = $user->id;
        $data['organization_id'] = $organizationId;
        $expense = Expense::create($data);

        $gate = $this->erp->gateForUser($user);
        app(ExpenseJournalService::class)->postIfEnabled($expense, $user, $gate);

        return response()->json($expense, 201);
    }

    public function destroy(Request $request, string $id)
    {
        $expense = $this->findScopedModel($request, $id);
        $user = $request->user();
        abort_unless($user, 401);
        if (ServiceLaborerPayout::query()->where('expense_id', $expense->id)->exists()
            || ServiceLaborerWeeklyPayoutGroup::query()->where('expense_id', $expense->id)->exists()
        ) {
            throw ValidationException::withMessages([
                'expense' => ['This expense is linked to a labourer payout and cannot be deleted here.'],
            ]);
        }
        if ($expense->service_sale_id !== null) {
            throw ValidationException::withMessages([
                'expense' => ['This expense is linked to a service sale. Cancel the sale to reverse it.'],
            ]);
        }

        if (! app(ExpenseApprovalService::class)->canApprove($user)) {
            $actionRequest = app(ExpenseApprovalService::class)->requestDelete($user, $expense);

            return response()->json([
                'message' => 'Expense deletion submitted for admin approval.',
                'pending_approval' => true,
                'action_request_id' => (int) $actionRequest->id,
            ], 202);
        }

        $gate = $this->erp->gateForUser($user);

        app(ReferenceJournalReversalService::class)->reverseIfEnabled(
            'expense',
            (int) $expense->id,
            $user,
            $gate,
        );

        if ($user && $this->auditable()) {
            $this->auditLogger()->logModel(
                $user,
                'delete',
                $expense,
                $expense->getAttributes(),
                null,
                $request,
            );
        }

        if ((int) ($expense->mobile_route_expense_id ?? 0) > 0) {
            app(\App\Services\Sales\MobileRouteExpenseLedgerSync::class)
                ->rejectMobileRouteAfterLedgerDelete($expense, $user);
        }

        $expense->deleted_by = (int) $user->id;
        $expense->save();
        $expense->delete();

        return response()->json(null, 204);
    }

    public function update(Request $request, string $id)
    {
        $expense = $this->findScopedModel($request, $id);
        if (ServiceLaborerPayout::query()->where('expense_id', $expense->id)->exists()
            || ServiceLaborerWeeklyPayoutGroup::query()->where('expense_id', $expense->id)->exists()
        ) {
            throw ValidationException::withMessages([
                'expense' => ['This expense is linked to a labourer payout and cannot be edited here.'],
            ]);
        }

        return parent::update($request, $id);
    }
}
