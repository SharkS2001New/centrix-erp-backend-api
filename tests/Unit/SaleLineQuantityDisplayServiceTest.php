<?php

namespace Tests\Unit;

use App\Models\Product;
use App\Models\Uom;
use App\Services\Sales\SaleLineQuantityDisplayService;
use PHPUnit\Framework\TestCase;

class SaleLineQuantityDisplayServiceTest extends TestCase
{
    public function test_wholesale_line_shows_pack_entry_qty_not_base_qty(): void
    {
        $product = new Product([
            'product_code' => 'TEST-001',
            'product_name' => 'Sugar 50kg',
        ]);
        $product->setRelation('unit', new Uom([
            'conversion_factor' => 50,
            'full_name' => 'Bag',
            'measure_name' => 'kg',
            'small_packaging_label' => 'kg',
        ]));

        $display = (new SaleLineQuantityDisplayService())->formatLineQtyDisplay(100, $product, false, 'Bag');

        $this->assertSame('2 Bag', $display);
    }

    public function test_wholesale_line_display_unit_price_prefers_amount_over_stored_display(): void
    {
        $product = new Product([
            'product_code' => 'TEST-003',
            'product_name' => 'Sugar 50kg',
            'unit_price' => 99,
        ]);
        $product->setRelation('unit', new Uom([
            'conversion_factor' => 50,
            'full_name' => 'Bag',
            'measure_name' => 'kg',
            'small_packaging_label' => 'kg',
        ]));

        $service = new SaleLineQuantityDisplayService();
        // Amount wins over stale stored display — (2400+100)/2 packs = 1250
        $display = $service->displayUnitPrice(100, 2400, $product, false, 100.0, 25.0, 48.0);

        $this->assertSame(1250.0, $display);
    }

    public function test_wholesale_line_display_unit_price_recovers_from_amount_when_no_stored_display(): void
    {
        $product = new Product([
            'product_code' => 'TEST-003b',
            'product_name' => 'Sugar 50kg',
            'unit_price' => 99,
        ]);
        $product->setRelation('unit', new Uom([
            'conversion_factor' => 50,
            'full_name' => 'Bag',
            'measure_name' => 'kg',
            'small_packaging_label' => 'kg',
        ]));

        $service = new SaleLineQuantityDisplayService();
        // 100 base / 50 = 2 packs; (2400 + 100) / 2 = 1250 per pack
        $this->assertSame(1250.0, $service->displayUnitPrice(100, 2400, $product, false, 100.0, 25.0));
    }

    public function test_retail_mobile_route_markup_reverses_to_whole_unit_price(): void
    {
        $product = new Product([
            'product_code' => 'KAMANDE',
            'product_name' => 'Kamande',
            'unit_price' => 3450,
        ]);
        $product->setRelation('unit', new Uom([
            'conversion_factor' => 50,
            'full_name' => 'Bag',
            'measure_name' => 'kg',
            'small_packaging_label' => 'kg',
        ]));

        $service = new SaleLineQuantityDisplayService();
        // Retail kg qty; line total includes flat route markup (3465), not bare 137/kg.
        $this->assertSame(139.0, $service->displayUnitPrice(25, 3465, $product, true, 0.0, 137.0, 137.0));
    }

    public function test_display_discount_per_unit_uses_entry_qty(): void
    {
        $product = new Product([
            'product_code' => 'TEST-004',
            'product_name' => 'Sugar 50kg',
        ]);
        $product->setRelation('unit', new Uom([
            'conversion_factor' => 50,
            'full_name' => 'Bag',
            'measure_name' => 'kg',
            'small_packaging_label' => 'kg',
        ]));

        $service = new SaleLineQuantityDisplayService();
        // 100 base = 2 packs; 100 discount / 2 = 50 per pack
        $this->assertSame(50.0, $service->displayDiscountPerUnit(100, 100.0, $product, false));
    }

    public function test_display_line_amount_subtracts_discount_from_gross_total(): void
    {
        $product = new Product([
            'product_code' => 'RICE25',
            'product_name' => 'Rice 25kg',
            'unit_price' => 91.44,
        ]);
        $product->setRelation('unit', new Uom([
            'conversion_factor' => 25,
            'full_name' => 'Bag',
            'measure_name' => 'kg',
            'small_packaging_label' => 'kg',
        ]));

        $service = new SaleLineQuantityDisplayService();
        $amount = $service->displayLineAmount(25, 2272, $product, false, 14.0, 91.44);

        $this->assertSame(2272.0, $amount);
        // (2272+14)/1 bag entry = 2286
        $this->assertSame(2286.0, $service->displayUnitPrice(25, 2272, $product, false, 14.0, 91.44, 91.44));
    }

    public function test_retail_line_with_base_qty_shows_pieces(): void
    {
        $product = new Product([
            'product_code' => 'TEST-002',
            'product_name' => 'Soda',
        ]);
        $product->setRelation('unit', new Uom([
            'conversion_factor' => 24,
            'full_name' => 'Carton',
            'measure_name' => 'piece',
            'small_packaging_label' => 'piece',
        ]));

        $display = (new SaleLineQuantityDisplayService())->formatLineQtyDisplay(2, $product, true, 'piece');

        $this->assertSame('2 piece', $display);
    }

    public function test_amount_sale_quantity_is_displayed_in_millilitres(): void
    {
        $product = new Product([
            'product_code' => 'OIL-ML',
            'product_name' => 'Cooking oil',
            'sell_by_amount' => true,
        ]);
        $product->setRelation('unit', new Uom([
            'conversion_factor' => 1,
            'full_name' => 'Litre',
            'measure_name' => 'l',
            'small_packaging_label' => 'l',
        ]));

        $service = new class extends SaleLineQuantityDisplayService
        {
            protected function quantityDecimalPlaces(Product $product): int
            {
                return 0;
            }
        };

        $this->assertSame('900 ml', $service->formatLineQtyDisplay(0.9004, $product, true));
    }

    public function test_amount_sale_quantity_uses_a_non_liquid_measurement_label(): void
    {
        $product = new Product([
            'product_code' => 'STICKER-AREA',
            'product_name' => 'Printed sticker',
            'sell_by_amount' => true,
        ]);
        $product->setRelation('unit', new Uom([
            'conversion_factor' => 1,
            'full_name' => 'Square centimetre',
            'measure_name' => 'cm2',
            'small_packaging_label' => 'cm2',
        ]));

        $this->assertSame(
            '200 cm2',
            (new SaleLineQuantityDisplayService())->formatLineQtyDisplay(200, $product, true),
        );
    }

    public function test_amount_sale_display_unit_price_keeps_fractional_rates(): void
    {
        $product = new Product([
            'product_code' => 'OIL-PRICE',
            'product_name' => 'Cooking oil',
            'sell_by_amount' => true,
        ]);
        $product->setRelation('unit', new Uom([
            'conversion_factor' => 1,
            'small_packaging_label' => 'ml',
        ]));

        $price = (new SaleLineQuantityDisplayService())->displayUnitPrice(
            300,
            100,
            $product,
            true,
        );

        $this->assertSame(0.3333, $price);
    }
}
