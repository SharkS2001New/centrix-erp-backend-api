<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Erp\ErpContext;
use App\Services\Erp\PermissionMatrixService;
use App\Services\Mobile\MobileAppModuleAccessService;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class MobileAppModuleAccessTest extends TestCase
{
    use RefreshesErpDatabase;

    public function test_capabilities_include_mobile_app_modules_for_admin(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $org = Organization::findOrFail($admin->organization_id);
        $settings = $org->module_settings ?? [];
        $settings['sales'] = array_merge($settings['sales'] ?? [], [
            'enable_mobile_orders' => true,
            'mobile_enable_field_attendance' => true,
        ]);
        $settings['distribution'] = array_merge($settings['distribution'] ?? [], [
            'enable_distribution_ops' => true,
            'mobile_enable_driver_app' => true,
            'mobile_enable_driver_attendance' => true,
        ]);
        $org->update(['module_settings' => $settings]);

        $response = $this->actingAs($admin)
            ->getJson('/api/v1/erp/capabilities')
            ->assertOk();

        $mobileApp = $response->json('mobile_app');
        $this->assertFalse($mobileApp['modules_locked']);
        $this->assertTrue($mobileApp['modules']['sales']['accessible']);
        $this->assertTrue($mobileApp['modules']['driver']['accessible']);
    }

    public function test_home_cards_require_their_individual_role_permissions(): void
    {
        PermissionMatrixService::ensure();

        $admin = User::where('username', 'admin')->firstOrFail();
        $org = Organization::findOrFail($admin->organization_id);
        $settings = $org->module_settings ?? [];
        $settings['sales'] = array_merge($settings['sales'] ?? [], [
            'enable_mobile_orders' => true,
            'enable_centrix_as_mobile' => true,
            'as_mobile_home_cards' => [
                'products' => true,
                'stock' => true,
                'end_of_day' => true,
            ],
        ]);
        $modules = config('erp.profiles.small_shop.modules');
        $modules['sales.mobile'] = true;
        $org->forceFill([
            'deployment_profile' => 'small_shop',
            'enabled_modules' => $modules,
            'module_settings' => $settings,
        ])->save();
        app(\App\Services\Platform\OrganizationLicenseService::class)
            ->forgetResolvedLicense((int) $org->id);

        $role = Role::query()->create([
            'role_name' => 'Mobile Card Access '.uniqid(),
            'scope' => 'branch',
            'is_active' => true,
        ]);
        $permissionIds = Permission::query()
            ->whereIn('permission_code', [
                'centrix_as_mobile.app.access',
                'centrix_as_mobile.products_card.view',
                'centrix_as_mobile.products_card.create',
                'centrix_as_mobile.end_of_day_card.view',
            ])
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $this->assertCount(4, $permissionIds);
        foreach ($permissionIds as $permissionId) {
            DB::table('role_permissions')->insert([
                'role_id' => $role->id,
                'permission_id' => $permissionId,
            ]);
        }

        $user = User::query()->create([
            'organization_id' => $org->id,
            'branch_id' => $admin->branch_id,
            'role_id' => $role->id,
            'username' => 'mobile_cards_'.uniqid(),
            'password' => $admin->password,
            'full_name' => 'Mobile Card User',
            'is_admin' => false,
            'is_active' => true,
            'login_channels' => ['centrix_as_mobile'],
        ]);

        $gate = app(ErpContext::class)->gateForUser($user);
        $payload = app(MobileAppModuleAccessService::class)->capabilitiesForUser($user, $gate);

        $this->assertTrue($payload['home_cards']['products']['accessible']);
        $this->assertTrue($payload['home_cards']['products']['permissions']['read']);
        $this->assertTrue($payload['home_cards']['products']['permissions']['create']);
        $this->assertFalse($payload['home_cards']['products']['permissions']['update']);
        $this->assertTrue($payload['home_cards']['end_of_day']['accessible']);
        $this->assertFalse($payload['home_cards']['stock']['accessible']);
    }

    public function test_spa_dashboard_cards_use_spa_entitlement_and_individual_card_grants(): void
    {
        PermissionMatrixService::ensure();

        $admin = User::where('username', 'admin')->firstOrFail();
        $org = Organization::findOrFail($admin->organization_id);
        $settings = $org->module_settings ?? [];
        $settings['sales'] = array_merge($settings['sales'] ?? [], [
            'enable_mobile_orders' => true,
            'enable_centrix_as_mobile' => true,
            'as_mobile_home_cards' => [
                'products' => true,
                'orders' => true,
                'customers' => true,
                'queue' => true,
                'staff' => true,
            ],
        ]);
        $modules = config('erp.profiles.spa_kinyozi.modules');
        $org->forceFill([
            'deployment_profile' => 'spa_kinyozi',
            'enabled_modules' => $modules,
            'module_settings' => $settings,
        ])->save();
        app(\App\Services\Platform\OrganizationLicenseService::class)
            ->forgetResolvedLicense((int) $org->id);

        $role = Role::query()->create([
            'role_name' => 'Spa Mobile Cards '.uniqid(),
            'scope' => 'branch',
            'is_active' => true,
        ]);
        $permissionIds = Permission::query()
            ->whereIn('permission_code', [
                'centrix_as_mobile.app.access',
                'centrix_as_mobile.products_card.view',
                'centrix_as_mobile.orders_card.view',
                'centrix_as_mobile.customers_card.view',
                'centrix_as_mobile.queue_card.view',
            ])
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $this->assertCount(5, $permissionIds);
        foreach ($permissionIds as $permissionId) {
            DB::table('role_permissions')->insert([
                'role_id' => $role->id,
                'permission_id' => $permissionId,
            ]);
        }

        $user = User::query()->create([
            'organization_id' => $org->id,
            'branch_id' => $admin->branch_id,
            'role_id' => $role->id,
            'username' => 'spa_mobile_cards_'.uniqid(),
            'password' => $admin->password,
            'full_name' => 'Spa Mobile Card User',
            'is_admin' => false,
            'is_active' => true,
            'login_channels' => ['centrix_as_mobile'],
        ]);

        $gate = app(ErpContext::class)->gateForUser($user);
        $cards = app(MobileAppModuleAccessService::class)
            ->capabilitiesForUser($user, $gate)['home_cards'];

        foreach (['products', 'orders', 'customers', 'queue'] as $card) {
            $this->assertTrue($cards[$card]['accessible'], "{$card} card should be accessible.");
        }
        $this->assertTrue($cards['staff']['org_enabled']);
        $this->assertFalse($cards['staff']['accessible']);
        $this->assertTrue($gate->enabled('customers_suppliers'));

        $issued = $user->createToken('SPA card access test', ['*']);
        $issued->accessToken->forceFill([
            'organization_id' => $org->id,
            'login_channel' => 'centrix_as_mobile',
        ])->save();
        $this->withToken($issued->plainTextToken)
            ->getJson('/api/v1/spa/staff')
            ->assertOk();
        $this->withToken($issued->plainTextToken)
            ->getJson('/api/v1/customers')
            ->assertOk();
    }

    public function test_mobile_user_and_role_admin_apis_require_an_organization_admin(): void
    {
        PermissionMatrixService::ensure();

        $admin = User::where('username', 'admin')->firstOrFail();
        $org = Organization::findOrFail($admin->organization_id);
        $modules = config('erp.profiles.small_shop.modules');
        $modules['admin'] = true;
        $org->update(['enabled_modules' => $modules]);

        $permission = Permission::query()
            ->where('permission_code', 'admin.view')
            ->firstOrFail();
        $role = Role::query()->create([
            'role_name' => 'Mobile Admin API Guard '.uniqid(),
            'scope' => 'org',
            'is_active' => true,
        ]);
        DB::table('role_permissions')->insert([
            'role_id' => $role->id,
            'permission_id' => $permission->id,
        ]);
        $user = User::query()->create([
            'organization_id' => $org->id,
            'branch_id' => $admin->branch_id,
            'role_id' => $role->id,
            'username' => 'mobile_admin_guard_'.uniqid(),
            'password' => $admin->password,
            'full_name' => 'Mobile Admin Guard User',
            'is_admin' => false,
            'is_active' => true,
            'login_channels' => ['backoffice', 'centrix_as_mobile'],
        ]);
        $issueToken = function (User $tokenUser, string $channel): string {
            $issued = $tokenUser->createToken('MOBILE_ADMIN_GUARD', ['*']);
            $issued->accessToken->forceFill([
                'organization_id' => $tokenUser->organization_id,
                'login_channel' => $channel,
            ])->save();

            return $issued->plainTextToken;
        };
        $mobileToken = $issueToken($user, 'centrix_as_mobile');
        $backofficeToken = $issueToken($user, 'backoffice');

        $paths = [
            '/api/v1/erp/organization/profile',
            '/api/v1/users?per_page=1',
            '/api/v1/roles?per_page=1',
            '/api/v1/permissions?per_page=1',
        ];
        foreach ($paths as $path) {
            $this->withToken($mobileToken)
                ->getJson($path)
                ->assertForbidden()
                ->assertJsonPath('code', 'mobile_admin_required');

            $this->withToken($backofficeToken)->getJson($path)->assertOk();
        }

    }

    public function test_non_admin_without_driver_permission_cannot_access_driver_api(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $org = Organization::findOrFail($admin->organization_id);
        $settings = $org->module_settings ?? [];
        $settings['distribution'] = array_merge($settings['distribution'] ?? [], [
            'enable_distribution_ops' => true,
            'mobile_enable_driver_app' => true,
        ]);
        $org->update(['module_settings' => $settings]);

        $role = Role::query()->create([
            'role_name' => 'Sales Only '.uniqid(),
            'scope' => 'org',
            'is_active' => true,
        ]);
        $clerk = User::query()->create([
            'organization_id' => $admin->organization_id,
            'branch_id' => $admin->branch_id,
            'role_id' => $role->id,
            'username' => 'sales_only_'.uniqid(),
            'email' => null,
            'password' => $admin->password,
            'full_name' => 'Sales Only',
            'is_admin' => false,
            'is_active' => true,
            'login_channels' => ['mobile'],
        ]);

        $this->actingAs($clerk)
            ->getJson('/api/v1/mobile/driver/trips/today')
            ->assertForbidden()
            ->assertJsonPath(
                'message',
                'Your account is not authorized for the driver module.',
            );
    }

    public function test_driver_module_disabled_message_when_org_setting_off(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $org = Organization::findOrFail($admin->organization_id);
        $settings = $org->module_settings ?? [];
        $settings['distribution'] = array_merge($settings['distribution'] ?? [], [
            'enable_distribution_ops' => true,
            'mobile_enable_driver_app' => false,
        ]);
        $org->update(['module_settings' => $settings]);

        $service = app(MobileAppModuleAccessService::class);
        $gate = app(\App\Services\Erp\CapabilityGate::class)->forOrganization($org);
        $payload = $service->capabilitiesForUser($admin, $gate);

        $this->assertStringContainsString(
            'not enabled for your organization',
            (string) $payload['modules']['driver']['disabled_message'],
        );
    }

    public function test_hotel_home_modules_follow_platform_customization(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $org = Organization::findOrFail($admin->organization_id);
        $modules = config('erp.profiles.hotel_bar.modules');
        $settings = $org->module_settings ?? [];
        $settings['hospitality'] = array_merge($settings['hospitality'] ?? [], [
            'services' => array_merge(
                \App\Services\Hospitality\HospitalityServices::DEFAULTS,
                [
                    'folios' => false,
                    'rooms' => true,
                ],
            ),
        ]);
        $settings['sales'] = array_merge($settings['sales'] ?? [], [
            'backoffice_sections' => array_merge(
                \App\Services\Erp\BackofficeSections::DEFAULTS,
                [
                    'suppliers' => false,
                    'expenses' => false,
                    'products' => true,
                ],
            ),
            'as_mobile_home_cards' => [
                'products' => false,
                'reports' => false,
                'returns' => false,
                'debtors' => false,
                'receive_stock' => false,
                'stock_take' => false,
            ],
        ]);
        $org->forceFill([
            'deployment_profile' => 'hotel_bar',
            'enabled_modules' => $modules,
            'module_settings' => $settings,
        ])->save();
        app(\App\Services\Platform\OrganizationLicenseService::class)
            ->forgetResolvedLicense((int) $org->id);

        $response = $this->actingAs($admin)
            ->getJson('/api/v1/erp/capabilities')
            ->assertOk();

        $home = $response->json('mobile_app.home_modules');
        $cards = $response->json('mobile_app.home_cards');
        $this->assertIsArray($home);
        $this->assertIsArray($cards);
        $this->assertFalse($cards['products']['accessible']);
        $this->assertFalse($cards['reports']['accessible']);
        $this->assertFalse($cards['returns']['accessible']);
        $this->assertFalse($cards['debtors']['accessible']);
        $this->assertFalse($cards['receive_stock']['accessible']);
        $this->assertFalse($cards['stock_take']['accessible']);
        $this->assertTrue($home['menu_items']['accessible']);
        $this->assertTrue($home['hotel_bar_pos']['accessible']);
        $this->assertTrue($home['past_checks']['accessible']);
        $this->assertFalse($home['vendors']['accessible']);
        $this->assertFalse($home['expenses']['accessible']);
        $this->assertFalse($home['folio_pay']['accessible']);
        $this->assertSame('hospitality', $response->json('mobile_app.industry'));

        // CentrixAsMobile is full phone ERP — login channel no longer hides modules via allowlist.
        // Org module/permission middleware still applies (customers_suppliers for suppliers).
        $issued = $admin->createToken('AS_HOME_MODULES', ['*']);
        $issued->accessToken->forceFill([
            'organization_id' => $admin->organization_id,
            'login_channel' => 'centrix_as_mobile',
        ])->save();

        $this->withToken($issued->plainTextToken)
            ->getJson('/api/v1/products?per_page=1')
            ->assertOk();

        // vendors home_module may be off in capabilities, but AS can still hit the API when
        // customers_suppliers (or equivalent) is enabled for the org.
        $this->withToken($issued->plainTextToken)
            ->getJson('/api/v1/suppliers?per_page=1')
            ->assertOk();
    }

    public function test_past_sales_card_is_available_for_commerce_sales_modules(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $org = Organization::findOrFail($admin->organization_id);
        $settings = $org->module_settings ?? [];
        $settings['sales'] = array_merge($settings['sales'] ?? [], [
            'as_mobile_home_cards' => ['reprint' => true],
        ]);
        $modules = config('erp.profiles.small_shop.modules');
        $modules['sales.backend'] = false;
        $modules['sales.pos'] = true;
        $org->forceFill([
            'deployment_profile' => 'small_shop',
            'enabled_modules' => $modules,
            'module_settings' => $settings,
        ])->save();
        app(\App\Services\Platform\OrganizationLicenseService::class)
            ->forgetResolvedLicense((int) $org->id);

        $response = $this->actingAs($admin)
            ->getJson('/api/v1/erp/capabilities')
            ->assertOk();

        $this->assertTrue($response->json('mobile_app.home_modules.past_checks.accessible'));
        $this->assertTrue($response->json('mobile_app.home_cards.reprint.accessible'));
    }

    public function test_mobile_expense_options_do_not_require_till_operations(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $org = Organization::findOrFail($admin->organization_id);
        $settings = $org->module_settings ?? [];
        $settings['sales'] = array_merge($settings['sales'] ?? [], [
            'require_pos_till_float' => false,
            'require_as_mobile_till_float' => false,
        ]);
        $org->forceFill([
            'deployment_profile' => 'small_shop',
            'enabled_modules' => config('erp.profiles.small_shop.modules'),
            'module_settings' => $settings,
        ])->save();
        app(\App\Services\Platform\OrganizationLicenseService::class)
            ->forgetResolvedLicense((int) $org->id);

        $this->actingAs($admin)
            ->getJson('/api/v1/mobile/expense-options')
            ->assertOk()
            ->assertJsonStructure(['data', 'payment_methods']);
    }
}
