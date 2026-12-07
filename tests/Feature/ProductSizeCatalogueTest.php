<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\PlatformSubscription;
use App\Models\Product;
use App\Models\ProductSize;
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
}
