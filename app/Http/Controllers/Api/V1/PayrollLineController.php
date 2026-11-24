<?php
namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\ScopesViaParentOrganization;
use App\Models\PayrollLine;
use Illuminate\Http\Request;

class PayrollLineController extends BaseResourceController
{
    use ScopesViaParentOrganization {
        baseQuery as parentScopedQuery;
    }

    protected function modelClass(): string
    {
        return PayrollLine::class;
    }

    protected function parentOrganizationScope(): array
    {
        return ['relation' => 'payrollRun', 'column' => 'organization_id'];
    }

    protected function baseQuery(Request $request)
    {
        $query = $this->parentScopedQuery($request)->with(['employee.bankAccounts']);
        $user = $request->user();
        if (! $user) {
            return $query;
        }

        $branchId = $this->access()->branchId($user);
        if ($branchId === null) {
            $raw = $request->input('filter.branch_id', $request->input('branch_id'));
            if ($raw === null || $raw === '') {
                return $query;
            }
            $branchId = (int) $raw;
            $this->access()->assertBranchInOrganization($user, $branchId, $request);
        }

        return $query->whereHas('employee', fn ($employee) => $employee->where('branch_id', $branchId));
    }

    public function show(Request $request, string $id)
    {
        return response()->json($this->findScopedModel($request, $id)->load('employee'));
    }
}
