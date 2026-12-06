<?php

namespace Tests\Feature;

use App\Models\PlatformSubscription;
use App\Models\Product;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class ProductInlinePriceUpdateTest extends TestCase
{
    use RefreshesErpDatabase;

    private function setSalesRepStockEnabled(User $user, bool $enabled): void
    {
        $organization = $user->organization()->firstOrFail();
        $settings = $organization->module_settings ?? [];
        $settings['sales']['sales_rep_stock_enabled'] = $enabled;
        $organization->update(['module_settings' => $settings]);
    }

    protected function ensureActiveSubscription(User $user): void
    {
        if (! $user->organization_id) {
            return;
        }

        PlatformSubscription::query()->firstOrCreate(
            ['organization_id' => $user->organization_id],
            [
                'status' => 'active',
                'current_period_start' => now()->subMonth()->toDateString(),
                'current_period_end' => now()->addYear()->toDateString(),
                'renewal_price' => 0,
                'amount' => 0,
                'currency' => 'KES',
            ],
        );
    }

    public function test_update_unit_price_without_sending_vat_id(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        $this->ensureActiveSubscription($user);
        Sanctum::actingAs($user);

        $code = 'PRICE-INLINE-'.uniqid();
        Product::query()->create([
            'product_code' => $code,
            'product_name' => 'Inline Price Item',
            'subcategory_id' => 1,
            'unit_id' => 1,
            'unit_price' => 1000,
            'vat_id' => 1,
            'organization_id' => $user->organization_id,
            'created_by' => $user->id,
        ]);

        $this->putJson('/api/v1/products/'.rawurlencode($code), [
            'unit_price' => 1900,
        ])
            ->assertOk()
            ->assertJsonPath('unit_price', 1900)
            ->assertJsonPath('vat_id', 1);

        $this->assertDatabaseHas('products', [
            'product_code' => $code,
            'unit_price' => 1900,
            'vat_id' => 1,
        ]);
    }

    public function test_intermediary_price_is_hidden_and_write_gated_by_organization_setting(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        $this->ensureActiveSubscription($user);
        $this->setSalesRepStockEnabled($user, false);
        Sanctum::actingAs($user);

        $code = 'INTERMEDIARY-PRICE-'.uniqid();
        Product::query()->create([
            'product_code' => $code,
            'product_name' => 'Intermediary Price Item',
            'subcategory_id' => 1,
            'unit_id' => 1,
            'unit_price' => 100,
            'intermediary_wholesale_price' => 75,
            'vat_id' => 1,
            'organization_id' => $user->organization_id,
            'created_by' => $user->id,
        ]);

        $this->getJson('/api/v1/products/'.rawurlencode($code))
            ->assertOk()
            ->assertJsonMissingPath('intermediary_wholesale_price');

        $this->putJson('/api/v1/products/'.rawurlencode($code), [
            'intermediary_wholesale_price' => 60,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['intermediary_wholesale_price']);

        $this->putJson('/api/v1/products/'.rawurlencode($code), [
            'intermediary_wholesale_price' => null,
        ])->assertOk()
            ->assertJsonMissingPath('intermediary_wholesale_price');

        $this->assertDatabaseHas('products', [
            'product_code' => $code,
            'intermediary_wholesale_price' => 75,
        ]);

        $this->setSalesRepStockEnabled($user, true);
        $this->putJson('/api/v1/products/'.rawurlencode($code), [
            'intermediary_wholesale_price' => 60,
        ])->assertOk()
            ->assertJsonPath('intermediary_wholesale_price', 60);

        $this->setSalesRepStockEnabled($user, false);
        $this->getJson('/api/v1/products/'.rawurlencode($code))
            ->assertOk()
            ->assertJsonMissingPath('intermediary_wholesale_price');
        $this->putJson('/api/v1/products/'.rawurlencode($code), [
            'intermediary_wholesale_price' => 50,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['intermediary_wholesale_price']);
        $this->assertDatabaseHas('products', [
            'product_code' => $code,
            'intermediary_wholesale_price' => 60,
        ]);
    }
}
