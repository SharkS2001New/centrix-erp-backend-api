<?php

namespace App\Services\Inventory;

use App\Services\Catalog\ProductCatalogFilterService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StockChainReportService
{
    private const SALE_TYPES = ['POS_SALE', 'MOBILE_SALE', 'BACKEND_SALE'];

    public function __construct(
        private StockValuationService $valuation,
    ) {}

    /**
     * @param  int|null  $branchId  Branch already resolved AND authorized by the
     *                              controller (null = all-branches view). The raw
     *                              request branch_id must NOT be trusted here: this
     *                              method scopes tenants via the products join
     *                              (p.organization_id = $organizationId) and the
     *                              branchIds list (derived from the org's branches
     *                              when null, else the single authorized branch), so
     *                              an unauthorized globally-unique branch id would
     *                              otherwise read another tenant's movement history.
     * @return array<string, mixed>
     */
    public function paginate(Request $request, int $organizationId, ?int $branchId): array
    {
        $perPage = min(max((int) $request->input('per_page', 25), 1), 200);
        $page = max((int) $request->input('page', 1), 1);

        $branchIds = $branchId
            ? [$branchId]
            : DB::table('branches')
                ->where('organization_id', $organizationId)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

        if ($branchIds === []) {
            return $this->emptyPage($perPage, $page);
        }

        $fromDate = $request->filled('from_date')
            ? (string) $request->input('from_date')
            : now()->subDays(90)->toDateString();
        $toDate = $request->filled('to_date')
            ? (string) $request->input('to_date')
            : now()->toDateString();

        // Fast path: when both bounds are strict Y-m-d dates inside the MySQL
        // TIMESTAMP range, filter with a sargable half-open range
        // [from 00:00:00, to+1day 00:00:00). That lets the optimizer use
        // idx_inv_txn_branch_created / idx_created_at instead of DATE(created_at),
        // which wraps the column and forces a full index scan. The range is exactly
        // equivalent to the old inclusive DATE() comparison for these inputs.
        //
        // Anything else (time component, relative string, out-of-range year,
        // malformed value) falls back to the original whereDate() behavior so the
        // endpoint keeps accepting — and returning the same results for — every input
        // it did before. $dateRange is null in that fallback case.
        $dateRange = $this->sargableDateRange($fromDate, $toDate);

        // Applies the created_at window to an inventory_transactions subquery.
        // Uses the sargable half-open range when available, otherwise the exact
        // legacy whereDate() comparison. $includeLowerBound=false drops the lower
        // bound so the window is historical-through-$toDate only — lifecycleSub needs
        // that (first_received_at etc. must see movements before the period). The
        // builder is mutated in place and also returned for use in a fluent chain.
        $applyDateWindow = function ($query, bool $includeLowerBound = true) use ($dateRange, $fromDate, $toDate) {
            if ($dateRange !== null) {
                if ($includeLowerBound) {
                    $query->where('it.created_at', '>=', $dateRange['start']);
                }
                $query->where('it.created_at', '<', $dateRange['end']);
            } else {
                if ($includeLowerBound) {
                    $query->whereDate('it.created_at', '>=', $fromDate);
                }
                $query->whereDate('it.created_at', '<=', $toDate);
            }

            return $query;
        };

        $saleTypeList = implode(', ', array_map(fn ($t) => "'{$t}'", self::SALE_TYPES));

        // Lifecycle dates are historical through the report end date; totals and
        // product inclusion remain scoped to the selected period.
        $lifecycleSub = DB::table('inventory_transactions as it')
            ->join('products as p', function ($join) use ($organizationId) {
                $join->on('p.product_code', '=', 'it.product_code')
                    ->where('p.organization_id', '=', $organizationId)
                    ->whereNull('p.deleted_at');
            })
            ->whereIn('it.branch_id', $branchIds)
            ->where(fn ($q) => $applyDateWindow($q, false))
            ->groupBy('it.branch_id', 'it.product_code')
            ->select([
                'it.branch_id',
                'it.product_code',
                DB::raw("MIN(CASE WHEN it.transaction_type = 'PURCHASE' AND it.quantity_change > 0 THEN it.created_at END) AS first_received_at"),
                DB::raw("MIN(CASE WHEN it.transaction_type = 'ADJUSTMENT' AND it.quantity_change > 0 THEN it.created_at END) AS first_adjustment_at"),
                DB::raw("MIN(CASE
                    WHEN it.quantity_change > 0
                     AND it.transaction_type IN ('PURCHASE', 'ADJUSTMENT')
                    THEN it.created_at
                END) AS first_entered_at"),
                DB::raw("MIN(CASE WHEN it.transaction_type IN ({$saleTypeList}) THEN it.created_at END) AS first_sold_at"),
                DB::raw('MAX(it.created_at) AS last_movement_at'),
            ]);

        $receivedCostExpression = StockCostCalculation::costValueSqlExpression(
            'it.quantity_change',
            'COALESCE(it.unit_cost, p.last_cost_price, 0)',
        );

        $periodTotalsSub = DB::table('inventory_transactions as it')
            ->join('products as p', function ($join) use ($organizationId) {
                $join->on('p.product_code', '=', 'it.product_code')
                    ->where('p.organization_id', '=', $organizationId)
                    ->whereNull('p.deleted_at');
            })
            ->leftJoin('uoms as u', 'u.id', '=', 'p.unit_id')
            ->leftJoin('sale_items as si', function ($join) {
                $join->on('si.sale_id', '=', 'it.reference_id')
                    ->on('si.product_code', '=', 'it.product_code')
                    ->where('it.reference_type', '=', 'sale');
            })
            ->whereIn('it.branch_id', $branchIds)
            ->where($applyDateWindow)
            ->groupBy('it.branch_id', 'it.product_code')
            ->select([
                'it.branch_id',
                'it.product_code',
                DB::raw("SUM(CASE
                    WHEN it.transaction_type = 'PURCHASE' AND it.quantity_change > 0
                    THEN {$receivedCostExpression}
                    ELSE 0
                END) AS total_received"),
                DB::raw("SUM(CASE
                    WHEN it.transaction_type IN ({$saleTypeList})
                    THEN COALESCE(
                        si.amount,
                        ABS(it.quantity_change) * COALESCE(si.selling_price, p.unit_price, 0)
                    )
                    ELSE 0
                END) AS total_sold"),
            ]);

        $keysSub = DB::table('inventory_transactions as it')
            ->join('products as p', function ($join) use ($organizationId) {
                $join->on('p.product_code', '=', 'it.product_code')
                    ->where('p.organization_id', '=', $organizationId)
                    ->whereNull('p.deleted_at');
            })
            ->whereIn('it.branch_id', $branchIds)
            ->where($applyDateWindow)
            ->select('it.branch_id', 'it.product_code')
            ->distinct();

        $query = DB::query()
            ->fromSub($keysSub, 'k')
            ->join('branches as b', function ($join) use ($organizationId) {
                $join->on('b.id', '=', 'k.branch_id')
                    ->where('b.organization_id', '=', $organizationId);
            })
            ->join('products as p', function ($join) use ($organizationId) {
                $join->on('p.product_code', '=', 'k.product_code')
                    ->where('p.organization_id', '=', $organizationId)
                    ->whereNull('p.deleted_at');
            })
            ->leftJoin('uoms as u', 'u.id', '=', 'p.unit_id')
            ->joinSub($lifecycleSub, 'lc', function ($join) {
                $join->on('lc.branch_id', '=', 'k.branch_id')
                    ->on('lc.product_code', '=', 'k.product_code');
            })
            ->leftJoinSub($periodTotalsSub, 'pt', function ($join) {
                $join->on('pt.branch_id', '=', 'k.branch_id')
                    ->on('pt.product_code', '=', 'k.product_code');
            })
            ->leftJoin('current_stock as cs', function ($join) {
                $join->on('cs.product_code', '=', 'k.product_code')
                    ->on('cs.branch_id', '=', 'k.branch_id');
            });

        $this->valuation->joinLatestReceiptCosts($query, $organizationId, 'p', 'b', 'lrc');
        $totalCostValueSql = $this->valuation->stockCostValueSql(
            '(COALESCE(cs.shop_quantity, 0) + COALESCE(cs.store_quantity, 0))',
            'p',
            'b',
            'u',
            'lrc',
        );

        $query->select([
            'k.branch_id',
            'k.product_code',
            'p.product_name',
            'p.style_code',
            'p.size_label',
            'p.unit_id',
            'u.full_name as uom_name',
            'u.conversion_factor',
            'u.small_packaging_label',
            'u.middle_packaging_label',
            'u.middle_factor',
            'u.uom_type',
            'lc.first_received_at',
            'lc.first_adjustment_at',
            'lc.first_entered_at',
            'lc.first_sold_at',
            'lc.last_movement_at',
            DB::raw('COALESCE(pt.total_received, 0) AS total_received'),
            DB::raw('COALESCE(pt.total_sold, 0) AS total_sold'),
            DB::raw('COALESCE(cs.shop_quantity, 0) AS current_shop_stock'),
            DB::raw('COALESCE(cs.store_quantity, 0) AS current_store_stock'),
            DB::raw("ROUND({$totalCostValueSql}, 2) AS total_cost_value"),
        ]);

        if ($request->filled('product_code')) {
            $query->where('k.product_code', $request->input('product_code'));
        }

        if ($search = trim((string) $request->input('q', ''))) {
            $query->where(function ($inner) use ($search) {
                $inner->where('k.product_code', 'like', "%{$search}%")
                    ->orWhere('p.product_name', 'like', "%{$search}%");
            });
        }

        if ($subcategoryId = ProductCatalogFilterService::resolveSubcategoryFilterId($request)) {
            $query->where('p.subcategory_id', $subcategoryId);
        }

        $summaryRaw = DB::query()
            ->fromSub((clone $query)->reorder(), 'stock_chain_filtered')
            ->selectRaw('COUNT(*) as row_count')
            ->selectRaw('COALESCE(SUM(total_received), 0) as total_received')
            ->selectRaw('COALESCE(SUM(total_sold), 0) as total_sold')
            ->selectRaw('COALESCE(SUM(total_cost_value), 0) as total_cost_value')
            ->first();

        // The summary already computed the exact filtered row count, so pass it as
        // the paginator total to skip the paginator's own COUNT(*) query (one less
        // execution of this heavy joined query). Response shape is unchanged.
        $paginator = $query
            ->orderBy('p.product_name')
            ->orderBy('p.size_label')
            ->paginate($perPage, ['*'], 'page', $page, (int) ($summaryRaw->row_count ?? 0));

        return array_merge($paginator->toArray(), [
            'summary' => [
                'row_count' => (int) ($summaryRaw->row_count ?? 0),
                'total_received' => round((float) ($summaryRaw->total_received ?? 0), 2),
                'total_sold' => round((float) ($summaryRaw->total_sold ?? 0), 2),
                'total_cost_value' => round((float) ($summaryRaw->total_cost_value ?? 0), 2),
            ],
        ]);
    }

    /**
     * Build a sargable half-open created_at range [start, end) that is exactly
     * equivalent to the inclusive DATE(created_at) BETWEEN from AND to comparison,
     * but only for inputs where that equivalence provably holds: strict Y-m-d
     * strings for a real calendar date, with from <= to, both inside the MySQL
     * TIMESTAMP range (1970-2038). Returns null otherwise so the caller keeps the
     * legacy whereDate() behavior for every other input the endpoint accepts
     * (time components, relative strings, out-of-range years, malformed values).
     *
     * @return array{start: string, end: string}|null
     */
    private function sargableDateRange(string $fromDate, string $toDate): ?array
    {
        if (! $this->isStrictDate($fromDate) || ! $this->isStrictDate($toDate)) {
            return null;
        }

        // TIMESTAMP columns only store 1970-01-01 .. 2038-01-19 UTC. Dates outside
        // that window compare fine under DATE() but a range on the raw column is not
        // equivalent, so fall back.
        if ($fromDate < '1970-01-01' || $toDate > '2038-01-18') {
            return null;
        }

        if ($fromDate > $toDate) {
            return null;
        }

        return [
            'start' => $fromDate.' 00:00:00',
            // Exclusive upper bound = first instant of the day after $toDate, so the
            // whole of $toDate (incl. 23:59:59.x) is covered. Carbon only runs on a
            // value already validated as a strict calendar date.
            'end' => Carbon::createFromFormat('Y-m-d', $toDate)
                ->addDay()
                ->format('Y-m-d').' 00:00:00',
        ];
    }

    /**
     * True only for a syntactically strict YYYY-MM-DD string that is a real
     * calendar date (so Carbon cannot reinterpret "2026-13-40" or a time-bearing
     * value). Mirrors Laravel's date_format:Y-m-d semantics without throwing.
     */
    private function isStrictDate(string $value): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return false;
        }

        $parsed = Carbon::createFromFormat('Y-m-d', $value);

        return $parsed !== false && $parsed->format('Y-m-d') === $value;
    }

    /** @return array<string, mixed> */
    private function emptyPage(int $perPage, int $page): array
    {
        return [
            'data' => [],
            'total' => 0,
            'per_page' => $perPage,
            'current_page' => $page,
            'last_page' => 1,
        ];
    }
}
