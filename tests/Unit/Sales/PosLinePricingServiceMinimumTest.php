<?php

namespace Tests\Unit\Sales;

use App\Models\Product;
use App\Models\Uom;
use App\Services\Sales\PosLinePricingService;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PosLinePricingServiceMinimumTest extends TestCase
{
    private function pricing(): PosLinePricingService
    {
        return new class extends PosLinePricingService
        {
            public function entryQuantityForLine(
                Product $product,
                float $baseQty,
                bool $isRetailLine,
                ?string $retailMeasureLevel = null,
                ?string $priceBasis = null,
            ): float {
                return $baseQty;
            }
        };
    }

    private function serviceProduct(float $minimum): Product
    {
        $product = new Product;
        $product->forceFill(['unit_price' => $minimum, 'is_service' => true]);
        $product->setRelation('unit', new Uom);

        return $product;
    }

    public function test_rejects_a_service_price_below_the_configured_minimum(): void
    {
        $this->expectException(ValidationException::class);
        $this->pricing()->resolveLineAmounts(
            $this->serviceProduct(100),
            baseQty: 2,
            isRetailLine: false,
            discountGiven: 0,
            routeId: null,
            clientUnitPricePerBase: 99.99,
            trustClientUnitPrice: true,
        );
    }

    public function test_discount_cannot_reduce_a_service_below_its_minimum(): void
    {
        $this->expectException(ValidationException::class);
        $this->pricing()->resolveLineAmounts(
            $this->serviceProduct(100),
            baseQty: 2,
            isRetailLine: false,
            discountGiven: 1,
            routeId: null,
            clientUnitPricePerBase: 100,
            trustClientUnitPrice: true,
        );
    }

    public function test_accepts_a_service_price_at_or_above_the_configured_minimum(): void
    {
        [, $amount] = $this->pricing()->resolveLineAmounts(
            $this->serviceProduct(100),
            baseQty: 2,
            isRetailLine: false,
            discountGiven: 0,
            routeId: null,
            clientUnitPricePerBase: 100,
            trustClientUnitPrice: true,
        );

        $this->assertSame(200.0, $amount);
    }
}
