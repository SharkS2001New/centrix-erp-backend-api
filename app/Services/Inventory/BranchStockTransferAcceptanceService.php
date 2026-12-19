<?php

namespace App\Services\Inventory;

use App\Http\Controllers\Api\V1\Operations\Concerns\HandlesInventory;
use App\Models\ActionRequest;
use App\Models\BranchStockTransfer;
use App\Models\InventoryTransaction;
use App\Models\User;
use App\Services\Audit\OperationalAuditService;
use App\Services\Auth\UserAccessService;
use App\Services\Auth\UserPermissionService;
use App\Services\Erp\ErpContext;
use App\Services\Notifications\ActionRequestService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BranchStockTransferAcceptanceService
{
    use HandlesInventory;

    public const ACTION_TYPE = 'branch_stock_transfer_acceptance';

    public function __construct(
        protected UserAccessService $access,
        protected UserPermissionService $permissions,
    ) {}

    public function isEnabled(User $user): bool
    {
        $settings = app(ErpContext::class)->gateForUser($user)->moduleSettings('inventory');

        return (bool) ($settings['branch_transfer_acceptance_enabled'] ?? false);
    }

    /** @param  Collection<int, BranchStockTransfer>  $transfers */
    public function requestAcceptance(User $requester, Collection $transfers): ActionRequest
    {
        $first = $transfers->first();
        if (! $first || $transfers->isEmpty()) {
            throw ValidationException::withMessages([
                'items' => ['At least one transfer item is required.'],
            ]);
        }

        $fromBranchName = $first->fromBranch?->branch_name ?? 'another branch';
        $items = $transfers->map(function (BranchStockTransfer $transfer): array {
            $product = $transfer->product;

            return [
                'product_code' => (string) $transfer->product_code,
                'product_name' => (string) ($product?->product_name ?? $transfer->product_code),
                'quantity' => (float) $transfer->quantity,
                'from_location' => (string) $transfer->from_location,
                'to_location' => (string) $transfer->to_location,
            ];
        })->values()->all();
        $itemSummary = collect($items)
            ->map(fn (array $item) => "{$item['quantity']} × {$item['product_name']} ({$item['product_code']})")
            ->implode('; ');

        return app(ActionRequestService::class)->requestApproval($requester, [
            'type' => self::ACTION_TYPE,
            'module' => 'inventory',
            'reference_type' => 'branch_stock_transfer_batch',
            'reference_id' => (int) $first->id,
            'approver_permission' => 'inventory.manage',
            'title' => "Accept Stock transfer from {$fromBranchName}",
            'message' => "Review stock transfer from {$fromBranchName}: {$itemSummary}.",
            'reason' => $first->notes,
            'severity' => 'warning',
            'action_url' => '/inventory/transfers',
            'allow_duplicate_reference' => true,
            'payload' => [
                'from_branch_id' => (int) $first->from_branch_id,
                'from_branch_name' => $fromBranchName,
                'to_branch_id' => (int) $first->to_branch_id,
                'transfer_ids' => $transfers->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
                'items' => $items,
                'action_url' => '/inventory/transfers',
            ],
        ]);
    }

    public function canApprove(User $user, ActionRequest $request): bool
    {
        if (
            (int) $user->organization_id !== (int) $request->organization_id
            || ! $this->permissions->hasPermission($user, 'inventory.manage')
        ) {
            return false;
        }

        $toBranchId = (int) ($request->payload['to_branch_id'] ?? 0);
        $limitedBranchId = $this->access->branchId($user);

        return $toBranchId > 0
            && ($limitedBranchId === null || $limitedBranchId === $toBranchId);
    }

    public function accept(ActionRequest $request, User $approver): void
    {
        if (! $this->canApprove($approver, $request)) {
            throw ValidationException::withMessages([
                'action_request' => ['You cannot accept this branch stock transfer.'],
            ]);
        }

        $payload = $request->payload ?? [];
        $transferIds = array_values(array_unique(array_map('intval', $payload['transfer_ids'] ?? [])));
        $toBranchId = (int) ($payload['to_branch_id'] ?? 0);
        if ($transferIds === [] || $toBranchId <= 0) {
            throw ValidationException::withMessages([
                'action_request' => ['The transfer request is incomplete. Contact your administrator.'],
            ]);
        }

        DB::transaction(function () use ($request, $approver, $transferIds, $toBranchId): void {
            $transfers = BranchStockTransfer::query()
                ->where('organization_id', (int) $request->organization_id)
                ->whereIn('id', $transferIds)
                ->orderBy('product_code')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if (
                $transfers->count() !== count($transferIds)
                || $transfers->contains(fn (BranchStockTransfer $transfer) => $transfer->status !== 'pending'
                    || (int) $transfer->to_branch_id !== $toBranchId
                    || (int) $transfer->from_branch_id !== (int) ($request->payload['from_branch_id'] ?? 0)
                )
            ) {
                throw ValidationException::withMessages([
                    'status' => ['This transfer is no longer pending or its items do not match.'],
                ]);
            }

            foreach ($transfers as $transfer) {
                $sourceMovement = InventoryTransaction::query()
                    ->where('reference_type', 'branch_transfer')
                    ->where('reference_id', (int) $transfer->id)
                    ->where('branch_id', (int) $transfer->from_branch_id)
                    ->where('quantity_change', '<', 0)
                    ->firstOrFail();

                $this->postStockLedger([
                    'organization_id' => (int) $request->organization_id,
                    'branch_id' => (int) $transfer->to_branch_id,
                    'product_code' => (string) $transfer->product_code,
                    'stock_location' => (string) $transfer->to_location,
                    'transaction_type' => 'TRANSFER',
                    'reference_type' => 'branch_transfer',
                    'reference_id' => (int) $transfer->id,
                    'quantity_change' => abs((float) $transfer->quantity),
                    'unit_cost' => $sourceMovement->unit_cost,
                    'created_by' => (int) $approver->id,
                    'notes' => "In from branch {$transfer->from_branch_id}: "
                        .($transfer->notes ?: "Branch transfer #{$transfer->id}"),
                    'lot_source_transaction_id' => (int) $sourceMovement->id,
                ], true);

                $transfer->update([
                    'status' => 'accepted',
                    'accepted_by' => (int) $approver->id,
                    'accepted_at' => now(),
                ]);

                app(OperationalAuditService::class)->logStockMovement(
                    $approver,
                    'branch_transfer_accepted',
                    [
                        'transfer_id' => (int) $transfer->id,
                        'product_code' => (string) $transfer->product_code,
                        'from_branch_id' => (int) $transfer->from_branch_id,
                        'to_branch_id' => (int) $transfer->to_branch_id,
                        'quantity' => (float) $transfer->quantity,
                        'action_request_id' => (int) $request->id,
                    ],
                );
            }
        });
    }

    public function reject(ActionRequest $request, User $approver, ?string $reason = null): void
    {
        if (! $this->canApprove($approver, $request)) {
            throw ValidationException::withMessages([
                'action_request' => ['You cannot reject this branch stock transfer.'],
            ]);
        }

        $payload = $request->payload ?? [];
        $transferIds = array_values(array_unique(array_map('intval', $payload['transfer_ids'] ?? [])));
        $fromBranchId = (int) ($payload['from_branch_id'] ?? 0);
        $toBranchId = (int) ($payload['to_branch_id'] ?? 0);
        if ($transferIds === [] || $fromBranchId <= 0 || $toBranchId <= 0) {
            throw ValidationException::withMessages([
                'action_request' => ['The transfer request is incomplete. Contact your administrator.'],
            ]);
        }

        DB::transaction(function () use (
            $request,
            $approver,
            $reason,
            $transferIds,
            $fromBranchId,
            $toBranchId,
        ): void {
            $transfers = BranchStockTransfer::query()
                ->where('organization_id', (int) $request->organization_id)
                ->whereIn('id', $transferIds)
                ->orderBy('product_code')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if (
                $transfers->count() !== count($transferIds)
                || $transfers->contains(fn (BranchStockTransfer $transfer) => $transfer->status !== 'pending'
                    || (int) $transfer->from_branch_id !== $fromBranchId
                    || (int) $transfer->to_branch_id !== $toBranchId)
            ) {
                throw ValidationException::withMessages([
                    'status' => ['This transfer is no longer pending or its items do not match.'],
                ]);
            }

            foreach ($transfers as $transfer) {
                $sourceMovement = InventoryTransaction::query()
                    ->where('reference_type', 'branch_transfer')
                    ->where('reference_id', (int) $transfer->id)
                    ->where('branch_id', $fromBranchId)
                    ->where('quantity_change', '<', 0)
                    ->firstOrFail();

                $this->postStockLedger([
                    'organization_id' => (int) $request->organization_id,
                    'branch_id' => $fromBranchId,
                    'product_code' => (string) $transfer->product_code,
                    'stock_location' => (string) $transfer->from_location,
                    'transaction_type' => 'TRANSFER',
                    'reference_type' => 'branch_transfer_reversal',
                    'reference_id' => (int) $transfer->id,
                    'quantity_change' => abs((float) $transfer->quantity),
                    'unit_cost' => $sourceMovement->unit_cost,
                    'created_by' => (int) $approver->id,
                    'notes' => 'Rejected branch transfer #'.(int) $transfer->id
                        .(trim((string) $reason) !== '' ? ': '.trim((string) $reason) : ''),
                    'lot_source_transaction_id' => (int) $sourceMovement->id,
                ]);

                $transfer->update(['status' => 'rejected']);

                app(OperationalAuditService::class)->logStockMovement(
                    $approver,
                    'branch_transfer_rejected',
                    [
                        'transfer_id' => (int) $transfer->id,
                        'product_code' => (string) $transfer->product_code,
                        'from_branch_id' => $fromBranchId,
                        'to_branch_id' => $toBranchId,
                        'quantity' => (float) $transfer->quantity,
                        'action_request_id' => (int) $request->id,
                        'reason' => $reason,
                    ],
                );
            }
        });
    }
}
