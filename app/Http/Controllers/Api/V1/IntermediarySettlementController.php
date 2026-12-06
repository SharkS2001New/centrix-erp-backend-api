<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\UserAccessService;
use App\Services\Erp\OrderWorkflowService;
use App\Services\Inventory\SalesRepStockAllocationService;
use App\Services\Inventory\StockCostCalculation;
use App\Services\Sales\CentrixSalesScope;
use App\Support\EffectiveSaleDate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class IntermediarySettlementController extends Controller
{
    public function __construct(
        protected SalesRepStockAllocationService $allocations,
        protected UserAccessService $access,
    ) {}

    public function summary(Request $request)
    {
        $actor = $request->user();
        $this->allocations->assertEnabled($actor);
        $filters = $request->validate([
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'user_id' => ['nullable', 'integer', 'min:1'],
            'from_date' => ['nullable', 'date_format:Y-m-d'],
            'to_date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $from = $filters['from_date'] ?? now()->toDateString();
        $to = $filters['to_date'] ?? $from;
        if ($from > $to) {
            throw ValidationException::withMessages([
                'to_date' => ['The end date must be on or after the start date.'],
            ]);
        }

        $canManage = $this->allocations->canManageAllocations($actor);
        $branchId = $this->resolveBranchId($actor, $filters['branch_id'] ?? null, $request);
        $userId = isset($filters['user_id']) ? (int) $filters['user_id'] : null;
        if (! $canManage && $userId !== null && $userId !== (int) $actor->id) {
            abort(403, 'You can only view your own intermediary settlement.');
        }

        $organizationId = (int) $this->access->organizationId($actor, $request);
        $usersQuery = User::query()
            ->where('organization_id', $organizationId)
            ->where('is_admin', false)
            ->where('is_super_admin', false);

        if (! $canManage) {
            $usersQuery->whereKey((int) $actor->id);
        } elseif ($userId !== null) {
            $usersQuery->whereKey($userId);
        }
        if ($branchId !== null) {
            $usersQuery->where(function ($query) use ($branchId) {
                $query->where('branch_id', $branchId)->orWhereNull('branch_id');
            });
        }

        $users = $usersQuery
            ->select(['id', 'full_name', 'username', 'branch_id', 'is_active'])
            ->orderBy('full_name')
            ->orderBy('username')
            ->get();
        $userIds = $users->pluck('id')->map(static fn ($id) => (int) $id)->all();

        $periodSales = $this->aggregateSales($organizationId, $userIds, $branchId, $from, $to);
        $lifetimeSales = $this->aggregateSales($organizationId, $userIds, $branchId);
        $remittances = $this->aggregateRemittances($organizationId, $userIds, $branchId, $from, $to);

        $rows = $users->map(function (User $user) use ($periodSales, $lifetimeSales, $remittances) {
            $period = $periodSales->get((int) $user->id);
            $lifetime = $lifetimeSales->get((int) $user->id);
            $paid = $remittances->get((int) $user->id);
            $retail = (float) ($period->retail_sales_total ?? 0);
            $wholesale = (float) ($period->wholesale_total ?? 0);
            $cost = (float) ($period->cost_total ?? 0);
            $lifetimeWholesale = (float) ($lifetime->wholesale_total ?? 0);
            $lifetimePaid = (float) ($paid->lifetime_amount ?? 0);

            return [
                'user_id' => (int) $user->id,
                'full_name' => $user->full_name,
                'username' => $user->username,
                'branch_id' => $user->branch_id === null ? null : (int) $user->branch_id,
                'is_active' => (bool) $user->is_active,
                'sales_count' => (int) ($period->sales_count ?? 0),
                'retail_sales_total' => round($retail, 2),
                'intermediary_wholesale_total' => round($wholesale, 2),
                'intermediary_earnings' => round($retail - $wholesale, 2),
                'wholesaler_cost_total' => round($cost, 2),
                'wholesaler_gross_profit' => round($wholesale - $cost, 2),
                'period_remittances' => round((float) ($paid->period_amount ?? 0), 2),
                'lifetime_wholesale_total' => round($lifetimeWholesale, 2),
                'lifetime_remittances' => round($lifetimePaid, 2),
                'amount_due' => round($lifetimeWholesale - $lifetimePaid, 2),
                'estimated_sale_count' => (int) ($period->estimated_sale_count ?? 0),
            ];
        })->values();

        return response()->json([
            'data' => $rows,
            'period' => [
                'from_date' => $from,
                'to_date' => $to,
                'branch_id' => $branchId,
            ],
            'totals' => [
                'retail_sales_total' => round((float) $rows->sum('retail_sales_total'), 2),
                'intermediary_wholesale_total' => round((float) $rows->sum('intermediary_wholesale_total'), 2),
                'intermediary_earnings' => round((float) $rows->sum('intermediary_earnings'), 2),
                'wholesaler_cost_total' => round((float) $rows->sum('wholesaler_cost_total'), 2),
                'wholesaler_gross_profit' => round((float) $rows->sum('wholesaler_gross_profit'), 2),
                'period_remittances' => round((float) $rows->sum('period_remittances'), 2),
                'amount_due' => round((float) $rows->sum('amount_due'), 2),
            ],
        ]);
    }

    public function remittances(Request $request)
    {
        $actor = $request->user();
        $this->allocations->assertEnabled($actor);
        $filters = $request->validate([
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'user_id' => ['nullable', 'integer', 'min:1'],
            'from_date' => ['nullable', 'date_format:Y-m-d'],
            'to_date' => ['nullable', 'date_format:Y-m-d'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        $canManage = $this->allocations->canManageAllocations($actor);
        $branchId = $this->resolveBranchId($actor, $filters['branch_id'] ?? null, $request);
        $userId = isset($filters['user_id']) ? (int) $filters['user_id'] : null;
        if (! $canManage && $userId !== null && $userId !== (int) $actor->id) {
            abort(403, 'You can only view your own remittances.');
        }

        $query = DB::table('intermediary_remittances as r')
            ->join('users as intermediary', function ($join) {
                $join->on('intermediary.id', '=', 'r.intermediary_user_id')
                    ->on('intermediary.organization_id', '=', 'r.organization_id');
            })
            ->leftJoin('users as recorder', function ($join) {
                $join->on('recorder.id', '=', 'r.recorded_by')
                    ->on('recorder.organization_id', '=', 'r.organization_id');
            })
            ->where('r.organization_id', (int) $this->access->organizationId($actor, $request));
        if ($branchId !== null) {
            $query->where('r.branch_id', $branchId);
        }
        if ($canManage) {
            if ($userId !== null) {
                $query->where('r.intermediary_user_id', $userId);
            }
        } else {
            $query->where('r.intermediary_user_id', (int) $actor->id);
        }
        if (! empty($filters['from_date'])) {
            $query->whereDate('r.created_at', '>=', $filters['from_date']);
        }
        if (! empty($filters['to_date'])) {
            $query->whereDate('r.created_at', '<=', $filters['to_date']);
        }

        return response()->json($query
            ->select([
                'r.id',
                'r.branch_id',
                'r.intermediary_user_id as user_id',
                'intermediary.full_name as intermediary_name',
                'r.amount',
                'r.reference',
                'r.note',
                'r.recorded_by',
                'recorder.full_name as recorded_by_name',
                'r.created_at',
            ])
            ->orderByDesc('r.created_at')
            ->orderByDesc('r.id')
            ->paginate((int) ($filters['per_page'] ?? 50)));
    }

    public function recordRemittance(Request $request)
    {
        $actor = $request->user();
        $this->allocations->assertEnabled($actor);
        abort_unless($this->allocations->canManageAllocations($actor), 403);
        $data = $request->validate([
            'branch_id' => ['required', 'integer', 'min:1'],
            'user_id' => ['required', 'integer', 'min:1'],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:999999999999.99'],
            'reference' => ['nullable', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);
        $branchId = (int) $data['branch_id'];
        $this->resolveBranchId($actor, $branchId, $request);
        $organizationId = (int) $this->access->organizationId($actor, $request);
        $intermediaryId = (int) $data['user_id'];
        $amount = round((float) $data['amount'], 2);

        $remittance = DB::transaction(function () use (
            $actor,
            $amount,
            $branchId,
            $data,
            $intermediaryId,
            $organizationId,
        ) {
            $intermediary = User::query()
                ->where('organization_id', $organizationId)
                ->where('is_admin', false)
                ->where('is_super_admin', false)
                ->lockForUpdate()
                ->findOrFail($intermediaryId);

            if ($intermediary->branch_id !== null && (int) $intermediary->branch_id !== $branchId) {
                throw ValidationException::withMessages([
                    'user_id' => ['The intermediary is not assigned to the selected branch.'],
                ]);
            }

            $sales = $this->aggregateSales($organizationId, [$intermediaryId], $branchId);
            $paid = $this->aggregateRemittances($organizationId, [$intermediaryId], $branchId);
            $due = (float) ($sales->get($intermediaryId)->wholesale_total ?? 0)
                - (float) ($paid->get($intermediaryId)->lifetime_amount ?? 0);
            if ($amount > $due + 0.0001) {
                throw ValidationException::withMessages([
                    'amount' => ['The remittance cannot exceed the intermediary amount currently due.'],
                ]);
            }

            $id = DB::table('intermediary_remittances')->insertGetId([
                'organization_id' => $organizationId,
                'branch_id' => $branchId,
                'intermediary_user_id' => $intermediaryId,
                'amount' => $amount,
                'reference' => $data['reference'] ?? null,
                'note' => $data['note'] ?? null,
                'recorded_by' => (int) $actor->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return DB::table('intermediary_remittances')->where('id', $id)->first();
        });

        return response()->json(['data' => $remittance], 201);
    }

    private function resolveBranchId(User $actor, mixed $requestedBranchId, Request $request): ?int
    {
        $branchId = $requestedBranchId !== null ? (int) $requestedBranchId : null;
        if (! $this->allocations->isOrganizationAdmin($actor) && $actor->branch_id !== null) {
            $actorBranchId = (int) $actor->branch_id;
            if ($branchId !== null && $branchId !== $actorBranchId) {
                abort(403, 'You can only view settlement data for your assigned branch.');
            }
            $branchId = $actorBranchId;
        }
        if ($branchId !== null) {
            $this->access->assertBranchInOrganization($actor, $branchId, $request);
        }

        return $branchId;
    }

    /**
     * @param  list<int>  $userIds
     * @return \Illuminate\Support\Collection<int, object>
     */
    private function aggregateSales(
        int $organizationId,
        array $userIds,
        ?int $branchId,
        ?string $from = null,
        ?string $to = null,
    ) {
        if ($userIds === []) {
            return collect();
        }

        $wholesaleExpression = StockCostCalculation::costValueSqlExpression(
            'si.quantity',
            'COALESCE(p.intermediary_wholesale_price, p.unit_price, 0)',
            'uom',
        );
        $costExpression = StockCostCalculation::costValueSqlExpression(
            'si.quantity',
            'COALESCE(p.last_cost_price, 0)',
            'uom',
        );
        $liveTotals = DB::table('sale_items as si')
            ->join('sales as line_sale', 'line_sale.id', '=', 'si.sale_id')
            ->join('products as p', function ($join) {
                $join->on('p.product_code', '=', 'si.product_code')
                    ->on('p.organization_id', '=', 'line_sale.organization_id');
            })
            ->leftJoin('uoms as uom', 'uom.id', '=', 'p.unit_id')
            ->select('si.sale_id')
            ->selectRaw("COALESCE(SUM({$wholesaleExpression}), 0) as wholesale_total")
            ->selectRaw("COALESCE(SUM({$costExpression}), 0) as cost_total")
            ->groupBy('si.sale_id');

        $query = DB::table('sales as s')
            ->leftJoin('intermediary_sale_settlement_snapshots as snapshot', function ($join) {
                $join->on('snapshot.sale_id', '=', 's.id')
                    ->on('snapshot.organization_id', '=', 's.organization_id')
                    ->on('snapshot.intermediary_user_id', '=', 's.cashier_id');
            })
            ->leftJoinSub($liveTotals, 'live', 'live.sale_id', '=', 's.id')
            ->where('s.organization_id', $organizationId)
            ->whereIn('s.cashier_id', $userIds)
            ->whereIn('s.status', app(OrderWorkflowService::class)->metricSaleStatuses())
            ->where('s.archived', 0);
        if ($branchId !== null) {
            $query->where('s.branch_id', $branchId);
        }
        CentrixSalesScope::excludeLegacyMaterialized($query, 's');
        if ($from !== null || $to !== null) {
            EffectiveSaleDate::applyFromToDateFilter($query, $from, $to, 's');
        }

        return $query
            ->select('s.cashier_id as user_id')
            ->selectRaw('COUNT(s.id) as sales_count')
            ->selectRaw('COALESCE(SUM(COALESCE(snapshot.retail_sales_total, s.order_total)), 0) as retail_sales_total')
            ->selectRaw('COALESCE(SUM(COALESCE(snapshot.wholesale_total, live.wholesale_total, 0)), 0) as wholesale_total')
            ->selectRaw('COALESCE(SUM(COALESCE(snapshot.cost_total, live.cost_total, 0)), 0) as cost_total')
            ->selectRaw('SUM(CASE WHEN snapshot.sale_id IS NULL THEN 1 ELSE 0 END) as estimated_sale_count')
            ->groupBy('s.cashier_id')
            ->get()
            ->keyBy(static fn ($row) => (int) $row->user_id);
    }

    /**
     * @param  list<int>  $userIds
     * @return \Illuminate\Support\Collection<int, object>
     */
    private function aggregateRemittances(
        int $organizationId,
        array $userIds,
        ?int $branchId,
        ?string $from = null,
        ?string $to = null,
    ) {
        if ($userIds === []) {
            return collect();
        }

        $query = DB::table('intermediary_remittances')
            ->where('organization_id', $organizationId)
            ->whereIn('intermediary_user_id', $userIds);
        if ($branchId !== null) {
            $query->where('branch_id', $branchId);
        }

        $query->select('intermediary_user_id as user_id')
            ->selectRaw('COALESCE(SUM(amount), 0) as lifetime_amount');
        if ($from !== null || $to !== null) {
            $period = clone $query;
            if ($from !== null) {
                $period->whereDate('created_at', '>=', $from);
            }
            if ($to !== null) {
                $period->whereDate('created_at', '<=', $to);
            }
            $periodRows = $period
                ->select('intermediary_user_id as user_id')
                ->selectRaw('COALESCE(SUM(amount), 0) as period_amount')
                ->groupBy('intermediary_user_id')
                ->get()
                ->keyBy(static fn ($row) => (int) $row->user_id);
        } else {
            $periodRows = collect();
        }

        return $query
            ->groupBy('intermediary_user_id')
            ->get()
            ->map(function ($row) use ($periodRows) {
                $row->period_amount = (float) ($periodRows->get((int) $row->user_id)->period_amount ?? 0);

                return $row;
            })
            ->keyBy(static fn ($row) => (int) $row->user_id);
    }
}
