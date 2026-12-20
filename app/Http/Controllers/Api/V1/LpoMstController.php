<?php
namespace App\Http\Controllers\Api\V1;

use App\Models\ActionRequest;
use App\Models\LpoMst;
use App\Models\LpoStatus;
use App\Models\LpoTxn;
use App\Models\Organization;
use App\Models\Product;
use App\Models\Supplier;
use App\Services\Erp\ErpContext;
use App\Services\LpoModuleService;
use App\Services\Purchasing\LpoDocumentPdfService;
use App\Services\Purchasing\LpoNumberAllocator;
use App\Services\Purchasing\LpoWorkflowService;
use App\Services\Purchasing\ProcurementSettingsResolver;
use App\Services\Kra\SalesVatCalculator;
use App\Services\Sales\SalesVatSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LpoMstController extends BaseResourceController
{
    public function __construct(
        protected LpoModuleService $lpoModule,
        protected LpoWorkflowService $workflow,
        protected LpoNumberAllocator $lpoNumbers,
        protected ErpContext $erp,
    ) {}

    protected function modelClass(): string
    {
        return LpoMst::class;
    }

    protected function routeKeyColumn(): string
    {
        return 'lpo_no';
    }

    protected function baseQuery(Request $request)
    {
        return parent::baseQuery($request)->whereNull('deleted_at');
    }

    public function index(Request $request)
    {
        $query = $this->baseQuery($request);

        if ($request->filled('supplier_id')) {
            $query->where('supplier_id', $request->input('supplier_id'));
        }

        if ($request->filled('status_code')) {
            $query->where('lpo_status_code', $request->input('status_code'));
        }

        foreach ((array) $request->input('filter', []) as $col => $val) {
            if (in_array($col, $this->filterableColumns(), true)) {
                $query->where($col, $val);
            }
        }

        if ($q = $request->input('q')) {
            $query->where(function ($inner) use ($q) {
                $inner->where('lpo_no', 'like', "%{$q}%")
                    ->orWhere('reference_number', 'like', "%{$q}%")
                    ->orWhereHas('supplier', function ($supplier) use ($q) {
                        $supplier->where('supplier_name', 'like', "%{$q}%");
                    });
            });
        }

        $orgId = (int) ($request->user()?->organization_id ?? 0);

        if ($request->boolean('approval_pending')) {
            $pendingLpoNos = ActionRequest::query()
                ->where('organization_id', $orgId)
                ->where('type', 'lpo_approval')
                ->where('reference_type', 'lpo_mst')
                ->where('status', 'pending')
                ->pluck('reference_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            if ($pendingLpoNos === []) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereIn('lpo_no', $pendingLpoNos);
            }
        }

        $perPage = min((int) $request->input('per_page', 25), 200);

        $paginator = $query->with('supplier')->orderByDesc('lpo_no')->paginate($perPage);
        $mapped = $this->lpoModule->mapListRows($paginator->getCollection(), $orgId, $request->user());
        $paginator->setCollection(collect($mapped));

        return response()->json($paginator);
    }

    public function dashboard(Request $request)
    {
        $startOfMonth = now()->startOfMonth();
        $base = $this->baseQuery($request);

        $monthly = (clone $base)->where(function ($q) use ($startOfMonth) {
            $q->where('created_at', '>=', $startOfMonth)
                ->orWhere('sent_at', '>=', $startOfMonth);
        });

        $pendingStatuses = [0, 1, 2, 3, 4];

        return response()->json([
            'total_pos' => (clone $monthly)->count(),
            'total_value' => (float) ((clone $monthly)->sum('total_amount') ?? 0),
            'pending_count' => (clone $base)->whereIn('lpo_status_code', $pendingStatuses)->count(),
            'cleared_count' => (clone $base)->where(function ($q) {
                $q->where('lpo_status_code', LpoModuleService::STATUS_CLEARED)
                    ->orWhere('cleared_flag', 1);
            })->count(),
            'partially_received_count' => (clone $base)
                ->where('lpo_status_code', LpoModuleService::STATUS_PARTIALLY_RECEIVED)
                ->count(),
        ]);
    }

    public function summary(Request $request, string $lpoNo)
    {
        $orgId = (int) ($request->user()?->organization_id ?? 0);

        return response()->json($this->lpoModule->summary((int) $lpoNo, $orgId, $request->user()));
    }

    public function pdf(Request $request, string $lpoNo)
    {
        $orgId = (int) ($request->user()?->organization_id ?? 0);
        $this->baseQuery($request)->where($this->routeKeyColumn(), $lpoNo)->firstOrFail();

        $built = app(LpoDocumentPdfService::class)->buildForLpo(
            (int) $lpoNo,
            $orgId,
            $request->user(),
        );

        return response($built['binary'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$built['filename'].'"',
        ]);
    }

    public function show(Request $request, string $id)
    {
        $model = $this->baseQuery($request)->where($this->routeKeyColumn(), $id)->firstOrFail();

        return response()->json($model);
    }

    public function storeFull(Request $request)
    {
        $payload = $this->validateFullPayload($request);
        $user = $request->user();
        $org = Organization::findOrFail($user->organization_id);
        $settings = ProcurementSettingsResolver::forOrganization($org);

        if (! empty($payload['branch_id'])) {
            $this->access()->assertBranchInOrganization($user, (int) $payload['branch_id'], $request);
            $this->access()->assertBranchAccess($user, (int) $payload['branch_id']);
        }

        $lpo = DB::transaction(function () use ($payload, $user, $settings, $org) {
            Supplier::query()
                ->where('id', $payload['supplier_id'])
                ->where('organization_id', $org->id)
                ->firstOrFail();

            $costPriceIncludesVat = (bool) ($settings['lpo_cost_price_includes_vat'] ?? true);
            $totals = $this->computeTotals($payload['lines'], $org, $costPriceIncludesVat);
            $dueDate = $payload['due_date']
                ?? now()->addDays($settings['default_payment_terms_days'])->toDateString();

            $lpo = LpoMst::create([
                'organization_id' => $org->id,
                'branch_id' => $payload['branch_id'] ?? $user->branch_id,
                'lpo_seq' => $this->lpoNumbers->nextForOrganization((int) $org->id),
                'supplier_id' => $payload['supplier_id'],
                'reference_number' => $payload['reference_number'] ?? null,
                'due_date' => $dueDate,
                'delivery_address' => $payload['delivery_address'] ?? null,
                'terms' => $payload['terms'] ?? null,
                'instructions' => $payload['instructions'] ?? null,
                'lpo_status_code' => $payload['lpo_status_code'] ?? LpoWorkflowService::STATUS_AWAITING_CHECK,
                'total_amount' => $totals['total'],
                'vat_amount' => $totals['vat'],
                'cost_price_includes_vat' => $costPriceIncludesVat,
                'net_amount' => $totals['total'],
                'created_by' => $user->id,
                'created_at' => now(),
            ]);

            foreach ($payload['lines'] as $index => $line) {
                LpoTxn::create([
                    'lpo_no' => $lpo->lpo_no,
                    'product_code' => $line['product_code'],
                    'ordered_qty' => $line['ordered_qty'],
                    'cost_price' => $line['cost_price'],
                    'vat_rate' => $totals['line_vat_rates'][$index],
                    'uom' => $line['uom'] ?? null,
                    'received_qty' => 0,
                    'offer_qty' => 0,
                ]);
            }

            return $lpo;
        });

        return response()->json([
            'lpo' => $lpo,
            'lpo_no' => $lpo->lpo_no,
        ], 201);
    }

    public function updateFull(Request $request, string $lpoNo)
    {
        $lpo = $this->baseQuery($request)->where($this->routeKeyColumn(), $lpoNo)->firstOrFail();
        if ((int) $lpo->lpo_status_code >= LpoModuleService::STATUS_AWAITING_RECEIVE) {
            throw ValidationException::withMessages([
                'lpo' => ['This LPO cannot be edited after it has been sent to the supplier.'],
            ]);
        }

        $payload = $this->validateFullPayload($request, updating: true);

        if (array_key_exists('branch_id', $payload) && $payload['branch_id'] !== null) {
            $this->access()->assertBranchInOrganization($request->user(), (int) $payload['branch_id'], $request);
            $this->access()->assertBranchAccess($request->user(), (int) $payload['branch_id']);
        }

        DB::transaction(function () use ($lpo, $payload) {
            $org = Organization::findOrFail($lpo->organization_id);
            $costPriceIncludesVat = (bool) ($lpo->cost_price_includes_vat ?? true);
            $totals = $this->computeTotals($payload['lines'], $org, $costPriceIncludesVat);

            $lpo->update([
                'branch_id' => $payload['branch_id'] ?? $lpo->branch_id,
                'supplier_id' => $payload['supplier_id'],
                'reference_number' => $payload['reference_number'] ?? null,
                'due_date' => $payload['due_date'] ?? $lpo->due_date,
                'delivery_address' => $payload['delivery_address'] ?? null,
                'terms' => $payload['terms'] ?? null,
                'instructions' => $payload['instructions'] ?? null,
                'lpo_status_code' => $payload['lpo_status_code'] ?? $lpo->lpo_status_code,
                'total_amount' => $totals['total'],
                'vat_amount' => $totals['vat'],
                'cost_price_includes_vat' => $costPriceIncludesVat,
                'net_amount' => $totals['total'],
            ]);

            LpoTxn::query()->where('lpo_no', $lpo->lpo_no)->delete();
            foreach ($payload['lines'] as $index => $line) {
                LpoTxn::create([
                    'lpo_no' => $lpo->lpo_no,
                    'product_code' => $line['product_code'],
                    'ordered_qty' => $line['ordered_qty'],
                    'cost_price' => $line['cost_price'],
                    'vat_rate' => $totals['line_vat_rates'][$index],
                    'uom' => $line['uom'] ?? null,
                    'received_qty' => 0,
                    'offer_qty' => 0,
                ]);
            }
        });

        return response()->json($this->lpoModule->summary((int) $lpoNo, (int) $request->user()->organization_id, $request->user()));
    }

    public function workflow(Request $request, string $lpoNo)
    {
        $data = $request->validate([
            'action' => 'required|in:mark_checked,submit_for_approval,approve,mark_sent,force_mark_sent',
        ]);

        $lpo = $this->baseQuery($request)->where($this->routeKeyColumn(), $lpoNo)->firstOrFail();
        $org = Organization::findOrFail($request->user()->organization_id);
        $updated = $this->workflow->applyAction($lpo, $data['action'], $request->user(), $org);

        return response()->json($this->lpoModule->summary((int) $updated->lpo_no, (int) $org->id, $request->user()));
    }

    public function update(Request $request, string $id)
    {
        $model = $this->baseQuery($request)->where($this->routeKeyColumn(), $id)->firstOrFail();
        $rules = array_fill_keys($this->fillableFields(), 'nullable');
        $model->update($request->validate($rules));

        return response()->json($model);
    }

    public function destroy(Request $request, string $id)
    {
        $model = $this->baseQuery($request)->where($this->routeKeyColumn(), $id)->firstOrFail();
        $user = $request->user();
        $statusCode = (int) ($model->lpo_status_code ?? 0);

        if (! $this->lpoModule->canDeleteLpo($user, $statusCode)) {
            throw ValidationException::withMessages([
                'lpo' => ['Only draft or pre-receive purchase orders can be deleted. Ask an administrator to remove test or mistaken received orders.'],
            ]);
        }

        $payload = [
            'deleted_at' => now(),
        ];
        if ($user?->id && \Illuminate\Support\Facades\Schema::hasColumn($model->getTable(), 'deleted_by')) {
            $payload['deleted_by'] = $user->id;
        }

        $model->update($payload);

        return response()->json(null, 204);
    }

    /** @return array<string, mixed> */
    protected function validateFullPayload(Request $request, bool $updating = false): array
    {
        $req = $updating ? 'sometimes|' : 'required|';

        return $request->validate([
            'supplier_id' => $req.'integer|exists:suppliers,id',
            'branch_id' => 'nullable|integer|exists:branches,id',
            'reference_number' => 'nullable|string|max:120',
            'due_date' => 'nullable|date',
            'delivery_address' => 'nullable|string|max:500',
            'terms' => 'nullable|string|max:2000',
            'instructions' => 'nullable|string|max:2000',
            'lpo_status_code' => 'nullable|integer|min:0|max:7',
            'lines' => $req.'array|min:1',
            'lines.*.product_code' => 'required|string|max:50',
            'lines.*.ordered_qty' => 'required|numeric|min:0.001',
            'lines.*.cost_price' => 'required|numeric|min:0',
            'lines.*.uom' => 'nullable|string|max:50',
        ]);
    }

    /** @param  array<int, array<string, mixed>>  $lines
     * @return array{subtotal: float, vat: float, total: float, line_vat_rates: array<int, float>}
     */
    protected function computeTotals(array $lines, Organization $organization, bool $costPriceIncludesVat = true): array
    {
        $subtotal = 0.0;
        $vat = 0.0;
        $total = 0.0;
        $lineVatRates = [];
        $taxableSubtotals = [];
        $salesSettings = array_merge(
            config('erp.module_settings_defaults.sales', []),
            is_array($organization->module_settings['sales'] ?? null) ? $organization->module_settings['sales'] : [],
        );
        $vatEnabled = SalesVatSettings::enabled($salesSettings);

        foreach ($lines as $index => $line) {
            $product = Product::with('vat')->where('product_code', $line['product_code'])->first();
            $qty = (float) $line['ordered_qty'];
            $cost = (float) $line['cost_price'];
            $lineAmount = round($qty * $cost, 2);
            $vatRate = $costPriceIncludesVat
                ? SalesVatCalculator::vatRateFromProduct($product, $vatEnabled)
                : LpoModuleService::LPO_EXCLUSIVE_VAT_RATE;
            $lineVatRates[$index] = $vatRate;
            if ($costPriceIncludesVat) {
                $gross = $lineAmount;
                $lineVat = SalesVatCalculator::vatFromInclusiveGross($gross, $vatRate, $vatEnabled);
                $lineNet = round($gross - $lineVat, 2);
                $total += $gross;
                $vat += $lineVat;
            } else {
                $lineNet = $lineAmount;
                $rateKey = number_format($vatRate, 4, '.', '');
                $taxableSubtotals[$rateKey] = ($taxableSubtotals[$rateKey] ?? 0.0) + $lineNet;
            }
            $subtotal += $lineNet;
        }

        if (! $costPriceIncludesVat) {
            foreach ($taxableSubtotals as $rate => $taxableSubtotal) {
                $vat += round($taxableSubtotal * (float) $rate / 100, 2);
            }
            $total = $subtotal + $vat;
        }

        return [
            'subtotal' => round($subtotal, 2),
            'vat' => round($vat, 2),
            'total' => round($total, 2),
            'line_vat_rates' => $lineVatRates,
        ];
    }
}
