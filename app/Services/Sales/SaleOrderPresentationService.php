<?php

namespace App\Services\Sales;

use App\Models\ActionRequest;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\User;
use App\Services\Accounting\CustomerInvoiceService;
use App\Services\Auth\UserPermissionService;
use App\Services\Erp\CapabilityGate;
use App\Services\Notifications\ActionRequestService;
use App\Support\SalePaymentStatus;
use Illuminate\Support\Collection;

class SaleOrderPresentationService
{
    public function __construct(
        protected UserPermissionService $permissions,
        protected ActionRequestService $actionRequests,
    ) {}

    /** @param  Collection<int, Sale>  $sales */
    public function enrichCollection(Collection $sales, User $user, CapabilityGate $gate): Collection
    {
        if ($sales->isEmpty()) {
            return $sales;
        }

        $pendingRequests = $this->pendingDiscountRequestsForSales($sales, $user);
        $settlements = app(CustomerInvoiceService::class)->settlementsBySaleId($sales->pluck('id')->all());

        return $sales->map(function (Sale $sale) use ($user, $pendingRequests, $settlements) {
            return $this->enrichSaleItems($this->applyPresentationAttributes(
                $sale,
                $user,
                $pendingRequests->get($sale->id),
                $settlements[$sale->id] ?? null,
            ));
        });
    }

    public function enrichSale(Sale $sale, User $user, CapabilityGate $gate): Sale
    {
        $pending = $this->pendingDiscountRequestsForSales(collect([$sale]), $user)->get($sale->id);
        $settlement = app(CustomerInvoiceService::class)->settlementsBySaleId([(int) $sale->id])[(int) $sale->id] ?? null;

        return $this->enrichSaleItems($this->applyPresentationAttributes($sale, $user, $pending, $settlement));
    }

    /**
     * Build a viewer-independent presentation of a sale for proactive caching.
     *
     * The viewer-specific attributes (pending discount action requests and their
     * derived flags) are intentionally omitted here and attached at read time by
     * the cache hydrators, so this must never be served directly to a user without
     * that hydration step. Everything else — settlement totals, discounts, line
     * display values — is identical to {@see enrichSale()}.
     */
    public function enrichSaleForCache(Sale $sale): Sale
    {
        $settlement = app(CustomerInvoiceService::class)->settlementsBySaleId([(int) $sale->id])[(int) $sale->id] ?? null;

        return $this->enrichSaleItems($this->applyPresentationAttributes($sale, null, null, $settlement));
    }

    public function enrichSaleItems(Sale $sale): Sale
    {
        if (! $sale->relationLoaded('items') || $sale->items->isEmpty()) {
            return $sale;
        }

        $display = app(SaleLineQuantityDisplayService::class);
        $organizationId = (int) ($sale->organization_id ?? 0);
        $sale->setRelation(
            'items',
            $sale->items->map(
                fn (SaleItem $item) => $this->presentSaleItem($item, $display, $organizationId),
            ),
        );

        return $sale;
    }

    public function enrichSaleItemQuantityDisplays(Sale $sale): Sale
    {
        if (! $sale->relationLoaded('items') || $sale->items->isEmpty()) {
            return $sale;
        }

        $display = app(SaleLineQuantityDisplayService::class);
        $organizationId = (int) ($sale->organization_id ?? 0);
        $sale->setRelation(
            'items',
            $sale->items->map(function (SaleItem $item) use ($display, $organizationId) {
                $product = $this->productForSaleItem($item, $organizationId);
                $isRetail = (bool) $item->on_wholesale_retail;
                $measureLevel = $item->retail_measure_level;
                $baseQty = (float) $item->quantity;
                $entryQty = $display->entryQtyFromBase(
                    $baseQty,
                    $product,
                    $isRetail,
                    $measureLevel,
                );

                $item->setAttribute('display_quantity', $entryQty);
                $item->setAttribute(
                    'qty_disp',
                    $display->formatLineQtyDisplay(
                        $baseQty,
                        $product,
                        $isRetail,
                        $item->uom,
                        $measureLevel,
                        $entryQty,
                    ),
                );
                $item->setAttribute(
                    'display_unit_price',
                    $display->displayUnitPrice(
                        $baseQty,
                        (float) $item->amount,
                        $product,
                        $isRetail,
                        (float) ($item->discount_given ?? 0),
                        (float) ($item->selling_price ?? 0),
                        $item->display_unit_price !== null ? (float) $item->display_unit_price : null,
                        $entryQty,
                        $measureLevel,
                    ),
                );

                return $item;
            }),
        );

        return $sale;
    }

    protected function presentSaleItem(
        SaleItem $item,
        SaleLineQuantityDisplayService $display,
        int $organizationId,
    ): SaleItem
    {
        $product = $this->productForSaleItem($item, $organizationId);
        $snapshotted = trim((string) ($item->product_name ?? ''));
        if ($snapshotted === '') {
            $item->setAttribute(
                'product_name',
                trim((string) ($product->product_name ?? '')) ?: (string) $item->product_code,
            );
        }
        $isRetail = (bool) $item->on_wholesale_retail;
        $baseQty = (float) $item->quantity;
        $amount = (float) $item->amount;
        $discount = (float) ($item->discount_given ?? 0);

        // Compute the display entry quantity once and share it across both the
        // unit-price and per-unit-discount derivations. Each previously recomputed
        // it, and entryQtyFromBase runs a RetailPackageSetting lookup per call for a
        // persisted product, so this halves the package queries per presented line.
        $retailMeasureLevel = $item->retail_measure_level;
        $entryQty = $display->entryQtyFromBase(
            $baseQty,
            $product,
            $isRetail,
            $retailMeasureLevel,
        );
        $item->setAttribute('display_quantity', $entryQty);
        $item->setAttribute(
            'qty_disp',
            $display->formatLineQtyDisplay(
                $baseQty,
                $product,
                $isRetail,
                $item->uom,
                $retailMeasureLevel,
                $entryQty,
            ),
        );

        $item->setAttribute(
            'display_unit_price',
            $display->displayUnitPrice(
                $baseQty,
                $amount,
                $product,
                $isRetail,
                $discount,
                (float) ($item->selling_price ?? 0),
                $item->display_unit_price !== null ? (float) $item->display_unit_price : null,
                $entryQty,
                $retailMeasureLevel,
            ),
        );
        $item->setAttribute(
            'display_discount_per_unit',
            $display->displayDiscountPerUnit($baseQty, $discount, $product, $isRetail, $entryQty),
        );
        $item->setAttribute(
            'display_amount',
            $display->displayLineAmount($baseQty, $amount, $product, $isRetail, $discount),
        );

        return $item;
    }

    protected function productForSaleItem(SaleItem $item, int $organizationId): Product
    {
        $product = $item->product;
        if ($product && (int) $product->organization_id === $organizationId) {
            return $product;
        }

        $item->unsetRelation('product');
        if ($organizationId > 0) {
            $product = Product::withTrashed()
                ->with('unit')
                ->where('organization_id', $organizationId)
                ->where('product_code', $item->product_code)
                ->first();
            if ($product) {
                $item->setRelation('product', $product);

                return $product;
            }
        }

        $item->setRelation('product', null);

        return new Product([
            'product_code' => $item->product_code,
            'organization_id' => $organizationId,
        ]);
    }

    public function totalDiscount(Sale $sale): float
    {
        $lineDiscount = 0.0;
        if (array_key_exists('items_sum_discount_given', $sale->getAttributes())) {
            $lineDiscount = (float) ($sale->items_sum_discount_given ?? 0);
        } elseif ($sale->relationLoaded('items')) {
            $lineDiscount = (float) $sale->items->sum(fn ($item) => (float) ($item->discount_given ?? 0));
        }

        return round($lineDiscount + (float) ($sale->order_discount ?? 0), 2);
    }

    /** @return array<string, mixed>|null */
    public function discountRejectionPresentation(Sale $sale): ?array
    {
        if ((string) $sale->status !== 'editable') {
            return null;
        }

        $meta = is_array($sale->fulfillment_meta) ? $sale->fulfillment_meta : [];
        $approval = is_array($meta['discount_approval'] ?? null) ? $meta['discount_approval'] : [];
        if (empty($approval['rejected_at'])) {
            return null;
        }

        return [
            'rejected' => true,
            'rejected_at' => $approval['rejected_at'] ?? null,
            'rejection_reason' => $approval['rejection_reason'] ?? null,
            'rejection_guidance_type' => $approval['rejection_guidance_type'] ?? 'remove_discount',
            'advised_discount_amount' => isset($approval['advised_discount_amount'])
                ? round((float) $approval['advised_discount_amount'], 2)
                : null,
            'advised_discount_lines' => is_array($approval['advised_discount_lines'] ?? null)
                ? $approval['advised_discount_lines']
                : [],
            'guidance_message' => $this->discountRejectionGuidanceMessage($approval),
            'follow_up_message' => 'Your discount was not approved. Please contact the office for further follow-up.',
            'highlight' => 'discount_rejected',
        ];
    }

    /** @param  array<string, mixed>  $approval */
    public function discountRejectionGuidanceMessage(array $approval): string
    {
        $guidance = (string) ($approval['rejection_guidance_type'] ?? 'remove_discount');
        if ($guidance === 'advised_amount') {
            $lines = is_array($approval['advised_discount_lines'] ?? null) ? $approval['advised_discount_lines'] : [];
            if ($lines !== []) {
                $parts = [];
                foreach ($lines as $line) {
                    $name = trim((string) ($line['product_name'] ?? $line['product_code'] ?? 'Item'));
                    $amount = round((float) ($line['advised_discount'] ?? 0), 2);
                    $parts[] = $name.': KES '.number_format($amount, 2);
                }

                return 'Advised discounts — '.implode('; ', $parts);
            }

            $amount = round((float) ($approval['advised_discount_amount'] ?? 0), 2);

            return 'Advised discount: KES '.number_format($amount, 2);
        }

        return 'Remove all discounts from this order';
    }

    /** @return array<string, mixed>|null */
    public function presentActionRequest(?ActionRequest $request, ?User $viewer): ?array
    {
        if ($request === null || $viewer === null) {
            return null;
        }

        return app(ActionRequestService::class)->presentForViewer($request, $viewer);
    }

    protected function applyPresentationAttributes(Sale $sale, ?User $user, ?ActionRequest $pendingRequest, ?array $settlement = null): Sale
    {
        if (is_array($settlement)) {
            $sale->setAttribute('amount_paid', $settlement['amount_paid']);
            $sale->setAttribute('balance_due', $settlement['balance_due']);
            $sale->setAttribute('return_credit_total', $settlement['return_credit_total']);
            $sale->setAttribute('payment_status', $settlement['payment_status']);
        } else {
            $sale->setAttribute(
                'payment_status',
                SalePaymentStatus::resolve(
                    (string) ($sale->status ?? ''),
                    (float) ($sale->order_total ?? 0),
                    (float) ($sale->amount_paid ?? 0),
                ),
            );
            $sale->setAttribute(
                'balance_due',
                round(max(0, (float) ($sale->order_total ?? 0) - (float) ($sale->amount_paid ?? 0)), 2),
            );
        }
        $sale->setAttribute('total_discount', $this->totalDiscount($sale));
        $sale->setAttribute('action_request', $this->presentActionRequest($pendingRequest, $user));
        $sale->setAttribute('discount_approval_reason', $this->discountApprovalReason($sale, $pendingRequest));
        $sale->setAttribute('advised_discount_applied', $this->advisedDiscountApplied($sale, $pendingRequest));
        $rejection = $this->discountRejectionPresentation($sale);
        $sale->setAttribute('discount_rejection', $rejection);
        $sale->setAttribute('discount_rejected', $rejection !== null);
        $sale->setAttribute('customer_display_name', $sale->customerDisplayName());

        return $sale;
    }

    protected function discountApprovalReason(Sale $sale, ?ActionRequest $pendingRequest): ?string
    {
        $fromRequest = trim((string) ($pendingRequest?->reason ?? ''));
        if ($fromRequest !== '') {
            return $fromRequest;
        }

        $meta = is_array($sale->fulfillment_meta) ? $sale->fulfillment_meta : [];
        $stored = trim((string) (($meta['discount_approval']['reason'] ?? '') ?: ''));

        return $stored !== '' ? $stored : null;
    }

    protected function advisedDiscountApplied(Sale $sale, ?ActionRequest $pendingRequest): bool
    {
        if (! empty($pendingRequest?->payload['advised_discount_applied'])) {
            return true;
        }

        $meta = is_array($sale->fulfillment_meta) ? $sale->fulfillment_meta : [];
        $approval = is_array($meta['discount_approval'] ?? null) ? $meta['discount_approval'] : [];

        return ! empty($approval['advised_discount_applied']);
    }

    /** @param  Collection<int, Sale>  $sales
     * @return Collection<int, ActionRequest>
     */
    protected function pendingDiscountRequestsForSales(Collection $sales, User $user): Collection
    {
        $saleIds = $sales->pluck('id')->map(fn ($id) => (int) $id)->filter()->values()->all();
        if ($saleIds === []) {
            return collect();
        }

        return ActionRequest::query()
            ->where('organization_id', $user->organization_id)
            ->where('type', 'discount')
            ->where('reference_type', 'sale')
            ->whereIn('reference_id', $saleIds)
            ->where('status', 'pending')
            ->get()
            ->keyBy('reference_id');
    }
}
