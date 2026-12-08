<?php

namespace App\Http\Requests\Inventory;

use App\Models\Branch;
use App\Models\LpoMst;
use App\Services\Auth\UserAccessService;
use App\Services\Erp\ErpContext;
use App\Services\Inventory\ProductBatchTracking;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Validator;

class StockReceiveRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $branchId = $this->input('branch_id');
        if ($branchId === null || $branchId === '' || (int) $branchId <= 0) {
            $branchId = $this->user()?->branch_id;
        }

        $stockLocation = $this->input('stock_location');
        if ($stockLocation === null || $stockLocation === '') {
            $stockLocation = $this->input('location');
        }

        $invoiceNumber = $this->input('invoice_number');
        if ($invoiceNumber === null || $invoiceNumber === '') {
            $invoiceNumber = $this->input('invoice_reference');
        }

        $this->merge(array_filter([
            'branch_id' => $branchId,
            'stock_location' => is_string($stockLocation) ? strtolower(trim($stockLocation)) : $stockLocation,
            'invoice_number' => $invoiceNumber,
        ], static fn ($value) => $value !== null && $value !== ''));
    }

    public function rules(): array
    {
        $rules = [
            'product_code' => 'required|string|exists:products,product_code',
            'branch_id' => 'required|integer|exists:branches,id',
            'units_received' => 'required|numeric|min:0.001',
            'stock_location' => 'nullable|in:shop,store',
            'cost_price' => 'nullable|numeric|min:0',
            'invoice_number' => 'nullable|string|max:45',
            'lpo_no' => 'nullable|integer',
            'lpo_txn_id' => 'nullable|integer',
            'pack_qty' => 'nullable|numeric|min:0',
            'serial_units' => 'nullable|array|max:5000',
            'serial_units.*.imei' => 'required_with:serial_units|string|max:32',
            'serial_units.*.imei_2' => 'nullable|string|max:32',
        ];

        if ($this->batchTrackingEnabled() && app(ProductBatchTracking::class)->requiredForRequest($this)) {
            $rules['batch_no'] = 'required|string|max:100';
            $rules['expiry_date'] = 'required|date';
        } elseif ($this->batchTrackingEnabled()) {
            $rules['batch_no'] = 'prohibited';
            $rules['expiry_date'] = 'prohibited';
        }

        return $rules;
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $user = $this->user();
            $branchId = (int) $this->input('branch_id');
            if ($user && $branchId > 0) {
                $access = app(UserAccessService::class);
                $orgId = (int) ($access->organizationId($user, $this) ?? 0);
                $limitedBranch = $access->branchId($user);

                if ($limitedBranch !== null && $limitedBranch !== $branchId) {
                    $validator->errors()->add(
                        'branch_id',
                        'You can only receive stock into your assigned branch.',
                    );
                } elseif (! $orgId || ! Branch::query()
                    ->whereKey($branchId)
                    ->where('organization_id', $orgId)
                    ->exists()) {
                    $validator->errors()->add('branch_id', 'The selected branch does not belong to this organization.');
                } else {
                    $lpoNo = (int) ($this->input('lpo_no') ?? 0);
                    if ($lpoNo > 0) {
                        $lpo = LpoMst::query()
                            ->where('lpo_no', $lpoNo)
                            ->where('organization_id', $orgId)
                            ->first();
                        if (! $lpo) {
                            $validator->errors()->add('lpo_no', 'This purchase order does not belong to your organization.');
                        } elseif ($lpo->branch_id !== null && (int) $lpo->branch_id !== $branchId) {
                            $validator->errors()->add(
                                'branch_id',
                                'Receive this purchase order into the branch that raised it.',
                            );
                        }
                    }
                }
            }

            if (! $this->batchTrackingEnabled()) {
                // Ignore client-supplied lot fields when the org flag is off.
                $this->merge([
                    'batch_no' => null,
                    'expiry_date' => null,
                ]);

                return;
            }

            $batch = trim((string) $this->input('batch_no', ''));
            $this->merge(['batch_no' => $batch !== '' ? $batch : null]);

            $expiry = $this->input('expiry_date');
            if ($expiry === '' || $expiry === null) {
                $this->merge(['expiry_date' => null]);
            }
        });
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

        return ($inventory['enable_receive_batch_tracking'] ?? false) === true
            || ($inventory['enable_receive_batch_tracking'] ?? false) === 1
            || ($inventory['enable_receive_batch_tracking'] ?? false) === '1';
    }
}
