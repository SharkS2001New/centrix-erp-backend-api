<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\PlatformSubscription;
use App\Models\User;
use App\Services\Auth\PinLoginService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class PinLoginTest extends TestCase
{
    use RefreshesErpDatabase;

    public function test_pin_login_lockout_uses_database_cache_when_default_is_not_database(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        $service = app(PinLoginService::class);
        $service->assignPin($user, '2580');
        $lockKey = 'pin-login:lock:'.$user->organization_id.':'.$user->id;
        Cache::store('database')->forget($lockKey);
        config(['cache.default' => 'array']);
        $failures = 0;

        for ($attempt = 0; $attempt < 5; $attempt++) {
            try {
                $service->assertPinMatches($user, '0000');
            } catch (ValidationException) {
                $failures++;
            }
        }

        $this->assertSame(5, $failures);
        $this->assertTrue(Cache::store('database')->has($lockKey));
    }

    public function test_pin_length_is_saved_and_legacy_length_is_recorded_after_login(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        $pins = app(PinLoginService::class);
        $pins->assignPin($user, '2580');

        $this->assertSame(4, $user->fresh()->login_pin_length);

        $user->forceFill([
            'login_pin' => $pins->hash('2580'),
            'login_pin_length' => null,
        ])->save();
        $pins->assertPinMatches($user, '2580');

        $this->assertSame(4, $user->fresh()->login_pin_length);

        $pins->assignPin($user, '123456');
        $this->assertSame(6, $user->fresh()->login_pin_length);
    }

    public function test_unlock_pin_succeeds_for_current_user(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        $this->makeOrganizationHospitality((int) $user->organization_id);
        app(PinLoginService::class)->assignPin($user, '2580');

        Sanctum::actingAs($user);

        $this->postJson('/api/v1/auth/unlock-pin', ['pin' => '2580'])
            ->assertOk()
            ->assertJsonPath('verified', true);
    }

    public function test_unlock_pin_rejects_wrong_pin(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        $this->makeOrganizationHospitality((int) $user->organization_id);
        app(PinLoginService::class)->assignPin($user, '2580');

        Sanctum::actingAs($user);

        $this->postJson('/api/v1/auth/unlock-pin', ['pin' => '0000'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['pin']);
    }

    public function test_pin_operators_lists_users_with_pins_and_hides_hash(): void
    {
        $cashier = User::where('username', 'admin')->firstOrFail();
        $this->makeOrganizationHospitality((int) $cashier->organization_id);
        app(PinLoginService::class)->assignPin($cashier, '1111');

        $other = $this->makeUser(['full_name' => 'Waiter Ann']);
        app(PinLoginService::class)->assignPin($other, '2222');

        Sanctum::actingAs($cashier);

        $res = $this->getJson('/api/v1/auth/pin-operators')
            ->assertOk()
            ->json();

        $ids = collect($res['data'] ?? [])->pluck('id')->all();
        $this->assertContains((int) $cashier->id, $ids);
        $this->assertContains((int) $other->id, $ids);
        foreach ($res['data'] as $row) {
            $this->assertArrayNotHasKey('login_pin', $row);
            $this->assertTrue($row['has_login_pin']);
        }
    }

    public function test_switch_operator_issues_session_for_selected_user(): void
    {
        $cashier = User::where('username', 'admin')->firstOrFail();
        $this->makeOrganizationHospitality((int) $cashier->organization_id);
        app(PinLoginService::class)->assignPin($cashier, '1111');

        $other = $this->makeUser(['full_name' => 'Waiter Ann']);
        app(PinLoginService::class)->assignPin($other, '2222');

        $this->ensureActiveSubscription((int) $cashier->organization_id);

        $token = $cashier->createToken('PIN_SWITCH_TEST', ['*']);
        $token->accessToken->forceFill([
            'organization_id' => $cashier->organization_id,
            'login_channel' => 'backoffice',
        ])->save();

        $res = $this->withToken($token->plainTextToken)
            ->postJson('/api/v1/auth/switch-operator', [
                'user_id' => $other->id,
                'pin' => '2222',
                'client_id' => 'PIN_SWITCH_TEST',
            ])
            ->assertOk()
            ->json();

        $this->assertSame((int) $other->id, (int) ($res['user']['id'] ?? 0));
        $this->assertNotEmpty($res['token'] ?? $res['user']['id'] ?? null);
        $this->assertArrayNotHasKey('login_pin', $res['user'] ?? []);
        $this->assertTrue((bool) ($res['user']['has_login_pin'] ?? false));
    }

    public function test_user_can_set_own_pin_with_password(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        $this->makeOrganizationHospitality((int) $user->organization_id);
        $user->forceFill(['login_pin' => null])->save();
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/auth/me/pin', [
                'pin' => '4477',
                'pin_confirmation' => '4477',
                'current_password' => 'password',
            ])
            ->assertOk()
            ->assertJsonPath('has_login_pin', true);

        $this->assertTrue(app(PinLoginService::class)->userHasPin($user->fresh()));
    }

    public function test_user_can_complete_required_pin_change(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        $this->makeOrganizationHospitality((int) $user->organization_id);
        $user->forceFill(['must_change_pin' => true])->save();
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/auth/set-required-pin', [
            'pin' => '6655',
            'pin_confirmation' => '6655',
        ])
            ->assertOk()
            ->assertJsonPath('must_change_pin', false)
            ->assertJsonPath('has_login_pin', true);

        $this->assertFalse((bool) $user->fresh()->must_change_pin);
        $this->assertTrue(app(PinLoginService::class)->userHasPin($user->fresh()));
    }

    public function test_pin_login_requires_password_change_when_flagged(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        $this->makeOrganizationHospitality((int) $user->organization_id);
        app(PinLoginService::class)->assignPin($user, '2580');
        $user->forceFill(['must_change_password' => true])->save();

        $this->postJson('/api/v1/auth/pin-login', [
            'company_code' => 'DEMO',
            'username' => 'admin',
            'pin' => '2580',
            'client_id' => 'HOTEL_PIN_WEB',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['pin']);
    }

    public function test_public_pin_login_issues_session_for_hospitality_user(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        $this->makeOrganizationHospitality((int) $user->organization_id);
        $this->ensureActiveSubscription((int) $user->organization_id);
        app(PinLoginService::class)->assignPin($user, '2580');

        $res = $this->postJson('/api/v1/auth/pin-login', [
            'company_code' => 'DEMO',
            'username' => 'admin',
            'pin' => '2580',
            'client_id' => 'HOTEL_PIN_WEB',
        ])
            ->assertOk()
            ->json();

        $this->assertSame((int) $user->id, (int) ($res['user']['id'] ?? 0));
        $this->assertTrue((bool) ($res['user']['has_login_pin'] ?? false));
        $this->assertArrayNotHasKey('login_pin', $res['user'] ?? []);
    }

    public function test_public_pin_login_supports_centrix_as_mobile_for_retail_users(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        $organization = Organization::findOrFail($user->organization_id);
        $settings = $organization->module_settings ?? [];
        $settings['sales'] = array_merge($settings['sales'] ?? [], [
            'enable_mobile_orders' => true,
            'enable_centrix_as_mobile' => true,
        ]);
        $modules = config('erp.profiles.small_shop.modules');
        $modules['sales.mobile'] = true;
        $organization->forceFill([
            'deployment_profile' => 'small_shop',
            'enabled_modules' => $modules,
            'module_settings' => $settings,
        ])->save();
        app(\App\Services\Platform\OrganizationLicenseService::class)
            ->forgetResolvedLicense((int) $organization->id);
        $this->ensureActiveSubscription((int) $organization->id);
        $user->forceFill([
            'login_channels' => ['backoffice', 'centrix_as_mobile'],
        ])->save();
        app(PinLoginService::class)->assignPin($user, '2580');

        $res = $this->postJson('/api/v1/auth/pin-login', [
            'company_code' => 'DEMO',
            'username' => 'admin',
            'pin' => '2580',
            'client_id' => 'AS_MOBILE_PIN',
            'login_channel' => 'centrix_as_mobile',
        ])
            ->assertOk()
            ->json();

        $this->assertSame('centrix_as_mobile', $res['login_channel'] ?? null);
        $this->assertSame((int) $user->id, (int) ($res['user']['id'] ?? 0));
        $this->assertSame(4, $res['user']['login_pin_length'] ?? null);
    }

    public function test_mobile_and_manager_channels_support_pin_login_and_required_pin_setup(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        $organization = Organization::findOrFail($user->organization_id);
        $settings = $organization->module_settings ?? [];
        $settings['sales'] = array_merge($settings['sales'] ?? [], [
            'enable_mobile_orders' => true,
            'enable_centrix_as_mobile' => true,
        ]);
        $modules = config('erp.profiles.small_shop.modules');
        $modules['sales.mobile'] = true;
        $organization->forceFill([
            'deployment_profile' => 'small_shop',
            'enabled_modules' => $modules,
            'module_settings' => $settings,
        ])->save();
        app(\App\Services\Platform\OrganizationLicenseService::class)
            ->forgetResolvedLicense((int) $organization->id);
        $this->ensureActiveSubscription((int) $organization->id);
        $user->forceFill([
            'login_channels' => ['backoffice', 'mobile', 'manager'],
            'login_pin' => null,
            'must_change_pin' => false,
            'must_change_password' => false,
            'password_changed_at' => now(),
        ])->save();
        app(PinLoginService::class)->assignPin($user, '2580');

        foreach (['mobile', 'manager'] as $channel) {
            $clientId = strtoupper($channel).'_PIN_TEST';
            $this->postJson('/api/v1/auth/pin-login', [
                'company_code' => 'DEMO',
                'username' => 'admin',
                'pin' => '2580',
                'client_id' => $clientId,
                'login_channel' => $channel,
                'force_logout' => true,
            ])
                ->assertOk()
                ->assertJsonPath('login_channel', $channel);
        }

        $user->forceFill(['login_pin' => null])->save();
        $this->postJson('/api/v1/auth/login', [
            'company_code' => 'DEMO',
            'username' => 'admin',
            'password' => 'password',
            'client_id' => 'MOBILE_REQUIRED_PIN_TEST',
            'login_channel' => 'mobile',
            'force_logout' => true,
        ])
            ->assertOk()
            ->assertJsonPath('must_change_pin', true)
            ->assertJsonPath('user.must_change_pin', true);

        $user->forceFill(['must_change_pin' => false])->save();

        $this->postJson('/api/v1/auth/login', [
            'company_code' => 'DEMO',
            'username' => 'admin',
            'password' => 'password',
            'client_id' => 'MANAGER_REQUIRED_PIN_TEST',
            'login_channel' => 'manager',
            'force_logout' => true,
        ])
            ->assertOk()
            ->assertJsonPath('must_change_pin', false)
            ->assertJsonPath('user.must_change_pin', false);
    }

    public function test_web_session_is_not_blocked_when_mobile_pin_is_still_required(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        $user->forceFill([
            'login_channels' => ['backoffice', 'centrix_as_mobile', 'mobile'],
            'login_pin' => null,
            'must_change_pin' => true,
            'must_change_password' => false,
            'password_changed_at' => now(),
        ])->save();

        $web = $this->postJson('/api/v1/auth/login', [
            'company_code' => 'DEMO',
            'username' => 'admin',
            'password' => 'password',
            'client_id' => 'WEB_IGNORES_MOBILE_PIN',
            'login_channel' => 'backoffice',
            'force_logout' => true,
        ])->assertOk();

        $this->assertTrue((bool) $user->fresh()->must_change_pin);

        $blocked = $this->withToken($web->json('token'))
            ->getJson('/api/v1/sales/mobile-picking-sheets');
        $this->assertNotSame('must_change_pin', $blocked->json('code'));
        $this->assertStringNotContainsString(
            'mobile PIN',
            (string) $blocked->json('message'),
        );
    }

    public function test_password_login_requires_pin_setup_when_mobile_user_has_no_pin(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        $organization = Organization::findOrFail($user->organization_id);
        $settings = $organization->module_settings ?? [];
        $settings['sales'] = array_merge($settings['sales'] ?? [], [
            'enable_mobile_orders' => true,
            'enable_centrix_as_mobile' => true,
        ]);
        $modules = config('erp.profiles.small_shop.modules');
        $modules['sales.mobile'] = true;
        $organization->forceFill([
            'deployment_profile' => 'small_shop',
            'enabled_modules' => $modules,
            'module_settings' => $settings,
        ])->save();
        app(\App\Services\Platform\OrganizationLicenseService::class)
            ->forgetResolvedLicense((int) $organization->id);
        $this->ensureActiveSubscription((int) $organization->id);
        $user->forceFill([
            'login_channels' => ['backoffice', 'centrix_as_mobile'],
            'login_pin' => null,
            'must_change_pin' => false,
            'must_change_password' => false,
            'password_changed_at' => now(),
        ])->save();

        $this->postJson('/api/v1/auth/login', [
            'company_code' => 'DEMO',
            'username' => 'admin',
            'password' => 'password',
            'client_id' => 'AS_MOBILE_FIRST_PIN',
            'login_channel' => 'centrix_as_mobile',
        ])
            ->assertOk()
            ->assertJsonPath('must_change_pin', true)
            ->assertJsonPath('user.must_change_pin', true);

        $this->assertTrue((bool) $user->fresh()->must_change_pin);
    }

    public function test_public_pin_login_rejects_wrong_pin(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        $this->makeOrganizationHospitality((int) $user->organization_id);
        app(PinLoginService::class)->assignPin($user, '2580');

        $this->postJson('/api/v1/auth/pin-login', [
            'company_code' => 'DEMO',
            'username' => 'admin',
            'pin' => '0000',
            'client_id' => 'HOTEL_PIN_WEB',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['pin']);
    }

    public function test_public_pin_login_rejects_retail_organizations(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        app(PinLoginService::class)->assignPin($user, '2580');

        $this->postJson('/api/v1/auth/pin-login', [
            'company_code' => 'DEMO',
            'username' => 'admin',
            'pin' => '2580',
            'client_id' => 'HOTEL_PIN_WEB',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['pin']);
    }

    public function test_public_pin_login_rejects_user_without_pin(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        $this->makeOrganizationHospitality((int) $user->organization_id);
        $user->forceFill(['login_pin' => null])->save();

        $this->postJson('/api/v1/auth/pin-login', [
            'company_code' => 'DEMO',
            'username' => 'admin',
            'pin' => '2580',
            'client_id' => 'HOTEL_PIN_WEB',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['pin']);
    }

    public function test_pin_operators_empty_for_retail_organizations(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        app(PinLoginService::class)->assignPin($user, '2580');
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/auth/pin-operators')
            ->assertOk()
            ->assertJsonPath('enable_pin_unlock', false)
            ->assertJsonPath('data', []);
    }

    public function test_user_cannot_set_own_pin_on_retail_organization(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/auth/me/pin', [
                'pin' => '4477',
                'pin_confirmation' => '4477',
                'current_password' => 'password',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['pin']);
    }

    protected function makeOrganizationHospitality(int $organizationId): void
    {
        Organization::query()->whereKey($organizationId)->update([
            'deployment_profile' => 'hotel_bar',
        ]);
    }

    protected function ensureActiveSubscription(int $organizationId): void
    {
        PlatformSubscription::query()->firstOrCreate(
            ['organization_id' => $organizationId],
            [
                'status' => 'active',
                'seat_count' => 5,
                'current_period_start' => now()->toDateString(),
                'current_period_end' => now()->addYear()->toDateString(),
                'is_trial' => false,
            ],
        );
    }

    protected function makeUser(array $overrides = []): User
    {
        $admin = User::where('username', 'admin')->firstOrFail();

        return User::create(array_merge([
            'organization_id' => $admin->organization_id,
            'branch_id' => $admin->branch_id,
            'role_id' => $admin->role_id,
            'username' => 'pin_'.uniqid(),
            'email' => null,
            'password' => Hash::make('password'),
            'full_name' => 'PIN Test User',
            'is_admin' => false,
            'access_scope' => 'branch',
            'login_channels' => ['backoffice', 'pos'],
            'is_active' => true,
        ], $overrides));
    }
}
