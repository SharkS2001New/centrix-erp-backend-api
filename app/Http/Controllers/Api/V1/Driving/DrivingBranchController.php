<?php

namespace App\Http\Controllers\Api\V1\Driving;

use App\Http\Controllers\Api\V1\BranchController;
use App\Models\Branch;
use App\Models\Driving\DrivingStaff;
use App\Services\Auth\UserAccessService;
use App\Services\Driving\DrivingSchoolService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class DrivingBranchController extends BranchController
{
    public function __construct(
        protected DrivingSchoolService $driving,
        protected UserAccessService $access,
    ) {}

    public function store(Request $request)
    {
        if (! $this->access->isOrgWide($request->user())) {
            abort(403, 'Only an organisation-wide manager can add a branch.');
        }

        $this->mergeManagerSettings($request);

        return parent::store($request);
    }

    public function update(Request $request, string $id)
    {
        $branch = $this->findScopedModel($request, $id);
        $this->driving->assertBranchAccess($request->user(), (int) $branch->getKey());
        $this->mergeManagerSettings($request, $branch);

        return parent::update($request, $id);
    }

    public function destroy(Request $request, string $id, ?string $nestedId = null)
    {
        $branch = $this->findScopedModel($request, $id, $nestedId);
        $this->driving->assertBranchAccess($request->user(), (int) $branch->getKey());

        return parent::destroy($request, $id, $nestedId);
    }

    /**
     * Driving schools pick the branch manager from isolated driving staff, not
     * the HR employee table, so the reference is kept in branch settings.
     */
    protected function mergeManagerSettings(Request $request, ?Branch $branch = null): void
    {
        if (! array_key_exists('manager_staff_id', $request->all())) {
            return;
        }

        $raw = $request->input('manager_staff_id');
        $staff = null;
        if ($raw !== null && $raw !== '') {
            $organizationId = (int) $this->access->organizationId($request->user(), $request);
            $staff = DrivingStaff::query()
                ->where('organization_id', $organizationId)
                ->whereKey((int) $raw)
                ->first();
            if (! $staff) {
                throw ValidationException::withMessages([
                    'manager_staff_id' => ['Choose a staff member from this school.'],
                ]);
            }
        }

        $settings = $branch && is_array($branch->settings) ? $branch->settings : [];
        $settings['manager_staff_id'] = $staff?->id;
        $settings['manager_name'] = $staff?->full_name;

        $request->merge(['settings' => $settings]);
    }
}
