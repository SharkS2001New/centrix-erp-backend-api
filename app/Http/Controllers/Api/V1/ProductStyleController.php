<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\Product;
use App\Models\User;
use App\Services\Auth\UserPermissionService;
use App\Services\Catalog\ProductCatalogScopeService;
use App\Services\Catalog\ProductStyleCatalogueService;
use App\Services\Erp\ErpContext;
use App\Services\Inventory\BranchStockService;
use App\Services\Inventory\OpeningStockService;
use App\Services\Inventory\SalesRepStockAllocationService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductStyleController extends Controller
{
    protected function assertCanManageProductCost(Request $request, array $data): void
    {
        if (! array_key_exists('last_cost_price', $data)) {
            return;
        }
        $user = $request->user();
        if (! $user) {
            throw ValidationException::withMessages([
                'last_cost_price' => ['Authentication is required to set cost price.'],
            ]);
        }
        $allowed = (bool) $user->is_admin
            || (bool) $user->is_super_admin
            || app(UserPermissionService::class)->hasPermission($user, 'catalogue.cost_price.view');
        if (! $allowed) {
            throw ValidationException::withMessages([
                'last_cost_price' => ['Only administrators or users with product cost price permission can set cost price.'],
            ]);
        }
    }

    private function canViewProductCost(Request $request): bool
    {
        $user = $request->user();

        return (bool) $user?->is_admin
            || (bool) $user?->is_super_admin
            || ($user !== null
                && app(UserPermissionService::class)
                    ->hasPermission($user, 'catalogue.cost_price.view'));
    }

    private function hideProductCostFields(Request $request, mixed $value): mixed
    {
        if ($this->canViewProductCost($request) || ! is_array($value)) {
            return $value;
        }

        foreach ($value as $key => $item) {
            if (in_array($key, ['last_cost_price', 'cost_price'], true)) {
                unset($value[$key]);
            } else {
                $value[$key] = $this->hideProductCostFields($request, $item);
            }
        }

        return $value;
    }

    /** @return list<array<string, mixed>> */
    private function presentStyleProducts(Request $request, Collection $products): array
    {
        return $this->hideProductCostFields(
            $request,
            $this->styles->groupStyleProducts($products),
        );
    }

    /** @var list<string> */
    private const STYLE_PRODUCT_COLUMNS = [
        'organization_id',
        'product_code',
        'product_name',
        'style_code',
        'size_label',
        'unit_price',
        'last_cost_price',
        'subcategory_id',
        'unit_id',
        'vat_id',
        'supplier_id',
        'branch_id',
        'stock_in_shop',
        'stock_in_store',
        'manage_stock',
        'track_batch_expiry',
    ];

    public function __construct(
        protected ProductStyleCatalogueService $styles,
        protected ProductCatalogScopeService $catalogScope,
        protected ErpContext $erp,
        protected BranchStockService $branchStock,
        protected SalesRepStockAllocationService $repStock,
        protected OpeningStockService $openingStock,
    ) {}

    public function options(Request $request)
    {
        $org = $this->organization($request);
        $sizes = $this->styles->isStyleSizeMode($org)
            ? $this->styles->activeSizeLabels($org)
            : [];

        return response()->json([
            'data' => [
                'product_catalogue_mode' => $this->styles->modeForOrganization($org),
                'default_sizes' => ProductStyleCatalogueService::DEFAULT_SIZE_OPTIONS,
                'sizes' => $sizes,
                'style_size_enabled' => $this->styles->isStyleSizeMode($org),
            ],
        ]);
    }

    public function index(Request $request)
    {
        $org = $this->organization($request);
        $this->styles->assertStyleSizeEnabled($org);

        return response()->json([
            'data' => $this->presentStyleProducts(
                $request,
                $this->visibleStyleProducts($request, $org, assignedOnly: true),
            ),
        ]);
    }

    public function show(Request $request, string $styleCode)
    {
        $org = $this->organization($request);
        $this->styles->assertStyleSizeEnabled($org);
        $rows = $this->visibleStyleProducts($request, $org, $styleCode, assignedOnly: true);
        $match = $this->presentStyleProducts($request, $rows)[0] ?? null;
        abort_unless($match, 404, 'Style not found.');

        return response()->json(['data' => $match]);
    }

    public function sizes(Request $request, string $styleCode)
    {
        $org = $this->organization($request);
        $this->styles->assertStyleSizeEnabled($org);
        $rows = $this->visibleStyleProducts($request, $org, $styleCode, assignedOnly: true);

        $rows = $rows->map(fn (Product $product) => [
            'product_code' => $product->product_code,
            'product_name' => $product->product_name,
            'display_name' => $this->styles->displayName($product),
            'style_code' => $product->style_code,
            'size_label' => $product->size_label,
            'unit_price' => (float) $product->unit_price,
            'stock_in_shop' => (float) ($product->stock_in_shop ?? 0),
            'stock_in_store' => (float) ($product->stock_in_store ?? 0),
            'manage_stock' => (bool) $product->manage_stock,
        ]);

        return response()->json(['data' => $rows]);
    }

    public function addSize(Request $request, string $styleCode)
    {
        $org = $this->organization($request);
        $this->styles->assertStyleSizeEnabled($org);
        /** @var User $user */
        $user = $request->user();
        $styleCode = strtoupper(trim($styleCode));
        $visibleRows = $this->visibleStyleProducts($request, $org, $styleCode);
        abort_unless($visibleRows->isNotEmpty(), 404, 'Style not found.');
        $this->assertStyleFullyVisible($org, $styleCode, $visibleRows->count());
        $template = $visibleRows->first();

        $openingStockInput = $request->input('opening_stock');
        $hasOpeningQuantity = is_array($openingStockInput)
            && (
                (float) ($openingStockInput['shop_quantity'] ?? 0) > 0
                || (float) ($openingStockInput['store_quantity'] ?? 0) > 0
            );
        $inventorySettings = $this->erp->gateForUser($user)->moduleSettings('inventory');
        $tracksBatches = filter_var(
            $inventorySettings['enable_receive_batch_tracking'] ?? false,
            FILTER_VALIDATE_BOOLEAN,
        );
        $rules = [
            'size_label' => 'required|string|max:40',
            'opening_stock' => 'nullable|array',
            'opening_stock.branch_id' => 'required_with:opening_stock|integer|exists:branches,id',
            'opening_stock.shop_quantity' => 'nullable|numeric|min:0',
            'opening_stock.store_quantity' => 'nullable|numeric|min:0',
            'opening_stock.batch_no' => 'prohibited',
            'opening_stock.expiry_date' => 'prohibited',
        ];
        if ($tracksBatches && (bool) $template->track_batch_expiry) {
            $rules['opening_stock.batch_no'] = $hasOpeningQuantity
                ? 'required|string|max:100'
                : 'sometimes|nullable|string|max:100';
            $rules['opening_stock.expiry_date'] = $hasOpeningQuantity
                ? 'required|date_format:Y-m-d'
                : 'sometimes|nullable|date_format:Y-m-d';
        }
        $data = $request->validate($rules);
        $this->assertCanManageProductCost($request, $data);
        $sizeLabel = trim($data['size_label']);
        $opening = $data['opening_stock'] ?? null;
        $shopQuantity = (float) ($opening['shop_quantity'] ?? 0);
        $storeQuantity = (float) ($opening['store_quantity'] ?? 0);

        if ($shopQuantity <= 0 && $storeQuantity <= 0) {
            $opening = null;
        } elseif (! (bool) $template->manage_stock) {
            throw ValidationException::withMessages([
                'opening_stock' => ['Enable stock management to record opening stock.'],
            ]);
        }
        if (
            $opening !== null
            && $template->branch_id !== null
            && (int) $opening['branch_id'] !== (int) $template->branch_id
        ) {
            throw ValidationException::withMessages([
                'opening_stock.branch_id' => ['Opening stock must use this style’s assigned branch.'],
            ]);
        }

        $product = DB::transaction(function () use ($org, $user, $styleCode, $sizeLabel, $opening) {
            $lockedRows = Product::query()
                ->where('organization_id', $org->id)
                ->where('style_code', $styleCode)
                ->lockForUpdate()
                ->get();
            abort_unless($lockedRows->isNotEmpty(), 404, 'Style not found.');
            $template = $lockedRows->first();

            $product = $this->styles->createSizeSku($org, $user, $template, $sizeLabel);
            if ($opening !== null) {
                $this->openingStock->applyOnProductCreate(
                    $user,
                    (string) $product->product_code,
                    (int) $product->id,
                    $opening,
                );
            }
            $this->styles->ensureSizeOptions($org, [$sizeLabel], $user);

            return $product;
        });

        $match = $this->presentStyleProducts(
            $request,
            $this->visibleStyleProducts($request, $org, $styleCode),
        )[0] ?? null;

        return response()->json([
            'data' => $match,
            'product' => $this->hideProductCostFields($request, $product->toArray()),
        ], 201);
    }

    public function store(Request $request)
    {
        $org = $this->organization($request);
        $this->styles->assertStyleSizeEnabled($org);
        /** @var User $user */
        $user = $request->user();

        $data = $request->validate([
            'product_name' => 'required|string|max:200',
            'style_code' => 'nullable|string|max:80',
            'product_code_prefix' => 'nullable|string|max:40',
            'sizes' => 'required|array|min:1',
            'sizes.*' => 'required|string|max:40',
            'unit_price' => 'nullable|numeric|min:0',
            'last_cost_price' => 'nullable|numeric|min:0',
            'subcategory_id' => 'required|integer|exists:sub_categories,id',
            'unit_id' => 'required|integer|exists:uoms,id',
            'vat_id' => 'required|integer|exists:vats,id',
            'supplier_id' => 'nullable|integer|exists:suppliers,id',
            'branch_id' => 'nullable|integer|exists:branches,id',
            'catalog_scope' => 'nullable|in:organization,branch',
            'manage_stock' => 'sometimes|boolean',
            'sell_on_retail' => 'sometimes|boolean',
            'reorder_point' => 'nullable|numeric|min:0',
        ]);
        $this->assertCanManageProductCost($request, $data);

        $write = $this->catalogScope->normalizeWriteData($user, $data, request: $request);
        $styleCode = preg_replace(
            '/[^A-Z0-9\-_]/',
            '',
            strtoupper(trim((string) ($data['style_code'] ?? ''))),
        ) ?? '';
        if ($styleCode !== '') {
            $branchId = (int) $write['branch_id'];
            $belongsToAnotherBranch = Product::query()
                ->where('organization_id', $org->id)
                ->where('style_code', $styleCode)
                ->where(fn ($query) => $query
                    ->whereNull('branch_id')
                    ->orWhere('branch_id', '!=', $branchId))
                ->exists();
            if ($belongsToAnotherBranch) {
                throw ValidationException::withMessages([
                    'style_code' => ['This style code is already assigned to another branch.'],
                ]);
            }
        }

        $products = $this->styles->upsertStyle(
            $org,
            $user,
            (string) $data['product_name'],
            $data['sizes'],
            array_merge($write, [
                'unit_price' => $data['unit_price'] ?? 0,
                'last_cost_price' => $data['last_cost_price'] ?? null,
                'manage_stock' => array_key_exists('manage_stock', $data) ? (bool) $data['manage_stock'] : true,
                'sell_on_retail' => array_key_exists('sell_on_retail', $data) ? (bool) $data['sell_on_retail'] : true,
                'reorder_point' => $data['reorder_point'] ?? 0,
                'product_code_prefix' => $data['product_code_prefix'] ?? null,
            ]),
            $data['style_code'] ?? null,
        );

        $styleCode = (string) ($products[0]->style_code ?? '');
        $match = $this->presentStyleProducts(
            $request,
            $this->visibleStyleProducts($request, $org, $styleCode),
        )[0] ?? null;

        return response()->json([
            'data' => $match,
            'products' => array_map(
                fn (Product $product) => $this->hideProductCostFields($request, $product->toArray()),
                $products,
            ),
        ], 201);
    }

    public function update(Request $request, string $styleCode)
    {
        $org = $this->organization($request);
        $this->styles->assertStyleSizeEnabled($org);
        /** @var User $user */
        $user = $request->user();

        $visibleRows = $this->visibleStyleProducts($request, $org, $styleCode);
        abort_unless($visibleRows->isNotEmpty(), 404, 'Style not found.');
        $this->assertStyleFullyVisible($org, $styleCode, $visibleRows->count());
        $template = $visibleRows->first();

        $data = $request->validate([
            'product_name' => 'sometimes|string|max:200',
            'sizes' => 'sometimes|array|min:1',
            'sizes.*' => 'required_with:sizes|string|max:40',
            'unit_price' => 'nullable|numeric|min:0',
            'last_cost_price' => 'nullable|numeric|min:0',
            'subcategory_id' => 'sometimes|integer|exists:sub_categories,id',
            'unit_id' => 'sometimes|integer|exists:uoms,id',
            'vat_id' => 'sometimes|integer|exists:vats,id',
            'supplier_id' => 'nullable|integer|exists:suppliers,id',
            'branch_id' => 'nullable|integer|exists:branches,id',
            'manage_stock' => 'sometimes|boolean',
            'sell_on_retail' => 'sometimes|boolean',
            'reorder_point' => 'nullable|numeric|min:0',
        ]);
        $this->assertCanManageProductCost($request, $data);

        if (isset($data['sizes'])) {
            $shared = [
                'subcategory_id' => $data['subcategory_id'] ?? $template->subcategory_id,
                'unit_id' => $data['unit_id'] ?? $template->unit_id,
                'vat_id' => $data['vat_id'] ?? $template->vat_id,
                'supplier_id' => array_key_exists('supplier_id', $data) ? $data['supplier_id'] : $template->supplier_id,
                'branch_id' => array_key_exists('branch_id', $data) ? $data['branch_id'] : $template->branch_id,
                'unit_price' => $data['unit_price'] ?? $template->unit_price,
                'last_cost_price' => array_key_exists('last_cost_price', $data) ? $data['last_cost_price'] : $template->last_cost_price,
                'manage_stock' => array_key_exists('manage_stock', $data) ? (bool) $data['manage_stock'] : (bool) $template->manage_stock,
                'sell_on_retail' => array_key_exists('sell_on_retail', $data) ? (bool) $data['sell_on_retail'] : (bool) $template->sell_on_retail,
                'reorder_point' => $data['reorder_point'] ?? $template->reorder_point,
            ];
            $shared = $this->catalogScope->normalizeWriteData(
                $user,
                array_merge($shared, ['catalog_scope' => 'branch']),
                $template,
                $request,
            );
            $this->styles->upsertStyle(
                $org,
                $user,
                (string) ($data['product_name'] ?? $template->product_name),
                $data['sizes'],
                $shared,
                $styleCode,
            );
        } else {
            $shared = $this->catalogScope->normalizeWriteData(
                $user,
                array_merge($data, ['catalog_scope' => 'branch']),
                $template,
                $request,
            );
            $this->styles->syncSharedFields($org, $styleCode, $shared, $user);
        }

        $match = $this->presentStyleProducts(
            $request,
            $this->visibleStyleProducts($request, $org, $styleCode),
        )[0] ?? null;

        return response()->json(['data' => $match]);
    }

    public function destroy(Request $request, string $styleCode)
    {
        $org = $this->organization($request);
        $this->styles->assertStyleSizeEnabled($org);
        /** @var User $user */
        $user = $request->user();
        $visibleRows = $this->visibleStyleProducts($request, $org, $styleCode);
        abort_unless($visibleRows->isNotEmpty(), 404, 'Style not found.');
        $this->assertStyleFullyVisible($org, $styleCode, $visibleRows->count());
        $count = $this->styles->softDeleteStyle($org, $styleCode, $user);
        abort_unless($count > 0, 404, 'Style not found.');

        return response()->json(['deleted' => $count]);
    }

    /**
     * @return Collection<int, Product>
     */
    private function visibleStyleProducts(
        Request $request,
        Organization $org,
        ?string $styleCode = null,
        bool $assignedOnly = false,
    ): Collection {
        $query = Product::query()
            ->where('organization_id', $org->id)
            ->whereNotNull('style_code')
            ->where('style_code', '!=', '');
        if ($styleCode !== null) {
            $query->where('style_code', strtoupper(trim($styleCode)));
        }
        $this->catalogScope->scopeForUser($query, $request->user(), $request);
        $user = $request->user();
        if ($assignedOnly && $user) {
            $this->repStock->applyAssignedProductsOnlyFilter(
                $query,
                $user,
                $this->branchStock->resolveBranchIdOptional($user, $request),
            );
        }

        return $query
            ->orderBy('style_code')
            ->orderBy('size_label')
            ->get(self::STYLE_PRODUCT_COLUMNS);
    }

    private function assertStyleFullyVisible(Organization $org, string $styleCode, int $visibleCount): void
    {
        $totalCount = Product::query()
            ->where('organization_id', $org->id)
            ->where('style_code', strtoupper(trim($styleCode)))
            ->count();

        abort_if(
            $visibleCount !== $totalCount,
            403,
            'This style contains products outside your selected branch scope.',
        );
    }

    protected function organization(Request $request): Organization
    {
        /** @var User $user */
        $user = $request->user();
        $user->loadMissing('organization');
        $org = $user->organization;
        abort_unless($org, 403, 'No organisation is signed in.');

        return $org;
    }
}
