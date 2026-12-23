<?php

namespace App\Console\Commands;

use App\Models\Sale;
use App\Models\User;
use App\Services\Erp\ErpContext;
use App\Services\Sales\CheckoutFinalizationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Deduct trip-deferred sales that finished, or never joined an open trip,
 * so shop/store on-hand matches what later sales can still sell.
 */
class DeductDueDeferredSaleStockCommand extends Command
{
    protected $signature = 'inventory:deduct-due-deferred-sale-stock
                            {--organization_id= : Limit to one organization}
                            {--limit=200 : Max sales to process}
                            {--dry-run : List matching sales without deducting}';

    protected $description = 'Deduct on-hand stock for deferred sales that are finished or no longer waiting on an open trip';

    public function handle(CheckoutFinalizationService $finalizer, ErpContext $erp): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $limit = max(1, (int) $this->option('limit'));
        $orgFilter = $this->option('organization_id') ? (int) $this->option('organization_id') : null;

        $sales = Sale::query()
            ->with(['items', 'dispatchTrips'])
            ->where('stock_balanced', 0)
            ->whereNull('deleted_at')
            ->whereNotIn('status', ['cancelled', 'expired', 'draft', 'held', 'pending_approval'])
            ->when($orgFilter, fn ($q) => $q->where('organization_id', $orgFilter))
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $due = 0;
        $ok = 0;
        $failed = 0;

        foreach ($sales as $sale) {
            $user = User::query()->find($sale->cashier_id)
                ?? User::query()->where('organization_id', $sale->organization_id)->where('is_admin', true)->orderBy('id')->first()
                ?? User::query()->where('organization_id', $sale->organization_id)->orderBy('id')->first();

            if (! $user) {
                $this->warn("Sale #{$sale->id} skipped — no actor user for org {$sale->organization_id}");
                $failed++;

                continue;
            }

            $gate = $erp->gateForUser($user);
            if (! $finalizer->deferredSaleStockIsDue($sale, $gate)) {
                continue;
            }

            $due++;
            $this->line("Sale #{$sale->id} order {$sale->order_num} {$sale->status} (org {$sale->organization_id})");
            if ($dryRun) {
                continue;
            }

            try {
                $finalizer->deductDeferredSaleStockIfDue($sale->fresh(['items', 'dispatchTrips']) ?? $sale, $user, $gate);
                $ok++;
                $this->info('  deducted');
            } catch (\Throwable $e) {
                $failed++;
                Log::error('inventory:deduct-due-deferred-sale-stock failed', [
                    'sale_id' => $sale->id,
                    'message' => $e->getMessage(),
                ]);
                $this->error('  '.$e->getMessage());
            }
        }

        $this->info(($dryRun ? '[dry-run] ' : '')."Due {$due} sale(s); deducted {$ok}; failed {$failed}.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
