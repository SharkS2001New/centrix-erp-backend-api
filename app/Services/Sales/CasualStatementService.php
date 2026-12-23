<?php

namespace App\Services\Sales;

use App\Models\ServiceLaborer;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CasualStatementService
{
    /**
     * @param  list<int>  $branchIds
     * @return array<string, mixed>
     */
    public function periodStatement(
        int $organizationId,
        array $branchIds,
        Carbon $periodStart,
        Carbon $periodEnd,
    ): array {
        $laborerIds = $this->laborerIdsWithActivity($organizationId, $branchIds, $periodStart, $periodEnd);
        $laborers = ServiceLaborer::query()
            ->where('organization_id', $organizationId)
            ->whereIn('id', $laborerIds === [] ? [0] : $laborerIds)
            ->orderBy('full_name')
            ->orderBy('id')
            ->get();

        $rows = [];
        foreach ($laborers as $laborer) {
            $rows[] = $this->periodRow($organizationId, $branchIds, $laborer, $periodStart, $periodEnd);
        }

        return [
            'period_start' => $periodStart->toDateString(),
            'period_end' => $periodEnd->toDateString(),
            'summary' => [
                'earned_total' => round(array_sum(array_column($rows, 'earned')), 2),
                'paid_total' => round(array_sum(array_column($rows, 'paid')), 2),
                'pending_total' => round(array_sum(array_column($rows, 'pending')), 2),
                'unpaid_wages' => round(array_sum(array_column($rows, 'unpaid_wages')), 2),
                'cash_paid' => round(array_sum(array_column($rows, 'cash_paid')), 2),
                'loan_deductions' => round(array_sum(array_column($rows, 'loan_deductions')), 2),
                'loans_issued' => round(array_sum(array_column($rows, 'loans_issued')), 2),
                'loans_repaid' => round(array_sum(array_column($rows, 'loans_repaid')), 2),
                'loan_balance' => round(array_sum(array_column($rows, 'loan_balance')), 2),
            ],
            'data' => $rows,
        ];
    }

    /**
     * @param  list<int>  $branchIds
     * @return array<string, mixed>
     */
    public function laborerStatement(
        int $organizationId,
        array $branchIds,
        ServiceLaborer $laborer,
        Carbon $periodStart,
        Carbon $periodEnd,
    ): array {
        $openingUnpaid = $this->unpaidWagesBefore($organizationId, $branchIds, (int) $laborer->id, $periodStart);
        $openingLoan = $this->loanBalanceBefore($organizationId, $branchIds, (int) $laborer->id, $periodStart);
        $lines = $this->lines($organizationId, $branchIds, (int) $laborer->id, $periodStart, $periodEnd);

        $unpaid = $openingUnpaid;
        $loan = $openingLoan;
        $statementLines = [];
        foreach ($lines as $line) {
            if ($line['kind'] === 'earning') {
                $unpaid = round($unpaid + $line['amount'], 2);
            } elseif ($line['kind'] === 'payment' && $line['status'] === 'paid') {
                $unpaid = round(max(0, $unpaid - $line['amount']), 2);
            } elseif ($line['kind'] === 'loan') {
                $loan = round($loan + $line['amount'], 2);
            } elseif ($line['kind'] === 'loan_repayment') {
                $loan = round(max(0, $loan - $line['amount']), 2);
            }
            $statementLines[] = [
                ...$line,
                'unpaid_wages' => $unpaid,
                'loan_balance' => $loan,
            ];
        }

        return [
            'period_start' => $periodStart->toDateString(),
            'period_end' => $periodEnd->toDateString(),
            'laborer' => [
                'id' => (int) $laborer->id,
                'full_name' => $laborer->full_name,
                'phone' => $laborer->phone,
                'id_number' => $laborer->id_number,
            ],
            'opening' => [
                'unpaid_wages' => $openingUnpaid,
                'loan_balance' => $openingLoan,
            ],
            'closing' => [
                'unpaid_wages' => $unpaid,
                'loan_balance' => $loan,
            ],
            'lines' => $statementLines,
        ];
    }

    /**
     * @param  list<int>  $branchIds
     * @return list<int>
     */
    private function laborerIdsWithActivity(
        int $organizationId,
        array $branchIds,
        Carbon $periodStart,
        Carbon $periodEnd,
    ): array {
        $ids = collect();
        $ids = $ids->merge(
            $this->earningsQuery($organizationId, $branchIds)
                ->whereBetween('work_date', [$periodStart->toDateString(), $periodEnd->toDateString()])
                ->distinct()
                ->pluck('service_laborer_id'),
        );
        $ids = $ids->merge(
            DB::table('service_laborer_payouts')
                ->where('organization_id', $organizationId)
                ->whereIn('branch_id', $branchIds)
                ->whereBetween('paid_on', [$periodStart->toDateString(), $periodEnd->toDateString()])
                ->distinct()
                ->pluck('service_laborer_id'),
        );
        if (Schema::hasTable('service_laborer_loans')) {
            $ids = $ids->merge(
                DB::table('service_laborer_loans')
                    ->where('organization_id', $organizationId)
                    ->whereIn('branch_id', $branchIds)
                    ->where(function ($query) use ($periodStart, $periodEnd): void {
                        $query->whereBetween('issued_on', [$periodStart->toDateString(), $periodEnd->toDateString()])
                            ->orWhere('balance', '>', 0);
                    })
                    ->distinct()
                    ->pluck('service_laborer_id'),
            );
        }
        if (Schema::hasTable('service_laborer_loan_repayments')) {
            $ids = $ids->merge(
                DB::table('service_laborer_loan_repayments')
                    ->where('organization_id', $organizationId)
                    ->whereIn('branch_id', $branchIds)
                    ->whereBetween('repaid_on', [$periodStart->toDateString(), $periodEnd->toDateString()])
                    ->distinct()
                    ->pluck('service_laborer_id'),
            );
        }

        return $ids->map(fn ($id): int => (int) $id)->unique()->values()->all();
    }

    /**
     * @param  list<int>  $branchIds
     * @return array<string, mixed>
     */
    private function periodRow(
        int $organizationId,
        array $branchIds,
        ServiceLaborer $laborer,
        Carbon $periodStart,
        Carbon $periodEnd,
    ): array {
        $laborerId = (int) $laborer->id;
        $earned = (float) $this->earningsQuery($organizationId, $branchIds)
            ->where('service_laborer_id', $laborerId)
            ->whereBetween('work_date', [$periodStart->toDateString(), $periodEnd->toDateString()])
            ->sum('amount');
        $paid = (float) DB::table('service_laborer_payouts')
            ->where('organization_id', $organizationId)
            ->whereIn('branch_id', $branchIds)
            ->where('service_laborer_id', $laborerId)
            ->where('status', 'paid')
            ->whereBetween('paid_on', [$periodStart->toDateString(), $periodEnd->toDateString()])
            ->sum('amount');
        $pending = (float) DB::table('service_laborer_payouts')
            ->where('organization_id', $organizationId)
            ->whereIn('branch_id', $branchIds)
            ->where('service_laborer_id', $laborerId)
            ->where('status', 'pending')
            ->whereBetween('paid_on', [$periodStart->toDateString(), $periodEnd->toDateString()])
            ->sum('amount');
        $loanDeductions = 0.0;
        if (Schema::hasColumn('service_laborer_payouts', 'loan_deduction')) {
            $loanDeductions = (float) DB::table('service_laborer_payouts')
                ->where('organization_id', $organizationId)
                ->whereIn('branch_id', $branchIds)
                ->where('service_laborer_id', $laborerId)
                ->where('status', 'paid')
                ->whereBetween('paid_on', [$periodStart->toDateString(), $periodEnd->toDateString()])
                ->sum('loan_deduction');
        }

        return [
            'laborer_id' => $laborerId,
            'full_name' => $laborer->full_name,
            'phone' => $laborer->phone,
            'id_number' => $laborer->id_number,
            'earned' => round($earned, 2),
            'paid' => round($paid, 2),
            'pending' => round($pending, 2),
            'loan_deductions' => round($loanDeductions, 2),
            'cash_paid' => round(max(0, $paid - $loanDeductions), 2),
            'unpaid_wages' => $this->unpaidWagesOn($organizationId, $branchIds, $laborerId, $periodEnd),
            'loans_issued' => $this->loansIssued($organizationId, $branchIds, $laborerId, $periodStart, $periodEnd),
            'loans_repaid' => $this->loansRepaid($organizationId, $branchIds, $laborerId, $periodStart, $periodEnd),
            'loan_balance' => $this->loanBalanceOn($organizationId, $branchIds, $laborerId, $periodEnd),
        ];
    }

    /**
     * @param  list<int>  $branchIds
     * @return list<array<string, mixed>>
     */
    private function lines(
        int $organizationId,
        array $branchIds,
        int $laborerId,
        Carbon $periodStart,
        Carbon $periodEnd,
    ): array {
        $lines = [];
        $earnings = $this->earningsQuery($organizationId, $branchIds)
            ->where('service_laborer_id', $laborerId)
            ->whereBetween('work_date', [$periodStart->toDateString(), $periodEnd->toDateString()])
            ->orderBy('work_date')
            ->orderBy('id')
            ->get(['id', 'work_date', 'amount', 'description', 'branch_id']);
        foreach ($earnings as $earning) {
            $lines[] = [
                'date' => Carbon::parse($earning->work_date)->toDateString(),
                'kind' => 'earning',
                'description' => trim((string) ($earning->description ?: 'Wages earned')),
                'amount' => round((float) $earning->amount, 2),
                'status' => 'earned',
                'sort' => 1,
                'id' => (int) $earning->id,
            ];
        }

        $payouts = DB::table('service_laborer_payouts')
            ->where('organization_id', $organizationId)
            ->whereIn('branch_id', $branchIds)
            ->where('service_laborer_id', $laborerId)
            ->whereBetween('paid_on', [$periodStart->toDateString(), $periodEnd->toDateString()])
            ->orderBy('paid_on')
            ->orderBy('id')
            ->get($this->payoutLineColumns());
        foreach ($payouts as $payout) {
            $method = trim((string) ($payout->payment_method_name ?: ''));
            $deduction = round((float) ($payout->loan_deduction ?? 0), 2);
            $cash = round(max(0, (float) $payout->amount - $deduction), 2);
            $description = $method !== '' ? 'Payment · '.$method : 'Payment';
            if ($deduction > 0) {
                $description .= ' · cash '.$cash.' · loan deducted '.$deduction;
            }
            $lines[] = [
                'date' => Carbon::parse($payout->paid_on)->toDateString(),
                'kind' => 'payment',
                'description' => $description,
                'amount' => round((float) $payout->amount, 2),
                'cash_amount' => $cash,
                'loan_deduction' => $deduction,
                'status' => (string) $payout->status,
                'sort' => 2,
                'id' => (int) $payout->id,
            ];
        }

        if (Schema::hasTable('service_laborer_loans')) {
            $loanColumns = ['id', 'issued_on', 'amount', 'note', 'payment_method_name'];
            if (Schema::hasColumn('service_laborer_loans', 'expected_total')) {
                $loanColumns[] = 'expected_total';
            }
            $loans = DB::table('service_laborer_loans')
                ->where('organization_id', $organizationId)
                ->whereIn('branch_id', $branchIds)
                ->where('service_laborer_id', $laborerId)
                ->whereBetween('issued_on', [$periodStart->toDateString(), $periodEnd->toDateString()])
                ->orderBy('issued_on')
                ->orderBy('id')
                ->get($loanColumns);
            foreach ($loans as $loan) {
                $note = trim((string) ($loan->note ?: ''));
                $lines[] = [
                    'date' => Carbon::parse($loan->issued_on)->toDateString(),
                    'kind' => 'loan',
                    'description' => $note !== '' ? 'Loan · '.$note : 'Loan issued',
                    'amount' => $this->loanIssuedAmount($loan),
                    'status' => 'issued',
                    'sort' => 3,
                    'id' => (int) $loan->id,
                ];
            }
        }

        if (Schema::hasTable('service_laborer_loan_repayments')) {
            $repayments = DB::table('service_laborer_loan_repayments')
                ->where('organization_id', $organizationId)
                ->whereIn('branch_id', $branchIds)
                ->where('service_laborer_id', $laborerId)
                ->whereBetween('repaid_on', [$periodStart->toDateString(), $periodEnd->toDateString()])
                ->orderBy('repaid_on')
                ->orderBy('id')
                ->get(['id', 'repaid_on', 'amount', 'note', 'payment_method_name']);
            foreach ($repayments as $repayment) {
                $note = trim((string) ($repayment->note ?: ''));
                $lines[] = [
                    'date' => Carbon::parse($repayment->repaid_on)->toDateString(),
                    'kind' => 'loan_repayment',
                    'description' => $note !== '' ? 'Loan repayment · '.$note : 'Loan repayment',
                    'amount' => round((float) $repayment->amount, 2),
                    'status' => 'repaid',
                    'sort' => 4,
                    'id' => (int) $repayment->id,
                ];
            }
        }

        usort($lines, function (array $left, array $right): int {
            return [$left['date'], $left['sort'], $left['id']] <=> [$right['date'], $right['sort'], $right['id']];
        });

        return $lines;
    }

    /**
     * @param  list<int>  $branchIds
     */
    private function unpaidWagesBefore(int $organizationId, array $branchIds, int $laborerId, Carbon $periodStart): float
    {
        return $this->unpaidWagesOn(
            $organizationId,
            $branchIds,
            $laborerId,
            $periodStart->copy()->subDay(),
        );
    }

    /**
     * @param  list<int>  $branchIds
     */
    private function unpaidWagesOn(int $organizationId, array $branchIds, int $laborerId, Carbon $onDate): float
    {
        $earned = (float) $this->earningsQuery($organizationId, $branchIds)
            ->where('service_laborer_id', $laborerId)
            ->whereDate('work_date', '<=', $onDate->toDateString())
            ->sum('amount');
        $paid = (float) DB::table('service_laborer_payouts')
            ->where('organization_id', $organizationId)
            ->whereIn('branch_id', $branchIds)
            ->where('service_laborer_id', $laborerId)
            ->where('status', 'paid')
            ->whereDate('paid_on', '<=', $onDate->toDateString())
            ->sum('amount');

        return round(max(0, $earned - $paid), 2);
    }

    /**
     * @param  list<int>  $branchIds
     */
    private function loanBalanceBefore(int $organizationId, array $branchIds, int $laborerId, Carbon $periodStart): float
    {
        return $this->loanBalanceOn($organizationId, $branchIds, $laborerId, $periodStart->copy()->subDay());
    }

    /**
     * @param  list<int>  $branchIds
     */
    private function loanBalanceOn(int $organizationId, array $branchIds, int $laborerId, Carbon $onDate): float
    {
        if (! Schema::hasTable('service_laborer_loans')) {
            return 0.0;
        }
        $issued = $this->sumLoansIssued(
            DB::table('service_laborer_loans')
                ->where('organization_id', $organizationId)
                ->whereIn('branch_id', $branchIds)
                ->where('service_laborer_id', $laborerId)
                ->whereDate('issued_on', '<=', $onDate->toDateString()),
        );
        $repaid = 0.0;
        if (Schema::hasTable('service_laborer_loan_repayments')) {
            $repaid = (float) DB::table('service_laborer_loan_repayments')
                ->where('organization_id', $organizationId)
                ->whereIn('branch_id', $branchIds)
                ->where('service_laborer_id', $laborerId)
                ->whereDate('repaid_on', '<=', $onDate->toDateString())
                ->sum('amount');
        }

        return round(max(0, $issued - $repaid), 2);
    }

    /**
     * @param  list<int>  $branchIds
     */
    private function loansIssued(
        int $organizationId,
        array $branchIds,
        int $laborerId,
        Carbon $periodStart,
        Carbon $periodEnd,
    ): float {
        if (! Schema::hasTable('service_laborer_loans')) {
            return 0.0;
        }

        return $this->sumLoansIssued(
            DB::table('service_laborer_loans')
                ->where('organization_id', $organizationId)
                ->whereIn('branch_id', $branchIds)
                ->where('service_laborer_id', $laborerId)
                ->whereBetween('issued_on', [$periodStart->toDateString(), $periodEnd->toDateString()]),
        );
    }

    /**
     * @param  list<int>  $branchIds
     */
    private function loansRepaid(
        int $organizationId,
        array $branchIds,
        int $laborerId,
        Carbon $periodStart,
        Carbon $periodEnd,
    ): float {
        if (! Schema::hasTable('service_laborer_loan_repayments')) {
            return 0.0;
        }

        return round((float) DB::table('service_laborer_loan_repayments')
            ->where('organization_id', $organizationId)
            ->whereIn('branch_id', $branchIds)
            ->where('service_laborer_id', $laborerId)
            ->whereBetween('repaid_on', [$periodStart->toDateString(), $periodEnd->toDateString()])
            ->sum('amount'), 2);
    }

    /**
     * @return list<string>
     */
    private function payoutLineColumns(): array
    {
        $columns = ['id', 'paid_on', 'amount', 'status', 'payment_method_name'];
        if (Schema::hasColumn('service_laborer_payouts', 'loan_deduction')) {
            $columns[] = 'loan_deduction';
        }

        return $columns;
    }

    private function sumLoansIssued($query): float
    {
        if (Schema::hasColumn('service_laborer_loans', 'expected_total')) {
            return round((float) $query->selectRaw('SUM(COALESCE(expected_total, amount)) as total')->value('total'), 2);
        }

        return round((float) $query->sum('amount'), 2);
    }

    private function loanIssuedAmount(object $loan): float
    {
        $expected = $loan->expected_total ?? null;

        return round((float) ($expected !== null ? $expected : $loan->amount), 2);
    }

    /**
     * @param  list<int>  $branchIds
     */
    private function earningsQuery(int $organizationId, array $branchIds)
    {
        return DB::table('service_laborer_earnings')
            ->where('organization_id', $organizationId)
            ->whereIn('branch_id', $branchIds)
            ->when(
                Schema::hasColumn('service_laborer_earnings', 'reversed_at'),
                fn ($query) => $query->whereNull('reversed_at'),
            );
    }
}
