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

    public function test_intermediary_amount_pricing_uses_package_price_and_preserves_minimum(): void
    {
        $product = $this->amountProduct();
        $product->intermediary_wholesale_price = 120;
        $product->setRelation('unit', new Uom(['conversion_factor' => 3]));
        $service = new PosLinePricingService();
        [, $amount] = $service->resolveLineAmounts(
            $product, 2.5, true, 0, null, null, false, priceBasis: 'intermediary',
        );
        $this->assertSame(100.0, $amount);
        [, $component] = $service->resolveLineAmounts(
            $product, 1.25, true, 0, null, null, false,
            allowBelowMinimumAmount: true, priceBasis: 'intermediary',
        );
        $this->assertSame(50.0, $component);
        $this->expectException(ValidationException::class);
        $service->resolveLineAmounts(
            $product, 1.25, true, 0, null, null, false, priceBasis: 'intermediary',
        );
    }

    public function test_zero_intermediary_price_is_rejected_for_amount_sales(): void
    {
        $product = $this->amountProduct();
        $product->intermediary_wholesale_price = 0;
        $this->expectException(ValidationException::class);
        (new PosLinePricingService())->resolveLineAmounts(
            $product, 3, true, 0, null, null, false, priceBasis: 'intermediary',
        );
    }

    public function test_intermediary_amount_preserves_entered_total_with_rounded_quantity(): void
    {
        $product = $this->amountProduct();
        $product->intermediary_wholesale_price = 123456;
        $product->setRelation('unit', new Uom(['conversion_factor' => 3]));
        [, $amount] = (new PosLinePricingService())->resolveLineAmounts(
            $product, 0.0024, true, 0, null, null, false,
            priceBasis: 'intermediary', enteredAmount: 100,
        );
        $this->assertSame(100.0, $amount);
    }

    public function test_intermediary_full_only_quantity_is_priced_per_unit(): void
    {
        $product = new Product(['intermediary_wholesale_price' => 120]);
        $product->setRelation('unit', new Uom([
            'conversion_factor' => 12,
            'uses_small_packaging' => false,
        ]));
        [$unit, $amount] = (new PosLinePricingService())->resolveLineAmounts(
            $product, 2, false, 0, null, null, false, priceBasis: 'intermediary',
        );
        $this->assertSame(120.0, $unit);
        $this->assertSame(240.0, $amount);
    }

    public function test_intermediary_retail_full_only_quantity_is_priced_per_package(): void
    {
        $product = new Product([
            'sell_on_retail' => true,
            'intermediary_wholesale_price' => 120,
        ]);
        $product->setRelation('unit', new Uom([
            'conversion_factor' => 12,
            'uses_small_packaging' => false,
        ]));

        [$unit, $amount] = (new PosLinePricingService())->resolveLineAmounts(
            $product,
            2,
            true,
            0,
            null,
            null,
            false,
            priceBasis: 'intermediary',
        );

        $this->assertSame(120.0, $unit);
        $this->assertSame(240.0, $amount);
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
