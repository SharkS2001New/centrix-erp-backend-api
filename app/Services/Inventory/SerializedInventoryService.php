<?php

namespace App\Services\Inventory;

use App\Models\Branch;
use App\Models\CurrentStock;
use App\Models\Organization;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalesRepStockAllocation;
use App\Models\SerializedInventoryIdentifier;
use App\Models\SerializedInventoryMovement;
use App\Models\SerializedInventoryUnit;
use App\Models\StockTakeSession;
use App\Models\User;
use App\Services\Erp\CapabilityGate;
use Illuminate\Support\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class SerializedInventoryService
{
    public function normalizeImei(mixed $value, string $field = 'imei'): string
    {
        $raw = preg_replace('/[\s-]+/', '', trim((string) $value)) ?? '';
        if (! preg_match('/^\d{15}$/', $raw)) {
            throw ValidationException::withMessages([
                $field => ['IMEI must contain exactly 15 digits.'],
            ]);
        }

        return $raw;
    }

    /**
     * @param  list<array{imei: mixed, imei_2?: mixed, branch_id?: mixed, stock_location?: mixed, assigned_user_id?: mixed}>  $rows
     * @return list<array{imei: string, imei_2: ?string, branch_id?: int, stock_location?: string, assigned_user_id?: ?int}>
     */
    public function normalizeRows(array $rows): array
    {
        $normalized = [];
        $seen = [];
        foreach ($rows as $index => $row) {
            $imei = $this->normalizeImei($row['imei'] ?? '', "units.{$index}.imei");
            $imei2 = isset($row['imei_2']) && trim((string) $row['imei_2']) !== ''
                ? $this->normalizeImei($row['imei_2'], "units.{$index}.imei_2")
                : null;

            foreach (array_filter([$imei, $imei2]) as $identifier) {
                if (isset($seen[$identifier])) {
                    throw ValidationException::withMessages([
                        "units.{$index}.imei" => ['The same IMEI appears more than once in this request.'],
                    ]);
                }
                $seen[$identifier] = true;
            }

            $normalized[] = [
                'imei' => $imei,
                'imei_2' => $imei2,
                ...array_key_exists('branch_id', $row) ? ['branch_id' => (int) $row['branch_id']] : [],
                ...array_key_exists('stock_location', $row) ? ['stock_location' => (string) $row['stock_location']] : [],
                ...array_key_exists('assigned_user_id', $row)
                    ? ['assigned_user_id' => $row['assigned_user_id'] !== null && $row['assigned_user_id'] !== ''
                        ? (int) $row['assigned_user_id']
                        : null]
                    : [],
            ];
        }

        return $normalized;
    }

    /**
     * @param  list<array{imei: string, imei_2: ?string}>  $rows
     * @return Collection<int, SerializedInventoryUnit>
     */
    public function registerReceivedUnits(
        Product $product,
        int $branchId,
        string $location,
        array $rows,
        int $createdBy,
        string $referenceType,
        ?int $referenceId = null,
    ): Collection {
        $this->assertTrackedProduct($product);
        $this->assertBranchForProduct($product, $branchId);
        $this->assertLocationEnabledForOrganization((int) $product->organization_id, $location);

        return collect($rows)->map(function (array $row) use (
            $product,
            $branchId,
            $location,
            $createdBy,
            $referenceType,
            $referenceId,
        ) {
            $unit = SerializedInventoryUnit::query()->create([
                'organization_id' => (int) $product->organization_id,
                'product_code' => (string) $product->product_code,
                'branch_id' => $branchId,
                'stock_location' => $location,
                'status' => 'available',
                'created_by' => $createdBy,
            ]);
            $this->createIdentifiers($unit, $row);
            $this->recordMovement($unit, 'received', [
                'to_branch_id' => $branchId,
                'to_location' => $location,
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
                'created_by' => $createdBy,
            ]);

            return $unit->load('identifiers');
        });
    }

    /**
     * Resolve scanned identifiers to active devices for one stock-take line.
     *
     * @param  list<string>  $imeis
     * @return list<int>
     */
    public function resolveStockTakeImeis(
        Product $product,
        int $branchId,
        string $location,
        array $imeis,
    ): array {
        $this->assertTrackedProduct($product);
        $this->assertBranchForProduct($product, $branchId);
        $this->assertLocation($location);

        $normalized = [];
        foreach ($imeis as $index => $imei) {
            $normalized[] = $this->normalizeImei($imei, "counted_imeis.{$index}");
        }
        if (count($normalized) !== count(array_unique($normalized))) {
            throw ValidationException::withMessages([
                'counted_imeis' => ['A device IMEI can only be counted once.'],
            ]);
        }

        if ($normalized === []) {
            return [];
        }

        $identifiers = DB::table('serialized_inventory_identifiers as sii')
            ->join('serialized_inventory_units as siu', 'siu.id', '=', 'sii.unit_id')
            ->where('sii.organization_id', (int) $product->organization_id)
            ->whereIn('sii.normalized_imei', $normalized)
            ->orderBy('siu.id')
            ->lockForUpdate()
            ->get([
                'sii.normalized_imei',
                'siu.id as unit_id',
                'siu.product_code',
                'siu.branch_id',
                'siu.stock_location',
                'siu.status',
            ]);

        if ($identifiers->count() !== count($normalized)) {
            throw ValidationException::withMessages([
                'counted_imeis' => ['Unknown IMEIs must be entered through stock receiving before they can be counted.'],
            ]);
        }

        $unitIds = [];
        foreach ($identifiers as $identifier) {
            if ((string) $identifier->product_code !== (string) $product->product_code
                || (int) $identifier->branch_id !== $branchId
                || (string) $identifier->stock_location !== $location
                || ! in_array((string) $identifier->status, ['available', 'allocated'], true)) {
                throw ValidationException::withMessages([
                    'counted_imeis' => ['A scanned device is not active for this product, branch, and stock location.'],
                ]);
            }
            $unitIds[] = (int) $identifier->unit_id;
        }

        if (count($unitIds) !== count(array_unique($unitIds))) {
            throw ValidationException::withMessages([
                'counted_imeis' => ['Use only one IMEI identifier for each physical device.'],
            ]);
        }

        return $unitIds;
    }

    public function markStockTakeUnitUnaccounted(
        int $unitId,
        int $organizationId,
        StockTakeSession $session,
        User $actor,
        string $disposition,
    ): SerializedInventoryUnit {
        if (! in_array($disposition, ['lost', 'damaged'], true)) {
            throw new InvalidArgumentException('Stock take disposition must be lost or damaged.');
        }

        $unit = $this->lockUnits([$unitId], $organizationId)->sole();
        if ((int) $unit->branch_id !== (int) $session->branch_id
            || ! in_array($unit->status, ['available', 'allocated'], true)) {
            throw ValidationException::withMessages([
                'dispositions' => ['A missing device is no longer active at this branch. Refresh and recount stock.'],
            ]);
        }

        $fromUserId = $unit->assigned_user_id ? (int) $unit->assigned_user_id : null;
        if ($unit->status === 'allocated' && $fromUserId === null) {
            throw new InvalidArgumentException('An allocated device must have an assigned sales representative.');
        }
        if ($unit->status === 'allocated') {
            $allocation = SalesRepStockAllocation::query()
                ->where('organization_id', $organizationId)
                ->where('branch_id', $unit->branch_id)
                ->where('product_code', $unit->product_code)
                ->where('stock_location', $unit->stock_location)
                ->where('user_id', $fromUserId)
                ->first();
            if (! $allocation) {
                throw new InvalidArgumentException('The assigned device has no matching sales-rep stock allocation.');
            }
            app(SalesRepStockAllocationService::class)->release($actor, $allocation, 1);
        }

        $unit->update([
            'status' => $disposition,
            'assigned_user_id' => null,
        ]);
        $this->recordMovement($unit, $disposition, [
            'from_branch_id' => (int) $unit->branch_id,
            'from_location' => (string) $unit->stock_location,
            'from_user_id' => $fromUserId,
            'reference_type' => 'stock_take_session',
            'reference_id' => (int) $session->id,
            'created_by' => (int) $actor->id,
        ]);

        return $unit->fresh('identifiers');
    }

    /**
     * @param  list<array{imei: string, imei_2: ?string, branch_id: int, stock_location: string, assigned_user_id: ?int}>  $rows
     * @return Collection<int, SerializedInventoryUnit>
     */
    public function reconcileExistingStock(Product $product, User $actor, array $rows): Collection
    {
        $this->assertFeatureEnabledForOrganization((int) $product->organization_id);

        if ((bool) $product->track_imei) {
            throw ValidationException::withMessages([
                'product_code' => ['IMEI tracking is already enabled for this product.'],
            ]);
        }

        if (! $product->manage_stock || $product->sell_by_amount) {
            throw ValidationException::withMessages([
                'product_code' => ['IMEI tracking requires a stock-managed product sold as whole units.'],
            ]);
        }

        $availableLocations = $this->availableStockLocationsForOrganization((int) $product->organization_id);

        return DB::transaction(function () use ($product, $actor, $rows, $availableLocations) {
            $currentRows = CurrentStock::query()
                ->where('product_code', $product->product_code)
                ->whereIn(
                    'branch_id',
                    Branch::query()
                        ->where('organization_id', $product->organization_id)
                        ->select('id'),
                )
                ->get(['branch_id', 'shop_quantity', 'store_quantity']);
            $expectedStock = [];
            foreach ($currentRows as $current) {
                foreach (['shop' => 'shop_quantity', 'store' => 'store_quantity'] as $location => $column) {
                    $quantity = (float) $current->{$column};
                    $this->assertWholeQuantity($quantity, "stock.{$current->branch_id}.{$location}");
                    $expectedStock[$this->stockKey((int) $current->branch_id, $location)] = (int) round($quantity);
                }
            }

            $expectedAllocations = [];
            $allocations = SalesRepStockAllocation::query()
                ->where('organization_id', $product->organization_id)
                ->where('product_code', $product->product_code)
                ->get(['branch_id', 'stock_location', 'user_id', 'remaining_quantity']);
            foreach ($allocations as $allocation) {
                $quantity = (float) $allocation->remaining_quantity;
                $this->assertWholeQuantity(
                    $quantity,
                    "allocations.{$allocation->branch_id}.{$allocation->stock_location}.{$allocation->user_id}",
                );
                $key = $this->allocationKey(
                    (int) $allocation->branch_id,
                    (string) $allocation->stock_location,
                    (int) $allocation->user_id,
                );
                $expectedAllocations[$key] = (int) round($quantity);
            }

            $actualStock = [];
            $actualAllocations = [];
            $branchIds = [];
            $repIds = [];
            $repBranches = [];
            foreach ($rows as $row) {
                $branchId = (int) $row['branch_id'];
                $location = (string) $row['stock_location'];
                $assignedUserId = $row['assigned_user_id'] ?? null;
                $this->assertLocation($location);
                $this->assertLocationInAvailableLocations($location, $availableLocations);
                $branchIds[$branchId] = true;
                $stockKey = $this->stockKey($branchId, $location);
                $actualStock[$stockKey] = ($actualStock[$stockKey] ?? 0) + 1;
                if ($assignedUserId !== null) {
                    $repId = (int) $assignedUserId;
                    $repIds[$repId] = true;
                    $repBranches[$repId][$branchId] = true;
                    $allocationKey = $this->allocationKey($branchId, $location, $repId);
                    $actualAllocations[$allocationKey] = ($actualAllocations[$allocationKey] ?? 0) + 1;
                }
            }

            $this->assertBranchesBelongToOrganization(
                (int) $product->organization_id,
                array_map('intval', array_keys($branchIds)),
            );
            $this->assertUsersBelongToOrganization(
                (int) $product->organization_id,
                array_map('intval', array_keys($repIds)),
                $repBranches,
            );

            $stockKeys = array_unique(array_merge(array_keys($expectedStock), array_keys($actualStock)));
            foreach ($stockKeys as $key) {
                if (($expectedStock[$key] ?? 0) !== ($actualStock[$key] ?? 0)) {
                    throw ValidationException::withMessages([
                        'units' => ["Registered IMEI count does not match current stock for {$key}."],
                    ]);
                }

            }

            $allocationKeys = array_unique(array_merge(array_keys($expectedAllocations), array_keys($actualAllocations)));
            foreach ($allocationKeys as $key) {
                if (($expectedAllocations[$key] ?? 0) !== ($actualAllocations[$key] ?? 0)) {
                    throw ValidationException::withMessages([
                        'units' => ["Assigned IMEI count does not match sales-rep allocation for {$key}."],
                    ]);
                }
            }

            $created = collect($rows)->map(function (array $row) use ($product, $actor) {
                $unit = SerializedInventoryUnit::query()->create([
                    'organization_id' => (int) $product->organization_id,
                    'product_code' => (string) $product->product_code,
                    'branch_id' => (int) $row['branch_id'],
                    'stock_location' => (string) $row['stock_location'],
                    'status' => ($row['assigned_user_id'] ?? null) !== null ? 'allocated' : 'available',
                    'assigned_user_id' => $row['assigned_user_id'] ?? null,
                    'created_by' => (int) $actor->id,
                ]);
                $this->createIdentifiers($unit, $row);
                $this->recordMovement($unit, 'reconciled', [
                    'to_branch_id' => (int) $row['branch_id'],
                    'to_location' => (string) $row['stock_location'],
                    'to_user_id' => $row['assigned_user_id'] ?? null,
                    'reference_type' => 'stock_reconciliation',
                    'created_by' => (int) $actor->id,
                ]);

                return $unit->load('identifiers');
            });

            $product->forceFill(['track_imei' => true])->save();

            return $created;
        }, 5);
    }

    /**
     * @return Collection<int, SerializedInventoryUnit>
     */
    public function availableForUser(
        User $user,
        int $organizationId,
        int $branchId,
        string $productCode,
        string $location,
    ): Collection {
        $this->assertLocationEnabledForOrganization((int) $actor->organization_id, $location);
        $query = SerializedInventoryUnit::query()
            ->where('organization_id', $organizationId)
            ->where('branch_id', $branchId)
            ->where('product_code', $productCode)
            ->where('stock_location', $location)
            ->whereIn('status', ['available', 'allocated'])
            ->with('identifiers');

        if (! $user->is_admin) {
            $query->where('status', 'allocated')
                ->where('assigned_user_id', $user->id);
        }

        return $query->orderBy('id')->get();
    }

    public function assertSelectableForCart(
        Product $product,
        User $user,
        int $branchId,
        string $location,
        int $unitId,
        int $cartId,
    ): SerializedInventoryUnit {
        $this->assertTrackedProduct($product);
        $this->assertLocation($location);

        $unit = SerializedInventoryUnit::query()
            ->where('organization_id', $product->organization_id)
            ->where('product_code', $product->product_code)
            ->where('branch_id', $branchId)
            ->where('stock_location', $location)
            ->whereKey($unitId)
            ->whereIn('status', ['available', 'allocated'])
            ->with('identifiers')
            ->lockForUpdate()
            ->first();
        if (! $unit) {
            throw ValidationException::withMessages([
                'serial_unit_id' => ['The selected device is not available at this branch and stock location.'],
            ]);
        }

        if ($unit->assigned_user_id !== null && (int) $unit->assigned_user_id !== (int) $user->id) {
            throw ValidationException::withMessages([
                'serial_unit_id' => ['This device is assigned to another sales rep.'],
            ]);
        }
        if ($unit->assigned_user_id === null
            && ! $user->is_admin
            && app(SalesRepStockAllocationService::class)->enabledFor($user)) {
            throw ValidationException::withMessages([
                'serial_unit_id' => ['Transfer this device to your rep stock before selling it.'],
            ]);
        }
        if (DB::table('cart_lines')
            ->where('cart_id', $cartId)
            ->where('serial_unit_id', $unitId)
            ->exists()) {
            throw ValidationException::withMessages([
                'serial_unit_id' => ['This device is already in the cart.'],
            ]);
        }

        return $unit;
    }

    /**
     * @param  list<int>  $unitIds
     * @return Collection<int, SerializedInventoryUnit>
     */
    public function transferToRep(
        User $actor,
        User $rep,
        int $branchId,
        string $productCode,
        string $location,
        array $unitIds,
    ): Collection {
        $this->assertLocation($location);
        $ids = array_values(array_unique(array_map('intval', $unitIds)));
        if ($ids === [] || count($ids) !== count($unitIds)) {
            throw ValidationException::withMessages([
                'unit_ids' => ['Select one or more distinct devices.'],
            ]);
        }

        return DB::transaction(function () use ($actor, $rep, $branchId, $productCode, $location, $ids) {
            $units = $this->lockUnits($ids, (int) $actor->organization_id);
            $this->assertUnitsMatch($units, $branchId, $productCode, $location, ['available']);
            if ($units->contains(fn (SerializedInventoryUnit $unit) => $unit->assigned_user_id !== null)) {
                throw ValidationException::withMessages([
                    'unit_ids' => ['One or more selected devices are already assigned.'],
                ]);
            }

            app(SalesRepStockAllocationService::class)->allocate(
                $actor,
                $rep,
                $branchId,
                $productCode,
                $location,
                (float) $units->count(),
            );

            foreach ($units as $unit) {
                $unit->update([
                    'status' => 'allocated',
                    'assigned_user_id' => (int) $rep->id,
                ]);
                $this->recordMovement($unit, 'rep_transfer', [
                    'from_branch_id' => $branchId,
                    'to_branch_id' => $branchId,
                    'from_location' => $location,
                    'to_location' => $location,
                    'to_user_id' => (int) $rep->id,
                    'created_by' => (int) $actor->id,
                ]);
            }

            return $units->load('identifiers');
        }, 5);
    }

    /**
     * @param  list<int>  $unitIds
     * @return Collection<int, SerializedInventoryUnit>
     */
    public function releaseFromRep(User $actor, array $unitIds): Collection
    {
        $ids = array_values(array_unique(array_map('intval', $unitIds)));
        if ($ids === [] || count($ids) !== count($unitIds)) {
            throw ValidationException::withMessages([
                'unit_ids' => ['Select one or more distinct devices.'],
            ]);
        }

        return DB::transaction(function () use ($actor, $ids) {
            $units = $this->lockUnits($ids, (int) $actor->organization_id);
            foreach ($units->pluck('product_code')->unique() as $productCode) {
                $product = Product::query()
                    ->where('organization_id', $actor->organization_id)
                    ->where('product_code', $productCode)
                    ->first();
                if ($product?->track_imei) {
                    $this->assertTrackedProduct($product);
                }
            }
            if ($units->contains(fn (SerializedInventoryUnit $unit) => $unit->status !== 'allocated'
                || $unit->assigned_user_id === null)) {
                throw ValidationException::withMessages([
                    'unit_ids' => ['Only devices currently assigned to a sales rep can be released.'],
                ]);
            }

            foreach ($units->groupBy(fn (SerializedInventoryUnit $unit) => implode('|', [
                $unit->branch_id,
                $unit->product_code,
                $unit->stock_location,
                $unit->assigned_user_id,
            ])) as $group) {
                /** @var SerializedInventoryUnit $first */
                $first = $group->first();
                $allocation = SalesRepStockAllocation::query()
                    ->where('organization_id', $actor->organization_id)
                    ->where('branch_id', $first->branch_id)
                    ->where('product_code', $first->product_code)
                    ->where('stock_location', $first->stock_location)
                    ->where('user_id', $first->assigned_user_id)
                    ->firstOrFail();
                app(SalesRepStockAllocationService::class)->release(
                    $actor,
                    $allocation,
                    (float) $group->count(),
                );
            }

            foreach ($units as $unit) {
                $fromUserId = (int) $unit->assigned_user_id;
                $unit->update([
                    'status' => 'available',
                    'assigned_user_id' => null,
                ]);
                $this->recordMovement($unit, 'rep_release', [
                    'from_branch_id' => (int) $unit->branch_id,
                    'to_branch_id' => (int) $unit->branch_id,
                    'from_location' => (string) $unit->stock_location,
                    'to_location' => (string) $unit->stock_location,
                    'from_user_id' => $fromUserId,
                    'created_by' => (int) $actor->id,
                ]);
            }

            return $units->load('identifiers');
        }, 5);
    }

    public function reserveSaleUnits(Sale $sale, User $actor): void
    {
        $items = SaleItem::query()->where('sale_id', $sale->id)->orderBy('id')->get();
        $serialIds = [];
        foreach ($items as $item) {
            $product = Product::query()
                ->where('organization_id', $sale->organization_id)
                ->where('product_code', $item->product_code)
                ->first(['product_code', 'track_imei', 'manage_stock']);
            if (! $product || ! $product->track_imei) {
                if ($item->serial_unit_id !== null) {
                    throw ValidationException::withMessages([
                        'serial_unit_id' => ['A device can only be selected for an IMEI-tracked product.'],
                    ]);
                }
                continue;
            }
            $this->assertFeatureEnabledForOrganization((int) $sale->organization_id);

            if (! $product->manage_stock || abs((float) $item->quantity - 1.0) > 0.0001 || $item->mixture_group_id) {
                throw ValidationException::withMessages([
                    'serial_unit_id' => ['IMEI-tracked products must be sold as one whole device per sale line.'],
                ]);
            }
            if (! $item->serial_unit_id || isset($serialIds[(int) $item->serial_unit_id])) {
                throw ValidationException::withMessages([
                    'serial_unit_id' => ['Select a distinct IMEI-tracked device for each sale line.'],
                ]);
            }
            $serialIds[(int) $item->serial_unit_id] = true;

            $unit = SerializedInventoryUnit::query()
                ->where('organization_id', $sale->organization_id)
                ->whereKey($item->serial_unit_id)
                ->lockForUpdate()
                ->first();
            if (! $unit
                || $unit->product_code !== $item->product_code
                || (int) $unit->branch_id !== (int) $sale->branch_id
                || ! in_array($unit->status, ['available', 'allocated'], true)) {
                throw ValidationException::withMessages([
                    'serial_unit_id' => ['The selected device is no longer available for this sale. Refresh stock and choose another IMEI.'],
                ]);
            }

            if ($unit->assigned_user_id !== null && (int) $unit->assigned_user_id !== (int) ($sale->cashier_id ?? $actor->id)) {
                throw ValidationException::withMessages([
                    'serial_unit_id' => ['This device is assigned to another sales rep.'],
                ]);
            }
            if ($unit->assigned_user_id === null
                && ! $actor->is_admin
                && app(SalesRepStockAllocationService::class)->enabledFor($actor)) {
                throw ValidationException::withMessages([
                    'serial_unit_id' => ['Transfer this device to your rep stock before selling it.'],
                ]);
            }

            $unit->update([
                'status' => 'reserved',
                'sale_id' => (int) $sale->id,
                'sale_item_id' => (int) $item->id,
            ]);
            $this->recordMovement($unit, 'sale_reserved', [
                'from_branch_id' => (int) $unit->branch_id,
                'from_location' => (string) $unit->stock_location,
                'from_user_id' => $unit->assigned_user_id,
                'sale_id' => (int) $sale->id,
                'reference_type' => 'sale',
                'reference_id' => (int) $sale->id,
                'created_by' => (int) $actor->id,
            ]);
        }

    }

    public function markSaleUnitSold(SaleItem $item, Sale $sale, int $createdBy): ?SerializedInventoryUnit
    {
        if (! $item->serial_unit_id) {
            return null;
        }

        $unit = SerializedInventoryUnit::query()
            ->where('organization_id', $sale->organization_id)
            ->whereKey($item->serial_unit_id)
            ->lockForUpdate()
            ->first();
        if (! $unit
            || $unit->status !== 'reserved'
            || (int) $unit->sale_id !== (int) $sale->id
            || (int) $unit->sale_item_id !== (int) $item->id) {
            throw new InvalidArgumentException('The selected IMEI is not reserved for this sale.');
        }

        $unit->update(['status' => 'sold']);
        $this->recordMovement($unit, 'sale', [
            'from_branch_id' => (int) $unit->branch_id,
            'from_location' => (string) $unit->stock_location,
            'from_user_id' => $unit->assigned_user_id,
            'sale_id' => (int) $sale->id,
            'reference_type' => 'sale',
            'reference_id' => (int) $sale->id,
            'created_by' => $createdBy,
        ]);

        return $unit;
    }

    public function restoreSaleUnits(Sale $sale, int $createdBy): void
    {
        $units = SerializedInventoryUnit::query()
            ->where('organization_id', $sale->organization_id)
            ->where('sale_id', $sale->id)
            ->whereIn('status', ['reserved', 'sold'])
            ->lockForUpdate()
            ->get();

        foreach ($units as $unit) {
            $unit->update([
                'status' => $unit->assigned_user_id !== null ? 'allocated' : 'available',
                'sale_id' => null,
                'sale_item_id' => null,
            ]);
            $this->recordMovement($unit, 'sale_reversal', [
                'to_branch_id' => (int) $unit->branch_id,
                'to_location' => (string) $unit->stock_location,
                'to_user_id' => $unit->assigned_user_id,
                'sale_id' => (int) $sale->id,
                'reference_type' => 'sale_reversal',
                'reference_id' => (int) $sale->id,
                'created_by' => $createdBy,
            ]);
        }
    }

    public function restoreReturnedUnit(SaleItem $item, Sale $sale, int $createdBy): void
    {
        if (! $item->serial_unit_id) {
            return;
        }

        $unit = SerializedInventoryUnit::query()
            ->where('organization_id', $sale->organization_id)
            ->whereKey($item->serial_unit_id)
            ->lockForUpdate()
            ->first();
        if (! $unit || $unit->status !== 'sold' || (int) $unit->sale_id !== (int) $sale->id) {
            throw ValidationException::withMessages([
                'sale_item_id' => ['The device for this sale line is no longer returnable to stock.'],
            ]);
        }

        $unit->update([
            'status' => $unit->assigned_user_id !== null ? 'allocated' : 'available',
            'sale_id' => null,
            'sale_item_id' => null,
        ]);
        if ($unit->assigned_user_id !== null) {
            $rep = User::query()
                ->where('organization_id', $sale->organization_id)
                ->find((int) $unit->assigned_user_id);
            if ($rep && ! $rep->is_admin) {
                app(SalesRepStockAllocationService::class)->restoreSaleQuantity(
                    $rep,
                    (int) $unit->branch_id,
                    (string) $unit->product_code,
                    (string) $unit->stock_location,
                    1,
                    (int) $sale->id,
                    $createdBy,
                );
            }
        }
        $this->recordMovement($unit, 'customer_return', [
            'to_branch_id' => (int) $unit->branch_id,
            'to_location' => (string) $unit->stock_location,
            'to_user_id' => $unit->assigned_user_id,
            'sale_id' => (int) $sale->id,
            'reference_type' => 'customer_return',
            'created_by' => $createdBy,
        ]);
    }

    public function revertReturnedUnit(SaleItem $item, Sale $sale, int $createdBy): void
    {
        if (! $item->serial_unit_id) {
            return;
        }

        $unit = SerializedInventoryUnit::query()
            ->where('organization_id', $sale->organization_id)
            ->whereKey($item->serial_unit_id)
            ->lockForUpdate()
            ->first();
        if (! $unit
            || ! in_array($unit->status, ['available', 'allocated'], true)
            || (int) $unit->branch_id !== (int) $sale->branch_id) {
            throw ValidationException::withMessages([
                'sale_item_id' => ['The returned device can no longer be removed from stock.'],
            ]);
        }

        $unit->update([
            'status' => 'sold',
            'sale_id' => (int) $sale->id,
            'sale_item_id' => (int) $item->id,
        ]);
        if ($unit->assigned_user_id !== null) {
            $rep = User::query()
                ->where('organization_id', $sale->organization_id)
                ->find((int) $unit->assigned_user_id);
            if ($rep && ! $rep->is_admin) {
                app(SalesRepStockAllocationService::class)->consume(
                    $rep,
                    (int) $unit->branch_id,
                    (string) $unit->product_code,
                    (string) $unit->stock_location,
                    1,
                    (int) $sale->id,
                    $createdBy,
                );
            }
        }
        $this->recordMovement($unit, 'return_reversal', [
            'from_branch_id' => (int) $unit->branch_id,
            'from_location' => (string) $unit->stock_location,
            'from_user_id' => $unit->assigned_user_id,
            'sale_id' => (int) $sale->id,
            'reference_type' => 'customer_return_reversal',
            'created_by' => $createdBy,
        ]);
    }

    /** @param  list<int>  $ids */
    public function lockUnits(array $ids, int $organizationId): Collection
    {
        $units = SerializedInventoryUnit::query()
            ->where('organization_id', $organizationId)
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
        if ($units->count() !== count($ids)) {
            throw ValidationException::withMessages([
                'unit_ids' => ['One or more selected devices do not belong to this organization.'],
            ]);
        }

        return $units;
    }

    /**
     * Ensure every ledger movement for an IMEI-managed SKU is tied to the exact
     * physical units in that movement.
     *
     * @param  array<string, mixed>  $data
     */
    public function assertLedgerMovement(array $data, int $organizationId): void
    {
        $this->assertFeatureEnabledForOrganization($organizationId);

        $change = (float) ($data['quantity_change'] ?? 0);
        $ids = array_values(array_unique(array_map('intval', $data['serial_unit_ids'] ?? [])));
        if (abs($change - round($change)) > 0.0001 || count($ids) !== (int) round(abs($change)) || $ids === []) {
            throw new InvalidArgumentException(
                'IMEI-tracked stock movements require one selected device per whole unit. Use the serialized stock workflow.',
            );
        }

        $units = $this->lockUnits($ids, $organizationId);
        foreach ($units as $unit) {
            if ($unit->product_code !== (string) $data['product_code']
                || (int) $unit->branch_id !== (int) $data['branch_id']
                || $unit->stock_location !== (string) ($data['stock_location'] ?? 'shop')) {
                throw new InvalidArgumentException(
                    'The selected IMEI does not match the product, branch, and stock location being moved.',
                );
            }
        }

        $referenceType = (string) ($data['reference_type'] ?? '');
        $referenceId = (int) ($data['reference_id'] ?? 0);
        $transactionType = strtoupper((string) ($data['transaction_type'] ?? ''));
        if (in_array($referenceType, ['stock_receipt', 'opening_balance'], true)
            && $change > 0
            && $units->every(static fn (SerializedInventoryUnit $unit): bool => $unit->status === 'available')) {
            return;
        }
        if ($referenceType === 'sale'
            && $change < 0
            && $units->every(static fn (SerializedInventoryUnit $unit): bool => $unit->status === 'sold'
                && (int) $unit->sale_id === $referenceId)) {
            return;
        }
        if ($referenceType === 'sale_cancel'
            && $change > 0
            && $units->every(static fn (SerializedInventoryUnit $unit): bool => $unit->status === 'sold'
                && (int) $unit->sale_id === $referenceId)) {
            return;
        }
        if ($referenceType === 'customer_return'
            && $change > 0
            && $units->every(static fn (SerializedInventoryUnit $unit): bool => in_array($unit->status, ['available', 'allocated'], true)
                && $unit->sale_id === null)) {
            return;
        }
        if ($referenceType === 'customer_return_reversal'
            && $change < 0
            && $transactionType === 'RETURN'
            && $units->every(static fn (SerializedInventoryUnit $unit): bool => $unit->status === 'sold')) {
            return;
        }
        if ($referenceType === 'stock_take_session'
            && $change < 0
            && $transactionType === 'STOCK_TAKE'
            && $units->every(static fn (SerializedInventoryUnit $unit): bool => in_array(
                $unit->status,
                ['lost', 'damaged'],
                true,
            ))
            && $units->every(static fn (SerializedInventoryUnit $unit): bool => SerializedInventoryMovement::query()
                ->where('organization_id', $organizationId)
                ->where('unit_id', $unit->id)
                ->where('movement_type', $unit->status)
                ->where('reference_type', $referenceType)
                ->where('reference_id', $referenceId)
                ->exists())) {
            return;
        }

        throw new InvalidArgumentException(
            'This stock operation is not available for IMEI-tracked products. Use a serialized inventory workflow.',
        );
    }

    /**
     * @param  Collection<int, SerializedInventoryUnit>  $units
     * @param  list<string>  $statuses
     */
    protected function assertUnitsMatch(
        Collection $units,
        int $branchId,
        string $productCode,
        string $location,
        array $statuses,
    ): void {
        foreach ($units as $unit) {
            if ((int) $unit->branch_id !== $branchId
                || $unit->product_code !== $productCode
                || $unit->stock_location !== $location
                || ! in_array($unit->status, $statuses, true)) {
                throw ValidationException::withMessages([
                    'unit_ids' => ['One or more selected devices are not available at this branch and location.'],
                ]);
            }
        }
    }

    public function assertTrackedProduct(Product $product): void
    {
        $this->assertFeatureEnabledForOrganization((int) $product->organization_id);

        if (! $product->track_imei || ! $product->manage_stock || $product->sell_by_amount) {
            throw ValidationException::withMessages([
                'product_code' => ['This product is not configured for whole-unit IMEI tracking.'],
            ]);
        }
    }

    protected function assertFeatureEnabledForOrganization(int $organizationId): void
    {
        $organization = Organization::query()->find($organizationId);
        if (! $organization || ! app(CapabilityGate::class)
            ->forOrganization($organization)
            ->serializedInventoryEnabled()) {
            throw ValidationException::withMessages([
                'track_imei' => ['IMEI tracking is not enabled for this organization. Ask a Platform Admin to enable serialized inventory.'],
            ]);
        }
    }

    protected function assertBranchForProduct(Product $product, int $branchId): void
    {
        if (! Branch::query()
            ->whereKey($branchId)
            ->where('organization_id', $product->organization_id)
            ->exists()) {
            throw ValidationException::withMessages([
                'branch_id' => ['The selected branch does not belong to this organization.'],
            ]);
        }
    }

    protected function assertBranchesBelongToOrganization(int $organizationId, array $branchIds): void
    {
        if ($branchIds === []) {
            $branchIds = Branch::query()
                ->where('organization_id', $organizationId)
                ->pluck('id')
                ->map(static fn ($id) => (int) $id)
                ->all();
        }

        $count = Branch::query()
            ->where('organization_id', $organizationId)
            ->whereIn('id', $branchIds)
            ->count();
        if ($count !== count($branchIds)) {
            throw ValidationException::withMessages([
                'units' => ['One or more selected branches do not belong to this organization.'],
            ]);
        }
    }

    /**
     * @param  array<int, array<int, true>>  $repBranches
     */
    protected function assertUsersBelongToOrganization(int $organizationId, array $userIds, array $repBranches): void
    {
        if ($userIds === []) {
            return;
        }

        $users = User::query()
            ->where('organization_id', $organizationId)
            ->whereIn('id', $userIds)
            ->get(['id', 'branch_id']);
        if ($users->count() !== count($userIds)) {
            throw ValidationException::withMessages([
                'units' => ['One or more assigned sales reps do not belong to this organization.'],
            ]);
        }
        foreach ($users as $user) {
            $assignedBranches = array_map('intval', array_keys($repBranches[(int) $user->id] ?? []));
            if ($user->branch_id !== null
                && collect($assignedBranches)->contains(
                    static fn (int $branchId): bool => $branchId !== (int) $user->branch_id,
                )) {
                throw ValidationException::withMessages([
                    'units' => ['An assigned sales rep is not scoped to the device branch.'],
                ]);
            }
        }
    }

    protected function assertWholeQuantity(float $quantity, string $field): void
    {
        if ($quantity < 0 || abs($quantity - round($quantity)) > 0.0001) {
            throw ValidationException::withMessages([
                $field => ['IMEI-tracked stock must contain a whole number of devices.'],
            ]);
        }
    }

    protected function assertLocation(string $location): void
    {
        if (! in_array($location, ['shop', 'store'], true)) {
            throw ValidationException::withMessages([
                'stock_location' => ['Choose either Shop or Store.'],
            ]);
        }
    }

    /**
     * @return list<string>
     */
    protected function availableStockLocationsForOrganization(int $organizationId): array
    {
        $organization = Organization::query()->findOrFail($organizationId);
        if (($organization->deployment_profile ?? '') === 'small_shop') {
            return ['shop'];
        }

        $storedSales = is_array($organization->module_settings['sales'] ?? null)
            ? $organization->module_settings['sales']
            : [];
        $sales = array_merge(config('erp.module_settings_defaults.sales', []), $storedSales);

        return StockLocationResolver::availableLocations($sales);
    }

    protected function assertLocationEnabledForOrganization(int $organizationId, string $location): void
    {
        $this->assertLocation($location);
        $this->assertLocationInAvailableLocations(
            $location,
            $this->availableStockLocationsForOrganization($organizationId),
        );
    }

    /**
     * @param  list<string>  $availableLocations
     */
    protected function assertLocationInAvailableLocations(string $location, array $availableLocations): void
    {
        if (! in_array($location, $availableLocations, true)) {
            throw ValidationException::withMessages([
                'stock_location' => [ucfirst($location).' stock is not enabled for this organization.'],
            ]);
        }
    }

    protected function createIdentifiers(SerializedInventoryUnit $unit, array $row): void
    {
        try {
            foreach ([1 => 'imei', 2 => 'imei_2'] as $slot => $key) {
                $imei = $row[$key] ?? null;
                if ($imei === null || $imei === '') {
                    continue;
                }
                $normalized = $this->normalizeImei($imei, $key);
                SerializedInventoryIdentifier::query()->create([
                    'organization_id' => (int) $unit->organization_id,
                    'unit_id' => (int) $unit->id,
                    'slot' => $slot,
                    'imei' => $normalized,
                    'normalized_imei' => $normalized,
                ]);
            }
        } catch (UniqueConstraintViolationException $exception) {
            throw ValidationException::withMessages([
                'imei' => ['This IMEI is already registered in the organization.'],
            ]);
        }
    }

    protected function recordMovement(
        SerializedInventoryUnit $unit,
        string $type,
        array $attributes,
    ): void {
        SerializedInventoryMovement::query()->create([
            'organization_id' => (int) $unit->organization_id,
            'unit_id' => (int) $unit->id,
            'movement_type' => $type,
            ...$attributes,
        ]);
    }

    protected function stockKey(int $branchId, string $location): string
    {
        return "{$branchId}|{$location}";
    }

    protected function allocationKey(int $branchId, string $location, int $userId): string
    {
        return "{$branchId}|{$location}|{$userId}";
    }
}
