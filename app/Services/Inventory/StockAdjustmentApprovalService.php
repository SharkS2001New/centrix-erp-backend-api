<?php

namespace App\Services\Inventory;

use App\Http\Controllers\Api\V1\Operations\Concerns\HandlesInventory;
use App\Models\ActionRequest;
use App\Models\InventoryTransaction;
use App\Models\Product;
use App\Models\User;
use App\Services\Accounting\InventoryMovementJournalService;
use App\Services\Audit\OperationalAuditService;
use App\Services\Auth\UserAccessService;
use App\Services\Auth\UserPermissionService;
use App\Services\Erp\CapabilityGate;
use App\Services\Erp\ErpContext;
use App\Services\Notifications\ActionRequestService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockAdjustmentApprovalService
{
    use HandlesInventory;

    public function __construct(
        protected UserPermissionService $permissions,
        protected UserAccessService $access,
    ) {}

    public function approvalEnabled(CapabilityGate $gate): bool
    {
        $settings = $gate->moduleSettings('inventory');

        return ! empty($settings['stock_adjustment_approval_enabled']);
    }

    public function canDirectAdjust(User $user): bool
    {
        return $this->permissions->canDirectManageInventory($user);
    }

    public function canApprove(User $user): bool
    {
        return $this->permissions->canApproveInventoryOperations($user);
    }

    /** @param  array<string, mixed>  $data */
    public function requestAdjustment(User $user, array $data, CapabilityGate $gate): ActionRequest
    {
        if (! $this->approvalEnabled($gate)) {
            throw ValidationException::withMessages([
                'authorization' => 'Stock adjustment approval is not enabled.',
            ]);
        }

        if ($this->canDirectAdjust($user)) {
            throw ValidationException::withMessages([
                'authorization' => 'You can post stock adjustments directly.',
            ]);
        }

        $this->access->assertBranchAccess($user, (int) $data['branch_id']);

        $product = Product::query()
            ->where('organization_id', $user->organization_id)
            ->where('product_code', $data['product_code'])
            ->first();
        if (! $product || ! $product->manage_stock) {
            throw ValidationException::withMessages([
                'product_code' => ['This product does not manage stock. Stock cannot be reconciled.'],
            ]);
        }
        app(SerializedInventoryService::class)->assertAdjustmentPayload(
            $product,
            (float) $data['quantity_change'],
            $data['serial_units'] ?? [],
            $data['serial_unit_ids'] ?? [],
            $data['serial_disposition'] ?? null,
        );
        $productName = $product?->product_name ?? $data['product_code'];
        $requesterName = $user->full_name ?: $user->username;
        $qty = (float) $data['quantity_change'];
        $qtyLabel = ($qty > 0 ? '+' : '').rtrim(rtrim(number_format($qty, 4, '.', ''), '0'), '.');

        return app(ActionRequestService::class)->requestApproval($user, [
            'type' => 'stock_adjustment',
            'module' => 'inventory',
            'reference_type' => 'stock_adjustment_request',
            'reference_id' => 0,
            'approver_permission' => 'inventory.manage',
            'title' => 'Stock adjustment approval required',
            'message' => "{$requesterName} requested {$qtyLabel} adjustment for {$productName}.",
            'reason' => $data['notes'] ?? null,
            'severity' => 'warning',
            'action_url' => '/inventory/adjustments',
            'allow_duplicate_reference' => true,
            'payload' => [
                'branch_id' => (int) $data['branch_id'],
                'product_code' => (string) $data['product_code'],
                'product_name' => $productName,
                'stock_location' => (string) $data['stock_location'],
                'quantity_change' => $qty,
                'notes' => $data['notes'] ?? null,
                'batch_no' => $data['batch_no'] ?? null,
                'expiry_date' => $data['expiry_date'] ?? null,
                'serial_units' => $data['serial_units'] ?? [],
                'serial_unit_ids' => $data['serial_unit_ids'] ?? [],
                'serial_disposition' => $data['serial_disposition'] ?? null,
                'action_url' => '/inventory/adjustments',
            ],
        ]);
    }

    public function applyFromActionRequest(ActionRequest $request, User $approver): InventoryTransaction
    {
        $payload = $request->payload ?? [];
        $this->access->assertBranchAccess($approver, (int) ($payload['branch_id'] ?? 0));

        return DB::transaction(function () use ($payload, $request, $approver) {
            $product = Product::query()
                ->where('organization_id', $approver->organization_id)
                ->where('product_code', (string) $payload['product_code'])
                ->firstOrFail();
            if (! $product->manage_stock) {
                throw ValidationException::withMessages([
                    'product_code' => ['This product does not manage stock. Stock cannot be reconciled.'],
                ]);
            }

            $serialRows = $payload['serial_units'] ?? [];
            $serialUnitIds = $payload['serial_unit_ids'] ?? [];
            $serializedInventory = app(SerializedInventoryService::class);
            $unitIds = $serializedInventory->prepareAdjustmentUnits(
                $product,
                (int) $payload['branch_id'],
                (string) $payload['stock_location'],
                (float) $payload['quantity_change'],
                $serialRows,
                $serialUnitIds,
                (int) $request->requested_by,
                $payload['serial_disposition'] ?? null,
            );
            $allowBelowStock = $this->organizationAllowsBelowStock($approver->organization_id);
            $ledgerData = $this->withProductUnitCost([
                'branch_id' => (int) $payload['branch_id'],
                'product_code' => (string) $payload['product_code'],
                'stock_location' => (string) $payload['stock_location'],
                'quantity_change' => (float) $payload['quantity_change'],
                'serial_unit_ids' => $unitIds,
                'notes' => $payload['notes'] ?? $request->reason,
                'batch_no' => $payload['batch_no'] ?? null,
                'expiry_date' => $payload['expiry_date'] ?? null,
                'transaction_type' => 'ADJUSTMENT',
                'reference_type' => 'adjustment',
                'created_by' => (int) $request->requested_by,
            ], (int) $approver->organization_id);

            $txn = $this->postStockLedger($ledgerData, $allowBelowStock);
            $qtyChange = (float) $payload['quantity_change'];
            $serializedInventory->completeAdjustmentUnits(
                $unitIds,
                (int) $approver->organization_id,
                (int) $request->requested_by,
                $qtyChange,
                (int) $txn->id,
                $payload['serial_disposition'] ?? 'lost',
            );

            $movementType = $qtyChange >= 0
                ? InventoryMovementJournalService::MOVEMENT_INCREASE
                : InventoryMovementJournalService::MOVEMENT_SHRINKAGE;
            $gate = app(ErpContext::class)->gateForUser($approver);
            $this->postInventoryMovementJournal(
                $approver,
                $gate,
                $movementType,
                abs($qtyChange),
                isset($ledgerData['unit_cost']) ? (float) $ledgerData['unit_cost'] : null,
                'ADJ-'.$txn->id,
                'Stock adjustment #'.$txn->id,
                (int) $payload['branch_id'],
                'adjustment',
                (int) $txn->id,
                (string) $payload['product_code'],
            );

            app(OperationalAuditService::class)->logStockMovement($approver, 'adjustment_approved', [
                'product_code' => (string) $payload['product_code'],
                'branch_id' => (int) $payload['branch_id'],
                'stock_location' => (string) $payload['stock_location'],
                'quantity_change' => (float) $payload['quantity_change'],
                'action_request_id' => (int) $request->id,
                'transaction_id' => (int) $txn->id,
            ]);

            return $txn;
        });
    }
}
