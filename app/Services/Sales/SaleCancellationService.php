<?php

namespace App\Services\Sales;

use App\Http\Controllers\Api\V1\Operations\Concerns\HandlesInventory;
use App\Models\CartLine;
use App\Models\Product;
use App\Models\Sale;
use App\Models\TemporaryCart;
use App\Models\User;
use App\Services\Accounting\CustomerInvoiceService;
use App\Services\Accounting\ReferenceJournalReversalService;
use App\Services\Erp\CapabilityGate;
use App\Services\Erp\ErpContext;
use App\Services\Erp\OrderWorkflowService;
use App\Services\Audit\AuditLogger;
use App\Services\Notifications\ActionRequestService;
use App\Support\DeadlockSafe;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

class SaleCancellationService
{
    use HandlesInventory;

    public function __construct(protected ErpContext $erp) {}

    public function cancelSale(Sale $sale, User $user, ?CapabilityGate $gate = null): Sale
    {
        $gate ??= $this->erp->gateForUser($user);
        $workflow = OrderWorkflowService::forGate($gate);
        $from = (string) $sale->status;

        if ($from === 'cancelled') {
            return $sale;
        }

        if (! $workflow->canTransition($from, 'cancelled', $sale->channel, $sale->payment_status)) {
            throw new InvalidArgumentException(
                "Cannot cancel order from {$from}.",
            );
        }

        if (! $workflow->orderCancellationEnabled()) {
            throw new InvalidArgumentException('Order cancellation is disabled for this organization.');
        }

        DeadlockSafe::transaction(function () use ($sale, $user, $gate, $from) {
            $this->restoreCancelledSaleStock($sale, $user);

            $meta = $sale->fulfillment_meta ?? [];
            $meta['status_before_cancel'] = $from;

            // Keep pos_order_num on cancelled sales so Cash Sales # stays consumed
            // (never reallocated — sequence continues at N+1 locally and online).
            // Reset payment_status so cancelled ghosts cannot look "partial" in stale indexes.
            $sale->update([
                'status' => 'cancelled',
                'payment_status' => 'unpaid',
                'cancelled_at' => now(),
                'cancelled_by' => $user->id,
                'stock_balanced' => 0,
                'fulfillment_meta' => $meta,
            ]);

            app(CustomerInvoiceService::class)->voidForCancelledSale($sale->fresh(), $user);
            app(ServiceSaleExpenseService::class)->cancelForSale($sale, $user, $gate);
            app(ServiceMaterialDebtService::class)->cancelForSale($sale);
            app(ServiceCasualPayService::class)->reverseEarningsForSale($sale);

            app(ReferenceJournalReversalService::class)->reverseIfEnabled(
                'sale',
                (int) $sale->id,
                $user,
                $gate,
            );

            app(ActionRequestService::class)->cancelAllPendingForSale(
                $sale->fresh(),
                $user,
                'Order was cancelled.',
            );

            app(AuditLogger::class)->log(
                $user,
                'cancel',
                'sales',
                (int) $sale->id,
                ['status' => $from],
                ['status' => 'cancelled', 'cancelled_by' => $user->id],
            );
        });

        $fresh = $sale->fresh();
        $this->queueKraCreditForCancelledSale($fresh, $user, $gate);

        return $fresh;
    }

    /**
     * When the cancelled sale was fiscalized on KRA, create a Centrix return + credit note
     * so Comstore gets a matching credit (stock already restored above).
     */
    protected function queueKraCreditForCancelledSale(Sale $sale, User $user, CapabilityGate $gate): void
    {
        try {
            app(CustomerReturnService::class)->approveOrderCancelVoid($sale, $user, $gate);
        } catch (\Throwable $e) {
            Log::warning('Failed to queue KRA credit after order cancel', [
                'sale_id' => $sale->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function cancellationApprovalEnabled(CapabilityGate $gate): bool
    {
        $salesSettings = $gate->moduleSettings('sales');

        return ! empty($salesSettings['order_cancellation_approval_enabled']);
    }
}
