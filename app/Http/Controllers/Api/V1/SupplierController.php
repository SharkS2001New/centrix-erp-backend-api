<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Supplier;
use App\Services\Accounting\SupplierPaymentJournalService;
use App\Services\Erp\ErpContext;
use App\Services\Purchasing\SupplierCreditNoteService;
use App\Services\SupplierModuleService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SupplierController extends BaseResourceController
{
    public function __construct(
        protected SupplierModuleService $supplierModule,
        protected ErpContext $erp,
    ) {}

    protected function modelClass(): string
    {
        return Supplier::class;
    }

    protected function sortableColumns(): array
    {
        return [
            'supplier_name',
            'supplier_code',
            'contact_person',
            'phone',
            'town',
            'created_at',
        ];
    }

    protected function scopesByOrganization(): bool
    {
        return false;
    }

    protected function scopesByBranch(): bool
    {
        return false;
    }

    protected function scopedSupplierQuery(Request $request)
    {
        $query = Supplier::query();
        $user = $request->user();
        if (! $user) {
            return $query;
        }

        $orgId = (int) ($this->access()->organizationId($user, $request) ?? 0);
        if ($orgId > 0) {
            $query->where('suppliers.organization_id', $orgId);
        }

        $limitedBranch = $this->access()->branchId($user);
        if ($limitedBranch !== null) {
            $requested = $request->input('filter.branch_id', $request->input('branch_id'));
            if ($requested !== null && $requested !== '' && (int) $requested !== $limitedBranch) {
                abort(403, 'You can only operate within your assigned branch.');
            }

            $query->where(function ($inner) use ($limitedBranch) {
                $inner->whereNull('suppliers.branch_id')
                    ->orWhere('suppliers.branch_id', $limitedBranch);
            });

            return $query;
        }

        $requested = $request->input('filter.branch_id', $request->input('branch_id'));
        if ($requested !== null && $requested !== '') {
            $branchId = (int) $requested;
            $this->access()->assertBranchInOrganization($user, $branchId, $request);
            $query->where(function ($inner) use ($branchId) {
                $inner->whereNull('suppliers.branch_id')
                    ->orWhere('suppliers.branch_id', $branchId);
            });
        }

        return $query;
    }

    protected function normalizeSupplierWriteData(Request $request, array $data, ?Supplier $existing = null): array
    {
        $user = $request->user();
        if (! $user) {
            $data['organization_id'] ??= null;

            return $data;
        }

        $orgId = (int) ($this->access()->organizationId($user, $request) ?? $user->organization_id ?? 0);
        if ($orgId > 0) {
            $data['organization_id'] = $orgId;
        }

        $limitedBranch = $this->access()->branchId($user);
        if ($limitedBranch !== null) {
            if (array_key_exists('branch_id', $data)
                && $data['branch_id'] !== null
                && (int) $data['branch_id'] !== $limitedBranch) {
                throw ValidationException::withMessages([
                    'branch_id' => ['You can only assign suppliers to your branch.'],
                ]);
            }
            $data['branch_id'] = $limitedBranch;

            return $data;
        }

        if (array_key_exists('branch_id', $data) && $data['branch_id'] !== null && $data['branch_id'] !== '') {
            $branchId = (int) $data['branch_id'];
            $this->access()->assertBranchInOrganization($user, $branchId, $request);
            $data['branch_id'] = $branchId;
        } else {
            $data['branch_id'] = null;
        }

        return $data;
    }

    public function store(Request $request)
    {
        $rules = array_fill_keys($this->fillableFields(), 'nullable');
        $rules['supplier_name'] = 'required|string|max:255';
        $data = $request->validate($rules);
        $user = $request->user();

        $supplier = DB::transaction(function () use ($data, $user, $request) {
            if ($user && in_array('organization_id', $this->fillableFields(), true)) {
                $orgId = $this->access()->organizationId($user, $request);
                if ($orgId) {
                    $data['organization_id'] = $orgId;
                }
            }

            $organizationId = (int) ($data['organization_id'] ?? $user?->organization_id ?? 0);
            if ($organizationId < 1) {
                throw new \InvalidArgumentException('Organization is required to create a supplier.');
            }

            $data['organization_id'] = $organizationId;
            $data = $this->normalizeSupplierWriteData($request, $data);

            if (trim((string) ($data['supplier_code'] ?? '')) === '') {
                $data['supplier_code'] = Supplier::generateNextSupplierCode($organizationId);
            }

            if ($user) {
                $data['created_by'] = $user->id;
            }

            return Supplier::create($data);
        });

        if ($user && $this->auditable()) {
            $this->auditLogger()->logModel($user, 'create', $supplier, request: $request);
        }

        return response()->json($supplier, 201);
    }

    public function index(Request $request)
    {
        $query = $this->scopedSupplierQuery($request);
        foreach ((array) $request->input('filter', []) as $col => $val) {
            if (in_array($col, $this->filterableColumns(), true)) {
                $query->where($col, $val);
            }
        }
        if ($q = trim((string) $request->input('q', ''))) {
            $query->where(function ($inner) use ($q) {
                $inner->where('supplier_name', 'like', "%{$q}%")
                    ->orWhere('contact_person', 'like', "%{$q}%")
                    ->orWhere('phone', 'like', "%{$q}%")
                    ->orWhere('alternate_phone', 'like', "%{$q}%")
                    ->orWhere('email', 'like', "%{$q}%")
                    ->orWhere('town', 'like', "%{$q}%")
                    ->orWhere('tax_pin', 'like', "%{$q}%")
                    ->orWhere('terms_of_payment', 'like', "%{$q}%")
                    ->orWhere('address', 'like', "%{$q}%");
            });
        }

        if ($request->filled('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        $perPage = min((int) $request->input('per_page', 25), 200);
        $this->applyListOrdering($request, $query, 'supplier_name', 'asc');
        $paginator = $query->paginate($perPage);

        $organizationId = (int) $request->user()->organization_id;
        $balances = $this->supplierModule->balancesForSuppliers(
            collect($paginator->items())->pluck('id'),
            $organizationId,
        );

        $paginator->getCollection()->transform(function (Supplier $supplier) use ($balances) {
            $supplier->setAttribute('current_balance', $balances->get($supplier->id, 0.0));

            return $supplier;
        });

        return response()->json($paginator);
    }

    public function show(Request $request, string $id)
    {
        $supplier = $this->findScopedSupplier($request, $id);
        $balance = $this->supplierModule->balancesForSuppliers(
            collect([$supplier->id]),
            (int) $request->user()->organization_id,
        )->get($supplier->id, 0.0);
        $supplier->setAttribute('current_balance', $balance);

        return response()->json($supplier);
    }

    public function update(Request $request, string $id)
    {
        $supplier = $this->findScopedSupplier($request, $id);
        $rules = array_fill_keys($this->fillableFields(), 'nullable');
        $rules['supplier_name'] = 'sometimes|required|string|max:255';
        $rules['branch_id'] = 'nullable|integer|exists:branches,id';
        $data = $request->validate($rules);
        unset($data['organization_id'], $data['created_by'], $data['deleted_by'], $data['deleted_at']);
        $data = $this->normalizeSupplierWriteData($request, $data, $supplier);
        $supplier->update($data);
        $supplier->refresh();

        if ($request->user() && $this->auditable()) {
            $this->auditLogger()->logModel($request->user(), 'update', $supplier, request: $request);
        }

        return response()->json($supplier);
    }

    public function destroy(Request $request, string $id)
    {
        $supplier = $this->findScopedSupplier($request, $id);
        $supplier->delete();

        return response()->json(null, 204);
    }

    protected function findScopedSupplier(Request $request, string $id): Supplier
    {
        return $this->scopedSupplierQuery($request)
            ->where('suppliers.id', $id)
            ->whereNull('suppliers.deleted_at')
            ->firstOrFail();
    }

    public function dashboard(Request $request)
    {
        $query = $this->scopedSupplierQuery($request)->whereNull('suppliers.deleted_at');
        $ids = (clone $query)->pluck('suppliers.id');
        $organizationId = (int) ($this->access()->organizationId($request->user(), $request) ?? $request->user()->organization_id);
        $amountOwing = $this->supplierModule->balancesForSuppliers($ids, $organizationId)->sum();

        return response()->json([
            'total' => (clone $query)->count(),
            'active' => (clone $query)->where('suppliers.is_active', true)->count(),
            'amount_owing' => round($amountOwing, 2),
            'credit_due' => round($amountOwing, 2),
        ]);
    }

    public function recalculateBalances(Request $request)
    {
        return response()->json([
            'message' => 'Supplier balances are computed from LPO receipts, unpaid service materials, payments, and approved supplier credits.',
            'recalculated' => true,
        ]);
    }

    public function summary(Request $request, string $supplier)
    {
        $model = $this->findScopedSupplier($request, $supplier);
        $summary = $this->supplierModule->summary($model, $request);
        $creditNoteService = app(SupplierCreditNoteService::class);
        $creditNotes = $creditNoteService->listForUser($request->user(), [
                'supplier_id' => (int) $model->id,
                'per_page' => 100,
            ]);
        $summary['credit_notes'] = $creditNotes->getCollection()
            ->map(fn ($note) => $creditNoteService->withActionFlags($note, $request->user())->toArray())
            ->values()
            ->all();

        return response()->json($summary);
    }

    public function storePayment(Request $request, string $supplier)
    {
        $model = $this->findScopedSupplier($request, $supplier);
        $payment = $this->supplierModule->recordPayment($request, $model);
        $payment->load(['paymentMethod', 'paidByUser', 'supplier', 'supplierInvoice']);

        app(SupplierPaymentJournalService::class)->postIfEnabled(
            $payment,
            $request->user(),
            $this->erp->gateForUser($request->user()),
        );

        return response()->json(
            $this->supplierModule->formatPayment($payment),
            201,
        );
    }
}
