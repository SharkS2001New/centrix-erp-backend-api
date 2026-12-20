<?php

namespace Tests\Unit;

use App\Models\Product;
use App\Services\Inventory\SaleStockLocationResolver;
use Tests\TestCase;

class SaleStockLocationResolverTest extends TestCase
{
    protected function product(bool $sellOnRetail = true, bool $sellByAmount = false): Product
    {
        return new Product([
            'product_code' => 'P1',
            'sell_on_retail' => $sellOnRetail,
            'sell_by_amount' => $sellByAmount,
        ]);
    }

    public function test_store_only_routes_all_channels_to_store(): void
    {
        $sales = ['allow_sell_from_shop' => false, 'allow_sell_from_store' => true];
        $inventory = ['default_distribution_sale_location' => 'shop'];

        $this->assertSame(
            'store',
            SaleStockLocationResolver::forLine('mobile', $inventory, $sales, $this->product(), false),
        );
        $this->assertSame(
            'store',
            SaleStockLocationResolver::forCatalogList('mobile', $inventory, $sales),
        );
    }

    public function test_shop_only_routes_all_channels_to_shop(): void
    {
        $sales = ['allow_sell_from_shop' => true, 'allow_sell_from_store' => false];
        $inventory = ['default_distribution_sale_location' => 'store'];

        $this->assertSame(
            'shop',
            SaleStockLocationResolver::forLine('mobile', $inventory, $sales, $this->product(), false),
        );
    }

    public function test_enabled_store_does_not_change_shop_sales_without_split_routing(): void
    {
        $sales = [
            'enable_store_stock' => true,
            'allow_sell_from_shop' => true,
            'allow_sell_from_store' => false,
            'retail_shop_wholesale_store_stock' => false,
        ];
        $inventory = ['default_pos_sale_location' => 'store'];

        $this->assertSame(
            'shop',
            SaleStockLocationResolver::forLine('pos', $inventory, $sales, $this->product(), true),
        );
        $this->assertSame(
            'shop',
            SaleStockLocationResolver::forLine('pos', $inventory, $sales, $this->product(), false),
        );
        $this->assertSame('shop', SaleStockLocationResolver::forCatalogList('pos', $inventory, $sales));
    }

    public function test_retail_shop_wholesale_store_routes_per_line(): void
    {
        $sales = ['retail_shop_wholesale_store_stock' => true];
        $inventory = [];

        $this->assertSame(
            'shop',
            SaleStockLocationResolver::forLine('backend', $inventory, $sales, $this->product(), true),
        );
        $this->assertSame(
            'store',
            SaleStockLocationResolver::forLine('backend', $inventory, $sales, $this->product(), false),
        );
        $this->assertSame(
            'store',
            SaleStockLocationResolver::forCatalogList('mobile', $inventory, $sales),
        );
    }

    public function test_disabled_store_stock_overrides_stale_split_routing(): void
    {
        $sales = [
            'enable_store_stock' => false,
            'allow_sell_from_shop' => false,
            'allow_sell_from_store' => false,
            'retail_shop_wholesale_store_stock' => true,
        ];
        $inventory = ['default_pos_sale_location' => 'store'];

        $this->assertSame(
            'shop',
            SaleStockLocationResolver::forLine('pos', $inventory, $sales, $this->product(), true),
        );
        $this->assertSame(
            'shop',
            SaleStockLocationResolver::forLine('pos', $inventory, $sales, $this->product(), false),
        );
        $this->assertSame('shop', SaleStockLocationResolver::forCatalogList('pos', $inventory, $sales));
    }

    public function test_wholesale_only_product_always_routes_to_store_even_when_retail_flag_set(): void
    {
        $sales = ['retail_shop_wholesale_store_stock' => true];
        $inventory = [];
        $wholesaleOnly = $this->product(sellOnRetail: false);

        $this->assertSame(
            'store',
            SaleStockLocationResolver::forLine('mobile', $inventory, $sales, $wholesaleOnly, true),
        );
        $this->assertSame(
            'store',
            SaleStockLocationResolver::forLine('mobile', $inventory, $sales, $wholesaleOnly, false),
        );
    }

    public function test_amount_only_product_uses_retail_stock_route_for_amount_sales(): void
    {
        $sales = ['retail_shop_wholesale_store_stock' => true];
        $inventory = [];
        $amountOnly = $this->product(sellOnRetail: false, sellByAmount: true);

        $this->assertSame(
            'shop',
            SaleStockLocationResolver::forLine('pos', $inventory, $sales, $amountOnly, true),
        );
        $this->assertSame(
            'store',
            SaleStockLocationResolver::forLine('pos', $inventory, $sales, $amountOnly, false),
        );
    }

    public function test_fallback_uses_distribution_default_for_mobile(): void
    {
        $sales = [];
        $inventory = ['default_distribution_sale_location' => 'store', 'default_pos_sale_location' => 'shop'];

        $this->assertSame('store', SaleStockLocationResolver::forCatalogList('mobile', $inventory, $sales));
        $this->assertSame('shop', SaleStockLocationResolver::forCatalogList('pos', $inventory, $sales));
    }
}
