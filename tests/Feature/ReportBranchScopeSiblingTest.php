<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Organization;
use App\Models\Role;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

/**
 * Report endpoints that share the ReportController::filters() helper (profit-loss,
 * profit-loss-by-product, payments breakdown, view-backed reports, eod-cashier)
 * previously accepted an explicit branch_id without authorizing it. Branch ids
 * are globally unique, so a user could read another tenant's figures by passing
 * that branch's id. filters() now routes an explicit branch_id through the same
 * 403 guard + org-membership assertion as the retail EOD fix.
 *
 * Also covers the hospitality EOD service, which independently fell back to the
 * raw request branch_id when the controller passed null.
 */
class ReportBranchScopeSiblingTest extends TestCase
{
    use RefreshesErpDatabase;

    /** @return array{org: Organization, branch: Branch} */
    protected function createOtherTenant(): array
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $orgA = Organization::findOrFail($admin->organization_id);

        $orgB = Organization::create([
            'company_code' => 'SIB'.substr(uniqid(), -4),
            'org_name' => 'Sibling Tenant Ltd',
            'org_email' => 'sibling@example.com',
            'primary_tel' => '0700000066',
            'org_address' => 'Nairobi',
            'deployment_profile' => 'wholesale_retail',
            'enabled_modules' => $orgA->enabled_modules,
            'module_settings' => $orgA->module_settings,
        ]);

        $branchB = Branch::create([
            'organization_id' => $orgB->id,
            'branch_code' => 'SIB-HQ',
            'branch_name' => 'Sibling HQ',
            'branch_type' => 'retail',
            'branch_phone' => '0700000066',
            'branch_address' => 'Nairobi',
            'is_active' => true,
        ]);

        Sale::query()->create([
            'order_num' => 960001,
            'branch_id' => $branchB->id,
            'organization_id' => $orgB->id,
            'channel' => 'pos',
            'cashier_id' => $admin->id,
            'status' => 'completed',
            'payment_status' => 'paid',
            'order_total' => 77777,
            'amount_paid' => 77777,
            'cash' => 77777,
            'total_vat' => 0,
            'completed_at' => now(),
        ]);

        return ['org' => $orgB, 'branch' => $branchB];
    }

    protected function branchLimitedUser(): User
    {
        $admin = User::where('username', 'admin')->firstOrFail();

        // Use the Administrator role (full permissions) so a 403 can only come
        // from the branch-scope guard, not a missing report permission. The
        // access_scope + non-admin flag make the user branch-limited.
        $adminRole = Role::where('role_name', 'Administrator')->firstOrFail();

        return User::create([
            'organization_id' => $admin->organization_id,
            'branch_id' => (int) $admin->branch_id,
            'role_id' => $adminRole->id,
            'username' => 'sib_cashier_'.uniqid(),
            'password' => Hash::make('password'),
            'full_name' => 'Sibling Branch Cashier',
            'is_active' => true,
            'is_admin' => false,
            'access_scope' => 'branch',
        ]);
    }

    public function test_profit_loss_org_wide_user_cannot_read_another_orgs_branch(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        ['branch' => $branchB] = $this->createOtherTenant();

        Sanctum::actingAs($admin);
        $today = now()->toDateString();

        $this->getJson("/api/v1/reports/profit-loss?from_date={$today}&to_date={$today}&branch_id={$branchB->id}")
            ->assertForbidden();
    }

    public function test_profit_loss_branch_limited_user_cannot_request_another_branch(): void
    {
        $cashier = $this->branchLimitedUser();
        ['branch' => $branchB] = $this->createOtherTenant();

        Sanctum::actingAs($cashier);
        $today = now()->toDateString();

        $this->getJson("/api/v1/reports/profit-loss?from_date={$today}&to_date={$today}&branch_id={$branchB->id}")
            ->assertForbidden();
    }

    public function test_profit_loss_legitimate_own_branch_still_works(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $this->createOtherTenant();

        Sanctum::actingAs($admin);
        $today = now()->toDateString();

        $this->getJson("/api/v1/reports/profit-loss?from_date={$today}&to_date={$today}&branch_id={$admin->branch_id}")
            ->assertOk();
    }

    public function test_profit_loss_branch_limited_user_own_branch_works(): void
    {
        $cashier = $this->branchLimitedUser();

        Sanctum::actingAs($cashier);
        $today = now()->toDateString();

        // Own branch explicitly, and omitted (auto-filled) — both go through the
        // filters() guard and must return 200 for the caller's own branch.
        $this->getJson("/api/v1/reports/profit-loss?from_date={$today}&to_date={$today}&branch_id={$cashier->branch_id}")
            ->assertOk();
        $this->getJson("/api/v1/reports/profit-loss?from_date={$today}&to_date={$today}")
            ->assertOk();
    }

    public function test_hospitality_eod_org_wide_user_cannot_read_another_orgs_branch(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        ['branch' => $branchB] = $this->createOtherTenant();

        Sanctum::actingAs($admin);
        $today = now()->toDateString();

        $this->getJson("/api/v1/reports/hospitality-eod-report?sale_date={$today}&branch_id={$branchB->id}")
            ->assertForbidden();
    }

    /**
     * The stock report endpoints resolve branch_id in services that read it from
     * the request directly, so they are covered separately from the filters()
     * path. stock-chain was the confirmed cross-tenant leak (its inventory
     * transactions have no organization_id column).
     *
     * @return list<string>
     */
    public static function stockEndpointProvider(): array
    {
        return [
            'stock-on-hand' => ['stock-on-hand'],
            'low-stock' => ['low-stock'],
            'stock-chain' => ['stock-chain'],
            'stock-valuation' => ['stock-valuation'],
        ];
    }

    /** @dataProvider stockEndpointProvider */
    public function test_stock_report_org_wide_user_cannot_read_another_orgs_branch(string $endpoint): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        ['branch' => $branchB] = $this->createOtherTenant();

        Sanctum::actingAs($admin);

        $this->getJson("/api/v1/reports/{$endpoint}?branch_id={$branchB->id}")
            ->assertForbidden();
    }

    /** @dataProvider stockEndpointProvider */
    public function test_stock_report_branch_limited_user_cannot_request_another_branch(string $endpoint): void
    {
        $cashier = $this->branchLimitedUser();

        // A second branch inside the SAME org — branch-limited users must not
        // read it even though it is their own tenant.
        $otherOwnBranch = Branch::create([
            'organization_id' => (int) $cashier->organization_id,
            'branch_code' => 'SAME-ORG-2',
            'branch_name' => 'Same Org Branch Two',
            'branch_type' => 'retail',
            'branch_phone' => '0700000055',
            'branch_address' => 'Nairobi',
            'is_active' => true,
        ]);

        Sanctum::actingAs($cashier);

        $this->getJson("/api/v1/reports/{$endpoint}?branch_id={$otherOwnBranch->id}")
            ->assertForbidden();
    }

    /** @dataProvider stockEndpointProvider */
    public function test_stock_report_legitimate_own_branch_still_works(string $endpoint): void
    {
        $cashier = $this->branchLimitedUser();

        Sanctum::actingAs($cashier);

        // Own branch explicitly, and omitted (auto-filled) — both allowed.
        $this->getJson("/api/v1/reports/{$endpoint}?branch_id={$cashier->branch_id}")
            ->assertOk();
        $this->getJson("/api/v1/reports/{$endpoint}")
            ->assertOk();
    }
}
