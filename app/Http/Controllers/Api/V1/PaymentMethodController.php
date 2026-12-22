<?php
namespace App\Http\Controllers\Api\V1;

use App\Models\PaymentMethod;
use App\Services\Erp\ErpContext;
use App\Services\Organization\OrganizationReferenceDataService;
use App\Services\Sales\OrgPaymentMethodFilter;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class PaymentMethodController extends BaseResourceController
{
    public function __construct(
        protected OrganizationReferenceDataService $referenceData,
    ) {
    }

    protected function modelClass(): string
    {
        return PaymentMethod::class;
    }

    protected function scopesByBranch(): bool
    {
        return false;
    }

    protected function baseQuery(Request $request)
    {
        $query = parent::baseQuery($request);
        $branchId = $this->branchContext($request);
        if ($branchId !== null) {
            $query->forBranch($branchId);
        }

        return $query;
    }

    protected function filterableColumns(): array
    {
        return array_values(array_filter(
            parent::filterableColumns(),
            static fn (string $column): bool => $column !== 'branch_id',
        ));
    }

    /** @return list<string> */
    protected function searchColumns(): array
    {
        return ['method_name', 'method_code'];
    }

    protected function defaultListOrderColumn(): ?string
    {
        return 'method_name';
    }

    protected function defaultListOrderDirection(): string
    {
        return 'asc';
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $orgId = 0;
        if ($user) {
            $orgId = (int) ($this->access()->organizationId($user, $request) ?? 0);
            if ($orgId > 0) {
                $this->referenceData->ensurePaymentMethods($orgId);
            }
        }

        // Centrix AS Mobile / checkout: only methods enabled under
        // Settings → Sales → Recording payments (not the full catalog).
        if ($request->boolean('recording_payments') && $orgId > 0) {
            return $this->indexRecordingPayments($request, $orgId);
        }

        return parent::index($request);
    }

    protected function indexRecordingPayments(Request $request, int $orgId)
    {
        $gate = app(ErpContext::class)->gateForRequest($request);
        $sales = $gate->moduleSettings('sales');
        $branchId = $this->branchContext($request);

        $methods = PaymentMethod::query()
            ->where('organization_id', $orgId)
            ->where(function ($query) {
                $query->where('is_active', true)->orWhere('is_active', 1);
            })
            ->when($branchId !== null, fn ($query) => $query->forBranch($branchId))
            ->orderBy('method_name')
            ->get();

        $options = [
            'include_credit' => $request->boolean('include_credit', true),
            'mpesa_platform' => $gate->mpesaStkPlatformEnabled(),
            'equity_platform' => $gate->equityBankPlatformEnabled(),
        ];
        if ($branchId !== null) {
            $options['branch_id'] = $branchId;
        }
        $filtered = OrgPaymentMethodFilter::filter($methods, $sales, $options);

        return response()->json([
            'data' => $filtered->values()->all(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'method_code' => 'required|string|max:20',
            'branch_id' => 'nullable|integer',
        ]);
        if (
            $this->referenceData->isSystemMethodCode((string) $data['method_code'])
            && (
                ($data['branch_id'] ?? null) !== null
                || ($request->user() && $this->access()->branchId($request->user()) !== null)
            )
        ) {
            throw ValidationException::withMessages([
                'branch_id' => ['Built-in payment methods must remain available to the whole organization.'],
            ]);
        }

        return parent::store($request);
    }

    public function update(Request $request, string $id)
    {
        $model = $this->findScopedModel($request, $id);
        $user = $request->user();
        if ($user && $this->access()->branchId($user) !== null && $model->branch_id === null) {
            abort(403, 'Organization-wide payment methods can only be managed by organization administrators.');
        }

        $targetCode = $request->exists('method_code')
            ? (string) $request->input('method_code')
            : (string) $model->method_code;
        $targetBranchId = $request->exists('branch_id')
            ? $request->input('branch_id')
            : $model->branch_id;
        if (
            $this->referenceData->isSystemMethodCode($targetCode)
            && (
                $targetBranchId !== null
                || ($user && $this->access()->branchId($user) !== null)
            )
        ) {
            throw ValidationException::withMessages([
                'branch_id' => ['Built-in payment methods must remain available to the whole organization.'],
            ]);
        }

        if (
            $this->referenceData->isSystemMethodCode((string) $model->method_code)
            && $request->exists('method_code')
            && $this->referenceData->normalizeMethodCode((string) $request->input('method_code'))
                !== $this->referenceData->normalizeMethodCode((string) $model->method_code)
        ) {
            throw ValidationException::withMessages([
                'method_code' => ['System payment method codes cannot be renamed. Disable the method instead.'],
            ]);
        }

        $response = parent::update($request, $id);
        $fresh = $model->fresh() ?? $model;
        if (
            $this->referenceData->normalizeMethodCode((string) $fresh->method_code) === 'CASH'
            && $request->exists('is_active')
        ) {
            $enabled = filter_var($fresh->is_active, FILTER_VALIDATE_BOOLEAN);
            $this->referenceData->setCashRecordingEnabled((int) $fresh->organization_id, $enabled);
        }

        return $response;
    }

    public function destroy(Request $request, string $id)
    {
        $model = $this->findScopedModel($request, $id);
        if ($this->referenceData->isSystemMethodCode((string) $model->method_code)) {
            throw ValidationException::withMessages([
                'method_code' => ['System payment methods cannot be deleted. Disable the method if it should not appear at checkout.'],
            ]);
        }
        if ($request->user() && $this->access()->branchId($request->user()) !== null && $model->branch_id === null) {
            abort(403, 'Organization-wide payment methods can only be managed by organization administrators.');
        }

        return parent::destroy($request, $id);
    }

    private function branchContext(Request $request): ?int
    {
        $user = $request->user();
        $requested = $request->input('branch_id', $request->input('filter.branch_id'));
        $requestedBranchId = $requested === null || $requested === '' ? null : (int) $requested;

        if ($user) {
            $assignedBranchId = $this->access()->branchId($user);
            if ($assignedBranchId !== null) {
                if ($requestedBranchId !== null && $requestedBranchId !== $assignedBranchId) {
                    abort(403, 'You can only view payment methods for your assigned branch.');
                }

                return $assignedBranchId;
            }

            if ($requestedBranchId !== null) {
                $this->access()->assertBranchInOrganization($user, $requestedBranchId, $request);
            }
        }

        return $requestedBranchId;
    }
}
