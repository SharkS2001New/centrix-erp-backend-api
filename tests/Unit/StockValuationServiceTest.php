<?php

namespace Tests\Unit;

use App\Services\Inventory\StockValuationService;
use Tests\TestCase;

class StockValuationServiceTest extends TestCase
{
    public function test_latest_receipt_cost_lookup_is_scoped_to_organization(): void
    {
        $query = app(StockValuationService::class)->latestReceiptCostSubquery(123);

        $this->assertMatchesRegularExpression(
            '/where\s+[`"]?organization_id[`"]?\s*=\s*\?/i',
            $query->toSql(),
        );
        $this->assertSame([123, 0], $query->getBindings());
    }
}
