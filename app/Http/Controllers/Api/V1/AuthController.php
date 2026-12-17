<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\RespondsAfterPasswordChange;
use App\Http\Controllers\Concerns\RespondsWithAuthSession;
use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\User;
use App\Services\Auth\ApiTokenCookie;
use App\Services\Auth\AuthSessionService;
use App\Services\Auth\PasswordExpiryService;
use App\Services\Auth\PasswordPolicy;
use App\Services\Auth\PasswordResetService;
use App\Services\Auth\PinLoginService;
use App\Services\Auth\SecuritySettingsResolver;
use App\Services\Auth\TenantAccountResolver;
use App\Services\Auth\UsernameValidator;
use App\Services\Sales\UserCartCleanupService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    use RespondsAfterPasswordChange;
    use RespondsWithAuthSession;

    public function __construct(
        protected AuthSessionService $sessions,
        protected TenantAccountResolver $resolver,
        protected PasswordResetService $passwordResets,
    ) {}

    public function health(Request $request)
    {
        $started = hrtime(true);

        // Browser connectivity probes — no DB/Redis work (avoids load from many open tabs).
        if ($request->boolean('connectivity')) {
            $serverMs = max(0, (int) round((hrtime(true) - $started) / 1_000_000));

            return response()->json([
                'ok' => true,
                'server_ms' => $serverMs,
                'checks' => ['app' => true],
            ]);
        }

        $checks = ['app' => true];

        try {
            DB::connection()->getPdo();
            DB::select('select 1');
            $checks['database'] = true;
        } catch (\Throwable) {
            $serverMs = max(0, (int) round((hrtime(true) - $started) / 1_000_000));

            return response()->json([
                'ok' => false,
                'server_ms' => $serverMs,
                'checks' => array_merge($checks, ['database' => false]),
            ], 503);
        }

        if (config('cache.default') === 'redis') {
            try {
                Cache::store('redis')->put('health:ping', '1', 5);
                $checks['redis'] = Cache::store('redis')->get('health:ping') === '1';
            } catch (\Throwable) {
                $checks['redis'] = false;
            }

            if ($checks['redis'] === false) {
                $serverMs = max(0, (int) round((hrtime(true) - $started) / 1_000_000));

                return response()->json([
                    'ok' => false,
                    'server_ms' => $serverMs,
                    'checks' => $checks,
                ], 503);
            }
        }

        $serverMs = max(0, (int) round((hrtime(true) - $started) / 1_000_000));

        return response()->json([
            'ok' => true,
            'server_ms' => $serverMs,
            'checks' => $checks,
        ]);
    }

    public function organizationPreview(Request $request)
    {
        $data = $request->validate([
            'company_code' => 'required|string|max:45',
        ]);

        $code = strtoupper(trim($data['company_code']));
        $organization = Organization::findByCompanyCodeIdentifier($code);

        if (! $organization) {
            throw ValidationException::withMessages([
                'company_code' => ['Organization not found for this company code.'],
            ]);
        }

        $profile = (string) ($organization->deployment_profile ?? '');
        $industry = $profile !== ''
            ? \App\Services\Erp\IndustryRegistry::industryForProfile($profile)
            : null;

        return response()->json([
            'company_code' => $organization->company_code,
            'org_name' => $organization->org_name,
            'deployment_profile' => $profile !== '' ? $profile : null,
            'industry' => $industry,
            'as_mobile_allow_org_switch' => (bool) data_get(
                $organization->module_settings,
                'sales.as_mobile_allow_org_switch',
                false,
            ),
        ]);
    }

    public function login(Request $request)
    {
        $data = $request->validate([
            'company_code' => 'nullable|string',
            'username' => 'required|string',
            'password' => 'required|string',
            'client_id' => 'required|string',
            'login_channel' => 'sometimes|in:backoffice,pos,mobile,centrix_as_mobile,manager',
            'force_logout' => 'sometimes|boolean',
        ]);

        $password = PasswordPolicy::normalizeInput($data['password']);

        try {
            $result = $this->sessions->login(
                $data['company_code'] ?? '',
                $data['username'],
                $password,
                $data['client_id'],
                (bool) ($data['force_logout'] ?? false),
                $data['login_channel'] ?? 'backoffice',
            );
        } catch (ValidationException $e) {
            if ($e->errors()['session'] ?? null) {
                return response()->json([
                    'message' => 'This user is already logged in on another device.',
                    'code' => 'session_active_elsewhere',
                ], 403);
            }
            throw $e;
        }

        if (! empty($result['mfa_required'])) {
            return response()->json($result);
        }

        return $this->respondWithAuthSession($result, $request);
    }

    public function loginWithPin(Request $request)
    {
        $data = $request->validate([
            'company_code' => 'required|string',
            'username' => 'required|string',
            'pin' => 'required|string|max:12',
            'client_id' => 'required|string',
            'login_channel' => 'sometimes|in:backoffice,pos,mobile,centrix_as_mobile,manager',
            'force_logout' => 'sometimes|boolean',
        ]);

        try {
            $result = $this->sessions->loginWithPin(
                $data['company_code'],
                $data['username'],
                $data['pin'],
                $data['client_id'],
                (bool) ($data['force_logout'] ?? false),
                $data['login_channel'] ?? 'backoffice',
            );
        } catch (ValidationException $e) {
            if ($e->errors()['session'] ?? null) {
                return response()->json([
                    'message' => 'This user is already logged in on another device.',
                    'code' => 'session_active_elsewhere',
                ], 403);
            }
            throw $e;
        }

        return $this->respondWithAuthSession($result, $request);
    }

    public function pinStatus(Request $request)
    {
        $data = $request->validate([
            'company_code' => 'required|string',
            'username' => 'required|string',
        ]);

        $org = Organization::findByCompanyCodeIdentifier($data['company_code']);
        $account = $org
            ? $this->resolver->resolve($org, trim((string) $data['username']))
            : null;
        $user = $account?->authUser;
        $hasPin = $user instanceof User && app(PinLoginService::class)->userHasPin($user);

        return response()->json([
            'has_login_pin' => $hasPin,
            'login_pin_length' => $hasPin ? (int) $user->login_pin_length : null,
        ]);
    }

    public function verifyTwoFactor(Request $request)
    {
        $data = $request->validate([
            'challenge_token' => 'required|string|max:128',
            'code' => 'required|string|max:12',
            'login_channel' => 'sometimes|in:backoffice,pos,mobile,centrix_as_mobile,manager',
        ]);

        try {
            $result = $this->sessions->completeTwoFactorLogin(
                $data['challenge_token'],
                $data['code'],
            );
        } catch (ValidationException $e) {
            if ($e->errors()['session'] ?? null) {
                return response()->json([
                    'message' => 'This user is already logged in on another device.',
                    'code' => 'session_active_elsewhere',
                ], 403);
            }
            throw $e;
        }

        return $this->respondWithAuthSession($result, $request);
    }

    public function resendTwoFactorEmail(Request $request)
    {
        $data = $request->validate([
            'challenge_token' => 'required|string|max:128',
        ]);

        return response()->json(
            app(\App\Services\Auth\TwoFactorService::class)->resendLoginEmailCode($data['challenge_token'])
        );
    }

    public function twoFactorStatus(Request $request)
    {
        return response()->json(
            app(\App\Services\Auth\TwoFactorService::class)->statusForUser($request->user())
        );
    }

    public function beginEmailTwoFactor(Request $request)
    {
        return response()->json(
            app(\App\Services\Auth\TwoFactorService::class)->beginEmailSetup($request->user())
        );
    }

    public function confirmEmailTwoFactor(Request $request)
    {
        $data = $request->validate([
            'code' => 'required|string|max:12',
        ]);

        $user = app(\App\Services\Auth\TwoFactorService::class)
            ->confirmEmailSetup($request->user(), $data['code']);

        return response()->json([
            'ok' => true,
            'two_factor' => app(\App\Services\Auth\TwoFactorService::class)->statusForUser($user),
        ]);
    }

    public function beginTotpTwoFactor(Request $request)
    {
        return response()->json(
            app(\App\Services\Auth\TwoFactorService::class)->beginTotpSetup($request->user())
        );
    }

    public function confirmTotpTwoFactor(Request $request)
    {
        $data = $request->validate([
            'code' => 'required|string|max:12',
        ]);

        $user = app(\App\Services\Auth\TwoFactorService::class)
            ->confirmTotpSetup($request->user(), $data['code']);

        return response()->json([
            'ok' => true,
            'two_factor' => app(\App\Services\Auth\TwoFactorService::class)->statusForUser($user),
        ]);
    }

    public function disableTwoFactor(Request $request)
    {
        $data = $request->validate([
            'password' => 'required|string',
        ]);

        $user = app(\App\Services\Auth\TwoFactorService::class)
            ->disable($request->user(), PasswordPolicy::normalizeInput($data['password']));

        return response()->json([
            'ok' => true,
            'two_factor' => app(\App\Services\Auth\TwoFactorService::class)->statusForUser($user),
        ]);
    }

    public function passkeyLoginOptions(Request $request)
    {
        $data = $request->validate([
            'company_code' => 'nullable|string|max:45',
            'username' => 'nullable|string|max:120',
        ]);

        return response()->json(
            app(\App\Services\Auth\PasskeyService::class)->beginLogin(
                $data['username'] ?? null,
                $data['company_code'] ?? null,
            )
        );
    }

    public function passkeyLoginAvailability(Request $request)
    {
        $data = $request->validate([
            'company_code' => 'nullable|string|max:45',
            'username' => 'nullable|string|max:120',
        ]);

        return response()->json(
            app(\App\Services\Auth\PasskeyService::class)->loginAvailability(
                $data['username'] ?? null,
                $data['company_code'] ?? null,
            )
        );
    }

    public function passkeyLogin(Request $request)
    {
        $data = $request->validate([
            'challenge_token' => 'required|string|max:128',
            'credential' => 'required|array',
            'client_id' => 'required|string',
            'login_channel' => 'sometimes|in:backoffice,pos,mobile,centrix_as_mobile,manager',
            'force_logout' => 'sometimes|boolean',
        ]);

        try {
            $result = $this->sessions->loginWithPasskey(
                $data['challenge_token'],
                $data['credential'],
                $data['client_id'],
                (bool) ($data['force_logout'] ?? false),
                $data['login_channel'] ?? 'backoffice',
            );
        } catch (ValidationException $e) {
            if ($e->errors()['session'] ?? null) {
                return response()->json([
                    'message' => 'This user is already logged in on another device.',
                    'code' => 'session_active_elsewhere',
                ], 403);
            }
            throw $e;
        }

        return $this->respondWithAuthSession($result, $request);
    }

    public function passkeyTwoFactorOptions(Request $request)
    {
        $data = $request->validate([
            'challenge_token' => 'required|string|max:128',
        ]);

        return response()->json(
            app(\App\Services\Auth\PasskeyService::class)->beginTwoFactorAssertion($data['challenge_token'])
        );
    }

    public function passkeyTwoFactorVerify(Request $request)
    {
        $data = $request->validate([
            'challenge_token' => 'required|string|max:128',
            'credential' => 'required|array',
        ]);

        try {
            $result = $this->sessions->completeTwoFactorLoginWithPasskey(
                $data['challenge_token'],
                $data['credential'],
            );
        } catch (ValidationException $e) {
            if ($e->errors()['session'] ?? null) {
                return response()->json([
                    'message' => 'This user is already logged in on another device.',
                    'code' => 'session_active_elsewhere',
                ], 403);
            }
            throw $e;
        }

        return $this->respondWithAuthSession($result, $request);
    }

    public function listPasskeys(Request $request)
    {
        return response()->json([
            'passkeys' => app(\App\Services\Auth\PasskeyService::class)->listForUser($request->user()),
        ]);
    }

    public function beginPasskeyRegistration(Request $request)
    {
        $data = $request->validate([
            'name' => 'nullable|string|max:120',
        ]);

        return response()->json(
            app(\App\Services\Auth\PasskeyService::class)->beginRegistration(
                $request->user(),
                $data['name'] ?? null,
            )
        );
    }

    public function completePasskeyRegistration(Request $request)
    {
        $data = $request->validate([
            'challenge_token' => 'required|string|max:128',
            'credential' => 'required|array',
            'name' => 'nullable|string|max:120',
        ]);

        $credential = app(\App\Services\Auth\PasskeyService::class)->completeRegistration(
            $request->user(),
            $data['challenge_token'],
            $data['credential'],
            $data['name'] ?? null,
        );

        return response()->json([
            'ok' => true,
            'passkey' => [
                'id' => $credential->id,
                'name' => $credential->name,
                'created_at' => $credential->created_at?->toIso8601String(),
            ],
            'passkeys' => app(\App\Services\Auth\PasskeyService::class)->listForUser($request->user()),
        ]);
    }

    public function renamePasskey(Request $request, int $id)
    {
        $data = $request->validate([
            'name' => 'required|string|max:120',
        ]);

        $credential = app(\App\Services\Auth\PasskeyService::class)->rename(
            $request->user(),
            $id,
            $data['name'],
        );

        return response()->json([
            'ok' => true,
            'passkey' => [
                'id' => $credential->id,
                'name' => $credential->name,
            ],
            'passkeys' => app(\App\Services\Auth\PasskeyService::class)->listForUser($request->user()),
        ]);
    }

    public function deletePasskey(Request $request, int $id)
    {
        app(\App\Services\Auth\PasskeyService::class)->delete($request->user(), $id);

        return response()->json([
            'ok' => true,
            'passkeys' => app(\App\Services\Auth\PasskeyService::class)->listForUser($request->user()),
        ]);
    }

    public function switchWorkspace(Request $request)
    {
        $data = $request->validate([
            'login_channel' => 'required|in:backoffice,pos,mobile,centrix_as_mobile,manager',
            'client_id' => 'required|string',
            'workspace_id' => ['nullable', 'string', 'max:32', Rule::in(array_keys(config('erp_workspaces', [])))],
        ]);

        $result = $this->sessions->switchLoginChannel(
            $request->user(),
            $data['client_id'],
            $data['login_channel'],
            $data['workspace_id'] ?? null,
        );

        return $this->respondWithAuthSession($result, $request);
    }

    public function memberships(Request $request)
    {
        $memberships = $this->resolver->membershipsForCanonicalUser((int) $request->user()->id);

        return response()->json([
            'memberships' => $memberships,
            'current_organization_id' => $request->user()->organization_id,
        ]);
    }

    public function switchOrganization(Request $request)
    {
        $data = $request->validate([
            'company_code' => 'required|string',
            'client_id' => 'required|string',
            'login_channel' => 'sometimes|in:backoffice,pos,mobile,centrix_as_mobile,manager',
        ]);

        $result = $this->sessions->switchOrganization(
            $request->user(),
            $data['company_code'],
            $data['client_id'],
            $data['login_channel'] ?? 'backoffice',
        );

        return $this->respondWithAuthSession($result, $request);
    }

    public function logout(Request $request)
    {
        $plainTextToken = $request->bearerToken();
        if ((! is_string($plainTextToken) || $plainTextToken === '') && ApiTokenCookie::enabled()) {
            $cookieToken = $request->cookie((string) config('security.api_token_cookie.name', 'centrix_api_token'));
            if (is_string($cookieToken) && $cookieToken !== '') {
                $plainTextToken = $cookieToken;
            }
        }

        $user = $request->user();
        if ($user === null && is_string($plainTextToken) && $plainTextToken !== '') {
            $token = Sanctum::personalAccessTokenModel()::findToken($plainTextToken);
            $tokenable = $token?->tokenable;
            if ($tokenable instanceof User) {
                $user = $tokenable;
            }
        }

        if ($user instanceof User) {
            app(\App\Services\Audit\AuditLogger::class)->log(
                $user,
                'logout',
                'users',
                (int) $user->id,
                null,
                ['username' => $user->username],
                $request,
            );

            // Revoke access first so logout returns quickly; cart cleanup can be slow
            // (reservations / M-Pesa) and must not delay the login screen.
            $userId = (int) $user->id;
            dispatch(function () use ($userId) {
                $account = User::query()->find($userId);
                if ($account instanceof User) {
                    app(UserCartCleanupService::class)->clearAllForUser($account);
                }
            })->afterResponse();
        }

        if (is_string($plainTextToken) && $plainTextToken !== '') {
            Sanctum::personalAccessTokenModel()::findToken($plainTextToken)?->delete();
        } elseif ($request->user() !== null) {
            $request->user()->currentAccessToken()?->delete();
        }

        return $this->respondWithAuthLogout();
    }

    public function me(Request $request)
    {
        return response()->json(
            $request->user()->load(['branch', 'role', 'organization']),
        );
    }

    public function updateMe(Request $request)
    {
        $user = $request->user();
        $data = $request->validate([
            'full_name' => 'sometimes|required|string|max:200',
            'email' => 'sometimes|nullable|email|max:255',
            'username' => 'sometimes|required|string|max:50',
        ]);

        if (isset($data['username'])) {
            app(UsernameValidator::class)->assertUniqueInOrganization(
                (int) $user->organization_id,
                (string) $data['username'],
                ignoreUserId: (int) $user->id,
            );
        }

        $emailChanged = false;
        if (array_key_exists('email', $data)) {
            $previous = strtolower(trim((string) ($user->email ?? '')));
            $next = strtolower(trim((string) ($data['email'] ?? '')));
            $emailChanged = $previous !== $next;
            if ($emailChanged) {
                $data['email_verified_at'] = null;
            }
        }

        if ($data !== []) {
            $user->update($data);
        }

        $user = $user->fresh();
        if ($emailChanged && $user->two_factor_enabled && $user->two_factor_method === 'email') {
            if ($user->is_super_admin) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'email' => [
                        'Switch two-factor authentication to Google Authenticator before changing the email used for email 2FA. Platform admins cannot turn 2FA off.',
                    ],
                ]);
            }
            app(\App\Services\Auth\TwoFactorService::class)->forceDisable($user);
            $user = $user->fresh();
        }

        return response()->json(
            $user->load(['branch', 'role', 'organization']),
        );
    }

    public function beginEmailVerification(Request $request)
    {
        return response()->json(
            app(\App\Services\Auth\EmailVerificationService::class)->begin($request->user())
        );
    }

    public function confirmEmailVerification(Request $request)
    {
        $data = $request->validate([
            'code' => 'required|string|max:12',
        ]);

        $user = app(\App\Services\Auth\EmailVerificationService::class)
            ->confirm($request->user(), $data['code']);

        return response()->json(
            $user->load(['branch', 'role', 'organization']),
        );
    }

    public function forgotPassword(Request $request)
    {
        throw ValidationException::withMessages([
            'username' => ['Password reset is managed by your organization administrator. Contact them to reset your password.'],
        ]);
    }

    public function setRequiredPassword(Request $request)
    {
        $orgId = (int) ($request->user()?->organization_id ?? 0);
        $data = $request->validate([
            'password' => PasswordPolicy::validationRules($orgId ?: null),
        ]);
        PasswordPolicy::assertValid($orgId ?: null, $data['password']);

        $user = $request->user();
        if (! $user->must_change_password) {
            throw ValidationException::withMessages([
                'password' => ['Password change is not required for this account.'],
            ]);
        }

        $this->passwordResets->setRequiredPassword($user, PasswordPolicy::normalizeInput($data['password']));

        return $this->respondAfterPasswordChange($user);
    }

    public function setRequiredPin(Request $request)
    {
        $data = $request->validate([
            'pin' => ['required', 'string', 'regex:/^\d{4,6}$/'],
            'pin_confirmation' => ['required', 'string', 'regex:/^\d{4,6}$/'],
        ]);

        $user = $request->user();
        if (! $user->must_change_pin) {
            throw ValidationException::withMessages([
                'pin' => ['PIN change is not required for this account.'],
            ]);
        }

        $pins = app(PinLoginService::class);
        $pins->assertValidFormat($data['pin']);
        $pins->assertValidFormat($data['pin_confirmation'], 'pin_confirmation');
        if ($pins->normalize($data['pin']) !== $pins->normalize($data['pin_confirmation'])) {
            throw ValidationException::withMessages([
                'pin_confirmation' => ['PIN confirmation does not match.'],
            ]);
        }
        $pins->assertPinFeaturesAvailable($user, $this->requestLoginChannel($request));
        $pins->assignPin($user, $data['pin']);
        $user->forceFill(['must_change_pin' => false])->save();

        return response()->json([
            'has_login_pin' => true,
            'must_change_pin' => false,
            'message' => 'Mobile PIN saved.',
        ]);
    }

    public function resetPassword(Request $request)
    {
        $data = $request->validate([
            'company_code' => 'required|string',
            'token' => 'required|string',
            'password' => PasswordPolicy::validationRules(null),
        ]);
        PasswordPolicy::assertValid(null, $data['password']);

        $this->passwordResets->resetPassword(
            $data['company_code'],
            $data['token'],
            PasswordPolicy::normalizeInput($data['password']),
        );

        return response()->json([
            'message' => 'Password updated. You can sign in with your new password.',
        ]);
    }

    public function changePassword(Request $request)
    {
        $user = $request->user();
        $orgId = (int) ($user?->organization_id ?? 0);
        $isPlatformAdmin = (bool) ($user?->is_super_admin);
        $data = $request->validate([
            // Platform super admin has no other reset path — current password optional.
            'current_password' => $isPlatformAdmin ? 'nullable|string' : 'required|string',
            'password' => PasswordPolicy::validationRules($orgId ?: null),
        ]);
        PasswordPolicy::assertValid($orgId ?: null, $data['password']);

        $this->passwordResets->changePassword(
            $user,
            isset($data['current_password'])
                ? PasswordPolicy::normalizeInput((string) $data['current_password'])
                : null,
            PasswordPolicy::normalizeInput($data['password']),
        );

        return $this->respondAfterPasswordChange($user->fresh());
    }

    /**
     * Platform super admin only: show the configured bootstrap password when it
     * still matches the account hash (so they can see it before changing it).
     */
    public function platformAdminCurrentPassword(Request $request)
    {
        $user = $request->user();
        if (! $user?->is_super_admin) {
            abort(403, 'Only a platform super admin can view this password.');
        }

        return response()->json(
            $this->passwordResets->platformAdminBootstrapPassword($user),
        );
    }

    public function skipPasswordExpiry(Request $request)
    {
        $user = $request->user();
        $status = app(PasswordExpiryService::class)->skipExpiryReminder($user);

        return response()->json([
            'message' => 'Password update deferred.',
            'password_expiry' => $status,
        ]);
    }

    public function verifyPassword(Request $request)
    {
        $data = $request->validate([
            'password' => 'required|string',
        ]);
        $data['password'] = PasswordPolicy::normalizeInput($data['password']);

        if (! Hash::check($data['password'], $request->user()->password)) {
            throw ValidationException::withMessages([
                'password' => 'Incorrect password.',
            ]);
        }

        app(PinLoginService::class)->touchPersistedAccessToken($request->user()->currentAccessToken());

        return response()->json(['verified' => true]);
    }

    public function pinOperators(Request $request)
    {
        $pins = app(PinLoginService::class);
        try {
            $pins->assertHospitalityPinFeatures($request->user());
        } catch (ValidationException) {
            return response()->json([
                'data' => [],
                'enable_pin_unlock' => false,
            ]);
        }

        $operators = $pins->listOperators($request->user());

        return response()->json([
            'data' => $operators,
            'enable_pin_unlock' => (bool) (SecuritySettingsResolver::forOrganizationId(
                (int) $request->user()->organization_id,
            )['enable_pin_unlock'] ?? true),
        ]);
    }

    public function unlockPin(Request $request)
    {
        $data = $request->validate([
            'pin' => 'required|string|max:12',
        ]);

        $pins = app(PinLoginService::class);
        $pins->assertHospitalityPinFeatures($request->user());
        $pins->unlockCurrent($request->user(), $data['pin']);
        $pins->touchPersistedAccessToken($request->user()->currentAccessToken());

        return response()->json(['verified' => true]);
    }

    public function switchOperator(Request $request)
    {
        $data = $request->validate([
            'user_id' => 'required|integer',
            'pin' => 'required|string|max:12',
            'client_id' => 'required|string|max:80',
        ]);

        $current = $request->user();
        app(PinLoginService::class)->assertHospitalityPinFeatures($current);
        if ((int) $data['user_id'] === (int) $current->id) {
            app(PinLoginService::class)->unlockCurrent($current, $data['pin']);

            return response()->json(['verified' => true, 'same_user' => true]);
        }

        $result = app(PinLoginService::class)->switchOperator(
            $current,
            (int) $data['user_id'],
            $data['pin'],
            $data['client_id'],
        );

        return $this->respondWithAuthSession($result, $request);
    }

    public function updateMyPin(Request $request)
    {
        $data = $request->validate([
            'pin' => ['required', 'string', 'regex:/^\d{4,6}$/'],
            'pin_confirmation' => ['required', 'string', 'regex:/^\d{4,6}$/'],
            'current_password' => 'nullable|string',
            'current_pin' => ['nullable', 'string', 'max:6'],
        ]);

        $user = $request->user();
        $pins = app(PinLoginService::class);
        $pins->assertPinFeaturesAvailable($user, $this->requestLoginChannel($request));
        $pins->assertValidFormat($data['pin']);
        $pins->assertValidFormat($data['pin_confirmation'], 'pin_confirmation');
        if ($pins->normalize($data['pin']) !== $pins->normalize($data['pin_confirmation'])) {
            throw ValidationException::withMessages([
                'pin_confirmation' => ['PIN confirmation does not match.'],
            ]);
        }
        if (! empty($data['current_pin'])) {
            $pins->assertValidFormat($data['current_pin'], 'current_pin');
        }

        $this->assertCanChangeOwnPin($user, $data, $pins);
        $pins->assignPin($user, $data['pin']);
        if ((bool) $user->must_change_pin) {
            $user->forceFill(['must_change_pin' => false])->save();
            $user->refresh();
        }

        return response()->json([
            'has_login_pin' => true,
            'must_change_pin' => false,
            'message' => 'Mobile PIN saved.',
        ]);
    }

    public function clearMyPin(Request $request)
    {
        $data = $request->validate([
            'current_password' => 'nullable|string',
            'current_pin' => 'nullable|string|max:12',
        ]);

        $user = $request->user();
        $pins = app(PinLoginService::class);
        $pins->assertPinFeaturesAvailable($user, $this->requestLoginChannel($request));
        $this->assertCanChangeOwnPin($user, $data, $pins);
        $pins->assignPin($user, null);

        return response()->json([
            'has_login_pin' => false,
            'message' => 'Screen PIN removed. Unlock with your password.',
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function assertCanChangeOwnPin(
        User $user,
        array $data,
        PinLoginService $pins,
    ): void {
        $password = PasswordPolicy::normalizeInput((string) ($data['current_password'] ?? ''));
        $currentPin = (string) ($data['current_pin'] ?? '');

        if ($password !== '' && Hash::check($password, $user->password)) {
            return;
        }

        if ($currentPin !== '' && $pins->userHasPin($user)) {
            $pins->assertPinMatches($user, $currentPin, 'current_pin');

            return;
        }

        throw ValidationException::withMessages([
            'current_password' => $pins->userHasPin($user)
                ? ['Enter your current password or PIN to change this PIN.']
                : ['Enter your password to set a screen PIN.'],
        ]);
    }

    protected function requestLoginChannel(Request $request): ?string
    {
        $token = $request->user()?->currentAccessToken();
        $channel = is_object($token) ? ($token->login_channel ?? null) : null;

        return is_string($channel) && $channel !== '' ? $channel : null;
    }

    public function passkeyUnlockOptions(Request $request)
    {
        return response()->json(
            app(\App\Services\Auth\PasskeyService::class)->beginUnlockAssertion($request->user())
        );
    }

    public function passkeyUnlock(Request $request)
    {
        $data = $request->validate([
            'challenge_token' => 'required|string|max:128',
            'credential' => 'required|array',
        ]);

        app(\App\Services\Auth\PasskeyService::class)->completeUnlockAssertion(
            $request->user(),
            $data['challenge_token'],
            $data['credential'],
        );

        app(PinLoginService::class)->touchPersistedAccessToken($request->user()->currentAccessToken());

        return response()->json(['verified' => true]);
    }
}
