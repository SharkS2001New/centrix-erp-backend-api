<?php

namespace App\Services\Sales;

use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\ServiceMaterialTake;
use App\Models\Supplier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ServiceMaterialDebtService
{
    public function syncForSale(Sale $sale): void
    {
        if (! Schema::hasTable('service_material_takes')) {
            return;
        }

        $sale->loadMissing('customer');
        $customerName = $sale->customerDisplayName();
        $takenOn = $sale->created_at?->toDateString() ?? now()->toDateString();
        $items = SaleItem::query()->where('sale_id', $sale->id)->orderBy('line_no')->get();
        $keptIds = [];

        foreach ($items as $item) {
            $entries = is_array($item->service_expenses) ? $item->service_expenses : [];
            foreach ($entries as $index => $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                $supplierId = isset($entry['supplier_id']) ? (int) $entry['supplier_id'] : 0;
                $isPaid = array_key_exists('is_paid', $entry)
                    ? (bool) $entry['is_paid']
                    : true;
                if ($isPaid && $supplierId <= 0) {
                    continue;
                }

                $take = ServiceMaterialTake::query()->updateOrCreate(
                    [
                        'sale_id' => $sale->id,
                        'sale_item_id' => $item->id,
                        'item_name' => trim((string) ($entry['description'] ?? '')),
                        'line_no' => ((int) $item->line_no * 100) + $index,
                    ],
                    [
                        'organization_id' => (int) $sale->organization_id,
                        'branch_id' => $sale->branch_id !== null ? (int) $sale->branch_id : null,
                        'service_name' => trim((string) ($item->product_name ?: 'Service')),
                        'customer_name' => $customerName,
                        'quantity' => round((float) ($entry['quantity'] ?? 1), 4),
                        'amount' => round((float) ($entry['amount'] ?? 0), 2),
                        'is_paid' => $isPaid,
                        'paid_amount' => $isPaid ? round((float) ($entry['amount'] ?? 0), 2) : 0,
                        'supplier_id' => $supplierId > 0 ? $supplierId : null,
                        'taken_by_casuals' => (bool) ($entry['taken_by_casuals'] ?? false),
                        'taken_by_name' => isset($entry['taken_by_name'])
                            ? (trim((string) $entry['taken_by_name']) ?: null)
                            : null,
                        'taken_on' => $takenOn,
                    ],
                );
                $keptIds[] = (int) $take->id;
            }
        }

        ServiceMaterialTake::query()
            ->where('sale_id', $sale->id)
            ->when($keptIds !== [], fn ($query) => $query->whereNotIn('id', $keptIds))
            ->delete();
    }

    public function cancelForSale(Sale $sale): void
    {
        if (! Schema::hasTable('service_material_takes')) {
            return;
        }

        ServiceMaterialTake::query()->where('sale_id', $sale->id)->delete();
    }

    /**
     * @param  list<int>  $supplierIds
     * @return array<int, float>
     */
    public function unpaidBySupplier(array $supplierIds, int $organizationId): array
    {
        if ($supplierIds === [] || ! Schema::hasTable('service_material_takes')) {
            return [];
        }

        return ServiceMaterialTake::query()
            ->where('organization_id', $organizationId)
            ->whereIn('supplier_id', $supplierIds)
            ->where('is_paid', false)
            ->whereNotNull('supplier_id')
            ->groupBy('supplier_id')
            ->selectRaw('supplier_id, SUM(GREATEST(amount - paid_amount, 0)) as unpaid_total')
            ->pluck('unpaid_total', 'supplier_id')
            ->map(fn ($amount) => round((float) $amount, 2))
            ->all();
    }

    public function applySupplierPayment(int $organizationId, int $supplierId, float $amount): void
    {
        if ($amount <= 0 || ! Schema::hasTable('service_material_takes')) {
            return;
        }

        $remaining = round($amount, 2);
        $takes = ServiceMaterialTake::query()
            ->where('organization_id', $organizationId)
            ->where('supplier_id', $supplierId)
            ->where('is_paid', false)
            ->orderBy('taken_on')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($takes as $take) {
            if ($remaining <= 0) {
                break;
            }
            $due = round((float) $take->amount - (float) $take->paid_amount, 2);
            if ($due <= 0) {
                $take->is_paid = true;
                $take->paid_amount = $take->amount;
                $take->save();
                continue;
            }
            $applied = min($due, $remaining);
            $take->paid_amount = round((float) $take->paid_amount + $applied, 2);
            $take->is_paid = $take->paid_amount + 0.001 >= (float) $take->amount;
            $take->save();
            $remaining = round($remaining - $applied, 2);
        }
    }

    /**
     * @return array{suppliers: list<array<string, mixed>>, overall_total: float, item_count: int, quantity_total: float}
     */
    public function unpaidReport(int $organizationId, ?int $branchId): array
    {
        if (! Schema::hasTable('service_material_takes')) {
            return [
                'suppliers' => [],
                'overall_total' => 0.0,
                'item_count' => 0,
                'quantity_total' => 0.0,
            ];
        }

        $takes = ServiceMaterialTake::query()
            ->where('organization_id', $organizationId)
            ->where('is_paid', false)
            ->whereNotNull('supplier_id')
            ->when($branchId, fn ($query) => $query->where('branch_id', $branchId))
            ->orderBy('supplier_id')
            ->orderBy('taken_on')
            ->orderBy('id')
            ->get();

        $supplierNames = Supplier::query()
            ->whereIn('id', $takes->pluck('supplier_id')->unique()->filter()->all() ?: [0])
            ->pluck('supplier_name', 'id');

        $groups = [];
        $overall = 0.0;
        $quantityTotal = 0.0;
        foreach ($takes as $take) {
            $due = round((float) $take->amount - (float) $take->paid_amount, 2);
            if ($due <= 0) {
                continue;
            }
            $supplierId = (int) $take->supplier_id;
            if (! isset($groups[$supplierId])) {
                $groups[$supplierId] = [
                    'supplier_id' => $supplierId,
                    'supplier_name' => (string) ($supplierNames[$supplierId] ?? 'Supplier'),
                    'total' => 0.0,
                    'quantity_total' => 0.0,
                    'items' => [],
                ];
            }
            $groups[$supplierId]['items'][] = [
                'id' => (int) $take->id,
                'taken_on' => $take->taken_on?->toDateString(),
                'service_name' => $take->service_name,
                'customer_name' => $take->customer_name,
                'item_name' => $take->item_name,
                'quantity' => round((float) $take->quantity, 4),
                'amount' => $due,
                'taken_by' => $take->taken_by_casuals
                    ? 'Taken by casuals'
                    : ($take->taken_by_name ?: '—'),
                'sale_id' => (int) $take->sale_id,
            ];
            $groups[$supplierId]['total'] = round($groups[$supplierId]['total'] + $due, 2);
            $groups[$supplierId]['quantity_total'] = round(
                $groups[$supplierId]['quantity_total'] + (float) $take->quantity,
                4,
            );
            $overall = round($overall + $due, 2);
            $quantityTotal = round($quantityTotal + (float) $take->quantity, 4);
        }

        return [
            'suppliers' => array_values($groups),
            'overall_total' => $overall,
            'item_count' => $takes->count(),
            'quantity_total' => $quantityTotal,
        ];
    }
}
