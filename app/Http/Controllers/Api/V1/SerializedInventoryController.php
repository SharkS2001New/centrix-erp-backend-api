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
            $query->whereIn('product_code', Product::query()
                ->where('organization_id', $organizationId)
                ->where('track_imei', true)
                ->select('product_code'))
                ->whereHas('identifiers', static fn ($identifiers) => $identifiers
                    ->where('normalized_imei', 'like', "%{$digits}%"));
            if (! empty($filters['stock_location'])) {
                $query->where('stock_location', $filters['stock_location']);
            }
        }

        if (! $actor->is_admin) {
            if ($this->allocations->enabledFor($actor)) {
                $query->where('status', 'allocated')
                    ->where('assigned_user_id', $actor->id);
            } else {
                $query->where('status', 'available');
            }
        } elseif (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['product_code']) &&
            ($search = trim((string) ($filters['q'] ?? '')))) {
            $query->whereHas('identifiers', static fn ($identifiers) => $identifiers
                ->where('imei', 'like', "%{$search}%"));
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
        abort_unless($this->allocations->isOrganizationAdmin($actor), 403, 'Only organization admins can allocate stock.');

        $data = $request->validate([
            'branch_id' => ['required', 'integer', 'min:1'],
            'user_id' => ['required', 'integer', 'min:1'],
            'product_code' => ['required', 'string', 'max:100'],
            'stock_location' => ['required', 'in:shop,store'],
            'unit_ids' => ['required', 'array', 'min:1', 'max:500'],
            'unit_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);
        $organizationId = (int) $this->access->organizationId($actor, $request);
        $this->access->assertBranchInOrganization($actor, (int) $data['branch_id'], $request);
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
            (int) $data['branch_id'],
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
        abort_unless($this->allocations->isOrganizationAdmin($actor), 403, 'Only organization admins can release allocated stock.');

        $data = $request->validate([
            'unit_ids' => ['required', 'array', 'min:1', 'max:500'],
            'unit_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);
        $units = $this->inventory->releaseFromRep($actor, $data['unit_ids']);

        return response()->json([
            'message' => 'Devices returned to unassigned branch stock.',
            'units' => $units->map(fn (SerializedInventoryUnit $unit) => $this->present($unit)),
        ]);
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
}
