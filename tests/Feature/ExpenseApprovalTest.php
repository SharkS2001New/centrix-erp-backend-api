<?php

namespace Tests\Feature;

use App\Models\Expense;
use App\Models\ExpenseGroup;
use App\Models\Organization;
use App\Models\Role;
use App\Models\Till;
use App\Models\TillFloatSession;
use App\Models\User;
use App\Services\Accounting\ExpenseApprovalService;
use App\Services\Erp\PermissionMatrixService;
use App\Services\Notifications\ActionRequestService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class ExpenseApprovalTest extends TestCase
{
    use RefreshesErpDatabase;

    protected function orgAdminShell(array $permissionCodes = ['centrix_as_mobile.app.access']): User
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        PermissionMatrixService::ensure();

        $role = Role::create([
            'role_name' => 'Expense Approval Shell '.uniqid(),
            'scope' => 'org',
            'is_active' => true,
        ]);
        $permissionIds = DB::table('permissions')
            ->whereIn('permission_code', $permissionCodes)
            ->pluck('id')
            ->all();
        $this->assertCount(count($permissionCodes), $permissionIds);
        DB::table('role_permissions')->insert(array_map(
            fn (int $permissionId) => [
                'role_id' => $role->id,
                'permission_id' => $permissionId,
            ],
            $permissionIds,
        ));
        Cache::forget('role_permission_ids:'.$role->id);

        return User::create([
            'organization_id' => $admin->organization_id,
            'branch_id' => $admin->branch_id,
            'role_id' => $role->id,
            'username' => 'expense_shell_'.uniqid(),
            'password' => Hash::make('password'),
            'full_name' => 'Expense Shell Admin',
            'access_scope' => 'org',
            'is_admin' => true,
            'is_active' => true,
        ]);
    }

    protected function tokenForChannel(User $user, string $channel): string
    {
        $user->login_channels = array_values(array_unique([
            ...($user->login_channels ?? []),
            $channel,
        ]));
        $user->save();

        $issued = $user->createToken('expense-test-'.uniqid(), ['*']);
        $issued->accessToken->login_channel = $channel;
        $issued->accessToken->save();

        return $issued->plainTextToken;
    }

    protected function openSessionFor(User $user, Till $till): TillFloatSession
    {
        return TillFloatSession::create([
            'organization_id' => $user->organization_id,
            'till_id' => $till->id,
            'branch_id' => $user->branch_id,
            'cashier_id' => $user->id,
            'session_date' => now()->toDateString(),
            'working_amount' => 1000,
            'float_breakdown' => [],
            'status' => 'open',
            'opened_at' => now(),
        ]);
    }

    public function test_org_admin_without_accounting_role_submits_expense_for_approval(): void
    {
        $user = $this->orgAdminShell();
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/expenses', [
            'branch_id' => $user->branch_id,
            'expense_group_id' => 1,
            'description' => 'Field petty cash',
            'expense_amount' => 350,
            'expense_date' => now()->toDateString(),
            'payment_method_id' => 1,
        ])
            ->assertStatus(202)
            ->assertJsonPath('pending_approval', true);

        $this->assertDatabaseHas('action_requests', [
            'organization_id' => $user->organization_id,
            'type' => 'expense_action',
            'status' => 'pending',
            'requested_by' => $user->id,
        ]);

        $this->assertDatabaseMissing('expenses', [
            'description' => 'Field petty cash',
            'expense_amount' => 350,
        ]);
    }

    public function test_auto_approval_is_limited_to_the_enabled_centrix_clients(): void
    {
        $mobileUser = $this->orgAdminShell();
        $this->assertFalse(app(ExpenseApprovalService::class)->canApprove($mobileUser));
        $organization = Organization::findOrFail($mobileUser->organization_id);
        $settings = $organization->module_settings ?? [];
        $settings['sales'] = array_merge($settings['sales'] ?? [], [
            'auto_approve_expenses' => true,
        ]);
        $organization->update(['module_settings' => $settings]);

        $mobileToken = $this->tokenForChannel($mobileUser, 'centrix_as_mobile');
        $this->withToken($mobileToken)
            ->withHeader('X-Centrix-Client', 'centrixerpasmobileapp')
            ->postJson('/api/v1/expenses', [
                'branch_id' => $mobileUser->branch_id,
                'expense_group_id' => 1,
                'description' => 'Mobile auto-approved expense',
                'expense_amount' => 150,
                'expense_date' => now()->toDateString(),
                'payment_method_id' => 1,
            ])
            ->assertCreated()
            ->assertJsonMissingPath('pending_approval');

        $mismatchedUser = $this->orgAdminShell();
        $this->assertFalse(app(ExpenseApprovalService::class)->canApprove($mismatchedUser));
        $mismatchedToken = $this->tokenForChannel($mismatchedUser, 'backoffice');
        $this->withToken($mismatchedToken)
            ->withHeader('X-Centrix-Client', 'centrixerpasmobileapp')
            ->postJson('/api/v1/expenses', [
                'branch_id' => $mismatchedUser->branch_id,
                'expense_group_id' => 1,
                'description' => 'Mismatched client expense',
                'expense_amount' => 175,
                'expense_date' => now()->toDateString(),
                'payment_method_id' => 1,
            ])
            ->assertStatus(202)
            ->assertJsonPath('pending_approval', true);

        $webUser = $this->orgAdminShell();
        $webToken = $this->tokenForChannel($webUser, 'backoffice');
        $this->withToken($webToken)
            ->withHeader('X-Centrix-Client', 'centrix-erp-web')
            ->postJson('/api/v1/expenses', [
                'branch_id' => $webUser->branch_id,
                'expense_group_id' => 1,
                'description' => 'Web auto-approved expense',
                'expense_amount' => 190,
                'expense_date' => now()->toDateString(),
                'payment_method_id' => 1,
            ])
            ->assertCreated()
            ->assertJsonMissingPath('pending_approval');

        $this->assertDatabaseHas('expenses', [
            'organization_id' => $mobileUser->organization_id,
            'description' => 'Mobile auto-approved expense',
            'expense_amount' => 150,
        ]);
        $this->assertDatabaseHas('expenses', [
            'organization_id' => $webUser->organization_id,
            'description' => 'Web auto-approved expense',
            'expense_amount' => 190,
        ]);
        $this->assertDatabaseMissing('expenses', [
            'description' => 'Mismatched client expense',
        ]);
    }

    public function test_till_expense_auto_approval_is_limited_to_centrix_clients_and_setting(): void
    {
        $mobileUser = $this->orgAdminShell(['centrix_as_mobile.app.access', 'pos.till']);
        $organization = Organization::findOrFail($mobileUser->organization_id);
        $settings = $organization->module_settings ?? [];
        $settings['sales'] = array_merge($settings['sales'] ?? [], [
            'auto_approve_expenses' => true,
            'require_pos_till_float' => true,
        ]);
        $organization->update(['module_settings' => $settings]);

        $till = Till::query()
            ->where('organization_id', $mobileUser->organization_id)
            ->where('branch_id', $mobileUser->branch_id)
            ->firstOrFail();
        $till->update(['cashier_id' => $mobileUser->id, 'lock_mode' => 'user']);
        $session = $this->openSessionFor($mobileUser, $till);
        $groupId = (int) DB::table('expense_groups')
            ->where('organization_id', $mobileUser->organization_id)
            ->value('id');
        $cashMethodId = (int) DB::table('payment_methods')
            ->where('organization_id', $mobileUser->organization_id)
            ->where('method_code', 'CASH')
            ->value('id');
        $this->assertGreaterThan(0, $groupId);
        $this->assertGreaterThan(0, $cashMethodId);

        $this->withToken($this->tokenForChannel($mobileUser, 'centrix_as_mobile'))
            ->withHeader('X-Centrix-Client', 'centrixerpasmobileapp')
            ->postJson("/api/v1/pos/sessions/{$session->id}/expenses", [
                'expense_group_id' => $groupId,
                'expense_amount' => 120,
                'description' => 'Mobile till auto-approved expense',
                'payment_method_id' => $cashMethodId,
            ])
            ->assertCreated();

        $settings['sales']['auto_approve_expenses'] = false;
        $organization->update(['module_settings' => $settings]);

        $pendingUser = $this->orgAdminShell(['centrix_as_mobile.app.access', 'pos.till']);
        $till->update(['cashier_id' => $pendingUser->id]);
        $pendingSession = $this->openSessionFor($pendingUser, $till);
        $this->withToken($this->tokenForChannel($pendingUser, 'centrix_as_mobile'))
            ->withHeader('X-Centrix-Client', 'centrixerpasmobileapp')
            ->postJson("/api/v1/pos/sessions/{$pendingSession->id}/expenses", [
                'expense_group_id' => $groupId,
                'expense_amount' => 80,
                'description' => 'Mobile till pending expense',
                'payment_method_id' => $cashMethodId,
            ])
            ->assertStatus(202)
            ->assertJsonPath('pending_approval', true);

        $otherClientUser = $this->orgAdminShell(['centrix_as_mobile.app.access', 'pos.till']);
        $till->update(['cashier_id' => $otherClientUser->id]);
        $otherClientSession = $this->openSessionFor($otherClientUser, $till);
        $this->withToken($this->tokenForChannel($otherClientUser, 'backoffice'))
            ->postJson("/api/v1/pos/sessions/{$otherClientSession->id}/expenses", [
                'expense_group_id' => $groupId,
                'expense_amount' => 60,
                'description' => 'Other client till expense',
                'payment_method_id' => $cashMethodId,
            ])
            ->assertCreated();

        $this->assertDatabaseHas('expenses', [
            'description' => 'Mobile till auto-approved expense',
            'expense_amount' => 120,
        ]);
        $this->assertDatabaseMissing('expenses', [
            'description' => 'Mobile till pending expense',
        ]);
        $this->assertDatabaseHas('expenses', [
            'description' => 'Other client till expense',
            'expense_amount' => 60,
        ]);
    }

    public function test_accounting_manager_can_create_expense_directly(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $this->postJson('/api/v1/expenses', [
            'branch_id' => $admin->branch_id,
            'expense_group_id' => 1,
            'description' => 'Direct office expense',
            'expense_amount' => 120,
            'expense_date' => now()->toDateString(),
            'payment_method_id' => 1,
        ])
            ->assertCreated()
            ->assertJsonMissingPath('pending_approval');

        $this->assertDatabaseHas('expenses', [
            'description' => 'Direct office expense',
            'expense_amount' => 120,
        ]);
    }

    public function test_archived_expense_category_is_hidden_and_preserves_expense_history(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $categoryName = 'Archived expense category '.uniqid();
        $category = ExpenseGroup::create([
            'organization_id' => $admin->organization_id,
            'group_name' => $categoryName,
        ]);
        $expense = Expense::create([
            'organization_id' => $admin->organization_id,
            'branch_id' => $admin->branch_id,
            'expense_group_id' => $category->id,
            'description' => 'Historical expense',
            'expense_amount' => 80,
            'expense_date' => now()->toDateString(),
            'recorded_by' => $admin->id,
            'payment_method_id' => 1,
        ]);
        Sanctum::actingAs($admin);

        $this->deleteJson("/api/v1/expense-groups/{$category->id}")
            ->assertNoContent();

        $this->getJson('/api/v1/expense-groups?per_page=200')
            ->assertOk()
            ->assertJsonMissing(['group_name' => $categoryName]);
        $this->assertDatabaseHas('expense_groups', [
            'id' => $category->id,
        ]);
        $this->assertNotNull($category->fresh()->deleted_at);
        $this->assertSame(
            $categoryName,
            $expense->fresh()->expenseGroup->group_name,
        );

        $this->postJson('/api/v1/expenses', [
            'branch_id' => $admin->branch_id,
            'expense_group_id' => $category->id,
            'description' => 'Expense with archived category',
            'expense_amount' => 50,
            'expense_date' => now()->toDateString(),
            'payment_method_id' => 1,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['expense_group_id']);
    }

    public function test_accounting_manager_can_approve_pending_expense_action_request(): void
    {
        $requester = $this->orgAdminShell();
        $manager = User::where('username', 'admin')->firstOrFail();

        $actionRequest = app(ActionRequestService::class)->requestApproval($requester, [
            'type' => 'expense_action',
            'module' => 'accounting',
            'reference_type' => 'expense',
            'reference_id' => 0,
            'approver_permission' => 'accounting.manage',
            'title' => 'Expense approval required',
            'message' => 'Petty cash reimbursement',
            'reason' => 'Courier fees',
            'severity' => 'warning',
            'action_url' => '/expenses',
            'allow_duplicate_reference' => true,
            'payload' => [
                'action' => 'create',
                'data' => [
                    'branch_id' => $requester->branch_id,
                    'expense_group_id' => 1,
                    'description' => 'Courier fees',
                    'expense_amount' => 275,
                    'expense_date' => now()->toDateString(),
                    'payment_method_id' => 1,
                ],
                'action_url' => '/expenses',
            ],
        ]);

        Sanctum::actingAs($manager);

        $this->postJson("/api/v1/action-requests/{$actionRequest->id}/approve")
            ->assertOk();

        $this->assertDatabaseHas('expenses', [
            'description' => 'Courier fees',
            'expense_amount' => 275,
        ]);

        $this->assertDatabaseHas('action_requests', [
            'id' => $actionRequest->id,
            'status' => 'approved',
        ]);
    }
}
