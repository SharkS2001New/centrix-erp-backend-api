<?php

namespace App\Services\Sales;

use App\Models\Product;
use App\Models\ServiceLaborerLevel;
use App\Models\SubCategory;
use App\Models\Uom;
use App\Models\User;
use App\Models\Vat;
use App\Services\Catalog\ProductCatalogScopeService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class ServicePaymentRuleService
{
    public const CALC_FLAT = 'flat';

    public const CALC_PRICE_BAND = 'price_band';

    public const CALC_PER_UNIT = 'per_unit';

    public function tablesReady(): bool
    {
        return Schema::hasTable('service_payment_rules')
            && Schema::hasTable('service_payment_rule_lines');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listForOrganization(int $organizationId, ?User $user = null, ?Request $request = null): array
    {
        $query = Product::query()
            ->where('organization_id', $organizationId)
            ->where('is_service', true)
            ->orderBy('product_name');
        if ($user) {
            app(ProductCatalogScopeService::class)->scopeForUser($query, $user, $request);
        }
        $services = $query->get(['product_code', 'product_name', 'unit_price', 'branch_id', 'is_service']);

        $rules = [];
        if ($this->tablesReady()) {
            foreach ($this->rulesQuery($organizationId)->get() as $rule) {
                $rules[(string) $rule->product_code] = $this->presentRule($rule);
            }
        }

        return $services->map(function (Product $product) use ($rules): array {
            $code = (string) $product->product_code;

            return [
                'product_code' => $code,
                'product_name' => (string) $product->product_name,
                'unit_price' => round((float) $product->unit_price, 2),
                'branch_id' => $product->branch_id !== null ? (int) $product->branch_id : null,
                'payment_rule' => $rules[$code] ?? null,
            ];
        })->values()->all();
    }

    public function presentForProduct(Product $product): ?array
    {
        if (! $product->is_service || ! $this->tablesReady()) {
            return null;
        }

        $rule = $this->rulesQuery((int) $product->organization_id)
            ->where('product_code', $product->product_code)
            ->first();

        return $rule ? $this->presentRule($rule) : null;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function upsert(int $organizationId, array $input, ?User $user = null, ?Request $request = null): array
    {
        $this->assertTables();
        app(ServiceCasualPayService::class)->ensureDefaultLevels($organizationId);

        $productCode = trim((string) ($input['product_code'] ?? ''));
        $product = $this->findService($organizationId, $productCode, $user, $request);

        $calcType = strtolower(trim((string) ($input['calc_type'] ?? '')));
        if (! in_array($calcType, [self::CALC_FLAT, self::CALC_PRICE_BAND, self::CALC_PER_UNIT], true)) {
            throw ValidationException::withMessages([
                'calc_type' => ['Choose flat pay, sale-price bands, or pay per unit.'],
            ]);
        }

        $lines = $this->normalizeLines($organizationId, $calcType, $input['lines'] ?? null);
        $unitLabel = trim((string) ($input['unit_label'] ?? ''));
        if ($calcType === self::CALC_PER_UNIT && $unitLabel === '') {
            $unitLabel = 'unit';
        }
        if ($calcType !== self::CALC_PER_UNIT) {
            $unitLabel = $unitLabel !== '' ? $unitLabel : null;
        }

        $now = now();
        $existing = DB::table('service_payment_rules')
            ->where('organization_id', $organizationId)
            ->where('product_code', $product->product_code)
            ->first();

        $payload = [
            'calc_type' => $calcType,
            'unit_label' => $unitLabel,
            'pay_now' => (bool) ($input['pay_now'] ?? false),
            'is_active' => array_key_exists('is_active', $input) ? (bool) $input['is_active'] : true,
            'updated_at' => $now,
        ];

        if ($existing) {
            DB::table('service_payment_rules')->where('id', $existing->id)->update($payload);
            $ruleId = (int) $existing->id;
            DB::table('service_payment_rule_lines')->where('rule_id', $ruleId)->delete();
        } else {
            $ruleId = (int) DB::table('service_payment_rules')->insertGetId([
                'organization_id' => $organizationId,
                'product_code' => $product->product_code,
                ...$payload,
                'created_at' => $now,
            ]);
        }

        foreach ($lines as $index => $line) {
            DB::table('service_payment_rule_lines')->insert([
                'rule_id' => $ruleId,
                'level_id' => $line['level_id'],
                'min_price' => $line['min_price'],
                'max_price' => $line['max_price'],
                'amount' => $line['amount'],
                'sort_order' => $index,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        if (in_array($calcType, [self::CALC_FLAT, self::CALC_PER_UNIT], true)) {
            $levelRates = [];
            foreach ($lines as $line) {
                if ($line['level_id'] !== null) {
                    $levelRates[] = [
                        'level_id' => $line['level_id'],
                        'amount' => $line['amount'],
                    ];
                }
            }
            if ($levelRates !== []) {
                app(ServiceCasualPayService::class)->syncRates($product, $levelRates);
            }
        }

        $rule = $this->rulesQuery($organizationId)->where('id', $ruleId)->first();

        return $this->presentRule($rule);
    }

    public function delete(int $organizationId, int $ruleId): void
    {
        $this->assertTables();
        $rule = DB::table('service_payment_rules')
            ->where('organization_id', $organizationId)
            ->where('id', $ruleId)
            ->first();
        if (! $rule) {
            throw ValidationException::withMessages([
                'rule' => ['That service payment rule was not found.'],
            ]);
        }

        DB::table('service_payment_rule_lines')->where('rule_id', $ruleId)->delete();
        DB::table('service_payment_rules')->where('id', $ruleId)->delete();
    }

    /**
     * @return array{mode: string, pay_now: bool, unit_label: string|null, shared_amount: float|null, rates: array<int, array{level_id: int, level_name: string, amount: float}>}|null
     */
    public function saleRates(Product $product, float $unitPrice): ?array
    {
        if (! $product->is_service || ! $this->tablesReady()) {
            return null;
        }

        $rule = $this->rulesQuery((int) $product->organization_id)
            ->where('product_code', $product->product_code)
            ->where('is_active', true)
            ->first();
        if (! $rule) {
            return null;
        }

        $lines = DB::table('service_payment_rule_lines')
            ->where('rule_id', $rule->id)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $matched = $lines;
        if ((string) $rule->calc_type === self::CALC_PRICE_BAND) {
            $matched = $lines->filter(function ($line) use ($unitPrice): bool {
                $min = $line->min_price !== null ? (float) $line->min_price : 0.0;
                $max = $line->max_price !== null ? (float) $line->max_price : null;

                return $unitPrice + 0.00001 >= $min && ($max === null || $unitPrice - 0.00001 <= $max);
            })->values();
            if ($matched->isEmpty()) {
                throw ValidationException::withMessages([
                    'service_casuals' => ['No casual pay band matches the selling price '.number_format($unitPrice, 2, '.', '').'.'],
                ]);
            }
        }

        $levelNames = ServiceLaborerLevel::query()
            ->where('organization_id', $product->organization_id)
            ->pluck('name', 'id');

        $rates = [];
        $shared = null;
        foreach ($matched as $line) {
            $amount = round((float) $line->amount, 2);
            if ($line->level_id === null) {
                $shared = $amount;
                continue;
            }
            $levelId = (int) $line->level_id;
            $rates[$levelId] = [
                'level_id' => $levelId,
                'level_name' => (string) ($levelNames[$levelId] ?? 'Level'),
                'amount' => $amount,
            ];
        }

        if ($rates === [] && $shared === null) {
            throw ValidationException::withMessages([
                'service_casuals' => ['Set the casual pay for this service before selling it.'],
            ]);
        }

        return [
            'mode' => $rates === [] ? 'shared' : 'levels',
            'pay_now' => (bool) $rule->pay_now,
            'unit_label' => $rule->unit_label !== null ? (string) $rule->unit_label : null,
            'shared_amount' => $shared,
            'rates' => $rates,
        ];
    }

    /**
     * @param  list<array{service_laborer_id: int, amount: float|null}>  $assignments
     * @return array<string, mixed>
     */
    public function quote(
        Product $product,
        int $organizationId,
        int $branchId,
        float $quantity,
        float $unitPrice,
        array $assignments,
    ): array {
        $resolved = app(ServiceCasualPayService::class)->resolveSaleAssignments(
            $product,
            $organizationId,
            $branchId,
            $quantity,
            $assignments,
            $unitPrice,
        );
        $saleRates = $this->saleRates($product, $unitPrice);

        return [
            'product_code' => (string) $product->product_code,
            'unit_price' => round($unitPrice, 2),
            'quantity' => $quantity,
            'pay_now' => (bool) ($saleRates['pay_now'] ?? false),
            'total' => round(array_sum(array_map(fn (array $row): float => (float) ($row['amount'] ?? 0), $resolved)), 2),
            'casuals' => $resolved,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function registerService(User $user, int $organizationId, array $input): Product
    {
        $name = trim((string) ($input['product_name'] ?? ''));
        $price = round((float) ($input['unit_price'] ?? 0), 2);
        if ($name === '') {
            throw ValidationException::withMessages([
                'product_name' => ['Enter the service name.'],
            ]);
        }
        if ($price <= 0) {
            throw ValidationException::withMessages([
                'unit_price' => ['Enter a minimum service price greater than zero.'],
            ]);
        }

        $subcategoryId = (int) ($input['subcategory_id'] ?? 0);
        if ($subcategoryId <= 0) {
            $subcategoryId = (int) SubCategory::query()
                ->where('organization_id', $organizationId)
                ->orderBy('id')
                ->value('id');
        }
        $unitId = (int) ($input['unit_id'] ?? 0);
        if ($unitId <= 0) {
            $unitId = (int) Uom::query()
                ->where('organization_id', $organizationId)
                ->orderBy('id')
                ->value('id');
        }
        $vatId = (int) ($input['vat_id'] ?? 0);
        if ($vatId <= 0) {
            $vatId = (int) Vat::query()
                ->where('organization_id', $organizationId)
                ->orderBy('id')
                ->value('id');
        }
        if ($vatId <= 0) {
            $vatId = (int) Vat::query()->orderBy('id')->value('id');
        }
        if ($subcategoryId <= 0 || $unitId <= 0 || $vatId <= 0) {
            throw ValidationException::withMessages([
                'product_name' => ['Add a category, unit, and VAT rate before registering a service here.'],
            ]);
        }

        $write = app(ProductCatalogScopeService::class)->normalizeWriteData($user, [
            'organization_id' => $organizationId,
            'branch_id' => $input['branch_id'] ?? $user->branch_id,
        ], request: request());

        $product = Product::query()->create([
            'product_code' => Product::generateNextProductCode($organizationId),
            'product_name' => $name,
            'subcategory_id' => $subcategoryId,
            'unit_id' => $unitId,
            'unit_price' => $price,
            'last_selling_price' => $price,
            'vat_id' => $vatId,
            'organization_id' => $organizationId,
            'branch_id' => (int) $write['branch_id'],
            'is_service' => true,
            'uses_expenses' => false,
            'manage_stock' => false,
            'sell_on_retail' => false,
            'sell_by_amount' => false,
            'track_imei' => false,
            'track_batch_expiry' => false,
            'discount_type' => 'percentage',
            'discount_percentage' => 0,
            'discount_value' => 0,
            'created_by' => $user->id,
            'updated_by' => $user->id,
        ]);

        return $product;
    }

    public function findService(int $organizationId, string $productCode, ?User $user = null, ?Request $request = null): Product
    {
        $query = Product::query()
            ->where('organization_id', $organizationId)
            ->where('product_code', trim($productCode))
            ->where('is_service', true);
        if ($user) {
            app(ProductCatalogScopeService::class)->scopeForUser($query, $user, $request);
        }
        $product = $query->first();
        if (! $product) {
            throw ValidationException::withMessages([
                'product_code' => ['Choose a registered service.'],
            ]);
        }

        return $product;
    }

    private function rulesQuery(int $organizationId)
    {
        return DB::table('service_payment_rules')->where('organization_id', $organizationId);
    }

    private function assertTables(): void
    {
        if (! $this->tablesReady()) {
            throw ValidationException::withMessages([
                'rule' => ['Service payments are not available until the latest migration is applied.'],
            ]);
        }
    }

    /**
     * @return list<array{level_id: int|null, min_price: float|null, max_price: float|null, amount: float}>
     */
    private function normalizeLines(int $organizationId, string $calcType, mixed $lines): array
    {
        if (! is_array($lines) || $lines === []) {
            throw ValidationException::withMessages([
                'lines' => ['Enter at least one casual pay amount.'],
            ]);
        }

        $normalized = [];
        foreach ($lines as $index => $line) {
            if (! is_array($line)) {
                throw ValidationException::withMessages([
                    "lines.{$index}" => ['Enter a valid casual pay row.'],
                ]);
            }
            $amount = round((float) ($line['amount'] ?? -1), 2);
            if ($amount < 0) {
                throw ValidationException::withMessages([
                    "lines.{$index}.amount" => ['Enter a pay amount of zero or more.'],
                ]);
            }
            $levelId = isset($line['level_id']) && $line['level_id'] !== '' && $line['level_id'] !== null
                ? (int) $line['level_id']
                : null;
            if ($levelId !== null) {
                $level = ServiceLaborerLevel::query()
                    ->where('organization_id', $organizationId)
                    ->whereKey($levelId)
                    ->where('is_active', true)
                    ->first();
                if (! $level) {
                    throw ValidationException::withMessages([
                        "lines.{$index}.level_id" => ['Choose an active casual level.'],
                    ]);
                }
            }

            $minPrice = null;
            $maxPrice = null;
            if ($calcType === self::CALC_PRICE_BAND) {
                if (! array_key_exists('min_price', $line) || $line['min_price'] === '' || $line['min_price'] === null) {
                    throw ValidationException::withMessages([
                        "lines.{$index}.min_price" => ['Enter the lowest selling price for this band.'],
                    ]);
                }
                $minPrice = round((float) $line['min_price'], 2);
                $maxPrice = array_key_exists('max_price', $line) && $line['max_price'] !== '' && $line['max_price'] !== null
                    ? round((float) $line['max_price'], 2)
                    : null;
                if ($minPrice < 0 || ($maxPrice !== null && $maxPrice < $minPrice)) {
                    throw ValidationException::withMessages([
                        "lines.{$index}.max_price" => ['Enter a selling-price band whose highest price is not below the lowest price.'],
                    ]);
                }
            }

            $normalized[] = [
                'level_id' => $levelId,
                'min_price' => $minPrice,
                'max_price' => $maxPrice,
                'amount' => $amount,
            ];
        }

        if ($calcType === self::CALC_PRICE_BAND) {
            $this->assertBandsDoNotOverlap($normalized);
        }

        return $normalized;
    }

    /**
     * @param  list<array{level_id: int|null, min_price: float|null, max_price: float|null, amount: float}>  $lines
     */
    private function assertBandsDoNotOverlap(array $lines): void
    {
        $bands = [];
        foreach ($lines as $line) {
            $key = number_format((float) $line['min_price'], 2, '.', '').':'.($line['max_price'] === null ? '' : number_format((float) $line['max_price'], 2, '.', ''));
            $bands[$key] = [
                'min' => (float) $line['min_price'],
                'max' => $line['max_price'],
            ];
        }
        $ordered = array_values($bands);
        usort($ordered, fn (array $left, array $right): int => $left['min'] <=> $right['min']);
        for ($i = 1; $i < count($ordered); $i++) {
            $previous = $ordered[$i - 1];
            $current = $ordered[$i];
            $previousMax = $previous['max'] ?? INF;
            if ($current['min'] <= $previousMax + 0.00001) {
                throw ValidationException::withMessages([
                    'lines' => ['Sale-price bands cannot overlap.'],
                ]);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function presentRule(object $rule): array
    {
        $levelNames = ServiceLaborerLevel::query()
            ->where('organization_id', $rule->organization_id)
            ->pluck('name', 'id');
        $lines = DB::table('service_payment_rule_lines')
            ->where('rule_id', $rule->id)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(fn ($line): array => [
                'id' => (int) $line->id,
                'level_id' => $line->level_id !== null ? (int) $line->level_id : null,
                'level_name' => $line->level_id !== null ? (string) ($levelNames[$line->level_id] ?? '') : null,
                'min_price' => $line->min_price !== null ? round((float) $line->min_price, 2) : null,
                'max_price' => $line->max_price !== null ? round((float) $line->max_price, 2) : null,
                'amount' => round((float) $line->amount, 2),
            ])
            ->values()
            ->all();

        return [
            'id' => (int) $rule->id,
            'product_code' => (string) $rule->product_code,
            'calc_type' => (string) $rule->calc_type,
            'unit_label' => $rule->unit_label !== null ? (string) $rule->unit_label : null,
            'pay_now' => (bool) $rule->pay_now,
            'is_active' => (bool) $rule->is_active,
            'lines' => $lines,
        ];
    }
}
