<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\SalesRepStockAllocation;
use App\Models\User;
use App\Services\Erp\BackofficeSections;
use App\Services\Erp\CapabilityGate;
use App\Services\Erp\ErpContext;
use App\Services\Erp\IndustryRegistry;
use App\Services\Erp\PermissionMatrixService;
use App\Services\Hospitality\HospitalityServices;
use App\Services\Mobile\MobileAppModuleAccessService;
use App\Services\Platform\OrganizationLicenseService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class MobileAppModuleAccessTest extends TestCase
{
    use RefreshesErpDatabase;

    public function test_pos_stock_balances_use_sales_permission_and_keep_allocation_scope(): void
    {
        PermissionMatrixService::ensure();
        $admin = User::where('username', 'admin')->firstOrFail();
        $org = $admin->organization;
        $settings = $org->module_settings ?? [];
        $settings['sales'] = array_merge($settings['sales'] ?? [], [
            'enable_centrix_as_mobile' => true,
            'sales_rep_stock_enabled' => true,
        ]);
        $modules = config('erp.profiles.small_shop.modules');
        $modules['sales.mobile'] = true;
        $org->forceFill([
            'deployment_profile' => 'small_shop',
            'enabled_modules' => $modules,
            'module_settings' => $settings,
        ])->save();
        app(OrganizationLicenseService::class)->forgetResolvedLicense((int) $org->id);

        $permissions = Permission::query()->whereIn('permission_code', [
            'centrix_as_mobile.app.access',
            'centrix_as_mobile.sales_card.view',
            'centrix_as_mobile.products_card.view',
            'inventory.manage',
        ])->pluck('id', 'permission_code');
        $this->assertCount(4, $permissions);
        $makeUser = function (string $name, array $codes) use ($admin, $org, $permissions): User {
            $role = Role::create(['role_name' => $name, 'scope' => 'branch', 'is_active' => true]);
            foreach ($codes as $code) {
                DB::table('role_permissions')->insert([
                    'role_id' => $role->id,
                    'permission_id' => $permissions[$code],
                ]);
            }

            return User::create([
                'organization_id' => $org->id,
                'branch_id' => $admin->branch_id,
                'role_id' => $role->id,
                'username' => $name.'_'.uniqid(),
                'password' => $admin->password,
                'full_name' => $name,
                'is_admin' => false,
                'is_active' => true,
                'login_channels' => ['centrix_as_mobile'],
            ]);
        };
        $rep = $makeUser('POS rep', [
            'centrix_as_mobile.app.access',
            'centrix_as_mobile.sales_card.view',
            'centrix_as_mobile.products_card.view',
        ]);
        $other = $makeUser('Other rep', ['centrix_as_mobile.app.access']);
        $manager = $makeUser('POS manager', [
            'centrix_as_mobile.app.access',
            'centrix_as_mobile.sales_card.view',
            'inventory.manage',
        ]);
        $products = Product::query()->where('organization_id', $org->id)->limit(2)->get();
        $this->assertCount(2, $products);
        foreach ([
            [$rep, $products[0], 3],
            [$other, $products[0], 5],
            [$other, $products[1], 7],
            [$manager, $products[0], 2],
        ] as [$owner, $product, $quantity]) {
            SalesRepStockAllocation::create([
                'organization_id' => $org->id,
                'branch_id' => $admin->branch_id,
                'product_code' => $product->product_code,
                'stock_location' => 'shop',
                'user_id' => $owner->id,
                'remaining_quantity' => $quantity,
            ]);
        }
        $tokenFor = function (User $user) use ($org): string {
            $token = $user->createToken('pos stock test', ['*']);
            $token->accessToken->forceFill([
                'organization_id' => $org->id,
                'login_channel' => 'centrix_as_mobile',
            ])->save();

            return $token->plainTextToken;
        };
        $repToken = $tokenFor($rep);
        $url = '/api/v1/sales/rep-stock-allocations/pos-balances?'.http_build_query([
            'branch_id' => $admin->branch_id,
            'user_id' => $other->id,
        ]);
        $rows = $this->withToken($repToken)->getJson($url)->assertOk()->json('data');
        $this->assertCount(1, $rows);
        $this->assertSame($products[0]->product_code, $rows[0]['product_code']);
        $this->assertEquals(3, $rows[0]['remaining_quantity']);
        $this->assertArrayNotHasKey('user_id', $rows[0]);
        $otherBranch = Branch::create([
            'organization_id' => $org->id,
            'branch_code' => 'POS-OTHER',
            'branch_name' => 'Other POS branch',
            'branch_type' => 'retail',
            'is_active' => true,
        ]);
        $this->withToken($repToken)
            ->getJson('/api/v1/sales/rep-stock-allocations/pos-balances?branch_id='.$otherBranch->id)
            ->assertForbidden();
        $this->withToken($repToken)->getJson('/api/v1/sales/rep-stock-allocations/pos-balances')
            ->assertUnprocessable();
        $this->withToken($repToken)->getJson('/api/v1/sales/rep-stock-allocations/statement?user_id='.$rep->id)
            ->assertForbidden();
        $this->withToken($repToken)->getJson('/api/v1/sales/rep-stock-allocations/balances?user_id='.$rep->id)
            ->assertForbidden();
        $summary = $this->withToken($repToken)
            ->getJson('/api/v1/sales/rep-stock-allocations/settlement-summary?user_id='.$rep->id)
            ->assertOk()->json('data');
        $this->assertSame([$rep->id], array_column($summary, 'user_id'));
        $this->withToken($repToken)
            ->getJson('/api/v1/sales/rep-stock-allocations/settlement-summary?user_id='.$other->id)
            ->assertForbidden();
        app('auth')->forgetGuards();
        $catalog = $this->withToken($repToken)->getJson('/api/v1/products?include_out_of_stock=1&per_page=50')
            ->assertOk()->json('data');
        $this->assertContains($products[0]->product_code, collect($catalog)->pluck('product_code')->all());
        $this->assertNotContains($products[1]->product_code, collect($catalog)->pluck('product_code')->all());

        app('auth')->forgetGuards();
        $managerRows = $this->withToken($tokenFor($manager))->getJson($url)->assertOk()->json('data');
        $this->assertCount(1, $managerRows);
        $this->assertSame($products[0]->product_code, $managerRows[0]['product_code']);
        $this->assertEquals(2, $managerRows[0]['remaining_quantity']);
        $this->assertArrayNotHasKey('user_id', $managerRows[0]);
        app('auth')->forgetGuards();
        $this->withToken($tokenFor($other))->getJson($url)->assertForbidden();
    }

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
                'settings' => true,
            ],
        ]);
        $modules = config('erp.profiles.small_shop.modules');
        $modules['sales.mobile'] = true;
        $org->forceFill([
            'deployment_profile' => 'small_shop',
            'enabled_modules' => $modules,
            'module_settings' => $settings,
        ])->save();
        app(OrganizationLicenseService::class)
            ->forgetResolvedLicense((int) $org->id);

        $role = Role::query()->create([
            'role_name' => 'Mobile Card Access '.uniqid(),
            'scope' => 'branch',
            'is_active' => true,
        ]);
        $permissionIds = Permission::query()
            ->whereIn('permission_code', [
                'centrix_as_mobile.products_card.view',
                'centrix_as_mobile.products_card.create',
                'centrix_as_mobile.end_of_day_card.view',
                'admin.view',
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
        $this->assertFalse($payload['home_cards']['settings']['accessible']);
        $this->assertFalse($payload['home_cards']['settings']['permissions']['read']);

        $login = $this->postJson('/api/v1/auth/login', [
            'company_code' => $org->company_code,
            'username' => $user->username,
            'password' => 'password',
            'client_id' => 'AS_MOBILE_CARD_ONLY',
            'login_channel' => 'centrix_as_mobile',
        ])->assertOk();

        $user->forceFill(['must_change_pin' => false])->save();
        $this->withToken($login->json('token'))
            ->getJson('/api/v1/products')
            ->assertOk();
    }

    public function test_settings_and_deliveries_cards_use_role_permissions(): void
    {
        PermissionMatrixService::ensure();

        $admin = User::where('username', 'admin')->firstOrFail();
        $org = Organization::findOrFail($admin->organization_id);
        $settings = $org->module_settings ?? [];
        $settings['sales'] = array_merge($settings['sales'] ?? [], [
            'enable_mobile_orders' => true,
            'enable_centrix_as_mobile' => true,
            'sales_rep_stock_enabled' => true,
        ]);
        $modules = config('erp.profiles.small_shop.modules');
        $modules['sales.mobile'] = true;
        $org->forceFill([
            'deployment_profile' => 'small_shop',
            'enabled_modules' => $modules,
            'module_settings' => $settings,
        ])->save();
        app(OrganizationLicenseService::class)
            ->forgetResolvedLicense((int) $org->id);

        $role = Role::query()->create([
            'role_name' => 'Settings and Deliveries '.uniqid(),
            'scope' => 'branch',
            'is_active' => true,
        ]);
        $permissionIds = Permission::query()
            ->whereIn('permission_code', [
                'centrix_as_mobile.app.access',
                'centrix_as_mobile.deliveries_card.view',
                'centrix_as_mobile.deliveries_card.edit',
                'centrix_as_mobile.settings_card.view',
                'centrix_as_mobile.settings_card.edit',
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
            'username' => 'settings_deliveries_'.uniqid(),
            'password' => $admin->password,
            'full_name' => 'Settings and Deliveries User',
            'is_admin' => false,
            'is_active' => true,
            'login_channels' => ['centrix_as_mobile'],
        ]);

        $gate = app(ErpContext::class)->gateForUser($user);
        $payload = app(MobileAppModuleAccessService::class)->capabilitiesForUser($user, $gate);

        foreach (['deliveries', 'settings'] as $card) {
            $this->assertTrue($payload['home_cards'][$card]['accessible']);
            $this->assertTrue($payload['home_cards'][$card]['permissions']['read']);
            $this->assertTrue($payload['home_cards'][$card]['permissions']['update']);
        }

        $legacyRole = Role::query()->create([
            'role_name' => 'Legacy Settings and Deliveries '.uniqid(),
            'scope' => 'branch',
            'is_active' => true,
        ]);
        $legacyPermissionIds = Permission::query()
            ->whereIn('permission_code', [
                'centrix_as_mobile.app.access',
                'centrix_as_mobile.reprint_card.view',
                'admin.settings.view',
                'centrix_as_mobile.end_of_day_card.view',
            ])
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $this->assertCount(4, $legacyPermissionIds);
        foreach ($legacyPermissionIds as $permissionId) {
            DB::table('role_permissions')->insert([
                'role_id' => $legacyRole->id,
                'permission_id' => $permissionId,
            ]);
        }

        $legacyUser = User::query()->create([
            'organization_id' => $org->id,
            'branch_id' => $admin->branch_id,
            'role_id' => $legacyRole->id,
            'username' => 'legacy_settings_deliveries_'.uniqid(),
            'password' => $admin->password,
            'full_name' => 'Legacy Settings and Deliveries User',
            'is_admin' => false,
            'is_active' => true,
            'login_channels' => ['centrix_as_mobile'],
            'must_change_pin' => false,
        ]);
        $legacyGate = app(ErpContext::class)->gateForUser($legacyUser);
        $legacyPayload = app(MobileAppModuleAccessService::class)
            ->capabilitiesForUser($legacyUser, $legacyGate);
        $this->assertTrue($legacyPayload['home_cards']['deliveries']['accessible']);
        $this->assertTrue($legacyPayload['home_cards']['deliveries']['permissions']['read']);
        $this->assertFalse($legacyPayload['home_cards']['deliveries']['permissions']['update']);
        $this->assertTrue($legacyPayload['home_cards']['settings']['accessible']);
        $this->assertTrue($legacyPayload['home_cards']['settings']['permissions']['read']);
        $this->assertFalse($legacyPayload['home_cards']['settings']['permissions']['update']);
        $this->assertTrue($legacyPayload['home_cards']['end_of_day']['accessible']);

        $token = $legacyUser->createToken('delivery permissions', ['*']);
        $token->accessToken->forceFill([
            'organization_id' => $org->id,
            'login_channel' => 'centrix_as_mobile',
        ])->save();
        $this->withToken($token->plainTextToken)
            ->getJson('/api/v1/sales/delivery-orders')
            ->assertOk();
        $this->withToken($token->plainTextToken)
            ->postJson('/api/v1/sales/delivery-orders/1/process', [])
            ->assertForbidden()
            ->assertJsonPath('code', 'mobile_card_permission_required');
        $selfSummary = $this->withToken($token->plainTextToken)
            ->getJson('/api/v1/sales/rep-stock-allocations/settlement-summary?user_id='.$legacyUser->id);
        $this->assertSame(200, $selfSummary->status(), $selfSummary->getContent());
        $selfSummary->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.user_id', $legacyUser->id);
        $this->withToken($token->plainTextToken)
            ->getJson('/api/v1/sales/rep-stock-allocations/settlement-summary')
            ->assertForbidden()
            ->assertJsonPath('card', 'intermediaries');
    }

    public function test_intermediary_cards_are_role_controlled_and_commerce_only(): void
    {
        PermissionMatrixService::ensure();

        $admin = User::where('username', 'admin')->firstOrFail();
        $org = Organization::findOrFail($admin->organization_id);
        $settings = $org->module_settings ?? [];
        $settings['sales'] = array_merge($settings['sales'] ?? [], [
            'enable_centrix_as_mobile' => true,
            'sales_rep_stock_enabled' => true,
        ]);
        $modules = config('erp.profiles.small_shop.modules');
        $modules['sales.mobile'] = true;
        $org->forceFill([
            'deployment_profile' => 'small_shop',
            'enabled_modules' => $modules,
            'module_settings' => $settings,
        ])->save();
        app(OrganizationLicenseService::class)
            ->forgetResolvedLicense((int) $org->id);

        $codes = [
            'centrix_as_mobile.app.access',
            'intermediary_stock.intermediaries_card.view',
            'intermediary_stock.intermediaries_card.create',
            'intermediary_stock.intermediaries_card.edit',
            'intermediary_stock.my_intermediary_sales_card.view',
        ];
        $permissionIds = Permission::query()
            ->whereIn('permission_code', $codes)
            ->pluck('id', 'permission_code');
        $this->assertCount(count($codes), $permissionIds);

        $managerRole = Role::query()->create([
            'role_name' => 'Intermediary Manager '.uniqid(),
            'scope' => 'branch',
            'is_active' => true,
        ]);
        foreach (array_slice($codes, 0, 4) as $code) {
            DB::table('role_permissions')->insert([
                'role_id' => $managerRole->id,
                'permission_id' => $permissionIds[$code],
            ]);
        }
        $repRole = Role::query()->create([
            'role_name' => 'Intermediary Rep '.uniqid(),
            'scope' => 'branch',
            'is_active' => true,
        ]);
        foreach ([$codes[0], $codes[4]] as $code) {
            DB::table('role_permissions')->insert([
                'role_id' => $repRole->id,
                'permission_id' => $permissionIds[$code],
            ]);
        }

        $manager = User::query()->create([
            'organization_id' => $org->id,
            'branch_id' => $admin->branch_id,
            'role_id' => $managerRole->id,
            'username' => 'intermediary_manager_'.uniqid(),
            'password' => $admin->password,
            'full_name' => 'Intermediary Manager',
            'is_admin' => false,
            'is_active' => true,
            'login_channels' => ['centrix_as_mobile'],
        ]);
        $rep = User::query()->create([
            'organization_id' => $org->id,
            'branch_id' => $admin->branch_id,
            'role_id' => $repRole->id,
            'username' => 'intermediary_rep_'.uniqid(),
            'password' => $admin->password,
            'full_name' => 'Intermediary Rep',
            'is_admin' => false,
            'is_active' => true,
            'login_channels' => ['centrix_as_mobile'],
        ]);

        $service = app(MobileAppModuleAccessService::class);
        $managerCards = $service->capabilitiesForUser(
            $manager,
            app(ErpContext::class)->gateForUser($manager),
        )['home_cards'];
        $this->assertTrue(
            $managerCards['intermediaries']['accessible'],
            json_encode($managerCards['intermediaries'], JSON_THROW_ON_ERROR),
        );
        $this->assertTrue($managerCards['intermediaries']['permissions']['create']);
        $this->assertTrue($managerCards['intermediaries']['permissions']['update']);
        $this->assertFalse($managerCards['my_intermediary_sales']['accessible']);
        $managerToken = $manager->createToken('intermediary manager', ['*']);
        $managerToken->accessToken->forceFill([
            'organization_id' => $org->id,
            'login_channel' => 'centrix_as_mobile',
        ])->save();
        $this->withToken($managerToken->plainTextToken)
            ->getJson('/api/v1/sales/rep-stock-allocations/intermediaries')
            ->assertOk();

        $repCards = $service->capabilitiesForUser(
            $rep,
            app(ErpContext::class)->gateForUser($rep),
        )['home_cards'];
        $this->assertFalse($repCards['intermediaries']['accessible']);
        $this->assertTrue($repCards['my_intermediary_sales']['accessible']);
        $repToken = $rep->createToken('intermediary rep', ['*']);
        $repToken->accessToken->forceFill([
            'organization_id' => $org->id,
            'login_channel' => 'centrix_as_mobile',
        ])->save();
        $this->withToken($repToken->plainTextToken)
            ->getJson('/api/v1/sales/rep-stock-allocations/statement?'.http_build_query([
                'user_id' => $rep->id,
                'branch_id' => $admin->branch_id,
            ]))
            ->assertOk();

        $settings['sales']['as_mobile_home_cards'] = [
            'intermediaries' => false,
            'my_intermediary_sales' => false,
        ];
        $org->forceFill(['module_settings' => $settings])->save();
        $hiddenCards = $service->capabilitiesForUser(
            $manager,
            new CapabilityGate($org->fresh()),
        )['home_cards'];
        $this->assertFalse($hiddenCards['intermediaries']['org_enabled']);
        $this->assertFalse($hiddenCards['intermediaries']['accessible']);
        $this->assertFalse($hiddenCards['my_intermediary_sales']['org_enabled']);
        $this->assertFalse($hiddenCards['my_intermediary_sales']['accessible']);

        $restrictedRole = Role::query()->create([
            'role_name' => 'AS mobile without intermediary card '.uniqid(),
            'scope' => 'branch',
            'is_active' => true,
        ]);
        DB::table('role_permissions')->insert([
            'role_id' => $restrictedRole->id,
            'permission_id' => $permissionIds[$codes[0]],
        ]);
        $restrictedUser = User::query()->create([
            'organization_id' => $org->id,
            'branch_id' => $admin->branch_id,
            'role_id' => $restrictedRole->id,
            'username' => 'restricted_intermediary_'.uniqid(),
            'password' => $admin->password,
            'full_name' => 'Restricted Intermediary User',
            'is_admin' => false,
            'is_active' => true,
            'login_channels' => ['centrix_as_mobile'],
        ]);
        $restrictedToken = $restrictedUser->createToken('restricted intermediary', ['*']);
        $restrictedToken->accessToken->forceFill([
            'organization_id' => $org->id,
            'login_channel' => 'centrix_as_mobile',
        ])->save();
        $this->withToken($restrictedToken->plainTextToken)
            ->getJson('/api/v1/sales/rep-stock-allocations/statement?'.http_build_query([
                'user_id' => $restrictedUser->id,
                'branch_id' => $admin->branch_id,
            ]))
            ->assertForbidden();

        $org->forceFill([
            'deployment_profile' => 'spa_kinyozi',
            'enabled_modules' => config('erp.profiles.spa_kinyozi.modules'),
        ])->save();
        app(OrganizationLicenseService::class)
            ->forgetResolvedLicense((int) $org->id);
        $spaPayload = $service->capabilitiesForUser(
            $manager,
            new CapabilityGate($org->fresh()),
        );
        $this->assertSame('spa', $spaPayload['industry']);
        $this->assertFalse($spaPayload['home_cards']['intermediaries']['org_enabled']);
        $this->assertFalse($spaPayload['home_cards']['my_intermediary_sales']['org_enabled']);

        $org->forceFill([
            'deployment_profile' => 'driving_school',
            'enabled_modules' => config('erp.profiles.driving_school.modules'),
        ])->save();
        app(OrganizationLicenseService::class)
            ->forgetResolvedLicense((int) $org->id);
        $drivingPayload = $service->capabilitiesForUser(
            $manager,
            new CapabilityGate($org->fresh()),
        );
        $this->assertSame('driving', $drivingPayload['industry']);
        $this->assertFalse($drivingPayload['modules']['sales']['accessible']);
        $this->assertFalse($drivingPayload['home_cards']['sales']['accessible']);
        $this->assertFalse($drivingPayload['home_cards']['products']['accessible']);
        $this->withToken($managerToken->plainTextToken)
            ->getJson('/api/v1/sales/rep-stock-allocations/intermediaries')
            ->assertForbidden();

        $commerceCodes = IndustryRegistry::permissionCodesForIndustry('commerce');
        $this->assertContains('intermediary_stock.intermediaries_card.view', $commerceCodes);
        foreach (['hospitality', 'spa', 'driving'] as $industry) {
            $this->assertNotContains(
                'intermediary_stock.intermediaries_card.view',
                IndustryRegistry::permissionCodesForIndustry($industry),
                "Intermediary stock permissions must not be available in {$industry}.",
            );
        }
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
        app(OrganizationLicenseService::class)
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
                'centrix_as_mobile.staff_card.view',
            ])
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $this->assertCount(6, $permissionIds);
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
        $this->assertTrue($cards['staff']['accessible']);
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
        $gate = app(CapabilityGate::class)->forOrganization($org);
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
                HospitalityServices::DEFAULTS,
                [
                    'folios' => false,
                    'rooms' => true,
                ],
            ),
        ]);
        $settings['sales'] = array_merge($settings['sales'] ?? [], [
            'backoffice_sections' => array_merge(
                BackofficeSections::DEFAULTS,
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
        app(OrganizationLicenseService::class)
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
        app(OrganizationLicenseService::class)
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
        app(OrganizationLicenseService::class)
            ->forgetResolvedLicense((int) $org->id);

        $this->actingAs($admin)
            ->getJson('/api/v1/mobile/expense-options')
            ->assertOk()
            ->assertJsonStructure(['data', 'payment_methods']);
    }

    public function test_centrix_as_mobile_can_import_when_enabled_and_other_mobile_channels_remain_masked(): void
    {
        PermissionMatrixService::ensure();
        $admin = User::where('username', 'admin')->firstOrFail();
        $org = $admin->organization;
        $settings = $org->module_settings ?? [];
        $settings['admin'] = array_merge($settings['admin'] ?? [], [
            'enable_advanced_data_import' => true,
            'advanced_data_import_pages' => ['vats' => true],
        ]);
        $org->forceFill(['module_settings' => $settings])->save();
        app(OrganizationLicenseService::class)
            ->forgetResolvedLicense((int) $org->id);

        $codes = [
            'products.manage',
            'centrix_as_mobile.app.access',
            'centrix_as_mobile.products_card.view',
            'centrix_as_mobile.products_card.create',
        ];
        $permissions = Permission::query()
            ->whereIn('permission_code', $codes)
            ->pluck('id', 'permission_code');
        $this->assertCount(count($codes), $permissions);

        $role = Role::query()->create([
            'role_name' => 'Advanced Import '.uniqid(),
            'scope' => 'branch',
            'is_active' => true,
        ]);
        foreach ($codes as $code) {
            DB::table('role_permissions')->insert([
                'role_id' => $role->id,
                'permission_id' => $permissions[$code],
            ]);
        }
        $user = User::query()->create([
            'organization_id' => $org->id,
            'branch_id' => $admin->branch_id,
            'role_id' => $role->id,
            'username' => 'advanced_import_'.uniqid(),
            'password' => $admin->password,
            'full_name' => 'Advanced Import User',
            'is_admin' => false,
            'is_active' => true,
            'login_channels' => ['centrix_as_mobile', 'mobile'],
        ]);
        $issueToken = function (string $channel) use ($user): string {
            $issued = $user->createToken('ADVANCED_IMPORT_'.strtoupper($channel), ['*']);
            $issued->accessToken->forceFill([
                'organization_id' => $user->organization_id,
                'login_channel' => $channel,
            ])->save();

            return $issued->plainTextToken;
        };
        $asMobileToken = $issueToken('centrix_as_mobile');
        $fieldMobileToken = $issueToken('mobile');

        $this->withToken($asMobileToken)
            ->getJson('/api/v1/erp/capabilities')
            ->assertOk()
            ->assertJsonPath('platform_advanced_data_import_enabled', true)
            ->assertJsonPath('advanced_data_import_pages.vats', true);

        $this->withToken($fieldMobileToken)
            ->getJson('/api/v1/erp/capabilities')
            ->assertOk()
            ->assertJsonPath('platform_advanced_data_import_enabled', false)
            ->assertJsonPath('advanced_data_import_pages', []);

        Queue::fake();
        $this->withToken($asMobileToken)
            ->postJson('/api/v1/vats/import-batch', [
                'rows' => [[
                    'vat_code' => 'VAT16',
                    'vat_name' => 'Standard VAT',
                    'vat_percentage' => '16',
                    'is_active' => 'true',
                ]],
            ])
            ->assertAccepted()
            ->assertJsonStructure(['task_id']);
    }
}
