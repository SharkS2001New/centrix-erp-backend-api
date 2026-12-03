<?php

namespace App\Services\Catalog;

use App\Models\Branch;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Auth\UserAccessService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ProductCatalogScopeService
{
    public function __construct(
        protected UserAccessService $access,
    ) {}

    public function headOfficeBranch(int $organizationId): ?Branch
    {
        return Branch::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->orderByRaw("CASE WHEN branch_code = 'HQ' THEN 0 ELSE 1 END")
            ->orderBy('id')
            ->first();
    }

    public function branchCount(int $organizationId): int
    {
        return (int) Branch::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->count();
    }

    public function hasMultipleBranches(int $organizationId): bool
    {
        return $this->branchCount($organizationId) > 1;
    }

    /** @return array<string, mixed> */
    public function metadata(int $organizationId): array
    {
        $head = $this->headOfficeBranch($organizationId);
        $count = $this->branchCount($organizationId);

        return [
            'multi_branch' => $count > 1,
            'branch_count' => $count,
            'head_office_branch_id' => $head?->id,
            'head_office_branch_code' => $head?->branch_code,
            'head_office_branch_name' => $head?->branch_name,
            'default_branch_id' => $head?->id,
        ];
    }

    public function catalogScopeForProduct(Product $product): string
    {
        return $product->branch_id === null ? 'organization' : 'branch';
    }

    /** @param  Builder<Product>  $query */
    public function scopeVisibleToBranch(Builder $query, int $organizationId, int $branchId): Builder
    {
        return $query
            ->where('products.organization_id', $organizationId)
            ->where(function (Builder $inner) use ($branchId) {
                $inner->whereNull('products.branch_id')
                    ->orWhere('products.branch_id', $branchId);
            });
    }

    /** @param  Builder<Product>  $query */
    public function scopeForUser(Builder $query, User $user, ?Request $request = null): Builder
    {
        $orgId = $this->access->organizationId($user, $request);
        if (! $orgId) {
            return $query->whereRaw('0 = 1');
        }

        $query->where('products.organization_id', $orgId);
        $limitedBranch = $this->access->branchId($user);
        if ($limitedBranch !== null) {
            $filterBranch = $request?->input('filter.branch_id') ?? $request?->input('branch_id');
            if ($filterBranch !== null && $filterBranch !== '') {
                $branchId = (int) $filterBranch;
                if ($orgId) {
                    $this->assertBranchInOrganization((int) $orgId, $branchId);
                }
                if ($branchId !== $limitedBranch) {
                    abort(403, 'You can only access your assigned branch.');
                }
            }
            return $this->scopeVisibleToBranch($query, (int) $orgId, $limitedBranch);
        }

        $filterBranch = $request?->input('filter.branch_id') ?? $request?->input('branch_id');
        if ($filterBranch !== null && $filterBranch !== '') {
            $branchId = (int) $filterBranch;
            $this->assertBranchInOrganization((int) $orgId, $branchId);

            return $this->scopeVisibleToBranch($query, (int) $orgId, $branchId);
        }

        return $query;
    }

    public function assertVisibleAtBranch(Product $product, int $branchId): void
    {
        if ($product->branch_id === null) {
            return;
        }

        if ((int) $product->branch_id !== $branchId) {
            throw ValidationException::withMessages([
                'product_code' => ['This product is not available at the selected branch.'],
            ]);
        }
    }

    /** @param  array<string, mixed>  $data */
    public function normalizeWriteData(
        User $user,
        array $data,
        ?Product $existing = null,
        ?Request $request = null,
    ): array
    {
        $resolvedOrgId = $this->access->organizationId($user, $request);
        if ($request !== null && $resolvedOrgId === null) {
            throw ValidationException::withMessages([
                'organization_id' => ['An active organization is required.'],
            ]);
        }
        if ($resolvedOrgId !== null) {
            if (
                (isset($data['organization_id']) && (int) $data['organization_id'] !== $resolvedOrgId)
                || ($existing && (int) $existing->organization_id !== $resolvedOrgId)
            ) {
                throw ValidationException::withMessages([
                    'organization_id' => ['The product must belong to your active organization.'],
                ]);
            }
        }

        $orgId = (int) ($resolvedOrgId ?? $existing?->organization_id ?? $user->organization_id ?? $data['organization_id'] ?? 0);
        if ($orgId <= 0) {
            throw ValidationException::withMessages([
                'organization_id' => ['Organization is required.'],
            ]);
        }
        $data['organization_id'] = $orgId;

        $catalogScope = strtolower((string) ($data['catalog_scope'] ?? ''));
        unset($data['catalog_scope']);

        if (! $this->hasMultipleBranches($orgId)) {
            $data['branch_id'] = null;

            return $data;
        }

        if ($catalogScope === '') {
            $catalogScope = $existing
                ? $this->catalogScopeForProduct($existing)
                : ($this->access->branchId($user) !== null || ($data['branch_id'] ?? null)
                    ? 'branch'
                    : 'organization');
        }

        if ($catalogScope === 'organization') {
            if (! $this->access->isOrgWide($user)) {
                throw ValidationException::withMessages([
                    'catalog_scope' => ['Only organization-wide users can create or assign organization-wide products.'],
                ]);
            }
            $data['branch_id'] = null;

            $supplierId = $data['supplier_id'] ?? $existing?->supplier_id;
            if ($supplierId !== null && $supplierId !== '') {
                $supplier = Supplier::query()
                    ->whereKey((int) $supplierId)
                    ->where('organization_id', $orgId)
                    ->whereNull('branch_id')
                    ->whereNull('deleted_at')
                    ->exists();
                if (! $supplier) {
                    throw ValidationException::withMessages([
                        'supplier_id' => ['Organization-wide products must use an organization-wide supplier.'],
                    ]);
                }
            }

            return $data;
        }

        if ($catalogScope !== 'branch') {
            throw ValidationException::withMessages([
                'catalog_scope' => ['Catalog scope must be organization or branch.'],
            ]);
        }

        $branchId = isset($data['branch_id']) && $data['branch_id'] !== ''
            ? (int) $data['branch_id']
            : null;

        if ($branchId === null) {
            $branchId = $this->access->branchId($user) ?? $this->headOfficeBranch($orgId)?->id;
        }

        if ($branchId === null) {
            throw ValidationException::withMessages([
                'branch_id' => ['Branch is required for branch-scoped products.'],
            ]);
        }

        $this->assertBranchInOrganization($orgId, $branchId);

        $limitedBranch = $this->access->branchId($user);
        if ($limitedBranch !== null && $limitedBranch !== $branchId) {
            throw ValidationException::withMessages([
                'branch_id' => ['You can only assign products to your branch.'],
            ]);
        }

        $data['branch_id'] = $branchId;

        $supplierId = $data['supplier_id'] ?? $existing?->supplier_id;
        if ($supplierId !== null && $supplierId !== '') {
            $supplier = Supplier::query()
                ->whereKey((int) $supplierId)
                ->where('organization_id', $orgId)
                ->where(function (Builder $visible) use ($branchId) {
                    $visible->whereNull('branch_id')->orWhere('branch_id', $branchId);
                })
                ->whereNull('deleted_at')
                ->exists();
            if (! $supplier) {
                throw ValidationException::withMessages([
                    'supplier_id' => ['The selected supplier is not available at this branch.'],
                ]);
            }
        }

        return $data;
    }

    public function findAccessibleProduct(
        string $productCode,
        int $organizationId,
        int $branchId,
    ): Product {
        $byCode = $this->findAccessibleProductsByCodes([$productCode], $organizationId, $branchId);
        $key = strtolower(trim($productCode));
        $product = $byCode->get($key);
        if (! $product) {
            throw ValidationException::withMessages([
                'product_code' => ['Product not found or is not available at this branch.'],
            ]);
        }

        return $product;
    }

    /**
     * Batch product lookup for checkout — one query instead of N per unique SKU.
     *
     * @param  list<string>  $productCodes
     * @return \Illuminate\Support\Collection<string, Product> keyed by lowercased product_code
     */
    public function findAccessibleProductsByCodes(
        array $productCodes,
        int $organizationId,
        int $branchId,
    ): \Illuminate\Support\Collection {
        $normalized = collect($productCodes)
            ->map(fn ($code) => trim((string) $code))
            ->filter()
            ->unique(fn ($code) => strtolower($code))
            ->values();

        if ($normalized->isEmpty()) {
            return collect();
        }

        if ($organizationId <= 0) {
            throw ValidationException::withMessages([
                'product_code' => ['Product not found or is not available at this branch.'],
            ]);
        }

        $lowerCodes = $normalized->map(fn ($code) => strtolower($code))->all();
        $placeholders = implode(',', array_fill(0, count($lowerCodes), '?'));
        $products = Product::query()
            ->where('organization_id', $organizationId)
            ->whereNull('deleted_at')
            ->whereRaw("LOWER(product_code) IN ({$placeholders})", $lowerCodes)
            ->with(['unit', 'vat'])
            ->get();

        $byCode = collect();
        foreach ($products as $product) {
            $key = strtolower((string) $product->product_code);
            if ($branchId > 0) {
                $this->assertVisibleAtBranch($product, $branchId);
            }
            $byCode->put($key, $product);
        }

        foreach ($normalized as $code) {
            $key = strtolower($code);
            if (! $byCode->has($key)) {
                throw ValidationException::withMessages([
                    'product_code' => ["Product \"{$code}\" not found or is not available at this branch."],
                ]);
            }
        }

        return $byCode;
    }

    protected function assertBranchInOrganization(int $organizationId, int $branchId): void
    {
        $exists = Branch::query()
            ->where('organization_id', $organizationId)
            ->where('id', $branchId)
            ->where('is_active', true)
            ->exists();

        if (! $exists) {
            throw ValidationException::withMessages([
                'branch_id' => ['The selected branch does not belong to this organization.'],
            ]);
        }
    }
}
