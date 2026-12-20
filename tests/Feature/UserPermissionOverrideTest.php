<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Auth\UserPermissionService;
use App\Services\Erp\PermissionMatrixService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class UserPermissionOverrideTest extends TestCase
{
    use RefreshesErpDatabase;

    public function test_user_can_deny_role_permission(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);
        PermissionMatrixService::ensure();

        $role = Role::create([
            'role_name' => 'Test Cashier',
            'scope' => 'branch',
            'is_active' => true,
        ]);

        $viewId = (int) Permission::where('permission_code', 'sales.order_queue_all.view')->value('id');
        $createId = (int) Permission::where('permission_code', 'sales.orders.create')->value('id');

        DB::table('role_permissions')->insert([
            ['role_id' => $role->id, 'permission_id' => $viewId],
            ['role_id' => $role->id, 'permission_id' => $createId],
        ]);

        $target = User::create([
            'organization_id' => $admin->organization_id,
            'branch_id' => $admin->branch_id,
            'role_id' => $role->id,
            'username' => 'limited_cashier',
            'password' => Hash::make('password'),
            'full_name' => 'Limited Cashier',
            'access_scope' => 'branch',
            'is_active' => true,
        ]);

        $this->putJson("/api/v1/users/{$target->id}/permissions", [
            'denied_permission_ids' => [(int) $createId],
            'granted_permission_ids' => [],
        ])->assertOk();

        $service = app(UserPermissionService::class);
        $this->assertTrue($service->hasPermission($target->fresh(), 'sales.order_queue_all.view'));
        $this->assertFalse($service->hasPermission($target->fresh(), 'sales.orders.create'));
    }

    public function test_user_denial_overrides_a_broad_role_alias(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);
        PermissionMatrixService::ensure();

        $role = Role::create([
            'role_name' => 'Reports Viewer',
            'scope' => 'branch',
            'is_active' => true,
        ]);
        $reportHubId = (int) Permission::where('permission_code', 'reports.view')->value('id');
        $dailySalesId = (int) Permission::where('permission_code', 'reports.daily_sales.view')->value('id');
        $this->assertGreaterThan(0, $reportHubId);
        $this->assertGreaterThan(0, $dailySalesId);
        DB::table('role_permissions')->insert([
            'role_id' => $role->id,
            'permission_id' => $reportHubId,
        ]);

        $target = User::create([
            'organization_id' => $admin->organization_id,
            'branch_id' => $admin->branch_id,
            'role_id' => $role->id,
            'username' => 'reports_deny_test',
            'password' => Hash::make('password'),
            'full_name' => 'Reports Deny Test',
            'access_scope' => 'branch',
            'is_active' => true,
        ]);
        DB::table('user_permission_overrides')->insert([
            'user_id' => $target->id,
            'permission_id' => $dailySalesId,
            'effect' => 'deny',
        ]);

        $service = app(UserPermissionService::class);
        $this->assertFalse($service->hasPermission($target->fresh(), 'reports.daily_sales.view'));
        $this->assertFalse(
            $service->permissionMapForUser($target->fresh())['reports.daily_sales.view'] ?? false,
        );
    }

    public function test_user_can_grant_extra_permission(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);
        PermissionMatrixService::ensure();

        $role = Role::create([
            'role_name' => 'View Only',
            'scope' => 'branch',
            'is_active' => true,
        ]);

        $viewId = (int) Permission::where('permission_code', 'sales.order_queue_all.view')->value('id');
        $manageId = (int) Permission::where('permission_code', 'sales.orders.approve')->value('id');

        DB::table('role_permissions')->insert([
            ['role_id' => $role->id, 'permission_id' => $viewId],
        ]);

        $target = User::create([
            'organization_id' => $admin->organization_id,
            'branch_id' => $admin->branch_id,
            'role_id' => $role->id,
            'username' => 'promoted_viewer',
            'password' => Hash::make('password'),
            'full_name' => 'Promoted Viewer',
            'access_scope' => 'branch',
            'is_active' => true,
        ]);

        $this->putJson("/api/v1/users/{$target->id}/permissions", [
            'granted_permission_ids' => [$manageId],
            'denied_permission_ids' => [],
        ])->assertOk();

        $service = app(UserPermissionService::class);
        $this->assertTrue($service->hasPermission($target->fresh(), 'sales.orders.approve'));
        $this->assertTrue($service->hasPermission($target->fresh(), 'sales.manage'));
    }

    public function test_user_permission_overrides_preserve_hidden_grants_but_ignore_new_out_of_matrix_ids(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);
        PermissionMatrixService::ensure();

        $role = Role::create([
            'role_name' => 'Scoped Override Test',
            'scope' => 'branch',
            'is_active' => true,
        ]);
        $target = User::create([
            'organization_id' => $admin->organization_id,
            'branch_id' => $admin->branch_id,
            'role_id' => $role->id,
            'username' => 'scoped_override_test',
            'password' => Hash::make('password'),
            'full_name' => 'Scoped Override Test',
            'access_scope' => 'branch',
            'is_active' => true,
        ]);

        $existingHiddenId = (int) Permission::where('permission_code', 'driving.students.view')->value('id');
        $newHiddenId = (int) Permission::where('permission_code', 'driving.lessons.view')->value('id');
        $this->assertGreaterThan(0, $existingHiddenId);
        $this->assertGreaterThan(0, $newHiddenId);
        DB::table('user_permission_overrides')->insert([
            'user_id' => $target->id,
            'permission_id' => $existingHiddenId,
            'effect' => 'grant',
        ]);

        $response = $this->putJson("/api/v1/users/{$target->id}/permissions", [
            'granted_permission_ids' => [$newHiddenId],
            'denied_permission_ids' => [],
        ])->assertOk();

        $grantedIds = $response->json('granted_permission_ids');
        $this->assertContains($existingHiddenId, $grantedIds);
        $this->assertNotContains($newHiddenId, $grantedIds);
    }

    public function test_user_roles_cannot_be_assigned_across_organizations(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $organization = Organization::findOrFail($admin->organization_id);
        $otherOrganization = Organization::create([
            'company_code' => 'RBAC'.substr(uniqid(), 0, 8),
            'org_name' => 'Other Role Tenant',
            'org_email' => 'role-tenant-'.uniqid().'@example.test',
            'primary_tel' => '0700000088',
            'org_address' => 'Nairobi',
            'deployment_profile' => 'wholesale_retail',
            'enabled_modules' => $organization->enabled_modules,
            'module_settings' => $organization->module_settings,
        ]);
        $roleInCurrentOrganization = Role::create([
            'role_name' => 'Current Tenant Role',
            'scope' => 'org',
            'organization_id' => $organization->id,
            'is_active' => true,
        ]);
        $roleInOtherOrganization = Role::create([
            'role_name' => 'Other Tenant Role',
            'scope' => 'org',
            'organization_id' => $otherOrganization->id,
            'is_active' => true,
        ]);
        $target = User::create([
            'organization_id' => $organization->id,
            'branch_id' => $admin->branch_id,
            'role_id' => $roleInCurrentOrganization->id,
            'username' => 'role_scope_target',
            'password' => Hash::make('password'),
            'full_name' => 'Role Scope Target',
            'access_scope' => 'branch',
            'is_active' => true,
        ]);

        $this->putJson("/api/v1/users/{$target->id}", [
            'role_id' => $roleInOtherOrganization->id,
        ])->assertUnprocessable()->assertJsonValidationErrors(['role_id']);

        $this->postJson('/api/v1/users', [
            'full_name' => 'Foreign Role Create',
            'username' => 'foreign_role_create',
            'email' => 'foreign_role_create@example.test',
            'password' => 'password',
            'access_scope' => 'branch',
            'role_id' => $roleInOtherOrganization->id,
            'branch_id' => $admin->branch_id,
            'login_channels' => ['backoffice'],
        ])->assertUnprocessable()->assertJsonValidationErrors(['role_id']);

        $this->postJson("/api/v1/users/{$target->id}/memberships", [
            'organization_id' => $otherOrganization->id,
            'role_id' => $roleInCurrentOrganization->id,
            'username' => 'foreign_role_membership',
            'access_scope' => 'org',
        ])->assertUnprocessable()->assertJsonValidationErrors(['role_id']);

        $this->assertSame($roleInCurrentOrganization->id, $target->fresh()->role_id);
    }
}
