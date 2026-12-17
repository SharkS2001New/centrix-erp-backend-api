<?php

namespace App\Http\Controllers\Api\V1\Operations;

use App\Http\Controllers\Api\V1\Operations\Concerns\HandlesInventory;
use App\Http\Controllers\Api\V1\Operations\Concerns\HandlesBranchScope;
use App\Http\Controllers\Controller;
use App\Jobs\CompleteStockTakeSessionJob;
use App\Jobs\InitializeStockTakeSessionJob;
use App\Jobs\ResetStockTakeStocksJob;
use App\Jobs\SaveStockTakeCountsJob;
use App\Models\CurrentStock;
use App\Models\InventoryTransaction;
use App\Models\Product;
use App\Models\StockTakeLine;
use App\Models\StockTakeSession;
use App\Models\SerializedInventoryUnit;
use App\Models\User;
use App\Services\Accounting\StockTakeJournalService;
use App\Services\Background\BackgroundTaskService;
use App\Services\Catalog\ProductCatalogFilterService;
use App\Services\Catalog\ProductCatalogScopeService;
use App\Services\Erp\ErpContext;
use App\Services\Inventory\StockTakeApprovalService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class StockTakeOperationsController extends Controller
{
    use HandlesBranchScope;
    use HandlesInventory;

    private const SYNC_SAVE_LINE_LIMIT = 25;

    /** Complete sync when line count is at or below this; larger sessions use the queue. */
    private const SYNC_COMPLETE_LINE_LIMIT = 50;

    private const SYNC_RESET_LINE_LIMIT = 50;

    public function __construct(
        protected ErpContext $erp,
        protected ProductCatalogScopeService $catalogScope,
        protected BackgroundTaskService $tasks,
    ) {}

    public function initialize(Request $request, int $sessionId)
    {
        $session = $this->findScopedStockTakeSession($sessionId, $request->user());

        $existing = StockTakeLine::query()->where('session_id', $session->id)->count();
        if ($existing > 0) {
            return response()->json(
                $this->initializeStockTakeLines($session, $request)
            );
        }

        $task = $this->tasks->create('stock_take_initialize', $request->user(), [
            'session_id' => $session->id,
        ]);

        $this->tasks->dispatch(InitializeStockTakeSessionJob::class, $task);

        return response()->json([
            'message' => 'Stock take initialization queued.',
            'task_id' => $task->id,
        ], 202);
    }

    public function saveCounts(Request $request, int $sessionId)
    {
        $data = $request->validate([
            'lines' => ['required', 'array', 'min:1', 'max:5000'],
            'lines.*.id' => ['required', 'integer'],
            'lines.*.counted_quantity' => ['required', 'numeric'],
            'lines.*.counted_imeis' => ['sometimes', 'array', 'max:5000'],
            'lines.*.counted_imeis.*' => ['string'],
        ]);

        $session = $this->findScopedStockTakeSession($sessionId, $request->user());
        if ($session->status === 'completed') {
            throw new InvalidArgumentException('Session already completed.');
        }

        $lines = $data['lines'];
        if (count($lines) <= self::SYNC_SAVE_LINE_LIMIT) {
            return response()->json(
                $this->saveCountsSync($session, $lines)
            );
        }

        $task = $this->tasks->create('stock_take_save_counts', $request->user(), [
            'session_id' => $session->id,
            'lines' => $lines,
        ]);

        $this->tasks->dispatch(SaveStockTakeCountsJob::class, $task);

        return response()->json([
            'message' => 'Stock take counts save queued.',
            'task_id' => $task->id,
        ], 202);
    }

    /** @param  list<array{id: int, counted_quantity: float|int|string}>  $lines */
    public function saveCountsSync(StockTakeSession $session, array $lines): array
    {
        return DB::transaction(function () use ($session, $lines) {
            $branchOrganizationId = (int) DB::table('branches')
                ->where('id', $session->branch_id)
                ->value('organization_id');
            $organizationId = (int) ($session->organization_id ?? $branchOrganizationId);
            $updated = 0;

            foreach ($lines as $data) {
                $lineId = (int) ($data['id'] ?? 0);
                $line = StockTakeLine::query()
                    ->where('session_id', $session->id)
                    ->whereKey($lineId)
                    ->lockForUpdate()
                    ->first();
                if (! $line) {
                    continue;
                }

                $product = Product::query()
                    ->where('organization_id', $organizationId)
                    ->where('product_code', $line->product_code)
                    ->first(['organization_id', 'product_code', 'manage_stock', 'track_imei']);
                $countedQuantity = (float) ($data['counted_quantity'] ?? 0);
                $update = [
                    'counted_quantity' => $countedQuantity,
                    'is_counted' => true,
                ];

                if ($product?->track_imei) {
                    $imeis = $data['counted_imeis'] ?? null;
                    if (! is_array($imeis)) {
                        throw ValidationException::withMessages([
                            'counted_imeis' => ['Scan or import the IMEIs for this tracked product.'],
                        ]);
                    }
                    if (abs($countedQuantity - round($countedQuantity)) > 0.0001) {
                        throw ValidationException::withMessages([
                            'counted_quantity' => ['IMEI-tracked stock must be counted in whole devices.'],
                        ]);
                    }

                    $unitIds = app(\App\Services\Inventory\SerializedInventoryService::class)
                        ->resolveStockTakeImeis(
                            $product,
                            (int) $session->branch_id,
                            (string) $line->stock_location,
                            $imeis,
                        );
                    if (count($unitIds) !== (int) round($countedQuantity)) {
                        throw ValidationException::withMessages([
                            'counted_imeis' => ['Enter one IMEI for each whole device counted.'],
                        ]);
                    }
                    $update['counted_serial_unit_ids'] = $unitIds;
                } elseif (! empty($data['counted_imeis'])) {
                    throw ValidationException::withMessages([
                        'counted_imeis' => ['IMEI counts are only available for IMEI-tracked products.'],
                    ]);
                }

                $line->update($update);
                $updated++;
            }

            return [
                'session_id' => $session->id,
                'updated' => $updated,
            ];
        }, 5);
    }

    public function serialVariances(Request $request, int $sessionId)
    {
        $session = $this->findScopedStockTakeSession($sessionId, $request->user());

        return response()->json([
            'session_id' => (int) $session->id,
            'variances' => $this->serialVarianceRows($session, $request->user()),
        ]);
    }

    public function resolveMissingSerials(Request $request, int $sessionId)
    {
        $session = $this->findScopedStockTakeSession($sessionId, $request->user());
        if ($session->status === 'completed') {
            throw new InvalidArgumentException('Session already completed.');
        }
        if (! app(StockTakeApprovalService::class)->canApprove($request->user())) {
            abort(403, 'Only a stock take approver can mark missing devices lost or damaged.');
        }

        $data = $request->validate([
            'dispositions' => ['required', 'array', 'min:1', 'max:5000'],
            'dispositions.*.line_id' => ['required', 'integer'],
            'dispositions.*.unit_id' => ['required', 'integer', 'distinct'],
            'dispositions.*.disposition' => ['required', 'in:lost,damaged'],
        ]);

        return DB::transaction(function () use ($session, $request, $data) {
            $session = StockTakeSession::query()
                ->whereKey($session->id)
                ->lockForUpdate()
                ->firstOrFail();
            if ($session->status === 'completed') {
                throw new InvalidArgumentException('Session already completed.');
            }

            StockTakeLine::query()
                ->where('session_id', $session->id)
                ->lockForUpdate()
                ->get();
            $variances = $this->serialVarianceRows($session, $request->user());
            if (collect($variances)->contains(fn ($row) => count($row['stale_devices']) > 0)) {
                throw ValidationException::withMessages([
                    'dispositions' => ['Stock changed after the device count. Refresh and recount before resolving missing devices.'],
                ]);
            }

            $missingByLine = collect($variances)->mapWithKeys(fn ($row) => [
                (int) $row['line_id'] => collect($row['missing_devices'])->keyBy('id'),
            ]);
            $seen = [];
            foreach ($data['dispositions'] as $entry) {
                $lineId = (int) $entry['line_id'];
                $unitId = (int) $entry['unit_id'];
                if (! isset($missingByLine[$lineId][$unitId]) || isset($seen[$unitId])) {
                    throw ValidationException::withMessages([
                        'dispositions' => ['Each disposition must refer to a currently missing device in this stock take.'],
                    ]);
                }
                $seen[$unitId] = true;
            }

            $missingIds = $missingByLine->flatMap(fn ($units) => $units->keys())
                ->map(fn ($id) => (int) $id)
                ->sort()
                ->values()
                ->all();
            $providedIds = array_keys($seen);
            sort($providedIds);
            if ($missingIds !== $providedIds) {
                throw ValidationException::withMessages([
                    'dispositions' => ['Choose lost or damaged for every registered device missing from the count.'],
                ]);
            }

            $linesById = StockTakeLine::query()
                ->where('session_id', $session->id)
                ->whereIn('id', collect($data['dispositions'])->pluck('line_id')->unique())
                ->get()
                ->keyBy('id');
            $resolvedByLine = [];
            $inventory = app(\App\Services\Inventory\SerializedInventoryService::class);
            $organizationId = (int) ($request->user()->organization_id
                ?? DB::table('branches')->where('id', $session->branch_id)->value('organization_id'));

            foreach ($data['dispositions'] as $entry) {
                $line = $linesById->get((int) $entry['line_id']);
                if (! $line) {
                    throw ValidationException::withMessages([
                        'dispositions' => ['A stock take line was not found. Refresh and try again.'],
                    ]);
                }
                $this->lockCurrentStockForUpdate((string) $line->product_code, (int) $session->branch_id);
                $unit = $inventory->markStockTakeUnitUnaccounted(
                    (int) $entry['unit_id'],
                    $organizationId,
                    $session,
                    $request->user(),
                    (string) $entry['disposition'],
                );
                if ((string) $unit->product_code !== (string) $line->product_code
                    || (string) $unit->stock_location !== (string) $line->stock_location) {
                    throw ValidationException::withMessages([
                        'dispositions' => ['The missing device does not match its stock take line.'],
                    ]);
                }
                $resolvedByLine[$line->id]['line'] = $line;
                $resolvedByLine[$line->id]['unit_ids'][] = (int) $unit->id;
            }

            foreach ($resolvedByLine as $resolved) {
                /** @var StockTakeLine $line */
                $line = $resolved['line'];
                $unitIds = $resolved['unit_ids'];
                $this->postStockLedger([
                    'branch_id' => $session->branch_id,
                    'product_code' => $line->product_code,
                    'stock_location' => $line->stock_location,
                    'transaction_type' => 'STOCK_TAKE',
                    'reference_type' => 'stock_take_session',
                    'reference_id' => $session->id,
                    'quantity_change' => -count($unitIds),
                    'serial_unit_ids' => $unitIds,
                    'created_by' => $request->user()->id,
                    'notes' => 'Stock take missing devices marked lost or damaged',
                ]);
            }

            return response()->json([
                'session_id' => (int) $session->id,
                'resolved' => count($data['dispositions']),
            ]);
        }, 5);
    }

    public function initializeStockTakeLines(StockTakeSession $session, Request $request): array
    {
        if ($session->status === 'completed') {
            throw new InvalidArgumentException('Session already completed.');
        }

        $existing = StockTakeLine::query()->where('session_id', $session->id)->count();
        if ($existing > 0) {
            return [
                'session' => $session,
                'lines_created' => 0,
                'already_initialized' => true,
            ];
        }

        $branchId = (int) $session->branch_id;
        $request->merge(['branch_id' => $branchId]);

        $productQuery = Product::query()
            ->whereNull('deleted_at')
            ->where('manage_stock', true);
        $this->catalogScope->scopeForUser($productQuery, $request->user(), $request);
        ProductCatalogFilterService::applyTaxonomyFilters(
            $productQuery,
            $session->filter_category_id ? (int) $session->filter_category_id : null,
            $session->filter_subcategory_id ? (int) $session->filter_subcategory_id : null,
            $session->filter_supplier_id ? (int) $session->filter_supplier_id : null,
        );
        $productCodes = $productQuery->pluck('product_code');

        $stockByCode = CurrentStock::query()
            ->where('branch_id', $branchId)
            ->get()
            ->keyBy('product_code');

        $loc = (string) $session->stock_location;
        $rows = [];

        foreach ($productCodes as $code) {
            $stock = $stockByCode->get($code);
            $shopQty = (float) ($stock->shop_quantity ?? 0);
            $storeQty = (float) ($stock->store_quantity ?? 0);

            if ($loc === 'both' || $loc === 'shop') {
                $rows[] = [
                    'session_id' => $session->id,
                    'product_code' => $code,
                    'stock_location' => 'shop',
                    'system_quantity' => $shopQty,
                    'counted_quantity' => $shopQty,
                    'is_counted' => false,
                ];
            }
            if ($loc === 'both' || $loc === 'store') {
                $rows[] = [
                    'session_id' => $session->id,
                    'product_code' => $code,
                    'stock_location' => 'store',
                    'system_quantity' => $storeQty,
                    'counted_quantity' => $storeQty,
                    'is_counted' => false,
                ];
            }
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            StockTakeLine::insert($chunk);
        }

        return [
            'session' => $session->fresh(),
            'lines_created' => count($rows),
            'already_initialized' => false,
        ];
    }

    public function complete(Request $request, int $sessionId)
    {
        $session = $this->findScopedStockTakeSession($sessionId, $request->user());

        if (! app(StockTakeApprovalService::class)->canApprove($request->user())) {
            $actionRequest = app(StockTakeApprovalService::class)->requestCompletion($request->user(), $session);

            return response()->json([
                'message' => 'Stock take completion submitted for admin approval.',
                'pending_approval' => true,
                'action_request_id' => (int) $actionRequest->id,
            ], 202);
        }

        $lineCount = StockTakeLine::query()->where('session_id', $session->id)->count();
        if ($lineCount <= self::SYNC_COMPLETE_LINE_LIMIT) {
            return response()->json(
                $this->completeStockTakeSession($session, $request->user())
            );
        }

        $task = $this->tasks->create('stock_take_complete', $request->user(), [
            'session_id' => $session->id,
            'user_id' => $request->user()->id,
            'line_count' => $lineCount,
        ]);

        $this->tasks->dispatch(CompleteStockTakeSessionJob::class, $task);

        return response()->json([
            'message' => 'Stock take completion queued.',
            'task_id' => $task->id,
        ], 202);
    }

    public function resetStocks(Request $request, int $sessionId)
    {
        $session = $this->findScopedStockTakeSession($sessionId, $request->user());

        if ($session->status === 'completed') {
            throw new InvalidArgumentException('Session already completed.');
        }

        $hasCounted = StockTakeLine::query()
            ->where('session_id', $session->id)
            ->where('is_counted', true)
            ->exists();
        if ($hasCounted) {
            throw new InvalidArgumentException(
                'Cannot reset stocks after counts have been saved. Start a new stock take session instead.',
            );
        }

        $lineCount = StockTakeLine::query()->where('session_id', $session->id)->count();
        if ($lineCount === 0) {
            throw new InvalidArgumentException('Initialize the stock take before resetting stocks.');
        }

        if ($lineCount <= self::SYNC_RESET_LINE_LIMIT) {
            return response()->json(
                $this->resetStockTakeStocksSync($session, $request->user())
            );
        }

        $task = $this->tasks->create('stock_take_reset_stocks', $request->user(), [
            'session_id' => $session->id,
            'user_id' => $request->user()->id,
            'line_count' => $lineCount,
        ]);

        $this->tasks->dispatch(ResetStockTakeStocksJob::class, $task);

        return response()->json([
            'message' => 'Stock reset queued.',
            'task_id' => $task->id,
        ], 202);
    }

    public function resetStockTakeStocksSync(StockTakeSession $session, User $user): array
    {
        $session->refresh();
        if ($session->status === 'completed') {
            throw new InvalidArgumentException('Session already completed.');
        }

        // Refuse IMEI stock before any line is zeroed, so a large reset does
        // not leave the first batches at zero and the rest untouched.
        $this->assertStockTakeResetHasNoImeiOnHand($session, $user);

        $lineIds = StockTakeLine::query()
            ->where('session_id', $session->id)
            ->orderBy('id')
            ->pluck('id');

        $linesUpdated = 0;
        $ledgerPosts = 0;
        foreach ($lineIds->chunk(20) as $chunk) {
            $result = $this->runInventoryDeadlockSafe(function () use ($session, $user, $chunk) {
                return $this->resetStockTakeLines($session, $user, $chunk->all());
            });
            $linesUpdated += (int) ($result['lines_updated'] ?? 0);
            $ledgerPosts += (int) ($result['ledger_adjustments'] ?? 0);
        }

        return [
            'session_id' => $session->id,
            'lines_updated' => $linesUpdated,
            'ledger_adjustments' => $ledgerPosts,
        ];
    }

    private function assertStockTakeResetHasNoImeiOnHand(StockTakeSession $session, User $user): void
    {
        $orgId = (int) ($user->organization_id
            ?? DB::table('branches')->where('id', $session->branch_id)->value('organization_id'));
        $lines = StockTakeLine::query()
            ->where('session_id', $session->id)
            ->get(['product_code', 'stock_location']);
        if ($lines->isEmpty()) {
            return;
        }

        $imeiCodes = Product::query()
            ->where('organization_id', $orgId)
            ->whereIn('product_code', $lines->pluck('product_code')->unique()->values())
            ->where('track_imei', true)
            ->pluck('product_code')
            ->map(fn ($code) => (string) $code)
            ->all();
        $imeiLookup = array_fill_keys($imeiCodes, true);

        foreach ($lines as $line) {
            if (! isset($imeiLookup[(string) $line->product_code])) {
                continue;
            }
            $liveQty = $this->stockOnHand(
                (string) $line->product_code,
                (int) $session->branch_id,
                (string) $line->stock_location,
            );
            if (abs($liveQty) >= 0.0001) {
                throw new InvalidArgumentException(
                    'IMEI-tracked stock cannot be reset to zero. Count the devices and explicitly mark missing units lost or damaged.',
                );
            }
        }
    }

    /**
     * @param  list<int>  $lineIds
     * @return array{lines_updated: int, ledger_adjustments: int}
     */
    private function resetStockTakeLines(StockTakeSession $session, User $user, array $lineIds): array
    {
        if ($lineIds === []) {
            return ['lines_updated' => 0, 'ledger_adjustments' => 0];
        }

        $lockedSession = StockTakeSession::query()
            ->where('id', $session->id)
            ->lockForUpdate()
            ->firstOrFail();

        if ($lockedSession->status === 'completed') {
            throw new InvalidArgumentException('Session already completed.');
        }

        $lines = StockTakeLine::query()
            ->where('session_id', $lockedSession->id)
            ->whereIn('id', $lineIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $orgId = (int) ($user->organization_id
            ?? DB::table('branches')->where('id', $lockedSession->branch_id)->value('organization_id'));
        $products = Product::query()
            ->where('organization_id', $orgId)
            ->whereIn('product_code', $lines->pluck('product_code')->unique()->values())
            ->get(['product_code', 'branch_id', 'manage_stock', 'track_imei', 'last_cost_price'])
            ->groupBy('product_code')
            ->map(function ($group) use ($lockedSession) {
                $sessionBranchId = (int) $lockedSession->branch_id;
                $managing = $group->filter(fn ($product) => (bool) $product->manage_stock);
                $pool = $managing->isNotEmpty() ? $managing : $group;

                return $pool->sortBy(function ($product) use ($sessionBranchId) {
                    if ((int) $product->branch_id === $sessionBranchId) {
                        return 0;
                    }

                    return $product->branch_id === null ? 1 : 2;
                })->first();
            });

        $ledgerPosts = 0;
        $linesUpdated = 0;

        foreach ($lines as $line) {
            $product = $products->get($line->product_code);
            if (! $product || ! $product->manage_stock) {
                continue;
            }

            $this->lockCurrentStockForUpdate(
                (string) $line->product_code,
                (int) $lockedSession->branch_id,
            );
            $liveQty = $this->stockOnHand(
                (string) $line->product_code,
                (int) $lockedSession->branch_id,
                (string) $line->stock_location,
            );

            if (abs($liveQty) >= 0.0001) {
                if ($product->track_imei) {
                    throw new InvalidArgumentException(
                        'IMEI-tracked stock cannot be reset to zero. Count the devices and explicitly mark missing units lost or damaged.',
                    );
                }
                $unitCost = max(0, (float) ($product->last_cost_price ?? 0));

                $this->postStockLedger([
                    'branch_id' => $lockedSession->branch_id,
                    'product_code' => $line->product_code,
                    'stock_location' => $line->stock_location,
                    'transaction_type' => 'STOCK_TAKE',
                    'reference_type' => 'stock_take_session',
                    'reference_id' => $lockedSession->id,
                    'quantity_change' => -$liveQty,
                    'unit_cost' => $unitCost > 0 ? $unitCost : null,
                    'created_by' => $user->id,
                    'notes' => 'Stock take reset to zero',
                ], true);
                $ledgerPosts++;
            }

            $line->update([
                'system_quantity' => 0,
                'counted_quantity' => 0,
                'is_counted' => false,
                'counted_serial_unit_ids' => null,
            ]);
            $linesUpdated++;
        }

        return [
            'lines_updated' => $linesUpdated,
            'ledger_adjustments' => $ledgerPosts,
        ];
    }

    /**
     * @return list<array{
     *   line_id: int,
     *   product_code: string,
     *   product_name: string,
     *   size_label: string|null,
     *   stock_location: string,
     *   missing_devices: list<array<string, mixed>>,
     *   stale_devices: list<array<string, mixed>>
     * }>
     */
    private function serialVarianceRows(StockTakeSession $session, User $user): array
    {
        $organizationId = (int) ($user->organization_id
            ?? DB::table('branches')->where('id', $session->branch_id)->value('organization_id'));
        $lines = StockTakeLine::query()
            ->where('session_id', $session->id)
            ->where('is_counted', true)
            ->get();
        $productByCode = Product::query()
            ->where('organization_id', $organizationId)
            ->whereIn('product_code', $lines->pluck('product_code')->unique())
            ->get(['product_code', 'product_name', 'size_label', 'track_imei'])
            ->keyBy('product_code');

        $variances = [];
        foreach ($lines as $line) {
            $product = $productByCode->get($line->product_code);
            if (! $product?->track_imei) {
                continue;
            }

            $countedIds = collect((array) $line->counted_serial_unit_ids)
                ->map(fn ($id) => (int) $id)
                ->filter(fn ($id) => $id > 0)
                ->unique()
                ->values();
            $activeUnits = SerializedInventoryUnit::query()
                ->where('organization_id', $organizationId)
                ->where('product_code', $line->product_code)
                ->where('branch_id', $session->branch_id)
                ->where('stock_location', $line->stock_location)
                ->whereIn('status', ['available', 'allocated'])
                ->with(['identifiers', 'assignedUser'])
                ->orderBy('id')
                ->get();
            $activeIds = $activeUnits->pluck('id')->map(fn ($id) => (int) $id);
            $missing = $activeUnits
                ->filter(fn (SerializedInventoryUnit $unit) => ! $countedIds->contains((int) $unit->id))
                ->map(fn (SerializedInventoryUnit $unit) => [
                    'id' => (int) $unit->id,
                    'imei' => $unit->imei,
                    'imei_2' => $unit->imei_2,
                    'status' => (string) $unit->status,
                    'assigned_user_id' => $unit->assigned_user_id ? (int) $unit->assigned_user_id : null,
                    'assigned_user_name' => $unit->assignedUser?->full_name,
                ])
                ->values()
                ->all();

            $staleIds = $countedIds->diff($activeIds)->values();
            $stale = $staleIds->isEmpty()
                ? []
                : SerializedInventoryUnit::query()
                    ->where('organization_id', $organizationId)
                    ->whereIn('id', $staleIds)
                    ->with(['identifiers', 'assignedUser'])
                    ->orderBy('id')
                    ->get()
                    ->map(fn (SerializedInventoryUnit $unit) => [
                        'id' => (int) $unit->id,
                        'imei' => $unit->imei,
                        'imei_2' => $unit->imei_2,
                        'status' => (string) $unit->status,
                        'branch_id' => (int) $unit->branch_id,
                        'stock_location' => (string) $unit->stock_location,
                        'assigned_user_id' => $unit->assigned_user_id ? (int) $unit->assigned_user_id : null,
                        'assigned_user_name' => $unit->assignedUser?->full_name,
                    ])
                    ->values()
                    ->all();

            if ($missing !== [] || $stale !== []) {
                $variances[] = [
                    'line_id' => (int) $line->id,
                    'product_code' => (string) $line->product_code,
                    'product_name' => (string) ($product->product_name ?? $line->product_code),
                    'size_label' => $product->size_label,
                    'stock_location' => (string) $line->stock_location,
                    'missing_devices' => $missing,
                    'stale_devices' => $stale,
                ];
            }
        }

        return $variances;
    }

    public function completeStockTakeSession(StockTakeSession $session, User $user): StockTakeSession
    {
        $session->refresh();
        if ($session->status === 'completed') {
            return $session;
        }

        // A full-store session is hundreds of lines. One transaction holds every
        // stock row until the end, then a sale deadlocks it and the queue rolls
        // the whole count back. Commit in small batches; a retry is safe because
        // a line already at the counted balance has no variance left to post.
        // Shop lines first. Each shop alignment restores the store balance it
        // read, which is still the receipt. Store counts run after that and
        // are the last write, so a shop line cannot put the store back.
        $lineIds = StockTakeLine::query()
            ->where('session_id', $session->id)
            ->where('is_counted', true)
            ->orderByRaw("CASE WHEN stock_location = 'store' THEN 1 ELSE 0 END")
            ->orderBy('id')
            ->pluck('id');

        foreach ($lineIds->chunk(20) as $chunk) {
            $this->runInventoryDeadlockSafe(function () use ($session, $user, $chunk) {
                $this->applyCountedStockTakeLines($session, $user, $chunk->all());
            });
        }

        // A shop alignment can restore the store to the balance it read before
        // the store count. Pin each counted location on its own, then copy
        // that on-hand figure onto the product so the catalogue matches the
        // closed stock take.
        $this->pinCountedStockTakeBalances($session);

        return $this->runInventoryDeadlockSafe(function () use ($session, $user) {
            $lockedSession = StockTakeSession::query()
                ->where('id', $session->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedSession->status !== 'completed') {
                $lockedSession->update([
                    'status' => 'completed',
                    'completed_by' => $user->id,
                    'completed_at' => now(),
                ]);
            }

            $gate = $this->erp->gateForUser($user);
            app(StockTakeJournalService::class)->postIfEnabled(
                $lockedSession->fresh(),
                $this->stockTakeVarianceLinesFromLedger($lockedSession),
                $user,
                $gate,
            );

            return $lockedSession->fresh();
        });
    }

    private function pinCountedStockTakeBalances(StockTakeSession $session): void
    {
        $lines = StockTakeLine::query()
            ->where('session_id', $session->id)
            ->where('is_counted', true)
            ->whereNull('counted_serial_unit_ids')
            ->orderBy('id')
            ->get(['id', 'product_code', 'stock_location', 'counted_quantity']);

        foreach ($lines->chunk(20) as $chunk) {
            $this->runInventoryDeadlockSafe(function () use ($session, $chunk) {
                foreach ($chunk as $line) {
                    $this->pinStockLocationQuantity(
                        (string) $line->product_code,
                        (int) $session->branch_id,
                        (string) $line->stock_location,
                        (float) $line->counted_quantity,
                    );
                }
            });
        }
    }

    /**
     * @param  list<int>  $lineIds
     */
    private function applyCountedStockTakeLines(StockTakeSession $session, User $user, array $lineIds): void
    {
        if ($lineIds === []) {
            return;
        }

        $lockedSession = StockTakeSession::query()
            ->where('id', $session->id)
            ->lockForUpdate()
            ->firstOrFail();

        if ($lockedSession->status === 'completed') {
            return;
        }

        $lines = StockTakeLine::query()
            ->where('session_id', $lockedSession->id)
            ->whereIn('id', $lineIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
        $orgId = (int) ($user->organization_id
            ?? DB::table('branches')->where('id', $lockedSession->branch_id)->value('organization_id'));
        $productRows = collect();
        foreach ($lines->pluck('product_code')->unique()->chunk(1000) as $productCodes) {
            $productRows = $productRows->concat(
                Product::query()
                    ->where('organization_id', $orgId)
                    ->whereIn('product_code', $productCodes)
                    ->get(['product_code', 'branch_id', 'manage_stock', 'track_imei', 'last_cost_price']),
            );
        }
        $sessionBranchId = (int) $lockedSession->branch_id;
        $products = $productRows
            ->groupBy('product_code')
            ->map(function ($group) use ($sessionBranchId) {
                $managing = $group->filter(fn ($product) => (bool) $product->manage_stock);
                $pool = $managing->isNotEmpty() ? $managing : $group;

                return $pool->sortBy(function ($product) use ($sessionBranchId) {
                    if ((int) $product->branch_id === $sessionBranchId) {
                        return 0;
                    }

                    return $product->branch_id === null ? 1 : 2;
                })->first();
            });

        foreach ($lines as $line) {
                $product = $products->get($line->product_code);
                if (! $product || ! $product->manage_stock) {
                    continue;
                }
                $this->trackImeiCache[$orgId.'|'.$line->product_code] = (bool) $product->track_imei;

                // Untouched defaults must not rewrite live stock (would undo POS sales/receipts).
                if (! (bool) ($line->is_counted ?? false)) {
                    continue;
                }

                // Lock on-hand before reading so counted becomes the ERP balance for this SKU/location.
                $this->lockCurrentStockForUpdate(
                    (string) $line->product_code,
                    (int) $lockedSession->branch_id,
                );
                $stockLocation = $this->normalizeStockLocation((string) $line->stock_location);
                $liveQty = $this->stockOnHand(
                    (string) $line->product_code,
                    (int) $lockedSession->branch_id,
                    $stockLocation,
                );
                $otherLocationBefore = $this->stockOnHand(
                    (string) $line->product_code,
                    (int) $lockedSession->branch_id,
                    $stockLocation === 'store' ? 'shop' : 'store',
                );
                if ($product->track_imei) {
                    $countedIds = collect((array) $line->counted_serial_unit_ids)
                        ->map(fn ($id) => (int) $id)
                        ->filter(fn ($id) => $id > 0)
                        ->unique()
                        ->values();
                    if ($countedIds->count() !== (int) round((float) $line->counted_quantity)) {
                        throw ValidationException::withMessages([
                            'counted_imeis' => ['Save one scanned IMEI for each whole device before closing the stock take.'],
                        ]);
                    }

                    $activeIds = SerializedInventoryUnit::query()
                        ->where('organization_id', $orgId)
                        ->where('product_code', $line->product_code)
                        ->where('branch_id', $lockedSession->branch_id)
                        ->where('stock_location', $line->stock_location)
                        ->whereIn('status', ['available', 'allocated'])
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->pluck('id')
                        ->map(fn ($id) => (int) $id);
                    if ($countedIds->diff($activeIds)->isNotEmpty()) {
                        throw ValidationException::withMessages([
                            'counted_imeis' => ['A scanned device changed stock status after it was counted. Refresh and recount.'],
                        ]);
                    }
                    if ($activeIds->diff($countedIds)->isNotEmpty()) {
                        throw ValidationException::withMessages([
                            'counted_imeis' => ['Choose lost or damaged for every registered device missing from the count.'],
                        ]);
                    }
                    if (abs($liveQty - $activeIds->count()) >= 0.0001) {
                        throw ValidationException::withMessages([
                            'counted_imeis' => ['The stock ledger does not match registered IMEI devices. Reconcile inventory before closing this stock take.'],
                        ]);
                    }

                    $line->system_quantity = $liveQty;
                    $line->save();
                    continue;
                }
                $variance = (float) $line->counted_quantity - $liveQty;

                $line->system_quantity = $liveQty;
                $line->save();

                if (abs($variance) < 0.0001) {
                    continue;
                }

                $unitCost = max(0, (float) ($product->last_cost_price ?? 0));

                $this->postStockLedger([
                    'branch_id' => $lockedSession->branch_id,
                    'product_code' => $line->product_code,
                    'stock_location' => $stockLocation,
                    'transaction_type' => 'STOCK_TAKE',
                    'reference_type' => 'stock_take_session',
                    'reference_id' => $lockedSession->id,
                    'quantity_change' => $variance,
                    'unit_cost' => $unitCost > 0 ? $unitCost : null,
                    'created_by' => $user->id,
                    'notes' => 'Stock take variance',
                ], true);
                $this->alignStockLocationBalance(
                    (string) $line->product_code,
                    (int) $lockedSession->branch_id,
                    $stockLocation,
                    (float) $line->counted_quantity,
                    $otherLocationBefore,
                );
            }
    }

    /**
     * Journal from the posted variances so a retry after a partial close still
     * records every movement, and a second run does not post the entry twice.
     */
    private function stockTakeVarianceLinesFromLedger(StockTakeSession $session)
    {
        return InventoryTransaction::query()
            ->where('reference_type', 'stock_take_session')
            ->where('reference_id', $session->id)
            ->where('transaction_type', 'STOCK_TAKE')
            ->where('notes', 'Stock take variance')
            ->orderBy('id')
            ->get()
            ->map(function (InventoryTransaction $transaction) {
                $line = new StockTakeLine;
                $line->product_code = $transaction->product_code;
                $line->stock_location = $transaction->stock_location;
                $line->system_quantity = $transaction->quantity_before;
                $line->counted_quantity = $transaction->quantity_after;

                return $line;
            });
    }
}
