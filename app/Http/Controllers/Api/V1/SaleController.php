<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Sale;
use App\Models\User;
use App\Services\Auth\UserLoginChannelService;
use App\Services\Auth\UserPermissionService;
use App\Services\Erp\ErpContext;
use App\Services\Erp\OrderWorkflowService;
use App\Support\SalePaymentStatus;
use App\Support\SalesOrderQueuePermissions;
use App\Support\SalesReportUserScope;
use App\Support\ShopDebtorsPermissions;
use App\Support\SqlLikeSearch;
use App\Support\ReferentialIntegrityMessage;
use App\Services\Accounting\CustomerInvoiceService;
use App\Services\Sales\BackofficeOrderLineEditService;
use App\Services\Sales\CentrixSalesScope;
use App\Services\Sales\MobileRouteExpenseService;
use App\Services\Sales\OrderNumberAllocator;
use App\Services\Sales\PosOrderEditService;
use App\Services\Sales\RouteOrderScope;
use App\Services\Sales\SaleInventoryRestorer;
use App\Services\Sales\SaleOrderPresentationService;
use App\Services\Sales\SalesListDateScope;
use App\Services\Cache\CompletedSalesCacheService;
use App\Services\OrganizationPlatformConfigService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SaleController extends BaseResourceController
{
    public function __construct(protected ErpContext $erp) {}

    protected function canViewOtherCashiers(?User $user): bool
    {
        if (! $user) {
            return false;
        }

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

    protected function modelClass(): string
    {
        return Sale::class;
    }

    public function destroy(Request $request, string $id)
    {
        $sale = $this->findScopedModel($request, $id);
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        try {
            DB::transaction(function () use ($sale, $user, $request) {
                app(SaleInventoryRestorer::class)->restore($sale, $user);

                if ($this->auditable()) {
                    $this->auditLogger()->logModel(
                        $user,
                        'delete',
                        $sale,
                        $sale->getAttributes(),
                        null,
                        $request,
                    );
                }

                $sale->delete();
            });
        } catch (QueryException $e) {
            $message = ReferentialIntegrityMessage::forDelete($e);
            if ($message !== null) {
                throw ValidationException::withMessages([
                    'record' => [$message],
                ]);
            }

            throw $e;
        }

        return response()->json(null, 204);
    }

    protected function baseQuery(Request $request)
    {
        $query = Sale::query();
        $user = $request->user();

        if ($user) {
            $this->access()->scopeOrganization($query, $user, 'sales.organization_id', $request);
            if ($this->scopesByBranch()) {
                $this->access()->applyBranchListFilter($query, $user, $request, 'sales.branch_id');
            }
        }

        return $query;
    }

    public function index(Request $request)
    {
        if ($request->boolean('shop_debtors')) {
            $user = $request->user();
            $gate = $this->erp->gateForUser($user);
            abort_unless(
                ShopDebtorsPermissions::featureEnabled($gate),
                403,
                'Shop debtors are disabled for this organization.',
            );
            $bucket = data_get($request->input('filter', []), 'payment_status');
            $permission = ShopDebtorsPermissions::permissionCodeForBucket(
                is_string($bucket) && trim($bucket) !== '' ? $bucket : ShopDebtorsPermissions::UNPAID,
            );
            if (! app(UserPermissionService::class)->hasPermission($user, $permission, $gate)) {
                abort(403, 'You do not have permission to view this shop debtors queue.');
            }
        }

        $query = $this->baseQuery($request);
        $dispatchOrders = $request->boolean('dispatch_orders');
        $distributionSettings = null;

        if ($request->boolean('with_items')) {
            $query->with(['items.product.unit', 'items.serialUnit.identifiers']);
        }

        // Include phone/town/PIN — A4 invoice print uses sale.customer when passed from the list/detail.
        $query->with([
            'cashier:id,username,full_name',
            'customer:customer_num,customer_name,phone_number,additional_phone,kra_pin,town,terms_of_payment,route_id,organization_id',
            'branch:id,branch_name,branch_address,branch_phone,branch_email',
        ]);

        foreach ((array) $request->input('filter', []) as $col => $val) {
            // status + payment_status use dedicated amount/workflow filters below —
            // never equality on the denormalized payment_status column.
            if ($col === 'status' || $col === 'payment_status') {
                continue;
            }
            if (in_array($col, $this->filterableColumns(), true)) {
                $query->where("sales.{$col}", $val);
            }
        }

        if ($exclude = $request->input('exclude_status')) {
            $query->where('sales.status', '!=', $exclude);
        }

        if ($request->boolean('route_orders') || $dispatchOrders || $request->boolean('loading_list_orders')) {
            $gate = $this->erp->gateForUser($request->user());
            $distributionSettings = $gate->distributionSettings();
            RouteOrderScope::applyForLoadingList(
                $query,
                RouteOrderScope::includeNormalOrders($distributionSettings),
                RouteOrderScope::includePosRouteOrders($gate->enabled('sales.pos')),
            );
        }

        if (! $request->boolean('include_legacy')) {
            CentrixSalesScope::excludeLegacyMaterialized($query, 'sales');
        }

        $searchQ = trim((string) $request->input('q', ''));
        $isGlobalSearch = $searchQ !== '' && $request->boolean('global_search');
        $isExactOrderLookup = $searchQ !== '' && (
            preg_match('/^#?S0*\d+$/i', $searchQ) === 1
            || ctype_digit($searchQ)
        );

        // Returns / invoice exact lookups must find archived sales (cold storage).
        // List browsing still hides archived unless include_archived is set.
        if (! $request->boolean('include_archived') && ! $isExactOrderLookup) {
            $query->where('sales.archived', 0);
        }

        $gate = $this->erp->gateForUser($request->user());
        $workflow = OrderWorkflowService::forGate($gate);
        $salesSettings = $gate->moduleSettings('sales');
        $channel = (string) ($request->input('channel') ?: 'backend');
        $forPosOrderEdit = $request->boolean('for_pos_order_edit')
            && app(PosOrderEditService::class)->posOrderEditEnabled($gate);
        $statusFilter = data_get($request->input('filter', []), 'status');
        if (is_string($statusFilter)) {
            $statusFilter = strtolower(trim($statusFilter));
        } elseif (is_array($statusFilter)) {
            // FE sometimes sends filter[status][]=unpaid — use the first slug.
            $statusFilter = strtolower(trim((string) (array_values($statusFilter)[0] ?? '')));
        } else {
            $statusFilter = null;
        }
        if ($statusFilter === '') {
            $statusFilter = null;
        }
        $isHeldList = $statusFilter === 'held';
        $shopDebtors = $request->boolean('shop_debtors');
        $paymentStatusFilterEarly = data_get($request->input('filter', []), 'payment_status');
        $hasPaymentStatusFilterEarly = is_string($paymentStatusFilterEarly)
            && trim($paymentStatusFilterEarly) !== '';
        $requestedPaymentStatus = is_string($paymentStatusFilterEarly)
            ? strtolower(trim($paymentStatusFilterEarly))
            : '';
        if (
            ! $isExactOrderLookup
            && ! ShopDebtorsPermissions::featureEnabled($gate)
            && (
                in_array($requestedPaymentStatus, ['unpaid', 'partial', 'pending_payment', 'partially_paid'], true)
                || in_array($statusFilter, ['unpaid', 'pending_payment'], true)
            )
        ) {
            abort(403, 'Unpaid order queues are disabled for this organization.');
        }
        $isStageQueueBrowseRequest = is_string($statusFilter)
            && $statusFilter !== 'all'
            && ! $hasPaymentStatusFilterEarly;

        // Exact order # lookups (returns / invoice load) must see the sale regardless of
        // which sales queue permissions the user has for list browsing.
        // POS previous-order browse and held parks also skip queue gates — cashiers rarely
        // have backoffice queue view rights.
        // Shop Debtors queues use shop_debtors.{unpaid|partial|paid}.view.
        // Payment-status queues (unpaid/partial/paid by amount) must not be narrowed by
        // workflow queue permissions — a processed credit sale is still unpaid by amount.
        // Stage queues (Unpaid, Processed, …) authorize that slug alone so unpaid-only
        // rows are not hidden by an intersection with other queue permissions.
        if (
            ! $isExactOrderLookup
            && ! $forPosOrderEdit
            && ! $isHeldList
            && ! $shopDebtors
            && ! $hasPaymentStatusFilterEarly
            && ! $isStageQueueBrowseRequest
        ) {
            SalesOrderQueuePermissions::applyIndexScope(
                $query,
                $request->user(),
                $gate,
                app(UserPermissionService::class),
                $channel,
            );
        }

        if ($isStageQueueBrowseRequest && ! $isExactOrderLookup && ! $forPosOrderEdit) {
            $permissions = app(UserPermissionService::class);
            if (! SalesOrderQueuePermissions::userCanViewQueueSlug(
                $request->user(),
                (string) $statusFilter,
                $gate,
                $permissions,
            )) {
                abort(403, 'You do not have permission to view this sales queue.');
            }
        }

        if ($forPosOrderEdit) {
            $query->where(function ($sub) {
                $sub->where('sales.channel', 'pos')
                    ->orWhere('sales.order_source', 'pos');
            });
            // Hide tombstones from prior POS edits (order_num = 9_000_000 + sale_id).
            $query->where('sales.order_num', '<', OrderNumberAllocator::SUPERSEDED_ORDER_NUM_BASE);
            $query->where('sales.archived', 0);
            $query->whereNotIn('sales.status', ['cancelled', 'expired', 'draft', 'held']);

            // Previous-order browse is always this cashier's sales (not org-wide).
            $query->where('sales.cashier_id', $request->user()->id);
        }
        if ($statusFilter !== null && $statusFilter !== '' && $statusFilter !== 'all') {
            $statuses = $workflow->statusesForQueueFilter((string) $statusFilter, $channel);
            if ($statuses !== []) {
                $query->whereIn('sales.status', $statuses);
            }
        }

        // POS held orders are private to the cashier who parked them.
        if ($isHeldList && $request->user()) {
            $query->where('sales.cashier_id', $request->user()->id);
        }

        if ($request->input('order_source') === 'backoffice') {
            $query->where(function ($sub) {
                $sub->whereIn('sales.order_source', ['backoffice', 'backend'])
                    ->orWhereIn('sales.channel', ['backoffice', 'backend']);
            });
        } elseif ($request->input('order_source') === 'whatsapp') {
            $query->where(function ($sub) {
                $sub->where('sales.order_source', 'whatsapp')
                    ->orWhere('sales.channel', 'whatsapp');
            });
        } elseif ($request->filled('order_source')) {
            $query->where('sales.order_source', $request->input('order_source'));
        }

        if ($request->filled('channel')) {
            $query->where('sales.channel', $request->input('channel'));
        }

        $dateField = strtolower(trim((string) $request->input('date_field', 'effective')));
        $platformConfig = app(OrganizationPlatformConfigService::class);
        $salesSettings = $gate->moduleSettings('sales');
        $hotWindowDays = $platformConfig->normalizeOrdersListDefaultDays(
            $salesSettings['orders_list_default_days'] ?? 14,
        );
        $searchWindowDays = $platformConfig->normalizeOrdersListSearchDays(
            $salesSettings['orders_list_search_days'] ?? null,
            $hotWindowDays,
        );
        $hasRequiredDateFilter = ! $isGlobalSearch && ($request->filled('required_date')
            || $request->filled('required_date_from')
            || $request->filled('required_date_to'));

        $deliveryFrom = null;
        $deliveryTo = null;
        if ($request->filled('required_date')) {
            $deliveryFrom = $deliveryTo = (string) $request->input('required_date');
        } elseif ($hasRequiredDateFilter) {
            $deliveryFrom = $request->filled('required_date_from')
                ? (string) $request->input('required_date_from')
                : (string) $request->input('required_date_to');
            $deliveryTo = $request->filled('required_date_to')
                ? (string) $request->input('required_date_to')
                : (string) $request->input('required_date_from');
            if ($deliveryFrom > $deliveryTo) {
                [$deliveryFrom, $deliveryTo] = [$deliveryTo, $deliveryFrom];
            }
            $maxDays = SalesListDateScope::MAX_RANGE_DAYS;
            $fromCarbon = Carbon::parse($deliveryFrom)->startOfDay();
            $toCarbon = Carbon::parse($deliveryTo)->startOfDay();
            if ($fromCarbon->diffInDays($toCarbon) + 1 > $maxDays) {
                $fromCarbon = $toCarbon->copy()->subDays($maxDays - 1);
                $deliveryFrom = $fromCarbon->toDateString();
            }
        }

        $stageQueueStatus = is_string($statusFilter) ? strtolower(trim($statusFilter)) : '';
        $isStageQueueBrowse = $stageQueueStatus !== ''
            && $stageQueueStatus !== 'all'
            && ! $request->filled('from_date')
            && ! $request->filled('to_date')
            && ! $hasRequiredDateFilter;
        // Amount-based unpaid/partial/paid queues need the full open set, not only the
        // recent hot window — same rationale as workflow stage queues.
        $isPaymentQueueBrowse = $hasPaymentStatusFilterEarly
            && ! $request->filled('from_date')
            && ! $request->filled('to_date')
            && ! $hasRequiredDateFilter;

        if ($isGlobalSearch) {
            $listScope = [
                'from' => null,
                'to' => null,
                'applied' => false,
                'skipped_for_search' => true,
                'from_archive' => true,
                'hot_window_days' => $searchWindowDays,
                'search_window' => false,
                'global_search' => true,
            ];
        } elseif ($hasRequiredDateFilter && $deliveryFrom !== null && $deliveryTo !== null) {
            // Delivery-date filters are authoritative; still bound created_at so MySQL
            // does not scan the full sales table for the COALESCE expression.
            $createdFrom = Carbon::parse($deliveryFrom)
                ->subDays(SalesListDateScope::MAX_RANGE_DAYS - 1)
                ->toDateString();
            app(SalesListDateScope::class)->applyCreatedAtRange($query, $createdFrom, $deliveryTo);
            $listScope = [
                'from' => $createdFrom,
                'to' => $deliveryTo,
                'applied' => true,
                'skipped_for_search' => false,
                'from_archive' => true,
                'hot_window_days' => $hotWindowDays,
                'search_window' => false,
            ];
        } elseif ($isStageQueueBrowse || $isPaymentQueueBrowse) {
            // Workflow / payment queues must list every matching order — the default hot
            // window was hiding older rows users still need to advance or collect.
            // Explicit From/To still apply when the user sets a date range.
            $listScope = [
                'from' => null,
                'to' => null,
                'applied' => false,
                'skipped_for_search' => false,
                'from_archive' => true,
                'hot_window_days' => $hotWindowDays,
                'search_window' => false,
                'skipped_for_stage_queue' => $isStageQueueBrowse,
                'skipped_for_payment_queue' => $isPaymentQueueBrowse,
            ];
        } else {
            $listScope = app(SalesListDateScope::class)->apply(
                $query,
                $request->filled('from_date') ? (string) $request->input('from_date') : null,
                $request->filled('to_date') ? (string) $request->input('to_date') : null,
                $dateField,
                $request->filled('q') ? (string) $request->input('q') : null,
                $hotWindowDays,
                $searchWindowDays,
            );
        }

        if ($request->filled('min_order_total')) {
            $query->where('sales.order_total', '>=', (float) $request->input('min_order_total'));
        }

        if ($request->filled('max_order_total')) {
            $query->where('sales.order_total', '<=', (float) $request->input('max_order_total'));
        }

        if ($deliveryFrom !== null && $deliveryTo !== null) {
            // Sargable OR of date ranges instead of whereDate(COALESCE(...)) which
            // wraps columns and blocks indexes on required_date / delivery_date / created_at.
            $fromStart = $deliveryFrom.' 00:00:00';
            $toEnd = $deliveryTo.' 23:59:59';
            $query->where(function ($outer) use ($deliveryFrom, $deliveryTo, $fromStart, $toEnd) {
                $outer->where(function ($required) use ($deliveryFrom, $deliveryTo) {
                    $required->whereNotNull('sales.required_date')
                        ->whereBetween('sales.required_date', [$deliveryFrom, $deliveryTo]);
                })->orWhere(function ($delivery) use ($fromStart, $toEnd) {
                    $delivery->whereNull('sales.required_date')
                        ->whereNotNull('sales.delivery_date')
                        ->whereBetween('sales.delivery_date', [$fromStart, $toEnd]);
                })->orWhere(function ($created) use ($fromStart, $toEnd) {
                    $created->whereNull('sales.required_date')
                        ->whereNull('sales.delivery_date')
                        ->whereBetween('sales.created_at', [$fromStart, $toEnd]);
                });
            });
        }

        if ($request->filled('route_id')) {
            RouteOrderScope::applyRouteFilter($query, (int) $request->input('route_id'));
        }

        if ($request->filled('float_session_id')) {
            $query->where('sales.float_session_id', (int) $request->input('float_session_id'));
        }

        $actor = $request->user();
        $canViewOtherCashiers = $this->canViewOtherCashiers($actor);
        $loginChannel = strtolower((string) $actor?->currentAccessToken()?->login_channel);
        $scopeToActor = $actor
            && ! $canViewOtherCashiers
            && in_array($loginChannel, UserLoginChannelService::shopMobileChannels(), true);
        $cashierId = $this->resolveListFilterInt($request, 'cashier_id');
        if ($scopeToActor) {
            $cashierId = (int) $actor->id;
        }
        if ($cashierId !== null && ! $forPosOrderEdit) {
            $query->where('sales.cashier_id', $cashierId);
        }
        if ($scopeToActor) {
            $query->where('sales.cashier_id', $actor->id);
        }

        if ($dispatchOrders) {
            // "Processed only" means "ready for trip assignment" — honor assign_on_status
            // (default processed) so orgs that assign on unpaid/paid are not stuck.
            $processedOnly = ($distributionSettings ?? [])['dispatch_board_processed_only'] ?? true;
            if ($processedOnly) {
                $assignStatus = strtolower(trim((string) (($distributionSettings ?? [])['assign_on_status'] ?? 'processed')));
                if ($assignStatus === '') {
                    $assignStatus = 'processed';
                }
                $assignStatuses = $workflow->statusesForQueueFilter($assignStatus, $channel);
                if ($assignStatuses === []) {
                    $assignStatuses = [$assignStatus];
                }
                $query->whereIn('sales.status', $assignStatuses);
            } else {
                $query->whereNotIn('sales.status', ['cancelled', 'completed', 'delivered', 'expired']);
            }
        } elseif ($request->filled('status_in')) {
            $statuses = array_values(array_filter(array_map('trim', explode(',', (string) $request->input('status_in')))));
            if ($statuses !== []) {
                $query->whereIn('sales.status', $statuses);
            }
        }

        if ($request->filled('exclude_statuses')) {
            $statuses = array_values(array_filter(array_map('trim', explode(',', (string) $request->input('exclude_statuses')))));
            if ($statuses !== []) {
                $query->whereNotIn('sales.status', $statuses);
            }
        }

        $paymentStatusFilter = data_get($request->input('filter', []), 'payment_status');
        $hasPaymentStatusFilter = is_string($paymentStatusFilter) && trim($paymentStatusFilter) !== '';

        if ($shopDebtors) {
            RouteOrderScope::applyShopDebtors(
                $query,
                $hasPaymentStatusFilter ? (string) $paymentStatusFilter : null,
            );
        }

        // Outstanding balance only when requested — do not force it for shop_debtors
        // alone so Paid Debtors can list fully settled shop credit orders.
        if ($request->boolean('outstanding_balance')
            || ($request->boolean('shop_debtors') && ! $hasPaymentStatusFilter)
        ) {
            $query->whereNotIn('sales.status', ['cancelled', 'expired']);
            $unpaidPaymentQueue = $hasPaymentStatusFilter
                && SalePaymentStatus::normalizeLabel((string) $paymentStatusFilter) === SalePaymentStatus::UNPAID;
            if ($unpaidPaymentQueue) {
                // Unpaid Orders may send outstanding_balance=1 with payment_status=unpaid.
                // Still include workflow-unpaid rows whose amount_paid was inflated (phantoms).
                $query->where(function ($sub) {
                    $sub->whereRaw('(sales.order_total - COALESCE(sales.amount_paid, 0)) > 0.01')
                        ->orWhere('sales.status', SalePaymentStatus::UNPAID);
                });
            } else {
            $query->whereRaw('(sales.order_total - COALESCE(sales.amount_paid, 0)) > 0.01');
            }
        }

        if ($hasPaymentStatusFilter) {
            SalePaymentStatus::applyListFilter($query, $paymentStatusFilter);
        }

        if ($q = $request->input('q')) {
            SqlLikeSearch::applySalesOrderSearch(
                $query,
                trim((string) $q),
                includeCustomerRelation: true,
            );
        }

        $this->applyColumnFilters($query, $request);

        // Summary must run before select('sales.*'); aggregate select replaces columns on a clone.
        $summary = $this->summarizeFilteredOrders(
            $query,
            $hasPaymentStatusFilter ? (string) $paymentStatusFilter : null,
        );
        $summary = $this->applyMobileExpenseDeductionToSummary($summary, $request, $listScope ?? null);

        if (! empty($query->getQuery()->joins)) {
            $query->select('sales.*');
        }

        $perPage = min((int) $request->input('per_page', 25), 200);

        $sort = $this->resolveOrdersListSort($request, $gate);
        $this->applyOrdersListSort($query, $sort);

        // Reuse summary COUNT — avoids Laravel paginate()'s second full-filter COUNT(*).
        $page = max(1, (int) $request->input('page', 1));
        $filteredTotal = (int) ($summary['filtered_total'] ?? $summary['total'] ?? 0);
        $paginator = new \Illuminate\Pagination\LengthAwarePaginator(
            (clone $query)->forPage($page, $perPage)->get(),
            $filteredTotal,
            $perPage,
            $page,
            [
                'path' => $request->url(),
                'query' => $request->query(),
            ],
        );
        unset($summary['filtered_total']);
        $editService = app(PosOrderEditService::class);
        $lineEditService = app(BackofficeOrderLineEditService::class);
        $presentation = app(SaleOrderPresentationService::class);
        $paginator->setCollection(
            $presentation->enrichCollection($paginator->getCollection(), $request->user(), $gate)
        );
        $paginator->getCollection()->transform(function (Sale $sale) use ($workflow, $editService, $lineEditService, $request, $gate, $salesSettings) {
            $channel = $sale->channel ?: 'backend';
            $status = (string) $sale->status;
            $sale->setAttribute(
                'workflow_status',
                $workflow->alignStatusToPipeline($status, $channel),
            );
            $sale->setAttribute(
                'can_edit',
                $editService->canRestoreSaleToCart($sale, $request->user(), $gate),
            );
            $sale->setAttribute(
                'can_edit_lines',
                $lineEditService->canEditLineQuantities($sale, $request->user(), $gate),
            );
            // Explicit reprint is always allowed (unpaid / cancelled / any stage).
            $sale->setAttribute('can_print_invoice', true);
            $sale->setAttribute('customer_phone', $sale->customerDisplayPhone());
            $sale->setAttribute(
                'can_collect_payment',
                $workflow->canCollectPaymentForOrder($status, $channel, (string) ($sale->payment_status ?? '')),
            );
            $sale->setAttribute(
                'can_collect_partial_payment',
                $workflow->canCollectPaymentForOrder($status, $channel, (string) ($sale->payment_status ?? ''))
                    && round((float) $sale->order_total - (float) ($sale->amount_paid ?? 0), 2) > 0.01
                    && filter_var($salesSettings['allow_credit_pay_now'] ?? false, FILTER_VALIDATE_BOOLEAN)
                    && filter_var($salesSettings['enable_shop_debtors'] ?? true, FILTER_VALIDATE_BOOLEAN)
                    && filter_var($salesSettings['enable_credit_payment'] ?? true, FILTER_VALIDATE_BOOLEAN),
            );
            $sale->setAttribute(
                'can_convert_to_paid',
                $workflow->canConvertToPaidForOrder($status, $channel, (string) ($sale->payment_status ?? '')),
            );
            $sale->setAttribute(
                'can_convert_to_unpaid',
                $workflow->canConvertToUnpaidForOrder($status, $channel, (string) ($sale->payment_status ?? ''))
                    && (int) ($sale->customer_num ?? 0) > 0,
            );
            $sale->setAttribute('order_connectivity', $sale->mobileOrderConnectivity());
            $sale->setAttribute('is_offline_order', $sale->isOfflineMobileOrder());

            return $sale;
        });

        return response()->json(array_merge($paginator->toArray(), [
            'list_scope' => $listScope,
            'summary' => $summary,
        ]));
    }

    /**
     * @return array{total: int, revenue: float, unpaid: int, partial: int, paid: int, cancelled: int, expired: int}
     */
    protected function summarizeFilteredOrders(Builder $query, ?string $paymentStatusFilter = null): array
    {
        // Joined list queries may carry select('sales.*'). selectRaw() appends columns and breaks
        // ONLY_FULL_GROUP_BY; drop any prior select/order before aggregating.
        $active = SalePaymentStatus::activeStatusSql('sales.');
        $base = (clone $query)->cloneWithout(['columns', 'orders']);
        $row = (clone $base)
            ->selectRaw("
                COUNT(*) as filtered_total,
                SUM(CASE WHEN {$active} THEN 1 ELSE 0 END) as total,
                SUM(CASE WHEN {$active} THEN COALESCE(sales.order_total, 0) ELSE 0 END) as revenue,
                SUM(CASE WHEN sales.status = 'cancelled' THEN 1 ELSE 0 END) as cancelled,
                SUM(CASE WHEN sales.status = 'expired' THEN 1 ELSE 0 END) as expired
            ")
            ->first();

        // Payment queues already filter by amount maths — KPI buckets must use the same
        // basis (otherwise Partially paid can show Paid=7 from invoice settlements).
        // Unfiltered list KPIs use invoice/tender settlement math, but never pluck the
        // full ID set into memory — chunk settlements instead.
        $paymentBuckets = $paymentStatusFilter !== null && trim($paymentStatusFilter) !== ''
            ? $this->paymentBucketsFromAmounts((clone $base)->whereRaw($active))
            : $this->paymentBucketsFromSettlementsQuery((clone $base)->whereRaw($active));

        return [
            'filtered_total' => (int) ($row->filtered_total ?? 0),
            'total' => (int) ($row->total ?? 0),
            'revenue' => round((float) ($row->revenue ?? 0), 2),
            'unpaid' => $paymentBuckets['unpaid'],
            'partial' => $paymentBuckets['partial'],
            'paid' => $paymentBuckets['paid'],
            'cancelled' => (int) ($row->cancelled ?? 0),
            'expired' => (int) ($row->expired ?? 0),
        ];
    }

    /**
     * Count unpaid / partial / paid with the same amount maths as list filters + Sales by User.
     *
     * @return array{unpaid: int, partial: int, paid: int}
     */
    protected function paymentBucketsFromAmounts(Builder $activeQuery): array
    {
        $unpaidSql = SalePaymentStatus::isUnpaidSql('sales.');
        $partialSql = SalePaymentStatus::isPartialSql('sales.');
        $paidSql = SalePaymentStatus::isPaidSql('sales.');
        $fullRecordedTenderSql = SalePaymentStatus::hasFullRecordedTenderSql('sales.');
        // Keep phantom workflow-unpaid rows unpaid, but trust a consistent full tender.
        $unpaidBucketSql = "((({$unpaidSql}) OR sales.status = 'unpaid') AND NOT {$fullRecordedTenderSql})";
        $paidBucketSql = "((({$paidSql}) AND sales.status != 'unpaid') OR {$fullRecordedTenderSql})";

        $row = (clone $activeQuery)->cloneWithout(['columns', 'orders'])
            ->selectRaw("
                SUM(CASE WHEN {$unpaidBucketSql} THEN 1 ELSE 0 END) as unpaid,
                SUM(CASE WHEN {$partialSql} AND sales.status != 'unpaid' THEN 1 ELSE 0 END) as partial,
                SUM(CASE WHEN {$paidBucketSql} THEN 1 ELSE 0 END) as paid
            ")
            ->first();

        return [
            'unpaid' => (int) ($row->unpaid ?? 0),
            'partial' => (int) ($row->partial ?? 0),
            'paid' => (int) ($row->paid ?? 0),
        ];
    }

    /**
     * Settlement-based KPI buckets without loading every sale id into PHP at once.
     *
     * @return array{unpaid: int, partial: int, paid: int}
     */
    protected function paymentBucketsFromSettlementsQuery(Builder $activeQuery): array
    {
        $counts = ['unpaid' => 0, 'partial' => 0, 'paid' => 0];
        $invoiceService = app(CustomerInvoiceService::class);
        $batch = [];

        $flush = function () use (&$batch, &$counts, $invoiceService): void {
            if ($batch === []) {
                return;
            }
            $ids = array_column($batch, 'id');
            $statuses = [];
            foreach ($batch as $row) {
                $statuses[(int) $row['id']] = (string) ($row['status'] ?? '');
            }
            $settlements = $invoiceService->settlementsBySaleId($ids);
            foreach ($ids as $saleId) {
                $workflowStatus = strtolower(trim((string) ($statuses[$saleId] ?? '')));
                $settlement = $settlements[$saleId] ?? [];
                if (
                    $workflowStatus === SalePaymentStatus::UNPAID
                    && ! ($settlement['has_full_recorded_tender'] ?? false)
                ) {
                    $counts['unpaid']++;
                    continue;
                }
                $bucket = (string) ($settlement['payment_status'] ?? SalePaymentStatus::UNPAID);
                if ($bucket === SalePaymentStatus::PAID) {
                    $counts['paid']++;
                } elseif ($bucket === SalePaymentStatus::PARTIAL) {
                    $counts['partial']++;
                } else {
                    $counts['unpaid']++;
                }
            }
            $batch = [];
        };

        // Stream ids (joined list queries stay valid); settle in bounded batches.
        $rows = (clone $activeQuery)->cloneWithout(['columns', 'orders'])
            ->select(['sales.id', 'sales.status'])
            ->orderBy('sales.id')
            ->cursor();

        foreach ($rows as $row) {
            $batch[] = [
                'id' => (int) $row->id,
                'status' => (string) ($row->status ?? ''),
            ];
            if (count($batch) >= 500) {
                $flush();
            }
        }
        $flush();

        return $counts;
    }

    /**
     * Match list rows + mark-paid modal: invoice/tender/credit settlement, not raw sales.amount_paid.
     *
     * @param  list<int>  $saleIds
     * @return array{unpaid: int, partial: int, paid: int}
     */
    protected function paymentBucketsFromSettlements(array $saleIds): array
    {
        $counts = ['unpaid' => 0, 'partial' => 0, 'paid' => 0];
        if ($saleIds === []) {
            return $counts;
        }

        $settlements = app(CustomerInvoiceService::class)->settlementsBySaleId($saleIds);
        $statuses = Sale::query()
            ->whereIn('id', $saleIds)
            ->pluck('status', 'id');
        foreach ($saleIds as $saleId) {
            $workflowStatus = strtolower(trim((string) ($statuses[$saleId] ?? '')));
            $settlement = $settlements[$saleId] ?? [];
            if (
                $workflowStatus === SalePaymentStatus::UNPAID
                && ! ($settlement['has_full_recorded_tender'] ?? false)
            ) {
                $counts['unpaid']++;
                continue;
            }
            $bucket = (string) ($settlement['payment_status'] ?? SalePaymentStatus::UNPAID);
            if ($bucket === SalePaymentStatus::PAID) {
                $counts['paid']++;
            } elseif ($bucket === SalePaymentStatus::PARTIAL) {
                $counts['partial']++;
            } else {
                $counts['unpaid']++;
            }
        }

        return $counts;
    }

    /**
     * Mobile Orders Revenue card: subtract approved route expenses for the same
     * date window + optional cashier/route filters (matches mobile app KPIs).
     *
     * @param  array<string, mixed>  $summary
     * @param  array<string, mixed>|null  $listScope
     * @return array<string, mixed>
     */
    protected function applyMobileExpenseDeductionToSummary(array $summary, Request $request, ?array $listScope): array
    {
        $orderSource = strtolower(trim((string) $request->input('order_source', '')));
        $channel = strtolower(trim((string) $request->input('channel', '')));
        $isMobileList = $orderSource === 'mobile' || $channel === 'mobile';
        if (! $isMobileList) {
            return $summary;
        }

        $user = $request->user();
        if (! $user) {
            return $summary;
        }

        $fromRaw = $request->filled('from_date')
            ? (string) $request->input('from_date')
            : (string) ($listScope['from'] ?? '');
        $toRaw = $request->filled('to_date')
            ? (string) $request->input('to_date')
            : (string) ($listScope['to'] ?? '');
        if ($fromRaw === '' || $toRaw === '') {
            return $summary;
        }

        try {
            $from = Carbon::parse($fromRaw)->startOfDay();
            $to = Carbon::parse($toRaw)->startOfDay();
        } catch (\Throwable) {
            return $summary;
        }

        if ($from->greaterThan($to)) {
            [$from, $to] = [$to, $from];
        }

        $expenseTotal = app(MobileRouteExpenseService::class)->approvedTotalForManagerBetween(
            $user,
            $from,
            $to,
            [
                'cashier_id' => $this->resolveListFilterInt($request, 'cashier_id'),
                'route_id' => $this->resolveListFilterInt($request, 'route_id'),
            ],
        );

        if ($expenseTotal <= 0) {
            $summary['gross_revenue'] = round((float) ($summary['revenue'] ?? 0), 2);
            $summary['expense_total'] = 0.0;

            return $summary;
        }

        $gross = round((float) ($summary['revenue'] ?? 0), 2);
        $summary['gross_revenue'] = $gross;
        $summary['expense_total'] = $expenseTotal;
        $summary['revenue'] = round($gross - $expenseTotal, 2);

        return $summary;
    }

    /**
     * Read list filters from top-level query params or filter[cashier_id] style
     * (Mobile Orders sends the latter via buildPageParams).
     */
    protected function resolveListFilterInt(Request $request, string $key): ?int
    {
        if ($request->filled($key)) {
            $value = (int) $request->input($key);

            return $value > 0 ? $value : null;
        }

        $fromFilter = data_get($request->input('filter', []), $key);
        if ($fromFilter === null || $fromFilter === '') {
            return null;
        }

        $value = (int) $fromFilter;

        return $value > 0 ? $value : null;
    }

    public function show(Request $request, string $id)
    {
        $sale = $this->baseQuery($request)->with([
            'items.product.unit',
            'items.serialUnit.identifiers',
            'customer:customer_num,customer_name,phone_number,additional_phone,kra_pin,town,terms_of_payment,route_id,organization_id',
            'kraResponse',
            'cashier:id,username,full_name',
            'branch:id,branch_name,branch_address,branch_phone,branch_email',
        ])->findOrFail($id);
        $gate = $this->erp->gateForUser($request->user());
        $permissions = app(UserPermissionService::class);
        if (! SalesOrderQueuePermissions::userCanViewSale($request->user(), $sale, $gate, $permissions)) {
            abort(403, 'You do not have permission to view this order.');
        }

        $cache = app(CompletedSalesCacheService::class);
        $hasSerializedLines = $sale->items->contains(
            static fn ($item): bool => $item->serial_unit_id !== null,
        );
        if ($cache->isImmutableSale($sale) && ! $hasSerializedLines) {
            $orgId = (int) ($sale->organization_id ?? 0);
            $cached = $orgId > 0 ? $cache->getSaleDetail($orgId, (int) $sale->id, 'web') : null;
            if (is_array($cached)) {
                return response()->json($cache->hydrateWebSaleDetail($cached, $sale, $request->user()));
            }
        }

        $sale = app(SaleOrderPresentationService::class)->enrichSale($sale, $request->user(), $gate);
        $channel = $sale->channel ?: 'backend';
        $workflowService = OrderWorkflowService::forGate($gate);
        $workflow = $workflowService->forChannel($channel);
        $editService = app(PosOrderEditService::class);
        $lineEditService = app(BackofficeOrderLineEditService::class);
        $status = (string) $sale->status;

        $payload = array_merge($sale->toArray(), [
            'workflow' => $workflow,
            'workflow_status' => $workflowService->alignStatusToPipeline($status, $channel),
            'can_edit' => $editService->canRestoreSaleToCart($sale, $request->user(), $gate),
            'can_edit_lines' => $lineEditService->canEditLineQuantities($sale, $request->user(), $gate),
            // Explicit reprint is always allowed (unpaid / cancelled / any stage).
            'can_print_invoice' => true,
            'can_collect_payment' => $workflowService->canCollectPaymentForOrder(
                $status,
                $channel,
                (string) ($sale->payment_status ?? ''),
            ),
            'can_convert_to_paid' => $workflowService->canConvertToPaidForOrder(
                $status,
                $channel,
                (string) ($sale->payment_status ?? ''),
            ),
            'can_convert_to_unpaid' => $workflowService->canConvertToUnpaidForOrder(
                $status,
                $channel,
                (string) ($sale->payment_status ?? ''),
            ) && (int) ($sale->customer_num ?? 0) > 0,
            'order_connectivity' => $sale->mobileOrderConnectivity(),
            'is_offline_order' => $sale->isOfflineMobileOrder(),
        ]);

        if ($cache->isImmutableSale($sale)) {
            $orgId = (int) ($sale->organization_id ?? 0);
            if ($orgId > 0) {
                // Cache a viewer-independent copy: drop the per-viewer capability
                // flags, and null out action_request so one viewer's pending-approval
                // presentation is never served to another from cache. The live
                // response below still returns this viewer's real action_request.
                $cache->putSaleDetail($orgId, (int) $sale->id, 'web', collect($payload)->except([
                    'can_edit', 'can_edit_lines', 'can_print_invoice', 'can_collect_payment',
                    'can_convert_to_paid', 'can_convert_to_unpaid',
                ])->merge(['action_request' => null])->all());
            }
        }

        return response()->json($payload);
    }

    /**
     * Newest-first by when the order was placed (created_at).
     * Do not sort on completed_at — completed older orders would jump above new ones.
     *
     * @param  Builder<\App\Models\Sale>  $query
     */
    protected function applyOrdersListSort(Builder $query, string $sort): void
    {
        if (in_array($sort, ['customer_name', '-customer_name'], true)) {
            RouteOrderScope::withCustomerRouteJoin($query);
            if (empty($query->getQuery()->columns)) {
                $query->select('sales.*');
            }
            $customerExpr = 'COALESCE('.RouteOrderScope::CUSTOMER_JOIN_ALIAS.'.customer_name, sales.customer_name_override)';
            if ($sort === '-customer_name') {
                $query->orderByRaw("{$customerExpr} desc")->orderByDesc('sales.id');
            } else {
                $query->orderByRaw("{$customerExpr} asc")->orderBy('sales.id');
            }

            return;
        }

        match ($sort) {
            'created_at' => $query
                ->orderBy('sales.created_at')
                ->orderBy('sales.order_num')
                ->orderBy('sales.id'),
            '-order_num' => $query
                ->orderByDesc('sales.order_num')
                ->orderByDesc('sales.id'),
            'order_num' => $query
                ->orderBy('sales.order_num')
                ->orderBy('sales.id'),
            '-order_total' => $query
                ->orderByDesc('sales.order_total')
                ->orderByDesc('sales.id'),
            'order_total' => $query
                ->orderBy('sales.order_total')
                ->orderBy('sales.id'),
            '-status' => $query
                ->orderByDesc('sales.status')
                ->orderByDesc('sales.id'),
            'status' => $query
                ->orderBy('sales.status')
                ->orderBy('sales.id'),
            '-channel' => $query
                ->orderByDesc('sales.channel')
                ->orderByDesc('sales.id'),
            'channel' => $query
                ->orderBy('sales.channel')
                ->orderBy('sales.id'),
            // Default and -created_at: newest placed orders first.
            default => $query
                ->orderByDesc('sales.created_at')
                ->orderByDesc('sales.order_num')
                ->orderByDesc('sales.id'),
        };
    }

    /**
     * @param  Builder<\App\Models\Sale>  $query
     */
    protected function applyColumnFilters(Builder $query, Request $request): void
    {
        $order = trim((string) $request->input('filter_order', ''));
        if ($order !== '') {
            $orderNum = null;
            if (preg_match('/^#?S0*(\d+)$/i', $order, $matches)) {
                $orderNum = (int) $matches[1];
            } elseif (ctype_digit($order)) {
                $orderNum = (int) $order;
            }
            if ($orderNum !== null && $orderNum > 0) {
                // Same predicate as q=S1554 / q=1554 — order_num or pos_order_num.
                $query->where(function ($sub) use ($orderNum) {
                    $sub->where('sales.order_num', $orderNum)
                        ->orWhere('sales.pos_order_num', $orderNum);
                });
            } else {
                $query->where(function ($sub) use ($order) {
                    $sub->whereRaw('CAST(sales.order_num AS CHAR) LIKE ?', ["%{$order}%"])
                        ->orWhereRaw('CAST(sales.pos_order_num AS CHAR) LIKE ?', ["%{$order}%"]);
                });
            }
        }

        $posOrder = trim((string) $request->input('filter_pos_order', ''));
        if ($posOrder !== '') {
            if (ctype_digit($posOrder)) {
                $query->where('sales.pos_order_num', (int) $posOrder);
            } else {
                $query->whereRaw('CAST(sales.pos_order_num AS CHAR) LIKE ?', ["%{$posOrder}%"]);
            }
        }

        $customer = trim((string) $request->input('filter_customer', ''));
        if ($customer !== '') {
            $like = '%'.$customer.'%';
            $query->where(function ($sub) use ($like, $customer) {
                $sub->where('sales.customer_name_override', 'like', $like)
                    ->orWhere('sales.customer_num', 'like', $like)
                    ->orWhereHas('customer', fn ($c) => $c->where('customer_name', 'like', $like));
                if (ctype_digit($customer)) {
                    $sub->orWhere('sales.customer_num', (int) $customer);
                }
            });
        }

        $amount = trim((string) $request->input('filter_amount', ''));
        if ($amount !== '') {
            $numeric = (float) preg_replace('/[^\d.]/', '', $amount);
            if ($numeric > 0) {
                $query->whereBetween('sales.order_total', [
                    round($numeric - 0.009, 2),
                    round($numeric + 0.009, 2),
                ]);
            }
        }

        $method = trim((string) $request->input('filter_method', ''));
        if ($method !== '') {
            $like = '%'.$method.'%';
            $query->where(function ($sub) use ($like) {
                $sub->where('sales.payment_method_code', 'like', $like)
                    ->orWhere('sales.payment_status', 'like', $like);
            });
        }

        $placedBy = trim((string) $request->input('filter_placed_by', ''));
        if ($placedBy !== '') {
            $like = '%'.$placedBy.'%';
            $query->whereHas('cashier', function ($c) use ($like) {
                $c->where('full_name', 'like', $like)
                    ->orWhere('username', 'like', $like);
            });
        }

        $source = trim((string) $request->input('filter_source', ''));
        if ($source !== '' && strtolower($source) !== 'all') {
            $query->where(function ($sub) use ($source) {
                $sub->where('sales.order_source', $source)
                    ->orWhere('sales.channel', $source);
            });
        }
    }

    /**
     * @param  \App\Services\Erp\CapabilityGate  $gate
     */
    protected function resolveOrdersListSort(Request $request, $gate): string
    {
        $requested = trim((string) $request->input('sort', ''));
        $allowed = [
            '-created_at', 'created_at',
            '-order_num', 'order_num',
            '-order_total', 'order_total',
            '-status', 'status',
            '-channel', 'channel',
            '-customer_name', 'customer_name',
        ];
        if (in_array($requested, $allowed, true)) {
            return $requested;
        }

        return app(OrganizationPlatformConfigService::class)->normalizeOrdersListSort(
            $gate->moduleSettings('sales')['orders_list_sort'] ?? '-created_at',
        );
    }
}
