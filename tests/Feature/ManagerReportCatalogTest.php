<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Permission;
use App\Models\Role;
use App\Services\Erp\PermissionMatrixService;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class ManagerReportCatalogTest extends TestCase
{
    use RefreshesErpDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        PermissionMatrixService::ensure();
    }

    public function test_mobile_catalog_includes_profit_loss_by_product(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $response = $this->getJson('/api/v1/manager/reports/catalog');
        $response->assertOk();

        $keys = $this->collectCatalogReportKeys($response->json());
        $this->assertContains('profit-loss-by-product', $keys);
    }

    public function test_mobile_catalog_excludes_active_cart_reservations(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $response = $this->getJson('/api/v1/manager/reports/catalog');
        $response->assertOk();

        $keys = $this->collectCatalogReportKeys($response->json());
        $this->assertNotContains('stock-reservations', $keys);
    }

    public function test_mobile_catalog_excludes_hospitality_for_retail_org(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $response = $this->getJson('/api/v1/manager/reports/catalog');
        $response->assertOk();

        $keys = $this->collectCatalogReportKeys($response->json());
        $this->assertNotContains('hospitality-occupancy', $keys);
        $this->assertNotContains('hospitality-eod-cashier', $keys);
        $this->assertNotContains('hospitality-profit-loss', $keys);

        // Retail/wholesale DEMO still keeps sales-domain reports.
        $this->assertContains('daily-sales', $keys);

        $categoryIds = collect($response->json('categories') ?? [])
            ->pluck('id')
            ->all();
        $this->assertNotContains('hospitality', $categoryIds);
    }

    public function test_mobile_catalog_uses_individual_report_permissions(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $user = $this->makeManagerUserWithPermissions($admin, [
            'mobile_manager.app.access',
            'reports.daily_sales.view',
        ]);
        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/manager/reports/catalog');
        $response->assertOk();

        $keys = $this->collectCatalogReportKeys($response->json());
        $this->assertContains('daily-sales', $keys);
        $this->assertNotContains('sales-by-product', $keys);
    }

    public function test_manager_customer_search_returns_matches(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $response = $this->getJson('/api/v1/manager/customers/search?q=admin&per_page=5');
        $response->assertOk();
        $response->assertJsonStructure(['data']);
    }

    public function test_manager_supplier_search_returns_matches(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $response = $this->getJson('/api/v1/manager/suppliers/search?q=sup&per_page=5');
        $response->assertOk();
        $response->assertJsonStructure(['data']);
    }

    /** @param  array<string, mixed>  $payload */
    private function collectCatalogReportKeys(array $payload): array
    {
        $keys = [];

        foreach ($payload['featured'] ?? [] as $item) {
            if (is_array($item) && ! empty($item['key'])) {
                $keys[] = (string) $item['key'];
            }
        }

        foreach ($payload['categories'] ?? [] as $category) {
            if (! is_array($category)) {
                continue;
            }
            foreach ($category['reports'] ?? [] as $item) {
                if (is_array($item) && ! empty($item['key'])) {
                    $keys[] = (string) $item['key'];
                }
            }
        }

        return $keys;
    }

    /** @param list<string> $permissionCodes */
    private function makeManagerUserWithPermissions(User $template, array $permissionCodes): User
    {
        $role = Role::create([
            'role_name' => 'Manager report '.uniqid(),
            'scope' => 'branch',
            'is_active' => true,
        ]);
        $permissionIds = [];
        foreach ($permissionCodes as $code) {
            $permissionId = (int) Permission::where('permission_code', $code)->value('id');
            $this->assertGreaterThan(0, $permissionId, "Missing permission {$code}");
            $permissionIds[] = $permissionId;
        }
        $role->permissions()->sync($permissionIds);

        return User::create([
            'organization_id' => $template->organization_id,
            'branch_id' => $template->branch_id,
            'role_id' => $role->id,
            'username' => 'manager_report_'.uniqid(),
            'password' => Hash::make('password'),
            'full_name' => 'Manager Report User',
            'access_scope' => 'branch',
            'is_active' => true,
            'is_admin' => false,
            'login_channels' => ['manager'],
        ]);
    }
}
