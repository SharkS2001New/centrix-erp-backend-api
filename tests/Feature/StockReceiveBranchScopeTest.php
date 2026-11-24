<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use App\Http\Middleware\EnsureOrganizationLicenseActive;
use Laravel\Sanctum\Sanctum;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class StockReceiveBranchScopeTest extends TestCase
{
    use RefreshesErpDatabase;

    public function test_branch_limited_user_cannot_receive_into_another_branch(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $orgId = (int) $admin->organization_id;

        $otherBranch = Branch::query()->create([
            'organization_id' => $orgId,
            'branch_code' => 'RCV-BR',
            'branch_name' => 'Receive Branch',
            'branch_type' => 'retail',
            'is_active' => true,
        ]);

        $branchUser = User::create([
            'organization_id' => $orgId,
            'branch_id' => (int) $admin->branch_id,
            'role_id' => $admin->role_id,
            'username' => 'receivebranch',
            'email' => 'receivebranch@example.com',
            'password' => bcrypt('secret'),
            'full_name' => 'Receive Branch User',
            'is_admin' => 0,
            'access_scope' => 'branch',
            'is_active' => true,
        ]);

        $product = Product::query()->whereNull('deleted_at')->firstOrFail();

        Sanctum::actingAs($branchUser);

        $this->postJson('/api/v1/inventory/receive', [
            'product_code' => $product->product_code,
            'branch_id' => $otherBranch->id,
            'units_received' => 1,
            'cost_price' => 10,
            'stock_location' => 'store',
            'invoice_number' => 'GRN-CROSS-BRANCH',
        ])->assertStatus(422)->assertJsonValidationErrors(['branch_id']);
    }

    public function test_receipt_must_be_posted_to_the_lpo_branch(): void
    {
        $this->withoutMiddleware([EnsureOrganizationLicenseActive::class]);
        $this->seedLpoStatuses();

        $admin = User::where('username', 'admin')->firstOrFail();
        $orgId = (int) $admin->organization_id;

        $otherBranch = Branch::query()->create([
            'organization_id' => $orgId,
            'branch_code' => 'RCV-BR2',
            'branch_name' => 'Receive Branch Two',
            'branch_type' => 'retail',
            'is_active' => true,
        ]);

        $supplier = Supplier::query()
            ->where('organization_id', $orgId)
            ->firstOrFail();
        $product = Product::query()->whereNull('deleted_at')->firstOrFail();

        Sanctum::actingAs($admin);

        $created = $this->postJson('/api/v1/lpo-mst/full', [
            'supplier_id' => $supplier->id,
            'branch_id' => $admin->branch_id,
            'lines' => [
                [
                    'product_code' => $product->product_code,
                    'ordered_qty' => 1,
                    'cost_price' => 10,
                ],
            ],
        ])->assertCreated()->json();

        $this->postJson('/api/v1/inventory/receive', [
            'product_code' => $product->product_code,
            'branch_id' => $otherBranch->id,
            'lpo_no' => $created['lpo_no'],
            'units_received' => 1,
            'cost_price' => 10,
            'stock_location' => 'store',
            'invoice_number' => 'GRN-WRONG-LPO-BRANCH',
        ])->assertStatus(422)->assertJsonValidationErrors(['branch_id']);
    }

    protected function seedLpoStatuses(): void
    {
        foreach (\App\Services\LpoModuleService::STATUS_LABELS as $code => $name) {
            DB::table('lpo_statuses')->updateOrInsert(
                ['status_code' => $code],
                ['status_name' => $name],
            );
        }
    }
}
