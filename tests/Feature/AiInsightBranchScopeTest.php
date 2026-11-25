<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Organization;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\Ai\AiInsightDataBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

/**
 * AiInsightDataBuilder calls LowStockReportService outside the report controller.
 * When the service stopped reading branch_id from the request, these callers had
 * to pass the user's authorized branch explicitly — otherwise a branch-limited
 * user's AI low-stock insights silently expanded to every branch in the org.
 *
 * LowStockReportService SUMS stock per product across the selected branches, so
 * a product that is out of stock in the branch-limited user's own branch but
 * fully stocked in a SECOND same-org branch is:
 *   - low for the branch-limited user (their branch sums to 0), but
 *   - NOT low for an org-wide user (the two branches sum to a high total).
 * That difference is the signal these tests assert.
 */
class AiInsightBranchScopeTest extends TestCase
{
    use RefreshesErpDatabase;

    public function test_branch_limited_ai_low_stock_scopes_to_own_branch(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $org = Organization::findOrFail($admin->organization_id);
        $ownBranchId = (int) $admin->branch_id;

        // Second branch in the SAME org.
        $otherBranch = Branch::create([
            'organization_id' => $org->id,
            'branch_code' => 'AI-B2',
            'branch_name' => 'AI Branch Two',
            'branch_type' => 'retail',
            'branch_phone' => '0700000044',
            'branch_address' => 'Nairobi',
            'is_active' => true,
        ]);

        // Silence every other product so only our fixture product can register as
        // low-stock, making the counts deterministic regardless of seed data.
        Product::query()->where('organization_id', $org->id)->update([
            'low_stock_alert_enabled' => false,
        ]);
        DB::table('current_stock as cs')
            ->join('branches as br', 'br.id', '=', 'cs.branch_id')
            ->where('br.organization_id', $org->id)
            ->update(['cs.shop_quantity' => 500, 'cs.store_quantity' => 500]);

        $product = Product::query()->where('organization_id', $org->id)->firstOrFail();

        // Out of stock in the user's own branch, fully stocked in the other branch.
        // An out-of-stock branch total (<= 0) is always flagged low, regardless of
        // the alert flag, so this does not depend on reorder_point config.
        DB::table('current_stock')->updateOrInsert(
            ['product_code' => $product->product_code, 'branch_id' => $ownBranchId],
            ['shop_quantity' => 0, 'store_quantity' => 0],
        );
        DB::table('current_stock')->updateOrInsert(
            ['product_code' => $product->product_code, 'branch_id' => $otherBranch->id],
            ['shop_quantity' => 500, 'store_quantity' => 500],
        );

        $cashier = $this->branchLimitedUser($org->id, $ownBranchId);
        $builder = app(AiInsightDataBuilder::class);

        $branchLimitedLow = $this->lowStockCardValue($builder->dashboardCards($org, $cashier));
        $orgWideLow = $this->lowStockCardValue($builder->dashboardCards($org, $admin));

        // The branch-limited user sees the product as low (own branch = 0).
        // The org-wide user does not (0 + 500 summed across branches).
        $this->assertSame(1, $branchLimitedLow, 'Branch-limited user must see the own-branch out-of-stock product as low.');
        $this->assertSame(0, $orgWideLow, 'Org-wide user must not see it as low (other branch covers it).');
    }

    private function lowStockCardValue(array $cards): int
    {
        foreach ($cards['cards'] ?? [] as $card) {
            if (($card['id'] ?? '') === 'low_stock') {
                return (int) ($card['value'] ?? 0);
            }
        }

        return -1;
    }

    private function branchLimitedUser(int $organizationId, int $branchId): User
    {
        $adminRole = Role::where('role_name', 'Administrator')->firstOrFail();

        return User::create([
            'organization_id' => $organizationId,
            'branch_id' => $branchId,
            'role_id' => $adminRole->id,
            'username' => 'ai_cashier_'.uniqid(),
            'password' => Hash::make('password'),
            'full_name' => 'AI Branch Cashier',
            'is_active' => true,
            'is_admin' => false,
            'access_scope' => 'branch',
        ]);
    }
}
