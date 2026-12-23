<?php

namespace App\Services\Sales;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CasualPayoutBalanceService
{
    public function periodFromRequest(?string $weekStart, ?string $periodStart, ?string $periodEnd): array
    {
        if ($periodStart !== null && $periodEnd !== null) {
            $start = Carbon::parse($periodStart)->startOfDay();
            $end = Carbon::parse($periodEnd)->startOfDay();

            return [$start, $end, $start->copy()->startOfWeek(Carbon::MONDAY)];
        }

        $start = Carbon::parse((string) $weekStart)->startOfDay();

        return [$start, $start->copy()->addDays(6), $start];
    }

    /**
     * @param  list<int>  $branchIds
     * @return array<int, array{earned: float, paid: float, pending: float, available: float}>
     */
    public function laborerBalances(
        int $organizationId,
        array $branchIds,
        Carbon $periodStart,
        Carbon $periodEnd,
    ): array {
        $earnings = $this->earnings($organizationId, $branchIds, null, null);
        $payouts = $this->payouts($organizationId, $branchIds, null);
        $remaining = $this->remainingByEarning($earnings, $payouts);

        $balances = [];
        foreach ($earnings as $earning) {
            $workDate = Carbon::parse($earning->work_date)->toDateString();
            if ($workDate < $periodStart->toDateString() || $workDate > $periodEnd->toDateString()) {
                continue;
            }
            $laborerId = (int) $earning->service_laborer_id;
            $balances[$laborerId] ??= ['earned' => 0.0, 'paid' => 0.0, 'pending' => 0.0, 'available' => 0.0];
            $balances[$laborerId]['earned'] += (float) $earning->amount;
            $balances[$laborerId]['available'] += (float) ($remaining[(int) $earning->id]['available'] ?? 0);
            $balances[$laborerId]['paid'] += (float) ($remaining[(int) $earning->id]['paid'] ?? 0);
            $balances[$laborerId]['pending'] += (float) ($remaining[(int) $earning->id]['pending'] ?? 0);
        }

        foreach ($balances as $laborerId => $row) {
            $balances[$laborerId] = [
                'earned' => round($row['earned'], 2),
                'paid' => round($row['paid'], 2),
                'pending' => round($row['pending'], 2),
                'available' => round(max(0, $row['available']), 2),
            ];
        }

        return $balances;
    }

    public function availableForLaborer(
        int $organizationId,
        int $branchId,
        int $laborerId,
        Carbon $periodStart,
        Carbon $periodEnd,
    ): float {
        $balances = $this->laborerBalances($organizationId, [$branchId], $periodStart, $periodEnd);

        return (float) ($balances[$laborerId]['available'] ?? 0);
    }

    /**
     * @param  list<int>  $branchIds
     */
    private function earnings(int $organizationId, array $branchIds, ?Carbon $from, ?Carbon $to): Collection
    {
        $query = DB::table('service_laborer_earnings')
            ->where('organization_id', $organizationId)
            ->whereIn('branch_id', $branchIds)
            ->orderBy('work_date')
            ->orderBy('id');
        if (Schema::hasColumn('service_laborer_earnings', 'reversed_at')) {
            $query->whereNull('reversed_at');
        }
        if ($from !== null && $to !== null) {
            $query->whereBetween('work_date', [$from->toDateString(), $to->toDateString()]);
        }

        return $query->get([
            'id',
            'branch_id',
            'service_laborer_id',
            'work_date',
            'amount',
        ]);
    }

    /**
     * @param  list<int>  $branchIds
     */
    private function payouts(int $organizationId, array $branchIds, ?int $laborerId): Collection
    {
        $columns = ['id', 'branch_id', 'service_laborer_id', 'week_start', 'amount', 'status', 'paid_on'];
        if (Schema::hasColumn('service_laborer_payouts', 'period_start')) {
            $columns[] = 'period_start';
            $columns[] = 'period_end';
        }

        $query = DB::table('service_laborer_payouts')
            ->where('organization_id', $organizationId)
            ->whereIn('branch_id', $branchIds)
            ->whereIn('status', ['pending', 'paid'])
            ->orderBy('paid_on')
            ->orderBy('id');
        if ($laborerId !== null) {
            $query->where('service_laborer_id', $laborerId);
        }

        return $query->get($columns);
    }

    /**
     * @return array<int, array{available: float, paid: float, pending: float}>
     */
    private function remainingByEarning(Collection $earnings, Collection $payouts): array
    {
        $remaining = [];
        foreach ($earnings as $earning) {
            $remaining[(int) $earning->id] = [
                'available' => (float) $earning->amount,
                'paid' => 0.0,
                'pending' => 0.0,
                'branch_id' => (int) $earning->branch_id,
                'laborer_id' => (int) $earning->service_laborer_id,
                'work_date' => Carbon::parse($earning->work_date)->toDateString(),
            ];
        }

        foreach ($payouts as $payout) {
            [$start, $end] = $this->payoutPeriod($payout);
            $left = (float) $payout->amount;
            $statusKey = $payout->status === 'pending' ? 'pending' : 'paid';
            foreach ($remaining as $earningId => $row) {
                if ($left <= 0.0001) {
                    break;
                }
                if (
                    $row['branch_id'] !== (int) $payout->branch_id
                    || $row['laborer_id'] !== (int) $payout->service_laborer_id
                    || $row['work_date'] < $start
                    || $row['work_date'] > $end
                    || $row['available'] <= 0
                ) {
                    continue;
                }
                $take = min($row['available'], $left);
                $remaining[$earningId]['available'] = round($row['available'] - $take, 2);
                $remaining[$earningId][$statusKey] = round($row[$statusKey] + $take, 2);
                $left = round($left - $take, 2);
            }
        }

        return $remaining;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function payoutPeriod(object $payout): array
    {
        $periodStart = $payout->period_start ?? null;
        $periodEnd = $payout->period_end ?? null;
        if ($periodStart && $periodEnd) {
            return [
                Carbon::parse($periodStart)->toDateString(),
                Carbon::parse($periodEnd)->toDateString(),
            ];
        }

        $weekStart = Carbon::parse($payout->week_start)->startOfDay();

        return [$weekStart->toDateString(), $weekStart->copy()->addDays(6)->toDateString()];
    }
}
