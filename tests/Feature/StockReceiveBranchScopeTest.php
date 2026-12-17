<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\CurrentStock;
use App\Models\Organization;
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

    public function test_branch_limited_user_defaults_receipts_and_stock_takes_to_assigned_branch(): void
    {
        $this->withoutMiddleware([EnsureOrganizationLicenseActive::class]);
        $admin = User::where('username', 'admin')->firstOrFail();
        $organization = Organization::query()->findOrFail($admin->organization_id);
        $settings = $organization->module_settings ?? [];
        $settings['sales']['allow_sell_from_shop'] = true;
        $settings['sales']['allow_sell_from_store'] = true;
        $settings['sales']['retail_shop_wholesale_store_stock'] = true;
        $organization->update([
            'deployment_profile' => 'wholesale_retail',
            'module_settings' => $settings,
        ]);
        $branchUser = User::create([
            'organization_id' => $admin->organization_id,
            'branch_id' => $admin->branch_id,
            'role_id' => $admin->role_id,
            'username' => 'receivebranchdefault',
            'email' => 'receivebranchdefault@example.com',
            'password' => bcrypt('secret'),
            'full_name' => 'Receive Branch Default User',
            'is_admin' => 0,
            'access_scope' => 'branch',
            'is_active' => true,
        ]);
        $product = Product::query()->whereNull('deleted_at')->firstOrFail();
        $product->update([
            'manage_stock' => true,
            'track_imei' => false,
        ]);
        CurrentStock::query()->updateOrCreate(
            ['product_code' => $product->product_code, 'branch_id' => $admin->branch_id],
            ['shop_quantity' => 0, 'store_quantity' => 0],
        );

        Sanctum::actingAs($branchUser);

        $receipt = $this->postJson('/api/v1/inventory/receive', [
            'product_code' => $product->product_code,
            'units_received' => 2,
            'cost_price' => 10,
            'stock_location' => 'store',
            'invoice_number' => 'GRN-BRANCH-DEFAULT',
        ])->assertCreated()->json();

        $this->assertDatabaseHas('stock_receipts', [
            'id' => $receipt['id'],
            'branch_id' => $admin->branch_id,
            'stock_location' => 'store',
        ]);
        $this->assertDatabaseHas('inventory_transactions', [
            'reference_type' => 'stock_receipt',
            'reference_id' => $receipt['id'],
            'branch_id' => $admin->branch_id,
            'stock_location' => 'store',
            'quantity_after' => 2,
        ]);
        $this->assertDatabaseHas('current_stock', [
            'product_code' => $product->product_code,
            'branch_id' => $admin->branch_id,
            'store_quantity' => 2,
        ]);
        $productResponse = $this->getJson('/api/v1/products/'.rawurlencode($product->product_code))
            ->assertOk();
        $this->assertEquals(2, (float) $productResponse->json('stock_in_store'), json_encode($productResponse->json()));

        $this->postJson('/api/v1/stock-take-sessions', [
            'session_code' => 'ST-BRANCH-DEFAULT-'.uniqid(),
            'stock_location' => 'store',
            'status' => 'in_progress',
            'started_by' => $branchUser->id,
        ])->assertCreated()
            ->assertJsonPath('branch_id', $admin->branch_id);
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
