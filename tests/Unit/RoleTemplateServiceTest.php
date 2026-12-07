<?php

namespace Tests\Unit;

use App\Services\Auth\RoleTemplateService;
use App\Services\Erp\ModuleRegistry;
use Tests\TestCase;

class RoleTemplateServiceTest extends TestCase
{
    public function test_distribution_profile_includes_dispatch_coordinator(): void
    {
        $modules = ModuleRegistry::cascade(config('erp.profiles.distribution.modules'));
        $roles = app(RoleTemplateService::class)->recommendedForProfile('distribution', $modules);
        $names = array_column($roles, 'role_name');

        $this->assertContains('Dispatch Coordinator', $names);
    }

    public function test_custom_profile_excludes_cashier_without_pos(): void
    {
        $modules = ModuleRegistry::cascade([
            'sales' => true,
            'sales.backend' => true,
            'inventory' => true,
        ]);

        $roles = app(RoleTemplateService::class)->recommendedForProfile('custom', $modules);
        $names = array_column($roles, 'role_name');

        $this->assertNotContains('Cashier', $names);
        $this->assertContains('Warehouse Clerk', $names);
    }

    public function test_hotel_bar_excludes_commerce_roles(): void
    {
        $modules = ModuleRegistry::cascade(config('erp.profiles.hotel_bar.modules'));
        $roles = app(RoleTemplateService::class)->recommendedForProfile('hotel_bar', $modules);
        $names = array_column($roles, 'role_name');

        $this->assertContains('Hotel Cashier', $names);
        $this->assertNotContains('Cashier', $names);
        $this->assertNotContains('Warehouse Clerk', $names);
    }

    public function test_centrix_as_mobile_operator_is_visible_to_both_industries(): void
    {
        $roles = app(RoleTemplateService::class);

        $this->assertContains(
            'Centrix AS Mobile Operator',
            $roles->templateRoleNamesForIndustry('commerce'),
        );
        $this->assertContains(
            'Centrix AS Mobile Operator',
            $roles->templateRoleNamesForIndustry('hospitality'),
        );
    }

    public function test_intermediary_and_spa_mobile_roles_are_industry_scoped(): void
    {
        $roles = app(RoleTemplateService::class);
        $commerceRoles = $roles->templateRoleNamesForIndustry('commerce');
        $spaRoles = $roles->templateRoleNamesForIndustry('spa');
        $drivingRoles = $roles->templateRoleNamesForIndustry('driving');

        $this->assertContains('Intermediary Stock Manager', $commerceRoles);
        $this->assertContains('Intermediary Sales Representative', $commerceRoles);
        $this->assertNotContains('Intermediary Stock Manager', $spaRoles);
        $this->assertNotContains('Intermediary Sales Representative', $drivingRoles);
        $this->assertContains('SPA Mobile Operator', $spaRoles);
        $this->assertNotContains('SPA Mobile Operator', $commerceRoles);
    }
}
