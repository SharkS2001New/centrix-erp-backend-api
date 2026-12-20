<?php

namespace Tests\Feature;

use App\Jobs\ImportRetailPackagesJob;
use App\Models\BackgroundTask;
use App\Models\Branch;
use App\Models\Organization;
use App\Models\PlatformSubscription;
use App\Models\Product;
use App\Models\RetailPackageSetting;
use App\Models\Uom;
use App\Models\User;
use App\Services\Sales\PosLinePricingService;
use App\Services\Sales\RetailPackageQuantityService;
use App\Services\Sales\RetailPackageSettingRepository;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class RetailPackageSettingUpsertTest extends TestCase
{
    use RefreshesErpDatabase;

    protected function enableOrgRetailPackageSelling(User $user): void
    {
        $organization = Organization::query()->findOrFail($user->organization_id);
        $moduleSettings = $organization->module_settings ?? [];
        $moduleSettings['sales'] = array_merge($moduleSettings['sales'] ?? [], [
            'enable_retail_pricing' => true,
            'enable_retail_package_selling' => true,
        ]);
        $organization->update(['module_settings' => $moduleSettings]);
    }

    public function test_retail_package_import_respects_branch_scope_and_keeps_shared_products_available(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        $organizationId = (int) $user->organization_id;
        $branch = Branch::query()
            ->where('organization_id', $organizationId)
            ->orderBy('id')
            ->firstOrFail();
        $otherBranch = Branch::query()->create([
            'organization_id' => $organizationId,
            'branch_code' => 'RPS-'.strtoupper(substr(uniqid(), -8)),
            'branch_name' => 'Other Retail Package Branch',
            'branch_type' => 'supermarket',
        ]);

        $user->forceFill([
            'is_admin' => false,
            'access_scope' => 'branch',
            'branch_id' => $branch->id,
        ])->save();
        $sharedCode = 'RPS-SHARED-'.uniqid();
        $ownBranchCode = 'RPS-OWN-BRANCH-'.uniqid();
        $otherBranchCode = 'RPS-OTHER-BRANCH-'.uniqid();
        Product::query()->create([
            'product_code' => $sharedCode,
            'product_name' => 'Organization-wide package product',
            'subcategory_id' => 1,
            'unit_id' => 1,
            'unit_price' => 100,
            'vat_id' => 1,
            'organization_id' => $organizationId,
        ]);
        $sharedProductId = Product::query()
            ->where('organization_id', $organizationId)
            ->where('product_code', $sharedCode)
            ->value('id');
        Product::query()->create([
            'product_code' => $ownBranchCode,
            'product_name' => 'Own branch package product',
            'subcategory_id' => 1,
            'unit_id' => 1,
            'unit_price' => 100,
            'vat_id' => 1,
            'organization_id' => $organizationId,
            'branch_id' => $branch->id,
        ]);
        Product::query()->create([
            'product_code' => $otherBranchCode,
            'product_name' => 'Other branch package product',
            'subcategory_id' => 1,
            'unit_id' => 1,
            'unit_price' => 100,
            'vat_id' => 1,
            'organization_id' => $organizationId,
            'branch_id' => $otherBranch->id,
        ]);
        $task = BackgroundTask::createPending('retail_package_import', $organizationId, (int) $user->id, [
            'rows' => [
                ['product_code' => $sharedCode, 'markup_price' => 12],
                ['product_code' => $otherBranchCode, 'markup_price' => 99],
            ],
        ]);

        $this->app->call([new ImportRetailPackagesJob($task->id), 'handle']);

        $task->refresh();
        $this->assertSame('completed', $task->status);
        $this->assertSame(1, $task->result['created']);
        $this->assertSame(1, $task->result['failed']);
        $this->assertStringContainsString('their branch', $task->result['failures'][0]['message']);
        $this->assertDatabaseHas('retail_package_settings', [
            'organization_id' => $organizationId,
            'product_id' => $sharedProductId,
            'product_code' => $sharedCode,
            'markup_price' => 12,
        ]);
        $this->assertDatabaseMissing('retail_package_settings', [
            'organization_id' => $organizationId,
            'product_code' => $otherBranchCode,
        ]);

        foreach ([$ownBranchCode, $otherBranchCode] as $code) {
            RetailPackageSetting::query()->create([
                'product_code' => $code,
                'organization_id' => $organizationId,
                'product_id' => Product::query()
                    ->where('organization_id', $organizationId)
                    ->where('product_code', $code)
                    ->value('id'),
                'max_qty_measure' => 5,
                'markup_price' => 10,
                'wholesale_qty_measure' => 0,
                'wholesale_markup_price' => 0,
            ]);
        }

        Sanctum::actingAs($user);
        $settingCodes = collect($this->getJson('/api/v1/retail-package-settings?per_page=100')
            ->assertOk()
            ->json('data'))
            ->pluck('product_code')
            ->all();

        $this->assertContains($sharedCode, $settingCodes);
        $this->assertContains($ownBranchCode, $settingCodes);
        $this->assertNotContains($otherBranchCode, $settingCodes);
    }

    protected function ensureActiveSubscription(User $user): void
    {
        if (! $user->organization_id) {
            return;
        }

        PlatformSubscription::query()->firstOrCreate(
            ['organization_id' => $user->organization_id],
            [
                'status' => 'active',
                'current_period_start' => now()->subMonth()->toDateString(),
                'current_period_end' => now()->addYear()->toDateString(),
                'renewal_price' => 0,
                'amount' => 0,
                'currency' => 'KES',
            ],
        );
    }

    public function test_store_upserts_when_product_code_already_has_retail_package(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $this->ensureActiveSubscription($admin);
        Sanctum::actingAs($admin);

        $code = 'RPS-UPSERT-'.uniqid();
        Product::query()->create([
            'product_code' => $code,
            'product_name' => 'Retail upsert target',
            'subcategory_id' => 1,
            'unit_id' => 1,
            'unit_price' => 100,
            'vat_id' => 1,
            'organization_id' => $admin->organization_id,
            'created_by' => $admin->id,
            'sell_on_retail' => true,
        ]);

        RetailPackageSetting::query()->create([
            'product_code' => $code,
            'organization_id' => $admin->organization_id,
            'product_id' => Product::query()
                ->where('organization_id', $admin->organization_id)
                ->where('product_code', $code)
                ->value('id'),
            'max_qty_measure' => 5,
            'markup_price' => 10,
            'min_uom_measure' => null,
            'wholesale_qty_measure' => 0,
            'wholesale_markup_price' => 0,
            'max_uom_measure' => null,
            'pricing_tiers' => [
                ['min_qty' => 1, 'max_qty' => 5, 'markup' => 10],
            ],
        ]);

        $response = $this->postJson('/api/v1/retail-package-settings', [
            'product_code' => $code,
            'max_qty_measure' => 20,
            'markup_price' => 25,
            'min_uom_measure' => null,
            'wholesale_qty_measure' => 0,
            'wholesale_markup_price' => 0,
            'max_uom_measure' => null,
            'pricing_tiers' => [
                ['min_qty' => 1, 'max_qty' => 20, 'markup' => 25],
            ],
        ]);

        $response->assertOk()
            ->assertJsonPath('product_code', $code)
            ->assertJsonPath('markup_price', 25);

        $this->assertSame(1, RetailPackageSetting::query()
            ->where('organization_id', $admin->organization_id)
            ->where('product_code', $code)
            ->count());
        $this->assertEqualsWithDelta(
            25.0,
            (float) RetailPackageSetting::query()
                ->where('organization_id', $admin->organization_id)
                ->where('product_code', $code)
                ->value('markup_price'),
            0.0001,
        );
    }

    public function test_package_only_retail_setting_persists_and_requires_whole_selected_packages(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $this->ensureActiveSubscription($admin);
        $this->enableOrgRetailPackageSelling($admin);
        Sanctum::actingAs($admin);

        $uom = Uom::query()->create([
            'uom_type' => 'carton',
            'full_name' => 'carton',
            'conversion_factor' => 24,
            'middle_factor' => 12,
            'middle_packaging_label' => 'dozen',
            'small_packaging_label' => 'piece',
            'uses_small_packaging' => true,
            'is_base_unit' => false,
            'organization_id' => $admin->organization_id,
            'created_by' => $admin->id,
        ]);
        $code = 'RPS-PACKS-'.uniqid();
        $product = Product::query()->create([
            'product_code' => $code,
            'product_name' => 'Whole package retail product',
            'subcategory_id' => 1,
            'unit_id' => $uom->id,
            'unit_price' => 2400,
            'vat_id' => 1,
            'organization_id' => $admin->organization_id,
            'created_by' => $admin->id,
            'sell_on_retail' => true,
        ]);

        $this->postJson('/api/v1/retail-package-settings', [
            'product_code' => $code,
            'sell_retail_packages_only' => true,
        ])->assertCreated()
            ->assertJsonPath('sell_retail_packages_only', true)
            ->assertJsonPath('quantity_options.0.unit', 'small')
            ->assertJsonPath('quantity_options.1.unit', 'middle');

        $this->assertTrue(
            (bool) app(RetailPackageSettingRepository::class)
                ->forProduct($product)?->sell_retail_packages_only,
        );
        $this->assertTrue(
            app(RetailPackageQuantityService::class)->isEnabledForOrganization($product),
        );

        $product->setRelation('unit', $uom);
        $pricing = new PosLinePricingService;
        try {
            $pricing->assertRetailPackageMeasure($product, 24, true, 'full');
            $this->fail('The full package must remain available for wholesale only.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('retail_measure_level', $exception->errors());
        }
        $pricing->assertRetailPackageMeasure($product, 24, false, 'full');
        $pricing->assertRetailPackageMeasure($product, 1, true, null);
        $pricing->assertRetailPackageMeasure($product, 12, true, 'middle');

        try {
            $pricing->assertRetailPackageMeasure($product, 6, true, 'middle');
            $this->fail('A partial dozen must not be accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('retail_measure_level', $exception->errors());
        }
    }

    public function test_organization_setting_exposes_configured_package_units(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $this->ensureActiveSubscription($admin);
        $this->enableOrgRetailPackageSelling($admin);
        Sanctum::actingAs($admin);

        $uom = Uom::query()->create([
            'uom_type' => 'carton',
            'full_name' => 'carton',
            'conversion_factor' => 24,
            'middle_factor' => 12,
            'middle_packaging_label' => 'dozen',
            'small_packaging_label' => 'piece',
            'uses_small_packaging' => true,
            'is_base_unit' => false,
            'organization_id' => $admin->organization_id,
            'created_by' => $admin->id,
        ]);
        $product = Product::query()->create([
            'product_code' => 'RPS-QUANTITY-'.uniqid(),
            'product_name' => 'Package quantity product',
            'subcategory_id' => 1,
            'unit_id' => $uom->id,
            'unit_price' => 2400,
            'vat_id' => 1,
            'organization_id' => $admin->organization_id,
            'created_by' => $admin->id,
            'sell_on_retail' => true,
        ]);

        $this->postJson('/api/v1/retail-package-settings', [
            'product_code' => $product->product_code,
        ])->assertCreated()
            ->assertJsonPath('enable_retail_package_quantity_selection', false)
            ->assertJsonPath('quantity_options.1.label', 'dozen');

        $this->getJson('/api/v1/products?'.http_build_query([
            'product_codes' => $product->product_code,
            'fields' => 'lean',
            'include_sales_helpers' => 1,
        ]))
            ->assertOk()
            ->assertJsonPath('data.0.retail_package.enable_retail_package_quantity_selection', true)
            ->assertJsonPath('data.0.retail_package.quantity_options.0.unit', 'small')
            ->assertJsonPath('data.0.retail_package.quantity_options.1.label', 'dozen')
            ->assertJsonPath('data.0.retail_package.quantity_options.1.units_per_package', 12)
            ->assertJsonCount(2, 'data.0.retail_package.quantity_options');
    }

    public function test_package_quantity_selection_requires_organization_enablement(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $uom = Uom::query()->create([
            'uom_type' => 'carton',
            'full_name' => 'carton',
            'conversion_factor' => 24,
            'middle_factor' => 12,
            'middle_packaging_label' => 'dozen',
            'small_packaging_label' => 'piece',
            'uses_small_packaging' => true,
            'is_base_unit' => false,
            'organization_id' => $admin->organization_id,
            'created_by' => $admin->id,
        ]);
        $product = Product::query()->create([
            'product_code' => 'RPS-ORG-GATE-'.uniqid(),
            'product_name' => 'Organization-gated package product',
            'subcategory_id' => 1,
            'unit_id' => $uom->id,
            'unit_price' => 2400,
            'vat_id' => 1,
            'organization_id' => $admin->organization_id,
            'created_by' => $admin->id,
            'sell_on_retail' => true,
        ]);
        RetailPackageSetting::query()->create([
            'product_code' => $product->product_code,
            'organization_id' => $admin->organization_id,
            'product_id' => $product->id,
            'enable_retail_package_quantity_selection' => false,
            'sell_retail_packages_only' => true,
        ]);
        $quantityService = new RetailPackageQuantityService;

        try {
            $quantityService->normalizeInput($product, 1, 'full', true);
            $this->fail('Package selection must be disabled until the organization enables it.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('retail_quantity_unit', $exception->errors());
        }

        $this->enableOrgRetailPackageSelling($admin);
        try {
            $quantityService->normalizeInput($product, 1, 'full', true);
            $this->fail('The full package must remain available for wholesale only.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('retail_quantity_unit', $exception->errors());
        }

        $this->assertSame(
            [
                'quantity' => 12.0,
                'retail_measure_level' => 'middle',
                'uom' => 'dozen',
            ],
            $quantityService->normalizeInput($product, 1, 'middle', true),
        );
        $this->assertSame(
            [
                'quantity' => 1.0,
                'retail_measure_level' => null,
                'uom' => 'piece',
            ],
            $quantityService->normalizeInput($product, 1, 'small', true),
        );
    }

    public function test_middle_package_level_uses_the_uom_stock_base_when_small_packaging_is_disabled(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $this->enableOrgRetailPackageSelling($admin);
        $uom = Uom::query()->create([
            'uom_type' => 'bale',
            'full_name' => 'bale',
            'conversion_factor' => 10,
            'middle_factor' => 5,
            'middle_packaging_label' => 'bundle',
            'small_packaging_label' => 'bundle',
            'uses_small_packaging' => false,
            'is_base_unit' => false,
            'organization_id' => $admin->organization_id,
            'created_by' => $admin->id,
        ]);
        $product = Product::query()->create([
            'product_code' => 'RPS-MIDDLE-'.uniqid(),
            'product_name' => 'Middle-base retail product',
            'subcategory_id' => 1,
            'unit_id' => $uom->id,
            'unit_price' => 100,
            'vat_id' => 1,
            'organization_id' => $admin->organization_id,
            'created_by' => $admin->id,
            'sell_on_retail' => true,
        ]);
        RetailPackageSetting::query()->create([
            'product_code' => $product->product_code,
            'organization_id' => $admin->organization_id,
            'product_id' => $product->id,
            'sell_retail_packages_only' => true,
        ]);
        $product->setRelation('unit', $uom);

        $pricing = new PosLinePricingService;
        $pricing->assertRetailPackageMeasure($product, 1, true, 'middle');
        try {
            $pricing->assertRetailPackageMeasure($product, 10, true, 'full');
            $this->fail('The full package must remain available for wholesale only.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('retail_measure_level', $exception->errors());
        }
        $pricing->assertRetailPackageMeasure($product, 10, false, 'full');

        try {
            $pricing->assertRetailPackageMeasure($product, 0.5, true, 'middle');
            $this->fail('A fractional middle package must not be accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('retail_measure_level', $exception->errors());
        }
    }

    public function test_retail_package_settings_are_isolated_when_organizations_share_a_product_code(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $this->ensureActiveSubscription($admin);
        Sanctum::actingAs($admin);

        $source = Product::query()
            ->where('organization_id', $admin->organization_id)
            ->firstOrFail();
        $otherOrg = Organization::create([
            'company_code' => 'RPS'.strtoupper(substr(uniqid(), -8)),
            'org_name' => 'Other Pricing Org',
            'org_email' => 'pricing-'.uniqid().'@test.com',
            'primary_tel' => '0700444333',
            'org_address' => 'Nairobi',
            'deployment_profile' => 'wholesale_retail',
        ]);
        $code = 'RPS-SHARED-'.uniqid();
        Product::query()->create([
            'product_code' => $code,
            'product_name' => 'Other organization pricing product',
            'subcategory_id' => $source->subcategory_id,
            'unit_id' => $source->unit_id,
            'unit_price' => 100,
            'vat_id' => $source->vat_id,
            'organization_id' => $otherOrg->id,
        ]);
        $product = Product::query()->create([
            'product_code' => $code,
            'product_name' => 'Current organization pricing product',
            'subcategory_id' => $source->subcategory_id,
            'unit_id' => $source->unit_id,
            'unit_price' => 100,
            'vat_id' => $source->vat_id,
            'organization_id' => $admin->organization_id,
        ]);
        $otherProductId = Product::query()
            ->where('organization_id', $otherOrg->id)
            ->where('product_code', $code)
            ->value('id');
        $productId = Product::query()
            ->where('organization_id', $admin->organization_id)
            ->where('product_code', $code)
            ->value('id');

        RetailPackageSetting::query()->create([
            'product_code' => $code,
            'organization_id' => $otherOrg->id,
            'product_id' => $otherProductId,
            'markup_price' => 80,
            'wholesale_markup_price' => 80,
        ]);
        RetailPackageSetting::query()->create([
            'product_code' => $code,
            'organization_id' => $admin->organization_id,
            'product_id' => $productId,
            'markup_price' => 10,
            'wholesale_markup_price' => 25,
        ]);

        $this->postJson('/api/v1/retail-package-settings', [
            'product_code' => $code,
            'markup_price' => 25,
        ])->assertOk()
            ->assertJsonPath('product_name', $product->product_name)
            ->assertJsonPath('markup_price', 25);

        $this->assertEqualsWithDelta(
            80,
            (float) RetailPackageSetting::query()
                ->where('organization_id', $otherOrg->id)
                ->where('product_code', $code)
                ->value('markup_price'),
            0.0001,
        );

        $this->getJson('/api/v1/retail-package-settings?q='.rawurlencode($code))
            ->assertOk()
            ->assertJsonPath('data.0.organization_id', $admin->organization_id)
            ->assertJsonPath('data.0.product_name', $product->product_name)
            ->assertJsonPath('data.0.markup_price', 25);

        $this->getJson('/api/v1/products?'.http_build_query([
            'product_codes' => $code,
            'fields' => 'lean',
            'include_sales_helpers' => 1,
        ]))
            ->assertOk()
            ->assertJsonPath('data.0.retail_package.markup_price', 25);

        $pricing = new PosLinePricingService;
        $currentProduct = Product::query()
            ->where('organization_id', $admin->organization_id)
            ->where('product_code', $code)
            ->firstOrFail();
        $otherProduct = Product::query()
            ->where('organization_id', $otherOrg->id)
            ->where('product_code', $code)
            ->firstOrFail();
        $currentProduct->setRelation('unit', new Uom(['conversion_factor' => 1]));
        $otherProduct->setRelation('unit', new Uom(['conversion_factor' => 1]));

        $this->assertSame(125.0, $pricing->lineTotalBeforeDiscount($currentProduct, 1, false));
        $this->assertSame(180.0, $pricing->lineTotalBeforeDiscount($otherProduct, 1, false));
    }

    public function test_pre_cutover_hides_legacy_settings_and_blocks_writes_for_shared_product_codes(): void
    {
        $hadTenantUniqueIndex = Schema::hasIndex('retail_package_settings', 'uq_rps_org_product_code', 'unique');
        $hadGlobalUniqueIndex = Schema::hasIndex('retail_package_settings', 'uq_product_code', 'unique');
        $admin = User::where('username', 'admin')->firstOrFail();
        $source = Product::query()
            ->where('organization_id', $admin->organization_id)
            ->firstOrFail();
        $otherOrg = Organization::create([
            'company_code' => 'RPSP'.strtoupper(substr(uniqid(), -8)),
            'org_name' => 'Other Pre-cutover Org',
            'org_email' => 'pre-cutover-'.uniqid().'@test.com',
            'primary_tel' => '0700444333',
            'org_address' => 'Nairobi',
            'deployment_profile' => 'wholesale_retail',
        ]);
        $code = 'RPS-PRECUTOVER-'.uniqid();
        $currentProduct = Product::query()->create([
            'product_code' => $code,
            'product_name' => 'Current pre-cutover product',
            'subcategory_id' => $source->subcategory_id,
            'unit_id' => $source->unit_id,
            'unit_price' => 100,
            'vat_id' => $source->vat_id,
            'organization_id' => $admin->organization_id,
        ]);
        $otherProduct = Product::query()->create([
            'product_code' => $code,
            'product_name' => 'Other pre-cutover product',
            'subcategory_id' => $source->subcategory_id,
            'unit_id' => $source->unit_id,
            'unit_price' => 100,
            'vat_id' => $source->vat_id,
            'organization_id' => $otherOrg->id,
        ]);
        if (Schema::hasIndex('retail_package_settings', 'uq_rps_org_product_code', 'unique')) {
            Schema::table('retail_package_settings', function (Blueprint $table): void {
                $table->dropUnique('uq_rps_org_product_code');
            });
        }
        if (! Schema::hasIndex('retail_package_settings', 'uq_product_code', 'unique')) {
            Schema::table('retail_package_settings', function (Blueprint $table): void {
                $table->unique('product_code', 'uq_product_code');
            });
        }
        RetailPackageSetting::query()->create([
            'product_code' => $code,
            'organization_id' => null,
            'product_id' => null,
            'markup_price' => 17,
        ]);

        $repository = app(RetailPackageSettingRepository::class);
        $this->assertNull($repository->forProduct($currentProduct));
        $this->assertNull($repository->forProduct($otherProduct));

        $uniqueCode = 'RPS-LEGACY-'.uniqid();
        $uniqueProduct = Product::query()->create([
            'product_code' => $uniqueCode,
            'product_name' => 'Unique pre-cutover product',
            'subcategory_id' => $source->subcategory_id,
            'unit_id' => $source->unit_id,
            'unit_price' => 100,
            'vat_id' => $source->vat_id,
            'organization_id' => $admin->organization_id,
        ]);
        RetailPackageSetting::query()->create([
            'product_code' => $uniqueCode,
            'organization_id' => null,
            'product_id' => null,
            'markup_price' => 17,
        ]);
        $uniqueProduct->refresh();
        $this->assertSame(17.0, (float) $repository->forProduct($uniqueProduct)?->markup_price);
        $this->assertSame(
            17.0,
            (float) $repository->forProductRows(collect([$uniqueProduct->toArray()]))
                ->get((int) $uniqueProduct->organization_id.':'.(int) $uniqueProduct->id)?->markup_price,
        );

        try {
            $repository->upsertForProduct($currentProduct, ['markup_price' => 25]);
            $this->fail('A shared product code must not be written before the tenant cutover.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('product_code', $exception->errors());
        }

        $this->assertDatabaseHas('retail_package_settings', [
            'product_code' => $code,
            'organization_id' => null,
            'markup_price' => 17,
        ]);
        RetailPackageSetting::query()->where('product_code', $code)->delete();
        $this->restoreRetailPackageIndexes($hadTenantUniqueIndex, $hadGlobalUniqueIndex);
    }

    public function test_staged_migration_is_additive_then_idempotently_tenant_scopes_legacy_settings(): void
    {
        $hadTenantUniqueIndex = Schema::hasIndex('retail_package_settings', 'uq_rps_org_product_code', 'unique');
        $hadGlobalUniqueIndex = Schema::hasIndex('retail_package_settings', 'uq_product_code', 'unique');
        $admin = User::where('username', 'admin')->firstOrFail();
        $source = Product::query()
            ->where('organization_id', $admin->organization_id)
            ->firstOrFail();
        $code = 'RPS-MIGRATION-'.uniqid();
        Product::query()->create([
            'product_code' => $code,
            'product_name' => 'Current migration product',
            'subcategory_id' => $source->subcategory_id,
            'unit_id' => $source->unit_id,
            'unit_price' => 100,
            'vat_id' => $source->vat_id,
            'organization_id' => $admin->organization_id,
        ]);
        if (Schema::hasIndex('retail_package_settings', 'uq_rps_org_product_code', 'unique')) {
            Schema::table('retail_package_settings', function (Blueprint $table): void {
                $table->dropUnique('uq_rps_org_product_code');
            });
        }
        $migrationB = require database_path(
            'tenant_scope_migrations/2026_12_02_120001_tenant_scope_retail_package_settings.php',
        );
        try {
            if (! Schema::hasIndex('retail_package_settings', 'uq_product_code', 'unique')) {
                Schema::table('retail_package_settings', function (Blueprint $table): void {
                    $table->unique('product_code', 'uq_product_code');
                });
            }
            RetailPackageSetting::query()->create([
                'product_code' => $code,
                'organization_id' => null,
                'product_id' => null,
                'markup_price' => 17,
                'sell_retail_packages_only' => true,
                'enable_retail_package_quantity_selection' => true,
                'pricing_tiers' => [['min_qty' => 1, 'markup_price' => 17]],
            ]);

            $migrationA = require database_path('migrations/2026_12_02_120000_tenant_scope_retail_package_settings.php');
            $migrationA->up();
            $this->assertDatabaseHas('retail_package_settings', [
                'product_code' => $code,
                'organization_id' => null,
                'markup_price' => 17,
            ]);
            $this->assertTrue(Schema::hasIndex('retail_package_settings', 'uq_product_code', 'unique'));

            $migrationB->up();
            $migrationB->up();

            $rows = RetailPackageSetting::query()
                ->where('product_code', $code)
                ->orderBy('organization_id')
                ->get();

            $this->assertCount(1, $rows);
            $this->assertSame([(int) $admin->organization_id], $rows->pluck('organization_id')->all());
            $this->assertEquals(
                Product::query()
                    ->where('product_code', $code)
                    ->where('organization_id', $admin->organization_id)
                    ->orderBy('organization_id')
                    ->pluck('id')
                    ->all(),
                $rows->pluck('product_id')->all(),
            );
            $this->assertSame([17.0], $rows->pluck('markup_price')->map(fn ($value) => (float) $value)->all());
            $this->assertSame([true], $rows->pluck('sell_retail_packages_only')->all());
            $this->assertSame([true], $rows->pluck('enable_retail_package_quantity_selection')->all());
            $this->assertSame([1], $rows->pluck('pricing_tiers')->map(fn ($tiers) => count($tiers))->all());
            $this->assertSame(1, $rows->whereNotNull('backfill_source_id')->count());
            $this->assertSame(1, $rows->whereNotNull('product_id')->count());
            $this->assertFalse(Schema::hasIndex('retail_package_settings', 'uq_product_code', 'unique'));
            $this->assertTrue(Schema::hasIndex('retail_package_settings', 'uq_rps_org_product_code', 'unique'));
        } finally {
            $this->restorePreCutoverRetailPackageSchema(
                $code,
                $hadTenantUniqueIndex,
                $hadGlobalUniqueIndex,
            );
            Product::query()->where('product_code', $code)->forceDelete();
        }
    }

    public function test_tenant_cutover_rejects_orphan_legacy_settings_before_index_changes(): void
    {
        $hadTenantUniqueIndex = Schema::hasIndex('retail_package_settings', 'uq_rps_org_product_code', 'unique');
        $hadGlobalUniqueIndex = Schema::hasIndex('retail_package_settings', 'uq_product_code', 'unique');
        if (Schema::hasIndex('retail_package_settings', 'uq_rps_org_product_code', 'unique')) {
            Schema::table('retail_package_settings', function (Blueprint $table): void {
                $table->dropUnique('uq_rps_org_product_code');
            });
        }

        $orphanCode = 'RPS-ORPHAN-'.uniqid();
        try {
            RetailPackageSetting::query()->create([
                'product_code' => $orphanCode,
                'organization_id' => null,
                'product_id' => null,
                'markup_price' => 17,
            ]);
            $migration = require database_path(
                'tenant_scope_migrations/2026_12_02_120001_tenant_scope_retail_package_settings.php',
            );

            try {
                $migration->up();
                $this->fail('Tenant cutover must refuse orphaned legacy settings.');
            } catch (\RuntimeException $exception) {
                $this->assertStringContainsString('legacy orphans: 1', $exception->getMessage());
            }

            $this->assertFalse(Schema::hasIndex('retail_package_settings', 'uq_rps_org_product_code', 'unique'));
            $this->assertDatabaseHas('retail_package_settings', [
                'product_code' => $orphanCode,
                'organization_id' => null,
            ]);
        } finally {
            RetailPackageSetting::query()->where('product_code', $orphanCode)->delete();
            $this->restoreRetailPackageIndexes($hadTenantUniqueIndex, $hadGlobalUniqueIndex);
        }
    }

    public function test_tenant_cutover_copies_ambiguous_legacy_settings_per_organization(): void
    {
        $hadTenantUniqueIndex = Schema::hasIndex('retail_package_settings', 'uq_rps_org_product_code', 'unique');
        $hadGlobalUniqueIndex = Schema::hasIndex('retail_package_settings', 'uq_product_code', 'unique');
        $admin = User::where('username', 'admin')->firstOrFail();
        $source = Product::query()
            ->where('organization_id', $admin->organization_id)
            ->firstOrFail();
        $otherOrg = Organization::create([
            'company_code' => 'RPSA'.strtoupper(substr(uniqid(), -8)),
            'org_name' => 'Other Ambiguous Org',
            'org_email' => 'ambiguous-'.uniqid().'@test.com',
            'primary_tel' => '0700444333',
            'org_address' => 'Nairobi',
            'deployment_profile' => 'wholesale_retail',
        ]);
        $ambiguousCode = 'RPS-AMBIGUOUS-'.uniqid();
        foreach ([$admin->organization_id, $otherOrg->id] as $organizationId) {
            Product::query()->create([
                'product_code' => $ambiguousCode,
                'product_name' => 'Ambiguous migration product',
                'subcategory_id' => $source->subcategory_id,
                'unit_id' => $source->unit_id,
                'unit_price' => 100,
                'vat_id' => $source->vat_id,
                'organization_id' => $organizationId,
            ]);
        }
        $products = Product::query()
            ->where('product_code', $ambiguousCode)
            ->orderBy('organization_id')
            ->get();

        try {
            if ($hadTenantUniqueIndex) {
                Schema::table('retail_package_settings', function (Blueprint $table): void {
                    $table->dropUnique('uq_rps_org_product_code');
                });
            }
            if (! $hadGlobalUniqueIndex) {
                Schema::table('retail_package_settings', function (Blueprint $table): void {
                    $table->unique('product_code', 'uq_product_code');
                });
            }
            $legacySetting = RetailPackageSetting::query()->create([
                'product_code' => $ambiguousCode,
                'organization_id' => null,
                'product_id' => null,
                'markup_price' => 17,
                'sell_retail_packages_only' => true,
                'enable_retail_package_quantity_selection' => true,
                'pricing_tiers' => [['min_qty' => 1, 'markup_price' => 17]],
            ]);
            $migration = require database_path(
                'tenant_scope_migrations/2026_12_02_120001_tenant_scope_retail_package_settings.php',
            );
            $migration->up();

            $settings = RetailPackageSetting::query()
                ->where('product_code', $ambiguousCode)
                ->orderBy('organization_id')
                ->get();
            $this->assertCount(2, $settings);
            $this->assertSame(
                $products->pluck('organization_id')->map(fn ($id) => (int) $id)->all(),
                $settings->pluck('organization_id')->map(fn ($id) => (int) $id)->all(),
            );
            $this->assertSame(
                $products->pluck('id')->map(fn ($id) => (int) $id)->all(),
                $settings->pluck('product_id')->map(fn ($id) => (int) $id)->all(),
            );
            $this->assertSame([17.0, 17.0], $settings->pluck('markup_price')
                ->map(fn ($value) => (float) $value)->all());
            $this->assertSame([$legacySetting->id, $legacySetting->id], $settings
                ->pluck('backfill_source_id')->map(fn ($id) => (int) $id)->all());
            $this->assertSame([true, true], $settings->pluck('sell_retail_packages_only')->all());
            $this->assertSame(
                [true, true],
                $settings->pluck('enable_retail_package_quantity_selection')->all(),
            );

            $repository = app(RetailPackageSettingRepository::class);
            $repository->upsertForProduct($products[0], ['markup_price' => 25]);
            $this->assertSame(25.0, (float) $repository->forProduct($products[0])?->markup_price);
            $this->assertSame(17.0, (float) $repository->forProduct($products[1])?->markup_price);

            $this->ensureActiveSubscription($admin);
            Sanctum::actingAs($admin);
            $this->getJson('/api/v1/retail-package-settings?q='.rawurlencode($ambiguousCode))
                ->assertOk()
                ->assertJsonPath('data.0.organization_id', $admin->organization_id)
                ->assertJsonPath('data.0.product_name', 'Ambiguous migration product')
                ->assertJsonPath('data.0.markup_price', 25);
        } finally {
            $this->restorePreCutoverRetailPackageSchema(
                $ambiguousCode,
                $hadTenantUniqueIndex,
                $hadGlobalUniqueIndex,
            );
            Product::query()->where('product_code', $ambiguousCode)->forceDelete();
        }
    }

    private function restorePreCutoverRetailPackageSchema(
        string $productCode,
        bool $hadTenantUniqueIndex,
        bool $hadGlobalUniqueIndex,
    ): void {
        RetailPackageSetting::query()->where('product_code', $productCode)->delete();
        DB::statement('ALTER TABLE retail_package_settings MODIFY organization_id INT NULL');
        DB::statement('ALTER TABLE retail_package_settings MODIFY product_id INT NULL');
        $this->restoreRetailPackageIndexes($hadTenantUniqueIndex, $hadGlobalUniqueIndex);
        $this->restoreLegacyStockOnHandView();
    }

    private function restoreRetailPackageIndexes(bool $hadTenantUniqueIndex, bool $hadGlobalUniqueIndex): void
    {
        $hasTenantIndex = Schema::hasIndex('retail_package_settings', 'uq_rps_org_product_code', 'unique');
        $hasGlobalIndex = Schema::hasIndex('retail_package_settings', 'uq_product_code', 'unique');

        if ($hasTenantIndex && ! $hadTenantUniqueIndex) {
            Schema::table('retail_package_settings', function (Blueprint $table): void {
                $table->dropUnique('uq_rps_org_product_code');
            });
        } elseif (! $hasTenantIndex && $hadTenantUniqueIndex) {
            Schema::table('retail_package_settings', function (Blueprint $table): void {
                $table->unique(['organization_id', 'product_code'], 'uq_rps_org_product_code');
            });
        }

        if ($hasGlobalIndex && ! $hadGlobalUniqueIndex) {
            Schema::table('retail_package_settings', function (Blueprint $table): void {
                $table->dropUnique('uq_product_code');
            });
        } elseif (! $hasGlobalIndex && $hadGlobalUniqueIndex) {
            Schema::table('retail_package_settings', function (Blueprint $table): void {
                $table->unique('product_code', 'uq_product_code');
            });
        }
    }

    private function restoreLegacyStockOnHandView(): void
    {
        DB::statement(<<<'SQL'
CREATE OR REPLACE VIEW v_stock_on_hand AS
SELECT
    b.organization_id,
    cs.branch_id,
    p.product_code,
    p.product_name,
    p.unit_price AS wholesale_price,
    u.full_name AS uom_name,
    u.conversion_factor,
    cs.shop_quantity,
    cs.store_quantity,
    (cs.shop_quantity + cs.store_quantity) AS total_base_units,
    p.reorder_point,
    p.low_stock_alert_enabled,
    CASE
        WHEN (cs.shop_quantity + cs.store_quantity) <= p.reorder_point THEN 'REORDER'
        ELSE 'OK'
    END AS product_alert,
    rps.max_qty_measure,
    rps.markup_price,
    rps.wholesale_markup_price
FROM current_stock cs
JOIN branches b ON b.id = cs.branch_id
JOIN products p ON cs.product_code = p.product_code AND p.organization_id = b.organization_id
JOIN uoms u ON p.unit_id = u.id
LEFT JOIN retail_package_settings rps ON p.product_code = rps.product_code
WHERE p.deleted_at IS NULL
SQL);
    }
}
