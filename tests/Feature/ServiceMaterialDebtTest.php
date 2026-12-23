<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Supplier;
use App\Models\Uom;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class ServiceMaterialDebtTest extends TestCase
{
    use RefreshesErpDatabase;

    public function test_unpaid_service_items_create_supplier_debt_and_casual_pay_links_the_sale(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);
        $organization = Organization::query()->findOrFail($user->organization_id);
        $this->enableServiceSales($organization);

        $uom = Uom::query()->create([
            'conversion_factor' => 1,
            'full_name' => 'Piece',
            'measure_name' => 'pc',
            'small_packaging_label' => 'pc',
            'uom_type' => 'piece',
            'organization_id' => $user->organization_id,
            'created_by' => $user->id,
        ]);
        $serviceCode = 'SERVICE-GLUE-'.uniqid();
        $this->postJson('/api/v1/products', [
            'product_code' => $serviceCode,
            'product_name' => 'Shoe repair',
            'subcategory_id' => 1,
            'unit_id' => $uom->id,
            'unit_price' => 800,
            'vat_id' => 1,
            'is_service' => true,
            'uses_expenses' => true,
            'branch_id' => $user->branch_id,
        ])->assertCreated();

        $laborer = $this->postJson('/api/v1/sales/service-laborers', [
            'full_name' => 'Amina Casual',
            'branch_ids' => [$user->branch_id],
        ])->assertCreated()->json('data');
        $second = $this->postJson('/api/v1/sales/service-laborers', [
            'full_name' => 'Brian Casual',
            'branch_ids' => [$user->branch_id],
        ])->assertCreated()->json('data');

        $supplier = Supplier::query()->create([
            'supplier_code' => 'SUP-GLUE-'.substr(uniqid(), -4),
            'supplier_name' => 'Supplier 1',
            'organization_id' => $user->organization_id,
            'branch_id' => $user->branch_id,
            'is_active' => true,
            'created_by' => $user->id,
        ]);

        $before = $this->getJson('/api/v1/suppliers/'.$supplier->id)->assertOk();
        $balanceBefore = (float) ($before->json('current_balance') ?? $before->json('data.current_balance') ?? 0);

        $cart = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $user->branch_id,
        ])->assertCreated()->json();

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
            'product_code' => $serviceCode,
            'quantity' => 1,
            'service_casuals' => [
                ['service_laborer_id' => $laborer['id']],
                ['service_laborer_id' => $second['id']],
            ],
            'service_expenses' => [
                [
                    'description' => 'Glue',
                    'quantity' => 3,
                    'amount' => 90,
                    'is_paid' => false,
                    'supplier_id' => $supplier->id,
                    'taken_by_casuals' => true,
                ],
            ],
        ])->assertCreated()
            ->assertJsonPath('lines.0.service_expenses.0.quantity', 3)
            ->assertJsonPath('lines.0.service_expenses.0.supplier_id', $supplier->id);

        $sale = $this->postJson("/api/v1/sales/carts/{$cart['id']}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
            'customer_name_override' => 'Jane Customer',
        ])->assertCreated()->json();

        $this->assertDatabaseHas('service_material_takes', [
            'sale_id' => $sale['id'],
            'item_name' => 'Glue',
            'quantity' => 3,
            'amount' => 90,
            'supplier_id' => $supplier->id,
            'is_paid' => 0,
            'taken_by_casuals' => 1,
            'customer_name' => 'Jane Customer',
        ]);

        $debt = $this->getJson('/api/v1/sales/service-supplier-debts?branch_id='.$user->branch_id)
            ->assertOk();
        $this->assertSame(90.0, (float) $debt->json('overall_total'));
        $this->assertSame('Glue', $debt->json('suppliers.0.items.0.item_name'));
        $this->assertSame(3.0, (float) $debt->json('suppliers.0.items.0.quantity'));
        $this->assertSame('Taken by casuals', $debt->json('suppliers.0.items.0.taken_by'));

        $after = $this->getJson('/api/v1/suppliers/'.$supplier->id)->assertOk();
        $balanceAfter = (float) ($after->json('current_balance') ?? $after->json('data.current_balance') ?? 0);
        $this->assertSame(round($balanceBefore + 90, 2), round($balanceAfter, 2));

        $sold = $this->getJson('/api/v1/sales/sold-services?branch_id='.$user->branch_id.'&date='.now()->toDateString())
            ->assertOk();
        $soldRow = collect($sold->json('data'))->firstWhere('service_name', 'Shoe repair');
        $this->assertNotNull($soldRow);
        $this->assertSame('Jane Customer', $soldRow['customer_name']);
        $this->assertCount(2, $soldRow['casuals']);

        $this->postJson('/api/v1/sales/service-laborer-earnings', [
            'branch_id' => $user->branch_id,
            'work_date' => now()->toDateString(),
            'sale_item_id' => $soldRow['sale_item_id'],
            'laborers' => [
                ['service_laborer_id' => $laborer['id'], 'amount' => 200],
                ['service_laborer_id' => $second['id'], 'amount' => 150],
            ],
        ])->assertCreated();

        $this->assertDatabaseHas('service_laborer_earnings', [
            'sale_item_id' => $soldRow['sale_item_id'],
            'service_laborer_id' => $laborer['id'],
            'customer_name' => 'Jane Customer',
            'description' => 'Shoe repair for Jane Customer',
        ]);
        $this->assertDatabaseHas('service_laborer_earnings', [
            'sale_item_id' => $soldRow['sale_item_id'],
            'service_laborer_id' => $second['id'],
            'amount' => 150,
        ]);
    }

    public function test_unpaid_item_requires_supplier_and_named_taker_when_not_taken_by_casuals(): void
    {
        $user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($user);
        $organization = Organization::query()->findOrFail($user->organization_id);
        $this->enableServiceSales($organization);
        $uom = Uom::query()->create([
            'conversion_factor' => 1,
            'full_name' => 'Piece',
            'measure_name' => 'pc',
            'small_packaging_label' => 'pc',
            'uom_type' => 'piece',
            'organization_id' => $user->organization_id,
            'created_by' => $user->id,
        ]);
        $serviceCode = 'SERVICE-TAKE-'.uniqid();
        $this->postJson('/api/v1/products', [
            'product_code' => $serviceCode,
            'product_name' => 'Seat cover',
            'subcategory_id' => 1,
            'unit_id' => $uom->id,
            'unit_price' => 500,
            'vat_id' => 1,
            'is_service' => true,
            'uses_expenses' => true,
            'branch_id' => $user->branch_id,
        ])->assertCreated();
        $laborer = $this->postJson('/api/v1/sales/service-laborers', [
            'full_name' => 'Job Casual',
            'branch_ids' => [$user->branch_id],
        ])->assertCreated()->json('data');
        $cart = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $user->branch_id,
        ])->assertCreated()->json();

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
            'product_code' => $serviceCode,
            'quantity' => 1,
            'service_laborer_id' => $laborer['id'],
            'service_expenses' => [[
                'description' => 'Glue',
                'quantity' => 1,
                'amount' => 40,
                'is_paid' => false,
                'taken_by_casuals' => false,
                'taken_by_name' => 'Store keeper',
            ]],
        ])->assertUnprocessable();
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
