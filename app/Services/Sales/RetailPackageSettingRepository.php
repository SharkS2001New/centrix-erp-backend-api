<?php

namespace App\Services\Sales;

use App\Models\Product;
use App\Models\RetailPackageSetting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class RetailPackageSettingRepository
{
    public function forProduct(Product $product): ?RetailPackageSetting
    {
        if (! $this->hasTenantColumns() || ! $product->organization_id) {
            return null;
        }
        $productId = $this->resolveProductId($product);
        if ($productId === null) {
            return null;
        }

        $setting = RetailPackageSetting::query()
            ->where('product_code', $product->product_code)
            ->where('organization_id', $product->organization_id)
            ->where('product_id', $productId)
            ->first();
        if ($setting) {
            return $setting;
        }

        $tenantLegacy = RetailPackageSetting::query()
            ->where('product_code', $product->product_code)
            ->where('organization_id', $product->organization_id)
            ->whereNull('product_id')
            ->first();
        if ($tenantLegacy) {
            return $tenantLegacy;
        }

        $legacy = RetailPackageSetting::query()
            ->where('product_code', $product->product_code)
            ->whereNull('organization_id')
            ->whereNull('product_id')
            ->first();

        return $legacy && $this->legacyCodeIsUnambiguous((string) $product->product_code)
            ? $legacy
            : null;
    }

    /**
     * Resolve settings for a product page without adding one query per product.
     *
     * @param  Collection<int, array<string, mixed>>  $products
     * @return Collection<string, RetailPackageSetting>
     */
    public function forProductRows(Collection $products): Collection
    {
        $productRows = $products->filter(
            fn (array $product): bool => ! empty($product['id'] ?? $product['_retail_package_product_id'] ?? null)
                && ! empty($product['organization_id'])
                && ! empty($product['product_code'])
        );
        if ($productRows->isEmpty()) {
            return collect();
        }

        if (! $this->hasTenantColumns()) {
            return collect();
        }

        $productIds = $productRows
            ->map(fn (array $product): int => (int) ($product['id'] ?? $product['_retail_package_product_id']))
            ->unique()
            ->values();
        $organizations = $productRows->pluck('organization_id')->unique()->values();
        $settings = RetailPackageSetting::query()
            ->whereIn('product_code', $productRows->pluck('product_code')->unique()->values())
            ->where(function (Builder $scope) use ($productIds, $organizations): void {
                $scope->whereIn('product_id', $productIds)
                    ->orWhere(function (Builder $legacyTenantScope) use ($organizations): void {
                        $legacyTenantScope->whereIn('organization_id', $organizations)
                            ->whereNull('product_id');
                    })
                    ->orWhere(function (Builder $legacyScope): void {
                        $legacyScope->whereNull('organization_id')
                            ->whereNull('product_id');
                    });
            })
            ->get();
        $unambiguousLegacyCodes = Product::withTrashed()
            ->whereIn(
                'product_code',
                $settings->filter(
                    fn (RetailPackageSetting $setting): bool => $setting->organization_id === null
                        && $setting->product_id === null,
                )->pluck('product_code')->unique(),
            )
            ->groupBy('product_code')
            ->havingRaw('COUNT(*) = 1')
            ->pluck('product_code')
            ->flip();
        $settingsByProduct = $settings
            ->filter(fn (RetailPackageSetting $setting): bool => $setting->product_id !== null)
            ->keyBy(fn (RetailPackageSetting $setting): string => (int) $setting->organization_id.':'.(int) $setting->product_id
            );
        $settingsByTenantCode = $settings
            ->filter(fn (RetailPackageSetting $setting): bool => $setting->organization_id !== null && $setting->product_id === null
            )
            ->keyBy(fn (RetailPackageSetting $setting): string => (int) $setting->organization_id.':'.$setting->product_code
            );
        $legacySettings = $settings
            ->filter(fn (RetailPackageSetting $setting): bool => $setting->organization_id === null && $setting->product_id === null
            )
            ->keyBy('product_code');
        $resolved = collect();
        foreach ($productRows as $product) {
            $organizationId = (int) $product['organization_id'];
            $productId = (int) ($product['id'] ?? $product['_retail_package_product_id']);
            $productCode = (string) $product['product_code'];
            $key = $organizationId.':'.$productId;
            $setting = $settingsByProduct->get($key);
            if ($setting?->product_code !== $productCode) {
                $setting = null;
            }
            $setting ??= $settingsByTenantCode->get($organizationId.':'.$productCode);
            if (
                ! $setting
                && $unambiguousLegacyCodes->has($productCode)
            ) {
                $setting = $legacySettings->get($productCode);
            }
            if ($setting) {
                $resolved->put($key, $setting);
            }
        }

        return $resolved;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{setting: RetailPackageSetting, wasExisting: bool, oldValues: ?array<string, mixed>}
     */
    public function upsertForProduct(Product $product, array $attributes): array
    {
        $organizationId = (int) $product->organization_id;
        $productId = $this->resolveProductId($product);
        if ($productId === null) {
            throw ValidationException::withMessages([
                'product_code' => ['The product must be saved before retail package settings can be configured.'],
            ]);
        }
        $productCode = (string) $product->product_code;
        $this->assertTenantColumnsExist();
        $tenantScoped = $this->tenantUniqueIndexExists();

        return DB::transaction(function () use (
            $product,
            $organizationId,
            $productId,
            $productCode,
            $tenantScoped,
            $attributes,
        ): array {
            $this->assertCanWriteForProduct($product);

            $existing = RetailPackageSetting::query()
                ->where('organization_id', $organizationId)
                ->where('product_id', $productId)
                ->where('product_code', $productCode)
                ->first();

            if (! $existing && ! $tenantScoped) {
                $existing = RetailPackageSetting::query()
                    ->where('product_code', $productCode)
                    ->whereNull('organization_id')
                    ->whereNull('product_id')
                    ->first();
            }

            $wasExisting = $existing !== null;
            $oldValues = $existing?->getAttributes();
            $setting = $existing ?? new RetailPackageSetting;
            $data = $attributes;
            $data['product_code'] = $productCode;
            $data['organization_id'] = $organizationId;
            $data['product_id'] = $productId;
            unset($data['backfill_source_id']);

            $setting->fill($data);
            $setting->save();

            return [
                'setting' => $setting->refresh(),
                'wasExisting' => $wasExisting,
                'oldValues' => $oldValues,
            ];
        });
    }

    public function assertCanWriteForProduct(Product $product): void
    {
        $this->assertTenantColumnsExist();
        $productId = $this->resolveProductId($product);
        if ($productId === null) {
            throw ValidationException::withMessages([
                'product_code' => ['The product must be saved before retail package settings can be configured.'],
            ]);
        }

        if ($this->tenantUniqueIndexExists()) {
            return;
        }

        $matchingProducts = Product::query()
            ->where('product_code', $product->product_code)
            ->get(['id', 'organization_id', 'branch_id']);
        if (
            $matchingProducts->count() !== 1
            || (int) $matchingProducts->first()->id !== $productId
            || (int) $matchingProducts->first()->organization_id !== (int) $product->organization_id
            || (int) ($matchingProducts->first()->branch_id ?? 0) !== (int) ($product->branch_id ?? 0)
        ) {
            throw ValidationException::withMessages([
                'product_code' => [
                    'Retail package settings for ambiguous product codes are temporarily read-only until tenant cutover is complete.',
                ],
            ]);
        }
    }

    private function resolveProductId(Product $product): ?int
    {
        $productId = (int) ($product->getAttribute('id') ?? 0);
        if ($productId > 0) {
            return $productId;
        }

        if (! $product->product_code || ! $product->organization_id) {
            return null;
        }

        $query = Product::query()
            ->where('product_code', $product->product_code)
            ->where('organization_id', $product->organization_id);
        if ($product->branch_id === null) {
            $query->whereNull('branch_id');
        } else {
            $query->where('branch_id', $product->branch_id);
        }

        $productId = $query->value('id');

        return $productId === null ? null : (int) $productId;
    }

    private function legacyCodeIsUnambiguous(string $productCode): bool
    {
        return Product::withTrashed()
            ->where('product_code', $productCode)
            ->count() === 1;
    }

    private function hasTenantColumns(): bool
    {
        return Schema::hasTable('retail_package_settings')
            && Schema::hasColumn('retail_package_settings', 'organization_id')
            && Schema::hasColumn('retail_package_settings', 'product_id');
    }

    private function assertTenantColumnsExist(): void
    {
        if (! $this->hasTenantColumns()) {
            throw ValidationException::withMessages([
                'product_code' => [
                    'Tenant-scoped retail package settings are not available until the tenant migration is applied.',
                ],
            ]);
        }
    }

    private function tenantUniqueIndexExists(): bool
    {
        if (! Schema::hasTable('retail_package_settings')) {
            return false;
        }

        foreach (Schema::getIndexes('retail_package_settings') as $index) {
            if (
                ($index['name'] ?? null) === 'uq_rps_org_product_code'
                && ($index['unique'] ?? false)
                && ($index['columns'] ?? []) === ['organization_id', 'product_code']
            ) {
                return true;
            }
        }

        return false;
    }
}
