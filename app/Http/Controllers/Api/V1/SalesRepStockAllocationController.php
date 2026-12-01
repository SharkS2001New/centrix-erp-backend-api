<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\SalesRepStockAllocation;
use App\Models\Product;
use App\Models\User;
use App\Services\Auth\UserAccessService;
use App\Services\Inventory\SalesRepStockAllocationService;
use App\Services\Inventory\SerializedInventoryService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class SalesRepStockAllocationController extends Controller
{
    public function __construct(
        protected SalesRepStockAllocationService $allocations,
        protected UserAccessService $access,
        protected SerializedInventoryService $serializedInventory,
    ) {}

    public function index(Request $request)
    {
        $actor = $request->user();
        $this->allocations->assertEnabled($actor);

        $query = SalesRepStockAllocation::query()
            ->where('organization_id', $this->access->organizationId($actor, $request))
            ->with(['user:id,full_name,username', 'product:product_code,product_name,track_imei']);

        if (! $this->allocations->isOrganizationAdmin($actor)) {
            $query->where('user_id', $actor->id);
            if ($actor->branch_id) {
                $query->where('branch_id', $actor->branch_id);
            }
        } elseif ($request->filled('user_id')) {
            $query->where('user_id', (int) $request->input('user_id'));
        }

        if ($request->filled('branch_id')) {
            $branchId = (int) $request->input('branch_id');
            $this->access->assertBranchInOrganization($actor, $branchId, $request);
            if (! $this->allocations->isOrganizationAdmin($actor)
                && $actor->branch_id
                && (int) $actor->branch_id !== $branchId) {
                abort(403, 'You can only view your own branch allocation.');
            }
            $query->where('branch_id', $branchId);
        }
        if ($request->filled('product_code')) {
            $query->where('product_code', trim((string) $request->input('product_code')));
        }
        if ($request->filled('product_codes')) {
            $productCodes = collect(explode(',', (string) $request->input('product_codes')))
                ->map(static fn (string $code): string => trim($code))
                ->filter()
                ->unique()
                ->take(200)
                ->values();
            if ($productCodes->isNotEmpty()) {
                $query->whereIn('product_code', $productCodes);
            }
        }

        $perPage = min(200, max(1, (int) $request->input('per_page', 50)));

        return response()->json($query->orderBy('branch_id')
            ->orderBy('product_code')
            ->orderBy('stock_location')
            ->paginate($perPage)
            ->through(fn (SalesRepStockAllocation $allocation) => $this->present($allocation)));
    }

    public function movements(Request $request)
    {
        $actor = $request->user();
        $this->allocations->assertEnabled($actor);
        $organizationId = $this->access->organizationId($actor, $request);
        $filters = $request->validate([
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'user_id' => ['nullable', 'integer', 'min:1'],
            'product_code' => ['nullable', 'string', 'max:100'],
            'stock_location' => ['nullable', 'in:shop,store'],
            'movement_type' => ['nullable', 'in:allocation,release,sale_debit,sale_reversal'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date'],
            'q' => ['nullable', 'string', 'max:200'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $query = DB::table('sales_rep_stock_allocation_movements as m')
            ->leftJoin('branches as b', 'b.id', '=', 'm.branch_id')
            ->leftJoin('users as rep', 'rep.id', '=', 'm.user_id')
            ->leftJoin('users as actor_user', 'actor_user.id', '=', 'm.created_by')
            ->leftJoin('products as p', function ($join) {
                $join->whereRaw('BINARY p.product_code = BINARY m.product_code');
            })
            ->where('m.organization_id', $organizationId);

        if (! $this->allocations->isOrganizationAdmin($actor)) {
            $query->where('m.user_id', $actor->id);
            if ($actor->branch_id) {
                $query->where('m.branch_id', $actor->branch_id);
            }
        } elseif (! empty($filters['user_id'])) {
            $query->where('m.user_id', (int) $filters['user_id']);
        }

        if (! empty($filters['branch_id'])) {
            $branchId = (int) $filters['branch_id'];
            $this->access->assertBranchInOrganization($actor, $branchId, $request);
            if (! $this->allocations->isOrganizationAdmin($actor)
                && $actor->branch_id
                && (int) $actor->branch_id !== $branchId) {
                abort(403, 'You can only view your own branch transfer history.');
            }
            $query->where('m.branch_id', $branchId);
        }
        if (! empty($filters['product_code'])) {
            $query->where('m.product_code', trim($filters['product_code']));
        }
        if (! empty($filters['stock_location'])) {
            $query->where('m.stock_location', $filters['stock_location']);
        }
        if (! empty($filters['movement_type'])) {
            $query->where('m.movement_type', $filters['movement_type']);
        }
        $dateFrom = $filters['date_from'] ?? $filters['from_date'] ?? null;
        $dateTo = $filters['date_to'] ?? $filters['to_date'] ?? null;
        if ($dateFrom) {
            $query->whereDate('m.created_at', '>=', $dateFrom);
        }
        if ($dateTo) {
            $query->whereDate('m.created_at', '<=', $dateTo);
        }
        if ($search = trim((string) ($filters['q'] ?? ''))) {
            $query->where(function ($inner) use ($search) {
                $inner->where('m.product_code', 'like', "%{$search}%")
                    ->orWhere('p.product_name', 'like', "%{$search}%")
                    ->orWhere('b.branch_name', 'like', "%{$search}%")
                    ->orWhere('rep.full_name', 'like', "%{$search}%")
                    ->orWhere('rep.username', 'like', "%{$search}%");
            });
        }

        $paginator = $query
            ->select([
                'm.id',
                'm.branch_id',
                'b.branch_name',
                'm.product_code',
                'p.product_name',
                'm.stock_location',
                'm.user_id',
                'rep.full_name as rep_name',
                'rep.username as rep_username',
                'm.movement_type',
                'm.quantity_change',
                'm.sale_id',
                'm.created_by',
                'actor_user.full_name as created_by_name',
                'actor_user.username as created_by_username',
                'm.created_at',
            ])
            ->orderByDesc('m.created_at')
            ->orderByDesc('m.id')
            ->paginate((int) ($filters['per_page'] ?? 50));

        return response()->json($paginator->through(fn ($movement) => [
            'id' => (int) $movement->id,
            'branch_id' => (int) $movement->branch_id,
            'branch_name' => $movement->branch_name,
            'product_code' => $movement->product_code,
            'product_name' => $movement->product_name,
            'stock_location' => $movement->stock_location,
            'user_id' => (int) $movement->user_id,
            'rep_name' => $movement->rep_name,
            'rep_username' => $movement->rep_username,
            'movement_type' => $movement->movement_type,
            'quantity_change' => (float) $movement->quantity_change,
            'sale_id' => $movement->sale_id === null ? null : (int) $movement->sale_id,
            'created_by' => $movement->created_by === null ? null : (int) $movement->created_by,
            'created_by_name' => $movement->created_by_name,
            'created_by_username' => $movement->created_by_username,
            'created_at' => $movement->created_at,
        ]));
    }

    public function store(Request $request)
    {
        $actor = $request->user();
        $this->allocations->assertEnabled($actor);
        abort_unless($this->allocations->isOrganizationAdmin($actor), 403, 'Only organization admins can allocate stock.');

        $data = $request->validate([
            'branch_id' => ['required', 'integer', 'min:1'],
            'user_id' => ['required', 'integer', 'min:1'],
            'product_code' => ['required', 'string', 'max:100'],
            'stock_location' => ['required', 'in:shop,store'],
            'quantity' => ['required', 'numeric', 'gt:0'],
        ]);
        $product = Product::query()
            ->where('organization_id', $this->access->organizationId($actor, $request))
            ->where('product_code', trim($data['product_code']))
            ->first();
        if ($product?->track_imei) {
            $this->serializedInventory->assertTrackedProduct($product);
            $branchId = (int) $data['branch_id'];
            $this->access->assertBranchInOrganization($actor, $branchId, $request);
            $organizationId = (int) $product->organization_id;
            $rep = User::query()
                ->where('organization_id', $organizationId)
                ->whereKey((int) $data['user_id'])
                ->firstOrFail();
            if ($rep->is_admin || ($rep->branch_id && (int) $rep->branch_id !== $branchId)) {
                throw ValidationException::withMessages([
                    'user_id' => ['Choose a sales rep assigned to this branch.'],
                ]);
            }

            $requestedQuantity = (float) $data['quantity'];
            if (! is_finite($requestedQuantity)
                || floor($requestedQuantity) !== $requestedQuantity
                || $requestedQuantity > PHP_INT_MAX) {
                throw ValidationException::withMessages([
                    'quantity' => ['IMEI-tracked stock must be allocated as a whole number of devices.'],
                ]);
            }

            try {
                $allocatedCount = $this->serializedInventory->transferAvailableToRep(
                    $actor,
                    $rep,
                    $branchId,
                    (string) $product->product_code,
                    $data['stock_location'],
                    (int) round($requestedQuantity),
                );
            } catch (InvalidArgumentException $exception) {
                throw ValidationException::withMessages([
                    'quantity' => [$exception->getMessage()],
                ]);
            }

            return response()->json([
                'message' => 'Devices transferred to sales rep.',
                'allocated_count' => $allocatedCount,
            ], 201);
        }
        $rep = User::query()->findOrFail((int) $data['user_id']);

        try {
            $allocation = $this->allocations->allocate(
                $actor,
                $rep,
                (int) $data['branch_id'],
                trim($data['product_code']),
                $data['stock_location'],
                (float) $data['quantity'],
            );
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'quantity' => [$exception->getMessage()],
            ]);
        }

        return response()->json($this->present($allocation->load([
            'user:id,full_name,username',
            'product:product_code,product_name,track_imei',
        ])), 201);
    }

    public function release(Request $request, int $allocationId)
    {
        $actor = $request->user();
        $this->allocations->assertEnabled($actor);
        abort_unless($this->allocations->isOrganizationAdmin($actor), 403, 'Only organization admins can release allocated stock.');

        $allocation = SalesRepStockAllocation::query()
            ->where('organization_id', $this->access->organizationId($actor, $request))
            ->findOrFail($allocationId);
        $product = Product::query()
            ->where('organization_id', $this->access->organizationId($actor, $request))
            ->where('product_code', $allocation->product_code)
            ->first();
        if ($product?->track_imei) {
            throw ValidationException::withMessages([
                'unit_ids' => ['Select the individual devices to release for this IMEI-tracked product.'],
            ]);
        }
        $data = $request->validate([
            'quantity' => ['required', 'numeric', 'gt:0'],
        ]);

        try {
            $allocation = $this->allocations->release($actor, $allocation, (float) $data['quantity']);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'quantity' => [$exception->getMessage()],
            ]);
        }

        return response()->json($this->present($allocation->load([
            'user:id,full_name,username',
            'product:product_code,product_name,track_imei',
        ])));
    }

    public function transfer(Request $request)
    {
        $actor = $request->user();
        $this->allocations->assertEnabled($actor);
        abort_unless($this->allocations->isOrganizationAdmin($actor), 403, 'Only organization admins can transfer stock between sales reps.');

        $data = $request->validate([
            'branch_id' => ['required', 'integer', 'min:1'],
            'from_user_id' => ['required', 'integer', 'min:1', 'different:to_user_id'],
            'to_user_id' => ['required', 'integer', 'min:1'],
            'product_code' => ['required', 'string', 'max:100'],
            'stock_location' => ['required', 'in:shop,store'],
            'quantity' => ['nullable', 'numeric', 'gt:0'],
            'unit_ids' => ['nullable', 'array', 'min:1', 'max:500'],
            'unit_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);
        if (array_key_exists('quantity', $data) === array_key_exists('unit_ids', $data)) {
            throw ValidationException::withMessages([
                'quantity' => ['Provide either a quantity or a list of serialized device IDs.'],
            ]);
        }

        $organizationId = (int) $this->access->organizationId($actor, $request);
        $branchId = (int) $data['branch_id'];
        $this->access->assertBranchInOrganization($actor, $branchId, $request);
        $product = Product::query()
            ->where('organization_id', $organizationId)
            ->where('product_code', trim($data['product_code']))
            ->firstOrFail();
        $fromRep = User::query()
            ->where('organization_id', $organizationId)
            ->whereKey((int) $data['from_user_id'])
            ->firstOrFail();
        $toRep = User::query()
            ->where('organization_id', $organizationId)
            ->whereKey((int) $data['to_user_id'])
            ->firstOrFail();

        foreach ([
            'from_user_id' => $fromRep,
            'to_user_id' => $toRep,
        ] as $field => $rep) {
            if ($rep->is_admin || ! $rep->is_active || ($rep->branch_id && (int) $rep->branch_id !== $branchId)) {
                throw ValidationException::withMessages([
                    $field => ['Choose an active sales rep assigned to this branch.'],
                ]);
            }
        }

        if ($product->track_imei) {
            $this->serializedInventory->assertTrackedProduct($product);
            if (isset($data['unit_ids'])) {
                $units = $this->serializedInventory->transferAllocatedUnitsBetweenReps(
                    $actor,
                    $fromRep,
                    $toRep,
                    $branchId,
                    (string) $product->product_code,
                    $data['stock_location'],
                    $data['unit_ids'],
                );
                $transferredCount = $units->count();
            } else {
                $quantity = (float) $data['quantity'];
                if (! is_finite($quantity) || floor($quantity) !== $quantity || $quantity > PHP_INT_MAX) {
                    throw ValidationException::withMessages([
                        'quantity' => ['IMEI-tracked stock must be transferred as a whole number of devices.'],
                    ]);
                }
                $units = $this->serializedInventory->transferAllocatedQuantityBetweenReps(
                    $actor,
                    $fromRep,
                    $toRep,
                    $branchId,
                    (string) $product->product_code,
                    $data['stock_location'],
                    (int) $quantity,
                );
                $transferredCount = $units->count();
            }

            return response()->json([
                'message' => 'Devices transferred between sales reps.',
                'transferred_count' => $transferredCount,
                'units' => $units->map(fn ($unit) => [
                    'id' => (int) $unit->id,
                    'assigned_user_id' => (int) $unit->assigned_user_id,
                    'imei' => $unit->imei,
                    'imei_2' => $unit->imei_2,
                ]),
            ], 201);
        }

        if (isset($data['unit_ids'])) {
            throw ValidationException::withMessages([
                'unit_ids' => ['Select a quantity when transferring non-IMEI stock.'],
            ]);
        }

        try {
            $allocation = $this->allocations->transferBetweenReps(
                $actor,
                $fromRep,
                $toRep,
                $branchId,
                (string) $product->product_code,
                $data['stock_location'],
                (float) $data['quantity'],
            );
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'quantity' => [$exception->getMessage()],
            ]);
        }

        return response()->json([
            'message' => 'Stock transferred between sales reps.',
            'transferred_quantity' => (float) $data['quantity'],
            'to_rep_remaining_quantity' => (float) $allocation->remaining_quantity,
        ], 201);
    }

    protected function present(SalesRepStockAllocation $allocation): array
    {
        return [
            'id' => (int) $allocation->id,
            'organization_id' => (int) $allocation->organization_id,
            'branch_id' => (int) $allocation->branch_id,
            'product_code' => $allocation->product_code,
            'product_name' => $allocation->product?->product_name,
            'track_imei' => (bool) ($allocation->product?->track_imei ?? false),
            'stock_location' => $allocation->stock_location,
            'user_id' => (int) $allocation->user_id,
            'user' => $allocation->user ? [
                'id' => (int) $allocation->user->id,
                'name' => $allocation->user->full_name,
                'username' => $allocation->user->username,
            ] : null,
            'remaining_quantity' => (float) $allocation->remaining_quantity,
        ];
    }
}
