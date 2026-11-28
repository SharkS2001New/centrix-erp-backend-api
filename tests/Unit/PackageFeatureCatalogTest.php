<?php

namespace Tests\Unit;

use App\Models\Organization;
use App\Services\Platform\PackageFeatureCatalog;
use Tests\TestCase;

class PackageFeatureCatalogTest extends TestCase
{
    public function test_commerce_packages_can_sell_external_pos_mobile_and_manager(): void
    {
        $ids = array_column((new PackageFeatureCatalog())->forIndustry('commerce'), 'id');

        $this->assertContains('pos', $ids);
        $this->assertContains('centrix_as_mobile', $ids);
        $this->assertContains('mobile', $ids);
        $this->assertContains('manager', $ids);
        $this->assertNotContains('hotel_bar_pos', $ids);

        $asMobile = collect((new PackageFeatureCatalog())->forIndustry('commerce'))
            ->firstWhere('id', 'centrix_as_mobile');
        $featureIds = array_column($asMobile['features'] ?? [], 'id');
        $this->assertContains('centrix_as_mobile.products_card', $featureIds);
    }

    public function test_features_of_an_unchecked_module_are_dropped(): void
    {
        $normalized = (new PackageFeatureCatalog())->normalize('commerce', ['mobile'], [
            'mobile' => ['mobile_sales.dashboard'],
            'pos' => ['pos.terminal'],
        ]);

        $this->assertSame(['mobile' => ['mobile_sales.dashboard']], $normalized);
    }

    public function test_backoffice_features_open_the_matching_sections(): void
    {
        $sections = (new PackageFeatureCatalog())->backofficeSections([
            'backoffice' => ['catalogue.products', 'reports.daily_sales'],
        ]);

        $this->assertContains('products', $sections);
        $this->assertContains('reports', $sections);
        $this->assertNotContains('inventory', $sections);
    }

    public function test_one_sales_feature_opens_only_its_section(): void
    {
        $sections = (new PackageFeatureCatalog())->backofficeSections([
            'backoffice' => ['sales.orders'],
        ]);

        $this->assertSame(['sales_orders'], $sections);
    }

    public function test_unpaid_permission_features_are_turned_off(): void
    {
        $org = new Organization();
        $org->module_settings = [
            'licence' => [
                'features' => [
                    'mobile' => ['mobile_sales.dashboard'],
                ],
            ],
        ];

        $map = (new PackageFeatureCatalog())->filterPermissionMap([
            'mobile_sales.dashboard.view' => true,
            'mobile_sales.orders.view' => true,
            'sales.create' => true,
        ], $org);

        $this->assertTrue($map['mobile_sales.dashboard.view']);
        $this->assertFalse($map['mobile_sales.orders.view']);
        $this->assertTrue($map['sales.create']);
    }

    public function test_centrix_as_mobile_package_access_includes_card_permission_features(): void
    {
        $org = new Organization();
        $org->deployment_profile = 'small_shop';
        $org->module_settings = [
            'licence' => [
                'features' => [
                    'centrix_as_mobile' => ['centrix_as_mobile.app'],
                ],
            ],
        ];

        $map = (new PackageFeatureCatalog())->filterPermissionMap([
            'centrix_as_mobile.products_card.view' => true,
            'centrix_as_mobile.stock_card.view' => true,
        ], $org);

        $this->assertTrue($map['centrix_as_mobile.products_card.view']);
        $this->assertTrue($map['centrix_as_mobile.stock_card.view']);
    }

    public function test_enabled_centrix_as_mobile_exposes_all_role_features_even_if_plan_omits_them(): void
    {
        $catalog = new PackageFeatureCatalog();
        $org = new Organization();
        $org->deployment_profile = 'small_shop';
        $org->module_settings = [
            'sales' => ['enable_centrix_as_mobile' => true],
            'licence' => [
                'features' => [
                    'backoffice' => ['catalogue.products'],
                ],
            ],
        ];

        $allowed = $catalog->allowedFeatureSet($org);
        $featureIds = $catalog->featureIdsForApplication('centrix_as_mobile', 'commerce');

        foreach ($featureIds as $featureId) {
            $this->assertArrayHasKey($featureId, $allowed);
        }

        $settings = $org->getAttribute('module_settings');
        $settings['sales']['enable_centrix_as_mobile'] = false;
        $org->module_settings = $settings;
        $allowed = $catalog->allowedFeatureSet($org);
        $this->assertArrayNotHasKey('centrix_as_mobile.app', $allowed);
    }
}
