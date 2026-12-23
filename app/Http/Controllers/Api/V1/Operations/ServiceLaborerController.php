<?php

namespace App\Http\Controllers\Api\V1\Operations;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\ServiceLaborer;
use App\Services\Auth\UserAccessService;
use App\Services\Erp\ErpContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ServiceLaborerController extends Controller
{
    public function __construct(
        private readonly ErpContext $erp,
        private readonly UserAccessService $access,
    ) {
    }

    public function index(Request $request)
    {
        $this->ensureEnabled($request);
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'is_active' => ['nullable', 'boolean'],
            'include_inactive' => ['nullable', 'boolean'],
        ]);
        $organizationId = (int) $this->access->organizationId($request->user(), $request);
        $branchId = isset($data['branch_id'])
            ? (int) $data['branch_id']
            : $this->access->branchId($request->user());
        if ($branchId !== null) {
            $this->assertBranchInOrganization($request, $branchId);
        } elseif (! $this->access->isOrgWide($request->user())) {
            abort(403, 'A branch assignment is required to view service labourers.');
        }

        $query = ServiceLaborer::query()
            ->where('organization_id', $organizationId)
            ->with(['branches' => function ($query) use ($organizationId, $branchId): void {
                $query->select('branches.id', 'branches.branch_name')
                    ->where('branches.organization_id', $organizationId);
                if ($branchId !== null) {
                    $query->where('branches.id', $branchId);
                }
            }])
            ->orderBy('full_name')
            ->orderBy('id');
        if ($branchId !== null) {
            $query->where(function ($query) use ($branchId): void {
                $query->where('is_org_wide', true)
                    ->orWhereHas('branches', fn ($query) => $query->where('branches.id', $branchId));
            });
        }
        if (! ($data['include_inactive'] ?? false)) {
            $query->where('is_active', true);
        } elseif (array_key_exists('is_active', $data)) {
            $query->where('is_active', (bool) $data['is_active']);
        }
        $term = trim((string) ($data['q'] ?? ''));
        if ($term !== '') {
            $query->where(function ($query) use ($term): void {
                $query->where('full_name', 'like', '%' . $term . '%')
                    ->orWhere('phone', 'like', '%' . $term . '%')
                    ->orWhere('id_number', 'like', '%' . $term . '%');
            });
        }

        return response()->json([
            'data' => $query->limit(200)->get()
                ->map(fn (ServiceLaborer $laborer) => $this->present($laborer))
                ->values(),
        ]);
    }

    public function store(Request $request)
    {
        $this->ensureEnabled($request);
        $data = $request->validate([
            'full_name' => ['required', 'string', 'max:150'],
            'phone' => ['nullable', 'string', 'max:50'],
            'id_number' => ['nullable', 'string', 'max:50'],
            'level_id' => ['nullable', 'integer', 'min:1'],
            'is_active' => ['sometimes', 'boolean'],
            'is_org_wide' => ['sometimes', 'boolean'],
            'branch_ids' => ['sometimes', 'array', 'max:100'],
            'branch_ids.*' => ['required', 'integer', 'distinct', 'min:1'],
        ]);
        $isOrgWide = array_key_exists('is_org_wide', $data)
            ? (bool) $data['is_org_wide']
            : (! array_key_exists('branch_ids', $data) && $this->access->isOrgWide($request->user()));
        $this->assertCanChangeOrgWide($request, $isOrgWide);
        $branchIds = $isOrgWide
            ? []
            : $this->resolveBranchIds(
                $request,
                array_key_exists('branch_ids', $data) ? $data['branch_ids'] : null,
            );
        unset($data['branch_ids']);
        $data['is_org_wide'] = $isOrgWide;
        $data['full_name'] = trim($data['full_name']);
        abort_if($data['full_name'] === '', 422, 'Enter the labourer name.');
        if (array_key_exists('phone', $data)) {
            $data['phone'] = trim((string) $data['phone']) ?: null;
        }
        if (array_key_exists('id_number', $data)) {
            $data['id_number'] = trim((string) $data['id_number']) ?: null;
        }
        $data['organization_id'] = (int) $this->access->organizationId($request->user(), $request);
        $this->assertLevel($data['organization_id'], $data['level_id'] ?? null);

        $laborer = DB::transaction(function () use ($request, $data, $branchIds): ServiceLaborer {
            $laborer = ServiceLaborer::create($data);
            $this->syncBranches($request, $laborer, $branchIds);

            return $this->loadVisibleBranches($request, $laborer);
        });

        return response()->json(['data' => $this->present($laborer)], 201);
    }

    public function update(Request $request, int $laborerId)
    {
        $this->ensureEnabled($request);
        $data = $request->validate([
            'full_name' => ['sometimes', 'required', 'string', 'max:150'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:50'],
            'id_number' => ['sometimes', 'nullable', 'string', 'max:50'],
            'level_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'is_active' => ['sometimes', 'boolean'],
            'is_org_wide' => ['sometimes', 'boolean'],
            'branch_ids' => ['sometimes', 'array', 'max:100'],
            'branch_ids.*' => ['required', 'integer', 'distinct', 'min:1'],
        ]);
        $branchIds = array_key_exists('branch_ids', $data)
            ? $this->resolveBranchIds($request, $data['branch_ids'])
            : null;
        unset($data['branch_ids']);
        if (array_key_exists('full_name', $data)) {
            $data['full_name'] = trim($data['full_name']);
            abort_if($data['full_name'] === '', 422, 'Enter the labourer name.');
        }
        if (array_key_exists('phone', $data)) {
            $data['phone'] = trim((string) $data['phone']) ?: null;
        }
        if (array_key_exists('id_number', $data)) {
            $data['id_number'] = trim((string) $data['id_number']) ?: null;
        }

        $laborer = $this->laborerForOrganization($request, $laborerId);
        if (array_key_exists('level_id', $data)) {
            $this->assertLevel((int) $laborer->organization_id, $data['level_id']);
        }
        $currentIsOrgWide = (bool) $laborer->is_org_wide;
        $isOrgWide = array_key_exists('is_org_wide', $data)
            ? (bool) $data['is_org_wide']
            : $currentIsOrgWide;
        if (
            array_key_exists('is_org_wide', $data)
            && $isOrgWide !== $currentIsOrgWide
        ) {
            abort_if(
                ! $this->access->isOrgWide($request->user()),
                403,
                'Only organization-wide users can change a labourer branch scope.',
            );
        }
        $branchIds = null;
        if ($isOrgWide && array_key_exists('branch_ids', $data)) {
            $branchIds = [];
        } elseif (! $isOrgWide && array_key_exists('branch_ids', $data)) {
            $branchIds = $this->resolveBranchIds($request, $data['branch_ids']);
        } elseif ($currentIsOrgWide && ! $isOrgWide) {
            $branchIds = $this->resolveBranchIds($request, null);
        }
        unset($data['branch_ids']);
        if (array_key_exists('is_org_wide', $data)) {
            $data['is_org_wide'] = $isOrgWide;
        }

        $laborer = DB::transaction(function () use ($request, $laborer, $data, $branchIds): ServiceLaborer {
            $laborer->fill($data)->save();
            if ($branchIds !== null) {
                $this->syncBranches($request, $laborer, $branchIds);
            }

            return $this->loadVisibleBranches($request, $laborer->refresh());
        });

        return response()->json(['data' => $this->present($laborer)]);
    }

    public function destroy(Request $request, int $laborerId)
    {
        $this->ensureEnabled($request);
        $laborer = $this->laborerForOrganization($request, $laborerId);
        $laborer->forceFill(['is_active' => false])->save();

        return response()->json(['data' => $laborer->refresh()]);
    }

    private function ensureEnabled(Request $request): void
    {
        abort_unless(
            $this->erp->gateForUser($request->user())->serviceSalesEnabled(),
            403,
            'Services and labourer sales are not enabled for this organization.',
        );
    }

    private function laborerForOrganization(Request $request, int $laborerId): ServiceLaborer
    {
        $organizationId = (int) $this->access->organizationId($request->user(), $request);
        $branchId = $this->access->branchId($request->user());

        $query = ServiceLaborer::query()
            ->where('organization_id', $organizationId)
            ->whereKey($laborerId);
        if ($branchId !== null) {
            $query->where(function ($query) use ($branchId): void {
                $query->where('is_org_wide', true)
                    ->orWhereHas('branches', fn ($query) => $query->where('branches.id', $branchId));
            });
        } elseif (! $this->access->isOrgWide($request->user())) {
            abort(403, 'A branch assignment is required to manage service labourers.');
        }

        return $query->firstOrFail();
    }

    private function assertCanChangeOrgWide(Request $request, bool $isOrgWide): void
    {
        abort_if(
            $isOrgWide && ! $this->access->isOrgWide($request->user()),
            403,
            'Only organization-wide users can assign labourers across all branches.',
        );
    }

    /**
     * @param  list<int>|null  $branchIds
     * @return list<int>
     */
    private function resolveBranchIds(Request $request, ?array $branchIds): array
    {
        $organizationId = (int) $this->access->organizationId($request->user(), $request);
        if ($branchIds === null) {
            $limitedBranchId = $this->access->branchId($request->user());
            $branchIds = $limitedBranchId === null
                ? Branch::query()
                    ->where('organization_id', $organizationId)
                    ->where('is_active', true)
                    ->pluck('id')
                    ->map(fn ($id) => (int) $id)
                    ->all()
                : [$limitedBranchId];
        }

        $branchIds = array_values(array_unique(array_map('intval', $branchIds)));
        foreach ($branchIds as $branchId) {
            $this->access->assertBranchAccess(
                $request->user(),
                $branchId,
                'You can only assign labourers to branches you can access.',
            );
        }

        $validIds = Branch::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->whereIn('id', $branchIds)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
        if (count($validIds) !== count($branchIds) || $validIds === []) {
            throw ValidationException::withMessages([
                'branch_ids' => ['Select at least one active branch in your organization.'],
            ]);
        }

        return $validIds;
    }

    /** @param  list<int>  $branchIds */
    private function syncBranches(Request $request, ServiceLaborer $laborer, array $branchIds): void
    {
        $organizationId = (int) $this->access->organizationId($request->user(), $request);
        $limitedBranchId = $this->access->branchId($request->user());
        if ($limitedBranchId === null) {
            $laborer->branches()->syncWithPivotValues(
                $branchIds,
                ['organization_id' => $organizationId],
            );

            return;
        }

        DB::table('service_laborer_branches')
            ->where('organization_id', $organizationId)
            ->where('service_laborer_id', $laborer->id)
            ->where('branch_id', $limitedBranchId)
            ->delete();
        DB::table('service_laborer_branches')->insertOrIgnore(
            array_map(
                fn (int $branchId) => [
                    'service_laborer_id' => $laborer->id,
                    'organization_id' => $organizationId,
                    'branch_id' => $branchId,
                ],
                $branchIds,
            ),
        );
    }

    private function loadVisibleBranches(Request $request, ServiceLaborer $laborer): ServiceLaborer
    {
        $organizationId = (int) $this->access->organizationId($request->user(), $request);
        $branchId = $this->access->branchId($request->user());

        return $laborer->load(['branches' => function ($query) use ($organizationId, $branchId): void {
            $query->select('branches.id', 'branches.branch_name')
                ->where('branches.organization_id', $organizationId);
            if ($branchId !== null) {
                $query->where('branches.id', $branchId);
            }
        }]);
    }

    /** @return array<string, mixed> */
    private function present(ServiceLaborer $laborer): array
    {
        $data = $laborer->toArray();
        $data['id_number'] = $laborer->id_number;
        $data['level_id'] = $laborer->level_id !== null ? (int) $laborer->level_id : null;
        $data['level_name'] = null;
        if ($laborer->level_id) {
            $data['level_name'] = \App\Models\ServiceLaborerLevel::query()
                ->where('organization_id', $laborer->organization_id)
                ->whereKey($laborer->level_id)
                ->value('name');
        }
        $data['branch_ids'] = $laborer->branches
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        return $data;
    }

    private function assertLevel(int $organizationId, mixed $levelId): void
    {
        if ($levelId === null || $levelId === '') {
            return;
        }
        app(\App\Services\Sales\ServiceCasualPayService::class)->ensureDefaultLevels($organizationId);
        $exists = \App\Models\ServiceLaborerLevel::query()
            ->where('organization_id', $organizationId)
            ->whereKey((int) $levelId)
            ->where('is_active', true)
            ->exists();
        abort_unless($exists, 422, 'Choose an active casual level.');
    }

    private function assertBranchInOrganization(Request $request, int $branchId): void
    {
        $organizationId = (int) $this->access->organizationId($request->user(), $request);
        $branch = Branch::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->find($branchId);
        abort_if($branch === null, 404, 'Branch not found.');
        $this->access->assertBranchAccess(
            $request->user(),
            $branchId,
            'You cannot view labourers at this branch.',
        );
    }
}
