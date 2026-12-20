<?php

namespace Tests\Unit;

use App\Models\Organization;
use App\Services\Purchasing\ProcurementSettingsResolver;
use Tests\TestCase;

class ProcurementSettingsResolverTest extends TestCase
{
    public function test_lpo_price_mode_defaults_to_inclusive_and_can_be_disabled(): void
    {
        $this->assertTrue(
            ProcurementSettingsResolver::normalize([])['lpo_cost_price_includes_vat'],
        );
        $this->assertFalse(
            ProcurementSettingsResolver::normalize(['lpo_cost_price_includes_vat' => false])['lpo_cost_price_includes_vat'],
        );
    }

    public function test_small_shop_can_receive_to_store_after_explicit_store_stock_opt_in(): void
    {
        $organization = new Organization;
        $organization->deployment_profile = 'small_shop';
        $organization->module_settings = [
            'sales' => [
                'allow_sell_from_shop' => true,
                'allow_sell_from_store' => false,
                'enable_store_stock' => true,
            ],
            'procurement' => ['default_receive_location' => 'store'],
        ];

        $this->assertTrue(ProcurementSettingsResolver::isShopOnlySales($organization));
        $this->assertFalse(ProcurementSettingsResolver::mustReceiveIntoShop($organization));
    }

    public function test_legacy_small_shop_receiving_still_defaults_to_shop(): void
    {
        $organization = new Organization;
        $organization->deployment_profile = 'small_shop';
        $organization->module_settings = [
            'sales' => [
                'allow_sell_from_shop' => true,
                'allow_sell_from_store' => false,
            ],
            'procurement' => ['default_receive_location' => 'store'],
        ];

        $this->assertSame(
            'shop',
            ProcurementSettingsResolver::forOrganization($organization)['default_receive_location'],
        );
        $this->assertTrue(ProcurementSettingsResolver::mustReceiveIntoShop($organization));
    }
}
