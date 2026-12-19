<?php

namespace App\Observers;

use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\User;
use App\Services\Accounting\CustomerInvoiceService;
use App\Services\Cache\CompletedSalesCacheService;
use App\Services\Erp\ErpContext;
use App\Services\Organization\OrganizationReferenceDataService;
use App\Services\Sales\MobileSalesService;
use App\Services\Sales\SaleRouteResolver;
use App\Support\EffectiveSaleDate;
use App\Support\SalePaymentStatus;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

class SaleObserver
{
    public function saving(Sale $sale): void
    {
        $this->syncCustomMethodAmountPaid($sale);

        // payment_status is a denormalized cache — always rewrite from amounts so
        // badges, reminders, and any leftover label readers stay truthful.
        SalePaymentStatus::syncModel($sale);

        if (EffectiveSaleDate::columnExists()) {
            $sale->effective_sale_date = EffectiveSaleDate::resolve(
                $sale->completed_at ? \Carbon\Carbon::parse($sale->completed_at) : null,
                $sale->created_at ? \Carbon\Carbon::parse($sale->created_at) : null,
            );
        }

        if ($sale->route_id || ! $sale->customer_num || ! $sale->organization_id) {
            return;
        }

        $organization = $sale->organization ?? $sale->organization()->first();
        if (! $organization) {
            return;
        }

        $gate = app(ErpContext::class)->gateForOrganization($organization);
        $routeId = app(SaleRouteResolver::class)->resolveFromCustomer(
            (int) $sale->customer_num,
            $gate,
            (string) ($sale->channel ?: 'backend'),
        );

        if ($routeId) {
            $sale->route_id = $routeId;
        }
    }

    private function syncCustomMethodAmountPaid(Sale $sale): void
    {
        if (
            ! $sale->exists
            || ! $sale->getKey()
            || in_array((string) $sale->status, ['cancelled', 'expired'], true)
            || (float) ($sale->amount_paid ?? 0) + SalePaymentStatus::EPSILON >= (float) ($sale->order_total ?? 0)
            || blank($sale->payment_method_code)
            || app(OrganizationReferenceDataService::class)
                ->isSystemMethodCode((string) $sale->payment_method_code)
            || ! Schema::hasTable('sale_payments')
        ) {
            return;
        }

        $recordedPayments = (float) SalePayment::query()
            ->where('sale_id', $sale->getKey())
            ->sum('amount');

        if ($recordedPayments > (float) ($sale->amount_paid ?? 0) + SalePaymentStatus::EPSILON) {
            $sale->amount_paid = $recordedPayments;
        }
    }

    public function created(Sale $sale): void
    {
        $this->syncCustomerInvoice($sale);
        $this->invalidateMobileRepCaches($sale);
    }

    public function updated(Sale $sale): void
    {
        if ($sale->wasChanged(['customer_num', 'order_total', 'amount_paid', 'payment_status', 'total_vat', 'status'])) {
            $this->syncCustomerInvoice($sale);
        }

        if ($sale->wasChanged(['status', 'order_total', 'amount_paid', 'payment_status', 'customer_num', 'archived', 'deleted_at', 'cashier_id', 'created_at', 'channel'])) {
            app(CompletedSalesCacheService::class)->invalidateForSale($sale);
            $this->invalidateMobileRepCaches($sale);
            // Previous-order edits may move created_at back to the original sale day —
            // also clear the day the row was first written (usually today).
            if ($sale->wasChanged('created_at') && $sale->getOriginal('created_at')) {
                $originalDate = Carbon::parse($sale->getOriginal('created_at'))->startOfDay();
                $currentDate = $sale->created_at
                    ? Carbon::parse($sale->created_at)->startOfDay()
                    : null;
                if (! $currentDate || ! $originalDate->equalTo($currentDate)) {
                    if ($sale->cashier_id) {
                        $cashier = User::query()->find($sale->cashier_id);
                        if ($cashier) {
                            app(MobileSalesService::class)->invalidateDashboardForUser($cashier, $originalDate);
                        }
                    }
                }
            }
            // If cashier was reassigned, clear the previous rep's dashboard too.
            if ($sale->wasChanged('cashier_id') && $sale->getOriginal('cashier_id')) {
                $previousCashier = User::query()->find($sale->getOriginal('cashier_id'));
                if ($previousCashier) {
                    $date = $sale->created_at
                        ? Carbon::parse($sale->created_at)->startOfDay()
                        : now()->startOfDay();
                    app(MobileSalesService::class)->invalidateDashboardForUser($previousCashier, $date);
                }
            }
        }
    }

    public function deleted(Sale $sale): void
    {
        app(CompletedSalesCacheService::class)->invalidateForSale($sale);
        $this->invalidateMobileRepCaches($sale);
    }

    protected function invalidateMobileRepCaches(Sale $sale): void
    {
        if (! $sale->cashier_id) {
            return;
        }

        $cashier = User::query()->find($sale->cashier_id);
        if (! $cashier) {
            return;
        }

        $date = $sale->created_at
            ? Carbon::parse($sale->created_at)->startOfDay()
            : now()->startOfDay();
        app(MobileSalesService::class)->invalidateDashboardForUser($cashier, $date);
    }

    protected function syncCustomerInvoice(Sale $sale): void
    {
        if (! $sale->customer_num) {
            return;
        }

        // Mobile checkout sets this so AR/loyalty finish after the HTTP response
        // (SaleObserver ensureForSale + balance refresh are multi-second on busy customers).
        $meta = is_array($sale->fulfillment_meta) ? $sale->fulfillment_meta : [];
        if (! empty($meta['as_mobile_pending_order']) && (string) $sale->status === 'pending') {
            return;
        }
        if (! empty($meta['mobile_deferred_ar'])) {
            return;
        }

        $userId = $sale->cashier_id ?? $sale->created_by;
        if (! $userId) {
            return;
        }

        $user = User::query()->find($userId);
        if (! $user) {
            return;
        }

        // Full return / cancel: hide AR invoice from Customer invoices (not "Paid").
        if (
            in_array((string) $sale->status, ['cancelled'], true)
            || (float) $sale->order_total <= 0.01
        ) {
            app(CustomerInvoiceService::class)->voidForCancelledSale($sale, $user);

            return;
        }

        app(CustomerInvoiceService::class)->ensureForSale($sale, $user);
    }
}
