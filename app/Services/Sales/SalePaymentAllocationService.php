<?php

namespace App\Services\Sales;

use App\Models\CustomerInvoicePayment;
use App\Models\Customer;
use App\Models\Organization;
use App\Models\PaymentMethod;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\TillFloatSession;
use App\Models\User;
use App\Services\Accounting\CustomerAccountCreditService;
use App\Services\Accounting\CustomerInvoiceService;
use App\Services\Accounting\CustomerPaymentJournalService;
use App\Services\Erp\ErpContext;
use App\Services\Erp\OrderWorkflowService;
use App\Services\Erp\SalePaymentColumnMapper;
use App\Services\Fulfillment\TripAutoCloseService;
use App\Services\Notifications\CustomerNotificationService;
use App\Support\DeadlockSafe;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class SalePaymentAllocationService
{
    public function __construct(protected ErpContext $erp) {}

    /**
     * @param  array{payment_method_id: int, amount: float, reference_number?: ?string, float_session_id?: ?int, received_by?: ?int}  $payment
     */
    public function allocate(
        Sale $sale,
        array $payment,
        User $user,
        bool $storeOverpaymentAsCredit = false,
        bool $applyCustomerCredit = false,
    ): Sale
    {
        return $this->allocateMany(
            $sale,
            [$payment],
            $user,
            $storeOverpaymentAsCredit,
            $applyCustomerCredit,
        );
    }

    /**
     * Record one or more tenders in a single transaction.
     *
     * Split methods (cash + M-Pesa) must succeed or fail together. Posting them
     * one request at a time left the first tender on the sale when the next 422'd,
     * so cashiers saw "Payment failed" on an order that was already partial/paid.
     *
     * Partial-vs-full is judged on the batch total, not each line — otherwise a
     * full settlement of 4,000 cash + 6,000 M-Pesa is rejected as a 4,000 partial.
     *
     * @param  list<array{payment_method_id: int, amount: float, reference_number?: ?string, float_session_id?: ?int, received_by?: ?int}>  $payments
     */
    public function allocateMany(
        Sale $sale,
        array $payments,
        User $user,
        bool $storeOverpaymentAsCredit = false,
        bool $applyCustomerCredit = false,
    ): Sale
    {
        $sale = $sale->fresh() ?? $sale;
        $normalized = $this->normalizePaymentBatch(
            $payments,
            $applyCustomerCredit,
            (int) $sale->organization_id,
            $sale->branch_id ? (int) $sale->branch_id : null,
        );
        $batchTotal = round(array_sum(array_column($normalized, 'amount')), 2);

        if (! $applyCustomerCredit && ! $storeOverpaymentAsCredit) {
            $this->assertAmountWithinBalanceDue($sale, $batchTotal);
            $this->assertPartialPaymentAllowed($sale, $batchTotal, $user);
        }

        return DeadlockSafe::transaction(function () use (
            $sale,
            $normalized,
            $batchTotal,
            $user,
            $storeOverpaymentAsCredit,
            $applyCustomerCredit,
        ) {
            $sale = Sale::query()->lockForUpdate()->findOrFail($sale->id);

            if ($applyCustomerCredit) {
                if (! $sale->customer_num) {
                    throw ValidationException::withMessages([
                        'apply_customer_credit' => ['Select a saved customer before using account credit.'],
                    ]);
                }
                $this->applyCustomerCreditToSale($sale, $user);
                $sale = $sale->fresh() ?? $sale;
            }

            $balanceDue = round(max(0, (float) $sale->order_total - (float) $sale->amount_paid), 2);
            if ($storeOverpaymentAsCredit && $batchTotal - $balanceDue > 0.01) {
                $salesSettings = $this->erp->gateForUser($user)->moduleSettings('sales');
                if (! filter_var(
                    $salesSettings['allow_debtors_overpayment'] ?? false,
                    FILTER_VALIDATE_BOOLEAN,
                )) {
                    throw ValidationException::withMessages([
                        'store_overpayment_as_credit' => ['Overpayments are not enabled for this organization.'],
                    ]);
                }
            }
            if ($batchTotal - $balanceDue > 0.01 && ! $storeOverpaymentAsCredit) {
                $this->assertAmountWithinBalanceDue($sale, $batchTotal);
            }
            if ($batchTotal > 0.01) {
                $this->assertPartialPaymentAllowed($sale, min($batchTotal, $balanceDue), $user);
            } elseif ($balanceDue > 0.01) {
                throw ValidationException::withMessages([
                    'amount' => ['Enter a payment amount or apply available customer account credit.'],
                ]);
            }
            if ($storeOverpaymentAsCredit && $batchTotal - $balanceDue > 0.01 && ! $sale->customer_num) {
                throw ValidationException::withMessages([
                    'store_overpayment_as_credit' => ['Overpayments can only be saved as credit for a saved customer.'],
                ]);
            }

            $remainingDue = $balanceDue;
            $cashPayments = [];
            $overpayments = [];
            foreach ($normalized as $payment) {
                $applied = round(min((float) $payment['amount'], $remainingDue), 2);
                if ($applied > 0.009) {
                    $cashPayments[] = array_merge($payment, ['amount' => $applied]);
                    $remainingDue = round($remainingDue - $applied, 2);
                }

                $excess = round((float) $payment['amount'] - $applied, 2);
                if ($excess > 0.009) {
                    $overpayments[] = array_merge($payment, ['amount' => $excess]);
                }
            }

            foreach ($cashPayments as $payment) {
                $sale = $this->applyLockedPayment($sale, $payment, $user);
            }

            foreach ($overpayments as $overpayment) {
                app(CustomerAccountCreditService::class)->recordReceived(
                    (int) $sale->organization_id,
                    (int) $sale->customer_num,
                    $sale->branch_id ? (int) $sale->branch_id : null,
                    (int) $sale->id,
                    (int) $overpayment['payment_method_id'],
                    (float) $overpayment['amount'],
                    $overpayment['reference_number'] ?? null,
                    $user->id,
                    'Overpayment on Order #'.(string) $sale->order_num,
                );
            }

            return $sale->fresh() ?? $sale;
        });
    }

    /**
     * @param  list<array<string, mixed>>  $payments
     * @return list<array{payment_method_id: int, amount: float, reference_number?: ?string, float_session_id?: ?int, received_by?: ?int}>
     */
    protected function normalizePaymentBatch(
        array $payments,
        bool $allowEmpty,
        int $organizationId,
        ?int $branchId,
    ): array
    {
        $normalized = [];
        foreach ($payments as $payment) {
            $amount = round((float) ($payment['amount'] ?? 0), 2);
            if ($amount <= 0) {
                if ($allowEmpty && abs($amount) < 0.01) {
                    continue;
                }
                throw ValidationException::withMessages([
                    'amount' => ['Payment amount must be positive.'],
                ]);
            }
            $methodId = (int) ($payment['payment_method_id'] ?? 0);
            if ($methodId <= 0) {
                throw ValidationException::withMessages([
                    'payment_method_id' => ['Select a payment method.'],
                ]);
            }
            $normalized[] = array_merge($payment, [
                'amount' => $amount,
                'payment_method_id' => $methodId,
            ]);
        }

        if ($normalized === [] && ! $allowEmpty) {
            throw ValidationException::withMessages([
                'amount' => ['Enter a payment amount greater than zero.'],
            ]);
        }

        $methodIds = array_values(array_unique(array_map(
            static fn (array $row): int => (int) $row['payment_method_id'],
            $normalized,
        )));
        $methods = PaymentMethod::query()
            ->where('organization_id', $organizationId)
            ->forBranch($branchId)
            ->whereIn('id', $methodIds)
            ->get()
            ->keyBy(fn (PaymentMethod $method) => (int) $method->id);
        $cashEnabled = app(\App\Services\Organization\OrganizationReferenceDataService::class)
            ->cashRecordingEnabled($organizationId);
        foreach ($methodIds as $methodId) {
            $method = $methods->get($methodId);
            if (! $method) {
                throw ValidationException::withMessages([
                    'payment_method_id' => ['Payment method is not available for this organization and branch.'],
                ]);
            }
            if (OrgPaymentMethodFilter::isCashCode((string) $method->method_code)
                && (! $cashEnabled || ! OrgPaymentMethodFilter::settingEnabled($method->is_active ?? true))
            ) {
                throw ValidationException::withMessages([
                    'payment_method_id' => ['Cash payments are disabled for this organization.'],
                ]);
            }
        }

        return $normalized;
    }

    protected function applyCustomerCreditToSale(Sale $sale, User $user): float
    {
        $organizationId = (int) $sale->organization_id;
        $customerNum = (int) $sale->customer_num;
        Customer::query()
            ->where('organization_id', $organizationId)
            ->where('customer_num', $customerNum)
            ->lockForUpdate()
            ->firstOrFail();

        $balanceDue = round(max(0, (float) $sale->order_total - (float) $sale->amount_paid), 2);
        if ($balanceDue < 0.01) {
            return 0.0;
        }

        $creditService = app(CustomerAccountCreditService::class);
        $receipts = $creditService->lockAvailableReceipts($organizationId, $customerNum);
        $available = round((float) $receipts->sum('available'), 2);
        $toApply = round(min($balanceDue, $available), 2);
        if ($toApply < 0.01) {
            throw ValidationException::withMessages([
                'apply_customer_credit' => ['This customer has no available account credit.'],
            ]);
        }

        $invoice = app(CustomerInvoiceService::class)->ensureForSale(
            $sale,
            $user,
            (float) $sale->order_total,
            (float) $sale->amount_paid,
        );
        if (! $invoice) {
            throw ValidationException::withMessages([
                'apply_customer_credit' => ['Could not apply customer credit to this order.'],
            ]);
        }

        $remaining = $toApply;
        foreach ($receipts as $row) {
            if ($remaining < 0.01) {
                break;
            }
            $receipt = $row['receipt'];
            $amount = round(min($remaining, (float) $row['available']), 2);
            if ($amount < 0.01) {
                continue;
            }

            $transaction = $creditService->recordApplied(
                $receipt,
                (int) $sale->id,
                $amount,
                $user->id,
            );
            CustomerInvoicePayment::create([
                'customer_invoice_id' => $invoice->id,
                'customer_num' => $customerNum,
                'payment_method_id' => (int) $receipt->payment_method_id,
                'amount_paid' => $amount,
                'amount_due_snapshot' => $balanceDue,
                'reference_number' => $receipt->reference_number,
                'date_paid' => now()->toDateString(),
                'received_by' => $user->id,
                'organization_id' => $organizationId,
                'branch_id' => $sale->branch_id ? (int) $sale->branch_id : null,
                'notes' => 'Applied customer account credit',
                'is_account_credit_application' => true,
                'account_credit_transaction_id' => $transaction->id,
            ]);
            $remaining = round($remaining - $amount, 2);
        }

        $applied = round($toApply - $remaining, 2);
        $newPaid = round((float) $sale->amount_paid + $applied, 2);
        $paymentStatus = $this->derivePaymentStatus((float) $sale->order_total, $newPaid);
        $gate = $this->erp->gateForUser($user);
        $workflow = OrderWorkflowService::forGate($gate);
        $orderStatus = $workflow->resolveStatusAfterPayment(
            (string) $sale->channel,
            (string) $sale->status,
            $newPaid,
            (float) $sale->order_total,
            (bool) $sale->is_credit_sale,
            'CUSTOMER_CREDIT',
            ! empty($gate->moduleSettings('sales')['allow_credit_pay_now']),
        );

        $updates = [
            'amount_paid' => $newPaid,
            'payment_status' => $paymentStatus,
            'payment_method_code' => 'CUSTOMER_CREDIT',
        ];
        if ($sale->status !== 'cancelled' && $sale->status !== 'held') {
            $updates['status'] = $orderStatus;
            if ($workflow->isTerminalStatus($orderStatus, (string) $sale->channel)) {
                $updates['completed_at'] = $sale->completed_at ?? now();
            }
        }
        $sale->update($updates);

        app(CustomerInvoiceService::class)->syncPaidTotalsFromPayments($invoice->fresh());
        app(CustomerInvoiceService::class)->refreshCustomerBalance($organizationId, $customerNum);
        app(TripAutoCloseService::class)->tryAutoCloseTripsForSale($sale->fresh(), $user);

        return $applied;
    }

    /**
     * @param  array{payment_method_id: int, amount: float, reference_number?: ?string, float_session_id?: ?int, received_by?: ?int}  $payment
     */
    protected function applyLockedPayment(Sale $sale, array $payment, User $user): Sale
    {
        $amount = round((float) $payment['amount'], 2);
        $this->assertAmountWithinBalanceDue($sale, $amount);

        $priorPaid = (float) $sale->amount_paid;
        $collectsReceivable = (bool) $sale->is_credit_sale
            || $sale->customer_num
            || $priorPaid + 0.01 < (float) $sale->order_total;

        SalePayment::create([
            'sale_id' => $sale->id,
            'payment_method_id' => $payment['payment_method_id'],
            'amount' => $amount,
            'reference_number' => $payment['reference_number'] ?? null,
            'float_session_id' => $this->resolvePaymentFloatSessionId($payment, $user),
        ]);

        $newPaid = (float) $sale->amount_paid + $amount;
        $paymentStatus = $this->derivePaymentStatus((float) $sale->order_total, $newPaid);

        $gate = $this->erp->gateForUser($user);
        $workflow = OrderWorkflowService::forGate($gate);
        $salesSettings = $gate->moduleSettings('sales');
        $method = PaymentMethod::find($payment['payment_method_id']);
        $paymentMethodCode = $method?->method_code ?? 'CASH';

        $orderStatus = $workflow->resolveStatusAfterPayment(
            (string) $sale->channel,
            (string) $sale->status,
            $newPaid,
            (float) $sale->order_total,
            (bool) $sale->is_credit_sale,
            $paymentMethodCode,
            // Backoffice collect installments only — not External POS checkout.
            ! empty($salesSettings['allow_credit_pay_now']),
        );

        $updates = [
            'amount_paid' => $newPaid,
            'payment_status' => $paymentStatus,
            // Keep primary method in sync for Orders/Sales Method column — cheque/bank
            // tenders do not write cash/mpesa buckets, so the list UI relies on this code.
            'payment_method_code' => $paymentMethodCode,
        ];

        if ($sale->status !== 'cancelled' && $sale->status !== 'held') {
            $updates['status'] = $orderStatus;
            if ($workflow->isTerminalStatus($orderStatus, (string) $sale->channel)) {
                $updates['completed_at'] = $sale->completed_at ?? now();
            }
        }

        $sale->update($updates);
        SalePaymentColumnMapper::applyToSale($sale->fresh(), $paymentMethodCode, $amount);

        if ($sale->customer_num) {
            $invoice = app(CustomerInvoiceService::class)->ensureForSale(
                $sale->fresh(),
                $user,
                (float) $sale->order_total,
                $newPaid,
            );
            if ($invoice) {
                CustomerInvoicePayment::create([
                    'customer_invoice_id' => $invoice->id,
                    'customer_num' => $sale->customer_num,
                    'payment_method_id' => $payment['payment_method_id'],
                    'amount_paid' => $amount,
                    'date_paid' => now()->toDateString(),
                    'received_by' => $payment['received_by'] ?? $user->id,
                    'organization_id' => $sale->organization_id,
                    'branch_id' => $sale->branch_id ? (int) $sale->branch_id : null,
                    'reference_number' => $payment['reference_number'] ?? null,
                ]);
            }
        }

        $sale = $sale->fresh();
        app(TripAutoCloseService::class)->tryAutoCloseTripsForSale($sale, $user);

        app(\App\Services\Audit\OperationalAuditService::class)->logSalePayment(
            $user,
            $sale,
            $amount,
            isset($payment['payment_method_id']) ? (int) $payment['payment_method_id'] : null,
        );

        if ($collectsReceivable) {
            $gate = $this->erp->gateForUser($user);
            app(CustomerPaymentJournalService::class)->postIfEnabled(
                $sale,
                $user,
                $gate,
                $amount,
                (int) $payment['payment_method_id'],
            );
        }

        $organization = Organization::find($user->organization_id);
        if ($organization) {
            app(CustomerNotificationService::class)->notifyDebtorPayment($sale, $organization, $amount);
        }

        return $sale->fresh() ?? $sale;
    }

    public function assertAmountWithinBalanceDue(Sale $sale, float $amount): void
    {
        $orderTotal = round((float) $sale->order_total, 2);
        $alreadyPaid = round((float) $sale->amount_paid, 2);
        $balanceDue = round(max(0, $orderTotal - $alreadyPaid), 2);

        if ($balanceDue <= 0.01) {
            throw ValidationException::withMessages([
                'amount' => ['This order has already been fully paid.'],
            ]);
        }

        if ($amount - $balanceDue > 0.01) {
            throw ValidationException::withMessages([
                'amount' => [sprintf(
                    'Payment of %.2f exceeds the amount due of %.2f. Enter the correct amount to continue.',
                    $amount,
                    $balanceDue,
                )],
            ]);
        }
    }

    /**
     * Backoffice Collect payment installments — gated by allow_credit_pay_now only.
     * Does not affect External POS / Create order checkout (those never call this service).
     */
    public function assertPartialPaymentAllowed(Sale $sale, float $amount, User $user): void
    {
        $orderTotal = round((float) $sale->order_total, 2);
        $alreadyPaid = round((float) $sale->amount_paid, 2);
        $balanceDue = round(max(0, $orderTotal - $alreadyPaid), 2);

        if ($amount + 0.01 >= $balanceDue) {
            return;
        }

        $salesSettings = $this->erp->gateForUser($user)->moduleSettings('sales');
        if (! empty($salesSettings['allow_credit_pay_now'])) {
            return;
        }

        throw ValidationException::withMessages([
            'amount' => ['Enter the full amount due, or enable “Allow collecting small payments” in sales settings (backoffice Collect payment).'],
        ]);
    }

    protected function derivePaymentStatus(float $total, float $paid): string
    {
        if ($paid <= 0) {
            return 'unpaid';
        }
        if ($paid + 0.01 >= $total) {
            return 'paid';
        }

        return 'partial';
    }

    /** @param  array<string, mixed>  $payment */
    protected function resolvePaymentFloatSessionId(array $payment, User $user): ?int
    {
        $sessionId = isset($payment['float_session_id']) ? (int) $payment['float_session_id'] : null;

        // When the cashier has an open till session, debtor collections must land on
        // that session so X / Z / End of Day show "Invoice sales (paid debtors)".
        if (! $sessionId) {
            $open = TillFloatSession::query()
                ->where('cashier_id', $user->id)
                ->whereRaw('LOWER(status) = ?', ['open'])
                ->orderByDesc('id')
                ->first();

            return $open ? (int) $open->id : null;
        }

        $session = TillFloatSession::find($sessionId);
        if (! $session || strtolower((string) $session->status) !== 'open') {
            throw new InvalidArgumentException('Payments can only be linked to an open till session.');
        }
        if ((int) $session->cashier_id !== (int) $user->id) {
            throw new InvalidArgumentException('Till session belongs to another cashier.');
        }

        return $sessionId;
    }
}
