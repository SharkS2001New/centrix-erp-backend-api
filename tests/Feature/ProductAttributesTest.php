<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductAttributeDefinition;
use App\Models\Branch;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class ProductAttributesTest extends TestCase
{
    use RefreshesErpDatabase;

    public function test_organization_admin_can_configure_fields_for_one_branch(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $otherBranch = Branch::query()->create([
            'organization_id' => $admin->organization_id,
            'branch_code' => 'ATTR-'.substr(uniqid(), -6),
            'branch_name' => 'Other Attribute Branch',
            'is_active' => true,
        ]);
        Sanctum::actingAs($admin);

        $this->withHeader('X-Centrix-Client', 'centrix-erp-web')
            ->putJson('/api/v1/product-attributes/settings', [
                'branch_id' => $otherBranch->id,
                'attributes' => [[
                    'attribute_key' => 'pv',
                    'label' => 'PV',
                    'value_type' => 'number',
                    'enabled' => true,
                    'sort_order' => 0,
                ]],
            ])->assertOk()
            ->assertJsonPath('data.0.branch_id', $otherBranch->id)
            ->assertJsonPath('data.0.required', false);

        $this->withHeader('X-Centrix-Client', 'centrix-erp-web')
            ->putJson('/api/v1/product-attributes/settings', [
                'branch_id' => $otherBranch->id,
                'attributes' => [[
                    'attribute_key' => 'pv',
                    'label' => 'PV',
                    'value_type' => 'number',
                    'enabled' => true,
                    'required' => true,
                    'sort_order' => 0,
                ]],
            ])->assertOk()
            ->assertJsonPath('data.0.required', true);

        // Older settings clients omit `required`; an existing setting is preserved.
        $this->withHeader('X-Centrix-Client', 'centrix-erp-web')
            ->putJson('/api/v1/product-attributes/settings', [
                'branch_id' => $otherBranch->id,
                'attributes' => [[
                    'attribute_key' => 'pv',
                    'label' => 'PV',
                    'value_type' => 'number',
                    'enabled' => true,
                    'sort_order' => 0,
                ]],
            ])->assertOk()
            ->assertJsonPath('data.0.required', true);

        $this->withHeader('X-Centrix-Client', 'centrix-erp-web')
            ->getJson('/api/v1/product-attributes?branch_id='.$otherBranch->id)
            ->assertOk()
            ->assertJsonPath('data.0.attribute_key', 'pv');
        $this->withHeader('X-Centrix-Client', 'centrix-erp-web')
            ->getJson('/api/v1/product-attributes?branch_id='.$admin->branch_id)
            ->assertOk()
            ->assertJsonPath('data', []);
    }

    public function test_branch_product_attributes_are_saved_and_preserved_on_unrelated_updates(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        ProductAttributeDefinition::query()->create([
            'organization_id' => $admin->organization_id,
            'branch_id' => $admin->branch_id,
            'attribute_key' => 'pv',
            'label' => 'PV',
            'value_type' => 'number',
            'enabled' => true,
            'is_required' => true,
            'sort_order' => 0,
        ]);

        $this->withHeader('X-Centrix-Client', 'centrix-erp-web')
            ->postJson('/api/v1/products', [
                'product_code' => 'ATTRIBUTE-PRODUCT-1',
                'product_name' => 'Attribute Product',
                'subcategory_id' => 1,
                'unit_id' => 1,
                'unit_price' => 120,
                'vat_id' => 1,
                'branch_id' => $admin->branch_id,
                'catalog_scope' => 'branch',
                'extra_attributes' => ['pv' => '120.5'],
            ])->assertCreated()
            ->assertJsonPath('extra_attributes.pv', '120.5')
            ->assertJsonPath('extra_attribute_labels.pv', 'PV');

        $this->withHeader('X-Centrix-Client', 'centrixerpasmobileapp')
            ->getJson('/api/v1/products/ATTRIBUTE-PRODUCT-1')
            ->assertOk()
            ->assertJsonPath('extra_attributes.pv', '120.5')
            ->assertJsonPath('extra_attribute_labels.pv', 'PV');

        $product = Product::query()
            ->where('product_code', 'ATTRIBUTE-PRODUCT-1')
            ->firstOrFail();

        $this->withHeader('X-Centrix-Client', 'centrix-erp-web')
            ->putJson('/api/v1/products/'.$product->product_code, [
                'product_name' => 'Updated Attribute Product',
            ])->assertOk()
            ->assertJsonPath('extra_attributes.pv', '120.5');

        $this->assertSame(['pv' => '120.5'], $product->fresh()->extra_attributes);
    }

    public function test_required_product_attribute_cannot_be_empty_or_omitted_on_create(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        ProductAttributeDefinition::query()->create([
            'organization_id' => $admin->organization_id,
            'branch_id' => $admin->branch_id,
            'attribute_key' => 'pv',
            'label' => 'PV',
            'value_type' => 'number',
            'enabled' => true,
            'is_required' => true,
            'sort_order' => 0,
        ]);

        $base = [
            'product_code' => 'ATTRIBUTE-PRODUCT-REQUIRED',
            'product_name' => 'Required Attribute Product',
            'subcategory_id' => 1,
            'unit_id' => 1,
            'unit_price' => 120,
            'vat_id' => 1,
            'branch_id' => $admin->branch_id,
            'catalog_scope' => 'branch',
        ];

        $this->withHeader('X-Centrix-Client', 'centrix-erp-web')
            ->postJson('/api/v1/products', $base)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['extra_attributes.pv']);

        $this->withHeader('X-Centrix-Client', 'centrix-erp-web')
            ->postJson('/api/v1/products', [
                ...$base,
                'product_code' => 'ATTRIBUTE-PRODUCT-REQUIRED-EMPTY',
                'extra_attributes' => ['pv' => '  '],
            ])->assertUnprocessable()
            ->assertJsonValidationErrors(['extra_attributes.pv']);

        $this->withHeader('X-Centrix-Client', 'centrix-erp-web')
            ->postJson('/api/v1/products', [
                ...$base,
                'extra_attributes' => ['pv' => '120.5'],
            ])->assertCreated()
            ->assertJsonPath('extra_attributes.pv', '120.5');

        $product = Product::query()
            ->where('product_code', 'ATTRIBUTE-PRODUCT-REQUIRED')
            ->firstOrFail();
        $this->withHeader('X-Centrix-Client', 'centrix-erp-web')
            ->putJson('/api/v1/products/'.$product->product_code, [
                'extra_attributes' => ['pv' => ''],
            ])->assertUnprocessable()
            ->assertJsonValidationErrors(['extra_attributes.pv']);
    }

    public function test_product_attribute_writes_reject_disabled_keys_and_invalid_numbers(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        ProductAttributeDefinition::query()->create([
            'organization_id' => $admin->organization_id,
            'branch_id' => $admin->branch_id,
            'attribute_key' => 'pv',
            'label' => 'PV',
            'value_type' => 'number',
            'enabled' => true,
            'sort_order' => 0,
        ]);

        $base = [
            'product_code' => 'ATTRIBUTE-PRODUCT-2',
            'product_name' => 'Invalid Attribute Product',
            'subcategory_id' => 1,
            'unit_id' => 1,
            'unit_price' => 120,
            'vat_id' => 1,
            'branch_id' => $admin->branch_id,
            'catalog_scope' => 'branch',
        ];

        $otherBranch = Branch::query()->create([
            'organization_id' => $admin->organization_id,
            'branch_code' => 'ATTR-'.substr(uniqid(), -6),
            'branch_name' => 'Other Attribute Branch',
            'is_active' => true,
        ]);
        $this->withHeader('X-Centrix-Client', 'centrix-erp-web')
            ->getJson('/api/v1/product-attributes?branch_id='.$otherBranch->id)
            ->assertOk()
            ->assertJsonPath('data', []);

        $this->withHeader('X-Centrix-Client', 'centrix-erp-web')
            ->postJson('/api/v1/products', [
                ...$base,
                'product_code' => 'ATTRIBUTE-PRODUCT-OTHER-BRANCH',
                'branch_id' => $otherBranch->id,
                'extra_attributes' => ['pv' => '120.5'],
            ])->assertUnprocessable()
            ->assertJsonValidationErrors(['extra_attributes.pv']);

        $this->withHeader('X-Centrix-Client', 'centrix-erp-web')
            ->postJson('/api/v1/products', [
                ...$base,
                'extra_attributes' => ['pv' => 'not-a-number'],
            ])->assertUnprocessable()
            ->assertJsonValidationErrors(['extra_attributes.pv']);

        $this->withHeader('X-Centrix-Client', 'centrix-erp-web')
            ->postJson('/api/v1/products', [
                ...$base,
                'extra_attributes' => ['unknown_field' => 'value'],
            ])->assertUnprocessable()
            ->assertJsonValidationErrors(['extra_attributes.unknown_field']);
    }

    public function test_other_clients_do_not_receive_or_enforce_product_attributes(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        ProductAttributeDefinition::query()->create([
            'organization_id' => $admin->organization_id,
            'branch_id' => $admin->branch_id,
            'attribute_key' => 'pv',
            'label' => 'PV',
            'value_type' => 'number',
            'enabled' => true,
            'is_required' => true,
            'sort_order' => 0,
        ]);

        $this->postJson('/api/v1/products', [
            'product_code' => 'ATTRIBUTE-PRODUCT-OTHER-CLIENT',
            'product_name' => 'Other Client Product',
            'subcategory_id' => 1,
            'unit_id' => 1,
            'unit_price' => 120,
            'vat_id' => 1,
            'branch_id' => $admin->branch_id,
            'catalog_scope' => 'branch',
        ])->assertCreated()
            ->assertJsonMissingPath('extra_attributes')
            ->assertJsonMissingPath('extra_attribute_labels');

        $this->getJson('/api/v1/products/ATTRIBUTE-PRODUCT-OTHER-CLIENT')
            ->assertOk()
            ->assertJsonMissingPath('extra_attributes')
            ->assertJsonMissingPath('extra_attribute_labels');

        $this->getJson('/api/v1/product-attributes?branch_id='.$admin->branch_id)
            ->assertOk()
            ->assertJsonPath('data', []);

        $this->postJson('/api/v1/products', [
            'product_code' => 'ATTRIBUTE-PRODUCT-OTHER-CLIENT-WRITE',
            'product_name' => 'Other Client Write',
            'subcategory_id' => 1,
            'unit_id' => 1,
            'unit_price' => 120,
            'vat_id' => 1,
            'branch_id' => $admin->branch_id,
            'catalog_scope' => 'branch',
            'extra_attributes' => ['pv' => '120.5'],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['extra_attributes']);
    }
}
