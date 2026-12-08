<?php

namespace Tests\Feature;

use App\Models\CurrentStock;
use App\Models\Organization;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Uom;
use App\Models\User;
use App\Services\OrganizationPlatformConfigService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class ProductMixturesCartTest extends TestCase
{
    use RefreshesErpDatabase {
        refreshDatabase as protected refreshErpDatabase;
    }

    protected User $user;

    protected ?string $testPublicStoragePath = null;

    public function refreshDatabase(): void
    {
        $this->testPublicStoragePath = sys_get_temp_dir()
            .'/centrix-mixtures-'.getmypid().'-'.spl_object_id($this);
        config([
            'filesystems.disks.public' => [
                'driver' => 'local',
                'root' => $this->testPublicStoragePath,
                'throw' => false,
                'report' => false,
            ],
        ]);
        Storage::forgetDisk('public');
        $this->refreshErpDatabase();
    }

    protected function tearDown(): void
    {
        if ($this->testPublicStoragePath !== null) {
            File::deleteDirectory($this->testPublicStoragePath);
        }
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($this->user);
    }

    public function test_mixture_endpoint_is_rejected_when_organization_setting_is_off(): void
    {
        $this->setMixturesEnabled(false);
        $cartId = $this->createCart();

        $this->postJson("/api/v1/sales/carts/{$cartId}/mixtures", [
            'components' => [
                ['product_code' => 'FIRST', 'amount' => 100],
                ['product_code' => 'SECOND', 'amount' => 50],
            ],
        ])->assertUnprocessable()
            ->assertJsonFragment([
                'message' => 'Product mixtures are not enabled for this organization.',
            ]);
    }

    public function test_platform_mixture_setting_defaults_off_and_round_trips(): void
    {
        $organization = Organization::findOrFail($this->user->organization_id);
        $settings = $organization->module_settings ?? [];
        unset($settings['sales']['enable_product_mixtures']);
        $organization->update(['module_settings' => $settings]);
        $organization->refresh();
        $service = app(OrganizationPlatformConfigService::class);

        $this->assertFalse($service->salesPlatformConfigForOrganization($organization)['enable_product_mixtures']);

        $service->applySalesPlatformConfig($organization, ['enable_product_mixtures' => true]);

        $this->assertTrue(
            $service->salesPlatformConfigForOrganization($organization)['enable_product_mixtures'],
        );
    }

    public function test_mixture_total_uses_first_component_minimum(): void
    {
        $this->setMixturesEnabled(true);
        $first = $this->createAmountProduct('Mixture first', 100);
        $second = $this->createAmountProduct('Mixture second', 500);
        $cartId = $this->createCart();

        $response = $this->postJson("/api/v1/sales/carts/{$cartId}/mixtures", [
            'components' => [
                ['product_code' => $first->product_code, 'amount' => 100],
                ['product_code' => $second->product_code, 'amount' => 50],
            ],
        ])->assertCreated()
            ->assertJsonCount(2, 'lines')
            ->json();

        $this->assertNotEmpty($response['lines'][0]['mixture_group_id']);
        $this->assertSame(
            $response['lines'][0]['mixture_group_id'],
            $response['lines'][1]['mixture_group_id'],
        );
        $this->assertEquals(150.0, array_sum(array_map(
            static fn (array $line): float => (float) $line['amount'],
            $response['lines'],
        )));
    }

    public function test_mixture_intermediary_components_use_package_price(): void
    {
        $this->setMixturesEnabled(true);
        $organization = Organization::findOrFail($this->user->organization_id);
        $settings = $organization->module_settings ?? [];
        $settings['sales']['sales_rep_stock_enabled'] = true;
        $settings['sales']['enable_pos_order_edit'] = true;
        $organization->update(['module_settings' => $settings]);
        $first = $this->createAmountProduct('Intermediary mixture first', 100);
        $second = $this->createAmountProduct('Retail mixture second', 100);
        $first->update(['intermediary_wholesale_price' => 120]);
        $cartId = $this->createCart();

        $cart = $this->postJson("/api/v1/sales/carts/{$cartId}/mixtures", [
            'components' => [
                ['product_code' => $first->product_code, 'amount' => 100, 'price_basis' => 'intermediary', 'expected_quantity' => 2.5],
                ['product_code' => $second->product_code, 'amount' => 50],
            ],
        ])->assertCreated()->json();

        $this->assertEquals(2.5, (float) $cart['lines'][0]['quantity']);
        $this->assertEquals(1.5, (float) $cart['lines'][1]['quantity']);
        $this->assertSame('intermediary', $cart['lines'][0]['price_basis']);
        $this->assertNull($cart['lines'][1]['price_basis']);
        $this->postJson("/api/v1/sales/carts/{$cartId}/mixtures", [
            'components' => [
                ['product_code' => $first->product_code, 'amount' => 100, 'price_basis' => 'intermediary', 'expected_quantity' => 3],
                ['product_code' => $second->product_code, 'amount' => 50],
            ],
        ])->assertUnprocessable();
        $sale = $this->postJson("/api/v1/sales/carts/{$cartId}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
        ])->assertCreated()->json();
        $restored = $this->postJson("/api/v1/sales/orders/{$sale['id']}/restore-to-cart", [
            'replace' => true,
        ])->assertOk()->json();
        $this->assertSame('intermediary', $restored['lines'][0]['price_basis']);
        $this->assertNotEmpty($restored['lines'][0]['mixture_group_id']);
        $this->assertSame($restored['lines'][0]['mixture_group_id'], $restored['lines'][1]['mixture_group_id']);
    }

    public function test_intermediary_price_is_authoritative_and_separate_through_checkout(): void
    {
        $organization = Organization::findOrFail($this->user->organization_id);
        $settings = $organization->module_settings ?? [];
        $settings['sales']['sales_rep_stock_enabled'] = true;
        $settings['sales']['enable_pos_order_edit'] = true;
        $settings['inventory']['reserve_stock_on_cart'] = false;
        $organization->update(['module_settings' => $settings]);
        $template = Product::firstOrFail();
        $uom = Uom::query()->create([
            'uom_type' => 'carton',
            'full_name' => 'carton',
            'conversion_factor' => 12,
            'small_packaging_label' => 'piece',
            'uses_small_packaging' => true,
            'organization_id' => $this->user->organization_id,
            'created_by' => $this->user->id,
        ]);
        $product = Product::query()->create([
            'product_code' => 'PRICE-'.uniqid(),
            'product_name' => 'Price selection test',
            'subcategory_id' => $template->subcategory_id,
            'unit_id' => $uom->id,
            'vat_id' => $template->vat_id,
            'unit_price' => 100,
            'intermediary_wholesale_price' => 60,
            'manage_stock' => false,
            'organization_id' => $this->user->organization_id,
            'created_by' => $this->user->id,
        ]);
        $factor = 12;

        $cart = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'order_source' => 'mobile',
            'branch_id' => $this->user->branch_id,
            'lines' => [
                ['product_code' => $product->product_code, 'quantity' => $factor, 'amount' => 100],
                ['product_code' => $product->product_code, 'quantity' => $factor, 'amount' => 60, 'price_basis' => 'intermediary'],
            ],
        ])->assertCreated()->assertJsonCount(2, 'lines')->json();
        $this->assertSame('intermediary', $cart['lines'][1]['price_basis']);
        $this->assertEquals(60, $cart['lines'][1]['amount']);

        $this->patchJson("/api/v1/sales/carts/{$cart['id']}/lines/{$cart['lines'][1]['update_code']}", [
            'quantity' => 2 * $factor,
            'amount' => 1,
        ])->assertUnprocessable();
        $updated = $this->patchJson("/api/v1/sales/carts/{$cart['id']}/lines/{$cart['lines'][1]['update_code']}", [
            'quantity' => 2 * $factor,
            'amount' => 120,
        ])->assertOk()->assertJsonCount(2, 'lines')->json();
        $this->assertEquals(120, $updated['lines'][1]['amount']);
        $sale = $this->postJson("/api/v1/sales/carts/{$cart['id']}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
        ])->assertCreated()->json();
        $this->assertDatabaseHas('sale_items', [
            'sale_id' => $sale['id'],
            'product_code' => $product->product_code,
            'price_basis' => 'intermediary',
            'amount' => 120,
        ]);
        $restored = $this->postJson("/api/v1/sales/orders/{$sale['id']}/restore-to-cart", [
            'replace' => true,
        ])->assertOk()->json();
        $this->assertSame('intermediary', $restored['lines'][1]['price_basis']);

        $product->update(['intermediary_wholesale_price' => null]);
        $this->putJson("/api/v1/sales/carts/{$restored['id']}/lines", [
            'lines' => [
                ['product_code' => $product->product_code, 'quantity' => $factor, 'price_basis' => 'intermediary'],
            ],
        ])->assertUnprocessable();
        $product->update(['intermediary_wholesale_price' => 60]);
        $settings['sales']['sales_rep_stock_enabled'] = false;
        $organization->update(['module_settings' => $settings]);
        $this->putJson("/api/v1/sales/carts/{$restored['id']}/lines", [
            'lines' => [
                ['product_code' => $product->product_code, 'quantity' => $factor, 'price_basis' => 'intermediary'],
            ],
        ])->assertUnprocessable();
    }

    public function test_mixture_checkout_deducts_stock_for_each_component_quantity(): void
    {
        $this->setMixturesEnabled(true);
        $first = $this->createAmountProduct('Stock managed mixture first', 100, true);
        $second = $this->createAmountProduct('Stock managed mixture second', 500, true);
        $cartId = $this->createCart();

        $cart = $this->postJson("/api/v1/sales/carts/{$cartId}/mixtures", [
            'components' => [
                ['product_code' => $first->product_code, 'amount' => 100],
                ['product_code' => $second->product_code, 'amount' => 50],
            ],
        ])->assertCreated()
            ->assertJsonCount(2, 'lines')
            ->json();

        $this->assertEquals(3.0, (float) $cart['lines'][0]['quantity']);
        $this->assertEquals(0.3, (float) $cart['lines'][1]['quantity']);
        $this->assertDatabaseHas('stock_reservations', [
            'cart_id' => $cartId,
            'product_code' => $first->product_code,
            'quantity' => 3,
            'released_at' => null,
        ]);
        $secondReservationQuantity = DB::table('stock_reservations')
            ->where('cart_id', $cartId)
            ->where('product_code', $second->product_code)
            ->whereNull('released_at')
            ->value('quantity');
        $this->assertEqualsWithDelta(0.3, (float) $secondReservationQuantity, 0.00001);

        $sale = $this->postJson("/api/v1/sales/carts/{$cartId}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
        ])->assertCreated()->json();

        $saleItems = DB::table('sale_items')
            ->where('sale_id', $sale['id'])
            ->orderBy('line_no')
            ->get();
        $this->assertCount(2, $saleItems);
        $this->assertSame(
            $saleItems[0]->mixture_group_id,
            $saleItems[1]->mixture_group_id,
        );
        $this->assertEquals(1, (int) Sale::query()->findOrFail($sale['id'])->stock_balanced);

        $this->assertDatabaseHas('inventory_transactions', [
            'product_code' => $first->product_code,
            'transaction_type' => 'POS_SALE',
            'reference_type' => 'sale',
            'reference_id' => $sale['id'],
            'quantity_change' => -3,
        ]);
        $secondSaleMovement = DB::table('inventory_transactions')
            ->where('product_code', $second->product_code)
            ->where('transaction_type', 'POS_SALE')
            ->where('reference_type', 'sale')
            ->where('reference_id', $sale['id'])
            ->value('quantity_change');
        $this->assertEqualsWithDelta(-0.3, (float) $secondSaleMovement, 0.00001);
        $this->assertEquals(97.0, (float) CurrentStock::query()
            ->where('product_code', $first->product_code)
            ->where('branch_id', $this->user->branch_id)
            ->value('shop_quantity'));
        $this->assertEquals(99.7, (float) CurrentStock::query()
            ->where('product_code', $second->product_code)
            ->where('branch_id', $this->user->branch_id)
            ->value('shop_quantity'));
    }

    public function test_checkout_rejects_mixture_if_organization_setting_was_disabled(): void
    {
        $this->setMixturesEnabled(true);
        $first = $this->createAmountProduct('Mixture setting first', 100);
        $second = $this->createAmountProduct('Mixture setting second', 500);
        $cartId = $this->createCart();

        $mixture = $this->postJson("/api/v1/sales/carts/{$cartId}/mixtures", [
            'components' => [
                ['product_code' => $first->product_code, 'amount' => 100],
                ['product_code' => $second->product_code, 'amount' => 50],
            ],
        ])->assertCreated()->json();

        $this->setMixturesEnabled(false);

        $this->postJson("/api/v1/sales/carts/{$cartId}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
        ])->assertUnprocessable()
            ->assertJsonFragment([
                'message' => 'Product mixtures are not enabled for this organization.',
            ]);

        $this->assertDatabaseHas('cart_lines', [
        'cart_id' => $cartId,
        'mixture_group_id' => $mixture['lines'][0]['mixture_group_id'],
        ]);
    }

    public function test_regular_amount_sale_cannot_override_a_below_minimum_total(): void
    {
        $this->setMixturesEnabled(false);
        $product = $this->createAmountProduct('Standalone amount product', 100);
        $cartId = $this->createCart();

        $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $product->product_code,
            'quantity' => 3,
            'amount' => 95,
            'on_wholesale_retail' => true,
        ])->assertUnprocessable()
            ->assertJsonFragment([
                'message' => 'The sale amount for Standalone amount product must be at least 100.00.',
            ]);
    }

    private function setMixturesEnabled(bool $enabled): void
    {
        $organization = Organization::findOrFail($this->user->organization_id);
        $settings = $organization->module_settings ?? [];
        $settings['sales']['enable_product_mixtures'] = $enabled;
        $organization->update(['module_settings' => $settings]);
    }

    private function createCart(): int
    {
        return (int) $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'order_source' => 'pos',
            'branch_id' => $this->user->branch_id,
        ])->assertCreated()->json('id');
    }

    private function createAmountProduct(
        string $name,
        float $minimum,
        bool $manageStock = false,
    ): Product
    {
        $uom = Uom::query()->create([
            'conversion_factor' => 3,
            'full_name' => 'Bottle',
            'measure_name' => 'ml',
            'small_packaging_label' => 'ml',
            'uom_type' => 'bottle',
            'organization_id' => $this->user->organization_id,
            'created_by' => $this->user->id,
        ]);
        $response = $this->postJson('/api/v1/products', [
            'product_code' => 'MIXTURE-'.strtoupper(uniqid()),
            'product_name' => $name,
            'subcategory_id' => 1,
            'unit_id' => $uom->id,
            'unit_price' => null,
            'vat_id' => 1,
            'sell_on_retail' => true,
            'sell_by_amount' => true,
            'manage_stock' => $manageStock,
            'sell_by_amount_quantity' => 3,
            'sell_by_amount_price' => $minimum,
            'opening_stock' => $manageStock
                ? [
                    'branch_id' => $this->user->branch_id,
                    'shop_quantity' => 100,
                ]
                : null,
        ])->assertCreated();

        return Product::query()->where('product_code', $response->json('product_code'))->firstOrFail();
    }
}
