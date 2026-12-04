<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class BranchController extends BaseResourceController
{
    protected function modelClass(): string
    {
        return Branch::class;
    }

    protected function baseQuery(Request $request)
    {
        $query = parent::baseQuery($request);
        $user = $request->user();

        if ($user && ! $this->access()->isOrgWide($user)) {
            $query->whereKey($this->access()->branchId($user) ?? 0);
        }

        return $query;
    }

    public function destroy(Request $request, string $id, ?string $nestedId = null)
    {
        $branch = $this->findScopedModel($request, $id, $nestedId);
        $usersCount = User::query()->where('branch_id', $branch->id)->count();

        if ($usersCount > 0) {
            throw ValidationException::withMessages([
                'branch' => "Cannot delete this branch — {$usersCount} user(s) are still assigned. Reassign them first.",
            ]);
        }

        $branch->delete();

        return response()->json(null, 204);
    }
}
