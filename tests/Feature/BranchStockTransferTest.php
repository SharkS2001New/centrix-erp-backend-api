<?php

namespace Tests\Feature;

use App\Models\ActionRequest;
use App\Models\Branch;
use App\Models\BranchStockTransfer;
use App\Models\CurrentStock;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\StockReservation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class BranchStockTransferTest extends TestCase
{
    use RefreshesErpDatabase;

    public function test_branch_stock_transfer_moves_quantity_between_branches(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);

        $fromBranch = Branch::query()->findOrFail($user->branch_id);
        $toBranch = Branch::query()->create([
            'organization_id' => $user->organization_id,
            'branch_code' => 'MULTI'.substr(uniqid(), -6),
            'branch_name' => 'Multi-transfer destination',
            'branch_type' => 'retail',
            'is_active' => true,
        ]);
        $product = Product::query()->firstOrFail();
        $productCode = $product->product_code;

        CurrentStock::updateOrCreate(
            ['product_code' => $productCode, 'branch_id' => $fromBranch->id],
            ['shop_quantity' => 0, 'store_quantity' => 50],
        );
        CurrentStock::updateOrCreate(
            ['product_code' => $productCode, 'branch_id' => $toBranch->id],
            ['shop_quantity' => 0, 'store_quantity' => 10],
        );

        $beforeFrom = (float) CurrentStock::where('product_code', $productCode)
            ->where('branch_id', $fromBranch->id)
            ->value('store_quantity');
        $beforeTo = (float) CurrentStock::where('product_code', $productCode)
            ->where('branch_id', $toBranch->id)
            ->value('store_quantity');

        $this->postJson('/api/v1/inventory/branch-transfer', [
            'from_branch_id' => $fromBranch->id,
            'to_branch_id' => $toBranch->id,
            'product_code' => $productCode,
            'quantity' => 5,
            'from_location' => 'store',
            'to_location' => 'store',
            'notes' => 'Test inter-branch move',
        ])->assertCreated();

        $this->assertEquals($beforeFrom - 5, (float) CurrentStock::where('product_code', $productCode)
            ->where('branch_id', $fromBranch->id)
            ->value('store_quantity'));
        $this->assertEquals($beforeTo + 5, (float) CurrentStock::where('product_code', $productCode)
            ->where('branch_id', $toBranch->id)
            ->value('store_quantity'));

        $this->assertDatabaseHas('branch_stock_transfers', [
            'from_branch_id' => $fromBranch->id,
            'to_branch_id' => $toBranch->id,
            'product_code' => $productCode,
            'quantity' => 5,
            'status' => 'completed',
        ]);

        $record = BranchStockTransfer::query()->latest('id')->first();
        $this->assertNotNull($record);
        $this->assertDatabaseHas('inventory_transactions', [
            'branch_id' => $fromBranch->id,
            'reference_type' => 'branch_transfer',
            'reference_id' => $record->id,
        ]);
    }

    public function test_branch_stock_transfer_moves_multiple_products_atomically(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);

        $fromBranch = Branch::query()->findOrFail($user->branch_id);
        $toBranch = Branch::query()->create([
            'organization_id' => $user->organization_id,
            'branch_code' => 'MULTI'.substr(uniqid(), -6),
            'branch_name' => 'Multi-transfer destination',
            'branch_type' => 'retail',
            'is_active' => true,
        ]);
        $productCodes = ['MULTITRANSFER-A-'.uniqid(), 'MULTITRANSFER-B-'.uniqid()];
        foreach ($productCodes as $index => $productCode) {
            Product::query()->create([
                'product_code' => $productCode,
                'product_name' => 'Multi-transfer item '.($index + 1),
                'subcategory_id' => 1,
                'unit_id' => 1,
                'unit_price' => 10,
                'discount_percentage' => 0,
                'vat_id' => 1,
                'organization_id' => $user->organization_id,
                'branch_id' => $fromBranch->id,
                'manage_stock' => true,
            ]);
            CurrentStock::updateOrCreate(
                ['product_code' => $productCode, 'branch_id' => $fromBranch->id],
                ['shop_quantity' => 0, 'store_quantity' => 10],
            );
            CurrentStock::updateOrCreate(
                ['product_code' => $productCode, 'branch_id' => $toBranch->id],
                ['shop_quantity' => 0, 'store_quantity' => 2],
            );
        }

        $this->postJson('/api/v1/inventory/branch-transfer/bulk', [
            'from_branch_id' => $fromBranch->id,
            'to_branch_id' => $toBranch->id,
            'from_location' => 'store',
            'to_location' => 'store',
            'notes' => 'Multi-item transfer test',
            'items' => [
                ['product_code' => $productCodes[0], 'quantity' => 3],
                ['product_code' => $productCodes[1], 'quantity' => 4],
            ],
        ])->assertCreated()
            ->assertJsonPath('transferred_items', 2)
            ->assertJsonCount(2, 'data');

        foreach ($productCodes as $index => $productCode) {
            $quantity = $index === 0 ? 3 : 4;
            $this->assertSame(
                10.0 - $quantity,
                (float) CurrentStock::query()
                    ->where('product_code', $productCode)
                    ->where('branch_id', $fromBranch->id)
                    ->value('store_quantity'),
            );
            $this->assertSame(
                2.0 + $quantity,
                (float) CurrentStock::query()
                    ->where('product_code', $productCode)
                    ->where('branch_id', $toBranch->id)
                    ->value('store_quantity'),
            );
            $this->assertDatabaseHas('branch_stock_transfers', [
                'from_branch_id' => $fromBranch->id,
                'to_branch_id' => $toBranch->id,
                'product_code' => $productCode,
                'quantity' => $quantity,
            ]);
        }
    }

    public function test_branch_transfer_acceptance_keeps_destination_stock_pending_until_receiver_accepts(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $fromBranch = Branch::query()->findOrFail($admin->branch_id);
        $toBranch = Branch::query()->create([
            'organization_id' => $admin->organization_id,
            'branch_code' => 'ACCEPT'.substr(uniqid(), -6),
            'branch_name' => 'Acceptance destination',
            'branch_type' => 'retail',
            'is_active' => true,
        ]);
        $otherBranch = Branch::query()->create([
            'organization_id' => $admin->organization_id,
            'branch_code' => 'OTHER'.substr(uniqid(), -6),
            'branch_name' => 'Other branch',
            'branch_type' => 'retail',
            'is_active' => true,
        ]);

        $organization = Organization::query()->findOrFail($admin->organization_id);
        $settings = $organization->module_settings ?? [];
        $settings['inventory'] = array_merge($settings['inventory'] ?? [], [
            'branch_transfer_acceptance_enabled' => true,
        ]);
        $settings['notifications'] = array_merge($settings['notifications'] ?? [], [
            'in_app_notify_on_approval_request' => false,
        ]);
        $organization->update(['module_settings' => $settings]);

        $permission = Permission::query()
            ->where('permission_code', 'inventory.manage')
            ->firstOrFail();
        $role = Role::query()->create([
            'role_name' => 'Branch inventory manager '.uniqid(),
            'scope' => 'branch',
            'is_active' => true,
        ]);
        DB::table('role_permissions')->insert([
            'role_id' => $role->id,
            'permission_id' => $permission->id,
        ]);
        $receiver = User::query()->create([
            'organization_id' => $admin->organization_id,
            'branch_id' => $toBranch->id,
            'role_id' => $role->id,
            'username' => 'transfer_receiver_'.uniqid(),
            'password' => Hash::make('password'),
            'full_name' => 'Transfer Receiver',
            'access_scope' => 'branch',
            'login_channels' => ['backoffice'],
            'is_active' => true,
        ]);
        $otherManager = User::query()->create([
            'organization_id' => $admin->organization_id,
            'branch_id' => $otherBranch->id,
            'role_id' => $role->id,
            'username' => 'other_transfer_manager_'.uniqid(),
            'password' => Hash::make('password'),
            'full_name' => 'Other Transfer Manager',
            'access_scope' => 'branch',
            'login_channels' => ['backoffice'],
            'is_active' => true,
        ]);

        $productCodes = ['PENDING-A-'.uniqid(), 'PENDING-B-'.uniqid()];
        foreach ($productCodes as $index => $productCode) {
            Product::query()->create([
                'product_code' => $productCode,
                'product_name' => 'Pending transfer item '.($index + 1),
                'subcategory_id' => 1,
                'unit_id' => 1,
                'unit_price' => 10,
                'discount_percentage' => 0,
                'vat_id' => 1,
                'organization_id' => $admin->organization_id,
                'branch_id' => $fromBranch->id,
                'manage_stock' => true,
            ]);
            CurrentStock::updateOrCreate(
                ['product_code' => $productCode, 'branch_id' => $fromBranch->id],
                ['shop_quantity' => 0, 'store_quantity' => 10],
            );
            CurrentStock::updateOrCreate(
                ['product_code' => $productCode, 'branch_id' => $toBranch->id],
                ['shop_quantity' => 0, 'store_quantity' => 2],
            );
        }

        Sanctum::actingAs($admin);
        $response = $this->postJson('/api/v1/inventory/branch-transfer/bulk', [
            'from_branch_id' => $fromBranch->id,
            'to_branch_id' => $toBranch->id,
            'from_location' => 'store',
            'to_location' => 'store',
            'items' => [
                ['product_code' => $productCodes[0], 'quantity' => 3],
                ['product_code' => $productCodes[1], 'quantity' => 4],
            ],
        ])->assertCreated()
            ->assertJsonPath('message', 'Stock transfer is pending acceptance by the destination branch.');

        foreach ($productCodes as $index => $productCode) {
            $quantity = $index === 0 ? 3 : 4;
            $this->assertSame(
                10.0 - $quantity,
                (float) CurrentStock::query()
                    ->where('product_code', $productCode)
                    ->where('branch_id', $fromBranch->id)
                    ->value('store_quantity'),
            );
            $this->assertSame(
                2.0,
                (float) CurrentStock::query()
                    ->where('product_code', $productCode)
                    ->where('branch_id', $toBranch->id)
                    ->value('store_quantity'),
            );
            $this->assertDatabaseHas('branch_stock_transfers', [
                'from_branch_id' => $fromBranch->id,
                'to_branch_id' => $toBranch->id,
                'product_code' => $productCode,
                'status' => 'pending',
            ]);
        }

        $actionRequest = ActionRequest::query()
            ->where('type', 'branch_stock_transfer_acceptance')
            ->where('status', 'pending')
            ->firstOrFail();
        $this->assertSame(
            'Accept Stock transfer from '.$fromBranch->branch_name,
            $actionRequest->title,
        );
        $this->assertDatabaseHas('in_app_notifications', [
            'user_id' => $receiver->id,
            'action_request_id' => $actionRequest->id,
        ]);
        $this->assertDatabaseMissing('in_app_notifications', [
            'user_id' => $otherManager->id,
            'action_request_id' => $actionRequest->id,
        ]);

        Sanctum::actingAs($otherManager);
        $this->postJson("/api/v1/action-requests/{$actionRequest->id}/approve")
            ->assertUnprocessable();

        Sanctum::actingAs($receiver);
        $this->postJson("/api/v1/action-requests/{$actionRequest->id}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        foreach ($productCodes as $index => $productCode) {
            $quantity = $index === 0 ? 3 : 4;
            $this->assertSame(
                2.0 + $quantity,
                (float) CurrentStock::query()
                    ->where('product_code', $productCode)
                    ->where('branch_id', $toBranch->id)
                    ->value('store_quantity'),
            );
            $transfer = BranchStockTransfer::query()
                ->where('product_code', $productCode)
                ->firstOrFail();
            $this->assertSame('accepted', $transfer->status);
            $this->assertSame($receiver->id, $transfer->accepted_by);
            $this->assertNotNull($transfer->accepted_at);
        }

        $this->postJson("/api/v1/action-requests/{$actionRequest->id}/approve")
            ->assertUnprocessable();
    }

    public function test_destination_manager_can_reject_pending_branch_transfer_and_restore_source_stock(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $fromBranch = Branch::query()->findOrFail($admin->branch_id);
        $toBranch = Branch::query()->create([
            'organization_id' => $admin->organization_id,
            'branch_code' => 'REJECT'.substr(uniqid(), -6),
            'branch_name' => 'Rejection destination',
            'branch_type' => 'retail',
            'is_active' => true,
        ]);

        $organization = Organization::query()->findOrFail($admin->organization_id);
        $settings = $organization->module_settings ?? [];
        $settings['inventory'] = array_merge($settings['inventory'] ?? [], [
            'branch_transfer_acceptance_enabled' => true,
        ]);
        $settings['notifications'] = array_merge($settings['notifications'] ?? [], [
            'in_app_notify_on_approval_request' => false,
        ]);
        $organization->update(['module_settings' => $settings]);

        $permission = Permission::query()
            ->where('permission_code', 'inventory.manage')
            ->firstOrFail();
        $role = Role::query()->create([
            'role_name' => 'Branch rejection manager '.uniqid(),
            'scope' => 'branch',
            'is_active' => true,
        ]);
        DB::table('role_permissions')->insert([
            'role_id' => $role->id,
            'permission_id' => $permission->id,
        ]);
        $receiver = User::query()->create([
            'organization_id' => $admin->organization_id,
            'branch_id' => $toBranch->id,
            'role_id' => $role->id,
            'username' => 'transfer_rejector_'.uniqid(),
            'password' => Hash::make('password'),
            'full_name' => 'Transfer Rejector',
            'access_scope' => 'branch',
            'login_channels' => ['backoffice'],
            'is_active' => true,
        ]);

        $productCode = 'REJECT-'.uniqid();
        Product::query()->create([
            'product_code' => $productCode,
            'product_name' => 'Rejectable transfer item',
            'subcategory_id' => 1,
            'unit_id' => 1,
            'unit_price' => 10,
            'discount_percentage' => 0,
            'vat_id' => 1,
            'organization_id' => $admin->organization_id,
            'branch_id' => $fromBranch->id,
            'manage_stock' => true,
        ]);
        CurrentStock::updateOrCreate(
            ['product_code' => $productCode, 'branch_id' => $fromBranch->id],
            ['shop_quantity' => 0, 'store_quantity' => 10],
        );
        CurrentStock::updateOrCreate(
            ['product_code' => $productCode, 'branch_id' => $toBranch->id],
            ['shop_quantity' => 0, 'store_quantity' => 2],
        );

        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/inventory/branch-transfer/bulk', [
            'from_branch_id' => $fromBranch->id,
            'to_branch_id' => $toBranch->id,
            'from_location' => 'store',
            'to_location' => 'store',
            'items' => [['product_code' => $productCode, 'quantity' => 3]],
        ])->assertCreated();

        $transfer = BranchStockTransfer::query()
            ->where('product_code', $productCode)
            ->firstOrFail();
        $actionRequest = ActionRequest::query()
            ->where('type', 'branch_stock_transfer_acceptance')
            ->where('reference_id', $transfer->id)
            ->where('status', 'pending')
            ->firstOrFail();

        Sanctum::actingAs($receiver);
        $this->postJson("/api/v1/action-requests/{$actionRequest->id}/reject", [
            'reason' => 'Incorrect destination',
        ])->assertOk()
            ->assertJsonPath('data.status', 'rejected');

        $this->assertSame(
            10.0,
            (float) CurrentStock::query()
                ->where('product_code', $productCode)
                ->where('branch_id', $fromBranch->id)
                ->value('store_quantity'),
        );
        $this->assertSame(
            2.0,
            (float) CurrentStock::query()
                ->where('product_code', $productCode)
                ->where('branch_id', $toBranch->id)
                ->value('store_quantity'),
        );
        $this->assertSame('rejected', $transfer->fresh()->status);
        $this->assertDatabaseHas('inventory_transactions', [
            'branch_id' => $fromBranch->id,
            'product_code' => $productCode,
            'reference_type' => 'branch_transfer_reversal',
            'reference_id' => $transfer->id,
            'quantity_change' => 3,
        ]);
        $this->assertDatabaseHas('approval_actions', [
            'action_request_id' => $actionRequest->id,
            'action' => 'rejected',
            'comment' => 'Incorrect destination',
        ]);
        $this->assertNotNull(
            DB::table('in_app_notifications')
                ->where('action_request_id', $actionRequest->id)
                ->where('user_id', $receiver->id)
                ->value('resolved_at'),
        );
    }

    public function test_multi_item_branch_transfer_rolls_back_when_any_item_lacks_stock(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);

        $fromBranch = Branch::query()->findOrFail($user->branch_id);
        $toBranch = Branch::query()->create([
            'organization_id' => $user->organization_id,
            'branch_code' => 'ROLLBACK'.substr(uniqid(), -6),
            'branch_name' => 'Multi-transfer rollback destination',
            'branch_type' => 'retail',
            'is_active' => true,
        ]);
        $productCodes = ['MULTIROLLBACK-A-'.uniqid(), 'MULTIROLLBACK-B-'.uniqid()];
        foreach ($productCodes as $index => $productCode) {
            Product::query()->create([
                'product_code' => $productCode,
                'product_name' => 'Multi-transfer rollback item '.($index + 1),
                'subcategory_id' => 1,
                'unit_id' => 1,
                'unit_price' => 10,
                'discount_percentage' => 0,
                'vat_id' => 1,
                'organization_id' => $user->organization_id,
                'branch_id' => $fromBranch->id,
                'manage_stock' => true,
            ]);
            CurrentStock::updateOrCreate(
                ['product_code' => $productCode, 'branch_id' => $fromBranch->id],
                ['shop_quantity' => 0, 'store_quantity' => $index === 0 ? 10 : 1],
            );
        }

        $this->postJson('/api/v1/inventory/branch-transfer/bulk', [
            'from_branch_id' => $fromBranch->id,
            'to_branch_id' => $toBranch->id,
            'from_location' => 'store',
            'to_location' => 'store',
            'items' => [
                ['product_code' => $productCodes[0], 'quantity' => 3],
                ['product_code' => $productCodes[1], 'quantity' => 2],
            ],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['items']);

        foreach ($productCodes as $index => $productCode) {
            $this->assertSame(
                $index === 0 ? 10.0 : 1.0,
                (float) CurrentStock::query()
                    ->where('product_code', $productCode)
                    ->where('branch_id', $fromBranch->id)
                    ->value('store_quantity'),
            );
            $this->assertDatabaseMissing('branch_stock_transfers', [
                'from_branch_id' => $fromBranch->id,
                'to_branch_id' => $toBranch->id,
                'product_code' => $productCode,
            ]);
        }
    }

    public function test_transfer_create_permission_can_post_inter_branch_transfer(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $fromBranch = Branch::query()
            ->where('organization_id', $admin->organization_id)
            ->orderBy('id')
            ->firstOrFail();
        $toBranch = Branch::query()->create([
            'organization_id' => $admin->organization_id,
            'branch_code' => 'TRC'.substr(uniqid(), -6),
            'branch_name' => 'Transfer Permission Destination',
            'branch_type' => 'retail',
            'is_active' => true,
        ]);

        $permission = Permission::query()
            ->where('permission_code', 'inventory.transfers.create')
            ->firstOrFail();
        $role = Role::query()->create([
            'role_name' => 'Branch Transfer '.uniqid(),
            'scope' => 'org',
            'is_active' => true,
        ]);
        DB::table('role_permissions')->insert([
            'role_id' => $role->id,
            'permission_id' => $permission->id,
        ]);
        $user = User::query()->create([
            'organization_id' => $admin->organization_id,
            'branch_id' => $fromBranch->id,
            'role_id' => $role->id,
            'username' => 'branch_transfer_'.uniqid(),
            'password' => Hash::make('password'),
            'full_name' => 'Branch Transfer User',
            'access_scope' => 'branch',
            'login_channels' => ['backoffice'],
            'is_active' => true,
        ]);
        $product = Product::query()
            ->where('organization_id', $admin->organization_id)
            ->firstOrFail();
        CurrentStock::updateOrCreate(
            ['product_code' => $product->product_code, 'branch_id' => $fromBranch->id],
            ['shop_quantity' => 5, 'store_quantity' => 5],
        );

        Sanctum::actingAs($user);
        $this->postJson('/api/v1/inventory/branch-transfer', [
            'from_branch_id' => $toBranch->id,
            'to_branch_id' => $fromBranch->id,
            'product_code' => $product->product_code,
            'quantity' => 1,
            'from_location' => 'store',
            'to_location' => 'store',
        ])->assertForbidden();

        $this->postJson('/api/v1/inventory/branch-transfer', [
            'from_branch_id' => $fromBranch->id,
            'to_branch_id' => $toBranch->id,
            'product_code' => $product->product_code,
            'quantity' => 1,
            'from_location' => 'store',
            'to_location' => 'store',
        ])->assertCreated();
    }

    public function test_bulk_product_move_assigns_destination_and_transfers_source_locations(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);

        $fromBranchId = (int) $user->branch_id;
        $toBranch = Branch::query()->create([
            'organization_id' => $user->organization_id,
            'branch_code' => 'BULKMOVE',
            'branch_name' => 'Bulk Move Destination',
            'branch_type' => 'retail',
            'is_active' => true,
        ]);
        $productCode = 'BULKMOVE001';
        Product::query()->create([
            'product_code' => $productCode,
            'product_name' => 'Bulk Move Item',
            'subcategory_id' => 1,
            'unit_id' => 1,
            'unit_price' => 10,
            'discount_percentage' => 0,
            'vat_id' => 1,
            'organization_id' => $user->organization_id,
            'branch_id' => $fromBranchId,
            'manage_stock' => true,
        ]);
        CurrentStock::updateOrCreate(
            ['product_code' => $productCode, 'branch_id' => $fromBranchId],
            ['shop_quantity' => 12, 'store_quantity' => 3],
        );
        CurrentStock::updateOrCreate(
            ['product_code' => $productCode, 'branch_id' => $toBranch->id],
            ['shop_quantity' => 2, 'store_quantity' => 7],
        );

        $this->postJson('/api/v1/inventory/branch-transfer/products', [
            'from_branch_id' => $fromBranchId,
            'to_branch_id' => $toBranch->id,
            'product_codes' => [$productCode],
        ])->assertOk()
            ->assertJsonPath('moved_products', 1)
            ->assertJsonPath('stock_transfers', 2)
            ->assertJsonPath('destination_branch_id', $toBranch->id);

        $this->assertSame(
            (int) $toBranch->id,
            (int) Product::query()
                ->where('organization_id', $user->organization_id)
                ->where('product_code', $productCode)
                ->value('branch_id'),
        );
        $this->assertSame(
            0.0,
            (float) CurrentStock::query()
                ->where('product_code', $productCode)
                ->where('branch_id', $fromBranchId)
                ->value('shop_quantity'),
        );
        $this->assertSame(
            0.0,
            (float) CurrentStock::query()
                ->where('product_code', $productCode)
                ->where('branch_id', $fromBranchId)
                ->value('store_quantity'),
        );
        $destinationStock = CurrentStock::query()
            ->where('product_code', $productCode)
            ->where('branch_id', $toBranch->id)
            ->firstOrFail();
        $this->assertSame(14.0, (float) $destinationStock->shop_quantity);
        $this->assertSame(10.0, (float) $destinationStock->store_quantity);
    }

    public function test_bulk_assignment_assigns_unassigned_products_without_moving_stock(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);

        $branchId = (int) $user->branch_id;
        $toBranch = Branch::query()->create([
            'organization_id' => $user->organization_id,
            'branch_code' => 'BULKASGN',
            'branch_name' => 'Bulk Assignment Destination',
            'branch_type' => 'retail',
            'is_active' => true,
        ]);
        $productCode = 'BULKASGN001';
        Product::query()->create([
            'product_code' => $productCode,
            'product_name' => 'Unassigned Bulk Item',
            'subcategory_id' => 1,
            'unit_id' => 1,
            'unit_price' => 10,
            'discount_percentage' => 0,
            'vat_id' => 1,
            'organization_id' => $user->organization_id,
            'branch_id' => null,
            'manage_stock' => true,
        ]);
        CurrentStock::updateOrCreate(
            ['product_code' => $productCode, 'branch_id' => $branchId],
            ['shop_quantity' => 5, 'store_quantity' => 2],
        );

        $this->postJson('/api/v1/products/assign-unassigned-branch', [
            'to_branch_id' => $toBranch->id,
            'product_codes' => [$productCode],
        ])->assertOk()
            ->assertJsonPath('assigned_products', 1)
            ->assertJsonPath('stock_transfers', 0)
            ->assertJsonPath('destination_branch_id', $toBranch->id);

        $this->assertSame(
            (int) $toBranch->id,
            (int) Product::query()
                ->where('organization_id', $user->organization_id)
                ->where('product_code', $productCode)
                ->value('branch_id'),
        );
        $this->assertSame(5.0, (float) CurrentStock::query()
            ->where('product_code', $productCode)
            ->where('branch_id', $branchId)
            ->value('shop_quantity'));
        $this->assertSame(2.0, (float) CurrentStock::query()
            ->where('product_code', $productCode)
            ->where('branch_id', $branchId)
            ->value('store_quantity'));
        $this->assertDatabaseMissing('branch_stock_transfers', [
            'product_code' => $productCode,
        ]);
    }

    public function test_bulk_assignment_rejects_products_already_assigned_to_a_branch(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);

        $toBranch = Branch::query()->create([
            'organization_id' => $user->organization_id,
            'branch_code' => 'BULKASG2',
            'branch_name' => 'Bulk Assignment Destination Two',
            'branch_type' => 'retail',
            'is_active' => true,
        ]);
        $productCode = 'BULKASGN002';
        Product::query()->create([
            'product_code' => $productCode,
            'product_name' => 'Already Assigned Bulk Item',
            'subcategory_id' => 1,
            'unit_id' => 1,
            'unit_price' => 10,
            'discount_percentage' => 0,
            'vat_id' => 1,
            'organization_id' => $user->organization_id,
            'branch_id' => $user->branch_id,
            'manage_stock' => true,
        ]);

        $this->postJson('/api/v1/inventory/branch-transfer/products', [
            'operation' => 'assign_unassigned',
            'to_branch_id' => $toBranch->id,
            'product_codes' => [$productCode],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['product_codes']);

        $this->assertSame(
            (int) $user->branch_id,
            (int) Product::query()
                ->where('organization_id', $user->organization_id)
                ->where('product_code', $productCode)
                ->value('branch_id'),
        );
    }

    public function test_bulk_product_move_rejects_products_with_active_reservations(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);

        $fromBranchId = (int) $user->branch_id;
        $toBranch = Branch::query()->create([
            'organization_id' => $user->organization_id,
            'branch_code' => 'BULKRES',
            'branch_name' => 'Bulk Reservation Destination',
            'branch_type' => 'retail',
            'is_active' => true,
        ]);
        $productCode = 'BULKRES001';
        Product::query()->create([
            'product_code' => $productCode,
            'product_name' => 'Reserved Bulk Item',
            'subcategory_id' => 1,
            'unit_id' => 1,
            'unit_price' => 10,
            'discount_percentage' => 0,
            'vat_id' => 1,
            'organization_id' => $user->organization_id,
            'branch_id' => $fromBranchId,
            'manage_stock' => true,
        ]);
        CurrentStock::updateOrCreate(
            ['product_code' => $productCode, 'branch_id' => $fromBranchId],
            ['shop_quantity' => 10, 'store_quantity' => 0],
        );
        StockReservation::query()->create([
            'organization_id' => $user->organization_id,
            'branch_id' => $fromBranchId,
            'product_code' => $productCode,
            'stock_location' => 'shop',
            'quantity' => 2,
            'reserved_by' => $user->id,
            'expires_at' => now()->addMinutes(10),
        ]);

        $this->postJson('/api/v1/inventory/branch-transfer/products', [
            'from_branch_id' => $fromBranchId,
            'to_branch_id' => $toBranch->id,
            'product_codes' => [$productCode],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['product_codes']);

        $this->assertSame(
            $fromBranchId,
            (int) Product::query()
                ->where('organization_id', $user->organization_id)
                ->where('product_code', $productCode)
                ->value('branch_id'),
        );
        $this->assertSame(
            10.0,
            (float) CurrentStock::query()
                ->where('product_code', $productCode)
                ->where('branch_id', $fromBranchId)
                ->value('shop_quantity'),
        );
        $this->assertDatabaseMissing('branch_stock_transfers', [
            'product_code' => $productCode,
            'from_branch_id' => $fromBranchId,
            'to_branch_id' => $toBranch->id,
        ]);
    }
}
