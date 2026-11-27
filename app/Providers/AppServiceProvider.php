<?php

namespace App\Providers;

use App\Models\Organization;
use App\Models\PersonalAccessToken;
use App\Models\Sale;
use App\Observers\OrganizationObserver;
use App\Observers\SaleObserver;
use App\Services\Ai\AiSettingsResolver;
use App\Services\Audit\AuditLogger;
use App\Services\Audit\ModelChangeAuditor;
use App\Services\Auth\PermissionCatalog;
use App\Services\Platform\Speed\PlatformSpeedMetricsRecorder;
use App\Services\Platform\Speed\PlatformSpeedQueryTracker;
use App\Services\SystemIssues\SystemIssueReporter;
use App\Support\LocalAgentTokens;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(AuditLogger::class);

        // Request-scoped so every call site within a single HTTP / queue job
        // reuses the same in-memory catalog, collapsing dozens of per-request
        // SELECTs against `permissions` into one. The catalog is adaptive —
        // narrow routes pay a few indexed point lookups (bytes); admin / matrix
        // routes that call all() hydrate ~461 Eloquent models (~2.5 MiB).
        $this->app->scoped(PermissionCatalog::class);

        // ERP Speed telemetry accrues in-memory buffers on the recorder during a
        // request and flushes once from the middleware's terminate(). Both must be
        // the SAME instance for a given request, otherwise terminate() flushes an
        // empty buffer and no minute rows are written. Scoped also gives the query
        // tracker and its injected recorder a single shared instance per request.
        $this->app->scoped(PlatformSpeedMetricsRecorder::class);
        $this->app->scoped(PlatformSpeedQueryTracker::class);
    }

    public function boot(): void
    {
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        // CentrixAttendanceAgent tokens must never die from the global Sanctum
        // created_at TTL (browser sessions). Only an explicit expires_at (or revoke) ends them.
        Sanctum::authenticateAccessTokensUsing(function ($accessToken, bool $isValid) {
            if (! LocalAgentTokens::isAnyAgentTokenName($accessToken->name ?? null)) {
                return $isValid;
            }

            if ($accessToken->expires_at && $accessToken->expires_at->isPast()) {
                return false;
            }

            return $accessToken->tokenable !== null;
        });

        Organization::observe(OrganizationObserver::class);
        Sale::observe(SaleObserver::class);
        $this->auditModelChanges();

        $this->configureRateLimiting();
        $this->configureCorsFromRuntimeEnv();
        $this->enforceProductionSafety();
        $this->reportFailedQueueJobs();
        $this->applyPlatformPublicMediaStorage();
        $this->registerPlatformSpeedQueryListener();

        $this->protectDestructiveDatabaseCommands();
    }

    /**
     * Register the single DB query listener that feeds ERP Speed query fingerprints.
     *
     * The tracker only records once {@see PlatformSpeedQueryTracker::enableForRequest()}
     * arms it per request, and ignores events otherwise. Registering it here (not in the
     * middleware) ensures exactly one listener regardless of how many times the tracker is
     * resolved. Resolving per event picks up the request-scoped instance armed by the
     * middleware. Guarded by config so it stays off when DB listening is disabled.
     */
    protected function registerPlatformSpeedQueryListener(): void
    {
        if (! config('platform_speed.db_listen')) {
            return;
        }

        DB::listen(function (QueryExecuted $event): void {
            app(PlatformSpeedQueryTracker::class)->handle($event);
        });
    }

    /**
     * Block migrate:fresh / db:wipe / migrate:refresh against anything that is not
     * an explicit test database — including local "real" DBs like centrix_erp.
     * Production/staging never allow unless DB_ALLOW_DESTRUCTIVE_COMMANDS=true
     * (which must stay false in production).
     */
    protected function protectDestructiveDatabaseCommands(): void
    {
        if (config('database.allow_destructive_commands', false)) {
            return;
        }

        $connection = (string) config('database.default', 'mysql');
        $database = (string) config("database.connections.{$connection}.database", '');
        $isDedicatedTestDatabase = $database !== ''
            && (
                str_ends_with($database, '_test')
                || $database === ':memory:'
                || str_contains($database, 'testing')
            );

        // PHPUnit may run migrate:fresh only against a dedicated *_test DB.
        if ($this->app->environment('testing') && $isDedicatedTestDatabase) {
            return;
        }

        DB::prohibitDestructiveCommands();
    }

    protected function auditModelChanges(): void
    {
        Event::listen('eloquent.created: *', function (string $event, array $payload): void {
            $model = $payload[0] ?? null;
            if ($model instanceof Model) {
                app(ModelChangeAuditor::class)->created($model);
            }
        });
        Event::listen('eloquent.updated: *', function (string $event, array $payload): void {
            $model = $payload[0] ?? null;
            if ($model instanceof Model) {
                app(ModelChangeAuditor::class)->updated($model);
            }
        });
        Event::listen('eloquent.deleted: *', function (string $event, array $payload): void {
            $model = $payload[0] ?? null;
            if ($model instanceof Model) {
                app(ModelChangeAuditor::class)->deleted($model);
            }
        });
    }

    protected function reportFailedQueueJobs(): void
    {
        Queue::failing(function (JobFailed $event) {
            $exception = $event->exception;
            $jobName = method_exists($event->job, 'resolveName')
                ? $event->job->resolveName()
                : class_basename($event->job::class);
            $queue = method_exists($event->job, 'getQueue')
                ? (string) $event->job->getQueue()
                : '';
            $connection = (string) ($event->connectionName ?? '');
            $uuid = method_exists($event->job, 'uuid')
                ? (string) ($event->job->uuid() ?? '')
                : '';

            // Always write structured Laravel logs so Grafana / Loki can alert
            // even when System Issues skips benign cases.
            try {
                Log::error('queue.job.failed', [
                    'event' => 'queue.job.failed',
                    'job' => $jobName,
                    'queue' => $queue !== '' ? $queue : null,
                    'connection' => $connection !== '' ? $connection : null,
                    'job_uuid' => $uuid !== '' ? $uuid : null,
                    'exception_class' => $exception::class,
                    'exception_message' => mb_substr($exception->getMessage(), 0, 4000),
                    'attempts' => method_exists($event->job, 'attempts')
                        ? (int) $event->job->attempts()
                        : null,
                ]);
            } catch (\Throwable) {
                // Never break the queue worker from logging.
            }

            if ($exception instanceof ValidationException) {
                return;
            }
            if ($exception instanceof ModelNotFoundException) {
                // Missing run/line after delete is an operational outcome, not a system fault.
                return;
            }
            if ($exception instanceof HttpExceptionInterface
                && in_array($exception->getStatusCode(), [404, 422], true)) {
                return;
            }
            if (SystemIssueReporter::isBenignImapNoise($exception)) {
                return;
            }

            try {
                $reporter = app(SystemIssueReporter::class);
                $reporter->reportMessage(
                    'Queue job failed: '.$jobName,
                    $reporter->formatException($exception),
                    context: [
                        'source' => 'queue',
                        'job' => $jobName,
                        'queue' => $queue !== '' ? $queue : null,
                        'connection' => $connection !== '' ? $connection : null,
                        'job_uuid' => $uuid !== '' ? $uuid : null,
                        'exception_class' => $exception::class,
                        'exception_message' => mb_substr($exception->getMessage(), 0, 4000),
                    ],
                    apiPath: '/queue/'.$jobName,
                    httpMethod: 'JOB',
                    httpStatus: 500,
                );
            } catch (\Throwable) {
                // Never break the queue worker from issue logging.
            }
        });
    }

    protected function configureRateLimiting(): void
    {
        $login = config('security.rate_limits.auth_login');
        RateLimiter::for('auth-login', function (Request $request) use ($login) {
            $username = strtolower(trim((string) $request->input('username', '')));
            $companyCode = strtoupper(trim((string) $request->input('company_code', '')));
            $decay = max(1, (int) ($login['decay_minutes'] ?? 1));
            $perUser = max(5, (int) ($login['max_attempts'] ?? 15));
            $perIp = max($perUser, (int) ($login['max_attempts_per_ip'] ?? 120));
            $orgUserKey = $companyCode !== '' && $username !== ''
                ? 'org-user:'.$companyCode.':'.$username
                : ($username !== '' ? 'user:'.$username : 'ip:'.$request->ip());

            return [
                Limit::perMinutes($decay, $perIp)->by('ip:'.$request->ip()),
                Limit::perMinutes($decay, $perUser)->by($orgUserKey),
            ];
        });

        $password = config('security.rate_limits.auth_password');
        RateLimiter::for('auth-password', function (Request $request) use ($password) {
            return Limit::perMinutes(
                max(1, (int) ($password['decay_minutes'] ?? 15)),
                max(1, (int) ($password['max_attempts'] ?? 5)),
            )->by($request->ip());
        });

        $preview = config('security.rate_limits.auth_org_preview');
        RateLimiter::for('auth-org-preview', function (Request $request) use ($preview) {
            $decay = max(1, (int) ($preview['decay_minutes'] ?? 1));
            $max = max(1, (int) ($preview['max_attempts'] ?? 60));
            $companyCode = strtoupper(trim((string) $request->input('company_code', '')));

            $limits = [
                Limit::perMinutes($decay, $max)->by('ip:'.$request->ip()),
            ];

            if ($companyCode !== '') {
                $limits[] = Limit::perMinutes($decay, $max)->by('org:'.$companyCode);
            }

            return $limits;
        });

        $companyMobileAttendance = config('security.rate_limits.company_mobile_attendance');
        RateLimiter::for('company-mobile-attendance', function (Request $request) use ($companyMobileAttendance) {
            $decay = max(1, (int) ($companyMobileAttendance['decay_minutes'] ?? 1));
            $max = max(1, (int) ($companyMobileAttendance['max_attempts'] ?? 120));
            $companyCode = strtoupper(trim((string) $request->input('company_code', '')));
            $deviceId = trim((string) $request->input('device_identifier', ''));

            $key = $deviceId !== ''
                ? 'device:'.$deviceId
                : 'ip:'.$request->ip();

            if ($companyCode !== '') {
                $key .= ':org:'.$companyCode;
            }

            return Limit::perMinutes($decay, $max)->by($key);
        });

        $api = config('security.rate_limits.api');
        RateLimiter::for('api', function (Request $request) use ($api) {
            $key = $request->user()?->id
                ? 'user:'.$request->user()->id
                : 'ip:'.$request->ip();

            // Uses the default cache store (configure Redis in production for multi-replica deployments).
            return Limit::perMinutes(
                max(1, (int) ($api['decay_minutes'] ?? 1)),
                max(1, (int) ($api['max_attempts'] ?? 600)),
            )->by($key);
        });

        $aiChat = config('ai.rate_limit');
        RateLimiter::for('ai-chat', function (Request $request) use ($aiChat) {
            $user = $request->user();

            $decay = max(1, (int) ($aiChat['decay_minutes'] ?? 1));
            $max = max(1, (int) ($aiChat['max_attempts'] ?? 30));
            if ($user?->organization_id) {
                $org = Organization::find($user->organization_id);
                if ($org && AiSettingsResolver::orgUsesPlatformRuntime($org)) {
                    $max = max($max, (int) ($aiChat['platform_max_attempts'] ?? 180));
                }
            }
            $key = $user?->id
                ? 'ai-chat:user:'.$user->id
                : 'ai-chat:ip:'.$request->ip();

            return Limit::perMinutes($decay, $max)->by($key)->response(function (Request $request, array $headers) {
                return response()->json([
                    'success' => false,
                    'message' => 'Too many AI requests from your account. Please wait a minute and try again.',
                    'reply' => 'Too many AI requests from your account. Please wait a minute and try again.',
                    'error_code' => 'rate_limited',
                    'tools_used' => [],
                    'usage' => [
                        'input_tokens' => 0,
                        'output_tokens' => 0,
                        'total_tokens' => 0,
                    ],
                ], 429, $headers);
            });
        });
    }

    /**
     * Override cached CORS config from runtime env (k8s secrets survive config:cache).
     */
    protected function configureCorsFromRuntimeEnv(): void
    {
        $raw = $this->readRuntimeEnv('CORS_ALLOWED_ORIGINS')
            ?: $this->readRuntimeEnv('FRONTEND_URL');
        if (is_string($raw) && trim($raw) !== '') {
            $origins = array_values(array_filter(array_map('trim', explode(',', $raw))));
            if ($origins !== []) {
                config(['cors.allowed_origins' => $origins]);
            }
        }

        $cookieAuth = $this->runtimeEnvBool('WEB_COOKIE_AUTH', (bool) config('security.api_token_cookie.enabled', false));
        if ($cookieAuth) {
            config(['security.api_token_cookie.enabled' => true]);
            config(['security.cors_supports_credentials' => true]);
            config(['cors.supports_credentials' => true]);
        } else {
            $credentials = $this->readRuntimeEnv('CORS_SUPPORTS_CREDENTIALS');
            if ($credentials !== null) {
                $supports = $this->runtimeEnvBool('CORS_SUPPORTS_CREDENTIALS', false);
                config(['security.cors_supports_credentials' => $supports]);
                config(['cors.supports_credentials' => $supports]);
            }
        }

        $idleRevoke = $this->readRuntimeEnv('AUTH_SERVER_IDLE_REVOKE');
        if ($idleRevoke !== null) {
            config(['security.revoke_idle_tokens' => $this->runtimeEnvBool('AUTH_SERVER_IDLE_REVOKE', false)]);
        }

        foreach ([
            'name' => 'API_TOKEN_COOKIE_NAME',
            'domain' => 'API_TOKEN_COOKIE_DOMAIN',
            'same_site' => 'API_TOKEN_COOKIE_SAME_SITE',
        ] as $configKey => $envKey) {
            $value = $this->readRuntimeEnv($envKey);
            if ($value !== null) {
                config(["security.api_token_cookie.{$configKey}" => $value]);
            }
        }

        $secure = $this->readRuntimeEnv('API_TOKEN_COOKIE_SECURE');
        if ($secure !== null) {
            config(['security.api_token_cookie.secure' => $this->runtimeEnvBool('API_TOKEN_COOKIE_SECURE', true)]);
        }
    }

    protected function runtimeEnvBool(string $key, bool $default = false): bool
    {
        $value = $this->readRuntimeEnv($key);
        if ($value === null) {
            return $default;
        }

        return filter_var($value, FILTER_VALIDATE_BOOL);
    }

    protected function enforceProductionSafety(): void
    {
        if (! $this->app->environment('production')) {
            return;
        }

        if (filter_var(env('APP_DEBUG', false), FILTER_VALIDATE_BOOL)) {
            config(['app.debug' => false]);
            logger()->warning('APP_DEBUG was enabled in production and has been forced to false.');
        }
    }

    protected function readRuntimeEnv(string $key): ?string
    {
        foreach ([getenv($key), $_ENV[$key] ?? null, $_SERVER[$key] ?? null] as $value) {
            if (! is_string($value)) {
                continue;
            }

            $trimmed = trim($value);
            if ($trimmed === '') {
                continue;
            }

            return $trimmed;
        }

        return null;
    }

    /**
     * When Platform → Cloudflare R2 media storage is enabled, point the public disk at R2.
     * Fail soft during migrate/boot before the platform org exists.
     */
    protected function applyPlatformPublicMediaStorage(): void
    {
        try {
            \App\Services\Storage\PublicMediaR2SettingsResolver::applyToRuntime();
        } catch (\Throwable) {
            // Ignore — local disk remains until settings are available.
        }
    }
}
