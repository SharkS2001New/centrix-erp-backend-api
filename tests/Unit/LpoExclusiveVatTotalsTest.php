<?php

namespace Tests\Unit;

use App\Services\LpoModuleService;
use Illuminate\Support\Collection;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class LpoExclusiveVatTotalsTest extends TestCase
{
    public function test_received_and_returned_payables_round_vat_once_per_rate(): void
    {
        $service = new LpoModuleService;
        $lines = new Collection([
            ['received_qty' => 1, 'offer_qty' => 0, 'returned_qty' => 1, 'cost_price' => 0.04, 'vat_rate' => 16],
            ['received_qty' => 1, 'offer_qty' => 0, 'returned_qty' => 1, 'cost_price' => 0.04, 'vat_rate' => 16],
        ]);
        $receivedMethod = new ReflectionMethod(LpoModuleService::class, 'receivedPayableTotal');
        $returnedMethod = new ReflectionMethod(LpoModuleService::class, 'returnCreditTotal');

        $this->assertSame(0.09, $receivedMethod->invoke($service, $lines, false));
        $this->assertSame(0.09, $returnedMethod->invoke($service, $lines, false));
    }

    public function test_line_vat_allocation_matches_aggregate_totals_with_mixed_rates(): void
    {
        $service = new LpoModuleService;
        $lineRows = new Collection([
            ['line_total' => 0.04, 'vat_rate' => 16],
            ['line_total' => 0.04, 'vat_rate' => 16],
            ['line_total' => 0.05, 'vat_rate' => 8],
            ['line_total' => 0.04, 'vat_rate' => 0],
        ]);
        $method = new ReflectionMethod(LpoModuleService::class, 'allocateLpoLineVatAmounts');
        $allocated = $method->invoke($service, $lineRows, false);

        $this->assertSame(0.01, round($allocated->sum('vat_amount'), 2));
        $this->assertSame(0.01, $allocated->filter(fn (array $line) => (float) $line['vat_rate'] === 16.0)->sum('vat_amount'));
        $this->assertSame(0.0, $allocated->filter(fn (array $line) => (float) $line['vat_rate'] === 0.0)->sum('vat_amount'));
    }
}
