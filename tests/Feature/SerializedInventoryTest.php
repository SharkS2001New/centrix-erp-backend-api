<?php

namespace Tests\Feature;

use App\Models\CurrentStock;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\Sale;
use App\Models\StockTakeLine;
use App\Models\StockTakeSession;
use App\Models\User;
use App\Services\Erp\CapabilityGate;
use App\Services\Erp\PermissionMatrixService;
use App\Services\Inventory\SerializedInventoryService;
use App\Services\OrganizationPlatformConfigService;
use App\Services\Sales\MobileSalesService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class SerializedInventoryTest extends TestCase
{
    use RefreshesErpDatabase;

    protected User $admin;

    protected Product $product;

    protected int $branchId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::query()->where('username', 'admin')->firstOrFail();
        $this->branchId = (int) $this->admin->branch_id;
        $organization = $this->admin->organization;
        $settings = $organization->module_settings ?? [];
        $settings['sales']['serialized_inventory_enabled'] = true;
        $organization->update(['module_settings' => $settings]);
        $template = Product::query()->where('manage_stock', true)->firstOrFail();
        $this->product = Product::query()->create([
            'product_code' => 'SERIAL-TEST-'.uniqid(),
            'product_name' => 'Serialized inventory test phone',
            'subcategory_id' => $template->subcategory_id,
            'unit_id' => $template->unit_id,
            'unit_price' => 500,
            'last_cost_price' => 300,
            'manage_stock' => true,
            'sell_by_amount' => false,
            'vat_id' => $template->vat_id,
            'organization_id' => $this->admin->organization_id,
            'branch_id' => $this->branchId,
        ]);
        Sanctum::actingAs($this->admin);
    }

    public function test_imei_normalization_and_request_duplicate_validation(): void
    {
        $inventory = app(SerializedInventoryService::class);

        $this->assertSame('123456789012345', $inventory->normalizeImei('123 456-789 012345'));
        $this->assertSame(
            '123456789012345',
            $inventory->normalizeRows([['imei' => '123456789012345']])[0]['imei'],
        );

        try {
            $inventory->normalizeRows([[
                'imei' => '123456789012345',
                'imei_2' => '123-456-789012345',
            ]]);
            $this->fail('Expected duplicate identifiers to be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('units.0.imei', $exception->errors());
        }
    }

    public function test_existing_stock_reconciliation_requires_exact_branch_location_counts(): void
    {
        $organization = $this->admin->organization;
        $settings = $organization->module_settings ?? [];
        $settings['sales']['allow_sell_from_shop'] = true;
        $settings['sales']['allow_sell_from_store'] = true;
        $organization->update([
            'deployment_profile' => 'wholesale_retail',
            'module_settings' => $settings,
        ]);
        $this->setStock(2, 1);
        $inventory = app(SerializedInventoryService::class);
        $rows = [
            ['imei' => '111111111111111', 'branch_id' => $this->branchId, 'stock_location' => 'shop'],
            ['imei' => '222222222222222', 'branch_id' => $this->branchId, 'stock_location' => 'shop'],
            ['imei' => '333333333333333', 'branch_id' => $this->branchId, 'stock_location' => 'store'],
        ];

        try {
            $inventory->reconcileExistingStock(
                $this->product->fresh(),
                $this->admin,
                array_slice($rows, 0, 2),
            );
            $this->fail('Expected a stock-count mismatch to be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('units', $exception->errors());
        }
        $this->assertFalse((bool) $this->product->fresh()->track_imei);

        $units = $inventory->reconcileExistingStock($this->product->fresh(), $this->admin, $rows);

        $this->assertCount(3, $units);
        $this->assertTrue((bool) $this->product->fresh()->track_imei);
        $this->assertDatabaseHas('serialized_inventory_identifiers', [
            'organization_id' => $this->admin->organization_id,
            'normalized_imei' => '333333333333333',
        ]);
    }

    public function test_serialized_stock_requires_platform_enablement_and_cannot_be_disabled_after_activation(): void
    {
        $organization = $this->admin->organization;
        $settings = $organization->module_settings ?? [];
        $settings['sales']['serialized_inventory_enabled'] = false;
        $organization->update(['module_settings' => $settings]);

        try {
            app(SerializedInventoryService::class)->reconcileExistingStock(
                $this->product->fresh(),
                $this->admin,
                [],
            );
            $this->fail('Expected platform-disabled serialized stock to be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('track_imei', $exception->errors());
        }

        $this->product->forceFill(['track_imei' => true])->save();
        $settings['sales']['serialized_inventory_enabled'] = true;
        $organization->update(['module_settings' => $settings]);

        try {
            app(OrganizationPlatformConfigService::class)
                ->applySalesPlatformConfig($organization->fresh(), ['serialized_inventory_enabled' => false]);
            $this->fail('Expected IMEI tracking to prevent disabling the organization feature.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('sales_platform.serialized_inventory_enabled', $exception->errors());
        }
    }

    public function test_receipt_registers_one_unit_per_imei_and_increases_stock(): void
    {
        $this->setStock(0, 0);
        app(SerializedInventoryService::class)->reconcileExistingStock(
            $this->product->fresh(),
            $this->admin,
            [],
        );

        $this->postJson('/api/v1/inventory/receive', [
            'product_code' => $this->product->product_code,
            'branch_id' => $this->branchId,
            'units_received' => 2,
            'stock_location' => 'shop',
            'serial_units' => [
                ['imei' => '444444444444444'],
                ['imei' => '555555555555555', 'imei_2' => '666666666666666'],
            ],
        ])->assertCreated();

        $this->assertSame(2.0, $this->stockQuantity('shop'));
        $this->assertDatabaseCount('serialized_inventory_units', 2);

        $this->postJson('/api/v1/inventory/receive', [
            'product_code' => $this->product->product_code,
            'branch_id' => $this->branchId,
            'units_received' => 1,
            'stock_location' => 'shop',
            'serial_units' => [['imei' => '444444444444444']],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['imei']);
    }

    public function test_stock_adjustment_imports_and_removes_exact_serialized_devices(): void
    {
        $this->setStock(0, 0);
        app(SerializedInventoryService::class)->reconcileExistingStock(
            $this->product->fresh(),
            $this->admin,
            [],
        );

        $this->postJson('/api/v1/inventory/adjust', [
            'branch_id' => $this->branchId,
            'product_code' => $this->product->product_code,
            'stock_location' => 'shop',
            'quantity_change' => 2,
            'serial_units' => [['imei' => '777777777777777']],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['serial_units']);

        $this->assertSame(0.0, $this->stockQuantity('shop'));
        $this->assertDatabaseCount('serialized_inventory_units', 0);

        $this->postJson('/api/v1/inventory/adjust', [
            'branch_id' => $this->branchId,
            'product_code' => $this->product->product_code,
            'stock_location' => 'shop',
            'quantity_change' => 2,
            'serial_units' => [
                ['imei' => '777777777777777'],
                ['imei' => '888888888888888'],
            ],
        ])->assertCreated();

        $this->assertSame(2.0, $this->stockQuantity('shop'));
        $this->assertDatabaseCount('serialized_inventory_units', 2);

        $unitId = (int) DB::table('serialized_inventory_identifiers')
            ->where('normalized_imei', '777777777777777')
            ->value('unit_id');
        $this->postJson('/api/v1/inventory/adjust', [
            'branch_id' => $this->branchId,
            'product_code' => $this->product->product_code,
            'stock_location' => 'shop',
            'quantity_change' => -1,
            'serial_unit_ids' => [$unitId],
            'serial_disposition' => 'damaged',
        ])->assertCreated();

        $this->assertSame(1.0, $this->stockQuantity('shop'));
        $this->assertDatabaseHas('serialized_inventory_units', [
            'id' => $unitId,
            'status' => 'damaged',
        ]);
        $this->assertDatabaseHas('serialized_inventory_movements', [
            'unit_id' => $unitId,
            'movement_type' => 'damaged',
            'reference_type' => 'adjustment',
        ]);

        $this->postJson('/api/v1/inventory/adjust', [
            'branch_id' => $this->branchId,
            'product_code' => $this->product->product_code,
            'stock_location' => 'shop',
            'quantity_change' => -1,
            'serial_unit_ids' => [$unitId],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['serial_unit_ids']);

        $this->assertSame(1.0, $this->stockQuantity('shop'));
    }

    public function test_product_creation_accepts_one_imei_for_each_opening_device(): void
    {
        $code = 'SERIAL-OPEN-'.uniqid();

        $response = $this->postJson('/api/v1/products', [
            'product_code' => $code,
            'product_name' => 'Serialized opening stock test phone',
            'subcategory_id' => $this->product->subcategory_id,
            'unit_id' => $this->product->unit_id,
            'vat_id' => $this->product->vat_id,
            'unit_price' => 500,
            'manage_stock' => true,
            'track_imei' => true,
            'opening_stock' => [
                'branch_id' => $this->branchId,
                'shop_quantity' => 2,
                'store_quantity' => 0,
                'shop_units' => [
                    ['imei' => '121212121212121'],
                    ['imei' => '131313131313131'],
                ],
                'store_units' => [],
            ],
        ])->assertCreated();

        $this->assertDatabaseCount('serialized_inventory_units', 2);
        $this->assertDatabaseHas('serialized_inventory_identifiers', [
            'organization_id' => $this->admin->organization_id,
            'normalized_imei' => '121212121212121',
        ]);
        $this->assertSame(
            2.0,
            (float) CurrentStock::query()
                ->where('product_code', $code)
                ->where('branch_id', $this->branchId)
                ->value('shop_quantity'),
        );
    }

    public function test_imei_tracking_is_unavailable_for_spa_industry(): void
    {
        $organization = $this->admin->organization;
        $settings = $organization->module_settings ?? [];
        $settings['sales']['serialized_inventory_enabled'] = true;
        $organization->update([
            'deployment_profile' => 'spa_kinyozi',
            'module_settings' => $settings,
        ]);
        $this->admin->refresh();
        Sanctum::actingAs($this->admin);

        $this->assertFalse(
            app(CapabilityGate::class)
                ->forOrganization($organization->fresh())
                ->serializedInventoryEnabled(),
        );
        $this->getJson('/api/v1/erp/capabilities')
            ->assertOk()
            ->assertJsonPath('module_settings.sales.serialized_inventory_enabled', false);

        $code = 'SPA-IMEI-'.uniqid();
        $this->postJson('/api/v1/products', [
            'product_code' => $code,
            'product_name' => 'Kinyozi service',
            'subcategory_id' => $this->product->subcategory_id,
            'unit_id' => $this->product->unit_id,
            'vat_id' => $this->product->vat_id,
            'unit_price' => 500,
            'manage_stock' => true,
            'track_imei' => true,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['track_imei']);

        $this->assertDatabaseMissing('products', ['product_code' => $code]);

        try {
            app(OrganizationPlatformConfigService::class)
                ->applySalesPlatformConfig($organization->fresh(), ['serialized_inventory_enabled' => true]);
            $this->fail('Expected platform configuration to reject IMEI tracking for SPA organizations.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('sales_platform.serialized_inventory_enabled', $exception->errors());
        }
    }

    public function test_shop_only_organization_can_only_register_serialized_units_in_shop(): void
    {
        $organization = $this->admin->organization;
        $settings = $organization->module_settings ?? [];
        $settings['sales']['retail_shop_wholesale_store_stock'] = false;
        $settings['sales']['allow_sell_from_shop'] = true;
        $settings['sales']['allow_sell_from_store'] = false;
        $organization->update([
            'deployment_profile' => 'wholesale_retail',
            'module_settings' => $settings,
        ]);
        $this->setStock(0, 0);

        $this->postJson('/api/v1/products', [
            'product_code' => 'SERIAL-STORE-'.uniqid(),
            'product_name' => 'Serialized store-only opening stock test',
            'subcategory_id' => $this->product->subcategory_id,
            'unit_id' => $this->product->unit_id,
            'vat_id' => $this->product->vat_id,
            'unit_price' => 500,
            'manage_stock' => true,
            'track_imei' => true,
            'opening_stock' => [
                'branch_id' => $this->branchId,
                'shop_quantity' => 0,
                'store_quantity' => 1,
                'shop_units' => [],
                'store_units' => [['imei' => '141414141414141']],
            ],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['stock_location']);

        $organization->update([
            'deployment_profile' => 'small_shop',
            'module_settings' => array_replace_recursive($settings, [
                'sales' => ['retail_shop_wholesale_store_stock' => true],
            ]),
        ]);
        $this->postJson('/api/v1/products', [
            'product_code' => 'SERIAL-STORE-PROFILE-'.uniqid(),
            'product_name' => 'Serialized small-shop opening stock test',
            'subcategory_id' => $this->product->subcategory_id,
            'unit_id' => $this->product->unit_id,
            'vat_id' => $this->product->vat_id,
            'unit_price' => 500,
            'manage_stock' => true,
            'track_imei' => true,
            'opening_stock' => [
                'branch_id' => $this->branchId,
                'shop_quantity' => 0,
                'store_quantity' => 1,
                'shop_units' => [],
                'store_units' => [['imei' => '151515151515151']],
            ],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['stock_location']);

        $this->assertDatabaseCount('serialized_inventory_units', 0);
    }

    public function test_imei_search_finds_last_four_digits_and_excludes_sold_devices_from_available_stock(): void
    {
        $this->setStock(2, 0);
        $units = app(SerializedInventoryService::class)->reconcileExistingStock(
            $this->product->fresh(),
            $this->admin,
            [
                ['imei' => '111111111112345', 'branch_id' => $this->branchId, 'stock_location' => 'shop'],
                ['imei' => '222222222222345', 'branch_id' => $this->branchId, 'stock_location' => 'shop'],
            ],
        );
        DB::table('serialized_inventory_units')
            ->where('id', $units[1]->id)
            ->update(['status' => 'sold']);

        $this->getJson('/api/v1/inventory/serialized-units?branch_id='.$this->branchId.'&q=2345&status=available')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.imei', '111111111112345')
            ->assertJsonPath('data.0.product_name', $this->product->product_name);

        $this->getJson('/api/v1/inventory/serialized-units?'.http_build_query([
            'branch_id' => $this->branchId,
            'product_code' => $this->product->product_code,
            'stock_location' => 'shop',
            'q' => '2345',
            'status' => 'available',
        ]))->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.imei', '111111111112345');
    }

    public function test_product_scoped_imei_search_matches_last_digits_of_secondary_imei(): void
    {
        $this->setStock(1, 0);
        $unit = app(SerializedInventoryService::class)->reconcileExistingStock(
            $this->product->fresh(),
            $this->admin,
            [[
                'imei' => '111111111112345',
                'imei_2' => '999999999988888',
                'branch_id' => $this->branchId,
                'stock_location' => 'shop',
            ]],
        )->sole();
        DB::table('serialized_inventory_units')
            ->where('id', $unit->id)
            ->update([
                'status' => 'allocated',
                'assigned_user_id' => $this->admin->id,
            ]);

        $this->getJson('/api/v1/inventory/serialized-units?'.http_build_query([
            'branch_id' => $this->branchId,
            'product_code' => $this->product->product_code,
            'stock_location' => 'shop',
            'q' => '8888',
            'status' => 'allocated',
        ]))->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $unit->id)
            ->assertJsonPath('data.0.imei_2', '999999999988888');
    }

    public function test_serial_stock_take_counts_devices_and_requires_missing_unit_disposition(): void
    {
        $this->product->forceFill([
            'style_code' => 'SERIAL-STYLE',
            'size_label' => '24',
        ])->save();
        $role = Role::query()->create([
            'role_name' => 'Serialized Stock Take '.uniqid(),
            'organization_id' => $this->admin->organization_id,
            'scope' => 'org',
            'is_active' => true,
        ]);
        $permissionIds = Permission::query()
            ->whereIn('permission_code', [
                'inventory.stock_take.create',
                'inventory.stock_take.approve',
            ])
            ->pluck('id');
        $this->assertCount(2, $permissionIds);
        foreach ($permissionIds as $permissionId) {
            DB::table('role_permissions')->insert([
                'role_id' => $role->id,
                'permission_id' => $permissionId,
            ]);
        }
        $this->admin->update(['role_id' => $role->id]);
        Sanctum::actingAs($this->admin->fresh());

        $this->setStock(2, 0);
        $units = app(SerializedInventoryService::class)->reconcileExistingStock(
            $this->product->fresh(),
            $this->admin,
            [
                ['imei' => '101010101010101', 'branch_id' => $this->branchId, 'stock_location' => 'shop'],
                ['imei' => '202020202020202', 'branch_id' => $this->branchId, 'stock_location' => 'shop'],
            ],
        );
        $session = StockTakeSession::query()->create([
            'organization_id' => $this->admin->organization_id,
            'branch_id' => $this->branchId,
            'session_code' => 'ST-SERIAL-'.uniqid(),
            'status' => 'in_progress',
            'stock_location' => 'shop',
            'started_by' => $this->admin->id,
        ]);
        $line = StockTakeLine::query()->create([
            'session_id' => $session->id,
            'product_code' => $this->product->product_code,
            'stock_location' => 'shop',
            'system_quantity' => 2,
            'counted_quantity' => 2,
            'is_counted' => false,
        ]);

        $this->postJson("/api/v1/inventory/stock-take/{$session->id}/save-counts", [
            'lines' => [[
                'id' => $line->id,
                'counted_quantity' => 1,
                'counted_imeis' => ['999999999999999'],
            ]],
        ])->assertUnprocessable()->assertJsonValidationErrors(['counted_imeis']);

        $this->postJson("/api/v1/inventory/stock-take/{$session->id}/save-counts", [
            'lines' => [[
                'id' => $line->id,
                'counted_quantity' => 1,
                'counted_imeis' => ['101010101010101'],
            ]],
        ])->assertOk();

        $variance = $this->getJson("/api/v1/inventory/stock-take/{$session->id}/serial-variances")
            ->assertOk()
            ->assertJsonPath('variances.0.product_name', 'Serialized inventory test phone')
            ->assertJsonPath('variances.0.size_label', '24')
            ->assertJsonPath('variances.0.missing_devices.0.imei', '202020202020202')
            ->json('variances.0.missing_devices.0');

        $this->postJson("/api/v1/inventory/stock-take/{$session->id}/resolve-missing-serials", [
            'dispositions' => [[
                'line_id' => $line->id,
                'unit_id' => $variance['id'],
                'disposition' => 'damaged',
            ]],
        ])->assertOk()->assertJsonPath('resolved', 1);

        $this->assertSame(1.0, $this->stockQuantity('shop'));
        $this->assertDatabaseHas('serialized_inventory_units', [
            'id' => $variance['id'],
            'status' => 'damaged',
            'assigned_user_id' => null,
        ]);

        $this->postJson("/api/v1/inventory/stock-take/{$session->id}/complete")
            ->assertOk()
            ->assertJsonPath('status', 'completed');
        $this->assertDatabaseHas('serialized_inventory_units', [
            'id' => $units[0]->id,
            'status' => 'available',
        ]);
    }

    public function test_checkout_consumes_only_the_selected_serial_unit(): void
    {
        $this->setStock(1, 0);
        $unit = app(SerializedInventoryService::class)
            ->reconcileExistingStock(
                $this->product->fresh(),
                $this->admin,
                [[
                    'imei' => '777777777777777',
                    'branch_id' => $this->branchId,
                    'stock_location' => 'shop',
                ]],
            )
            ->sole();

        $cart = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->branchId,
        ])->assertCreated()->json();

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
            'product_code' => $this->product->product_code,
            'quantity' => 1,
        ])->assertUnprocessable()->assertJsonValidationErrors(['serial_unit_id']);

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
            'product_code' => $this->product->product_code,
            'quantity' => 1,
            'serial_unit_id' => $unit->id,
        ])->assertCreated()
            ->assertJsonPath('lines.0.serial_unit.imei', '777777777777777');

        $sale = $this->postJson("/api/v1/sales/carts/{$cart['id']}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
        ])->assertCreated()->json();

        $this->assertSame(0.0, $this->stockQuantity('shop'));
        $this->assertDatabaseHas('serialized_inventory_units', [
            'id' => $unit->id,
            'status' => 'sold',
            'sale_id' => $sale['id'],
        ]);
        $this->assertDatabaseHas('sale_items', [
            'sale_id' => $sale['id'],
            'serial_unit_id' => $unit->id,
        ]);

        $this->getJson("/api/v1/sales/{$sale['id']}")
            ->assertOk()
            ->assertJsonPath('items.0.serial_unit.id', $unit->id)
            ->assertJsonPath('items.0.serial_unit.imei', '777777777777777');

        $mobileItems = app(MobileSalesService::class)->mapOrderItems(
            Sale::query()->findOrFail($sale['id'])->load('items.serialUnit.identifiers'),
        );
        $this->assertSame('777777777777777', $mobileItems[0]['serial_unit']['imei']);

        $this->postJson("/api/v1/sales/orders/{$sale['id']}/cancel")
            ->assertOk()
            ->assertJsonPath('status', 'cancelled');

        $this->assertSame(1.0, $this->stockQuantity('shop'));
        $this->assertDatabaseHas('serialized_inventory_units', [
            'id' => $unit->id,
            'status' => 'available',
            'sale_id' => null,
            'sale_item_id' => null,
        ]);
    }

    public function test_checkout_sells_two_imei_units_of_the_same_product_and_restores_both_on_cancellation(): void
    {
        $this->setStock(2, 0);
        $units = app(SerializedInventoryService::class)->reconcileExistingStock(
            $this->product->fresh(),
            $this->admin,
            [
                ['imei' => '717171717171717', 'branch_id' => $this->branchId, 'stock_location' => 'shop'],
                ['imei' => '727272727272727', 'branch_id' => $this->branchId, 'stock_location' => 'shop'],
            ],
        );

        $cart = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->branchId,
        ])->assertCreated()->json();

        foreach ($units as $unit) {
            $this->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
                'product_code' => $this->product->product_code,
                'quantity' => 1,
                'serial_unit_id' => $unit->id,
            ])->assertCreated();
        }

        $this->assertSame(2, DB::table('cart_lines')->where('cart_id', $cart['id'])->count());

        $sale = $this->postJson("/api/v1/sales/carts/{$cart['id']}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
        ])->assertCreated()->json();

        $this->assertSame(0.0, $this->stockQuantity('shop'));
        foreach ($units as $unit) {
            $this->assertDatabaseHas('sale_items', [
                'sale_id' => $sale['id'],
                'serial_unit_id' => $unit->id,
            ]);
            $this->assertDatabaseHas('serialized_inventory_units', [
                'id' => $unit->id,
                'status' => 'sold',
                'sale_id' => $sale['id'],
            ]);
        }

        $saleDetail = $this->getJson("/api/v1/sales/{$sale['id']}")
            ->assertOk()
            ->assertJsonCount(2, 'items');
        $this->assertEqualsCanonicalizing(
            ['717171717171717', '727272727272727'],
            array_map(
                static fn (array $item): ?string => $item['serial_unit']['imei'] ?? null,
                $saleDetail->json('items'),
            ),
        );

        $this->postJson("/api/v1/sales/orders/{$sale['id']}/cancel")
            ->assertOk()
            ->assertJsonPath('status', 'cancelled');

        $this->assertSame(2.0, $this->stockQuantity('shop'));
        foreach ($units as $unit) {
            $this->assertDatabaseHas('serialized_inventory_units', [
                'id' => $unit->id,
                'status' => 'available',
                'sale_id' => null,
                'sale_item_id' => null,
            ]);
        }
    }

    public function test_sales_manager_can_sell_a_rep_allocated_imei_on_behalf(): void
    {
        $this->setStock(2, 0);
        $units = app(SerializedInventoryService::class)->reconcileExistingStock(
            $this->product->fresh(),
            $this->admin,
            [[
                'imei' => '737373737373737',
                'branch_id' => $this->branchId,
                'stock_location' => 'shop',
            ], [
                'imei' => '747474747474747',
                'branch_id' => $this->branchId,
                'stock_location' => 'shop',
            ]],
        );
        $unit = $units[0];
        $adminUnit = $units[1];

        $organization = $this->admin->organization;
        $settings = $organization->module_settings ?? [];
        $settings['sales']['sales_rep_stock_enabled'] = true;
        $settings['sales']['sales_rep_stock_only_assigned_products'] = false;
        $organization->update(['module_settings' => $settings]);

        $rep = User::query()->create([
            'organization_id' => $this->admin->organization_id,
            'branch_id' => $this->branchId,
            'role_id' => $this->admin->role_id,
            'username' => 'on_behalf_rep_'.uniqid(),
            'password' => Hash::make('password'),
            'full_name' => 'Allocated Phone Rep',
            'is_admin' => false,
            'access_scope' => 'branch',
            'is_mobile_user' => true,
            'is_active' => true,
        ]);
        $this->postJson('/api/v1/sales/rep-stock-allocations/serialized', [
            'branch_id' => $this->branchId,
            'user_id' => $rep->id,
            'product_code' => $this->product->product_code,
            'stock_location' => 'shop',
            'unit_ids' => $units->pluck('id')->all(),
        ])->assertCreated();

        PermissionMatrixService::ensure();
        $sellerRole = $this->createSalesRole('IMEI Seller', ['sales.create', 'pos.checkout.create']);
        $seller = User::query()->create([
            'organization_id' => $this->admin->organization_id,
            'branch_id' => $this->branchId,
            'role_id' => $sellerRole->id,
            'username' => 'imeI_seller_'.uniqid(),
            'password' => Hash::make('password'),
            'full_name' => 'Regular Seller',
            'is_admin' => false,
            'access_scope' => 'branch',
            'is_active' => true,
        ]);
        Sanctum::actingAs($seller);

        $sellerCart = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->branchId,
        ])->assertCreated()->json();
        $this->postJson("/api/v1/sales/carts/{$sellerCart['id']}/lines", [
            'product_code' => $this->product->product_code,
            'quantity' => 1,
            'serial_unit_id' => $unit->id,
        ])->assertUnprocessable()->assertJsonValidationErrors(['serial_unit_id']);

        $managerRole = $this->createSalesRole(
            'IMEI Sales Manager',
            ['sales.create', 'sales.manage', 'pos.checkout.create'],
        );
        $manager = User::query()->create([
            'organization_id' => $this->admin->organization_id,
            'branch_id' => $this->branchId,
            'role_id' => $managerRole->id,
            'username' => 'imeI_manager_'.uniqid(),
            'password' => Hash::make('password'),
            'full_name' => 'Sales Manager',
            'is_admin' => false,
            'access_scope' => 'branch',
            'is_active' => true,
        ]);
        $settings['sales']['sales_rep_stock_only_assigned_products'] = true;
        $organization->update(['module_settings' => $settings]);
        Sanctum::actingAs($manager);

        $this->getJson('/api/v1/inventory/serialized-units?'.http_build_query([
            'branch_id' => $this->branchId,
            'q' => '7373',
        ]))->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.assigned_user.id', $rep->id);

        $managerCart = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->branchId,
        ])->assertCreated()->json();
        $this->postJson("/api/v1/sales/carts/{$managerCart['id']}/lines", [
            'product_code' => $this->product->product_code,
            'quantity' => 1,
            'serial_unit_id' => $unit->id,
        ])->assertCreated();

        $sale = $this->postJson("/api/v1/sales/carts/{$managerCart['id']}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
        ])->assertCreated()
            ->assertJsonPath('cashier_id', $rep->id)
            ->assertJsonPath('cashier.full_name', 'Allocated Phone Rep')
            ->json();

        $savedSale = Sale::query()->findOrFail($sale['id']);
        $this->assertSame(
            $manager->id,
            data_get($savedSale->fulfillment_meta, 'sold_on_behalf_by_user_id'),
        );
        $this->assertSame(
            $rep->id,
            data_get($savedSale->fulfillment_meta, 'sold_on_behalf_of_user_id'),
        );
        $this->assertDatabaseHas('serialized_inventory_units', [
            'id' => $unit->id,
            'status' => 'sold',
            'sale_id' => $sale['id'],
            'assigned_user_id' => $rep->id,
        ]);

        Sanctum::actingAs($this->admin);
        $adminCart = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->branchId,
        ])->assertCreated()->json();
        $settings['sales']['sales_rep_stock_on_behalf_enabled'] = false;
        $organization->update(['module_settings' => $settings]);
        $this->postJson("/api/v1/sales/carts/{$adminCart['id']}/lines", [
            'product_code' => $this->product->product_code,
            'quantity' => 1,
            'serial_unit_id' => $adminUnit->id,
        ])->assertUnprocessable()->assertJsonValidationErrors(['serial_unit_id']);

        unset($settings['sales']['sales_rep_stock_on_behalf_enabled']);
        $organization->update(['module_settings' => $settings]);
        $this->postJson("/api/v1/sales/carts/{$adminCart['id']}/lines", [
            'product_code' => $this->product->product_code,
            'quantity' => 1,
            'serial_unit_id' => $adminUnit->id,
        ])->assertCreated();
        $adminSale = $this->postJson("/api/v1/sales/carts/{$adminCart['id']}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
        ])->assertCreated()
            ->assertJsonPath('cashier_id', $rep->id)
            ->json();
        $adminSavedSale = Sale::query()->findOrFail($adminSale['id']);
        $this->assertSame(
            $this->admin->id,
            data_get($adminSavedSale->fulfillment_meta, 'sold_on_behalf_by_user_id'),
        );
        $this->assertDatabaseHas('serialized_inventory_units', [
            'id' => $adminUnit->id,
            'status' => 'sold',
            'sale_id' => $adminSale['id'],
            'assigned_user_id' => $rep->id,
        ]);
    }

    public function test_admin_can_transfer_and_release_exact_serial_units(): void
    {
        $this->setStock(1, 0);
        $unit = app(SerializedInventoryService::class)
            ->reconcileExistingStock(
                $this->product->fresh(),
                $this->admin,
                [[
                    'imei' => '888888888888888',
                    'branch_id' => $this->branchId,
                    'stock_location' => 'shop',
                ]],
            )
            ->sole();

        $organization = $this->admin->organization;
        $settings = $organization->module_settings ?? [];
        $settings['sales']['sales_rep_stock_enabled'] = true;
        $organization->update(['module_settings' => $settings]);
        $rep = User::query()->create([
            'organization_id' => $this->admin->organization_id,
            'branch_id' => $this->branchId,
            'role_id' => $this->admin->role_id,
            'username' => 'serial_rep_'.uniqid(),
            'password' => Hash::make('password'),
            'full_name' => 'Serialized Stock Rep',
            'is_admin' => false,
            'access_scope' => 'branch',
            'is_mobile_user' => true,
            'is_active' => true,
        ]);

        $this->postJson('/api/v1/sales/rep-stock-allocations/serialized', [
            'branch_id' => $this->branchId,
            'user_id' => $rep->id,
            'product_code' => $this->product->product_code,
            'stock_location' => 'shop',
            'unit_ids' => [$unit->id],
        ])->assertCreated()
            ->assertJsonPath('units.0.status', 'allocated')
            ->assertJsonPath('units.0.assigned_user_id', $rep->id);

        PermissionMatrixService::ensure();
        $repRole = $this->createSalesRole('Serialized Rep', ['sales.create', 'pos.checkout.create']);
        $rep->update(['role_id' => $repRole->id]);
        $otherRep = User::query()->create([
            'organization_id' => $this->admin->organization_id,
            'branch_id' => $this->branchId,
            'role_id' => $repRole->id,
            'username' => 'serial_rep_other_'.uniqid(),
            'password' => Hash::make('password'),
            'full_name' => 'Another Serialized Stock Rep',
            'is_admin' => false,
            'access_scope' => 'branch',
            'is_mobile_user' => true,
            'is_active' => true,
        ]);
        $this->postJson('/api/v1/sales/rep-stock-allocations/serialized', [
            'branch_id' => $this->branchId,
            'user_id' => $otherRep->id,
            'product_code' => $this->product->product_code,
            'stock_location' => 'shop',
            'unit_ids' => [$unit->id],
        ])->assertUnprocessable()->assertJsonValidationErrors(['unit_ids']);

        $this->assertDatabaseHas('serialized_inventory_units', [
            'id' => $unit->id,
            'status' => 'allocated',
            'assigned_user_id' => $rep->id,
        ]);
        $this->assertSame(1, DB::table('serialized_inventory_movements')
            ->where('organization_id', $this->admin->organization_id)
            ->where('unit_id', $unit->id)
            ->where('movement_type', 'rep_transfer')
            ->count());
        $this->getJson('/api/v1/sales/rep-stock-allocations/serialized-movements?'.http_build_query([
            'branch_id' => $this->branchId,
            'q' => '88888888',
        ]))->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.imei', '888888888888888')
            ->assertJsonPath('data.0.activity', 'Allocated to sales rep')
            ->assertJsonPath('data.0.to_rep', 'Serialized Stock Rep');
        $this->getJson('/api/v1/sales/rep-stock-allocations/balances?'.http_build_query([
            'branch_id' => $this->branchId,
            'q' => '88888888',
        ]))->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.matching_imei', '888888888888888')
            ->assertJsonPath('data.0.rep_name', 'Serialized Stock Rep')
            ->assertJsonPath('data.0.remaining_quantity', 1);

        $this->getJson('/api/v1/inventory/serialized-units?branch_id='.$this->branchId.'&q=8888')
            ->assertOk()
            ->assertJsonPath('data.0.assigned_user.id', $rep->id);
        $this->getJson('/api/v1/inventory/serialized-units?'.http_build_query([
            'branch_id' => $this->branchId,
            'product_code' => $this->product->product_code,
            'stock_location' => 'shop',
            'status' => 'allocated',
            'user_id' => $rep->id,
        ]))->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.assigned_user.id', $rep->id);
        $this->getJson('/api/v1/inventory/serialized-units?'.http_build_query([
            'branch_id' => $this->branchId,
            'product_code' => $this->product->product_code,
            'stock_location' => 'shop',
            'status' => 'allocated',
            'user_id' => $otherRep->id,
        ]))->assertOk()->assertJsonCount(0, 'data');
        Sanctum::actingAs($rep);
        $this->getJson('/api/v1/inventory/serialized-units?'.http_build_query([
            'branch_id' => $this->branchId,
            'product_code' => $this->product->product_code,
            'stock_location' => 'shop',
            'status' => 'allocated',
            'user_id' => $otherRep->id,
        ]))->assertForbidden();
        Sanctum::actingAs($this->admin);

        $this->assertDatabaseHas('sales_rep_stock_allocations', [
            'organization_id' => $this->admin->organization_id,
            'branch_id' => $this->branchId,
            'product_code' => $this->product->product_code,
            'user_id' => $rep->id,
            'remaining_quantity' => 1,
        ]);

        $this->postJson('/api/v1/sales/rep-stock-allocations/serialized-release', [
            'unit_ids' => [$unit->id],
            'reason' => 'other',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['note']);

        $this->postJson('/api/v1/sales/rep-stock-allocations/serialized-release', [
            'unit_ids' => [$unit->id],
            'reason' => 'wrong_item',
            'note' => 'Incorrect model supplied.',
        ])->assertOk()
            ->assertJsonPath('units.0.status', 'available')
            ->assertJsonPath('units.0.assigned_user_id', null);
        $this->getJson('/api/v1/sales/rep-stock-allocations/serialized-movements?'.http_build_query([
            'branch_id' => $this->branchId,
            'q' => '88888888',
        ]))->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('data.0.activity', 'Released to branch stock')
            ->assertJsonPath('data.0.return_reason', 'wrong_item')
            ->assertJsonPath('data.0.return_note', 'Incorrect model supplied.');
        $this->getJson('/api/v1/sales/rep-stock-allocations/balances?'.http_build_query([
            'branch_id' => $this->branchId,
            'q' => '88888888',
        ]))->assertOk()
            ->assertJsonPath('total', 0);

        $this->assertDatabaseHas('sales_rep_stock_allocations', [
            'organization_id' => $this->admin->organization_id,
            'branch_id' => $this->branchId,
            'product_code' => $this->product->product_code,
            'user_id' => $rep->id,
            'remaining_quantity' => 0,
        ]);
    }

    public function test_admin_can_transfer_allocated_serial_units_between_reps(): void
    {
        $this->setStock(2, 0);
        $units = app(SerializedInventoryService::class)->reconcileExistingStock(
            $this->product->fresh(),
            $this->admin,
            [
                ['imei' => '844444444444441', 'branch_id' => $this->branchId, 'stock_location' => 'shop'],
                ['imei' => '844444444444442', 'branch_id' => $this->branchId, 'stock_location' => 'shop'],
            ],
        );

        $organization = $this->admin->organization;
        $settings = $organization->module_settings ?? [];
        $settings['sales']['sales_rep_stock_enabled'] = true;
        $organization->update(['module_settings' => $settings]);
        $fromRep = User::query()->create([
            'organization_id' => $this->admin->organization_id,
            'branch_id' => $this->branchId,
            'role_id' => $this->admin->role_id,
            'username' => 'serial_transfer_from_'.uniqid(),
            'password' => Hash::make('password'),
            'full_name' => 'Source Serialized Rep',
            'is_admin' => false,
            'access_scope' => 'branch',
            'is_mobile_user' => true,
            'is_active' => true,
        ]);
        $toRep = User::query()->create([
            'organization_id' => $this->admin->organization_id,
            'branch_id' => $this->branchId,
            'role_id' => $this->admin->role_id,
            'username' => 'serial_transfer_to_'.uniqid(),
            'password' => Hash::make('password'),
            'full_name' => 'Receiving Serialized Rep',
            'is_admin' => false,
            'access_scope' => 'branch',
            'is_mobile_user' => true,
            'is_active' => true,
        ]);

        $this->postJson('/api/v1/sales/rep-stock-allocations/serialized', [
            'branch_id' => $this->branchId,
            'user_id' => $fromRep->id,
            'product_code' => $this->product->product_code,
            'stock_location' => 'shop',
            'unit_ids' => $units->pluck('id')->all(),
        ])->assertCreated();

        $this->postJson('/api/v1/sales/rep-stock-allocations/transfer', [
            'branch_id' => $this->branchId,
            'from_user_id' => $fromRep->id,
            'to_user_id' => $toRep->id,
            'product_code' => $this->product->product_code,
            'stock_location' => 'shop',
            'quantity' => 1,
        ])->assertCreated()
            ->assertJsonPath('transferred_count', 1)
            ->assertJsonPath('units.0.assigned_user_id', $toRep->id);

        $this->assertSame(1, DB::table('serialized_inventory_units')
            ->where('organization_id', $this->admin->organization_id)
            ->where('product_code', $this->product->product_code)
            ->where('assigned_user_id', $fromRep->id)
            ->where('status', 'allocated')
            ->count());
        $this->assertSame(1, DB::table('serialized_inventory_units')
            ->where('organization_id', $this->admin->organization_id)
            ->where('product_code', $this->product->product_code)
            ->where('assigned_user_id', $toRep->id)
            ->where('status', 'allocated')
            ->count());
        $this->assertDatabaseHas('sales_rep_stock_allocations', [
            'organization_id' => $this->admin->organization_id,
            'branch_id' => $this->branchId,
            'product_code' => $this->product->product_code,
            'user_id' => $fromRep->id,
            'remaining_quantity' => 1,
        ]);
        $this->assertDatabaseHas('sales_rep_stock_allocations', [
            'organization_id' => $this->admin->organization_id,
            'branch_id' => $this->branchId,
            'product_code' => $this->product->product_code,
            'user_id' => $toRep->id,
            'remaining_quantity' => 1,
        ]);
        $this->assertSame(1, DB::table('serialized_inventory_movements')
            ->where('organization_id', $this->admin->organization_id)
            ->where('movement_type', 'rep_transfer')
            ->where('from_user_id', $fromRep->id)
            ->where('to_user_id', $toRep->id)
            ->count());
    }

    public function test_admin_can_auto_allocate_serial_units_and_export_rep_imeis(): void
    {
        $this->setStock(3, 0);
        app(SerializedInventoryService::class)->reconcileExistingStock(
            $this->product->fresh(),
            $this->admin,
            [
                ['imei' => '811111111111111', 'branch_id' => $this->branchId, 'stock_location' => 'shop'],
                ['imei' => '822222222222222', 'branch_id' => $this->branchId, 'stock_location' => 'shop'],
                ['imei' => '833333333333333', 'branch_id' => $this->branchId, 'stock_location' => 'shop'],
            ],
        );

        $organization = $this->admin->organization;
        $settings = $organization->module_settings ?? [];
        $settings['sales']['sales_rep_stock_enabled'] = true;
        $organization->update(['module_settings' => $settings]);
        $rep = User::query()->create([
            'organization_id' => $this->admin->organization_id,
            'branch_id' => $this->branchId,
            'role_id' => $this->admin->role_id,
            'username' => 'auto_serial_rep_'.uniqid(),
            'password' => Hash::make('password'),
            'full_name' => 'Auto Serialized Stock Rep',
            'is_admin' => false,
            'access_scope' => 'branch',
            'is_mobile_user' => true,
            'is_active' => true,
        ]);

        $this->postJson('/api/v1/sales/rep-stock-allocations', [
            'branch_id' => $this->branchId,
            'user_id' => $rep->id,
            'product_code' => $this->product->product_code,
            'stock_location' => 'shop',
            'quantity' => 1.5,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['quantity']);

        $this->postJson('/api/v1/sales/rep-stock-allocations', [
            'branch_id' => $this->branchId,
            'user_id' => $rep->id,
            'product_code' => $this->product->product_code,
            'stock_location' => 'shop',
            'quantity' => 2,
        ])->assertCreated()
            ->assertJsonPath('allocated_count', 2);

        $this->assertSame(2, DB::table('serialized_inventory_units')
            ->where('organization_id', $this->admin->organization_id)
            ->where('product_code', $this->product->product_code)
            ->where('status', 'allocated')
            ->count());
        $this->assertSame(1, DB::table('serialized_inventory_units')
            ->where('organization_id', $this->admin->organization_id)
            ->where('product_code', $this->product->product_code)
            ->where('status', 'available')
            ->count());
        $this->assertDatabaseHas('sales_rep_stock_allocations', [
            'organization_id' => $this->admin->organization_id,
            'branch_id' => $this->branchId,
            'product_code' => $this->product->product_code,
            'user_id' => $rep->id,
            'remaining_quantity' => 2,
        ]);

        $this->postJson('/api/v1/sales/rep-stock-allocations', [
            'branch_id' => $this->branchId,
            'user_id' => $rep->id,
            'product_code' => $this->product->product_code,
            'stock_location' => 'shop',
            'quantity' => 2,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['quantity']);

        $response = $this->get('/api/v1/sales/rep-stock-allocations/serialized-export?'.http_build_query([
            'branch_id' => $this->branchId,
            'user_id' => $rep->id,
            'product_code' => $this->product->product_code,
            'stock_location' => 'shop',
        ]))->assertOk();
        $csv = $response->streamedContent();

        $this->assertStringContainsString('"Product code",Product,Branch,Location,"Sales rep",Username,IMEI', $csv);
        $this->assertStringContainsString('811111111111111', $csv);
        $this->assertStringContainsString('822222222222222', $csv);
        $this->assertStringNotContainsString('833333333333333', $csv);
    }

    public function test_return_and_reversal_restore_the_same_serial_unit(): void
    {
        $imei = '999999999999991';
        [$unit, $sale] = $this->createSerializedSale($imei);
        $saleItem = $sale->items()->firstOrFail();

        $searchResponse = $this->getJson('/api/v1/sales?'.http_build_query([
            'q' => $imei,
            'with_items' => 1,
            'status_in' => 'paid,processed,delivered,completed',
            'per_page' => 15,
        ]))->assertOk();
        $saleRows = $searchResponse->json('data');
        $this->assertContains(
            (int) $sale->id,
            array_map(static fn (array $row): int => (int) $row['id'], $saleRows),
        );
        $this->getJson("/api/v1/sales/{$sale->id}/return-lines")
            ->assertOk()
            ->assertJsonPath('lines.0.serial_unit.imei', $imei);

        $return = $this->postJson('/api/v1/customer-returns', [
            'sale_id' => $sale->id,
            'reason' => 'Device returned',
            'refund_method' => 'CASH',
            'lines' => [[
                'sale_item_id' => $saleItem->id,
                'product_code' => $this->product->product_code,
                'product_name' => $this->product->product_name,
                'quantity_sold' => 1,
                'return_qty' => 1,
                'unit_price' => 500,
                'amount' => 500,
            ]],
        ])->assertCreated();

        $this->postJson("/api/v1/customer-returns/{$return->json('id')}/approve")
            ->assertOk()
            ->assertJsonPath('status', 'approved');

        $this->assertSame(1.0, $this->stockQuantity('shop'));
        $this->assertDatabaseHas('serialized_inventory_units', [
            'id' => $unit->id,
            'status' => 'available',
            'sale_id' => null,
        ]);
        $this->getJson('/api/v1/sales?'.http_build_query([
            'q' => $imei,
            'with_items' => 1,
            'status_in' => 'paid,processed,delivered,completed',
            'per_page' => 15,
        ]))->assertOk()->assertJsonCount(0, 'data');

        $this->postJson("/api/v1/customer-returns/{$return->json('id')}/reject", [
            'reason' => 'Reversing return',
        ])->assertOk();

        $this->assertSame(0.0, $this->stockQuantity('shop'));
        $this->assertDatabaseHas('serialized_inventory_units', [
            'id' => $unit->id,
            'status' => 'sold',
            'sale_id' => $sale->id,
            'sale_item_id' => $saleItem->id,
        ]);
    }

    public function test_bulk_cart_creation_preserves_selected_serial_unit_through_checkout(): void
    {
        $this->setStock(1, 0);
        $unit = app(SerializedInventoryService::class)
            ->reconcileExistingStock(
                $this->product->fresh(),
                $this->admin,
                [[
                    'imei' => '888888888888888',
                    'branch_id' => $this->branchId,
                    'stock_location' => 'shop',
                ]],
            )
            ->sole();

        $cart = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'order_source' => 'mobile',
            'branch_id' => $this->branchId,
            'lines' => [[
                'product_code' => $this->product->product_code,
                'quantity' => 1,
                'serial_unit_id' => $unit->id,
            ]],
        ])->assertCreated()
            ->assertJsonPath('lines.0.serial_unit.id', $unit->id)
            ->assertJsonPath('lines.0.serial_unit.imei', '888888888888888')
            ->json();

        $sale = $this->postJson("/api/v1/sales/carts/{$cart['id']}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
        ])->assertCreated()->json();

        $this->assertDatabaseHas('sale_items', [
            'sale_id' => $sale['id'],
            'serial_unit_id' => $unit->id,
        ]);
        $this->assertDatabaseHas('serialized_inventory_units', [
            'id' => $unit->id,
            'status' => 'sold',
            'sale_id' => $sale['id'],
        ]);
    }

    private function createSerializedSale(string $imei): array
    {
        $this->setStock(1, 0);
        $unit = app(SerializedInventoryService::class)
            ->reconcileExistingStock(
                $this->product->fresh(),
                $this->admin,
                [[
                    'imei' => $imei,
                    'branch_id' => $this->branchId,
                    'stock_location' => 'shop',
                ]],
            )
            ->sole();

        $cart = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->branchId,
        ])->assertCreated()->json();
        $this->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
            'product_code' => $this->product->product_code,
            'quantity' => 1,
            'serial_unit_id' => $unit->id,
        ])->assertCreated();
        $response = $this->postJson("/api/v1/sales/carts/{$cart['id']}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
        ])->assertCreated()->json();

        return [$unit, Sale::query()->findOrFail($response['id'])];
    }

    private function setStock(float $shop, float $store): void
    {
        DB::table('current_stock')->updateOrInsert(
            ['product_code' => $this->product->product_code, 'branch_id' => $this->branchId],
            ['shop_quantity' => $shop, 'store_quantity' => $store],
        );
    }

    private function stockQuantity(string $location): float
    {
        return (float) CurrentStock::query()
            ->where('product_code', $this->product->product_code)
            ->where('branch_id', $this->branchId)
            ->value($location === 'store' ? 'store_quantity' : 'shop_quantity');
    }

    /**
     * @param  list<string>  $permissionCodes
     */
    private function createSalesRole(string $name, array $permissionCodes): Role
    {
        $role = Role::query()->create([
            'role_name' => $name.' '.uniqid(),
            'organization_id' => $this->admin->organization_id,
            'scope' => 'org',
            'is_active' => true,
        ]);
        $permissionIds = Permission::query()
            ->whereIn('permission_code', $permissionCodes)
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
        $this->assertCount(count($permissionCodes), $permissionIds);
        foreach ($permissionIds as $permissionId) {
            DB::table('role_permissions')->insert([
                'role_id' => $role->id,
                'permission_id' => $permissionId,
            ]);
        }

        return $role;
    }
}
