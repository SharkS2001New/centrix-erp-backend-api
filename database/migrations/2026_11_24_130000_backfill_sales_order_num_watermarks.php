<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Raise-only backfill of sales_order_num_watermarks before the allocator stops
 * scanning sales.order_num at allocation time and trusts the watermark alone.
 *
 * Invariant the new allocator depends on: for every organization,
 *   watermark >= MAX(live sales.order_num)   (live = 0 < order_num < LEGACY_MIN)
 *
 * This migration only ever raises a watermark (GREATEST), never lowers it, so a
 * higher reserved offline-POS watermark is preserved. Legacy imports
 * (>= 1_000_000) and superseded tombstones (>= 9_000_000) are excluded from the
 * seed so the live-range watermark never crosses into those namespaces.
 */
return new class extends Migration
{
    /** Mirror of OrderNumberAllocator::LEGACY_IMPORTED_ORDER_NUM_MIN. */
    private const LEGACY_IMPORTED_ORDER_NUM_MIN = 1_000_000;

    public function up(): void
    {
        if (! Schema::hasTable('sales_order_num_watermarks') || ! Schema::hasTable('sales')) {
            return;
        }

        // Highest live order number per organization (excludes legacy + tombstones).
        $liveMaxByOrg = DB::table('sales')
            ->selectRaw('organization_id, MAX(order_num) AS live_max')
            ->where('order_num', '>', 0)
            ->where('order_num', '<', self::LEGACY_IMPORTED_ORDER_NUM_MIN)
            ->groupBy('organization_id')
            ->get();

        $now = now();

        foreach ($liveMaxByOrg as $row) {
            $organizationId = (int) $row->organization_id;
            $liveMax = (int) $row->live_max;
            if ($organizationId <= 0 || $liveMax <= 0) {
                continue;
            }

            // Atomic raise-only: if an allocator bumps the row concurrently during
            // the backfill, GREATEST keeps the higher value instead of clobbering
            // it with a stale read. Uses the MySQL 8.0.19+ row alias form.
            DB::statement(
                'INSERT INTO sales_order_num_watermarks (organization_id, watermark, created_at, updated_at)'
                .' VALUES (?, ?, ?, ?) AS new'
                .' ON DUPLICATE KEY UPDATE watermark = GREATEST(sales_order_num_watermarks.watermark, new.watermark),'
                .' updated_at = new.updated_at',
                [$organizationId, $liveMax, $now, $now],
            );
        }
    }

    /**
     * Raise-only; nothing to reverse. Lowering watermarks on rollback could let
     * the allocator re-hand-out a number that is already live, so down() is a
     * deliberate no-op.
     */
    public function down(): void
    {
        // Intentionally irreversible: watermarks must never move backwards.
    }
};
