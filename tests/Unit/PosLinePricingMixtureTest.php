<?php

namespace Tests\Unit;

use App\Models\Product;
use App\Models\Uom;
use App\Services\Sales\PosLinePricingService;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PosLinePricingMixtureTest extends TestCase
{
    public function test_mixture_component_can_be_priced_below_its_standalone_minimum(): void
    {
        $product = $this->amountProduct();
        $service = new PosLinePricingService();

        $this->assertSame(
            50.0,
            $service->lineTotalBeforeDiscount($product, 1.5, true, allowBelowMinimumAmount: true),
        );
    }

    public function test_standalone_amount_sale_still_enforces_its_minimum(): void
    {
        $this->expectException(ValidationException::class);

        (new PosLinePricingService())->lineTotalBeforeDiscount(
            $this->amountProduct(),
            1.5,
            true,
        );
    }

    private function amountProduct(): Product
    {
        $product = new Product([
            'product_code' => 'PERFUME-A',
            'sell_on_retail' => true,
            'sell_by_amount' => true,
            'sell_by_amount_quantity' => 3,
            'sell_by_amount_price' => 100,
        ]);
        $product->setRelation('unit', new Uom(['conversion_factor' => 1]));

        return $product;
    }
}
