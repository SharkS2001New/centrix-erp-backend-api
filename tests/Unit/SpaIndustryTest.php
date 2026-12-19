<?php

namespace Tests\Unit;

use App\Services\Erp\ApplicationProvisioner;
use App\Services\Erp\CapabilityGate;
use App\Services\Erp\IndustryRegistry;
use App\Services\Erp\SetupProfileMenuService;
use App\Models\Organization;
use Tests\TestCase;

class SpaIndustryTest extends TestCase
{
    public function test_spa_and_kinyozi_is_an_industry_with_its_own_setup(): void
    {
        $ids = array_column(IndustryRegistry::optionsPayload(), 'id');

        $this->assertContains('spa', $ids);
        $this->assertSame('SPA, Salon & Kinyozi', IndustryRegistry::labelForIndustry('spa'));
        $this->assertSame('spa', IndustryRegistry::industryForProfile('spa_kinyozi'));
        $this->assertSame(
            ['spa'],
            app(SetupProfileMenuService::class)->applicationIdsForIndustry('spa'),
        );
        $this->assertContains(
            'centrix_as_mobile',
            config('erp_industries.definitions.spa.permission_application_ids'),
        );
        $this->assertSame(
            ['SPA / Salon / Kinyozi', 'Barbershop', 'Nail Art Shop'],
            app(SetupProfileMenuService::class)->businessTypesForProfile('spa_kinyozi'),
        );
    }

    public function test_services_and_labour_is_one_platform_application(): void
    {
        $ids = array_column(app(ApplicationProvisioner::class)->optionsPayload(), 'id');
        $this->assertContains('services_labour', $ids);

        $modules = app(ApplicationProvisioner::class)->enabledModulesFromApplications([
            'services_labour' => true,
        ]);
        $this->assertTrue($modules['service_sales'] ?? false);

        $modules = app(ApplicationProvisioner::class)->enabledModulesFromApplications([
            'services_labour' => false,
        ]);
        $this->assertFalse($modules['service_sales'] ?? false);
    }

    public function test_spa_setup_enables_admin_and_payroll_without_retail_or_hotel_tills(): void
    {
        $profile = config('erp.profiles.spa_kinyozi');
        $this->assertSame(['spa', 'services_labour'], $profile['application_ids']);

        $modules = $profile['modules'];
        $apps = app(ApplicationProvisioner::class)->applicationsFromProfileModules($modules);

        $this->assertTrue($apps['spa']);
        $this->assertFalse($apps['pos']);
        $this->assertFalse($apps['backoffice']);
        $this->assertFalse($apps['hotel_bar_pos']);
        $this->assertFalse($apps['hospitality_backoffice']);
        $this->assertTrue($modules['admin']);
        $this->assertTrue($modules['hr_payroll']);

        $fromApps = app(ApplicationProvisioner::class)->enabledModulesFromApplications(
            ['spa' => true, 'admin' => false],
            false,
        );
        $this->assertTrue($fromApps['spa'] ?? false);
        $this->assertFalse($fromApps['admin'] ?? false);
        $this->assertFalse($fromApps['hr_payroll'] ?? false);
    }

    public function test_spa_capability_includes_admin_and_staff_payroll_without_enabling_those_modules(): void
    {
        $org = new Organization([
            'deployment_profile' => 'spa_kinyozi',
            'enabled_modules' => ['spa' => true],
        ]);
        $gate = new CapabilityGate($org);

        $this->assertTrue($gate->enabled('spa'));
        $this->assertTrue($gate->enabled('admin'));
        $this->assertTrue($gate->enabled('hr_payroll'));
        $this->assertTrue($gate->enabled('hr_payroll.reports'));
        $this->assertFalse($gate->selfEnabled('admin'));
        $this->assertFalse($gate->selfEnabled('hr_payroll'));
    }

    public function test_spa_organization_can_enable_centrix_as_mobile_and_platform_can_disable_it(): void
    {
        $org = new Organization([
            'deployment_profile' => 'spa_kinyozi',
            'enabled_modules' => ['spa' => true],
            'module_settings' => [
                'sales' => ['enable_centrix_as_mobile' => true],
            ],
        ]);
        $gate = new CapabilityGate($org);

        $this->assertContains('centrix_as_mobile', $gate->allowedLoginChannels());

        $org->module_settings = [
            'sales' => ['enable_centrix_as_mobile' => false],
        ];
        $gate = new CapabilityGate($org);
        $this->assertNotContains('centrix_as_mobile', $gate->allowedLoginChannels());
    }
}
