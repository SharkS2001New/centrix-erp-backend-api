<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\User;
use App\Services\Auth\PasswordExpiryService;
use App\Services\Platform\FreePlanAccess;
use App\Services\Platform\OrganizationLicenseService;
use App\Services\Auth\UserPermissionService;
use App\Services\Cache\OrganizationCache;
use App\Services\Erp\ErpContext;
use App\Services\Erp\WorkspaceResolver;
use App\Services\Mobile\ManagerAppModuleAccessService;
use App\Services\Mobile\MobileAppModuleAccessService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class ErpCapabilitiesController extends Controller
{
    public function __construct(protected ErpContext $erp) {}

    /** GET /api/v1/erp/capabilities — what this tenant can use */
    public function show(Request $request)
    {
        return response()->json($this->resolveForRequest($request));
    }

    /**
     * GET /api/v1/erp/capabilities/version — cheap poll so role/permission demotions
     * refresh the client without waiting on the full capabilities TTL.
     */
    public function version(Request $request)
    {
        $user = $request->user();
        $orgId = (int) ($user?->organization_id ?? 0);

        return response()->json([
            'capabilities_version' => $orgId > 0
                ? OrganizationCache::capabilitiesVersion($orgId)
                : 1,
            'role_id' => $user?->role_id ? (int) $user->role_id : null,
            'is_admin' => (bool) ($user?->is_admin),
        ]);
    }

    /** @return array<string, mixed> */
    public function resolveForRequest(Request $request): array
    {
        $user = $request->user();
        $orgId = (int) ($user?->organization_id ?? 0);
        $isCentrixAsMobile = $this->requestLoginChannel($request) === 'centrix_as_mobile';

        if ($orgId <= 0) {
            return $this->slimCapabilitiesForChannel(
                $request,
                $this->applyRuntimeCapabilityFlags(
                    $request,
                    $this->buildCapabilitiesPayload($request, $isCentrixAsMobile),
                ),
            );
        }

        // Warm hits skip PermissionMatrixService entirely. Registry mtime is part of
        // capabilitiesUserKey, so deploys miss once and buildCapabilitiesPayload →
        // ensureCached() heals Administrator / HR grants without a per-request sweep.
        // CentrixAsMobile omits web-only permission/navigation data, so keep its cache
        // entry separate from the full backoffice capability payload.
        $cacheKey = OrganizationCache::capabilitiesUserKey($orgId, (int) $user->id);
        if ($isCentrixAsMobile) {
            $cacheKey .= ':centrix_as_mobile';
        }
        $payload = OrganizationCache::remember(
            $orgId,
            $cacheKey,
            (int) config('cache.organization_ttl', 3600),
            fn () => $this->buildCapabilitiesPayload($request, $isCentrixAsMobile),
        );

        return $this->slimCapabilitiesForChannel(
            $request,
            $this->applyRuntimeCapabilityFlags($request, $payload),
        );
    }

    /** @return array<string, mixed> */
    public function resolveForUser(User $user, ?string $loginChannel = null): array
    {
        $request = Request::create('/api/v1/erp/capabilities', 'GET');
        $request->setUserResolver(fn () => $user);
        if (is_string($loginChannel) && $loginChannel !== '') {
            $request->attributes->set('login_channel', strtolower(trim($loginChannel)));
        }

        return $this->resolveForRequest($request);
    }

    /** GET /api/v1/erp/profiles — deployment profile definitions (for admin UI) */
    public function profiles()
    {
        $payload = Cache::remember('erp:profiles:v1', 86400, fn () => [
            'profiles' => config('erp.profiles'),
            'modules' => config('erp.modules'),
        ]);

        return response()->json($payload);
    }

    /** @return array<string, mixed> */
    protected function buildCapabilitiesPayload(Request $request, bool $isCentrixAsMobile = false): array
    {
        // Full matrix ensure once per registry version (not on every cold user rebuild).
        \App\Services\Erp\PermissionMatrixService::ensureCached();

        $gate = $this->erp->gateForUser($request->user());
        $user = $request->user();
        $permissionMap = $user
            ? app(UserPermissionService::class)->permissionMapForUser($user, $gate)
            : [];

        $platformAdmin = $user?->is_super_admin
            ? \App\Services\Platform\PlatformAdminPermissions::describeForUser($user)
            : null;

        $payload = array_merge($gate->toArray($user), [
            'is_super_admin' => (bool) $user?->is_super_admin,
            'is_admin' => (bool) $user?->is_admin,
            'role_name' => $user?->role?->role_name,
            'access_scope' => $user?->access_scope ?? 'org',
            'branch_id' => $user?->branch_id,
            'platform_admin' => $platformAdmin,
            'platform_permissions' => $platformAdmin['areas'] ?? [],
            'platform_full_access' => (bool) ($platformAdmin['full_access'] ?? false),
            'platform_two_factor_required' => (bool) $user?->is_super_admin
                && (bool) config('erp.platform_require_two_factor', true)
                && ! (bool) ($platformAdmin['two_factor_enabled'] ?? false),
            'permissions' => $permissionMap,
            'allow_org_provisioning' => ! $isCentrixAsMobile
                && (bool) $user?->is_super_admin
                && config('erp.allow_org_provisioning'),
        ]);

        if (! $isCentrixAsMobile) {
            $payload['assigned_permissions'] = $user
                ? app(UserPermissionService::class)->navigationPermissionMapForUser($user, $gate)
                : [];
            $payload['approval_permissions'] = $user
                ? app(UserPermissionService::class)->approvalCapabilitiesForUser($user)
                : [];
            $payload['workspaces'] = app(WorkspaceResolver::class)->availableForUser(
                $user,
                $gate,
                $permissionMap,
            );
        }

        return $payload;
    }

    /** @param  array<string, mixed>  $payload */
    protected function applyRuntimeCapabilityFlags(Request $request, array $payload): array
    {
        $user = $request->user();
        if (! $user) {
            return $payload;
        }

        $gate = $this->erp->gateForUser($user);
        $org = $gate->organization();
        $payload['business_category'] = $org?->business_category ?? 'other';
        $payload['product_catalogue_mode'] = app(\App\Services\Catalog\ProductStyleCatalogueService::class)
            ->modeForOrganization($org);

        // Lightweight fields that may change without busting the org capabilities cache.
        // Permissions stay on the cached payload — role/module changes call invalidateCapabilities().
        $payload['centrix_version'] = \App\Support\CentrixVersion::current();
        $payload['centrix_version_label'] = \App\Support\CentrixVersion::label();
        $payload['is_super_admin'] = (bool) $user->is_super_admin;
        $payload['is_admin'] = (bool) $user->is_admin;
        $payload['access_scope'] = $user->access_scope ?? 'org';
        $payload['branch_id'] = $user->branch_id;
        if ($user->is_super_admin) {
            $platformAdmin = \App\Services\Platform\PlatformAdminPermissions::describeForUser($user);
            $payload['platform_admin'] = $platformAdmin;
            $payload['platform_permissions'] = $platformAdmin['areas'];
            $payload['platform_full_access'] = $platformAdmin['full_access'];
            $payload['platform_two_factor_required'] = (bool) config('erp.platform_require_two_factor', true)
                && ! $platformAdmin['two_factor_enabled'];
        } else {
            $payload['platform_admin'] = null;
            $payload['platform_permissions'] = [];
            $payload['platform_full_access'] = false;
            $payload['platform_two_factor_required'] = false;
        }
        $payload['hospitality_outlet_id'] = $user->hospitality_outlet_id
            ? (int) $user->hospitality_outlet_id
            : null;
        $payload['allow_org_provisioning'] = (bool) $user->is_super_admin
            && config('erp.allow_org_provisioning');
        $payload['password_expiry'] = app(PasswordExpiryService::class)->statusForUser($user, $org);
        $licenses = app(OrganizationLicenseService::class);
        $license = $licenses->resolveForOrganization($org);
        $payload['license'] = is_array($license) && $org
            ? $licenses->withPaymentUi($org, $license)
            : $license;
        if (
            $org
            && ! $user->is_super_admin
            && app(\App\Services\Platform\OrganizationLicenseService::class)->usesPackageOne($payload['license'] ?? null)
        ) {
            $payload = app(FreePlanAccess::class)->maskCapabilities($org, $payload);
        }

        $loginChannel = $this->requestLoginChannel($request);
        $isMobileChannel = in_array(
            $loginChannel,
            ['mobile', 'centrix_as_mobile', 'manager'],
            true,
        );

        $payload['platform_mpesa_stk_enabled'] = $gate->mpesaStkPlatformEnabled();
        $payload['platform_equity_bank_enabled'] = $gate->equityBankPlatformEnabled();
        $payload['platform_kra_integration_enabled'] = $gate->kraIntegrationPlatformEnabled();
        $payload['platform_ai_enabled'] = $gate->aiPlatformEnabled();
        if (! $isMobileChannel) {
            $payload['platform_advanced_data_import_enabled'] = $gate->advancedDataImportPlatformEnabled();
            $payload['advanced_data_import_pages'] = $gate->advancedDataImportPagesEnabled();
        } else {
            $payload['platform_advanced_data_import_enabled'] = false;
            $payload['advanced_data_import_pages'] = [];
        }

        if (isset($payload['module_settings']) && is_array($payload['module_settings'])) {
            $payload['module_settings'] = $gate->maskPlatformDisabledModuleSettings($payload['module_settings']);
        }

        // Workspaces are user + config + industry dependent — always recompute so
        // Hotel POS / Hotel Backoffice labels and industry filters are not stuck in cache.
        // Reuse the cached permission map when present (avoids a second full map build).
        if (! $user->is_super_admin && $loginChannel !== 'centrix_as_mobile') {
            $permissionMap = is_array($payload['permissions'] ?? null)
                ? $payload['permissions']
                : null;
            $payload['workspaces'] = app(WorkspaceResolver::class)->availableForUser(
                $user,
                $gate,
                $permissionMap,
            );
        }

        if ($org) {
            $payload['capabilities_version'] = OrganizationCache::capabilitiesVersion((int) $org->id);
            // Do not refresh + rebuild gate->toArray() on every request — that re-queries
            // system settings, catalog metadata, workflows, etc. Org setting updates already
            // invalidate the capabilities cache via OrganizationObserver.
        }

        $payload['mobile_app'] = app(MobileAppModuleAccessService::class)
            ->capabilitiesForUser($user, $gate);

        if ($loginChannel === 'manager' || ! $isMobileChannel) {
            $payload['manager_app'] = app(ManagerAppModuleAccessService::class)
                ->capabilitiesForUser($user, $gate);
        }

        return $payload;
    }

    protected function requestLoginChannel(Request $request): string
    {
        $fromAttribute = strtolower(trim((string) $request->attributes->get('login_channel', '')));
        if ($fromAttribute !== '') {
            return $fromAttribute;
        }

        $token = $request->user()?->currentAccessToken();

        return strtolower((string) ($token?->login_channel ?? ''));
    }

    /** @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function slimCapabilitiesForChannel(Request $request, array $payload): array
    {
        $channel = $this->requestLoginChannel($request);
        if ($channel === 'centrix_as_mobile') {
            // Keep the full ERP feature and permission maps required by the mobile ERP
            // UI, but omit navigation and companion-app data it never consumes.
            unset(
                $payload['workspaces'],
                $payload['assigned_permissions'],
                $payload['approval_permissions'],
                $payload['manager_app'],
                $payload['workflows'],
                $payload['allow_org_provisioning'],
                $payload['whatsapp_orders'],
                $payload['channels'],
                $payload['platform_whatsapp_enabled'],
                $payload['platform_tab_workspace_enabled'],
                $payload['platform_advanced_data_import_enabled'],
                $payload['advanced_data_import_pages'],
                $payload['ai_assistant'],
            );

            return $payload;
        }

        if (! in_array($channel, ['mobile', 'manager'], true)) {
            return $payload;
        }

        // Shared strip for both mobile apps — omit heavy backoffice-only blobs.
        unset(
            $payload['workspaces'],
            $payload['allow_org_provisioning'],
            $payload['whatsapp_orders'],
            $payload['platform_tab_workspace_enabled'],
            $payload['workflows'],
            $payload['assigned_permissions'],
            $payload['channels'],
            $payload['allowed_login_channels'],
            $payload['platform_whatsapp_enabled'],
            $payload['industry'],
            $payload['industry_label'],
        );

        if ($channel === 'mobile') {
            // Field sales app: drop manager + org module maps + AI assistant (ERP/web only today).
            unset(
                $payload['manager_app'],
                $payload['modules'],
                $payload['deployment_profile'],
                $payload['profile_label'],
                $payload['ai_assistant'],
            );
        } else {
            // Manager app: keep a slim AI assistant flag so Centrix Assistant can gate in-app.
            $ai = is_array($payload['ai_assistant'] ?? null) ? $payload['ai_assistant'] : [];
            $payload['ai_assistant'] = [
                'enabled' => (bool) ($ai['enabled'] ?? false),
                'available' => (bool) ($ai['available'] ?? false),
                'talk_enabled' => ($ai['talk_enabled'] ?? false) === true,
                'talk_voice' => \App\Services\Ai\AiSettingsResolver::talkVoice(),
            ];
        }
        if (isset($payload['module_settings']) && is_array($payload['module_settings'])) {
            if ($channel === 'mobile') {
                // Sales + distribution power mobile sales/driver; inventory/security for stock & session.
                $keep = ['sales', 'distribution', 'inventory', 'general', 'security', 'notifications'];
                $payload['module_settings'] = array_intersect_key(
                    $payload['module_settings'],
                    array_flip($keep),
                );
            }
            // Manager keeps full module_settings for org-aware dashboards and reports.
        }

        if (isset($payload['permissions']) && is_array($payload['permissions'])) {
            if ($channel === 'mobile') {
                $filtered = array_filter(
                    $payload['permissions'],
                    static function ($granted, $code) {
                        if (! $granted) {
                            return false;
                        }
                        $code = (string) $code;

                        // Mobile app gates on mobile_* codes (+ sales.discounts.give for auto-approve).
                        return str_starts_with($code, 'mobile')
                            || $code === 'sales.discounts.give'
                            || str_starts_with($code, 'approvals.')
                            || str_starts_with($code, 'discount');
                    },
                    ARRAY_FILTER_USE_BOTH,
                );
                // Keep JSON object `{}` (not `[]`) so mobile clients parse permissions as a map.
                $payload['permissions'] = $filtered === [] ? new \stdClass : $filtered;
            } else {
                // Manager: keep granted permissions only (reports / POS / admin codes).
                $filtered = array_filter(
                    $payload['permissions'],
                    static fn ($granted) => (bool) $granted,
                );
                $payload['permissions'] = $filtered === [] ? new \stdClass : $filtered;
            }
        }

        if (isset($payload['approval_permissions']) && is_array($payload['approval_permissions'])) {
            $filteredApprovals = array_filter(
                $payload['approval_permissions'],
                static fn ($granted) => (bool) $granted,
            );
            $payload['approval_permissions'] = $filteredApprovals === []
                ? new \stdClass
                : $filteredApprovals;
        }

        return $payload;
    }
}
