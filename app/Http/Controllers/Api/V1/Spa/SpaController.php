<?php

namespace App\Http\Controllers\Api\V1\Spa;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Organization;
use App\Models\Spa\SpaAppointment;
use App\Models\Spa\SpaQueueEntry;
use App\Models\Spa\SpaResource;
use App\Models\Spa\SpaService;
use App\Models\Spa\SpaStaffSchedule;
use App\Services\Auth\UserAccessService;
use App\Services\Notifications\InAppNotificationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SpaController extends Controller
{
    public function __construct(protected UserAccessService $access) {}

    public function profile(Request $request)
    {
        return response()->json(['data' => $this->presentSpaProfile($this->spaOrganization($request))]);
    }

    public function profileUpdate(Request $request)
    {
        $data = $request->validate([
            'business_types' => ['required', 'array', 'size:1'],
            'business_types.*' => ['string', 'distinct', Rule::in(['kinyozi', 'salon', 'spa', 'nails'])],
        ]);
        $org = $this->spaOrganization($request);
        $settings = is_array($org->module_settings) ? $org->module_settings : [];
        $spa = is_array($settings['spa'] ?? null) ? $settings['spa'] : [];
        $spa['business_types'] = array_values($data['business_types']);
        $org->putModuleSettingsSection('spa', $spa);

        return response()->json(['data' => $this->presentSpaProfile($org)]);
    }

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
            'processing_minutes' => ['nullable', 'integer', 'min:0', 'max:480'],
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
            ...(Schema::hasColumn('spa_services', 'processing_minutes')
                ? ['processing_minutes' => (int) ($data['processing_minutes'] ?? 0)]
                : []),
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
            'processing_minutes' => ['sometimes', 'integer', 'min:0', 'max:480'],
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
        if (! Schema::hasColumn('spa_services', 'processing_minutes')) {
            unset($data['processing_minutes']);
        }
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
        $permissions = app(\App\Services\Auth\UserPermissionService::class);
        $canViewSalary = $request->user()->is_admin
            || $request->user()->is_super_admin
            || $permissions->hasPermission($request->user(), 'spa.staff.edit')
            || $permissions->hasPermission($request->user(), 'hr.payroll.view')
            || $permissions->hasPermission($request->user(), 'hr.manage');
        $rows = Employee::query()
            ->where('organization_id', $orgId)
            ->where('is_active', true)
            ->where(function (Builder $query) use ($branchId) {
                $query->where('branch_id', $branchId)->orWhereNull('branch_id');
            })
            ->orderBy('full_name')
            ->get(['id', 'full_name', 'first_name', 'middle_name', 'last_name', 'job_title', 'phone', 'base_salary', 'shift_id', 'is_active', 'work_weekdays']);

        return response()->json([
            'data' => $rows->map(fn (Employee $employee) => [
                'id' => $employee->id,
                'full_name' => $employee->full_name,
                'first_name' => $employee->first_name,
                'middle_name' => $employee->middle_name,
                'last_name' => $employee->last_name,
                'job_title' => $employee->job_title,
                'phone' => $employee->phone,
                'base_salary' => $canViewSalary ? (float) $employee->base_salary : null,
                'shift_id' => $employee->shift_id,
                'is_active' => (bool) $employee->is_active,
                'work_weekdays' => $employee->work_weekdays,
            ])->values(),
        ]);
    }

    public function staffSchedule(Request $request, Employee $staff)
    {
        $branchId = $this->requireBranchId(
            $request,
            $request->filled('branch_id') ? (int) $request->input('branch_id') : null,
        );
        $orgId = $this->access->organizationId($request->user(), $request);
        $this->assertStaffAtBranch($staff, $orgId, $branchId);
        $rows = SpaStaffSchedule::query()
            ->where('organization_id', $orgId)
            ->where('branch_id', $branchId)
            ->where('staff_id', $staff->id)
            ->orderBy('day_of_week')
            ->get();

        return response()->json([
            'data' => [
                'configured' => $rows->isNotEmpty(),
                'schedule' => $rows->map(fn (SpaStaffSchedule $row) => $this->presentStaffSchedule($row))->values(),
            ],
        ]);
    }

    public function staffScheduleUpdate(Request $request, Employee $staff)
    {
        $data = $request->validate([
            'branch_id' => ['nullable', 'integer'],
            'schedule' => ['required', 'array', 'size:7'],
            'schedule.*.day_of_week' => ['required', 'integer', 'between:0,6', 'distinct'],
            'schedule.*.is_working' => ['required', 'boolean'],
            'schedule.*.start_time' => ['nullable', 'date_format:H:i'],
            'schedule.*.end_time' => ['nullable', 'date_format:H:i'],
            'schedule.*.break_start' => ['nullable', 'date_format:H:i'],
            'schedule.*.break_end' => ['nullable', 'date_format:H:i'],
        ]);
        $branchId = $this->requireBranchId($request, $data['branch_id'] ?? null);
        $orgId = $this->access->organizationId($request->user(), $request);
        $this->assertStaffAtBranch($staff, $orgId, $branchId);
        $schedule = collect($data['schedule'])->sortBy('day_of_week')->values();
        foreach ($schedule as $day) {
            if (! $day['is_working']) {
                continue;
            }
            if (empty($day['start_time']) || empty($day['end_time']) || $day['start_time'] >= $day['end_time']) {
                throw ValidationException::withMessages([
                    'schedule' => 'Working days need a valid start and end time.',
                ]);
            }
            $hasBreakStart = ! empty($day['break_start']);
            $hasBreakEnd = ! empty($day['break_end']);
            if ($hasBreakStart !== $hasBreakEnd
                || ($hasBreakStart && (
                    $day['break_start'] >= $day['break_end']
                    || $day['break_start'] < $day['start_time']
                    || $day['break_end'] > $day['end_time']
                ))) {
                throw ValidationException::withMessages([
                    'schedule' => 'Break times must fall within the working hours.',
                ]);
            }
        }

        DB::transaction(function () use ($schedule, $staff, $orgId, $branchId) {
            Employee::query()->whereKey($staff->id)->lockForUpdate()->firstOrFail();
            $hoursByDay = $schedule->keyBy('day_of_week');
            $appointments = SpaAppointment::query()
                ->where('organization_id', $orgId)
                ->where('branch_id', $branchId)
                ->where('staff_id', $staff->id)
                ->whereIn('status', ['scheduled', 'confirmed', 'checked_in', 'in_progress'])
                ->where('starts_at', '>=', now())
                ->lockForUpdate()
                ->get(['starts_at', 'ends_at']);
            foreach ($appointments as $appointment) {
                $hours = $hoursByDay->get($appointment->starts_at->dayOfWeek);
                $start = $appointment->starts_at->format('H:i');
                $end = $appointment->ends_at->format('H:i');
                $breakOverlaps = $hours
                    && ! empty($hours['break_start'])
                    && ! empty($hours['break_end'])
                    && $start < $hours['break_end']
                    && $end > $hours['break_start'];
                if (! $hours
                    || ! $hours['is_working']
                    || $appointment->starts_at->toDateString() !== $appointment->ends_at->toDateString()
                    || $start < $hours['start_time']
                    || $end > $hours['end_time']
                    || $breakOverlaps) {
                    throw ValidationException::withMessages([
                        'schedule' => 'The new hours conflict with an existing appointment. Reschedule or cancel it first.',
                    ]);
                }
            }
            foreach ($schedule as $day) {
                SpaStaffSchedule::query()->updateOrCreate(
                    [
                        'organization_id' => $orgId,
                        'branch_id' => $branchId,
                        'staff_id' => $staff->id,
                        'day_of_week' => (int) $day['day_of_week'],
                    ],
                    [
                        'is_working' => (bool) $day['is_working'],
                        'start_time' => $day['is_working'] ? ($day['start_time'] ?? null) : null,
                        'end_time' => $day['is_working'] ? ($day['end_time'] ?? null) : null,
                        'break_start' => $day['is_working'] ? ($day['break_start'] ?? null) : null,
                        'break_end' => $day['is_working'] ? ($day['break_end'] ?? null) : null,
                    ],
                );
            }
        });

        return $this->staffSchedule($request, $staff);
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
            'customer_num' => ['nullable', 'integer'],
            'customer_name' => ['required', 'string', 'max:150'],
            'customer_phone' => ['nullable', 'string', 'max:40'],
            'service_id' => ['required', 'integer'],
            'resource_id' => ['nullable', 'integer'],
            'staff_id' => ['nullable', 'integer'],
            'starts_at' => ['required', 'date'],
            'status' => ['nullable', Rule::in(['scheduled', 'confirmed', 'checked_in', 'in_progress', 'completed', 'cancelled', 'no_show', 'no-show'])],
            'notes' => ['nullable', 'string', 'max:2000'],
            'deposit_required_amount' => ['nullable', 'numeric', 'min:0'],
        ]);
        if (($data['status'] ?? null) === 'no-show') {
            $data['status'] = 'no_show';
        }
        $branchId = $this->requireBranchId($request, $data['branch_id'] ?? null);
        $orgId = $this->access->organizationId($request->user(), $request);
        $row = DB::transaction(function () use ($request, $orgId, $branchId, $data) {
            $customer = $this->spaCustomer(
                isset($data['customer_num']) ? (int) $data['customer_num'] : null,
                (int) $orgId,
            );
            $service = SpaService::query()->where('organization_id', $orgId)
                ->where('branch_id', $branchId)->whereKey($data['service_id'])->where('active', true)->first();
            abort_unless($service, 422, 'The selected service is unavailable at this branch.');
            $depositRequired = round((float) ($data['deposit_required_amount'] ?? 0), 2);
            if ($depositRequired - (float) $service->price > 0.009) {
                throw ValidationException::withMessages([
                    'deposit_required_amount' => ['A requested deposit cannot exceed the service price.'],
                ]);
            }
            if ($depositRequired > 0.009 && ! $customer) {
                throw ValidationException::withMessages([
                    'customer_num' => ['Link this booking to a saved client to request a deposit.'],
                ]);
            }
            [$resource, $staff] = $this->appointmentAssignments($request, $orgId, $branchId, $data);
            $this->assertServiceStaffAssignment($service, $staff);
            $this->lockAppointmentCapacity($orgId, $branchId, $resource?->id, $staff?->id);
            $startsAt = Carbon::parse($data['starts_at']);
            $endsAt = $startsAt->copy()->addMinutes($this->chairMinutes($service));
            $status = $data['status'] ?? 'scheduled';
            $this->assertStaffSchedule($orgId, $branchId, $staff?->id, $startsAt, $endsAt, $status);
            $this->assertAppointmentConflict($orgId, $branchId, $resource?->id, $staff?->id, $startsAt, $endsAt, null, $status);

            return SpaAppointment::create([
                'organization_id' => $orgId,
                'branch_id' => $branchId,
                'customer_num' => $customer?->customer_num,
                'service_id' => $service->id,
                'resource_id' => $resource?->id,
                'staff_id' => $staff?->id,
                'customer_name' => $customer?->customer_name ?? trim($data['customer_name']),
                'customer_phone' => $customer?->phone_number ?? ($data['customer_phone'] ?? null),
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'status' => $status,
                'notes' => $data['notes'] ?? null,
                'deposit_required_amount' => $depositRequired,
            ]);
        });

        return response()->json(['data' => $this->presentAppointment($row->load(['service', 'resource', 'staff']))], 201);
    }

    public function appointmentUpdate(Request $request, SpaAppointment $appointment)
    {
        $data = $request->validate([
            'branch_id' => ['sometimes', 'integer'],
            'customer_num' => ['sometimes', 'nullable', 'integer'],
            'customer_name' => ['sometimes', 'string', 'max:150'],
            'customer_phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'service_id' => ['sometimes', 'integer'],
            'resource_id' => ['sometimes', 'nullable', 'integer'],
            'staff_id' => ['sometimes', 'nullable', 'integer'],
            'starts_at' => ['sometimes', 'date'],
            'status' => ['sometimes', Rule::in(['scheduled', 'confirmed', 'checked_in', 'in_progress', 'completed', 'cancelled', 'no_show', 'no-show'])],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'deposit_required_amount' => ['sometimes', 'numeric', 'min:0'],
        ]);
        if (($data['status'] ?? null) === 'no-show') {
            $data['status'] = 'no_show';
        }
        $updated = DB::transaction(function () use ($request, $appointment, $data) {
            $appointment = SpaAppointment::query()->whereKey($appointment->id)->lockForUpdate()->firstOrFail();
            $this->owns($request, $appointment->organization_id, $appointment->branch_id);
            $branchId = array_key_exists('branch_id', $data)
                ? $this->requireBranchId($request, (int) $data['branch_id'])
                : (int) $appointment->branch_id;
            $orgId = (int) $appointment->organization_id;
            $identityChanged = array_key_exists('customer_name', $data) || array_key_exists('customer_phone', $data);
            $customer = array_key_exists('customer_num', $data)
                ? $this->spaCustomer(isset($data['customer_num']) ? (int) $data['customer_num'] : null, $orgId)
                : ($identityChanged ? null : $this->spaCustomer($appointment->customer_num, $orgId));
            $service = array_key_exists('service_id', $data)
                ? SpaService::query()
                    ->where('organization_id', $orgId)
                    ->where('branch_id', $branchId)
                    ->whereKey($data['service_id'])
                    ->when(
                        (int) $data['service_id'] !== (int) $appointment->service_id,
                        fn (Builder $query) => $query->where('active', true),
                    )
                    ->first()
                : $appointment->service;
            abort_unless($service, 422, 'The selected service is unavailable at this branch.');
            $depositRequired = array_key_exists('deposit_required_amount', $data)
                ? round((float) $data['deposit_required_amount'], 2)
                : (float) $appointment->deposit_required_amount;
            if ($depositRequired - (float) $service->price > 0.009) {
                throw ValidationException::withMessages([
                    'deposit_required_amount' => ['A requested deposit cannot exceed the service price.'],
                ]);
            }
            $receivedDeposit = (float) DB::table('spa_deposit_transactions')
                ->where('appointment_id', $appointment->id)
                ->where('transaction_type', 'received')
                ->sum('amount');
            if ($depositRequired + 0.009 < $receivedDeposit) {
                throw ValidationException::withMessages([
                    'deposit_required_amount' => ['The requested deposit cannot be lower than payments already received.'],
                ]);
            }
            if ($depositRequired > 0.009 && ! $customer) {
                throw ValidationException::withMessages([
                    'customer_num' => ['Link this booking to a saved client to request a deposit.'],
                ]);
            }
            if (
                $receivedDeposit > 0.009
                && (int) ($customer?->customer_num ?? 0) !== (int) ($appointment->customer_num ?? 0)
            ) {
                throw ValidationException::withMessages([
                    'customer_num' => ['The client cannot be changed after a deposit has been received.'],
                ]);
            }
            if ($receivedDeposit > 0.009 && $branchId !== (int) $appointment->branch_id) {
                throw ValidationException::withMessages([
                    'branch_id' => ['A booking branch cannot be changed after a deposit has been received.'],
                ]);
            }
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
            $endsAt = $startsAt->copy()->addMinutes($this->chairMinutes($service));
            $status = $data['status'] ?? $appointment->status;
            $this->assertStaffSchedule($orgId, $branchId, $staff?->id, $startsAt, $endsAt, $status);
            $this->assertAppointmentConflict($orgId, $branchId, $resource?->id, $staff?->id, $startsAt, $endsAt, $appointment->id, $status);

            $updates = $data;
            unset($updates['branch_id']);
            $updates['branch_id'] = $branchId;
            $updates['customer_num'] = $customer?->customer_num;
            $updates['service_id'] = $service->id;
            $updates['resource_id'] = $resource?->id;
            $updates['staff_id'] = $staff?->id;
            $updates['starts_at'] = $startsAt;
            $updates['ends_at'] = $endsAt;
            $updates['deposit_required_amount'] = $depositRequired;
            if (array_key_exists('starts_at', $data)
                || array_key_exists('staff_id', $data)
                || array_key_exists('customer_phone', $data)) {
                $updates['reminder_sent_at'] = null;
            }
            if (array_key_exists('customer_name', $updates)) {
                $updates['customer_name'] = trim($updates['customer_name']);
            }
            if ($customer) {
                $updates['customer_name'] = $customer->customer_name;
                $updates['customer_phone'] = $customer->phone_number;
            }
            $appointment->update($updates);

            return $appointment->fresh(['service', 'resource', 'staff']);
        });

        return response()->json(['data' => $this->presentAppointment($updated)]);
    }

    public function appointmentStatus(Request $request, SpaAppointment $appointment)
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['scheduled', 'confirmed', 'checked_in', 'in_progress', 'completed', 'cancelled', 'no_show', 'no-show'])],
        ]);
        if (($data['status'] ?? null) === 'no-show') {
            $data['status'] = 'no_show';
        }
        [$updated, $queueEntry, $queueCreated] = DB::transaction(function () use ($request, $appointment, $data) {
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
            $queueEntry = null;
            $queueCreated = false;
            $appointmentStatus = $data['status'];
            if (in_array($data['status'], ['checked_in', 'in_progress'], true)) {
                if (in_array($appointment->status, ['completed', 'cancelled', 'no_show'], true)) {
                    throw ValidationException::withMessages([
                        'status' => 'A closed appointment cannot be checked in or started.',
                    ]);
                }
                if ($data['status'] === 'checked_in' && $appointment->status === 'in_progress') {
                    throw ValidationException::withMessages([
                        'status' => 'An appointment already in service cannot return to the queue.',
                    ]);
                }
                [$queueEntry, $queueCreated] = $this->ensureAppointmentQueueEntry($appointment);
                $queueStatus = $data['status'] === 'in_progress' || $queueEntry->status === 'serving'
                    ? 'serving'
                    : 'waiting';
                if ($queueStatus === 'serving') {
                    $appointmentStatus = 'in_progress';
                }
                $queueUpdates = ['status' => $queueStatus];
                if (Schema::hasColumn('spa_queue_entries', 'started_at')) {
                    $queueUpdates['started_at'] = $queueStatus === 'serving'
                        ? ($queueEntry->started_at ?? now())
                        : null;
                }
                $queueEntry->update($queueUpdates);
            } elseif (in_array($data['status'], ['completed', 'cancelled', 'no_show'], true)) {
                $queueEntry = SpaQueueEntry::query()
                    ->where('organization_id', $appointment->organization_id)
                    ->where('appointment_id', $appointment->id)
                    ->lockForUpdate()
                    ->first();
                if ($queueEntry && in_array($queueEntry->status, ['waiting', 'serving'], true)) {
                    $queueUpdates = ['status' => $data['status'] === 'completed' ? 'completed' : 'cancelled'];
                    if (Schema::hasColumn('spa_queue_entries', 'started_at') && $data['status'] !== 'completed') {
                        $queueUpdates['started_at'] = null;
                    }
                    $queueEntry->update($queueUpdates);
                }
            }
            $updates = ['status' => $appointmentStatus];
            if (in_array($appointmentStatus, ['scheduled', 'checked_in'], true)
                && in_array($appointment->status, ['cancelled', 'no_show'], true)) {
                $updates['reminder_sent_at'] = null;
            }
            $appointment->update($updates);

            return [
                $appointment->fresh(['service', 'resource', 'staff']),
                $queueEntry?->fresh(['service', 'resource', 'staff']),
                $queueCreated,
            ];
        });

        if ($queueCreated && $queueEntry) {
            $this->notifyAssignedStaff(
                $queueEntry->staff_id ? (int) $queueEntry->staff_id : null,
                'Appointment checked in',
                $queueEntry->customer_name.' has joined the service queue.',
                '/spa?tab=queue',
            );
        }

        $payload = $this->presentAppointment($updated);
        if ($queueEntry) {
            $payload['queue_entry'] = $this->presentQueueEntry($queueEntry);
        }

        return response()->json(['data' => $payload]);
    }

    public function queueList(Request $request)
    {
        $query = $this->scoped(SpaQueueEntry::query(), $request)
            ->with(['service:id,name,duration_minutes', 'resource:id,name', 'staff:id,full_name']);
        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }

        $active = $this->scoped(SpaQueueEntry::query(), $request)
            ->with(['service:id,name,duration_minutes'])
            ->whereIn('status', ['waiting', 'serving'])
            ->orderByRaw('CASE WHEN queue_position = 0 THEN 0 ELSE 1 END')
            ->orderBy('queue_position')
            ->orderBy('arrived_at')
            ->orderBy('id')
            ->get();
        $waits = [];
        $waitMinutes = 0;
        $position = 0;
        foreach ($active as $entry) {
            if ($entry->status === 'serving') {
                $waitMinutes += max(1, (int) ($entry->service?->duration_minutes ?? 30));

                continue;
            }
            $position++;
            $waits[$entry->id] = [
                'position' => $position,
                'wait' => $waitMinutes,
            ];
            $waitMinutes += max(1, (int) ($entry->service?->duration_minutes ?? 30));
        }

        return response()->json($query
            ->orderByRaw('CASE WHEN queue_position = 0 THEN 0 ELSE 1 END')
            ->orderBy('queue_position')
            ->orderBy('arrived_at')
            ->orderBy('id')
            ->paginate($this->perPage($request))
            ->through(function (SpaQueueEntry $row) use ($waits) {
                $slot = $waits[$row->id] ?? null;

                return $this->presentQueueEntry(
                    $row,
                    is_array($slot) ? ($slot['position'] ?? null) : null,
                    is_array($slot) ? ($slot['wait'] ?? null) : null,
                );
            }));
    }

    public function queueStore(Request $request)
    {
        $data = $request->validate([
            'branch_id' => ['nullable', 'integer'],
            'customer_num' => ['nullable', 'integer'],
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
            $customer = $this->spaCustomer(
                isset($data['customer_num']) ? (int) $data['customer_num'] : null,
                (int) $orgId,
            );
            Branch::query()->where('organization_id', $orgId)
                ->whereKey($branchId)->lockForUpdate()->firstOrFail();
            [$service, $resource, $staff] = $this->queueAssignments($request, $orgId, $branchId, $data);
            $this->assertServiceStaffAssignment($service, $staff);
            [$queueNumber, $position] = $this->nextQueueSlot($orgId, $branchId);

            return SpaQueueEntry::create([
                'organization_id' => $orgId,
                'branch_id' => $branchId,
                'customer_num' => $customer?->customer_num,
                'appointment_id' => $data['appointment_id'] ?? null,
                'service_id' => $service?->id,
                'resource_id' => $resource?->id,
                'staff_id' => $staff?->id,
                'queue_number' => $queueNumber,
                'queue_position' => $position,
                'customer_name' => $customer?->customer_name ?? trim($data['customer_name']),
                'customer_phone' => $customer?->phone_number ?? ($data['customer_phone'] ?? null),
                'arrived_at' => isset($data['arrived_at']) ? Carbon::parse($data['arrived_at']) : now(),
                'status' => 'waiting',
                'notes' => $data['notes'] ?? null,
            ]);
        });

        $this->notifyAssignedStaff(
            $row->staff_id ? (int) $row->staff_id : null,
            'New walk-in assigned',
            $row->customer_name.' has joined the walk-in queue.',
            '/spa?tab=queue',
        );

        return response()->json(['data' => $this->presentQueueEntry($row->load(['service', 'resource', 'staff']))], 201);
    }

    public function queueReorder(Request $request)
    {
        $data = $request->validate([
            'branch_id' => ['nullable', 'integer'],
            'order' => ['required', 'array', 'min:1'],
            'order.*' => ['required', 'integer', 'distinct'],
        ]);
        $branchId = $this->requireBranchId($request, $data['branch_id'] ?? null);
        $orgId = $this->access->organizationId($request->user(), $request);

        $rows = DB::transaction(function () use ($data, $orgId, $branchId) {
            Branch::query()->where('organization_id', $orgId)
                ->whereKey($branchId)->lockForUpdate()->firstOrFail();
            $waitingIds = SpaQueueEntry::query()
                ->where('organization_id', $orgId)
                ->where('branch_id', $branchId)
                ->where('status', 'waiting')
                ->orderByRaw('CASE WHEN queue_position = 0 THEN 0 ELSE 1 END')
                ->orderBy('queue_position')
                ->orderBy('arrived_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
            $requestedIds = array_map('intval', $data['order']);
            if (count($waitingIds) !== count($requestedIds)
                || array_diff($waitingIds, $requestedIds) !== []
                || array_diff($requestedIds, $waitingIds) !== []) {
                throw ValidationException::withMessages([
                    'order' => 'Refresh the queue and try reordering again.',
                ]);
            }
            foreach ($requestedIds as $index => $id) {
                SpaQueueEntry::query()->whereKey($id)->update(['queue_position' => $index + 1]);
            }

            return SpaQueueEntry::query()
                ->whereIn('id', $requestedIds)
                ->with(['service:id,name,duration_minutes', 'resource:id,name', 'staff:id,full_name'])
                ->orderBy('queue_position')
                ->get();
        });

        return response()->json([
            'data' => $rows->values()->map(fn (SpaQueueEntry $entry, int $index) => $this->presentQueueEntry($entry, $index + 1, $rows->take($index)->sum(
                fn (SpaQueueEntry $prior) => max(1, (int) ($prior->service?->duration_minutes ?? 30)),
            ))
            ),
        ]);
    }

    public function queueUpdate(Request $request, SpaQueueEntry $entry)
    {
        $this->owns($request, $entry->organization_id, $entry->branch_id);
        $data = $request->validate([
            'branch_id' => ['sometimes', 'integer'],
            'customer_num' => ['sometimes', 'nullable', 'integer'],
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
        $identityChanged = array_key_exists('customer_name', $data) || array_key_exists('customer_phone', $data);
        $customer = array_key_exists('customer_num', $data)
            ? $this->spaCustomer(isset($data['customer_num']) ? (int) $data['customer_num'] : null, (int) $entry->organization_id)
            : ($identityChanged ? null : $this->spaCustomer($entry->customer_num, (int) $entry->organization_id));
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
        $updates['customer_num'] = $customer?->customer_num;
        $updates['service_id'] = $service?->id;
        $updates['resource_id'] = $resource?->id;
        $updates['staff_id'] = $staff?->id;
        if (array_key_exists('customer_name', $updates)) {
            $updates['customer_name'] = trim($updates['customer_name']);
        }
        if ($customer) {
            $updates['customer_name'] = $customer->customer_name;
            $updates['customer_phone'] = $customer->phone_number;
        }
        $entry->update($updates);

        return response()->json(['data' => $this->presentQueueEntry($entry->fresh(['service', 'resource', 'staff']))]);
    }

    public function queueStatus(Request $request, SpaQueueEntry $entry)
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['waiting', 'serving', 'completed', 'cancelled'])],
        ]);
        [$entry, $appointment] = DB::transaction(function () use ($request, $entry, $data) {
            $snapshot = SpaQueueEntry::query()->whereKey($entry->id)->firstOrFail();
            $appointment = $snapshot->appointment_id
                ? SpaAppointment::query()->whereKey($snapshot->appointment_id)->lockForUpdate()->first()
                : null;
            $entry = SpaQueueEntry::query()->whereKey($snapshot->id)->lockForUpdate()->firstOrFail();
            $this->owns($request, $entry->organization_id, $entry->branch_id);

            $updates = ['status' => $data['status']];
            if (Schema::hasColumn('spa_queue_entries', 'started_at')) {
                if ($data['status'] === 'serving' && $entry->started_at === null) {
                    $updates['started_at'] = now();
                }
                if ($data['status'] === 'waiting') {
                    $updates['started_at'] = null;
                }
            }
            $entry->update($updates);

            if ($appointment && (int) $appointment->organization_id === (int) $entry->organization_id) {
                $appointmentStatus = match ($data['status']) {
                    'waiting' => 'checked_in',
                    'serving' => 'in_progress',
                    'completed' => 'completed',
                    'cancelled' => 'cancelled',
                };
                if (! in_array($appointment->status, ['completed', 'cancelled', 'no_show'], true)) {
                    $appointment->update(['status' => $appointmentStatus]);
                }
            }

            return [
                $entry->fresh(['service', 'resource', 'staff']),
                $appointment?->fresh(['service', 'resource', 'staff']),
            ];
        });

        $payload = $this->presentQueueEntry($entry);
        if ($appointment) {
            $payload['appointment_status'] = $appointment->status;
        }

        return response()->json(['data' => $payload]);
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

    protected function spaCustomer(?int $customerNum, int $organizationId): ?Customer
    {
        if ($customerNum === null) {
            return null;
        }

        $customer = Customer::query()
            ->where('organization_id', $organizationId)
            ->where('customer_num', $customerNum)
            ->first();

        if (! $customer) {
            throw ValidationException::withMessages([
                'customer_num' => 'Select a client from this organization.',
            ]);
        }

        return $customer;
    }

    /**
     * @return array{0: SpaQueueEntry, 1: bool}
     */
    protected function ensureAppointmentQueueEntry(SpaAppointment $appointment): array
    {
        Branch::query()
            ->where('organization_id', $appointment->organization_id)
            ->whereKey($appointment->branch_id)
            ->lockForUpdate()
            ->firstOrFail();
        $existing = SpaQueueEntry::query()
            ->where('organization_id', $appointment->organization_id)
            ->where('appointment_id', $appointment->id)
            ->lockForUpdate()
            ->first();

        if ($existing && $existing->status !== 'cancelled') {
            if ($existing->status === 'completed') {
                throw ValidationException::withMessages([
                    'status' => 'This appointment already has a completed queue entry.',
                ]);
            }

            return [$existing, false];
        }

        [$queueNumber, $position] = $this->nextQueueSlot(
            (int) $appointment->organization_id,
            (int) $appointment->branch_id,
        );

        if ($existing) {
            $updates = [
                'queue_number' => $queueNumber,
                'queue_position' => $position,
                'service_id' => $appointment->service_id,
                'resource_id' => $appointment->resource_id,
                'staff_id' => $appointment->staff_id,
                'customer_num' => $appointment->customer_num,
                'customer_name' => $appointment->customer_name,
                'customer_phone' => $appointment->customer_phone,
                'arrived_at' => now(),
                'status' => 'waiting',
            ];
            if (Schema::hasColumn('spa_queue_entries', 'started_at')) {
                $updates['started_at'] = null;
            }
            $existing->update($updates);

            return [$existing, true];
        }

        return [
            SpaQueueEntry::create([
                'organization_id' => $appointment->organization_id,
                'branch_id' => $appointment->branch_id,
                'appointment_id' => $appointment->id,
                'service_id' => $appointment->service_id,
                'resource_id' => $appointment->resource_id,
                'staff_id' => $appointment->staff_id,
                'customer_num' => $appointment->customer_num,
                'queue_number' => $queueNumber,
                'queue_position' => $position,
                'customer_name' => $appointment->customer_name,
                'customer_phone' => $appointment->customer_phone,
                'arrived_at' => now(),
                'status' => 'waiting',
                'notes' => $appointment->notes,
            ]),
            true,
        ];
    }

    /**
     * @return array{0: string, 1: int}
     */
    protected function nextQueueSlot(int $organizationId, int $branchId): array
    {
        $count = SpaQueueEntry::query()
            ->where('organization_id', $organizationId)
            ->where('branch_id', $branchId)
            ->count();
        $lastPosition = SpaQueueEntry::query()
            ->where('organization_id', $organizationId)
            ->where('branch_id', $branchId)
            ->where('status', 'waiting')
            ->max('queue_position');
        $position = max((int) $lastPosition, (int) SpaQueueEntry::query()
            ->where('organization_id', $organizationId)
            ->where('branch_id', $branchId)
            ->where('status', 'waiting')
            ->count()) + 1;
        $queueNumber = 'W'.str_pad((string) ($count + 1), 3, '0', STR_PAD_LEFT);
        while (SpaQueueEntry::query()
            ->where('organization_id', $organizationId)
            ->where('branch_id', $branchId)
            ->where('queue_number', $queueNumber)
            ->exists()) {
            $count++;
            $queueNumber = 'W'.str_pad((string) ($count + 1), 3, '0', STR_PAD_LEFT);
        }

        return [$queueNumber, $position];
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

    protected function assertStaffAtBranch(Employee $staff, int $orgId, int $branchId): void
    {
        abort_unless(
            (int) $staff->organization_id === $orgId
                && $staff->is_active
                && ($staff->branch_id === null || (int) $staff->branch_id === $branchId),
            404,
        );
    }

    protected function assertStaffSchedule(
        int $orgId,
        int $branchId,
        ?int $staffId,
        Carbon $startsAt,
        Carbon $endsAt,
        string $status,
    ): void {
        if (! $staffId || ! in_array($status, ['scheduled', 'confirmed', 'checked_in', 'in_progress'], true)) {
            return;
        }
        $schedules = SpaStaffSchedule::query()
            ->where('organization_id', $orgId)
            ->where('branch_id', $branchId)
            ->where('staff_id', $staffId);
        if (! $schedules->exists()) {
            return;
        }

        $schedule = $schedules->where('day_of_week', $startsAt->dayOfWeek)->first();
        $start = $startsAt->format('H:i');
        $end = $endsAt->format('H:i');
        if (! $schedule
            || ! $schedule->is_working
            || $startsAt->toDateString() !== $endsAt->toDateString()
            || $start < substr((string) $schedule->start_time, 0, 5)
            || $end > substr((string) $schedule->end_time, 0, 5)
            || ($schedule->break_start && $schedule->break_end
                && $start < substr((string) $schedule->break_end, 0, 5)
                && $end > substr((string) $schedule->break_start, 0, 5))) {
            throw ValidationException::withMessages([
                'starts_at' => 'The appointment falls outside the staff member’s working hours or overlaps a break.',
            ]);
        }
    }

    protected function presentStaffSchedule(SpaStaffSchedule $row): array
    {
        return [
            'day_of_week' => (int) $row->day_of_week,
            'is_working' => (bool) $row->is_working,
            'start_time' => $row->start_time ? substr((string) $row->start_time, 0, 5) : null,
            'end_time' => $row->end_time ? substr((string) $row->end_time, 0, 5) : null,
            'break_start' => $row->break_start ? substr((string) $row->break_start, 0, 5) : null,
            'break_end' => $row->break_end ? substr((string) $row->break_end, 0, 5) : null,
        ];
    }

    protected function notifyAssignedStaff(?int $staffId, string $title, string $message, string $actionUrl): void
    {
        if (! $staffId) {
            return;
        }
        $recipient = Employee::query()->whereKey($staffId)->first()?->user;
        if (! $recipient || ! $recipient->is_active) {
            return;
        }
        app(InAppNotificationService::class)->createForUser($recipient, [
            'type' => 'spa_activity',
            'severity' => 'info',
            'title' => $title,
            'message' => $message,
            'action_url' => $actionUrl,
        ]);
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
        if (! in_array($status, ['scheduled', 'confirmed', 'checked_in', 'in_progress'], true)) {
            return;
        }
        if (! $resourceId && ! $staffId) {
            return;
        }
        $query = SpaAppointment::query()
            ->where('organization_id', $orgId)
            ->where('branch_id', $branchId)
            ->whereIn('status', ['scheduled', 'confirmed', 'checked_in', 'in_progress'])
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

    protected function spaOrganization(Request $request): Organization
    {
        $orgId = $this->access->organizationId($request->user(), $request);

        return Organization::query()->findOrFail($orgId);
    }

    /**
     * @return array<string, mixed>
     */
    protected function presentSpaProfile(Organization $org): array
    {
        $settings = is_array($org->module_settings) ? $org->module_settings : [];
        $spa = is_array($settings['spa'] ?? null) ? $settings['spa'] : [];
        $saved = array_values(array_filter(
            (array) ($spa['business_types'] ?? []),
            fn ($type) => in_array($type, ['kinyozi', 'salon', 'spa', 'nails'], true),
        ));
        $types = $saved !== [] ? $saved : $this->defaultSpaBusinessTypes((string) $org->business_type);
        $labels = [
            'kinyozi' => ['staff' => 'Barber', 'resource' => 'Chair', 'home' => 'queue'],
            'salon' => ['staff' => 'Stylist', 'resource' => 'Chair', 'home' => 'calendar'],
            'spa' => ['staff' => 'Therapist', 'resource' => 'Room', 'home' => 'rooms'],
            'nails' => ['staff' => 'Technician', 'resource' => 'Station', 'home' => 'stations'],
        ];
        $primary = count($types) === 1 ? $labels[$types[0]]['home'] : 'dashboard';

        return [
            'business_types' => $types,
            'configured' => $saved !== [],
            'primary_view' => $primary,
            'staff_label' => count($types) === 1 ? $labels[$types[0]]['staff'] : 'Staff',
            'resource_label' => count($types) === 1 ? $labels[$types[0]]['resource'] : 'Resource',
        ];
    }

    /**
     * @return list<string>
     */
    protected function defaultSpaBusinessTypes(string $businessType): array
    {
        $value = trim(mb_strtolower($businessType));
        if (str_contains($value, 'nail')) {
            return ['nails'];
        }
        if ($value === 'barbershop' || $value === 'kinyozi') {
            return ['kinyozi'];
        }
        if ($value === 'spa') {
            return ['spa'];
        }
        if ($value === 'salon') {
            return ['salon'];
        }

        return ['kinyozi', 'salon', 'spa', 'nails'];
    }

    protected function chairMinutes(SpaService $service): int
    {
        $minutes = max(5, (int) $service->duration_minutes);
        if (Schema::hasColumn('spa_services', 'processing_minutes')) {
            $minutes += max(0, (int) ($service->processing_minutes ?? 0));
        }

        return $minutes;
    }

    protected function presentService(SpaService $row): array
    {
        return [
            'id' => $row->id,
            'branch_id' => $row->branch_id,
            'name' => $row->name,
            'category' => $row->category,
            'description' => $row->description,
            'price' => (float) $row->price,
            'duration_minutes' => (int) $row->duration_minutes,
            'processing_minutes' => (int) ($row->processing_minutes ?? 0),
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
            'description' => $row->description,
            'status' => $row->status,
        ];
    }

    protected function presentAppointment(SpaAppointment $row): array
    {
        $deposit = app(\App\Services\Spa\SpaDepositService::class)->appointmentTotals($row);

        return [
            'id' => $row->id,
            'branch_id' => $row->branch_id,
            'customer_num' => $row->customer_num,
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
            'deposit_required_amount' => round((float) $row->deposit_required_amount, 2),
            'deposit_received_amount' => $deposit['received_amount'],
            'deposit_applied_amount' => $deposit['applied_amount'],
            'deposit_available_amount' => $deposit['available_amount'],
            'deposit_status' => $deposit['status'],
        ];
    }

    protected function presentQueueEntry(
        SpaQueueEntry $row,
        ?int $position = null,
        ?int $estimatedWaitMinutes = null,
    ): array {
        return [
            'id' => $row->id,
            'branch_id' => $row->branch_id,
            'appointment_id' => $row->appointment_id,
            'customer_num' => $row->customer_num,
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
            'started_at' => $row->started_at?->toIso8601String(),
            'status' => $row->status,
            'position' => $position,
            'estimated_wait_minutes' => $estimatedWaitMinutes,
            'notes' => $row->notes,
        ];
    }

    protected function perPage(Request $request): int
    {
        return min(max((int) $request->input('per_page', 50), 1), 200);
    }
}
