<?php

namespace Tests\Unit;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Auth\PermissionCatalog;
use App\Services\Auth\UserPermissionService;
use App\Services\Erp\PermissionMatrixService;
use Illuminate\Cache\Events\KeyForgotten;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PermissionMatrixMaintenanceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Dedicated, disposable connection: never migrate or reset the local ERP database.
        config([
            'database.default' => 'permission_maintenance_test',
            'database.connections.permission_maintenance_test' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
            'cache.default' => 'array',
        ]);
        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('permission_code')->unique();
            $table->string('permission_name')->unique();
            $table->string('module');
        });
        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('role_name');
        });
        Schema::create('role_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('role_id');
            $table->unsignedBigInteger('permission_id')->index();
            $table->unique(['role_id', 'permission_id']);
        });
        Schema::create('user_permission_overrides', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('permission_id')->index();
            $table->string('effect');
            $table->primary(['user_id', 'permission_id']);
        });
    }

    protected function tearDown(): void
    {
        DB::purge('permission_maintenance_test');
        parent::tearDown();
    }

    public function test_catalog_sync_preserves_existing_metadata_and_uses_bounded_queries(): void
    {
        $existing = Permission::create([
            'permission_code' => 'sales.orders.view',
            'permission_name' => 'Existing custom label',
            'module' => 'custom',
        ]);
        $catalog = app(PermissionCatalog::class);
        $this->assertNull($catalog->idByCode('sales.create'));

        PermissionMatrixService::ensureRegistryPermissions();
        PermissionMatrixService::ensureCapabilityCodes();

        $this->assertSame('Existing custom label', $existing->fresh()->permission_name);
        $this->assertSame('custom', $existing->fresh()->module);
        $this->assertNotNull($catalog->idByCode('sales.create'));
        $this->assertSame('mobile_sales', Permission::where('permission_code', 'mobile.access')->value('module'));
        $this->assertSame(count(array_unique(PermissionMatrixService::allRegistryCodes())), Permission::whereIn('permission_code', PermissionMatrixService::allRegistryCodes())->count());

        DB::enableQueryLog();
        PermissionMatrixService::ensureRegistryPermissions();
        PermissionMatrixService::ensureCapabilityCodes();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(2, count($queries), 'Existing catalog should require at most two bulk reads.');
        $this->assertSame([], $this->insertQueries($queries));
    }

    public function test_completed_global_sync_does_not_attempt_duplicate_grants(): void
    {
        for ($i = 0; $i < 10; $i++) {
            Role::create(['role_name' => $i % 2 === 0 ? 'Administrator' : 'Admin']);
        }
        PermissionMatrixService::ensure();
        $before = DB::table('role_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray();

        DB::enableQueryLog();
        PermissionMatrixService::ensure();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(100, count($queries), 'Repeated maintenance queries: '.count($queries));
        $this->assertSame([], $this->insertQueries($queries), 'Existing grants should not generate INSERT attempts.');
        $this->assertEquals($before, DB::table('role_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray());
    }

    public function test_grant_helpers_preserve_eligibility_and_invalidate_role_cache(): void
    {
        PermissionMatrixService::ensureRegistryPermissions();
        PermissionMatrixService::ensureCapabilityCodes();
        $ids = Permission::pluck('id', 'permission_code');
        $admin = Role::create(['role_name' => 'Administrator']);
        $operator = Role::create(['role_name' => 'Operator']);
        $unassigned = Role::create(['role_name' => 'Cashier']);
        DB::table('role_permissions')->insert([
            ['role_id' => $operator->id, 'permission_id' => $ids['dashboard.overview.view']],
            ['role_id' => $operator->id, 'permission_id' => $ids['pos.checkout.create']],
        ]);
        Cache::put('role_permission_ids:'.$operator->id, [], 3600);
        request()->attributes->set('user_permission_service.role_permission_ids.'.$operator->id, []);

        PermissionMatrixService::ensureNotificationsForBackofficeRoles();
        PermissionMatrixService::ensureCollectPaymentForPosCashierRoles();
        PermissionMatrixService::ensureShopDebtorsForAdminRoles();
        PermissionMatrixService::ensureCentrixPaymentsForAdminRoles();

        $operatorIds = DB::table('role_permissions')->where('role_id', $operator->id)->pluck('permission_id')->all();
        $this->assertEqualsCanonicalizing([
            $ids['dashboard.overview.view'], $ids['pos.checkout.create'],
            $ids['admin.notifications.view'], $ids['sales.collect_payment.create'],
        ], $operatorIds);
        $this->assertSame(0, DB::table('role_permissions')->where('role_id', $unassigned->id)->count());
        $this->assertTrue(DB::table('role_permissions')->where('role_id', $admin->id)->where('permission_id', $ids['admin.notifications.view'])->exists());
        $this->assertFalse(Cache::has('role_permission_ids:'.$operator->id));
        $this->assertFalse(request()->attributes->has('user_permission_service.role_permission_ids.'.$operator->id));
    }

    public function test_failed_sync_is_not_cached_as_complete_and_can_be_retried(): void
    {
        $key = 'erp:permission_matrix:ensure_done:'.PermissionMatrixService::registryCacheVersion();
        $fail = true;
        DB::connection()->beforeExecuting(function ($sql) use (&$fail) {
            if ($fail && str_contains($sql, 'roles')) {
                throw new \RuntimeException('Simulated maintenance failure');
            }
        });
        try {
            PermissionMatrixService::ensureCached();
            $this->fail('Expected the simulated failure.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Simulated maintenance failure', $e->getMessage());
        }
        $this->assertFalse(Cache::has($key));

        $fail = false;
        PermissionMatrixService::ensureCached();
        $this->assertTrue(Cache::get($key));
    }

    public function test_legacy_remap_preserves_overrides_and_existing_destination_grants(): void
    {
        PermissionMatrixService::ensureRegistryPermissions();
        $legacy = Permission::create([
            'permission_code' => 'mobile.orders.create',
            'permission_name' => 'Legacy mobile order create',
            'module' => 'mobile',
        ]);
        $targetId = (int) Permission::where('permission_code', 'mobile_sales.orders.create')->value('id');
        $role = Role::create(['role_name' => 'Legacy field sales']);
        DB::table('role_permissions')->insert([
            ['role_id' => $role->id, 'permission_id' => $legacy->id],
            ['role_id' => $role->id, 'permission_id' => $targetId],
        ]);
        DB::table('user_permission_overrides')->insert([
            ['user_id' => 1, 'permission_id' => $legacy->id, 'effect' => 'grant'],
            ['user_id' => 2, 'permission_id' => $legacy->id, 'effect' => 'deny'],
        ]);
        Cache::put('role_permission_ids:'.$role->id, [$legacy->id, $targetId], 3600);

        PermissionMatrixService::remapLegacyPermissionAssignments();

        $this->assertSame([$targetId], DB::table('role_permissions')->where('role_id', $role->id)->pluck('permission_id')->all());
        $this->assertSame(['grant', 'deny'], DB::table('user_permission_overrides')->where('permission_id', $targetId)->orderBy('user_id')->pluck('effect')->all());
        $this->assertFalse(Cache::has('role_permission_ids:'.$role->id));
    }

    public function test_remap_preserves_cached_denials_and_merges_conflicting_overrides(): void
    {
        PermissionMatrixService::ensureRegistryPermissions();
        $legacy = Permission::create(['permission_code' => 'mobile.orders.create', 'permission_name' => 'Legacy create', 'module' => 'mobile']);
        $target = (int) Permission::where('permission_code', 'mobile_sales.orders.create')->value('id');
        $role = Role::create(['role_name' => 'Sales']);
        DB::table('role_permissions')->insert(['role_id' => $role->id, 'permission_id' => $legacy->id]);
        foreach ([['deny', 'deny'], ['deny', 'grant'], ['grant', 'deny'], ['grant', 'grant']] as $i => [$old, $new]) {
            DB::table('user_permission_overrides')->insert([
                ['user_id' => $i + 1, 'permission_id' => $legacy->id, 'effect' => $old],
                ['user_id' => $i + 1, 'permission_id' => $target, 'effect' => $new],
            ]);
        }
        DB::table('user_permission_overrides')->insert(['user_id' => 5, 'permission_id' => $legacy->id, 'effect' => 'deny']);
        $user = new User;
        $user->id = 5;
        $user->role_id = $role->id;
        $permissions = app(UserPermissionService::class);
        $this->assertSame([], $permissions->effectivePermissionIds($user));
        PermissionMatrixService::remapLegacyPermissionAssignments();
        $this->assertSame([], $permissions->effectivePermissionIds($user));
        $this->assertSame(['deny', 'deny', 'deny', 'grant', 'deny'], DB::table('user_permission_overrides')->orderBy('user_id')->pluck('effect')->all());
        $this->assertSame([$target], DB::table('role_permissions')->pluck('permission_id')->all());
        PermissionMatrixService::remapLegacyPermissionAssignments();
        $this->assertSame(5, DB::table('user_permission_overrides')->count());
    }

    public function test_remap_failure_rolls_back_grants_and_overrides(): void
    {
        PermissionMatrixService::ensureRegistryPermissions();
        $legacy = Permission::create(['permission_code' => 'mobile.orders.create', 'permission_name' => 'Legacy create', 'module' => 'mobile']);
        DB::table('role_permissions')->insert(['role_id' => 1, 'permission_id' => $legacy->id]);
        DB::table('user_permission_overrides')->insert(['user_id' => 1, 'permission_id' => $legacy->id, 'effect' => 'deny']);
        $fail = true;
        DB::connection()->beforeExecuting(function ($sql) use (&$fail) {
            if ($fail && str_starts_with($sql, 'delete') && str_contains($sql, 'role_permissions')) {
                throw new \RuntimeException('Partial remap');
            }
        });
        try {
            PermissionMatrixService::remapLegacyPermissionAssignments();
            $this->fail('Expected failure');
        } catch (\RuntimeException $e) {
            $this->assertSame('Partial remap', $e->getMessage());
        }
        $this->assertSame([$legacy->id], DB::table('role_permissions')->pluck('permission_id')->all());
        $this->assertSame([$legacy->id], DB::table('user_permission_overrides')->pluck('permission_id')->all());
        $fail = false;
        PermissionMatrixService::remapLegacyPermissionAssignments();
        $this->assertNotSame([$legacy->id], DB::table('role_permissions')->pluck('permission_id')->all());
    }

    public function test_completion_marker_waits_for_outer_commit_and_rollback_allows_retry(): void
    {
        Role::create(['role_name' => 'Administrator']);
        $key = 'erp:permission_matrix:ensure_done:'.PermissionMatrixService::registryCacheVersion();
        DB::beginTransaction();
        DB::beginTransaction();
        PermissionMatrixService::ensureCached();
        DB::commit();
        $this->assertFalse(Cache::has($key));
        DB::rollBack();
        $this->assertFalse(Cache::has($key));
        $this->assertSame(0, DB::table('role_permissions')->count());
        DB::beginTransaction();
        PermissionMatrixService::ensureCached();
        $this->assertFalse(Cache::has($key));
        DB::commit();
        $this->assertTrue(Cache::get($key));
        $this->assertGreaterThan(0, DB::table('role_permissions')->count());
    }

    public function test_large_role_grant_bounds_query_bindings(): void
    {
        PermissionMatrixService::ensureRegistryPermissions();
        $checkout = (int) Permission::where('permission_code', 'pos.checkout.create')->value('id');
        $collect = (int) Permission::where('permission_code', 'sales.collect_payment.create')->value('id');
        foreach (array_chunk(range(1, 65535), 400) as $roles) {
            DB::table('role_permissions')->insert(array_map(fn ($id) => ['role_id' => $id, 'permission_id' => $checkout], $roles));
        }
        DB::connection()->beforeExecuting(function ($sql, $bindings) {
            $this->assertLessThanOrEqual(800, count($bindings));
        });
        PermissionMatrixService::ensureCollectPaymentForPosCashierRoles();
        $this->assertSame(65535, DB::table('role_permissions')->where('permission_id', $collect)->count());
    }

    public function test_permission_checks_preserve_denials_during_remap_cache_eviction(): void
    {
        $legacy = Permission::create(['permission_code' => 'mobile.orders.create', 'permission_name' => 'Legacy create', 'module' => 'mobile']);
        $target = Permission::create(['permission_code' => 'mobile_sales.orders.create', 'permission_name' => 'Create', 'module' => 'mobile_sales']);
        DB::table('role_permissions')->insert(['role_id' => 1, 'permission_id' => $legacy->id]);
        DB::table('user_permission_overrides')->insert(['user_id' => 1, 'permission_id' => $legacy->id, 'effect' => 'deny']);
        $user = new User;
        $user->id = 1;
        $user->role_id = 1;
        $service = app(UserPermissionService::class);
        $this->assertSame([], $service->effectivePermissionIds($user));

        $observed = [];
        Event::listen(KeyForgotten::class, function ($event) use (&$observed, $service, $user) {
            if (! in_array($event->key, ['role_permission_ids:1', 'user_permission_overrides:1:grant', 'user_permission_overrides:1:deny'], true)) {
                return;
            }
            // A separate request starts between each pair of cache evictions.
            $this->clearPermissionRequestCache();
            $observed[] = [
                'effective' => $service->effectivePermissionIds($user),
                'assigned' => $service->roleAssignedPermissionIds($user),
            ];
        });
        PermissionMatrixService::remapLegacyPermissionAssignments();
        $this->assertCount(3, $observed);
        foreach ($observed as $result) {
            $this->assertSame(['effective' => [], 'assigned' => []], $result);
        }
        $this->assertSame([$target->id], DB::table('role_permissions')->pluck('permission_id')->all());
        $this->assertSame([], $service->effectivePermissionIds($user));
    }

    public function test_mixed_old_and_new_grants_are_denied_in_either_direction_without_changing_raw_overrides(): void
    {
        $legacy = Permission::create(['permission_code' => 'mobile.orders.create', 'permission_name' => 'Legacy create', 'module' => 'mobile']);
        // The request's catalog predates creation of the replacement permission.
        $this->assertNull(app(PermissionCatalog::class)->idByCode('mobile_sales.orders.create'));
        $target = Permission::create(['permission_code' => 'mobile_sales.orders.create', 'permission_name' => 'Create', 'module' => 'mobile_sales']);
        $unrelated = Permission::create(['permission_code' => 'sales.orders.view', 'permission_name' => 'View orders', 'module' => 'sales']);
        $user = new User;
        $user->id = 1;
        $user->role_id = 1;
        $service = app(UserPermissionService::class);
        foreach ([[$legacy->id, $target->id], [$target->id, $legacy->id]] as [$denyId, $grantId]) {
            $this->clearPermissionRequestCache();
            Cache::put('role_permission_ids:1', [$grantId, $unrelated->id], 120);
            Cache::put('user_permission_overrides:1:grant', [$grantId], 120);
            Cache::put('user_permission_overrides:1:deny', [$denyId], 120);
            $this->assertSame([$unrelated->id], $service->effectivePermissionIds($user));
            $this->assertSame([$unrelated->id], $service->roleAssignedPermissionIds($user));
            $this->assertSame([$denyId], $service->denyIds(1));
        }
    }

    public function test_large_administrator_heal_bounds_queries_and_reports_actual_insertions(): void
    {
        $permission = Permission::create(['permission_code' => 'sales.orders.view', 'permission_name' => 'View orders', 'module' => 'sales']);
        foreach (array_chunk(range(1, 65535), 400) as $roles) {
            DB::table('roles')->insert(array_map(fn ($id) => ['id' => $id, 'role_name' => 'Administrator'], $roles));
        }
        DB::connection()->beforeExecuting(function ($sql, $bindings) {
            $this->assertLessThanOrEqual(800, count($bindings));
        });
        $this->assertSame(65535, PermissionMatrixService::ensureAdministratorIndustryCatalogPermissions());
        $this->assertSame(0, PermissionMatrixService::ensureAdministratorIndustryCatalogPermissions());
        $this->assertSame(65535, DB::table('role_permissions')->where('permission_id', $permission->id)->count());
    }

    public function test_large_hr_heal_bounds_queries_and_reports_actual_insertions(): void
    {
        config(['permission_registry.groups' => ['hr' => ['label' => 'HR', 'features' => [
            'attendance' => ['label' => 'Attendance', 'actions' => ['view']],
            'absents' => ['label' => 'Absents', 'actions' => ['view']],
        ]]]]);
        PermissionMatrixService::ensureRegistryPermissions();
        $trigger = (int) Permission::where('permission_code', 'hr.attendance.view')->value('id');
        $target = (int) Permission::where('permission_code', 'hr.absents.view')->value('id');
        foreach (array_chunk(range(1, 65535), 400) as $roles) {
            DB::table('role_permissions')->insert(array_map(fn ($id) => ['role_id' => $id, 'permission_id' => $trigger], $roles));
        }
        DB::connection()->beforeExecuting(function ($sql, $bindings) {
            $this->assertLessThanOrEqual(800, count($bindings));
        });
        $this->assertSame(65535, PermissionMatrixService::ensureHrTimeAttendancePagesForExistingRoles());
        $this->assertSame(0, PermissionMatrixService::ensureHrTimeAttendancePagesForExistingRoles());
        $this->assertSame(65535, DB::table('role_permissions')->where('permission_id', $target)->count());
    }

    public function test_hr_heal_preserves_trigger_eligibility_and_counts_overlapping_grants_once(): void
    {
        PermissionMatrixService::ensureRegistryPermissions();
        PermissionMatrixService::ensureCapabilityCodes();
        $ids = Permission::pluck('id', 'permission_code');
        DB::table('role_permissions')->insert([
            ['role_id' => 1, 'permission_id' => $ids['hr.attendance.view']],
            ['role_id' => 2, 'permission_id' => $ids['hr.view']],
            ['role_id' => 3, 'permission_id' => $ids['hr.attendance.view']],
            ['role_id' => 3, 'permission_id' => $ids['hr.view']],
            ['role_id' => 4, 'permission_id' => $ids['sales.orders.view']],
        ]);
        $this->assertSame(19, PermissionMatrixService::ensureHrTimeAttendancePagesForExistingRoles());
        $this->assertSame(0, PermissionMatrixService::ensureHrTimeAttendancePagesForExistingRoles());
        foreach ([1 => 6, 2 => 8, 3 => 9, 4 => 1] as $role => $count) {
            $this->assertSame($count, DB::table('role_permissions')->where('role_id', $role)->count());
        }
        $this->assertFalse(DB::table('role_permissions')->where('role_id', 1)->where('permission_id', $ids['hr.pending_overtime.view'])->exists());
    }

    private function clearPermissionRequestCache(): void
    {
        foreach (array_keys(request()->attributes->all()) as $key) {
            if (str_starts_with($key, 'user_permission_service.')) {
                request()->attributes->remove($key);
            }
        }
    }

    private function insertQueries(array $queries): array
    {
        return array_values(array_filter($queries, fn ($query) => str_starts_with(strtolower($query['query']), 'insert')));
    }
}
