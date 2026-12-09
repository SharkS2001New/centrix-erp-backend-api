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

        $canManage = $this->allocations->canPerformIntermediaryAction($actor, 'view');
        if (! $canManage) {
            $query->where('user_id', $actor->id);
            if ($actor->branch_id) {
                $query->where('branch_id', $actor->branch_id);
            }
        } elseif ($request->filled('user_id')) {
            $query->where('user_id', (int) $request->input('user_id'));
        }
        if ($canManage && ! $this->allocations->isOrganizationAdmin($actor) && $actor->branch_id) {
            $query->where('branch_id', (int) $actor->branch_id);
        }

        if ($request->filled('branch_id')) {
            $branchId = (int) $request->input('branch_id');
            $this->access->assertBranchInOrganization($actor, $branchId, $request);
            $this->assertBranchScope($actor, $branchId);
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

    public function intermediaries(Request $request)
    {
        $actor = $request->user();
        $this->allocations->assertEnabled($actor);
        $this->assertCanManage($actor, 'view');
        $organizationId = $this->access->organizationId($actor, $request);
        $filters = $request->validate([
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'q' => ['nullable', 'string', 'max:200'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $query = User::query()
            ->where('organization_id', $organizationId)
            ->where('is_admin', false)
            ->where('is_super_admin', false)
            ->where('is_active', true);

        if (! $this->allocations->isOrganizationAdmin($actor) && $actor->branch_id) {
            $query->where(function ($scoped) use ($actor) {
                $scoped->where('branch_id', (int) $actor->branch_id)
                    ->orWhereNull('branch_id');
            });
        }

        if (! empty($filters['branch_id'])) {
            $branchId = (int) $filters['branch_id'];
            $this->access->assertBranchInOrganization($actor, $branchId, $request);
            $this->assertBranchScope($actor, $branchId);
            $query->where(function ($scoped) use ($branchId) {
                $scoped->where('branch_id', $branchId)
                    ->orWhereNull('branch_id');
            });
        }

        if ($search = trim((string) ($filters['q'] ?? ''))) {
            $query->where(function ($scoped) use ($search) {
                $scoped->where('full_name', 'like', "%{$search}%")
                    ->orWhere('username', 'like', "%{$search}%");
            });
        }

        return response()->json($query
            ->select(['id', 'full_name', 'username', 'branch_id', 'is_active'])
            ->orderBy('full_name')
            ->orderBy('username')
            ->paginate((int) ($filters['per_page'] ?? 200))
            ->through(fn (User $user) => [
                'id' => (int) $user->id,
                'full_name' => $user->full_name,
                'username' => $user->username,
                'branch_id' => $user->branch_id === null ? null : (int) $user->branch_id,
                'is_active' => (bool) $user->is_active,
            ]));
    }

    public function posBalances(Request $request)
    {
        $actor = $request->user();
        $this->allocations->assertEnabled($actor);
        $organizationId = $this->access->organizationId($actor, $request);
        $filters = $request->validate([
            'branch_id' => ['required', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        $branchId = (int) $filters['branch_id'];
        $this->access->assertBranchInOrganization($actor, $branchId, $request);
        $this->assertBranchScope($actor, $branchId);

        $query = DB::table('sales_rep_stock_allocations')
            ->where('organization_id', $organizationId)
            ->where('branch_id', $branchId)
            ->where('remaining_quantity', '>', 0);
        if (! $this->allocations->isOrganizationAdmin($actor) && ! (bool) $actor->is_super_admin) {
            $query->where('user_id', $actor->id);
        }

        return response()->json($query
            ->select(['product_code', 'stock_location'])
            ->selectRaw('SUM(remaining_quantity) as remaining_quantity')
            ->groupBy('product_code', 'stock_location')
            ->orderBy('product_code')
            ->orderBy('stock_location')
            ->paginate((int) ($filters['per_page'] ?? 200))
            ->through(fn ($balance) => [
                'product_code' => $balance->product_code,
                'stock_location' => $balance->stock_location,
                'remaining_quantity' => (float) $balance->remaining_quantity,
            ]));
    }

    public function balances(Request $request)
    {
        $actor = $request->user();
        $this->allocations->assertEnabled($actor);
        $organizationId = $this->access->organizationId($actor, $request);
        $filters = $request->validate([
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'user_id' => ['nullable', 'integer', 'min:1'],
            'product_code' => ['nullable', 'string', 'max:100'],
            'stock_location' => ['nullable', 'in:shop,store'],
            'q' => ['nullable', 'string', 'max:200'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        $canManage = $this->allocations->canPerformIntermediaryAction($actor, 'view');

        $query = DB::table('sales_rep_stock_allocations as a')
            ->leftJoin('users as rep', function ($join) {
                $join->on('rep.id', '=', 'a.user_id')
                    ->on('rep.organization_id', '=', 'a.organization_id');
            })
            ->leftJoin('branches as b', function ($join) {
                $join->on('b.id', '=', 'a.branch_id')
                    ->on('b.organization_id', '=', 'a.organization_id');
            })
            ->leftJoin('products as p', function ($join) {
                $join->on('p.organization_id', '=', 'a.organization_id')
                    ->whereRaw('BINARY p.product_code = BINARY a.product_code');
            })
            ->where('a.organization_id', $organizationId)
            ->where('a.remaining_quantity', '>', 0);

        if (! $canManage) {
            $query->where('a.user_id', $actor->id);
            if ($actor->branch_id) {
                $query->where('a.branch_id', (int) $actor->branch_id);
            }
            if (! empty($filters['user_id']) && (int) $filters['user_id'] !== (int) $actor->id) {
                abort(403, 'You can only view your own stock balance.');
            }
        } elseif (! empty($filters['user_id'])) {
            $query->where('a.user_id', (int) $filters['user_id']);
        }
        if ($canManage && ! $this->allocations->isOrganizationAdmin($actor) && $actor->branch_id) {
            $query->where('a.branch_id', (int) $actor->branch_id);
        }

        if (! empty($filters['branch_id'])) {
            $branchId = (int) $filters['branch_id'];
            $this->access->assertBranchInOrganization($actor, $branchId, $request);
            $this->assertBranchScope($actor, $branchId);
            $query->where('a.branch_id', $branchId);
        }
        if (! empty($filters['product_code'])) {
            $query->where('a.product_code', trim($filters['product_code']));
        }
        if (! empty($filters['stock_location'])) {
            $query->where('a.stock_location', $filters['stock_location']);
        }

        if ($search = trim((string) ($filters['q'] ?? ''))) {
            $digits = preg_replace('/\D+/', '', $search) ?? '';
            if (strlen($digits) >= 4) {
                $matchingImeis = DB::table('serialized_inventory_units as unit')
                    ->join('serialized_inventory_identifiers as identifier', function ($join) {
                        $join->on('identifier.unit_id', '=', 'unit.id')
                            ->on('identifier.organization_id', '=', 'unit.organization_id');
                    })
                    ->select([
                        'unit.organization_id',
                        'unit.branch_id',
                        'unit.product_code',
                        'unit.stock_location',
                        'unit.assigned_user_id',
                    ])
                    ->selectRaw('MIN(identifier.imei) as matching_imei')
                    ->where('unit.organization_id', $organizationId)
                    ->where('unit.status', 'allocated')
                    ->where('identifier.normalized_imei', 'like', "%{$digits}%")
                    ->groupBy(
                        'unit.organization_id',
                        'unit.branch_id',
                        'unit.product_code',
                        'unit.stock_location',
                        'unit.assigned_user_id',
                    );

                $query->leftJoinSub($matchingImeis, 'matching_imeis', function ($join) {
                    $join->on('matching_imeis.organization_id', '=', 'a.organization_id')
                        ->on('matching_imeis.branch_id', '=', 'a.branch_id')
                        ->on('matching_imeis.assigned_user_id', '=', 'a.user_id')
                        ->whereRaw('BINARY matching_imeis.product_code = BINARY a.product_code')
                        ->whereRaw('BINARY matching_imeis.stock_location = BINARY a.stock_location');
                });
            }

            $like = "%{$search}%";
            $query->where(function ($inner) use ($like, $digits) {
                $inner->where('a.product_code', 'like', $like)
                    ->orWhere('p.product_name', 'like', $like)
                    ->orWhere('b.branch_name', 'like', $like)
                    ->orWhere('rep.full_name', 'like', $like)
                    ->orWhere('rep.username', 'like', $like);
                if (strlen($digits) >= 4) {
                    $inner->orWhereNotNull('matching_imeis.matching_imei');
                }
            });
        }

        $query->select([
            'a.id',
            'a.branch_id',
            'b.branch_name',
            'a.product_code',
            'p.product_name',
            'p.track_imei',
            'a.stock_location',
            'a.user_id',
            'rep.full_name as rep_name',
            'rep.username as rep_username',
            'a.remaining_quantity',
        ]);
        if (isset($matchingImeis)) {
            $query->addSelect('matching_imeis.matching_imei');
        }

        $paginator = $query
            ->orderBy('b.branch_name')
            ->orderBy('rep.full_name')
            ->orderBy('a.product_code')
            ->orderBy('a.stock_location')
            ->paginate((int) ($filters['per_page'] ?? 50));

        return response()->json($paginator->through(fn ($balance) => [
            'id' => (int) $balance->id,
            'branch_id' => (int) $balance->branch_id,
            'branch_name' => $balance->branch_name,
            'product_code' => $balance->product_code,
            'product_name' => $balance->product_name,
            'track_imei' => (bool) ($balance->track_imei ?? false),
            'stock_location' => $balance->stock_location,
            'user_id' => (int) $balance->user_id,
            'rep_name' => $balance->rep_name,
            'rep_username' => $balance->rep_username,
            'remaining_quantity' => (float) $balance->remaining_quantity,
            ...(isset($balance->matching_imei) ? ['matching_imei' => $balance->matching_imei] : []),
        ]));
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
            'movement_type' => ['nullable', 'in:allocation,release,sale_debit,sale_reversal,transfer_in,transfer_out'],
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

        $canManage = $this->allocations->canPerformIntermediaryAction($actor, 'view');
        if (! $canManage) {
            $query->where('m.user_id', $actor->id);
            if ($actor->branch_id) {
                $query->where('m.branch_id', $actor->branch_id);
            }
        } elseif (! empty($filters['user_id'])) {
            $query->where('m.user_id', (int) $filters['user_id']);
        }
        if ($canManage && ! $this->allocations->isOrganizationAdmin($actor) && $actor->branch_id) {
            $query->where('m.branch_id', (int) $actor->branch_id);
        }

        if (! empty($filters['branch_id'])) {
            $branchId = (int) $filters['branch_id'];
            $this->access->assertBranchInOrganization($actor, $branchId, $request);
            $this->assertBranchScope($actor, $branchId);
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
                'm.return_reason',
                'm.return_note',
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
            'return_reason' => $movement->return_reason,
            'return_note' => $movement->return_note,
            'created_by_name' => $movement->created_by_name,
            'created_by_username' => $movement->created_by_username,
            'created_at' => $movement->created_at,
        ]));
    }

    public function serializedMovements(Request $request)
    {
        $actor = $request->user();
        $this->allocations->assertEnabled($actor);
        $organizationId = $this->access->organizationId($actor, $request);
        $filters = $request->validate([
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'user_id' => ['nullable', 'integer', 'min:1'],
            'product_code' => ['nullable', 'string', 'max:100'],
            'stock_location' => ['nullable', 'in:shop,store'],
            'movement_type' => ['nullable', 'in:rep_transfer,rep_release'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date'],
            'q' => ['nullable', 'string', 'max:200'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        $canViewAll = $this->allocations->canPerformIntermediaryAction($actor, 'view');
        $isAdmin = $this->allocations->isOrganizationAdmin($actor);

        if (! empty($filters['branch_id'])) {
            $branchId = (int) $filters['branch_id'];
            $this->access->assertBranchInOrganization($actor, $branchId, $request);
            if (! $isAdmin && $actor->branch_id && (int) $actor->branch_id !== $branchId) {
                abort(403, 'You can only view your own branch transfer history.');
            }
        }
        if (! $canViewAll && ! empty($filters['user_id']) && (int) $filters['user_id'] !== (int) $actor->id) {
            abort(403, 'You can only view your own transfer history.');
        }

        $query = DB::table('serialized_inventory_movements as m')
            ->join('serialized_inventory_units as u', function ($join) {
                $join->on('u.id', '=', 'm.unit_id')
                    ->on('u.organization_id', '=', 'm.organization_id');
            })
            ->leftJoin('serialized_inventory_identifiers as i1', function ($join) {
                $join->on('i1.organization_id', '=', 'm.organization_id')
                    ->on('i1.unit_id', '=', 'u.id')
                    ->where('i1.slot', 1);
            })
            ->leftJoin('serialized_inventory_identifiers as i2', function ($join) {
                $join->on('i2.organization_id', '=', 'm.organization_id')
                    ->on('i2.unit_id', '=', 'u.id')
                    ->where('i2.slot', 2);
            })
            ->leftJoin('products as p', function ($join) {
                $join->on('p.organization_id', '=', 'm.organization_id')
                    ->whereRaw('BINARY p.product_code = BINARY u.product_code');
            })
            ->leftJoin('branches as b', function ($join) {
                $join->on('b.id', '=', 'm.from_branch_id')
                    ->on('b.organization_id', '=', 'm.organization_id');
            })
            ->leftJoin('users as from_rep', function ($join) {
                $join->on('from_rep.id', '=', 'm.from_user_id')
                    ->on('from_rep.organization_id', '=', 'm.organization_id');
            })
            ->leftJoin('users as to_rep', function ($join) {
                $join->on('to_rep.id', '=', 'm.to_user_id')
                    ->on('to_rep.organization_id', '=', 'm.organization_id');
            })
            ->leftJoin('users as actor_user', function ($join) {
                $join->on('actor_user.id', '=', 'm.created_by')
                    ->on('actor_user.organization_id', '=', 'm.organization_id');
            })
            ->where('m.organization_id', $organizationId)
            ->whereIn('m.movement_type', ['rep_transfer', 'rep_release']);

        if (! $canViewAll) {
            $query->where(function ($inner) use ($actor) {
                $inner->where('m.from_user_id', $actor->id)
                    ->orWhere('m.to_user_id', $actor->id);
            });
            if ($actor->branch_id) {
                $query->where('m.from_branch_id', (int) $actor->branch_id);
            }
        } elseif (! empty($filters['user_id'])) {
            $userId = (int) $filters['user_id'];
            $query->where(function ($inner) use ($userId) {
                $inner->where('m.from_user_id', $userId)
                    ->orWhere('m.to_user_id', $userId);
            });
        }

        if (! empty($filters['branch_id'])) {
            $query->where('m.from_branch_id', (int) $filters['branch_id']);
        }
        if (! empty($filters['product_code'])) {
            $query->where('u.product_code', trim($filters['product_code']));
        }
        if (! empty($filters['stock_location'])) {
            $query->where(function ($inner) use ($filters) {
                $inner->where('m.from_location', $filters['stock_location'])
                    ->orWhere('m.to_location', $filters['stock_location']);
            });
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
            $digits = preg_replace('/\D+/', '', $search) ?? '';
            $query->where(function ($inner) use ($search, $digits) {
                $like = "%{$search}%";
                $inner->where('u.product_code', 'like', $like)
                    ->orWhere('p.product_name', 'like', $like)
                    ->orWhere('b.branch_name', 'like', $like)
                    ->orWhere('from_rep.full_name', 'like', $like)
                    ->orWhere('from_rep.username', 'like', $like)
                    ->orWhere('to_rep.full_name', 'like', $like)
                    ->orWhere('to_rep.username', 'like', $like);
                if (strlen($digits) >= 4) {
                    $imeiLike = "%{$digits}%";
                    $inner->orWhere('i1.normalized_imei', 'like', $imeiLike)
                        ->orWhere('i2.normalized_imei', 'like', $imeiLike);
                }
            });
        }

        $paginator = $query
            ->select([
                'm.id',
                'm.movement_type',
                'm.from_user_id',
                'm.to_user_id',
                'm.from_location',
                'm.to_location',
                'm.return_reason',
                'm.return_note',
                'm.created_at',
                'b.branch_name',
                'u.product_code',
                'p.product_name',
                'i1.imei',
                'i2.imei as imei_2',
                'from_rep.full_name as from_rep_name',
                'from_rep.username as from_rep_username',
                'to_rep.full_name as to_rep_name',
                'to_rep.username as to_rep_username',
                'actor_user.full_name as created_by_name',
                'actor_user.username as created_by_username',
            ])
            ->orderByDesc('m.created_at')
            ->orderByDesc('m.id')
            ->paginate((int) ($filters['per_page'] ?? 50));

        return response()->json($paginator->through(fn ($movement) => [
            'id' => (int) $movement->id,
            'created_at' => $movement->created_at,
            'activity' => match ($movement->movement_type) {
                'rep_release' => 'Released to branch stock',
                default => $movement->from_user_id === null
                    ? 'Allocated to sales rep'
                    : 'Transferred between reps',
            },
            'product_name' => $movement->product_name,
            'product_code' => $movement->product_code,
            'imei' => $movement->imei,
            'imei_2' => $movement->imei_2,
            'branch_name' => $movement->branch_name,
            'from_rep' => $movement->from_rep_name ?? $movement->from_rep_username ?? 'Branch stock',
            'to_rep' => $movement->to_rep_name ?? $movement->to_rep_username ?? 'Branch stock',
            'from_location' => $movement->from_location,
            'to_location' => $movement->to_location,
            'return_reason' => $movement->return_reason,
            'return_note' => $movement->return_note,
            'recorded_by' => $movement->created_by_name ?? $movement->created_by_username,
        ]));
    }

    public function store(Request $request)
    {
        $actor = $request->user();
        $this->allocations->assertEnabled($actor);
        $this->assertCanManage($actor, 'create');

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
        $branchId = (int) $data['branch_id'];
        $this->access->assertBranchInOrganization($actor, $branchId, $request);
        $this->assertBranchScope($actor, $branchId);
        $rep = User::query()
            ->where('organization_id', $this->access->organizationId($actor, $request))
            ->whereKey((int) $data['user_id'])
            ->where('is_admin', false)
            ->where('is_super_admin', false)
            ->where('is_active', true)
            ->where(function ($query) use ($branchId) {
                $query->where('branch_id', $branchId)
                    ->orWhereNull('branch_id');
            })
            ->firstOrFail();
        if ($product?->track_imei) {
            $this->serializedInventory->assertTrackedProduct($product);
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
        $this->assertCanManage($actor, 'edit');

        $allocation = SalesRepStockAllocation::query()
            ->where('organization_id', $this->access->organizationId($actor, $request))
            ->findOrFail($allocationId);
        $this->assertBranchScope($actor, (int) $allocation->branch_id);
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
            'reason' => ['required', 'in:wrong_item,excess_stock,intermediary_request,other'],
            'note' => ['nullable', 'string', 'max:500', 'required_if:reason,other'],
        ]);

        try {
            $allocation = $this->allocations->release(
                $actor,
                $allocation,
                (float) $data['quantity'],
                $data['reason'],
                isset($data['note']) ? trim($data['note']) : null,
            );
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
        $this->assertCanManage($actor, 'edit');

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
        $this->assertBranchScope($actor, $branchId);
        $product = Product::query()
            ->where('organization_id', $organizationId)
            ->where('product_code', trim($data['product_code']))
            ->firstOrFail();
        $fromRep = User::query()
            ->where('organization_id', $organizationId)
            ->whereKey((int) $data['from_user_id'])
            ->where('is_admin', false)
            ->where('is_super_admin', false)
            ->where('is_active', true)
            ->firstOrFail();
        $toRep = User::query()
            ->where('organization_id', $organizationId)
            ->whereKey((int) $data['to_user_id'])
            ->where('is_admin', false)
            ->where('is_super_admin', false)
            ->where('is_active', true)
            ->firstOrFail();

        foreach ([
            'from_user_id' => $fromRep,
            'to_user_id' => $toRep,
        ] as $field => $rep) {
            if ($rep->branch_id && (int) $rep->branch_id !== $branchId) {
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

    protected function assertCanManage(User $actor, string $action): void
    {
        abort_unless(
            $this->allocations->canPerformIntermediaryAction($actor, $action),
            403,
            'You do not have permission to perform this intermediary stock action.',
        );
    }

    protected function assertBranchScope(User $actor, int $branchId): void
    {
        if (
            ! $this->allocations->isOrganizationAdmin($actor)
            && $actor->branch_id
            && (int) $actor->branch_id !== $branchId
        ) {
            abort(403, 'You can only manage intermediary stock in your assigned branch.');
        }
    }
}
