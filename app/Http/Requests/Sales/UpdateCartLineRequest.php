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
            'price_adjustment_multiplier' => 'sometimes|nullable|numeric|between:0.8,1.2',
            'amount' => 'sometimes|nullable|numeric|min:0',
            'uom' => 'sometimes|nullable|string|max:45',
            'on_wholesale_retail' => 'sometimes|boolean',
            'retail_measure_level' => 'sometimes|nullable|in:full,middle',
            'retail_quantity_unit' => 'sometimes|nullable|in:small,middle,full',
            'price_basis' => 'sometimes|nullable|in:intermediary',
            'product_vat' => 'sometimes|nullable|numeric|min:0',
            'discount_given' => 'sometimes|numeric|min:0',
            'update_no' => 'sometimes|integer|min:0',
        ];
    }
}
