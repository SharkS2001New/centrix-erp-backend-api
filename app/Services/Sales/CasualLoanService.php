<?php

namespace App\Services\Sales;

use App\Models\PaymentMethod;
use App\Models\ServiceLaborerLoan;
use App\Models\ServiceLaborerLoanRepayment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class CasualLoanService
{
    public const PAYOUTS_PER_WEEK = 2;

    public function outstanding(int $organizationId, array $branchIds, int $laborerId): float
    {
        if ($branchIds === [] || ! Schema::hasTable('service_laborer_loans')) {
            return 0.0;
        }

        return round((float) ServiceLaborerLoan::query()
            ->where('organization_id', $organizationId)
            ->whereIn('branch_id', $branchIds)
            ->where('service_laborer_id', $laborerId)
            ->where('status', 'open')
            ->sum('balance'), 2);
    }

    /**
     * @return array{loan_balance: float, installment_amount: float, expected_total: float}
     */
    public function payoutPlan(int $organizationId, int $branchId, int $laborerId): array
    {
        return $this->payoutPlansForLaborers($organizationId, [$branchId], [$laborerId])[$laborerId]
            ?? $this->emptyPayoutPlan();
    }

    /**
     * @param  list<int>  $branchIds
     * @param  list<int>  $laborerIds
     * @return array<int, array{loan_balance: float, installment_amount: float, expected_total: float}>
     */
    public function payoutPlansForLaborers(int $organizationId, array $branchIds, array $laborerIds): array
    {
        $plans = [];
        foreach ($laborerIds as $laborerId) {
            $plans[(int) $laborerId] = $this->emptyPayoutPlan();
        }
        if ($laborerIds === [] || $branchIds === [] || ! Schema::hasTable('service_laborer_loans')) {
            return $plans;
        }

        $loans = ServiceLaborerLoan::query()
            ->where('organization_id', $organizationId)
            ->whereIn('branch_id', $branchIds)
            ->whereIn('service_laborer_id', $laborerIds)
            ->where('status', 'open')
            ->where('balance', '>', 0)
            ->orderBy('issued_on')
            ->orderBy('id')
            ->get();
        $hasInstallment = Schema::hasColumn('service_laborer_loans', 'installment_amount');
        foreach ($loans as $loan) {
            $laborerId = (int) $loan->service_laborer_id;
            $plans[$laborerId]['loan_balance'] = round(
                $plans[$laborerId]['loan_balance'] + (float) $loan->balance,
                2,
            );
            $plans[$laborerId]['expected_total'] = round(
                $plans[$laborerId]['expected_total'] + (float) ($loan->expected_total ?? $loan->amount),
                2,
            );
            if (! $hasInstallment) {
                continue;
            }
            $due = (float) ($loan->installment_amount ?? 0);
            if ($due <= 0) {
                continue;
            }
            $plans[$laborerId]['installment_amount'] = round(
                $plans[$laborerId]['installment_amount'] + min($due, (float) $loan->balance),
                2,
            );
        }

        return $plans;
    }

    /**
     * @return array{loan_balance: float, installment_amount: float, expected_total: float}
     */
    private function emptyPayoutPlan(): array
    {
        return [
            'loan_balance' => 0.0,
            'installment_amount' => 0.0,
            'expected_total' => 0.0,
        ];
    }

    /**
     * @return array{principal: float, installment_amount: float, interest_enabled: bool, interest_rate: float|null, interest_period: string|null, interest_amount: float, expected_total: float, estimated_payments: int}
     */
    public function quote(
        float $principal,
        float $installment,
        bool $interestEnabled,
        ?float $interestRate,
        ?string $interestPeriod,
    ): array {
        $principal = round($principal, 2);
        $installment = round($installment, 2);
        if ($principal <= 0 || $installment <= 0) {
            throw ValidationException::withMessages([
                'installment_amount' => ['Enter the loan amount and the installment deducted from each casual payment.'],
            ]);
        }

        $interestAmount = 0.0;
        $payments = max(1, (int) ceil($principal / $installment));
        if ($interestEnabled) {
            $rate = round((float) $interestRate, 4);
            $period = $interestPeriod === 'yearly' ? 'yearly' : 'monthly';
            if ($rate <= 0) {
                throw ValidationException::withMessages([
                    'interest_rate' => ['Enter the loan interest percentage.'],
                ]);
            }
            for ($i = 0; $i < 12; $i++) {
                $weeks = (int) ceil($payments / self::PAYOUTS_PER_WEEK);
                $months = max(1, (int) ceil($weeks / 4));
                $interestAmount = $period === 'yearly'
                    ? round($principal * ($rate / 100) * ($months / 12), 2)
                    : round($principal * ($rate / 100) * $months, 2);
                $nextPayments = max(1, (int) ceil(($principal + $interestAmount) / $installment));
                if ($nextPayments === $payments) {
                    break;
                }
                $payments = $nextPayments;
            }
        }

        return [
            'principal' => $principal,
            'installment_amount' => $installment,
            'interest_enabled' => $interestEnabled,
            'interest_rate' => $interestEnabled ? round((float) $interestRate, 4) : null,
            'interest_period' => $interestEnabled ? ($interestPeriod === 'yearly' ? 'yearly' : 'monthly') : null,
            'interest_amount' => $interestAmount,
            'expected_total' => round($principal + $interestAmount, 2),
            'estimated_payments' => $payments,
        ];
    }

    public function issue(
        int $organizationId,
        int $branchId,
        int $laborerId,
        string $issuedOn,
        float $amount,
        int $paymentMethodId,
        ?string $note,
        int $recordedBy,
        ?float $installmentAmount = null,
        bool $interestEnabled = false,
        ?float $interestRate = null,
        ?string $interestPeriod = null,
    ): ServiceLaborerLoan {
        $methodName = $this->paymentMethodName($organizationId, $branchId, $paymentMethodId);
        $amount = round($amount, 2);
        $quote = null;
        if ($installmentAmount !== null && Schema::hasColumn('service_laborer_loans', 'installment_amount')) {
            $quote = $this->quote(
                $amount,
                $installmentAmount,
                $interestEnabled,
                $interestRate,
                $interestPeriod,
            );
        } elseif ($interestEnabled) {
            throw ValidationException::withMessages([
                'installment_amount' => ['Enter the installment deducted from each casual payment.'],
            ]);
        }

        $expectedTotal = $quote['expected_total'] ?? $amount;
        $payload = [
            'organization_id' => $organizationId,
            'branch_id' => $branchId,
            'service_laborer_id' => $laborerId,
            'issued_on' => $issuedOn,
            'amount' => $amount,
            'balance' => $expectedTotal,
            'payment_method_id' => $paymentMethodId,
            'payment_method_name' => $methodName,
            'note' => $note,
            'status' => 'open',
            'recorded_by' => $recordedBy,
        ];
        if ($quote !== null) {
            $payload['installment_amount'] = $quote['installment_amount'];
            $payload['interest_enabled'] = $quote['interest_enabled'];
            $payload['interest_rate'] = $quote['interest_rate'];
            $payload['interest_period'] = $quote['interest_period'];
            $payload['interest_amount'] = $quote['interest_amount'];
            $payload['expected_total'] = $quote['expected_total'];
            $payload['estimated_payments'] = $quote['estimated_payments'];
        } elseif (Schema::hasColumn('service_laborer_loans', 'expected_total')) {
            $payload['expected_total'] = $amount;
            $payload['interest_amount'] = 0;
            $payload['interest_enabled'] = false;
        }

        return ServiceLaborerLoan::query()->create($payload);
    }

    /**
     * @return list<ServiceLaborerLoanRepayment>
     */
    public function repay(
        int $organizationId,
        array $branchIds,
        int $laborerId,
        string $repaidOn,
        float $amount,
        int $paymentMethodId,
        ?string $note,
        int $recordedBy,
        ?int $loanId = null,
        ?int $payoutId = null,
    ): array {
        $methodBranchId = (int) ($branchIds[0] ?? 0);
        $methodName = $this->paymentMethodName($organizationId, $methodBranchId, $paymentMethodId);

        return DB::transaction(function () use (
            $organizationId,
            $branchIds,
            $laborerId,
            $repaidOn,
            $amount,
            $paymentMethodId,
            $methodName,
            $note,
            $recordedBy,
            $loanId,
            $payoutId,
        ): array {
            $query = ServiceLaborerLoan::query()
                ->where('organization_id', $organizationId)
                ->whereIn('branch_id', $branchIds)
                ->where('service_laborer_id', $laborerId)
                ->where('status', 'open')
                ->where('balance', '>', 0)
                ->orderBy('issued_on')
                ->orderBy('id')
                ->lockForUpdate();
            if ($loanId !== null) {
                $query->whereKey($loanId);
            }
            $loans = $query->get();
            $available = round((float) $loans->sum('balance'), 2);
            if ($amount > $available + 0.0001) {
                throw ValidationException::withMessages([
                    'amount' => ['The repayment cannot exceed the loan balance still being serviced.'],
                ]);
            }

            $remaining = $amount;
            $repayments = [];
            foreach ($loans as $loan) {
                if ($remaining <= 0.0001) {
                    break;
                }
                $take = round(min($remaining, (float) $loan->balance), 2);
                if ($take <= 0) {
                    continue;
                }
                $row = [
                    'organization_id' => $organizationId,
                    'branch_id' => (int) $loan->branch_id,
                    'service_laborer_id' => $laborerId,
                    'loan_id' => (int) $loan->id,
                    'repaid_on' => $repaidOn,
                    'amount' => $take,
                    'payment_method_id' => $paymentMethodId,
                    'payment_method_name' => $methodName,
                    'note' => $note,
                    'recorded_by' => $recordedBy,
                ];
                if ($payoutId !== null && Schema::hasColumn('service_laborer_loan_repayments', 'payout_id')) {
                    $row['payout_id'] = $payoutId;
                }
                $repayments[] = ServiceLaborerLoanRepayment::query()->create($row);
                $balance = round((float) $loan->balance - $take, 2);
                $loan->balance = $balance;
                $loan->status = $balance <= 0.009 ? 'settled' : 'open';
                $loan->save();
                $remaining = round($remaining - $take, 2);
            }

            return $repayments;
        });
    }

    public function deductionForPayout(
        int $organizationId,
        int $branchId,
        int $laborerId,
        float $wageAmount,
        bool $waive,
        ?float $requestedAmount,
    ): float {
        if ($waive || $wageAmount <= 0) {
            return 0.0;
        }

        $plan = $this->payoutPlan($organizationId, $branchId, $laborerId);
        if ($plan['loan_balance'] <= 0) {
            if ($requestedAmount !== null && $requestedAmount > 0) {
                throw ValidationException::withMessages([
                    'loan_deduction_amount' => ['This casual has no open loan to deduct.'],
                ]);
            }

            return 0.0;
        }

        if ($requestedAmount === null) {
            return round(min($plan['installment_amount'], $plan['loan_balance'], $wageAmount), 2);
        }

        $deduction = round($requestedAmount, 2);
        if ($deduction < 0) {
            throw ValidationException::withMessages([
                'loan_deduction_amount' => ['The loan deduction cannot be negative.'],
            ]);
        }
        if ($deduction > $plan['loan_balance'] + 0.0001) {
            throw ValidationException::withMessages([
                'loan_deduction_amount' => ['The loan deduction cannot exceed the remaining loan balance.'],
            ]);
        }
        if ($deduction > $wageAmount + 0.0001) {
            throw ValidationException::withMessages([
                'loan_deduction_amount' => ['The loan deduction cannot exceed the casual wages being paid.'],
            ]);
        }

        return $deduction;
    }

    public function applyPayoutDeduction(
        int $organizationId,
        int $branchId,
        int $laborerId,
        string $paidOn,
        float $deduction,
        int $paymentMethodId,
        int $recordedBy,
        int $payoutId,
    ): void {
        if ($deduction <= 0) {
            return;
        }

        $this->repay(
            $organizationId,
            [$branchId],
            $laborerId,
            $paidOn,
            $deduction,
            $paymentMethodId,
            'Deducted from casual payout',
            $recordedBy,
            null,
            $payoutId,
        );
    }

    public function reversePayoutDeduction(int $payoutId): void
    {
        if (! Schema::hasTable('service_laborer_loan_repayments')
            || ! Schema::hasColumn('service_laborer_loan_repayments', 'payout_id')) {
            return;
        }

        DB::transaction(function () use ($payoutId): void {
            $repayments = ServiceLaborerLoanRepayment::query()
                ->where('payout_id', $payoutId)
                ->lockForUpdate()
                ->get();
            foreach ($repayments as $repayment) {
                $loan = ServiceLaborerLoan::query()
                    ->whereKey($repayment->loan_id)
                    ->lockForUpdate()
                    ->first();
                if ($loan !== null) {
                    $loan->balance = round((float) $loan->balance + (float) $repayment->amount, 2);
                    $loan->status = 'open';
                    $loan->save();
                }
                $repayment->delete();
            }
        });
    }

    private function paymentMethodName(int $organizationId, int $branchId, int $paymentMethodId): string
    {
        $method = PaymentMethod::query()
            ->where('organization_id', $organizationId)
            ->forBranch($branchId > 0 ? $branchId : null)
            ->whereKey($paymentMethodId)
            ->first();
        if ($method === null) {
            throw ValidationException::withMessages([
                'payment_method_id' => ['Select a payment method available at this branch.'],
            ]);
        }

        return (string) $method->method_name;
    }
}
