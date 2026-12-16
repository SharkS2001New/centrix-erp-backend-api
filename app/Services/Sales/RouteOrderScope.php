<?php

namespace App\Services\Sales;

use App\Models\Customer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Route orders: sales tied to a route directly or via the customer's assigned route.
 */
class RouteOrderScope
{
    public const CUSTOMER_JOIN_ALIAS = 'route_order_customers';

    public const DEFAULT_INCLUDE_NORMAL_ORDERS = true;

    /** @param  array<string, mixed>  $distributionSettings */
    public static function includeNormalOrders(array $distributionSettings): bool
    {
        if (! array_key_exists('include_normal_orders_in_loading_list', $distributionSettings)) {
            return self::DEFAULT_INCLUDE_NORMAL_ORDERS;
        }

        return (bool) $distributionSettings['include_normal_orders_in_loading_list'];
    }

    public static function includePosRouteOrders(bool $externalPosEnabled): bool
    {
        return $externalPosEnabled;
    }

    public static function effectiveRouteIdSql(): string
    {
        return 'COALESCE(sales.route_id, '.self::CUSTOMER_JOIN_ALIAS.'.route_id)';
    }

    public static function hasCustomerRouteJoin(Builder $query): bool
    {
        foreach ($query->getQuery()->joins ?? [] as $join) {
            $table = (string) ($join->table ?? '');
            if ($table === self::CUSTOMER_JOIN_ALIAS || str_contains($table, self::CUSTOMER_JOIN_ALIAS)) {
                return true;
            }
        }

        return false;
    }

    public static function withCustomerRouteJoin(Builder $query): Builder
    {
        if (self::hasCustomerRouteJoin($query)) {
            return $query;
        }

        return $query->leftJoin(
            'customers as '.self::CUSTOMER_JOIN_ALIAS,
            function ($join) {
                $join->on(self::CUSTOMER_JOIN_ALIAS.'.customer_num', '=', 'sales.customer_num')
                    ->whereColumn(self::CUSTOMER_JOIN_ALIAS.'.organization_id', 'sales.organization_id');
            },
        );
    }

    public static function applyChannelScope(
        Builder $query,
        bool $includeNormalOrders = self::DEFAULT_INCLUDE_NORMAL_ORDERS,
        bool $includePosOrders = true,
    ): Builder {
        return $query->where(function (Builder $sub) use ($includeNormalOrders, $includePosOrders) {
            $sub->where('sales.channel', 'mobile');
            if ($includePosOrders) {
                $sub->orWhere('sales.channel', 'pos');
            }
            if ($includeNormalOrders) {
                $sub->orWhere(function (Builder $backoffice) {
                    $backoffice->whereIn('sales.channel', ['backend', 'backoffice', 'whatsapp'])
                        ->orWhereIn('sales.order_source', ['backend', 'backoffice', 'whatsapp']);
                });
            }
        });
    }

    public static function apply(Builder $query, bool $includeNormalOrders = self::DEFAULT_INCLUDE_NORMAL_ORDERS, bool $includePosOrders = true): Builder
    {
        return self::applyForLoadingList($query, $includeNormalOrders, $includePosOrders);
    }

    /**
     * Orders eligible for distribution loading lists, dispatch trips, and route orders.
     */
    public static function applyForLoadingList(
        Builder $query,
        bool $includeNormalOrders = self::DEFAULT_INCLUDE_NORMAL_ORDERS,
        bool $includePosOrders = true,
    ): Builder {
        self::withCustomerRouteJoin($query);

        return $query
            ->whereNotNull(DB::raw(self::effectiveRouteIdSql()))
            ->where(function (Builder $sub) use ($includeNormalOrders, $includePosOrders) {
                self::applyChannelScope($sub, $includeNormalOrders, $includePosOrders);
            });
    }

    public static function applyRouteFilter(Builder $query, int $routeId): Builder
    {
        self::withCustomerRouteJoin($query);

        return $query->where(DB::raw(self::effectiveRouteIdSql()), $routeId);
    }

    public static function matches(?object $sale, bool $includeNormalOrders = self::DEFAULT_INCLUDE_NORMAL_ORDERS, bool $includePosOrders = true): bool
    {
        return self::eligibleForLoadingList($sale, $includeNormalOrders, $includePosOrders);
    }

    public static function effectiveRouteId(?object $sale): ?int
    {
        if ($sale === null) {
            return null;
        }

        $routeId = $sale->route_id ?? $sale->customer?->route_id ?? null;

        return $routeId ? (int) $routeId : null;
    }

    public static function eligibleForLoadingList(
        ?object $sale,
        bool $includeNormalOrders = self::DEFAULT_INCLUDE_NORMAL_ORDERS,
        bool $includePosOrders = true,
    ): bool {
        if ($sale === null || ! self::effectiveRouteId($sale)) {
            return false;
        }

        $channel = (string) ($sale->channel ?? '');
        $orderSource = (string) ($sale->order_source ?? '');

        if ($channel === 'mobile') {
            return true;
        }

        if ($channel === 'pos') {
            return $includePosOrders;
        }

        if (! $includeNormalOrders) {
            return false;
        }

        return in_array($channel, ['backend', 'backoffice', 'whatsapp'], true)
            || in_array($orderSource, ['backend', 'backoffice', 'whatsapp'], true);
    }

    /**
     * Shop Debtors: unpaid / partial / paid queues for saved regular & debtor customers
     * only (never walk-in / route / soft-deleted).
     *
     * Paid bucket is settled credit/AR only (is_credit_sale) — ordinary cash sales to a
     * registered customer or walk-in POS tickets must not appear on Paid Debtors.
     *
     * @param  string|null  $paymentBucket  unpaid|partial|paid when known
     */
    public static function applyShopDebtors(Builder $query, ?string $paymentBucket = null): Builder
    {
        $query
            ->whereNotNull('sales.customer_num')
            ->where('sales.customer_num', '>', 0)
            ->where(function ($parked) {
                $parked->where('sales.status', '!=', 'pending')
                    ->orWhereRaw(
                        "COALESCE(JSON_UNQUOTE(JSON_EXTRACT(sales.fulfillment_meta, '$.as_mobile_pending_order')), 'false') NOT IN ('true', '1')",
                    );
            })
            ->whereExists(function ($sub) {
                $sub->select(DB::raw('1'))
                    ->from('customers')
                    ->whereColumn('customers.customer_num', 'sales.customer_num')
                    ->whereColumn('customers.organization_id', 'sales.organization_id')
                    ->whereNull('customers.deleted_at')
                    ->whereIn('customers.customer_type', ['regular', 'debtor']);
            });

        if ($paymentBucket !== null
            && \App\Support\SalePaymentStatus::normalizeLabel($paymentBucket) === \App\Support\SalePaymentStatus::PAID
        ) {
            $query->where('sales.is_credit_sale', 1);
        }

        return $query;
    }

    /**
     * Saved shop customer eligible for AR / convert-to-unpaid / Shop Debtors.
     */
    public static function findShopDebtorCustomer(int $organizationId, ?int $customerNum): ?Customer
    {
        if (! $customerNum || $customerNum <= 0) {
            return null;
        }

        return Customer::query()
            ->where('organization_id', $organizationId)
            ->where('customer_num', $customerNum)
            ->whereNull('deleted_at')
            ->whereIn('customer_type', ['regular', 'debtor'])
            ->first();
    }
}