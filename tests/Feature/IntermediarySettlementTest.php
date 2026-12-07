<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\Erp\PermissionMatrixService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class IntermediarySettlementTest extends TestCase
{
    use RefreshesErpDatabase;

    private User $admin;
    private User $intermediary;
    private Product $product;
    private int $branchId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::query()->where('username', 'admin')->firstOrFail();
        $this->branchId = (int) $this->admin->branch_id;
        $this->product = Product::query()->where('manage_stock', true)->firstOrFail();

        $organization = $this->admin->organization;
        $settings = $organization->module_settings ?? [];
        $settings['sales']['sales_rep_stock_enabled'] = true;
        $organization->update(['module_settings' => $settings]);

        PermissionMatrixService::ensure();
        $role = Role::query()->create([
            'role_name' => 'Intermediary Settlement Viewer',
            'scope' => 'branch',
            'is_active' => true,
        ]);
        $permission = Permission::query()
            ->where('permission_code', 'sales.create')
            ->firstOrFail();
        DB::table('role_permissions')->insert([
            'role_id' => $role->id,
            'permission_id' => $permission->id,
        ]);

        $this->intermediary = User::query()->create([
            'organization_id' => $this->admin->organization_id,
            'branch_id' => $this->branchId,
            'role_id' => $role->id,
            'username' => 'intermediary_'.uniqid(),
            'password' => Hash::make('password'),
            'full_name' => 'Settlement Intermediary',
            'is_admin' => false,
            'is_super_admin' => false,
            'access_scope' => 'branch',
            'is_mobile_user' => true,
            'is_active' => true,
        ]);

        Sanctum::actingAs($this->admin);
    }

    public function test_intermediary_summary_uses_transfer_price_and_remittances_reduce_branch_due(): void
    {
        DB::table('products')
            ->where('organization_id', $this->admin->organization_id)
            ->where('product_code', $this->product->product_code)
            ->update([
                'unit_price' => 20,
                'intermediary_wholesale_price' => 30,
                'last_cost_price' => 10,
            ]);

        $factor = (float) DB::table('uoms')
            ->where('id', $this->product->unit_id)
            ->value('conversion_factor');
        $factor = $factor > 0 ? $factor : 1;
        $saleId = DB::table('sales')->insertGetId([
            'organization_id' => $this->admin->organization_id,
            'branch_id' => $this->branchId,
            'order_num' => random_int(800000, 899999),
            'channel' => 'pos',
            'status' => 'completed',
            'order_total' => 100,
            'amount_paid' => 100,
            'total_vat' => 0,
            'cashier_id' => $this->intermediary->id,
            'archived' => 0,
            'effective_sale_date' => now()->toDateString(),
            'completed_at' => now(),
            'created_at' => now(),
        ]);
        DB::table('sale_items')->insert([
            'sale_id' => $saleId,
            'product_code' => $this->product->product_code,
            'line_no' => 1,
            'quantity' => $factor * 2,
            'selling_price' => 50,
            'discount_given' => 0,
            'product_vat' => 0,
            'amount' => 100,
        ]);

        $query = http_build_query([
            'branch_id' => $this->branchId,
            'user_id' => $this->intermediary->id,
            'from_date' => now()->toDateString(),
            'to_date' => now()->toDateString(),
        ]);
        $summary = $this->getJson("/api/v1/sales/rep-stock-allocations/settlement-summary?{$query}")
            ->assertOk()
            ->assertJsonPath('data.0.user_id', $this->intermediary->id)
            ->assertJsonPath('totals.retail_sales_total', 100)
            ->assertJsonPath('totals.intermediary_earnings', 40)
            ->assertJsonPath('totals.wholesaler_gross_profit', 40)
            ->assertJsonPath('totals.amount_due', 60)
            ->json('data.0');

        $this->assertSame(100.0, (float) $summary['retail_sales_total']);
        $this->assertSame(60.0, (float) $summary['intermediary_wholesale_total']);
        $this->assertSame(40.0, (float) $summary['intermediary_earnings']);
        $this->assertSame(20.0, (float) $summary['wholesaler_cost_total']);
        $this->assertSame(40.0, (float) $summary['wholesaler_gross_profit']);
        $this->assertSame(60.0, (float) $summary['amount_due']);
        $this->assertSame(1, (int) $summary['estimated_sale_count']);

        $this->postJson('/api/v1/sales/rep-stock-allocations/remittances', [
            'branch_id' => $this->branchId,
            'user_id' => $this->intermediary->id,
            'amount' => 25,
            'reference' => 'CASH-001',
        ])->assertCreated()
            ->assertJsonPath('data.amount', '25.00');

        $this->getJson("/api/v1/sales/rep-stock-allocations/settlement-summary?{$query}")
            ->assertOk()
            ->assertJsonPath('data.0.lifetime_remittances', 25)
            ->assertJsonPath('data.0.amount_due', 35);

        $allocationId = DB::table('sales_rep_stock_allocations')->insertGetId([
            'organization_id' => $this->admin->organization_id,
            'branch_id' => $this->branchId,
            'product_code' => $this->product->product_code,
            'stock_location' => 'shop',
            'user_id' => $this->intermediary->id,
            'remaining_quantity' => 3,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('sales_rep_stock_allocation_movements')->insert([
            'allocation_id' => $allocationId,
            'organization_id' => $this->admin->organization_id,
            'branch_id' => $this->branchId,
            'product_code' => $this->product->product_code,
            'stock_location' => 'shop',
            'user_id' => $this->intermediary->id,
            'movement_type' => 'allocation',
            'quantity_change' => 3,
            'created_by' => $this->admin->id,
            'created_at' => now(),
        ]);

        $expectedHeld = round((3 / $factor) * 30, 2);
        $this->getJson("/api/v1/sales/rep-stock-allocations/settlement-summary?{$query}")
            ->assertOk()
            ->assertJsonPath('data.0.held_stock_value', $expectedHeld)
            ->assertJsonPath('data.0.held_lines', 1);

        $statement = $this->getJson(
            '/api/v1/sales/rep-stock-allocations/statement?'.http_build_query([
                'branch_id' => $this->branchId,
                'user_id' => $this->intermediary->id,
                'from_date' => now()->toDateString(),
                'to_date' => now()->toDateString(),
            ]),
        )->assertOk()
            ->assertJsonPath('summary.transfer_value_total', 60)
            ->assertJsonPath('summary.remittances_total', 25)
            ->assertJsonPath('summary.closing_balance', 35);
        $this->assertCount(3, $statement->json('lines'));
        $this->assertSame(
            ['remittance', 'sale', 'stock_issue'],
            collect($statement->json('lines'))
                ->pluck('activity_type')
                ->sort()
                ->values()
                ->all(),
        );
        $futureFrom = now()->addDay()->toDateString();
        $this->getJson('/api/v1/sales/rep-stock-allocations/statement?'.http_build_query([
            'branch_id' => $this->branchId,
            'user_id' => $this->intermediary->id,
            'from_date' => $futureFrom,
            'to_date' => now()->addDays(2)->toDateString(),
        ]))
            ->assertOk()
            ->assertJsonPath('summary.opening_balance', 35)
            ->assertJsonPath('summary.closing_balance', 35)
            ->assertJsonCount(0, 'lines');

        $this->postJson('/api/v1/sales/rep-stock-allocations/remittances', [
            'branch_id' => $this->branchId,
            'user_id' => $this->intermediary->id,
            'amount' => 36,
        ])->assertUnprocessable();
    }

    public function test_intermediary_can_only_view_their_own_branch_settlement(): void
    {
        Sanctum::actingAs($this->intermediary);

        $this->getJson('/api/v1/sales/rep-stock-allocations/settlement-summary')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.user_id', $this->intermediary->id);

        $this->getJson('/api/v1/sales/rep-stock-allocations/settlement-summary?user_id='.$this->admin->id)
            ->assertForbidden();

        $this->getJson('/api/v1/sales/rep-stock-allocations/statement?user_id='.$this->admin->id)
            ->assertForbidden();

        $this->postJson('/api/v1/sales/rep-stock-allocations/remittances', [
            'branch_id' => $this->branchId,
            'user_id' => $this->intermediary->id,
            'amount' => 1,
        ])->assertForbidden();
    }
}
