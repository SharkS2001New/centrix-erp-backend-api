<?php

namespace Tests\Unit;

use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\User;
use App\Services\Erp\CapabilityGate;
use App\Services\Sales\SameDayCustomerOrderService;
use Tests\TestCase;

class SameDayCustomerOrderServiceTest extends TestCase
{
    public function test_prior_sale_checkout_lines_keep_optional_mixture_and_device_fields_safe(): void
    {
        $item = new SaleItem([
            'product_code' => 'STANDARD',
            'quantity' => 1,
            'uom' => 'each',
            'selling_price' => 10,
            'amount' => 10,
            'on_wholesale_retail' => 0,
        ]);
        $sale = new Sale;
        $sale->setRelation('items', collect([$item]));

        $line = app(SameDayCustomerOrderService::class)
            ->priorItemsAsCheckoutLines($sale)
            ->sole();

        $this->assertNull($line->mixture_group_id);
        $this->assertNull($line->mixture_group_label);
        $this->assertNull($line->serial_unit_id);
        $this->assertNull($line->retail_measure_level);
        $this->assertNull($line->service_laborer_employee_id);
        $this->assertNull($line->service_laborer_id);
        $this->assertNull($line->service_laborer_name);
        $this->assertNull($line->service_components_used);
        $this->assertNull($line->service_expenses);
    }

    public function test_prior_sale_checkout_lines_preserve_optional_service_fields(): void
    {
        $item = new SaleItem([
            'product_code' => 'SERVICE',
            'quantity' => 1,
            'uom' => 'each',
            'selling_price' => 100,
            'amount' => 100,
            'service_laborer_employee_id' => 24,
            'service_laborer_id' => 35,
            'service_laborer_name' => 'James',
            'service_components_used' => [
                ['product_code' => 'SHAMPOO', 'quantity' => 1],
            ],
            'service_expenses' => [
                ['description' => 'Materials', 'amount' => 10],
            ],
        ]);
        $sale = new Sale;
        $sale->setRelation('items', collect([$item]));

        $line = app(SameDayCustomerOrderService::class)
            ->priorItemsAsCheckoutLines($sale)
            ->sole();

        $this->assertSame(24, $line->service_laborer_employee_id);
        $this->assertSame(35, $line->service_laborer_id);
        $this->assertSame('James', $line->service_laborer_name);
        $this->assertSame(
            [['product_code' => 'SHAMPOO', 'quantity' => 1]],
            $line->service_components_used,
        );
        $this->assertSame(
            [['description' => 'Materials', 'amount' => 10]],
            $line->service_expenses,
        );
    }

    public function test_prior_sale_checkout_lines_preserve_retail_measure_level(): void
    {
        $item = new SaleItem([
            'product_code' => 'RETAIL',
            'quantity' => 1,
            'uom' => 'pack',
            'selling_price' => 10,
            'amount' => 10,
            'on_wholesale_retail' => 1,
            'retail_measure_level' => 'middle',
        ]);
        $sale = new Sale;
        $sale->setRelation('items', collect([$item]));

        $line = app(SameDayCustomerOrderService::class)
            ->priorItemsAsCheckoutLines($sale)
            ->sole();

        $this->assertSame('middle', $line->retail_measure_level);
    }

    public function test_enabled_defaults_off(): void
    {
        $service = new SameDayCustomerOrderService;
        $this->assertFalse($service->enabled([]));
        $this->assertFalse($service->enabled(['append_same_day_customer_orders' => false]));
        $this->assertTrue($service->enabled(['append_same_day_customer_orders' => true]));
    }

    public function test_resolve_append_target_ignores_pos_and_backoffice(): void
    {
        $service = new SameDayCustomerOrderService;
        $user = new User;
        $user->organization_id = 1;
        $user->branch_id = 1;
        $gate = $this->createMock(CapabilityGate::class);
        $settings = ['append_same_day_customer_orders' => true];

        $this->assertNull($service->resolveAppendTarget(
            $gate,
            $user,
            $settings,
            42,
            1,
            'pos',
            null,
            null,
        ));
        $this->assertNull($service->resolveAppendTarget(
            $gate,
            $user,
            $settings,
            42,
            1,
            'backend',
            null,
            null,
        ));
    }

    public function test_find_open_order_today_rejects_non_mobile_channel(): void
    {
        $service = new SameDayCustomerOrderService;
        $user = new User;
        $user->organization_id = 1;
        $user->branch_id = 1;

        $this->assertNull($service->findOpenOrderToday($user, 42, 1, 'pos'));
        $this->assertNull($service->findOpenOrderToday($user, 42, 1, 'backend'));
    }

    public function test_fold_checkout_lines_by_sku_sums_matching_wholesale_rows(): void
    {
        $service = new SameDayCustomerOrderService;
        $lines = collect([
            (object) [
                'product_code' => 'SUGAR',
                'quantity' => 10,
                'uom' => 'Bag',
                'unit_price' => 200,
                'display_unit_price' => 10000,
                'discount_given' => 0,
                'product_vat' => 160,
                'amount' => 10000,
                'on_wholesale_retail' => 0,
            ],
            (object) [
                'product_code' => 'SUGAR',
                'quantity' => 5,
                'uom' => 'Bag',
                'unit_price' => 200,
                'display_unit_price' => 10000,
                'discount_given' => 50,
                'product_vat' => 80,
                'amount' => 5000,
                'on_wholesale_retail' => 0,
            ],
            (object) [
                'product_code' => 'SUGAR',
                'quantity' => 2,
                'uom' => 'kg',
                'unit_price' => 50,
                'display_unit_price' => 50,
                'discount_given' => 0,
                'product_vat' => 16,
                'amount' => 100,
                'on_wholesale_retail' => 1,
            ],
            (object) [
                'product_code' => 'RICE',
                'quantity' => 1,
                'uom' => 'Bag',
                'unit_price' => 300,
                'display_unit_price' => 300,
                'discount_given' => 0,
                'product_vat' => 0,
                'amount' => 300,
                'on_wholesale_retail' => 0,
            ],
        ]);

        $folded = $service->foldCheckoutLinesBySku($lines);

        $this->assertCount(3, $folded);
        $wholesaleSugar = $folded->first(
            fn ($line) => $line->product_code === 'SUGAR' && (int) $line->on_wholesale_retail === 0,
        );
        $this->assertNotNull($wholesaleSugar);
        $this->assertSame(15.0, (float) $wholesaleSugar->quantity);
        $this->assertSame(15000.0, (float) $wholesaleSugar->amount);
        $this->assertSame(50.0, (float) $wholesaleSugar->discount_given);
        $this->assertSame(240.0, (float) $wholesaleSugar->product_vat);

        $retailSugar = $folded->first(
            fn ($line) => $line->product_code === 'SUGAR' && (int) $line->on_wholesale_retail === 1,
        );
        $this->assertNotNull($retailSugar);
        $this->assertSame(2.0, (float) $retailSugar->quantity);

        $rice = $folded->first(fn ($line) => $line->product_code === 'RICE');
        $this->assertNotNull($rice);
        $this->assertSame(1.0, (float) $rice->quantity);
    }

    public function test_checkout_folding_preserves_price_basis_and_mixtures(): void
    {
        $service = new SameDayCustomerOrderService;
        $item = new SaleItem([
            'product_code' => 'SUGAR',
            'quantity' => 1,
            'amount' => 60,
            'price_basis' => 'intermediary',
        ]);
        $sale = new Sale;
        $sale->setRelation('items', collect([$item]));
        $prior = $service->priorItemsAsCheckoutLines($sale)->sole();
        $this->assertSame('intermediary', $prior->price_basis);

        $folded = $service->foldCheckoutLinesBySku(collect([
            (object) ['product_code' => 'SUGAR', 'quantity' => 1, 'amount' => 100],
            $prior,
            (object) ['product_code' => 'SUGAR', 'quantity' => 2, 'amount' => 120, 'price_basis' => 'intermediary'],
            (object) ['product_code' => 'SUGAR', 'quantity' => 1, 'amount' => 30, 'price_basis' => 'intermediary', 'mixture_group_id' => 'MIX-1'],
        ]));
        $this->assertCount(3, $folded);
        $this->assertSame(180.0, $folded[1]->amount);
        $this->assertSame('intermediary', $folded[1]->price_basis);
        $this->assertSame('MIX-1', $folded[2]->mixture_group_id);
    }
}
