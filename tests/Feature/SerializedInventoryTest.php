<?php

namespace Tests\Feature;

use App\Models\CurrentStock;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use App\Services\Inventory\SerializedInventoryService;
use App\Services\Sales\MobileSalesService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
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
            app(\App\Services\OrganizationPlatformConfigService::class)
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

        $this->assertDatabaseHas('sales_rep_stock_allocations', [
            'organization_id' => $this->admin->organization_id,
            'branch_id' => $this->branchId,
            'product_code' => $this->product->product_code,
            'user_id' => $rep->id,
            'remaining_quantity' => 1,
        ]);

        $this->postJson('/api/v1/sales/rep-stock-allocations/serialized-release', [
            'unit_ids' => [$unit->id],
        ])->assertOk()
            ->assertJsonPath('units.0.status', 'available')
            ->assertJsonPath('units.0.assigned_user_id', null);

        $this->assertDatabaseHas('sales_rep_stock_allocations', [
            'organization_id' => $this->admin->organization_id,
            'branch_id' => $this->branchId,
            'product_code' => $this->product->product_code,
            'user_id' => $rep->id,
            'remaining_quantity' => 0,
        ]);
    }

    public function test_return_and_reversal_restore_the_same_serial_unit(): void
    {
        [$unit, $sale] = $this->createSerializedSale('999999999999991');
        $saleItem = $sale->items()->firstOrFail();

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
}
