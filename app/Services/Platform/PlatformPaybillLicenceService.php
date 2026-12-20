<?php

namespace App\Services\Platform;

use App\Models\Organization;
use App\Models\PlatformOneTimeQuote;
use App\Models\User;
use App\Services\Erp\IndustryRegistry;
use App\Services\Notifications\AdminNotificationService;
use App\Services\Mpesa\MpesaSettingsResolver;
use App\Services\Mpesa\MpesaStkQueryService;
use Illuminate\Validation\ValidationException;
use App\Models\PlatformBillingSetting;
use App\Models\PlatformLicenceBalance;
use App\Models\PlatformLicenceCheckout;
use App\Models\PlatformLicencePayment;
use App\Models\PlatformPlan;
use App\Models\PlatformSubscription;
use App\Models\EquityBankAccount;
use App\Models\EquityIncomingPayment;
use App\Support\PhoneNumber;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Centrix SaaS Paybill. Shop paybills stay on sale matching.
 * The account number is the organisation code or the admin phone.
 * The amount picks monthly, yearly, or a prepaid day pack.
 */
class PlatformPaybillLicenceService
{
    public function settings(): ?PlatformBillingSetting
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('platform_billing_settings')) {
            return null;
        }

        return PlatformBillingSetting::current();
    }

    /** @param  array<string, mixed>  $data */
    public function saveSettings(array $data): PlatformBillingSetting
    {
        $platformCode = (string) config('erp.platform_company_code', 'PLATFORM');
        $platform = Organization::query()
            ->whereRaw('UPPER(company_code) = ?', [strtoupper($platformCode)])
            ->first();

        $row = $this->settings() ?? new PlatformBillingSetting();
        $fill = [
            'organization_id' => $platform?->id,
        ];
        if (array_key_exists('short_code', $data)) {
            $fill['short_code'] = $this->blankToNull($data['short_code'] ?? null);
        }
        if (array_key_exists('account_name_prefix', $data)) {
            $fill['account_name_prefix'] = $this->blankToNull($data['account_name_prefix'] ?? null);
        }
        if (array_key_exists('duration_discount_percent', $data)) {
            $fill['duration_discount_percent'] = min(100, max(0, round((float) $data['duration_discount_percent'], 2)));
        }
        if (array_key_exists('duration_discount_min_months', $data)) {
            $fill['duration_discount_min_months'] = min(36, max(0, (int) $data['duration_discount_min_months']));
        }
        foreach ([
            'manual_mpesa_account_name',
            'manual_mpesa_instructions',
            'equity_manual_paybill',
            'equity_manual_account_name',
            'equity_manual_account_number',
            'equity_manual_instructions',
            'stk_env',
            'stk_shortcode',
            'stk_callback_url',
            'c2b_confirmation_url',
            'c2b_validation_url',
        ] as $key) {
            if (array_key_exists($key, $data)) {
                $fill[$key] = $this->blankToNull($data[$key] ?? null);
            }
        }
        foreach (['stk_consumer_key', 'stk_consumer_secret', 'stk_passkey'] as $key) {
            if (array_key_exists($key, $data) && trim((string) $data[$key]) !== '') {
                $fill[$key] = trim((string) $data[$key]);
            }
        }
        if (($data['clear_stk_credentials'] ?? false) === true) {
            $fill['stk_consumer_key'] = null;
            $fill['stk_consumer_secret'] = null;
            $fill['stk_shortcode'] = null;
            $fill['stk_passkey'] = null;
            $fill['stk_callback_url'] = null;
        }
        $row->fill($fill);
        $row->save();

        return $row->fresh();
    }

    /** @return array<string, mixed> */
    public function stkConfig(): array
    {
        $settings = $this->settings();

        return MpesaSettingsResolver::normalize([
            'env' => $settings?->stk_env ?: 'sandbox',
            'consumer_key' => $settings?->stk_consumer_key,
            'consumer_secret' => $settings?->stk_consumer_secret,
            'shortcode' => $settings?->stk_shortcode,
            'till_number' => $settings?->stk_shortcode,
            'passkey' => $settings?->stk_passkey,
            'stk_callback_url' => $settings?->stk_callback_url,
            'enable_stk_push' => true,
        ]);
    }

    public function stkConfigured(): bool
    {
        $config = $this->stkConfig();
        try {
            MpesaSettingsResolver::assertReadyForStkPaybill($config);

            return true;
        } catch (\RuntimeException) {
            return false;
        }
    }

    /** @return array{mpesa_stk: bool, mpesa_manual: bool, equity: bool} */
    public function paymentMethodsFor(Organization $org): array
    {
        return [
            'mpesa_stk' => $this->stkConfigured(),
            'mpesa_manual' => trim((string) ($this->settings()?->short_code ?? '')) !== '',
            'equity' => $this->equityInstructionsFor($org) !== null,
        ];
    }

    public function handlesPayload(array $payload): bool
    {
        $configured = trim((string) ($this->settings()?->short_code ?? ''));
        if ($configured === '') {
            return false;
        }

        $shortCode = trim((string) (
            $payload['BusinessShortCode']
            ?? $payload['business_short_code']
            ?? ''
        ));

        return $shortCode !== '' && $shortCode === $configured;
    }

    public function acceptC2b(array $payload): ?PlatformLicencePayment
    {
        $transactionId = trim((string) ($payload['TransID'] ?? $payload['trans_id'] ?? ''));
        $amount = round((float) ($payload['TransAmount'] ?? $payload['trans_amount'] ?? 0), 2);
        $phone = trim((string) ($payload['MSISDN'] ?? $payload['msisdn'] ?? $payload['PhoneNumber'] ?? ''));
        $billRef = trim((string) ($payload['BillRefNumber'] ?? $payload['bill_ref_number'] ?? ''));
        $shortCode = trim((string) ($payload['BusinessShortCode'] ?? $payload['business_short_code'] ?? ''));

        if ($transactionId === '' || $amount < 1) {
            return null;
        }

        return DB::transaction(function () use ($transactionId, $amount, $phone, $billRef, $shortCode) {
            $existing = PlatformLicencePayment::query()
                ->where('mpesa_transaction_id', $transactionId)
                ->lockForUpdate()
                ->first();
            if ($existing) {
                return $existing;
            }

            $reference = $this->accountReference($billRef);
            $resolved = $this->resolveOrganization($reference);

            $payment = PlatformLicencePayment::query()->create([
                'organization_id' => $resolved['organization']?->id,
                'mpesa_transaction_id' => $transactionId,
                'phone_number' => $phone !== '' ? $phone : null,
                'amount' => $amount,
                'bill_ref_number' => $billRef !== '' ? $billRef : null,
                'business_short_code' => $shortCode !== '' ? $shortCode : null,
                'account_reference' => $reference !== '' ? $reference : null,
                'status' => 'unmatched',
                'match_method' => $resolved['method'],
                'note' => $resolved['note'],
            ]);

            if (! $resolved['organization']) {
                return $payment;
            }

            return $this->applyCredit($payment, $resolved['organization'], $amount);
        });
    }

    /**
     * Paybill instructions shown on the licence warning and expired screens.
     *
     * @return array<string, mixed>|null
     */
    public function instructionsFor(Organization $org, ?PlatformSubscription $subscription): ?array
    {
        $shortCode = trim((string) ($this->settings()?->short_code ?? ''));
        if ($shortCode === '') {
            return null;
        }

        $plan = $subscription?->plan;
        $catalogue = $plan ? $this->priceCatalogue($plan) : [];
        $byProduct = [];
        foreach ($catalogue as $row) {
            $byProduct[$row['product']] = $row;
        }

        return [
            'short_code' => $shortCode,
            'account_number' => $org->company_code,
            'account_phone' => $org->primary_tel,
            'account_name' => (string) ($this->settings()?->manual_mpesa_account_name ?? ''),
            'instructions' => (string) ($this->settings()?->manual_mpesa_instructions ?? ''),
            'currency' => $plan?->currency ?? $subscription?->currency ?? 'KES',
            'monthly_price' => isset($byProduct['monthly']) ? $byProduct['monthly']['price'] : null,
            'yearly_price' => isset($byProduct['yearly']) ? $byProduct['yearly']['price'] : null,
            'token_pack_price' => isset($byProduct['token']) ? $byProduct['token']['price'] : null,
            'token_pack_days' => isset($byProduct['token']) ? $byProduct['token']['days'] : null,
        ];
    }

    /** @return array<string, string>|null */
    public function equityInstructionsFor(Organization $customer): ?array
    {
        $account = $this->platformEquityAccount();
        $settings = $this->settings();
        $manualPaybill = trim((string) ($settings?->equity_manual_paybill ?? ''));
        if (! $account && $manualPaybill === '') {
            return null;
        }

        $accountName = $settings?->equity_manual_account_name ?: ($account?->name ?? '');

        return [
            'account_name' => (string) $accountName,
            'paybill_number' => (string) ($manualPaybill ?: ($account?->paybill_number ?: $account?->primary_account_number)),
            'account_number' => (string) ($settings?->equity_manual_account_number ?: ($account?->account_number ?: $customer->company_code)),
            'reference' => (string) $customer->company_code,
            'instructions' => (string) ($settings?->equity_manual_instructions ?? ''),
        ];
    }

    /**
     * Monthly, yearly, and token choices shown on the self-pay screen.
     *
     * @return list<array<string, mixed>>
     */
    public function paymentOffers(Organization $org, ?PlatformSubscription $subscription): array
    {
        $plan = $subscription?->plan;
        $catalogue = $plan ? $this->priceCatalogue($plan) : [];
        $byProduct = [];
        foreach ($catalogue as $row) {
            $byProduct[$row['product']] = $row;
        }
        $paybill = $this->instructionsFor($org, $subscription) ?? [];
        $currency = $paybill['currency'] ?? $plan?->currency ?? $subscription?->currency ?? 'KES';
        $paybill += [
            'monthly_price' => $byProduct['monthly']['price'] ?? null,
            'yearly_price' => $byProduct['yearly']['price'] ?? null,
            'token_pack_price' => $byProduct['token']['price'] ?? null,
            'token_pack_days' => $byProduct['token']['days'] ?? null,
            'currency' => $currency,
        ];
        $unlocked = [
            'Sales, tills, and invoices',
            'Stock, purchases, and supplier bills',
            'Customers, routes, and statements',
            'Payroll, attendance, and accounting',
            'Every module already included on your Centrix plan',
        ];

        $offers = [[
            'id' => 'monthly',
            'title' => 'Monthly subscription',
            'price' => $paybill['monthly_price'] ?? null,
            'currency' => $currency,
            'period' => '30 days',
            'summary' => 'Pay once and use the whole of Centrix for 30 days. Pay the same amount again to renew.',
            'features' => array_merge(['30 days of full Centrix from the day the payment is confirmed'], $unlocked),
        ], [
            'id' => 'yearly',
            'title' => 'Yearly subscription',
            'price' => $paybill['yearly_price'] ?? null,
            'currency' => $currency,
            'period' => '1 year',
            'summary' => 'One M-Pesa payment keeps Centrix open for a calendar year.',
            'features' => array_merge(['1 year of full Centrix from the day the payment is confirmed'], $unlocked),
        ]];

        $example = $paybill['token_pack_price'] ?? null;
        if (app(BillingPolicy::class)->tokensEnabled()) {
        $offers[] = [
            'id' => 'token',
            'title' => 'Token subscription',
            'price' => $example,
            'currency' => $currency,
            'period' => '1 KES = 1 token',
            'summary' => 'The shillings you pay become tokens. Paying 500 KES gives the organisation 500 tokens. Any other amount works the same way.',
            'features' => array_merge(
                [
                    'Each completed sale uses the published token cost when that order is saved online',
                    'An offline sale waits until sync uploads it, and a repeat upload of the same order is not charged again',
                    'Reading pages and reports uses 0 tokens',
                    'When the balance reaches 0, only products, customers, suppliers, and sales reports stay open',
                ],
                $unlocked,
            ),
        ];
        }

        return $offers;
    }

    /**
     * @return list<array{product: string, price: float, days: int}>
     */
    public function priceCatalogue(PlatformPlan $plan): array
    {
        $interval = strtolower(trim((string) $plan->interval));
        $legacy = $plan->renewal_price ?? $plan->price;
        $yearlyInterval = in_array($interval, ['annual', 'yearly', 'year'], true);

        $monthly = $plan->monthly_price;
        if (($monthly === null || (float) $monthly <= 0) && ! $yearlyInterval && $legacy !== null) {
            $monthly = $legacy;
        }

        $yearly = $plan->yearly_price;
        if (($yearly === null || (float) $yearly <= 0) && $yearlyInterval && $legacy !== null) {
            $yearly = $legacy;
        }

        $rows = [];
        if ($monthly !== null && (float) $monthly > 0) {
            $rows[] = ['product' => 'monthly', 'price' => round((float) $monthly, 2), 'days' => 30];
        }
        if ($yearly !== null && (float) $yearly > 0) {
            $rows[] = ['product' => 'yearly', 'price' => round((float) $yearly, 2), 'days' => 365];
        }
        $tokenPrice = $plan->token_pack_price;
        $tokenDays = (int) ($plan->token_pack_days ?? 0);
        if (app(BillingPolicy::class)->tokensEnabled() && $tokenPrice !== null && (float) $tokenPrice > 0 && $tokenDays > 0) {
            $rows[] = ['product' => 'token', 'price' => round((float) $tokenPrice, 2), 'days' => $tokenDays];
        }

        usort($rows, function (array $a, array $b): int {
            $price = $b['price'] <=> $a['price'];
            if ($price !== 0) {
                return $price;
            }
            $rank = ['yearly' => 3, 'monthly' => 2, 'token' => 1];

            return ($rank[$b['product']] ?? 0) <=> ($rank[$a['product']] ?? 0);
        });

        return $rows;
    }

    public function accountReference(string $billRef): string
    {
        $clean = strtoupper(preg_replace('/\s+/', '', trim($billRef)) ?? '');
        if ($clean === '') {
            return '';
        }

        $prefix = strtoupper(preg_replace('/\s+/', '', trim((string) ($this->settings()?->account_name_prefix ?? ''))) ?? '');
        if ($prefix === '' || strlen($prefix) < 2 || ! str_starts_with($clean, $prefix) || $clean === $prefix) {
            return $clean;
        }

        return ltrim(substr($clean, strlen($prefix)), "-_./");
    }

    /**
     * @return array{organization: ?Organization, method: ?string, note: ?string}
     */
    public function resolveOrganization(string $reference): array
    {
        if ($reference === '') {
            return ['organization' => null, 'method' => null, 'note' => 'missing_account'];
        }

        $byCode = Organization::findByCompanyCodeIdentifier($reference);
        if ($byCode && ! $this->isPlatform($byCode)) {
            return ['organization' => $byCode, 'method' => 'org_code', 'note' => null];
        }

        $normalized = PhoneNumber::normalize($reference);
        if ($normalized === null || strlen($normalized) < 9) {
            return ['organization' => null, 'method' => null, 'note' => 'unknown_account'];
        }

        $tail = ltrim($normalized, '0');
        $variants = array_values(array_unique(array_filter([
            $normalized,
            $tail,
            '254'.$tail,
            '+254'.$tail,
        ])));
        $candidates = Organization::query()
            ->whereNotNull('primary_tel')
            ->where('primary_tel', '!=', '')
            ->where(function ($query) use ($variants, $tail) {
                foreach ($variants as $variant) {
                    $query->orWhere('primary_tel', $variant);
                }
                $query->orWhere('primary_tel', 'like', '%'.$tail);
            })
            ->limit(30)
            ->get()
            ->filter(function (Organization $org) use ($normalized) {
                return ! $this->isPlatform($org)
                    && PhoneNumber::normalize($org->primary_tel) === $normalized;
            })
            ->values();

        if ($candidates->count() === 1) {
            return ['organization' => $candidates->first(), 'method' => 'admin_phone', 'note' => null];
        }

        if ($candidates->count() > 1) {
            return ['organization' => null, 'method' => null, 'note' => 'ambiguous_phone'];
        }

        return ['organization' => null, 'method' => null, 'note' => 'unknown_account'];
    }

    protected function applyCredit(PlatformLicencePayment $payment, Organization $org, float $amount, ?int $checkoutId = null): PlatformLicencePayment
    {
        $balanceRow = PlatformLicenceBalance::query()->firstOrCreate(
            ['organization_id' => $org->id],
            ['balance' => 0],
        );
        $balanceRow = PlatformLicenceBalance::query()
            ->whereKey($balanceRow->id)
            ->lockForUpdate()
            ->first();

        $quoted = $this->applyPendingCheckout($payment, $org, $amount, $checkoutId);
        if ($quoted) {
            return $quoted;
        }

        if ($checkoutId !== null) {
            throw ValidationException::withMessages([
                'checkout_id' => ['This Equity payment could not be matched to the selected plan checkout.'],
            ]);
        }

        $balance = round((float) $balanceRow->balance + $amount, 2);
        $subscription = PlatformSubscription::query()
            ->with('plan')
            ->where('organization_id', $org->id)
            ->lockForUpdate()
            ->first();

        $catalogue = array_values(array_filter(
            $subscription?->plan ? $this->priceCatalogue($subscription->plan) : [],
            fn (array $row) => in_array($row['product'], ['monthly', 'yearly'], true),
        ));

        $periodBefore = ($subscription?->current_period_end ?? $subscription?->trial_ends_at)?->toDateString();
        $coverageStart = $subscription ? $this->coverageStartFor($subscription) : now()->toDateString();
        $appliedAmount = 0.0;
        $daysAdded = 0;
        $products = [];
        $guard = 0;

        while ($guard < 36) {
            $guard++;
            $product = null;
            foreach ($catalogue as $row) {
                if ($balance + 0.001 >= $row['price']) {
                    $product = $row;
                    break;
                }
            }
            if (! $product) {
                break;
            }

            $balance = round($balance - $product['price'], 2);
            $appliedAmount = round($appliedAmount + $product['price'], 2);
            $daysAdded += $product['product'] === 'yearly' ? 365 : (int) $product['days'];
            $products[] = $product['product'];
            $this->extendSubscription($subscription, $product);
        }

        $balanceRow->balance = $balance;
        $balanceRow->save();

        $payment->fill([
            'status' => $products !== [] ? 'applied' : 'unmatched',
            'product' => $products[0] ?? null,
            'days_added' => $products !== [] ? $daysAdded : null,
            'amount_applied' => $products !== [] ? $appliedAmount : null,
            'balance_after' => $balance,
            'period_end_before' => $periodBefore,
            'period_end_after' => $products !== []
                ? $subscription->current_period_end?->toDateString()
                : null,
            'coverage_period_start' => $products !== [] ? $coverageStart : null,
            'coverage_period_end' => $products !== []
                ? $subscription->current_period_end?->toDateString()
                : null,
            'note' => $products === [] ? null : (count($products) > 1 ? 'stacked' : null),
        ])->save();

        if ($products === []) {
            return $this->creditTokensFromBalance($payment, $balanceRow, $balance);
        }

        return $payment->fresh();
    }

    public function recordManualRenewal(
        Organization $org,
        string $reference,
        ?string $note,
        User $actor,
    ): PlatformLicencePayment {
        $reference = trim($reference);
        $note = trim((string) $note);

        return DB::transaction(function () use ($org, $reference, $note, $actor) {
            Organization::query()->whereKey($org->id)->lockForUpdate()->firstOrFail();
            $existing = PlatformLicencePayment::query()
                ->where('organization_id', $org->id)
                ->where('manual_reference', $reference)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                throw ValidationException::withMessages([
                    'reference' => ['This payment reference has already been recorded for the organisation.'],
                ]);
            }

            $subscription = PlatformSubscription::query()
                ->with('plan')
                ->where('organization_id', $org->id)
                ->first();
            $checkout = $subscription
                && ($subscription->is_trial || $subscription->status === 'trialing')
                ? $this->startInitialCheckoutForTrial($org, $subscription)
                : $this->startRenewalCheckout($org);
            $payment = PlatformLicencePayment::query()->create([
                'organization_id' => $org->id,
                'mpesa_transaction_id' => 'MANUAL-'.Str::uuid(),
                'amount' => $checkout->amount,
                'account_reference' => $org->company_code,
                'status' => 'unmatched',
                'match_method' => 'manual_admin',
                'manual_reference' => $reference,
                'manual_note' => $note !== '' ? $note : null,
                'recorded_by' => $actor->id,
            ]);

            return $this->applyCredit($payment, $org, (float) $checkout->amount, (int) $checkout->id);
        });
    }

    protected function startInitialCheckoutForTrial(
        Organization $org,
        PlatformSubscription $subscription,
    ): PlatformLicenceCheckout {
        $plan = $subscription->plan;
        if (! $plan) {
            throw ValidationException::withMessages([
                'billing' => ['The trial subscription does not have a plan.'],
            ]);
        }

        $billingCycle = app(OrganizationLicenseService::class)->billingCycle($subscription);
        $billing = $billingCycle === 'yearly'
            ? (strtolower((string) $plan->yearly_billing) === 'installments'
                ? 'installment'
                : 'yearly')
            : 'monthly';

        return $this->startCheckout(
            $org,
            $plan,
            $billingCycle === 'yearly' ? 12 : 1,
            null,
            $billing,
        );
    }

    protected function creditTokensFromBalance(PlatformLicencePayment $payment, PlatformLicenceBalance $balanceRow, float $moneyBalance): PlatformLicencePayment
    {
        if (! app(BillingPolicy::class)->tokensEnabled()) {
            $payment->fill([
                'status' => 'unmatched',
                'product' => null,
                'note' => 'tokens_disabled',
                'balance_after' => $moneyBalance,
            ])->save();

            return $payment->fresh();
        }

        $tokens = max(0, (int) round($moneyBalance));
        $beforeTokens = (int) $balanceRow->token_balance;
        $balanceRow->token_balance = $beforeTokens + $tokens;
        $balanceRow->balance = 0;
        $balanceRow->save();
        app(TokenLowBalanceNotifier::class)->afterChange((int) $balanceRow->organization_id, $beforeTokens, $beforeTokens + $tokens);

        $payment->fill([
            'status' => 'applied',
            'product' => 'token',
            'days_added' => null,
            'amount_applied' => $tokens,
            'balance_after' => 0,
            'note' => 'tokens',
        ])->save();

        return $payment->fresh();
    }

    /** @return array{percent: float, min_months: int} */
    public function durationDiscount(): array
    {
        $settings = $this->settings();

        return [
            'percent' => (float) ($settings?->duration_discount_percent ?? 0),
            'min_months' => (int) ($settings?->duration_discount_min_months ?? 3),
        ];
    }

    /**
     * Active self-serve plans an organisation can choose on the subscription screen.
     *
     * @return list<array<string, mixed>>
     */
    public function monthlyPlanChoices(Organization $org, ?array $discount = null): array
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('platform_plans')) {
            return [];
        }
        if (! \Illuminate\Support\Facades\Schema::hasColumn('platform_plans', 'self_serve')) {
            return [];
        }

        $discount ??= $this->durationDiscount();
        $industry = IndustryRegistry::industryForProfile((string) $org->deployment_profile);
        $columns = array_flip(Schema::getColumnListing('platform_plans'));
        $selectedColumns = array_values(array_filter([
            'id',
            'name',
            'description',
            'interval',
            'currency',
            'monthly_price',
            'yearly_price',
            'yearly_billing',
            'renewal_price',
            'renewal_enabled',
            'grace_period_days',
            'installment_interval_months',
            'installment_amount',
            'seat_limit',
            'minimum_seat_count',
            'feature_details',
            'section_keys',
            'industry',
            'workspace_keys',
            'is_recommended',
            'cta_action',
            'cta_label',
        ], static fn (string $column) => isset($columns[$column])));

        return PlatformPlan::query()
            ->select($selectedColumns)
            ->where('is_active', true)
            ->where('self_serve', true)
            ->when(
                \Illuminate\Support\Facades\Schema::hasColumn('platform_plans', 'industry'),
                function ($query) use ($industry) {
                    $query->where(function ($inner) use ($industry) {
                        $inner->where('industry', $industry);
                        if ($industry === 'commerce') {
                            $inner->orWhereNull('industry')->orWhere('industry', '');
                        }
                    });
                },
            )
            ->where(function ($query) {
                $query->where('monthly_price', '>', 0)->orWhere('yearly_price', '>', 0);
            })
            ->when(
                \Illuminate\Support\Facades\Schema::hasColumn('platform_plans', 'sort_order'),
                fn ($query) => $query->orderBy('sort_order'),
            )
            ->orderBy('name')
            ->get()
            ->map(function (PlatformPlan $plan) use ($discount) {
                $features = [];
                foreach (is_array($plan->feature_details) ? $plan->feature_details : [] as $row) {
                    if (! is_array($row)) {
                        continue;
                    }
                    $label = trim((string) ($row['label'] ?? ''));
                    if ($label === '') {
                        continue;
                    }
                    $detail = trim((string) ($row['detail'] ?? ''));
                    $features[] = $detail !== '' ? $label.': '.$detail : $label;
                }

                return [
                    'id' => (int) $plan->id,
                    'name' => $plan->name,
                    'description' => $plan->description,
                    'interval' => in_array(strtolower((string) $plan->interval), ['annual', 'yearly'], true) ? 'yearly' : 'monthly',
                    'currency' => $plan->currency ?: 'KES',
                    'monthly_price' => $plan->monthly_price !== null ? round((float) $plan->monthly_price, 2) : null,
                    'yearly_price' => $plan->yearly_price !== null ? round((float) $plan->yearly_price, 2) : null,
                    'yearly_billing' => $plan->yearly_billing ?: 'one_time',
                    'renewal_price' => $plan->renewal_price !== null ? round((float) $plan->renewal_price, 2) : null,
                    'renewal_enabled' => (bool) ($plan->renewal_enabled ?? true),
                    'grace_period_days' => min(3, max(0, (int) ($plan->grace_period_days ?? 0))),
                    'installment_interval_months' => $plan->installment_interval_months !== null
                        ? (int) $plan->installment_interval_months
                        : null,
                    'installment_amount' => $plan->installment_amount !== null
                        ? round((float) $plan->installment_amount, 2)
                        : null,
                    'seat_limit' => $plan->seat_limit !== null ? (int) $plan->seat_limit : null,
                    'minimum_seat_count' => (int) ($plan->minimum_seat_count ?? 1),
                    'features' => $features,
                    'section_keys' => array_values($plan->section_keys ?? []),
                    'industry' => $plan->industry ?: 'commerce',
                    'workspace_keys' => array_values($plan->workspace_keys ?? []),
                    'is_recommended' => Schema::hasColumn('platform_plans', 'is_recommended') && (bool) $plan->is_recommended,
                    'cta_action' => in_array($plan->cta_action, ['buy_now', 'start_now', 'view_details', 'contact_sales'], true)
                        ? $plan->cta_action
                        : 'buy_now',
                    'cta_label' => $plan->callToActionLabel(),
                    'discount_percent' => $discount['percent'],
                    'discount_min_months' => $discount['min_months'],
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return array{amount: float, discount: float, discount_percent: float, months: int, days: int, unit_price: float, gross: float}
     */
    public static function quoteMonths(float $unitPrice, int $months, int $minMonths, float $percent): array
    {
        $months = max(1, min(36, $months));
        $gross = round($unitPrice * $months, 2);
        $appliedPercent = ($months > $minMonths && $percent > 0) ? min(100, $percent) : 0.0;
        $discount = round($gross * $appliedPercent / 100, 2);

        return [
            'months' => $months,
            'unit_price' => round($unitPrice, 2),
            'gross' => $gross,
            'discount' => $discount,
            'discount_percent' => $appliedPercent,
            'amount' => round($gross - $discount, 2),
            'days' => $months * 30,
        ];
    }

    protected function planMatchesIndustry(Organization $org, PlatformPlan $plan): bool
    {
        if (! \Illuminate\Support\Facades\Schema::hasColumn('platform_plans', 'industry')) {
            return true;
        }

        $orgIndustry = IndustryRegistry::industryForProfile((string) $org->deployment_profile);
        $planIndustry = trim((string) ($plan->industry ?: 'commerce'));

        return $planIndustry === $orgIndustry;
    }

    protected function assertPlanMatchesIndustry(Organization $org, PlatformPlan $plan): void
    {
        if ($this->planMatchesIndustry($org, $plan)) {
            return;
        }

        throw ValidationException::withMessages([
            'plan_id' => ['That subscription package belongs to a different industry.'],
        ]);
    }

    protected function platformEquityAccount(): ?EquityBankAccount
    {
        if (! Schema::hasTable('equity_bank_accounts')) {
            return null;
        }

        $platformCode = strtoupper((string) config('erp.platform_company_code', 'PLATFORM'));
        $platformId = Organization::query()
            ->whereRaw('UPPER(company_code) = ?', [$platformCode])
            ->value('id');
        if (! $platformId) {
            return null;
        }

        return EquityBankAccount::query()
            ->where('organization_id', $platformId)
            ->where('is_active', true)
            ->orderByDesc('is_default')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->first();
    }

    public function startCheckout(Organization $org, PlatformPlan $plan, int $months, ?string $phone = null, ?string $billing = null): PlatformLicenceCheckout
    {
        $this->assertPlanMatchesIndustry($org, $plan);

        $requestedCycle = match ($billing) {
            'monthly' => 'monthly',
            'yearly', 'installment' => 'yearly',
            default => null,
        };
        if ($requestedCycle !== null && ! $org->allowsBillingCycle($requestedCycle)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'billing' => ['This organisation is limited to '.$org->billingCyclePreference().' billing.'],
            ]);
        }

        if ($billing === 'installment') {
            $interval = (int) ($plan->installment_interval_months ?? 0);
            $amount = (float) ($plan->installment_amount ?? 0);
            if ($plan->yearly_billing !== 'installments' || $interval < 1 || $amount <= 0) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'billing' => ['This plan does not have a valid installment option.'],
                ]);
            }

            return PlatformLicenceCheckout::query()->create([
                'organization_id' => $org->id,
                'plan_id' => $plan->id,
                'months' => $interval,
                'amount' => round($amount, 2),
                'discount_percent' => 0,
                'phone_number' => $phone,
                'status' => 'pending',
            ]);
        }

        if ($billing === 'yearly') {
            $yearly = (float) ($plan->yearly_price ?? 0);
            if ($yearly > 0) {
                return PlatformLicenceCheckout::query()->create([
                    'organization_id' => $org->id,
                    'plan_id' => $plan->id,
                    'months' => 12,
                    'amount' => round($yearly, 2),
                    'discount_percent' => 0,
                    'phone_number' => $phone,
                    'status' => 'pending',
                ]);
            }

            // No published yearly_price: charge monthly × 12 (with duration discount when configured).
            $discount = $this->durationDiscount();
            $quote = self::quoteMonths(
                (float) $plan->monthly_price,
                12,
                $discount['min_months'],
                $discount['percent'],
            );

            return PlatformLicenceCheckout::query()->create([
                'organization_id' => $org->id,
                'plan_id' => $plan->id,
                'months' => 12,
                'amount' => $quote['amount'],
                'discount_percent' => $quote['discount_percent'],
                'phone_number' => $phone,
                'status' => 'pending',
            ]);
        }

        $discount = $this->durationDiscount();
        $quote = self::quoteMonths(
            (float) $plan->monthly_price,
            $months,
            $discount['min_months'],
            $discount['percent'],
        );

        return PlatformLicenceCheckout::query()->create([
            'organization_id' => $org->id,
            'plan_id' => $plan->id,
            'months' => $quote['months'],
            'amount' => $quote['amount'],
            'discount_percent' => $quote['discount_percent'],
            'phone_number' => $phone,
            'status' => 'pending',
        ]);
    }

    public function acceptEquityCheckout(Organization $org, int $checkoutId, string $transactionId): PlatformLicencePayment
    {
        return DB::transaction(function () use ($org, $checkoutId, $transactionId) {
            $account = $this->platformEquityAccount();
            if (! $account) {
                throw ValidationException::withMessages([
                    'payment_method' => ['Equity payments are not configured yet.'],
                ]);
            }

            $referenceKey = 'EQ:'.substr(hash('sha256', $transactionId), 0, 32);
            $checkoutNote = 'eq'.$checkoutId.':'.substr(hash('sha256', $transactionId), 0, 12);
            $existing = PlatformLicencePayment::query()->where('mpesa_transaction_id', $referenceKey)->first();
            if ($existing) {
                if ((int) $existing->organization_id === (int) $org->id
                    && $existing->status === 'applied'
                    && $existing->note === $checkoutNote) {
                    return $existing;
                }
                throw ValidationException::withMessages([
                    'transaction_id' => ['This Equity payment has already been used.'],
                ]);
            }

            $checkout = PlatformLicenceCheckout::query()
                ->whereKey($checkoutId)
                ->where('organization_id', $org->id)
                ->where('status', 'pending')
                ->lockForUpdate()
                ->first();
            if (! $checkout) {
                throw ValidationException::withMessages([
                    'checkout_id' => ['This payment request is no longer available. Start checkout again.'],
                ]);
            }

            $incoming = EquityIncomingPayment::query()
                ->where('organization_id', $account->organization_id)
                ->where('equity_bank_account_id', $account->id)
                ->where('transaction_id', $transactionId)
                ->where('status', 'available')
                ->where('reconciliation_status', 'unmatched')
                ->lockForUpdate()
                ->first();
            if (! $incoming) {
                throw ValidationException::withMessages([
                    'transaction_id' => ['We could not find an unused Equity payment with that reference. Check the reference and try again.'],
                ]);
            }

            $reference = Organization::normalizeCompanyCodeIdentifier((string) $incoming->bill_ref_number);
            if ($reference !== Organization::normalizeCompanyCodeIdentifier((string) $org->company_code)) {
                throw ValidationException::withMessages([
                    'transaction_id' => ['That Equity payment does not use this organisation code as its reference.'],
                ]);
            }

            $amount = round((float) $incoming->amount, 2);
            if (abs($amount - (float) $checkout->amount) > 1) {
                throw ValidationException::withMessages([
                    'transaction_id' => ['The Equity payment amount does not match this plan checkout.'],
                ]);
            }

            $payment = PlatformLicencePayment::query()->firstOrCreate(
                ['mpesa_transaction_id' => $referenceKey],
                [
                    'organization_id' => $org->id,
                    'phone_number' => $incoming->phone_number,
                    'amount' => $amount,
                    'bill_ref_number' => $incoming->bill_ref_number,
                    'business_short_code' => $incoming->business_account_number,
                    'account_reference' => $org->company_code,
                    'status' => 'unmatched',
                    'match_method' => 'equity_checkout',
                    'note' => $checkoutNote,
                ],
            );

            if ((int) $payment->organization_id !== (int) $org->id) {
                throw ValidationException::withMessages([
                    'transaction_id' => ['This Equity payment belongs to a different organisation.'],
                ]);
            }
            if ($payment->status === 'unmatched') {
                $payment = $this->applyCredit($payment, $org, $amount, $checkoutId);
            }
            if ($payment->status !== 'applied') {
                throw ValidationException::withMessages([
                    'transaction_id' => ['This Equity payment could not be applied to the selected plan. Contact Centrix support.'],
                ]);
            }

            $incoming->fill([
                'status' => 'applied',
                'applied_amount' => (int) round($amount),
                'match_method' => 'platform_licence',
                'reconciliation_status' => 'matched',
                'reconciliation_notes' => 'Applied to platform licence checkout #'.$checkoutId,
                'applied_at' => now(),
                'matched_at' => now(),
            ])->save();

            return $payment->fresh();
        });
    }

    /** Renew an organisation at the amount saved on that subscription. */
    public function startRenewalCheckout(Organization $org, ?string $phone = null): PlatformLicenceCheckout
    {
        $subscription = PlatformSubscription::query()
            ->with(['plan', 'contract'])
            ->where('organization_id', $org->id)
            ->first();
        $licenses = app(OrganizationLicenseService::class);
        if (! $subscription || $subscription->is_trial || $subscription->status === 'trialing') {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'billing' => ['This organisation does not have a paid subscription to renew.'],
            ]);
        }

        $amount = $licenses->renewalAmount($subscription);
        if ($amount === null || $amount <= 0) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'amount' => ['A platform administrator has not set the renew amount for this organisation.'],
            ]);
        }
        if (! $org->allowsBillingCycle($licenses->billingCycle($subscription))) {
            throw ValidationException::withMessages([
                'billing' => ['This billing period is not enabled for the organisation.'],
            ]);
        }

        return PlatformLicenceCheckout::query()->create([
            'organization_id' => $org->id,
            'plan_id' => $subscription->plan_id,
            'months' => $licenses->renewalIntervalMonths($subscription),
            'amount' => $amount,
            'discount_percent' => 0,
            'phone_number' => $phone,
            'status' => 'pending',
        ]);
    }

    /**
     * @return array{quote: PlatformOneTimeQuote, emailed: bool, already: bool}
     */
    public function requestOneTimeQuote(Organization $org, ?User $user): array
    {
        $recent = PlatformOneTimeQuote::query()
            ->where('organization_id', $org->id)
            ->where('status', 'requested')
            ->where('created_at', '>=', now()->subHour())
            ->latest('id')
            ->first();
        if ($recent) {
            return ['quote' => $recent, 'emailed' => false, 'already' => true];
        }

        $quote = PlatformOneTimeQuote::query()->create([
            'organization_id' => $org->id,
            'user_id' => $user?->id,
            'status' => 'requested',
        ]);

        $emailedTo = $this->emailOneTimeQuote($org, $user, $quote);
        if ($emailedTo !== []) {
            $quote->update(['emailed_to' => $emailedTo]);
        }
        $this->notifyOneTimeQuote($org, $user);

        return ['quote' => $quote->fresh(), 'emailed' => $emailedTo !== [], 'already' => false];
    }

    /**
     * @return list<string>
     */
    protected function emailOneTimeQuote(Organization $org, ?User $user, PlatformOneTimeQuote $quote): array
    {
        $recipients = User::query()
            ->where('is_super_admin', true)
            ->where('is_active', true)
            ->whereNotNull('email')
            ->pluck('email')
            ->map(fn ($email) => strtolower(trim((string) $email)))
            ->push(strtolower(trim((string) config('erp.platform_super_admin_email'))))
            ->push(strtolower(trim((string) config('backup.notify_email'))))
            ->filter(fn ($email) => filter_var($email, FILTER_VALIDATE_EMAIL) !== false)
            ->unique()
            ->values();

        if ($recipients->isEmpty()) {
            return [];
        }

        $who = trim((string) ($user?->full_name ?: $user?->email ?: 'An organisation user'));
        $subject = 'Centrix one-time payment quote — '.$org->company_code;
        $body = implode("\n", [
            $org->org_name.' ('.$org->company_code.') asked to buy Centrix as a one-time payment.',
            'Requested by '.$who.($user?->email ? ' <'.$user->email.'>' : '').'.',
            'Quote '.$quote->id.'.',
            'Reply with a price. This is not a payment.',
        ]);
        $mailbox = app(PlatformMailboxService::class);
        $sent = [];
        foreach ($recipients as $to) {
            try {
                $mailbox->send($to, $subject, $body, $user, [
                    'kind' => 'one_time_licence_quote',
                    'no_reply' => true,
                    'organization_id' => $org->id,
                    'quote_id' => $quote->id,
                ]);
                $sent[] = $to;
            } catch (\Throwable) {
                continue;
            }
        }

        return $sent;
    }

    protected function notifyOneTimeQuote(Organization $org, ?User $user): void
    {
        if (! $user) {
            return;
        }

        try {
            app(AdminNotificationService::class)->notifySuperAdmins($user, [
                'type' => 'licence_quote',
                'severity' => 'default',
                'title' => 'One-time payment quote',
                'message' => $org->org_name.' ('.$org->company_code.') asked for a Centrix one-time payment quote.',
            ]);
        } catch (\Throwable) {
            // The quote is already saved. A bell notification is extra.
        }
    }

    public function startTokenCheckout(Organization $org, ?string $phone = null): PlatformLicenceCheckout
    {
        $policy = app(BillingPolicy::class)->current();

        return PlatformLicenceCheckout::query()->create([
            'organization_id' => $org->id,
            'plan_id' => null,
            'months' => 0,
            'amount' => round((float) ($policy['token_pack_price_kes'] ?? 0), 2),
            'discount_percent' => 0,
            'phone_number' => $phone,
            'status' => 'pending',
        ]);
    }

    public function retryUnapplied(PlatformLicencePayment $payment, ?int $checkoutId = null): PlatformLicencePayment
    {
        if ($payment->status === 'applied' || ! $payment->organization_id) {
            return $payment;
        }

        $org = $payment->organization;
        if (! $org) {
            return $payment;
        }

        return DB::transaction(function () use ($payment, $org, $checkoutId) {
            $locked = PlatformLicencePayment::query()->whereKey($payment->id)->lockForUpdate()->first();
            if (! $locked || $locked->status === 'applied') {
                return $locked ?? $payment;
            }

            return $this->applyCredit($locked, $org, (float) $locked->amount, $checkoutId);
        });
    }

    /**
     * Same callback Safaricom uses for shop STK. A licence prompt has no shop
     * STK row, so the receipt is applied to the subscription checkout.
     *
     * @param  array<string, mixed>  $values
     */
    public function acceptStkResult(?string $checkoutRequestId, int $resultCode, array $values, ?string $resultDesc = null): void
    {
        if ($checkoutRequestId === null || $checkoutRequestId === '') {
            return;
        }
        if (! \Illuminate\Support\Facades\Schema::hasTable('platform_licence_checkouts')) {
            return;
        }

        $checkout = PlatformLicenceCheckout::query()
            ->where('checkout_request_id', $checkoutRequestId)
            ->first();
        if (! $checkout) {
            return;
        }

        if ($checkout->status === 'paid') {
            $receipt = trim((string) ($values['MpesaReceiptNumber'] ?? ''));
            $syntheticReceipt = (string) $checkout->mpesa_receipt;
            if ($resultCode === 0 && $receipt !== '' && str_starts_with($syntheticReceipt, 'STKQ-')) {
                $payment = PlatformLicencePayment::query()
                    ->where('mpesa_transaction_id', $syntheticReceipt)
                    ->first();
                $duplicate = PlatformLicencePayment::query()
                    ->where('mpesa_transaction_id', $receipt)
                    ->exists();
                if ($payment && ! $duplicate) {
                    $payment->mpesa_transaction_id = $receipt;
                    $payment->save();
                    $checkout->mpesa_receipt = $receipt;
                    $checkout->save();
                }
            }

            return;
        }

        if ($resultCode !== 0) {
            $this->rememberStkResult($checkout, $resultCode, $resultDesc);

            return;
        }

        $transactionId = trim((string) ($values['MpesaReceiptNumber'] ?? ''));
        if ($transactionId === '') {
            return;
        }

        $org = $checkout->organization;
        $payment = $this->acceptC2b([
            'TransID' => $transactionId,
            'TransAmount' => $values['Amount'] ?? $checkout->amount,
            'MSISDN' => $values['PhoneNumber'] ?? $checkout->phone_number,
            'BillRefNumber' => $org?->company_code,
            'BusinessShortCode' => $this->settings()?->short_code,
        ]);

        if ($payment && $payment->status !== 'applied' && $org) {
            $payment->organization_id = $org->id;
            $payment->bill_ref_number = $payment->bill_ref_number ?: $org->company_code;
            $payment->account_reference = $payment->account_reference ?: $org->company_code;
            $payment->save();
            $this->retryUnapplied($payment->fresh());
        }
    }

    protected function queryPendingStkCheckout(PlatformLicenceCheckout $checkout): void
        {
            $checkoutRequestId = trim((string) $checkout->checkout_request_id);
            if ($checkoutRequestId === '' || $checkout->result_code !== null) {
                return;
            }

            $cacheKey = 'platform-stk-query:'.$checkout->id;
            if (! Cache::add($cacheKey, true, 10)) {
                return;
            }

            try {
                $result = app(MpesaStkQueryService::class)->query($this->stkConfig(), $checkoutRequestId);
            } catch (\RuntimeException $e) {
                Log::warning('Platform licence STK status query failed.', [
                    'checkout_id' => $checkout->id,
                    'checkout_request_id' => $checkoutRequestId,
                    'message' => $e->getMessage(),
                ]);

                return;
            }

            if (! array_key_exists('ResultCode', $result) || ! is_numeric($result['ResultCode'])) {
                if (! empty($result['errorCode']) || (isset($result['ResponseCode']) && (string) $result['ResponseCode'] !== '0')) {
                    Log::warning('Daraja STK Query did not return a payment result.', [
                        'checkout_id' => $checkout->id,
                        'checkout_request_id' => $checkoutRequestId,
                        'error_code' => $result['errorCode'] ?? $result['ResponseCode'] ?? null,
                        'message' => $result['errorMessage'] ?? $result['ResponseDescription'] ?? null,
                    ]);
                }

                return;
            }

            $resultCode = (int) $result['ResultCode'];
            $resultDesc = trim((string) ($result['ResultDesc'] ?? ''));
            if ($resultCode !== 0) {
                $this->rememberStkResult($checkout, $resultCode, $resultDesc);

                return;
            }

            $metadata = [];
            foreach (($result['CallbackMetadata']['Item'] ?? []) as $item) {
                if (is_array($item) && isset($item['Name'])) {
                    $metadata[(string) $item['Name']] = $item['Value'] ?? null;
                }
            }

            $receipt = trim((string) ($metadata['MpesaReceiptNumber'] ?? ''));
            if ($receipt !== '') {
                $this->acceptStkResult($checkoutRequestId, 0, $metadata, $resultDesc);

                return;
            }

            $this->applyQueriedSuccessfulCheckout($checkout, $resultDesc);
        }

    protected function applyQueriedSuccessfulCheckout(PlatformLicenceCheckout $checkout, string $resultDesc): void
        {
            DB::transaction(function () use ($checkout, $resultDesc): void {
                $lockedCheckout = PlatformLicenceCheckout::query()
                    ->whereKey($checkout->id)
                    ->lockForUpdate()
                    ->first();
                if (! $lockedCheckout || $lockedCheckout->status !== 'pending') {
                    return;
                }

                $org = $lockedCheckout->organization;
                if (! $org) {
                    return;
                }

                $transactionId = 'STKQ-'.strtoupper(substr(hash('sha256', (string) $lockedCheckout->checkout_request_id), 0, 32));
                $payment = PlatformLicencePayment::query()->firstOrCreate(
                    ['mpesa_transaction_id' => $transactionId],
                    [
                        'organization_id' => $org->id,
                        'phone_number' => $lockedCheckout->phone_number,
                        'amount' => (float) $lockedCheckout->amount,
                        'bill_ref_number' => $org->company_code,
                        'business_short_code' => $this->settings()?->short_code,
                        'account_reference' => $org->company_code,
                        'status' => 'unmatched',
                        'match_method' => 'stk_query',
                        'note' => $resultDesc !== '' ? mb_substr($resultDesc, 0, 255) : 'Daraja STK Query confirmed payment',
                    ],
                );

                $payment = $this->applyPendingCheckout(
                    $payment,
                    $org,
                    (float) $lockedCheckout->amount,
                    (int) $lockedCheckout->id,
                );
                if ($payment && $payment->status === 'applied') {
                    $payment->note = 'stk_query_confirmed';
                    $payment->save();
                }
            });
    }

    /**
     * @return array{status: string, checkout_id: ?int, stk_failed: bool, message: string, mpesa_receipt: ?string}
     */
    public function statusFor(Organization $org, ?int $checkoutId = null): array
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('platform_licence_checkouts')) {
            return $this->statusPayload(null, 'Licence checkout is not available yet.');
        }

        $query = PlatformLicenceCheckout::query()->where('organization_id', $org->id);
        $checkout = $checkoutId
            ? (clone $query)->whereKey($checkoutId)->first()
            : (clone $query)->orderByDesc('id')->first();

        if ($checkout && $checkout->status === 'pending') {
            $this->attachUnmatchedPayment($checkout);
            $checkout->refresh();
            if ($checkout->status === 'pending') {
                $this->queryPendingStkCheckout($checkout);
                $checkout->refresh();
            }
        }

        return $this->statusPayload($checkout);
    }

    protected function attachUnmatchedPayment(PlatformLicenceCheckout $checkout): void
    {
        $org = $checkout->organization;
        if (! $org) {
            return;
        }

        $amount = (float) $checkout->amount;
        $code = strtoupper(preg_replace('/\s+/', '', (string) $org->company_code) ?? '');
        $phone = PhoneNumber::normalize((string) $checkout->phone_number);

        $payment = PlatformLicencePayment::query()
            ->where('status', '!=', 'applied')
            ->whereBetween('amount', [$amount - 1, $amount + 1])
            ->orderByDesc('id')
            ->get()
            ->first(function (PlatformLicencePayment $row) use ($org, $code, $phone) {
                if ((int) $row->organization_id === (int) $org->id) {
                    return true;
                }
                if ($row->organization_id) {
                    return false;
                }
                $reference = strtoupper((string) ($row->account_reference ?: $row->bill_ref_number));
                if ($code !== '' && $reference !== '' && (str_starts_with($code, $reference) || str_starts_with($reference, $code))) {
                    return true;
                }

                return $phone !== null && PhoneNumber::normalize((string) $row->phone_number) === $phone;
            });

        if (! $payment) {
            return;
        }

        $payment->organization_id = $org->id;
        $payment->bill_ref_number = $payment->bill_ref_number ?: $org->company_code;
        $payment->save();
        $this->retryUnapplied($payment->fresh());
    }

    /** @return array{status: string, checkout_id: ?int, stk_failed: bool, message: string, mpesa_receipt: ?string} */
    protected function statusPayload(?PlatformLicenceCheckout $checkout, ?string $fallback = null): array
    {
        $status = $checkout?->status ?? 'none';
        $failed = $checkout
            && $status !== 'paid'
            && $checkout->result_code !== null
            && (int) $checkout->result_code !== 0;

        $message = $fallback ?? match (true) {
            $status === 'paid' => 'M-Pesa payment confirmed. This organisation is paid.',
            $failed => $this->stkFailureMessage((int) $checkout->result_code, $checkout->result_desc),
            $status === 'pending' => 'Waiting for M-Pesa to confirm this payment.',
            default => 'No subscription payment is in progress.',
        };

        return [
            'status' => $status,
            'checkout_id' => $checkout?->id,
            'stk_failed' => $failed,
            'message' => $message,
            'mpesa_receipt' => $checkout?->mpesa_receipt,
        ];
    }

    protected function rememberStkResult(PlatformLicenceCheckout $checkout, int $resultCode, ?string $resultDesc): void
    {
        if (! \Illuminate\Support\Facades\Schema::hasColumn('platform_licence_checkouts', 'result_code')) {
            return;
        }

        $checkout->result_code = $resultCode;
        $checkout->result_desc = $this->stkFailureMessage($resultCode, $resultDesc);
        $checkout->save();
    }

    protected function stkFailureMessage(int $resultCode, ?string $resultDesc): string
    {
        return match ($resultCode) {
            1032 => 'Payment cancelled on the phone. You can send the prompt again, or pay the Paybill.',
            1037 => 'The M-Pesa prompt timed out. Send it again, or pay the Paybill.',
            1 => 'Insufficient M-Pesa balance.',
            2001 => 'Wrong M-Pesa PIN. Send the prompt again.',
            default => trim((string) $resultDesc) !== '' ? trim((string) $resultDesc) : 'M-Pesa did not complete this payment.',
        };
    }

    protected function applyPendingCheckout(PlatformLicencePayment $payment, Organization $org, float $amount, ?int $checkoutId = null): ?PlatformLicencePayment
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('platform_licence_checkouts')) {
            return null;
        }

        $checkout = PlatformLicenceCheckout::query()
            ->where('organization_id', $org->id)
            ->where('status', 'pending')
            ->when($checkoutId, fn ($query) => $query->whereKey($checkoutId))
            ->whereBetween('amount', [$amount - 1, $amount + 1])
            ->orderByDesc('id')
            ->lockForUpdate()
            ->first();

        if (! $checkout) {
            return null;
        }

        $plan = $checkout->plan_id ? PlatformPlan::query()->find($checkout->plan_id) : null;
        if (! $plan) {
            if ((int) $checkout->months > 0) {
                return $this->applyContractRenewalCheckout($payment, $org, $checkout, $amount);
            }

            return $this->applyTokenCheckout($payment, $org, $checkout, $amount);
        }
        if (! $this->planMatchesIndustry($org, $plan)) {
            $payment->note = 'industry_mismatch';
            $payment->save();

            return $payment;
        }

        $subscription = PlatformSubscription::query()
            ->where('organization_id', $org->id)
            ->lockForUpdate()
            ->first();

        if (! $subscription) {
            $subscription = PlatformSubscription::query()->create([
                'organization_id' => $org->id,
                'plan_id' => $plan->id,
                'status' => 'active',
                'is_trial' => false,
                'currency' => $plan->currency ?: 'KES',
                'license_basis' => $plan->license_basis ?: 'org',
                'amount' => $plan->monthly_price,
                'renewal_price' => $plan->monthly_price,
            ]);
        }

        $annualPlan = in_array(strtolower((string) $plan->interval), ['annual', 'yearly'], true);
        $installment = $annualPlan
            && strtolower((string) $plan->yearly_billing) === 'installments'
            && (int) $checkout->months < 12;
        $yearly = $annualPlan
            || (int) $checkout->months >= 12;
        $licenses = app(OrganizationLicenseService::class);
        $periodBefore = ($subscription->current_period_end ?? $subscription->trial_ends_at)?->toDateString();
        $coverageStart = $this->coverageStartFor($subscription);
        $terms = $licenses->commercialTermsFromPlan($plan);
        $days = $installment
            ? max(1, (int) $checkout->months) * 30
            : ($yearly ? 365 : max(1, (int) $checkout->months) * 30);
        $subscription->plan_id = $plan->id;
        $subscription->is_trial = false;
        $subscription->status = 'active';
        $subscription->first_payment_price = $terms['first_payment_price'];

        if ($installment) {
            // While the first year is still being paid in installments, renewals stay on the
            // installment amount. Once the yearly plan price is fully paid, switch renewals
            // to the org/plan renewal amount set by the platform admin.
            $priorPaid = $licenses->installmentAmountPaidTowardYear($subscription);
            $yearTarget = $licenses->installmentYearTarget($plan);
            $yearWillBeComplete = ($priorPaid + $amount + 0.01) >= $yearTarget;
            $postYearRenewal = (float) ($plan->renewal_price ?? 0);
            $existingRenewal = (float) ($subscription->renewal_price ?? 0);
            $installmentAmount = (float) ($plan->installment_amount ?? $checkout->amount);

            if ($yearWillBeComplete && $postYearRenewal > 0) {
                $renewal = $postYearRenewal;
            } elseif ($yearWillBeComplete && $existingRenewal > 0 && abs($existingRenewal - $installmentAmount) > 0.01) {
                // Keep an admin override that is already distinct from the installment amount.
                $renewal = $existingRenewal;
            } else {
                $renewal = $installmentAmount > 0 ? $installmentAmount : (float) $checkout->amount;
            }
        } else {
            $renewal = $terms['renewal_price'] > 0
                ? $terms['renewal_price']
                : $terms['amount'];
        }

        $subscription->amount = $renewal;
        $subscription->renewal_price = $renewal;
        if (\Illuminate\Support\Facades\Schema::hasColumn('platform_subscriptions', 'billing_cycle')) {
            $subscription->billing_cycle = $yearly ? 'yearly' : 'monthly';
        }
        $subscription->save();
        $this->extendSubscription($subscription, [
            'product' => $installment ? 'installment' : ($yearly ? 'yearly' : 'monthly'),
            'price' => (float) $checkout->amount,
            'days' => $days,
        ]);
        $this->applyPlanEntitlements($org, $plan);

        $checkout->status = 'paid';
        $checkout->mpesa_receipt = $payment->mpesa_transaction_id;
        $checkout->save();

        $payment->fill([
            'status' => 'applied',
            'product' => $installment ? 'installment' : ($yearly ? 'yearly' : 'monthly'),
            'days_added' => $days,
            'amount_applied' => $amount,
            'balance_after' => 0,
            'period_end_before' => $periodBefore,
            'period_end_after' => $subscription->fresh()?->current_period_end?->toDateString(),
            'coverage_period_start' => $coverageStart,
            'coverage_period_end' => $subscription->fresh()?->current_period_end?->toDateString(),
            'note' => match ($payment->match_method) {
                'equity_checkout' => $payment->note,
                'manual_admin' => 'manual_admin',
                default => 'plan_checkout',
            },
        ])->save();

        return $payment->fresh();
    }

    protected function applyContractRenewalCheckout(
        PlatformLicencePayment $payment,
        Organization $org,
        PlatformLicenceCheckout $checkout,
        float $amount,
    ): PlatformLicencePayment {
        $subscription = PlatformSubscription::query()
            ->where('organization_id', $org->id)
            ->lockForUpdate()
            ->first();

        if (! $subscription || $subscription->plan_id || $subscription->is_trial || $subscription->status === 'trialing') {
            $payment->fill([
                'status' => 'unmatched',
                'note' => 'contract_renewal_subscription_not_eligible',
            ])->save();

            return $payment->fresh();
        }

        $yearly = (int) $checkout->months >= 12;
        $days = $yearly ? 365 : max(1, (int) $checkout->months) * 30;
        $periodBefore = ($subscription->current_period_end ?? $subscription->trial_ends_at)?->toDateString();
        $coverageStart = $this->coverageStartFor($subscription);
        $subscription->status = 'active';
        $subscription->is_trial = false;
        $subscription->trial_ends_at = null;
        if (\Illuminate\Support\Facades\Schema::hasColumn('platform_subscriptions', 'billing_cycle')) {
            $subscription->billing_cycle = $yearly ? 'yearly' : 'monthly';
        }
        $subscription->save();
        $this->extendSubscription($subscription, [
            'product' => $yearly ? 'yearly' : 'monthly',
            'price' => (float) $checkout->amount,
            'days' => $days,
        ]);

        $checkout->status = 'paid';
        $checkout->mpesa_receipt = $payment->mpesa_transaction_id;
        $checkout->save();

        $payment->fill([
            'status' => 'applied',
            'product' => $yearly ? 'yearly' : 'monthly',
            'days_added' => $days,
            'amount_applied' => $amount,
            'balance_after' => 0,
            'period_end_before' => $periodBefore,
            'period_end_after' => $subscription->fresh()?->current_period_end?->toDateString(),
            'coverage_period_start' => $coverageStart,
            'coverage_period_end' => $subscription->fresh()?->current_period_end?->toDateString(),
            'note' => 'contract_renewal',
        ])->save();

        return $payment->fresh();
    }

    protected function applyTokenCheckout(
        PlatformLicencePayment $payment,
        Organization $org,
        PlatformLicenceCheckout $checkout,
        float $amount,
    ): PlatformLicencePayment {
        $policy = app(BillingPolicy::class)->current();
        if (($policy['tokens_enabled'] ?? true) !== true) {
            $payment->fill([
                'status' => 'unmatched',
                'note' => 'tokens_disabled',
            ])->save();

            return $payment;
        }
        $packPrice = (float) ($policy['token_pack_price_kes'] ?? 0);
        $packTokens = (int) ($policy['token_pack_tokens'] ?? 0);
        $value = max(1, (int) ($policy['token_value_kes'] ?? 1));
        $tokens = $packPrice > 0 && abs($amount - $packPrice) <= 1
            ? $packTokens
            : max(0, (int) round($amount / $value));

        $balanceRow = PlatformLicenceBalance::query()->firstOrCreate(
            ['organization_id' => $org->id],
            ['balance' => 0],
        );
        $balanceRow = PlatformLicenceBalance::query()->whereKey($balanceRow->id)->lockForUpdate()->first();
        $beforeTokens = (int) $balanceRow->token_balance;
        $balanceRow->token_balance = $beforeTokens + $tokens;
        $balanceRow->save();
        app(TokenLowBalanceNotifier::class)->afterChange((int) $balanceRow->organization_id, $beforeTokens, $beforeTokens + $tokens);

        $checkout->status = 'paid';
        $checkout->mpesa_receipt = $payment->mpesa_transaction_id;
        $checkout->save();

        $payment->fill([
            'status' => 'applied',
            'product' => 'token',
            'days_added' => null,
            'amount_applied' => $amount,
            'balance_after' => (int) $balanceRow->token_balance,
            'note' => 'token_checkout',
        ])->save();

        return $payment->fresh();
    }

    /** Organisations already on this package pick up its modules and features. */
    public function syncPlanSubscribers(PlatformPlan $plan): void
    {
        $orgIds = PlatformSubscription::query()
            ->where('plan_id', $plan->id)
            ->pluck('organization_id');

        Organization::query()
            ->whereIn('id', $orgIds)
            ->get()
            ->each(function (Organization $org) use ($plan): void {
                $this->applyPlanToOrganization($org, $plan);
            });
    }

    /** Apply a payment package (paid or trial) onto what the organisation can open. */
    public function applyPlanToOrganization(Organization $org, PlatformPlan $plan): void
    {
        if ($this->isPlatform($org)) {
            return;
        }
        $this->applyPlanEntitlements($org, $plan);
    }

    protected function applyPlanEntitlements(Organization $org, PlatformPlan $plan): void
    {
        $featureKeys = is_array($plan->feature_keys) ? $plan->feature_keys : null;
        $explicit = is_array($featureKeys);
        $workspaces = $explicit
            ? array_values(array_map(
                static fn ($key) => strtolower(trim((string) $key)),
                array_keys($featureKeys),
            ))
            : array_values(array_filter(array_map(
                static fn ($key) => strtolower(trim((string) $key)),
                $plan->workspace_keys ?? [],
            )));

        if ($workspaces !== []) {
            $applications = [];
            foreach (\App\Services\Erp\ApplicationProvisioner::ids() as $id) {
                $applications[$id] = in_array($id, $workspaces, true);
            }
            $modules = app(\App\Services\Erp\ApplicationProvisioner::class)
                ->enabledModulesFromApplications($applications);
            if ($explicit) {
                $modules['sales.mobile'] = in_array('mobile', $workspaces, true);
                if (! in_array('pos', $workspaces, true)) {
                    $modules['sales.pos'] = false;
                }
            }
            $org->enabled_modules = app(\App\Services\OrganizationProvisioningService::class)
                ->normalizeEnabledModules($modules);
        }

        $settings = is_array($org->module_settings) ? $org->module_settings : [];
        $sales = is_array($settings['sales'] ?? null) ? $settings['sales'] : [];

        $sections = array_values(array_filter($plan->section_keys ?? []));
        $sectionsFromFeatures = false;
        if ($explicit && is_array($featureKeys)) {
            $fromFeatures = app(PackageFeatureCatalog::class)->backofficeSections($featureKeys);
            if ($fromFeatures !== null) {
                $sections = $fromFeatures;
                $sectionsFromFeatures = true;
            }
        }
        if ($sections !== [] || $sectionsFromFeatures) {
            $map = \App\Services\Erp\BackofficeSections::DEFAULTS;
            foreach (array_keys($map) as $key) {
                $map[$key] = in_array($key, $sections, true);
            }
            $sales['backoffice_sections'] = $map;
        }

        if ($explicit) {
            $sales['enable_mobile_orders'] = in_array('mobile', $workspaces, true);
            $sales['enable_manager_app'] = in_array('manager', $workspaces, true);
            $settings['sales'] = $sales;
            $settings['licence'] = [
                'plan_id' => $plan->id,
                'modules' => $workspaces,
                'features' => $featureKeys,
            ];
            $this->applyFlagModule($settings, 'spa', $featureKeys);
            $this->applyFlagModule($settings, 'driving', $featureKeys);
        } elseif ($sections !== [] || $sectionsFromFeatures) {
            $settings['sales'] = $sales;
        }

        if ($workspaces === [] && ! $explicit && $sections === [] && ! $sectionsFromFeatures) {
            return;
        }

        $org->module_settings = $settings;
        $org->save();
        \App\Services\Cache\OrganizationCache::invalidateCapabilities((int) $org->id);
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  array<string, list<string>>  $featureKeys
     */
    protected function applyFlagModule(array &$settings, string $moduleId, array $featureKeys): void
    {
        if (! array_key_exists($moduleId, $featureKeys)) {
            return;
        }

        $selected = array_flip($featureKeys[$moduleId]);
        $flags = [];
        foreach (app(PackageFeatureCatalog::class)->forIndustry($moduleId === 'spa' ? 'spa' : 'driving') as $module) {
            if (($module['id'] ?? '') !== $moduleId) {
                continue;
            }
            foreach ($module['features'] ?? [] as $feature) {
                $flag = (string) ($feature['flag'] ?? '');
                if ($flag === '') {
                    continue;
                }
                $flags[$flag] = isset($selected[(string) $feature['id']]);
            }
        }

        $section = is_array($settings[$moduleId] ?? null) ? $settings[$moduleId] : [];
        $section['features'] = $flags;
        $settings[$moduleId] = $section;
    }

    /** @param  array{product: string, price: float, days: int}  $product */
    protected function extendSubscription(PlatformSubscription $subscription, array $product): void
    {
        $now = now();
        $current = $subscription->current_period_end ?? $subscription->trial_ends_at;
        $base = $current ? Carbon::parse($current) : $now->copy();
        $withinGrace = $this->withinPlanGrace($subscription, $now);
        if ($base->lt($now) && ! $withinGrace) {
            $base = $now->copy();
        }

        $end = $product['product'] === 'yearly'
            ? $base->copy()->addYear()
            : $base->copy()->addDays((int) $product['days']);

        $stillCurrent = $current && Carbon::parse($current)->gte($now);
        $periodStart = $withinGrace && $current
            ? Carbon::parse($current)->addDay()
            : ($stillCurrent && $subscription->current_period_start
                ? $subscription->current_period_start
                : $now);
        $subscription->forceFill([
            'status' => 'active',
            'is_trial' => false,
            'trial_ends_at' => null,
            'current_period_start' => $periodStart->format('Y-m-d H:i:s'),
            'current_period_end' => $end->format('Y-m-d H:i:s'),
        ])->save();
    }

    protected function coverageStartFor(PlatformSubscription $subscription): string
    {
        $current = $subscription->current_period_end ?? $subscription->trial_ends_at;
        if ($current && Carbon::parse($current)->gte(now())) {
            return Carbon::parse($current)->addDay()->toDateString();
        }
        if ($current && $this->withinPlanGrace($subscription, now())) {
            return Carbon::parse($current)->addDay()->toDateString();
        }

        return now()->toDateString();
    }

    protected function withinPlanGrace(PlatformSubscription $subscription, Carbon $now): bool
    {
        if ($subscription->is_trial || ! in_array($subscription->status, ['active', 'past_due'], true)) {
            return false;
        }

        $currentEnd = $subscription->current_period_end;
        $graceDays = min(3, max(0, (int) ($subscription->plan?->grace_period_days ?? 0)));
        if (! $currentEnd || $graceDays === 0) {
            return false;
        }

        $expiresAt = Carbon::parse($currentEnd);
        $graceEndsAt = $expiresAt->copy()->addDays($graceDays);

        return $now->greaterThanOrEqualTo($expiresAt) && $now->lt($graceEndsAt);
    }

    protected function isPlatform(Organization $org): bool
    {
        $platformCode = (string) config('erp.platform_company_code', 'PLATFORM');

        return strcasecmp((string) $org->company_code, $platformCode) === 0;
    }

    protected function blankToNull(mixed $value): ?string
    {
        $text = trim((string) ($value ?? ''));

        return $text === '' ? null : $text;
    }
}
