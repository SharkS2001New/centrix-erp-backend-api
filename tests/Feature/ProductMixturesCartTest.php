<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Product;
use App\Models\Uom;
use App\Models\User;
use App\Services\OrganizationPlatformConfigService;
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

    private function createAmountProduct(string $name, float $minimum): Product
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
            'sell_by_amount_quantity' => 3,
            'sell_by_amount_price' => $minimum,
        ])->assertCreated();

        return Product::query()->where('product_code', $response->json('product_code'))->firstOrFail();
    }
}
