<?php

namespace App\Services\Ai;

use App\Models\Organization;
use App\Models\User;
use App\Services\Ai\Concerns\BuildsBiToolSlices;
use App\Services\Ai\Concerns\BuildsExtendedInsightSlices;
use App\Services\Auth\UserAccessService;
use App\Services\Inventory\LowStockReportService;
use App\Services\Pos\TillReportMetrics;
use App\Services\Sales\CentrixSalesScope;
use App\Support\EffectiveSaleDate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Bounded JSON slices for AI insights (no unbounded dumps).
 */
class AiInsightDataBuilder
{
    use BuildsBiToolSlices;
    use BuildsExtendedInsightSlices;

    public const MAX_REPORT_ROWS = 80;

    public function __construct(
        protected LowStockReportService $lowStock,
        protected AiQtyLabelEnricher $qtyLabels,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>|null  $summary
     * @return array<string, mixed>
     */
    public function reportSlice(
        Organization $organization,
        User $user,
        string $reportKey,
        array $filters = [],
        array $rows = [],
        ?array $summary = null,
    ): array {
        $capped = array_slice($rows, 0, self::MAX_REPORT_ROWS);

        return [
            'type' => 'report_analyze',
            'report_key' => $reportKey,
            'organization' => $organization->org_name ?? $organization->name,
            'filters' => $filters,
            'summary' => $summary,
            'row_count' => count($rows),
            'rows_sample' => $capped,
            'note' => count($rows) > self::MAX_REPORT_ROWS
                ? 'Only the first '.self::MAX_REPORT_ROWS.' rows were included.'
                : null,
        ];
    }

    /** @return array<string, mixed> */
    public function stockPulseSlice(Organization $organization, User $user, int $lookbackDays = 14): array
    {
        $lookbackDays = max(1, min(90, $lookbackDays));
        $orgId = (int) $organization->id;
        $branchId = (int) ($user->branch_id ?? 0);

        $request = Request::create('/reports/low-stock', 'GET', [
            'per_page' => 40,
            'page' => 1,
            ...( $branchId > 0 ? ['branch_id' => $branchId] : []),
        ]);
        $request->setUserResolver(fn () => $user);

        // Scope to the user's own branch (null for org-wide). The service no
        // longer reads branch_id from the request, so the authorized branch must
        // be passed explicitly here.
        $authorizedBranchId = app(UserAccessService::class)->branchId($user);
        $lowStock = $this->lowStock->paginate($request, $orgId, $authorizedBranchId);
        $lowRows = array_slice($lowStock['data'] ?? [], 0, 30);
        $lowRows = $this->qtyLabels->enrichProductRows($orgId, array_map(
            function (array $row) {
                $row['qty'] = (float) ($row['total_quantity'] ?? $row['total_base_units'] ?? 0);

                return $row;
            },
            array_map(fn ($row) => is_array($row) ? $row : (array) $row, $lowRows),
        ));
        $from = now()->subDays($lookbackDays)->toDateString();
        $to = now()->toDateString();
        $movers = $this->topProductSales($orgId, $from, $to, 20);

        $inStockQuery = DB::table('products')
            ->where('organization_id', $orgId)
            ->whereNull('deleted_at')
            ->whereRaw('(COALESCE(stock_in_shop,0) + COALESCE(stock_in_store,0)) > 0')
            ->orderByDesc(DB::raw('COALESCE(stock_in_shop,0) + COALESCE(stock_in_store,0)'))
            ->limit(40);

        $inStockRows = $inStockQuery
            ->get(['product_code', 'product_name', 'stock_in_shop', 'stock_in_store', 'unit_price', 'last_cost_price'])
            ->map(fn ($p) => [
                'product_code' => $p->product_code,
                'product_name' => $p->product_name,
                'stock_in_shop' => (float) $p->stock_in_shop,
                'stock_in_store' => (float) $p->stock_in_store,
                'stock_on_hand' => (float) $p->stock_in_shop + (float) $p->stock_in_store,
                'qty' => (float) $p->stock_in_shop + (float) $p->stock_in_store,
                'unit_price' => (float) ($p->unit_price ?? 0),
                'last_cost_price' => (float) ($p->last_cost_price ?? 0),
            ])
            ->all();
        $inStockRows = $this->qtyLabels->enrichProductRows($orgId, $inStockRows);

        $branchName = null;
        if ($branchId > 0 && Schema::hasTable('branches')) {
            $branchName = DB::table('branches')
                ->where('organization_id', $orgId)
                ->where('id', $branchId)
                ->value('branch_name');
        }
        $branchCount = Schema::hasTable('branches')
            ? (int) DB::table('branches')
                ->where('organization_id', $orgId)
                ->when(Schema::hasColumn('branches', 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'))
                ->count()
            : 1;

        return [
            'type' => 'stock_pulse',
            'organization' => $organization->org_name ?? $organization->name,
            'branch_name' => $branchName ? (string) $branchName : null,
            'multi_branch' => $branchCount > 1,
            'lookback_days' => $lookbackDays,
            'from_date' => $from,
            'to_date' => $to,
            'in_stock_count' => count($inStockRows),
            'in_stock_items' => $inStockRows,
            'answer_tip' => 'For "which items are in stock / still have stock / what\'s on the shelf": '
                .'answer from in_stock_items with a Product | Qty markdown table using product_name + qty_label (or stock_on_hand_label). '
                .'Do NOT list low_stock_items as the answer to "in stock" — those are zero/reorder alerts. '
                .'Mention branch_name only when multi_branch is true; never show branch_id.',
            'low_stock_count' => (int) ($lowStock['total'] ?? count($lowRows)),
            'low_stock_items' => $lowRows,
            'fast_movers' => $movers,
            'actions_hint' => [
                ['label' => 'Open current stock', 'href' => '/inventory/stock'],
                ['label' => 'Open stock on hand', 'href' => '/reports/stock-on-hand'],
                ['label' => 'Open low stock report', 'href' => '/reports/low-stock'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function salesSummaryForPeriod(Organization $organization, User $user, string $from, string $to): array
    {
        $orgId = (int) $organization->id;
        $branchId = app(UserAccessService::class)->branchId($user);
        $gross = 0.0;
        $transactions = 0;

        if ($this->viewExists('v_sales_by_channel')) {
            $query = DB::table('v_sales_by_channel')
                ->where('organization_id', $orgId)
                ->whereBetween('sale_date', [$from, $to]);
            if ($branchId !== null) {
                $query->where('branch_id', $branchId);
            }
            $gross = round((float) $query->sum('gross_sales'), 2);
            $transactions = (int) (clone $query)->sum('order_count');
        } elseif ($this->viewExists('v_daily_sales')) {
            $query = DB::table('v_daily_sales')
                ->where('organization_id', $orgId)
                ->whereBetween('sale_day', [$from, $to]);
            if ($branchId !== null) {
                $query->where('branch_id', $branchId);
            }
            $gross = round((float) $query->sum('gross'), 2);
            $transactions = (int) (clone $query)->sum('orders');
        } elseif (Schema::hasTable('sales')) {
            $saleDateSql = CentrixSalesScope::reportSaleDateSql('s');
            $query = DB::table('sales as s')
                ->where('s.organization_id', $orgId)
                ->whereRaw(CentrixSalesScope::reportPipelineStatusSql('s.status'))
                ->where('s.archived', 0)
                ->whereRaw("{$saleDateSql} BETWEEN ? AND ?", [$from, $to])
                ->whereRaw(CentrixSalesScope::legacyExcludeSql('s'));
            if ($branchId !== null) {
                $query->where('s.branch_id', $branchId);
            }
            $gross = round((float) (clone $query)->sum('s.order_total'), 2);
            $transactions = (int) (clone $query)->count();
        }

        return [
            'from_date' => $from,
            'to_date' => $to,
            'gross_sales' => $gross,
            'net_sales' => $gross,
            'transactions' => $transactions,
            'date_basis' => 'placed_date',
        ];
    }

    /**
     * Sales totals grouped by cashier for a date range (org-scoped).
     *
     * @return array<string, mixed>
     */
    public function salesByCashierForPeriod(
        Organization $organization,
        User $user,
        string $from,
        string $to,
        ?int $cashierId = null,
        ?string $cashierName = null,
    ): array {
        $orgId = (int) $organization->id;
        $branchId = app(UserAccessService::class)->branchId($user);
        $cashierFilter = $this->resolveCashierFilter($orgId, $cashierId, $cashierName);
        if (($cashierFilter['error'] ?? false) === true) {
            return array_merge([
                'from_date' => $from,
                'to_date' => $to,
                'cashiers' => [],
                'currency' => 'KES',
                'date_basis' => 'placed_date',
            ], $cashierFilter);
        }

        $resolvedCashierId = $cashierFilter['cashier_id'] ?? null;
        $cashiers = [];
        $saleDateSql = CentrixSalesScope::reportSaleDateSql('s');
        $tillMetrics = app(TillReportMetrics::class);
        $fullyPaidSql = $tillMetrics->collectedSalesSql('s.');

        if (Schema::hasTable('sales')) {
            $query = DB::table('sales as s')
                ->leftJoin('users as u', 'u.id', '=', 's.cashier_id')
                ->where('s.organization_id', $orgId)
                ->whereRaw(CentrixSalesScope::reportPipelineStatusSql('s.status'))
                ->where('s.archived', 0)
                ->whereNotNull('s.cashier_id')
                ->whereRaw("{$saleDateSql} BETWEEN ? AND ?", [$from, $to])
                ->whereRaw(CentrixSalesScope::legacyExcludeSql('s'));
            if ($branchId !== null) {
                $query->where('s.branch_id', $branchId);
            }
            if ($resolvedCashierId !== null) {
                $query->where('s.cashier_id', $resolvedCashierId);
            }

            $cashiers = $query
                ->selectRaw(
                    's.cashier_id, '
                    ."COALESCE(u.full_name, u.username, CONCAT('User #', s.cashier_id)) as cashier_name, "
                    .'ROUND(COALESCE(SUM(s.order_total), 0), 2) as gross_sales, '
                    .'ROUND(COALESCE(SUM(s.order_total - s.total_vat), 0), 2) as net_sales, '
                    .'ROUND(COALESCE(SUM(s.total_vat), 0), 2) as total_vat, '
                    .'ROUND(COALESCE(SUM(LEAST(GREATEST(COALESCE(s.amount_paid, 0), 0), GREATEST(COALESCE(s.order_total, 0), 0))), 0), 2) as amount_collected, '
                    .'ROUND(COALESCE(SUM(GREATEST(COALESCE(s.order_total, 0) - COALESCE(s.amount_paid, 0), 0)), 0), 2) as unpaid_sales, '
                    ."ROUND(COALESCE(SUM(CASE WHEN {$fullyPaidSql} THEN s.order_total ELSE 0 END), 0), 2) as fully_paid_sales, "
                    .'COUNT(DISTINCT s.id) as transactions, '
                    .'COALESCE(SUM(CASE WHEN COALESCE(s.amount_paid, 0) > 0.01 THEN 1 ELSE 0 END), 0) as collected_order_count, '
                    .'COALESCE(SUM(CASE WHEN GREATEST(COALESCE(s.order_total, 0) - COALESCE(s.amount_paid, 0), 0) > 0.01 THEN 1 ELSE 0 END), 0) as unpaid_order_count, '
                    ."COALESCE(SUM(CASE WHEN {$fullyPaidSql} THEN 1 ELSE 0 END), 0) as fully_paid_transactions"
                )
                ->groupBy('s.cashier_id', 'u.full_name', 'u.username')
                ->orderByDesc('gross_sales')
                ->limit(50)
                ->get()
                ->map(fn ($row) => [
                    'cashier_id' => $row->cashier_id !== null ? (int) $row->cashier_id : null,
                    'cashier_name' => (string) $row->cashier_name,
                    'gross_sales' => round((float) $row->gross_sales, 2),
                    'net_sales' => round((float) $row->net_sales, 2),
                    'total_vat' => round((float) $row->total_vat, 2),
                    'amount_collected' => round((float) $row->amount_collected, 2),
                    'unpaid_sales' => round((float) $row->unpaid_sales, 2),
                    'fully_paid_sales' => round((float) $row->fully_paid_sales, 2),
                    'transactions' => (int) $row->transactions,
                    'collected_order_count' => (int) $row->collected_order_count,
                    'unpaid_order_count' => (int) $row->unpaid_order_count,
                    'fully_paid_transactions' => (int) $row->fully_paid_transactions,
                ])
                ->all();
        }

        $channelBreakdown = [];
        if ($resolvedCashierId !== null && Schema::hasTable('sales')) {
            $channelQuery = DB::table('sales as s')
                ->where('s.organization_id', $orgId)
                ->whereRaw(CentrixSalesScope::reportPipelineStatusSql('s.status'))
                ->where('s.archived', 0)
                ->where('s.cashier_id', $resolvedCashierId)
                ->whereRaw("{$saleDateSql} BETWEEN ? AND ?", [$from, $to])
                ->whereRaw(CentrixSalesScope::legacyExcludeSql('s'));
            if ($branchId !== null) {
                $channelQuery->where('s.branch_id', $branchId);
            }
            $channelBreakdown = $channelQuery
                ->selectRaw(
                    's.channel, '
                    .'ROUND(COALESCE(SUM(s.order_total), 0), 2) as gross_sales, '
                    .'ROUND(COALESCE(SUM(LEAST(GREATEST(COALESCE(s.amount_paid, 0), 0), GREATEST(COALESCE(s.order_total, 0), 0))), 0), 2) as amount_collected, '
                    .'ROUND(COALESCE(SUM(GREATEST(COALESCE(s.order_total, 0) - COALESCE(s.amount_paid, 0), 0)), 0), 2) as unpaid_sales, '
                    ."ROUND(COALESCE(SUM(CASE WHEN {$fullyPaidSql} THEN s.order_total ELSE 0 END), 0), 2) as fully_paid_sales, "
                    .'COUNT(DISTINCT s.id) as transactions'
                )
                ->groupBy('s.channel')
                ->orderByDesc('gross_sales')
                ->get()
                ->map(fn ($row) => [
                    'channel' => (string) ($row->channel ?? ''),
                    'gross_sales' => round((float) $row->gross_sales, 2),
                    'amount_collected' => round((float) $row->amount_collected, 2),
                    'unpaid_sales' => round((float) $row->unpaid_sales, 2),
                    'fully_paid_sales' => round((float) $row->fully_paid_sales, 2),
                    'transactions' => (int) $row->transactions,
                ])
                ->all();
        }

        $matchedUsername = null;
        if ($resolvedCashierId !== null) {
            $matchedUsername = User::query()->where('id', $resolvedCashierId)->value('username');
        }

        return [
            'from_date' => $from,
            'to_date' => $to,
            'cashiers' => $this->presentCashiersForAi($cashiers),
            'channels' => $channelBreakdown,
            'currency' => 'KES',
            'date_basis' => 'placed_date',
            'date_field' => EffectiveSaleDate::columnExists() ? 'effective_sale_date' : 'DATE(created_at)',
            'cashier_filter' => $cashierFilter['label'] ?? null,
            'matched_username' => $matchedUsername !== null && $matchedUsername !== ''
                ? (string) $matchedUsername
                : null,
            'branch_scope' => $branchId !== null ? 'askers_branch_only' : 'all_branches',
            'note' => 'Same placed-date basis as Sales by User and Sales Orders (effective_sale_date / created_at). '
                .'gross_sales = all pipeline order totals (incl. unpaid/credit). '
                .'amount_collected = money taken including partial tenders; collected_order_count = orders with any payment. '
                .'unpaid_sales = remaining balances (zero-paid + partial remainders); unpaid_order_count = orders still owed. '
                .'fully_paid_sales = order totals only where amount_paid covers the order (closer to till X/Z ORDTTL). '
                .'Quote these from the tool — never invent. Identify cashiers by username/name only.',
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $cashiers
     * @return list<array<string, mixed>>
     */
    protected function presentCashiersForAi(array $cashiers): array
    {
        $ids = collect($cashiers)
            ->pluck('cashier_id')
            ->filter(fn ($id) => $id !== null && (int) $id > 0)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $users = $ids === []
            ? collect()
            : User::query()->whereIn('id', $ids)->get(['id', 'username', 'full_name'])->keyBy('id');

        return collect($cashiers)->map(function (array $row) use ($users) {
            $id = isset($row['cashier_id']) ? (int) $row['cashier_id'] : null;
            $user = $id ? $users->get($id) : null;
            $username = $user?->username;
            $name = (string) ($row['cashier_name'] ?? '');
            if ($name === '' && $user) {
                $name = trim((string) ($user->full_name ?: $user->username));
            }

            return array_filter([
                'username' => $username !== null && $username !== '' ? (string) $username : null,
                'cashier_name' => $name !== '' ? $name : null,
                'gross_sales' => $row['gross_sales'] ?? null,
                'net_sales' => $row['net_sales'] ?? null,
                'total_vat' => $row['total_vat'] ?? null,
                'amount_collected' => $row['amount_collected'] ?? null,
                'unpaid_sales' => $row['unpaid_sales'] ?? null,
                'fully_paid_sales' => $row['fully_paid_sales'] ?? null,
                'transactions' => $row['transactions'] ?? null,
                'collected_order_count' => $row['collected_order_count'] ?? null,
                'unpaid_order_count' => $row['unpaid_order_count'] ?? null,
                'fully_paid_transactions' => $row['fully_paid_transactions'] ?? null,
            ], fn ($v) => $v !== null && $v !== '');
        })->values()->all();
    }

    /**
     * @return array{cashier_id?: int|null, label?: string, error?: bool, message?: string, candidates?: list<array<string, mixed>>}
     */
    protected function resolveCashierFilter(int $organizationId, ?int $cashierId, ?string $cashierName): array
    {
        if ($cashierId !== null && $cashierId > 0) {
            $user = User::query()
                ->where('organization_id', $organizationId)
                ->where('id', $cashierId)
                ->first();
            if (! $user) {
                return [
                    'error' => true,
                    'message' => "No cashier found with id {$cashierId} in this organization.",
                ];
            }

            return [
                'cashier_id' => $cashierId,
                'label' => trim((string) ($user->full_name ?: $user->username)).' (@'.$user->username.')',
            ];
        }

        $name = trim((string) $cashierName);
        if ($name === '') {
            return [];
        }

        $needle = mb_strtolower($name);

        // Prefer exact username / full name so "CHEGE" does not pick a longer LIKE match.
        $exact = User::query()
            ->where('organization_id', $organizationId)
            ->where(function ($query) use ($needle) {
                $query->whereRaw('LOWER(username) = ?', [$needle])
                    ->orWhereRaw('LOWER(full_name) = ?', [$needle]);
            })
            ->orderBy('username')
            ->limit(5)
            ->get(['id', 'full_name', 'username']);

        if ($exact->count() === 1) {
            $match = $exact->first();

            return [
                'cashier_id' => (int) $match->id,
                'label' => trim((string) ($match->full_name ?: $match->username)).' (@'.$match->username.')',
            ];
        }
        if ($exact->count() > 1) {
            return AiNearMissHelper::ambiguous(
                $name,
                $exact->map(fn (User $row) => [
                    'label' => trim((string) ($row->full_name ?: $row->username)),
                    'username' => (string) $row->username,
                    'cashier_name' => trim((string) ($row->full_name ?: $row->username)),
                ])->all(),
                'cashier',
            );
        }

        $matches = User::query()
            ->where('organization_id', $organizationId)
            ->where(function ($query) use ($needle) {
                $query->whereRaw('LOWER(full_name) LIKE ?', ['%'.$needle.'%'])
                    ->orWhereRaw('LOWER(username) LIKE ?', ['%'.$needle.'%']);
            })
            ->orderBy('full_name')
            ->limit(10)
            ->get(['id', 'full_name', 'username']);

        // Among fuzzy matches, prefer a username that equals the needle when unique.
        $usernameExactAmongLike = $matches->filter(
            fn (User $row) => mb_strtolower((string) $row->username) === $needle
        );
        if ($usernameExactAmongLike->count() === 1) {
            $match = $usernameExactAmongLike->first();

            return [
                'cashier_id' => (int) $match->id,
                'label' => trim((string) ($match->full_name ?: $match->username)).' (@'.$match->username.')',
            ];
        }

        if ($matches->isEmpty()) {
            $relaxed = User::query()
                ->where('organization_id', $organizationId)
                ->where(function ($query) use ($name) {
                    foreach (AiNearMissHelper::tokens($name) as $token) {
                        if (mb_strlen($token) < 3) {
                            continue;
                        }
                        $like = '%'.$token.'%';
                        $query->orWhereRaw('LOWER(full_name) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(username) LIKE ?', [$like]);
                    }
                })
                ->orderBy('full_name')
                ->limit(10)
                ->get(['id', 'full_name', 'username']);

            if ($relaxed->isEmpty()) {
                return AiNearMissHelper::noExact(
                    $name,
                    null,
                    [],
                    [['label' => 'Sales by user', 'path' => '/reports/sales-by-user']],
                    'Check the cashier username or full name in Users.',
                );
            }

            $ranked = $relaxed->map(function (User $row) use ($name) {
                $label = trim((string) ($row->full_name ?: $row->username));

                return [
                    'label' => $label,
                    'reason' => AiNearMissHelper::matchReason($name, $label),
                    'score' => AiNearMissHelper::scoreNameMatch($name, $label),
                    'username' => (string) $row->username,
                ];
            })->sortByDesc('score')->values()->all();

            ['closest' => $closest, 'alternatives' => $alternatives] = AiNearMissHelper::splitRankedMatches($ranked);

            return AiNearMissHelper::noExact(
                $name,
                $closest,
                $alternatives,
                [['label' => 'Sales by user', 'path' => '/reports/sales-by-user']],
                'Reply with the exact username or full name.',
            );
        }

        if ($matches->count() === 1) {
            $match = $matches->first();

            return [
                'cashier_id' => (int) $match->id,
                'label' => trim((string) ($match->full_name ?: $match->username)).' (@'.$match->username.')',
            ];
        }

        return AiNearMissHelper::ambiguous(
            $name,
            $matches->map(fn (User $row) => [
                'label' => trim((string) ($row->full_name ?: $row->username)),
                'username' => (string) $row->username,
                'cashier_name' => trim((string) ($row->full_name ?: $row->username)),
            ])->all(),
            'cashier',
        );
    }

    /** @return array<string, mixed> */
    public function salesBriefSlice(Organization $organization, User $user, int $lookbackDays = 7): array
    {
        $lookbackDays = max(1, min(90, $lookbackDays));
        $orgId = (int) $organization->id;
        $from = now()->subDays($lookbackDays)->toDateString();
        $to = now()->toDateString();
        $prevFrom = now()->subDays($lookbackDays * 2)->toDateString();
        $prevTo = now()->subDays($lookbackDays + 1)->toDateString();

        $currentTotal = $this->salesTotal($orgId, $from, $to);
        $previousTotal = $this->salesTotal($orgId, $prevFrom, $prevTo);
        $daily = $this->dailySales($orgId, $from, $to, 14);
        $topProducts = $this->topProductSales($orgId, $from, $to, 15);
        $topCustomers = $this->topCustomerSales($orgId, $from, $to, 10);
        $unpaid = $this->unpaidSnapshot($orgId);

        return [
            'type' => 'sales_brief',
            'organization' => $organization->org_name ?? $organization->name,
            'lookback_days' => $lookbackDays,
            'from_date' => $from,
            'to_date' => $to,
            'sales_total' => $currentTotal,
            'previous_period_total' => $previousTotal,
            'change_pct' => $previousTotal > 0
                ? round((($currentTotal - $previousTotal) / $previousTotal) * 100, 1)
                : null,
            'daily_sales' => $daily,
            'top_products' => $topProducts,
            'top_customers' => $topCustomers,
            'unpaid' => $unpaid,
            'actions_hint' => [
                ['label' => 'Sales by product', 'href' => '/reports/sales-by-product'],
                ['label' => 'AR aging', 'href' => '/reports/ar-aging'],
                ['label' => 'Mobile orders', 'href' => '/sales/orders/queues/mobile'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function dashboardCards(Organization $organization, User $user): array
    {
        $orgId = (int) $organization->id;
        $today = now()->toDateString();
        $yesterday = now()->subDay()->toDateString();
        $weekAgo = now()->subDays(7)->toDateString();

        $request = Request::create('/reports/low-stock', 'GET', ['per_page' => 1, 'page' => 1]);
        $request->setUserResolver(fn () => $user);
        // Scope to the user's own branch (null for org-wide) — the service no
        // longer derives the branch from the request.
        $authorizedBranchId = app(UserAccessService::class)->branchId($user);
        $low = $this->lowStock->paginate($request, $orgId, $authorizedBranchId);
        // LowStockReportService returns a Laravel paginator array with a
        // top-level `total`, not meta.total — the old key always read 0.
        $lowCount = (int) ($low['total'] ?? 0);

        $yesterdaySales = $this->salesTotal($orgId, $yesterday, $yesterday);
        $weekSales = $this->salesTotal($orgId, $weekAgo, $today);
        $unpaid = $this->unpaidSnapshot($orgId);

        return [
            'cards' => [
                [
                    'id' => 'low_stock',
                    'label' => 'Below reorder',
                    'value' => $lowCount,
                    'hint' => $lowCount === 1 ? '1 SKU needs attention' : "{$lowCount} SKUs need attention",
                    'href' => '/reports/low-stock',
                    'insight_type' => 'stock_pulse',
                ],
                [
                    'id' => 'yesterday_sales',
                    'label' => 'Yesterday sales',
                    'value' => $yesterdaySales,
                    'hint' => 'KES '.number_format($yesterdaySales, 2),
                    'href' => '/reports/daily-sales',
                    'insight_type' => 'sales_brief',
                ],
                [
                    'id' => 'week_sales',
                    'label' => 'Last 7 days sales',
                    'value' => $weekSales,
                    'hint' => 'KES '.number_format($weekSales, 2),
                    'href' => '/reports/daily-sales',
                    'insight_type' => 'sales_brief',
                ],
                [
                    'id' => 'unpaid',
                    'label' => 'Unpaid / partial orders',
                    'value' => (int) ($unpaid['order_count'] ?? 0),
                    'hint' => 'KES '.number_format((float) ($unpaid['balance_due'] ?? 0), 2).' due',
                    'href' => '/sales/orders/queues/pending_payment',
                    'insight_type' => 'debtors_brief',
                ],
                [
                    'id' => 'exceptions',
                    'label' => 'Morning radar',
                    'value' => 'Scan',
                    'hint' => 'Low stock, unpaid, discounts, voids',
                    'href' => '/reports',
                    'insight_type' => 'exception_radar',
                ],
            ],
        ];
    }

    /** @return list<array<string, mixed>> */
    protected function topProductSales(int $organizationId, string $from, string $to, int $limit): array
    {
        if (! $this->viewExists('v_sales_by_product')) {
            return [];
        }

        $rows = DB::table('v_sales_by_product')
            ->where('organization_id', $organizationId)
            ->whereBetween('sale_date', [$from, $to])
            ->selectRaw('product_code, product_name, SUM(qty_sold) as qty, SUM(total_revenue) as amount')
            ->groupBy('product_code', 'product_name')
            ->orderByDesc('amount')
            ->limit($limit)
            ->get()
            ->map(fn ($row) => [
                'product_code' => $row->product_code,
                'product_name' => $row->product_name,
                'qty' => (float) $row->qty,
                'amount' => round((float) $row->amount, 2),
            ])
            ->all();

        return $this->withQtyLabels($organizationId, $rows);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    protected function withQtyLabels(
        int $organizationId,
        array $rows,
        string $qtyKey = 'qty',
        string $labelKey = 'qty_label',
    ): array {
        return $this->qtyLabels->enrichProductRows($organizationId, $rows, $qtyKey, $labelKey);
    }

    /** @return list<array<string, mixed>> */
    protected function topCustomerSales(int $organizationId, string $from, string $to, int $limit): array
    {
        // Prefer live sales aggregation when the customer view has no date dimension.
        if (Schema::hasTable('sales')) {
            return DB::table('sales')
                ->leftJoin('customers', function ($join) use ($organizationId) {
                    $join->on('customers.customer_num', '=', 'sales.customer_num')
                        ->where('customers.organization_id', '=', $organizationId);
                })
                ->where('sales.organization_id', $organizationId)
                ->whereNotIn('sales.status', ['cancelled', 'draft', 'held', 'expired'])
                ->whereRaw('DATE(COALESCE(sales.completed_at, sales.created_at)) BETWEEN ? AND ?', [$from, $to])
                ->selectRaw('sales.customer_num, COALESCE(customers.customer_name, sales.customer_num) as customer_name, SUM(sales.order_total) as amount, COUNT(*) as orders')
                ->groupBy('sales.customer_num', 'customers.customer_name')
                ->orderByDesc('amount')
                ->limit($limit)
                ->get()
                ->map(fn ($row) => [
                    'customer_num' => $row->customer_num,
                    'customer_name' => $row->customer_name,
                    'amount' => round((float) $row->amount, 2),
                    'orders' => (int) $row->orders,
                ])
                ->all();
        }

        if (! $this->viewExists('v_sales_by_customer')) {
            return [];
        }

        return DB::table('v_sales_by_customer')
            ->where('organization_id', $organizationId)
            ->orderByDesc('total_purchased')
            ->limit($limit)
            ->get()
            ->map(fn ($row) => [
                'customer_num' => $row->customer_num,
                'customer_name' => $row->customer_name,
                'amount' => round((float) ($row->total_purchased ?? 0), 2),
                'orders' => (int) ($row->total_orders ?? 0),
            ])
            ->all();
    }

    /** @return list<array<string, mixed>> */
    protected function dailySales(int $organizationId, string $from, string $to, int $limit): array
    {
        if (! $this->viewExists('v_daily_sales')) {
            return [];
        }

        return DB::table('v_daily_sales')
            ->where('organization_id', $organizationId)
            ->whereBetween('sale_day', [$from, $to])
            ->selectRaw('sale_day as sale_date, SUM(orders) as order_count, SUM(gross) as order_total')
            ->groupBy('sale_day')
            ->orderByDesc('sale_day')
            ->limit($limit)
            ->get()
            ->map(fn ($row) => [
                'sale_date' => $row->sale_date,
                'order_count' => (int) ($row->order_count ?? 0),
                'order_total' => round((float) ($row->order_total ?? 0), 2),
            ])
            ->all();
    }

    protected function salesTotal(int $organizationId, string $from, string $to): float
    {
        if ($this->viewExists('v_daily_sales')) {
            return round((float) DB::table('v_daily_sales')
                ->where('organization_id', $organizationId)
                ->whereBetween('sale_day', [$from, $to])
                ->sum('gross'), 2);
        }

        return round((float) DB::table('sales')
            ->where('organization_id', $organizationId)
            ->whereNotIn('status', ['cancelled', 'draft', 'held', 'expired'])
            ->whereRaw('DATE(COALESCE(completed_at, created_at)) BETWEEN ? AND ?', [$from, $to])
            ->sum('order_total'), 2);
    }

    /** @return array{order_count: int, balance_due: float} */
    protected function unpaidSnapshot(int $organizationId): array
    {
        $rows = DB::table('sales')
            ->where('organization_id', $organizationId)
            ->whereNotIn('status', ['cancelled', 'draft', 'held', 'expired'])
            ->whereRaw('(COALESCE(order_total, 0) - COALESCE(amount_paid, 0)) > 0.01')
            ->selectRaw('COUNT(*) as order_count, COALESCE(SUM(GREATEST(order_total - amount_paid, 0)), 0) as balance_due')
            ->first();

        return [
            'order_count' => (int) ($rows->order_count ?? 0),
            'balance_due' => round((float) ($rows->balance_due ?? 0), 2),
        ];
    }

    protected function viewExists(string $view): bool
    {
        static $cache = [];
        if (array_key_exists($view, $cache)) {
            return $cache[$view];
        }

        try {
            $schema = DB::getDatabaseName();
            $cache[$view] = DB::table('information_schema.views')
                ->where('table_schema', $schema)
                ->where('table_name', $view)
                ->exists();
        } catch (\Throwable) {
            $cache[$view] = false;
        }

        return $cache[$view];
    }
}
