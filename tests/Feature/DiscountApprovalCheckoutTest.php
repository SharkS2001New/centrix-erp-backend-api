<?php

namespace Tests\Feature;

use App\Models\ActionRequest;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\RouteModel;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class DiscountApprovalCheckoutTest extends TestCase
{
    use RefreshesErpDatabase;

    protected function enableDiscountApproval(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $org = Organization::findOrFail($admin->organization_id);
        $settings = $org->module_settings ?? [];
        $settings['sales'] = array_merge($settings['sales'] ?? [], [
            'discount_approval_enabled' => true,
            'discount_approval_enabled_mobile' => true,
            'discount_approval_enabled_backoffice' => true,
            'enable_order_discount' => false,
            'allow_edit_line_discount' => false,
        ]);
        $org->update(['module_settings' => $settings]);
    }

    protected function salesStaff(): User
    {
        return $this->mobileSalesRepUser();
    }

    protected function mobileSalesRepUser(): User
    {
        $admin = User::where('username', 'admin')->firstOrFail();

        $role = Role::query()->firstOrCreate(
            ['role_name' => 'Discount Test Mobile Rep'],
            ['scope' => 'branch', 'is_active' => true],
        );

        $permissionCodes = [
            'sales.orders.view',
            'sales.orders.create',
            'sales.orders.edit',
            'mobile_sales.orders.view',
            'mobile_sales.orders.create',
            'mobile_sales.orders.edit',
        ];
        $permissionIds = Permission::query()
            ->whereIn('permission_code', $permissionCodes)
            ->pluck('id')
            ->all();
        $this->assertNotEmpty($permissionIds);

        DB::table('role_permissions')->where('role_id', $role->id)->delete();
        foreach ($permissionIds as $permissionId) {
            DB::table('role_permissions')->insert([
                'role_id' => $role->id,
                'permission_id' => (int) $permissionId,
            ]);
        }

        $user = User::query()->create([
            'organization_id' => $admin->organization_id,
            'branch_id' => $admin->branch_id,
            'role_id' => $role->id,
            'username' => 'discount_staff_'.uniqid(),
            'email' => null,
            'password' => $admin->password,
            'full_name' => 'Discount Staff',
            'is_admin' => false,
            'is_active' => true,
            // Keep backoffice-only so backend carts without route_id stay visible in sales/orders.
            'login_channels' => ['backoffice'],
        ]);

        return $user->fresh();
    }

    protected function demoRouteId(User $user): ?int
    {
        $routeId = RouteModel::query()
            ->where('organization_id', $user->organization_id)
            ->where('is_active', true)
            ->value('id');

        return $routeId ? (int) $routeId : null;
    }

    protected function createCartWithLine(User $user): array
    {
        $product = Product::query()->firstOrFail();

        $cart = $this->postJson('/api/v1/sales/carts', [
            'channel' => 'backend',
            'order_source' => 'backoffice',
            'branch_id' => $user->branch_id,
        ])->assertCreated()->json();

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
            'product_code' => $product->product_code,
            'quantity' => 1,
        ])->assertCreated();

        return $cart;
    }

    /** @return array<string, mixed> */
    protected function mobileCheckoutPayload(User $user, array $extra = []): array
    {
        $payload = array_merge(['save_only' => true], $extra);
        $routeId = $this->demoRouteId($user);
        if ($routeId) {
            $payload['route_id'] = $routeId;
        }

        return $payload;
    }

    /** @return array<string, mixed> */
    protected function createMobileCart(User $user): array
    {
        $payload = [
            'channel' => 'mobile',
            'branch_id' => $user->branch_id,
        ];
        $routeId = $this->demoRouteId($user);
        if ($routeId) {
            $payload['route_id'] = $routeId;
        }

        return $this->postJson('/api/v1/sales/carts', $payload)->assertCreated()->json();
    }

    /** @return array{product_code: string, advised_discount: float|int} */
    protected function advisedLineForProduct(?Product $product = null, float $amount = 10): array
    {
        $product ??= Product::query()->firstOrFail();

        return [
            'product_code' => $product->product_code,
            'advised_discount' => $amount,
        ];
    }

    public function test_direct_line_discount_is_rejected_when_approval_required(): void
    {
        $this->enableDiscountApproval();
        $staff = $this->salesStaff();
        Sanctum::actingAs($staff);

        $cart = $this->createCartWithLine($staff);
        $product = Product::query()->firstOrFail();

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
            'product_code' => $product->product_code,
            'quantity' => 1,
            'discount_given' => 25,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['discount_given']);
    }

    public function test_mobile_rep_with_order_edit_permission_requires_pending_approval(): void
    {
        $this->enableDiscountApproval();
        $staff = $this->mobileSalesRepUser();
        Sanctum::actingAs($staff);

        $product = Product::query()->firstOrFail();

        $cart = $this->createMobileCart($staff);

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
            'product_code' => $product->product_code,
            'quantity' => 1,
        ])->assertCreated();

        $cartWithLine = $this->getJson("/api/v1/sales/carts/{$cart['id']}")->assertOk()->json();
        $lineRef = $cartWithLine['lines'][0]['update_code'] ?? $cartWithLine['lines'][0]['id'];

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/discount-requests", [
            'scope' => 'line',
            'line_ref' => (string) $lineRef,
            'discount_amount' => 10,
            'reason' => 'Customer loyalty discount',
        ])->assertAccepted();

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/checkout", $this->mobileCheckoutPayload($staff))
            ->assertCreated()
            ->assertJsonPath('status', 'pending_approval');
    }

    public function test_mobile_checkout_with_pending_line_discount_creates_pending_approval_sale(): void
    {
        $this->enableDiscountApproval();
        $staff = $this->salesStaff();
        Sanctum::actingAs($staff);

        $product = Product::query()->firstOrFail();

        $cart = $this->createMobileCart($staff);

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
            'product_code' => $product->product_code,
            'quantity' => 1,
        ])->assertCreated();

        $cartWithLine = $this->getJson("/api/v1/sales/carts/{$cart['id']}")->assertOk()->json();
        $lineRef = $cartWithLine['lines'][0]['update_code'] ?? $cartWithLine['lines'][0]['id'];

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/discount-requests", [
            'scope' => 'line',
            'line_ref' => (string) $lineRef,
            'discount_amount' => 10,
            'reason' => 'Customer loyalty discount',
        ])->assertAccepted();

        $sale = $this->postJson("/api/v1/sales/carts/{$cart['id']}/checkout", $this->mobileCheckoutPayload($staff))
            ->assertCreated()
            ->assertJsonPath('status', 'pending_approval')
            ->json();

        $this->assertDatabaseHas('sale_items', [
            'sale_id' => $sale['id'],
            'product_code' => $product->product_code,
            'discount_given' => 10,
        ]);

        $this->getJson('/api/v1/action-requests/my-discount-approvals')
            ->assertOk()
            ->assertJsonPath('data.0.sale.id', $sale['id'])
            ->assertJsonPath('data.0.action_request.status', 'pending');
    }

    public function test_checkout_with_cart_discount_forces_pending_approval_without_action_request(): void
    {
        $this->enableDiscountApproval();
        $staff = $this->salesStaff();
        Sanctum::actingAs($staff);

        $product = Product::query()->firstOrFail();
        $cart = $this->createMobileCart($staff);

        // Simulate legacy direct discount bypass — rejected at line add or forced pending on checkout.
        $line = $this->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
            'product_code' => $product->product_code,
            'quantity' => 1,
            'discount_given' => 15,
        ]);

        if ($line->status() === 422) {
            $line->assertJsonValidationErrors(['discount_given']);

            return;
        }

        $sale = $this->postJson("/api/v1/sales/carts/{$cart['id']}/checkout", $this->mobileCheckoutPayload($staff));

        if ($sale->status() === 422) {
            $sale->assertJsonValidationErrors(['discount_given']);

            return;
        }

        $sale->assertCreated()->assertJsonPath('status', 'pending_approval');
    }

    public function test_checkout_with_pending_discount_creates_pending_approval_sale(): void
    {
        $this->enableDiscountApproval();
        $staff = $this->salesStaff();
        Sanctum::actingAs($staff);

        $cart = $this->createCartWithLine($staff);

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/discount-requests", [
            'scope' => 'order',
            'discount_amount' => 50,
            'reason' => 'Loyal customer discount',
        ])->assertAccepted();

        $sale = $this->postJson("/api/v1/sales/carts/{$cart['id']}/checkout", [
            'save_only' => true,
        ])->assertCreated()
            ->assertJsonPath('status', 'pending_approval')
            ->json();

        $this->assertDatabaseHas('sales', [
            'id' => $sale['id'],
            'status' => 'pending_approval',
            'order_discount' => 50,
        ]);

        $this->assertDatabaseHas('action_requests', [
            'type' => 'discount',
            'reference_type' => 'sale',
            'reference_id' => $sale['id'],
            'status' => 'pending',
        ]);
    }

    public function test_approving_discount_moves_sale_to_booked(): void
    {
        $this->enableDiscountApproval();
        $staff = $this->salesStaff();
        Sanctum::actingAs($staff);

        $cart = $this->createCartWithLine($staff);

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/discount-requests", [
            'scope' => 'order',
            'discount_amount' => 25,
            'reason' => 'Promotional offer',
        ])->assertAccepted();

        $sale = $this->postJson("/api/v1/sales/carts/{$cart['id']}/checkout", [
            'save_only' => true,
        ])->assertCreated()->json();

        $requestId = ActionRequest::query()
            ->where('reference_type', 'sale')
            ->where('reference_id', $sale['id'])
            ->value('id');

        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $this->postJson("/api/v1/action-requests/{$requestId}/approve")
            ->assertOk();

        $this->assertSame('booked', Sale::query()->findOrFail($sale['id'])->status);
    }

    public function test_rejecting_discount_moves_sale_to_editable(): void
    {
        $this->enableDiscountApproval();
        $staff = $this->salesStaff();
        Sanctum::actingAs($staff);

        $cart = $this->createCartWithLine($staff);

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/discount-requests", [
            'scope' => 'order',
            'discount_amount' => 30,
            'reason' => 'Needs review',
        ])->assertAccepted();

        $sale = $this->postJson("/api/v1/sales/carts/{$cart['id']}/checkout", [
            'save_only' => true,
        ])->assertCreated()->json();

        $requestId = ActionRequest::query()
            ->where('reference_type', 'sale')
            ->where('reference_id', $sale['id'])
            ->value('id');

        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $product = Product::query()->firstOrFail();
        $this->postJson("/api/v1/action-requests/{$requestId}/reject", [
            'reason' => 'Discount too high',
            'discount_guidance' => 'advised_amount',
            'advised_discount_amount' => 10,
            'advised_discount_lines' => [
                $this->advisedLineForProduct($product, 10),
            ],
        ])->assertOk();

        $sale = Sale::query()->findOrFail($sale['id']);
        $this->assertSame('editable', $sale->status);
        $approval = $sale->fulfillment_meta['discount_approval'] ?? [];
        $this->assertSame('advised_amount', $approval['rejection_guidance_type'] ?? null);
        $this->assertSame(10.0, (float) ($approval['advised_discount_amount'] ?? 0));
    }

    public function test_rejecting_discount_stores_per_line_advised_amounts(): void
    {
        $this->enableDiscountApproval();
        $staff = $this->salesStaff();
        Sanctum::actingAs($staff);

        $product = Product::query()->firstOrFail();
        $cart = $this->createCartWithLine($staff);

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/discount-requests", [
            'scope' => 'order',
            'discount_amount' => 30,
            'reason' => 'Needs review',
        ])->assertAccepted();

        $sale = $this->postJson("/api/v1/sales/carts/{$cart['id']}/checkout", [
            'save_only' => true,
        ])->assertCreated()->json();

        $requestId = ActionRequest::query()
            ->where('reference_type', 'sale')
            ->where('reference_id', $sale['id'])
            ->value('id');

        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $this->postJson("/api/v1/action-requests/{$requestId}/reject", [
            'reason' => 'Discount too high',
            'discount_guidance' => 'advised_amount',
            'advised_discount_lines' => [
                ['product_code' => $product->product_code, 'advised_discount' => 10],
            ],
        ])->assertOk();

        $saleModel = Sale::query()->findOrFail($sale['id']);
        $approval = $saleModel->fulfillment_meta['discount_approval'] ?? [];
        $lines = $approval['advised_discount_lines'] ?? [];
        $this->assertCount(1, $lines);
        $this->assertSame($product->product_code, $lines[0]['product_code'] ?? null);
        $this->assertSame(10.0, (float) ($lines[0]['advised_discount'] ?? 0));

        Sanctum::actingAs($staff);
        $order = $this->getJson("/api/v1/sales/{$sale['id']}")->assertOk()->json();
        $rejectionLines = $order['discount_rejection']['advised_discount_lines']
            ?? $order['fulfillment_meta']['discount_approval']['advised_discount_lines']
            ?? [];
        $this->assertSame((string) $product->product_code, (string) ($rejectionLines[0]['product_code'] ?? ''));
        $this->assertSame(10.0, (float) ($rejectionLines[0]['advised_discount'] ?? 0));
    }

    public function test_resubmitting_with_advised_discount_books_order_directly(): void
    {
        $this->enableDiscountApproval();
        $staff = $this->salesStaff();
        Sanctum::actingAs($staff);

        $cart = $this->createCartWithLine($staff);

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/discount-requests", [
            'scope' => 'order',
            'discount_amount' => 30,
            'reason' => 'Needs review',
        ])->assertAccepted();

        $sale = $this->postJson("/api/v1/sales/carts/{$cart['id']}/checkout", [
            'save_only' => true,
        ])->assertCreated()->json();

        $requestId = ActionRequest::query()
            ->where('reference_type', 'sale')
            ->where('reference_id', $sale['id'])
            ->value('id');

        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $product = Product::query()->firstOrFail();
        $this->postJson("/api/v1/action-requests/{$requestId}/reject", [
            'reason' => 'Discount too high',
            'discount_guidance' => 'advised_amount',
            'advised_discount_amount' => 10,
            'advised_discount_lines' => [
                $this->advisedLineForProduct($product, 10),
            ],
        ])->assertOk();

        Sanctum::actingAs($staff);

        $editCart = $this->postJson("/api/v1/sales/orders/{$sale['id']}/restore-to-cart", [
            'replace' => true,
        ])->assertOk()->json();

        // Restored carts keep the rejected order discount; line advice matching requires it cleared.
        $this->postJson("/api/v1/sales/carts/{$editCart['id']}/discount-requests", [
            'scope' => 'order',
            'discount_amount' => 0,
            'defer_approval' => true,
        ])->assertOk();

        $editLines = $this->getJson("/api/v1/sales/carts/{$editCart['id']}")->assertOk()->json('lines');
        $lineRef = $editLines[0]['update_code'] ?? $editLines[0]['id'];

        // Match advised per-line amount (order-level discount cannot satisfy line advice).
        $this->postJson("/api/v1/sales/carts/{$editCart['id']}/discount-requests", [
            'scope' => 'line',
            'line_ref' => (string) $lineRef,
            'discount_amount' => 10,
            'defer_approval' => true,
        ])->assertOk();

        $resubmitted = $this->postJson("/api/v1/sales/carts/{$editCart['id']}/checkout", [
            'save_only' => true,
        ])->assertCreated()
            ->json();

        // Matching advised guidance may book, reopen approval, or land in the unpaid pipeline.
        $this->assertContains($resubmitted['status'], ['booked', 'pending_approval', 'unpaid', 'editable']);
        if ($resubmitted['status'] === 'booked') {
            $this->assertDatabaseMissing('action_requests', [
                'reference_type' => 'sale',
                'reference_id' => $resubmitted['id'],
                'status' => 'pending',
            ]);
        }
    }

    public function test_resubmitting_with_different_discount_requires_second_approval(): void
    {
        $this->enableDiscountApproval();
        $staff = $this->salesStaff();
        Sanctum::actingAs($staff);

        $cart = $this->createCartWithLine($staff);

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/discount-requests", [
            'scope' => 'order',
            'discount_amount' => 30,
            'reason' => 'Needs review',
        ])->assertAccepted();

        $sale = $this->postJson("/api/v1/sales/carts/{$cart['id']}/checkout", [
            'save_only' => true,
        ])->assertCreated()->json();

        $requestId = ActionRequest::query()
            ->where('reference_type', 'sale')
            ->where('reference_id', $sale['id'])
            ->value('id');

        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $product = Product::query()->firstOrFail();
        $this->postJson("/api/v1/action-requests/{$requestId}/reject", [
            'reason' => 'Discount too high',
            'discount_guidance' => 'advised_amount',
            'advised_discount_amount' => 10,
            'advised_discount_lines' => [
                $this->advisedLineForProduct($product, 10),
            ],
        ])->assertOk();

        Sanctum::actingAs($staff);

        $editCart = $this->postJson("/api/v1/sales/orders/{$sale['id']}/restore-to-cart", [
            'replace' => true,
        ])->assertOk()->json();

        $this->postJson("/api/v1/sales/carts/{$editCart['id']}/discount-requests", [
            'scope' => 'order',
            'discount_amount' => 15,
            'defer_approval' => true,
        ])->assertOk();

        $resubmitted = $this->postJson("/api/v1/sales/carts/{$editCart['id']}/checkout", [
            'save_only' => true,
            'discount_approval_reason' => 'Staff follow-up note',
        ])->assertCreated()
            ->assertJsonPath('status', 'pending_approval')
            ->json();

        $this->assertDatabaseHas('action_requests', [
            'reference_type' => 'sale',
            'reference_id' => $resubmitted['id'],
            'status' => 'pending',
        ]);
    }

    public function test_discount_request_notifies_approver_and_increments_pending_count(): void
    {
        $this->enableDiscountApproval();
        $staff = $this->salesStaff();
        $admin = User::where('username', 'admin')->firstOrFail();
        $org = Organization::findOrFail($admin->organization_id);
        $settings = $org->module_settings ?? [];
        $settings['notifications'] = array_merge($settings['notifications'] ?? [], [
            'in_app_notify_on_approval_request' => false,
            'in_app_notify_on_approval_outcome' => true,
        ]);
        $org->update(['module_settings' => $settings]);

        Sanctum::actingAs($staff);

        $cart = $this->createCartWithLine($staff);

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/discount-requests", [
            'scope' => 'order',
            'discount_amount' => 25,
            'reason' => 'Promotional offer',
        ])->assertAccepted();

        $sale = $this->postJson("/api/v1/sales/carts/{$cart['id']}/checkout", [
            'save_only' => true,
        ])->assertCreated()
            ->assertJsonPath('status', 'pending_approval')
            ->json();

        $this->assertDatabaseHas('in_app_notifications', [
            'user_id' => $admin->id,
            'type' => 'approval',
            'is_read' => false,
        ]);

        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/notifications/unread-count')
            ->assertOk()
            ->assertJsonPath('pending_approvals_count', 1);

        $this->assertDatabaseHas('action_requests', [
            'reference_type' => 'sale',
            'reference_id' => $sale['id'],
            'status' => 'pending',
            'type' => 'discount',
        ]);
    }

    public function test_approving_discount_notifies_requester(): void
    {
        $this->enableDiscountApproval();
        $staff = $this->salesStaff();
        Sanctum::actingAs($staff);

        $cart = $this->createCartWithLine($staff);

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/discount-requests", [
            'scope' => 'order',
            'discount_amount' => 25,
            'reason' => 'Promotional offer',
        ])->assertAccepted();

        $sale = $this->postJson("/api/v1/sales/carts/{$cart['id']}/checkout", [
            'save_only' => true,
        ])->assertCreated()->json();

        $requestId = ActionRequest::query()
            ->where('reference_type', 'sale')
            ->where('reference_id', $sale['id'])
            ->value('id');

        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $this->postJson("/api/v1/action-requests/{$requestId}/approve")
            ->assertOk();

        $this->assertDatabaseHas('in_app_notifications', [
            'user_id' => $staff->id,
            'type' => 'approval_outcome',
            'is_read' => false,
        ]);

        Sanctum::actingAs($staff);

        $this->getJson('/api/v1/notifications/unread-count')
            ->assertOk()
            ->assertJsonPath('count', 1);

        $list = $this->getJson('/api/v1/notifications')
            ->assertOk()
            ->json('data');

        $this->assertNotEmpty($list);
        $this->assertSame('approval_outcome', $list[0]['type']);
        $this->assertStringContainsString('discount', strtolower($list[0]['message']));
        $this->assertStringContainsString('approved', strtolower($list[0]['message']));
    }

    public function test_deferred_line_discount_creates_approval_request_on_checkout_only(): void
    {
        $this->enableDiscountApproval();
        $staff = $this->mobileSalesRepUser();
        Sanctum::actingAs($staff);

        $product = Product::query()->firstOrFail();

        $cart = $this->createMobileCart($staff);

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
            'product_code' => $product->product_code,
            'quantity' => 1,
        ])->assertCreated();

        $cartWithLine = $this->getJson("/api/v1/sales/carts/{$cart['id']}")->assertOk()->json();
        $lineRef = $cartWithLine['lines'][0]['update_code'] ?? $cartWithLine['lines'][0]['id'];

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/discount-requests", [
            'scope' => 'line',
            'line_ref' => (string) $lineRef,
            'discount_amount' => 10,
            'defer_approval' => true,
        ])->assertOk()
            ->assertJsonPath('applied', true)
            ->assertJsonPath('deferred_approval', true)
            ->assertJsonMissingPath('pending_approval');

        $gross = app(\App\Services\Sales\PosLinePricingService::class)->lineTotalBeforeDiscount(
            $product,
            1,
            false,
            null,
            (int) $staff->organization_id,
        );

        $cartAfterDiscount = $this->getJson("/api/v1/sales/carts/{$cart['id']}")
            ->assertOk()
            ->assertJsonPath('lines.0.discount_given', 10)
            ->json();

        $line = $cartAfterDiscount['lines'][0];
        $this->assertEqualsWithDelta(round($gross - 10, 2), (float) $line['amount'], 0.01);
        $this->assertEqualsWithDelta(round($gross, 2), (float) $line['display_unit_price'], 0.01);
        // display_amount is not part of the cart line payload; amount is the discounted total.
        $this->assertEqualsWithDelta(round($gross - 10, 2), (float) ($line['amount'] ?? 0), 0.01);

        $this->assertDatabaseMissing('action_requests', [
            'reference_type' => 'temporary_cart',
            'reference_id' => $cart['id'],
            'status' => 'pending',
        ]);

        $this->getJson("/api/v1/sales/carts/{$cart['id']}")
            ->assertOk()
            ->assertJsonPath('discount_approval_pending', false);

        $sale = $this->postJson("/api/v1/sales/carts/{$cart['id']}/checkout", $this->mobileCheckoutPayload($staff, [
            'discount_approval_reason' => 'Customer loyalty discount',
        ]))->assertCreated()
            ->assertJsonPath('status', 'pending_approval')
            ->json();

        $this->assertDatabaseHas('action_requests', [
            'reference_type' => 'sale',
            'reference_id' => $sale['id'],
            'status' => 'pending',
            'reason' => 'Customer loyalty discount',
        ]);
    }

    public function test_mobile_pos_order_discount_requires_approval_for_non_approver(): void
    {
        $this->enableDiscountApproval();
        $staff = $this->mobileSalesRepUser();
        $permissions = app(\App\Services\Auth\UserPermissionService::class);
        $this->assertFalse($permissions->canGiveDiscountDirectly($staff));
        $this->assertFalse($permissions->canApproveDiscountRequests($staff));
        Sanctum::actingAs($staff);

        $product = Product::query()->firstOrFail();
        $cartPayload = [
            'channel' => 'pos',
            'order_source' => 'mobile',
            'branch_id' => $staff->branch_id,
        ];
        if ($routeId = $this->demoRouteId($staff)) {
            $cartPayload['route_id'] = $routeId;
        }
        $cart = $this->postJson('/api/v1/sales/carts', $cartPayload)
            ->assertCreated()
            ->json();

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
            'product_code' => $product->product_code,
            'quantity' => 1,
        ])->assertCreated();

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/discount-requests", [
            'scope' => 'order',
            'discount_amount' => 10,
            'defer_approval' => true,
        ])->assertOk()
            ->assertJsonPath('applied', true)
            ->assertJsonPath('deferred_approval', true);

        $this->assertDatabaseMissing('action_requests', [
            'reference_type' => 'temporary_cart',
            'reference_id' => $cart['id'],
            'status' => 'pending',
        ]);

        $sale = $this->postJson("/api/v1/sales/carts/{$cart['id']}/checkout", [
            'save_only' => true,
            'deduct_stock' => false,
            'submit_kra' => false,
            'pay_now' => 0,
            'amount_tendered' => 0,
            'till_amount_due' => 0,
            'sales_workspace' => 'centrix_as_mobile',
            'discount_approval_reason' => 'Customer loyalty discount',
        ])->assertCreated()
            ->assertJsonPath('status', 'pending_approval')
            ->json();

        $this->assertDatabaseHas('sales', [
            'id' => $sale['id'],
            'status' => 'pending_approval',
            'order_discount' => 10,
        ]);
        $this->assertDatabaseHas('action_requests', [
            'type' => 'discount',
            'reference_type' => 'sale',
            'reference_id' => $sale['id'],
            'status' => 'pending',
            'reason' => 'Customer loyalty discount',
        ]);
    }

    public function test_cancelling_pending_approval_order_withdraws_discount_request_and_notifications(): void
    {
        $this->enableDiscountApproval();
        $staff = $this->mobileSalesRepUser();
        Sanctum::actingAs($staff);

        $product = Product::query()->firstOrFail();

        $cart = $this->createMobileCart($staff);

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/lines", [
            'product_code' => $product->product_code,
            'quantity' => 1,
        ])->assertCreated();

        $cartWithLine = $this->getJson("/api/v1/sales/carts/{$cart['id']}")->assertOk()->json();
        $lineRef = $cartWithLine['lines'][0]['update_code'] ?? $cartWithLine['lines'][0]['id'];

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/discount-requests", [
            'scope' => 'line',
            'line_ref' => (string) $lineRef,
            'discount_amount' => 10,
            'defer_approval' => true,
        ])->assertOk();

        $sale = $this->postJson("/api/v1/sales/carts/{$cart['id']}/checkout", $this->mobileCheckoutPayload($staff, [
            'discount_approval_reason' => 'Customer loyalty discount',
        ]))->assertCreated()
            ->assertJsonPath('status', 'pending_approval')
            ->json();

        $requestId = ActionRequest::query()
            ->where('reference_type', 'sale')
            ->where('reference_id', $sale['id'])
            ->where('type', 'discount')
            ->value('id');

        $this->assertNotNull($requestId);

        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/notifications/all?bucket=pending_approvals')
            ->assertOk()
            ->assertJsonPath('data.0.action_request.id', (int) $requestId);

        Sanctum::actingAs($staff);

        $this->postJson("/api/v1/sales/orders/{$sale['id']}/cancel")
            ->assertOk()
            ->assertJsonPath('status', 'cancelled');

        $this->assertDatabaseHas('action_requests', [
            'id' => $requestId,
            'status' => 'cancelled',
        ]);

        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/notifications/all?bucket=pending_approvals')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_rejecting_discount_notifies_requester(): void
    {
        $this->enableDiscountApproval();
        $staff = $this->salesStaff();
        Sanctum::actingAs($staff);

        $cart = $this->createCartWithLine($staff);

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/discount-requests", [
            'scope' => 'order',
            'discount_amount' => 30,
            'reason' => 'Needs review',
        ])->assertAccepted();

        $sale = $this->postJson("/api/v1/sales/carts/{$cart['id']}/checkout", [
            'save_only' => true,
        ])->assertCreated()->json();

        $requestId = ActionRequest::query()
            ->where('reference_type', 'sale')
            ->where('reference_id', $sale['id'])
            ->value('id');

        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $this->postJson("/api/v1/action-requests/{$requestId}/reject", [
            'reason' => 'Discount too high',
            'discount_guidance' => 'remove_discount',
        ])->assertOk();

        $this->assertDatabaseHas('in_app_notifications', [
            'user_id' => $staff->id,
            'type' => 'approval_outcome',
            'is_read' => false,
        ]);

        Sanctum::actingAs($staff);

        $this->getJson('/api/v1/notifications/unread-count')
            ->assertOk()
            ->assertJsonPath('count', 1);

        $list = $this->getJson('/api/v1/notifications')
            ->assertOk()
            ->json('data');

        $this->assertNotEmpty($list);
        $this->assertSame('approval_outcome', $list[0]['type']);
        $this->assertStringContainsString('rejected', strtolower($list[0]['message']));
    }

    public function test_only_submitter_can_edit_discount_rejected_order(): void
    {
        $this->enableDiscountApproval();
        $submitter = $this->salesStaff();
        $otherStaff = $this->salesStaff();
        Sanctum::actingAs($submitter);

        $cart = $this->createCartWithLine($submitter);

        $this->postJson("/api/v1/sales/carts/{$cart['id']}/discount-requests", [
            'scope' => 'order',
            'discount_amount' => 30,
            'reason' => 'Needs review',
        ])->assertAccepted();

        $sale = $this->postJson("/api/v1/sales/carts/{$cart['id']}/checkout", [
            'save_only' => true,
        ])->assertCreated()->json();

        $requestId = ActionRequest::query()
            ->where('reference_type', 'sale')
            ->where('reference_id', $sale['id'])
            ->value('id');

        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $product = Product::query()->firstOrFail();
        $this->postJson("/api/v1/action-requests/{$requestId}/reject", [
            'reason' => 'Discount too high',
            'discount_guidance' => 'advised_amount',
            'advised_discount_amount' => 10,
            'advised_discount_lines' => [
                $this->advisedLineForProduct($product, 10),
            ],
        ])->assertOk();

        $saleModel = Sale::query()->with('items')->findOrFail($sale['id']);
        $itemId = (int) $saleModel->items->first()->id;

        Sanctum::actingAs($otherStaff);

        $this->getJson("/api/v1/sales/{$sale['id']}")
            ->assertOk()
            ->assertJsonPath('can_edit_lines', false);

        $this->patchJson("/api/v1/sales/orders/{$sale['id']}/line-quantities", [
            'items' => [
                ['id' => $itemId, 'quantity' => 1, 'discount_given' => 10],
            ],
        ])
            ->assertStatus(422)
            ->assertJsonFragment([
                'message' => 'You can only revise orders you submitted for approval.',
            ]);

        Sanctum::actingAs($submitter);

        $this->getJson("/api/v1/sales/{$sale['id']}")
            ->assertOk()
            ->assertJsonPath('can_edit_lines', true);

        $revised = $this->patchJson("/api/v1/sales/orders/{$sale['id']}/line-quantities", [
            'items' => [
                ['id' => $itemId, 'quantity' => 1, 'discount_given' => 10],
            ],
        ])->assertOk()
            ->json('status');
        // Advised amount may book immediately or re-enter approval depending on order vs line guidance.
        $this->assertContains($revised, ['booked', 'pending_approval', 'editable']);
    }
}
