<?php

namespace App\Jobs;

use App\Jobs\Concerns\ProcessesImportRowOutcomes;
use App\Jobs\Concerns\ResolvesImportRowsFromTask;
use App\Jobs\Concerns\RunsBackgroundTaskOnce;
use App\Models\BackgroundTask;
use App\Models\Branch;
use App\Models\Organization;
use App\Models\Product;
use App\Models\SubCategory;
use App\Models\Supplier;
use App\Models\Uom;
use App\Models\User;
use App\Models\Vat;
use App\Services\Auth\UserAccessService;
use App\Services\Auth\UserPermissionService;
use App\Services\Background\BackgroundTaskService;
use App\Services\Catalog\ProductAttributeService;
use App\Services\Catalog\ProductCatalogScopeService;
use App\Services\Catalog\ProductStyleCatalogueService;
use App\Services\Erp\IndustryRegistry;
use App\Services\Inventory\OpeningStockService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ImportProductsJob implements ShouldQueue
{
    use Queueable;
    use ProcessesImportRowOutcomes;
    use ResolvesImportRowsFromTask;
    use RunsBackgroundTaskOnce;

    public int $timeout = 3600;

    public function __construct(
        public string $taskId,
    ) {}

    public function handle(
        BackgroundTaskService $tasks,
        ProductCatalogScopeService $catalogScope,
        UserAccessService $access,
        ProductAttributeService $productAttributes,
    ): void {
        $task = BackgroundTask::query()->find($this->taskId);
        if ($this->shouldSkipBackgroundTask($task) || ! $tasks->markRunning($task)) {
            return;
        }

        try {
            $user = User::query()->find($task->user_id);
            if ($user === null) {
                throw new \RuntimeException('User not found for product import task.');
            }

            $rows = $this->importRowsFromTask($task);
            if ($rows === []) {
                throw new \RuntimeException('No product rows supplied for import.');
            }

            $organizationId = $this->importOrganizationId($task, $user);
            $organization = Organization::query()->findOrFail($organizationId);
            $styles = app(ProductStyleCatalogueService::class);
            $styleSizeCatalogue = $styles->isStyleSizeMode($organization);
            if ($styleSizeCatalogue) {
                $rows = $this->expandStyleSizeRows($rows);
                $sizeLabels = [];
                foreach ($rows as $row) {
                    if (! is_array($row)) {
                        continue;
                    }
                    $size = trim((string) ($row['size_label'] ?? $row['size'] ?? $row['Size'] ?? ''));
                    if ($size !== '') {
                        $sizeLabels[] = $size;
                    }
                }
                $styles->ensureSizeOptions($organization, $sizeLabels, $user);
            }
            $hospitality = IndustryRegistry::industryForProfile(
                (string) ($organization->deployment_profile ?? ''),
            ) === 'hospitality';
            $salesSettings = is_array($organization->module_settings['sales'] ?? null)
                ? $organization->module_settings['sales']
                : [];
            $intermediaryPriceEnabled = ! $hospitality
                && filter_var(
                    $salesSettings['sales_rep_stock_enabled'] ?? false,
                    FILTER_VALIDATE_BOOLEAN,
                );
            $adminSettings = is_array($organization->module_settings['admin'] ?? null)
                ? $organization->module_settings['admin']
                : [];
            $inventorySettings = is_array($organization->module_settings['inventory'] ?? null)
                ? $organization->module_settings['inventory']
                : [];
            $orgTracksBatches = filter_var(
                $inventorySettings['enable_receive_batch_tracking'] ?? false,
                FILTER_VALIDATE_BOOLEAN,
            );
            $allowDuplicateProductNames = (bool) ($adminSettings['allow_duplicate_product_names'] ?? false);
            $created = 0;
            $skipped = 0;
            $failures = [];
            $total = count($rows);
            $seenCodes = [];
            $seenNames = [];
            $seenStyleSizes = [];
            $styleCodeByName = [];
            $attributeDefinitionsByBranch = [];

            foreach ($rows as $index => $row) {
                if (($index + 1) % 5 === 0) {
                    $tasks->assertNotCancelled($task);
                }

                if (! is_array($row)) {
                    continue;
                }

                try {
                    if (! $this->canSetProductCost($user) && $this->rowHasCostPrice($row)) {
                        throw new \InvalidArgumentException(
                            'Importing product cost prices requires the product cost price permission.',
                        );
                    }

                    $body = $this->normalizeRow(
                        $row,
                        $organizationId,
                        $hospitality,
                        $styleSizeCatalogue,
                        $intermediaryPriceEnabled,
                    );
                    if (! $body['product_name'] || ! $body['subcategory_id'] || ! $body['unit_id']) {
                        throw new \InvalidArgumentException($this->missingRequiredFieldsMessage($body, $row));
                    }
                    if ($styleSizeCatalogue && trim((string) ($body['size_label'] ?? '')) === '') {
                        throw new \InvalidArgumentException(
                            'Size is required for style & size catalogue imports (column: Size).'
                        );
                    }

                    $body = $this->applyCatalogScope($body, $row, $user, $organizationId, $catalogScope, $access);
                    $catalogBranchId = isset($body['branch_id']) ? (int) $body['branch_id'] : null;
                    if ($catalogBranchId !== null && $catalogBranchId <= 0) {
                        $catalogBranchId = null;
                        $body['branch_id'] = null;
                    }
                    if ($catalogBranchId !== null) {
                        $branchDefinitions = $attributeDefinitionsByBranch[$catalogBranchId]
                            ??= $productAttributes->definitions($organizationId, $catalogBranchId);
                        $extraAttributes = $productAttributes->mergeProductValues(
                            $organizationId,
                            $catalogBranchId,
                            is_array($body['extra_attributes'] ?? null) ? $body['extra_attributes'] : [],
                            allDefinitions: $branchDefinitions,
                        );
                        if ($extraAttributes !== [] || array_key_exists('extra_attributes', $body)) {
                            $body['extra_attributes'] = $extraAttributes;
                        }
                    }

                    if ($styleSizeCatalogue) {
                        $body = $this->applyStyleSizeFields($body, $row, $organizationId, $styles, $styleCodeByName);
                    }

                    $codeKey = strtolower(trim((string) ($body['product_code'] ?? '')));
                    $nameKey = strtolower(trim((string) $body['product_name']));
                    $sizeKey = strtolower(trim((string) ($body['size_label'] ?? '')));
                    $styleKey = strtolower(trim((string) ($body['style_code'] ?? '')));
                    $nameScopeKey = $styleSizeCatalogue
                        ? $nameKey.'|'.$sizeKey.'|'.($catalogBranchId ?? 'org')
                        : $nameKey.'|'.($catalogBranchId ?? 'org');
                    $styleSizeScopeKey = $styleKey !== '' && $sizeKey !== ''
                        ? $styleKey.'|'.$sizeKey.'|'.($catalogBranchId ?? 'org')
                        : null;

                    if ($codeKey !== '' && isset($seenCodes[$codeKey])) {
                        $skipped++;

                        continue;
                    }
                    if ($styleSizeScopeKey !== null && isset($seenStyleSizes[$styleSizeScopeKey])) {
                        $skipped++;

                        continue;
                    }
                    if (! $allowDuplicateProductNames && isset($seenNames[$nameScopeKey])) {
                        $skipped++;

                        continue;
                    }

                    if ($this->productAlreadyExists(
                        $organizationId,
                        $codeKey,
                        $nameKey,
                        $catalogBranchId,
                        $allowDuplicateProductNames,
                        $styleSizeCatalogue ? $styleKey : null,
                        $styleSizeCatalogue ? $sizeKey : null,
                    )) {
                        if ($codeKey !== '') {
                            $seenCodes[$codeKey] = true;
                        }
                        if ($styleSizeScopeKey !== null) {
                            $seenStyleSizes[$styleSizeScopeKey] = true;
                        }
                        if (! $allowDuplicateProductNames) {
                            $seenNames[$nameScopeKey] = true;
                        }
                        $skipped++;

                        continue;
                    }

                    if ($codeKey === '') {
                        $body['product_code'] = $styleSizeCatalogue && ! empty($body['style_code']) && ! empty($body['size_label'])
                            ? $styles->skuForSize((string) $body['style_code'], (string) $body['size_label'])
                            : Product::generateNextProductCode($organizationId);
                        $codeKey = strtolower(trim((string) $body['product_code']));
                        if (
                            Product::withTrashed()
                                ->where('organization_id', $organizationId)
                                ->whereRaw('LOWER(TRIM(product_code)) = ?', [$codeKey])
                                ->exists()
                        ) {
                            $body['product_code'] = Product::generateNextProductCode($organizationId);
                            $codeKey = strtolower(trim((string) $body['product_code']));
                        }
                    }

                    $body['organization_id'] = $organizationId;
                    $body['created_by'] = (int) $user->id;
                    if ($styleSizeCatalogue && ! array_key_exists('manage_stock', $body)) {
                        $body['manage_stock'] = true;
                    }

                    unset($body['stock_in_shop'], $body['stock_in_store'], $body['batch_no'], $body['expiry_date']);
                    $openingShop = (float) ($row['stock_in_shop'] ?? $row['outlet_stock'] ?? $row['quantity'] ?? 0);
                    $openingStore = (float) ($row['stock_in_store'] ?? $row['storeroom_stock'] ?? 0);
                    $openingBranchId = $this->resolveOpeningBranchId($row, $user, $organizationId, $access, $catalogBranchId);
                    $opening = $this->openingStockPayload(
                        $row,
                        $body,
                        $openingBranchId,
                        $openingShop,
                        $openingStore,
                        $orgTracksBatches,
                    );

                    $product = Product::create($body);
                    if ($opening !== null) {
                        app(OpeningStockService::class)->applyOnProductCreate(
                            $user,
                            $product->product_code,
                            (int) $product->id,
                            $opening,
                        );
                    }
                    if ($codeKey !== '') {
                        $seenCodes[$codeKey] = true;
                    }
                    if ($styleSizeScopeKey !== null) {
                        $seenStyleSizes[$styleSizeScopeKey] = true;
                    }
                    if (! $allowDuplicateProductNames) {
                        $seenNames[$nameScopeKey] = true;
                    }
                    $created++;
                } catch (\Throwable $e) {
                    if ($this->shouldSkipDuplicateImport($e)) {
                        $skipped++;

                        continue;
                    }

                    $failures[] = [
                        'row' => $index + 1,
                        'code' => $row['product_code'] ?? $row['product_name'] ?? null,
                        'message' => $e->getMessage(),
                    ];
                }

                $this->reportImportLoopProgress($tasks, $task, $index, $total);
            }

            $this->completeImportTask($tasks, $task, $this->buildImportResult($created, $skipped, $failures));
        } catch (\Throwable $e) {
            $this->failImportTask($tasks, $task, $e, 'ImportProductsJob');
        }
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    protected function applyCatalogScope(
        array $body,
        array $row,
        User $user,
        int $organizationId,
        ProductCatalogScopeService $catalogScope,
        UserAccessService $access,
    ): array {
        $catalogScopeValue = strtolower(trim((string) ($row['catalog_scope'] ?? '')));
        $rowBranchId = (int) ($row['branch_id'] ?? 0);
        $limitedBranch = $access->branchId($user);

        if ($limitedBranch !== null) {
            $catalogScopeValue = 'branch';
            $rowBranchId = $limitedBranch;
        } elseif ($rowBranchId > 0 && $catalogScopeValue === '') {
            $catalogScopeValue = 'branch';
        } elseif ($catalogScopeValue === '') {
            $catalogScopeValue = 'branch';
        }

        $scoped = $catalogScope->normalizeWriteData($user, [
            'organization_id' => $organizationId,
            'catalog_scope' => $catalogScopeValue,
            'branch_id' => $rowBranchId > 0 ? $rowBranchId : null,
        ]);

        $body['branch_id'] = $scoped['branch_id'] ?? null;

        return $body;
    }

    /** @param array<string, mixed> $row */
    private function rowHasCostPrice(array $row): bool
    {
        foreach (['last_cost_price', 'cost_price', 'purchase_price', 'cost'] as $key) {
            if (
                array_key_exists($key, $row)
                && $row[$key] !== null
                && (! is_string($row[$key]) || trim($row[$key]) !== '')
            ) {
                return true;
            }
        }

        return false;
    }

    private function canSetProductCost(User $user): bool
    {
        return (bool) $user->is_admin
            || (bool) $user->is_super_admin
            || app(UserPermissionService::class)
                ->hasPermission($user, 'catalogue.cost_price.view');
    }

    protected function productAlreadyExists(
        int $organizationId,
        string $codeKey,
        string $nameKey,
        ?int $catalogBranchId,
        bool $allowDuplicateProductNames = false,
        ?string $styleKey = null,
        ?string $sizeKey = null,
    ): bool {
        if ($codeKey !== '') {
            $byCode = Product::withTrashed()
                ->where('organization_id', $organizationId)
                ->whereRaw('LOWER(TRIM(product_code)) = ?', [$codeKey])
                ->exists();
            if ($byCode) {
                return true;
            }
        }

        if ($styleKey && $sizeKey) {
            $byStyleSize = Product::query()
                ->where('organization_id', $organizationId)
                ->whereRaw('LOWER(TRIM(style_code)) = ?', [$styleKey])
                ->whereRaw('LOWER(TRIM(size_label)) = ?', [$sizeKey]);
            if ($catalogBranchId !== null) {
                $byStyleSize->where(function ($query) use ($catalogBranchId) {
                    $query->whereNull('branch_id')
                        ->orWhere('branch_id', $catalogBranchId);
                });
            }
            if ($byStyleSize->exists()) {
                return true;
            }
        }

        if ($allowDuplicateProductNames || $nameKey === '') {
            return false;
        }

        // Style & size: same product name may repeat across sizes — only block same name+size.
        if ($sizeKey) {
            $byNameSize = Product::query()
                ->where('organization_id', $organizationId)
                ->whereRaw('LOWER(TRIM(product_name)) = ?', [$nameKey])
                ->whereRaw('LOWER(TRIM(size_label)) = ?', [$sizeKey]);
            if ($catalogBranchId !== null) {
                $byNameSize->where(function ($query) use ($catalogBranchId) {
                    $query->whereNull('branch_id')
                        ->orWhere('branch_id', $catalogBranchId);
                });
            }

            return $byNameSize->exists();
        }

        $byName = Product::query()
            ->where('organization_id', $organizationId)
            ->whereRaw('LOWER(TRIM(product_name)) = ?', [$nameKey]);

        if ($catalogBranchId !== null) {
            // Branch catalog: skip if org-wide or same-branch product already uses this name.
            $byName->where(function ($query) use ($catalogBranchId) {
                $query->whereNull('branch_id')
                    ->orWhere('branch_id', $catalogBranchId);
            });
        }

        return $byName->exists();
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $row
     * @param  array<string, string>  $styleCodeByName
     * @return array<string, mixed>
     */
    protected function applyStyleSizeFields(
        array $body,
        array $row,
        int $organizationId,
        ProductStyleCatalogueService $styles,
        array &$styleCodeByName,
    ): array {
        $size = trim((string) ($body['size_label'] ?? ''));
        $name = trim((string) ($body['product_name'] ?? ''));
        $nameKey = strtolower($name);

        $styleCode = strtoupper(trim((string) ($body['style_code'] ?? '')));
        if ($styleCode === '') {
            if (isset($styleCodeByName[$nameKey])) {
                $styleCode = $styleCodeByName[$nameKey];
            } else {
                $existing = Product::query()
                    ->where('organization_id', $organizationId)
                    ->whereRaw('LOWER(TRIM(product_name)) = ?', [$nameKey])
                    ->whereNotNull('style_code')
                    ->where('style_code', '!=', '')
                    ->value('style_code');
                if (is_string($existing) && trim($existing) !== '') {
                    $styleCode = strtoupper(trim($existing));
                } else {
                    $prefix = trim((string) ($row['product_code_prefix'] ?? $row['style_prefix'] ?? ''));
                    $raw = preg_replace('/[^A-Z0-9]+/', '', strtoupper($prefix !== '' ? $prefix : $name)) ?: 'STYLE';
                    $base = substr($raw, 0, 12);
                    $candidate = $base;
                    $n = 1;
                    while (
                        Product::query()
                            ->where('organization_id', $organizationId)
                            ->where('style_code', $candidate)
                            ->whereRaw('LOWER(TRIM(product_name)) != ?', [$nameKey])
                            ->exists()
                    ) {
                        $n++;
                        $candidate = substr($base, 0, 10).$n;
                    }
                    $styleCode = $candidate;
                }
                $styleCodeByName[$nameKey] = $styleCode;
            }
        } else {
            $styleCodeByName[$nameKey] = $styleCode;
        }

        $body['style_code'] = $styleCode;
        $body['size_label'] = $size;
        if (trim((string) ($body['product_code'] ?? '')) === '') {
            $skuPrefix = trim((string) ($row['size_sku_prefix'] ?? ''));
            $body['product_code'] = $styles->skuForSize(
                $skuPrefix !== '' ? $skuPrefix : $styleCode,
                $size,
            );
        }

        return $body;
    }

    /**
     * Expand delimited size cells into one import row per size.
     *
     * @param  list<mixed>  $rows
     * @return list<mixed>
     */
    protected function expandStyleSizeRows(array $rows): array
    {
        $expanded = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                $expanded[] = $row;

                continue;
            }

            $rawSize = (string) ($row['size_label'] ?? $row['size'] ?? $row['Size'] ?? '');
            $parts = preg_split('/[,;|]/u', $rawSize) ?: [$rawSize];
            $sizes = [];
            foreach ($parts as $part) {
                $size = trim($part);
                $key = strtoupper($size);
                if ($size !== '' && ! isset($sizes[$key])) {
                    $sizes[$key] = $size;
                }
            }

            if (count($sizes) < 2) {
                if ($sizes !== []) {
                    $row['size_label'] = reset($sizes);
                }
                $expanded[] = $row;

                continue;
            }

            $productCode = trim((string) ($row['product_code'] ?? ''));
            foreach ($sizes as $size) {
                $sizeRow = $row;
                $sizeRow['size_label'] = $size;
                if ($productCode !== '') {
                    $sizeRow['product_code'] = '';
                    $sizeRow['product_code_prefix'] ??= $productCode;
                    $sizeRow['size_sku_prefix'] = $productCode;
                }
                $expanded[] = $sizeRow;
            }
        }

        return $expanded;
    }

    /** @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    protected function normalizeRow(
        array $row,
        int $organizationId,
        bool $hospitality = false,
        bool $styleSizeCatalogue = false,
        bool $intermediaryPriceEnabled = false,
    ): array {
        $body = [
            'product_code' => trim((string) ($row['product_code'] ?? '')),
            'product_name' => trim((string) ($row['product_name'] ?? '')),
            'subcategory_id' => (int) ($row['subcategory_id'] ?? 0),
            'unit_id' => (int) ($row['unit_id'] ?? 0),
            'unit_price' => (float) ($row['unit_price'] ?? 0),
        ];
        $extraAttributes = is_array($row['extra_attributes'] ?? null)
            ? $row['extra_attributes']
            : [];
        foreach ($row as $key => $value) {
            if (! is_string($key) || ! str_starts_with($key, 'extra_attribute__')) {
                continue;
            }
            $attributeKey = substr($key, strlen('extra_attribute__'));
            if ($attributeKey !== '' && $value !== null && $value !== '') {
                $extraAttributes[$attributeKey] = $value;
            }
        }
        if ($extraAttributes !== []) {
            $body['extra_attributes'] = $extraAttributes;
        }

        if ($styleSizeCatalogue) {
            $size = trim((string) (
                $row['size_label']
                ?? $row['size']
                ?? $row['Size']
                ?? ''
            ));
            $body['size_label'] = $size;
            $styleCode = trim((string) ($row['style_code'] ?? $row['style'] ?? ''));
            if ($styleCode !== '') {
                $body['style_code'] = strtoupper($styleCode);
            }
        }

        $this->resolveForeignKeys($body, $row, $organizationId);

        $optional = [
            'last_cost_price',
            'reorder_point',
            'vat_id',
        ];
        if (! $hospitality) {
            array_push(
                $optional,
                'discount_type',
                'discount_percentage',
                'discount_value',
                'product_weight',
                'supplier_id',
            );
        }
        foreach ($optional as $key) {
            if (array_key_exists($key, $row) && $row[$key] !== '' && $row[$key] !== null) {
                $body[$key] = $row[$key];
            }
        }

        $intermediaryPrice = $row['intermediary_wholesale_price'] ?? null;
        if ($intermediaryPriceEnabled && $intermediaryPrice !== '' && $intermediaryPrice !== null) {
            if (! is_numeric($intermediaryPrice) || (float) $intermediaryPrice < 0) {
                throw new \InvalidArgumentException('Intermediary price must be a non-negative number.');
            }
            $body['intermediary_wholesale_price'] = (float) $intermediaryPrice;
        }

        if ($hospitality) {
            $body['sell_on_retail'] = false;
            $bar = $this->parseImportFlag($row['sell_on_bar'] ?? null);
            $hotel = $this->parseImportFlag($row['sell_on_hotel'] ?? null);
            $body['sell_on_bar'] = $bar ?? true;
            $body['sell_on_hotel'] = $hotel ?? true;
        } else {
            $sell = $this->parseImportFlag($row['sell_on_retail'] ?? null);
            if ($sell !== null) {
                $body['sell_on_retail'] = $sell;
            }
            foreach (['sell_on_bar', 'sell_on_hotel'] as $channelKey) {
                $channel = $this->parseImportFlag($row[$channelKey] ?? null);
                if ($channel !== null) {
                    $body[$channelKey] = $channel;
                }
            }
        }

        $trackBatch = $this->parseImportFlag(
            $row['track_batch_expiry'] ?? $row['track_batch'] ?? $row['batch_tracking'] ?? null,
        );
        if ($trackBatch !== null) {
            $body['track_batch_expiry'] = $trackBatch;
        }

        return $body;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $body
     * @return array{branch_id: int, shop_quantity: float, store_quantity: float, batch_no?: string, expiry_date?: string}|null
     */
    protected function openingStockPayload(
        array $row,
        array $body,
        int $openingBranchId,
        float $openingShop,
        float $openingStore,
        bool $orgTracksBatches,
    ): ?array {
        if ($openingBranchId <= 0 || ($openingShop <= 0 && $openingStore <= 0)) {
            return null;
        }

        $opening = [
            'branch_id' => $openingBranchId,
            'shop_quantity' => $openingShop,
            'store_quantity' => $openingStore,
        ];
        $productTracksBatches = array_key_exists('track_batch_expiry', $body)
            ? (bool) $body['track_batch_expiry']
            : true;
        if (! $orgTracksBatches || ! $productTracksBatches) {
            return $opening;
        }

        $batchNo = trim((string) (
            $row['batch_no']
            ?? $row['batch_number']
            ?? $row['lot_number']
            ?? $row['batch']
            ?? $row['lot']
            ?? ''
        ));
        $expiryDate = $this->parseImportExpiryDate(
            $row['expiry_date'] ?? $row['expiry'] ?? $row['batch_expiry'] ?? $row['expires_on'] ?? null,
        );
        if ($batchNo === '') {
            throw new \InvalidArgumentException(
                'Batch number is required for opening stock when batch tracking is enabled.',
            );
        }
        if ($expiryDate === null) {
            throw new \InvalidArgumentException(
                'Expiry date is required for opening stock when batch tracking is enabled.',
            );
        }

        $opening['batch_no'] = $batchNo;
        $opening['expiry_date'] = $expiryDate;

        return $opening;
    }

    protected function parseImportExpiryDate(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $raw = trim((string) $value);
        if ($raw === '') {
            return null;
        }

        if (preg_match('/^(\d{4}-\d{2}-\d{2})(?:[T\s].*)?$/', $raw, $matches) === 1) {
            return $matches[1];
        }

        if (is_numeric($raw) && (float) $raw > 20000 && (float) $raw < 80000) {
            $unix = ((int) round((float) $raw) - 25569) * 86400;

            return gmdate('Y-m-d', $unix);
        }

        foreach (['d/m/Y', 'd-m-Y', 'j/n/Y', 'j-n-Y'] as $format) {
            $parsed = \DateTimeImmutable::createFromFormat('!'.$format, $raw);
            if ($parsed instanceof \DateTimeImmutable && $parsed->format($format) === $raw) {
                return $parsed->format('Y-m-d');
            }
        }

        try {
            return \Carbon\Carbon::parse($raw)->format('Y-m-d');
        } catch (\Throwable) {
            throw new \InvalidArgumentException('Expiry date must be a valid date (YYYY-MM-DD).');
        }
    }

    protected function parseImportFlag(mixed $value): ?bool
    {
        $flag = strtolower(trim((string) ($value ?? '')));
        if (in_array($flag, ['true', '1', 'yes'], true)) {
            return true;
        }
        if (in_array($flag, ['false', '0', 'no'], true)) {
            return false;
        }

        return null;
    }

    /** @param  array<string, mixed>  $row */
    protected function resolveOpeningBranchId(
        array $row,
        User $user,
        int $organizationId,
        UserAccessService $access,
        ?int $catalogBranchId,
    ): int {
        $limitedBranch = $access->branchId($user);
        if ($limitedBranch !== null) {
            return $limitedBranch;
        }

        $fromRow = (int) ($row['opening_branch_id'] ?? $row['branch_id'] ?? 0);
        if ($fromRow > 0) {
            $this->assertBranchInOrganization($organizationId, $fromRow);

            return $fromRow;
        }

        if ($catalogBranchId !== null && $catalogBranchId > 0) {
            return $catalogBranchId;
        }

        if ($user->branch_id) {
            $branchId = (int) $user->branch_id;
            $this->assertBranchInOrganization($organizationId, $branchId);

            return $branchId;
        }

        return (int) (Branch::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->orderByRaw("CASE WHEN branch_code = 'HQ' THEN 0 ELSE 1 END")
            ->orderBy('id')
            ->value('id') ?? 0);
    }

    protected function assertBranchInOrganization(int $organizationId, int $branchId): void
    {
        $exists = Branch::query()
            ->where('organization_id', $organizationId)
            ->where('id', $branchId)
            ->exists();

        if (! $exists) {
            throw new \InvalidArgumentException('branch_id does not belong to this organization.');
        }
    }

    /** @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $row
     */
    protected function resolveForeignKeys(array &$body, array $row, int $organizationId): void
    {
        if ((int) ($body['subcategory_id'] ?? 0) <= 0) {
            $subcategoryNames = $this->catalogNameCandidates((string) ($row['subcategory_name'] ?? ''));
            $categoryNames = $this->catalogNameCandidates((string) ($row['category_name'] ?? ''));
            if ($subcategoryNames !== []) {
                $query = SubCategory::query()
                    ->where('organization_id', $organizationId)
                    ->where(function ($q) use ($subcategoryNames) {
                        foreach ($subcategoryNames as $name) {
                            $q->orWhereRaw('LOWER(TRIM(subcategory_name)) = ?', [strtolower($name)]);
                        }
                    });

                if ($categoryNames !== []) {
                    $query->whereHas('category', fn ($q) => $q
                        ->where('organization_id', $organizationId)
                        ->where(function ($catQuery) use ($categoryNames) {
                            foreach ($categoryNames as $name) {
                                $catQuery->orWhereRaw('LOWER(TRIM(category_name)) = ?', [strtolower($name)]);
                            }
                        }));
                }

                $subcategory = $query->first();
                if ($subcategory !== null) {
                    $body['subcategory_id'] = (int) $subcategory->id;
                }
            }
        }

        if ((int) ($body['unit_id'] ?? 0) <= 0) {
            $measureNames = $this->unitNameCandidates((string) ($row['measure_name'] ?? ''));
            if ($measureNames !== []) {
                $uom = Uom::query()
                    ->where('organization_id', $organizationId)
                    ->where(function ($q) use ($measureNames) {
                        foreach ($measureNames as $name) {
                            $q->orWhereRaw('LOWER(TRIM(measure_name)) = ?', [strtolower($name)])
                                ->orWhereRaw('LOWER(TRIM(full_name)) = ?', [strtolower($name)]);
                        }
                    })
                    ->first();
                if ($uom !== null) {
                    $body['unit_id'] = (int) $uom->id;
                }
            }
        }

        if (empty($body['vat_id'])) {
            $vatCode = trim((string) ($row['vat_code'] ?? ''));
            if ($vatCode !== '') {
                $vat = Vat::query()
                    ->where('organization_id', $organizationId)
                    ->where('vat_code', $vatCode)
                    ->first();
                if ($vat !== null) {
                    $body['vat_id'] = (int) $vat->id;
                }
            }
        }

        if (empty($body['vat_id'])) {
            $defaultVatId = Vat::query()
                ->where('organization_id', $organizationId)
                ->where('is_active', true)
                ->orderBy('id')
                ->value('id');
            if ($defaultVatId) {
                $body['vat_id'] = (int) $defaultVatId;
            }
        }

        if (empty($body['supplier_id'])) {
            $supplierName = trim((string) ($row['supplier_name'] ?? ''));
            if ($supplierName !== '') {
                $supplier = Supplier::query()
                    ->where('organization_id', $organizationId)
                    ->where('supplier_name', $supplierName)
                    ->first();
                if ($supplier !== null) {
                    $body['supplier_id'] = (int) $supplier->id;
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $row
     */
    protected function missingRequiredFieldsMessage(array $body, array $row): string
    {
        $parts = [];
        if (trim((string) ($body['product_name'] ?? '')) === '') {
            $parts[] = 'product_name is empty';
        }
        if (array_key_exists('size_label', $body) && trim((string) ($body['size_label'] ?? '')) === '') {
            $parts[] = 'size is empty (required for style & size catalogue)';
        }
        if ((int) ($body['subcategory_id'] ?? 0) <= 0) {
            $sub = trim((string) ($row['subcategory_name'] ?? ''));
            $cat = trim((string) ($row['category_name'] ?? ''));
            $parts[] = $sub === ''
                ? 'subcategory (id or name) is missing'
                : 'subcategory "'.$sub.'"'.($cat !== '' ? ' in category "'.$cat.'"' : '').' was not found — import categories/subcategories first, or remove the trailing "nn" leftover from the old dump';
        }
        if ((int) ($body['unit_id'] ?? 0) <= 0) {
            $unit = trim((string) ($row['measure_name'] ?? ''));
            $parts[] = $unit === ''
                ? 'unit (id or measure_name) is missing'
                : 'serving unit "'.$unit.'" was not found — use a Unit from Serving units (e.g. Piece)';
        }

        return $parts !== []
            ? implode('; ', $parts)
            : 'Missing required fields: product_name, subcategory (id or name), and unit (id or measure_name).';
    }

    /** @return list<string> */
    protected function catalogNameCandidates(string $raw): array
    {
        $names = [];
        $current = trim(preg_replace('/\s+/', ' ', $raw) ?? '');
        if ($current === '') {
            return [];
        }
        $names[] = $current;
        $stripped = $this->stripLegacyNewlineSuffix($current);
        if ($stripped !== '' && strcasecmp($stripped, $current) !== 0) {
            $names[] = $stripped;
        }

        return array_values(array_unique($names));
    }

    /** @return list<string> */
    protected function unitNameCandidates(string $raw): array
    {
        $current = trim(preg_replace('/\s+/', ' ', $raw) ?? '');
        if ($current === '') {
            return [];
        }
        $names = [$current];
        $compact = strtolower(preg_replace('/[^a-z0-9]+/i', '', $current) ?? '');
        if (in_array($compact, ['piece', 'pieces', 'pcs', 'pc', '1x1pc'], true)) {
            array_push($names, 'Piece', 'Pieces', 'PIECE', 'PIECES', 'PIECE(S)');
        }

        return array_values(array_unique($names));
    }

    protected function stripLegacyNewlineSuffix(string $name): string
    {
        $text = trim($name);
        if ($text === '') {
            return '';
        }
        if (preg_match('/nn$/i', $text) && ! preg_match('/inn$/i', $text)) {
            return rtrim(substr($text, 0, -2));
        }

        return $text;
    }
}
