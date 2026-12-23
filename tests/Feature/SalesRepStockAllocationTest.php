<?php

namespace Tests\Feature;

use App\Models\CurrentStock;
use App\Models\Permission;
use App\Models\Product;
use App\Models\RetailPackageSetting;
use App\Models\Role;
use App\Models\Sale;
use App\Models\StockReservation;
use App\Models\Uom;
use App\Models\User;
use App\Services\Catalog\ProductStyleCatalogueService;
use App\Services\Erp\PermissionMatrixService;
use App\Services\Sales\SaleInventoryRestorer;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class SalesRepStockAllocationTest extends TestCase
{
    use RefreshesErpDatabase;

    protected User $admin;
    protected User $rep;
    protected Product $product;
    protected int $branchId;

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

        CurrentStock::query()
            ->where('product_code', $this->product->product_code)
            ->where('branch_id', $this->branchId)
            ->update(['shop_quantity' => 20, 'store_quantity' => 20]);

        $repRole = Role::query()->create([
            'role_name' => 'Sales Rep Stock Only',
            'scope' => 'branch',
            'is_active' => true,
        ]);
        PermissionMatrixService::ensure();
        $permissionAliases = config('permission_aliases', []);
        $repExcludedPermissions = array_merge(
            ['inventory.manage', 'sales.manage'],
            is_array($permissionAliases) ? ($permissionAliases['inventory.manage'] ?? []) : [],
            is_array($permissionAliases) ? ($permissionAliases['sales.manage'] ?? []) : [],
        );
        $repPermissions = DB::table('role_permissions')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('role_permissions.role_id', $this->admin->role_id)
            ->whereNotIn('permissions.permission_code', $repExcludedPermissions)
            ->pluck('role_permissions.permission_id')
            ->map(static fn ($id) => [
                'role_id' => $repRole->id,
                'permission_id' => (int) $id,
            ])
            ->all();
        if ($repPermissions !== []) {
            DB::table('role_permissions')->insert($repPermissions);
        }
        $this->rep = User::query()->create([
            'organization_id' => $this->admin->organization_id,
            'branch_id' => $this->branchId,
            'role_id' => $repRole->id,
            'username' => 'rep_stock_'.uniqid(),
            'password' => Hash::make('password'),
            'full_name' => 'Stock Rep',
            'is_admin' => false,
            'access_scope' => 'branch',
            'is_mobile_user' => true,
            'is_active' => true,
        ]);
        Sanctum::actingAs($this->admin);
    }

    public function test_admin_allocates_shop_stock_and_rep_catalog_only_exposes_own_balance(): void
    {
        $allocation = $this->allocate(5);

        $inventoryReportKeys = collect(
            $this->getJson('/api/v1/reports/')->assertOk()->json('inventory'),
        )->pluck('key')->all();
        $this->assertContains('sales-rep-stock-movements', $inventoryReportKeys);

        $this->getJson('/api/v1/sales/rep-stock-allocations?'.http_build_query([
            'branch_id' => $this->branchId,
            'product_codes' => $this->product->product_code,
        ]))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.product_code', $this->product->product_code);

        $this->getJson('/api/v1/sales/rep-stock-allocations/movements?'.http_build_query([
            'branch_id' => $this->branchId,
            'product_code' => $this->product->product_code,
        ]))
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.movement_type', 'allocation')
            ->assertJsonPath('data.0.user_id', $this->rep->id)
            ->assertJsonPath('data.0.created_by', $this->admin->id)
            ->assertJsonPath('data.0.quantity_change', 5);

        $this->getJson('/api/v1/sales/rep-stock-allocations/movements?'.http_build_query([
            'branch_id' => $this->branchId,
            'from_date' => now()->toDateString(),
            'to_date' => now()->toDateString(),
            'q' => 'Stock Rep',
        ]))
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.movement_type', 'allocation');

        $adminStockRow = $this->getJson('/api/v1/reports/stock-on-hand?'.http_build_query([
            'branch_id' => $this->branchId,
            'product_code' => $this->product->product_code,
        ]))->assertOk()->json('data.0');
        $this->assertEquals(20, (float) ($adminStockRow['shop_quantity'] ?? 0));
        $this->assertEquals(5, (float) ($adminStockRow['rep_allocated_shop'] ?? 0));
        $this->assertEquals(15, (float) ($adminStockRow['available_shop_quantity'] ?? 0));

        $allBranchesProduct = $this->getJson('/api/v1/products?'.http_build_query([
            'all_branches' => 1,
            'product_codes' => $this->product->product_code,
        ]))->assertOk()->json('data.0');
        $this->assertArrayNotHasKey('branch_stock', $allBranchesProduct);

        Sanctum::actingAs($this->rep);
        $this->getJson('/api/v1/sales/rep-stock-allocations?branch_id='.$this->branchId)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $allocation['id'])
            ->assertJsonPath('data.0.remaining_quantity', 5);
        $this->getJson('/api/v1/sales/rep-stock-allocations/movements?branch_id='.$this->branchId)
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.user_id', $this->rep->id);

        $product = $this->getJson('/api/v1/products?'.http_build_query([
            'branch_id' => $this->branchId,
            'product_codes' => $this->product->product_code,
            'sales_stock' => 1,
        ]))->assertOk()->json('data.0');

        $this->assertEquals(5, (float) ($product['stock_in_shop'] ?? 0));
        $this->assertEquals(5, (float) ($product['rep_stock']['shop_quantity'] ?? 0));
        $this->assertArrayNotHasKey('branch_stock', $product);
        $this->getJson('/api/v1/products?'.http_build_query([
            'branch_id' => $this->branchId,
            'product_codes' => $this->product->product_code,
            'stock_status' => 'has_stock',
        ]))->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/products?'.http_build_query([
            'branch_id' => $this->branchId,
            'product_codes' => $this->product->product_code,
            'stock_status' => 'out_of_stock',
        ]))->assertOk()->assertJsonCount(0, 'data');

        $stockRow = $this->getJson('/api/v1/reports/stock-on-hand?'.http_build_query([
            'branch_id' => $this->branchId,
            'product_code' => $this->product->product_code,
        ]))->assertOk()->json('data.0');
        $this->assertEquals(5, (float) ($stockRow['shop_quantity'] ?? 0));
        $this->assertEquals(5, (float) ($stockRow['total_base_units'] ?? 0));

        $this->getJson('/api/v1/reports/low-stock?'.http_build_query([
            'branch_id' => $this->branchId,
            'product_code' => $this->product->product_code,
        ]))->assertOk();
    }

    public function test_sales_rep_balance_report_searches_rep_and_only_lists_positive_balances(): void
    {
        $this->allocate(5);

        $this->getJson('/api/v1/sales/rep-stock-allocations/balances?'.http_build_query([
            'branch_id' => $this->branchId,
            'q' => 'Stock Rep',
        ]))->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.rep_name', 'Stock Rep')
            ->assertJsonPath('data.0.product_code', $this->product->product_code)
            ->assertJsonPath('data.0.remaining_quantity', 5);

        $this->getJson('/api/v1/sales/rep-stock-allocations/balances?'.http_build_query([
            'branch_id' => $this->branchId,
            'stock_location' => 'store',
        ]))->assertOk()
            ->assertJsonPath('total', 0);

        Sanctum::actingAs($this->rep);
        $this->getJson('/api/v1/sales/rep-stock-allocations/balances?branch_id='.$this->branchId)
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.user_id', $this->rep->id);
    }

    public function test_releasing_stock_returns_it_to_unassigned_org_balance_with_a_reason(): void
    {
        $allocation = $this->allocate(5);

        $this->postJson("/api/v1/sales/rep-stock-allocations/{$allocation['id']}/release", [
            'quantity' => 2,
            'reason' => 'wrong_item',
            'note' => 'The intermediary received the wrong item.',
        ])->assertOk()
            ->assertJsonPath('remaining_quantity', 3);

        $this->assertSame(3.0, $this->allocationBalance());
        $this->assertSame(20.0, $this->physicalShop());
        $this->assertDatabaseHas('sales_rep_stock_allocation_movements', [
            'allocation_id' => $allocation['id'],
            'movement_type' => 'release',
            'quantity_change' => -2,
            'return_reason' => 'wrong_item',
            'return_note' => 'The intermediary received the wrong item.',
        ]);

        $stockRow = $this->getJson('/api/v1/reports/stock-on-hand?'.http_build_query([
            'branch_id' => $this->branchId,
            'product_code' => $this->product->product_code,
        ]))->assertOk()->json('data.0');
        $this->assertEquals(20, (float) ($stockRow['shop_quantity'] ?? 0));
        $this->assertEquals(3, (float) ($stockRow['rep_allocated_shop'] ?? 0));
        $this->assertEquals(17, (float) ($stockRow['available_shop_quantity'] ?? 0));

        $this->getJson('/api/v1/sales/rep-stock-allocations/movements?branch_id='.$this->branchId)
            ->assertOk()
            ->assertJsonPath('data.0.return_reason', 'wrong_item')
            ->assertJsonPath('data.0.return_note', 'The intermediary received the wrong item.');

        $this->postJson("/api/v1/sales/rep-stock-allocations/{$allocation['id']}/release", [
            'quantity' => 4,
            'reason' => 'excess_stock',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['quantity']);

        $this->assertSame(3.0, $this->allocationBalance());
        $this->assertSame(20.0, $this->physicalShop());
    }

    public function test_inventory_manager_can_view_intermediaries_and_allocate_stock(): void
    {
        PermissionMatrixService::ensure();
        $role = Role::query()->create([
            'role_name' => 'Intermediary Stock Manager',
            'scope' => 'branch',
            'is_active' => true,
        ]);
        DB::table('role_permissions')->insert([
            [
                'role_id' => $role->id,
                'permission_id' => Permission::query()
                    ->where('permission_code', 'inventory.manage')
                    ->value('id'),
            ],
            [
                'role_id' => $role->id,
                'permission_id' => Permission::query()
                    ->where('permission_code', 'inventory.view')
                    ->value('id'),
            ],
        ]);
        $manager = User::query()->create([
            'organization_id' => $this->admin->organization_id,
            'branch_id' => $this->branchId,
            'role_id' => $role->id,
            'username' => 'stock_manager_'.uniqid(),
            'password' => Hash::make('password'),
            'full_name' => 'Stock Manager',
            'is_admin' => false,
            'access_scope' => 'branch',
            'is_mobile_user' => true,
            'is_active' => true,
        ]);

        Sanctum::actingAs($manager);
        $this->getJson('/api/v1/sales/rep-stock-allocations/intermediaries?branch_id='.$this->branchId)
            ->assertOk()
            ->assertJsonFragment([
                'id' => $this->rep->id,
                'full_name' => 'Stock Rep',
            ]);

        $allocation = $this->postJson('/api/v1/sales/rep-stock-allocations', [
            'branch_id' => $this->branchId,
            'user_id' => $this->rep->id,
            'product_code' => $this->product->product_code,
            'stock_location' => 'shop',
            'quantity' => 5,
        ])->assertCreated()
            ->assertJsonPath('remaining_quantity', 5)
            ->json();

        $this->getJson('/api/v1/sales/rep-stock-allocations?branch_id='.$this->branchId)
            ->assertOk()
            ->assertJsonPath('data.0.user_id', $this->rep->id)
            ->assertJsonPath('data.0.remaining_quantity', 5);

        $this->getJson('/api/v1/products?'.http_build_query([
            'branch_id' => $this->branchId,
            'product_codes' => $this->product->product_code,
            'stock_status' => 'has_stock',
            'include_out_of_stock' => 1,
        ]))->assertOk()
            ->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/products/{$this->product->product_code}?branch_id={$this->branchId}")
            ->assertNotFound();

        $stockRow = $this->getJson('/api/v1/reports/stock-on-hand?'.http_build_query([
            'branch_id' => $this->branchId,
            'product_code' => $this->product->product_code,
            'include_rep_allocated' => 1,
        ]))->assertOk()->json('data.0');
        $this->assertEquals(20, (float) ($stockRow['shop_quantity'] ?? 0));
        $this->assertEquals(5, (float) ($stockRow['rep_allocated_shop'] ?? 0));
        $this->assertEquals(15, (float) ($stockRow['available_shop_quantity'] ?? 0));

        $this->postJson("/api/v1/sales/rep-stock-allocations/{$allocation['id']}/release", [
            'quantity' => 2,
            'reason' => 'excess_stock',
        ])->assertOk()
            ->assertJsonPath('remaining_quantity', 3);

        $this->assertSame(3.0, $this->allocationBalance());
    }

    public function test_intermediary_card_permissions_manage_stock_without_inventory_manage(): void
    {
        PermissionMatrixService::ensure();
        $role = Role::query()->create([
            'role_name' => 'Intermediary Card Manager',
            'scope' => 'branch',
            'is_active' => true,
        ]);
        $permissionIds = Permission::query()
            ->whereIn('permission_code', [
                'inventory.manage',
                'intermediary_stock.intermediaries_card.view',
                'intermediary_stock.intermediaries_card.create',
                'intermediary_stock.intermediaries_card.edit',
                'intermediary_stock.my_intermediary_sales_card.view',
            ])
            ->pluck('id')
            ->all();
        $this->assertCount(5, $permissionIds);
        DB::table('role_permissions')->insert(array_map(
            static fn (int $permissionId): array => [
                'role_id' => $role->id,
                'permission_id' => $permissionId,
            ],
            array_map('intval', $permissionIds),
        ));

        $manager = User::query()->create([
            'organization_id' => $this->admin->organization_id,
            'branch_id' => $this->branchId,
            'role_id' => $role->id,
            'username' => 'intermediary_manager_'.uniqid(),
            'password' => Hash::make('password'),
            'full_name' => 'Intermediary Manager',
            'is_admin' => false,
            'access_scope' => 'branch',
            'is_mobile_user' => true,
            'is_active' => true,
        ]);

        Sanctum::actingAs($manager);
        $this->getJson('/api/v1/sales/rep-stock-allocations/intermediaries?branch_id='.$this->branchId)
            ->assertOk()
            ->assertJsonFragment([
                'id' => $this->rep->id,
                'full_name' => 'Stock Rep',
            ]);

        $allocation = $this->postJson('/api/v1/sales/rep-stock-allocations', [
            'branch_id' => $this->branchId,
            'user_id' => $this->rep->id,
            'product_code' => $this->product->product_code,
            'stock_location' => 'shop',
            'quantity' => 5,
        ])->assertCreated()
            ->json();

        $this->getJson('/api/v1/sales/rep-stock-allocations/balances?branch_id='.$this->branchId)
            ->assertOk()
            ->assertJsonPath('data.0.user_id', $this->rep->id)
            ->assertJsonPath('data.0.remaining_quantity', 5);

        $this->postJson("/api/v1/sales/rep-stock-allocations/{$allocation['id']}/release", [
            'quantity' => 2,
            'reason' => 'excess_stock',
        ])->assertOk()
            ->assertJsonPath('remaining_quantity', 3);

        $this->assertSame(3.0, $this->allocationBalance());
    }

    public function test_intermediary_catalog_only_shows_products_with_active_allocations_by_default(): void
    {
        $this->allocate(5);
        $unassigned = Product::query()->create([
            'product_code' => 'UNASSIGNED-'.uniqid(),
            'product_name' => 'Unassigned product',
            'subcategory_id' => $this->product->subcategory_id,
            'unit_id' => $this->product->unit_id,
            'unit_price' => 10,
            'vat_id' => $this->product->vat_id,
            'organization_id' => $this->admin->organization_id,
            'branch_id' => $this->branchId,
            'manage_stock' => true,
        ]);

        $query = [
            'branch_id' => $this->branchId,
            'product_codes' => implode(',', [
                $this->product->product_code,
                $unassigned->product_code,
            ]),
            'include_out_of_stock' => 1,
        ];

        Sanctum::actingAs($this->rep);
        $this->getJson('/api/v1/products?'.http_build_query($query))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.product_code', $this->product->product_code)
            ->assertJsonPath('data.0.stock_in_shop', 5);
        $this->getJson("/api/v1/products/{$unassigned->product_code}?branch_id={$this->branchId}")
            ->assertNotFound();
        $this->getJson("/api/v1/products/{$this->product->product_code}?branch_id={$this->branchId}")
            ->assertOk();

        Sanctum::actingAs($this->admin);
        $this->getJson('/api/v1/products?'.http_build_query($query))
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }

    public function test_non_admin_with_stock_management_permissions_only_sees_own_allocations(): void
    {
        PermissionMatrixService::ensure();
        $permissionIds = Permission::query()
            ->whereIn('permission_code', [
                'inventory.manage',
                'intermediary_stock.intermediaries_card.view',
                'intermediary_stock.intermediaries_card.create',
                'intermediary_stock.intermediaries_card.edit',
            ])
            ->pluck('id')
            ->all();
        $this->assertCount(4, $permissionIds);
        foreach ($permissionIds as $permissionId) {
            DB::table('role_permissions')->insertOrIgnore([
                'role_id' => $this->rep->role_id,
                'permission_id' => $permissionId,
            ]);
        }

        $unassigned = Product::query()->create([
            'product_code' => 'UNASSIGNED-'.uniqid(),
            'product_name' => 'Unassigned product',
            'subcategory_id' => $this->product->subcategory_id,
            'unit_id' => $this->product->unit_id,
            'unit_price' => 10,
            'vat_id' => $this->product->vat_id,
            'organization_id' => $this->admin->organization_id,
            'branch_id' => $this->branchId,
            'manage_stock' => true,
        ]);
        $query = [
            'branch_id' => $this->branchId,
            'product_codes' => implode(',', [
                $this->product->product_code,
                $unassigned->product_code,
            ]),
            'include_out_of_stock' => 1,
        ];

        Sanctum::actingAs($this->rep);
        $this->getJson('/api/v1/products?'.http_build_query($query))
            ->assertOk()
            ->assertJsonCount(0, 'data');

        Sanctum::actingAs($this->admin);
        $this->allocate(5);

        Sanctum::actingAs($this->rep);
        $catalogRow = $this->getJson('/api/v1/products?'.http_build_query($query))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.product_code', $this->product->product_code)
            ->json('data.0');
        $this->assertEquals(5, (float) ($catalogRow['stock_in_shop'] ?? 0));
        $this->getJson("/api/v1/products/{$unassigned->product_code}?branch_id={$this->branchId}")
            ->assertNotFound();
    }

    public function test_intermediary_style_size_catalog_only_shows_allocated_sizes(): void
    {
        $unassigned = Product::query()
            ->where('organization_id', $this->admin->organization_id)
            ->where('manage_stock', true)
            ->where('product_code', '!=', $this->product->product_code)
            ->firstOrFail();
        $styleCode = 'REP-SIZE-'.strtoupper(uniqid());

        $this->product->forceFill([
            'style_code' => $styleCode,
            'size_label' => 'S',
        ])->save();
        $unassigned->forceFill([
            'style_code' => $styleCode,
            'size_label' => 'M',
        ])->save();
        $this->admin->organization->update([
            'product_catalogue_mode' => ProductStyleCatalogueService::MODE_STYLE_SIZE,
        ]);
        $this->allocate(5);

        Sanctum::actingAs($this->rep);
        $this->getJson("/api/v1/product-styles/{$styleCode}/sizes?branch_id={$this->branchId}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.product_code', $this->product->product_code)
            ->assertJsonPath('data.0.size_label', 'S');
    }

    public function test_admin_can_transfer_allocated_stock_between_sales_reps(): void
    {
        $this->allocate(5);
        $toRep = User::query()->create([
            'organization_id' => $this->admin->organization_id,
            'branch_id' => $this->branchId,
            'role_id' => $this->admin->role_id,
            'username' => 'rep_stock_to_'.uniqid(),
            'password' => Hash::make('password'),
            'full_name' => 'Receiving Stock Rep',
            'is_admin' => false,
            'access_scope' => 'branch',
            'is_mobile_user' => true,
            'is_active' => true,
        ]);

        $this->postJson('/api/v1/sales/rep-stock-allocations/transfer', [
            'branch_id' => $this->branchId,
            'from_user_id' => $this->rep->id,
            'to_user_id' => $toRep->id,
            'product_code' => $this->product->product_code,
            'stock_location' => 'shop',
            'quantity' => 2,
        ])->assertCreated()
            ->assertJsonPath('message', 'Stock transferred between sales reps.')
            ->assertJsonPath('transferred_quantity', 2)
            ->assertJsonPath('to_rep_remaining_quantity', 2);

        $this->assertSame(3.0, $this->allocationBalance());
        $this->assertDatabaseHas('sales_rep_stock_allocations', [
            'organization_id' => $this->admin->organization_id,
            'branch_id' => $this->branchId,
            'product_code' => $this->product->product_code,
            'user_id' => $toRep->id,
            'remaining_quantity' => 2,
        ]);
        $this->assertSame(20.0, $this->physicalShop());
        $this->assertDatabaseHas('sales_rep_stock_allocation_movements', [
            'user_id' => $this->rep->id,
            'movement_type' => 'transfer_out',
            'quantity_change' => -2,
        ]);
        $this->assertDatabaseHas('sales_rep_stock_allocation_movements', [
            'user_id' => $toRep->id,
            'movement_type' => 'transfer_in',
            'quantity_change' => 2,
        ]);

        $this->postJson('/api/v1/sales/rep-stock-allocations/transfer', [
            'branch_id' => $this->branchId,
            'from_user_id' => $this->rep->id,
            'to_user_id' => $toRep->id,
            'product_code' => $this->product->product_code,
            'stock_location' => 'shop',
            'quantity' => 4,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['quantity']);

        $this->assertSame(3.0, $this->allocationBalance());
    }

    public function test_stock_on_hand_lists_fully_allocated_items_with_rep_totals_when_requested(): void
    {
        $this->allocate(20);
        $filters = [
            'branch_id' => $this->branchId,
            'product_code' => $this->product->product_code,
            'in_stock_only' => 1,
            'location' => 'shop',
        ];

        $this->getJson('/api/v1/reports/stock-on-hand?'.http_build_query($filters))
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->product->update(['last_cost_price' => 10]);
        $this->product->unit?->update(['conversion_factor' => 1]);

        $report = $this->getJson('/api/v1/reports/stock-on-hand?'.http_build_query([
            ...$filters,
            'include_rep_allocated' => 1,
        ]))
            ->assertOk()
            ->assertJsonCount(1, 'data');
        $this->assertEquals(20, (float) $report->json('data.0.rep_allocated_shop'));
        $this->assertEquals(0, (float) $report->json('data.0.available_shop_quantity'));
        $this->assertEquals(20, (float) $report->json('summary.rep_allocated_shop'));
        $this->assertEquals(0, (float) $report->json('summary.available_shop_quantity'));
        $this->assertEquals(20, (float) $report->json('summary.shop_quantity'));
        // Held intermediary stock remains org inventory — cost value must not drop to 0.
        $this->assertEqualsWithDelta(200.0, (float) $report->json('data.0.shop_cost_value'), 0.01);
        $this->assertEqualsWithDelta(200.0, (float) $report->json('summary.shop_cost_value'), 0.01);
    }

    public function test_rep_sale_decrements_allocation_and_physical_stock_and_reversal_restores_both(): void
    {
        CurrentStock::query()
            ->where('product_code', $this->product->product_code)
            ->where('branch_id', $this->branchId)
            ->update(['shop_quantity' => 50]);
        $this->allocate(10);
        Sanctum::actingAs($this->rep);

        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->branchId,
        ])->assertCreated()->json('id');

        $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->product->product_code,
            'quantity' => 11,
        ])->assertStatus(422);

        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->branchId,
        ])->assertCreated()->json('id');
        $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->product->product_code,
            'quantity' => 1,
        ])->assertCreated();

        $sale = $this->postJson("/api/v1/sales/carts/{$cartId}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
        ])->assertCreated()->json();

        $this->assertSame(1, (int) $sale['stock_balanced']);
        $this->assertEquals(9, (float) $this->allocationBalance());
        $this->assertEquals(49, $this->physicalShop());

        app(SaleInventoryRestorer::class)->restore(
            Sale::query()->findOrFail($sale['id']),
            $this->admin,
        );

        $this->assertEquals(10, (float) $this->allocationBalance());
        $this->assertEquals(50, $this->physicalShop());
    }

    public function test_intermediary_retail_and_wholesale_package_sales_balance_stock_in_base_units(): void
    {
        $uom = Uom::query()->create([
            'uom_type' => 'carton',
            'full_name' => 'carton',
            'conversion_factor' => 24,
            'middle_factor' => 12,
            'middle_packaging_label' => 'dozen',
            'small_packaging_label' => 'piece',
            'uses_small_packaging' => true,
            'organization_id' => $this->admin->organization_id,
            'created_by' => $this->admin->id,
        ]);
        $this->product->update([
            'unit_id' => $uom->id,
            'unit_price' => 3000,
            'intermediary_wholesale_price' => 2400,
            'last_cost_price' => 1200,
            'sell_on_retail' => true,
        ]);
        CurrentStock::query()
            ->where('product_code', $this->product->product_code)
            ->where('branch_id', $this->branchId)
            ->update(['shop_quantity' => 50, 'store_quantity' => 50]);

        $organization = $this->admin->organization;
        $settings = $organization->module_settings ?? [];
        $settings['sales']['enable_retail_pricing'] = true;
        $settings['sales']['enable_retail_package_selling'] = true;
        $settings['sales']['enable_store_stock'] = true;
        $settings['sales']['retail_shop_wholesale_store_stock'] = true;
        $organization->update(['module_settings' => $settings]);
        RetailPackageSetting::query()->updateOrCreate(
            [
                'product_code' => $this->product->product_code,
                'organization_id' => $this->admin->organization_id,
            ],
            [
                'product_id' => $this->product->id,
                'pricing_tiers' => [],
            ],
        );

        $this->allocate(48);
        $this->postJson('/api/v1/sales/rep-stock-allocations', [
            'branch_id' => $this->branchId,
            'user_id' => $this->rep->id,
            'product_code' => $this->product->product_code,
            'stock_location' => 'store',
            'quantity' => 48,
        ])->assertCreated();
        Sanctum::actingAs($this->rep);
        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->branchId,
        ])->assertCreated()->json('id');

        $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->product->product_code,
            'quantity' => 1,
            'on_wholesale_retail' => true,
            'retail_quantity_unit' => 'middle',
            'price_basis' => 'intermediary',
        ])->assertCreated()
            ->assertJsonPath('lines.0.quantity', 12)
            ->assertJsonPath('lines.0.amount', 1200);

        $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->product->product_code,
            'quantity' => 24,
            'on_wholesale_retail' => false,
            'price_basis' => 'intermediary',
        ])->assertCreated()
            ->assertJsonPath('lines.1.quantity', 24)
            ->assertJsonPath('lines.1.amount', 2400);

        $sale = $this->postJson("/api/v1/sales/carts/{$cartId}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
        ])->assertCreated()->json();

        $this->assertSame(1, (int) $sale['stock_balanced']);
        $this->assertSame([12.0, 24.0], DB::table('sale_items')
            ->where('sale_id', $sale['id'])
            ->orderBy('line_no')
            ->pluck('quantity')
            ->map(static fn ($quantity) => (float) $quantity)
            ->all());
        $this->assertSame(36.0, $this->allocationBalance());
        $this->assertSame(38.0, $this->physicalShop());
        $this->assertSame(24.0, (float) DB::table('sales_rep_stock_allocations')
            ->where('user_id', $this->rep->id)
            ->where('branch_id', $this->branchId)
            ->where('product_code', $this->product->product_code)
            ->where('stock_location', 'store')
            ->value('remaining_quantity'));
        $this->assertSame(26.0, (float) CurrentStock::query()
            ->where('product_code', $this->product->product_code)
            ->where('branch_id', $this->branchId)
            ->value('store_quantity'));

        Sanctum::actingAs($this->admin);
        $summary = $this->getJson('/api/v1/sales/rep-stock-allocations/settlement-summary?'.http_build_query([
            'branch_id' => $this->branchId,
            'user_id' => $this->rep->id,
        ]))->assertOk()->json('data.0');
        $this->assertSame(3600.0, (float) $summary['intermediary_wholesale_total']);
        $this->assertSame(1800.0, (float) $summary['wholesaler_cost_total']);
        $this->assertSame(6000.0, (float) $summary['held_stock_value']);
    }

    public function test_full_package_only_retail_sales_use_package_price_and_consume_one_stock_unit_per_package(): void
    {
        $uom = Uom::query()->create([
            'uom_type' => 'carton',
            'full_name' => 'carton',
            'conversion_factor' => 12,
            'uses_small_packaging' => false,
            'organization_id' => $this->admin->organization_id,
            'created_by' => $this->admin->id,
        ]);
        $this->product->update([
            'unit_id' => $uom->id,
            'unit_price' => 180,
            'intermediary_wholesale_price' => 120,
            'last_cost_price' => 60,
            'sell_on_retail' => true,
        ]);
        CurrentStock::query()
            ->where('product_code', $this->product->product_code)
            ->where('branch_id', $this->branchId)
            ->update(['shop_quantity' => 10]);
        $this->allocate(5);
        Sanctum::actingAs($this->rep);

        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->branchId,
        ])->assertCreated()->json('id');
        $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->product->product_code,
            'quantity' => 2,
            'on_wholesale_retail' => true,
            'price_basis' => 'intermediary',
        ])->assertCreated()
            ->assertJsonPath('lines.0.quantity', 2)
            ->assertJsonPath('lines.0.amount', 240);
        $sale = $this->postJson("/api/v1/sales/carts/{$cartId}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
        ])->assertCreated()->json();

        $this->assertSame(3.0, $this->allocationBalance());
        $this->assertSame(8.0, $this->physicalShop());
        Sanctum::actingAs($this->admin);
        $summary = $this->getJson('/api/v1/sales/rep-stock-allocations/settlement-summary?'.http_build_query([
            'branch_id' => $this->branchId,
            'user_id' => $this->rep->id,
        ]))->assertOk()->json('data.0');
        $this->assertSame(240.0, (float) $summary['intermediary_wholesale_total']);
        $this->assertSame(120.0, (float) $summary['wholesaler_cost_total']);
        $this->assertSame(360.0, (float) $summary['held_stock_value']);
    }

    public function test_approved_customer_return_restores_intermediary_held_stock_value(): void
    {
        $this->allocate(10);
        Sanctum::actingAs($this->rep);

        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->branchId,
        ])->assertCreated()->json('id');
        $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->product->product_code,
            'quantity' => 2,
        ])->assertCreated();
        $sale = $this->postJson("/api/v1/sales/carts/{$cartId}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
        ])->assertCreated()->json();
        $saleItem = DB::table('sale_items')->where('sale_id', $sale['id'])->first();

        $this->assertSame(8.0, $this->allocationBalance());
        $heldBefore = $this->getJson('/api/v1/sales/rep-stock-allocations/settlement-summary?'.http_build_query([
            'branch_id' => $this->branchId,
            'user_id' => $this->rep->id,
        ]))->assertOk()->json('data.0.held_stock_value');

        Sanctum::actingAs($this->admin);
        $returnId = $this->postJson('/api/v1/customer-returns', [
            'sale_id' => $sale['id'],
            'reason' => 'Customer returned an item',
            'lines' => [[
                'sale_item_id' => $saleItem->id,
                'product_code' => $this->product->product_code,
                'quantity_sold' => 2,
                'return_qty' => 1,
                'unit_price' => $saleItem->selling_price,
                'amount' => $saleItem->selling_price,
            ]],
        ])->assertCreated()->json('id');

        $this->postJson("/api/v1/customer-returns/{$returnId}/approve")->assertOk();

        $this->assertSame(9.0, $this->allocationBalance());
        $this->assertSame(19.0, $this->physicalShop());
        $heldAfter = (float) $this->getJson('/api/v1/sales/rep-stock-allocations/settlement-summary?'.http_build_query([
            'branch_id' => $this->branchId,
            'user_id' => $this->rep->id,
        ]))->assertOk()->json('data.0.held_stock_value');
        $factor = (float) DB::table('uoms')
            ->where('id', $this->product->unit_id)
            ->value('conversion_factor');
        $factor = $factor > 0 ? $factor : 1;
        $heldValuePerBaseUnit = (float) ($this->product->intermediary_wholesale_price
            ?? $this->product->unit_price
            ?? 0) / $factor;
        $this->assertEqualsWithDelta(
            $heldValuePerBaseUnit,
            $heldAfter - (float) $heldBefore,
            0.01,
        );

        $this->postJson("/api/v1/customer-returns/{$returnId}/reject", [
            'reason' => 'Reversing return',
        ])->assertOk();

        $this->assertSame(8.0, $this->allocationBalance());
        $this->assertSame(18.0, $this->physicalShop());
        $heldAfterReversal = (float) $this->getJson('/api/v1/sales/rep-stock-allocations/settlement-summary?'.http_build_query([
            'branch_id' => $this->branchId,
            'user_id' => $this->rep->id,
        ]))->assertOk()->json('data.0.held_stock_value');
        $this->assertEqualsWithDelta((float) $heldBefore, $heldAfterReversal, 0.01);
    }

    public function test_intermediary_card_permissions_do_not_bypass_own_stock_allocation_on_sale(): void
    {
        PermissionMatrixService::ensure();
        $permissionIds = Permission::query()
            ->whereIn('permission_code', [
                'intermediary_stock.intermediaries_card.view',
                'intermediary_stock.intermediaries_card.create',
                'intermediary_stock.intermediaries_card.edit',
            ])
            ->pluck('id')
            ->all();
        $this->assertCount(3, $permissionIds);
        foreach ($permissionIds as $permissionId) {
            DB::table('role_permissions')->insertOrIgnore([
                'role_id' => $this->rep->role_id,
                'permission_id' => $permissionId,
            ]);
        }

        $this->allocate(2);
        Sanctum::actingAs($this->rep);

        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->branchId,
        ])->assertCreated()->json('id');
        $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->product->product_code,
            'quantity' => 2,
        ])->assertCreated();

        $sale = $this->postJson("/api/v1/sales/carts/{$cartId}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
        ])->assertCreated()->json();

        $this->assertSame(1, (int) $sale['stock_balanced']);
        $this->assertSame(0.0, $this->allocationBalance());
        $this->assertSame(18.0, $this->physicalShop());
    }

    public function test_admin_sales_cannot_reserve_stock_allocated_to_reps(): void
    {
        $this->allocate(15);

        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->branchId,
        ])->assertCreated()->json('id');
        $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->product->product_code,
            'quantity' => 6,
        ])->assertStatus(422);

        $cartId = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'pos',
            'branch_id' => $this->branchId,
        ])->assertCreated()->json('id');
        $this->postJson("/api/v1/sales/carts/{$cartId}/lines", [
            'product_code' => $this->product->product_code,
            'quantity' => 5,
        ])->assertCreated();
        $sale = $this->postJson("/api/v1/sales/carts/{$cartId}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
        ])->assertCreated()->json();

        $this->assertSame(1, (int) $sale['stock_balanced']);
        $this->assertEquals(15, (float) $this->allocationBalance());
        $this->assertEquals(15, $this->physicalShop());
        $this->assertSame((int) $this->admin->id, (int) Sale::query()->findOrFail($sale['id'])->cashier_id);
    }

    public function test_allocations_remain_disabled_by_default(): void
    {
        $organization = $this->admin->organization;
        $settings = $organization->module_settings ?? [];
        unset($settings['sales']['sales_rep_stock_enabled']);
        $organization->update(['module_settings' => $settings]);

        $this->getJson('/api/v1/sales/rep-stock-allocations?branch_id='.$this->branchId)
            ->assertNotFound();

        $inventoryReportKeys = collect(
            $this->getJson('/api/v1/reports/')->assertOk()->json('inventory'),
        )->pluck('key')->all();
        $this->assertNotContains('sales-rep-stock-movements', $inventoryReportKeys);

        $this->assertFalse(
            app(\App\Services\Inventory\SalesRepStockAllocationService::class)->enabledFor($this->admin),
        );
    }

    public function test_rep_product_catalog_subtracts_active_reservations_without_error(): void
    {
        $this->allocate(5);

        StockReservation::query()->create([
            'organization_id' => $this->admin->organization_id,
            'branch_id' => $this->branchId,
            'product_code' => $this->product->product_code,
            'stock_location' => 'shop',
            'quantity' => 2,
            'reserved_by' => $this->rep->id,
        ]);
        StockReservation::query()->create([
            'organization_id' => $this->admin->organization_id,
            'branch_id' => $this->branchId,
            'product_code' => $this->product->product_code,
            'stock_location' => 'shop',
            'quantity' => 1,
            'reserved_by' => $this->rep->id,
            'released_at' => now(),
        ]);

        Sanctum::actingAs($this->rep);
        $product = $this->getJson('/api/v1/products?'.http_build_query([
            'branch_id' => $this->branchId,
            'product_codes' => $this->product->product_code,
            'sales_stock' => 1,
        ]))->assertOk()->json('data.0');

        $this->assertEquals(5, (float) ($product['stock_on_hand_shop'] ?? 0));
        $this->assertEquals(5, (float) ($product['rep_stock']['shop_quantity'] ?? 0));
        $this->assertEquals(2, (float) ($product['rep_stock']['shop_reserved'] ?? 0));
        $this->assertEquals(3, (float) ($product['rep_stock']['shop_available'] ?? 0));
        $this->assertEquals(3, (float) ($product['stock_available_shop'] ?? 0));
        $this->assertEquals(3, (float) ($product['stock_in_shop'] ?? 0));

        $shown = $this->getJson("/api/v1/products/{$this->product->product_code}?".http_build_query([
            'branch_id' => $this->branchId,
            'sales_stock' => 1,
        ]))->assertOk()->json();
        $this->assertEquals(2, (float) ($shown['rep_stock']['shop_reserved'] ?? 0));
        $this->assertEquals(3, (float) ($shown['rep_stock']['shop_available'] ?? 0));
    }

    protected function allocate(float $quantity): array
    {
        return $this->postJson('/api/v1/sales/rep-stock-allocations', [
            'branch_id' => $this->branchId,
            'user_id' => $this->rep->id,
            'product_code' => $this->product->product_code,
            'stock_location' => 'shop',
            'quantity' => $quantity,
        ])->assertCreated()->json();
    }

    protected function allocationBalance(): float
    {
        return (float) \App\Models\SalesRepStockAllocation::query()
            ->where('user_id', $this->rep->id)
            ->where('branch_id', $this->branchId)
            ->where('product_code', $this->product->product_code)
            ->where('stock_location', 'shop')
            ->value('remaining_quantity');
    }

    protected function physicalShop(): float
    {
        return (float) CurrentStock::query()
            ->where('product_code', $this->product->product_code)
            ->where('branch_id', $this->branchId)
            ->value('shop_quantity');
    }
}
