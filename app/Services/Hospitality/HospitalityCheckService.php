<?php

namespace App\Services\Hospitality;

use App\Models\HospitalityCheck;
use App\Models\HospitalityCheckLine;
use App\Models\HospitalityCheckPayment;
use App\Models\HospitalityFloorTable;
use App\Models\HospitalityOutlet;
use App\Models\Organization;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\User;
use App\Models\Vat;
use App\Support\SqlLikeSearch;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class HospitalityCheckService
{
    /** Draft + collectible statuses that can still receive payments / edits. */
    public const EDITABLE_STATUSES = ['open', 'unpaid', 'partially_paid', 'held'];

    /** Legacy aliases still accepted when reading older rows before migrate. */
    public const COLLECTIBLE_STATUSES = ['unpaid', 'partially_paid', 'held'];

    public const PAID_STATUSES = ['paid', 'settled'];

    public const VOID_ORDER_NAME = 'Void order';

    public function ensureDefaultOutlet(Organization $org, ?int $branchId = null): HospitalityOutlet
    {
        $this->ensureNamedOutlet($org, $branchId, 'MAIN', 'Main bar', 'bar');
        $this->ensureNamedOutlet($org, $branchId, 'HOTEL', 'Hotel / restaurant', 'restaurant');

        return HospitalityOutlet::query()
            ->where('organization_id', $org->id)
            ->where('is_active', true)
            ->orderBy('id')
            ->firstOrFail();
    }

    protected function ensureNamedOutlet(
        Organization $org,
        ?int $branchId,
        string $code,
        string $name,
        string $outletType,
    ): HospitalityOutlet {
        $existing = HospitalityOutlet::query()
            ->where('organization_id', $org->id)
            ->where('code', $code)
            ->first();

        if ($existing) {
            if (! $existing->is_active) {
                $existing->update(['is_active' => true]);
            }

            return $existing->fresh();
        }

        return HospitalityOutlet::create([
            'organization_id' => $org->id,
            'branch_id' => $branchId,
            'code' => $code,
            'name' => $name,
            'outlet_type' => $outletType,
            'is_active' => true,
        ]);
    }

    /**
     * Open a till ticket. Never leaves a blank open order: the first product or room stay
     * is written in the same transaction.
     *
     * @param  array{
     *   product_code?: string,
     *   qty?: float|int|string,
     *   room_id?: int,
     *   nights?: int,
     *   checkout_at?: string,
     *   guest_name?: string|null
     * }  $firstItem
     */
    public function openCheck(
        Organization $org,
        User $user,
        ?int $branchId = null,
        ?int $outletId = null,
        ?int $floorTableId = null,
        array $firstItem = [],
    ): HospitalityCheck {
        $productCode = trim((string) ($firstItem['product_code'] ?? ''));
        $roomId = isset($firstItem['room_id']) ? (int) $firstItem['room_id'] : 0;
        if ($productCode === '' && $roomId < 1) {
            throw ValidationException::withMessages([
                'lines' => ['Add an item to open an order. Blank checks are not saved as orders.'],
            ]);
        }

        return DB::transaction(function () use ($org, $user, $branchId, $outletId, $floorTableId, $firstItem, $productCode, $roomId) {
            $outlet = $outletId
                ? HospitalityOutlet::query()
                    ->where('organization_id', $org->id)
                    ->where('id', $outletId)
                    ->where('is_active', true)
                    ->firstOrFail()
                : app(HospitalityPosCatalogService::class)->resolveOutletForUser($org, $user, null);

            $tableId = null;
            $serviceMode = 'counter';
            if ($floorTableId) {
                $table = $this->resolveFloorTable($org, (int) $outlet->id, $floorTableId);
                $tableId = $table->id;
                $serviceMode = 'table';
            }

            $check = $this->reusableEmptyOpenCheck($org, $user, (int) $outlet->id);
            if ($check) {
                $check->update([
                    'branch_id' => $branchId ?? $outlet->branch_id,
                    'floor_table_id' => $tableId,
                    'service_mode' => $serviceMode,
                    'opened_at' => $check->opened_at ?? now(),
                ]);
                $check = $check->fresh();
            } else {
                $check = HospitalityCheck::create([
                    'organization_id' => $org->id,
                    'branch_id' => $branchId ?? $outlet->branch_id,
                    'outlet_id' => $outlet->id,
                    'floor_table_id' => $tableId,
                    'check_number' => $this->nextCheckNumber((int) $org->id),
                    'status' => 'open',
                    'service_mode' => $serviceMode,
                    'opened_by' => $user->id,
                    'subtotal' => 0,
                    'vat_total' => 0,
                    'service_charge' => 0,
                    'total' => 0,
                    'amount_paid' => 0,
                    'opened_at' => now(),
                ]);
            }

            if ($productCode !== '') {
                return $this->addProductLine(
                    $check,
                    $productCode,
                    isset($firstItem['qty']) ? (float) $firstItem['qty'] : 1,
                );
            }

            $nights = max(1, (int) ($firstItem['nights'] ?? 1));
            $checkoutAt = Carbon::parse((string) ($firstItem['checkout_at'] ?? now()->addDay()));

            return app(HospitalityPosRoomSaleService::class)->addRoomStayLine(
                $check,
                $org,
                $roomId,
                $nights,
                $checkoutAt,
                isset($firstItem['guest_name']) ? (string) $firstItem['guest_name'] : null,
            );
        });
    }

    /** Drop leftover blank POS drafts so they never appear as open F&B orders. */
    public function discardEmptyOpenDrafts(int $organizationId, ?int $openedBy = null): int
    {
        $query = HospitalityCheck::query()
            ->where('organization_id', $organizationId)
            ->where('status', 'open')
            ->where('amount_paid', 0)
            ->where(function ($q) {
                $q->whereNull('total')->orWhere('total', '<=', 0);
            })
            ->whereDoesntHave('lines');
        if ($openedBy) {
            $query->where('opened_by', $openedBy);
        }

        return (int) $query->delete();
    }

    protected function abandonIfEmptyOpenDraft(HospitalityCheck $check): ?HospitalityCheck
    {
        if ($check->status !== 'open' || round((float) $check->amount_paid, 2) > 0) {
            return $check;
        }
        if ($check->lines()->count() > 0 || round((float) $check->total, 2) > 0) {
            return $check;
        }
        $check->delete();

        return null;
    }

    /** Reuse this cashier's unused open draft so pay/sync does not leave an extra empty check number. */
    protected function reusableEmptyOpenCheck(Organization $org, User $user, int $outletId): ?HospitalityCheck
    {
        return HospitalityCheck::query()
            ->where('organization_id', $org->id)
            ->where('outlet_id', $outletId)
            ->where('opened_by', $user->id)
            ->where('status', 'open')
            ->where('amount_paid', 0)
            ->where(function ($q) {
                $q->whereNull('total')->orWhere('total', 0);
            })
            ->whereDoesntHave('lines')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Replay a Hotel POS offline cash ticket: open → lines → settle (idempotent).
     *
     * @param  list<array{product_code: string, qty?: float|int|string}>  $lines
     * @param  list<array{method_code: string, amount: float|int|string, reference?: ?string}>  $payments
     * @param  array<string, mixed>  $input
     */
    public function ingestOfflineCashCheck(
        Organization $org,
        User $user,
        array $lines,
        array $payments,
        array $input = [],
    ): HospitalityCheck {
        $idempotency = app(HospitalityOfflineCheckoutIdempotency::class);
        $existing = $idempotency->findExisting($user, $input);
        if ($existing) {
            return $this->presentable($existing);
        }

        $sourceCheckId = isset($input['source_check_id']) ? (int) $input['source_check_id'] : 0;

        // Online local-first: settle the open check that was already built on the server.
        if ($sourceCheckId > 0) {
            return DB::transaction(function () use ($org, $user, $payments, $lines, $input, $idempotency, $sourceCheckId) {
                $again = $idempotency->findExisting($user, $input);
                if ($again) {
                    return $this->presentable($again);
                }

                $check = $this->findOwnedCheck($sourceCheckId, (int) $org->id);
                if (in_array($check->status, ['paid', 'settled', 'posted_to_folio'], true)) {
                    if (Schema::hasColumn('hospitality_checks', 'meta')) {
                        $stamped = $idempotency->stampMeta(
                            is_array($check->meta) ? $check->meta : [],
                            $input,
                        );
                        $check->update(['meta' => $stamped]);
                    }

                    return $this->presentable($check->fresh());
                }

                if ($check->status === 'void') {
                    throw ValidationException::withMessages([
                        'check' => ['This check was voided and cannot be synced as a sale.'],
                    ]);
                }

                if ($lines !== []) {
                    $check = $this->replaceProductLinesFromOfflinePayload($check, $lines);
                } elseif ($check->lines()->count() < 1) {
                    throw ValidationException::withMessages([
                        'lines' => ['Offline check has no lines.'],
                    ]);
                }

                $settlePayments = $payments !== [] ? $payments : [[
                    'method_code' => 'CASH',
                    'amount' => (float) $check->total,
                ]];
                $this->assertOfflineSyncPayments($settlePayments);

                $check = $this->settleWithPayments($check, $user, $org, $settlePayments, null, null);

                if (Schema::hasColumn('hospitality_checks', 'meta')) {
                    $stamped = $idempotency->stampMeta(
                        is_array($check->meta) ? $check->meta : [],
                        $input,
                    );
                    $check->update(['meta' => $stamped]);
                }

                return $this->presentable($check->fresh());
            });
        }

        if ($lines === []) {
            throw ValidationException::withMessages(['lines' => ['Offline check has no lines.']]);
        }

        return DB::transaction(function () use ($org, $user, $lines, $payments, $input, $idempotency) {
            $again = $idempotency->findExisting($user, $input);
            if ($again) {
                return $this->presentable($again);
            }

            $preferred = trim((string) ($input['check_number'] ?? ''));
            $checkNumber = $this->resolveOfflineCheckNumber((int) $org->id, $preferred !== '' ? $preferred : null);

            $outletId = isset($input['outlet_id']) ? (int) $input['outlet_id'] : null;
            $branchId = isset($input['branch_id'])
                ? (int) $input['branch_id']
                : ($user->branch_id ? (int) $user->branch_id : null);
            $floorTableId = isset($input['floor_table_id']) ? (int) $input['floor_table_id'] : null;
            $guestName = isset($input['guest_name']) ? trim((string) $input['guest_name']) : null;

            $outlet = $outletId
                ? HospitalityOutlet::query()
                    ->where('organization_id', $org->id)
                    ->where('id', $outletId)
                    ->where('is_active', true)
                    ->firstOrFail()
                : app(HospitalityPosCatalogService::class)->resolveOutletForUser($org, $user, null);

            $tableId = null;
            $serviceMode = 'counter';
            if ($floorTableId) {
                $table = $this->resolveFloorTable($org, (int) $outlet->id, $floorTableId);
                $tableId = $table->id;
                $serviceMode = 'table';
            }

            $meta = $idempotency->stampMeta([], $input);
            $attrs = [
                'organization_id' => $org->id,
                'branch_id' => $branchId ?? $outlet->branch_id,
                'outlet_id' => $outlet->id,
                'floor_table_id' => $tableId,
                'check_number' => $checkNumber,
                'status' => 'open',
                'service_mode' => $serviceMode,
                'guest_name' => $guestName !== null && $guestName !== '' ? mb_substr($guestName, 0, 160) : null,
                'opened_by' => $user->id,
                'subtotal' => 0,
                'vat_total' => 0,
                'service_charge' => 0,
                'total' => 0,
                'amount_paid' => 0,
                'opened_at' => now(),
            ];
            if (Schema::hasColumn('hospitality_checks', 'meta')) {
                $attrs['meta'] = $meta;
            }

            $check = HospitalityCheck::create($attrs);

            foreach ($lines as $row) {
                $code = trim((string) ($row['product_code'] ?? ''));
                if ($code === '') {
                    throw ValidationException::withMessages(['lines' => ['Each line needs a product_code.']]);
                }
                $qty = isset($row['qty']) ? (float) $row['qty'] : 1.0;
                $check = $this->addProductLine($check, $code, $qty);
            }

            $cashPayments = $payments !== [] ? $payments : [[
                'method_code' => 'CASH',
                'amount' => (float) $check->total,
            ]];
            $this->assertOfflineSyncPayments($cashPayments);

            $check = $this->settleWithPayments($check, $user, $org, $cashPayments, null, null);

            if (Schema::hasColumn('hospitality_checks', 'meta')) {
                $stamped = $idempotency->stampMeta(
                    is_array($check->meta) ? $check->meta : [],
                    $input,
                );
                $check->update(['meta' => $stamped]);
            }

            return $this->presentable($check->fresh());
        });
    }

    /**
     * Local-first / offline sync: same tenders as settle, except room charge (needs folio).
     *
     * @param  list<array{method_code?: string, amount?: float|int|string}>  $payments
     */
    protected function assertOfflineSyncPayments(array $payments): void
    {
        foreach ($payments as $pay) {
            $code = strtoupper(trim((string) ($pay['method_code'] ?? '')));
            if ($code === 'ROOM') {
                throw ValidationException::withMessages([
                    'payments' => ['Room charge cannot sync via offline hospitality settle. Use online settle.'],
                ]);
            }
            if ($code === '') {
                throw ValidationException::withMessages([
                    'payments' => ['Each payment needs a method_code.'],
                ]);
            }
        }
    }

    /**
     * Align an open source check with the local-first snapshot. Room stays are kept.
     *
     * @param  list<array{product_code?: string, qty?: float|int|string}>  $lines
     */
    protected function replaceProductLinesFromOfflinePayload(HospitalityCheck $check, array $lines): HospitalityCheck
    {
        $wanted = [];
        foreach ($lines as $row) {
            $code = trim((string) ($row['product_code'] ?? ''));
            if ($code === '') {
                continue;
            }
            $wanted[$code] = ($wanted[$code] ?? 0) + max(0.0001, (float) ($row['qty'] ?? 1));
        }
        if ($wanted === []) {
            return $check;
        }

        $this->assertEditable($check);
        $existing = HospitalityCheckLine::query()
            ->where('check_id', $check->id)
            ->orderBy('id')
            ->get();

        foreach ($existing as $line) {
            $mods = is_array($line->modifiers) ? $line->modifiers : [];
            if (($mods['type'] ?? null) === HospitalityPosRoomSaleService::LINE_TYPE) {
                continue;
            }
            $code = trim((string) $line->product_code);
            if ($code === '' || ! isset($wanted[$code])) {
                $line->delete();
                continue;
            }
            $check = $this->updateLineQty($check, (int) $line->id, $wanted[$code]);
            unset($wanted[$code]);
        }

        foreach ($wanted as $code => $qty) {
            $check = $this->addProductLine($check, $code, $qty);
        }

        return $this->recalculate($check->fresh());
    }

    protected function resolveOfflineCheckNumber(int $organizationId, ?string $preferred): string
    {
        $allocator = app(HospitalityCheckNumberAllocator::class);
        if ($preferred !== null && $preferred !== '' && ctype_digit($preferred)) {
            $taken = HospitalityCheck::query()
                ->where('organization_id', $organizationId)
                ->where('check_number', $preferred)
                ->exists();
            if (! $taken) {
                $allocator->claimSpecific($organizationId, (int) $preferred);

                return $preferred;
            }
        }

        return $allocator->allocateOne($organizationId);
    }

    public function findOwnedCheck(int $checkId, int $organizationId): HospitalityCheck
    {
        return HospitalityCheck::query()
            ->with([
                'lines' => fn ($q) => $q->orderBy('sort_order')->orderBy('id'),
                'floorTable:id,code,label,outlet_id',
            ])
            ->where('organization_id', $organizationId)
            ->where('id', $checkId)
            ->firstOrFail();
    }

    public function assignFloorTable(HospitalityCheck $check, Organization $org, ?int $floorTableId): HospitalityCheck
    {
        $this->assertEditable($check);
        if (! $floorTableId) {
            $check->update([
                'floor_table_id' => null,
                'service_mode' => 'counter',
            ]);

            return $this->presentable($check->fresh());
        }

        $table = $this->resolveFloorTable($org, (int) $check->outlet_id, $floorTableId);
        $check->update([
            'floor_table_id' => $table->id,
            'service_mode' => 'table',
        ]);

        return $this->presentable($check->fresh());
    }

    public function assignGuestName(HospitalityCheck $check, ?string $guestName): HospitalityCheck
    {
        $this->assertEditable($check);
        $name = trim((string) ($guestName ?? ''));
        $check->update([
            'guest_name' => $name !== '' ? mb_substr($name, 0, 160) : null,
        ]);

        return $this->presentable($check->fresh());
    }

    public function addProductLine(HospitalityCheck $check, string $productCode, float $qty = 1): HospitalityCheck
    {
        $this->assertEditable($check);

        $product = Product::query()
            ->where('organization_id', $check->organization_id)
            ->where('product_code', $productCode)
            ->whereNull('deleted_at')
            ->firstOrFail();

        $outlet = HospitalityOutlet::query()->find($check->outlet_id);
        if ($outlet) {
            $org = Organization::query()->find($check->organization_id);
            if ($org) {
                app(HospitalityPosCatalogService::class)->assertProductAllowedForOutlet(
                    $org,
                    $outlet,
                    (string) $product->product_code,
                );
            }
        }

        $qty = max(0.0001, $qty);
        $unitPrice = round((float) $product->unit_price, 2);
        $vatPct = $this->vatPercentageForProduct($check->organization_id, $product);

        $existing = HospitalityCheckLine::query()
            ->where('check_id', $check->id)
            ->where('product_code', $product->product_code)
            ->orderBy('id')
            ->first();

        if ($existing) {
            $newQty = (float) $existing->qty + $qty;
            $lineTotal = round($unitPrice * $newQty, 2);
            $vatAmount = $this->vatAmountFromInclusive($lineTotal, $vatPct);
            $existing->update([
                'qty' => $newQty,
                'unit_price' => $unitPrice,
                'line_total' => $lineTotal,
                'vat_amount' => $vatAmount,
                'vat_id' => $product->vat_id,
                'description' => (string) $product->product_name,
            ]);
        } else {
            $sort = (int) HospitalityCheckLine::query()->where('check_id', $check->id)->max('sort_order') + 1;
            $lineTotal = round($unitPrice * $qty, 2);
            $vatAmount = $this->vatAmountFromInclusive($lineTotal, $vatPct);
            HospitalityCheckLine::create([
                'organization_id' => $check->organization_id,
                'check_id' => $check->id,
                'product_id' => $product->id,
                'product_code' => $product->product_code,
                'description' => (string) $product->product_name,
                'qty' => $qty,
                'unit_price' => $unitPrice,
                'line_total' => $lineTotal,
                'vat_amount' => $vatAmount,
                'vat_id' => $product->vat_id,
                'sort_order' => $sort,
            ]);
        }

        return $this->recalculate($check->fresh());
    }

    public function updateLineQty(HospitalityCheck $check, int $lineId, float $qty): ?HospitalityCheck
    {
        $this->assertEditable($check);
        $line = HospitalityCheckLine::query()
            ->where('check_id', $check->id)
            ->where('id', $lineId)
            ->firstOrFail();

        if ($qty <= 0) {
            $roomId = app(HospitalityPosRoomSaleService::class)->roomIdFromStayLine($line);
            $line->delete();
            if ($roomId) {
                app(HospitalityPosRoomSaleService::class)->releaseRoomIfHeldByCheck($check, $roomId);
            }
            $fresh = $this->recalculate($check->fresh());

            return $this->abandonIfEmptyOpenDraft($fresh);
        }

        $vatPct = 0.0;
        if ($this->organizationVatEnabled((int) $check->organization_id) && $line->vat_id) {
            $vatPct = (float) (Vat::query()->where('id', $line->vat_id)->value('vat_percentage') ?? 0);
        }
        $lineTotal = round((float) $line->unit_price * $qty, 2);
        $line->update([
            'qty' => $qty,
            'line_total' => $lineTotal,
            'vat_amount' => $this->vatAmountFromInclusive($lineTotal, $vatPct),
        ]);

        return $this->recalculate($check->fresh());
    }

    public function removeLine(HospitalityCheck $check, int $lineId): ?HospitalityCheck
    {
        $this->assertEditable($check);
        $line = HospitalityCheckLine::query()
            ->where('check_id', $check->id)
            ->where('id', $lineId)
            ->firstOrFail();
        $roomId = app(HospitalityPosRoomSaleService::class)->roomIdFromStayLine($line);
        $line->delete();
        if ($roomId) {
            app(HospitalityPosRoomSaleService::class)->releaseRoomIfHeldByCheck($check, $roomId);
        }

        $fresh = $this->recalculate($check->fresh());

        return $this->abandonIfEmptyOpenDraft($fresh);
    }

    public function clearLines(HospitalityCheck $check): ?HospitalityCheck
    {
        $this->assertEditable($check);
        if (round((float) $check->amount_paid, 2) > 0) {
            throw ValidationException::withMessages([
                'check' => ['Cannot clear lines after a partial payment has been recorded.'],
            ]);
        }
        app(HospitalityPosRoomSaleService::class)->releaseRoomsForVoidedCheck($check);
        HospitalityCheckLine::query()->where('check_id', $check->id)->delete();

        $fresh = $this->recalculate($check->fresh());

        return $this->abandonIfEmptyOpenDraft($fresh);
    }

    /** Park / hold an open check so the cashier can start the next ticket. */
    public function hold(HospitalityCheck $check, Organization $org): HospitalityCheck
    {
        $this->assertEditable($check);
        if ($check->lines()->count() < 1) {
            throw ValidationException::withMessages(['check' => ['Add at least one item before holding.']]);
        }
        if (round((float) $check->amount_paid, 2) > 0) {
            throw ValidationException::withMessages([
                'check' => ['This check already has payments — collect the balance instead of holding.'],
            ]);
        }

        $check->update(['status' => 'unpaid']);

        return $this->presentable($check->fresh());
    }

    public function resume(HospitalityCheck $check): HospitalityCheck
    {
        if (! in_array($check->status, self::COLLECTIBLE_STATUSES, true) && $check->status !== 'open') {
            throw ValidationException::withMessages(['check' => ['Only unpaid or open checks can be resumed.']]);
        }
        if (in_array($check->status, self::PAID_STATUSES, true) || $check->status === 'void') {
            throw ValidationException::withMessages(['check' => ['This check cannot be resumed.']]);
        }
        // Keep unpaid / partially_paid for collect-later; reopen only when still zero paid draft-held.
        if (round((float) $check->amount_paid, 2) <= 0 && in_array($check->status, ['unpaid', 'held'], true)) {
            $check->update(['status' => 'open']);
        }

        return $this->presentable($check->fresh());
    }

    public function settleCash(HospitalityCheck $check, User $user, Organization $org, ?float $amount = null): HospitalityCheck
    {
        $check = $this->recalculate($check->fresh());
        $balance = $this->balanceDue($check);
        $pay = $amount === null ? $balance : round($amount, 2);

        return $this->settleWithPayments($check, $user, $org, [
            [
                'method_code' => 'CASH',
                'amount' => $pay,
                'reference' => $pay > $balance ? 'cash_tendered:'.$pay : null,
            ],
        ], $pay);
    }

    /**
     * @param  list<array{method_code: string, amount: float|int|string, reference?: ?string}>  $payments
     */
    public function settleWithPayments(
        HospitalityCheck $check,
        User $user,
        Organization $org,
        array $payments,
        ?float $tenderedTotal = null,
        ?int $folioId = null,
    ): HospitalityCheck {
        $this->assertCollectable($check);
        $this->assertTableSelectedIfRequired($check, $org);
        $check = $this->recalculate($check->fresh());
        if ($check->lines()->count() < 1) {
            throw ValidationException::withMessages(['check' => ['Cannot collect payment on an empty check.']]);
        }

        $workflow = HospitalityPaymentWorkflow::forOrganization($org);
        if (! $workflow['paid'] && ! $workflow['partially_paid']) {
            throw ValidationException::withMessages([
                'workflow' => ['No payment statuses are enabled for this organization.'],
            ]);
        }

        $due = round((float) $check->total, 2);
        $alreadyPaid = round((float) $check->amount_paid, 2);
        $balance = round(max(0, $due - $alreadyPaid), 2);

        $normalized = [];
        $incoming = 0.0;
        $hasRoomCharge = false;
        foreach ($payments as $row) {
            $code = strtoupper(trim((string) ($row['method_code'] ?? '')));
            $amount = round((float) ($row['amount'] ?? 0), 2);
            if ($code === '' || $amount <= 0) {
                continue;
            }
            if ($code === 'ROOM') {
                $hasRoomCharge = true;
            } elseif (! $this->isAllowedHotelPosTender(
                (int) $org->id,
                $code,
                $check->branch_id ? (int) $check->branch_id : null,
            )) {
                throw ValidationException::withMessages([
                    'payments' => ["Payment method {$code} is not enabled for this organization."],
                ]);
            }
            $normalized[] = [
                'method_code' => $code,
                'amount' => $amount,
                'reference' => isset($row['reference']) ? (string) $row['reference'] : null,
            ];
            $incoming += $amount;
        }

        $targetFolioId = $folioId ?? ($check->folio_id ? (int) $check->folio_id : null);
        if ($hasRoomCharge) {
            if (! HospitalityServices::enabled($org, 'room_charge')) {
                throw ValidationException::withMessages([
                    'payments' => ['Room charge is not enabled for this organization.'],
                ]);
            }
            if (! $targetFolioId) {
                throw ValidationException::withMessages([
                    'folio_id' => ['Select an open guest folio for room charge.'],
                ]);
            }
        }
        $incoming = round($incoming, 2);
        if ($incoming <= 0) {
            throw ValidationException::withMessages(['payments' => ['Enter at least one payment amount.']]);
        }

        $tendered = $tenderedTotal === null ? $incoming : round($tenderedTotal, 2);
        $appliedTowardBalance = min($incoming, $balance);
        $newPaid = round($alreadyPaid + $appliedTowardBalance, 2);
        $isFull = $newPaid + 0.001 >= $due;
        $isPartial = ! $isFull && $newPaid > 0.001;

        if ($isPartial && ! $workflow['partially_paid']) {
            throw ValidationException::withMessages([
                'payments' => ['Partial payments are not enabled. Collect the full balance.'],
            ]);
        }
        if ($isFull && ! $workflow['paid']) {
            throw ValidationException::withMessages([
                'payments' => ['Paid status is not enabled for this organization.'],
            ]);
        }
        if (! $isFull && ! $isPartial) {
            throw ValidationException::withMessages(['payments' => ['Payment total must be greater than zero.']]);
        }

        $appliedTowardBalance = min($incoming, $balance);

        return DB::transaction(function () use (
            $check,
            $user,
            $org,
            $normalized,
            $tendered,
            $balance,
            $newPaid,
            $isFull,
            $appliedTowardBalance,
            $hasRoomCharge,
            $targetFolioId,
        ) {
            $remainingToRecord = $appliedTowardBalance;
            $roomChargeAmount = 0.0;
            foreach ($normalized as $row) {
                if ($remainingToRecord <= 0.001) {
                    break;
                }
                $recordAmount = min($row['amount'], $remainingToRecord);
                $remainingToRecord = round($remainingToRecord - $recordAmount, 2);
                $reference = $row['reference'];
                if ($row['method_code'] === 'CASH' && $tendered > $balance + 0.001 && ! $reference) {
                    $reference = 'cash_tendered:'.$tendered;
                }
                if ($row['method_code'] === 'ROOM') {
                    $roomChargeAmount = round($roomChargeAmount + $recordAmount, 2);
                }
                HospitalityCheckPayment::create([
                    'organization_id' => $check->organization_id,
                    'check_id' => $check->id,
                    'method_code' => $row['method_code'],
                    'amount' => $recordAmount,
                    'reference' => $reference,
                    'received_by' => $user->id,
                ]);
            }

            if ($hasRoomCharge && $roomChargeAmount > 0 && $targetFolioId) {
                $folioService = app(HospitalityFolioService::class);
                $folio = $folioService->find($org, $targetFolioId);
                $folioService->addCharge(
                    $folio,
                    $user,
                    'fnb',
                    'F&B check '.$check->check_number,
                    $roomChargeAmount,
                    (float) $check->vat_total,
                    (int) $check->id,
                );
                $check->folio_id = $targetFolioId;
            }

            $status = $isFull ? 'paid' : 'partially_paid';
            $check->update([
                'status' => $status,
                'amount_paid' => $newPaid,
                'folio_id' => $check->folio_id,
                'closed_by' => $isFull ? $user->id : $check->closed_by,
                'closed_at' => $isFull ? now() : $check->closed_at,
            ]);

            $fresh = $check->fresh();
            if ($isFull) {
                $chargedMeta = app(\App\Services\Platform\SaleTokenCharge::class)->charge(
                    $user,
                    is_array($fresh->meta) ? $fresh->meta : [],
                );
                if ((int) ($chargedMeta['tokens_charged'] ?? 0) !== (int) data_get($fresh->meta, 'tokens_charged', 0)) {
                    $fresh->update(['meta' => $chargedMeta]);
                    $fresh = $fresh->fresh();
                }
                app(HospitalityCheckStockService::class)->deductForSettledCheck($fresh, $user);
                app(HospitalityPosEmailReportService::class)->notifySettleIfEnabled($org, $fresh);
                // Prepaid Hotel POS room nights — occupy until expected checkout (separate from PMS folio stays).
                app(HospitalityPosRoomSaleService::class)->occupyRoomsFromSettledCheck($fresh, $user);
                $this->discardEmptyOpenDrafts((int) $check->organization_id, (int) $user->id);
            }

            return $this->presentable($fresh->fresh());
        });
    }

    /** Save without collecting payment → unpaid (receipt for later collection). */
    public function saveWithoutPayment(HospitalityCheck $check, Organization $org): HospitalityCheck
    {
        $this->assertEditable($check);
        $this->assertTableSelectedIfRequired($check, $org);
        if ($check->lines()->count() < 1) {
            throw ValidationException::withMessages(['check' => ['Add at least one item before saving.']]);
        }
        if (! HospitalityPaymentWorkflow::enabled($org, 'unpaid')) {
            throw ValidationException::withMessages([
                'workflow' => ['Unpaid orders are not enabled. Use Collect payment instead.'],
            ]);
        }
        if (round((float) $check->amount_paid, 2) > 0) {
            throw ValidationException::withMessages([
                'check' => ['This check already has payments — collect the balance instead of saving unpaid.'],
            ]);
        }

        $check->update(['status' => 'unpaid']);

        return $this->presentable($check->fresh());
    }

    public function voidOpen(HospitalityCheck $check, ?User $user = null): HospitalityCheck
    {
        return $this->voidCheck($check, $user);
    }

    /**
     * Cancel a check (open or sold). Check number stays consumed; guest name becomes "Void order".
     */
    public function voidCheck(HospitalityCheck $check, ?User $user = null): HospitalityCheck
    {
        if ($check->status === 'void') {
            return $this->presentable($check);
        }

        return DB::transaction(function () use ($check, $user) {
            $locked = HospitalityCheck::query()->lockForUpdate()->findOrFail($check->id);
            if ($locked->status === 'void') {
                return $this->presentable($locked);
            }

            if ($user) {
                app(HospitalityCheckStockService::class)->restoreForVoidedCheck($locked, $user);
            }
            app(HospitalityPosRoomSaleService::class)->releaseRoomsForVoidedCheck($locked);

            $meta = is_array($locked->meta) ? $locked->meta : [];
            $meta['voided'] = true;
            $meta['status_before_void'] = $locked->status;
            if ($locked->guest_name && $locked->guest_name !== self::VOID_ORDER_NAME) {
                $meta['guest_name_before_void'] = $locked->guest_name;
            }

            $locked->update([
                'status' => 'void',
                'guest_name' => self::VOID_ORDER_NAME,
                'closed_at' => now(),
                'closed_by' => $user?->id ?? $locked->closed_by,
                'meta' => $meta,
            ]);

            return $this->presentable($locked->fresh());
        });
    }

    /**
     * Paginated F&B checks for Hotel Backoffice — search, status, outlet, date range.
     *
     * @param  array{
     *   status?: string|null,
     *   outlet_id?: int|null,
     *   q?: string|null,
     *   from_date?: string|null,
     *   to_date?: string|null,
     *   channel?: string|null,
     *   per_page?: int,
     *   page?: int
     * }  $filters
     * @return LengthAwarePaginator<int, HospitalityCheck>
     */
    public function listRecent(int $organizationId, array $filters = []): LengthAwarePaginator
    {
        $limit = max(1, min(200, (int) ($filters['per_page'] ?? 50)));
        $page = max(1, (int) ($filters['page'] ?? 1));

        $this->discardEmptyOpenDrafts($organizationId);
        $this->reconcileFullyPaidOpenChecks($organizationId);

        $query = HospitalityCheck::query()
            ->with([
                'lines' => fn ($q) => $q->orderBy('sort_order')->orderBy('id'),
                'floorTable:id,code,label',
                'outlet:id,code,name,outlet_type',
                'payments:id,check_id,method_code,amount,reference,created_at',
                'openedBy:id,full_name,username',
                'closedBy:id,full_name,username',
                'folio:id,folio_number,guest_name,room_id,status',
                'folio.room:id,room_number',
            ])
            ->where('organization_id', $organizationId)
            ->when(isset($filters['branch_id']), fn ($query) => $query->where('branch_id', (int) $filters['branch_id']))
            ->orderByDesc('updated_at')
            ->orderByDesc('id');

        $outletId = isset($filters['outlet_id']) ? (int) $filters['outlet_id'] : null;
        if ($outletId) {
            $query->where('outlet_id', $outletId);
        }

        $fromDate = trim((string) ($filters['from_date'] ?? ''));
        if ($fromDate !== '') {
            $query->whereDate('opened_at', '>=', $fromDate);
        }
        $toDate = trim((string) ($filters['to_date'] ?? ''));
        if ($toDate !== '') {
            $query->whereDate('opened_at', '<=', $toDate);
        }

        $status = $filters['status'] ?? null;
        $normalized = $status !== null && $status !== ''
            ? $this->normalizeStatus(strtolower(trim((string) $status)))
            : null;

        if ($normalized === 'open') {
            $query->whereIn('status', ['unpaid', 'held', 'partially_paid']);
        } elseif ($normalized === 'unpaid') {
            $query->whereIn('status', self::COLLECTIBLE_STATUSES);
        } elseif ($normalized === 'paid') {
            $query->whereIn('status', ['paid', 'settled', 'posted_to_folio']);
        } elseif ($normalized === 'void') {
            $query->where('status', 'void');
        } elseif ($normalized) {
            $query->where('status', $normalized);
        } else {
            // POS "open" tickets are in-progress drafts — not backoffice orders.
            $query->where('status', '!=', 'open');
        }

        $this->applyCheckListSearch($query, (string) ($filters['q'] ?? ''));

        $channel = strtolower(trim((string) ($filters['channel'] ?? '')));
        if ($channel === 'bar') {
            $query->whereHas('outlet', function ($outlet) {
                $outlet->where('outlet_type', 'bar');
            });
        } elseif ($channel === 'hotel') {
            $query->whereHas('outlet', function ($outlet) {
                $outlet->where('outlet_type', '!=', 'bar');
            });
        }

        return $query->paginate($limit, ['*'], 'page', $page);
    }

    /** Fix rare rows where payment was recorded but status stayed open. */
    protected function reconcileFullyPaidOpenChecks(int $organizationId): int
    {
        $ids = HospitalityCheck::query()
            ->where('organization_id', $organizationId)
            ->where('status', 'open')
            ->where('total', '>', 0)
            ->whereRaw('ROUND(COALESCE(amount_paid, 0), 2) >= ROUND(total, 2)')
            ->pluck('id')
            ->all();

        if ($ids === []) {
            return 0;
        }

        return HospitalityCheck::query()
            ->whereIn('id', $ids)
            ->update([
                'status' => 'paid',
                'closed_at' => DB::raw('COALESCE(closed_at, NOW())'),
            ]);
    }

    /**
     * Global search: check #, guest, amount, table, outlet, and line products.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<HospitalityCheck>  $query
     */
    protected function applyCheckListSearch($query, string $term): void
    {
        $term = trim($term);
        if ($term === '') {
            return;
        }

        $escaped = SqlLikeSearch::escape($term);
        $like = '%'.$escaped.'%';
        $amount = null;
        $amountRaw = str_replace([',', ' '], '', $term);
        if (preg_match('/^\d+(\.\d{1,2})?$/', $amountRaw)) {
            $amount = round((float) $amountRaw, 2);
        }

        $query->where(function ($sub) use ($term, $like, $amount) {
            if (ctype_digit($term)) {
                $sub->where('check_number', $term)
                    ->orWhere('check_number', 'like', $term.'%')
                    ->orWhere('id', (int) $term)
                    ->orWhere('guest_name', 'like', $like);
            } else {
                $sub->where('check_number', 'like', $like)
                    ->orWhere('guest_name', 'like', $like);
            }

            if ($amount !== null) {
                $sub->orWhereRaw('ROUND(total, 2) = ?', [$amount])
                    ->orWhereRaw('ROUND(COALESCE(amount_paid, 0), 2) = ?', [$amount]);
            }

            $sub->orWhereHas('floorTable', function ($table) use ($like) {
                $table->where('label', 'like', $like)
                    ->orWhere('code', 'like', $like);
            });

            $sub->orWhereHas('outlet', function ($outlet) use ($like) {
                $outlet->where('name', 'like', $like)
                    ->orWhere('code', 'like', $like);
            });

            $sub->orWhereHas('lines', function ($lines) use ($like) {
                $lines->where('product_code', 'like', $like)
                    ->orWhere('description', 'like', $like);
            });
        });
    }

    /**
     * Unpaid + partially paid checks awaiting cashier collection.
     *
     * @return list<HospitalityCheck>
     */
    public function listCollectible(int $organizationId, ?int $outletId = null, ?int $branchId = null): array
    {
        $query = HospitalityCheck::query()
            ->with([
                'lines' => fn ($q) => $q->orderBy('sort_order')->orderBy('id'),
                'floorTable:id,code,label',
                'outlet:id,code,name,outlet_type',
                'payments:id,check_id,method_code,amount,reference,created_at',
            ])
            ->where('organization_id', $organizationId)
            ->when($branchId !== null, fn ($query) => $query->where('branch_id', $branchId))
            ->whereIn('status', self::COLLECTIBLE_STATUSES)
            ->orderByDesc('updated_at')
            ->limit(80);

        if ($outletId) {
            $query->where('outlet_id', $outletId);
        }

        return $query->get()->all();
    }

    /** @deprecated use listCollectible */
    public function listHeld(int $organizationId, ?int $outletId = null, ?int $branchId = null): array
    {
        return $this->listCollectible($organizationId, $outletId, $branchId);
    }

    public function recalculate(HospitalityCheck $check): HospitalityCheck
    {
        $lines = HospitalityCheckLine::query()->where('check_id', $check->id)->get();
        $subtotal = round((float) $lines->sum('line_total'), 2);
        $vatTotal = round((float) $lines->sum('vat_amount'), 2);
        $check->update([
            'subtotal' => $subtotal,
            'vat_total' => $vatTotal,
            'total' => $subtotal,
        ]);

        return $this->presentable($check->fresh());
    }

    public function presentable(HospitalityCheck $check): HospitalityCheck
    {
        return $check->load([
            'lines' => fn ($q) => $q->orderBy('sort_order')->orderBy('id'),
            'floorTable:id,code,label,outlet_id',
            'outlet:id,code,name,outlet_type',
            'payments' => fn ($q) => $q->orderBy('id'),
            'openedBy:id,full_name,username',
            'closedBy:id,full_name,username',
            'folio:id,folio_number,guest_name,room_id,status',
            'folio.room:id,room_number,status',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * Slim list DTO for backoffice order grids — skips per-check product image queries.
     */
    public function toListArray(HospitalityCheck $check): array
    {
        return $this->serializeCheck($check, includeImages: false);
    }

    public function toArray(HospitalityCheck $check): array
    {
        return $this->serializeCheck($check, includeImages: true);
    }

    protected function serializeCheck(HospitalityCheck $check, bool $includeImages = true): array
    {
        $check = $this->presentable($check);
        $total = (float) $check->total;
        $paid = (float) $check->amount_paid;
        $balance = round(max(0, $total - $paid), 2);

        $imageByCode = [];
        if ($includeImages && Schema::hasColumn('products', 'image_path')) {
            $codes = $check->lines
                ->pluck('product_code')
                ->filter()
                ->map(fn ($c) => (string) $c)
                ->unique()
                ->values()
                ->all();
            if ($codes !== []) {
                $imageByCode = Product::query()
                    ->where('organization_id', $check->organization_id)
                    ->whereIn('product_code', $codes)
                    ->get(['product_code', 'image_path'])
                    ->mapWithKeys(fn (Product $p) => [(string) $p->product_code => [
                        'image_url' => $p->image_url,
                        'image_version' => $p->image_version,
                    ]])
                    ->all();
            }
        }

        $payments = $check->relationLoaded('payments')
            ? $check->payments
            : collect();
        $methodCodes = $payments
            ->pluck('method_code')
            ->filter()
            ->map(fn ($c) => strtoupper(trim((string) $c)))
            ->unique()
            ->values()
            ->all();
        $primaryMethod = $methodCodes[0] ?? null;
        $methodLabel = $this->paymentMethodLabel($methodCodes);

        $meta = is_array($check->meta) ? $check->meta : null;
        $offline = (bool) ($meta['offline_order'] ?? false);
        $source = $offline ? 'hotel_pos_offline' : 'hotel_pos';

        $openedBy = $check->relationLoaded('openedBy') ? $check->openedBy : null;
        $closedBy = $check->relationLoaded('closedBy') ? $check->closedBy : null;

        return [
            'id' => $check->id,
            'check_number' => $check->check_number,
            // Aliases so backoffice-style UIs can reuse Order / Placed by patterns.
            'order_num' => $check->check_number,
            'status' => $this->normalizeStatus((string) $check->status),
            'service_mode' => $check->service_mode,
            'guest_name' => $check->guest_name ? (string) $check->guest_name : null,
            'customer_name' => $check->guest_name ? (string) $check->guest_name : null,
            'folio_id' => $check->folio_id ? (int) $check->folio_id : null,
            'folio' => $check->relationLoaded('folio') && $check->folio ? [
                'id' => (int) $check->folio->id,
                'folio_number' => (string) $check->folio->folio_number,
                'guest_name' => $check->folio->guest_name ? (string) $check->folio->guest_name : null,
                'room_number' => $check->folio->room?->room_number
                    ? (string) $check->folio->room->room_number
                    : null,
                'status' => (string) $check->folio->status,
            ] : null,
            'outlet_id' => $check->outlet_id,
            'outlet' => $check->relationLoaded('outlet') && $check->outlet ? [
                'id' => $check->outlet->id,
                'code' => $check->outlet->code,
                'name' => $check->outlet->name,
                'outlet_type' => $check->outlet->outlet_type,
            ] : null,
            'floor_table_id' => $check->floor_table_id,
            'floor_table' => $check->floorTable ? [
                'id' => $check->floorTable->id,
                'code' => $check->floorTable->code,
                'label' => $check->floorTable->label,
            ] : null,
            'subtotal' => (float) $check->subtotal,
            'vat_total' => (float) $check->vat_total,
            'service_charge' => (float) $check->service_charge,
            'total' => $total,
            'order_total' => $total,
            'amount_paid' => $paid,
            'balance_due' => $balance,
            'payment_method_code' => $primaryMethod,
            'payment_method_label' => $methodLabel,
            'payment_methods' => $methodCodes,
            'channel' => 'hotel_pos',
            'order_source' => $source,
            'opened_by' => $check->opened_by ? (int) $check->opened_by : null,
            'opened_by_name' => $openedBy
                ? trim((string) ($openedBy->full_name ?: $openedBy->username ?: ''))
                : null,
            'closed_by' => $check->closed_by ? (int) $check->closed_by : null,
            'closed_by_name' => $closedBy
                ? trim((string) ($closedBy->full_name ?: $closedBy->username ?: ''))
                : null,
            'opened_at' => optional($check->opened_at)?->toIso8601String(),
            'closed_at' => optional($check->closed_at)?->toIso8601String(),
            'created_at' => optional($check->opened_at ?? $check->created_at)?->toIso8601String(),
            'updated_at' => optional($check->updated_at)?->toIso8601String(),
            'meta' => $meta,
            'client_check_uuid' => is_array($meta)
                ? ($meta['client_check_uuid'] ?? null)
                : null,
            'offline_pending_sync' => false,
            'lines' => $check->lines->map(fn (HospitalityCheckLine $line) => [
                'id' => $line->id,
                'product_id' => $line->product_id,
                'product_code' => $line->product_code,
                'description' => $line->description,
                'qty' => (float) $line->qty,
                'unit_price' => (float) $line->unit_price,
                'line_total' => (float) $line->line_total,
                'vat_amount' => (float) $line->vat_amount,
                'sort_order' => (int) $line->sort_order,
                'image_url' => $imageByCode[(string) $line->product_code]['image_url'] ?? null,
                'image_version' => $imageByCode[(string) $line->product_code]['image_version'] ?? null,
            ])->values()->all(),
            'payments' => $payments->map(fn (HospitalityCheckPayment $p) => [
                'id' => $p->id,
                'method_code' => $p->method_code,
                'amount' => (float) $p->amount,
                'reference' => $p->reference,
                'created_at' => optional($p->created_at)?->toIso8601String(),
            ])->values()->all(),
        ];
    }

    /**
     * @param  list<string>  $codes
     */
    protected function paymentMethodLabel(array $codes): string
    {
        if ($codes === []) {
            return '—';
        }
        if (count($codes) > 1) {
            return 'Mixed';
        }
        $code = $codes[0];

        return match ($code) {
            'CASH' => 'Cash',
            'MPESA', 'M-PESA', 'M_PESA' => 'M-Pesa',
            'EQUITY' => 'Equity',
            'KCB' => 'KCB',
            'CARD' => 'Card',
            'CHEQUE', 'CHECK' => 'Cheque',
            'BANK', 'OTHER' => 'Bank',
            'ROOM' => 'Room charge',
            default => $code,
        };
    }

    public function balanceDue(HospitalityCheck $check): float
    {
        return round(max(0, (float) $check->total - (float) $check->amount_paid), 2);
    }

    protected function normalizeStatus(string $status): string
    {
        return match ($status) {
            'held' => 'unpaid',
            'settled', 'posted_to_folio' => 'paid',
            default => $status,
        };
    }

    protected function assertEditable(HospitalityCheck $check): void
    {
        $status = $this->normalizeStatus((string) $check->status);
        if (! in_array($status, self::EDITABLE_STATUSES, true)) {
            throw ValidationException::withMessages(['check' => ['This check can no longer be edited.']]);
        }
    }

    protected function assertCollectable(HospitalityCheck $check): void
    {
        $status = $this->normalizeStatus((string) $check->status);
        if (! in_array($status, ['open', 'unpaid', 'partially_paid'], true)) {
            throw ValidationException::withMessages(['check' => ['This check cannot accept payments.']]);
        }
    }

    protected function assertTableSelectedIfRequired(HospitalityCheck $check, Organization $org): void
    {
        if (! HospitalityServices::enabled($org, 'table_pos')) {
            return;
        }
        if (! $check->floor_table_id) {
            throw ValidationException::withMessages([
                'floor_table_id' => ['Select a table before saving or collecting payment.'],
            ]);
        }
    }

    /**
     * Hotel POS tenders: Admin → Payment methods (is_active), plus standard POS codes
     * (Cash / M-Pesa / Equity / KCB / Other / Cheque / Card / Bank) used by retail POS.
     */
    protected function isAllowedHotelPosTender(
        int $organizationId,
        string $methodCode,
        ?int $branchId,
    ): bool
    {
        $wanted = strtoupper(trim($methodCode));
        if ($wanted === '') {
            return false;
        }

        $standard = ['CASH', 'MPESA', 'EQUITY', 'KCB', 'OTHER', 'CARD', 'CHEQUE', 'BANK'];
        if (in_array($wanted, $standard, true)) {
            return true;
        }

        return $this->orgPaymentMethodIsActive($organizationId, $wanted, $branchId);
    }

    /**
     * Hotel POS tenders must match Admin → Payment methods (is_active) for the org.
     * BANK / EQUITY / KCB / OTHER / CARD share aliases so a single "Bank" row can unlock banks.
     */
    protected function orgPaymentMethodIsActive(
        int $organizationId,
        string $methodCode,
        ?int $branchId,
    ): bool
    {
        $wanted = strtoupper(trim($methodCode));
        if ($wanted === '') {
            return false;
        }

        $aliases = match ($wanted) {
            'CASH' => ['CASH'],
            'MPESA' => ['MPESA', 'M-PESA', 'M_PESA'],
            'CHEQUE' => ['CHEQUE', 'CHECK'],
            'CARD' => ['CARD'],
            'EQUITY', 'KCB', 'OTHER', 'BANK' => ['EQUITY', 'KCB', 'OTHER', 'BANK', 'BANK_TRANSFER', 'TRANSFER'],
            default => [$wanted],
        };

        return PaymentMethod::query()
            ->where('organization_id', $organizationId)
            ->forBranch($branchId)
            ->where('is_active', true)
            ->whereIn('method_code', $aliases)
            ->exists();
    }

    protected function resolveFloorTable(Organization $org, int $outletId, int $floorTableId): HospitalityFloorTable
    {
        return HospitalityFloorTable::query()
            ->where('organization_id', $org->id)
            ->where('outlet_id', $outletId)
            ->where('id', $floorTableId)
            ->where('is_active', true)
            ->firstOrFail();
    }

    protected function nextCheckNumber(int $organizationId): string
    {
        return app(HospitalityCheckNumberAllocator::class)->allocateOne($organizationId);
    }

    protected function organizationVatEnabled(int $organizationId): bool
    {
        $org = Organization::query()->find($organizationId);
        if (! $org) {
            return true;
        }

        $sales = array_merge(
            config('erp.module_settings_defaults.sales', []),
            is_array($org->module_settings['sales'] ?? null) ? $org->module_settings['sales'] : [],
        );

        return \App\Services\Sales\SalesVatSettings::enabled($sales);
    }

    protected function vatPercentageForProduct(int $organizationId, Product $product): float
    {
        if (! $this->organizationVatEnabled($organizationId) || ! $product->vat_id) {
            return 0.0;
        }

        return (float) (Vat::query()->where('id', $product->vat_id)->value('vat_percentage') ?? 0);
    }

    protected function vatAmountFromInclusive(float $lineTotal, float $vatPct): float
    {
        if ($lineTotal <= 0 || $vatPct <= 0) {
            return 0.0;
        }

        return round($lineTotal * $vatPct / (100 + $vatPct), 2);
    }
}
