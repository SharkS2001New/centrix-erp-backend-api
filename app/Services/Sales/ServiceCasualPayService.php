<?php

namespace App\Services\Sales;

use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\ServiceLaborer;
use App\Models\ServiceLaborerEarning;
use App\Models\ServiceLaborerLevel;
use App\Models\User;
use App\Services\Erp\CapabilityGate;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class ServiceCasualPayService
{
    public function ensureDefaultLevels(int $organizationId): void
    {
        if (! Schema::hasTable('service_laborer_levels')) {
            return;
        }

        $existing = ServiceLaborerLevel::query()
            ->where('organization_id', $organizationId)
            ->pluck('name')
            ->map(fn ($name) => mb_strtolower(trim((string) $name)))
            ->all();

        foreach ([['Pro', 1], ['Intern', 2]] as [$name, $order]) {
            if (in_array(mb_strtolower($name), $existing, true)) {
                continue;
            }
            ServiceLaborerLevel::query()->create([
                'organization_id' => $organizationId,
                'name' => $name,
                'sort_order' => $order,
                'is_active' => true,
            ]);
        }
    }

    /**
     * @return list<array{level_id: int, level_name: string, amount: float}>
     */
    public function presentRates(Product $product): array
    {
        if (! $product->is_service || ! Schema::hasTable('product_service_casual_rates')) {
            return [];
        }

        return DB::table('product_service_casual_rates as rates')
            ->join('service_laborer_levels as levels', 'levels.id', '=', 'rates.level_id')
            ->where('rates.organization_id', $product->organization_id)
            ->where('rates.product_code', $product->product_code)
            ->orderBy('levels.sort_order')
            ->orderBy('levels.id')
            ->get([
                'rates.level_id',
                'levels.name as level_name',
                'rates.amount',
            ])
            ->map(fn ($row): array => [
                'level_id' => (int) $row->level_id,
                'level_name' => (string) $row->level_name,
                'amount' => round((float) $row->amount, 2),
            ])
            ->values()
            ->all();
    }

    public function syncRates(Product $product, mixed $rates): void
    {
        if (! Schema::hasTable('product_service_casual_rates')) {
            return;
        }

        if (! $product->is_service) {
            DB::table('product_service_casual_rates')
                ->where('organization_id', $product->organization_id)
                ->where('product_code', $product->product_code)
                ->delete();

            return;
        }

        if (! is_array($rates)) {
            return;
        }

        $this->ensureDefaultLevels((int) $product->organization_id);
        $normalized = [];
        foreach ($rates as $index => $rate) {
            if (! is_array($rate)) {
                throw ValidationException::withMessages([
                    "service_casual_rates.{$index}" => ['Enter a casual pay amount for each level.'],
                ]);
            }
            $levelId = (int) ($rate['level_id'] ?? 0);
            $amount = round((float) ($rate['amount'] ?? 0), 2);
            if ($levelId <= 0 || $amount < 0) {
                throw ValidationException::withMessages([
                    "service_casual_rates.{$index}" => ['Choose a casual level and a pay amount of zero or more.'],
                ]);
            }
            $level = ServiceLaborerLevel::query()
                ->where('organization_id', $product->organization_id)
                ->whereKey($levelId)
                ->where('is_active', true)
                ->first();
            if (! $level) {
                throw ValidationException::withMessages([
                    "service_casual_rates.{$index}.level_id" => ['Choose an active casual level for this organization.'],
                ]);
            }
            $normalized[$levelId] = $amount;
        }

        DB::table('product_service_casual_rates')
            ->where('organization_id', $product->organization_id)
            ->where('product_code', $product->product_code)
            ->delete();

        $now = now();
        foreach ($normalized as $levelId => $amount) {
            DB::table('product_service_casual_rates')->insert([
                'organization_id' => $product->organization_id,
                'product_code' => $product->product_code,
                'level_id' => $levelId,
                'amount' => $amount,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    /**
     * @return list<array{service_laborer_id: int, amount: float|null}>
     */
    public function assignmentsFromInput(array $input, mixed $fallbackLaborerId = null): array
    {
        $raw = $input['service_casuals'] ?? $input['service_casual_assignments'] ?? null;
        $assignments = [];
        if (is_array($raw)) {
            foreach ($raw as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $laborerId = (int) ($row['service_laborer_id'] ?? $row['laborer_id'] ?? 0);
                if ($laborerId <= 0) {
                    continue;
                }
                $assignments[] = [
                    'service_laborer_id' => $laborerId,
                    'amount' => array_key_exists('amount', $row) && $row['amount'] !== null && $row['amount'] !== ''
                        ? round((float) $row['amount'], 2)
                        : null,
                ];
            }
        }

        if ($assignments === [] && $fallbackLaborerId !== null && (int) $fallbackLaborerId > 0) {
            $assignments[] = [
                'service_laborer_id' => (int) $fallbackLaborerId,
                'amount' => null,
            ];
        }

        $unique = [];
        foreach ($assignments as $assignment) {
            $unique[$assignment['service_laborer_id']] = $assignment;
        }

        return array_values($unique);
    }

    /**
     * @param  list<array{service_laborer_id: int, amount: float|null}>  $assignments
     * @return list<array{service_laborer_id: int, full_name: string, level_id: int|null, level_name: string|null, amount: float|null}>
     */
    public function resolveSaleAssignments(
        Product $product,
        int $organizationId,
        int $branchId,
        float $quantity,
        array $assignments,
        ?float $unitPrice = null,
    ): array {
        $this->assertSingleServiceQuantity($quantity);
        if ($assignments === []) {
            throw ValidationException::withMessages([
                'service_laborer_id' => ['Select a registered casual for each service.'],
            ]);
        }

        $salePrice = $unitPrice ?? (float) ($product->unit_price ?? 0);
        $ruleRates = app(ServicePaymentRuleService::class)->saleRates($product, $salePrice);
        $sharedAmount = null;
        if ($ruleRates !== null && ($ruleRates['mode'] ?? '') === 'shared') {
            $sharedAmount = (float) ($ruleRates['shared_amount'] ?? 0);
            $rates = collect();
        } elseif ($ruleRates !== null) {
            $rates = collect($ruleRates['rates'] ?? [])->keyBy('level_id');
        } else {
            $rates = collect($this->presentRates($product))->keyBy('level_id');
        }
        $singleCasual = count($assignments) === 1;
        $resolved = [];
        foreach ($assignments as $assignment) {
            $laborer = ServiceLaborer::query()
                ->whereKey($assignment['service_laborer_id'])
                ->where('organization_id', $organizationId)
                ->where('is_active', true)
                ->where(function ($query) use ($branchId): void {
                    $query->where('is_org_wide', true)
                        ->orWhereHas('branches', fn ($query) => $query->where('branches.id', $branchId));
                })
                ->first();
            if (! $laborer) {
                throw ValidationException::withMessages([
                    'service_laborer_id' => ['Choose an active labourer assigned to this sale branch.'],
                ]);
            }
            $level = null;
            if (Schema::hasColumn('service_laborers', 'level_id') && $laborer->level_id) {
                $level = ServiceLaborerLevel::query()
                    ->where('organization_id', $organizationId)
                    ->whereKey($laborer->level_id)
                    ->first();
            }
            if ($rates->isNotEmpty() && $level === null) {
                throw ValidationException::withMessages([
                    'service_casuals' => ['Assign a casual level before selling a service with casual pay.'],
                ]);
            }
            if ($rates->isNotEmpty() && ! $rates->has((int) $level->id) && ! $singleCasual) {
                throw ValidationException::withMessages([
                    'service_casuals' => ['Set the casual pay for '.$level->name.' on this service.'],
                ]);
            }
            $resolved[] = [
                'service_laborer_id' => (int) $laborer->id,
                'full_name' => (string) $laborer->full_name,
                'level_id' => $level?->id !== null ? (int) $level->id : null,
                'level_name' => $level?->name,
                'amount' => $assignment['amount'],
            ];
        }

        if ($sharedAmount === null && $rates->isEmpty()) {
            $custom = collect($resolved)->contains(fn (array $row): bool => $row['amount'] !== null);
            if (! $custom) {
                return $resolved;
            }
        }

        $defaults = $sharedAmount !== null
            ? $this->defaultSharedSplit($resolved, $sharedAmount)
            : $this->defaultSplit($resolved, $rates->all());
        $provided = collect($resolved)->every(fn (array $row): bool => $row['amount'] !== null);
        if ($provided) {
            $expected = round(array_sum(array_column($defaults, 'amount')), 2);
            $actual = round(array_sum(array_map(fn (array $row): float => (float) $row['amount'], $resolved)), 2);
            if (abs($expected - $actual) > 0.009) {
                throw ValidationException::withMessages([
                    'service_casuals' => ['Casual pay must add up to '.number_format($expected, 2, '.', '').'.'],
                ]);
            }
            foreach ($resolved as $row) {
                if ((float) $row['amount'] <= 0) {
                    throw ValidationException::withMessages([
                        'service_casuals' => ['Each selected casual needs a pay amount greater than zero.'],
                    ]);
                }
            }

            return $resolved;
        }

        return $defaults;
    }

    public function assertSingleServiceQuantity(float $quantity): void
    {
        if (abs($quantity - 1.0) > 0.0001) {
            throw ValidationException::withMessages([
                'quantity' => ['A service is one job. Add another service as a separate line.'],
            ]);
        }
    }

    public function recordEarningsForSale(Sale $sale, User $user, CapabilityGate $gate): void
    {
        if (! $gate->casualEarningsEnabled() || ! Schema::hasColumn('service_laborer_earnings', 'sale_id')) {
            return;
        }

        $this->reverseEarningsForSale($sale);

        $sale->loadMissing('customer');
        $customerName = $sale->customerDisplayName();
        $items = SaleItem::query()->where('sale_id', $sale->id)->orderBy('line_no')->get();
        $workDate = Carbon::parse($sale->created_at ?? now())->toDateString();
        foreach ($items as $item) {
            $assignments = $item->service_casual_assignments;
            if (is_string($assignments)) {
                $assignments = json_decode($assignments, true);
            }
            if (! is_array($assignments)) {
                continue;
            }
            foreach ($assignments as $assignment) {
                $amount = round((float) ($assignment['amount'] ?? 0), 2);
                $laborerId = (int) ($assignment['service_laborer_id'] ?? 0);
                if ($amount <= 0 || $laborerId <= 0 || $sale->branch_id === null) {
                    continue;
                }
                $earning = [
                    'organization_id' => $sale->organization_id,
                    'branch_id' => $sale->branch_id,
                    'service_laborer_id' => $laborerId,
                    'work_date' => $workDate,
                    'amount' => $amount,
                    'description' => trim((string) ($item->product_name ?: 'Service')).' for '.$customerName,
                    'recorded_by' => (int) $user->id,
                    'sale_id' => $sale->id,
                    'sale_item_id' => $item->id,
                ];
                if (Schema::hasColumn('service_laborer_earnings', 'customer_name')) {
                    $earning['customer_name'] = $customerName;
                }
                ServiceLaborerEarning::query()->create($earning);
            }
        }
    }

    public function reverseEarningsForSale(Sale $sale): void
    {
        if (! Schema::hasColumn('service_laborer_earnings', 'sale_id')) {
            return;
        }

        $earnings = ServiceLaborerEarning::query()
            ->where('organization_id', $sale->organization_id)
            ->where('sale_id', $sale->id)
            ->whereNull('reversed_at')
            ->lockForUpdate()
            ->get();
        if ($earnings->isEmpty()) {
            return;
        }

        $balances = app(CasualPayoutBalanceService::class);
        foreach ($earnings as $earning) {
            $periodStart = Carbon::parse($earning->work_date)->startOfDay();
            $available = $balances->availableForLaborer(
                (int) $sale->organization_id,
                (int) $earning->branch_id,
                (int) $earning->service_laborer_id,
                $periodStart,
                $periodStart,
            );
            // If this earning is already covered by a payout, block silent reversal.
            $paidPortion = round((float) $earning->amount - $available, 2);
            if ($paidPortion > 0.009 && $available + 0.009 < (float) $earning->amount) {
                // availableForLaborer is the unpaid remainder for that day, which can
                // include other earnings. Compare paid coverage more safely below.
            }
        }

        $blocked = $this->saleEarningsAreSettled($sale, $earnings);
        if ($blocked) {
            throw ValidationException::withMessages([
                'sale' => ['This sale already has casual pay that was paid out. Reverse the casual payout before cancelling the sale.'],
            ]);
        }

        ServiceLaborerEarning::query()
            ->whereIn('id', $earnings->pluck('id'))
            ->update(['reversed_at' => now()]);
    }

    /**
     * @param  list<array{service_laborer_id: int, full_name: string, level_id: int|null, level_name: string|null, amount: float|null}>  $casuals
     * @param  array<int, array{level_id: int, level_name: string, amount: float}>  $rates
     * @return list<array{service_laborer_id: int, full_name: string, level_id: int|null, level_name: string|null, amount: float}>
     */
    private function defaultSplit(array $casuals, array $rates): array
    {
        if (count($casuals) === 1) {
            return [[
                ...$casuals[0],
                'amount' => round(array_sum(array_map(
                    fn (array $rate): float => (float) ($rate['amount'] ?? 0),
                    $rates,
                )), 2),
            ]];
        }

        $groups = [];
        foreach ($casuals as $index => $casual) {
            $levelId = (int) ($casual['level_id'] ?? 0);
            $groups[$levelId][] = $index;
        }

        $amounts = array_fill(0, count($casuals), 0.0);
        foreach ($groups as $levelId => $indexes) {
            $pool = round((float) ($rates[$levelId]['amount'] ?? 0), 2);
            $count = count($indexes);
            if ($count === 0) {
                continue;
            }
            $share = round($pool / $count, 2);
            $allocated = 0.0;
            foreach ($indexes as $offset => $index) {
                $amount = $offset === $count - 1
                    ? round($pool - $allocated, 2)
                    : $share;
                $amounts[$index] = $amount;
                $allocated = round($allocated + $amount, 2);
            }
        }

        $split = [];
        foreach ($casuals as $index => $casual) {
            $split[] = [
                ...$casual,
                'amount' => $amounts[$index],
            ];
        }

        return $split;
    }

    /**
     * @param  list<array{service_laborer_id: int, full_name: string, level_id: int|null, level_name: string|null, amount: float|null}>  $casuals
     * @return list<array{service_laborer_id: int, full_name: string, level_id: int|null, level_name: string|null, amount: float}>
     */
    private function defaultSharedSplit(array $casuals, float $sharedAmount): array
    {
        $pool = round(max(0, $sharedAmount), 2);
        $count = count($casuals);
        if ($count === 0) {
            return [];
        }

        $share = round($pool / $count, 2);
        $allocated = 0.0;
        $split = [];
        foreach ($casuals as $offset => $casual) {
            $amount = $offset === $count - 1
                ? round($pool - $allocated, 2)
                : $share;
            $allocated = round($allocated + $amount, 2);
            $split[] = [
                ...$casual,
                'amount' => $amount,
            ];
        }

        return $split;
    }

    private function saleEarningsAreSettled(Sale $sale, $earnings): bool
    {
        $balances = app(CasualPayoutBalanceService::class);
        foreach ($earnings->groupBy(fn ($earning) => $earning->branch_id.':'.$earning->service_laborer_id) as $group) {
            $first = $group->first();
            $dates = $group->map(fn ($earning) => Carbon::parse($earning->work_date)->toDateString());
            $start = Carbon::parse($dates->min())->startOfDay();
            $end = Carbon::parse($dates->max())->startOfDay();
            $available = $balances->availableForLaborer(
                (int) $sale->organization_id,
                (int) $first->branch_id,
                (int) $first->service_laborer_id,
                $start,
                $end,
            );
            $saleAmount = round((float) $group->sum('amount'), 2);
            if ($available + 0.009 < $saleAmount) {
                return true;
            }
        }

        return false;
    }
}
