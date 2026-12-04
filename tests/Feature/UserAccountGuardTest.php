<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Permission;
use App\Models\User;
use App\Services\Erp\PermissionMatrixService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class UserAccountGuardTest extends TestCase
{
    use RefreshesErpDatabase;

    public function test_user_cannot_delete_their_own_account(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $this->deleteJson("/api/v1/users/{$admin->id}")
            ->assertStatus(422)
            ->assertJsonValidationErrors(['user']);
    }

    public function test_user_cannot_disable_their_own_login(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $this->putJson("/api/v1/users/{$admin->id}", ['is_active' => false])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['is_active']);
    }

    public function test_organization_administrator_cannot_be_deleted_by_tenant_admin(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $admin->forceFill(['is_admin' => true, 'is_super_admin' => false])->save();
        $admin = $admin->fresh();

        $otherAdmin = User::create([
            'organization_id' => $admin->organization_id,
            'branch_id' => $admin->branch_id,
            'role_id' => $admin->role_id,
            'username' => 'second_admin_'.uniqid(),
            'password' => Hash::make('password'),
            'full_name' => 'Second Admin',
            'access_scope' => 'org',
            'is_admin' => true,
            'is_active' => true,
        ]);

        try {
            app(\App\Services\Auth\UserAccountGuard::class)->assertCanDelete($otherAdmin, $admin);
            $this->fail('Expected ValidationException when a tenant admin deletes another org admin.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('user', $e->errors());
        }
    }

    public function test_platform_super_admin_can_delete_organization_administrator(): void
    {
        $super = User::query()->where('is_super_admin', true)->first()
            ?? User::where('username', 'superadmin')->first();
        if (! $super) {
            $this->markTestSkipped('No platform super admin in seed data.');
        }

        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($super);

        $otherAdmin = User::create([
            'organization_id' => $admin->organization_id,
            'branch_id' => $admin->branch_id,
            'role_id' => $admin->role_id,
            'username' => 'temp_org_admin_'.uniqid(),
            'password' => Hash::make('password'),
            'full_name' => 'Temp Org Admin',
            'access_scope' => 'org',
            'is_admin' => true,
            'is_active' => true,
        ]);

        // Platform delete path uses the same guard via UserDeletionService.
        $result = app(\App\Services\Auth\UserDeletionService::class)->delete($otherAdmin, $super);
        $this->assertContains($result['mode'], ['deleted', 'archived']);
    }

    public function test_saving_user_with_non_admin_role_clears_stray_is_admin_flag(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();

        \App\Models\PlatformSubscription::query()->firstOrCreate(
            ['organization_id' => $admin->organization_id],
            [
                'status' => 'active',
                'current_period_start' => now()->subMonth()->toDateString(),
                'current_period_end' => now()->addYear()->toDateString(),
                'renewal_price' => 0,
                'amount' => 0,
                'currency' => 'KES',
            ],
        );

        Sanctum::actingAs($admin);

        $cashierRole = Role::where('role_name', 'Cashier')->firstOrFail();
        $target = User::create([
            'organization_id' => $admin->organization_id,
            'branch_id' => $admin->branch_id,
            'role_id' => $cashierRole->id,
            'username' => 'stray_admin_'.uniqid(),
            'password' => Hash::make('password'),
            'full_name' => 'Stray Admin Flag',
            'access_scope' => 'branch',
            'login_channels' => ['backoffice'],
            'is_admin' => true,
            'is_active' => true,
        ]);

        $this->putJson("/api/v1/users/{$target->id}", [
            'full_name' => 'Stray Admin Flag Fixed',
        ])
            ->assertOk()
            ->assertJsonPath('is_admin', false);

        $this->assertFalse((bool) $target->fresh()->is_admin);
    }

    public function test_organization_administrator_login_cannot_be_disabled(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $role = Role::where('role_name', 'Cashier')->firstOrFail();

        $staff = User::create([
            'organization_id' => $admin->organization_id,
            'branch_id' => $admin->branch_id,
            'role_id' => $role->id,
            'username' => 'regular_staff',
            'password' => Hash::make('password'),
            'full_name' => 'Regular Staff',
            'access_scope' => 'branch',
            'is_admin' => false,
            'is_active' => true,
        ]);

        $this->putJson("/api/v1/users/{$admin->id}", ['is_active' => false])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['is_active']);

        $this->putJson("/api/v1/users/{$staff->id}", ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('is_active', false);
    }

    public function test_regular_user_without_activity_is_deleted_permanently(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $role = Role::where('role_name', 'Cashier')->firstOrFail();

        $staff = User::create([
            'organization_id' => $admin->organization_id,
            'branch_id' => $admin->branch_id,
            'role_id' => $role->id,
            'username' => 'delete_me',
            'password' => Hash::make('password'),
            'full_name' => 'Delete Me',
            'access_scope' => 'branch',
            'is_admin' => false,
            'is_active' => true,
        ]);

        $this->deleteJson("/api/v1/users/{$staff->id}")
            ->assertOk()
            ->assertJsonPath('mode', 'deleted')
            ->assertJsonPath('message', 'User permanently deleted.');

        $this->assertDatabaseMissing('users', ['id' => $staff->id]);
    }

    public function test_regular_user_with_sales_activity_is_archived(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $role = Role::where('role_name', 'Cashier')->firstOrFail();

        $staff = User::create([
            'organization_id' => $admin->organization_id,
            'branch_id' => $admin->branch_id,
            'role_id' => $role->id,
            'username' => 'archive_me',
            'password' => Hash::make('password'),
            'full_name' => 'Archive Me',
            'access_scope' => 'branch',
            'is_admin' => false,
            'is_active' => true,
        ]);

        \Illuminate\Support\Facades\DB::table('sales')->insert([
            'order_num' => 999001,
            'branch_id' => $admin->branch_id,
            'organization_id' => $admin->organization_id,
            'channel' => 'pos',
            'payment_status' => 'paid',
            'amount_paid' => 100,
            'cashier_id' => $staff->id,
            'status' => 'paid',
            'total_vat' => 0,
            'order_total' => 100,
            'order_discount' => 0,
            'voucher_payment_amount' => 0,
            'points_payment_amount' => 0,
            'cash' => 100,
            'order_change' => 0,
            'payment_method_code' => 'CASH',
            'is_credit_sale' => 0,
            'stock_balanced' => 0,
            'receipt_printed' => 0,
            'archived' => 0,
        ]);

        $this->deleteJson("/api/v1/users/{$staff->id}")
            ->assertOk()
            ->assertJsonPath('mode', 'archived')
            ->assertJsonPath(
                'message',
                'User archived (soft deleted). Related records are retained so the account cannot be permanently removed.',
            );

        $this->assertSoftDeleted('users', ['id' => $staff->id]);
    }

    public function test_user_with_in_app_notifications_is_soft_deleted_not_hard_deleted(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $role = Role::where('role_name', 'Cashier')->firstOrFail();

        $staff = User::create([
            'organization_id' => $admin->organization_id,
            'branch_id' => $admin->branch_id,
            'role_id' => $role->id,
            'username' => 'notify_me',
            'password' => Hash::make('password'),
            'full_name' => 'Notify Me',
            'access_scope' => 'branch',
            'is_admin' => false,
            'is_active' => true,
        ]);

        \Illuminate\Support\Facades\DB::table('in_app_notifications')->insert([
            'user_id' => $staff->id,
            'organization_id' => $admin->organization_id,
            'type' => 'test',
            'title' => 'Hello',
            'message' => 'Test notification',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->deleteJson("/api/v1/users/{$staff->id}")
            ->assertOk()
            ->assertJsonPath('mode', 'archived');

        $this->assertSoftDeleted('users', ['id' => $staff->id]);
        $this->assertDatabaseHas('in_app_notifications', ['user_id' => $staff->id]);
    }

    public function test_demoting_administrator_role_to_cashier_clears_org_admin_and_revokes_tokens(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();

        \App\Models\PlatformSubscription::query()->firstOrCreate(
            ['organization_id' => $admin->organization_id],
            [
                'status' => 'active',
                'current_period_start' => now()->subMonth()->toDateString(),
                'current_period_end' => now()->addYear()->toDateString(),
                'renewal_price' => 0,
                'amount' => 0,
                'currency' => 'KES',
            ],
        );

        Sanctum::actingAs($admin);

        $adminRole = Role::where('role_name', 'Administrator')->firstOrFail();
        $cashierRole = Role::where('role_name', 'Cashier')->firstOrFail();

        $target = User::create([
            'organization_id' => $admin->organization_id,
            'branch_id' => $admin->branch_id,
            'role_id' => $adminRole->id,
            'username' => 'demote_me_'.uniqid(),
            'password' => Hash::make('password'),
            'full_name' => 'Demote Me',
            'access_scope' => 'org',
            'login_channels' => ['backoffice'],
            'is_admin' => true,
            'is_active' => true,
        ]);

        $target->createToken('test');
        $this->assertSame(1, $target->tokens()->count());

        $this->putJson("/api/v1/users/{$target->id}", [
            'role_id' => $cashierRole->id,
        ])
            ->assertOk()
            ->assertJsonPath('role_id', $cashierRole->id)
            ->assertJsonPath('is_admin', false);

        $this->assertFalse((bool) $target->fresh()->is_admin);
        $this->assertSame(0, $target->fresh()->tokens()->count());
    }

    public function test_user_can_change_their_own_role_without_losing_the_current_session(): void
    {
        PermissionMatrixService::ensure();
        $admin = User::where('username', 'admin')->firstOrFail();
        $managePermission = Permission::query()->where('permission_code', 'admin.manage')->firstOrFail();
        $viewSalesPermission = Permission::query()->where('permission_code', 'sales.view')->firstOrFail();

        $managerRole = Role::query()->create([
            'role_name' => 'Self Edit Manager '.uniqid(),
            'scope' => 'org',
            'is_active' => true,
        ]);
        DB::table('role_permissions')->insert([
            'role_id' => $managerRole->id,
            'permission_id' => $managePermission->id,
        ]);

        $limitedRole = Role::query()->create([
            'role_name' => 'Self Edit Limited '.uniqid(),
            'scope' => 'org',
            'is_active' => true,
        ]);
        DB::table('role_permissions')->insert([
            'role_id' => $limitedRole->id,
            'permission_id' => $viewSalesPermission->id,
        ]);

        $user = User::query()->create([
            'organization_id' => $admin->organization_id,
            'branch_id' => $admin->branch_id,
            'role_id' => $managerRole->id,
            'username' => 'self_role_edit_'.uniqid(),
            'password' => Hash::make('password'),
            'full_name' => 'Self Role Edit',
            'access_scope' => 'org',
            'login_channels' => ['backoffice'],
            'is_admin' => false,
            'is_active' => true,
        ]);
        $plainTextToken = $user->createToken('self-role-edit')->plainTextToken;
        $this->withToken($plainTextToken);

        $this->putJson("/api/v1/users/{$user->id}", [
            'role_id' => $limitedRole->id,
        ])->assertOk()
            ->assertJsonPath('role_id', $limitedRole->id);

        $this->assertSame($limitedRole->id, $user->fresh()->role_id);
        $this->assertSame(1, $user->fresh()->tokens()->count());

        $this->getJson('/api/v1/auth/me')->assertOk();
        $this->getJson('/api/v1/users')->assertForbidden();
    }
}
