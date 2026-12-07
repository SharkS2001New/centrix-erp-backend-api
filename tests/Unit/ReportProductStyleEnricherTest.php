<?php

namespace Tests\Unit;

use App\Services\Reports\ReportProductStyleEnricher;
use Tests\TestCase;

class ReportProductStyleEnricherTest extends TestCase
{
    public function test_enrich_rows_is_noop_without_organization(): void
    {
        $enricher = new ReportProductStyleEnricher;
        $rows = [
            ['product_code' => 'FLEECE-24', 'product_name' => 'Fleece Jacket'],
        ];

        $this->assertSame($rows, $enricher->enrichRows($rows, 0));
    }

    public function test_format_display_name_helper_on_style_service(): void
    {
        $service = app(\App\Services\Catalog\ProductStyleCatalogueService::class);
        $this->assertSame(
            'Fleece Jacket · Size 24',
            $service->formatDisplayName('Fleece Jacket', '24'),
        );
        $this->assertSame('Fleece Jacket', $service->formatDisplayName('Fleece Jacket', null));
        $this->assertSame(
            'Fleece Jacket · Size 24',
            $service->formatDisplayName('Fleece Jacket · Size 24', '24'),
        );
    }
}
