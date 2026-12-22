<?php

namespace App\Services\Catalog;

use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductSize;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductStyleCatalogueService
{
    public const MODE_STANDARD = 'standard';

    public const MODE_STYLE_SIZE = 'style_size';

    /** @var list<string> */
    public const MODES = [self::MODE_STANDARD, self::MODE_STYLE_SIZE];

    /** Common school uniform sizes offered as chips. */
    public const DEFAULT_SIZE_OPTIONS = [
        '18', '20', '22', '23', '24', '25', '26', '28', '30', '32', '34', '36',
    ];

    public function normalizeMode(?string $mode): string
    {
        $mode = strtolower(trim((string) $mode));

        return in_array($mode, self::MODES, true) ? $mode : self::MODE_STANDARD;
    }

    public function modeForOrganization(?Organization $org): string
    {
        return $this->normalizeMode($org?->product_catalogue_mode);
    }

    public function isStyleSizeMode(?Organization $org): bool
    {
        return $this->modeForOrganization($org) === self::MODE_STYLE_SIZE;
    }

    public function assertStyleSizeEnabled(Organization $org): void
    {
        if (! $this->isStyleSizeMode($org)) {
            throw ValidationException::withMessages([
                'product_catalogue_mode' => ['Style & size catalogue is not enabled for this organisation.'],
            ]);
        }
    }

    /**
     * Seed DEFAULT_SIZE_OPTIONS once for style_size orgs that have no size rows yet.
     *
     * @return list<ProductSize>
     */
    public function ensureDefaultSizes(Organization $org, ?User $actor = null): array
    {
        if (! $this->isStyleSizeMode($org)) {
            return [];
        }

        // exists() stops at the first row; count() always scans the org slice.
        if (ProductSize::query()->where('organization_id', $org->id)->exists()) {
            return [];
        }

        $created = [];
        $sort = 10;
        foreach (self::DEFAULT_SIZE_OPTIONS as $label) {
            $created[] = ProductSize::query()->create([
                'organization_id' => $org->id,
                'size_label' => $label,
                'sort_order' => $sort,
                'is_active' => true,
                'created_by' => $actor?->id,
            ]);
            $sort += 10;
        }

        return $created;
    }

    /**
     * Add imported labels to the organization's active size options.
     *
     * @param  list<string>  $labels
     */
    public function ensureSizeOptions(Organization $org, array $labels, ?User $actor = null): void
    {
        if (! $this->isStyleSizeMode($org)) {
            return;
        }

        $labelsByKey = [];
        foreach ($labels as $label) {
            $label = trim($label);
            if ($label === '' || mb_strlen($label) > 40) {
                continue;
            }

            $labelsByKey[mb_strtolower($label)] ??= $label;
        }
        if ($labelsByKey === []) {
            return;
        }

        DB::transaction(function () use ($org, $labelsByKey, $actor): void {
            $sizes = ProductSize::query()
                ->where('organization_id', $org->id)
                ->lockForUpdate()
                ->get(['size_label', 'sort_order']);
            $existingLabels = [];
            foreach ($sizes as $size) {
                $existingLabels[mb_strtolower(trim($size->size_label))] = true;
            }
            $sortOrder = (int) $sizes->max('sort_order');

            foreach ($labelsByKey as $key => $label) {
                if (isset($existingLabels[$key])) {
                    continue;
                }

                $sortOrder += 10;
                ProductSize::query()->create([
                    'organization_id' => $org->id,
                    'size_label' => $label,
                    'sort_order' => $sortOrder,
                    'is_active' => true,
                    'created_by' => $actor?->id,
                ]);
                $existingLabels[$key] = true;
            }
        });
    }

    /**
     * Active org size labels ordered for style form chips.
     *
     * Steady-state path is one indexed SELECT. Seed only when the org has zero size rows.
     *
     * @return list<string>
     */
    public function activeSizeLabels(Organization $org): array
    {
        if (! $this->isStyleSizeMode($org)) {
            return [];
        }

        $labels = $this->pluckActiveSizeLabels((int) $org->id);
        if ($labels !== []) {
            return $labels;
        }

        $this->ensureDefaultSizes($org);

        return $this->pluckActiveSizeLabels((int) $org->id);
    }

    /**
     * @return list<string>
     */
    protected function pluckActiveSizeLabels(int $organizationId): array
    {
        return ProductSize::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('size_label')
            ->pluck('size_label')
            ->map(fn ($label) => (string) $label)
            ->values()
            ->all();
    }

    /**
     * @param  list<string>  $sizes
     * @param  array<string, mixed>  $shared
     * @return list<Product>
     */
    public function upsertStyle(
        Organization $org,
        User $user,
        string $productName,
        array $sizes,
        array $shared,
        ?string $styleCode = null,
    ): array {
        $this->assertStyleSizeEnabled($org);

        $name = trim($productName);
        if ($name === '') {
            throw ValidationException::withMessages([
                'product_name' => ['Enter the product name.'],
            ]);
        }

        $cleanSizes = $this->normalizeSizes($sizes);
        if ($cleanSizes === []) {
            throw ValidationException::withMessages([
                'sizes' => ['Add at least one size.'],
            ]);
        }

        $styleCode = $this->resolveStyleCode($org, $styleCode, $name, $shared['product_code_prefix'] ?? null);
        $unitPrice = isset($shared['unit_price']) ? (float) $shared['unit_price'] : 0.0;
        $costPrice = array_key_exists('last_cost_price', $shared) ? $shared['last_cost_price'] : null;

        return DB::transaction(function () use ($org, $user, $name, $cleanSizes, $shared, $styleCode, $unitPrice, $costPrice) {
            $existing = Product::query()
                ->where('organization_id', $org->id)
                ->where('style_code', $styleCode)
                ->get()
                ->keyBy(fn (Product $row) => strtoupper((string) $row->size_label));

            $kept = [];
            $created = [];

            foreach ($cleanSizes as $size) {
                $key = strtoupper($size);
                $code = $this->skuForSize($styleCode, $size);
                /** @var Product|null $row */
                $row = $existing->get($key);

                $payload = array_merge($shared, [
                    'product_code' => $row?->product_code ?: $code,
                    'product_name' => $name,
                    'style_code' => $styleCode,
                    'size_label' => $size,
                    'unit_price' => $unitPrice,
                    'last_selling_price' => $unitPrice,
                    'organization_id' => $org->id,
                    'updated_by' => $user->id,
                ]);
                if ($costPrice !== null && $costPrice !== '') {
                    $payload['last_cost_price'] = (float) $costPrice;
                }
                unset($payload['product_code_prefix'], $payload['sizes'], $payload['opening_stock']);

                if ($row) {
                    $row->fill($payload);
                    $row->save();
                    $kept[] = $row->fresh();
                } else {
                    if (Product::withTrashed()
                        ->where('organization_id', $org->id)
                        ->where('product_code', $code)
                        ->exists()) {
                        $code = $this->uniqueSku($org->id, $styleCode, $size);
                        $payload['product_code'] = $code;
                    }
                    $payload['created_by'] = $user->id;
                    $created[] = Product::query()->create($payload);
                }
            }

            $keepKeys = array_map('strtoupper', $cleanSizes);
            $removedRows = $existing->filter(
                fn (Product $row, string $sizeKey) => ! in_array($sizeKey, $keepKeys, true),
            );
            $this->assertNoOnHandStock($removedRows->pluck('product_code')->all());

            foreach ($removedRows as $row) {
                $row->deleted_by = $user->id;
                $row->save();
                $row->delete();
            }

            return array_values(array_merge($kept, $created));
        });
    }

    /**
     * Sync shared name/price across every size SKU for a style.
     *
     * @param  array<string, mixed>  $shared
     */
    public function syncSharedFields(Organization $org, string $styleCode, array $shared, User $user): int
    {
        $query = Product::query()
            ->where('organization_id', $org->id)
            ->where('style_code', $styleCode);

        $patch = ['updated_by' => $user->id];
        if (array_key_exists('product_name', $shared) && trim((string) $shared['product_name']) !== '') {
            $patch['product_name'] = trim((string) $shared['product_name']);
        }
        if (array_key_exists('unit_price', $shared)) {
            $price = (float) $shared['unit_price'];
            $patch['unit_price'] = $price;
            $patch['last_selling_price'] = $price;
        }
        if (array_key_exists('last_cost_price', $shared) && $shared['last_cost_price'] !== null && $shared['last_cost_price'] !== '') {
            $patch['last_cost_price'] = (float) $shared['last_cost_price'];
        }
        foreach (['subcategory_id', 'unit_id', 'vat_id', 'supplier_id', 'branch_id', 'manage_stock', 'sell_on_retail'] as $field) {
            if (array_key_exists($field, $shared)) {
                $patch[$field] = $shared[$field];
            }
        }

        return $query->update($patch);
    }

    public function softDeleteStyle(Organization $org, string $styleCode, User $user): int
    {
        return DB::transaction(function () use ($org, $styleCode, $user): int {
            $rows = Product::query()
                ->where('organization_id', $org->id)
                ->where('style_code', $styleCode)
                ->get();

            $this->assertNoOnHandStock($rows->pluck('product_code')->all());

            foreach ($rows as $row) {
                $row->deleted_by = $user->id;
                $row->save();
                $row->delete();
            }

            return $rows->count();
        });
    }

    /**
     * @param  list<string>  $productCodes
     */
    protected function assertNoOnHandStock(array $productCodes): void
    {
        if ($productCodes === []) {
            return;
        }

        $hasStock = DB::table('current_stock')
            ->whereIn('product_code', $productCodes)
            ->where(fn ($query) => $query
                ->where('shop_quantity', '>', 0)
                ->orWhere('store_quantity', '>', 0))
            ->exists();

        if ($hasStock) {
            throw ValidationException::withMessages([
                'sizes' => ['Adjust all on-hand stock to zero before removing a size or deleting this style.'],
            ]);
        }
    }

    /** @var list<string> */
    protected const STYLE_LIST_COLUMNS = [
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

    /**
     * @return list<array<string, mixed>>
     */
    public function listStyles(Organization $org, ?int $branchId = null): array
    {
        $query = Product::query()
            ->where('organization_id', $org->id)
            ->whereNotNull('style_code')
            ->where('style_code', '!=', '')
            ->orderBy('product_name')
            ->orderBy('size_label');

        if ($branchId) {
            $query->where(function ($inner) use ($branchId) {
                $inner->whereNull('branch_id')->orWhere('branch_id', $branchId);
            });
        }

        return $this->groupStyleProducts($query->get(self::STYLE_LIST_COLUMNS));
    }

    /**
     * Single-style lookup using (organization_id, style_code) — avoids loading every style SKU.
     *
     * @return array<string, mixed>|null
     */
    public function findStyle(Organization $org, string $styleCode, ?int $branchId = null): ?array
    {
        $normalized = strtoupper(trim($styleCode));
        if ($normalized === '') {
            return null;
        }

        $query = Product::query()
            ->where('organization_id', $org->id)
            ->where('style_code', $normalized)
            ->orderBy('size_label');

        if ($branchId) {
            $query->where(function ($inner) use ($branchId) {
                $inner->whereNull('branch_id')->orWhere('branch_id', $branchId);
            });
        }

        // utf8mb4_*_ci makes style_code equality case-insensitive, so the org+code index still applies.
        $grouped = $this->groupStyleProducts($query->get(self::STYLE_LIST_COLUMNS));

        return $grouped[0] ?? null;
    }

    /**
     * @param  Collection<int, Product>|iterable<Product>  $products
     * @return list<array<string, mixed>>
     */
    public function groupStyleProducts(iterable $products): array
    {
        $grouped = [];
        foreach ($products as $product) {
            $code = (string) $product->style_code;
            if ($code === '') {
                continue;
            }
            if (! isset($grouped[$code])) {
                $grouped[$code] = [
                    'style_code' => $code,
                    'product_name' => $product->product_name,
                    'unit_price' => (float) $product->unit_price,
                    'last_cost_price' => $product->last_cost_price,
                    'subcategory_id' => $product->subcategory_id,
                    'unit_id' => $product->unit_id,
                    'vat_id' => $product->vat_id,
                    'supplier_id' => $product->supplier_id,
                    'branch_id' => $product->branch_id,
                    'manage_stock' => (bool) $product->manage_stock,
                    'track_batch_expiry' => (bool) $product->track_batch_expiry,
                    'sizes' => [],
                ];
            }
            $grouped[$code]['sizes'][] = [
                'product_code' => $product->product_code,
                'size_label' => $product->size_label,
                'unit_price' => (float) $product->unit_price,
                'stock_in_shop' => (float) ($product->stock_in_shop ?? 0),
                'stock_in_store' => (float) ($product->stock_in_store ?? 0),
            ];
        }

        return array_values($grouped);
    }

    /**
     * @param  list<mixed>  $sizes
     * @return list<string>
     */
    public function normalizeSizes(array $sizes): array
    {
        $out = [];
        foreach ($sizes as $size) {
            $label = trim((string) $size);
            if ($label === '') {
                continue;
            }
            if (strlen($label) > 40) {
                throw ValidationException::withMessages([
                    'sizes' => ["Size [{$label}] is too long."],
                ]);
            }
            $key = strtoupper($label);
            if (! isset($out[$key])) {
                $out[$key] = $label;
            }
        }

        return array_values($out);
    }

    protected function resolveStyleCode(Organization $org, ?string $styleCode, string $name, ?string $prefix): string
    {
        $styleCode = strtoupper(trim((string) $styleCode));
        if ($styleCode !== '') {
            return preg_replace('/[^A-Z0-9\-_]/', '', $styleCode) ?: $this->generateStyleCode($org, $name, $prefix);
        }

        return $this->generateStyleCode($org, $name, $prefix);
    }

    protected function generateStyleCode(Organization $org, string $name, ?string $prefix): string
    {
        $base = strtoupper(preg_replace('/[^A-Za-z0-9]+/', '', (string) ($prefix ?: $name)) ?? '');
        $base = substr($base !== '' ? $base : 'STYLE', 0, 12);
        $candidate = $base;
        $n = 1;
        while (
            Product::withTrashed()
                ->where('organization_id', $org->id)
                ->where('style_code', $candidate)
                ->exists()
        ) {
            $n++;
            $candidate = substr($base, 0, 10).$n;
        }

        return $candidate;
    }

    public function skuForSize(string $styleCode, string $size): string
    {
        $sizePart = strtoupper(preg_replace('/[^A-Za-z0-9]+/', '', $size) ?? $size);

        return strtoupper($styleCode).'-'.$sizePart;
    }

    /**
     * Optional size on a single-product create/update.
     * Empty size keeps the current unsized product behaviour.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function applyOptionalSizeOnProductWrite(
        Organization $org,
        User $user,
        array $data,
        ?Product $existing = null,
    ): array {
        if (! array_key_exists('size_label', $data) && ! array_key_exists('style_code', $data)) {
            return $data;
        }

        $requestedSize = array_key_exists('size_label', $data)
            ? trim((string) $data['size_label'])
            : trim((string) ($existing?->size_label ?? ''));
        $existingSize = trim((string) ($existing?->size_label ?? ''));
        $existingStyle = strtoupper(trim((string) ($existing?->style_code ?? '')));

        if ($requestedSize === '') {
            // Empty size never clears an existing size SKU; omit the keys so
            // partial updates and unsized creates keep current behaviour.
            unset($data['size_label'], $data['style_code']);

            return $data;
        }

        if (mb_strlen($requestedSize) > 40) {
            throw ValidationException::withMessages([
                'size_label' => ['Size must be at most 40 characters.'],
            ]);
        }
        if (preg_replace('/[^A-Za-z0-9]+/', '', $requestedSize) === '') {
            throw ValidationException::withMessages([
                'size_label' => ['Enter a size containing at least one letter or number.'],
            ]);
        }

        if ($existingSize !== '' && strtoupper($existingSize) !== strtoupper($requestedSize)) {
            throw ValidationException::withMessages([
                'size_label' => ['This product already has a size. Add or change sizes from the style catalogue.'],
            ]);
        }

        $data['size_label'] = $existingSize !== '' ? $existingSize : $requestedSize;

        if (! $this->isStyleSizeMode($org)) {
            return $data;
        }

        $this->ensureSizeOptions($org, [$data['size_label']], $user);

        $productName = trim((string) ($data['product_name'] ?? $existing?->product_name ?? ''));
        $productCode = trim((string) ($data['product_code'] ?? $existing?->product_code ?? ''));
        $branchId = isset($data['branch_id'])
            ? (int) $data['branch_id']
            : ($existing?->branch_id !== null ? (int) $existing->branch_id : null);

        $styleCode = $existingStyle;
        if ($styleCode === '') {
            $styleCode = strtoupper(trim((string) ($data['style_code'] ?? '')));
        }
        if ($styleCode === '' && $productName !== '') {
            $matchedStyle = Product::query()
                ->where('organization_id', $org->id)
                ->whereRaw('LOWER(TRIM(product_name)) = ?', [mb_strtolower($productName)])
                ->whereNotNull('style_code')
                ->where('style_code', '!=', '')
                ->when($branchId, function ($query) use ($branchId) {
                    $query->where(function ($inner) use ($branchId) {
                        $inner->whereNull('branch_id')->orWhere('branch_id', $branchId);
                    });
                })
                ->orderBy('product_code')
                ->value('style_code');
            $styleCode = strtoupper(trim((string) $matchedStyle));
        }
        if ($styleCode === '') {
            $styleCode = $this->resolveStyleCode($org, $productCode !== '' ? $productCode : null, $productName, null);
        } else {
            $styleCode = preg_replace('/[^A-Z0-9\-_]/', '', $styleCode) ?: $this->generateStyleCode($org, $productName, $productCode);
        }
        if (strlen($styleCode) > 80) {
            $styleCode = $this->generateStyleCode($org, $productName, $productCode);
        }

        $duplicate = Product::query()
            ->where('organization_id', $org->id)
            ->where('style_code', $styleCode)
            ->whereRaw('UPPER(TRIM(size_label)) = ?', [strtoupper($data['size_label'])])
            ->when($existing, fn ($query) => $query->where('product_code', '!=', $existing->product_code))
            ->exists();
        if ($duplicate) {
            throw ValidationException::withMessages([
                'size_label' => ['This size already exists for the selected product.'],
            ]);
        }

        $data['style_code'] = $styleCode;

        return $data;
    }

    public function createSizeSku(
        Organization $org,
        User $user,
        Product $template,
        string $sizeLabel,
    ): Product {
        $size = trim($sizeLabel);
        $styleCode = strtoupper(trim((string) $template->style_code));
        if ($styleCode === '' || $size === '') {
            throw ValidationException::withMessages([
                'size_label' => ['A style and size are required.'],
            ]);
        }
        if (preg_replace('/[^A-Za-z0-9]+/', '', $size) === '') {
            throw ValidationException::withMessages([
                'size_label' => ['Enter a size containing at least one letter or number.'],
            ]);
        }

        $duplicateSize = Product::query()
            ->where('organization_id', $org->id)
            ->where('style_code', $styleCode)
            ->whereRaw('UPPER(size_label) = ?', [strtoupper($size)])
            ->exists();
        if ($duplicateSize) {
            throw ValidationException::withMessages([
                'size_label' => ['This size already exists for the selected style.'],
            ]);
        }

        $unitPrice = (float) $template->unit_price;

        return Product::query()->create([
            'organization_id' => $org->id,
            'product_code' => $this->uniqueSku((int) $org->id, $styleCode, $size),
            'product_name' => $template->product_name,
            'style_code' => $styleCode,
            'size_label' => $size,
            'unit_price' => $unitPrice,
            'last_selling_price' => $template->last_selling_price ?? $unitPrice,
            'last_cost_price' => $template->last_cost_price,
            'subcategory_id' => $template->subcategory_id,
            'unit_id' => $template->unit_id,
            'vat_id' => $template->vat_id,
            'supplier_id' => $template->supplier_id,
            'branch_id' => $template->branch_id,
            'manage_stock' => (bool) $template->manage_stock,
            'sell_on_retail' => (bool) $template->sell_on_retail,
            'track_batch_expiry' => (bool) $template->track_batch_expiry,
            'reorder_point' => $template->reorder_point,
            'created_by' => $user->id,
        ]);
    }

    protected function uniqueSku(int $organizationId, string $styleCode, string $size): string
    {
        $base = $this->skuForSize($styleCode, $size);
        $candidate = $base;
        $n = 1;
        while (
            Product::withTrashed()
                ->where('organization_id', $organizationId)
                ->where('product_code', $candidate)
                ->exists()
        ) {
            $n++;
            $candidate = $base.'-'.$n;
        }

        return $candidate;
    }

    public function displayName(Product $product): string
    {
        return $this->formatDisplayName(
            (string) $product->product_name,
            $product->size_label,
        );
    }

    public function formatDisplayName(?string $productName, ?string $sizeLabel): string
    {
        $name = trim((string) $productName);
        $size = trim((string) $sizeLabel);
        if ($name === '') {
            return $size !== '' ? 'Size '.$size : '';
        }
        if ($size === '' || str_contains($name, 'Size '.$size)) {
            return $name;
        }

        return $name.' · Size '.$size;
    }
}
