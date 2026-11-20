<?php

namespace App\Services\Erp;

use App\Models\Permission;
use App\Models\Role;
use App\Services\Auth\PermissionCatalog;
use App\Services\Platform\PackageFeatureCatalog;
use App\Support\ShopDebtorsPermissions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class PermissionMatrixService
{
    /** @return array<string, string> module key => display label */
    public static function modules(): array
    {
        $modules = [];
        foreach (config('permission_registry.groups', []) as $key => $group) {
            $modules[$key] = $group['label'];
        }

        return $modules;
    }

    /** @return list<string> */
    public static function actions(): array
    {
        return ['view', 'create', 'edit', 'delete', 'approve', 'reset', 'give', 'deliver'];
    }

    /** @return list<string> */
    public static function allRegistryCodes(): array
    {
        $codes = [];
        foreach (config('permission_registry.groups', []) as $moduleKey => $group) {
            foreach ($group['features'] as $featureKey => $feature) {
                foreach ($feature['actions'] as $action) {
                    $codes[] = "{$moduleKey}.{$featureKey}.{$action}";
                }
            }
        }

        return $codes;
    }

    /** Prevents ensure() ↔ industry-catalog helpers from re-entering each other. */
    protected static bool $ensuring = false;

    /**
     * Fingerprint of permission config files so deploy/registry edits bust warm-path caches.
     */
    public static function registryCacheVersion(): string
    {
        $files = [
            config_path('permission_registry.php'),
            config_path('permissions.php'),
            config_path('permission_aliases.php'),
        ];
        $parts = [];
        foreach ($files as $file) {
            $parts[] = is_file($file) ? (string) filemtime($file) : '0';
        }
        $parts[] = (string) count(self::allRegistryCodes());

        return implode('.', $parts);
    }

    /**
     * Run full matrix ensure at most once per registry version (login / cold capabilities).
     * CLI `erp:permissions-sync` still calls ensure() directly.
     */
    public static function ensureCached(): void
    {
        $key = 'erp:permission_matrix:ensure_done:'.self::registryCacheVersion();
        if (! Cache::get($key)) {
            self::ensure();
        }
    }

    /**
     * Administrator industry grants + HR time pages, once per registry version.
     * Prefer ensureCached() on cold capabilities rebuilds — ErpCapabilitiesController
     * no longer calls this on the warm /erp/capabilities path (remote insert storms).
     *
     * @return array{industry: int, hr: int}
     */
    public static function healLoginGrantsCached(): array
    {
        $key = 'erp:permission_matrix:login_heal_done:'.self::registryCacheVersion();
        if (Cache::get($key)) {
            return ['industry' => 0, 'hr' => 0];
        }

        // Both heal helpers can insert into `permissions` and `role_permissions`
        // (ensureHrTimeAttendancePagesForExistingRoles calls ensureRegistryPermissions).
        // Flush the request-scoped catalog in finally so later reads in the same
        // request see the new rows and a partial failure can't leave a caller that
        // catches the exception reading pre-write state.
        try {
            $result = [
                'industry' => self::ensureAdministratorIndustryCatalogPermissions(),
                'hr' => self::ensureHrTimeAttendancePagesForExistingRoles(),
            ];
            Cache::put($key, true, 86400 * 7);

            return $result;
        } finally {
            app(PermissionCatalog::class)->flush();
        }
    }

    public static function ensure(): void
    {
        if (self::$ensuring) {
            return;
        }

        self::$ensuring = true;
        try {
            self::ensureRegistryPermissions();
            self::ensureCapabilityCodes();
            self::remapLegacyPermissionAssignments();
            self::ensureDiscountGiveForAdminRoles();
            self::ensureSalesOrderApproveForAdminRoles();
            self::ensureDiscountApprovalsForAdminRoles();
            self::ensureLpoApproveForAdminRoles();
            self::ensureStockTakeResetForAdminRoles();
            self::ensureNotificationsForBackofficeRoles();
            self::ensureShopDebtorsForAdminRoles();
            self::migrateLegacyShopDebtorsPermissions();
            self::ensureCentrixPaymentsForAdminRoles();
            self::ensureCollectPaymentForPosCashierRoles();
            self::ensureHrTimeAttendancePagesForExistingRoles();
            // Shared Administrator must keep every industry shell (commerce + hospitality).
            // Without this, hotel tenants only see Administration after the is_admin
            // least-privilege change (operational access comes from the role matrix).
            self::ensureAdministratorIndustryCatalogPermissions();
            // Mark ensureCached() satisfied so read paths (matrix / role sync payload)
            // do not re-run role-grant migrations and undo an intentional sync.
            // Only successful syncs may suppress retries for the next seven days.
            $key = 'erp:permission_matrix:ensure_done:'.self::registryCacheVersion();
            DB::afterCommit(fn () => Cache::put($key, true, 86400 * 7));
        } finally {
            self::$ensuring = false;
            // ensure() mutates `permissions` and `role_permissions`. Flush the
            // request-scoped catalog so later reads in the same request/process
            // see the new rows. In a finally so a partial failure can't leave
            // a caller that catches the exception reading pre-write state.
            app(PermissionCatalog::class)->flush();
        }
    }

    /**
     * Grant every industry-catalog permission to Administrator / Admin roles.
     * Safe to call repeatedly (insertOrIgnore).
     *
     * @return int Number of role_permission rows inserted (0 when already complete).
     */
    public static function ensureAdministratorIndustryCatalogPermissions(): int
    {
        $permissionIds = self::allIndustryPermissionIds();
        if ($permissionIds === []) {
            return 0;
        }

        $roleIds = Role::query()
            ->whereIn('role_name', ['Administrator', 'Admin'])
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($roleIds === []) {
            return 0;
        }

        return self::grantMissingRolePermissions($roleIds, $permissionIds);
    }

    /**
     * Drop cached role → permission id lists after role_permissions writes so the
     * same request (and other workers) do not keep serving a pre-heal map.
     *
     * @param  list<int>  $roleIds
     */
    protected static function forgetRolePermissionCaches(array $roleIds): void
    {
        if (DB::transactionLevel() > 0) {
            DB::afterCommit(fn () => self::forgetRolePermissionCaches($roleIds));

            return;
        }

        foreach ($roleIds as $roleId) {
            Cache::forget('role_permission_ids:'.$roleId);
        }

        try {
            $request = request();
            foreach (array_keys($request->attributes->all()) as $key) {
                $key = (string) $key;
                if (
                    str_starts_with($key, 'user_permission_service.role_permission_ids.')
                    || str_starts_with($key, 'user_permission_service.role_assigned_permission_ids.')
                    || str_starts_with($key, 'user_permission_service.effective_permission_ids.')
                ) {
                    $request->attributes->remove($key);
                }
            }
        } catch (\Throwable) {
            // CLI / no request bound.
        }

        try {
            app(PermissionCatalog::class)->flush();
        } catch (\Throwable) {
            // Catalog may be unbound in early boot / unit contexts.
        }
    }

    /**
     * Grant only missing pairs; a completed migration should issue no INSERTs.
     *
     * @param  list<int>  $roleIds
     * @param  list<int>  $permissionIds
     */
    protected static function grantMissingRolePermissions(array $roleIds, array $permissionIds): int
    {
        $roleIds = array_values(array_unique(array_map('intval', $roleIds)));
        $permissionIds = array_values(array_unique(array_map('intval', $permissionIds)));
        if ($roleIds === [] || $permissionIds === []) {
            return 0;
        }

        $inserted = 0;
        // Bound both SELECT bindings and INSERT sizes on MySQL and SQLite.
        foreach (array_chunk($roleIds, 400) as $roleChunk) {
            foreach (array_chunk($permissionIds, 400) as $permissionChunk) {
                $inserted += self::grantMissingRolePermissionBatch($roleChunk, $permissionChunk);
            }
        }

        return $inserted;
    }

    /** @param list<int> $roleIds
     * @param  list<int>  $permissionIds
     */
    protected static function grantMissingRolePermissionBatch(array $roleIds, array $permissionIds): int
    {
        $existing = [];
        foreach (DB::table('role_permissions')
            ->whereIn('role_id', $roleIds)
            ->whereIn('permission_id', $permissionIds)
            ->get(['role_id', 'permission_id']) as $row) {
            $existing[(int) $row->role_id.':'.(int) $row->permission_id] = true;
        }

        $missing = [];
        $changedRoleIds = [];
        foreach ($roleIds as $roleId) {
            foreach ($permissionIds as $permissionId) {
                if (! isset($existing[$roleId.':'.$permissionId])) {
                    $missing[] = ['role_id' => $roleId, 'permission_id' => $permissionId];
                    $changedRoleIds[$roleId] = $roleId;
                }
            }
        }

        if ($missing === []) {
            return 0;
        }

        $inserted = 0;
        try {
            foreach (array_chunk($missing, 400) as $chunk) {
                $inserted += DB::table('role_permissions')->insertOrIgnore($chunk);
            }
        } finally {
            self::forgetRolePermissionCaches(array_values($changedRoleIds));
        }

        return $inserted;
    }

    public static function ensureRegistryPermissions(): void
    {
        $rows = [];
        foreach (config('permission_registry.groups', []) as $moduleKey => $group) {
            foreach ($group['features'] as $featureKey => $feature) {
                foreach ($feature['actions'] as $action) {
                    $code = "{$moduleKey}.{$featureKey}.{$action}";
                    $name = "{$group['label']} / {$feature['label']} — ".ucfirst($action);
                    $rows[] = ['permission_code' => $code, 'permission_name' => $name, 'module' => $moduleKey];
                }
            }
        }

        self::insertMissingPermissions($rows);
    }

    /** @param  list<array{permission_code: string, permission_name: string, module: string}>  $rows */
    protected static function insertMissingPermissions(array $rows): void
    {
        if ($rows === []) {
            return;
        }

        // Preserve existing IDs and edited labels/modules, just like firstOrCreate.
        // Reading once avoids a database round trip for every configured code.
        $existing = array_fill_keys(Permission::query()->pluck('permission_code')->all(), true);
        $missing = [];
        foreach ($rows as $row) {
            if (! isset($existing[$row['permission_code']])) {
                $missing[] = $row;
                $existing[$row['permission_code']] = true;
            }
        }

        if ($missing === []) {
            return;
        }

        try {
            foreach ($missing as $row) {
                // Retain model events, validation errors, and firstOrCreate's
                // unique-code race handling for genuinely new permissions.
                Permission::firstOrCreate(
                    ['permission_code' => $row['permission_code']],
                    ['permission_name' => $row['permission_name'], 'module' => $row['module']],
                );
            }
        } finally {
            app(PermissionCatalog::class)->flush();
        }
    }

    /** Route capability codes used by erp.permission middleware. */
    public static function ensureCapabilityCodes(): void
    {
        $moduleByCode = [
            'sales.create' => 'sales',
            'sales.manage' => 'sales',
            'sales.view' => 'sales',
            'mobile.access' => 'mobile_sales',
            'centrix_as_mobile.app.access' => 'centrix_as_mobile',
            'manager.access' => 'mobile_manager',
            'driver.mobile' => 'mobile_driver',
            'payments.manage' => 'payments',
            'payments.view' => 'payments',
            'inventory.view' => 'inventory',
            'inventory.manage' => 'inventory',
            'catalogue.view' => 'catalogue',
            'reports.view' => 'reports',
            'reports.builder' => 'reports',
            'ai.assist' => 'ai',
            'purchasing.view' => 'purchasing',
            'purchasing.manage' => 'purchasing',
            'customers.view' => 'customers',
            'customers.manage' => 'customers',
            'fulfillment.view' => 'fulfillment',
            'fulfillment.manage' => 'fulfillment',
            'accounting.view' => 'accounting',
            'accounting.manage' => 'accounting',
            'hr.view' => 'hr',
            'hr.manage' => 'hr',
            'admin.view' => 'admin',
            'admin.manage' => 'admin',
            'pos.till' => 'pos',
            'products.manage' => 'catalogue',
        ];

        $rows = [];
        foreach (config('permissions', []) as $code => $description) {
            if (! is_string($description)) {
                continue;
            }

            $module = $moduleByCode[$code] ?? explode('.', $code)[0];
            $rows[] = [
                'permission_code' => $code,
                'permission_name' => $description,
                'module' => $module,
            ];
        }

        self::insertMissingPermissions($rows);
    }

    /** @return array<string, list<string>> */
    public static function erpModuleMap(): array
    {
        return config('permission_module_map', []);
    }

    /**
     * @param  bool  $includeAdminWhenDisabled  When true (platform admin acting as tenant), keep
     *                                          Administration permissions visible even if the tenant
     *                                          has the Administration workspace disabled.
     */
    public static function isRegistryModuleEnabled(
        string $registryModule,
        CapabilityGate $gate,
        bool $includeAdminWhenDisabled = false,
    ): bool {
        if ($includeAdminWhenDisabled && $registryModule === 'admin') {
            return true;
        }
        if ($registryModule === 'ai') {
            return $gate->aiPlatformEnabled();
        }
        if ($registryModule === 'mobile_sales') {
            return $gate->mobileSalesEnabled();
        }
        if ($registryModule === 'centrix_as_mobile') {
            return $gate->centrixAsMobileEnabled();
        }
        if ($registryModule === 'mobile_driver') {
            return $gate->driverMobileEnabled();
        }
        if ($registryModule === 'mobile_manager') {
            return $gate->managerAppEnabled();
        }

        $erpKeys = self::erpModuleMap()[$registryModule] ?? [$registryModule];

        foreach ($erpKeys as $key) {
            if ($gate->enabled((string) $key)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Delivery routes are used by Field Sales (mobile/backoffice) without the full
     * Distribution logistics module. Keep route CRUD available whenever sales or
     * customers modules are on.
     */
    public static function routesCatalogEnabled(CapabilityGate $gate): bool
    {
        foreach (['distribution', 'sales.mobile', 'sales.backend', 'customers_suppliers'] as $key) {
            if ($gate->enabled($key)) {
                return true;
            }
        }

        return false;
    }

    public static function isRoutePermissionCode(string $permissionCode): bool
    {
        return str_starts_with($permissionCode, 'fulfillment.routes.');
    }

    public static function permissionModuleEnabled(
        string $permissionCode,
        string $registryModule,
        CapabilityGate $gate,
        bool $includeAdminWhenDisabled = false,
    ): bool {
        if (self::isRoutePermissionCode($permissionCode)) {
            return self::routesCatalogEnabled($gate);
        }

        return self::isRegistryModuleEnabled($registryModule, $gate, $includeAdminWhenDisabled);
    }

    /** @return list<int> Permission ids whose registry module is enabled for the org. */
    public static function enabledPermissionIds(CapabilityGate $gate, bool $includeAdminWhenDisabled = false): array
    {
        // Catalog/read path: run role-grant migrations at most once per registry version.
        // Calling ensure() here re-inserted admin/cashier grants after every role sync.
        self::ensureCached();

        return app(PermissionCatalog::class)
            ->all()
            ->filter(fn (Permission $permission) => self::permissionModuleEnabled(
                (string) $permission->permission_code,
                (string) $permission->module,
                $gate,
                $includeAdminWhenDisabled,
            ))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /**
     * Permission ids allowed for an industry (application allow-list) and currently enabled modules.
     *
     * @return list<int>
     */
    public static function industryEnabledPermissionIds(
        string $industry,
        CapabilityGate $gate,
        bool $includeAdminWhenDisabled = false,
    ): array {
        $enabled = array_flip(self::enabledPermissionIds($gate, $includeAdminWhenDisabled));
        $industryModules = array_flip(IndustryRegistry::registryModulesForIndustry($industry));

        if ($industryModules === []) {
            return array_map('intval', array_keys($enabled));
        }

        $ids = app(PermissionCatalog::class)
            ->all()
            ->filter(function (Permission $permission) use ($enabled, $industryModules) {
                if (! isset($enabled[(int) $permission->id])) {
                    return false;
                }

                $module = (string) $permission->module;

                return isset($industryModules[$module]);
            })
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        return self::withoutDisabledBackofficeSectionPermissions($ids, $gate, $industry);
    }

    /**
     * Drop permission ids that belong only to a Backoffice sidebar section the org turned off.
     * The same permission stays allowed when another application (for example Distribution) still exposes it.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    public static function withoutDisabledBackofficeSectionPermissions(
        array $ids,
        CapabilityGate $gate,
        string $industry,
    ): array {
        $organization = $gate->organization();
        if (! $organization || $ids === []) {
            return $ids;
        }

        $sections = BackofficeSections::forOrganization($organization);
        if (! in_array(false, $sections, true)) {
            return $ids;
        }

        $outside = [];
        foreach (self::applicationsGroupedForUi($gate, false, $industry) as $application) {
            if (($application['id'] ?? '') === 'backoffice') {
                continue;
            }
            foreach ($application['modules'] ?? [] as $module) {
                foreach ($module['features'] ?? [] as $feature) {
                    foreach ($feature['permissions'] ?? [] as $permission) {
                        $outside[(int) ($permission['id'] ?? 0)] = true;
                    }
                }
            }
        }

        $byId = app(PermissionCatalog::class)->forIds($ids);
        $kept = [];
        foreach ($ids as $id) {
            $permission = $byId->get($id);
            if (! $permission) {
                continue;
            }
            $section = BackofficeSections::sectionForPermissionCode((string) $permission->permission_code);
            if ($section !== null && ($sections[$section] ?? true) === false && ! isset($outside[$id])) {
                continue;
            }
            $kept[] = (int) $id;
        }

        return $kept;
    }

    /**
     * All permission ids that belong to any industry application shell (for shared Administrator).
     *
     * @return list<int>
     */
    public static function allIndustryPermissionIds(): array
    {
        // Do not call ensure() here — this helper is invoked from ensure().
        // Callers outside ensure() should run PermissionMatrixService::ensure() first.
        $codes = IndustryRegistry::permissionCodesForAllIndustries();
        if ($codes === []) {
            return [];
        }

        return Permission::query()
            ->whereIn('permission_code', $codes)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /**
     * Permission ids for one industry's application shells (ignores org module enablement).
     *
     * @return list<int>
     */
    public static function permissionIdsForIndustry(string $industry): array
    {
        // Do not call ensure() here — may be invoked while ensure() is already running.
        $codes = array_flip(IndustryRegistry::permissionCodesForIndustry($industry));

        return Permission::query()
            ->get()
            ->filter(fn (Permission $permission) => isset($codes[(string) $permission->permission_code]))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /** @return list<array<string, mixed>> */
    public static function groupedForUi(
        ?CapabilityGate $gate = null,
        bool $includeAdminWhenDisabled = false,
        ?string $industry = null,
    ): array {
        self::ensureCached();

        $byCode = app(PermissionCatalog::class)->all()->keyBy('permission_code');
        $groups = [];
        $industryModules = $industry !== null && $industry !== ''
            ? array_flip(IndustryRegistry::registryModulesForIndustry($industry))
            : null;

        foreach (config('permission_registry.groups', []) as $moduleKey => $groupDef) {
            if (is_array($industryModules) && $industryModules !== [] && ! isset($industryModules[$moduleKey])) {
                continue;
            }
            if ($gate !== null && ! self::isRegistryModuleEnabled($moduleKey, $gate, $includeAdminWhenDisabled)) {
                continue;
            }
            $features = [];
            foreach ($groupDef['features'] as $featureKey => $featureDef) {
                $permissions = [];
                foreach ($featureDef['actions'] as $action) {
                    $code = "{$moduleKey}.{$featureKey}.{$action}";
                    $perm = $byCode->get($code);
                    if (! $perm) {
                        continue;
                    }
                    $permissions[] = [
                        'id' => (int) $perm->id,
                        'permission_code' => $code,
                        'permission_name' => $perm->permission_name,
                        'action' => $action,
                    ];
                }
                if ($permissions === []) {
                    continue;
                }
                $features[] = [
                    'key' => $featureKey,
                    'label' => $featureDef['label'],
                    'permissions' => $permissions,
                ];
            }

            if ($features === []) {
                continue;
            }

            $groups[] = [
                'module' => $moduleKey,
                'label' => $groupDef['label'],
                'features' => $features,
            ];
        }

        return $groups;
    }

    /**
     * Roles / Users matrix payload (applications + groups + flat permissions).
     * Builds the tree once — callers previously recomputed groups 2–3× per request.
     *
     * @return array{
     *   permissions: list<array<string, mixed>>,
     *   applications: list<array<string, mixed>>,
     *   groups: list<array<string, mixed>>,
     *   modules: array<string, string>,
     *   actions: list<string>,
     *   industry: string
     * }
     */
    public static function uiMatrixPayload(
        CapabilityGate $gate,
        bool $includeAdminWhenDisabled,
        string $industry,
    ): array {
        self::ensureCached();

        $groups = self::groupedForUi($gate, $includeAdminWhenDisabled, $industry);
        $applications = self::applicationsGroupedForUi(
            $gate,
            $includeAdminWhenDisabled,
            $industry,
            $groups,
        );

        return [
            // Derive the flat list from the tree — avoids a second full `permissions` table scan
            // + PHP filter that dominated Roles page TTFB on warm DBs.
            'permissions' => self::flattenPermissionsFromGroups($groups),
            'applications' => $applications,
            'groups' => $groups,
            'modules' => self::modules(),
            'actions' => self::actions(),
            'industry' => $industry,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $groups
     * @return list<array<string, mixed>>
     */
    public static function flattenPermissionsFromGroups(array $groups): array
    {
        $byId = [];
        foreach ($groups as $group) {
            foreach ($group['features'] ?? [] as $feature) {
                foreach ($feature['permissions'] ?? [] as $permission) {
                    $id = (int) ($permission['id'] ?? 0);
                    if ($id <= 0 || isset($byId[$id])) {
                        continue;
                    }
                    $byId[$id] = [
                        'id' => $id,
                        'permission_code' => (string) ($permission['permission_code'] ?? ''),
                        'permission_name' => (string) ($permission['permission_name'] ?? ''),
                        'module' => (string) ($group['module'] ?? ''),
                        'action' => (string) ($permission['action'] ?? ''),
                    ];
                }
            }
        }

        $rows = array_values($byId);
        usort($rows, static function (array $a, array $b): int {
            return [$a['module'], $a['permission_name']] <=> [$b['module'], $b['permission_name']];
        });

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    public static function applicationsGroupedForUi(
        ?CapabilityGate $gate = null,
        bool $includeAdminWhenDisabled = false,
        ?string $industry = null,
        ?array $precomputedGroups = null,
    ): array {
        $groupsByModule = collect(
            $precomputedGroups ?? self::groupedForUi($gate, $includeAdminWhenDisabled, $industry),
        )->keyBy('module');
        $applications = [];
        $industryAppIds = $industry !== null && $industry !== ''
            ? array_flip(IndustryRegistry::permissionApplicationIdsForIndustry($industry))
            : null;

        foreach (config('permission_applications.order', []) as $appId) {
            $def = config("permission_applications.applications.{$appId}");
            if (! is_array($def)) {
                continue;
            }

            if (is_array($industryAppIds) && $industryAppIds !== [] && ! isset($industryAppIds[$appId])) {
                continue;
            }

            // Hotel Backoffice shares catalogue/inventory modules with retail Backoffice.
            // Only expose it when the hospitality registry module itself is enabled.
            if ($appId === 'hospitality_backoffice' && ! $groupsByModule->has('hospitality')) {
                continue;
            }

            // Hotel POS only when its terminal module is enabled.
            if ($appId === 'hotel_bar_pos' && ! $groupsByModule->has('hotel_bar_pos')) {
                continue;
            }

            // Distribution shares the reports registry with other apps; only show it when
            // the fulfillment (Distribution) module is enabled for the organization.
            if ($appId === 'distribution' && ! $groupsByModule->has('fulfillment')) {
                continue;
            }

            $modules = [];
            foreach ($def['registry_modules'] ?? [] as $registryModule) {
                $group = $groupsByModule->get($registryModule);
                // Manager roles must be able to grant report permissions even when the org
                // has no *.reports ERP children enabled yet (shared reports registry off).
                if (! is_array($group) && $appId === 'manager' && $registryModule === 'reports') {
                    $group = self::buildRegistryModuleGroup('reports');
                }
                if (! is_array($group)) {
                    continue;
                }

                $filtered = self::filterApplicationModuleGroup($group, $def, (string) $registryModule);
                if ($filtered !== null && $gate?->organization()) {
                    $allowed = app(PackageFeatureCatalog::class)
                        ->allowedFeatureSet($gate->organization());
                    $filtered = app(PackageFeatureCatalog::class)
                        ->restrictGroup($filtered, (string) $registryModule, $allowed);
                }
                if ($filtered !== null) {
                    $modules[] = $filtered;
                }
            }

            if ($modules === []) {
                continue;
            }

            if ($appId === 'backoffice' && $gate?->organization()) {
                $modules = BackofficeSections::filterApplicationModules(
                    $modules,
                    BackofficeSections::forOrganization($gate->organization()),
                );
                if ($modules === []) {
                    continue;
                }
            }

            $applications[] = [
                'id' => (string) $appId,
                'label' => (string) ($def['label'] ?? $appId),
                'description' => $def['description'] ?? null,
                'standalone' => (bool) ($def['standalone'] ?? false),
                'modules' => $modules,
            ];
        }

        return $applications;
    }

    /**
     * Build one registry module group for the Roles UI without org-module gating.
     * Used when Manager must expose report permissions independently of *.reports flags.
     *
     * @return array<string, mixed>|null
     */
    public static function buildRegistryModuleGroup(string $moduleKey): ?array
    {
        self::ensureCached();

        $groupDef = config("permission_registry.groups.{$moduleKey}");
        if (! is_array($groupDef)) {
            return null;
        }

        $byCode = app(PermissionCatalog::class)->all()->keyBy('permission_code');
        $features = [];
        foreach ($groupDef['features'] ?? [] as $featureKey => $featureDef) {
            if (! is_array($featureDef)) {
                continue;
            }
            $permissions = [];
            foreach ($featureDef['actions'] ?? [] as $action) {
                $code = "{$moduleKey}.{$featureKey}.{$action}";
                $perm = $byCode->get($code);
                if (! $perm) {
                    continue;
                }
                $permissions[] = [
                    'id' => (int) $perm->id,
                    'permission_code' => $code,
                    'permission_name' => $perm->permission_name,
                    'action' => $action,
                ];
            }
            if ($permissions === []) {
                continue;
            }
            $features[] = [
                'key' => $featureKey,
                'label' => $featureDef['label'] ?? $featureKey,
                'permissions' => $permissions,
            ];
        }

        if ($features === []) {
            return null;
        }

        return [
            'module' => $moduleKey,
            'label' => $groupDef['label'] ?? $moduleKey,
            'features' => $features,
        ];
    }

    /**
     * Optionally keep only selected features for a registry module within an application,
     * and override the module label (e.g. pos till ops under Backoffice).
     *
     * @param  array<string, mixed>  $group
     * @param  array<string, mixed>  $appDef
     * @return array<string, mixed>|null
     */
    protected static function filterApplicationModuleGroup(array $group, array $appDef, string $registryModule): ?array
    {
        $featureAllowList = $appDef['module_features'][$registryModule] ?? null;
        $labelOverride = $appDef['module_labels'][$registryModule] ?? null;

        if (is_array($featureAllowList)) {
            $allowed = array_flip(array_map('strval', $featureAllowList));
            $features = array_values(array_filter(
                $group['features'] ?? [],
                static fn (array $feature): bool => isset($allowed[(string) ($feature['key'] ?? '')]),
            ));
            if ($features === []) {
                return null;
            }
            $group = [...$group, 'features' => $features];
        }

        if (is_string($labelOverride) && $labelOverride !== '') {
            $group['label'] = $labelOverride;
        }

        return $group;
    }

    /** @return array<string, string> Retired permission code => replacement code. */
    public static function legacyPermissionRemaps(): array
    {
        return [
            'mobile.dashboard.view' => 'mobile_sales.dashboard.view',
            'mobile.orders.view' => 'mobile_sales.orders.view',
            'mobile.orders.create' => 'mobile_sales.orders.create',
            'mobile.orders.edit' => 'mobile_sales.orders.edit',
            'mobile.customers.view' => 'mobile_sales.customers.view',
            'mobile.customers.create' => 'mobile_sales.customers.create',
            'mobile.customers.edit' => 'mobile_sales.customers.edit',
            'mobile.catalog.view' => 'mobile_sales.catalog.view',
            'mobile.stock.view' => 'mobile_sales.stock.view',
            'mobile.routes.view' => 'mobile_sales.routes.view',
            'mobile.drivers.view' => 'mobile_driver.deliveries.view',
            'mobile.drivers.deliver' => 'mobile_driver.deliveries.deliver',
            'catalogue.vat_rates.view' => 'pricing_tax.vat_rates.view',
            'catalogue.vat_rates.create' => 'pricing_tax.vat_rates.create',
            'catalogue.vat_rates.edit' => 'pricing_tax.vat_rates.edit',
            'catalogue.vat_rates.delete' => 'pricing_tax.vat_rates.delete',
            'catalogue.price_history.view' => 'pricing_tax.price_history.view',
            'catalogue.kra_invoices.view' => 'pricing_tax.kra_invoices.view',
            'hr.attendance.waive.approve' => 'hr.attendance_waive.approve',
        ];
    }

    /** Move legacy grants and overrides to their replacement permissions. */
    public static function remapLegacyPermissionAssignments(): void
    {
        $map = self::legacyPermissionRemaps();
        $permissions = Permission::query()
            ->whereIn('permission_code', array_merge(array_keys($map), array_values($map)))
            ->pluck('id', 'permission_code');

        foreach ($map as $from => $to) {
            $fromId = $permissions[$from] ?? null;
            $toId = $permissions[$to] ?? null;
            if (! $fromId || ! $toId) {
                continue;
            }

            // Discover candidates without locks so a completed remap never blocks
            // new grants through foreign keys or empty index ranges. Only rows
            // rechecked under locks below may be migrated and deleted.
            $roleIds = DB::table('role_permissions')->where('permission_id', $fromId)
                ->orderBy('role_id')->pluck('role_id')->all();
            $userIds = DB::table('user_permission_overrides')->where('permission_id', $fromId)
                ->orderBy('user_id')->pluck('user_id')->all();
            if ($roleIds === [] && $userIds === []) {
                continue;
            }

            DB::transaction(function () use ($fromId, $toId, $roleIds, $userIds) {
                $changedUserIds = [];
                foreach (array_chunk($userIds, 250) as $userChunk) {
                    $sources = DB::table('user_permission_overrides')
                        ->when(in_array(DB::getDriverName(), ['mysql', 'mariadb'], true), fn ($query) => $query->forceIndex('PRIMARY'))
                        ->whereIn('user_id', $userChunk)->where('permission_id', $fromId)
                        ->orderBy('user_id')->lockForUpdate()->get(['user_id', 'effect']);
                    if ($sources->isEmpty()) {
                        continue;
                    }

                    foreach ($sources->groupBy('effect') as $effect => $overrides) {
                        $rows = $overrides->map(fn ($row) => [
                            'user_id' => (int) $row->user_id,
                            'permission_id' => (int) $toId,
                            'effect' => $effect,
                        ])->all();

                        // A source deny replaces either effect. A source grant only
                        // fills an empty slot, preserving any deny present at write time.
                        $onConflict = $effect === 'deny' ? ['effect'] : ['permission_id'];
                        DB::table('user_permission_overrides')->upsert($rows, ['user_id', 'permission_id'], $onConflict);
                    }
                    $migratedUserIds = $sources->pluck('user_id')->all();
                    DB::table('user_permission_overrides')->whereIn('user_id', $migratedUserIds)
                        ->where('permission_id', $fromId)->delete();
                    array_push($changedUserIds, ...$migratedUserIds);
                }

                $changedRoleIds = [];
                foreach (array_chunk($roleIds, 400) as $roleChunk) {
                    $lockedRoleIds = DB::table('role_permissions')
                        ->when(in_array(DB::getDriverName(), ['mysql', 'mariadb'], true), fn ($query) => $query->forceIndex('PRIMARY'))
                        ->whereIn('role_id', $roleChunk)->where('permission_id', $fromId)
                        ->orderBy('role_id')->lockForUpdate()->pluck('role_id')->all();
                    if ($lockedRoleIds === []) {
                        continue;
                    }

                    // A plain SELECT can see an older transaction snapshot. Always
                    // materialize the replacement for each currently locked source.
                    $rows = array_map(
                        fn ($roleId) => ['role_id' => (int) $roleId, 'permission_id' => (int) $toId],
                        $lockedRoleIds,
                    );
                    // A duplicate is harmless. A missing foreign key must abort
                    // the transaction before any source grants are removed.
                    DB::table('role_permissions')->upsert($rows, ['role_id', 'permission_id'], ['permission_id']);
                    DB::table('role_permissions')->whereIn('role_id', $lockedRoleIds)
                        ->where('permission_id', $fromId)->delete();
                    array_push($changedRoleIds, ...$lockedRoleIds);
                }

                DB::afterCommit(function () use ($changedRoleIds, $changedUserIds) {
                    foreach ($changedUserIds as $userId) {
                        foreach (['grant', 'deny'] as $effect) {
                            Cache::forget('user_permission_overrides:'.$userId.':'.$effect);
                            request()->attributes->remove('user_permission_service.user_permission_overrides.'.$userId.'.'.$effect);
                        }
                    }
                    self::forgetRolePermissionCaches($changedRoleIds);
                });
            });
        }
    }

    /** Org administrators should always be able to give discounts directly. */
    public static function ensureDiscountGiveForAdminRoles(): void
    {
        self::ensureCodesForAdminRoles(['sales.discounts.give']);
    }

    /** Org administrators should be able to approve discount requests. */
    public static function ensureSalesOrderApproveForAdminRoles(): void
    {
        self::ensureCodesForAdminRoles(['sales.orders.approve']);
    }

    /** Org administrators should be able to approve discount requests. */
    public static function ensureDiscountApprovalsForAdminRoles(): void
    {
        self::ensureCodesForAdminRoles(['admin.discount_approvals.approve']);
    }

    /** Org administrators should be able to approve LPO requests. */
    public static function ensureLpoApproveForAdminRoles(): void
    {
        self::ensureCodesForAdminRoles(['purchasing.lpo.approve']);
    }

    /** Administrator roles should be able to zero stocks before a stock take count. */
    public static function ensureStockTakeResetForAdminRoles(): void
    {
        self::ensureCodesForAdminRoles(['inventory.stock_take.reset']);
    }

    /**
     * Attach industry-catalog codes to Administrator roles only (skip orphans).
     *
     * @param  list<string>  $codes
     */
    protected static function ensureCodesForAdminRoles(array $codes): void
    {
        $industryCodes = array_flip(IndustryRegistry::permissionCodesForAllIndustries());
        $roleIds = Role::query()
            ->whereIn('role_name', ['Administrator', 'Admin'])
            ->pluck('id');

        if ($roleIds->isEmpty()) {
            return;
        }

        $codes = array_values(array_filter($codes, static fn (string $code) => isset($industryCodes[$code])));
        $permissionIds = Permission::query()->whereIn('permission_code', $codes)->pluck('id');
        self::grantMissingRolePermissions($roleIds->all(), $permissionIds->all());
    }

    /**
     * Notifications were previously ungated; grant view to any role that already
     * has business-summary access so existing backoffice users keep the link.
     */
    public static function ensureNotificationsForBackofficeRoles(): void
    {
        $notificationId = Permission::query()
            ->where('permission_code', 'admin.notifications.view')
            ->value('id');
        $overviewId = Permission::query()
            ->where('permission_code', 'dashboard.overview.view')
            ->value('id');

        if (! $notificationId || ! $overviewId) {
            return;
        }

        $roleIds = DB::table('role_permissions')
            ->where('permission_id', $overviewId)
            ->pluck('role_id');

        $adminRoleIds = Role::query()
            ->whereIn('role_name', ['Administrator', 'Admin'])
            ->pluck('id');

        self::grantMissingRolePermissions($roleIds->merge($adminRoleIds)->all(), [(int) $notificationId]);
    }

    /** Grant shop-debtor queue permissions to Administrator / Admin roles. */
    public static function ensureShopDebtorsForAdminRoles(): void
    {
        $shopDebtorsIds = Permission::query()
            ->whereIn('permission_code', ShopDebtorsPermissions::allViewPermissionCodes())
            ->pluck('id');

        if ($shopDebtorsIds->isEmpty()) {
            return;
        }

        $adminRoleIds = Role::query()
            ->whereIn('role_name', ['Administrator', 'Admin'])
            ->pluck('id');

        self::grantMissingRolePermissions($adminRoleIds->all(), $shopDebtorsIds->all());
    }

    /** Grant Centrix Payments permissions to Administrator / Admin roles. */
    public static function ensureCentrixPaymentsForAdminRoles(): void
    {
        $permissionIds = Permission::query()
            ->where('module', 'centrix_payments')
            ->pluck('id');

        if ($permissionIds->isEmpty()) {
            return;
        }

        $adminRoleIds = Role::query()
            ->whereIn('role_name', ['Administrator', 'Admin'])
            ->pluck('id');

        self::grantMissingRolePermissions($adminRoleIds->all(), $permissionIds->all());
    }

    /** Copy legacy customers.* shop-debtors grants onto shop_debtors.* queue permissions. */
    public static function migrateLegacyShopDebtorsPermissions(): void
    {
        $legacyToNew = [
            'customers.shop_debtors.view' => ShopDebtorsPermissions::allViewPermissionCodes(),
            'customers.shop_debtors_unpaid.view' => [ShopDebtorsPermissions::permissionCodeForBucket('unpaid')],
            'customers.shop_debtors_partial.view' => [ShopDebtorsPermissions::permissionCodeForBucket('partial')],
            'customers.shop_debtors_paid.view' => [ShopDebtorsPermissions::permissionCodeForBucket('paid')],
        ];

        foreach ($legacyToNew as $legacyCode => $newCodes) {
            $legacyId = Permission::query()->where('permission_code', $legacyCode)->value('id');
            if (! $legacyId) {
                continue;
            }

            $newIds = Permission::query()->whereIn('permission_code', $newCodes)->pluck('id');
            if ($newIds->isEmpty()) {
                continue;
            }

            $roleIds = DB::table('role_permissions')
                ->where('permission_id', $legacyId)
                ->pluck('role_id');

            self::grantMissingRolePermissions($roleIds->all(), $newIds->all());
        }
    }

    /**
     * Backoffice Collect payment (complete remaining / partial balances) for POS cashier roles.
     */
    public static function ensureCollectPaymentForPosCashierRoles(): void
    {
        $collectId = Permission::query()
            ->where('permission_code', 'sales.collect_payment.create')
            ->value('id');
        $checkoutId = Permission::query()
            ->where('permission_code', 'pos.checkout.create')
            ->value('id');

        if (! $collectId || ! $checkoutId) {
            return;
        }

        // Only roles that already have POS checkout — do not force-attach by role name,
        // or an intentional Cashier permission sync/clear is undone on the next matrix read.
        $roleIds = DB::table('role_permissions')
            ->where('permission_id', $checkoutId)
            ->pluck('role_id');

        self::grantMissingRolePermissions($roleIds->all(), [(int) $collectId]);
    }

    /**
     * Grant additional time-attendance navigation pages to roles that already
     * have core attendance or HR view permissions. Safe to call repeatedly.
     *
     * @return int Number of role_permission rows inserted (0 when already complete).
     */
    public static function ensureHrTimeAttendancePagesForExistingRoles(): int
    {
        self::ensureRegistryPermissions();

        $map = [
            'hr.attendance.view' => [
                'hr.attendance_history.view',
                'hr.missed_punches.view',
                'hr.duplicate_punches.view',
                'hr.absents.view',
                'hr.lateness.view',
            ],
            'hr.view' => [
                'hr.absents.view',
                'hr.missed_punches.view',
                'hr.duplicate_punches.view',
                'hr.attendance_history.view',
                'hr.lateness.view',
                'hr.pending_overtime.view',
                'hr.shifts.view',
            ],
        ];

        // Collect all permission codes we need to resolve to IDs.
        $codes = [];
        foreach ($map as $trigger => $adds) {
            $codes[] = $trigger;
            foreach ($adds as $c) {
                $codes[] = $c;
            }
        }

        $permissions = Permission::query()
            ->whereIn('permission_code', array_values(array_unique($codes)))
            ->pluck('id', 'permission_code');

        $inserted = 0;
        foreach ($map as $trigger => $adds) {
            $triggerId = $permissions[$trigger] ?? null;
            if (! $triggerId) {
                continue;
            }

            $roleIds = DB::table('role_permissions')
                ->where('permission_id', $triggerId)
                ->pluck('role_id');
            $permissionIds = [];
            foreach ($adds as $code) {
                if (isset($permissions[$code])) {
                    $permissionIds[] = (int) $permissions[$code];
                }
            }

            $inserted += self::grantMissingRolePermissions($roleIds->all(), $permissionIds);
        }

        return $inserted;
    }
}
