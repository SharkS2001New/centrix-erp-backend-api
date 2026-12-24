<?php

namespace Tests\Feature;

use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class TenantOrganizationSettingsTest extends TestCase
{
    use RefreshesErpDatabase;

    public function test_org_admin_can_read_and_update_self_service_settings(): void
    {
        $orgAdmin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($orgAdmin);

        $this->getJson('/api/v1/erp/settings/general')
            ->assertOk()
            ->assertJsonStructure(['general']);

        $this->patchJson('/api/v1/erp/settings/general', [
            'language' => 'sw',
            'document_footer_text' => 'Thank you for your business.',
        ])
            ->assertOk()
            ->assertJsonPath('general.language', 'sw');

        $this->patchJson('/api/v1/erp/settings/general', [
            'decimal_places' => 0,
        ])
            ->assertOk()
            ->assertJsonPath('general.decimal_places', 0);

        $org = \App\Models\Organization::findOrFail($orgAdmin->organization_id);
        $this->assertSame(0, $org->module_settings['general']['decimal_places'] ?? null);

        $this->getJson('/api/v1/erp/settings/notifications')->assertOk();
        $this->getJson('/api/v1/erp/settings/security')->assertOk();
        $this->getJson('/api/v1/erp/settings/ai')->assertOk();
    }

    public function test_org_admin_can_enable_collecting_small_payments(): void
    {
        $orgAdmin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($orgAdmin);

        $this->patchJson('/api/v1/erp/settings/sales', [
            'allow_credit_pay_now' => true,
        ])
            ->assertOk()
            ->assertJsonPath('sales.allow_credit_pay_now', true);

        $org = \App\Models\Organization::findOrFail($orgAdmin->organization_id);
        $this->assertTrue((bool) ($org->module_settings['sales']['allow_credit_pay_now'] ?? false));

        $this->getJson('/api/v1/erp/settings/sales')
            ->assertOk()
            ->assertJsonPath('sales.allow_credit_pay_now', true);
    }

    public function test_invoice_receipt_title_is_hidden_by_default_and_can_be_enabled(): void
    {
        $orgAdmin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($orgAdmin);

        $this->getJson('/api/v1/erp/settings/sales')
            ->assertOk()
            ->assertJsonPath('sales.show_invoice_receipt_title', false);

        $this->patchJson('/api/v1/erp/settings/sales', [
            'show_invoice_receipt_title' => true,
        ])
            ->assertOk()
            ->assertJsonPath('sales.show_invoice_receipt_title', true);

        $this->getJson('/api/v1/erp/settings/sales')
            ->assertOk()
            ->assertJsonPath('sales.show_invoice_receipt_title', true);
    }

    public function test_invoice_vat_visibility_and_receipt_title_alignment_can_be_saved(): void
    {
        $orgAdmin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($orgAdmin);

        $this->getJson('/api/v1/erp/settings/sales')
            ->assertOk()
            ->assertJsonPath('sales.receipt_title_alignment', 'center')
            ->assertJsonPath('sales.show_invoice_vat_details', true);

        $this->patchJson('/api/v1/erp/settings/sales', [
            'receipt_title_alignment' => 'right',
            'show_invoice_vat_details' => false,
        ])
            ->assertOk()
            ->assertJsonPath('sales.receipt_title_alignment', 'right')
            ->assertJsonPath('sales.show_invoice_vat_details', false);

        $this->getJson('/api/v1/erp/settings/sales')
            ->assertOk()
            ->assertJsonPath('sales.receipt_title_alignment', 'right')
            ->assertJsonPath('sales.show_invoice_vat_details', false);

        $this->patchJson('/api/v1/erp/settings/sales', [
            'enable_vat' => false,
        ])
            ->assertOk()
            ->assertJsonPath('sales.enable_vat', false);

        $this->getJson('/api/v1/erp/capabilities')
            ->assertOk()
            ->assertJsonPath('module_settings.sales.enable_vat', false)
            ->assertJsonPath('module_settings.sales.show_invoice_vat_details', false);
    }

    public function test_customer_phone_checkout_setting_persists_and_requires_customer_name(): void
    {
        $orgAdmin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($orgAdmin);

        $this->patchJson('/api/v1/erp/settings/sales', [
            'enable_checkout_customer_name' => true,
            'enable_checkout_customer_phone' => true,
        ])
            ->assertOk()
            ->assertJsonPath('sales.enable_checkout_customer_name', true)
            ->assertJsonPath('sales.enable_checkout_customer_phone', true);

        $this->getJson('/api/v1/erp/settings/sales')
            ->assertOk()
            ->assertJsonPath('sales.enable_checkout_customer_phone', true);

        $this->patchJson('/api/v1/erp/settings/sales', [
            'enable_checkout_customer_name' => false,
            'enable_checkout_customer_phone' => true,
        ])
            ->assertOk()
            ->assertJsonPath('sales.enable_checkout_customer_name', false)
            ->assertJsonPath('sales.enable_checkout_customer_phone', false);
    }

    public function test_org_admin_can_update_print_typography_settings(): void
    {
        $orgAdmin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($orgAdmin);

        $this->patchJson('/api/v1/erp/settings/general', [
            'print_font_family' => 'arial',
            'print_font_scale' => 'large',
        ])
            ->assertOk()
            ->assertJsonPath('general.print_font_family', 'arial')
            ->assertJsonPath('general.print_font_scale', 'large');

        $this->patchJson('/api/v1/erp/settings/general', [
            'print_font_scale' => 'custom',
            'print_font_size_px' => 13,
        ])
            ->assertOk()
            ->assertJsonPath('general.print_font_scale', 'custom')
            ->assertJsonPath('general.print_font_size_px', 13);

        $this->patchJson('/api/v1/erp/settings/general', [
            'print_font_receipt_family' => 'courier',
            'print_font_receipt_scale' => 'large',
            'print_font_invoice_family' => 'palatino',
            'print_font_invoice_scale' => 'compact',
        ])
            ->assertOk()
            ->assertJsonPath('general.print_font_receipt_family', 'courier')
            ->assertJsonPath('general.print_font_receipt_scale', 'large')
            ->assertJsonPath('general.print_font_invoice_family', 'palatino')
            ->assertJsonPath('general.print_font_invoice_scale', 'compact');
    }

    public function test_org_admin_can_save_a4_invoice_print_footer(): void
    {
        $orgAdmin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($orgAdmin);

        $footer = json_encode([
            ['text' => 'You were served by: {username}', 'align' => 'left', 'bold' => false, 'italic' => false, 'size' => 'md'],
            ['text' => 'Please Confirm Your Goods', 'align' => 'center', 'bold' => true, 'italic' => false, 'size' => 'md'],
        ], JSON_THROW_ON_ERROR);

        $this->patchJson('/api/v1/erp/settings/general', [
            'print_footer_a4_invoice' => $footer,
        ])
            ->assertOk()
            ->assertJsonPath('general.print_footer_a4_invoice', $footer);

        $this->getJson('/api/v1/erp/settings/general')
            ->assertOk()
            ->assertJsonPath('general.print_footer_a4_invoice', $footer);
    }

    public function test_parallel_printout_settings_updates_do_not_clobber_general_footer(): void
    {
        $orgAdmin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($orgAdmin);

        $footer = json_encode([
            ['text' => 'You were served by: {username}', 'align' => 'left', 'bold' => false, 'italic' => false, 'size' => 'md'],
        ], JSON_THROW_ON_ERROR);

        $this->patchJson('/api/v1/erp/settings/general', [
            'print_footer_a4_invoice' => $footer,
        ])->assertOk();

        $beforeSales = $this->getJson('/api/v1/erp/settings/sales')->assertOk()->json('sales');

        $this->patchJson('/api/v1/erp/settings/sales', [
            'show_branch_on_receipt' => ! ($beforeSales['show_branch_on_receipt'] ?? true),
            'invoice_valid_days' => 14,
        ])->assertOk();

        $this->getJson('/api/v1/erp/settings/general')
            ->assertOk()
            ->assertJsonPath('general.print_footer_a4_invoice', $footer);
    }

    public function test_org_admin_can_access_module_settings_routes(): void
    {
        $orgAdmin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($orgAdmin);

        $this->getJson('/api/v1/erp/settings/sales')->assertOk();
        $this->getJson('/api/v1/erp/settings/inventory')->assertOk();
        $this->getJson('/api/v1/erp/settings/procurement')->assertOk();
        $this->getJson('/api/v1/erp/settings/finance')->assertOk();
        $this->getJson('/api/v1/erp/settings/hr')->assertOk();
    }

    public function test_org_admin_can_enable_retail_package_selling_from_inventory_settings(): void
    {
        $orgAdmin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($orgAdmin);

        $this->patchJson('/api/v1/erp/settings/inventory', [
            'allow_sell_from_shop' => true,
            'allow_sell_from_store' => false,
            'enable_retail_pricing' => true,
            'enable_retail_package_selling' => true,
        ])->assertOk()
            ->assertJsonPath('inventory.enable_retail_package_selling', true);

        $org = \App\Models\Organization::findOrFail($orgAdmin->organization_id);
        $this->assertTrue((bool) ($org->module_settings['sales']['enable_retail_package_selling'] ?? false));

        $this->getJson('/api/v1/erp/settings/inventory')
            ->assertOk()
            ->assertJsonPath('inventory.enable_retail_package_selling', true);

        $this->patchJson('/api/v1/erp/settings/inventory', [
            'allow_sell_from_shop' => true,
            'allow_sell_from_store' => false,
            'enable_retail_pricing' => false,
            'enable_retail_package_selling' => true,
        ])->assertOk()
            ->assertJsonPath('inventory.enable_retail_package_selling', false);
    }

    public function test_sell_by_amount_can_be_enabled_independently_of_retail_and_service_sales(): void
    {
        $orgAdmin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($orgAdmin);
        $org = \App\Models\Organization::findOrFail($orgAdmin->organization_id);
        $settings = $org->module_settings ?? [];
        $settings['sales']['enable_retail_pricing'] = false;
        $settings['sales']['enable_sell_by_amount'] = false;
        $settings['sales']['service_sales_enabled'] = false;
        $org->update(['module_settings' => $settings]);

        $this->patchJson('/api/v1/erp/settings/inventory', [
            'enable_retail_pricing' => true,
        ])->assertOk()
            ->assertJsonPath('inventory.enable_sell_by_amount', true);

        $this->patchJson('/api/v1/erp/settings/inventory', [
            'enable_sell_by_amount' => false,
        ])->assertOk()
            ->assertJsonPath('inventory.enable_sell_by_amount', false);

        $this->patchJson('/api/v1/erp/settings/inventory', [
            'enable_retail_pricing' => false,
            'enable_sell_by_amount' => true,
        ])->assertOk()
            ->assertJsonPath('inventory.enable_retail_pricing', false)
            ->assertJsonPath('inventory.enable_sell_by_amount', true);

        $org->refresh();
        $settings = $org->module_settings ?? [];
        $settings['sales']['service_sales_enabled'] = true;
        $org->update(['module_settings' => $settings]);

        $this->patchJson('/api/v1/erp/settings/inventory', [
            'enable_sell_by_amount' => true,
        ])->assertOk()
            ->assertJsonPath('inventory.enable_sell_by_amount', true);

        $this->getJson('/api/v1/erp/settings/inventory')
            ->assertOk()
            ->assertJsonPath('inventory.enable_retail_pricing', false)
            ->assertJsonPath('inventory.enable_sell_by_amount', true);
    }

    public function test_shop_only_stock_settings_align_receiving_and_sales_defaults_to_shop(): void
    {
        $orgAdmin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($orgAdmin);

        $this->patchJson('/api/v1/erp/settings/inventory', [
            'allow_sell_from_shop' => true,
            'allow_sell_from_store' => false,
            'default_receive_location' => 'store',
            'default_pos_sale_location' => 'store',
            'default_distribution_sale_location' => 'store',
        ])->assertOk()
            ->assertJsonPath('inventory.default_receive_location', 'shop')
            ->assertJsonPath('inventory.default_pos_sale_location', 'shop')
            ->assertJsonPath('inventory.default_distribution_sale_location', 'shop');

        $org = \App\Models\Organization::findOrFail($orgAdmin->organization_id);
        $this->assertSame('shop', $org->module_settings['inventory']['default_receive_location']);
        $this->assertSame('shop', $org->module_settings['inventory']['default_pos_sale_location']);
        $this->assertSame('shop', $org->module_settings['inventory']['default_distribution_sale_location']);

        $this->getJson('/api/v1/erp/settings/procurement')
            ->assertOk()
            ->assertJsonPath('procurement.default_receive_location', 'shop');
    }

    public function test_org_admin_can_enable_store_stock_without_changing_sales_source_settings(): void
    {
        $orgAdmin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($orgAdmin);

        $this->getJson('/api/v1/erp/settings/inventory')
            ->assertOk()
            ->assertJsonMissingPath('inventory.enable_store_stock');

        $this->patchJson('/api/v1/erp/settings/inventory', [
            'enable_store_stock' => true,
            'default_receive_location' => 'store',
        ])->assertOk()
            ->assertJsonPath('inventory.enable_store_stock', true)
            ->assertJsonPath('inventory.default_receive_location', 'store');

        $org = \App\Models\Organization::findOrFail($orgAdmin->organization_id);
        $this->assertTrue((bool) $org->module_settings['sales']['enable_store_stock']);
        $this->assertTrue((bool) $org->module_settings['sales']['allow_sell_from_shop']);
        $this->assertFalse((bool) $org->module_settings['sales']['allow_sell_from_store']);

        $this->patchJson('/api/v1/erp/settings/inventory', [
            'enable_store_stock' => false,
        ])->assertOk()
            ->assertJsonPath('inventory.enable_store_stock', false)
            ->assertJsonPath('inventory.default_receive_location', 'shop');

        $this->patchJson('/api/v1/erp/settings/inventory', [
            'enable_store_stock' => false,
            'allow_sell_from_shop' => false,
            'allow_sell_from_store' => true,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('enable_store_stock');
    }

    public function test_org_admin_cannot_change_platform_controlled_sales_keys(): void
    {
        $orgAdmin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($orgAdmin);

        $before = $this->getJson('/api/v1/erp/settings/sales')->assertOk()->json('sales');

        $this->patchJson('/api/v1/erp/settings/sales', [
            'show_checkout_on_create_order' => ! ($before['show_checkout_on_create_order'] ?? true),
            'enable_mobile_orders' => false,
            'show_product_code_on_receipt' => ! ($before['show_product_code_on_receipt'] ?? false),
            'as_mobile_allow_price_update' => ! ($before['as_mobile_allow_price_update'] ?? false),
            'service_sales_enabled' => ! ($before['service_sales_enabled'] ?? false),
            'stock_deduct_on' => 'trip_load',
            'require_pos_till_float' => true,
            'allow_discounts' => ! ($before['allow_discounts'] ?? false),
        ])->assertOk();

        $after = $this->getJson('/api/v1/erp/settings/sales')->assertOk()->json('sales');

        $this->assertSame((bool) ($before['show_checkout_on_create_order'] ?? true), (bool) $after['show_checkout_on_create_order']);
        $this->assertSame((bool) ($before['enable_mobile_orders'] ?? true), (bool) $after['enable_mobile_orders']);
        $this->assertSame((bool) ($before['show_product_code_on_receipt'] ?? false), (bool) $after['show_product_code_on_receipt']);
        $this->assertSame((bool) ($before['as_mobile_allow_price_update'] ?? false), (bool) $after['as_mobile_allow_price_update']);
        $this->assertSame((bool) ($before['service_sales_enabled'] ?? false), (bool) ($after['service_sales_enabled'] ?? false));
        $this->assertSame($before['stock_deduct_on'] ?? 'order_completed', $after['stock_deduct_on']);
        $this->assertSame((bool) ($before['require_pos_till_float'] ?? false), (bool) $after['require_pos_till_float']);
        $this->assertNotSame((bool) ($before['allow_discounts'] ?? false), (bool) $after['allow_discounts']);
    }

    public function test_org_admin_cannot_change_platform_controlled_finance_keys(): void
    {
        $orgAdmin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($orgAdmin);

        $before = $this->getJson('/api/v1/erp/settings/finance')->assertOk()->json('finance');

        $this->patchJson('/api/v1/erp/settings/finance', [
            'enable_mpesa_stk' => false,
            'enable_kra_integration' => false,
            'accounting_mode' => $before['accounting_mode'] ?? 'native',
        ])->assertOk();

        $after = $this->getJson('/api/v1/erp/settings/finance')->assertOk()->json('finance');

        $this->assertSame((bool) ($before['enable_mpesa_stk'] ?? true), (bool) ($after['enable_mpesa_stk'] ?? true));
        $this->assertSame((bool) ($before['enable_kra_integration'] ?? true), (bool) ($after['enable_kra_integration'] ?? true));
    }

    public function test_finance_settings_expose_shop_kra_pin_to_org_admin(): void
    {
        $orgAdmin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($orgAdmin);

        $org = \App\Models\Organization::findOrFail($orgAdmin->organization_id);
        $settings = $org->module_settings ?? [];
        $settings['finance'] = array_merge($settings['finance'] ?? [], [
            'enable_kra_integration' => true,
            'enable_kra_device' => true,
            'kra_pin_number' => 'P052177271G',
        ]);
        $org->update(['module_settings' => $settings]);

        $this->getJson('/api/v1/erp/settings/finance')
            ->assertOk()
            ->assertJsonPath('finance.kra_pin_number', 'P052177271G');

        $this->getJson('/api/v1/erp/capabilities')
            ->assertOk()
            ->assertJsonPath('module_settings.finance.kra_pin_number', '********');
    }

    public function test_org_admin_can_save_finance_settings_when_platform_mpesa_stk_disabled(): void
    {
        $orgAdmin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($orgAdmin);

        $org = \App\Models\Organization::findOrFail($orgAdmin->organization_id);
        $settings = $org->module_settings ?? [];
        $settings['finance'] = array_merge($settings['finance'] ?? [], [
            'enable_mpesa_stk' => false,
            'enable_kra_integration' => true,
            'enable_kra_device' => true,
            'kra_device_ip' => '192.168.1.50:8010',
            'kra_serial_number' => 'DEJA02220240050',
            'kra_pin_number' => 'P052177271G',
            'default_submit_kra' => false,
        ]);
        $org->update(['module_settings' => $settings]);

        $this->patchJson('/api/v1/erp/settings/finance', [
            'enable_kra_device' => true,
            'kra_device_ip' => '192.168.1.50:8010',
            'kra_serial_number' => 'DEJA02220240050',
            'kra_pin_number' => 'P052177271G',
            'default_submit_kra' => true,
            'mpesa' => [
                'enable_stk_push' => true,
                'env' => 'sandbox',
                'consumer_key' => 'ignored-key',
                'shortcode' => '600000',
            ],
        ])
            ->assertOk()
            ->assertJsonPath('finance.default_submit_kra', true)
            ->assertJsonPath('finance.kra_pin_number', 'P052177271G');

        $org->refresh();
        $this->assertTrue((bool) ($org->module_settings['finance']['default_submit_kra'] ?? false));
        $this->assertSame('P052177271G', $org->module_settings['finance']['kra_pin_number'] ?? null);
        $this->assertNotSame('ignored-key', $org->module_settings['finance']['mpesa']['consumer_key'] ?? null);
    }

    public function test_cashier_cannot_access_organization_settings(): void
    {
        $cashier = User::where('username', 'cashier')->firstOrFail();
        Sanctum::actingAs($cashier);

        $this->getJson('/api/v1/erp/settings/sales')->assertForbidden();
        $this->getJson('/api/v1/erp/settings/general')->assertForbidden();
    }
}
