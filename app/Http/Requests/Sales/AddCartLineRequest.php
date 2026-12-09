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
            'price_adjustment_multiplier' => 'nullable|numeric|between:0.8,1.2',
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
        ];
    }
}
