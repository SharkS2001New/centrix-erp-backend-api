<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Role;
use App\Models\User;
use App\Models\UserMembership;
use App\Models\Organization;
use App\Services\Auth\PasswordPolicy;
use App\Services\Auth\PasswordExpiryService;
use App\Services\Auth\UserAccountGuard;
use App\Services\Auth\UserAccessService;
use App\Services\Auth\UserDeletionService;
use App\Services\Auth\UserLoginChannelService;
use App\Services\Auth\UserLoginChannelPolicy;
use App\Services\Auth\UserManagerLoginValidator;
use App\Services\Auth\UserMobileLoginValidator;
use App\Services\Auth\UserMobileOrderScopeService;
use App\Services\Fulfillment\RouteAccessService;
use App\Services\Auth\UserLoginService;
use App\Services\Auth\UserPermissionService;
use App\Services\Auth\UsernameValidator;
use App\Services\Cache\CapabilitiesCacheInvalidator;
use App\Services\Erp\PermissionMatrixService;
use App\Services\Erp\ErpContext;
use App\Services\Erp\IndustryRegistry;
use App\Services\Pos\UserTillAssignmentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class UserController extends BaseResourceController
{
    protected function modelClass(): string
    {
        return User::class;
    }

    private function assertRoleBelongsToOrganization(int $roleId, int $organizationId): void
    {
        $belongsToOrganization = Role::query()
            ->whereKey($roleId)
            ->where(function ($query) use ($organizationId) {
                $query->whereNull('organization_id')
                    ->orWhere('organization_id', $organizationId);
            })
            ->exists();

        if (! $belongsToOrganization) {
            throw ValidationException::withMessages([
                'role_id' => ['The selected role is not available in this organization.'],
            ]);
        }
    }

    protected function scopesByBranch(): bool
    {
        return true;
    }

    public function store(Request $request)
    {
        $orgId = (int) ($this->access()->organizationId($request->user(), $request) ?? 0);
        $rules = array_fill_keys($this->fillableFields(), 'nullable');
        $rules['password'] = PasswordPolicy::validationRules($orgId ?: null, confirmed: false);
        $rules['access_scope'] = 'required|in:org,branch';
        $rules['role_id'] = 'nullable|integer';
        $rules['login_channels'] = 'sometimes|array|min:1';
        $rules['login_channels.*'] = 'in:backoffice,pos,mobile,centrix_as_mobile,manager';
        $rules['assigned_route_id'] = app(RouteAccessService::class)->validationNullable($request->user(), $request);
        $rules['assigned_route_ids'] = 'sometimes|array';
        $rules['assigned_route_ids.*'] = app(RouteAccessService::class)->validationEach($request->user(), $request);
        $rules['must_change_password'] = 'sometimes|boolean';
        $rules['must_change_pin'] = 'sometimes|boolean';
        $rules['login_pin'] = ['sometimes', 'nullable', 'string', 'regex:/^\d{4,6}$/'];
        $rules['clear_login_pin'] = 'sometimes|boolean';
        $data = $request->validate($rules);
        if (isset($data['role_id'])) {
            $this->assertRoleBelongsToOrganization((int) $data['role_id'], $orgId);
        }
        $data = $this->access()->validateAccessScope($data, (bool) ($data['is_admin'] ?? false));
        $organization = Organization::findOrFail($orgId);
        $data = $this->forceAsMobileOnlyChannelsWhenCreatedFromApp($request, $data);
        if (! array_key_exists('login_channels', $data)) {
            $data['login_channels'] = app(UserLoginChannelPolicy::class)->defaultChannelsForOrganization($organization);
        }
        app(UserLoginChannelPolicy::class)->assertAllowedForOrganization(
            $organization,
            $data['login_channels'],
        );
        app(UserMobileLoginValidator::class)->assertMobileChannelAllowedForUser(
            $organization,
            $data['login_channels'],
            isset($data['role_id']) ? (int) $data['role_id'] : null,
            (bool) ($data['is_admin'] ?? false),
        );
        app(UserManagerLoginValidator::class)->assertManagerChannelAllowedForUser(
            $organization,
            $data['login_channels'],
            isset($data['role_id']) ? (int) $data['role_id'] : null,
            (bool) ($data['is_admin'] ?? false),
        );
        $this->assertPinChangeChannelAvailable(
            $organization,
            $data['login_channels'],
            (bool) ($data['must_change_pin'] ?? false),
        );
        $data = $this->normalizeLoginChannels($data);
        $data = app(UserMobileOrderScopeService::class)->normalizeUserAttributes($data);
        $assignedRouteIds = array_key_exists('assigned_route_ids', $data)
            ? $data['assigned_route_ids']
            : null;
        unset($data['assigned_route_ids']);
        unset($data['login_pin'], $data['clear_login_pin']);
        $data['organization_id'] = $this->access()->organizationId($request->user(), $request);
        app(UsernameValidator::class)->assertUniqueInOrganization(
            (int) $data['organization_id'],
            (string) $data['username'],
        );
        if (! empty($data['password'])) {
            $plain = PasswordPolicy::normalizeInput((string) $data['password']);
            PasswordPolicy::assertValid($orgId ?: null, $plain);
            $data['password'] = Hash::make($plain);
            $data['must_change_password'] = (bool) ($data['must_change_password'] ?? true);
            if ($data['must_change_password']) {
                $data['password_changed_at'] = null;
                $data['password_expiry_skip_count'] = 0;
            } else {
                $data['password_changed_at'] = now();
                $data['password_expiry_skip_count'] = 0;
            }
        } else {
            unset($data['must_change_password']);
        }
        try {
            $model = User::create($data);
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            app(UsernameValidator::class)->rethrowIfDuplicateUsername($e);
            throw $e;
        }

        if ($assignedRouteIds !== null || array_key_exists('assigned_route_id', $data)) {
            app(UserMobileOrderScopeService::class)->syncAssignedRoutes(
                $model,
                $assignedRouteIds ?? ($data['assigned_route_id'] ? [(int) $data['assigned_route_id']] : []),
            );
        }

        if ($request->exists('till_id')) {
            app(UserTillAssignmentService::class)->sync($model, $request->input('till_id'));
        }

        $this->applyLoginPinFromRequest($request, $model);

        return response()->json($this->presentUser($model->fresh()), 201);
    }

    public function update(Request $request, string $id, ?string $nestedId = null)
    {
        $model = $this->findOrgUser($this->resolveResourceId($id, $nestedId));
        $orgId = (int) ($this->access()->organizationId($request->user(), $request) ?? $model->organization_id ?? 0);
        $rules = array_fill_keys($this->fillableFields(), 'nullable');
        $rules['access_scope'] = 'sometimes|in:org,branch';
        $rules['role_id'] = 'nullable|integer';
        $rules['login_channels'] = 'sometimes|array|min:1';
        $rules['login_channels.*'] = 'in:backoffice,pos,mobile,centrix_as_mobile,manager';
        $rules['assigned_route_id'] = app(RouteAccessService::class)->validationNullable($request->user(), $request);
        $rules['assigned_route_ids'] = 'sometimes|array';
        $rules['assigned_route_ids.*'] = app(RouteAccessService::class)->validationEach($request->user(), $request);
        $rules['must_change_password'] = 'sometimes|boolean';
        $rules['must_change_pin'] = 'sometimes|boolean';
        $rules['login_pin'] = ['sometimes', 'nullable', 'string', 'regex:/^\d{4,6}$/'];
        $rules['clear_login_pin'] = 'sometimes|boolean';
        $data = $request->validate($rules);
        if (isset($data['role_id'])) {
            $this->assertRoleBelongsToOrganization(
                (int) $data['role_id'],
                (int) $model->organization_id,
            );
        }
        if (isset($data['access_scope']) || array_key_exists('branch_id', $data)) {
            $merged = array_merge($model->only(['access_scope', 'branch_id', 'is_admin']), $data);
            $data = array_merge($data, $this->access()->validateAccessScope($merged, (bool) ($merged['is_admin'] ?? false)));
        }
        $data = $this->forceAsMobileOnlyChannelsWhenCreatedFromApp($request, $data);
        if (array_key_exists('login_channels', $data)) {
            app(UserLoginChannelPolicy::class)->assertAllowedForOrganization(
                Organization::findOrFail((int) $model->organization_id),
                $data['login_channels'],
            );
            app(UserMobileLoginValidator::class)->assertMobileChannelAllowedForUser(
                Organization::findOrFail((int) $model->organization_id),
                $data['login_channels'],
                (int) ($data['role_id'] ?? $model->role_id),
                (bool) ($data['is_admin'] ?? $model->is_admin),
            );
            app(UserManagerLoginValidator::class)->assertManagerChannelAllowedForUser(
                Organization::findOrFail((int) $model->organization_id),
                $data['login_channels'],
                (int) ($data['role_id'] ?? $model->role_id),
                (bool) ($data['is_admin'] ?? $model->is_admin),
            );
            $data = $this->normalizeLoginChannels($data);
        }
        if (array_key_exists('must_change_pin', $data) && $data['must_change_pin']) {
            $organization = Organization::findOrFail((int) $model->organization_id);
            $channels = array_key_exists('login_channels', $data)
                ? $data['login_channels']
                : app(UserLoginChannelService::class)->channelsFor($model);
            $this->assertPinChangeChannelAvailable($organization, $channels, true);
        }
        if (array_key_exists('role_id', $data) && ! array_key_exists('login_channels', $data)) {
            app(UserMobileLoginValidator::class)->assertMobileChannelAllowedForUser(
                Organization::findOrFail((int) $model->organization_id),
                $model->login_channels ?? [],
                (int) $data['role_id'],
                (bool) ($data['is_admin'] ?? $model->is_admin),
            );
            app(UserManagerLoginValidator::class)->assertManagerChannelAllowedForUser(
                Organization::findOrFail((int) $model->organization_id),
                $model->login_channels ?? [],
                (int) $data['role_id'],
                (bool) ($data['is_admin'] ?? $model->is_admin),
            );
        }
        if (array_key_exists('mobile_order_scope', $data)
            || array_key_exists('assigned_route_id', $data)
            || array_key_exists('assigned_route_ids', $data)
            || array_key_exists('login_channels', $data)) {
            $merged = array_merge($model->only(['login_channels', 'mobile_order_scope', 'assigned_route_id']), $data);
            $data = array_merge($data, app(UserMobileOrderScopeService::class)->normalizeUserAttributes($merged));
        }
        $syncAssignedRoutes = array_key_exists('assigned_route_ids', $data)
            || array_key_exists('assigned_route_id', $data)
            || (array_key_exists('login_channels', $data) && ($data['assigned_route_ids'] ?? null) === []);
        $assignedRouteIds = array_key_exists('assigned_route_ids', $data)
            ? $data['assigned_route_ids']
            : (array_key_exists('assigned_route_id', $data)
                ? ($data['assigned_route_id'] ? [(int) $data['assigned_route_id']] : [])
                : null);
        unset($data['assigned_route_ids']);
        unset($data['login_pin'], $data['clear_login_pin']);
        if (! empty($data['username'])) {
            app(UsernameValidator::class)->assertUniqueInOrganization(
                (int) $model->organization_id,
                (string) $data['username'],
                ignoreUserId: (int) $model->id,
            );
        }
        unset($data['organization_id']);
        if (! empty($data['password'])) {
            $plain = PasswordPolicy::normalizeInput((string) $data['password']);
            PasswordPolicy::assertValid((int) $model->organization_id, $plain);
            $data['password'] = Hash::make($plain);
            $data['must_change_password'] = array_key_exists('must_change_password', $data)
                ? (bool) $data['must_change_password']
                : true;
            if ($data['must_change_password']) {
                $data['password_changed_at'] = null;
                $data['password_expiry_skip_count'] = 0;
            } else {
                $data['password_changed_at'] = now();
                $data['password_expiry_skip_count'] = 0;
            }
            $model->tokens()
                ->where('name', 'not like', \App\Support\AttendanceAgentToken::NAME_PREFIX.'%')
            ->where('name', 'not like', \App\Support\KraAgentToken::NAME_PREFIX.'%')
                ->delete();
        } else {
            unset($data['must_change_password']);
        }
        if (array_key_exists('is_active', $data) && ! $data['is_active']) {
            app(UserAccountGuard::class)->assertCanDisableLogin($model, $request->user());
        }
        if (array_key_exists('is_active', $data) && $data['is_active']) {
            app(UserLoginService::class)->assertCanEnableLogin($model);
        }

        $roleChanging = array_key_exists('role_id', $data)
            && (int) $data['role_id'] !== (int) $model->role_id;
        $loginChannelsChanging = false;
        if (array_key_exists('login_channels', $data)) {
            $currentChannels = app(UserLoginChannelService::class)->channelsFor($model);
            $nextChannels = app(UserLoginChannelService::class)->normalize($data['login_channels']);
            sort($currentChannels);
            sort($nextChannels);
            $loginChannelsChanging = $currentChannels !== $nextChannels;
        }
        $adminFlagChanging = array_key_exists('is_admin', $data)
            && (bool) $data['is_admin'] !== (bool) $model->is_admin;

        if ($adminFlagChanging) {
            $makingAdmin = (bool) $data['is_admin'];
            app(UserAccountGuard::class)->assertCanChangeOrgAdminFlag(
                $model,
                $request->user(),
                $makingAdmin,
            );

            if ($makingAdmin) {
                $data['access_scope'] = 'org';
                if (! array_key_exists('role_id', $data)) {
                    $adminRoleId = Role::query()
                        ->where('role_name', 'Administrator')
                        ->where('scope', 'org')
                        ->value('id');
                    if ($adminRoleId) {
                        $data['role_id'] = (int) $adminRoleId;
                        $roleChanging = (int) $adminRoleId !== (int) $model->role_id;
                    }
                }
            } elseif (! array_key_exists('role_id', $data)) {
                $currentRoleName = (string) Role::query()->whereKey($model->role_id)->value('role_name');
                if (in_array($currentRoleName, ['Administrator', 'Admin'], true)) {
                    $staffRoleId = Role::query()
                        ->where('role_name', 'Branch Manager')
                        ->where('scope', 'org')
                        ->value('id')
                        ?? Role::query()->where('role_name', 'Cashier')->value('id');
                    if ($staffRoleId) {
                        $data['role_id'] = (int) $staffRoleId;
                        $roleChanging = (int) $staffRoleId !== (int) $model->role_id;
                    }
                }
            }
        }

        // Demoting off Administrator/Admin role clears org-admin unless explicitly kept.
        // Also heal stray is_admin flags on non-admin roles (those still blocked delete).
        if (! array_key_exists('is_admin', $data) && $model->is_admin) {
            $roleIdForAdminCheck = (int) ($data['role_id'] ?? $model->role_id);
            $roleNameForAdminCheck = Role::query()->whereKey($roleIdForAdminCheck)->value('role_name');
            $keepsAdminRole = in_array((string) $roleNameForAdminCheck, ['Administrator', 'Admin'], true);
            if (! $keepsAdminRole) {
                app(UserAccountGuard::class)->assertCanClearOrgAdminFlag($model, $request->user());
                $data['is_admin'] = false;
                $adminFlagChanging = true;
            }
        }

        $accessChanging = $roleChanging || $adminFlagChanging || $loginChannelsChanging;
        $deactivate = array_key_exists('is_active', $data) && ! $data['is_active'];
        try {
            $model->update($data);
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            app(UsernameValidator::class)->rethrowIfDuplicateUsername($e);
            throw $e;
        }
        if ($deactivate) {
            $model = app(UserLoginService::class)->disableLogin($model);
        }

        if ($syncAssignedRoutes && $assignedRouteIds !== null) {
            app(UserMobileOrderScopeService::class)->syncAssignedRoutes($model->fresh(), $assignedRouteIds);
        }

        if ($request->exists('till_id')) {
            app(UserTillAssignmentService::class)->sync($model->fresh(), $request->input('till_id'));
        }

        $this->applyLoginPinFromRequest($request, $model->fresh() ?? $model);

        $fresh = $model->fresh();
        CapabilitiesCacheInvalidator::forUser($fresh);

        // Revoke stale sessions after access changes, but preserve the request's
        // token when users edit their own role. Authorization is checked against
        // the updated role on each request.
        if ($accessChanging && $fresh) {
            $tokens = \App\Support\LocalAgentTokens::excludeFromQuery($fresh->tokens());
            $currentToken = $request->user()?->is($fresh)
                ? $request->user()?->currentAccessToken()
                : null;
            if ($currentToken && $currentToken->getKey()) {
                $tokens->where('id', '!=', $currentToken->getKey());
            }
            $tokens->delete();
        }

        return response()->json($this->presentUser($fresh));
    }

    public function destroy(Request $request, string $id, ?string $nestedId = null)
    {
        $model = $this->findOrgUser($this->resolveResourceId($id, $nestedId));
        $authUser = $request->user();

        app(UserAccountGuard::class)->assertCanDelete($model, $authUser);

        $result = app(UserDeletionService::class)->delete($model, $authUser);

        return response()->json([
            'message' => $result['message'],
            'mode' => $result['mode'],
        ]);
    }

    public function permissions(string $id, ?string $nestedId = null)
    {
        PermissionMatrixService::ensureCached();

        return response()->json(
            app(UserPermissionService::class)->describeForUser(
                $this->findOrgUser($this->resolveResourceId($id, $nestedId)),
            ),
        );
    }

    public function syncPermissions(Request $request, string $id, ?string $nestedId = null)
    {
        $resourceId = $this->resolveResourceId($id, $nestedId);
        $user = $this->findOrgUser($resourceId);

        if ($user->is_admin) {
            throw ValidationException::withMessages([
                'user' => ['Administrators have all permissions; per-user overrides do not apply.'],
            ]);
        }

        $data = $request->validate([
            'granted_permission_ids' => 'array',
            'granted_permission_ids.*' => 'integer|exists:permissions,id',
            'denied_permission_ids' => 'array',
            'denied_permission_ids.*' => 'integer|exists:permissions,id',
        ]);

        $gate = app(ErpContext::class)->gateForRequest($request);
        $industry = IndustryRegistry::industryForProfile(
            (string) ($gate->organization()?->deployment_profile ?? 'wholesale_retail'),
        );
        $includeAdmin = (bool) $request->attributes->get('acting_organization_id');
        $allowedIds = array_fill_keys(
            PermissionMatrixService::industryEnabledPermissionIds($industry, $gate, $includeAdmin),
            true,
        );
        $filterAllowedIds = static fn (array $ids): array => array_values(array_unique(
            array_filter(
                array_map('intval', $ids),
                static fn (int $permissionId): bool => isset($allowedIds[$permissionId]),
            ),
        ));
        $grantedIds = $filterAllowedIds($data['granted_permission_ids'] ?? []);
        $deniedIds = $filterAllowedIds($data['denied_permission_ids'] ?? []);

        foreach (
            DB::table('user_permission_overrides')
                ->where('user_id', $user->id)
                ->get(['permission_id', 'effect']) as $existingOverride
        ) {
            $permissionId = (int) $existingOverride->permission_id;
            if (isset($allowedIds[$permissionId])) {
                continue;
            }
            if ($existingOverride->effect === 'grant') {
                $grantedIds[] = $permissionId;
            } elseif ($existingOverride->effect === 'deny') {
                $deniedIds[] = $permissionId;
            }
        }

        app(UserPermissionService::class)->syncOverrides(
            (int) $user->id,
            array_values(array_unique($grantedIds)),
            array_values(array_unique($deniedIds)),
        );

        CapabilitiesCacheInvalidator::forUser($user);

        return $this->permissions($resourceId);
    }

    /** POST /users/{id}/memberships — grant access to another organization (same credentials). */
    public function addMembership(Request $request, string $id)
    {
        $source = $this->findOrgUser($id);
        $data = $request->validate([
            'organization_id' => 'required|integer|exists:organizations,id',
            'branch_id' => 'nullable|integer|exists:branches,id',
            'role_id' => 'required|integer|exists:roles,id',
            'username' => 'required|string|max:50',
            'access_scope' => 'required|in:org,branch',
            'is_admin' => 'sometimes|boolean',
        ]);
        $this->assertRoleBelongsToOrganization(
            (int) $data['role_id'],
            (int) $data['organization_id'],
        );
        $data = $this->access()->validateAccessScope($data, (bool) ($data['is_admin'] ?? false));

        app(UsernameValidator::class)->assertUniqueInOrganization(
            (int) $data['organization_id'],
            (string) $data['username'],
            ignoreUserId: (int) $source->id,
        );

        if ((int) $data['organization_id'] === (int) $source->organization_id) {
            throw ValidationException::withMessages([
                'organization_id' => ['User already belongs to this organization.'],
            ]);
        }

        try {
            $membership = UserMembership::create([
                'user_id' => $source->id,
                'organization_id' => $data['organization_id'],
                'branch_id' => $data['branch_id'] ?? null,
                'role_id' => $data['role_id'],
                'username' => $data['username'],
                'access_scope' => $data['access_scope'],
                'is_admin' => (bool) ($data['is_admin'] ?? false),
                'is_active' => true,
            ]);
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            app(UsernameValidator::class)->rethrowIfDuplicateUsername($e);
            throw $e;
        }

        return response()->json($membership->load('organization', 'branch', 'role'), 201);
    }

    protected function findOrgUser(string $id): User
    {
        $orgId = $this->access()->organizationId(request()->user(), request());

        return User::query()
            ->where('id', $id)
            ->where('organization_id', $orgId)
            ->firstOrFail();
    }

    public function index(Request $request)
    {
        $query = $this->baseQuery($request)->whereNull('deleted_at');

        \App\Support\CentrixAgentServiceUser::excludeFromQuery($query);

        foreach ((array) $request->input('filter', []) as $col => $val) {
            if (in_array($col, $this->filterableColumns(), true)) {
                $query->where($col, $val);
            }
        }

        if ($q = trim((string) $request->input('q', ''))) {
            $query->where(function ($inner) use ($q) {
                $inner->where('full_name', 'like', "%{$q}%")
                    ->orWhere('email', 'like', "%{$q}%")
                    ->orWhere('username', 'like', "%{$q}%");
            });
        }

        $perPage = min((int) $request->input('per_page', 25), 200);
        // Eager-load route allowlists so list rows do not N+1 on assignedRoutes().
        $paginator = $query->with('assignedRoutes')->orderBy('full_name')->paginate($perPage);
        $expiryService = app(PasswordExpiryService::class);
        $scopeService = app(UserMobileOrderScopeService::class);
        $tillByCashier = \App\Models\Till::query()
            ->whereIn('cashier_id', $paginator->getCollection()->pluck('id')->filter()->all())
            ->pluck('id', 'cashier_id');
        $paginator->through(function (User $user) use ($expiryService, $tillByCashier, $scopeService) {
            $user = $this->withPasswordLockFlag($user, $expiryService);
            $tillId = $tillByCashier->get($user->id);
            $user->setAttribute('till_id', $tillId ? (int) $tillId : null);
            $user->setAttribute('assigned_route_ids', $scopeService->assignedRouteIds($user));

            return $user;
        });

        return response()->json($paginator);
    }

    public function clearPasswordLock(Request $request, string $id, ?string $nestedId = null)
    {
        $model = $this->findOrgUser($this->resolveResourceId($id, $nestedId));
        $status = app(PasswordExpiryService::class)->clearAdministrativeLock($model);

        return response()->json([
            'message' => 'Password lock cleared. The user can continue without changing their password.',
            'user' => $this->withPasswordLockFlag($model->fresh(), app(PasswordExpiryService::class)),
            'password_expiry' => $status,
        ]);
    }

    public function clearTwoFactor(Request $request, string $id, ?string $nestedId = null)
    {
        if (! $request->user()?->is_super_admin) {
            abort(403, 'Only a platform super admin can clear two-factor authentication for a user.');
        }

        $model = $this->findOrgUser($this->resolveResourceId($id, $nestedId));
        if ($model->is_super_admin) {
            abort(422, 'Platform administrator accounts must keep two-factor authentication enabled.');
        }
        $model->forceFill([
            'two_factor_enabled' => false,
            'two_factor_method' => null,
            'two_factor_secret' => null,
            'two_factor_confirmed_at' => null,
        ])->save();

        return response()->json([
            'message' => 'Two-factor authentication cleared. The user can sign in with password only until they enable 2FA again.',
            'user' => $this->withPasswordLockFlag($model->fresh(), app(PasswordExpiryService::class)),
        ]);
    }

    protected function withPasswordLockFlag(User $user, PasswordExpiryService $expiryService): User
    {
        $user->setAttribute('password_locked', $expiryService->isAdministrativelyLocked($user));
        $user->setAttribute(
            'two_factor_enabled',
            (bool) $user->two_factor_enabled && filled($user->two_factor_confirmed_at),
        );

        return $user;
    }

    protected function applyLoginPinFromRequest(Request $request, User $user): void
    {
        $wantsPinChange = $request->boolean('clear_login_pin') || $request->filled('login_pin');
        if (! $wantsPinChange) {
            return;
        }

        $pins = app(\App\Services\Auth\PinLoginService::class);
        $channels = app(UserLoginChannelService::class)->channelsFor($user);
        $pins->assertPinFeaturesAvailable(
            $user,
            in_array(UserLoginChannelService::CENTRIX_AS_MOBILE, $channels, true)
                ? UserLoginChannelService::CENTRIX_AS_MOBILE
                : null,
        );
        if ($request->boolean('clear_login_pin')) {
            $pins->assignPin($user, null);

            return;
        }
        if (! $request->exists('login_pin')) {
            return;
        }
        $pin = $request->input('login_pin');
        if ($pin === null || trim((string) $pin) === '') {
            return;
        }
        $pins->assignPin($user, (string) $pin);
    }

    /**
     * @param  list<string>  $channels
     */
    protected function assertPinChangeChannelAvailable(
        Organization $organization,
        array $channels,
        bool $required,
    ): void {
        if (! $required
            || \App\Services\Erp\IndustryRegistry::isHospitality($organization->deployment_profile)
            || in_array(UserLoginChannelService::CENTRIX_AS_MOBILE, $channels, true)) {
            return;
        }

        throw ValidationException::withMessages([
            'must_change_pin' => ['PIN change on first login requires Hotel & Hospitality or Centrix AS Mobile access.'],
        ]);
    }

    protected function presentUser(User $user, ?PasswordExpiryService $expiryService = null): User
    {
        $user = $this->withPasswordLockFlag(
            $user,
            $expiryService ?? app(PasswordExpiryService::class),
        );
        $user->setAttribute(
            'till_id',
            app(UserTillAssignmentService::class)->assignedTillId((int) $user->id),
        );
        $user->setAttribute(
            'assigned_route_ids',
            app(UserMobileOrderScopeService::class)->assignedRouteIds($user),
        );

        return $user;
    }

    /** @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function normalizeLoginChannels(array $data): array
    {
        if (! array_key_exists('login_channels', $data)) {
            return $data;
        }

        $orgId = (int) ($data['organization_id'] ?? request()->user()?->organization_id ?? 0);
        $organization = $orgId ? Organization::find($orgId) : null;
        $channels = $organization
            ? app(UserLoginChannelPolicy::class)->sanitizeForOrganization($organization, $data['login_channels'])
            : app(UserLoginChannelService::class)->normalize($data['login_channels']);
        $data['login_channels'] = $channels;
        $data['is_mobile_user'] = app(UserLoginChannelService::class)->syncLegacyMobileFlag($channels);

        return $data;
    }

    /**
     * Users created/updated from Centrix AS Mobile may only receive that app channel.
     * Web / Manager / Field Mobile / POS must be granted from Centrix ERP web.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function forceAsMobileOnlyChannelsWhenCreatedFromApp(Request $request, array $data): array
    {
        $token = $request->user()?->currentAccessToken();
        $channel = is_object($token) ? ($token->login_channel ?? null) : null;
        if ($channel !== UserLoginChannelService::CENTRIX_AS_MOBILE) {
            return $data;
        }

        $data['login_channels'] = [UserLoginChannelService::CENTRIX_AS_MOBILE];

        return $data;
    }
}
