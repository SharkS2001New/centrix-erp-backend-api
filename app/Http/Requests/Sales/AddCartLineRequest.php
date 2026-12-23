<?php

namespace App\Http\Requests\Sales;

use Illuminate\Foundation\Http\FormRequest;

class AddCartLineRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'product_code' => 'required|string|exists:products,product_code',
            'quantity' => 'required|numeric|min:0.001',
            'serial_unit_id' => 'nullable|integer|min:1',
            'unit_price' => 'nullable|numeric|min:0',
            'display_unit_price' => 'nullable|numeric|min:0',
            'price_adjustment_multiplier' => 'nullable|numeric|gt:0',
            // POS / Centrix AS Mobile send the priced till line total. Without this,
            // validated() strips amount and checkout rejects full tenders as underpaid.
            'amount' => 'nullable|numeric|min:0',
            'uom' => 'nullable|string|max:45',
            'on_wholesale_retail' => 'nullable|boolean',
            'retail_measure_level' => 'nullable|in:full,middle',
            'retail_quantity_unit' => 'nullable|in:small,middle,full',
            'price_basis' => 'nullable|in:intermediary',
            'product_vat' => 'nullable|numeric|min:0',
            'discount_given' => 'nullable|numeric|min:0',
            'service_laborer_employee_id' => 'nullable|integer|min:1',
            'service_laborer_id' => 'nullable|integer|min:1',
            'service_casuals' => 'sometimes|array|max:20',
            'service_casuals.*.service_laborer_id' => 'required|integer|min:1|distinct',
            'service_casuals.*.amount' => 'nullable|numeric|min:0.01',
            'service_components_used' => 'sometimes|array',
            'service_components_used.*.product_code' => 'required|string|max:200|distinct',
            'service_components_used.*.quantity' => 'required|numeric|min:0',
            'service_expenses' => 'sometimes|array|max:50',
            'service_expenses.*.description' => 'required|string|max:200',
            'service_expenses.*.amount' => 'required|numeric|gt:0|max:1000000000',
            'service_expenses.*.quantity' => 'nullable|numeric|gt:0|max:1000000000',
            'service_expenses.*.is_paid' => 'nullable|boolean',
            'service_expenses.*.supplier_id' => 'nullable|integer|min:1',
            'service_expenses.*.taken_by_casuals' => 'nullable|boolean',
            'service_expenses.*.taken_by_name' => 'nullable|string|max:120',
        ];
    }
}
