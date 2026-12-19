<?php

namespace App\Services\Spa;

use App\Models\Spa\SpaAppointment;
use App\Models\Spa\SpaDepositTransaction;
use App\Services\Accounting\CustomerAccountCreditService;
use Illuminate\Support\Collection;

class SpaDepositService
{
    /**
     * Lock all unspent receipts for a client before applying them to a checkout.
     *
     * @return Collection<int, array{receipt: SpaDepositTransaction, available: float}>
     */
    public function lockAvailableReceipts(int $organizationId, int $customerNum): Collection
    {
        return SpaDepositTransaction::query()
            ->join('spa_appointments', 'spa_appointments.id', '=', 'spa_deposit_transactions.appointment_id')
            ->where('spa_deposit_transactions.organization_id', $organizationId)
            ->where('spa_deposit_transactions.customer_num', $customerNum)
            ->where('spa_deposit_transactions.transaction_type', 'received')
            ->whereNotIn('spa_appointments.status', ['cancelled', 'no_show', 'no-show'])
            ->orderBy('id')
            ->select('spa_deposit_transactions.*')
            ->lockForUpdate()
            ->get()
            ->map(function (SpaDepositTransaction $receipt): array {
                $consumed = (float) SpaDepositTransaction::query()
                    ->where('source_transaction_id', $receipt->id)
                    ->whereIn('transaction_type', ['applied', 'refunded', 'forfeited'])
                    ->sum('amount');

                return [
                    'receipt' => $receipt,
                    'available' => round(max(0, (float) $receipt->amount - $consumed), 2),
                ];
            })
            ->filter(fn (array $row) => $row['available'] > 0.009)
            ->values();
    }

    public function recordReceipt(
        SpaAppointment $appointment,
        int $paymentMethodId,
        float $amount,
        ?string $referenceNumber,
        ?string $idempotencyKey,
        ?int $createdBy,
    ): SpaDepositTransaction {
        if ($idempotencyKey) {
            $existing = SpaDepositTransaction::query()
                ->where('organization_id', $appointment->organization_id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing) {
                return $existing;
            }
        }

        $receipt = SpaDepositTransaction::query()->create([
            'organization_id' => $appointment->organization_id,
            'branch_id' => $appointment->branch_id,
            'appointment_id' => $appointment->id,
            'customer_num' => $appointment->customer_num,
            'transaction_type' => 'received',
            'payment_method_id' => $paymentMethodId,
            'amount' => round($amount, 2),
            'reference_number' => $referenceNumber,
            'idempotency_key' => $idempotencyKey,
            'created_by' => $createdBy,
        ]);
        $accountCredit = app(CustomerAccountCreditService::class)->recordReceived(
            (int) $appointment->organization_id,
            (int) $appointment->customer_num,
            (int) $appointment->branch_id,
            null,
            $paymentMethodId,
            $amount,
            $referenceNumber,
            $createdBy,
            'SPA appointment deposit:'.$appointment->id,
            'spa_deposit',
        );
        $receipt->update(['account_credit_transaction_id' => $accountCredit->id]);

        return $receipt->fresh();
    }

    public function recordConsumption(
        SpaDepositTransaction $receipt,
        string $type,
        float $amount,
        ?int $saleId,
        ?int $salePaymentId,
        ?int $paymentMethodId,
        ?string $referenceNumber,
        ?string $notes,
        ?int $createdBy,
    ): SpaDepositTransaction {
        $consumption = SpaDepositTransaction::query()->create([
            'organization_id' => $receipt->organization_id,
            'branch_id' => $receipt->branch_id,
            'appointment_id' => $receipt->appointment_id,
            'customer_num' => $receipt->customer_num,
            'transaction_type' => $type,
            'source_transaction_id' => $receipt->id,
            'sale_id' => $saleId,
            'sale_payment_id' => $salePaymentId,
            'payment_method_id' => $paymentMethodId ?? $receipt->payment_method_id,
            'amount' => round($amount, 2),
            'reference_number' => $referenceNumber ?? $receipt->reference_number,
            'notes' => $notes,
            'created_by' => $createdBy,
        ]);
        $accountReceipt = $receipt->account_credit_transaction_id
            ? \Illuminate\Support\Facades\DB::table('customer_account_credit_transactions')
                ->where('id', $receipt->account_credit_transaction_id)
                ->first()
            : null;
        if ($accountReceipt) {
            app(CustomerAccountCreditService::class)->recordApplied(
                $accountReceipt,
                $saleId,
                $amount,
                $createdBy,
                match ($type) {
                    'applied' => 'SPA appointment deposit applied to service checkout',
                    'refunded' => 'SPA appointment deposit refunded: '.($notes ?? ''),
                    'forfeited' => 'SPA appointment deposit forfeited: '.($notes ?? ''),
                    default => 'SPA appointment deposit adjustment',
                },
            );
        }

        return $consumption;
    }

    /**
     * @return array{
     *   required_amount: float,
     *   received_amount: float,
     *   applied_amount: float,
     *   refunded_amount: float,
     *   forfeited_amount: float,
     *   available_amount: float,
     *   status: string,
     *   transactions: list<array<string, mixed>>
     * }
     */
    public function appointmentSummary(SpaAppointment $appointment): array
    {
        $transactions = SpaDepositTransaction::query()
            ->where('appointment_id', $appointment->id)
            ->orderBy('id')
            ->get();
        return [
            ...$this->appointmentTotals($appointment),
            'transactions' => $transactions->map(fn (SpaDepositTransaction $transaction) => [
                'id' => $transaction->id,
                'type' => $transaction->transaction_type,
                'amount' => round((float) $transaction->amount, 2),
                'payment_method_id' => $transaction->payment_method_id,
                'reference' => $transaction->reference_number,
                'notes' => $transaction->notes,
                'created_at' => $transaction->created_at?->toIso8601String(),
            ])->all(),
        ];
    }

    /** @return array{required_amount: float, received_amount: float, applied_amount: float, refunded_amount: float, forfeited_amount: float, available_amount: float, status: string} */
    public function appointmentTotals(SpaAppointment $appointment): array
    {
        $totals = SpaDepositTransaction::query()
            ->where('appointment_id', $appointment->id)
            ->selectRaw("
                COALESCE(SUM(CASE WHEN transaction_type = 'received' THEN amount ELSE 0 END), 0) as received,
                COALESCE(SUM(CASE WHEN transaction_type = 'applied' THEN amount ELSE 0 END), 0) as applied,
                COALESCE(SUM(CASE WHEN transaction_type = 'refunded' THEN amount ELSE 0 END), 0) as refunded,
                COALESCE(SUM(CASE WHEN transaction_type = 'forfeited' THEN amount ELSE 0 END), 0) as forfeited
            ")
            ->first();
        $received = round((float) ($totals->received ?? 0), 2);
        $applied = round((float) ($totals->applied ?? 0), 2);
        $refunded = round((float) ($totals->refunded ?? 0), 2);
        $forfeited = round((float) ($totals->forfeited ?? 0), 2);
        $available = round(max(0, $received - $applied - $refunded - $forfeited), 2);
        $status = $available > 0.009 && in_array($appointment->status, ['cancelled', 'no_show', 'no-show'], true)
            ? 'manager_decision_pending'
            : ($available > 0.009 ? 'available' : ($received > 0.009 ? 'settled' : 'unpaid'));

        return [
            'required_amount' => round((float) $appointment->deposit_required_amount, 2),
            'received_amount' => $received,
            'applied_amount' => $applied,
            'refunded_amount' => $refunded,
            'forfeited_amount' => $forfeited,
            'available_amount' => $available,
            'status' => $status,
        ];
    }
}
