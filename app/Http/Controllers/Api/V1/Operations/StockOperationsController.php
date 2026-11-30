<?php

namespace App\Http\Controllers\Api\V1\Operations;

use App\Http\Controllers\Api\V1\Operations\Concerns\HandlesInventory;
use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\StockAdjustRequest;
use App\Models\Product;
use App\Services\Accounting\InventoryMovementJournalService;
use App\Services\Audit\OperationalAuditService;
use App\Services\Auth\UserAccessService;
use App\Services\Erp\ErpContext;
use App\Services\Inventory\SerializedInventoryService;
use App\Services\Inventory\StockAdjustmentApprovalService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockOperationsController extends Controller
{
    use HandlesInventory;

    public function __construct(
        protected UserAccessService $access,
        protected StockAdjustmentApprovalService $approval,
        protected ErpContext $erp,
    ) {}

    public function availability(Request $request)
    {
        $data = $request->validate([
            'product_code' => 'required|string|exists:products,product_code',
            'branch_id' => 'required|integer|exists:branches,id',
            'location' => 'nullable|in:shop,store',
        ]);
        $user = $request->user();
        if ($user) {
            $this->access->assertBranchAccess($user, (int) $data['branch_id']);
        }
        $loc = $data['location'] ?? 'shop';

        return response()->json([
            'product_code' => $data['product_code'],
            'branch_id' => $data['branch_id'],
            'location' => $loc,
            'on_hand' => $this->stockOnHand($data['product_code'], $data['branch_id'], $loc),
            'reserved' => $this->stockReserved($data['product_code'], $data['branch_id'], $loc),
            'available' => $this->stockNetAvailable($data['product_code'], $data['branch_id'], $loc),
        ]);
    }

    public function adjust(StockAdjustRequest $request)
    {
        $data = $request->validated();
        $user = $request->user();
        abort_unless($user, 401);

        $product = Product::query()
            ->where('organization_id', $user->organization_id)
            ->where('product_code', $data['product_code'])
            ->first(['manage_stock', 'track_imei', 'product_code', 'organization_id']);
        if (! $product || ! $product->manage_stock) {
            throw ValidationException::withMessages([
                'product_code' => ['This product does not manage stock. Stock cannot be reconciled.'],
            ]);
        }
        $serializedInventory = app(SerializedInventoryService::class);
        $serialRows = $data['serial_units'] ?? [];
        $serialUnitIds = $data['serial_unit_ids'] ?? [];

        $gate = $this->erp->gateForUser($user);

        if ($this->approval->approvalEnabled($gate) && ! $this->approval->canDirectAdjust($user)) {
            throw ValidationException::withMessages([
                'authorization' => 'Stock adjustments require manager approval. Submit a request instead.',
            ]);
        }

        $this->access->assertBranchAccess($user, (int) $data['branch_id']);

        $txn = DB::transaction(function () use (
            $data,
            $user,
            $gate,
            $product,
            $serializedInventory,
            $serialRows,
            $serialUnitIds,
        ) {
            $unitIds = $serializedInventory->prepareAdjustmentUnits(
                $product,
                (int) $data['branch_id'],
                (string) $data['stock_location'],
                (float) $data['quantity_change'],
                $serialRows,
                $serialUnitIds,
                (int) $user->id,
                $data['serial_disposition'] ?? null,
            );
            $allowBelowStock = $this->organizationAllowsBelowStock($user->organization_id);
            $ledgerData = $this->withProductUnitCost([
                ...$data,
                'serial_unit_ids' => $unitIds,
                'transaction_type' => 'ADJUSTMENT',
                'reference_type' => 'adjustment',
                'created_by' => $user->id,
            ], (int) $user->organization_id);

            $txn = $this->postStockLedger($ledgerData, $allowBelowStock);
            $qtyChange = (float) $data['quantity_change'];
            $serializedInventory->completeAdjustmentUnits(
                $unitIds,
                (int) $user->organization_id,
                (int) $user->id,
                $qtyChange,
                (int) $txn->id,
                $data['serial_disposition'] ?? 'lost',
            );

            $movementType = $qtyChange >= 0
                ? InventoryMovementJournalService::MOVEMENT_INCREASE
                : InventoryMovementJournalService::MOVEMENT_SHRINKAGE;
            $this->postInventoryMovementJournal(
                $user,
                $gate,
                $movementType,
                abs($qtyChange),
                isset($ledgerData['unit_cost']) ? (float) $ledgerData['unit_cost'] : null,
                'ADJ-'.$txn->id,
                'Stock adjustment #'.$txn->id,
                (int) $data['branch_id'],
                'adjustment',
                (int) $txn->id,
                (string) $data['product_code'],
            );

            app(OperationalAuditService::class)->logStockMovement($user, 'adjustment', [
                'product_code' => $data['product_code'],
                'branch_id' => (int) $data['branch_id'],
                'stock_location' => $data['stock_location'] ?? 'shop',
                'quantity_change' => (float) $data['quantity_change'],
                'transaction_id' => (int) $txn->id,
            ]);

            return $txn;
        });

        return response()->json($txn, 201);
    }

    public function requestAdjust(StockAdjustRequest $request)
    {
        $user = $request->user();
        abort_unless($user, 401);

        $data = $request->validated();
        $gate = $this->erp->gateForUser($user);
        $actionRequest = $this->approval->requestAdjustment($user, $data, $gate);

        return response()->json([
            'message' => 'Stock adjustment submitted for manager approval.',
            'pending_approval' => true,
            'action_request_id' => (int) $actionRequest->id,
        ], 202);
    }
}
