<?php

namespace App\Services\Catalog;

use App\Models\Product;
use App\Models\ProductAttributeDefinition;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ProductAttributeService
{
    public function clientSupportsProductAttributes(?Request $request): bool
    {
        $client = strtolower(trim((string) $request?->header('X-Centrix-Client')));

        return in_array($client, ['centrix-erp-web', 'centrixerpasmobileapp'], true);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, ProductAttributeDefinition>
     */
    public function enabledDefinitions(int $organizationId, ?int $branchId = null, ?Request $request = null)
    {
        return $this->definitions($organizationId, $branchId, true, $request);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, ProductAttributeDefinition>
     */
    public function definitions(
        int $organizationId,
        ?int $branchId = null,
        bool $enabledOnly = false,
        ?Request $request = null,
    )
    {
        $cacheKey = 'product_attributes.'.$organizationId.'.'.($branchId ?? 'all').'.'.($enabledOnly ? 'enabled' : 'all');
        if ($request?->attributes->has($cacheKey)) {
            return $request->attributes->get($cacheKey);
        }

        $query = ProductAttributeDefinition::query()
            ->where('organization_id', $organizationId)
            ->orderBy('sort_order')
            ->orderBy('id');
        if ($branchId !== null) {
            $query->where('branch_id', $branchId);
        }
        if ($enabledOnly) {
            $query->where('enabled', true);
        }

        $definitions = $query->get();
        $request?->attributes->set($cacheKey, $definitions);

        return $definitions;
    }

    /**
     * @param  array<string, mixed>|null  $submitted
     * @param  array<string, mixed>|null  $existing
     * @return array<string, string>
     */
    public function mergeProductValues(
        int $organizationId,
        int $branchId,
        ?array $submitted,
        ?array $existing = null,
        ?Request $request = null,
        ?Collection $allDefinitions = null,
    ): array {
        $allDefinitions ??= $this->definitions($organizationId, $branchId, false, $request);
        $definitions = $allDefinitions->where('enabled', true)->keyBy('attribute_key');
        $merged = is_array($existing) ? $existing : [];

        foreach ($submitted ?? [] as $key => $value) {
            $key = is_string($key) ? $key : '';
            $definition = $definitions->get($key);
            if (! $definition) {
                throw ValidationException::withMessages([
                    'extra_attributes.'.$key => ['This product field is not enabled for this branch.'],
                ]);
            }

            if ($value === null || $value === '') {
                unset($merged[$key]);
                continue;
            }

            if (! is_scalar($value)) {
                throw ValidationException::withMessages([
                    'extra_attributes.'.$key => ['Enter a text or numeric value.'],
                ]);
            }

            $normalized = trim((string) $value);
            if (mb_strlen($normalized) > 255) {
                throw ValidationException::withMessages([
                    'extra_attributes.'.$key => ['Values must be 255 characters or fewer.'],
                ]);
            }

            if ($definition->value_type === 'number' && ($normalized === '' || ! is_numeric($normalized))) {
                throw ValidationException::withMessages([
                    'extra_attributes.'.$key => ['Enter a valid number.'],
                ]);
            }

            $merged[$key] = $normalized;
        }

        foreach ($definitions as $key => $definition) {
            if (! $definition->is_required) {
                continue;
            }

            $value = $merged[$key] ?? null;
            if (! is_scalar($value) || trim((string) $value) === '') {
                throw ValidationException::withMessages([
                    'extra_attributes.'.$key => ['This product field is required.'],
                ]);
            }
        }

        $knownDefinitions = $allDefinitions->keyBy('attribute_key');

        return array_intersect_key($merged, $knownDefinitions->all());
    }

    /**
     * @return array<string, string>
     */
    public function visibleProductValues(Product $product, ?Request $request = null): array
    {
        $values = is_array($product->extra_attributes) ? $product->extra_attributes : [];
        if ($product->branch_id === null) {
            return [];
        }
        $definitions = $this->enabledDefinitions((int) $product->organization_id, (int) $product->branch_id, $request);

        return array_intersect_key($values, $definitions->keyBy('attribute_key')->all());
    }

    /**
     * @return array<string, string>
     */
    public function visibleLabels(Product $product, ?Request $request = null): array
    {
        if ($product->branch_id === null) {
            return [];
        }
        return $this->enabledDefinitions((int) $product->organization_id, (int) $product->branch_id, $request)
            ->pluck('label', 'attribute_key')
            ->all();
    }
}
