<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\PlatformPlan;
use App\Services\Platform\PackageFeatureCatalog;
use App\Services\Platform\PlatformPaybillLicenceService;
use App\Services\Platform\PublicFreeSignupService;
use App\Services\Platform\SelfServePlanComposer;
use App\Services\Erp\IndustryRegistry;
use App\Services\Erp\SetupProfileMenuService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class PlatformPlanController extends Controller
{
    public function index()
    {
        $query = PlatformPlan::query();
        if (Schema::hasColumn('platform_plans', 'sort_order')) {
            $query->orderBy('sort_order')->orderBy('name');
        } else {
            $query->orderBy('name');
        }

        return response()->json([
            'data' => $query->get(),
            'catalog' => app(PackageFeatureCatalog::class)->all(),
            'setup_types' => app(PublicFreeSignupService::class)->setupTypeOptions(),
        ]);
    }

    public function reorder(Request $request)
    {
        $data = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer|distinct',
        ]);
        if (! Schema::hasColumn('platform_plans', 'sort_order')) {
            return response()->json(['message' => 'Plan order is not available yet.'], 422);
        }

        $ids = array_values(array_map('intval', $data['ids']));
        $found = PlatformPlan::query()->whereIn('id', $ids)->pluck('id');
        if ($found->count() !== count($ids)) {
            return response()->json(['message' => 'One of those plans was not found.'], 422);
        }

        foreach ($ids as $index => $id) {
            PlatformPlan::query()->whereKey($id)->update(['sort_order' => $index + 1]);
        }

        return response()->json(['message' => 'Card order saved.']);
    }

    public function compose(Request $request, SelfServePlanComposer $composer)
    {
        $data = $request->validate([
            'description' => 'required|string|min:'.SelfServePlanComposer::MIN_BRIEF_CHARS.'|max:4000',
            'industry' => 'sometimes|in:commerce,hospitality,spa,driving',
            'points' => 'required|integer|min:'.SelfServePlanComposer::MIN_POINTS.'|max:'.SelfServePlanComposer::MAX_POINTS,
        ]);

        $created = $composer->createFromWords($data['description'], $data['industry'] ?? null, (int) $data['points']);

        return response()->json([
            'data' => $created['plan'],
            'summary' => $created['summary'],
            'message' => 'Centrix AI created this plan.',
        ], 201);
    }

    public function composeUpdate(Request $request, PlatformPlan $platform_plan, SelfServePlanComposer $composer)
    {
        $data = $request->validate([
            'description' => 'required|string|min:8|max:4000',
            'industry' => 'sometimes|in:commerce,hospitality,spa,driving',
            'points' => 'required|integer|min:'.SelfServePlanComposer::MIN_POINTS.'|max:'.SelfServePlanComposer::MAX_POINTS,
        ]);

        $updated = $composer->revisePlan(
            $platform_plan,
            $data['description'],
            $data['industry'] ?? null,
            (int) $data['points'],
        );

        return response()->json([
            'data' => $updated['plan'],
            'summary' => $updated['summary'],
            'message' => 'Centrix AI updated this plan.',
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $plan = PlatformPlan::query()->create($data);
        PlatformPlan::placeAtEnd($plan);
        $this->keepOneRecommended($plan->fresh());

        return response()->json(['data' => $plan->fresh(), 'message' => 'Plan created.'], 201);
    }

    public function show(PlatformPlan $platform_plan)
    {
        return response()->json(['data' => $platform_plan]);
    }

    public function update(Request $request, PlatformPlan $platform_plan)
    {
        $data = $this->validated(
            $request,
            false,
            (string) ($platform_plan->industry ?: 'commerce'),
            $platform_plan->trial_profile_keys,
            $platform_plan->setup_profile_keys,
            (int) ($platform_plan->minimum_seat_count ?? 1),
            (bool) ($platform_plan->renewal_enabled ?? true),
            $platform_plan->renewal_price !== null ? (float) $platform_plan->renewal_price : null,
        );
        $platform_plan->update($data);
        $fresh = $platform_plan->fresh();
        $this->keepOneRecommended($fresh);
        if (array_key_exists('workspace_keys', $data) || array_key_exists('feature_keys', $data)) {
            app(PlatformPaybillLicenceService::class)->syncPlanSubscribers($fresh);
        }

        return response()->json(['data' => $fresh->fresh(), 'message' => 'Plan updated.']);
    }

    public function destroy(PlatformPlan $platform_plan)
    {
        $platform_plan->delete();

        return response()->json(['message' => 'Plan deleted.']);
    }

    protected function keepOneRecommended(PlatformPlan $plan): void
    {
        if (! $plan->is_recommended || ! \Illuminate\Support\Facades\Schema::hasColumn('platform_plans', 'is_recommended')) {
            return;
        }

        PlatformPlan::query()
            ->where('id', '!=', $plan->id)
            ->where('industry', $plan->industry)
            ->where('interval', $plan->interval)
            ->update(['is_recommended' => false]);
    }

    protected function validated(
        Request $request,
        bool $creating = true,
        ?string $currentIndustry = null,
        ?array $currentTrialProfiles = null,
        ?array $currentSetupProfiles = null,
        ?int $currentMinimumSeats = null,
        ?bool $currentRenewalEnabled = null,
        ?float $currentRenewalPrice = null,
    ): array
    {
        $data = $request->validate([
            'name' => ($creating ? 'required' : 'sometimes').'|string|max:200',
            'code' => 'nullable|string|max:50',
            'industry' => 'sometimes|in:commerce,hospitality,spa,driving',
            'description' => 'nullable|string',
            'interval' => 'sometimes|in:monthly,annual',
            'yearly_billing' => 'nullable|in:one_time,subscription,installments',
            'license_basis' => 'sometimes|in:org,user',
            'price' => 'sometimes|numeric|min:0',
            'first_payment_price' => 'nullable|numeric|min:0',
            'renewal_price' => 'nullable|numeric|min:0',
            'renewal_enabled' => 'sometimes|boolean',
            'grace_period_days' => 'sometimes|integer|between:0,3',
            'installment_interval_months' => 'nullable|integer|in:1,2,3,4,6,12',
            'installment_amount' => 'nullable|numeric|min:0',
            'monthly_price' => 'nullable|numeric|min:0',
            'yearly_price' => 'nullable|numeric|min:0',
            'token_pack_price' => 'nullable|numeric|min:0',
            'token_pack_days' => 'nullable|integer|min:1',
            'currency' => 'sometimes|string|max:8',
            'seat_limit' => 'nullable|integer|min:1',
            'minimum_seat_count' => 'sometimes|integer|min:1',
            'trial_profile_keys' => 'sometimes|array',
            'trial_profile_keys.*' => 'string|max:80',
            'setup_profile_keys' => 'sometimes|array',
            'setup_profile_keys.*' => 'string|max:80',
            'workspace_keys' => 'sometimes|array',
            'module_keys' => 'sometimes|array',
            'section_keys' => 'sometimes|array',
            'section_keys.*' => 'string|max:40',
            'feature_keys' => 'sometimes|array',
            'feature_details' => 'sometimes|array',
            'feature_details.*.label' => 'required_with:feature_details|string|max:120',
            'feature_details.*.detail' => 'nullable|string|max:500',
            'self_serve' => 'sometimes|boolean',
            'is_active' => 'sometimes|boolean',
            'is_recommended' => 'sometimes|boolean',
            'cta_action' => 'sometimes|in:buy_now,start_now,view_details,contact_sales',
            'cta_label' => 'nullable|string|max:48',
            'auto_invoice_template_id' => 'nullable|integer',
        ]);

        if ($creating && empty($data['industry'])) {
            $data['industry'] = 'commerce';
        }

        $industry = (string) ($data['industry'] ?? $currentIndustry ?? '');
        if (array_key_exists('trial_profile_keys', $data) || $currentTrialProfiles !== null) {
            $validProfiles = app(SetupProfileMenuService::class)->profileKeys();
            $trialProfiles = array_values(array_unique(array_map(
                static fn ($key) => trim((string) $key),
                $data['trial_profile_keys'] ?? $currentTrialProfiles ?? [],
            )));
            foreach ($trialProfiles as $profileKey) {
                if (! in_array($profileKey, $validProfiles, true)
                    || IndustryRegistry::industryForProfile($profileKey) !== $industry
                ) {
                    throw ValidationException::withMessages([
                        'trial_profile_keys' => ['Choose setup types that belong to this plan’s industry.'],
                    ]);
                }
            }
            if (array_key_exists('trial_profile_keys', $data)) {
                $data['trial_profile_keys'] = $trialProfiles;
            }
        }

        if (array_key_exists('setup_profile_keys', $data) || $currentSetupProfiles !== null) {
            $availableProfiles = collect(app(PublicFreeSignupService::class)->setupTypeOptions())
                ->keyBy('id');
            $setupProfiles = array_values(array_unique(array_map(
                static fn ($key) => trim((string) $key),
                $data['setup_profile_keys'] ?? $currentSetupProfiles ?? [],
            )));
            foreach ($setupProfiles as $profileKey) {
                if (! $availableProfiles->has($profileKey)
                    || $availableProfiles->get($profileKey)['industry'] !== $industry
                ) {
                    throw ValidationException::withMessages([
                        'setup_profile_keys' => ['Choose setup types available for this plan’s industry.'],
                    ]);
                }
            }
            if (array_key_exists('setup_profile_keys', $data)) {
                $data['setup_profile_keys'] = $setupProfiles;
            }
        }

        $allowedSetupProfiles = $data['setup_profile_keys'] ?? $currentSetupProfiles ?? [];
        $allowedTrialProfiles = $data['trial_profile_keys'] ?? $currentTrialProfiles ?? [];
        if (
            $allowedSetupProfiles !== []
            && $allowedTrialProfiles !== []
            && array_intersect($allowedSetupProfiles, $allowedTrialProfiles) === []
        ) {
            throw ValidationException::withMessages([
                'setup_profile_keys' => ['At least one package setup type must also be allowed for the free trial.'],
            ]);
        }

        if ($industry !== '' && array_key_exists('workspace_keys', $data) && ! array_key_exists('feature_keys', $data)) {
            $allowed = array_flip(config('erp_industries.definitions.'.$industry.'.permission_application_ids', []));
            $data['workspace_keys'] = array_values(array_filter(
                is_array($data['workspace_keys']) ? $data['workspace_keys'] : [],
                fn ($id) => isset($allowed[strtolower(trim((string) $id))]),
            ));
        }
        if ($industry !== '' && $industry !== 'commerce' && ! array_key_exists('feature_keys', $data)) {
            $data['section_keys'] = [];
        }

        if ($industry !== '' && array_key_exists('feature_keys', $data) && Schema::hasColumn('platform_plans', 'feature_keys')) {
            $catalog = app(PackageFeatureCatalog::class);
            $workspaces = array_key_exists('workspace_keys', $data)
                ? (array) $data['workspace_keys']
                : [];
            $data['feature_keys'] = $catalog->normalize(
                $industry,
                $workspaces,
                is_array($data['feature_keys']) ? $data['feature_keys'] : [],
            );
            $data['workspace_keys'] = array_keys($data['feature_keys']);
            $sections = $catalog->backofficeSections($data['feature_keys']);
            if ($sections !== null) {
                $data['section_keys'] = $sections;
            }
        }

        $interval = strtolower((string) ($data['interval'] ?? ''));
        $planName = strtolower(trim((string) ($data['name'] ?? '')));
        $minimumSeats = max(
            1,
            (int) ($data['minimum_seat_count'] ?? $currentMinimumSeats ?? 1),
            $planName === 'shop starter' ? 10 : 1,
        );
        if (array_key_exists('minimum_seat_count', $data) || $creating || $planName === 'shop starter') {
            $data['minimum_seat_count'] = $minimumSeats;
        }
        if (array_key_exists('seat_limit', $data) && $data['seat_limit'] !== null) {
            $data['seat_limit'] = max($minimumSeats, (int) $data['seat_limit']);
        }

        if ($interval === 'monthly') {
            $data['yearly_billing'] = null;
            $data['installment_interval_months'] = null;
            $data['installment_amount'] = null;
        } elseif (in_array($interval, ['annual', 'yearly'], true)) {
            $mode = strtolower((string) ($data['yearly_billing'] ?? 'one_time'));
            $data['yearly_billing'] = in_array($mode, ['subscription', 'installments'], true)
                ? $mode
                : 'one_time';
            if ($data['yearly_billing'] === 'subscription' && array_key_exists('yearly_price', $data)) {
                $data['renewal_price'] = $data['yearly_price'];
                $data['first_payment_price'] = $data['yearly_price'];
                $data['renewal_enabled'] = true;
                $data['installment_interval_months'] = null;
                $data['installment_amount'] = null;
            } elseif ($data['yearly_billing'] === 'installments') {
                $months = (int) ($data['installment_interval_months'] ?? 0);
                $installmentAmount = (float) ($data['installment_amount'] ?? 0);
                if ($months < 1 || $installmentAmount <= 0) {
                    throw ValidationException::withMessages([
                        'installment_amount' => ['Set a positive installment amount and a valid installment interval.'],
                    ]);
                }
                if (array_key_exists('renewal_price', $data)
                    && $data['renewal_price'] !== null
                    && (float) $data['renewal_price'] <= 0
                ) {
                    throw ValidationException::withMessages([
                        'renewal_price' => ['Set a positive annual renewal price for installment plans.'],
                    ]);
                }
                $yearlyAmount = round($installmentAmount * (12 / $months), 2);
                $data['yearly_price'] = $yearlyAmount;
                $data['price'] = $yearlyAmount;
                $data['first_payment_price'] = $installmentAmount;
                $data['renewal_price'] = array_key_exists('renewal_price', $data)
                    && $data['renewal_price'] !== null
                    ? (float) $data['renewal_price']
                    : ($currentRenewalPrice ?? $yearlyAmount);
                $data['renewal_enabled'] = true;
            } else {
                $data['installment_interval_months'] = null;
                $data['installment_amount'] = null;
                $data['renewal_enabled'] = (bool) ($data['renewal_enabled'] ?? $currentRenewalEnabled ?? true);
                if (! $data['renewal_enabled']) {
                    $data['renewal_price'] = 0;
                }
            }
        }

        return $data;
    }
}
