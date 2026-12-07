<?php

namespace App\Http\Middleware;

use App\Services\Auth\PasswordExpiryService;
use App\Services\Auth\UserLoginChannelService;
use App\Support\SanctumTokenResolver;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Blocks API use until password/PIN credential gates are cleared.
 * Keeps password expiry, must_change_password, and must_change_pin in sync
 * with the mobile/web post-auth screens.
 */
class EnsurePasswordNotForcedExpired
{
    /** @var list<string> */
    protected array $commonAllowed = [
        'api/v1/auth/logout',
        'api/v1/auth/me',
        'api/v1/auth/verify-password',
        'api/v1/erp/capabilities',
        'api/v1/erp/capabilities/version',
    ];

    /** @var list<string> */
    protected array $passwordAllowed = [
        'api/v1/auth/change-password',
        'api/v1/auth/set-required-password',
        'api/v1/auth/skip-password-expiry',
        'api/v1/auth/unlock-pin',
        'api/v1/auth/switch-operator',
        'api/v1/auth/pin-operators',
        'api/v1/auth/me/pin',
        'api/v1/auth/set-required-pin',
    ];

    /** @var list<string> */
    protected array $pinAllowed = [
        'api/v1/auth/set-required-pin',
        'api/v1/auth/me/pin',
        'api/v1/auth/change-password',
        'api/v1/auth/set-required-password',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user === null) {
            return $next($request);
        }

        $user->refresh();
        $path = trim($request->path(), '/');

        $status = app(PasswordExpiryService::class)->statusForUser($user);
        if ($status['forced'] ?? false) {
            if (! $this->isAllowed($path, [...$this->commonAllowed, ...$this->passwordAllowed])) {
                return response()->json([
                    'message' => 'Your password has expired. Change your password to continue.',
                    'code' => 'password_expired_forced',
                    'password_expiry' => $status,
                    'must_change_password' => (bool) $user->must_change_password,
                    'must_change_pin' => (bool) $user->must_change_pin,
                ], 403);
            }

            return $next($request);
        }

        if ((bool) $user->must_change_password) {
            if (! $this->isAllowed($path, [...$this->commonAllowed, ...$this->passwordAllowed])) {
                return response()->json([
                    'message' => 'You must change your password before continuing.',
                    'code' => 'must_change_password',
                    'must_change_password' => true,
                    'must_change_pin' => (bool) $user->must_change_pin,
                ], 403);
            }

            return $next($request);
        }

        // PIN setup is only for Centrix AS Mobile and Field Mobile.
        // Web, POS, and Manager sessions must keep working even if the same
        // user still needs to set a PIN on their next mobile password login.
        if ((bool) $user->must_change_pin && $this->requestUsesShopMobileChannel($request)) {
            if (! $this->isAllowed($path, [...$this->commonAllowed, ...$this->pinAllowed])) {
                return response()->json([
                    'message' => 'You must set your mobile PIN before continuing.',
                    'code' => 'must_change_pin',
                    'must_change_password' => false,
                    'must_change_pin' => true,
                ], 403);
            }
        }

        return $next($request);
    }

    /**
     * @param  list<string>  $patterns
     */
    protected function isAllowed(string $path, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if ($path === trim($pattern, '/')) {
                return true;
            }
        }

        return false;
    }

    protected function requestUsesShopMobileChannel(Request $request): bool
    {
        $channel = strtolower((string) (SanctumTokenResolver::fromRequest($request)?->login_channel ?? ''));

        return in_array($channel, UserLoginChannelService::shopMobileChannels(), true);
    }
}
