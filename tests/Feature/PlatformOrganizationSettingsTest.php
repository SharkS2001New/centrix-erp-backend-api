<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureOrganizationLicenseActive;
use App\Models\Organization;
use App\Models\User;
use App\Services\Cache\OrganizationCache;
use App\Services\Erp\CapabilityGate;
use App\Services\Erp\OrderWorkflowService;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class PlatformOrganizationSettingsTest extends TestCase
{
    use RefreshesErpDatabase;

    public function test_business_category_defaults_to_other_and_updates_for_shop_navigation(): void
    {
        config(['erp.allow_org_provisioning' => true]);
        Sanctum::actingAs(User::where('username', 'superadmin')->firstOrFail());

        $create = $this->postJson('/api/v1/admin/organizations/provision', [
            'company_code' => 'BIZCAT',
            'org_name' => 'Business Category Org',
            'org_email' => 'bizcat@org.com',
            'primary_tel' => '0711000005',
            'org_address' => 'Nairobi',
            'deployment_profile' => 'small_shop',
            'enabled_modules' => ['sales' => true],
            'admin_username' => 'bizcat_admin',
            'admin_email' => 'bizcat@org.com',
            'admin_password' => 'password123',
            'admin_full_name' => 'Business Category Admin',
        ])->assertCreated()
            ->assertJsonPath('organization.business_category', 'other');

        $orgId = $create->json('organization.id');
        $org = Organization::query()->findOrFail($orgId);
        $settings = is_array($org->module_settings) ? $org->module_settings : [];
        $salesSettings = is_array($settings['sales'] ?? null) ? $settings['sales'] : [];
        unset($salesSettings['service_sales_enabled']);
        if ($salesSettings === []) {
            unset($settings['sales']);
        } else {
            $settings['sales'] = $salesSettings;
        }
        $org->module_settings = $settings;
        $org->save();

        $this->patchJson("/api/v1/admin/organizations/{$orgId}", [
            'enabled_modules' => ['sales' => true],
        ])->assertOk();

        $this->assertSame(
            'other',
            Organization::query()->findOrFail($orgId)->business_category,
        );

        $this->patchJson("/api/v1/admin/organizations/{$orgId}", [
            'business_category' => 'shop',
        ])->assertOk()
            ->assertJsonPath('organization.business_category', 'shop')
            ->assertJsonPath('capabilities.business_category', 'shop');

        $orgAdmin = User::where('username', 'bizcat_admin')->firstOrFail();
        Sanctum::actingAs($orgAdmin);
        $this->getJson('/api/v1/erp/capabilities')
            ->assertOk()
            ->assertJsonPath('business_category', 'shop');

        Sanctum::actingAs(User::where('username', 'superadmin')->firstOrFail());
        $this->patchJson("/api/v1/admin/organizations/{$orgId}", [
            'business_category' => 'invalid',
        ])->assertUnprocessable();
    }

    public function test_super_admin_can_read_and_update_tenant_settings_when_acting_as_organization(): void
    {
        config(['erp.allow_org_provisioning' => true]);

        $superAdmin = User::where('username', 'superadmin')->firstOrFail();
        Sanctum::actingAs($superAdmin);

        $create = $this->postJson('/api/v1/admin/organizations/provision', [
            'company_code' => 'SETORG',
            'org_name' => 'Settings Org Ltd',
            'org_email' => 'set@org.com',
            'primary_tel' => '0711000001',
            'org_address' => 'Nairobi',
            'deployment_profile' => 'small_shop',
            'enabled_modules' => ['sales' => true, 'sales.pos' => true, 'admin' => false],
            'admin_username' => 'set_admin',
            'admin_email' => 'set@org.com',
            'admin_password' => 'password123',
            'admin_full_name' => 'Set Admin',
        ])->assertCreated();

        $orgId = $create->json('organization.id');
        $this->assertSame('platform_created', Organization::query()->findOrFail($orgId)->registration_source);
        $this->getJson('/api/v1/admin/organizations')
            ->assertOk()
            ->assertJsonFragment([
                'company_code' => 'SETORG',
                'registration_source' => 'platform_created',
            ]);

        $this->getJson("/api/v1/admin/organizations/{$orgId}/settings/general")
            ->assertOk()
            ->assertJsonStructure(['general']);

        $this->patchJson("/api/v1/admin/organizations/{$orgId}/settings/general", [
            'currency' => 'USD',
            'language' => 'en',
        ])->assertOk()
            ->assertJsonPath('general.currency', 'USD');

        $org = Organization::findOrFail($orgId);
        $this->assertSame('USD', $org->module_settings['general']['currency'] ?? null);

        $this->patchJson("/api/v1/admin/organizations/{$orgId}/settings/sales", [
            'allow_credit_pay_now' => true,
        ])
            ->assertOk()
            ->assertJsonPath('sales.allow_credit_pay_now', true);

        $org->refresh();
        $this->assertTrue((bool) ($org->module_settings['sales']['allow_credit_pay_now'] ?? false));
    }

    public function test_super_admin_controls_sales_rep_catalog_visibility_and_receipt_codes_per_organization(): void
    {
        config(['erp.allow_org_provisioning' => true]);
        Sanctum::actingAs(User::where('username', 'superadmin')->firstOrFail());

        $create = $this->postJson('/api/v1/admin/organizations/provision', [
            'company_code' => 'RCPTCODE',
            'org_name' => 'Receipt Code Org',
            'org_email' => 'receipt-code@org.com',
            'primary_tel' => '0711000044',
            'org_address' => 'Nairobi',
            'deployment_profile' => 'small_shop',
            'enabled_modules' => ['sales' => true, 'sales.pos' => true],
            'admin_username' => 'receipt_code_admin',
            'admin_email' => 'receipt-code@org.com',
            'admin_password' => 'password123',
            'admin_full_name' => 'Receipt Code Admin',
        ])->assertCreated();

        $orgId = $create->json('organization.id');
        $this->getJson("/api/v1/admin/organizations/{$orgId}")
            ->assertOk()
            ->assertJsonPath('sales_platform.show_product_code_on_receipt', false)
            ->assertJsonPath('sales_platform.sales_rep_stock_only_assigned_products', false)
            ->assertJsonPath('sales_platform.as_mobile_allow_price_update', false)
            ->assertJsonPath('sales_platform.as_mobile_approvals_enabled', false)
            ->assertJsonPath('sales_platform.auto_approve_expenses', false)
            ->assertJsonPath('sales_platform.sales_rep_stock_on_behalf_enabled', null);

        $this->patchJson("/api/v1/admin/organizations/{$orgId}", [
            'sales_platform' => [
                'sales_rep_stock_enabled' => true,
                'sales_rep_stock_only_assigned_products' => true,
                'show_product_code_on_receipt' => true,
                'as_mobile_allow_price_update' => true,
                'as_mobile_approvals_enabled' => true,
                'auto_approve_expenses' => true,
                'service_sales_enabled' => true,
            ],
        ])->assertOk()
            ->assertJsonPath('sales_platform.show_product_code_on_receipt', true)
            ->assertJsonPath('sales_platform.sales_rep_stock_enabled', true)
            ->assertJsonPath('sales_platform.as_mobile_allow_price_update', true)
            ->assertJsonPath('sales_platform.as_mobile_approvals_enabled', true)
            ->assertJsonPath('sales_platform.auto_approve_expenses', true)
            ->assertJsonPath('sales_platform.sales_rep_stock_only_assigned_products', true)
            ->assertJsonPath('sales_platform.service_sales_enabled', true);

        $this->getJson("/api/v1/admin/organizations/{$orgId}")
            ->assertOk()
            ->assertJsonPath('sales_platform.service_sales_enabled', true)
            ->assertJsonPath('sales_platform.as_mobile_approvals_enabled', true);

        $this->patchJson("/api/v1/admin/organizations/{$orgId}", [
            'sales_platform' => [
                'sales_rep_stock_on_behalf_enabled' => false,
            ],
        ])->assertOk()
            ->assertJsonPath('sales_platform.sales_rep_stock_on_behalf_enabled', false);

        $org = Organization::findOrFail($orgId);
        $this->assertTrue((bool) ($org->module_settings['sales']['show_product_code_on_receipt'] ?? false));
        $this->assertTrue((bool) ($org->module_settings['sales']['sales_rep_stock_only_assigned_products'] ?? false));
        $this->assertFalse((bool) ($org->module_settings['sales']['sales_rep_stock_on_behalf_enabled'] ?? true));
        $this->assertTrue((bool) ($org->module_settings['sales']['auto_approve_expenses'] ?? false));
        $this->assertTrue((bool) ($org->module_settings['sales']['service_sales_enabled'] ?? false));
    }

    public function test_new_organization_has_tab_workspace_enabled_by_default(): void
    {
        config(['erp.allow_org_provisioning' => true]);

        $superAdmin = User::where('username', 'superadmin')->firstOrFail();
        Sanctum::actingAs($superAdmin);

        $create = $this->postJson('/api/v1/admin/organizations/provision', [
            'company_code' => 'TABDEF',
            'org_name' => 'Tab Default Org',
            'org_email' => 'tabdef@org.com',
            'primary_tel' => '0711000003',
            'org_address' => 'Nairobi',
            'deployment_profile' => 'small_shop',
            'enabled_modules' => ['sales' => true, 'admin' => true],
            'admin_username' => 'tabdef_admin',
            'admin_email' => 'tabdef@org.com',
            'admin_password' => 'password123',
            'admin_full_name' => 'Tab Default Admin',
        ])->assertCreated();

        $orgId = $create->json('organization.id');

        $this->getJson("/api/v1/admin/organizations/{$orgId}/settings/general")
            ->assertOk()
            ->assertJsonPath('general.enable_tab_workspace', true);

        $orgAdmin = User::where('username', 'tabdef_admin')->firstOrFail();
        Sanctum::actingAs($orgAdmin);

        $this->getJson('/api/v1/erp/capabilities')
            ->assertOk()
            ->assertJsonPath('platform_tab_workspace_enabled', true);
    }

    public function test_super_admin_can_disable_tab_workspace_and_tenant_cannot_override(): void
    {
        $this->withoutMiddleware([EnsureOrganizationLicenseActive::class]);
        config(['erp.allow_org_provisioning' => true]);

        $superAdmin = User::where('username', 'superadmin')->firstOrFail();
        Sanctum::actingAs($superAdmin);

        $create = $this->postJson('/api/v1/admin/organizations/provision', [
            'company_code' => 'TABORG',
            'org_name' => 'Tab Workspace Org',
            'org_email' => 'tab@org.com',
            'primary_tel' => '0711000002',
            'org_address' => 'Nairobi',
            'deployment_profile' => 'small_shop',
            'enabled_modules' => ['sales' => true, 'admin' => true],
            'admin_username' => 'tab_admin',
            'admin_email' => 'tab@org.com',
            'admin_password' => 'password123',
            'admin_full_name' => 'Tab Admin',
        ])->assertCreated();

        $orgId = $create->json('organization.id');

        $this->patchJson("/api/v1/admin/organizations/{$orgId}/settings/general", [
            'enable_tab_workspace' => false,
        ])->assertOk()
            ->assertJsonPath('general.enable_tab_workspace', false);

        $orgAdmin = User::where('username', 'tab_admin')->firstOrFail();
        Sanctum::actingAs($orgAdmin);

        $this->patchJson('/api/v1/erp/settings/general', [
            'enable_tab_workspace' => true,
        ])->assertOk();

        $org = Organization::findOrFail($orgId);
        $this->assertFalse($org->module_settings['general']['enable_tab_workspace'] ?? true);

        $this->getJson('/api/v1/erp/capabilities')
            ->assertOk()
            ->assertJsonPath('platform_tab_workspace_enabled', false);
    }

    public function test_tenant_admin_cannot_use_platform_settings_proxy(): void
    {
        $orgAdmin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($orgAdmin);

        $this->getJson('/api/v1/admin/organizations/'.$orgAdmin->organization_id.'/settings/general')
            ->assertForbidden();
    }

    public function test_tenant_org_admin_cannot_update_cart_reservation_via_inventory_settings(): void
    {
        $orgAdmin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($orgAdmin);

        $before = $orgAdmin->organization->module_settings['inventory']['reserve_stock_on_cart'] ?? true;

        $this->patchJson('/api/v1/erp/settings/inventory', [
            'reserve_stock_on_cart' => false,
            'cart_reservation_ttl_minutes' => 5,
        ])->assertOk();

        $orgAdmin->organization->refresh();
        $after = $orgAdmin->organization->module_settings['inventory']['reserve_stock_on_cart'] ?? true;

        $this->assertSame($before, $after);
    }

    public function test_super_admin_can_update_cart_reservation_via_sales_platform(): void
    {
        config(['erp.allow_org_provisioning' => true]);

        $superAdmin = User::where('username', 'superadmin')->firstOrFail();
        Sanctum::actingAs($superAdmin);

        $create = $this->postJson('/api/v1/admin/organizations/provision', [
            'company_code' => 'CARTRES',
            'org_name' => 'Cart Reservation Org',
            'org_email' => 'cart@org.com',
            'primary_tel' => '0711000099',
            'org_address' => 'Nairobi',
            'deployment_profile' => 'small_shop',
            'enabled_modules' => ['sales' => true, 'sales.pos' => true],
            'admin_username' => 'cart_admin',
            'admin_email' => 'cart@org.com',
            'admin_password' => 'password123',
            'admin_full_name' => 'Cart Admin',
        ])->assertCreated();

        $orgId = $create->json('organization.id');

        $this->patchJson("/api/v1/admin/organizations/{$orgId}", [
            'sales_platform' => [
                'reserve_stock_on_cart' => false,
                'cart_reservation_ttl_minutes' => 7,
            ],
        ])->assertOk()
            ->assertJsonPath('sales_platform.reserve_stock_on_cart', false)
            ->assertJsonPath('sales_platform.cart_reservation_ttl_minutes', 7);

        $org = Organization::findOrFail($orgId);
        $this->assertFalse($org->module_settings['inventory']['reserve_stock_on_cart']);
        $this->assertSame(7, $org->module_settings['inventory']['cart_reservation_ttl_minutes']);
    }

    public function test_super_admin_can_update_backoffice_edit_and_menu_group_toggles(): void
    {
        config(['erp.allow_org_provisioning' => true]);
        Sanctum::actingAs(User::where('username', 'superadmin')->firstOrFail());

        $create = $this->postJson('/api/v1/admin/organizations/provision', [
            'company_code' => 'BACKOFFCFG',
            'org_name' => 'Backoffice Config Org',
            'org_email' => 'backoffice-config@org.com',
            'primary_tel' => '0711000008',
            'org_address' => 'Nairobi',
            'deployment_profile' => 'wholesale_retail',
            'enabled_modules' => ['sales' => true, 'sales.backend' => true],
            'admin_username' => 'backoffice_config_admin',
            'admin_email' => 'backoffice-config@org.com',
            'admin_password' => 'password123',
            'admin_full_name' => 'Backoffice Config Admin',
        ])->assertCreated();

        $orgId = $create->json('organization.id');
        $this->patchJson("/api/v1/admin/organizations/{$orgId}", [
            'sales_platform' => [
                'enable_backoffice_order_edit' => false,
                'enable_shop_debtors' => false,
                'backoffice_sections' => [
                    'shop_debtors' => false,
                    'customers' => false,
                ],
            ],
        ])->assertOk()
            ->assertJsonPath('sales_platform.enable_backoffice_order_edit', false)
            ->assertJsonPath('sales_platform.enable_shop_debtors', false)
            ->assertJsonPath('sales_platform.backoffice_sections.shop_debtors', false)
            ->assertJsonPath('sales_platform.backoffice_sections.customers', false);

        $org = Organization::query()->findOrFail($orgId);
        $this->assertFalse($org->module_settings['sales']['enable_backoffice_order_edit']);
        $this->assertFalse($org->module_settings['sales']['enable_shop_debtors']);
        $this->assertFalse($org->module_settings['sales']['enable_credit_payment']);
        $this->assertFalse($org->module_settings['sales']['backoffice_sections']['shop_debtors']);
        $this->assertFalse($org->module_settings['sales']['backoffice_sections']['customers']);

        $this->getJson("/api/v1/admin/organizations/{$orgId}")
            ->assertOk()
            ->assertJsonPath('sales_platform.enable_backoffice_order_edit', false)
            ->assertJsonPath('sales_platform.enable_shop_debtors', false)
            ->assertJsonPath('sales_platform.backoffice_sections.shop_debtors', false)
            ->assertJsonPath('sales_platform.backoffice_sections.customers', false);
    }

    public function test_super_admin_can_persist_as_mobile_sales_platform_toggles(): void
    {
        config(['erp.allow_org_provisioning' => true]);

        Sanctum::actingAs(User::where('username', 'superadmin')->firstOrFail());

        $create = $this->postJson('/api/v1/admin/organizations/provision', [
            'company_code' => 'ASMOBIMG',
            'org_name' => 'AS Mobile Images Org',
            'org_email' => 'asmobimg@org.com',
            'primary_tel' => '0711000088',
            'org_address' => 'Nairobi',
            'deployment_profile' => 'wholesale_retail',
            'enabled_modules' => ['sales' => true, 'sales.backend' => true, 'sales.mobile' => true],
            'admin_username' => 'asmobimg_admin',
            'admin_email' => 'asmobimg@org.com',
            'admin_password' => 'password123',
            'admin_full_name' => 'AS Mobile Admin',
        ])->assertCreated();
        $orgId = (int) $create->json('organization.id');
        $this->getJson("/api/v1/admin/organizations/{$orgId}")
            ->assertOk()
            ->assertJsonPath('sales_platform.as_mobile_legacy_pos_mode', false)
            ->assertJsonPath('sales_platform.as_mobile_show_order_items_by_line', true)
            ->assertJsonPath('sales_platform.as_mobile_allow_org_switch', false)
            ->assertJsonPath('sales_platform.as_mobile_new_order_pending', false)
            ->assertJsonPath('sales_platform.allow_debtors_overpayment', false);
        $this->getJson('/api/v1/auth/organization-preview?company_code=ASMOBIMG')
            ->assertOk()
            ->assertJsonPath('as_mobile_allow_org_switch', false);

        $this->patchJson("/api/v1/admin/organizations/{$orgId}", [
            'sales_platform' => [
                'enable_mobile_orders' => true,
                'as_mobile_home_cards' => [
                    'products' => false,
                    'reports' => false,
                    'returns' => false,
                    'debtors' => false,
                    'intermediaries' => false,
                    'my_intermediary_sales' => false,
                ],
                'as_mobile_auto_generate_product_code' => false,
                'as_mobile_new_order_pending' => true,
                'as_mobile_legacy_pos_mode' => true,
                'as_mobile_show_order_items_by_line' => false,
                'as_mobile_allow_org_switch' => true,
                'as_mobile_show_images' => true,
                'require_product_images' => true,
                'as_mobile_post_login_screen' => 'operations_dashboard',
                'allow_debtors_overpayment' => true,
            ],
        ])->assertOk()
            ->assertJsonPath('sales_platform.enable_mobile_orders', true)
            ->assertJsonPath('sales_platform.as_mobile_home_cards.products', false)
            ->assertJsonPath('sales_platform.as_mobile_home_cards.reports', false)
            ->assertJsonPath('sales_platform.as_mobile_home_cards.returns', false)
            ->assertJsonPath('sales_platform.as_mobile_home_cards.debtors', false)
            ->assertJsonPath('sales_platform.as_mobile_home_cards.intermediaries', false)
            ->assertJsonPath('sales_platform.as_mobile_home_cards.my_intermediary_sales', false)
            ->assertJsonPath('sales_platform.as_mobile_auto_generate_product_code', false)
            ->assertJsonPath('sales_platform.as_mobile_new_order_pending', true)
            ->assertJsonPath('sales_platform.as_mobile_legacy_pos_mode', true)
            ->assertJsonPath('sales_platform.as_mobile_show_order_items_by_line', true)
            ->assertJsonPath('sales_platform.as_mobile_allow_org_switch', true)
            ->assertJsonPath('sales_platform.as_mobile_show_images', true)
            ->assertJsonPath('sales_platform.require_product_images', true)
            ->assertJsonPath('sales_platform.as_mobile_post_login_screen', 'operations_dashboard')
            ->assertJsonPath('sales_platform.allow_debtors_overpayment', true);

        $org = Organization::query()->findOrFail($orgId);
        $this->assertTrue((bool) ($org->module_settings['sales']['as_mobile_show_images'] ?? false));
        $this->assertTrue((bool) ($org->module_settings['sales']['allow_debtors_overpayment'] ?? false));
        $this->assertFalse((bool) ($org->module_settings['sales']['as_mobile_home_cards']['products'] ?? true));
        $this->assertFalse((bool) ($org->module_settings['sales']['as_mobile_home_cards']['reports'] ?? true));
        $this->assertFalse((bool) ($org->module_settings['sales']['as_mobile_home_cards']['returns'] ?? true));
        $this->assertFalse((bool) ($org->module_settings['sales']['as_mobile_home_cards']['debtors'] ?? true));
        $this->assertFalse((bool) ($org->module_settings['sales']['as_mobile_home_cards']['intermediaries'] ?? true));
        $this->assertFalse((bool) ($org->module_settings['sales']['as_mobile_home_cards']['my_intermediary_sales'] ?? true));
        $this->assertFalse((bool) ($org->module_settings['sales']['as_mobile_auto_generate_product_code'] ?? true));
        $this->assertTrue((bool) ($org->module_settings['sales']['as_mobile_legacy_pos_mode'] ?? false));
        $this->assertTrue((bool) ($org->module_settings['sales']['as_mobile_show_order_items_by_line'] ?? false));
        $this->assertTrue((bool) ($org->module_settings['sales']['as_mobile_allow_org_switch'] ?? false));
        $this->assertTrue((bool) ($org->module_settings['sales']['require_product_images'] ?? false));
        $this->assertSame(
            'operations_dashboard',
            $org->module_settings['sales']['as_mobile_post_login_screen'] ?? null,
        );

        Sanctum::actingAs(
            User::query()
                ->where('organization_id', $orgId)
                ->where('username', 'asmobimg_admin')
                ->firstOrFail(),
        );
        $this->getJson('/api/v1/erp/capabilities')
            ->assertOk()
            ->assertJsonPath('as_mobile_auto_generate_product_code', false)
            ->assertJsonPath('module_settings.sales.as_mobile_legacy_pos_mode', true)
            ->assertJsonPath('module_settings.sales.as_mobile_show_order_items_by_line', true);

        Sanctum::actingAs(User::where('username', 'superadmin')->firstOrFail());
        $this->patchJson("/api/v1/admin/organizations/{$orgId}", [
            'sales_platform' => [
                'as_mobile_show_images' => false,
                'as_mobile_legacy_pos_mode' => false,
                'as_mobile_show_order_items_by_line' => true,
                'as_mobile_allow_org_switch' => false,
                'require_product_images' => false,
                'as_mobile_post_login_screen' => 'module_home',
            ],
        ])->assertOk()
            ->assertJsonPath('sales_platform.as_mobile_show_images', false)
            ->assertJsonPath('sales_platform.as_mobile_legacy_pos_mode', false)
            ->assertJsonPath('sales_platform.as_mobile_show_order_items_by_line', true)
            ->assertJsonPath('sales_platform.as_mobile_allow_org_switch', false)
            ->assertJsonPath('sales_platform.require_product_images', false)
            ->assertJsonPath('sales_platform.as_mobile_post_login_screen', 'module_home');
        $this->getJson('/api/v1/auth/organization-preview?company_code=ASMOBIMG')
            ->assertOk()
            ->assertJsonPath('as_mobile_allow_org_switch', false);
    }

    public function test_switching_setup_type_with_apply_defaults_resets_applications_and_operational_defaults(): void
    {
        config(['erp.allow_org_provisioning' => true]);

        Sanctum::actingAs(User::where('username', 'superadmin')->firstOrFail());

        $create = $this->postJson('/api/v1/admin/organizations/provision', [
            'company_code' => 'SETUPSW',
            'org_name' => 'Setup switch organization',
            'org_email' => 'setupsw@org.com',
            'primary_tel' => '0711000004',
            'org_address' => 'Nairobi',
            'deployment_profile' => 'small_shop',
            'admin_username' => 'setupsw_admin',
            'admin_email' => 'setupsw_admin@org.com',
            'admin_password' => 'password123',
            'admin_full_name' => 'Setup Switch Admin',
        ])->assertCreated();

        $orgId = (int) $create->json('organization.id');
        $org = Organization::query()->findOrFail($orgId);
        $settings = $org->module_settings;
        $settings['sales']['orders_list_default_days'] = 7;
        $org->forceFill(['module_settings' => $settings])->save();

        $response = $this->patchJson("/api/v1/admin/organizations/{$orgId}", [
            'deployment_profile' => 'distribution',
            'apply_setup_defaults' => true,
        ])->assertOk()
            ->assertJsonPath('organization.deployment_profile', 'distribution')
            ->assertJsonPath('sales_platform.orders_list_default_days', 30);

        $this->assertSame(
            ['booked', 'pending', 'unpaid', 'pending_payment', 'paid', 'processed', 'delivered', 'completed'],
            array_column($response->json('sales_platform.order_workflow.steps'), 'status'),
        );

        $org->refresh();
        $this->assertTrue((bool) ($org->enabled_modules['distribution'] ?? false));
        $this->assertSame(30, $org->module_settings['sales']['orders_list_default_days']);
    }

    public function test_switching_setup_type_preserves_org_application_customizations_by_default(): void
    {
        config(['erp.allow_org_provisioning' => true]);

        Sanctum::actingAs(User::where('username', 'superadmin')->firstOrFail());

        $create = $this->postJson('/api/v1/admin/organizations/provision', [
            'company_code' => 'SETUPKEEP',
            'org_name' => 'Setup keep organization',
            'org_email' => 'setupkeep@org.com',
            'primary_tel' => '0711000005',
            'org_address' => 'Nairobi',
            'deployment_profile' => 'small_shop',
            'applications' => [
                'pos' => false,
                'backoffice' => true,
                'distribution' => false,
                'accounting' => true,
                'hr' => false,
                'admin' => true,
            ],
            'admin_username' => 'setupkeep_admin',
            'admin_email' => 'setupkeep_admin@org.com',
            'admin_password' => 'password123',
            'admin_full_name' => 'Setup Keep Admin',
        ])->assertCreated();

        $orgId = (int) $create->json('organization.id');
        $org = Organization::query()->findOrFail($orgId);
        $this->assertTrue((bool) ($org->enabled_modules['accounting'] ?? false));
        $this->assertFalse((bool) ($org->enabled_modules['distribution'] ?? false));

        $this->patchJson("/api/v1/admin/organizations/{$orgId}", [
            'deployment_profile' => 'distribution',
        ])->assertOk()
            ->assertJsonPath('organization.deployment_profile', 'distribution');

        $org->refresh();
        $this->assertTrue((bool) ($org->enabled_modules['accounting'] ?? false));
        $this->assertFalse((bool) ($org->enabled_modules['distribution'] ?? false));
    }

    public function test_platform_admin_can_enable_application_beyond_setup_type_baseline(): void
    {
        config(['erp.allow_org_provisioning' => true]);

        Sanctum::actingAs(User::where('username', 'superadmin')->firstOrFail());

        $create = $this->postJson('/api/v1/admin/organizations/provision', [
            'company_code' => 'CUSTAPP',
            'org_name' => 'Custom apps organization',
            'org_email' => 'custapp@org.com',
            'primary_tel' => '0711000006',
            'org_address' => 'Nairobi',
            'deployment_profile' => 'small_shop',
            'applications' => [
                'pos' => false,
                'backoffice' => true,
                'distribution' => false,
                'accounting' => false,
                'hr' => false,
                'admin' => true,
            ],
            'admin_username' => 'custapp_admin',
            'admin_email' => 'custapp_admin@org.com',
            'admin_password' => 'password123',
            'admin_full_name' => 'Custom Apps Admin',
        ])->assertCreated();

        $orgId = (int) $create->json('organization.id');

        $this->patchJson("/api/v1/admin/organizations/{$orgId}", [
            'applications' => [
                'pos' => false,
                'backoffice' => true,
                'distribution' => false,
                'accounting' => true,
                'hr' => true,
                'admin' => true,
            ],
        ])->assertOk();

        $org = Organization::query()->findOrFail($orgId);
        $this->assertTrue((bool) ($org->enabled_modules['accounting'] ?? false));
        $this->assertTrue((bool) ($org->enabled_modules['hr_payroll'] ?? false));

        $gate = app(CapabilityGate::class)->forOrganization($org);
        $this->assertTrue($gate->enabled('accounting'));
        $this->assertTrue($gate->enabled('hr_payroll'));
        $this->assertTrue($gate->enabled('sales.backend'));
    }

    public function test_super_admin_can_configure_order_action_status_gates(): void
    {
        config(['erp.allow_org_provisioning' => true]);

        $superAdmin = User::where('username', 'superadmin')->firstOrFail();
        Sanctum::actingAs($superAdmin);

        $create = $this->postJson('/api/v1/admin/organizations/provision', [
            'company_code' => 'ACTGATE',
            'org_name' => 'Action Gates Org',
            'org_email' => 'gates@org.com',
            'primary_tel' => '0711000088',
            'org_address' => 'Nairobi',
            'deployment_profile' => 'small_shop',
            'enabled_modules' => ['sales' => true],
            'admin_username' => 'gates_admin',
            'admin_email' => 'gates@org.com',
            'admin_password' => 'password123',
            'admin_full_name' => 'Gates Admin',
        ])->assertCreated();

        $orgId = (int) $create->json('organization.id');
        $versionBefore = OrganizationCache::capabilitiesVersion($orgId);

        $this->patchJson("/api/v1/admin/organizations/{$orgId}", [
            'sales_platform' => [
                'edit_order_statuses' => ['booked', 'unpaid'],
                'print_invoice_statuses' => ['paid', 'completed'],
                'collect_payment_statuses' => ['unpaid'],
                'cancel_order_statuses' => ['unpaid', 'booked'],
                'customer_return_statuses' => ['completed', 'delivered'],
            ],
        ])->assertOk()
            ->assertJsonPath('sales_platform.edit_order_statuses', ['booked', 'unpaid'])
            ->assertJsonPath('sales_platform.print_invoice_statuses', ['paid', 'completed'])
            ->assertJsonPath('sales_platform.collect_payment_statuses', ['unpaid'])
            ->assertJsonPath('sales_platform.cancel_order_statuses', ['unpaid', 'booked'])
            ->assertJsonPath('sales_platform.customer_return_statuses', ['completed', 'delivered']);

        $org = Organization::findOrFail($orgId);
        $this->assertSame(['booked', 'unpaid'], $org->module_settings['sales']['edit_order_statuses']);
        $this->assertSame(['paid', 'completed'], $org->module_settings['sales']['print_invoice_statuses']);
        $this->assertSame(['unpaid'], $org->module_settings['sales']['collect_payment_statuses']);
        $this->assertSame(['unpaid', 'booked'], $org->module_settings['sales']['cancel_order_statuses']);
        $this->assertSame(['completed', 'delivered'], $org->module_settings['sales']['customer_return_statuses']);

        $versionAfter = OrganizationCache::capabilitiesVersion($orgId);
        $this->assertNotSame($versionBefore, $versionAfter);

        $workflow = OrderWorkflowService::forGate(
            (new CapabilityGate($org))->forOrganization($org)
        );
        $this->assertSame(['booked', 'unpaid'], $workflow->editOrderStatuses());
        $this->assertSame(['paid', 'completed'], $workflow->printInvoiceStatuses());
        $this->assertSame(['unpaid'], $workflow->collectPaymentStatuses());
        $this->assertTrue($workflow->isEditableLineStatus('unpaid'));
        $this->assertFalse($workflow->isEditableLineStatus('pending'));
        $this->assertTrue($workflow->isPrintInvoiceStatus('paid'));
        $this->assertFalse($workflow->isPrintInvoiceStatus('unpaid'));
        $this->assertTrue($workflow->isCollectPaymentStatus('unpaid'));
        $this->assertFalse($workflow->isCollectPaymentStatus('delivered'));
        $this->assertTrue($workflow->isCancellableStatus('unpaid'));
        $this->assertFalse($workflow->isCancellableStatus('processed'));
        $this->assertTrue($workflow->isCustomerReturnStatus('completed'));
        $this->assertFalse($workflow->isCustomerReturnStatus('paid'));
    }

    public function test_order_action_status_gates_reject_empty_edit_list(): void
    {
        config(['erp.allow_org_provisioning' => true]);

        $superAdmin = User::where('username', 'superadmin')->firstOrFail();
        Sanctum::actingAs($superAdmin);

        $create = $this->postJson('/api/v1/admin/organizations/provision', [
            'company_code' => 'ACTBAD',
            'org_name' => 'Action Gates Bad Org',
            'org_email' => 'badgates@org.com',
            'primary_tel' => '0711000077',
            'org_address' => 'Nairobi',
            'deployment_profile' => 'small_shop',
            'enabled_modules' => ['sales' => true],
            'admin_username' => 'badgates_admin',
            'admin_email' => 'badgates@org.com',
            'admin_password' => 'password123',
            'admin_full_name' => 'Bad Gates Admin',
        ])->assertCreated();

        $orgId = $create->json('organization.id');

        $this->patchJson("/api/v1/admin/organizations/{$orgId}", [
            'sales_platform' => [
                'edit_order_statuses' => [],
            ],
        ])->assertStatus(422);
    }

    public function test_tenant_org_admin_can_use_erp_module_settings_routes(): void
    {
        $orgAdmin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($orgAdmin);

        $this->getJson('/api/v1/erp/settings/sales')->assertOk();
        $this->getJson('/api/v1/erp/settings/general')->assertOk();
    }

    public function test_organization_index_includes_administration_enabled_flag(): void
    {
        config(['erp.allow_org_provisioning' => true]);

        $superAdmin = User::where('username', 'superadmin')->firstOrFail();
        Sanctum::actingAs($superAdmin);

        $response = $this->getJson('/api/v1/admin/organizations')->assertOk();

        $demo = collect($response->json('data'))->firstWhere('company_code', 'DEMO');
        $this->assertNotNull($demo);
        $this->assertArrayHasKey('administration_enabled', $demo);
    }

    public function test_super_admin_can_list_organizations_when_provisioning_disabled(): void
    {
        config(['erp.allow_org_provisioning' => false]);

        $superAdmin = User::where('username', 'superadmin')->firstOrFail();
        Sanctum::actingAs($superAdmin);

        $this->getJson('/api/v1/admin/organizations')->assertOk();
    }
}
