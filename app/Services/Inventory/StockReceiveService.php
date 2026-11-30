<?php

namespace App\Services\Inventory;

use App\Http\Controllers\Api\V1\Operations\Concerns\HandlesInventory;
use App\Models\LpoTxn;
use App\Models\Product;
use App\Models\StockReceipt;
use App\Models\User;
use App\Services\Erp\ErpContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class StockReceiveService
{
    use HandlesInventory;

    /** @param  array<string, mixed>  $data */
    public function receive(array $data, User $user): StockReceipt
    {
        return DB::transaction(function () use ($data, $user) {
            $product = Product::query()
                ->where('organization_id', $user->organization_id)
                ->where('product_code', $data['product_code'])
                ->with('unit')
                ->first(['product_code', 'organization_id', 'manage_stock', 'track_imei', 'unit_id']);
            if (! $product || ! $product->manage_stock) {
                throw ValidationException::withMessages([
                    'product_code' => ['This product does not manage stock. Stock cannot be received or reconciled.'],
                ]);
            }

            $location = in_array(($data['stock_location'] ?? ''), ['shop', 'store'], true)
                ? $data['stock_location']
                : 'shop';
            $qty = (float) $data['units_received'];
            $serialRows = app(SerializedInventoryService::class)->normalizeRows($data['serial_units'] ?? []);
            if ($product->track_imei) {
                if (abs($qty - round($qty)) > 0.0001 || count($serialRows) !== (int) round($qty)) {
                    throw ValidationException::withMessages([
                        'serial_units' => ['Enter one IMEI record for each whole device received.'],
                    ]);
                }
            } elseif ($serialRows !== []) {
                throw ValidationException::withMessages([
                    'serial_units' => ['IMEI records can only be received for a product configured for IMEI tracking.'],
                ]);
            }

            $txn = null;
            if (! empty($data['lpo_txn_id'])) {
                $txnQuery = LpoTxn::query()
                    ->whereKey($data['lpo_txn_id'])
                    ->whereHas('lpo', static fn ($lpo) => $lpo
                        ->where('organization_id', (int) $user->organization_id));
                if (! empty($data['lpo_no'])) {
                    $txnQuery->where('lpo_no', (int) $data['lpo_no']);
                }
                $txn = $txnQuery->lockForUpdate()->first();
                if (! $txn || (string) $txn->product_code !== (string) $product->product_code) {
                    throw ValidationException::withMessages([
                        'lpo_txn_id' => ['This purchase-order line does not match the product being received.'],
                    ]);
                }
            }

            if ($product->track_imei && $txn) {
                $conversionFactor = (float) ($product->unit?->conversion_factor ?? 1);
                $expectedPackQty = $qty / ($conversionFactor > 0 ? $conversionFactor : 1);
                if (isset($data['pack_qty']) && abs((float) $data['pack_qty'] - $expectedPackQty) > 0.0001) {
                    throw ValidationException::withMessages([
                        'pack_qty' => ['The purchase-order quantity must match the imported device count.'],
                    ]);
                }
                $data['pack_qty'] = $expectedPackQty;
            }

            $costResolution = $this->resolveReceiveUnitCost($data, $txn);
            $effectiveCost = $costResolution['effective_cost'];
            $originalCost = $costResolution['original_cost'];

            $receiptAttributes = [
                'product_code' => $data['product_code'],
                'branch_id' => $data['branch_id'],
                'organization_id' => $user->organization_id,
                'units_received' => $qty,
                'stock_location' => $location,
                'invoice_number' => $data['invoice_number'] ?? null,
                'cost_price' => $effectiveCost,
                'received_by' => $user->id,
            ];

            if (
                Schema::hasColumn('stock_receipts', 'batch_no')
                && $this->receiveBatchTrackingEnabled($user)
            ) {
                $batchNo = trim((string) ($data['batch_no'] ?? ''));
                $receiptAttributes['batch_no'] = $batchNo !== '' ? $batchNo : null;
                if (Schema::hasColumn('stock_receipts', 'expiry_date')) {
                    $expiry = $data['expiry_date'] ?? null;
                    $receiptAttributes['expiry_date'] = $expiry !== null && $expiry !== ''
                        ? $expiry
                        : null;
                }
            }

            if (
                Schema::hasColumn('stock_receipts', 'original_cost_price')
                && $originalCost !== null
                && abs((float) $originalCost - (float) ($effectiveCost ?? 0)) > 0.00005
            ) {
                $receiptAttributes['original_cost_price'] = $originalCost;
            }

            $receipt = StockReceipt::create($receiptAttributes);

            $ledgerData = $this->withProductUnitCost([
                'branch_id' => $data['branch_id'],
                'product_code' => $data['product_code'],
                'stock_location' => $location,
                'transaction_type' => 'PURCHASE',
                'reference_type' => 'stock_receipt',
                'reference_id' => $receipt->id,
                'quantity_change' => $qty,
                'unit_cost' => $effectiveCost,
                'created_by' => $user->id,
                'stock_receipt_id' => $receipt->id,
            ], (int) $user->organization_id);

            if ($product->track_imei) {
                $units = app(SerializedInventoryService::class)->registerReceivedUnits(
                    $product,
                    (int) $data['branch_id'],
                    $location,
                    $serialRows,
                    (int) $user->id,
                    'stock_receipt',
                    (int) $receipt->id,
                );
                $ledgerData['serial_unit_ids'] = $units->pluck('id')->map(static fn ($id) => (int) $id)->all();
            }

            $this->postStockLedger($ledgerData);

            if ($effectiveCost !== null && (float) $effectiveCost > 0) {
                Product::query()
                    ->where('organization_id', $user->organization_id)
                    ->where('product_code', $data['product_code'])
                    ->update(['last_cost_price' => (float) $effectiveCost]);
            }

            if ($txn) {
                $this->applyLpoTxnReceive($txn, $data, $qty);
                app(\App\Services\LpoModuleService::class)
                    ->syncReceiveHeaderStatus((int) $txn->lpo_no);
            }

            return $receipt;
        });
    }

    /**
     * When receiving offer/bonus qty above the PO ordered qty, spread the paid PO value
     * across all units in this receipt so stock value ≈ ordered × original cost.
     * LPO line cost_price is never changed (kept as original PO cost for records).
     *
     * @param  array<string, mixed>  $data
     * @return array{effective_cost: float|null, original_cost: float|null, offer_qty: float, paid_qty: float}
     */
    protected function resolveReceiveUnitCost(array $data, ?LpoTxn $txn): array
    {
        $requestedCost = array_key_exists('cost_price', $data) && $data['cost_price'] !== null
            ? (float) $data['cost_price']
            : null;

        if (! $txn) {
            return [
                'effective_cost' => $requestedCost,
                'original_cost' => $requestedCost,
                'offer_qty' => 0.0,
                'paid_qty' => 0.0,
            ];
        }

        $incomingPack = isset($data['pack_qty']) && $data['pack_qty'] !== null
            ? (float) $data['pack_qty']
            : (float) $data['units_received'];

        $split = $this->splitLpoReceiveQty($txn, $incomingPack);
        $originalCost = (float) ($txn->cost_price ?? $requestedCost ?? 0);
        $paidQty = $split['on_order'];
        $offerQty = $split['bonus'];

        if ($requestedCost !== null) {
            return [
                'effective_cost' => $requestedCost,
                'original_cost' => $originalCost > 0 ? $originalCost : $requestedCost,
                'offer_qty' => $offerQty,
                'paid_qty' => $paidQty,
            ];
        }

        // Reconcile across the whole PO line (already received + this receipt) so
        // partial then offer (or late free goods) ends at the same unit cost.
        $priorReceived = (float) ($txn->received_qty ?? 0);
        $priorOffer = (float) ($txn->offer_qty ?? 0);
        $priorPaid = max(0.0, $priorReceived - $priorOffer);
        $paidToDate = $priorPaid + $paidQty;
        $receivedToDate = $priorReceived + $incomingPack;

        $lineHasOffer = $offerQty > 0.0001 || $priorOffer > 0.0001;
        if ($incomingPack <= 0 || $receivedToDate <= 0.0001 || ! $lineHasOffer) {
            return [
                'effective_cost' => $requestedCost ?? $originalCost,
                'original_cost' => $originalCost > 0 ? $originalCost : $requestedCost,
                'offer_qty' => $offerQty,
                'paid_qty' => $paidQty,
            ];
        }

        $paidValue = $paidToDate * $originalCost;
        $effectiveCost = round($paidValue / $receivedToDate, 4);

        return [
            'effective_cost' => $effectiveCost,
            'original_cost' => $originalCost,
            'offer_qty' => $offerQty,
            'paid_qty' => $paidQty,
        ];
    }

    /**
     * @return array{on_order: float, bonus: float}
     */
    protected function splitLpoReceiveQty(LpoTxn $txn, float $incomingPack): array
    {
        $ordered = (float) ($txn->ordered_qty ?? 0);
        $received = (float) ($txn->received_qty ?? 0);
        $offer = (float) ($txn->offer_qty ?? 0);
        $paidReceived = max(0.0, $received - $offer);
        $roomOnOrder = max(0.0, $ordered - $paidReceived);
        $onOrder = min($incomingPack, $roomOnOrder);
        $bonus = max(0.0, $incomingPack - $onOrder);

        return [
            'on_order' => $onOrder,
            'bonus' => $bonus,
        ];
    }

    /**
     * Update LPO line received totals. Offer qty is the portion received above the ordered qty.
     * cost_price on the LPO line stays the original PO unit cost.
     *
     * @param  array<string, mixed>  $data
     */
    protected function applyLpoTxnReceive(LpoTxn $txn, array $data, float $unitsReceived): void
    {
        $incomingPack = isset($data['pack_qty']) && $data['pack_qty'] !== null
            ? (float) $data['pack_qty']
            : $unitsReceived;

        $split = $this->splitLpoReceiveQty($txn, $incomingPack);

        $txn->received_qty = (float) ($txn->received_qty ?? 0) + $incomingPack;
        $txn->offer_qty = (float) ($txn->offer_qty ?? 0) + $split['bonus'];
        $txn->save();
    }

    protected function receiveBatchTrackingEnabled(User $user): bool
    {
        $gate = app(ErpContext::class)->gateForUser($user);
        $inventory = $gate->moduleSettings('inventory');

        return filter_var($inventory['enable_receive_batch_tracking'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }
}
