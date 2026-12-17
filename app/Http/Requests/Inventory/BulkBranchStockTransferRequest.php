<?php

namespace App\Http\Requests\Inventory;

use Illuminate\Foundation\Http\FormRequest;

class BulkBranchStockTransferRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'from_branch_id' => 'required|integer|exists:branches,id',
            'to_branch_id' => 'required|integer|exists:branches,id|different:from_branch_id',
            'from_location' => 'required|in:shop,store',
            'to_location' => 'required|in:shop,store',
            'notes' => 'nullable|string|max:500',
            'items' => 'required|array|min:1|max:100',
            'items.*' => 'required|array',
            'items.*.product_code' => 'required|string|max:100|distinct',
            'items.*.quantity' => 'required|numeric|min:0.001',
        ];
    }
}
