<?php

namespace App\Http\Middleware;

use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Routing\Middleware\ThrottleRequests;
use LogicException;

class DatabaseAuthThrottleRequests extends ThrottleRequests
{
    public function __construct(CacheFactory $cache, RateLimiter $rateLimiter)
    {
        $authLimiter = $rateLimiter->limiter('auth-login');
        if ($authLimiter === null) {
            throw new LogicException('The auth-login rate limiter has not been registered.');
        }

        $databaseLimiter = new RateLimiter($cache->store('database'));
        $databaseLimiter->for('auth-login', $authLimiter);

        parent::__construct($databaseLimiter);
    }
}
