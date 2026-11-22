<?php

namespace App\Services\Background;

use App\Services\Auth\UserAccessService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class BackgroundTaskBranchContext
{
    public function __construct(protected UserAccessService $access) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function apply(array $filters, Request $request): array
    {
        $user = $request->user();
        abort_unless($user, 403);

        if (($branchId = $this->access->branchId($user)) !== null) {
            $filters['branch_id'] = $branchId;

            return $filters;
        }

        if (($user->access_scope ?? 'org') === 'branch' && ! $user->is_admin) {
            abort(403, 'A branch must be assigned to this user.');
        }

        $rawBranchId = $filters['branch_id']
            ?? data_get($filters, 'filter.branch_id')
            ?? $filters['filter[branch_id]']
            ?? $request->input('filter.branch_id', $request->input('branch_id'));
        if ($rawBranchId === null || $rawBranchId === '') {
            return $filters;
        }

        $branchId = filter_var($rawBranchId, FILTER_VALIDATE_INT);
        if ($branchId === false || $branchId < 1) {
            throw ValidationException::withMessages([
                'branch_id' => ['The selected branch is invalid.'],
            ]);
        }
        $this->access->assertBranchInOrganization($user, $branchId, $request);
        $filters['branch_id'] = $branchId;

        return $filters;
    }
}
