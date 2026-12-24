<?php

namespace App\Http\Controllers\Api\V1\Operations;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Expense;
use App\Models\ExpenseGroup;
use App\Models\PaymentMethod;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\ServiceLaborer;
use App\Models\ServiceLaborerEarning;
use App\Models\ServiceLaborerPayout;
use App\Models\ServiceLaborerWeeklyPayoutGroup;
use App\Services\Accounting\ExpenseApprovalService;
use App\Services\Accounting\ExpenseJournalService;
use App\Services\Accounting\ReferenceJournalReversalService;
use App\Services\Auth\UserAccessService;
use App\Services\Erp\ErpContext;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ServiceLaborerPaymentsController extends Controller
{
    public function __construct(
        private readonly ErpContext $erp,
        private readonly UserAccessService $access,
    ) {}

    public function index(Request $request)
    {
        $this->ensureEnabled($request);
        $data = $request->validate([
            'week_start' => ['required_without:period_start', 'nullable', 'date_format:Y-m-d'],
            'period_start' => ['nullable', 'required_with:period_end', 'date_format:Y-m-d'],
            'period_end' => ['nullable', 'required_with:period_start', 'date_format:Y-m-d', 'after_or_equal:period_start'],
            'scope' => ['sometimes', 'in:branch,organization'],
            'branch_id' => ['nullable', 'integer', 'min:1', 'prohibited_if:scope,organization'],
        ]);
        [$rangeStart, $weekEnd, $weekStart] = $this->periodBounds($data);
        $organizationId = (int) $this->access->organizationId($request->user(), $request);
        $scope = $data['scope'] ?? 'branch';
        $branchIds = $this->branchIdsForScope(
            $request,
            $organizationId,
            $scope,
            $data['branch_id'] ?? null,
        );
        $branchRows = Branch::query()
            ->where('organization_id', $organizationId)
            ->whereIn('id', $branchIds)
            ->orderBy('branch_name')
            ->get(['id', 'branch_name'])
            ->keyBy('id');
        $historicalLaborerIds = DB::table('service_laborer_earnings')
            ->where('organization_id', $organizationId)
            ->whereIn('branch_id', $branchIds)
            ->whereBetween('work_date', [$rangeStart->toDateString(), $weekEnd->toDateString()])
            ->when(
                \Illuminate\Support\Facades\Schema::hasColumn('service_laborer_earnings', 'reversed_at'),
                fn ($query) => $query->whereNull('reversed_at'),
            )
            ->distinct()
            ->pluck('service_laborer_id');
        $laborerQuery = $this->laborersForBranches($organizationId, $branchIds);
        if ($historicalLaborerIds->isNotEmpty()) {
            $laborerQuery->orWhere(function ($query) use ($organizationId, $historicalLaborerIds): void {
                $query->where('organization_id', $organizationId)
                    ->whereIn('id', $historicalLaborerIds);
            });
        }
        $laborers = $laborerQuery
            ->orderBy('full_name')
            ->orderBy('id')
            ->get();

        $earnedByLaborer = DB::table('service_laborer_earnings')
            ->where('organization_id', $organizationId)
            ->whereIn('branch_id', $branchIds)
            ->whereBetween('work_date', [$rangeStart->toDateString(), $weekEnd->toDateString()])
            ->when(
                \Illuminate\Support\Facades\Schema::hasColumn('service_laborer_earnings', 'reversed_at'),
                fn ($query) => $query->whereNull('reversed_at'),
            )
            ->select('service_laborer_id')
            ->selectRaw('SUM(amount) as total')
            ->groupBy('service_laborer_id')
            ->pluck('total', 'service_laborer_id');
        $balances = app(\App\Services\Sales\CasualPayoutBalanceService::class)
            ->laborerBalances($organizationId, $branchIds, $rangeStart, $weekEnd);
        $loanPlans = app(\App\Services\Sales\CasualLoanService::class)
            ->payoutPlansForLaborers($organizationId, $branchIds, $laborers->pluck('id')->map(fn ($id): int => (int) $id)->all());
        $paidByLaborer = collect($balances)->map(fn (array $row) => $row['paid']);
        $pendingByLaborer = collect($balances)->map(fn (array $row) => $row['pending']);
        $earnedByBranch = DB::table('service_laborer_earnings')
            ->where('organization_id', $organizationId)
            ->whereIn('branch_id', $branchIds)
            ->whereBetween('work_date', [$rangeStart->toDateString(), $weekEnd->toDateString()])
            ->when(
                \Illuminate\Support\Facades\Schema::hasColumn('service_laborer_earnings', 'reversed_at'),
                fn ($query) => $query->whereNull('reversed_at'),
            )
            ->select('branch_id')
            ->selectRaw('SUM(amount) as total')
            ->groupBy('branch_id')
            ->pluck('total', 'branch_id');
        $paidByBranch = [];
        $pendingByBranch = [];
        foreach ($branchIds as $branchId) {
            $branchBalances = app(\App\Services\Sales\CasualPayoutBalanceService::class)
                ->laborerBalances($organizationId, [(int) $branchId], $rangeStart, $weekEnd);
            $paidByBranch[$branchId] = round(array_sum(array_column($branchBalances, 'paid')), 2);
            $pendingByBranch[$branchId] = round(array_sum(array_column($branchBalances, 'pending')), 2);
        }
        $dailyEarnings = DB::table('service_laborer_earnings as earnings')
            ->join('service_laborers as laborers', function ($join) use ($organizationId): void {
                $join->on('laborers.id', '=', 'earnings.service_laborer_id')
                    ->where('laborers.organization_id', '=', $organizationId);
            })
            ->join('branches', function ($join) use ($organizationId): void {
                $join->on('branches.id', '=', 'earnings.branch_id')
                    ->where('branches.organization_id', '=', $organizationId);
            })
            ->where('earnings.organization_id', $organizationId)
            ->whereIn('earnings.branch_id', $branchIds)
            ->whereBetween('earnings.work_date', [$rangeStart->toDateString(), $weekEnd->toDateString()])
            ->when(
                \Illuminate\Support\Facades\Schema::hasColumn('service_laborer_earnings', 'reversed_at'),
                fn ($query) => $query->whereNull('earnings.reversed_at'),
            )
            ->select('earnings.work_date', 'earnings.branch_id', 'branches.branch_name', 'earnings.service_laborer_id')
            ->selectRaw('MAX(laborers.full_name) as full_name, SUM(earnings.amount) as total')
            ->groupBy('earnings.work_date', 'earnings.branch_id', 'branches.branch_name', 'earnings.service_laborer_id')
            ->orderBy('earnings.work_date')
            ->orderBy('branches.branch_name')
            ->orderBy('full_name')
            ->get()
            ->groupBy('work_date');

        $rows = $laborers->map(function (ServiceLaborer $laborer) use (
            $earnedByLaborer,
            $paidByLaborer,
            $pendingByLaborer,
            $balances,
            $loanPlans,
        ): array {
            $earned = (float) ($earnedByLaborer[$laborer->id] ?? 0);
            $paid = (float) ($paidByLaborer[$laborer->id] ?? 0);
            $pending = (float) ($pendingByLaborer[$laborer->id] ?? 0);
            $available = (float) ($balances[$laborer->id]['available'] ?? max(0, $earned - $paid - $pending));
            $loanPlan = $loanPlans[(int) $laborer->id] ?? [
                'loan_balance' => 0.0,
                'installment_amount' => 0.0,
                'expected_total' => 0.0,
            ];

            return [
                'laborer_id' => (int) $laborer->id,
                'full_name' => $laborer->full_name,
                'phone' => $laborer->phone,
                'id_number' => $laborer->id_number,
                'level_id' => $laborer->level_id !== null ? (int) $laborer->level_id : null,
                'is_active' => (bool) $laborer->is_active,
                'earned_total' => round($earned, 2),
                'paid_total' => round($paid, 2),
                'pending_total' => round($pending, 2),
                'outstanding_total' => round(max(0, $earned - $paid), 2),
                'available_to_pay' => round(max(0, $available), 2),
                'loan_balance' => $loanPlan['loan_balance'],
                'loan_installment' => $loanPlan['installment_amount'],
                'loan_expected_total' => $loanPlan['expected_total'],
            ];
        })->values();
        $dayCount = $rangeStart->diffInDays($weekEnd) + 1;
        $days = collect(range(0, $dayCount - 1))->map(function (int $offset) use ($rangeStart, $dailyEarnings): array {
            $date = $rangeStart->copy()->addDays($offset);
            $laborerRows = $dailyEarnings->get($date->toDateString(), collect())
                ->map(fn ($row): array => [
                    'branch_id' => (int) $row->branch_id,
                    'branch_name' => (string) $row->branch_name,
                    'laborer_id' => (int) $row->service_laborer_id,
                    'full_name' => (string) $row->full_name,
                    'earned_total' => round((float) $row->total, 2),
                ])
                ->values();

            return [
                'date' => $date->toDateString(),
                'day_name' => $date->format('l'),
                'earned_total' => round((float) $laborerRows->sum('earned_total'), 2),
                'laborer_count' => $laborerRows->pluck('laborer_id')->unique()->count(),
                'laborers' => $laborerRows,
            ];
        });
        $branchSummaries = $branchRows->map(function (Branch $branch) use (
            $earnedByBranch,
            $paidByBranch,
            $pendingByBranch,
        ): array {
            $earned = (float) ($earnedByBranch[$branch->id] ?? 0);
            $paid = (float) ($paidByBranch[$branch->id] ?? 0);
            $pending = (float) ($pendingByBranch[$branch->id] ?? 0);

            return [
                'branch_id' => (int) $branch->id,
                'branch_name' => $branch->branch_name,
                'earned_total' => round($earned, 2),
                'paid_total' => round($paid, 2),
                'pending_total' => round($pending, 2),
                'outstanding_total' => round(max(0, $earned - $paid), 2),
                'available_to_pay' => round(max(0, $earned - $paid - $pending), 2),
            ];
        })->values();

        return response()->json([
            'scope' => $scope,
            'week_start' => $weekStart->toDateString(),
            'week_end' => $weekStart->copy()->addDays(6)->toDateString(),
            'period_start' => $rangeStart->toDateString(),
            'period_end' => $weekEnd->toDateString(),
            'branch_id' => $scope === 'branch' ? $branchIds[0] : null,
            'undoable_payments' => $this->undoablePayments($organizationId, $branchIds),
            'branches' => $branchSummaries,
            'data' => $rows,
            'days' => $days,
            'summary' => [
                'earned_total' => round((float) $rows->sum('earned_total'), 2),
                'paid_total' => round((float) $rows->sum('paid_total'), 2),
                'pending_total' => round((float) $rows->sum('pending_total'), 2),
                'outstanding_total' => round((float) $rows->sum('outstanding_total'), 2),
                'available_to_pay' => round((float) $rows->sum('available_to_pay'), 2),
            ],
        ]);
    }

    public function show(Request $request, int $laborerId)
    {
        $this->ensureEnabled($request);
        $data = $request->validate([
            'week_start' => ['required_without:period_start', 'nullable', 'date_format:Y-m-d'],
            'period_start' => ['nullable', 'required_with:period_end', 'date_format:Y-m-d'],
            'period_end' => ['nullable', 'required_with:period_start', 'date_format:Y-m-d', 'after_or_equal:period_start'],
            'scope' => ['sometimes', 'in:branch,organization'],
            'branch_id' => ['nullable', 'integer', 'min:1', 'prohibited_if:scope,organization'],
        ]);
        [$rangeStart, $weekEnd, $weekStart] = $this->periodBounds($data);
        $organizationId = (int) $this->access->organizationId($request->user(), $request);
        $scope = $data['scope'] ?? 'branch';
        $branchIds = $this->branchIdsForScope(
            $request,
            $organizationId,
            $scope,
            $data['branch_id'] ?? null,
        );
        $laborer = $scope === 'organization'
            ? ServiceLaborer::query()
                ->where('organization_id', $organizationId)
                ->whereKey($laborerId)
                ->firstOrFail()
            : $this->laborerForWeeklyHistory(
                $organizationId,
                $laborerId,
                $branchIds[0],
                $rangeStart,
                $weekEnd,
            );

        $earnings = DB::table('service_laborer_earnings as earnings')
            ->join('branches', function ($join) use ($organizationId): void {
                $join->on('branches.id', '=', 'earnings.branch_id')
                    ->where('branches.organization_id', '=', $organizationId);
            })
            ->where('earnings.organization_id', $organizationId)
            ->whereIn('earnings.branch_id', $branchIds)
            ->where('earnings.service_laborer_id', $laborer->id)
            ->whereBetween('earnings.work_date', [$rangeStart->toDateString(), $weekEnd->toDateString()])
            ->when(
                \Illuminate\Support\Facades\Schema::hasColumn('service_laborer_earnings', 'reversed_at'),
                fn ($query) => $query->whereNull('earnings.reversed_at'),
            )
            ->orderBy('earnings.work_date')
            ->orderBy('branches.branch_name')
            ->orderBy('earnings.id')
            ->get([
                'earnings.id',
                'earnings.branch_id',
                'branches.branch_name',
                'earnings.work_date',
                'earnings.amount',
                'earnings.description',
            ])
            ->map(fn ($earning): array => [
                'id' => (int) $earning->id,
                'branch_id' => (int) $earning->branch_id,
                'branch_name' => (string) $earning->branch_name,
                'work_date' => Carbon::parse($earning->work_date)->toDateString(),
                'amount' => (float) $earning->amount,
                'description' => $earning->description,
            ]);

        $payouts = DB::table('service_laborer_payouts as payouts')
            ->leftJoin('branches', function ($join) use ($organizationId): void {
                $join->on('branches.id', '=', 'payouts.branch_id')
                    ->where('branches.organization_id', '=', $organizationId);
            })
            ->leftJoin('service_laborer_weekly_payout_groups as weekly_groups', function ($join) use ($organizationId): void {
                $join->on('weekly_groups.id', '=', 'payouts.weekly_payout_group_id')
                    ->where('weekly_groups.organization_id', '=', $organizationId);
            })
            ->leftJoin('expense_groups as groups', function ($join) use ($organizationId): void {
                $join->on('groups.id', '=', 'payouts.expense_group_id')
                    ->where('groups.organization_id', '=', $organizationId);
            })
            ->leftJoin('payment_methods as methods', function ($join) use ($organizationId): void {
                $join->on('methods.id', '=', 'payouts.payment_method_id')
                    ->where('methods.organization_id', '=', $organizationId);
            })
            ->where('payouts.organization_id', $organizationId)
            ->whereIn('payouts.branch_id', $branchIds)
            ->where('payouts.service_laborer_id', $laborer->id)
            ->where(function ($query) use ($rangeStart, $weekEnd, $weekStart): void {
                $query->where(function ($period) use ($rangeStart, $weekEnd): void {
                    $period->whereNotNull('payouts.period_start')
                        ->whereDate('payouts.period_start', '<=', $weekEnd->toDateString())
                        ->whereDate('payouts.period_end', '>=', $rangeStart->toDateString());
                })->orWhere(function ($legacy) use ($weekStart): void {
                    $legacy->whereNull('payouts.period_start')
                        ->whereDate('payouts.week_start', $weekStart->toDateString());
                });
            })
            ->orderBy('payouts.paid_on')
            ->orderBy('branches.branch_name')
            ->orderBy('payouts.id')
            ->get(array_values(array_filter([
                'payouts.id',
                'payouts.branch_id',
                'branches.branch_name',
                'payouts.paid_on',
                'payouts.amount',
                \Illuminate\Support\Facades\Schema::hasColumn('service_laborer_payouts', 'loan_deduction')
                    ? 'payouts.loan_deduction'
                    : null,
                'payouts.status',
                DB::raw('COALESCE(payouts.expense_id, weekly_groups.expense_id) as expense_id'),
                'payouts.payment_method_id',
                'payouts.payment_method_name',
                'groups.group_name as expense_group_name',
                'methods.method_name as current_payment_method_name',
            ])))
            ->map(fn ($payout): array => [
                'id' => (int) $payout->id,
                'branch_id' => (int) $payout->branch_id,
                'branch_name' => (string) $payout->branch_name,
                'paid_on' => Carbon::parse($payout->paid_on)->toDateString(),
                'amount' => (float) $payout->amount,
                'loan_deduction' => (float) ($payout->loan_deduction ?? 0),
                'net_amount' => round((float) $payout->amount - (float) ($payout->loan_deduction ?? 0), 2),
                'status' => (string) $payout->status,
                'expense_id' => $payout->expense_id === null ? null : (int) $payout->expense_id,
                'expense_group_name' => $payout->expense_group_name,
                'payment_method_id' => (int) $payout->payment_method_id,
                'payment_method_name' => $payout->payment_method_name ?: $payout->current_payment_method_name,
            ]);

        $earned = (float) $earnings->sum('amount');
        $balance = app(\App\Services\Sales\CasualPayoutBalanceService::class)
            ->laborerBalances($organizationId, $branchIds, $rangeStart, $weekEnd)[$laborer->id]
            ?? ['paid' => 0.0, 'pending' => 0.0, 'available' => 0.0];
        $paid = (float) $balance['paid'];
        $pending = (float) $balance['pending'];
        $loanPlan = app(\App\Services\Sales\CasualLoanService::class)
            ->payoutPlansForLaborers($organizationId, $branchIds, [(int) $laborer->id])[(int) $laborer->id]
            ?? ['loan_balance' => 0.0, 'installment_amount' => 0.0, 'expected_total' => 0.0];

        return response()->json([
            'scope' => $scope,
            'week_start' => $weekStart->toDateString(),
            'week_end' => $weekStart->copy()->addDays(6)->toDateString(),
            'period_start' => $rangeStart->toDateString(),
            'period_end' => $weekEnd->toDateString(),
            'branch_id' => $scope === 'branch' ? $branchIds[0] : null,
            'laborer' => [
                'id' => (int) $laborer->id,
                'full_name' => $laborer->full_name,
                'phone' => $laborer->phone,
                'id_number' => $laborer->id_number,
                'level_id' => $laborer->level_id !== null ? (int) $laborer->level_id : null,
                'is_active' => (bool) $laborer->is_active,
            ],
            'earnings' => $earnings,
            'payouts' => $payouts,
            'summary' => [
                'earned_total' => round($earned, 2),
                'paid_total' => round($paid, 2),
                'pending_total' => round($pending, 2),
                'outstanding_total' => round(max(0, $earned - $paid), 2),
                'available_to_pay' => round(max(0, (float) $balance['available']), 2),
                'loan_balance' => $loanPlan['loan_balance'],
                'loan_installment' => $loanPlan['installment_amount'],
                'loan_expected_total' => $loanPlan['expected_total'],
            ],
        ]);
    }

    public function storeEarning(Request $request, int $laborerId)
    {
        $this->ensureEnabled($request);
        $data = $request->validate([
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'work_date' => ['required', 'date_format:Y-m-d'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:9999999999999.99'],
            'description' => ['nullable', 'string', 'max:200'],
            'sale_item_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $organizationId = (int) $this->access->organizationId($request->user(), $request);
        $branchId = $this->resolveBranchId($request, $data['branch_id'] ?? null);
        $laborer = $this->laborerForBranch($organizationId, $laborerId, $branchId);
        abort_if(! $laborer->is_active, 422, 'Inactive labourers cannot receive new earnings.');

        $linked = $this->serviceSaleLink(
            $organizationId,
            $branchId,
            $data['work_date'],
            $data['sale_item_id'] ?? null,
            (int) $laborer->id,
        );
        $description = isset($data['description']) ? (trim($data['description']) ?: null) : null;
        if ($description === null && $linked !== null) {
            $description = $linked['description'];
        }

        $payload = [
            'organization_id' => $organizationId,
            'branch_id' => $branchId,
            'service_laborer_id' => $laborer->id,
            'work_date' => $data['work_date'],
            'amount' => round((float) $data['amount'], 2),
            'description' => $description,
            'recorded_by' => (int) $request->user()->id,
        ];
        if ($linked !== null) {
            $payload['sale_id'] = $linked['sale_id'];
            $payload['sale_item_id'] = $linked['sale_item_id'];
            if (\Illuminate\Support\Facades\Schema::hasColumn('service_laborer_earnings', 'customer_name')) {
                $payload['customer_name'] = $linked['customer_name'];
            }
        }

        $earning = ServiceLaborerEarning::create($payload);

        return response()->json(['data' => $earning], 201);
    }

    public function storeServiceEarnings(Request $request)
    {
        $this->ensureEnabled($request);
        $data = $request->validate([
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'work_date' => ['required', 'date_format:Y-m-d'],
            'sale_item_id' => ['required', 'integer', 'min:1'],
            'laborers' => ['required', 'array', 'min:1', 'max:20'],
            'laborers.*.service_laborer_id' => ['required', 'integer', 'min:1', 'distinct'],
            'laborers.*.amount' => ['required', 'numeric', 'min:0.01', 'max:9999999999999.99'],
            'description' => ['nullable', 'string', 'max:200'],
        ]);
        $organizationId = (int) $this->access->organizationId($request->user(), $request);
        $branchId = $this->resolveBranchId($request, $data['branch_id'] ?? null);
        $saved = [];
        foreach ($data['laborers'] as $row) {
            $laborer = $this->laborerForBranch($organizationId, (int) $row['service_laborer_id'], $branchId);
            abort_if(! $laborer->is_active, 422, 'Inactive labourers cannot receive new earnings.');
            $linked = $this->serviceSaleLink(
                $organizationId,
                $branchId,
                $data['work_date'],
                (int) $data['sale_item_id'],
                (int) $laborer->id,
            );
            $description = isset($data['description']) ? (trim($data['description']) ?: null) : null;
            $payload = [
                'organization_id' => $organizationId,
                'branch_id' => $branchId,
                'service_laborer_id' => $laborer->id,
                'work_date' => $data['work_date'],
                'amount' => round((float) $row['amount'], 2),
                'description' => $description ?? ($linked['description'] ?? null),
                'recorded_by' => (int) $request->user()->id,
                'sale_id' => $linked['sale_id'],
                'sale_item_id' => $linked['sale_item_id'],
            ];
            if (\Illuminate\Support\Facades\Schema::hasColumn('service_laborer_earnings', 'customer_name')) {
                $payload['customer_name'] = $linked['customer_name'];
            }
            $saved[] = ServiceLaborerEarning::create($payload);
        }

        return response()->json(['data' => $saved], 201);
    }

    /**
     * @return array{sale_id: int, sale_item_id: int, customer_name: string, description: string}|null
     */
    private function serviceSaleLink(
        int $organizationId,
        int $branchId,
        string $workDate,
        mixed $saleItemId,
        int $laborerId,
    ): ?array {
        if ($saleItemId === null || (int) $saleItemId <= 0) {
            return null;
        }

        $item = SaleItem::query()->whereKey((int) $saleItemId)->first();
        $sale = $item ? Sale::query()->with('customer')->whereKey($item->sale_id)->first() : null;
        if (! $item || ! $sale
            || (int) $sale->organization_id !== $organizationId
            || (int) $sale->branch_id !== $branchId
            || $sale->cancelled_at !== null
            || optional($sale->created_at)->toDateString() !== $workDate) {
            throw ValidationException::withMessages([
                'sale_item_id' => ['Choose a service sold on this date at this branch.'],
            ]);
        }

        $already = ServiceLaborerEarning::query()
            ->where('organization_id', $organizationId)
            ->where('service_laborer_id', $laborerId)
            ->where('sale_item_id', $item->id)
            ->whereNull('reversed_at')
            ->exists();
        if ($already) {
            throw ValidationException::withMessages([
                'sale_item_id' => ['This casual is already recorded for that service.'],
            ]);
        }

        $customerName = $sale->customerDisplayName();
        $serviceName = trim((string) ($item->product_name ?: 'Service'));

        return [
            'sale_id' => (int) $sale->id,
            'sale_item_id' => (int) $item->id,
            'customer_name' => $customerName,
            'description' => mb_substr($serviceName.' for '.$customerName, 0, 200),
        ];
    }

    public function storePayout(Request $request, int $laborerId)
    {
        $this->ensureEnabled($request);
        $data = $request->validate([
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'week_start' => ['required_without:period_start', 'nullable', 'date_format:Y-m-d'],
            'period_start' => ['nullable', 'required_with:period_end', 'date_format:Y-m-d'],
            'period_end' => ['nullable', 'required_with:period_start', 'date_format:Y-m-d', 'after_or_equal:period_start'],
            'paid_on' => ['required', 'date_format:Y-m-d'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:9999999999999.99'],
            'expense_group_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'payment_method_id' => ['required', 'integer', 'min:1'],
            'confirm_paid' => ['sometimes', 'boolean'],
            'waive_loan_deduction' => ['sometimes', 'boolean'],
            'loan_deduction_amount' => ['nullable', 'numeric', 'min:0', 'max:9999999999999.99'],
        ]);
        [$periodStart, $periodEnd, $weekStart] = $this->periodBounds($data);
        $organizationId = (int) $this->access->organizationId($request->user(), $request);
        $branchId = $this->resolveBranchId($request, $data['branch_id'] ?? null);
        $user = $request->user();
        $confirmPaid = (bool) ($data['confirm_paid'] ?? false);
        $laborer = $this->laborerForBranch($organizationId, $laborerId, $branchId);
        $amount = round((float) $data['amount'], 2);
        $loanDeduction = app(\App\Services\Sales\CasualLoanService::class)->deductionForPayout(
            $organizationId,
            $branchId,
            (int) $laborer->id,
            $amount,
            (bool) ($data['waive_loan_deduction'] ?? false),
            array_key_exists('loan_deduction_amount', $data) && $data['loan_deduction_amount'] !== null
                ? round((float) $data['loan_deduction_amount'], 2)
                : null,
        );
        $netAmount = round($amount - $loanDeduction, 2);
        $data['expense_group_id'] = (int) app(\App\Services\Accounting\CasualPaymentExpenseCategoryService::class)
            ->ensure($organizationId)
            ->id;
        $expenseData = [
            'branch_id' => $branchId,
            'expense_group_id' => (int) $data['expense_group_id'],
            'description' => sprintf(
                'Casual payment for %s (%s to %s)',
                $laborer->full_name,
                $periodStart->toDateString(),
                $periodEnd->toDateString(),
            ),
            'expense_amount' => $netAmount,
            'expense_date' => $data['paid_on'],
            'payment_method_id' => (int) $data['payment_method_id'],
            'billable_status' => 1,
        ];
        $approval = app(ExpenseApprovalService::class);
        if ($netAmount >= 0.01) {
            $approval->validateCreateDataForUser($user, $expenseData);
        }
        $paymentMethodName = PaymentMethod::query()
            ->where('organization_id', $organizationId)
            ->forBranch($branchId)
            ->whereKey((int) $data['payment_method_id'])
            ->value('method_name');
        abort_unless(
            ExpenseGroup::query()
                ->where('organization_id', $organizationId)
                ->whereKey((int) $data['expense_group_id'])
                ->exists(),
            422,
            'Select an active expense category for this organization.',
        );
        $requiresApproval = ! $confirmPaid
            && $netAmount >= 0.01
            && ! $approval->canApprove($user)
            && ! (bool) $user->is_admin
            && ! (bool) $user->is_super_admin
            && ! $approval->autoApprovalEnabledForClient($request, $user);

        $payout = DB::transaction(function () use (
            $request,
            $approval,
            $data,
            $expenseData,
            $laborer,
            $organizationId,
            $branchId,
            $weekStart,
            $periodStart,
            $periodEnd,
            $amount,
            $loanDeduction,
            $netAmount,
            $paymentMethodName,
            $requiresApproval,
            $confirmPaid,
            $user,
        ): ServiceLaborerPayout {
            ServiceLaborer::query()
                ->where('organization_id', $organizationId)
                ->whereKey($laborer->id)
                ->lockForUpdate()
                ->firstOrFail();

            $available = app(\App\Services\Sales\CasualPayoutBalanceService::class)->availableForLaborer(
                $organizationId,
                $branchId,
                (int) $laborer->id,
                $periodStart,
                $periodEnd,
            );
            if ($amount > $available + 0.0001) {
                throw ValidationException::withMessages([
                    'amount' => ['The payout cannot exceed the unpaid earnings for this casual and selected dates.'],
                ]);
            }

            $loanDeduction = app(\App\Services\Sales\CasualLoanService::class)->deductionForPayout(
                $organizationId,
                $branchId,
                (int) $laborer->id,
                $amount,
                (bool) ($data['waive_loan_deduction'] ?? false),
                array_key_exists('loan_deduction_amount', $data) && $data['loan_deduction_amount'] !== null
                    ? round((float) $data['loan_deduction_amount'], 2)
                    : null,
            );
            $netAmount = round($amount - $loanDeduction, 2);
            $expenseData['expense_amount'] = $netAmount;
            $requiresApproval = ! $confirmPaid
                && $netAmount >= 0.01
                && ! $approval->canApprove($user)
                && ! (bool) $user->is_admin
                && ! (bool) $user->is_super_admin
                && ! $approval->autoApprovalEnabledForClient($request, $user);

            $actionRequestId = null;
            $expenseId = null;
            $status = 'paid';
            if ($netAmount >= 0.01 && $requiresApproval) {
                $actionRequest = $approval->requestCreate($user, $expenseData);
                $actionRequestId = (int) $actionRequest->id;
                $status = 'pending';
            } elseif ($netAmount >= 0.01) {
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
                $expenseId = (int) $expense->id;
            }

            $payoutPayload = [
                'organization_id' => $organizationId,
                'branch_id' => $branchId,
                'service_laborer_id' => $laborer->id,
                'week_start' => $weekStart->toDateString(),
                'period_start' => $periodStart->toDateString(),
                'period_end' => $periodEnd->toDateString(),
                'paid_on' => $data['paid_on'],
                'amount' => $amount,
                'expense_group_id' => (int) $data['expense_group_id'],
                'payment_method_id' => (int) $data['payment_method_id'],
                'payment_method_name' => $paymentMethodName,
                'expense_id' => $expenseId,
                'action_request_id' => $actionRequestId,
                'status' => $status,
                'recorded_by' => (int) $user->id,
            ];
            if (\Illuminate\Support\Facades\Schema::hasColumn('service_laborer_payouts', 'loan_deduction')) {
                $payoutPayload['loan_deduction'] = $loanDeduction;
            }
            $payout = ServiceLaborerPayout::create($payoutPayload);
            app(\App\Services\Sales\CasualLoanService::class)->applyPayoutDeduction(
                $organizationId,
                $branchId,
                (int) $laborer->id,
                $data['paid_on'],
                $loanDeduction,
                (int) $data['payment_method_id'],
                (int) $user->id,
                (int) $payout->id,
            );

            return $payout;
        });

        $statusCode = $payout->status === 'pending' ? 202 : 201;

        return response()->json([
            'message' => $payout->status === 'pending'
                ? 'Casual payout submitted for expense approval.'
                : 'Casual payout recorded and posted as an expense.',
            'pending_approval' => $payout->status === 'pending',
            'data' => $payout,
        ], $statusCode);
    }

    public function storeWeeklyPayout(Request $request)
    {
        $this->ensureEnabled($request);
        $data = $request->validate([
            'scope' => ['sometimes', 'in:branch,organization'],
            'branch_id' => ['nullable', 'integer', 'min:1', 'prohibited_if:scope,organization'],
            'week_start' => ['required_without:period_start', 'nullable', 'date_format:Y-m-d'],
            'period_start' => ['nullable', 'required_with:period_end', 'date_format:Y-m-d'],
            'period_end' => ['nullable', 'required_with:period_start', 'date_format:Y-m-d', 'after_or_equal:period_start'],
            'week_number' => ['sometimes', 'integer', 'between:1,6'],
            'paid_on' => ['required', 'date_format:Y-m-d'],
            'expense_group_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'payment_method_mode' => ['sometimes', 'in:shared,per_branch'],
            'confirm_paid' => ['sometimes', 'boolean'],
            'payment_method_id' => ['nullable', 'integer', 'min:1'],
            'branch_payment_methods' => ['nullable', 'array', 'min:1'],
            'branch_payment_methods.*.branch_id' => ['required', 'integer', 'min:1', 'distinct'],
            'branch_payment_methods.*.payment_method_id' => ['required', 'integer', 'min:1'],
            'laborer_loan_deductions' => ['nullable', 'array'],
            'laborer_loan_deductions.*.laborer_id' => ['required', 'integer', 'min:1'],
            'laborer_loan_deductions.*.branch_id' => ['nullable', 'integer', 'min:1'],
            'laborer_loan_deductions.*.waive_loan_deduction' => ['sometimes', 'boolean'],
            'laborer_loan_deductions.*.loan_deduction_amount' => ['nullable', 'numeric', 'min:0', 'max:9999999999999.99'],
        ]);
        [$periodStart, $periodEnd, $weekStart] = $this->periodBounds($data);
        $weekDescription = isset($data['period_start'])
            ? sprintf('Casual Payment - %s to %s', $periodStart->toDateString(), $periodEnd->toDateString())
            : (isset($data['week_number'])
                ? sprintf('Casual Payment - Week %d', (int) $data['week_number'])
                : sprintf('Casual Payment - Week starting %s', $weekStart->toDateString()));
        $organizationId = (int) $this->access->organizationId($request->user(), $request);
        $scope = $data['scope'] ?? 'branch';
        $paymentMethodMode = $scope === 'organization'
            ? ($data['payment_method_mode'] ?? 'per_branch')
            : 'branch';
        $user = $request->user();
        $confirmPaid = (bool) ($data['confirm_paid'] ?? false);
        $expenseGroupId = (int) app(\App\Services\Accounting\CasualPaymentExpenseCategoryService::class)
            ->ensure($organizationId)
            ->id;
        if ($scope === 'organization') {
            $this->ensureOrganizationAdmin($request);
            $branchRows = Branch::query()
                ->where('organization_id', $organizationId)
                ->where('is_active', true)
                ->orderBy('id')
                ->get(['id', 'branch_name']);
            $branchIds = $branchRows->pluck('id')->map(fn ($id): int => (int) $id)->all();
            if ($branchIds === []) {
                throw ValidationException::withMessages([
                    'scope' => ['There are no active branches in this organization.'],
                ]);
            }
            if ($paymentMethodMode === 'shared') {
                if (! empty($data['branch_payment_methods'])) {
                    $paymentMethodIdsByBranch = collect($data['branch_payment_methods'])
                        ->mapWithKeys(fn (array $row): array => [
                            (int) $row['branch_id'] => (int) $row['payment_method_id'],
                        ])
                        ->all();
                } elseif (! empty($data['payment_method_id'])) {
                    $paymentMethodIdsByBranch = array_fill_keys(
                        $branchIds,
                        (int) $data['payment_method_id'],
                    );
                } else {
                    throw ValidationException::withMessages([
                        'payment_method_mode' => ['Select one payment method for all branches.'],
                    ]);
                }
            } else {
                if (empty($data['branch_payment_methods'])) {
                    throw ValidationException::withMessages([
                        'branch_payment_methods' => ['Select a payment method for each branch with unpaid wages.'],
                    ]);
                }
                $paymentMethodIdsByBranch = collect($data['branch_payment_methods'])
                    ->mapWithKeys(fn (array $row): array => [
                        (int) $row['branch_id'] => (int) $row['payment_method_id'],
                    ])
                    ->all();
            }
            $mappedBranchIds = array_keys($paymentMethodIdsByBranch);
            $validMappedBranchCount = Branch::query()
                ->where('organization_id', $organizationId)
                ->where('is_active', true)
                ->whereIn('id', $mappedBranchIds)
                ->count();
            if ($validMappedBranchCount !== count($mappedBranchIds)) {
                throw ValidationException::withMessages([
                    'branch_payment_methods' => ['Choose active branches from this organization.'],
                ]);
            }
            $branchNames = $branchRows->mapWithKeys(fn (Branch $branch): array => [
                (int) $branch->id => (string) $branch->branch_name,
            ])->all();
        } else {
            if (empty($data['payment_method_id'])) {
                throw ValidationException::withMessages([
                    'payment_method_id' => ['Select a payment method.'],
                ]);
            }
            $branchId = $this->resolveBranchId($request, $data['branch_id'] ?? null);
            $branch = Branch::query()->whereKey($branchId)->firstOrFail();
            $branchIds = [$branchId];
            $branchNames = [$branchId => (string) $branch->branch_name];
            $paymentMethodIdsByBranch = [$branchId => (int) $data['payment_method_id']];
        }

        $approval = app(ExpenseApprovalService::class);
        $paymentMethodNamesByBranch = [];
        $sharedMethodName = null;
        foreach ($paymentMethodIdsByBranch as $branchId => $paymentMethodId) {
            $paymentMethod = PaymentMethod::query()
                ->where('organization_id', $organizationId)
                ->forBranch((int) $branchId)
                ->whereKey((int) $paymentMethodId)
                ->first();
            if (! $paymentMethod) {
                throw ValidationException::withMessages([
                    ($paymentMethodMode === 'shared' ? 'payment_method_mode' : 'branch_payment_methods') => [
                        sprintf('Select a payment method available at %s.', $branchNames[$branchId] ?? 'the selected branch'),
                    ],
                ]);
            }
            if ($paymentMethodMode === 'shared') {
                $currentName = mb_strtolower(trim((string) $paymentMethod->method_name));
                if ($sharedMethodName !== null && $sharedMethodName !== $currentName) {
                    throw ValidationException::withMessages([
                        'payment_method_mode' => ['Choose the same payment method for every branch.'],
                    ]);
                }
                $sharedMethodName = $currentName;
            }
            $paymentMethodNamesByBranch[(int) $branchId] = (string) $paymentMethod->method_name;
            $approval->validateCreateDataForUser($user, [
                'branch_id' => (int) $branchId,
                'expense_group_id' => $expenseGroupId,
                'description' => $weekDescription,
                'expense_amount' => 0.01,
                'expense_date' => $data['paid_on'],
                'payment_method_id' => (int) $paymentMethodId,
                'billable_status' => 1,
            ]);
        }
        abort_unless(
            ExpenseGroup::query()
                ->where('organization_id', $organizationId)
                ->whereKey($expenseGroupId)
                ->exists(),
            422,
            'Select an active expense category for this organization.',
        );
        $requiresApproval = ! $confirmPaid
            && ! $approval->canApprove($user)
            && ! (bool) $user->is_admin
            && ! (bool) $user->is_super_admin
            && ! $approval->autoApprovalEnabledForClient($request, $user);

        $payouts = DB::transaction(function () use (
            $approval,
            $data,
            $expenseGroupId,
            $organizationId,
            $branchIds,
            $branchNames,
            $paymentMethodIdsByBranch,
            $paymentMethodNamesByBranch,
            $weekStart,
            $periodStart,
            $periodEnd,
            $weekDescription,
            $requiresApproval,
            $user,
        ) {
            $weekEnd = $periodEnd;
            $earnedRows = DB::table('service_laborer_earnings')
                ->where('organization_id', $organizationId)
                ->whereIn('branch_id', $branchIds)
                ->whereBetween('work_date', [$periodStart->toDateString(), $weekEnd->toDateString()])
                ->when(
                    \Illuminate\Support\Facades\Schema::hasColumn('service_laborer_earnings', 'reversed_at'),
                    fn ($query) => $query->whereNull('reversed_at'),
                )
                ->select('branch_id', 'service_laborer_id')
                ->selectRaw('SUM(amount) as total')
                ->groupBy('branch_id', 'service_laborer_id')
                ->get();
            if ($earnedRows->isEmpty()) {
                throw ValidationException::withMessages([
                    'week_start' => ['There are no unpaid casual wages for this week.'],
                ]);
            }

            $laborerIds = $earnedRows->pluck('service_laborer_id')->unique()->values();
            $laborers = ServiceLaborer::query()
                ->where('organization_id', $organizationId)
                ->whereIn('id', $laborerIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            DB::table('service_laborer_payouts')
                ->where('organization_id', $organizationId)
                ->whereIn('branch_id', $branchIds)
                ->whereIn('service_laborer_id', $laborerIds)
                ->whereIn('status', ['pending', 'paid'])
                ->lockForUpdate()
                ->get(['id']);
            $balancesByBranch = [];
            foreach ($branchIds as $balanceBranchId) {
                $balancesByBranch[(int) $balanceBranchId] = app(\App\Services\Sales\CasualPayoutBalanceService::class)
                    ->laborerBalances($organizationId, [(int) $balanceBranchId], $periodStart, $periodEnd);
            }

            $unpaidRows = collect();
            foreach ($earnedRows as $earnedRow) {
                $branchId = (int) $earnedRow->branch_id;
                $laborerId = (int) $earnedRow->service_laborer_id;
                $laborer = $laborers->get((int) $laborerId);
                if (! $laborer) {
                    throw ValidationException::withMessages([
                        'week_start' => ['A labourer with earnings in this week could not be found.'],
                    ]);
                }

                $amount = round(max(
                    0,
                    (float) ($balancesByBranch[$branchId][$laborerId]['available'] ?? 0),
                ), 2);
                if ($amount <= 0) {
                    continue;
                }
                $paymentMethodId = $paymentMethodIdsByBranch[$branchId] ?? null;
                if ($paymentMethodId === null) {
                    throw ValidationException::withMessages([
                        'branch_payment_methods' => [
                            sprintf('Choose a payment method for %s.', $branchNames[$branchId] ?? 'each branch with unpaid wages'),
                        ],
                    ]);
                }

                $loanInstruction = $this->loanDeductionInstruction(
                    $data['laborer_loan_deductions'] ?? [],
                    $laborerId,
                    $branchId,
                );
                $loanDeduction = app(\App\Services\Sales\CasualLoanService::class)->deductionForPayout(
                    $organizationId,
                    $branchId,
                    $laborerId,
                    $amount,
                    $loanInstruction['waive'],
                    $loanInstruction['amount'],
                );

                $unpaidRows->push([
                    'branch_id' => $branchId,
                    'laborer' => $laborer,
                    'amount' => $amount,
                    'loan_deduction' => $loanDeduction,
                    'payment_method_id' => $paymentMethodId,
                ]);
            }

            if ($unpaidRows->isEmpty()) {
                throw ValidationException::withMessages([
                    'week_start' => ['There are no unpaid casual wages for this week.'],
                ]);
            }

            $createdPayouts = collect();
            foreach ($unpaidRows->groupBy('branch_id') as $branchId => $branchRows) {
                $branchId = (int) $branchId;
                $paymentMethodId = (int) $branchRows->first()['payment_method_id'];
                $loanDeductionTotal = round((float) $branchRows->sum('loan_deduction'), 2);
                $netAmount = round((float) $branchRows->sum('amount') - $loanDeductionTotal, 2);
                $expenseData = [
                    'branch_id' => $branchId,
                    'expense_group_id' => $expenseGroupId,
                    'description' => $weekDescription,
                    'expense_amount' => $netAmount,
                    'expense_date' => $data['paid_on'],
                    'payment_method_id' => $paymentMethodId,
                    'billable_status' => 1,
                ];
                $actionRequestId = null;
                $expenseId = null;
                $status = 'paid';
                if ($netAmount >= 0.01 && $requiresApproval) {
                    $actionRequest = $approval->requestCreate($user, $expenseData);
                    $actionRequestId = (int) $actionRequest->id;
                    $status = 'pending';
                } elseif ($netAmount >= 0.01) {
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
                    $expenseId = (int) $expense->id;
                }

                $weeklyGroupPayload = [
                    'organization_id' => $organizationId,
                    'branch_id' => $branchId,
                    'week_start' => $weekStart->toDateString(),
                    'period_start' => $periodStart->toDateString(),
                    'period_end' => $periodEnd->toDateString(),
                    'paid_on' => $data['paid_on'],
                    'amount' => $netAmount,
                    'expense_group_id' => $expenseGroupId,
                    'payment_method_id' => $paymentMethodId,
                    'payment_method_name' => $paymentMethodNamesByBranch[$branchId],
                    'expense_id' => $expenseId,
                    'action_request_id' => $actionRequestId,
                    'status' => $status,
                    'recorded_by' => (int) $user->id,
                ];
                if (\Illuminate\Support\Facades\Schema::hasColumn('service_laborer_weekly_payout_groups', 'loan_deduction')) {
                    $weeklyGroupPayload['loan_deduction'] = $loanDeductionTotal;
                }
                $weeklyPayoutGroup = ServiceLaborerWeeklyPayoutGroup::create($weeklyGroupPayload);

                foreach ($branchRows as $row) {
                    $payoutPayload = [
                        'organization_id' => $organizationId,
                        'branch_id' => $branchId,
                        'service_laborer_id' => $row['laborer']->id,
                        'week_start' => $weekStart->toDateString(),
                        'period_start' => $periodStart->toDateString(),
                        'period_end' => $periodEnd->toDateString(),
                        'paid_on' => $data['paid_on'],
                        'amount' => $row['amount'],
                        'expense_group_id' => $expenseGroupId,
                        'payment_method_id' => $paymentMethodId,
                        'payment_method_name' => $paymentMethodNamesByBranch[$branchId],
                        'weekly_payout_group_id' => $weeklyPayoutGroup->id,
                        'status' => $status,
                        'recorded_by' => (int) $user->id,
                    ];
                    if (\Illuminate\Support\Facades\Schema::hasColumn('service_laborer_payouts', 'loan_deduction')) {
                        $payoutPayload['loan_deduction'] = $row['loan_deduction'];
                    }
                    $payout = ServiceLaborerPayout::create($payoutPayload);
                    app(\App\Services\Sales\CasualLoanService::class)->applyPayoutDeduction(
                        $organizationId,
                        $branchId,
                        (int) $row['laborer']->id,
                        $data['paid_on'],
                        (float) $row['loan_deduction'],
                        $paymentMethodId,
                        (int) $user->id,
                        (int) $payout->id,
                    );
                    $payout->setAttribute('expense_id', $expenseId);
                    $payout->setAttribute('action_request_id', $actionRequestId);
                    $createdPayouts->push($payout);
                }
            }

            return $createdPayouts;
        });

        $pending = $payouts->contains(fn (ServiceLaborerPayout $payout): bool => $payout->status === 'pending');

        return response()->json([
            'message' => $scope === 'organization'
                ? ($pending
                    ? 'Organization-wide weekly payouts submitted for expense approval.'
                    : 'Organization-wide weekly payouts recorded and posted as expenses.')
                : ($pending
                    ? 'Weekly payouts submitted for expense approval.'
                    : 'Weekly payouts recorded and posted as expenses.'),
            'pending_approval' => $pending,
            'payment_method_mode' => $paymentMethodMode,
            'summary' => [
                'payout_count' => $payouts->count(),
                'branch_count' => $payouts->pluck('branch_id')->unique()->count(),
                'payout_total' => round((float) $payouts->sum('amount'), 2),
                'loan_deduction_total' => round((float) $payouts->sum(fn (ServiceLaborerPayout $payout): float => (float) ($payout->loan_deduction ?? 0)), 2),
                'net_total' => round((float) $payouts->sum(fn (ServiceLaborerPayout $payout): float => (float) $payout->amount - (float) ($payout->loan_deduction ?? 0)), 2),
                'pending_total' => round((float) $payouts->where('status', 'pending')->sum('amount'), 2),
                'paid_total' => round((float) $payouts->where('status', 'paid')->sum('amount'), 2),
            ],
            'data' => $payouts->values(),
        ], $pending ? 202 : 201);
    }

    public function undoPayout(Request $request, int $payoutId)
    {
        $this->ensureEnabled($request);
        $user = $request->user();
        $organizationId = (int) $this->access->organizationId($user, $request);

        $payout = DB::transaction(function () use ($request, $user, $organizationId, $payoutId): ServiceLaborerPayout {
            $payout = ServiceLaborerPayout::query()
                ->where('organization_id', $organizationId)
                ->whereKey($payoutId)
                ->lockForUpdate()
                ->firstOrFail();
            $this->resolveBranchId($request, (int) $payout->branch_id);
            if ($payout->weekly_payout_group_id !== null) {
                throw ValidationException::withMessages([
                    'payout' => ['Undo this payment from its weekly payout group.'],
                ]);
            }
            $this->assertPayoutCanBeUndone($payout, $user);

            $this->reversePayoutExpense(
                $user,
                $organizationId,
                (int) $payout->branch_id,
                $payout->expense_id === null ? null : (int) $payout->expense_id,
            );
            app(\App\Services\Sales\CasualLoanService::class)
                ->reversePayoutDeduction((int) $payout->id);
            $payout->forceFill([
                'status' => 'reversed',
                'reversed_at' => now(),
                'reversed_by' => (int) $user->id,
            ])->save();

            return $payout->fresh();
        });

        return response()->json([
            'message' => 'Payout undone. The casual wages are available to pay again.',
            'data' => $payout,
        ]);
    }

    public function undoWeeklyPayoutGroup(Request $request, int $groupId)
    {
        $this->ensureEnabled($request);
        $user = $request->user();
        $organizationId = (int) $this->access->organizationId($user, $request);

        $result = DB::transaction(function () use ($request, $user, $organizationId, $groupId): array {
            $group = ServiceLaborerWeeklyPayoutGroup::query()
                ->where('organization_id', $organizationId)
                ->whereKey($groupId)
                ->lockForUpdate()
                ->firstOrFail();
            $this->resolveBranchId($request, (int) $group->branch_id);
            $this->assertPayoutCanBeUndone($group, $user);

            $payouts = ServiceLaborerPayout::query()
                ->where('organization_id', $organizationId)
                ->where('branch_id', $group->branch_id)
                ->where('weekly_payout_group_id', $group->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            if ($payouts->isEmpty() || $payouts->contains(fn (ServiceLaborerPayout $payout): bool => $payout->status !== 'paid')) {
                throw ValidationException::withMessages([
                    'payout' => ['Only a fully paid weekly payout can be undone.'],
                ]);
            }

            ServiceLaborer::query()
                ->where('organization_id', $organizationId)
                ->whereIn('id', $payouts->pluck('service_laborer_id')->unique())
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id']);
            $this->reversePayoutExpense(
                $user,
                $organizationId,
                (int) $group->branch_id,
                $group->expense_id === null ? null : (int) $group->expense_id,
            );

            $loanService = app(\App\Services\Sales\CasualLoanService::class);
            foreach ($payouts as $payout) {
                $loanService->reversePayoutDeduction((int) $payout->id);
                $payout->forceFill([
                    'status' => 'reversed',
                    'reversed_at' => now(),
                    'reversed_by' => (int) $user->id,
                ])->save();
            }
            $group->forceFill([
                'status' => 'reversed',
                'reversed_at' => now(),
                'reversed_by' => (int) $user->id,
            ])->save();

            return [
                'group' => $group->fresh(),
                'payouts' => $payouts->map(fn (ServiceLaborerPayout $payout): ServiceLaborerPayout => $payout->fresh())->values(),
            ];
        });

        return response()->json([
            'message' => 'Weekly payout undone. The casual wages are available to pay again.',
            'data' => $result,
        ]);
    }

    private function assertPayoutCanBeUndone(
        ServiceLaborerPayout|ServiceLaborerWeeklyPayoutGroup $payout,
        \App\Models\User $user,
    ): void {
        if ($payout->status !== 'paid') {
            throw ValidationException::withMessages([
                'payout' => ['Only a paid payout can be undone.'],
            ]);
        }

        $createdAt = $payout->created_at;
        if ($createdAt === null || now()->greaterThan(Carbon::parse($createdAt)->addHours(2))) {
            throw ValidationException::withMessages([
                'payout' => ['A payout can only be undone within 2 hours of being paid.'],
            ]);
        }

        $isPrivileged = (bool) $user->is_admin
            || (bool) $user->is_super_admin
            || app(ExpenseApprovalService::class)->canApprove($user);
        if ((int) $payout->recorded_by !== (int) $user->id && ! $isPrivileged) {
            abort(403, 'Only the user who recorded this payout or an administrator can undo it.');
        }
    }

    private function reversePayoutExpense(
        \App\Models\User $user,
        int $organizationId,
        int $branchId,
        ?int $expenseId,
    ): void {
        if ($expenseId === null) {
            return;
        }

        $expense = Expense::withTrashed()
            ->where('organization_id', $organizationId)
            ->where('branch_id', $branchId)
            ->whereKey($expenseId)
            ->lockForUpdate()
            ->firstOrFail();
        if ($expense->trashed()) {
            throw ValidationException::withMessages([
                'expense' => ['The payout expense has already been deleted.'],
            ]);
        }

        app(ReferenceJournalReversalService::class)->reverseIfEnabled(
            'expense',
            (int) $expense->id,
            $user,
            $this->erp->gateForUser($user),
        );
        $expense->deleted_by = (int) $user->id;
        $expense->save();
        $expense->delete();
    }

    /**
     * @param  list<int>  $branchIds
     * @return list<array<string, mixed>>
     */
    private function undoablePayments(int $organizationId, array $branchIds): array
    {
        $now = now();
        $cutoff = $now->copy()->subHours(2);
        $weeklyGroups = DB::table('service_laborer_weekly_payout_groups as groups')
            ->join('branches', function ($join) use ($organizationId): void {
                $join->on('branches.id', '=', 'groups.branch_id')
                    ->where('branches.organization_id', '=', $organizationId);
            })
            ->where('groups.organization_id', $organizationId)
            ->whereIn('groups.branch_id', $branchIds)
            ->where('groups.status', 'paid')
            ->whereBetween('groups.created_at', [$cutoff, $now])
            ->orderByDesc('groups.created_at')
            ->limit(50)
            ->get([
                'groups.id',
                'groups.branch_id',
                'branches.branch_name',
                'groups.amount',
                'groups.created_at',
            ])
            ->map(fn ($row): array => $this->undoablePaymentRow(
                'weekly',
                $row,
                (float) $row->amount,
            ));

        $loanDeductionColumn = \Illuminate\Support\Facades\Schema::hasColumn(
            'service_laborer_payouts',
            'loan_deduction',
        ) ? 'payouts.loan_deduction' : DB::raw('0 as loan_deduction');
        $individualPayouts = DB::table('service_laborer_payouts as payouts')
            ->join('branches', function ($join) use ($organizationId): void {
                $join->on('branches.id', '=', 'payouts.branch_id')
                    ->where('branches.organization_id', '=', $organizationId);
            })
            ->join('service_laborers as laborers', function ($join) use ($organizationId): void {
                $join->on('laborers.id', '=', 'payouts.service_laborer_id')
                    ->where('laborers.organization_id', '=', $organizationId);
            })
            ->where('payouts.organization_id', $organizationId)
            ->whereIn('payouts.branch_id', $branchIds)
            ->whereNull('payouts.weekly_payout_group_id')
            ->where('payouts.status', 'paid')
            ->whereBetween('payouts.created_at', [$cutoff, $now])
            ->orderByDesc('payouts.created_at')
            ->limit(50)
            ->get([
                'payouts.id',
                'payouts.branch_id',
                'branches.branch_name',
                'laborers.full_name',
                'payouts.amount',
                $loanDeductionColumn,
                'payouts.created_at',
            ])
            ->map(fn ($row): array => $this->undoablePaymentRow(
                'individual',
                $row,
                max(0, (float) $row->amount - (float) $row->loan_deduction),
                ['laborer_name' => (string) $row->full_name],
            ));

        return $weeklyGroups
            ->concat($individualPayouts)
            ->sortByDesc('created_at')
            ->take(50)
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function undoablePaymentRow(string $kind, object $row, float $amount, array $extra = []): array
    {
        $createdAt = Carbon::parse($row->created_at);

        return [
            'kind' => $kind,
            'id' => (int) $row->id,
            'branch_id' => (int) $row->branch_id,
            'branch_name' => (string) $row->branch_name,
            'amount' => round($amount, 2),
            'created_at' => $createdAt->toIso8601String(),
            'undo_expires_at' => $createdAt->copy()->addHours(2)->toIso8601String(),
            ...$extra,
        ];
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
                'branch_id' => ['Select a branch to view or record labourer payments.'],
            ]);
        }
        if ($userBranchId !== null && $requestedBranchId !== null && (int) $requestedBranchId !== $userBranchId) {
            abort(403, 'You cannot view or record labourer payments for another branch.');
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

        $this->ensureOrganizationAdmin($request);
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

    private function ensureOrganizationAdmin(Request $request): void
    {
        $user = $request->user();
        abort_unless(
            $user !== null && (bool) $user->is_admin && $this->access->isOrgWide($user),
            403,
            'Only an organization administrator can settle wages across the organization.',
        );
    }

    private function laborersForBranch(int $organizationId, int $branchId)
    {
        return ServiceLaborer::query()
            ->where('organization_id', $organizationId)
            ->where(function ($scope) use ($organizationId, $branchId): void {
                $scope->where('is_org_wide', true)
                    ->orWhereHas('branches', function ($query) use ($organizationId, $branchId): void {
                        $query->where('branches.organization_id', $organizationId)
                            ->where('branches.id', $branchId)
                            ->where('service_laborer_branches.organization_id', $organizationId);
                    });
            });
    }

    /**
     * @param  list<int>  $branchIds
     */
    private function laborersForBranches(int $organizationId, array $branchIds)
    {
        return ServiceLaborer::query()
            ->where('organization_id', $organizationId)
            ->where(function ($scope) use ($organizationId, $branchIds): void {
                $scope->where('is_org_wide', true)
                    ->orWhereHas('branches', function ($query) use ($organizationId, $branchIds): void {
                        $query->where('branches.organization_id', $organizationId)
                            ->whereIn('branches.id', $branchIds)
                            ->where('service_laborer_branches.organization_id', $organizationId);
                    });
            });
    }

    private function laborerForBranch(int $organizationId, int $laborerId, int $branchId): ServiceLaborer
    {
        return $this->laborersForBranch($organizationId, $branchId)
            ->whereKey($laborerId)
            ->firstOrFail();
    }

    private function laborerForWeeklyHistory(
        int $organizationId,
        int $laborerId,
        int $branchId,
        Carbon $weekStart,
        Carbon $weekEnd,
    ): ServiceLaborer {
        $laborer = $this->laborersForBranch($organizationId, $branchId)
            ->whereKey($laborerId)
            ->first();
        if ($laborer) {
            return $laborer;
        }

        return ServiceLaborer::query()
            ->where('organization_id', $organizationId)
            ->whereKey($laborerId)
            ->whereExists(function ($query) use ($organizationId, $branchId, $weekStart, $weekEnd): void {
                $query->selectRaw('1')
                    ->from('service_laborer_earnings')
                    ->whereColumn('service_laborer_earnings.service_laborer_id', 'service_laborers.id')
                    ->where('service_laborer_earnings.organization_id', $organizationId)
                    ->where('service_laborer_earnings.branch_id', $branchId)
                    ->whereBetween('service_laborer_earnings.work_date', [
                        $weekStart->toDateString(),
                        $weekEnd->toDateString(),
                    ]);
            })
            ->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: Carbon, 1: Carbon, 2: Carbon}
     */
    private function periodBounds(array $data): array
    {
        $periodStart = isset($data['period_start']) ? (string) $data['period_start'] : null;
        $periodEnd = isset($data['period_end']) ? (string) $data['period_end'] : null;
        if ($periodStart !== null && $periodEnd !== null) {
            $start = Carbon::parse($periodStart)->startOfDay();
            $end = Carbon::parse($periodEnd)->startOfDay();
            if ($start->diffInDays($end) > 62) {
                throw ValidationException::withMessages([
                    'period_end' => ['Choose a payout period of 62 days or fewer.'],
                ]);
            }

            return [$start, $end, $start->copy()->startOfWeek(Carbon::MONDAY)];
        }

        $weekStart = $this->weekStart((string) ($data['week_start'] ?? ''));

        return [$weekStart, $weekStart->copy()->addDays(6), $weekStart];
    }

    /**
     * @param  list<array<string, mixed>>  $instructions
     * @return array{waive: bool, amount: float|null}
     */
    private function loanDeductionInstruction(array $instructions, int $laborerId, int $branchId): array
    {
        foreach ($instructions as $instruction) {
            if ((int) ($instruction['laborer_id'] ?? 0) !== $laborerId) {
                continue;
            }
            if (isset($instruction['branch_id']) && (int) $instruction['branch_id'] !== $branchId) {
                continue;
            }

            return [
                'waive' => (bool) ($instruction['waive_loan_deduction'] ?? false),
                'amount' => array_key_exists('loan_deduction_amount', $instruction) && $instruction['loan_deduction_amount'] !== null
                    ? round((float) $instruction['loan_deduction_amount'], 2)
                    : null,
            ];
        }

        return ['waive' => false, 'amount' => null];
    }

    private function weekStart(string $value): Carbon
    {
        $weekStart = Carbon::parse($value)->startOfDay();
        if ($weekStart->dayOfWeekIso !== 1) {
            throw ValidationException::withMessages([
                'week_start' => ['Choose a Monday as the start of the week.'],
            ]);
        }

        return $weekStart;
    }

    private function payoutTotals(
        int $organizationId,
        array $branchIds,
        Carbon $weekStart,
        string $status,
    ) {
        return DB::table('service_laborer_payouts')
            ->where('organization_id', $organizationId)
            ->whereIn('branch_id', $branchIds)
            ->whereDate('week_start', $weekStart->toDateString())
            ->where('status', $status)
            ->select('service_laborer_id')
            ->selectRaw('SUM(amount) as total')
            ->groupBy('service_laborer_id')
            ->pluck('total', 'service_laborer_id');
    }

    /**
     * @param  list<int>  $branchIds
     * @return \Illuminate\Support\Collection<int, mixed>
     */
    private function branchPayoutTotals(
        int $organizationId,
        array $branchIds,
        Carbon $weekStart,
        string $status,
    ) {
        return DB::table('service_laborer_payouts')
            ->where('organization_id', $organizationId)
            ->whereIn('branch_id', $branchIds)
            ->whereDate('week_start', $weekStart->toDateString())
            ->where('status', $status)
            ->select('branch_id')
            ->selectRaw('SUM(amount) as total')
            ->groupBy('branch_id')
            ->pluck('total', 'branch_id');
    }
}
