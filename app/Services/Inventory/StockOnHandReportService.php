<?php

namespace App\Services\Inventory;

use App\Models\User;
use App\Services\Catalog\ProductCatalogFilterService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StockOnHandReportService
{
    public function __construct(
        protected StockValuationService $valuation,
        protected BranchStockService $branchStock,
        protected SalesRepStockAllocationService $repStock,
    ) {}

    /**
     * @param  int|null  $branchId  Branch already resolved AND authorized by the
     *                              controller (null = all-branches view). The raw
     *                              request branch_id must NOT be trusted here —
     *                              branch ids are globally unique, so an
     *                              unauthorized branch would cross tenants.
     * @return array<string, mixed>
     */
    public function paginate(
        Request $request,
        int $organizationId,
        ?int $branchId,
        ?User $user = null,
    ): array
    {
        $perPage = min((int) $request->input('per_page', 25), 200);

        $branchIds = $branchId
            ? [$branchId]
            : DB::table('branches')
                ->where('organization_id', $organizationId)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

        if ($branchIds === []) {
            return [
                'data' => [],
                'total' => 0,
                'per_page' => $perPage,
                'current_page' => 1,
                'last_page' => 1,
            ];
        }

        $repStockEnabled = $user !== null && $this->repStock->enabledFor($user);
        $canManageRepStock = $repStockEnabled && $this->repStock->sellsFromUnassignedPool($user);
        $includeRepAllocated = $canManageRepStock && $request->boolean('include_rep_allocated');

        // Managers see branch on-hand and allocations; reps see only assigned stock.
        $shopOnHandSql = $repStockEnabled && ! $canManageRepStock
            ? 'COALESCE(rep_alloc.allocated_shop, 0)'
            : 'COALESCE(cs.shop_quantity, 0)';
        $storeOnHandSql = $repStockEnabled && ! $canManageRepStock
            ? 'COALESCE(rep_alloc.allocated_store, 0)'
            : 'COALESCE(cs.store_quantity, 0)';
        $onHandTotalSql = "({$shopOnHandSql} + {$storeOnHandSql})";

        $shopAvailableSql = $canManageRepStock
            ? "GREATEST(0, {$shopOnHandSql} - COALESCE(rep_alloc.allocated_shop, 0) - COALESCE(rsrv.reserved_shop, 0))"
            : "GREATEST(0, {$shopOnHandSql} - COALESCE(rsrv.reserved_shop, 0))";
        $storeAvailableSql = $canManageRepStock
            ? "GREATEST(0, {$storeOnHandSql} - COALESCE(rep_alloc.allocated_store, 0) - COALESCE(rsrv.reserved_store, 0))"
            : "GREATEST(0, {$storeOnHandSql} - COALESCE(rsrv.reserved_store, 0))";
        $availableTotalSql = "({$shopAvailableSql} + {$storeAvailableSql})";
        $repAllocatedShopSql = $canManageRepStock ? 'COALESCE(rep_alloc.allocated_shop, 0)' : '0';
        $repAllocatedStoreSql = $canManageRepStock ? 'COALESCE(rep_alloc.allocated_store, 0)' : '0';

        // Inventory asset value must match inventory-valuation / summarize:
        // on-hand minus active reservations only. Intermediary-held stock is still
        // organization inventory, so do NOT deduct allocations from cost value.
        $shopValuationQtySql = "GREATEST(0, {$shopOnHandSql} - COALESCE(rsrv.reserved_shop, 0))";
        $storeValuationQtySql = "GREATEST(0, {$storeOnHandSql} - COALESCE(rsrv.reserved_store, 0))";
        $totalValuationQtySql = "({$shopValuationQtySql} + {$storeValuationQtySql})";

        $unitCostSql = $this->valuation->effectiveUnitCostExpression('p', 'br', 'lrc');
        $shopCostValueSql = $this->valuation->stockCostValueSql($shopValuationQtySql, 'p', 'br', 'u', 'lrc');
        $storeCostValueSql = $this->valuation->stockCostValueSql($storeValuationQtySql, 'p', 'br', 'u', 'lrc');
        $totalCostValueSql = $this->valuation->stockCostValueSql($totalValuationQtySql, 'p', 'br', 'u', 'lrc');
        $intermediaryUnitPriceSql = 'COALESCE(NULLIF(p.intermediary_wholesale_price, 0), p.unit_price, 0)';
        $shopIntermediaryValueSql = StockCostCalculation::costValueSqlExpression(
            $shopValuationQtySql,
            $intermediaryUnitPriceSql,
            'u',
        );
        $storeIntermediaryValueSql = StockCostCalculation::costValueSqlExpression(
            $storeValuationQtySql,
            $intermediaryUnitPriceSql,
            'u',
        );
        $totalIntermediaryValueSql = StockCostCalculation::costValueSqlExpression(
            $totalValuationQtySql,
            $intermediaryUnitPriceSql,
            'u',
        );
        $shopRetailValueSql = $this->valuation->stockRetailValueSql($shopValuationQtySql, 'p', 'u');
        $storeRetailValueSql = $this->valuation->stockRetailValueSql($storeValuationQtySql, 'p', 'u');
        $totalRetailValueSql = $this->valuation->stockRetailValueSql($totalValuationQtySql, 'p', 'u');

        $reservedSub = DB::table('stock_reservations as sr')
            ->whereNull('sr.released_at')
            ->where(function ($query) {
                $query->whereNull('sr.expires_at')
                    ->orWhere('sr.expires_at', '>', now());
            })
            ->whereIn('sr.branch_id', $branchIds);
        if ($repStockEnabled && ! $canManageRepStock) {
            $reservedSub->where('sr.reserved_by', $user->id);
        } elseif ($canManageRepStock) {
            $reservedSub
                ->join('users as reservation_users', 'reservation_users.id', '=', 'sr.reserved_by')
                ->where(function ($query) {
                    $query->where('reservation_users.is_admin', true)
                        ->orWhereNotExists(function ($allocation) {
                            $allocation->selectRaw('1')
                                ->from('sales_rep_stock_allocations as held_stock')
                                ->whereColumn('held_stock.user_id', 'sr.reserved_by')
                                ->whereColumn('held_stock.branch_id', 'sr.branch_id')
                                ->whereRaw('BINARY held_stock.product_code = BINARY sr.product_code')
                                ->whereRaw('BINARY held_stock.stock_location = BINARY sr.stock_location')
                                ->where('held_stock.remaining_quantity', '>', 0);
                        });
                });
        }
        $reservedSub
            ->groupBy('sr.branch_id', 'sr.product_code')
            ->select([
                'sr.branch_id',
                'sr.product_code',
                DB::raw("SUM(CASE WHEN sr.stock_location = 'shop' THEN sr.quantity ELSE 0 END) as reserved_shop"),
                DB::raw("SUM(CASE WHEN sr.stock_location = 'store' THEN sr.quantity ELSE 0 END) as reserved_store"),
            ]);

        $allocationSub = $repStockEnabled
            ? DB::table('sales_rep_stock_allocations')
                ->whereIn('branch_id', $branchIds)
                ->when(! $canManageRepStock, fn ($query) => $query->where('user_id', $user->id))
                ->groupBy('branch_id', 'product_code')
                ->select([
                    'branch_id',
                    'product_code',
                    DB::raw("SUM(CASE WHEN stock_location = 'shop' THEN remaining_quantity ELSE 0 END) as allocated_shop"),
                    DB::raw("SUM(CASE WHEN stock_location = 'store' THEN remaining_quantity ELSE 0 END) as allocated_store"),
                ])
            : null;

        $query = DB::table('products as p')
            ->join('uoms as u', 'u.id', '=', 'p.unit_id')
            ->join('branches as br', function ($join) use ($organizationId, $branchIds) {
                $join->where('br.organization_id', '=', $organizationId)
                    ->whereIn('br.id', $branchIds);
            })
            ->leftJoin('current_stock as cs', function ($join) {
                $join->on('cs.product_code', '=', 'p.product_code')
                    ->on('cs.branch_id', '=', 'br.id');
            })
            ->leftJoinSub($reservedSub, 'rsrv', function ($join) {
                $join->whereRaw('BINARY rsrv.product_code = BINARY p.product_code')
                    ->on('rsrv.branch_id', '=', 'br.id');
            })
            ->when($allocationSub !== null, function ($query) use ($allocationSub) {
                $query->leftJoinSub($allocationSub, 'rep_alloc', function ($join) {
                    $join->whereRaw('BINARY rep_alloc.product_code = BINARY p.product_code')
                        ->on('rep_alloc.branch_id', '=', 'br.id');
                });
            })
            ->leftJoin('retail_package_settings as rps', function ($join): void {
                $join->on('rps.product_id', '=', 'p.id')
                    ->on('rps.organization_id', '=', 'p.organization_id');
            })
            ->where('p.organization_id', $organizationId)
            ->whereNull('p.deleted_at');

        $this->valuation->joinLatestReceiptCosts($query, $organizationId, 'p', 'br', 'lrc');

        $query
            ->when($request->filled('product_code'), fn ($q) => $q->where('p.product_code', $request->input('product_code')))
            ->select([
                'br.id as branch_id',
                'p.product_code',
                'p.product_name',
                'p.style_code',
                'p.size_label',
                'p.track_imei',
                'p.unit_price as wholesale_price',
                'p.last_cost_price',
                DB::raw("({$unitCostSql}) as effective_unit_cost"),
                'u.full_name as uom_name',
                'u.conversion_factor',
                'u.small_packaging_label',
                'u.middle_packaging_label',
                'u.middle_factor',
                'u.uom_type',
                'u.uses_small_packaging',
                DB::raw("{$shopOnHandSql} as shop_quantity"),
                DB::raw("{$storeOnHandSql} as store_quantity"),
                DB::raw("{$onHandTotalSql} as total_base_units"),
                DB::raw('COALESCE(rsrv.reserved_shop, 0) as reserved_shop_quantity'),
                DB::raw('COALESCE(rsrv.reserved_store, 0) as reserved_store_quantity'),
                DB::raw(($canManageRepStock ? 'COALESCE(rep_alloc.allocated_shop, 0)' : '0').' as rep_allocated_shop'),
                DB::raw(($canManageRepStock ? 'COALESCE(rep_alloc.allocated_store, 0)' : '0').' as rep_allocated_store'),
                DB::raw("{$shopCostValueSql} as shop_cost_value"),
                DB::raw("{$storeCostValueSql} as store_cost_value"),
                DB::raw("{$totalCostValueSql} as total_cost_value"),
                'p.reorder_point',
                'p.low_stock_alert_enabled',
                DB::raw("CASE WHEN {$availableTotalSql} <= COALESCE(p.reorder_point, 0) THEN 'REORDER' ELSE 'OK' END as product_alert"),
                'rps.max_qty_measure',
                'rps.markup_price',
                'rps.wholesale_markup_price',
            ]);

        if ($search = trim((string) $request->input('q', ''))) {
            $query->where(function ($inner) use ($search) {
                $inner->where('p.product_code', 'like', "%{$search}%")
                    ->orWhere('p.product_name', 'like', "%{$search}%");
            });
        }

        if ($subcategoryId = ProductCatalogFilterService::resolveSubcategoryFilterId($request)) {
            $query->where('p.subcategory_id', $subcategoryId);
        }

        if ($location = (string) $request->input('location', '')) {
            if ($location === 'shop') {
                if ($includeRepAllocated) {
                    $query->whereRaw("({$shopAvailableSql} > 0 OR {$repAllocatedShopSql} > 0)");
                } else {
                    $query->whereRaw("{$shopAvailableSql} > 0");
                }
            } elseif ($location === 'store') {
                if ($includeRepAllocated) {
                    $query->whereRaw("({$storeAvailableSql} > 0 OR {$repAllocatedStoreSql} > 0)");
                } else {
                    $query->whereRaw("{$storeAvailableSql} > 0");
                }
            }
        }

        if ($request->boolean('in_stock_only')) {
            $query->whereRaw($includeRepAllocated ? "{$onHandTotalSql} > 0" : "{$availableTotalSql} > 0");
        }

        if ($request->boolean('out_of_stock_only')) {
            $query->whereRaw("{$availableTotalSql} <= 0");
        }

        $sort = strtolower(trim((string) $request->input('sort', '')));
        if ($sort === 'available_desc') {
            $query->orderByRaw("{$availableTotalSql} desc")->orderBy('p.product_name')->orderBy('p.size_label');
        } else {
            $query->orderBy('p.product_name')->orderByRaw('p.style_code is null')->orderBy('p.style_code')->orderBy('p.size_label');
        }

        $includeSummary = $request->boolean('include_summary', true);
        $summaryOnly = $request->boolean('summary_only', false);

        if ($summaryOnly || $includeSummary) {
            $summaryRaw = (clone $query)
                ->reorder()
                ->select([
                    DB::raw('COUNT(*) as row_count'),
                    DB::raw("COALESCE(SUM({$shopOnHandSql}), 0) as shop_quantity"),
                    DB::raw("COALESCE(SUM({$storeOnHandSql}), 0) as store_quantity"),
                    DB::raw("COALESCE(SUM({$shopAvailableSql}), 0) as available_shop_quantity"),
                    DB::raw("COALESCE(SUM({$storeAvailableSql}), 0) as available_store_quantity"),
                    DB::raw("COALESCE(SUM({$repAllocatedShopSql}), 0) as rep_allocated_shop"),
                    DB::raw("COALESCE(SUM({$repAllocatedStoreSql}), 0) as rep_allocated_store"),
                    DB::raw("COALESCE(SUM({$shopCostValueSql}), 0) as shop_cost_value"),
                    DB::raw("COALESCE(SUM({$storeCostValueSql}), 0) as store_cost_value"),
                    DB::raw("COALESCE(SUM({$totalCostValueSql}), 0) as total_cost_value"),
                    DB::raw("COALESCE(SUM({$shopIntermediaryValueSql}), 0) as shop_intermediary_value"),
                    DB::raw("COALESCE(SUM({$storeIntermediaryValueSql}), 0) as store_intermediary_value"),
                    DB::raw("COALESCE(SUM({$totalIntermediaryValueSql}), 0) as total_intermediary_value"),
                    DB::raw("COALESCE(SUM({$shopRetailValueSql}), 0) as shop_retail_value"),
                    DB::raw("COALESCE(SUM({$storeRetailValueSql}), 0) as store_retail_value"),
                    DB::raw("COALESCE(SUM({$totalRetailValueSql}), 0) as total_retail_value"),
                ])
                ->first();

            $shopCostValue = round((float) ($summaryRaw->shop_cost_value ?? 0), 2);
            $storeCostValue = round((float) ($summaryRaw->store_cost_value ?? 0), 2);
            $totalCostValue = round((float) ($summaryRaw->total_cost_value ?? 0), 2);
            $shopIntermediaryValue = round((float) ($summaryRaw->shop_intermediary_value ?? 0), 2);
            $storeIntermediaryValue = round((float) ($summaryRaw->store_intermediary_value ?? 0), 2);
            $totalIntermediaryValue = round((float) ($summaryRaw->total_intermediary_value ?? 0), 2);
            $shopRetailValue = round((float) ($summaryRaw->shop_retail_value ?? 0), 2);
            $storeRetailValue = round((float) ($summaryRaw->store_retail_value ?? 0), 2);
            $totalRetailValue = round((float) ($summaryRaw->total_retail_value ?? 0), 2);
            // When a single location is requested, keep total aligned to that
            // location only (shop-only / store-only orgs must not pick up the other side).
            $location = (string) $request->input('location', '');
            if ($location === 'shop') {
                $storeCostValue = 0.0;
                $totalCostValue = $shopCostValue;
                $storeIntermediaryValue = 0.0;
                $totalIntermediaryValue = $shopIntermediaryValue;
                $storeRetailValue = 0.0;
                $totalRetailValue = $shopRetailValue;
            } elseif ($location === 'store') {
                $shopCostValue = 0.0;
                $totalCostValue = $storeCostValue;
                $shopIntermediaryValue = 0.0;
                $totalIntermediaryValue = $storeIntermediaryValue;
                $shopRetailValue = 0.0;
                $totalRetailValue = $storeRetailValue;
            }

            $summary = [
                'row_count' => (int) ($summaryRaw->row_count ?? 0),
                'shop_quantity' => (float) ($summaryRaw->shop_quantity ?? 0),
                'store_quantity' => (float) ($summaryRaw->store_quantity ?? 0),
                'available_shop_quantity' => (float) ($summaryRaw->available_shop_quantity ?? 0),
                'available_store_quantity' => (float) ($summaryRaw->available_store_quantity ?? 0),
                'rep_allocated_shop' => (float) ($summaryRaw->rep_allocated_shop ?? 0),
                'rep_allocated_store' => (float) ($summaryRaw->rep_allocated_store ?? 0),
                'shop_cost_value' => $shopCostValue,
                'store_cost_value' => $storeCostValue,
                'total_cost_value' => $totalCostValue,
                'cost_value' => $totalCostValue,
                'shop_intermediary_value' => $shopIntermediaryValue,
                'store_intermediary_value' => $storeIntermediaryValue,
                'total_intermediary_value' => $totalIntermediaryValue,
                'intermediary_value' => $totalIntermediaryValue,
                'shop_retail_value' => $shopRetailValue,
                'store_retail_value' => $storeRetailValue,
                'total_retail_value' => $totalRetailValue,
                'retail_value' => $totalRetailValue,
            ];

            if (! $repStockEnabled) {
                unset(
                    $summary['shop_intermediary_value'],
                    $summary['store_intermediary_value'],
                    $summary['total_intermediary_value'],
                    $summary['intermediary_value'],
                );
            }

            if ($summaryOnly) {
                return [
                    'data' => [],
                    'total' => $summary['row_count'],
                    'per_page' => $perPage,
                    'current_page' => 1,
                    'last_page' => 1,
                    'summary' => $summary,
                ];
            }
        } else {
            $summary = null;
        }

        // Reuse summary COUNT when available — avoid Laravel's second COUNT(*) on the heavy join.
        if ($summary !== null) {
            $page = max(1, (int) $request->input('page', 1));
            $items = (clone $query)->forPage($page, $perPage)->get();
            $paginator = new \Illuminate\Pagination\LengthAwarePaginator(
                $items,
                $summary['row_count'],
                $perPage,
                $page,
                [
                    'path' => $request->url(),
                    'query' => $request->query(),
                ],
            );
        } else {
            $paginator = $query->paginate($perPage);
        }
        $payload = $paginator->toArray();
        $payload['data'] = $this->branchStock->attachAvailabilityToRows($payload['data'] ?? []);
        if ($repStockEnabled) {
            $payload['data'] = array_map(function (array $row) use ($canManageRepStock): array {
                $shop = (float) ($row['shop_quantity'] ?? 0);
                $store = (float) ($row['store_quantity'] ?? 0);
                $reservedShop = (float) ($row['reserved_shop_quantity'] ?? 0);
                $reservedStore = (float) ($row['reserved_store_quantity'] ?? 0);
                $allocatedShop = (float) ($row['rep_allocated_shop'] ?? 0);
                $allocatedStore = (float) ($row['rep_allocated_store'] ?? 0);
                $row['available_shop_quantity'] = max(0, $shop - $reservedShop - ($canManageRepStock ? $allocatedShop : 0));
                $row['available_store_quantity'] = max(0, $store - $reservedStore - ($canManageRepStock ? $allocatedStore : 0));
                $row['available_total_units'] = $row['available_shop_quantity'] + $row['available_store_quantity'];

                return $row;
            }, $payload['data']);
        }
        if ($summary !== null) {
            $payload['summary'] = $summary;
        }

        return $payload;
    }
}
