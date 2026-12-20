<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\LpoMstController;
use App\Http\Middleware\EnsureOrganizationLicenseActive;
use App\Models\LpoMst;
use App\Models\Organization;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Kra\SalesVatCalculator;
use Laravel\Sanctum\Sanctum;
use Illuminate\Support\Facades\DB;
use ReflectionMethod;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class LpoMstStoreFullTest extends TestCase
{
    use RefreshesErpDatabase;

    public function test_store_full_sets_organization_id_and_lpo_seq(): void
    {
        $this->withoutMiddleware([EnsureOrganizationLicenseActive::class]);
        $this->seedLpoStatuses();

        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $supplier = Supplier::where('supplier_code', 'SUP-001')->firstOrFail();
        $product = Product::firstOrFail();

        $response = $this->postJson('/api/v1/lpo-mst/full', [
            'supplier_id' => $supplier->id,
            'lines' => [
                [
                    'product_code' => $product->product_code,
                    'ordered_qty' => 2,
                    'cost_price' => 100,
                    'uom' => 'kg',
                ],
            ],
        ]);

        $response->assertCreated();
        $lpoNo = (int) $response->json('lpo_no');
        $this->assertGreaterThan(0, $lpoNo);

        $lpo = LpoMst::query()->findOrFail($lpoNo);
        $this->assertSame((int) $admin->organization_id, (int) $lpo->organization_id);
        $this->assertGreaterThan(0, (int) $lpo->lpo_seq);
        $this->assertSame($supplier->id, (int) $lpo->supplier_id);
    }

    public function test_lpo_totals_treat_cost_as_vat_inclusive(): void
    {
        $product = Product::with('vat')->firstOrFail();
        $organizationId = User::where('username', 'admin')->value('organization_id');
        $organization = Organization::query()->findOrFail($organizationId);
        $controller = app(LpoMstController::class);
        $method = new ReflectionMethod(LpoMstController::class, 'computeTotals');
        $method->setAccessible(true);

        $totals = $method->invoke($controller, [
            [
                'product_code' => $product->product_code,
                'ordered_qty' => 2,
                'cost_price' => 116,
            ],
        ], $organization, true);

        $gross = 232.0;
        $rate = SalesVatCalculator::vatRateFromProduct($product);
        $expectedVat = SalesVatCalculator::vatFromInclusiveGross($gross, $rate);

        $this->assertEqualsWithDelta($gross, $totals['total'], 0.01);
        $this->assertEqualsWithDelta($expectedVat, $totals['vat'], 0.01);
        $this->assertEqualsWithDelta($gross - $expectedVat, $totals['subtotal'], 0.01);
        // Must not be exclusive+VAT (old bug: 232 * 1.16).
        if ($rate > 0) {
            $this->assertLessThan($gross * (1 + $rate / 100) - 0.5, $totals['total']);
        }
    }

    public function test_lpo_totals_add_vat_to_exclusive_cost(): void
    {
        $product = Product::with('vat')->firstOrFail();
        $organizationId = User::where('username', 'admin')->value('organization_id');
        $organization = Organization::query()->findOrFail($organizationId);
        $controller = app(LpoMstController::class);
        $method = new ReflectionMethod(LpoMstController::class, 'computeTotals');
        $method->setAccessible(true);

        $totals = $method->invoke($controller, [[
            'product_code' => $product->product_code,
            'ordered_qty' => 1,
            'cost_price' => 100,
        ]], $organization, false);

        $rate = SalesVatCalculator::vatRateFromProduct($product);
        $expectedVat = round(100 * $rate / 100, 2);
        $this->assertEqualsWithDelta(100, $totals['subtotal'], 0.01);
        $this->assertEqualsWithDelta($expectedVat, $totals['vat'], 0.01);
        $this->assertEqualsWithDelta(100 + $expectedVat, $totals['total'], 0.01);
    }

    public function test_lpo_totals_round_exclusive_vat_once_per_rate(): void
    {
        $product = Product::with('vat')->firstOrFail();
        $organizationId = User::where('username', 'admin')->value('organization_id');
        $organization = Organization::query()->findOrFail($organizationId);
        $controller = app(LpoMstController::class);
        $method = new ReflectionMethod(LpoMstController::class, 'computeTotals');
        $method->setAccessible(true);

        $totals = $method->invoke($controller, [
            [
                'product_code' => $product->product_code,
                'ordered_qty' => 1,
                'cost_price' => 0.04,
            ],
            [
                'product_code' => $product->product_code,
                'ordered_qty' => 1,
                'cost_price' => 0.04,
            ],
        ], $organization, false);

        $rate = SalesVatCalculator::vatRateFromProduct($product);
        $expectedVat = round(0.08 * $rate / 100, 2);
        $this->assertEqualsWithDelta(0.08, $totals['subtotal'], 0.001);
        $this->assertEqualsWithDelta($expectedVat, $totals['vat'], 0.001);
        $this->assertEqualsWithDelta(0.08 + $expectedVat, $totals['total'], 0.001);
    }

    public function test_store_full_uses_and_persists_the_organization_lpo_price_mode(): void
    {
        $this->withoutMiddleware([EnsureOrganizationLicenseActive::class]);
        $this->seedLpoStatuses();

        $admin = User::where('username', 'admin')->firstOrFail();
        $organization = Organization::query()->findOrFail($admin->organization_id);
        $settings = $organization->module_settings ?? [];
        $settings['procurement'] = array_merge(
            $settings['procurement'] ?? [],
            ['lpo_cost_price_includes_vat' => false],
        );
        $organization->module_settings = $settings;
        $organization->save();
        Sanctum::actingAs($admin);

        $supplier = Supplier::where('supplier_code', 'SUP-001')->firstOrFail();
        $product = Product::with('vat')->firstOrFail();
        $created = $this->postJson('/api/v1/lpo-mst/full', [
            'supplier_id' => $supplier->id,
            'lines' => [[
                'product_code' => $product->product_code,
                'ordered_qty' => 1,
                'cost_price' => 100,
            ]],
        ])->assertCreated()->json();

        $lpo = LpoMst::query()->findOrFail($created['lpo_no']);
        $expectedVat = 16.0;
        $this->assertFalse((bool) $lpo->cost_price_includes_vat);
        $this->assertEqualsWithDelta(100 + $expectedVat, (float) $lpo->net_amount, 0.01);
        $this->assertEqualsWithDelta($expectedVat, (float) $lpo->vat_amount, 0.01);
        $storedVatRate = DB::table('lpo_txn')->where('lpo_no', $lpo->lpo_no)->value('vat_rate');
        $this->assertEqualsWithDelta(16, (float) $storedVatRate, 0.0001);

        $lpo->forceFill([
            'total_amount' => 100,
            'net_amount' => 100,
            'vat_amount' => 0,
        ])->save();
        $summary = $this->getJson('/api/v1/lpo-mst/'.$lpo->lpo_no.'/summary')
            ->assertOk()
            ->json('lpo');

        $this->assertEqualsWithDelta(100, (float) $summary['subtotal'], 0.01);
        $this->assertEqualsWithDelta($expectedVat, (float) $summary['vat_amount'], 0.01);
        $this->assertEqualsWithDelta(100 + $expectedVat, (float) $summary['total_amount'], 0.01);
        $this->assertEqualsWithDelta(100 + $expectedVat, (float) $summary['net_amount'], 0.01);
        $this->assertEqualsWithDelta(100 + $expectedVat, (float) $summary['balance_due'], 0.01);
    }

    public function test_branch_limited_user_cannot_raise_lpo_for_another_branch(): void
    {
        $this->withoutMiddleware([EnsureOrganizationLicenseActive::class]);

        $admin = User::where('username', 'admin')->firstOrFail();
        $orgId = (int) $admin->organization_id;

        $otherBranch = \App\Models\Branch::query()->create([
            'organization_id' => $orgId,
            'branch_code' => 'LPO-BR',
            'branch_name' => 'LPO Branch',
            'branch_type' => 'retail',
            'is_active' => true,
        ]);

        $branchUser = User::create([
            'organization_id' => $orgId,
            'branch_id' => (int) $admin->branch_id,
            'role_id' => $admin->role_id,
            'username' => 'lpobranch',
            'email' => 'lpobranch@example.com',
            'password' => bcrypt('secret'),
            'full_name' => 'LPO Branch User',
            'is_admin' => 0,
            'access_scope' => 'branch',
            'is_active' => true,
        ]);

        $supplier = Supplier::where('supplier_code', 'SUP-001')->firstOrFail();
        $product = Product::firstOrFail();

        Sanctum::actingAs($branchUser);

        $this->postJson('/api/v1/lpo-mst/full', [
            'supplier_id' => $supplier->id,
            'branch_id' => $otherBranch->id,
            'lines' => [
                [
                    'product_code' => $product->product_code,
                    'ordered_qty' => 1,
                    'cost_price' => 100,
                ],
            ],
        ])->assertForbidden();
    }

    public function test_lpo_summary_exposes_the_order_branch(): void
    {
        $this->withoutMiddleware([EnsureOrganizationLicenseActive::class]);
        $this->seedLpoStatuses();

        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $supplier = Supplier::where('supplier_code', 'SUP-001')->firstOrFail();
        $product = Product::firstOrFail();
        $product->forceFill([
            'style_code' => 'LPO-DRESS',
            'size_label' => '22',
        ])->save();

        $created = $this->postJson('/api/v1/lpo-mst/full', [
            'supplier_id' => $supplier->id,
            'branch_id' => $admin->branch_id,
            'lines' => [
                [
                    'product_code' => $product->product_code,
                    'ordered_qty' => 1,
                    'cost_price' => 100,
                ],
            ],
        ])->assertCreated()->json();

        $summaryResponse = $this->getJson('/api/v1/lpo-mst/'.$created['lpo_no'].'/summary')
            ->assertOk()
            ->json();
        $summary = $summaryResponse['lpo'];

        $this->assertSame((int) $admin->branch_id, (int) $summary['branch_id']);
        $this->assertNotEmpty($summary['branch_name']);
        $this->assertSame('LPO-DRESS', $summaryResponse['lines'][0]['style_code']);
        $this->assertSame('22', $summaryResponse['lines'][0]['size_label']);
    }

    public function test_lpo_pdf_endpoint_returns_a_pdf_document(): void
    {
        $this->withoutMiddleware([EnsureOrganizationLicenseActive::class]);
        $this->seedLpoStatuses();

        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);
        $supplier = Supplier::where('supplier_code', 'SUP-001')->firstOrFail();
        $product = Product::firstOrFail();

        $created = $this->postJson('/api/v1/lpo-mst/full', [
            'supplier_id' => $supplier->id,
            'branch_id' => $admin->branch_id,
            'lines' => [
                [
                    'product_code' => $product->product_code,
                    'ordered_qty' => 1,
                    'cost_price' => 100,
                ],
            ],
        ])->assertCreated()->json();

        $response = $this->get('/api/v1/lpo-mst/'.$created['lpo_no'].'/pdf');
        $response->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
    }

    public function test_admin_can_delete_sent_or_received_lpo_status(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $service = app(\App\Services\LpoModuleService::class);

        $this->assertTrue($service->canDeleteLpo($admin, 0));
        $this->assertTrue($service->canDeleteLpo($admin, 3));
        $this->assertTrue($service->canDeleteLpo($admin, 5));
        $this->assertTrue($service->canDeleteLpo($admin, 6));
    }

    public function test_non_admin_cannot_delete_sent_or_received_lpo_status(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        $staff = User::query()
            ->where('organization_id', $admin->organization_id)
            ->where('is_admin', 0)
            ->where('is_super_admin', 0)
            ->where('id', '!=', $admin->id)
            ->first();
        if (! $staff) {
            $this->markTestSkipped('No non-admin user in seed data.');
        }

        $service = app(\App\Services\LpoModuleService::class);
        $this->assertTrue($service->canDeleteLpo($staff, 0));
        $this->assertTrue($service->canDeleteLpo($staff, 2));
        $this->assertFalse($service->canDeleteLpo($staff, 3));
        $this->assertFalse($service->canDeleteLpo($staff, 5));
    }

    protected function seedLpoStatuses(): void
    {
        foreach (\App\Services\LpoModuleService::STATUS_LABELS as $code => $name) {
            DB::table('lpo_statuses')->updateOrInsert(
                ['status_code' => $code],
                ['status_name' => $name],
            );
        }
    }
}
