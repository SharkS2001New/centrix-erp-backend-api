<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AttendanceMobileDevice;
use App\Services\Attendance\AttendanceMobileDeviceService;
use App\Services\Erp\ErpContext;
use App\Support\AttendanceSchema;
use Illuminate\Http\Request;
use InvalidArgumentException;

class AttendanceMobileDeviceController extends Controller
{
    public function __construct(
        protected ErpContext $erp,
        protected AttendanceMobileDeviceService $devices,
    ) {}

    public function index(Request $request)
    {
        $org = $this->erp->resolveOrganization($request);
        $perPage = min((int) $request->input('per_page', 50), 200);

        if (! AttendanceSchema::hasMobileDevices()) {
            return response()->json(new \Illuminate\Pagination\LengthAwarePaginator([], 0, $perPage));
        }

        $devicesQuery = AttendanceMobileDevice::query()
            ->with([
                'registeredByUser:id,full_name,username',
                'branch:id,branch_name,branch_code',
            ])
            ->where('organization_id', $org->id);

        if ($request->user()) {
            app(\App\Services\Auth\UserAccessService::class)
                ->applyBranchListFilter($devicesQuery, $request->user(), $request);
        }

        $devices = $devicesQuery
            ->orderByDesc('created_at')
            ->paginate($perPage);

        $devices->getCollection()->transform(function (AttendanceMobileDevice $device) {
            $device->setAttribute('secret_bound', $device->isSecretBound());
            $device->setAttribute('pairing_pending', $device->hasPendingPairing());

            return $device;
        });

        return response()->json($devices);
    }

    public function store(Request $request)
    {
        $org = $this->erp->resolveOrganization($request);
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $data = $request->validate([
            'device_identifier' => 'required|string|max:120',
            'branch_id' => 'required|integer',
            'device_label' => 'nullable|string|max:120',
            'platform' => 'nullable|string|max:32',
        ]);

        app(\App\Services\Auth\UserAccessService::class)
            ->assertBranchAccess($user, (int) $data['branch_id']);

        try {
            $registered = $this->devices->register(
                $org,
                $user,
                $data['device_identifier'],
                (int) $data['branch_id'],
                $data['device_label'] ?? null,
                $data['platform'] ?? null,
            );
        } catch (InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        $device = $registered['device'];
        $device->setAttribute('secret_bound', false);
        $device->setAttribute('pairing_pending', true);

        return response()->json([
            ...$device->toArray(),
            'pairing_code' => $registered['pairing_code'],
            'pairing_code_expires_at' => $registered['pairing_code_expires_at'],
        ], 201);
    }

    public function reissuePairing(Request $request, string $id)
    {
        $org = $this->erp->resolveOrganization($request);

        $deviceQuery = AttendanceMobileDevice::query()
            ->where('organization_id', $org->id);
        if ($request->user()) {
            app(\App\Services\Auth\UserAccessService::class)
                ->scopeBranchIfLimited($deviceQuery, $request->user());
        }
        $device = $deviceQuery->findOrFail((int) $id);

        $pairing = $this->devices->issuePairingCode($device);
        $device = $device->fresh([
            'registeredByUser:id,full_name,username',
            'branch:id,branch_name,branch_code',
        ]);
        $device->setAttribute('secret_bound', false);
        $device->setAttribute('pairing_pending', true);

        return response()->json([
            ...$device->toArray(),
            'pairing_code' => $pairing['pairing_code'],
            'pairing_code_expires_at' => $pairing['pairing_code_expires_at'],
        ]);
    }

    public function update(Request $request, string $id)
    {
        $org = $this->erp->resolveOrganization($request);

        $deviceQuery = AttendanceMobileDevice::query()
            ->where('organization_id', $org->id);
        if ($request->user()) {
            app(\App\Services\Auth\UserAccessService::class)
                ->scopeBranchIfLimited($deviceQuery, $request->user());
        }
        $device = $deviceQuery->findOrFail((int) $id);

        $data = $request->validate([
            'device_label' => 'nullable|string|max:120',
            'branch_id' => 'sometimes|integer',
            'is_active' => 'sometimes|boolean',
        ]);

        if (isset($data['branch_id'])) {
            $this->devices->validateBranch($org, (int) $data['branch_id']);
            if ($request->user()) {
                app(\App\Services\Auth\UserAccessService::class)
                    ->assertBranchAccess($request->user(), (int) $data['branch_id']);
            }
        }

        $device->fill($data);
        $device->save();

        $fresh = $device->fresh([
            'registeredByUser:id,full_name,username',
            'branch:id,branch_name,branch_code',
        ]);
        $fresh->setAttribute('secret_bound', $fresh->isSecretBound());
        $fresh->setAttribute('pairing_pending', $fresh->hasPendingPairing());

        return response()->json($fresh);
    }

    public function destroy(Request $request, string $id)
    {
        $org = $this->erp->resolveOrganization($request);

        $deviceQuery = AttendanceMobileDevice::query()
            ->where('organization_id', $org->id);
        if ($request->user()) {
            app(\App\Services\Auth\UserAccessService::class)
                ->scopeBranchIfLimited($deviceQuery, $request->user());
        }
        $device = $deviceQuery->findOrFail((int) $id);

        $device->delete();

        return response()->json(['message' => 'Attendance phone removed.']);
    }
}
