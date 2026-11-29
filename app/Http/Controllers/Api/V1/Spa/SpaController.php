<?php

namespace App\Http\Controllers\Api\V1\Spa;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\Spa\SpaAppointment;
use App\Models\Spa\SpaQueueEntry;
use App\Models\Spa\SpaResource;
use App\Models\Spa\SpaService;
use App\Services\Auth\UserAccessService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SpaController extends Controller
{
    public function __construct(protected UserAccessService $access) {}

    public function serviceList(Request $request)
    {
        $query = $this->scoped(SpaService::query(), $request);
        if ($request->filled('active')) {
            $query->where('active', filter_var($request->input('active'), FILTER_VALIDATE_BOOLEAN));
        }
        if ($request->filled('category')) {
            $query->where('category', (string) $request->input('category'));
        }

        return response()->json($query->with('branch:id,branch_name')
            ->orderBy('name')
            ->paginate($this->perPage($request))
            ->through(fn (SpaService $row) => $this->presentService($row)));
    }

    public function serviceStore(Request $request)
    {
        $this->normalizeServiceStaffInput($request);
        $data = $request->validate([
            'branch_id' => ['nullable', 'integer'],
            'name' => ['required', 'string', 'max:150'],
            'category' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:2000'],
            'price' => ['nullable', 'numeric', 'min:0'],
            'duration_minutes' => ['required', 'integer', 'min:5', 'max:1440'],
            'active' => ['nullable', 'boolean'],
            'commission_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'combo' => ['nullable', 'boolean'],
            'staff_ids' => ['nullable', 'array'],
            'staff_ids.*' => ['integer', 'distinct'],
            'image_url' => ['nullable', 'url', 'max:2048'],
            'photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'clear_image' => ['sometimes', 'boolean'],
        ]);
        $branchId = $this->requireBranchId($request, $data['branch_id'] ?? null);
        $orgId = $this->access->organizationId($request->user(), $request);
        $data['staff_ids'] = $this->validatedServiceStaffIds($data['staff_ids'] ?? [], $orgId, $branchId);
        $exists = SpaService::query()
            ->where('organization_id', $orgId)
            ->where('branch_id', $branchId)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($data['name'])])
            ->exists();
        if ($exists) {
            throw ValidationException::withMessages(['name' => 'A service with this name already exists at this branch.']);
        }

        if ($request->hasFile('photo')) {
            $data['image_url'] = Storage::disk('public')->url($request->file('photo')->storePublicly('spa/services', 'public'));
        }

        $row = SpaService::create([
            'organization_id' => $orgId,
            'branch_id' => $branchId,
            'name' => trim($data['name']),
            'category' => trim($data['category'] ?? 'General'),
            'description' => $data['description'] ?? null,
            'price' => round((float) ($data['price'] ?? 0), 2),
            'duration_minutes' => (int) $data['duration_minutes'],
            'active' => filter_var($data['active'] ?? true, FILTER_VALIDATE_BOOLEAN),
            'commission_percent' => round((float) ($data['commission_percent'] ?? 0), 2),
            'combo' => filter_var($data['combo'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'staff_ids' => $data['staff_ids'],
            'image_url' => $data['image_url'] ?? null,
        ]);

        return response()->json(['data' => $this->presentService($row)], 201);
    }

    public function serviceUpdate(Request $request, SpaService $service)
    {
        $this->owns($request, $service->organization_id, $service->branch_id);
        $this->normalizeServiceStaffInput($request);
        $data = $request->validate([
            'branch_id' => ['sometimes', 'integer'],
            'name' => ['sometimes', 'string', 'max:150'],
            'category' => ['sometimes', 'nullable', 'string', 'max:100'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'price' => ['sometimes', 'numeric', 'min:0'],
            'duration_minutes' => ['sometimes', 'integer', 'min:5', 'max:1440'],
            'active' => ['sometimes', 'boolean'],
            'commission_percent' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            'combo' => ['sometimes', 'boolean'],
            'staff_ids' => ['sometimes', 'nullable', 'array'],
            'staff_ids.*' => ['integer', 'distinct'],
            'image_url' => ['sometimes', 'nullable', 'url', 'max:2048'],
            'photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'clear_image' => ['sometimes', 'boolean'],
        ]);
        if (array_key_exists('branch_id', $data)) {
            $data['branch_id'] = $this->requireBranchId($request, (int) $data['branch_id']);
        }
        $branchId = (int) ($data['branch_id'] ?? $service->branch_id);
        if (array_key_exists('staff_ids', $data)) {
            $data['staff_ids'] = $this->validatedServiceStaffIds($data['staff_ids'] ?? [], (int) $service->organization_id, $branchId);
        }
        if (array_key_exists('name', $data)) {
            $exists = SpaService::query()
                ->where('id', '!=', $service->id)
                ->where('organization_id', $service->organization_id)
                ->where('branch_id', $branchId)
                ->whereRaw('LOWER(name) = ?', [mb_strtolower($data['name'])])
                ->exists();
            if ($exists) {
                throw ValidationException::withMessages(['name' => 'A service with this name already exists at this branch.']);
            }
            $data['name'] = trim($data['name']);
        }
        if ($request->hasFile('photo')) {
            $data['image_url'] = Storage::disk('public')->url($request->file('photo')->storePublicly('spa/services', 'public'));
        } elseif (filter_var($data['clear_image'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $data['image_url'] = null;
        }
        unset($data['photo'], $data['clear_image']);
        $service->update($data);

        return response()->json(['data' => $this->presentService($service->fresh())]);
    }

    public function resourceList(Request $request)
    {
        $query = $this->scoped(SpaResource::query(), $request);
        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }

        return response()->json($query->with('branch:id,branch_name')
            ->orderBy('name')
            ->paginate($this->perPage($request))
            ->through(fn (SpaResource $row) => $this->presentResource($row)));
    }

    public function resourceStore(Request $request)
    {
        $data = $request->validate([
            'branch_id' => ['nullable', 'integer'],
            'name' => ['required', 'string', 'max:150'],
            'type' => ['required', Rule::in(['chair', 'station', 'room'])],
            'description' => ['nullable', 'string', 'max:2000'],
            'status' => ['nullable', Rule::in(['active', 'maintenance', 'inactive'])],
        ]);
        $branchId = $this->requireBranchId($request, $data['branch_id'] ?? null);
        $orgId = $this->access->organizationId($request->user(), $request);
        $exists = SpaResource::query()->where('organization_id', $orgId)->where('branch_id', $branchId)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($data['name'])])->exists();
        if ($exists) {
            throw ValidationException::withMessages(['name' => 'A resource with this name already exists at this branch.']);
        }

        $row = SpaResource::create([
            'organization_id' => $orgId,
            'branch_id' => $branchId,
            'name' => trim($data['name']),
            'type' => $data['type'],
            'description' => $data['description'] ?? null,
            'status' => $data['status'] ?? 'active',
        ]);

        return response()->json(['data' => $this->presentResource($row)], 201);
    }

    public function resourceUpdate(Request $request, SpaResource $resource)
    {
        $this->owns($request, $resource->organization_id, $resource->branch_id);
        $data = $request->validate([
            'branch_id' => ['sometimes', 'integer'],
            'name' => ['sometimes', 'string', 'max:150'],
            'type' => ['sometimes', Rule::in(['chair', 'station', 'room'])],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'status' => ['sometimes', Rule::in(['active', 'maintenance', 'inactive'])],
        ]);
        if (array_key_exists('branch_id', $data)) {
            $data['branch_id'] = $this->requireBranchId($request, (int) $data['branch_id']);
        }
        $branchId = (int) ($data['branch_id'] ?? $resource->branch_id);
        if (array_key_exists('name', $data)) {
            $exists = SpaResource::query()
                ->where('id', '!=', $resource->id)
                ->where('organization_id', $resource->organization_id)
                ->where('branch_id', $branchId)
                ->whereRaw('LOWER(name) = ?', [mb_strtolower($data['name'])])
                ->exists();
            if ($exists) {
                throw ValidationException::withMessages(['name' => 'A resource with this name already exists at this branch.']);
            }
            $data['name'] = trim($data['name']);
        }
        $data['branch_id'] = $branchId;
        $resource->update($data);

        return response()->json(['data' => $this->presentResource($resource->fresh())]);
    }

    public function resourceDeactivate(Request $request, SpaResource $resource)
    {
        $this->owns($request, $resource->organization_id, $resource->branch_id);
        $resource->update(['status' => 'inactive']);

        return response()->json(['data' => $this->presentResource($resource->fresh())]);
    }

    public function staffList(Request $request)
    {
        $branchId = $this->requireBranchId(
            $request,
            $request->filled('branch_id') ? (int) $request->input('branch_id') : null,
        );
        $orgId = $this->access->organizationId($request->user(), $request);
        $rows = Employee::query()
            ->where('organization_id', $orgId)
            ->where('is_active', true)
            ->where(function (Builder $query) use ($branchId) {
                $query->where('branch_id', $branchId)->orWhereNull('branch_id');
            })
            ->orderBy('full_name')
            ->get(['id', 'full_name']);

        return response()->json([
            'data' => $rows->map(fn (Employee $employee) => [
                'id' => $employee->id,
                'full_name' => $employee->full_name,
            ])->values(),
        ]);
    }

    public function appointmentList(Request $request)
    {
        $query = $this->scoped(SpaAppointment::query(), $request)
            ->with(['service:id,name,duration_minutes', 'resource:id,name', 'staff:id,full_name']);
        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }
        if ($request->filled('from')) {
            $query->where('starts_at', '>=', Carbon::parse((string) $request->input('from')));
        }
        if ($request->filled('to')) {
            $query->where('starts_at', '<=', Carbon::parse((string) $request->input('to')));
        }

        return response()->json($query->orderBy('starts_at')
            ->paginate($this->perPage($request))
            ->through(fn (SpaAppointment $row) => $this->presentAppointment($row)));
    }

    public function appointmentStore(Request $request)
    {
        $data = $request->validate([
            'branch_id' => ['nullable', 'integer'],
            'customer_name' => ['required', 'string', 'max:150'],
            'customer_phone' => ['nullable', 'string', 'max:40'],
            'service_id' => ['required', 'integer'],
            'resource_id' => ['nullable', 'integer'],
            'staff_id' => ['nullable', 'integer'],
            'starts_at' => ['required', 'date'],
            'status' => ['nullable', Rule::in(['scheduled', 'checked_in', 'in_progress', 'completed', 'cancelled', 'no_show'])],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $branchId = $this->requireBranchId($request, $data['branch_id'] ?? null);
        $orgId = $this->access->organizationId($request->user(), $request);
        $row = DB::transaction(function () use ($request, $orgId, $branchId, $data) {
            $service = SpaService::query()->where('organization_id', $orgId)
                ->where('branch_id', $branchId)->whereKey($data['service_id'])->where('active', true)->first();
            abort_unless($service, 422, 'The selected service is unavailable at this branch.');
            [$resource, $staff] = $this->appointmentAssignments($request, $orgId, $branchId, $data);
            $this->assertServiceStaffAssignment($service, $staff);
            $this->lockAppointmentCapacity($orgId, $branchId, $resource?->id, $staff?->id);
            $startsAt = Carbon::parse($data['starts_at']);
            $endsAt = $startsAt->copy()->addMinutes((int) $service->duration_minutes);
            $status = $data['status'] ?? 'scheduled';
            $this->assertAppointmentConflict($orgId, $branchId, $resource?->id, $staff?->id, $startsAt, $endsAt, null, $status);

            return SpaAppointment::create([
                'organization_id' => $orgId,
                'branch_id' => $branchId,
                'service_id' => $service->id,
                'resource_id' => $resource?->id,
                'staff_id' => $staff?->id,
                'customer_name' => trim($data['customer_name']),
                'customer_phone' => $data['customer_phone'] ?? null,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'status' => $status,
                'notes' => $data['notes'] ?? null,
            ]);
        });

        return response()->json(['data' => $this->presentAppointment($row->load(['service', 'resource', 'staff']))], 201);
    }

    public function appointmentUpdate(Request $request, SpaAppointment $appointment)
    {
        $data = $request->validate([
            'branch_id' => ['sometimes', 'integer'],
            'customer_name' => ['sometimes', 'string', 'max:150'],
            'customer_phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'service_id' => ['sometimes', 'integer'],
            'resource_id' => ['sometimes', 'nullable', 'integer'],
            'staff_id' => ['sometimes', 'nullable', 'integer'],
            'starts_at' => ['sometimes', 'date'],
            'status' => ['sometimes', Rule::in(['scheduled', 'checked_in', 'in_progress', 'completed', 'cancelled', 'no_show'])],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);
        $updated = DB::transaction(function () use ($request, $appointment, $data) {
            $appointment = SpaAppointment::query()->whereKey($appointment->id)->lockForUpdate()->firstOrFail();
            $this->owns($request, $appointment->organization_id, $appointment->branch_id);
            $branchId = array_key_exists('branch_id', $data)
                ? $this->requireBranchId($request, (int) $data['branch_id'])
                : (int) $appointment->branch_id;
            $orgId = (int) $appointment->organization_id;
            $service = array_key_exists('service_id', $data)
                ? SpaService::query()->where('organization_id', $orgId)->where('branch_id', $branchId)->whereKey($data['service_id'])->where('active', true)->first()
                : $appointment->service;
            abort_unless($service, 422, 'The selected service is unavailable at this branch.');
            [$resource, $staff] = $this->appointmentAssignments(
                $request,
                $orgId,
                $branchId,
                [
                    'resource_id' => array_key_exists('resource_id', $data) ? $data['resource_id'] : $appointment->resource_id,
                    'staff_id' => array_key_exists('staff_id', $data) ? $data['staff_id'] : $appointment->staff_id,
                ],
            );
            $this->assertServiceStaffAssignment($service, $staff);
            $this->lockAppointmentCapacity($orgId, $branchId, $resource?->id, $staff?->id);
            $startsAt = array_key_exists('starts_at', $data) ? Carbon::parse($data['starts_at']) : $appointment->starts_at;
            $endsAt = $startsAt->copy()->addMinutes((int) $service->duration_minutes);
            $status = $data['status'] ?? $appointment->status;
            $this->assertAppointmentConflict($orgId, $branchId, $resource?->id, $staff?->id, $startsAt, $endsAt, $appointment->id, $status);

            $updates = $data;
            unset($updates['branch_id']);
            $updates['branch_id'] = $branchId;
            $updates['service_id'] = $service->id;
            $updates['resource_id'] = $resource?->id;
            $updates['staff_id'] = $staff?->id;
            $updates['starts_at'] = $startsAt;
            $updates['ends_at'] = $endsAt;
            if (array_key_exists('customer_name', $updates)) {
                $updates['customer_name'] = trim($updates['customer_name']);
            }
            $appointment->update($updates);

            return $appointment->fresh(['service', 'resource', 'staff']);
        });

        return response()->json(['data' => $this->presentAppointment($updated)]);
    }

    public function appointmentStatus(Request $request, SpaAppointment $appointment)
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['scheduled', 'checked_in', 'in_progress', 'completed', 'cancelled', 'no_show'])],
        ]);
        $updated = DB::transaction(function () use ($request, $appointment, $data) {
            $appointment = SpaAppointment::query()->whereKey($appointment->id)->lockForUpdate()->firstOrFail();
            $this->owns($request, $appointment->organization_id, $appointment->branch_id);
            $resourceId = $appointment->resource_id ? (int) $appointment->resource_id : null;
            $staffId = $appointment->staff_id ? (int) $appointment->staff_id : null;
            $this->lockAppointmentCapacity((int) $appointment->organization_id, (int) $appointment->branch_id, $resourceId, $staffId);
            $this->assertAppointmentConflict(
                (int) $appointment->organization_id,
                (int) $appointment->branch_id,
                $resourceId,
                $staffId,
                $appointment->starts_at,
                $appointment->ends_at,
                (int) $appointment->id,
                $data['status'],
            );
            $appointment->update(['status' => $data['status']]);

            return $appointment->fresh(['service', 'resource', 'staff']);
        });

        return response()->json(['data' => $this->presentAppointment($updated)]);
    }

    public function queueList(Request $request)
    {
        $query = $this->scoped(SpaQueueEntry::query(), $request)
            ->with(['service:id,name', 'resource:id,name', 'staff:id,full_name']);
        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }

        return response()->json($query->orderBy('arrived_at')->orderBy('id')
            ->paginate($this->perPage($request))
            ->through(fn (SpaQueueEntry $row) => $this->presentQueueEntry($row)));
    }

    public function queueStore(Request $request)
    {
        $data = $request->validate([
            'branch_id' => ['nullable', 'integer'],
            'customer_name' => ['required', 'string', 'max:150'],
            'customer_phone' => ['nullable', 'string', 'max:40'],
            'appointment_id' => ['nullable', 'integer'],
            'service_id' => ['nullable', 'integer'],
            'resource_id' => ['nullable', 'integer'],
            'staff_id' => ['nullable', 'integer'],
            'arrived_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $branchId = $this->requireBranchId($request, $data['branch_id'] ?? null);
        $orgId = $this->access->organizationId($request->user(), $request);
        $row = DB::transaction(function () use ($request, $orgId, $branchId, $data) {
            Branch::query()->where('organization_id', $orgId)
                ->whereKey($branchId)->lockForUpdate()->firstOrFail();
            [$service, $resource, $staff] = $this->queueAssignments($request, $orgId, $branchId, $data);
            $this->assertServiceStaffAssignment($service, $staff);
            $count = SpaQueueEntry::query()->where('organization_id', $orgId)->where('branch_id', $branchId)->count();
            $queueNumber = 'W'.str_pad((string) ($count + 1), 3, '0', STR_PAD_LEFT);
            while (SpaQueueEntry::query()->where('organization_id', $orgId)->where('branch_id', $branchId)->where('queue_number', $queueNumber)->exists()) {
                $count++;
                $queueNumber = 'W'.str_pad((string) ($count + 1), 3, '0', STR_PAD_LEFT);
            }

            return SpaQueueEntry::create([
                'organization_id' => $orgId,
                'branch_id' => $branchId,
                'appointment_id' => $data['appointment_id'] ?? null,
                'service_id' => $service?->id,
                'resource_id' => $resource?->id,
                'staff_id' => $staff?->id,
                'queue_number' => $queueNumber,
                'customer_name' => trim($data['customer_name']),
                'customer_phone' => $data['customer_phone'] ?? null,
                'arrived_at' => isset($data['arrived_at']) ? Carbon::parse($data['arrived_at']) : now(),
                'status' => 'waiting',
                'notes' => $data['notes'] ?? null,
            ]);
        });

        return response()->json(['data' => $this->presentQueueEntry($row->load(['service', 'resource', 'staff']))], 201);
    }

    public function queueUpdate(Request $request, SpaQueueEntry $entry)
    {
        $this->owns($request, $entry->organization_id, $entry->branch_id);
        $data = $request->validate([
            'branch_id' => ['sometimes', 'integer'],
            'customer_name' => ['sometimes', 'string', 'max:150'],
            'customer_phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'appointment_id' => ['sometimes', 'nullable', 'integer'],
            'service_id' => ['sometimes', 'nullable', 'integer'],
            'resource_id' => ['sometimes', 'nullable', 'integer'],
            'staff_id' => ['sometimes', 'nullable', 'integer'],
            'arrived_at' => ['sometimes', 'date'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);
        $branchId = array_key_exists('branch_id', $data)
            ? $this->requireBranchId($request, (int) $data['branch_id'])
            : (int) $entry->branch_id;
        [$service, $resource, $staff] = $this->queueAssignments(
            $request,
            (int) $entry->organization_id,
            $branchId,
            [
                'appointment_id' => array_key_exists('appointment_id', $data) ? $data['appointment_id'] : $entry->appointment_id,
                'service_id' => array_key_exists('service_id', $data) ? $data['service_id'] : $entry->service_id,
                'resource_id' => array_key_exists('resource_id', $data) ? $data['resource_id'] : $entry->resource_id,
                'staff_id' => array_key_exists('staff_id', $data) ? $data['staff_id'] : $entry->staff_id,
            ],
        );
        $this->assertServiceStaffAssignment($service, $staff);
        $updates = $data;
        unset($updates['branch_id']);
        $updates['branch_id'] = $branchId;
        $updates['service_id'] = $service?->id;
        $updates['resource_id'] = $resource?->id;
        $updates['staff_id'] = $staff?->id;
        if (array_key_exists('customer_name', $updates)) {
            $updates['customer_name'] = trim($updates['customer_name']);
        }
        $entry->update($updates);

        return response()->json(['data' => $this->presentQueueEntry($entry->fresh(['service', 'resource', 'staff']))]);
    }

    public function queueStatus(Request $request, SpaQueueEntry $entry)
    {
        $this->owns($request, $entry->organization_id, $entry->branch_id);
        $data = $request->validate([
            'status' => ['required', Rule::in(['waiting', 'serving', 'completed', 'cancelled'])],
        ]);
        $entry->update(['status' => $data['status']]);

        return response()->json(['data' => $this->presentQueueEntry($entry->fresh(['service', 'resource', 'staff']))]);
    }

    protected function scoped(Builder $query, Request $request): Builder
    {
        $requestedBranch = $request->input('filter.branch_id', $request->input('branch_id'));
        if ($requestedBranch !== null && $requestedBranch !== '') {
            $branchId = (int) $requestedBranch;
            $this->access->assertBranchInOrganization($request->user(), $branchId, $request);
            $this->access->assertBranchAccess($request->user(), $branchId);
        }
        $this->access->scopeOrganization($query, $request->user(), 'organization_id', $request);
        $this->access->applyBranchListFilter($query, $request->user(), $request);
        return $query;
    }

    protected function requireBranchId(Request $request, ?int $requested): int
    {
        $limited = $this->access->branchId($request->user());
        if ($limited !== null) {
            if ($requested !== null) {
                $this->access->assertBranchAccess($request->user(), $requested);
            }
            $this->access->assertBranchInOrganization($request->user(), $limited, $request);
            return $limited;
        }
        $branchId = $requested ?: ($request->user()->branch_id ? (int) $request->user()->branch_id : null);
        if ($branchId === null) {
            $orgId = $this->access->organizationId($request->user(), $request);
            $branchId = (int) Branch::query()->where('organization_id', $orgId)->orderBy('id')->value('id');
        }
        if (! $branchId) {
            abort(422, 'A branch is required.');
        }
        $this->access->assertBranchInOrganization($request->user(), $branchId, $request);
        return $branchId;
    }

    protected function owns(Request $request, int $organizationId, int $branchId): void
    {
        abort_unless((int) $this->access->organizationId($request->user(), $request) === $organizationId, 404);
        $this->access->assertBranchAccess($request->user(), $branchId);
    }

    protected function appointmentAssignments(Request $request, int $orgId, int $branchId, array $data): array
    {
        $resource = null;
        if (! empty($data['resource_id'])) {
            $resource = SpaResource::query()->where('organization_id', $orgId)->where('branch_id', $branchId)
                ->whereKey((int) $data['resource_id'])->first();
            abort_unless($resource, 422, 'The selected resource is not available at this branch.');
            if ($resource->status !== 'active') {
                abort(422, 'The selected resource is not active.');
            }
        }
        $staff = null;
        if (! empty($data['staff_id'])) {
            $staff = Employee::query()->where('organization_id', $orgId)
                ->where(function (Builder $q) use ($branchId) {
                    $q->whereNull('branch_id')->orWhere('branch_id', $branchId);
                })
                ->whereKey((int) $data['staff_id'])->where('is_active', true)->first();
            abort_unless($staff, 422, 'The selected staff member is not available at this branch.');
        }
        return [$resource, $staff];
    }

    protected function lockAppointmentCapacity(int $orgId, int $branchId, ?int $resourceId, ?int $staffId): void
    {
        if ($resourceId) {
            $resource = SpaResource::query()->where('organization_id', $orgId)
                ->where('branch_id', $branchId)->whereKey($resourceId)
                ->lockForUpdate()->first();
            abort_unless($resource && $resource->status === 'active', 422, 'The selected resource is not active.');
        }
        if ($staffId) {
            $staff = Employee::query()->where('organization_id', $orgId)
                ->where(function (Builder $query) use ($branchId) {
                    $query->whereNull('branch_id')->orWhere('branch_id', $branchId);
                })
                ->whereKey($staffId)->where('is_active', true)
                ->lockForUpdate()->first();
            abort_unless($staff, 422, 'The selected staff member is not available at this branch.');
        }
    }

    protected function assertServiceStaffAssignment(?SpaService $service, ?Employee $staff): void
    {
        $assignedStaffIds = array_map('intval', $service?->staff_ids ?? []);
        if ($staff && $assignedStaffIds && ! in_array((int) $staff->id, $assignedStaffIds, true)) {
            throw ValidationException::withMessages([
                'staff_id' => 'The selected staff member is not assigned to this service.',
            ]);
        }
    }

    protected function normalizeServiceStaffInput(Request $request): void
    {
        $value = $request->input('staff_ids');
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $request->merge(['staff_ids' => $decoded]);
            }
        }
    }

    protected function validatedServiceStaffIds(array $staffIds, int $orgId, int $branchId): array
    {
        $staffIds = array_values(array_unique(array_map('intval', $staffIds)));
        if (! $staffIds) {
            return [];
        }
        $availableIds = Employee::query()
            ->where('organization_id', $orgId)
            ->where(function (Builder $query) use ($branchId) {
                $query->whereNull('branch_id')->orWhere('branch_id', $branchId);
            })
            ->where('is_active', true)
            ->whereIn('id', $staffIds)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
        if (count($availableIds) !== count($staffIds)) {
            throw ValidationException::withMessages([
                'staff_ids' => 'One or more selected staff members are not available at this branch.',
            ]);
        }
        return $staffIds;
    }

    protected function queueAssignments(Request $request, int $orgId, int $branchId, array $data): array
    {
        $service = null;
        if (! empty($data['service_id'])) {
            $service = SpaService::query()->where('organization_id', $orgId)->where('branch_id', $branchId)
                ->whereKey((int) $data['service_id'])->where('active', true)->first();
            abort_unless($service, 422, 'The selected service is unavailable at this branch.');
        }
        $resource = null;
        if (! empty($data['resource_id'])) {
            $resource = SpaResource::query()->where('organization_id', $orgId)->where('branch_id', $branchId)
                ->whereKey((int) $data['resource_id'])->where('status', 'active')->first();
            abort_unless($resource, 422, 'The selected resource is unavailable at this branch.');
        }
        $staff = null;
        if (! empty($data['staff_id'])) {
            $staff = Employee::query()->where('organization_id', $orgId)
                ->where(function (Builder $q) use ($branchId) {
                    $q->whereNull('branch_id')->orWhere('branch_id', $branchId);
                })
                ->whereKey((int) $data['staff_id'])->where('is_active', true)->first();
            abort_unless($staff, 422, 'The selected staff member is unavailable at this branch.');
        }
        if (! empty($data['appointment_id'])) {
            $appointment = SpaAppointment::query()->where('organization_id', $orgId)->where('branch_id', $branchId)
                ->whereKey((int) $data['appointment_id'])->first();
            abort_unless($appointment, 422, 'The selected appointment is unavailable at this branch.');
            $service ??= $appointment->service;
            $resource ??= $appointment->resource;
            $staff ??= $appointment->staff;
        }
        return [$service, $resource, $staff];
    }

    protected function assertAppointmentConflict(
        int $orgId,
        int $branchId,
        ?int $resourceId,
        ?int $staffId,
        Carbon $startsAt,
        Carbon $endsAt,
        ?int $exceptId = null,
        string $status = 'scheduled',
    ): void {
        if (! in_array($status, ['scheduled', 'checked_in', 'in_progress'], true)) {
            return;
        }
        if (! $resourceId && ! $staffId) {
            return;
        }
        $query = SpaAppointment::query()
            ->where('organization_id', $orgId)
            ->where('branch_id', $branchId)
            ->whereIn('status', ['scheduled', 'checked_in', 'in_progress'])
            ->where('starts_at', '<', $endsAt)
            ->where('ends_at', '>', $startsAt);
        if ($exceptId) {
            $query->whereKeyNot($exceptId);
        }
        $conflict = $query->where(function (Builder $q) use ($resourceId, $staffId) {
            if ($resourceId) {
                $q->orWhere('resource_id', $resourceId);
            }
            if ($staffId) {
                $q->orWhere('staff_id', $staffId);
            }
        })->exists();
        if ($conflict) {
            throw ValidationException::withMessages([
                'starts_at' => 'The selected resource or staff member has a conflicting appointment.',
            ]);
        }
    }

    protected function presentService(SpaService $row): array
    {
        return [
            'id' => $row->id,
            'branch_id' => $row->branch_id,
            'name' => $row->name,
            'category' => $row->category,
            'price' => (float) $row->price,
            'duration_minutes' => (int) $row->duration_minutes,
            'active' => (bool) $row->active,
            'commission' => (float) $row->commission_percent,
            'combo' => (bool) $row->combo,
            'staff_ids' => array_map('strval', $row->staff_ids ?? []),
            'image_url' => $row->image_url,
        ];
    }

    protected function presentResource(SpaResource $row): array
    {
        return [
            'id' => $row->id,
            'branch_id' => $row->branch_id,
            'name' => $row->name,
            'type' => $row->type,
            'status' => $row->status,
        ];
    }

    protected function presentAppointment(SpaAppointment $row): array
    {
        return [
            'id' => $row->id,
            'branch_id' => $row->branch_id,
            'customer_name' => $row->customer_name,
            'customer_phone' => $row->customer_phone,
            'service_id' => $row->service_id,
            'service_name' => $row->service?->name,
            'staff_id' => $row->staff_id,
            'staff_name' => $row->staff?->full_name,
            'resource_id' => $row->resource_id,
            'resource_name' => $row->resource?->name,
            'starts_at' => $row->starts_at?->toIso8601String(),
            'duration_minutes' => $row->starts_at && $row->ends_at
                ? (int) $row->starts_at->diffInMinutes($row->ends_at)
                : null,
            'status' => $row->status,
            'notes' => $row->notes,
        ];
    }

    protected function presentQueueEntry(SpaQueueEntry $row): array
    {
        return [
            'id' => $row->id,
            'branch_id' => $row->branch_id,
            'queue_number' => $row->queue_number,
            'customer_name' => $row->customer_name,
            'customer_phone' => $row->customer_phone,
            'service_id' => $row->service_id,
            'service_name' => $row->service?->name,
            'staff_id' => $row->staff_id,
            'staff_name' => $row->staff?->full_name,
            'resource_id' => $row->resource_id,
            'resource_name' => $row->resource?->name,
            'arrived_at' => $row->arrived_at?->toIso8601String(),
            'status' => $row->status,
            'notes' => $row->notes,
        ];
    }

    protected function perPage(Request $request): int
    {
        return min(max((int) $request->input('per_page', 50), 1), 200);
    }
}
