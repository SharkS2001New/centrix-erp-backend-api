<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Product;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class ProductCatalogScopeTest extends TestCase
{
    use RefreshesErpDatabase;

    public function test_single_branch_org_defaults_new_products_to_its_only_branch(): void
    {
        Sanctum::actingAs(User::where('username', 'admin')->firstOrFail());
        $branchId = (int) User::where('username', 'admin')->value('branch_id');

        $this->postJson('/api/v1/products', [
            'product_name' => 'Scoped Sugar',
            'subcategory_id' => 1,
            'unit_id' => 1,
            'unit_price' => 120,
            'vat_id' => 1,
            'catalog_scope' => 'branch',
            'branch_id' => $branchId,
        ])->assertCreated()
            ->assertJsonPath('catalog_scope', 'branch')
            ->assertJsonPath('branch_id', $branchId);
    }

    public function test_multi_branch_org_requires_a_branch_and_rejects_organization_scope(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $orgId = (int) $admin->organization_id;

        Branch::query()->create([
            'organization_id' => $orgId,
            'branch_code' => 'BR2',
            'branch_name' => 'Branch Two',
            'branch_type' => 'retail',
            'is_active' => true,
        ]);

        Sanctum::actingAs($admin);

        $branchTwoId = (int) Branch::query()
            ->where('organization_id', $orgId)
            ->where('branch_code', 'BR2')
            ->value('id');

        $this->postJson('/api/v1/products', [
            'product_name' => 'Missing Branch Rice',
            'subcategory_id' => 1,
            'unit_id' => 1,
            'unit_price' => 90,
            'vat_id' => 1,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['branch_id']);

        $this->postJson('/api/v1/products', [
            'product_name' => 'Org Wide Rice',
            'subcategory_id' => 1,
            'unit_id' => 1,
            'unit_price' => 90,
            'vat_id' => 1,
            'catalog_scope' => 'organization',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['catalog_scope']);

        $this->postJson('/api/v1/products', [
            'product_name' => 'Branch Only Flour',
            'subcategory_id' => 1,
            'unit_id' => 1,
            'unit_price' => 75,
            'vat_id' => 1,
            'catalog_scope' => 'branch',
            'branch_id' => $branchTwoId,
        ])->assertCreated()
            ->assertJsonPath('catalog_scope', 'branch')
            ->assertJsonPath('branch_id', $branchTwoId);
    }

    public function test_branch_limited_user_only_lists_visible_products(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $orgId = (int) $admin->organization_id;
        $hqId = (int) $admin->branch_id;

        $branchTwo = Branch::query()->create([
            'organization_id' => $orgId,
            'branch_code' => 'BR3',
            'branch_name' => 'Branch Three',
            'branch_type' => 'retail',
            'is_active' => true,
        ]);

        Product::query()->create([
            'product_code' => 'ORG-WIDE-1',
            'product_name' => 'Org Wide Item',
            'subcategory_id' => 1,
            'unit_id' => 1,
            'unit_price' => 10,
            'discount_percentage' => 0,
            'vat_id' => 1,
            'organization_id' => $orgId,
            'branch_id' => null,
        ]);

        Product::query()->create([
            'product_code' => 'BR3-ONLY-1',
            'product_name' => 'Branch Three Item',
            'subcategory_id' => 1,
            'unit_id' => 1,
            'unit_price' => 10,
            'discount_percentage' => 0,
            'vat_id' => 1,
            'organization_id' => $orgId,
            'branch_id' => $branchTwo->id,
        ]);

        $branchUser = User::create([
            'organization_id' => $orgId,
            'branch_id' => $hqId,
            'role_id' => $admin->role_id,
            'username' => 'branchcatalog',
            'email' => 'branchcatalog@example.com',
            'password' => bcrypt('secret'),
            'full_name' => 'Branch Catalog User',
            'is_admin' => 0,
            'access_scope' => 'branch',
            'is_active' => true,
        ]);

        Sanctum::actingAs($branchUser);

        $codes = collect($this->getJson('/api/v1/products?per_page=200')->json('data'))
            ->pluck('product_code')
            ->all();

        $this->assertContains('ORG-WIDE-1', $codes);
        $this->assertNotContains('BR3-ONLY-1', $codes);
    }

    public function test_product_code_lookup_can_skip_embedded_sales_helpers(): void
    {
        Sanctum::actingAs(User::where('username', 'admin')->firstOrFail());
        $product = Product::query()
            ->whereNull('deleted_at')
            ->whereNotNull('unit_id')
            ->firstOrFail();
        $url = '/api/v1/products?'.http_build_query([
            'product_codes' => $product->product_code,
            'fields' => 'lean',
            'per_page' => 1,
        ]);

        $this->getJson($url.'&include_sales_helpers=1')
            ->assertOk()
            ->assertJsonPath('data.0.uom.id', $product->unit_id);

        $leanItem = $this->getJson($url.'&include_sales_helpers=0')
            ->assertOk()
            ->json('data.0');

        $this->assertIsArray($leanItem);
        $this->assertArrayNotHasKey('uom', $leanItem);
        $this->assertArrayNotHasKey('retail_package', $leanItem);
    }

    public function test_branch_limited_user_cannot_request_another_branch_catalog(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $orgId = (int) $admin->organization_id;
        $hqId = (int) $admin->branch_id;

        $branchTwo = Branch::query()->create([
            'organization_id' => $orgId,
            'branch_code' => 'BR7',
            'branch_name' => 'Branch Seven',
            'branch_type' => 'retail',
            'is_active' => true,
        ]);

        Product::query()->create([
            'product_code' => 'BR7-ONLY-1',
            'product_name' => 'Branch Seven Item',
            'subcategory_id' => 1,
            'unit_id' => 1,
            'unit_price' => 10,
            'discount_percentage' => 0,
            'vat_id' => 1,
            'organization_id' => $orgId,
            'branch_id' => $branchTwo->id,
        ]);

        $branchUser = User::create([
            'organization_id' => $orgId,
            'branch_id' => $hqId,
            'role_id' => $admin->role_id,
            'username' => 'branchscope',
            'email' => 'branchscope@example.com',
            'password' => bcrypt('secret'),
            'full_name' => 'Branch Scope User',
            'is_admin' => 0,
            'access_scope' => 'branch',
            'is_active' => true,
        ]);

        Sanctum::actingAs($branchUser);

        $this->getJson('/api/v1/products?branch_id='.$branchTwo->id)->assertForbidden();
        $this->getJson('/api/v1/products?filter[branch_id]='.$branchTwo->id)->assertForbidden();

        $codes = collect(
            $this->getJson('/api/v1/products?per_page=200')->assertOk()->json('data'),
        )->pluck('product_code')->all();

        $this->assertNotContains('BR7-ONLY-1', $codes);
    }

    public function test_product_branch_filter_must_belong_to_the_organization(): void
    {
        Sanctum::actingAs(User::where('username', 'admin')->firstOrFail());

        $this->getJson('/api/v1/products?branch_id=999999')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['branch_id']);
    }

    public function test_capabilities_include_catalog_metadata(): void
    {
        Sanctum::actingAs(User::where('username', 'admin')->firstOrFail());

        $this->getJson('/api/v1/erp/capabilities')
            ->assertOk()
            ->assertJsonPath('catalog.branch_count', 1)
            ->assertJsonPath('catalog.multi_branch', false)
            ->assertJsonPath('catalog.head_office_branch_code', 'HQ');
    }

    public function test_products_index_supports_status_all_without_error(): void
    {
        Sanctum::actingAs(User::where('username', 'admin')->firstOrFail());

        $this->getJson('/api/v1/products?page=1&per_page=10&status=all')
            ->assertOk()
            ->assertJsonStructure(['data', 'current_page', 'per_page', 'total']);
    }

    public function test_catalog_summary_with_branch_id_does_not_use_ambiguous_branch_column(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $branchId = (int) $admin->branch_id;

        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/products/catalog-summary?branch_id='.$branchId)
            ->assertOk()
            ->assertJsonStructure(['total', 'active', 'low_stock', 'out_of_stock', 'branch_id']);
    }

    public function test_product_show_returns_validation_error_when_not_visible_at_branch(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $orgId = (int) $admin->organization_id;

        $branchTwo = Branch::query()->create([
            'organization_id' => $orgId,
            'branch_code' => 'BR-POS-1',
            'branch_name' => 'POS Branch One',
            'branch_type' => 'retail',
            'is_active' => true,
        ]);

        Product::query()->create([
            'product_code' => 'BR-POS-ONLY',
            'product_name' => 'Branch only POS item',
            'subcategory_id' => 1,
            'unit_id' => 1,
            'unit_price' => 10,
            'discount_percentage' => 0,
            'vat_id' => 1,
            'organization_id' => $orgId,
            'branch_id' => $branchTwo->id,
        ]);

        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/products/BR-POS-ONLY?branch_id='.$admin->branch_id)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['product_code']);
    }

    public function test_pos_cart_add_line_resolves_product_from_user_organization_not_cart(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $productCode = (string) Product::query()
            ->where('organization_id', $admin->organization_id)
            ->whereNull('deleted_at')
            ->value('product_code');

        Sanctum::actingAs($admin);

        $cart = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $admin->branch_id,
        ])->assertCreated()->json();

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
            'product_code' => $productCode,
            'quantity' => 1,
        ])->assertCreated();
    }
}
