<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\LpoMst;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Services\Auth\UserAccessService;
use App\Services\Erp\ErpContext;
use App\Services\SupplierModuleService;
use Illuminate\Http\Request;

class SupplierPaymentController extends Controller
{
    public function __construct(
        protected SupplierModuleService $supplierModule,
        protected ErpContext $erp,
    ) {}

    public function index(Request $request)
    {
        $organizationId = (int) $request->user()->organization_id;

        return response()->json(
            $this->supplierModule->listPayments($request, $organizationId),
        );
    }

    public function update(Request $request, string $supplier_payment)
    {
        $user = $request->user();
        $payment = $this->findPayment($user, $supplier_payment);
        $this->assertPaymentBranchAccess($user, $payment);

        $updated = $this->supplierModule->updatePayment(
            $request,
            $payment,
            $user,
            $this->erp->gateForUser($user),
        );

        return response()->json($this->supplierModule->formatPayment($updated));
    }

    public function reconcile(Request $request, string $supplier_payment)
    {
        $user = $request->user();
        $payment = $this->findPayment($user, $supplier_payment);
        $this->assertPaymentBranchAccess($user, $payment);

        $reconciled = $this->supplierModule->reconcilePayment($request, $payment, $user);

        return response()->json($this->supplierModule->formatPayment($reconciled));
    }

    public function destroy(Request $request, string $supplier_payment)
    {
        $user = $request->user();
        $payment = $this->findPayment($user, $supplier_payment);
        $this->assertPaymentBranchAccess($user, $payment);

        $this->supplierModule->voidPayment(
            $payment,
            $user,
            $this->erp->gateForUser($user),
        );

        return response()->json(['ok' => true]);
    }

    protected function findPayment(User $user, string $id): SupplierPayment
    {
        return SupplierPayment::query()
            ->whereKey((int) $id)
            ->where('organization_id', (int) $user->organization_id)
            ->firstOrFail();
    }

    protected function assertPaymentBranchAccess(User $user, SupplierPayment $payment): void
    {
        $access = app(UserAccessService::class);
        $branchIds = array_filter([
            $payment->branch_id ? (int) $payment->branch_id : null,
            $payment->lpo_no
                ? LpoMst::query()
                    ->where('organization_id', $payment->organization_id)
                    ->where('lpo_no', $payment->lpo_no)
                    ->value('branch_id')
                : null,
        ]);
        $limitedBranch = $access->branchId($user);
        if ($limitedBranch !== null && ($branchIds === [] || collect($branchIds)->contains(
            fn ($branchId) => (int) $branchId !== $limitedBranch,
        ))) {
            abort(403, 'You do not have access to this supplier payment.');
        }

        foreach ($branchIds as $branchId) {
            $access->assertBranchAccess($user, (int) $branchId);
        }
    }
}
