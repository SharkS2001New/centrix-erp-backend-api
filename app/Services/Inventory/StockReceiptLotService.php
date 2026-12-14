<?php

namespace App\Services\Inventory;

use App\Models\InventoryTransaction;
use App\Models\InventoryTransactionLotAllocation;
use App\Models\StockReceipt;
use App\Models\StockReceiptLotBalance;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class StockReceiptLotService
{
    /** @param  array<string, mixed>  $source */
    public function apply(InventoryTransaction $transaction, array $source): void
    {
        $change = (float) $transaction->quantity_change;

        if ($change > 0) {
            if (! empty($source['stock_receipt_id'])) {
                $this->receiveLot($transaction, (int) $source['stock_receipt_id'], $change);

                return;
            }

            if ($this->hasBatchMetadata($source)) {
                $receipt = StockReceipt::query()->create([
                    'product_code' => (string) $transaction->product_code,
                    'branch_id' => (int) $transaction->branch_id,
                    'organization_id' => (int) $transaction->organization_id,
                    'units_received' => $change,
                    'stock_location' => (string) $transaction->stock_location,
                    'invoice_number' => 'Stock adjustment #'.$transaction->id,
                    'batch_no' => trim((string) $source['batch_no']),
                    'expiry_date' => $source['expiry_date'],
                    'cost_price' => $transaction->unit_cost,
                    'received_by' => (int) $transaction->created_by,
                ]);
                $this->receiveLot($transaction, (int) $receipt->id, $change);

                return;
            }

            if (! empty($source['lot_source_transaction_id'])) {
                $sourceTransactionId = (int) $source['lot_source_transaction_id'];
                if (in_array($transaction->reference_type, ['transfer', 'branch_transfer'], true)) {
                    $this->moveLotsToDestination($transaction, $sourceTransactionId);
                } else {
                    $this->restoreFromTransaction($transaction, $sourceTransactionId, $change);
                }

                return;
            }

            if (! empty($source['lot_source_sale_id'])) {
                $this->restoreFromSale($transaction, (int) $source['lot_source_sale_id'], $change);
            }

            return;
        }

        if (! empty($source['stock_lot_balance_id'])) {
            $this->deductExactBalance(
                $transaction,
                (int) $source['stock_lot_balance_id'],
                abs($change),
            );

            return;
        }

        if ($transaction->reference_type === 'adjustment' && $change < 0) {
            $this->deductFefo($transaction, abs($change));

            return;
        }

        if ($this->hasBatchMetadata($source)) {
            $this->deductByBatch(
                $transaction,
                trim((string) $source['batch_no']),
                (string) $source['expiry_date'],
                abs($change),
            );

            return;
        }

        if (
            ! empty($source['lot_source_transaction_id'])
            && $transaction->reference_type === 'customer_return_reversal'
        ) {
            $this->reverseTransactionLots($transaction, (int) $source['lot_source_transaction_id'], abs($change));

            return;
        }

        $this->deductFefo($transaction, abs($change));
    }

    /** @param  array<string, mixed>  $source */
    protected function hasBatchMetadata(array $source): bool
    {
        return trim((string) ($source['batch_no'] ?? '')) !== ''
            && trim((string) ($source['expiry_date'] ?? '')) !== '';
    }

    protected function isSaleTransaction(InventoryTransaction $transaction): bool
    {
        return in_array(
            (string) $transaction->reference_type,
            ['sale', 'dispatch_trip', 'sale_line_edit'],
            true,
        );
    }

    protected function lotIsExpired(
        StockReceiptLotBalance $balance,
        ?string $today = null,
    ): bool {
        $expiryDate = $balance->receipt?->expiry_date?->format('Y-m-d');

        return $expiryDate !== null && $expiryDate < ($today ?? now()->toDateString());
    }

    protected function assertSaleLotNotExpired(
        InventoryTransaction $transaction,
        StockReceiptLotBalance $balance,
    ): void {
        if ($this->isSaleTransaction($transaction) && $this->lotIsExpired($balance)) {
            throw $this->expiredBatchSaleException();
        }
    }

    protected function expiredBatchSaleException(): ValidationException
    {
        return ValidationException::withMessages([
            'batch_no' => 'This sale would use expired batch stock. Clear the expired batch or reduce the sale quantity.',
        ]);
    }

    protected function receiveLot(InventoryTransaction $transaction, int $receiptId, float $quantity): void
    {
        $receipt = StockReceipt::query()
            ->whereKey($receiptId)
            ->where('organization_id', (int) $transaction->organization_id)
            ->where('product_code', (string) $transaction->product_code)
            ->firstOrFail();

        if (trim((string) $receipt->batch_no) === '' && $receipt->expiry_date === null) {
            return;
        }

        $balance = $this->addToBalance(
            (int) $receipt->id,
            (int) $transaction->organization_id,
            (string) $transaction->product_code,
            (int) $transaction->branch_id,
            (string) $transaction->stock_location,
            $quantity,
        );
        $this->recordAllocation($transaction, $balance, $quantity);
    }

    protected function moveLotsToDestination(InventoryTransaction $transaction, int $sourceTransactionId): void
    {
        $allocations = InventoryTransactionLotAllocation::query()
            ->where('inventory_transaction_id', $sourceTransactionId)
            ->where('quantity_change', '<', 0)
            ->orderBy('id')
            ->get();

        foreach ($allocations as $allocation) {
            $quantity = abs((float) $allocation->quantity_change);
            if ($quantity <= 0.0001) {
                continue;
            }

            $balance = $this->addToBalance(
                (int) $allocation->stock_receipt_id,
                (int) $transaction->organization_id,
                (string) $transaction->product_code,
                (int) $transaction->branch_id,
                (string) $transaction->stock_location,
                $quantity,
            );
            $this->recordAllocation($transaction, $balance, $quantity, $sourceTransactionId);
        }
    }

    protected function restoreFromTransaction(
        InventoryTransaction $transaction,
        int $sourceTransactionId,
        float $quantity,
    ): void {
        $allocations = InventoryTransactionLotAllocation::query()
            ->where('inventory_transaction_id', $sourceTransactionId)
            ->where('quantity_change', '<', 0)
            ->orderBy('id')
            ->get();

        $alreadyRestored = InventoryTransactionLotAllocation::query()
            ->where('source_transaction_id', $sourceTransactionId)
            ->where('quantity_change', '>', 0)
            ->get()
            ->groupBy('stock_receipt_id')
            ->map(fn (Collection $rows) => $rows->sum(fn ($row) => (float) $row->quantity_change));

        foreach ($allocations->groupBy('stock_receipt_id') as $receiptId => $rows) {
            $consumed = $rows->sum(fn ($row) => abs((float) $row->quantity_change));
            $remaining = max(0, $consumed - (float) ($alreadyRestored[$receiptId] ?? 0));
            $restoreQty = min($quantity, $remaining);
            if ($restoreQty <= 0.0001) {
                continue;
            }

            $balance = $this->addToBalance(
                (int) $receiptId,
                (int) $transaction->organization_id,
                (string) $transaction->product_code,
                (int) $transaction->branch_id,
                (string) $transaction->stock_location,
                $restoreQty,
            );
            $this->recordAllocation($transaction, $balance, $restoreQty, $sourceTransactionId);
            $quantity -= $restoreQty;
            if ($quantity <= 0.0001) {
                return;
            }
        }
    }

    protected function restoreFromSale(
        InventoryTransaction $transaction,
        int $saleId,
        float $quantity,
    ): void {
        $sourceTransactionIds = InventoryTransaction::query()
            ->where('reference_id', $saleId)
            ->whereIn('reference_type', ['sale', 'dispatch_trip', 'sale_line_edit'])
            ->where('organization_id', (int) $transaction->organization_id)
            ->where('product_code', (string) $transaction->product_code)
            ->where('branch_id', (int) $transaction->branch_id)
            ->where('stock_location', (string) $transaction->stock_location)
            ->pluck('id');

        if ($sourceTransactionIds->isEmpty()) {
            return;
        }

        $consumed = InventoryTransactionLotAllocation::query()
            ->whereIn('inventory_transaction_id', $sourceTransactionIds)
            ->where('quantity_change', '<', 0)
            ->get()
            ->groupBy('stock_receipt_id')
            ->map(fn (Collection $rows) => $rows->sum(fn ($row) => abs((float) $row->quantity_change)));

        if ($consumed->isEmpty()) {
            return;
        }

        $restored = InventoryTransactionLotAllocation::query()
            ->where('source_sale_id', $saleId)
            ->where('organization_id', (int) $transaction->organization_id)
            ->where('product_code', (string) $transaction->product_code)
            ->where('branch_id', (int) $transaction->branch_id)
            ->where('stock_location', (string) $transaction->stock_location)
            ->where('quantity_change', '>', 0)
            ->get()
            ->groupBy('stock_receipt_id')
            ->map(fn (Collection $rows) => $rows->sum(fn ($row) => (float) $row->quantity_change));

        $receiptIds = $consumed->keys()->all();
        $receipts = StockReceipt::query()
            ->whereIn('id', $receiptIds)
            ->orderByRaw('CASE WHEN expiry_date IS NULL THEN 1 ELSE 0 END')
            ->orderBy('expiry_date')
            ->orderBy('id')
            ->get()
            ->keyBy('id');

        foreach ($consumed as $receiptId => $used) {
            $availableToRestore = max(0, (float) $used - (float) ($restored[$receiptId] ?? 0));
            $restoreQty = min($quantity, $availableToRestore);
            if ($restoreQty <= 0.0001 || ! $receipts->has($receiptId)) {
                continue;
            }

            $balance = $this->addToBalance(
                (int) $receiptId,
                (int) $transaction->organization_id,
                (string) $transaction->product_code,
                (int) $transaction->branch_id,
                (string) $transaction->stock_location,
                $restoreQty,
            );
            $this->recordAllocation($transaction, $balance, $restoreQty, sourceSaleId: $saleId);
            $quantity -= $restoreQty;
            if ($quantity <= 0.0001) {
                return;
            }
        }
    }

    protected function reverseTransactionLots(
        InventoryTransaction $transaction,
        int $sourceTransactionId,
        float $quantity,
    ): void {
        $sourceAllocations = InventoryTransactionLotAllocation::query()
            ->where('inventory_transaction_id', $sourceTransactionId)
            ->where('quantity_change', '>', 0)
            ->orderBy('id')
            ->get();

        $alreadyReversed = InventoryTransactionLotAllocation::query()
            ->where('source_transaction_id', $sourceTransactionId)
            ->where('quantity_change', '<', 0)
            ->get()
            ->groupBy('stock_receipt_id')
            ->map(fn (Collection $rows) => $rows->sum(fn ($row) => abs((float) $row->quantity_change)));

        foreach ($sourceAllocations->groupBy('stock_receipt_id') as $receiptId => $rows) {
            $sourceQty = $rows->sum(fn ($row) => (float) $row->quantity_change);
            $remaining = max(0, $sourceQty - (float) ($alreadyReversed[$receiptId] ?? 0));
            $deductQty = min($quantity, $remaining);
            if ($deductQty <= 0.0001) {
                continue;
            }

            $balance = StockReceiptLotBalance::query()
                ->where('stock_receipt_id', $receiptId)
                ->where('branch_id', (int) $transaction->branch_id)
                ->where('stock_location', (string) $transaction->stock_location)
                ->lockForUpdate()
                ->first();
            if (! $balance) {
                continue;
            }

            $deductQty = min($deductQty, max(0, (float) $balance->quantity_on_hand));
            if ($deductQty <= 0.0001) {
                continue;
            }

            $balance->quantity_on_hand = (float) $balance->quantity_on_hand - $deductQty;
            $balance->save();
            $this->recordAllocation($transaction, $balance, -$deductQty, $sourceTransactionId);
            $quantity -= $deductQty;
            if ($quantity <= 0.0001) {
                return;
            }
        }
    }

    protected function deductExactBalance(
        InventoryTransaction $transaction,
        int $balanceId,
        float $quantity,
    ): void {
        $balance = StockReceiptLotBalance::query()
            ->with('receipt')
            ->whereKey($balanceId)
            ->where('organization_id', (int) $transaction->organization_id)
            ->where('product_code', (string) $transaction->product_code)
            ->where('branch_id', (int) $transaction->branch_id)
            ->where('stock_location', (string) $transaction->stock_location)
            ->lockForUpdate()
            ->firstOrFail();
        $this->assertSaleLotNotExpired($transaction, $balance);
        $available = max(0, (float) $balance->quantity_on_hand);
        if ($quantity > $available + 0.0001) {
            throw new \InvalidArgumentException('Clear quantity exceeds this batch’s remaining stock.');
        }

        $balance->quantity_on_hand = max(0, $available - $quantity);
        $balance->save();
        $this->recordAllocation($transaction, $balance, -$quantity);
    }

    protected function deductByBatch(
        InventoryTransaction $transaction,
        string $batchNo,
        string $expiryDate,
        float $quantity,
    ): void {
        $balances = StockReceiptLotBalance::query()
            ->with('receipt')
            ->where('organization_id', (int) $transaction->organization_id)
            ->where('product_code', (string) $transaction->product_code)
            ->where('branch_id', (int) $transaction->branch_id)
            ->where('stock_location', (string) $transaction->stock_location)
            ->where('quantity_on_hand', '>', 0)
            ->whereHas('receipt', fn ($query) => $query
                ->where('batch_no', $batchNo)
                ->whereDate('expiry_date', $expiryDate))
            ->orderBy('stock_receipt_id')
            ->lockForUpdate()
            ->get();

        foreach ($balances as $balance) {
            $this->assertSaleLotNotExpired($transaction, $balance);
        }

        $remaining = $quantity;
        foreach ($balances as $balance) {
            $deductQty = min($remaining, max(0, (float) $balance->quantity_on_hand));
            if ($deductQty <= 0.0001) {
                continue;
            }

            $balance->quantity_on_hand = (float) $balance->quantity_on_hand - $deductQty;
            $balance->save();
            $this->recordAllocation($transaction, $balance, -$deductQty);
            $remaining -= $deductQty;
            if ($remaining <= 0.0001) {
                return;
            }
        }

        throw ValidationException::withMessages([
            'batch_no' => "Batch {$batchNo} has insufficient stock for this reduction.",
        ]);
    }

    protected function deductFefo(InventoryTransaction $transaction, float $quantity): void
    {
        $balances = StockReceiptLotBalance::query()
            ->with('receipt')
            ->where('organization_id', (int) $transaction->organization_id)
            ->where('product_code', (string) $transaction->product_code)
            ->where('branch_id', (int) $transaction->branch_id)
            ->where('stock_location', (string) $transaction->stock_location)
            ->where('quantity_on_hand', '>', 0)
            ->whereHas('receipt', fn ($query) => $query->where(function ($inner) {
                $inner->whereNotNull('batch_no')->orWhereNotNull('expiry_date');
            }))
            ->lockForUpdate()
            ->get()
            ->values();

        $isSale = $this->isSaleTransaction($transaction);
        if ($isSale) {
            $today = now()->toDateString();
            $isExpired = fn (StockReceiptLotBalance $balance) => $this->lotIsExpired($balance, $today);
            $expired = $balances->filter($isExpired);
            $eligible = $balances->reject($isExpired);
            $eligibleQuantity = $eligible->sum(
                fn (StockReceiptLotBalance $balance) => max(0, (float) $balance->quantity_on_hand),
            );
            $expiredQuantity = $expired->sum(
                fn (StockReceiptLotBalance $balance) => max(0, (float) $balance->quantity_on_hand),
            );
            $untrackedQuantity = max(
                0,
                (float) $transaction->quantity_before - $eligibleQuantity - $expiredQuantity,
            );

            if ($expiredQuantity > 0 && $quantity > $eligibleQuantity + $untrackedQuantity + 0.0001) {
                throw $this->expiredBatchSaleException();
            }

            $balances = $eligible;
        }

        $balances = $balances->sort(function (StockReceiptLotBalance $a, StockReceiptLotBalance $b) {
            $aExpiry = $a->receipt?->expiry_date?->format('Y-m-d') ?? '9999-12-31';
            $bExpiry = $b->receipt?->expiry_date?->format('Y-m-d') ?? '9999-12-31';

            return [$aExpiry, (int) $a->stock_receipt_id, (int) $a->id]
                <=> [$bExpiry, (int) $b->stock_receipt_id, (int) $b->id];
        })
            ->values();

        foreach ($balances as $balance) {
            $deductQty = min($quantity, max(0, (float) $balance->quantity_on_hand));
            if ($deductQty <= 0.0001) {
                continue;
            }

            $balance->quantity_on_hand = (float) $balance->quantity_on_hand - $deductQty;
            $balance->save();
            $this->recordAllocation($transaction, $balance, -$deductQty);
            $quantity -= $deductQty;
            if ($quantity <= 0.0001) {
                return;
            }
        }
    }

    protected function addToBalance(
        int $receiptId,
        int $organizationId,
        string $productCode,
        int $branchId,
        string $location,
        float $quantity,
    ): StockReceiptLotBalance {
        $balance = StockReceiptLotBalance::query()
            ->where('stock_receipt_id', $receiptId)
            ->where('branch_id', $branchId)
            ->where('stock_location', $location)
            ->lockForUpdate()
            ->first();

        if (! $balance) {
            $balance = StockReceiptLotBalance::query()->create([
                'stock_receipt_id' => $receiptId,
                'organization_id' => $organizationId,
                'product_code' => $productCode,
                'branch_id' => $branchId,
                'stock_location' => $location,
                'quantity_on_hand' => 0,
            ]);
        }

        $balance->quantity_on_hand = (float) $balance->quantity_on_hand + $quantity;
        $balance->cleared_at = null;
        $balance->cleared_by = null;
        $balance->cleared_qty = null;
        $balance->clear_reason = null;
        $balance->save();

        return $balance;
    }

    protected function recordAllocation(
        InventoryTransaction $transaction,
        StockReceiptLotBalance $balance,
        float $quantity,
        ?int $sourceTransactionId = null,
        ?int $sourceSaleId = null,
    ): void {
        InventoryTransactionLotAllocation::query()->create([
            'inventory_transaction_id' => (int) $transaction->id,
            'stock_receipt_id' => (int) $balance->stock_receipt_id,
            'organization_id' => (int) $transaction->organization_id,
            'product_code' => (string) $transaction->product_code,
            'branch_id' => (int) $transaction->branch_id,
            'stock_location' => (string) $transaction->stock_location,
            'quantity_change' => $quantity,
            'source_transaction_id' => $sourceTransactionId,
            'source_sale_id' => $sourceSaleId,
        ]);
    }
}
