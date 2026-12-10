<?php

namespace App\Http\Controllers\Api\V1\Operations;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use App\Services\Auth\UserPermissionService;
use App\Services\Erp\ErpContext;
use App\Services\Erp\OrderWorkflowService;
use App\Services\Auth\UserAccessService;
use App\Services\Inventory\SalesRepStockAllocationService;
use App\Services\Inventory\SaleStockLocationResolver;
use App\Services\Sales\CheckoutFinalizationService;
use App\Services\Sales\SalePaymentAllocationService;
use App\Support\SalesReportUserScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class DeliveryOrderController extends Controller
{
    public function __construct(
        protected ErpContext $erp,
        protected SalesRepStockAllocationService $allocations,
    ) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $this->allocations->assertEnabled($user);
        $organizationId = (int) $user->organization_id;

        $query = Sale::query()
            ->with([
                'items:id,sale_id,product_code,product_name,quantity,amount,uom',
                'customer:customer_num,customer_name,phone_number,organization_id',
                'cashier:id,full_name,username',
            ])
            ->where('organization_id', $organizationId)
            ->where('archived', 0)
            ->whereNull('deleted_at')
            ->whereRaw("JSON_CONTAINS(fulfillment_meta, 'true', '$.delivery_order')")
            ->where('fulfillment_meta->delivery_status', 'pending')
            ->orderByDesc('id')
            ->limit(100);

        app(UserAccessService::class)->applyBranchListFilter(
            $query,
            $user,
            $request,
            'branch_id',
        );

        if (! $this->canSeeAll($user)) {
            $query->where('cashier_id', $user->id);
        } else {
            if ($request->filled('cashier_id')) {
                $cashierId = (int) $request->input('cashier_id');
                if ($cashierId > 0) {
                    $query->where('cashier_id', $cashierId);
                }
            }
        }

        $orders = $query->get()->map(function (Sale $sale) use ($user) {
            $meta = is_array($sale->fulfillment_meta) ? $sale->fulfillment_meta : [];
            $customerName = trim((string) ($sale->customer_name_override ?? ''));
            if ($customerName === '') {
                $customerName = trim((string) ($sale->customer?->customer_name ?? ''));
            }
            $phone = trim((string) ($meta['customer_phone_override'] ?? ''));
            if ($phone === '') {
                $phone = trim((string) ($sale->customer?->phone_number ?? ''));
            }

            return [
                'id' => (int) $sale->id,
                'order_num' => $sale->order_num,
                'customer_name' => $customerName !== '' ? $customerName : 'Walk-in',
                'customer_phone' => $phone,
                'customer_num' => $sale->customer_num ? (int) $sale->customer_num : null,
                'total' => round((float) $sale->order_total, 2),
                'balance_due' => round(max(0, (float) $sale->order_total - (float) $sale->amount_paid), 2),
                'created_at' => optional($sale->created_at)->toIso8601String(),
                'cashier_name' => trim((string) ($sale->cashier?->full_name ?: $sale->cashier?->username ?: '')),
                'can_process' => $this->canProcess($user, $sale),
                'lines' => $sale->items->map(fn ($item) => [
                    'product_code' => $item->product_code,
                    'name' => $item->product_name,
                    'quantity' => (float) $item->quantity,
                    'uom' => $item->uom,
                    'amount' => round((float) $item->amount, 2),
                ])->values(),
            ];
        });

        return response()->json(['data' => $orders]);
    }

    public function process(Request $request, int $saleId)
    {
        $user = $request->user();
        $this->allocations->assertEnabled($user);
        $data = $request->validate([
            'credit' => 'nullable|boolean',
            'payment_method_id' => 'nullable|integer',
            'amount' => 'nullable|numeric|min:0',
            'reference_number' => 'nullable|string|max:120',
        ]);

        try {
            $sale = DB::transaction(function () use ($user, $saleId, $data) {
                $sale = Sale::query()
                    ->where('organization_id', $user->organization_id)
                    ->lockForUpdate()
                    ->findOrFail($saleId);
                $meta = is_array($sale->fulfillment_meta) ? $sale->fulfillment_meta : [];
                if (empty($meta['delivery_order']) || ($meta['delivery_status'] ?? '') !== 'pending') {
                    throw new InvalidArgumentException('This delivery order is no longer pending.');
                }
                if (! $this->canProcess($user, $sale)) {
                    throw new InvalidArgumentException('You cannot process this delivery order.');
                }

                $this->assertUnassignedCovers($sale);
                $meta['fulfill_from_unassigned'] = true;
                $sale->update(['fulfillment_meta' => $meta]);

                $gate = $this->erp->gateForUser($user);
                app(CheckoutFinalizationService::class)->deductSaleStock(
                    $sale->fresh(['items']) ?? $sale,
                    $user,
                    $gate,
                );
                $sale->refresh();

                $credit = filter_var($data['credit'] ?? false, FILTER_VALIDATE_BOOLEAN);
                $amount = round((float) ($data['amount'] ?? 0), 2);
                $total = round((float) $sale->order_total, 2);
                $balance = round(max(0, $total - (float) $sale->amount_paid), 2);
                if ($credit) {
                    if ((int) ($sale->customer_num ?? 0) <= 0) {
                        throw new InvalidArgumentException('Select a saved customer before processing this delivery on credit.');
                    }
                } elseif ($amount <= 0.01 || empty($data['payment_method_id'])) {
                    throw new InvalidArgumentException('Collect payment, or process the delivery on credit for a saved customer.');
                } elseif ($amount > $balance + 0.01) {
                    throw new InvalidArgumentException('Payment cannot exceed the amount due.');
                } elseif ($amount + 0.01 < $balance && (int) ($sale->customer_num ?? 0) <= 0) {
                    throw new InvalidArgumentException('Select a saved customer to leave a balance on this delivery.');
                }

                if (! $credit && $amount > 0.01) {
                    $sale = app(SalePaymentAllocationService::class)->allocate(
                        $sale,
                        [
                            'payment_method_id' => (int) $data['payment_method_id'],
                            'amount' => min($amount, $balance),
                            'reference_number' => $data['reference_number'] ?? null,
                            'received_by' => $user->id,
                        ],
                        $user,
                    );
                    $sale->refresh();
                }

                $paid = round((float) $sale->amount_paid, 2);
                $remaining = round(max(0, $total - $paid), 2);
                $workflow = OrderWorkflowService::forGate($gate);
                $status = $workflow->resolveCheckoutStatus(
                    (string) ($sale->channel ?: 'pos'),
                    $remaining > 0.01,
                    $paid,
                    $total,
                    (string) ($sale->payment_method_code ?? 'CASH'),
                    $remaining > 0.01 && $paid > 0.01,
                );
                $processedMeta = is_array($sale->fulfillment_meta) ? $sale->fulfillment_meta : [];
                $processedMeta['delivery_order'] = true;
                $processedMeta['delivery_status'] = 'processed';
                $processedMeta['fulfill_from_unassigned'] = true;
                $processedMeta['processed_by'] = (int) $user->id;
                $processedMeta['processed_at'] = now()->toIso8601String();
                $sale->update([
                    'status' => $status,
                    'is_credit_sale' => $remaining > 0.01 && (int) ($sale->customer_num ?? 0) > 0 ? 1 : 0,
                    'completed_at' => $remaining <= 0.01 ? ($sale->completed_at ?? now()) : $sale->completed_at,
                    'fulfillment_meta' => $processedMeta,
                ]);

                return $sale->fresh();
            }, 5);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['delivery' => $e->getMessage()]);
        }

        return response()->json([
            'id' => (int) $sale->id,
            'order_num' => $sale->order_num,
            'status' => $sale->status,
            'payment_status' => $sale->payment_status,
            'amount_paid' => round((float) $sale->amount_paid, 2),
            'balance_due' => round(max(0, (float) $sale->order_total - (float) $sale->amount_paid), 2),
        ]);
    }

    protected function assertUnassignedCovers(Sale $sale): void
    {
        $sale->loadMissing('items');
        $codes = $sale->items->pluck('product_code')->filter()->unique()->values();
        $products = Product::query()
            ->where('organization_id', $sale->organization_id)
            ->whereIn('product_code', $codes)
            ->get()
            ->keyBy(fn (Product $product) => strtolower((string) $product->product_code));
        $gate = $this->erp->gateForUser(request()->user());
        $inventorySettings = $gate->moduleSettings('inventory');
        $salesSettings = $gate->moduleSettings('sales');

        foreach ($sale->items as $item) {
            $product = $products->get(strtolower((string) $item->product_code));
            if ($product && ! $product->manage_stock) {
                continue;
            }
            if (! $product) {
                throw new InvalidArgumentException("Product {$item->product_code} is no longer available.");
            }
            $location = SaleStockLocationResolver::forLine(
                (string) ($sale->channel ?: 'pos'),
                $inventorySettings,
                $salesSettings,
                $product,
                (bool) $item->on_wholesale_retail,
            );
            $needed = abs((float) $item->quantity);
            $remaining = $this->allocations->unassignedRemaining(
                (int) $sale->branch_id,
                (string) $item->product_code,
                $location,
            );
            if ($needed > $remaining + 0.0001) {
                $label = trim((string) ($item->product_name ?: $item->product_code));
                throw new InvalidArgumentException(
                    "Not enough unassigned {$location} stock for {$label}. Unassigned remaining is {$remaining}.",
                );
            }
        }
    }

    protected function canSeeAll(User $user): bool
    {
        if ($user->is_admin || $user->is_super_admin) {
            return true;
        }

        if (SalesReportUserScope::isCashierOrIntermediaryRole($user)) {
            return false;
        }

        $permissions = app(UserPermissionService::class);
        $gate = $this->erp->gateForUser($user);

        return $permissions->hasPermission($user, 'sales.orders.view', $gate)
            || $permissions->hasPermission($user, 'sales.manage', $gate);
    }

    protected function canProcess(User $user, Sale $sale): bool
    {
        return (bool) $user->is_admin
            || (bool) $user->is_super_admin
            || (int) $sale->cashier_id === (int) $user->id;
    }
}
