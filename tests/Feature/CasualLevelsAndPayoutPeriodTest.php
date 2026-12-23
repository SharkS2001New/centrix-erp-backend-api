<?php

namespace Tests\Feature;

use App\Models\ExpenseGroup;
use App\Models\Organization;
use App\Models\PaymentMethod;
use App\Models\Uom;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class CasualLevelsAndPayoutPeriodTest extends TestCase
{
    use RefreshesErpDatabase;

    public function test_service_sale_splits_casual_pay_by_level_and_custom_period_payout(): void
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
            'phone' => '0700000001',
            'id_number' => '11111111',
            'level_id' => $proId,
        ])->assertCreated()->json('data');
        $intern = $this->postJson('/api/v1/sales/service-laborers', [
            'full_name' => 'Ann Intern',
            'phone' => '0700000002',
            'id_number' => '22222222',
            'level_id' => $internId,
        ])->assertCreated()->json('data');
        $secondPro = $this->postJson('/api/v1/sales/service-laborers', [
            'full_name' => 'Pat Pro',
            'phone' => '0700000003',
            'id_number' => '33333333',
            'level_id' => $proId,
        ])->assertCreated()->json('data');

        $uom = Uom::query()->where('organization_id', $user->organization_id)->first()
            ?? Uom::query()->create([
                'organization_id' => $user->organization_id,
                'uom_name' => 'service',
                'uom_code' => 'SVC'.substr(uniqid(), -4),
            ]);
        $serviceCode = 'CASUAL-SVC-'.uniqid();
        $this->postJson('/api/v1/products', [
            'product_code' => $serviceCode,
            'product_name' => 'Wash and set',
            'subcategory_id' => 1,
            'unit_id' => $uom->id,
            'unit_price' => 1500,
            'vat_id' => 1,
            'is_service' => true,
            'branch_id' => $user->branch_id,
            'service_casual_rates' => [
                ['level_id' => $proId, 'amount' => 100],
                ['level_id' => $internId, 'amount' => 50],
            ],
        ])->assertCreated()
            ->assertJsonPath('service_casual_rates.0.amount', 100);

        $this->checkoutService($user, $serviceCode, [
            ['service_laborer_id' => $pro['id']],
            ['service_laborer_id' => $intern['id']],
        ]);
        $this->assertDatabaseHas('service_laborer_earnings', [
            'service_laborer_id' => $pro['id'],
            'amount' => 100,
        ]);
        $this->assertDatabaseHas('service_laborer_earnings', [
            'service_laborer_id' => $intern['id'],
            'amount' => 50,
        ]);

        $this->checkoutService($user, $serviceCode, [
            ['service_laborer_id' => $pro['id']],
            ['service_laborer_id' => $secondPro['id']],
        ]);
        $this->assertSame(150.0, (float) \Illuminate\Support\Facades\DB::table('service_laborer_earnings')
            ->where('service_laborer_id', $pro['id'])
            ->whereNull('reversed_at')
            ->sum('amount'));
        $this->assertDatabaseHas('service_laborer_earnings', [
            'service_laborer_id' => $secondPro['id'],
            'amount' => 50,
        ]);

        $today = now()->toDateString();
        $summary = $this->getJson(
            '/api/v1/sales/service-laborer-payments?period_start='.$today.'&period_end='.$today.'&branch_id='.$user->branch_id,
        )->assertOk();
        $ken = collect($summary->json('data'))->firstWhere('laborer_id', $pro['id']);
        $this->assertSame(150.0, (float) $ken['available_to_pay']);
        $this->assertSame('11111111', $ken['id_number']);

        $expenseGroupId = (int) ExpenseGroup::query()->where('organization_id', $user->organization_id)->value('id');
        $paymentMethodId = (int) PaymentMethod::query()
            ->where('organization_id', $user->organization_id)
            ->forBranch((int) $user->branch_id)
            ->value('id');

        $this->postJson('/api/v1/sales/service-laborer-payments/payouts', [
            'branch_id' => $user->branch_id,
            'period_start' => $today,
            'period_end' => $today,
            'paid_on' => $today,
            'expense_group_id' => $expenseGroupId,
            'payment_method_id' => $paymentMethodId,
        ])->assertCreated();

        $after = $this->getJson(
            '/api/v1/sales/service-laborer-payments?period_start='.$today.'&period_end='.$today.'&branch_id='.$user->branch_id,
        )->assertOk();
        $this->assertSame(0.0, (float) $after->json('summary.available_to_pay'));
    }

    private function checkoutService(User $user, string $serviceCode, array $casuals): void
    {
        $cart = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $user->branch_id,
        ])->assertCreated()->json();
        $this->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
            'product_code' => $serviceCode,
            'quantity' => 1,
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
