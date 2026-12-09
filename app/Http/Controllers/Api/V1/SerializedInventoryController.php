<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\SerializedInventoryUnit;
use App\Models\User;
use App\Services\Auth\UserAccessService;
use App\Services\Inventory\SalesRepStockAllocationService;
use App\Services\Inventory\SerializedInventoryService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SerializedInventoryController extends Controller
{
    public function __construct(
        protected SerializedInventoryService $inventory,
        protected UserAccessService $access,
        protected SalesRepStockAllocationService $allocations,
    ) {}

    public function index(Request $request)
    {
        $actor = $request->user();
        abort_unless($actor, 401);
        $filters = $request->validate([
            'product_code' => ['nullable', 'required_without:q', 'string', 'max:100'],
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'stock_location' => ['nullable', 'required_with:product_code', 'in:shop,store'],
            'status' => ['nullable', 'in:available,allocated,reserved,sold,damaged,lost'],
            'user_id' => ['nullable', 'integer', 'min:1'],
            'q' => ['nullable', 'required_without:product_code', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        $organizationId = (int) $this->access->organizationId($actor, $request);
        $branchId = (int) ($filters['branch_id'] ?? $this->access->branchId($actor) ?? 0);
        if ($branchId <= 0) {
            throw ValidationException::withMessages([
                'branch_id' => ['Select a branch to view serialized stock.'],
            ]);
        }
        $this->access->assertBranchInOrganization($actor, $branchId, $request);
        $canManageRepStock = $this->allocations->canPerformIntermediaryAction($actor, 'create');
        if (
            $canManageRepStock
            && ! $this->allocations->isOrganizationAdmin($actor)
            && $actor->branch_id
        ) {
            if ((int) $actor->branch_id !== $branchId) {
                abort(403, 'You can only manage serialized stock in your assigned branch.');
            }
        }
        $query = SerializedInventoryUnit::query()
            ->where('organization_id', $organizationId)
            ->where('branch_id', $branchId)
            ->with(['identifiers', 'assignedUser:id,full_name,username']);

        if (! empty($filters['product_code'])) {
            $product = $this->product($organizationId, (string) $filters['product_code']);
            $this->inventory->assertTrackedProduct($product);
            $query->where('product_code', $product->product_code)
                ->where('stock_location', $filters['stock_location']);
        } else {
            $digits = preg_replace('/\D+/', '', (string) $filters['q']) ?? '';
            if (strlen($digits) < 4) {
                throw ValidationException::withMessages([
                    'q' => ['Enter at least four IMEI digits.'],
                ]);
            }
            $query->whereExists(static function ($products) use ($organizationId): void {
                $products->selectRaw('1')
                    ->from('products')
                    ->where('products.organization_id', $organizationId)
                    ->where('products.track_imei', true)
                    ->whereNull('products.deleted_at')
                    // Legacy product tables may use a different collation from serialized inventory.
                    ->whereRaw('BINARY products.product_code = BINARY serialized_inventory_units.product_code');
            })
                ->whereHas('identifiers', static fn ($identifiers) => $identifiers
                    ->where('normalized_imei', 'like', "%{$digits}%"));
            if (! empty($filters['stock_location'])) {
                $query->where('stock_location', $filters['stock_location']);
            }
        }

        $canSellOnBehalfOfRep = $this->allocations->canSellOnBehalfOfRep($actor);
        if (! $canSellOnBehalfOfRep && ! $canManageRepStock) {
            if (isset($filters['user_id']) && (int) $filters['user_id'] !== (int) $actor->id) {
                abort(403, 'You can only view your own allocated devices.');
            }
            if ($this->allocations->enabledFor($actor)) {
                $query->where('status', 'allocated')
                    ->where('assigned_user_id', $actor->id);
            } else {
                $query->where('status', 'available');
            }
        } else {
            if (! empty($filters['status'])) {
                $query->where('status', $filters['status']);
            } elseif (
                empty($filters['product_code'])
                && (
                    $actor->is_admin
                    || $actor->is_super_admin
                    || ! $this->allocations->enabledFor($actor)
                )
            ) {
                $query->whereIn('status', ['available', 'allocated']);
            } elseif (empty($filters['product_code'])) {
                $query->where('status', 'allocated');
            }
        }
        if ($canManageRepStock && ! empty($filters['user_id'])) {
            $query->where('assigned_user_id', (int) $filters['user_id']);
        }
        if (! empty($filters['product_code']) &&
            ($search = trim((string) ($filters['q'] ?? '')))) {
            $digits = preg_replace('/\D+/', '', $search) ?? '';
            if (strlen($digits) < 4) {
                throw ValidationException::withMessages([
                    'q' => ['Enter at least four IMEI digits.'],
                ]);
            }
            $query->whereHas('identifiers', static fn ($identifiers) => $identifiers
                ->where('normalized_imei', 'like', "%{$digits}%"));
        }

        $page = $query
            ->orderBy('id')
            ->paginate((int) ($filters['per_page'] ?? 50));
        $productNames = Product::query()
            ->where('organization_id', $organizationId)
            ->whereIn('product_code', $page->getCollection()->pluck('product_code'))
            ->pluck('product_name', 'product_code');

        return response()->json($page->through(function (SerializedInventoryUnit $unit) use ($productNames): array {
            return [
                ...$this->present($unit),
                'product_name' => $productNames[$unit->product_code] ?? null,
            ];
        }));
    }

    public function reconcile(Request $request, string $productCode)
    {
        $actor = $request->user();
        abort_unless($actor, 401);
        abort_unless((bool) $actor->is_admin, 403, 'Only organization admins can reconcile serialized stock.');

        $data = $request->validate([
            'units' => ['required', 'array', 'max:5000'],
            'units.*.imei' => ['required', 'string', 'max:32'],
            'units.*.imei_2' => ['nullable', 'string', 'max:32'],
            'units.*.branch_id' => ['required', 'integer', 'min:1'],
            'units.*.stock_location' => ['required', 'in:shop,store'],
            'units.*.assigned_user_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $product = $this->product((int) $actor->organization_id, $productCode);
        $rows = $this->inventory->normalizeRows($data['units']);
        try {
            $units = $this->inventory->reconcileExistingStock($product, $actor, $rows);
        } catch (\Illuminate\Database\UniqueConstraintViolationException $exception) {
            throw ValidationException::withMessages([
                'units' => ['An IMEI is already registered in this organization.'],
            ]);
        }

        return response()->json([
            'message' => 'Serialized stock reconciled.',
            'track_imei' => true,
            'registered_units' => $units->count(),
        ], 201);
    }

    public function transferToRep(Request $request)
    {
        $actor = $request->user();
        abort_unless($actor, 401);
        $this->allocations->assertEnabled($actor);
        abort_unless(
            $this->allocations->canPerformIntermediaryAction($actor, 'create'),
            403,
            'You do not have permission to allocate intermediary stock.',
        );

        $data = $request->validate([
            'branch_id' => ['required', 'integer', 'min:1'],
            'user_id' => ['required', 'integer', 'min:1'],
            'product_code' => ['required', 'string', 'max:100'],
            'stock_location' => ['required', 'in:shop,store'],
            'unit_ids' => ['required', 'array', 'min:1', 'max:500'],
            'unit_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);
        $organizationId = (int) $this->access->organizationId($actor, $request);
        $branchId = (int) $data['branch_id'];
        $this->access->assertBranchInOrganization($actor, $branchId, $request);
        if (! $this->allocations->isOrganizationAdmin($actor)
            && $actor->branch_id
            && (int) $actor->branch_id !== $branchId) {
            abort(403, 'You can only manage serialized stock in your assigned branch.');
        }
        $product = $this->product($organizationId, (string) $data['product_code']);
        $this->inventory->assertTrackedProduct($product);
        $rep = User::query()
            ->where('organization_id', $organizationId)
            ->whereKey((int) $data['user_id'])
            ->firstOrFail();
        if ($rep->is_admin || ($rep->branch_id && (int) $rep->branch_id !== (int) $data['branch_id'])) {
            throw ValidationException::withMessages([
                'user_id' => ['Choose a sales rep assigned to this branch.'],
            ]);
        }

        $units = $this->inventory->transferToRep(
            $actor,
            $rep,
            $branchId,
            (string) $product->product_code,
            (string) $data['stock_location'],
            $data['unit_ids'],
        );

        return response()->json([
            'message' => 'Devices transferred to sales rep.',
            'units' => $units->map(fn (SerializedInventoryUnit $unit) => $this->present($unit)),
        ], 201);
    }

    public function releaseFromRep(Request $request)
    {
        $actor = $request->user();
        abort_unless($actor, 401);
        $this->allocations->assertEnabled($actor);
        abort_unless(
            $this->allocations->canPerformIntermediaryAction($actor, 'edit'),
            403,
            'You do not have permission to release intermediary stock.',
        );

        $data = $request->validate([
            'unit_ids' => ['required', 'array', 'min:1', 'max:500'],
            'unit_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'reason' => ['required', 'in:wrong_item,excess_stock,intermediary_request,other'],
            'note' => ['nullable', 'string', 'max:500', 'required_if:reason,other'],
        ]);
        $organizationId = (int) $this->access->organizationId($actor, $request);
        if (! $this->allocations->isOrganizationAdmin($actor) && $actor->branch_id) {
            $branchScopedUnitCount = SerializedInventoryUnit::query()
                ->where('organization_id', $organizationId)
                ->where('branch_id', (int) $actor->branch_id)
                ->whereIn('id', $data['unit_ids'])
                ->count();
            if ($branchScopedUnitCount !== count($data['unit_ids'])) {
                abort(403, 'You can only release allocated stock in your assigned branch.');
            }
        }
        $units = $this->inventory->releaseFromRep(
            $actor,
            $data['unit_ids'],
            $data['reason'],
            isset($data['note']) ? trim($data['note']) : null,
        );

        return response()->json([
            'message' => 'Devices returned to unassigned branch stock.',
            'units' => $units->map(fn (SerializedInventoryUnit $unit) => $this->present($unit)),
        ]);
    }

    public function exportAllocatedToRep(Request $request)
    {
        $actor = $request->user();
        abort_unless($actor, 401);
        $this->allocations->assertEnabled($actor);

        $filters = $request->validate([
            'branch_id' => ['required', 'integer', 'min:1'],
            'user_id' => ['nullable', 'integer', 'min:1'],
            'product_code' => ['required', 'string', 'max:100'],
            'stock_location' => ['required', 'in:shop,store'],
        ]);
        $organizationId = (int) $this->access->organizationId($actor, $request);
        $branchId = (int) $filters['branch_id'];
        $this->access->assertBranchInOrganization($actor, $branchId, $request);
        $canViewAll = $this->allocations->canPerformIntermediaryAction($actor, 'view');
        if (! $canViewAll
            && isset($filters['user_id'])
            && (int) $filters['user_id'] !== (int) $actor->id) {
            abort(403, 'You can only export your own allocated devices.');
        }

        if (! $this->allocations->isOrganizationAdmin($actor)
            && $actor->branch_id
            && (int) $actor->branch_id !== $branchId) {
            abort(403, 'You can only export allocated devices in your assigned branch.');
        }

        $repId = $canViewAll
            ? (int) ($filters['user_id'] ?? 0)
            : (int) $actor->id;
        if ($repId <= 0) {
            throw ValidationException::withMessages([
                'user_id' => ['Select the sales rep whose allocated devices should be exported.'],
            ]);
        }
        $rep = User::query()
            ->where('organization_id', $organizationId)
            ->whereKey($repId)
            ->firstOrFail();
        if ($rep->is_admin || ($rep->branch_id && (int) $rep->branch_id !== $branchId)) {
            throw ValidationException::withMessages([
                'user_id' => ['Choose a sales rep assigned to this branch.'],
            ]);
        }
        $product = $this->product($organizationId, (string) $filters['product_code']);
        $this->inventory->assertTrackedProduct($product);

        $query = DB::table('serialized_inventory_units as unit')
            ->join('serialized_inventory_identifiers as identifier', function ($join) {
                $join->on('identifier.unit_id', '=', 'unit.id')
                    ->on('identifier.organization_id', '=', 'unit.organization_id')
                    ->where('identifier.slot', 1);
            })
            ->join('products as product', function ($join) use ($organizationId) {
                $join->whereRaw('BINARY product.product_code = BINARY unit.product_code')
                    ->where('product.organization_id', $organizationId);
            })
            ->leftJoin('branches as branch', 'branch.id', '=', 'unit.branch_id')
            ->leftJoin('users as rep', function ($join) use ($organizationId) {
                $join->on('rep.id', '=', 'unit.assigned_user_id')
                    ->where('rep.organization_id', $organizationId);
            })
            ->where('unit.organization_id', $organizationId)
            ->where('unit.branch_id', $branchId)
            ->where('unit.product_code', $product->product_code)
            ->whereRaw('BINARY unit.product_code = BINARY ?', [$product->product_code])
            ->where('unit.stock_location', $filters['stock_location'])
            ->where('unit.status', 'allocated')
            ->where('unit.assigned_user_id', $repId)
            ->select([
                'unit.product_code',
                'product.product_name',
                'branch.branch_name',
                'unit.stock_location',
                'rep.full_name as rep_name',
                'rep.username as rep_username',
                'identifier.imei',
            ])
            ->orderBy('unit.id');

        $filename = sprintf(
            'allocated-devices-%s-%d-%s.csv',
            preg_replace('/[^A-Za-z0-9._-]/', '-', (string) $product->product_code),
            $repId,
            $filters['stock_location'],
        );

        return response()->streamDownload(static function () use ($query): void {
            $output = fopen('php://output', 'wb');
            fputcsv($output, ['Product code', 'Product', 'Branch', 'Location', 'Sales rep', 'Username', 'IMEI']);
            foreach ($query->cursor() as $row) {
                fputcsv($output, [
                    self::csvSafeCell($row->product_code),
                    self::csvSafeCell($row->product_name),
                    self::csvSafeCell($row->branch_name),
                    $row->stock_location,
                    self::csvSafeCell($row->rep_name),
                    self::csvSafeCell($row->rep_username),
                    $row->imei,
                ]);
            }
            fclose($output);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    protected function product(int $organizationId, string $productCode): Product
    {
        return Product::query()
            ->where('organization_id', $organizationId)
            ->where('product_code', trim($productCode))
            ->firstOrFail();
    }

    protected function present(SerializedInventoryUnit $unit): array
    {
        return [
            'id' => (int) $unit->id,
            'organization_id' => (int) $unit->organization_id,
            'product_code' => (string) $unit->product_code,
            'branch_id' => (int) $unit->branch_id,
            'stock_location' => (string) $unit->stock_location,
            'status' => (string) $unit->status,
            'assigned_user_id' => $unit->assigned_user_id === null ? null : (int) $unit->assigned_user_id,
            'assigned_user' => $unit->assignedUser ? [
                'id' => (int) $unit->assignedUser->id,
                'name' => $unit->assignedUser->full_name,
                'username' => $unit->assignedUser->username,
            ] : null,
            'imei' => $unit->identifiers->firstWhere('slot', 1)?->imei,
            'imei_2' => $unit->identifiers->firstWhere('slot', 2)?->imei,
        ];
    }

    protected static function csvSafeCell(?string $value): ?string
    {
        if ($value !== null && preg_match('/^\s*[=+\-@]/u', $value) === 1) {
            return "'".$value;
        }

        return $value;
    }
}
