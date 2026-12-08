<?php
namespace App\Http\Controllers\Api\V1;

use App\Models\InventoryTransaction;
use Carbon\Carbon;
use Illuminate\Http\Request;

class InventoryTransactionController extends BaseResourceController
{
    public const DEFAULT_RANGE_DAYS = 30;

    protected function modelClass(): string
    {
        return InventoryTransaction::class;
    }

    protected function baseQuery(Request $request)
    {
        return parent::baseQuery($request)
            ->with(['product:product_code,product_name,unit_id']);
    }

    /**
     * inventory_transactions holds ~160k rows and is the heaviest GET /sales path.
     * Both the default 30-day window and the explicit from_date/to_date window use
     * a sargable half-open range on the bare created_at column so the composite
     * index (branch_id, created_at) can range-scan. whereDate() wraps the column
     * in DATE(), which defeats the index and forces a full branch scan. This
     * override keeps the shared BaseResourceController::applyCreatedAtDateRange
     * (inherited by other controllers) untouched.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<mixed>  $query
     */
    protected function applyCreatedAtDateRange($query, Request $request): void
    {
        $hasFrom = $request->filled('from_date');
        $hasTo = $request->filled('to_date');
        $hasExactLookup = $request->filled('q')
            || $request->filled('filter.reference_id')
            || $request->filled('filter.product_code');

        if (! $hasFrom && ! $hasTo && ! $hasExactLookup) {
            $to = now()->toDateString();
            $from = Carbon::parse($to)->subDays(self::DEFAULT_RANGE_DAYS - 1)->toDateString();
            $this->applySargableCreatedAtLowerBound($query, $from);
            $this->applySargableCreatedAtUpperBound($query, $to);

            return;
        }

        // Explicit path: mirror the shared base's one-sided-bound behaviour and
        // date-only semantics, but with a sargable predicate. CAST(? AS DATE)
        // discards any time component in the request input exactly as whereDate
        // did, while leaving the indexed column bare.
        if ($hasFrom) {
            $this->applySargableCreatedAtLowerBound($query, (string) $request->input('from_date'));
        }
        if ($hasTo) {
            $this->applySargableCreatedAtUpperBound($query, (string) $request->input('to_date'));
        }
    }

    /**
     * Lower bound equivalent to whereDate('created_at', '>=', :from), but sargable.
     *
     * whereDate compares DATE(created_at) >= DATE(:from). For a time-bearing input
     * like '2026-12-07 15:30:00' that means DATE(created_at) >= '2026-12-07', which
     * EXCLUDES all of 2026-12-07 and begins at 2026-12-08 (verified on the live DB:
     * such a bound returns strictly fewer rows than the date-only form).
     * A plain `created_at >= CAST(:from AS DATE)` matches the date-only case but
     * NOT the time-bearing one — CAST truncates to midnight, wrongly including
     * 2026-12-07 00:00... To stay byte-for-byte compatible with the prior whereDate
     * behaviour we ceil to the NEXT day when the input carries a non-midnight time
     * component, so created_at >= start-of-next-day, exactly as whereDate did for a
     * time-bearing lower bound. The column stays bare so the (branch_id, created_at)
     * index range scan is preserved.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<mixed>  $query
     */
    private function applySargableCreatedAtLowerBound($query, string $from): void
    {
        $query->whereRaw(
            "created_at >= CAST(? AS DATE)
                + INTERVAL (TIME(CAST(? AS DATETIME(6))) <> '00:00:00.000000') DAY",
            [$from, $from],
        );
    }

    /**
     * created_at < CAST(:to AS DATE) + INTERVAL 1 DAY — includes every instant on
     * the to-date (incl. fractional seconds), equivalent to
     * whereDate('created_at', '<=', :to) but index-friendly.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<mixed>  $query
     */
    private function applySargableCreatedAtUpperBound($query, string $to): void
    {
        $query->whereRaw('created_at < CAST(? AS DATE) + INTERVAL 1 DAY', [$to]);
    }
}
