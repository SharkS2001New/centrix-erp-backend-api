<?php

namespace App\Http\Controllers\Api\V1\Operations;

use App\Http\Controllers\Controller;
use App\Services\Auth\UserAccessService;
use App\Services\Erp\ErpContext;
use App\Services\Sales\ServiceCasualPayService;
use App\Services\Sales\ServicePaymentRuleService;
use Illuminate\Http\Request;

class ServicePaymentRuleController extends Controller
{
    public function __construct(
        private readonly ErpContext $erp,
        private readonly UserAccessService $access,
        private readonly ServicePaymentRuleService $rules,
        private readonly ServiceCasualPayService $casualPay,
    ) {}

    public function index(Request $request)
    {
        $this->ensureEnabled($request);
        $organizationId = (int) $this->access->organizationId($request->user(), $request);
        $this->casualPay->ensureDefaultLevels($organizationId);

        return response()->json([
            'data' => $this->rules->listForOrganization($organizationId, $request->user(), $request),
        ]);
    }

    public function store(Request $request)
    {
        $this->ensureEnabled($request);
        $organizationId = (int) $this->access->organizationId($request->user(), $request);
        $data = $request->validate([
            'product_code' => ['required', 'string', 'max:200'],
            'calc_type' => ['required', 'string', 'max:20'],
            'unit_label' => ['nullable', 'string', 'max:40'],
            'pay_now' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.level_id' => ['nullable', 'integer', 'min:1'],
            'lines.*.min_price' => ['nullable', 'numeric', 'min:0'],
            'lines.*.max_price' => ['nullable', 'numeric', 'min:0'],
            'lines.*.amount' => ['required', 'numeric', 'min:0'],
        ]);

        return response()->json([
            'data' => $this->rules->upsert($organizationId, $data, $request->user(), $request),
        ], 201);
    }

    public function destroy(Request $request, int $ruleId)
    {
        $this->ensureEnabled($request);
        $organizationId = (int) $this->access->organizationId($request->user(), $request);
        $this->rules->delete($organizationId, $ruleId);

        return response()->json(['ok' => true]);
    }

    public function quote(Request $request)
    {
        $this->ensureEnabled($request);
        $user = $request->user();
        $organizationId = (int) $this->access->organizationId($user, $request);
        $data = $request->validate([
            'product_code' => ['required', 'string', 'max:200'],
            'quantity' => ['sometimes', 'numeric', 'gt:0'],
            'unit_price' => ['required', 'numeric', 'min:0'],
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'service_casuals' => ['required', 'array', 'min:1'],
            'service_casuals.*.service_laborer_id' => ['required', 'integer', 'min:1'],
            'service_casuals.*.amount' => ['nullable', 'numeric', 'min:0.01'],
        ]);

        $product = $this->rules->findService($organizationId, $data['product_code'], $user, $request);

        $branchId = (int) ($data['branch_id'] ?? $user->branch_id ?? 0);
        $assignments = $this->casualPay->assignmentsFromInput($data);

        return response()->json([
            'data' => $this->rules->quote(
                $product,
                $organizationId,
                $branchId,
                (float) ($data['quantity'] ?? 1),
                (float) $data['unit_price'],
                $assignments,
            ),
        ]);
    }

    public function registerService(Request $request)
    {
        $this->ensureEnabled($request);
        $user = $request->user();
        $organizationId = (int) $this->access->organizationId($user, $request);
        $data = $request->validate([
            'product_name' => ['required', 'string', 'max:200'],
            'unit_price' => ['required', 'numeric', 'gt:0'],
            'subcategory_id' => ['nullable', 'integer', 'min:1'],
            'unit_id' => ['nullable', 'integer', 'min:1'],
            'vat_id' => ['nullable', 'integer', 'min:1'],
            'branch_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $product = $this->rules->registerService($user, $organizationId, $data);

        return response()->json([
            'data' => [
                'product_code' => (string) $product->product_code,
                'product_name' => (string) $product->product_name,
                'unit_price' => round((float) $product->unit_price, 2),
                'branch_id' => $product->branch_id !== null ? (int) $product->branch_id : null,
                'payment_rule' => null,
            ],
        ], 201);
    }

    private function ensureEnabled(Request $request): void
    {
        abort_unless(
            $this->erp->gateForUser($request->user())->serviceSalesEnabled(),
            403,
            'Services and Labour is not enabled for this organization.',
        );
    }
}
