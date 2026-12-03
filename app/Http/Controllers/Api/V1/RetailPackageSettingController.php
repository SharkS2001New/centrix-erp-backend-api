<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Product;
use App\Models\RetailPackageSetting;
use App\Models\SubCategory;
use App\Services\Catalog\ProductCatalogScopeService;
use App\Services\Catalog\CatalogPricingBroadcastService;
use App\Services\Sales\RetailPackageQuantityService;
use App\Services\Sales\RetailPackageSettingRepository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class RetailPackageSettingController extends BaseResourceController
{
    protected function modelClass(): string
    {
        return RetailPackageSetting::class;
    }

    protected function scopesByOrganization(): bool
    {
        return false;
    }

    protected function fillableFields(): array
    {
        return array_values(array_diff(parent::fillableFields(), ['product_id']));
    }

    protected function settingsQuery(Request $request)
    {
        $query = $this->baseQuery($request)->with([
            'product:id,product_code,product_name,unit_id,subcategory_id',
            'product.unit',
        ]);
        $user = $request->user();
        if (! $user) {
            return $query->whereRaw('0 = 1');
        }

        $organizationId = $this->access()->organizationId($user, $request);
        if (! $organizationId) {
            return $query->whereRaw('0 = 1');
        }

        $query
            ->where('retail_package_settings.organization_id', $organizationId)
            ->whereHas('product', function (Builder $productQuery) use ($request, $user): void {
                app(ProductCatalogScopeService::class)
                    ->scopeForUser($productQuery, $user, $request);
            });

        return $query;
    }

    protected function presentSetting(RetailPackageSetting $setting, ?Request $request = null): array
    {
        $payload = $setting->toArray();
        $product = $setting->relationLoaded('product') ? $setting->product : null;
        $payload['product_name'] = $product?->product_name;
        $payload['product_unit_id'] = $product?->unit_id;
        $payload['product_subcategory_id'] = $product?->subcategory_id;
        $unit = $product?->unit;
        $payload['quantity_options'] = $unit
            ? app(RetailPackageQuantityService::class)->optionsForUnit(
                $unit,
                (bool) $setting->sell_retail_packages_only,
            )
            : [];
        if (is_array($payload['product'] ?? null)) {
            unset($payload['product']['unit']);
        }

        return $payload;
    }

    public function index(Request $request)
    {
        $query = $this->settingsQuery($request);

        foreach ((array) $request->input('filter', []) as $col => $val) {
            if (in_array($col, $this->filterableColumns(), true)) {
                $query->where($col, $val);
            }
        }

        if ($q = trim((string) $request->input('q', ''))) {
            $query->where(function ($inner) use ($q) {
                $inner->where('product_code', 'like', "%{$q}%")
                    ->orWhereHas('product', fn ($product) => $product->where('product_name', 'like', "%{$q}%"));
            });
        }

        $productCodes = $request->input('product_codes');
        if (is_string($productCodes) && trim($productCodes) !== '') {
            $codes = array_values(array_filter(array_map('trim', explode(',', $productCodes))));
            if ($codes !== []) {
                $query->whereIn('product_code', array_slice($codes, 0, 200));
            }
        } elseif (is_array($productCodes) && $productCodes !== []) {
            $codes = array_values(array_filter(array_map('strval', $productCodes)));
            if ($codes !== []) {
                $query->whereIn('product_code', array_slice($codes, 0, 200));
            }
        }

        $subcategoryId = (int) $request->input('subcategory_id', 0);
        $categoryId = (int) $request->input('category_id', 0);
        if ($subcategoryId > 0) {
            $query->whereHas('product', fn ($product) => $product->where('subcategory_id', $subcategoryId));
        } elseif ($categoryId > 0) {
            // Parent category (unlike product list, which treats category_id as subcategory).
            $subIds = SubCategory::query()
                ->where('category_id', $categoryId)
                ->pluck('id')
                ->all();
            if ($subIds === []) {
                $query->whereRaw('0 = 1');
            } else {
                $query->whereHas('product', fn ($product) => $product->whereIn('subcategory_id', $subIds));
            }
        }

        $perPage = min((int) $request->input('per_page', 25), 500);
        $this->applyListOrdering($request, $query, 'id', 'desc');

        return response()->json(
            $query->paginate($perPage)->through(
                fn (RetailPackageSetting $row) => $this->presentSetting($row, $request),
            ),
        );
    }

    public function show(Request $request, string $id, ?string $nestedId = null)
    {
        $model = $this->settingsQuery($request)
            ->where($this->routeKeyColumn(), $this->resolveResourceId($id, $nestedId))
            ->firstOrFail();

        return response()->json($this->presentSetting($model, $request));
    }

    public function store(Request $request)
    {
        $rules = array_fill_keys($this->fillableFields(), 'nullable');
        $rules['sell_retail_packages_only'] = 'sometimes|boolean';
        $rules['enable_retail_package_quantity_selection'] = 'sometimes|boolean';
        $data = $request->validate($rules);
        $productCode = trim((string) ($data['product_code'] ?? ''));
        if ($productCode === '') {
            return response()->json([
                'message' => 'The product code field is required.',
                'errors' => ['product_code' => ['The product code field is required.']],
            ], 422);
        }
        $data['product_code'] = $productCode;
        $product = $this->findProductForRequest($request, $productCode);
        $this->assertPackageOnlyRetailSetting($product, (bool) ($data['sell_retail_packages_only'] ?? false));
        if ((bool) ($data['enable_retail_package_quantity_selection'] ?? false)) {
            app(RetailPackageQuantityService::class)->assertCanEnable($product);
        }
        $data['organization_id'] = $product->organization_id;
        $data['product_id'] = $product->id;

        $result = app(RetailPackageSettingRepository::class)->upsertForProduct($product, $data);
        $model = $result['setting'];
        $prevMarkup = $result['wasExisting']
            ? (float) ($result['oldValues']['markup_price'] ?? 0)
            : 0;
        $wasExisting = $result['wasExisting'];
        $model = $this->settingsQuery($request)->findOrFail($model->id);

        $user = $request->user();
        if ($user && $this->auditable()) {
            $this->auditLogger()->logModel(
                $user,
                $wasExisting ? 'update' : 'create',
                $model,
                $wasExisting ? $result['oldValues'] : null,
                $model->getAttributes(),
                $request,
            );
        }

        $nextMarkup = (float) ($model->markup_price ?? 0);
        if (! $wasExisting || $nextMarkup !== $prevMarkup) {
            $this->broadcastMarkupChanged($model, $prevMarkup, $nextMarkup);
        }

        return response()->json($this->presentSetting($model, $request), $wasExisting ? 200 : 201);
    }

    public function update(Request $request, string $id, ?string $nestedId = null)
    {
        $settingId = $this->resolveResourceId($id, $nestedId);
        $existing = $this->settingsQuery($request)->findOrFail($settingId);
        $prevMarkup = $existing ? (float) ($existing->markup_price ?? 0) : 0;
        $productCode = trim((string) $request->input('product_code', $existing->product_code));
        if ($productCode === '') {
            throw ValidationException::withMessages([
                'product_code' => ['The product code field is required.'],
            ]);
        }
        $product = $this->findProductForRequest($request, $productCode);
        if ($existing->organization_id === null && $existing->product_code !== $product->product_code) {
            throw ValidationException::withMessages([
                'product_code' => [
                    'A legacy retail package setting cannot be reassigned before tenant cutover.',
                ],
            ]);
        }
        $request->validate([
            'sell_retail_packages_only' => 'sometimes|boolean',
            'enable_retail_package_quantity_selection' => 'sometimes|boolean',
        ]);
        $nextPackageOnly = $request->has('sell_retail_packages_only')
            ? $request->boolean('sell_retail_packages_only')
            : (bool) $existing->sell_retail_packages_only;
        $this->assertPackageOnlyRetailSetting($product, $nextPackageOnly);
        if (
            $request->has('enable_retail_package_quantity_selection')
            && $request->boolean('enable_retail_package_quantity_selection')
        ) {
            app(RetailPackageQuantityService::class)->assertCanEnable($product);
        }
        app(RetailPackageSettingRepository::class)->assertCanWriteForProduct($product);

        $rules = array_fill_keys($this->fillableFields(), 'nullable');
        $data = $request->validate($rules);
        unset($data['organization_id'], $data['product_id']);

        $duplicate = RetailPackageSetting::query()
            ->where('organization_id', $product->organization_id)
            ->where('product_code', $product->product_code)
            ->where('id', '!=', $existing->id)
            ->exists();
        if ($duplicate) {
            throw ValidationException::withMessages([
                'product_code' => ['This product already has retail package settings.'],
            ]);
        }

        $oldValues = $existing->getAttributes();
        $data['product_code'] = $product->product_code;
        $data['organization_id'] = $product->organization_id;
        $data['product_id'] = $product->id;
        $existing->fill($data)->save();
        $model = $existing->refresh();

        $user = $request->user();
        if ($user && $this->auditable()) {
            $this->auditLogger()->logModel(
                $user,
                'update',
                $model,
                $oldValues,
                $model->getAttributes(),
                $request,
            );
        }

        $nextMarkup = (float) ($model->markup_price ?? 0);
        if ($nextMarkup !== $prevMarkup) {
            $this->broadcastMarkupChanged($model, $prevMarkup, $nextMarkup);
        }

        return response()->json($this->presentSetting($model, $request));
    }

    public function destroy(Request $request, string $id)
    {
        $model = $this->settingsQuery($request)->findOrFail($this->resolveResourceId($id));
        $product = $this->findProductForRequest($request, (string) $model->product_code);
        app(RetailPackageSettingRepository::class)->assertCanWriteForProduct($product);

        $user = $request->user();
        if ($user && $this->auditable()) {
            $this->auditLogger()->logModel(
                $user,
                'delete',
                $model,
                $model->getAttributes(),
                null,
                $request,
            );
        }
        $model->delete();

        return response()->json(null, 204);
    }

    protected function findProductForRequest(Request $request, string $productCode): Product
    {
        $user = $request->user();
        if (! $user) {
            abort(404);
        }
        if (! $this->access()->organizationId($user, $request)) {
            abort(404);
        }

        $query = Product::query()->where('product_code', $productCode);
        app(ProductCatalogScopeService::class)->scopeForUser($query, $user, $request);

        return $query->firstOrFail();
    }

    protected function assertPackageOnlyRetailSetting(Product $product, bool $enabled): void
    {
        if ($enabled && (! $product->sell_on_retail || $product->sell_by_amount)) {
            throw ValidationException::withMessages([
                'sell_retail_packages_only' => [
                    'Package-only retail requires retail selling and cannot be used with sell-by-amount products.',
                ],
            ]);
        }

        if ($enabled) {
            $product->loadMissing('unit');
            $uom = $product->unit;
            $conversion = (float) ($uom?->conversion_factor ?? 1);
            $hasFullPackage = $conversion > 1;
            $hasMiddlePackage = trim((string) ($uom?->middle_packaging_label ?? '')) !== ''
                && (
                    (float) ($uom?->middle_factor ?? 0) > 1
                    || (! (bool) ($uom?->uses_small_packaging ?? true) && $conversion > 1)
                );
            if (! $hasFullPackage && ! $hasMiddlePackage) {
                throw ValidationException::withMessages([
                    'sell_retail_packages_only' => [
                        'Package-only retail requires a product unit with a configured full or middle package.',
                    ],
                ]);
            }
        }
    }

    protected function broadcastMarkupChanged(
        RetailPackageSetting $model,
        float $previousMarkupPrice,
        float $newMarkupPrice,
    ): void {
        $product = $model->relationLoaded('product')
            ? $model->product
            : $model->product()->first();
        $orgId = (int) ($product?->organization_id ?? 0);
        if ($orgId <= 0) {
            return;
        }

        app(CatalogPricingBroadcastService::class)->notifyMarkupChanged(
            $orgId,
            (string) $model->product_code,
            $product?->product_name,
            request()->user()?->id,
            $previousMarkupPrice,
            $newMarkupPrice,
        );
    }
}
