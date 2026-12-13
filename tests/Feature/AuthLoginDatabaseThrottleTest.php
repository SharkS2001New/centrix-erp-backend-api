<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class AuthLoginDatabaseThrottleTest extends TestCase
{
    use RefreshesErpDatabase;

    public function test_auth_login_throttle_uses_database_when_default_cache_is_not_database(): void
    {
        config(['cache.default' => 'array']);
        $cachedItemsBefore = DB::table('cache')->count();
        $username = 'unknown-'.Str::random(12);

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.91'])
            ->postJson('/api/v1/auth/login', [
                'company_code' => 'UNKNOWN',
                'username' => $username,
                'password' => 'invalid',
                'client_id' => 'DB_LIMITER_TEST',
            ])
            ->assertUnprocessable();

        $this->assertGreaterThan($cachedItemsBefore, DB::table('cache')->count());
    }
}
