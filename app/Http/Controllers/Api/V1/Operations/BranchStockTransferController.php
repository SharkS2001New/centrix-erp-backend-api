<?php

namespace App\Http\Controllers\Api\V1\Operations;

use App\Http\Controllers\Api\V1\Operations\Concerns\HandlesInventory;
use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\BranchStockTransferRequest;
use App\Http\Requests\Inventory\BulkBranchStockTransferRequest;
use App\Models\Branch;
use App\Models\BranchStockTransfer;
use App\Models\CurrentStock;
use App\Models\Product;
use App\Models\StockReservation;
use App\Models\User;
use App\Services\Audit\OperationalAuditService;
use App\Services\Auth\UserAccessService;
use App\Services\Inventory\BranchStockTransferAcceptanceService;
use App\Services\Inventory\StockValuationService;
use App\Services\Notifications\AdminNotificationService;
use App\Services\Notifications\InAppNotificationEvents;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class BranchStockTransferController extends Controller
{
    use HandlesInventory;

    public function index(Request $request)
    {
        $user = $request->user();
        $orgId = (int) $user->organization_id;
        $access = app(UserAccessService::class);

        $query = BranchStockTransfer::query()
            ->with(['fromBranch:id,branch_name,branch_code', 'toBranch:id,branch_name,branch_code', 'product:product_code,product_name'])
            ->where('organization_id', $orgId)
            ->orderByDesc('id');

        $limitedBranch = $access->branchId($user);
        if ($limitedBranch !== null) {
            $query->where(function ($q) use ($limitedBranch) {
                $q->where('from_branch_id', $limitedBranch)->orWhere('to_branch_id', $limitedBranch);
            });
        } else {
            $branchId = $request->input('filter.branch_id', $request->input('branch_id'));
            if ($branchId !== null && $branchId !== '') {
                $branchId = (int) $branchId;
                $access->assertBranchInOrganization($user, $branchId, $request);
                $query->where(function ($q) use ($branchId) {
                    $q->where('from_branch_id', $branchId)->orWhere('to_branch_id', $branchId);
                });
            }
            if ($from = $request->input('filter.from_branch_id', $request->input('from_branch_id'))) {
                $access->assertBranchInOrganization($user, (int) $from, $request);
                $query->where('from_branch_id', (int) $from);
            }
            if ($to = $request->input('filter.to_branch_id', $request->input('to_branch_id'))) {
                $access->assertBranchInOrganization($user, (int) $to, $request);
                $query->where('to_branch_id', (int) $to);
            }
        }

        return response()->json([
            'data' => $query->limit(200)->get(),
        ]);
    }

    public function branches(Request $request)
    {
        $user = $request->user();
        $access = app(UserAccessService::class);
        $organizationId = $access->organizationId($user, $request);
        if (! $organizationId || (! $access->isOrgWide($user) && $access->branchId($user) === null)) {
            abort(403, 'A branch assignment is required to transfer stock between branches.');
        }

        return response()->json([
            'data' => Branch::query()
                ->where('organization_id', $organizationId)
                ->where('is_active', true)
                ->orderBy('branch_name')
                ->get(['id', 'branch_name']),
        ]);
    }

    public function store(BranchStockTransferRequest $request)
    {
        $data = $request->validated();
        $user = $request->user();
        $acceptance = app(BranchStockTransferAcceptanceService::class);
        $pendingAcceptance = $acceptance->isEnabled($user);
        $result = DB::transaction(function () use ($data, $user, $acceptance, $pendingAcceptance) {
            $transfer = $this->transferBetweenBranches($data, $user, $pendingAcceptance);
            if ($pendingAcceptance) {
                $acceptance->requestAcceptance($user, collect([$transfer]));
            }

            return $transfer;
        });
        app(OperationalAuditService::class)->logStockMovement($user, 'branch_transfer', [
            'transfer_id' => (int) $result->id,
            'product_code' => (string) $result->product_code,
            'from_branch_id' => (int) $result->from_branch_id,
            'to_branch_id' => (int) $result->to_branch_id,
            'from_location' => (string) $result->from_location,
            'to_location' => (string) $result->to_location,
            'quantity' => (float) $result->quantity,
        ]);
        if (! $pendingAcceptance) {
            app(AdminNotificationService::class)->notifyPermission($user, 'inventory.manage', [
                'type' => 'info',
                'severity' => 'warning',
                'title' => 'Branch stock transfer posted',
                'message' => ($user->full_name ?: $user->username)." transferred {$result->quantity} {$result->product_code} between branches.",
                'action_url' => '/inventory/transfers',
            ], InAppNotificationEvents::STOCK_TRANSFER);
        }

        return response()->json($result, 201);
    }

    public function storeMany(BulkBranchStockTransferRequest $request)
    {
        $data = $request->validated();
        $user = $request->user();
        $organizationId = (int) ($user->organization_id ?? 0);
        $items = collect($data['items'])
            ->map(fn (array $item) => [
                'product_code' => trim((string) $item['product_code']),
                'quantity' => (float) $item['quantity'],
            ])
            ->values();
        $acceptance = app(BranchStockTransferAcceptanceService::class);
        $pendingAcceptance = $acceptance->isEnabled($user);
        $productCodes = $items->pluck('product_code')->all();
        if (count(array_unique($productCodes)) !== count($productCodes)) {
            throw ValidationException::withMessages([
                'items' => ['A product can only be added once to a transfer.'],
            ]);
        }

        try {
            $transfers = DB::transaction(function () use (
                $data,
                $items,
                $productCodes,
                $user,
                $organizationId,
                $acceptance,
                $pendingAcceptance,
            ) {
                $branchCount = Branch::query()
                    ->where('organization_id', $organizationId)
                    ->whereIn('id', [(int) $data['from_branch_id'], (int) $data['to_branch_id']])
                    ->where('is_active', true)
                    ->count();
                if ($branchCount !== 2) {
                    throw ValidationException::withMessages([
                        'to_branch_id' => ['Choose active source and destination branches in your organization.'],
                    ]);
                }

                $products = Product::query()
                    ->where('organization_id', $organizationId)
                    ->whereIn('product_code', $productCodes)
                    ->orderBy('product_code')
                    ->lockForUpdate()
                    ->get(['product_code']);
                if ($products->count() !== count($productCodes)) {
                    throw ValidationException::withMessages([
                        'items' => ['One or more selected products are unavailable in your organization.'],
                    ]);
                }

                $transfers = [];
                foreach ($items as $item) {
                    $transfers[] = $this->transferBetweenBranches([
                        'from_branch_id' => (int) $data['from_branch_id'],
                        'to_branch_id' => (int) $data['to_branch_id'],
                        'product_code' => $item['product_code'],
                        'quantity' => $item['quantity'],
                        'from_location' => (string) $data['from_location'],
                        'to_location' => (string) $data['to_location'],
                        'notes' => $data['notes'] ?? null,
                    ], $user, $pendingAcceptance);
                }

                if ($pendingAcceptance) {
                    $acceptance->requestAcceptance($user, collect($transfers));
                }

                return $transfers;
            });
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'items' => [$exception->getMessage()],
            ]);
        }

        foreach ($transfers as $transfer) {
            app(OperationalAuditService::class)->logStockMovement($user, 'branch_transfer', [
                'transfer_id' => (int) $transfer->id,
                'product_code' => (string) $transfer->product_code,
                'from_branch_id' => (int) $transfer->from_branch_id,
                'to_branch_id' => (int) $transfer->to_branch_id,
                'from_location' => (string) $transfer->from_location,
                'to_location' => (string) $transfer->to_location,
                'quantity' => (float) $transfer->quantity,
            ]);
        }

        if (! $pendingAcceptance) {
            app(AdminNotificationService::class)->notifyPermission($user, 'inventory.manage', [
                'type' => 'info',
                'severity' => 'warning',
                'title' => 'Branch stock transfer posted',
                'message' => ($user->full_name ?: $user->username)
                    .' transferred '.count($transfers).' products between branches.',
                'action_url' => '/inventory/transfers',
            ], InAppNotificationEvents::STOCK_TRANSFER);
        }

        return response()->json([
            'data' => $transfers,
            'transferred_items' => count($transfers),
            'message' => $pendingAcceptance
                ? 'Stock transfer is pending acceptance by the destination branch.'
                : 'Stock transferred between branches.',
        ], 201);
    }

    public function bulkMoveProducts(Request $request)
    {
        $operation = (string) $request->input('operation', 'move');
        $maxProducts = $operation === 'assign_unassigned' ? 500 : 100;
        $data = $request->validate([
            'operation' => 'sometimes|in:move,assign_unassigned',
            'from_branch_id' => $operation === 'assign_unassigned'
                ? 'prohibited'
                : 'required|integer|different:to_branch_id',
            'to_branch_id' => 'required|integer',
            'product_codes' => ['required', 'array', 'min:1', 'max:'.$maxProducts],
            'product_codes.*' => 'required|string|max:100|distinct',
        ]);
        $operation = (string) ($data['operation'] ?? 'move');

        $user = $request->user();
        $access = app(UserAccessService::class);
        $organizationId = (int) ($user->organization_id ?? 0);
        if ($organizationId <= 0 || ! $access->isOrgWide($user)) {
            abort(403, 'Only organization-wide users can assign or move products between branches.');
        }

        $fromBranchId = $operation === 'move' ? (int) $data['from_branch_id'] : null;
        $toBranchId = (int) $data['to_branch_id'];
        $branchIdsToValidate = $fromBranchId === null
            ? [$toBranchId]
            : [$fromBranchId, $toBranchId];
        $branches = Branch::query()
            ->where('organization_id', $organizationId)
            ->whereIn('id', $branchIdsToValidate)
            ->where('is_active', true)
            ->get()
            ->keyBy('id');
        if ($branches->count() !== count($branchIdsToValidate)) {
            throw ValidationException::withMessages([
                'to_branch_id' => ['Choose an active destination branch in your organization.'],
            ]);
        }

        $access->assertBranchAccess($user, $toBranchId);
        if ($fromBranchId !== null) {
            $access->assertBranchAccess($user, $fromBranchId);
        }

        $productCodes = collect($data['product_codes'])
            ->map(fn ($code) => trim((string) $code))
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();
        if ($productCodes === []) {
            throw ValidationException::withMessages([
                'product_codes' => ['Select at least one product.'],
            ]);
        }

        $branchIds = $fromBranchId === null
            ? []
            : Branch::query()
                ->where('organization_id', $organizationId)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

        [$products, $transfers] = DB::transaction(function () use (
            $user,
            $organizationId,
            $operation,
            $fromBranchId,
            $toBranchId,
            $productCodes,
            $branchIds,
        ): array {
            $products = Product::query()
                ->where('organization_id', $organizationId)
                ->whereNull('deleted_at')
                ->whereIn('product_code', $productCodes)
                ->orderBy('product_code')
                ->lockForUpdate()
                ->get();

            if ($products->count() !== count($productCodes)) {
                throw ValidationException::withMessages([
                    'product_codes' => ['One or more selected products are unavailable. Refresh the catalogue and try again.'],
                ]);
            }

            if ($operation === 'assign_unassigned') {
                $alreadyAssigned = $products
                    ->filter(fn (Product $product) => $product->branch_id !== null)
                    ->pluck('product_code')
                    ->all();
                if ($alreadyAssigned !== []) {
                    throw ValidationException::withMessages([
                        'product_codes' => [
                            'Assign-only accepts products with no branch assignment. Filter for unassigned products and try again: '
                            .implode(', ', $alreadyAssigned).'.',
                        ],
                    ]);
                }

                foreach ($products as $product) {
                    $keyName = $product->getKeyName();
                    $product->setKeyName('id');
                    try {
                        $product->forceFill([
                            'branch_id' => $toBranchId,
                            'updated_by' => $user->id,
                        ])->save();
                    } finally {
                        $product->setKeyName($keyName);
                    }
                }

                return [$products, []];
            }

            $serializedProducts = $products
                ->filter(fn (Product $product) => (bool) $product->track_imei)
                ->pluck('product_code')
                ->all();
            if ($serializedProducts !== []) {
                throw ValidationException::withMessages([
                    'product_codes' => [
                        'IMEI-tracked products must be moved through serialized stock workflows: '
                        .implode(', ', $serializedProducts).'.',
                    ],
                ]);
            }

            $lockBranchIds = [$fromBranchId, $toBranchId];
            sort($lockBranchIds);
            foreach ($productCodes as $productCode) {
                foreach ($lockBranchIds as $branchId) {
                    $this->lockCurrentStockForUpdate($productCode, $branchId);
                }
            }

            $stockRows = CurrentStock::query()
                ->whereIn('branch_id', $branchIds)
                ->whereIn('product_code', $productCodes)
                ->orderBy('branch_id')
                ->orderBy('product_code')
                ->lockForUpdate()
                ->get();

            $hasActiveReservations = StockReservation::query()
                ->where('organization_id', $organizationId)
                ->whereIn('branch_id', $branchIds)
                ->whereIn('product_code', $productCodes)
                ->whereNull('released_at')
                ->where(function ($query) {
                    $query->whereNull('expires_at')
                        ->orWhere('expires_at', '>', now());
                })
                ->exists();
            if ($hasActiveReservations) {
                throw ValidationException::withMessages([
                    'product_codes' => ['At least one selected product has active stock reservations. Clear the reservations before moving products.'],
                ]);
            }

            $blockedCodes = [];
            foreach ($stockRows as $stock) {
                $shop = (float) $stock->shop_quantity;
                $store = (float) $stock->store_quantity;
                if ($shop < -0.0001 || $store < -0.0001) {
                    $blockedCodes[] = (string) $stock->product_code;
                }
            }
            if ($blockedCodes !== []) {
                throw ValidationException::withMessages([
                    'product_codes' => [
                        'Resolve negative stock balances before moving these products: '
                        .implode(', ', array_values(array_unique($blockedCodes))).'.',
                    ],
                ]);
            }

            $stockByCode = $stockRows->keyBy(
                fn (CurrentStock $stock) => $stock->product_code.'|'.$stock->branch_id,
            );
            $transferRecords = [];
            foreach ($productCodes as $productCode) {
                $stock = $stockByCode->get($productCode.'|'.$fromBranchId);
                if (! $stock) {
                    continue;
                }
                foreach (['shop', 'store'] as $location) {
                    $quantity = (float) ($location === 'shop'
                        ? $stock->shop_quantity
                        : $stock->store_quantity);
                    if ($quantity <= 0.0001) {
                        continue;
                    }

                    $transferRecords[] = $this->transferBetweenBranches([
                        'from_branch_id' => $fromBranchId,
                        'to_branch_id' => $toBranchId,
                        'product_code' => $productCode,
                        'quantity' => $quantity,
                        'from_location' => $location,
                        'to_location' => $location,
                        'notes' => 'Bulk product branch move',
                    ], $user);
                }
            }

            foreach ($products as $product) {
                $keyName = $product->getKeyName();
                $product->setKeyName('id');
                try {
                    $product->forceFill([
                        'branch_id' => $toBranchId,
                        'updated_by' => $user->id,
                    ])->save();
                } finally {
                    $product->setKeyName($keyName);
                }
            }

            return [$products, $transferRecords];
        });

        foreach ($transfers as $transfer) {
            app(OperationalAuditService::class)->logStockMovement($user, 'branch_transfer', [
                'transfer_id' => (int) $transfer->id,
                'product_code' => (string) $transfer->product_code,
                'from_branch_id' => (int) $transfer->from_branch_id,
                'to_branch_id' => (int) $transfer->to_branch_id,
                'from_location' => (string) $transfer->from_location,
                'to_location' => (string) $transfer->to_location,
                'quantity' => (float) $transfer->quantity,
            ]);
        }

        if ($transfers !== []) {
            app(AdminNotificationService::class)->notifyPermission($user, 'inventory.manage', [
                'type' => 'info',
                'severity' => 'warning',
                'title' => 'Bulk product branch move posted',
                'message' => ($user->full_name ?: $user->username)
                    .' moved stock for '.count($productCodes).' products to branch '
                    .($branches[$toBranchId]->branch_name ?? $toBranchId).'.',
                'action_url' => '/inventory/transfers',
            ], InAppNotificationEvents::STOCK_TRANSFER);
        }

        return response()->json([
            'moved_products' => $operation === 'move' ? $products->count() : 0,
            'assigned_products' => $operation === 'assign_unassigned' ? $products->count() : 0,
            'stock_transfers' => count($transfers),
            'destination_branch_id' => $toBranchId,
        ]);
    }

    public function assignUnassignedProducts(Request $request)
    {
        $request->merge(['operation' => 'assign_unassigned']);

        return $this->bulkMoveProducts($request);
    }

    /** @param  array<string, mixed>  $data */
    protected function transferBetweenBranches(array $data, User $user, bool $pendingAcceptance = false): BranchStockTransfer
    {
        $fromBranchId = (int) $data['from_branch_id'];
        $toBranchId = (int) $data['to_branch_id'];
        $productCode = (string) $data['product_code'];
        $quantity = (float) $data['quantity'];
        $fromLocation = (string) $data['from_location'];
        $toLocation = (string) $data['to_location'];
        $notes = isset($data['notes']) ? trim((string) $data['notes']) : null;

        $fromBranch = Branch::query()->findOrFail($fromBranchId);
        $toBranch = Branch::query()->findOrFail($toBranchId);

        if ((int) $fromBranch->organization_id !== (int) $user->organization_id
            || (int) $toBranch->organization_id !== (int) $user->organization_id) {
            throw new InvalidArgumentException('Both branches must belong to your organization.');
        }

        $access = app(UserAccessService::class);
        $limitedBranchId = $access->branchId($user);
        if ($limitedBranchId !== null) {
            if ($fromBranchId !== $limitedBranchId) {
                abort(403, 'You can only transfer stock from your assigned branch.');
            }
        } else {
            $access->assertBranchAccess($user, $fromBranchId, 'You do not have access to the source branch.');
            $access->assertBranchAccess($user, $toBranchId, 'You do not have access to the destination branch.');
        }

        $allowBelowStock = $this->organizationAllowsBelowStock((int) $user->organization_id);
        $unitCost = app(StockValuationService::class)
            ->effectiveUnitCostForProduct((int) $user->organization_id, $productCode);

        return DB::transaction(function () use (
            $user,
            $fromBranchId,
            $toBranchId,
            $productCode,
            $quantity,
            $fromLocation,
            $toLocation,
            $notes,
            $allowBelowStock,
            $unitCost,
            $pendingAcceptance,
        ) {
            $record = BranchStockTransfer::create([
                'organization_id' => (int) $user->organization_id,
                'from_branch_id' => $fromBranchId,
                'to_branch_id' => $toBranchId,
                'product_code' => $productCode,
                'quantity' => $quantity,
                'from_location' => $fromLocation,
                'to_location' => $toLocation,
                'notes' => $notes,
                'created_by' => $user->id,
                'status' => $pendingAcceptance ? 'pending' : 'completed',
            ]);

            $transferNote = $notes ?: "Branch transfer #{$record->id}";

            $out = $this->postStockLedger([
                'branch_id' => $fromBranchId,
                'product_code' => $productCode,
                'stock_location' => $fromLocation,
                'transaction_type' => 'TRANSFER',
                'reference_type' => 'branch_transfer',
                'reference_id' => $record->id,
                'quantity_change' => -abs($quantity),
                'unit_cost' => $unitCost > 0 ? $unitCost : null,
                'created_by' => $user->id,
                'notes' => "Out to branch {$toBranchId}: {$transferNote}",
            ], $allowBelowStock);

            if (! $pendingAcceptance) {
                $this->postStockLedger([
                    'branch_id' => $toBranchId,
                    'product_code' => $productCode,
                    'stock_location' => $toLocation,
                    'transaction_type' => 'TRANSFER',
                    'reference_type' => 'branch_transfer',
                    'reference_id' => $record->id,
                    'quantity_change' => abs($quantity),
                    'unit_cost' => $unitCost > 0 ? $unitCost : null,
                    'created_by' => $user->id,
                    'notes' => "In from branch {$fromBranchId}: {$transferNote}",
                    'lot_source_transaction_id' => $out->id,
                ], $allowBelowStock);
            }

            return $record->fresh(['fromBranch', 'toBranch', 'product']);
        });
    }
}
