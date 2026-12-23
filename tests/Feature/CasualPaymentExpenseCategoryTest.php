<?php

namespace Tests\Feature;

use App\Models\ExpenseGroup;
use App\Models\PaymentMethod;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class CasualPaymentExpenseCategoryTest extends TestCase
{
    use RefreshesErpDatabase;

    public function test_casual_payout_posts_to_casual_payments_even_when_another_category_is_sent(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);
        $organizationId = (int) $user->organization_id;
        $this->enableServiceSales($organizationId);

        $otherCategory = ExpenseGroup::query()
            ->where('organization_id', $organizationId)
            ->where('group_name', '!=', 'Casual payments')
            ->firstOrFail();
        $branchId = (int) $user->branch_id;
        $laborer = \App\Models\ServiceLaborer::query()->create([
            'organization_id' => $organizationId,
            'full_name' => 'Ken',
            'is_active' => true,
            'is_org_wide' => false,
        ]);
        DB::table('service_laborer_branches')->insert([
            'service_laborer_id' => $laborer->id,
            'organization_id' => $organizationId,
            'branch_id' => $branchId,
        ]);
        $laborerId = (int) $laborer->id;

        $this->postJson("/api/v1/sales/service-laborers/{$laborerId}/earnings", [
            'branch_id' => $branchId,
            'work_date' => '2026-12-21',
            'amount' => 500,
        ])->assertCreated();

        $paymentMethodId = (int) PaymentMethod::query()
            ->where('organization_id', $organizationId)
            ->forBranch($branchId)
            ->value('id');

        $payout = $this->postJson("/api/v1/sales/service-laborers/{$laborerId}/payouts", [
            'branch_id' => $branchId,
            'week_start' => '2026-12-21',
            'paid_on' => '2026-12-23',
            'amount' => 500,
            'expense_group_id' => $otherCategory->id,
            'payment_method_id' => $paymentMethodId,
        ])->assertCreated()->json('data');

        $casualCategoryId = (int) ExpenseGroup::query()
            ->where('organization_id', $organizationId)
            ->where('group_name', 'Casual payments')
            ->value('id');
        $this->assertGreaterThan(0, $casualCategoryId);
        $this->assertNotSame((int) $otherCategory->id, $casualCategoryId);
        $this->assertSame(
            $casualCategoryId,
            (int) DB::table('expenses')->where('id', $payout['expense_id'])->value('expense_group_id'),
        );
        $this->assertSame(
            $casualCategoryId,
            (int) DB::table('service_laborer_payouts')->where('id', $payout['id'])->value('expense_group_id'),
        );
    }

    public function test_casual_payments_category_cannot_be_deleted_and_other_categories_can(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);
        $organizationId = (int) $admin->organization_id;

        $options = $this->getJson('/api/v1/mobile/expense-options')->assertOk();
        $casualId = (int) $options->json('casual_payment_category.id');
        $this->assertGreaterThan(0, $casualId);
        $this->assertSame('Casual payments', $options->json('casual_payment_category.group_name'));

        $this->deleteJson("/api/v1/expense-groups/{$casualId}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('expense_group');
        $this->patchJson("/api/v1/expense-groups/{$casualId}", [
            'group_name' => 'Staff wages',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('group_name');

        $extra = ExpenseGroup::query()->create([
            'organization_id' => $organizationId,
            'group_name' => 'Temporary fuel '.uniqid(),
        ]);
        $this->deleteJson("/api/v1/expense-groups/{$extra->id}")->assertNoContent();
        $this->assertNotNull($extra->fresh()->deleted_at);

        $listed = $this->getJson('/api/v1/expense-groups?per_page=200')->assertOk();
        $names = collect($listed->json('data'))->pluck('group_name');
        $this->assertTrue($names->contains('Casual payments'));
        $this->assertFalse($names->contains($extra->group_name));
    }

    private function enableServiceSales(int $organizationId): void
    {
        $organization = \App\Models\Organization::query()->findOrFail($organizationId);
        $enabledModules = is_array($organization->enabled_modules)
            ? $organization->enabled_modules
            : [];
        $enabledModules['service_sales'] = true;
        $settings = is_array($organization->module_settings)
            ? $organization->module_settings
            : [];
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
