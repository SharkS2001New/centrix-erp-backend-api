<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Services\Auth\RoleTemplateService;
use App\Services\Erp\ModuleRegistry;
use App\Services\Erp\PermissionMatrixService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RoleTemplateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        PermissionMatrixService::ensure();
    }

    public function test_production_roles_include_cashier_and_dispatch_coordinator(): void
    {
        app(RoleTemplateService::class)->ensureAllRoles();

        $this->assertNotNull(Role::query()->where('role_name', 'Cashier')->first());
        $this->assertNotNull(Role::query()->where('role_name', 'Dispatch Coordinator')->first());
        $this->assertNotNull(Role::query()->where('role_name', 'Warehouse Clerk')->first());

        $cashier = Role::query()->where('role_name', 'Cashier')->firstOrFail();
        $this->assertTrue(
            Permission::query()
                ->whereIn('permission_code', [
                    'pos.terminal.view',
                    'pos.checkout.create',
                    'sales.collect_payment.create',
                ])
                ->whereIn('id', function ($query) use ($cashier) {
                    $query->select('permission_id')
                        ->from('role_permissions')
                        ->where('role_id', $cashier->id);
                })
                ->count() === 3,
        );
        $this->assertTrue(
            Permission::query()
                ->whereIn('permission_code', [
                    'centrix_as_mobile.app.access',
                    'centrix_as_mobile.sales_card.view',
                    'centrix_as_mobile.sales_card.create',
                ])
                ->whereIn('id', function ($query) use ($cashier) {
                    $query->select('permission_id')
                        ->from('mobile_role_permissions')
                        ->where('role_id', $cashier->id);
                })
                ->count() === 3,
        );
    }

    public function test_centrix_as_mobile_operator_template_grants_app_access(): void
    {
        app(RoleTemplateService::class)->ensureAllRoles();

        $role = Role::query()
            ->where('role_name', 'Centrix AS Mobile Operator')
            ->firstOrFail();
        $permissionIds = Permission::query()
            ->where('permission_code', 'centrix_as_mobile.app.access')
            ->pluck('id');

        $this->assertNotEmpty($permissionIds);
        $this->assertDatabaseHas('mobile_role_permissions', [
            'role_id' => $role->id,
            'permission_id' => $permissionIds->first(),
        ]);

        $cardPermissionIds = Permission::query()
            ->where('module', 'centrix_as_mobile')
            ->where('permission_code', 'like', 'centrix_as_mobile.%_card.view')
            ->pluck('id');
        $this->assertCount(22, $cardPermissionIds);
        foreach (['Centrix AS Mobile Operator', 'Hotel Manager', 'Branch Manager'] as $roleName) {
            $template = Role::query()->where('role_name', $roleName)->firstOrFail();
            $this->assertSame(
                18,
                DB::table('mobile_role_permissions')
                    ->where('role_id', $template->id)
                    ->whereIn('permission_id', $cardPermissionIds)
                    ->count(),
                "$roleName should receive common Centrix AS Mobile cards without Spa-only cards.",
            );
            $createCount = DB::table('mobile_role_permissions')
                ->where('role_id', $template->id)
                ->whereIn(
                    'permission_id',
                    Permission::query()
                        ->where('permission_code', 'like', 'centrix_as_mobile.%_card.create')
                        ->pluck('id'),
                )
                ->count();
            $this->assertGreaterThan(
                10,
                $createCount,
                "$roleName should receive Centrix AS Mobile create actions, not view-only.",
            );
        }

        $hotelCashier = Role::query()->where('role_name', 'Hotel Cashier')->firstOrFail();
        $this->assertDatabaseHas('mobile_role_permissions', [
            'role_id' => $hotelCashier->id,
            'permission_id' => $permissionIds->first(),
        ]);
        $this->assertGreaterThan(
            0,
            DB::table('mobile_role_permissions')
                ->where('role_id', $hotelCashier->id)
                ->whereIn('permission_id', $cardPermissionIds)
                ->count(),
            'Hotel Cashier should receive Centrix AS Mobile card view permissions.',
        );

        $spaOperator = Role::query()->where('role_name', 'SPA Mobile Operator')->firstOrFail();
        $spaCardPermissionIds = Permission::query()
            ->whereIn('permission_code', [
                'centrix_as_mobile.queue_card.view',
                'centrix_as_mobile.staff_card.view',
                'centrix_as_mobile.staff_card.create',
            ])
            ->pluck('id');
        $this->assertCount(3, $spaCardPermissionIds);
        $this->assertSame(
            3,
            DB::table('mobile_role_permissions')
                ->where('role_id', $spaOperator->id)
                ->whereIn('permission_id', $spaCardPermissionIds)
                ->count(),
            'The SPA operator should receive the SPA-specific queue and staff card actions.',
        );
    }

    public function test_supermarket_profile_recommends_cashier_not_mobile_rep(): void
    {
        $modules = ModuleRegistry::cascade(config('erp.profiles.supermarket.modules'));
        $roles = app(RoleTemplateService::class)->recommendedForProfile('supermarket', $modules);
        $names = array_column($roles, 'role_name');

        $this->assertContains('Cashier', $names);
        $this->assertNotContains('Mobile Sales Rep', $names);
    }

    public function test_distribution_profile_recommends_dispatch_and_driver(): void
    {
        $modules = ModuleRegistry::cascade(config('erp.profiles.distribution.modules'));
        $roles = app(RoleTemplateService::class)->recommendedForProfile('distribution', $modules);
        $names = array_column($roles, 'role_name');

        $this->assertContains('Dispatch Coordinator', $names);
        $this->assertContains('Driver', $names);
    }

    public function test_custom_profile_adds_roles_from_enabled_modules(): void
    {
        $modules = ModuleRegistry::cascade([
            'sales' => true,
            'sales.backend' => true,
            'sales.pos' => true,
            'inventory' => true,
            'admin' => true,
        ]);

        $roles = app(RoleTemplateService::class)->recommendedForProfile('custom', $modules);
        $names = array_column($roles, 'role_name');

        $this->assertContains('Cashier', $names);
        $this->assertContains('Warehouse Clerk', $names);
        $this->assertNotContains('Dispatch Coordinator', $names);
    }

    public function test_hotel_bar_profile_recommends_hospitality_roles_only(): void
    {
        $modules = ModuleRegistry::cascade(config('erp.profiles.hotel_bar.modules'));
        $roles = app(RoleTemplateService::class)->recommendedForProfile('hotel_bar', $modules);
        $names = array_column($roles, 'role_name');

        $this->assertContains('Hotel Cashier', $names);
        $this->assertContains('Front Desk', $names);
        $this->assertContains('Hotel Manager', $names);
        $this->assertContains('Hotel Store Keeper', $names);
        $this->assertNotContains('Cashier', $names);
        $this->assertNotContains('Driver', $names);
        $this->assertNotContains('Mobile Sales Rep', $names);
        $this->assertNotContains('Dispatch Coordinator', $names);
        $this->assertNotContains('Branch Manager', $names);
    }

    public function test_field_manager_template_exists_separately_from_branch_manager(): void
    {
        app(RoleTemplateService::class)->ensureAllRoles();

        $this->assertNotNull(Role::query()->where('role_name', 'Branch Manager')->first());
        $this->assertNotNull(Role::query()->where('role_name', 'Field Manager')->first());
    }
}
