<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Auth\UserLoginChannelService;
use App\Support\SanctumTokenResolver;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class EnsureLoginChannel
{
    public function __construct(
        protected UserLoginChannelService $channels,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->isPublicConnectivityPath($request)) {
            return $next($request);
        }

        $accessToken = SanctumTokenResolver::fromRequest($request);
        if (! $accessToken) {
            return $next($request);
        }

        $loginChannel = (string) ($accessToken->login_channel ?? UserLoginChannelService::BACKOFFICE);
        $user = $accessToken->tokenable;
        if ($user instanceof User) {
            try {
                $this->channels->assertCanLogin($user, $loginChannel);
            } catch (ValidationException $exception) {
                $message = $exception->errors()['login_channel'][0]
                    ?? 'This account is no longer allowed to use this application.';

                return response()->json([
                    'message' => $message,
                    'code' => 'login_channel_forbidden',
                ], 403);
            }
        }

        // CentrixAsMobile is the phone ERP client — same API surface as web CentrixERP.
        // Module + permission middleware still apply; only Field Mobile uses the narrow allowlist.
        if ($loginChannel === UserLoginChannelService::CENTRIX_AS_MOBILE) {
            return $next($request);
        }

        if ($loginChannel === UserLoginChannelService::MOBILE) {
            /** @var User|null $user */
            $user = $accessToken->tokenable;
            if (! $user instanceof User || ! $this->channels->mobileTokenCanAccessPath($user, $request->path())) {
                return response()->json([
                    'message' => 'This mobile session is not authorized for this part of the system.',
                    'code' => 'login_channel_forbidden',
                ], 403);
            }

            return $next($request);
        }

        if ($loginChannel === UserLoginChannelService::MANAGER) {
            /** @var User|null $user */
            $user = $accessToken->tokenable;
            if (! $user instanceof User || ! $this->channels->managerTokenCanAccessPath($user, $request->path())) {
                return response()->json([
                    'message' => 'This manager session is not authorized for this part of the system.',
                    'code' => 'login_channel_forbidden',
                ], 403);
            }

            return $next($request);
        }

        if ($this->channels->tokenCanAccessPath($loginChannel, $request->path())) {
            return $next($request);
        }

        $normalizedPath = ltrim($request->path(), '/');
        if (str_starts_with($normalizedPath, 'api/v1/')) {
            $normalizedPath = substr($normalizedPath, 7);
        }

        /** @var \App\Models\User|null $user */
        $user = $accessToken->tokenable;
        if ($user?->is_super_admin && str_starts_with($normalizedPath, 'admin/')) {
            return $next($request);
        }

        return response()->json([
            'message' => sprintf(
                'This session was started from %s and cannot access this part of the system. Sign in with an allowed channel.',
                $this->channels->label($loginChannel),
            ),
            'code' => 'login_channel_forbidden',
        ], 403);
    }

    protected function isPublicConnectivityPath(Request $request): bool
    {
        $path = ltrim($request->path(), '/');

        return $path === 'api/v1/health';
    }
}
