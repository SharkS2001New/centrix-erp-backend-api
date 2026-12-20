<?php

namespace App\Services\Inventory;

use App\Models\CurrentStock;
use App\Models\Product;
use App\Models\SalesRepStockAllocation;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\Auth\UserPermissionService;
use App\Services\Catalog\ProductCatalogFilterService;
use App\Services\Erp\ErpContext;
use App\Services\Notifications\InAppNotificationService;
use Illuminate\Http\Request;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class SalesRepStockAllocationService
{
    public function __construct(protected ErpContext $erp) {}

    public function enabledFor(User $user): bool
    {
        return (bool) ($this->erp->gateForUser($user)->moduleSettings('sales')['sales_rep_stock_enabled'] ?? false);
    }

    public function assertEnabled(User $user): void
    {
        abort_unless($this->enabledFor($user), 404, 'Sales rep stock distribution is not enabled.');
    }

    public function isOrganizationAdmin(User $user): bool
    {
        return (bool) $user->is_admin;
    }

    public function canManageAllocations(User $user): bool
    {
        return $this->isOrganizationAdmin($user)
            || app(UserPermissionService::class)->hasPermission(
                $user,
                'inventory.manage',
                $this->erp->gateForUser($user),
                allowMobileCardOverride: false,
            );
    }

    public function canPerformIntermediaryAction(User $user, string $action): bool
    {
        if ($this->canManageAllocations($user)) {
            return true;
        }

        $permissionCode = match ($action) {
            'view' => 'intermediary_stock.intermediaries_card.view',
            'create' => 'intermediary_stock.intermediaries_card.create',
            'edit' => 'intermediary_stock.intermediaries_card.edit',
            default => null,
        };
        if ($permissionCode === null || ! $this->enabledFor($user)) {
            return false;
        }

        $allowedByExplicitPermission = app(UserPermissionService::class)->hasPermission(
            $user,
            $permissionCode,
            $this->erp->gateForUser($user),
        );
        if ($allowedByExplicitPermission) {
            return true;
        }

        return false;
    }

    /**
     * Organization admins and inventory managers sell from the unassigned pool
     * (physical − held). Intermediary-card permissions do not bypass allocations.
     */
    public function sellsFromUnassignedPool(User $user): bool
    {
        if ($this->isOrganizationAdmin($user) || (bool) $user->is_super_admin) {
            return true;
        }

        $gate = $this->erp->gateForUser($user);
        $usesOwnIntermediarySales = app(UserPermissionService::class)->hasPermission(
            $user,
            'intermediary_stock.my_intermediary_sales_card.view',
            $gate,
        );
        if ($usesOwnIntermediarySales) {
            return false;
        }

        return $this->canManageAllocations($user);
    }

    public function canSellOnBehalfOfRep(User $user): bool
    {
        $sales = $this->erp->gateForUser($user)->moduleSettings('sales');
        if (
            ! (bool) ($sales['sales_rep_stock_enabled'] ?? false)
            || (
                array_key_exists('sales_rep_stock_on_behalf_enabled', $sales)
                && $sales['sales_rep_stock_on_behalf_enabled'] !== null
                && ! filter_var(
                    $sales['sales_rep_stock_on_behalf_enabled'],
                    FILTER_VALIDATE_BOOLEAN,
                )
            )
        ) {
            return false;
        }

        return (bool) $user->is_admin
            || (bool) $user->is_super_admin
            || app(UserPermissionService::class)->hasPermission(
                $user,
                'sales.manage',
                $this->erp->gateForUser($user),
            );
    }

    public function assignedProductsOnlyEnabledFor(User $user): bool
    {
        if ($this->isOrganizationAdmin($user) || (bool) $user->is_super_admin) {
            return false;
        }

        $sales = $this->erp->gateForUser($user)->moduleSettings('sales');
        return (bool) ($sales['sales_rep_stock_enabled'] ?? false);
    }

    /**
     * Limit a catalogue query to products with a positive allocation to this rep.
     *
     * @param  Builder<Product>  $query
     */
    public function applyAssignedProductsOnlyFilter(
        Builder $query,
        User $user,
        ?int $branchId,
    ): void {
        if (! $this->assignedProductsOnlyEnabledFor($user)) {
            return;
        }

        $allocations = $this->activeAssignedProductAllocations($user, $branchId)
            ->selectRaw('1')
            ->whereRaw('BINARY assigned_stock.product_code = BINARY products.product_code');
        $query->whereExists($allocations);
    }

    public function hasActiveProductAllocation(
        User $user,
        string $productCode,
        ?int $branchId,
    ): bool {
        return $this->activeAssignedProductAllocations($user, $branchId)
            ->where('assigned_stock.product_code', $productCode)
            ->exists();
    }

    private function activeAssignedProductAllocations(
        User $user,
        ?int $branchId,
    ): QueryBuilder {
        return DB::table('sales_rep_stock_allocations as assigned_stock')
            ->where('assigned_stock.user_id', $user->id)
            ->where('assigned_stock.remaining_quantity', '>', 0)
            ->whereIn(
                'assigned_stock.branch_id',
                DB::table('branches')
                    ->where('organization_id', $user->organization_id)
                    ->select('id'),
            )
            ->when(
                $branchId !== null,
                fn (QueryBuilder $query) => $query->where('assigned_stock.branch_id', $branchId),
            );
    }

    public function allocate(
        User $actor,
        User $rep,
        int $branchId,
        string $productCode,
        string $location,
        float $quantity,
    ): SalesRepStockAllocation {
        if ($quantity <= 0) {
            throw new InvalidArgumentException('Allocation quantity must be greater than zero.');
        }
        $salesSettings = $this->erp->gateForUser($actor)->moduleSettings('sales');
        if (! in_array($location, StockLocationResolver::availableSaleLocations($salesSettings), true)) {
            throw new InvalidArgumentException("The {$location} stock location is not enabled for this organization.");
        }

        $allocation = DB::transaction(function () use ($actor, $rep, $branchId, $productCode, $location, $quantity) {
            $this->lockStock($branchId, $productCode);
            $this->assertAllocationTarget($actor, $rep, $branchId, $productCode);

            $allocation = $this->allocationQuery($branchId, $productCode, $location, (int) $rep->id)
                ->lockForUpdate()
                ->first();

            $unassigned = $this->unassignedQuantity($branchId, $productCode, $location);
            if ($quantity > $unassigned) {
                throw new InvalidArgumentException("Cannot allocate {$quantity}; unassigned stock is {$unassigned}.");
            }

            if (! $allocation) {
                $allocation = SalesRepStockAllocation::query()->create([
                    'organization_id' => (int) $actor->organization_id,
                    'branch_id' => $branchId,
                    'product_code' => $productCode,
                    'stock_location' => $location,
                    'user_id' => (int) $rep->id,
                    'remaining_quantity' => 0,
                ]);
            }

            $allocation->remaining_quantity = (float) $allocation->remaining_quantity + $quantity;
            $allocation->save();
            $this->recordMovement($allocation, 'allocation', $quantity, null, (int) $actor->id);

            return $allocation->refresh();
        }, 5);

        $this->notifyIntermediaryAllocated(
            $actor,
            $rep,
            $productCode,
            $location,
            $quantity,
        );

        return $allocation;
    }

    public function release(
        User $actor,
        SalesRepStockAllocation $allocation,
        float $quantity,
        ?string $reason = null,
        ?string $note = null,
    ): SalesRepStockAllocation {
        if ($quantity <= 0) {
            throw new InvalidArgumentException('Release quantity must be greater than zero.');
        }

        $locked = DB::transaction(function () use ($actor, $allocation, $quantity, $reason, $note) {
            $this->lockStock((int) $allocation->branch_id, (string) $allocation->product_code);
            $locked = SalesRepStockAllocation::query()->lockForUpdate()->findOrFail($allocation->id);
            $available = max(
                0,
                (float) $locked->remaining_quantity - $this->activeReservationQuantity(
                    (int) $locked->branch_id,
                    (string) $locked->product_code,
                    (string) $locked->stock_location,
                    (int) $locked->user_id,
                ),
            );

            if ($quantity > $available) {
                throw new InvalidArgumentException("Cannot release {$quantity}; unreserved allocation is {$available}.");
            }

            $locked->remaining_quantity = (float) $locked->remaining_quantity - $quantity;
            $locked->save();
            $this->recordMovement(
                $locked,
                'release',
                -$quantity,
                null,
                (int) $actor->id,
                $reason,
                $note,
            );

            return $locked->refresh();
        }, 5);

        // System releases without a user-facing reason (e.g. stock-take) stay silent.
        if (is_string($reason) && trim($reason) !== '') {
            $this->notifyIntermediaryReleased(
                $actor,
                $locked,
                $quantity,
                trim($reason),
                is_string($note) ? trim($note) : null,
            );
        }

        return $locked;
    }

    public function transferBetweenReps(
        User $actor,
        User $fromRep,
        User $toRep,
        int $branchId,
        string $productCode,
        string $location,
        float $quantity,
    ): SalesRepStockAllocation {
        if ($quantity <= 0) {
            throw new InvalidArgumentException('Transfer quantity must be greater than zero.');
        }
        if ((int) $fromRep->id === (int) $toRep->id) {
            throw new InvalidArgumentException('Choose two different sales reps.');
        }
        $salesSettings = $this->erp->gateForUser($actor)->moduleSettings('sales');
        if (! in_array($location, StockLocationResolver::availableSaleLocations($salesSettings), true)) {
            throw new InvalidArgumentException("The {$location} stock location is not enabled for this organization.");
        }

        return DB::transaction(function () use ($actor, $fromRep, $toRep, $branchId, $productCode, $location, $quantity) {
            $this->lockStock($branchId, $productCode);
            $this->assertAllocationTarget($actor, $fromRep, $branchId, $productCode);
            $this->assertAllocationTarget($actor, $toRep, $branchId, $productCode);

            $balances = SalesRepStockAllocation::query()
                ->where('branch_id', $branchId)
                ->where('product_code', $productCode)
                ->where('stock_location', $location)
                ->whereIn('user_id', [(int) $fromRep->id, (int) $toRep->id])
                ->orderBy('user_id')
                ->lockForUpdate()
                ->get()
                ->keyBy('user_id');
            $source = $balances->get((int) $fromRep->id);
            if (! $source) {
                throw new InvalidArgumentException('The source sales rep has no stock allocated for this product and location.');
            }
            $available = max(
                0,
                (float) $source->remaining_quantity - $this->activeReservationQuantity(
                    $branchId,
                    $productCode,
                    $location,
                    (int) $fromRep->id,
                ),
            );
            if ($quantity > $available) {
                throw new InvalidArgumentException("Cannot transfer {$quantity}; unreserved allocation is {$available}.");
            }

            $target = $balances->get((int) $toRep->id);
            if (! $target) {
                $target = SalesRepStockAllocation::query()->create([
                    'organization_id' => (int) $actor->organization_id,
                    'branch_id' => $branchId,
                    'product_code' => $productCode,
                    'stock_location' => $location,
                    'user_id' => (int) $toRep->id,
                    'remaining_quantity' => 0,
                ]);
            }

            $source->remaining_quantity = (float) $source->remaining_quantity - $quantity;
            $source->save();
            $target->remaining_quantity = (float) $target->remaining_quantity + $quantity;
            $target->save();
            $this->recordMovement($source, 'transfer_out', -$quantity, null, (int) $actor->id);
            $this->recordMovement($target, 'transfer_in', $quantity, null, (int) $actor->id);

            return $target->refresh();
        }, 5);
    }

    public function assertCanReserve(
        User $seller,
        int $branchId,
        string $productCode,
        string $location,
        float $quantity,
        ?int $saleId = null,
        ?int $allocatedUserId = null,
    ): void {
        if (! $this->enabledFor($seller)) {
            return;
        }

        $stockOwner = $seller;
        if ($allocatedUserId !== null && $allocatedUserId !== (int) $seller->id) {
            if (! $this->canSellOnBehalfOfRep($seller)) {
                throw new InvalidArgumentException('You cannot reserve stock allocated to another sales rep.');
            }
            $stockOwner = User::query()
                ->where('organization_id', (int) $seller->organization_id)
                ->find($allocatedUserId);
            if (! $stockOwner) {
                throw new InvalidArgumentException('The assigned sales rep could not be found.');
            }
        }

        $available = $this->saleAvailableQuantity($stockOwner, $branchId, $productCode, $location, $saleId);
        if ($quantity > $available) {
            throw new InvalidArgumentException("Cannot reserve {$quantity}; available {$available}.");
        }
    }

    public function assertCanConsume(
        User $seller,
        int $branchId,
        string $productCode,
        string $location,
        float $quantity,
        ?int $saleId = null,
    ): void {
        if (! $this->enabledFor($seller)) {
            return;
        }

        $available = $this->saleAvailableQuantity($seller, $branchId, $productCode, $location, $saleId);
        if ($quantity > $available) {
            throw new InvalidArgumentException("Insufficient allocated stock at {$location} for {$productCode}.");
        }
    }

    public function consume(
        User $seller,
        int $branchId,
        string $productCode,
        string $location,
        float $quantity,
        int $saleId,
        int $createdBy,
    ): void {
        if (! $this->enabledFor($seller) || $this->sellsFromUnassignedPool($seller)) {
            return;
        }

        $allocation = $this->allocationQuery($branchId, $productCode, $location, (int) $seller->id)
            ->lockForUpdate()
            ->first();
        if (! $allocation || (float) $allocation->remaining_quantity < $quantity) {
            throw new InvalidArgumentException("Insufficient allocated stock at {$location} for {$productCode}.");
        }

        $allocation->remaining_quantity = (float) $allocation->remaining_quantity - $quantity;
        $allocation->save();
        $this->recordMovement($allocation, 'sale_debit', -$quantity, $saleId, $createdBy);
    }

    public function restoreSaleQuantity(
        User $seller,
        int $branchId,
        string $productCode,
        string $location,
        float $quantity,
        int $saleId,
        int $createdBy,
    ): void {
        if (! $this->enabledFor($seller) || $this->sellsFromUnassignedPool($seller)) {
            return;
        }

        $allocation = $this->allocationQuery($branchId, $productCode, $location, (int) $seller->id)
            ->lockForUpdate()
            ->first();
        if (! $allocation) {
            return;
        }

        $allocation->remaining_quantity = (float) $allocation->remaining_quantity + $quantity;
        $allocation->save();
        $this->recordMovement($allocation, 'sale_reversal', $quantity, $saleId, $createdBy);
    }

    public function outstandingSaleQuantity(
        User $seller,
        int $branchId,
        string $productCode,
        string $location,
        int $saleId,
    ): float {
        if (! $this->enabledFor($seller) || $this->sellsFromUnassignedPool($seller)) {
            return 0.0;
        }

        $allocation = $this->allocationQuery($branchId, $productCode, $location, (int) $seller->id)
            ->first();
        if (! $allocation) {
            return 0.0;
        }

        $netQuantity = (float) DB::table('sales_rep_stock_allocation_movements')
            ->where('allocation_id', $allocation->id)
            ->where('sale_id', $saleId)
            ->whereIn('movement_type', ['sale_debit', 'sale_reversal'])
            ->sum('quantity_change');

        return max(0.0, -$netQuantity);
    }

    public function assertPhysicalStockCoversAllocations(
        int $organizationId,
        int $branchId,
        string $productCode,
        string $location,
        float $quantityAfter,
    ): void {
        $organization = \App\Models\Organization::query()->find($organizationId);
        if (! $organization
            || ! (bool) ($this->erp->gateForOrganization($organization)->moduleSettings('sales')['sales_rep_stock_enabled'] ?? false)) {
            return;
        }

        $allocated = (float) SalesRepStockAllocation::query()
            ->where('branch_id', $branchId)
            ->where('product_code', $productCode)
            ->where('stock_location', $location)
            ->sum('remaining_quantity');
        if ($quantityAfter + 0.0001 < $allocated) {
            throw new InvalidArgumentException(
                "Stock at {$location} for {$productCode} is allocated to sales reps and cannot be reduced below {$allocated}.",
            );
        }
    }

    public function restoreSaleConsumption(int $saleId, int $createdBy): void
    {
        $nets = DB::table('sales_rep_stock_allocation_movements')
            ->where('sale_id', $saleId)
            ->whereIn('movement_type', ['sale_debit', 'sale_reversal'])
            ->groupBy('allocation_id')
            ->selectRaw('allocation_id, SUM(quantity_change) AS net_quantity')
            ->get();

        foreach ($nets as $net) {
            $quantity = -(float) $net->net_quantity;
            if ($quantity <= 0.0001) {
                continue;
            }

            $allocation = SalesRepStockAllocation::query()
                ->lockForUpdate()
                ->find($net->allocation_id);
            if (! $allocation) {
                continue;
            }

            $allocation->remaining_quantity = (float) $allocation->remaining_quantity + $quantity;
            $allocation->save();
            $this->recordMovement($allocation, 'sale_reversal', $quantity, $saleId, $createdBy);
        }
    }

    /**
     * @param  list<string>  $productCodes
     * @return array<string, array<string, float>>
     */
    public function catalogBalances(User $user, ?int $branchId, array $productCodes): array
    {
        $codes = array_values(array_unique(array_filter(array_map('strval', $productCodes))));
        if ($codes === []) {
            return [];
        }
        $assignedProductsOnly = $this->assignedProductsOnlyEnabledFor($user);
        $usesUnassignedPool = ! $assignedProductsOnly && $this->sellsFromUnassignedPool($user);

        $branchIds = $branchId
            ? [$branchId]
            : DB::table('branches')
                ->where('organization_id', $user->organization_id)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
        if ($branchIds === []) {
            return [];
        }

        $allocations = SalesRepStockAllocation::query()
            ->whereIn('branch_id', $branchIds)
            ->whereIn('product_code', $codes)
            ->when(
                ! $usesUnassignedPool,
                fn (Builder $query) => $query->where('user_id', $user->id),
            )
            ->groupBy('product_code', 'stock_location')
            ->selectRaw('product_code, stock_location, SUM(remaining_quantity) AS quantity')
            ->get();

        $reserved = DB::table('stock_reservations as sr')
            ->whereIn('sr.branch_id', $branchIds)
            ->whereIn('sr.product_code', $codes)
            ->whereNull('sr.released_at')
            ->where(function ($query) {
                $query->whereNull('sr.expires_at')->orWhere('sr.expires_at', '>', now());
            })
            ->when(
                $usesUnassignedPool,
                fn ($query) => $query->join('users as reservation_users', 'reservation_users.id', '=', 'sr.reserved_by')
                    ->where(function ($unassigned) {
                        $unassigned->where('reservation_users.is_admin', true)
                            ->orWhereNotExists(function ($allocation) {
                                $allocation->selectRaw('1')
                                    ->from('sales_rep_stock_allocations as held_stock')
                                    ->whereColumn('held_stock.user_id', 'sr.reserved_by')
                                    ->whereColumn('held_stock.branch_id', 'sr.branch_id')
                                    ->whereRaw('BINARY held_stock.product_code = BINARY sr.product_code')
                                    ->whereRaw('BINARY held_stock.stock_location = BINARY sr.stock_location')
                                    ->where('held_stock.remaining_quantity', '>', 0);
                            });
                    }),
                fn ($query) => $query->where('sr.reserved_by', $user->id),
            )
            ->groupBy('sr.product_code', 'sr.stock_location')
            ->selectRaw('sr.product_code, sr.stock_location, SUM(sr.quantity) AS quantity')
            ->get();

        $result = [];
        foreach ($codes as $code) {
            $result[$code] = [
                'shop' => 0.0,
                'store' => 0.0,
                'shop_reserved' => 0.0,
                'store_reserved' => 0.0,
            ];
        }

        foreach ($allocations as $row) {
            $location = $row->stock_location === 'store' ? 'store' : 'shop';
            $key = $usesUnassignedPool ? $location.'_allocated' : $location;
            $result[$row->product_code][$key] = (float) $row->quantity;
        }
        foreach ($reserved as $row) {
            $location = $row->stock_location === 'store' ? 'store' : 'shop';
            $result[$row->product_code][$location.'_reserved'] = (float) $row->quantity;
        }

        return $result;
    }

    /**
     * Apply stock-status filtering using only this rep's allocated, unreserved stock.
     *
     * @param  Builder<Product>  $query
     */
    public function applyCatalogStockStatusFilter(
        Builder $query,
        User $user,
        ?int $branchId,
        ?string $location,
        string $stockStatus,
    ): void {
        if ($stockStatus === '') {
            return;
        }

        $branchIds = $branchId
            ? [$branchId]
            : DB::table('branches')
                ->where('organization_id', $user->organization_id)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
        if ($branchIds === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        $allocations = DB::table('sales_rep_stock_allocations')
            ->where('user_id', $user->id)
            ->whereIn('branch_id', $branchIds)
            ->groupBy('product_code')
            ->selectRaw(
                "product_code, SUM(CASE WHEN stock_location = 'shop' THEN remaining_quantity ELSE 0 END) AS shop_quantity, ".
                "SUM(CASE WHEN stock_location = 'store' THEN remaining_quantity ELSE 0 END) AS store_quantity",
            );
        $reservations = DB::table('stock_reservations')
            ->where('reserved_by', $user->id)
            ->whereIn('branch_id', $branchIds)
            ->whereNull('released_at')
            ->where(function ($builder) {
                $builder->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->groupBy('product_code')
            ->selectRaw(
                "product_code, SUM(CASE WHEN stock_location = 'shop' THEN quantity ELSE 0 END) AS reserved_shop, ".
                "SUM(CASE WHEN stock_location = 'store' THEN quantity ELSE 0 END) AS reserved_store",
            );

        $query
            ->leftJoinSub($allocations, 'rep_stock_filter_alloc', function ($join) {
                $join->whereRaw('BINARY rep_stock_filter_alloc.product_code = BINARY products.product_code');
            })
            ->leftJoinSub($reservations, 'rep_stock_filter_reserved', function ($join) {
                $join->whereRaw('BINARY rep_stock_filter_reserved.product_code = BINARY products.product_code');
            });

        $location = strtolower(trim((string) $location));
        $shop = 'GREATEST(0, COALESCE(rep_stock_filter_alloc.shop_quantity, 0) - COALESCE(rep_stock_filter_reserved.reserved_shop, 0))';
        $store = 'GREATEST(0, COALESCE(rep_stock_filter_alloc.store_quantity, 0) - COALESCE(rep_stock_filter_reserved.reserved_store, 0))';
        $total = match ($location) {
            'shop' => $shop,
            'store' => $store,
            default => "({$shop} + {$store})",
        };

        if ($stockStatus === 'out_of_stock') {
            $query->whereRaw("({$total}) <= 0");
        } elseif (in_array($stockStatus, ['has_stock', 'available'], true)) {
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
     * Limit sales catalogs to products the rep can sell from the configured stock location.
     *
     * @param  Builder<Product>  $query
     */
    public function applyConsumerStockFilter(
        Builder $query,
        User $user,
        ?int $branchId,
        string $channel,
        array $inventorySettings,
        array $salesSettings,
    ): void {
        $branchIds = $branchId
            ? [$branchId]
            : DB::table('branches')
                ->where('organization_id', $user->organization_id)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
        if ($branchIds === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        $allocations = DB::table('sales_rep_stock_allocations')
            ->where('user_id', $user->id)
            ->whereIn('branch_id', $branchIds)
            ->groupBy('product_code')
            ->selectRaw(
                "product_code, SUM(CASE WHEN stock_location = 'shop' THEN remaining_quantity ELSE 0 END) AS shop_quantity, ".
                "SUM(CASE WHEN stock_location = 'store' THEN remaining_quantity ELSE 0 END) AS store_quantity",
            );
        $reservations = DB::table('stock_reservations')
            ->where('reserved_by', $user->id)
            ->whereIn('branch_id', $branchIds)
            ->whereNull('released_at')
            ->where(function ($builder) {
                $builder->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->groupBy('product_code')
            ->selectRaw(
                "product_code, SUM(CASE WHEN stock_location = 'shop' THEN quantity ELSE 0 END) AS reserved_shop, ".
                "SUM(CASE WHEN stock_location = 'store' THEN quantity ELSE 0 END) AS reserved_store",
            );
        $query
            ->leftJoinSub($allocations, 'rep_consumer_alloc', function ($join) {
                $join->whereRaw('BINARY rep_consumer_alloc.product_code = BINARY products.product_code');
            })
            ->leftJoinSub($reservations, 'rep_consumer_reserved', function ($join) {
                $join->whereRaw('BINARY rep_consumer_reserved.product_code = BINARY products.product_code');
            });

        $shopAvailable = 'GREATEST(0, COALESCE(rep_consumer_alloc.shop_quantity, 0) - COALESCE(rep_consumer_reserved.reserved_shop, 0))';
        $storeAvailable = 'GREATEST(0, COALESCE(rep_consumer_alloc.store_quantity, 0) - COALESCE(rep_consumer_reserved.reserved_store, 0))';
        $splitStockEnabled = ! empty($salesSettings['retail_shop_wholesale_store_stock'])
            && in_array('store', StockLocationResolver::availableLocations($salesSettings), true);
        if ($splitStockEnabled) {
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
        $available = $location === 'store' ? $storeAvailable : $shopAvailable;
        $query->where(function (Builder $availableQuery) use ($available): void {
            $availableQuery->whereRaw('COALESCE(products.manage_stock, 1) = 0')
                ->orWhereRaw("({$available}) > 0");
        });
    }

    public function applyCatalogBalance(
        array $payload,
        array $balance,
        User $user,
        ?int $branchId,
    ): array {
        $assignedProductsOnly = $this->assignedProductsOnlyEnabledFor($user);
        $usesUnassignedPool = ! $assignedProductsOnly && $this->sellsFromUnassignedPool($user);
        if (! (bool) ($payload['manage_stock'] ?? true)) {
            if ($assignedProductsOnly || ! $this->sellsFromUnassignedPool($user)) {
                unset($payload['branch_stock']);
                foreach ([
                    'stock_in_shop',
                    'stock_in_store',
                    'stock_on_hand_shop',
                    'stock_on_hand_store',
                    'stock_available_shop',
                    'stock_available_store',
                ] as $field) {
                    if (array_key_exists($field, $payload)) {
                        $payload[$field] = 0;
                    }
                }
            }

            return $payload;
        }

        $shop = (float) ($balance['shop'] ?? 0);
        $store = (float) ($balance['store'] ?? 0);
        if ($usesUnassignedPool) {
            $shopAllocated = (float) ($balance['shop_allocated'] ?? 0);
            $storeAllocated = (float) ($balance['store_allocated'] ?? 0);
            $shopAvailable = max(0, (float) ($payload['stock_in_shop'] ?? 0) - $shopAllocated - (float) ($balance['shop_reserved'] ?? 0));
            $storeAvailable = max(0, (float) ($payload['stock_in_store'] ?? 0) - $storeAllocated - (float) ($balance['store_reserved'] ?? 0));
            $payload['stock_allocated_shop'] = $shopAllocated;
            $payload['stock_allocated_store'] = $storeAllocated;
            $payload['stock_available_shop'] = $shopAvailable;
            $payload['stock_available_store'] = $storeAvailable;
            if (is_array($payload['branch_stock'] ?? null)) {
                $payload['branch_stock']['shop_allocated'] = $shopAllocated;
                $payload['branch_stock']['store_allocated'] = $storeAllocated;
                $payload['branch_stock']['shop_unassigned'] = $shopAvailable;
                $payload['branch_stock']['store_unassigned'] = $storeAvailable;
            }

            return $payload;
        }

        $shopReserved = (float) ($balance['shop_reserved'] ?? 0);
        $storeReserved = (float) ($balance['store_reserved'] ?? 0);
        $payload['stock_in_shop'] = $shop;
        $payload['stock_in_store'] = $store;
        $payload['stock_on_hand_shop'] = $shop;
        $payload['stock_on_hand_store'] = $store;
        $payload['stock_reserved_shop'] = $shopReserved;
        $payload['stock_reserved_store'] = $storeReserved;
        $payload['stock_available_shop'] = max(0, $shop - $shopReserved);
        $payload['stock_available_store'] = max(0, $store - $storeReserved);
        $payload['stock_allocated_shop'] = $shop;
        $payload['stock_allocated_store'] = $store;
        $payload['rep_stock'] = [
            'branch_id' => $branchId,
            'shop_quantity' => $shop,
            'store_quantity' => $store,
            'shop_reserved' => $shopReserved,
            'store_reserved' => $storeReserved,
            'shop_available' => max(0, $shop - $shopReserved),
            'store_available' => max(0, $store - $storeReserved),
        ];
        unset($payload['branch_stock']);

        return $payload;
    }

    public function presentCurrentStock(
        CurrentStock $row,
        array $balance,
        User $user,
    ): array {
        if ($this->sellsFromUnassignedPool($user)) {
            return array_merge($row->toArray(), [
                'rep_allocated_shop' => (float) ($balance['shop_allocated'] ?? 0),
                'rep_allocated_store' => (float) ($balance['store_allocated'] ?? 0),
            ]);
        }

        return [
            'product_code' => $row->product_code,
            'branch_id' => (int) $row->branch_id,
            'shop_quantity' => (float) ($balance['shop'] ?? 0),
            'store_quantity' => (float) ($balance['store'] ?? 0),
        ];
    }

    /**
     * Return a low-stock report scoped to the logged-in rep's allocated quantities.
     *
     * @return array<string, mixed>
     */
    public function lowStockReport(
        User $user,
        Request $request,
        int $organizationId,
        ?int $branchId,
    ): array {
        $system = SystemSetting::query()
            ->where('organization_id', $organizationId)
            ->orderBy('id')
            ->first();
        $mode = $system?->stock_alert_mode ?? 'per_product';
        $globalThreshold = $system?->global_low_stock_threshold !== null
            ? (float) $system->global_low_stock_threshold
            : null;
        $perPage = min(200, max(1, (int) $request->input('per_page', 50)));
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
                'summary' => [
                    'row_count' => 0,
                    'out_of_stock_count' => 0,
                    'below_reorder_count' => 0,
                ],
            ];
        }

        $allocations = DB::table('sales_rep_stock_allocations')
            ->where('user_id', $user->id)
            ->whereIn('branch_id', $branchIds)
            ->groupBy('product_code')
            ->select([
                'product_code',
                DB::raw("SUM(CASE WHEN stock_location = 'shop' THEN remaining_quantity ELSE 0 END) as shop_quantity"),
                DB::raw("SUM(CASE WHEN stock_location = 'store' THEN remaining_quantity ELSE 0 END) as store_quantity"),
            ]);
        $reservations = DB::table('stock_reservations')
            ->where('reserved_by', $user->id)
            ->whereIn('branch_id', $branchIds)
            ->whereNull('released_at')
            ->where(function ($query) {
                $query->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->groupBy('product_code')
            ->select([
                'product_code',
                DB::raw("SUM(CASE WHEN stock_location = 'shop' THEN quantity ELSE 0 END) as reserved_shop"),
                DB::raw("SUM(CASE WHEN stock_location = 'store' THEN quantity ELSE 0 END) as reserved_store"),
            ]);

        $shopAvailableSql = 'GREATEST(0, COALESCE(allocated.shop_quantity, 0) - COALESCE(reserved.reserved_shop, 0))';
        $storeAvailableSql = 'GREATEST(0, COALESCE(allocated.store_quantity, 0) - COALESCE(reserved.reserved_store, 0))';
        $totalAvailableSql = "({$shopAvailableSql} + {$storeAvailableSql})";
        $query = DB::table('products as p')
            ->join('uoms as u', 'u.id', '=', 'p.unit_id')
            ->leftJoinSub($allocations, 'allocated', function ($join) {
                $join->whereRaw('BINARY allocated.product_code = BINARY p.product_code');
            })
            ->leftJoinSub($reservations, 'reserved', function ($join) {
                $join->whereRaw('BINARY reserved.product_code = BINARY p.product_code');
            })
            ->where('p.organization_id', $organizationId)
            ->where('p.manage_stock', true)
            ->whereNull('p.deleted_at')
            ->when(
                $request->filled('product_code'),
                fn ($builder) => $builder->where('p.product_code', $request->input('product_code')),
            )
            ->when(
                ($subcategoryId = ProductCatalogFilterService::resolveSubcategoryFilterId($request)) !== null,
                fn ($builder) => $builder->where('p.subcategory_id', $subcategoryId),
            )
            ->select([
                DB::raw(($branchId ?? 'NULL').' as branch_id'),
                'p.product_code',
                'p.product_name',
                'u.full_name as uom_name',
                'u.conversion_factor',
                'u.small_packaging_label',
                'u.middle_packaging_label',
                'u.middle_factor',
                'u.uom_type',
                'u.uses_small_packaging',
                DB::raw("{$shopAvailableSql} as shop_quantity"),
                DB::raw("{$storeAvailableSql} as store_quantity"),
                DB::raw("{$totalAvailableSql} as total_quantity"),
                'p.reorder_point',
                'p.low_stock_alert_enabled',
            ]);

        if ($search = trim((string) $request->input('q', ''))) {
            $query->where(function ($inner) use ($search) {
                $inner->where('p.product_code', 'like', "%{$search}%")
                    ->orWhere('p.product_name', 'like', "%{$search}%");
            });
        }

        $query->where(function ($outer) use ($mode, $globalThreshold, $totalAvailableSql) {
            $outer->whereRaw("{$totalAvailableSql} <= 0")
                ->orWhere(function ($inner) use ($mode, $globalThreshold, $totalAvailableSql) {
                    $inner->where('p.low_stock_alert_enabled', true)
                        ->where(function ($alerts) use ($mode, $globalThreshold, $totalAvailableSql) {
                            if (in_array($mode, ['per_product', 'both'], true)) {
                                $alerts->where(function ($condition) use ($totalAvailableSql) {
                                    $condition->where('p.reorder_point', '>', 0)
                                        ->whereRaw("{$totalAvailableSql} > 0")
                                        ->whereRaw("{$totalAvailableSql} <= p.reorder_point");
                                });
                            }
                            if (in_array($mode, ['global', 'both'], true) && $globalThreshold !== null) {
                                $alerts->orWhere(function ($condition) use ($totalAvailableSql, $globalThreshold) {
                                    $condition->whereRaw("{$totalAvailableSql} > 0")
                                        ->whereRaw("{$totalAvailableSql} <= ?", [$globalThreshold]);
                                });
                            }
                        });
                });
        });

        $belowReorderSql = match (true) {
            $mode === 'global' && $globalThreshold !== null =>
                "CASE WHEN {$totalAvailableSql} > 0 AND {$totalAvailableSql} <= ".(float) $globalThreshold.' THEN 1 ELSE 0 END',
            $mode === 'global' => '0',
            $mode === 'both' && $globalThreshold !== null =>
                "CASE WHEN {$totalAvailableSql} > 0 AND ((p.reorder_point > 0 AND {$totalAvailableSql} <= p.reorder_point) OR {$totalAvailableSql} <= ".(float) $globalThreshold.') THEN 1 ELSE 0 END',
            default => "CASE WHEN {$totalAvailableSql} > 0 AND p.reorder_point > 0 AND {$totalAvailableSql} <= p.reorder_point THEN 1 ELSE 0 END",
        };
        $summary = (clone $query)->reorder()->select([
            DB::raw('COUNT(*) as row_count'),
            DB::raw("SUM(CASE WHEN {$totalAvailableSql} <= 0 THEN 1 ELSE 0 END) as out_of_stock_count"),
            DB::raw("SUM({$belowReorderSql}) as below_reorder_count"),
        ])->first();

        $paginator = $query->orderBy('p.product_name')->paginate($perPage);
        $paginator->getCollection()->transform(function ($row) use ($globalThreshold, $mode) {
            $total = (float) ($row->total_quantity ?? 0);
            $reorder = (float) ($row->reorder_point ?? 0);
            $alerts = [];
            if ($total <= 0) {
                $alerts[] = 'out_of_stock';
            }
            if (in_array($mode, ['per_product', 'both'], true)
                && $reorder > 0
                && $total > 0
                && $total <= $reorder) {
                $alerts[] = 'reorder_point';
            }
            if (in_array($mode, ['global', 'both'], true)
                && $globalThreshold !== null
                && $total > 0
                && $total <= $globalThreshold) {
                $alerts[] = 'global_threshold';
            }

            return [
                'branch_id' => $row->branch_id === null ? null : (int) $row->branch_id,
                'product_code' => $row->product_code,
                'product_name' => $row->product_name,
                'uom_name' => $row->uom_name,
                'conversion_factor' => (float) ($row->conversion_factor ?? 1),
                'small_packaging_label' => $row->small_packaging_label,
                'middle_packaging_label' => $row->middle_packaging_label,
                'middle_factor' => $row->middle_factor !== null ? (float) $row->middle_factor : null,
                'uom_type' => $row->uom_type,
                'shop_quantity' => (float) $row->shop_quantity,
                'store_quantity' => (float) $row->store_quantity,
                'total_quantity' => $total,
                'total_base_units' => $total,
                'available_shop_quantity' => (float) $row->shop_quantity,
                'available_store_quantity' => (float) $row->store_quantity,
                'available_total_units' => $total,
                'reorder_point' => $reorder,
                'global_low_stock_threshold' => $globalThreshold,
                'stock_alert_mode' => $mode,
                'product_alert' => 'REORDER',
                'alert_reasons' => $alerts,
            ];
        });

        $payload = $paginator->toArray();
        $payload['summary'] = [
            'row_count' => (int) ($summary->row_count ?? 0),
            'out_of_stock_count' => (int) ($summary->out_of_stock_count ?? 0),
            'below_reorder_count' => (int) ($summary->below_reorder_count ?? 0),
        ];

        return $payload;
    }

    public function allocationQuery(int $branchId, string $productCode, string $location, int $userId): Builder
    {
        return SalesRepStockAllocation::query()
            ->where('branch_id', $branchId)
            ->where('product_code', $productCode)
            ->where('stock_location', $location)
            ->where('user_id', $userId);
    }

    protected function assertAllocationTarget(User $actor, User $rep, int $branchId, string $productCode): void
    {
        $branch = DB::table('branches')
            ->where('id', $branchId)
            ->where('organization_id', $actor->organization_id)
            ->exists();
        abort_unless($branch, 422, 'Branch must belong to your organization.');
        abort_unless((int) $rep->organization_id === (int) $actor->organization_id, 422, 'Sales rep must belong to your organization.');
        abort_if($rep->is_admin, 422, 'Stock can only be allocated to a non-admin user.');
        abort_if($rep->branch_id && (int) $rep->branch_id !== $branchId, 422, 'Sales rep is assigned to another branch.');

        $product = DB::table('products')
            ->where('organization_id', $actor->organization_id)
            ->where('product_code', $productCode)
            ->first(['manage_stock']);
        abort_unless($product, 422, 'Product does not belong to your organization.');
        abort_unless((bool) $product->manage_stock, 422, 'This product does not manage stock.');
        abort_if(! $rep->is_active, 422, 'Stock can only be allocated to an active sales rep.');
    }

    protected function saleAvailableQuantity(
        User $seller,
        int $branchId,
        string $productCode,
        string $location,
        ?int $excludeSaleId,
    ): float {
        if ($this->sellsFromUnassignedPool($seller)) {
            $onHand = $this->onHand($branchId, $productCode, $location);
            $allocated = (float) SalesRepStockAllocation::query()
                ->where('branch_id', $branchId)
                ->where('product_code', $productCode)
                ->where('stock_location', $location)
                ->sum('remaining_quantity');
            $reserved = $this->activeReservationQuantity(
                $branchId,
                $productCode,
                $location,
                null,
                $excludeSaleId,
                adminOnly: true,
            );

            return max(0, $onHand - $allocated - $reserved);
        }

        $balance = (float) ($this->allocationQuery($branchId, $productCode, $location, (int) $seller->id)
            ->value('remaining_quantity') ?? 0);
        $reserved = $this->activeReservationQuantity(
            $branchId,
            $productCode,
            $location,
            (int) $seller->id,
            $excludeSaleId,
        );

        return max(0, $balance - $reserved);
    }

    public function unassignedRemaining(int $branchId, string $productCode, string $location): float
    {
        return $this->unassignedQuantity($branchId, $productCode, $location);
    }

    protected function unassignedQuantity(int $branchId, string $productCode, string $location): float
    {
        $onHand = $this->onHand($branchId, $productCode, $location);
        $allocated = (float) SalesRepStockAllocation::query()
            ->where('branch_id', $branchId)
            ->where('product_code', $productCode)
            ->where('stock_location', $location)
            ->sum('remaining_quantity');
        $reserved = $this->activeReservationQuantity(
            $branchId,
            $productCode,
            $location,
            null,
            adminOnly: true,
        );

        return max(0, $onHand - $allocated - $reserved);
    }

    protected function activeReservationQuantity(
        int $branchId,
        string $productCode,
        string $location,
        ?int $userId = null,
        ?int $excludeSaleId = null,
        bool $adminOnly = false,
    ): float {
        $query = DB::table('stock_reservations as sr')
            ->where('sr.branch_id', $branchId)
            ->where('sr.product_code', $productCode)
            ->where('sr.stock_location', $location)
            ->whereNull('sr.released_at')
            ->where(function ($active) {
                $active->whereNull('sr.expires_at')->orWhere('sr.expires_at', '>', now());
            });

        if ($userId !== null) {
            $query->where('sr.reserved_by', $userId);
        }
        if ($excludeSaleId !== null) {
            $query->where(function ($sale) use ($excludeSaleId) {
                $sale->whereNull('sr.sale_id')->orWhere('sr.sale_id', '!=', $excludeSaleId);
            });
        }
        if ($adminOnly) {
            $query->join('users as reservation_users', 'reservation_users.id', '=', 'sr.reserved_by')
                ->where(function ($unassigned) {
                    $unassigned->where('reservation_users.is_admin', true)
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

        return (float) $query->sum('sr.quantity');
    }

    protected function onHand(int $branchId, string $productCode, string $location): float
    {
        $row = CurrentStock::query()
            ->where('branch_id', $branchId)
            ->where('product_code', $productCode)
            ->first();
        if (! $row) {
            return 0.0;
        }

        return (float) ($location === 'store' ? $row->store_quantity : $row->shop_quantity);
    }

    protected function lockStock(int $branchId, string $productCode): void
    {
        CurrentStock::query()
            ->where('branch_id', $branchId)
            ->where('product_code', $productCode)
            ->lockForUpdate()
            ->first();
    }

    protected function recordMovement(
        SalesRepStockAllocation $allocation,
        string $type,
        float $quantity,
        ?int $saleId,
        ?int $createdBy,
        ?string $returnReason = null,
        ?string $returnNote = null,
    ): void {
        DB::table('sales_rep_stock_allocation_movements')->insert([
            'allocation_id' => $allocation->id,
            'organization_id' => $allocation->organization_id,
            'branch_id' => $allocation->branch_id,
            'product_code' => $allocation->product_code,
            'stock_location' => $allocation->stock_location,
            'user_id' => $allocation->user_id,
            'movement_type' => $type,
            'quantity_change' => $quantity,
            'sale_id' => $saleId,
            'created_by' => $createdBy,
            'return_reason' => $returnReason,
            'return_note' => $returnNote,
            'created_at' => now(),
        ]);
    }

    protected function notifyIntermediaryAllocated(
        User $actor,
        User $rep,
        string $productCode,
        string $location,
        float $quantity,
    ): void {
        $actorId = (int) $actor->id;
        $repId = (int) $rep->id;
        $organizationId = (int) $actor->organization_id;

        DB::afterCommit(function () use ($actorId, $repId, $organizationId, $productCode, $location, $quantity): void {
            try {
                if ($actorId === $repId) {
                    return;
                }
                $actor = User::query()->find($actorId);
                $intermediary = User::query()
                    ->where('organization_id', $organizationId)
                    ->whereKey($repId)
                    ->first();
                if (! $actor || ! $intermediary) {
                    return;
                }

                app(InAppNotificationService::class)->createForUser($intermediary, [
                    'organization_id' => (int) $intermediary->organization_id,
                    'type' => 'rep_stock',
                    'severity' => 'default',
                    'title' => 'Stock allocated to you',
                    'message' => sprintf(
                        '%s allocated %s of %s (%s) to you.',
                        $this->actorDisplayName($actor),
                        $this->formatQuantity($quantity),
                        $this->productDisplayName($organizationId, $productCode),
                        $location === 'store' ? 'Store' : 'Shop',
                    ),
                    'action_url' => '/pos',
                    'created_by' => $actorId,
                ]);
            } catch (\Throwable $exception) {
                report($exception);
            }
        });
    }

    protected function notifyIntermediaryReleased(
        User $actor,
        SalesRepStockAllocation $allocation,
        float $quantity,
        string $reason,
        ?string $note,
    ): void {
        $actorId = (int) $actor->id;
        $intermediaryId = (int) $allocation->user_id;
        $organizationId = (int) $allocation->organization_id;
        $productCode = (string) $allocation->product_code;
        $location = (string) $allocation->stock_location;

        DB::afterCommit(function () use (
            $actorId,
            $intermediaryId,
            $organizationId,
            $productCode,
            $location,
            $quantity,
            $reason,
            $note,
        ): void {
            try {
                if ($actorId === $intermediaryId) {
                    return;
                }
                $actor = User::query()->find($actorId);
                $intermediary = User::query()
                    ->where('organization_id', $organizationId)
                    ->whereKey($intermediaryId)
                    ->first();
                if (! $actor || ! $intermediary) {
                    return;
                }

                $message = sprintf(
                    '%s released %s of %s (%s) from your held stock. Reason: %s.',
                    $this->actorDisplayName($actor),
                    $this->formatQuantity($quantity),
                    $this->productDisplayName($organizationId, $productCode),
                    $location === 'store' ? 'Store' : 'Shop',
                    $this->returnReasonLabel($reason),
                );
                if (is_string($note) && $note !== '') {
                    $message .= ' Note: '.$note;
                }

                app(InAppNotificationService::class)->createForUser($intermediary, [
                    'organization_id' => (int) $intermediary->organization_id,
                    'type' => 'rep_stock',
                    'severity' => 'default',
                    'title' => 'Stock released from you',
                    'message' => $message,
                    'action_url' => '/pos',
                    'created_by' => $actorId,
                ]);
            } catch (\Throwable $exception) {
                report($exception);
            }
        });
    }

    protected function actorDisplayName(User $actor): string
    {
        $name = trim((string) ($actor->full_name ?: $actor->username));

        return $name !== '' ? $name : 'Inventory';
    }

    protected function productDisplayName(int $organizationId, string $productCode): string
    {
        $name = Product::query()
            ->where('organization_id', $organizationId)
            ->where('product_code', $productCode)
            ->value('product_name');

        $name = is_string($name) ? trim($name) : '';

        return $name !== '' ? $name : $productCode;
    }

    protected function formatQuantity(float $quantity): string
    {
        $formatted = rtrim(rtrim(number_format($quantity, 3, '.', ''), '0'), '.');

        return $formatted === '' ? '0' : $formatted;
    }

    protected function returnReasonLabel(?string $reason): string
    {
        return match ($reason) {
            'wrong_item' => 'Wrong item',
            'excess_stock' => 'Excess stock',
            'intermediary_request' => 'Intermediary requested return',
            'other' => 'Other',
            default => $reason ? str_replace('_', ' ', $reason) : 'Not specified',
        };
    }
}
