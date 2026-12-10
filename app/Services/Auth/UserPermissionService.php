<?php

namespace App\Services\Auth;

use App\Models\Organization;
use App\Models\Permission;
use App\Models\PlatformSubscription;
use App\Models\User;
use App\Services\Erp\CapabilityGate;
use App\Services\Erp\PermissionMatrixService;
use App\Services\Platform\BillingPolicy;
use App\Services\Platform\FreePlanAccess;
use App\Services\Platform\OrganizationLicenseService;
use App\Services\Platform\PackageFeatureCatalog;
use App\Support\SalesOrderQueuePermissions;
use App\Support\ShopDebtorsPermissions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UserPermissionService
{
    /**
     * Request-scoped permission catalog. Resolved lazily via app() so existing
     * `new UserPermissionService()` call sites (if any) keep working.
     */
    private function catalog(): PermissionCatalog
    {
        return app(PermissionCatalog::class);
    }

    /** @return list<int> */
    public function rolePermissionIds(?int $roleId): array
    {
        if (! $roleId) {
            return [];
        }

        return $this->rememberRequest('role_permission_ids.'.$roleId, function () use ($roleId) {
            return Cache::remember(
                'role_permission_ids:'.$roleId,
                300,
                fn () => DB::table('role_permissions')
                    ->where('role_id', $roleId)
                    ->pluck('permission_id')
                    ->map(fn ($id) => (int) $id)
                    ->values()
                    ->all(),
            );
        });
    }

    /** @return list<int> */
    public function mobileRolePermissionIds(?int $roleId): array
    {
        if (! $roleId) {
            return [];
        }

        return $this->rememberRequest('mobile_role_permission_ids.'.$roleId, function () use ($roleId) {
            return DB::table('mobile_role_permissions')
                ->where('role_id', $roleId)
                ->pluck('permission_id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all();
        });
    }

    /** @return list<int> */
    public function grantIds(int $userId): array
    {
        return $this->overrideIds($userId, 'grant');
    }

    /** @return list<int> */
    public function denyIds(int $userId): array
    {
        return $this->overrideIds($userId, 'deny');
    }

    /** @return list<int> */
    protected function overrideIds(int $userId, string $effect): array
    {
        return $this->rememberRequest('user_permission_overrides.'.$userId.'.'.$effect, function () use ($userId, $effect) {
            return Cache::remember(
                'user_permission_overrides:'.$userId.':'.$effect,
                120,
                fn () => DB::table('user_permission_overrides')
                    ->where('user_id', $userId)
                    ->where('effect', $effect)
                    ->pluck('permission_id')
                    ->map(fn ($id) => (int) $id)
                    ->values()
                    ->all(),
            );
        });
    }

    /** @return list<int> */
    public function roleAssignedPermissionIds(User $user): array
    {
        return $this->rememberRequest('role_assigned_permission_ids.'.$user->id, function () use ($user) {
            $mobilePermissionIds = array_flip(PermissionMatrixService::mobileAppPermissionIds());
            $roleIds = collect($this->rolePermissionIds($user->role_id))
                ->reject(fn (int $id) => isset($mobilePermissionIds[$id]));
            $grants = collect($this->grantIds((int) $user->id))
                ->reject(fn (int $id) => isset($mobilePermissionIds[$id]));
            $denies = collect($this->denyIds((int) $user->id))
                ->reject(fn (int $id) => isset($mobilePermissionIds[$id]));

            if ($this->isCentrixAsMobileRequest()) {
                $roleIds = $roleIds->merge($this->mobileRolePermissionIds($user->role_id));
            }

            return $roleIds
                ->merge($grants)
                ->diff($denies)
                ->unique()
                ->values()
                ->map(fn ($id) => (int) $id)
                ->all();
        });
    }

    /** @return list<int> */
    public function effectivePermissionIds(User $user): array
    {
        return $this->rememberRequest('effective_permission_ids.'.$user->id, function () use ($user) {
            // Platform super-admins bypass RBAC. Org admins (`is_admin`) do not — their
            // feature access comes from the role matrix (plus Administration auto-grants).
            if ($user->is_super_admin) {
                return $this->catalog()->allIds();
            }

            $mobilePermissionIds = array_flip(PermissionMatrixService::mobileAppPermissionIds());
            $roleIds = collect($this->rolePermissionIds($user->role_id))
                ->reject(fn (int $id) => isset($mobilePermissionIds[$id]));
            $grants = collect($this->grantIds((int) $user->id))
                ->reject(fn (int $id) => isset($mobilePermissionIds[$id]));
            $denies = collect($this->denyIds((int) $user->id))
                ->reject(fn (int $id) => isset($mobilePermissionIds[$id]));

            if ($this->isCentrixAsMobileRequest()) {
                $roleIds = $roleIds->merge($this->mobileRolePermissionIds($user->role_id));
            }

            return $roleIds
                ->merge($grants)
                ->diff($denies)
                ->unique()
                ->values()
                ->map(fn ($id) => (int) $id)
                ->all();
        });
    }

    /**
     * @template T
     * @param  callable(): T  $callback
     * @return T
     */
    protected function rememberRequest(string $key, callable $callback): mixed
    {
        $attrKey = 'user_permission_service.'.$key;
        try {
            $request = request();
            if ($request->attributes->has($attrKey)) {
                return $request->attributes->get($attrKey);
            }
            $value = $callback();
            $request->attributes->set($attrKey, $value);

            return $value;
        } catch (\Throwable) {
            return $callback();
        }
    }

    protected function permissionIdByCode(string $permissionCode): ?int
    {
        return $this->catalog()->idByCode($permissionCode);
    }

    protected function permissionByCode(string $permissionCode): ?Permission
    {
        return $this->catalog()->byCode($permissionCode);
    }

    public function hasPermission(
        User $user,
        string $permissionCode,
        ?CapabilityGate $gate = null,
        bool $allowMobileCardOverride = true,
    ): bool
    {
        if ($user->is_super_admin) {
            return true;
        }

        // Org admins always retain Administration access so they can fix roles/users.
        // Operational Backoffice / POS / etc. require an explicit role grant.
        if ($user->is_admin && $this->orgAdminAutoGrantsPermission($permissionCode, $gate)) {
            return true;
        }

        if ($allowMobileCardOverride && $this->hasCentrixMobileCardPermissionOverride($user)) {
            return $this->permissionAllowedByGate($user, $permissionCode, $gate);
        }

        if ($this->hasDirectPermission($user, $permissionCode)) {
            return $this->permissionAllowedByGate($user, $permissionCode, $gate);
        }

        foreach (config('permission_aliases', []) as $capability => $capabilityAliases) {
            if (
                in_array($permissionCode, $capabilityAliases, true)
                && $this->hasDirectPermission($user, (string) $capability)
            ) {
                return $this->permissionAllowedByGate($user, $permissionCode, $gate);
            }
        }

        if (
            preg_match('/^shop_debtors\.(unpaid|partial|paid)\.view$/', $permissionCode, $matches) === 1
            && $this->hasLegacyShopDebtorsGrant($user, (string) $matches[1])
        ) {
            return $this->permissionAllowedByGate($user, $permissionCode, $gate);
        }

        if (
            preg_match('/^sales\.order_queue_.+\.view$/', $permissionCode) === 1
            && $this->hasDirectPermission($user, 'sales.orders.view')
        ) {
            return $this->permissionAllowedByGate($user, 'sales.orders.view', $gate);
        }

        $aliases = config('permission_aliases', []);

        foreach ($aliases[$permissionCode] ?? [] as $aliasCode) {
            if ($this->hasDirectPermission($user, $aliasCode)) {
                return $this->permissionAllowedByGate($user, $aliasCode, $gate);
            }
        }

        if ($gate !== null && $this->managerSessionGrantsPermission($user, $permissionCode, $gate)) {
            return true;
        }

        return false;
    }

    protected function hasCentrixMobileCardPermissionOverride(User $user): bool
    {
        $request = request();
        $token = \App\Support\SanctumTokenResolver::fromRequest($request);

        return (int) $request->attributes->get('centrix_as_mobile_card_user_id', 0) === (int) $user->getKey()
            && $token?->login_channel === 'centrix_as_mobile'
            && (int) $token->tokenable_id === (int) $user->getKey();
    }

    protected function isCentrixAsMobileRequest(): bool
    {
        $request = request();
        $channel = strtolower(trim((string) $request->attributes->get('login_channel', '')));
        if ($channel === '') {
            $channel = strtolower((string) \App\Support\SanctumTokenResolver::fromRequest($request)?->login_channel);
        }

        return $channel === 'centrix_as_mobile';
    }

    /**
     * Org-admin shortcut: Administration shell permissions only.
     * Does not unlock catalogue/sales/inventory/etc. (those follow the role matrix).
     * Explicit approve rights (e.g. discount approvals) still require a role grant.
     */
    protected function orgAdminAutoGrantsPermission(string $permissionCode, ?CapabilityGate $gate): bool
    {
        if (in_array($permissionCode, ['admin.view', 'admin.manage'], true)) {
            return $gate === null || $gate->enabled('admin');
        }

        // Approvals stay role-assigned even for org admins.
        if (str_ends_with($permissionCode, '.approve')) {
            return false;
        }

        // KRA device logs are an explicit Administration feature — not an org-admin default.
        if (str_starts_with($permissionCode, 'admin.kra_responses')) {
            return false;
        }

        $permission = $this->catalog()->byCode($permissionCode);

        if (! $permission) {
            return false;
        }

        $module = (string) $permission->module;

        if ($module === 'admin') {
            if ($gate === null) {
                return true;
            }

            return PermissionMatrixService::permissionModuleEnabled(
                $permissionCode,
                'admin',
                $gate,
            );
        }

        // The driving-school owner administers its own staff, salaries, users and branches.
        if ($module === 'driving') {
            if ($gate === null) {
                return true;
            }

            return $gate->enabled('driving')
                && PermissionMatrixService::permissionModuleEnabled($permissionCode, 'driving', $gate);
        }

        // Standalone Centrix Payments tenants: org admins configure channels without a full role matrix grant.
        if ($module === 'centrix_payments') {
            if ($gate === null) {
                return true;
            }
            if (! $gate->centrixPaymentsPlatformEnabled()) {
                return false;
            }

            return PermissionMatrixService::permissionModuleEnabled(
                $permissionCode,
                'centrix_payments',
                $gate,
            );
        }

        return false;
    }

    /**
     * Role/direct grants still require the permission's ERP module to be org-enabled
     * when a capability gate is supplied (matches admin filtering + API middleware).
     */
    protected function permissionAllowedByGate(User $user, string $permissionCode, ?CapabilityGate $gate): bool
    {
        if ($gate === null) {
            return true;
        }

        $tokenChannel = strtolower((string) ($user->currentAccessToken()?->login_channel ?? ''));
        $asMobileTillPermissions = [
            'pos.till',
            'pos.checkout.create',
            'pos.terminal.view',
        ];
        if (
            in_array($permissionCode, $asMobileTillPermissions, true)
            && $tokenChannel === 'centrix_as_mobile'
            && $gate->centrixAsMobileEnabled()
            && \App\Services\Erp\FloatSessionValidator::forUser($user)->requireAsMobileTillFloat()
        ) {
            return true;
        }

        $permission = $this->catalog()->byCode($permissionCode);

        if (! $permission) {
            return true;
        }

        return PermissionMatrixService::permissionModuleEnabled(
            $permissionCode,
            (string) $permission->module,
            $gate,
        );
    }

    /** Whether the user holds a feature permission on their role/overrides (no capability aliases). */
    public function hasAssignedPermission(User $user, string $permissionCode): bool
    {
        return $this->hasRoleAssignedPermission($user, $permissionCode);
    }

    public function hasRoleAssignedPermission(User $user, string $permissionCode): bool
    {
        $permissionId = $this->catalog()->idByCode($permissionCode);

        if (! $permissionId) {
            return false;
        }

        return in_array($permissionId, $this->roleAssignedPermissionIds($user), true);
    }

    /** Managers who may approve or reject sales order cancellation requests. */
    public function canApproveSalesOrders(User $user): bool
    {
        return $this->hasRoleAssignedPermission($user, 'sales.orders.approve');
    }

    /** Managers who may approve or reject discount approval requests. */
    public function canApproveDiscountRequests(User $user): bool
    {
        return $this->hasRoleAssignedPermission($user, 'admin.discount_approvals.approve')
            || $this->hasRoleAssignedPermission($user, 'sales.orders.approve');
    }

    /** True when the user holds any role-assigned permission that expands to the capability alias. */
    public function hasAssignedCapability(User $user, string $capability): bool
    {
        foreach (config('permission_aliases', [])[$capability] ?? [] as $code) {
            if ($this->hasRoleAssignedPermission($user, (string) $code)) {
                return true;
            }
        }

        return false;
    }

    public function canApproveLeaveRequests(User $user): bool
    {
        return $this->hasRoleAssignedPermission($user, 'hr.leave.approve')
            || $this->hasAssignedCapability($user, 'hr.manage');
    }

    public function canApprovePayrollRuns(User $user): bool
    {
        return $this->hasRoleAssignedPermission($user, 'hr.payroll.approve')
            || $this->hasAssignedCapability($user, 'hr.manage');
    }

    public function canApproveCashAdvances(User $user): bool
    {
        return $this->hasRoleAssignedPermission($user, 'hr.cash_advances.approve')
            || $this->hasAssignedCapability($user, 'hr.manage');
    }

    public function canApprovePendingOvertime(User $user): bool
    {
        return $this->hasRoleAssignedPermission($user, 'hr.pending_overtime.approve')
            || $this->hasAssignedCapability($user, 'hr.manage');
    }

    /** @return Collection<int, User> */
    public function usersWhoCanApprovePendingOvertime(int $organizationId): Collection
    {
        return User::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->get()
            ->filter(fn (User $user) => $this->canApprovePendingOvertime($user))
            ->values();
    }

    public function canApproveLatenessWaivers(User $user): bool
    {
        // Dedicated waive approve permission (Roles → Human resources / Lateness waivers — Approve).
        // Also honor the legacy dotted code and the hr.manage capability itself — not every
        // HR feature grant (leave.approve etc.), so clerks can request without self-approving.
        return $this->hasRoleAssignedPermission($user, 'hr.attendance_waive.approve')
            || $this->hasRoleAssignedPermission($user, 'hr.attendance.waive.approve')
            || $this->hasRoleAssignedPermission($user, 'hr.manage');
    }

    /** @return Collection<int, User> */
    public function usersWhoCanApproveLatenessWaivers(int $organizationId): Collection
    {
        return User::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->get()
            ->filter(fn (User $user) => $this->canApproveLatenessWaivers($user))
            ->values();
    }

    /** @return Collection<int, User> */
    public function usersWhoCanApproveLeaveRequests(int $organizationId): Collection
    {
        return User::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->get()
            ->filter(fn (User $user) => $this->canApproveLeaveRequests($user))
            ->values();
    }

    /** @return Collection<int, User> */
    public function usersWhoCanApproveCashAdvances(int $organizationId): Collection
    {
        return User::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->get()
            ->filter(fn (User $user) => $this->canApproveCashAdvances($user))
            ->values();
    }

    /** @return Collection<int, User> */
    public function usersWhoCanApprovePayrollRuns(int $organizationId): Collection
    {
        return User::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->get()
            ->filter(fn (User $user) => $this->canApprovePayrollRuns($user))
            ->values();
    }

    public function canApproveOrderCancellations(User $user): bool
    {
        return $this->canApproveSalesOrders($user)
            || $this->hasAssignedCapability($user, 'sales.manage');
    }

    public function canDirectCancelOrders(User $user): bool
    {
        return (bool) $user->is_admin
            || $this->hasPermission($user, 'sales.manage');
    }

    /** Managers who may re-edit or revise another user's sales order. */
    public function canEditOthersSalesOrders(User $user, ?CapabilityGate $gate = null): bool
    {
        return $this->hasPermission($user, 'sales.orders.edit', $gate)
            || $this->hasPermission($user, 'sales.manage', $gate);
    }

    public function canApproveSupplierReturns(User $user): bool
    {
        return $this->hasAssignedCapability($user, 'purchasing.manage');
    }

    public function canApproveCustomerReturns(User $user): bool
    {
        // Org admins and sales managers may approve (and therefore self-approve on create).
        return (bool) $user->is_admin
            || $this->hasAssignedCapability($user, 'sales.manage')
            || $this->hasPermission($user, 'sales.manage');
    }

    public function canApproveInventoryOperations(User $user): bool
    {
        return $this->hasRoleAssignedPermission($user, 'inventory.manage')
            || $this->hasRoleAssignedPermission($user, 'inventory.stock_take.approve');
    }

    public function canApproveStockTakeCompletions(User $user): bool
    {
        return $this->hasRoleAssignedPermission($user, 'inventory.stock_take.approve')
            || $this->hasRoleAssignedPermission($user, 'inventory.manage');
    }

    public function canApproveJournalEntries(User $user): bool
    {
        return $this->hasRoleAssignedPermission($user, 'accounting.journal_entries.approve')
            || $this->hasRoleAssignedPermission($user, 'accounting.manage');
    }

    public function canApproveExpenses(User $user): bool
    {
        return $this->hasRoleAssignedPermission($user, 'accounting.manage');
    }

    public function canApproveLpoRequests(User $user): bool
    {
        return $this->hasRoleAssignedPermission($user, 'purchasing.lpo.approve')
            || $this->hasAssignedCapability($user, 'purchasing.manage');
    }

    public function canDirectInventoryAction(User $user): bool
    {
        return (bool) $user->is_admin || $this->hasRoleAssignedPermission($user, 'inventory.manage');
    }

    /** Direct inventory manage (role-assigned capability), not create-only alias children. */
    public function canDirectManageInventory(User $user): bool
    {
        return (bool) $user->is_admin
            || $this->hasRoleAssignedPermission($user, 'inventory.manage')
            || $this->hasRoleAssignedPermission($user, 'inventory.stock_take.approve');
    }

    /** Explicit approval rights for UI and API (no capability-alias expansion). */
    /** @return array<string, bool> */
    public function approvalCapabilitiesForUser(User $user): array
    {
        return [
            'discount_requests' => $this->canApproveDiscountRequests($user),
            'sales_orders' => $this->canApproveSalesOrders($user),
            'order_cancellations' => $this->canApproveOrderCancellations($user),
            'leave_requests' => $this->canApproveLeaveRequests($user),
            'lateness_waivers' => $this->canApproveLatenessWaivers($user),
            'payroll_runs' => $this->canApprovePayrollRuns($user),
            'cash_advances' => $this->canApproveCashAdvances($user),
            'pending_overtime' => $this->canApprovePendingOvertime($user),
            'supplier_returns' => $this->canApproveSupplierReturns($user),
            'customer_returns' => $this->canApproveCustomerReturns($user),
            'inventory_operations' => $this->canApproveInventoryOperations($user),
            'stock_take_completions' => $this->canApproveStockTakeCompletions($user),
            'journal_entries' => $this->canApproveJournalEntries($user),
            'expenses' => $this->canApproveExpenses($user),
            'lpo_requests' => $this->canApproveLpoRequests($user),
            'direct_cancel_orders' => $this->canDirectCancelOrders($user),
            'direct_inventory_actions' => $this->canDirectInventoryAction($user),
        ];
    }

    /** Staff who may apply discounts directly without approval workflow or reason. */
    public function canGiveDiscountDirectly(User $user): bool
    {
        return $this->hasRoleAssignedPermission($user, 'sales.discounts.give');
    }

    protected function hasDirectPermission(User $user, string $permissionCode): bool
    {
        // Route through byCode() rather than idByCode() so the model is cached.
        // The gated call site (permissionAllowedByGate -> catalog->byCode) hits
        // the same cache entry in the same request without a second query.
        $permission = $this->catalog()->byCode($permissionCode);

        if ($permission === null) {
            return false;
        }

        return in_array((int) $permission->id, $this->effectivePermissionIds($user), true);
    }

    protected function hasLegacyShopDebtorsGrant(User $user, string $bucket): bool
    {
        $bucket = ShopDebtorsPermissions::normalizeBucket($bucket);
        $legacyCodes = [
            'customers.shop_debtors.view',
            'customers.shop_debtors_unpaid.view',
            'customers.shop_debtors_partial.view',
            'customers.shop_debtors_paid.view',
            "customers.shop_debtors_{$bucket}.view",
        ];

        foreach (array_unique($legacyCodes) as $code) {
            if ($this->hasDirectPermission($user, $code)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, bool> Feature permission codes assigned to the user (no capability alias expansion). */
    public function directPermissionMapForUser(User $user, ?CapabilityGate $gate = null): array
    {
        $permissions = $this->catalog()->forIds($this->roleAssignedPermissionIds($user));

        if ($gate !== null) {
            $permissions = $permissions->filter(
                fn (Permission $permission) => PermissionMatrixService::isRegistryModuleEnabled(
                    (string) $permission->module,
                    $gate,
                ),
            );
        }

        $map = [];
        foreach ($permissions as $permission) {
            $map[(string) $permission->permission_code] = true;
        }

        return $map;
    }

    /** @return array<string, bool> Mobile-app role grants, independent of Web role grants. */
    public function mobilePermissionMapForUser(User $user, ?CapabilityGate $gate = null): array
    {
        $permissions = $this->catalog()->forIds($this->mobileRolePermissionIds($user->role_id));

        if ($gate !== null) {
            $permissions = $permissions->filter(
                fn (Permission $permission) => PermissionMatrixService::isRegistryModuleEnabled(
                    (string) $permission->module,
                    $gate,
                ),
            );
        }

        $map = [];
        foreach ($permissions as $permission) {
            $map[(string) $permission->permission_code] = true;
        }

        return $map;
    }

    /** @return array<string, bool> Role-assigned feature codes for accurate sidebar / nav visibility. */
    public function navigationPermissionMapForUser(User $user, ?CapabilityGate $gate = null): array
    {
        $direct = $this->directPermissionMapForUser($user, $gate);
        $map = $this->expandGrantedHrCapabilities($direct);
        $map = $this->expandGrantedAdminCapabilities($map);
        $map = $this->expandCapabilityAliases($map);
        $map = $this->expandNavigationDashboardPermissions($map);
        // Do NOT expand sales.orders.view → every sales.order_queue_*.view here.
        // Sidebar queue links require the explicit queue grant from the Roles matrix.

        if ($user->is_super_admin && $gate !== null) {
            $map = $this->grantOrgAdminEnabledModulePermissions($map, $gate);
        } elseif ($user->is_admin && $gate !== null) {
            $map = $this->grantOrgAdminAdministrationPermissions($map, $gate);
            $map = $this->grantOrgAdminDrivingPermissions($map, $gate);
            $map = $this->grantOrgAdminCentrixPaymentsPermissions($map, $gate);
            // Org admins must always unlock enabled application shells (Hotel POS /
            // Hotel Backoffice / retail POS / …) even when the shared Administrator
            // role was provisioned before hospitality existed.
            $map = $this->grantOrgAdminEnabledApplicationEntryPermissions($map, $gate);
        }

        return $map;
    }

    /** @return array<string, bool> */
    public function permissionMapForUser(User $user, ?CapabilityGate $gate = null): array
    {
        $direct = $this->directPermissionMapForUser($user, $gate);
        $map = $this->expandGrantedHrCapabilities($direct);
        $map = $this->expandGrantedAdminCapabilities($map);
        $map = $this->expandCapabilityAliases($map);
        $map = $this->expandNavigationDashboardPermissions($map);
        $map = $this->expandLegacySalesOrderQueueView($map);
        // Mirror hasPermission('sales.create'|'driver.mobile') for mobile app UI codes.
        $map = $this->expandMobileBundlePermissions($map);

        if ($user->is_super_admin && $gate !== null) {
            $map = $this->grantOrgAdminEnabledModulePermissions($map, $gate);
            $map = $this->grantOrgAdminMobileAppPermissions($map, $gate);
        } elseif ($user->is_admin && $gate !== null) {
            // Org admins keep Administration; finer feature rights follow the role matrix.
            // Enabled application shells are unlocked via entry permissions below.
            $map = $this->grantOrgAdminAdministrationPermissions($map, $gate);
            $map = $this->grantOrgAdminDrivingPermissions($map, $gate);
            $map = $this->grantOrgAdminCentrixPaymentsPermissions($map, $gate);
            $map = $this->grantOrgAdminEnabledApplicationEntryPermissions($map, $gate);
        }

        if ($gate !== null) {
            $map = $this->grantManagerAppBundlePermissions($map, $gate);
        }

        if (! $user->is_super_admin && $gate?->organization()) {
            $map = $this->applyPackageFeatureCeiling($map, $gate->organization());
        }

        return $map;
    }

    /**
     * Package 1 limits features while access is free or expired.
     * A paid or trial package limits features from that plan.
     *
     * @param  array<string, bool>  $map
     * @return array<string, bool>
     */
    protected function applyPackageFeatureCeiling(array $map, Organization $org): array
    {
        $catalog = app(PackageFeatureCatalog::class);
        $licenses = app(OrganizationLicenseService::class);
        $mode = $this->packageCeilingMode($licenses, $org);
        if (in_array($mode, ['free', 'expired'], true)) {
            $industry = app(FreePlanAccess::class)->industryFor($org);
            $features = app(FreePlanAccess::class)->stored()[$industry]['feature_keys'] ?? [];
            $allowed = [];
            foreach (is_array($features) ? $features : [] as $featureIds) {
                foreach ((array) $featureIds as $featureId) {
                    $featureId = trim((string) $featureId);
                    if ($featureId !== '') {
                        $allowed[$featureId] = true;
                    }
                }
            }
            // Keep features for applications the org explicitly enabled (beyond Package 1 / setup type).
            $allowed = $catalog->expandAllowedWithOrganizationApplications($allowed, $org);
            if ($allowed !== []) {
                return $catalog->filterMapToFeatures($map, $allowed);
            }
        }

        return $catalog->filterPermissionMap($map, $org);
    }

    protected function packageCeilingMode(OrganizationLicenseService $licenses, Organization $org): string
    {
        if ($licenses->isPlatformOrganization($org)) {
            return 'full';
        }

        $license = $licenses->resolveForOrganization($org) ?? [
            'status' => 'missing',
            'is_trial' => false,
            'starts_at' => null,
            'expires_at' => null,
            'token_balance' => $licenses->tokenBalanceFor($org),
            'tokens_enabled' => app(BillingPolicy::class)->tokensEnabled(),
        ];

        return $licenses->accessMode($license);
    }

    /**
     * Legacy `admin.view` / `admin.manage` bundles expand to Administration screens.
     * KRA device logs are not part of that bundle — assign admin.kra_responses.view explicitly.
     *
     * @param  array<string, bool>  $directMap
     * @return array<string, bool>
     */
    protected function expandGrantedAdminCapabilities(array $directMap): array
    {
        $aliases = config('permission_aliases', []);
        $map = $directMap;
        foreach (['admin.view', 'admin.manage'] as $capability) {
            if (! ($directMap[$capability] ?? false)) {
                continue;
            }
            foreach ($aliases[$capability] ?? [] as $alias) {
                if (is_string($alias) && $alias !== '') {
                    $map[$alias] = true;
                }
            }
        }

        return $map;
    }

    /**
     * Expose dashboard / home nav codes when a parent capability is granted.
     * Does not grant sibling feature permissions — sidebar stays aligned with the role.
     *
     * @param  array<string, bool>  $map
     * @return array<string, bool>
     */
    protected function expandNavigationDashboardPermissions(array $map): array
    {
        foreach (config('permission_aliases', []) as $capability => $aliases) {
            if (! ($map[$capability] ?? false)) {
                continue;
            }

            foreach ($aliases as $alias) {
                if (! is_string($alias) || $alias === '') {
                    continue;
                }
                if (
                    str_starts_with($alias, 'dashboard.')
                    || str_starts_with($alias, 'accounting.dashboard.')
                    || str_starts_with($alias, 'mobile_sales.dashboard.')
                    || str_starts_with($alias, 'mobile_manager.dashboard.')
                    || str_starts_with($alias, 'fulfillment.overview.')
                ) {
                    $map[$alias] = true;
                }
            }
        }

        return $map;
    }

    /**
     * Platform super-admins receive every feature permission for enabled registry modules.
     *
     * @param  array<string, bool>  $map
     * @return array<string, bool>
     */
    protected function grantOrgAdminEnabledModulePermissions(array $map, CapabilityGate $gate): array
    {
        foreach ($this->catalog()->all() as $permission) {
            if (! PermissionMatrixService::permissionModuleEnabled(
                (string) $permission->permission_code,
                (string) $permission->module,
                $gate,
            )) {
                continue;
            }

            $map[(string) $permission->permission_code] = true;
        }

        $map = $this->expandCapabilityAliases($map);

        return $this->expandLegacySalesOrderQueueView($map);
    }

    /**
     * Org administrators retain Administration (users, roles, company, settings).
     * Operational modules are not auto-granted — assign them on the role matrix.
     * Approve rights stay role-assigned.
     *
     * @param  array<string, bool>  $map
     * @return array<string, bool>
     */
    protected function grantOrgAdminAdministrationPermissions(array $map, CapabilityGate $gate): array
    {
        if (! $gate->enabled('admin')) {
            return $map;
        }

        foreach ($this->catalog()->forModule('admin') as $permission) {
            $code = (string) $permission->permission_code;
            if (str_ends_with($code, '.approve')) {
                continue;
            }
            if (str_starts_with($code, 'admin.kra_responses')) {
                continue;
            }
            if (! PermissionMatrixService::permissionModuleEnabled($code, 'admin', $gate)) {
                continue;
            }

            $map[$code] = true;
        }

        $map['admin.view'] = true;
        $map['admin.manage'] = true;

        return $this->expandCapabilityAliases($map);
    }

    /**
     * The driving-school application carries its own access management (staff,
     * salaries, users, roles, branches, settings). Org administrators own the
     * school, so they receive the whole catalog when Driving is enabled; staff
     * accounts still follow their assigned role matrix.
     */
    protected function grantOrgAdminDrivingPermissions(array $map, CapabilityGate $gate): array
    {
        if (! $gate->enabled('driving')) {
            return $map;
        }

        foreach ($this->catalog()->forModule('driving') as $permission) {
            $code = (string) $permission->permission_code;
            if (! PermissionMatrixService::permissionModuleEnabled($code, 'driving', $gate)) {
                continue;
            }

            $map[$code] = true;
        }

        return $this->expandCapabilityAliases($map);
    }

    /**
     * Org administrators receive full Centrix Payments when that application is licensed —
     * standalone Lipana-style tenants configure M-Pesa / Equity here without Backoffice.
     *
     * @param  array<string, bool>  $map
     * @return array<string, bool>
     */
    protected function grantOrgAdminCentrixPaymentsPermissions(array $map, CapabilityGate $gate): array
    {
        if (! $gate->centrixPaymentsPlatformEnabled()) {
            return $map;
        }

        foreach ($this->catalog()->forModule('centrix_payments') as $permission) {
            $code = (string) $permission->permission_code;
            if (! PermissionMatrixService::permissionModuleEnabled($code, 'centrix_payments', $gate)) {
                continue;
            }
            $map[$code] = true;
        }

        return $this->expandCapabilityAliases($map);
    }

    /**
     * Unlock each enabled product workspace shell for org admins (entry permission only).
     * Does not grant the full operational catalog — that still comes from the role matrix.
     *
     * @param  array<string, bool>  $map
     * @return array<string, bool>
     */
    protected function grantOrgAdminEnabledApplicationEntryPermissions(array $map, CapabilityGate $gate): array
    {
        foreach (config('erp_workspaces', []) as $definition) {
            if (! is_array($definition)) {
                continue;
            }

            $moduleKeys = $definition['module_keys'] ?? [];
            $domainModules = $definition['domain_modules'] ?? [];
            $enabled = false;

            if ($moduleKeys !== []) {
                foreach ($moduleKeys as $key) {
                    if ($gate->enabled((string) $key)) {
                        $enabled = true;
                        break;
                    }
                }
            } else {
                foreach ($domainModules as $module) {
                    if ($gate->enabled((string) $module)) {
                        $enabled = true;
                        break;
                    }
                }
                if ($domainModules === []) {
                    $enabled = true;
                }
            }

            if (! $enabled) {
                continue;
            }

            $entry = $definition['entry_permission'] ?? null;
            if (is_string($entry) && $entry !== '') {
                $map[$entry] = true;
            }
        }

        return $map;
    }

    /** @param  array<string, bool>  $map
     * @return array<string, bool>
     */
    protected function grantManagerAppBundlePermissions(array $map, CapabilityGate $gate): array
    {
        if (! ($map['mobile_manager.app.access'] ?? false) || ! $gate->managerAppEnabled()) {
            return $map;
        }

        foreach ($this->catalog()->codesForModule('mobile_manager') as $code) {
            $map[$code] = true;
        }

        $aliases = config('permission_aliases', []);

        if (PermissionMatrixService::isRegistryModuleEnabled('reports', $gate)) {
            foreach ($aliases['reports.view'] ?? [] as $code) {
                $map[(string) $code] = true;
            }
        }

        if ($gate->distributionOpsEnabled()) {
            foreach ($aliases['fulfillment.view'] ?? [] as $code) {
                $map[(string) $code] = true;
            }
        }

        if (PermissionMatrixService::isRegistryModuleEnabled('catalogue', $gate)) {
            foreach ($aliases['catalogue.view'] ?? [] as $code) {
                $map[(string) $code] = true;
            }
            foreach ($aliases['products.manage'] ?? [] as $code) {
                $map[(string) $code] = true;
            }
        }

        if ($gate->enabled('customers_suppliers')) {
            foreach ($aliases['customers.view'] ?? [] as $code) {
                $map[(string) $code] = true;
            }
        }

        if ($gate->enabled('sales.backend')) {
            foreach ($aliases['sales.view'] ?? [] as $code) {
                $map[(string) $code] = true;
            }
        }

        if (PermissionMatrixService::isRegistryModuleEnabled('inventory', $gate)) {
            foreach ($aliases['inventory.view'] ?? [] as $code) {
                $map[(string) $code] = true;
            }
        }

        if (PermissionMatrixService::isRegistryModuleEnabled('accounting', $gate)) {
            foreach ($aliases['accounting.view'] ?? [] as $code) {
                $map[(string) $code] = true;
            }
        }

        if (PermissionMatrixService::isRegistryModuleEnabled('hr', $gate)) {
            foreach ($aliases['hr.view'] ?? [] as $code) {
                $map[(string) $code] = true;
            }
        }

        if (PermissionMatrixService::isRegistryModuleEnabled('purchasing', $gate)) {
            foreach ($aliases['purchasing.view'] ?? [] as $code) {
                $map[(string) $code] = true;
            }
        }

        $map = $this->expandCapabilityAliases($map);

        return $this->expandLegacySalesOrderQueueView($map);
    }

    protected function managerSessionGrantsPermission(
        User $user,
        string $permissionCode,
        ?CapabilityGate $gate,
    ): bool {
        if ($gate === null || ! $gate->managerAppEnabled() || ! $this->hasDirectPermission($user, 'mobile_manager.app.access')) {
            return false;
        }

        if (str_starts_with($permissionCode, 'mobile_manager.')) {
            return true;
        }

        if (
            str_starts_with($permissionCode, 'reports.')
            && PermissionMatrixService::isRegistryModuleEnabled('reports', $gate)
        ) {
            return true;
        }

        if ($gate->distributionOpsEnabled() && $this->permissionInAliasGroup($permissionCode, 'fulfillment.view')) {
            return true;
        }

        if (
            PermissionMatrixService::isRegistryModuleEnabled('catalogue', $gate)
            && (
                $this->permissionInAliasGroup($permissionCode, 'catalogue.view')
                || $this->permissionInAliasGroup($permissionCode, 'products.manage')
            )
        ) {
            return true;
        }

        if ($gate->enabled('customers_suppliers') && $this->permissionInAliasGroup($permissionCode, 'customers.view')) {
            return true;
        }

        if ($gate->enabled('sales.backend') && $this->permissionInAliasGroup($permissionCode, 'sales.view')) {
            return true;
        }

        if (PermissionMatrixService::isRegistryModuleEnabled('inventory', $gate) && $this->permissionInAliasGroup($permissionCode, 'inventory.view')) {
            return true;
        }

        if (PermissionMatrixService::isRegistryModuleEnabled('accounting', $gate) && $this->permissionInAliasGroup($permissionCode, 'accounting.view')) {
            return true;
        }

        if (PermissionMatrixService::isRegistryModuleEnabled('hr', $gate) && $this->permissionInAliasGroup($permissionCode, 'hr.view')) {
            return true;
        }

        if (PermissionMatrixService::isRegistryModuleEnabled('purchasing', $gate) && $this->permissionInAliasGroup($permissionCode, 'purchasing.view')) {
            return true;
        }

        return false;
    }

    /** @param  list<string>  $codes */
    protected function permissionInAliasGroup(string $permissionCode, string $aliasKey): bool
    {
        return in_array($permissionCode, config('permission_aliases')[$aliasKey] ?? [], true);
    }

    /** Org administrators get every mobile sales/driver permission when those modules are enabled. */
    /** @param  array<string, bool>  $map
     * @return array<string, bool>
     */
    protected function grantOrgAdminMobileAppPermissions(array $map, CapabilityGate $gate): array
    {
        $aliases = config('permission_aliases', []);

        if ($gate->mobileSalesEnabled()) {
            foreach (['sales.create', 'mobile.access'] as $capability) {
                foreach ($aliases[$capability] ?? [] as $code) {
                    if (is_string($code) && str_starts_with($code, 'mobile_sales.')) {
                        $map[$code] = true;
                    }
                }
            }
        }

        if ($gate->driverMobileEnabled()) {
            foreach ($aliases['driver.mobile'] ?? [] as $code) {
                if (is_string($code) && str_starts_with($code, 'mobile_driver.')) {
                    $map[$code] = true;
                }
            }
        }

        return $map;
    }

    /** @param  array<string, bool>  $map
     * @return array<string, bool>
     */
    protected function expandLegacySalesOrderQueueView(array $map): array
    {
        if (! ($map['sales.orders.view'] ?? false)) {
            return $map;
        }

        foreach (SalesOrderQueuePermissions::allViewPermissionCodes() as $code) {
            $map[$code] = true;
        }

        return $map;
    }

    /**
     * When a role is assigned hr.view / hr.manage capability codes (not leaf checkboxes),
     * copy those aliases onto the nav/API maps. Does not expand from a single leaf such as
     * hr.employees.view — that would light up every Time & Attendance page.
     *
     * @param  array<string, bool>  $directMap
     * @return array<string, bool>
     */
    protected function expandGrantedHrCapabilities(array $directMap): array
    {
        $aliases = config('permission_aliases', []);
        $map = $directMap;
        foreach (['hr.view', 'hr.manage'] as $capability) {
            if (! ($directMap[$capability] ?? false)) {
                continue;
            }
            foreach ($aliases[$capability] ?? [] as $alias) {
                if (is_string($alias) && $alias !== '') {
                    $map[$alias] = true;
                }
            }
        }

        return $map;
    }

    /** @param  array<string, bool>  $map
     * @return array<string, bool>
     */
    protected function expandCapabilityAliases(array $map): array
    {
        foreach (config('permission_aliases', []) as $capability => $aliases) {
            if ($map[$capability] ?? false) {
                continue;
            }
            foreach ($aliases as $alias) {
                if ($map[$alias] ?? false) {
                    $map[$capability] = true;
                    break;
                }
            }
        }

        return $map;
    }

    /**
     * When a role grants sales.create / driver.mobile (or any alias that expands to them),
     * also mark the mobile_* feature codes true so /erp/capabilities matches mobile module access.
     *
     * @param  array<string, bool>  $map
     * @return array<string, bool>
     */
    protected function expandMobileBundlePermissions(array $map): array
    {
        $aliases = config('permission_aliases', []);

        if ($this->capabilityEffectivelyGranted($map, 'sales.create')
            || $this->capabilityEffectivelyGranted($map, 'mobile.access')) {
            foreach (array_merge(
                $aliases['sales.create'] ?? [],
                $aliases['mobile.access'] ?? [],
            ) as $code) {
                if (is_string($code) && str_starts_with($code, 'mobile_sales.')) {
                    $map[$code] = true;
                }
            }
        }

        if ($this->capabilityEffectivelyGranted($map, 'driver.mobile')) {
            foreach ($aliases['driver.mobile'] ?? [] as $code) {
                if (is_string($code) && str_starts_with($code, 'mobile_driver.')) {
                    $map[$code] = true;
                }
            }
        }

        return $map;
    }

    /** @param  array<string, bool>  $map */
    protected function capabilityEffectivelyGranted(array $map, string $capability): bool
    {
        if ($map[$capability] ?? false) {
            return true;
        }

        foreach (config('permission_aliases.'.$capability, []) as $alias) {
            if (is_string($alias) && ($map[$alias] ?? false)) {
                return true;
            }
        }

        return false;
    }

    /** @param  list<int>  $grantedIds
     * @param  list<int>  $deniedIds
     */
    public function syncOverrides(int $userId, array $grantedIds, array $deniedIds): void
    {
        $grantedIds = array_values(array_unique(array_map('intval', $grantedIds)));
        $deniedIds = array_values(array_unique(array_map('intval', $deniedIds)));
        $mobilePermissionIds = PermissionMatrixService::mobileAppPermissionIds();

        if (array_intersect($grantedIds, $mobilePermissionIds) !== []
            || array_intersect($deniedIds, $mobilePermissionIds) !== []) {
            throw ValidationException::withMessages([
                'permission_ids' => ['AS Mobile permissions must be managed separately from Web user overrides.'],
            ]);
        }

        $overlap = array_intersect($grantedIds, $deniedIds);
        if ($overlap !== []) {
            throw ValidationException::withMessages([
                'permission_ids' => ['A permission cannot be both granted and denied for the same user.'],
            ]);
        }

        DB::transaction(function () use ($userId, $grantedIds, $deniedIds, $mobilePermissionIds) {
            $overrides = DB::table('user_permission_overrides')->where('user_id', $userId);
            if ($mobilePermissionIds !== []) {
                $overrides->whereNotIn('permission_id', $mobilePermissionIds);
            }
            $overrides->delete();

            foreach ($grantedIds as $permissionId) {
                DB::table('user_permission_overrides')->insert([
                    'user_id' => $userId,
                    'permission_id' => $permissionId,
                    'effect' => 'grant',
                ]);
            }

            foreach ($deniedIds as $permissionId) {
                DB::table('user_permission_overrides')->insert([
                    'user_id' => $userId,
                    'permission_id' => $permissionId,
                    'effect' => 'deny',
                ]);
            }
        });

        Cache::forget('user_permission_overrides:'.$userId.':grant');
        Cache::forget('user_permission_overrides:'.$userId.':deny');
    }

    public function forgetRolePermissionCache(?int $roleId): void
    {
        if ($roleId) {
            Cache::forget('role_permission_ids:'.$roleId);
        }
    }

    /** @return Collection<int, User> */
    public function usersWhoCanApproveDiscountRequests(int $organizationId): Collection
    {
        return User::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->get()
            ->filter(fn (User $user) => $this->canApproveDiscountRequests($user))
            ->values();
    }

    /** @return Collection<int, User> */
    public function usersWithPermission(int $organizationId, string $permissionCode): Collection
    {
        return $this->usersWithAssignedPermission($organizationId, $permissionCode);
    }

    /** @return Collection<int, User> */
    public function usersWithAssignedPermission(int $organizationId, string $permissionCode): Collection
    {
        return User::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->get()
            ->filter(fn (User $user) => $this->hasRoleAssignedPermission($user, $permissionCode))
            ->values();
    }

    /** @return array<string, mixed> */
    public function describeForUser(User $user): array
    {
        return [
            'user_id' => (int) $user->id,
            'role_id' => (int) $user->role_id,
            'role_permission_ids' => $this->webPermissionIds($this->rolePermissionIds($user->role_id)),
            'granted_permission_ids' => $this->webPermissionIds($this->grantIds((int) $user->id)),
            'denied_permission_ids' => $this->webPermissionIds($this->denyIds((int) $user->id)),
            'effective_permission_ids' => $this->webPermissionIds($this->effectivePermissionIds($user)),
        ];
    }

    /** @param list<int> $permissionIds
     *  @return list<int>
     */
    private function webPermissionIds(array $permissionIds): array
    {
        $mobilePermissionIds = array_flip(PermissionMatrixService::mobileAppPermissionIds());

        return array_values(array_filter(
            $permissionIds,
            static fn (int $permissionId): bool => ! isset($mobilePermissionIds[$permissionId]),
        ));
    }
}
