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

    public function test_exclusive_lpo_line_vat_uses_sixteen_percent_for_all_lines(): void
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

        $this->assertSame(0.03, round($allocated->sum('vat_amount'), 2));
        $this->assertSame([16.0, 16.0, 16.0, 16.0], $allocated->pluck('vat_rate')->all());
    }

    public function test_exclusive_vat_summary_uses_line_totals_when_header_is_pre_tax(): void
    {
        $service = new LpoModuleService;
        $method = new ReflectionMethod(LpoModuleService::class, 'summaryTotals');
        $totals = $method->invoke(
            $service,
            new Collection([
                ['line_total' => 100, 'vat_amount' => 16],
            ]),
            false,
            100,
            0,
        );

        $this->assertSame(100.0, $totals['subtotal']);
        $this->assertSame(16.0, $totals['vat_amount']);
        $this->assertSame(116.0, $totals['net_amount']);
    }
}
