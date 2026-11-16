<?php

namespace Tests\Unit;

use App\Support\EffectiveSaleDate;
use Illuminate\Support\Facades\DB;
use ReflectionProperty;
use Tests\TestCase;

class EffectiveSaleDateQueryTest extends TestCase
{
    protected function tearDown(): void
    {
        $this->setCompletedColumnState(null);

        parent::tearDown();
    }

    public function test_completion_date_filter_uses_the_generated_date_when_available(): void
    {
        $this->setCompletedColumnState(true);
        $query = DB::table('sales as s');

        EffectiveSaleDate::applyCompletedOrCreatedDateFilter(
            $query,
            '2026-11-01',
            '2026-11-16',
            's',
        );

        $this->assertStringContainsString('`s`.`completed_sale_date` >= ?', $query->toSql());
        $this->assertStringContainsString('`s`.`completed_sale_date` <= ?', $query->toSql());
        $this->assertSame(['2026-11-01', '2026-11-16'], $query->getBindings());
    }

    public function test_completion_date_filter_fallback_is_sargable_and_preserves_coalesce_semantics(): void
    {
        $this->setCompletedColumnState(false);
        $query = DB::table('sales as s');

        EffectiveSaleDate::applyCompletedOrCreatedDateFilter(
            $query,
            '2026-11-01',
            '2026-11-16',
            's',
        );

        $sql = $query->toSql();
        $this->assertStringNotContainsString('DATE(', $sql);
        $this->assertStringNotContainsString('COALESCE(', $sql);
        $this->assertStringContainsString('`s`.`completed_at` is not null', $sql);
        $this->assertStringContainsString('`s`.`created_at` >= ?', $sql);
        $this->assertSame([
            '2026-11-01 00:00:00',
            '2026-11-17 00:00:00',
            '2026-11-01 00:00:00',
            '2026-11-17 00:00:00',
        ], $query->getBindings());
    }

    private function setCompletedColumnState(?bool $state): void
    {
        $property = new ReflectionProperty(EffectiveSaleDate::class, 'completedColumnExists');
        $property->setAccessible(true);
        $property->setValue(null, $state);
    }
}
