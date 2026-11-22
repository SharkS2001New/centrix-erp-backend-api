<?php

namespace App\Services\Hospitality;

use App\Models\User;
use App\Services\Auth\UserAccessService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class HospitalityBranchScope
{
    public function __construct(protected UserAccessService $access) {}

    public function filterId(Request $request): ?int
    {
        $user = $request->user();
        if (! $user) {
            return null;
        }

        if (($branchId = $this->access->branchId($user)) !== null) {
            return $branchId;
        }
        if (($user->access_scope ?? 'org') === 'branch' && ! $user->is_admin) {
            abort(403, 'A branch must be assigned to this user.');
        }

        $raw = $request->input('filter.branch_id', $request->input('branch_id'));
        if ($raw === null || $raw === '') {
            return null;
        }

        $branchId = filter_var($raw, FILTER_VALIDATE_INT);
        if ($branchId === false || $branchId < 1) {
            throw ValidationException::withMessages([
                'branch_id' => ['The selected branch is invalid.'],
            ]);
        }
        $this->access->assertBranchInOrganization($user, $branchId, $request);

        return $branchId;
    }

    public function operationBranchId(Request $request, ?int $requestedBranchId = null): ?int
    {
        $user = $request->user();
        if (! $user) {
            return $requestedBranchId;
        }

        if ($requestedBranchId !== null) {
            $limitedBranchId = $this->access->branchId($user);
            if ($limitedBranchId !== null) {
                $this->access->assertBranchAccess($user, $requestedBranchId);

                return $limitedBranchId;
            }
            if (($user->access_scope ?? 'org') === 'branch' && ! $user->is_admin) {
                abort(403, 'A branch must be assigned to this user.');
            }
            $this->access->assertBranchInOrganization($user, $requestedBranchId, $request);

            return $requestedBranchId;
        }

        $filterId = $this->filterId($request);
        if ($filterId !== null) {
            return $filterId;
        }

        $userBranchId = $user->branch_id ? (int) $user->branch_id : null;
        if ($userBranchId !== null && $this->access->branchId($user) === null) {
            $this->access->assertBranchInOrganization($user, $userBranchId, $request);
        }

        return $userBranchId;
    }

    public function assertRecordBranch(Request $request, ?int $recordBranchId): void
    {
        $filterId = $this->filterId($request);
        if ($filterId !== null && $filterId !== $recordBranchId) {
            abort(404);
        }
    }
}
