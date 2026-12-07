<?php

namespace Tests\Unit;

use App\Services\Catalog\ProductStyleCatalogueService;
use PHPUnit\Framework\TestCase;

class ProductStyleCatalogueServiceTest extends TestCase
{
    public function test_normalize_mode_defaults_to_standard(): void
    {
        $service = new ProductStyleCatalogueService;
        $this->assertSame('standard', $service->normalizeMode(null));
        $this->assertSame('standard', $service->normalizeMode('nope'));
        $this->assertSame('style_size', $service->normalizeMode('style_size'));
    }

    public function test_normalize_sizes_dedupes_case_insensitively(): void
    {
        $service = new ProductStyleCatalogueService;
        $this->assertSame(['24', '26'], $service->normalizeSizes(['24', '26', '24', ' 26 ']));
    }

    public function test_sku_for_size(): void
    {
        $service = new ProductStyleCatalogueService;
        $this->assertSame('FLEECE-24', $service->skuForSize('FLEECE', '24'));
    }
}
