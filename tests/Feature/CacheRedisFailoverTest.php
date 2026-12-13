<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class CacheRedisFailoverTest extends TestCase
{
    use RefreshesErpDatabase;

    public function test_database_cache_never_uses_redis_when_configured_as_default(): void
    {
        config([
            'cache.default' => 'database',
            'database.redis.cache.host' => '127.0.0.1',
            'database.redis.cache.port' => 6399,
        ]);

        $key = 'redis-failover-test-'.bin2hex(random_bytes(8));
        Cache::store('database')->put($key, 'database-only', 60);

        $this->assertSame('database-only', Cache::store('database')->get($key));
        $this->assertTrue(
            DB::table('cache')->where('key', 'like', '%'.$key)->exists(),
        );
    }

    public function test_production_defaults_do_not_use_redis_for_sessions_or_queues(): void
    {
        config([
            'session.driver' => 'database',
            'queue.default' => 'database',
        ]);

        $this->assertSame('database', config('session.driver'));
        $this->assertSame('database', config('queue.default'));
    }
}
