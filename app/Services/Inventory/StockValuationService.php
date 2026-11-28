<?php

namespace App\Services\Inventory;

use App\Services\Cache\OrganizationCache;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class StockValuationService
{
    /** Shared by manager home + reports dashboard cold starts. */
    public const SUMMARY_CACHE_SECONDS = 900;

    /**
     * Derived table: latest positive receipt cost per org + product (one scan, joinable).
     */
    public function latestReceiptCostSubquery(int $organizationId): Builder
    {
        return DB::table('stock_receipts as sr')
            ->joinSub(
                DB::table('stock_receipts')
                    ->where('organization_id', $organizationId)
                    ->whereNotNull('cost_price')
                    ->where('cost_price', '>', 0)
                    ->groupBy('organization_id', 'product_code')
                    ->select([
                        'organization_id',
                        'product_code',
                        DB::raw('MAX(id) as max_id'),
                    ]),
                'latest_sr',
                function ($join) {
                    $join->on('latest_sr.max_id', '=', 'sr.id');
                },
            )
            ->select([
                'sr.organization_id',
                'sr.product_code',
                'sr.cost_price',
            ]);
    }

    /**
     * Left-join latest receipt costs onto a stock/product query.
     *
     * @param  Builder  $query
     */
    public function joinLatestReceiptCosts(
        Builder $query,
        int $organizationId,
        string $productAlias = 'p',
        string $organizationAlias = 'b',
        string $receiptAlias = 'lrc',
    ): Builder {
        return $query->leftJoinSub(
            $this->latestReceiptCostSubquery($organizationId),
            $receiptAlias,
            function ($join) use ($productAlias, $organizationAlias, $receiptAlias) {
                $join->on("{$receiptAlias}.product_code", '=', "{$productAlias}.product_code")
                    ->on("{$receiptAlias}.organization_id", '=', "{$organizationAlias}.organization_id");
            },
        );
    }

    /**
     * Effective unit cost: product last cost, else latest purchase receipt, else zero.
     * Cost is per purchase/package unit (not per base unit).
     *
     * Prefer {@see joinLatestReceiptCosts()} + $receiptAlias so reports avoid per-row
     * correlated subqueries. When $receiptAlias is null, falls back to a correlated lookup
     * (single-product helpers).
     */
    public function effectiveUnitCostExpression(
        string $productAlias = 'p',
        string $branchAlias = 'b',
        ?string $receiptAlias = null,
    ): string {
        $productCode = "{$productAlias}.product_code";
        $organizationId = $branchAlias !== ''
            ? "{$branchAlias}.organization_id"
            : "{$productAlias}.organization_id";

        if ($receiptAlias !== null && $receiptAlias !== '') {
            return <<<SQL
COALESCE(
    NULLIF({$productAlias}.last_cost_price, 0),
    {$receiptAlias}.cost_price,
    0
)
SQL;
        }

        return <<<SQL
COALESCE(
    NULLIF({$productAlias}.last_cost_price, 0),
    (
        SELECT sr.cost_price
        FROM stock_receipts sr
        WHERE sr.organization_id = {$organizationId}
          AND sr.product_code = {$productCode}
          AND sr.cost_price IS NOT NULL
          AND sr.cost_price > 0
        ORDER BY sr.id DESC
        LIMIT 1
    ),
    0
)
SQL;
    }

    public function stockCostValueSql(
        string $quantityExpression,
        string $productAlias = 'p',
        string $branchAlias = 'b',
        string $uomAlias = 'u',
        ?string $receiptAlias = null,
    ): string {
        $unitCost = $this->effectiveUnitCostExpression($productAlias, $branchAlias, $receiptAlias);

        return StockCostCalculation::costValueSqlExpression($quantityExpression, $unitCost, $uomAlias);
    }

    public function effectiveUnitCostForProduct(int $organizationId, string $productCode): float
    {
        // Single-row helper: correlated subquery is fine.
        $unitCost = $this->effectiveUnitCostExpression('p', '', null);

        return (float) (DB::table('products as p')
            ->where('p.organization_id', $organizationId)
            ->where('p.product_code', $productCode)
            ->whereNull('p.deleted_at')
            ->selectRaw("({$unitCost}) as effective_unit_cost")
            ->value('effective_unit_cost') ?? 0);
    }

    /**
     * @return array{
     *   shop_value: float,
     *   store_value: float,
     *   value: float,
     *   shop_cost_value: float,
     *   store_cost_value: float,
     *   cost_value: float,
     *   branch_id: int|null,
     *   skus_in_stock: int,
     *   skus_low: int,
     *   skus_out: int,
     *   total_available_units: float
     * }
     */
    /**
     * Cached inventory valuation snapshot (manager KPIs + reports dashboard).
     *
     * @return array<string, mixed>
     */
    public function summarizeCached(?int $organizationId, ?int $branchId = null, ?int $ttlSeconds = null): array
    {
        if (! $organizationId || $organizationId <= 0) {
            return $this->summarize($organizationId, $branchId);
        }

        $ttl = $ttlSeconds ?? self::SUMMARY_CACHE_SECONDS;
        $version = OrganizationCache::inventoryValuationVersion((int) $organizationId);

        return OrganizationCache::remember(
            (int) $organizationId,
            sprintf('inventory.valuation:v%d:b%d', $version, (int) $branchId),
            $ttl,
            fn () => $this->summarize($organizationId, $branchId),
        );
    }

    public function summarize(?int $organizationId, ?int $branchId = null): array
    {
        $empty = [
            'shop_value' => 0.0,
            'store_value' => 0.0,
            'value' => 0.0,
            'shop_cost_value' => 0.0,
            'store_cost_value' => 0.0,
            'cost_value' => 0.0,
            'branch_id' => $branchId,
            'skus_in_stock' => 0,
            'skus_low' => 0,
            'skus_out' => 0,
            'total_available_units' => 0.0,
        ];

        if (! $organizationId) {
            return $empty;
        }

        $shopOnHandSql = 'COALESCE(cs.shop_quantity, 0)';
        $storeOnHandSql = 'COALESCE(cs.store_quantity, 0)';
        $shopAvailableSql = "GREATEST(0, {$shopOnHandSql} - COALESCE(rsrv.reserved_shop, 0))";
        $storeAvailableSql = "GREATEST(0, {$storeOnHandSql} - COALESCE(rsrv.reserved_store, 0))";

        $shopRetailValueSql = $this->stockRetailValueSql($shopAvailableSql);
        $storeRetailValueSql = $this->stockRetailValueSql($storeAvailableSql);
        $shopCostValueSql = $this->stockCostValueSql($shopAvailableSql, 'p', 'b', 'u', 'lrc');
        $storeCostValueSql = $this->stockCostValueSql($storeAvailableSql, 'p', 'b', 'u', 'lrc');

        $reservedSub = DB::table('stock_reservations')
            ->whereNull('released_at')
            ->where(function ($query) {
                $query->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            })
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->groupBy('branch_id', 'product_code')
            ->select([
                'branch_id',
                'product_code',
                DB::raw("SUM(CASE WHEN stock_location = 'shop' THEN quantity ELSE 0 END) as reserved_shop"),
                DB::raw("SUM(CASE WHEN stock_location = 'store' THEN quantity ELSE 0 END) as reserved_store"),
            ]);

        $query = DB::table('current_stock as cs')
            ->join('branches as b', 'b.id', '=', 'cs.branch_id')
            ->join('products as p', function ($join) {
                $join->on('p.product_code', '=', 'cs.product_code')
                    ->on('p.organization_id', '=', 'b.organization_id');
            })
            ->join('uoms as u', 'u.id', '=', 'p.unit_id')
            ->leftJoinSub($reservedSub, 'rsrv', function ($join) {
                $join->on('rsrv.product_code', '=', 'cs.product_code')
                    ->on('rsrv.branch_id', '=', 'cs.branch_id');
            })
            ->where('b.organization_id', $organizationId)
            ->whereNull('p.deleted_at');

        $this->joinLatestReceiptCosts($query, $organizationId, 'p', 'b', 'lrc');

        if ($branchId !== null) {
            $query->where('cs.branch_id', $branchId);
        }

        $totals = $query
            ->selectRaw("COALESCE(SUM({$shopRetailValueSql}), 0) as shop_value")
            ->selectRaw("COALESCE(SUM({$storeRetailValueSql}), 0) as store_value")
            ->selectRaw("COALESCE(SUM({$shopCostValueSql}), 0) as shop_cost_value")
            ->selectRaw("COALESCE(SUM({$storeCostValueSql}), 0) as store_cost_value")
            ->first();

        $shopValue = round((float) ($totals->shop_value ?? 0), 2);
        $storeValue = round((float) ($totals->store_value ?? 0), 2);
        $shopCostValue = round((float) ($totals->shop_cost_value ?? 0), 2);
        $storeCostValue = round((float) ($totals->store_cost_value ?? 0), 2);

        // Catalog-wide health uses live available (on-hand − active reservations).
        $branchIds = $branchId !== null
            ? [$branchId]
            : DB::table('branches')->where('organization_id', $organizationId)->pluck('id')->map(fn ($id) => (int) $id)->all();

        $health = [
            'skus_in_stock' => 0,
            'skus_low' => 0,
            'skus_out' => 0,
            'total_available_units' => 0.0,
        ];

        if ($branchIds !== []) {
            $healthReservedSub = DB::table('stock_reservations')
                ->whereNull('released_at')
                ->where(function ($query) {
                    $query->whereNull('expires_at')
                        ->orWhere('expires_at', '>', now());
                })
                ->whereIn('branch_id', $branchIds)
                ->groupBy('branch_id', 'product_code')
                ->select([
                    'branch_id',
                    'product_code',
                    DB::raw("SUM(CASE WHEN stock_location = 'shop' THEN quantity ELSE 0 END) as reserved_shop"),
                    DB::raw("SUM(CASE WHEN stock_location = 'store' THEN quantity ELSE 0 END) as reserved_store"),
                ]);

            $qtySql = '(GREATEST(0, COALESCE(cs.shop_quantity, 0) - COALESCE(rsrv.reserved_shop, 0))'
                .' + GREATEST(0, COALESCE(cs.store_quantity, 0) - COALESCE(rsrv.reserved_store, 0)))';
            $healthRow = DB::table('products as p')
                ->join('branches as br', function ($join) use ($organizationId, $branchIds) {
                    $join->where('br.organization_id', '=', $organizationId)
                        ->whereIn('br.id', $branchIds);
                })
                ->leftJoin('current_stock as cs', function ($join) {
                    $join->on('cs.product_code', '=', 'p.product_code')
                        ->on('cs.branch_id', '=', 'br.id');
                })
                ->leftJoinSub($healthReservedSub, 'rsrv', function ($join) {
                    $join->on('rsrv.product_code', '=', 'p.product_code')
                        ->on('rsrv.branch_id', '=', 'br.id');
                })
                ->where('p.organization_id', $organizationId)
                ->whereNull('p.deleted_at')
                ->selectRaw("SUM(CASE WHEN {$qtySql} > 0 THEN 1 ELSE 0 END) as skus_in_stock")
                ->selectRaw("SUM(CASE WHEN {$qtySql} <= 0 THEN 1 ELSE 0 END) as skus_out")
                ->selectRaw("SUM(CASE WHEN {$qtySql} <= COALESCE(p.reorder_point, 0) THEN 1 ELSE 0 END) as skus_low")
                ->selectRaw("COALESCE(SUM({$qtySql}), 0) as total_available_units")
                ->first();

            $health = [
                'skus_in_stock' => (int) ($healthRow->skus_in_stock ?? 0),
                'skus_low' => (int) ($healthRow->skus_low ?? 0),
                'skus_out' => (int) ($healthRow->skus_out ?? 0),
                'total_available_units' => round((float) ($healthRow->total_available_units ?? 0), 2),
            ];
        }

        return [
            'shop_value' => $shopValue,
            'store_value' => $storeValue,
            'value' => round($shopValue + $storeValue, 2),
            'shop_cost_value' => $shopCostValue,
            'store_cost_value' => $storeCostValue,
            'cost_value' => round($shopCostValue + $storeCostValue, 2),
            'branch_id' => $branchId,
            ...$health,
        ];
    }

    public function stockRetailValueSql(
        string $quantityExpression,
        string $productAlias = 'p',
        string $uomAlias = 'u',
    ): string {
        $converted = StockCostCalculation::convertedQuantitySqlExpression($quantityExpression, $uomAlias);

        // Ignore absurd unit prices (corrupt imports) so dashboard KPIs stay finite.
        return "(CASE
            WHEN COALESCE({$productAlias}.unit_price, 0) <= 0 THEN 0
            WHEN COALESCE({$productAlias}.unit_price, 0) > 100000000 THEN 0
            WHEN ABS({$quantityExpression}) > 100000000000 THEN 0
            ELSE ({$converted} * COALESCE({$productAlias}.unit_price, 0))
        END)";
    }
}
