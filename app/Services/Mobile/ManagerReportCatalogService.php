<?php

namespace App\Services\Mobile;

use App\Http\Controllers\Api\V1\Operations\ReportController;
use App\Models\Branch;
use App\Models\User;
use App\Services\Auth\UserPermissionService;
use App\Services\Erp\CapabilityGate;
use Illuminate\Http\Request;

class ManagerReportCatalogService
{
    /** @var list<string> */
    private const POS_REPORT_KEYS = [
        'eod-cashier',
        'eod-report',
        'till-sessions',
        'discount-summary',
        'payment-collection',
        'vat-collected',
    ];

    /** @var list<string> */
    private const DISTRIBUTION_REPORT_KEYS = [
        'mobile-route-sales',
        'dispatch-trips',
        'vehicle-trip-loads',
        'driver-trip-loads',
        'trip-cash-settlement',
        'pod-compliance',
        'driver-deliveries',
    ];

    /** @var list<string> */
    private const FINANCE_REPORT_KEYS = [
        'profit-loss', 'profit-loss-by-product', 'profit-loss-gl', 'trial-balance', 'balance-sheet',
        'cash-flow', 'general-ledger', 'accounts-payable', 'expenses',
        'journal-register', 'subledger-reconciliation', 'accounts-receivable',
        'invoice-payments', 'credit-outstanding',
    ];

    /** @var list<string> */
    private const HR_REPORT_KEYS = [
        'leave-balance', 'attendance-register', 'lateness-list', 'payroll-summary', 'statutory-deductions', 'bank-transfer',
        'nssf-remittance', 'other-deductions', 'cash-advances',
        'staff-turnover', 'headcount', 'contract-expiry', 'hr-dashboard-kpi',
    ];

    /** @var list<string> */
    private const MOBILE_EXCLUDED_REPORT_KEYS = [
        'stock-reservations',
        // Duplicate of eod-report — manager app uses one End of Day screen with cashier filter.
        'eod-cashier',
        // Compliance suite stays on web ERP (KRA receipts + audit trail).
        'kra-receipts',
        'kra-compliance-summary',
        'kra-unfiscalized-sales',
        'audit-trail',
    ];

    /** @var list<string> */
    private const INVENTORY_REPORT_KEYS = [
        'items-currently-in-stock', 'low-stock', 'stock-movement', 'stock-chain',
        'stock-valuation', 'stock-transfers',
        'branch-stock-transfers', 'returns', 'price-list', 'stock-on-hand',
        'damages',
    ];

    /** @var list<string> */
    private const SALES_REPORT_KEYS = [
        'sales-by-product', 'sales-by-supplier', 'sales-by-user', 'sales-by-customer',
        'sales-by-channel', 'daily-sales', 'sales-pipeline', 'category-sales',
    ];

    /** @var list<string> */
    private const MULTI_BRANCH_REPORT_KEYS = [
        'branch-stock-transfers',
    ];

    /** @var list<string> */
    private const CUSTOMER_REPORT_KEYS = [
        'customer-statement', 'ar-aging', 'credit-outstanding', 'top-debtors',
        'accounts-receivable', 'invoice-payments',
    ];

    /** @var list<string> */
    private const HOSPITALITY_REPORT_KEYS = [
        'hospitality-kpi-occupancy',
        'hospitality-occupancy',
        'hospitality-arrivals-departures',
        'hospitality-folio-balances',
        'hospitality-room-revenue',
        'hospitality-manager-flash',
        'hospitality-fnb-checks',
        'hospitality-fnb-by-outlet',
        'hospitality-fnb-by-hour',
        'hospitality-fnb-by-category',
        'hospitality-open-checks',
        'hospitality-voids',
        'hospitality-eod-cashier',
        'hospitality-profit-loss',
        'hospitality-consumption-variance',
    ];

    /** @var list<string> */
    public const FEATURED_KEYS = [
        'daily-sales',
        'eod-report',
        'items-currently-in-stock',
        'profit-loss',
        'top-debtors',
        'stock-movement',
        'vat-collected',
        'till-sessions',
        'expenses',
    ];

    /** @var array<string, string> */
    private const PERMISSION_BY_KEY = [
        'sales-by-product' => 'reports.sales_by_product.view',
        'sales-by-supplier' => 'reports.sales_by_supplier.view',
        'sales-by-user' => 'reports.sales_by_user.view',
        'sales-by-customer' => 'reports.sales_by_customer.view',
        'sales-by-channel' => 'reports.sales_by_channel.view',
        'daily-sales' => 'reports.daily_sales.view',
        'sales-pipeline' => 'reports.sales_pipeline.view',
        'category-sales' => 'reports.category_sales.view',
        'mobile-route-sales' => 'reports.mobile_route_sales.view',
        'dispatch-trips' => 'reports.dispatch_trips.view',
        'vehicle-trip-loads' => 'reports.vehicle_trip_loads.view',
        'driver-trip-loads' => 'reports.driver_trip_loads.view',
        'trip-cash-settlement' => 'reports.trip_cash_settlement.view',
        'pod-compliance' => 'reports.pod_compliance.view',
        'driver-deliveries' => 'reports.driver_deliveries.view',
        'customer-statement' => 'reports.customer_statement.view',
        'ar-aging' => 'reports.ar_aging.view',
        'credit-outstanding' => 'reports.credit_outstanding.view',
        'top-debtors' => 'reports.top_debtors.view',
        'accounts-receivable' => 'accounting.accounts_receivable.view',
        'invoice-payments' => 'reports.invoice_payments.view',
        'items-currently-in-stock' => 'reports.stock_on_hand.view',
        'stock-on-hand' => 'reports.stock_on_hand.view',
        'low-stock' => 'reports.low_stock.view',
        'stock-movement' => 'reports.stock_movement.view',
        'stock-chain' => 'reports.stock_chain.view',
        'stock-valuation' => 'reports.stock_valuation.view',
        'stock-transfers' => 'reports.stock_transfers.view',
        'branch-stock-transfers' => 'reports.branch_stock_transfers.view',
        'returns' => 'reports.returns.view',
        'price-list' => 'reports.price_list.view',
        'open-lpo' => 'reports.open_lpo.view',
        'purchases-by-supplier' => 'reports.purchases_by_supplier.view',
        'stock-receipts' => 'reports.stock_receipts.view',
        'supplier-returns' => 'reports.supplier_returns.view',
        'damages' => 'reports.damages.view',
        'eod-cashier' => 'reports.eod_cashier.view',
        'eod-report' => 'reports.eod_report.view',
        'till-sessions' => 'reports.till_sessions.view',
        'discount-summary' => 'reports.discount_summary.view',
        'payment-collection' => 'reports.payment_collection.view',
        'vat-collected' => 'reports.vat_collected.view',
        'profit-loss' => 'reports.profit_loss.view',
        'profit-loss-by-product' => 'reports.profit_loss_by_product.view',
        'profit-loss-gl' => 'accounting.profit_loss.view',
        'trial-balance' => 'accounting.trial_balance.view',
        'balance-sheet' => 'accounting.balance_sheet.view',
        'cash-flow' => 'accounting.cash_flow.view',
        'general-ledger' => 'accounting.general_ledger.view',
        'accounts-payable' => 'accounting.accounts_payable.view',
        'expenses' => 'reports.expenses.view',
        'journal-register' => 'reports.journal_register.view',
        'subledger-reconciliation' => 'reports.subledger_reconciliation.view',
        'leave-balance' => 'hr.leave.view',
        'attendance-register' => 'hr.attendance.view',
        'lateness-list' => 'hr.attendance.view',
        'payroll-summary' => 'reports.payroll_summary.view',
        'statutory-deductions' => 'hr.payroll.view',
        'bank-transfer' => 'hr.payroll.view',
        'nssf-remittance' => 'hr.payroll.view',
        'other-deductions' => 'hr.payroll.view',
        'cash-advances' => 'hr.cash_advances.view',
        'staff-turnover' => 'hr.employees.view',
        'headcount' => 'hr.employees.view',
        'contract-expiry' => 'hr.employees.view',
        'hr-dashboard-kpi' => 'hr.employees.view',
        'hospitality-kpi-occupancy' => 'hospitality.reports.view',
        'hospitality-occupancy' => 'hospitality.reports.view',
        'hospitality-arrivals-departures' => 'hospitality.reports.view',
        'hospitality-folio-balances' => 'hospitality.reports.view',
        'hospitality-room-revenue' => 'hospitality.reports.view',
        'hospitality-manager-flash' => 'hospitality.reports.view',
        'hospitality-fnb-checks' => 'hospitality.reports.view',
        'hospitality-fnb-by-outlet' => 'hospitality.reports.view',
        'hospitality-fnb-by-hour' => 'hospitality.reports.view',
        'hospitality-fnb-by-category' => 'hospitality.reports.view',
        'hospitality-open-checks' => 'hospitality.reports.view',
        'hospitality-voids' => 'hospitality.reports.view',
        'hospitality-eod-cashier' => 'hospitality.reports.view',
        'hospitality-profit-loss' => 'hospitality.reports.view',
        'hospitality-consumption-variance' => 'hospitality.reports.view',
    ];

    /** @var list<array{id: string, title: string, description: string, keys: list<string>}> */
    private const CATEGORY_DEFS = [
        [
            'id' => 'sales',
            'title' => 'Sales Reports',
            'description' => 'Track revenue, transactions, and sales performance',
            'keys' => [
                'sales-by-product', 'sales-by-supplier', 'sales-by-user', 'sales-by-customer',
                'sales-by-channel', 'daily-sales', 'sales-pipeline', 'category-sales',
            ],
        ],
        [
            'id' => 'distribution',
            'title' => 'Distribution Reports',
            'description' => 'Route sales, trips, and delivery performance',
            'keys' => [
                'mobile-route-sales', 'dispatch-trips', 'vehicle-trip-loads', 'driver-trip-loads',
                'trip-cash-settlement', 'pod-compliance', 'driver-deliveries',
            ],
        ],
        [
            'id' => 'customers',
            'title' => 'Customers & Receivables',
            'description' => 'Customer balances, aging, and collections',
            'keys' => [
                'customer-statement', 'ar-aging', 'credit-outstanding', 'top-debtors',
                'accounts-receivable', 'invoice-payments',
            ],
        ],
        [
            'id' => 'inventory',
            'title' => 'Inventory Reports',
            'description' => 'Stock levels, movement, and valuation',
            'keys' => [
                'items-currently-in-stock', 'low-stock', 'stock-movement', 'stock-chain',
                'stock-valuation', 'stock-transfers',
                'branch-stock-transfers', 'returns', 'price-list',
            ],
        ],
        [
            'id' => 'purchases',
            'title' => 'Purchases Reports',
            'description' => 'Supplier purchases, LPOs, and returns',
            'keys' => [
                'open-lpo', 'purchases-by-supplier', 'stock-receipts',
                'supplier-returns', 'damages',
            ],
        ],
        [
            'id' => 'pos',
            'title' => 'POS Reports',
            'description' => 'Cashier sessions, till floats, and POS metrics',
            'keys' => [
                'eod-cashier', 'eod-report', 'till-sessions', 'discount-summary',
                'payment-collection', 'vat-collected',
            ],
        ],
        [
            'id' => 'finance',
            'title' => 'Finance & Accounting',
            'description' => 'P&L, balance sheet, ledger, and expenses',
            'keys' => [
                'profit-loss', 'profit-loss-by-product', 'profit-loss-gl', 'trial-balance', 'balance-sheet',
                'cash-flow', 'general-ledger', 'accounts-payable', 'expenses',
                'journal-register', 'subledger-reconciliation',
            ],
        ],
        [
            'id' => 'hr',
            'title' => 'Payroll & workforce',
            'description' => 'Leave, payroll, headcount, and workforce analytics',
            'keys' => [
                'leave-balance', 'payroll-summary', 'statutory-deductions', 'bank-transfer',
                'nssf-remittance', 'other-deductions', 'cash-advances',
                'staff-turnover', 'headcount', 'contract-expiry', 'hr-dashboard-kpi',
            ],
        ],
        [
            'id' => 'hospitality',
            'title' => 'Hospitality',
            'description' => 'Rooms, folios, arrivals, and Hotel POS F&B',
            'keys' => [
                'hospitality-kpi-occupancy', 'hospitality-occupancy', 'hospitality-arrivals-departures',
                'hospitality-folio-balances', 'hospitality-room-revenue', 'hospitality-manager-flash',
                'hospitality-fnb-checks', 'hospitality-fnb-by-outlet', 'hospitality-fnb-by-hour',
                'hospitality-fnb-by-category', 'hospitality-open-checks', 'hospitality-voids',
                'hospitality-eod-cashier', 'hospitality-profit-loss', 'hospitality-consumption-variance',
            ],
        ],
    ];

    public function __construct(
        protected UserPermissionService $permissions,
    ) {}

    /** @return array<string, mixed> */
    public function catalogForUser(User $user, CapabilityGate $gate): array
    {
        $orgId = (int) ($user->organization_id ?? 0);
        if ($orgId <= 0) {
            return $this->buildCatalogForUser($user, $gate);
        }

        $capsVersion = \App\Services\Cache\OrganizationCache::capabilitiesVersion($orgId);

        return \App\Services\Cache\OrganizationCache::remember(
            $orgId,
            sprintf('mgr_report_catalog:v%d:u%d', $capsVersion, (int) $user->id),
            3600,
            fn () => $this->buildCatalogForUser($user, $gate),
        );
    }

    /** @return array<string, mixed> */
    protected function buildCatalogForUser(User $user, CapabilityGate $gate): array
    {
        $request = Request::create('/api/v1/reports/', 'GET');
        $request->setUserResolver(fn () => $user);
        $rawCatalog = app(ReportController::class)->catalog($request)->getData(true);

        $byKey = [];
        foreach ($rawCatalog as $group => $items) {
            if ($group === 'filters' || ! is_array($items)) {
                continue;
            }
            foreach ($items as $item) {
                if (! is_array($item) || empty($item['key'])) {
                    continue;
                }
                $byKey[(string) $item['key']] = $item;
            }
        }

        $multiBranch = $this->organizationHasMultipleBranches($user);

        $visibleKeys = [];
        foreach ($byKey as $key => $item) {
            if (in_array($key, self::MOBILE_EXCLUDED_REPORT_KEYS, true)) {
                continue;
            }
            if (! $this->reportVisibleForOrg($key, $gate, $multiBranch)) {
                continue;
            }
            if (! $this->userCanViewReport($user, $key, $gate)) {
                continue;
            }
            $visibleKeys[$key] = $this->formatReportItem($key, $item);
        }

        $categories = [];
        foreach (self::CATEGORY_DEFS as $def) {
            $reports = [];
            foreach ($def['keys'] as $key) {
                if (isset($visibleKeys[$key])) {
                    $reports[] = $visibleKeys[$key];
                }
            }
            if ($reports === []) {
                continue;
            }
            $categories[] = [
                'id' => $def['id'],
                'title' => $def['title'],
                'description' => $def['description'],
                'reports' => $reports,
            ];
        }

        $featured = [];
        foreach (self::FEATURED_KEYS as $key) {
            if (isset($visibleKeys[$key])) {
                $featured[] = $visibleKeys[$key];
            }
        }

        $categorizedKeys = [];
        foreach ($categories as $category) {
            foreach ($category['reports'] as $report) {
                $categorizedKeys[(string) $report['key']] = true;
            }
        }

        $otherReports = [];
        foreach ($visibleKeys as $key => $item) {
            if (! isset($categorizedKeys[$key])) {
                $otherReports[] = $item;
            }
        }

        if ($otherReports !== []) {
            $categories[] = [
                'id' => 'other',
                'title' => 'More reports',
                'description' => 'Additional reports available for your organization',
                'reports' => $otherReports,
            ];
        }

        return [
            'categories' => $categories,
            'featured' => $featured,
            'report_count' => count($visibleKeys),
            'organization_id' => (int) $user->organization_id,
        ];
    }

    protected function userCanViewReport(User $user, string $key, CapabilityGate $gate): bool
    {
        if ($user->is_admin) {
            return true;
        }

        $permission = self::PERMISSION_BY_KEY[$key] ?? 'reports.hub.view';

        return $this->permissions->hasPermission($user, $permission, $gate);
    }

    protected function reportVisibleForOrg(
        string $key,
        CapabilityGate $gate,
        bool $multiBranch,
    ): bool {
        if (in_array($key, self::MULTI_BRANCH_REPORT_KEYS, true) && ! $multiBranch) {
            return false;
        }

        if (in_array($key, self::POS_REPORT_KEYS, true) && ! $gate->enabled('sales.pos')) {
            return false;
        }

        if (in_array($key, self::DISTRIBUTION_REPORT_KEYS, true) && ! $gate->distributionOpsEnabled()) {
            return false;
        }

        if ($key === 'mobile-route-sales' && ! $gate->mobileSalesEnabled()) {
            return false;
        }

        if (in_array($key, self::FINANCE_REPORT_KEYS, true) && ! $gate->enabled('accounting')) {
            return false;
        }

        if (in_array($key, self::HR_REPORT_KEYS, true) && ! $gate->enabled('hr_payroll')) {
            return false;
        }

        if (in_array($key, self::INVENTORY_REPORT_KEYS, true) && ! $gate->enabled('inventory')) {
            return false;
        }

        if (in_array($key, ['open-lpo', 'purchases-by-supplier', 'supplier-returns'], true)
            && ! $gate->enabled('customers_suppliers')) {
            return false;
        }

        if (in_array($key, self::CUSTOMER_REPORT_KEYS, true) && ! $gate->enabled('customers_suppliers')) {
            return false;
        }

        if (in_array($key, self::SALES_REPORT_KEYS, true) && ! $gate->enabled('sales.backend')) {
            return false;
        }

        if ($key === 'kra-receipts' && ! $gate->enabled('accounting')) {
            return false;
        }

        if ($key === 'audit-trail' && ! $gate->enabled('admin')) {
            return false;
        }

        if (
            (str_starts_with($key, 'hospitality-') || in_array($key, self::HOSPITALITY_REPORT_KEYS, true))
            && ! $this->hospitalityReportsEnabled($gate)
        ) {
            return false;
        }

        return true;
    }

    protected function hospitalityReportsEnabled(CapabilityGate $gate): bool
    {
        return $gate->enabled('hospitality.reports')
            || $gate->enabled('hospitality.backend')
            || $gate->enabled('hospitality.bar_pos');
    }

    /** @param  array<string, mixed>  $item */
    protected function formatReportItem(string $key, array $item): array
    {
        $path = (string) ($item['path'] ?? "/reports/{$key}");
        $apiPath = ltrim($path, '/');
        $mobileParams = [];

        if ($key === 'items-currently-in-stock') {
            $apiPath = 'reports/stock-on-hand';
        } elseif ($key === 'customer-statement') {
            $apiPath = 'reports/customers/{customerNum}/statement';
            $mobileParams = [
                [
                    'key' => 'customer_num',
                    'label' => 'Customer',
                    'type' => 'customer_search',
                    'required' => true,
                ],
            ];
        } elseif (str_contains($apiPath, '{')) {
            $apiPath = '';
        } elseif (! str_starts_with($apiPath, 'reports/')) {
            $apiPath = "reports/{$key}";
        }

        return [
            'key' => $key,
            'label' => (string) ($item['label'] ?? $key),
            'path' => $path,
            'api_path' => $apiPath,
            'mobile_supported' => $apiPath !== '',
            'mobile_params' => $mobileParams,
        ];
    }

    protected function organizationHasMultipleBranches(User $user): bool
    {
        if (! $user->organization_id) {
            return false;
        }

        return Branch::query()
            ->where('organization_id', $user->organization_id)
            ->count() > 1;
    }
}
