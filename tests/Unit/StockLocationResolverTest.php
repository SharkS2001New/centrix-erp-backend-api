<?php

namespace Tests\Unit;

use App\Services\Inventory\StockLocationResolver;
use Tests\TestCase;

class StockLocationResolverTest extends TestCase
{
    public function test_shop_only_organization_has_one_available_stock_location(): void
    {
        $sales = ['allow_sell_from_shop' => true, 'allow_sell_from_store' => false];

        $this->assertSame(['shop'], StockLocationResolver::availableLocations($sales));
        $this->assertSame('shop', StockLocationResolver::singleLocation($sales));
        $this->assertSame('shop', StockLocationResolver::defaultLocation($sales, 'store'));
    }

    public function test_store_only_organization_has_one_available_stock_location(): void
    {
        $sales = ['allow_sell_from_shop' => false, 'allow_sell_from_store' => true];

        $this->assertSame(['store'], StockLocationResolver::availableLocations($sales));
        $this->assertSame('store', StockLocationResolver::singleLocation($sales));
    }

    public function test_retail_shop_and_wholesale_store_routing_keeps_both_locations(): void
    {
        $sales = [
            'allow_sell_from_shop' => false,
            'allow_sell_from_store' => false,
            'retail_shop_wholesale_store_stock' => true,
        ];

        $this->assertSame(['shop', 'store'], StockLocationResolver::availableLocations($sales));
        $this->assertNull(StockLocationResolver::singleLocation($sales));
    }

    public function test_explicit_store_stock_setting_is_independent_of_sales_source_settings(): void
    {
        $this->assertSame(
            ['shop', 'store'],
            StockLocationResolver::availableLocations([
                'allow_sell_from_shop' => true,
                'allow_sell_from_store' => false,
                'enable_store_stock' => true,
            ]),
        );
        $this->assertSame(
            ['shop'],
            StockLocationResolver::availableSaleLocations([
                'allow_sell_from_shop' => true,
                'allow_sell_from_store' => false,
                'enable_store_stock' => true,
            ]),
        );
        $this->assertSame(
            ['shop'],
            StockLocationResolver::availableLocations([
                'allow_sell_from_shop' => true,
                'allow_sell_from_store' => false,
                'enable_store_stock' => false,
            ]),
        );
        $this->assertSame(
            ['shop'],
            StockLocationResolver::availableLocations([
                'allow_sell_from_shop' => false,
                'allow_sell_from_store' => true,
                'enable_store_stock' => false,
            ]),
        );
    }

    public function test_missing_store_stock_setting_preserves_legacy_location_resolution(): void
    {
        $this->assertSame(
            ['shop'],
            StockLocationResolver::availableLocations([
                'allow_sell_from_shop' => true,
                'allow_sell_from_store' => false,
            ]),
        );
    }
}
