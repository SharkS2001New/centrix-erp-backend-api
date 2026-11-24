<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\PlatformInvoice;
use App\Models\PlatformSubscription;
use App\Services\Platform\OrganizationLicenseService;
use Carbon\Carbon;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class PlatformSubscriptionController extends Controller
{
    public function __construct(protected OrganizationLicenseService $licenses) {}

    public function index(Request $request)
    {
        $with = ['organization', 'plan', 'invoice'];
        if (Schema::hasColumn('platform_subscriptions', 'initial_invoice_id')) {
            $with[] = 'initialInvoice';
        }

        $q = PlatformSubscription::query()->with($with)->orderByDesc('id');
        if ($request->filled('status') && $request->status !== 'all') {
            $q->where('status', $request->status);
        }

        return response()->json(['data' => $q->get()]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'organization_id' => 'required|integer|exists:organizations,id',
            'plan_id' => 'nullable|integer|exists:platform_plans,id',
            'status' => 'sometimes|string|max:30',
            'billing_cycle' => 'sometimes|in:monthly,yearly',
            'seat_count' => 'sometimes|integer|min:1',
            'current_period_start' => 'nullable|date',
            'current_period_end' => 'nullable|date',
            'is_trial' => 'sometimes|boolean',
            'trial_days' => 'nullable|integer|min:1',
            'trial_ends_at' => 'nullable|date',
            'first_payment_price' => 'nullable|numeric|min:0',
            'renewal_price' => 'nullable|numeric|min:0',
            'currency' => 'sometimes|string|max:8',
            'license_basis' => 'sometimes|in:org,user',
            'workspace_keys' => 'sometimes|array',
            'module_keys' => 'sometimes|array',
            'contract_id' => 'nullable|integer',
            'invoice_id' => 'nullable|integer|exists:platform_invoices,id',
            'initial_invoice_id' => 'nullable|integer|exists:platform_invoices,id',
        ]);

        $this->assertInvoiceBelongsToOrganization(
            $data['invoice_id'] ?? null,
            (int) $data['organization_id'],
        );
        $this->assertInvoiceBelongsToOrganization(
            $data['initial_invoice_id'] ?? null,
            (int) $data['organization_id'],
        );

        $org = Organization::query()->findOrFail($data['organization_id']);
        $sub = $this->licenses->createOrUpdateForOrganization($org, $data);

        return response()->json([
            'data' => $sub,
            'message' => ! empty($data['is_trial']) || ($data['status'] ?? '') === 'trialing'
                ? 'Free trial started. The organisation opens the modules on that package.'
                : 'Subscription assigned.',
        ], 201);
    }

    public function update(Request $request, PlatformSubscription $platform_subscription)
    {
        $data = $request->validate([
            'plan_id' => 'nullable|integer|exists:platform_plans,id',
            'status' => 'sometimes|string|max:30',
            'billing_cycle' => 'sometimes|in:monthly,yearly',
            'seat_count' => 'sometimes|integer|min:1',
            'current_period_start' => 'nullable|date',
            'current_period_end' => 'nullable|date',
            'is_trial' => 'sometimes|boolean',
            'trial_ends_at' => 'nullable|date',
            'first_payment_price' => 'nullable|numeric|min:0',
            'renewal_price' => 'nullable|numeric|min:0',
            'currency' => 'sometimes|string|max:8',
            'license_basis' => 'sometimes|in:org,user',
            'workspace_keys' => 'sometimes|array',
            'module_keys' => 'sometimes|array',
            'invoice_id' => 'nullable|integer|exists:platform_invoices,id',
            'initial_invoice_id' => 'nullable|integer|exists:platform_invoices,id',
            /** When true with plan_id, copy prices / seats / apps from the new plan. */
            'sync_from_plan' => 'sometimes|boolean',
        ]);

        if (! Schema::hasColumn('platform_subscriptions', 'initial_invoice_id')) {
            unset($data['initial_invoice_id']);
        }

        if (array_key_exists('invoice_id', $data)) {
            $this->assertInvoiceBelongsToOrganization(
                $data['invoice_id'],
                (int) $platform_subscription->organization_id,
            );
        }
        if (array_key_exists('initial_invoice_id', $data)) {
            $this->assertInvoiceBelongsToOrganization(
                $data['initial_invoice_id'],
                (int) $platform_subscription->organization_id,
            );
        }

        $syncFromPlan = ! $request->exists('sync_from_plan') || $request->boolean('sync_from_plan');
        unset($data['sync_from_plan']);
        $data = $this->withPeriodInstants($data);

        $planIdChanging = array_key_exists('plan_id', $data)
            && (int) ($data['plan_id'] ?? 0) !== (int) ($platform_subscription->plan_id ?? 0);

        // Changing package: pull seats and money terms from the new plan unless overridden.
        if ($planIdChanging && $syncFromPlan) {
            $plan = $data['plan_id']
                ? \App\Models\PlatformPlan::query()->find($data['plan_id'])
                : null;
            if ($plan) {
                $terms = $this->licenses->commercialTermsFromPlan($plan);
                $data['first_payment_price'] ??= $terms['first_payment_price'];
                $data['renewal_price'] ??= $terms['renewal_price'];
                $data['amount'] = $data['renewal_price'] ?? $terms['amount'];
                $data['currency'] ??= $plan->currency ?? $platform_subscription->currency;
                $data['license_basis'] ??= $plan->license_basis ?? $platform_subscription->license_basis;
                $data['workspace_keys'] ??= $plan->workspace_keys;
                $data['module_keys'] ??= $plan->module_keys;
                if (! array_key_exists('seat_count', $data)) {
                    $data['seat_count'] = $terms['seat_count'];
                }
                if (\Illuminate\Support\Facades\Schema::hasColumn('platform_subscriptions', 'billing_cycle')) {
                    $data['billing_cycle'] ??= $terms['billing_cycle'];
                }
            }
        }

        $platform_subscription->update($data);
        $fresh = $platform_subscription->fresh();
        $plan = $fresh?->plan;
        if ($plan && ($planIdChanging || array_key_exists('plan_id', $data))) {
            $org = $fresh->organization ?? Organization::query()->find($fresh->organization_id);
            if ($org) {
                app(\App\Services\Platform\PlatformPaybillLicenceService::class)
                    ->applyPlanToOrganization($org, $plan);
            }
        }

        $with = ['organization', 'plan', 'invoice'];
        if (Schema::hasColumn('platform_subscriptions', 'initial_invoice_id')) {
            $with[] = 'initialInvoice';
        }

        return response()->json([
            'data' => $fresh->load($with),
            'message' => $planIdChanging ? 'Subscription package updated.' : 'Subscription updated.',
        ]);
    }

    public function destroy(PlatformSubscription $platform_subscription)
    {
        $platform_subscription->delete();

        return response()->json(['message' => 'Subscription deleted.']);
    }

    public function extend(Request $request, PlatformSubscription $platform_subscription)
    {
        $data = $request->validate([
            'days' => 'nullable|integer|min:1',
            'current_period_end' => 'nullable|date',
            'status' => 'sometimes|string|max:30',
        ]);

        $end = $this->licenses->normalizePeriodInstant(
            $data['current_period_end']
                ?? Carbon::parse($platform_subscription->current_period_end ?? now())
                    ->addDays((int) ($data['days'] ?? 30)),
            true,
        );

        $platform_subscription->update([
            'current_period_end' => $end,
            'trial_ends_at' => $platform_subscription->is_trial ? $end : $platform_subscription->trial_ends_at,
            'status' => $data['status'] ?? (in_array($platform_subscription->status, ['expired', 'past_due', 'cancelled'], true)
                ? 'active'
                : $platform_subscription->status),
        ]);

        $with = ['organization', 'plan', 'invoice'];
        if (Schema::hasColumn('platform_subscriptions', 'initial_invoice_id')) {
            $with[] = 'initialInvoice';
        }

        return response()->json([
            'data' => $platform_subscription->fresh()->load($with),
            'message' => 'Licence extended.',
        ]);
    }

    public function revoke(PlatformSubscription $platform_subscription)
    {
        $platform_subscription->update([
            'status' => 'cancelled',
        ]);

        $org = $platform_subscription->organization;
        if ($org) {
            $this->licenses->revokeOrganizationSessions($org);
        }

        $with = ['organization', 'plan', 'invoice'];
        if (Schema::hasColumn('platform_subscriptions', 'initial_invoice_id')) {
            $with[] = 'initialInvoice';
        }

        return response()->json([
            'data' => $platform_subscription->fresh()->load($with),
            'message' => 'Licence revoked. Organization users have been signed out. You can restore it without assigning a new plan.',
        ]);
    }

    public function unrevoke(PlatformSubscription $platform_subscription)
    {
        if (strtolower((string) $platform_subscription->status) !== 'cancelled') {
            return response()->json([
                'message' => 'This licence is not revoked.',
            ], 422);
        }

        $status = $this->licenses->restoredStatus($platform_subscription);
        $platform_subscription->update(['status' => $status]);

        $with = ['organization', 'plan', 'invoice'];
        if (Schema::hasColumn('platform_subscriptions', 'initial_invoice_id')) {
            $with[] = 'initialInvoice';
        }

        $passed = $status === 'expired';

        return response()->json([
            'data' => $platform_subscription->fresh()->load($with),
            'message' => $passed
                ? 'Licence restored, but the end date and hour have already passed. Set a new end time to open the system.'
                : 'Licence restored. It opens and closes at the saved date and hour.',
        ]);
    }

    public function draftInvoice(PlatformSubscription $platform_subscription)
    {
        $invoice = app(\App\Services\Platform\SubscriptionRenewalReminderService::class)
            ->createDraftRenewalInvoice($platform_subscription);

        return response()->json([
            'message' => 'Renewal invoice drafted.',
            'data' => $invoice->fresh('organization:id,company_code,org_name'),
        ], 201);
    }

    public function forOrganization(Organization $organization)
    {
        $with = ['plan', 'invoice'];
        if (Schema::hasColumn('platform_subscriptions', 'initial_invoice_id')) {
            $with[] = 'initialInvoice';
        }

        $sub = PlatformSubscription::query()
            ->with($with)
            ->where('organization_id', $organization->id)
            ->first();

        return response()->json(['data' => $sub]);
    }

    public function tenantSubscription(Request $request)
    {
        $org = $request->user()?->organization;
        if (! $org) {
            return response()->json(['data' => null]);
        }

        $with = ['plan', 'invoice'];
        if (Schema::hasColumn('platform_subscriptions', 'initial_invoice_id')) {
            $with[] = 'initialInvoice';
        }

        $sub = PlatformSubscription::query()
            ->with($with)
            ->where('organization_id', $org->id)
            ->first();

        return response()->json(['data' => $sub]);
    }

    /** @param  array<string, mixed>  $data */
    protected function withPeriodInstants(array $data): array
    {
        if (array_key_exists('current_period_start', $data)) {
            $data['current_period_start'] = $this->licenses->normalizePeriodInstant($data['current_period_start'], false);
        }
        if (array_key_exists('current_period_end', $data)) {
            $data['current_period_end'] = $this->licenses->normalizePeriodInstant($data['current_period_end'], true);
        }
        if (array_key_exists('trial_ends_at', $data)) {
            $data['trial_ends_at'] = $this->licenses->normalizePeriodInstant($data['trial_ends_at'], true);
        }

        return $data;
    }

    protected function assertInvoiceBelongsToOrganization(?int $invoiceId, int $organizationId): void
    {
        if ($invoiceId === null) {
            return;
        }

        $invoice = PlatformInvoice::query()->find($invoiceId);
        if (! $invoice || (int) $invoice->organization_id !== $organizationId) {
            throw new HttpResponseException(response()->json([
                'message' => 'Invoice must belong to the same organization as the subscription.',
            ], 422));
        }
    }
}
