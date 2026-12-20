<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\ProvisioningTemplate;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use App\Services\Erp\WorkspaceSessionLabel;
use App\Services\OrganizationDeprovisioningService;
use App\Services\Organization\OrganizationCompanyCodeService;
use App\Services\OrganizationPlatformConfigService;
use App\Services\OrganizationProvisioningService;
use App\Services\Auth\PasswordPolicy;
use App\Services\Auth\UserLoginChannelPolicy;
use App\Services\Auth\UserLoginService;
use App\Services\Auth\UserDeletionService;
use App\Services\Auth\UsernameValidator;
use App\Services\Erp\ModuleRegistry;
use App\Services\Erp\ApplicationProvisioner;
use App\Services\Erp\IndustryRegistry;
use App\Services\Erp\SetupProfileMenuService;
use App\Services\Erp\CapabilityGate;
use App\Services\Ai\AiSettingsResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use App\Services\Erp\OrderWorkflowService;
use App\Services\Auth\RoleTemplateService;
use App\Services\Platform\OrganizationLicenseService;
use App\Services\Platform\PlatformDemoDataService;

class OrganizationProvisionController extends Controller
{
    public function __construct(
        protected OrganizationProvisioningService $provisioning,
        protected OrganizationPlatformConfigService $platformConfig,
        protected ApplicationProvisioner $applications,
        protected OrganizationDeprovisioningService $deprovisioning,
        protected OrganizationCompanyCodeService $companyCodes,
        protected RoleTemplateService $roleTemplates,
    ) {}

    /** GET /api/v1/admin/organizations — list tenants (super admin only) */
    public function index()
    {
        $platformCode = config('erp.platform_company_code', 'PLATFORM');
        $organizations = Organization::query()
            ->where('company_code', '!=', $platformCode)
            ->orderBy('org_name')
            ->get(['id', 'company_code', 'org_name', 'org_email', 'business_type', 'business_category', 'product_catalogue_mode', 'deployment_profile', 'registration_source', 'is_active', 'is_live', 'billing_cycle_preference', 'created_at', 'enabled_modules']);
        $setupLabels = collect(app(SetupProfileMenuService::class)->all())->keyBy('key');

        $data = $organizations->map(function (Organization $org) use ($setupLabels) {
            $gate = app(\App\Services\Erp\CapabilityGate::class)->forOrganization($org);
            // Only the admin flag is needed per row. allModules() evaluated enabled() for
            // every ModuleRegistry key per org (~34 module decisions) just to read ['admin'].
            // enabled('admin') is exactly allModules()['admin'] (allModules builds
            // out[key] = enabled(key), and 'admin' is always a registry key), so this returns
            // the identical boolean while doing one module evaluation per org instead of all.
            $administrationEnabled = $gate->enabled('admin');
            $industry = IndustryRegistry::summaryForOrganization($org->deployment_profile);

            return array_merge($org->only([
                'id', 'company_code', 'org_name', 'org_email', 'business_type', 'business_category', 'product_catalogue_mode', 'deployment_profile', 'registration_source', 'is_active', 'is_live', 'billing_cycle_preference', 'created_at',
            ]), [
                'industry' => $industry['id'],
                'industry_label' => $industry['label'],
                'deployment_profile_label' => data_get($setupLabels->get($org->deployment_profile), 'label')
                    ?? config("erp.profiles.{$org->deployment_profile}.label")
                    ?? $org->deployment_profile,
                'administration_enabled' => (bool) $administrationEnabled,
            ]);
        });

        return response()->json([
            'data' => $data,
        ]);
    }

    /** GET /api/v1/admin/organizations/provision-options — module presets for provisioning */
    public function options()
    {
        $setupMenus = app(SetupProfileMenuService::class);
        $tenantProfiles = collect(config('erp.profiles', []))
            ->except('platform')
            ->map(fn (array $profile, string $key) => [
                'key' => $key,
                'label' => $profile['label'] ?? $key,
                'industry' => $profile['industry'] ?? IndustryRegistry::industryForProfile($key),
                'default_sales_platform' => $this->platformConfig->defaultSalesPlatformConfig($key),
                'default_payroll_platform' => $this->platformConfig->defaultPayrollPlatformConfig($key),
                'modules' => $profile['modules'] ?? [],
                'applications' => $setupMenus->applicationsForProfile($key),
                'business_types' => $setupMenus->businessTypesForProfile($key),
                'menu_groups' => $setupMenus->forProfile($key),
                'application_ids' => array_key_exists('application_ids', $profile)
                    ? $profile['application_ids']
                    : $setupMenus->applicationIdsForIndustry(
                        (string) ($profile['industry'] ?? IndustryRegistry::industryForProfile($key)),
                    ),
            ])
            ->values();

        $customProfiles = collect($setupMenus->all())
            ->filter(fn (array $row) => ($row['custom'] ?? false) === true)
            ->map(fn (array $row) => [
                'key' => $row['key'],
                'label' => $row['label'],
                'industry' => $row['industry'],
                'default_sales_platform' => $this->platformConfig->defaultSalesPlatformConfig($row['key']),
                'default_payroll_platform' => $this->platformConfig->defaultPayrollPlatformConfig($row['key']),
                'modules' => [],
                'applications' => $row['applications'],
                'business_types' => $row['business_types'] ?? [],
                'menu_groups' => $row['menu_groups'],
                'application_ids' => $row['application_ids'],
            ])
            ->values();

        $tenantProfiles = $tenantProfiles->concat($customProfiles)->values();

        return response()->json([
            'industries' => IndustryRegistry::optionsPayload(),
            // Full catalog for legacy clients; prefer applications_by_industry for industry isolation.
            'applications' => $this->applications->optionsPayload(),
            'applications_by_industry' => collect(IndustryRegistry::ids())
                ->mapWithKeys(fn (string $id) => [$id => $this->applications->optionsPayload($id)])
                ->all(),
            'profiles' => $tenantProfiles,
            'modules' => collect(ModuleRegistry::optionsPayload())->values(),
            'default_sales_platform' => $this->platformConfig->defaultSalesPlatformConfig('wholesale_retail'),
            'provisioning_templates' => ProvisioningTemplate::query()
                ->orderBy('name')
                ->get(['id', 'name', 'description', 'deployment_profile', 'enabled_modules', 'sales_platform']),
            'notes' => [
                'industry' => 'Select industry first (Retail & Distribution, Hotel & Hospitality, or SPA & Kinyozi). Applications and roles follow that industry.',
                'applications' => 'Enable or disable tenant applications for this setup type. Hotel & Hospitality only exposes Hotel POS and Hotel Backoffice.',
                'custom_profile' => 'Within Retail & Distribution, Custom setup starts from a blank module map.',
                'sales_platform' => 'Checkout behavior, order workflow, stock timing, and order-list defaults come from the selected setup type and can be adjusted by the platform super admin.',
                'org_settings' => 'Organization managers configure day-to-day preferences (payment fields, receipts, SMTP, M-Pesa, etc.) under Administration → Organization settings when Administration is enabled.',
                'role_templates' => 'Recommended staff roles are seeded globally and suggested per profile when an organization is registered.',
            ],
        ]);
    }

    /** POST /api/v1/admin/organizations/provision-preview — live setup preview without creating a tenant */
    public function preview(Request $request)
    {
        $data = $request->validate(array_merge(
            [
                'deployment_profile' => ['required', Rule::in($this->tenantDeploymentProfileKeys())],
            ],
            $this->salesPlatformRules(),
            $this->applicationRules(),
            [
                'enabled_modules' => 'sometimes|array',
                'enabled_modules.*' => 'boolean',
            ],
        ));

        $profile = (string) $data['deployment_profile'];
        $modules = $this->resolvePreviewModules($data, $profile);

        return response()->json($this->buildProvisionPreviewPayload($profile, $modules, $data['sales_platform'] ?? null));
    }

    /** GET /api/v1/admin/organizations/provisioning-templates */
    public function listTemplates()
    {
        return response()->json([
            'data' => ProvisioningTemplate::query()->orderBy('name')->get(),
        ]);
    }

    /** POST /api/v1/admin/organizations/provisioning-templates */
    public function storeTemplate(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:120|unique:provisioning_templates,name',
            'description' => 'nullable|string|max:400',
            'deployment_profile' => ['required', Rule::in($this->tenantDeploymentProfileKeys())],
            'enabled_modules' => 'nullable|array',
            'enabled_modules.*' => 'boolean',
            'sales_platform' => 'nullable|array',
        ]);

        $template = ProvisioningTemplate::create([
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'deployment_profile' => $data['deployment_profile'],
            'enabled_modules' => $data['enabled_modules'] ?? null,
            'sales_platform' => $data['sales_platform'] ?? null,
            'created_by' => $request->user()?->id,
        ]);

        return response()->json($template, 201);
    }

    /** DELETE /api/v1/admin/organizations/provisioning-templates/{template} */
    public function destroyTemplate(int $template)
    {
        ProvisioningTemplate::query()->whereKey($template)->delete();

        return response()->json(['message' => 'Template deleted.']);
    }

    /** GET /api/v1/admin/organizations/{organization}/provision-snapshot — clone settings into register form */
    public function provisionSnapshot(int $organization)
    {
        $org = $this->findTenantOrganization($organization);
        $gate = app(\App\Services\Erp\CapabilityGate::class)->forOrganization($org);

        return response()->json([
            'deployment_profile' => $org->deployment_profile,
            'applications' => $this->applications->applicationsFromEnabledModules($gate->allModules()),
            'enabled_modules' => $org->enabled_modules,
            'sales_platform' => $this->platformConfig->salesPlatformConfigForOrganization($org),
            'payroll_platform' => $this->platformConfig->payrollPlatformConfigForOrganization($org),
            'source_organization' => [
                'id' => $org->id,
                'company_code' => $org->company_code,
                'org_name' => $org->org_name,
            ],
        ]);
    }

    /** GET /api/v1/admin/organizations/{organization} */
    public function show(int $organization)
    {
        $org = $this->findTenantOrganization($organization);

        return response()->json($this->organizationPayload($org));
    }

    /** PATCH /api/v1/admin/organizations/{organization}/company-code */
    public function renameCompanyCode(Request $request, int $organization)
    {
        $org = $this->findTenantOrganization($organization);

        $data = $request->validate([
            'company_code' => 'required|string|max:45',
        ]);

        $org = $this->companyCodes->rename($org, $data['company_code']);

        return response()->json([
            'organization' => $org->toProfileArray(),
            'message' => 'Company code updated. Previous codes remain valid for sign-in.',
        ]);
    }

    /** PATCH /api/v1/admin/organizations/{organization} */
    public function update(Request $request, int $organization)
    {
        $org = $this->findTenantOrganization($organization);
        $previousProfile = (string) $org->deployment_profile;

        $data = $request->validate(array_merge(
            $this->salesPlatformRules(),
            $this->payrollPlatformRules(),
            $this->tenantProfileRules(),
            $this->applicationRules(),
            [
                'is_active' => 'sometimes|boolean',
                'is_live' => 'sometimes|boolean',
                'billing_cycle_preference' => 'sometimes|in:both,monthly,yearly',
                'enabled_modules' => 'sometimes|array',
                'enabled_modules.*' => 'boolean',
                // When true, replace applications / sales / payroll with the setup type baseline.
                // Default false so per-org customizations survive a setup-type label change.
                'apply_setup_defaults' => 'sometimes|boolean',
            ],
        ));
        $profileChanged = isset($data['deployment_profile'])
            && $data['deployment_profile'] !== $previousProfile;
        $applySetupDefaults = (bool) ($data['apply_setup_defaults'] ?? false);
        unset($data['apply_setup_defaults']);
        if ($profileChanged && $applySetupDefaults && ! array_key_exists('sales_platform', $data)) {
            $data['sales_platform'] = $this->platformConfig
                ->defaultSalesPlatformConfig((string) $data['deployment_profile']);
        }
        if ($profileChanged && $applySetupDefaults && ! array_key_exists('payroll_platform', $data)) {
            $data['payroll_platform'] = $this->platformConfig
                ->defaultPayrollPlatformConfig((string) $data['deployment_profile']);
        }
        if (
            $profileChanged
            && $applySetupDefaults
            && ! array_key_exists('applications', $data)
            && ! array_key_exists('enabled_modules', $data)
        ) {
            $data['applications'] = app(SetupProfileMenuService::class)
                ->applicationsForProfile((string) $data['deployment_profile']);
        }

        if ($resolvedModules = $this->resolveEnabledModulesInput($data, $org)) {
            $resolvedModules['centrix_payments'] = false;
            $resolvedModules['centrix_payments.reports'] = false;
            $data['enabled_modules'] = $resolvedModules;
        } elseif (isset($data['enabled_modules'])) {
            $data['enabled_modules'] = $this->validateEnabledModulesMap($data['enabled_modules']);
        }

        if (array_key_exists('deployment_profile', $data)) {
            $org->deployment_profile = $data['deployment_profile'];
        }
        foreach (['org_name', 'org_email', 'primary_tel', 'secondary_tel', 'addn_tel1', 'addn_tel2', 'org_address', 'org_pin', 'vat_regno', 'business_category', 'billing_cycle_preference'] as $field) {
            if (array_key_exists($field, $data)) {
                $org->{$field} = $data[$field];
            }
        }
        $styleCatalogue = app(\App\Services\Catalog\ProductStyleCatalogueService::class);
        $seedStyleSizes = false;
        if (array_key_exists('product_catalogue_mode', $data)) {
            $org->product_catalogue_mode = $styleCatalogue->normalizeMode($data['product_catalogue_mode']);
            $seedStyleSizes = $org->product_catalogue_mode === \App\Services\Catalog\ProductStyleCatalogueService::MODE_STYLE_SIZE;
        }
        if (array_key_exists('enabled_modules', $data)) {
            $moduleSettings = is_array($org->module_settings) ? $org->module_settings : [];
            $salesSettings = is_array($moduleSettings['sales'] ?? null)
                ? $moduleSettings['sales']
                : [];
            if (! array_key_exists('service_sales_enabled', $salesSettings)) {
                $salesSettings['service_sales_enabled'] = app(CapabilityGate::class)
                    ->forOrganization($org)
                    ->serviceSalesEnabled();
                $moduleSettings['sales'] = $salesSettings;
                $org->module_settings = $moduleSettings;
            }

            $salesPlatform = is_array($data['sales_platform'] ?? null)
                ? $data['sales_platform']
                : $this->platformConfig->salesPlatformConfigForOrganization($org);
            $reconciled = $this->platformConfig->reconcileEnabledModules(
                $org,
                $data['enabled_modules'],
                $salesPlatform,
            );
            $org->enabled_modules = $this->provisioning->normalizeEnabledModules($reconciled);
        }
        if (array_key_exists('is_active', $data)) {
            $org->is_active = (bool) $data['is_active'];
            if (! $org->is_active) {
                User::query()
                    ->where('organization_id', $org->id)
                    ->each(fn (User $user) => app(UserLoginService::class)->disableLogin($user));
            }
        }
        if (array_key_exists('is_live', $data)) {
            $org->is_live = (bool) $data['is_live'];
        }
        $org->save();

        if ($seedStyleSizes) {
            $styleCatalogue->ensureDefaultSizes($org->fresh(), $request->user());
        }

        if (array_key_exists('enabled_modules', $data)) {
            $this->provisioning->syncModuleSettingsFromEnabledModules($org);
        }

        if (
            (array_key_exists('sales_platform', $data) && is_array($data['sales_platform']))
            || $profileChanged
        ) {
            $salesPlatform = is_array($data['sales_platform'] ?? null)
                ? $data['sales_platform']
                : $this->platformConfig->defaultSalesPlatformConfig((string) $org->deployment_profile);
            $this->platformConfig->applySalesPlatformConfig($org, $salesPlatform);
            if (array_key_exists('enable_mobile_orders', $salesPlatform)) {
                $modules = $org->enabled_modules ?? [];
                $modules = $this->platformConfig->reconcileEnabledModules($org, $modules, $salesPlatform);
                $org->enabled_modules = $this->provisioning->normalizeEnabledModules($modules);
                $org->save();
            }
            $this->provisioning->syncModuleSettingsFromEnabledModules($org);
        }

        if (
            (array_key_exists('payroll_platform', $data) && is_array($data['payroll_platform']))
            || $profileChanged
        ) {
            $payrollPlatform = array_replace(
                $this->platformConfig->defaultPayrollPlatformConfig((string) $org->deployment_profile),
                is_array($data['payroll_platform'] ?? null) ? $data['payroll_platform'] : [],
            );
            $this->platformConfig->applyPayrollPlatformConfig($org, $payrollPlatform);
        }

        return response()->json($this->organizationPayload($org->fresh()));
    }

    /** POST /api/v1/admin/organizations/{organization}/hospitality/seed-demo-data */
    public function seedHospitalityDemoData(Request $request, int $organization)
    {
        $org = $this->findTenantOrganization($organization);
        $result = app(\App\Services\Hospitality\HospitalityDemoDataSeeder::class)
            ->seedForOrganization($org, $request->user());

        return response()->json([
            'message' => sprintf(
                'Seeded %d menu products (with photos) and %d tables for Hotel POS testing.',
                $result['products'],
                $result['tables'],
            ),
            ...$result,
        ]);
    }

    /** POST /api/v1/admin/organizations/{organization}/hospitality/remove-demo-data */
    public function removeHospitalityDemoData(Request $request, int $organization)
    {
        $org = $this->findTenantOrganization($organization);
        $result = app(\App\Services\Hospitality\HospitalityDemoDataSeeder::class)
            ->removeForOrganization($org);

        return response()->json([
            'message' => sprintf(
                'Removed %d menu products, %d tables, and %d Hotel POS orders. Outlets, rooms, and reservations were kept.',
                $result['products'],
                $result['tables'],
                $result['orders'],
            ),
            ...$result,
        ]);
    }

    /** GET /api/v1/admin/organizations/{organization}/demo-data */
    public function organizationDemoData(int $organization)
    {
        $org = $this->findTenantOrganization($organization);

        return response()->json(app(PlatformDemoDataService::class)->organizationStatus($org));
    }

    /** POST /api/v1/admin/organizations/{organization}/demo-data */
    public function seedOrganizationDemoData(int $organization)
    {
        $org = $this->findTenantOrganization($organization);
        $result = app(PlatformDemoDataService::class)->seedOrganization($org);

        return response()->json($result);
    }

    /** DELETE /api/v1/admin/organizations/{organization}/demo-data */
    public function removeOrganizationDemoData(int $organization)
    {
        $org = $this->findTenantOrganization($organization);
        $result = app(PlatformDemoDataService::class)->clearOrganization($org);

        return response()->json($result);
    }

    /** POST /api/v1/admin/organizations/{organization}/reset */
    public function resetOrganization(Request $request, int $organization)
    {
        $org = $this->findTenantOrganization($organization);
        $data = $request->validate([
            'confirmation' => 'required|string|max:200',
            'confirm_live' => 'sometimes|boolean',
        ]);

        if (trim($data['confirmation']) !== trim((string) $org->org_name)) {
            throw ValidationException::withMessages([
                'confirmation' => ['Type the organization name exactly to confirm reset.'],
            ]);
        }
        if ($org->is_live && ! ($data['confirm_live'] ?? false)) {
            throw ValidationException::withMessages([
                'confirm_live' => ['Explicitly confirm that you understand this live organization will be reset.'],
            ]);
        }

        return response()->json(app(\App\Services\Platform\OrganizationResetService::class)->reset($org));
    }

    /** DELETE /api/v1/admin/organizations/{organization} */
    public function destroy(Request $request, int $organization)
    {
        $org = $this->findTenantOrganization($organization);

        $data = $request->validate([
            'password' => 'required|string',
            'confirmation' => 'required|string|max:200',
        ]);

        if (trim($data['confirmation']) !== trim((string) $org->org_name)) {
            throw ValidationException::withMessages([
                'confirmation' => ['Type the organization name exactly to confirm deletion.'],
            ]);
        }

        if (! Hash::check($data['password'], $request->user()->password)) {
            throw ValidationException::withMessages([
                'password' => ['Incorrect password.'],
            ]);
        }

        $this->deprovisioning->delete($org);

        return response()->json([
            'message' => 'Organization deleted. All users have been signed out and can no longer sign in.',
        ]);
    }

    /** PATCH /api/v1/admin/organizations/{organization}/users/{user} */
    public function updateUser(Request $request, int $organization, int $user)
    {
        $org = $this->findTenantOrganization($organization);
        $model = User::query()
            ->where('organization_id', $org->id)
            ->where('id', $user)
            ->where('is_super_admin', false)
            ->firstOrFail();

        $data = $request->validate([
            'full_name' => 'sometimes|string|max:200',
            'username' => 'sometimes|string|max:50',
            'email' => 'sometimes|email|max:255',
            'password' => 'sometimes|string|min:6',
            'is_active' => 'sometimes|boolean',
            'must_change_password' => 'sometimes|boolean',
        ]);

        if (array_key_exists('username', $data) && $data['username'] !== null) {
            app(UsernameValidator::class)->assertUniqueInOrganization(
                (int) $org->id,
                (string) $data['username'],
                ignoreUserId: (int) $model->id,
            );
        }

        if (array_key_exists('email', $data) && $data['email'] !== null) {
            $emailTaken = User::query()
                ->where('organization_id', $org->id)
                ->where('email', $data['email'])
                ->where('id', '!=', $model->id)
                ->whereNull('deleted_at')
                ->exists();
            if ($emailTaken) {
                throw ValidationException::withMessages([
                    'email' => ['This email is already used by another user in this organization.'],
                ]);
            }
        }

        foreach (['full_name', 'username', 'email'] as $field) {
            if (array_key_exists($field, $data) && $data[$field] !== null) {
                $model->{$field} = $data[$field];
            }
        }

        if (! empty($data['password'])) {
            PasswordPolicy::assertValid((int) $org->id, (string) $data['password']);
            $model->password = Hash::make($data['password']);
            $model->must_change_password = (bool) ($data['must_change_password'] ?? true);
            $model->tokens()->delete();
        }

        if (array_key_exists('is_active', $data)) {
            $model->is_active = (bool) $data['is_active'];
            if (! $model->is_active) {
                app(UserLoginService::class)->disableLogin($model);
            }
        }

        $model->save();

        return response()->json([
            'user' => $model->only([
                'id', 'username', 'email', 'full_name', 'is_admin', 'login_channels', 'is_active', 'must_change_password',
            ]),
        ]);
    }

    /** DELETE /api/v1/admin/organizations/{organization}/users/{user} */
    public function deleteUser(Request $request, int $organization, int $user)
    {
        $org = $this->findTenantOrganization($organization);
        $model = User::query()
            ->where('organization_id', $org->id)
            ->where('id', $user)
            ->where('is_super_admin', false)
            ->firstOrFail();

        $result = app(UserDeletionService::class)->delete($model, $request->user());

        return response()->json([
            'message' => $result['message'],
            'mode' => $result['mode'],
        ]);
    }

    /** GET /api/v1/admin/organizations/{organization}/users */
    public function listUsers(int $organization)
    {
        $org = $this->findTenantOrganization($organization);

        $users = User::query()
            ->where('organization_id', $org->id)
            ->where('is_super_admin', false)
            ->orderBy('full_name')
            ->orderBy('username');

        \App\Support\CentrixAgentServiceUser::excludeFromQuery($users);

        $users = $users->get([
                'id', 'username', 'email', 'full_name', 'is_admin',
                'login_channels', 'is_active', 'must_change_password', 'last_login', 'created_at',
            ]);

        $userIds = $users->pluck('id');
        $sessions = $userIds->isEmpty()
            ? collect()
            : DB::table('personal_access_tokens')
                ->where('tokenable_type', User::class)
                ->whereIn('tokenable_id', $userIds)
                ->where(function ($query) {
                    $query->whereNull('expires_at')
                        ->orWhere('expires_at', '>', now());
                })
                ->orderByDesc('last_used_at')
                ->get(['id', 'tokenable_id', 'login_channel', 'active_workspace_id', 'name', 'last_used_at', 'created_at']);

        $sessionsByUser = $sessions->groupBy('tokenable_id');

        $data = $users->map(function (User $user) use ($sessionsByUser, $org) {
            $industry = \App\Services\Erp\IndustryRegistry::industryForProfile(
                (string) ($org->deployment_profile ?? 'wholesale_retail'),
            );
            $activeLogins = ($sessionsByUser->get($user->id) ?? collect())->map(fn ($token) => [
                'id' => $token->id,
                'channel' => $token->login_channel,
                'active_workspace_id' => $token->active_workspace_id,
                'active_workspace_label' => WorkspaceSessionLabel::for(
                    $token->active_workspace_id,
                    $token->login_channel,
                    $industry,
                    is_string($token->name) ? $token->name : null,
                ),
                'device' => $token->name,
                'last_used_at' => $token->last_used_at,
                'signed_in_at' => $token->created_at,
            ])->values();

            return [
                'id' => $user->id,
                'username' => $user->username,
                'email' => $user->email,
                'full_name' => $user->full_name,
                'is_admin' => $user->is_admin,
                'login_channels' => $user->login_channels,
                'is_active' => $user->is_active,
                'must_change_password' => $user->must_change_password,
                'last_login' => $user->last_login,
                'created_at' => $user->created_at,
                'active_login_count' => $activeLogins->count(),
                'active_logins' => $activeLogins,
            ];
        });

        return response()->json(['data' => $data]);
    }

    /** POST /api/v1/admin/organizations/{organization}/users */
    public function createUser(Request $request, int $organization)
    {
        $org = $this->findTenantOrganization($organization);

        $data = $request->validate([
            'full_name' => 'required|string|max:200',
            'username' => 'required|string|max:50',
            'email' => 'required|email|max:255',
            'password' => 'required|string|min:6',
            'is_admin' => 'sometimes|boolean',
            'login_channels' => 'sometimes|array|min:1',
            'login_channels.*' => 'in:backoffice,pos,mobile,centrix_as_mobile,manager',
        ]);

        app(UsernameValidator::class)->assertUniqueInOrganization(
            (int) $org->id,
            (string) $data['username'],
        );

        app(UserLoginChannelPolicy::class)->assertAllowedForOrganization(
            $org,
            $data['login_channels'] ?? app(UserLoginChannelPolicy::class)->defaultChannelsForOrganization($org),
        );

        $user = $this->provisioning->createOrganizationUser($org, $data);

        return response()->json([
            'user' => $user->only([
                'id', 'username', 'email', 'full_name', 'is_admin', 'login_channels', 'is_active',
            ]),
            'message' => 'User created. Share credentials securely with the sign-in URL and company code.',
        ], 201);
    }

    protected function findTenantOrganization(int $id): Organization
    {
        $platformCode = config('erp.platform_company_code', 'PLATFORM');

        return Organization::query()
            ->where('id', $id)
            ->where('company_code', '!=', $platformCode)
            ->firstOrFail();
    }

    /** @return array<string, mixed> */
    protected function organizationPayload(Organization $org): array
    {
        $gate = app(\App\Services\Erp\CapabilityGate::class)->forOrganization($org);
        $industry = IndustryRegistry::summaryForOrganization($org->deployment_profile);

        return [
            'organization' => array_merge($org->toProfileArray(), [
                'industry' => $industry['id'],
                'industry_label' => $industry['label'],
            ]),
            'applications' => $this->applications->applicationsFromEnabledModules($gate->allModules()),
            'effective_modules' => $gate->allModules(),
            'capabilities' => array_merge([
                'modules' => $gate->allModules(),
                'module_settings' => $org->module_settings ?? [],
                'screen_lock_minutes' => \App\Services\Auth\SecuritySettingsResolver::forGate($gate)['screen_lock_minutes'],
                'session_idle_minutes' => \App\Services\Auth\SecuritySettingsResolver::forGate($gate)['session_idle_minutes'],
                'mobile_orders_enabled' => $gate->mobileSalesEnabled(),
                'driver_mobile_enabled' => $gate->driverMobileEnabled(),
                'driver_attendance_enabled' => $gate->driverAttendanceEnabled(),
                'allowed_login_channels' => $gate->allowedLoginChannels(),
                'platform_mpesa_stk_enabled' => $gate->mpesaStkPlatformEnabled(),
                'platform_equity_bank_enabled' => $gate->equityBankPlatformEnabled(),
                'platform_centrix_payments_enabled' => $gate->centrixPaymentsPlatformEnabled(),
                'platform_kra_integration_enabled' => $gate->kraIntegrationPlatformEnabled(),
                'platform_ai_enabled' => $gate->aiPlatformEnabled(),
                'platform_advanced_data_import_enabled' => $gate->advancedDataImportPlatformEnabled(),
                'platform_tab_workspace_enabled' => $gate->tabWorkspacePlatformEnabled(),
                'ai_assistant' => AiSettingsResolver::clientCapabilities($gate),
                'industry' => $industry['id'],
                'industry_label' => $industry['label'],
                'business_category' => $org->business_category ?? 'other',
                'product_catalogue_mode' => app(\App\Services\Catalog\ProductStyleCatalogueService::class)
                    ->modeForOrganization($org),
            ]),
            'sales_platform' => $this->platformConfig->salesPlatformConfigForOrganization($org),
            'payroll_platform' => $this->platformConfig->payrollPlatformConfigForOrganization($org),
        ];
    }

    /** POST /api/v1/admin/organizations/provision */
    public function store(Request $request)
    {
        $data = $request->validate(array_merge(
            [
                'company_code' => 'required|string|max:45|unique:organizations,company_code',
                'org_name' => 'required|string|max:200',
                'org_email' => 'required|email|max:200',
                'primary_tel' => 'required|string|max:45',
                'org_address' => 'required|string|max:400',
                'org_pin' => 'nullable|string|max:45',
                'vat_regno' => 'nullable|string|max:50',
                'business_category' => ['sometimes', Rule::in(['other', 'shop'])],
                'product_catalogue_mode' => ['sometimes', Rule::in(['standard', 'style_size'])],
                'deployment_profile' => ['required', Rule::in($this->tenantDeploymentProfileKeys())],
                'enabled_modules' => 'sometimes|array',
                'enabled_modules.*' => 'boolean',
                'admin_username' => 'required|string|max:50',
                'admin_email' => 'required|email|max:255',
                'admin_password' => 'required|string|min:6',
                'admin_full_name' => 'required|string|max:200',
                'plan_id' => 'nullable|integer|exists:platform_plans,id',
                'subscription' => 'nullable|array',
                'subscription.plan_id' => 'nullable|integer|exists:platform_plans,id',
                'subscription.status' => 'nullable|string|max:30',
                'subscription.seat_count' => 'nullable|integer|min:1',
                'subscription.current_period_start' => 'nullable|date',
                'subscription.current_period_end' => 'nullable|date',
                'subscription.is_trial' => 'nullable|boolean',
                'subscription.trial_days' => 'nullable|integer|min:1',
                'subscription.trial_ends_at' => 'nullable|date',
                'subscription.first_payment_price' => 'nullable|numeric|min:0',
                'subscription.renewal_price' => 'nullable|numeric|min:0',
                'subscription.license_basis' => 'nullable|in:org,user',
                'subscription.workspace_keys' => 'nullable|array',
                'subscription.module_keys' => 'nullable|array',
                'license' => 'nullable|array',
            ],
            $this->salesPlatformRules(),
            $this->payrollPlatformRules(),
            $this->applicationRules(),
        ));

        if ($resolvedModules = $this->resolveEnabledModulesInput($data)) {
            $data['enabled_modules'] = $resolvedModules;
        } elseif (isset($data['enabled_modules'])) {
            $data['enabled_modules'] = $this->validateEnabledModulesMap($data['enabled_modules']);
        }

        $data['registration_source'] = 'platform_created';
        $result = $this->provisioning->provision($data);
        $org = $result['organization']->fresh();
        $gate = app(\App\Services\Erp\CapabilityGate::class)->forOrganization($org);
        $modules = $gate->allModules();

        $subscriptionPayload = $data['subscription'] ?? $data['license'] ?? null;
        if (is_array($subscriptionPayload)) {
            if (! empty($data['plan_id']) && empty($subscriptionPayload['plan_id'])) {
                $subscriptionPayload['plan_id'] = $data['plan_id'];
            }
        } elseif (! empty($data['plan_id'])) {
            $subscriptionPayload = ['plan_id' => $data['plan_id'], 'status' => 'active'];
        }

        $subscription = null;
        if (is_array($subscriptionPayload)) {
            $subscription = app(OrganizationLicenseService::class)
                ->createOrUpdateForOrganization($org, $subscriptionPayload);
        }

        return response()->json([
            'organization' => $org,
            'manager' => $result['manager'],
            'branch' => $result['branch'],
            'subscription' => $subscription,
            'recommended_roles' => $this->roleTemplates->recommendedForOrganization($org),
            'onboarding_steps' => $this->roleTemplates->onboardingSteps((string) $org->deployment_profile, $modules),
            'setup_preview' => $this->buildProvisionPreviewPayload(
                (string) $org->deployment_profile,
                $modules,
                $this->platformConfig->salesPlatformConfigForOrganization($org),
            ),
            'message' => 'Organization registered. The manager can sign in with their username and password.',
        ], 201);
    }

    /** @return array<string, mixed> */
    protected function tenantProfileRules(): array
    {
        return [
            'org_name' => 'sometimes|string|max:200',
            'org_email' => 'sometimes|email|max:200',
            'primary_tel' => 'sometimes|string|max:45',
            'secondary_tel' => 'nullable|string|max:45',
            'addn_tel1' => 'nullable|string|max:45',
            'addn_tel2' => 'nullable|string|max:45',
            'org_address' => 'sometimes|string|max:400',
            'org_pin' => 'nullable|string|max:45',
            'vat_regno' => 'nullable|string|max:50',
            'business_category' => ['sometimes', Rule::in(['other', 'shop'])],
            'product_catalogue_mode' => ['sometimes', Rule::in(['standard', 'style_size'])],
            'deployment_profile' => ['sometimes', Rule::in($this->tenantDeploymentProfileKeys())],
        ];
    }

    /** @return list<string> */
    protected function tenantDeploymentProfileKeys(): array
    {
        return array_values(array_unique(array_merge(
            array_keys(collect(config('erp.profiles', []))->except('platform')->all()),
            app(SetupProfileMenuService::class)->customKeys(),
        )));
    }

    /** @return array<string, mixed> */
    protected function salesPlatformRules(): array
    {
        $statusRule = Rule::in(OrderWorkflowService::ALL_STATUSES);
        $actionStageRule = Rule::in(OrderWorkflowService::actionStageKeys());

        return [
            'sales_platform' => 'sometimes|array',
            'sales_platform.service_sales_enabled' => 'sometimes|boolean',
            'sales_platform.casual_earnings_enabled' => 'sometimes|boolean',
            'sales_platform.lpo_cost_price_includes_vat' => 'sometimes|boolean',
            'sales_platform.show_checkout_on_create_order' => 'sometimes|boolean',
            'sales_platform.as_mobile_new_order_pending' => 'sometimes|boolean',
            'sales_platform.enable_mobile_orders' => 'sometimes|boolean',
            'sales_platform.enable_mobile_orders_returns_card' => 'sometimes|boolean',
            'sales_platform.enable_mobile_orders_payments_card' => 'sometimes|boolean',
            'sales_platform.enable_mobile_orders_expenses_card' => 'sometimes|boolean',
            'sales_platform.allow_debtors_overpayment' => 'sometimes|boolean',
            'sales_platform.sales_rep_stock_enabled' => 'sometimes|boolean',
            'sales_platform.sales_rep_stock_only_assigned_products' => 'sometimes|boolean',
            'sales_platform.sales_rep_stock_on_behalf_enabled' => 'sometimes|nullable|boolean',
            'sales_platform.serialized_inventory_enabled' => 'sometimes|boolean',
            'sales_platform.show_product_code_on_receipt' => 'sometimes|boolean',
            'sales_platform.enable_centrix_as_mobile' => 'sometimes|boolean',
            'sales_platform.as_mobile_approvals_enabled' => 'sometimes|boolean',
            'sales_platform.auto_approve_expenses' => 'sometimes|boolean',
            'sales_platform.as_mobile_allow_org_switch' => 'sometimes|boolean',
            'sales_platform.as_mobile_home_cards' => 'sometimes|array',
            'sales_platform.as_mobile_home_cards.*' => 'sometimes|boolean',
            'sales_platform.as_mobile_auto_generate_product_code' => 'sometimes|boolean',
            'sales_platform.as_mobile_show_images' => 'sometimes|boolean',
            'sales_platform.require_product_images' => 'sometimes|boolean',
            'sales_platform.show_load_tonnage' => 'sometimes|boolean',
            'sales_platform.as_mobile_ask_quantity_on_add' => 'sometimes|boolean',
            'sales_platform.as_mobile_allow_price_update' => 'sometimes|boolean',
            'sales_platform.as_mobile_price_adjustment_percent' => 'sometimes|nullable|numeric|min:0|max:1000',
            'sales_platform.as_mobile_allow_price_decrease' => 'sometimes|boolean',
            'sales_platform.as_mobile_legacy_pos_mode' => 'sometimes|boolean',
            'sales_platform.as_mobile_pos_mode' => 'sometimes|in:modern,legacy,line_items',
            'sales_platform.as_mobile_show_order_items_by_line' => 'sometimes|boolean',
            'sales_platform.as_mobile_post_login_screen' => 'sometimes|in:module_home,operations_dashboard',
            'sales_platform.mobile_enable_field_attendance' => 'sometimes|boolean',
            'sales_platform.mobile_enable_driver_app' => 'sometimes|boolean',
            'sales_platform.mobile_enable_driver_attendance' => 'sometimes|boolean',
            'sales_platform.require_pos_till_float' => 'sometimes|boolean',
            'sales_platform.require_as_mobile_till_float' => 'sometimes|boolean',
            'sales_platform.enable_pos_cash_rounding' => 'sometimes|boolean',
            'sales_platform.pos_touch_search_keypad' => 'sometimes|boolean',
            'sales_platform.enable_mpesa_code' => 'sometimes|boolean',
            'sales_platform.enable_cheque_number' => 'sometimes|boolean',
            'sales_platform.receipt_show_all_payment_methods' => 'sometimes|boolean',
            'sales_platform.external_pos_layout' => 'sometimes|in:modern,classic',
            'sales_platform.backoffice_product_search_mode' => 'sometimes|in:live,indexeddb',
            'sales_platform.backoffice_order_edit_layout' => 'sometimes|in:modern,classic',
            'sales_platform.hotel_pos_grid_columns' => 'sometimes|integer|in:4,5',
            'sales_platform.hotel_pos_collect_payment' => 'sometimes|boolean',
            'sales_platform.hotel_pos_catalog_limit' => 'sometimes|integer|min:8|max:60',
            'sales_platform.classic_pos_theme_template' => 'sometimes|string|in:'.implode(',', \App\Services\Sales\ClassicPosThemeSettings::THEME_TEMPLATES),
            'sales_platform.classic_pos_theme_colors' => 'sometimes|array',
            'sales_platform.classic_pos_theme_colors.workspace' => 'sometimes|nullable|string|max:9',
            'sales_platform.classic_pos_theme_colors.header' => 'sometimes|nullable|string|max:9',
            'sales_platform.classic_pos_theme_colors.footer' => 'sometimes|nullable|string|max:9',
            'sales_platform.classic_pos_theme_colors.button' => 'sometimes|nullable|string|max:9',
            'sales_platform.classic_pos_theme_colors.select' => 'sometimes|nullable|string|max:9',
            'sales_platform.erp_theme_template' => 'sometimes|string|in:'.implode(',', \App\Services\Sales\ClassicPosThemeSettings::THEME_TEMPLATES),
            'sales_platform.erp_theme_colors' => 'sometimes|array',
            'sales_platform.erp_theme_colors.workspace' => 'sometimes|nullable|string|max:9',
            'sales_platform.erp_theme_colors.header' => 'sometimes|nullable|string|max:9',
            'sales_platform.erp_theme_colors.footer' => 'sometimes|nullable|string|max:9',
            'sales_platform.erp_theme_colors.button' => 'sometimes|nullable|string|max:9',
            'sales_platform.erp_theme_colors.select' => 'sometimes|nullable|string|max:9',
            'sales_platform.external_pos_theme_template' => 'sometimes|string|in:'.implode(',', \App\Services\Sales\ClassicPosThemeSettings::THEME_TEMPLATES),
            'sales_platform.external_pos_theme_colors' => 'sometimes|array',
            'sales_platform.external_pos_theme_colors.workspace' => 'sometimes|nullable|string|max:9',
            'sales_platform.external_pos_theme_colors.header' => 'sometimes|nullable|string|max:9',
            'sales_platform.external_pos_theme_colors.footer' => 'sometimes|nullable|string|max:9',
            'sales_platform.external_pos_theme_colors.button' => 'sometimes|nullable|string|max:9',
            'sales_platform.external_pos_theme_colors.select' => 'sometimes|nullable|string|max:9',
            'sales_platform.hotel_pos_theme_template' => 'sometimes|string|in:'.implode(',', \App\Services\Hospitality\HospitalityPosSettings::THEME_TEMPLATES),
            'sales_platform.hospitality_services' => 'sometimes|array',
            'sales_platform.hospitality_services.rooms' => 'sometimes|boolean',
            'sales_platform.hospitality_services.reservations' => 'sometimes|boolean',
            'sales_platform.hospitality_services.front_desk' => 'sometimes|boolean',
            'sales_platform.hospitality_services.folios' => 'sometimes|boolean',
            'sales_platform.hospitality_services.housekeeping' => 'sometimes|boolean',
            'sales_platform.hospitality_services.night_audit' => 'sometimes|boolean',
            'sales_platform.hospitality_services.extra_outlets' => 'sometimes|boolean',
            'sales_platform.hospitality_services.floor_tables' => 'sometimes|boolean',
            'sales_platform.hospitality_services.table_pos' => 'sometimes|boolean',
            'sales_platform.hospitality_services.room_charge' => 'sometimes|boolean',
            'sales_platform.hospitality_payment_workflow' => 'sometimes|array',
            'sales_platform.hospitality_payment_workflow.unpaid' => 'sometimes|boolean',
            'sales_platform.hospitality_payment_workflow.partially_paid' => 'sometimes|boolean',
            'sales_platform.hospitality_payment_workflow.paid' => 'sometimes|boolean',
            'sales_platform.hotel_pos_payment_methods' => 'sometimes|array',
            'sales_platform.hotel_pos_payment_methods.cash' => 'sometimes|boolean',
            'sales_platform.hotel_pos_payment_methods.mpesa' => 'sometimes|boolean',
            'sales_platform.hotel_pos_payment_methods.equity' => 'sometimes|boolean',
            'sales_platform.hotel_pos_payment_methods.kcb' => 'sometimes|boolean',
            'sales_platform.hotel_pos_payment_methods.other_bank' => 'sometimes|boolean',
            'sales_platform.hotel_pos_payment_methods.cheque' => 'sometimes|boolean',
            'sales_platform.hotel_pos_payment_methods.extra' => 'sometimes|boolean',
            'sales_platform.enable_pos_order_edit' => 'sometimes|boolean',
            'sales_platform.enable_held_order_amount_paid' => 'sometimes|boolean',
            'sales_platform.pos_combine_identical_lines' => 'sometimes|boolean',
            'sales_platform.append_same_day_customer_orders' => 'sometimes|boolean',
            'sales_platform.enable_backoffice_order_edit' => 'sometimes|boolean',
            'sales_platform.backoffice_sections' => 'sometimes|array',
            'sales_platform.backoffice_sections.*' => 'sometimes|boolean',
            'sales_platform.sidebar_features' => 'sometimes|array',
            'sales_platform.sidebar_features.*' => 'sometimes|boolean',
            'sales_platform.sidebar_feature_overrides' => 'sometimes|array',
            'sales_platform.sidebar_feature_overrides.*' => 'sometimes|boolean',
            'sales_platform.limit_sidebar_features' => 'sometimes|boolean',
            'sales_platform.hr_sections' => 'sometimes|array',
            'sales_platform.hr_sections.*' => 'sometimes|boolean',
            'sales_platform.accounting_sections' => 'sometimes|array',
            'sales_platform.accounting_sections.*' => 'sometimes|boolean',
            'sales_platform.enable_mpesa_stk' => 'sometimes|boolean',
            'sales_platform.enable_equity_bank' => 'sometimes|boolean',
            'sales_platform.enable_kra_integration' => 'sometimes|boolean',
            'sales_platform.enable_ai' => 'sometimes|boolean',
            'sales_platform.enable_ai_chat' => 'sometimes|boolean',
            'sales_platform.enable_ai_talk' => 'sometimes|boolean',
            'sales_platform.use_platform_gemini' => 'sometimes|boolean',
            'sales_platform.enable_whatsapp_orders' => 'sometimes|boolean',
            'sales_platform.enable_investors' => 'sometimes|boolean',
            'sales_platform.enable_advanced_data_import' => 'sometimes|boolean',
            'sales_platform.advanced_data_import_pages' => 'sometimes|array',
            'sales_platform.advanced_data_import_pages.*' => 'sometimes|boolean',
            'sales_platform.allow_duplicate_product_names' => 'sometimes|boolean',
            'sales_platform.stock_deduct_on' => 'sometimes',
            'sales_platform.stock_deduct_on.pos' => 'sometimes|in:order_created,order_completed,trip_pick,trip_load,trip_depart',
            'sales_platform.stock_deduct_on.mobile' => 'sometimes|in:order_created,order_completed,trip_pick,trip_load,trip_depart',
            'sales_platform.stock_deduct_on.backend' => 'sometimes|in:order_created,order_completed,trip_pick,trip_load,trip_depart',
            'sales_platform.order_workflow' => 'sometimes|array',
            'sales_platform.order_workflow.steps' => 'sometimes|array',
            'sales_platform.order_workflow.steps.*.status' => ['required_with:sales_platform.order_workflow.steps', 'string', $statusRule],
            'sales_platform.order_workflow.steps.*.label' => 'sometimes|string|max:60',
            'sales_platform.order_workflow.steps.*.enabled' => 'sometimes|boolean',
            'sales_platform.order_workflow.save_status' => 'sometimes|array',
            'sales_platform.order_workflow.checkout' => 'sometimes|array',
            'sales_platform.order_workflow.deduct_stock_on' => 'sometimes',
            'sales_platform.order_workflow.deduct_stock_on.pos' => ['sometimes', 'string', $statusRule],
            'sales_platform.order_workflow.deduct_stock_on.mobile' => ['sometimes', 'string', $statusRule],
            'sales_platform.order_workflow.deduct_stock_on.backend' => ['sometimes', 'string', $statusRule],
            'sales_platform.order_workflow.reserve_stock_on' => 'sometimes',
            'sales_platform.order_workflow.reserve_stock_on.pos' => ['sometimes', 'string', $statusRule],
            'sales_platform.order_workflow.reserve_stock_on.mobile' => ['sometimes', 'string', $statusRule],
            'sales_platform.order_workflow.reserve_stock_on.backend' => ['sometimes', 'string', $statusRule],
            'sales_platform.reserve_stock_on_cart' => 'sometimes|boolean',
            'sales_platform.cart_reservation_ttl_minutes' => 'sometimes|integer|min:0|max:15',
            'sales_platform.mobile_cart_reservation_ttl_minutes' => 'sometimes|integer|min:0|max:480',
            'sales_platform.enable_product_mixtures' => 'sometimes|boolean',
            'sales_platform.enable_receive_batch_tracking' => 'sometimes|boolean',
            'sales_platform.order_expiry_enabled' => 'sometimes|boolean',
            'sales_platform.order_expiry_days' => 'sometimes|integer|min:1|max:90',
            'sales_platform.order_expiry_before_status' => ['sometimes', 'string', $statusRule],
            'sales_platform.order_cancellation_enabled' => 'sometimes|boolean',
            'sales_platform.edit_order_statuses' => 'sometimes|array|min:1',
            'sales_platform.edit_order_statuses.*' => ['required', 'string', $actionStageRule],
            'sales_platform.print_invoice_statuses' => 'sometimes|nullable|array',
            'sales_platform.print_invoice_statuses.*' => ['required', 'string', $actionStageRule],
            'sales_platform.collect_payment_statuses' => 'sometimes|array|min:1',
            'sales_platform.collect_payment_statuses.*' => ['required', 'string', $actionStageRule],
            'sales_platform.cancel_order_statuses' => 'sometimes|array|min:1',
            'sales_platform.cancel_order_statuses.*' => ['required', 'string', $actionStageRule],
            'sales_platform.convert_to_paid_statuses' => 'sometimes|array',
            'sales_platform.convert_to_paid_statuses.*' => ['required', 'string', $actionStageRule],
            'sales_platform.convert_to_unpaid_statuses' => 'sometimes|array',
            'sales_platform.convert_to_unpaid_statuses.*' => ['required', 'string', $actionStageRule],
            'sales_platform.customer_return_statuses' => 'sometimes|array|min:1',
            'sales_platform.customer_return_statuses.*' => ['required', 'string', $actionStageRule],
            'sales_platform.orders_list_default_days' => 'sometimes|integer|min:1|max:90',
            'sales_platform.shop_debtors_default_days' => 'sometimes|integer|min:1|max:90',
            'sales_platform.enable_shop_debtors' => 'sometimes|boolean',
            'sales_platform.reports_default_date_range_days' => 'sometimes|integer|min:1|max:90',
            'sales_platform.orders_list_search_days' => 'sometimes|integer|min:1|max:90',
            'sales_platform.orders_list_sort' => 'sometimes|in:-created_at,created_at,-order_num,order_num',
            'sales_platform.orders_list_visible_columns' => 'sometimes|array|min:1',
            'sales_platform.orders_list_visible_columns.*' => 'required|string|in:order,customer,branch,route,delivery_date,connectivity,amount,amount_paid,balance,discount,vat,status,method,source,placed_by',
            'sales_platform.orders_list_visible_columns_by_queue' => 'sometimes|array',
            'sales_platform.orders_list_visible_columns_by_queue.*' => 'sometimes|array|min:1',
            'sales_platform.orders_list_visible_columns_by_queue.*.*' => 'required|string|in:order,customer,branch,route,delivery_date,connectivity,amount,amount_paid,balance,discount,vat,status,method,source,placed_by',
        ];
    }

    /** @return array<string, mixed> */
    protected function payrollPlatformRules(): array
    {
        return [
            'payroll_platform' => 'sometimes|array',
            'payroll_platform.payroll_month_days_basis' => 'sometimes|in:calendar,fixed_30',
            'payroll_platform.shif_minimum_monthly' => 'sometimes|nullable|numeric|min:0|max:100000',
        ];
    }

    /** @return array<string, mixed> */
    protected function applicationRules(): array
    {
        $rules = ['applications' => 'sometimes|array'];
        foreach (ApplicationProvisioner::ids() as $id) {
            $rules["applications.{$id}"] = 'sometimes|boolean';
        }

        return $rules;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, bool>|null
     */
    protected function resolveEnabledModulesInput(array $data, ?Organization $org = null): ?array
    {
        if (! array_key_exists('applications', $data)) {
            return null;
        }

        $mobileOrders = true;
        if (array_key_exists('enable_mobile_orders', $data['sales_platform'] ?? [])) {
            $mobileOrders = (bool) $data['sales_platform']['enable_mobile_orders'];
        } elseif ($org) {
            $mobileOrders = $this->platformConfig->mobileOrdersEnabledForOrganization($org);
        }

        $applications = $this->applications->sanitizeApplications($data['applications']);

        return $this->applications->enabledModulesFromApplications($applications, $mobileOrders);
    }

    /**
     * @param  array<string, bool>  $enabledModules
     * @return array<string, bool>
     */
    protected function validateEnabledModulesMap(array $enabledModules): array
    {
        $enabledModules = ModuleRegistry::sanitizeModuleMap($enabledModules);
        $unknown = array_diff(array_keys($enabledModules), ModuleRegistry::keys());
        if ($unknown !== []) {
            throw ValidationException::withMessages([
                'enabled_modules' => ['Unknown module keys: '.implode(', ', $unknown)],
            ]);
        }

        return $enabledModules;
    }

    /** @param  array<string, mixed>  $data */
    protected function resolvePreviewModules(array $data, string $profile): array
    {
        if ($resolved = $this->resolveEnabledModulesInput($data)) {
            return ModuleRegistry::cascade(ModuleRegistry::sanitizeModuleMap($resolved));
        }

        if (isset($data['enabled_modules']) && is_array($data['enabled_modules'])) {
            $validated = $this->validateEnabledModulesMap($data['enabled_modules']);

            return ModuleRegistry::cascade($validated);
        }

        return $this->roleTemplates->expandEnabledModules(null, $profile);
    }

    /**
     * @param  array<string, bool>  $modules
     * @param  array<string, mixed>|null  $salesPlatform
     * @return array<string, mixed>
     */
    protected function buildProvisionPreviewPayload(string $profile, array $modules, ?array $salesPlatform): array
    {
        $applications = $this->applications->applicationsFromEnabledModules($modules);
        $profileConfig = config("erp.profiles.{$profile}", []);
        $salesPlatform ??= $this->platformConfig->defaultSalesPlatformConfig($profile);
        $mobileOrdersEnabled = ($salesPlatform['enable_mobile_orders'] ?? true) !== false;

        return [
            'deployment_profile' => $profile,
            'profile_label' => $profileConfig['label'] ?? $profile,
            'applications' => $applications,
            'enabled_modules' => $modules,
            'login_channels' => $this->provisioning->loginChannelsFromEnabledModules($modules, $salesPlatform),
            'sales_channels' => $this->provisioning->salesChannelsFromEnabledModules($modules, $mobileOrdersEnabled),
            'recommended_roles' => $this->roleTemplates->recommendedForProfile($profile, $modules),
            'onboarding_steps' => $this->roleTemplates->onboardingSteps($profile, $modules),
            'sales_platform' => $salesPlatform,
        ];
    }
}
