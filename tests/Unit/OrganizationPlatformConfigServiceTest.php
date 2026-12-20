<?php

namespace Tests\Unit;

use App\Models\Organization;
use App\Services\Erp\SetupProfileMenuService;
use App\Services\OrganizationPlatformConfigService;
use Tests\TestCase;

class OrganizationPlatformConfigServiceTest extends TestCase
{
    public function test_lpo_price_mode_is_available_in_platform_settings_and_defaults_to_inclusive(): void
    {
        $service = app(OrganizationPlatformConfigService::class);
        $this->assertTrue($service->defaultSalesPlatformConfig()['lpo_cost_price_includes_vat']);
        $this->assertContains('lpo_cost_price_includes_vat', $service->platformControlledSalesKeys());

        $org = new Organization([
            'module_settings' => [
                'procurement' => ['lpo_cost_price_includes_vat' => false],
            ],
        ]);
        $this->assertFalse(
            $service->salesPlatformConfigForOrganization($org)['lpo_cost_price_includes_vat'],
        );
    }

    public function test_sales_platform_config_returns_stock_deduct_on_as_channel_map(): void
    {
        $org = new Organization([
            'enabled_modules' => ['sales.pos' => true],
            'module_settings' => [
                'sales' => [
                    'show_checkout_on_create_order' => true,
                    'stock_deduct_on' => [
                        'pos' => 'order_created',
                        'mobile' => 'order_completed',
                        'backend' => 'order_completed',
                    ],
                    'require_as_mobile_till_float' => true,
                    'orders_list_default_days' => 7,
                    'orders_list_sort' => '-order_num',
                ],
                'finance' => [],
                'ai' => [],
                'admin' => ['allow_duplicate_product_names' => true],
                'inventory' => [],
            ],
        ]);

        $config = app(OrganizationPlatformConfigService::class)->salesPlatformConfigForOrganization($org);

        $this->assertIsArray($config['stock_deduct_on']);
        $this->assertSame('order_created', $config['stock_deduct_on']['pos']);
        $this->assertSame('order_completed', $config['stock_deduct_on']['mobile']);
        $this->assertSame('order_completed', $config['stock_deduct_on']['backend']);
        $this->assertTrue($config['require_as_mobile_till_float']);
        $this->assertTrue($config['allow_duplicate_product_names']);
        $this->assertSame(7, $config['orders_list_default_days']);
        $this->assertTrue($config['enable_shop_debtors']);
        $this->assertSame(30, $config['shop_debtors_default_days']);
        $this->assertSame(30, $config['orders_list_search_days']);
        $this->assertSame('-order_num', $config['orders_list_sort']);
        $this->assertTrue($config['order_cancellation_enabled']);
        $this->assertFalse($config['serialized_inventory_enabled']);
    }

    public function test_sales_platform_config_respects_explicit_shop_debtors_disable(): void
    {
        $org = new Organization([
            'enabled_modules' => ['sales.pos' => true],
            'module_settings' => [
                'sales' => ['enable_shop_debtors' => false],
            ],
        ]);

        $config = app(OrganizationPlatformConfigService::class)->salesPlatformConfigForOrganization($org);

        $this->assertFalse($config['enable_shop_debtors']);
    }

    public function test_default_sales_platform_config_varies_by_deployment_profile(): void
    {
        $service = app(OrganizationPlatformConfigService::class);

        $wholesale = $service->defaultSalesPlatformConfig('wholesale_retail');
        $this->assertFalse($wholesale['service_sales_enabled']);
        $this->assertFalse($wholesale['casual_earnings_enabled']);
        $this->assertFalse($wholesale['as_mobile_approvals_enabled']);
        $this->assertContains('as_mobile_approvals_enabled', $service->platformControlledSalesKeys());
        $this->assertContains('service_sales_enabled', $service->platformControlledSalesKeys());
        $this->assertContains('casual_earnings_enabled', $service->platformControlledSalesKeys());
        $this->assertFalse($wholesale['as_mobile_new_order_pending']);
        $this->assertContains('as_mobile_new_order_pending', $service->platformControlledSalesKeys());
        $this->assertSame(14, $wholesale['orders_list_default_days']);
        $this->assertSame(30, $wholesale['shop_debtors_default_days']);
        $this->assertSame(30, $wholesale['orders_list_search_days']);
        $this->assertSame('order_completed', $wholesale['stock_deduct_on']['mobile']);
        $this->assertSame('order_completed', $wholesale['stock_deduct_on']['backend']);

        $distribution = $service->defaultSalesPlatformConfig('distribution');
        $this->assertSame(30, $distribution['orders_list_default_days']);
        $this->assertSame(30, $distribution['shop_debtors_default_days']);
        $this->assertSame(60, $distribution['orders_list_search_days']);
        $this->assertSame('order_completed', $distribution['stock_deduct_on']['mobile']);
        $this->assertSame('order_completed', $distribution['stock_deduct_on']['backend']);

        $this->assertSame(
            ['booked', 'unpaid', 'pending_payment', 'paid', 'completed'],
            array_column($service->defaultSalesPlatformConfig('small_shop')['order_workflow']['steps'], 'status'),
        );
        $this->assertSame(
            ['booked', 'unpaid', 'pending_payment', 'paid', 'completed'],
            array_column($service->defaultSalesPlatformConfig('supermarket')['order_workflow']['steps'], 'status'),
        );
        $this->assertSame(
            ['booked', 'pending', 'unpaid', 'pending_payment', 'paid', 'processed', 'delivered', 'completed'],
            array_column($wholesale['order_workflow']['steps'], 'status'),
        );
        $this->assertSame(
            ['booked', 'pending', 'unpaid', 'pending_payment', 'paid', 'processed', 'delivered', 'completed'],
            array_column($distribution['order_workflow']['steps'], 'status'),
        );
    }

    public function test_sales_platform_config_reads_service_sales_from_organization_capability(): void
    {
        $org = new Organization([
            'enabled_modules' => ['sales.pos' => true],
            'module_settings' => [
                'sales' => ['service_sales_enabled' => true],
            ],
        ]);

        $config = app(OrganizationPlatformConfigService::class)->salesPlatformConfigForOrganization($org);

        $this->assertTrue($config['service_sales_enabled']);
        $this->assertTrue($config['casual_earnings_enabled']);

        $org->module_settings = [
            'sales' => [
                'service_sales_enabled' => true,
                'casual_earnings_enabled' => false,
            ],
        ];
        $config = app(OrganizationPlatformConfigService::class)->salesPlatformConfigForOrganization($org);
        $this->assertFalse($config['casual_earnings_enabled']);
    }

    public function test_org_manager_sales_payload_cannot_change_service_sales(): void
    {
        $filtered = app(OrganizationPlatformConfigService::class)
            ->filterOrgManagerSalesPayload(['service_sales_enabled' => true]);

        $this->assertArrayNotHasKey('service_sales_enabled', $filtered);
    }

    public function test_setup_profile_sales_defaults_override_provisioning_configuration(): void
    {
        $this->mock(SetupProfileMenuService::class, function ($mock) {
            $mock->shouldReceive('applicationsForProfile')
                ->once()
                ->with('small_shop')
                ->andReturn([
                    'pos' => true,
                    'backoffice' => true,
                    'distribution' => false,
                    'accounting' => false,
                    'hr' => false,
                ]);
            $mock->shouldReceive('forProfile')
                ->once()
                ->with('small_shop')
                ->andReturn([
                    'backoffice' => \App\Services\Erp\BackofficeSections::DEFAULTS,
                    'hr' => \App\Services\Erp\SetupProfileMenuService::defaultGroup(
                        \App\Services\Erp\SetupProfileMenuService::HR_KEYS,
                    ),
                    'accounting' => \App\Services\Erp\SetupProfileMenuService::defaultGroup(
                        \App\Services\Erp\SetupProfileMenuService::ACCOUNTING_KEYS,
                    ),
                    'sidebar_features' => ['/products' => false],
                    'limit_sidebar_features' => true,
                ]);
            $mock->shouldReceive('salesPlatformSettingsForProfile')
                ->once()
                ->with('small_shop')
                ->andReturn([
                    'order_workflow' => [
                        'steps' => [
                            ['status' => 'booked', 'label' => 'Received', 'enabled' => true],
                            ['status' => 'completed', 'label' => 'Done', 'enabled' => true],
                        ],
                    ],
                    'orders_list_default_days' => 21,
                    'stock_deduct_on' => [
                        'pos' => 'order_completed',
                        'mobile' => 'order_completed',
                        'backend' => 'order_completed',
                    ],
                ]);
        });

        $config = app(OrganizationPlatformConfigService::class)
            ->defaultSalesPlatformConfig('small_shop');

        $this->assertSame(
            ['booked', 'completed'],
            array_column($config['order_workflow']['steps'], 'status'),
        );
        $this->assertSame('Received', $config['order_workflow']['steps'][0]['label']);
        $this->assertSame(21, $config['orders_list_default_days']);
        $this->assertSame('order_completed', $config['stock_deduct_on']['pos']);
        $this->assertSame(
            \App\Services\Erp\BackofficeSections::DEFAULTS,
            $config['backoffice_sections'],
        );
        $this->assertFalse($config['hr_sections']['hr_payroll']);
        $this->assertFalse($config['accounting_sections']['accounting']);
        $this->assertSame(['/products' => false], $config['sidebar_features']);
        $this->assertTrue($config['limit_sidebar_features']);
    }

    public function test_setup_profile_payroll_defaults_override_platform_defaults(): void
    {
        $this->mock(SetupProfileMenuService::class, function ($mock) {
            $mock->shouldReceive('payrollPlatformSettingsForProfile')
                ->once()
                ->with('small_shop')
                ->andReturn([
                    'payroll_month_days_basis' => 'fixed_30',
                    'shif_minimum_monthly' => 2500,
                ]);
        });

        $config = app(OrganizationPlatformConfigService::class)
            ->defaultPayrollPlatformConfig('small_shop');

        $this->assertSame('fixed_30', $config['payroll_month_days_basis']);
        $this->assertSame(2500.0, $config['shif_minimum_monthly']);
    }

    public function test_default_sales_platform_includes_order_action_status_gates(): void
    {
        $config = app(OrganizationPlatformConfigService::class)->defaultSalesPlatformConfig('small_shop');

        $this->assertSame(['booked', 'editable'], $config['edit_order_statuses']);
        $this->assertNull($config['print_invoice_statuses']);
        $this->assertSame(['unpaid', 'pending_payment'], $config['collect_payment_statuses']);
        $this->assertTrue($config['order_cancellation_enabled']);
        $this->assertSame(
            ['booked', 'unpaid', 'pending_payment', 'paid', 'completed'],
            $config['cancel_order_statuses'],
        );
        $this->assertSame(
            ['paid', 'completed'],
            $config['customer_return_statuses'],
        );
        $this->assertSame(
            [
                'cash' => true,
                'mpesa' => true,
                'equity' => false,
                'kcb' => false,
                'other_bank' => false,
                'cheque' => false,
                'extra' => false,
            ],
            $config['hotel_pos_payment_methods'],
        );
    }

    public function test_serialized_inventory_is_disabled_by_default_and_platform_controlled(): void
    {
        $service = app(OrganizationPlatformConfigService::class);

        $this->assertFalse($service->defaultSalesPlatformConfig()['serialized_inventory_enabled']);
        $this->assertContains('serialized_inventory_enabled', $service->platformControlledSalesKeys());
    }

    public function test_sales_rep_assigned_product_visibility_is_disabled_by_default_and_platform_controlled(): void
    {
        $service = app(OrganizationPlatformConfigService::class);

        $this->assertFalse($service->defaultSalesPlatformConfig()['sales_rep_stock_only_assigned_products']);
        $this->assertContains(
            'sales_rep_stock_only_assigned_products',
            $service->platformControlledSalesKeys(),
        );
    }

    public function test_rep_on_behalf_sales_uses_automatic_default_and_is_platform_controlled(): void
    {
        $service = app(OrganizationPlatformConfigService::class);

        $this->assertNull($service->defaultSalesPlatformConfig()['sales_rep_stock_on_behalf_enabled']);
        $this->assertContains(
            'sales_rep_stock_on_behalf_enabled',
            $service->platformControlledSalesKeys(),
        );
    }

    public function test_sales_platform_config_reads_custom_action_status_lists(): void
    {
        $org = new Organization([
            'enabled_modules' => ['sales' => true],
            'module_settings' => [
                'sales' => [
                    'edit_order_statuses' => ['booked', 'unpaid'],
                    'print_invoice_statuses' => ['paid', 'completed'],
                    'collect_payment_statuses' => ['unpaid'],
                ],
            ],
        ]);

        $config = app(OrganizationPlatformConfigService::class)->salesPlatformConfigForOrganization($org);

        $this->assertSame(['booked', 'unpaid'], $config['edit_order_statuses']);
        $this->assertSame(['paid', 'completed'], $config['print_invoice_statuses']);
        $this->assertSame(['unpaid'], $config['collect_payment_statuses']);
    }

    public function test_normalize_action_statuses_fall_back_and_allow_empty_print(): void
    {
        $service = app(OrganizationPlatformConfigService::class);

        $this->assertSame(
            ['booked', 'pending', 'editable'],
            $service->normalizeRequiredActionStatuses([], ['booked', 'pending', 'editable']),
        );
        $this->assertSame(
            ['unpaid'],
            $service->normalizeRequiredActionStatuses(['unpaid', 'bogus', 'unpaid'], ['unpaid', 'pending_payment']),
        );
        $this->assertNull($service->normalizeOptionalActionStatuses(null));
        $this->assertNull($service->normalizeOptionalActionStatuses([]));
        $this->assertSame(['paid'], $service->normalizeOptionalActionStatuses(['paid', 'unknown']));
    }

    public function test_sales_platform_config_exposes_pos_ui_layouts(): void
    {
        $org = new Organization([
            'enabled_modules' => ['sales.pos' => true],
            'module_settings' => [
                'sales' => array_merge(
                    config('erp.module_settings_defaults.sales'),
                    [
                        'external_pos_layout' => 'classic',
                        'backoffice_order_edit_layout' => 'classic',
                    ],
                ),
            ],
        ]);

        $config = app(OrganizationPlatformConfigService::class)->salesPlatformConfigForOrganization($org);

        $this->assertSame('classic', $config['external_pos_layout']);
        $this->assertSame('classic', $config['backoffice_order_edit_layout']);
    }

    public function test_sales_platform_config_reads_pos_combine_identical_lines_false(): void
    {
        $service = app(OrganizationPlatformConfigService::class);

        $this->assertTrue($service->defaultSalesPlatformConfig()['pos_combine_identical_lines']);
        $this->assertContains('pos_combine_identical_lines', $service->platformControlledSalesKeys());
        $this->assertContains('receipt_show_all_payment_methods', $service->platformControlledSalesKeys());

        $org = new Organization([
            'enabled_modules' => ['sales.pos' => true],
            'module_settings' => [
                'sales' => array_merge(
                    config('erp.module_settings_defaults.sales'),
                    [
                        'pos_combine_identical_lines' => false,
                        'receipt_show_all_payment_methods' => false,
                    ],
                ),
            ],
        ]);

        $config = $service->salesPlatformConfigForOrganization($org);

        $this->assertFalse($config['pos_combine_identical_lines']);
        $this->assertFalse($config['receipt_show_all_payment_methods']);
    }

    public function test_org_manager_can_change_print_rows_without_changing_platform_payment_rows(): void
    {
        $payload = app(OrganizationPlatformConfigService::class)->filterOrgManagerSalesPayload([
            'receipt_print_show_all_payment_methods' => false,
            'show_receipt_payment_section' => false,
            'receipt_show_all_payment_methods' => false,
        ]);

        $this->assertSame(
            [
                'receipt_print_show_all_payment_methods' => false,
                'show_receipt_payment_section' => false,
            ],
            $payload,
        );
    }

    public function test_sales_platform_config_exposes_pos_touch_search_keypad_default_on(): void
    {
        $service = app(OrganizationPlatformConfigService::class);

        $this->assertTrue($service->defaultSalesPlatformConfig()['pos_touch_search_keypad']);
        $this->assertContains('pos_touch_search_keypad', $service->platformControlledSalesKeys());

        $defaultOrg = new Organization([
            'enabled_modules' => ['sales.pos' => true],
            'module_settings' => [
                'sales' => config('erp.module_settings_defaults.sales'),
            ],
        ]);
        $this->assertTrue(
            $service->salesPlatformConfigForOrganization($defaultOrg)['pos_touch_search_keypad'],
        );

        $offOrg = new Organization([
            'enabled_modules' => ['sales.pos' => true],
            'module_settings' => [
                'sales' => array_merge(
                    config('erp.module_settings_defaults.sales'),
                    ['pos_touch_search_keypad' => false],
                ),
            ],
        ]);
        $this->assertFalse(
            $service->salesPlatformConfigForOrganization($offOrg)['pos_touch_search_keypad'],
        );
    }
}
