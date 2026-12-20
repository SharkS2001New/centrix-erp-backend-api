<?php

namespace Tests\Unit;

use App\Models\Organization;
use App\Services\Erp\ApplicationProvisioner;
use App\Services\Erp\CapabilityGate;
use App\Services\OrganizationProvisioningService;
use App\Services\Platform\OrganizationLicenseService;
use App\Services\Platform\PackageFeatureCatalog;
use Tests\TestCase;

class CapabilityGateApplicationOverridesTest extends TestCase
{
    /**
     * Unsaved DEMO orgs resolve as unpaid/free and package entitlements hide apps.
     * Use the platform company code so these tests cover module-map behaviour only.
     */
    protected function organization(array $attributes): Organization
    {
        return new Organization(array_merge([
            'company_code' => (string) config('erp.platform_company_code', 'PLATFORM'),
            'module_settings' => [],
        ], $attributes));
    }

    public function test_sparse_enabled_modules_do_not_reenable_profile_applications(): void
    {
        $provisioner = new ApplicationProvisioner;
        $modules = $provisioner->enabledModulesFromApplications([
            'pos' => false,
            'backoffice' => true,
            'distribution' => false,
            'accounting' => false,
            'hr' => false,
            'admin' => false,
        ]);

        $normalized = app(OrganizationProvisioningService::class)->normalizeEnabledModules($modules);

        $org = $this->organization([
            'deployment_profile' => 'wholesale_retail',
            'enabled_modules' => $normalized,
        ]);

        $gate = app(CapabilityGate::class)->forOrganization($org);
        $applications = $provisioner->applicationsFromEnabledModules($gate->allModules());

        $this->assertTrue($applications['backoffice']);
        $this->assertFalse($applications['pos']);
        $this->assertFalse($applications['accounting']);
        $this->assertFalse($applications['hr']);
        $this->assertFalse($applications['distribution']);
        $this->assertFalse($applications['admin']);
        $this->assertFalse($gate->enabled('accounting'));
        $this->assertFalse($gate->enabled('hr_payroll'));
        $this->assertFalse($gate->enabled('admin'));
        $this->assertTrue($gate->enabled('sales.backend'));
        $this->assertTrue($gate->enabled('inventory'));
    }

    public function test_sales_behavior_setting_overrides_service_sales_application_module(): void
    {
        $enabled = $this->organization([
            'deployment_profile' => 'distribution',
            'enabled_modules' => ['sales' => true, 'sales.mobile' => true, 'distribution' => true],
            'module_settings' => ['sales' => ['service_sales_enabled' => true]],
        ]);
        $enabledGate = app(CapabilityGate::class)->forOrganization($enabled);

        $this->assertTrue($enabledGate->serviceSalesEnabled());
        $this->assertTrue($enabledGate->casualEarningsEnabled());
        $this->assertTrue($enabledGate->allModules()['service_sales']);
        $this->assertArrayNotHasKey(
            'services_labour',
            (new ApplicationProvisioner)->applicationsFromEnabledModules($enabledGate->allModules()),
        );

        $disabled = $this->organization([
            'deployment_profile' => 'wholesale_retail',
            'enabled_modules' => ['sales' => true, 'service_sales' => true],
            'module_settings' => ['sales' => ['service_sales_enabled' => false]],
        ]);
        $disabledGate = app(CapabilityGate::class)->forOrganization($disabled);

        $this->assertFalse($disabledGate->serviceSalesEnabled());
        $this->assertFalse($disabledGate->allModules()['service_sales']);

        $legacy = $this->organization([
            'deployment_profile' => 'wholesale_retail',
            'enabled_modules' => ['sales' => true, 'service_sales' => true],
        ]);
        $legacyGate = app(CapabilityGate::class)->forOrganization($legacy);

        $this->assertFalse($legacyGate->serviceSalesEnabled());
        $this->assertFalse($legacyGate->allModules()['service_sales']);

        $casualDisabled = $this->organization([
            'deployment_profile' => 'wholesale_retail',
            'enabled_modules' => ['sales' => true, 'service_sales' => true],
            'module_settings' => [
                'sales' => [
                    'service_sales_enabled' => true,
                    'casual_earnings_enabled' => false,
                ],
            ],
        ]);
        $this->assertFalse(
            app(CapabilityGate::class)
                ->forOrganization($casualDisabled)
                ->casualEarningsEnabled(),
        );
    }

    public function test_null_enabled_modules_falls_back_to_deployment_profile(): void
    {
        $org = $this->organization([
            'deployment_profile' => 'wholesale_retail',
            'enabled_modules' => null,
        ]);

        $gate = app(CapabilityGate::class)->forOrganization($org);

        $this->assertTrue($gate->enabled('accounting'));
        $this->assertTrue($gate->enabled('hr_payroll'));
        $this->assertTrue($gate->enabled('admin'));
    }

    public function test_null_enabled_modules_hotel_bar_does_not_enable_accounting_by_default(): void
    {
        $org = $this->organization([
            'deployment_profile' => 'hotel_bar',
            'enabled_modules' => null,
        ]);

        $gate = app(CapabilityGate::class)->forOrganization($org);

        $this->assertTrue($gate->enabled('hospitality.bar_pos'));
        $this->assertTrue($gate->enabled('hospitality.backend'));
        $this->assertTrue($gate->enabled('admin'));
        $this->assertFalse($gate->enabled('accounting'));
        $this->assertFalse($gate->enabled('hr_payroll'));
    }

    public function test_sparse_distribution_without_sales_mobile_stays_enabled(): void
    {
        $org = $this->organization([
            'deployment_profile' => 'distribution',
            'enabled_modules' => [
                'sales' => true,
                'sales.backend' => true,
                'sales.dashboard' => true,
                'sales.reports' => true,
                'inventory' => true,
                'customers_suppliers' => true,
                'distribution' => true,
                'distribution.dashboard' => true,
                'distribution.reports' => true,
                'admin' => true,
            ],
        ]);

        $gate = app(CapabilityGate::class)->forOrganization($org);

        $this->assertTrue($gate->enabled('distribution'));
        $this->assertTrue($gate->enabled('sales.mobile'));
        $this->assertTrue($gate->enabled('customers_suppliers'));
        $this->assertTrue($gate->distributionOpsEnabled());
    }

    public function test_explicit_org_modules_are_not_blocked_by_package_ceiling(): void
    {
        // Tenant company code so CapabilityGate evaluates package entitlements.
        $org = new Organization([
            'company_code' => 'TENANT1',
            'deployment_profile' => 'small_shop',
            'module_settings' => [],
            'enabled_modules' => [
                'sales' => true,
                'sales.backend' => true,
                'sales.dashboard' => true,
                'sales.reports' => true,
                'inventory' => true,
                'customers_suppliers' => true,
                'accounting' => true,
                'accounting.dashboard' => true,
                'accounting.reports' => true,
                'admin' => true,
            ],
        ]);

        $gate = app(CapabilityGate::class)->forOrganization($org);

        $this->assertTrue($gate->enabled('accounting'));
        $this->assertTrue($gate->enabled('sales.backend'));
        $this->assertFalse($gate->enabled('hr_payroll'));
    }

    public function test_explicitly_disabled_application_overrides_package_inclusion(): void
    {
        $this->mockPackageIncludingPos();

        $org = $this->organization([
            'id' => 987654,
            'company_code' => 'TENANT_POS',
            'deployment_profile' => 'wholesale_retail',
            'enabled_modules' => [
                'sales' => true,
                'sales.backend' => true,
            ],
        ]);

        $gate = app(CapabilityGate::class)->forOrganization($org);

        $this->assertFalse($gate->enabled('sales.pos'));
    }

    public function test_explicitly_disabled_backoffice_section_overrides_package_inclusion(): void
    {
        $this->mock(OrganizationLicenseService::class, function ($mock): void {
            $mock->shouldReceive('resolveForOrganization')->andReturn(['status' => 'active']);
            $mock->shouldReceive('accessMode')->andReturn('full');
            $mock->shouldReceive('usesPackageOne')->andReturn(false);
        });
        $this->mock(PackageFeatureCatalog::class, function ($mock): void {
            $mock->shouldReceive('packageFor')->andReturn([
                'modules' => ['backoffice'],
                'features' => ['backoffice' => ['investors']],
            ]);
            $mock->shouldReceive('backofficeSections')
                ->andReturn(['investors']);
        });

        $org = $this->organization([
            'id' => 987656,
            'company_code' => 'TENANT_BACKOFFICE',
            'deployment_profile' => 'wholesale_retail',
            'enabled_modules' => ['sales' => true, 'sales.backend' => true],
            'module_settings' => [
                'sales' => [
                    'backoffice_sections' => ['investors' => false],
                ],
            ],
        ]);

        $sections = app(CapabilityGate::class)
            ->forOrganization($org)
            ->moduleSettings('sales')['backoffice_sections'];

        $this->assertFalse($sections['investors']);
    }

    public function test_package_inclusion_enables_application_when_org_has_no_explicit_map(): void
    {
        $this->mockPackageIncludingPos();

        $org = $this->organization([
            'id' => 987655,
            'company_code' => 'TENANT_POS_DEFAULT',
            'deployment_profile' => 'small_shop',
            'enabled_modules' => null,
        ]);

        $gate = app(CapabilityGate::class)->forOrganization($org);

        $this->assertTrue($gate->enabled('sales.pos'));
    }

    protected function mockPackageIncludingPos(): void
    {
        $this->mock(OrganizationLicenseService::class, function ($mock): void {
            $mock->shouldReceive('resolveForOrganization')->once()->andReturn(['status' => 'active']);
            $mock->shouldReceive('accessMode')->once()->andReturn('full');
            $mock->shouldReceive('usesPackageOne')->once()->andReturn(false);
        });
        $this->mock(PackageFeatureCatalog::class, function ($mock): void {
            $mock->shouldReceive('packageFor')->once()->andReturn([
                'modules' => ['pos'],
                'features' => [],
            ]);
        });
    }
}
