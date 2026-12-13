# Work log - Redis OOM and Composer audit

Date: 2026-12-13
Topic: Login failures from Redis maxmemory and Pint security advisory

## Findings

- The reported `OOM command not allowed when used memory > 'maxmemory'` means
  Redis is rejecting new writes after reaching its configured memory ceiling.
- The backend image uses Redis for both Laravel cache and sessions. The
  deployment also uses the same Redis service for queue jobs.
- The Redis Helm defaults set `maxmemory` to 768 MB, with a 1 GiB container
  memory limit and `volatile-lru` eviction. Queue keys without expirations are
  not eligible for this eviction policy. If no expiring keys can be evicted,
  writes for login throttling, sessions, and other features can fail.
- The prod overlay inherits these chart defaults. This code environment has no
  `kubectl` or `helm`, so live Redis memory, evictions, queue backlog, and
  cluster headroom were not inspected.
- Do not switch the shared Redis instance to `allkeys-*` eviction or flush it:
  that can evict session or queue data. An authorized operator should inspect
  Redis memory/stats and queue depth, then increase Redis memory and its
  `maxmemory` together with adequate container/node headroom. Keep the memory
  ceiling below the container limit to allow Redis overhead and persistence.

## Composer advisory

- `composer audit` found `laravel/pint` v1.29.1 affected by
  PKSA-dsy9-9bhh-pkx6 (arbitrary file write outside the project, medium).
- Updated the dev dependency constraint and lockfile to Pint v1.32.3, which is
  above the advisory's fixed version v1.32.2. CI and the production image use
  PHP 8.4; the production image installs dependencies with `--no-dev`.
- Post-update `composer audit` reported no security vulnerability advisories.

## Verification and limits

- `composer update laravel/pint --with-dependencies --no-interaction`
  completed successfully.
- `composer audit` passed after the update.
- The Redis issue remains an infrastructure capacity incident; no live Redis
  data or production settings were accessed or changed.
- No commit or push was made.

## Temporary API cache bypass

- The API deployment explicitly set `CACHE_STORE=redis` in its Redis env
  helper, which overrides the value in its environment Secret. The API routes
  are token-based and do not use Laravel stateful sessions.
- Added a configurable API cache store to the Helm helper and set the
  production overlay to use the database cache store. This keeps Laravel
  cache-backed throttling enabled, including login throttling, while bypassing
  Redis for the API's default cache. The existing `cache` and `cache_locks`
  tables are created by the application's initial cache-table migration.
- Redis queue and session connections remain configured. Queue-related
  operations can still fail while Redis is rejecting writes; this workaround
  does not move or discard queued jobs.
- The database cache selection increases MySQL cache reads/writes. Monitor DB
  load while active. After Redis is healthy, clear/rebuild the Redis cache
  before switching the API default back to Redis to avoid serving stale keys
  left over from before the bypass.
- Helm tooling and cluster access are unavailable here. The chart change is
  not deployed; production remains unchanged until an authorized deployment.

## Workaround verification

- The production values YAML parsed successfully with `redis.cacheStore`
  resolving to `database`; `git diff --check` passed for the chart edits.
- Laravel's cache limiter is configured as `null`, so it follows the selected
  default cache store. With the production override, rate-limit counters use
  the database cache along with other default API cache operations.
- `OrganizationCompanyCodeLoginTest.php`: two tests passed. The platform
  super-admin username test returned 422 `Invalid credentials` because its
  expected test account was unavailable in the local fixture. No cache
  workaround assertion failed.
- Helm rendering and production login could not be verified because Helm and
  cluster access are unavailable. The change remains undeployed.

## Login-only scope correction

- The user clarified that only authentication must bypass Redis. The broader
  API cache-store override described above was removed from the Helm files
  before any deployment.
- Login, PIN, passkey, two-factor, logout, and login-related PIN operations now
  use the database cache for auth rate limits and ephemeral auth state. Existing
  rate-limit thresholds remain active. General ERP cache, unrelated API rate
  limits, Redis sessions, and queue connections remain unchanged.
- Production is still unchanged until the backend application code is deployed.

## Final login-only implementation and verification

- Login-related routes now use `DatabaseAuthThrottleRequests`, which reuses
  the registered `auth-login` limits but stores their counters in the database
  cache. The existing per-IP and per-user limits are retained; unrelated
  throttles remain on their configured cache store.
- PIN lockout counters, passkey login/MFA/unlock challenges, and POS-login
  permission lookups use the database cache on their authentication paths.
  General ERP cache settings and Redis queue/session configuration are
  unchanged. The broad Helm cache override was removed.
- Focused verification passed: 5 tests / 20 assertions covering database-backed
  login throttling, challenge pull, PIN lockout, hospitality PIN login, and POS
  login authorization. PHP lint and Pint checks for the new middleware and
  focused tests passed.
- Pint's broader check on touched legacy files reports additional formatting
  changes; unrelated sections were not reformatted.
- No production deployment was performed. Users will see the bypass only
  after the backend application is deployed.

## Automatic Redis failure policy

- Cache defaults to the Laravel `failover` store: Redis is attempted first,
  and cache reads/writes fall back to the MySQL `cache` and `cache_locks`
  tables on Redis connection or write failure.
- Sessions and queues do not use Redis by default. Production now sets
  `SESSION_DRIVER=database` and `QUEUE_CONNECTION=database`, preventing Redis
  OOM or Redis outage from blocking authentication sessions or queued jobs.
- Redis remains an optional performance and compatibility connection.
  Restoring Redis memory does not require database cache migration or session
  invalidation.
- Focused failover test passed with Redis configured on an unavailable port:
  cache writes and reads continued through the database fallback.
- The Docker image, K3s chart defaults, production overlay, and standalone
  environment examples now use the same policy.

## Remaining live Redis exception diagnosis

- A Redis Lua-script exception is not evidence that login bypass is inactive.
  Laravel Redis cache operations and locks execute Lua scripts. While Redis
  is at maxmemory, even a script-based lock/add can return
  `OOM command not allowed`.
- The application cache now uses the `failover` store, which attempts Redis
  first and catches a Redis OOM before retrying the database cache. The
  database-cache test passed with an unavailable Redis port.
- Direct Redis calls remain only for Redis-specific health/telemetry and
  Redis-specific operations. They are not used for login credential issuance;
  authentication already stores throttle counters and challenges in MySQL.
- Updated queue worker, scheduler, and Reverb chart helpers so those pods no
  longer override the application to Redis cache/session settings. Queue
  worker and scheduler queues now default to database. Reverb can continue to
  lose Redis-specific real-time transport during the incident, but core ERP
  login/API operations no longer depend on it.

## Full temporary Redis bypass — 2026-12-13

- The production Helm overlay now sets the API cache, Laravel sessions, and
  Laravel queues to database-backed stores:

  ```text
  CACHE_STORE=database
  SESSION_DRIVER=database
  QUEUE_CONNECTION=database
  ```

- The Helm Redis env helper was changed to make cache and session stores
  configurable while preserving Redis connection variables for restoration.
  The queue store was already configurable through `queue.connection`.
- The production overlay selects database mode for all three stores.
- Required application tables exist: `cache`, `cache_locks`, `sessions`, and
  `jobs`. Database-backed sessions and queues do not require Redis.
- Pending jobs already in Redis are not migrated by this setting. An
  authorized operator must decide whether to drain/preserve them before Redis
  is restored. Switching back later requires replaying or migrating Redis jobs
  and clearing stale database cache entries only if/when the Redis cache is
  trusted.
- Production database cache and queue load will increase. Existing API data
  remains in MySQL; Redis remains only a dormant connection/deployment
  dependency until restored.
- The Helm chart change is not deployed because Helm and cluster tooling/access
  are unavailable in this environment.

## Migration Job PodSecurity fix

- GitHub Actions reported that the restricted namespace policy would reject
  the migrate container unless it set `allowPrivilegeEscalation=false`,
  dropped all Linux capabilities, ran as a non-root user, and used a
  RuntimeDefault seccomp profile.
- The migration Job template now sets the pod and migrate container to UID/GID
  33 (`www-data`), with `runAsNonRoot`, `fsGroup=33`,
  `fsGroupChangePolicy=OnRootMismatch`, dropped capabilities, and
  `seccompProfile.type=RuntimeDefault`.
- This is migration-specific; the Apache API Deployment security context was
  not changed.
- The chart diff and values YAML passed local whitespace/YAML checks. Kubernetes
  Helm rendering and live Job logs were unavailable locally because Helm and
  cluster credentials are not installed in this environment.

## No-Redis cache mode

- ERP cache is now database-only. `CACHE_STORE=database` is the default in the
  application Dockerfile and K3s API, worker, scheduler, and Reverb charts.
- Redis remains configured only as an optional external connection.
- ERP Speed Redis telemetry is disabled unless
  `PLATFORM_SPEED_REDIS_ENABLED=true`; it no longer probes Redis merely because
  `REDIS_HOST` exists.
- Login, sessions, queues, cache, and core ERP database operations no longer
  execute Redis cache Lua or lock scripts. Redis can be unreachable or OOM
  without blocking these ERP paths.

## Redis-primary cache restoration

- Restored Redis as the primary Laravel cache tier. The default cache is now
  `failover`, with `redis` attempted first and `database` used if Redis is
  unavailable or rejects writes such as under `maxmemory`.
- API, queue worker, scheduler, Reverb, Docker, environment examples, and Helm
  chart cache settings now use `failover`.
- Sessions and queues remain database-backed; this is a cache-policy
  restoration, not a restoration of Redis sessions or Redis queues.
