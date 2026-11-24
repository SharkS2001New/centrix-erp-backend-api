<?php

namespace Tests\Unit;

use App\Services\Sales\OrderNumberAllocator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

/**
 * The allocator now writes the watermark on a dedicated connection
 * (mysql_allocator) with a short autonomous transaction, so these tests use the
 * committed-data RefreshesErpDatabase harness (truncate/reseed between tests)
 * rather than RefreshDatabase's transaction wrapping — a separate PDO cannot see
 * another connection's uncommitted rows.
 *
 * Each test uses a dedicated organization id high above the seeded demo org so
 * it does not collide with seed data, and clears that org's watermark first.
 */
class OrderNumberAllocatorTest extends TestCase
{
    use RefreshesErpDatabase;

    private const ORG = 900001;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resetWatermark(self::ORG);
        Cache::forget('sales_order_num_peek:'.self::ORG);
    }

    public function test_first_order_number_is_one(): void
    {
        $allocator = app(OrderNumberAllocator::class);

        $this->assertSame(1, $allocator->peekNextForOrganization(self::ORG));
        $this->assertSame(1, $allocator->nextForOrganization(self::ORG));
        $this->assertSame(2, $allocator->nextForOrganization(self::ORG));
    }

    public function test_peek_reflects_watermark_and_does_not_allocate(): void
    {
        $allocator = app(OrderNumberAllocator::class);

        $allocator->reserveSpecificForOrganization(self::ORG, 7);

        $this->assertSame(8, $allocator->peekNextForOrganization(self::ORG));
        // Peek must not advance the watermark.
        $this->assertSame(8, $allocator->peekNextForOrganization(self::ORG));
        $this->assertSame(8, $allocator->nextForOrganization(self::ORG));
    }

    public function test_tombstone_for_superseded_sale_uses_reserved_range(): void
    {
        $allocator = app(OrderNumberAllocator::class);

        $this->assertSame(
            OrderNumberAllocator::SUPERSEDED_ORDER_NUM_BASE + 42,
            $allocator->tombstoneForSupersededSale(42),
        );
    }

    public function test_reserve_specific_is_raise_only(): void
    {
        $allocator = app(OrderNumberAllocator::class);

        $allocator->reserveSpecificForOrganization(self::ORG, 50);
        $this->assertSame(51, $allocator->nextForOrganization(self::ORG));

        // A lower (or equal) requested value must not move the watermark back.
        $allocator->reserveSpecificForOrganization(self::ORG, 10);
        $this->assertSame(52, $allocator->nextForOrganization(self::ORG));

        // Legacy-range and non-positive values are ignored entirely.
        $allocator->reserveSpecificForOrganization(self::ORG, OrderNumberAllocator::LEGACY_IMPORTED_ORDER_NUM_MIN);
        $allocator->reserveSpecificForOrganization(self::ORG, 0);
        $this->assertSame(53, $allocator->nextForOrganization(self::ORG));
    }

    public function test_reserve_block_is_contiguous_and_advances_watermark(): void
    {
        $allocator = app(OrderNumberAllocator::class);

        $allocator->reserveSpecificForOrganization(self::ORG, 10);

        $block = $allocator->reserveBlockForOrganization(self::ORG, 5);

        $this->assertSame(11, $block['start']);
        $this->assertSame(15, $block['end']);
        $this->assertSame([11, 12, 13, 14, 15], $block['numbers']);
        $this->assertSame(16, $allocator->peekNextForOrganization(self::ORG));
        $this->assertSame(16, $allocator->nextForOrganization(self::ORG));
    }

    public function test_block_count_is_clamped_to_max(): void
    {
        $allocator = app(OrderNumberAllocator::class);

        $block = $allocator->reserveBlockForOrganization(self::ORG, OrderNumberAllocator::MAX_RESERVE_BLOCK + 100);

        $this->assertSame(1, $block['start']);
        $this->assertSame(OrderNumberAllocator::MAX_RESERVE_BLOCK, $block['end']);
        $this->assertCount(OrderNumberAllocator::MAX_RESERVE_BLOCK, $block['numbers']);
    }

    public function test_allocations_are_independent_per_organization(): void
    {
        $allocator = app(OrderNumberAllocator::class);
        $orgB = self::ORG + 1;
        $this->resetWatermark($orgB);

        $allocator->reserveSpecificForOrganization(self::ORG, 100);

        // Org B is unaffected by org A's watermark.
        $this->assertSame(1, $allocator->nextForOrganization($orgB));
        $this->assertSame(101, $allocator->nextForOrganization(self::ORG));
        $this->assertSame(2, $allocator->nextForOrganization($orgB));
    }

    public function test_sequential_allocations_never_repeat_a_number(): void
    {
        $allocator = app(OrderNumberAllocator::class);

        $seen = [];
        for ($i = 0; $i < 25; $i++) {
            $n = $allocator->nextForOrganization(self::ORG);
            $this->assertArrayNotHasKey($n, $seen, "order number {$n} was handed out twice");
            $seen[$n] = true;
        }

        $this->assertSame(range(1, 25), array_keys($seen));
    }

    private function resetWatermark(int $organizationId): void
    {
        DB::connection(OrderNumberAllocator::ALLOCATOR_CONNECTION)
            ->table('sales_order_num_watermarks')
            ->where('organization_id', $organizationId)
            ->delete();
    }
}
