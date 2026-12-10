<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Auth\PermissionCatalog;
use App\Services\Auth\RoleTemplateService;
use App\Services\Auth\UserPermissionService;
use App\Services\Cache\CapabilitiesCacheInvalidator;
use App\Services\Cache\OrganizationCache;
use App\Services\Erp\CapabilityGate;
use App\Services\Erp\ErpContext;
use App\Services\Erp\IndustryRegistry;
use App\Services\Erp\PermissionMatrixService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class RoleController extends BaseResourceController
{
    protected function modelClass(): string
    {
        return Role::class;
    }

    protected function scopesByOrganization(): bool
    {
        return false;
    }

    public function index(Request $request)
    {
        $orgId = $this->access()->organizationId($request->user(), $request);
        $gate = app(ErpContext::class)->gateForRequest($request);
        $profile = (string) ($gate->organization()?->deployment_profile ?? 'wholesale_retail');
        $industry = IndustryRegistry::industryForProfile($profile);
        $allowedTemplateNames = app(RoleTemplateService::class)->templateRoleNamesForIndustry($industry);
        $allTemplateNames = array_keys(config('role_templates.roles', []));
        $hiddenTemplateNames = array_values(array_diff($allTemplateNames, $allowedTemplateNames));

        $query = Role::query()->where(function ($q) use ($orgId) {
            $q->whereNull('organization_id');
            if ($orgId) {
                $q->orWhere('organization_id', $orgId);
            }
        });

        // Hide opposite-industry global templates (keep org-custom + Administrator/Admin/legacy).
        if ($hiddenTemplateNames !== []) {
            $query->where(function ($q) use ($hiddenTemplateNames) {
                $q->whereNotIn('role_name', $hiddenTemplateNames)
                    ->orWhereNotNull('organization_id');
            });
        }

        // Driving School lists its own roles plus global roles that actually grant driving access.
        if ($this->isDrivingSchoolRequest($request)) {
            $this->whereDrivingRole($query, (int) $orgId);
        }

        $perPage = min((int) $request->input('per_page', 25), 200);
        $payload = $query->paginate($perPage)->toArray();
        $ids = collect($payload['data'] ?? [])->pluck('id');
        $counts = User::query()
            ->whereIn('role_id', $ids)
            ->selectRaw('role_id, COUNT(*) as users_count')
            ->groupBy('role_id')
            ->pluck('users_count', 'role_id');

        $payload['data'] = collect($payload['data'] ?? [])->map(function ($row) use ($counts) {
            $row['users_count'] = (int) ($counts[$row['id']] ?? 0);

            return $row;
        })->all();

        return response()->json($payload);
    }

    public function permissions(Request $request, string $id, ?string $nestedId = null)
    {
        $role = $this->findRoleOrFail($request, $this->resolveResourceId($id, $nestedId));
        $gate = app(ErpContext::class)->gateForRequest($request);
        $includeAdmin = $this->includeAdminPermissionsWhenActing($request);
        $industry = $this->industryForRequest($gate);

        return response()->json($this->rolePermissionsPayload(
            $role,
            $gate,
            $includeAdmin,
            $industry,
            true,
        ));
    }

    public function webPermissions(Request $request, string $id, ?string $nestedId = null)
    {
        return $this->permissionsWebPayload($request, $id, $nestedId);
    }

    private function permissionsWebPayload(Request $request, string $id, ?string $nestedId)
    {
        $role = $this->findRoleOrFail($request, $this->resolveResourceId($id, $nestedId));
        $gate = app(ErpContext::class)->gateForRequest($request);
        $includeAdmin = $this->includeAdminPermissionsWhenActing($request);
        $industry = $this->industryForRequest($gate);

        return response()->json($this->rolePermissionsPayload($role, $gate, $includeAdmin, $industry));
    }

    public function syncPermissions(Request $request, string $id, ?string $nestedId = null)
    {
        return $this->syncPermissionAssignments($request, $id, $nestedId, false);
    }

    public function syncWebPermissions(Request $request, string $id, ?string $nestedId = null)
    {
        return $this->syncPermissionAssignments($request, $id, $nestedId, true);
    }

    private function syncPermissionAssignments(
        Request $request,
        string $id,
        ?string $nestedId,
        bool $webOnly,
    )
    {
        $resourceId = $this->resolveResourceId($id, $nestedId);
        $role = $this->findRoleOrFail($request, $resourceId);
        $validator = Validator::make($request->all(), [
            'permission_ids' => 'present|array',
            'permission_ids.*' => 'integer',
        ]);
        $validator->after(function ($validator) {
            $permissionIds = $validator->getData()['permission_ids'] ?? null;
            if (! is_array($permissionIds)) {
                return;
            }

            $integerIds = [];
            foreach ($permissionIds as $index => $permissionId) {
                if (filter_var($permissionId, FILTER_VALIDATE_INT) === false) {
                    $validator->addFailure("permission_ids.{$index}", 'Exists');

                    continue;
                }

                $integerIds[$index] = (int) $permissionId;
            }

            $existingIds = $integerIds === []
                ? []
                : DB::table('permissions')
                    ->whereIn('id', array_values(array_unique($integerIds)))
                    ->pluck('id')
                    ->map(fn ($permissionId) => (int) $permissionId)
                    ->flip()
                    ->all();

            foreach ($integerIds as $index => $permissionId) {
                if (! isset($existingIds[$permissionId])) {
                    $validator->addFailure("permission_ids.{$index}", 'Exists');
                }
            }
        });
        $data = $validator->validate();

        $permissionIds = collect($data['permission_ids'] ?? [])
            ->map(fn ($v) => (int) $v)
            ->unique()
            ->values()
            ->all();
        $mobilePermissionIds = array_flip(PermissionMatrixService::mobileAppPermissionIds());
        if ($webOnly && array_intersect($permissionIds, array_keys($mobilePermissionIds)) !== []) {
            throw ValidationException::withMessages([
                'permission_ids' => ['AS Mobile permissions must be managed through the AS Mobile permission matrix.'],
            ]);
        }

        $gate = app(ErpContext::class)->gateForRequest($request);
        $includeAdmin = $this->includeAdminPermissionsWhenActing($request);
        $drivingOnly = $this->isDrivingSchoolRequest($request);
        // Driving School manages the driving registry module even when the org profile
        // is a retail one with the driving module switched on.
        $industry = $drivingOnly ? 'driving' : $this->industryForRequest($gate);
        $allowedIds = PermissionMatrixService::industryEnabledPermissionIds($industry, $gate, $includeAdmin);
        if ($drivingOnly) {
            $allowedIds = array_values(array_intersect($allowedIds, $this->drivingPermissionIds()));
        }
        $allowedFlip = array_flip($allowedIds);
        $permissionIds = array_values(array_filter(
            $permissionIds,
            fn (int $permissionId) => isset($allowedFlip[$permissionId]),
        ));

        // Preserve grants outside the currently editable matrix (disabled modules, and for
        // global roles also other industries) so saving the visible set does not strip them.
        $preservedIds = [];
        $existingIds = DB::table('role_permissions')
            ->where('role_id', $role->id)
            ->pluck('permission_id')
            ->map(fn ($v) => (int) $v)
            ->all();
        if (! $webOnly) {
            $existingIds = array_merge(
                $existingIds,
                DB::table('mobile_role_permissions')
                    ->where('role_id', $role->id)
                    ->pluck('permission_id')
                    ->map(fn ($permissionId) => (int) $permissionId)
                    ->all(),
            );
        }
        foreach ($existingIds as $existingId) {
            if (! isset($allowedFlip[$existingId])) {
                $preservedIds[] = $existingId;
            }
        }

        $finalIds = array_values(array_unique(array_merge($permissionIds, $preservedIds)));

        $webRows = [];
        $mobileRows = [];
        foreach ($finalIds as $permissionId) {
            $row = [
                'role_id' => (int) $role->id,
                'permission_id' => $permissionId,
            ];
            if (isset($mobilePermissionIds[$permissionId])) {
                $mobileRows[] = $row;
            } else {
                $webRows[] = $row;
            }
        }

        DB::transaction(function () use ($role, $webRows, $mobileRows, $webOnly) {
            DB::table('role_permissions')->where('role_id', $role->id)->delete();
            foreach (array_chunk($webRows, 500) as $chunk) {
                DB::table('role_permissions')->insert($chunk);
            }
            if (! $webOnly) {
                DB::table('mobile_role_permissions')->where('role_id', $role->id)->delete();
                foreach (array_chunk($mobileRows, 500) as $chunk) {
                    DB::table('mobile_role_permissions')->insert($chunk);
                }
            }
        });

        app(UserPermissionService::class)->forgetRolePermissionCache((int) $role->id);
        CapabilitiesCacheInvalidator::forRole($role->fresh());

        return response()->json($this->rolePermissionsPayload(
            $role,
            $gate,
            $includeAdmin,
            $industry,
            ! $webOnly,
        ));
    }

    public function mobilePermissions(Request $request, string $id, ?string $nestedId = null)
    {
        $role = $this->findRoleOrFail($request, $this->resolveResourceId($id, $nestedId));

        return response()->json($this->mobileRolePermissionsPayload($role));
    }

    public function syncMobilePermissions(Request $request, string $id, ?string $nestedId = null)
    {
        $role = $this->findRoleOrFail($request, $this->resolveResourceId($id, $nestedId));
        $data = Validator::make($request->all(), [
            'permission_ids' => 'present|array',
            'permission_ids.*' => 'integer|exists:permissions,id',
        ])->validate();
        $permissionIds = collect($data['permission_ids'])
            ->map(fn ($permissionId) => (int) $permissionId)
            ->unique()
            ->values()
            ->all();
        if (array_diff($permissionIds, PermissionMatrixService::mobileAppPermissionIds()) !== []) {
            throw ValidationException::withMessages([
                'permission_ids' => ['Only AS Mobile permissions can be managed through this endpoint.'],
            ]);
        }

        $visibleIds = array_flip(array_map(
            static fn (array $permission): int => (int) $permission['id'],
            self::mobileOnlyPermissionMatrix(
                $this->permissionMatrixPayload($request),
            )['permissions'],
        ));
        $permissionIds = array_values(array_filter(
            $permissionIds,
            static fn (int $permissionId): bool => isset($visibleIds[$permissionId]),
        ));

        $existingIds = DB::table('mobile_role_permissions')
            ->where('role_id', $role->id)
            ->pluck('permission_id')
            ->map(fn ($permissionId) => (int) $permissionId)
            ->all();
        $preservedIds = array_values(array_filter(
            $existingIds,
            static fn (int $permissionId): bool => ! isset($visibleIds[$permissionId]),
        ));
        $finalIds = array_values(array_unique(array_merge($permissionIds, $preservedIds)));
        $rows = array_map(
            static fn (int $permissionId): array => [
                'role_id' => (int) $role->id,
                'permission_id' => $permissionId,
            ],
            $finalIds,
        );

        DB::transaction(function () use ($role, $rows) {
            DB::table('mobile_role_permissions')->where('role_id', $role->id)->delete();
            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('mobile_role_permissions')->insert($chunk);
            }
        });

        CapabilitiesCacheInvalidator::forRole($role->fresh());

        return response()->json($this->mobileRolePermissionsPayload($role));
    }

    public function permissionMatrix(Request $request)
    {
        return response()->json($this->permissionMatrixPayload($request));
    }

    public function webPermissionMatrix(Request $request)
    {
        return response()->json(
            self::webOnlyPermissionMatrix($this->permissionMatrixPayload($request)),
        );
    }

    public function mobilePermissionMatrix(Request $request)
    {
        return response()->json(
            self::mobileOnlyPermissionMatrix($this->permissionMatrixPayload($request)),
        );
    }

    /** @return array<string, mixed> */
    private function permissionMatrixPayload(Request $request): array
    {
        $gate = app(ErpContext::class)->gateForRequest($request);
        $includeAdmin = $this->includeAdminPermissionsWhenActing($request);
        $profile = (string) ($gate->organization()?->deployment_profile ?? 'wholesale_retail');
        // The Driving School roles screen manages driving permissions only; building the
        // matrix for the driving registry industry keeps it available even when the org
        // profile is retail with the driving module enabled.
        $drivingOnly = $this->isDrivingSchoolRequest($request);
        $industry = $drivingOnly ? 'driving' : IndustryRegistry::industryForProfile($profile);
        $orgId = (int) ($gate->organization()?->id ?? 0);

        $build = static fn (): array => PermissionMatrixService::uiMatrixPayload(
            $gate,
            $includeAdmin,
            $industry,
        );

        // Administration and other ERP application groups belong to their own admin screens.
        $decorate = static fn (array $payload): array => $drivingOnly
            ? self::drivingOnlyMatrix($payload)
            : $payload;

        // Cache per org + capabilities generation so module/section edits invalidate
        // via CapabilitiesCacheInvalidator → OrganizationCache::invalidateCapabilities.
        if ($orgId > 0) {
            $cacheKey = sprintf(
                'roles_perm_matrix:v2:%s:%s:%d:%d',
                PermissionMatrixService::registryCacheVersion(),
                $industry,
                $includeAdmin ? 1 : 0,
                OrganizationCache::capabilitiesVersion($orgId),
            );

            return $decorate(OrganizationCache::remember($orgId, $cacheKey, 600, $build));
        }

        return $decorate($build());
    }

    /** @param  array<string, mixed>  $payload
     *  @return array<string, mixed>
     */
    private static function webOnlyPermissionMatrix(array $payload): array
    {
        $mobileModules = ['centrix_as_mobile', 'intermediary_stock'];
        $payload['applications'] = array_values(array_filter(
            $payload['applications'] ?? [],
            static fn (array $application): bool => ! in_array(
                (string) ($application['id'] ?? ''),
                $mobileModules,
                true,
            ),
        ));
        $payload['groups'] = array_values(array_filter(
            $payload['groups'] ?? [],
            static fn (array $group): bool => ! in_array(
                (string) ($group['module'] ?? ''),
                $mobileModules,
                true,
            ),
        ));
        $payload['permissions'] = PermissionMatrixService::flattenPermissionsFromGroups($payload['groups']);

        return $payload;
    }

    /** @param  array<string, mixed>  $payload
     *  @return array<string, mixed>
     */
    private static function mobileOnlyPermissionMatrix(array $payload): array
    {
        $mobileModules = ['centrix_as_mobile', 'intermediary_stock'];
        $payload['applications'] = array_values(array_filter(
            $payload['applications'] ?? [],
            static fn (array $application): bool => in_array(
                (string) ($application['id'] ?? ''),
                $mobileModules,
                true,
            ),
        ));
        $payload['groups'] = array_values(array_filter(
            $payload['groups'] ?? [],
            static fn (array $group): bool => in_array(
                (string) ($group['module'] ?? ''),
                $mobileModules,
                true,
            ),
        ));
        $payload['permissions'] = PermissionMatrixService::flattenPermissionsFromGroups($payload['groups']);

        return $payload;
    }

    private function isDrivingSchoolRequest(Request $request): bool
    {
        return in_array('driving-school', $request->segments(), true);
    }

    /** @return list<int> */
    private function drivingPermissionIds(): array
    {
        return app(PermissionCatalog::class)
            ->all()
            ->filter(fn (Permission $permission) => (string) $permission->module === 'driving')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /** @param  array<string, mixed>  $payload */
    private static function drivingOnlyMatrix(array $payload): array
    {
        $groups = array_values(array_filter(
            $payload['groups'] ?? [],
            static fn (array $group) => (string) ($group['module'] ?? '') === 'driving',
        ));

        $applications = [];
        foreach ($payload['applications'] ?? [] as $application) {
            $modules = array_values(array_filter(
                $application['modules'] ?? [],
                static fn (array $module) => (string) ($module['module'] ?? '') === 'driving',
            ));
            if ($modules === []) {
                continue;
            }
            $application['modules'] = $modules;
            $applications[] = $application;
        }

        $payload['groups'] = $groups;
        $payload['applications'] = $applications;
        $payload['permissions'] = PermissionMatrixService::flattenPermissionsFromGroups($groups);

        return $payload;
    }

    /** Platform acting-as runs when Administration is off — still show admin.* in the matrix. */
    private function includeAdminPermissionsWhenActing(Request $request): bool
    {
        return (bool) $request->attributes->get('acting_organization_id');
    }

    private function industryForRequest(CapabilityGate $gate): string
    {
        $profile = (string) ($gate->organization()?->deployment_profile ?? 'wholesale_retail');

        return IndustryRegistry::industryForProfile($profile);
    }

    public function destroy(Request $request, string $id, ?string $nestedId = null)
    {
        $role = $this->findRoleOrFail($request, $this->resolveResourceId($id, $nestedId));
        $usersCount = User::query()->where('role_id', $role->id)->count();

        if ($usersCount > 0) {
            throw ValidationException::withMessages([
                'role' => "Cannot delete this role — {$usersCount} user(s) are still assigned. Reassign them first.",
            ]);
        }

        DB::table('role_permissions')->where('role_id', $role->id)->delete();
        app(UserPermissionService::class)->forgetRolePermissionCache((int) $role->id);
        $role->delete();

        return response()->json(null, 204);
    }

    private function findRoleOrFail(Request $request, string $id): Role
    {
        if ($id === '' || ! ctype_digit($id)) {
            abort(404, 'Role not found.');
        }

        $orgId = $this->access()->organizationId($request->user(), $request);
        $query = Role::query()
            ->where('id', (int) $id)
            ->where(function ($q) use ($orgId) {
                $q->whereNull('organization_id');
                if ($orgId) {
                    $q->orWhere('organization_id', $orgId);
                }
            });
        if ($this->isDrivingSchoolRequest($request)) {
            $this->whereDrivingRole($query, $orgId);
        }

        return $query->firstOrFail();
    }

    /** Restrict to the organization's own roles and global roles that grant driving access. */
    private function whereDrivingRole($query, ?int $orgId): void
    {
        $drivingIds = $this->drivingPermissionIds();
        $query->where(function ($q) use ($orgId, $drivingIds) {
            if ($orgId) {
                $q->where('organization_id', $orgId);
            }
            $q->orWhereExists(function ($sub) use ($drivingIds) {
                $sub->selectRaw('1')
                    ->from('role_permissions')
                    ->whereColumn('role_permissions.role_id', 'roles.id')
                    ->whereIn('role_permissions.permission_id', $drivingIds);
            });
        });
    }

    /** @return array{role_id: int, permission_ids: list<int>} */
    private function rolePermissionsPayload(
        Role $role,
        ?CapabilityGate $gate = null,
        bool $includeAdminWhenDisabled = false,
        ?string $industry = null,
        bool $includeMobile = false,
    ): array {
        // Return raw grants. Filtering through industryEnabledPermissionIds rebuilt the
        // full applications tree on every role click (~Roles page lag). The matrix UI only
        // renders visible cells; syncPermissions still strips / preserves out-of-matrix ids.
        unset($gate, $includeAdminWhenDisabled, $industry);

        $query = DB::table('role_permissions')
            ->where('role_id', $role->id)
            ->when(
                ! $includeMobile,
                fn ($query) => $query->whereNotIn(
                    'permission_id',
                    PermissionMatrixService::mobileAppPermissionIds(),
                ),
            )
            ->pluck('permission_id');
        if ($includeMobile) {
            $permissionIds = $query->merge(
                DB::table('mobile_role_permissions')
                    ->where('role_id', $role->id)
                    ->pluck('permission_id'),
            );
        } else {
            $permissionIds = $query;
        }
        $permissionIds = $permissionIds
            ->map(fn ($v) => (int) $v)
            ->unique()
            ->values()
            ->all();

        return [
            'role_id' => (int) $role->id,
            'permission_ids' => $permissionIds,
        ];
    }

    /** @return array{role_id: int, permission_ids: list<int>} */
    private function mobileRolePermissionsPayload(Role $role): array
    {
        $permissionIds = DB::table('mobile_role_permissions')
            ->where('role_id', $role->id)
            ->pluck('permission_id')
            ->map(fn ($permissionId) => (int) $permissionId)
            ->values()
            ->all();

        return [
            'role_id' => (int) $role->id,
            'permission_ids' => $permissionIds,
        ];
    }
}
