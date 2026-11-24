<?php

namespace App\Services\Sales;

use App\Models\Sale;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class OrderNumberAllocator
{
    /** Legacy LightStores import reserves order_num >= 1_000_000 per sales channel. */
    public const LEGACY_IMPORTED_ORDER_NUM_MIN = 1_000_000;

    /** Reserved range for cancelled sales superseded by POS edit (sale IDs are globally unique). */
    public const SUPERSEDED_ORDER_NUM_BASE = 9_000_000;

    /** Max numbers a single POS till may reserve in one request (short offline window). */
    public const MAX_RESERVE_BLOCK = 50;

    /**
     * Dedicated connection for the atomic watermark increment. A distinct PDO
     * from the checkout connection, so the watermark row X-lock is held only for
     * a short autonomous transaction and releases at once — not pinned for the
     * whole checkout transaction (the lock-convoy this allocator replaced).
     */
    public const ALLOCATOR_CONNECTION = 'mysql_allocator';

    /** @var array<string, int> Re-entrant GET_LOCK depth per lock key (this instance / connection). */
    protected array $organizationLockDepth = [];

    public function tombstoneForSupersededSale(int $saleId): int
    {
        return self::SUPERSEDED_ORDER_NUM_BASE + $saleId;
    }

    /**
     * Next order number preview for cart/UI — advisory only, no locks.
     * Reads the current watermark; the number another checkout actually claims
     * may differ under concurrency. Use {@see nextForOrganization()} to allocate.
     */
    public function peekNextForOrganization(int $organizationId): int
    {
        $key = $this->peekCacheKey($organizationId);

        return (int) Cache::remember($key, 10, function () use ($organizationId): int {
            return $this->readWatermark($organizationId) + 1;
        });
    }

    public function nextForOrganization(int $organizationId): int
    {
        return $this->allocateBlock($organizationId, 1)['end'];
    }

    /**
     * Reserve a contiguous block of order numbers for offline External POS.
     *
     * @return array{start: int, end: int, numbers: list<int>}
     */
    public function reserveBlockForOrganization(int $organizationId, int $count): array
    {
        $count = max(1, min(self::MAX_RESERVE_BLOCK, $count));

        $block = $this->allocateBlock($organizationId, $count);

        $numbers = [];
        for ($n = $block['start']; $n <= $block['end']; $n++) {
            $numbers[] = $n;
        }

        return [
            'start' => $block['start'],
            'end' => $block['end'],
            'numbers' => $numbers,
        ];
    }

    /**
     * Atomically claim a contiguous block of `$count` order numbers for the org.
     *
     * Runs a single INSERT ... ON DUPLICATE KEY UPDATE on the dedicated
     * allocator connection inside a short transaction, then reads the resulting
     * watermark back on that same connection before committing. The per-org
     * watermark row's X-lock serializes concurrent allocators for that org only
     * (PK is organization_id) and releases the moment this transaction commits —
     * independent of the surrounding checkout transaction.
     *
     * Gaps are expected and harmless: a checkout that fails after allocating
     * leaves the watermark advanced. The unique (organization_id, order_num)
     * index plus the collision retry in CheckoutManager::createSaleWithOrderNum
     * remain the final correctness barrier.
     *
     * @return array{start: int, end: int}
     */
    protected function allocateBlock(int $organizationId, int $count): array
    {
        if (! $this->watermarkTableReady()) {
            // Fail closed: silently scanning sales / returning 0 here could hand
            // out a duplicate live order number.
            throw new \RuntimeException(
                'Order-number watermark table is unavailable; cannot allocate an order number safely.',
            );
        }

        $count = max(1, $count);
        $connection = DB::connection(self::ALLOCATOR_CONNECTION);

        $block = $connection->transaction(function () use ($connection, $organizationId, $count): array {
            $now = now();

            // Atomic increment. On insert the row starts at $count; on an
            // existing row the watermark grows by $count. The row value only ever
            // increases, so the sequence is monotonic. Uses the MySQL 8.0.19+
            // row alias form (VALUES() is deprecated in MySQL 8.4).
            $connection->statement(
                'INSERT INTO sales_order_num_watermarks (organization_id, watermark, created_at, updated_at)'
                .' VALUES (?, ?, ?, ?) AS new'
                .' ON DUPLICATE KEY UPDATE watermark = sales_order_num_watermarks.watermark + new.watermark,'
                .' updated_at = new.updated_at',
                [$organizationId, $count, $now, $now],
            );

            $end = (int) $connection->table('sales_order_num_watermarks')
                ->where('organization_id', $organizationId)
                ->value('watermark');

            $start = $end - $count + 1;

            if ($start <= 0 || $end >= self::LEGACY_IMPORTED_ORDER_NUM_MIN) {
                // Crossing into the legacy-import namespace (>= 1_000_000) must
                // never happen; roll back so the watermark does not advance.
                throw new \RuntimeException(
                    "Order-number allocation for organization {$organizationId} reached the legacy range; aborted.",
                );
            }

            return ['start' => $start, 'end' => $end];
        });

        // Invalidate the advisory preview only after the increment has committed.
        $this->forgetPeekCache($organizationId);

        return $block;
    }

    /**
     * Serialize order-number work across app servers (checkout claim / reinstate guards).
     *
     * @template T
     * @param  callable(): T  $callback
     * @return T
     */
    public function withOrganizationLock(int $organizationId, callable $callback): mixed
    {
        return $this->withOrganizationOrderLock($organizationId, $callback);
    }

    /** Sale id that currently owns this live order number, if any. */
    public function liveOwnerSaleId(int $organizationId, int $orderNum): ?int
    {
        if ($orderNum <= 0 || $orderNum >= self::LEGACY_IMPORTED_ORDER_NUM_MIN) {
            return null;
        }

        $id = Sale::query()
            ->where('organization_id', $organizationId)
            ->where('order_num', $orderNum)
            ->value('id');

        return $id !== null ? (int) $id : null;
    }

    public function isLiveOrderNumTaken(int $organizationId, int $orderNum, ?int $exceptSaleId = null): bool
    {
        $ownerId = $this->liveOwnerSaleId($organizationId, $orderNum);
        if ($ownerId === null) {
            return false;
        }

        return $exceptSaleId === null || $ownerId !== (int) $exceptSaleId;
    }

    /**
     * Serialize order-number allocation across nested transactions / app servers.
     * Nested calls on the same instance are re-entrant (do not RELEASE_LOCK early).
     *
     * @template T
     * @param  callable(): T  $callback
     * @return T
     */
    protected function withOrganizationOrderLock(int $organizationId, callable $callback): mixed
    {
        $lockKey = 'sales_order_num:'.$organizationId;
        $depth = $this->organizationLockDepth[$lockKey] ?? 0;

        if ($depth > 0) {
            $this->organizationLockDepth[$lockKey] = $depth + 1;
            try {
                return $callback();
            } finally {
                $this->organizationLockDepth[$lockKey] = max(0, ($this->organizationLockDepth[$lockKey] ?? 1) - 1);
            }
        }

        return DB::transaction(function () use ($organizationId, $lockKey, $callback) {
            $lock = DB::selectOne('SELECT GET_LOCK(?, 15) AS acquired', [$lockKey]);
            if (! $lock || (int) ($lock->acquired ?? 0) !== 1) {
                throw new \RuntimeException(
                    "Could not allocate an order number for organization {$organizationId}. Please try again.",
                );
            }

            $this->organizationLockDepth[$lockKey] = 1;
            try {
                return $callback();
            } finally {
                $this->organizationLockDepth[$lockKey] = 0;
                DB::select('SELECT RELEASE_LOCK(?)', [$lockKey]);
            }
        });
    }

    /**
     * Ensure the watermark is at least $orderNum so the next allocation skips it.
     *
     * Raise-only: a requested value at or below the current watermark is a no-op,
     * so a reserved offline number can never be re-handed-out. Runs as a short
     * autonomous transaction on the dedicated connection, like allocateBlock().
     */
    public function reserveSpecificForOrganization(int $organizationId, int $orderNum): void
    {
        if ($orderNum <= 0 || $orderNum >= self::LEGACY_IMPORTED_ORDER_NUM_MIN) {
            return;
        }

        if (! $this->watermarkTableReady()) {
            throw new \RuntimeException(
                'Order-number watermark table is unavailable; cannot reserve an order number safely.',
            );
        }

        $connection = DB::connection(self::ALLOCATOR_CONNECTION);

        $connection->transaction(function () use ($connection, $organizationId, $orderNum): void {
            $now = now();

            // GREATEST makes this raise-only on both the insert and update branch.
            $connection->statement(
                'INSERT INTO sales_order_num_watermarks (organization_id, watermark, created_at, updated_at)'
                .' VALUES (?, ?, ?, ?) AS new'
                .' ON DUPLICATE KEY UPDATE watermark = GREATEST(sales_order_num_watermarks.watermark, new.watermark),'
                .' updated_at = new.updated_at',
                [$organizationId, $orderNum, $now, $now],
            );
        });

        $this->forgetPeekCache($organizationId);
    }

    /** Current high-water mark for the org's live order-number range. */
    protected function readWatermark(int $organizationId): int
    {
        if (! $this->watermarkTableReady()) {
            return 0;
        }

        return (int) (DB::connection(self::ALLOCATOR_CONNECTION)
            ->table('sales_order_num_watermarks')
            ->where('organization_id', $organizationId)
            ->value('watermark') ?? 0);
    }

    protected function forgetPeekCache(int $organizationId): void
    {
        Cache::forget($this->peekCacheKey($organizationId));
    }

    protected function peekCacheKey(int $organizationId): string
    {
        return 'sales_order_num_peek:'.$organizationId;
    }

    protected function watermarkTableReady(): bool
    {
        static $ready = null;
        if ($ready !== null) {
            return $ready;
        }

        $ready = (bool) \Illuminate\Support\Facades\Cache::remember(
            'schema.table:sales_order_num_watermarks',
            86400,
            fn () => Schema::hasTable('sales_order_num_watermarks'),
        );

        return $ready;
    }
}
