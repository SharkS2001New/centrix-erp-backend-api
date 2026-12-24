<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Branch;
use App\Models\Organization;
use App\Models\PriceHistory;
use App\Models\Product;
use App\Models\RetailPackageSetting;
use App\Models\StockReservation;
use App\Models\Uom;
use App\Models\Vat;
use App\Services\Auth\UserPermissionService;
use App\Services\Catalog\CatalogPricingBroadcastService;
use App\Services\Catalog\ProductCatalogScopeService;
use App\Services\Catalog\ProductAttributeService;
use App\Services\Catalog\ProductStyleCatalogueService;
use App\Services\Erp\ErpContext;
use App\Services\Erp\IndustryRegistry;
use App\Services\Inventory\BranchStockService;
use App\Services\Inventory\OpeningStockService;
use App\Services\Inventory\SalesRepStockAllocationService;
use App\Services\Inventory\SaleStockLocationResolver;
use App\Services\Inventory\StockLocationResolver;
use App\Services\Sales\MobileProductListSettings;
use App\Services\Sales\RetailPackageQuantityService;
use App\Services\Sales\RetailPackageSettingRepository;
use App\Services\Storage\PublicMediaR2SettingsResolver;
use App\Support\OrganizationPublicStorage;
use App\Support\ReferentialIntegrityMessage;
use App\Support\RemoteProductImageImporter;
use App\Support\SqlLikeSearch;
use App\Support\StoredPublicFile;
use App\Support\UploadedImageProcessor;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class ProductController extends BaseResourceController
{
    public function __construct(
        protected ProductCatalogScopeService $catalogScope,
        protected BranchStockService $branchStock,
        protected OpeningStockService $openingStock,
        protected ErpContext $erp,
        protected SalesRepStockAllocationService $repStock,
        protected ProductAttributeService $productAttributes,
        protected ProductStyleCatalogueService $styles,
    ) {}

    protected function modelClass(): string
    {
        return Product::class;
    }

    protected function routeKeyColumn(): string
    {
        return 'product_code';
    }

    protected function scopesByOrganization(): bool
    {
        return false;
    }

    protected function scopesByBranch(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    protected function presentProduct(
        Product $product,
        ?Request $request = null,
        bool $skipBranchOverlay = false,
    ): array {
        $product->loadMissing('subCategory:id,subcategory_name,category_id');
        $data = array_merge($product->toArray(), [
            'catalog_scope' => $this->catalogScope->catalogScopeForProduct($product),
            'subcategory_name' => $product->subCategory?->subcategory_name,
            'branch_name' => $product->relationLoaded('branch')
                ? $product->branch?->branch_name
                : null,
        ]);
        if ($this->productAttributes->clientSupportsProductAttributes($request)) {
            $data['extra_attributes'] = $this->productAttributes->visibleProductValues($product, $request);
            $data['extra_attribute_labels'] = $this->productAttributes->visibleLabels($product, $request);
        } else {
            unset($data['extra_attributes'], $data['extra_attribute_labels']);
        }
        if ($product->is_service) {
            $product->loadMissing('serviceComponents.component');
            $components = $product->serviceComponents;
            if ($components->isEmpty()) {
                $components = \Illuminate\Support\Facades\DB::table('product_service_components')
                    ->where('organization_id', $product->organization_id)
                    ->where('service_product_code', $product->product_code)
                    ->orderBy('id')
                    ->get()
                    ->map(function ($row) use ($product) {
                        $componentName = Product::query()
                            ->where('organization_id', $product->organization_id)
                            ->where('product_code', (string) $row->component_product_code)
                            ->value('product_name');
                        return [
                            'product_code' => (string) $row->component_product_code,
                            'product_name' => (string) ($componentName ?: $row->component_product_code),
                            'quantity' => number_format((float) $row->quantity, 4, '.', ''),
                        ];
                    });
                $data['service_components'] = $components->values()->all();
            } else {
                $data['service_components'] = $components
                    ->map(static fn ($row): array => [
                        'product_code' => (string) $row->component_product_code,
                        'product_name' => (string) ($row->component?->product_name ?? $row->component_product_code),
                        'quantity' => number_format((float) $row->quantity, 4, '.', ''),
                    ])
                    ->values()
                    ->all();
            }
            $data['service_casual_rates'] = app(\App\Services\Sales\ServiceCasualPayService::class)
                ->presentRates($product);
            $data['service_payment_rule'] = app(\App\Services\Sales\ServicePaymentRuleService::class)
                ->presentForProduct($product);
        }
        if (! $this->canManageProductCost($request)) {
            unset($data['last_cost_price']);
        }
        $user = $request?->user();
        if (! $user || ! $this->repStock->enabledFor($user)) {
            unset($data['intermediary_wholesale_price']);
        }

        if ($this->productImagesEnabledForRequest($request)) {
            $data['has_image'] = filled($product->image_path);
        } else {
            unset($data['image_path'], $data['image_url'], $data['image_version'], $data['has_image']);
        }

        if ($skipBranchOverlay || ! $request) {
            return $data;
        }

        $user = $request->user();
        $branchId = $this->branchStock->resolveBranchIdOptional($user, $request);
        if ($branchId !== null) {
            $data = $this->branchStock->overlayPayload($data, $branchId);
            if (! $user
                || $this->repStock->isOrganizationAdmin($user)
                || ! $this->repStock->sellsFromUnassignedPool($user)) {
                $data = $this->applyRepStockCatalogItem($data, $request, $branchId);
            }
            if ($this->shouldUseSalesConsumerStock($request)) {
                $data = $this->branchStock->applySalesConsumerStock(
                    $data,
                    $this->salesConsumerStockLocation($request),
                    $this->salesConsumerStockSplitEnabled($request),
                );
            }
        } elseif ($user
            && $this->repStock->enabledFor($user)
            && ! $this->repStock->sellsFromUnassignedPool($user)) {
            $data = $this->applyRepStockCatalogItem($data, $request, null);
        }

        return $data;
    }

    protected function canManageProductCost(?Request $request): bool
    {
        $user = $request?->user();
        if (! $user) {
            return false;
        }

        return (bool) $user->is_admin
            || (bool) $user->is_super_admin
            || app(UserPermissionService::class)
                ->hasPermission($user, 'catalogue.cost_price.view');
    }

    protected function assertCanManageProductCost(Request $request, array $data): void
    {
        if (array_key_exists('last_cost_price', $data) && ! $this->canManageProductCost($request)) {
            throw ValidationException::withMessages([
                'last_cost_price' => ['Only administrators or users with product cost price permission can set cost price.'],
            ]);
        }
    }

    protected function productImagesEnabledForRequest(?Request $request): bool
    {
        $user = $request?->user();
        if (! $user) {
            return false;
        }

        return $this->erp->gateForUser($user)->productImagesEnabled();
    }

    protected function assertProductImagesEnabled(Request $request): void
    {
        if ($this->productImagesEnabledForRequest($request)) {
            return;
        }

        abort(
            Response::HTTP_UNPROCESSABLE_ENTITY,
            'Product photos are not enabled for this organization. Ask a Platform Admin to turn on Show product images.',
        );
    }

    protected function requireProductImages(?Request $request = null): bool
    {
        $user = $request?->user();
        if (! $user) {
            return false;
        }

        return (bool) ($this->erp->gateForUser($user)->moduleSettings('sales')['require_product_images'] ?? false);
    }

    protected function assertProductImageNotRequired(Request $request): void
    {
        if (! $this->requireProductImages($request)) {
            return;
        }

        throw ValidationException::withMessages([
            'image' => ['This organization requires a product image.'],
        ]);
    }

    protected function shouldUseSalesConsumerStock(?Request $request): bool
    {
        if (! $request) {
            return false;
        }

        if ($request->boolean('sales_stock')) {
            return true;
        }

        return in_array($this->salesLoginChannel($request), ['mobile', 'pos'], true);
    }

    protected function shouldFilterMobileInStock(?Request $request): bool
    {
        if (! $request || $request->boolean('include_out_of_stock')) {
            return false;
        }

        if ($this->salesLoginChannel($request) !== 'mobile') {
            return false;
        }

        $user = $request->user();
        if (! $user) {
            return true;
        }

        $gate = $this->erp->gateForUser($user);

        return app(MobileProductListSettings::class)->filtersToInStockOnly(
            $gate->moduleSettings('sales'),
        );
    }

    protected function salesLoginChannel(?Request $request): string
    {
        if (! $request?->user()) {
            return '';
        }

        $token = $request->user()->currentAccessToken();

        return strtolower((string) ($token->login_channel ?? ''));
    }

    protected function salesConsumerStockLocation(?Request $request): ?string
    {
        if (! $request?->user()) {
            return null;
        }

        $loginChannel = $this->salesLoginChannel($request);
        $channel = match ($loginChannel) {
            'mobile' => 'mobile',
            'centrix_as_mobile', 'pos' => 'pos',
            default => 'backend',
        };
        $gate = $this->erp->gateForUser($request->user());

        return SaleStockLocationResolver::forCatalogList(
            $channel,
            $gate->moduleSettings('inventory'),
            $gate->moduleSettings('sales'),
        );
    }

    protected function salesConsumerStockSplitEnabled(?Request $request): bool
    {
        if (! $request?->user()) {
            return false;
        }

        $gate = $this->erp->gateForUser($request->user());

        return ! empty($gate->moduleSettings('sales')['retail_shop_wholesale_store_stock']);
    }

    protected function sortableColumns(): array
    {
        return [
            'product_code',
            'product_name',
            'unit_price',
            'last_cost_price',
            'discount_percentage',
            'discount_value',
            'product_weight',
            'reorder_point',
            'created_at',
        ];
    }

    public function index(Request $request)
    {
        $query = Product::query();
        $user = $request->user();
        if ($user) {
            $this->catalogScope->scopeForUser($query, $user, $request);
        }

        // POS / mobile sell channels never see soft-deleted products.
        $status = (string) $request->input('status', 'active');
        if (in_array($this->salesLoginChannel($request), ['mobile', 'pos'], true)) {
            $status = 'active';
        }
        if ($status === 'inactive') {
            $query->onlyTrashed();
        } elseif ($status === 'all') {
            $query->withTrashed();
        } else {
            // Active catalogue — never expose soft-deleted rows (POS/mobile/backend lists).
            $query->whereNull('products.deleted_at');
        }

        if ($this->spaShopCatalog($request)) {
            // Shop goods for this salon (nails, hair, and similar). Treatments and tips
            // are services, not products on this list.
            $query->whereRaw('LOWER(products.product_code) <> ?', ['spa-tip'])
                ->whereRaw('LOWER(products.product_code) NOT LIKE ?', ['svc-%']);
        }

        foreach ((array) $request->input('filter', []) as $col => $val) {
            if ($val === null || $val === '') {
                continue;
            }
            if ($col === 'catalog_scope') {
                if ($val === 'organization') {
                    $query->whereNull('branch_id');
                } elseif ($val === 'branch') {
                    $query->whereNotNull('branch_id');
                }

                continue;
            }
            if ($col === 'category_id') {
                $query->where('subcategory_id', (int) $val);

                continue;
            }
            if (in_array($col, $this->filterableColumns(), true)) {
                $query->where($col, $val);
            }
        }

        if ($request->filled('parent_category_id')) {
            $data = $request->validate(['parent_category_id' => 'integer|min:1']);
            $query->whereHas('subCategory', fn ($subcategory) => $subcategory
                ->where('category_id', $data['parent_category_id']));
        }

        if ($request->has('is_service')) {
            $request->validate(['is_service' => 'required|boolean']);
            $query->where('products.is_service', $request->boolean('is_service'));
        }

        if ($pricing = (string) $request->input('pricing', '')) {
            if ($pricing === 'retail') {
                $query->where(function ($inner) {
                    $inner->where('sell_on_retail', true)
                        ->orWhere('sell_by_amount', true);
                });
            } elseif ($pricing === 'wholesale') {
                $query->where(function ($inner) {
                    $inner->where(function ($retail) {
                        $retail->where('sell_on_retail', false)->orWhereNull('sell_on_retail');
                    })->where(function ($amount) {
                        $amount->where('sell_by_amount', false)->orWhereNull('sell_by_amount');
                    });
                });
            } elseif ($pricing === 'bar') {
                $query->where('sell_on_bar', true);
            } elseif ($pricing === 'hotel') {
                $query->where('sell_on_hotel', true);
            }
        }

        $branchIdForFilter = $this->branchStock->resolveBranchIdOptional($user, $request);
        $repScopedStock = $user
            && $this->repStock->assignedProductsOnlyEnabledFor($user);
        if ($user) {
            $this->repStock->applyAssignedProductsOnlyFilter($query, $user, $branchIdForFilter);
        }

        if ($stockStatus = (string) $request->input('stock_status', '')) {
            $stockLocation = strtolower(trim((string) $request->input('stock_location', '')));
            $location = in_array($stockLocation, ['shop', 'store'], true) ? $stockLocation : null;
            if ($location === null && $user) {
                $location = StockLocationResolver::singleLocation(
                    $this->erp->gateForUser($user)->moduleSettings('sales'),
                );
            }
            if ($repScopedStock && $user) {
                $this->repStock->applyCatalogStockStatusFilter(
                    $query,
                    $user,
                    $branchIdForFilter,
                    $location,
                    $stockStatus,
                );
            } else {
                $this->branchStock->applyStockStatusFilter($query, $stockStatus, $branchIdForFilter, $location);
            }
        } elseif ($this->shouldFilterMobileInStock($request) && $user) {
            $gate = $this->erp->gateForUser($user);
            if ($repScopedStock && $user) {
                $this->repStock->applyConsumerStockFilter(
                    $query,
                    $user,
                    $branchIdForFilter,
                    'mobile',
                    $gate->moduleSettings('inventory'),
                    $gate->moduleSettings('sales'),
                );
            } else {
                $this->branchStock->applyConsumerAvailableStockFilter(
                    $query,
                    $branchIdForFilter,
                    'mobile',
                    $gate->moduleSettings('inventory'),
                    $gate->moduleSettings('sales'),
                );
            }
        }

        $searchTerm = trim((string) $request->input('q', ''));
        $exactCodeMatch = false;
        if ($searchTerm !== '') {
            // Barcode / exact SKU: indexed equality only — skip broad LIKE scans.
            $exactCodeMatch = SqlLikeSearch::restrictToExactProductCodeIfPresent(
                $query,
                $searchTerm,
                'products.product_code',
            );
            if (! $exactCodeMatch) {
                SqlLikeSearch::applyProductSearch(
                    $query,
                    $searchTerm,
                    'products.product_code',
                    'products.product_name',
                );
            }
        }

        $productCodesRaw = trim((string) $request->input('product_codes', ''));
        if ($productCodesRaw !== '') {
            $codes = array_values(array_filter(array_map(
                static fn ($code) => trim((string) $code),
                explode(',', $productCodesRaw),
            )));
            $codes = array_slice($codes, 0, 500);
            if ($codes !== []) {
                $query->whereIn('products.product_code', $codes);
            }
        }

        $perPage = min((int) $request->input('per_page', 25), 200);
        $hasExplicitSort = trim((string) $request->input('sort', '')) !== '';
        if ($searchTerm !== '' && ! $hasExplicitSort) {
            if ($exactCodeMatch) {
                $query->orderBy('products.product_code');
            } else {
                SqlLikeSearch::orderProductSearch(
                    $query,
                    $searchTerm,
                    'products.product_code',
                    'products.product_name',
                );
            }
            if (! $exactCodeMatch) {
                $query->orderByRaw(
                    '(COALESCE(products.stock_in_shop, 0) + COALESCE(products.stock_in_store, 0)) DESC',
                )
                    ->orderBy('products.product_name')
                    ->orderBy('products.product_code');
            }
        } else {
            $this->applyListOrdering($request, $query, 'products.product_name', 'asc');
        }

        $leanSalesList = in_array($this->salesLoginChannel($request), ['mobile', 'pos'], true);
        $fields = strtolower(trim((string) $request->input('fields', '')));
        $leanOptIn = $fields === 'lean' || $request->boolean('lightweight');
        // Default list payloads to lean columns (100-row pages were serializing products.*).
        // Pass fields=full when the client needs every column + branch relation.
        $useLeanSelect = $leanSalesList || $leanOptIn || $fields !== 'full';
        $select = $useLeanSelect
            ? [
                'products.product_code',
                'products.product_name',
                'products.style_code',
                'products.size_label',
                'products.unit_id',
                'products.vat_id',
                'products.unit_price',
                'products.intermediary_wholesale_price',
                'products.last_cost_price',
                'products.last_selling_price',
                'products.sell_on_retail',
                'products.sell_by_amount',
                'products.is_service',
                'products.uses_expenses',
                'products.sell_by_amount_quantity',
                'products.sell_by_amount_price',
                'products.sell_by_amount_measurement',
                'products.sell_by_amount_width',
                'products.sell_by_amount_height',
                'products.sell_by_amount_dimension_unit',
                'products.manage_stock',
                'products.track_imei',
                'products.track_batch_expiry',
                'products.sell_on_bar',
                'products.sell_on_hotel',
                'products.discount_type',
                'products.discount_value',
                'products.discount_percentage',
                'products.branch_id',
                'products.organization_id',
                'products.subcategory_id',
                'products.supplier_id',
                'products.reorder_point',
                'products.low_stock_alert_enabled',
                'products.product_weight',
                'products.extra_attributes',
                'products.shelf_location',
                'products.stock_in_shop',
                'products.stock_in_store',
                'products.created_by',
                'products.updated_by',
                'products.updated_at',
                'products.created_at',
                'products.deleted_at',
            ]
            : ['products.*'];
        if (
            $useLeanSelect
            && ($leanSalesList || $leanOptIn)
            && $request->boolean('include_sales_helpers', true)
        ) {
            $select[] = 'products.id as _retail_package_product_id';
        }
        if ($useLeanSelect && $this->productImagesEnabledForRequest($request)) {
            $select[] = 'products.image_path';
        }

        $paginatorQuery = $query
            ->select($select)
            ->with('subCategory:id,subcategory_name,category_id');
        // Skip branch relation on lean lists — callers rarely need it and it inflates payloads.
        if (! $useLeanSelect) {
            $paginatorQuery->with('branch:id,branch_code,branch_name');
        }
        $loginChannel = $this->salesLoginChannel($request);
        $mobileList = in_array($loginChannel, ['mobile', 'centrix_as_mobile'], true);
        $paginator = $mobileList
            ? $paginatorQuery->simplePaginate($perPage)
            : $paginatorQuery->paginate($perPage);

        $branchId = $this->branchStock->resolveBranchIdOptional($user, $request);
        $repScopedStock = $user
            && $this->repStock->assignedProductsOnlyEnabledFor($user);
        $branchIds = $paginator->getCollection()
            ->pluck('branch_id')
            ->merge($branchId === null ? [] : [$branchId])
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();
        $branchNames = $branchIds->isEmpty()
            ? collect()
            : Branch::query()->whereIn('id', $branchIds)->pluck('branch_name', 'id');
        $presented = $paginator->getCollection()->map(function (Product $product) use (
            $branchId,
            $branchNames,
            $request,
        ): array {
            $item = $this->presentProduct(
                $product,
                $request,
                skipBranchOverlay: $branchId !== null,
            );
            $displayBranchId = $product->branch_id ?? $branchId;
            if ($displayBranchId !== null) {
                $item['branch_name'] = $branchNames->get((int) $displayBranchId)
                    ?? $item['branch_name']
                    ?? null;
            }

            return $item;
        });

        if ($branchId !== null) {
            // List browse is read-only — never expire reservations on every page scroll.
            $presented = $this->branchStock->overlayCollection(
                $presented,
                $branchId,
                releaseExpired: false,
            );
            $presented = $this->applyRepStockCatalogCollection($presented, $request, $branchId);
            if ($this->shouldUseSalesConsumerStock($request)) {
                $saleLocation = $this->salesConsumerStockLocation($request);
                $splitShopStore = $this->salesConsumerStockSplitEnabled($request);
                $presented = $presented->map(
                    fn (array $item) => $this->branchStock->applySalesConsumerStock(
                        $item,
                        $saleLocation,
                        $splitShopStore,
                    ),
                );
            }

        }

        // Embed UOM / VAT / retail pack helpers on sales-channel lean lists so mobile
        // does not need separate /uoms /vats /retail-package-settings fan-out.
        // Backoffice catalogue uses lean columns by default but skips this embed.
        if (
            ($leanSalesList || $leanOptIn)
            && $request->boolean('include_sales_helpers', true)
        ) {
            $presented = $this->embedSalesHelpers($presented);
        }

        $paginator->setCollection($presented);

        if ($mobileList) {
            $currentPage = $paginator->currentPage();
            $hasMore = $paginator->hasMorePages();

            return response()->json([
                'data' => $paginator->items(),
                'meta' => [
                    'current_page' => $currentPage,
                    'last_page' => $hasMore ? $currentPage + 1 : $currentPage,
                    'per_page' => $perPage,
                    'total' => (($currentPage - 1) * $perPage)
                        + count($paginator->items())
                        + ($hasMore ? 1 : 0),
                ],
            ]);
        }

        return response()->json($paginator);
    }

    /**
     * Overlay per-rep balances or admin allocation totals without changing the branch ledger.
     *
     * @param  Collection<int, array<string, mixed>>  $items
     * @return Collection<int, array<string, mixed>>
     */
    protected function applyRepStockCatalogCollection(
        Collection $items,
        Request $request,
        ?int $branchId,
    ): Collection {
        $user = $request->user();
        if (! $user || ! $this->repStock->enabledFor($user)) {
            return $items;
        }

        $balances = $this->repStock->catalogBalances(
            $user,
            $branchId,
            $items->pluck('product_code')->map(fn ($code) => (string) $code)->all(),
        );

        return $items->map(fn (array $item) => $this->repStock->applyCatalogBalance(
            $item,
            $balances[(string) ($item['product_code'] ?? '')] ?? [],
            $user,
            $branchId,
        ));
    }

    /** @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    protected function applyRepStockCatalogItem(
        array $item,
        Request $request,
        ?int $branchId,
    ): array {
        $user = $request->user();
        if (! $user || ! $this->repStock->enabledFor($user) || ! filled($item['product_code'] ?? null)) {
            return $item;
        }

        $balances = $this->repStock->catalogBalances($user, $branchId, [(string) $item['product_code']]);

        return $this->repStock->applyCatalogBalance(
            $item,
            $balances[(string) $item['product_code']] ?? [],
            $user,
            $branchId,
        );
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    protected function embedSalesHelpers(Collection $rows): Collection
    {
        if ($rows->isEmpty()) {
            return $rows;
        }

        $unitIds = $rows->pluck('unit_id')->filter()->unique()->values()->all();
        $vatIds = $rows->pluck('vat_id')->filter()->unique()->values()->all();
        $organizationIds = $rows->pluck('organization_id')->filter()->unique()->values()->all();
        $packageSelectionEnabled = Organization::query()
            ->whereIn('id', $organizationIds)
            ->get(['id', 'module_settings'])
            ->mapWithKeys(fn (Organization $organization): array => [
                (int) $organization->id => filter_var(
                    data_get($organization->module_settings, 'sales.enable_retail_package_selling', false),
                    FILTER_VALIDATE_BOOLEAN,
                ),
            ]);

        $uoms = $unitIds === []
            ? collect()
            : Uom::query()
                ->whereIn('id', $unitIds)
                ->get([
                    'id',
                    'conversion_factor',
                    'full_name',
                    'measure_name',
                    'small_packaging_label',
                    'middle_packaging_label',
                    'middle_factor',
                    'uses_small_packaging',
                    'uom_type',
                ])
                ->keyBy('id');

        $vats = $vatIds === []
            ? collect()
            : Vat::query()
                ->whereIn('id', $vatIds)
                ->get(['id', 'vat_percentage', 'vat_code'])
                ->keyBy('id');

        $retail = app(RetailPackageSettingRepository::class)->forProductRows($rows);

        return $rows->map(function (array $item) use ($uoms, $vats, $retail, $packageSelectionEnabled) {
            $unitId = (int) ($item['unit_id'] ?? 0);
            $vatId = (int) ($item['vat_id'] ?? 0);
            $organizationId = (int) ($item['organization_id'] ?? 0);
            $productId = (int) ($item['_retail_package_product_id'] ?? $item['id'] ?? 0);
            $retailKey = $organizationId.':'.$productId;
            $packageSelectionForOrganization =
                (bool) $packageSelectionEnabled->get($organizationId, false)
                && (bool) ($item['sell_on_retail'] ?? false)
                && ! (bool) ($item['sell_by_amount'] ?? false)
                && ! (bool) ($item['track_imei'] ?? false);

            $uom = $unitId > 0 ? $uoms->get($unitId) : null;
            if ($uom) {
                $item['uom'] = $uom->toArray();
                $item['conversion_factor'] = (float) ($uom->conversion_factor ?? 1);
            }

            $vat = $vatId > 0 ? $vats->get($vatId) : null;
            if ($vat) {
                $item['vat_percentage'] = (float) ($vat->vat_percentage ?? 0);
            }

            $rps = $organizationId > 0 && $productId > 0 ? $retail->get($retailKey) : null;
            if ($rps) {
                $item['retail_package'] = [
                    'product_code' => $rps->product_code,
                    'max_qty_measure' => $rps->max_qty_measure,
                    'markup_price' => $rps->markup_price,
                    'min_uom_measure' => $rps->min_uom_measure,
                    'wholesale_qty_measure' => $rps->wholesale_qty_measure,
                    'wholesale_markup_price' => $rps->wholesale_markup_price,
                    'max_uom_measure' => $rps->max_uom_measure,
                    'pricing_tiers' => $rps->pricing_tiers,
                    'sell_retail_packages_only' => (bool) $rps->sell_retail_packages_only,
                    'enable_retail_package_quantity_selection' => $packageSelectionForOrganization,
                    'quantity_options' => $packageSelectionForOrganization && $uom
                        ? app(RetailPackageQuantityService::class)->optionsForUnit($uom)
                        : [],
                ];
                $item['max_qty_measure'] = $rps->max_qty_measure;
                $item['markup_price'] = $rps->markup_price;
                $item['min_uom_measure'] = $rps->min_uom_measure;
                $item['wholesale_qty_measure'] = $rps->wholesale_qty_measure;
                $item['wholesale_markup_price'] = $rps->wholesale_markup_price;
                $item['max_uom_measure'] = $rps->max_uom_measure;
            }

            unset($item['_retail_package_product_id']);

            return $item;
        });
    }

    /** GET /products/catalog-summary */
    public function catalogSummary(Request $request)
    {
        $query = Product::query()->whereNull('products.deleted_at');
        $user = $request->user();
        $repScopedStock = $user
            && $this->repStock->assignedProductsOnlyEnabledFor($user);
        if ($user) {
            $this->catalogScope->scopeForUser($query, $user, $request);
        }

        $branchId = $this->branchStock->resolveBranchIdOptional($user, $request);
        if ($user) {
            $this->repStock->applyAssignedProductsOnlyFilter($query, $user, $branchId);
        }
        $stockLocation = strtolower(trim((string) $request->input('stock_location', '')));
        $location = in_array($stockLocation, ['shop', 'store'], true) ? $stockLocation : null;
        if ($location === null && $user) {
            $location = StockLocationResolver::singleLocation(
                $this->erp->gateForUser($user)->moduleSettings('sales'),
            );
        }

        $total = (clone $query)->count();
        $catalogueProductKey = "LOWER(COALESCE(NULLIF(TRIM(products.style_code), ''), products.product_code))";
        $catalogueProducts = (clone $query)
            ->selectRaw("COUNT(DISTINCT {$catalogueProductKey}) as aggregate_count")
            ->first()
            ?->aggregate_count;

        $catalogueProductsByCategory = (clone $query)
            ->join('sub_categories', 'products.subcategory_id', '=', 'sub_categories.id')
            ->whereNotNull('sub_categories.category_id')
            ->selectRaw("sub_categories.category_id as category_id, COUNT(DISTINCT {$catalogueProductKey}) as aggregate_count")
            ->groupBy('sub_categories.category_id')
            ->get()
            ->mapWithKeys(fn ($row) => [(string) $row->category_id => (int) $row->aggregate_count])
            ->all();

        $outQuery = clone $query;
        if ($repScopedStock && $user) {
            $this->repStock->applyCatalogStockStatusFilter($outQuery, $user, $branchId, $location, 'out_of_stock');
        } else {
            $this->branchStock->applyStockStatusFilter($outQuery, 'out_of_stock', $branchId, $location);
        }
        $outOfStock = $outQuery->count();

        $lowQuery = clone $query;
        if ($repScopedStock && $user) {
            $this->repStock->applyCatalogStockStatusFilter($lowQuery, $user, $branchId, $location, 'low_stock');
        } else {
            $this->branchStock->applyStockStatusFilter($lowQuery, 'low_stock', $branchId, $location);
        }
        $lowStock = $lowQuery->count();

        return response()->json([
            'total' => $total,
            'active' => $total,
            'catalogue_products' => (int) $catalogueProducts,
            'catalogue_products_by_category_id' => $catalogueProductsByCategory,
            'low_stock' => $lowStock,
            'out_of_stock' => $outOfStock,
            'branch_id' => $branchId,
        ]);
    }

    /**
     * Lightweight product counts for catalogue admin screens.
     * Avoids downloading the full product catalog just to tally rows.
     *
     * GET /products/group-counts
     */
    public function groupCounts(Request $request)
    {
        $query = Product::query()->whereNull('deleted_at');
        $user = $request->user();
        if ($user) {
            $this->catalogScope->scopeForUser($query, $user, $request);
        }
        $branchId = $this->branchStock->resolveBranchIdOptional($user, $request);
        if ($user) {
            $this->repStock->applyAssignedProductsOnlyFilter($query, $user, $branchId);
        }

        $bySubcategory = (clone $query)
            ->whereNotNull('subcategory_id')
            ->selectRaw('subcategory_id, COUNT(*) as aggregate_count')
            ->groupBy('subcategory_id')
            ->pluck('aggregate_count', 'subcategory_id')
            ->map(fn ($count) => (int) $count)
            ->all();

        $byUnit = (clone $query)
            ->whereNotNull('unit_id')
            ->selectRaw('unit_id, COUNT(*) as aggregate_count')
            ->groupBy('unit_id')
            ->pluck('aggregate_count', 'unit_id')
            ->map(fn ($count) => (int) $count)
            ->all();

        $byCategory = (clone $query)
            ->join('sub_categories', 'products.subcategory_id', '=', 'sub_categories.id')
            ->whereNotNull('sub_categories.category_id')
            ->selectRaw('sub_categories.category_id as category_id, COUNT(*) as aggregate_count')
            ->groupBy('sub_categories.category_id')
            ->pluck('aggregate_count', 'category_id')
            ->map(fn ($count) => (int) $count)
            ->all();

        $byVat = (clone $query)
            ->whereNotNull('vat_id')
            ->selectRaw('vat_id, COUNT(*) as aggregate_count')
            ->groupBy('vat_id')
            ->pluck('aggregate_count', 'vat_id')
            ->map(fn ($count) => (int) $count)
            ->all();

        return response()->json([
            'by_subcategory_id' => $bySubcategory,
            'by_category_id' => $byCategory,
            'by_unit_id' => $byUnit,
            'by_vat_id' => $byVat,
        ]);
    }

    /**
     * Suggest the next unique product SKU for the current organization.
     * Must be registered before products/{product} so "generate-code" is not treated as a product code.
     *
     * GET /products/generate-code
     */
    public function generateCode(Request $request)
    {
        $user = $request->user();
        $orgId = (int) ($this->access()->organizationId($user, $request) ?? $user?->organization_id ?? 0);
        if ($orgId <= 0) {
            throw ValidationException::withMessages([
                'organization_id' => ['Organization is required to generate a product code.'],
            ]);
        }

        $code = Product::generateNextProductCode($orgId);

        return response()->json([
            'code' => $code,
            'data' => ['code' => $code],
        ]);
    }

    public function store(Request $request)
    {
        $rules = array_fill_keys($this->fillableFields(), 'nullable');
        $rules['vat_id'] = 'required|integer|exists:vats,id';
        $rules['catalog_scope'] = 'nullable|in:organization,branch';
        $rules['branch_id'] = 'nullable|integer|exists:branches,id';
        $rules['unit_price'] = 'nullable|numeric|min:0';
        $rules['intermediary_wholesale_price'] = $this->intermediaryWholesalePriceRules($request);
        $rules['sell_by_amount'] = 'sometimes|boolean';
        $rules['sell_on_retail'] = 'sometimes|boolean';
        $rules['is_service'] = 'sometimes|boolean';
        $rules['unit_id'] = $request->boolean('is_service')
            ? 'nullable'
            : 'required|integer|exists:uoms,id';
        $rules['uses_expenses'] = 'sometimes|boolean';
        $rules['service_components'] = 'sometimes|array';
        $rules['service_components.*.product_code'] = 'required|string|max:200|distinct';
        $rules['service_components.*.quantity'] = 'required|numeric|gt:0';
        $rules['service_casual_rates'] = 'sometimes|array';
        $rules['service_casual_rates.*.level_id'] = 'required|integer|min:1';
        $rules['service_casual_rates.*.amount'] = 'required|numeric|min:0';
        $rules['extra_attributes'] = 'sometimes|array|max:12';
        $rules['manage_stock'] = 'sometimes|boolean';
        $rules['track_imei'] = 'sometimes|boolean';
        $rules['track_batch_expiry'] = 'sometimes|boolean';
        $rules['sell_by_amount_quantity'] = 'sometimes|nullable|numeric|min:0.0001';
        $rules['sell_by_amount_price'] = 'sometimes|nullable|numeric|min:0.01';
        $rules['sell_by_amount_measurement'] = 'sometimes|in:quantity,area';
        $rules['sell_by_amount_width'] = 'sometimes|nullable|numeric|gt:0';
        $rules['sell_by_amount_height'] = 'sometimes|nullable|numeric|gt:0';
        $rules['sell_by_amount_dimension_unit'] = 'sometimes|nullable|in:cm,m';
        $rules['opening_stock'] = 'nullable|array';
        $rules['opening_stock.branch_id'] = 'required_with:opening_stock|integer|exists:branches,id';
        $rules['opening_stock.shop_quantity'] = 'nullable|numeric|min:0';
        $rules['opening_stock.store_quantity'] = 'nullable|numeric|min:0';
        $rules['opening_stock.shop_units'] = 'nullable|array';
        $rules['opening_stock.shop_units.*.imei'] = 'required_with:opening_stock.shop_units|string|max:32';
        $rules['opening_stock.shop_units.*.imei_2'] = 'nullable|string|max:32';
        $rules['opening_stock.store_units'] = 'nullable|array';
        $rules['opening_stock.store_units.*.imei'] = 'required_with:opening_stock.store_units|string|max:32';
        $rules['opening_stock.store_units.*.imei_2'] = 'nullable|string|max:32';
        $rules['opening_stock.batch_no'] = 'prohibited';
        $rules['opening_stock.expiry_date'] = 'prohibited';
        $rules['shelf_location'] = 'nullable|string|max:50';
        $rules['size_label'] = 'nullable|string|max:40';
        $rules['style_code'] = 'nullable|string|max:80';
        if ($request->boolean('is_service') && $request->input('opening_stock') !== null) {
            throw ValidationException::withMessages([
                'opening_stock' => ['Services cannot have opening stock.'],
            ]);
        }
        $openingStockInput = $request->input('opening_stock');
        $hasOpeningQuantity = is_array($openingStockInput)
            && (
                (float) ($openingStockInput['shop_quantity'] ?? 0) > 0
                || (float) ($openingStockInput['store_quantity'] ?? 0) > 0
            );
        $inventorySettings = $request->user()
            ? $this->erp->gateForUser($request->user())->moduleSettings('inventory')
            : [];
        $tracksBatches = filter_var(
            $inventorySettings['enable_receive_batch_tracking'] ?? false,
            FILTER_VALIDATE_BOOLEAN,
        );
        if ($tracksBatches && $request->boolean('track_batch_expiry', true)) {
            $rules['opening_stock.batch_no'] = $hasOpeningQuantity
                ? 'required|string|max:100'
                : 'sometimes|nullable|string|max:100';
            $rules['opening_stock.expiry_date'] = $hasOpeningQuantity
                ? 'required|date_format:Y-m-d'
                : 'sometimes|nullable|date_format:Y-m-d';
        }
        $data = $request->validate($rules);
        if (! $this->intermediaryWholesalePriceEnabledForRequest($request)) {
            unset($data['intermediary_wholesale_price']);
        }
        $data = $this->filterProductWriteData($request, $data);
        $isService = (bool) ($data['is_service'] ?? false);
        if (! $isService && ($data['unit_id'] ?? null) === null) {
            throw ValidationException::withMessages([
                'unit_id' => ['Select a unit of measure for products.'],
            ]);
        }
        if (! $isService && (bool) ($data['uses_expenses'] ?? false)) {
            throw ValidationException::withMessages([
                'uses_expenses' => ['Only service products can be marked as using expenses.'],
            ]);
        }
        $data['uses_expenses'] = $isService && (bool) ($data['uses_expenses'] ?? false);
        if ($isService) {
            $data = $this->normalizeServiceSellingModes($data);
            $this->assertMinimumServicePrice($data);
            $data = $this->normalizeServiceProductData($data);
        } else {
            $this->assertCanManageProductCost($request, $data);
            $this->assertSellByAmountConfiguration($request, $data);
            $data = $this->normalizeSellByAmountSellingPrice($data);
        }
        $serviceComponents = $data['service_components'] ?? null;
        unset($data['service_components']);
        if ($isService) {
            if (! $this->erp->gateForUser($request->user())->serviceSalesEnabled()) {
                throw ValidationException::withMessages([
                    'is_service' => ['Services and labourer sales are not enabled for this organization.'],
                ]);
            }
        }
        $amountEnabled = (bool) ($data['sell_by_amount'] ?? false);
        $data['manage_stock'] = (bool) ($data['is_service'] ?? false)
            ? false
            : (! $amountEnabled || (bool) ($data['manage_stock'] ?? false));
        $data['track_imei'] = (bool) ($data['track_imei'] ?? false);
        if ($data['track_imei'] && ! $this->serializedInventoryEnabledForRequest($request)) {
            throw ValidationException::withMessages([
                'track_imei' => ['IMEI tracking is only available for Retail & Distribution organizations with serialized inventory enabled.'],
            ]);
        }
        if ($data['track_imei'] && (! $data['manage_stock'] || $amountEnabled)) {
            throw ValidationException::withMessages([
                'track_imei' => ['IMEI tracking requires stock management and whole-unit sales.'],
            ]);
        }

        if (empty($data['product_code'])) {
            $orgId = (int) ($request->user()?->organization_id ?? $data['organization_id'] ?? 0);
            $data['product_code'] = Product::generateNextProductCode($orgId);
        }

        if (empty($data['organization_id']) && $request->user()) {
            $data['organization_id'] = $request->user()->organization_id;
        }

        if ($request->user()) {
            $data['created_by'] = $request->user()->id;
            $data = $this->catalogScope->normalizeWriteData($request->user(), $data, request: $request);
            $organization = Organization::query()->find($request->user()->organization_id);
            if ($organization) {
                $data = $this->styles->applyOptionalSizeOnProductWrite($organization, $request->user(), $data);
            }
        }
        if (array_key_exists('extra_attributes', $data)
            && ! $this->productAttributes->clientSupportsProductAttributes($request)) {
            throw ValidationException::withMessages([
                'extra_attributes' => ['Custom product fields can only be managed in Centrix web and the Centrix AS app.'],
            ]);
        }
        if ($this->productAttributes->clientSupportsProductAttributes($request)
            && (array_key_exists('extra_attributes', $data) || ! empty($data['branch_id']))) {
            $data['extra_attributes'] = $this->productAttributes->mergeProductValues(
                (int) $data['organization_id'],
                (int) $data['branch_id'],
                $data['extra_attributes'] ?? [],
                null,
                $request,
            );
        }

        $this->assertProductCodeAvailableForCreate($data);

        $openingStock = $data['opening_stock'] ?? null;
        unset($data['opening_stock'], $data['stock_in_shop'], $data['stock_in_store']);

        if ($openingStock !== null) {
            $shopQty = (float) ($openingStock['shop_quantity'] ?? 0);
            $storeQty = (float) ($openingStock['store_quantity'] ?? 0);
            if ($data['track_imei']) {
                foreach ([
                    'shop' => [$shopQty, $openingStock['shop_units'] ?? []],
                    'store' => [$storeQty, $openingStock['store_units'] ?? []],
                ] as $location => [$quantity, $units]) {
                    if (abs($quantity - round($quantity)) > 0.0001
                        || count($units) !== (int) round($quantity)) {
                        throw ValidationException::withMessages([
                            "opening_stock.{$location}_units" => [
                                "Enter one IMEI record for each whole device in {$location} opening stock.",
                            ],
                        ]);
                    }
                }
            }
            if ($shopQty <= 0 && $storeQty <= 0) {
                $openingStock = null;
            }
            if (! $data['manage_stock']) {
                if ($openingStock !== null) {
                    throw ValidationException::withMessages([
                        'opening_stock' => ['Enable stock management to record opening stock.'],
                    ]);
                }
                $openingStock = null;
            }
        }

        $user = $request->user();

        try {
            $serviceCasualRates = $request->exists('service_casual_rates')
                ? $request->input('service_casual_rates', [])
                : null;
            unset($data['service_casual_rates']);
            $model = DB::transaction(function () use ($data, $openingStock, $user, $serviceComponents, $serviceCasualRates) {
                $model = Product::create($data);
                if ($serviceComponents !== null) {
                    $this->syncServiceComponents($model, $serviceComponents);
                }
                if ($serviceCasualRates !== null) {
                    app(\App\Services\Sales\ServiceCasualPayService::class)->syncRates($model, $serviceCasualRates);
                }

                if ($openingStock !== null) {
                    if (! $user) {
                        throw new InvalidArgumentException('Opening stock requires an authenticated user.');
                    }

                    $this->openingStock->applyOnProductCreate(
                        $user,
                        (string) $model->product_code,
                        (int) $model->id,
                        $openingStock,
                    );
                }

                if (! $model->sell_by_amount) {
                    $this->logPriceChange(
                        $model,
                        (float) $model->unit_price,
                        (float) ($model->last_cost_price ?? 0),
                        (float) ($model->discount_percentage ?? 0),
                        $user,
                    );
                }

                return $model;
            });
        } catch (UniqueConstraintViolationException $e) {
            $this->throwDuplicateProductCode($data);
        } catch (QueryException $e) {
            if ($this->isDuplicateProductCodeViolation($e)) {
                $this->throwDuplicateProductCode($data);
            }
            throw $e;
        }

        return response()->json($this->presentProduct(
            $model->load(['branch:id,branch_code,branch_name', 'serviceComponents.component']),
            $request,
        ), 201);
    }

    public function show(Request $request, string $id)
    {
        $product = $this->resolveProductForRequest($request, $id);
        $this->assertAssignedProductVisible($request, $product);

        return response()->json($this->presentProduct(
            $product->load(['branch:id,branch_code,branch_name', 'serviceComponents.component']),
            $request,
        ));
    }

    public function update(Request $request, string $id)
    {
        $model = $this->findScopedProduct($request, $id);
        $prevUnit = (float) $model->unit_price;
        $prevUnitPrice = $model->unit_price !== null ? (float) $model->unit_price : null;
        $prevCost = (float) ($model->last_cost_price ?? 0);
        $prevDisc = (float) ($model->discount_percentage ?? 0);

        $rules = array_fill_keys($this->fillableFields(), 'nullable');
        // Partial updates (e.g. catalogue inline price) omit vat_id — keep existing value.
        $rules['vat_id'] = 'sometimes|required|integer|exists:vats,id';
        $rules['catalog_scope'] = 'nullable|in:organization,branch';
        $rules['branch_id'] = 'nullable|integer|exists:branches,id';
        $rules['unit_price'] = 'sometimes|nullable|numeric|min:0';
        $rules['intermediary_wholesale_price'] = $this->intermediaryWholesalePriceRules($request);
        $rules['sell_by_amount'] = 'sometimes|boolean';
        $rules['sell_on_retail'] = 'sometimes|boolean';
        $rules['is_service'] = 'sometimes|boolean';
        $rules['unit_id'] = 'sometimes|nullable|integer|exists:uoms,id';
        $rules['uses_expenses'] = 'sometimes|boolean';
        $rules['service_components'] = 'sometimes|array';
        $rules['service_components.*.product_code'] = 'required|string|max:200|distinct';
        $rules['service_components.*.quantity'] = 'required|numeric|gt:0';
        $rules['service_casual_rates'] = 'sometimes|array';
        $rules['service_casual_rates.*.level_id'] = 'required|integer|min:1';
        $rules['service_casual_rates.*.amount'] = 'required|numeric|min:0';
        $rules['extra_attributes'] = 'sometimes|array|max:12';
        $rules['manage_stock'] = 'sometimes|boolean';
        $rules['track_imei'] = 'sometimes|boolean';
        $rules['track_batch_expiry'] = 'sometimes|boolean';
        $rules['sell_by_amount_quantity'] = 'sometimes|nullable|numeric|min:0.0001';
        $rules['sell_by_amount_price'] = 'sometimes|nullable|numeric|min:0.01';
        $rules['sell_by_amount_measurement'] = 'sometimes|in:quantity,area';
        $rules['sell_by_amount_width'] = 'sometimes|nullable|numeric|gt:0';
        $rules['sell_by_amount_height'] = 'sometimes|nullable|numeric|gt:0';
        $rules['sell_by_amount_dimension_unit'] = 'sometimes|nullable|in:cm,m';
        $rules['shelf_location'] = 'nullable|string|max:50';
        $rules['size_label'] = 'sometimes|nullable|string|max:40';
        $rules['style_code'] = 'sometimes|nullable|string|max:80';
        $data = $request->validate($rules);
        unset($data['organization_id']);
        if (! $this->intermediaryWholesalePriceEnabledForRequest($request)) {
            unset($data['intermediary_wholesale_price']);
        }
        $data = $this->filterProductWriteData($request, $data);
        $willBeService = array_key_exists('is_service', $data)
            ? (bool) $data['is_service']
            : (bool) $model->is_service;
        if (! $willBeService && ($data['unit_id'] ?? $model->unit_id) === null) {
            throw ValidationException::withMessages([
                'unit_id' => ['Select a unit of measure for products.'],
            ]);
        }
        if (! $willBeService && (bool) ($data['uses_expenses'] ?? false)) {
            throw ValidationException::withMessages([
                'uses_expenses' => ['Only service products can be marked as using expenses.'],
            ]);
        }
        $data['uses_expenses'] = $willBeService
            && (bool) ($data['uses_expenses'] ?? $model->uses_expenses);
        if (! $willBeService && array_key_exists('track_imei', $data)) {
            $requestedTracking = (bool) $data['track_imei'];
            if ($requestedTracking && ! $this->serializedInventoryEnabledForRequest($request)) {
                throw ValidationException::withMessages([
                    'track_imei' => ['IMEI tracking is only available for Retail & Distribution organizations with serialized inventory enabled.'],
                ]);
            }
            if ($requestedTracking !== (bool) $model->track_imei) {
                if ($model->track_imei || $requestedTracking) {
                    throw ValidationException::withMessages([
                        'track_imei' => [
                            'Use serialized stock reconciliation to enable IMEI tracking for an existing product. Tracking cannot be disabled after activation.',
                        ],
                    ]);
                }
            }
        }
        if ($willBeService) {
            $data = $this->normalizeServiceSellingModes($data);
            $this->assertMinimumServicePrice($data, $model);
            $data = $this->normalizeServiceProductData($data);
        } else {
            $this->assertCanManageProductCost($request, $data);
            $this->assertSellByAmountConfiguration($request, $data, $model);
            $data = $this->normalizeSellByAmountSellingPrice($data, $model);
        }
        $serviceComponents = $data['service_components'] ?? null;
        unset($data['service_components']);
        if ($willBeService && ! $this->erp->gateForUser($request->user())->serviceSalesEnabled()) {
            throw ValidationException::withMessages([
                'is_service' => ['Services and labourer sales are not enabled for this organization.'],
            ]);
        }
        if ($willBeService && array_key_exists('opening_stock', $request->all())) {
            throw ValidationException::withMessages([
                'opening_stock' => ['Services cannot have opening stock.'],
            ]);
        }
        if (! $willBeService && $model->serviceComponents()->exists() && $serviceComponents === null) {
            throw ValidationException::withMessages([
                'service_components' => ['Remove the configured service materials before changing this to a product.'],
            ]);
        }
        if ($willBeService) {
            if ((bool) $model->track_imei || (bool) ($data['track_imei'] ?? false)) {
                throw ValidationException::withMessages([
                    'track_imei' => ['Services cannot use serialized stock tracking.'],
                ]);
            }
        }
        $amountEnabled = array_key_exists('sell_by_amount', $data)
            ? (bool) $data['sell_by_amount']
            : (bool) $model->sell_by_amount;
        if ($willBeService) {
            $data['manage_stock'] = false;
        } elseif (! $amountEnabled) {
            $data['manage_stock'] = true;
        } elseif (! array_key_exists('manage_stock', $data)) {
            $data['manage_stock'] = (bool) $model->manage_stock;
        }
        if ($model->track_imei && ($amountEnabled || ! (bool) ($data['manage_stock'] ?? $model->manage_stock))) {
            throw ValidationException::withMessages([
                'track_imei' => ['IMEI-tracked products must continue to manage whole-unit stock.'],
            ]);
        }

        if ($request->user()) {
            $data['updated_by'] = $request->user()->id;
            $data = $this->catalogScope->normalizeWriteData($request->user(), $data, $model, $request);
            $organization = Organization::query()->find($request->user()->organization_id);
            if ($organization) {
                $data = $this->styles->applyOptionalSizeOnProductWrite($organization, $request->user(), $data, $model);
            }
        }
        if (array_key_exists('extra_attributes', $data)
            && ! $this->productAttributes->clientSupportsProductAttributes($request)) {
            throw ValidationException::withMessages([
                'extra_attributes' => ['Custom product fields can only be managed in Centrix web and the Centrix AS app.'],
            ]);
        }
        if (array_key_exists('extra_attributes', $data)) {
            $data['extra_attributes'] = $this->productAttributes->mergeProductValues(
                (int) $model->organization_id,
                (int) ($data['branch_id'] ?? $model->branch_id),
                $data['extra_attributes'],
                is_array($model->extra_attributes) ? $model->extra_attributes : [],
                $request,
            );
        }

        unset($data['stock_in_shop'], $data['stock_in_store']);

        $wasManagingStock = (bool) $model->manage_stock;
        $serviceCasualRates = $request->exists('service_casual_rates')
            ? $request->input('service_casual_rates', [])
            : null;
        unset($data['service_casual_rates']);
        DB::transaction(function () use ($model, $data, $wasManagingStock, $serviceComponents, $serviceCasualRates): void {
            $this->withPhysicalProductKey($model, fn () => $model->update($data));
            if ($serviceComponents !== null) {
                $this->syncServiceComponents($model, $serviceComponents);
            }
            if ($serviceCasualRates !== null || ! (bool) $model->is_service) {
                app(\App\Services\Sales\ServiceCasualPayService::class)->syncRates(
                    $model->refresh(),
                    $serviceCasualRates ?? [],
                );
            }
            if ($wasManagingStock && ! (bool) ($data['manage_stock'] ?? $model->manage_stock)) {
                StockReservation::query()
                    ->where('organization_id', $model->organization_id)
                    ->where('product_code', $model->product_code)
                    ->whereNull('released_at')
                    ->update(['released_at' => now()]);
            }
        });
        $amountPricingChanged = $model->sell_by_amount
            && $model->wasChanged(['sell_by_amount', 'sell_by_amount_quantity', 'sell_by_amount_price']);
        $model = $this->refreshProductById($model);

        if (! $model->sell_by_amount) {
            $this->logPriceChangeIfChanged(
                $model,
                $prevUnit,
                $prevCost,
                $prevDisc,
                $request->user()
            );
        }

        $currentUnitPrice = $model->unit_price !== null ? (float) $model->unit_price : null;
        if ($currentUnitPrice !== $prevUnitPrice || $amountPricingChanged) {
            $orgId = (int) ($model->organization_id ?? $request->user()?->organization_id ?? 0);
            app(CatalogPricingBroadcastService::class)->notifyProductPriceChanged(
                $orgId,
                (string) $model->product_code,
                $model->product_name,
                $request->user()?->id,
                $prevUnitPrice,
                $currentUnitPrice,
            );
        }

        return response()->json($this->presentProduct(
            $model->load(['branch:id,branch_code,branch_name', 'serviceComponents.component']),
            $request,
        ));
    }

    protected function serializedInventoryEnabledForRequest(Request $request): bool
    {
        $user = $request->user();
        if (! $user) {
            return false;
        }

        return $this->erp->gateForUser($user)->serializedInventoryEnabled();
    }

    /**
     * @return array<int, string>
     */
    protected function intermediaryWholesalePriceRules(Request $request): array
    {
        if ($this->intermediaryWholesalePriceEnabledForRequest($request)) {
            return ['sometimes', 'nullable', 'numeric', 'min:0'];
        }

        return ['prohibited'];
    }

    protected function intermediaryWholesalePriceEnabledForRequest(Request $request): bool
    {
        $user = $request->user();

        return $user !== null && $this->repStock->enabledFor($user);
    }

    public function destroy(Request $request, string $id)
    {
        // Soft-delete active products; permanent delete only when already trashed
        // (Deleted products page). Sell channels never list trashed rows.
        $model = $this->findScopedProduct($request, $id, withTrashed: true);

        try {
            if ($model->trashed()) {
                $this->purgeProductDependents($model);
                $this->forceDeleteProductRow($model);
            } else {
                $this->withPhysicalProductKey($model, function () use ($model, $request): void {
                    if ($request->user()) {
                        $model->forceFill(['deleted_by' => $request->user()->id])->save();
                    }
                    $model->delete();
                });
            }
        } catch (QueryException $e) {
            $message = ReferentialIntegrityMessage::forDelete($e);
            if ($message !== null) {
                throw ValidationException::withMessages([
                    'record' => [$message],
                ]);
            }

            throw $e;
        }

        return response()->json(null, 204);
    }

    /** Restore a soft-deleted product back to the active catalogue. */
    public function restore(Request $request, string $id)
    {
        $model = $this->findScopedProduct($request, $id, withTrashed: true);

        if ($model->trashed()) {
            $this->withPhysicalProductKey($model, function () use ($model): void {
                $model->restore();
                $model->forceFill(['deleted_by' => null])->save();
            });
        }
        $model = $this->refreshProductById($model);

        return response()->json(
            $this->presentProduct($model->load('branch:id,branch_code,branch_name'), $request),
        );
    }

    protected function findScopedProduct(Request $request, string $id, bool $withTrashed = false): Product
    {
        $query = ($withTrashed ? Product::withTrashed() : Product::query())
            ->where($this->routeKeyColumn(), $id);

        if (! $withTrashed) {
            $query->whereNull('deleted_at');
        }

        $user = $request->user();
        if ($user) {
            $this->catalogScope->scopeForUser($query, $user, $request);
        }

        return $query->firstOrFail();
    }

    /**
     * SoftDeletes uses product_code as the Eloquent key, but the DB primary key is id.
     * Delete by id so we never touch another org's row that shares the same code.
     */
    protected function forceDeleteProductRow(Product $model): void
    {
        $rowId = $model->getAttribute('id');
        if ($rowId) {
            Product::withTrashed()->where('id', $rowId)->forceDelete();

            return;
        }

        Product::withTrashed()
            ->where('organization_id', $model->organization_id)
            ->where($this->routeKeyColumn(), $model->product_code)
            ->forceDelete();
    }

    protected function withPhysicalProductKey(Product $model, callable $callback): mixed
    {
        $keyName = $model->getKeyName();
        $model->setKeyName('id');

        try {
            return $callback();
        } finally {
            $model->setKeyName($keyName);
        }
    }

    protected function refreshProductById(Product $model): Product
    {
        return Product::query()
            ->where('id', $model->getAttribute('id'))
            ->where('organization_id', $model->organization_id)
            ->firstOrFail();
    }

    protected function purgeProductDependents(Product $model): void
    {
        RetailPackageSetting::query()
            ->where('organization_id', $model->organization_id)
            ->where('product_code', $model->product_code)
            ->delete();
    }

    protected function resolveProductForRequest(Request $request, string $id): Product
    {
        $user = $request->user();
        if ($user) {
            $orgId = (int) ($this->access()->organizationId($user, $request) ?? $user->organization_id ?? 0);
            $branchId = $this->branchStock->resolveBranchIdOptional($user, $request);
            if ($orgId > 0 && $branchId !== null) {
                return $this->catalogScope->findAccessibleProduct($id, $orgId, $branchId);
            }
        }

        return $this->findScopedProduct($request, $id);
    }

    protected function assertAssignedProductVisible(Request $request, Product $product): void
    {
        $user = $request->user();
        if (! $user || ! $this->repStock->assignedProductsOnlyEnabledFor($user)) {
            return;
        }

        $branchId = $this->branchStock->resolveBranchIdOptional($user, $request);
        abort_unless(
            $this->repStock->hasActiveProductAllocation($user, (string) $product->product_code, $branchId),
            404,
        );
    }

    protected function logPriceChangeIfChanged(
        Product $product,
        float $prevUnit,
        float $prevCost,
        float $prevDisc,
        $user
    ): void {
        $unit = (float) $product->unit_price;
        $cost = (float) ($product->last_cost_price ?? 0);
        $disc = (float) ($product->discount_percentage ?? 0);

        if ($unit === $prevUnit && $cost === $prevCost && $disc === $prevDisc) {
            return;
        }

        $this->logPriceChange($product, $unit, $cost, $disc, $user);
    }

    protected function logPriceChange(
        Product $product,
        float $unitPrice,
        float $costPrice,
        float $discountPct,
        $user
    ): void {
        PriceHistory::create([
            'product_code' => $product->product_code,
            'unit_price' => $unitPrice,
            'cost_price' => $costPrice,
            'discount_pct' => $discountPct,
            'changed_by' => $user->id,
            'organization_id' => $product->organization_id ?? $user->organization_id,
            'branch_id' => $product->branch_id,
            'changed_at' => now(),
        ]);
    }

    /** GET /products/{product}/image/file — authenticated product image bytes */
    public function imageFile(Request $request, string $product)
    {
        $this->assertProductImagesEnabled($request);
        $model = $this->findScopedProduct($request, $product);
        $this->assertAssignedProductVisible($request, $model);

        // Honor Platform → Cloudflare R2 media vs local public disk for reads.
        PublicMediaR2SettingsResolver::applyToRuntime();

        $headers = [];
        if ($request->boolean('download')) {
            $safe = preg_replace('/[^A-Za-z0-9._-]+/', '_', (string) $model->product_code) ?: 'product';
            $ext = strtolower((string) pathinfo((string) ($model->image_path ?? ''), PATHINFO_EXTENSION));
            if ($ext === '' || strlen($ext) > 5) {
                $ext = 'jpg';
            }
            $headers['Content-Disposition'] = 'attachment; filename="'.$safe.'.'.$ext.'"';
        }
        // Versioned URLs (?v= fingerprint of image_path) are safe for long-lived PC/browser cache.
        if ($request->filled('v')) {
            $headers['Cache-Control'] = 'private, max-age=31536000, immutable';
        }

        $resolved = $this->resolveProductImageStoragePath($model);
        if ($resolved !== null) {
            return StoredPublicFile::response($resolved, 'image/jpeg', $headers);
        }

        // Remote catalogue URL still importing — let the browser load it directly.
        $path = is_string($model->image_path) ? trim($model->image_path) : '';
        if ($path !== '' && filter_var($path, FILTER_VALIDATE_URL)) {
            return redirect()->away($path);
        }

        abort(Response::HTTP_NOT_FOUND);
    }

    /**
     * Resolve a readable public-disk path for the product photo.
     * Handles local files, /storage/… URLs after host moves, and remote catalogue URLs
     * (downloads once onto the public disk so tills can cache /image/file).
     */
    protected function resolveProductImageStoragePath(Product $model): ?string
    {
        $path = is_string($model->image_path) ? trim($model->image_path) : '';
        if ($path === '') {
            return null;
        }

        if (StoredPublicFile::exists($path)) {
            return $path;
        }

        // Full public URL from an older host → try the relative key under /storage/.
        $fromStorageUrl = $this->relativePathFromPublicStorageUrl($path);
        if ($fromStorageUrl !== null && StoredPublicFile::exists($fromStorageUrl)) {
            $this->withPhysicalProductKey(
                $model,
                fn () => $model->forceFill(['image_path' => $fromStorageUrl])->save(),
            );

            return $fromStorageUrl;
        }

        if (! filter_var($path, FILTER_VALIDATE_URL)) {
            return null;
        }

        // Sync-import so authenticated /image/file returns bytes (not a cross-origin 302).
        // Tills fetch with Authorization; browsers cannot read redirected CDN/R2 bodies via CORS.
        try {
            $directory = OrganizationPublicStorage::path(
                $model->organization_id,
                'products',
                (string) $model->product_code,
            );
            $stored = (new RemoteProductImageImporter)->import($path, $directory);
            $this->withPhysicalProductKey(
                $model,
                fn () => $model->forceFill(['image_path' => $stored['path']])->save(),
            );

            return $stored['path'];
        } catch (\Throwable) {
            // Keep remote URL and retry on a later request.
            return null;
        }
    }

    protected function relativePathFromPublicStorageUrl(string $url): ?string
    {
        if (! filter_var($url, FILTER_VALIDATE_URL)) {
            return null;
        }

        $parts = parse_url($url);
        $urlPath = is_array($parts) ? (string) ($parts['path'] ?? '') : '';
        if ($urlPath === '') {
            return null;
        }

        // Cloudflare R2 / S3 public base URL → object key (orgs/…).
        $publicBase = rtrim((string) (config('filesystems.disks.public.url') ?? ''), '/');
        if ($publicBase !== '' && str_starts_with($url, $publicBase.'/')) {
            $relative = rawurldecode(substr($url, strlen($publicBase) + 1));
            $relative = ltrim(str_replace('\\', '/', $relative), '/');
            if ($relative !== '' && ! str_contains($relative, '..')) {
                // Drop query/signature if somehow included after the key.
                $relative = explode('?', $relative, 2)[0];

                return $relative !== '' ? $relative : null;
            }
        }

        $markers = ['/storage/', '/public/storage/'];
        foreach ($markers as $marker) {
            $pos = stripos($urlPath, $marker);
            if ($pos === false) {
                continue;
            }
            $relative = rawurldecode(substr($urlPath, $pos + strlen($marker)));
            $relative = ltrim(str_replace('\\', '/', $relative), '/');
            if ($relative !== '' && ! str_contains($relative, '..')) {
                return $relative;
            }
        }

        // Public R2/S3 URLs often look like https://host/orgs/CODE/products/…
        if (preg_match('#/(orgs/[A-Za-z0-9_-]+/.+)$#', $urlPath, $match) === 1) {
            $relative = rawurldecode($match[1]);
            $relative = ltrim(str_replace('\\', '/', $relative), '/');
            if ($relative !== '' && ! str_contains($relative, '..')) {
                return $relative;
            }
        }

        return null;
    }

    /** POST /products/{product}/image — multipart product photo */
    public function uploadImage(Request $request, string $product)
    {
        $this->assertProductImagesEnabled($request);
        $model = $this->findScopedProduct($request, $product);

        $request->validate([
            'image' => 'required|image|mimes:jpeg,jpg,png,webp|max:5120',
        ]);

        // Ensure Platform → R2 media settings are applied before delete + put.
        PublicMediaR2SettingsResolver::applyToRuntime();

        if ($model->image_path) {
            Storage::disk('public')->delete($model->image_path);
        }

        $directory = OrganizationPublicStorage::path(
            $model->organization_id ?? $request->user()?->organization_id,
            'products',
            (string) $model->product_code,
        );

        try {
            $stored = UploadedImageProcessor::forPhoto()->storePublicImage(
                $request->file('image'),
                $directory,
            );
        } catch (\Throwable $e) {
            report($e);
            throw ValidationException::withMessages([
                'image' => [
                    'Could not store the product image on media storage. '
                    .'If Cloudflare R2 is enabled, confirm Platform → Cloudflare R2 media '
                    .'(Test connection / Test upload). Detail: '.$e->getMessage(),
                ],
            ]);
        }

        if (! StoredPublicFile::exists($stored['path'])) {
            throw ValidationException::withMessages([
                'image' => [
                    'Image upload reported success but the file is not readable on media storage. '
                    .'Enable Platform media R2 (or check local storage/app/public) and retry.',
                ],
            ]);
        }

        $this->withPhysicalProductKey($model, fn () => $model->update(['image_path' => $stored['path']]));

        return response()->json($this->presentProduct($this->refreshProductById($model), $request));
    }

    /** POST /products/{product}/image/from-url — download a public image and store it */
    public function importImageFromUrl(Request $request, string $product)
    {
        $this->assertProductImagesEnabled($request);
        $model = $this->findScopedProduct($request, $product);

        $data = $request->validate([
            'url' => 'required|string|max:2000',
        ]);

        // Honor Platform → Cloudflare R2 media vs local public disk for writes.
        PublicMediaR2SettingsResolver::applyToRuntime();

        $directory = OrganizationPublicStorage::path(
            $model->organization_id ?? $request->user()?->organization_id,
            'products',
            (string) $model->product_code,
        );

        $stored = (new RemoteProductImageImporter)->import($data['url'], $directory);

        if ($model->image_path) {
            Storage::disk('public')->delete($model->image_path);
        }

        $this->withPhysicalProductKey($model, fn () => $model->update(['image_path' => $stored['path']]));

        return response()->json($this->presentProduct($this->refreshProductById($model), $request));
    }

    /** DELETE /products/{product}/image */
    public function deleteImage(Request $request, string $product)
    {
        $this->assertProductImagesEnabled($request);
        $this->assertProductImageNotRequired($request);
        $model = $this->findScopedProduct($request, $product);

        // Honor Platform → Cloudflare R2 media vs local public disk.
        PublicMediaR2SettingsResolver::applyToRuntime();

        if ($model->image_path) {
            Storage::disk('public')->delete($model->image_path);
            $this->withPhysicalProductKey($model, fn () => $model->update(['image_path' => null]));
        }

        return response()->json($this->presentProduct($this->refreshProductById($model), $request));
    }

    /** @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function filterProductWriteData(Request $request, array $data): array
    {
        $user = $request->user();
        if ($user) {
            $gate = $this->erp->gateForUser($user);
            if (! $gate->productShelfLocationEnabled()) {
                unset($data['shelf_location']);
            }
            $distribution = $gate->distributionSettings();
            if (($distribution['show_load_tonnage'] ?? true) === false) {
                $data['product_weight'] = null;
            }
        }

        return $data;
    }

    /**
     * Service products do not support retail or customer-entered-amount selling.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function normalizeServiceSellingModes(array $data): array
    {
        $errors = [];
        foreach ([
            'sell_on_retail' => 'Service products cannot be configured for retail selling.',
            'sell_by_amount' => 'Service products cannot be sold by customer-entered amount.',
        ] as $key => $message) {
            if (
                array_key_exists($key, $data)
                && filter_var($data[$key], FILTER_VALIDATE_BOOLEAN)
            ) {
                $errors[$key] = [$message];
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $data['sell_on_retail'] = false;
        $data['sell_by_amount'] = false;
        $data['sell_by_amount_quantity'] = null;
        $data['sell_by_amount_price'] = null;
        $data['sell_by_amount_measurement'] = 'quantity';
        $data['sell_by_amount_width'] = null;
        $data['sell_by_amount_height'] = null;
        $data['sell_by_amount_dimension_unit'] = null;

        return $data;
    }

    /**
     * Service prices are minimum sale prices, and services never carry product inventory settings.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function normalizeServiceProductData(array $data): array
    {
        return array_replace($data, [
            'unit_id' => null,
            'manage_stock' => false,
            'track_imei' => false,
            'track_batch_expiry' => false,
            'sell_on_retail' => false,
            'sell_on_bar' => false,
            'sell_on_hotel' => false,
            'last_cost_price' => null,
            'product_weight' => null,
            'supplier_id' => null,
            'intermediary_wholesale_price' => null,
            'reorder_point' => 0,
            'discount_type' => 'percentage',
            'discount_percentage' => 0,
            'discount_value' => 0,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function assertMinimumServicePrice(array $data, ?Product $existing = null): void
    {
        $price = array_key_exists('unit_price', $data)
            ? $data['unit_price']
            : $existing?->unit_price;
        if (! is_numeric($price) || ! is_finite((float) $price) || (float) $price <= 0) {
            throw ValidationException::withMessages([
                'unit_price' => ['Enter a minimum service price greater than zero.'],
            ]);
        }
    }

    /**
     * Amount-based selling can use any configured base unit.
     *
     * @param  array<string, mixed>  $data
     */
    protected function assertSellByAmountConfiguration(
        Request $request,
        array &$data,
        ?Product $existing = null,
    ): void {
        $enabled = array_key_exists('sell_by_amount', $data)
            ? (bool) $data['sell_by_amount']
            : (bool) $existing?->sell_by_amount;
        if (! $enabled) {
            return;
        }

        $sellByAmountEnabled = (bool) $this->erp
            ->gateForUser($request->user())
            ->moduleSettings('sales')['enable_sell_by_amount'];
        if (! $sellByAmountEnabled && ! $existing?->sell_by_amount) {
            throw ValidationException::withMessages([
                'sell_by_amount' => ['Sell-by-amount products are not enabled for this organization.'],
            ]);
        }

        $unitId = array_key_exists('unit_id', $data) ? $data['unit_id'] : $existing?->unit_id;
        $uom = $unitId ? Uom::query()->find($unitId) : null;
        if (! $uom) {
            throw ValidationException::withMessages([
                'sell_by_amount' => ['Choose a unit of measure.'],
            ]);
        }

        $measurement = (string) (
            $data['sell_by_amount_measurement']
            ?? $existing?->sell_by_amount_measurement
            ?? 'quantity'
        );
        $data['sell_by_amount_measurement'] = $measurement;

        if ($measurement === 'area') {
            $width = $data['sell_by_amount_width'] ?? $existing?->sell_by_amount_width;
            $height = $data['sell_by_amount_height'] ?? $existing?->sell_by_amount_height;
            $dimensionUnit = strtolower(trim((string) (
                $data['sell_by_amount_dimension_unit']
                ?? $existing?->sell_by_amount_dimension_unit
                ?? ''
            )));
            $areaUnit = $this->sellByAmountAreaUnit($uom);

            if (! is_numeric($width) || (float) $width <= 0) {
                throw ValidationException::withMessages([
                    'sell_by_amount_width' => ['Enter a positive minimum cut width.'],
                ]);
            }
            if (! is_numeric($height) || (float) $height <= 0) {
                throw ValidationException::withMessages([
                    'sell_by_amount_height' => ['Enter a positive minimum cut height.'],
                ]);
            }
            if (! in_array($dimensionUnit, ['cm', 'm'], true)) {
                throw ValidationException::withMessages([
                    'sell_by_amount_dimension_unit' => ['Choose cm or m for the cut dimensions.'],
                ]);
            }
            if ($areaUnit === null) {
                throw ValidationException::withMessages([
                    'unit_id' => ['Choose an area unit such as m² with cm² as its base unit.'],
                ]);
            }

            $dimensionMeters = $dimensionUnit === 'cm' ? 0.01 : 1.0;
            $baseUnitMeters = $areaUnit === 'cm' ? 0.01 : 1.0;
            $data['sell_by_amount_quantity'] = round(
                ((float) $width * $dimensionMeters / $baseUnitMeters)
                    * ((float) $height * $dimensionMeters / $baseUnitMeters),
                4,
            );
            $data['sell_by_amount_width'] = $width;
            $data['sell_by_amount_height'] = $height;
            $data['sell_by_amount_dimension_unit'] = $dimensionUnit;
        } else {
            $data['sell_by_amount_width'] = null;
            $data['sell_by_amount_height'] = null;
            $data['sell_by_amount_dimension_unit'] = null;
        }

        $referenceQuantity = array_key_exists('sell_by_amount_quantity', $data)
            ? $data['sell_by_amount_quantity']
            : $existing?->sell_by_amount_quantity;
        if (! is_numeric($referenceQuantity) || (float) $referenceQuantity <= 0) {
            throw ValidationException::withMessages([
                'sell_by_amount_quantity' => ['Enter the quantity dispensed for the minimum sale amount.'],
            ]);
        }

        $referencePrice = array_key_exists('sell_by_amount_price', $data)
            ? $data['sell_by_amount_price']
            : $existing?->sell_by_amount_price;
        if (! is_numeric($referencePrice) || (float) $referencePrice <= 0) {
            throw ValidationException::withMessages([
                'sell_by_amount_price' => ['Enter a minimum sale amount greater than zero.'],
            ]);
        }
    }

    private function sellByAmountAreaUnit(Uom $uom): ?string
    {
        foreach ([$uom->small_packaging_label, $uom->uom_type, $uom->measure_name] as $label) {
            $normalized = strtolower(trim((string) $label));
            $normalized = str_replace(['²', '^2', ' '], ['2', '2', ''], $normalized);
            if (in_array($normalized, ['cm2', 'sqcm', 'squarecentimeter', 'squarecentimetre'], true)) {
                return 'cm';
            }
            if (in_array($normalized, ['m2', 'sqm', 'squaremeter', 'squaremetre'], true)) {
                return 'm';
            }
        }

        return null;
    }

    /**
     * @param  array<int, array{product_code: string, quantity: int|float|string}>  $components
     */
    protected function syncServiceComponents(Product $service, array $components): void
    {
        if (! $service->is_service && $components !== []) {
            throw ValidationException::withMessages([
                'service_components' => ['Only service products can have component materials.'],
            ]);
        }

        $normalized = [];
        $seen = [];
        foreach ($components as $row) {
            $code = trim((string) ($row['product_code'] ?? ''));
            $key = mb_strtolower($code);
            if ($code === '' || isset($seen[$key])) {
                throw ValidationException::withMessages([
                    'service_components' => ['Choose each component product only once.'],
                ]);
            }
            $seen[$key] = true;

            $component = Product::query()
                ->where('organization_id', $service->organization_id)
                ->where('product_code', $code)
                ->first();
            if (! $component || $component->is_service || ! $component->manage_stock) {
                throw ValidationException::withMessages([
                    'service_components' => ['Each material must be an active, stock-managed product in this organization.'],
                ]);
            }

            $branchAllowed = $service->branch_id === null
                ? $component->branch_id === null
                : ($component->branch_id === null || (int) $component->branch_id === (int) $service->branch_id);
            if (! $branchAllowed) {
                throw ValidationException::withMessages([
                    'service_components' => ['Component materials must be shared with the service or assigned to the same branch.'],
                ]);
            }

            $normalized[] = [
                'organization_id' => (int) $service->organization_id,
                'service_product_code' => (string) $service->product_code,
                'component_product_code' => (string) $component->product_code,
                'quantity' => round((float) $row['quantity'], 4),
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        DB::table('product_service_components')
            ->where('organization_id', $service->organization_id)
            ->where('service_product_code', $service->product_code)
            ->delete();
        if ($normalized !== []) {
            DB::table('product_service_components')->insert($normalized);
        }
    }

    /**
     * Amount-based products do not have a wholesale/unit selling price.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function normalizeSellByAmountSellingPrice(array $data, ?Product $existing = null): array
    {
        $enabled = array_key_exists('sell_by_amount', $data)
            ? (bool) $data['sell_by_amount']
            : (bool) $existing?->sell_by_amount;
        if ($enabled) {
            $data['unit_price'] = null;
            $data['last_selling_price'] = null;

            return $data;
        }

        $data['sell_by_amount_measurement'] = 'quantity';
        $data['sell_by_amount_width'] = null;
        $data['sell_by_amount_height'] = null;
        $data['sell_by_amount_dimension_unit'] = null;

        $unitPrice = array_key_exists('unit_price', $data)
            ? $data['unit_price']
            : $existing?->unit_price;
        if (! is_numeric($unitPrice)) {
            throw ValidationException::withMessages([
                'unit_price' => ['Enter a selling price for products not sold by customer amount.'],
            ]);
        }

        return $data;
    }

    /**
     * Fail early with a clear 422 instead of MySQL unique violation 500.
     *
     * @param  array<string, mixed>  $data
     */
    protected function assertProductCodeAvailableForCreate(array $data): void
    {
        $code = trim((string) ($data['product_code'] ?? ''));
        $orgId = (int) ($data['organization_id'] ?? 0);
        if ($code === '' || $orgId <= 0) {
            return;
        }

        $existing = Product::withTrashed()
            ->where('organization_id', $orgId)
            ->whereRaw('LOWER(TRIM(product_code)) = ?', [mb_strtolower($code)])
            ->first();

        if (! $existing) {
            return;
        }

        $this->throwDuplicateProductCode($data, $existing);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function throwDuplicateProductCode(array $data, ?Product $existing = null): never
    {
        $code = trim((string) ($data['product_code'] ?? ''));
        $orgId = (int) ($data['organization_id'] ?? 0);

        $existing ??= Product::withTrashed()
            ->where('organization_id', $orgId)
            ->whereRaw('LOWER(TRIM(product_code)) = ?', [mb_strtolower($code)])
            ->first();

        if ($existing?->trashed()) {
            throw ValidationException::withMessages([
                'product_code' => [
                    "Product code '{$code}' belongs to a deleted product. Restore it instead of creating a new one.",
                ],
            ]);
        }

        throw ValidationException::withMessages([
            'product_code' => [
                "Product code '{$code}' is already in use.",
            ],
        ]);
    }

    protected function isDuplicateProductCodeViolation(QueryException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? '');
        $driverCode = (int) ($e->errorInfo[1] ?? 0);
        $message = $e->getMessage();

        if ($sqlState === '23000' && $driverCode === 1062) {
            return str_contains($message, 'uq_org_product_code')
                || str_contains($message, 'product_code');
        }

        return false;
    }

    /**
     * Salon shops list goods sold with a visit. Retail inventory stays on commerce orgs.
     */
    protected function spaShopCatalog(Request $request): bool
    {
        $user = $request->user();
        if (! $user) {
            return false;
        }

        $gate = $this->erp->gateForUser($user);
        $industry = IndustryRegistry::industryForProfile((string) ($gate->organization()?->deployment_profile ?? ''));
        if ($industry === 'spa') {
            return true;
        }

        return $gate->enabled('spa') && ! $gate->enabled('inventory');
    }
}
