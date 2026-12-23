<?php

namespace App\Services;

use App\Models\AccountingExportQueue;
use App\Models\JournalEntry;
use App\Models\LpoAttachment;
use App\Models\LpoMst;
use App\Models\PaymentMethod;
use App\Models\LpoSupplierInvoice;
use App\Models\Supplier;
use App\Models\SupplierCreditNote;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Services\Accounting\AccountingSettingsResolver;
use App\Services\Accounting\ReferenceJournalReversalService;
use App\Services\Accounting\SupplierPaymentJournalService;
use App\Services\Auth\UserAccessService;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class SupplierModuleService
{
    public function __construct(
        protected LpoModuleService $lpoModule,
    ) {}

    public function dashboard(int $organizationId): array
    {
        $base = Supplier::query()
            ->where('organization_id', $organizationId)
            ->whereNull('deleted_at');

        $supplierIds = (clone $base)->pluck('id');
        $amountOwing = $this->balancesForSuppliers($supplierIds, $organizationId)->sum();

        return [
            'total' => (clone $base)->count(),
            'active' => (clone $base)->where('is_active', true)->count(),
            'amount_owing' => round($amountOwing, 2),
            'credit_due' => round($amountOwing, 2),
        ];
    }

    /**
     * @param  Collection<int, int|string>|array<int, int|string>  $supplierIds
     * @return Collection<int, float>
     */
    public function balancesForSuppliers(Collection|array $supplierIds, int $organizationId): Collection
    {
        $ids = collect($supplierIds)->map(fn ($id) => (int) $id)->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return collect();
        }

        $payableBySupplier = DB::table('lpo_mst as m')
            ->join('suppliers as s', 's.id', '=', 'm.supplier_id')
            ->where('s.organization_id', $organizationId)
            ->whereNull('m.deleted_at')
            ->where('m.lpo_status_code', '!=', 7)
            ->whereIn('m.supplier_id', $ids)
            ->groupBy('m.supplier_id')
            ->selectRaw('m.supplier_id, SUM(COALESCE(m.net_amount, m.total_amount, 0)) as payable_total')
            ->pluck('payable_total', 'supplier_id');

        $paidBySupplier = SupplierPayment::query()
            ->where('organization_id', $organizationId)
            ->whereIn('supplier_id', $ids)
            ->groupBy('supplier_id')
            ->selectRaw('supplier_id, SUM(amount_paid) as total_paid')
            ->pluck('total_paid', 'supplier_id');

        $creditsBySupplier = Schema::hasTable('supplier_credit_notes')
            ? DB::table('supplier_credit_notes')
                ->where('organization_id', $organizationId)
                ->whereIn('supplier_id', $ids)
                ->where('status', 'approved')
                ->groupBy('supplier_id')
                ->selectRaw('supplier_id, SUM(total_amount) as total_credits')
                ->pluck('total_credits', 'supplier_id')
            : collect();

        $serviceMaterials = app(\App\Services\Sales\ServiceMaterialDebtService::class)
            ->unpaidBySupplier($ids->all(), $organizationId);

        return $ids->mapWithKeys(function (int $supplierId) use ($payableBySupplier, $paidBySupplier, $creditsBySupplier, $serviceMaterials) {
            $payable = (float) ($payableBySupplier[$supplierId] ?? 0);
            $paid = (float) ($paidBySupplier[$supplierId] ?? 0);
            $credits = (float) ($creditsBySupplier[$supplierId] ?? 0);
            $materials = (float) ($serviceMaterials[$supplierId] ?? 0);

            return [$supplierId => round($payable - $paid - $credits + $materials, 2)];
        });
    }

    public function summary(Supplier $supplier, ?Request $request = null): array
    {
        // Lean batch path — avoid N× LpoModuleService::summary (full lines/products per LPO).
        $lpoQuery = LpoMst::query()
            ->where('supplier_id', $supplier->id)
            ->whereNull('deleted_at');

        $user = $request?->user();
        if ($user) {
            app(UserAccessService::class)->applyBranchListFilter($lpoQuery, $user, $request);
        }

        $lpos = $lpoQuery
            ->orderByDesc('lpo_no')
            ->limit(150)
            ->get();

        $lpoNos = $lpos->pluck('lpo_no')->map(fn ($n) => (int) $n)->filter()->unique()->values()->all();

        $statusNames = $lpoNos === []
            ? collect()
            : DB::table('lpo_statuses')->pluck('status_name', 'status_code');

        $receivedByLpo = $lpoNos === []
            ? collect()
            : DB::table('lpo_txn')
                ->whereIn('lpo_no', $lpoNos)
                ->groupBy('lpo_no')
                ->selectRaw('lpo_no, COALESCE(SUM(GREATEST(COALESCE(received_qty, 0), 0) * COALESCE(cost_price, 0)), 0) as received_payable')
                ->pluck('received_payable', 'lpo_no');

        $paidByLpo = $lpoNos === []
            ? []
            : DB::table('supplier_payments')
                ->whereIn('lpo_no', $lpoNos)
                ->groupBy('lpo_no')
                ->selectRaw('lpo_no, COALESCE(SUM(amount_paid), 0) AS total')
                ->pluck('total', 'lpo_no')
                ->map(fn ($total) => (float) $total)
                ->all();

        $creditByLpo = $lpoNos === [] || ! Schema::hasTable('supplier_credit_notes')
            ? []
            : DB::table('supplier_credit_notes')
                ->where('organization_id', $supplier->organization_id)
                ->where('supplier_id', $supplier->id)
                ->whereIn('lpo_no', $lpoNos)
                ->where('status', 'approved')
                ->groupBy('lpo_no')
                ->selectRaw('lpo_no, COALESCE(SUM(total_amount), 0) AS total')
                ->pluck('total', 'lpo_no')
                ->map(fn ($total) => (float) $total)
                ->all();

        $invoiceIds = $lpoNos === []
            ? []
            : DB::table('lpo_supplier_invoices')
                ->whereIn('lpo_no', $lpoNos)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

        $paidByInvoice = $invoiceIds === []
            ? []
            : DB::table('supplier_payments')
                ->whereIn('lpo_supplier_invoice_id', $invoiceIds)
                ->groupBy('lpo_supplier_invoice_id')
                ->selectRaw('lpo_supplier_invoice_id, COALESCE(SUM(amount_paid), 0) AS total')
                ->pluck('total', 'lpo_supplier_invoice_id')
                ->map(fn ($total) => (float) $total)
                ->all();

        $invoicesByLpo = $lpoNos === []
            ? collect()
            : DB::table('lpo_supplier_invoices')
                ->whereIn('lpo_no', $lpoNos)
                ->orderByDesc('id')
                ->get()
                ->groupBy('lpo_no');

        $purchases = [];
        $documents = [];
        $invoices = [];
        $totalPurchases = 0.0;
        $paymentTotalsQuery = SupplierPayment::query()
            ->where('organization_id', $supplier->organization_id)
            ->where('supplier_id', $supplier->id);
        $creditTotalsQuery = Schema::hasTable('supplier_credit_notes')
            ? SupplierCreditNote::query()
                ->where('organization_id', $supplier->organization_id)
                ->where('supplier_id', $supplier->id)
                ->where('status', 'approved')
            : null;
        if ($user) {
            $access = app(UserAccessService::class);
            $limitedBranch = $access->branchId($user);
            if ($limitedBranch !== null) {
                $paymentTotalsQuery->where(function ($inner) use ($limitedBranch, $lpoNos) {
                    $inner->where('branch_id', $limitedBranch);
                    if ($lpoNos !== []) {
                        $inner->orWhereIn('lpo_no', $lpoNos);
                    }
                });
                if ($creditTotalsQuery !== null) {
                    $creditTotalsQuery->where(function ($inner) use ($limitedBranch, $lpoNos) {
                        $inner->where('branch_id', $limitedBranch);
                        if ($lpoNos !== []) {
                            $inner->orWhereIn('lpo_no', $lpoNos);
                        }
                    });
                }
            } else {
                $access->applyBranchListFilter($paymentTotalsQuery, $user, $request);
                if ($creditTotalsQuery !== null) {
                    $access->applyBranchListFilter($creditTotalsQuery, $user, $request);
                }
            }
        }
        $totalPaid = (float) $paymentTotalsQuery->sum('amount_paid');
        $totalCredits = $creditTotalsQuery === null
            ? 0.0
            : (float) $creditTotalsQuery->sum('total_amount');

        $openLpoCount = 0;
        $invoiceCount = 0;
        $lastDelivery = null;
        $leadTimes = [];

        foreach ($lpos as $lpo) {
            $lpoNo = (int) $lpo->lpo_no;
            $statusCode = (int) ($lpo->lpo_status_code ?? 0);
            $statusName = trim((string) ($statusNames[$statusCode] ?? ''));
            if ($statusName === '') {
                $statusName = LpoModuleService::statusLabel($statusCode);
            }
            if ((int) ($lpo->cleared_flag ?? 0) === 1 && $statusCode >= LpoModuleService::STATUS_FULLY_RECEIVED) {
                $statusName = LpoModuleService::statusLabel(LpoModuleService::STATUS_CLEARED);
            }

            $receivedPayable = (float) ($receivedByLpo[$lpoNo] ?? 0);
            $amountPaid = (float) ($paidByLpo[$lpoNo] ?? 0);
            $supplierCredit = (float) ($creditByLpo[$lpoNo] ?? 0);
            $netAmount = (float) ($lpo->net_amount ?? $lpo->total_amount ?? 0);
            $balanceDue = max(0, $netAmount - $amountPaid - $supplierCredit);
            $paymentStatus = $balanceDue <= 0.009
                ? ($receivedPayable > 0 || $amountPaid > 0 ? 'paid' : 'unpaid')
                : ($amountPaid > 0 ? 'partial' : 'unpaid');

            $seq = (int) ($lpo->lpo_seq ?? $lpoNo);
            $orderDate = $lpo->created_at ?? $lpo->sent_at;
            $purchase = [
                'lpo_no' => $lpoNo,
                'lpo_seq' => $seq,
                'branch_id' => $lpo->branch_id !== null ? (int) $lpo->branch_id : null,
                'po_number' => $this->lpoModule->formatPoNumber($seq, $orderDate),
                'lpo_status_code' => $statusCode,
                'status_name' => $statusName,
                'supplier_invoice_no' => $lpo->supplier_invoice_no,
                'reference_number' => $lpo->reference_number,
                'order_date' => $orderDate,
                'net_amount' => $netAmount,
                'total_amount' => (float) ($lpo->total_amount ?? 0),
                'vat_amount' => (float) ($lpo->vat_amount ?? 0),
                'amount_paid' => round($amountPaid, 2),
                'supplier_credit_total' => round($supplierCredit, 2),
                'balance_due' => round($balanceDue, 2),
                'payment_status' => $paymentStatus,
                'received_payable_total' => round($receivedPayable, 2),
                'items_fully_received' => $receivedPayable > 0,
                'can_pay' => $receivedPayable > 0,
            ];
            $purchases[] = $purchase;

            $totalPurchases += $netAmount;

            if ($paymentStatus !== 'paid' && $balanceDue > 0) {
                $openLpoCount++;
            }

            $lpoInvoices = $invoicesByLpo->get($lpoNo, collect());
            $invoiceCount += $lpoInvoices->count();

            if ($receivedPayable > 0) {
                $receivedAt = $this->asCarbon($lpo->cleared_at ?? $lpo->sent_at ?? $lpo->created_at);
                if ($receivedAt && (! $lastDelivery || $receivedAt->gt($lastDelivery))) {
                    $lastDelivery = $receivedAt;
                }
                $createdAt = $this->asCarbon($lpo->created_at);
                if ($createdAt && $receivedAt) {
                    $leadTimes[] = $createdAt->diffInDays($receivedAt);
                }
            }

            foreach ($lpoInvoices as $inv) {
                $invoiceAmount = $inv->invoice_amount !== null ? (float) $inv->invoice_amount : null;
                $invoicePaid = (float) ($paidByInvoice[(int) $inv->id] ?? 0);
                $invoiceBalance = $invoiceAmount !== null
                    ? max(0, round($invoiceAmount - $invoicePaid, 2))
                    : (float) ($purchase['balance_due'] ?? 0);
                // Never show more due on an invoice than remains on the LPO received stock.
                $invoiceBalance = min($invoiceBalance, (float) ($purchase['balance_due'] ?? 0));

                $documents[] = [
                    'id' => 'inv-' . $inv->id,
                    'lpo_no' => $lpoNo,
                    'lpo_seq' => $purchase['lpo_seq'] ?? null,
                    'po_number' => $purchase['po_number'] ?? null,
                    'reference_number' => $purchase['reference_number'] ?? null,
                    'order_date' => $purchase['order_date'],
                    'file_name' => $inv->supplier_invoice_number ?? $inv->file_name ?? 'Supplier invoice',
                    'status_name' => $purchase['status_name'],
                    'supplier_invoice_no' => $inv->supplier_invoice_number ?? null,
                    'total_amount' => $invoiceAmount ?? (float) ($purchase['net_amount'] ?? $purchase['total_amount'] ?? 0),
                    'balance_due' => $invoiceBalance,
                ];
                $invoices[] = [
                    'id' => (int) $inv->id,
                    'lpo_no' => $lpoNo,
                    'lpo_seq' => $purchase['lpo_seq'] ?? null,
                    'po_number' => $purchase['po_number'] ?? null,
                    'supplier_invoice_number' => (string) ($inv->supplier_invoice_number ?? ''),
                    'invoice_date' => $inv->invoice_date ?? null,
                    'invoice_amount' => $invoiceAmount,
                    'balance_due' => $invoiceBalance,
                    'amount_paid' => round($invoicePaid, 2),
                    'can_pay' => (bool) ($purchase['can_pay'] ?? false) && $invoiceBalance > 0.009,
                    'total_amount' => $invoiceAmount ?? (float) ($purchase['net_amount'] ?? $purchase['total_amount'] ?? 0),
                ];
            }

            // LPOs with an invoice number typed on the header but no uploaded invoice row.
            $headerInvoice = trim((string) ($lpo->supplier_invoice_no ?? ''));
            if ($headerInvoice !== '' && $lpoInvoices->isEmpty()) {
                $invoices[] = [
                    'id' => null,
                    'lpo_no' => $lpoNo,
                    'lpo_seq' => $purchase['lpo_seq'] ?? null,
                    'po_number' => $purchase['po_number'] ?? null,
                    'supplier_invoice_number' => $headerInvoice,
                    'invoice_date' => null,
                    'invoice_amount' => null,
                    'balance_due' => (float) ($purchase['balance_due'] ?? 0),
                    'amount_paid' => (float) ($purchase['amount_paid'] ?? 0),
                    'can_pay' => (bool) ($purchase['can_pay'] ?? false),
                    'total_amount' => (float) ($purchase['net_amount'] ?? $purchase['total_amount'] ?? 0),
                ];
            }
        }

        $attachments = $lpoNos === []
            ? collect()
            : LpoAttachment::query()->whereIn('lpo_no', $lpoNos)->get();

        $purchaseByLpo = collect($purchases)->keyBy('lpo_no');
        foreach ($attachments as $attachment) {
            $purchase = $purchaseByLpo->get((int) $attachment->lpo_no, []);
            $documents[] = [
                'id' => 'att-' . $attachment->id,
                'lpo_no' => (int) $attachment->lpo_no,
                'lpo_seq' => $purchase['lpo_seq'] ?? null,
                'po_number' => $purchase['po_number'] ?? null,
                'reference_number' => $purchase['reference_number'] ?? null,
                'order_date' => $purchase['order_date'] ?? null,
                'file_name' => $attachment->file_name,
                'status_name' => $purchase['status_name'] ?? null,
                'supplier_invoice_no' => $purchase['supplier_invoice_no'] ?? null,
                'total_amount' => (float) ($purchase['net_amount'] ?? $purchase['total_amount'] ?? 0),
                'balance_due' => (float) ($purchase['balance_due'] ?? 0),
            ];
        }

        $currentBalance = $this->balancesForSuppliers(collect([$supplier->id]), (int) $supplier->organization_id)
            ->get($supplier->id, 0.0);

        $supplierPayload = $supplier->toArray();
        $supplierPayload['current_balance'] = $currentBalance;

        $paymentsQuery = SupplierPayment::query()
            ->with(['paymentMethod', 'paidByUser', 'supplierInvoice'])
            ->where('supplier_id', $supplier->id);

        if ($user) {
            $access = app(UserAccessService::class);
            $limitedBranch = $access->branchId($user);
            if ($limitedBranch !== null) {
                $paymentsQuery->where(function ($inner) use ($limitedBranch, $lpoNos) {
                    $inner->where('branch_id', $limitedBranch);
                    if ($lpoNos !== []) {
                        $inner->orWhereIn('lpo_no', $lpoNos);
                    }
                });
            } else {
                $access->applyBranchListFilter($paymentsQuery, $user, $request);
            }
        }

        $payments = $paymentsQuery
            ->orderByDesc('date_paid')
            ->orderByDesc('id')
            ->limit(150)
            ->get()
            ->map(fn (SupplierPayment $payment) => $this->mapPaymentRow($payment))
            ->values()
            ->all();

        return [
            'supplier' => $supplierPayload,
            'stats' => [
                'total_purchases' => round($totalPurchases, 2),
                'total_paid' => round($totalPaid, 2),
                'total_credits' => round($totalCredits, 2),
                'open_lpo_count' => $openLpoCount,
                'invoice_count' => $invoiceCount,
                'last_delivery' => $lastDelivery?->toDateString(),
                'average_lead_time_days' => count($leadTimes) > 0
                    ? (int) round(array_sum($leadTimes) / count($leadTimes))
                    : null,
            ],
            'purchases' => $purchases,
            'payments' => $payments,
            'documents' => $documents,
            'invoices' => $invoices,
        ];
    }

    public function paymentsForSupplier(int $supplierId): array
    {
        return SupplierPayment::query()
            ->with(['paymentMethod', 'paidByUser', 'supplierInvoice'])
            ->where('supplier_id', $supplierId)
            ->orderByDesc('date_paid')
            ->orderByDesc('id')
            ->get()
            ->map(fn (SupplierPayment $payment) => $this->mapPaymentRow($payment))
            ->values()
            ->all();
    }

    public function listPayments(Request $request, int $organizationId): LengthAwarePaginator
    {
        $query = SupplierPayment::query()
            ->with(['supplier', 'paymentMethod', 'paidByUser', 'supplierInvoice'])
            ->where('organization_id', $organizationId)
            ->orderByDesc('date_paid')
            ->orderByDesc('id');

        $user = $request->user();
        if ($user) {
            app(UserAccessService::class)->applyBranchListFilter($query, $user, $request);
        }

        if ($supplierId = $request->input('supplier_id') ?? $request->input('filter.supplier_id')) {
            $query->where('supplier_id', (int) $supplierId);
        }
        if ($lpoNo = $request->input('lpo_no') ?? $request->input('filter.lpo_no')) {
            $query->where('lpo_no', (int) $lpoNo);
        }
        if ($from = $request->input('date_from') ?? $request->input('filter.date_from')) {
            $query->whereDate('date_paid', '>=', $from);
        }
        if ($to = $request->input('date_to') ?? $request->input('filter.date_to')) {
            $query->whereDate('date_paid', '<=', $to);
        }

        if ($q = trim((string) $request->input('q', ''))) {
            $query->where(function ($inner) use ($q) {
                $inner->where('reference_number', 'like', "%{$q}%")
                    ->orWhere('cheque_number', 'like', "%{$q}%")
                    ->orWhereHas(
                        'supplier',
                        fn ($supplier) => $supplier->where('supplier_name', 'like', "%{$q}%"),
                    )
                    ->orWhereHas(
                        'supplierInvoice',
                        fn ($invoice) => $invoice->where('supplier_invoice_number', 'like', "%{$q}%"),
                    );
            });
        }

        $perPage = min(max((int) $request->input('per_page', 25), 1), 100);
        $paginator = $query->paginate($perPage);
        $paginator->setCollection(
            $paginator->getCollection()->map(
                fn (SupplierPayment $payment) => $this->mapPaymentRow($payment),
            ),
        );

        return $paginator;
    }

    public function recordPayment(Request $request, Supplier $supplier): SupplierPayment
    {
        $data = $request->validate([
            'lpo_no' => 'nullable|integer',
            'lpo_supplier_invoice_id' => 'nullable|integer',
            'branch_id' => 'nullable|integer|exists:branches,id',
            'payment_method_id' => 'required|integer|exists:payment_methods,id',
            'amount_paid' => 'required|numeric|min:0.01',
            'manual_amount' => 'nullable|boolean',
            'declared_payable' => 'nullable|numeric|min:0',
            'amount_due_snapshot' => 'nullable|numeric|min:0',
            'cheque_number' => 'nullable|string|max:45',
            'reference_number' => 'nullable|string|max:100',
            'date_paid' => 'required|date|before_or_equal:today',
            'notes' => 'nullable|string',
        ]);

        $user = $request->user();
        $access = app(UserAccessService::class);
        $manual = (bool) ($data['manual_amount'] ?? false);
        $amount = (float) $data['amount_paid'];
        $lpoNo = isset($data['lpo_no']) ? (int) $data['lpo_no'] : null;
        $invoiceId = isset($data['lpo_supplier_invoice_id']) ? (int) $data['lpo_supplier_invoice_id'] : null;
        $invoice = null;
        $lpo = null;

        if ($invoiceId) {
            $invoice = LpoSupplierInvoice::query()
                ->whereKey($invoiceId)
                ->where('supplier_id', $supplier->id)
                ->first();

            if (! $invoice) {
                throw ValidationException::withMessages([
                    'lpo_supplier_invoice_id' => ['The selected supplier invoice does not belong to this supplier.'],
                ]);
            }

            $invoiceLpoNo = (int) ($invoice->lpo_no ?? 0);
            if ($invoiceLpoNo <= 0) {
                throw ValidationException::withMessages([
                    'lpo_supplier_invoice_id' => ['This supplier invoice is not linked to an LPO.'],
                ]);
            }

            if ($lpoNo && $lpoNo !== $invoiceLpoNo) {
                throw ValidationException::withMessages([
                    'lpo_no' => ['LPO does not match the selected supplier invoice.'],
                ]);
            }

            $lpoNo = $invoiceLpoNo;
        }

        if ($lpoNo) {
            $lpo = LpoMst::query()
                ->where('lpo_no', $lpoNo)
                ->where('supplier_id', $supplier->id)
                ->whereNull('deleted_at')
                ->first();

            if (! $lpo) {
                throw ValidationException::withMessages([
                    'lpo_no' => ['The selected LPO does not belong to this supplier.'],
                ]);
            }

            if (! $manual) {
                $lpoSummary = $this->lpoModule->summary($lpoNo);
                $balanceDue = (float) ($lpoSummary['balance_due'] ?? 0);
                if ($balanceDue <= 0) {
                    throw ValidationException::withMessages([
                        'amount_paid' => ['This LPO has no balance on record. Use manual payable amount if needed.'],
                    ]);
                }

            }
        }

        $branchId = isset($data['branch_id']) ? (int) $data['branch_id'] : null;
        if (! $branchId && $lpo?->branch_id) {
            $branchId = (int) $lpo->branch_id;
        }
        if (! $branchId && $user?->branch_id) {
            $branchId = (int) $user->branch_id;
        }
        if ($branchId && $user) {
            $access->assertBranchInOrganization($user, $branchId, $request);
            $access->assertBranchAccess($user, $branchId);
        }
        $this->assertPaymentMethodAvailableAtBranch(
            (int) $supplier->organization_id,
            (int) $data['payment_method_id'],
            $branchId,
        );

        return DB::transaction(function () use ($request, $supplier, $data, $manual, $amount, $lpoNo, $invoiceId, $branchId) {
            $payment = SupplierPayment::create([
                'organization_id' => $supplier->organization_id,
                'branch_id' => $branchId,
                'supplier_id' => $supplier->id,
                'lpo_no' => $lpoNo,
                'lpo_supplier_invoice_id' => $invoiceId,
                'payment_method_id' => (int) $data['payment_method_id'],
                'amount_paid' => $amount,
                'manual_amount' => $manual,
                'declared_payable' => $manual ? ($data['declared_payable'] ?? null) : null,
                'amount_due_snapshot' => $data['amount_due_snapshot'] ?? null,
                'cheque_number' => $data['cheque_number'] ?? null,
                'reference_number' => $data['reference_number'] ?? null,
                'date_paid' => $data['date_paid'],
                'paid_by' => (int) $request->user()->id,
                'notes' => $data['notes'] ?? null,
            ]);

            if ($lpoNo) {
                $this->syncLpoClearedStatus($lpoNo);
            }

            app(\App\Services\Sales\ServiceMaterialDebtService::class)->applySupplierPayment(
                (int) $supplier->organization_id,
                (int) $supplier->id,
                (float) $amount,
            );

            return $payment;
        });
    }

    public function updatePayment(
        Request $request,
        SupplierPayment $payment,
        User $user,
        $gate,
    ): SupplierPayment {
        $data = $request->validate([
            'lpo_no' => 'sometimes|nullable|integer',
            'lpo_supplier_invoice_id' => 'sometimes|nullable|integer',
            'payment_method_id' => 'sometimes|required|integer|exists:payment_methods,id',
            'amount_paid' => 'sometimes|required|numeric|min:0.01',
            'manual_amount' => 'sometimes|boolean',
            'declared_payable' => 'sometimes|nullable|numeric|min:0',
            'amount_due_snapshot' => 'sometimes|nullable|numeric|min:0',
            'cheque_number' => 'sometimes|nullable|string|max:45',
            'reference_number' => 'sometimes|nullable|string|max:100',
            'date_paid' => 'sometimes|required|date|before_or_equal:today',
            'notes' => 'sometimes|nullable|string',
        ]);

        if ($data === []) {
            throw ValidationException::withMessages([
                'payment' => ['Update at least one supplier payment field.'],
            ]);
        }

        $lpoNo = array_key_exists('lpo_no', $data)
            ? (! empty($data['lpo_no']) ? (int) $data['lpo_no'] : null)
            : ($payment->lpo_no ? (int) $payment->lpo_no : null);
        $invoiceId = array_key_exists('lpo_supplier_invoice_id', $data)
            ? (! empty($data['lpo_supplier_invoice_id']) ? (int) $data['lpo_supplier_invoice_id'] : null)
            : ($payment->lpo_supplier_invoice_id ? (int) $payment->lpo_supplier_invoice_id : null);

        if (array_key_exists('lpo_no', $data) && $lpoNo === null
            && ! array_key_exists('lpo_supplier_invoice_id', $data)) {
            $invoiceId = null;
        }

        if ($invoiceId) {
            $invoice = LpoSupplierInvoice::query()
                ->whereKey($invoiceId)
                ->where('supplier_id', $payment->supplier_id)
                ->first();

            if (! $invoice) {
                throw ValidationException::withMessages([
                    'lpo_supplier_invoice_id' => ['The selected supplier invoice does not belong to this supplier.'],
                ]);
            }

            $invoiceLpoNo = (int) ($invoice->lpo_no ?? 0);
            if ($lpoNo && $lpoNo !== $invoiceLpoNo) {
                throw ValidationException::withMessages([
                    'lpo_no' => ['LPO does not match the selected supplier invoice.'],
                ]);
            }
            $lpoNo = $invoiceLpoNo;
        }

        $lpo = null;
        if ($lpoNo) {
            $lpo = LpoMst::query()
                ->where('lpo_no', $lpoNo)
                ->where('organization_id', $payment->organization_id)
                ->where('supplier_id', $payment->supplier_id)
                ->whereNull('deleted_at')
                ->first();

            if (! $lpo) {
                throw ValidationException::withMessages([
                    'lpo_no' => ['The selected LPO does not belong to this supplier.'],
                ]);
            }
            $this->assertLpoBranchAccess($user, $lpo);
        }
        $this->assertPaymentMethodAvailableAtBranch(
            (int) $payment->organization_id,
            (int) ($data['payment_method_id'] ?? $payment->payment_method_id),
            $lpo?->branch_id
                ? (int) $lpo->branch_id
                : ($payment->branch_id ? (int) $payment->branch_id : ($user->branch_id ? (int) $user->branch_id : null)),
        );

        $accountingEnabled = $gate->enabled('accounting');
        if ($accountingEnabled) {
            $settings = app(AccountingSettingsResolver::class)
                ->fromFinanceSettings($gate->moduleSettings('finance'));
            if ($settings->usesExternalLedger() && AccountingExportQueue::query()
                ->where('organization_id', $payment->organization_id)
                ->where('reference_type', 'supplier_payment')
                ->where('reference_id', $payment->id)
                ->exists()) {
                throw ValidationException::withMessages([
                    'payment' => ['This payment has already entered the external accounting ledger and cannot be edited here. Delete it and record a corrected payment.'],
                ]);
            }

        }

        $hadPostedJournal = $accountingEnabled && JournalEntry::query()
            ->where('organization_id', $payment->organization_id)
            ->where('reference_type', 'supplier_payment')
            ->where('reference_id', $payment->id)
            ->where('status', 'posted')
            ->exists();
        $oldLpoNo = $payment->lpo_no ? (int) $payment->lpo_no : null;

        return DB::transaction(function () use ($data, $payment, $user, $gate, $oldLpoNo, $lpoNo, $invoiceId, $hadPostedJournal) {
            if ($hadPostedJournal) {
                app(ReferenceJournalReversalService::class)->reverseIfEnabled(
                    'supplier_payment',
                    (int) $payment->id,
                    $user,
                    $gate,
                );
            }

            $payment->update([
                'lpo_no' => $lpoNo,
                'lpo_supplier_invoice_id' => $invoiceId,
                'payment_method_id' => $data['payment_method_id'] ?? $payment->payment_method_id,
                'amount_paid' => $data['amount_paid'] ?? $payment->amount_paid,
                'manual_amount' => $data['manual_amount'] ?? $payment->manual_amount,
                'declared_payable' => array_key_exists('declared_payable', $data)
                    ? $data['declared_payable']
                    : $payment->declared_payable,
                'amount_due_snapshot' => array_key_exists('amount_due_snapshot', $data)
                    ? $data['amount_due_snapshot']
                    : $payment->amount_due_snapshot,
                'cheque_number' => array_key_exists('cheque_number', $data)
                    ? $data['cheque_number']
                    : $payment->cheque_number,
                'reference_number' => array_key_exists('reference_number', $data)
                    ? $data['reference_number']
                    : $payment->reference_number,
                'date_paid' => $data['date_paid'] ?? $payment->date_paid,
                'notes' => array_key_exists('notes', $data) ? $data['notes'] : $payment->notes,
            ]);

            foreach (array_unique(array_filter([$oldLpoNo, $lpoNo])) as $changedLpoNo) {
                $this->syncLpoClearedStatus((int) $changedLpoNo);
            }

            $payment->load(['paymentMethod', 'paidByUser', 'supplier', 'supplierInvoice']);
            $entryNumber = $hadPostedJournal
                ? $this->nextPaymentEditEntryNumber($payment)
                : null;
            app(SupplierPaymentJournalService::class)->postIfEnabled(
                $payment,
                $user,
                $gate,
                $entryNumber,
            );

            return $payment;
        });
    }

    public function reconcilePayment(
        Request $request,
        SupplierPayment $payment,
        User $user,
    ): SupplierPayment {
        $data = $request->validate([
            'lpo_no' => 'nullable|integer|required_without:lpo_supplier_invoice_id',
            'lpo_supplier_invoice_id' => 'nullable|integer|required_without:lpo_no',
        ]);

        $invoiceId = ! empty($data['lpo_supplier_invoice_id'])
            ? (int) $data['lpo_supplier_invoice_id']
            : null;
        $lpoNo = ! empty($data['lpo_no']) ? (int) $data['lpo_no'] : null;

        if ($invoiceId) {
            $invoice = LpoSupplierInvoice::query()
                ->whereKey($invoiceId)
                ->where('supplier_id', $payment->supplier_id)
                ->first();

            if (! $invoice) {
                throw ValidationException::withMessages([
                    'lpo_supplier_invoice_id' => ['The selected supplier invoice does not belong to this supplier.'],
                ]);
            }

            $invoiceLpoNo = (int) ($invoice->lpo_no ?? 0);
            if ($lpoNo && $lpoNo !== $invoiceLpoNo) {
                throw ValidationException::withMessages([
                    'lpo_no' => ['LPO does not match the selected supplier invoice.'],
                ]);
            }
            $lpoNo = $invoiceLpoNo;
        }

        $lpo = LpoMst::query()
            ->where('lpo_no', $lpoNo)
            ->where('organization_id', $payment->organization_id)
            ->where('supplier_id', $payment->supplier_id)
            ->whereNull('deleted_at')
            ->first();

        if (! $lpo) {
            throw ValidationException::withMessages([
                'lpo_no' => ['The selected LPO does not belong to this supplier.'],
            ]);
        }
        $this->assertLpoBranchAccess($user, $lpo);

        $oldLpoNo = $payment->lpo_no ? (int) $payment->lpo_no : null;

        return DB::transaction(function () use ($payment, $invoiceId, $lpoNo, $oldLpoNo) {
            $payment->update([
                'lpo_no' => $lpoNo,
                'lpo_supplier_invoice_id' => $invoiceId,
            ]);

            foreach (array_unique(array_filter([$oldLpoNo, $lpoNo])) as $changedLpoNo) {
                $this->syncLpoClearedStatus((int) $changedLpoNo);
            }

            return $payment->load(['paymentMethod', 'paidByUser', 'supplier', 'supplierInvoice']);
        });
    }

    /**
     * Delete a mistaken supplier payment, reverse the AP journal, and reopen LPO if needed.
     */
    public function voidPayment(SupplierPayment $payment, User $user, $gate): void
    {
        DB::transaction(function () use ($payment, $user, $gate) {
            $payment->loadMissing(['supplier', 'paymentMethod']);
            $lpoNo = $payment->lpo_no ? (int) $payment->lpo_no : null;
            $paymentId = (int) $payment->id;

            $payment->delete();

            if ($lpoNo) {
                $this->syncLpoClearedStatus($lpoNo);
            }

            app(\App\Services\Accounting\ReferenceJournalReversalService::class)->reverseIfEnabled(
                'supplier_payment',
                $paymentId,
                $user,
                $gate,
            );
        });
    }

    private function assertPaymentMethodAvailableAtBranch(
        int $organizationId,
        int $paymentMethodId,
        ?int $branchId,
    ): void {
        $available = PaymentMethod::query()
            ->where('organization_id', $organizationId)
            ->forBranch($branchId)
            ->whereKey($paymentMethodId)
            ->exists();
        if (! $available) {
            throw ValidationException::withMessages([
                'payment_method_id' => ['Payment method is not available for this organization and branch.'],
            ]);
        }
    }

    protected function syncLpoClearedStatus(int $lpoNo): void
    {
        $summary = $this->lpoModule->summary($lpoNo);
        $balanceDue = (float) ($summary['balance_due'] ?? 0);

        if ($balanceDue > 0.01) {
            LpoMst::query()
                ->where('lpo_no', $lpoNo)
                ->where('cleared_flag', 1)
                ->update([
                    'cleared_flag' => 0,
                    'cleared_at' => null,
                    'lpo_status_code' => LpoModuleService::STATUS_FULLY_RECEIVED,
                ]);

            return;
        }

        LpoMst::query()
            ->where('lpo_no', $lpoNo)
            ->update([
                'cleared_flag' => 1,
                'cleared_at' => now(),
                'lpo_status_code' => LpoModuleService::STATUS_CLEARED,
            ]);
    }

    protected function assertLpoBranchAccess(User $user, LpoMst $lpo): void
    {
        $access = app(UserAccessService::class);
        $limitedBranch = $access->branchId($user);
        $lpoBranch = $lpo->branch_id !== null ? (int) $lpo->branch_id : null;
        if ($limitedBranch !== null && $lpoBranch !== $limitedBranch) {
            abort(403, 'You do not have access to this LPO.');
        }
        $access->assertBranchAccess($user, $lpoBranch);
    }

    protected function nextPaymentEditEntryNumber(SupplierPayment $payment): string
    {
        $base = 'SPAY-'.$payment->id.'-EDIT';
        $suffix = 1;
        $candidate = $base.'-'.$suffix;

        while (JournalEntry::query()
            ->where('organization_id', $payment->organization_id)
            ->where('entry_number', $candidate)
            ->exists()) {
            $candidate = $base.'-'.(++$suffix);
        }

        return $candidate;
    }

    protected function mapPurchaseRow(array $lpoSummary): array
    {
        $lpo = $lpoSummary['lpo'];
        $receivedPayable = (float) ($lpo['received_payable_total'] ?? 0);

        return [
            'lpo_no' => (int) $lpo['lpo_no'],
            'lpo_seq' => (int) ($lpo['lpo_seq'] ?? 0),
            'po_number' => $lpo['po_number'] ?? null,
            'status_name' => $lpo['status_name'] ?? null,
            'supplier_invoice_no' => $lpo['supplier_invoice_no'] ?? null,
            'reference_number' => $lpo['reference_number'] ?? null,
            'order_date' => $lpo['order_date'] ?? $lpo['created_at'] ?? null,
            'net_amount' => (float) ($lpo['net_amount'] ?? 0),
            'total_amount' => (float) ($lpo['total_amount'] ?? 0),
            'amount_paid' => (float) ($lpo['amount_paid'] ?? 0),
            'balance_due' => (float) ($lpo['balance_due'] ?? 0),
            'payment_status' => $lpo['payment_status'] ?? 'unpaid',
            'received_payable_total' => $receivedPayable,
            'items_fully_received' => $receivedPayable > 0,
            'can_pay' => $receivedPayable > 0,
        ];
    }

    public function formatPayment(SupplierPayment $payment): array
    {
        return $this->mapPaymentRow($payment);
    }

    protected function asCarbon(mixed $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $value instanceof Carbon ? $value : Carbon::parse($value);
    }

    protected function mapPaymentRow(SupplierPayment $payment): array
    {
        $dueSnapshot = (float) ($payment->amount_due_snapshot ?? 0);
        $amountPaid = (float) $payment->amount_paid;
        $lpoDisplay = $this->lpoDisplayFields($payment->lpo_no ? (int) $payment->lpo_no : null);

        return [
            'id' => (int) $payment->id,
            'organization_id' => (int) $payment->organization_id,
            'branch_id' => $payment->branch_id ? (int) $payment->branch_id : null,
            'supplier_id' => (int) $payment->supplier_id,
            'supplier_name' => $payment->supplier?->supplier_name,
            'lpo_no' => $payment->lpo_no ? (int) $payment->lpo_no : null,
            'lpo_supplier_invoice_id' => $payment->lpo_supplier_invoice_id
                ? (int) $payment->lpo_supplier_invoice_id
                : null,
            'supplier_invoice_number' => $payment->supplierInvoice?->supplier_invoice_number
                ?? ($lpoDisplay['supplier_invoice_no'] ?? null),
            'lpo_seq' => $lpoDisplay['lpo_seq'],
            'po_number' => $lpoDisplay['po_number'],
            'amount_paid' => $amountPaid,
            'amount_due_snapshot' => $dueSnapshot > 0 ? $dueSnapshot : null,
            'is_partial' => $dueSnapshot > 0 && $amountPaid + 0.01 < $dueSnapshot,
            'manual_amount' => (bool) $payment->manual_amount,
            'payment_method' => $payment->paymentMethod?->method_name,
            'payment_method_id' => (int) $payment->payment_method_id,
            'reference_number' => $payment->reference_number,
            'cheque_number' => $payment->cheque_number,
            'date_paid' => $payment->date_paid?->toDateString(),
            'paid_by' => (int) $payment->paid_by,
            'paid_by_name' => $payment->paidByUser?->full_name ?? $payment->paidByUser?->username,
            'notes' => $payment->notes,
        ];
    }

    /** @return array{lpo_seq: ?int, po_number: ?string} */
    protected function lpoDisplayFields(?int $lpoNo): array
    {
        if (! $lpoNo) {
            return ['lpo_seq' => null, 'po_number' => null];
        }

        static $cache = [];
        if (! array_key_exists($lpoNo, $cache)) {
            $lpo = LpoMst::query()
                ->select('lpo_no', 'lpo_seq', 'created_at', 'sent_at', 'reference_number')
                ->where('lpo_no', $lpoNo)
                ->first();

            if (! $lpo) {
                $cache[$lpoNo] = ['lpo_seq' => null, 'po_number' => null];
            } else {
                $orderDate = $lpo->created_at ?? $lpo->sent_at;
                $cache[$lpoNo] = [
                    'lpo_seq' => (int) $lpo->lpo_seq,
                    'po_number' => $this->lpoModule->formatPoNumber((int) $lpo->lpo_seq, $orderDate),
                ];
            }
        }

        return $cache[$lpoNo];
    }
}
