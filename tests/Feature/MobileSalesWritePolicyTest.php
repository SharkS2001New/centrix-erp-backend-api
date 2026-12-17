<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureOrganizationLicenseActive;
use App\Models\Branch;
use App\Models\CurrentStock;
use App\Models\Organization;
use App\Models\PaymentMethod;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\Sale;
use App\Models\User;
use App\Services\Auth\UserPermissionService;
use App\Services\Erp\ModuleRegistry;
use App\Services\Erp\PermissionMatrixService;
use App\Services\Platform\OrganizationLicenseService;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class MobileSalesWritePolicyTest extends TestCase
{
    use RefreshesErpDatabase;

    public function test_receive_stock_accepts_the_website_inventory_permission(): void
    {
        $this->withoutMiddleware([EnsureOrganizationLicenseActive::class]);

        $admin = User::where('username', 'admin')->firstOrFail();
        $organization = Organization::findOrFail($admin->organization_id);
        $organization->forceFill([
            'enabled_modules' => ModuleRegistry::cascade([
                'sales' => true,
                'inventory' => true,
            ]),
        ])->save();
        app(OrganizationLicenseService::class)
            ->forgetResolvedLicense((int) $organization->id);

        PermissionMatrixService::ensure();
        $permissions = Permission::query()
            ->whereIn('permission_code', [
                'centrix_as_mobile.receive_stock_card.view',
                'centrix_as_mobile.receive_stock_card.create',
            ])
            ->pluck('id')
            ->all();
        $this->assertCount(2, $permissions);

        $role = Role::query()->create([
            'role_name' => 'Receive Stock Card '.uniqid(),
            'scope' => 'org',
            'is_active' => true,
        ]);
        foreach ($permissions as $permissionId) {
            DB::table('role_permissions')->insert([
                'role_id' => $role->id,
                'permission_id' => $permissionId,
            ]);
        }

        $user = User::query()->create([
            'organization_id' => $organization->id,
            'branch_id' => $admin->branch_id,
            'role_id' => $role->id,
            'username' => 'receive_stock_card_'.uniqid(),
            'password' => $admin->password,
            'full_name' => 'Receive Stock Card User',
            'is_admin' => false,
            'is_active' => true,
            'login_channels' => ['centrix_as_mobile'],
        ]);
        $issued = $user->createToken('RECEIVE_STOCK_CARD', ['*']);
        $issued->accessToken->forceFill([
            'organization_id' => $user->organization_id,
            'login_channel' => 'centrix_as_mobile',
        ])->save();
        $token = $issued->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/reference/uoms')
            ->assertOk();

        $this->withToken($token)
            ->postJson('/api/v1/inventory/receive', [])
            ->assertUnprocessable();

        $inventoryManageId = Permission::query()
            ->where('permission_code', 'inventory.manage')
            ->value('id');
        $this->assertNotNull($inventoryManageId);
        DB::table('role_permissions')->where([
            'role_id' => $role->id,
            'permission_id' => Permission::query()
                ->where('permission_code', 'centrix_as_mobile.receive_stock_card.create')
                ->value('id'),
        ])->delete();
        DB::table('role_permissions')->insert([
            'role_id' => $role->id,
            'permission_id' => $inventoryManageId,
        ]);
        app(UserPermissionService::class)->forgetRolePermissionCache((int) $role->id);

        $this->withToken($token)
            ->postJson('/api/v1/inventory/receive', [])
            ->assertUnprocessable();
    }

    public function test_products_card_can_load_the_shared_branch_picker_without_admin_access(): void
    {
        $this->withoutMiddleware([EnsureOrganizationLicenseActive::class]);

        $admin = User::where('username', 'admin')->firstOrFail();
        $organization = Organization::findOrFail($admin->organization_id);
        $organization->forceFill([
            'enabled_modules' => ModuleRegistry::cascade([
                'sales' => true,
                'inventory' => true,
            ]),
        ])->save();
        app(OrganizationLicenseService::class)
            ->forgetResolvedLicense((int) $organization->id);

        PermissionMatrixService::ensure();
        $permission = Permission::query()
            ->where('permission_code', 'centrix_as_mobile.products_card.view')
            ->firstOrFail();
        $role = Role::query()->create([
            'role_name' => 'Products Branch Picker '.uniqid(),
            'scope' => 'org',
            'is_active' => true,
        ]);
        DB::table('role_permissions')->insert([
            'role_id' => $role->id,
            'permission_id' => $permission->id,
        ]);

        $user = User::query()->create([
            'organization_id' => $organization->id,
            'branch_id' => $admin->branch_id,
            'role_id' => $role->id,
            'username' => 'products_branch_picker_'.uniqid(),
            'password' => $admin->password,
            'full_name' => 'Products Branch Picker',
            'is_admin' => false,
            'is_active' => true,
            'login_channels' => ['centrix_as_mobile'],
        ]);
        $issued = $user->createToken('PRODUCTS_BRANCH_PICKER', ['*']);
        $issued->accessToken->forceFill([
            'organization_id' => $user->organization_id,
            'login_channel' => 'centrix_as_mobile',
        ])->save();

        $this->withToken($issued->plainTextToken)
            ->getJson('/api/v1/branches?page=1&per_page=100')
            ->assertOk()
            ->assertJsonStructure(['data']);
    }

    public function test_mobile_stock_create_permission_can_load_transfer_branches_and_products(): void
    {
        $this->withoutMiddleware([EnsureOrganizationLicenseActive::class]);

        $admin = User::where('username', 'admin')->firstOrFail();
        $organization = Organization::findOrFail($admin->organization_id);
        $destination = Branch::query()->create([
            'organization_id' => $organization->id,
            'branch_code' => 'MBT'.substr(uniqid(), -6),
            'branch_name' => 'Mobile Transfer Destination',
            'branch_type' => 'retail',
            'is_active' => true,
        ]);
        $organization->forceFill([
            'enabled_modules' => ModuleRegistry::cascade([
                'sales' => true,
                'inventory' => true,
            ]),
        ])->save();
        app(OrganizationLicenseService::class)
            ->forgetResolvedLicense((int) $organization->id);

        PermissionMatrixService::ensure();
        $permission = Permission::query()
            ->where('permission_code', 'centrix_as_mobile.stock_card.create')
            ->firstOrFail();
        $role = Role::query()->create([
            'role_name' => 'Mobile Stock Transfer '.uniqid(),
            'scope' => 'org',
            'is_active' => true,
        ]);
        DB::table('role_permissions')->insert([
            'role_id' => $role->id,
            'permission_id' => $permission->id,
        ]);
        $user = User::query()->create([
            'organization_id' => $organization->id,
            'branch_id' => $admin->branch_id,
            'role_id' => $role->id,
            'username' => 'mobile_stock_transfer_'.uniqid(),
            'password' => $admin->password,
            'full_name' => 'Mobile Stock Transfer User',
            'is_admin' => false,
            'is_active' => true,
            'access_scope' => 'branch',
            'login_channels' => ['centrix_as_mobile'],
        ]);
        $issued = $user->createToken('MOBILE_STOCK_TRANSFER', ['*']);
        $issued->accessToken->forceFill([
            'organization_id' => $user->organization_id,
            'login_channel' => 'centrix_as_mobile',
        ])->save();
        $token = $issued->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/inventory/branch-transfer/branches')
            ->assertOk()
            ->assertJsonStructure(['data' => [['id', 'branch_name']]]);

        $this->withToken($token)
            ->getJson('/api/v1/products?for_branch_transfer=1&fields=lean')
            ->assertOk()
            ->assertJsonStructure(['data']);

        $product = Product::query()
            ->where('organization_id', $organization->id)
            ->firstOrFail();
        CurrentStock::updateOrCreate(
            ['product_code' => $product->product_code, 'branch_id' => $admin->branch_id],
            ['shop_quantity' => 0, 'store_quantity' => 10],
        );
        $this->withToken($token)
            ->postJson('/api/v1/inventory/branch-transfer', [
                'from_branch_id' => $admin->branch_id,
                'to_branch_id' => $destination->id,
                'product_code' => $product->product_code,
                'quantity' => 1,
                'from_location' => 'store',
                'to_location' => 'store',
            ])
            ->assertCreated();
    }

    public function test_orders_card_create_permission_allows_mobile_cart_checkout_routes(): void
    {
        $this->withoutMiddleware([EnsureOrganizationLicenseActive::class]);

        $admin = User::where('username', 'admin')->firstOrFail();
        $organization = Organization::findOrFail($admin->organization_id);
        $organization->forceFill([
            'enabled_modules' => ModuleRegistry::cascade([
                'sales' => true,
                'sales.pos' => true,
                'sales.backend' => true,
                'inventory' => true,
            ]),
        ])->save();
        app(\App\Services\Platform\OrganizationLicenseService::class)
            ->forgetResolvedLicense((int) $organization->id);

        PermissionMatrixService::ensure();
        $role = Role::query()->create([
            'role_name' => 'Orders Card Create '.uniqid(),
            'scope' => 'org',
            'is_active' => true,
        ]);
        $permissionIds = Permission::query()
            ->whereIn('permission_code', [
                'centrix_as_mobile.orders_card.view',
                'centrix_as_mobile.orders_card.create',
            ])
            ->pluck('id')
            ->all();
        $this->assertCount(2, $permissionIds);
        foreach ($permissionIds as $permissionId) {
            DB::table('role_permissions')->insert([
                'role_id' => $role->id,
                'permission_id' => $permissionId,
            ]);
        }

        $user = User::query()->create([
            'organization_id' => $organization->id,
            'branch_id' => $admin->branch_id,
            'role_id' => $role->id,
            'username' => 'orders_card_create_'.uniqid(),
            'password' => $admin->password,
            'full_name' => 'Orders Card Creator',
            'is_admin' => false,
            'is_active' => true,
            'login_channels' => ['centrix_as_mobile'],
        ]);
        $issued = $user->createToken('ORDERS_CARD_CREATE', ['*']);
        $issued->accessToken->forceFill([
            'organization_id' => $user->organization_id,
            'login_channel' => 'centrix_as_mobile',
        ])->save();

        $cart = $this->withToken($issued->plainTextToken)
            ->postJson('/api/v1/sales/carts', [
                'channel' => 'pos',
                'order_source' => 'mobile',
                'branch_id' => $user->branch_id,
            ])
            ->assertCreated()
            ->json();

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/checkout", [
            'sales_workspace' => 'centrix_as_mobile',
        ])->assertUnprocessable();

        $this->patchJson("/api/v1/sales/carts/{$cart['id']}", [])
            ->assertForbidden()
            ->assertJsonPath('code', 'mobile_card_permission_required')
            ->assertJsonPath('action', 'update');
    }

    public function test_website_catalog_permission_allows_mobile_product_writes(): void
    {
        $this->withoutMiddleware([EnsureOrganizationLicenseActive::class]);

        $admin = User::where('username', 'admin')->firstOrFail();
        $organization = Organization::findOrFail($admin->organization_id);
        $organization->forceFill([
            'enabled_modules' => ModuleRegistry::cascade([
                'sales' => true,
                'sales.pos' => false,
                'sales.backend' => true,
                'inventory' => true,
                'customers_suppliers' => true,
            ]),
        ])->save();
        app(\App\Services\Platform\OrganizationLicenseService::class)
            ->forgetResolvedLicense((int) $organization->id);

        PermissionMatrixService::ensure();
        $role = Role::query()->create([
            'role_name' => 'Mobile Sales Write Policy '.uniqid(),
            'scope' => 'org',
            'is_active' => true,
        ]);
        $permissionIds = Permission::query()
            ->whereIn('permission_code', [
                'sales.create',
                'products.manage',
                'customers.manage',
                'sales.collect_payment.create',
                'centrix_as_mobile.customers_card.create',
                'centrix_as_mobile.orders_card.create',
                'centrix_as_mobile.repayment_card.create',
            ])
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $this->assertCount(7, $permissionIds);
        foreach ($permissionIds as $permissionId) {
            DB::table('role_permissions')->insert([
                'role_id' => $role->id,
                'permission_id' => $permissionId,
            ]);
        }

        $user = User::query()->create([
            'organization_id' => $organization->id,
            'branch_id' => $admin->branch_id,
            'role_id' => $role->id,
            'username' => 'mobile_sales_policy_'.uniqid(),
            'password' => $admin->password,
            'full_name' => 'Mobile Sales User',
            'is_admin' => false,
            'is_active' => true,
            'login_channels' => ['backoffice', 'centrix_as_mobile'],
        ]);
        $issued = $user->createToken('MOBILE_SALES_POLICY', ['*']);
        $issued->accessToken->forceFill([
            'organization_id' => $user->organization_id,
            'login_channel' => 'centrix_as_mobile',
        ])->save();
        $token = $issued->plainTextToken;

        $product = Product::query()->firstOrFail();
        $this->withToken($token)
            ->postJson('/api/v1/products', [])
            ->assertUnprocessable();

        $this->withToken($token)
            ->postJson('/api/v1/suppliers', [])
            ->assertForbidden()
            ->assertJsonPath('code', 'mobile_card_permission_required');

        $this->withToken($token)
            ->postJson('/api/v1/expenses', [])
            ->assertForbidden()
            ->assertJsonPath('code', 'mobile_card_permission_required');

        $this->withToken($token)
            ->putJson("/api/v1/products/{$product->product_code}", [
                'product_name' => 'Not allowed',
            ])
            ->assertJsonMissing(['code' => 'mobile_card_permission_required']);

        $this->withToken($token)
            ->postJson('/api/v1/inventory/adjust', [])
            ->assertForbidden()
            ->assertJsonPath('card', 'stock')
            ->assertJsonPath('action', 'update');

        $customerResponse = $this->withToken($token)
            ->postJson('/api/v1/customers', [
                'customer_name' => 'Mobile Sales Customer',
                'customer_type' => 'regular',
                'phone_number' => '0700999888',
            ])
            ->assertCreated();
        $customerNumber = (int) $customerResponse->json('customer_num');

        Sale::query()->create([
            'order_num' => (int) Sale::query()->max('order_num') + 1,
            'branch_id' => $user->branch_id,
            'organization_id' => $user->organization_id,
            'channel' => 'backend',
            'cashier_id' => $user->id,
            'customer_num' => $customerNumber,
            'status' => 'processed',
            'total_vat' => 0,
            'order_total' => 100,
            'payment_status' => 'unpaid',
            'amount_paid' => 0,
        ]);
        $this->withToken($token)
            ->postJson("/api/v1/customers/{$customerNumber}/payments", [
                'payment_method_id' => PaymentMethod::query()->firstOrFail()->id,
                'amount_paid' => 50,
            ])
            ->assertCreated();

        $cart = $this->withToken($token)
            ->postJson('/api/v1/sales/carts', [
                'channel' => 'pos',
                'order_source' => 'pos',
                'branch_id' => $user->branch_id,
            ])
            ->assertCreated()
            ->json();

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
            'product_code' => $product->product_code,
            'quantity' => 1,
        ])->assertCreated();

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/checkout", [
            'status' => 'completed',
            'payment_method_code' => 'CASH',
            'sales_workspace' => 'centrix_as_mobile',
        ])->assertCreated();

        $backofficeToken = $user->createToken('BACKOFFICE_POLICY', ['*']);
        $backofficeToken->accessToken->forceFill([
            'organization_id' => $user->organization_id,
            'login_channel' => 'backoffice',
        ])->save();
        $this->withToken($backofficeToken->plainTextToken)
            ->putJson("/api/v1/products/{$product->product_code}", [
                'product_name' => 'Backoffice edit remains available',
            ])
            ->assertSuccessful();
    }

    public function test_card_crud_permission_is_mobile_only_and_unlocks_the_granted_action(): void
    {
        $this->withoutMiddleware([EnsureOrganizationLicenseActive::class]);

        PermissionMatrixService::ensure();
        $admin = User::where('username', 'admin')->firstOrFail();
        $organization = Organization::findOrFail($admin->organization_id);
        $organization->forceFill([
            'enabled_modules' => ModuleRegistry::cascade([
                'sales' => true,
                'sales.pos' => true,
                'sales.backend' => true,
                'inventory' => true,
            ]),
        ])->save();
        app(\App\Services\Platform\OrganizationLicenseService::class)
            ->forgetResolvedLicense((int) $organization->id);

        $role = Role::query()->create([
            'role_name' => 'Mobile Card Edit '.uniqid(),
            'scope' => 'org',
            'is_active' => true,
        ]);
        $permissionIds = Permission::query()
            ->whereIn('permission_code', [
                'centrix_as_mobile.app.access',
                'centrix_as_mobile.products_card.create',
                'centrix_as_mobile.products_card.edit',
                'centrix_as_mobile.stock_card.edit',
            ])
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $this->assertCount(4, $permissionIds);
        foreach ($permissionIds as $permissionId) {
            DB::table('role_permissions')->insert([
                'role_id' => $role->id,
                'permission_id' => $permissionId,
            ]);
        }

        $user = User::query()->create([
            'organization_id' => $organization->id,
            'branch_id' => $admin->branch_id,
            'role_id' => $role->id,
            'username' => 'mobile_card_edit_'.uniqid(),
            'password' => $admin->password,
            'full_name' => 'Mobile Card Editor',
            'is_admin' => false,
            'is_active' => true,
            'login_channels' => ['backoffice', 'centrix_as_mobile'],
        ]);
        $mobileToken = $user->createToken('MOBILE_CARD_EDIT', ['*']);
        $mobileToken->accessToken->forceFill([
            'organization_id' => $user->organization_id,
            'login_channel' => 'centrix_as_mobile',
        ])->save();
        $product = Product::query()->firstOrFail();

        $this->withToken($mobileToken->plainTextToken)
            ->putJson("/api/v1/products/{$product->product_code}", [
                'product_name' => 'Mobile card update allowed',
            ])
            ->assertSuccessful();

        $this->withToken($mobileToken->plainTextToken)
            ->postJson('/api/v1/inventory/adjust', [])
            ->assertUnprocessable();

        $this->withToken($mobileToken->plainTextToken)
            ->postJson('/api/v1/products', [])
            ->assertUnprocessable();

        $backofficeToken = $user->createToken('BACKOFFICE_CARD_EDIT', ['*']);
        $backofficeToken->accessToken->forceFill([
            'organization_id' => $user->organization_id,
            'login_channel' => 'backoffice',
        ])->save();
        $this->withToken($backofficeToken->plainTextToken)
            ->putJson("/api/v1/products/{$product->product_code}", [
                'product_name' => 'Backoffice still requires ERP permission',
            ])
            ->assertForbidden();

        $this->withToken($backofficeToken->plainTextToken)
            ->postJson('/api/v1/products', [])
            ->assertForbidden();
    }

    public function test_sales_write_policy_does_not_change_backoffice_writes_or_mobile_admins(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $product = Product::query()->firstOrFail();
        PermissionMatrixService::ensure();

        $role = Role::query()->create([
            'role_name' => 'Mobile Non-sales Write Policy '.uniqid(),
            'scope' => 'org',
            'is_active' => true,
        ]);
        DB::table('role_permissions')->insert([
            'role_id' => $role->id,
            'permission_id' => Permission::query()
                ->where('permission_code', 'products.manage')
                ->value('id'),
        ]);
        $user = User::query()->create([
            'organization_id' => $admin->organization_id,
            'branch_id' => $admin->branch_id,
            'role_id' => $role->id,
            'username' => 'mobile_non_sales_policy_'.uniqid(),
            'password' => $admin->password,
            'full_name' => 'Mobile Non-sales User',
            'is_admin' => false,
            'is_active' => true,
            'login_channels' => ['centrix_as_mobile'],
        ]);
        $mobileToken = $user->createToken('MOBILE_NON_SALES_POLICY', ['*']);
        $mobileToken->accessToken->forceFill([
            'organization_id' => $user->organization_id,
            'login_channel' => 'centrix_as_mobile',
        ])->save();

        $this->withToken($mobileToken->plainTextToken)
            ->putJson("/api/v1/products/{$product->product_code}", [
                'product_name' => 'Non-sales mobile edit remains available',
            ])
            ->assertSuccessful();

        $issued = $admin->createToken('MOBILE_ADMIN_POLICY', ['*']);
        $issued->accessToken->forceFill([
            'organization_id' => $admin->organization_id,
            'login_channel' => 'centrix_as_mobile',
        ])->save();

        $this->withToken($issued->plainTextToken)
            ->putJson("/api/v1/products/{$product->product_code}", [
                'product_name' => 'Admin edit remains available',
            ])
            ->assertSuccessful();
    }
}
