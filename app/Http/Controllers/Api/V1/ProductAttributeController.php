<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\ProductAttributeDefinition;
use App\Services\Auth\UserAccessService;
use App\Services\Catalog\ProductAttributeService;
use App\Services\Erp\ErpContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductAttributeController extends Controller
{
    public function __construct(
        protected ErpContext $erp,
        protected UserAccessService $access,
        protected ProductAttributeService $attributes,
    ) {}

    public function index(Request $request)
    {
        if (! $this->attributes->clientSupportsProductAttributes($request)) {
            return response()->json(['data' => []]);
        }

        $organization = $this->erp->resolveOrganization($request);
        $branchId = $this->resolveBranchId($request, false);
        $definitions = $this->attributes->definitions(
            (int) $organization->id,
            $branchId,
            true,
            $request,
        );

        if ($branchId === null) {
            $definitions = $definitions->unique('attribute_key')->values();
        }

        return response()->json([
            'data' => $definitions
                ->map(fn (ProductAttributeDefinition $definition): array => $this->present($definition))
                ->values(),
        ]);
    }

    public function settings(Request $request)
    {
        abort_unless($this->attributes->clientSupportsProductAttributes($request), 403);

        $organization = $this->erp->resolveOrganization($request);
        $branchId = $this->resolveBranchId($request, true);

        return response()->json([
            'data' => $this->attributes
                ->definitions((int) $organization->id, $branchId, false, $request)
                ->map(fn (ProductAttributeDefinition $definition): array => $this->present($definition))
                ->values(),
        ]);
    }

    public function updateSettings(Request $request)
    {
        abort_unless($this->attributes->clientSupportsProductAttributes($request), 403);

        $organization = $this->erp->resolveOrganization($request);
        $branchId = $this->resolveBranchId($request, true);
        $data = $request->validate([
            'attributes' => 'present|array|max:12',
            'attributes.*.attribute_key' => ['required', 'string', 'max:48', 'regex:/^[a-z][a-z0-9_]*$/', 'distinct'],
            'attributes.*.label' => 'required|string|max:64',
            'attributes.*.value_type' => 'required|in:text,number',
            'attributes.*.enabled' => 'required|boolean',
            'attributes.*.required' => 'sometimes|boolean',
            'attributes.*.sort_order' => 'nullable|integer|min:0|max:10000',
        ]);

        $definitions = DB::transaction(function () use ($data, $organization, $branchId) {
            ProductAttributeDefinition::query()
                ->where('organization_id', $organization->id)
                ->where('branch_id', $branchId)
                ->update(['enabled' => false, 'updated_at' => now()]);

            foreach ($data['attributes'] as $index => $attribute) {
                $definition = ProductAttributeDefinition::query()->firstOrNew([
                    'organization_id' => $organization->id,
                    'branch_id' => $branchId,
                    'attribute_key' => $attribute['attribute_key'],
                ]);
                $isNew = ! $definition->exists;
                $definition->label = trim($attribute['label']);
                $definition->value_type = $attribute['value_type'];
                $definition->enabled = (bool) $attribute['enabled'];
                $definition->sort_order = $attribute['sort_order'] ?? $index;
                if (array_key_exists('required', $attribute)) {
                    $definition->is_required = (bool) $attribute['required'];
                } elseif ($isNew) {
                    $definition->is_required = false;
                }
                $definition->save();
            }

            return ProductAttributeDefinition::query()
                ->where('organization_id', $organization->id)
                ->where('branch_id', $branchId)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get();
        });

        return response()->json([
            'data' => $definitions->map(fn (ProductAttributeDefinition $definition): array => $this->present($definition)),
        ]);
    }

    protected function resolveBranchId(Request $request, bool $required): ?int
    {
        $organization = $this->erp->resolveOrganization($request);
        $user = $request->user();
        $branchId = $request->input('branch_id');
        $limitedBranch = $user ? $this->access->branchId($user) : null;

        if (($branchId === null || $branchId === '') && $limitedBranch !== null) {
            $branchId = $limitedBranch;
        }

        if ($branchId === null || $branchId === '') {
            $branches = Branch::query()
                ->where('organization_id', $organization->id)
                ->where('is_active', true)
                ->orderBy('id')
                ->limit(2)
                ->pluck('id');
            if ($branches->count() === 1) {
                $branchId = (int) $branches->first();
            } elseif ($required) {
                throw ValidationException::withMessages([
                    'branch_id' => ['Select a branch to configure product fields.'],
                ]);
            } else {
                return null;
            }
        }

        $branchId = (int) $branchId;
        if ($user) {
            $this->access->assertBranchInOrganization($user, $branchId, $request);
        }
        $exists = Branch::query()
            ->where('id', $branchId)
            ->where('organization_id', $organization->id)
            ->where('is_active', true)
            ->exists();
        if (! $exists) {
            throw ValidationException::withMessages([
                'branch_id' => ['The selected branch is not active in this organization.'],
            ]);
        }
        if ($limitedBranch !== null && $branchId !== $limitedBranch) {
            abort(403, 'You can only manage product fields for your assigned branch.');
        }

        return $branchId;
    }

    /**
     * @return array<string, mixed>
     */
    protected function present(ProductAttributeDefinition $definition): array
    {
        return [
            'attribute_key' => $definition->attribute_key,
            'label' => $definition->label,
            'value_type' => $definition->value_type,
            'enabled' => (bool) $definition->enabled,
            'required' => (bool) $definition->is_required,
            'sort_order' => (int) $definition->sort_order,
            'branch_id' => (int) $definition->branch_id,
        ];
    }
}
