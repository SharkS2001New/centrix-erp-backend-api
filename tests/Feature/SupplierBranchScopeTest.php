<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureOrganizationLicenseActive;
use App\Models\Branch;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use App\Services\LpoModuleService;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class SupplierBranchScopeTest extends TestCase
{
    use RefreshesErpDatabase;

    public function test_branch_limited_user_only_sees_own_branch_purchase_history(): void
    {
        $this->withoutMiddleware([EnsureOrganizationLicenseActive::class]);
        $this->seedLpoStatuses();

        $admin = User::where('username', 'admin')->firstOrFail();
        $orgId = (int) $admin->organization_id;
        $hqBranchId = (int) $admin->branch_id;

        $otherBranch = Branch::query()->create([
            'organization_id' => $orgId,
            'branch_code' => 'SUP-BR',
            'branch_name' => 'Supplier Branch',
            'branch_type' => 'retail',
            'is_active' => true,
        ]);

        $supplier = Supplier::where('supplier_code', 'SUP-001')->firstOrFail();
        $product = Product::firstOrFail();

        Sanctum::actingAs($admin);

        $hqLpo = $this->postJson('/api/v1/lpo-mst/full', [
            'supplier_id' => $supplier->id,
            'branch_id' => $hqBranchId,
            'lines' => [[
                'product_code' => $product->product_code,
                'ordered_qty' => 1,
                'cost_price' => 100,
            ]],
        ])->assertCreated()->json('lpo_no');

        $otherLpo = $this->postJson('/api/v1/lpo-mst/full', [
            'supplier_id' => $supplier->id,
            'branch_id' => $otherBranch->id,
            'lines' => [[
                'product_code' => $product->product_code,
                'ordered_qty' => 1,
                'cost_price' => 100,
            ]],
        ])->assertCreated()->json('lpo_no');

        $branchUser = User::create([
            'organization_id' => $orgId,
            'branch_id' => $hqBranchId,
            'role_id' => $admin->role_id,
            'username' => 'supplierbranch',
            'email' => 'supplierbranch@example.com',
            'password' => bcrypt('secret'),
            'full_name' => 'Supplier Branch User',
            'is_admin' => 0,
            'access_scope' => 'branch',
            'is_active' => true,
        ]);

        Sanctum::actingAs($branchUser);

        $purchases = collect(
            $this->getJson('/api/v1/suppliers/'.$supplier->id.'/summary')
                ->assertOk()
                ->json('purchases'),
        )->pluck('lpo_no')->map(fn ($no) => (int) $no)->all();

        $this->assertContains((int) $hqLpo, $purchases);
        $this->assertNotContains((int) $otherLpo, $purchases);

        Sanctum::actingAs($admin);

        $adminPurchases = collect(
            $this->getJson('/api/v1/suppliers/'.$supplier->id.'/summary')
                ->assertOk()
                ->json('purchases'),
        )->pluck('lpo_no')->map(fn ($no) => (int) $no)->all();

        $this->assertContains((int) $hqLpo, $adminPurchases);
        $this->assertContains((int) $otherLpo, $adminPurchases);
    }

    protected function seedLpoStatuses(): void
    {
        foreach (LpoModuleService::STATUS_LABELS as $code => $name) {
            DB::table('lpo_statuses')->updateOrInsert(
                ['status_code' => $code],
                ['status_name' => $name],
            );
        }
    }
}
