<?php

namespace App\Http\Requests\Inventory;

use App\Services\Erp\ErpContext;
use App\Services\Inventory\ProductBatchTracking;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Schema;

class StockAdjustRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $batchNo = trim((string) $this->input('batch_no', ''));
        $expiryDate = $this->input('expiry_date');
        $this->merge([
            'batch_no' => $batchNo !== '' ? $batchNo : null,
            'expiry_date' => $expiryDate !== '' ? $expiryDate : null,
        ]);
    }

    public function rules(): array
    {
        $rules = [
            'branch_id' => 'required|integer|exists:branches,id',
            'product_code' => 'required|string|exists:products,product_code',
            'stock_location' => 'required|in:shop,store',
            'quantity_change' => 'required|numeric|not_in:0',
            'notes' => 'nullable|string|max:500',
            'serial_units' => 'sometimes|array|max:5000',
            'serial_units.*.imei' => 'required|string|max:32',
            'serial_units.*.imei_2' => 'nullable|string|max:32',
            'serial_unit_ids' => 'sometimes|array|max:5000',
            'serial_unit_ids.*' => 'required|integer|min:1|distinct',
            'serial_disposition' => 'nullable|in:lost,damaged',
            'batch_no' => 'prohibited',
            'expiry_date' => 'prohibited',
        ];

        if ($this->batchTrackingEnabled() && app(ProductBatchTracking::class)->requiredForRequest($this)) {
            $quantityChange = (float) $this->input('quantity_change', 0);
            if ($quantityChange >= 0) {
                $rules['batch_no'] = 'required|string|max:100';
                $rules['expiry_date'] = 'required|date_format:Y-m-d';
            } else {
                $rules['batch_no'] = 'nullable|string|max:100';
                $rules['expiry_date'] = 'nullable|date_format:Y-m-d';
            }
        }

        return $rules;
    }

    protected function batchTrackingEnabled(): bool
    {
        if (
            ! Schema::hasColumn('stock_receipts', 'batch_no')
            || ! Schema::hasColumn('stock_receipts', 'expiry_date')
        ) {
            return false;
        }

        $user = $this->user();
        if (! $user) {
            return false;
        }

        $gate = app(ErpContext::class)->gateForUser($user);
        $inventory = $gate->moduleSettings('inventory');

        return filter_var(
            $inventory['enable_receive_batch_tracking'] ?? false,
            FILTER_VALIDATE_BOOLEAN,
        );
    }
}
