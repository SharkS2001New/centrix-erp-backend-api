<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerInvoicePayment;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\User;
use App\Services\Accounting\CustomerInvoiceService;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class CustomerBalanceDiscountTest extends TestCase
{
    use RefreshesErpDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($this->user);
    }

    public function test_discount_is_recorded_once_until_customer_balance_is_paid(): void
    {
        $customer = Customer::query()
            ->where('organization_id', $this->user->organization_id)
            ->whereNull('deleted_at')
            ->firstOrFail();
        $product = Product::query()->firstOrFail();
        $sale = Sale::create([
            'order_num' => random_int(700000, 900000),
            'branch_id' => $this->user->branch_id,
            'organization_id' => $this->user->organization_id,
            'channel' => 'backend',
            'cashier_id' => $this->user->id,
            'customer_num' => $customer->customer_num,
            'status' => 'completed',
            'completed_at' => now(),
            'total_vat' => 0,
            'order_total' => 1000,
            'payment_status' => 'unpaid',
            'amount_paid' => 0,
        ]);
        SaleItem::query()->create([
            'sale_id' => $sale->id,
            'line_no' => 1,
            'product_code' => $product->product_code,
            'quantity' => 1,
            'selling_price' => 1000,
            'amount' => 1000,
            'product_vat' => 0,
            'discount_given' => 0,
        ]);
        $invoice = app(CustomerInvoiceService::class)
            ->ensureForSale($sale->fresh(), $this->user);
        $this->assertNotNull($invoice);

        $paymentMethod = PaymentMethod::query()->firstOrFail();
        $payload = [
            'discount_amount' => 100,
            'amount_paid' => 400,
            'payment_method_id' => $paymentMethod->id,
        ];
        $this->postJson("/api/v1/customers/{$customer->customer_num}/discount", $payload)
            ->assertCreated()
            ->assertJsonPath('customer.discount_used_this_cycle', true);
        $this->assertEquals(500, (float) $customer->fresh()->current_balance);

        $this->assertTrue((bool) $customer->fresh()->discount_used_this_cycle);

        $this->postJson("/api/v1/customers/{$customer->customer_num}/discount", $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('discount_amount');

        CustomerInvoicePayment::query()
            ->where('customer_invoice_id', $invoice->id)
            ->update(['amount_paid' => 900]);
        app(CustomerInvoiceService::class)->refreshCustomerBalance(
            (int) $customer->organization_id,
            (int) $customer->customer_num,
        );
        $this->assertFalse((bool) $customer->fresh()->discount_used_this_cycle);
    }
}
