<?php

namespace App\Http\Controllers\Api\V1\Operations;

use App\Http\Controllers\Controller;
use App\Models\ServiceLaborer;
use App\Services\Auth\UserAccessService;
use App\Services\Erp\ErpContext;
use Illuminate\Http\Request;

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

        $query = ServiceLaborer::query()
            ->where('organization_id', $organizationId)
            ->orderBy('full_name')
            ->orderBy('id');
        if (! ($data['include_inactive'] ?? false)) {
            $query->where('is_active', true);
        } elseif (array_key_exists('is_active', $data)) {
            $query->where('is_active', (bool) $data['is_active']);
        }
        $term = trim((string) ($data['q'] ?? ''));
        if ($term !== '') {
            $query->where('full_name', 'like', '%' . $term . '%');
        }

        return response()->json(['data' => $query->limit(200)->get()]);
    }

    public function store(Request $request)
    {
        $this->ensureEnabled($request);
        $data = $request->validate([
            'full_name' => ['required', 'string', 'max:150'],
            'phone' => ['nullable', 'string', 'max:50'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        $data['full_name'] = trim($data['full_name']);
        abort_if($data['full_name'] === '', 422, 'Enter the labourer name.');
        if (array_key_exists('phone', $data)) {
            $data['phone'] = trim((string) $data['phone']) ?: null;
        }
        $data['organization_id'] = (int) $this->access->organizationId($request->user(), $request);

        $laborer = ServiceLaborer::create($data);

        return response()->json(['data' => $laborer], 201);
    }

    public function update(Request $request, int $laborerId)
    {
        $this->ensureEnabled($request);
        $data = $request->validate([
            'full_name' => ['sometimes', 'required', 'string', 'max:150'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:50'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        if (array_key_exists('full_name', $data)) {
            $data['full_name'] = trim($data['full_name']);
            abort_if($data['full_name'] === '', 422, 'Enter the labourer name.');
        }
        if (array_key_exists('phone', $data)) {
            $data['phone'] = trim((string) $data['phone']) ?: null;
        }

        $laborer = $this->laborerForOrganization($request, $laborerId);
        $laborer->fill($data)->save();

        return response()->json(['data' => $laborer->refresh()]);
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

        return ServiceLaborer::query()
            ->where('organization_id', $organizationId)
            ->whereKey($laborerId)
            ->firstOrFail();
    }
}
