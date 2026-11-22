<?php

namespace Tests\Feature;

use App\Models\Supplier;
use App\Models\Branch;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class SupplierStoreAutoCodeTest extends TestCase
{
    use RefreshesErpDatabase;

    public function test_creating_supplier_without_code_auto_generates_supplier_code(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $response = $this->postJson('/api/v1/suppliers', [
            'supplier_name' => 'Auto Code Supplies Ltd',
            'phone' => '0700000099',
        ]);

        $response->assertCreated();
        $code = (string) $response->json('supplier_code');
        $this->assertNotSame('', $code);
        $this->assertMatchesRegularExpression('/^SUP-\d+$/i', $code);
        $this->assertSame('Auto Code Supplies Ltd', $response->json('supplier_name'));

        $this->assertDatabaseHas('suppliers', [
            'id' => $response->json('id'),
            'organization_id' => $admin->organization_id,
            'supplier_code' => $code,
        ]);
    }

    public function test_creating_supplier_keeps_provided_supplier_code(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $response = $this->postJson('/api/v1/suppliers', [
            'supplier_name' => 'Custom Code Co',
            'supplier_code' => 'SUP-CUSTOM-9',
        ]);

        $response->assertCreated()
            ->assertJsonPath('supplier_code', 'SUP-CUSTOM-9');
    }

    public function test_auto_generated_codes_increment_per_organization(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $max = 0;
        foreach (Supplier::query()->where('organization_id', $admin->organization_id)->pluck('supplier_code') as $code) {
            if (preg_match('/^SUP-(\d+)$/i', (string) $code, $m)) {
                $max = max($max, (int) $m[1]);
            }
        }

        $response = $this->postJson('/api/v1/suppliers', [
            'supplier_name' => 'Next Sequence Supplier',
        ]);

        $response->assertCreated();
        $expected = 'SUP-'.str_pad((string) ($max + 1), 3, '0', STR_PAD_LEFT);
        $this->assertSame($expected, $response->json('supplier_code'));
    }

    public function test_suppliers_obey_branch_scope_for_create_list_and_show(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $orgId = (int) $admin->organization_id;
        $branchTwo = Branch::query()->create([
            'organization_id' => $orgId,
            'branch_code' => 'SUP-BR2',
            'branch_name' => 'Supplier Branch Two',
            'branch_type' => 'retail',
            'is_active' => true,
        ]);

        $branchUser = User::create([
            'organization_id' => $orgId,
            'branch_id' => (int) $admin->branch_id,
            'role_id' => $admin->role_id,
            'username' => 'branchesupplier',
            'email' => 'branchesupplier@example.com',
            'password' => bcrypt('secret'),
            'full_name' => 'Branch Supplier User',
            'is_admin' => 0,
            'access_scope' => 'branch',
            'is_active' => true,
        ]);

        Sanctum::actingAs($branchUser);

        $created = $this->postJson('/api/v1/suppliers', [
            'supplier_name' => 'Assigned Supplier',
        ])->assertCreated();

        $createdId = (int) $created->json('id');
        $this->assertSame((int) $admin->branch_id, (int) $created->json('branch_id'));

        $other = Supplier::query()->create([
            'supplier_code' => 'SUP-BR2-ONLY',
            'supplier_name' => 'Other Branch Supplier',
            'organization_id' => $orgId,
            'branch_id' => $branchTwo->id,
        ]);

        $codes = collect($this->getJson('/api/v1/suppliers?per_page=200')->assertOk()->json('data'))
            ->pluck('supplier_code')
            ->all();

        $this->assertContains((string) $created->json('supplier_code'), $codes);
        $this->assertNotContains('SUP-BR2-ONLY', $codes);
        $this->getJson('/api/v1/suppliers/'.$other->id)->assertNotFound();
    }
}
