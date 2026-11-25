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
 * The EOD report previously used a supplied branch_id directly, bypassing the
 * branch-access 403 guard and the organization scope. Because branch ids are
 * globally unique, that let a user read another tenant's end-of-day figures by
 * passing that branch's id. These tests lock the fix in.
 */
class EodReportBranchScopeTest extends TestCase
{
    use RefreshesErpDatabase;

    /** @return array{org: Organization, branch: Branch} */
    protected function createOtherTenant(): array
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $orgA = Organization::findOrFail($admin->organization_id);

        $orgB = Organization::create([
            'company_code' => 'EOD'.substr(uniqid(), -4),
            'org_name' => 'Other EOD Tenant Ltd',
            'org_email' => 'eod-other@example.com',
            'primary_tel' => '0700000077',
            'org_address' => 'Nairobi',
            'deployment_profile' => 'wholesale_retail',
            'enabled_modules' => $orgA->enabled_modules,
            'module_settings' => $orgA->module_settings,
        ]);

        $branchB = Branch::create([
            'organization_id' => $orgB->id,
            'branch_code' => 'EOD-HQ',
            'branch_name' => 'Other EOD HQ',
            'branch_type' => 'retail',
            'branch_phone' => '0700000077',
            'branch_address' => 'Nairobi',
            'is_active' => true,
        ]);

        // A completed sale in org B so its EOD would show non-zero gross if leaked.
        Sale::query()->create([
            'order_num' => 970001,
            'branch_id' => $branchB->id,
            'organization_id' => $orgB->id,
            'channel' => 'pos',
            'cashier_id' => $admin->id,
            'status' => 'completed',
            'payment_status' => 'paid',
            'order_total' => 54321,
            'amount_paid' => 54321,
            'cash' => 54321,
            'total_vat' => 0,
            'completed_at' => now(),
        ]);

        return ['org' => $orgB, 'branch' => $branchB];
    }

    public function test_org_wide_user_cannot_read_another_orgs_branch_eod(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail(); // org-wide, org A
        ['branch' => $branchB] = $this->createOtherTenant();

        Sanctum::actingAs($admin);

        $today = now()->toDateString();
        $this->getJson("/api/v1/reports/eod-report?sale_date={$today}&branch_id={$branchB->id}")
            ->assertForbidden();
    }

    public function test_branch_limited_user_cannot_request_another_branch(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $ownBranchId = (int) $admin->branch_id;

        // A branch-limited user in org A, assigned to the admin's branch.
        // Administrator role so the 403 can only come from the branch-scope
        // guard, not a missing report permission.
        $adminRole = Role::where('role_name', 'Administrator')->firstOrFail();
        $cashier = User::create([
            'organization_id' => $admin->organization_id,
            'branch_id' => $ownBranchId,
            'role_id' => $adminRole->id,
            'username' => 'eod_cashier_'.uniqid(),
            'password' => Hash::make('password'),
            'full_name' => 'EOD Branch Cashier',
            'is_active' => true,
            'is_admin' => false,
            'access_scope' => 'branch',
        ]);

        ['branch' => $branchB] = $this->createOtherTenant();

        Sanctum::actingAs($cashier);
        $today = now()->toDateString();

        // Another org's branch -> 403.
        $this->getJson("/api/v1/reports/eod-report?sale_date={$today}&branch_id={$branchB->id}")
            ->assertForbidden();
    }

    public function test_legitimate_own_branch_eod_still_works_and_excludes_other_org(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        ['org' => $orgB, 'branch' => $branchB] = $this->createOtherTenant();

        // Baseline: org A's own EOD gross before org B exists (captured via a
        // fresh request that only sees org A data).
        Sanctum::actingAs($admin);
        $today = now()->toDateString();

        $body = $this->getJson("/api/v1/reports/eod-report?sale_date={$today}&branch_id={$admin->branch_id}")
            ->assertOk()
            ->json();

        $this->assertArrayHasKey('summary', $body);
        $this->assertSame((int) $admin->branch_id, (int) $body['branch_id']);

        // Org B's unique 54,321 sale is the only sale of that value anywhere, so
        // if it leaked into org A's figures the gross would be at least that.
        // Deterministic regardless of seed totals: org A's gross must stay below it.
        $this->assertLessThan(
            54321.0,
            (float) ($body['summary']['gross_sales'] ?? 0),
            "Org A EOD gross must not include org B's branch {$branchB->id} sale.",
        );
    }

    public function test_branch_limited_user_own_branch_eod_works(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $ownBranchId = (int) $admin->branch_id;

        $adminRole = Role::where('role_name', 'Administrator')->firstOrFail();
        $cashier = User::create([
            'organization_id' => $admin->organization_id,
            'branch_id' => $ownBranchId,
            'role_id' => $adminRole->id,
            'username' => 'eod_cashier_ok_'.uniqid(),
            'password' => Hash::make('password'),
            'full_name' => 'EOD Own Branch Cashier',
            'is_active' => true,
            'is_admin' => false,
            'access_scope' => 'branch',
        ]);

        Sanctum::actingAs($cashier);
        $today = now()->toDateString();

        // Own branch explicitly, and omitted (auto-filled) — both allowed, scoped
        // to the cashier's own branch.
        $this->getJson("/api/v1/reports/eod-report?sale_date={$today}&branch_id={$ownBranchId}")
            ->assertOk()
            ->assertJsonPath('branch_id', $ownBranchId);

        $this->getJson("/api/v1/reports/eod-report?sale_date={$today}")
            ->assertOk()
            ->assertJsonPath('branch_id', $ownBranchId);
    }

    public function test_org_wide_user_without_branch_filter_still_works(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $this->createOtherTenant();

        Sanctum::actingAs($admin);
        $today = now()->toDateString();

        $this->getJson("/api/v1/reports/eod-report?sale_date={$today}")
            ->assertOk();
    }
}
