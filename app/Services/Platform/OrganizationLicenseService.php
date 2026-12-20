<?php

namespace App\Services\Platform;

use App\Models\Organization;
use App\Models\PlatformLicenceBalance;
use App\Models\PlatformSubscription;
use App\Models\User;
use App\Services\Cache\OrganizationCache;
use App\Support\SchemaProbe;
use Carbon\Carbon;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\PersonalAccessToken;

class OrganizationLicenseService
{
    public const WARNING_DAYS = 7;

    public const EXPIRED_CODES = [
        'organization_license_expired',
        'organization_subscription_required',
        'license_expired',
        'subscription_expired',
        'organization_subscription_expired',
    ];

    public const ACTIVE_STATUSES = ['active', 'trialing', 'past_due'];

    public function isPlatformOrganization(?Organization $org): bool
    {
        if (! $org) {
            return false;
        }

        $platformCode = config('erp.platform_company_code', 'PLATFORM');

        return strcasecmp((string) $org->company_code, $platformCode) === 0;
    }

    public function resolveForOrganization(?Organization $org): ?array
    {
        if (! $org) {
            return null;
        }

        if ($this->isPlatformOrganization($org)) {
            return null;
        }

        // Module switches + erp.module middleware call this repeatedly in one request
        // (license middleware, CapabilityGate::package, capabilities runtime). Memoize.
        $cacheKey = 'organization_license.resolve.'.$org->id;
        try {
            $request = request();
            if ($request->attributes->has($cacheKey)) {
                return $request->attributes->get($cacheKey);
            }
        } catch (\Throwable) {
            $request = null;
        }

        $license = OrganizationCache::remember(
            (int) $org->id,
            'license.slim.v2',
            120,
            fn () => $this->buildLicensePayload($org),
        );
        if ($request) {
            $request->attributes->set($cacheKey, $license);
        }

        return $license;
    }

    /**
     * Attach Paybill / offers / plans only for capabilities and billing screens.
     *
     * @param  array<string, mixed>  $license
     * @return array<string, mixed>
     */
    public function withPaymentUi(Organization $org, array $license): array
    {
        $license['billing_cycle_preference'] = $org->billingCyclePreference();
        $license['available_billing_cycles'] = $org->availableBillingCycles();

        if (array_key_exists('paybill', $license) && array_key_exists('offers', $license)) {
            return $license;
        }

        $licencePayments = app(PlatformPaybillLicenceService::class);
        $durationDiscount = $licencePayments->durationDiscount();
        $subId = (int) ($license['subscription_id'] ?? 0);
        $sub = $subId > 0
            ? PlatformSubscription::query()->with(['plan', 'contract'])->find($subId)
            : null;

        $license['paybill'] = $licencePayments->instructionsFor($org, $sub);
        $license['offers'] = $licencePayments->paymentOffers($org, $sub);
        $license['plans'] = $licencePayments->monthlyPlanChoices($org, $durationDiscount);
        $license['duration_discount'] = $durationDiscount;

        $isTrial = ($license['access'] ?? null) === 'trial'
            || ! empty($license['is_trial'])
            || strtolower((string) ($license['status'] ?? '')) === 'trialing';
        if ($isTrial || ($org->registration_source ?? null) === 'self_registered') {
            $license['trial_support'] = app(PublicFreeSignupService::class)->trialSupport();
        }

        return $license;
    }

    /** @return array<string, mixed> */
    protected function buildLicensePayload(Organization $org): array
    {
        /** @var PlatformSubscription|null $sub */
        $sub = null;
        // Unsaved orgs (unit tests) skip DB. Prefer a live query when the org is
        // persisted — SchemaProbe negatives must not hide a migrated table.
        if ($org->id) {
            try {
                $sub = PlatformSubscription::query()
                    ->with(['plan', 'contract'])
                    ->where('organization_id', $org->id)
                    ->first();
            } catch (\Throwable $e) {
                if (! SchemaProbe::hasTable('platform_subscriptions')) {
                    $sub = null;
                } else {
                    throw $e;
                }
            }
        }

        if (! $sub) {
            $missing = [
                'status' => 'missing',
                'expires_at' => null,
                'is_trial' => false,
                'days_remaining' => null,
                'grace_period_days' => 0,
                'in_grace_period' => false,
                'grace_ends_at' => null,
                'grace_days_remaining' => null,
                'warning_days' => self::WARNING_DAYS,
                'plan_name' => null,
                'subscription_id' => null,
                'next_payment_expected_at' => null,
                'token_balance' => $this->tokenBalanceFor($org),
                'sale_tokens' => app(BillingPolicy::class)->saleCost(),
                'write_costs' => app(BillingPolicy::class)->current()['write_costs'],
                'modules' => [],
            ];

            return $this->finishLicense($org, $missing);
        }

        $window = $this->periodWindow($sub);
        $status = $window['status'];
        $daysRemaining = $window['days_remaining'];

        $license = [
            'status' => $status ?: 'active',
            'starts_at' => $window['starts_at'],
            'expires_at' => $window['expires_at'],
            'next_payment_expected_at' => $window['expires_at'],
            'seconds_remaining' => $window['seconds_remaining'],
            'grace_period_days' => $window['grace_period_days'],
            'in_grace_period' => $window['in_grace_period'],
            'grace_ends_at' => $window['grace_ends_at'],
            'grace_days_remaining' => $window['grace_days_remaining'],
            'is_trial' => (bool) ($sub->is_trial || $status === 'trialing'),
            'days_remaining' => $daysRemaining,
            'warning_days' => self::WARNING_DAYS,
            'plan_name' => $sub->plan?->name ?: $sub->contract?->title,
            'plan_id' => $sub->plan_id,
            'billing_cycle' => $this->billingCycle($sub),
            'yearly_billing' => $sub->plan?->yearly_billing,
            'renewal_interval_months' => $this->renewalIntervalMonths($sub),
            'renewal_amount' => $this->renewalAmount($sub),
            'currency' => $sub->currency ?: $sub->plan?->currency ?: 'KES',
            'subscription_id' => $sub->id,
            'token_balance' => $this->tokenBalanceFor($org),
            'sale_tokens' => app(BillingPolicy::class)->saleCost(),
            'write_costs' => app(BillingPolicy::class)->current()['write_costs'],
            'modules' => $this->licensedModules($sub),
        ];

        return $this->finishLicense($org, $license);
    }

    /** Drop request-memoized and org-cached license after subscription/payment mutations. */
    public function forgetResolvedLicense(?int $organizationId): void
    {
        if (! $organizationId) {
            return;
        }

        try {
            request()->attributes->remove('organization_license.resolve.'.$organizationId);
        } catch (\Throwable) {
            // no request context
        }

        OrganizationCache::forget($organizationId, 'license.slim.v2');
    }

    /** True when the org must be locked out (no usable active subscription). */
    public function isExpired(?array $license): bool
    {
        if (! $license) {
            return false;
        }

        $status = strtolower((string) ($license['status'] ?? ''));
        if (($license['in_grace_period'] ?? false) === true) {
            return false;
        }
        if ($status === 'scheduled') {
            return false;
        }
        if (in_array($status, ['missing', 'expired', 'cancelled', 'inactive'], true)) {
            return true;
        }

        if (isset($license['days_remaining']) && $license['days_remaining'] < 0) {
            return true;
        }

        if ($status !== '' && ! in_array($status, self::ACTIVE_STATUSES, true)) {
            return true;
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $license
     * @return array<string, mixed>
     */
    protected function stampAccess(array $license): array
    {
        $policy = app(BillingPolicy::class);
        $license['tokens_enabled'] = $policy->tokensEnabled();
        $license['allow_unpaid_login'] = $policy->allowsUnpaidLogin();
        $license['access'] = $this->accessMode($license);

        return $license;
    }

    /** @param  array<string, mixed>  $license
     * @return array<string, mixed>
     */
    protected function finishLicense(Organization $org, array $license): array
    {
        $license['registration_source'] = $org->registration_source ? (string) $org->registration_source : null;
        $license = $this->stampAccess($license);
        $license['payment_only'] = $this->requiresPaymentOnly($license, $org);
        $free = app(FreePlanAccess::class);
        $license['free_plan'] = $free->publicGrant($org);

        // After a trial or paid period ends, the organisation is on Package 1 until they pay again —
        // except Instant trial self-registered orgs, which stay on the payment screen only.
        if ($license['payment_only']) {
            $license['modules'] = [];
            $license['current_package'] = $license['plan_name'] ?? null;
        } elseif ($this->usesPackageOne($license)) {
            $grant = $free->grantFor($free->industryFor($org), $free->stored()[$free->industryFor($org)] ?? []);
            $license['modules'] = array_values($grant['workspace_keys'] ?? []);
            $license['current_package'] = $free->name();
        } else {
            $license['current_package'] = $license['plan_name'] ?? null;
        }

        return $license;
    }

    /**
     * trial = free trial of a payment package — that package's modules only.
     * full = paid monthly or yearly. token = shilling balance.
     * free = no subscription — Package 1 pages only.
     * expired = trial or paid period ended — Package 1 pages only until they pay again.
     */
    public function accessMode(?array $license): string
    {
        if ($license === null) {
            return 'full';
        }

        $status = strtolower((string) ($license['status'] ?? ''));
        if (($license['status'] ?? '') === 'scheduled') {
            return 'expired';
        }

        $onTrial = $status === 'trialing' || ! empty($license['is_trial']);

        if ($onTrial && ! $this->isExpired($license)) {
            return 'trial';
        }

        $calendarPaid = $status !== 'missing'
            && ! $onTrial
            && ! $this->isExpired($license);

        if ($calendarPaid) {
            return 'full';
        }

        if ((int) ($license['token_balance'] ?? 0) > 0 && ($license['tokens_enabled'] ?? true)) {
            return 'token';
        }

        if ($status === 'missing') {
            return 'free';
        }

        if ($this->isExpired($license)) {
            return 'expired';
        }

        return 'full';
    }

    /** Applications on the plan the organisation is paying to keep. */
    public function licensedModules(?PlatformSubscription $subscription): array
    {
        $keys = $subscription?->workspace_keys ?? $subscription?->plan?->workspace_keys ?? [];
        if (! is_array($keys)) {
            return [];
        }

        $modules = [];
        foreach ($keys as $key) {
            $id = strtolower(trim((string) $key));
            if ($id !== '') {
                $modules[] = $id;
            }
        }

        return array_values(array_unique($modules));
    }

    public function tokenBalanceFor(?Organization $org): int
    {
        if (! $org || ! SchemaProbe::hasTable('platform_licence_balances')) {
            return 0;
        }
        if (! SchemaProbe::hasColumn('platform_licence_balances', 'token_balance')) {
            return 0;
        }

        return (int) (PlatformLicenceBalance::query()
            ->where('organization_id', $org->id)
            ->value('token_balance') ?? 0);
    }

    /** Spend tokens for a customer create, update, or delete. A cost of 0 does not touch the balance. */
    public function reserveTokens(int $organizationId, int $amount): bool
    {
        if ($organizationId <= 0) {
            return false;
        }
        if ($amount <= 0) {
            return true;
        }

        $before = (int) (PlatformLicenceBalance::query()
            ->where('organization_id', $organizationId)
            ->value('token_balance') ?? 0);

        $spent = PlatformLicenceBalance::query()
            ->where('organization_id', $organizationId)
            ->where('token_balance', '>=', $amount)
            ->decrement('token_balance', $amount) > 0;

        if ($spent) {
            app(TokenLowBalanceNotifier::class)->afterChange($organizationId, $before, $before - $amount);
        }

        return $spent;
    }

    public function refundTokens(int $organizationId, int $amount): void
    {
        if ($organizationId <= 0 || $amount <= 0) {
            return;
        }

        $before = (int) (PlatformLicenceBalance::query()
            ->where('organization_id', $organizationId)
            ->value('token_balance') ?? 0);

        PlatformLicenceBalance::query()
            ->where('organization_id', $organizationId)
            ->increment('token_balance', $amount);

        app(TokenLowBalanceNotifier::class)->afterChange($organizationId, $before, $before + $amount);
    }

    /** Spend one token for a create, update, or delete. Returns false when the balance is empty. */
    public function reserveToken(int $organizationId): bool
    {
        return $this->reserveTokens($organizationId, 1);
    }

    public function refundToken(int $organizationId): void
    {
        $this->refundTokens($organizationId, 1);
    }

    public function needsPayment(?array $license): bool
    {
        return in_array($this->accessMode($license), ['free', 'expired'], true);
    }

    /** Package 1 when there is no paid or trial package, or after that package ended. */
    public function usesPackageOne(?array $license): bool
    {
        if ($this->requiresPaymentOnly($license)) {
            return false;
        }

        return in_array($this->accessMode($license), ['free', 'expired'], true);
    }

    /**
     * Instant trial (self-registered) orgs must pay after the trial ends —
     * no Package 1 soft landing.
     */
    public function requiresPaymentOnly(?array $license, ?Organization $org = null): bool
    {
        if ($this->accessMode($license) !== 'expired') {
            return false;
        }

        if (array_key_exists('payment_only', $license ?? []) && is_bool($license['payment_only'])) {
            return $license['payment_only'];
        }

        $source = $org?->registration_source
            ?? ($license['registration_source'] ?? null);

        return $source === 'self_registered';
    }

    /**
     * Refuse sign-in and API access when payment is missing or expired
     * and the platform admin turned unpaid login off.
     */
    public function blocksUnpaidAccess(?array $license): bool
    {
        if (! $this->needsPayment($license)) {
            return false;
        }

        return ! app(BillingPolicy::class)->allowsUnpaidLogin();
    }

    /**
     * External POS sells offline and uploads later, so a token balance cannot run that till.
     * A monthly or yearly period (or a trial) can.
     */
    public function externalPosAllowed(?array $license): bool
    {
        return $this->accessMode($license) !== 'token';
    }

    /** Routes Instant trial orgs may call after expiry — payment / session only. */
    public function allowsPaymentOnlyRoute(string $path): bool
    {
        $path = ltrim($path, '/');
        if (str_starts_with($path, 'api/v1/')) {
            $path = substr($path, strlen('api/v1/'));
        }
        $path = trim($path, '/');

        if ($path === '' || str_starts_with($path, 'auth/')) {
            return true;
        }

        foreach ([
            'erp/capabilities',
            'erp/organization/profile',
            'erp/organization/logo',
            'erp/organization/subscription',
            'erp/organization/licence',
            'erp/organization/billing',
            'onboarding-guide/video',
            'notifications',
        ] as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix.'/')) {
                return true;
            }
        }

        return false;
    }

    /** Routes a free or expired organisation may still call. Shop M-Pesa stays separate. */
    public function allowsLimitedRoute(string $path): bool
    {
        if ($this->allowsPaymentOnlyRoute($path)) {
            return true;
        }

        $path = ltrim($path, '/');
        if (str_starts_with($path, 'api/v1/')) {
            $path = substr($path, strlen('api/v1/'));
        }
        $path = trim($path, '/');

        foreach ([
            'products',
            'categories',
            'sub-categories',
            'uoms',
            'customers',
            'suppliers',
            'branches',
        ] as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix.'/')) {
                return true;
            }
        }

        if ($path === 'reports') {
            return true;
        }

        if (preg_match('#^reports/([a-z0-9\-]+)$#', $path, $matches) === 1) {
            return in_array($matches[1], self::LIMITED_SALES_REPORTS, true);
        }

        return false;
    }

    /** @var list<string> */
    public const LIMITED_SALES_REPORTS = [
        'daily-sales',
        'sales-by-product',
        'sales-by-supplier',
        'sales-by-user',
        'sales-by-customer',
        'sales-by-channel',
        'sales-pipeline',
        'vat-collected',
        'category-sales',
        'discount-summary',
        'payment-collection',
        'credit-outstanding',
        'till-sessions',
        'eod-cashier',
        'eod-report',
        'returns',
    ];

    public function assertUsable(?Organization $org, ?User $user = null): void
    {
        if ($user?->is_super_admin) {
            return;
        }

        if ($this->isPlatformOrganization($org)) {
            return;
        }

        $license = $this->resolveForOrganization($org);
        if (! $this->blocksUnpaidAccess($license)) {
            return;
        }

        if ($org) {
            $this->revokeOrganizationSessions($org);
        }

        $missing = ! $license || ($license['status'] ?? '') === 'missing';

        throw new HttpResponseException(response()->json([
            'message' => $missing
                ? 'This organization does not have an active Centrix subscription. Contact your Centrix administrator to activate a plan.'
                : 'This organization’s Centrix licence has expired. Contact your Centrix administrator to renew or extend.',
            'code' => $missing ? 'organization_subscription_required' : 'organization_license_expired',
            'license' => $license,
        ], 403));
    }

    public function revokeOrganizationSessions(Organization $org): void
    {
        $userIds = User::query()
            ->where('organization_id', $org->id)
            ->pluck('id');

        if ($userIds->isEmpty()) {
            return;
        }

        PersonalAccessToken::query()
            ->where('tokenable_type', User::class)
            ->whereIn('tokenable_id', $userIds)
            ->where('name', 'not like', \App\Support\AttendanceAgentToken::NAME_PREFIX.'%')
            ->where('name', 'not like', \App\Support\KraAgentToken::NAME_PREFIX.'%')
            ->delete();
    }

    /** @param  array<string, mixed>  $payload */
    public function createOrUpdateForOrganization(Organization $org, array $payload): PlatformSubscription
    {
        $planId = $payload['plan_id'] ?? null;
        $plan = $planId ? \App\Models\PlatformPlan::query()->find($planId) : null;

        $isTrial = (bool) ($payload['is_trial'] ?? false) || (($payload['status'] ?? '') === 'trialing');
        if ($isTrial && $plan) {
            $organizationIndustry = \App\Services\Erp\IndustryRegistry::industryForProfile(
                (string) $org->deployment_profile,
            );
            $planIndustry = trim((string) ($plan->industry ?: 'commerce'));
            if ($planIndustry !== $organizationIndustry) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'plan_id' => ['Choose a trial package for this organisation’s industry and setup type.'],
                ]);
            }

            $trialProfiles = is_array($plan->trial_profile_keys) ? $plan->trial_profile_keys : [];
            if ($trialProfiles !== [] && ! in_array((string) $org->deployment_profile, $trialProfiles, true)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'plan_id' => ['This package’s free trial is not available for the organisation’s setup type.'],
                ]);
            }
        }

        $status = $payload['status'] ?? ($isTrial ? 'trialing' : 'active');
        $start = $this->normalizePeriodInstant($payload['current_period_start'] ?? now(), false);
        $end = $this->normalizePeriodInstant(
            $payload['current_period_end']
            ?? $payload['trial_ends_at']
            ?? ($isTrial
                    ? now()->addDays((int) ($payload['trial_days'] ?? 14))
                    : $this->periodEndForPlanInterval($start, $plan?->interval)),
            true,
        );

        $fromPlan = $plan ? $this->commercialTermsFromPlan($plan) : [];

        $attrs = [
            'plan_id' => $plan?->id,
            'status' => $status,
            'seat_count' => max(
                (int) ($payload['seat_count'] ?? $fromPlan['seat_count'] ?? 1),
                (int) ($plan?->minimum_seat_count ?? 1),
                strtolower(trim((string) $plan?->name)) === 'shop starter' ? 10 : 1,
            ),
            'current_period_start' => $start,
            'current_period_end' => $end,
            'is_trial' => $isTrial,
            'trial_ends_at' => $isTrial ? $end : null,
            'first_payment_price' => $payload['first_payment_price'] ?? $fromPlan['first_payment_price'] ?? null,
            'renewal_price' => $payload['renewal_price'] ?? $fromPlan['renewal_price'] ?? null,
            'amount' => $payload['amount'] ?? $payload['renewal_price'] ?? $fromPlan['amount'] ?? null,
            'currency' => $payload['currency'] ?? $plan?->currency ?? 'KES',
            'license_basis' => $payload['license_basis'] ?? $plan?->license_basis ?? 'org',
            'workspace_keys' => $payload['workspace_keys'] ?? $plan?->workspace_keys,
            'module_keys' => $payload['module_keys'] ?? $plan?->module_keys,
            'contract_id' => $payload['contract_id'] ?? null,
        ];

        if (Schema::hasColumn('platform_subscriptions', 'billing_cycle')) {
            $attrs['billing_cycle'] = $payload['billing_cycle']
                ?? $fromPlan['billing_cycle']
                ?? $this->billingCycleForInterval($plan?->interval);
        }

        if (array_key_exists('invoice_id', $payload)) {
            $attrs['invoice_id'] = $payload['invoice_id'];
        }
        if (Schema::hasColumn('platform_subscriptions', 'initial_invoice_id')
            && array_key_exists('initial_invoice_id', $payload)
        ) {
            $attrs['initial_invoice_id'] = $payload['initial_invoice_id'];
        }

        $with = ['plan', 'organization', 'invoice'];
        if (Schema::hasColumn('platform_subscriptions', 'initial_invoice_id')) {
            $with[] = 'initialInvoice';
        }

        $subscription = PlatformSubscription::query()->updateOrCreate(
            ['organization_id' => $org->id],
            $attrs,
        )->load($with);

        // Instant trial keeps the setup-type applications already provisioned; the plan
        // only defines commercial terms and the post-trial payment package.
        $applyPlanModules = ($payload['apply_plan_modules'] ?? true) !== false;
        if ($plan && $applyPlanModules) {
            app(PlatformPaybillLicenceService::class)->applyPlanToOrganization($org, $plan);
        }

        $this->forgetResolvedLicense((int) $org->id);

        return $subscription;
    }

    /**
     * Seats and money terms taken from a payment package.
     * Monthly and yearly subscriptions use the package amount as the renewal amount.
     * Yearly one-time uses the package yearly price now and the agreed renewal amount later.
     *
     * @return array{billing_cycle: string, first_payment_price: float, renewal_price: float, amount: float, seat_count: int}
     */
    public function commercialTermsFromPlan(\App\Models\PlatformPlan $plan): array
    {
        $seats = max(
            1,
            (int) ($plan->seat_limit ?? 1),
            (int) ($plan->minimum_seat_count ?? 1),
            strtolower(trim((string) $plan->name)) === 'shop starter' ? 10 : 1,
        );
        $yearly = in_array(strtolower((string) $plan->interval), ['annual', 'yearly'], true);
        if (! $yearly) {
            $amount = (float) ($plan->monthly_price ?? $plan->renewal_price ?? $plan->price ?? 0);

            return [
                'billing_cycle' => 'monthly',
                'first_payment_price' => $amount,
                'renewal_price' => $amount,
                'amount' => $amount,
                'seat_count' => $seats,
            ];
        }

        $yearAmount = (float) ($plan->yearly_price ?? $plan->price ?? 0);
        $mode = strtolower((string) ($plan->yearly_billing ?? 'one_time'));
        if ($mode === 'installments') {
            $amount = (float) ($plan->installment_amount ?? 0);

            return [
                'billing_cycle' => 'yearly',
                'first_payment_price' => $amount,
                'renewal_price' => $amount,
                'amount' => $amount,
                'seat_count' => $seats,
            ];
        }
        if ($mode === 'subscription') {
            return [
                'billing_cycle' => 'yearly',
                'first_payment_price' => $yearAmount,
                'renewal_price' => $yearAmount,
                'amount' => $yearAmount,
                'seat_count' => $seats,
            ];
        }

        $renewal = ($plan->renewal_enabled ?? true)
            ? (float) ($plan->renewal_price ?? $yearAmount)
            : 0.0;

        return [
            'billing_cycle' => 'yearly',
            'first_payment_price' => $yearAmount,
            'renewal_price' => $renewal,
            'amount' => $yearAmount,
            'seat_count' => $seats,
        ];
    }

    public function billingCycle(?PlatformSubscription $subscription): string
    {
        if (! $subscription) {
            return 'monthly';
        }

        $contractInterval = strtolower(trim((string) $subscription->contract?->interval));
        if (in_array($contractInterval, ['monthly', 'annual', 'yearly', 'year'], true)) {
            return in_array($contractInterval, ['annual', 'yearly', 'year'], true) ? 'yearly' : 'monthly';
        }

        $stored = strtolower(trim((string) ($subscription->billing_cycle ?? '')));
        if (in_array($stored, ['yearly', 'monthly'], true)) {
            return $stored;
        }

        return $this->billingCycleForInterval($subscription->plan?->interval);
    }

    public function billingCycleForInterval(?string $interval): string
    {
        $interval = strtolower(trim((string) $interval));

        return in_array($interval, ['annual', 'yearly', 'year'], true) ? 'yearly' : 'monthly';
    }

    public function renewalAmount(?PlatformSubscription $subscription): ?float
    {
        if (! $subscription) {
            return null;
        }

        $plan = $subscription->plan;
        $yearlyMode = strtolower((string) ($plan?->yearly_billing ?? ''));
        if ($yearlyMode === 'one_time' && ($plan?->renewal_enabled ?? true) === false) {
            return null;
        }
        if ($yearlyMode === 'installments') {
            // First year still being paid in installments → charge the installment amount.
            // After the yearly plan price is fully paid → use the org renewal amount.
            if (! $this->installmentYearFullyPaid($subscription)) {
                $amount = (float) ($plan?->installment_amount ?? 0);

                return $amount > 0 ? round($amount, 2) : null;
            }

            $postYear = (float) ($plan?->renewal_price ?? 0);
            if ($postYear > 0) {
                return round($postYear, 2);
            }

            $saved = (float) ($subscription->renewal_price ?? 0);

            return $saved > 0 ? round($saved, 2) : null;
        }

        $saved = (float) ($subscription->renewal_price ?? 0);
        if ($saved > 0) {
            return round($saved, 2);
        }

        if ($this->billingCycle($subscription) !== 'yearly') {
            return null;
        }

        $yearly = (float) ($subscription->plan?->yearly_price ?? 0);

        return $yearly > 0 ? round($yearly, 2) : null;
    }

    public function renewalIntervalMonths(?PlatformSubscription $subscription): int
    {
        if (! $subscription) {
            return 1;
        }

        if (strtolower((string) $subscription->plan?->yearly_billing) === 'installments') {
            if ($this->installmentYearFullyPaid($subscription)) {
                return 12;
            }

            return max(1, (int) ($subscription->plan?->installment_interval_months ?? 1));
        }

        return $this->billingCycle($subscription) === 'yearly' ? 12 : 1;
    }

    /** Total KES expected for a full installment year (published yearly price or amount × count). */
    public function installmentYearTarget(?\App\Models\PlatformPlan $plan): float
    {
        if (! $plan) {
            return 0;
        }

        $yearly = (float) ($plan->yearly_price ?? 0);
        if ($yearly > 0) {
            return round($yearly, 2);
        }

        $interval = max(1, (int) ($plan->installment_interval_months ?? 1));
        $amount = (float) ($plan->installment_amount ?? 0);
        $count = max(1, (int) round(12 / $interval));

        return round($amount * $count, 2);
    }

    /** Sum of applied installment payments toward the current installment year. */
    public function installmentAmountPaidTowardYear(?PlatformSubscription $subscription): float
    {
        if (! $subscription || ! Schema::hasTable('platform_licence_payments')) {
            return 0;
        }

        $since = $subscription->current_period_start
            ? $subscription->current_period_start->copy()->subDays(370)
            : now()->subDays(400);

        return round((float) \App\Models\PlatformLicencePayment::query()
            ->where('organization_id', $subscription->organization_id)
            ->where('product', 'installment')
            ->where('status', 'applied')
            ->where('created_at', '>=', $since)
            ->sum('amount_applied'), 2);
    }

    public function installmentYearFullyPaid(?PlatformSubscription $subscription): bool
    {
        if (! $subscription) {
            return false;
        }

        $plan = $subscription->plan;
        if (strtolower((string) ($plan?->yearly_billing ?? '')) !== 'installments') {
            return false;
        }

        $target = $this->installmentYearTarget($plan);
        if ($target <= 0) {
            return false;
        }

        return ($this->installmentAmountPaidTowardYear($subscription) + 0.01) >= $target;
    }

    /** Next period end from start + plan interval (yearly/annual → +1 calendar year). */
    public function periodEndForPlanInterval(string $start, ?string $interval): string
    {
        $key = strtolower(trim((string) $interval));
        $from = Carbon::parse($start);
        $end = in_array($key, ['annual', 'yearly', 'year'], true)
            ? $from->copy()->addYear()
            : $from->copy()->addDays(30);
        if ($from->format('H:i:s') === '00:00:00') {
            $end = $end->endOfDay();
        }

        return $end->format('Y-m-d H:i:s');
    }

    /**
     * A date-only value lasts the whole calendar day. A value with an hour is exact.
     */
    public function licenceMoment(mixed $value, bool $endOfDayWhenDateOnly = false): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        $text = trim((string) ($value instanceof Carbon ? $value->format('Y-m-d H:i:s') : $value));
        if ($text === '') {
            return null;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $text)) {
            $parsed = Carbon::parse($text);

            return $endOfDayWhenDateOnly ? $parsed->endOfDay() : $parsed->startOfDay();
        }

        return Carbon::parse($text);
    }

    public function normalizePeriodInstant(mixed $value, bool $isEnd): ?string
    {
        $moment = $this->licenceMoment($value, $isEnd);

        return $moment?->format('Y-m-d H:i:s');
    }

    /**
     * Open from the start hour, close at the end hour. Cancelled stays closed.
     *
     * @return array{status: string, starts_at: ?string, expires_at: ?string, seconds_remaining: ?int, days_remaining: ?int, grace_period_days: int, in_grace_period: bool, grace_ends_at: ?string, grace_days_remaining: ?int}
     */
    public function periodWindow(PlatformSubscription $sub, ?Carbon $now = null): array
    {
        $now = ($now ?? now())->copy();
        $expiresAt = $this->licenceMoment($sub->trial_ends_at ?? $sub->current_period_end, true);
        $startsAt = $this->licenceMoment($sub->current_period_start, false);
        $stored = strtolower((string) $sub->status);
        $status = $stored !== '' ? $stored : 'active';
        $graceDays = min(3, max(0, (int) ($sub->plan?->grace_period_days ?? 0)));
        $graceEndsAt = ! $sub->is_trial && $stored !== 'trialing' && $expiresAt && $graceDays > 0
            ? $expiresAt->copy()->addDays($graceDays)
            : null;
        $inGracePeriod = ! $sub->is_trial
            && $stored !== 'trialing'
            && $stored !== 'cancelled'
            && $expiresAt !== null
            && $graceEndsAt !== null
            && $now->greaterThanOrEqualTo($expiresAt)
            && $now->lt($graceEndsAt)
            && in_array($stored, [...self::ACTIVE_STATUSES, 'expired', ''], true);

        if ($stored === 'cancelled') {
            $status = 'expired';
        } elseif ($startsAt && $now->lt($startsAt) && in_array($stored, self::ACTIVE_STATUSES, true)) {
            $status = 'scheduled';
        } elseif ($inGracePeriod) {
            $status = 'past_due';
        } elseif ($expiresAt && $now->greaterThanOrEqualTo($expiresAt) && in_array($stored, [...self::ACTIVE_STATUSES, 'expired', ''], true)) {
            $status = 'expired';
        }

        $seconds = $expiresAt ? (int) $now->diffInSeconds($expiresAt, false) : null;
        $graceSeconds = $inGracePeriod && $graceEndsAt
            ? (int) $now->diffInSeconds($graceEndsAt, false)
            : null;

        return [
            'status' => $status,
            'starts_at' => $startsAt?->toIso8601String(),
            'expires_at' => $expiresAt?->toIso8601String(),
            'seconds_remaining' => $seconds,
            'days_remaining' => $seconds === null ? null : (int) floor($seconds / 86400),
            'grace_period_days' => $graceDays,
            'in_grace_period' => $inGracePeriod,
            'grace_ends_at' => $graceEndsAt?->toIso8601String(),
            'grace_days_remaining' => $graceSeconds === null ? null : (int) ceil($graceSeconds / 86400),
        ];
    }

    /** Status to store when a revoked licence is restored. */
    public function restoredStatus(PlatformSubscription $sub): string
    {
        if ($sub->is_trial) {
            $end = $this->licenceMoment($sub->trial_ends_at ?? $sub->current_period_end, true);

            return ($end && now()->greaterThanOrEqualTo($end)) ? 'expired' : 'trialing';
        }

        $end = $this->licenceMoment($sub->current_period_end ?? $sub->trial_ends_at, true);
        if ($end && now()->greaterThanOrEqualTo($end)) {
            return 'expired';
        }

        return 'active';
    }
}
