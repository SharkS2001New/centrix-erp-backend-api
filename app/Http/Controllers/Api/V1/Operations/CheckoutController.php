<?php

namespace App\Http\Controllers\Api\V1\Operations;

use App\Http\Controllers\Api\V1\Operations\Concerns\HandlesCartAccess;
use App\Http\Controllers\Api\V1\Operations\Concerns\HandlesCartPayments;
use App\Http\Controllers\Api\V1\Operations\Concerns\HandlesInventory;
use App\Http\Controllers\Api\V1\Operations\Concerns\HandlesMpesaPayments;
use App\Models\LoyaltyCard;
use App\Models\Voucher;
use App\Http\Controllers\Controller;
use App\Http\Requests\Sales\CheckoutRequest;
use App\Models\CartLine;
use App\Models\Customer;
use App\Models\Employee;
use App\Services\Sales\SalePaymentAdjustmentService;
use App\Models\KraResponse;
use App\Models\PaymentMethod;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\ServiceLaborer;
use App\Models\StockReservation;
use App\Models\SalePayment;
use App\Models\TemporaryCart;
use App\Models\User;
use App\Services\Auth\UserMobileOrderScopeService;
use App\Services\Auth\UserLoginChannelService;
use App\Services\Erp\CapabilityGate;
use App\Services\Erp\ErpContext;
use App\Services\Erp\FloatSessionValidator;
use App\Services\Erp\OrderWorkflowService;
use App\Jobs\FinalizeSaleAfterCheckoutJob;
use App\Jobs\SubmitSaleKraAfterCheckoutJob;
use App\Services\Sales\CheckoutFinalizationService;
use App\Services\Sales\SaleInventoryRestorer;
use App\Services\Sales\PosOrderEditService;
use App\Services\Accounting\CustomerInvoiceService;
use App\Services\Accounting\ReferenceJournalReversalService;
use App\Services\Erp\SalePaymentColumnMapper;
use App\Services\Kra\KraFiscalPolicy;
use App\Services\Sales\CheckoutKraSubmissionService;
use App\Services\Notifications\ActionRequestService;
use App\Services\Catalog\ProductCatalogScopeService;
use App\Services\Sales\DiscountApprovalService;
use App\Services\Sales\CentrixSalesScope;
use App\Services\Sales\MobileCheckoutLocationService;
use App\Services\Sales\MobileCheckoutSettings;
use App\Services\Sales\MobileRouteMarkupCheckoutService;
use App\Services\Sales\PosCashRounding;
use App\Services\Sales\PosCashRoundingSettings;
use App\Services\Sales\OrderNumberAllocator;
use App\Services\Sales\PosDailyOrderNumberAllocator;
use App\Services\Sales\PosOfflineCheckoutIdempotency;
use App\Services\Platform\SaleTokenCharge;
use App\Services\Organization\OrganizationReferenceDataService;
use App\Services\Sales\SameDayCustomerOrderService;
use App\Services\Sales\SaleRouteResolver;
use App\Support\CustomerCreditLimit;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class CheckoutController extends Controller
{
    use HandlesCartAccess;
    use HandlesCartPayments;
    use HandlesMpesaPayments;
    use HandlesInventory;

    public function __construct(protected ErpContext $erp) {}

    public function fromCart(CheckoutRequest $request, int|string $cartId)
    {
        $timingStarted = microtime(true);
        $timing = [
            'tx_ms' => 0,
            'prior_edit_ms' => 0,
            'kra_ms' => 0,
            'kra_mode' => 'none',
        ];

        $cart = $this->findOwnedCart($cartId, $request->user());
        $gate = $this->erp->gateForUser($request->user());
        $channel = (string) $cart->channel;
        try {
            $txStarted = microtime(true);
            $result = $this->checkoutFromCart($cart, $request->user(), $gate, $request->validated());
            $timing['tx_ms'] = (int) round((microtime(true) - $txStarted) * 1000);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages([
                'checkout' => $e->getMessage(),
            ]);
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            throw ValidationException::withMessages([
                'checkout' => 'Could not save this sale because an order number collided. Please try sync again.',
            ]);
        }

        $sale = $result['sale'];
        $deductStock = (bool) ($result['deduct_stock'] ?? false);
        $runSideEffects = (bool) ($result['run_side_effects'] ?? false);
        $pendingKra = (bool) ($result['pending_kra'] ?? false);
        $buyerPin = isset($result['buyer_pin']) ? (string) $result['buyer_pin'] : null;
        $buyerPin = $buyerPin !== '' ? $buyerPin : null;
        if (is_array($result['timing'] ?? null)) {
            $timing = array_merge($timing, $result['timing']);
        }

        // Previous-order edit: finish deferred restore side-effects before re-fiscalizing
        // or deducting stock for the revision (background job may still be in flight).
        // Mobile: stamp stock_reverse_pending and reverse in FinalizeSaleAfterCheckoutJob so
        // confirm stays instant; POS still reverses sync before thermal print / re-fiscalize.
        $priorSaleId = (int) (($sale->fulfillment_meta['supersedes_sale_id'] ?? 0));
        if ($priorSaleId > 0) {
            $priorStarted = microtime(true);
            $priorSale = Sale::query()->find($priorSaleId);
            if ($priorSale) {
                $priorMeta = is_array($priorSale->fulfillment_meta) ? $priorSale->fulfillment_meta : [];
                if ($priorSale->stock_balanced || ! empty($priorMeta['stock_reverse_pending'])) {
                    if ($channel === 'mobile') {
                        $priorMeta['stock_reverse_pending'] = true;
                        $priorSale->update(['fulfillment_meta' => $priorMeta]);
                    } else {
                        try {
                            app(SaleInventoryRestorer::class)->reverseForPosEdit($priorSale, $request->user());
                            unset($priorMeta['stock_reverse_pending']);
                            $priorSale->update([
                                'stock_balanced' => 0,
                                'fulfillment_meta' => $priorMeta,
                            ]);
                        } catch (\Throwable $e) {
                            report($e);
                            throw new \InvalidArgumentException(
                                'Could not reverse stock for the previous order before applying this edit. Retry once the prior sale stock is restored.',
                                0,
                                $e,
                            );
                        }
                    }
                }
                if ($pendingKra && $channel !== 'mobile') {
                    app(PosOrderEditService::class)->fiscalVoidBeforeEdit($priorSale->fresh() ?? $priorSale, $request->user(), $gate);
                }
            }
            $timing['prior_edit_ms'] = (int) round((microtime(true) - $priorStarted) * 1000);
        }

        // Fiscalize after the sale commits (not inside the DB transaction).
        // POS / backoffice wait sync so the first thermal receipt can include the eTIMS QR.
        // Mobile: save the order first, then fiscalize after the HTTP response (same process)
        // so confirm stays fast — without relying on a `kra` queue worker (that path broke
        // when only `default` was worked).
        $persistedKra = null;
        if ($pendingKra) {
            $kraStarted = microtime(true);
            if ($channel === 'mobile') {
                $timing['kra_mode'] = 'deferred';
                $saleId = (int) $sale->id;
                $userId = (int) $request->user()->id;
                $pin = $buyerPin;
                dispatch(function () use ($saleId, $userId, $pin): void {
                    try {
                        (new SubmitSaleKraAfterCheckoutJob($saleId, $userId, $pin))
                            ->handle(app(\App\Services\Erp\ErpContext::class));
                    } catch (\Throwable $e) {
                        Log::warning('Deferred KRA after mobile checkout failed', [
                            'sale_id' => $saleId,
                            'message' => $e->getMessage(),
                        ]);
                        report($e);
                    }
                })->afterResponse();
            } else {
                $timing['kra_mode'] = 'sync';
                try {
                    $persistedKra = app(CheckoutKraSubmissionService::class)
                        ->submitForSale($sale, $gate, $buyerPin);
                    if ($persistedKra) {
                        $sale->setRelation('kraResponse', $persistedKra);
                    }
                } catch (\Throwable $e) {
                    // Sale is already committed — never 500 the till after a lock wait /
                    // Comstore success that failed only on kra_responses INSERT.
                    report($e);
                    Log::warning('KRA persist/submit failed after sale commit — sale kept', [
                        'sale_id' => (int) $sale->id,
                        'cart_id' => (int) $cartId,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
            $timing['kra_ms'] = (int) round((microtime(true) - $kraStarted) * 1000);
        }

        // Journals, SMS/email, trip assignment, and deferred mobile AR/loyalty run
        // after the HTTP response. Stock due at checkout is already committed.
        $fulfillmentMeta = is_array($sale->fulfillment_meta) ? $sale->fulfillment_meta : [];
        $needsFinalize = $deductStock
            || $runSideEffects
            || ! empty($fulfillmentMeta['mobile_deferred_ar']);
        if ($needsFinalize) {
            FinalizeSaleAfterCheckoutJob::dispatch(
                (int) $sale->id,
                (int) $request->user()->id,
                $deductStock,
                $runSideEffects,
            )->afterResponse();
        }

        $timing['total_ms'] = (int) round((microtime(true) - $timingStarted) * 1000);
        if ($timing['total_ms'] >= 2000) {
            Log::warning('Slow checkout', [
                'cart_id' => (int) $cartId,
                'sale_id' => (int) $sale->id,
                'channel' => $channel,
                'pending_kra' => $pendingKra,
                'same_day_append' => ! empty(($sale->fulfillment_meta['same_day_customer_append'] ?? null)),
                ...$timing,
            ]);
        }

        $labels = config('erp.order_status_labels', []);
        $statusName = $labels[$sale->status]
            ?? ucfirst(str_replace('_', ' ', (string) $sale->status));

        // Soft-fail / amount-bypass markers for every channel (POS, backoffice, mobile, WhatsApp).
        // Capture before refresh — failed/skipped rows are not on the success-only relation.
        $kraSkipMeta = $this->kraSkipMetaFromSale($sale);

        // Mobile only needs confirmation fields; skip full toArray of items/payments.
        if ($channel === 'mobile') {
            $fulfillmentMeta = is_array($sale->fulfillment_meta) ? $sale->fulfillment_meta : [];

            return response()->json(array_merge([
                'id' => (int) $sale->id,
                'order_num' => (int) $sale->order_num,
                'order_total' => round((float) $sale->order_total, 2),
                'status' => $sale->status,
                'status_name' => $statusName,
                'payment_status' => $sale->payment_status,
                'amount_paid' => round((float) $sale->amount_paid, 2),
                'customer_num' => $sale->customer_num !== null ? (int) $sale->customer_num : null,
                'customer_name_override' => $sale->customer_name_override,
                'customer_phone' => $sale->customerDisplayPhone(),
                'same_day_customer_append' => ! empty($fulfillmentMeta['same_day_customer_append']),
                // Field mobile: order is saved now; KRA runs afterResponse (not in this payload).
                'kra_pending' => $pendingKra,
            ], $kraSkipMeta), 201);
        }

        // Preserve fiscal payload for immediate POS/thermal print — cashiers often lack
        // admin.kra_responses.view, so print must not rely on a separate lookup.
        // Do not reload kraResponse via the success-only relation: that drops soft-fail
        // rows and (historically) success rows whose eTIMS link was only in the payload.
        $sale = $sale->fresh([
            'items.product.unit',
            'payments.paymentMethod',
            'cashier:id,username,full_name',
            'branch:id,branch_name,branch_address,branch_phone,branch_email',
        ]);
        if ($persistedKra) {
            $sale->setRelation('kraResponse', $persistedKra->fresh() ?? $persistedKra);
        } elseif ($sale) {
            $sale->load('kraResponse');
            if (! $sale->kraResponse) {
                $fallbackKra = $sale->kraResponses()->orderByDesc('id')->first();
                if ($fallbackKra) {
                    $sale->setRelation('kraResponse', $fallbackKra);
                }
            }
        }
        app(\App\Services\Sales\SaleOrderPresentationService::class)->enrichSaleItemQuantityDisplays($sale);

        $payload = array_merge($sale->toArray(), [
            'customer_phone' => $sale->customerDisplayPhone(),
            'status_name' => $statusName,
        ], $kraSkipMeta !== [] ? $kraSkipMeta : $this->kraSkipMetaFromSale($sale));

        return response()->json($payload, 201);
    }

    /**
     * @return array{kra_skipped?: bool, kra_warning?: string, kra_error_detail?: string}
     */
    protected function kraSkipMetaFromSale(Sale $sale): array
    {
        $kra = $sale->relationLoaded('kraResponse') && $sale->kraResponse
            ? $sale->kraResponse
            : $sale->kraResponses()->orderByDesc('id')->first();

        if (! $kra) {
            return [];
        }

        $status = (string) $kra->status;
        if (! in_array($status, ['failed', 'skipped'], true)) {
            return [];
        }

        $detail = trim((string) ($kra->error_message ?? ''));
        if ($status === 'skipped') {
            $warning = $detail !== ''
                ? $detail
                : 'Sale created without KRA (skipped).';
        } else {
            // Prefer the real device/Comstore reason — cashiers need that, not a generic line.
            $warning = $detail !== ''
                ? $detail
                : 'Sale created without KRA due to an error with KRA device.';
        }

        return [
            'kra_skipped' => true,
            'kra_warning' => $warning,
            'kra_error_detail' => $detail !== '' ? $detail : $warning,
        ];
    }

    public function quoteFromCart(\Illuminate\Http\Request $request, int|string $cartId)
    {
        $cart = $this->findOwnedCart($cartId, $request->user());
        $gate = $this->erp->gateForUser($request->user());
        $data = $request->validate([
            'customer_num' => 'required|integer|min:1',
        ]);

        $lines = CartLine::where('cart_id', $cart->id)->get();
        if ($lines->isEmpty()) {
            throw new InvalidArgumentException('Cart is empty.');
        }

        $user = $request->user();
        if ((string) $cart->channel === 'mobile') {
            app(UserMobileOrderScopeService::class)->findCheckoutCustomer(
                $user,
                (int) $data['customer_num'],
                (string) $cart->channel,
            );
        }

        $routeId = $this->resolveCheckoutRouteId(
            $cart,
            (int) $data['customer_num'],
            $gate,
        );

        $prepared = app(MobileRouteMarkupCheckoutService::class)->prepareCheckoutLines(
            $cart,
            $lines,
            $routeId,
            $gate,
        );

        $salesSettings = $gate->moduleSettings('sales');
        $lineNet = (float) $prepared['order_total'];
        $orderDiscount = 0.0;
        if (app(DiscountApprovalService::class)->allowsOrderDiscount(
            $salesSettings,
            $request->user(),
            (string) ($cart->channel ?? $cart->order_source ?? 'backend'),
        )) {
            $orderDiscount = min(max(0, (float) ($cart->order_discount ?? 0)), $lineNet);
        }

        $customSales = is_array($gate->organization()?->module_settings['sales'] ?? null)
            ? $gate->organization()->module_settings['sales']
            : [];
        $cashRound = in_array((string) $cart->channel, ['pos', 'backend', 'mobile'], true)
            && PosCashRoundingSettings::enabled($salesSettings, $customSales);
        if ($cashRound) {
            $lineNet = 0.0;
            foreach ($prepared['lines'] as $line) {
                $lineNet += PosCashRounding::roundLightStoresAmount((float) ($line->amount ?? 0));
            }
            $orderDiscount = min(max(0, (float) ($cart->order_discount ?? 0)), $lineNet);
            $orderTotal = PosCashRounding::roundLightStoresAmount(max(0, $lineNet - $orderDiscount));
        } else {
            $orderTotal = max(0, round($lineNet - $orderDiscount, 2));
        }

        return response()->json([
            'order_total' => $orderTotal,
            'line_total' => $cashRound ? $lineNet : round($lineNet, 2),
            'order_discount' => $orderDiscount,
            'route_id' => $routeId,
            'route_markup_applied' => $prepared['meta'] !== null,
            'route_markup' => $prepared['meta'],
        ]);
    }

    /**
     * Centrix AS Mobile sessions. Older installs kept login_channel=mobile on the
     * token; the token name and client header still identify this app.
     */
    protected function isCentrixAsMobileCheckoutSession(User $user): bool
    {
        $token = $user->currentAccessToken();
        $loginChannel = strtolower(trim((string) ($token?->login_channel ?? '')));
        if ($loginChannel === UserLoginChannelService::CENTRIX_AS_MOBILE) {
            return true;
        }

        $tokenName = (string) ($token?->name ?? '');
        if (UserLoginChannelService::isCentrixAsMobileClientId($tokenName)) {
            return true;
        }

        return UserLoginChannelService::isCentrixAsMobileClientId(
            (string) request()->header('X-Centrix-Client', ''),
        );
    }

    /**
     * Persist the sale, apply due stock movements, and optional KRA synchronously;
     * journals and notifications are finalized after the HTTP response.
     *
     * @return array{sale: Sale, deduct_stock: bool, run_side_effects: bool, pending_kra?: bool, buyer_pin?: ?string, timing?: array<string, mixed>}
     */
    protected function checkoutFromCart(TemporaryCart $cart, User $user, CapabilityGate $gate, array $input): array
    {
        $offlineLines = $this->normalizedOfflineCheckoutLines($input);
        $canHydrateOfflineLines = filter_var($input['offline_order'] ?? false, FILTER_VALIDATE_BOOLEAN)
            && filled($input['client_sale_uuid'] ?? null)
            && $offlineLines !== [];

        $lines = CartLine::where('cart_id', $cart->id)->get();
        if ($lines->isEmpty() && ! $canHydrateOfflineLines) {
            // Empty previous-order edit → cancel the live sale and record the full return.
            if ((int) ($cart->superseded_sale_id ?? 0) > 0) {
                return $this->checkoutEmptyPreviousOrderEditCancel($cart, $user, $gate, $input);
            }
            throw new InvalidArgumentException('Cart is empty.');
        }

        if ($this->isPosCheckoutChannel($cart)) {
            $token = $user->currentAccessToken();
            $isAsMobile = strtolower((string) ($token?->login_channel ?? '')) === 'centrix_as_mobile'
                && $gate->centrixAsMobileEnabled();
            $org = $user->organization;
            if (! $org && method_exists($user, 'loadMissing')) {
                $user->loadMissing('organization');
                $org = $user->organization;
            }
            $licenses = app(\App\Services\Platform\OrganizationLicenseService::class);
            $license = $licenses->resolveForOrganization($org);
            if (! $isAsMobile && ! $licenses->externalPosAllowed($license)) {
                throw new HttpResponseException(response()->json([
                    'message' => 'External POS needs a monthly or yearly subscription. Token billing cannot run this till, because sales are taken offline and uploaded later.',
                    'code' => 'external_pos_subscription_required',
                    'license' => $license,
                ], 403));
            }
        }

        app(DiscountApprovalService::class)->assertCheckoutAllowed(
            $cart,
            $user,
            $gate,
            isset($input['discount_approval_reason']) ? (string) $input['discount_approval_reason'] : null,
        );

        $salesSettings = $gate->moduleSettings('sales');

        return \App\Support\DeadlockSafe::transaction(function () use ($cart, $user, $gate, $input, $salesSettings, $canHydrateOfflineLines, $offlineLines) {
            $txTiming = [
                'stock_path' => 'none',
                'lock_ms' => 0,
                'setup_ms' => 0,
                'items_ms' => 0,
                'stock_ms' => 0,
                'payments_ms' => 0,
                'append_ms' => 0,
                'invoice_ms' => 0,
                'line_count' => 0,
                'deferred_ar' => false,
            ];
            $isMobileChannel = (string) $cart->channel === 'mobile';

            // Hold the cart row for the whole checkout so concurrent DELETE /lines
            // waits instead of deadlocking on cart_lines / stock_reservations.
            // lock_ms isolates time blocked acquiring this row from the rest of the
            // transaction, so the "Slow checkout" log shows whether contention on the
            // cart row (vs query work) drives the otherwise-unaccounted tx time.
            $lockStarted = microtime(true);
            $lockedCart = TemporaryCart::query()->whereKey($cart->id)->lockForUpdate()->first();
            $txTiming['lock_ms'] = (int) round((microtime(true) - $lockStarted) * 1000);
            if (! $lockedCart) {
                throw new InvalidArgumentException(
                    'Cart not found. It may have already been checked out — reopen the order to continue editing.',
                );
            }
            $cart = $lockedCart;
            // Mark the start of the setup prefix (line hydration, access checks, number
            // allocation, sale row build) that runs before the items INSERT; setup_ms is
            // closed when the items phase begins.
            $setupStarted = microtime(true);

            $lines = CartLine::where('cart_id', $cart->id)->get();
            if ($lines->isEmpty() && $canHydrateOfflineLines) {
                if (array_key_exists('order_discount', $input)) {
                    $cart->update([
                        'order_discount' => max(0, (float) $input['order_discount']),
                    ]);
                    $cart->refresh();
                }
                app(CartOperationsController::class)->addDraftLinesForOfflineCheckout(
                    $cart,
                    $offlineLines,
                    $user,
                    $gate,
                );
                $lines = CartLine::where('cart_id', $cart->id)->get();
            }
            if ($lines->isEmpty()) {
                throw new InvalidArgumentException('Cart is empty.');
            }

            $productsByCode = $this->assertCheckoutLinesAccessible($cart, $lines, $user);

            $idempotency = app(PosOfflineCheckoutIdempotency::class);
            $existing = $idempotency->findExisting($user, $input);
            if ($existing) {
                $existing->loadMissing([
                    'items.product.unit',
                    'payments.paymentMethod',
                    'kraResponse',
                    'cashier:id,username,full_name',
                ]);

                return [
                    'sale' => $existing,
                    'deduct_stock' => false,
                    'run_side_effects' => false,
                ];
            }

            $priorSale = $cart->superseded_sale_id
                ? Sale::query()->find((int) $cart->superseded_sale_id)
                : null;
            $assignedRepId = app(\App\Services\Inventory\SerializedInventoryService::class)
                ->assignedRepIdForSale(
                    $user,
                    $lines->pluck('serial_unit_id')->all(),
                );
            if (
                $assignedRepId !== null
                && $assignedRepId !== (int) $user->id
                && $lines->contains(static fn (CartLine $line): bool => $line->serial_unit_id === null)
            ) {
                throw ValidationException::withMessages([
                    'serial_unit_id' => ['An on-behalf sale can only contain IMEI devices assigned to that sales rep. Sell other products separately.'],
                ]);
            }
            $cashierId = $assignedRepId ?? (int) $user->id;
            if ($priorSale && (int) ($priorSale->cashier_id ?? 0) > 0) {
                $priorCashierId = (int) $priorSale->cashier_id;
                if ($assignedRepId !== null && $priorCashierId !== $assignedRepId) {
                    throw ValidationException::withMessages([
                        'serial_unit_id' => ['This device cannot be added to an order attributed to a different sales rep.'],
                    ]);
                }
                $cashierId = $priorCashierId;
            }

            $customerNum = $input['customer_num'] ?? null;
            $loyaltyCardIdEarly = $cart->loyalty_card_id ? (int) $cart->loyalty_card_id : null;
            if (! $customerNum && $loyaltyCardIdEarly) {
                $customerNum = LoyaltyCard::find($loyaltyCardIdEarly)?->customer_num;
            }

            $sameDayAppend = app(SameDayCustomerOrderService::class);
            $appendPriorSale = $sameDayAppend->resolveAppendTarget(
                $gate,
                $user,
                $salesSettings,
                $customerNum ? (int) $customerNum : null,
                $cart->branch_id ? (int) $cart->branch_id : ($user->branch_id ? (int) $user->branch_id : null),
                (string) $cart->channel,
                $cart->superseded_sale_id ? (int) $cart->superseded_sale_id : null,
                $cart->held_order_num ? (int) $cart->held_order_num : null,
            );
            $appendPriorPaid = 0.0;
            if ($appendPriorSale) {
                $appendStarted = microtime(true);
                app(PosOrderEditService::class)->fiscalVoidBeforeEdit($appendPriorSale, $user, $gate);
                $appendChannel = (string) ($cart->channel ?? '');
                if ($appendChannel === 'mobile') {
                    // Defer ledger reverse to FinalizeSaleAfterCheckoutJob (after HTTP).
                    if ($appendPriorSale->stock_balanced) {
                        $appendMeta = is_array($appendPriorSale->fulfillment_meta)
                            ? $appendPriorSale->fulfillment_meta
                            : [];
                        $appendMeta['stock_reverse_pending'] = true;
                        $appendPriorSale->fulfillment_meta = $appendMeta;
                        $appendPriorSale->save();
                    } else {
                        $this->releaseSaleReservations((int) $appendPriorSale->id);
                    }
                } elseif ($appendPriorSale->stock_balanced) {
                    $this->reverseSaleStockDeductions($appendPriorSale, $user);
                } else {
                    $this->releaseSaleReservations((int) $appendPriorSale->id);
                }
                $cart->superseded_sale_id = (int) $appendPriorSale->id;
                $cart->held_order_num = (int) $appendPriorSale->order_num;
                $input['order_num'] = (int) $appendPriorSale->order_num;
                // Trust real sale_payments only — stale sales.amount_paid without payment
                // rows made save-only same-day appends print phantom Cash on the receipt.
                $appendPriorPaid = round(
                    (float) $appendPriorSale->payments()->sum('amount'),
                    2,
                );
                $txTiming['append_ms'] = (int) round((microtime(true) - $appendStarted) * 1000);
            }

            $orderNum = $this->resolveCheckoutOrderNum($cart, $user, $input);
            if ($appendPriorSale) {
                $appendPriorSale->refresh();
                if ((string) $appendPriorSale->status !== 'cancelled') {
                    $appendPriorSale->update([
                        'status' => 'cancelled',
                        'cancelled_at' => $appendPriorSale->cancelled_at ?? now(),
                        'cancelled_by' => $appendPriorSale->cancelled_by ?? $user->id,
                        'archived' => 1,
                        'stock_balanced' => 0,
                        'pos_order_num' => null,
                        'pos_order_date' => null,
                    ]);
                }
                app(CustomerInvoiceService::class)->voidForCancelledSale($appendPriorSale->fresh(), $user);
            }
            $routeId = $this->resolveCheckoutRouteId($cart, $customerNum ? (int) $customerNum : null, $gate);
            app(UserMobileOrderScopeService::class)->assertCheckoutRoute($user, (string) $cart->channel, $routeId);

            $originalLineAmounts = $lines->map(fn ($line) => (float) ($line->amount ?? 0))->all();

            $prepared = app(MobileRouteMarkupCheckoutService::class)->prepareCheckoutLines(
                $cart,
                $lines,
                $routeId,
                $gate,
            );
            $lines = $prepared['lines'];
            if ($appendPriorSale) {
                $lines = $sameDayAppend->priorItemsAsCheckoutLines($appendPriorSale)
                    ->concat($lines)
                    ->values();
            }
            if (
                $lines->contains(fn ($line) => ($line->mixture_group_id ?? null) !== null)
                && ! filter_var($salesSettings['enable_product_mixtures'] ?? false, FILTER_VALIDATE_BOOLEAN)
            ) {
                throw new InvalidArgumentException(
                    'Product mixtures are not enabled for this organization.',
                );
            }

            $customSales = is_array($gate->organization()?->module_settings['sales'] ?? null)
                ? $gate->organization()->module_settings['sales']
                : [];
            $cashRound = in_array((string) $cart->channel, ['pos', 'backend', 'mobile'], true)
                && PosCashRoundingSettings::enabled($salesSettings, $customSales);
            if ($cashRound) {
                $lines = $lines->map(function ($line) {
                    $line->amount = PosCashRounding::roundLightStoresAmount((float) $line->amount);

                    return $line;
                });
            }

            if ($appendPriorSale) {
                $lineNet = round((float) $lines->sum('amount'), 2);
                $vat = round((float) $lines->sum('product_vat'), 2);
            } else {
                $lineNet = round((float) $lines->sum('amount'), 2);
                $vat = $cashRound
                    ? round((float) $lines->sum('product_vat'), 2)
                    : (float) ($input['total_vat'] ?? $prepared['total_vat']);
            }
            $isCredit = (bool) ($input['is_credit_sale'] ?? false);
            $payNow = (float) ($input['pay_now'] ?? 0);

            $orderDiscount = 0.0;
            $discountService = app(DiscountApprovalService::class);
            $salesChannel = (string) ($cart->channel ?? $cart->order_source ?? 'backend');
            if (! empty($salesSettings['enable_vouchers']) && $cart->discount_voucher_id) {
                $discountVoucher = Voucher::find($cart->discount_voucher_id);
                if ($discountVoucher && $discountVoucher->voucher_kind === 'discount') {
                    $orderDiscount = min(max(0, (float) ($cart->order_discount ?? 0)), $lineNet);
                }
            } elseif (
                $discountService->allowsOrderDiscount($salesSettings, $user, $salesChannel)
                || (
                    (float) ($cart->order_discount ?? 0) > 0.01
                    && $discountService->discountApprovalEnabled($salesSettings, $salesChannel)
                )
            ) {
                // Staff in approval mode cannot free-apply order discounts, but checkout must
                // keep the amount already stored on the cart for pending-approval sales.
                $orderDiscount = min(max(0, (float) ($cart->order_discount ?? 0)), $lineNet);
            }
            $scaled = CentrixSalesScope::scaleVatForOrderDiscount($lineNet, $vat, $orderDiscount);
            $orderDiscount = $scaled['order_discount'];
            $total = $scaled['order_total'];
            $vat = $scaled['total_vat'];

            if ($cashRound) {
                $roundedNet = 0.0;
                foreach ($lines as $line) {
                    $roundedNet += (float) $line->amount;
                }
                $total = PosCashRounding::roundLightStoresAmount(max(0, $roundedNet - $orderDiscount));
            }

            $mpesaOnCart = max(0, (float) ($cart->mpesa_payment_amount ?? 0));

            $voucherPayment = 0.0;
            if (! empty($salesSettings['enable_vouchers']) && $cart->payment_voucher_id) {
                $voucher = Voucher::find($cart->payment_voucher_id);
                if ($voucher) {
                    $voucherPayment = min(
                        max(0, (float) ($cart->voucher_payment_amount ?? 0)),
                        (float) $voucher->balance,
                        $total,
                    );
                }
            }

            $pointsPayment = 0.0;
            $loyaltyCardId = $cart->loyalty_card_id ? (int) $cart->loyalty_card_id : null;
            $pointsRedeemed = 0.0;
            if (! empty($salesSettings['enable_redeemable_points']) && $loyaltyCardId) {
                $card = LoyaltyCard::find($loyaltyCardId);
                if ($card) {
                    $remaining = max(0, $total - $voucherPayment);
                    $maxPointsCash = $this->pointsCashValue($salesSettings, (float) $card->points_balance);
                    $pointsPayment = min(
                        max(0, (float) ($cart->points_payment_amount ?? 0)),
                        $maxPointsCash,
                        $remaining,
                    );
                    $rate = max(0.0001, (float) ($salesSettings['point_cash_value'] ?? 1));
                    $pointsRedeemed = min((float) ($cart->points_redeemed ?? 0), $pointsPayment / $rate);
                } else {
                    $loyaltyCardId = null;
                }
            }

            $cashDue = max(0, $total - $appendPriorPaid - $voucherPayment - $pointsPayment - $mpesaOnCart);
            $isMobileChannel = (string) $cart->channel === 'mobile';
            $asMobilePendingOrder = false;
            $pendingMode = filter_var($salesSettings['as_mobile_new_order_pending'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $requestedPending = filter_var($input['save_as_pending_order'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $asMobileSession = $this->isCentrixAsMobileCheckoutSession($user);
            $asMobileCart = (string) $cart->channel === 'pos'
                && (string) ($cart->order_source ?? '') === 'mobile'
                && (string) ($input['sales_workspace'] ?? '') === 'centrix_as_mobile';
            $canParkNewOrder = (int) ($cart->superseded_sale_id ?? 0) === 0
                && ! filter_var($input['complete_existing_order'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $newUnpaidCheckout = $canParkNewOrder
                && $asMobileSession
                && $asMobileCart
                && filter_var($input['is_credit_sale'] ?? false, FILTER_VALIDATE_BOOLEAN)
                && (float) ($input['pay_now'] ?? 0) <= 0.01
                && empty($input['payment_splits'])
                && $mpesaOnCart <= 0.01;
            if ($pendingMode && $canParkNewOrder && ($requestedPending || $newUnpaidCheckout)) {
                if (! $asMobileSession || ! $asMobileCart) {
                    throw new InvalidArgumentException(
                        'Pending new orders are only available from Centrix AS Mobile.',
                    );
                }
                if ($mpesaOnCart > 0.01 || ! empty($input['payment_splits'])) {
                    throw new InvalidArgumentException('Pending orders cannot include payments.');
                }
                $asMobilePendingOrder = true;
                $input['save_only'] = true;
                $input['pay_now'] = 0;
                $input['amount_tendered'] = 0;
                $input['till_amount_due'] = 0;
                $input['deduct_stock'] = false;
                $input['submit_kra'] = false;
                $input['is_credit_sale'] = false;
                $input['status'] = 'pending';
                unset($input['payment_splits'], $input['payment_adjustments'], $input['payment_method_code']);
                $isCredit = false;
                $payNow = 0;
            }
            if ($asMobilePendingOrder && ($voucherPayment > 0.01 || $pointsPayment > 0.01)) {
                throw new InvalidArgumentException('Pending orders cannot include payments.');
            }
            $mobileCheckout = app(MobileCheckoutSettings::class);
            $mobileCheckout->applyCheckoutPolicy($salesSettings, $input, (string) $cart->channel);
            // Policy may force save_only / zero pay_now on the input array — refresh locals.
            $payNow = (float) ($input['pay_now'] ?? 0);
            $isCredit = (bool) ($input['is_credit_sale'] ?? false);
            $offlineOrder = filter_var($input['offline_order'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $orderChange = max(0, round((float) ($input['order_change'] ?? 0), 2));
            $amountTendered = max(0, round((float) ($input['amount_tendered'] ?? 0), 2));
            $tillAmountDue = max(0, round((float) ($input['till_amount_due'] ?? 0), 2));
            $splitTender = in_array((string) $cart->channel, ['pos', 'backend'], true)
                ? round(array_sum(array_column(
                    $this->normalizeCheckoutPaymentSplits($input['payment_splits'] ?? null),
                    'amount',
                )), 2)
                : 0.0;
            $tillTender = max($payNow, $amountTendered, round($payNow + $orderChange, 2), $splitTender);
            $allowPartialPayment = filter_var(
                $input['allow_partial_payment'] ?? false,
                FILTER_VALIDATE_BOOLEAN,
            );
            if ($allowPartialPayment) {
                $loginChannel = strtolower(trim((string) ($user->currentAccessToken()?->login_channel ?? '')));
                $partialCustomer = $customerNum
                    ? Customer::query()
                        ->where('organization_id', $user->organization_id)
                        ->where('customer_num', (int) $customerNum)
                        ->whereNull('deleted_at')
                        ->whereIn('customer_type', ['regular', 'debtor'])
                        ->exists()
                    : false;
                if (
                    $loginChannel !== UserLoginChannelService::CENTRIX_AS_MOBILE
                    || (string) $cart->channel !== 'pos'
                    || (string) ($input['sales_workspace'] ?? '') !== 'centrix_as_mobile'
                    || ! filter_var($salesSettings['allow_credit_pay_now'] ?? false, FILTER_VALIDATE_BOOLEAN)
                    || ! filter_var($salesSettings['enable_shop_debtors'] ?? true, FILTER_VALIDATE_BOOLEAN)
                    || ! filter_var($salesSettings['enable_credit_payment'] ?? true, FILTER_VALIDATE_BOOLEAN)
                    || ! $partialCustomer
                ) {
                    throw new InvalidArgumentException(
                        'Partial POS payments require Centrix AS Mobile, an enabled debtors/credit setup, and a saved credit customer.',
                    );
                }
                if ($tillTender <= 0.01 || $cashDue <= 0.01 || $tillTender + 0.01 >= $cashDue) {
                    throw new InvalidArgumentException(
                        'Enter a payment greater than zero and less than the remaining amount due.',
                    );
                }
                $isCredit = true;
                $input['is_credit_sale'] = true;
            }

            $adjustmentRows = $this->normalizeCheckoutPaymentAdjustments($input['payment_adjustments'] ?? null);
            // Previous-order edits rebuild net tenders from the superseded sale. Ordinary
            // edits preserve prior payments; explicit pending-order completion adds checkout tenders.
            $isPreviousOrderEditSettlement = (int) ($cart->superseded_sale_id ?? 0) > 0
                && $appendPriorSale === null;
            $priorSaleMeta = is_array($priorSale?->fulfillment_meta) ? $priorSale->fulfillment_meta : [];
            $canCompleteAsMobilePendingOrder = $isPreviousOrderEditSettlement
                && (string) ($cart->channel ?? '') === 'pos'
                && (string) ($cart->order_source ?? '') === 'mobile'
                && (string) ($priorSale?->status ?? '') === 'pending'
                && ! empty($priorSaleMeta['as_mobile_pending_order'])
                && $this->isCentrixAsMobileCheckoutSession($user)
                && (string) ($input['sales_workspace'] ?? '') === 'centrix_as_mobile';
            $completeExistingOrder = filter_var(
                $input['complete_existing_order'] ?? false,
                FILTER_VALIDATE_BOOLEAN,
            );
            $partialPendingCompletion = $allowPartialPayment
                && $isCredit
                && $canCompleteAsMobilePendingOrder;
            if (
                $completeExistingOrder
                && (
                    ! $isPreviousOrderEditSettlement
                    || (
                        (string) $cart->channel !== 'mobile'
                        && ! $canCompleteAsMobilePendingOrder
                    )
                    || ($isCredit && ! $partialPendingCompletion)
                    || ! empty($input['save_only'])
                )
            ) {
                throw new InvalidArgumentException(
                    'Only a restored pending mobile order can be completed through POS checkout.',
                );
            }
            $checkoutPaymentSplits = [];

            // Till cashiers may open Invoice (I) then change mind and pay Cash/M-Pesa/bank
            // in full. Client pay_now covering the bill means this is not a credit sale —
            // never book A/R from a stale is_credit_sale flag.
            if (
                $isCredit
                && ! $allowPartialPayment
                && empty($input['save_only'])
                && in_array((string) $cart->channel, ['pos', 'backend'], true)
                && ! $isPreviousOrderEditSettlement
            ) {
                $clientTenderTowardBill = round(
                    $appendPriorPaid
                        + max($tillTender, (float) ($input['pay_now'] ?? 0))
                        + $voucherPayment
                        + $pointsPayment
                        + $mpesaOnCart,
                    2,
                );
                if (
                    ($total > 0.01 && $clientTenderTowardBill + 0.01 >= $total)
                    || ($tillAmountDue > 0.01 && $tillTender + 0.01 >= $tillAmountDue)
                ) {
                    $isCredit = false;
                }
            }

            if (! $isCredit && $payNow <= 0 && $cashDue > 0 && empty($input['save_only']) && ! $isPreviousOrderEditSettlement) {
                if ($isMobileChannel) {
                    if ($mobileCheckout->shouldDefaultMobileSaveOnly(
                        $salesSettings,
                        (string) $cart->channel,
                        false,
                    )) {
                        $input['save_only'] = true;
                    } elseif ($mobileCheckout->requiresPaymentAtCheckout($salesSettings, (string) $cart->channel)) {
                        throw new InvalidArgumentException(
                            'Enter payment details to complete this order.',
                        );
                    } else {
                        $input['save_only'] = true;
                    }
                } else {
                    $payNow = $cashDue;
                }
            }
            $tillTender = max($tillTender, $payNow, $amountTendered, round($payNow + $orderChange, 2));
            if ($isPreviousOrderEditSettlement) {
                $priorForSettlement = Sale::query()->find((int) $cart->superseded_sale_id);
                $priorPaid = 0.0;
                if ($priorForSettlement) {
                    // Pending mobile orders can carry a stale amount_paid equal to the
                    // bill even though nothing was collected. Trust payment rows.
                    $priorPaid = ($completeExistingOrder && $canCompleteAsMobilePendingOrder)
                        ? round((float) $priorForSettlement->payments()->sum('amount'), 2)
                        : round((float) ($priorForSettlement->amount_paid ?? 0), 2);
                }
                $priorTotal = $priorForSettlement
                    ? round((float) ($priorForSettlement->order_total ?? 0), 2)
                    : 0.0;
                $priorFullyPaid = $priorPaid > 0.01 && $priorPaid + 0.01 >= $priorTotal;

                if ($completeExistingOrder) {
                    $payNow = min($tillTender, max(0, $total - $priorPaid));
                    $amountPaid = round(min($total, $priorPaid + $payNow), 2);
                } else {
                    $payNow = 0;
                    // Preserve prior payment on save-only edits. Reconcile any explicit
                    // return/top-up adjustments without treating checkout tenders as adjustments.
                    $adjustmentRows = $this->reconcilePreviousOrderEditAdjustments(
                        $adjustmentRows,
                        $priorTotal,
                        $total,
                        (string) ($input['payment_method_code'] ?? $priorForSettlement?->payment_method_code ?? 'CASH'),
                    );
                    $adjustmentNet = 0.0;
                    foreach ($adjustmentRows as $row) {
                        $amt = round((float) ($row['amount'] ?? 0), 2);
                        if ($amt <= 0) {
                            continue;
                        }
                        if (($row['adjustment_type'] ?? '') === 'return') {
                            $adjustmentNet -= $amt;
                        } else {
                            $adjustmentNet += $amt;
                        }
                    }

                    if ($priorFullyPaid) {
                        $amountPaid = $total;
                    } else {
                        $amountPaid = round(min(max(0, $priorPaid + $adjustmentNet), $total), 2);
                    }
                    // External POS / backoffice till edits settle the revised bill unless
                    // they are explicitly saved as credit.
                    if (
                        ! $isCredit
                        && empty($input['save_only'])
                        && in_array((string) $cart->channel, ['pos', 'backend'], true)
                    ) {
                        $amountPaid = $total;
                    }
                }
            } elseif (
                ! empty($input['save_only'])
            ) {
                // Save order: never invent new tenders. Keep same-day append prior paid only.
                $payNow = 0;
                $voucherPayment = 0.0;
                $pointsPayment = 0.0;
                $pointsRedeemed = 0.0;
                $mpesaOnCart = 0.0;
                $amountPaid = $appendPriorPaid;
            } elseif (
                $isCredit
                && $allowPartialPayment
                && in_array((string) $cart->channel, ['pos', 'backend'], true)
                && ! $isPreviousOrderEditSettlement
            ) {
                $payNow = min($tillTender, $cashDue);
                $amountPaid = $appendPriorPaid + $payNow + $voucherPayment + $pointsPayment + $mpesaOnCart;
            } elseif (
                $isCredit
                && empty($input['save_only'])
                && in_array((string) $cart->channel, ['pos', 'backend'], true)
                && ! $isPreviousOrderEditSettlement
            ) {
                // External POS / Create order: credit is only via the credit customer
                // field (I). Always fully unpaid — tenders are ignored. Partial collect
                // is backoffice Collect payment only (allow_credit_pay_now).
                if (! $customerNum) {
                    throw new InvalidArgumentException(
                        'Credit sales require selecting a credit customer.',
                    );
                }
                $payNow = 0;
                unset($input['payment_splits']);
                $amountPaid = $appendPriorPaid;
            } elseif (
                ! $isCredit
                && empty($input['save_only'])
                && in_array((string) $cart->channel, ['pos', 'backend'], true)
            ) {
                // Cash / M-Pesa / bank / cheque (anything except credit input): must cover
                // the bill. Reject intentional underpay — do not invent a "paid" sale.
                // Till tenders are often capped in pay_now (bill total) with change in
                // order_change — e.g. KES 3690 due, KES 3700 cash, KES 10 change. KRA
                // server-first checkout can reprice a few shillings above the till; that
                // overpay must still count as full payment.
                $clientPaid = round(
                    $appendPriorPaid + min($tillTender, $cashDue) + $voucherPayment + $pointsPayment + $mpesaOnCart,
                    2,
                );
                if ($total > 0.01 && $clientPaid + 0.01 < $total) {
                    // Offline / local-first uploads already printed a paid till receipt.
                    // Cart reprice or a pending-sync edit can leave pay_now below the new
                    // total — settle in full instead of rejecting a sale the cashier already took.
                    $cashierSeenDue = $cashRound
                        ? PosCashRounding::orderTotalFromLineAmounts($originalLineAmounts)
                        : round(array_sum($originalLineAmounts), 2);
                    $cashierSeenDue = max(
                        0,
                        round(
                            $cashierSeenDue - $orderDiscount - $appendPriorPaid - $voucherPayment - $pointsPayment - $mpesaOnCart,
                            2,
                        ),
                    );
                    $seenDue = max($cashierSeenDue, $tillAmountDue);
                    // till_amount_due may lag a few shillings behind a KRA server-first
                    // reprice — allow that band only when the cashier still covered the
                    // till due. Never accept half-bill stale confirm totals, and never
                    // accept intentional under-tender vs the till bill.
                    $repriceSlack = 10.01;
                    $paidTillBill = (
                        $tillAmountDue > 0.01
                        && abs($tillAmountDue - $total) <= $repriceSlack
                        && $tillTender + 0.01 >= $tillAmountDue
                    ) || (
                        $seenDue > 0.01
                        && abs($seenDue - $total) <= $repriceSlack
                        && $tillTender + 0.01 >= $seenDue
                    );
                    if ($offlineOrder || $paidTillBill) {
                        $payNow = $cashDue;
                        unset($input['payment_splits']);
                    } else {
                        throw new InvalidArgumentException(
                            'Full payment required for Cash, M-Pesa, bank, and cheque sales. Select a credit customer (I) to save as fully unpaid.',
                        );
                    }
                }
                $payNow = $cashDue;
                $amountPaid = $appendPriorPaid + $payNow + $voucherPayment + $pointsPayment + $mpesaOnCart;
            } else {
                $payNow = min($payNow, $cashDue);
                $amountPaid = $appendPriorPaid + $payNow + $voucherPayment + $pointsPayment + $mpesaOnCart;
            }
            if (! $customerNum && $loyaltyCardId) {
                $customerNum = LoyaltyCard::find($loyaltyCardId)?->customer_num;
            }

            // Final till guard: any fully settled POS/backend sale is never credit A/R.
            // Covers I→C/M/E/K where the client still sent is_credit_sale=true.
            if (
                $isCredit
                && empty($input['save_only'])
                && in_array((string) $cart->channel, ['pos', 'backend'], true)
                && ! $isPreviousOrderEditSettlement
                && $total > 0.01
                && $amountPaid + 0.01 >= $total
            ) {
                $isCredit = false;
            }

            if (
                $isCredit
                && empty($input['save_only'])
                && in_array((string) $cart->channel, ['pos', 'backend'], true)
                && ! $isPreviousOrderEditSettlement
                && (
                    ($salesSettings['enable_shop_debtors'] ?? true) === false
                    || ($salesSettings['enable_credit_payment'] ?? true) === false
                )
            ) {
                throw new InvalidArgumentException(
                    'Credit sales are disabled for this organization.',
                );
            }

            $workflow = OrderWorkflowService::forGate($gate);
            $channelWorkflow = $workflow->forChannel($cart->channel);
            $paymentMethodCode = (string) ($input['payment_method_code'] ?? 'CASH');
            if (
                ! $isCredit
                && strtoupper($paymentMethodCode) === 'CREDIT'
                && empty($input['save_only'])
            ) {
                // Fully paid till sale with a stale CREDIT method (I then C/M/E/K) —
                // settle as cash, do not reject the checkout.
                if (
                    in_array((string) $cart->channel, ['pos', 'backend'], true)
                    && $amountPaid + 0.01 >= $total
                    && $total > 0.01
                ) {
                    $paymentMethodCode = 'CASH';
                } else {
                    throw new InvalidArgumentException(
                        'Credit payment method requires a credit customer sale.',
                    );
                }
            }

            $isDeliveryOrder = filter_var($input['delivery_order'] ?? false, FILTER_VALIDATE_BOOLEAN);
            if ($isDeliveryOrder) {
                if (! (bool) ($salesSettings['sales_rep_stock_enabled'] ?? false)) {
                    throw new InvalidArgumentException(
                        'Delivery orders are available when Distribute Stocks to Sales is enabled.',
                    );
                }
                if ($lines->contains(fn ($line) => (int) ($line->serial_unit_id ?? 0) > 0)) {
                    throw new InvalidArgumentException(
                        'IMEI products must be sold and completed. They cannot be saved as a delivery order.',
                    );
                }
                $input['save_only'] = true;
                $input['deduct_stock'] = false;
                $input['submit_kra'] = false;
                $isCredit = false;
                $payNow = 0;
                $amountPaid = 0;
            }

            // Non-credit POS sales are always fully paid (never partial / unpaid).
            if (
                ! $isCredit
                && empty($input['save_only'])
                && in_array((string) $cart->channel, ['pos', 'backend'], true)
                && ! $isPreviousOrderEditSettlement
            ) {
                $amountPaid = $total;
            }

            // Save-only always uses the configured save status — never "partially paid"
            // just because a same-day append retained prior tenders or the cart had stale STK.
            $isSaveOnly = ! empty($input['save_only']) && ! $isPreviousOrderEditSettlement;
            if ($asMobilePendingOrder) {
                $orderStatus = 'pending';
            } elseif ($isSaveOnly) {
                $requested = isset($input['status']) && is_string($input['status']) ? $input['status'] : null;
                if ($requested === 'held') {
                    $orderStatus = 'held';
                } else {
                    $orderStatus = $workflow->resolveSaveStatus($cart->channel);
                }
            } elseif (! empty($input['save_only']) && $isPreviousOrderEditSettlement) {
                // Previous-order edit saved without collecting payment — use save status
                // (do not jump to checkout.partial from retained prior tenders alone).
                $requested = isset($input['status']) && is_string($input['status']) ? $input['status'] : null;
                if ($requested === 'held') {
                    $orderStatus = 'held';
                } else {
                    $orderStatus = $workflow->resolveSaveStatus($cart->channel);
                }
            } elseif ($amountPaid > 0.01 || $payNow > 0 || $isCredit) {
                $orderStatus = $workflow->resolveCheckoutStatus(
                    $cart->channel,
                    $isCredit,
                    $amountPaid,
                    $total,
                    $paymentMethodCode,
                    $allowPartialPayment,
                );
            } elseif (isset($input['status']) && is_string($input['status'])) {
                if ($input['status'] === 'held') {
                    throw new InvalidArgumentException('Held status is only allowed when holding an order (save_only).');
                }
                $orderStatus = $workflow->pickEnabledStatus($input['status'], $channelWorkflow);
            } else {
                $orderStatus = $workflow->resolveSaveStatus($cart->channel);
            }

            if ($completeExistingOrder) {
                if (! $allowPartialPayment && $amountPaid + 0.01 < $total) {
                    throw new InvalidArgumentException(
                        'Full payment is required to complete this order.',
                    );
                }
                if (! $workflow->isAllowedStatus('completed', $cart->channel)) {
                    throw new InvalidArgumentException(
                        'The completed order status is not enabled for this organization.',
                    );
                }
                $orderStatus = 'completed';
            }

            if (! $asMobilePendingOrder && ! $workflow->isAllowedStatus($orderStatus, $cart->channel)) {
                throw new InvalidArgumentException("Status [{$orderStatus}] is not allowed for this channel.");
            }

            if ($orderStatus === 'cancelled') {
                throw new InvalidArgumentException('Checkout cannot create a cancelled order.');
            }

            $discountApproval = app(DiscountApprovalService::class);
            $pendingDiscountApproval = $discountApproval->checkoutRequiresPendingApproval($cart, $user, $gate);
            if ($pendingDiscountApproval) {
                $orderStatus = 'pending_approval';
            }

            // Held/draft parks use their own hold sequence — never consume Cash Sales #.
            // Resolve float first so offline sync (closed→open remapping) scopes Cash Sales #
            // to the session that will actually be stamped on the sale.
            $floatSessionId = FloatSessionValidator::forUser($user)->resolveForCheckout($cart, $user, $input);
            if ($floatSessionId) {
                $input['float_session_id'] = $floatSessionId;
                if (
                    \App\Models\TemporaryCart::temporaryCartsHaveFloatSessionColumn()
                    && (int) ($cart->float_session_id ?? 0) !== (int) $floatSessionId
                ) {
                    $cart->float_session_id = $floatSessionId;
                    $cart->save();
                }
            }

            $posOrderFields = in_array($orderStatus, ['held', 'draft'], true)
                ? []
                : $this->resolvePosDailyOrderFields($cart, $user, $input, $cashierId);

            $creditBalance = $isCredit ? max(0, $total - $amountPaid) : 0;
            CustomerCreditLimit::assertCreditSaleAllowed(
                $customerNum ? (int) $customerNum : null,
                $creditBalance,
                $isCredit,
                (int) $user->organization_id,
            );

            $customer = $customerNum
                ? app(UserMobileOrderScopeService::class)->findCheckoutCustomer(
                    $user,
                    (int) $customerNum,
                    (string) $cart->channel,
                )
                : null;
            $locationMeta = app(MobileCheckoutLocationService::class)->assertCheckoutLocation(
                (string) $cart->channel,
                $salesSettings,
                $customer,
                $input,
            );

            $customerNameOverride = $customer
                ? trim((string) ($customer->customer_name ?? ''))
                : trim((string) ($input['customer_name_override'] ?? ''));

            // Previous-order edit / offline sync: TemporaryCart has no customer columns, so
            // restore the buyer from the sale being superseded when the request omitted them.
            // Also keep the original salesperson (cashier_id) — mobile KPIs filter by
            // cashier_id, so office/POS edits must not reattribute the order to the editor.
            if (
                ($customerNum === null || $customerNameOverride === '')
                && $priorSale
            ) {
                    if ($customerNum === null && $priorSale->customer_num) {
                        $customerNum = (int) $priorSale->customer_num;
                        $customer = app(UserMobileOrderScopeService::class)->findCheckoutCustomer(
                            $user,
                            (int) $customerNum,
                            (string) $cart->channel,
                        );
                        if ($customer) {
                            $customerNameOverride = trim((string) ($customer->customer_name ?? ''));
                        }
                    }
                    if ($customerNameOverride === '') {
                        $fromPrior = trim((string) ($priorSale->customer_name_override ?? ''));
                        if ($fromPrior === '') {
                            $priorSale->loadMissing('customer:customer_num,customer_name,organization_id');
                            $fromPrior = trim((string) ($priorSale->customer?->customer_name ?? ''));
                        }
                        if ($fromPrior !== '') {
                            $customerNameOverride = $fromPrior;
                    }
                }
            }

            $fulfillmentMeta = $locationMeta !== [] ? ['location_check' => $locationMeta] : [];
            $customerPhone = trim((string) ($input['customer_phone'] ?? ''));
            if ($customerPhone !== '') {
                $fulfillmentMeta['customer_phone_override'] = $customerPhone;
            }
            if ($prepared['meta'] !== null) {
                $fulfillmentMeta['route_markup'] = $prepared['meta'];
            }
            if ($assignedRepId !== null && $assignedRepId !== (int) $user->id) {
                $fulfillmentMeta['sold_on_behalf_of_user_id'] = $assignedRepId;
                $fulfillmentMeta['sold_on_behalf_by_user_id'] = (int) $user->id;
            }
            if ($priorSale) {
                $fulfillmentMeta['supersedes_sale_id'] = (int) $priorSale->id;
                $fulfillmentMeta['pos_edit'] = true;
                $fulfillmentMeta['edited_by'] = (int) $user->id;
            }
            if ($appendPriorSale) {
                $fulfillmentMeta['same_day_customer_append'] = true;
                $fulfillmentMeta['appended_to_sale_id'] = (int) $appendPriorSale->id;
            }
            if ($asMobilePendingOrder) {
                $fulfillmentMeta['as_mobile_pending_order'] = true;
            }
            if (! empty($input['sales_workspace'])) {
                $fulfillmentMeta['sales_workspace'] = (string) $input['sales_workspace'];
            }
            if ($isDeliveryOrder) {
                $fulfillmentMeta['delivery_order'] = true;
                $fulfillmentMeta['delivery_status'] = 'pending';
            }
            $fulfillmentMeta = app(PosOfflineCheckoutIdempotency::class)->stampFulfillmentMeta(
                $fulfillmentMeta,
                $input,
            );
            // Mobile confirmation does not need AR/loyalty inline — SaleObserver + settle
            // finish after the HTTP response via CheckoutFinalizationService.
            if (
                $isMobileChannel
                && ! $asMobilePendingOrder
                && ! in_array($orderStatus, ['held', 'draft', 'pending_approval'], true)
            ) {
                $fulfillmentMeta['mobile_deferred_ar'] = true;
                $txTiming['deferred_ar'] = true;
            }

            $sale = $this->createSaleWithOrderNum($orderNum, [
                'order_num' => $orderNum,
                'pos_order_num' => $posOrderFields['pos_order_num'] ?? null,
                'pos_order_date' => $posOrderFields['pos_order_date'] ?? null,
                'branch_id' => $cart->branch_id ?? $user->branch_id,
                'organization_id' => $user->organization_id,
                'channel' => $cart->channel,
                'order_source' => $cart->order_source ?? $cart->channel,
                'till_id' => $cart->till_id,
                'float_session_id' => $floatSessionId,
                'cashier_id' => $cashierId,
                'customer_num' => $customerNum,
                'customer_name_override' => $customerNameOverride !== '' ? $customerNameOverride : null,
                'route_id' => $routeId,
                'status' => $orderStatus,
                'total_vat' => $vat,
                'order_total' => $total,
                'order_discount' => $orderDiscount,
                'voucher_payment_amount' => $voucherPayment,
                'points_payment_amount' => $pointsPayment,
                'loyalty_card_id' => $loyaltyCardId,
                'payment_method_code' => $isSaveOnly
                    ? null
                    : ($input['payment_method_code'] ?? 'CASH'),
                'is_credit_sale' => $isCredit ? 1 : 0,
                // Non-credit External POS / backoffice till sales are always fully paid.
                'payment_status' => (
                    ! $isCredit
                    && empty($input['save_only'])
                    && in_array((string) $cart->channel, ['pos', 'backend'], true)
                )
                    ? 'paid'
                    : $this->derivePaymentStatus($total, $amountPaid),
                'amount_paid' => $amountPaid,
                'completed_at' => null,
                'fulfillment_meta' => $fulfillmentMeta !== [] ? $fulfillmentMeta : null,
                '__lock_pos_ticket' => ! empty($posOrderFields['__lock_pos_ticket']),
            ], (int) $user->organization_id);
            if ($workflow->isTerminalStatus($orderStatus, (string) $cart->channel)) {
                $clientCompleted = $this->resolveOfflineClientCompletedAt($input);
                if ($clientCompleted !== null) {
                    $sale->forceFill([
                        'created_at' => $clientCompleted,
                        'completed_at' => $clientCompleted,
                    ])->save();
                } else {
                    $sale->update(['completed_at' => now()]);
                    // Keep the original sale day on the rep's mobile dashboard after an edit.
                    if ($priorSale?->created_at) {
                        $sale->forceFill([
                            'created_at' => $priorSale->created_at,
                        ])->save();
                }
                }
            } elseif ($priorSale?->created_at) {
                $sale->forceFill([
                    'created_at' => $priorSale->created_at,
                ])->save();
            }

            $deductStockRequested = (bool) ($input['deduct_stock'] ?? true);
            $shouldDeductNow = $deductStockRequested
                && $gate->shouldDeductStockAtCheckout($workflow, $orderStatus, (string) $cart->channel);
            // Ledger posting is deferred after the HTTP response. Keep soft holds so
            // available stock stays blocked (same as cart reservations) until then.
            $pendingStockDeduct = $shouldDeductNow;

            // Close the setup prefix (everything from the cart lock to here) so the log
            // separates pre-items setup work from the timed items/stock/payments phases.
            // Note: setup_ms is a wall-clock span that CONTAINS append_ms (prior-sale tender
            // copy runs within it), so do not add setup_ms and append_ms together — append_ms
            // is a nested breakdown of part of setup_ms.
            $txTiming['setup_ms'] = (int) round((microtime(true) - $setupStarted) * 1000);

            $itemsStarted = microtime(true);
            $saleItemRows = [];
            foreach ($lines->values() as $i => $line) {
                $code = trim((string) $line->product_code);
                $product = $productsByCode->get(strtolower($code));
                $snapshottedName = trim((string) ($line->product_name ?? ''));
                if ($snapshottedName === '') {
                    $snapshottedName = trim((string) ($product?->product_name ?? ''));
                }
                if ($snapshottedName === '') {
                    $snapshottedName = $code;
                }
                $serviceLaborerId = ($line->service_laborer_id ?? null) !== null
                    ? (int) $line->service_laborer_id
                    : null;
                $legacyServiceLaborerId = ($line->service_laborer_employee_id ?? null) !== null
                    ? (int) $line->service_laborer_employee_id
                    : null;
                $serviceLaborerName = null;
                $resolvedCasuals = null;
                $serviceComponentsUsed = $line->service_components_used ?? null;
                $serviceExpenses = $line->service_expenses ?? null;
                if ($product?->is_service) {
                    $casualPay = app(\App\Services\Sales\ServiceCasualPayService::class);
                    $casualPay->assertSingleServiceQuantity((float) $line->quantity);
                    if (! $gate->serviceSalesEnabled()) {
                        throw ValidationException::withMessages([
                            'service_laborer_id' => ['Services and labourer sales are not enabled for this organization.'],
                        ]);
                    }
                    $lineInput = [
                        'service_casuals' => $line->service_casuals ?? $line->service_casual_assignments ?? null,
                    ];
                    $casualAssignments = $casualPay->assignmentsFromInput($lineInput, $serviceLaborerId);
                    if ($casualAssignments === [] && $serviceLaborerId === null && $legacyServiceLaborerId === null) {
                        throw ValidationException::withMessages([
                            'service_laborer_id' => ['Select a registered casual for each service.'],
                        ]);
                    }
                    $resolvedCasuals = null;
                    if ($casualAssignments !== []) {
                        if ($sale->branch_id === null) {
                            throw ValidationException::withMessages([
                                'service_laborer_id' => ['A sale branch is required for service casual assignment.'],
                            ]);
                        }
                        $legacyServiceLaborerId = null;
                        $resolvedCasuals = $casualPay->resolveSaleAssignments(
                            $product,
                            (int) $sale->organization_id,
                            (int) $sale->branch_id,
                            (float) $line->quantity,
                            $casualAssignments,
                            (float) $line->unit_price,
                        );
                        $serviceLaborerId = $resolvedCasuals[0]['service_laborer_id'];
                        $serviceLaborerName = collect($resolvedCasuals)->pluck('full_name')->implode(', ');
                    } elseif ($serviceLaborerId !== null) {
                        if ($sale->branch_id === null) {
                            throw ValidationException::withMessages([
                                'service_laborer_id' => ['A sale branch is required for service labourer assignment.'],
                            ]);
                        }
                        $legacyServiceLaborerId = null;
                        $laborer = ServiceLaborer::query()
                            ->whereKey($serviceLaborerId)
                            ->where('organization_id', $sale->organization_id)
                            ->where('is_active', true)
                            ->where(function ($query) use ($sale): void {
                                $query->where('is_org_wide', true)
                                    ->orWhereHas(
                                        'branches',
                                        fn ($query) => $query->where('branches.id', (int) $sale->branch_id),
                                    );
                            })
                            ->first();
                        if (! $laborer) {
                            throw ValidationException::withMessages([
                                'service_laborer_id' => ['Choose an active labourer assigned to this sale branch.'],
                            ]);
                        }
                        $serviceLaborerName = $laborer->full_name;
                    } else {
                        $laborerQuery = Employee::query()
                            ->whereKey($legacyServiceLaborerId)
                            ->where('organization_id', $sale->organization_id)
                            ->where('is_active', true)
                            ->where('employment_status', 'active')
                            ->where('is_driving_school_staff', false);
                        if ($sale->branch_id !== null) {
                            $laborerQuery->where(function ($scope) use ($sale): void {
                                $scope->whereNull('branch_id')
                                    ->orWhere('branch_id', $sale->branch_id);
                            });
                        } else {
                            $laborerQuery->whereNull('branch_id');
                        }
                        $legacyLaborer = $laborerQuery->first();
                        if (! $legacyLaborer) {
                            throw ValidationException::withMessages([
                                'service_laborer_employee_id' => ['Choose an active labourer assigned to this organization and branch.'],
                            ]);
                        }
                        $serviceLaborerName = $legacyLaborer->full_name;
                    }
                } else {
                    $serviceLaborerId = null;
                    $legacyServiceLaborerId = null;
                }

                $saleItemRows[] = [
                    'sale_id' => $sale->id,
                    'product_code' => $line->product_code,
                    'product_name' => $snapshottedName,
                    // Always renumber — cart line_no can collide under concurrent POS adds.
                    'line_no' => $i + 1,
                    'item_code' => (string) ($i + 1),
                    'quantity' => $line->quantity,
                    'uom' => $line->uom,
                    'retail_measure_level' => $line->retail_measure_level ?? null,
                    'price_basis' => $line->price_basis ?? null,
                    'selling_price' => $line->unit_price,
                    'display_unit_price' => $line->display_unit_price !== null
                        ? (float) $line->display_unit_price
                        : null,
                    'discount_given' => (float) ($line->discount_given ?? 0),
                    'product_vat' => $line->product_vat ?? 0,
                    'amount' => $line->amount,
                    'on_wholesale_retail' => $line->on_wholesale_retail,
                    'mixture_group_id' => $line->mixture_group_id ?? null,
                    'mixture_group_label' => $line->mixture_group_label ?? null,
                    'serial_unit_id' => ($line->serial_unit_id ?? null) !== null
                        ? (int) $line->serial_unit_id
                        : null,
                    'service_laborer_employee_id' => $legacyServiceLaborerId,
                    'service_laborer_id' => $serviceLaborerId,
                    'service_laborer_name' => $serviceLaborerName,
                    'service_casual_assignments' => $resolvedCasuals !== null
                        ? json_encode($resolvedCasuals, JSON_THROW_ON_ERROR)
                        : null,
                    'service_components_used' => $serviceComponentsUsed !== null
                        ? json_encode($serviceComponentsUsed, JSON_THROW_ON_ERROR)
                        : null,
                    'service_expenses' => $product?->is_service && $serviceExpenses !== null
                        ? json_encode(
                            app(\App\Services\Sales\ServiceExpenseNormalizer::class)->normalize($product, [
                                'service_expenses' => $serviceExpenses,
                                'service_casuals' => $resolvedCasuals
                                    ?? $line->service_casuals
                                    ?? $line->service_casual_assignments
                                    ?? null,
                                'service_laborer_id' => $serviceLaborerId,
                            ]) ?? [],
                            JSON_THROW_ON_ERROR,
                        )
                        : ($serviceExpenses !== null
                            ? json_encode($serviceExpenses, JSON_THROW_ON_ERROR)
                            : null),
                ];
            }
            if ($saleItemRows !== []) {
                // Chunk large carts — one INSERT is far cheaper than N Eloquent creates.
                foreach (array_chunk($saleItemRows, 100) as $chunk) {
                    SaleItem::insert($chunk);
                }
                if (! $isDeliveryOrder) {
                    $this->recordIntermediarySettlementSnapshot(
                        $sale,
                        $user,
                        $cashierId,
                        $lines,
                        $productsByCode,
                    );
                }
                app(\App\Services\Inventory\SerializedInventoryService::class)
                    ->reserveSaleUnits($sale, $user);
            }
            $txTiming['items_ms'] = (int) round((microtime(true) - $itemsStarted) * 1000);
            $txTiming['line_count'] = count($saleItemRows);

            if ($appendPriorSale) {
                $this->copyPriorSalePaymentsToSale($appendPriorSale, $sale, $floatSessionId);
            }

            if (! $isDeliveryOrder && ($pendingStockDeduct || $gate->shouldHoldStockOnCheckout($workflow, $orderStatus, (string) $cart->channel))) {
                $stockStarted = microtime(true);
                // Mobile: reclaim soft-expired cart holds before the release pass so
                // field carts transfer instead of taking the slow re_reserve path.
                $this->reviveSoftExpiredCartHoldsForCheckout((int) $cart->id, (string) $cart->channel);
                // Drop timed-out cart holds before deciding transfer vs re-reserve.
                $this->releaseExpiredReservations((int) $cart->id);
                $hasActiveCartHolds = $this->activeStockReservationQuery()
                    ->where('cart_id', $cart->id)
                    ->exists();
                if ($hasActiveCartHolds) {
                    $txTiming['stock_path'] = 'transfer';
                    $this->transferCartReservationsToSale((int) $cart->id, (int) $sale->id);
                    $this->reserveSaleServiceComponentStock(
                        $sale->fresh(['items']),
                        $user,
                        $gate,
                    );
                } else {
                    // Re-check live available stock (blocks oversell when holds expired).
                    $txTiming['stock_path'] = 're_reserve';
                    $this->reserveSaleStockIfNeeded($sale->fresh(['items']), $user, $gate);
                }
                if ($pendingStockDeduct) {
                    $meta = is_array($sale->fulfillment_meta) ? $sale->fulfillment_meta : [];
                    $meta['pending_stock_deduct'] = true;
                    $sale->update(['fulfillment_meta' => $meta]);
                }
                $txTiming['stock_ms'] = (int) round((microtime(true) - $stockStarted) * 1000);
            } else {
                $txTiming['stock_path'] = 'release';
                $this->releaseCartReservations($cart->id);
            }

            $paymentsStarted = microtime(true);

            if ($voucherPayment > 0 && $cart->payment_voucher_id) {
                $voucher = Voucher::lockForUpdate()->find($cart->payment_voucher_id);
                if ($voucher) {
                    $method = PaymentMethod::where('method_code', 'VOUCHER')->first();
                    if ($method) {
                        SalePayment::create([
                            'sale_id' => $sale->id,
                            'float_session_id' => $floatSessionId,
                            'payment_method_id' => $method->id,
                            'amount' => $voucherPayment,
                            'reference_number' => $voucher->voucher_code,
                            'paid_at' => $input['payment_date'] ?? now(),
                        ]);
                    }
                    $voucher->update([
                        'balance' => max(0, (float) $voucher->balance - $voucherPayment),
                        'redemption_count' => (int) $voucher->redemption_count + 1,
                    ]);
                }
            }

            if ($orderDiscount > 0 && $cart->discount_voucher_id) {
                $discountVoucher = Voucher::lockForUpdate()->find($cart->discount_voucher_id);
                if ($discountVoucher && $discountVoucher->voucher_kind === 'discount') {
                    $discountVoucher->update([
                        'redemption_count' => (int) $discountVoucher->redemption_count + 1,
                    ]);
                }
            }

            if ($pointsPayment > 0 && $loyaltyCardId) {
                $card = LoyaltyCard::lockForUpdate()->find($loyaltyCardId);
                if ($card) {
                    $method = PaymentMethod::where('method_code', 'POINTS')->first();
                    if ($method) {
                        SalePayment::create([
                            'sale_id' => $sale->id,
                            'float_session_id' => $floatSessionId,
                            'payment_method_id' => $method->id,
                            'amount' => $pointsPayment,
                            'reference_number' => $card->card_number,
                            'paid_at' => $input['payment_date'] ?? now(),
                        ]);
                    }
                    $card->update([
                        'points_balance' => max(0, (float) $card->points_balance - $pointsRedeemed),
                    ]);
                }
            }

            if ($payNow > 0) {
                $splits = $this->normalizeCheckoutPaymentSplits($input['payment_splits'] ?? null);
                $mpesaRecordedInSplits = false;
                if ($splits !== []) {
                    $splitTotal = round(array_sum(array_column($splits, 'amount')), 2);
                    $expectedSplitTotal = round($payNow + $mpesaOnCart, 2);
                    if (
                        abs($splitTotal - $expectedSplitTotal) > 0.02
                        && abs($splitTotal - $payNow) > 0.02
                    ) {
                        // Till cash overpay (change) is often still in CASH splits after
                        // pay_now is capped to the bill. Reduce cash first — online and offline.
                        $splits = $this->alignCheckoutPaymentSplitsToPayNow(
                            $splits,
                            $payNow,
                            $mpesaOnCart,
                            $paymentMethodCode,
                        );
                        $splitTotal = round(array_sum(array_column($splits, 'amount')), 2);
                        if (
                            $offlineOrder
                            && abs($splitTotal - $expectedSplitTotal) > 0.02
                            && abs($splitTotal - $payNow) > 0.02
                        ) {
                            $splits = $this->healOfflineOrderPaymentSplits(
                                $splits,
                                $payNow,
                                $paymentMethodCode,
                                $input['payment_reference'] ?? null,
                            );
                            $splitTotal = round(array_sum(array_column($splits, 'amount')), 2);
                        }
                    if (
                        abs($splitTotal - $expectedSplitTotal) > 0.02
                        && abs($splitTotal - $payNow) > 0.02
                    ) {
                        throw new InvalidArgumentException('Payment splits must add up to the amount paid now.');
                        }
                    }
                    foreach ($splits as $split) {
                        $methodCode = (string) $split['method_code'];
                        if (strtoupper($methodCode) === 'MPESA') {
                            $mpesaRecordedInSplits = true;
                        }
                        $method = $this->resolveCheckoutPaymentMethod(
                            (int) $sale->organization_id,
                            $methodCode,
                            $sale->branch_id ? (int) $sale->branch_id : null,
                        );
                        if (! $method) {
                            throw new InvalidArgumentException("Payment method {$methodCode} is not configured.");
                        }
                        SalePayment::create([
                            'sale_id' => $sale->id,
                            'float_session_id' => $floatSessionId,
                            'payment_method_id' => $method->id,
                            'amount' => $split['amount'],
                            'reference_number' => $split['reference_number'] ?? null,
                            'paid_at' => $input['payment_date'] ?? now(),
                        ]);
                        // Tender columns rebuilt once via syncSaleTenderColumnsFromPayments.
                    }
                } else {
                    $method = $this->resolveCheckoutPaymentMethod(
                        (int) $sale->organization_id,
                        (string) $sale->payment_method_code,
                        $sale->branch_id ? (int) $sale->branch_id : null,
                    );
                    if ($method) {
                        SalePayment::create([
                            'sale_id' => $sale->id,
                            'float_session_id' => $floatSessionId,
                            'payment_method_id' => $method->id,
                            'amount' => $payNow,
                            'reference_number' => $input['payment_reference'] ?? null,
                            'paid_at' => $input['payment_date'] ?? now(),
                        ]);
                    }
                    $mpesaRecordedInSplits = strtoupper((string) $paymentMethodCode) === 'MPESA';
                }

                // Cart-applied M-Pesa is included in amount_paid; ensure a payment row exists
                // when splits only covered the remaining cash due.
                if ($mpesaOnCart > 0 && ! $mpesaRecordedInSplits) {
                    $mpesaMethod = $this->resolveCheckoutPaymentMethod(
                        (int) $sale->organization_id,
                        'MPESA',
                        $sale->branch_id ? (int) $sale->branch_id : null,
                    );
                    if ($mpesaMethod) {
                        SalePayment::create([
                            'sale_id' => $sale->id,
                            'float_session_id' => $floatSessionId,
                            'payment_method_id' => $mpesaMethod->id,
                            'amount' => $mpesaOnCart,
                            'reference_number' => $cart->mpesa_transaction_code
                                ?? ($input['payment_reference'] ?? null),
                            'paid_at' => $input['payment_date'] ?? now(),
                        ]);
                    }
                }
            } elseif ($mpesaOnCart > 0) {
                // Fully paid via cart-applied M-Pesa (STK) — pay_now is capped to cash due (0).
                $mpesaMethod = $this->resolveCheckoutPaymentMethod(
                    (int) $sale->organization_id,
                    'MPESA',
                    $sale->branch_id ? (int) $sale->branch_id : null,
                );
                if ($mpesaMethod) {
                    SalePayment::create([
                        'sale_id' => $sale->id,
                        'float_session_id' => $floatSessionId,
                        'payment_method_id' => $mpesaMethod->id,
                        'amount' => $mpesaOnCart,
                        'reference_number' => $cart->mpesa_transaction_code
                            ?? ($input['payment_reference'] ?? null),
                        'paid_at' => $input['payment_date'] ?? now(),
                    ]);
                }
            }

            if ($isPreviousOrderEditSettlement) {
                $priorSale = Sale::query()->find((int) $cart->superseded_sale_id);
                if ($priorSale) {
                    if ($completeExistingOrder) {
                        $checkoutPaymentSplits = $sale->payments()
                            ->with('paymentMethod')
                            ->get()
                            ->map(fn (SalePayment $payment) => [
                                'method_code' => (string) ($payment->paymentMethod?->method_code ?? ''),
                                'amount' => (float) $payment->amount,
                                'reference_number' => $payment->reference_number,
                            ])
                            ->all();
                    }
                    $forceFullyPaid = ! $isCredit
                        && in_array((string) $cart->channel, ['pos', 'backend'], true);
                    $this->applyPreviousOrderEditTenders(
                        $priorSale,
                        $sale,
                        $adjustmentRows,
                        $floatSessionId,
                        $total,
                        (float) $amountPaid,
                        $input['payment_date'] ?? now(),
                        $forceFullyPaid,
                        $checkoutPaymentSplits,
                        $completeExistingOrder && $canCompleteAsMobilePendingOrder,
                    );
                }
            }

            if ($workflow->isTerminalStatus($orderStatus, (string) $cart->channel) && ! $isMobileChannel) {
                $this->awardLoyaltyPointsForCompletedSale(
                    (int) $sale->organization_id,
                    $customerNum ? (int) $customerNum : null,
                    $salesSettings,
                    $total,
                    $loyaltyCardId,
                );
            }

            $invoice = null;
            $invoiceStarted = microtime(true);
            if ($orderStatus === 'pending_approval') {
                $discountApproval->attachCheckoutToSale(
                    $sale,
                    $cart,
                    $user,
                    isset($input['discount_approval_reason']) ? (string) $input['discount_approval_reason'] : null,
                );
            } elseif (! $asMobilePendingOrder && ! in_array($orderStatus, ['held', 'draft'], true) && ! $isMobileChannel) {
                $invoiceService = app(CustomerInvoiceService::class);
                $invoice = $invoiceService->ensureForSale($sale, $user, $total, $amountPaid);
                if ($invoice) {
                    $invoice = $invoiceService->settleSaleTendersOntoInvoice(
                        $invoice,
                        $sale,
                        $user,
                    );
                }
            }
            $txTiming['invoice_ms'] = (int) round((microtime(true) - $invoiceStarted) * 1000);

            // Link cart-applied STK/till payments to this sale so reconciliation
            // shows the M-Pesa transaction against the sold order number.
            if ($mpesaOnCart > 0) {
                $this->linkCartMpesaPaymentsToSale(
                    $cart,
                    $sale,
                    $user,
                    $invoice?->id,
                );
            }

            if ($adjustmentRows !== []) {
                app(SalePaymentAdjustmentService::class)->recordForSale(
                    $sale,
                    $adjustmentRows,
                    $floatSessionId,
                    $input['payment_date'] ?? now(),
                );
            }

            $this->releaseCartReservations($cart->id);
            CartLine::where('cart_id', $cart->id)->delete();
            $cart->delete();

            $this->syncSaleTenderColumnsFromPayments($sale);

            // Save-only / unpaid mobile: paid truth is sale_payments only. Clear phantom
            // amount_paid / tender columns so thermal receipts show Cash 0 and full balance due.
            if ($isSaveOnly) {
                $paidFromPayments = round((float) $sale->payments()->sum('amount'), 2);
                $sale->update([
                    'amount_paid' => $paidFromPayments,
                    'payment_status' => $this->derivePaymentStatus((float) $sale->order_total, $paidFromPayments),
                    'payment_method_code' => $paidFromPayments > 0.009
                        ? $sale->payment_method_code
                        : null,
                ]);
                if ($paidFromPayments <= 0.009) {
                    SalePaymentColumnMapper::resetTenderColumns($sale->fresh() ?? $sale);
                }
            }

            $txTiming['payments_ms'] = (int) round((microtime(true) - $paymentsStarted) * 1000);

            $orderChange = round((float) ($input['order_change'] ?? 0), 2);
            if ($orderChange > 0) {
                $sale->update(['order_change' => $orderChange]);
            }

            // Mobile reply is a slim confirmation — skip heavy eager reloads.
            if (! $isMobileChannel) {
                $sale = $sale->fresh(['items.product.unit', 'payments.paymentMethod']) ?? $sale;
            }

            // Held/draft parks are unfinished — do not fiscalize, invoice, journal, or notify.
            $isParkedOrder = $isDeliveryOrder || $asMobilePendingOrder || in_array($orderStatus, ['held', 'draft'], true);

            $finance = $gate->moduleSettings('finance');
            $explicitSubmit = array_key_exists('submit_kra', $input)
                ? (bool) $input['submit_kra']
                : null;

            // Offline / local-first outbox uploads: never fiscalize on sync — receipt
            // already printed without QR. Online KRA-on sales do not use offline_order.
            $offlineOrderUpload = filter_var($input['offline_order'] ?? false, FILTER_VALIDATE_BOOLEAN);

            $eligibleForKra = ! $isParkedOrder
                && $orderStatus !== 'pending_approval'
                && ! $offlineOrderUpload;
            $submitKra = $eligibleForKra
                && KraFiscalPolicy::shouldFiscalizeSale(
                    $finance,
                    (float) $sale->order_total,
                    $explicitSubmit,
                    (string) ($sale->channel ?? $cart->channel ?? ''),
                );

            $kraResponse = null;
            $pendingKra = false;
            $buyerPin = $this->resolveCheckoutBuyerPin(
                $input['customer_kra_pin'] ?? null,
                $customer,
                $customerNum,
            );

            if ($submitKra) {
                // Device call runs after this transaction commits (still before HTTP
                // response) so a slow Comstore wait does not hold sale row locks —
                // the first receipt still includes the eTIMS QR.
                $pendingKra = true;
            } elseif (
                $eligibleForKra
                && KraFiscalPolicy::isDeviceConfigured($finance)
                && KraFiscalPolicy::isFiscalizationActive($finance)
                && KraFiscalPolicy::channelAllowsFiscalization(
                    $finance,
                    (string) ($sale->channel ?? $cart->channel ?? ''),
                )
                && KraFiscalPolicy::isBypassed($finance, (float) $sale->order_total)
            ) {
                // Intentional policy skip — still visible under Unfiscalized sales with reason.
                $kraResponse = app(CheckoutKraSubmissionService::class)
                    ->recordAmountBypass($sale, $finance);
            }
            if ($kraResponse) {
                $sale->setRelation('kraResponse', $kraResponse);
            }

            $runSideEffects = ! $isParkedOrder && $orderStatus !== 'pending_approval';

            if ($runSideEffects) {
                app(\App\Services\Sales\ServiceSaleExpenseService::class)
                    ->syncForSale($sale, $user, $gate);
                app(\App\Services\Sales\ServiceMaterialDebtService::class)
                    ->syncForSale($sale);
                app(\App\Services\Sales\ServiceCasualPayService::class)
                    ->recordEarningsForSale($sale, $user, $gate);
                $chargedMeta = app(SaleTokenCharge::class)->charge(
                    $user,
                    is_array($sale->fulfillment_meta) ? $sale->fulfillment_meta : [],
                );
                if ((int) ($chargedMeta['tokens_charged'] ?? 0) !== (int) data_get($sale->fulfillment_meta, 'tokens_charged', 0)) {
                    $sale->fulfillment_meta = $chargedMeta;
                    $sale->save();
                }
            }

            $deferredStockReverse = $isMobileChannel
                && ($priorSale !== null || $appendPriorSale !== null);
            if (
                $pendingStockDeduct
                && ! $isPreviousOrderEditSettlement
                && ! $deferredStockReverse
            ) {
                $deductStarted = microtime(true);
                app(CheckoutFinalizationService::class)->deductSaleStock(
                    $sale->fresh(['items']) ?? $sale,
                    $user,
                    $gate,
                );
                $pendingStockDeduct = false;
                $txTiming['stock_deduct_ms'] = (int) round((microtime(true) - $deductStarted) * 1000);
            }

            return [
                'sale' => $sale,
                'deduct_stock' => $pendingStockDeduct,
                'run_side_effects' => $runSideEffects,
                'pending_kra' => $pendingKra,
                'buyer_pin' => $buyerPin,
                'timing' => $txTiming,
            ];
        }, 5);
    }

    /**
     * Per till-float-session POS ticket # for thermal Cash Sales # (independent of S00xx).
     * Resets to 1 when a new float session opens after Z/close, even on the same day.
     * Without a float session, falls back to per-cashier calendar-day sequencing.
     *
     * @return array{pos_order_num?: int, pos_order_date?: string}
     */
    protected function resolvePosDailyOrderFields(
        TemporaryCart $cart,
        User $user,
        array $input = [],
        ?int $cashierId = null,
    ): array
    {
        if (! $this->isPosCheckoutChannel($cart)) {
            return [];
        }

        $cashierId = $cashierId && $cashierId > 0 ? $cashierId : (int) $user->id;
        $allocator = app(PosDailyOrderNumberAllocator::class);
        $floatSessionId = isset($input['float_session_id'])
            ? (int) $input['float_session_id']
            : ($cart->float_session_id ? (int) $cart->float_session_id : null);
        if ($floatSessionId !== null && $floatSessionId <= 0) {
            $floatSessionId = null;
        }

        if ($cart->superseded_sale_id) {
            $superseded = Sale::query()->find((int) $cart->superseded_sale_id);
            if ($superseded) {
                $taken = $allocator->takeFromSale($superseded);
                if ($taken !== null) {
                    return $taken;
                }
            }
        }

        $clientPos = isset($input['pos_order_num']) ? (int) $input['pos_order_num'] : 0;
        $clientDateRaw = trim((string) ($input['pos_order_date'] ?? ''));
        $clientDate = $clientDateRaw !== ''
            ? (app(PosDailyOrderNumberAllocator::class)->normalizeBusinessDate($clientDateRaw) ?? '')
            : '';
        $offlineOrder = filter_var($input['offline_order'] ?? false, FILTER_VALIDATE_BOOLEAN);
        // Cash Sales # is sequential within the float session (or cashier/day without float).
        // Local-first POS: claim the printed ticket when it is still free (online or offline).
        if ($clientPos > 0 && $clientDate !== '') {
                $claimed = $allocator->claimPrintedTicketForCheckout(
                    (int) $user->organization_id,
                    $cashierId,
                    $clientPos,
                    $clientDate,
                $floatSessionId,
                );
                if ($claimed) {
                    return [
                        'pos_order_num' => $clientPos,
                        'pos_order_date' => $clientDate,
                        '__lock_pos_ticket' => true,
                    ];
                }
            // Ticket already taken — fall through and allocate the next free Cash Sales #.
            if ($offlineOrder) {
                // Offline sync replay: upload under the next free # (reprint note in UI).
            }
        }

        $allocated = $allocator->allocateForCheckout(
            (int) $user->organization_id,
            $cashierId,
            $clientDate !== '' ? $clientDate : null,
            $floatSessionId,
        );

        return $allocated ?? [];
    }

    protected function isPosCheckoutChannel(TemporaryCart $cart): bool
    {
        $channel = strtolower(trim((string) ($cart->channel ?? '')));
        $source = strtolower(trim((string) ($cart->order_source ?? '')));

        return $channel === 'pos' || $source === 'pos';
    }

    /**
     * Preserve the cashier's local sale timestamp when replaying offline POS checkout.
     */
    protected function resolveOfflineClientCompletedAt(array $input): ?\Carbon\Carbon
    {
        if (! filter_var($input['offline_order'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return null;
        }

        $raw = trim((string) ($input['client_completed_at'] ?? ''));
        if ($raw === '') {
            return null;
        }

        try {
            return \Carbon\Carbon::parse($raw)->timezone(config('app.timezone'));
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Pick an order number for checkout, freeing only the sale this cart is editing.
     * Create path always gets a fresh number; previous-order edit reuses Cash Sale #
     * without ever leaving two live owners of the same number.
     *
     * @param  array<string, mixed>  $input
     */
    protected function resolveCheckoutOrderNum(TemporaryCart $cart, User $user, array $input): int
    {
        $orgId = (int) $user->organization_id;
        $allocator = app(OrderNumberAllocator::class);
        $requested = isset($input['order_num'])
            ? (int) $input['order_num']
            : ($cart->held_order_num ? (int) $cart->held_order_num : null);

        if ($requested === null || $requested <= 0) {
            return $allocator->nextForOrganization($orgId);
        }

        $supersededId = $cart->superseded_sale_id ? (int) $cart->superseded_sale_id : null;
        $heldOrderNum = $cart->held_order_num ? (int) $cart->held_order_num : null;

        return $allocator->withOrganizationLock($orgId, function () use (
            $allocator,
            $orgId,
            $requested,
            $supersededId,
            $heldOrderNum,
            $user,
        ): int {
        $existing = Sale::query()
            ->where('organization_id', $orgId)
            ->where('order_num', $requested)
                ->lockForUpdate()
            ->first();

        if (! $existing) {
            $allocator->reserveSpecificForOrganization($orgId, $requested);

            return $requested;
        }

            // Only free the exact sale this cart is superseding — never steal another
            // cancelled/held row's number (that caused cross-order collisions).
            $canFree = $supersededId !== null && (int) $existing->id === $supersededId;

            // Parked held/draft on the same till may still occupy a reserved offline number.
            if (
                ! $canFree
                && $supersededId === null
                && in_array((string) $existing->status, ['held', 'draft'], true)
                && (int) ($existing->cashier_id ?? 0) === (int) $user->id
            ) {
                $canFree = true;
            }

            if (! $canFree) {
                // Previous-order edit claimed this Cash Sale # but markers were lost
                // (DELETE /lines wiped superseded_sale_id). Never silently mint a new
                // order_num — that left the original receipt live and a duplicate ticket.
                $existingStatus = (string) ($existing->status ?? '');
                $isParkedHold = in_array($existingStatus, ['held', 'draft'], true);
                $cartClaimsHeld = $heldOrderNum !== null && $heldOrderNum === $requested;
                if (! $isParkedHold && $cartClaimsHeld && $supersededId === null) {
                    abort(
                        422,
                        'Previous-order edit is missing its sale identity. Cancel and reopen the receipt to edit.',
                    );
                }

                // Live (or foreign) sale already owns this number — allocate fresh.
                return $allocator->nextForOrganization($orgId);
            }

            $meta = is_array($existing->fulfillment_meta) ? $existing->fulfillment_meta : [];
            unset(
                $meta['pos_editing_in_progress'],
                $meta['pos_editing_at'],
                $meta['pos_editing_by'],
                $meta['stock_reverse_pending'],
            );
            $meta['superseded_by_edit'] = true;
            $meta['superseded_at'] = now()->toIso8601String();
            $meta['original_order_num'] = $requested;
            $meta['edit_checkout_completed'] = true;

            $existing->update([
                'order_num' => $allocator->tombstoneForSupersededSale((int) $existing->id),
                'status' => 'cancelled',
                'cancelled_at' => $existing->cancelled_at ?? now(),
                'cancelled_by' => $existing->cancelled_by ?? $user->id,
                'archived' => 1,
                'pos_order_num' => null,
                'pos_order_date' => null,
                'fulfillment_meta' => $meta,
            ]);
            $this->releaseSaleReservations((int) $existing->id);

            app(\App\Services\Accounting\ReferenceJournalReversalService::class)->reverseIfEnabled(
                'sale',
                (int) $existing->id,
                $user,
                app(ErpContext::class)->gateForUser($user),
            );
            app(CustomerInvoiceService::class)->voidForCancelledSale($existing->fresh(), $user);
            app(\App\Services\Notifications\ActionRequestService::class)->cancelAllPendingForSale(
                $existing->fresh(),
                $user,
                'Order superseded by revised checkout.',
            );
            $allocator->reserveSpecificForOrganization($orgId, $requested);

            return $requested;
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function createSaleWithOrderNum(int $orderNum, array $attributes, int $organizationId): Sale
    {
        $allocator = app(OrderNumberAllocator::class);
        $attributes['order_num'] = $orderNum;
        unset($attributes['__lock_pos_ticket']);
        $lastError = null;

        for ($attempt = 0; $attempt < 6; $attempt++) {
            try {
                return Sale::create($attributes);
            } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
                $lastError = $e;
                $message = $e->getMessage();
                if (str_contains($message, 'uq_org_order_num')) {
                    $attributes['order_num'] = $allocator->nextForOrganization($organizationId);
                    continue;
                }
                if (
                    (
                    str_contains($message, 'uq_pos_daily_order_num')
                        || str_contains($message, 'uq_pos_ticket_scope_num')
                    )
                    && ! empty($attributes['cashier_id'])
                    && ! empty($attributes['organization_id'])
                ) {
                    // Collision on Cash Sales # (offline sync race / counter drift):
                    // bump to the next free ticket so the sale still uploads.
                    $pos = app(PosDailyOrderNumberAllocator::class)->allocateForCheckout(
                        (int) $attributes['organization_id'],
                        (int) $attributes['cashier_id'],
                        isset($attributes['pos_order_date']) ? (string) $attributes['pos_order_date'] : null,
                        isset($attributes['float_session_id']) ? (int) $attributes['float_session_id'] : null,
                    );
                    if ($pos === null) {
                        throw new InvalidArgumentException(
                            'Cash Sales #'.($attributes['pos_order_num'] ?? '').' is already used and a free ticket could not be allocated. Try sync again.',
                        );
                    }
                    $attributes['pos_order_num'] = $pos['pos_order_num'];
                    $attributes['pos_order_date'] = $pos['pos_order_date'];
                    continue;
                }
                throw new InvalidArgumentException(
                    'Could not save this sale because an order number collided. Please try sync again.',
                    0,
                    $e,
                );
            }
        }

        throw new InvalidArgumentException(
            'Could not allocate a unique order or Cash Sales number. Please try sync again.',
            0,
            $lastError,
        );
    }

    protected function derivePaymentStatus(float $total, float $paid): string
    {
        if ($paid <= 0) {
            return 'unpaid';
        }
        if ($paid + 0.01 >= $total) {
            return 'paid';
        }

        return 'partial';
    }

    protected function nextOrderNum(): int
    {
        $user = request()->user();
        if ($user) {
            return app(OrderNumberAllocator::class)->nextForOrganization((int) $user->organization_id);
        }

        return (int) (Sale::query()
            ->where('order_num', '<', OrderNumberAllocator::LEGACY_IMPORTED_ORDER_NUM_MIN)
            ->max('order_num') ?? 0) + 1;
    }

    /**
     * Record that fiscalization was skipped because order total meets the org amount bypass.
     * Appears on Unfiscalized sales with a clear reason (status=skipped).
     *
     * @param  array<string, mixed>  $finance
     */
    protected function recordKraAmountBypass(Sale $sale, array $finance): KraResponse
    {
        return app(CheckoutKraSubmissionService::class)->recordAmountBypass($sale, $finance);
    }

    protected function submitKraForSale(
        Sale $sale,
        $lines,
        CapabilityGate $gate,
        bool $submit,
        ?string $buyerPin = null,
    ): ?KraResponse {
        if (! $submit) {
            return null;
        }

        return app(CheckoutKraSubmissionService::class)->submitForSale($sale, $gate, $buyerPin);
    }

    /** @deprecated Use submitKraForSale when KRA device is enabled. */
    protected function queueKraReceipt(Sale $sale, bool $submit = true): ?KraResponse
    {
        if (! $submit) {
            return null;
        }

        return KraResponse::create([
            'sale_id' => $sale->id,
            'organization_id' => (int) $sale->organization_id,
            'order_no' => $sale->order_num,
            'invoice_number' => 'PENDING-' . $sale->order_num,
            'status' => 'pending',
            'request_payload' => [
                'order_num' => $sale->order_num,
                'order_total' => $sale->order_total,
                'total_vat' => $sale->total_vat,
                'channel' => $sale->channel,
            ],
        ]);
    }

    protected function resolveCheckoutRouteId(
        TemporaryCart $cart,
        ?int $customerNum,
        CapabilityGate $gate,
    ): ?int {
        return app(SaleRouteResolver::class)->resolveFromCustomer(
            $customerNum,
            $gate,
            (string) $cart->channel,
            $cart->route_id ? (int) $cart->route_id : null,
        );
    }

    /** @return list<array{method_code: string, amount: float, reference_number: ?string}> */
    protected function normalizeCheckoutPaymentSplits(mixed $splits): array
    {
        if (! is_array($splits)) {
            return [];
        }

        $normalized = [];
        foreach ($splits as $split) {
            if (! is_array($split)) {
                continue;
            }
            $amount = round((float) ($split['amount'] ?? 0), 2);
            $methodCode = strtoupper(trim((string) ($split['method_code'] ?? '')));
            if ($methodCode === '' || $amount <= 0) {
                continue;
            }
            $reference = trim((string) ($split['reference_number'] ?? ''));
            $normalized[] = [
                'method_code' => $methodCode,
                'amount' => $amount,
                'reference_number' => $reference !== '' ? $reference : null,
            ];
        }

        return $normalized;
    }

    /**
     * Cap split lines to pay_now (plus cart M-Pesa). Cash overpay / change is
     * taken from CASH first so KRA server-first checkout can still persist tenders.
     *
     * @param  list<array{method_code: string, amount: float, reference_number: ?string}>  $splits
     * @return list<array{method_code: string, amount: float, reference_number: ?string}>
     */
    protected function alignCheckoutPaymentSplitsToPayNow(
        array $splits,
        float $payNow,
        float $mpesaOnCart = 0,
        string $preferredMethod = '',
    ): array {
        $target = round(max(0, $payNow) + max(0, $mpesaOnCart), 2);
        if ($target <= 0 || $splits === []) {
            return $splits;
        }

        $currentTotal = round(array_sum(array_column($splits, 'amount')), 2);
        if (abs($currentTotal - $target) <= 0.02) {
            return $splits;
        }

        if ($currentTotal > $target) {
            $excess = round($currentTotal - $target, 2);
            $adjusted = $splits;
            $preferred = strtoupper(trim($preferredMethod));
            $priority = [];
            foreach ($adjusted as $index => $split) {
                $code = strtoupper((string) ($split['method_code'] ?? ''));
                if ($code === 'CASH') {
                    $priority[] = $index;
                }
            }
            foreach ($adjusted as $index => $split) {
                $code = strtoupper((string) ($split['method_code'] ?? ''));
                if ($preferred !== '' && $code === $preferred && $code !== 'CASH') {
                    $priority[] = $index;
                }
            }
            $reduceOrder = array_values(array_unique([...$priority, ...array_keys($adjusted)]));

            foreach ($reduceOrder as $index) {
                if ($excess <= 0.001) {
                    break;
                }
                $reduceBy = round(min((float) $adjusted[$index]['amount'], $excess), 2);
                $adjusted[$index]['amount'] = round((float) $adjusted[$index]['amount'] - $reduceBy, 2);
                $excess = round($excess - $reduceBy, 2);
            }

            return array_values(array_filter(
                $adjusted,
                fn (array $split) => (float) ($split['amount'] ?? 0) > 0,
            ));
        }

        return $splits;
    }

    /** @param  list<array{method_code: string, amount: float, reference_number: ?string}>  $splits */
    protected function healOfflineOrderPaymentSplits(
        array $splits,
        float $payNow,
        string $paymentMethodCode,
        mixed $paymentReference,
    ): array {
        $target = round(max(0, $payNow), 2);
        if ($target <= 0) {
            return [];
        }

        if (count($splits) === 1) {
            $splits[0]['amount'] = $target;

            return $splits;
        }

        $method = strtoupper(trim($paymentMethodCode));
        if ($method === '') {
            $method = strtoupper(trim((string) ($splits[0]['method_code'] ?? '')));
        }
        $reference = trim((string) $paymentReference);
        if ($reference === '') {
            $reference = trim((string) ($splits[0]['reference_number'] ?? ''));
        }

        return [[
            'method_code' => $method !== '' ? $method : 'CASH',
            'amount' => $target,
            'reference_number' => $reference !== '' ? $reference : null,
        ]];
    }

    /**
     * Previous-order edit with every line removed: cancel the live sale in place
     * (same order_num), record the full return as payment_adjustments, clear the cart.
     * Stock/fiscal were already reversed on restore-to-cart — do not re-deduct.
     *
     * @return array{sale: Sale, deduct_stock: bool, run_side_effects: bool}
     */
    protected function checkoutEmptyPreviousOrderEditCancel(
        TemporaryCart $cart,
        User $user,
        CapabilityGate $gate,
        array $input,
    ): array {
        return DB::transaction(function () use ($cart, $user, $gate, $input) {
            $lockedCart = TemporaryCart::query()->whereKey($cart->id)->lockForUpdate()->first();
            if (! $lockedCart) {
                throw new InvalidArgumentException(
                    'Cart not found. It may have already been checked out — reopen the order to continue editing.',
                );
            }
            $cart = $lockedCart;

            $idempotency = app(PosOfflineCheckoutIdempotency::class);
            $existing = $idempotency->findExisting($user, $input);
            if ($existing) {
                $existing->loadMissing([
                    'items.product.unit',
                    'payments.paymentMethod',
                    'kraResponse',
                    'cashier:id,username,full_name',
                ]);

                return [
                    'sale' => $existing,
                    'deduct_stock' => false,
                    'run_side_effects' => false,
                ];
            }

            $supersededId = (int) ($cart->superseded_sale_id ?? 0);
            $sale = Sale::query()->find($supersededId);
            if (! $sale) {
                throw new InvalidArgumentException('Previous order for this empty edit was not found.');
            }

            $meta = is_array($sale->fulfillment_meta) ? $sale->fulfillment_meta : [];
            $alreadyCancelled = (string) $sale->status === 'cancelled';
            $editingInProgress = ! empty($meta['pos_editing_in_progress']);
            if (! $editingInProgress && ! $alreadyCancelled) {
                throw new InvalidArgumentException(
                    'This order is not open for an empty previous-order edit cancel.',
                );
            }

            // Idempotent retry after cart was recreated: sale already cancelled with return.
            if ($alreadyCancelled && ! empty($meta['cancelled_via_empty_previous_order_edit'])) {
                $this->releaseCartReservations($cart->id);
                CartLine::where('cart_id', $cart->id)->delete();
                $cart->delete();
                $sale = $sale->fresh([
                    'items.product.unit',
                    'payments.paymentMethod',
                    'kraResponse',
                    'cashier:id,username,full_name',
                ]);

                return [
                    'sale' => $sale,
                    'deduct_stock' => false,
                    'run_side_effects' => false,
                ];
            }

            $adjustmentRows = $this->normalizeCheckoutPaymentAdjustments($input['payment_adjustments'] ?? null);
            $returnTotal = round(array_sum(array_map(
                static fn (array $row) => ($row['adjustment_type'] ?? '') === 'return'
                    ? (float) ($row['amount'] ?? 0)
                    : 0.0,
                $adjustmentRows,
            )), 2);
            $expectedReturn = round(max(
                (float) ($sale->order_total ?? 0),
                (float) ($sale->amount_paid ?? 0),
            ), 2);
            $offlineOrder = filter_var($input['offline_order'] ?? false, FILTER_VALIDATE_BOOLEAN);
            // Offline empty-cancel sync often queues before the cashier finishes the
            // return dialog — fill a full return on the prior tender so the cancel lands.
            if (
                $offlineOrder
                && $expectedReturn > 0.009
                && $returnTotal <= 0.009
            ) {
                $method = strtoupper(trim((string) (
                    $input['payment_method_code']
                    ?? $sale->payment_method_code
                    ?? 'CASH'
                )));
                if ($method === '') {
                    $method = 'CASH';
                }
                $adjustmentRows = [];
                foreach ($this->expandCompositePaymentMethodRows($method, $expectedReturn) as $part) {
                    $adjustmentRows[] = [
                        'adjustment_type' => 'return',
                        'method_code' => $part['method_code'],
                        'amount' => $part['amount'],
                        'reference_number' => null,
                    ];
                }
                $returnTotal = $expectedReturn;
            }
            if ($expectedReturn > 0.009 && abs($returnTotal - $expectedReturn) > 0.02) {
                throw new InvalidArgumentException(
                    'Record the full return of '.number_format($expectedReturn, 2, '.', '')
                    .' before cancelling this empty order edit.',
                );
            }
            if ($expectedReturn > 0.009 && $returnTotal <= 0.009) {
                throw new InvalidArgumentException(
                    'Record how the return was paid before cancelling this empty order edit.',
                );
            }
            foreach ($adjustmentRows as $row) {
                if (($row['adjustment_type'] ?? '') === 'topup') {
                    throw new InvalidArgumentException(
                        'Empty previous-order edits only accept return payment adjustments.',
                    );
                }
            }

            $statusBefore = (string) ($meta['original_status'] ?? $sale->status);
            if ($statusBefore === '' || $statusBefore === 'cancelled') {
                $statusBefore = 'completed';
            }
            unset(
                $meta['pos_editing_in_progress'],
                $meta['pos_editing_at'],
                $meta['pos_editing_by'],
            );
            $meta['status_before_cancel'] = $statusBefore;
            $meta['cancelled_via_empty_previous_order_edit'] = true;
            $meta['cancelled_via_empty_previous_order_edit_at'] = now()->toIso8601String();
            $meta = $idempotency->stampFulfillmentMeta($meta, $input);

            $this->restoreCancelledSaleStock($sale, $user);

            $orderNum = (int) ($cart->held_order_num ?? $sale->order_num);
            $allocator = app(OrderNumberAllocator::class);
            if (
                $orderNum > 0
                && (int) $sale->order_num !== $orderNum
                && (int) $sale->order_num >= 9_000_000
                && ! $allocator->isLiveOrderNumTaken(
                    (int) $sale->organization_id,
                    $orderNum,
                    (int) $sale->id,
                )
            ) {
                // Older restore flows tombstoned the order_num — reclaim only if still free.
                $sale->order_num = $orderNum;
            }

            // Keep Cash Sales # on the cancelled sale so it is never reallocated.
            $sale->update([
                'status' => 'cancelled',
                'cancelled_at' => $sale->cancelled_at ?? now(),
                'cancelled_by' => $sale->cancelled_by ?? $user->id,
                'stock_balanced' => 0,
                'archived' => 0,
                'fulfillment_meta' => $meta === [] ? null : $meta,
                'order_num' => (int) $sale->order_num > 0 ? (int) $sale->order_num : $orderNum,
            ]);

            $sale = $sale->fresh();
            app(CustomerInvoiceService::class)->voidForCancelledSale($sale, $user);
            app(ReferenceJournalReversalService::class)->reverseIfEnabled(
                'sale',
                (int) $sale->id,
                $user,
                $gate,
            );
            app(ActionRequestService::class)->cancelAllPendingForSale(
                $sale,
                $user,
                'Order cancelled after all lines were removed in a previous-order edit.',
            );

            $floatSessionId = isset($input['float_session_id'])
                ? (int) $input['float_session_id']
                : ($cart->float_session_id ? (int) $cart->float_session_id : null);
            if ($adjustmentRows !== []) {
                app(SalePaymentAdjustmentService::class)->recordForSale(
                    $sale,
                    $adjustmentRows,
                    $floatSessionId,
                    $input['payment_date'] ?? now(),
                );
            }

            $this->releaseCartReservations($cart->id);
            CartLine::where('cart_id', $cart->id)->delete();
            $cart->delete();

            $sale = $sale->fresh([
                'items.product.unit',
                'payments.paymentMethod',
                'kraResponse',
                'cashier:id,username,full_name',
            ]);

            return [
                'sale' => $sale,
                'deduct_stock' => false,
                'run_side_effects' => false,
            ];
        }, 5);
    }

    /**
     * @return list<array{method_code: string, amount: float, adjustment_type: string, reference_number: ?string}>
     */
    protected function normalizeCheckoutPaymentAdjustments(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }
        $normalized = [];
        foreach ($raw as $row) {
            if (! is_array($row)) {
                continue;
            }
            $methodCode = strtoupper(trim((string) ($row['method_code'] ?? '')));
            $type = strtolower(trim((string) ($row['adjustment_type'] ?? '')));
            $amount = round((float) ($row['amount'] ?? 0), 2);
            if ($methodCode === '' || $amount <= 0 || ! in_array($type, ['return', 'topup'], true)) {
                continue;
            }
            $reference = trim((string) ($row['reference_number'] ?? ''));
            $referenceNumber = $reference !== '' ? $reference : null;
            foreach ($this->expandCompositePaymentMethodRows($methodCode, $amount) as $part) {
            $normalized[] = [
                    'method_code' => $part['method_code'],
                    'amount' => $part['amount'],
                'adjustment_type' => $type,
                    'reference_number' => $referenceNumber,
            ];
            }
        }

        return $normalized;
    }

    /**
     * Cashiers type CM / CE / MK for mixed Cash+M-Pesa (etc.). Expand before
     * payment_methods lookup so sync never fails with "Payment method CM is not configured."
     *
     * @return list<array{method_code: string, amount: float}>
     */
    protected function expandCompositePaymentMethodRows(string $methodCode, float $amount): array
    {
        $codes = $this->expandCompositePaymentMethodCodes($methodCode);
        if (count($codes) <= 1) {
            return [[
                'method_code' => $codes[0] ?? (strtoupper(trim($methodCode)) ?: 'CASH'),
                'amount' => round($amount, 2),
            ]];
        }

        $n = count($codes);
        $parts = [];
        $allocated = 0.0;
        foreach ($codes as $index => $code) {
            if ($index === $n - 1) {
                $share = round($amount - $allocated, 2);
            } else {
                $share = round($amount / $n, 2);
                $allocated = round($allocated + $share, 2);
            }
            if ($share > 0.009) {
                $parts[] = ['method_code' => $code, 'amount' => $share];
            }
        }

        return $parts !== [] ? $parts : [[
            'method_code' => $codes[0],
            'amount' => round($amount, 2),
        ]];
    }

    /**
     * @return list<string>
     */
    protected function expandCompositePaymentMethodCodes(string $methodCode): array
    {
        $normalized = strtoupper(str_replace([' ', '-', '_', '/', '+', '.'], '', trim($methodCode)));
        if ($normalized === '') {
            return ['CASH'];
        }

        $singleAliases = [
            'C' => 'CASH',
            'CASH' => 'CASH',
            'M' => 'MPESA',
            'MPESA' => 'MPESA',
            'E' => 'EQUITY',
            'EQUITY' => 'EQUITY',
            'K' => 'KCB',
            'KCB' => 'KCB',
            'ECO' => 'ECOBANK',
            'ECOBANK' => 'ECOBANK',
            'CARD' => 'CARD',
            'BANK' => 'BANK',
            'CREDIT' => 'CREDIT',
        ];
        if (isset($singleAliases[$normalized])) {
            return [$singleAliases[$normalized]];
        }

        if (preg_match('/^[CMEK]{2,4}$/', $normalized) === 1) {
            $letterMap = [
                'C' => 'CASH',
                'M' => 'MPESA',
                'E' => 'EQUITY',
                'K' => 'KCB',
            ];
            $codes = [];
            foreach (str_split($normalized) as $ch) {
                $code = $letterMap[$ch] ?? null;
                if ($code !== null && ! in_array($code, $codes, true)) {
                    $codes[] = $code;
                }
            }
            if (count($codes) >= 2) {
                return $codes;
            }
        }

        return [strtoupper(str_replace([' ', '-'], '_', trim($methodCode)))];
    }

    /**
     * Force previous-order edit return/top-up rows to equal |revised − prior| order total.
     * Clients sometimes send the full new bill (or F10 pay_now) as a top-up; that must not
     * land in sale_payment_adjustments or inflate Payments Breakdown.
     *
     * @param  list<array{method_code: string, amount: float, adjustment_type: string, reference_number: ?string}>  $adjustmentRows
     * @return list<array{method_code: string, amount: float, adjustment_type: string, reference_number: ?string}>
     */
    protected function reconcilePreviousOrderEditAdjustments(
        array $adjustmentRows,
        float $priorTotal,
        float $newTotal,
        string $fallbackMethodCode = 'CASH',
    ): array {
        $expectedSigned = round($newTotal - $priorTotal, 2);
        if (abs($expectedSigned) < 0.01) {
            return [];
        }

        $type = $expectedSigned < 0 ? 'return' : 'topup';
        $expectedAbs = round(abs($expectedSigned), 2);

        $rows = array_values(array_filter(
            $adjustmentRows,
            static fn (array $row): bool => ($row['adjustment_type'] ?? '') === $type,
        ));

        $fallback = strtoupper(trim($fallbackMethodCode)) ?: 'CASH';
        if ($rows === []) {
            $expanded = [];
            foreach ($this->expandCompositePaymentMethodRows($fallback, $expectedAbs) as $part) {
                $expanded[] = [
                    'method_code' => $part['method_code'],
                    'amount' => $part['amount'],
                'adjustment_type' => $type,
                'reference_number' => null,
                ];
            }

            return $expanded;
        }

        $sum = round(array_sum(array_map(
            static fn (array $row): float => (float) ($row['amount'] ?? 0),
            $rows,
        )), 2);

        if (abs($sum - $expectedAbs) < 0.02) {
            return $rows;
        }

        if ($sum <= 0.009) {
            $first = $rows[0];

            return [[
                'method_code' => strtoupper((string) ($first['method_code'] ?? $fallback)) ?: $fallback,
                'amount' => $expectedAbs,
                'adjustment_type' => $type,
                'reference_number' => $first['reference_number'] ?? null,
            ]];
        }

        $factor = $expectedAbs / $sum;
        $scaled = [];
        foreach ($rows as $row) {
            $scaled[] = [
                'method_code' => strtoupper((string) ($row['method_code'] ?? $fallback)) ?: $fallback,
                'amount' => round((float) ($row['amount'] ?? 0) * $factor, 2),
                'adjustment_type' => $type,
                'reference_number' => $row['reference_number'] ?? null,
            ];
        }

        $scaledSum = round(array_sum(array_column($scaled, 'amount')), 2);
        $drift = round($expectedAbs - $scaledSum, 2);
        if (abs($drift) >= 0.01 && $scaled !== []) {
            $largest = 0;
            foreach ($scaled as $i => $row) {
                if ((float) $row['amount'] >= (float) $scaled[$largest]['amount']) {
                    $largest = $i;
                }
            }
            $scaled[$largest]['amount'] = round((float) $scaled[$largest]['amount'] + $drift, 2);
        }

        return array_values(array_filter(
            $scaled,
            static fn (array $row): bool => (float) ($row['amount'] ?? 0) > 0.009,
        ));
    }

    /**
     * Rebuild sale_payments + tender columns for a previous-order edit.
     * Prior mix +/- return/topup adjustments and optional checkout tenders match $targetPaid
     * (revised total when settled; preserved prior paid when only saved).
     * Keeps X/Z/EOD Equity/Cash/M-Pesa correct after offline sync (no wipe, no CASH reclass).
     *
     * @param  list<array{method_code: string, amount: float, adjustment_type: string, reference_number: ?string}>  $adjustmentRows
     * @param  list<array{method_code: string, amount: float, reference_number: ?string}>  $checkoutPaymentSplits
     */
    protected function applyPreviousOrderEditTenders(
        Sale $prior,
        Sale $sale,
        array $adjustmentRows,
        ?int $floatSessionId,
        float $newTotal,
        float $targetPaid,
        mixed $paidAt,
        bool $forceFullyPaid = false,
        array $checkoutPaymentSplits = [],
        bool $paymentsOnlyPrior = false,
    ): void {
        $map = $this->priorSaleTenderMap($prior, $paymentsOnlyPrior);

        foreach ($adjustmentRows as $row) {
            $code = strtoupper((string) ($row['method_code'] ?? ''));
            $amount = round((float) ($row['amount'] ?? 0), 2);
            if ($code === '' || $amount <= 0) {
                continue;
            }
            // Returns stay on payment_adjustments / Change Given — do not drain an
            // unrelated tender (Cash refund must not reduce prior M-Pesa on the receipt).
            if (($row['adjustment_type'] ?? '') === 'return') {
                continue;
            }
            // Alias Eco / Ecobank onto Equity so receipt + X/Z columns stay consistent.
            if ($code === 'ECO' || str_contains($code, 'ECOBANK')) {
                $code = 'EQUITY';
            }
            $current = (float) ($map[$code] ?? 0);
            $map[$code] = round($current + $amount, 2);
        }

        foreach ($checkoutPaymentSplits as $split) {
            $code = strtoupper(trim((string) ($split['method_code'] ?? '')));
            $amount = round((float) ($split['amount'] ?? 0), 2);
            if ($code === '' || $amount <= 0) {
                continue;
            }
            if ($code === 'ECO' || str_contains($code, 'ECOBANK')) {
                $code = 'EQUITY';
            }
            $map[$code] = round((float) ($map[$code] ?? 0) + $amount, 2);
        }

        $map = array_filter(
            $map,
            static fn (float $amount) => $amount > 0.009,
        );

        // Non-credit External POS / backoffice till edits must settle the full revised bill.
        if ($forceFullyPaid) {
            $targetPaid = max(0, round($newTotal, 2));
        } else {
        $targetPaid = max(0, round($targetPaid, 2));
        }
        // Unpaid prior (and no adjustments): keep empty tenders — never invent CASH.
        // Forced full-pay still needs a tender map so amount_paid matches the bill.
        $hasReturnAdjustment = false;
        foreach ($adjustmentRows as $row) {
            if (($row['adjustment_type'] ?? '') === 'return' && (float) ($row['amount'] ?? 0) > 0.009) {
                $hasReturnAdjustment = true;
                break;
            }
        }
        if ($targetPaid <= 0.009) {
            $map = [];
        } elseif ($map === [] && $forceFullyPaid) {
            $fallback = strtoupper(trim((string) ($prior->payment_method_code ?? 'CASH'))) ?: 'CASH';
            if ($fallback === 'CREDIT') {
                $fallback = 'CASH';
            }
            $map = [$fallback => $targetPaid];
        } elseif ($hasReturnAdjustment) {
            // Full cancel / empty revise: clear tender columns — the return lives on adjustments.
            // Partial return: keep prior (+ top-up) method amounts for the receipt. amount_paid
            // below still settles to the revised bill; Change Given comes from adjustments.
            if ($newTotal <= 0.009) {
                $map = [];
            }
        } else {
            $map = $this->normalizeTenderMapToTotal($map, $targetPaid);
        }

        SalePayment::query()->where('sale_id', $sale->id)->delete();
        SalePaymentColumnMapper::replaceFromMethodMap($sale, $map);

        $paidFromTenders = round(array_sum($map), 2);
        if ($forceFullyPaid || $hasReturnAdjustment) {
            $paidFromTenders = max(0, round($newTotal, 2));
        }
        $sale->update([
            'payment_method_code' => $this->primaryPaymentMethodCode($map, $prior),
            'amount_paid' => $paidFromTenders,
            'payment_status' => $forceFullyPaid
                ? 'paid'
                : $this->derivePaymentStatus($newTotal, $paidFromTenders),
        ]);

        foreach ($map as $methodCode => $amount) {
            $method = $this->resolveCheckoutPaymentMethod(
                (int) $sale->organization_id,
                (string) $methodCode,
                $sale->branch_id ? (int) $sale->branch_id : null,
            );
            if (! $method) {
                continue;
            }
            SalePayment::create([
                'sale_id' => $sale->id,
                'float_session_id' => $floatSessionId,
                'payment_method_id' => $method->id,
                'amount' => round((float) $amount, 2),
                'reference_number' => null,
                'paid_at' => $paidAt,
            ]);
        }
    }

    /**
     * @return array<string, float> method_code => amount
     */
    protected function priorSaleTenderMap(Sale $prior, bool $paymentsOnly = false): array
    {
        $prior->loadMissing('payments.paymentMethod');
        $map = [];

        foreach ($prior->payments ?? [] as $payment) {
            $code = strtoupper((string) ($payment->paymentMethod?->method_code ?? ''));
            if ($code === '') {
                continue;
            }
            // Prefer column identity when the payment row was aliased (EQUITY→BANK).
            if (in_array($code, ['BANK', 'BANK_TRANSFER'], true)) {
                if ((float) ($prior->equity_amount ?? 0) > 0.009 && ! isset($map['EQUITY'])) {
                    $code = 'EQUITY';
                } elseif ((float) ($prior->kcb_amount ?? 0) > 0.009 && ! isset($map['KCB'])) {
                    $code = 'KCB';
                }
            }
            $map[$code] = round((float) ($map[$code] ?? 0) + (float) $payment->amount, 2);
        }

        if ($map !== [] || $paymentsOnly) {
            return $map;
        }

        // Legacy / column-only tenders.
        foreach ([
            'CASH' => (float) ($prior->cash ?? 0),
            'MPESA' => (float) ($prior->mpesa_amount ?? 0),
            'EQUITY' => (float) ($prior->equity_amount ?? 0),
            'KCB' => (float) ($prior->kcb_amount ?? 0),
        ] as $code => $amount) {
            if ($amount > 0.009) {
                $map[$code] = round($amount, 2);
            }
        }

        if ($map === [] && (float) ($prior->amount_paid ?? 0) > 0.009) {
            $fallback = strtoupper((string) ($prior->payment_method_code ?? 'CASH')) ?: 'CASH';
            $map[$fallback] = round((float) $prior->amount_paid, 2);
        }

        return $map;
    }

    /**
     * Scale / pad tender mix so it equals the revised order total.
     *
     * @param  array<string, float>  $map
     * @return array<string, float>
     */
    protected function normalizeTenderMapToTotal(array $map, float $newTotal): array
    {
        $newTotal = max(0, round($newTotal, 2));
        if ($newTotal <= 0.009) {
            return [];
        }

        $sum = round(array_sum($map), 2);
        if ($sum <= 0.009) {
            // Do not invent a full CASH tender for unpaid priors — callers that need a
            // settlement must pass a non-empty mix (paid POS re-edit) or a zero target.
            return [];
        }

        if (abs($sum - $newTotal) < 0.02) {
            return $map;
        }

        $factor = $newTotal / $sum;
        $scaled = [];
        foreach ($map as $code => $amount) {
            $scaled[$code] = round((float) $amount * $factor, 2);
        }

        $scaledSum = round(array_sum($scaled), 2);
        $drift = round($newTotal - $scaledSum, 2);
        if (abs($drift) >= 0.01) {
            $largest = array_key_first($scaled);
            foreach ($scaled as $code => $amount) {
                if ($amount >= ($scaled[$largest] ?? 0)) {
                    $largest = $code;
                }
            }
            $scaled[$largest] = round(($scaled[$largest] ?? 0) + $drift, 2);
        }

        return array_filter(
            $scaled,
            static fn (float $amount) => $amount > 0.009,
        );
    }

    /**
     * Header payment method for a previous-order edit — keep the prior method when it
     * still has tender, otherwise the largest remaining tender (never force CASH).
     *
     * @param  array<string, float>  $map
     */
    protected function primaryPaymentMethodCode(array $map, Sale $prior): string
    {
        $priorCode = strtoupper(trim((string) ($prior->payment_method_code ?? '')));
        if ($priorCode !== '' && isset($map[$priorCode]) && (float) $map[$priorCode] > 0.009) {
            return $priorCode;
        }

        if ($map === []) {
            return $priorCode !== '' ? $priorCode : 'CASH';
        }

        $largest = array_key_first($map);
        foreach ($map as $code => $amount) {
            if ((float) $amount >= (float) ($map[$largest] ?? 0)) {
                $largest = $code;
            }
        }

        $code = strtoupper(trim((string) $largest));

        return $code !== '' ? $code : 'CASH';
    }

    protected function copyPriorSalePaymentsToSale(Sale $prior, Sale $sale, ?int $floatSessionId): void
    {
        $prior->loadMissing('payments.paymentMethod');
        foreach ($prior->payments ?? [] as $payment) {
            SalePayment::create([
                'sale_id' => $sale->id,
                'float_session_id' => $floatSessionId ?? $payment->float_session_id,
                'payment_method_id' => $payment->payment_method_id,
                'amount' => (float) $payment->amount,
                'reference_number' => $payment->reference_number,
                'paid_at' => $payment->paid_at ?? now(),
            ]);
            }
        // Tender columns rebuilt once via syncSaleTenderColumnsFromPayments.
    }

    protected function resolveCheckoutPaymentMethod(
        int $organizationId,
        string $methodCode,
        ?int $branchId,
    ): ?PaymentMethod
    {
        $referenceData = app(\App\Services\Organization\OrganizationReferenceDataService::class);
        $normalized = $referenceData->normalizeMethodCode($methodCode);
        if ($normalized === 'CASH' && ! $referenceData->cashRecordingEnabled($organizationId)) {
            throw new InvalidArgumentException('Cash payments are disabled for this organization.');
        }

        $method = $referenceData->resolvePaymentMethod($organizationId, $methodCode, $branchId);
        if ($normalized === 'CASH' && ! $method) {
            throw new InvalidArgumentException('Cash payments are disabled for this organization.');
        }

        return $method;
    }

    /**
     * Rebuild sales.cash / mpesa_amount / … from sale_payments so thermal receipts
     * never print zeros when payment rows were created successfully.
     */
    protected function syncSaleTenderColumnsFromPayments(Sale $sale): void
    {
        $payments = $sale->relationLoaded('payments')
            ? $sale->payments
            : $sale->payments()->with('paymentMethod')->get();

        if ($payments->isEmpty()) {
            $payments = $sale->payments()->with('paymentMethod')->get();
        } else {
            $payments->loadMissing('paymentMethod');
        }

        if ($payments->isEmpty()) {
            // No payment rows — zero tender columns so receipts never show stale Cash.
            SalePaymentColumnMapper::resetTenderColumns($sale);

            return;
        }

        $map = [];
        foreach ($payments as $payment) {
            $code = strtoupper(trim((string) ($payment->paymentMethod?->method_code ?? '')));
            if ($code === '') {
                continue;
            }
            $map[$code] = ($map[$code] ?? 0) + (float) $payment->amount;
        }

        if ($map === []) {
            return;
        }

        SalePaymentColumnMapper::replaceFromMethodMap($sale, $map);
    }

    /**
     * Offline outbox checkout may include frozen line snapshots so a wiped
     * TemporaryCart can still persist the sale.
     *
     * @return list<array<string, mixed>>
     */
    protected function normalizedOfflineCheckoutLines(array $input): array
    {
        $rows = $input['lines'] ?? null;
        if (! is_array($rows) || $rows === []) {
            return [];
        }

        $lines = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $code = trim((string) ($row['product_code'] ?? ''));
            $qty = (float) ($row['quantity'] ?? 0);
            if ($code === '' || $qty <= 0) {
                continue;
            }
            $lines[] = $row;
        }

        return $lines;
    }

    /**
     * Ensure every cart line still maps to an active, branch-visible product.
     *
     * @param  \Illuminate\Support\Collection<int, CartLine>  $lines
     * @return \Illuminate\Support\Collection<string, \App\Models\Product> keyed by lowercased product_code
     */
    protected function assertCheckoutLinesAccessible(TemporaryCart $cart, $lines, User $user)
    {
        $request = request();
        $orgId = (int) ($this->userAccess()->organizationId($user, $request) ?? $user->organization_id ?? 0);
        $isOrderEdit = (int) ($cart->superseded_sale_id ?? 0) > 0
            || filter_var($request->input('offline_order'), FILTER_VALIDATE_BOOLEAN);
        // Previous-order / offline replay may include SKUs later assigned to another
        // branch. Live new-sale adds still enforce branch visibility.
        $branchId = $isOrderEdit ? 0 : (int) ($cart->branch_id ?? $user->branch_id ?? 0);
        $catalog = app(ProductCatalogScopeService::class);

        $codes = [];
        foreach ($lines as $line) {
            $code = trim((string) ($line->product_code ?? ''));
            if ($code === '') {
                throw ValidationException::withMessages([
                    'product_code' => ['Product code is required on every cart line.'],
                ]);
            }
            $codes[] = $code;
        }

        return $catalog->findAccessibleProductsByCodes($codes, $orgId, $branchId);
    }

    protected function recordIntermediarySettlementSnapshot(
        Sale $sale,
        User $actor,
        int $cashierId,
        $lines,
        $productsByCode,
    ): void {
        $allocations = app(\App\Services\Inventory\SalesRepStockAllocationService::class);
        if (! $allocations->enabledFor($actor) || $cashierId <= 0) {
            return;
        }

        $intermediary = User::query()
            ->where('organization_id', (int) $actor->organization_id)
            ->find($cashierId);
        if (! $intermediary || $allocations->isOrganizationAdmin($intermediary) || $intermediary->is_super_admin) {
            return;
        }

        foreach ($productsByCode as $product) {
            $product->loadMissing('unit');
        }
        $wholesaleTotal = 0.0;
        $costTotal = 0.0;

        foreach ($lines as $line) {
            $product = $productsByCode->get(strtolower(trim((string) $line->product_code)));
            if (! $product) {
                continue;
            }

            $conversionFactor = \App\Services\Inventory\StockCostCalculation::conversionFactorForProduct($product);
            $quantity = (float) $line->quantity;
            $wholesalePrice = $product->intermediary_wholesale_price ?? $product->unit_price ?? 0;
            $wholesaleTotal += \App\Services\Inventory\StockCostCalculation::lineCostFromBaseQuantity(
                $quantity,
                (float) $wholesalePrice,
                $conversionFactor,
            );
            $costTotal += \App\Services\Inventory\StockCostCalculation::lineCostFromBaseQuantity(
                $quantity,
                (float) ($product->last_cost_price ?? 0),
                $conversionFactor,
            );
        }

        DB::table('intermediary_sale_settlement_snapshots')->updateOrInsert(
            ['sale_id' => (int) $sale->id],
            [
                'organization_id' => (int) $sale->organization_id,
                'branch_id' => $sale->branch_id !== null ? (int) $sale->branch_id : null,
                'intermediary_user_id' => $cashierId,
                'retail_sales_total' => (float) $sale->order_total,
                'wholesale_total' => round($wholesaleTotal, 2),
                'cost_total' => round($costTotal, 2),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );
    }

    /** Buyer KRA PIN for eTIMS — explicit checkout input, then linked customer record. */
    protected function resolveCheckoutBuyerPin(?string $inputPin, ?Customer $customer, ?int $customerNum): ?string
    {
        $pin = trim((string) ($inputPin ?? ''));
        if ($pin !== '') {
            return $pin;
        }

        if ($customer) {
            $pin = trim((string) ($customer->kra_pin ?? ''));
            if ($pin !== '') {
                return $pin;
            }
        }

        if ($customerNum) {
            $resolved = Customer::query()
                ->where('customer_num', $customerNum)
                ->whereNull('deleted_at')
                ->value('kra_pin');
            $pin = trim((string) ($resolved ?? ''));

            return $pin !== '' ? $pin : null;
        }

        return null;
    }

    /** Order # stored on kra_responses — POS uses daily Cash Sales ticket. */
    protected function kraDisplayOrderNo(Sale $sale): int
    {
        return app(CheckoutKraSubmissionService::class)->displayOrderNo($sale);
    }
}
