<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureOrganizationLicenseActive;
use App\Models\Category;
use App\Models\Organization;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SubCategory;
use App\Models\User;
use App\Services\Cache\OrganizationCache;
use App\Services\Hospitality\HospitalityPosCatalogService;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class HospitalityPosTest extends TestCase
{
    use RefreshesErpDatabase;

    protected User $user;

    protected Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([EnsureOrganizationLicenseActive::class]);
        $this->user = User::where('username', 'admin')->firstOrFail();
        $this->org = Organization::query()->findOrFail($this->user->organization_id);
        $modules = $this->org->enabled_modules ?? [];
        $modules['hospitality'] = true;
        $modules['hospitality.bar_pos'] = true;
        $this->org->forceFill(['enabled_modules' => $modules])->save();
        Sanctum::actingAs($this->user);
    }

    /** Dedicated Drinks-menu SKU for Bar POS (demo catalogues may be food-only). */
    protected function barSellableProduct(?string $notCode = null): Product
    {
        $suffix = $notCode ? 'B' : 'A';
        $code = 'BARTEST'.$suffix;
        $name = 'Bar Test Drink '.$suffix;

        return $this->makeBarSellableProduct($code, $name);
    }

    protected function makeBarSellableProduct(string $code, string $name): Product
    {
        $existing = Product::query()
            ->where('organization_id', $this->org->id)
            ->where('product_code', $code)
            ->first();
        if ($existing) {
            return $existing;
        }

        $template = Product::query()
            ->where('organization_id', $this->org->id)
            ->orderBy('product_code')
            ->firstOrFail();

        $drinksCat = Category::query()->firstOrCreate(
            ['organization_id' => $this->org->id, 'category_name' => 'Drinks'],
        );
        $drinksSub = SubCategory::query()->firstOrCreate(
            [
                'organization_id' => $this->org->id,
                'category_id' => $drinksCat->id,
                'subcategory_name' => 'Bar',
            ],
        );

        $product = $template->replicate(['id', 'product_code', 'image_path', 'deleted_at', 'deleted_by']);
        $product->exists = false;
        $product->product_code = $code;
        $product->product_name = $name;
        $product->unit_price = 150;
        $product->subcategory_id = $drinksSub->id;
        $product->sell_on_bar = true;
        $product->sell_on_hotel = true;
        $product->sell_on_retail = false;
        $product->save();

        return $product->fresh();
    }

    public function test_catalog_prioritizes_last_four_digit_code_matches_over_name_matches(): void
    {
        $codeMatch = $this->makeBarSellableProduct('SEARCH1234', 'Zulu Code Match');
        $nameMatch = $this->makeBarSellableProduct('SEARCHNAME9', 'Alpha 1234 Name Match');
        OrganizationCache::forget(
            (int) $this->org->id,
            sprintf('hotel_pos.sold_qty:d%d', HospitalityPosCatalogService::POPULAR_DAYS_DEFAULT),
        );

        $items = $this->getJson('/api/v1/hospitality/pos/catalog?q=1234&per_page=100')
            ->assertOk()
            ->json('items');
        $codes = array_column($items, 'product_code');

        $this->assertLessThan(
            array_search($nameMatch->product_code, $codes, true),
            array_search($codeMatch->product_code, $codes, true),
        );
    }

    public function test_catalog_ranks_most_sold_products_first(): void
    {
        $low = $this->barSellableProduct();
        $high = $this->barSellableProduct($low->product_code);

        $template = Sale::query()->where('organization_id', $this->org->id)->first();
        if ($template) {
            $sale = $template->replicate([
                'order_num',
                'mpesa_transaction_code',
                'payment_reference',
                'pos_ticket_scope', // generated column — must not be written
                'is_legacy_import', // generated column — must not be written
                'loading_date', // generated column — must not be written
                'effective_sale_date',
            ]);
            $sale->order_num = 991001 + random_int(1, 9000);
            $sale->status = 'completed';
            $sale->payment_status = 'paid';
            $sale->amount_paid = 100;
            $sale->order_total = 100;
            $sale->archived = 0;
            $sale->completed_at = now();
            $sale->channel = 'pos';
            unset($sale->loading_date, $sale->is_legacy_import, $sale->pos_ticket_scope, $sale->effective_sale_date);
            $sale->save();
            $saleId = (int) $sale->id;
        } else {
            // No demo sale template — still exercise popularity ranking (do not skip).
            $sale = Sale::query()->create([
                'organization_id' => $this->org->id,
                'branch_id' => $this->user->branch_id,
                'cashier_id' => $this->user->id,
                'order_num' => 991001 + random_int(1, 9000),
                'channel' => 'pos',
                'status' => 'completed',
                'payment_status' => 'paid',
                'amount_paid' => 100,
                'order_total' => 100,
                'total_vat' => 0,
                'archived' => 0,
                'completed_at' => now(),
            ]);
            $saleId = (int) $sale->id;
        }

        SaleItem::query()->create([
            'sale_id' => $saleId,
            'product_code' => $high->product_code,
            'line_no' => 1,
            'quantity' => 50,
            'selling_price' => $high->unit_price,
            'discount_given' => 0,
            'product_vat' => 0,
            'amount' => 50 * (float) $high->unit_price,
        ]);
        SaleItem::query()->create([
            'sale_id' => $saleId,
            'product_code' => $low->product_code,
            'line_no' => 2,
            'quantity' => 1,
            'selling_price' => $low->unit_price,
            'discount_given' => 0,
            'product_vat' => 0,
            'amount' => (float) $low->unit_price,
        ]);

        OrganizationCache::forget(
            (int) $this->org->id,
            sprintf('hotel_pos.sold_qty:d%d', HospitalityPosCatalogService::POPULAR_DAYS_DEFAULT),
        );

        $items = $this->getJson('/api/v1/hospitality/pos/catalog?per_page=50')
            ->assertOk()
            ->json('items');

        $this->assertIsArray($items);
        $this->assertNotEmpty($items);
        $codes = array_column($items, 'product_code');
        $highPos = array_search($high->product_code, $codes, true);
        $lowPos = array_search($low->product_code, $codes, true);
        $this->assertNotFalse($highPos);
        $this->assertNotFalse($lowPos);
        $this->assertLessThan($lowPos, $highPos);
        $settings = $this->getJson('/api/v1/hospitality/pos/settings')->assertOk()->json();
        $this->assertSame(4, $settings['hotel_pos_grid_columns']);
        $this->assertTrue($settings['hotel_pos_collect_payment']);
        $this->assertSame(30, $settings['hotel_pos_catalog_limit']);

        $catalog = $this->getJson('/api/v1/hospitality/pos/catalog')->assertOk()->json();
        $this->assertLessThanOrEqual(30, count($catalog['items'] ?? []));
        $this->assertSame(5, $catalog['popular_days'] ?? null);
        $this->assertArrayHasKey('has_more', $catalog);

        if (! empty($catalog['has_more'])) {
            $page2 = $this->getJson('/api/v1/hospitality/pos/catalog?offset='.$catalog['next_offset'])
                ->assertOk()
                ->json();
            $this->assertNotEmpty($page2['items'] ?? []);
            $firstCodes = array_column($catalog['items'], 'product_code');
            $secondCodes = array_column($page2['items'], 'product_code');
            $this->assertEmpty(array_intersect($firstCodes, $secondCodes));
        }
    }

    public function test_settle_supports_split_cash_and_mpesa(): void
    {
        $product = $this->barSellableProduct();

        $opened = $this->postJson('/api/v1/hospitality/pos/checks', [
            'product_code' => $product->product_code,
        ])
            ->assertCreated()
            ->json('check');
        $checkId = (int) $opened['id'];

        $withLine = $this->postJson("/api/v1/hospitality/pos/checks/{$checkId}/lines", [
            'product_code' => $product->product_code,
            'qty' => 2,
        ])
            ->assertOk()
            ->json('check');

        $total = (float) $withLine['total'];
        $cashPart = round($total / 2, 2);
        $mpesaPart = round($total - $cashPart, 2);

        $settled = $this->postJson("/api/v1/hospitality/pos/checks/{$checkId}/settle", [
            'payments' => [
                ['method_code' => 'CASH', 'amount' => $cashPart],
                ['method_code' => 'MPESA', 'amount' => $mpesaPart, 'reference' => 'TESTCODE1'],
            ],
        ])
            ->assertOk()
            ->json('check');

        $this->assertSame('paid', $settled['status']);
        $this->assertSame($total, (float) $settled['amount_paid']);
    }

    public function test_offline_sync_cash_check_is_idempotent(): void
    {
        $product = $this->barSellableProduct();

        $reserved = $this->postJson('/api/v1/hospitality/pos/check-numbers/reserve', ['count' => 3])
            ->assertOk()
            ->json();
        $this->assertCount(3, $reserved['numbers'] ?? []);
        $checkNumber = (string) $reserved['numbers'][0];
        $uuid = 'hotel-offline-test-'.uniqid();

        $payload = [
            'client_check_uuid' => $uuid,
            'check_number' => $checkNumber,
            'offline_order' => true,
            'client_completed_at' => now()->toIso8601String(),
            'lines' => [
                ['product_code' => $product->product_code, 'qty' => 1],
            ],
            'payments' => [
                ['method_code' => 'CASH', 'amount' => round((float) $product->unit_price, 2)],
            ],
        ];

        $first = $this->postJson('/api/v1/hospitality/pos/checks/offline-sync', $payload)
            ->assertCreated()
            ->json('check');

        $this->assertSame('paid', $first['status']);
        $this->assertSame($checkNumber, (string) $first['check_number']);
        $this->assertSame($uuid, $first['client_check_uuid'] ?? null);

        $second = $this->postJson('/api/v1/hospitality/pos/checks/offline-sync', $payload)
            ->assertCreated()
            ->json('check');

        $this->assertSame((int) $first['id'], (int) $second['id']);
        $this->assertSame(1, \App\Models\HospitalityCheck::query()
            ->where('organization_id', $this->org->id)
            ->where('meta->pos_sync_id', $uuid)
            ->count());
    }

    public function test_offline_sync_settles_existing_source_check(): void
    {
        $product = $this->barSellableProduct();

        $opened = $this->postJson('/api/v1/hospitality/pos/checks', [
            'product_code' => $product->product_code,
        ])
            ->assertCreated()
            ->json('check');
        $checkId = (int) $opened['id'];

        $withLine = $this->postJson("/api/v1/hospitality/pos/checks/{$checkId}/lines", [
            'product_code' => $product->product_code,
            'qty' => 1,
        ])
            ->assertOk()
            ->json('check');

        $uuid = 'hotel-local-first-'.uniqid();
        $payload = [
            'client_check_uuid' => $uuid,
            'source_check_id' => $checkId,
            'check_number' => (string) $withLine['check_number'],
            'offline_order' => true,
            'client_completed_at' => now()->toIso8601String(),
            'payments' => [
                ['method_code' => 'CASH', 'amount' => round((float) $withLine['total'], 2)],
            ],
        ];

        $settled = $this->postJson('/api/v1/hospitality/pos/checks/offline-sync', $payload)
            ->assertCreated()
            ->json('check');

        $this->assertSame($checkId, (int) $settled['id']);
        $this->assertSame('paid', $settled['status']);
        $this->assertSame($uuid, $settled['client_check_uuid'] ?? null);

        $again = $this->postJson('/api/v1/hospitality/pos/checks/offline-sync', $payload)
            ->assertCreated()
            ->json('check');
        $this->assertSame($checkId, (int) $again['id']);
    }

    public function test_open_check_tap_add_hold_and_settle_cash(): void
    {
        $product = $this->barSellableProduct();

        $opened = $this->postJson('/api/v1/hospitality/pos/checks', [
            'product_code' => $product->product_code,
        ])
            ->assertCreated()
            ->json('check');

        $this->assertSame('open', $opened['status']);
        $checkId = (int) $opened['id'];

        $withLine = $this->postJson("/api/v1/hospitality/pos/checks/{$checkId}/lines", [
            'product_code' => $product->product_code,
            'qty' => 2,
        ])
            ->assertOk()
            ->json('check');

        $this->assertCount(1, $withLine['lines']);
        $this->assertSame(3.0, (float) $withLine['lines'][0]['qty']);
        $this->assertGreaterThan(0, (float) $withLine['total']);

        $held = $this->postJson("/api/v1/hospitality/pos/checks/{$checkId}/hold")
            ->assertOk()
            ->json('check');
        $this->assertSame('unpaid', $held['status']);

        $resumed = $this->postJson("/api/v1/hospitality/pos/checks/{$checkId}/resume")
            ->assertOk()
            ->json('check');
        $this->assertSame('open', $resumed['status']);

        $settled = $this->postJson("/api/v1/hospitality/pos/checks/{$checkId}/settle", [
            'method' => 'CASH',
        ])
            ->assertOk()
            ->json('check');

        $this->assertSame('paid', $settled['status']);
        $this->assertSame((float) $withLine['total'], (float) $settled['amount_paid']);
    }

    public function test_save_creates_unpaid_and_partial_payment_is_allowed(): void
    {
        $product = $this->barSellableProduct();

        $opened = $this->postJson('/api/v1/hospitality/pos/checks', [
            'product_code' => $product->product_code,
        ])
            ->assertCreated()
            ->json('check');
        $checkId = (int) $opened['id'];

        $withLine = $this->postJson("/api/v1/hospitality/pos/checks/{$checkId}/lines", [
            'product_code' => $product->product_code,
            'qty' => 2,
        ])
            ->assertOk()
            ->json('check');

        $saved = $this->postJson("/api/v1/hospitality/pos/checks/{$checkId}/save")
            ->assertOk()
            ->json('check');
        $this->assertSame('unpaid', $saved['status']);

        $total = (float) $withLine['total'];
        $part = round($total / 2, 2);

        $partial = $this->postJson("/api/v1/hospitality/pos/checks/{$checkId}/settle", [
            'payments' => [
                ['method_code' => 'CASH', 'amount' => $part],
            ],
        ])
            ->assertOk()
            ->json('check');

        $this->assertSame('partially_paid', $partial['status']);
        $this->assertSame($part, (float) $partial['amount_paid']);
        $this->assertGreaterThan(0, (float) $partial['balance_due']);

        $collectible = $this->getJson('/api/v1/hospitality/pos/checks/collectible')
            ->assertOk()
            ->json('checks');
        $this->assertTrue(collect($collectible)->contains(fn ($c) => (int) $c['id'] === $checkId));

        $paid = $this->postJson("/api/v1/hospitality/pos/checks/{$checkId}/settle", [
            'payments' => [
                ['method_code' => 'CASH', 'amount' => (float) $partial['balance_due']],
            ],
        ])
            ->assertOk()
            ->json('check');

        $this->assertSame('paid', $paid['status']);
        $this->assertSame($total, (float) $paid['amount_paid']);
    }

    public function test_hold_works_when_unpaid_save_workflow_is_disabled(): void
    {
        $settings = $this->org->module_settings ?? [];
        $hospitality = is_array($settings['hospitality'] ?? null) ? $settings['hospitality'] : [];
        $hospitality['payment_workflow'] = [
            'unpaid' => false,
            'partially_paid' => true,
            'paid' => true,
        ];
        $settings['hospitality'] = $hospitality;
        $this->org->forceFill(['module_settings' => $settings])->save();

        $product = $this->barSellableProduct();

        $opened = $this->postJson('/api/v1/hospitality/pos/checks', [
            'product_code' => $product->product_code,
        ])
            ->assertCreated()
            ->json('check');
        $checkId = (int) $opened['id'];

        $this->postJson("/api/v1/hospitality/pos/checks/{$checkId}/lines", [
            'product_code' => $product->product_code,
            'qty' => 1,
        ])->assertOk();

        $this->postJson("/api/v1/hospitality/pos/checks/{$checkId}/save")
            ->assertStatus(422);

        $held = $this->postJson("/api/v1/hospitality/pos/checks/{$checkId}/hold")
            ->assertOk()
            ->json('check');
        $this->assertSame('unpaid', $held['status']);

        $collectible = $this->getJson('/api/v1/hospitality/pos/checks/collectible')
            ->assertOk()
            ->json('checks');
        $this->assertTrue(collect($collectible)->contains(fn ($c) => (int) $c['id'] === $checkId));
    }

    public function test_settle_accepts_equity_like_retail_pos(): void
    {
        $product = $this->barSellableProduct();

        $opened = $this->postJson('/api/v1/hospitality/pos/checks', [
            'product_code' => $product->product_code,
        ])
            ->assertCreated()
            ->json('check');
        $checkId = (int) $opened['id'];

        $withLine = $this->postJson("/api/v1/hospitality/pos/checks/{$checkId}/lines", [
            'product_code' => $product->product_code,
            'qty' => 1,
        ])
            ->assertOk()
            ->json('check');

        $settled = $this->postJson("/api/v1/hospitality/pos/checks/{$checkId}/settle", [
            'payments' => [
                ['method_code' => 'EQUITY', 'amount' => (float) $withLine['total']],
            ],
        ])
            ->assertOk()
            ->json('check');

        $this->assertSame('paid', $settled['status']);
    }
}
