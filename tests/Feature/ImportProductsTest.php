<?php

namespace Tests\Feature;

use App\Jobs\ImportProductsJob;
use App\Models\BackgroundTask;
use App\Models\Branch;
use App\Models\Category;
use App\Models\CurrentStock;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductAttributeDefinition;
use App\Models\StockReceipt;
use App\Models\ProductSize;
use App\Models\SubCategory;
use App\Models\Uom;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class ImportProductsTest extends TestCase
{
    use RefreshesErpDatabase;

    public function test_product_import_rejects_cost_prices_without_permission(): void
    {
        $user = User::query()->where('username', 'admin')->firstOrFail();
        $user->forceFill([
            'is_admin' => false,
            'is_super_admin' => false,
        ])->save();
        $organizationId = (int) $user->organization_id;
        [, $subcategory, $uom] = $this->catalogFixtures($organizationId);

        $task = BackgroundTask::createPending('product_import', $organizationId, (int) $user->id, [
            'rows' => [
                [
                    'product_code' => 'COST-PRICE-IMPORT-001',
                    'product_name' => 'Unauthorized cost import',
                    'subcategory_id' => $subcategory->id,
                    'unit_id' => $uom->id,
                    'unit_price' => 100,
                    'last_cost_price' => 80,
                    'branch_id' => $user->branch_id,
                ],
            ],
        ]);

        $this->app->call([new ImportProductsJob($task->id), 'handle']);

        $task->refresh();
        $this->assertSame(0, $task->result['created'] ?? null);
        $this->assertSame(1, $task->result['failed'] ?? null);
        $this->assertStringContainsString(
            'product cost price permission',
            $task->result['failures'][0]['message'] ?? '',
        );
        $this->assertDatabaseMissing('products', [
            'organization_id' => $organizationId,
            'product_code' => 'COST-PRICE-IMPORT-001',
        ]);
    }

    public function test_product_import_persists_branch_custom_fields_and_rejects_missing_required_values(): void
    {
        $admin = User::query()->where('username', 'admin')->firstOrFail();
        $organizationId = (int) $admin->organization_id;
        [, $subcategory, $uom] = $this->catalogFixtures($organizationId);
        ProductAttributeDefinition::query()->create([
            'organization_id' => $organizationId,
            'branch_id' => $admin->branch_id,
            'attribute_key' => 'pv',
            'label' => 'PV',
            'value_type' => 'number',
            'enabled' => true,
            'is_required' => true,
            'sort_order' => 0,
        ]);

        $task = BackgroundTask::createPending('product_import', $organizationId, (int) $admin->id, [
            'rows' => [
                [
                    'product_code' => 'CUSTOM-ATTRIBUTE-IMPORT-001',
                    'product_name' => 'Imported custom field product',
                    'subcategory_id' => $subcategory->id,
                    'unit_id' => $uom->id,
                    'unit_price' => 100,
                    'branch_id' => $admin->branch_id,
                    'extra_attribute__pv' => '120.5',
                ],
                [
                    'product_code' => 'CUSTOM-ATTRIBUTE-IMPORT-002',
                    'product_name' => 'Missing required custom field',
                    'subcategory_id' => $subcategory->id,
                    'unit_id' => $uom->id,
                    'unit_price' => 100,
                    'branch_id' => $admin->branch_id,
                ],
            ],
        ]);

        $this->app->call([new ImportProductsJob($task->id), 'handle']);

        $task->refresh();
        $this->assertSame('completed', $task->status);
        $this->assertSame(1, $task->result['created'] ?? null);
        $this->assertSame(1, $task->result['failed'] ?? null);
        $product = Product::query()
            ->where('organization_id', $organizationId)
            ->where('product_code', 'CUSTOM-ATTRIBUTE-IMPORT-001')
            ->firstOrFail();
        $this->assertSame(['pv' => '120.5'], $product->extra_attributes);
        $this->assertStringContainsString(
            'This product field is required.',
            $task->result['failures'][0]['message'] ?? '',
        );
    }

    public function test_product_import_persists_intermediary_price_for_mobile_catalog(): void
    {
        $admin = User::query()->where('username', 'admin')->firstOrFail();
        $organizationId = (int) $admin->organization_id;
        [$category, $subcategory, $uom] = $this->catalogFixtures($organizationId);
        $organization = Organization::query()->findOrFail($organizationId);
        $settings = $organization->module_settings ?? [];
        $settings['sales']['sales_rep_stock_enabled'] = true;
        $organization->update(['module_settings' => $settings]);

        $task = BackgroundTask::createPending('product_import', $organizationId, (int) $admin->id, [
            'rows' => [
                [
                    'product_code' => 'INTERMEDIARY-IMPORT-001',
                    'product_name' => 'Imported Intermediary Product',
                    'subcategory_id' => $subcategory->id,
                    'unit_id' => $uom->id,
                    'category_name' => $category->category_name,
                    'unit_price' => 80,
                    'intermediary_wholesale_price' => 63.5,
                    'branch_id' => $admin->branch_id,
                ],
            ],
        ]);

        $this->app->call([new ImportProductsJob($task->id), 'handle']);

        $task->refresh();
        $this->assertSame('completed', $task->status);
        $this->assertSame(1, $task->result['created'] ?? null);
        $product = Product::query()
            ->where('organization_id', $organizationId)
            ->where('product_code', 'INTERMEDIARY-IMPORT-001')
            ->firstOrFail();
        $this->assertSame(63.5, (float) $product->intermediary_wholesale_price);

        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/products?'.http_build_query([
            'product_codes' => $product->product_code,
            'branch_id' => $admin->branch_id,
            'fields' => 'lean',
            'per_page' => 1,
        ]))
            ->assertOk()
            ->assertJsonPath('data.0.intermediary_wholesale_price', 63.5);
    }

    public function test_product_import_resolves_subcategory_by_category_and_name(): void
    {
        $admin = User::query()->where('username', 'admin')->firstOrFail();
        $organizationId = (int) $admin->organization_id;
        [$category, $subcategory, $uom] = $this->catalogFixtures($organizationId);

        $task = BackgroundTask::createPending('product_import', $organizationId, (int) $admin->id, [
            'rows' => [
                [
                    'product_code' => 'TEST-IMPORT-001',
                    'product_name' => 'Imported Product',
                    'category_name' => $category->category_name,
                    'subcategory_name' => $subcategory->subcategory_name,
                    'measure_name' => $uom->full_name,
                    'unit_price' => 100,
                ],
            ],
        ]);

        $this->app->call([new ImportProductsJob($task->id), 'handle']);

        $task->refresh();
        $this->assertSame('completed', $task->status);
        $this->assertSame(1, $task->result['created'] ?? null);
        $this->assertSame(0, $task->result['failed'] ?? null);

        $product = Product::query()
            ->where('organization_id', $organizationId)
            ->where('product_code', 'TEST-IMPORT-001')
            ->firstOrFail();

        $this->assertSame((int) $subcategory->id, (int) $product->subcategory_id);
        $this->assertSame((int) $uom->id, (int) $product->unit_id);
        $this->assertSame((int) $admin->branch_id, (int) $product->branch_id);
    }

    public function test_hospitality_menu_import_defaults_bar_and_hotel_channels(): void
    {
        $admin = User::query()->where('username', 'admin')->firstOrFail();
        $organizationId = (int) $admin->organization_id;
        [$category, $subcategory, $uom] = $this->catalogFixtures($organizationId);
        $org = Organization::query()->findOrFail($organizationId);
        $originalProfile = $org->deployment_profile;
        $org->forceFill(['deployment_profile' => 'hotel_bar'])->save();

        try {
            $task = BackgroundTask::createPending('product_import', $organizationId, (int) $admin->id, [
                'rows' => [
                    [
                        'product_code' => 'MENU-IMPORT-001',
                        'product_name' => 'Imported Club Soda',
                        'category_name' => $category->category_name,
                        'subcategory_name' => $subcategory->subcategory_name,
                        'measure_name' => $uom->full_name,
                        'unit_price' => 150,
                        'outlet_stock' => 12,
                        'storeroom_stock' => 24,
                    ],
                ],
            ]);

            $this->app->call([new ImportProductsJob($task->id), 'handle']);

            $task->refresh();
            $this->assertSame('completed', $task->status);
            $this->assertSame(1, $task->result['created'] ?? null);

            $product = Product::query()
                ->where('organization_id', $organizationId)
                ->where('product_code', 'MENU-IMPORT-001')
                ->firstOrFail();

            $this->assertFalse((bool) $product->sell_on_retail);
            $this->assertTrue((bool) $product->sell_on_bar);
            $this->assertTrue((bool) $product->sell_on_hotel);
        } finally {
            $org->forceFill(['deployment_profile' => $originalProfile])->save();
        }
    }

    public function test_product_reimport_skips_existing_code_and_name_within_org(): void
    {
        $admin = User::query()->where('username', 'admin')->firstOrFail();
        $organizationId = (int) $admin->organization_id;
        [$category, $subcategory, $uom] = $this->catalogFixtures($organizationId);

        $first = BackgroundTask::createPending('product_import', $organizationId, (int) $admin->id, [
            'rows' => [
                [
                    'product_code' => 'DEDUP-CODE-1',
                    'product_name' => 'Dedup Sugar Pack',
                    'category_name' => $category->category_name,
                    'subcategory_name' => $subcategory->subcategory_name,
                    'measure_name' => $uom->full_name,
                    'unit_price' => 50,
                ],
            ],
        ]);
        $this->app->call([new ImportProductsJob($first->id), 'handle']);
        $first->refresh();
        $this->assertSame(1, $first->result['created'] ?? null);

        $second = BackgroundTask::createPending('product_import', $organizationId, (int) $admin->id, [
            'rows' => [
                [
                    'product_code' => 'DEDUP-CODE-1',
                    'product_name' => 'Dedup Sugar Pack renamed',
                    'category_name' => $category->category_name,
                    'subcategory_name' => $subcategory->subcategory_name,
                    'measure_name' => $uom->full_name,
                    'unit_price' => 55,
                ],
                [
                    'product_name' => 'Dedup Sugar Pack',
                    'category_name' => $category->category_name,
                    'subcategory_name' => $subcategory->subcategory_name,
                    'measure_name' => $uom->full_name,
                    'unit_price' => 60,
                ],
            ],
        ]);
        $this->app->call([new ImportProductsJob($second->id), 'handle']);
        $second->refresh();

        $this->assertSame('completed', $second->status);
        $this->assertSame(0, $second->result['created'] ?? null);
        $this->assertSame(2, $second->result['skipped'] ?? null);
        $this->assertSame(
            1,
            Product::query()
                ->where('organization_id', $organizationId)
                ->where('product_name', 'Dedup Sugar Pack')
                ->count(),
        );
    }

    public function test_org_setting_allows_product_imports_with_duplicate_names_but_not_codes(): void
    {
        $admin = User::query()->where('username', 'admin')->firstOrFail();
        $organizationId = (int) $admin->organization_id;
        [$category, $subcategory, $uom] = $this->catalogFixtures($organizationId);

        $existingProduct = BackgroundTask::createPending(
            'product_import',
            $organizationId,
            (int) $admin->id,
            [
                'rows' => [
                    [
                        'product_code' => 'ALLOW-DUP-EXISTING',
                        'product_name' => 'Duplicate Name Import',
                        'category_name' => $category->category_name,
                        'subcategory_name' => $subcategory->subcategory_name,
                        'measure_name' => $uom->full_name,
                        'unit_price' => 70,
                    ],
                ],
            ],
        );
        $this->app->call([new ImportProductsJob($existingProduct->id), 'handle']);

        $organization = Organization::query()->findOrFail($organizationId);
        $moduleSettings = is_array($organization->module_settings) ? $organization->module_settings : [];
        $adminSettings = is_array($moduleSettings['admin'] ?? null) ? $moduleSettings['admin'] : [];
        $moduleSettings['admin'] = [...$adminSettings, 'allow_duplicate_product_names' => true];
        $organization->forceFill(['module_settings' => $moduleSettings])->save();

        $task = BackgroundTask::createPending('product_import', $organizationId, (int) $admin->id, [
            'rows' => [
                [
                    'product_code' => 'ALLOW-DUP-NAME-1',
                    'product_name' => 'Duplicate Name Import',
                    'category_name' => $category->category_name,
                    'subcategory_name' => $subcategory->subcategory_name,
                    'measure_name' => $uom->full_name,
                    'unit_price' => 80,
                ],
                [
                    'product_code' => 'ALLOW-DUP-NAME-2',
                    'product_name' => 'Duplicate Name Import',
                    'category_name' => $category->category_name,
                    'subcategory_name' => $subcategory->subcategory_name,
                    'measure_name' => $uom->full_name,
                    'unit_price' => 90,
                ],
                [
                    'product_code' => 'ALLOW-DUP-NAME-1',
                    'product_name' => 'Different name, duplicate code',
                    'category_name' => $category->category_name,
                    'subcategory_name' => $subcategory->subcategory_name,
                    'measure_name' => $uom->full_name,
                    'unit_price' => 100,
                ],
            ],
        ]);

        $this->app->call([new ImportProductsJob($task->id), 'handle']);

        $task->refresh();
        $this->assertSame('completed', $task->status);
        $this->assertSame(2, $task->result['created'] ?? null);
        $this->assertSame(1, $task->result['skipped'] ?? null);
        $this->assertSame(
            3,
            Product::query()
                ->where('organization_id', $organizationId)
                ->where('product_name', 'Duplicate Name Import')
                ->count(),
        );
    }

    public function test_product_import_assigns_branch_scope_when_requested(): void
    {
        $admin = User::query()->where('username', 'admin')->firstOrFail();
        $organizationId = (int) $admin->organization_id;
        [$category, $subcategory, $uom] = $this->catalogFixtures($organizationId);

        $branchTwo = Branch::query()->create([
            'organization_id' => $organizationId,
            'branch_code' => 'IMP-BR2',
            'branch_name' => 'Import Branch Two',
            'branch_type' => 'retail',
            'is_active' => true,
        ]);

        $task = BackgroundTask::createPending('product_import', $organizationId, (int) $admin->id, [
            'rows' => [
                [
                    'product_code' => 'BRANCH-ONLY-1',
                    'product_name' => 'Branch Only Import Item',
                    'category_name' => $category->category_name,
                    'subcategory_name' => $subcategory->subcategory_name,
                    'measure_name' => $uom->full_name,
                    'unit_price' => 80,
                    'catalog_scope' => 'branch',
                    'branch_id' => $branchTwo->id,
                ],
            ],
        ]);

        $this->app->call([new ImportProductsJob($task->id), 'handle']);
        $task->refresh();

        $this->assertSame('completed', $task->status);
        $this->assertSame(1, $task->result['created'] ?? null);

        $product = Product::query()
            ->where('organization_id', $organizationId)
            ->where('product_code', 'BRANCH-ONLY-1')
            ->firstOrFail();

        $this->assertSame((int) $branchTwo->id, (int) $product->branch_id);
    }

    public function test_style_size_catalogue_import_creates_one_sku_per_size_with_stock(): void
    {
        $admin = User::query()->where('username', 'admin')->firstOrFail();
        $organizationId = (int) $admin->organization_id;
        [$category, $subcategory, $uom] = $this->catalogFixtures($organizationId);
        $org = Organization::query()->findOrFail($organizationId);
        $originalMode = $org->product_catalogue_mode;
        $org->forceFill(['product_catalogue_mode' => 'style_size'])->save();

        try {
            ProductSize::query()->create([
                'organization_id' => $organizationId,
                'size_label' => '24',
                'sort_order' => 10,
                'is_active' => true,
                'created_by' => $admin->id,
            ]);

            $task = BackgroundTask::createPending('product_import', $organizationId, (int) $admin->id, [
                'rows' => [
                    [
                        'product_name' => 'Fleece Jacket',
                        'size_label' => '24',
                        'style_code' => 'FLEECE',
                        'category_name' => $category->category_name,
                        'subcategory_name' => $subcategory->subcategory_name,
                        'measure_name' => $uom->full_name,
                        'unit_price' => 2500,
                        'quantity' => 4,
                        'catalog_scope' => 'branch',
                        'branch_id' => (int) $admin->branch_id,
                    ],
                    [
                        'product_name' => 'Fleece Jacket',
                        'size' => '26',
                        'style_code' => 'FLEECE',
                        'category_name' => $category->category_name,
                        'subcategory_name' => $subcategory->subcategory_name,
                        'measure_name' => $uom->full_name,
                        'unit_price' => 2500,
                        'stock_in_shop' => 5,
                        'catalog_scope' => 'branch',
                        'branch_id' => (int) $admin->branch_id,
                    ],
                    [
                        'product_name' => 'T shirts',
                        'size_label' => '4 yrs',
                        'style_code' => 'TSHIRT',
                        'category_name' => $category->category_name,
                        'subcategory_name' => $subcategory->subcategory_name,
                        'measure_name' => $uom->full_name,
                        'unit_price' => 1200,
                        'catalog_scope' => 'branch',
                        'branch_id' => (int) $admin->branch_id,
                    ],
                    [
                        'product_name' => 'Track suits',
                        'size_label' => '22, 24',
                        'style_code' => 'TRACK',
                        'category_name' => $category->category_name,
                        'subcategory_name' => $subcategory->subcategory_name,
                        'measure_name' => $uom->full_name,
                        'unit_price' => 3200,
                        'stock_in_shop' => 2,
                        'stock_in_store' => 3,
                        'catalog_scope' => 'branch',
                        'branch_id' => (int) $admin->branch_id,
                    ],
                    [
                        'product_name' => 'Fleece Jacket',
                        'size_label' => '24',
                        'style_code' => 'FLEECE',
                        'category_name' => $category->category_name,
                        'subcategory_name' => $subcategory->subcategory_name,
                        'measure_name' => $uom->full_name,
                        'unit_price' => 2500,
                        'quantity' => 9,
                        'catalog_scope' => 'branch',
                        'branch_id' => (int) $admin->branch_id,
                    ],
                    [
                        'product_name' => 'Track suits',
                        'category_name' => $category->category_name,
                        'subcategory_name' => $subcategory->subcategory_name,
                        'measure_name' => $uom->full_name,
                        'unit_price' => 3200,
                        'catalog_scope' => 'branch',
                        'branch_id' => (int) $admin->branch_id,
                    ],
                ],
            ]);

            $this->app->call([new ImportProductsJob($task->id), 'handle']);

            $task->refresh();
            $this->assertSame('completed', $task->status, json_encode($task->result));
            $this->assertSame(5, $task->result['created'] ?? null);
            $this->assertSame(1, $task->result['skipped'] ?? null);
            $this->assertSame(1, $task->result['failed'] ?? null);
            $this->assertSame(
                1,
                ProductSize::query()
                    ->where('organization_id', $organizationId)
                    ->where('size_label', '24')
                    ->count(),
            );
            $this->assertTrue(
                ProductSize::query()
                    ->where('organization_id', $organizationId)
                    ->where('size_label', '4 yrs')
                    ->where('is_active', true)
                    ->exists(),
            );
            $this->assertTrue(
                ProductSize::query()
                    ->where('organization_id', $organizationId)
                    ->where('size_label', '22')
                    ->where('is_active', true)
                    ->exists(),
            );

            $size24 = Product::query()
                ->where('organization_id', $organizationId)
                ->where('product_code', 'FLEECE-24')
                ->firstOrFail();
            $size26 = Product::query()
                ->where('organization_id', $organizationId)
                ->where('product_code', 'FLEECE-26')
                ->firstOrFail();

            $this->assertSame('Fleece Jacket', $size24->product_name);
            $this->assertSame('FLEECE', $size24->style_code);
            $this->assertSame('24', $size24->size_label);
            $this->assertTrue((bool) $size24->manage_stock);
            $this->assertSame('26', $size26->size_label);
            $this->assertSame('FLEECE', $size26->style_code);
            $this->assertSame(2500.0, (float) $size24->unit_price);
            $this->assertSame(2500.0, (float) $size26->unit_price);

            foreach (['TRACK-22', 'TRACK-24'] as $productCode) {
                $stock = CurrentStock::query()
                    ->where('product_code', $productCode)
                    ->where('branch_id', $admin->branch_id)
                    ->firstOrFail();
                $this->assertSame(2.0, (float) $stock->shop_quantity);
                $this->assertSame(3.0, (float) $stock->store_quantity);
            }

            $this->assertSame(
                2,
                Product::query()
                    ->where('organization_id', $organizationId)
                    ->where('product_name', 'Fleece Jacket')
                    ->count(),
            );
        } finally {
            $org->forceFill(['product_catalogue_mode' => $originalMode])->save();
        }
    }

    public function test_product_import_strips_legacy_nn_suffix_and_matches_piece_unit(): void
    {
        $admin = User::query()->where('username', 'admin')->firstOrFail();
        $organizationId = (int) $admin->organization_id;
        $category = Category::query()->create([
            'organization_id' => $organizationId,
            'category_name' => 'DRINKS',
            'created_by' => (int) $admin->id,
        ]);
        $subcategory = SubCategory::query()->create([
            'organization_id' => $organizationId,
            'category_id' => $category->id,
            'subcategory_name' => 'HOT DRINKS',
            'created_by' => (int) $admin->id,
        ]);
        $uom = Uom::query()
            ->where('organization_id', $organizationId)
            ->whereRaw('LOWER(TRIM(full_name)) = ?', ['piece'])
            ->first();
        if ($uom === null) {
            $uom = Uom::query()->create([
                'organization_id' => $organizationId,
                'measure_name' => 'Piece',
                'full_name' => 'Piece',
                'conversion_factor' => 1,
                'uom_type' => 'PIECE(S)',
                'uses_small_packaging' => false,
                'is_active' => true,
                'created_by' => (int) $admin->id,
            ]);
        }

        $task = BackgroundTask::createPending('product_import', $organizationId, (int) $admin->id, [
            'rows' => [
                [
                    'product_code' => 'NN-TEA-001',
                    'product_name' => 'African Tea',
                    'category_name' => 'DRINKSnn',
                    'subcategory_name' => 'HOT DRINKSnn',
                    'measure_name' => 'Piece',
                    'unit_price' => 150,
                ],
            ],
        ]);

        $this->app->call([new ImportProductsJob($task->id), 'handle']);

        $task->refresh();
        $this->assertSame('completed', $task->status, json_encode($task->result));
        $this->assertSame(1, $task->result['created'] ?? null);

        $product = Product::query()
            ->where('organization_id', $organizationId)
            ->where('product_code', 'NN-TEA-001')
            ->firstOrFail();
        $this->assertSame((int) $subcategory->id, (int) $product->subcategory_id);
        $this->assertSame((int) $uom->id, (int) $product->unit_id);
    }

    /** @return array{0: Category, 1: SubCategory, 2: Uom} */
    public function test_product_import_records_opening_stock_batch_and_expiry(): void
    {
        $admin = User::query()->where('username', 'admin')->firstOrFail();
        $organizationId = (int) $admin->organization_id;
        [, $subcategory, $uom] = $this->catalogFixtures($organizationId);
        $organization = Organization::query()->findOrFail($organizationId);
        $originalSettings = $organization->module_settings;
        $settings = is_array($originalSettings) ? $originalSettings : [];
        $settings['inventory']['enable_receive_batch_tracking'] = true;
        $organization->update(['module_settings' => $settings]);

        try {
            $task = BackgroundTask::createPending('product_import', $organizationId, (int) $admin->id, [
                'rows' => [
                    [
                        'product_code' => 'IMPORT-BATCH-001',
                        'product_name' => 'Imported batch product',
                        'subcategory_id' => $subcategory->id,
                        'unit_id' => $uom->id,
                        'unit_price' => 100,
                        'stock_in_shop' => 6,
                        'batch_no' => 'IMP-LOT-01',
                        'expiry_date' => '2027-12-31',
                        'branch_id' => $admin->branch_id,
                    ],
                    [
                        'product_code' => 'IMPORT-BATCH-MISSING',
                        'product_name' => 'Imported missing batch',
                        'subcategory_id' => $subcategory->id,
                        'unit_id' => $uom->id,
                        'unit_price' => 100,
                        'stock_in_shop' => 3,
                        'branch_id' => $admin->branch_id,
                    ],
                ],
            ]);

            $this->app->call([new ImportProductsJob($task->id), 'handle']);
            $task->refresh();

            $this->assertSame(1, $task->result['created'] ?? null);
            $this->assertSame(1, $task->result['failed'] ?? null);
            $this->assertStringContainsString(
                'Batch number is required',
                $task->result['failures'][0]['message'] ?? '',
            );
            $this->assertDatabaseHas('products', [
                'organization_id' => $organizationId,
                'product_code' => 'IMPORT-BATCH-001',
            ]);
            $this->assertDatabaseMissing('products', [
                'organization_id' => $organizationId,
                'product_code' => 'IMPORT-BATCH-MISSING',
            ]);
            $this->assertDatabaseHas('stock_receipts', [
                'product_code' => 'IMPORT-BATCH-001',
                'batch_no' => 'IMP-LOT-01',
            ]);
            $this->assertSame(
                '2027-12-31',
                StockReceipt::query()
                    ->where('product_code', 'IMPORT-BATCH-001')
                    ->where('batch_no', 'IMP-LOT-01')
                    ->firstOrFail()
                    ->expiry_date
                    ?->format('Y-m-d'),
            );
        } finally {
            $organization->update(['module_settings' => $originalSettings]);
        }
    }

    protected function catalogFixtures(int $organizationId): array
    {
        $category = Category::query()
            ->where('organization_id', $organizationId)
            ->where('category_name', 'Food & Beverage')
            ->firstOrFail();
        $subcategory = SubCategory::query()
            ->where('organization_id', $organizationId)
            ->where('subcategory_name', 'Sugar')
            ->firstOrFail();
        $uom = Uom::query()
            ->where('organization_id', $organizationId)
            ->where('full_name', 'Kilogram')
            ->firstOrFail();

        return [$category, $subcategory, $uom];
    }
}
