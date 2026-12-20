<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\UserAccessService;
use App\Services\Erp\OrderWorkflowService;
use App\Services\Inventory\SalesRepStockAllocationService;
use App\Services\Inventory\StockCostCalculation;
use App\Services\Inventory\StockValuationService;
use App\Services\Sales\CentrixSalesScope;
use App\Support\EffectiveSaleDate;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class IntermediarySettlementController extends Controller
{
    public function __construct(
        protected SalesRepStockAllocationService $allocations,
        protected UserAccessService $access,
    ) {}

    public function summary(Request $request)
    {
        $actor = $request->user();
        $this->allocations->assertEnabled($actor);
        $filters = $request->validate([
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'user_id' => ['nullable', 'integer', 'min:1'],
            'from_date' => ['nullable', 'date_format:Y-m-d'],
            'to_date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $from = $filters['from_date'] ?? now()->toDateString();
        $to = $filters['to_date'] ?? $from;
        if ($from > $to) {
            throw ValidationException::withMessages([
                'to_date' => ['The end date must be on or after the start date.'],
            ]);
        }

        $canManage = $this->allocations->canManageAllocations($actor);
        $branchId = $this->resolveBranchId($actor, $filters['branch_id'] ?? null, $request);
        $userId = isset($filters['user_id']) ? (int) $filters['user_id'] : null;
        if (! $canManage && $userId !== null && $userId !== (int) $actor->id) {
            abort(403, 'You can only view your own intermediary settlement.');
        }

        $organizationId = (int) $this->access->organizationId($actor, $request);
        $usersQuery = User::query()
            ->where('organization_id', $organizationId)
            ->where('is_admin', false)
            ->where('is_super_admin', false);

        if (! $canManage) {
            $usersQuery->whereKey((int) $actor->id);
        } elseif ($userId !== null) {
            $usersQuery->whereKey($userId);
        }
        if ($branchId !== null) {
            $usersQuery->where(function ($query) use ($branchId) {
                $query->where('branch_id', $branchId)->orWhereNull('branch_id');
            });
        }

        $users = $usersQuery
            ->select(['id', 'full_name', 'username', 'branch_id', 'is_active'])
            ->orderBy('full_name')
            ->orderBy('username')
            ->get();
        $userIds = $users->pluck('id')->map(static fn ($id) => (int) $id)->all();

        $periodSales = $this->aggregateSales($organizationId, $userIds, $branchId, $from, $to);
        $lifetimeSales = $this->aggregateSales($organizationId, $userIds, $branchId);
        $remittances = $this->aggregateRemittances($organizationId, $userIds, $branchId, $from, $to);
        $heldStock = $this->aggregateHeldStock($organizationId, $userIds, $branchId);

        $rows = $users->map(function (User $user) use ($periodSales, $lifetimeSales, $remittances, $heldStock) {
            $period = $periodSales->get((int) $user->id);
            $lifetime = $lifetimeSales->get((int) $user->id);
            $paid = $remittances->get((int) $user->id);
            $held = $heldStock->get((int) $user->id);
            $retail = (float) ($period->retail_sales_total ?? 0);
            $wholesale = (float) ($period->wholesale_total ?? 0);
            $cost = (float) ($period->cost_total ?? 0);
            $lifetimeRetail = (float) ($lifetime->retail_sales_total ?? 0);
            $lifetimeWholesale = (float) ($lifetime->wholesale_total ?? 0);
            $lifetimePaid = (float) ($paid->lifetime_amount ?? 0);
            $periodPaid = (float) ($paid->period_amount ?? 0);
            $amountDueForPeriod = max(0.0, $wholesale - $periodPaid);

            return [
                'user_id' => (int) $user->id,
                'full_name' => $user->full_name,
                'username' => $user->username,
                'branch_id' => $user->branch_id === null ? null : (int) $user->branch_id,
                'is_active' => (bool) $user->is_active,
                'sales_count' => (int) ($period->sales_count ?? 0),
                'retail_sales_total' => round($retail, 2),
                'intermediary_wholesale_total' => round($wholesale, 2),
                'intermediary_earnings' => round($retail - $wholesale, 2),
                'wholesaler_cost_total' => round($cost, 2),
                'wholesaler_gross_profit' => round($wholesale - $cost, 2),
                'lifetime_retail_sales_total' => round($lifetimeRetail, 2),
                'period_remittances' => round((float) ($paid->period_amount ?? 0), 2),
                'lifetime_wholesale_total' => round($lifetimeWholesale, 2),
                'lifetime_remittances' => round($lifetimePaid, 2),
                'amount_due' => round($amountDueForPeriod, 2),
                'estimated_sale_count' => (int) ($period->estimated_sale_count ?? 0),
                'held_quantity' => round((float) ($held->held_quantity ?? 0), 4),
                'held_stock_value' => round((float) ($held->held_stock_value ?? 0), 2),
                'held_lines' => (int) ($held->held_lines ?? 0),
            ];
        })->values();

        return response()->json([
            'data' => $rows,
            'period' => [
                'from_date' => $from,
                'to_date' => $to,
                'branch_id' => $branchId,
            ],
            'totals' => [
                'retail_sales_total' => round((float) $rows->sum('retail_sales_total'), 2),
                'intermediary_wholesale_total' => round((float) $rows->sum('intermediary_wholesale_total'), 2),
                'intermediary_earnings' => round((float) $rows->sum('intermediary_earnings'), 2),
                'wholesaler_cost_total' => round((float) $rows->sum('wholesaler_cost_total'), 2),
                'wholesaler_gross_profit' => round((float) $rows->sum('wholesaler_gross_profit'), 2),
                'lifetime_retail_sales_total' => round((float) $rows->sum('lifetime_retail_sales_total'), 2),
                'period_remittances' => round((float) $rows->sum('period_remittances'), 2),
                'amount_due' => round((float) $rows->sum('amount_due'), 2),
                'held_quantity' => round((float) $rows->sum('held_quantity'), 4),
                'held_stock_value' => round((float) $rows->sum('held_stock_value'), 2),
                'held_lines' => (int) $rows->sum('held_lines'),
            ],
        ]);
    }

    public function statement(Request $request)
    {
        $actor = $request->user();
        $this->allocations->assertEnabled($actor);
        $filters = $request->validate([
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'user_id' => ['required', 'integer', 'min:1'],
            'from_date' => ['nullable', 'date_format:Y-m-d'],
            'to_date' => ['nullable', 'date_format:Y-m-d'],
            'include_items' => ['nullable', 'boolean'],
        ]);
        $includeItems = (bool) ($filters['include_items'] ?? false);
        $from = $filters['from_date'] ?? now()->startOfMonth()->toDateString();
        $to = $filters['to_date'] ?? now()->toDateString();
        if ($from > $to) {
            throw ValidationException::withMessages([
                'to_date' => ['The end date must be on or after the start date.'],
            ]);
        }

        $canManage = $this->allocations->canManageAllocations($actor);
        $userId = (int) $filters['user_id'];
        if (! $canManage && $userId !== (int) $actor->id) {
            abort(403, 'You can only view your own intermediary statement.');
        }

        $branchId = $this->resolveBranchId($actor, $filters['branch_id'] ?? null, $request);
        $organizationId = (int) $this->access->organizationId($actor, $request);
        $intermediary = User::query()
            ->where('organization_id', $organizationId)
            ->where('is_admin', false)
            ->where('is_super_admin', false)
            ->findOrFail($userId);
        if (
            $branchId !== null
            && $intermediary->branch_id !== null
            && (int) $intermediary->branch_id !== $branchId
        ) {
            abort(404);
        }

        $openingTo = Carbon::parse($from)->subDay()->toDateString();
        $openingSales = $this->aggregateSales(
            $organizationId,
            [$userId],
            $branchId,
            null,
            $openingTo,
        )->get($userId);
        $openingRemittances = DB::table('intermediary_remittances')
            ->where('organization_id', $organizationId)
            ->where('intermediary_user_id', $userId)
            ->when($branchId !== null, fn ($query) => $query->where('branch_id', $branchId))
            ->whereDate('created_at', '<', $from)
            ->sum('amount');
        $openingBalance = round(
            (float) ($openingSales->wholesale_total ?? 0) - (float) $openingRemittances,
            2,
        );

        $sales = $this->settlementSalesQuery($organizationId, [$userId], $branchId);
        EffectiveSaleDate::applyFromToDateFilter($sales, $from, $to, 's');
        $sales
            ->leftJoinSub(
                DB::table('sale_items')
                    ->select('sale_id')
                    ->selectRaw('COUNT(*) as item_count')
                    ->selectRaw('COALESCE(SUM(quantity), 0) as item_quantity')
                    ->groupBy('sale_id'),
                'items',
                'items.sale_id',
                '=',
                's.id',
            )
            ->select([
                's.id',
                's.order_num',
                's.created_at',
                'snapshot.sale_id as snapshot_sale_id',
                'items.item_count',
                'items.item_quantity',
            ])
            ->selectRaw('COALESCE(snapshot.retail_sales_total, s.order_total, 0) as retail_sales_total')
            ->selectRaw('COALESCE(snapshot.wholesale_total, live.wholesale_total, 0) as transfer_value')
            ->selectRaw('COALESCE(snapshot.cost_total, live.cost_total, 0) as cost_total')
            ->selectRaw('COALESCE(s.effective_sale_date, DATE(s.created_at)) as activity_date')
            ->orderBy('s.created_at')
            ->orderBy('s.id');

        $saleRows = $sales->get();
        $saleItemsBySale = collect();
        if ($includeItems && $saleRows->isNotEmpty()) {
            $saleItemsBySale = DB::table('sale_items as si')
                ->join('sales as s', 's.id', '=', 'si.sale_id')
                ->leftJoin('products as p', function ($join) {
                    $join->on('p.organization_id', '=', 's.organization_id')
                        ->whereRaw('BINARY p.product_code = BINARY si.product_code');
                })
                ->where('s.organization_id', $organizationId)
                ->whereIn('si.sale_id', $saleRows->pluck('id'))
                ->select([
                    'si.sale_id',
                    'si.product_code',
                    'si.quantity',
                    'si.selling_price',
                    'si.display_unit_price',
                    'si.amount',
                    'si.discount_given',
                    'p.size_label',
                ])
                ->selectRaw("COALESCE(NULLIF(si.product_name, ''), p.product_name, si.product_code) as product_name")
                ->orderBy('si.sale_id')
                ->orderBy('si.line_no')
                ->orderBy('si.id')
                ->get()
                ->groupBy('sale_id');
        }

        $lines = [];
        $retailTotal = 0.0;
        $transferTotal = 0.0;
        $costTotal = 0.0;
        $estimatedSales = 0;
        foreach ($saleRows as $sale) {
            $retail = (float) $sale->retail_sales_total;
            $transfer = (float) $sale->transfer_value;
            $retailTotal += $retail;
            $transferTotal += $transfer;
            $costTotal += (float) $sale->cost_total;
            if ($sale->snapshot_sale_id === null) {
                $estimatedSales++;
            }
            $saleLine = [
                'id' => 'sale-'.$sale->id,
                'date' => $sale->activity_date,
                'sort_date' => $sale->activity_date,
                'created_at' => $sale->created_at,
                'activity_type' => 'sale',
                'reference' => $sale->order_num === null ? 'Sale #'.$sale->id : (string) $sale->order_num,
                'description' => 'Customer sale ('.(int) ($sale->item_count ?? 0).' items)',
                'quantity' => (float) ($sale->item_quantity ?? 0),
                'retail_sales_total' => round($retail, 2),
                'transfer_value' => round($transfer, 2),
                'intermediary_profit' => round($retail - $transfer, 2),
                'wholesaler_gross_profit' => round($transfer - (float) $sale->cost_total, 2),
                'debit' => round($transfer, 2),
                'credit' => 0.0,
                'is_estimated' => $sale->snapshot_sale_id === null,
            ];
            if ($includeItems) {
                $saleLine['items'] = ($saleItemsBySale->get($sale->id) ?? collect())
                    ->map(static fn ($item) => [
                        'product_code' => (string) $item->product_code,
                        'product_name' => (string) $item->product_name,
                        'size_label' => $item->size_label,
                        'quantity' => (float) $item->quantity,
                        'selling_price' => round((float) $item->selling_price, 4),
                        'display_unit_price' => $item->display_unit_price === null
                            ? null
                            : round((float) $item->display_unit_price, 4),
                        'customer_unit_price' => round(
                            (float) ($item->display_unit_price ?? $item->selling_price),
                            4,
                        ),
                        'line_total' => round((float) $item->amount, 2),
                        'discount' => round((float) $item->discount_given, 2),
                    ])
                    ->values()
                    ->all();
            }
            $lines[] = $saleLine;
        }

        $remittances = DB::table('intermediary_remittances as r')
            ->leftJoin('users as recorder', function ($join) {
                $join->on('recorder.id', '=', 'r.recorded_by')
                    ->on('recorder.organization_id', '=', 'r.organization_id');
            })
            ->where('r.organization_id', $organizationId)
            ->where('r.intermediary_user_id', $userId)
            ->when($branchId !== null, fn ($query) => $query->where('r.branch_id', $branchId))
            ->whereDate('r.created_at', '>=', $from)
            ->whereDate('r.created_at', '<=', $to)
            ->select([
                'r.id',
                'r.amount',
                'r.reference',
                'r.note',
                'r.created_at',
                'recorder.full_name as recorder_name',
            ])
            ->orderBy('r.created_at')
            ->orderBy('r.id')
            ->get();
        $remittedTotal = 0.0;
        foreach ($remittances as $remittance) {
            $amount = (float) $remittance->amount;
            $remittedTotal += $amount;
            $lines[] = [
                'id' => 'remittance-'.$remittance->id,
                'date' => substr((string) $remittance->created_at, 0, 10),
                'sort_date' => substr((string) $remittance->created_at, 0, 10),
                'created_at' => $remittance->created_at,
                'activity_type' => 'remittance',
                'reference' => $remittance->reference ?: 'Payment #'.$remittance->id,
                'description' => $remittance->note ?: 'Payment recorded'.($remittance->recorder_name ? ' by '.$remittance->recorder_name : ''),
                'quantity' => 0.0,
                'retail_sales_total' => 0.0,
                'transfer_value' => 0.0,
                'intermediary_profit' => 0.0,
                'debit' => 0.0,
                'credit' => round($amount, 2),
                'is_estimated' => false,
            ];
        }

        $movementValueExpression = StockCostCalculation::costValueSqlExpression(
            'ABS(m.quantity_change)',
            'COALESCE(p.intermediary_wholesale_price, p.unit_price, 0)',
            'uom',
            'p',
        );
        $movements = DB::table('sales_rep_stock_allocation_movements as m')
            ->leftJoin('products as p', function ($join) {
                $join->on('p.organization_id', '=', 'm.organization_id')
                    ->whereRaw('BINARY p.product_code = BINARY m.product_code');
            })
            ->leftJoin('uoms as uom', 'uom.id', '=', 'p.unit_id')
            ->leftJoin('sales as s', function ($join) {
                $join->on('s.id', '=', 'm.sale_id')
                    ->on('s.organization_id', '=', 'm.organization_id');
            })
            ->where('m.organization_id', $organizationId)
            ->where('m.user_id', $userId)
            ->whereIn('m.movement_type', [
                'allocation',
                'release',
                'sale_reversal',
                'transfer_in',
                'transfer_out',
            ])
            ->when($branchId !== null, fn ($query) => $query->where('m.branch_id', $branchId))
            ->whereDate('m.created_at', '>=', $from)
            ->whereDate('m.created_at', '<=', $to)
            ->select([
                'm.id',
                'm.movement_type',
                'm.product_code',
                'p.product_name',
                'p.size_label',
                'm.quantity_change',
                'm.return_reason',
                'm.return_note',
                'm.sale_id',
                's.order_num',
                'm.created_at',
            ])
            ->selectRaw("
                CASE WHEN m.movement_type IN ('allocation', 'transfer_in')
                    THEN {$movementValueExpression}
                    ELSE 0
                END as allocation_value_estimate
            ")
            ->orderBy('m.created_at')
            ->orderBy('m.id')
            ->get();
        foreach ($movements as $movement) {
            $type = match ($movement->movement_type) {
                'allocation' => 'stock_issue',
                'release' => 'stock_return',
                'sale_reversal' => 'sale_stock_reversal',
                'transfer_in' => 'stock_transfer_in',
                default => 'stock_transfer_out',
            };
            $product = $movement->product_name ?: $movement->product_code;
            $description = match ($type) {
                'stock_issue' => 'Stock issued: '.$product,
                'stock_return' => 'Stock returned: '.$product,
                'sale_stock_reversal' => 'Sale stock restored: '.$product,
                'stock_transfer_in' => 'Stock received from another intermediary: '.$product,
                default => 'Stock transferred to another intermediary: '.$product,
            };
            $reasonLabel = match ($movement->return_reason) {
                'wrong_item' => 'Wrong item',
                'excess_stock' => 'Excess stock',
                'intermediary_request' => 'Intermediary requested return',
                'other' => 'Other',
                default => $movement->return_reason
                    ? str_replace('_', ' ', (string) $movement->return_reason)
                    : null,
            };
            if ($reasonLabel) {
                $description .= ' ('.$reasonLabel.')';
            }
            if ($movement->return_note) {
                $description .= ' — '.$movement->return_note;
            }
            if ($type === 'sale_stock_reversal' && $movement->order_num !== null) {
                $description .= ' · Sale '.$movement->order_num;
            }
            $lines[] = [
                'id' => 'movement-'.$movement->id,
                'date' => substr((string) $movement->created_at, 0, 10),
                'sort_date' => substr((string) $movement->created_at, 0, 10),
                'created_at' => $movement->created_at,
                'activity_type' => $type,
                'reference' => $movement->sale_id === null
                    ? 'Stock movement #'.$movement->id
                    : ($movement->order_num === null ? 'Sale #'.$movement->sale_id : (string) $movement->order_num),
                'description' => $description,
                'product_code' => $movement->product_code,
                'size_label' => $movement->size_label,
                'quantity' => abs((float) $movement->quantity_change),
                'allocation_value_estimate' => round((float) $movement->allocation_value_estimate, 2),
                'return_reason' => $movement->return_reason,
                'return_reason_label' => $reasonLabel,
                'return_note' => $movement->return_note,
                'retail_sales_total' => 0.0,
                'transfer_value' => 0.0,
                'intermediary_profit' => 0.0,
                'debit' => 0.0,
                'credit' => 0.0,
                'is_estimated' => false,
            ];
        }

        usort($lines, static function (array $left, array $right): int {
            $dateCompare = strcmp((string) $left['sort_date'], (string) $right['sort_date']);
            if ($dateCompare !== 0) {
                return $dateCompare;
            }
            $priority = static fn (string $type): int => match ($type) {
                'stock_issue', 'stock_return', 'sale_stock_reversal' => 0,
                'sale' => 1,
                'remittance' => 2,
                default => 3,
            };
            $priorityCompare = $priority((string) $left['activity_type'])
                <=> $priority((string) $right['activity_type']);
            if ($priorityCompare !== 0) {
                return $priorityCompare;
            }

            return (int) preg_replace('/\D+/', '', (string) $left['id'])
                <=> (int) preg_replace('/\D+/', '', (string) $right['id']);
        });

        $runningBalance = $openingBalance;
        foreach ($lines as &$line) {
            $runningBalance += (float) $line['debit'] - (float) $line['credit'];
            $line['balance'] = round($runningBalance, 2);
            unset($line['sort_date']);
        }
        unset($line);

        $heldStockAsOf = $this->heldStockAsOfDate(
            $organizationId,
            $userId,
            $branchId,
            $to,
        );

        return response()->json([
            'intermediary' => [
                'user_id' => (int) $intermediary->id,
                'full_name' => $intermediary->full_name,
                'username' => $intermediary->username,
                'branch_id' => $intermediary->branch_id === null ? null : (int) $intermediary->branch_id,
            ],
            'period' => [
                'from_date' => $from,
                'to_date' => $to,
                'branch_id' => $branchId,
            ],
            'summary' => [
                'opening_balance' => $openingBalance,
                'retail_sales_total' => round($retailTotal, 2),
                'transfer_value_total' => round($transferTotal, 2),
                'intermediary_profit' => round($retailTotal - $transferTotal, 2),
                'wholesaler_gross_profit' => round($transferTotal - $costTotal, 2),
                'remittances_total' => round($remittedTotal, 2),
                'closing_balance' => round($openingBalance + $transferTotal - $remittedTotal, 2),
                'estimated_sale_count' => $estimatedSales,
                'held_quantity_at_period_end' => round(
                    (float) collect($heldStockAsOf)->sum('quantity'),
                    4,
                ),
                'held_stock_value_estimate' => round(
                    (float) collect($heldStockAsOf)->sum('estimated_value'),
                    2,
                ),
                'held_stock_valuation_basis' => 'current_intermediary_price_estimate',
            ],
            'held_stock_as_of' => $heldStockAsOf,
            'stock_valuation_basis' => 'current_intermediary_price_estimate',
            'lines' => $lines,
        ]);
    }

    /**
     * Reconstruct the intermediary's unsold holdings at the selected period end.
     *
     * @return list<array{product_code: string, product_name: ?string, stock_location: string, quantity: float, estimated_value: float}>
     */
    private function heldStockAsOfDate(
        int $organizationId,
        int $userId,
        ?int $branchId,
        string $toDate,
    ): array {
        $valueExpression = StockCostCalculation::costValueSqlExpression(
            'SUM(m.quantity_change)',
            'COALESCE(p.intermediary_wholesale_price, p.unit_price, 0)',
            'uom',
            'p',
        );

        return DB::table('sales_rep_stock_allocation_movements as m')
            ->leftJoin('products as p', function ($join) {
                $join->on('p.organization_id', '=', 'm.organization_id')
                    ->whereRaw('BINARY p.product_code = BINARY m.product_code');
            })
            ->leftJoin('uoms as uom', 'uom.id', '=', 'p.unit_id')
            ->where('m.organization_id', $organizationId)
            ->where('m.user_id', $userId)
            ->when($branchId !== null, fn ($query) => $query->where('m.branch_id', $branchId))
            ->whereIn('m.movement_type', [
                'allocation',
                'release',
                'sale_debit',
                'sale_reversal',
                'transfer_in',
                'transfer_out',
            ])
            ->whereDate('m.created_at', '<=', $toDate)
            ->groupBy(
                'm.product_code',
                'm.stock_location',
                'p.product_name',
                'p.size_label',
                'p.intermediary_wholesale_price',
                'p.unit_price',
                'uom.conversion_factor',
                'uom.uses_small_packaging',
                'p.sell_by_amount',
            )
            ->select([
                'm.product_code',
                'm.stock_location',
                'p.product_name',
                'p.size_label',
            ])
            ->selectRaw('COALESCE(SUM(m.quantity_change), 0) as quantity')
            ->selectRaw("COALESCE({$valueExpression}, 0) as estimated_value")
            ->havingRaw('SUM(m.quantity_change) > 0.0001')
            ->orderBy('p.product_name')
            ->orderBy('m.product_code')
            ->get()
            ->map(static fn ($row) => [
                'product_code' => (string) $row->product_code,
                'product_name' => $row->product_name,
                'size_label' => $row->size_label,
                'stock_location' => (string) $row->stock_location,
                'quantity' => round((float) $row->quantity, 4),
                'estimated_value' => round((float) $row->estimated_value, 2),
            ])
            ->values()
            ->all();
    }

    public function remittances(Request $request)
    {
        $actor = $request->user();
        $this->allocations->assertEnabled($actor);
        $filters = $request->validate([
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'user_id' => ['nullable', 'integer', 'min:1'],
            'from_date' => ['nullable', 'date_format:Y-m-d'],
            'to_date' => ['nullable', 'date_format:Y-m-d'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        $canManage = $this->allocations->canManageAllocations($actor);
        $branchId = $this->resolveBranchId($actor, $filters['branch_id'] ?? null, $request);
        $userId = isset($filters['user_id']) ? (int) $filters['user_id'] : null;
        if (! $canManage && $userId !== null && $userId !== (int) $actor->id) {
            abort(403, 'You can only view your own remittances.');
        }

        $query = DB::table('intermediary_remittances as r')
            ->join('users as intermediary', function ($join) {
                $join->on('intermediary.id', '=', 'r.intermediary_user_id')
                    ->on('intermediary.organization_id', '=', 'r.organization_id');
            })
            ->leftJoin('users as recorder', function ($join) {
                $join->on('recorder.id', '=', 'r.recorded_by')
                    ->on('recorder.organization_id', '=', 'r.organization_id');
            })
            ->where('r.organization_id', (int) $this->access->organizationId($actor, $request));
        if ($branchId !== null) {
            $query->where('r.branch_id', $branchId);
        }
        if ($canManage) {
            if ($userId !== null) {
                $query->where('r.intermediary_user_id', $userId);
            }
        } else {
            $query->where('r.intermediary_user_id', (int) $actor->id);
        }
        if (! empty($filters['from_date'])) {
            $query->whereDate('r.created_at', '>=', $filters['from_date']);
        }
        if (! empty($filters['to_date'])) {
            $query->whereDate('r.created_at', '<=', $filters['to_date']);
        }

        return response()->json($query
            ->select([
                'r.id',
                'r.branch_id',
                'r.intermediary_user_id as user_id',
                'intermediary.full_name as intermediary_name',
                'r.amount',
                'r.reference',
                'r.note',
                'r.recorded_by',
                'recorder.full_name as recorded_by_name',
                'r.created_at',
            ])
            ->orderByDesc('r.created_at')
            ->orderByDesc('r.id')
            ->paginate((int) ($filters['per_page'] ?? 50)));
    }

    public function recordRemittance(Request $request)
    {
        $actor = $request->user();
        $this->allocations->assertEnabled($actor);
        abort_unless($this->allocations->canManageAllocations($actor), 403);
        $data = $request->validate([
            'branch_id' => ['required', 'integer', 'min:1'],
            'user_id' => ['required', 'integer', 'min:1'],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:999999999999.99'],
            'reference' => ['nullable', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);
        $branchId = (int) $data['branch_id'];
        $this->resolveBranchId($actor, $branchId, $request);
        $organizationId = (int) $this->access->organizationId($actor, $request);
        $intermediaryId = (int) $data['user_id'];
        $amount = round((float) $data['amount'], 2);

        $remittance = DB::transaction(function () use (
            $actor,
            $amount,
            $branchId,
            $data,
            $intermediaryId,
            $organizationId,
        ) {
            $intermediary = User::query()
                ->where('organization_id', $organizationId)
                ->where('is_admin', false)
                ->where('is_super_admin', false)
                ->lockForUpdate()
                ->findOrFail($intermediaryId);

            if ($intermediary->branch_id !== null && (int) $intermediary->branch_id !== $branchId) {
                throw ValidationException::withMessages([
                    'user_id' => ['The intermediary is not assigned to the selected branch.'],
                ]);
            }

            $sales = $this->aggregateSales($organizationId, [$intermediaryId], $branchId);
            $paid = $this->aggregateRemittances($organizationId, [$intermediaryId], $branchId);
            $due = (float) ($sales->get($intermediaryId)->wholesale_total ?? 0)
                - (float) ($paid->get($intermediaryId)->lifetime_amount ?? 0);
            if ($amount > $due + 0.0001) {
                throw ValidationException::withMessages([
                    'amount' => ['The remittance cannot exceed the intermediary amount currently due.'],
                ]);
            }

            $id = DB::table('intermediary_remittances')->insertGetId([
                'organization_id' => $organizationId,
                'branch_id' => $branchId,
                'intermediary_user_id' => $intermediaryId,
                'amount' => $amount,
                'reference' => $data['reference'] ?? null,
                'note' => $data['note'] ?? null,
                'recorded_by' => (int) $actor->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return DB::table('intermediary_remittances')->where('id', $id)->first();
        });

        return response()->json(['data' => $remittance], 201);
    }

    private function resolveBranchId(User $actor, mixed $requestedBranchId, Request $request): ?int
    {
        $branchId = $requestedBranchId !== null ? (int) $requestedBranchId : null;
        if (! $this->allocations->isOrganizationAdmin($actor) && $actor->branch_id !== null) {
            $actorBranchId = (int) $actor->branch_id;
            if ($branchId !== null && $branchId !== $actorBranchId) {
                abort(403, 'You can only view settlement data for your assigned branch.');
            }
            $branchId = $actorBranchId;
        }
        if ($branchId !== null) {
            $this->access->assertBranchInOrganization($actor, $branchId, $request);
        }

        return $branchId;
    }

    /**
     * @param  list<int>  $userIds
     * @return \Illuminate\Support\Collection<int, object>
     */
    private function aggregateSales(
        int $organizationId,
        array $userIds,
        ?int $branchId,
        ?string $from = null,
        ?string $to = null,
    ) {
        if ($userIds === []) {
            return collect();
        }

        $query = $this->settlementSalesQuery($organizationId, $userIds, $branchId);
        if ($from !== null || $to !== null) {
            EffectiveSaleDate::applyFromToDateFilter($query, $from, $to, 's');
        }

        return $query
            ->select('s.cashier_id as user_id')
            ->selectRaw('COUNT(s.id) as sales_count')
            ->selectRaw('COALESCE(SUM(COALESCE(snapshot.retail_sales_total, s.order_total)), 0) as retail_sales_total')
            ->selectRaw('COALESCE(SUM(COALESCE(snapshot.wholesale_total, live.wholesale_total, 0)), 0) as wholesale_total')
            ->selectRaw('COALESCE(SUM(COALESCE(snapshot.cost_total, live.cost_total, 0)), 0) as cost_total')
            ->selectRaw('SUM(CASE WHEN snapshot.sale_id IS NULL THEN 1 ELSE 0 END) as estimated_sale_count')
            ->groupBy('s.cashier_id')
            ->get()
            ->keyBy(static fn ($row) => (int) $row->user_id);
    }

    /**
     * @param  list<int>  $userIds
     */
    private function settlementSalesQuery(int $organizationId, array $userIds, ?int $branchId): Builder
    {
        $wholesaleExpression = StockCostCalculation::costValueSqlExpression(
            'si.quantity',
            'COALESCE(p.intermediary_wholesale_price, p.unit_price, 0)',
            'uom',
            'p',
        );
        // Match inventory valuation / P&L: last cost, else latest receipt cost.
        $unitCost = app(StockValuationService::class)
            ->effectiveUnitCostExpression('p', 'line_sale', 'lrc');
        $costExpression = StockCostCalculation::costValueSqlExpression(
            'si.quantity',
            "({$unitCost})",
            'uom',
            'p',
        );
        $liveTotals = DB::table('sale_items as si')
            ->join('sales as line_sale', 'line_sale.id', '=', 'si.sale_id')
            ->join('products as p', function ($join) {
                $join->on('p.product_code', '=', 'si.product_code')
                    ->on('p.organization_id', '=', 'line_sale.organization_id');
            })
            ->leftJoin('uoms as uom', 'uom.id', '=', 'p.unit_id');
        app(StockValuationService::class)
            ->joinLatestReceiptCosts($liveTotals, $organizationId, 'p', 'line_sale', 'lrc');
        $liveTotals
            ->select('si.sale_id')
            ->selectRaw("COALESCE(SUM({$wholesaleExpression}), 0) as wholesale_total")
            ->selectRaw("COALESCE(SUM({$costExpression}), 0) as cost_total")
            ->groupBy('si.sale_id');

        $query = DB::table('sales as s')
            ->leftJoin('intermediary_sale_settlement_snapshots as snapshot', function ($join) {
                $join->on('snapshot.sale_id', '=', 's.id')
                    ->on('snapshot.organization_id', '=', 's.organization_id')
                    ->on('snapshot.intermediary_user_id', '=', 's.cashier_id');
            })
            ->leftJoinSub($liveTotals, 'live', 'live.sale_id', '=', 's.id')
            ->where('s.organization_id', $organizationId)
            ->whereIn('s.cashier_id', $userIds)
            ->whereIn('s.status', app(OrderWorkflowService::class)->metricSaleStatuses())
            ->where('s.archived', 0);
        if ($branchId !== null) {
            $query->where('s.branch_id', $branchId);
        }
        CentrixSalesScope::excludeLegacyMaterialized($query, 's');

        return $query;
    }

    /**
     * Unsold stock still allocated to each intermediary, valued at the
     * intermediary price (the price the shop gave them the goods at).
     *
     * @param  list<int>  $userIds
     * @return \Illuminate\Support\Collection<int, object>
     */
    private function aggregateHeldStock(int $organizationId, array $userIds, ?int $branchId)
    {
        if ($userIds === []) {
            return collect();
        }

        $valueExpression = StockCostCalculation::costValueSqlExpression(
            'a.remaining_quantity',
            'COALESCE(p.intermediary_wholesale_price, p.unit_price, 0)',
            'uom',
            'p',
        );

        return DB::table('sales_rep_stock_allocations as a')
            ->leftJoin('products as p', function ($join) {
                $join->on('p.organization_id', '=', 'a.organization_id')
                    ->whereRaw('BINARY p.product_code = BINARY a.product_code');
            })
            ->leftJoin('uoms as uom', 'uom.id', '=', 'p.unit_id')
            ->where('a.organization_id', $organizationId)
            ->whereIn('a.user_id', $userIds)
            ->where('a.remaining_quantity', '>', 0)
            ->when($branchId !== null, fn ($query) => $query->where('a.branch_id', $branchId))
            ->select('a.user_id')
            ->selectRaw('COALESCE(SUM(a.remaining_quantity), 0) as held_quantity')
            ->selectRaw("COALESCE(SUM({$valueExpression}), 0) as held_stock_value")
            ->selectRaw('COUNT(a.id) as held_lines')
            ->groupBy('a.user_id')
            ->get()
            ->keyBy(static fn ($row) => (int) $row->user_id);
    }

    /**
     * @param  list<int>  $userIds
     * @return \Illuminate\Support\Collection<int, object>
     */
    private function aggregateRemittances(
        int $organizationId,
        array $userIds,
        ?int $branchId,
        ?string $from = null,
        ?string $to = null,
    ) {
        if ($userIds === []) {
            return collect();
        }

        $query = DB::table('intermediary_remittances')
            ->where('organization_id', $organizationId)
            ->whereIn('intermediary_user_id', $userIds);
        if ($branchId !== null) {
            $query->where('branch_id', $branchId);
        }

        $query->select('intermediary_user_id as user_id')
            ->selectRaw('COALESCE(SUM(amount), 0) as lifetime_amount');
        if ($from !== null || $to !== null) {
            $period = clone $query;
            if ($from !== null) {
                $period->whereDate('created_at', '>=', $from);
            }
            if ($to !== null) {
                $period->whereDate('created_at', '<=', $to);
            }
            $periodRows = $period
                ->select('intermediary_user_id as user_id')
                ->selectRaw('COALESCE(SUM(amount), 0) as period_amount')
                ->groupBy('intermediary_user_id')
                ->get()
                ->keyBy(static fn ($row) => (int) $row->user_id);
        } else {
            $periodRows = collect();
        }

        return $query
            ->groupBy('intermediary_user_id')
            ->get()
            ->map(function ($row) use ($periodRows) {
                $row->period_amount = (float) ($periodRows->get((int) $row->user_id)->period_amount ?? 0);

                return $row;
            })
            ->keyBy(static fn ($row) => (int) $row->user_id);
    }
}
