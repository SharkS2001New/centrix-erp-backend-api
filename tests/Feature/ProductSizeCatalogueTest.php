<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\CurrentStock;
use App\Models\Organization;
use App\Models\PlatformSubscription;
use App\Models\Product;
use App\Models\ProductSize;
use App\Models\SubCategory;
use App\Models\User;
use App\Services\Catalog\ProductStyleCatalogueService;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class ProductSizeCatalogueTest extends TestCase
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

    protected function enableStyleSize(User $user): Organization
    {
        $org = Organization::query()->findOrFail($user->organization_id);
        $org->product_catalogue_mode = ProductStyleCatalogueService::MODE_STYLE_SIZE;
        $org->save();

        return $org->fresh();
    }

    public function test_index_seeds_default_sizes_once_for_style_size_org(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $this->ensureActiveSubscription($admin);
        $org = $this->enableStyleSize($admin);
        Sanctum::actingAs($admin);

        ProductSize::query()->where('organization_id', $org->id)->delete();

        $first = $this->getJson('/api/v1/product-sizes?per_page=100')
            ->assertOk()
            ->json('data');
        $this->assertCount(count(ProductStyleCatalogueService::DEFAULT_SIZE_OPTIONS), $first);

        $second = $this->getJson('/api/v1/product-sizes?per_page=100')
            ->assertOk()
            ->json('data');
        $this->assertCount(count($first), $second);
        $this->assertSame(
            count(ProductStyleCatalogueService::DEFAULT_SIZE_OPTIONS),
            ProductSize::query()->where('organization_id', $org->id)->count()
        );
    }

    public function test_options_includes_org_sizes_payload(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $this->ensureActiveSubscription($admin);
        $this->enableStyleSize($admin);
        Sanctum::actingAs($admin);

        ProductSize::query()->where('organization_id', $admin->organization_id)->forceDelete();

        $payload = $this->getJson('/api/v1/product-styles/options')
            ->assertOk()
            ->json('data');

        $this->assertTrue($payload['style_size_enabled']);
        $this->assertSame(ProductStyleCatalogueService::DEFAULT_SIZE_OPTIONS, $payload['default_sizes']);
        $this->assertSame(ProductStyleCatalogueService::DEFAULT_SIZE_OPTIONS, $payload['sizes']);
    }

    public function test_store_is_scoped_to_organization(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $this->ensureActiveSubscription($admin);
        $this->enableStyleSize($admin);
        Sanctum::actingAs($admin);

        $row = $this->postJson('/api/v1/product-sizes', [
            'size_label' => 'XL-TEST',
            'sort_order' => 99,
            'is_active' => true,
        ])->assertCreated()->json();

        $this->assertSame((int) $admin->organization_id, (int) $row['organization_id']);
        $this->assertSame('XL-TEST', $row['size_label']);
    }

    public function test_destroy_blocked_when_size_in_use(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $this->ensureActiveSubscription($admin);
        $org = $this->enableStyleSize($admin);
        Sanctum::actingAs($admin);

        $size = ProductSize::query()->create([
            'organization_id' => $org->id,
            'size_label' => 'INUSE',
            'sort_order' => 1,
            'is_active' => true,
            'created_by' => $admin->id,
        ]);

        Product::query()->create([
            'product_code' => 'SIZE-INUSE-'.uniqid(),
            'product_name' => 'In use size product',
            'subcategory_id' => 1,
            'unit_id' => 1,
            'unit_price' => 10,
            'vat_id' => 1,
            'organization_id' => $org->id,
            'created_by' => $admin->id,
            'style_code' => 'INUSESTYLE',
            'size_label' => 'INUSE',
        ]);

        $this->deleteJson('/api/v1/product-sizes/'.$size->id)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['size_label']);

        $this->assertDatabaseHas('product_sizes', [
            'id' => $size->id,
            'deleted_at' => null,
        ]);
    }

    public function test_catalog_summary_counts_style_families_and_category_totals(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $this->ensureActiveSubscription($admin);
        $this->enableStyleSize($admin);
        Sanctum::actingAs($admin);

        $before = $this->getJson('/api/v1/products/catalog-summary')->assertOk()->json();
        $suffix = strtoupper(uniqid());
        $styleCode = 'COUNT-STYLE-'.$suffix;
        $this->createStyleProduct($admin, 'COUNT-S-'.$suffix, 'S', (int) $admin->branch_id, $styleCode);
        $this->createStyleProduct($admin, 'COUNT-M-'.$suffix, 'M', (int) $admin->branch_id, $styleCode);
        Product::query()->create([
            'product_code' => 'COUNT-SINGLE-'.$suffix,
            'product_name' => 'Count single product',
            'subcategory_id' => 1,
            'unit_id' => 1,
            'unit_price' => 100,
            'vat_id' => 1,
            'organization_id' => (int) $admin->organization_id,
            'branch_id' => (int) $admin->branch_id,
            'created_by' => $admin->id,
        ]);

        $after = $this->getJson('/api/v1/products/catalog-summary')->assertOk()->json();
        $categoryId = (string) SubCategory::query()->findOrFail(1)->category_id;

        $this->assertSame((int) $before['catalogue_products'] + 2, (int) $after['catalogue_products']);
        $this->assertSame(
            (int) ($before['catalogue_products_by_category_id'][$categoryId] ?? 0) + 2,
            (int) $after['catalogue_products_by_category_id'][$categoryId],
        );
    }

    public function test_destroy_soft_deletes_unused_size(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $this->ensureActiveSubscription($admin);
        $org = $this->enableStyleSize($admin);
        Sanctum::actingAs($admin);

        $size = ProductSize::query()->create([
            'organization_id' => $org->id,
            'size_label' => 'UNUSED',
            'sort_order' => 1,
            'is_active' => true,
            'created_by' => $admin->id,
        ]);

        $this->deleteJson('/api/v1/product-sizes/'.$size->id)
            ->assertNoContent();

        $this->assertSoftDeleted('product_sizes', ['id' => $size->id]);
    }

    public function test_style_store_creates_one_stock_sku_per_selected_size(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $this->ensureActiveSubscription($admin);
        $this->enableStyleSize($admin);
        Sanctum::actingAs($admin);

        $payload = $this->postJson('/api/v1/product-styles', [
            'product_name' => 'Fleece Jacket',
            'style_code' => 'FLEECE-AUDIT',
            'sizes' => ['24', '25', '26', '28', '30'],
            'unit_price' => 1500,
            'subcategory_id' => 1,
            'unit_id' => 1,
            'vat_id' => 1,
            'catalog_scope' => 'branch',
            'branch_id' => (int) $admin->branch_id,
        ])->assertCreated();

        $this->assertCount(5, $payload->json('products'));
        $this->assertSame(
            ['24', '25', '26', '28', '30'],
            Product::query()
                ->where('organization_id', $admin->organization_id)
                ->where('style_code', 'FLEECE-AUDIT')
                ->orderBy('size_label')
                ->pluck('size_label')
                ->all(),
        );
        $this->assertSame(
            5,
            Product::query()
                ->where('organization_id', $admin->organization_id)
                ->where('style_code', 'FLEECE-AUDIT')
                ->where('manage_stock', true)
                ->count(),
        );
    }

    public function test_add_size_generates_sku_and_records_initial_stock(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $this->ensureActiveSubscription($admin);
        $this->enableStyleSize($admin);
        Sanctum::actingAs($admin);
        $branchId = (int) $admin->branch_id;
        $this->createStyleProduct($admin, 'UNIFORM-22', '22', $branchId, 'UNIFORM');

        $response = $this->postJson('/api/v1/product-styles/UNIFORM/sizes', [
            'size_label' => '24',
            'opening_stock' => [
                'branch_id' => $branchId,
                'shop_quantity' => 6,
                'store_quantity' => 2,
            ],
        ])->assertCreated();

        $productCode = 'UNIFORM-24';
        $productId = (int) $response->json('product.id');
        $this->assertSame($productCode, $response->json('product.product_code'));
        $response->assertJsonPath('data.style_code', 'UNIFORM');
        $response->assertJsonCount(2, 'data.sizes');
        $response->assertJsonPath('data.sizes.1.product_code', $productCode);
        $this->assertDatabaseHas('products', [
            'product_code' => $productCode,
            'product_name' => 'Scoped size product',
            'style_code' => 'UNIFORM',
            'size_label' => '24',
        ]);
        $this->assertDatabaseHas('inventory_transactions', [
            'product_code' => $productCode,
            'transaction_type' => 'ADJUSTMENT',
            'reference_type' => 'opening_balance',
            'reference_id' => $productId,
            'stock_location' => 'shop',
            'quantity_change' => 6,
        ]);
        $this->assertDatabaseHas('current_stock', [
            'product_code' => $productCode,
            'branch_id' => $branchId,
            'shop_quantity' => 6,
            'store_quantity' => 2,
        ]);

        $this->postJson('/api/v1/product-styles/UNIFORM/sizes', [
            'size_label' => '24',
        ])->assertUnprocessable()->assertJsonValidationErrors(['size_label']);

        $this->postJson('/api/v1/product-styles/UNIFORM/sizes', [
            'size_label' => '---',
        ])->assertUnprocessable()->assertJsonValidationErrors(['size_label']);
    }

    public function test_lean_product_catalogue_includes_style_and_size_metadata(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $this->ensureActiveSubscription($admin);
        $this->enableStyleSize($admin);
        $this->createStyleProduct($admin, 'LEAN-STYLE-24', '24', (int) $admin->branch_id, 'LEAN-STYLE');
        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/products?fields=lean&product_codes=LEAN-STYLE-24&branch_id='.$admin->branch_id)
            ->assertOk()
            ->assertJsonPath('data.0.product_code', 'LEAN-STYLE-24')
            ->assertJsonPath('data.0.style_code', 'LEAN-STYLE')
            ->assertJsonPath('data.0.size_label', '24');
    }

    public function test_style_size_read_endpoints_respect_requested_branch_scope(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $this->ensureActiveSubscription($admin);
        $org = $this->enableStyleSize($admin);
        $otherBranch = Branch::query()->create([
            'organization_id' => $org->id,
            'branch_code' => 'SIZE-'.strtoupper(substr(uniqid(), -6)),
            'branch_name' => 'Other size branch',
            'branch_type' => 'retail',
            'is_active' => true,
        ]);
        $this->createStyleProduct($admin, 'SIZE-SCOPE-24', '24', (int) $admin->branch_id, 'SIZE-SCOPE');
        $this->createStyleProduct($admin, 'SIZE-SCOPE-26', '26', (int) $otherBranch->id, 'SIZE-SCOPE');
        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/product-styles?branch_id='.$admin->branch_id)
            ->assertOk()
            ->assertJsonCount(1, 'data.0.sizes')
            ->assertJsonPath('data.0.sizes.0.product_code', 'SIZE-SCOPE-24');
        $this->getJson('/api/v1/product-styles/SIZE-SCOPE?branch_id='.$otherBranch->id)
            ->assertOk()
            ->assertJsonPath('data.branch_id', $otherBranch->id)
            ->assertJsonCount(1, 'data.sizes');
        $this->getJson('/api/v1/product-styles/SIZE-SCOPE/sizes?branch_id='.$admin->branch_id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.product_code', 'SIZE-SCOPE-24');
    }

    public function test_style_size_lookup_rejects_a_branch_limited_user_requesting_another_branch(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $this->ensureActiveSubscription($admin);
        $org = $this->enableStyleSize($admin);
        $otherBranch = Branch::query()->create([
            'organization_id' => $org->id,
            'branch_code' => 'SIZE-'.strtoupper(substr(uniqid(), -6)),
            'branch_name' => 'Other size branch',
            'branch_type' => 'retail',
            'is_active' => true,
        ]);
        $this->createStyleProduct($admin, 'SIZE-LIMIT-24', '24', (int) $admin->branch_id, 'SIZE-LIMIT');
        $this->createStyleProduct($admin, 'SIZE-LIMIT-26', '26', (int) $otherBranch->id, 'SIZE-LIMIT');
        $admin->forceFill(['is_admin' => false, 'access_scope' => 'branch'])->save();
        Sanctum::actingAs($admin->fresh());

        $this->getJson('/api/v1/product-styles/SIZE-LIMIT/sizes')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.product_code', 'SIZE-LIMIT-24');
        $this->getJson('/api/v1/product-styles/SIZE-LIMIT/sizes?branch_id='.$otherBranch->id)
            ->assertForbidden();
        $this->putJson('/api/v1/product-styles/SIZE-LIMIT', [
            'product_name' => 'Must not update another branch',
        ])->assertForbidden();
        $this->deleteJson('/api/v1/product-styles/SIZE-LIMIT')
            ->assertForbidden();
    }

    public function test_style_update_cannot_remove_a_size_with_on_hand_stock(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $this->ensureActiveSubscription($admin);
        $org = $this->enableStyleSize($admin);
        Sanctum::actingAs($admin);

        $this->postJson('/api/v1/product-styles', [
            'product_name' => 'Stocked Fleece',
            'style_code' => 'FLEECE-STOCKED',
            'sizes' => ['24', '26'],
            'unit_price' => 1500,
            'subcategory_id' => 1,
            'unit_id' => 1,
            'vat_id' => 1,
            'catalog_scope' => 'branch',
            'branch_id' => (int) $admin->branch_id,
        ])->assertCreated();
        CurrentStock::query()->create([
            'product_code' => 'FLEECE-STOCKED-24',
            'branch_id' => (int) $admin->branch_id,
            'shop_quantity' => 2,
            'store_quantity' => 0,
        ]);

        $this->putJson('/api/v1/product-styles/FLEECE-STOCKED', [
            'sizes' => ['26'],
        ])->assertUnprocessable()->assertJsonValidationErrors(['sizes']);

        $this->assertDatabaseHas('products', [
            'product_code' => 'FLEECE-STOCKED-24',
            'deleted_at' => null,
        ]);
        $this->deleteJson('/api/v1/product-styles/FLEECE-STOCKED')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['sizes']);

        $this->putJson('/api/v1/product-styles/FLEECE-STOCKED', [
            'product_name' => 'Stocked Fleece Updated',
            'unit_price' => 1600,
        ])->assertOk();
        $this->assertDatabaseHas('current_stock', [
            'product_code' => 'FLEECE-STOCKED-24',
            'branch_id' => (int) $admin->branch_id,
            'shop_quantity' => 2,
            'store_quantity' => 0,
        ]);
    }

    public function test_deleted_style_can_be_recreated_without_reusing_reserved_sku_codes(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $this->ensureActiveSubscription($admin);
        $this->enableStyleSize($admin);
        Sanctum::actingAs($admin);
        $body = [
            'product_name' => 'Recreated Jacket',
            'style_code' => 'RECREATE-STYLE',
            'sizes' => ['24'],
            'unit_price' => 1500,
            'subcategory_id' => 1,
            'unit_id' => 1,
            'vat_id' => 1,
            'catalog_scope' => 'branch',
            'branch_id' => (int) $admin->branch_id,
        ];

        $this->postJson('/api/v1/product-styles', $body)->assertCreated();
        $this->deleteJson('/api/v1/product-styles/RECREATE-STYLE')->assertOk();
        $this->postJson('/api/v1/product-styles', $body)->assertCreated();

        $this->assertSame(
            2,
            Product::withTrashed()
                ->where('organization_id', $admin->organization_id)
                ->where('style_code', 'RECREATE-STYLE')
                ->count(),
        );
        $this->assertDatabaseHas('products', [
            'product_code' => 'RECREATE-STYLE-24-2',
            'deleted_at' => null,
        ]);
    }

    public function test_single_product_create_accepts_an_optional_size(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $this->ensureActiveSubscription($admin);
        $this->enableStyleSize($admin);
        Sanctum::actingAs($admin);

        $unsizedCode = 'SINGLE-NOSIZE-'.strtoupper(substr(uniqid(), -6));
        $this->postJson('/api/v1/products', [
            'product_code' => $unsizedCode,
            'product_name' => 'Plain tote',
            'subcategory_id' => 1,
            'unit_id' => 1,
            'unit_price' => 150,
            'vat_id' => 1,
            'catalog_scope' => 'branch',
            'branch_id' => (int) $admin->branch_id,
        ])->assertCreated()
            ->assertJsonPath('size_label', null)
            ->assertJsonPath('style_code', null);

        $sizedCode = 'SINGLE-SIZE-'.strtoupper(substr(uniqid(), -6));
        $this->postJson('/api/v1/products', [
            'product_code' => $sizedCode,
            'product_name' => 'Bathrobe',
            'size_label' => 'Adult',
            'subcategory_id' => 1,
            'unit_id' => 1,
            'unit_price' => 800,
            'vat_id' => 1,
            'catalog_scope' => 'branch',
            'branch_id' => (int) $admin->branch_id,
        ])->assertCreated()
            ->assertJsonPath('size_label', 'Adult')
            ->assertJsonPath('style_code', $sizedCode);

        $this->assertDatabaseHas('products', [
            'product_code' => $sizedCode,
            'product_name' => 'Bathrobe',
            'size_label' => 'Adult',
            'style_code' => $sizedCode,
        ]);

        $secondCode = 'SINGLE-SIZE2-'.strtoupper(substr(uniqid(), -6));
        $this->postJson('/api/v1/products', [
            'product_code' => $secondCode,
            'product_name' => 'Bathrobe',
            'size_label' => 'Kids',
            'subcategory_id' => 1,
            'unit_id' => 1,
            'unit_price' => 800,
            'vat_id' => 1,
            'catalog_scope' => 'branch',
            'branch_id' => (int) $admin->branch_id,
        ])->assertCreated()
            ->assertJsonPath('size_label', 'Kids')
            ->assertJsonPath('style_code', $sizedCode);

        $this->postJson('/api/v1/products', [
            'product_code' => 'SINGLE-DUP-'.strtoupper(substr(uniqid(), -6)),
            'product_name' => 'Bathrobe',
            'size_label' => 'Adult',
            'subcategory_id' => 1,
            'unit_id' => 1,
            'unit_price' => 800,
            'vat_id' => 1,
            'catalog_scope' => 'branch',
            'branch_id' => (int) $admin->branch_id,
        ])->assertUnprocessable()->assertJsonValidationErrors(['size_label']);
    }

    private function createStyleProduct(
        User $user,
        string $productCode,
        string $size,
        int $branchId,
        string $styleCode,
    ): Product {
        return Product::query()->create([
            'product_code' => $productCode,
            'product_name' => 'Scoped size product',
            'style_code' => $styleCode,
            'size_label' => $size,
            'subcategory_id' => 1,
            'unit_id' => 1,
            'unit_price' => 100,
            'vat_id' => 1,
            'organization_id' => (int) $user->organization_id,
            'branch_id' => $branchId,
            'created_by' => $user->id,
        ]);
    }
}
