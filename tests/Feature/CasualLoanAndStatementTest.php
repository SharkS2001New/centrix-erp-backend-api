<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\PaymentMethod;
use App\Models\ServiceLaborer;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class CasualLoanAndStatementTest extends TestCase
{
    use RefreshesErpDatabase;

    public function test_same_day_payout_loan_and_statements_follow_the_casual(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);
        $organization = Organization::query()->findOrFail($user->organization_id);
        $this->enableServiceSales($organization);
        $branchId = (int) $user->branch_id;
        $laborer = $this->createLaborer($user, 'Ken', $branchId);
        $paymentMethodId = (int) PaymentMethod::query()
            ->where('organization_id', $user->organization_id)
            ->forBranch($branchId)
            ->value('id');
        $this->assertGreaterThan(0, $paymentMethodId);

        $this->postJson("/api/v1/sales/service-laborers/{$laborer->id}/earnings", [
            'branch_id' => $branchId,
            'work_date' => '2026-12-23',
            'amount' => 500,
            'description' => 'Same day job',
        ])->assertCreated();

        $this->postJson("/api/v1/sales/service-laborers/{$laborer->id}/payouts", [
            'branch_id' => $branchId,
            'period_start' => '2026-12-23',
            'period_end' => '2026-12-23',
            'week_start' => '2026-12-21',
            'paid_on' => '2026-12-23',
            'amount' => 500,
            'payment_method_id' => $paymentMethodId,
        ])->assertCreated();

        $loan = $this->postJson("/api/v1/sales/service-laborers/{$laborer->id}/loans", [
            'branch_id' => $branchId,
            'issued_on' => '2026-12-23',
            'amount' => 200,
            'payment_method_id' => $paymentMethodId,
            'note' => 'Advance for fare',
        ])->assertCreated()
            ->assertJsonPath('loan_balance', 200);
        $this->assertDatabaseHas('expenses', [
            'id' => $loan->json('data.expense_id'),
            'expense_amount' => 200,
        ]);

        $this->postJson("/api/v1/sales/service-laborers/{$laborer->id}/loan-repayments", [
            'branch_id' => $branchId,
            'repaid_on' => '2026-12-23',
            'amount' => 50,
            'payment_method_id' => $paymentMethodId,
        ])->assertCreated()
            ->assertJsonPath('loan_balance', 150);

        $period = $this->getJson(
            '/api/v1/sales/service-laborer-payments/statement?period_start=2026-12-23&period_end=2026-12-23&branch_id='.$branchId,
        )->assertOk();
        $row = collect($period->json('data'))->firstWhere('laborer_id', $laborer->id);
        $this->assertNotNull($row);
        $this->assertSame(500.0, (float) $row['earned']);
        $this->assertSame(500.0, (float) $row['paid']);
        $this->assertSame(0.0, (float) $row['unpaid_wages']);
        $this->assertSame(200.0, (float) $row['loans_issued']);
        $this->assertSame(50.0, (float) $row['loans_repaid']);
        $this->assertSame(150.0, (float) $row['loan_balance']);
        $this->assertSame(500.0, (float) $row['cash_paid']);

        $statement = $this->getJson(
            "/api/v1/sales/service-laborers/{$laborer->id}/statement?period_start=2026-12-23&period_end=2026-12-23&branch_id=".$branchId,
        )->assertOk();
        $this->assertSame(0.0, (float) $statement->json('closing.unpaid_wages'));
        $this->assertSame(150.0, (float) $statement->json('closing.loan_balance'));
        $kinds = collect($statement->json('lines'))->pluck('kind')->all();
        $this->assertSame(['earning', 'payment', 'loan', 'loan_repayment'], $kinds);
    }

    public function test_installment_loan_quote_payout_deduction_custom_amount_and_waiver(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);
        $organization = Organization::query()->findOrFail($user->organization_id);
        $this->enableServiceSales($organization);
        $branchId = (int) $user->branch_id;
        $laborer = $this->createLaborer($user, 'Amina', $branchId);
        $paymentMethodId = (int) PaymentMethod::query()
            ->where('organization_id', $user->organization_id)
            ->forBranch($branchId)
            ->value('id');

        $this->postJson('/api/v1/sales/service-laborer-loans/quote', [
            'amount' => 5000,
            'installment_amount' => 500,
        ])->assertOk()
            ->assertJsonPath('data.expected_total', 5000)
            ->assertJsonPath('data.estimated_payments', 10)
            ->assertJsonPath('data.interest_amount', 0);

        $this->postJson('/api/v1/sales/service-laborer-loans/quote', [
            'amount' => 5000,
            'installment_amount' => 500,
            'interest_enabled' => true,
            'interest_rate' => 10,
            'interest_period' => 'monthly',
        ])->assertOk()
            ->assertJsonPath('data.interest_amount', 1000)
            ->assertJsonPath('data.expected_total', 6000)
            ->assertJsonPath('data.estimated_payments', 12);

        $this->postJson('/api/v1/sales/service-laborer-loans/quote', [
            'amount' => 5000,
            'installment_amount' => 500,
            'interest_enabled' => true,
            'interest_rate' => 12,
            'interest_period' => 'yearly',
        ])->assertOk()
            ->assertJsonPath('data.interest_amount', 100)
            ->assertJsonPath('data.expected_total', 5100)
            ->assertJsonPath('data.estimated_payments', 11);

        $loan = $this->postJson("/api/v1/sales/service-laborers/{$laborer->id}/loans", [
            'branch_id' => $branchId,
            'issued_on' => '2026-12-21',
            'amount' => 5000,
            'installment_amount' => 500,
            'interest_enabled' => true,
            'interest_rate' => 10,
            'interest_period' => 'monthly',
            'payment_method_id' => $paymentMethodId,
        ])->assertCreated()
            ->assertJsonPath('loan_balance', 6000)
            ->assertJsonPath('data.expected_total', 6000)
            ->assertJsonPath('data.installment_amount', 500);
        $this->assertSame(6000.0, (float) $loan->json('data.balance'));

        $this->postJson("/api/v1/sales/service-laborers/{$laborer->id}/earnings", [
            'branch_id' => $branchId,
            'work_date' => '2026-12-22',
            'amount' => 1200,
        ])->assertCreated();

        $firstPayout = $this->postJson("/api/v1/sales/service-laborers/{$laborer->id}/payouts", [
            'branch_id' => $branchId,
            'period_start' => '2026-12-22',
            'period_end' => '2026-12-22',
            'paid_on' => '2026-12-22',
            'amount' => 1200,
            'payment_method_id' => $paymentMethodId,
        ])->assertCreated();
        $this->assertSame(500.0, (float) $firstPayout->json('data.loan_deduction'));
        $this->assertDatabaseHas('expenses', [
            'id' => $firstPayout->json('data.expense_id'),
            'expense_amount' => 700,
        ]);
        $this->getJson("/api/v1/sales/service-laborers/{$laborer->id}/loans?branch_id={$branchId}")
            ->assertOk()
            ->assertJsonPath('loan_balance', 5500);

        $this->postJson("/api/v1/sales/service-laborers/{$laborer->id}/earnings", [
            'branch_id' => $branchId,
            'work_date' => '2026-12-23',
            'amount' => 400,
        ])->assertCreated();
        $waived = $this->postJson("/api/v1/sales/service-laborers/{$laborer->id}/payouts", [
            'branch_id' => $branchId,
            'period_start' => '2026-12-23',
            'period_end' => '2026-12-23',
            'paid_on' => '2026-12-23',
            'amount' => 400,
            'payment_method_id' => $paymentMethodId,
            'waive_loan_deduction' => true,
        ])->assertCreated();
        $this->assertSame(0.0, (float) $waived->json('data.loan_deduction'));
        $this->getJson("/api/v1/sales/service-laborers/{$laborer->id}/loans?branch_id={$branchId}")
            ->assertOk()
            ->assertJsonPath('loan_balance', 5500);

        $this->postJson("/api/v1/sales/service-laborers/{$laborer->id}/earnings", [
            'branch_id' => $branchId,
            'work_date' => '2026-12-24',
            'amount' => 2000,
        ])->assertCreated();
        $custom = $this->postJson("/api/v1/sales/service-laborers/{$laborer->id}/payouts", [
            'branch_id' => $branchId,
            'period_start' => '2026-12-24',
            'period_end' => '2026-12-24',
            'paid_on' => '2026-12-24',
            'amount' => 2000,
            'payment_method_id' => $paymentMethodId,
            'loan_deduction_amount' => 1500,
        ])->assertCreated();
        $this->assertSame(1500.0, (float) $custom->json('data.loan_deduction'));
        $this->assertDatabaseHas('expenses', [
            'id' => $custom->json('data.expense_id'),
            'expense_amount' => 500,
        ]);
        $this->getJson("/api/v1/sales/service-laborers/{$laborer->id}/loans?branch_id={$branchId}")
            ->assertOk()
            ->assertJsonPath('loan_balance', 4000);

        $payments = $this->getJson(
            '/api/v1/sales/service-laborer-payments?period_start=2026-12-22&period_end=2026-12-24&branch_id='.$branchId,
        )->assertOk();
        $row = collect($payments->json('data'))->firstWhere('laborer_id', $laborer->id);
        $this->assertNotNull($row);
        $this->assertSame(4000.0, (float) $row['loan_balance']);
        $this->assertSame(500.0, (float) $row['loan_installment']);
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

    private function createLaborer(User $user, string $name, int $branchId): ServiceLaborer
    {
        $laborer = ServiceLaborer::query()->create([
            'organization_id' => $user->organization_id,
            'full_name' => $name,
            'is_active' => true,
            'is_org_wide' => false,
        ]);
        DB::table('service_laborer_branches')->insert([
            'service_laborer_id' => $laborer->id,
            'organization_id' => $user->organization_id,
            'branch_id' => $branchId,
        ]);

        return $laborer;
    }
}
