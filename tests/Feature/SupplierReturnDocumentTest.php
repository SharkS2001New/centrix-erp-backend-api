<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureOrganizationLicenseActive;
use App\Models\CurrentStock;
use App\Models\LpoMst;
use App\Models\LpoTxn;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Inventory\SerializedInventoryService;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class SupplierReturnDocumentTest extends TestCase
{
    use RefreshesErpDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([EnsureOrganizationLicenseActive::class]);
    }

    public function test_user_can_create_and_list_supplier_return_document(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $supplier = Supplier::where('supplier_code', 'SUP-001')->firstOrFail();
        $productCode = Product::first()->product_code;

        $response = $this->postJson('/api/v1/supplier-return-documents', [
            'supplier_id' => $supplier->id,
            'branch_id' => $admin->branch_id,
            'source_type' => 'manual',
            'reason_scope' => 'order',
            'return_reason' => 'Damaged packaging on delivery',
            'notes' => 'Damaged packaging on delivery',
            'lines' => [
                [
                    'product_code' => $productCode,
                    'quantity' => 2,
                    'package_type' => 'pieces',
                    'stock_location' => 'store',
                ],
            ],
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.status', 'pending_approval')
            ->assertJsonPath('data.supplier_id', $supplier->id)
            ->assertJsonPath('data.organization_id', $admin->organization_id)
            ->assertJsonPath('data.branch_id', $admin->branch_id)
            ->assertJsonPath('data.document_no', 'SR-0001');

        $this->getJson('/api/v1/supplier-return-documents?supplier_id='.$supplier->id)
            ->assertOk()
            ->assertJsonPath('current_page', 1)
            ->assertJsonFragment(['status' => 'pending_approval']);
    }

    public function test_admin_can_approve_return_and_deduct_stock(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $supplier = Supplier::where('supplier_code', 'SUP-001')->firstOrFail();
        $product = Product::firstOrFail();
        $productCode = $product->product_code;

        DB::table('current_stock')->updateOrInsert(
            ['product_code' => $productCode, 'branch_id' => $admin->branch_id],
            ['shop_quantity' => 0, 'store_quantity' => 20],
        );

        $docId = $this->postJson('/api/v1/supplier-return-documents', [
            'supplier_id' => $supplier->id,
            'branch_id' => $admin->branch_id,
            'source_type' => 'manual',
            'reason_scope' => 'order',
            'return_reason' => 'Supplier sent wrong batch',
            'lines' => [
                [
                    'product_code' => $productCode,
                    'quantity' => 5,
                    'package_type' => 'pieces',
                    'stock_location' => 'store',
                ],
            ],
        ])->assertCreated()->json('data.id');

        $this->postJson("/api/v1/supplier-return-documents/{$docId}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        $stock = CurrentStock::where('product_code', $productCode)
            ->where('branch_id', $admin->branch_id)
            ->first();

        $this->assertEquals(15, (float) $stock->store_quantity);

        $this->assertDatabaseHas('inventory_transactions', [
            'product_code' => $productCode,
            'transaction_type' => 'SUPPLIER_RETURN',
            'reference_type' => 'supplier_return_document',
            'reference_id' => $docId,
        ]);
    }

    public function test_imei_supplier_return_requires_exact_units_and_reverses_the_same_units(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $supplier = Supplier::where('supplier_code', 'SUP-001')->firstOrFail();
        $product = Product::where('manage_stock', true)->firstOrFail();
        $product->forceFill(['track_imei' => true, 'sell_by_amount' => false])->save();
        $organization = $admin->organization;
        $settings = $organization->module_settings ?? [];
        $settings['sales']['serialized_inventory_enabled'] = true;
        $organization->update(['module_settings' => $settings]);

        DB::table('current_stock')->updateOrInsert(
            ['product_code' => $product->product_code, 'branch_id' => $admin->branch_id],
            ['shop_quantity' => 2, 'store_quantity' => 0],
        );
        $units = app(SerializedInventoryService::class)->registerReceivedUnits(
            $product->fresh(),
            (int) $admin->branch_id,
            'shop',
            [
                ['imei' => '912345678901234', 'imei_2' => null],
                ['imei' => '912345678901235', 'imei_2' => null],
            ],
            (int) $admin->id,
            'stock_receipt',
        );
        $unitIds = $units->pluck('id')->map(static fn ($id): int => (int) $id)->all();

        $invalid = [
            'supplier_id' => $supplier->id,
            'branch_id' => $admin->branch_id,
            'source_type' => 'manual',
            'reason_scope' => 'order',
            'return_reason' => 'Damaged units returned to supplier',
            'lines' => [[
                'product_code' => $product->product_code,
                'quantity' => 2,
                'package_type' => 'pieces',
                'stock_location' => 'shop',
                'serial_unit_ids' => [$unitIds[0]],
            ]],
        ];
        $this->postJson('/api/v1/supplier-return-documents', $invalid)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['lines.0.serial_unit_ids']);

        $docId = $this->postJson('/api/v1/supplier-return-documents', [
            ...$invalid,
            'lines' => [[...$invalid['lines'][0], 'serial_unit_ids' => $unitIds]],
        ])->assertCreated()
            ->assertJsonPath('data.lines.0.serial_unit_ids', $unitIds)
            ->assertJsonPath('data.lines.0.serial_units.0.imei', '912345678901234')
            ->json('data.id');

        $this->assertSame(2.0, (float) DB::table('current_stock')
            ->where('product_code', $product->product_code)
            ->where('branch_id', $admin->branch_id)
            ->value('shop_quantity'));
        $this->assertDatabaseHas('serialized_inventory_units', [
            'id' => $unitIds[0],
            'status' => 'available',
        ]);

        $this->postJson("/api/v1/supplier-return-documents/{$docId}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');
        $this->assertSame(0.0, (float) DB::table('current_stock')
            ->where('product_code', $product->product_code)
            ->where('branch_id', $admin->branch_id)
            ->value('shop_quantity'));
        foreach ($unitIds as $unitId) {
            $this->assertDatabaseHas('serialized_inventory_units', [
                'id' => $unitId,
                'status' => 'returned_to_supplier',
            ]);
        }
        $this->assertDatabaseHas('serialized_inventory_movements', [
            'unit_id' => $unitIds[0],
            'movement_type' => 'supplier_return',
            'reference_type' => 'supplier_return_document',
            'reference_id' => $docId,
        ]);

        $this->postJson("/api/v1/supplier-return-documents/{$docId}/reject", [
            'rejection_reason' => 'Return cancelled by supplier',
        ])->assertOk()
            ->assertJsonPath('data.status', 'rejected');
        $this->assertSame(2.0, (float) DB::table('current_stock')
            ->where('product_code', $product->product_code)
            ->where('branch_id', $admin->branch_id)
            ->value('shop_quantity'));
        foreach ($unitIds as $unitId) {
            $this->assertDatabaseHas('serialized_inventory_units', [
                'id' => $unitId,
                'status' => 'available',
            ]);
        }
        $this->assertDatabaseHas('serialized_inventory_movements', [
            'unit_id' => $unitIds[0],
            'movement_type' => 'supplier_return_reversal',
            'reference_type' => 'supplier_return_document_reversal',
            'reference_id' => $docId,
        ]);
    }

    public function test_lpo_return_validates_against_received_quantity(): void
    {
        $admin = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $supplier = Supplier::where('supplier_code', 'SUP-001')->firstOrFail();
        $orgId = (int) $admin->organization_id;
        $nextSeq = (int) LpoMst::query()->where('organization_id', $orgId)->max('lpo_seq') + 1;
        DB::table('lpo_statuses')->updateOrInsert(
            ['status_code' => 4],
            ['status_name' => 'Received'],
        );
        $lpo = LpoMst::create([
            'organization_id' => $orgId,
            'lpo_seq' => $nextSeq,
            'supplier_id' => $supplier->id,
            'reference_number' => 'PO-RET-TEST',
            'total_amount' => 1000,
            'net_amount' => 1000,
            'created_by' => $admin->id,
            'created_at' => now(),
            'lpo_status_code' => 4,
        ]);

        LpoTxn::create([
            'lpo_no' => $lpo->lpo_no,
            'product_code' => Product::first()->product_code,
            'ordered_qty' => 10,
            'received_qty' => 10,
            'cost_price' => 100,
            'uom' => 'kg',
        ]);

        $this->postJson('/api/v1/supplier-return-documents', [
            'supplier_id' => $supplier->id,
            'branch_id' => $admin->branch_id,
            'source_type' => 'lpo',
            'lpo_no' => $lpo->lpo_no,
            'reason_scope' => 'order',
            'return_reason' => 'Quality issue on received goods',
            'lines' => [
                [
                    'product_code' => Product::first()->product_code,
                    'quantity' => 15,
                    'package_type' => 'pieces',
                    'stock_location' => 'store',
                ],
            ],
        ])->assertStatus(422);
    }
}
