<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class ServicePaymentRuleTest extends TestCase
{
    use RefreshesErpDatabase;

    public function test_service_payment_rules_calculate_band_unit_and_level_pay(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);
        $organization = Organization::query()->findOrFail($user->organization_id);
        $this->enableServiceSales($organization);

        $levels = $this->getJson('/api/v1/sales/service-laborer-levels')->assertOk()->json('data');
        $proId = (int) collect($levels)->firstWhere('name', 'Pro')['id'];
        $internId = (int) collect($levels)->firstWhere('name', 'Intern')['id'];

        $pro = $this->postJson('/api/v1/sales/service-laborers', [
            'full_name' => 'Ken Pro',
            'phone' => '0700000101',
            'id_number' => '10101010',
            'level_id' => $proId,
        ])->assertCreated()->json('data');
        $intern = $this->postJson('/api/v1/sales/service-laborers', [
            'full_name' => 'Ann Intern',
            'phone' => '0700000102',
            'id_number' => '20202020',
            'level_id' => $internId,
        ])->assertCreated()->json('data');

        $created = $this->postJson('/api/v1/sales/service-payment-rules/services', [
            'product_name' => 'Take away stickers',
            'unit_price' => 1200,
        ])->assertCreated()
            ->assertJsonPath('data.unit_id', null)
            ->json('data');
        $takeAwayCode = $created['product_code'];

        $this->postJson('/api/v1/sales/service-payment-rules', [
            'product_code' => $takeAwayCode,
            'calc_type' => 'price_band',
            'lines' => [
                ['min_price' => 0, 'max_price' => 1500, 'amount' => 100],
                ['min_price' => 1500.01, 'max_price' => 3000, 'amount' => 200],
                ['min_price' => 3000.01, 'amount' => 400],
            ],
        ])->assertCreated()
            ->assertJsonPath('data.calc_type', 'price_band');

        $listed = $this->getJson('/api/v1/sales/service-payment-rules')->assertOk()->json('data');
        $this->assertNotEmpty(collect($listed)->firstWhere('product_code', $takeAwayCode)['payment_rule']);

        $this->checkoutService($user, $takeAwayCode, [
            ['service_laborer_id' => $pro['id']],
        ]);
        $this->assertDatabaseHas('service_laborer_earnings', [
            'service_laborer_id' => $pro['id'],
            'amount' => 100,
        ]);

        $this->patchJson('/api/v1/products/'.$takeAwayCode, [
            'unit_price' => 2200,
        ])->assertOk();
        $this->checkoutService($user, $takeAwayCode, [
            ['service_laborer_id' => $pro['id']],
        ]);
        $this->assertSame(300.0, (float) \Illuminate\Support\Facades\DB::table('service_laborer_earnings')
            ->where('service_laborer_id', $pro['id'])
            ->whereNull('reversed_at')
            ->sum('amount'));

        $tintCode = 'TINT-SVC-'.uniqid();
        $this->postJson('/api/v1/products', [
            'product_code' => $tintCode,
            'product_name' => 'Side ceramic tint',
            'subcategory_id' => 1,
            'unit_price' => 1000,
            'vat_id' => 1,
            'is_service' => true,
            'branch_id' => $user->branch_id,
        ])->assertCreated()
            ->assertJsonPath('data.unit_id', null);

        $this->postJson('/api/v1/sales/service-payment-rules', [
            'product_code' => $tintCode,
            'calc_type' => 'per_unit',
            'unit_label' => 'mirror',
            'lines' => [
                ['level_id' => $proId, 'amount' => 100],
                ['level_id' => $internId, 'amount' => 50],
            ],
        ])->assertCreated();

        $quote = $this->postJson('/api/v1/sales/service-payment-rules/quote', [
            'product_code' => $tintCode,
            'quantity' => 1,
            'unit_price' => 1000,
            'branch_id' => $user->branch_id,
            'service_casuals' => [
                ['service_laborer_id' => $pro['id']],
                ['service_laborer_id' => $intern['id']],
            ],
        ])->assertOk();
        $this->assertSame(150.0, (float) $quote->json('data.total'));
        $this->assertSame(100.0, (float) $quote->json('data.casuals.0.amount'));
        $this->assertSame(50.0, (float) $quote->json('data.casuals.1.amount'));

        $this->postJson('/api/v1/sales/service-payment-rules/quote', [
            'product_code' => $tintCode,
            'quantity' => 2,
            'unit_price' => 1000,
            'branch_id' => $user->branch_id,
            'service_casuals' => [
                ['service_laborer_id' => $pro['id']],
            ],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('quantity');

        $singleCasualQuote = $this->postJson('/api/v1/sales/service-payment-rules/quote', [
            'product_code' => $tintCode,
            'quantity' => 1,
            'unit_price' => 1000,
            'branch_id' => $user->branch_id,
            'service_casuals' => [
                ['service_laborer_id' => $pro['id']],
            ],
        ])->assertOk();
        $this->assertSame(150.0, (float) $singleCasualQuote->json('data.total'));
        $this->assertSame(150.0, (float) $singleCasualQuote->json('data.casuals.0.amount'));

        $this->checkoutService($user, $tintCode, [
            ['service_laborer_id' => $pro['id']],
            ['service_laborer_id' => $intern['id']],
        ]);
        $this->assertDatabaseHas('service_laborer_earnings', [
            'service_laborer_id' => $intern['id'],
            'amount' => 50,
        ]);

        $this->checkoutService($user, $tintCode, [
            ['service_laborer_id' => $pro['id']],
        ]);
        $this->assertDatabaseHas('service_laborer_earnings', [
            'service_laborer_id' => $pro['id'],
            'amount' => 150,
        ]);

        $wrap = $this->postJson('/api/v1/sales/service-payment-rules/services', [
            'product_name' => 'Wrap labour',
            'unit_price' => 10000,
        ])->assertCreated()->json('data');
        $this->postJson('/api/v1/sales/service-payment-rules', [
            'product_code' => $wrap['product_code'],
            'calc_type' => 'flat',
            'pay_now' => true,
            'lines' => [
                ['amount' => 10000],
            ],
        ])->assertCreated()
            ->assertJsonPath('data.pay_now', true);

        $this->checkoutService($user, $wrap['product_code'], [
            ['service_laborer_id' => $pro['id']],
        ]);
        $this->assertSame(10550.0, (float) \Illuminate\Support\Facades\DB::table('service_laborer_earnings')
            ->where('service_laborer_id', $pro['id'])
            ->whereNull('reversed_at')
            ->sum('amount'));
        $this->assertDatabaseHas('service_laborer_earnings', [
            'service_laborer_id' => $pro['id'],
            'amount' => 10000,
        ]);

        $invalidCart = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $user->branch_id,
        ])->assertCreated()->json();
        $this->postJson("/api/v1/sales/carts/{$invalidCart['id']}/lines", [
            'product_code' => $tintCode,
            'quantity' => 2,
            'service_casuals' => [
                ['service_laborer_id' => $pro['id']],
            ],
        ])->assertCreated();
        $this->postJson("/api/v1/sales/carts/{$invalidCart['id']}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('quantity');
    }

    public function test_organization_wide_casual_can_save_level_and_receive_configured_service_pay(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);
        $organization = Organization::query()->findOrFail($user->organization_id);
        $this->enableServiceSales($organization);

        $levels = $this->getJson('/api/v1/sales/service-laborer-levels')
            ->assertOk()
            ->json('data');
        $proId = (int) collect($levels)->firstWhere('name', 'Pro')['id'];
        $laborer = $this->postJson('/api/v1/sales/service-laborers', [
            'full_name' => 'Organization-wide Ken',
            'is_org_wide' => true,
            'branch_ids' => [],
        ])->assertCreated()->json('data');

        $this->patchJson('/api/v1/sales/service-laborers/'.$laborer['id'], [
            'full_name' => 'Organization-wide Ken',
            'level_id' => $proId,
            'is_org_wide' => true,
            'branch_ids' => [],
        ])->assertOk()
            ->assertJsonPath('data.is_org_wide', true)
            ->assertJsonPath('data.level_id', $proId)
            ->assertJsonPath('data.branch_ids', []);

        $service = $this->postJson('/api/v1/sales/service-payment-rules/services', [
            'product_name' => 'Organization-wide casual test service',
            'unit_price' => 1000,
        ])->assertCreated()->json('data');
        $this->postJson('/api/v1/sales/service-payment-rules', [
            'product_code' => $service['product_code'],
            'calc_type' => 'flat',
            'lines' => [
                ['level_id' => $proId, 'amount' => 250],
            ],
        ])->assertCreated();

        $quote = $this->postJson('/api/v1/sales/service-payment-rules/quote', [
            'product_code' => $service['product_code'],
            'quantity' => 1,
            'unit_price' => 1000,
            'branch_id' => $user->branch_id,
            'service_casuals' => [
                ['service_laborer_id' => $laborer['id']],
            ],
        ])->assertOk();
        $this->assertSame(250.0, (float) $quote->json('data.total'));
        $this->assertSame(
            250.0,
            (float) $quote->json('data.casuals.0.amount'),
        );
    }

    private function checkoutService(User $user, string $serviceCode, array $casuals, float $quantity = 1): void
    {
        $cart = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $user->branch_id,
        ])->assertCreated()->json();
        $this->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
            'product_code' => $serviceCode,
            'quantity' => $quantity,
            'service_casuals' => $casuals,
        ])->assertCreated();
        $this->postJson("/api/v1/sales/carts/{$cart['id']}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
        ])->assertCreated();
    }

    private function enableServiceSales(Organization $organization): void
    {
        $enabledModules = is_array($organization->enabled_modules) ? $organization->enabled_modules : [];
        $enabledModules['service_sales'] = true;
        $settings = is_array($organization->module_settings) ? $organization->module_settings : [];
        $sales = is_array($settings['sales'] ?? null) ? $settings['sales'] : [];
        $sales['service_sales_enabled'] = true;
        $sales['casual_earnings_enabled'] = true;
        $settings['sales'] = $sales;
        $organization->update([
            'enabled_modules' => $enabledModules,
            'module_settings' => $settings,
        ]);
    }
}
