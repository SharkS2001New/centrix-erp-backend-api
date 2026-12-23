<?php

namespace App\Http\Requests\Sales;

use Illuminate\Foundation\Http\FormRequest;

class UpdateCartLineRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'product_code' => 'sometimes|string|max:200',
            'quantity' => 'sometimes|numeric|min:0.001',
            'serial_unit_id' => 'prohibited',
            'unit_price' => 'sometimes|numeric|min:0',
            'display_unit_price' => 'sometimes|nullable|numeric|min:0',
            'price_adjustment_multiplier' => 'sometimes|nullable|numeric|gt:0',
            'amount' => 'sometimes|nullable|numeric|min:0',
            'uom' => 'sometimes|nullable|string|max:45',
            'on_wholesale_retail' => 'sometimes|boolean',
            'retail_measure_level' => 'sometimes|nullable|in:full,middle',
            'retail_quantity_unit' => 'sometimes|nullable|in:small,middle,full',
            'price_basis' => 'sometimes|nullable|in:intermediary',
            'product_vat' => 'sometimes|nullable|numeric|min:0',
            'discount_given' => 'sometimes|numeric|min:0',
            'service_laborer_employee_id' => 'sometimes|nullable|integer|min:1',
            'service_laborer_id' => 'sometimes|nullable|integer|min:1',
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
            'update_no' => 'sometimes|integer|min:0',
        ];
    }
}
