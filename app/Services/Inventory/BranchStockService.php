<?php

namespace App\Services\Inventory;

use App\Models\CurrentStock;
use App\Models\Product;
use App\Models\User;
use App\Services\Auth\UserAccessService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class BranchStockService
{
    public function __construct(protected UserAccessService $access) {}

    public function resolveBranchIdOptional(?User $user, ?Request $request = null): ?int
    {
        if (! $user) {
            return null;
        }

        $requested = $request && $request->filled('branch_id')
            ? (int) $request->input('branch_id')
            : null;

        $limitedBranch = $this->access->branchId($user);
        if ($limitedBranch !== null) {
            if ($requested !== null && $requested !== $limitedBranch) {
                abort(403, 'You can only operate within your assigned branch.');
            }

            return $limitedBranch;
        }

        if ($requested !== null && $requested > 0) {
            return $requested;
        }

        if ($request?->boolean('all_branches')) {
            return null;
        }

        if ($user->branch_id) {
            return (int) $user->branch_id;
        }

        $orgId = $this->access->organizationId($user, $request);
        if ($orgId) {
            $branchIds = DB::table('branches')
                ->where('organization_id', $orgId)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

            if (count($branchIds) === 1) {
                return $branchIds[0];
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function overlayPayload(array $payload, int $branchId): array
    {
        $code = (string) ($payload['product_code'] ?? '');
        if ($code === '') {
            return $payload;
        }

        $managesStock = (bool) ($payload['manage_stock'] ?? true);
        if (! $managesStock) {
            $payload['stock_in_shop'] = null;
            $payload['stock_in_store'] = null;
            $payload['stock_reserved_shop'] = null;
            $payload['stock_reserved_store'] = null;
            $payload['stock_available_shop'] = null;
            $payload['stock_available_store'] = null;
            $payload['branch_stock'] = null;
            return $payload;
        }

        $row = CurrentStock::query()
            ->where('product_code', $code)
            ->where('branch_id', $branchId)
            ->first();

        $shop = (float) ($row?->shop_quantity ?? 0);
        $store = (float) ($row?->store_quantity ?? 0);
        $reserved = $this->activeReservedQtyMap([$code], $branchId);
        $reservedShop = (float) ($reserved[$code]['shop'] ?? 0);
        $reservedStore = (float) ($reserved[$code]['store'] ?? 0);

        $payload['stock_in_shop'] = $shop;
        $payload['stock_in_store'] = $store;
        $payload['stock_reserved_shop'] = $reservedShop;
        $payload['stock_reserved_store'] = $reservedStore;
        $payload['stock_available_shop'] = max(0, $shop - $reservedShop);
        $payload['stock_available_store'] = max(0, $store - $reservedStore);
        $payload['branch_stock'] = [
            'branch_id' => $branchId,
            'shop_quantity' => $shop,
            'store_quantity' => $store,
            'shop_reserved' => $reservedShop,
            'store_reserved' => $reservedStore,
            'shop_available' => max(0, $shop - $reservedShop),
            'store_available' => max(0, $store - $reservedStore),
        ];

        return $payload;
    }

    /**
     * Sales channels (mobile/POS) historically read stock_in_shop — expose net available there
     * while preserving on-hand figures for admin consumers.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function applySalesConsumerStock(
        array $payload,
        ?string $saleLocation = null,
        bool $splitShopStore = false,
    ): array {
        if ($splitShopStore) {
            if (array_key_exists('stock_available_shop', $payload)) {
                $payload['stock_on_hand_shop'] = $payload['stock_in_shop'] ?? null;
                $payload['stock_in_shop'] = $payload['stock_available_shop'];
            }

            if (array_key_exists('stock_available_store', $payload)) {
                $payload['stock_on_hand_store'] = $payload['stock_in_store'] ?? null;
                $payload['stock_in_store'] = $payload['stock_available_store'];
            }

            $payload['sales_stock_split'] = true;

            return $payload;
        }

        $location = in_array($saleLocation, ['shop', 'store'], true) ? $saleLocation : 'shop';
        $availableKey = $location === 'store' ? 'stock_available_store' : 'stock_available_shop';
        $onHandKey = $location === 'store' ? 'stock_in_store' : 'stock_in_shop';
        $onHandAvailableKey = $location === 'store' ? 'stock_on_hand_store' : 'stock_on_hand_shop';

        if (array_key_exists($availableKey, $payload)) {
            $payload[$onHandAvailableKey] = $payload[$onHandKey] ?? null;
            $payload['stock_in_shop'] = $payload[$availableKey];
            $payload['sales_stock_location'] = $location;
        } elseif (array_key_exists('stock_available_shop', $payload)) {
            $payload['stock_on_hand_shop'] = $payload['stock_in_shop'];
            $payload['stock_in_shop'] = $payload['stock_available_shop'];
            $payload['sales_stock_location'] = 'shop';
        }

        if (array_key_exists('stock_available_store', $payload)) {
            $payload['stock_on_hand_store'] = $payload['stock_in_store'];
            if ($location === 'store') {
                $payload['stock_in_store'] = $payload['stock_available_store'];
            }
        }

        return $payload;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $items
     * @return Collection<int, array<string, mixed>>
     */
    public function overlayCollection(Collection $items, int $branchId, bool $releaseExpired = true): Collection
    {
        $codes = $items->pluck('product_code')->filter()->unique()->values()->all();
        if ($codes === []) {
            return $items;
        }

        $rows = CurrentStock::query()
            ->where('branch_id', $branchId)
            ->whereIn('product_code', $codes)
            ->get()
            ->keyBy('product_code');

        // Mobile/POS catalogue scrolls: skip write-on-read expiry stamping (minute job handles it).
        $reservedByCode = $this->activeReservedQtyMap($codes, $branchId, $releaseExpired);

        return $items->map(function (array $item) use ($rows, $reservedByCode, $branchId) {
            if (! (bool) ($item['manage_stock'] ?? true)) {
                $item['stock_in_shop'] = null;
                $item['stock_in_store'] = null;
                $item['stock_reserved_shop'] = null;
                $item['stock_reserved_store'] = null;
                $item['stock_available_shop'] = null;
                $item['stock_available_store'] = null;
                $item['branch_stock'] = null;
                return $item;
            }

            $row = $rows->get($item['product_code'] ?? '');
            $shop = (float) ($row?->shop_quantity ?? 0);
            $store = (float) ($row?->store_quantity ?? 0);
            $code = (string) ($item['product_code'] ?? '');
            $reservedShop = (float) ($reservedByCode[$code]['shop'] ?? 0);
            $reservedStore = (float) ($reservedByCode[$code]['store'] ?? 0);
            $item['stock_in_shop'] = $shop;
            $item['stock_in_store'] = $store;
            $item['stock_reserved_shop'] = $reservedShop;
            $item['stock_reserved_store'] = $reservedStore;
            $item['stock_available_shop'] = max(0, $shop - $reservedShop);
            $item['stock_available_store'] = max(0, $store - $reservedStore);
            $item['branch_stock'] = [
                'branch_id' => $branchId,
                'shop_quantity' => $shop,
                'store_quantity' => $store,
                'shop_reserved' => $reservedShop,
                'store_reserved' => $reservedStore,
                'shop_available' => max(0, $shop - $reservedShop),
                'store_available' => max(0, $store - $reservedStore),
            ];

            return $item;
        });
    }

    /**
     * @param  Builder<Product>  $query
     */
    public function joinBranchStock(Builder $query, int $branchId, string $alias = 'branch_stock'): void
    {
        if ($this->queryHasJoin($query, $alias)) {
            return;
        }

        $query->leftJoin("current_stock as {$alias}", function ($join) use ($branchId, $alias) {
            $join->on("{$alias}.product_code", '=', 'products.product_code')
                ->where("{$alias}.branch_id", '=', $branchId);
        });
    }

    public function branchStockTotalSql(?int $branchId, string $alias = 'branch_stock'): string
    {
        if ($branchId) {
            return "COALESCE({$alias}.shop_quantity, 0) + COALESCE({$alias}.store_quantity, 0)";
        }

        return '(COALESCE(products.stock_in_shop, 0) + COALESCE(products.stock_in_store, 0))';
    }

    /**
     * Limit catalog results to products with sellable quantity at the consumer stock location.
     *
     * @param  Builder<Product>  $query
     */
    public function applyConsumerAvailableStockFilter(
        Builder $query,
        ?int $branchId,
        string $channel,
        array $inventorySettings,
        array $salesSettings,
    ): void {
        if ($branchId) {
            $alias = 'branch_stock';
            $resAlias = 'active_res';
            $this->joinBranchStock($query, $branchId, $alias);
            $this->joinActiveReservationsAggregate($query, $branchId, $resAlias);

            if (! empty($salesSettings['retail_shop_wholesale_store_stock'])) {
                $shopAvailable = $this->availableQuantitySql($resAlias, 'shop', $alias);
                $storeAvailable = $this->availableQuantitySql($resAlias, 'store', $alias);
                // Wholesale lines draw from store; retail lines from shop. W/R products can sell from either.
                $query->where(function (Builder $available) use ($shopAvailable, $storeAvailable): void {
                    $available->whereRaw('COALESCE(products.manage_stock, 1) = 0')
                        ->orWhereRaw("(
                    (COALESCE(products.sell_on_retail, 0) = 0 AND ({$storeAvailable}) > 0)
                    OR (products.sell_on_retail = 1 AND (({$shopAvailable}) > 0 OR ({$storeAvailable}) > 0))
                )");
                });

                return;
            }

            $location = SaleStockLocationResolver::forCatalogList(
                $channel,
                $inventorySettings,
                $salesSettings,
            );
            $available = $this->availableQuantitySql($resAlias, $location, $alias);
            $query->where(function (Builder $availableQuery) use ($available): void {
                $availableQuery->whereRaw('COALESCE(products.manage_stock, 1) = 0')
                    ->orWhereRaw("({$available}) > 0");
            });

            return;
        }

        $query->where(function (Builder $available): void {
            $available->whereRaw('COALESCE(products.manage_stock, 1) = 0')
                ->orWhereRaw('(COALESCE(products.stock_in_shop, 0) + COALESCE(products.stock_in_store, 0)) > 0');
        });
    }

    /**
     * One aggregated reservations join for the branch — avoids per-row correlated subqueries.
     *
     * @param  Builder<Product>  $query
     */
    public function joinActiveReservationsAggregate(
        Builder $query,
        int $branchId,
        string $alias = 'active_res',
    ): void {
        if ($this->queryHasJoin($query, $alias)) {
            return;
        }

        // Only aggregate reservations for products that still have on-hand stock at this
        // branch — avoids scanning the entire reservation table on large mobile catalogs.
        $sub = DB::table('stock_reservations as sr')
            ->join('current_stock as cs', function ($join) use ($branchId) {
                $join->on('cs.product_code', '=', 'sr.product_code')
                    ->where('cs.branch_id', '=', $branchId);
            });
        $this->constrainActiveReservations($sub, 'sr');
        $sub->where('sr.branch_id', $branchId)
            ->whereRaw('(COALESCE(cs.shop_quantity, 0) + COALESCE(cs.store_quantity, 0)) > 0')
            ->groupBy('sr.product_code')
            ->selectRaw("
                sr.product_code,
                COALESCE(SUM(CASE WHEN sr.stock_location = 'shop' THEN sr.quantity ELSE 0 END), 0) AS reserved_shop,
                COALESCE(SUM(CASE WHEN sr.stock_location = 'store' THEN sr.quantity ELSE 0 END), 0) AS reserved_store
            ");

        $query->leftJoinSub($sub, $alias, function ($join) use ($alias) {
            $join->on("{$alias}.product_code", '=', 'products.product_code');
        });
    }

    protected function availableQuantitySql(
        string $reservationAlias,
        string $location,
        string $stockAlias,
    ): string {
        $location = $location === 'store' ? 'store' : 'shop';
        $qtyColumn = $location === 'store' ? 'store_quantity' : 'shop_quantity';
        $reservedColumn = $location === 'store' ? 'reserved_store' : 'reserved_shop';

        return "GREATEST(0, COALESCE({$stockAlias}.{$qtyColumn}, 0) - COALESCE({$reservationAlias}.{$reservedColumn}, 0))";
    }

    /**
     * @param  Builder<Product>  $query
     */
    public function applyStockStatusFilter(
        Builder $query,
        string $stockStatus,
        ?int $branchId,
        ?string $location = null,
    ): void {
        if ($stockStatus === '') {
            return;
        }

        $alias = 'branch_stock';
        if ($branchId) {
            $this->joinBranchStock($query, $branchId, $alias);
        }

        $location = strtolower(trim((string) $location));
        if ($location === 'shop') {
            $total = $branchId
                ? "COALESCE({$alias}.shop_quantity, 0)"
                : 'COALESCE(products.stock_in_shop, 0)';
        } elseif ($location === 'store') {
            $total = $branchId
                ? "COALESCE({$alias}.store_quantity, 0)"
                : 'COALESCE(products.stock_in_store, 0)';
        } else {
            $total = $this->branchStockTotalSql($branchId, $alias);
        }

        if ($stockStatus === 'out_of_stock') {
            $query->whereRaw("({$total}) <= 0");
        } elseif (in_array($stockStatus, ['has_stock', 'available'], true)) {
            // Any positive qty (includes low stock).
            $query->whereRaw("({$total}) > 0");
        } elseif ($stockStatus === 'low_stock') {
            $query->whereRaw("({$total}) > 0")
                ->where('products.reorder_point', '>', 0)
                ->whereRaw("({$total}) <= products.reorder_point");
        } elseif ($stockStatus === 'in_stock') {
            $query->whereRaw("({$total}) > 0")
                ->where(function ($inner) use ($total) {
                    $inner->where('products.reorder_point', '<=', 0)
                        ->orWhereRaw("({$total}) > products.reorder_point");
                });
        }
    }

    /**
     * @param  Builder<Product>  $query
     */
    protected function queryHasJoin(Builder $query, string $alias): bool
    {
        $joins = $query->getQuery()->joins ?? [];

        foreach ($joins as $join) {
            if (is_string($join->table) && str_contains($join->table, $alias)) {
                return true;
            }
        }

        return false;
    }

    protected function activeReservedQty(string $productCode, int $branchId, string $location): float
    {
        $map = $this->activeReservedQtyMap([$productCode], $branchId);
        $location = $location === 'store' ? 'store' : 'shop';

        return (float) ($map[$productCode][$location] ?? 0);
    }

    /**
     * Attach reserved + sellable (on-hand − reserved) quantities per stock report row.
     *
     * Pass $scopeBranchIds to treat rows with no branch as aggregate rows spanning
     * those branches (all-branches reports).
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  list<int>|null  $scopeBranchIds
     * @return list<array<string, mixed>>
     */
    public function attachAvailabilityToRows(array $rows, ?array $scopeBranchIds = null): array
    {
        if ($rows === []) {
            return [];
        }

        $normalized = [];
        foreach ($rows as $row) {
            $normalized[] = is_array($row) ? $row : (array) $row;
        }

        $scopeBranchIds = $scopeBranchIds === null
            ? null
            : array_values(array_unique(array_filter(array_map('intval', $scopeBranchIds))));

        $reservedByBranch = [];
        $aggregatedReserved = [];
        if ($scopeBranchIds !== null) {
            $codes = array_map(static fn (array $row) => (string) ($row['product_code'] ?? ''), $normalized);
            $aggregatedReserved = $this->activeReservedQtyMapForBranches($codes, $scopeBranchIds);
        } else {
            $byBranch = [];
            foreach ($normalized as $row) {
                $branchId = (int) ($row['branch_id'] ?? 0);
                if ($branchId <= 0) {
                    continue;
                }
                $byBranch[$branchId][] = (string) ($row['product_code'] ?? '');
            }

            foreach ($byBranch as $branchId => $codes) {
                $reservedByBranch[$branchId] = $this->activeReservedQtyMap($codes, $branchId);
            }
        }

        foreach ($normalized as &$row) {
            $branchId = (int) ($row['branch_id'] ?? 0);
            $code = (string) ($row['product_code'] ?? '');
            $shop = (float) ($row['shop_quantity'] ?? $row['current_shop_stock'] ?? 0);
            $store = (float) ($row['store_quantity'] ?? $row['current_store_stock'] ?? 0);
            $reservedShop = $scopeBranchIds !== null
                ? (float) ($aggregatedReserved[$code]['shop'] ?? 0)
                : (float) ($reservedByBranch[$branchId][$code]['shop'] ?? 0);
            $reservedStore = $scopeBranchIds !== null
                ? (float) ($aggregatedReserved[$code]['store'] ?? 0)
                : (float) ($reservedByBranch[$branchId][$code]['store'] ?? 0);
            $availableShop = max(0, $shop - $reservedShop);
            $availableStore = max(0, $store - $reservedStore);

            $row['reserved_shop_quantity'] = $reservedShop;
            $row['reserved_store_quantity'] = $reservedStore;
            $row['available_shop_quantity'] = $availableShop;
            $row['available_store_quantity'] = $availableStore;
            $row['available_total_units'] = $availableShop + $availableStore;

            // Keep physical on-hand when report uses shop_quantity / store_quantity.
            if (array_key_exists('shop_quantity', $row) || array_key_exists('store_quantity', $row)) {
                $row['shop_quantity'] = $shop;
                $row['store_quantity'] = $store;
            }

            // Stock-chain style columns: expose available as the live "current" stock.
            if (array_key_exists('current_shop_stock', $row) || array_key_exists('current_store_stock', $row)) {
                $row['current_shop_on_hand'] = $shop;
                $row['current_store_on_hand'] = $store;
                $row['current_shop_stock'] = $availableShop;
                $row['current_store_stock'] = $availableStore;
            }
        }
        unset($row);

        return $normalized;
    }

    /**
     * Active (unreleased, unexpired) reserved qty by product code for a branch.
     *
     * @param  list<string>  $productCodes
     * @return array<string, array{shop: float, store: float}>
     */
    public function reservedQtyMapForCodes(array $productCodes, int $branchId): array
    {
        return $this->activeReservedQtyMap($productCodes, $branchId);
    }

    /**
     * @param  list<string>  $productCodes
     * @return array<string, array{shop: float, store: float}>
     */
    protected function activeReservedQtyMap(array $productCodes, int $branchId, bool $releaseExpired = true): array
    {
        return $this->activeReservedQtyMapForBranches($productCodes, [$branchId], $releaseExpired);
    }

    /**
     * Unreleased, unexpired holds that still belong to a live cart or sale.
     * Cancelled / expired / deleted orders must not keep blocking sellable qty.
     *
     * @param  \Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder  $query
     */
    public function constrainActiveReservations($query, ?string $alias = null): void
    {
        $col = static fn (string $name): string => $alias ? "{$alias}.{$name}" : $name;
        $saleIdColumn = $alias ? "{$alias}.sale_id" : 'stock_reservations.sale_id';

        $query->whereNull($col('released_at'))
            ->where(function ($inner) use ($col) {
                $inner->whereNull($col('expires_at'))
                    ->orWhere($col('expires_at'), '>', now());
            })
            ->where(function ($inner) use ($col, $saleIdColumn) {
                $inner->whereNull($col('sale_id'))
                    ->orWhereNotExists(function ($sub) use ($saleIdColumn) {
                        $sub->selectRaw('1')
                            ->from('sales')
                            ->whereColumn('sales.id', $saleIdColumn)
                            ->where(function ($dead) {
                                $dead->whereIn('sales.status', ['cancelled', 'expired'])
                                    ->orWhereNotNull('sales.deleted_at');
                            });
                    });
            });
    }

    /**
     * Active reserved qty by product, summed across the given branches.
     *
     * @param  list<string>  $productCodes
     * @param  list<int>  $branchIds
     * @return array<string, array{shop: float, store: float}>
     */
    protected function activeReservedQtyMapForBranches(array $productCodes, array $branchIds, bool $releaseExpired = true): array
    {
        $productCodes = array_values(array_unique(array_filter($productCodes)));
        $branchIds = array_values(array_unique(array_filter(array_map('intval', $branchIds))));
        if ($productCodes === [] || $branchIds === []) {
            return [];
        }

        // Stamp released_at on timed-out cart holds so live available updates immediately
        // (not only after the every-minute release job). Do NOT lock current_stock here —
        // catalogue / report list overlays can cover 100+ SKUs and row locks contended with
        // POS reserve/release. Available qty already excludes expired rows in the SELECT
        // below, so this UPDATE is a best-effort persistence side-effect only.
        if ($releaseExpired) {
            $codes = $productCodes;
            sort($codes);
            try {
                DB::table('stock_reservations')
                    ->whereIn('branch_id', $branchIds)
                    ->whereIn('product_code', $codes)
                    ->whereNull('released_at')
                    ->whereNotNull('expires_at')
                    ->where('expires_at', '<=', now())
                    ->update(['released_at' => now()]);
            } catch (\Throwable) {
                // Ignore transient write races; the aggregate SELECT still excludes expired holds.
            }
        }

        $reservationQuery = DB::table('stock_reservations')
            ->whereIn('branch_id', $branchIds)
            ->whereIn('product_code', $productCodes);
        $this->constrainActiveReservations($reservationQuery);
        $rows = $reservationQuery
            ->groupBy('product_code', 'stock_location')
            ->selectRaw('product_code, stock_location, COALESCE(SUM(quantity), 0) AS qty')
            ->get();

        $map = [];
        foreach ($rows as $row) {
            $code = (string) $row->product_code;
            if (! isset($map[$code])) {
                $map[$code] = ['shop' => 0.0, 'store' => 0.0];
            }
            $location = $row->stock_location === 'store' ? 'store' : 'shop';
            $map[$code][$location] = (float) $row->qty;
        }

        return $map;
    }
}
