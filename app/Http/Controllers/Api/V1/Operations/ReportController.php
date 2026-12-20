<?php

namespace App\Http\Controllers\Api\V1\Operations;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\InventoryTransaction;
use App\Models\LpoMst;
use App\Models\Organization;
use App\Models\Uom;
use App\Models\User;
use App\Services\Sales\CreditNoteService;
use App\Services\Sales\MobileSalesService;
use App\Services\Accounting\CustomerInvoiceService;
use App\Services\Auth\UserAccessService;
use App\Services\Auth\UserLoginChannelService;
use App\Services\Auth\UserPermissionService;
use App\Services\Cache\OrganizationCache;
use App\Services\Catalog\ProductCatalogFilterService;
use App\Services\Catalog\ProductPriceSheetService;
use App\Services\Erp\CapabilityGate;
use App\Services\Erp\ErpContext;
use App\Services\Erp\OrderWorkflowService;
use App\Services\Fulfillment\TripLoadReportService;
use App\Services\Inventory\LowStockReportService;
use App\Services\Inventory\StockChainReportService;
use App\Services\Inventory\StockCostCalculation;
use App\Services\Inventory\StockOnHandReportService;
use App\Services\Inventory\StockUomDisplayService;
use App\Services\Inventory\StockValuationReportService;
use App\Services\Inventory\StockValuationService;
use App\Services\LpoModuleService;
use App\Services\Pos\TillReportMetrics;
use App\Services\Reports\HospitalityEodReportService;
use App\Services\Reports\HospitalityPaymentsBreakdownService;
use App\Services\Reports\PaymentsBreakdownService;
use App\Services\Reports\ReportProductStyleEnricher;
use App\Services\Sales\CentrixSalesScope;
use App\Support\AppTimezone;
use App\Support\CentrixAgentServiceUser;
use App\Support\EffectiveSaleDate;
use App\Support\ReportDateRangeGuard;
use App\Support\SalePaymentStatus;
use App\Support\SalesChannelLabels;
use App\Support\SalesReportUserScope;
use App\Support\ShopDebtorsPermissions;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use App\Support\SchemaProbe;

class ReportController extends Controller
{
    public function __construct(protected ErpContext $erp) {}

    /** Cashier/user lookup for report filters (no admin module required). */
    public function filterCashiers(Request $request)
    {
        $user = $request->user();
        $access = app(UserAccessService::class);
        $orgId = $access->organizationId($user, $request);
        abort_unless($orgId, 403);

        $query = User::query()
            ->with('role:id,role_name')
            ->whereNull('deleted_at')
            ->where('organization_id', $orgId);

        CentrixAgentServiceUser::excludeFromQuery($query);

        if ($this->isMobileRequest($request) && ! $this->canViewOtherCashiers($user)) {
            $query->where('id', $user->id);
        }

        if ($request->filled('branch_id')) {
            $requestedBranchId = (int) $request->input('branch_id');
            $access->assertBranchInOrganization($user, $requestedBranchId, $request);
            if (! $access->isOrgWide($user)) {
                abort_unless(
                    $requestedBranchId === $access->branchId($user),
                    403,
                    'You do not have access to this branch.',
                );
            }
            $query->where(function ($inner) use ($requestedBranchId) {
                $inner->where('branch_id', $requestedBranchId)
                    ->orWhere('access_scope', 'org');
            });
        } elseif (! $access->isOrgWide($user)) {
            $branchId = $access->branchId($user);
            if ($branchId !== null) {
                $query->where(function ($inner) use ($branchId) {
                    $inner->where('branch_id', $branchId)
                        ->orWhere('access_scope', 'org');
                });
            }
        }

        if ($request->filled('id')) {
            $row = (clone $query)
                ->where('id', (int) $request->input('id'))
                ->first(['id', 'full_name', 'username', 'role_id']);

            abort_unless($row, 404);

            return response()->json([
                'id' => (int) $row->id,
                'full_name' => $row->full_name,
                'username' => $row->username,
                'role_name' => $row->role?->role_name,
                'is_intermediary' => SalesReportUserScope::isCashierOrIntermediaryRole($row),
            ]);
        }

        // Create-order / POS / mobile-sales permission holders only (not stock/HR-only).
        // Also drops inactive users and users linked to inactive employees.
        SalesReportUserScope::applySalesPickerUsers($query);

        $q = trim((string) $request->input('q', ''));
        if ($q !== '') {
            $query->where(function ($inner) use ($q) {
                $inner->where('full_name', 'like', "%{$q}%")
                    ->orWhere('email', 'like', "%{$q}%")
                    ->orWhere('username', 'like', "%{$q}%");
            });
        }

        $perPage = min(max((int) $request->input('per_page', 50), 1), 50);
        $page = max((int) $request->input('page', 1), 1);
        $paginator = $query
            ->orderByRaw('CASE WHEN full_name IS NULL OR full_name = ? THEN 1 ELSE 0 END', [''])
            ->orderBy('full_name')
            ->orderBy('username')
            ->paginate($perPage, ['id', 'full_name', 'username', 'role_id'], 'page', $page)
            ->through(fn (User $user) => [
                'id' => (int) $user->id,
                'full_name' => $user->full_name,
                'username' => $user->username,
                'role_name' => $user->role?->role_name,
                'is_intermediary' => SalesReportUserScope::isCashierOrIntermediaryRole($user),
            ]);

        return response()->json($paginator->toArray());
    }

    /** Report catalog for ERP clients (bootstrap UI). */
    public function catalog(Request $request)
    {
        $inventory = [
            ['key' => 'items-currently-in-stock', 'path' => '/inventory/stock', 'label' => 'Items currently in stock'],
            ['key' => 'low-stock', 'path' => '/reports/low-stock', 'label' => 'Low stock / reorder'],
            ['key' => 'stock-movement', 'path' => '/reports/stock-movement', 'label' => 'Stock ledger (transactions)'],
            ['key' => 'stock-chain', 'path' => '/reports/stock-chain', 'label' => 'Stock chain (receive → sell)'],
            ['key' => 'stock-valuation', 'path' => '/reports/stock-valuation', 'label' => 'Stock valuation'],
            ['key' => 'stock-reservations', 'path' => '/reports/stock-reservations', 'label' => 'Active cart reservations'],
            ['key' => 'stock-receipts', 'path' => '/reports/stock-receipts', 'label' => 'Purchase receipts'],
            ['key' => 'stock-transfers', 'path' => '/reports/stock-transfers', 'label' => 'Stock transfers'],
        ];

        if ((bool) ($this->erp->gateForUser($request->user())
            ->moduleSettings('sales')['sales_rep_stock_enabled'] ?? false)) {
            $inventory[] = [
                'key' => 'sales-rep-stock-movements',
                'path' => '/reports/sales-rep-stock-movements',
                'label' => 'Sales rep stock movements',
            ];
        }

        if ($this->organizationHasMultipleBranches($request)) {
            $inventory[] = [
                'key' => 'branch-stock-transfers',
                'path' => '/reports/branch-stock-transfers',
                'label' => 'Inter-branch transfers',
            ];
        }

        $inventory = array_merge($inventory, [
            ['key' => 'open-lpo', 'path' => '/reports/open-lpo', 'label' => 'Open LPO lines (pending receive)'],
            ['key' => 'purchases-by-supplier', 'path' => '/reports/purchases-by-supplier', 'label' => 'Purchases by supplier'],
            ['key' => 'damages', 'path' => '/reports/damages', 'label' => 'Damages & write-offs'],
            ['key' => 'supplier-returns', 'path' => '/reports/supplier-returns', 'label' => 'Supplier returns'],
            ['key' => 'returns', 'path' => '/reports/returns', 'label' => 'Customer returns'],
            ['key' => 'price-list', 'path' => '/reports/price-list', 'label' => 'Price list & profit margins'],
        ]);

        $catalog = [
            'sales' => [
                ['key' => 'sales-by-product', 'path' => '/reports/sales-by-product', 'label' => 'Sales by product'],
                ['key' => 'sales-by-supplier', 'path' => '/reports/sales-by-supplier', 'label' => 'Sales by supplier'],
                ['key' => 'sales-by-user', 'path' => '/reports/sales-by-user', 'label' => 'Sales by user'],
                ['key' => 'sales-by-customer', 'path' => '/reports/sales-by-customer', 'label' => 'Sales by customer'],
                ['key' => 'sales-by-channel', 'path' => '/reports/sales-by-channel', 'label' => 'Sales by channel & payment status'],
                ['key' => 'daily-sales', 'path' => '/reports/daily-sales', 'label' => 'Daily sales summary'],
                ['key' => 'mobile-route-sales', 'path' => '/reports/mobile-route-sales', 'label' => 'Route order sales'],
                ['key' => 'sales-pipeline', 'path' => '/reports/sales-pipeline', 'label' => 'Open orders pipeline'],
                ['key' => 'vat-collected', 'path' => '/reports/vat-collected', 'label' => 'VAT collected'],
                ['key' => 'category-sales', 'path' => '/reports/category-sales', 'label' => 'Sales by category'],
                ['key' => 'discount-summary', 'path' => '/reports/discount-summary', 'label' => 'Discounts given'],
                ['key' => 'payment-collection', 'path' => '/reports/payment-collection', 'label' => 'Payments by method'],
                ['key' => 'credit-outstanding', 'path' => '/reports/credit-outstanding', 'label' => 'Outstanding credit sales'],
                ['key' => 'eod-cashier', 'path' => '/reports/eod-cashier', 'label' => 'End of day (cashier)'],
                ['key' => 'eod-report', 'path' => '/reports/eod-report', 'label' => 'End of day report'],
            ],
            'compliance' => [
                ['key' => 'kra-compliance-summary', 'path' => '/reports/kra-compliance-summary', 'label' => 'KRA compliance'],
                ['key' => 'kra-receipts', 'path' => '/reports/kra-receipts', 'label' => 'KRA receipts'],
                ['key' => 'kra-unfiscalized-sales', 'path' => '/reports/kra-unfiscalized-sales', 'label' => 'Unfiscalized sales'],
                ['key' => 'vat-collected', 'path' => '/reports/vat-collected', 'label' => 'VAT collected'],
                ['key' => 'audit-trail', 'path' => '/reports/audit-trail', 'label' => 'Audit trail'],
            ],
            'inventory' => $inventory,
            'finance' => [
                ['key' => 'profit-loss', 'path' => '/reports/profit-loss', 'label' => 'Profit & loss (operational)'],
                ['key' => 'profit-loss-by-product', 'path' => '/reports/profit-loss-by-product', 'label' => 'Profit & loss by product'],
                ['key' => 'profit-loss-gl', 'path' => '/reports/profit-loss-gl', 'label' => 'Profit & loss (GL)'],
                ['key' => 'trial-balance', 'path' => '/reports/trial-balance', 'label' => 'Trial balance'],
                ['key' => 'balance-sheet', 'path' => '/reports/balance-sheet', 'label' => 'Balance sheet'],
                ['key' => 'cash-flow', 'path' => '/reports/cash-flow', 'label' => 'Cash flow'],
                ['key' => 'general-ledger', 'path' => '/reports/general-ledger', 'label' => 'General ledger'],
                ['key' => 'accounts-receivable', 'path' => '/reports/accounts-receivable', 'label' => 'Accounts receivable'],
                ['key' => 'accounts-payable', 'path' => '/reports/accounts-payable', 'label' => 'Accounts payable'],
                ['key' => 'ar-aging', 'path' => '/reports/ar-aging', 'label' => 'AR aging'],
                ['key' => 'top-debtors', 'path' => '/reports/top-debtors', 'label' => 'Top debtors'],
                ['key' => 'invoice-payments', 'path' => '/reports/invoice-payments', 'label' => 'Customer invoice payments'],
                ['key' => 'expenses', 'path' => '/reports/expenses', 'label' => 'Expenses by group'],
                ['key' => 'journal-register', 'path' => '/reports/journal-register', 'label' => 'Journal register'],
                ['key' => 'kra-compliance-summary', 'path' => '/reports/kra-compliance-summary', 'label' => 'KRA compliance'],
                ['key' => 'kra-receipts', 'path' => '/reports/kra-receipts', 'label' => 'KRA receipts'],
                ['key' => 'kra-unfiscalized-sales', 'path' => '/reports/kra-unfiscalized-sales', 'label' => 'Unfiscalized sales'],
            ],
            'operations' => [
                ['key' => 'till-sessions', 'path' => '/reports/till-sessions', 'label' => 'Till / float sessions'],
                ['key' => 'audit-trail', 'path' => '/reports/audit-trail', 'label' => 'Audit trail'],
            ],
            'distribution' => [
                ['key' => 'mobile-route-sales', 'path' => '/reports/mobile-route-sales', 'label' => 'Route order sales'],
                ['key' => 'dispatch-trips', 'path' => '/reports/dispatch-trips', 'label' => 'Dispatch trips'],
                ['key' => 'vehicle-trip-loads', 'path' => '/reports/vehicle-trip-loads', 'label' => 'Vehicle trip loads'],
                ['key' => 'driver-trip-loads', 'path' => '/reports/driver-trip-loads', 'label' => 'Driver trip loads'],
                ['key' => 'trip-cash-settlement', 'path' => '/reports/trip-cash-settlement', 'label' => 'Trip cash settlement'],
                ['key' => 'pod-compliance', 'path' => '/reports/pod-compliance', 'label' => 'Proof of delivery'],
                ['key' => 'driver-deliveries', 'path' => '/reports/driver-deliveries', 'label' => 'Driver deliveries'],
            ],
            'hr' => [
                ['key' => 'leave-balance', 'path' => '/reports/leave-balance', 'label' => 'Leave balance'],
                ['key' => 'attendance-register', 'path' => '/reports/attendance-register', 'label' => 'Attendance register'],
                ['key' => 'lateness-list', 'path' => '/reports/lateness-list', 'label' => 'Lateness list'],
                ['key' => 'payroll-summary', 'path' => '/reports/payroll-summary', 'label' => 'Payroll summary'],
                ['key' => 'statutory-deductions', 'path' => '/reports/statutory-deductions', 'label' => 'Statutory deductions'],
                ['key' => 'bank-transfer', 'path' => '/reports/bank-transfer', 'label' => 'Bank transfer'],
                ['key' => 'nssf-remittance', 'path' => '/reports/nssf-remittance', 'label' => 'NSSF remittance'],
                ['key' => 'other-deductions', 'path' => '/reports/other-deductions', 'label' => 'Other deductions by period'],
                ['key' => 'cash-advances', 'path' => '/reports/cash-advances', 'label' => 'Cash advances'],
                ['key' => 'staff-turnover', 'path' => '/reports/staff-turnover', 'label' => 'Staff turnover'],
                ['key' => 'headcount', 'path' => '/reports/headcount', 'label' => 'Headcount'],
                ['key' => 'contract-expiry', 'path' => '/reports/contract-expiry', 'label' => 'Contract expiry'],
                ['key' => 'hr-dashboard-kpi', 'path' => '/reports/hr-dashboard-kpi', 'label' => 'Workforce summary'],
            ],
            'hospitality' => [
                ['key' => 'hospitality-kpi-occupancy', 'path' => '/reports/hospitality-kpi-occupancy', 'label' => 'Occupancy KPI (ADR / RevPAR)'],
                ['key' => 'hospitality-occupancy', 'path' => '/reports/hospitality-occupancy', 'label' => 'Room status'],
                ['key' => 'hospitality-arrivals-departures', 'path' => '/reports/hospitality-arrivals-departures', 'label' => 'Arrivals & departures'],
                ['key' => 'hospitality-folio-balances', 'path' => '/reports/hospitality-folio-balances', 'label' => 'Open folio balances'],
                ['key' => 'hospitality-room-revenue', 'path' => '/reports/hospitality-room-revenue', 'label' => 'Room revenue by type'],
                ['key' => 'hospitality-manager-flash', 'path' => '/reports/hospitality-manager-flash', 'label' => 'Manager flash'],
                ['key' => 'hospitality-fnb-checks', 'path' => '/reports/hospitality-fnb-checks', 'label' => 'F&B check sales'],
                ['key' => 'hospitality-fnb-by-outlet', 'path' => '/reports/hospitality-fnb-by-outlet', 'label' => 'F&B by outlet'],
                ['key' => 'hospitality-fnb-by-hour', 'path' => '/reports/hospitality-fnb-by-hour', 'label' => 'F&B by hour'],
                ['key' => 'hospitality-fnb-by-category', 'path' => '/reports/hospitality-fnb-by-category', 'label' => 'F&B by category'],
                ['key' => 'hospitality-open-checks', 'path' => '/reports/hospitality-open-checks', 'label' => 'Open / unpaid checks'],
                ['key' => 'hospitality-voids', 'path' => '/reports/hospitality-voids', 'label' => 'Voided checks'],
                ['key' => 'hospitality-eod-cashier', 'path' => '/reports/hospitality-eod-cashier', 'label' => 'End of day — cashier (food, drink & rooms)'],
                ['key' => 'hospitality-profit-loss', 'path' => '/reports/hospitality-profit-loss', 'label' => 'Hospitality P&L'],
                ['key' => 'hospitality-consumption-variance', 'path' => '/reports/hospitality-consumption-variance', 'label' => 'Consumption variance'],
            ],
            'customer' => [
                ['key' => 'customer-statement', 'path' => '/reports/customers/{customerNum}/statement', 'label' => 'Customer statement'],
            ],
            'filters' => [
                'branch_id', 'product_code', 'channel', 'cashier_id', 'customer_num',
                'supplier_id', 'supplier_name', 'route_name', 'sale_date', 'sale_day', 'period',
                'from_date', 'to_date', 'date_column', 'per_page', 'aging_bucket',
                'date_from', 'date_to', 'user_id', 'stock_location', 'movement_type', 'q',
                'status', 'payment_status', 'lpo_no', 'organization_id', 'expense_group_id',
                'department_id', 'employment_status', 'employment_type', 'is_active',
                'payroll_run_id', 'period_code', 'days_until_expiry', 'lateness_waived',
            ],
        ];

        if (! ShopDebtorsPermissions::featureEnabled($this->erp->gateForUser($request->user()))) {
            $debtorReportKeys = [
                'accounts-receivable',
                'ar-aging',
                'credit-outstanding',
                'customer-statement',
                'invoice-payments',
                'top-debtors',
            ];
            foreach ($catalog as $group => $items) {
                if (! is_array($items) || $group === 'filters') {
                    continue;
                }
                $catalog[$group] = array_values(array_filter(
                    $items,
                    fn ($item) => ! in_array($item['key'] ?? null, $debtorReportKeys, true),
                ));
            }
        }

        return response()->json($catalog);
    }

    /** KPIs and chart payloads for the reports hub dashboard. */
    public function dashboard(Request $request)
    {
        $data = $request->validate([
            'from_date' => 'nullable|date',
            'to_date' => 'nullable|date',
            'branch_id' => 'nullable|integer',
        ]);

        // Business summary / manager dashboard default to today only (same as sales analytics).
        $period = AppTimezone::reportPeriod(
            $data['from_date'] ?? null,
            $data['to_date'] ?? null,
            1,
        );
        $from = $period['from'];
        $to = $period['to'];
        $prevFrom = $period['prev_from'];
        $prevTo = $period['prev_to'];
        $branchId = $this->resolveReportBranchId($request, $data['branch_id'] ?? null);
        $access = app(UserAccessService::class);
        $orgId = $access->organizationId($request->user(), $request);
        if ($branchId !== null) {
            $access->assertBranchInOrganization($request->user(), $branchId, $request);
        }
        $metricStatuses = app(OrderWorkflowService::class)->metricSaleStatuses();
        $dayExpr = EffectiveSaleDate::daySqlExpression();

        $cacheOrgId = (int) ($orgId ?? 0);
        $build = function () use (
            $from,
            $to,
            $prevFrom,
            $prevTo,
            $branchId,
            $orgId,
            $metricStatuses,
            $dayExpr,
        ) {
            return $this->buildReportsDashboardPayload(
                $from,
                $to,
                $prevFrom,
                $prevTo,
                $branchId,
                $orgId,
                $metricStatuses,
                $dayExpr,
            );
        };

        // Read-only KPI snapshot. TTL 120s; invalidated on checkout via version bump.
        // Never used for payments/stock mutations.
        if ($cacheOrgId > 0) {
            $payload = OrganizationCache::remember(
                $cacheOrgId,
                OrganizationCache::reportsDashboardCacheKey(
                    $cacheOrgId,
                    $branchId,
                    $from->toDateString(),
                    $to->toDateString(),
                ),
                120,
                $build,
            );
        } else {
            $payload = $build();
        }

        $payload['branch_id'] = $branchId;
        $payload['branch_name'] = $branchId === null
            ? 'All Branches'
            : DB::table('branches')->where('id', $branchId)->value('branch_name');
        if (! ShopDebtorsPermissions::featureEnabled($this->erp->gateForUser($request->user()))) {
            unset($payload['kpis']['receivables']);
        }

        return response()->json($payload);
    }

    /**
     * Lean sales trend for manager / mobile charts — two grouped SUM queries only.
     * Avoids rebuilding inventory, receivables, top products, and channel KPIs.
     *
     * @return list<array{date: string, label: string, current: float, previous: float}>
     */
    public function leanSalesTrend(
        ?int $orgId,
        ?int $branchId,
        Carbon $from,
        Carbon $to,
    ): array {
        $fromDay = $from->copy()->startOfDay();
        $toDay = $to->copy()->startOfDay();
        if ($fromDay->gt($toDay)) {
            [$fromDay, $toDay] = [$toDay, $fromDay];
        }

        $build = function () use ($orgId, $branchId, $fromDay, $toDay): array {
            $metricStatuses = app(OrderWorkflowService::class)->metricSaleStatuses();
            $dayExpr = EffectiveSaleDate::daySqlExpression();
            $days = max(1, $fromDay->diffInDays($toDay) + 1);
            $prevTo = $fromDay->copy()->subDay();
            $prevFrom = $prevTo->copy()->subDays($days - 1);

            $salesBase = function (Carbon $start, Carbon $end) use ($branchId, $orgId, $metricStatuses) {
                $query = DB::table('sales')
                    ->whereIn('status', $metricStatuses)
                    ->where('archived', 0)
                    ->when($orgId, fn ($q) => $q->where('organization_id', $orgId))
                    ->when($branchId, fn ($q) => $q->where('branch_id', $branchId));

                EffectiveSaleDate::applyFromToDateFilter(
                    $query,
                    $start->toDateString(),
                    $end->toDateString(),
                );

                return CentrixSalesScope::excludeLegacyMaterialized($query);
            };

            $dailyCurrent = $salesBase($fromDay, $toDay)
                ->selectRaw("{$dayExpr} as day, SUM(order_total) as total")
                ->groupBy('day')
                ->orderBy('day')
                ->get()
                ->mapWithKeys(function ($row) {
                    $key = Carbon::parse((string) $row->day)->toDateString();

                    return [$key => (float) ($row->total ?? 0)];
                });

            $dailyPrevious = $salesBase($prevFrom, $prevTo)
                ->selectRaw("{$dayExpr} as day, SUM(order_total) as total")
                ->groupBy('day')
                ->orderBy('day')
                ->get()
                ->mapWithKeys(function ($row) {
                    $key = Carbon::parse((string) $row->day)->toDateString();

                    return [$key => (float) ($row->total ?? 0)];
                });

            $salesTrend = [];
            $cursor = $fromDay->copy();
            $previousCursor = $prevFrom->copy();
            while ($cursor->lte($toDay)) {
                $dayKey = $cursor->toDateString();
                $previousDayKey = $previousCursor->toDateString();
                $salesTrend[] = [
                    'date' => $dayKey,
                    'label' => $cursor->format('M j'),
                    'current' => (float) ($dailyCurrent[$dayKey] ?? 0),
                    'previous' => (float) ($dailyPrevious[$previousDayKey] ?? 0),
                ];
                $cursor->addDay();
                $previousCursor->addDay();
            }

            return $salesTrend;
        };

        $cacheOrgId = (int) ($orgId ?? 0);
        if ($cacheOrgId <= 0) {
            return $build();
        }

        return OrganizationCache::remember(
            $cacheOrgId,
            sprintf(
                'reports.sales_trend:v%d:b%d:%s:%s',
                OrganizationCache::reportsDashboardVersion($cacheOrgId),
                (int) $branchId,
                $fromDay->toDateString(),
                $toDay->toDateString(),
            ),
            120,
            $build,
        );
    }

    /**
     * @param  list<string>  $metricStatuses
     * @return array<string, mixed>
     */
    protected function buildReportsDashboardPayload(
        Carbon $from,
        Carbon $to,
        Carbon $prevFrom,
        Carbon $prevTo,
        ?int $branchId,
        ?int $orgId,
        array $metricStatuses,
        string $dayExpr,
    ): array {
        $salesBase = function (Carbon $start, Carbon $end) use ($branchId, $orgId, $metricStatuses) {
            $query = DB::table('sales')
                ->whereIn('status', $metricStatuses)
                ->where('archived', 0)
                ->when($orgId, fn ($q) => $q->where('organization_id', $orgId))
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId));

            EffectiveSaleDate::applyFromToDateFilter(
                $query,
                $start->toDateString(),
                $end->toDateString(),
            );

            return CentrixSalesScope::excludeLegacyMaterialized($query);
        };

        $totalSales = (float) $salesBase($from, $to)->sum('order_total');
        $prevTotalSales = (float) $salesBase($prevFrom, $prevTo)->sum('order_total');

        $grossProfitForPeriod = function (Carbon $start, Carbon $end) use ($orgId, $branchId, $metricStatuses) {
            // Gross profit = (qty × unit/selling price) − (qty × cost) = gross sales − COGS.
            // Do not subtract VAT from revenue here: unit_price and cost_price are on the same basis.
            $revenue = (float) CentrixSalesScope::excludeLegacyMaterialized(
                DB::table('sales')
                    ->whereIn('status', $metricStatuses)
                    ->where('archived', 0),
            )
                ->when($orgId, fn ($q2) => $q2->where('organization_id', $orgId))
                ->when($branchId, fn ($q2) => $q2->where('branch_id', $branchId))
                ->tap(fn ($q2) => EffectiveSaleDate::applyFromToDateFilter($q2, $start->toDateString(), $end->toDateString()))
                ->selectRaw('COALESCE(SUM(order_total), 0) as gross')
                ->value('gross');

            $cogsQuery = DB::table('sale_items as si')
                ->join('sales as cs', 'cs.id', '=', 'si.sale_id')
                ->join('products as p', function ($join) {
                    $join->on('p.product_code', '=', 'si.product_code')
                        ->on('p.organization_id', '=', 'cs.organization_id');
                })
                ->leftJoin('uoms as uom', 'uom.id', '=', 'p.unit_id')
                ->whereIn('cs.status', $metricStatuses)
                ->where('cs.archived', 0)
                ->when($orgId, fn ($q2) => $q2->where('cs.organization_id', $orgId))
                ->when($branchId, fn ($q2) => $q2->where('cs.branch_id', $branchId))
                ->tap(fn ($q2) => EffectiveSaleDate::applyFromToDateFilter($q2, $start->toDateString(), $end->toDateString(), 'cs'))
                ->tap(fn ($q2) => CentrixSalesScope::excludeLegacyMaterialized($q2, 'cs'));
            if ($orgId) {
                app(StockValuationService::class)
                    ->joinLatestReceiptCosts($cogsQuery, (int) $orgId, 'p', 'cs', 'lrc');
            }
            $cogs = (float) $cogsQuery
                ->selectRaw(
                    'COALESCE(SUM('.$this->soldLineCogsSumSql($orgId ? 'lrc' : null).'), 0) as total_cost',
                )
                ->value('total_cost');

            return $revenue - $cogs;
        };

        $grossProfit = $grossProfitForPeriod($from, $to);
        $prevGrossProfit = $grossProfitForPeriod($prevFrom, $prevTo);

        $receivables = (float) DB::table('customers')
            ->whereNull('deleted_at')
            ->when($orgId, fn ($q) => $q->where('organization_id', $orgId))
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->sum('current_balance');

        $creditOutstanding = (float) DB::table('sales as s')
            ->where('s.is_credit_sale', 1)
            ->whereRaw('(COALESCE(s.order_total, 0) - COALESCE(s.amount_paid, 0)) > 0.01')
            ->whereIn('s.status', $metricStatuses)
            ->whereNotNull('s.customer_num')
            ->when($orgId, fn ($q) => $q->where('s.organization_id', $orgId))
            ->when($branchId, fn ($q) => $q->where('s.branch_id', $branchId))
            ->tap(fn ($q) => EffectiveSaleDate::applyFromToDateFilter(
                $q,
                $from->toDateString(),
                $to->toDateString(),
                's',
            ))
            ->whereNotExists(function ($sub) {
                $sub->select(DB::raw(1))
                    ->from('customer_invoices as ci')
                    ->whereColumn('ci.sale_id', 's.id')
                    ->whereNull('ci.deleted_at');
            })
            ->selectRaw('COALESCE(SUM(s.order_total - s.amount_paid), 0) as total')
            ->value('total');

        $receivables = round($receivables + $creditOutstanding, 2);

        $creditIssuedQuery = CentrixSalesScope::excludeLegacyMaterialized(
            DB::table('sales')
                ->whereIn('status', $metricStatuses)
                ->where('archived', 0)
                ->where('is_credit_sale', 1)
                ->when($orgId, fn ($q) => $q->where('organization_id', $orgId))
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId)),
        );
        EffectiveSaleDate::applyFromToDateFilter($creditIssuedQuery, $from->toDateString(), $to->toDateString());
        $creditIssued = (float) $creditIssuedQuery->sum('order_total');

        $paymentsCollected = (float) DB::table('customer_invoice_payments as p')
            ->when($orgId, fn ($q) => $q->where('p.organization_id', $orgId))
            ->when(
                SchemaProbe::hasColumn('customer_invoice_payments', 'is_account_credit_application'),
                fn ($q) => $q->where('p.is_account_credit_application', false),
            )
            ->when($branchId, function ($q) use ($branchId) {
                $q->join('customer_invoices as ci', 'ci.id', '=', 'p.customer_invoice_id')
                    ->where('ci.branch_id', $branchId);
            }, function ($q) use ($orgId) {
                if ($orgId) {
                    $q->whereIn('p.customer_invoice_id', function ($sub) use ($orgId) {
                        $sub->select('ci.id')
                            ->from('customer_invoices as ci')
                            ->join('branches as b', 'b.id', '=', 'ci.branch_id')
                            ->where('b.organization_id', $orgId);
                    });
                }
            })
            ->whereDate('p.date_paid', '>=', $from->toDateString())
            ->whereDate('p.date_paid', '<=', $to->toDateString())
            ->sum('p.amount_paid');

        $prevReceivables = max(0, $receivables - $creditIssued + $paymentsCollected);

        // Stock value = on-hand qty × selling price (shared cache with manager home KPIs).
        $inventorySummary = app(StockValuationService::class)->summarizeCached($orgId, $branchId);
        $shopInventoryValue = $inventorySummary['shop_value'];
        $storeInventoryValue = $inventorySummary['store_value'];
        $inventoryValue = $inventorySummary['value'];

        $receiptValue = (float) DB::table('stock_receipts')
            ->whereDate('created_at', '>=', $from->toDateString())
            ->whereDate('created_at', '<=', $to->toDateString())
            ->when($orgId, fn ($q) => $q->where('organization_id', $orgId))
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->selectRaw('SUM(units_received * COALESCE(cost_price, 0)) as total')
            ->value('total');

        $prevReceiptValue = (float) DB::table('stock_receipts')
            ->whereDate('created_at', '>=', $prevFrom->toDateString())
            ->whereDate('created_at', '<=', $prevTo->toDateString())
            ->when($orgId, fn ($q) => $q->where('organization_id', $orgId))
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->selectRaw('SUM(units_received * COALESCE(cost_price, 0)) as total')
            ->value('total');

        $prevInventory = max(0, $inventoryValue - $receiptValue + $prevReceiptValue);

        $dailyCurrentRows = $salesBase($from, $to)
            ->selectRaw("{$dayExpr} as day, SUM(order_total) as total")
            ->groupBy('day')
            ->orderBy('day')
            ->get();

        $dailyPreviousRows = $salesBase($prevFrom, $prevTo)
            ->selectRaw("{$dayExpr} as day, SUM(order_total) as total")
            ->groupBy('day')
            ->orderBy('day')
            ->get();

        $dailyCurrent = $dailyCurrentRows->mapWithKeys(function ($row) {
            $key = Carbon::parse((string) $row->day)->toDateString();

            return [$key => (float) ($row->total ?? 0)];
        });

        $dailyPrevious = $dailyPreviousRows->mapWithKeys(function ($row) {
            $key = Carbon::parse((string) $row->day)->toDateString();

            return [$key => (float) ($row->total ?? 0)];
        });

        $salesTrend = [];
        $cursor = $from->copy();
        $previousCursor = $prevFrom->copy();
        while ($cursor->lte($to)) {
            $dayKey = $cursor->toDateString();
            $previousDayKey = $previousCursor->toDateString();
            $salesTrend[] = [
                'date' => $dayKey,
                'label' => $cursor->format('M j'),
                'current' => (float) ($dailyCurrent[$dayKey] ?? 0),
                'previous' => (float) ($dailyPrevious[$previousDayKey] ?? 0),
            ];
            $cursor->addDay();
            $previousCursor->addDay();
        }

        $topProducts = DB::table('v_sales_by_product')
            ->where('sale_date', '>=', $from->toDateString())
            ->where('sale_date', '<=', $to->toDateString())
            ->when($orgId, function ($q) use ($orgId) {
                if ($this->viewColumnExists('v_sales_by_product', 'organization_id')) {
                    $q->where('organization_id', $orgId);
                } else {
                    $this->scopeOrganizationBranches($q, $orgId);
                }
            })
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->selectRaw('product_code, product_name, SUM(total_revenue) as revenue')
            ->groupBy('product_code', 'product_name')
            ->orderByDesc('revenue')
            ->limit(5)
            ->get()
            ->map(fn ($row) => [
                'product_code' => $row->product_code,
                'product_name' => $row->product_name,
                'revenue' => (float) $row->revenue,
            ])
            ->values()
            ->all();

        $topProducts = app(ReportProductStyleEnricher::class)->enrichRows($topProducts, (int) $orgId);

        $topTotal = array_sum(array_column($topProducts, 'revenue'));
        $topProducts = array_map(function ($row) use ($topTotal) {
            $row['share_pct'] = $topTotal > 0 ? round(($row['revenue'] / $topTotal) * 100, 1) : 0;

            return $row;
        }, $topProducts);

        $channelRows = $salesBase($from, $to)
            ->selectRaw('channel, SUM(order_total) as revenue, COUNT(*) as orders')
            ->groupBy('channel')
            ->orderByDesc('revenue')
            ->get();

        $salesByChannel = $this->aggregateSalesByChannel($channelRows);

        return [
            'period' => [
                'from_date' => $from->toDateString(),
                'to_date' => $to->toDateString(),
                'previous_from_date' => $prevFrom->toDateString(),
                'previous_to_date' => $prevTo->toDateString(),
            ],
            'kpis' => [
                'total_sales' => [
                    'value' => $totalSales,
                    'change_pct' => $this->pctChange($totalSales, $prevTotalSales),
                ],
                'gross_profit' => [
                    'value' => $grossProfit,
                    'change_pct' => $this->pctChange($grossProfit, $prevGrossProfit),
                ],
                'receivables' => [
                    'value' => $receivables,
                    'change_pct' => $this->pctChange($receivables, $prevReceivables),
                ],
                'inventory_value' => [
                    'value' => $inventoryValue,
                    'shop_value' => $shopInventoryValue,
                    'store_value' => $storeInventoryValue,
                    'change_pct' => $this->pctChange($inventoryValue, $prevInventory),
                ],
            ],
            'sales_trend' => $salesTrend,
            'top_products' => $topProducts,
            'sales_by_channel' => $salesByChannel,
        ];
    }

    protected function pctChange(float $current, float $previous): ?float
    {
        if ($previous == 0.0) {
            return $current > 0 ? 100.0 : 0.0;
        }

        return round((($current - $previous) / abs($previous)) * 100, 1);
    }

    /**
     * @param  Collection<int, object{channel: ?string, revenue: mixed, orders: mixed}>  $channelRows
     * @return list<array{channel: string, channel_label: string, revenue: float, orders: int, share_pct: float}>
     */
    protected function aggregateSalesByChannel($channelRows): array
    {
        $grouped = [];
        foreach ($channelRows as $row) {
            $key = SalesChannelLabels::metricKey($row->channel);
            if (! isset($grouped[$key])) {
                $grouped[$key] = ['channel' => $key, 'revenue' => 0.0, 'orders' => 0];
            }
            $grouped[$key]['revenue'] += (float) $row->revenue;
            $grouped[$key]['orders'] += (int) $row->orders;
        }

        $rows = collect($grouped)->sortByDesc('revenue')->values();
        $total = (float) $rows->sum('revenue');

        return $rows->map(fn ($row) => [
            'channel' => $row['channel'],
            'channel_label' => SalesChannelLabels::label($row['channel']),
            'revenue' => $row['revenue'],
            'orders' => $row['orders'],
            'share_pct' => $total > 0 ? round(($row['revenue'] / $total) * 100, 1) : 0,
        ])->all();
    }

    public function salesByProduct(Request $request)
    {
        $filters = $this->scopeMobileReportCashier($request, $this->filters($request));
        $cashierScoped = (int) ($filters['cashier_id'] ?? 0) > 0;
        $view = $cashierScoped ? 'v_sales_by_cashier_product' : 'v_sales_by_product';
        $topSelling = $request->input('rank_by') === 'qty_sold';
        $dimensions = [
            'organization_id',
            'branch_id',
            'product_code',
            'product_name',
            'sell_uom',
        ];
        if (! $topSelling) {
            $dimensions[] = 'channel';
        }

        return response()->json($this->reportFromViewOverall(
            $view,
            $filters,
            array_merge(
                ['sale_date', 'branch_id', 'product_code', 'channel'],
                $cashierScoped ? ['cashier_id'] : [],
            ),
            $dimensions,
            ['qty_sold', 'total_revenue', 'total_vat', 'total_discount'],
            $this->salesLineUomMaxColumns(),
            $topSelling
                ? fn ($q) => $q->orderByDesc('qty_sold')
                    ->orderByDesc('total_revenue')
                    ->orderBy('product_name')
                : fn ($q) => $q->orderBy('product_name')->orderBy('channel'),
        ));
    }

    public function salesBySupplier(Request $request)
    {
        $filters = $this->scopeMobileReportCashier($request, $this->filters($request));
        $cashierScoped = (int) ($filters['cashier_id'] ?? 0) > 0;
        $view = $cashierScoped ? 'v_sales_by_cashier_supplier' : 'v_sales_by_supplier';

        return response()->json($this->reportFromViewOverall(
            $view,
            $filters,
            array_merge(
                ['sale_date', 'branch_id', 'supplier_id', 'supplier_name', 'channel', 'product_code'],
                $cashierScoped ? ['cashier_id'] : [],
            ),
            [
                'organization_id', 'branch_id', 'supplier_id', 'supplier_name', 'supplier_code',
                'product_code', 'product_name', 'channel',
            ],
            ['order_count', 'qty_sold', 'total_revenue', 'total_vat', 'total_discount'],
            $this->salesLineUomMaxColumns(),
            fn ($q) => $q->orderBy('supplier_name')->orderBy('product_name')->orderBy('channel'),
        ));
    }

    public function salesByUser(Request $request)
    {
        $filters = $this->filters($request);
        if (
            $this->isMobileRequest($request)
            && ! $this->canViewSalesByUserDrilldown($request->user())
        ) {
            $filters['cashier_id'] = (int) $request->user()->id;
        }

        return response()->json($this->reportFromViewOverall(
            'v_sales_by_user',
            $filters,
            ['sale_date', 'branch_id', 'cashier_id', 'channel'],
            ['organization_id', 'branch_id', 'cashier_id', 'salesperson', 'channel'],
            ['order_count', 'collected_order_count', 'unpaid_order_count', 'gross_sales', 'total_vat', 'net_sales', 'amount_collected', 'fully_paid_sales', 'unpaid_sales', 'outstanding_balance', 'cogs', 'gross_profit'],
            [],
            fn ($q) => $q->orderByDesc('gross_sales')->orderBy('salesperson'),
        ));
    }

    public function salesByUserOrders(Request $request)
    {
        $filters = $request->validate([
            'from_date' => ['required', 'date'],
            'to_date' => ['required', 'date', 'after_or_equal:from_date'],
            'cashier_id' => ['required', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        $canViewOtherCashiers = $this->canViewSalesByUserDrilldown($request->user());
        if (! $canViewOtherCashiers) {
            $filters['cashier_id'] = (int) $request->user()->id;
        }

        return response()->json(
            app(MobileSalesService::class)->listReportCashierOrders(
                $request->user(),
                $filters,
                allowReportDrilldown: $canViewOtherCashiers,
            ),
        );
    }

    public function salesByUserOrder(Request $request, int $saleId)
    {
        $canViewOtherCashiers = $this->canViewSalesByUserDrilldown($request->user());

        return response()->json(
            app(MobileSalesService::class)->showOrder(
                $request->user(),
                $saleId,
                allChannels: $canViewOtherCashiers,
                allCashiers: $canViewOtherCashiers,
                reportDrilldown: $canViewOtherCashiers,
            ),
        );
    }

    public function salesByCustomer(Request $request)
    {
        $filters = $this->scopeMobileReportCashier($request, $this->filters($request));
        $orgId = app(UserAccessService::class)->organizationId($request->user(), $request);
        $fromDate = trim((string) ($filters['from_date'] ?? ''));
        $toDate = trim((string) ($filters['to_date'] ?? ''));
        $hasPeriod = $orgId && $fromDate !== '' && $toDate !== '';
        $hasCashier = (int) ($filters['cashier_id'] ?? 0) > 0;

        // Date range → period aggregates from sales (same placed-date + unpaid maths as
        // Sales → Unpaid / Sales by User). The customer view is lifetime and must not
        // be filtered with whereExists alone (that kept lifetime purchased/outstanding).
        if ($hasPeriod || $hasCashier) {
            if (! $hasPeriod) {
                $fromDate = '1970-01-01';
                $toDate = now()->toDateString();
            }

            return $this->salesByCustomerForPeriod($request, $filters, (int) $orgId, $fromDate, $toDate);
        }

        $q = DB::table('v_sales_by_customer');
        $this->scopeReportQueryToOrganization($q, $request, 'v_sales_by_customer', [
            'customer_num', 'route_name',
        ]);

        foreach (['customer_num', 'route_name'] as $col) {
            if (isset($filters[$col]) && $filters[$col] !== '') {
                $q->where($col, $filters[$col]);
            }
        }

        if ($search = trim((string) $request->input('q', ''))) {
            $q->where(function ($inner) use ($search) {
                $inner->where('customer_name', 'like', "%{$search}%")
                    ->orWhere('customer_num', 'like', "%{$search}%")
                    ->orWhere('phone_number', 'like', "%{$search}%");
            });
        }

        $perPage = min((int) ($filters['per_page'] ?? 20), 200);
        $summaryRaw = DB::query()
            ->fromSub(clone $q, 'sales_by_customer_filtered')
            ->selectRaw('COUNT(*) as customer_count')
            ->selectRaw('COALESCE(SUM(total_orders), 0) as total_orders')
            ->selectRaw('COALESCE(SUM(total_purchased), 0) as total_purchased')
            ->selectRaw('COALESCE(SUM(total_outstanding), 0) as total_outstanding')
            ->selectRaw('COALESCE(SUM(ar_balance), 0) as ar_balance')
            ->first();

        $paginator = $q->orderByDesc('total_purchased')->paginate($perPage);

        return response()->json(array_merge($paginator->toArray(), [
            'summary' => [
                'customer_count' => (int) ($summaryRaw->customer_count ?? 0),
                'row_count' => (int) ($summaryRaw->customer_count ?? 0),
                'total_orders' => (int) ($summaryRaw->total_orders ?? 0),
                'total_purchased' => round((float) ($summaryRaw->total_purchased ?? 0), 2),
                'total_outstanding' => round((float) ($summaryRaw->total_outstanding ?? 0), 2),
                'ar_balance' => round((float) ($summaryRaw->ar_balance ?? 0), 2),
            ],
        ]));
    }

    /**
     * Period Sales by Customer — order totals / unpaid for placed dates in range.
     *
     * @param  array<string, mixed>  $filters
     */
    protected function salesByCustomerForPeriod(
        Request $request,
        array $filters,
        int $orgId,
        string $fromDate,
        string $toDate,
    ) {
        $legacy = CentrixSalesScope::legacyExcludeSql('s');
        $statuses = CentrixSalesScope::reportPipelineStatuses();
        $saleDate = CentrixSalesScope::reportSaleDateSql('s');
        $unpaidSql = SalePaymentStatus::isUnpaidSql('s.');
        $outstandingSql = 'GREATEST(COALESCE(s.order_total, 0) - COALESCE(s.amount_paid, 0), 0)';

        $q = DB::table('sales as s')
            ->leftJoin('customers as c', function ($join) {
                $join->on('c.customer_num', '=', 's.customer_num')
                    ->on('c.organization_id', '=', 's.organization_id')
                    ->whereNull('c.deleted_at');
            })
            ->leftJoin('routes as r', 'r.id', '=', 'c.route_id')
            ->where('s.organization_id', $orgId)
            ->whereIn('s.status', $statuses)
            ->where('s.archived', 0)
            ->whereRaw($legacy)
            ->whereRaw("{$saleDate} >= ?", [$fromDate])
            ->whereRaw("{$saleDate} <= ?", [$toDate]);

        $access = app(UserAccessService::class);
        $branchId = $access->branchId($request->user());
        if ($branchId !== null) {
            $q->where('s.branch_id', $branchId);
        }

        if (isset($filters['customer_num']) && $filters['customer_num'] !== '') {
            $q->where('s.customer_num', $filters['customer_num']);
        }
        if (isset($filters['route_name']) && $filters['route_name'] !== '') {
            $q->where('r.route_name', $filters['route_name']);
        }
        if ((int) ($filters['cashier_id'] ?? 0) > 0) {
            $q->where('s.cashier_id', (int) $filters['cashier_id']);
        }
        if ($search = trim((string) $request->input('q', ''))) {
            $q->where(function ($inner) use ($search) {
                $inner->where('c.customer_name', 'like', "%{$search}%")
                    ->orWhere('s.customer_num', 'like', "%{$search}%")
                    ->orWhere('c.phone_number', 'like', "%{$search}%")
                    ->orWhere('s.customer_name_override', 'like', "%{$search}%");
            });
        }

        $grouped = DB::query()
            ->fromSub(
                (clone $q)->selectRaw("
                    s.organization_id,
                    s.customer_num,
                    COALESCE(
                        NULLIF(TRIM(c.customer_name), ''),
                        NULLIF(TRIM(s.customer_name_override), ''),
                        CASE WHEN s.customer_num IS NULL THEN 'Walk-in' ELSE '—' END
                    ) AS customer_name,
                    c.phone_number,
                    r.route_name,
                    COUNT(DISTINCT s.id) AS total_orders,
                    COALESCE(SUM(s.order_total), 0) AS total_purchased,
                    COALESCE(SUM(CASE WHEN {$unpaidSql} THEN s.order_total ELSE 0 END), 0) AS unpaid_sales,
                    COALESCE(SUM({$outstandingSql}), 0) AS total_outstanding,
                    COALESCE(MAX(c.current_balance), 0) AS ar_balance
                ")
                    ->groupByRaw("
                        s.organization_id,
                        s.customer_num,
                        COALESCE(
                            NULLIF(TRIM(c.customer_name), ''),
                            NULLIF(TRIM(s.customer_name_override), ''),
                            CASE WHEN s.customer_num IS NULL THEN 'Walk-in' ELSE '—' END
                        ),
                        c.phone_number,
                        r.route_name
                    "),
                'sales_by_customer_period',
            );

        $perPage = min((int) ($filters['per_page'] ?? 20), 200);
        $summaryRaw = DB::query()
            ->fromSub(clone $grouped, 'sales_by_customer_period_summary')
            ->selectRaw('COUNT(*) as customer_count')
            ->selectRaw('COALESCE(SUM(total_orders), 0) as total_orders')
            ->selectRaw('COALESCE(SUM(total_purchased), 0) as total_purchased')
            ->selectRaw('COALESCE(SUM(unpaid_sales), 0) as unpaid_sales')
            ->selectRaw('COALESCE(SUM(total_outstanding), 0) as total_outstanding')
            ->selectRaw('COALESCE(SUM(ar_balance), 0) as ar_balance')
            ->first();

        $paginator = $grouped->orderByDesc('total_purchased')->paginate($perPage);

        return response()->json(array_merge($paginator->toArray(), [
            'summary' => [
                'customer_count' => (int) ($summaryRaw->customer_count ?? 0),
                'row_count' => (int) ($summaryRaw->customer_count ?? 0),
                'total_orders' => (int) ($summaryRaw->total_orders ?? 0),
                'total_purchased' => round((float) ($summaryRaw->total_purchased ?? 0), 2),
                'unpaid_sales' => round((float) ($summaryRaw->unpaid_sales ?? 0), 2),
                'total_outstanding' => round((float) ($summaryRaw->total_outstanding ?? 0), 2),
                'ar_balance' => round((float) ($summaryRaw->ar_balance ?? 0), 2),
            ],
        ]));
    }

    public function salesByChannel(Request $request)
    {
        $filters = $this->filters($request);

        return response()->json($this->reportFromViewOverall(
            'v_sales_by_channel',
            $filters,
            ['sale_date', 'branch_id', 'channel', 'payment_status'],
            ['organization_id', 'branch_id', 'branch_name', 'channel', 'payment_status'],
            ['order_count', 'gross_sales', 'collected', 'total_vat', 'net_sales', 'credit_sales'],
            [],
            fn ($q) => $q->orderByDesc('gross_sales')->orderBy('channel'),
        ));
    }

    public function dailySales(Request $request)
    {
        $filters = $this->scopeMobileReportCashier($request, $this->filters($request));
        $cashierScoped = (int) ($filters['cashier_id'] ?? 0) > 0;
        if (! $cashierScoped) {
            return response()->json($this->reportFromView('v_daily_sales', $filters, [
                'sale_day', 'branch_id', 'channel',
            ]));
        }

        return response()->json($this->reportFromViewOverall(
            'v_sales_by_cashier_daily',
            $filters,
            ['sale_day', 'branch_id', 'channel', 'cashier_id'],
            ['organization_id', 'sale_day', 'branch_id', 'branch_name', 'channel'],
            ['orders', 'gross', 'vat', 'net'],
            [],
            fn ($q) => $q->orderBy('sale_day')->orderBy('branch_name')->orderBy('channel'),
        ));
    }

    public function routeSales(Request $request)
    {
        return response()->json($this->reportFromView('v_route_loading_summary', $this->filters($request), [
            'loading_date', 'route_name', 'channel',
        ]));
    }

    public function dispatchTrips(Request $request)
    {
        return response()->json($this->reportFromView('v_dispatch_trips_summary', $this->filters($request), [
            'scheduled_date', 'branch_id', 'route_name', 'driver_name', 'status',
        ]));
    }

    public function tripCashSettlement(Request $request)
    {
        return response()->json($this->reportFromView('v_trip_cash_settlement', $this->filters($request), [
            'scheduled_date', 'branch_id', 'route_name', 'driver_name', 'status',
        ]));
    }

    public function podCompliance(Request $request)
    {
        return response()->json($this->reportFromView('v_pod_compliance', $this->filters($request), [
            'capture_date', 'branch_id', 'route_name', 'driver_name',
        ]));
    }

    public function driverDeliveries(Request $request)
    {
        return response()->json($this->reportFromView('v_driver_deliveries', $this->filters($request), [
            'delivery_date', 'branch_id', 'driver_name', 'route_name',
        ]));
    }

    public function vehicleTripLoads(Request $request)
    {
        return response()->json(app(TripLoadReportService::class)->paginate($request, 'vehicle'));
    }

    public function driverTripLoads(Request $request)
    {
        return response()->json(app(TripLoadReportService::class)->paginate($request, 'driver'));
    }

    public function salesPipeline(Request $request)
    {
        return response()->json($this->reportFromView('v_sales_pipeline', $this->filters($request), [
            'order_date', 'branch_id', 'channel', 'status', 'payment_status',
        ]));
    }

    public function vatCollected(Request $request)
    {
        return response()->json($this->reportFromView('v_vat_collected', $this->filters($request), [
            'sale_date', 'branch_id', 'channel',
        ]));
    }

    public function categorySales(Request $request)
    {
        $filters = $this->scopeMobileReportCashier($request, $this->filters($request));
        $cashierScoped = (int) ($filters['cashier_id'] ?? 0) > 0;
        $view = $cashierScoped ? 'v_sales_by_cashier_category' : 'v_category_sales';

        return response()->json($this->reportFromViewOverall(
            $view,
            $filters,
            array_merge(
                ['sale_date', 'branch_id', 'category_id', 'sub_category_id', 'product_code'],
                $cashierScoped ? ['cashier_id'] : [],
            ),
            [
                'organization_id', 'branch_id', 'category_id', 'category_name',
                'sub_category_id', 'subcategory_name', 'product_code', 'product_name',
            ],
            ['qty_sold', 'revenue', 'vat', 'discounts'],
            $this->salesLineUomMaxColumns(),
            fn ($q) => $q->orderBy('category_name')->orderBy('subcategory_name')->orderBy('product_name'),
        ));
    }

    public function discountSummary(Request $request)
    {
        return response()->json($this->reportFromView('v_discount_summary', $this->filters($request), [
            'sale_date', 'branch_id', 'channel',
        ]));
    }

    public function paymentCollection(Request $request)
    {
        return response()->json($this->reportFromView('v_payment_collection', $this->filters($request), [
            'payment_date', 'branch_id', 'channel', 'method_code',
        ]));
    }

    /**
     * Order-level paid tenders: Cash alone, M-Pesa alone, Equity/KCB alone, Mixed, …
     * with optional cashier / till-session filters for session follow-up.
     */
    public function paymentsBreakdown(Request $request)
    {
        $access = app(UserAccessService::class);
        $orgId = $access->organizationId($request->user(), $request);
        abort_unless($orgId, 403, 'Your account is not linked to an organization.');

        $filters = $this->filters($request);
        $branchId = ! empty($filters['branch_id']) ? (int) $filters['branch_id'] : null;

        return response()->json(
            app(PaymentsBreakdownService::class)->build(
                $request,
                (int) $orgId,
                $branchId,
            ),
        );
    }

    /**
     * Hotel F&B check payments by tender — same shape as retail payments breakdown.
     */
    public function hospitalityPaymentsBreakdown(Request $request)
    {
        $access = app(UserAccessService::class);
        $orgId = $access->organizationId($request->user(), $request);
        abort_unless($orgId, 403, 'Your account is not linked to an organization.');

        $filters = $this->filters($request);
        $branchId = ! empty($filters['branch_id']) ? (int) $filters['branch_id'] : null;

        return response()->json(
            app(HospitalityPaymentsBreakdownService::class)->build(
                $request,
                (int) $orgId,
                $branchId,
            ),
        );
    }

    /** Hotel POS end-of-day dashboard — same payload shape as retail eod-report. */
    public function hospitalityEodReport(Request $request)
    {
        $access = app(UserAccessService::class);
        $orgId = $access->organizationId($request->user(), $request);
        abort_unless($orgId, 403, 'Your account is not linked to an organization.');

        $filters = $this->filters($request);
        $branchId = ! empty($filters['branch_id']) ? (int) $filters['branch_id'] : null;
        if (! $branchId && $request->user() && ! $access->isOrgWide($request->user())) {
            $branchId = $access->branchId($request->user());
        }

        return response()->json(
            app(HospitalityEodReportService::class)->build(
                $request,
                (int) $orgId,
                $branchId,
            ),
        );
    }

    public function creditOutstanding(Request $request)
    {
        $this->assertShopDebtorsEnabled($request);

        return response()->json($this->reportFromView('v_credit_outstanding', $this->filters($request), [
            'branch_id', 'channel', 'customer_num', 'status', 'payment_status',
        ]));
    }

    public function stockOnHand(Request $request)
    {
        $orgId = app(UserAccessService::class)->organizationId($request->user(), $request);
        if (! $orgId) {
            return response()->json(['data' => [], 'total' => 0]);
        }

        $report = app(StockOnHandReportService::class)->paginate(
            $request,
            $orgId,
            $this->authorizedStockBranchId($request),
            $request->user(),
        );
        if (! $this->canViewProductCost($request)) {
            $report['data'] = array_map(fn (array $row) => $this->hideCostFields($row), $report['data'] ?? []);
            if (is_array($report['summary'] ?? null)) {
                $report['summary'] = $this->hideCostFields($report['summary']);
            }
        }

        return response()->json($report);
    }

    public function lowStock(Request $request)
    {
        $orgId = app(UserAccessService::class)->organizationId($request->user(), $request);
        if (! $orgId) {
            return response()->json(['data' => [], 'total' => 0]);
        }

        $user = $request->user();
        $repStock = app(\App\Services\Inventory\SalesRepStockAllocationService::class);
        $branchId = $this->authorizedStockBranchId($request);
        if ($user && $repStock->enabledFor($user) && ! $repStock->isOrganizationAdmin($user)) {
            return response()->json($repStock->lowStockReport($user, $request, $orgId, $branchId));
        }

        return response()->json(
            app(LowStockReportService::class)->paginate($request, $orgId, $branchId),
        );
    }

    public function stockMovement(Request $request)
    {
        $q = InventoryTransaction::query();
        $access = app(UserAccessService::class);
        $orgId = $access->organizationId($request->user(), $request);
        if ($orgId) {
            $this->scopeOrganizationBranches($q, $orgId);
        }
        $limitedBranch = $access->branchId($request->user());
        if ($limitedBranch !== null) {
            $q->where('branch_id', $limitedBranch);
        } elseif ($request->filled('branch_id')) {
            $access->assertBranchInOrganization($request->user(), (int) $request->input('branch_id'), $request);
            $q->where('branch_id', $request->input('branch_id'));
        }
        foreach (['product_code', 'transaction_type', 'stock_location'] as $col) {
            if ($request->filled($col)) {
                $q->where($col, $request->input($col));
            }
        }
        if ($request->filled('from_date')) {
            $q->whereDate('created_at', '>=', $request->input('from_date'));
        }
        if ($request->filled('to_date')) {
            $q->whereDate('created_at', '<=', $request->input('to_date'));
        }

        if ($search = trim((string) $request->input('q', ''))) {
            $q->where(function ($inner) use ($search) {
                $inner->where('product_code', 'like', "%{$search}%")
                    ->orWhereHas('product', fn ($product) => $product->where('product_name', 'like', "%{$search}%"));
            });
        }

        $summaryRaw = (clone $q)
            ->reorder()
            ->selectRaw('COUNT(*) as row_count')
            ->selectRaw('COUNT(DISTINCT product_code) as product_count')
            ->first();

        $paginator = $q->with(['product:product_code,product_name,unit_id,style_code,size_label', 'product.unit'])
            ->orderByDesc('id')
            ->paginate(min((int) $request->input('per_page', 50), 200))
            ->through(function ($transaction) {
                $payload = $transaction->toArray();
                $payload['product_name'] = $transaction->product?->product_name;
                $payload['style_code'] = $transaction->product?->style_code;
                $payload['size_label'] = $transaction->product?->size_label;
                $unit = $transaction->product?->unit;
                if ($unit) {
                    $payload['uom_name'] = $unit->full_name;
                    $payload['conversion_factor'] = $unit->conversion_factor;
                    $payload['small_packaging_label'] = $unit->small_packaging_label;
                    $payload['middle_packaging_label'] = $unit->middle_packaging_label;
                    $payload['middle_factor'] = $unit->middle_factor;
                    $payload['uom_type'] = $unit->uom_type;
                }

                return $payload;
            });

        return response()->json(array_merge($paginator->toArray(), [
            'summary' => [
                'row_count' => (int) ($summaryRaw->row_count ?? 0),
                'product_count' => (int) ($summaryRaw->product_count ?? 0),
            ],
        ]));
    }

    public function stockChain(Request $request)
    {
        $orgId = app(UserAccessService::class)->organizationId($request->user(), $request);
        if (! $orgId) {
            return response()->json([
                'data' => [],
                'total' => 0,
                'per_page' => min(max((int) $request->input('per_page', 20), 1), 200),
                'current_page' => max((int) $request->input('page', 1), 1),
                'last_page' => 1,
            ]);
        }

        return response()->json(
            app(StockChainReportService::class)->paginate($request, $orgId, $this->authorizedStockBranchId($request)),
        );
    }

    public function stockValuation(Request $request)
    {
        $orgId = app(UserAccessService::class)->organizationId($request->user(), $request);
        if (! $orgId) {
            return response()->json([
                'data' => [],
                'total' => 0,
                'per_page' => (int) $request->input('per_page', 25),
                'current_page' => 1,
                'last_page' => 1,
                'summary' => ['row_count' => 0, 'cost_value' => 0.0, 'stock_value' => 0.0],
            ]);
        }

        $report = app(StockValuationReportService::class)->paginate(
            $request,
            $orgId,
            $this->authorizedStockBranchId($request),
        );
        if (! $this->canViewProductCost($request)) {
            $report['data'] = array_map(fn (array $row) => $this->hideCostFields($row), $report['data'] ?? []);
            if (is_array($report['summary'] ?? null)) {
                $report['summary'] = $this->hideCostFields($report['summary']);
            }
        }

        return response()->json($report);
    }

    public function inventoryValuationSummary(Request $request)
    {
        $data = $request->validate([
            'branch_id' => 'nullable|integer',
        ]);

        $access = app(UserAccessService::class);
        $orgId = $access->organizationId($request->user(), $request);
        if (! $orgId) {
            return response()->json([
                'shop_value' => 0,
                'store_value' => 0,
                'value' => 0,
                'shop_cost_value' => 0,
                'store_cost_value' => 0,
                'cost_value' => 0,
                'branch_id' => null,
                'skus_in_stock' => 0,
                'skus_low' => 0,
                'skus_out' => 0,
                'total_available_units' => 0,
            ]);
        }

        $branchId = $this->resolveReportBranchId($request, $data['branch_id'] ?? null);
        if ($branchId !== null) {
            $access->assertBranchInOrganization($request->user(), $branchId, $request);
        }

        $summary = app(StockValuationService::class)->summarizeCached($orgId, $branchId);
        if (! $this->canViewProductCost($request)) {
            $summary = $this->hideCostFields($summary);
        }

        return response()->json($summary);
    }

    public function stockReservations(Request $request)
    {
        return response()->json($this->reportFromView('v_stock_reservations_active', $this->filters($request), [
            'branch_id', 'product_code', 'stock_location',
        ]));
    }

    public function stockReceipts(Request $request)
    {
        return response()->json($this->reportFromView('v_stock_receipts_detail', $this->filters($request), [
            'receipt_date', 'branch_id', 'product_code', 'stock_location',
        ]));
    }

    public function stockTransfers(Request $request)
    {
        return response()->json($this->reportFromView('v_stock_transfers', $this->filters($request), [
            'transfer_date', 'branch_id', 'product_code', 'from_location', 'to_location',
        ]));
    }

    public function branchStockTransfers(Request $request)
    {
        if (! $this->organizationHasMultipleBranches($request)) {
            return response()->json([
                'data' => [],
                'current_page' => 1,
                'last_page' => 1,
                'per_page' => (int) ($request->input('per_page', 20)),
                'total' => 0,
                'message' => 'Inter-branch transfer reports are available when the organization has more than one branch.',
            ]);
        }

        $filters = $this->filters($request);

        // Transfers touch two branches; a branch-limited user may see rows where
        // either side is their branch.
        $access = app(UserAccessService::class);
        $limitedBranch = $access->branchId($request->user());
        $options = $limitedBranch !== null
            ? ['apply' => fn ($query) => $query->where(function ($inner) use ($limitedBranch) {
                $inner->where('from_branch_id', $limitedBranch)
                    ->orWhere('to_branch_id', $limitedBranch);
            })]
            : [];

        return response()->json($this->reportFromView('v_branch_stock_transfers', $filters, [
            'transfer_date', 'from_branch_id', 'to_branch_id', 'product_code', 'from_location', 'to_location',
        ], null, $options));
    }

    public function openLpo(Request $request)
    {
        $paginator = $this->reportFromView(
            'v_open_lpo_lines',
            $this->filters($request),
            ['lpo_no', 'supplier_id', 'product_code', 'lpo_status_code'],
            function ($query) {
                $query->orderByDesc('lpo_no')
                    ->orderBy('product_name');
            },
        );

        return response()->json($this->attachLpoDisplayFields($paginator));
    }

    public function profitLoss(Request $request)
    {
        $filters = $this->filters($request);
        $from = ! empty($filters['from_date']) ? (string) $filters['from_date'] : null;
        $to = ! empty($filters['to_date']) ? (string) $filters['to_date'] : null;
        $branchId = isset($filters['branch_id']) && $filters['branch_id'] !== ''
            ? (int) $filters['branch_id']
            : null;
        $orgId = app(UserAccessService::class)->organizationId($request->user(), $request);
        $metricStatuses = app(OrderWorkflowService::class)->metricSaleStatuses();

        // Date-bounded aggregates — avoid v_profit_loss_summary, which materializes
        // all-time sales/receipts/expenses before the period filter can apply.
        $salesQuery = CentrixSalesScope::excludeLegacyMaterialized(
            DB::table('sales')
                ->whereIn('status', $metricStatuses)
                ->where('archived', 0),
        );
        $this->applySalesTenantScope($salesQuery, $orgId, $branchId);
        EffectiveSaleDate::applyFromToDateFilter($salesQuery, $from, $to);

        $sales = $salesQuery
            ->selectRaw('COALESCE(SUM(order_total), 0) as gross_revenue, COALESCE(SUM(total_vat), 0) as vat_collected')
            ->first();

        $grossRevenue = (float) ($sales->gross_revenue ?? 0);
        $vatCollected = (float) ($sales->vat_collected ?? 0);
        $netRevenue = $grossRevenue - $vatCollected;

        $cogsQuery = DB::table('sale_items as si')
            ->join('sales as cs', 'cs.id', '=', 'si.sale_id')
            ->join('products as p', function ($join) {
                $join->on('p.product_code', '=', 'si.product_code')
                    ->on('p.organization_id', '=', 'cs.organization_id');
            })
            ->leftJoin('uoms as uom', 'uom.id', '=', 'p.unit_id')
            ->whereIn('cs.status', $metricStatuses)
            ->where('cs.archived', 0);
        CentrixSalesScope::excludeLegacyMaterialized($cogsQuery, 'cs');
        $this->applySalesTenantScope($cogsQuery, $orgId, $branchId, 'cs');
        EffectiveSaleDate::applyFromToDateFilter($cogsQuery, $from, $to, 'cs');
        // Same effective unit cost as inventory valuation (last cost, else latest receipt).
        if ($orgId) {
            app(StockValuationService::class)
                ->joinLatestReceiptCosts($cogsQuery, (int) $orgId, 'p', 'cs', 'lrc');
        }
        $cogs = (float) $cogsQuery
            ->selectRaw(
                'COALESCE(SUM('.$this->soldLineCogsSumSql($orgId ? 'lrc' : null).'), 0) as total_cost',
            )
            ->value('total_cost');

        $expenseQuery = DB::table('expenses')->whereNull('deleted_at');
        $this->applyBranchTenantScope($expenseQuery, $orgId, $branchId);
        if ($orgId && SchemaProbe::hasColumn('expenses', 'organization_id')) {
            $expenseQuery->where('organization_id', $orgId);
        }
        if ($from) {
            $expenseQuery->whereDate('expense_date', '>=', $from);
        }
        if ($to) {
            $expenseQuery->whereDate('expense_date', '<=', $to);
        }
        $totalExpenses = (float) $expenseQuery->sum('expense_amount');

        // (qty × unit_price) − (qty × cost_price) ≈ gross sales − COGS (same price basis).
        $grossProfit = $grossRevenue - $cogs;
        $netProfit = $grossProfit - $totalExpenses;

        $row = [
            'period' => $from,
            'period_end' => $to,
            'branch_id' => $branchId,
            'branch_name' => null,
            'gross_revenue' => round($grossRevenue, 2),
            'vat_collected' => round($vatCollected, 2),
            'net_revenue' => round($netRevenue, 2),
            'cogs' => round($cogs, 2),
            'gross_profit' => round($grossProfit, 2),
            'total_expenses' => round($totalExpenses, 2),
            'net_profit' => round($netProfit, 2),
        ];

        return response()->json([
            'data' => [$row],
            'current_page' => 1,
            'last_page' => 1,
            'per_page' => 1,
            'total' => 1,
            'from' => 1,
            'to' => 1,
        ]);
    }

    public function profitLossByProduct(Request $request)
    {
        $filters = $this->filters($request);
        $from = ! empty($filters['from_date']) ? (string) $filters['from_date'] : null;
        $to = ! empty($filters['to_date']) ? (string) $filters['to_date'] : null;
        $branchId = isset($filters['branch_id']) && $filters['branch_id'] !== ''
            ? (int) $filters['branch_id']
            : null;
        $orgId = app(UserAccessService::class)->organizationId($request->user(), $request);
        $metricStatuses = app(OrderWorkflowService::class)->metricSaleStatuses();

        $query = DB::table('sale_items as si')
            ->join('sales as cs', 'cs.id', '=', 'si.sale_id')
            ->join(DB::raw(CentrixSalesScope::saleLineTotalsSubquerySql().' as ls'), 'ls.sale_id', '=', 'si.sale_id')
            ->leftJoin('products as p', function ($join) {
                $join->on('p.product_code', '=', 'si.product_code')
                    ->on('p.organization_id', '=', 'cs.organization_id');
            })
            ->leftJoin('uoms as uom', 'uom.id', '=', 'p.unit_id')
            ->whereIn('cs.status', $metricStatuses)
            ->where('cs.archived', 0);

        CentrixSalesScope::excludeLegacyMaterialized($query, 'cs');
        $this->applySalesTenantScope($query, $orgId, $branchId, 'cs');
        EffectiveSaleDate::applyFromToDateFilter($query, $from, $to, 'cs');
        if ($orgId) {
            app(StockValuationService::class)
                ->joinLatestReceiptCosts($query, (int) $orgId, 'p', 'cs', 'lrc');
        }

        if (! empty($filters['product_code'])) {
            $query->where('si.product_code', $filters['product_code']);
        }

        if (! empty($filters['channel'])) {
            $query->where('cs.channel', $filters['channel']);
        }

        if ($search = trim((string) $request->input('q', ''))) {
            $query->where(function ($inner) use ($search) {
                $inner->where('p.product_name', 'like', "%{$search}%")
                    ->orWhere('si.product_code', 'like', "%{$search}%");
            });
        }

        $allocGross = CentrixSalesScope::allocatedLineGrossSql('si', 'cs', 'ls');
        $allocVat = CentrixSalesScope::allocatedLineVatSql('si', 'cs', 'ls');
        $cogsExpr = $this->soldLineCogsSumSql($orgId ? 'lrc' : null);
        $summaryRaw = (clone $query)->selectRaw("
                COUNT(DISTINCT si.product_code) as product_count,
                SUM({$allocGross}) AS gross_revenue,
                SUM({$allocVat}) AS total_vat,
                SUM({$cogsExpr}) AS cogs
            ")
            ->first();
        $summaryGrossRevenue = (float) ($summaryRaw->gross_revenue ?? 0);
        $summaryTotalVat = (float) ($summaryRaw->total_vat ?? 0);
        $summaryNetRevenue = $summaryGrossRevenue - $summaryTotalVat;
        $summaryCogs = (float) ($summaryRaw->cogs ?? 0);
        $summaryGrossProfit = $summaryGrossRevenue - $summaryCogs;
        $summary = [
            'product_count' => (int) ($summaryRaw->product_count ?? 0),
            'gross_revenue' => round($summaryGrossRevenue, 2),
            'net_revenue' => round($summaryNetRevenue, 2),
            'total_vat' => round($summaryTotalVat, 2),
            'cogs' => round($summaryCogs, 2),
            'gross_profit' => round($summaryGrossProfit, 2),
            'gross_margin_percent' => $summaryGrossRevenue > 0
                ? round(($summaryGrossProfit / $summaryGrossRevenue) * 100, 1)
                : null,
        ];

        $query
            ->groupBy(
                'si.product_code',
                DB::raw('COALESCE(p.product_name, si.product_code)'),
                'p.style_code',
                'p.size_label',
            )
            ->selectRaw("
                si.product_code,
                COALESCE(p.product_name, si.product_code) AS product_name,
                p.style_code,
                p.size_label,
                SUM(si.quantity) AS qty_sold,
                MAX(uom.full_name) AS uom_name,
                MAX(uom.conversion_factor) AS conversion_factor,
                MAX(uom.small_packaging_label) AS small_packaging_label,
                MAX(uom.middle_packaging_label) AS middle_packaging_label,
                MAX(uom.middle_factor) AS middle_factor,
                MAX(uom.uom_type) AS uom_type,
                MAX(uom.uses_small_packaging) AS uses_small_packaging,
                SUM({$allocGross}) AS gross_revenue,
                SUM({$allocVat}) AS total_vat,
                SUM({$cogsExpr}) AS cogs
            ")
            ->orderByDesc(DB::raw("SUM({$allocGross}) - SUM({$allocVat})"));

        $paginator = $query->paginate(min((int) ($filters['per_page'] ?? 20), 200));

        $qtyDisplay = app(StockUomDisplayService::class);
        $paginator->getCollection()->transform(function ($row) use ($qtyDisplay) {
            $grossRevenue = (float) ($row->gross_revenue ?? 0);
            $totalVat = (float) ($row->total_vat ?? 0);
            $netRevenue = $grossRevenue - $totalVat;
            $cogs = (float) ($row->cogs ?? 0);
            // (qty × unit_price) − (qty × cost_price) using line amount (selling) vs COGS.
            $grossProfit = $grossRevenue - $cogs;

            $baseQty = (float) ($row->qty_sold ?? 0);
            $factor = StockCostCalculation::normalizedConversionFactor($row->conversion_factor ?? 1);
            $uom = new Uom([
                'full_name' => $row->uom_name,
                'conversion_factor' => $factor,
                'small_packaging_label' => $row->small_packaging_label,
                'middle_packaging_label' => $row->middle_packaging_label,
                'middle_factor' => $row->middle_factor,
                'uom_type' => $row->uom_type,
                'uses_small_packaging' => (bool) ($row->uses_small_packaging ?? true),
            ]);

            // Keep qty_sold in base units for shared inventory formatters; expose pack label too.
            $row->qty_sold = round($baseQty, 4);
            $row->qty_sold_packages = round(StockCostCalculation::convertedQuantity($baseQty, $factor), 4);
            $row->qty_sold_label = $qtyDisplay->formatMixedStockDisplay($baseQty, $uom)['text'];
            $row->gross_revenue = round($grossRevenue, 2);
            $row->total_vat = round($totalVat, 2);
            $row->net_revenue = round($netRevenue, 2);
            $row->cogs = round($cogs, 2);
            $row->gross_profit = round($grossProfit, 2);
            $row->gross_margin_percent = $grossRevenue > 0
                ? round(($grossProfit / $grossRevenue) * 100, 1)
                : null;

            return $row;
        });

        return response()->json(array_merge($paginator->toArray(), [
            'summary' => $summary,
        ]));
    }

    public function eodCashier(Request $request)
    {
        return response()->json($this->reportFromView('v_eod_cashier_summary', $this->scopeMobileReportCashier($request, $this->filters($request)), [
            'sale_date', 'branch_id', 'cashier_id',
        ]));
    }

    /** Full end-of-day dashboard payload for a branch and date or month. */
    public function eodReport(Request $request)
    {
        $data = $request->validate([
            'sale_date' => 'nullable|date',
            'sale_month' => 'nullable|date_format:Y-m',
            'from_date' => 'nullable|date',
            'to_date' => 'nullable|required_with:from_date|date|after_or_equal:from_date',
            'branch_id' => 'nullable|integer',
            'cashier_id' => 'nullable|integer',
            'float_session_id' => 'nullable|integer',
        ]);
        if (empty($data['sale_date']) && empty($data['sale_month']) && empty($data['from_date'])) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'sale_date' => 'A sale date, month, or date range is required.',
            ]);
        }

        $access = app(UserAccessService::class);
        $orgId = $access->organizationId($request->user(), $request);

        // Branch-limited users may only request their own branch (403 otherwise);
        // for org-wide users an explicit branch must belong to their organization.
        // Branch ids are globally unique across orgs, so skipping this let a user
        // read another tenant's EOD by passing that branch's id.
        $requestedBranchId = isset($data['branch_id']) ? (int) $data['branch_id'] : null;
        $branchId = $this->resolveReportBranchId($request, $requestedBranchId);
        if ($branchId !== null && $request->user()) {
            $access->assertBranchInOrganization($request->user(), $branchId, $request);
        }

        $cashierId = isset($data['cashier_id']) ? (int) $data['cashier_id'] : null;
        if ($cashierId <= 0) {
            $cashierId = null;
        }
        $user = $request->user();
        if ($this->isMobileRequest($request) && ! $this->canViewOtherCashiers($user)) {
            $cashierId = (int) $user->id;
        }
        $floatSessionId = isset($data['float_session_id']) ? (int) $data['float_session_id'] : null;
        if ($floatSessionId <= 0) {
            $floatSessionId = null;
        }

        $isMonthly = ! empty($data['sale_month']);
        $isRange = ! empty($data['from_date']);
        if ($isRange) {
            $periodStart = Carbon::parse($data['from_date'])->startOfDay();
            $periodEnd = Carbon::parse($data['to_date'])->endOfDay();
            $date = $periodStart->toDateString();
        } elseif ($isMonthly) {
            $periodStart = Carbon::parse($data['sale_month'].'-01')->startOfDay();
            $periodEnd = $periodStart->copy()->endOfMonth()->endOfDay();
            $date = $periodStart->toDateString();
        } else {
            $periodStart = Carbon::parse($data['sale_date'])->startOfDay();
            $periodEnd = $periodStart->copy()->endOfDay();
            $date = $data['sale_date'];
        }

        $periodStartDate = $periodStart->toDateString();
        $periodEndDate = $periodEnd->toDateString();

        $metricStatuses = app(OrderWorkflowService::class)->metricSaleStatuses();
        $tillMetrics = app(TillReportMetrics::class);
        $salesBase = CentrixSalesScope::excludeLegacyMaterialized(
            DB::table('sales')
                ->whereIn('status', $metricStatuses)
                ->where('archived', 0),
        );
        // ORDTTL for till maths: exclude credit invoices (their collections are paid_debtors / DBTTL).
        $tillMetrics->applyOrdTtlSalesFilter($salesBase);
        $this->applySalesTenantScope($salesBase, $orgId, $branchId);
        EffectiveSaleDate::applyFromToDateFilter($salesBase, $periodStartDate, $periodEndDate);
        if ($cashierId) {
            $salesBase->where('cashier_id', $cashierId);
        }
        if ($floatSessionId) {
            $salesBase->where('float_session_id', $floatSessionId);
        }

        // Credit outstanding for debtor panel (all metric sales, including unpaid credit).
        $creditSalesBase = CentrixSalesScope::excludeLegacyMaterialized(
            DB::table('sales')
                ->whereIn('status', $metricStatuses)
                ->where('archived', 0),
        );
        $this->applySalesTenantScope($creditSalesBase, $orgId, $branchId);
        EffectiveSaleDate::applyFromToDateFilter($creditSalesBase, $periodStartDate, $periodEndDate);
        if ($cashierId) {
            $creditSalesBase->where('cashier_id', $cashierId);
        }
        if ($floatSessionId) {
            $creditSalesBase->where('float_session_id', $floatSessionId);
        }
        $creditSales = (float) ((clone $creditSalesBase)->selectRaw(
            $tillMetrics->creditOutstandingSql().' as credit_outstanding',
        )->first()->credit_outstanding ?? 0);

        $agg = (clone $salesBase)->selectRaw('
            COUNT(*) as transactions,
            '.CentrixSalesScope::metricCustomerCountSql('sales').' as customers,
            COALESCE(SUM(order_total), 0) as gross_sales,
            COALESCE(SUM(total_vat), 0) as total_vat,
            COALESCE(SUM(order_discount), 0) as order_discounts,
            COALESCE(SUM(cash), 0) as cash_collected,
            COALESCE(SUM(mpesa_amount), 0) as mpesa_collected,
            COALESCE(SUM(equity_amount), 0) as equity_collected,
            COALESCE(SUM(kcb_amount), 0) as kcb_collected,
            MIN(COALESCE(completed_at, created_at)) as first_sale_at,
            MAX(COALESCE(completed_at, created_at)) as last_sale_at
        ')->first();

        // One sale_items scan for line discounts + items sold (was two full joins).
        $lineAggQuery = CentrixSalesScope::excludeLegacyMaterialized(
            DB::table('sale_items as si')
                ->join('sales as s', 'si.sale_id', '=', 's.id')
                ->whereIn('s.status', $metricStatuses)
                ->where('s.archived', 0)
                ->when($cashierId, fn ($q) => $q->where('s.cashier_id', $cashierId))
                ->when($floatSessionId, fn ($q) => $q->where('s.float_session_id', $floatSessionId)),
            's',
        );
        $tillMetrics->applyCollectedSalesFilter($lineAggQuery, 's');
        $this->applySalesTenantScope($lineAggQuery, $orgId, $branchId, 's');
        EffectiveSaleDate::applyFromToDateFilter($lineAggQuery, $periodStartDate, $periodEndDate, 's');
        $lineAgg = $lineAggQuery->selectRaw('
            COALESCE(SUM(si.discount_given), 0) as line_discounts,
            COALESCE(SUM(si.quantity), 0) as items_sold
        ')->first();
        $lineDiscounts = (float) ($lineAgg->line_discounts ?? 0);
        $itemsSold = (float) ($lineAgg->items_sold ?? 0);

        $cogsQuery = CentrixSalesScope::excludeLegacyMaterialized(
            DB::table('sale_items as si')
                ->join('sales as s', 'si.sale_id', '=', 's.id')
                ->join('products as p', function ($join) {
                    $join->on('p.product_code', '=', 'si.product_code')
                        ->on('p.organization_id', '=', 's.organization_id');
                })
                ->join('uoms as uom', 'uom.id', '=', 'p.unit_id')
                ->whereIn('s.status', $metricStatuses)
                ->where('s.archived', 0)
                ->when($cashierId, fn ($q) => $q->where('s.cashier_id', $cashierId))
                ->when($floatSessionId, fn ($q) => $q->where('s.float_session_id', $floatSessionId)),
            's',
        );
        $this->applySalesTenantScope($cogsQuery, $orgId, $branchId, 's');
        EffectiveSaleDate::applyFromToDateFilter($cogsQuery, $periodStartDate, $periodEndDate, 's');
        $cogsExpression = $this->soldLineCogsSumSql();
        $cogs = (float) (clone $cogsQuery)->selectRaw("COALESCE(SUM({$cogsExpression}), 0) as cogs")->value('cogs');

        // Subquery instead of plucking every sale id into PHP (was O(n) memory + two whereIn scans).
        $saleIdSub = (clone $salesBase)->select('id');
        $refunds = (float) DB::table('returns')->whereIn('sale_id', $saleIdSub)->sum('amount');

        $voidedQuery = DB::table('sales')
            ->where('status', 'cancelled');
        $this->applySalesTenantScope($voidedQuery, $orgId, $branchId);
        $voidedQuery->when($cashierId, fn ($q) => $q->where('cashier_id', $cashierId));
        if ($isMonthly || $isRange) {
            $voidedQuery->whereBetween('cancelled_at', [$periodStart, $periodEnd]);
        } else {
            $voidedQuery->whereDate('cancelled_at', $date);
        }
        $voided = $voidedQuery->count();

        $gross = (float) ($agg->gross_sales ?? 0);
        $headerVat = round((float) ($agg->total_vat ?? 0), 2);
        $lineVat = round((float) DB::table('sale_items')
            ->whereIn('sale_id', (clone $salesBase)->select('id'))
            ->sum('product_vat'), 2);
        $totalVat = max($headerVat, $lineVat);
        $totalDiscounts = (float) ($agg->order_discounts ?? 0) + $lineDiscounts;
        // Gross / net sales = SUM(order_total). Top-ups and returns already revise
        // order_total on edit — keep returns as an informational figure only.
        $netSales = round($gross, 2);
        $grossProfit = round($netSales - $cogs, 2);
        $grossSalesExVat = max(0, round($gross - $totalVat, 2));
        $netSalesExVat = max(0, round($netSales - $totalVat, 2));

        $cash = (float) ($agg->cash_collected ?? 0);
        $mpesa = (float) ($agg->mpesa_collected ?? 0);
        $equity = (float) ($agg->equity_collected ?? 0);
        $kcb = (float) ($agg->kcb_collected ?? 0);
        $bank = $equity + $kcb;
        $spaDepositsApplied = 0.0;
        if (SchemaProbe::hasTable('spa_deposit_transactions')) {
            $spaDepositsAppliedQuery = DB::table('spa_deposit_transactions as sdt')
                ->join('sales as s', 's.id', '=', 'sdt.sale_id')
                ->where('sdt.transaction_type', 'applied')
                ->whereIn('s.status', $metricStatuses)
                ->where('s.archived', 0)
                ->when($cashierId, fn ($query) => $query->where('s.cashier_id', $cashierId))
                ->when($floatSessionId, fn ($query) => $query->where('s.float_session_id', $floatSessionId));
            $tillMetrics->applyOrdTtlSalesFilter($spaDepositsAppliedQuery, 's');
            $this->applySalesTenantScope($spaDepositsAppliedQuery, $orgId, $branchId, 's');
            EffectiveSaleDate::applyFromToDateFilter(
                $spaDepositsAppliedQuery,
                $periodStartDate,
                $periodEndDate,
                's',
            );
            $spaDepositsApplied = round((float) $spaDepositsAppliedQuery->sum('sdt.amount'), 2);
        }
        $spaDepositRows = collect();
        if (SchemaProbe::hasTable('spa_deposit_transactions')) {
            $spaDepositQuery = DB::table('spa_deposit_transactions as sdt')
                ->leftJoin('payment_methods as pm', 'pm.id', '=', 'sdt.payment_method_id')
                ->where('sdt.transaction_type', 'received')
                ->whereBetween('sdt.created_at', [$periodStart, $periodEnd])
                ->when($orgId, fn ($query) => $query->where('sdt.organization_id', $orgId))
                ->when($branchId, fn ($query) => $query->where('sdt.branch_id', $branchId))
                ->when($cashierId, fn ($query) => $query->where('sdt.created_by', $cashierId))
                ->when($floatSessionId, fn ($query) => $query->whereRaw('1 = 0'))
                ->selectRaw('sdt.payment_method_id, COALESCE(pm.method_name, "Other") as method, SUM(sdt.amount) as amount')
                ->groupBy('sdt.payment_method_id', 'pm.method_name')
                ->get();
            $spaDepositRows = $spaDepositQuery->map(fn ($row) => [
                'payment_method_id' => $row->payment_method_id ? (int) $row->payment_method_id : null,
                'method' => (string) $row->method,
                'amount' => round((float) $row->amount, 2),
            ])->values();
        }
        $spaDepositsReceived = round((float) $spaDepositRows->sum('amount'), 2);

        // sale_date is validated as |date (not a strict format), so a caller may pass a
        // value carrying a time or non-canonical form. Equality on the DATE column is only
        // row-identical to the previous whereDate() when the supplied value is already the
        // canonical Y-m-d string; otherwise fall back to whereDate() to preserve behaviour.
        $dailyDateIsCanonical = ! $isMonthly && $date === $periodStartDate;
        $applyDailyDate = function ($query) use ($isMonthly, $isRange, $dailyDateIsCanonical, $periodStartDate, $periodEndDate, $date): void {
            if ($isMonthly || $isRange) {
                $query->whereBetween('tfs.session_date', [$periodStartDate, $periodEndDate]);
            } elseif ($dailyDateIsCanonical) {
                // Equality keeps idx_session_date usable; DATE(session_date) forces a scan.
                $query->where('tfs.session_date', '=', $periodStartDate);
            } else {
                $query->whereDate('tfs.session_date', $date);
            }
        };

        $sessionQ = DB::table('till_float_sessions as tfs');
        $this->applyBranchTenantScope($sessionQ, $orgId, $branchId, 'tfs.branch_id');
        $applyDailyDate($sessionQ);
        if ($cashierId) {
            $sessionQ->where('tfs.cashier_id', $cashierId);
        }
        if ($floatSessionId) {
            $sessionQ->where('tfs.id', $floatSessionId);
        }
        $openingFloat = (float) (clone $sessionQ)->sum('working_amount');
        $sessionRows = (clone $sessionQ)->select(
            'tfs.id',
            'tfs.till_id',
            'tfs.cashier_id',
            'tfs.status',
            'tfs.session_date',
            'tfs.opened_at',
            'tfs.closed_at',
            'tfs.working_amount',
            'tfs.cash_movements',
            'tfs.float_breakdown',
        )->get()->all();
        // Builds a subquery selecting exactly the session ids the row-list query
        // (tillRowsQuery) can emit — scoped by branch/date/cashier but NOT by
        // $floatSessionId, because that query intentionally returns every session's maths
        // for the UI to filter. The per-session child aggregates below are left-joined on
        // tfs.id, so constraining them to this set returns identical join results while
        // letting the float_session_id index replace a table-wide GROUP BY scan. Using a
        // SQL subquery (not a PHP id list) keeps a single read-consistent query, so a
        // session created between reads cannot be emitted with zeroed child figures.
        $visibleSessionIdsSub = function () use ($orgId, $branchId, $cashierId, $applyDailyDate) {
            $sub = DB::table('till_float_sessions as tfs');
            $this->applyBranchTenantScope($sub, $orgId, $branchId, 'tfs.branch_id');
            $applyDailyDate($sub);
            if ($cashierId) {
                $sub->where('tfs.cashier_id', $cashierId);
            }

            return $sub->select('tfs.id');
        };

        $cashMovementTotals = $this->sumSessionCashMovements($sessionRows);
        $cashMovementsIn = $cashMovementTotals['in'];
        $cashMovementsOut = $cashMovementTotals['out'];
        $floatBreakdownRows = $this->sumSessionFloatBreakdown($sessionRows);
        $floatBreakdownTotal = array_sum(array_map(
            fn (array $row) => (float) ($row['amount'] ?? 0),
            $floatBreakdownRows,
        ));
        if ($floatBreakdownRows === [] && $openingFloat > 0) {
            $floatBreakdownRows = [
                ['payment_type' => 'CASH', 'amount' => round($openingFloat, 2)],
            ];
            $floatBreakdownTotal = $openingFloat;
        }

        $salesBySessionSub = CentrixSalesScope::excludeLegacyMaterialized(
            DB::table('sales')
                ->whereIn('status', $metricStatuses)
                ->where('archived', 0)
                ->whereNotNull('float_session_id')
                ->when($cashierId, fn ($q) => $q->where('cashier_id', $cashierId)),
        );
        $tillMetrics->applyOrdTtlSalesFilter($salesBySessionSub);
        $this->applySalesTenantScope($salesBySessionSub, $orgId, $branchId);
        EffectiveSaleDate::applyFromToDateFilter($salesBySessionSub, $periodStartDate, $periodEndDate);
        $spaDepositAppliedBySale = null;
        if (SchemaProbe::hasTable('spa_deposit_transactions')) {
            $spaDepositAppliedBySale = DB::table('spa_deposit_transactions')
                ->where('transaction_type', 'applied')
                ->whereNotNull('sale_id')
                ->select('sale_id')
                ->selectRaw('COALESCE(SUM(amount), 0) as amount')
                ->groupBy('sale_id');
            $salesBySessionSub->leftJoinSub(
                $spaDepositAppliedBySale,
                'spa_deposit_applied',
                'spa_deposit_applied.sale_id',
                '=',
                'sales.id',
            );
        }
        $salesBySessionSub = $salesBySessionSub
            ->select('float_session_id')
            ->selectRaw('COUNT(*) as txn_count')
            ->selectRaw('COALESCE(SUM(order_total), 0) as gross')
            ->selectRaw($spaDepositAppliedBySale === null
                ? '0 as spa_deposit_applied'
                : 'COALESCE(SUM(spa_deposit_applied.amount), 0) as spa_deposit_applied')
            ->selectRaw('COALESCE(SUM(total_vat), 0) as total_vat')
            ->selectRaw('COALESCE(SUM(cash), 0) as cash_collected')
            ->selectRaw('COALESCE(SUM(mpesa_amount), 0) as mpesa_collected')
            ->selectRaw('COALESCE(SUM(equity_amount), 0) as equity_collected')
            ->selectRaw('COALESCE(SUM(kcb_amount), 0) as kcb_collected')
            ->selectRaw('COALESCE(SUM(equity_amount), 0) + COALESCE(SUM(kcb_amount), 0) as bank_collected')
            ->selectRaw('SUM(CASE WHEN COALESCE(cash, 0) > 0 THEN 1 ELSE 0 END) as cash_txn_count')
            ->selectRaw('SUM(CASE WHEN COALESCE(mpesa_amount, 0) > 0 THEN 1 ELSE 0 END) as mpesa_txn_count')
            ->selectRaw('SUM(CASE WHEN COALESCE(equity_amount, 0) > 0 THEN 1 ELSE 0 END) as equity_txn_count')
            ->selectRaw('SUM(CASE WHEN COALESCE(kcb_amount, 0) > 0 THEN 1 ELSE 0 END) as kcb_txn_count')
            ->groupBy('float_session_id');

        $sessionExpenseBySessionSub = DB::table('expenses')
            ->whereNotNull('float_session_id')
            ->whereNull('deleted_at')
            ->whereIn('float_session_id', $visibleSessionIdsSub())
            ->select('float_session_id')
            ->selectRaw('COALESCE(SUM(expense_amount), 0) as expenses_total')
            ->groupBy('float_session_id');

        // Legacy DBTTL per session — credit / invoice collections taken on the session.
        $paidDebtorsBySessionSub = DB::table('sale_payments as sp')
            ->join('sales as s', 's.id', '=', 'sp.sale_id')
            ->whereNotNull('sp.float_session_id')
            ->whereIn('sp.float_session_id', $visibleSessionIdsSub());
        $tillMetrics->applyDebtorCollectionFilter($paidDebtorsBySessionSub);
        $paidDebtorsBySessionSub = $paidDebtorsBySessionSub
            ->select('sp.float_session_id')
            ->selectRaw('COALESCE(SUM(sp.amount), 0) as paid_debtors')
            ->groupBy('sp.float_session_id');

        $tillRowsQuery = DB::table('till_float_sessions as tfs')
            ->join('tills as t', 'tfs.till_id', '=', 't.id')
            ->join('users as u', 'tfs.cashier_id', '=', 'u.id')
            ->leftJoinSub($salesBySessionSub, 's', 's.float_session_id', '=', 'tfs.id')
            ->leftJoinSub($sessionExpenseBySessionSub, 'ex', 'ex.float_session_id', '=', 'tfs.id')
            ->leftJoinSub($paidDebtorsBySessionSub, 'pd', 'pd.float_session_id', '=', 'tfs.id')
            ->when($cashierId, fn ($q) => $q->where('tfs.cashier_id', $cashierId));
        // Intentionally do not filter by float_session_id here — return every session's maths
        // so the UI can list/filter them. Summary totals remain session-scoped above.
        $this->applyBranchTenantScope($tillRowsQuery, $orgId, $branchId, 'tfs.branch_id');
        $applyDailyDate($tillRowsQuery);
        $tillRows = $tillRowsQuery
            ->orderBy('tfs.opened_at')
            ->orderBy('tfs.id')
            ->select(
                'tfs.id as float_session_id',
                'tfs.status as session_status',
                'tfs.session_date',
                'tfs.opened_at',
                'tfs.closed_at',
                'tfs.cash_movements',
                'tfs.float_breakdown',
                'tfs.working_amount as opening_float',
                'tfs.closing_amount',
                'tfs.expected_amount',
                't.till_number',
                't.till_name',
                'tfs.cashier_id',
                DB::raw('COALESCE(NULLIF(TRIM(u.full_name), ""), u.username) as cashier'),
                DB::raw('COALESCE(s.gross, 0) as gross_sales'),
                DB::raw('COALESCE(s.spa_deposit_applied, 0) as spa_deposit_applied'),
                DB::raw('COALESCE(s.total_vat, 0) as total_vat'),
                DB::raw('COALESCE(s.txn_count, 0) as transactions'),
                DB::raw('COALESCE(s.cash_collected, 0) as cash_collected'),
                DB::raw('COALESCE(s.mpesa_collected, 0) as mpesa_collected'),
                DB::raw('COALESCE(s.equity_collected, 0) as equity_collected'),
                DB::raw('COALESCE(s.kcb_collected, 0) as kcb_collected'),
                DB::raw('COALESCE(s.bank_collected, 0) as bank_collected'),
                DB::raw('COALESCE(s.cash_txn_count, 0) as cash_txn_count'),
                DB::raw('COALESCE(s.mpesa_txn_count, 0) as mpesa_txn_count'),
                DB::raw('COALESCE(s.equity_txn_count, 0) as equity_txn_count'),
                DB::raw('COALESCE(s.kcb_txn_count, 0) as kcb_txn_count'),
                DB::raw('COALESCE(pd.paid_debtors, 0) as paid_debtors'),
                DB::raw('COALESCE(ex.expenses_total, 0) as session_expenses'),
            )
            ->get()
            ->map(function ($row) use ($tillMetrics) {
                $movements = $this->sumSessionCashMovements([(object) [
                    'cash_movements' => $row->cash_movements,
                ]]);
                $openingFloat = round((float) ($row->opening_float ?? 0), 2);
                $grossSales = round((float) ($row->gross_sales ?? 0), 2);
                $spaDepositApplied = round((float) ($row->spa_deposit_applied ?? 0), 2);
                $paidDebtors = round((float) ($row->paid_debtors ?? 0), 2);
                $sessionExpenses = round((float) ($row->session_expenses ?? 0), 2);
                $cashIn = round((float) ($movements['in'] ?? 0), 2);
                $cashOut = round((float) ($movements['out'] ?? 0), 2);
                $cashCollected = round((float) ($row->cash_collected ?? 0), 2);
                $mpesaCollected = round((float) ($row->mpesa_collected ?? 0), 2);
                $equityCollected = round((float) ($row->equity_collected ?? 0), 2);
                $kcbCollected = round((float) ($row->kcb_collected ?? 0), 2);
                $bankCollected = round((float) ($row->bank_collected ?? 0), 2);
                // Legacy netsales = ORDTTL + DBTTL + FLOATTTL − EXPTTL
                $expected = $tillMetrics->expectedClosing(
                    max(0, $grossSales - $spaDepositApplied),
                    $paidDebtors,
                    $openingFloat,
                    $sessionExpenses,
                    $cashOut,
                    $cashIn,
                );
                $storedExpected = $row->expected_amount !== null
                    ? round((float) $row->expected_amount, 2)
                    : null;
                $closingAmount = $row->closing_amount !== null
                    ? round((float) $row->closing_amount, 2)
                    : null;
                $varianceBase = $storedExpected !== null
                    ? max(0, $storedExpected - $spaDepositApplied)
                    : $expected;
                $variance = $closingAmount !== null
                    ? round($closingAmount - $varianceBase, 2)
                    : null;

                $rawFloat = $row->float_breakdown ?? null;
                $decodedFloat = is_string($rawFloat) ? json_decode($rawFloat, true) : $rawFloat;
                $floatEntries = $this->normalizeFloatBreakdownEntries(
                    is_array($decodedFloat) ? $decodedFloat : [],
                );
                if ($floatEntries === [] && $openingFloat > 0) {
                    $floatEntries = [[
                        'payment_type' => 'CASH',
                        'new_float' => $openingFloat,
                    ]];
                }

                $payments = [
                    [
                        'method_code' => 'CASH',
                        'method_name' => 'Cash payment',
                        'total' => $cashCollected,
                        'order_count' => (int) ($row->cash_txn_count ?? 0),
                    ],
                    [
                        'method_code' => 'MPESA',
                        'method_name' => 'M-Pesa payments',
                        'total' => $mpesaCollected,
                        'order_count' => (int) ($row->mpesa_txn_count ?? 0),
                    ],
                    [
                        'method_code' => 'EQUITY',
                        'method_name' => 'Equity payment',
                        'total' => $equityCollected,
                        'order_count' => (int) ($row->equity_txn_count ?? 0),
                    ],
                    [
                        'method_code' => 'KCB',
                        'method_name' => 'K.C.B payment',
                        'total' => $kcbCollected,
                        'order_count' => (int) ($row->kcb_txn_count ?? 0),
                    ],
                ];

                return (object) [
                    'float_session_id' => (int) $row->float_session_id,
                    'session_status' => (string) ($row->session_status ?? ''),
                    'session_date' => $row->session_date,
                    'opened_at' => $row->opened_at,
                    'closed_at' => $row->closed_at,
                    'till_number' => $row->till_number,
                    'till_name' => $row->till_name ?? $row->till_number,
                    'cashier_id' => (int) ($row->cashier_id ?? 0),
                    'cashier' => $row->cashier,
                    'gross_sales' => $grossSales,
                    'paid_debtors' => $paidDebtors,
                    'total_vat' => round((float) ($row->total_vat ?? 0), 2),
                    'transactions' => (int) ($row->transactions ?? 0),
                    'cash_collected' => $cashCollected,
                    'mpesa_collected' => $mpesaCollected,
                    'equity_collected' => $equityCollected,
                    'kcb_collected' => $kcbCollected,
                    'bank_collected' => $bankCollected,
                    'opening_float' => $openingFloat,
                    'session_expenses' => $sessionExpenses,
                    'cash_movements_in' => $cashIn,
                    'cash_movements_out' => $cashOut,
                    'expected_net_sales' => $expected,
                    'closing_amount' => $closingAmount,
                    'variance' => $variance,
                    'float_entries' => array_values(array_map(function (array $entry) {
                        return [
                            'payment_type' => (string) ($entry['payment_type'] ?? 'CASH'),
                            'new_float' => round((float) ($entry['new_float'] ?? 0), 2),
                            'amount' => round((float) ($entry['new_float'] ?? 0), 2),
                        ];
                    }, $floatEntries)),
                    'payments' => $payments,
                    'expense_lines' => [],
                ];
            });

        $sessions = $tillRows->values()->all();
        if ($floatSessionId) {
            $tillRows = $tillRows
                ->filter(fn ($row) => (int) $row->float_session_id === $floatSessionId)
                ->values();
        }

        $cashierRowsQuery = CentrixSalesScope::excludeLegacyMaterialized(
            DB::table('sales as s')
                ->join('users as u', 's.cashier_id', '=', 'u.id')
                ->whereIn('s.status', $metricStatuses)
                ->where('s.archived', 0)
                ->when($cashierId, fn ($q) => $q->where('s.cashier_id', $cashierId))
                ->when($floatSessionId, fn ($q) => $q->where('s.float_session_id', $floatSessionId)),
            's',
        );
        $tillMetrics->applyOrdTtlSalesFilter($cashierRowsQuery, 's');
        $this->applySalesTenantScope($cashierRowsQuery, $orgId, $branchId, 's');
        EffectiveSaleDate::applyFromToDateFilter($cashierRowsQuery, $periodStartDate, $periodEndDate, 's');
        $cashierRows = $cashierRowsQuery
            ->groupBy('s.cashier_id', 'u.username', 'u.full_name')
            ->orderBy('cashier')
            ->select(
                's.cashier_id',
                DB::raw('COALESCE(NULLIF(TRIM(u.full_name), ""), u.username) as cashier'),
                DB::raw('COUNT(*) as transactions'),
                DB::raw('COALESCE(SUM(s.order_total), 0) as gross_sales'),
                DB::raw('COALESCE(SUM(s.total_vat), 0) as total_vat'),
                DB::raw('COALESCE(SUM(s.cash), 0) as cash_collected'),
                DB::raw('COALESCE(SUM(s.mpesa_amount), 0) as mpesa_collected'),
                DB::raw('COALESCE(SUM(s.equity_amount), 0) as equity_collected'),
                DB::raw('COALESCE(SUM(s.kcb_amount), 0) as kcb_collected'),
                DB::raw('COALESCE(SUM(s.equity_amount), 0) + COALESCE(SUM(s.kcb_amount), 0) as bank_collected'),
            )
            ->get();

        // Batch float + debtor totals for all cashiers (was N+1 per cashier).
        $cashierIds = $cashierRows
            ->pluck('cashier_id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values()
            ->all();
        $floatByCashier = [];
        $debtorByCashier = [];
        if ($cashierIds !== []) {
            $floatBatch = DB::table('till_float_sessions')
                ->whereIn('cashier_id', $cashierIds);
            if ($floatSessionId) {
                $floatBatch->where('id', $floatSessionId);
            } elseif ($isMonthly || $isRange) {
                $floatBatch->whereBetween('session_date', [$periodStartDate, $periodEndDate]);
            } else {
                $floatBatch->whereDate('session_date', $date);
            }
            $this->applyBranchTenantScope($floatBatch, $orgId, $branchId);
            $floatByCashier = $floatBatch
                ->groupBy('cashier_id')
                ->select('cashier_id', DB::raw('COALESCE(SUM(working_amount), 0) as opening_float'))
                ->pluck('opening_float', 'cashier_id')
                ->map(fn ($v) => (float) $v)
                ->all();

            $debtorBatch = DB::table('sale_payments as sp')
                ->join('sales as s', 's.id', '=', 'sp.sale_id')
                ->join('till_float_sessions as tfs', 'tfs.id', '=', 'sp.float_session_id')
                ->whereIn('tfs.cashier_id', $cashierIds);
            if ($floatSessionId) {
                $debtorBatch->where('tfs.id', $floatSessionId);
            } elseif ($isMonthly || $isRange) {
                $debtorBatch->whereBetween('tfs.session_date', [$periodStartDate, $periodEndDate]);
            } else {
                $debtorBatch->whereDate('tfs.session_date', $date);
            }
            $this->applyBranchTenantScope($debtorBatch, $orgId, $branchId, 'tfs.branch_id');
            $tillMetrics->applyDebtorCollectionFilter($debtorBatch);
            $debtorByCashier = $debtorBatch
                ->groupBy('tfs.cashier_id')
                ->selectRaw('tfs.cashier_id as cashier_id, COALESCE(SUM(sp.amount), 0) as paid_debtors')
                ->pluck('paid_debtors', 'cashier_id')
                ->map(fn ($v) => round((float) $v, 2))
                ->all();
        }

        $cashierRows = $cashierRows->map(function ($row) use ($floatByCashier, $debtorByCashier) {
            $cid = (int) $row->cashier_id;
            $row->opening_float = (float) ($floatByCashier[$cid] ?? 0);
            $row->paid_debtors = (float) ($debtorByCashier[$cid] ?? 0);

            return $row;
        });

        // Cashiers who only collected debtors (no ORDTTL cash sales) still appear in Cashier maths.
        $cashierById = $cashierRows->keyBy(fn ($row) => (int) $row->cashier_id);
        foreach ($tillRows->groupBy(fn ($row) => (int) ($row->cashier_id ?? 0)) as $cid => $cashierSessions) {
            $cid = (int) $cid;
            if ($cid <= 0) {
                continue;
            }
            $sessionDebtors = round((float) $cashierSessions->sum(fn ($r) => (float) ($r->paid_debtors ?? 0)), 2);
            $sessionFloat = round((float) $cashierSessions->sum(fn ($r) => (float) ($r->opening_float ?? 0)), 2);
            if ($cashierById->has($cid)) {
                $existing = $cashierById->get($cid);
                // Sales-row debtor query already sums the day; only seed when missing.
                if ((float) ($existing->paid_debtors ?? 0) <= 0 && $sessionDebtors > 0) {
                    $existing->paid_debtors = $sessionDebtors;
                }

                continue;
            }
            if ($sessionDebtors <= 0 && $sessionFloat <= 0) {
                continue;
            }
            $first = $cashierSessions->first();
            $cashierById->put($cid, (object) [
                'cashier_id' => $cid,
                'cashier' => $first->cashier ?? '—',
                'transactions' => 0,
                'gross_sales' => 0.0,
                'total_vat' => 0.0,
                'cash_collected' => 0.0,
                'mpesa_collected' => 0.0,
                'equity_collected' => 0.0,
                'kcb_collected' => 0.0,
                'bank_collected' => 0.0,
                'opening_float' => $sessionFloat,
                'paid_debtors' => $sessionDebtors,
            ]);
        }
        $cashierRows = $cashierById->sortBy('cashier', SORT_NATURAL | SORT_FLAG_CASE)->values();

        // Session closing uses expenses attributed by float_session_id. Branch-wide
        // summaries also include date-only expenses when no cashier/session filter is set.
        $sessionExpenseQ = DB::table('expenses as e')
            ->join('till_float_sessions as tfs', 'e.float_session_id', '=', 'tfs.id')
            ->whereNotNull('e.float_session_id')
            ->whereNull('e.deleted_at')
            ->when($cashierId, fn ($q) => $q->where('tfs.cashier_id', $cashierId))
            ->when($floatSessionId, fn ($q) => $q->where('tfs.id', $floatSessionId));
        $this->applyBranchTenantScope($sessionExpenseQ, $orgId, $branchId, 'tfs.branch_id');
        if ($isMonthly || $isRange) {
            $sessionExpenseQ->whereBetween('tfs.session_date', [$periodStartDate, $periodEndDate]);
        } else {
            $sessionExpenseQ->whereDate('tfs.session_date', $date);
        }
        $sessionExpenses = (float) (clone $sessionExpenseQ)->sum('e.expense_amount');
        $branchOnlyExpenses = 0.0;
        $branchOnlyExpenseRows = collect();
        if (! $cashierId && ! $floatSessionId) {
            $branchOnlyExpenseQ = DB::table('expenses as e')
                ->leftJoin('expense_groups as eg', 'eg.id', '=', 'e.expense_group_id')
                ->whereNull('e.float_session_id')
                ->whereNull('e.deleted_at');
            if ($orgId && SchemaProbe::hasColumn('expenses', 'organization_id')) {
                $branchOnlyExpenseQ->where('e.organization_id', $orgId);
            }
            $this->applyBranchTenantScope(
                $branchOnlyExpenseQ,
                $orgId,
                $branchId,
                'e.branch_id',
            );
            if ($isMonthly || $isRange) {
                $branchOnlyExpenseQ->whereBetween('e.expense_date', [
                    $periodStartDate,
                    $periodEndDate,
                ]);
            } else {
                $branchOnlyExpenseQ->whereDate('e.expense_date', $date);
            }
            $branchOnlyExpenses = (float) (clone $branchOnlyExpenseQ)
                ->sum('e.expense_amount');
            $branchOnlyExpenseRows = (clone $branchOnlyExpenseQ)
                ->select([
                    'e.id',
                    'e.description',
                    'eg.group_name',
                    'e.expense_amount',
                    DB::raw('NULL as float_session_id'),
                    DB::raw('NULL as cashier_id'),
                    DB::raw('NULL as cashier'),
                ])
                ->orderBy('e.id')
                ->get();
        }
        $totalExpenses = $sessionExpenses + $branchOnlyExpenses;

        $expenseRows = (clone $sessionExpenseQ)
            ->leftJoin('expense_groups as eg', 'eg.id', '=', 'e.expense_group_id')
            ->leftJoin('users as u', 'tfs.cashier_id', '=', 'u.id')
            ->select([
                'e.id',
                'e.description',
                'eg.group_name',
                'e.expense_amount',
                'e.float_session_id',
                'tfs.cashier_id',
                DB::raw('COALESCE(NULLIF(TRIM(u.full_name), ""), u.username) as cashier'),
            ])
            ->orderBy('e.id')
            ->get()
            ->map(function ($row) {
                $description = trim((string) ($row->description ?? ''));
                $groupName = trim((string) ($row->group_name ?? ''));

                return (object) [
                    'id' => (int) $row->id,
                    'description' => $description !== '' ? $description : null,
                    'group_name' => $description !== ''
                        ? $description
                        : ($groupName !== '' ? $groupName : 'Expense'),
                    'amount' => round((float) $row->expense_amount, 2),
                    'float_session_id' => (int) ($row->float_session_id ?? 0) ?: null,
                    'cashier_id' => (int) ($row->cashier_id ?? 0) ?: null,
                    'cashier' => trim((string) ($row->cashier ?? '')) ?: null,
                ];
            })
            ->concat($branchOnlyExpenseRows->map(function ($row) {
                $description = trim((string) ($row->description ?? ''));
                $groupName = trim((string) ($row->group_name ?? ''));

                return (object) [
                    'id' => (int) $row->id,
                    'description' => $description !== '' ? $description : null,
                    'group_name' => $description !== ''
                        ? $description
                        : ($groupName !== '' ? $groupName : 'Expense'),
                    'amount' => round((float) $row->expense_amount, 2),
                    'float_session_id' => null,
                    'cashier_id' => null,
                    'cashier' => null,
                ];
            }))
            ->values();

        $expensesBySession = [];
        foreach ($expenseRows as $expense) {
            $sid = (int) ($expense->float_session_id ?? 0);
            if ($sid <= 0) {
                continue;
            }
            $expensesBySession[$sid][] = [
                'id' => $expense->id,
                'description' => $expense->description,
                'group_name' => $expense->group_name,
                'amount' => $expense->amount,
            ];
        }

        $attachExpenseLines = function ($row) use ($expensesBySession) {
            $asArray = (array) $row;
            $sid = (int) ($asArray['float_session_id'] ?? 0);
            $asArray['expense_lines'] = $expensesBySession[$sid] ?? [];

            return (object) $asArray;
        };
        $sessions = array_map($attachExpenseLines, $sessions);
        $tillRows = $tillRows->map($attachExpenseLines)->values();

        $creditPaymentsQuery = DB::table('customer_invoice_payments as cip')
            ->join('customer_invoices as ci', 'ci.id', '=', 'cip.customer_invoice_id');
        if (SchemaProbe::hasColumn('customer_invoice_payments', 'is_account_credit_application')) {
            $creditPaymentsQuery->where('cip.is_account_credit_application', false);
        }
        if ($orgId) {
            $creditPaymentsQuery->where('cip.organization_id', $orgId);
        }
        $this->applyBranchTenantScope($creditPaymentsQuery, $orgId, $branchId, 'ci.branch_id');
        if ($isMonthly || $isRange) {
            $creditPaymentsQuery->whereBetween('cip.date_paid', [$periodStartDate, $periodEndDate]);
        } else {
            $creditPaymentsQuery->whereDate('cip.date_paid', $date);
        }
        $creditPayments = (float) $creditPaymentsQuery->sum('cip.amount_paid');

        // Paid debtors taken on till sessions (same definition as X/Z Invoice sales / DBTTL).
        $paidDebtorsQuery = DB::table('sale_payments as sp')
            ->join('sales as s', 's.id', '=', 'sp.sale_id')
            ->join('till_float_sessions as tfs', 'tfs.id', '=', 'sp.float_session_id')
            ->when($cashierId, fn ($q) => $q->where('tfs.cashier_id', $cashierId))
            ->when($floatSessionId, fn ($q) => $q->where('tfs.id', $floatSessionId));
        $tillMetrics->applyDebtorCollectionFilter($paidDebtorsQuery);
        $this->applyBranchTenantScope($paidDebtorsQuery, $orgId, $branchId, 'tfs.branch_id');
        if ($isMonthly || $isRange) {
            $paidDebtorsQuery->whereBetween('tfs.session_date', [$periodStartDate, $periodEndDate]);
        } else {
            $paidDebtorsQuery->whereDate('tfs.session_date', $date);
        }
        $paidDebtors = (float) $paidDebtorsQuery->sum('sp.amount');

        // Cashier / session filter: Debtor summary must not show branch-wide AR collections
        // (e.g. Diana's payments on Naomi's End of Day). Match Invoice sales (paid debtors).
        if ($cashierId || $floatSessionId) {
            $creditPayments = $paidDebtors;
        }
        // Period credit outstanding only (legacy INVOICETOTALS analogue) — display, not netsales.
        $closingDebtors = round(max(0, $creditSales), 2);

        // Legacy netsales = ORDTTL + DBTTL + FLOATTTL − EXPTTL (± cash movements).
        $expectedNetSales = $tillMetrics->expectedClosing(
            max(0, $netSales - $spaDepositsApplied),
            $paidDebtors,
            $openingFloat,
            $totalExpenses,
            $cashMovementsOut,
            $cashMovementsIn,
        );
        $netCashExpected = $expectedNetSales;
        $netSalesMinusFloat = $expectedNetSales;
        $netPosition = $expectedNetSales;

        $dailyBreakdown = null;
        if ($isMonthly || $isRange) {
            $dailyBreakdown = CentrixSalesScope::excludeLegacyMaterialized(
                DB::table('sales')
                    ->whereIn('status', $metricStatuses)
                    ->where('archived', 0)
                    ->when($cashierId, fn ($q) => $q->where('cashier_id', $cashierId)),
            );
            $tillMetrics->applyCollectedSalesFilter($dailyBreakdown);
            $this->applySalesTenantScope($dailyBreakdown, $orgId, $branchId);
            EffectiveSaleDate::applyFromToDateFilter($dailyBreakdown, $periodStartDate, $periodEndDate);
            $dayExpr = EffectiveSaleDate::daySqlExpression('sales');
            $dailyBreakdown = $dailyBreakdown
                ->selectRaw("
                    {$dayExpr} as sale_date,
                    COUNT(*) as transactions,
                    COALESCE(SUM(order_total), 0) as gross_sales,
                    COALESCE(SUM(total_vat), 0) as total_vat,
                    COALESCE(SUM(cash), 0) as cash_collected
                ")
                ->groupBy(DB::raw($dayExpr))
                ->orderBy('sale_date')
                ->get()
                ->map(fn ($row) => [
                    'sale_date' => (string) $row->sale_date,
                    'transactions' => (int) $row->transactions,
                    'gross_sales' => round((float) $row->gross_sales, 2),
                    'total_vat' => round((float) $row->total_vat, 2),
                    'cash_collected' => round((float) $row->cash_collected, 2),
                ])
                ->values()
                ->all();
        }

        $branchName = null;
        if ($branchId) {
            $branchName = DB::table('branches')->where('id', $branchId)->value('branch_name');
        }

        $cashierName = null;
        if ($cashierId) {
            $cashierName = DB::table('users')
                ->where('id', $cashierId)
                ->selectRaw('COALESCE(NULLIF(TRIM(full_name), ""), username) as name')
                ->value('name');
        }

        return response()->json([
            'report_mode' => $isMonthly ? 'monthly' : 'daily',
            'sale_date' => $date,
            'sale_month' => $isMonthly ? $data['sale_month'] : null,
            'period_start' => $periodStartDate,
            'period_end' => $periodEndDate,
            'branch_id' => $branchId,
            'branch_name' => $branchName,
            'cashier_id' => $cashierId,
            'cashier_name' => $cashierName,
            'float_session_id' => $floatSessionId,
            'summary' => [
                'gross_sales' => $gross,
                'gross_sales_ex_vat' => $grossSalesExVat,
                'transactions' => (int) ($agg->transactions ?? 0),
                'total_discounts' => $totalDiscounts,
                'total_refunds' => $refunds,
                'net_sales' => $netSales,
                'spa_deposits_applied' => $spaDepositsApplied,
                'net_sales_ex_vat' => $netSalesExVat,
                'total_vat' => $totalVat,
                'cogs' => round($cogs, 2),
                'gross_profit' => $grossProfit,
                'opening_float' => $openingFloat,
                'net_sales_minus_float' => $netSalesMinusFloat,
                'expected_net_sales' => $expectedNetSales,
                'paid_debtors' => round($paidDebtors, 2),
                'cash_movements_in' => round($cashMovementsIn, 2),
                'cash_movements_out' => round($cashMovementsOut, 2),
                'net_cash_expected' => $netCashExpected,
                'session_expenses' => $sessionExpenses,
                'items_sold' => (int) round($itemsSold),
                'customers' => (int) ($agg->customers ?? 0),
                'voided_transactions' => (int) $voided,
                'average_sale_value' => ($agg->transactions ?? 0) > 0
                    ? round($netSales / (int) $agg->transactions, 2)
                    : 0,
                'start_time' => $agg->first_sale_at,
                'end_time' => $agg->last_sale_at,
            ],
            'payments' => [
                'cash' => $cash,
                'mpesa' => $mpesa,
                'equity' => round($equity, 2),
                'kcb' => round($kcb, 2),
                // Kept for older clients; prefer equity + kcb in UI.
                'bank' => round($bank, 2),
                'card' => 0,
            ],
            'spa_deposit_receipts' => [
                'received_amount' => $spaDepositsReceived,
                'applied_amount' => $spaDepositsApplied,
                'by_method' => $spaDepositRows,
                'is_deferred_revenue' => true,
            ],
            'tills' => $tillRows,
            'sessions' => $sessions,
            'cashiers' => $cashierRows,
            'float_breakdown' => $floatBreakdownRows,
            'float_breakdown_total' => round($floatBreakdownTotal, 2),
            'expenses' => $expenseRows,
            'total_expenses' => $totalExpenses,
            'session_expenses' => $sessionExpenses,
            'debtors' => [
                'opening' => null,
                'new_credit_sales' => $creditSales,
                'payments_received' => $creditPayments,
                'closing' => $closingDebtors,
            ],
            'net_position' => $netPosition,
            'daily_breakdown' => $dailyBreakdown,
        ]);
    }

    protected function isMobileRequest(Request $request): bool
    {
        $channel = strtolower((string) $request->user()?->currentAccessToken()?->login_channel);

        return in_array($channel, UserLoginChannelService::shopMobileChannels(), true);
    }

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

    protected function canViewSalesByUserDrilldown(?User $user): bool
    {
        if (! $user) {
            return false;
        }
        if ($this->canViewOtherCashiers($user)) {
            return true;
        }

        $permissions = app(UserPermissionService::class);
        $gate = $this->erp->gateForUser($user);

        return $permissions->hasPermission($user, 'reports.sales_by_user.view', $gate)
            || $permissions->hasPermission($user, 'reports.view', $gate);
    }

    /**
     * Mobile sales reports are scoped server-side so caller-supplied cashier IDs
     * cannot expose another user's data.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    protected function scopeMobileReportCashier(Request $request, array $filters): array
    {
        $user = $request->user();
        if ($user && $this->isMobileRequest($request) && ! $this->canViewOtherCashiers($user)) {
            $filters['cashier_id'] = (int) $user->id;
        }

        return $filters;
    }

    public function arAging(Request $request)
    {
        $this->assertShopDebtorsEnabled($request);

        return response()->json($this->reportFromView('v_ar_aging', $this->filters($request), [
            'customer_num', 'aging_bucket',
        ]));
    }

    public function topDebtors(Request $request)
    {
        $this->assertShopDebtorsEnabled($request);

        $filters = $this->filters($request);
        $orgId = app(UserAccessService::class)->organizationId($request->user(), $request);
        $hasDateFilter = ! empty($filters['from_date']) || ! empty($filters['to_date']);

        $q = DB::table('customers as c')
            ->leftJoin('routes as r', 'c.route_id', '=', 'r.id')
            ->leftJoin('customer_invoices as ci', function ($join) use ($filters) {
                $join->on('ci.customer_num', '=', 'c.customer_num')
                    ->whereColumn('ci.organization_id', 'c.organization_id')
                    ->whereIn('ci.payment_status', [0, 1])
                    ->whereNull('ci.deleted_at');
                if (! empty($filters['from_date'])) {
                    $join->where('ci.invoice_date', '>=', $filters['from_date']);
                }
                if (! empty($filters['to_date'])) {
                    $join->where('ci.invoice_date', '<=', $filters['to_date']);
                }
            })
            ->whereNull('c.deleted_at')
            ->when($orgId, fn ($query) => $query->where('c.organization_id', $orgId));

        if (! empty($filters['customer_num'])) {
            $q->where('c.customer_num', $filters['customer_num']);
        }
        if (! empty($filters['route_name'])) {
            $q->where('r.route_name', $filters['route_name']);
        }

        if ($search = trim((string) $request->input('q', ''))) {
            $q->where(function ($inner) use ($search) {
                $inner->where('c.customer_name', 'like', "%{$search}%")
                    ->orWhere('c.customer_num', 'like', "%{$search}%")
                    ->orWhere('c.phone_number', 'like', "%{$search}%");
            });
        }

        $invoiceBalanceSql = 'COALESCE(SUM('.CustomerInvoiceService::balanceDueFromPaymentsSql('ci').'), 0)';
        $outstandingSql = $hasDateFilter
            ? $invoiceBalanceSql
            : "GREATEST(COALESCE(c.current_balance, 0), {$invoiceBalanceSql})";

        $q->groupBy(
            'c.organization_id',
            'c.customer_num',
            'c.customer_name',
            'c.phone_number',
            'r.route_name',
            'c.current_balance',
        )
            ->select([
                'c.organization_id',
                'c.customer_num',
                'c.customer_name',
                'c.phone_number',
                'r.route_name',
                DB::raw('COALESCE(c.current_balance, 0) as current_balance'),
                DB::raw('COUNT(DISTINCT ci.id) as open_invoices'),
                DB::raw("{$invoiceBalanceSql} as invoice_balance"),
                DB::raw("{$outstandingSql} as outstanding_balance"),
            ]);

        if ($hasDateFilter) {
            $q->havingRaw('COALESCE(SUM('.CustomerInvoiceService::balanceDueFromPaymentsSql('ci').'), 0) > 0');
        } else {
            $q->havingRaw(
                'COALESCE(c.current_balance, 0) > 0 OR COALESCE(SUM('.CustomerInvoiceService::balanceDueFromPaymentsSql('ci').'), 0) > 0',
            );
        }

        $perPage = min((int) ($filters['per_page'] ?? 20), 200);

        $summaryQuery = clone $q;
        $summaryRaw = DB::query()
            ->fromSub($summaryQuery, 'debtors_filtered')
            ->selectRaw('COUNT(*) as row_count')
            ->selectRaw('COALESCE(SUM(outstanding_balance), 0) as outstanding_balance')
            ->selectRaw('COALESCE(SUM(invoice_balance), 0) as invoice_balance')
            ->selectRaw('COALESCE(SUM(open_invoices), 0) as open_invoices')
            ->first();

        $paginator = $q->orderByRaw('outstanding_balance DESC')
            ->orderBy('c.customer_name')
            ->paginate($perPage);

        return response()->json(array_merge($paginator->toArray(), [
            'summary' => [
                'row_count' => (int) ($summaryRaw->row_count ?? 0),
                'outstanding_balance' => round((float) ($summaryRaw->outstanding_balance ?? 0), 2),
                'invoice_balance' => round((float) ($summaryRaw->invoice_balance ?? 0), 2),
                'open_invoices' => (int) ($summaryRaw->open_invoices ?? 0),
            ],
        ]));
    }

    public function invoicePayments(Request $request)
    {
        $this->assertShopDebtorsEnabled($request);

        $filters = $this->filters($request);

        $orgId = app(UserAccessService::class)->organizationId($request->user(), $request);

        $q = DB::table('customer_invoice_payments as cip')
            ->join('customer_invoices as ci', 'ci.id', '=', 'cip.customer_invoice_id')
            ->join('payment_methods as pm', 'pm.id', '=', 'cip.payment_method_id')
            ->join('users as u', 'u.id', '=', 'cip.received_by')
            ->leftJoin('customers as c', function ($join) use ($orgId) {
                $join->on('c.customer_num', '=', 'cip.customer_num');
                if ($orgId && SchemaProbe::hasColumn('customers', 'organization_id')) {
                    $join->where('c.organization_id', '=', $orgId);
                }
            })
            ->select([
                'cip.id as payment_id',
                'cip.customer_invoice_id',
                'cip.customer_num',
                'c.customer_name',
                'ci.invoice_number',
                'ci.branch_id',
                'cip.date_paid',
                'cip.amount_paid',
                'pm.method_name',
                'u.username as received_by',
                'cip.reference_number',
            ]);
        if (SchemaProbe::hasColumn('customer_invoice_payments', 'is_account_credit_application')) {
            $q->where('cip.is_account_credit_application', false);
        }

        if (SchemaProbe::hasColumn('customer_invoice_payments', 'organization_id')) {
            $q->addSelect('cip.organization_id');
            if ($orgId) {
                $q->where('cip.organization_id', $orgId);
            }
        } elseif ($orgId) {
            $q->whereIn('cip.customer_num', function ($sub) use ($orgId) {
                $sub->select('customer_num')
                    ->from('customers')
                    ->where('organization_id', $orgId)
                    ->whereNull('deleted_at');
            });
        }

        if (SchemaProbe::hasColumn('customer_invoices', 'deleted_at')) {
            $q->whereNull('ci.deleted_at');
        }

        if (! empty($filters['branch_id'])) {
            $q->where('ci.branch_id', $filters['branch_id']);
        } elseif ($orgId) {
            $this->scopeOrganizationBranches($q, $orgId, 'ci.branch_id');
        }

        if (! empty($filters['customer_num'])) {
            $q->where('cip.customer_num', $filters['customer_num']);
        }

        if (! empty($filters['from_date'])) {
            $q->where('cip.date_paid', '>=', $filters['from_date']);
        }
        if (! empty($filters['to_date'])) {
            $q->where('cip.date_paid', '<=', $filters['to_date']);
        }

        if ($search = trim((string) $request->input('q', ''))) {
            $q->where(function ($inner) use ($search) {
                $inner->where('c.customer_name', 'like', "%{$search}%")
                    ->orWhere('cip.customer_num', 'like', "%{$search}%")
                    ->orWhere('ci.invoice_number', 'like', "%{$search}%")
                    ->orWhere('cip.reference_number', 'like', "%{$search}%");
            });
        }

        $summaryRaw = (clone $q)
            ->reorder()
            ->select([
                DB::raw('COUNT(*) as row_count'),
                DB::raw('COALESCE(SUM(cip.amount_paid), 0) as amount_paid'),
            ])
            ->first();

        $paginator = $q->orderByDesc('cip.date_paid')
            ->orderByDesc('cip.id')
            ->paginate(min((int) ($filters['per_page'] ?? 20), 200));

        return response()->json(array_merge($paginator->toArray(), [
            'summary' => [
                'row_count' => (int) ($summaryRaw->row_count ?? 0),
                'amount_paid' => round((float) ($summaryRaw->amount_paid ?? 0), 2),
            ],
        ]));
    }

    public function purchasesBySupplier(Request $request)
    {
        $paginator = $this->reportFromView(
            'v_purchases_by_supplier',
            $this->filters($request),
            ['supplier_id', 'lpo_no'],
            function ($query) {
                $query->orderBy('supplier_name')
                    ->orderBy('supplier_id')
                    ->orderByDesc('order_date')
                    ->orderBy('lpo_no')
                    ->orderBy('product_name');
            },
        );

        return response()->json($this->attachLpoDisplayFields($paginator));
    }

    public function expenses(Request $request)
    {
        $filters = $this->filters($request);
        $allowedCols = ['expense_date', 'branch_id', 'expense_group_id'];

        // Mobile / line detail: individual expenses with name (description) + user.
        if ($request->boolean('lines') || $request->input('view') === 'lines') {
            return response()->json($this->expensesLinesReport($request, $filters));
        }

        $payload = $this->reportFromView('v_expenses_summary', $filters, $allowedCols);

        $q = DB::table('v_expenses_summary');
        $this->scopeReportQueryToOrganization($q, $request, 'v_expenses_summary', $allowedCols);
        foreach ($allowedCols as $col) {
            if (isset($filters[$col]) && $filters[$col] !== '') {
                $q->where($col, $filters[$col]);
            }
        }
        if (! empty($filters['from_date']) && ! empty($filters['date_column'])
            && $this->viewColumnExists('v_expenses_summary', $filters['date_column'])) {
            $q->where($filters['date_column'], '>=', $filters['from_date']);
        }
        if (! empty($filters['to_date']) && ! empty($filters['date_column'])
            && $this->viewColumnExists('v_expenses_summary', $filters['date_column'])) {
            $q->where($filters['date_column'], '<=', $filters['to_date']);
        }

        $byGroup = $q
            ->selectRaw("COALESCE(NULLIF(TRIM(group_name), ''), 'Other') as group_name")
            ->selectRaw('COALESCE(SUM(total_amount), 0) as total_amount')
            ->groupByRaw("COALESCE(NULLIF(TRIM(group_name), ''), 'Other')")
            ->orderByDesc('total_amount')
            ->get()
            ->map(fn ($row) => [
                'group_name' => (string) ($row->group_name ?? 'Other'),
                'total_amount' => round((float) ($row->total_amount ?? 0), 2),
            ])
            ->values()
            ->all();

        $payload['summary'] = array_merge($payload['summary'] ?? [], [
            'by_group' => $byGroup,
            'group_count' => count($byGroup),
        ]);

        return response()->json($payload);
    }

    /**
     * Expense lines for manager mobile: description (expense name), category, recorder.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    protected function expensesLinesReport(Request $request, array $filters): array
    {
        abort_unless(SchemaProbe::hasTable('expenses'), 404);

        $access = app(UserAccessService::class);
        $user = $request->user();
        $orgId = $access->organizationId($user, $request);
        abort_unless($orgId, 403);

        $q = DB::table('expenses as e')
            ->leftJoin('expense_groups as eg', 'eg.id', '=', 'e.expense_group_id')
            ->leftJoin('branches as b', 'b.id', '=', 'e.branch_id')
            ->leftJoin('users as u', 'u.id', '=', 'e.recorded_by')
            ->whereNull('e.deleted_at')
            ->where('e.organization_id', $orgId);

        if (! $access->isOrgWide($user)) {
            $branchId = $access->branchId($user);
            if ($branchId !== null) {
                $q->where('e.branch_id', $branchId);
            }
        }

        if (! empty($filters['branch_id'])) {
            $q->where('e.branch_id', (int) $filters['branch_id']);
        }
        if (! empty($filters['expense_group_id'])) {
            $q->where('e.expense_group_id', (int) $filters['expense_group_id']);
        }
        if ($request->filled('recorded_by')) {
            $q->where('e.recorded_by', (int) $request->input('recorded_by'));
        } elseif (! empty($filters['recorded_by'])) {
            $q->where('e.recorded_by', (int) $filters['recorded_by']);
        }

        $dateCol = 'e.expense_date';
        if (! empty($filters['from_date'])) {
            $q->whereDate($dateCol, '>=', $filters['from_date']);
        }
        if (! empty($filters['to_date'])) {
            $q->whereDate($dateCol, '<=', $filters['to_date']);
        }

        $search = trim((string) ($request->input('q') ?? $request->input('search') ?? ''));
        if ($search !== '') {
            $like = '%'.$search.'%';
            $q->where(function ($inner) use ($like) {
                $inner->where('e.description', 'like', $like)
                    ->orWhere('eg.group_name', 'like', $like)
                    ->orWhere('u.full_name', 'like', $like)
                    ->orWhere('u.username', 'like', $like)
                    ->orWhere('e.invoice_no', 'like', $like);
            });
        }

        $summaryQ = clone $q;
        $totalAmount = (float) $summaryQ->sum('e.expense_amount');
        $byGroup = (clone $q)
            ->selectRaw("COALESCE(NULLIF(TRIM(eg.group_name), ''), 'Other') as group_name")
            ->selectRaw('COALESCE(SUM(e.expense_amount), 0) as total_amount')
            ->groupByRaw("COALESCE(NULLIF(TRIM(eg.group_name), ''), 'Other')")
            ->orderByDesc('total_amount')
            ->get()
            ->map(fn ($row) => [
                'group_name' => (string) ($row->group_name ?? 'Other'),
                'total_amount' => round((float) ($row->total_amount ?? 0), 2),
            ])
            ->values()
            ->all();

        $perPage = min(max((int) $request->input('per_page', 25), 1), 100);
        $page = max((int) $request->input('page', 1), 1);

        $paginator = $q
            ->select([
                'e.id',
                'e.expense_date',
                'e.description',
                'e.expense_amount',
                'e.invoice_no',
                'e.recorded_by',
                'e.branch_id',
                'e.expense_group_id',
                'b.branch_name',
                'eg.group_name',
                'u.full_name as recorded_by_name',
                'u.username as recorded_by_username',
            ])
            ->orderByDesc('e.expense_date')
            ->orderByDesc('e.id')
            ->paginate($perPage, ['*'], 'page', $page);

        $rows = collect($paginator->items())->map(function ($row) {
            $description = trim((string) ($row->description ?? ''));
            $expenseName = $description !== ''
                ? explode(' — ', $description)[0]
                : (string) ($row->group_name ?: 'Expense');
            $recorder = trim((string) ($row->recorded_by_name ?? ''));
            if ($recorder === '') {
                $recorder = trim((string) ($row->recorded_by_username ?? ''));
            }

            return [
                'id' => (int) ($row->id ?? 0),
                'expense_date' => $row->expense_date,
                'expense_name' => $expenseName,
                'description' => $description,
                'group_name' => (string) ($row->group_name ?? 'Other'),
                'branch_name' => (string) ($row->branch_name ?? ''),
                'branch_id' => (int) ($row->branch_id ?? 0),
                'expense_amount' => round((float) ($row->expense_amount ?? 0), 2),
                'total_amount' => round((float) ($row->expense_amount ?? 0), 2),
                'invoice_no' => (string) ($row->invoice_no ?? ''),
                'recorded_by' => (int) ($row->recorded_by ?? 0),
                'recorded_by_name' => $recorder !== '' ? $recorder : null,
                'user_name' => $recorder !== '' ? $recorder : null,
            ];
        })->values()->all();

        return [
            'data' => $rows,
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'summary' => [
                'total_amount' => round($totalAmount, 2),
                'by_group' => $byGroup,
                'group_count' => count($byGroup),
            ],
        ];
    }

    public function damages(Request $request)
    {
        return response()->json($this->reportFromView('v_damages_summary', $this->filters($request), [
            'damage_date', 'branch_id', 'product_code', 'stock_location',
        ]));
    }

    public function supplierReturns(Request $request)
    {
        return response()->json($this->reportFromView('v_supplier_returns_detail', $this->filters($request), [
            'return_date', 'branch_id', 'supplier_id', 'product_code',
        ]));
    }

    public function kraReceipts(Request $request)
    {
        // List/print preview fetch full payloads via GET /kra-responses/{id}.
        // Shipping request/response JSON on every list row dominates TTFB.
        $listColumns = [
            'kra_response_id',
            'sale_id',
            'order_no',
            'sale_order_num',
            'pos_order_num',
            'customer_name',
            'receipt_date',
            'receipt_at',
            'sale_date',
            'invoice_number',
            'serial_number',
            'signature_link',
            'kra_timestamp',
            'status',
            'error_message',
            'document_type',
            'is_test',
            'is_live_replay_in_progress',
            'relevant_invoice_number',
            'cashier_id',
            'cashier_name',
            'branch_id',
            'branch_name',
            'channel',
            'order_total',
            'amount_paid',
            'total_vat',
            'organization_id',
        ];

        $payload = $this->reportFromView(
            'v_kra_receipts_replay',
            $this->filters($request),
            [
                'receipt_date',
                'sale_date',
                'branch_id',
                'channel',
                'status',
                'document_type',
                'organization_id',
                'order_no',
                'invoice_number',
            ],
            function ($q) {
                $q->orderByDesc('receipt_at')->orderByDesc('kra_response_id');
            },
            [
                'select' => $listColumns,
                // Footer / KPI money = eTIMS portal uploads only (success + live, not test).
                'lean_summary' => ['order_total', 'amount_paid', 'total_vat'],
                'lean_summary_money_scope' => [
                    'status' => 'success',
                    'is_test' => 0,
                ],
                // Prefer timestamp range so (organization_id, created_at) can be used.
                'prefer_timestamp_date_column' => 'receipt_at',
            ],
        );

        return response()->json($this->annotateKraReceiptsAlreadyCredited($payload));
    }

    /**
     * Flag original invoice rows whose sale already has a successful KRA credit note.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function annotateKraReceiptsAlreadyCredited(array $payload): array
    {
        $data = $payload['data'] ?? null;
        if (! is_array($data) || $data === []) {
            return $payload;
        }

        $saleIds = [];
        foreach ($data as $row) {
            $saleId = (int) (is_array($row)
                ? ($row['sale_id'] ?? 0)
                : (is_object($row) ? ($row->sale_id ?? 0) : 0));
            if ($saleId > 0) {
                $saleIds[] = $saleId;
            }
        }

        $credited = array_flip(app(CreditNoteService::class)->saleIdsWithSuccessfulFiscalCredit($saleIds));

        $payload['data'] = array_map(static function ($row) use ($credited) {
            $arr = is_array($row) ? $row : (array) $row;
            $saleId = (int) ($arr['sale_id'] ?? 0);
            $arr['already_credited'] = $saleId > 0 && isset($credited[$saleId]);

            return $arr;
        }, $data);

        return $payload;
    }

    public function kraComplianceSummary(Request $request)
    {
        return response()->json($this->reportFromView(
            'v_kra_compliance_summary',
            $this->filters($request),
            [
                'receipt_date',
                'branch_id',
                'channel',
                'organization_id',
            ],
            function ($q) {
                $q->orderByDesc('receipt_date')->orderBy('branch_name');
            },
        ));
    }

    public function kraUnfiscalizedSales(Request $request)
    {
        return response()->json($this->reportFromView(
            'v_kra_unfiscalized_sales',
            $this->filters($request),
            [
                'sale_date',
                'branch_id',
                'channel',
                'organization_id',
                'sale_status',
                'payment_status',
                'order_no',
            ],
            function ($q) {
                $q->orderByDesc('sale_at')->orderByDesc('sale_id');
            },
        ));
    }

    public function journalRegister(Request $request)
    {
        return response()->json($this->reportFromView('v_journal_register', $this->filters($request), [
            'entry_date', 'branch_id', 'status', 'reference_type',
        ]));
    }

    public function tillSessions(Request $request)
    {
        return response()->json($this->reportFromView('v_till_session_summary', $this->filters($request), [
            'session_date', 'branch_id', 'cashier_id', 'status', 'till_id',
        ]));
    }

    public function payrollSummary(Request $request)
    {
        return response()->json($this->reportFromView('v_payroll_summary', $this->filters($request), [
            'organization_id', 'status', 'period_code',
        ]));
    }

    public function auditTrail(Request $request)
    {
        $filters = $this->filters($request);
        $q = DB::table('audit_logs');
        $orgId = app(UserAccessService::class)->organizationId($request->user(), $request);
        if ($orgId && SchemaProbe::hasColumn('audit_logs', 'organization_id')) {
            $q->where('organization_id', $orgId);
        }

        foreach (['user_id', 'branch_id', 'table_name', 'action'] as $col) {
            if (! empty($filters[$col])) {
                $q->where($col, $filters[$col]);
            }
        }
        if (! empty($filters['from_date'])) {
            $q->where('created_at', '>=', $filters['from_date']);
        }
        if (! empty($filters['to_date'])) {
            $q->where('created_at', '<=', $filters['to_date'].' 23:59:59');
        }

        return response()->json(
            $q->orderByDesc('id')->paginate(min((int) ($filters['per_page'] ?? 50), 200))
        );
    }

    public function priceList(Request $request)
    {
        $filters = $this->filters($request);
        $perPage = min(max((int) ($filters['per_page'] ?? 50), 1), 200);
        $page = max((int) $request->input('page', 1), 1);

        $rows = $this->buildPriceList($request, $filters, $page, $perPage);
        if (! $this->canViewProductCost($request)) {
            $rows->getCollection()->transform(function ($row) {
                unset($row->last_cost_price, $row->profit_margin_percent);

                return $row;
            });
        }

        return response()->json($rows);
    }

    /**
     * Rich price sheet rows (retail/dozens/wholesale) — preferred over client product crawls.
     */
    public function productPriceSheet(Request $request)
    {
        $filters = $this->filters($request);
        $perPage = min(max((int) ($filters['per_page'] ?? 200), 1), 200);
        $page = max((int) $request->input('page', 1), 1);
        $orgId = app(UserAccessService::class)->organizationId($request->user(), $request);
        abort_if(! $orgId, 403, 'Organization context is required.');

        $query = DB::table('products as p')
            ->leftJoin('uoms as u', 'p.unit_id', '=', 'u.id')
            ->leftJoin('retail_package_settings as r', function ($join): void {
                $join->on('p.id', '=', 'r.product_id')
                    ->on('p.organization_id', '=', 'r.organization_id');
            })
            ->leftJoin('sub_categories as sc', 'p.subcategory_id', '=', 'sc.id')
            ->leftJoin('categories as c', 'sc.category_id', '=', 'c.id')
            ->whereNull('p.deleted_at')
            ->where('p.unit_price', '>', 0)
            ->select([
                'p.product_code',
                'p.product_name',
                'p.style_code',
                'p.size_label',
                'p.unit_price',
                'p.last_cost_price',
                'p.sell_on_retail',
                'p.subcategory_id',
                'p.unit_id',
                'p.stock_in_shop',
                'p.stock_in_store',
                'p.reorder_point',
                'u.uom_type',
                'u.full_name as uom_full_name',
                'u.conversion_factor',
                'u.middle_factor',
                'u.small_packaging_label',
                'u.measure_name',
                'r.max_qty_measure',
                'r.markup_price',
                'r.wholesale_qty_measure',
                'r.wholesale_markup_price',
                'r.min_uom_measure',
                'r.pricing_tiers',
                'sc.subcategory_name',
                'c.category_name',
            ])
            ->orderBy('p.product_name')
            ->orderBy('p.size_label');

        if ($orgId) {
            $query->where('p.organization_id', $orgId);
        }

        if (! empty($filters['branch_id'])) {
            $query->where(function ($branchQuery) use ($filters) {
                $branchQuery->where('p.branch_id', $filters['branch_id'])
                    ->orWhereNull('p.branch_id');
            });
        }

        if ($subcategoryId = ProductCatalogFilterService::resolveSubcategoryFilterId($request)) {
            $query->where('p.subcategory_id', $subcategoryId);
        }

        if ($request->filled('q')) {
            $q = trim((string) $request->input('q'));
            $query->where(function ($inner) use ($q) {
                $inner->where('p.product_name', 'like', "%{$q}%")
                    ->orWhere('p.product_code', 'like', "%{$q}%");
            });
        }

        $stockStatus = strtolower(trim((string) $request->input('stock_status', '')));
        if (in_array($stockStatus, ['in_stock', 'low_stock', 'out_of_stock'], true)) {
            $qtyExpr = '(COALESCE(p.stock_in_shop, 0) + COALESCE(p.stock_in_store, 0))';
            $reorderExpr = 'COALESCE(p.reorder_point, 0)';
            if ($stockStatus === 'out_of_stock') {
                $query->whereRaw("{$qtyExpr} <= 0");
            } elseif ($stockStatus === 'low_stock') {
                $query->whereRaw("{$qtyExpr} > 0")
                    ->whereRaw("{$reorderExpr} > 0")
                    ->whereRaw("{$qtyExpr} <= {$reorderExpr}");
            } else {
                $query->whereRaw("{$qtyExpr} > 0")
                    ->where(function ($inner) use ($qtyExpr, $reorderExpr) {
                        $inner->whereRaw("{$reorderExpr} <= 0")
                            ->orWhereRaw("{$qtyExpr} > {$reorderExpr}");
                    });
            }
        }

        $sheet = app(ProductPriceSheetService::class);
        $retailPricingEnabled = ! $request->boolean('wholesale_only');
        $paginator = $query->paginate($perPage, ['*'], 'page', $page);

        $canViewProductCost = $this->canViewProductCost($request);
        $paginator->getCollection()->transform(function ($row) use ($sheet, $retailPricingEnabled, $canViewProductCost) {
            $uom = (object) [
                'conversion_factor' => $row->conversion_factor,
                'middle_factor' => $row->middle_factor,
                'small_packaging_label' => $row->small_packaging_label,
                'uom_type' => $row->uom_type,
                'full_name' => $row->uom_full_name,
                'measure_name' => $row->measure_name,
            ];
            $retail = [
                'max_qty_measure' => $row->max_qty_measure,
                'markup_price' => $row->markup_price,
                'wholesale_qty_measure' => $row->wholesale_qty_measure,
                'wholesale_markup_price' => $row->wholesale_markup_price,
                'min_uom_measure' => $row->min_uom_measure,
                'pricing_tiers' => $row->pricing_tiers,
            ];
            $built = $sheet->buildRow(
                $row,
                $uom,
                $retail,
                (string) ($row->subcategory_name ?? 'Uncategorized'),
                (string) ($row->category_name ?? 'Uncategorized'),
                $retailPricingEnabled,
            );
            $shop = (float) ($row->stock_in_shop ?? 0);
            $store = (float) ($row->stock_in_store ?? 0);
            $built['stock_qty'] = $shop + $store;
            $built['reorder_point'] = (float) ($row->reorder_point ?? 0);
            if (! $canViewProductCost) {
                unset(
                    $built['unit_cost'],
                    $built['last_cost_price'],
                    $built['wholesale_margin'],
                    $built['retail_margin'],
                );
            }

            return $built;
        });

        return response()->json($paginator);
    }

    private function canViewProductCost(Request $request): bool
    {
        $user = $request->user();

        return (bool) $user?->is_admin
            || (bool) $user?->is_super_admin
            || ($user !== null
                && app(UserPermissionService::class)
                    ->hasPermission($user, 'catalogue.cost_price.view'));
    }

    /** @param array<string, mixed> $values
     *  @return array<string, mixed>
     */
    private function hideCostFields(array $values): array
    {
        foreach (array_keys($values) as $key) {
            if (in_array($key, [
                'last_cost_price',
                'effective_unit_cost',
                'cost_price',
                'unit_cost',
                'shop_cost_value',
                'store_cost_value',
                'total_cost_value',
                'cost_value',
                'stock_value',
                'profit_margin_percent',
                'gross_margin_percent',
                'wholesale_margin',
                'retail_margin',
            ], true)) {
                unset($values[$key]);
            } elseif (is_array($values[$key])) {
                $values[$key] = $this->hideCostFields($values[$key]);
            }
        }

        return $values;
    }

    public function customerStatement(Request $request, int $customerNum)
    {
        $this->assertShopDebtorsEnabled($request);

        return response()->json($this->buildCustomerStatement($request, $customerNum));
    }

    private function assertShopDebtorsEnabled(Request $request): void
    {
        abort_unless(
            ShopDebtorsPermissions::featureEnabled($this->erp->gateForUser($request->user())),
            403,
            'Shop debtors are disabled for this organization.',
        );
    }

    public function returns(Request $request)
    {
        $filters = $this->filters($request);
        if (empty($filters['date_column'])) {
            $filters['date_column'] = 'return_date';
        }

        return response()->json($this->reportFromView('v_customer_returns_detail', $filters, [
            'branch_id',
        ]));
    }

    protected function filters(Request $request): array
    {
        $filters = $request->only([
            'branch_id', 'product_code', 'channel', 'cashier_id', 'customer_num',
            'supplier_id', 'supplier_name', 'route_name', 'sale_date', 'sale_day', 'period',
            'from_date', 'to_date', 'date_column', 'per_page', 'aging_bucket',
            'status', 'document_type', 'payment_status', 'lpo_no', 'organization_id', 'expense_group_id',
            'recorded_by',
            'order_date', 'loading_date', 'receipt_date', 'return_date', 'damage_date',
            'scheduled_date', 'capture_date', 'delivery_date',
            'transfer_date', 'payment_date', 'entry_date', 'session_date', 'method_code',
            'stock_location', 'from_location', 'to_location', 'from_branch_id', 'to_branch_id', 'lpo_status_code',
            'category_id', 'sub_category_id', 'till_id', 'reference_type', 'user_id',
            'table_name', 'action', 'transaction_type', 'location',
        ]);

        $user = $request->user();
        if ($user) {
            $access = app(UserAccessService::class);
            if (empty($filters['branch_id'])) {
                // Branch-limited users default to their own branch.
                if (! $access->isOrgWide($user)) {
                    $branchId = $access->branchId($user);
                    if ($branchId !== null) {
                        $filters['branch_id'] = $branchId;
                    }
                }
            } else {
                // An explicitly requested branch must be authorized: a
                // branch-limited user may only use their own branch (403
                // otherwise), and the branch must belong to the caller's org.
                // Branch ids are globally unique, so skipping this allowed
                // cross-tenant report reads via another org's branch id.
                $requestedBranchId = (int) $filters['branch_id'];
                $resolved = $this->resolveReportBranchId($request, $requestedBranchId);
                if ($resolved !== null) {
                    $access->assertBranchInOrganization($user, $resolved, $request);
                }
                $filters['branch_id'] = $resolved;
            }
        }

        // Stock / catalog reports are point-in-time — skip hot-window defaults.
        $path = $request->path();
        $skipDateGuard = str_contains($path, 'stock-on-hand')
            || str_contains($path, 'stock-valuation')
            || str_contains($path, 'inventory-valuation')
            || str_contains($path, 'low-stock')
            || str_contains($path, 'stock-chain')
            || str_contains($path, 'price-list');

        if (! $skipDateGuard) {
            $defaultDays = null;
            if ($user?->organization_id) {
                $orgId = (int) $user->organization_id;
                $defaultDays = OrganizationCache::remember(
                    $orgId,
                    'reports_default_date_range_days',
                    300,
                    function () use ($orgId) {
                        $org = Organization::query()->find($orgId);
                        if (! $org) {
                            return null;
                        }
                        $gate = app(CapabilityGate::class)->forOrganization($org);
                        $sales = $gate->moduleSettings('sales');

                        return (int) ($sales['reports_default_date_range_days'] ?? 0) ?: null;
                    },
                );
            }

            $filters = ReportDateRangeGuard::enforce($filters, $defaultDays);
        }

        return $filters;
    }

    /**
     * @return array<int, string>
     */
    protected function salesLineUomMaxColumns(): array
    {
        return [
            'uom_name',
            'conversion_factor',
            'small_packaging_label',
            'middle_packaging_label',
            'middle_factor',
            'uom_type',
        ];
    }

    /**
     * Aggregate daily view rows into period totals (date range still filters included sales).
     *
     * @param  array<int, string>  $allowedCols
     * @param  array<int, string>  $groupBy
     * @param  array<int, string>  $sumColumns
     * @param  array<int, string>  $maxColumns
     */
    protected function reportFromViewOverall(
        string $view,
        array $filters,
        array $allowedCols,
        array $groupBy,
        array $sumColumns,
        array $maxColumns = [],
        ?callable $orderBy = null,
    ): array {
        $request = request();
        $orgId = (int) (app(UserAccessService::class)->organizationId($request->user(), $request) ?? 0);
        $fromDate = trim((string) ($filters['from_date'] ?? ''));
        $toDate = trim((string) ($filters['to_date'] ?? ''));

        $build = function () use ($view, $filters, $allowedCols, $groupBy, $sumColumns, $maxColumns, $orderBy): array {
            $filtered = $this->buildFilteredReportViewQuery($view, $filters, $allowedCols);

            $aggregated = DB::query()->fromSub($filtered, 'filtered_daily_rows');
            foreach ($groupBy as $col) {
                if ($this->viewColumnExists($view, $col)) {
                    $aggregated->addSelect($col);
                }
            }
            $effectiveSumColumns = [];
            foreach ($sumColumns as $col) {
                if ($this->viewColumnExists($view, $col)) {
                    $escaped = str_replace('`', '``', $col);
                    $aggregated->selectRaw("SUM(`{$escaped}`) as `{$escaped}`");
                    $effectiveSumColumns[] = $col;
                }
            }
            foreach ($maxColumns as $col) {
                if ($this->viewColumnExists($view, $col)) {
                    $escaped = str_replace('`', '``', $col);
                    $aggregated->selectRaw("MAX(`{$escaped}`) as `{$escaped}`");
                }
            }

            $groupCols = array_values(array_filter(
                $groupBy,
                fn ($col) => $this->viewColumnExists($view, $col),
            ));
            if ($groupCols !== []) {
                $aggregated->groupBy(...$groupCols);
            }

            if ($orderBy) {
                $orderBy($aggregated);
            }

            // Wrap the grouped rows before summarizing. Calling SUM() on a builder that
            // still has GROUP BY makes ->first() return one group (wrong KPI/footer totals).
            // Pass only columns selected above — view may have extra summable fields
            // (e.g. products_sold) that are not projected into this subquery.
            $summary = $this->aggregateFilteredReportSummary(
                DB::query()->fromSub(clone $aggregated, 'overall_period_rows'),
                $view,
                $effectiveSumColumns,
            );
            if (request()->boolean('summary_only')) {
                return [
                    'data' => [],
                    'current_page' => 1,
                    'last_page' => 1,
                    'per_page' => 1,
                    'total' => (int) ($summary['row_count'] ?? 0),
                    'summary' => $summary,
                ];
            }
            $paginator = $this->paginateReportQueryWithKnownTotal(
                $aggregated,
                $filters,
                (int) ($summary['row_count'] ?? 0),
            );

            return array_merge($paginator->toArray(), [
                'summary' => $summary,
            ]);
        };

        // Short TTL for expensive sales-by-* / view aggregates. Invalidated on
        // checkout via reportsDashboardVersion bump (same as dashboard KPIs).
        if ($orgId > 0 && $fromDate !== '' && $toDate !== '') {
            $page = (int) ($filters['page'] ?? $request->input('page', 1));
            $perPage = (int) ($filters['per_page'] ?? $request->input('per_page', 25));
            $cacheKey = sprintf(
                'reports.view:%s:v%d:%s',
                $view,
                OrganizationCache::reportsDashboardVersion($orgId),
                md5(json_encode([
                    $filters,
                    $groupBy,
                    $sumColumns,
                    $maxColumns,
                    $request->input('q'),
                    $request->boolean('summary_only'),
                    $page,
                    $perPage,
                    $request->input('sort'),
                    $request->input('sort_dir'),
                ], JSON_THROW_ON_ERROR)),
            );

            $payload = OrganizationCache::remember($orgId, $cacheKey, 90, $build);

            return $this->enrichReportPayloadWithStyleSize($payload, $orgId);
        }

        return $this->enrichReportPayloadWithStyleSize($build(), $orgId);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function enrichReportPayloadWithStyleSize(array $payload, int $organizationId): array
    {
        return app(ReportProductStyleEnricher::class)->enrichPayload($payload, $organizationId);
    }

    /**
     * @param  array<int, string>  $allowedCols
     * @return Builder
     */
    protected function buildFilteredReportViewQuery(string $view, array $filters, array $allowedCols, array $options = [])
    {
        $request = request();
        $q = DB::table($view);
        $this->scopeReportQueryToOrganization($q, $request, $view, $allowedCols);
        if (isset($options['apply']) && is_callable($options['apply'])) {
            ($options['apply'])($q);
        }

        $filterColumns = $allowedCols;
        if ($this->viewColumnExists($view, 'branch_id') && ! in_array('branch_id', $filterColumns, true)) {
            $filterColumns[] = 'branch_id';
        }

        foreach ($filterColumns as $col) {
            if (isset($filters[$col]) && $filters[$col] !== '') {
                $q->where($col, $filters[$col]);
            }
        }

        $preferTimestamp = (string) ($options['prefer_timestamp_date_column'] ?? '');
        $useTimestampRange = $preferTimestamp !== ''
            && $this->viewColumnExists($view, $preferTimestamp)
            && in_array((string) ($filters['date_column'] ?? ''), ['receipt_date', ''], true);

        if ($useTimestampRange) {
            if (! empty($filters['from_date'])) {
                $q->where($preferTimestamp, '>=', $filters['from_date'].' 00:00:00');
            }
            if (! empty($filters['to_date'])) {
                $q->where($preferTimestamp, '<=', $filters['to_date'].' 23:59:59');
            }
        } else {
            if (! empty($filters['from_date']) && ! empty($filters['date_column'])) {
                $dateColumn = $filters['date_column'];
                if ($this->viewColumnExists($view, $dateColumn)) {
                    $q->where($dateColumn, '>=', $filters['from_date']);
                }
            }
            if (! empty($filters['to_date']) && ! empty($filters['date_column'])) {
                $dateColumn = $filters['date_column'];
                if ($this->viewColumnExists($view, $dateColumn)) {
                    $q->where($dateColumn, '<=', $filters['to_date']);
                }
            }
        }

        if ($search = trim((string) $request->input('q', ''))) {
            $searchable = array_values(array_filter(
                [
                    'product_name', 'product_code', 'customer_name', 'customer_num',
                    'supplier_name', 'cashier_name', 'invoice_number', 'reference_number',
                    'order_no', 'sale_order_num', 'pos_order_num', 'serial_number',
                    'order_total', 'amount_paid',
                ],
                fn ($col) => $this->viewColumnExists($view, $col),
            ));
            if ($searchable !== []) {
                $amountNeedle = $this->normalizeReportAmountSearch($search);
                $q->where(function ($inner) use ($search, $searchable, $amountNeedle) {
                    foreach ($searchable as $i => $col) {
                        $method = $i === 0 ? 'where' : 'orWhere';
                        if (in_array($col, ['order_total', 'amount_paid'], true)) {
                            $escaped = str_replace('`', '``', $col);
                            if ($amountNeedle !== null) {
                                // Exact numeric match — skip CAST(... LIKE) which defeats indexes.
                                $inner->{$method}($col, $amountNeedle);
                            } else {
                                $inner->{$method.'Raw'}("CAST(`{$escaped}` AS CHAR) LIKE ?", ['%'.$search.'%']);
                            }
                        } else {
                            $inner->{$method}($col, 'like', "%{$search}%");
                        }
                    }
                });
            }
        }

        $this->applyProductSubcategoryFilter($q, $request, $view);

        return $q;
    }

    /** Parse a typed report search into a money amount when it looks numeric. */
    protected function normalizeReportAmountSearch(string $search): ?float
    {
        $normalized = str_replace([',', ' ', 'KES', 'kes', 'Ksh', 'ksh'], '', $search);
        $normalized = trim($normalized);
        if ($normalized === '' || ! is_numeric($normalized)) {
            return null;
        }

        return round((float) $normalized, 2);
    }

    protected function reportFromView(
        string $view,
        array $filters,
        array $allowedCols,
        ?callable $orderBy = null,
        array $options = [],
    ): array {
        $q = $this->buildFilteredReportViewQuery($view, $filters, $allowedCols, $options);

        // Full-filter aggregates for KPI / footer cards (not just the current page).
        // Prefer lean COUNT/SUM (no sample-row materialization) — heavy views with
        // JSON columns were paying for limit(1) before every summary.
        $leanSummary = $options['lean_summary'] ?? null;
        if ($leanSummary === null && empty($options['force_sample_summary'])) {
            $leanSummary = $this->summableColumnsForView($view);
        }
        if (is_array($leanSummary)) {
            $summary = $this->aggregateLeanReportSummary(
                clone $q,
                $leanSummary,
                is_array($options['lean_summary_money_scope'] ?? null)
                    ? $options['lean_summary_money_scope']
                    : null,
            );
        } else {
            $summary = $this->aggregateFilteredReportSummary(clone $q, $view);
        }

        if ($orderBy) {
            $orderBy($q);
        }

        $select = $options['select'] ?? null;
        if (is_array($select) && $select !== []) {
            $existing = array_values(array_filter(
                $select,
                fn ($col) => $this->viewColumnExists($view, (string) $col),
            ));
            if ($existing !== []) {
                $q->select($existing);
            }
        }

        $paginator = $this->paginateReportQueryWithKnownTotal(
            $q,
            $filters,
            (int) ($summary['row_count'] ?? 0),
        );

        $payload = array_merge($paginator->toArray(), [
            'summary' => $summary,
        ]);

        $orgId = (int) (app(UserAccessService::class)->organizationId(request()->user(), request()) ?? 0);

        return $this->enrichReportPayloadWithStyleSize($payload, $orgId);
    }

    /**
     * Build a length-aware paginator using a total already computed by the report summary.
     * Avoids Laravel paginate()'s second full-filter COUNT(*) on heavy SQL views.
     *
     * @param  Builder  $query
     * @param  array<string, mixed>  $filters
     */
    protected function paginateReportQueryWithKnownTotal($query, array $filters, int $total): LengthAwarePaginator
    {
        $perPage = min(max(1, (int) ($filters['per_page'] ?? 20)), 200);
        $page = max(1, (int) ($filters['page'] ?? request()->input('page', 1)));
        $total = max(0, $total);

        $items = (clone $query)->forPage($page, $perPage)->get();

        return new LengthAwarePaginator(
            $items,
            $total,
            $perPage,
            $page,
            [
                'path' => request()->url(),
                'query' => request()->query(),
            ],
        );
    }

    /**
     * Cheap COUNT + SUM for known money columns (avoids loading a full sample row
     * that may include large JSON payload columns).
     *
     * When $moneyScope is set (e.g. KRA eTIMS: status=success, is_test=0), money
     * columns and etims_invoice_count use that subset; row_count stays on the full
     * filtered list so pagination is unchanged.
     *
     * @param  Builder  $query
     * @param  list<string>  $sumCols
     * @param  array<string, mixed>|null  $moneyScope
     * @return array<string, float|int>
     */
    protected function aggregateLeanReportSummary($query, array $sumCols, ?array $moneyScope = null): array
    {
        try {
            $query->reorder();
        } catch (\Throwable) {
            // continue
        }

        if (! is_array($moneyScope) || $moneyScope === []) {
            $selects = ['COUNT(*) as row_count'];
            foreach ($sumCols as $col) {
                $escaped = str_replace('`', '``', (string) $col);
                $selects[] = "COALESCE(SUM(`{$escaped}`), 0) as `{$escaped}`";
            }

            $agg = (clone $query)->selectRaw(implode(', ', $selects))->first();
            $summary = [
                'row_count' => (int) ($agg->row_count ?? 0),
            ];
            foreach ($sumCols as $col) {
                $summary[$col] = round((float) ($agg->{$col} ?? 0), 4);
            }

            return $summary;
        }

        // Scoped money totals (KRA eTIMS): list COUNT stays unscoped for pagination.
        $countAgg = (clone $query)->selectRaw('COUNT(*) as row_count')->first();
        $moneyQuery = clone $query;
        foreach ($moneyScope as $column => $value) {
            $moneyQuery->where((string) $column, $value);
        }

        $selects = ['COUNT(*) as etims_invoice_count'];
        foreach ($sumCols as $col) {
            $escaped = str_replace('`', '``', (string) $col);
            $selects[] = "COALESCE(SUM(`{$escaped}`), 0) as `{$escaped}`";
        }

        $agg = $moneyQuery->selectRaw(implode(', ', $selects))->first();
        $summary = [
            'row_count' => (int) ($countAgg->row_count ?? 0),
            'etims_invoice_count' => (int) ($agg->etims_invoice_count ?? 0),
        ];
        foreach ($sumCols as $col) {
            $summary[$col] = round((float) ($agg->{$col} ?? 0), 4);
        }

        return $summary;
    }

    /**
     * Sum numeric/money/qty columns across the full filtered report (before pagination).
     *
     * @param  Builder  $query
     * @param  list<string>|null  $sumColumns  When set (period overall reports), only these
     *                                         projected columns are summed — avoids SUMming
     *                                         view fields that were dropped in a subquery
     *                                         (e.g. products_sold on sales-by-supplier).
     * @return array<string, float|int>
     */
    protected function aggregateFilteredReportSummary($query, string $view, ?array $sumColumns = null): array
    {
        try {
            $query->reorder();
        } catch (\Throwable) {
            // Some builders may not support reorder; continue.
        }

        // Fast path: caller passed the summable columns explicitly (reportFromViewOverall).
        // Skip the sample-row probe — it runs the whole expensive view subquery just to
        // learn column names we already know. Saves ~1 execution of the view per request.
        if ($sumColumns !== null) {
            $sumCols = array_values(array_filter(
                $sumColumns,
                fn (string $col): bool => $this->viewColumnExists($view, $col),
            ));
        } else {
            $sample = (clone $query)->limit(1)->first();
            if (! $sample) {
                return ['row_count' => 0];
            }

            $available = array_map('strval', array_keys((array) $sample));
            $sumCols = array_values(array_filter(
                $this->summableColumnsForView($view),
                fn (string $col): bool => in_array($col, $available, true),
            ));
        }

        $selects = ['COUNT(*) as row_count'];
        foreach ($sumCols as $col) {
            $escaped = str_replace('`', '``', $col);
            $selects[] = "COALESCE(SUM(`{$escaped}`), 0) as `{$escaped}`";
        }

        $agg = (clone $query)->selectRaw(implode(', ', $selects))->first();
        $summary = [
            'row_count' => (int) ($agg->row_count ?? 0),
        ];

        foreach ($sumCols as $col) {
            $summary[$col] = round((float) ($agg->{$col} ?? 0), 4);
        }

        // Derived VAT-friendly nets used by report KPI cards.
        if (isset($summary['total_revenue'], $summary['total_vat'])) {
            $summary['net_ex_vat'] = round((float) $summary['total_revenue'] - (float) $summary['total_vat'], 2);
        }
        if (isset($summary['gross_sales'], $summary['total_vat'])) {
            $summary['net_ex_vat'] = round((float) $summary['gross_sales'] - (float) $summary['total_vat'], 2);
            if (! isset($summary['net_sales'])) {
                $summary['net_sales'] = $summary['net_ex_vat'];
            }
        }
        if (isset($summary['revenue'], $summary['vat'])) {
            $summary['net_ex_vat'] = round((float) $summary['revenue'] - (float) $summary['vat'], 2);
        }
        if (isset($summary['gross'], $summary['vat'])) {
            $summary['net'] = round((float) $summary['gross'] - (float) $summary['vat'], 2);
        }

        // Distinct / header-level KPIs (sums alone are wrong for line-level views).
        if ($view === 'v_open_lpo_lines' && $this->viewColumnExists($view, 'lpo_no')) {
            $summary['lpo_count'] = (int) ((clone $query)
                ->selectRaw('COUNT(DISTINCT `lpo_no`) as `c`')
                ->value('c') ?? 0);
        }

        if ($view === 'v_purchases_by_supplier') {
            if ($this->viewColumnExists($view, 'supplier_id')) {
                $summary['supplier_count'] = (int) ((clone $query)
                    ->selectRaw('COUNT(DISTINCT `supplier_id`) as `c`')
                    ->value('c') ?? 0);
            }
            if ($this->viewColumnExists($view, 'lpo_no') && $this->viewColumnExists($view, 'total_amount')) {
                // total_amount repeats on every line — sum once per LPO header.
                $summary['lpo_total'] = round((float) (DB::query()
                    ->fromSub(
                        (clone $query)
                            ->select('lpo_no', DB::raw('MAX(total_amount) as total_amount'))
                            ->groupBy('lpo_no'),
                        'lpo_headers',
                    )
                    ->selectRaw('COALESCE(SUM(total_amount), 0) as lpo_total')
                    ->value('lpo_total') ?? 0), 2);
                unset($summary['total_amount']);
            }
        }

        if ($view === 'v_expenses_summary') {
            if ($this->viewColumnExists($view, 'expense_group_id')) {
                $summary['group_count'] = (int) ((clone $query)
                    ->selectRaw('COUNT(DISTINCT `expense_group_id`) as `c`')
                    ->value('c') ?? 0);
            } elseif ($this->viewColumnExists($view, 'group_name')) {
                $summary['group_count'] = (int) ((clone $query)
                    ->selectRaw('COUNT(DISTINCT `group_name`) as `c`')
                    ->value('c') ?? 0);
            }
        }

        return $summary;
    }

    protected function isSummableReportColumn(string $column): bool
    {
        $col = strtolower($column);
        if ($col === '' || $col === 'id') {
            return false;
        }
        // Header-level / snapshot / rate fields — summing these across rows is usually wrong.
        if (preg_match('/(^|_)(id|code|uuid|date|day|period|name|status|channel|uom|label|type|alert|bucket|username|email|phone|route|branch|cashier|salesperson|supplier|customer|product|category|subcategory|method|group|location|purpose|notes|comments|reference|unit|price|rate|factor|after|before|opening|closing|expected|available|reorder)(_|$)/', $col)) {
            return false;
        }

        return (bool) preg_match(
            '/amount|total|vat|gross|net|qty|quantity|count|orders|revenue|collected|discount|credit|debit|sales|profit|expense|due|outstanding|variance|float|value|paid|balance|cost|cogs|received|sold|units|items|transactions|line_items|pending|working/',
            $col,
        );
    }

    /**
     * Column names eligible for SUM in report summaries (from information_schema).
     *
     * @return list<string>
     */
    protected function summableColumnsForView(string $view): array
    {
        static $requestCache = [];
        if (isset($requestCache[$view])) {
            return $requestCache[$view];
        }

        $sumCols = Cache::remember(
            "schema.summable:{$view}",
            86400,
            function () use ($view) {
                $names = collect(DB::select(
                    'SELECT column_name AS name
                     FROM information_schema.columns
                     WHERE table_schema = DATABASE() AND table_name = ?',
                    [$view],
                ))->pluck('name')->map(fn ($n) => (string) $n)->all();

                $cols = [];
                foreach ($names as $col) {
                    if ($this->isSummableReportColumn($col)) {
                        $cols[] = $col;
                    }
                }

                return $cols;
            },
        );

        return $requestCache[$view] = $sumCols;
    }

    /** Add ERP-style PO numbers to LPO report rows (open LPO, purchases by supplier). */
    protected function attachLpoDisplayFields($paginatorOrPayload): array
    {
        if ($paginatorOrPayload instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator) {
            $payload = $paginatorOrPayload->toArray();
            $rows = collect($paginatorOrPayload->items());
        } else {
            $payload = is_array($paginatorOrPayload) ? $paginatorOrPayload : [];
            $rows = collect($payload['data'] ?? []);
        }

        $lpoModule = app(LpoModuleService::class);
        $lpoNos = $rows->pluck('lpo_no')->filter()->map(fn ($v) => (int) $v)->unique()->values()->all();

        $lpos = $lpoNos === []
            ? collect()
            : LpoMst::query()
                ->whereIn('lpo_no', $lpoNos)
                ->get(['lpo_no', 'lpo_seq', 'reference_number', 'created_at', 'sent_at'])
                ->keyBy('lpo_no');

        $payload['data'] = $rows->map(function ($row) use ($lpos, $lpoModule) {
            $row = (array) $row;
            $lpoNo = (int) ($row['lpo_no'] ?? 0);
            $lpo = $lpos->get($lpoNo);
            if (! $lpo) {
                return $row;
            }

            $ref = trim((string) ($lpo->reference_number ?? ''));
            $orderDate = $lpo->created_at ?? $lpo->sent_at ?? ($row['order_date'] ?? null);
            $seq = (int) ($lpo->lpo_seq ?? $lpoNo);

            $row['lpo_seq'] = $seq;
            if ($ref !== '') {
                $row['reference_number'] = $ref;
            }
            $row['po_number'] = $ref !== ''
                ? $ref
                : $lpoModule->formatPoNumber($seq, $orderDate);

            return $row;
        })->values()->all();

        return $payload;
    }

    protected function applyProductSubcategoryFilter($query, Request $request, string $view): void
    {
        if (! $subcategoryId = ProductCatalogFilterService::resolveSubcategoryFilterId($request)) {
            return;
        }

        if ($this->viewColumnExists($view, 'sub_category_id')) {
            $query->where('sub_category_id', $subcategoryId);

            return;
        }

        if (! $this->viewColumnExists($view, 'product_code')) {
            return;
        }

        $query->whereIn('product_code', function ($sub) use ($subcategoryId) {
            $sub->select('p.product_code')
                ->from('products as p')
                ->where('p.subcategory_id', $subcategoryId)
                ->whereNull('p.deleted_at');
        });
    }

    /** @param list<string> $allowedCols */
    protected function paginatedStockReport(Request $request, string $view, array $allowedCols)
    {
        $filters = $this->filters($request);
        $q = DB::table($view);
        $this->scopeReportQueryToOrganization($q, $request, $view, $allowedCols);

        foreach ($allowedCols as $col) {
            if (isset($filters[$col]) && $filters[$col] !== '') {
                $q->where($col, $filters[$col]);
            }
        }

        if ($search = trim((string) $request->input('q', ''))) {
            $q->where(function ($inner) use ($search) {
                $inner->where('product_code', 'like', "%{$search}%")
                    ->orWhere('product_name', 'like', "%{$search}%");
            });
        }

        if ($subcategoryId = ProductCatalogFilterService::resolveSubcategoryFilterId($request)) {
            $q->whereIn('product_code', function ($sub) use ($subcategoryId) {
                $sub->select('p.product_code')
                    ->from('products as p')
                    ->where('p.subcategory_id', $subcategoryId)
                    ->whereNull('p.deleted_at');
            });
        }

        if ($location = (string) $request->input('location', '')) {
            if ($location === 'shop') {
                $q->where('shop_quantity', '>', 0);
            } elseif ($location === 'store') {
                $q->where('store_quantity', '>', 0);
            }
        }

        if ($request->boolean('in_stock_only') && $this->viewColumnExists($view, 'total_qty')) {
            $q->where('total_qty', '>', 0);
        }

        $perPage = min((int) $request->input('per_page', 25), 200);

        $summary = $this->aggregateFilteredReportSummary(clone $q, $view);
        $paginator = $q->orderBy('product_name')->paginate($perPage);

        return array_merge($paginator->toArray(), [
            'summary' => $summary,
        ]);
    }

    protected function buildCustomerStatement(Request $request, int $customerNum): array
    {
        $orgId = app(UserAccessService::class)->organizationId($request->user(), $request);
        $invoiceService = app(CustomerInvoiceService::class);

        $customerQuery = Customer::query()
            ->where('customer_num', $customerNum)
            ->whereNull('deleted_at');
        if ($orgId) {
            $customerQuery->where('organization_id', $orgId);
        }
        $customer = $customerQuery->firstOrFail();

        $fromDate = $request->filled('from_date')
            ? (string) $request->input('from_date')
            : now()->subDays(365)->toDateString();
        $toDate = $request->filled('to_date')
            ? (string) $request->input('to_date')
            : now()->toDateString();

        // Sync paid totals only for invoices in the statement window that already have payments.
        CustomerInvoice::query()
            ->where('customer_num', $customerNum)
            ->when($orgId && SchemaProbe::hasColumn('customer_invoices', 'organization_id'), fn ($q) => $q->where('organization_id', $orgId))
            ->whereNull('deleted_at')
            ->whereDate('invoice_date', '>=', $fromDate)
            ->whereDate('invoice_date', '<=', $toDate)
            ->whereExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('customer_invoice_payments as cip')
                    ->whereColumn('cip.customer_invoice_id', 'customer_invoices.id');
            })
            ->limit(200)
            ->get()
            ->each(fn (CustomerInvoice $invoice) => $invoiceService->syncPaidTotalsFromPayments($invoice));

        $customer->refresh();

        $branchName = DB::table('branches')
            ->where('id', $customer->branch_id)
            ->value('branch_name');

        $routeName = $customer->route_id
            ? DB::table('routes')->where('id', $customer->route_id)->value('route_name')
            : null;

        $invoices = DB::table('customer_invoices')
            ->where('customer_num', $customerNum)
            ->when($orgId && SchemaProbe::hasColumn('customer_invoices', 'organization_id'), fn ($q) => $q->where('organization_id', $orgId))
            ->whereNull('deleted_at')
            ->whereDate('invoice_date', '>=', $fromDate)
            ->whereDate('invoice_date', '<=', $toDate)
            ->orderBy('invoice_date')
            ->get();

        $balanceAdjustments = SchemaProbe::hasTable('customer_invoice_adjustments')
            ? DB::table('customer_invoice_adjustments as cia')
                ->leftJoin('customer_invoices as ci', 'ci.id', '=', 'cia.customer_invoice_id')
                ->where('cia.customer_num', $customerNum)
                ->when($orgId, fn ($q) => $q->where('cia.organization_id', $orgId))
                ->whereDate('cia.adjustment_date', '>=', $fromDate)
                ->whereDate('cia.adjustment_date', '<=', $toDate)
                ->orderBy('cia.adjustment_date')
                ->orderBy('cia.id')
                ->select([
                    'cia.id',
                    'cia.customer_invoice_id',
                    'cia.adjustment_type',
                    'cia.amount',
                    'cia.adjustment_date',
                    'cia.description',
                    'ci.invoice_number',
                ])
                ->get()
            : collect();

        $payments = DB::table('customer_invoice_payments as cip')
            ->leftJoin('payment_methods as pm', 'pm.id', '=', 'cip.payment_method_id')
            ->where('cip.customer_num', $customerNum)
            ->when($orgId && SchemaProbe::hasColumn('customer_invoice_payments', 'organization_id'), fn ($q) => $q->where('cip.organization_id', $orgId))
            ->when(
                SchemaProbe::hasColumn('customer_invoice_payments', 'is_account_credit_application'),
                fn ($q) => $q->where('cip.is_account_credit_application', false),
            )
            ->whereDate('cip.date_paid', '>=', $fromDate)
            ->whereDate('cip.date_paid', '<=', $toDate)
            ->orderBy('cip.date_paid')
            ->select([
                'cip.*',
                'pm.method_name as payment_method_name',
                'pm.method_code as payment_method_code',
            ])
            ->get();

        $accountCreditTransactions = SchemaProbe::hasTable('customer_account_credit_transactions')
            ? DB::table('customer_account_credit_transactions')
                ->where('customer_num', $customerNum)
                ->when($orgId, fn ($q) => $q->where('organization_id', $orgId))
                ->when(
                    SchemaProbe::hasColumn('customer_account_credit_transactions', 'source_type'),
                    fn ($q) => $q->where(function ($scope) {
                        $scope->whereNull('source_type')
                            ->orWhere('source_type', '!=', 'spa_deposit');
                    })->whereNotIn(
                        'source_transaction_id',
                        DB::table('customer_account_credit_transactions')
                            ->where('source_type', 'spa_deposit')
                            ->select('id'),
                    ),
                )
                ->whereDate('transaction_date', '>=', $fromDate)
                ->whereDate('transaction_date', '<=', $toDate)
                ->orderBy('transaction_date')
                ->orderBy('id')
                ->get()
            : collect();

        $creditNotes = collect();
        if (SchemaProbe::hasTable('credit_notes')) {
            $creditQuery = DB::table('credit_notes as cn')
                ->where('cn.customer_num', $customerNum)
                ->when($orgId, fn ($q) => $q->where('cn.organization_id', $orgId))
                ->whereDate('cn.credit_date', '>=', $fromDate)
                ->whereDate('cn.credit_date', '<=', $toDate)
                ->orderBy('cn.credit_date')
                ->orderBy('cn.id');

            if (SchemaProbe::hasTable('customer_returns') && SchemaProbe::hasColumn('customer_returns', 'return_kind')) {
                $creditQuery
                    ->leftJoin('customer_returns as cr', 'cr.id', '=', 'cn.customer_return_id')
                    ->where(function ($q) {
                        $q->whereNull('cr.id')
                            ->orWhereNull('cr.return_kind')
                            ->orWhere('cr.return_kind', '!=', 'pos_edit');
                    })
                    ->select([
                        'cn.id',
                        'cn.credit_note_no',
                        'cn.customer_return_id',
                        'cn.sale_id',
                        'cn.customer_num',
                        'cn.credit_date',
                        'cn.total_amount',
                        'cn.refund_method',
                        'cn.reason',
                        'cr.return_no',
                    ]);
            } else {
                $creditQuery->select([
                    'cn.id',
                    'cn.credit_note_no',
                    'cn.customer_return_id',
                    'cn.sale_id',
                    'cn.customer_num',
                    'cn.credit_date',
                    'cn.total_amount',
                    'cn.refund_method',
                    'cn.reason',
                ]);
            }

            $creditNotes = $creditQuery->get();
        }

        $creditSaleIds = $creditNotes->pluck('sale_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
        $invoiceNosBySale = $creditSaleIds === []
            ? collect()
            : DB::table('customer_invoices')
                ->whereIn('sale_id', $creditSaleIds)
                ->whereNull('deleted_at')
                ->orderBy('id')
                ->get(['sale_id', 'invoice_number'])
                ->unique('sale_id')
                ->pluck('invoice_number', 'sale_id');
        $creditNotes = $creditNotes->map(function ($row) use ($invoiceNosBySale) {
            $saleId = $row->sale_id ? (int) $row->sale_id : null;
            $row->invoice_number = $saleId ? ($invoiceNosBySale[$saleId] ?? null) : null;

            return $row;
        });

        $invoices = $this->decorateStatementInvoices($invoices, $invoiceService, $toDate);

        $opening = $this->customerStatementOpeningBalance(
            $customerNum,
            $orgId,
            $fromDate,
            $invoiceService,
        );

        $aging = $this->customerStatementAging($customerNum, $orgId, $toDate, $invoiceService);

        $sales = DB::table('sales')
            ->where('customer_num', $customerNum)
            ->when($orgId, fn ($q) => $q->where('organization_id', $orgId))
            ->where('status', 'completed')
            ->whereDate('completed_at', '>=', $fromDate)
            ->whereDate('completed_at', '<=', $toDate)
            ->orderByDesc('completed_at')
            ->limit(100)
            ->get();

        $totalInvoiced = $invoices->sum(fn ($row) => (float) $row->statement_debit);
        $totalAdjustments = $balanceAdjustments->sum(fn ($row) => (float) $row->amount);
        $totalCredits = $creditNotes->sum(fn ($row) => (float) $row->total_amount);
        $accountCreditPayments = (float) $accountCreditTransactions
            ->where('transaction_type', 'applied')
            ->sum('amount');
        $totalPaid = $payments
            ->reject(fn ($row) => (bool) ($row->is_account_credit_application ?? false))
            ->sum(fn ($row) => (float) $row->amount_paid);
        $accountCreditsReceived = (float) $accountCreditTransactions
            ->where('transaction_type', 'received')
            ->sum('amount');
        $accountCreditsApplied = (float) $accountCreditTransactions
            ->where('transaction_type', 'applied')
            ->sum('amount');
        $availableAccountCredit = SchemaProbe::hasTable('customer_account_credit_transactions')
            ? app(\App\Services\Accounting\CustomerAccountCreditService::class)
                ->availableBalance($orgId ?: (int) $customer->organization_id, $customerNum)
            : 0.0;
        $periodNet = round(
            $opening + $totalInvoiced + $totalAdjustments - $totalCredits - $totalPaid
                - $accountCreditPayments - $accountCreditsReceived + $accountCreditsApplied,
            2,
        );
        $amountDue = round((float) $customer->current_balance - $availableAccountCredit, 2);

        return [
            'customer' => [
                'customer_num' => $customer->customer_num,
                'customer_name' => $customer->customer_name,
                'customer_type' => $customer->customer_type,
                'phone_number' => $customer->phone_number,
                'additional_phone' => $customer->additional_phone,
                'town' => $customer->town,
                'kra_pin' => $customer->kra_pin,
                'terms_of_payment' => $customer->terms_of_payment,
                'credit_limit' => (float) $customer->credit_limit,
                'current_balance' => (float) $customer->current_balance,
                'discount_used_this_cycle' => (bool) $customer->discount_used_this_cycle,
                'available_credit_balance' => $availableAccountCredit,
                'branch_id' => $customer->branch_id,
                'branch_name' => $branchName,
                'route_id' => $customer->route_id,
                'route_name' => $routeName,
            ],
            'invoices' => $invoices->values(),
            'balance_adjustments' => $balanceAdjustments->values(),
            'credit_notes' => $creditNotes->values(),
            'payments' => $payments,
            'account_credit_transactions' => $accountCreditTransactions,
            'sales' => $sales,
            'aging' => $aging,
            'summary' => [
                'total_invoiced' => round($totalInvoiced, 2),
                'total_adjustments' => round($totalAdjustments, 2),
                'total_credits' => round($totalCredits, 2),
                'total_paid' => round($totalPaid, 2),
                'account_credit_payments' => round($accountCreditPayments, 2),
                'account_credits_received' => round($accountCreditsReceived, 2),
                'account_credits_applied' => round($accountCreditsApplied, 2),
                'available_credit_balance' => $availableAccountCredit,
                'opening_balance' => $opening,
                'period_balance' => $periodNet,
                'outstanding_balance' => $amountDue,
                'amount_due' => $amountDue,
                'credit_limit' => (float) $customer->credit_limit,
                'from_date' => $fromDate,
                'to_date' => $toDate,
                'statement_no' => (string) $customer->customer_num,
            ],
        ];
    }

    protected function decorateStatementInvoices(
        $invoices,
        CustomerInvoiceService $invoiceService,
        ?string $adjustmentsThroughDate = null,
    )
    {
        $saleIds = $invoices->pluck('sale_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
        $invoiceIds = $invoices->pluck('id')->map(fn ($id) => (int) $id)->all();
        $adjustmentsByInvoice = $invoiceService->adjustmentTotalsByInvoiceId(
            $invoiceIds,
            $adjustmentsThroughDate,
        );
        $creditsBySale = $invoiceService->statementCreditsBySaleId($saleIds);
        $saleTotals = $saleIds === []
            ? collect()
            : DB::table('sales')->whereIn('id', $saleIds)->pluck('order_total', 'id');

        return $invoices->map(function ($row) use ($invoiceService, $creditsBySale, $saleTotals, $adjustmentsByInvoice) {
            $saleId = $row->sale_id ? (int) $row->sale_id : null;
            $credits = $saleId ? (float) ($creditsBySale[$saleId] ?? 0) : 0.0;
            $adjustments = (float) ($adjustmentsByInvoice[(int) $row->id] ?? 0);
            $netSale = $saleId !== null
                ? (float) ($saleTotals[$saleId] ?? $row->invoice_total)
                : (float) $row->invoice_total;
            $row->return_credit_total = round($credits, 2);
            $row->statement_adjustment_total = round($adjustments, 2);
            $row->statement_debit = $invoiceService->statementDebitForInvoice(
                (float) $row->invoice_total,
                $netSale,
                $credits,
            );

            return $row;
        });
    }

    protected function customerStatementOpeningBalance(
        int $customerNum,
        ?int $orgId,
        string $fromDate,
        CustomerInvoiceService $invoiceService,
    ): float {
        $priorInvoices = DB::table('customer_invoices')
            ->where('customer_num', $customerNum)
            ->when($orgId && SchemaProbe::hasColumn('customer_invoices', 'organization_id'), fn ($q) => $q->where('organization_id', $orgId))
            ->whereNull('deleted_at')
            ->whereDate('invoice_date', '<', $fromDate)
            ->get();
        $priorInvoices = $this->decorateStatementInvoices($priorInvoices, $invoiceService);
        $invoiced = $priorInvoices->sum(fn ($row) => (float) $row->statement_debit);

        $credits = 0.0;
        if (SchemaProbe::hasTable('credit_notes')) {
            $credits = (float) DB::table('credit_notes as cn')
                ->where('cn.customer_num', $customerNum)
                ->when($orgId, fn ($q) => $q->where('cn.organization_id', $orgId))
                ->whereDate('cn.credit_date', '<', $fromDate)
                ->when(
                    SchemaProbe::hasTable('customer_returns') && SchemaProbe::hasColumn('customer_returns', 'return_kind'),
                    function ($q) {
                        $q->leftJoin('customer_returns as cr', 'cr.id', '=', 'cn.customer_return_id')
                            ->where(function ($inner) {
                                $inner->whereNull('cr.id')
                                    ->orWhereNull('cr.return_kind')
                                    ->orWhere('cr.return_kind', '!=', 'pos_edit');
                            });
                    },
                )
                ->sum('cn.total_amount');
        }

        $paid = (float) DB::table('customer_invoice_payments')
            ->where('customer_num', $customerNum)
            ->when($orgId && SchemaProbe::hasColumn('customer_invoice_payments', 'organization_id'), fn ($q) => $q->where('organization_id', $orgId))
            ->whereDate('date_paid', '<', $fromDate)
            ->sum('amount_paid');

        $adjustments = SchemaProbe::hasTable('customer_invoice_adjustments')
            ? (float) DB::table('customer_invoice_adjustments')
                ->where('customer_num', $customerNum)
                ->when($orgId, fn ($q) => $q->where('organization_id', $orgId))
                ->whereDate('adjustment_date', '<', $fromDate)
                ->sum('amount')
            : 0.0;

        $accountCreditBalance = 0.0;
        if (SchemaProbe::hasTable('customer_account_credit_transactions')) {
            $accountCredits = DB::table('customer_account_credit_transactions')
                ->where('customer_num', $customerNum)
                ->when($orgId, fn ($q) => $q->where('organization_id', $orgId))
                ->when(
                    SchemaProbe::hasColumn('customer_account_credit_transactions', 'source_type'),
                    fn ($q) => $q->where(function ($scope) {
                        $scope->whereNull('source_type')
                            ->orWhere('source_type', '!=', 'spa_deposit');
                    })->whereNotIn(
                        'source_transaction_id',
                        DB::table('customer_account_credit_transactions')
                            ->where('source_type', 'spa_deposit')
                            ->select('id'),
                    ),
                )
                ->whereDate('transaction_date', '<', $fromDate)
                ->selectRaw("
                    COALESCE(SUM(CASE WHEN transaction_type = 'received' THEN amount ELSE 0 END), 0) as received,
                    COALESCE(SUM(CASE WHEN transaction_type = 'applied' THEN amount ELSE 0 END), 0) as applied
                ")
                ->first();
            $accountCreditBalance = (float) ($accountCredits->received ?? 0)
                - (float) ($accountCredits->applied ?? 0);
        }

        return round($invoiced + $adjustments - $credits - $paid - $accountCreditBalance, 2);
    }

    protected function customerStatementAging(
        int $customerNum,
        ?int $orgId,
        string $asOf,
        CustomerInvoiceService $invoiceService,
    ): array {
        $buckets = [
            'current' => 0.0,
            'days_1_30' => 0.0,
            'days_31_60' => 0.0,
            'days_61_90' => 0.0,
            'days_90_plus' => 0.0,
        ];

        $open = DB::table('customer_invoices')
            ->where('customer_num', $customerNum)
            ->when($orgId && SchemaProbe::hasColumn('customer_invoices', 'organization_id'), fn ($q) => $q->where('organization_id', $orgId))
            ->whereNull('deleted_at')
            ->whereIn('payment_status', [0, 1])
            ->get();
        $open = $this->decorateStatementInvoices($open, $invoiceService, $asOf);
        $asOfDay = Carbon::parse($asOf)->startOfDay();

        foreach ($open as $row) {
            $remaining = max(
                0,
                round(
                    (float) $row->statement_debit
                    - (float) ($row->amount_paid ?? 0)
                    - (float) ($row->return_credit_total ?? 0)
                    + (float) ($row->statement_adjustment_total ?? 0),
                    2,
                ),
            );
            if ($remaining < 0.01) {
                continue;
            }
            $due = $row->due_date ?: $row->invoice_date;
            $daysPastDue = Carbon::parse($due)->startOfDay()->diffInDays($asOfDay, false);
            if ($daysPastDue <= 0) {
                $buckets['current'] += $remaining;
            } elseif ($daysPastDue <= 30) {
                $buckets['days_1_30'] += $remaining;
            } elseif ($daysPastDue <= 60) {
                $buckets['days_31_60'] += $remaining;
            } elseif ($daysPastDue <= 90) {
                $buckets['days_61_90'] += $remaining;
            } else {
                $buckets['days_90_plus'] += $remaining;
            }
        }

        return [
            'current' => round($buckets['current'], 2),
            'days_1_30' => round($buckets['days_1_30'], 2),
            'days_31_60' => round($buckets['days_31_60'], 2),
            'days_61_90' => round($buckets['days_61_90'], 2),
            'days_90_plus' => round($buckets['days_90_plus'], 2),
            'amount_due' => round(array_sum($buckets), 2),
        ];
    }

    protected function buildPriceList(Request $request, array $filters, int $page, int $perPage)
    {
        $orgId = app(UserAccessService::class)->organizationId($request->user(), $request);
        abort_if(! $orgId, 403, 'Organization context is required.');

        $query = DB::table('products as p')
            ->join('uoms as u', 'p.unit_id', '=', 'u.id')
            ->leftJoin('retail_package_settings as r', function ($join): void {
                $join->on('p.id', '=', 'r.product_id')
                    ->on('p.organization_id', '=', 'r.organization_id');
            })
            ->whereNull('p.deleted_at')
            ->select([
                'p.product_code',
                'p.product_name',
                'p.unit_price',
                'p.last_cost_price',
                'p.sell_on_retail',
                'u.uom_type',
                'u.conversion_factor',
                'u.measure_name',
                'r.max_qty_measure',
                'r.markup_price',
                'r.wholesale_markup_price',
                'r.min_uom_measure',
                'r.pricing_tiers',
            ])
            ->orderBy('p.product_name');

        if ($orgId) {
            $query->where('p.organization_id', $orgId);
        }

        if (! empty($filters['branch_id'])) {
            $query->where(function ($branchQuery) use ($filters) {
                $branchQuery->where('p.branch_id', $filters['branch_id'])
                    ->orWhereNull('p.branch_id');
            });
        }

        if ($subcategoryId = ProductCatalogFilterService::resolveSubcategoryFilterId($request)) {
            $query->where('p.subcategory_id', $subcategoryId);
        }

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);
        $paginator->getCollection()->transform(function ($row) {
            $sell = (float) ($row->unit_price ?? 0);
            $cost = (float) ($row->last_cost_price ?? 0);
            $row->profit_margin_percent = $sell > 0 && $cost > 0
                ? round((($sell - $cost) / $sell) * 100)
                : null;

            return $row;
        });

        return $paginator;
    }

    /** @return list<int> */
    protected function organizationBranchIds(?int $organizationId): array
    {
        if (! $organizationId) {
            return [];
        }

        return DB::table('branches')
            ->where('organization_id', $organizationId)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    protected function organizationHasMultipleBranches(Request $request): bool
    {
        $orgId = app(UserAccessService::class)->organizationId($request->user(), $request);
        if (! $orgId) {
            return false;
        }

        return count($this->organizationBranchIds($orgId)) > 1;
    }

    protected function scopeReportQueryToOrganization($query, Request $request, string $view, array $allowedCols): void
    {
        $orgId = app(UserAccessService::class)->organizationId($request->user(), $request);
        if (! $orgId) {
            return;
        }

        if ($this->viewColumnExists($view, 'organization_id')) {
            $query->where('organization_id', $orgId);

            return;
        }

        if ($this->viewColumnExists($view, 'branch_id')) {
            $this->scopeOrganizationBranches($query, $orgId);

            return;
        }

        if ($view === 'v_sales_by_customer') {
            $query->whereIn('customer_num', function ($sub) use ($orgId) {
                $sub->select('customer_num')
                    ->from('customers')
                    ->where('organization_id', $orgId)
                    ->whereNull('deleted_at');
            });

            return;
        }

        if ($view === 'v_open_lpo_lines' || $view === 'v_purchases_by_supplier') {
            $query->whereIn('supplier_id', function ($sub) use ($orgId) {
                $sub->select('id')
                    ->from('suppliers')
                    ->where('organization_id', $orgId)
                    ->whereNull('deleted_at');
            });

            return;
        }

        if ($view === 'v_route_loading_summary') {
            $query->whereIn('route_name', function ($sub) use ($orgId) {
                $sub->select('route_name')
                    ->from('routes')
                    ->where('organization_id', $orgId);
            });

            return;
        }

        if (in_array('product_code', $allowedCols, true)) {
            $query->whereIn('product_code', function ($sub) use ($orgId) {
                $sub->select('product_code')
                    ->from('products')
                    ->where('organization_id', $orgId)
                    ->whereNull('deleted_at');
            });
        }
    }

    protected function scopeOrganizationBranches($query, int $organizationId, string $branchColumn = 'branch_id'): void
    {
        $query->whereIn($branchColumn, function ($sub) use ($organizationId) {
            $sub->select('id')
                ->from('branches')
                ->where('organization_id', $organizationId);
        });
    }

    protected function applySalesTenantScope($query, ?int $orgId, ?int $branchId, string $alias = ''): void
    {
        $prefix = $alias !== '' ? "{$alias}." : '';
        if ($orgId && SchemaProbe::hasColumn('sales', 'organization_id')) {
            $query->where("{$prefix}organization_id", $orgId);
        }
        $this->applyBranchTenantScope($query, $orgId, $branchId, "{$prefix}branch_id");
    }

    protected function applyBranchTenantScope($query, ?int $orgId, ?int $branchId, string $branchColumn = 'branch_id'): void
    {
        if ($branchId) {
            $query->where($branchColumn, $branchId);
            // Defence in depth: constrain the branch to this org even when an
            // explicit branch is given. Branch ids are globally unique, so a
            // branch-only filter on a table without an organization_id column
            // (e.g. till_float_sessions) would otherwise cross tenants.
            if ($orgId) {
                $this->scopeOrganizationBranches($query, $orgId, $branchColumn);
            }

            return;
        }

        if ($orgId) {
            $this->scopeOrganizationBranches($query, $orgId, $branchColumn);
        }
    }

    protected function viewColumnExists(string $view, string $column): bool
    {
        static $requestCache = [];

        $key = "{$view}.{$column}";
        if (array_key_exists($key, $requestCache)) {
            return $requestCache[$key];
        }

        // Persist across prefork workers — information_schema probes were 10–30× per report.
        $requestCache[$key] = (bool) Cache::remember(
            "schema.col:{$view}.{$column}",
            86400,
            fn () => collect(DB::select(
                'SELECT 1 FROM information_schema.columns
                 WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?
                 LIMIT 1',
                [$view, $column],
            ))->isNotEmpty(),
        );

        return $requestCache[$key];
    }

    protected function resolveReportBranchId(Request $request, ?int $requestedBranchId = null): ?int
    {
        $access = app(UserAccessService::class);
        $limitedBranch = $access->branchId($request->user());
        if ($limitedBranch !== null) {
            if ($requestedBranchId !== null && (int) $requestedBranchId !== $limitedBranch) {
                abort(403, 'You can only view reports for your assigned branch.');
            }

            return $limitedBranch;
        }

        return $requestedBranchId !== null ? (int) $requestedBranchId : null;
    }

    /**
     * Resolve and authorize the branch filter for stock/inventory report
     * endpoints whose services read branch_id directly from the request.
     *
     * Returns the branch id the caller is allowed to see (their own branch when
     * branch-limited, the requested branch for an org-wide user, or null for the
     * all-branches view). Aborts 403 when a branch-limited user requests another
     * branch, or when an explicit branch is not in the caller's organization.
     * Branch ids are globally unique, so skipping this let a user read another
     * tenant's inventory by passing that branch's id.
     */
    protected function authorizedStockBranchId(Request $request): ?int
    {
        $requested = $request->filled('branch_id') ? (int) $request->input('branch_id') : null;
        $resolved = $this->resolveReportBranchId($request, $requested);
        if ($resolved !== null && $request->user()) {
            app(UserAccessService::class)->assertBranchInOrganization($request->user(), $resolved, $request);
        }

        return $resolved;
    }

    /**
     * Aggregate till session cash movements for EOD expected cash.
     *
     * @param  array<int, object|array>  $sessions
     * @return array{in: float, out: float}
     */
    protected function sumSessionCashMovements(array $sessions): array
    {
        $in = 0.0;
        $out = 0.0;

        foreach ($sessions as $session) {
            $raw = is_array($session)
                ? ($session['cash_movements'] ?? null)
                : ($session->cash_movements ?? null);
            $movements = is_string($raw) ? json_decode($raw, true) : $raw;
            if (! is_array($movements)) {
                continue;
            }

            foreach ($movements as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $amount = (float) ($row['amount'] ?? 0);
                if ($amount <= 0) {
                    continue;
                }
                if (($row['type'] ?? '') === 'pay_in') {
                    $in += $amount;
                } else {
                    // drop, pay_out, and any other withdrawal from the till
                    $out += $amount;
                }
            }
        }

        return ['in' => $in, 'out' => $out];
    }

    /**
     * @param  array<int, object|array>  $sessions
     * @return list<array{payment_type: string, amount: float}>
     */
    protected function sumSessionFloatBreakdown(array $sessions): array
    {
        $totals = [];

        foreach ($sessions as $session) {
            $raw = is_array($session)
                ? ($session['float_breakdown'] ?? null)
                : ($session->float_breakdown ?? null);
            $decoded = is_string($raw) ? json_decode($raw, true) : $raw;

            foreach ($this->normalizeFloatBreakdownEntries(is_array($decoded) ? $decoded : []) as $entry) {
                $type = $entry['payment_type'];
                $totals[$type] = ($totals[$type] ?? 0) + (float) $entry['new_float'];
            }
        }

        $rows = [];
        foreach ($totals as $type => $amount) {
            if ($amount <= 0) {
                continue;
            }
            $rows[] = [
                'payment_type' => $type,
                'amount' => round($amount, 2),
            ];
        }

        usort($rows, fn (array $a, array $b) => strcmp($a['payment_type'], $b['payment_type']));

        return $rows;
    }

    /** @param  mixed  $breakdown */
    protected function normalizeFloatBreakdownEntries($breakdown): array
    {
        if (! is_array($breakdown) || $breakdown === []) {
            return [];
        }

        if (array_is_list($breakdown)) {
            return array_values(array_filter(array_map(function ($entry) {
                if (! is_array($entry)) {
                    return null;
                }

                return [
                    'new_float' => (float) ($entry['new_float'] ?? 0),
                    'payment_type' => strtoupper((string) ($entry['payment_type'] ?? 'CASH')),
                ];
            }, $breakdown)));
        }

        $entries = [];
        foreach ($breakdown as $type => $amount) {
            if (is_numeric($amount)) {
                $entries[] = [
                    'new_float' => (float) $amount,
                    'payment_type' => strtoupper((string) $type),
                ];
            }
        }

        return $entries;
    }

    /**
     * COGS must use the same package-unit cost basis as stock valuation:
     * product last cost, else latest purchase receipt, else zero — then
     * (base_qty / conversion_factor) × unit_cost.
     */
    protected function soldLineCogsSumSql(?string $receiptAlias = null): string
    {
        $unitCost = app(StockValuationService::class)
            ->effectiveUnitCostExpression('p', '', $receiptAlias);

        return StockCostCalculation::costValueSqlExpression(
            'si.quantity',
            "({$unitCost})",
            'uom',
        );
    }
}
