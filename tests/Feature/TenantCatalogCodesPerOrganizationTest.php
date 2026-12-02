<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Branch;
use App\Models\Organization;
use App\Models\PlatformSubscription;
use App\Models\Product;
use App\Models\RetailPackageSetting;
use App\Models\RouteModel;
use App\Models\SubCategory;
use App\Models\Supplier;
use App\Models\Uom;
use App\Models\User;
use App\Models\Vat;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class TenantCatalogCodesPerOrganizationTest extends TestCase
{
    use RefreshesErpDatabase;

    public function test_two_organizations_can_share_product_code(): void
    {
        $template = $this->productTemplate();

        Product::create(array_merge($template, [
            'product_code' => 'PRD#0099',
            'organization_id' => Organization::where('company_code', 'DEMO')->value('id'),
        ]));

        $orgB = $this->createOrganization('CATORG2', 'Catalog Org Two');
        Product::create(array_merge($this->productTemplate($orgB->id), [
            'product_code' => 'PRD#0099',
            'organization_id' => $orgB->id,
        ]));

        $this->assertDatabaseHas('products', [
            'organization_id' => $orgB->id,
            'product_code' => 'PRD#0099',
        ]);
    }

    public function test_two_organizations_can_share_supplier_code(): void
    {
        $adminId = User::where('username', 'admin')->value('id');
        $orgA = Organization::where('company_code', 'DEMO')->firstOrFail();

        Supplier::create([
            'supplier_code' => 'SUP-010',
            'supplier_name' => 'Org A Supplier',
            'organization_id' => $orgA->id,
            'created_by' => $adminId,
        ]);

        $orgB = $this->createOrganization('CATORG3', 'Catalog Org Three');
        Supplier::create([
            'supplier_code' => 'SUP-010',
            'supplier_name' => 'Org B Supplier',
            'organization_id' => $orgB->id,
            'created_by' => $adminId,
        ]);

        $this->assertDatabaseHas('suppliers', [
            'organization_id' => $orgB->id,
            'supplier_code' => 'SUP-010',
        ]);
    }

    public function test_two_organizations_can_share_route_name(): void
    {
        $orgA = Organization::where('company_code', 'DEMO')->firstOrFail();
        RouteModel::create([
            'organization_id' => $orgA->id,
            'route_name' => 'North Route',
        ]);

        $orgB = $this->createOrganization('CATORG4', 'Catalog Org Four');
        RouteModel::create([
            'organization_id' => $orgB->id,
            'route_name' => 'North Route',
        ]);

        $this->assertDatabaseHas('routes', [
            'organization_id' => $orgB->id,
            'route_name' => 'North Route',
        ]);
    }

    public function test_route_name_must_be_unique_within_organization(): void
    {
        $orgA = Organization::where('company_code', 'DEMO')->firstOrFail();
        RouteModel::create([
            'organization_id' => $orgA->id,
            'route_name' => 'Duplicate Route',
        ]);

        $this->expectException(UniqueConstraintViolationException::class);
        RouteModel::create([
            'organization_id' => $orgA->id,
            'route_name' => 'Duplicate Route',
        ]);
    }

    public function test_product_code_must_be_unique_within_organization(): void
    {
        $template = $this->productTemplate();
        $orgId = Organization::where('company_code', 'DEMO')->value('id');
        $template['organization_id'] = $orgId;

        Product::create(array_merge($template, ['product_code' => 'PRD#DUPE']));

        $this->expectException(UniqueConstraintViolationException::class);
        Product::create(array_merge($template, ['product_code' => 'PRD#DUPE']));
    }

    public function test_product_update_is_scoped_when_another_organization_shares_the_code(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $this->ensureActiveSubscription($admin);
        $code = 'SHARED-UPDATE-'.uniqid();
        [$otherOrganizationProduct, $product] = $this->createSharedCodeProducts($code);
        Sanctum::actingAs($admin);

        $this->putJson('/api/v1/products/'.rawurlencode($code), [
            'product_name' => 'Updated in Org A',
        ])->assertOk()
            ->assertJsonPath('product_name', 'Updated in Org A');

        $this->assertDatabaseHas('products', [
            'organization_id' => $product->organization_id,
            'product_code' => $code,
            'product_name' => 'Updated in Org A',
        ]);
        $this->assertDatabaseHas('products', [
            'organization_id' => $otherOrganizationProduct->organization_id,
            'product_code' => $code,
            'product_name' => 'Shared Code Product',
        ]);
    }

    public function test_product_delete_and_restore_are_scoped_when_another_organization_shares_the_code(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $this->ensureActiveSubscription($admin);
        $code = 'SHARED-DELETE-'.uniqid();
        [$otherOrganizationProduct, $product] = $this->createSharedCodeProducts($code);
        Sanctum::actingAs($admin);

        $this->deleteJson('/api/v1/products/'.rawurlencode($code))
            ->assertNoContent();

        $this->assertDatabaseHas('products', [
            'organization_id' => $otherOrganizationProduct->organization_id,
            'product_code' => $code,
            'deleted_at' => null,
        ]);
        $this->assertNotNull(DB::table('products')
            ->where('organization_id', $product->organization_id)
            ->where('product_code', $code)
            ->value('deleted_at'));

        $this->postJson('/api/v1/products/'.rawurlencode($code).'/restore')
            ->assertOk()
            ->assertJsonPath('product_code', $code);

        $this->assertDatabaseHas('products', [
            'organization_id' => $otherOrganizationProduct->organization_id,
            'product_code' => $code,
            'deleted_at' => null,
        ]);
        $this->assertDatabaseHas('products', [
            'organization_id' => $product->organization_id,
            'product_code' => $code,
            'deleted_at' => null,
        ]);
    }

    public function test_force_delete_keeps_shared_product_dependents_for_the_other_organization(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $this->ensureActiveSubscription($admin);
        $code = 'SHARED-PURGE-'.uniqid();
        [$otherOrganizationProduct, $product] = $this->createSharedCodeProducts(
            $code,
            deletedAt: now(),
        );
        foreach ([$otherOrganizationProduct, $product] as $tenantProduct) {
            RetailPackageSetting::query()->create([
                'product_code' => $code,
                'organization_id' => $tenantProduct->organization_id,
                'product_id' => Product::query()
                    ->where('organization_id', $tenantProduct->organization_id)
                    ->where('product_code', $code)
                    ->value('id'),
                'max_qty_measure' => 1,
                'markup_price' => 0,
                'min_uom_measure' => 'pcs',
                'wholesale_qty_measure' => 0,
                'wholesale_markup_price' => 0,
                'max_uom_measure' => 'pcs',
            ]);
        }
        Sanctum::actingAs($admin);

        $this->deleteJson('/api/v1/products/'.rawurlencode($code))
            ->assertNoContent();

        $this->assertDatabaseHas('products', [
            'organization_id' => $otherOrganizationProduct->organization_id,
            'product_code' => $code,
        ]);
        $this->assertDatabaseMissing('products', [
            'organization_id' => $product->organization_id,
            'product_code' => $code,
        ]);
        $this->assertDatabaseHas('retail_package_settings', [
            'organization_id' => $otherOrganizationProduct->organization_id,
            'product_code' => $code,
        ]);
        $this->assertDatabaseMissing('retail_package_settings', [
            'organization_id' => $product->organization_id,
            'product_code' => $code,
        ]);
    }

    protected function createOrganization(string $companyCode, string $orgName): Organization
    {
        return Organization::create([
            'company_code' => $companyCode,
            'org_name' => $orgName,
            'org_email' => strtolower($companyCode).'@test.com',
            'primary_tel' => '0700444333',
            'org_address' => 'Nairobi',
            'deployment_profile' => 'wholesale_retail',
        ]);
    }

    /** @return array{Product, Product} */
    protected function createSharedCodeProducts(string $code, mixed $deletedAt = null): array
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $orgA = Organization::where('company_code', 'DEMO')->firstOrFail();
        $orgB = $this->createOrganization('SHARED'.strtoupper(substr(uniqid(), -8)), 'Shared Code Org');

        $otherOrganizationProduct = Product::create(array_merge(
            $this->productTemplate($orgB->id),
            [
                'product_code' => $code,
                'product_name' => 'Shared Code Product',
                'organization_id' => $orgB->id,
                'branch_id' => null,
                'deleted_at' => $deletedAt,
                'deleted_by' => $deletedAt ? $admin->id : null,
            ],
        ));
        $product = Product::create(array_merge(
            $this->productTemplate($orgA->id),
            [
                'product_code' => $code,
                'product_name' => 'Shared Code Product',
                'organization_id' => $orgA->id,
                'branch_id' => null,
                'deleted_at' => $deletedAt,
                'deleted_by' => $deletedAt ? $admin->id : null,
            ],
        ));

        return [$otherOrganizationProduct, $product];
    }

    protected function ensureActiveSubscription(User $user): void
    {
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

    /** @return array<string, mixed> */
    protected function productTemplate(?int $organizationId = null): array
    {
        $orgId = $organizationId ?? Organization::where('company_code', 'DEMO')->value('id');
        $adminId = User::where('username', 'admin')->value('id');

        $sub = SubCategory::query()->where('organization_id', $orgId)->first()
            ?? SubCategory::create([
                'category_id' => Category::create([
                    'category_name' => 'Test Category '.$orgId,
                    'organization_id' => $orgId,
                    'created_by' => $adminId,
                ])->id,
                'subcategory_name' => 'Test Subcategory',
                'organization_id' => $orgId,
                'created_by' => $adminId,
            ]);

        $uom = Uom::query()->where('organization_id', $orgId)->first()
            ?? Uom::create([
                'conversion_factor' => 1,
                'full_name' => 'Piece',
                'measure_name' => 'pc',
                'uom_type' => 'piece',
                'organization_id' => $orgId,
                'created_by' => $adminId,
            ]);

        $vat = Vat::query()->where('organization_id', $orgId)->first()
            ?? Vat::create([
                'vat_code' => 'T'.$orgId,
                'vat_name' => 'Test VAT',
                'vat_percentage' => 16,
                'organization_id' => $orgId,
                'created_by' => $adminId,
            ]);

        return [
            'product_name' => 'Shared Code Product',
            'subcategory_id' => $sub->id,
            'unit_id' => $uom->id,
            'unit_price' => 100,
            'vat_id' => $vat->id,
            'branch_id' => Branch::first()->id,
        ];
    }
}
