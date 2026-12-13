<?php

namespace Tests\Feature;

use App\Services\Auth\AuthChallengeCache;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class AuthChallengeCacheTest extends TestCase
{
    use RefreshesErpDatabase;

    public function test_challenge_pull_uses_database_cache_independent_of_default_store(): void
    {
        config(['cache.default' => 'array']);
        $key = 'test-auth-challenge-'.bin2hex(random_bytes(8));
        $payload = ['user_id' => 42, 'challenge' => 'test-value'];

        AuthChallengeCache::put($key, $payload, 60);

        $this->assertSame($payload, AuthChallengeCache::pull($key));
        $this->assertNull(AuthChallengeCache::pull($key));
    }
}
