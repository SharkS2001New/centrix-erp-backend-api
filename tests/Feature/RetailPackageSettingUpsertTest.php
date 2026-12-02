<?php

namespace Tests\Feature;

use App\Models\PlatformSubscription;
use App\Models\Organization;
use App\Models\Product;
use App\Models\RetailPackageSetting;
use App\Models\Uom;
use App\Models\User;
use App\Services\Sales\PosLinePricingService;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class RetailPackageSettingUpsertTest extends TestCase
{
    use RefreshesErpDatabase;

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

    public function test_migration_duplicates_ambiguous_legacy_settings_for_each_matching_organization(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $source = Product::query()
            ->where('organization_id', $admin->organization_id)
            ->firstOrFail();
        $otherOrg = Organization::create([
            'company_code' => 'RPSM'.strtoupper(substr(uniqid(), -8)),
            'org_name' => 'Other Migration Org',
            'org_email' => 'migration-'.uniqid().'@test.com',
            'primary_tel' => '0700444333',
            'org_address' => 'Nairobi',
            'deployment_profile' => 'wholesale_retail',
        ]);
        $code = 'RPS-MIGRATION-'.uniqid();
        Product::query()->create([
            'product_code' => $code,
            'product_name' => 'Other migration product',
            'subcategory_id' => $source->subcategory_id,
            'unit_id' => $source->unit_id,
            'unit_price' => 100,
            'vat_id' => $source->vat_id,
            'organization_id' => $otherOrg->id,
        ]);
        Product::query()->create([
            'product_code' => $code,
            'product_name' => 'Current migration product',
            'subcategory_id' => $source->subcategory_id,
            'unit_id' => $source->unit_id,
            'unit_price' => 100,
            'vat_id' => $source->vat_id,
            'organization_id' => $admin->organization_id,
        ]);
        RetailPackageSetting::query()->create([
            'product_code' => $code,
            'organization_id' => null,
            'product_id' => null,
            'markup_price' => 17,
        ]);

        $migration = require database_path('migrations/2026_12_02_120000_tenant_scope_retail_package_settings.php');
        $migration->up();

        $rows = RetailPackageSetting::query()
            ->where('product_code', $code)
            ->orderBy('organization_id')
            ->get();

        $this->assertCount(2, $rows);
        $this->assertEqualsCanonicalizing(
            [$admin->organization_id, $otherOrg->id],
            $rows->pluck('organization_id')->all(),
        );
        $this->assertEquals(
            Product::query()
                ->where('product_code', $code)
                ->whereIn('organization_id', [$admin->organization_id, $otherOrg->id])
                ->orderBy('organization_id')
                ->pluck('id')
                ->all(),
            $rows->pluck('product_id')->all(),
        );
        $this->assertSame(
            [17.0, 17.0],
            $rows->pluck('markup_price')->map(fn ($value) => (float) $value)->all(),
        );
        $this->assertSame(1, $rows->whereNotNull('backfill_source_id')->count());
        $this->assertSame(2, $rows->whereNotNull('product_id')->count());
    }
}
