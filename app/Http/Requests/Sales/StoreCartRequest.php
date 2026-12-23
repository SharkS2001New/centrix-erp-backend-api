<?php

namespace App\Http\Requests\Sales;

use App\Services\Auth\UserAccessService;
use App\Support\TenantRouteRules;
use Illuminate\Foundation\Http\FormRequest;

class StoreCartRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $orgId = app(UserAccessService::class)->organizationId($this->user(), $this);

        return [
            'channel' => 'required|in:pos,mobile,backend,whatsapp',
            'order_source' => 'nullable|in:pos,mobile,backoffice,backend,whatsapp',
            'branch_id' => 'nullable|integer|exists:branches,id',
            'till_id' => 'nullable|integer|exists:tills,id',
            'float_session_id' => 'nullable|integer|min:1',
            'route_id' => TenantRouteRules::nullable($orgId),
            'lines' => 'sometimes|array|min:1',
            'lines.*.product_code' => 'required_with:lines|string|max:200',
            'lines.*.quantity' => 'required_with:lines|numeric|gt:0',
            'lines.*.serial_unit_id' => 'nullable|integer|min:1',
            'lines.*.unit_price' => 'nullable|numeric|min:0',
            'lines.*.display_unit_price' => 'nullable|numeric|min:0',
            'lines.*.price_adjustment_multiplier' => 'nullable|numeric|gt:0',
            'lines.*.uom' => 'nullable|string|max:64',
            'lines.*.product_vat' => 'nullable|numeric|min:0',
            'lines.*.discount_given' => 'nullable|numeric|min:0',
            'lines.*.on_wholesale_retail' => 'nullable|boolean',
            'lines.*.retail_measure_level' => 'nullable|in:full,middle',
            'lines.*.retail_quantity_unit' => 'nullable|in:small,middle,full',
            'lines.*.price_basis' => 'nullable|in:intermediary',
            'lines.*.amount' => 'nullable|numeric|min:0',
            'lines.*.mixture_group_id' => 'nullable|string|max:36',
            'lines.*.mixture_group_label' => 'nullable|string|max:500',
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
            'order_discount' => 'sometimes|numeric|min:0',
            // Outbox sync: create a dedicated TemporaryCart so till DELETE / next-order
            // wipe cannot empty the cart between PUT lines and checkout.
            'offline_sync' => 'nullable|boolean',
        ];
    }
}
