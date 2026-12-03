<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\PriceHistory;
use App\Models\Product;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class PriceHistoryController extends BaseResourceController
{
    protected function modelClass(): string
    {
        return PriceHistory::class;
    }

    protected function scopesByBranch(): bool
    {
        return false;
    }

    public function store(Request $request)
    {
        $user = $request->user();
        $data = $request->validate([
            'product_code' => 'required|string',
            'unit_price' => 'required|numeric|min:0',
            'cost_price' => 'required|numeric|min:0',
            'discount_pct' => 'nullable|numeric|min:0',
            'changed_at' => 'nullable|date',
        ]);
        $product = $this->accessibleProduct($request, $user, $data['product_code']);

        $row = PriceHistory::create([
            'product_code' => $data['product_code'],
            'branch_id' => $product->branch_id,
            'unit_price' => $data['unit_price'],
            'cost_price' => $data['cost_price'],
            'discount_pct' => $data['discount_pct'] ?? 0,
            'changed_by' => $user->id,
            'organization_id' => $product->organization_id,
            'changed_at' => $data['changed_at'] ?? now(),
        ]);

        return response()->json($row, 201);
    }

    public function index(Request $request)
    {
        $query = $this->baseQuery($request)
            ->with(['product:product_code,product_name,subcategory_id,unit_id', 'changedByUser:id,username,full_name']);

        if ($request->filled('date_from')) {
            $query->whereDate('changed_at', '>=', $request->input('date_from'));
        }

        if ($request->filled('date_to')) {
            $query->whereDate('changed_at', '<=', $request->input('date_to'));
        }

        if (
            ! $request->filled('date_from')
            && ! $request->filled('date_to')
            && ($days = (int) $request->input('days', 0))
        ) {
            $query->where('changed_at', '>=', now()->subDays(max(1, $days))->startOfDay());
        }

        if ($request->filled('changed_by')) {
            $query->where('changed_by', $request->input('changed_by'));
        }

        if ($request->filled('category_id')) {
            $subcategoryId = (int) $request->input('category_id');
            $query->whereHas('product', fn ($product) => $product->where('subcategory_id', $subcategoryId));
        }

        if ($q = trim((string) $request->input('q', ''))) {
            $query->where(function ($inner) use ($q) {
                $inner->where('product_code', 'like', "%{$q}%")
                    ->orWhereHas('product', fn ($product) => $product->where('product_name', 'like', "%{$q}%"));
            });
        }

        $perPage = min((int) $request->input('per_page', 25), 200);

        return response()->json(
            $query->orderByDesc('changed_at')->paginate($perPage),
        );
    }

    public function update(Request $request, string $id)
    {
        $model = $this->findScopedModel($request, $id);
        $data = $request->validate([
            'product_code' => 'sometimes|string',
            'unit_price' => 'sometimes|numeric|min:0',
            'cost_price' => 'sometimes|numeric|min:0',
            'discount_pct' => 'nullable|numeric|min:0',
            'changed_at' => 'nullable|date',
        ]);

        if (array_key_exists('product_code', $data)) {
            $product = $this->accessibleProduct($request, $request->user(), $data['product_code']);
            if (($model->branch_id === null ? null : (int) $model->branch_id)
                !== ($product->branch_id === null ? null : (int) $product->branch_id)) {
                throw ValidationException::withMessages([
                    'product_code' => ['A price history record cannot be moved to another branch.'],
                ]);
            }
            $data['branch_id'] = $product->branch_id;
        }

        $model->update($data);

        return response()->json($model);
    }

    protected function baseQuery(Request $request)
    {
        $query = parent::baseQuery($request);
        $user = $request->user();
        if ($user) {
            $branchId = $this->access()->branchId($user);
            if (! $this->access()->isOrgWide($user) && $branchId === null) {
                return $query->whereRaw('0 = 1');
            }

            $this->access()->scopeBranchIfLimitedOrShared($query, $user);
        }

        return $query->whereHas('product');
    }

    private function accessibleProduct(Request $request, User $user, string $productCode): Product
    {
        $organizationId = $this->access()->organizationId($user, $request);
        if ($organizationId === null) {
            throw ValidationException::withMessages([
                'product_code' => ['A valid organization context is required.'],
            ]);
        }

        $query = Product::query()
            ->where('organization_id', $organizationId)
            ->where('product_code', $productCode);
        $branchId = $this->access()->branchId($user);
        if (! $this->access()->isOrgWide($user) && $branchId === null) {
            throw ValidationException::withMessages([
                'product_code' => ['A branch context is required to access this product.'],
            ]);
        }

        if ($branchId !== null) {
            $query->where(function ($scope) use ($branchId): void {
                $scope->whereNull('branch_id')->orWhere('branch_id', $branchId);
            });
        }

        $product = $query->first();
        if (! $product) {
            throw ValidationException::withMessages([
                'product_code' => ['The selected product is not available in your organization or branch.'],
            ]);
        }

        return $product;
    }
}
