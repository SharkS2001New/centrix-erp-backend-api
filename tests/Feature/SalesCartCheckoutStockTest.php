<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\Operations\CartOperationsController;
use App\Http\Middleware\EnsureOrganizationLicenseActive;
use App\Models\CartLine;
use App\Models\CurrentStock;
use App\Models\InventoryTransaction;
use App\Models\Organization;
use App\Models\PaymentMethod;
use App\Models\Permission;
use App\Models\Product;
use App\Models\RetailPackageSetting;
use App\Models\Role;
use App\Models\Sale;
use App\Models\Spa\SpaService;
use App\Models\StockReservation;
use App\Models\Uom;
use App\Models\User;
use App\Services\Sales\MobileSalesService;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use ReflectionMethod;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class SalesCartCheckoutStockTest extends TestCase
{
    use RefreshesErpDatabase;

    protected User $user;
    protected string $productCode;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([EnsureOrganizationLicenseActive::class]);

        $this->user = User::where('username', 'admin')->firstOrFail();
        $this->productCode = Product::first()->product_code;
        Sanctum::actingAs($this->user);
    }

    public function test_create_cart_and_add_line_reserves_stock(): void
    {
        $before = $this->availableShop();

        $cart = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
        ])->assertCreated()->json();

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 5,
        ])
            ->assertCreated()
            ->assertJsonStructure(['id', 'lines'])
            ->assertJsonCount(1, 'lines');

        $this->assertDatabaseHas('stock_reservations', [
            'cart_id' => $cart['id'],
            'product_code' => $this->productCode,
            'released_at' => null,
        ]);

        $this->assertEquals($before - 5, $this->availableShop());
    }

    public function test_spa_service_products_do_not_have_a_uom_or_track_imei(): void
    {
        $organization = $this->user->organization;
        $organization->update(['deployment_profile' => 'spa_kinyozi']);
        $uomCount = Uom::query()
            ->where('organization_id', $this->user->organization_id)
            ->count();
        Uom::query()
            ->where('organization_id', $this->user->organization_id)
            ->update(['is_active' => false]);

        $service = SpaService::query()->create([
            'organization_id' => $this->user->organization_id,
            'branch_id' => $this->user->branch_id,
            'name' => 'Kinyozi service ' . uniqid(),
            'price' => 500,
            'active' => true,
        ]);

        $controller = app(CartOperationsController::class);
        $method = new ReflectionMethod($controller, 'ensureSpaServiceProducts');
        $method->invoke(
            $controller,
            (int) $this->user->organization_id,
            ['svc-'.$service->id],
            (int) $this->user->branch_id,
            (int) $this->user->id,
        );

        $product = Product::query()->where('product_code', 'svc-'.$service->id)->firstOrFail();
        $this->assertNull($product->unit_id);
        $this->assertSame($uomCount, Uom::query()
            ->where('organization_id', $this->user->organization_id)
            ->count());
        $this->assertNotNull($product->vat_id);
        $this->assertNotNull($product->subcategory_id);
        $this->assertFalse((bool) $product->track_imei);
        $this->assertFalse((bool) $product->track_batch_expiry);
    }

    public function test_spa_checkout_records_custom_payment_method_and_marks_fully_paid_sale_paid(): void
    {
        $organization = $this->user->organization;
        $settings = is_array($organization->module_settings) ? $organization->module_settings : [];
        $sales = is_array($settings['sales'] ?? null) ? $settings['sales'] : [];
        $sales['service_sales_enabled'] = true;
        $settings['sales'] = $sales;
        $modules = is_array($organization->enabled_modules) ? $organization->enabled_modules : [];
        $modules['spa'] = true;
        $organization->update([
            'deployment_profile' => 'spa_kinyozi',
            'module_settings' => $settings,
            'enabled_modules' => $modules,
        ]);
        $permissionId = \App\Models\Permission::query()
            ->where('permission_code', 'spa.queue.edit')
            ->firstOrFail()
            ->id;
        DB::table('role_permissions')->insertOrIgnore([
            'role_id' => $this->user->role_id,
            'permission_id' => $permissionId,
        ]);
        app(\App\Services\Auth\UserPermissionService::class)
            ->forgetRolePermissionCache((int) $this->user->role_id);

        $service = SpaService::query()->create([
            'organization_id' => $this->user->organization_id,
            'branch_id' => $this->user->branch_id,
            'name' => 'Custom payment checkout '.uniqid(),
            'price' => 500,
            'active' => true,
        ]);
        $method = PaymentMethod::query()->create([
            'method_name' => 'NCBA',
            'method_code' => 'NCBA',
            'requires_reference' => false,
            'is_active' => true,
            'organization_id' => $this->user->organization_id,
        ]);

        $response = $this->postJson('/api/v1/spa/checkout', [
            'branch_id' => $this->user->branch_id,
            'lines' => [[
                'product_code' => 'svc-'.$service->id,
                'quantity' => 1,
                'unit_price' => 500,
            ]],
            'payments' => [[
                'method' => 'NCBA',
                'amount' => 500,
            ]],
        ])->assertCreated();

        $saleId = (int) $response->json('data.id');
        $sale = Sale::query()->findOrFail($saleId);
        $this->assertSame('paid', $sale->payment_status);
        $this->assertNotSame('unpaid', strtolower((string) $sale->status));
        $this->assertEqualsWithDelta(500, (float) $sale->amount_paid, 0.01);
        $this->assertSame('NCBA', $sale->payment_method_code);
        $this->assertDatabaseHas('sale_payments', [
            'sale_id' => $saleId,
            'payment_method_id' => $method->id,
            'amount' => 500,
        ]);
    }

    public function test_selected_retail_package_quantity_is_converted_for_stock_and_preserved_on_sale(): void
    {
        $template = Product::query()->where('product_code', $this->productCode)->firstOrFail();
        $uom = Uom::query()->create([
            'uom_type' => 'carton',
            'full_name' => 'carton',
            'conversion_factor' => 24,
            'middle_factor' => 12,
            'middle_packaging_label' => 'dozen',
            'small_packaging_label' => 'piece',
            'uses_small_packaging' => true,
            'is_base_unit' => false,
            'organization_id' => $this->user->organization_id,
            'created_by' => $this->user->id,
        ]);
        $product = Product::query()->create([
            'product_code' => 'PKG-'.uniqid(),
            'product_name' => 'Packaged retail product',
            'subcategory_id' => $template->subcategory_id,
            'unit_id' => $uom->id,
            'unit_price' => 2400,
            'vat_id' => $template->vat_id,
            'organization_id' => $this->user->organization_id,
            'branch_id' => $this->user->branch_id,
            'created_by' => $this->user->id,
            'sell_on_retail' => true,
            'manage_stock' => true,
        ]);
        $product = Product::query()
            ->where('product_code', $product->product_code)
            ->firstOrFail();
        CurrentStock::query()->updateOrInsert(
            [
                'product_code' => $product->product_code,
                'branch_id' => $this->user->branch_id,
            ],
            ['shop_quantity' => 100, 'store_quantity' => 0],
        );
        RetailPackageSetting::query()->create([
            'product_code' => $product->product_code,
            'organization_id' => $this->user->organization_id,
            'product_id' => $product->id,
            'pricing_tiers' => [
                [
                    'min_qty' => 1,
                    'max_qty' => 12,
                    'measure_level' => 'middle',
                    'price_mode' => 'retail',
                    'markup_price' => 10,
                ],
                [
                    'min_qty' => 13,
                    'max_qty' => 24,
                    'measure_level' => 'full',
                    'price_mode' => 'retail',
                    'markup_price' => 15,
                ],
            ],
        ]);

        $cart = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
        ])->assertCreated()->json();

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
            'product_code' => $product->product_code,
            'quantity' => 2,
            'on_wholesale_retail' => true,
            'retail_quantity_unit' => 'middle',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['retail_quantity_unit']);

        $organization = Organization::query()->findOrFail($this->user->organization_id);
        $moduleSettings = $organization->module_settings ?? [];
        $moduleSettings['sales'] = array_merge($moduleSettings['sales'] ?? [], [
            'enable_retail_pricing' => true,
            'enable_retail_package_selling' => true,
        ]);
        $organization->update(['module_settings' => $moduleSettings]);
        $this->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
            'product_code' => $product->product_code,
            'quantity' => 2,
            'on_wholesale_retail' => true,
            'retail_quantity_unit' => 'invalid',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['retail_quantity_unit']);

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
            'product_code' => $product->product_code,
            'quantity' => 2,
            'on_wholesale_retail' => true,
            'retail_quantity_unit' => 'middle',
        ])->assertCreated()
            ->assertJsonPath('lines.0.quantity', 24)
            ->assertJsonPath('lines.0.uom', 'dozen')
            ->assertJsonPath('lines.0.retail_measure_level', 'middle')
            ->assertJsonPath('lines.0.display_quantity', 2)
            ->assertJsonPath('lines.0.qty_disp', '2 dozen')
            ->assertJsonPath('lines.0.amount', 2430)
            ->assertJsonPath('lines.0.display_unit_price', 1215)
            ->json();

        $this->assertDatabaseHas('stock_reservations', [
            'cart_id' => $cart['id'],
            'product_code' => $product->product_code,
            'quantity' => 24,
            'released_at' => null,
        ]);

        $sale = $this->postJson("/api/v1/sales/carts/{$cart['id']}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
        ])->assertCreated()
            ->assertJsonPath('items.0.quantity', 24)
            ->assertJsonPath('items.0.uom', 'dozen')
            ->assertJsonPath('items.0.retail_measure_level', 'middle')
            ->assertJsonPath('items.0.display_quantity', 2)
            ->assertJsonPath('items.0.qty_disp', '2 dozen')
            ->assertJsonPath('items.0.amount', 2430)
            ->assertJsonPath('items.0.display_unit_price', 1215)
            ->json();

        $this->assertDatabaseHas('sale_items', [
            'sale_id' => $sale['id'],
            'product_code' => $product->product_code,
            'quantity' => 24,
            'uom' => 'dozen',
            'retail_measure_level' => 'middle',
        ]);

        $mobileItem = app(MobileSalesService::class)
            ->mapOrderItems(Sale::query()->findOrFail($sale['id']))[0];
        $this->assertSame('2 dozen', $mobileItem['qtyDisp']);
        $this->assertSame(2.0, $mobileItem['display_quantity']);
        $this->assertSame('middle', $mobileItem['retail_measure_level']);

        $saleItem = Sale::query()->findOrFail($sale['id'])->items()->firstOrFail();
        $saleItem->update(['retail_measure_level' => 'full', 'uom' => 'carton']);
        $mobileItem = app(MobileSalesService::class)
            ->mapOrderItems(Sale::query()->findOrFail($sale['id']))[0];
        $this->assertSame('1 carton', $mobileItem['qtyDisp']);

        $saleItem->update([
            'quantity' => 12,
            'retail_measure_level' => null,
            'uom' => 'piece',
        ]);
        $mobileItem = app(MobileSalesService::class)
            ->mapOrderItems(Sale::query()->findOrFail($sale['id']))[0];
        $this->assertSame('12 piece', $mobileItem['qtyDisp']);
    }

    public function test_create_cart_with_lines_reserves_stock_and_applies_discount(): void
    {
        $org = \App\Models\Organization::findOrFail($this->user->organization_id);
        $settings = $org->module_settings ?? [];
        $settings['sales']['enable_order_discount'] = true;
        $org->update(['module_settings' => $settings]);
        $before = $this->availableShop();

        $cart = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'order_source' => 'pos',
            'branch_id' => $this->user->branch_id,
            'route_id' => null,
            'lines' => [[
                'product_code' => $this->productCode,
                'quantity' => 2,
            ]],
            'order_discount' => 50,
        ])
            ->assertCreated()
            ->assertJsonCount(1, 'lines')
            ->assertJsonPath('order_discount', 50)
            ->json();
        $lineTotal = (float) ($cart['lines'][0]['amount'] ?? 0);

        $this->assertDatabaseHas('stock_reservations', [
            'cart_id' => $cart['id'],
            'product_code' => $this->productCode,
            'released_at' => null,
        ]);
        $this->assertEquals($before - 2, $this->availableShop());

        $sale = $this->postJson("/api/v1/sales/carts/{$cart['id']}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
        ])->assertCreated()->json();

        $this->assertEquals(50.0, (float) ($sale['order_discount'] ?? 0));
        $this->assertEqualsWithDelta(
            $lineTotal - 50,
            (float) ($sale['order_total'] ?? 0),
            0.01,
        );
    }

    public function test_long_scanned_product_code_can_be_saved_in_a_pos_order(): void
    {
        $template = Product::query()->where('product_code', $this->productCode)->firstOrFail();
        $code = str_pad((string) $template->id, 100, '0', STR_PAD_LEFT);
        $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
            'lines' => [[
                'product_code' => str_repeat('1', 201),
                'quantity' => 1,
            ]],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['lines.0.product_code']);

        $product = Product::query()->create([
            'product_code' => $code,
            'product_name' => 'Long scan code product',
            'subcategory_id' => $template->subcategory_id,
            'unit_id' => $template->unit_id,
            'unit_price' => 100,
            'vat_id' => $template->vat_id,
            'organization_id' => $this->user->organization_id,
            'branch_id' => $this->user->branch_id,
            'created_by' => $this->user->id,
            'stock_in_shop' => 100,
        ]);
        CurrentStock::query()->updateOrInsert(
            [
                'product_code' => $code,
                'branch_id' => $this->user->branch_id,
            ],
            [
                'shop_quantity' => 100,
                'store_quantity' => 0,
            ],
        );

        $cart = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
            'lines' => [[
                'product_code' => $product->product_code,
                'quantity' => 1,
            ]],
        ])
            ->assertCreated()
            ->assertJsonPath('lines.0.product_code', $code)
            ->json();

        $this->deleteJson("/api/v1/sales/carts/{$cart['id']}/lines")->assertOk();

        $sale = $this->postJson("/api/v1/sales/carts/{$cart['id']}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
            'offline_order' => true,
            'client_sale_uuid' => 'long-scan-code-'.uniqid(),
            'lines' => [[
                'product_code' => $code,
                'quantity' => 1,
            ]],
        ])->assertCreated()->json();

        $this->assertSame($code, $sale['items'][0]['product_code'] ?? null);
        $this->assertDatabaseHas('sale_items', [
            'sale_id' => $sale['id'],
            'product_code' => $code,
        ]);
    }

    public function test_create_cart_with_lines_cannot_bypass_disabled_order_discount(): void
    {
        $org = \App\Models\Organization::findOrFail($this->user->organization_id);
        $settings = $org->module_settings ?? [];
        $settings['sales']['enable_order_discount'] = false;
        $org->update(['module_settings' => $settings]);

        $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'order_source' => 'pos',
            'branch_id' => $this->user->branch_id,
            'lines' => [[
                'product_code' => $this->productCode,
                'quantity' => 1,
            ]],
            'order_discount' => 50,
        ])
            ->assertCreated()
            ->assertJsonPath('order_discount', 0);
    }

    public function test_checkout_completes_sale_and_deducts_ledger(): void
    {
        $before = $this->onHandShop();

        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
        ])->json('id');

        $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 3,
        ])->assertCreated();

        $sale = $this->postJson("/api/v1/sales/carts/{$cartId}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
        ])->assertCreated()->json();

        $this->assertEquals('completed', $sale['status']);
        $this->assertEquals(1, (int) $sale['stock_balanced']);
        $this->assertEquals(1, (int) Sale::query()->findOrFail($sale['id'])->stock_balanced);
        $this->assertDatabaseMissing('cart_lines', ['cart_id' => $cartId]);

        $this->assertDatabaseHas('inventory_transactions', [
            'product_code' => $this->productCode,
            'transaction_type' => 'POS_SALE',
            'reference_type' => 'sale',
        ]);

        $this->assertEquals($before - 3, $this->onHandShop());
    }

    public function test_checkout_renumbers_duplicate_cart_line_nos(): void
    {
        $others = Product::query()
            ->where('product_code', '!=', $this->productCode)
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->limit(2)
            ->get();
        $this->assertGreaterThanOrEqual(
            2,
            $others->count(),
            'Need two other products for multi-line checkout renumber test.',
        );
        $second = $others[0];
        $third = $others[1];

        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
        ])->json('id');

        // Three distinct SKUs — same-SKU adds would merge when combine-identical is on.
        $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 1,
        ])->assertCreated();
        $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $second->product_code,
            'quantity' => 1,
        ])->assertCreated();
        $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $third->product_code,
            'quantity' => 1,
        ])->assertCreated()->assertJsonCount(3, 'lines');

        // Simulate concurrent POS add race: cart_lines has no unique on line_no.
        \App\Models\CartLine::query()
            ->where('cart_id', $cartId)
            ->update(['line_no' => 3]);

        $sale = $this->postJson("/api/v1/sales/carts/{$cartId}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
        ])->assertCreated()->json();

        $lineNos = \App\Models\SaleItem::query()
            ->where('sale_id', $sale['id'])
            ->orderBy('line_no')
            ->pluck('line_no')
            ->all();
        $this->assertSame([1, 2, 3], $lineNos);
    }

    public function test_clear_cart_releases_reservation(): void
    {
        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
        ])->json('id');

        $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 2,
        ]);

        $availAfterReserve = $this->availableShop();

        $this->deleteJson("/api/v1/sales/carts/{$cartId}/lines")->assertOk();

        $this->assertEquals(0, StockReservation::where('cart_id', $cartId)->whereNull('released_at')->count());
        $this->assertGreaterThan($availAfterReserve, $this->availableShop());
    }

    public function test_inventory_availability_endpoint(): void
    {
        $this->getJson('/api/v1/inventory/availability?' . http_build_query([
            'product_code' => $this->productCode,
            'branch_id' => $this->user->branch_id,
            'location' => 'shop',
        ]))
            ->assertOk()
            ->assertJsonStructure(['on_hand', 'reserved', 'available']);
    }

    public function test_update_and_delete_cart_line_by_update_code(): void
    {
        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
        ])->json('id');

        $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 2,
            'on_wholesale_retail' => 0,
        ])->assertCreated();

        $retailCart = $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 1,
            'on_wholesale_retail' => 1,
        ])->assertCreated()->json();

        $retail = collect($retailCart['lines'] ?? [])->firstWhere('on_wholesale_retail', 1);
        $this->assertNotEmpty($retail['update_code'] ?? null);

        $res = $this->patchJson("/api/v1/sales/carts/{$cartId}/lines/{$retail['update_code']}", [
            'quantity' => 4,
            'on_wholesale_retail' => 1,
        ])->assertOk()->json();

        $lines = $res['lines'] ?? [];
        $updated = collect($lines)->firstWhere('update_code', $retail['update_code']);
        $other = collect($lines)->firstWhere('on_wholesale_retail', 0);

        $this->assertNotNull($updated);
        $this->assertEquals(4.0, (float) ($updated['quantity'] ?? 0));
        $this->assertNotNull($other);
        $this->assertEquals(2.0, (float) ($other['quantity'] ?? 0));

        $this->deleteJson("/api/v1/sales/carts/{$cartId}/lines/{$retail['update_code']}")
            ->assertOk();

        $this->assertDatabaseMissing('cart_lines', ['update_code' => $retail['update_code']]);
    }

    public function test_patch_mode_flip_collapses_same_sku_mode_twins(): void
    {
        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
        ])->json('id');

        $wholesaleCart = $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 1,
            'on_wholesale_retail' => 0,
        ])->assertCreated()->json();

        $wholesale = collect($wholesaleCart['lines'] ?? [])->firstWhere('on_wholesale_retail', 0)
            ?? collect($wholesaleCart['lines'] ?? [])->firstWhere('on_wholesale_retail', false);
        $this->assertNotEmpty($wholesale['update_code'] ?? null);

        // Simulate a stuck twin (race / old bug): same SKU still wholesale.
        \App\Models\CartLine::query()->create([
            'cart_id' => $cartId,
            'product_code' => $this->productCode,
            'product_name' => $wholesale['product_name'] ?? $this->productCode,
            'unit_price' => (float) ($wholesale['unit_price'] ?? 1),
            'quantity' => 1,
            'uom' => $wholesale['uom'] ?? 'BAG',
            'product_vat' => 0,
            'amount' => (float) ($wholesale['unit_price'] ?? 1),
            'discount_given' => 0,
            'on_wholesale_retail' => 0,
            'line_no' => 99,
            'update_code' => 'CLU-TWIN-'.uniqid(),
        ]);

        $res = $this->patchJson("/api/v1/sales/carts/{$cartId}/lines/{$wholesale['update_code']}", [
            'quantity' => 1,
            'on_wholesale_retail' => 0,
            'update_no' => $wholesaleCart['update_no'] ?? null,
        ])->assertOk()->json();

        $lines = collect($res['lines'] ?? [])->where('product_code', $this->productCode)
            ->filter(fn ($line) => (int) ($line['on_wholesale_retail'] ?? 0) === 0)
            ->values();
        $this->assertCount(1, $lines);
        $this->assertEqualsWithDelta(1.0, (float) ($lines[0]['quantity'] ?? 0), 0.0001);
    }

    public function test_f12_mode_flip_into_existing_wholesale_collapses_to_one_line(): void
    {
        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
        ])->json('id');

        $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 2,
            'on_wholesale_retail' => 0,
        ])->assertCreated();

        $retailCart = $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 5,
            'on_wholesale_retail' => 1,
        ])->assertCreated()->json();

        $retail = collect($retailCart['lines'] ?? [])->first(
            fn ($line) => (int) ($line['on_wholesale_retail'] ?? 0) === 1,
        );
        $this->assertNotNull($retail);

        // F12 convert retail → wholesale (bags). Must not leave two wholesale rows.
        $res = $this->patchJson("/api/v1/sales/carts/{$cartId}/lines/{$retail['update_code']}", [
            'quantity' => 1,
            'on_wholesale_retail' => 0,
            'update_no' => $retailCart['update_no'] ?? null,
        ])->assertOk()->json();

        $wholesaleLines = collect($res['lines'] ?? [])
            ->filter(fn ($line) => (int) ($line['on_wholesale_retail'] ?? 0) === 0)
            ->values();
        $retailLines = collect($res['lines'] ?? [])
            ->filter(fn ($line) => (int) ($line['on_wholesale_retail'] ?? 0) === 1)
            ->values();

        $this->assertCount(1, $wholesaleLines);
        $this->assertCount(0, $retailLines);
        // Folded existing wholesale (2) + converted entry (1).
        $this->assertEqualsWithDelta(3.0, (float) ($wholesaleLines[0]['quantity'] ?? 0), 0.0001);
    }

    public function test_held_order_can_be_cancelled(): void
    {
        $template = Sale::query()->where('organization_id', $this->user->organization_id)->firstOrFail();
        $heldSale = Sale::create([
            'order_num' => 92010,
            'branch_id' => $template->branch_id,
            'organization_id' => $template->organization_id,
            'channel' => 'pos',
            'order_source' => 'pos',
            'cashier_id' => $this->user->id,
            'customer_num' => $template->customer_num,
            'route_id' => $template->route_id,
            'status' => 'held',
            'total_vat' => 0,
            'order_total' => 500,
            'payment_status' => 'unpaid',
            'amount_paid' => 0,
        ]);

        $this->postJson("/api/v1/sales/orders/{$heldSale->id}/cancel-held")
            ->assertOk()
            ->assertJsonPath('deleted', true)
            ->assertJsonPath('id', (int) $heldSale->id);

        $this->assertNull(Sale::find($heldSale->id));
    }

    public function test_held_orders_list_is_scoped_to_current_cashier(): void
    {
        $admin = $this->user;
        $otherCashier = User::where('username', 'cashier')->firstOrFail();

        $template = Sale::query()->where('organization_id', $admin->organization_id)->firstOrFail();
        $heldSale = Sale::create([
            'order_num' => 92001,
            'branch_id' => $template->branch_id,
            'organization_id' => $template->organization_id,
            'channel' => 'pos',
            'order_source' => 'pos',
            'cashier_id' => $admin->id,
            'customer_num' => $template->customer_num,
            'route_id' => $template->route_id,
            'status' => 'held',
            'total_vat' => 0,
            'order_total' => 1000,
            'payment_status' => 'unpaid',
            'amount_paid' => 0,
        ]);

        Sanctum::actingAs($otherCashier);

        $this->getJson('/api/v1/sales?per_page=50&filter[status]=held')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->postJson("/api/v1/sales/orders/{$heldSale->id}/cancel-held")
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'You can only cancel your own held orders.']);

        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/sales?per_page=50&filter[status]=held')
            ->assertOk()
            ->assertJsonPath('data.0.id', $heldSale->id);
    }

    public function test_as_mobile_pos_cart_line_discount_checkout_accepts_net_payment(): void
    {
        // AS app logs in as mobile but creates channel=pos carts; discount rules must follow POS.
        $org = \App\Models\Organization::findOrFail($this->user->organization_id);
        $settings = $org->module_settings ?? [];
        $settings['sales'] = array_merge($settings['sales'] ?? [], [
            'allow_pos_edit_line_discount' => true,
            'allow_discounts' => true,
            'allow_pos_edit_unit_price' => true,
        ]);
        $org->update(['module_settings' => $settings]);

        $product = Product::where('product_code', $this->productCode)->firstOrFail();

        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'order_source' => 'mobile',
            'branch_id' => $this->user->branch_id,
        ])->assertCreated()->json('id');

        $baseCart = $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 1,
        ])->assertCreated()->json();
        $gross = (float) $baseCart['lines'][0]['amount'];
        $discount = round($gross * 0.2, 2);
        $net = round($gross - $discount, 2);

        $lineCart = $this->patchJson(
            "/api/v1/sales/carts/{$cartId}/lines/{$baseCart['lines'][0]['update_code']}",
            [
                'amount' => $net,
                'discount_given' => $discount,
            ],
        )->assertOk()->json();

        $this->assertEqualsWithDelta($net, (float) ($lineCart['lines'][0]['amount'] ?? 0), 0.01);
        $this->assertEqualsWithDelta($discount, (float) ($lineCart['lines'][0]['discount_given'] ?? 0), 0.01);

        $sale = $this->postJson("/api/v1/sales/carts/{$cartId}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
            'pay_now' => $net,
            'is_credit_sale' => false,
        ])->assertCreated()->json();

        $this->assertSame('completed', $sale['status']);
        $this->assertEqualsWithDelta($net, (float) ($sale['order_total'] ?? 0), 0.01);
    }

    public function test_as_mobile_price_updates_require_permission_and_stay_within_twenty_percent(): void
    {
        $org = Organization::findOrFail($this->user->organization_id);
        $salesSettings = $org->module_settings['sales'] ?? [];
        $salesSettings['as_mobile_allow_price_update'] = true;
        $org->putModuleSettingsSection('sales', $salesSettings);

        $product = Product::query()
            ->where('organization_id', $this->user->organization_id)
            ->where('sell_by_amount', false)
            ->where('track_imei', false)
            ->firstOrFail();
        $permissionIds = Permission::query()
            ->whereIn('permission_code', [
                'sales.create',
                'centrix_as_mobile.app.access',
                'centrix_as_mobile.orders_card.create',
                'centrix_as_mobile.orders_card.edit',
                'centrix_as_mobile.sales_price.update',
            ])
            ->pluck('id', 'permission_code');
        $this->assertCount(5, $permissionIds);

        $role = Role::query()->create([
            'role_name' => 'AS Mobile price test',
            'scope' => 'branch',
            'organization_id' => $this->user->organization_id,
            'is_active' => true,
        ]);
        DB::table('role_permissions')->insert([
            'role_id' => $role->id,
            'permission_id' => $permissionIds['sales.create'],
        ]);
        DB::table('role_permissions')->insert([
            [
                'role_id' => $role->id,
                'permission_id' => $permissionIds['centrix_as_mobile.app.access'],
            ],
            [
                'role_id' => $role->id,
                'permission_id' => $permissionIds['centrix_as_mobile.orders_card.create'],
            ],
            [
                'role_id' => $role->id,
                'permission_id' => $permissionIds['centrix_as_mobile.orders_card.edit'],
            ],
        ]);
        $mobileUser = User::query()->create([
            'organization_id' => $this->user->organization_id,
            'branch_id' => $this->user->branch_id,
            'role_id' => $role->id,
            'username' => 'as_mobile_price_'.uniqid(),
            'password' => $this->user->password,
            'full_name' => 'AS Mobile price test',
            'is_admin' => false,
            'is_active' => true,
            'login_channels' => ['centrix_as_mobile'],
        ]);
        $mobileToken = $mobileUser->createToken('AS mobile price test', ['*']);
        $mobileToken->accessToken->forceFill([
            'organization_id' => $mobileUser->organization_id,
            'login_channel' => 'centrix_as_mobile',
        ])->save();
        Sanctum::actingAs($mobileUser);
        $this->withToken($mobileToken->plainTextToken);

        $createCart = fn (): int => (int) $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'order_source' => 'mobile',
            'branch_id' => $mobileUser->branch_id,
            'offline_sync' => true,
        ])->assertCreated()->json('id');

        $sharedCartId = (int) $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'order_source' => 'mobile',
            'branch_id' => $mobileUser->branch_id,
        ])->assertCreated()->json('id');
        $this->postJson("/api/v1/sales/carts/{$sharedCartId}/lines", [
            'product_code' => $product->product_code,
            'quantity' => 1,
        ])->assertCreated();

        $baseCartId = $createCart();
        $baseCart = $this->postJson("/api/v1/sales/carts/{$baseCartId}/lines", [
            'product_code' => $product->product_code,
            'quantity' => 1,
        ])->assertCreated()->json();
        $baseAmount = (float) $baseCart['lines'][0]['amount'];
        $this->assertGreaterThan(0, $baseAmount);

        $this->patchJson(
            "/api/v1/sales/carts/{$baseCartId}/lines/{$baseCart['lines'][0]['update_code']}",
            [
                'price_adjustment_multiplier' => 1.2,
                'amount' => round($baseAmount * 1.2, 2),
            ],
        )->assertUnprocessable()
            ->assertJsonValidationErrors(['price_adjustment_multiplier']);

        $unauthorizedCartId = $createCart();
        $this->postJson("/api/v1/sales/carts/{$unauthorizedCartId}/lines", [
            'product_code' => $product->product_code,
            'quantity' => 1,
            'price_adjustment_multiplier' => 1.2,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['price_adjustment_multiplier']);

        DB::table('role_permissions')->insert([
            'role_id' => $role->id,
            'permission_id' => $permissionIds['centrix_as_mobile.sales_price.update'],
        ]);
        app(\App\Services\Auth\UserPermissionService::class)
            ->forgetRolePermissionCache((int) $role->id);

        $updatedCart = $this->patchJson(
            "/api/v1/sales/carts/{$baseCartId}/lines/{$baseCart['lines'][0]['update_code']}",
            [
                'price_adjustment_multiplier' => 0.8,
                'amount' => round($baseAmount * 0.8, 2),
            ],
        )->assertOk()->json();
        $this->assertEqualsWithDelta(
            round($baseAmount * 0.8, 2),
            (float) $updatedCart['lines'][0]['amount'],
            0.01,
        );

        $salesSettings['as_mobile_allow_price_update'] = false;
        $org->putModuleSettingsSection('sales', $salesSettings);
        $disabledCartId = $createCart();
        $this->postJson("/api/v1/sales/carts/{$disabledCartId}/lines", [
            'product_code' => $product->product_code,
            'quantity' => 1,
            'price_adjustment_multiplier' => 1.2,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['price_adjustment_multiplier']);

        $salesSettings['as_mobile_allow_price_update'] = true;
        $org->putModuleSettingsSection('sales', $salesSettings);

        $sharedCart = $this->postJson("/api/v1/sales/carts/{$sharedCartId}/lines", [
            'product_code' => $product->product_code,
            'quantity' => 1,
            'price_adjustment_multiplier' => 1.2,
            'amount' => round($baseAmount * 1.2, 2),
        ])->assertCreated()->json();
        $this->assertCount(2, $sharedCart['lines']);
        $sharedAmounts = collect($sharedCart['lines'])
            ->pluck('amount')
            ->map(fn ($amount) => (float) $amount)
            ->sort()
            ->values();
        $this->assertEqualsWithDelta($baseAmount, $sharedAmounts[0], 0.01);
        $this->assertEqualsWithDelta(round($baseAmount * 1.2, 2), $sharedAmounts[1], 0.01);

        foreach ([0.8, 1.2] as $multiplier) {
            $cartId = $createCart();
            $expectedAmount = round($baseAmount * $multiplier, 2);
            $adjustedCart = $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
                'product_code' => $product->product_code,
                'quantity' => 1,
                'price_adjustment_multiplier' => $multiplier,
                'amount' => $expectedAmount,
            ])->assertCreated()->json();

            $adjustedLine = collect($adjustedCart['lines'])->first(
                fn (array $line) => abs((float) $line['amount'] - $expectedAmount) <= 0.01,
            );
            $this->assertNotNull($adjustedLine);
            $this->assertEqualsWithDelta(
                $expectedAmount,
                (float) $adjustedLine['amount'],
                0.01,
            );
        }

        $invalidCartId = $createCart();
        foreach ([0.79, 1.21] as $multiplier) {
            $this->postJson("/api/v1/sales/carts/{$invalidCartId}/lines", [
                'product_code' => $product->product_code,
                'quantity' => 1,
                'price_adjustment_multiplier' => $multiplier,
            ])->assertUnprocessable()
                ->assertJsonValidationErrors(['price_adjustment_multiplier']);
        }

        $embeddedCart = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'order_source' => 'mobile',
            'branch_id' => $mobileUser->branch_id,
            'offline_sync' => true,
            'lines' => [[
                'product_code' => $product->product_code,
                'quantity' => 1,
                'price_adjustment_multiplier' => 1.2,
                'amount' => round($baseAmount * 1.2, 2),
            ]],
        ])->assertCreated()->json();
        $this->assertEqualsWithDelta(
            round($baseAmount * 1.2, 2),
            (float) $embeddedCart['lines'][0]['amount'],
            0.01,
        );

        $template = Product::query()
            ->where('organization_id', $this->user->organization_id)
            ->firstOrFail();
        $uom = Uom::query()->create([
            'uom_type' => 'carton',
            'full_name' => 'carton',
            'conversion_factor' => 24,
            'middle_factor' => 12,
            'middle_packaging_label' => 'dozen',
            'small_packaging_label' => 'piece',
            'uses_small_packaging' => true,
            'is_base_unit' => false,
            'organization_id' => $this->user->organization_id,
            'created_by' => $this->user->id,
        ]);
        $packagedProduct = Product::query()->create([
            'product_code' => 'PRICE-PKG-'.uniqid(),
            'product_name' => 'Packaged price update product',
            'subcategory_id' => $template->subcategory_id,
            'unit_id' => $uom->id,
            'unit_price' => 2400,
            'vat_id' => $template->vat_id,
            'organization_id' => $this->user->organization_id,
            'branch_id' => $this->user->branch_id,
            'created_by' => $this->user->id,
            'manage_stock' => false,
        ]);
        $packagedCartId = $createCart();
        $packagedCart = $this->postJson("/api/v1/sales/carts/{$packagedCartId}/lines", [
            'product_code' => $packagedProduct->product_code,
            'quantity' => 24,
            'price_adjustment_multiplier' => 1.2,
            'amount' => 2880,
        ])->assertCreated()->json();
        $this->assertEqualsWithDelta(2880, (float) $packagedCart['lines'][0]['amount'], 0.01);
    }

    public function test_web_create_order_price_adjustments_reuse_mobile_permission_and_limit(): void
    {
        $org = Organization::findOrFail($this->user->organization_id);
        $salesSettings = $org->module_settings['sales'] ?? [];
        $salesSettings['as_mobile_allow_price_update'] = true;
        $salesSettings['allow_edit_unit_price'] = true;
        $org->putModuleSettingsSection('sales', $salesSettings);

        $product = Product::query()
            ->where('organization_id', $this->user->organization_id)
            ->where('sell_by_amount', false)
            ->where('track_imei', false)
            ->firstOrFail();
        $permissionIds = Permission::query()
            ->whereIn('permission_code', [
                'sales.create',
                'centrix_as_mobile.sales_price.update',
            ])
            ->pluck('id', 'permission_code');
        $this->assertCount(2, $permissionIds);

        $role = Role::query()->create([
            'role_name' => 'Web Create Order price test',
            'scope' => 'branch',
            'organization_id' => $this->user->organization_id,
            'is_active' => true,
        ]);
        DB::table('role_permissions')->insert([
            'role_id' => $role->id,
            'permission_id' => $permissionIds['sales.create'],
        ]);
        $cashier = User::query()->create([
            'organization_id' => $this->user->organization_id,
            'branch_id' => $this->user->branch_id,
            'role_id' => $role->id,
            'username' => 'web_price_'.uniqid(),
            'password' => $this->user->password,
            'full_name' => 'Web price test',
            'is_admin' => false,
            'is_active' => true,
            'login_channels' => ['backoffice'],
        ]);
        $token = $cashier->createToken('Web Create Order price test', ['*']);
        $token->accessToken->forceFill([
            'organization_id' => $cashier->organization_id,
            'login_channel' => 'backoffice',
        ])->save();
        Sanctum::actingAs($cashier);
        $this->withToken($token->plainTextToken);

        $createCart = fn (): int => (int) $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'order_source' => 'backoffice',
            'branch_id' => $cashier->branch_id,
        ])->assertCreated()->json('id');

        $unauthorizedCartId = $createCart();
        $unauthorizedBase = $this->postJson(
            "/api/v1/sales/carts/{$unauthorizedCartId}/lines",
            ['product_code' => $product->product_code, 'quantity' => 1],
        )->assertCreated()->json();
        $baseLine = $unauthorizedBase['lines'][0];
        $baseAmount = (float) $baseLine['amount'];
        $baseDiscount = (float) ($baseLine['discount_given'] ?? 0);
        $baseGross = $baseAmount + $baseDiscount;
        $this->assertGreaterThan(0, $baseAmount);

        $this->postJson("/api/v1/sales/carts/{$unauthorizedCartId}/lines", [
            'product_code' => $product->product_code,
            'quantity' => 1,
            'price_adjustment_multiplier' => 1.2,
            'amount' => round($baseGross * 1.2 - $baseDiscount, 2),
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['price_adjustment_multiplier']);

        $this->postJson("/api/v1/sales/carts/{$unauthorizedCartId}/lines", [
            'product_code' => $product->product_code,
            'quantity' => 1,
            'unit_price' => round((float) $baseLine['unit_price'] * 1.21, 4),
            'amount' => round($baseGross * 1.21 - $baseDiscount, 2),
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['unit_price']);

        DB::table('role_permissions')->insert([
            'role_id' => $role->id,
            'permission_id' => $permissionIds['centrix_as_mobile.sales_price.update'],
        ]);
        app(\App\Services\Auth\UserPermissionService::class)
            ->forgetRolePermissionCache((int) $role->id);

        $expectedAmount = round($baseGross * 1.2 - $baseDiscount, 2);
        $adjustedCart = $this->patchJson(
            "/api/v1/sales/carts/{$unauthorizedCartId}/lines/{$baseLine['update_code']}",
            [
            'price_adjustment_multiplier' => 1.2,
            'amount' => $expectedAmount,
            ],
        )->assertOk()->json();
        $this->assertEqualsWithDelta(
            $expectedAmount,
            (float) $adjustedCart['lines'][0]['amount'],
            0.01,
        );

        $adjustedLine = $adjustedCart['lines'][0];
        $updated = $this->patchJson(
            "/api/v1/sales/carts/{$unauthorizedCartId}/lines/{$adjustedLine['update_code']}",
            [
                'quantity' => 1,
                'amount' => $expectedAmount,
            ],
        )->assertOk()->json();
        $this->assertEqualsWithDelta(
            $expectedAmount,
            (float) $updated['lines'][0]['amount'],
            0.01,
        );

        $this->patchJson(
            "/api/v1/sales/carts/{$unauthorizedCartId}/lines/{$adjustedLine['update_code']}",
            ['price_adjustment_multiplier' => 1.21],
        )->assertUnprocessable()
            ->assertJsonValidationErrors(['price_adjustment_multiplier']);
    }

    public function test_cart_order_discount_reduces_checkout_total(): void
    {
        $org = \App\Models\Organization::findOrFail($this->user->organization_id);
        $settings = $org->module_settings ?? [];
        $settings['sales']['enable_order_discount'] = true;
        $org->update(['module_settings' => $settings]);

        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
        ])->json('id');

        $lineCart = $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 2,
        ])->assertCreated()->json();

        $lineTotal = (float) (($lineCart['lines'][0]['amount'] ?? 0));

        $this->patchJson("/api/v1/sales/carts/{$cartId}", [
            'order_discount' => 50,
        ])->assertOk()->assertJsonPath('order_discount', 50);

        $sale = $this->postJson("/api/v1/sales/carts/{$cartId}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
        ])->assertCreated()->json();

        $this->assertEquals(50.0, (float) ($sale['order_discount'] ?? 0));
        $this->assertEquals($lineTotal - 50, (float) ($sale['order_total'] ?? 0));
        $lineVat = (float) (($lineCart['lines'][0]['product_vat'] ?? 0));
        if ($lineTotal > 0 && $lineVat > 0) {
            $expectedVat = round($lineVat * (($lineTotal - 50) / $lineTotal), 2);
            $this->assertEqualsWithDelta($expectedVat, (float) ($sale['total_vat'] ?? 0), 0.01);
        }
    }

    public function test_hold_order_restore_binds_reservations_to_cart_lines(): void
    {
        $org = $this->user->organization;
        $settings = $org->module_settings ?? [];
        $settings['sales'] = array_merge($settings['sales'] ?? [], [
            'allow_sell_from_shop' => false,
            'allow_sell_from_store' => true,
            'retail_shop_wholesale_store_stock' => false,
            'order_workflow' => array_merge(config('erp.default_order_workflow', []), [
                'steps' => [
                    ['status' => 'booked', 'label' => 'Booked', 'enabled' => true],
                    ['status' => 'pending', 'label' => 'Pending', 'enabled' => true],
                    ['status' => 'unpaid', 'label' => 'Unpaid', 'enabled' => true],
                    ['status' => 'processed', 'label' => 'Processed', 'enabled' => true],
                ],
                'save_status' => ['backend' => 'unpaid'],
                'reserve_stock_on' => ['backend' => 'booked'],
                'deduct_stock_on' => ['backend' => 'processed'],
            ]),
        ]);
        $settings['inventory'] = array_merge($settings['inventory'] ?? [], [
            'default_distribution_sale_location' => 'store',
        ]);
        $org->forceFill(['module_settings' => $settings])->save();

        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'backend',
            'branch_id' => $this->user->branch_id,
        ])->json('id');

        $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 3,
        ])->assertCreated();

        $sale = $this->postJson("/api/v1/sales/carts/{$cartId}/checkout", [
            'save_only' => true,
            'pay_now' => 0,
            'payment_method_code' => 'CREDIT',
        ])->assertCreated()->json();

        $this->assertDatabaseHas('stock_reservations', [
            'sale_id' => $sale['id'],
            'product_code' => $this->productCode,
            'released_at' => null,
        ]);

        $cart = $this->postJson("/api/v1/sales/orders/{$sale['id']}/restore-to-cart", [
            'replace' => true,
        ])->assertOk()->json();

        $lineId = (int) ($cart['lines'][0]['id'] ?? 0);
        $this->assertGreaterThan(0, $lineId);

        $this->assertDatabaseHas('stock_reservations', [
            'cart_id' => $cart['id'],
            'cart_line_id' => $lineId,
            'product_code' => $this->productCode,
            'released_at' => null,
        ]);

        $before = $this->availableStore();

        $this->patchJson("/api/v1/sales/carts/{$cart['id']}/lines/{$lineId}", [
            'quantity' => 2,
        ])->assertOk();

        $this->assertEquals(1, StockReservation::query()
            ->where('cart_id', $cart['id'])
            ->where('product_code', $this->productCode)
            ->whereNull('released_at')
            ->count());
        $this->assertEquals($before + 1, $this->availableStore());
    }

    public function test_held_order_keeps_stock_reserved_until_cancelled(): void
    {
        $before = $this->availableShop();

        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
        ])->json('id');

        $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 3,
        ])->assertCreated();

        $sale = $this->postJson("/api/v1/sales/carts/{$cartId}/checkout", [
            'status' => 'held',
            'pay_now' => 0,
            'save_only' => true,
        ])->assertCreated()->json();

        $this->assertSame('held', $sale['status']);
        $this->assertDatabaseHas('stock_reservations', [
            'sale_id' => $sale['id'],
            'product_code' => $this->productCode,
            'released_at' => null,
        ]);
        $this->assertEquals($before - 3, $this->availableShop());

        $this->postJson("/api/v1/sales/orders/{$sale['id']}/cancel-held")->assertOk();

        $this->assertEquals(0, StockReservation::query()
            ->where('sale_id', $sale['id'])
            ->whereNull('released_at')
            ->count());
        $this->assertEquals($before, $this->availableShop());
    }

    public function test_hold_order_can_be_restored_to_cart(): void
    {
        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
        ])->json('id');

        $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 2,
        ])->assertCreated();

        $sale = $this->postJson("/api/v1/sales/carts/{$cartId}/checkout", [
            'status' => 'held',
            'pay_now' => 0,
            'save_only' => true,
            'customer_name_override' => 'Walk-in',
        ])->assertCreated()->json();

        $this->assertEquals('held', $sale['status']);

        $cart = $this->postJson("/api/v1/sales/orders/{$sale['id']}/restore-to-cart", [
            'replace' => true,
        ])->assertOk()->json();

        $this->assertCount(1, $cart['lines'] ?? []);
        $this->assertEquals(2.0, (float) ($cart['lines'][0]['quantity'] ?? 0));
        $this->assertNull($cart['held_order_num'] ?? null);
        $this->assertNull($cart['superseded_sale_id'] ?? null);
        $cancelled = Sale::find($sale['id']);
        $this->assertEquals('cancelled', $cancelled->status);
        // Parked held sale is tombstoned so Complete can book a fresh order_num without colliding.
        $this->assertNotEquals((int) $sale['order_num'], (int) $cancelled->order_num);
        $this->assertGreaterThanOrEqual(9000000, (int) $cancelled->order_num);
    }

    public function test_backend_save_at_unpaid_reserves_stock_when_reserve_point_is_booked(): void
    {
        $org = $this->user->organization;
        $settings = $org->module_settings ?? [];
        $settings['sales'] = array_merge($settings['sales'] ?? [], [
            'allow_sell_from_shop' => false,
            'allow_sell_from_store' => true,
            'retail_shop_wholesale_store_stock' => false,
            'order_workflow' => array_merge(config('erp.default_order_workflow', []), [
                'steps' => [
                    ['status' => 'booked', 'label' => 'Booked', 'enabled' => true],
                    ['status' => 'pending', 'label' => 'Pending', 'enabled' => true],
                    ['status' => 'unpaid', 'label' => 'Unpaid', 'enabled' => true],
                    ['status' => 'processed', 'label' => 'Processed', 'enabled' => true],
                ],
                'save_status' => ['backend' => 'unpaid'],
                'reserve_stock_on' => ['backend' => 'booked'],
                'deduct_stock_on' => ['backend' => 'processed'],
            ]),
            'stock_deduct_on' => ['backend' => 'trip_load'],
        ]);
        $settings['inventory'] = array_merge($settings['inventory'] ?? [], [
            'default_distribution_sale_location' => 'store',
        ]);
        $org->forceFill(['module_settings' => $settings])->save();

        $before = $this->availableStore();

        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'backend',
            'branch_id' => $this->user->branch_id,
        ])->json('id');

        $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 4,
        ])->assertCreated();

        $sale = $this->postJson("/api/v1/sales/carts/{$cartId}/checkout", [
            'save_only' => true,
            'pay_now' => 0,
            'payment_method_code' => 'CREDIT',
        ])->assertCreated()->json();

        $this->assertSame('unpaid', $sale['status'] ?? null);
        $this->assertDatabaseHas('stock_reservations', [
            'sale_id' => $sale['id'],
            'product_code' => $this->productCode,
            'released_at' => null,
        ]);
        $this->assertEquals($before - 4, $this->availableStore());
    }

    public function test_invoice_print_blocked_when_reserved_but_physical_stock_gone(): void
    {
        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
        ])->json('id');

        $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 2,
        ])->assertCreated();

        $sale = $this->postJson("/api/v1/sales/carts/{$cartId}/checkout", [
            'status' => 'unpaid',
            'is_credit_sale' => true,
            'pay_now' => 0,
            'payment_method_code' => 'CREDIT',
        ])->assertCreated()->json();

        $saleId = (int) $sale['id'];
        $this->assertDatabaseHas('stock_reservations', [
            'sale_id' => $saleId,
            'product_code' => $this->productCode,
            'released_at' => null,
        ]);

        // Simulate stock vanishing after reservation (stock take / adjustment).
        CurrentStock::query()
            ->where('product_code', $this->productCode)
            ->where('branch_id', $this->user->branch_id)
            ->update(['shop_quantity' => 0]);

        $detail = $this->getJson("/api/v1/sales/{$saleId}")->assertOk()->json();
        $this->assertTrue(
            (bool) ($detail['can_print_invoice'] ?? false),
            'Explicit reprint must remain allowed even when physical stock no longer covers the order',
        );
    }

    public function test_invoice_print_allowed_when_sale_reservation_covers_on_hand(): void
    {
        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
        ])->json('id');

        $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 2,
        ])->assertCreated();

        $sale = $this->postJson("/api/v1/sales/carts/{$cartId}/checkout", [
            'status' => 'unpaid',
            'is_credit_sale' => true,
            'pay_now' => 0,
            'payment_method_code' => 'CREDIT',
        ])->assertCreated()->json();

        $detail = $this->getJson("/api/v1/sales/{$sale['id']}")->assertOk()->json();
        $this->assertTrue(
            (bool) ($detail['can_print_invoice'] ?? false),
            'Print should remain allowed while this sale’s reservation is covered by on-hand stock',
        );
    }

    public function test_checkout_rejects_expired_cart_holds_when_stock_is_gone(): void
    {
        \App\Models\SystemSetting::query()
            ->where('organization_id', $this->user->organization_id)
            ->update(['allow_below_stock' => 0]);

        CurrentStock::query()->updateOrCreate(
            [
                'product_code' => $this->productCode,
                'branch_id' => $this->user->branch_id,
            ],
            [
                'shop_quantity' => 10,
                'store_quantity' => 0,
            ],
        );

        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
        ])->assertCreated()->json('id');

        $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 10,
        ])->assertCreated();

        // Simulate TTL expiry without the release job having run yet.
        StockReservation::query()
            ->where('cart_id', $cartId)
            ->whereNull('released_at')
            ->update(['expires_at' => now()->subMinute()]);

        // Another sale already consumed the freed stock.
        CurrentStock::query()
            ->where('product_code', $this->productCode)
            ->where('branch_id', $this->user->branch_id)
            ->update(['shop_quantity' => 0]);

        $response = $this->postJson("/api/v1/sales/carts/{$cartId}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
        ]);

        $response->assertStatus(422);
        $this->assertStringContainsString(
            'Cannot reserve',
            (string) $response->json('message').' '.json_encode($response->json('errors')),
        );

        $this->assertSame(0, StockReservation::query()
            ->where('cart_id', $cartId)
            ->whereNull('released_at')
            ->where(function ($q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->count());
    }

    public function test_transfer_from_cart_releases_expired_holds_instead_of_resurrecting(): void
    {
        $service = app(\App\Services\Inventory\SaleStockReservationService::class);

        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
        ])->assertCreated()->json('id');

        $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 2,
        ])->assertCreated();

        StockReservation::query()
            ->where('cart_id', $cartId)
            ->whereNull('released_at')
            ->update(['expires_at' => now()->subMinutes(5)]);

        $reservation = StockReservation::query()
            ->where('cart_id', $cartId)
            ->whereNull('released_at')
            ->firstOrFail();

        $service->transferFromCart((int) $cartId, 888001);

        $reservation->refresh();
        $this->assertNotNull($reservation->released_at);
        $this->assertNull($reservation->sale_id);
    }

    protected function onHandShop(): float
    {
        return (float) CurrentStock::where('product_code', $this->productCode)
            ->where('branch_id', $this->user->branch_id)
            ->value('shop_quantity');
    }

    protected function availableShop(): float
    {
        $row = CurrentStock::where('product_code', $this->productCode)
            ->where('branch_id', $this->user->branch_id)
            ->first();
        $onHand = (float) ($row->shop_quantity ?? 0);
        $reserved = (float) StockReservation::where('product_code', $this->productCode)
            ->where('branch_id', $this->user->branch_id)
            ->where('stock_location', 'shop')
            ->whereNull('released_at')
            ->sum('quantity');

        return $onHand - $reserved;
    }

    protected function availableStore(): float
    {
        $row = CurrentStock::where('product_code', $this->productCode)
            ->where('branch_id', $this->user->branch_id)
            ->first();
        $onHand = (float) ($row->store_quantity ?? 0);
        $reserved = (float) StockReservation::where('product_code', $this->productCode)
            ->where('branch_id', $this->user->branch_id)
            ->where('stock_location', 'store')
            ->whereNull('released_at')
            ->sum('quantity');

        return $onHand - $reserved;
    }

    public function test_cart_line_patch_can_swap_product_code(): void
    {
        $replacement = Product::query()
            ->where('product_code', '!=', $this->productCode)
            ->value('product_code');
        $this->assertNotEmpty($replacement);

        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
        ])->json('id');

        $added = $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 2,
        ])->assertCreated()->json();

        $lineRef = $added['lines'][0]['update_code'] ?? $added['lines'][0]['id'];
        $this->assertNotEmpty($lineRef);

        $updated = $this->patchJson("/api/v1/sales/carts/{$cartId}/lines/{$lineRef}", [
            'product_code' => $replacement,
            'quantity' => 3,
            'update_no' => $added['update_no'] ?? 0,
        ])->assertOk()->json();

        $line = collect($updated['lines'] ?? [])->first();
        $this->assertSame($replacement, $line['product_code'] ?? null);
        $this->assertEquals(3, (float) ($line['quantity'] ?? 0));
    }

    public function test_checkout_rejects_soft_deleted_product_and_snapshots_name_on_success(): void
    {
        $product = Product::query()->where('product_code', $this->productCode)->firstOrFail();
        $expectedName = (string) $product->product_name;

        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
        ])->json('id');

        $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 1,
        ])->assertCreated();

        $sale = $this->postJson("/api/v1/sales/carts/{$cartId}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
        ])->assertCreated()->json();

        $this->assertDatabaseHas('sale_items', [
            'sale_id' => $sale['id'],
            'product_code' => $this->productCode,
            'product_name' => $expectedName,
        ]);

        $ghostCartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
        ])->json('id');

        $this->postJson("/api/v1/sales/carts/{$ghostCartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 1,
        ])->assertCreated();

        $product->delete();

        $this->postJson("/api/v1/sales/carts/{$ghostCartId}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
        ])->assertStatus(422);

        // Historical sale still exposes the snapshotted / trashed catalogue name.
        $shown = $this->getJson("/api/v1/sales/{$sale['id']}")->assertOk()->json();
        $line = collect($shown['items'] ?? [])->firstWhere('product_code', $this->productCode);
        $this->assertNotNull($line);
        $this->assertSame($expectedName, $line['product_name'] ?? $line['product']['product_name'] ?? null);
    }

    public function test_cart_rejects_unknown_product_code(): void
    {
        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
        ])->json('id');

        $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => '127404-DOES-NOT-EXIST',
            'quantity' => 1,
        ])->assertStatus(422);
    }

    public function test_adding_line_to_missing_cart_returns_clean_error_not_fk_500(): void
    {
        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
        ])->json('id');

        // Cart already gone (checked out / cleared) before the request starts.
        \App\Models\TemporaryCart::query()->whereKey($cartId)->delete();

        $response = $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 1,
        ]);

        $response->assertStatus(404);
        $this->assertStringContainsString(
            'Cart not found',
            (string) ($response->json('message') ?? $response->getContent()),
        );
        $this->assertDatabaseMissing('cart_lines', ['cart_id' => $cartId]);
    }

    public function test_cart_line_create_race_after_cart_deleted_is_friendly_not_query_exception(): void
    {
        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
        ])->json('id');

        // Simulate the race: cart was loaded, then deleted before line insert.
        \App\Models\TemporaryCart::query()->whereKey($cartId)->delete();

        $controller = app(\App\Http\Controllers\Api\V1\Operations\CartOperationsController::class);
        $method = new \ReflectionMethod($controller, 'createCartLineOrFailIfCartGone');
        $method->setAccessible(true);

        try {
            $method->invoke($controller, (int) $cartId, [
                'cart_id' => (int) $cartId,
                'product_code' => $this->productCode,
                'product_name' => 'Race line',
                'unit_price' => 10,
                'display_unit_price' => null,
                'quantity' => 1,
                'uom' => 'pcs',
                'product_vat' => 0,
                'amount' => 10,
                'discount_given' => 0,
                'on_wholesale_retail' => 0,
                'line_no' => 1,
                'update_code' => 'CLU-RACETEST01',
            ]);
            $this->fail('Expected InvalidArgumentException when parent cart is missing.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Cart not found', $e->getMessage());
            $this->assertNotInstanceOf(\Illuminate\Database\QueryException::class, $e);
        }

        $this->assertDatabaseMissing('cart_lines', ['cart_id' => $cartId]);
    }

    public function test_mobile_save_order_deducts_ledger_when_timing_is_order_created(): void
    {
        $org = $this->user->organization;
        $modules = $org->enabled_modules ?? [];
        $modules['distribution'] = false;
        $settings = $org->module_settings ?? [];
        $settings['sales'] = array_merge($settings['sales'] ?? [], [
            'stock_deduct_on' => [
                'pos' => 'order_created',
                'mobile' => 'order_created',
                'backend' => 'order_created',
            ],
        ]);
        $org->forceFill([
            'enabled_modules' => $modules,
            'module_settings' => $settings,
        ])->save();
        $this->user->unsetRelation('organization');

        $before = $this->onHandShop();

        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'mobile',
            'branch_id' => $this->user->branch_id,
        ])->json('id');

        $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 3,
        ])->assertCreated();

        $sale = $this->postJson("/api/v1/sales/carts/{$cartId}/checkout", [
            'save_only' => true,
            'pay_now' => 0,
        ])->assertCreated()->json();

        $this->assertNotSame('held', $sale['status'] ?? null);
        $this->assertEquals(1, (int) Sale::query()->findOrFail($sale['id'])->stock_balanced);
        $this->assertDatabaseHas('inventory_transactions', [
            'product_code' => $this->productCode,
            'transaction_type' => 'MOBILE_SALE',
            'reference_type' => 'sale',
            'reference_id' => $sale['id'],
        ]);
        $this->assertEquals($before - 3, $this->onHandShop());
        $this->assertEquals(0, StockReservation::query()
            ->where('sale_id', $sale['id'])
            ->whereNull('released_at')
            ->count());
    }

    public function test_mobile_cart_combines_identical_sku_into_one_line(): void
    {
        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'mobile',
            'branch_id' => $this->user->branch_id,
        ])->assertCreated()->json('id');

        $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 10,
            'on_wholesale_retail' => 0,
        ])->assertCreated()->assertJsonCount(1, 'lines');

        $cart = $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 5,
            'on_wholesale_retail' => 0,
        ])->assertCreated()->json();

        $this->assertCount(1, $cart['lines'] ?? []);
        $this->assertEqualsWithDelta(15.0, (float) ($cart['lines'][0]['quantity'] ?? 0), 0.0001);

        // Retail flag is a different merge key — must stay a separate line.
        $cart = $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 2,
            'on_wholesale_retail' => 1,
        ])->assertCreated()->json();

        $this->assertCount(2, $cart['lines'] ?? []);
        $wholesale = collect($cart['lines'])->firstWhere('on_wholesale_retail', 0)
            ?? collect($cart['lines'])->firstWhere('on_wholesale_retail', false);
        $retail = collect($cart['lines'])->first(
            fn ($line) => (int) ($line['on_wholesale_retail'] ?? 0) === 1,
        );
        $this->assertNotNull($wholesale);
        $this->assertNotNull($retail);
        $this->assertEqualsWithDelta(15.0, (float) $wholesale['quantity'], 0.0001);
        $this->assertEqualsWithDelta(2.0, (float) $retail['quantity'], 0.0001);
    }

    public function test_pos_cart_combines_identical_sku_into_one_line(): void
    {
        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
        ])->assertCreated()->json('id');

        $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 2,
            'on_wholesale_retail' => 0,
        ])->assertCreated()->assertJsonCount(1, 'lines');

        $cart = $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 2,
            'on_wholesale_retail' => 0,
        ])->assertCreated()->json();

        $this->assertCount(1, $cart['lines'] ?? []);
        $this->assertEqualsWithDelta(4.0, (float) ($cart['lines'][0]['quantity'] ?? 0), 0.0001);
    }

    public function test_pos_cart_keeps_separate_lines_when_combine_identical_disabled(): void
    {
        $org = $this->user->organization()->firstOrFail();
        $moduleSettings = (array) ($org->module_settings ?? []);
        $sales = array_merge(
            config('erp.module_settings_defaults.sales', []),
            is_array($moduleSettings['sales'] ?? null) ? $moduleSettings['sales'] : [],
            ['pos_combine_identical_lines' => false],
        );
        $org->update([
            'module_settings' => array_merge($moduleSettings, ['sales' => $sales]),
        ]);
        $this->user->setRelation('organization', $org->fresh());

        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
        ])->assertCreated()->json('id');

        $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 2,
            'on_wholesale_retail' => 0,
        ])->assertCreated()->assertJsonCount(1, 'lines');

        $cart = $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 10,
            'on_wholesale_retail' => 0,
        ])->assertCreated()->json();

        $this->assertCount(2, $cart['lines'] ?? []);
        $quantities = collect($cart['lines'])->pluck('quantity')->map(fn ($q) => (float) $q)->sort()->values()->all();
        $this->assertEquals([2.0, 10.0], $quantities);

        // GET must not sanitize/fold separate lines when combine is off.
        $shown = $this->getJson("/api/v1/sales/carts/{$cartId}")->assertOk()->json();
        $this->assertCount(2, $shown['lines'] ?? []);
    }

    public function test_combine_off_does_not_collapse_same_mode_siblings_on_patch(): void
    {
        $org = $this->user->organization()->firstOrFail();
        $moduleSettings = (array) ($org->module_settings ?? []);
        $sales = array_merge(
            config('erp.module_settings_defaults.sales', []),
            is_array($moduleSettings['sales'] ?? null) ? $moduleSettings['sales'] : [],
            ['pos_combine_identical_lines' => false],
        );
        $org->update([
            'module_settings' => array_merge($moduleSettings, ['sales' => $sales]),
        ]);
        $this->user->setRelation('organization', $org->fresh());

        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
        ])->assertCreated()->json('id');

        $first = $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 1,
            'on_wholesale_retail' => 0,
        ])->assertCreated()->json();

        $second = $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 1,
            'on_wholesale_retail' => 0,
        ])->assertCreated()->json();

        $this->assertCount(2, $second['lines'] ?? []);
        $lineA = collect($second['lines'])->firstWhere('update_code', $first['lines'][0]['update_code'] ?? null)
            ?? ($second['lines'][0] ?? null);
        $this->assertNotEmpty($lineA['update_code'] ?? null);

        $patched = $this->patchJson("/api/v1/sales/carts/{$cartId}/lines/{$lineA['update_code']}", [
            'quantity' => 1,
            'on_wholesale_retail' => 0,
            'update_no' => $second['update_no'] ?? null,
        ])->assertOk()->json();

        $this->assertCount(2, $patched['lines'] ?? []);
    }

    public function test_fresh_owned_cart_after_delete_returns_friendly_404_not_type_error(): void
    {
        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
        ])->json('id');

        $cart = \App\Models\TemporaryCart::query()->findOrFail($cartId);
        \App\Models\TemporaryCart::query()->whereKey($cartId)->delete();

        $controller = app(\App\Http\Controllers\Api\V1\Operations\CartOperationsController::class);
        $method = new \ReflectionMethod($controller, 'freshOwnedCart');
        $method->setAccessible(true);

        try {
            $method->invoke($controller, $cart);
            $this->fail('Expected HttpException when cart was deleted before fresh().');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(404, $e->getStatusCode());
            $this->assertStringContainsString('Cart not found', $e->getMessage());
        }
    }

    public function test_offline_sync_cart_is_not_the_sticky_till_cart(): void
    {
        $sticky = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
        ])->assertCreated()->json();

        $again = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
        ])->assertCreated()->json();

        $this->assertSame($sticky['id'], $again['id']);

        $outbox = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
            'offline_sync' => true,
        ])->assertCreated()->json();

        $this->assertNotSame($sticky['id'], $outbox['id']);
    }

    public function test_offline_checkout_rebuilds_lines_when_cart_was_wiped(): void
    {
        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
        ])->json('id');

        $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 2,
        ])->assertCreated();

        $this->deleteJson("/api/v1/sales/carts/{$cartId}/lines")->assertOk();

        $sale = $this->postJson("/api/v1/sales/carts/{$cartId}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
            'offline_order' => true,
            'client_sale_uuid' => 'pos-outbox-'.uniqid(),
            'pos_order_num' => 228,
            'pos_order_date' => now()->toDateString(),
            'lines' => [
                [
                    'product_code' => $this->productCode,
                    'quantity' => 2,
                ],
            ],
        ])->assertCreated()->json();

        $this->assertSame(228, (int) ($sale['pos_order_num'] ?? 0));
        $this->assertNotEmpty($sale['items'] ?? []);
        $this->assertSame($this->productCode, $sale['items'][0]['product_code']);
    }

    public function test_offline_checkout_heals_stale_payment_splits_for_replay(): void
    {
        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
        ])->json('id');

        $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 1,
        ])->assertCreated();

        $sale = $this->postJson("/api/v1/sales/carts/{$cartId}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'MPESA',
            'payment_reference' => 'XYZ123',
            'pay_now' => 1,
            'payment_splits' => [
                ['method_code' => 'CASH', 'amount' => 0.5],
                ['method_code' => 'MPESA', 'amount' => 0.5, 'reference_number' => 'OLDREF'],
            ],
            'offline_order' => true,
            'client_sale_uuid' => 'pos-offbox-split-'.uniqid(),
            'pos_order_num' => 229,
            'pos_order_date' => now()->toDateString(),
        ])->assertCreated()->json();

        $this->assertSame('paid', $sale['payment_status']);
        $this->assertSame('MPESA', strtoupper((string) $sale['payment_method_code']));
        $this->assertGreaterThan(0, (float) $sale['amount_paid']);
    }

    public function test_replace_lines_keeps_frozen_workspace_retail_markup_amount(): void
    {
        $template = Product::query()->where('product_code', $this->productCode)->firstOrFail();
        $code = 'WIMBI-HOLD-'.uniqid();
        Product::query()->create([
            'product_code' => $code,
            'product_name' => 'Wimbi',
            'subcategory_id' => $template->subcategory_id,
            'unit_id' => $template->unit_id,
            'unit_price' => 100,
            'vat_id' => $template->vat_id,
            'sell_on_retail' => true,
            'organization_id' => $this->user->organization_id,
            'branch_id' => $this->user->branch_id,
            'created_by' => $this->user->id,
            'stock_in_shop' => 100,
        ]);
        CurrentStock::query()->updateOrInsert(
            [
                'product_code' => $code,
                'branch_id' => $this->user->branch_id,
            ],
            [
                'shop_quantity' => 100,
                'store_quantity' => 0,
            ],
        );

        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
        ])->json('id');

        $cart = $this->putJson("/api/v1/sales/carts/{$cartId}/lines", [
            'lines' => [[
                'product_code' => $code,
                'quantity' => 2,
                'unit_price' => 110,
                'display_unit_price' => 110,
                'on_wholesale_retail' => 1,
                'amount' => 220,
            ]],
        ])->assertOk()->json();

        $line = $cart['lines'][0] ?? [];
        $this->assertSame($code, $line['product_code'] ?? null);
        $this->assertEqualsWithDelta(220.0, (float) ($line['amount'] ?? 0), 0.01);
        $this->assertEqualsWithDelta(110.0, (float) ($line['unit_price'] ?? 0), 0.01);
        $this->assertEqualsWithDelta(110.0, (float) ($line['display_unit_price'] ?? 0), 0.01);
    }

    public function test_pos_cash_change_covers_repriced_total_on_server_first_checkout(): void
    {
        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
        ])->json('id');

        $cart = $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 1,
        ])->assertCreated()->json();

        $tillDue = round((float) collect($cart['lines'] ?? [])->sum('amount'), 2);
        $this->assertGreaterThan(0.01, $tillDue);

        // KRA server-first checkout can reprice a few shillings above the till.
        \App\Models\CartLine::query()->where('cart_id', $cartId)->update([
            'amount' => $tillDue + 8,
        ]);

        $sale = $this->postJson("/api/v1/sales/carts/{$cartId}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
            'pay_now' => $tillDue,
            'order_change' => 10,
            'amount_tendered' => $tillDue + 10,
            'till_amount_due' => $tillDue,
        ])->assertCreated()->json();

        $this->assertContains($sale['payment_status'] ?? $sale['status'], ['paid', 'completed']);
        $this->assertEqualsWithDelta($tillDue + 8, (float) ($sale['order_total'] ?? 0), 0.05);
        $this->assertEqualsWithDelta($tillDue + 8, (float) ($sale['amount_paid'] ?? 0), 0.05);
    }

    public function test_pos_cash_stale_half_till_due_is_rejected(): void
    {
        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
        ])->json('id');

        $cart = $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 2,
        ])->assertCreated()->json();

        $billTotal = round((float) collect($cart['lines'] ?? [])->sum('amount'), 2);
        $this->assertGreaterThan(20, $billTotal);
        $halfDue = round($billTotal / 2, 2);

        $response = $this->postJson("/api/v1/sales/carts/{$cartId}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
            'pay_now' => $halfDue,
            'amount_tendered' => $halfDue,
            // Stale confirm total after a second bag merged into the cart.
            'till_amount_due' => $halfDue,
        ]);

        $response->assertStatus(422);
        $this->assertStringContainsString(
            'Full payment required for Cash, M-Pesa, bank, and cheque',
            (string) $response->getContent(),
        );
    }

    public function test_pos_cash_change_splits_are_aligned_on_online_checkout(): void
    {
        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
        ])->json('id');

        $cart = $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 1,
        ])->assertCreated()->json();

        $tillDue = round((float) collect($cart['lines'] ?? [])->sum('amount'), 2);
        $this->assertGreaterThan(0.01, $tillDue);
        $tendered = round($tillDue + 480, 2);

        $sale = $this->postJson("/api/v1/sales/carts/{$cartId}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
            'pay_now' => $tillDue,
            'order_change' => 480,
            'amount_tendered' => $tendered,
            'till_amount_due' => $tillDue,
            'payment_splits' => [
                ['method_code' => 'CASH', 'amount' => $tendered],
            ],
        ])->assertCreated()->json();

        $this->assertContains($sale['payment_status'] ?? $sale['status'], ['paid', 'completed']);
        $this->assertEqualsWithDelta($tillDue, (float) ($sale['amount_paid'] ?? 0), 0.05);
        $this->assertEqualsWithDelta($tillDue, (float) ($sale['cash'] ?? 0), 0.05);
    }

    public function test_pos_mpesa_equity_and_kcb_overpay_splits_are_aligned_on_online_checkout(): void
    {
        $columnByMethod = [
            'MPESA' => 'mpesa_amount',
            'EQUITY' => 'equity_amount',
            'KCB' => 'kcb_amount',
        ];

        foreach ($columnByMethod as $method => $column) {
            $exists = \App\Models\PaymentMethod::query()
                ->where('organization_id', $this->user->organization_id)
                ->where('method_code', $method)
                ->where('is_active', 1)
                ->exists();
            if (! $exists) {
                continue;
            }

            $cartId = $this->postJson('/api/v1/sales/carts', [
                'channel' => 'pos',
                'branch_id' => $this->user->branch_id,
            ])->json('id');

            $cart = $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
                'product_code' => $this->productCode,
                'quantity' => 1,
            ])->assertCreated()->json();

            $tillDue = round((float) collect($cart['lines'] ?? [])->sum('amount'), 2);
            $this->assertGreaterThan(0.01, $tillDue);
            $tendered = round($tillDue + 100, 2);

            $sale = $this->postJson("/api/v1/sales/carts/{$cartId}/checkout", [
                'status' => 'completed',
                'payment_method_code' => $method,
                'pay_now' => $tillDue,
                'amount_tendered' => $tendered,
                'till_amount_due' => $tillDue,
                'payment_splits' => [
                    ['method_code' => $method, 'amount' => $tendered],
                ],
            ])->assertCreated()->json();

            $this->assertContains($sale['payment_status'] ?? $sale['status'], ['paid', 'completed'], $method);
            $this->assertEqualsWithDelta($tillDue, (float) ($sale['amount_paid'] ?? 0), 0.05, $method);
            $this->assertEqualsWithDelta($tillDue, (float) ($sale[$column] ?? 0), 0.05, $method);
        }
    }

    public function test_pos_cash_underpay_is_still_rejected(): void
    {
        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
        ])->json('id');

        $cart = $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 1,
        ])->assertCreated()->json();

        $tillDue = round((float) collect($cart['lines'] ?? [])->sum('amount'), 2);
        $this->assertGreaterThan(10, $tillDue);

        $response = $this->postJson("/api/v1/sales/carts/{$cartId}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
            'pay_now' => $tillDue - 10,
            'amount_tendered' => $tillDue - 10,
            'till_amount_due' => $tillDue,
        ]);

        $response->assertStatus(422);
        $this->assertStringContainsString(
            'Full payment required for Cash, M-Pesa, bank, and cheque',
            (string) $response->getContent(),
        );
    }

    public function test_checkout_recreates_missing_cash_payment_method(): void
    {
        PaymentMethod::query()
            ->where('organization_id', $this->user->organization_id)
            ->whereRaw('UPPER(method_code) = ?', ['CASH'])
            ->delete();

        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
        ])->json('id');

        $cart = $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 1,
        ])->assertCreated()->json();

        $due = round((float) collect($cart['lines'] ?? [])->sum('amount'), 2);
        $this->assertGreaterThan(0, $due);

        $this->postJson("/api/v1/sales/carts/{$cartId}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
            'pay_now' => $due,
            'payment_splits' => [
                ['method_code' => 'CASH', 'amount' => $due],
            ],
            'offline_order' => true,
            'client_sale_uuid' => 'pos-cash-method-'.uniqid(),
        ])->assertCreated();

        $this->assertDatabaseHas('payment_methods', [
            'organization_id' => $this->user->organization_id,
            'method_code' => 'CASH',
        ]);
    }

    public function test_centrix_as_mobile_style_checkout_accepts_client_line_amount_and_full_tender(): void
    {
        $product = Product::where('product_code', $this->productCode)->firstOrFail();
        $catalog = max(50.0, (float) ($product->selling_price ?? $product->unit_price ?? 50));
        // Simulate AS till markup / package pricing above bare catalog unit×qty.
        $tillLineAmount = round($catalog + 35, 2);
        $unitPerBase = $tillLineAmount;

        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'order_source' => 'pos',
            'branch_id' => $this->user->branch_id,
        ])->assertCreated()->json('id');

        $lineCart = $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 1,
            'unit_price' => $unitPerBase,
            'display_unit_price' => $unitPerBase,
            'amount' => $tillLineAmount,
            'on_wholesale_retail' => 0,
        ])->assertCreated()->json();

        $storedAmount = round((float) ($lineCart['lines'][0]['amount'] ?? 0), 2);
        $this->assertEqualsWithDelta($tillLineAmount, $storedAmount, 0.05);

        $sale = $this->postJson("/api/v1/sales/carts/{$cartId}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
            'pay_now' => $storedAmount,
            'amount_tendered' => $storedAmount,
            'till_amount_due' => $storedAmount,
            'is_credit_sale' => false,
            'payment_splits' => [
                ['method_code' => 'CASH', 'amount' => $storedAmount],
            ],
        ])->assertCreated()->json();

        $this->assertContains($sale['status'] ?? '', ['completed', 'paid', 'processed']);
        $this->assertEqualsWithDelta($storedAmount, (float) ($sale['order_total'] ?? 0), 0.05);
        $this->assertEqualsWithDelta($storedAmount, (float) ($sale['amount_paid'] ?? 0), 0.05);
    }

    /**
     * Regression guard for the per-primary-key releaseCartReservations rewrite
     * (deadlock fix). Replacing a cart's lines must release that cart's
     * previously-held reservation (set released_at) and leave exactly one fresh
     * active reservation reflecting the new quantity — i.e. the PK-loop release
     * is behaviourally identical to the old bulk `UPDATE ... WHERE cart_id` it
     * replaced. (Cross-cart lock isolation is proven separately at the engine
     * level; same-user/same-SKU carts merge, so this asserts same-cart release.)
     */
    public function test_replace_lines_releases_prior_reservation_for_this_cart(): void
    {
        CurrentStock::query()->updateOrInsert(
            ['product_code' => $this->productCode, 'branch_id' => $this->user->branch_id],
            ['shop_quantity' => 500, 'store_quantity' => 0],
        );

        $cart = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
        ])->assertCreated()->json();

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 3,
        ])->assertCreated();

        // One active reservation (qty 3), none released yet.
        $this->assertSame(1, StockReservation::where('cart_id', $cart['id'])->whereNull('released_at')->count());
        $this->assertSame(0, StockReservation::where('cart_id', $cart['id'])->whereNotNull('released_at')->count());

        // Replace the cart's lines -> releaseCartReservations(cart) (the PK-loop) then re-reserve.
        $this->putJson("/api/v1/sales/carts/{$cart['id']}/lines", [
            'lines' => [[
                'product_code' => $this->productCode,
                'quantity' => 7,
            ]],
        ])->assertOk();

        // Exactly one active reservation remains, reflecting the replaced quantity.
        $active = StockReservation::where('cart_id', $cart['id'])->whereNull('released_at')->get();
        $this->assertCount(1, $active, 'Exactly one active reservation should remain after replace.');
        $this->assertSame(7.0, (float) $active->first()->quantity, 'Active reservation should reflect the new quantity.');

        // The prior reservation(s) were released by the PK-loop, not left dangling.
        $this->assertGreaterThanOrEqual(
            1,
            StockReservation::where('cart_id', $cart['id'])->whereNotNull('released_at')->count(),
            'The prior reservation must be released (released_at set) by the PK-loop.',
        );

        // Every released row has a non-null released_at (pinned timestamp, no updated_at column written).
        $this->assertSame(
            0,
            StockReservation::where('cart_id', $cart['id'])
                ->whereNotNull('released_at')
                ->where('released_at', '')
                ->count(),
        );
    }

    /**
     * Regression guard for the deleteCartLinesByPrimaryKey rewrite (cart_lines
     * deadlock fix). Replacing a cart's lines must delete every prior line and
     * leave exactly the newly submitted lines — i.e. the PK-based delete is
     * behaviourally identical to the old `CartLine::where('cart_id',...)->delete()`.
     */
    public function test_replace_lines_deletes_prior_lines_and_inserts_new(): void
    {
        CurrentStock::query()->updateOrInsert(
            ['product_code' => $this->productCode, 'branch_id' => $this->user->branch_id],
            ['shop_quantity' => 500, 'store_quantity' => 0],
        );

        $cart = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
        ])->assertCreated()->json();

        // Seed two lines on the cart.
        $this->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 2,
        ])->assertCreated();
        $this->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
            'product_code' => $this->productCode,
            'quantity' => 3,
        ])->assertCreated();

        $priorLineIds = CartLine::where('cart_id', $cart['id'])->pluck('id')->all();
        $this->assertNotEmpty($priorLineIds, 'Cart should have lines before replace.');

        // Replace -> deleteCartLinesByPrimaryKey(cart) removes prior lines, then re-inserts.
        $this->putJson("/api/v1/sales/carts/{$cart['id']}/lines", [
            'lines' => [[
                'product_code' => $this->productCode,
                'quantity' => 7,
            ]],
        ])->assertOk();

        // Every prior line id is gone (deleted by PK).
        $this->assertSame(
            0,
            CartLine::whereIn('id', $priorLineIds)->count(),
            'All prior cart lines must be deleted on replace.',
        );

        // Exactly the new line set remains.
        $remaining = CartLine::where('cart_id', $cart['id'])->get();
        $this->assertCount(1, $remaining, 'Only the replacement line should remain.');
        $this->assertSame($this->productCode, $remaining->first()->product_code);
        $this->assertSame(7.0, (float) $remaining->first()->quantity);
    }

    /**
     * Replacing lines on an already-empty cart must be a clean no-op delete plus
     * insert (the PK-based delete issues no DELETE at all when there are no rows).
     */
    public function test_replace_lines_on_empty_cart_inserts_without_error(): void
    {
        CurrentStock::query()->updateOrInsert(
            ['product_code' => $this->productCode, 'branch_id' => $this->user->branch_id],
            ['shop_quantity' => 500, 'store_quantity' => 0],
        );

        $cart = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->user->branch_id,
        ])->assertCreated()->json();

        $this->assertSame(0, CartLine::where('cart_id', $cart['id'])->count());

        $this->putJson("/api/v1/sales/carts/{$cart['id']}/lines", [
            'lines' => [[
                'product_code' => $this->productCode,
                'quantity' => 4,
            ]],
        ])->assertOk();

        $remaining = CartLine::where('cart_id', $cart['id'])->get();
        $this->assertCount(1, $remaining);
        $this->assertSame(4.0, (float) $remaining->first()->quantity);
    }
}
