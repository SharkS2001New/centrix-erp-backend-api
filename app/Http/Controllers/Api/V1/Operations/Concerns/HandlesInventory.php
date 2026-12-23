<?php

namespace App\Http\Controllers\Api\V1\Operations\Concerns;

use App\Models\CurrentStock;
use App\Models\InventoryTransaction;
use App\Models\Product;
use App\Models\ProductServiceComponent;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockReservation;
use App\Models\User;
use App\Models\SystemSetting;
use App\Services\Inventory\ProductStockDenormService;
use App\Services\Inventory\SaleStockLocationResolver;
use App\Services\Inventory\StockValuationService;
use App\Support\OrganizationIdResolver;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Shared stock ledger + reservation helpers for operations controllers.
 */
trait HandlesInventory
{
    /** @var array<int, bool> */
    protected array $allowBelowStockCache = [];

    /** @var array<string, bool> */
    protected array $trackImeiCache = [];

    protected function normalizeStockLocation(string $location): string
    {
        return strtolower(trim($location)) === 'store' ? 'store' : 'shop';
    }

    protected function stockOnHand(string $productCode, int $branchId, string $location = 'shop'): float
    {
        $row = CurrentStock::where('product_code', $productCode)
            ->where('branch_id', $branchId)
            ->first();

        if (! $row) {
            return 0.0;
        }

        return $this->normalizeStockLocation($location) === 'store'
            ? (float) $row->store_quantity
            : (float) $row->shop_quantity;
    }

    protected function stockReserved(string $productCode, int $branchId, string $location = 'shop'): float
    {
        return (float) $this->activeStockReservationQuery()
            ->where('product_code', $productCode)
            ->where('branch_id', $branchId)
            ->where('stock_location', $location)
            ->sum('quantity');
    }

    protected function stockNetAvailable(string $productCode, int $branchId, string $location = 'shop'): float
    {
        return max(0, $this->stockOnHand($productCode, $branchId, $location)
            - $this->stockReserved($productCode, $branchId, $location));
    }

    protected function organizationAllowsBelowStock(?int $organizationId): bool
    {
        if (! $organizationId) {
            return false;
        }

        if (array_key_exists($organizationId, $this->allowBelowStockCache)) {
            return $this->allowBelowStockCache[$organizationId];
        }

        $system = SystemSetting::query()
            ->where('organization_id', $organizationId)
            ->orderBy('id')
            ->first();

        return $this->allowBelowStockCache[$organizationId] = (bool) ($system?->allow_below_stock ?? false);
    }

    protected function postStockLedger(array $data, bool $allowBelowStock = false): InventoryTransaction
    {
        $branchId = (int) $data['branch_id'];
        $productCode = (string) $data['product_code'];
        $location = $this->normalizeStockLocation((string) ($data['stock_location'] ?? 'shop'));
        $change = (float) $data['quantity_change'];

        if ($change == 0.0) {
            throw new InvalidArgumentException('quantity_change cannot be zero.');
        }

        $organizationId = (int) ($data['organization_id']
            ?? OrganizationIdResolver::requireForBranch($branchId));
        $run = function () use (
            $data,
            $branchId,
            $productCode,
            $location,
            $change,
            $allowBelowStock,
            $organizationId,
        ) {
            // Match reserveStock lock order so concurrent checkout/reserve paths
            // do not deadlock on current_stock vs inventory_transactions (MySQL 1213).
            $this->lockCurrentStockForUpdate($productCode, $branchId);

            $before = $this->stockOnHand($productCode, $branchId, $location);
            $after = $before + $change;
            $otherBefore = $this->stockOnHand(
                $productCode,
                $branchId,
                $location === 'store' ? 'shop' : 'store',
            );

            // Only block stock-out deductions. Restocks / returns (positive changes) must always
            // be allowed — even when on-hand is already negative from prior below-stock sales.
            if (! $allowBelowStock && $change < 0 && $after < -0.0001) {
                throw new InvalidArgumentException("Insufficient stock at {$location} for {$productCode}.");
            }

            $trackImei = $this->trackImeiCache[$organizationId.'|'.$productCode]
                ??= (bool) Product::query()
                    ->where('organization_id', $organizationId)
                    ->where('product_code', $productCode)
                    ->value('track_imei');
            if ($trackImei) {
                app(\App\Services\Inventory\SerializedInventoryService::class)
                    ->assertLedgerMovement($data, $organizationId);
            } elseif (! empty($data['serial_unit_ids'])) {
                throw new InvalidArgumentException('IMEI devices cannot be used with an untracked product.');
            }
            $referenceType = (string) ($data['reference_type'] ?? '');
            $referenceId = (int) ($data['reference_id'] ?? 0);
            $repStock = app(\App\Services\Inventory\SalesRepStockAllocationService::class);
            $saleId = in_array($referenceType, ['sale', 'sale_line_edit', 'dispatch_trip'], true)
                ? $referenceId
                : (int) ($data['sale_id'] ?? 0);
            $sale = $saleId > 0
                ? Sale::query()->where('organization_id', $organizationId)->find($saleId)
                : null;
            $seller = $sale ? $this->stockOwnerForLedger($sale, $data, $organizationId) : null;
            $fulfillFromUnassigned = $sale
                && is_array($sale->fulfillment_meta)
                && ! empty($sale->fulfillment_meta['fulfill_from_unassigned']);
            $isSaleMovement = in_array($referenceType, ['sale', 'sale_line_edit', 'dispatch_trip'], true);
            $isCustomerReturn = in_array($referenceType, ['customer_return', 'return'], true);
            $isCustomerReturnReversal = $referenceType === 'customer_return_reversal';
            $hasSerializedUnits = ! empty($data['serial_unit_ids']);

            if ($change < 0 && $seller && $sale && $isSaleMovement && ! $fulfillFromUnassigned) {
                $repStock->assertCanConsume(
                    $seller,
                    $branchId,
                    $productCode,
                    (string) $location,
                    abs($change),
                    (int) $sale->id,
                );
                $repStock->consume(
                    $seller,
                    $branchId,
                    $productCode,
                    (string) $location,
                    abs($change),
                    (int) $sale->id,
                    (int) ($data['created_by'] ?? 0),
                );
            } elseif (
                $change < 0
                && $seller
                && $sale
                && $isCustomerReturnReversal
                && ! $fulfillFromUnassigned
                && ! $hasSerializedUnits
            ) {
                $repStock->consume(
                    $seller,
                    $branchId,
                    $productCode,
                    (string) $location,
                    abs($change),
                    (int) $sale->id,
                    (int) ($data['created_by'] ?? 0),
                );
            } elseif (
                $change > 0
                && $seller
                && $sale
                && ($referenceType === 'sale_line_edit' || $isCustomerReturn)
                && ! $fulfillFromUnassigned
                && ! ($isCustomerReturn && $hasSerializedUnits)
            ) {
                $outstandingSaleQuantity = $isCustomerReturn
                    ? $repStock->outstandingSaleQuantity(
                        $seller,
                        $branchId,
                        $productCode,
                        (string) $location,
                        (int) $sale->id,
                    )
                    : null;
                if ($outstandingSaleQuantity !== null && $outstandingSaleQuantity > 0.0001) {
                    if ($change - $outstandingSaleQuantity > 0.0001) {
                        throw new InvalidArgumentException(
                            "Returned quantity exceeds the allocated quantity sold for {$productCode}.",
                        );
                    }
                }

                if ($outstandingSaleQuantity === null || $outstandingSaleQuantity > 0.0001) {
                    $repStock->restoreSaleQuantity(
                        $seller,
                        $branchId,
                        $productCode,
                        (string) $location,
                        $change,
                        (int) $sale->id,
                        (int) ($data['created_by'] ?? 0),
                    );
                }
            }

            if ($change < 0) {
                $repStock->assertPhysicalStockCoversAllocations(
                    $organizationId,
                    $branchId,
                    $productCode,
                    (string) $location,
                    $after,
                );
            }

            $txn = InventoryTransaction::create([
                'organization_id' => $organizationId,
                'branch_id' => $branchId,
                'product_code' => $productCode,
                'stock_location' => $location,
                'transaction_type' => $data['transaction_type'],
                'reference_type' => $data['reference_type'] ?? null,
                'reference_id' => $data['reference_id'] ?? null,
                'quantity_change' => $change,
                'quantity_before' => $before,
                'quantity_after' => $after,
                'unit_cost' => $data['unit_cost'] ?? null,
                'notes' => $data['notes'] ?? null,
                'created_by' => $data['created_by'],
            ]);

            app(\App\Services\Inventory\StockReceiptLotService::class)->apply($txn, $data);

            // Keep current_stock in lockstep with quantity_after even when the DB
            // trigger is missing (schema expects trg_sync_stock AFTER INSERT).
            // Then pin the chosen location to that balance and put the other
            // location back if the trigger wrote the movement onto the wrong column.
            $this->applyLedgerBalanceToCurrentStock($productCode, $branchId, (string) $location, $after);
            $this->alignStockLocationBalance(
                $productCode,
                $branchId,
                (string) $location,
                $after,
                $otherBefore,
            );

            return $txn;
        };

        // Avoid savepoint overhead when already inside checkout/transfer transaction.
        if (DB::transactionLevel() > 0) {
            return $run();
        }

        return $this->runInventoryDeadlockSafe($run);
    }

    protected function syncProductStockTotals(string $productCode, int $branchId): void
    {
        app(ProductStockDenormService::class)->syncFromCurrentStock($productCode, $branchId);
    }

    /** @param  array<string, mixed>  $data */
    protected function stockOwnerForLedger(Sale $sale, array $data, int $organizationId): ?User
    {
        $cashierId = (int) ($sale->cashier_id ?? 0);
        if ($cashierId > 0) {
            $cashier = User::query()
                ->where('organization_id', $organizationId)
                ->find($cashierId);
            if ($cashier) {
                return $cashier;
            }
        }

        $creatorId = (int) ($data['created_by'] ?? 0);

        return $creatorId > 0
            ? User::query()->where('organization_id', $organizationId)->find($creatorId)
            : null;
    }

    /**
     * Mirror inventory_transactions.quantity_after onto current_stock for the location.
     * Safe to call alongside trg_sync_stock — both write the same absolute balance.
     */
    protected function applyLedgerBalanceToCurrentStock(
        string $productCode,
        int $branchId,
        string $location,
        float $quantityAfter,
    ): void {
        $location = $this->normalizeStockLocation($location);
        $column = $location === 'store' ? 'store_quantity' : 'shop_quantity';

        $updated = CurrentStock::query()
            ->where('product_code', $productCode)
            ->where('branch_id', $branchId)
            ->update([
                $column => $quantityAfter,
                'last_updated' => now(),
            ]);

        if ($updated > 0) {
            return;
        }

        try {
            CurrentStock::query()->insert([
                'product_code' => $productCode,
                'branch_id' => $branchId,
                'shop_quantity' => $location === 'shop' ? $quantityAfter : 0,
                'store_quantity' => $location === 'store' ? $quantityAfter : 0,
            ]);
        } catch (QueryException) {
            CurrentStock::query()
                ->where('product_code', $productCode)
                ->where('branch_id', $branchId)
                ->update([
                    $column => $quantityAfter,
                    'last_updated' => now(),
                ]);
        }
    }

    /**
     * Stock take / receive / adjust must leave the chosen location at $expected
     * and must not move the other location. Corrects a ledger trigger that
     * applied the movement to shop when the count was for store, or the reverse.
     */
    protected function alignStockLocationBalance(
        string $productCode,
        int $branchId,
        string $location,
        float $expected,
        float $otherLocationBefore,
    ): void {
        $location = $this->normalizeStockLocation($location);
        $expected = round($expected, 4);
        $otherLocationBefore = round($otherLocationBefore, 4);
        $shop = $location === 'shop' ? $expected : $otherLocationBefore;
        $store = $location === 'store' ? $expected : $otherLocationBefore;

        $exists = CurrentStock::query()
            ->where('product_code', $productCode)
            ->where('branch_id', $branchId)
            ->exists();

        if ($exists) {
            // Affected-row count is 0 when the balances are already correct.
            // That must not fall through to an insert of the same primary key.
            CurrentStock::query()
                ->where('product_code', $productCode)
                ->where('branch_id', $branchId)
                ->update([
                    'shop_quantity' => $shop,
                    'store_quantity' => $store,
                    'last_updated' => now(),
                ]);
            $this->syncProductStockTotals($productCode, $branchId);

            return;
        }

        try {
            CurrentStock::query()->insert([
                'product_code' => $productCode,
                'branch_id' => $branchId,
                'shop_quantity' => $shop,
                'store_quantity' => $store,
            ]);
        } catch (QueryException) {
            CurrentStock::query()
                ->where('product_code', $productCode)
                ->where('branch_id', $branchId)
                ->update([
                    'shop_quantity' => $shop,
                    'store_quantity' => $store,
                    'last_updated' => now(),
                ]);
        }
        $this->syncProductStockTotals($productCode, $branchId);
    }

    /**
     * Set one location to an absolute quantity and copy both locations onto
     * the product catalogue. Does not rewrite the other location.
     */
    protected function pinStockLocationQuantity(
        string $productCode,
        int $branchId,
        string $location,
        float $expected,
    ): void {
        $location = $this->normalizeStockLocation($location);
        $column = $location === 'store' ? 'store_quantity' : 'shop_quantity';
        $expected = round($expected, 4);

        $this->lockCurrentStockForUpdate($productCode, $branchId);
        $exists = CurrentStock::query()
            ->where('product_code', $productCode)
            ->where('branch_id', $branchId)
            ->exists();

        if ($exists) {
            CurrentStock::query()
                ->where('product_code', $productCode)
                ->where('branch_id', $branchId)
                ->update([
                    $column => $expected,
                    'last_updated' => now(),
                ]);
        } else {
            CurrentStock::query()->insert([
                'product_code' => $productCode,
                'branch_id' => $branchId,
                'shop_quantity' => $location === 'shop' ? $expected : 0,
                'store_quantity' => $location === 'store' ? $expected : 0,
            ]);
        }

        $this->syncProductStockTotals($productCode, $branchId);
    }

    protected function reverseSaleStockDeductions(Sale $sale, User $user): void
    {
        $allowBelowStock = $this->organizationAllowsBelowStock($user->organization_id);
        // Net every ledger movement for this sale (original deduct, dispatch, line edits,
        // and prior cancel returns) so cancel/restore posts the exact inverse once.
        $txns = InventoryTransaction::query()
            ->where('reference_id', $sale->id)
            ->whereIn('reference_type', ['sale', 'dispatch_trip', 'sale_line_edit', 'sale_cancel'])
            ->get();

        /** @var array<string, array{branch_id: int, product_code: string, stock_location: string, net: float, unit_cost: mixed}> $nets */
        $nets = [];
        foreach ($txns as $txn) {
            $key = (int) $txn->branch_id
                .'|'.(string) $txn->product_code
                .'|'.(string) $txn->stock_location;
            if (! isset($nets[$key])) {
                $nets[$key] = [
                    'branch_id' => (int) $txn->branch_id,
                    'product_code' => (string) $txn->product_code,
                    'stock_location' => (string) $txn->stock_location,
                    'net' => 0.0,
                    'unit_cost' => $txn->unit_cost,
                ];
            }
            $nets[$key]['net'] += (float) $txn->quantity_change;
            if ($nets[$key]['unit_cost'] === null && $txn->unit_cost !== null) {
                $nets[$key]['unit_cost'] = $txn->unit_cost;
            }
        }

        foreach ($nets as $row) {
            $net = (float) $row['net'];
            if (abs($net) < 0.0001) {
                continue;
            }
            $product = $this->orgProduct(
                (int) $user->organization_id,
                (string) $row['product_code'],
            );
            if ($product && ! $product->manage_stock) {
                continue;
            }

            $ledgerData = [
                'branch_id' => $row['branch_id'],
                'product_code' => $row['product_code'],
                'stock_location' => $row['stock_location'],
                'transaction_type' => 'RETURN',
                'reference_type' => 'sale_cancel',
                'reference_id' => $sale->id,
                // Inverse of the net movement left on this sale.
                'quantity_change' => -$net,
                'unit_cost' => $row['unit_cost'],
                'notes' => 'Sale restored to cart for editing',
                'created_by' => $user->id,
                'lot_source_sale_id' => $net < 0 ? (int) $sale->id : null,
            ];
            if ($product?->track_imei) {
                $serialIds = DB::table('serialized_inventory_units')
                    ->where('organization_id', $user->organization_id)
                    ->where('product_code', $row['product_code'])
                    ->where('branch_id', $row['branch_id'])
                    ->where('stock_location', $row['stock_location'])
                    ->where('sale_id', $sale->id)
                    ->where('status', 'sold')
                    ->orderBy('id')
                    ->pluck('id')
                    ->map(static fn ($id) => (int) $id)
                    ->all();
                if (count($serialIds) !== (int) round(abs($net))) {
                    throw new InvalidArgumentException(
                        'The sale cannot be restored because serialized unit history does not match the stock ledger.',
                    );
                }
                $ledgerData['serial_unit_ids'] = $serialIds;
            }

            $this->postStockLedger($ledgerData, $allowBelowStock);
        }

        app(\App\Services\Inventory\SalesRepStockAllocationService::class)
            ->restoreSaleConsumption((int) $sale->id, (int) $user->id);
        $sale->stock_balanced = 0;
    }

    protected function saleStockLocation(string $channel, array $settings = []): string
    {
        return match ($channel) {
            'backend', 'mobile', 'whatsapp' => $settings['default_distribution_sale_location'] ?? 'store',
            default => $settings['default_pos_sale_location'] ?? 'shop',
        };
    }

    protected function saleLineStockLocation(
        string $channel,
        array $inventorySettings,
        array $salesSettings,
        bool $stockAsRetail,
    ): string {
        return SaleStockLocationResolver::forRouteFlag(
            $channel,
            $inventorySettings,
            $salesSettings,
            $stockAsRetail,
        );
    }

    protected function resolveSaleLineStockLocation(
        string $channel,
        array $inventorySettings,
        array $salesSettings,
        Product $product,
        bool $onWholesaleRetailFlag,
    ): string {
        return SaleStockLocationResolver::forLine(
            $channel,
            $inventorySettings,
            $salesSettings,
            $product,
            $onWholesaleRetailFlag,
        );
    }

    /** Whether a line deducts from shop (retail) vs store (wholesale) when per-line routing is on. */
    protected function stockRouteAsRetail(Product $product, bool $onWholesaleRetailFlag, array $salesSettings): bool
    {
        return SaleStockLocationResolver::stockRouteAsRetail($product, $onWholesaleRetailFlag, $salesSettings);
    }

    protected function saleTransactionType(string $channel): string
    {
        return match ($channel) {
            'pos' => 'POS_SALE',
            'mobile' => 'MOBILE_SALE',
            'backend', 'whatsapp' => 'BACKEND_SALE',
            default => 'POS_SALE',
        };
    }

    protected function reserveStock(
        int $branchId,
        string $productCode,
        float $quantity,
        string $location,
        int $userId,
        ?int $cartId = null,
        bool $allowBelowStock = false,
        ?int $cartLineId = null,
        ?\Illuminate\Support\Carbon $expiresAt = null,
        ?int $saleId = null,
        ?int $allocatedUserId = null,
        ?string $reservationPurpose = null,
    ): ?StockReservation {
        $run = function () use (
            $branchId,
            $productCode,
            $quantity,
            $location,
            $userId,
            $cartId,
            $allowBelowStock,
            $cartLineId,
            $expiresAt,
            $saleId,
            $allocatedUserId,
            $reservationPurpose,
        ): ?StockReservation {
            $cartLineId = $this->resolveExistingCartLineId($cartLineId);
            // Delivery orders are saved without holding anyone's stock. The
            // deduction happens later, from unassigned shop stock, when processed.
            if (request()->boolean('delivery_order')) {
                return null;
            }

            $product = Product::query()
                ->where('organization_id', OrganizationIdResolver::requireForBranch($branchId))
                ->where('product_code', $productCode)
                ->first(['manage_stock']);
            if ($product && ! $product->manage_stock) {
                return null;
            }

            // Serialize reserves for the same SKU/branch so concurrent POS line adds
            // do not deadlock on stock_reservations index gap locks (MySQL 1213).
            $this->lockCurrentStockForUpdate($productCode, $branchId);

            if (! $allowBelowStock) {
                $this->releaseExpiredReservations($cartId, $productCode);
                $available = $this->stockNetAvailable($productCode, $branchId, $location);
                if ($quantity > $available) {
                    throw new InvalidArgumentException(
                        "Cannot reserve {$quantity}; available {$available}."
                    );
                }
            }

            $seller = User::query()->find($userId);
            if ($seller) {
                app(\App\Services\Inventory\SalesRepStockAllocationService::class)
                    ->assertCanReserve(
                        $seller,
                        $branchId,
                        $productCode,
                        $location,
                        $quantity,
                        $saleId,
                        $allocatedUserId,
                    );
            }

            return StockReservation::create([
                'organization_id' => OrganizationIdResolver::requireForBranch($branchId),
                'branch_id' => $branchId,
                'product_code' => $productCode,
                'stock_location' => $location,
                'quantity' => $quantity,
                'cart_id' => $cartId,
                'cart_line_id' => $cartLineId,
                'sale_id' => $saleId,
                'reserved_by' => $userId,
                'expires_at' => $saleId ? null : ($expiresAt ?? $this->reservationExpiresAt($userId)),
                'reservation_purpose' => $reservationPurpose,
            ]);
        };

        // Nested callers (checkout / replace-lines) own the outer transaction + retry.
        if (DB::transactionLevel() > 0) {
            return $run();
        }

        return $this->runInventoryDeadlockSafe($run);
    }

    /** Ignore stale line ids (deleted cart line) — keep cart-level reservation instead of FK 500. */
    protected function resolveExistingCartLineId(?int $cartLineId): ?int
    {
        if ($cartLineId === null || $cartLineId <= 0) {
            return null;
        }

        return \App\Models\CartLine::query()->whereKey($cartLineId)->exists()
            ? $cartLineId
            : null;
    }

    /**
     * Take an exclusive row lock on current_stock so reservation check+insert
     * for one product/branch cannot interleave with another request.
     */
    protected function lockCurrentStockForUpdate(string $productCode, int $branchId): void
    {
        $row = CurrentStock::query()
            ->where('product_code', $productCode)
            ->where('branch_id', $branchId)
            ->lockForUpdate()
            ->first();

        if ($row) {
            return;
        }

        try {
            CurrentStock::query()->insert([
                'product_code' => $productCode,
                'branch_id' => $branchId,
                'shop_quantity' => 0,
                'store_quantity' => 0,
            ]);
        } catch (QueryException) {
            // Concurrent insert of the zero row — re-lock below.
        }

        CurrentStock::query()
            ->where('product_code', $productCode)
            ->where('branch_id', $branchId)
            ->lockForUpdate()
            ->first();
    }

    protected function reservationExpiresAtForUser(
        User $user,
        array $inventorySettings,
        ?string $channel = null,
    ): ?\Illuminate\Support\Carbon {
        $ttl = $this->cartReservationTtlMinutes($inventorySettings, $channel);

        return $ttl > 0 ? now()->addMinutes($ttl) : null;
    }

    protected function reservationExpiresAt(int $userId, ?string $channel = null): ?\Illuminate\Support\Carbon
    {
        $user = User::query()->find($userId);
        if (! $user) {
            return null;
        }

        $ttl = $this->cartReservationTtlMinutes(
            app(\App\Services\Erp\ErpContext::class)->gateForUser($user)->moduleSettings('inventory'),
            $channel,
        );

        return $ttl > 0 ? now()->addMinutes($ttl) : null;
    }

    /**
     * POS carts stay short-lived (≤15m). Mobile field sales often take longer to build
     * an order — expired holds force a slow per-SKU re-reserve at checkout.
     */
    protected function cartReservationTtlMinutes(array $inventorySettings, ?string $channel = null): int
    {
        $channel = strtolower(trim((string) $channel));
        if ($channel === 'mobile') {
            if (array_key_exists('mobile_cart_reservation_ttl_minutes', $inventorySettings)) {
                return min(480, max(0, (int) $inventorySettings['mobile_cart_reservation_ttl_minutes']));
            }

            return min(
                480,
                max(0, (int) config(
                    'erp.module_settings_defaults.inventory.mobile_cart_reservation_ttl_minutes',
                    30,
                )),
            );
        }

        if (array_key_exists('cart_reservation_ttl_minutes', $inventorySettings)) {
            return min(15, max(0, (int) $inventorySettings['cart_reservation_ttl_minutes']));
        }

        return min(15, max(0, (int) config('erp.module_settings_defaults.inventory.cart_reservation_ttl_minutes', 15)));
    }

    /**
     * Push expiry forward for every active hold on this cart (mobile long-running carts).
     */
    protected function refreshCartReservationExpiries(int $cartId, ?\Illuminate\Support\Carbon $expiresAt): void
    {
        if ($cartId <= 0 || $expiresAt === null) {
            return;
        }

        StockReservation::query()
            ->where('cart_id', $cartId)
            ->whereNull('released_at')
            ->update(['expires_at' => $expiresAt]);
    }

    /**
     * Mobile checkout: revive this cart's soft-expired holds so we transfer instead of
     * re-reserving under per-SKU locks (field visits often outlast the POS 15m TTL).
     */
    protected function reviveSoftExpiredCartHoldsForCheckout(int $cartId, string $channel): void
    {
        if ($cartId <= 0 || strtolower(trim($channel)) !== 'mobile') {
            return;
        }

        StockReservation::query()
            ->where('cart_id', $cartId)
            ->whereNull('released_at')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->where('expires_at', '>', now()->subHours(12))
            ->update(['expires_at' => now()->addMinutes(10)]);
    }

    protected function orgProduct(?int $orgId, string $productCode): ?Product
    {
        if (! $orgId) {
            return Product::query()->find($productCode);
        }

        return Product::query()
            ->where('organization_id', $orgId)
            ->where('product_code', $productCode)
            ->first();
    }

    /**
     * @param  iterable<int, string|null>  $productCodes
     * @return \Illuminate\Support\Collection<string, Product>
     */
    protected function orgProductsByCode(?int $orgId, iterable $productCodes): \Illuminate\Support\Collection
    {
        $codes = collect($productCodes)
            ->map(fn ($code) => trim((string) $code))
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($codes === []) {
            return collect();
        }

        $query = Product::query()->whereIn('product_code', $codes);
        if ($orgId) {
            $query->where('organization_id', $orgId);
        }

        return $query->get()->keyBy(fn (Product $product) => (string) $product->product_code);
    }

    protected function productUnitCost(?int $orgId, string $productCode): ?float
    {
        if (! $orgId) {
            $product = Product::query()->find($productCode);
            $cost = max(0, (float) ($product?->last_cost_price ?? 0));

            return $cost > 0 ? $cost : null;
        }

        $cost = app(StockValuationService::class)->effectiveUnitCostForProduct($orgId, $productCode);

        return $cost > 0 ? $cost : null;
    }

    /** @param  array<string, mixed>  $data */
    protected function withProductUnitCost(array $data, ?int $orgId): array
    {
        if (! array_key_exists('unit_cost', $data) || $data['unit_cost'] === null) {
            $cost = $this->productUnitCost($orgId, (string) $data['product_code']);
            if ($cost !== null) {
                $data['unit_cost'] = $cost;
            }
        }

        return $data;
    }

    protected function postInventoryMovementJournal(
        User $user,
        \App\Services\Erp\CapabilityGate $gate,
        string $movementType,
        float $qty,
        ?float $unitCost,
        string $entryNumber,
        string $description,
        ?int $branchId,
        string $referenceType,
        int $referenceId,
        string $productCode,
    ): void {
        $factor = \App\Services\Inventory\StockCostCalculation::conversionFactorForOrganizationProduct(
            (int) $user->organization_id,
            $productCode,
        );
        $amount = app(\App\Services\Accounting\InventoryMovementJournalService::class)
            ->amountFromQtyCost($qty, $unitCost, $factor);
        if ($amount === null) {
            return;
        }

        $this->postInventoryMovementJournalAmount(
            $user,
            $gate,
            $movementType,
            $amount,
            $entryNumber,
            $description,
            $branchId,
            $referenceType,
            $referenceId,
        );
    }

    protected function postInventoryMovementJournalAmount(
        User $user,
        \App\Services\Erp\CapabilityGate $gate,
        string $movementType,
        float $amount,
        string $entryNumber,
        string $description,
        ?int $branchId,
        string $referenceType,
        int $referenceId,
    ): void {
        if ($amount <= 0) {
            return;
        }

        app(\App\Services\Accounting\InventoryMovementJournalService::class)->postIfEnabled(
            gate: $gate,
            user: $user,
            movementType: $movementType,
            amount: $amount,
            entryNumber: $entryNumber,
            description: $description,
            branchId: $branchId,
            referenceType: $referenceType,
            referenceId: $referenceId,
        );
    }

    protected function activeStockReservationQuery()
    {
        $query = DB::table('stock_reservations');
        app(\App\Services\Inventory\BranchStockService::class)->constrainActiveReservations($query);

        return $query;
    }

    /**
     * Release holds left behind by cancelled/expired/deleted sales and missing carts.
     */
    protected function releaseOrphanedStockReservations(): int
    {
        $releasedAt = now();
        $saleHolds = StockReservation::query()
            ->whereNull('released_at')
            ->whereNotNull('sale_id')
            ->where(function ($query) {
                $query->whereExists(function ($sub) {
                    $sub->selectRaw('1')
                        ->from('sales')
                        ->whereColumn('sales.id', 'stock_reservations.sale_id')
                        ->where(function ($dead) {
                            $dead->whereIn('sales.status', ['cancelled', 'expired'])
                                ->orWhereNotNull('sales.deleted_at');
                        });
                })->orWhereNotExists(function ($sub) {
                    $sub->selectRaw('1')
                        ->from('sales')
                        ->whereColumn('sales.id', 'stock_reservations.sale_id');
                });
            })
            ->update(['released_at' => $releasedAt]);

        $cartHolds = StockReservation::query()
            ->whereNull('released_at')
            ->whereNotNull('cart_id')
            ->whereNotExists(function ($sub) {
                $sub->selectRaw('1')
                    ->from('temporary_carts')
                    ->whereColumn('temporary_carts.id', 'stock_reservations.cart_id');
            })
            ->update(['released_at' => $releasedAt]);

        return (int) $saleHolds + (int) $cartHolds;
    }

    /**
     * Release expired reservations so abandoned carts stop blocking stock.
     *
     * @param  string|null  $productCode  When set, only release holds for this SKU (narrower locks on hot POS path).
     */
    protected function releaseExpiredReservations(?int $cartId = null, ?string $productCode = null): int
    {
        return $this->runInventoryDeadlockSafe(function () use ($cartId, $productCode): int {
            $query = StockReservation::query()
                ->whereNull('released_at')
                ->whereNotNull('expires_at')
                ->where('expires_at', '<=', now());

            if ($cartId !== null) {
                $query->where('cart_id', $cartId);
            }

            if ($productCode !== null && $productCode !== '') {
                $query->where('product_code', $productCode);
            }

            return $query->update(['released_at' => now()]);
        });
    }

    protected function releaseLineReservation(int $cartLineId): void
    {
        $line = \App\Models\CartLine::query()
            ->with('cart:id,branch_id')
            ->find($cartLineId);

        $this->runInventoryDeadlockSafe(function () use ($cartLineId, $line): void {
            if ($line?->cart?->branch_id && $line->product_code) {
                $this->lockCurrentStockForUpdate(
                    (string) $line->product_code,
                    (int) $line->cart->branch_id,
                );
            }

            StockReservation::where('cart_line_id', $cartLineId)
                ->whereNull('released_at')
                ->update(['released_at' => now()]);

            // Orphan cart holds (e.g. before bind after restore-to-cart) for this line's SKU.
            if ($line) {
                StockReservation::query()
                    ->where('cart_id', $line->cart_id)
                    ->where('product_code', $line->product_code)
                    ->whereNull('cart_line_id')
                    ->whereNull('released_at')
                    ->where('quantity', (float) $line->quantity)
                    ->update(['released_at' => now()]);
            }
        });
    }

    /**
     * After sale reservations move to a cart, attach each hold to its cart line so
     * line updates/releases do not leave orphan reservations blocking stock.
     */
    protected function bindCartReservationsToLines(\App\Models\TemporaryCart $cart, User $user, \App\Services\Erp\CapabilityGate $gate): void
    {
        $cart->loadMissing('lines');
        $inventorySettings = $gate->moduleSettings('inventory');
        $salesSettings = $gate->moduleSettings('sales');

        $unbound = StockReservation::query()
            ->where('cart_id', $cart->id)
            ->whereNull('cart_line_id')
            ->whereNull('released_at')
            ->orderBy('id')
            ->get();

        if ($unbound->isEmpty()) {
            return;
        }

        foreach ($cart->lines as $line) {
            $product = Product::query()
                ->where('organization_id', $user->organization_id)
                ->where('product_code', $line->product_code)
                ->first();
            if (! $product) {
                continue;
            }
            if (! $product->manage_stock) {
                continue;
            }

            $location = $this->resolveSaleLineStockLocation(
                (string) $cart->channel,
                $inventorySettings,
                $salesSettings,
                $product,
                (bool) $line->on_wholesale_retail,
            );

            $match = $unbound->first(function ($reservation) use ($line, $location) {
                return (string) $reservation->product_code === (string) $line->product_code
                    && (string) $reservation->stock_location === $location
                    && abs((float) $reservation->quantity - (float) $line->quantity) < 0.0001;
            });

            if ($match) {
                $match->update(['cart_line_id' => $line->id]);
                $unbound = $unbound->reject(fn ($r) => (int) $r->id === (int) $match->id);
            }
        }
    }

    protected function originalSaleDeductionTxn(int $saleId, string $productCode): ?InventoryTransaction
    {
        return InventoryTransaction::query()
            ->where('reference_id', $saleId)
            ->where('product_code', $productCode)
            ->where('quantity_change', '<', 0)
            ->whereIn('reference_type', ['sale', 'dispatch_trip', 'sale_line_edit'])
            ->orderByDesc('id')
            ->first();
    }

    protected function resolveReturnStockLocationForSaleLine(
        Sale $sale,
        SaleItem $saleItem,
        User $user,
        \App\Services\Erp\CapabilityGate $gate,
    ): string {
        $ledgerLocation = $this->originalSaleDeductionTxn((int) $sale->id, (string) $saleItem->product_code)
            ?->stock_location;

        if ($ledgerLocation) {
            return (string) $ledgerLocation;
        }

        $product = Product::query()
            ->where('organization_id', $user->organization_id)
            ->where('product_code', $saleItem->product_code)
            ->first();

        if (! $product) {
            return $this->saleStockLocation((string) $sale->channel, $gate->moduleSettings('inventory'));
        }

        return $this->resolveSaleLineStockLocation(
            (string) $sale->channel,
            $gate->moduleSettings('inventory'),
            $gate->moduleSettings('sales'),
            $product,
            (bool) $saleItem->on_wholesale_retail,
        );
    }

    protected function resolveReturnUnitCost(?int $saleId, string $productCode, ?int $orgId = null): ?float
    {
        if ($saleId) {
            $txnCost = $this->originalSaleDeductionTxn($saleId, $productCode)?->unit_cost;
            if ($txnCost !== null && (float) $txnCost > 0) {
                return (float) $txnCost;
            }
        }

        if (! $orgId) {
            return null;
        }

        $lastCost = Product::query()
            ->where('organization_id', $orgId)
            ->where('product_code', $productCode)
            ->value('last_cost_price');

        $cost = max(0, (float) ($lastCost ?? 0));

        return $cost > 0 ? $cost : null;
    }

    protected function releaseCartReservations(int $cartId): void
    {
        $this->runInventoryDeadlockSafe(function () use ($cartId): void {
            $this->lockStockForCartReservations($cartId);

            // Release each reservation by unique primary key instead of a single
            // `UPDATE ... WHERE cart_id = ?`. The bulk form takes a next-key/gap
            // lock on the non-unique idx_cart_id (incl. the supremum gap), which
            // was one edge of a recurring cart_lines <-> stock_reservations
            // deadlock between concurrent carts (MySQL 1213). A PK-equality update
            // locks only the record, removing that edge. Every live caller already
            // holds TemporaryCart::lockForUpdate across this call, so the id set is
            // stable between the read and the loop. stock_reservations has no
            // updated_at column ($timestamps = false), so only released_at is set;
            // it is pinned once so all rows share one release instant.
            $reservationIds = StockReservation::query()
                ->where('cart_id', $cartId)
                ->whereNull('released_at')
                ->orderBy('id')
                ->pluck('id');

            $releasedAt = now();

            foreach ($reservationIds as $reservationId) {
                StockReservation::query()
                    ->whereKey($reservationId)
                    ->whereNull('released_at')
                    ->update(['released_at' => $releasedAt]);
            }
        });
    }

    protected function transferCartReservationsToSale(int $cartId, int $saleId): void
    {
        $this->runInventoryDeadlockSafe(function () use ($cartId, $saleId): void {
            $this->lockStockForCartReservations($cartId);

            // Timed-out cart holds must not be resurrected by clearing expires_at.
            // Release them first so checkout can re-reserve against live available stock.
            StockReservation::where('cart_id', $cartId)
                ->whereNull('released_at')
                ->whereNotNull('expires_at')
                ->where('expires_at', '<=', now())
                ->update(['released_at' => now()]);

            StockReservation::where('cart_id', $cartId)
                ->whereNull('released_at')
                ->where(function ($query) {
                    $query->whereNull('expires_at')
                        ->orWhere('expires_at', '>', now());
                })
                ->update([
                    'sale_id' => $saleId,
                    'cart_id' => null,
                    'cart_line_id' => null,
                    'expires_at' => null,
                ]);
        });
    }

    protected function transferSaleReservationsToCart(int $saleId, int $cartId): void
    {
        $this->runInventoryDeadlockSafe(function () use ($saleId, $cartId): void {
            $rows = StockReservation::query()
                ->where('sale_id', $saleId)
                ->whereNull('released_at')
                ->orderBy('product_code')
                ->orderBy('id')
                ->get(['branch_id', 'product_code']);

            $locked = [];
            foreach ($rows as $row) {
                $key = (int) $row->branch_id.'|'.(string) $row->product_code;
                if (isset($locked[$key])) {
                    continue;
                }
                $this->lockCurrentStockForUpdate((string) $row->product_code, (int) $row->branch_id);
                $locked[$key] = true;
            }

            StockReservation::where('sale_id', $saleId)
                ->whereNull('released_at')
                ->update([
                    'sale_id' => null,
                    'cart_id' => $cartId,
                    'expires_at' => null,
                ]);
        });
    }

    protected function releaseSaleReservations(int $saleId): void
    {
        $this->runInventoryDeadlockSafe(function () use ($saleId): void {
            $rows = StockReservation::query()
                ->where('sale_id', $saleId)
                ->whereNull('released_at')
                ->orderBy('product_code')
                ->orderBy('id')
                ->get(['branch_id', 'product_code']);

            $locked = [];
            foreach ($rows as $row) {
                $key = (int) $row->branch_id.'|'.(string) $row->product_code;
                if (isset($locked[$key])) {
                    continue;
                }
                $this->lockCurrentStockForUpdate((string) $row->product_code, (int) $row->branch_id);
                $locked[$key] = true;
            }

            StockReservation::where('sale_id', $saleId)
                ->whereNull('released_at')
                ->update(['released_at' => now()]);
        });
    }

    protected function saleHasActiveReservations(int $saleId): bool
    {
        return StockReservation::query()
            ->where('sale_id', $saleId)
            ->whereNull('released_at')
            ->where(function ($query) {
                $query->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            })
            ->exists();
    }

    protected function restoreCancelledSaleStock(Sale $sale, User $user): void
    {
        $this->releaseSaleReservations((int) $sale->id);
        $this->reverseSaleStockDeductions($sale, $user);
        app(\App\Services\Inventory\SerializedInventoryService::class)
            ->restoreSaleUnits($sale, (int) $user->id);
    }

    protected function reserveSaleStockIfNeeded(Sale $sale, User $user, \App\Services\Erp\CapabilityGate $gate): void
    {
        if ($sale->stock_balanced) {
            return;
        }

        if (! $this->saleHasActiveReservations((int) $sale->id)) {
            $this->reserveAllSaleItemStock($sale, $user, $gate);
        }
        $this->reserveSaleServiceComponentStock($sale, $user, $gate);
    }

    protected function syncSaleStockReservations(Sale $sale, User $user, \App\Services\Erp\CapabilityGate $gate): void
    {
        if ($sale->stock_balanced) {
            return;
        }

        $this->releaseSaleReservations((int) $sale->id);
        $this->reserveAllSaleItemStock($sale->fresh(['items']), $user, $gate);
        $this->reserveSaleServiceComponentStock($sale->fresh(['items']), $user, $gate);
    }

    protected function reserveAllSaleItemStock(Sale $sale, User $user, \App\Services\Erp\CapabilityGate $gate): void
    {
        if ($sale->stock_balanced) {
            return;
        }

        $inventorySettings = $gate->moduleSettings('inventory');
        $salesSettings = $gate->moduleSettings('sales');
        $allowBelowStock = $this->organizationAllowsBelowStock($user->organization_id);
        $stockOwnerId = (int) ($sale->cashier_id ?: $user->id);
        $items = $sale->items ?? SaleItem::query()->where('sale_id', $sale->id)->get();

        foreach ($items as $item) {
            $product = Product::query()
                ->where('organization_id', $user->organization_id)
                ->where('product_code', $item->product_code)
                ->first();
            if (! $product) {
                continue;
            }

            $location = $this->resolveSaleLineStockLocation(
                (string) $sale->channel,
                $inventorySettings,
                $salesSettings,
                $product,
                (bool) $item->on_wholesale_retail,
            );

            $this->reserveStock(
                (int) $sale->branch_id,
                (string) $item->product_code,
                (float) $item->quantity,
                $location,
                $stockOwnerId,
                null,
                $allowBelowStock,
                null,
                null,
                saleId: (int) $sale->id,
            );
        }
    }

    protected function reserveSaleServiceComponentStock(
        Sale $sale,
        User $user,
        \App\Services\Erp\CapabilityGate $gate,
    ): void {
        if (! $sale->branch_id) {
            return;
        }

        $inventorySettings = $gate->moduleSettings('inventory');
        $salesSettings = $gate->moduleSettings('sales');
        $allowBelowStock = $this->organizationAllowsBelowStock($user->organization_id);
        $items = $sale->items
            ?? SaleItem::query()->where('sale_id', $sale->id)->get();
        $componentsByService = ProductServiceComponent::query()
            ->where('organization_id', $user->organization_id)
            ->whereIn('service_product_code', $items->pluck('product_code')->unique()->all())
            ->with('component')
            ->get()
            ->groupBy('service_product_code');

        $demands = [];
        foreach ($items as $item) {
            $service = $this->orgProduct(
                (int) $user->organization_id,
                (string) $item->product_code,
            );
            if (! $service?->is_service) {
                continue;
            }

            $components = [];
            if (is_array($item->service_components_used)) {
                foreach ($item->service_components_used as $usage) {
                    $code = trim((string) ($usage['product_code'] ?? ''));
                    $quantity = $usage['quantity'] ?? null;
                    if ($code === '' || ! is_numeric($quantity)
                        || ! is_finite((float) $quantity) || (float) $quantity < 0) {
                        throw ValidationException::withMessages([
                            'service_components_used' => ['Recorded service material usage is invalid.'],
                        ]);
                    }
                    $components[] = [$code, (float) $quantity];
                }
            } else {
                foreach ($componentsByService->get((string) $service->product_code, collect()) as $row) {
                    $components[] = [(string) $row->component_product_code, (float) $row->quantity];
                }
            }

            foreach ($components as [$componentCode, $quantityPerService]) {
                $component = Product::query()
                    ->where('organization_id', (int) $user->organization_id)
                    ->whereRaw('LOWER(product_code) = ?', [strtolower($componentCode)])
                    ->first();
                if (! $component || ! $component->manage_stock || $component->is_service) {
                    throw ValidationException::withMessages([
                        'service_components' => [
                            "Service material {$componentCode} is no longer an active stock-managed product.",
                        ],
                    ]);
                }
                if ($component->deleted_at !== null) {
                    throw ValidationException::withMessages([
                        'service_components' => [
                            "Service material {$componentCode} is no longer an active stock-managed product.",
                        ],
                    ]);
                }
                if ($component->branch_id !== null
                    && (int) $component->branch_id !== (int) $sale->branch_id) {
                    throw ValidationException::withMessages([
                        'service_components' => [
                            "Service material {$component->product_code} is not available at the sale branch.",
                        ],
                    ]);
                }

                $location = $this->resolveSaleLineStockLocation(
                    (string) $sale->channel,
                    $inventorySettings,
                    $salesSettings,
                    $component,
                    (bool) $item->on_wholesale_retail,
                );
                $key = (string) $component->product_code.'|'.$location;
                $demands[$key] = ($demands[$key] ?? 0)
                    + $quantityPerService * (float) $item->quantity;
            }
        }

        StockReservation::query()
            ->where('sale_id', $sale->id)
            ->where('reservation_purpose', 'service_component')
            ->whereNull('released_at')
            ->update(['released_at' => now()]);

        foreach ($demands as $key => $quantity) {
            [$productCode, $location] = explode('|', $key, 2);
            $this->reserveStock(
                (int) $sale->branch_id,
                $productCode,
                (float) $quantity,
                $location,
                (int) $user->id,
                allowBelowStock: $allowBelowStock,
                saleId: (int) $sale->id,
                reservationPurpose: 'service_component',
            );
        }
    }

    /**
     * Lock current_stock rows for every SKU held on a cart before releasing reservations.
     * Consistent lock order across concurrent POS checkouts reduces MySQL 1213 deadlocks.
     */
    protected function lockStockForCartReservations(int $cartId): void
    {
        $rows = StockReservation::query()
            ->where('cart_id', $cartId)
            ->whereNull('released_at')
            ->orderBy('product_code')
            ->orderBy('id')
            ->get(['branch_id', 'product_code']);

        $locked = [];
        foreach ($rows as $row) {
            $key = (int) $row->branch_id.'|'.(string) $row->product_code;
            if (isset($locked[$key])) {
                continue;
            }
            $this->lockCurrentStockForUpdate((string) $row->product_code, (int) $row->branch_id);
            $locked[$key] = true;
        }
    }

    protected function runInventoryDeadlockSafe(callable $callback, int $attempts = 5): mixed
    {
        return \App\Support\DeadlockSafe::transaction($callback, $attempts);
    }
}
