<?php

namespace App\Services\Accounting;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class CustomerAccountCreditService
{
    public function availableBalance(int $organizationId, int $customerNum): float
    {
        $query = DB::table('customer_account_credit_transactions')
            ->where('organization_id', $organizationId)
            ->where('customer_num', $customerNum);
        $received = 0.0;
        $applied = 0.0;
        if (\Illuminate\Support\Facades\Schema::hasColumn('customer_account_credit_transactions', 'source_type')) {
            $query->where(function ($scope) {
                $scope->whereNull('source_type')
                    ->orWhere('source_type', '!=', 'spa_deposit');
            });
            $received = (float) (clone $query)
                ->where('transaction_type', 'received')
                ->sum('amount');
            $spaReceiptIds = DB::table('customer_account_credit_transactions')
                ->where('organization_id', $organizationId)
                ->where('customer_num', $customerNum)
                ->where('source_type', 'spa_deposit')
                ->pluck('id');
            $appliedQuery = DB::table('customer_account_credit_transactions')
                ->where('organization_id', $organizationId)
                ->where('customer_num', $customerNum)
                ->where('transaction_type', 'applied');
            if ($spaReceiptIds->isNotEmpty()) {
                $appliedQuery->whereNotIn('source_transaction_id', $spaReceiptIds->all());
            }
            $applied = (float) $appliedQuery->sum('amount');
        } else {
            $received = (float) (clone $query)
                ->where('transaction_type', 'received')
                ->sum('amount');
            $applied = (float) (clone $query)
                ->where('transaction_type', 'applied')
                ->sum('amount');
        }
        return round(max(0, $received - $applied), 2);
    }

    /**
     * Lock credit receipts and return their unused portions in receipt order.
     *
     * @return Collection<int, array{receipt: object, available: float}>
     */
    public function lockAvailableReceipts(int $organizationId, int $customerNum): Collection
    {
        return DB::table('customer_account_credit_transactions')
            ->where('organization_id', $organizationId)
            ->where('customer_num', $customerNum)
            ->where('transaction_type', 'received')
            ->where(function ($query) {
                $query->whereNull('source_type')
                    ->orWhere('source_type', '!=', 'spa_deposit');
            })
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->map(function (object $receipt): array {
                $applied = (float) DB::table('customer_account_credit_transactions')
                    ->where('source_transaction_id', $receipt->id)
                    ->where('transaction_type', 'applied')
                    ->sum('amount');

                return [
                    'receipt' => $receipt,
                    'available' => round(max(0, (float) $receipt->amount - $applied), 2),
                ];
            })
            ->filter(fn (array $row) => $row['available'] > 0.009)
            ->values();
    }

    public function recordReceived(
        int $organizationId,
        int $customerNum,
        ?int $branchId,
        ?int $saleId,
        ?int $paymentMethodId,
        float $amount,
        ?string $referenceNumber,
        ?int $createdBy,
        string $notes,
        ?string $sourceType = null,
    ): object {
        $attributes = [
            'organization_id' => $organizationId,
            'customer_num' => $customerNum,
            'branch_id' => $branchId,
            'sale_id' => $saleId,
            'source_transaction_id' => null,
            'transaction_type' => 'received',
            'amount' => round($amount, 2),
            'payment_method_id' => $paymentMethodId,
            'reference_number' => $referenceNumber,
            'transaction_date' => now()->toDateString(),
            'created_by' => $createdBy,
            'notes' => $notes,
            'created_at' => now(),
            'updated_at' => now(),
        ];
        if (\Illuminate\Support\Facades\Schema::hasColumn('customer_account_credit_transactions', 'source_type')) {
            $attributes['source_type'] = $sourceType;
        }
        $id = DB::table('customer_account_credit_transactions')->insertGetId($attributes);

        return (object) DB::table('customer_account_credit_transactions')->find($id);
    }

    public function recordApplied(
        object $receipt,
        ?int $saleId,
        float $amount,
        ?int $createdBy,
        string $notes = 'Customer account credit applied to order',
    ): object {
        $id = DB::table('customer_account_credit_transactions')->insertGetId([
            'organization_id' => $receipt->organization_id,
            'customer_num' => $receipt->customer_num,
            'branch_id' => $receipt->branch_id,
            'sale_id' => $saleId,
            'source_transaction_id' => $receipt->id,
            'transaction_type' => 'applied',
            'amount' => round($amount, 2),
            'payment_method_id' => $receipt->payment_method_id,
            'reference_number' => $receipt->reference_number,
            'transaction_date' => now()->toDateString(),
            'created_by' => $createdBy,
            'notes' => $notes,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return (object) DB::table('customer_account_credit_transactions')->find($id);
    }
}
