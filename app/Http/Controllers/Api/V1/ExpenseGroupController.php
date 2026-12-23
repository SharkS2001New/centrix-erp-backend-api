<?php
namespace App\Http\Controllers\Api\V1;

use App\Models\ExpenseGroup;
use App\Services\Accounting\CasualPaymentExpenseCategoryService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ExpenseGroupController extends BaseResourceController
{
    protected function modelClass(): string
    {
        return ExpenseGroup::class;
    }

    public function index(Request $request)
    {
        $this->ensureCasualPaymentsCategory($request);

        return parent::index($request);
    }

    public function store(Request $request)
    {
        $name = trim((string) $request->input('group_name', ''));
        if ($this->isCasualPaymentsName($name)) {
            $organizationId = $this->organizationId($request);
            $group = app(CasualPaymentExpenseCategoryService::class)->ensure($organizationId);

            return response()->json($group, 201);
        }

        return parent::store($request);
    }

    public function update(Request $request, string $id)
    {
        $group = $this->findScopedModel($request, $id);
        $service = app(CasualPaymentExpenseCategoryService::class);
        if ($service->isLocked($group)) {
            throw ValidationException::withMessages([
                'group_name' => ['Casual payments is required for casual wage payouts and cannot be changed.'],
            ]);
        }

        $name = trim((string) $request->input('group_name', ''));
        if ($name !== '' && $this->isCasualPaymentsName($name)) {
            throw ValidationException::withMessages([
                'group_name' => ['Casual payments is reserved for casual wage payouts.'],
            ]);
        }

        return parent::update($request, $id);
    }

    public function destroy(Request $request, string $id)
    {
        $group = $this->findScopedModel($request, $id);
        if (app(CasualPaymentExpenseCategoryService::class)->isLocked($group)) {
            throw ValidationException::withMessages([
                'expense_group' => ['Casual payments is required for casual wage payouts and cannot be deleted.'],
            ]);
        }

        return parent::destroy($request, $id);
    }

    private function ensureCasualPaymentsCategory(Request $request): void
    {
        $organizationId = $this->organizationId($request);
        if ($organizationId > 0) {
            app(CasualPaymentExpenseCategoryService::class)->ensure($organizationId);
        }
    }

    private function organizationId(Request $request): int
    {
        $user = $request->user();
        if (! $user) {
            return 0;
        }

        return (int) ($this->access()->organizationId($user, $request) ?? 0);
    }

    private function isCasualPaymentsName(string $name): bool
    {
        return mb_strtolower($name) === mb_strtolower(CasualPaymentExpenseCategoryService::NAME);
    }
}
