<?php

namespace Tests\Unit;

use App\Models\Product;
use App\Models\Uom;
use App\Services\Sales\PosLinePricingService;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AmountBasedRetailPricingTest extends TestCase
{
    public function test_amount_based_retail_prices_liquid_base_quantity_from_reference_pair(): void
    {
        $product = new Product([
            'unit_price' => null,
            'sell_on_retail' => true,
            'sell_by_amount' => true,
            'sell_by_amount_quantity' => 3,
            'sell_by_amount_price' => 100,
        ]);
        $product->setRelation('unit', new Uom([
            'conversion_factor' => 150,
            'small_packaging_label' => 'ml',
        ]));

        $pricing = app(PosLinePricingService::class);

        $this->assertSame(100.0, $pricing->lineTotalBeforeDiscount($product, 3, true));
        $this->assertSame(200.0, $pricing->lineTotalBeforeDiscount($product, 6, true));
        $this->assertSame(350.0, $pricing->lineTotalBeforeDiscount($product, 10.5, true));
        [$unitPrice, $lineAmount] = $pricing->resolveLineAmounts(
            $product,
            3,
            true,
            0,
            null,
            null,
            false,
        );

        $this->assertEqualsWithDelta(33.3333, $unitPrice, 0.0001);
        $this->assertSame(100.0, $lineAmount);
        [, $doubleAmount] = $pricing->resolveLineAmounts($product, 6, true, 0, null, null, false);
        $this->assertSame(200.0, $doubleAmount);
    }

    public function test_amount_based_retail_products_cannot_be_priced_as_wholesale(): void
    {
        $product = new Product([
            'unit_price' => 5000,
            'sell_on_retail' => true,
            'sell_by_amount' => true,
            'sell_by_amount_quantity' => 3,
            'sell_by_amount_price' => 100,
        ]);
        $product->setRelation('unit', new Uom([
            'conversion_factor' => 150,
            'small_packaging_label' => 'ml',
        ]));

        $this->expectException(ValidationException::class);

        app(PosLinePricingService::class)->resolveLineAmounts(
            $product,
            3,
            false,
            0,
            null,
            10,
            true,
        );
    }

    public function test_amount_based_retail_rejects_amounts_below_the_minimum_pair(): void
    {
        $product = new Product([
            'unit_price' => 5000,
            'sell_on_retail' => true,
            'sell_by_amount' => true,
            'sell_by_amount_quantity' => 3,
            'sell_by_amount_price' => 100,
        ]);
        $product->setRelation('unit', new Uom([
            'conversion_factor' => 150,
            'small_packaging_label' => 'ml',
        ]));

        $this->expectException(ValidationException::class);

        app(PosLinePricingService::class)->lineTotalBeforeDiscount($product, 1.5, true);
    }

    public function test_amount_based_retail_total_cannot_be_reduced_by_a_line_discount(): void
    {
        $product = new Product([
            'unit_price' => 5000,
            'sell_on_retail' => true,
            'sell_by_amount' => true,
            'sell_by_amount_quantity' => 3,
            'sell_by_amount_price' => 100,
        ]);
        $product->setRelation('unit', new Uom([
            'conversion_factor' => 150,
            'small_packaging_label' => 'ml',
        ]));

        $this->expectException(ValidationException::class);

        app(PosLinePricingService::class)->resolveLineAmounts(
            $product,
            3,
            true,
            10,
            null,
            null,
            false,
        );
    }

    public function test_uom_liquid_detection_uses_the_smallest_measure_label(): void
    {
        $this->assertTrue((new Uom(['small_packaging_label' => 'ml']))->isLiquidMeasure());
        $this->assertTrue((new Uom(['small_packaging_label' => 'litres']))->isLiquidMeasure());
        $this->assertFalse((new Uom(['small_packaging_label' => 'kg']))->isLiquidMeasure());
    }
}
