<?php

namespace App\Http\Requests\Sales;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CheckoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $organizationId = (int) ($this->user()?->organization_id ?? 0);

        return [
            'order_num' => 'nullable|integer',
            'status' => 'nullable|in:draft,held,booked,pending,unpaid,processed,pending_payment,paid,delivered,completed,cancelled',
            'customer_num' => [
                'nullable',
                'integer',
                Rule::exists('customers', 'customer_num')->where(function ($query) use ($organizationId) {
                    $query->whereNull('deleted_at');
                    if ($organizationId > 0) {
                        $query->where('organization_id', $organizationId);
                    }
                }),
            ],
            'customer_name_override' => 'nullable|string|max:500',
            'customer_phone' => 'nullable|string|max:50',
            'customer_kra_pin' => 'nullable|string|max:45',
            'float_session_id' => 'nullable|integer',
            'sales_workspace' => 'nullable|in:pos,backoffice,centrix_as_mobile',
            'payment_method_code' => 'nullable|string|max:45',
            'is_credit_sale' => 'nullable|boolean',
            'allow_partial_payment' => 'nullable|boolean',
            // Empty / omitted is valid for unpaid credit / save-only checkouts.
            'payment_splits' => 'nullable|array',
            'payment_splits.*.method_code' => 'required|string|max:45',
            'payment_splits.*.amount' => 'required|numeric|min:0.01',
            'payment_splits.*.reference_number' => 'nullable|string|max:120',
            'payment_reference' => 'nullable|string|max:120',
            'payment_date' => 'nullable|date',
            'total_vat' => 'nullable|numeric|min:0',
            'deduct_stock' => 'nullable|boolean',
            'save_only' => 'nullable|boolean',
            'save_as_pending_order' => 'nullable|boolean',
            'complete_existing_order' => 'nullable|boolean',
            'delivery_order' => 'nullable|boolean',
            'submit_kra' => 'nullable|boolean',
            'offline_order' => 'nullable|boolean',
            'client_sale_uuid' => 'nullable|string|max:64',
            // Offline outbox: replay lines if the sticky till cart was wiped before checkout.
            'lines' => 'nullable|array',
            'lines.*.product_code' => 'required_with:lines|string|max:200',
            'lines.*.quantity' => 'required_with:lines|numeric|gt:0',
            'lines.*.serial_unit_id' => 'nullable|integer|min:1',
            'lines.*.unit_price' => 'nullable|numeric|min:0',
            'lines.*.display_unit_price' => 'nullable|numeric|min:0',
            'lines.*.uom' => 'nullable|string|max:64',
            'lines.*.product_vat' => 'nullable|numeric|min:0',
            'lines.*.discount_given' => 'nullable|numeric|min:0',
            'lines.*.on_wholesale_retail' => 'nullable|boolean',
            'lines.*.retail_measure_level' => 'nullable|in:full,middle',
            'lines.*.retail_quantity_unit' => 'nullable|in:small,middle,full',
            'lines.*.price_basis' => 'nullable|in:intermediary',
            'lines.*.amount' => 'nullable|numeric|min:0',
            'lines.*.service_laborer_employee_id' => 'nullable|integer|min:1',
            'lines.*.service_laborer_id' => 'nullable|integer|min:1',
            'lines.*.service_casuals' => 'sometimes|array|max:20',
            'lines.*.service_casuals.*.service_laborer_id' => 'required|integer|min:1',
            'lines.*.service_casuals.*.amount' => 'nullable|numeric|min:0.01',
            'lines.*.service_components_used' => 'sometimes|array',
            'lines.*.service_components_used.*.product_code' => 'required|string|max:200|distinct',
            'lines.*.service_components_used.*.quantity' => 'required|numeric|min:0',
            'lines.*.service_expenses' => 'sometimes|array|max:50',
            'lines.*.service_expenses.*.description' => 'required|string|max:200',
            'lines.*.service_expenses.*.amount' => 'required|numeric|gt:0|max:1000000000',
            'lines.*.service_expenses.*.quantity' => 'nullable|numeric|gt:0|max:1000000000',
            'lines.*.service_expenses.*.is_paid' => 'nullable|boolean',
            'lines.*.service_expenses.*.supplier_id' => 'nullable|integer|min:1',
            'lines.*.service_expenses.*.taken_by_casuals' => 'nullable|boolean',
            'lines.*.service_expenses.*.taken_by_name' => 'nullable|string|max:120',
            'order_discount' => 'nullable|numeric|min:0',
            'content_revision' => 'nullable|integer|min:1',
            'pos_device_id' => 'nullable|string|max:120',
            'device_identifier' => 'nullable|string|max:120',
            'pos_order_num' => 'nullable|integer|min:1',
            'pos_order_date' => 'nullable|date',
            'client_completed_at' => 'nullable|date',
            'checkout_latitude' => 'nullable|numeric|between:-90,90',
            'checkout_longitude' => 'nullable|numeric|between:-180,180',
            'discount_approval_reason' => 'nullable|string|max:500',
            'pay_now' => 'nullable|numeric|min:0',
            'order_change' => 'nullable|numeric|min:0',
            'amount_tendered' => 'nullable|numeric|min:0',
            'till_amount_due' => 'nullable|numeric|min:0',
            'payment_adjustments' => 'nullable|array',
            'payment_adjustments.*.method_code' => 'required|string|max:45',
            'payment_adjustments.*.amount' => 'required|numeric|min:0.01',
            'payment_adjustments.*.adjustment_type' => 'required|in:return,topup',
            'payment_adjustments.*.reference_number' => 'nullable|string|max:120',
        ];
    }
}
