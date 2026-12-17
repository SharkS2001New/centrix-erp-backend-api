<?php

namespace App\Services\Inventory;

use App\Http\Controllers\Api\V1\Operations\Concerns\HandlesInventory;
use App\Models\Branch;
use App\Models\Damage;
use App\Models\LpoSupplierInvoice;
use App\Models\Product;
use App\Models\StockReceipt;
use App\Models\StockReceiptLotBalance;
use App\Models\User;
use App\Services\Accounting\InventoryMovementJournalService;
use App\Services\Audit\OperationalAuditService;
use App\Services\Erp\ErpContext;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Expiring / expired GRN lots (stock_receipts with expiry_date).
 * Stock remains aggregate; Clear write-offs against on-hand and dismisses the lot from this list.
 */
class ExpiringBatchService
{
    use HandlesInventory;

    /** @var array<int, string> */
    protected array $branchNames = [];

    public function batchTrackingEnabled(?int $organizationId): bool
    {
        if (! $organizationId) {
            return false;
        }

        $org = \App\Models\Organization::query()->find($organizationId);
        $inventory = is_array($org?->module_settings['inventory'] ?? null)
            ? $org->module_settings['inventory']
            : [];

        return filter_var($inventory['enable_receive_batch_tracking'] ?? false, FILTER_VALIDATE_BOOLEAN)
            && Schema::hasColumn('stock_receipts', 'expiry_date');
    }

    public function list(Request $request, User $user, int $organizationId): LengthAwarePaginator
    {
        if (! $this->batchTrackingEnabled($organizationId)) {
            throw ValidationException::withMessages([
                'batch_tracking' => 'Batch / expiry tracking is not enabled for this organization.',
            ]);
        }

        $today = Carbon::today()->toDateString();
        $withinMonths = $request->input('within_months');
        if ($withinMonths !== null && $withinMonths !== '') {
            $months = filter_var($withinMonths, FILTER_VALIDATE_INT);
            if (! in_array($months, [1, 2, 3], true)) {
                throw ValidationException::withMessages([
                    'within_months' => 'Expiry horizon must be 1, 2, or 3 months.',
                ]);
            }
            $horizon = Carbon::today()->addMonthsNoOverflow($months)->toDateString();
        } else {
            $withinDays = min(max((int) $request->input('within_days', 30), 1), 365);
            $horizon = Carbon::today()->addDays($withinDays)->toDateString();
        }
        $status = strtolower(trim((string) $request->input('status', 'open')));
        // open = uncleared expired + soon-to-expire (default list)
        if (! in_array($status, ['open', 'expired', 'expiring', 'cleared', 'all'], true)) {
            $status = 'open';
        }

        $query = StockReceiptLotBalance::query()
            ->where('organization_id', $organizationId)
            ->whereExists(function ($products) {
                $products->selectRaw('1')
                    ->from('products')
                    ->whereColumn('products.organization_id', 'stock_receipt_lot_balances.organization_id')
                    ->whereRaw('products.product_code COLLATE utf8mb4_unicode_ci = stock_receipt_lot_balances.product_code COLLATE utf8mb4_unicode_ci')
                    ->whereNull('products.deleted_at');
            })
            ->with('receipt')
            ->whereHas('receipt', fn ($receipt) => $receipt->whereNotNull('expiry_date'))
            ->orderByRaw('(SELECT expiry_date FROM stock_receipts WHERE stock_receipts.id = stock_receipt_lot_balances.stock_receipt_id)')
            ->orderByDesc('id');

        if ($status === 'cleared') {
            $query->whereNotNull('cleared_at');
        } elseif ($status === 'expired') {
            $query->whereNull('cleared_at')
                ->where('quantity_on_hand', '>', 0)
                ->whereHas('receipt', fn ($receipt) => $receipt->whereDate('expiry_date', '<', $today));
        } elseif ($status === 'expiring') {
            $query->whereNull('cleared_at')
                ->where('quantity_on_hand', '>', 0)
                ->whereHas('receipt', fn ($receipt) => $receipt
                    ->whereDate('expiry_date', '>=', $today)
                    ->whereDate('expiry_date', '<=', $horizon));
        } elseif ($status === 'open') {
            $query->whereNull('cleared_at')
                ->where('quantity_on_hand', '>', 0)
                ->whereHas('receipt', fn ($receipt) => $receipt->whereDate('expiry_date', '<=', $horizon));
        }

        if ($branchId = $request->input('branch_id') ?? $request->input('filter.branch_id')) {
            $query->where('stock_receipt_lot_balances.branch_id', (int) $branchId);
        }
        if ($productCode = trim((string) ($request->input('product_code') ?? $request->input('filter.product_code') ?? ''))) {
            $query->where('stock_receipt_lot_balances.product_code', $productCode);
        }
        if ($q = trim((string) $request->input('q', ''))) {
            $query->whereHas('receipt', function ($receipt) use ($q, $organizationId) {
                $receipt->where(function ($inner) use ($q, $organizationId) {
                    $inner->where('batch_no', 'like', "%{$q}%")
                        ->orWhere('invoice_number', 'like', "%{$q}%")
                        ->orWhere('product_code', 'like', "%{$q}%")
                        ->orWhereHas(
                            'product',
                            fn ($product) => $product->where('organization_id', $organizationId)
                                ->where('product_name', 'like', "%{$q}%"),
                        );
                });
            });
        }

        app(\App\Services\Auth\UserAccessService::class)->applyBranchListFilter($query, $user, $request);

        $perPage = min(max((int) $request->input('per_page', 25), 1), 100);
        $paginator = $query->paginate($perPage);

        $rows = $paginator->getCollection();
        $productCodes = $rows->pluck('product_code')->unique()->filter()->values()->all();
        $invoiceNos = $rows->map(fn (StockReceiptLotBalance $balance) => trim((string) $balance->receipt?->invoice_number))
            ->filter()->unique()->values()->all();

        $products = Product::query()
            ->where('organization_id', $organizationId)
            ->whereIn('product_code', $productCodes)
            ->get(['product_code', 'product_name', 'unit_id'])
            ->keyBy(fn ($p) => strtolower((string) $p->product_code));

        $supplierByInvoice = $this->suppliersByInvoiceNumber($organizationId, $invoiceNos);
        $this->rememberBranchNames(
            $rows->pluck('branch_id')->map(fn ($id) => (int) $id)->all(),
        );

        $paginator->setCollection(
            $rows->map(function (StockReceiptLotBalance $balance) use ($today, $products, $supplierByInvoice) {
                return $this->mapRow($balance, $today, $products, $supplierByInvoice);
            }),
        );

        return $paginator;
    }

    /**
     * Clear an expired / expiring lot: write off remaining on-hand (if any) and dismiss from the list.
     *
     * @param  array{quantity?: float|int|string|null, reason?: string|null}  $input
     * @return array{receipt: array<string, mixed>, damage: ?Damage, pending_approval?: bool, action_request_id?: int, message?: string}
     */
    public function clear(StockReceiptLotBalance $balance, User $user, array $input = []): array
    {
        if (! $this->batchTrackingEnabled((int) $balance->organization_id)) {
            throw ValidationException::withMessages([
                'batch_tracking' => 'Batch / expiry tracking is not enabled for this organization.',
            ]);
        }

        $receipt = $balance->receipt;
        if (! $receipt || $receipt->expiry_date === null) {
            throw ValidationException::withMessages([
                'receipt' => 'This goods receipt has no expiry date.',
            ]);
        }

        if ($balance->cleared_at) {
            throw ValidationException::withMessages([
                'receipt' => 'This batch has already been cleared from expiring stock.',
            ]);
        }

        return DB::transaction(function () use ($balance, $user, $input) {
            $this->lockCurrentStockForUpdate(
                (string) $balance->product_code,
                (int) $balance->branch_id,
            );
            $balance = StockReceiptLotBalance::query()
                ->whereKey($balance->id)
                ->lockForUpdate()
                ->firstOrFail();
            $receipt = StockReceipt::query()->findOrFail((int) $balance->stock_receipt_id);

            if ($balance->cleared_at) {
                throw ValidationException::withMessages([
                    'receipt' => 'This batch has already been cleared from expiring stock.',
                ]);
            }

            if ($balance->pending_action_request_id) {
                $pending = \App\Models\ActionRequest::query()
                    ->whereKey((int) $balance->pending_action_request_id)
                    ->where('status', 'pending')
                    ->exists();
                if ($pending) {
                    throw ValidationException::withMessages([
                        'receipt' => 'A write-off for this batch is already awaiting approval.',
                    ]);
                }
                $balance->pending_action_request_id = null;
                $balance->save();
            }

            $location = (string) $balance->stock_location;
            $onHand = max(0, (float) $balance->quantity_on_hand);
            $requested = array_key_exists('quantity', $input) && $input['quantity'] !== null && $input['quantity'] !== ''
                ? (float) $input['quantity']
                : $onHand;
            if ($requested < 0) {
                throw ValidationException::withMessages([
                    'quantity' => 'Clear quantity cannot be negative.',
                ]);
            }
            $deductQty = min($requested, $onHand);
            $reason = trim((string) ($input['reason'] ?? ''));
            if ($reason === '') {
                $batch = trim((string) ($receipt->batch_no ?? ''));
                $expiry = $receipt->expiry_date?->format('Y-m-d') ?? '';
                $reason = 'Cleared expired/expiring batch'
                    .($batch !== '' ? " {$batch}" : '')
                    .($expiry !== '' ? " (expiry {$expiry})" : '')
                    .' — physical stock finished or returned to supplier.';
            }

            $gate = app(ErpContext::class)->gateForUser($user);
            $approval = app(DamageApprovalService::class);
            $damage = null;

            if ($deductQty > 0.0001) {
                $damageData = [
                    'product_code' => (string) $balance->product_code,
                    'branch_id' => (int) $balance->branch_id,
                    'organization_id' => (int) $balance->organization_id,
                    'quantity' => $deductQty,
                    'stock_location' => $location,
                    'reason' => $reason,
                    'package_type' => 'partial',
                ];

                if ($approval->approvalEnabled($gate) && ! $approval->canDirectWriteOff($user)) {
                    $actionRequest = $approval->requestCreate($user, [
                        ...$damageData,
                        'stock_receipt_id' => (int) $receipt->id,
                        'stock_receipt_lot_balance_id' => (int) $balance->id,
                        'batch_no' => $receipt->batch_no,
                        'expiry_date' => $receipt->expiry_date?->format('Y-m-d'),
                    ], $gate);

                    $balance->update([
                        'pending_action_request_id' => (int) $actionRequest->id,
                    ]);

                    return [
                        'receipt' => $this->mapRowFresh($balance->fresh(), Carbon::today()->toDateString()),
                        'damage' => null,
                        'pending_approval' => true,
                        'action_request_id' => (int) $actionRequest->id,
                        'message' => 'Write-off of '
                            .rtrim(rtrim(number_format($deductQty, 3, '.', ''), '0'), '.')
                            .' submitted for approval.',
                    ];
                }

                $damage = Damage::create([
                    ...$damageData,
                    'reported_by' => $user->id,
                ]);

                $allowBelowStock = $this->organizationAllowsBelowStock($user->organization_id);
                $ledgerData = $this->withProductUnitCost([
                    'branch_id' => (int) $damage->branch_id,
                    'product_code' => (string) $damage->product_code,
                    'stock_location' => (string) $damage->stock_location,
                    'transaction_type' => 'DAMAGE',
                    'reference_type' => 'damage',
                    'reference_id' => $damage->id,
                    'quantity_change' => -abs($deductQty),
                    'notes' => $reason,
                    'created_by' => $user->id,
                    'stock_lot_balance_id' => (int) $balance->id,
                ], (int) $user->organization_id);

                $this->postStockLedger($ledgerData, $allowBelowStock);

                $this->postInventoryMovementJournal(
                    $user,
                    $gate,
                    InventoryMovementJournalService::MOVEMENT_SHRINKAGE,
                    $deductQty,
                    isset($ledgerData['unit_cost']) ? (float) $ledgerData['unit_cost'] : null,
                    'DMG-'.$damage->id,
                    'Expiry clear #'.$receipt->id,
                    (int) $damage->branch_id,
                    'damage',
                    (int) $damage->id,
                    (string) $damage->product_code,
                );

                app(OperationalAuditService::class)->logStockMovement($user, 'damage', [
                    'damage_id' => (int) $damage->id,
                    'stock_receipt_id' => (int) $receipt->id,
                    'stock_receipt_lot_balance_id' => (int) $balance->id,
                    'product_code' => (string) $damage->product_code,
                    'branch_id' => (int) $damage->branch_id,
                    'stock_location' => (string) $damage->stock_location,
                    'quantity' => $deductQty,
                    'source' => 'expiry_clear',
                ]);
            }

            $balance->refresh();
            if ((float) $balance->quantity_on_hand <= 0.0001) {
                $balance->update([
                    'cleared_at' => now(),
                    'cleared_by' => $user->id,
                    'cleared_qty' => $deductQty,
                    'clear_reason' => $reason,
                ]);
                $otherActiveLots = StockReceiptLotBalance::query()
                    ->where('stock_receipt_id', (int) $receipt->id)
                    ->where('quantity_on_hand', '>', 0)
                    ->whereNull('cleared_at')
                    ->exists();
                if (! $otherActiveLots) {
                    $receipt->update([
                        'expiry_cleared_at' => now(),
                        'expiry_cleared_by' => $user->id,
                        'expiry_cleared_qty' => $deductQty,
                        'expiry_clear_reason' => $reason,
                        'expiry_clear_damage_id' => $damage?->id,
                    ]);
                }
            }

            $message = $deductQty > 0.0001
                ? 'Cleared batch and wrote off '
                    .rtrim(rtrim(number_format($deductQty, 3, '.', ''), '0'), '.')
                    .' from stock.'
                : 'Cleared batch from the expiring list (no stock left to write off).';

            return [
                'receipt' => $this->mapRowFresh($balance->fresh(), Carbon::today()->toDateString()),
                'damage' => $damage,
                'message' => $message,
            ];
        });
    }

    /** @param  \Illuminate\Support\Collection<string, Product>  $products
     *  @param  array<string, array{supplier_id: int, supplier_name: string|null}>  $supplierByInvoice
     *  @return array<string, mixed>
     */
    protected function mapRow(
        StockReceiptLotBalance $balance,
        string $today,
        $products,
        array $supplierByInvoice,
    ): array {
        $receipt = $balance->receipt;
        if (! $receipt) {
            throw new \LogicException('Stock lot balance is missing its receipt.');
        }

        $codeKey = strtolower((string) $balance->product_code);
        $product = $products->get($codeKey);
        $location = (string) $balance->stock_location;
        $onHand = max(0, (float) $balance->quantity_on_hand);

        $expiry = $receipt->expiry_date?->format('Y-m-d');
        $days = $expiry !== null
            ? (int) Carbon::parse($today)->diffInDays(Carbon::parse($expiry), false)
            : null;
        $status = $balance->cleared_at
            ? 'cleared'
            : ($days !== null && $days < 0 ? 'expired' : 'expiring');

        $invoiceKey = strtolower(trim((string) ($receipt->invoice_number ?? '')));
        $supplier = $invoiceKey !== '' ? ($supplierByInvoice[$invoiceKey] ?? null) : null;

        return [
            'id' => (int) $balance->id,
            'stock_receipt_id' => (int) $receipt->id,
            'product_code' => (string) $balance->product_code,
            'product_name' => $product?->product_name,
            'branch_id' => (int) $balance->branch_id,
            'branch_name' => $this->branchName((int) $balance->branch_id),
            'stock_location' => $location,
            'batch_no' => $receipt->batch_no,
            'expiry_date' => $expiry,
            'days_to_expiry' => $days,
            'status' => $status,
            'units_received' => round((float) $receipt->units_received, 3),
            'on_hand' => round($onHand, 3),
            'suggested_clear_qty' => round($onHand, 3),
            'cost_price' => $receipt->cost_price !== null ? round((float) $receipt->cost_price, 2) : null,
            'invoice_number' => $receipt->invoice_number,
            'supplier_id' => $supplier['supplier_id'] ?? null,
            'supplier_name' => $supplier['supplier_name'] ?? null,
            'received_at' => $receipt->created_at,
            'cleared_at' => $balance->cleared_at,
            'cleared_qty' => $balance->cleared_qty !== null
                ? round((float) $balance->cleared_qty, 3)
                : null,
            'clear_reason' => $balance->clear_reason,
            'clear_damage_id' => $receipt->expiry_clear_damage_id
                ? (int) $receipt->expiry_clear_damage_id
                : null,
            'pending_approval' => (bool) $balance->pending_action_request_id,
        ];
    }

    protected function rememberBranchNames(array $branchIds): void
    {
        $missing = array_values(array_filter(array_unique(array_map('intval', $branchIds)), function (int $id) {
            return $id > 0 && ! array_key_exists($id, $this->branchNames);
        }));
        if ($missing === []) {
            return;
        }

        $names = Branch::query()->whereIn('id', $missing)->pluck('branch_name', 'id');
        foreach ($missing as $id) {
            $this->branchNames[$id] = trim((string) ($names[$id] ?? ''));
        }
    }

    protected function branchName(int $branchId): string
    {
        $this->rememberBranchNames([$branchId]);

        return $this->branchNames[$branchId] ?? '';
    }

    /** @return array<string, mixed> */
    protected function mapRowFresh(StockReceiptLotBalance $balance, string $today): array
    {
        $balance->load('receipt');
        $receipt = $balance->receipt;
        if (! $receipt) {
            throw new \LogicException('Stock lot balance is missing its receipt.');
        }

        $products = Product::query()
            ->where('organization_id', (int) $receipt->organization_id)
            ->where('product_code', $receipt->product_code)
            ->get(['product_code', 'product_name', 'unit_id'])
            ->keyBy(fn ($p) => strtolower((string) $p->product_code));

        $invoiceNos = [trim((string) ($receipt->invoice_number ?? ''))];
        $suppliers = $this->suppliersByInvoiceNumber((int) $receipt->organization_id, array_filter($invoiceNos));

        return $this->mapRow($balance, $today, $products, $suppliers);
    }

    /**
     * @param  list<string>  $invoiceNos
     * @return array<string, array{supplier_id: int, supplier_name: string|null}>
     */
    protected function suppliersByInvoiceNumber(int $organizationId, array $invoiceNos): array
    {
        if ($invoiceNos === []) {
            return [];
        }

        $map = [];
        $invoices = LpoSupplierInvoice::query()
            ->whereIn('supplier_invoice_number', $invoiceNos)
            ->whereHas('lpo', fn ($lpo) => $lpo->where('organization_id', $organizationId))
            ->with(['supplier:id,supplier_name'])
            ->orderByDesc('id')
            ->get(['id', 'supplier_id', 'supplier_invoice_number']);

        foreach ($invoices as $inv) {
            $key = strtolower(trim((string) $inv->supplier_invoice_number));
            if ($key === '' || isset($map[$key])) {
                continue;
            }
            $map[$key] = [
                'supplier_id' => (int) $inv->supplier_id,
                'supplier_name' => $inv->supplier?->supplier_name,
            ];
        }

        return $map;
    }
}
