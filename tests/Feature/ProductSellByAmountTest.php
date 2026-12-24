<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\CurrentStock;
use App\Models\Organization;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Uom;
use App\Models\User;
use App\Services\Sales\MobileSalesService;
use App\Services\Sales\ServiceSaleExpenseService;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class ProductSellByAmountTest extends TestCase
{
    use RefreshesErpDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::where('username', 'admin')->firstOrFail();
        $organization = Organization::query()->findOrFail($user->organization_id);
        $settings = $organization->module_settings ?? [];
        $settings['sales'] = array_merge($settings['sales'] ?? [], [
            'enable_retail_pricing' => true,
            'enable_sell_by_amount' => true,
        ]);
        $organization->update(['module_settings' => $settings]);
    }

    public function test_liquid_retail_product_can_enable_sell_by_amount(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);
        $uom = $this->createLiquidUom($user);
        $code = 'AMOUNT-'.uniqid();

        $response = $this->postJson('/api/v1/products', [
            'product_code' => $code,
            'product_name' => 'Refill perfume',
            'subcategory_id' => 1,
            'unit_id' => $uom->id,
            'unit_price' => 5000,
            'vat_id' => 1,
            'sell_on_retail' => true,
            'sell_by_amount' => true,
            'sell_by_amount_quantity' => 3,
            'sell_by_amount_price' => 100,
        ])->assertCreated();

        $response->assertJsonPath('sell_by_amount', true);
        $response->assertJsonPath('sell_by_amount_quantity', '3.0000');
        $response->assertJsonPath('sell_by_amount_price', '100.00');
        $response->assertJsonPath('manage_stock', false);
        $response->assertJsonPath('unit_price', null);
        $this->getJson('/api/v1/products?fields=lean')
            ->assertOk()
            ->assertJsonFragment([
                'product_code' => $code,
                'sell_by_amount_quantity' => '3.0000',
                'sell_by_amount_price' => '100.00',
                'manage_stock' => false,
            ]);
        $this->assertDatabaseHas('products', [
            'product_code' => $code,
            'sell_by_amount' => true,
            'sell_by_amount_quantity' => 3,
            'sell_by_amount_price' => 100,
            'manage_stock' => false,
            'unit_price' => null,
            'last_selling_price' => null,
        ]);
    }

    public function test_area_amount_sales_derive_stock_quantity_from_minimum_dimensions(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);
        $uom = Uom::query()->create([
            'conversion_factor' => 10000,
            'full_name' => 'Square metre',
            'measure_name' => 'm²',
            'small_packaging_label' => 'cm²',
            'uom_type' => 'area',
            'organization_id' => $user->organization_id,
            'created_by' => $user->id,
        ]);
        $code = 'AREA-AMOUNT-'.uniqid();

        $response = $this->postJson('/api/v1/products', [
            'product_code' => $code,
            'product_name' => 'Cut paper',
            'subcategory_id' => 1,
            'unit_id' => $uom->id,
            'vat_id' => 1,
            'sell_by_amount' => true,
            'sell_by_amount_measurement' => 'area',
            'sell_by_amount_width' => 4,
            'sell_by_amount_height' => 4,
            'sell_by_amount_dimension_unit' => 'cm',
            'sell_by_amount_price' => 200,
        ])->assertCreated();

        $response->assertJsonPath('sell_by_amount_measurement', 'area');
        $response->assertJsonPath('sell_by_amount_width', '4.0000');
        $response->assertJsonPath('sell_by_amount_height', '4.0000');
        $response->assertJsonPath('sell_by_amount_quantity', '16.0000');
        $this->assertDatabaseHas('products', [
            'product_code' => $code,
            'sell_by_amount_quantity' => 16,
            'sell_by_amount_measurement' => 'area',
        ]);
    }

    public function test_organization_can_disable_sell_by_amount_product_configuration(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);
        $organization = Organization::query()->findOrFail($user->organization_id);
        $settings = $organization->module_settings ?? [];
        $settings['sales'] = array_merge($settings['sales'] ?? [], [
            'enable_retail_pricing' => true,
            'enable_sell_by_amount' => false,
        ]);
        $organization->update(['module_settings' => $settings]);

        $uom = $this->createLiquidUom($user);
        $this->postJson('/api/v1/products', [
            'product_code' => 'AMOUNT-DISABLED-'.uniqid(),
            'product_name' => 'Refill perfume',
            'subcategory_id' => 1,
            'unit_id' => $uom->id,
            'unit_price' => 5000,
            'vat_id' => 1,
            'sell_by_amount' => true,
            'sell_by_amount_quantity' => 3,
            'sell_by_amount_price' => 100,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('sell_by_amount');
    }

    public function test_amount_product_can_enable_stock_management(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);
        $uom = $this->createLiquidUom($user);

        $response = $this->postJson('/api/v1/products', [
            'product_code' => 'AMOUNT-STOCK-'.uniqid(),
            'product_name' => 'Tracked refill perfume',
            'subcategory_id' => 1,
            'unit_id' => $uom->id,
            'unit_price' => null,
            'vat_id' => 1,
            'sell_on_retail' => true,
            'sell_by_amount' => true,
            'sell_by_amount_quantity' => 3,
            'sell_by_amount_price' => 100,
            'manage_stock' => true,
        ])->assertCreated();

        $response->assertJsonPath('manage_stock', true);
        $code = $response->json('product_code');
        $this->assertDatabaseHas('products', [
            'product_code' => $code,
            'manage_stock' => true,
        ]);

        $this->putJson("/api/v1/products/{$code}", ['manage_stock' => false])
            ->assertOk()
            ->assertJsonPath('manage_stock', false);
    }

    public function test_regular_products_keep_stock_management_enabled(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);
        $uom = $this->createLiquidUom($user);

        $response = $this->postJson('/api/v1/products', [
            'product_code' => 'REGULAR-STOCK-'.uniqid(),
            'product_name' => 'Regular perfume',
            'subcategory_id' => 1,
            'unit_id' => $uom->id,
            'unit_price' => 500,
            'vat_id' => 1,
            'manage_stock' => false,
        ])->assertCreated()
            ->assertJsonPath('manage_stock', true);

        $this->assertDatabaseHas('products', [
            'product_code' => $response->json('product_code'),
            'manage_stock' => true,
        ]);
    }

    public function test_amount_sales_allow_non_liquid_uoms(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/products', [
            'product_code' => 'AMOUNT-KG-'.uniqid(),
            'product_name' => 'Retail flour',
            'subcategory_id' => 1,
            'unit_id' => 1,
            'unit_price' => 5000,
            'vat_id' => 1,
            'sell_on_retail' => true,
            'sell_by_amount' => true,
            'sell_by_amount_quantity' => 3,
            'sell_by_amount_price' => 100,
        ])->assertCreated()
            ->assertJsonPath('sell_by_amount', true)
            ->assertJsonPath('unit_price', null);
    }

    public function test_service_products_are_non_stock_managed_and_keep_material_components(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);
        $organization = Organization::query()->findOrFail($user->organization_id);
        $enabledModules = is_array($organization->enabled_modules)
            ? $organization->enabled_modules
            : [];
        $enabledModules['service_sales'] = true;
        $organization->update(['enabled_modules' => $enabledModules]);
        $this->setServiceSalesEnabled($organization, true);
        $uom = $this->createLiquidUom($user);
        $materialCode = 'SERVICE-MATERIAL-'.uniqid();
        $serviceCode = 'SERVICE-'.uniqid();

        $this->postJson('/api/v1/products', [
            'product_code' => 'INVALID-SERVICE-'.uniqid(),
            'product_name' => 'Invalid service',
            'subcategory_id' => 1,
            'unit_id' => $uom->id,
            'unit_price' => 12000,
            'vat_id' => 1,
            'sell_on_retail' => true,
            'sell_by_amount' => true,
            'sell_by_amount_quantity' => 1,
            'sell_by_amount_price' => 100,
            'is_service' => true,
            'branch_id' => $user->branch_id,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['sell_on_retail', 'sell_by_amount']);

        $this->postJson('/api/v1/products', [
            'product_code' => $materialCode,
            'product_name' => 'Service glue',
            'subcategory_id' => 1,
            'unit_id' => $uom->id,
            'unit_price' => 20,
            'vat_id' => 1,
            'manage_stock' => true,
            'branch_id' => $user->branch_id,
        ])->assertCreated();

        $this->postJson('/api/v1/products', [
            'product_code' => $serviceCode,
            'product_name' => 'Car wrap service',
            'subcategory_id' => 1,
            'unit_id' => $uom->id,
            'unit_price' => 12000,
            'vat_id' => 1,
            'manage_stock' => true,
            'track_batch_expiry' => true,
            'last_cost_price' => 8000,
            'product_weight' => 2,
            'discount_type' => 'fixed',
            'discount_value' => 250,
            'is_service' => true,
            'service_components' => [
                ['product_code' => $materialCode, 'quantity' => 0.5],
            ],
            'branch_id' => $user->branch_id,
        ])->assertCreated()
            ->assertJsonPath('is_service', true)
            ->assertJsonPath('manage_stock', false)
            ->assertJsonPath('track_batch_expiry', false)
            ->assertJsonPath('last_cost_price', null)
            ->assertJsonPath('product_weight', null)
            ->assertJsonPath('discount_value', '0.00')
            ->assertJsonPath('service_components.0.product_code', $materialCode)
            ->assertJsonPath('service_components.0.quantity', '0.5000');

        $this->assertDatabaseHas('product_service_components', [
            'organization_id' => $user->organization_id,
            'service_product_code' => $serviceCode,
            'component_product_code' => $materialCode,
            'quantity' => 0.5,
        ]);
    }

    public function test_service_expense_setting_round_trips_in_product_catalog(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);
        $organization = Organization::query()->findOrFail($user->organization_id);
        $enabledModules = is_array($organization->enabled_modules)
            ? $organization->enabled_modules
            : [];
        $enabledModules['service_sales'] = true;
        $organization->update(['enabled_modules' => $enabledModules]);
        $this->setServiceSalesEnabled($organization, true);
        $uom = $this->createLiquidUom($user);
        $enabledCode = 'SERVICE-EXPENSE-'.uniqid();
        $defaultCode = 'SERVICE-NO-EXPENSE-'.uniqid();

        $this->postJson('/api/v1/products', [
            'product_code' => $enabledCode,
            'product_name' => 'Spa treatment',
            'subcategory_id' => 1,
            'unit_id' => $uom->id,
            'unit_price' => 100,
            'vat_id' => 1,
            'is_service' => true,
            'uses_expenses' => true,
            'branch_id' => $user->branch_id,
        ])->assertCreated()
            ->assertJsonPath('uses_expenses', true);

        $this->postJson('/api/v1/products', [
            'product_code' => $defaultCode,
            'product_name' => 'Basic service',
            'subcategory_id' => 1,
            'unit_id' => $uom->id,
            'unit_price' => 100,
            'vat_id' => 1,
            'is_service' => true,
            'branch_id' => $user->branch_id,
        ])->assertCreated()
            ->assertJsonPath('uses_expenses', false);

        $this->getJson('/api/v1/products?fields=lean')
            ->assertOk()
            ->assertJsonFragment([
                'product_code' => $enabledCode,
                'uses_expenses' => true,
            ])
            ->assertJsonFragment([
                'product_code' => $defaultCode,
                'uses_expenses' => false,
            ]);

        $this->putJson("/api/v1/products/{$enabledCode}", [
            'uses_expenses' => false,
        ])->assertOk()
            ->assertJsonPath('uses_expenses', false);

        $this->assertDatabaseHas('products', [
            'product_code' => $enabledCode,
            'uses_expenses' => false,
        ]);
    }

    public function test_service_expense_journal_version_starts_at_one_without_existing_journals(): void
    {
        $service = app(ServiceSaleExpenseService::class);
        $method = new \ReflectionMethod($service, 'nextJournalVersion');

        $this->assertSame(1, $method->invoke($service, 1, 999999));
    }

    public function test_services_require_a_positive_minimum_price_and_cannot_have_opening_stock(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);
        $organization = Organization::query()->findOrFail($user->organization_id);
        $this->setServiceSalesEnabled($organization, true);
        $uom = $this->createLiquidUom($user);

        $this->postJson('/api/v1/products', [
            'product_code' => 'SERVICE-ZERO-'.uniqid(),
            'product_name' => 'Free service',
            'subcategory_id' => 1,
            'unit_id' => $uom->id,
            'unit_price' => 0,
            'vat_id' => 1,
            'is_service' => true,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('unit_price');

        $this->postJson('/api/v1/products', [
            'product_code' => 'SERVICE-STOCK-'.uniqid(),
            'product_name' => 'Service with stock',
            'subcategory_id' => 1,
            'unit_id' => $uom->id,
            'unit_price' => 100,
            'vat_id' => 1,
            'is_service' => true,
            'opening_stock' => [
                'branch_id' => $user->branch_id,
                'shop_quantity' => 1,
                'store_quantity' => 0,
            ],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('opening_stock');
    }

    public function test_platform_can_enable_service_sales_for_an_organization(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        $organization = Organization::query()->findOrFail($user->organization_id);
        $settings = is_array($organization->module_settings) ? $organization->module_settings : [];
        $sales = is_array($settings['sales'] ?? null) ? $settings['sales'] : [];
        $sales['service_sales_enabled'] = false;
        $settings['sales'] = $sales;
        $organization->update(['module_settings' => $settings]);

        $platformConfig = app(\App\Services\OrganizationPlatformConfigService::class);
        $this->assertFalse($platformConfig->salesPlatformConfigForOrganization($organization)['service_sales_enabled']);

        $platformConfig->applySalesPlatformConfig($organization, ['service_sales_enabled' => true]);

        $this->assertTrue(
            $platformConfig->salesPlatformConfigForOrganization($organization)['service_sales_enabled'],
        );
    }

    public function test_service_products_cannot_be_registered_when_platform_setting_is_disabled(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);
        $organization = Organization::query()->findOrFail($user->organization_id);
        $enabledModules = is_array($organization->enabled_modules)
            ? $organization->enabled_modules
            : [];
        $enabledModules['service_sales'] = true;
        $organization->update(['enabled_modules' => $enabledModules]);
        $this->setServiceSalesEnabled($organization, false);
        $uom = $this->createLiquidUom($user);

        $this->postJson('/api/v1/products', [
            'product_code' => 'DISABLED-SERVICE-'.uniqid(),
            'product_name' => 'Disabled service',
            'subcategory_id' => 1,
            'unit_id' => $uom->id,
            'unit_price' => 1200,
            'vat_id' => 1,
            'is_service' => true,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('is_service');
    }

    public function test_service_product_setup_cannot_be_updated_after_platform_setting_is_disabled(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);
        $organization = Organization::query()->findOrFail($user->organization_id);
        $this->setServiceSalesEnabled($organization, true);
        $uom = $this->createLiquidUom($user);
        $serviceCode = 'DISABLED-UPDATE-SERVICE-'.uniqid();

        $this->postJson('/api/v1/products', [
            'product_code' => $serviceCode,
            'product_name' => 'Existing service',
            'subcategory_id' => 1,
            'unit_id' => $uom->id,
            'unit_price' => 1200,
            'vat_id' => 1,
            'is_service' => true,
        ])->assertCreated();

        $this->putJson("/api/v1/products/{$serviceCode}", [
            'unit_price' => 0,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('unit_price');

        $this->setServiceSalesEnabled($organization, false);

        $this->putJson("/api/v1/products/{$serviceCode}", [
            'service_components' => [],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('is_service');
    }

    public function test_amount_sales_allow_a_liquid_base_unit_without_packaging(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);
        $uom = Uom::query()->create([
            'conversion_factor' => 1,
            'full_name' => 'Millilitre',
            'measure_name' => 'ml',
            'small_packaging_label' => 'ml',
            'uom_type' => 'liquid',
            'organization_id' => $user->organization_id,
            'created_by' => $user->id,
        ]);

        $this->postJson('/api/v1/products', [
            'product_code' => 'AMOUNT-BASE-'.uniqid(),
            'product_name' => 'Refill perfume',
            'subcategory_id' => 1,
            'unit_id' => $uom->id,
            'unit_price' => null,
            'vat_id' => 1,
            'sell_on_retail' => true,
            'sell_by_amount' => true,
            'sell_by_amount_quantity' => 3,
            'sell_by_amount_price' => 100,
        ])->assertCreated()
            ->assertJsonPath('unit_price', null);
    }

    public function test_products_without_amount_sales_still_require_a_selling_price(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);
        $uom = $this->createLiquidUom($user);

        $this->postJson('/api/v1/products', [
            'product_code' => 'NO-PRICE-'.uniqid(),
            'product_name' => 'Regular perfume',
            'subcategory_id' => 1,
            'unit_id' => $uom->id,
            'unit_price' => null,
            'vat_id' => 1,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('unit_price');
    }

    public function test_amount_only_product_can_be_created_sold_and_filtered_without_retail_flag(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);
        $uom = $this->createLiquidUom($user);
        $code = 'AMOUNT-ONLY-'.uniqid();

        $this->postJson('/api/v1/products', [
            'product_code' => $code,
            'product_name' => 'Amount-only perfume',
            'subcategory_id' => 1,
            'unit_id' => $uom->id,
            'unit_price' => null,
            'vat_id' => 1,
            'sell_on_retail' => false,
            'sell_by_amount' => true,
            'sell_by_amount_quantity' => 3,
            'sell_by_amount_price' => 100,
            'branch_id' => $user->branch_id,
            'manage_stock' => true,
        ])->assertCreated()
            ->assertJsonPath('sell_on_retail', false)
            ->assertJsonPath('sell_by_amount', true)
            ->assertJsonPath('manage_stock', true);

        $this->putJson("/api/v1/products/{$code}", [
            'sell_on_retail' => false,
            'sell_by_amount' => true,
            'sell_by_amount_quantity' => 3,
            'sell_by_amount_price' => 100,
        ])->assertOk()
            ->assertJsonPath('sell_on_retail', false)
            ->assertJsonPath('sell_by_amount', true);

        $this->getJson('/api/v1/products?pricing=retail&fields=lean')
            ->assertOk()
            ->assertJsonFragment(['product_code' => $code]);
        $this->getJson('/api/v1/products?pricing=wholesale&fields=lean')
            ->assertOk()
            ->assertJsonMissing(['product_code' => $code]);

        $organization = Organization::query()->findOrFail($user->organization_id);
        $settings = $organization->module_settings ?? [];
        $settings['sales']['retail_shop_wholesale_store_stock'] = true;
        $organization->update(['module_settings' => $settings]);
        CurrentStock::query()->updateOrCreate(
            [
                'product_code' => $code,
                'branch_id' => $user->branch_id,
            ],
            ['shop_quantity' => 10, 'store_quantity' => 0],
        );

        $cart = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $user->branch_id,
        ])->assertCreated()->json();

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
            'product_code' => $code,
            'quantity' => 3,
            'on_wholesale_retail' => true,
        ])->assertCreated()
            ->assertJsonPath('lines.0.amount', 100);

        $sale = $this->postJson("/api/v1/sales/carts/{$cart['id']}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
        ])->assertCreated()
            ->assertJsonPath('items.0.amount', 100)
            ->json();

        $this->assertDatabaseHas('sale_items', [
            'sale_id' => $sale['id'],
            'product_code' => $code,
            'on_wholesale_retail' => 1,
            'amount' => 100,
        ]);
        $this->assertDatabaseHas('current_stock', [
            'product_code' => $code,
            'branch_id' => $user->branch_id,
            'shop_quantity' => 7,
            'store_quantity' => 0,
        ]);
    }

    public function test_service_cart_lines_store_configured_and_ad_hoc_actual_material_usage(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);
        $organization = Organization::query()->findOrFail($user->organization_id);
        $enabledModules = is_array($organization->enabled_modules)
            ? $organization->enabled_modules
            : [];
        $enabledModules['service_sales'] = true;
        $organization->update(['enabled_modules' => $enabledModules]);
        $this->setServiceSalesEnabled($organization, true);
        $uom = $this->createLiquidUom($user);
        $materialCode = 'SERVICE-MATERIAL-'.uniqid();
        $otherCode = 'OTHER-MATERIAL-'.uniqid();
        $serviceCode = 'SERVICE-'.uniqid();

        foreach ([$materialCode, $otherCode] as $code) {
            $this->postJson('/api/v1/products', [
                'product_code' => $code,
                'product_name' => $code,
                'subcategory_id' => 1,
                'unit_id' => $uom->id,
                'unit_price' => 20,
                'vat_id' => 1,
                'manage_stock' => true,
                'branch_id' => $user->branch_id,
            ])->assertCreated();
        }

        $this->postJson('/api/v1/products', [
            'product_code' => $serviceCode,
            'product_name' => 'Car wrap service',
            'subcategory_id' => 1,
            'unit_id' => $uom->id,
            'unit_price' => 12000,
            'vat_id' => 1,
            'is_service' => true,
            'service_components' => [
                ['product_code' => $materialCode, 'quantity' => 0.5],
            ],
            'branch_id' => $user->branch_id,
        ])->assertCreated();

        $cart = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $user->branch_id,
        ])->assertCreated()->json();

        $line = [
            'product_code' => $serviceCode,
            'quantity' => 1,
            'service_components_used' => [
                ['product_code' => $materialCode, 'quantity' => 0.25],
            ],
            'service_expenses' => [
                ['description' => 'Nail polish', 'amount' => 25.50],
            ],
        ];
        $this->postJson("/api/v1/sales/carts/{$cart['id']}/lines", $line)
            ->assertCreated()
            ->assertJsonPath('lines.0.service_components_used.0.product_code', $materialCode)
            ->assertJsonPath('lines.0.service_components_used.0.quantity', 0.25)
            ->assertJsonPath('lines.0.service_expenses.0.amount', 25.5);

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
            ...$line,
            'service_components_used' => [],
        ])->assertCreated()
            ->assertJsonCount(2, 'lines')
            ->assertJsonPath('lines.1.service_components_used', []);

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
            ...$line,
            'service_components_used' => [
                ['product_code' => $otherCode, 'quantity' => 1],
            ],
        ])->assertCreated()
            ->assertJsonPath('lines.2.service_components_used.0.product_code', $otherCode);

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
            ...$line,
            'service_components_used' => [
                ['product_code' => 'UNKNOWN-'.uniqid(), 'quantity' => 1],
            ],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('service_components_used');
    }

    public function test_service_laborers_are_managed_as_non_hr_records(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);
        $organization = Organization::query()->findOrFail($user->organization_id);
        $enabledModules = is_array($organization->enabled_modules)
            ? $organization->enabled_modules
            : [];
        $enabledModules['service_sales'] = true;
        $organization->update(['enabled_modules' => $enabledModules]);
        $this->setServiceSalesEnabled($organization, true);

        $laborer = $this->postJson('/api/v1/sales/service-laborers', [
            'full_name' => 'Sam Service',
            'phone' => '0712345678',
        ])->assertCreated()
            ->assertJsonPath('data.full_name', 'Sam Service')
            ->assertJsonPath('data.phone', '0712345678')
            ->json('data');

        $this->assertDatabaseHas('service_laborers', [
            'id' => $laborer['id'],
            'organization_id' => $user->organization_id,
            'full_name' => 'Sam Service',
        ]);
        $this->getJson('/api/v1/sales/service-laborers')
            ->assertOk()
            ->assertJsonPath('data.0.id', $laborer['id']);
        $this->patchJson("/api/v1/sales/service-laborers/{$laborer['id']}", [
            'full_name' => 'Sam Service Updated',
        ])->assertOk()
            ->assertJsonPath('data.full_name', 'Sam Service Updated');
        $this->deleteJson("/api/v1/sales/service-laborers/{$laborer['id']}")
            ->assertOk()
            ->assertJsonPath('data.is_active', false);
        $this->getJson('/api/v1/sales/service-laborers')
            ->assertOk()
            ->assertJsonMissing(['id' => $laborer['id']]);
        $this->getJson('/api/v1/sales/service-laborers?include_inactive=1')
            ->assertOk()
            ->assertJsonPath('data.0.is_active', false);
        $this->assertDatabaseHas('service_laborers', [
            'id' => $laborer['id'],
            'is_active' => false,
        ]);
    }

    public function test_service_laborers_can_be_assigned_to_multiple_branches_and_are_filtered_by_branch(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);
        $organization = Organization::query()->findOrFail($user->organization_id);
        $enabledModules = is_array($organization->enabled_modules)
            ? $organization->enabled_modules
            : [];
        $enabledModules['service_sales'] = true;
        $organization->update(['enabled_modules' => $enabledModules]);
        $this->setServiceSalesEnabled($organization, true);

        $firstBranch = Branch::query()->findOrFail($user->branch_id);
        $secondBranch = Branch::query()->create([
            'organization_id' => $user->organization_id,
            'branch_code' => 'LAB2-'.substr(uniqid(), -6),
            'branch_name' => 'Labourer branch two',
            'branch_type' => 'retail',
            'is_active' => true,
        ]);
        $thirdBranch = Branch::query()->create([
            'organization_id' => $user->organization_id,
            'branch_code' => 'LAB3-'.substr(uniqid(), -6),
            'branch_name' => 'Labourer branch three',
            'branch_type' => 'retail',
            'is_active' => true,
        ]);

        $laborer = $this->postJson('/api/v1/sales/service-laborers', [
            'full_name' => 'Multi-branch service worker',
            'branch_ids' => [$firstBranch->id, $secondBranch->id],
        ])->assertCreated()
            ->assertJsonPath('data.branch_ids.0', $firstBranch->id)
            ->assertJsonPath('data.branch_ids.1', $secondBranch->id)
            ->json('data');

        $this->getJson('/api/v1/sales/service-laborers?branch_id='.$firstBranch->id)
            ->assertOk()
            ->assertJsonPath('data.0.id', $laborer['id']);
        $this->getJson('/api/v1/sales/service-laborers?branch_id='.$secondBranch->id)
            ->assertOk()
            ->assertJsonPath('data.0.id', $laborer['id']);
        $this->getJson('/api/v1/sales/service-laborers?branch_id='.$thirdBranch->id)
            ->assertOk()
            ->assertJsonMissing(['id' => $laborer['id']]);

        $organizationWideLaborer = $this->postJson('/api/v1/sales/service-laborers', [
            'full_name' => 'Organization-wide service worker',
            'is_org_wide' => true,
            'branch_ids' => [],
        ])->assertCreated()
            ->assertJsonPath('data.is_org_wide', true)
            ->json('data');
        $futureBranch = Branch::query()->create([
            'organization_id' => $user->organization_id,
            'branch_code' => 'LAB4-'.substr(uniqid(), -6),
            'branch_name' => 'Future labourer branch',
            'branch_type' => 'retail',
            'is_active' => true,
        ]);
        $this->getJson('/api/v1/sales/service-laborers?branch_id='.$futureBranch->id)
            ->assertOk()
            ->assertJsonFragment(['id' => $organizationWideLaborer['id']]);
    }

    public function test_service_checkout_saves_dedicated_laborer_and_order_details_show_name(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);
        $organization = Organization::query()->findOrFail($user->organization_id);
        $enabledModules = is_array($organization->enabled_modules)
            ? $organization->enabled_modules
            : [];
        $enabledModules['service_sales'] = true;
        $organization->update(['enabled_modules' => $enabledModules]);
        $this->setServiceSalesEnabled($organization, true);

        $laborer = $this->postJson('/api/v1/sales/service-laborers', [
            'full_name' => 'Taylor Service',
        ])->assertCreated()->json('data');
        $uom = $this->createLiquidUom($user);
        $serviceCode = 'SERVICE-LABORER-'.uniqid();
        $this->postJson('/api/v1/products', [
            'product_code' => $serviceCode,
            'product_name' => 'Service appointment',
            'subcategory_id' => 1,
            'unit_id' => $uom->id,
            'unit_price' => 1200,
            'vat_id' => 1,
            'is_service' => true,
            'branch_id' => $user->branch_id,
        ])->assertCreated();

        $cart = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $user->branch_id,
        ])->assertCreated()->json();
        $this->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
            'product_code' => $serviceCode,
            'quantity' => 1,
            'service_laborer_id' => $laborer['id'],
        ])->assertCreated()
            ->assertJsonPath('lines.0.service_laborer_id', $laborer['id']);

        $saleResponse = $this->postJson("/api/v1/sales/carts/{$cart['id']}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
        ])->assertCreated()->json();

        $this->assertDatabaseHas('sale_items', [
            'sale_id' => $saleResponse['id'],
            'product_code' => $serviceCode,
            'service_laborer_id' => $laborer['id'],
            'service_laborer_employee_id' => null,
            'service_laborer_name' => 'Taylor Service',
        ]);
        $mappedItems = app(MobileSalesService::class)
            ->mapOrderItems(Sale::query()->findOrFail($saleResponse['id']));
        $this->assertSame($laborer['id'], $mappedItems[0]['service_laborer_id']);
        $this->assertSame('Taylor Service', $mappedItems[0]['service_laborer_name']);

        $otherBranch = Branch::query()->create([
            'organization_id' => $user->organization_id,
            'branch_code' => 'LABX-'.substr(uniqid(), -6),
            'branch_name' => 'Unassigned service branch',
            'branch_type' => 'retail',
            'is_active' => true,
        ]);
        $otherLaborer = $this->postJson('/api/v1/sales/service-laborers', [
            'full_name' => 'Unassigned service worker',
            'branch_ids' => [$otherBranch->id],
        ])->assertCreated()->json('data');
        $otherCart = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $user->branch_id,
        ])->assertCreated()->json();
        $this->postJson("/api/v1/sales/carts/{$otherCart['id']}/lines", [
            'product_code' => $serviceCode,
            'quantity' => 1,
            'service_laborer_id' => $otherLaborer['id'],
        ])->assertCreated();
        $this->postJson("/api/v1/sales/carts/{$otherCart['id']}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('service_laborer_id');
    }

    public function test_amount_sales_require_a_reference_quantity_and_price(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);
        $uom = $this->createLiquidUom($user);

        $this->postJson('/api/v1/products', [
            'product_code' => 'AMOUNT-NO-REFERENCE-'.uniqid(),
            'product_name' => 'Refill perfume',
            'subcategory_id' => 1,
            'unit_id' => $uom->id,
            'unit_price' => 5000,
            'vat_id' => 1,
            'sell_on_retail' => true,
            'sell_by_amount' => true,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('sell_by_amount_quantity');

        $this->postJson('/api/v1/products', [
            'product_code' => 'AMOUNT-NO-PRICE-'.uniqid(),
            'product_name' => 'Refill perfume',
            'subcategory_id' => 1,
            'unit_id' => $uom->id,
            'unit_price' => 5000,
            'vat_id' => 1,
            'sell_on_retail' => true,
            'sell_by_amount' => true,
            'sell_by_amount_quantity' => 3,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('sell_by_amount_price');
    }

    private function createLiquidUom(User $user): Uom
    {
        return Uom::query()->create([
            'conversion_factor' => 150,
            'full_name' => 'Bottle',
            'measure_name' => 'ml',
            'small_packaging_label' => 'ml',
            'uom_type' => 'bottle',
            'organization_id' => $user->organization_id,
            'created_by' => $user->id,
        ]);
    }

    private function setServiceSalesEnabled(Organization $organization, bool $enabled): void
    {
        $settings = is_array($organization->module_settings) ? $organization->module_settings : [];
        $sales = is_array($settings['sales'] ?? null) ? $settings['sales'] : [];
        $sales['service_sales_enabled'] = $enabled;
        $settings['sales'] = $sales;
        $organization->update(['module_settings' => $settings]);
    }
}
