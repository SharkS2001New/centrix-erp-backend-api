<?php

namespace App\Services\Sales;

use App\Models\Customer;
use App\Models\CustomerReturn;
use App\Models\Expense;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\User;
use App\Services\Auth\UserAccessService;
use App\Services\Auth\UserLoginChannelService;
use App\Services\Auth\UserMobileOrderScopeService;
use App\Services\Auth\UserPermissionService;
use App\Services\Cache\CompletedSalesCacheService;
use App\Services\Cache\OrganizationCache;
use App\Services\Erp\CapabilityGate;
use App\Services\Erp\ErpContext;
use App\Services\Erp\OrderWorkflowService;
use App\Services\Inventory\StockUomDisplayService;
use App\Support\SalesReportUserScope;
use App\Support\SqlLikeSearch;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MobileSalesService
{
    public function __construct(
        protected UserAccessService $access,
        protected UserMobileOrderScopeService $mobileScope,
        protected ErpContext $erp,
        protected PosOrderEditService $posOrderEdit,
    ) {}

    protected function routeExpenses(): MobileRouteExpenseService
    {
        return app(MobileRouteExpenseService::class);
    }

    /**
     * @return array{
     *     summary: array<string, int|float>,
     *     recent_orders: list<array<string, mixed>>,
     *     weekly_sales: list<array<string, mixed>>,
     *     monthly_sales: list<array<string, mixed>>
     * }
     */
    public function dashboard(User $user, ?Carbon $from = null, ?Carbon $to = null, bool $allChannels = false): array
    {
        $to ??= now()->startOfDay();
        $from ??= $to->copy();

        if ($allChannels && ! $this->mobileScope->canUseAllChannels($user)) {
            $allChannels = false;
        }

        $orgId = (int) ($user->organization_id ?? 0);
        $ttl = (int) config('cache.mobile_dashboard_ttl', 60);
        $cacheable = $orgId > 0 && $ttl > 0 && $from->isSameDay($to);

        $build = fn (): array => $this->buildDashboardPayload($user, $from, $to, $allChannels);

        if (! $cacheable) {
            return $build();
        }

        $key = sprintf(
            'mobile-dashboard:u%d:%s:%d',
            (int) $user->id,
            $from->toDateString(),
            $allChannels ? 1 : 0,
        );

        return OrganizationCache::remember($orgId, $key, $ttl, $build);
    }

    /** Drop cached same-day dashboard payloads for a rep after checkout or order changes. */
    public function invalidateDashboardForUser(User $user, ?Carbon $date = null): void
    {
        $orgId = (int) ($user->organization_id ?? 0);
        if ($orgId <= 0) {
            return;
        }

        $date ??= now()->startOfDay();
        $dateKey = $date->toDateString();

        foreach ([0, 1] as $allChannelsFlag) {
            OrganizationCache::forget(
                $orgId,
                sprintf(
                    'mobile-dashboard:u%d:%s:%d',
                    (int) $user->id,
                    $dateKey,
                    $allChannelsFlag,
                ),
            );
            OrganizationCache::forget(
                $orgId,
                sprintf(
                    'mobile-reconciliation:u%d:%s:%d',
                    (int) $user->id,
                    $date->copy()->startOfMonth()->format('Y-m'),
                    $allChannelsFlag,
                ),
            );
            OrganizationCache::forget(
                $orgId,
                sprintf(
                    'mobile-today-orders:u%d:%s:%d',
                    (int) $user->id,
                    $dateKey,
                    $allChannelsFlag,
                ),
            );
        }

        $completed = app(CompletedSalesCacheService::class);
        $completed->forgetMobileDay($orgId, (int) $user->id, $dateKey, false);
        $completed->forgetMobileDay($orgId, (int) $user->id, $dateKey, true);
    }

    /**
     * @return array{
     *     summary: array<string, int|float>,
     *     recent_orders: list<array<string, mixed>>,
     *     weekly_sales: list<array<string, mixed>>,
     *     monthly_sales: list<array<string, mixed>>
     * }
     */
    protected function buildDashboardPayload(User $user, Carbon $from, Carbon $to, bool $allChannels): array
    {
        $salesQuery = $this->mobileSalesQuery($user, $allChannels);
        $this->applyCreatedAtDayRange($salesQuery, $from, $to);
        $salesQuery->where('status', '!=', 'cancelled');

        $summaryRow = (clone $salesQuery)
            ->selectRaw('COUNT(*) as order_count')
            ->selectRaw('COALESCE(ROUND(SUM(total_vat), 2), 0) as vat_total')
            ->selectRaw('COALESCE(ROUND(SUM(order_total), 2), 0) as order_total')
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN payment_status = ? OR status IN (?, ?, ?) THEN 1 ELSE 0 END), 0) as paid_count',
                ['paid', 'paid', 'completed', 'delivered'],
            )
            ->first();

        $orgId = (int) ($user->organization_id ?? 0);
        $customerCount = $orgId > 0
            ? (int) OrganizationCache::remember(
                $orgId,
                sprintf(
                    'mobile-customer-count:u%d:b%s',
                    (int) $user->id,
                    (string) ($user->branch_id ?? 'all'),
                ),
                300,
                function () use ($user) {
                    $customerCountQuery = Customer::query()
                        ->whereNull('deleted_at')
                        ->when(
                            $user->organization_id,
                            fn (Builder $q) => $q->where('organization_id', $user->organization_id),
                        );
                    $this->access->scopeBranchIfLimited($customerCountQuery, $user);
                    $this->mobileScope->applyCustomerScope($customerCountQuery, $user);

                    return (int) $customerCountQuery->count();
                },
            )
            : 0;

        $trendFrom = $to->copy()->subDays(29);
        // Loads sales + approved expenses by day once — reused for weekly/monthly charts and summary.
        $trendRows = $this->trendSalesRows($user, $trendFrom, $to, $allChannels);
        $weekStart = $to->copy()->subDays(6)->toDateString();
        $fromKey = $from->toDateString();
        $toKey = $to->toDateString();
        $expenseTotal = round((float) $trendRows
            ->filter(function ($row) use ($fromKey, $toKey) {
                $day = Carbon::parse($row->sale_day)->toDateString();

                return $day >= $fromKey && $day <= $toKey;
            })
            ->sum(fn ($row) => (float) ($row->expense_amount ?? 0)), 2);

        return [
            'mobile_context' => $this->mobileScope->mobileContext($user),
            'summary' => array_merge([
                'NoofOrders' => (int) ($summaryRow->order_count ?? 0),
                'vatTotals' => (float) ($summaryRow->vat_total ?? 0),
                'orderTotals' => round((float) ($summaryRow->order_total ?? 0) - $expenseTotal, 2),
                'expenseTotals' => $expenseTotal,
                'noofPaidOrders' => (int) ($summaryRow->paid_count ?? 0),
                'noofCustomers' => $customerCount,
            ], $this->workflowQueueCounts($user, $allChannels)),
            'recent_orders' => $this->recentOrders($user, $from, $to, $allChannels),
            'weekly_sales' => $this->formatTrendSales(
                $trendRows->filter(fn ($row) => (string) $row->sale_day >= $weekStart)->values(),
            ),
            'monthly_sales' => $this->formatTrendSales($trendRows),
        ];
    }

    /**
     * @return array{data: list<array<string, mixed>>, meta: array<string, mixed>}
     */
    public function listOrders(User $user, array $filters = []): array
    {
        $cache = app(CompletedSalesCacheService::class);
        $allCashiers = $this->shouldIncludeAllCashierOrders($user, $filters);
        $cacheSensitiveFilter = filled($filters['payment_status'] ?? null)
            || filter_var($filters['unpaid_first'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $cachedList = ($allCashiers || $cacheSensitiveFilter)
            ? null
            : $cache->getMobileListFromCache($user, $filters);
        if ($cachedList !== null) {
            // Past-day cache only — previous-day mobile mutations are blocked, so edit/cancel stay off.
            // Print / collect still follow configured workflow stages (non-mutating).
            $gate = $this->erp->gateForUser($user);
            $workflow = OrderWorkflowService::forGate($gate);
            $checkout = app(MobileCheckoutSettings::class);
            $salesSettings = $gate->moduleSettings('sales');
            $cachedList['data'] = collect($cachedList['data'] ?? [])
                ->map(function (array $row) use ($user, $workflow, $checkout, $salesSettings) {
                    $status = (string) ($row['status'] ?? '');
                    $channel = (string) ($row['channel'] ?? 'mobile');
                    $canCollectPayment = $workflow->canCollectPaymentForOrder(
                        $status,
                        $channel,
                        (string) ($row['payment_status'] ?? ''),
                    ) && $this->allowsPostOrderPaymentCollection(
                        $user,
                        $salesSettings,
                        $channel,
                        $checkout,
                    );

                    return array_merge($row, [
                        'can_edit' => false,
                        'can_cancel' => false,
                        'can_direct_cancel' => false,
                        'can_request_cancellation' => false,
                        // Explicit reprint is always allowed (unpaid / cancelled / any stage).
                        'can_print_invoice' => true,
                        'can_collect_payment' => $canCollectPayment,
                        'can_collect_partial_payment' => $canCollectPayment
                            && filter_var(
                                $salesSettings['allow_credit_pay_now'] ?? false,
                                FILTER_VALIDATE_BOOLEAN,
                            ),
                        'can_convert_to_paid' => $workflow->canConvertToPaidForOrder(
                            $status,
                            $channel,
                            (string) ($row['payment_status'] ?? ''),
                        ),
                        'can_convert_to_unpaid' => $workflow->canConvertToUnpaidForOrder(
                            $status,
                            $channel,
                            (string) ($row['payment_status'] ?? ''),
                        ) && (int) ($row['customer_num'] ?? 0) > 0,
                        'can_return' => $workflow->isCustomerReturnStatus($status, $channel),
                    ]);
                })
                ->values()
                ->all();

            $cachedList['meta'] = is_array($cachedList['meta'] ?? null) ? $cachedList['meta'] : [];
            $cachedList['meta']['summary'] = $this->expenseAdjustedListSummary(
                $user,
                $filters,
                $cachedList['data'] ?? [],
                $cachedList['meta']['summary'] ?? null,
                (int) ($cachedList['meta']['total'] ?? count($cachedList['data'] ?? [])),
            );

            return $cachedList;
        }

        $todayTtl = (int) config('cache.mobile_today_orders_ttl', 45);
        $orgId = (int) ($user->organization_id ?? 0);
        if (
            ! $allCashiers
            && ! $cacheSensitiveFilter
            && $orgId > 0
            && $todayTtl > 0
            && $this->isCacheableTodayOrdersList($filters)
        ) {
            $allChannelsFlag = filter_var($filters['all_channels'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
            $key = sprintf(
                'mobile-today-orders:u%d:%s:%d',
                (int) $user->id,
                now()->toDateString(),
                $allChannelsFlag,
            );

            return OrganizationCache::remember(
                $orgId,
                $key,
                $todayTtl,
                fn (): array => $this->buildLiveOrderList($user, $filters),
            );
        }

        return $this->buildLiveOrderList($user, $filters);
    }

    /**
     * Sales by User report drill-down. The caller must be authorized by the
     * report route; results remain scoped to the user's organization/branches.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function listReportCashierOrders(
        User $user,
        array $filters,
        bool $allowReportDrilldown = false,
    ): array
    {
        return $this->buildLiveOrderList($user, [
            ...$filters,
            'all_channels' => true,
            'all_cashiers' => true,
        ], reportDrilldown: $allowReportDrilldown);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    protected function isCacheableTodayOrdersList(array $filters): bool
    {
        if ((int) ($filters['page'] ?? 1) > 1) {
            return false;
        }

        if (filled($filters['branch_id'] ?? null) ||
            strtolower(trim((string) ($filters['status'] ?? ''))) === 'all') {
            return false;
        }

        if (filled($filters['q'] ?? null)) {
            return false;
        }

        if (in_array((string) ($filters['status'] ?? ''), ['pending_approval', 'editable'], true)) {
            return false;
        }

        $from = isset($filters['from_date'])
            ? Carbon::parse((string) $filters['from_date'])->toDateString()
            : now()->toDateString();
        $to = isset($filters['to_date'])
            ? Carbon::parse((string) $filters['to_date'])->toDateString()
            : $from;

        return $from === $to && $from === now()->toDateString();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{data: list<array<string, mixed>>, meta: array<string, mixed>}
     */
    protected function buildLiveOrderList(
        User $user,
        array $filters,
        bool $reportDrilldown = false,
    ): array
    {
        $cache = app(CompletedSalesCacheService::class);

        $from = isset($filters['from_date'])
            ? Carbon::parse($filters['from_date'])->startOfDay()
            : now()->startOfDay();
        $to = isset($filters['to_date'])
            ? Carbon::parse($filters['to_date'])->startOfDay()
            : now()->startOfDay();

        if ($from->gt($to)) {
            [$from, $to] = [$to->copy(), $from->copy()];
        }

        $allChannels = filter_var($filters['all_channels'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($allChannels && ! $reportDrilldown && ! $this->mobileScope->canUseAllChannels($user)) {
            $allChannels = false;
        }
        $allCashiers = $reportDrilldown || $this->shouldIncludeAllCashierOrders($user, $filters);
        $cacheSensitiveFilter = filled($filters['payment_status'] ?? null)
            || filter_var($filters['unpaid_first'] ?? false, FILTER_VALIDATE_BOOLEAN);

        // List cards use order_discount only — skip withSum(items.discount_given).
        $query = $this->mobileSalesQuery($user, $allChannels, $allCashiers)
            ->select($this->orderListColumns())
            ->withCount('items')
            ->with([
                'customer:customer_num,customer_name,organization_id',
                'branch:id,branch_name,branch_address,branch_phone,branch_email',
            ]);
        $cashierId = $allCashiers ? max(0, (int) ($filters['cashier_id'] ?? 0)) : 0;
        if ($cashierId > 0) {
            $query->where('sales.cashier_id', $cashierId);
        }
        $this->access->applyBranchListFilter($query, $user, request(), 'sales.branch_id');

        $statusFilter = strtolower(trim((string) ($filters['status'] ?? '')));
        $paymentStatusFilter = strtolower(trim((string) ($filters['payment_status'] ?? '')));
        $allStatuses = $statusFilter === 'all';
        $knownStatuses = [
            'draft', 'held', 'booked', 'pending', 'unpaid', 'pending_payment', 'paid',
            'processed', 'delivered', 'completed', 'cancelled', 'expired',
            'pending_approval', 'editable',
        ];
        $workflowStatus = in_array($statusFilter, $knownStatuses, true) ? $statusFilter : null;

        $search = trim((string) ($filters['q'] ?? ''));
        $globalSearch = $search !== ''
            && filter_var($filters['global_search'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $isExactOrderLookup = $search !== '' && ctype_digit($search);
        $hasExplicitDates = filled($filters['from_date'] ?? null) || filled($filters['to_date'] ?? null);

        // Date window: always when dates are sent (Sales by date / Today).
        // Default browse without status → today. Approval queues without dates stay unscoped.
        if (! $globalSearch &&
            ! $isExactOrderLookup &&
            ($hasExplicitDates || ($workflowStatus === null && ! $allStatuses))) {
            $this->applyCreatedAtDayRange($query, $from, $to);
        }

        if ($paymentStatusFilter === 'unpaid') {
            $query->where(function (Builder $paymentQuery): void {
                $paymentQuery
                    ->whereIn('sales.payment_status', ['unpaid', 'partial', 'partially_paid'])
                    ->orWhere(function (Builder $legacyQuery): void {
                        $legacyQuery
                            ->whereNull('sales.payment_status')
                            ->whereIn('sales.status', [
                                'draft', 'held', 'booked', 'pending', 'unpaid',
                                'pending_payment', 'pending_approval', 'editable',
                            ]);
                    });
            });
        } elseif ($paymentStatusFilter === 'partial') {
            $query->where(function (Builder $paymentQuery): void {
                $paymentQuery
                    ->whereIn('sales.payment_status', ['partial', 'partially_paid'])
                    ->orWhere(function (Builder $legacyQuery): void {
                        $legacyQuery
                            ->whereNull('sales.payment_status')
                            ->whereRaw('COALESCE(sales.amount_paid, 0) > 0.01')
                            ->whereRaw('COALESCE(sales.amount_paid, 0) < sales.order_total - 0.01');
                    });
            });
        } elseif ($paymentStatusFilter === 'paid') {
            $query->where(function (Builder $paymentQuery): void {
                $paymentQuery
                    ->where('sales.payment_status', 'paid')
                    ->orWhere(function (Builder $legacyQuery): void {
                        $legacyQuery
                            ->whereNull('sales.payment_status')
                            ->whereIn('sales.status', ['paid', 'processed', 'delivered', 'completed']);
                    });
            });
        } elseif ($workflowStatus !== null) {
            $query->where('status', $workflowStatus);
        } else {
            $query->where('status', '!=', 'cancelled');
        }
        if ($paymentStatusFilter !== '') {
            $query->where('sales.status', '!=', 'cancelled');
        }

        if (filter_var($filters['unpaid_first'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $query->orderByRaw(
                "CASE WHEN sales.payment_status IN ('unpaid', 'partial', 'partially_paid') "
                .'OR (sales.payment_status IS NULL AND sales.status IN '
                ."('draft', 'held', 'booked', 'pending', 'unpaid', 'pending_payment', "
                ."'pending_approval', 'editable')) THEN 0 ELSE 1 END",
            );
        }
        $query->orderByDesc('id');

        if ($search !== '') {
            SqlLikeSearch::applySalesOrderSearch($query, $search, includeCustomerRelation: ! ctype_digit($search));
        }

        $perPage = min(max((int) ($filters['per_page'] ?? 25), 1), 200);
        $dateScoped = ! $globalSearch &&
            ! $isExactOrderLookup &&
            ($hasExplicitDates || ($workflowStatus === null && ! $allStatuses));
        $summaryQuery = clone $query;
        $requestedPage = max(1, (int) ($filters['page'] ?? 1));
        $isLaterPage = $requestedPage > 1;
        // Page 1: one COUNT+SUM aggregate then forPage — avoid Laravel paginate()'s second COUNT.
        if ($isLaterPage) {
            $page = $query->simplePaginate($perPage);
            $listSummary = [];
        } else {
            // Eloquent cloneWithout(['columns']) does not clear the base query select list;
            // selectRaw() would APPEND and trip MySQL ONLY_FULL_GROUP_BY. Replace columns.
            $agg = (clone $summaryQuery)
                ->select([
                    DB::raw('COUNT(*) as order_count'),
                    DB::raw('COALESCE(SUM(sales.order_total), 0) as gross_total'),
                ])
                ->reorder()
                ->first();
            $orderCount = (int) ($agg->order_count ?? 0);
            $grossTotal = round((float) ($agg->gross_total ?? 0), 2);
            $items = $query->forPage(1, $perPage)->get();
            $page = new \Illuminate\Pagination\LengthAwarePaginator(
                $items,
                $orderCount,
                $perPage,
                1,
                ['path' => request()->url(), 'query' => request()->query()],
            );
            $listSummary = $this->buildOrderListSummary(
                $summaryQuery,
                $search,
                (int) ($user->organization_id ?? 0),
                $user,
                $from,
                $to,
                $dateScoped && $search === '',
                $orderCount,
                $grossTotal,
                $allCashiers,
                $cashierId > 0 ? $cashierId : null,
            );
        }
        $gate = $this->erp->gateForUser($user);
        $presentation = app(SaleOrderPresentationService::class);
        $cancelCaps = $this->cancellationCapabilitiesTemplate($user, $gate);

        $result = [
            'data' => collect($page->items())
                ->map(fn (Sale $sale) => array_merge(
                    $this->presentOrderSummary($sale, $user, $presentation),
                    $this->orderCapabilityFlags($sale, $user, $gate, $cancelCaps),
                ))
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $isLaterPage
                    ? ($page->hasMorePages() ? $page->currentPage() + 1 : $page->currentPage())
                    : $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $isLaterPage
                    ? (($page->currentPage() - 1) * $page->perPage())
                        + count($page->items())
                        + ($page->hasMorePages() ? 1 : 0)
                    : $page->total(),
                'summary' => $listSummary,
            ],
        ];

        if (
            ! $allCashiers
            && ! $cacheSensitiveFilter
            && $cache->canServeMobileListFromCache($filters)
            && (int) ($filters['page'] ?? 1) === 1
            && isset($filters['from_date'])
            && $cache->isPastDate(Carbon::parse((string) $filters['from_date'])->toDateString())
        ) {
            $orgId = (int) ($user->organization_id ?? 0);
            if ($orgId > 0) {
                $date = Carbon::parse((string) $filters['from_date'])->toDateString();
                $allChannelsFlag = filter_var($filters['all_channels'] ?? false, FILTER_VALIDATE_BOOLEAN);
                $cache->putMobileDayList($orgId, (int) $user->id, $date, $allChannelsFlag, [
                    'data' => collect($result['data'])
                        ->map(fn (array $row) => collect($row)->except([
                            'can_edit',
                            'can_cancel',
                            'can_direct_cancel',
                            'can_request_cancellation',
                            'can_print_invoice',
                            'can_collect_payment',
                            'can_convert_to_paid',
                            'can_convert_to_unpaid',
                            'can_return',
                        ])->all())
                        ->values()
                        ->all(),
                    'meta' => $result['meta'],
                ]);
            }
        }

        return $result;
    }

    /**
     * KPI strip for mobile Today / Sales-by-date lists.
     * When q matches line products, also return sold qty labels (e.g. "3 Bag, 20 kg").
     *
     * @param  Builder<Sale>  $query
     * @return array{
     *     order_count: int,
     *     order_total: float,
     *     gross_total: float,
     *     expense_total: float,
     *     matched_qty_label: ?string,
     *     matched_products: list<array{product_code: string, product_name: string, qty_label: string, qty: float}>
     * }
     */
    protected function buildOrderListSummary(
        Builder $query,
        string $search,
        int $organizationId,
        User $user,
        Carbon $from,
        Carbon $to,
        bool $deductExpenses,
        int $orderCount,
        ?float $precomputedGrossTotal = null,
        bool $allCashiers = false,
        ?int $cashierId = null,
    ): array {
        $grossTotal = $precomputedGrossTotal !== null
            ? round($precomputedGrossTotal, 2)
            : round((float) (clone $query)->sum('sales.order_total'), 2);
        $expenseTotal = 0.0;
        if ($deductExpenses) {
            $expenseTotal = $allCashiers
                ? $this->routeExpenses()->approvedTotalForManagerBetween(
                    $user,
                    $from,
                    $to,
                    ['cashier_id' => $cashierId],
                )
                : $this->routeExpenses()->approvedTotalForUserBetween($user, $from, $to);
        }

        $summary = [
            'order_count' => $orderCount,
            'gross_total' => $grossTotal,
            'expense_total' => $expenseTotal,
            'order_total' => round($grossTotal - $expenseTotal, 2),
            'matched_qty_label' => null,
            'matched_products' => [],
        ];

        $term = trim($search);
        if ($term === '' || ctype_digit($term) || preg_match('/^#?S0*\d+$/i', $term)) {
            return $summary;
        }

        $saleIds = (clone $query)->reorder()->select('sales.id');

        $like = '%'.SqlLikeSearch::escape($term).'%';
        $aggRows = SaleItem::query()
            ->whereIn('sale_id', $saleIds)
            ->where(function ($items) use ($like) {
                $items->where('sale_items.product_code', 'like', $like)
                    ->orWhere('sale_items.item_code', 'like', $like)
                    ->orWhereHas('product', function ($product) use ($like) {
                        $product->where('product_name', 'like', $like)
                            ->orWhere('product_code', 'like', $like);
                    });
            })
            ->selectRaw('sale_items.product_code, SUM(sale_items.quantity) as qty_sum')
            ->groupBy('sale_items.product_code')
            ->orderByDesc('qty_sum')
            ->limit(12)
            ->get();

        if ($aggRows->isEmpty()) {
            return $summary;
        }

        $codes = $aggRows->pluck('product_code')->filter()->values()->all();
        $products = Product::query()
            ->when($organizationId > 0, fn ($q) => $q->where('organization_id', $organizationId))
            ->whereIn('product_code', $codes)
            ->with(['unit'])
            ->get()
            ->keyBy('product_code');

        $qtyDisplay = app(StockUomDisplayService::class);
        $matched = [];
        foreach ($aggRows as $row) {
            $code = (string) $row->product_code;
            $qty = (float) ($row->qty_sum ?? 0);
            if ($qty <= 0) {
                continue;
            }
            $product = $products->get($code);
            $label = $qtyDisplay->formatMixedStockDisplay($qty, $product?->unit)['text'];
            $matched[] = [
                'product_code' => $code,
                'product_name' => (string) ($product?->product_name ?? $code),
                'qty_label' => $label,
                'qty' => round($qty, 4),
            ];
        }

        if ($matched === []) {
            return $summary;
        }

        $summary['matched_products'] = $matched;
        // Prefer a single combined label when one product dominates the search.
        $summary['matched_qty_label'] = count($matched) === 1
            ? $matched[0]['qty_label']
            : collect($matched)
                ->take(3)
                ->map(fn (array $row) => $row['product_name'].': '.$row['qty_label'])
                ->implode(' · ');

        return $summary;
    }

    /**
     * Recompute Today / Sales-by-date KPI totals on cached lists, including approved expenses.
     *
     * @param  array<string, mixed>  $filters
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>|null  $existing
     * @return array<string, mixed>
     */
    protected function expenseAdjustedListSummary(
        User $user,
        array $filters,
        array $rows,
        ?array $existing,
        int $orderCount,
    ): array {
        $from = isset($filters['from_date'])
            ? Carbon::parse((string) $filters['from_date'])->startOfDay()
            : now()->startOfDay();
        $to = isset($filters['to_date'])
            ? Carbon::parse((string) $filters['to_date'])->startOfDay()
            : $from->copy();
        if ($from->gt($to)) {
            [$from, $to] = [$to->copy(), $from->copy()];
        }

        $existing = is_array($existing) ? $existing : [];
        $gross = array_key_exists('gross_total', $existing)
            ? (float) $existing['gross_total']
            : collect($rows)->sum(fn (array $row) => (float) ($row['orderTotals'] ?? $row['order_total'] ?? 0));
        $expenseTotal = $this->routeExpenses()->approvedTotalForUserBetween($user, $from, $to);

        return array_merge($existing, [
            'order_count' => $orderCount > 0 ? $orderCount : (int) ($existing['order_count'] ?? count($rows)),
            'gross_total' => round($gross, 2),
            'expense_total' => $expenseTotal,
            'order_total' => round($gross - $expenseTotal, 2),
        ]);
    }

    /** @return array<string, mixed> */
    public function showOrder(
        User $user,
        int $saleId,
        bool $allChannels = false,
        bool $allCashiers = false,
        bool $reportDrilldown = false,
    ): array
    {
        if ($allChannels && ! $reportDrilldown && ! $this->mobileScope->canUseAllChannels($user)) {
            $allChannels = false;
        }
        $allCashiers = $reportDrilldown || $this->shouldIncludeAllCashierOrders($user, [
                'all_channels' => $allChannels,
                'all_cashiers' => $allCashiers,
            ]);

        // Header only first — immutable detail cache can skip the items/product graph.
        $sale = $this->mobileSalesQuery($user, $allChannels, $allCashiers)->findOrFail($saleId);

        $cache = app(CompletedSalesCacheService::class);
        $hasSerializedLines = $sale->items()
            ->whereNotNull('serial_unit_id')
            ->exists();
        if ($cache->isImmutableSale($sale) && ! $hasSerializedLines) {
            $orgId = (int) ($user->organization_id ?? 0);
            $cached = $orgId > 0 ? $cache->getSaleDetail($orgId, $saleId, 'mobile') : null;
            if (is_array($cached)) {
                return $cache->hydrateMobileOrderDetail($cached, $sale, $user);
            }
        }

        $sale->load([
            'items.serialUnit.identifiers',
            'cashier:id,username',
            'customer:customer_num,customer_name,organization_id',
            'branch:id,branch_name,branch_address,branch_phone,branch_email',
        ]);

        $flags = $this->orderCapabilityFlags($sale, $user);
        $detail = array_merge(
            $this->presentOrderSummary($sale, $user),
            $flags,
            ['items' => $this->mapOrderItems($sale)],
        );

        if ($cache->isImmutableSale($sale) && ! $hasSerializedLines) {
            $orgId = (int) ($user->organization_id ?? 0);
            if ($orgId > 0) {
                $cache->putSaleDetail($orgId, $saleId, 'mobile', collect($detail)->except([
                    'can_edit',
                    'can_cancel',
                    'can_direct_cancel',
                    'can_request_cancellation',
                    'can_print_invoice',
                    'can_collect_payment',
                    'can_convert_to_paid',
                    'can_convert_to_unpaid',
                    'can_return',
                ])->all());
            }
        }

        return $detail;
    }

    /**
     * @param  array{can_cancel: bool, can_direct_cancel: bool, can_request_cancellation: bool}|null  $cancelCaps
     * @return array{
     *     can_edit: bool,
     *     can_cancel: bool,
     *     can_direct_cancel: bool,
     *     can_request_cancellation: bool,
     *     can_print_invoice: bool,
     *     can_collect_payment: bool,
     *     can_collect_partial_payment: bool,
     *     can_return: bool
     * }
     */
    public function orderCapabilityFlags(
        Sale $sale,
        User $user,
        ?CapabilityGate $gate = null,
        ?array $cancelCaps = null,
    ): array {
        $gate ??= $this->erp->gateForUser($user);
        $workflow = OrderWorkflowService::forGate($gate);
        $status = (string) $sale->status;
        $channel = $sale->channel ?: 'mobile';
        $balanceDue = round((float) $sale->order_total - (float) ($sale->amount_paid ?? 0), 2);
        $checkout = app(MobileCheckoutSettings::class);
        $salesSettings = $gate->moduleSettings('sales');
        $canCollectPayment = $workflow->canCollectPaymentForOrder(
            $status,
            $channel,
            (string) ($sale->payment_status ?? ''),
        )
            && $balanceDue > 0.01
            && $this->allowsPostOrderPaymentCollection(
                $user,
                $salesSettings,
                $channel,
                $checkout,
            );

        return array_merge(
            [
                'can_edit' => $this->posOrderEdit->blocksPreviousDayMobileMutation($sale)
                    ? false
                    : $this->posOrderEdit->canRestoreSaleToCart($sale, $user, $gate),
                // Explicit reprint is always allowed (unpaid / cancelled / any stage).
                'can_print_invoice' => true,
                'can_collect_payment' => $canCollectPayment,
                'can_collect_partial_payment' => $canCollectPayment
                    && filter_var(
                        $salesSettings['allow_credit_pay_now'] ?? false,
                        FILTER_VALIDATE_BOOLEAN,
                    ),
                'can_convert_to_paid' => $workflow->canConvertToPaidForOrder(
                    $status,
                    $channel,
                    (string) ($sale->payment_status ?? ''),
                ),
                'can_convert_to_unpaid' => $workflow->canConvertToUnpaidForOrder(
                    $status,
                    $channel,
                    (string) ($sale->payment_status ?? ''),
                ) && (int) ($sale->customer_num ?? 0) > 0,
                'can_return' => $workflow->isCustomerReturnStatus($status, $channel),
            ],
            $this->cancellationCapabilitiesForSale(
                $sale,
                $user,
                $gate,
                $cancelCaps ?? $this->cancellationCapabilitiesTemplate($user, $gate),
            ),
        );
    }

    /** @return list<array<string, mixed>> */
    public function mapOrderItems(Sale $sale): array
    {
        // Ensure Product::image_url uses Platform R2 vs local public disk.
        \App\Services\Storage\PublicMediaR2SettingsResolver::applyToRuntime();

        $sale->loadMissing('items.serialUnit.identifiers');
        $items = $sale->items;
        $serviceExpensesByLine = Expense::query()
            ->where('service_sale_id', (int) $sale->id)
            ->get(['service_line_no', 'expense_amount', 'service_inventory_cost'])
            ->keyBy('service_line_no');
        $productCodes = $items
            ->pluck('product_code')
            ->filter(fn ($code) => is_string($code) && $code !== '')
            ->unique()
            ->values()
            ->all();
        $productsByCode = $productCodes === []
            ? collect()
            : Product::withTrashed()
                ->where('organization_id', (int) $sale->organization_id)
                ->whereIn('product_code', $productCodes)
                ->with('unit')
                ->get([
                    'product_code',
                    'product_name',
                    'unit_id',
                    'organization_id',
                    'sell_on_retail',
                    'sell_by_amount',
                    'is_service',
                    'image_path',
                ])
                ->keyBy('product_code');

        foreach ($items as $item) {
            $item->setRelation('product', $productsByCode->get((string) $item->product_code));
        }

        $returnMetaByItemId = [];
        try {
            $returnLines = app(CustomerReturnService::class)->linesFromSale($sale);
            foreach ($returnLines as $line) {
                $itemId = (int) ($line['sale_item_id'] ?? 0);
                if ($itemId > 0) {
                    $returnMetaByItemId[$itemId] = $line;
                }
            }
        } catch (\Throwable) {
            $returnMetaByItemId = [];
        }

        return $sale->items->map(function ($item) use ($returnMetaByItemId, $serviceExpensesByLine) {
            $product = $item->product;
            $isRetail = (bool) $item->on_wholesale_retail;
            $display = app(SaleLineQuantityDisplayService::class);
            $quantity = (float) $item->quantity;
            $sellingPrice = (float) $item->selling_price;
            $lineAmount = (float) $item->amount;
            $discountGiven = round((float) ($item->discount_given ?? 0), 2);
            $storedDisplayUnitPrice = $item->display_unit_price !== null
                ? (float) $item->display_unit_price
                : null;
            $measureLevel = $item->retail_measure_level;
            $displayQuantity = $product
                ? $display->entryQtyFromBase($quantity, $product, $isRetail, $measureLevel)
                : $quantity;
            $qtyDisp = $product
                ? $display->formatLineQtyDisplay(
                    $quantity,
                    $product,
                    $isRetail,
                    $item->uom,
                    $measureLevel,
                    $displayQuantity,
                )
                : trim($quantity.' '.($item->uom ?? ''));
            $displayUnitPrice = $product
                ? $display->displayUnitPrice(
                    $quantity,
                    $lineAmount,
                    $product,
                    $isRetail,
                    $discountGiven,
                    $sellingPrice,
                    $storedDisplayUnitPrice,
                    $displayQuantity,
                    $measureLevel,
                )
                : $sellingPrice;
            $displayAmount = $product
                ? $display->displayLineAmount(
                    $quantity,
                    $lineAmount,
                    $product,
                    $isRetail,
                    $discountGiven,
                    $sellingPrice,
                )
                : $lineAmount;

            if (
                $product
                && (bool) $product->sell_by_amount
                && $displayAmount <= 0.0001
                && $displayUnitPrice > 0
            ) {
                $entryQty = $display->entryQtyFromBase(
                    $quantity,
                    $product,
                    $isRetail,
                    $measureLevel,
                );
                $displayAmount = round($displayUnitPrice * $entryQty, 2);
            }

            $meta = $returnMetaByItemId[(int) $item->id] ?? null;
            // Prefer remaining returnable qty; fall back to sold qty for older clients.
            $maxReturnQty = $meta !== null
                ? (float) ($meta['max_return_qty'] ?? $quantity)
                : $quantity;
            $alreadyReturned = $meta !== null
                ? (float) ($meta['already_returned'] ?? 0)
                : 0.0;

            $unit = $product?->unit;
            $conversionFactor = max(1, (int) ($unit?->conversion_factor ?? 1));
            $usesSmallPackaging = $unit
                ? (($unit->uses_small_packaging ?? true) !== false)
                : true;

            return [
                'sale_item_id' => (int) $item->id,
                'product_code' => $item->product_code,
                'product_name' => $item->resolvedProductName(),
                'qty' => $quantity,
                'qtyDisp' => $qtyDisp,
                'display_quantity' => $displayQuantity,
                'retail_measure_level' => $measureLevel,
                'price_basis' => $item->price_basis,
                'mixture_group_id' => $item->mixture_group_id,
                'mixture_group_label' => $item->mixture_group_label,
                'uom' => $item->uom,
                'unit_price' => $displayUnitPrice,
                'unit_price_per_base' => $sellingPrice,
                'discount_given' => $discountGiven,
                'product_vat' => (float) $item->product_vat,
                'amount' => $displayAmount,
                'sell_by_amount' => (bool) ($product?->sell_by_amount ?? false),
                'is_service' => (bool) ($product?->is_service ?? false),
                'service_laborer_id' => $item->service_laborer_id !== null
                    ? (int) $item->service_laborer_id
                    : null,
                'service_laborer_employee_id' => $item->service_laborer_employee_id !== null
                    ? (int) $item->service_laborer_employee_id
                    : null,
                'service_laborer_name' => $item->service_laborer_name,
                'sell_on_retail' => (int) $item->on_wholesale_retail,
                'product_sell_on_retail' => (int) ($product?->sell_on_retail ?? 0),
                'service_components_used' => is_array($item->service_components_used)
                    ? $item->service_components_used
                    : [],
                'service_expenses' => is_array($item->service_expenses)
                    ? $item->service_expenses
                    : [],
                'service_inventory_cost' => round(
                    (float) ($serviceExpensesByLine->get((int) $item->line_no)?->service_inventory_cost ?? 0),
                    2,
                ),
                'service_expense_total' => round(
                    (float) ($serviceExpensesByLine->get((int) $item->line_no)?->expense_amount ?? 0),
                    2,
                ),
                // Public disk / R2 URL from Product::image_url (Platform media settings).
                'image_url' => $product?->image_url,
                'max_return_qty' => round($maxReturnQty, 4),
                'already_returned' => round($alreadyReturned, 4),
                'conversion_factor' => $conversionFactor,
                'full_name' => $unit?->full_name,
                'measure_name' => $unit?->measure_name,
                'small_packaging_label' => $unit?->small_packaging_label,
                'middle_packaging_label' => $unit?->middle_packaging_label,
                'middle_factor' => (int) ($unit?->middle_factor ?? 0),
                'uses_small_packaging' => $usesSmallPackaging,
                'uom_type' => $unit?->uom_type,
                'has_pack_and_small' => $usesSmallPackaging && $conversionFactor > 1,
                'serial_unit' => $item->serialUnit ? [
                    'id' => (int) $item->serialUnit->id,
                    'imei' => $item->serialUnit->imei,
                    'imei_2' => $item->serialUnit->imei_2,
                ] : null,
            ];
        })->values()->all();
    }

    /** @return array<string, mixed> */
    public function buildCachedOrderSummary(Sale $sale): array
    {
        return $this->presentOrderSummary($sale);
    }

    /** @return array<string, mixed> */
    public function buildCachedOrderDetail(Sale $sale): array
    {
        return array_merge(
            $this->presentOrderSummary($sale),
            ['items' => $this->mapOrderItems($sale)],
        );
    }

    /** @return list<array<string, mixed>> */
    protected function recentOrders(User $user, Carbon $from, Carbon $to, bool $allChannels = false): array
    {
        $gate = $this->erp->gateForUser($user);
        $presentation = app(SaleOrderPresentationService::class);
        $cancelCaps = $this->cancellationCapabilitiesTemplate($user, $gate);

        // No withSum — home cards only need order_discount; line discounts load on detail.
        return $this->mobileSalesQuery($user, $allChannels)
            ->select($this->orderListColumns())
            ->withCount('items')
            ->with([
                'customer:customer_num,customer_name,organization_id',
                'branch:id,branch_name,branch_address,branch_phone,branch_email',
            ])
            ->tap(fn (Builder $q) => $this->applyCreatedAtDayRange($q, $from, $to))
            ->where('status', '!=', 'cancelled')
            ->whereNotIn('status', ['pending_approval', 'editable'])
            ->orderByDesc('id')
            ->limit(12)
            ->get()
            ->map(fn (Sale $sale) => array_merge(
                $this->presentOrderSummary($sale, $user, $presentation),
                $this->orderCapabilityFlags($sale, $user, $gate, $cancelCaps),
            ))
            ->values()
            ->all();
    }

    /** @return list<array<string, mixed>> */
    protected function trendSales(User $user, Carbon $from, Carbon $to, bool $allChannels = false): array
    {
        return $this->formatTrendSales($this->trendSalesRows($user, $from, $to, $allChannels));
    }

    /**
     * @return \Illuminate\Support\Collection<int, object{sale_day: string, total_amount: mixed, order_count: mixed}>
     */
    protected function trendSalesRows(User $user, Carbon $from, Carbon $to, bool $allChannels = false)
    {
        $rows = $this->mobileSalesQuery($user, $allChannels);
        $this->applyCreatedAtDayRange($rows, $from, $to);

        // Prefer indexed date column when present (avoids DATE(created_at) wrap on group).
        $dayExpr = \App\Support\EffectiveSaleDate::columnExists()
            ? 'sales.effective_sale_date'
            : 'DATE(sales.created_at)';
        $salesRows = $rows
            ->where('status', '!=', 'cancelled')
            ->selectRaw("{$dayExpr} as sale_day")
            ->selectRaw('COUNT(*) as order_count')
            ->selectRaw('COALESCE(ROUND(SUM(order_total), 2), 0) as total_amount')
            ->groupBy(DB::raw($dayExpr))
            ->orderBy('sale_day')
            ->get();

        return $this->applyApprovedExpenseDeduction($user, $from, $to, $salesRows);
    }

    /**
     * Subtract approved route expenses from daily sales totals for the same rep/day.
     *
     * @param  \Illuminate\Support\Collection<int, object{sale_day: mixed, total_amount: mixed, order_count: mixed}>  $rows
     * @return \Illuminate\Support\Collection<int, object{sale_day: string, total_amount: float, order_count: int, expense_amount: float}>
     */
    protected function applyApprovedExpenseDeduction(User $user, Carbon $from, Carbon $to, $rows)
    {
        $expensesByDay = $this->routeExpenses()->approvedTotalsByDayForUser($user, $from, $to);
        $byDay = $rows->keyBy(fn ($row) => Carbon::parse($row->sale_day)->toDateString());

        foreach ($expensesByDay as $day => $amount) {
            $existing = $byDay->get($day);
            if ($existing) {
                $existing->expense_amount = (float) $amount;
                $existing->total_amount = round((float) $existing->total_amount - (float) $amount, 2);
                continue;
            }

            $byDay->put($day, (object) [
                'sale_day' => $day,
                'order_count' => 0,
                'expense_amount' => (float) $amount,
                'total_amount' => round(0 - (float) $amount, 2),
            ]);
        }

        return $byDay->sortKeys()->values();
    }

    /**
     * @param  \Illuminate\Support\Collection<int, object{sale_day: mixed, total_amount: mixed, order_count: mixed}>  $rows
     * @return list<array<string, mixed>>
     */
    protected function formatTrendSales($rows): array
    {
        return $rows->map(function ($row) {
            $day = Carbon::parse($row->sale_day);

            return [
                'create_date' => $day->format('j-n'),
                'total_amount' => (float) $row->total_amount,
                'expense_amount' => (float) ($row->expense_amount ?? 0),
                'order_count' => (int) $row->order_count,
            ];
        })->values()->all();
    }

    /** @return list<array<string, mixed>> */
    protected function dailyTrendWithCounts(
        User $user,
        Carbon $from,
        Carbon $to,
        bool $allChannels = false,
    ): array {
        $rowsQuery = $this->mobileSalesQuery($user, $allChannels);
        $this->applyCreatedAtDayRange($rowsQuery, $from, $to);
        $dayExpr = \App\Support\EffectiveSaleDate::columnExists()
            ? 'sales.effective_sale_date'
            : 'DATE(sales.created_at)';
        $rows = $rowsQuery
            ->where('status', '!=', 'cancelled')
            ->selectRaw("{$dayExpr} as sale_day")
            ->selectRaw('COUNT(*) as order_count')
            ->selectRaw('COALESCE(ROUND(SUM(order_total), 2), 0) as total_amount')
            ->groupBy(DB::raw($dayExpr))
            ->orderBy('sale_day')
            ->get()
            ->keyBy(fn ($row) => Carbon::parse($row->sale_day)->toDateString());

        $expensesByDay = $this->routeExpenses()->approvedTotalsByDayForUser($user, $from, $to);

        $result = [];
        for ($day = $from->copy(); $day->lte($to); $day->addDay()) {
            $key = $day->toDateString();
            $row = $rows->get($key);
            $expenseAmount = round((float) ($expensesByDay[$key] ?? 0), 2);
            $gross = (float) ($row->total_amount ?? 0);
            $result[] = [
                'create_date' => $key,
                'label' => $day->format('j M'),
                'order_count' => (int) ($row->order_count ?? 0),
                'gross_amount' => $gross,
                'expense_amount' => $expenseAmount,
                'total_amount' => round($gross - $expenseAmount, 2),
            ];
        }

        return $result;
    }

    /** @return list<array<string, mixed>> */
    protected function weeklyBucketsInMonth(
        User $user,
        Carbon $monthStart,
        Carbon $to,
        bool $allChannels = false,
    ): array {
        $daily = $this->dailyTrendWithCounts($user, $monthStart, $to, $allChannels);

        return $this->weeklyBucketsFromDaily($daily, $monthStart, $to);
    }

    /**
     * @param  list<array<string, mixed>>  $daily
     * @return list<array<string, mixed>>
     */
    protected function weeklyBucketsFromDaily(array $daily, Carbon $monthStart, Carbon $to): array
    {
        $dailyByDate = collect($daily)->keyBy('create_date');
        $buckets = [];
        $cursor = $monthStart->copy();

        while ($cursor->lte($to)) {
            $bucketEnd = $cursor->copy()->addDays(6);
            if ($bucketEnd->gt($to)) {
                $bucketEnd = $to->copy();
            }

            $orderCount = 0;
            $totalAmount = 0.0;
            $expenseAmount = 0.0;
            $grossAmount = 0.0;
            for ($day = $cursor->copy(); $day->lte($bucketEnd); $day->addDay()) {
                $row = $dailyByDate->get($day->toDateString());
                if ($row) {
                    $orderCount += (int) ($row['order_count'] ?? 0);
                    $totalAmount += (float) ($row['total_amount'] ?? 0);
                    $expenseAmount += (float) ($row['expense_amount'] ?? 0);
                    $grossAmount += (float) ($row['gross_amount'] ?? $row['total_amount'] ?? 0);
                }
            }

            $buckets[] = [
                'create_date' => $cursor->toDateString(),
                'label' => $cursor->format('j').'-'.$bucketEnd->format('j M'),
                'order_count' => $orderCount,
                'gross_amount' => round($grossAmount, 2),
                'expense_amount' => round($expenseAmount, 2),
                'total_amount' => round($totalAmount, 2),
            ];

            $cursor = $bucketEnd->copy()->addDay();
        }

        return $buckets;
    }

    /** @return Builder<Sale> */
    protected function mobileSalesQuery(
        User $user,
        bool $allChannels = false,
        bool $allCashiers = false,
    ): Builder {
        $query = Sale::query()
            ->where('archived', 0)
            ->whereNull('deleted_at')
            ->where(function ($visible) {
                $visible->whereNull('fulfillment_meta')
                    ->orWhereRaw("COALESCE(JSON_UNQUOTE(JSON_EXTRACT(fulfillment_meta, '$.delivery_status')), '') <> 'pending'");
            });

        if (! $allCashiers) {
            $query->where('cashier_id', $user->id);
        }

        CentrixSalesScope::excludeLegacyMaterialized($query, 'sales');

        if ($allChannels) {
            // Past Sales may request other cashiers; permission checks happen before this query.
            // Keep organization and branch limits in either case.
            $this->access->scopeOrganization($query, $user, 'sales.organization_id');
            $this->access->scopeBranchIfLimited($query, $user, 'sales.branch_id');

            return $query;
        }

        $query->where('channel', 'mobile');
        $this->mobileScope->applySaleScope($query, $user);

        return $query;
    }

    protected function canViewAllCashierOrders(User $user): bool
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

    /**
     * Cross-cashier lists are requested explicitly by Past Sales and still honor
     * the same route and branch boundaries as the regular mobile list.
     *
     * @param  array<string, mixed>  $filters
     */
    protected function shouldIncludeAllCashierOrders(User $user, array $filters): bool
    {
        return filter_var($filters['all_cashiers'] ?? false, FILTER_VALIDATE_BOOLEAN)
            && filter_var($filters['all_channels'] ?? false, FILTER_VALIDATE_BOOLEAN)
            && $this->mobileScope->canUseAllChannels($user)
            && $this->canViewAllCashierOrders($user);
    }

    /** @return array{pending_approval_count: int, editable_count: int} */
    protected function workflowQueueCounts(User $user, bool $allChannels = false): array
    {
        // Cap queue scans — older workflow rows are not actionable for mobile ops.
        // Filter statuses first so the query can use (cashier/org, status, created_at) indexes.
        $row = $this->mobileSalesQuery($user, $allChannels)
            ->whereIn('status', ['pending_approval', 'editable'])
            ->where('sales.created_at', '>=', now()->subDays(90)->startOfDay()->toDateTimeString())
            ->selectRaw("COALESCE(SUM(CASE WHEN status = 'pending_approval' THEN 1 ELSE 0 END), 0) as pending_approval_count")
            ->selectRaw("COALESCE(SUM(CASE WHEN status = 'editable' THEN 1 ELSE 0 END), 0) as editable_count")
            ->first();

        return [
            'pending_approval_count' => (int) ($row->pending_approval_count ?? 0),
            'editable_count' => (int) ($row->editable_count ?? 0),
        ];
    }

    /** @return array<string, mixed> */
    protected function presentOrderSummary(
        Sale $sale,
        ?User $viewer = null,
        ?SaleOrderPresentationService $presentation = null,
    ): array {
        $sale->loadMissing([
            'customer:customer_num,customer_name,organization_id',
            'branch:id,branch_name,branch_address,branch_phone,branch_email',
        ]);
        if (! $viewer || (int) ($sale->cashier_id ?? 0) !== (int) $viewer->id) {
            $sale->loadMissing(['cashier:id,username']);
        }
        $presentation ??= app(SaleOrderPresentationService::class);
        $labels = config('erp.order_status_labels', []);
        $rejection = $presentation->discountRejectionPresentation($sale);
        if (! isset($sale->items_count)) {
            if ($sale->relationLoaded('items')) {
                $sale->setAttribute('items_count', $sale->items->count());
            } else {
                $sale->loadCount('items');
            }
        }

        $paymentCode = strtoupper(trim((string) ($sale->payment_method_code ?? '')));
        $isCreditSale = (bool) $sale->is_credit_sale
            || in_array($paymentCode, ['CREDIT', 'INVOICE', 'CREDIT_INVOICE'], true);

        return [
            'id' => $sale->id,
            'branch_id' => $sale->branch_id !== null ? (int) $sale->branch_id : null,
            'branch' => $sale->branch ? [
                'id' => (int) $sale->branch->id,
                'branch_name' => (string) $sale->branch->branch_name,
                'branch_address' => (string) ($sale->branch->branch_address ?? ''),
                'branch_phone' => (string) ($sale->branch->branch_phone ?? ''),
                'branch_email' => (string) ($sale->branch->branch_email ?? ''),
            ] : null,
            'order_no' => (int) $sale->order_num,
            'item_count' => (int) $sale->items_count,
            'customer_num' => $sale->customer_num ? (int) $sale->customer_num : null,
            'customer_name' => $sale->customerDisplayName(),
            'customer_phone' => $sale->customerDisplayPhone(),
            'orderTotals' => round((float) $sale->order_total, 2),
            'order_discount' => round((float) ($sale->order_discount ?? 0), 2),
            'total_discount' => $presentation->totalDiscount($sale),
            'amount_paid' => round((float) ($sale->amount_paid ?? 0), 2),
            'balance_due' => max(0, round((float) $sale->order_total - (float) ($sale->amount_paid ?? 0), 2)),
            'status' => $sale->status,
            'status_name' => $labels[$sale->status] ?? ucfirst(str_replace('_', ' ', (string) $sale->status)),
            'payment_status' => $sale->payment_status,
            'payment_method_code' => $sale->payment_method_code,
            'is_credit_sale' => $isCreditSale,
            'payment_method' => $isCreditSale ? 'Credit/Invoice' : ($sale->payment_method_code ?: null),
            'createdBy' => $viewer && (int) ($sale->cashier_id ?? 0) === (int) $viewer->id
                ? (string) ($viewer->username ?? '')
                : ($sale->cashier?->username ?? ''),
            'channel' => $sale->channel,
            'created_at' => $sale->created_at,
            'route_markup_applied' => (bool) (($sale->fulfillment_meta ?? [])['route_markup']['applied'] ?? false),
            'route_markup_message' => ($sale->fulfillment_meta ?? [])['route_markup']['message'] ?? null,
            'order_connectivity' => $sale->mobileOrderConnectivity(),
            'is_offline_order' => $sale->isOfflineMobileOrder(),
            'discount_rejected' => (bool) $rejection,
            'discount_rejection' => $rejection,
        ];
    }

    /** @return list<string> */
    protected function orderListColumns(): array
    {
        return [
            'sales.id',
            'sales.order_num',
            'sales.customer_num',
            'sales.customer_name_override',
            'sales.order_total',
            'sales.amount_paid',
            'sales.order_discount',
            'sales.status',
            'sales.payment_status',
            'sales.payment_method_code',
            'sales.is_credit_sale',
            'sales.channel',
            'sales.created_at',
            'sales.cashier_id',
            'sales.fulfillment_meta',
            'sales.branch_id',
            'sales.organization_id',
            'sales.route_id',
            'sales.archived',
        ];
    }

    /** @param  Builder<Sale>  $query */
    protected function applyCreatedAtDayRange(Builder $query, Carbon $from, Carbon $to): void
    {
        $query->where('sales.created_at', '>=', $from->copy()->startOfDay()->toDateTimeString())
            ->where('sales.created_at', '<', $to->copy()->startOfDay()->addDay()->toDateTimeString());
    }

    /**
     * @return array{can_cancel: bool, can_direct_cancel: bool, can_request_cancellation: bool}
     */
    protected function cancellationCapabilitiesTemplate(User $user, $gate): array
    {
        $cancellations = app(SaleCancellationService::class);

        if (! $cancellations->cancellationApprovalEnabled($gate)) {
            return [
                'can_cancel' => true,
                'can_direct_cancel' => true,
                'can_request_cancellation' => false,
            ];
        }

        $canDirect = app(OrderCancellationRequestService::class)->canDirectCancel($user);

        return [
            'can_cancel' => true,
            'can_direct_cancel' => $canDirect,
            'can_request_cancellation' => ! $canDirect,
        ];
    }

    /**
     * @param  array{can_cancel: bool, can_direct_cancel: bool, can_request_cancellation: bool}  $template
     * @return array{can_cancel: bool, can_direct_cancel: bool, can_request_cancellation: bool}
     */
    protected function cancellationCapabilitiesForSale(
        Sale $sale,
        User $user,
        $gate,
        array $template,
    ): array {
        if (! $this->isSaleCancellableByWorkflow($sale, $user, $gate)) {
            return [
                'can_cancel' => false,
                'can_direct_cancel' => false,
                'can_request_cancellation' => false,
            ];
        }

        return $template;
    }

    public function canRestoreSaleToCart(Sale $sale, User $user): bool
    {
        return $this->orderCapabilityFlags($sale, $user)['can_edit'];
    }

    /**
     * @param  list<array{id: int, quantity: float|int|string, discount_given?: float|int|string|null}>  $items
     * @return array<string, mixed>
     */
    public function updateEditableOrderLines(
        User $user,
        int $saleId,
        array $items,
        bool $allChannels = false,
        bool $allCashiers = false,
    ): array {
        if ($allChannels && ! $this->mobileScope->canUseAllChannels($user)) {
            $allChannels = false;
        }
        $allCashiers = $this->shouldIncludeAllCashierOrders($user, [
            'all_channels' => $allChannels,
            'all_cashiers' => $allCashiers,
        ]);

        $sale = $this->mobileSalesQuery($user, $allChannels, $allCashiers)->findOrFail($saleId);

        if ((string) $sale->status !== 'editable') {
            throw ValidationException::withMessages([
                'status' => 'Only orders returned for discount revision can be edited here.',
            ]);
        }

        $gate = $this->erp->gateForUser($user);
        $updated = app(BackofficeOrderLineEditService::class)->updateLineQuantities(
            $sale,
            $user,
            $items,
            $gate,
        );

        return $this->showOrder($user, (int) $updated->id, $allChannels, $allCashiers);
    }

    /** @return array{can_cancel: bool, can_direct_cancel: bool, can_request_cancellation: bool} */
    public function cancellationCapabilities(Sale $sale, User $user): array
    {
        $flags = $this->orderCapabilityFlags($sale, $user);

        return [
            'can_cancel' => $flags['can_cancel'],
            'can_direct_cancel' => $flags['can_direct_cancel'],
            'can_request_cancellation' => $flags['can_request_cancellation'],
        ];
    }

    public function canCancelSale(Sale $sale, User $user): bool
    {
        return $this->cancellationCapabilities($sale, $user)['can_cancel'];
    }

    protected function isSaleCancellableByWorkflow(Sale $sale, User $user, $gate = null): bool
    {
        if ($this->posOrderEdit->blocksPreviousDayMobileMutation($sale)) {
            return false;
        }

        $gate ??= $this->erp->gateForUser($user);

        return OrderWorkflowService::forGate($gate)->isCancellableStatus(
            (string) $sale->status,
            $sale->channel,
            $sale->payment_status,
        );
    }

    /**
     * @return array{
     *     month_label: string,
     *     from_date: string,
     *     to_date: string,
     *     daily_sales: list<array<string, mixed>>,
     *     weekly_sales: list<array<string, mixed>>
     * }
     */
    public function reconciliation(User $user, bool $allChannels = false): array
    {
        if ($allChannels && ! $this->mobileScope->canUseAllChannels($user)) {
            $allChannels = false;
        }

        $monthStart = now()->startOfMonth();
        $today = now()->startOfDay();
        $orgId = (int) ($user->organization_id ?? 0);
        $ttl = (int) config('cache.mobile_reconciliation_ttl', 120);
        $build = function () use ($user, $monthStart, $today, $allChannels): array {
        $dailySales = $this->dailyTrendWithCounts($user, $monthStart, $today, $allChannels);

        return [
            'month_label' => $monthStart->format('F Y'),
            'from_date' => $monthStart->toDateString(),
            'to_date' => $today->toDateString(),
            'daily_sales' => $dailySales,
            'weekly_sales' => $this->weeklyBucketsFromDaily($dailySales, $monthStart, $today),
        ];
        };

        if ($orgId <= 0 || $ttl <= 0) {
            return $build();
        }

        $key = sprintf(
            'mobile-reconciliation:u%d:%s:%d',
            (int) $user->id,
            $monthStart->format('Y-m'),
            $allChannels ? 1 : 0,
        );

        return OrganizationCache::remember($orgId, $key, $ttl, $build);
    }

    /** @param  array<string, mixed>  $data */
    public function createOrderReturn(
        User $user,
        int $saleId,
        array $data,
        bool $allChannels = false,
        bool $allCashiers = false,
    ): CustomerReturn {
        if ($allChannels && ! $this->mobileScope->canUseAllChannels($user)) {
            $allChannels = false;
        }
        $allCashiers = $this->shouldIncludeAllCashierOrders($user, [
            'all_channels' => $allChannels,
            'all_cashiers' => $allCashiers,
        ]);
        $sale = $this->mobileSalesQuery($user, $allChannels, $allCashiers)
            ->with(['items.product'])
            ->findOrFail($saleId);

        if ($sale->status === 'cancelled' || (int) ($sale->archived ?? 0) === 1) {
            throw ValidationException::withMessages([
                'sale_id' => 'Cannot return items from a cancelled order.',
            ]);
        }

        $gate = $this->erp->gateForUser($user);
        if (! OrderWorkflowService::forGate($gate)->isCustomerReturnStatus((string) $sale->status, $sale->channel)) {
            throw ValidationException::withMessages([
                'sale_id' => 'Customer returns are not allowed for orders in this stage.',
            ]);
        }

        $lines = $data['lines'] ?? null;
        if (! empty($data['full_order']) || empty($lines)) {
            $lines = $sale->items->map(static fn ($item) => [
                'product_code' => $item->product_code,
                'return_qty' => (float) $item->quantity,
                'quantity_sold' => (float) $item->quantity,
                'unit_price' => (float) $item->selling_price,
                'amount' => (float) $item->amount,
                'sale_item_id' => (int) $item->id,
                'product_name' => $item->product?->product_name ?? $item->product_code,
                'uom' => $item->uom,
            ])->all();
        }

        if ($lines === [] || $lines === null) {
            throw ValidationException::withMessages([
                'lines' => 'No items available to return for this order.',
            ]);
        }

        $token = $user->currentAccessToken();
        $loginChannel = is_object($token) ? ($token->login_channel ?? null) : null;
        // A rep's mobile session always submits a request for manager approval,
        // even when the account also has manager permissions.
        $autoApprove = $loginChannel !== 'mobile'
            && app(CustomerReturnApprovalService::class)->canApprove($user);

        return app(CustomerReturnService::class)->create($user, [
            'sale_id' => $sale->id,
            'customer_num' => $sale->customer_num,
            'branch_id' => $sale->branch_id,
            'reason' => $data['reason'] ?? null,
            'stock_location' => $data['stock_location'] ?? null,
            'auto_approve' => $autoApprove,
            'lines' => $lines,
        ]);
    }

    /**
     * Record a (possibly partial) payment against a mobile-visible order.
     *
     * @param  array{payment_method_id: int, amount: float|int|string, reference_number?: ?string}  $data
     */
    public function collectOrderPayment(
        User $user,
        int $saleId,
        array $data,
        bool $allChannels = false,
        bool $allCashiers = false,
    ): Sale
    {
        if ($allChannels && ! $this->mobileScope->canUseAllChannels($user)) {
            $allChannels = false;
        }
        $allCashiers = $this->shouldIncludeAllCashierOrders($user, [
            'all_channels' => $allChannels,
            'all_cashiers' => $allCashiers,
        ]);
        $sale = $this->mobileSalesQuery($user, $allChannels, $allCashiers)->findOrFail($saleId);

        $gate = $this->erp->gateForUser($user);
        $workflow = OrderWorkflowService::forGate($gate);
        if (! $workflow->canCollectPaymentForOrder(
            (string) $sale->status,
            $sale->channel,
            (string) ($sale->payment_status ?? ''),
        )) {
            throw ValidationException::withMessages([
                'sale_id' => 'Collect payment is not allowed for this order.',
            ]);
        }

        $salesSettings = $gate->moduleSettings('sales');
        $checkout = app(MobileCheckoutSettings::class);
        if (! $this->allowsPostOrderPaymentCollection(
            $user,
            $salesSettings,
            (string) ($sale->channel ?: 'mobile'),
            $checkout,
        )) {
            throw ValidationException::withMessages([
                'sale_id' => 'Collect payment is disabled for this organization on the mobile app.',
            ]);
        }

        $amount = round((float) ($data['amount'] ?? 0), 2);
        $applyCustomerCredit = filter_var(
            $data['apply_customer_credit'] ?? false,
            FILTER_VALIDATE_BOOLEAN,
        );
        $storeOverpaymentAsCredit = filter_var(
            $data['store_overpayment_as_credit'] ?? false,
            FILTER_VALIDATE_BOOLEAN,
        );
        $payment = [
            'payment_method_id' => (int) ($data['payment_method_id'] ?? 0),
            'amount' => $amount,
            'reference_number' => $data['reference_number'] ?? null,
            'received_by' => $user->id,
        ];

        return app(SalePaymentAllocationService::class)->allocate(
            $sale,
            $payment,
            $user,
            $storeOverpaymentAsCredit,
            $applyCustomerCredit,
        );
    }

    /**
     * AS Mobile may collect POS-channel payments; field mobile remains restricted
     * to its configured mobile checkout mode.
     *
     * @param  array<string, mixed>  $salesSettings
     */
    protected function allowsPostOrderPaymentCollection(
        User $user,
        array $salesSettings,
        string $channel,
        MobileCheckoutSettings $checkout,
    ): bool {
        $loginChannel = strtolower(trim((string) ($user->currentAccessToken()?->login_channel ?? '')));
        if (
            $loginChannel === UserLoginChannelService::CENTRIX_AS_MOBILE
            && strtolower(trim($channel)) === 'pos'
        ) {
            return true;
        }

        return $checkout->allowsMobilePostOrderPaymentCollection($salesSettings, $channel);
    }
}
