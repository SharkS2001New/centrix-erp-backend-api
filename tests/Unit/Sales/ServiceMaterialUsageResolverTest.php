<?php

namespace Tests\Unit\Sales;

use App\Models\SaleItem;
use App\Services\Sales\ServiceMaterialUsageResolver;
use Tests\TestCase;

class ServiceMaterialUsageResolverTest extends TestCase
{
    public function test_uses_recorded_material_quantities_when_present(): void
    {
        $item = new SaleItem;
        $item->service_components_used = [
            ['product_code' => ' SHAMPOO ', 'quantity' => 2.5],
        ];

        $usage = (new ServiceMaterialUsageResolver)->forSaleItem($item, []);

        $this->assertSame(['shampoo' => 2.5], $usage);
    }

    public function test_falls_back_to_configured_materials_when_usage_is_not_recorded(): void
    {
        $item = new SaleItem;
        $item->service_components_used = null;
        $configured = [(object) [
            'component_product_code' => 'CONDITIONER',
            'quantity' => '1.25',
        ]];

        $usage = (new ServiceMaterialUsageResolver)->forSaleItem($item, $configured);

        $this->assertSame(['conditioner' => 1.25], $usage);
    }
}
