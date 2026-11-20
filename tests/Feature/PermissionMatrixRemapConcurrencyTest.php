<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Erp\PermissionMatrixService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class PermissionMatrixRemapConcurrencyTest extends TestCase
{
    use RefreshesErpDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.permission_remap_writer' => DB::connection()->getConfig()]);
        DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        DB::connection('permission_remap_writer')->statement('SET SESSION innodb_lock_wait_timeout = 1');
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        DB::purge('permission_remap_writer');
        parent::tearDown();
    }

    public function test_remap_preserves_a_legacy_grant_when_the_destination_was_removed_after_the_snapshot(): void
    {
        [$fromId, $toId] = $this->permissionPair();
        $role = Role::create(['role_name' => 'Remap concurrency role', 'scope' => 'org']);
        DB::table('role_permissions')->insert([
            ['role_id' => $role->id, 'permission_id' => $fromId],
            ['role_id' => $role->id, 'permission_id' => $toId],
        ]);
        DB::beginTransaction();
        DB::table('role_permissions')->get();
        $writer = DB::connection('permission_remap_writer');
        $writer->table('role_permissions')->where('role_id', $role->id)->where('permission_id', $toId)->delete();

        PermissionMatrixService::remapLegacyPermissionAssignments();
        DB::commit();

        $this->assertSame([$toId], $writer->table('role_permissions')->where('role_id', $role->id)->pluck('permission_id')->all());
    }

    public function test_missing_destination_rolls_back_the_role_remap(): void
    {
        [$fromId, $toId] = $this->permissionPair();
        $role = Role::create(['role_name' => 'Remap missing destination', 'scope' => 'org']);
        DB::table('role_permissions')->insert(['role_id' => $role->id, 'permission_id' => $fromId]);
        DB::beginTransaction();
        $this->assertTrue(Permission::whereKey($toId)->exists());
        $writer = DB::connection('permission_remap_writer');
        $writer->table('permissions')->where('id', $toId)->delete();

        try {
            PermissionMatrixService::remapLegacyPermissionAssignments();
            $this->fail('A failed replacement write must abort the remap.');
        } catch (QueryException $e) {
            $this->assertSame(1452, $e->errorInfo[1]); // Foreign key on the missing destination.
        }
        DB::commit();
        $this->assertSame([$fromId], $writer->table('role_permissions')->where('role_id', $role->id)->pluck('permission_id')->all());
    }

    public function test_destination_deny_committed_during_a_read_committed_remap_is_preserved(): void
    {
        DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        [$fromId, $toId] = $this->permissionPair();
        $user = User::where('username', 'admin')->firstOrFail();
        DB::table('user_permission_overrides')->where('user_id', $user->id)->delete();
        DB::table('user_permission_overrides')->insert([
            'user_id' => $user->id, 'permission_id' => $fromId, 'effect' => 'grant',
        ]);
        $writer = DB::connection('permission_remap_writer');
        $wroteDeny = false;
        DB::connection()->beforeExecuting(function ($sql) use ($writer, $user, $toId, &$wroteDeny) {
            if (! $wroteDeny && str_starts_with($sql, 'insert') && str_contains($sql, 'user_permission_overrides')) {
                $writer->table('user_permission_overrides')->insert([
                    'user_id' => $user->id, 'permission_id' => $toId, 'effect' => 'deny',
                ]);
                $wroteDeny = true;
            }
        });

        PermissionMatrixService::remapLegacyPermissionAssignments();

        $this->assertTrue($wroteDeny);
        $this->assertSame([$toId => 'deny'], $writer->table('user_permission_overrides')
            ->where('user_id', $user->id)->pluck('effect', 'permission_id')->all());
    }

    public function test_noop_remap_allows_another_connection_to_insert_destination_grants(): void
    {
        [$fromId, $toId] = $this->permissionPair();
        $role = Role::create(['role_name' => 'Remap no-op role', 'scope' => 'org']);
        $user = User::where('username', 'admin')->firstOrFail();
        DB::table('user_permission_overrides')->where('user_id', $user->id)->delete();
        $this->assertFalse(DB::table('role_permissions')->where('permission_id', $fromId)->exists());
        $this->assertFalse(DB::table('user_permission_overrides')->where('permission_id', $fromId)->exists());

        DB::beginTransaction();
        PermissionMatrixService::remapLegacyPermissionAssignments();
        $writer = DB::connection('permission_remap_writer');
        $this->assertTrue($writer->table('user_permission_overrides')->insert([
            'user_id' => $user->id, 'permission_id' => $toId, 'effect' => 'deny',
        ]));
        $this->assertTrue($writer->table('role_permissions')->insert([
            'role_id' => $role->id, 'permission_id' => $toId,
        ]));
        DB::rollBack();
    }

    public function test_stale_candidates_do_not_overwrite_an_already_migrated_override(): void
    {
        [$fromId, $toId] = $this->permissionPair();
        $user = User::where('username', 'admin')->firstOrFail();
        DB::table('user_permission_overrides')->where('user_id', $user->id)->delete();
        DB::table('user_permission_overrides')->insert([
            'user_id' => $user->id, 'permission_id' => $fromId, 'effect' => 'grant',
        ]);
        $default = DB::getDefaultConnection();
        DB::beginTransaction();
        DB::table('user_permission_overrides')->get();
        try {
            DB::setDefaultConnection('permission_remap_writer');
            PermissionMatrixService::remapLegacyPermissionAssignments();
            DB::table('user_permission_overrides')->where('user_id', $user->id)
                ->where('permission_id', $toId)->update(['effect' => 'deny']);
        } finally {
            DB::setDefaultConnection($default);
        }

        PermissionMatrixService::remapLegacyPermissionAssignments();
        DB::commit();
        $overrides = DB::connection('permission_remap_writer')->table('user_permission_overrides')
            ->where('user_id', $user->id)->get(['permission_id', 'effect'])->toArray();
        $this->assertEquals([(object) ['permission_id' => $toId, 'effect' => 'deny']], $overrides);
    }

    public function test_override_remap_batches_reads_and_preserves_denials_across_batches(): void
    {
        [$fromId, $toId] = $this->permissionPair();
        $admin = User::where('username', 'admin')->firstOrFail();
        $users = [];
        for ($i = 0; $i < 600; $i++) {
            $users[] = [
                'organization_id' => $admin->organization_id,
                'role_id' => $admin->role_id,
                'username' => 'remap_batch_'.$i,
                'full_name' => 'Remap batch user',
                'password' => $admin->getRawOriginal('password'),
            ];
        }
        foreach (array_chunk($users, 250) as $chunk) {
            DB::table('users')->insert($chunk);
        }
        $userIds = DB::table('users')->where('username', 'like', 'remap_batch_%')->orderBy('id')->pluck('id');
        $rows = [];
        foreach ($userIds as $i => $userId) {
            $rows[] = ['user_id' => $userId, 'permission_id' => $fromId, 'effect' => $i % 4 === 0 ? 'deny' : 'grant'];
            $rows[] = ['user_id' => $userId, 'permission_id' => $toId, 'effect' => $i % 4 === 2 ? 'deny' : 'grant'];
        }
        foreach (array_chunk($rows, 250) as $chunk) {
            DB::table('user_permission_overrides')->insert($chunk);
        }

        DB::enableQueryLog();
        PermissionMatrixService::remapLegacyPermissionAssignments();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $overrideReads = array_filter($queries, fn ($query) => str_starts_with($query['query'], 'select')
            && str_contains($query['query'], 'user_permission_overrides'));
        $this->assertLessThanOrEqual(4, count($overrideReads));
        foreach ($queries as $query) {
            $this->assertLessThanOrEqual(800, count($query['bindings']));
        }
        $this->assertSame(0, DB::table('user_permission_overrides')->where('permission_id', $fromId)->count());
        $this->assertSame(600, DB::table('user_permission_overrides')->whereIn('user_id', $userIds)->count());
        $this->assertSame(300, DB::table('user_permission_overrides')->whereIn('user_id', $userIds)->where('effect', 'deny')->count());
    }

    /** @return array{int, int} */
    private function permissionPair(): array
    {
        $legacy = Permission::firstOrCreate(['permission_code' => 'mobile.orders.create'], [
            'permission_name' => 'Legacy mobile create for remap test', 'module' => 'mobile',
        ]);
        $target = Permission::where('permission_code', 'mobile_sales.orders.create')->firstOrFail();

        return [(int) $legacy->id, (int) $target->id];
    }
}
