<?php

namespace Tests\Unit;

use App\Services\Background\ProductCatalogExportMapper;
use Tests\TestCase;

class ProductCatalogExportMapperTest extends TestCase
{
    public function test_maps_stock_and_pricing_fields_from_raw_api_shape(): void
    {
        $mapper = app(ProductCatalogExportMapper::class);
        $mapped = $mapper->mapBatch([
            [
                'product_code' => 'PRD#0001',
                'product_name' => 'Cola',
                'unit_price' => 120,
                'last_cost_price' => 80,
                'discount_type' => 'percentage',
                'discount_percentage' => 5,
                'stock_in_shop' => 12,
                'stock_in_store' => 4,
                'sell_on_retail' => true,
                'deleted_at' => null,
            ],
        ]);

        $this->assertCount(1, $mapped);
        $row = $mapped[0];
        $this->assertSame('Uncategorised', $row['category_name']);
        $this->assertSame('General', $row['subcategory_name']);
        $this->assertSame('12', $row['shop_qty']);
        $this->assertSame('4', $row['store_qty']);
        $this->assertSame('—', $row['uom_label']);
        $this->assertSame('—', $row['supplier_name']);
        $this->assertSame('—', $row['vat_treatment']);
        $this->assertSame('Sells W/R', $row['pricing']);
        $this->assertSame('Yes', $row['is_active']);
        $this->assertSame(5, $row['discount']);
        $this->assertSame('', $row['style_code']);
        $this->assertSame('', $row['size_label']);
    }

    public function test_maps_style_size_fields_for_catalogue_export(): void
    {
        $mapper = app(ProductCatalogExportMapper::class);
        $mapped = $mapper->mapBatch([
            [
                'product_code' => 'FLEECE-24',
                'product_name' => 'Fleece Jacket',
                'style_code' => 'FLEECE',
                'size_label' => '24',
                'stock_available_shop' => 4,
                'stock_available_store' => 0,
            ],
        ]);

        $this->assertSame('FLEECE', $mapped[0]['style_code']);
        $this->assertSame('24', $mapped[0]['size_label']);
        $this->assertSame('Fleece Jacket', $mapped[0]['product_name']);
    }

    public function test_maps_extra_product_attributes_to_dynamic_export_columns(): void
    {
        $mapper = app(ProductCatalogExportMapper::class);
        $mapped = $mapper->mapBatch([
            [
                'product_code' => 'PRD#ATTR',
                'extra_attributes' => ['pv' => '120', 'batch_ref' => 'B-10'],
            ],
        ]);

        $this->assertSame('120', $mapped[0]['extra:pv']);
        $this->assertSame('B-10', $mapped[0]['extra:batch_ref']);
    }

    public function test_prefers_available_stock_over_on_hand(): void
    {
        $mapper = app(ProductCatalogExportMapper::class);
        $mapped = $mapper->mapBatch([
            [
                'product_code' => 'PRD#0004',
                'product_name' => 'Reserved SKU',
                'stock_in_shop' => 20,
                'stock_available_shop' => 15,
                'stock_in_store' => 8,
                'stock_available_store' => 6,
            ],
        ]);

        $this->assertSame('15', $mapped[0]['shop_qty']);
        $this->assertSame('6', $mapped[0]['store_qty']);
    }

    public function test_formats_stock_with_uom_packaging_like_catalogue_ui(): void
    {
        $mapper = app(ProductCatalogExportMapper::class);
        $mapped = $mapper->mapBatch([
            [
                'product_code' => 'PRD#0005',
                'product_name' => 'Sugar',
                'stock_available_shop' => 140,
                'stock_available_store' => 0,
                'uom_name' => 'Bag',
                'conversion_factor' => 50,
                'small_packaging_label' => 'kg',
                'uses_small_packaging' => true,
            ],
        ]);

        $this->assertSame('2 Bag, 40 kg', $mapped[0]['shop_qty']);
        $this->assertSame('0 Bag', $mapped[0]['store_qty']);
    }

    public function test_preserves_pre_enriched_rows_when_present(): void
    {
        $mapper = app(ProductCatalogExportMapper::class);
        $mapped = $mapper->mapBatch([
            [
                'product_code' => 'PRD#0002',
                'product_name' => 'Water',
                'category_name' => 'Custom category',
                'subcategory_name' => 'Custom sub',
                'shop_qty' => 9,
                'store_qty' => 1,
                'uom_label' => 'Bottle',
                'supplier_name' => 'Custom supplier',
                'vat_treatment' => 'Invatable',
                'pricing' => 'Wholesale',
                'is_active' => true,
            ],
        ]);

        $row = $mapped[0];
        $this->assertSame('Custom category', $row['category_name']);
        $this->assertSame('Custom sub', $row['subcategory_name']);
        $this->assertSame('9', $row['shop_qty']);
        $this->assertSame('Bottle', $row['uom_label']);
        $this->assertSame('Invatable', $row['vat_treatment']);
        $this->assertSame('Yes', $row['is_active']);
    }

    public function test_marks_inactive_products_from_deleted_at(): void
    {
        $mapper = app(ProductCatalogExportMapper::class);
        $mapped = $mapper->mapBatch([
            [
                'product_code' => 'PRD#0003',
                'product_name' => 'Retired SKU',
                'deleted_at' => '2026-01-01 00:00:00',
            ],
        ]);

        $this->assertSame('No', $mapped[0]['is_active']);
    }
}
