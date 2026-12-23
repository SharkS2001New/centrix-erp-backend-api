<?php

namespace App\Http\Controllers\Api\V1\Operations;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\ServiceLaborer;
use App\Services\Auth\UserAccessService;
use App\Services\Erp\ErpContext;
use App\Services\Sales\ServiceCasualPayService;
use App\Services\Sales\ServiceMaterialDebtService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ServiceMaterialDebtController extends Controller
{
    public function __construct(
        private readonly ErpContext $erp,
        private readonly UserAccessService $access,
        private readonly ServiceMaterialDebtService $debts,
        private readonly ServiceCasualPayService $casualPay,
    ) {}

    public function unpaid(Request $request)
    {
        $this->ensureServiceSales($request);
        $organizationId = (int) $this->access->organizationId($request->user(), $request);
        $branchId = $this->optionalBranchId($request);

        return response()->json($this->debts->unpaidReport($organizationId, $branchId));
    }

    public function soldServices(Request $request)
    {
        $this->ensureServiceSales($request);
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'branch_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $organizationId = (int) $this->access->organizationId($request->user(), $request);
        $branchId = $this->requiredBranchId($request, $data['branch_id'] ?? null);

        $sales = Sale::query()
            ->with('customer')
            ->where('organization_id', $organizationId)
            ->where('branch_id', $branchId)
            ->whereDate('created_at', $data['date'])
            ->whereNull('cancelled_at')
            ->whereNotIn('status', ['cancelled', 'draft', 'held'])
            ->orderByDesc('id')
            ->get();

        $rows = [];
        foreach ($sales as $sale) {
            $items = SaleItem::query()
                ->where('sale_id', $sale->id)
                ->orderBy('line_no')
                ->get();
            foreach ($items as $item) {
                $assignments = $item->service_casual_assignments;
                if (is_string($assignments)) {
                    $assignments = json_decode($assignments, true);
                }
                $isService = (is_array($assignments) && $assignments !== [])
                    || (int) ($item->service_laborer_id ?? 0) > 0
                    || (is_array($item->service_expenses) && $item->service_expenses !== [])
                    || (is_array($item->service_components_used) && $item->service_components_used !== []);
                if (! $isService) {
                    $isService = \App\Models\Product::query()
                        ->where('organization_id', $organizationId)
                        ->where('product_code', $item->product_code)
                        ->where('is_service', true)
                        ->exists();
                }
                if (! $isService) {
                    continue;
                }
                $casuals = $this->soldServiceCasuals(
                    $item,
                    is_array($assignments) ? $assignments : [],
                    $organizationId,
                    $branchId,
                );
                $recorded = [];
                if (\Illuminate\Support\Facades\Schema::hasColumn('service_laborer_earnings', 'sale_item_id')) {
                    $recorded = \App\Models\ServiceLaborerEarning::query()
                        ->where('sale_item_id', $item->id)
                        ->whereNull('reversed_at')
                        ->pluck('service_laborer_id')
                        ->map(fn ($id) => (int) $id)
                        ->all();
                }
                $unitPrice = (float) ($item->selling_price ?? 0);
                if ($unitPrice <= 0 && (float) $item->quantity > 0) {
                    $unitPrice = (float) $item->amount / (float) $item->quantity;
                }
                $rows[] = [
                    'sale_id' => (int) $sale->id,
                    'sale_item_id' => (int) $item->id,
                    'order_num' => $sale->order_num,
                    'product_code' => (string) $item->product_code,
                    'service_name' => (string) ($item->product_name ?: 'Service'),
                    'customer_name' => $sale->customerDisplayName(),
                    'quantity' => (float) $item->quantity,
                    'unit_price' => round($unitPrice, 2),
                    'amount' => round((float) $item->amount, 2),
                    'casuals' => $casuals,
                    'recorded_laborer_ids' => $recorded,
                ];
            }
        }

        return response()->json(['data' => $rows]);
    }

    /**
     * @param  list<mixed>  $assignments
     * @return list<array{service_laborer_id: int, full_name: string, amount: float|null}>
     */
    private function soldServiceCasuals(
        SaleItem $item,
        array $assignments,
        int $organizationId,
        int $branchId,
    ): array {
        $casuals = [];
        foreach ($assignments as $assignment) {
            if (! is_array($assignment)) {
                continue;
            }
            $laborerId = (int) ($assignment['service_laborer_id'] ?? 0);
            if ($laborerId <= 0) {
                continue;
            }
            $casuals[] = [
                'service_laborer_id' => $laborerId,
                'full_name' => (string) ($assignment['full_name'] ?? ''),
                'amount' => isset($assignment['amount']) && $assignment['amount'] !== null && $assignment['amount'] !== ''
                    ? round((float) $assignment['amount'], 2)
                    : null,
            ];
        }
        if ($casuals === [] && (int) ($item->service_laborer_id ?? 0) > 0) {
            $casuals[] = [
                'service_laborer_id' => (int) $item->service_laborer_id,
                'full_name' => (string) ($item->service_laborer_name ?? ''),
                'amount' => null,
            ];
        }

        $missingNameIds = [];
        foreach ($casuals as $casual) {
            if (trim($casual['full_name']) === '') {
                $missingNameIds[] = $casual['service_laborer_id'];
            }
        }
        if ($missingNameIds !== []) {
            $names = ServiceLaborer::query()
                ->where('organization_id', $organizationId)
                ->whereIn('id', $missingNameIds)
                ->pluck('full_name', 'id');
            foreach ($casuals as $index => $casual) {
                if (trim($casual['full_name']) === '') {
                    $casuals[$index]['full_name'] = (string) ($names[$casual['service_laborer_id']] ?? 'Casual');
                }
            }
        }

        $needsAmount = false;
        foreach ($casuals as $casual) {
            if ($casual['amount'] === null) {
                $needsAmount = true;
                break;
            }
        }
        if (! $needsAmount || $casuals === []) {
            return $casuals;
        }

        $product = Product::query()
            ->where('organization_id', $organizationId)
            ->where('product_code', $item->product_code)
            ->first();
        if (! $product) {
            return $casuals;
        }

        $unitPrice = (float) ($item->selling_price ?? 0);
        if ($unitPrice <= 0 && (float) $item->quantity > 0) {
            $unitPrice = (float) $item->amount / (float) $item->quantity;
        }

        try {
            $resolved = $this->casualPay->resolveSaleAssignments(
                $product,
                $organizationId,
                $branchId,
                (float) $item->quantity,
                array_map(fn (array $casual): array => [
                    'service_laborer_id' => $casual['service_laborer_id'],
                    'amount' => $casual['amount'],
                ], $casuals),
                $unitPrice,
            );
        } catch (ValidationException) {
            return $casuals;
        }

        $quoted = [];
        foreach ($resolved as $row) {
            $quoted[(int) $row['service_laborer_id']] = $row;
        }
        foreach ($casuals as $index => $casual) {
            $match = $quoted[$casual['service_laborer_id']] ?? null;
            if (! is_array($match)) {
                continue;
            }
            if ($casuals[$index]['amount'] === null && isset($match['amount']) && $match['amount'] !== null) {
                $casuals[$index]['amount'] = round((float) $match['amount'], 2);
            }
            if (trim($casuals[$index]['full_name']) === '' && ! empty($match['full_name'])) {
                $casuals[$index]['full_name'] = (string) $match['full_name'];
            }
        }

        return $casuals;
    }

    private function ensureServiceSales(Request $request): void
    {
        $gate = $this->erp->gateForUser($request->user());
        abort_unless($gate->serviceSalesEnabled(), 403, 'Services and Labour is not enabled for this organization.');
    }

    private function optionalBranchId(Request $request): ?int
    {
        $requested = $request->integer('branch_id') ?: null;
        $userBranchId = $this->access->branchId($request->user());
        if ($userBranchId !== null) {
            return (int) $userBranchId;
        }

        return $requested;
    }

    private function requiredBranchId(Request $request, mixed $requestedBranchId): int
    {
        $userBranchId = $this->access->branchId($request->user());
        $branchId = $userBranchId ?? (int) ($requestedBranchId ?? 0);
        if ($branchId <= 0) {
            throw ValidationException::withMessages([
                'branch_id' => ['Select a branch.'],
            ]);
        }
        if ($userBranchId !== null && $requestedBranchId !== null && (int) $requestedBranchId !== $userBranchId) {
            abort(403, 'You cannot view services for another branch.');
        }

        return $branchId;
    }
}
