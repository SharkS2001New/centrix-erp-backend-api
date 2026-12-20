<?php

namespace App\Services\Accounting;

use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\CustomerInvoiceAdjustment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CustomerBalanceDiscountService
{
    public function __construct(
        protected CustomerInvoiceService $invoices,
    ) {}

    /**
     * @param  array{amount_paid: float|int|string, payment_method_id: int, reference_number?: ?string}|null  $paymentData
     * @return array{customer: Customer, adjustments: list<CustomerInvoiceAdjustment>, payment: array|null}
     */
    public function apply(
        Customer $customer,
        User $user,
        float $discountAmount,
        ?array $paymentData = null,
    ): array {
        return DB::transaction(function () use ($customer, $user, $discountAmount, $paymentData) {
            $customer = Customer::query()
                ->where('organization_id', $customer->organization_id)
                ->where('customer_num', $customer->customer_num)
                ->lockForUpdate()
                ->firstOrFail();

            if ($customer->discount_used_this_cycle) {
                throw ValidationException::withMessages([
                    'discount_amount' => ['A discount has already been used for this balance cycle.'],
                ]);
            }

            $discountAmount = round($discountAmount, 2);
            if ($discountAmount <= 0) {
                throw ValidationException::withMessages([
                    'discount_amount' => ['Enter a discount amount greater than zero.'],
                ]);
            }

            $openInvoices = CustomerInvoice::query()
                ->where('organization_id', $customer->organization_id)
                ->where('customer_num', $customer->customer_num)
                ->whereIn('payment_status', [0, 1])
                ->whereNull('deleted_at')
                ->orderBy('invoice_date')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $balances = [];
            foreach ($openInvoices as $invoice) {
                $due = $this->invoices->balanceDueFromPayments($invoice);
                if ($due > 0.01) {
                    $balances[$invoice->id] = $due;
                }
            }

            $currentBalance = round(array_sum($balances), 2);
            if ($currentBalance <= 0.01 || $balances === []) {
                throw ValidationException::withMessages([
                    'balance' => ['There is no outstanding invoice balance to adjust.'],
                ]);
            }
            if ($discountAmount - $currentBalance > 0.009) {
                throw ValidationException::withMessages([
                    'discount_amount' => ['The discount cannot exceed the current outstanding balance.'],
                ]);
            }

            $adjustments = [];
            $this->allocate(
                $openInvoices,
                $balances,
                -$discountAmount,
                'discount',
                'Customer balance discount',
                $customer,
                $user,
                $adjustments,
            );

            foreach ($openInvoices as $invoice) {
                $this->invoices->presentInvoiceBalances($invoice->fresh());
            }

            $payment = $paymentData === null
                ? null
                : app(CustomerReceivablePaymentService::class)->receive(
                    $customer,
                    $user,
                    $paymentData,
                );

            $this->invoices->refreshCustomerBalance(
                (int) $customer->organization_id,
                (int) $customer->customer_num,
            );

            $customer->refresh();
            $customer->forceFill([
                'discount_used_this_cycle' => (float) $customer->current_balance > 0.01,
            ])->save();

            return [
                'customer' => $customer->fresh(),
                'adjustments' => $adjustments,
                'payment' => $payment,
            ];
        });
    }

    /**
     * @param  array<int, float>  $balances
     * @param  list<CustomerInvoiceAdjustment>  $created
     */
    private function allocate(
        iterable $invoices,
        array &$balances,
        float $amount,
        string $type,
        string $description,
        Customer $customer,
        User $user,
        array &$created,
    ): void {
        $remaining = abs(round($amount, 2));
        if ($remaining <= 0.009) {
            return;
        }

        foreach ($invoices as $invoice) {
            $due = round((float) ($balances[$invoice->id] ?? 0), 2);
            if ($amount < 0 && $due <= 0.009) {
                continue;
            }

            $allocated = $amount > 0 ? $remaining : min($remaining, $due);
            if ($allocated <= 0.009) {
                continue;
            }

            $signedAmount = $amount > 0 ? $allocated : -$allocated;
            $created[] = CustomerInvoiceAdjustment::create([
                'customer_invoice_id' => $invoice->id,
                'organization_id' => $customer->organization_id,
                'customer_num' => $customer->customer_num,
                'branch_id' => $invoice->branch_id ?? $user->branch_id,
                'adjustment_type' => $type,
                'amount' => $signedAmount,
                'adjustment_date' => now()->toDateString(),
                'description' => $description,
                'created_by' => $user->id,
            ]);

            $balances[$invoice->id] = round($due + $signedAmount, 2);
            $remaining = round($remaining - $allocated, 2);
            if ($remaining <= 0.009) {
                return;
            }
        }

        if ($remaining > 0.009) {
            throw ValidationException::withMessages([
                'balance' => ['The requested adjustment exceeds the outstanding invoice balance.'],
            ]);
        }
    }
}
