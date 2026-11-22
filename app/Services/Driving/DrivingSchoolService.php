<?php

namespace App\Services\Driving;

use App\Models\Branch;
use App\Models\Driving\DrivingAssessment;
use App\Models\Driving\DrivingAttendanceLog;
use App\Models\Driving\DrivingCourse;
use App\Models\Driving\DrivingCoursePackage;
use App\Models\Driving\DrivingEnrolment;
use App\Models\Driving\DrivingInstructor;
use App\Models\Driving\DrivingInvoice;
use App\Models\Driving\DrivingLesson;
use App\Models\Driving\DrivingLessonCredit;
use App\Models\Driving\DrivingNotification;
use App\Models\Driving\DrivingPayment;
use App\Models\Driving\DrivingRefund;
use App\Models\Driving\DrivingSkillRating;
use App\Models\Driving\DrivingStudent;
use App\Models\Driving\DrivingVehicle;
use App\Models\Employee;
use App\Models\Organization;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Auth\UserAccessService;
use App\Services\Notifications\AfricasTalkingSmsService;
use App\Services\Notifications\NotificationSettingsResolver;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DrivingSchoolService
{
    public function __construct(
        protected UserAccessService $access,
        protected AuditLogger $audit,
    ) {}

    public function scoped(Builder $query, User $user, Request $request, string $branchColumn = 'branch_id'): Builder
    {
        $this->access->scopeOrganization($query, $user, 'organization_id', $request);
        $this->access->applyBranchListFilter($query, $user, $request, $branchColumn);

        return $query;
    }

    /** Shared master data (courses) is visible to every branch unless it is owned by one. */
    public function scopedShared(Builder $query, User $user, Request $request, string $branchColumn = 'branch_id'): Builder
    {
        $this->access->scopeOrganization($query, $user, 'organization_id', $request);
        if ($this->access->branchId($user) !== null) {
            $this->access->scopeBranchIfLimitedOrShared($query, $user, $branchColumn);

            return $query;
        }

        if (($branchId = $this->branchFilterId($user, $request)) !== null) {
            $query->where(function (Builder $inner) use ($branchColumn, $branchId) {
                $inner->where($branchColumn, $branchId)->orWhereNull($branchColumn);
            });
        }

        return $query;
    }

    /** Branch chosen by the caller (org-wide users only) or the signed-in user's own branch. */
    public function branchFilterId(User $user, Request $request): ?int
    {
        $limited = $this->access->branchId($user);
        if ($limited !== null) {
            return $limited;
        }

        $raw = $request->input('filter.branch_id', $request->input('branch_id'));
        if ($raw === null || $raw === '') {
            return null;
        }

        $branchId = (int) $raw;
        $this->access->assertBranchInOrganization($user, $branchId, $request);

        return $branchId;
    }

    /** Branches the signed-in user can work with (one for branch-limited staff). */
    public function branches(User $user, int $organizationId)
    {
        $limited = $this->access->branchId($user);

        return Branch::query()
            ->where('organization_id', $organizationId)
            ->when($limited !== null, fn (Builder $query) => $query->whereKey($limited))
            ->orderBy('branch_name')
            ->get([
                'id',
                'organization_id',
                'branch_name',
                'branch_code',
                'branch_address',
                'branch_phone',
                'branch_email',
                'manager_employee_id',
                'branch_type',
                'is_active',
                'settings',
            ]);
    }

    public function branchIdForWrite(User $user, ?int $requested, Request $request): ?int
    {
        $limited = $this->access->branchId($user);
        if ($limited !== null) {
            return $limited;
        }
        if ($requested) {
            $this->access->assertBranchInOrganization($user, $requested, $request);

            return $requested;
        }
        if ($user->branch_id) {
            return (int) $user->branch_id;
        }

        // Single-branch schools do not need to pick a branch on every form.
        $orgId = $this->access->organizationId($user, $request);

        return $orgId ? $this->defaultBranchId($orgId) : null;
    }

    /** Master data (e.g. courses) may be shared by all branches when no branch is chosen. */
    public function branchIdForShared(User $user, array $data, Request $request, string $field = 'branch_id'): ?int
    {
        $limited = $this->access->branchId($user);
        if ($limited !== null) {
            return $limited;
        }
        $requested = $data[$field] ?? null;
        if ($requested === null || $requested === '') {
            return null;
        }
        $branchId = (int) $requested;
        $this->access->assertBranchInOrganization($user, $branchId, $request);

        return $branchId;
    }

    /** Every operational record must belong to a branch once a school runs more than one. */
    public function requireBranchId(User $user, ?int $requested, Request $request, string $field = 'branch_id'): int
    {
        $branchId = $this->branchIdForWrite($user, $requested, $request);
        if ($branchId === null) {
            throw ValidationException::withMessages([
                $field => ['Choose the branch this record belongs to.'],
            ]);
        }

        return $branchId;
    }

    protected function defaultBranchId(int $organizationId): ?int
    {
        $ids = Branch::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->orderBy('id')
            ->limit(2)
            ->pluck('id');

        return $ids->count() === 1 ? (int) $ids->first() : null;
    }

    public function assertBranchAccess(User $user, ?int $branchId): void
    {
        $this->access->assertBranchAccess($user, $branchId !== null ? (int) $branchId : null);
    }

    /** Serialises number generation (invoice/student/instructor numbers) per organisation. */
    public function lockOrganization(int $organizationId): Organization
    {
        return Organization::query()->whereKey($organizationId)->lockForUpdate()->firstOrFail();
    }

    public function scopedPayments(User $user, Request $request): Builder
    {
        return $this->scoped(DrivingPayment::query(), $user, $request);
    }

    public function scopedRefunds(User $user, Request $request): Builder
    {
        return $this->scoped(DrivingRefund::query(), $user, $request);
    }

    /** Scopes records that only carry a student_id (assessments, notices) by the student's branch. */
    public function scopedViaStudent(Builder $query, User $user, Request $request, string $relation = 'student'): Builder
    {
        $this->access->scopeOrganization($query, $user, 'organization_id', $request);
        if (($branchId = $this->branchFilterId($user, $request)) !== null) {
            $query->whereHas($relation, fn (Builder $inner) => $inner->where('branch_id', $branchId));
        }

        return $query;
    }

    /** @return array{state: string, insurance_due: bool, inspection_due: bool} */
    public function vehicleCompliance(DrivingVehicle $vehicle): array
    {
        $today = now()->startOfDay();
        $soon = now()->addDays(14)->startOfDay();
        $insurance = $vehicle->insurance_expires_on;
        $inspection = $vehicle->inspection_expires_on;
        $insuranceDue = $insurance !== null && $insurance->lte($soon);
        $inspectionDue = $inspection !== null && $inspection->lte($soon);
        $overdue = ($insurance !== null && $insurance->lt($today)) || ($inspection !== null && $inspection->lt($today));

        return [
            'state' => $overdue ? 'overdue' : ($insuranceDue || $inspectionDue ? 'due_soon' : 'ok'),
            'insurance_due' => $insuranceDue,
            'inspection_due' => $inspectionDue,
        ];
    }

    public function nextNumber(string $modelClass, int $organizationId, string $column, string $prefix): string
    {
        $latest = $modelClass::query()
            ->where('organization_id', $organizationId)
            ->where($column, 'like', $prefix.'%')
            ->orderByDesc('id')
            ->value($column);
        $seq = 1;
        if (is_string($latest) && preg_match('/(\d+)$/', $latest, $match)) {
            $seq = ((int) $match[1]) + 1;
        }

        return $prefix.str_pad((string) $seq, 5, '0', STR_PAD_LEFT);
    }

    public function assertNoDuplicateStudent(int $organizationId, string $phone, ?int $ignoreId = null): void
    {
        $exists = DrivingStudent::query()
            ->where('organization_id', $organizationId)
            ->where('phone', $phone)
            ->when($ignoreId, fn ($query) => $query->where('id', '!=', $ignoreId))
            ->exists();
        if ($exists) {
            throw ValidationException::withMessages([
                'phone' => ['A student with this phone number is already registered.'],
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function bookLesson(Organization $org, User $user, array $input, ?int $ignoreId = null): DrivingLesson
    {
        return DB::transaction(function () use ($org, $user, $input, $ignoreId) {
            $start = Carbon::parse($input['starts_at']);
            $end = Carbon::parse($input['ends_at']);
            if ($end->lessThanOrEqualTo($start)) {
                throw ValidationException::withMessages([
                    'ends_at' => ['The lesson must end after it starts.'],
                ]);
            }

            $student = DrivingStudent::query()
                ->where('organization_id', $org->id)
                ->whereKey($input['student_id'])
                ->lockForUpdate()
                ->firstOrFail();
            $this->assertBranchAccess($user, $student->branch_id);
            if (! $ignoreId && $student->status !== 'active') {
                throw ValidationException::withMessages([
                    'student_id' => ['This student is not active.'],
                ]);
            }

            $instructor = DrivingInstructor::query()
                ->where('organization_id', $org->id)
                ->whereKey($input['instructor_id'])
                ->lockForUpdate()
                ->firstOrFail();
            $this->assertBranchAccess($user, $instructor->branch_id);
            if ($instructor->status !== 'active') {
                throw ValidationException::withMessages([
                    'instructor_id' => ['This instructor is not available.'],
                ]);
            }
            if ($student->branch_id && $instructor->branch_id && (int) $student->branch_id !== (int) $instructor->branch_id) {
                throw ValidationException::withMessages([
                    'instructor_id' => ['The instructor belongs to a different branch from the student.'],
                ]);
            }

            $vehicleId = $input['vehicle_id'] ?? null;
            if (($input['lesson_type'] ?? '') === 'practical' && ! $vehicleId) {
                throw ValidationException::withMessages([
                    'vehicle_id' => ['A practical lesson needs a vehicle.'],
                ]);
            }
            if ($vehicleId) {
                $vehicle = DrivingVehicle::query()
                    ->where('organization_id', $org->id)
                    ->whereKey($vehicleId)
                    ->lockForUpdate()
                    ->firstOrFail();
                $this->assertBranchAccess($user, $vehicle->branch_id);
                if (! $vehicle->bookable() && ($input['status'] ?? 'scheduled') !== 'cancelled') {
                    throw ValidationException::withMessages([
                        'vehicle_id' => ['This vehicle is under maintenance or otherwise unavailable.'],
                    ]);
                }
                if ($student->branch_id && $vehicle->branch_id && (int) $student->branch_id !== (int) $vehicle->branch_id) {
                    throw ValidationException::withMessages([
                        'vehicle_id' => ['The vehicle belongs to a different branch from the student.'],
                    ]);
                }
            }

            $clash = DrivingLesson::query()
                ->where('organization_id', $org->id)
                ->whereNotIn('status', ['cancelled'])
                ->when($ignoreId, fn ($query) => $query->where('id', '!=', $ignoreId))
                ->where('starts_at', '<', $end)
                ->where('ends_at', '>', $start)
                ->where(function ($query) use ($student, $instructor, $vehicleId) {
                    $query->where('student_id', $student->id)
                        ->orWhere('instructor_id', $instructor->id);
                    if ($vehicleId) {
                        $query->orWhere('vehicle_id', $vehicleId);
                    }
                })
                ->lockForUpdate()
                ->exists();
            if ($clash) {
                throw ValidationException::withMessages([
                    'starts_at' => ['That time overlaps another lesson for this student, instructor, or vehicle.'],
                ]);
            }

            $payload = [
                'organization_id' => $org->id,
                'branch_id' => $student->branch_id,
                'student_id' => $student->id,
                'enrolment_id' => $this->resolveEnrolmentId($org->id, $student->id, $input['enrolment_id'] ?? null),
                'instructor_id' => $instructor->id,
                'vehicle_id' => $vehicleId,
                'lesson_type' => $input['lesson_type'],
                'starts_at' => $start,
                'ends_at' => $end,
                'location' => $input['location'] ?? null,
                'notes' => $input['notes'] ?? null,
                'status' => $input['status'] ?? 'scheduled',
            ];

            if ($ignoreId) {
                $lesson = DrivingLesson::query()->where('organization_id', $org->id)->whereKey($ignoreId)->firstOrFail();
                $old = $lesson->getAttributes();
                $lesson->update($payload);
                $this->audit->logModel($user, 'update', $lesson, $old);
            } else {
                $lesson = DrivingLesson::query()->create($payload);
                $this->audit->logModel($user, 'create', $lesson);
            }

            $this->queueNotice($org->id, $student->id, 'lesson_confirmation', sprintf(
                'Lesson %s on %s with %s.',
                $lesson->lesson_type,
                $start->format('Y-m-d H:i'),
                $instructor->full_name,
            ), 'lesson', $lesson->id, $student->branch_id);

            return $lesson->fresh(['student', 'instructor', 'vehicle']);
        });
    }

    protected function resolveEnrolmentId(int $organizationId, int $studentId, mixed $requested): ?int
    {
        if ($requested !== null && $requested !== '') {
            $enrolment = DrivingEnrolment::query()
                ->where('organization_id', $organizationId)
                ->where('student_id', $studentId)
                ->whereKey((int) $requested)
                ->where('status', 'active')
                ->first();
            if (! $enrolment) {
                throw ValidationException::withMessages([
                    'enrolment_id' => ['Choose an active enrolment belonging to this student.'],
                ]);
            }

            return (int) $enrolment->id;
        }

        $active = DrivingEnrolment::query()
            ->where('organization_id', $organizationId)
            ->where('student_id', $studentId)
            ->where('status', 'active')
            ->orderByDesc('id')
            ->value('id');

        return $active ? (int) $active : null;
    }

    public function completeLesson(DrivingLesson $lesson, User $user, array $input): DrivingLesson
    {
        return DB::transaction(function () use ($lesson, $user, $input) {
            $locked = DrivingLesson::query()->whereKey($lesson->id)->lockForUpdate()->firstOrFail();
            $old = $locked->getAttributes();
            $status = $input['status'] ?? $locked->status;
            $locked->update([
                'status' => $status,
                'attendance' => $input['attendance'] ?? $locked->attendance,
                'outcome' => $input['outcome'] ?? $locked->outcome,
                'feedback' => $input['feedback'] ?? $locked->feedback,
                'start_odometer' => array_key_exists('start_odometer', $input) && $input['start_odometer'] !== null
                    ? (int) $input['start_odometer']
                    : $locked->start_odometer,
                'end_odometer' => array_key_exists('end_odometer', $input) && $input['end_odometer'] !== null
                    ? (int) $input['end_odometer']
                    : $locked->end_odometer,
            ]);
            if ($locked->end_odometer && $locked->vehicle_id) {
                DrivingVehicle::query()
                    ->whereKey($locked->vehicle_id)
                    ->where(function (Builder $query) use ($locked) {
                        $query->whereNull('odometer')->orWhere('odometer', '<', $locked->end_odometer);
                    })
                    ->update(['odometer' => $locked->end_odometer]);
            }
            if ($locked->enrolment_id) {
                $this->syncEnrolmentProgress((int) $locked->enrolment_id);
            }
            $wasCompleted = ($old['status'] ?? '') === 'completed';
            if ($status === 'completed' && ! $wasCompleted) {
                $this->consumeLessonCredit($locked);
            } elseif ($status !== 'completed' && $wasCompleted) {
                $this->releaseLessonCredit($locked);
            }
            if ($status === 'completed' && ! empty($input['skills']) && is_array($input['skills'])) {
                $this->recordSkillRating($locked, $input['skills']);
            }
            if (in_array($status, ['cancelled', 'no_show'], true) && ($old['status'] ?? '') !== $status) {
                $this->queueNotice($locked->organization_id, $locked->student_id, 'lesson_'.$status, 'Your lesson was marked '.$status.'.', 'lesson', $locked->id, $locked->branch_id);
            }
            $this->audit->logModel($user, 'update', $locked, $old);

            return $locked->fresh(['student', 'instructor', 'vehicle']);
        });
    }

    /**
     * @param  array<string, mixed>  $skills
     */
    protected function recordSkillRating(DrivingLesson $lesson, array $skills): void
    {
        $keys = ['vehicle_control', 'observation', 'manoeuvres', 'road_craft', 'confidence'];
        $scores = [];
        foreach ($keys as $key) {
            $value = (int) ($skills[$key] ?? 0);
            $scores[$key] = min(5, max(0, $value));
        }
        $rated = array_filter($scores, fn (int $value) => $value > 0);
        if ($rated === []) {
            return;
        }

        DrivingSkillRating::query()->updateOrCreate(
            ['lesson_id' => $lesson->id],
            [
                'organization_id' => $lesson->organization_id,
                'branch_id' => $lesson->branch_id,
                'student_id' => $lesson->student_id,
                'instructor_id' => $lesson->instructor_id,
                'rated_on' => ($lesson->starts_at ?? now())->toDateString(),
                ...$scores,
                'overall' => (int) round(array_sum($rated) / count($rated) / 5 * 100),
                'notes' => isset($skills['notes']) ? mb_substr((string) $skills['notes'], 0, 2000) : null,
            ],
        );
    }

    protected function syncEnrolmentProgress(int $enrolmentId): void
    {
        $enrolment = DrivingEnrolment::query()->whereKey($enrolmentId)->lockForUpdate()->first();
        if (! $enrolment) {
            return;
        }
        $completed = DrivingLesson::query()
            ->where('enrolment_id', $enrolment->id)
            ->where('status', 'completed')
            ->count();
        if ((int) $enrolment->lessons_completed !== (int) $completed) {
            $enrolment->update(['lessons_completed' => $completed]);
        }
    }

    /**
     * @return array{theory: int, practical: int, total: int}
     */
    public function creditBalances(int $studentId): array
    {
        $rows = DrivingLessonCredit::query()
            ->where('student_id', $studentId)
            ->groupBy('lesson_type')
            ->selectRaw('lesson_type, SUM(quantity) as balance')
            ->pluck('balance', 'lesson_type');

        return [
            'theory' => (int) ($rows['theory'] ?? 0),
            'practical' => (int) ($rows['practical'] ?? 0),
            'total' => (int) $rows->sum(),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function sellCredits(Organization $org, User $user, DrivingStudent $student, array $input): DrivingLessonCredit
    {
        return DB::transaction(function () use ($org, $user, $student, $input) {
            $this->lockOrganization($org->id);
            $locked = DrivingStudent::query()
                ->where('organization_id', $org->id)
                ->whereKey($student->id)
                ->lockForUpdate()
                ->firstOrFail();
            $this->assertBranchAccess($user, $locked->branch_id);

            $quantity = (int) $input['quantity'];
            $lessonType = (string) $input['lesson_type'];
            $unitPrice = round((float) ($input['unit_price'] ?? 0), 2);
            $amount = round($unitPrice * $quantity, 2);
            $occurredOn = $input['purchased_on'] ?? now()->toDateString();
            $label = $quantity.' '.$lessonType.' lesson '.($quantity === 1 ? 'credit' : 'credits');

            $invoice = null;
            if ($amount > 0) {
                $invoice = $this->createInvoice($org, $user, [
                    'student_id' => $locked->id,
                    'branch_id' => $locked->branch_id,
                    'kind' => 'credits',
                    'amount' => $amount,
                    'issued_on' => $occurredOn,
                    'notes' => $label,
                ]);
            }

            $credit = DrivingLessonCredit::query()->create([
                'organization_id' => $org->id,
                'branch_id' => $locked->branch_id,
                'student_id' => $locked->id,
                'invoice_id' => $invoice?->id,
                'kind' => 'purchase',
                'lesson_type' => $lessonType,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'amount' => $amount,
                'occurred_on' => $occurredOn,
                'notes' => $input['notes'] ?? $label,
                'created_by' => $user->id,
            ]);
            $this->audit->logModel($user, 'create', $credit);

            return $credit->load('invoice:id,invoice_number,amount,status');
        });
    }

    protected function consumeLessonCredit(DrivingLesson $lesson): void
    {
        $already = DrivingLessonCredit::query()
            ->where('lesson_id', $lesson->id)
            ->where('kind', 'usage')
            ->exists();
        if ($already) {
            return;
        }
        $balance = (int) DrivingLessonCredit::query()
            ->where('student_id', $lesson->student_id)
            ->where('lesson_type', $lesson->lesson_type)
            ->sum('quantity');
        if ($balance <= 0) {
            return;
        }
        DrivingLessonCredit::query()->create([
            'organization_id' => $lesson->organization_id,
            'branch_id' => $lesson->branch_id,
            'student_id' => $lesson->student_id,
            'enrolment_id' => $lesson->enrolment_id,
            'lesson_id' => $lesson->id,
            'kind' => 'usage',
            'lesson_type' => $lesson->lesson_type,
            'quantity' => -1,
            'unit_price' => 0,
            'amount' => 0,
            'occurred_on' => now()->toDateString(),
            'notes' => 'Consumed by lesson #'.$lesson->id,
        ]);
    }

    protected function releaseLessonCredit(DrivingLesson $lesson): void
    {
        DrivingLessonCredit::query()
            ->where('lesson_id', $lesson->id)
            ->where('kind', 'usage')
            ->delete();
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function enrol(Organization $org, User $user, array $input): DrivingEnrolment
    {
        return DB::transaction(function () use ($org, $user, $input) {
            $this->lockOrganization($org->id);
            $student = DrivingStudent::query()->where('organization_id', $org->id)->whereKey($input['student_id'])->lockForUpdate()->firstOrFail();
            $this->assertBranchAccess($user, $student->branch_id);
            $course = DrivingCourse::query()->where('organization_id', $org->id)->whereKey($input['course_id'])->where('is_active', true)->firstOrFail();
            if ($course->branch_id && $student->branch_id && (int) $course->branch_id !== (int) $student->branch_id) {
                throw ValidationException::withMessages([
                    'course_id' => ['This course is not offered at the student’s branch.'],
                ]);
            }
            $package = null;
            if (! empty($input['package_id'])) {
                $package = DrivingCoursePackage::query()
                    ->where('organization_id', $org->id)
                    ->where('course_id', $course->id)
                    ->whereKey($input['package_id'])
                    ->where('is_active', true)
                    ->first();
                if (! $package) {
                    throw ValidationException::withMessages([
                        'package_id' => ['Choose a package that belongs to this course.'],
                    ]);
                }
            }
            $alreadyEnrolled = DrivingEnrolment::query()
                ->where('organization_id', $org->id)
                ->where('student_id', $student->id)
                ->where('course_id', $course->id)
                ->where('package_id', $package?->id)
                ->where('status', 'active')
                ->exists();
            if ($alreadyEnrolled) {
                throw ValidationException::withMessages([
                    'course_id' => ['This student is already enrolled on that course and package.'],
                ]);
            }
            $price = $package ? $package->price : $course->price;
            $registrationFee = $package ? $package->registration_fee : $course->registration_fee;
            $lessonsRequired = $package
                ? (int) $package->theory_lessons + (int) $package->practical_lessons
                : (int) $course->theory_lessons + (int) $course->practical_lessons;
            $enrolment = DrivingEnrolment::query()->create([
                'organization_id' => $org->id,
                'branch_id' => $student->branch_id,
                'student_id' => $student->id,
                'course_id' => $course->id,
                'package_id' => $package?->id,
                'status' => 'active',
                'enrolled_on' => $input['enrolled_on'] ?? now()->toDateString(),
                'price' => $price,
                'registration_fee' => $registrationFee,
                'lessons_required' => $lessonsRequired,
                'lessons_completed' => 0,
            ]);
            $this->audit->logModel($user, 'create', $enrolment);
            $offer = $package ? $course->name.' · '.$package->name : $course->name;
            if ((float) $price > 0) {
                $this->createInvoice($org, $user, [
                    'student_id' => $student->id,
                    'enrolment_id' => $enrolment->id,
                    'branch_id' => $student->branch_id,
                    'kind' => 'course',
                    'amount' => $price,
                    'discount' => 0,
                    'issued_on' => $enrolment->enrolled_on->toDateString(),
                    'notes' => $offer,
                ]);
            }
            if ((float) $registrationFee > 0) {
                $this->createInvoice($org, $user, [
                    'student_id' => $student->id,
                    'enrolment_id' => $enrolment->id,
                    'branch_id' => $student->branch_id,
                    'kind' => 'registration',
                    'amount' => $registrationFee,
                    'discount' => 0,
                    'issued_on' => $enrolment->enrolled_on->toDateString(),
                    'notes' => 'Registration fee',
                ]);
            }

            return $enrolment->load(['course', 'package']);
        });
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function createInvoice(Organization $org, User $user, array $input): DrivingInvoice
    {
        $discount = round((float) ($input['discount'] ?? 0), 2);
        if ($discount > 0 && ! $user->is_admin && ! $user->is_super_admin) {
            throw ValidationException::withMessages([
                'discount' => ['Only an administrator can apply a discount.'],
            ]);
        }
        $amount = round((float) $input['amount'], 2);
        if ($discount > $amount) {
            throw ValidationException::withMessages([
                'discount' => ['The discount cannot be larger than the invoice amount.'],
            ]);
        }
        $this->assertBranchAccess($user, isset($input['branch_id']) ? (int) $input['branch_id'] : null);
        if (! empty($input['enrolment_id'])) {
            $belongs = DrivingEnrolment::query()
                ->where('organization_id', $org->id)
                ->where('student_id', $input['student_id'])
                ->whereKey($input['enrolment_id'])
                ->exists();
            if (! $belongs) {
                throw ValidationException::withMessages([
                    'enrolment_id' => ['Choose an enrolment that belongs to this student.'],
                ]);
            }
        }

        return DB::transaction(function () use ($org, $user, $input, $discount, $amount) {
            $this->lockOrganization($org->id);
            $invoice = DrivingInvoice::query()->create([
                'organization_id' => $org->id,
                'branch_id' => $input['branch_id'] ?? null,
                'student_id' => $input['student_id'],
                'enrolment_id' => $input['enrolment_id'] ?? null,
                'invoice_number' => $this->nextNumber(DrivingInvoice::class, $org->id, 'invoice_number', 'INV-'),
                'kind' => $input['kind'] ?? 'course',
                'amount' => $amount,
                'discount' => $discount,
                'status' => 'open',
                'issued_on' => $input['issued_on'] ?? now()->toDateString(),
                'notes' => $input['notes'] ?? null,
            ]);
            $this->audit->logModel($user, 'create', $invoice);

            return $invoice;
        });
    }

    /**
     * Staff-recorded receipt. M-Pesa is not marked provider-confirmed here.
     *
     * @param  array<string, mixed>  $input
     */
    public function takePayment(Organization $org, User $user, array $input): DrivingPayment
    {
        return DB::transaction(function () use ($org, $user, $input) {
            $invoice = DrivingInvoice::query()
                ->where('organization_id', $org->id)
                ->whereKey($input['invoice_id'])
                ->lockForUpdate()
                ->firstOrFail();
            $this->assertBranchAccess($user, $invoice->branch_id);
            if ($invoice->status === 'void') {
                throw ValidationException::withMessages([
                    'invoice_id' => ['This invoice is void.'],
                ]);
            }
            $reference = trim((string) ($input['reference'] ?? ''));
            if ($reference !== '') {
                $duplicate = DrivingPayment::query()
                    ->where('invoice_id', $invoice->id)
                    ->where('reference', $reference)
                    ->lockForUpdate()
                    ->exists();
                if ($duplicate) {
                    throw ValidationException::withMessages([
                        'reference' => ['This payment reference is already recorded on the invoice.'],
                    ]);
                }
            }
            $amount = round((float) $input['amount'], 2);
            if ($amount <= 0) {
                throw ValidationException::withMessages([
                    'amount' => ['Enter an amount greater than zero.'],
                ]);
            }
            $outstanding = $this->invoiceOutstanding($invoice);
            if ($amount - $outstanding > 0.009) {
                throw ValidationException::withMessages([
                    'amount' => ['The amount is more than the outstanding balance of KSh '.number_format($outstanding, 2).'.'],
                ]);
            }
            $payment = DrivingPayment::query()->create([
                'organization_id' => $org->id,
                'branch_id' => $invoice->branch_id,
                'invoice_id' => $invoice->id,
                'student_id' => $invoice->student_id,
                'amount' => $amount,
                'method' => $input['method'],
                'reference' => $reference !== '' ? $reference : null,
                'received_on' => $input['received_on'] ?? now()->toDateString(),
                'received_by' => $user->id,
                'provider_confirmed' => false,
            ]);
            $this->refreshInvoiceStatus($invoice);
            $this->audit->logModel($user, 'create', $payment);
            $this->queueNotice($org->id, $invoice->student_id, 'payment_receipt', sprintf(
                'Receipt %s for KSh %s. This is a staff-recorded receipt.',
                $payment->id,
                number_format($amount, 2),
            ), 'payment', $payment->id, $invoice->branch_id);

            return $payment;
        });
    }

    public function refund(Organization $org, User $user, DrivingPayment $payment, float $amount, string $reason): DrivingRefund
    {
        if (! $user->is_admin && ! $user->is_super_admin) {
            throw ValidationException::withMessages([
                'amount' => ['Only an administrator can authorise a refund.'],
            ]);
        }

        return DB::transaction(function () use ($org, $user, $payment, $amount, $reason) {
            $locked = DrivingPayment::query()->where('organization_id', $org->id)->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $invoiceBranch = DrivingInvoice::query()->whereKey($locked->invoice_id)->value('branch_id');
            $this->assertBranchAccess($user, $invoiceBranch !== null ? (int) $invoiceBranch : null);
            $already = (float) $locked->refunds()->sum('amount');
            $left = round((float) $locked->amount - $already, 2);
            if ($amount <= 0 || $amount - $left > 0.009) {
                throw ValidationException::withMessages([
                    'amount' => ['The refund cannot be more than the KSh '.number_format($left, 2).' still on this receipt.'],
                ]);
            }
            $refund = DrivingRefund::query()->create([
                'organization_id' => $org->id,
                'branch_id' => $invoiceBranch !== null ? (int) $invoiceBranch : null,
                'payment_id' => $locked->id,
                'amount' => round($amount, 2),
                'reason' => $reason,
                'authorized_by' => $user->id,
                'refunded_on' => now()->toDateString(),
            ]);
            $invoice = DrivingInvoice::query()->whereKey($locked->invoice_id)->lockForUpdate()->first();
            if ($invoice) {
                $this->refreshInvoiceStatus($invoice);
            }
            $this->audit->logModel($user, 'create', $refund);

            return $refund;
        });
    }

    public function invoiceOutstanding(DrivingInvoice $invoice): float
    {
        $map = $this->invoiceOutstandingsById([$invoice]);

        return $map[(int) $invoice->id] ?? 0.0;
    }

    /**
     * Batch invoice outstanding amounts (avoids N+1 payment/refund sums).
     *
     * @param  iterable<DrivingInvoice>  $invoices
     * @return array<int, float> invoice_id => outstanding
     */
    public function invoiceOutstandingsById(iterable $invoices): array
    {
        $rows = collect($invoices)->filter()->values();
        if ($rows->isEmpty()) {
            return [];
        }

        $invoiceIds = $rows->map(fn (DrivingInvoice $invoice) => (int) $invoice->id)->all();
        $paidByInvoice = DrivingPayment::query()
            ->whereIn('invoice_id', $invoiceIds)
            ->selectRaw('invoice_id, SUM(amount) as total')
            ->groupBy('invoice_id')
            ->pluck('total', 'invoice_id');
        $refundedByInvoice = DrivingRefund::query()
            ->whereIn(
                'payment_id',
                DrivingPayment::query()->whereIn('invoice_id', $invoiceIds)->select('id')
            )
            ->join('driving_payments', 'driving_payments.id', '=', 'driving_refunds.payment_id')
            ->selectRaw('driving_payments.invoice_id as invoice_id, SUM(driving_refunds.amount) as total')
            ->groupBy('driving_payments.invoice_id')
            ->pluck('total', 'invoice_id');

        $out = [];
        foreach ($rows as $invoice) {
            $id = (int) $invoice->id;
            $out[$id] = round(max(0, DrivingScheduleRules::outstanding(
                $invoice->netAmount(),
                (float) ($paidByInvoice[$id] ?? 0),
                (float) ($refundedByInvoice[$id] ?? 0),
            )), 2);
        }

        return $out;
    }

    public function studentBalance(int $studentId): float
    {
        $balances = $this->studentBalancesForIds([$studentId]);

        return $balances[$studentId] ?? 0.0;
    }

    /**
     * @param  list<int>  $studentIds
     * @return array<int, float> student_id => outstanding
     */
    public function studentBalancesForIds(array $studentIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $studentIds)));
        $ids = array_values(array_filter($ids, fn ($id) => $id > 0));
        if ($ids === []) {
            return [];
        }

        $invoices = DrivingInvoice::query()
            ->whereIn('student_id', $ids)
            ->where('status', '!=', 'void')
            ->get(['id', 'student_id', 'amount', 'discount']);
        $byInvoice = $this->invoiceOutstandingsById($invoices);
        $balances = array_fill_keys($ids, 0.0);
        foreach ($invoices as $invoice) {
            $sid = (int) $invoice->student_id;
            $balances[$sid] = round(($balances[$sid] ?? 0) + ($byInvoice[(int) $invoice->id] ?? 0), 2);
        }

        return $balances;
    }

    public function organizationOutstanding(int $organizationId, ?int $branchId = null): float
    {
        $invoices = DrivingInvoice::query()
            ->where('organization_id', $organizationId)
            ->when($branchId !== null, fn ($query) => $query->where('branch_id', $branchId))
            ->where('status', 'open')
            ->get(['id', 'amount', 'discount']);

        return round(array_sum($this->invoiceOutstandingsById($invoices)), 2);
    }

    /**
     * Payments-screen analytics: collections trend, invoice ageing and the
     * recent M-Pesa feed. A staff-recorded M-Pesa reference only becomes
     * provider-confirmed once a callback matches it.
     */
    public function feesOverview(User $user, Request $request, int $organizationId): array
    {
        $start = now()->startOfMonth()->subMonths(5);

        $collectedByMonth = $this->scopedPayments($user, $request)
            ->whereDate('received_on', '>=', $start->toDateString())
            ->selectRaw("DATE_FORMAT(received_on, '%Y-%m') as bucket, SUM(amount) as amount")
            ->groupBy('bucket')
            ->pluck('amount', 'bucket');

        $refundedByMonth = $this->scopedRefunds($user, $request)
            ->whereDate('refunded_on', '>=', $start->toDateString())
            ->selectRaw("DATE_FORMAT(refunded_on, '%Y-%m') as bucket, SUM(amount) as amount")
            ->groupBy('bucket')
            ->pluck('amount', 'bucket');

        $collections = [];
        for ($cursor = $start->copy(); $cursor->lte(now()); $cursor->addMonth()) {
            $key = $cursor->format('Y-m');
            $collections[] = [
                'month' => $key,
                'label' => $cursor->format('M'),
                'collected' => round((float) ($collectedByMonth[$key] ?? 0), 2),
                'refunded' => round((float) ($refundedByMonth[$key] ?? 0), 2),
            ];
        }

        $openInvoices = $this->scoped(DrivingInvoice::query(), $user, $request)
            ->where('status', 'open')
            ->get(['id', 'branch_id', 'amount', 'discount', 'issued_on']);
        $outstanding = $this->invoiceOutstandingsById($openInvoices);
        $buckets = [
            '0–30 days' => ['bucket' => '0–30 days', 'count' => 0, 'amount' => 0.0],
            '31–60 days' => ['bucket' => '31–60 days', 'count' => 0, 'amount' => 0.0],
            '60+ days' => ['bucket' => '60+ days', 'count' => 0, 'amount' => 0.0],
        ];
        $oldest = 0;
        foreach ($openInvoices as $invoice) {
            $left = (float) ($outstanding[(int) $invoice->id] ?? 0);
            if ($left <= 0.009) {
                continue;
            }
            $age = $invoice->issued_on ? (int) $invoice->issued_on->startOfDay()->diffInDays(now()->startOfDay()) : 0;
            $oldest = max($oldest, $age);
            $bucket = $age <= 30 ? '0–30 days' : ($age <= 60 ? '31–60 days' : '60+ days');
            $buckets[$bucket]['count']++;
            $buckets[$bucket]['amount'] = round($buckets[$bucket]['amount'] + $left, 2);
        }

        $mpesa = $this->scopedPayments($user, $request)
            ->where('method', 'mpesa')
            ->with(['student:id,student_number,full_name', 'invoice:id,invoice_number'])
            ->latest('received_on')
            ->latest('id')
            ->limit(12)
            ->get()
            ->map(fn (DrivingPayment $payment) => [
                'id' => (int) $payment->id,
                'amount' => (float) $payment->amount,
                'reference' => $payment->reference,
                'received_on' => $payment->received_on?->toDateString(),
                'provider_confirmed' => (bool) $payment->provider_confirmed,
                'student' => $payment->student?->full_name,
                'student_id' => (int) $payment->student_id,
                'invoice' => $payment->invoice?->invoice_number,
            ])
            ->values()
            ->all();

        $monthRefunds = $this->scopedRefunds($user, $request)
            ->whereBetween('refunded_on', [now()->startOfMonth()->toDateString(), now()->endOfMonth()->toDateString()])
            ->selectRaw('count(*) as count, SUM(amount) as amount')
            ->first();

        return [
            'collections' => $collections,
            'aging' => array_values($buckets),
            'oldest_days' => $oldest,
            'mpesa' => $mpesa,
            'refunds_month' => [
                'count' => (int) ($monthRefunds->count ?? 0),
                'amount' => round((float) ($monthRefunds->amount ?? 0), 2),
            ],
        ];
    }

    protected function refreshInvoiceStatus(DrivingInvoice $invoice): void
    {
        $left = $this->invoiceOutstanding($invoice->fresh());
        $invoice->update(['status' => $left <= 0.009 ? 'paid' : 'open']);
    }

    public function queueNotice(
        int $organizationId,
        ?int $studentId,
        string $template,
        string $body,
        ?string $subjectType = null,
        ?int $subjectId = null,
        ?int $branchId = null,
    ): DrivingNotification {
        if ($branchId === null && $studentId) {
            $value = DrivingStudent::query()->whereKey($studentId)->value('branch_id');
            $branchId = $value !== null ? (int) $value : null;
        }

        return DrivingNotification::query()->create([
            'organization_id' => $organizationId,
            'branch_id' => $branchId,
            'student_id' => $studentId,
            'template' => $template,
            'channel' => 'sms',
            'status' => 'queued',
            'body' => $body,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
        ]);
    }

    /** True when Africa's Talking credentials and the sender ID are all in place. */
    public function messagingReady(Organization $organization): bool
    {
        $settings = NotificationSettingsResolver::forOrganization($organization);

        return ! empty($settings['sms_enabled'])
            && trim((string) ($settings['africas_talking_username'] ?? '')) !== ''
            && trim((string) ($settings['africas_talking_api_key'] ?? '')) !== ''
            && trim((string) ($settings['africas_talking_sender_id'] ?? '')) !== '';
    }

    public function dispatchNotice(Organization $organization, DrivingNotification $notice): bool
    {
        $notice->loadMissing('student:id,phone');
        $phone = trim((string) ($notice->student?->phone ?? ''));

        if ($phone === '') {
            $notice->forceFill(['status' => 'failed', 'sent_at' => null])->save();

            return false;
        }

        $sent = app(AfricasTalkingSmsService::class)->send($organization, $phone, (string) $notice->body);
        $notice->forceFill([
            'status' => $sent ? 'sent' : 'failed',
            'sent_at' => $sent ? now() : null,
        ])->save();

        return $sent;
    }

    /**
     * Send queued SMS notices through Africa's Talking. When messaging is not
     * configured the rows stay queued so they can be sent after setup.
     *
     * @return array{sent: int, failed: int, ready: bool}
     */
    public function dispatchQueuedNotices(Organization $organization, int $limit = 100, ?int $branchId = null): array
    {
        if (! $this->messagingReady($organization)) {
            return ['sent' => 0, 'failed' => 0, 'ready' => false];
        }

        $sent = 0;
        $failed = 0;

        DrivingNotification::query()
            ->where('organization_id', $organization->id)
            ->where('status', 'queued')
            ->where('channel', 'sms')
            ->when($branchId !== null, fn (Builder $query) => $query->where('branch_id', $branchId))
            ->with('student:id,phone')
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->each(function (DrivingNotification $notice) use ($organization, &$sent, &$failed) {
                $this->dispatchNotice($organization, $notice) ? $sent++ : $failed++;
            });

        return ['sent' => $sent, 'failed' => $failed, 'ready' => true];
    }

    public function queuedNoticeCount(Organization $organization, ?int $branchId = null): int
    {
        return DrivingNotification::query()
            ->where('organization_id', $organization->id)
            ->where('status', 'queued')
            ->when($branchId !== null, fn (Builder $query) => $query->where('branch_id', $branchId))
            ->count();
    }

    /**
     * @return array<string, mixed>
     */
    public function dashboard(User $user, Request $request, int $organizationId): array
    {
        $from = Carbon::parse($request->input('from', now()->toDateString()))->startOfDay();
        $to = Carbon::parse($request->input('to', now()->toDateString()))->endOfDay();
        $branchId = $this->branchFilterId($user, $request);
        $students = $this->scoped(DrivingStudent::query(), $user, $request);
        $lessons = $this->scoped(DrivingLesson::query(), $user, $request);
        $payments = $this->scopedPayments($user, $request);

        $todayLessons = (clone $lessons)->whereBetween('starts_at', [now()->startOfDay(), now()->endOfDay()]);
        $revenue = (float) (clone $payments)->whereDate('received_on', now()->toDateString())->sum('amount');
        $refunds = (float) $this->scopedRefunds($user, $request)->whereDate('refunded_on', now()->toDateString())->sum('amount');

        $balance = $this->organizationOutstanding($organizationId, $branchId);
        $lessonsTodayPending = (clone $todayLessons)
            ->whereIn('status', ['scheduled', 'confirmed', 'in_progress'])
            ->count();
        $openInvoiceCount = $this->scoped(DrivingInvoice::query(), $user, $request)
            ->where('status', 'open')
            ->count();
        $vehiclesDue = $this->scoped(DrivingVehicle::query(), $user, $request)
            ->where('status', '!=', 'inactive')
            ->where(function ($query) {
                $query->whereDate('insurance_expires_on', '<=', now()->addDays(14)->toDateString())
                    ->orWhereDate('inspection_expires_on', '<=', now()->addDays(14)->toDateString())
                    ->orWhere('status', 'maintenance');
            })
            ->count();

        $lessonsTodayCount = (clone $todayLessons)->whereNotIn('status', ['cancelled'])->count();
        $lessonsCompletedToday = (clone $todayLessons)->where('status', 'completed')->count();
        $lessonsNoShowToday = (clone $todayLessons)->where('status', 'no_show')->count();
        $lessonsCancelledToday = (clone $todayLessons)->where('status', 'cancelled')->count();

        $monthStart = now()->startOfMonth();
        $monthEnd = now()->endOfMonth();
        $monthRevenue = (float) (clone $payments)->whereBetween('received_on', [$monthStart->toDateString(), $monthEnd->toDateString()])->sum('amount');
        $monthRefunds = (float) $this->scopedRefunds($user, $request)
            ->whereBetween('refunded_on', [$monthStart->toDateString(), $monthEnd->toDateString()])
            ->sum('amount');
        $monthEnrolments = $this->scoped(DrivingEnrolment::query(), $user, $request)
            ->whereBetween('enrolled_on', [$monthStart->toDateString(), $monthEnd->toDateString()])
            ->count();

        // Retention signal: active students with nothing booked ahead.
        $upcomingStudentIds = (clone $lessons)
            ->where('starts_at', '>=', now())
            ->whereNotIn('status', ['cancelled', 'completed', 'no_show'])
            ->distinct()
            ->pluck('student_id');
        $studentsWithoutUpcoming = (clone $students)
            ->where('status', 'active')
            ->whereNotIn('id', $upcomingStudentIds)
            ->count();

        $instructorPerformance = (clone $lessons)
            ->where('starts_at', '>=', now()->subDays(30)->startOfDay())
            ->selectRaw("instructor_id, count(*) as lessons, sum(case when status = 'completed' then 1 else 0 end) as completed, sum(case when status = 'no_show' then 1 else 0 end) as no_shows")
            ->groupBy('instructor_id')
            ->with('instructor:id,instructor_number,full_name')
            ->get()
            ->map(function ($row) {
                $total = (int) $row->lessons;
                $completed = (int) $row->completed;

                return [
                    'instructor_id' => (int) $row->instructor_id,
                    'instructor' => $row->instructor?->full_name,
                    'instructor_number' => $row->instructor?->instructor_number,
                    'lessons' => $total,
                    'completed' => $completed,
                    'no_shows' => (int) $row->no_shows,
                    'completion_rate' => $total > 0 ? (int) round(($completed / $total) * 100) : 0,
                ];
            })
            ->sortByDesc('completed')
            ->values()
            ->take(8)
            ->all();

        $ratingRows = DrivingSkillRating::query()
            ->where('organization_id', $organizationId)
            ->whereIn('instructor_id', array_column($instructorPerformance, 'instructor_id'))
            ->groupBy('instructor_id')
            ->selectRaw('instructor_id, avg(overall) as rating, count(*) as ratings')
            ->get()
            ->keyBy('instructor_id');
        $instructorPerformance = array_map(function (array $row) use ($ratingRows) {
            $rating = $ratingRows->get($row['instructor_id']);
            $row['rating'] = $rating ? round((float) $rating->rating / 20, 1) : null;
            $row['ratings'] = $rating ? (int) $rating->ratings : 0;

            return $row;
        }, $instructorPerformance);

        $instructorsDue = $this->scoped(DrivingInstructor::query(), $user, $request)
            ->where('status', 'active')
            ->whereNotNull('licence_expires_on')
            ->whereDate('licence_expires_on', '<=', now()->addDays(45)->toDateString())
            ->orderBy('licence_expires_on')
            ->get(['id', 'branch_id', 'full_name', 'instructor_number', 'licence_expires_on'])
            ->map(fn (DrivingInstructor $instructor) => [
                'id' => (int) $instructor->id,
                'name' => $instructor->full_name,
                'number' => $instructor->instructor_number,
                'licence_expires_on' => $instructor->licence_expires_on?->toDateString(),
                'days_left' => $instructor->licence_expires_on
                    ? (int) round(($instructor->licence_expires_on->startOfDay()->getTimestamp() - now()->startOfDay()->getTimestamp()) / 86400)
                    : null,
            ])
            ->values()
            ->all();

        $permitsExpiring = (clone $students)
            ->where('status', 'active')
            ->whereNotNull('learner_permit_expires_on')
            ->whereDate('learner_permit_expires_on', '<=', now()->addDays(30)->toDateString())
            ->count();

        $complianceDue = $this->scoped(DrivingVehicle::query(), $user, $request)
            ->where('status', '!=', 'inactive')
            ->where(function ($query) {
                $query->whereDate('insurance_expires_on', '<=', now()->addDays(45)->toDateString())
                    ->orWhereDate('inspection_expires_on', '<=', now()->addDays(45)->toDateString());
            })
            ->get(['id', 'branch_id', 'registration_number', 'make', 'model', 'insurance_expires_on', 'inspection_expires_on', 'status'])
            ->sortBy(function (DrivingVehicle $vehicle) {
                $dates = array_filter([
                    $vehicle->insurance_expires_on?->toDateString(),
                    $vehicle->inspection_expires_on?->toDateString(),
                ]);

                return $dates === [] ? '9999-12-31' : min($dates);
            })
            ->values()
            ->take(6)
            ->all();

        return [
            'active_students' => (clone $students)->where('status', 'active')->count(),
            'new_students' => (clone $students)->whereBetween('registered_on', [$from->toDateString(), $to->toDateString()])->count(),
            'lessons_today' => $lessonsTodayCount,
            'lessons_completed' => (clone $lessons)->where('status', 'completed')->whereBetween('starts_at', [$from, $to])->count(),
            'lessons_completed_today' => $lessonsCompletedToday,
            'lessons_no_shows_today' => $lessonsNoShowToday,
            'lessons_cancelled_today' => $lessonsCancelledToday,
            'lessons_completion_rate_today' => $lessonsTodayCount > 0
                ? (int) round(($lessonsCompletedToday / $lessonsTodayCount) * 100)
                : null,
            'instructors_available' => $this->scoped(DrivingInstructor::query(), $user, $request)->where('status', 'active')->count(),
            'vehicles_available' => $this->scoped(DrivingVehicle::query(), $user, $request)->where('status', 'available')->count(),
            'revenue_collected_today' => round($revenue - $refunds, 2),
            'revenue_this_month' => round($monthRevenue - $monthRefunds, 2),
            'enrolments_this_month' => $monthEnrolments,
            'outstanding_balances' => round($balance, 2),
            'attention' => [
                'lessons_pending_today' => $lessonsTodayPending,
                'open_invoices' => $openInvoiceCount,
                'vehicles_attention' => $vehiclesDue,
                'students_without_upcoming_lesson' => $studentsWithoutUpcoming,
                'permits_expiring' => $permitsExpiring,
                'instructors_licences_due' => count($instructorsDue),
            ],
            'upcoming_lessons' => (clone $lessons)->with(['student:id,full_name', 'instructor:id,full_name'])
                ->where('starts_at', '>=', now())
                ->whereNotIn('status', ['cancelled', 'completed', 'no_show'])
                ->orderBy('starts_at')
                ->limit(8)
                ->get(),
            'upcoming_assessments' => $this->scopedViaStudent(DrivingAssessment::query(), $user, $request)
                ->whereDate('assessed_on', '>=', now()->toDateString())
                ->orderBy('assessed_on')
                ->limit(8)
                ->get(),
            'recent_payments' => (clone $payments)
                ->latest('id')
                ->limit(8)
                ->get(),
            'revenue_trend' => $this->revenueTrend($organizationId, $branchId),
            'enrolment_trend' => $this->scoped(DrivingEnrolment::query(), $user, $request)
                ->where('enrolled_on', '>=', now()->subDays(30)->toDateString())
                ->selectRaw('enrolled_on as day, count(*) as total')
                ->groupBy('enrolled_on')
                ->orderBy('enrolled_on')
                ->get(),
            'instructor_performance' => $instructorPerformance,
            'instructors_compliance_due' => $instructorsDue,
            'compliance_due' => $complianceDue,
            'by_branch' => $this->branchSummaries($user, $organizationId, $branchId),
        ];
    }

    /**
     * Per-branch headline numbers for head-office users viewing the whole school.
     *
     * @return list<array<string, mixed>>|null
     */
    protected function branchSummaries(User $user, int $organizationId, ?int $branchId): ?array
    {
        if (! $this->access->isOrgWide($user) || $branchId !== null) {
            return null;
        }

        $todayStart = now()->startOfDay();
        $todayEnd = now()->endOfDay();

        return Branch::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->orderBy('branch_name')
            ->get(['id', 'branch_name', 'branch_code'])
            ->map(function (Branch $branch) use ($organizationId, $todayStart, $todayEnd) {
                $payments = (float) DrivingPayment::query()
                    ->where('organization_id', $organizationId)
                    ->where('branch_id', $branch->id)
                    ->whereDate('received_on', now()->toDateString())
                    ->sum('amount');
                $refunds = (float) DrivingRefund::query()
                    ->where('organization_id', $organizationId)
                    ->where('branch_id', $branch->id)
                    ->whereDate('refunded_on', now()->toDateString())
                    ->sum('amount');

                return [
                    'id' => (int) $branch->id,
                    'name' => $branch->branch_name,
                    'code' => $branch->branch_code,
                    'active_students' => DrivingStudent::query()
                        ->where('organization_id', $organizationId)
                        ->where('branch_id', $branch->id)
                        ->where('status', 'active')
                        ->count(),
                    'lessons_today' => DrivingLesson::query()
                        ->where('organization_id', $organizationId)
                        ->where('branch_id', $branch->id)
                        ->whereBetween('starts_at', [$todayStart, $todayEnd])
                        ->whereNotIn('status', ['cancelled'])
                        ->count(),
                    'vehicles_available' => DrivingVehicle::query()
                        ->where('organization_id', $organizationId)
                        ->where('branch_id', $branch->id)
                        ->where('status', 'available')
                        ->count(),
                    'revenue_collected_today' => round($payments - $refunds, 2),
                    'outstanding_balances' => $this->organizationOutstanding($organizationId, (int) $branch->id),
                ];
            })
            ->all();
    }

    /**
     * Branch-level comparison for the selected report period.
     *
     * @return list<array<string, mixed>>
     */
    public function branchComparison(User $user, int $organizationId, string $from, string $to): array
    {
        $fromDate = Carbon::parse($from)->startOfDay();
        $toDate = Carbon::parse($to)->endOfDay();

        return $this->branches($user, $organizationId)
            ->map(function (Branch $branch) use ($organizationId, $fromDate, $toDate) {
                $payments = (float) DrivingPayment::query()
                    ->where('organization_id', $organizationId)
                    ->where('branch_id', $branch->id)
                    ->whereBetween('received_on', [$fromDate->toDateString(), $toDate->toDateString()])
                    ->sum('amount');
                $refunds = (float) DrivingRefund::query()
                    ->where('organization_id', $organizationId)
                    ->where('branch_id', $branch->id)
                    ->whereBetween('refunded_on', [$fromDate->toDateString(), $toDate->toDateString()])
                    ->sum('amount');

                return [
                    'branch' => $branch->branch_name,
                    'active_students' => DrivingStudent::query()
                        ->where('organization_id', $organizationId)
                        ->where('branch_id', $branch->id)
                        ->where('status', 'active')
                        ->count(),
                    'enrolments' => DrivingEnrolment::query()
                        ->where('organization_id', $organizationId)
                        ->where('branch_id', $branch->id)
                        ->whereBetween('enrolled_on', [$fromDate->toDateString(), $toDate->toDateString()])
                        ->count(),
                    'lessons' => DrivingLesson::query()
                        ->where('organization_id', $organizationId)
                        ->where('branch_id', $branch->id)
                        ->whereBetween('starts_at', [$fromDate, $toDate])
                        ->whereNotIn('status', ['cancelled'])
                        ->count(),
                    'collected' => round($payments - $refunds, 2),
                    'outstanding' => round($this->organizationOutstanding($organizationId, (int) $branch->id), 2),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Multi-branch overview for the Branches screen: one row per branch the
     * signed-in user can work with, with period activity, money and compliance.
     *
     * @return array{from: string, to: string, branches: list<array<string, mixed>>, totals: array<string, mixed>}
     */
    public function branchPerformance(User $user, int $organizationId, string $from, string $to): array
    {
        $fromDate = Carbon::parse($from)->startOfDay();
        $toDate = Carbon::parse($to)->endOfDay();
        $fromDay = $fromDate->toDateString();
        $toDay = $toDate->toDateString();

        $branches = $this->branches($user, $organizationId);
        $branchIds = $branches->pluck('id')->map(fn ($id) => (int) $id)->all();

        $students = DrivingStudent::query()
            ->where('organization_id', $organizationId)
            ->whereIn('branch_id', $branchIds)
            ->where('status', 'active')
            ->selectRaw('branch_id, COUNT(*) as total')
            ->groupBy('branch_id')
            ->pluck('total', 'branch_id');

        $enrolments = DrivingEnrolment::query()
            ->where('organization_id', $organizationId)
            ->whereIn('branch_id', $branchIds)
            ->whereBetween('enrolled_on', [$fromDay, $toDay])
            ->selectRaw('branch_id, COUNT(*) as total')
            ->groupBy('branch_id')
            ->pluck('total', 'branch_id');

        $lessons = DrivingLesson::query()
            ->where('organization_id', $organizationId)
            ->whereIn('branch_id', $branchIds)
            ->whereBetween('starts_at', [$fromDate, $toDate])
            ->whereNotIn('status', ['cancelled'])
            ->selectRaw("branch_id, COUNT(*) as total, SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed")
            ->groupBy('branch_id')
            ->get()
            ->keyBy('branch_id');

        $instructors = DrivingInstructor::query()
            ->where('organization_id', $organizationId)
            ->whereIn('branch_id', $branchIds)
            ->whereNotIn('status', ['inactive'])
            ->selectRaw('branch_id, COUNT(*) as total')
            ->groupBy('branch_id')
            ->pluck('total', 'branch_id');

        $soon = now()->addDays(14)->toDateString();
        $vehicles = DrivingVehicle::query()
            ->where('organization_id', $organizationId)
            ->whereIn('branch_id', $branchIds)
            ->whereNotIn('status', ['inactive'])
            ->selectRaw("branch_id, COUNT(*) as total,
                SUM(CASE WHEN status = 'available' THEN 1 ELSE 0 END) as available,
                SUM(CASE WHEN (insurance_expires_on IS NOT NULL AND insurance_expires_on <= ?)
                    OR (inspection_expires_on IS NOT NULL AND inspection_expires_on <= ?)
                    THEN 1 ELSE 0 END) as compliance_due", [$soon, $soon])
            ->groupBy('branch_id')
            ->get()
            ->keyBy('branch_id');

        $payments = DrivingPayment::query()
            ->where('organization_id', $organizationId)
            ->whereIn('branch_id', $branchIds)
            ->whereBetween('received_on', [$fromDay, $toDay])
            ->selectRaw('branch_id, SUM(amount) as total')
            ->groupBy('branch_id')
            ->pluck('total', 'branch_id');

        $refunds = DrivingRefund::query()
            ->where('organization_id', $organizationId)
            ->whereIn('branch_id', $branchIds)
            ->whereBetween('refunded_on', [$fromDay, $toDay])
            ->selectRaw('branch_id, SUM(amount) as total')
            ->groupBy('branch_id')
            ->pluck('total', 'branch_id');

        $managerIds = $branches->pluck('manager_employee_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
        $managers = $managerIds === []
            ? collect()
            : Employee::query()
                ->where('organization_id', $organizationId)
                ->whereIn('id', $managerIds)
                ->get(['id', 'full_name', 'first_name', 'middle_name', 'last_name'])
                ->keyBy(fn (Employee $employee) => (int) $employee->id);

        $rows = $branches->map(function (Branch $branch) use ($students, $enrolments, $lessons, $instructors, $vehicles, $payments, $refunds, $managers, $organizationId) {
            $id = (int) $branch->id;
            $settings = is_array($branch->settings) ? $branch->settings : [];
            $managerName = trim((string) ($settings['manager_name'] ?? ''));
            if ($managerName === '') {
                $manager = $managers->get((int) $branch->manager_employee_id);
                $managerName = trim((string) ($manager->full_name ?? implode(' ', array_filter([
                    $manager?->first_name,
                    $manager?->middle_name,
                    $manager?->last_name,
                ]))));
            }

            $lessonRow = $lessons->get($id);
            $vehicleRow = $vehicles->get($id);

            return [
                'id' => $id,
                'name' => $branch->branch_name,
                'code' => $branch->branch_code,
                'manager_name' => $managerName !== '' ? $managerName : null,
                'manager_staff_id' => isset($settings['manager_staff_id'])
                    ? (int) $settings['manager_staff_id']
                    : ((int) $branch->manager_employee_id ?: null),
                'phone' => $branch->branch_phone,
                'email' => $branch->branch_email,
                'address' => $branch->branch_address,
                'branch_type' => $branch->branch_type,
                'is_active' => (bool) $branch->is_active,
                'active_students' => (int) ($students[$id] ?? 0),
                'enrolments' => (int) ($enrolments[$id] ?? 0),
                'lessons' => (int) ($lessonRow?->total ?? 0),
                'completed_lessons' => (int) ($lessonRow?->completed ?? 0),
                'instructors' => (int) ($instructors[$id] ?? 0),
                'vehicles' => (int) ($vehicleRow?->total ?? 0),
                'vehicles_available' => (int) ($vehicleRow?->available ?? 0),
                'compliance_due' => (int) ($vehicleRow?->compliance_due ?? 0),
                'collected' => round((float) ($payments[$id] ?? 0) - (float) ($refunds[$id] ?? 0), 2),
                'outstanding' => $this->organizationOutstanding($organizationId, $id),
            ];
        })->values()->all();

        $totals = [
            'branches' => count($rows),
            'active_branches' => count(array_filter($rows, fn (array $row) => $row['is_active'])),
            'collected' => round(array_sum(array_column($rows, 'collected')), 2),
            'outstanding' => round(array_sum(array_column($rows, 'outstanding')), 2),
        ];
        foreach (['active_students', 'enrolments', 'lessons', 'completed_lessons', 'instructors', 'vehicles', 'vehicles_available', 'compliance_due'] as $key) {
            $totals[$key] = array_sum(array_column($rows, $key));
        }

        return [
            'from' => $fromDay,
            'to' => $toDay,
            'branches' => $rows,
            'totals' => $totals,
        ];
    }

    /**
     * @return list<array{day: string, collected: float}>
     */
    protected function revenueTrend(int $organizationId, ?int $branchId = null): array
    {
        $rows = DrivingPayment::query()
            ->where('organization_id', $organizationId)
            ->when($branchId !== null, fn ($query) => $query->whereHas('invoice', fn (Builder $inner) => $inner->where('branch_id', $branchId)))
            ->where('received_on', '>=', now()->subDays(14)->toDateString())
            ->selectRaw('received_on as day, sum(amount) as collected')
            ->groupBy('received_on')
            ->orderBy('received_on')
            ->get();

        return $rows->map(fn ($row) => [
            'day' => (string) $row->day,
            'collected' => round((float) $row->collected, 2),
        ])->all();
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function openPackage(DrivingCourse $course, array $input): DrivingCoursePackage
    {
        return DrivingCoursePackage::query()->create([
            'organization_id' => $course->organization_id,
            'course_id' => $course->id,
            'name' => $input['name'],
            'price' => $input['price'],
            'registration_fee' => $input['registration_fee'] ?? 0,
            'practical_lessons' => $input['practical_lessons'] ?? 0,
            'theory_lessons' => $input['theory_lessons'] ?? 0,
            'is_active' => true,
        ]);
    }

    /**
     * Record a student arriving or leaving. A signature or thumb mark is optional.
     *
     * @param  array<string, mixed>  $input
     */
    public function recordAttendance(Organization $org, User $user, array $input): DrivingAttendanceLog
    {
        return DB::transaction(function () use ($org, $user, $input) {
            $student = DrivingStudent::query()
                ->where('organization_id', $org->id)
                ->whereKey($input['student_id'])
                ->lockForUpdate()
                ->firstOrFail();
            $this->assertBranchAccess($user, $student->branch_id);
            $when = isset($input['recorded_at']) ? Carbon::parse($input['recorded_at']) : now();
            $direction = $input['direction'];
            $last = DrivingAttendanceLog::query()
                ->where('organization_id', $org->id)
                ->where('student_id', $student->id)
                ->whereDate('recorded_at', $when->toDateString())
                ->latest('recorded_at')
                ->latest('id')
                ->lockForUpdate()
                ->first();
            if ($direction === 'in' && $last && $last->direction === 'in') {
                throw ValidationException::withMessages([
                    'direction' => ['This student is already checked in. Check them out when they leave.'],
                ]);
            }
            if ($direction === 'out' && (! $last || $last->direction !== 'in')) {
                throw ValidationException::withMessages([
                    'direction' => ['Check this student in before checking them out.'],
                ]);
            }
            $verification = $input['verification'] ?? 'none';
            $log = DrivingAttendanceLog::query()->create([
                'organization_id' => $org->id,
                'branch_id' => $student->branch_id,
                'student_id' => $student->id,
                'direction' => $direction,
                'recorded_at' => $when->toDateTimeString(),
                'verification' => $verification,
                'mark' => $this->attendanceMark($verification, $input['mark'] ?? null),
                'recorded_by' => $user->id,
            ]);
            $this->audit->logModel($user, 'create', $log, null, [
                'student_id' => $student->id,
                'direction' => $direction,
                'verification' => $verification,
                'recorded_at' => $when->toDateTimeString(),
            ]);

            return $log->load('student:id,full_name,student_number');
        });
    }

    /**
     * Record or correct one student's clock-in / clock-out for a single day.
     *
     * @param  array<string, mixed>  $input
     * @return array{in: DrivingAttendanceLog, out: DrivingAttendanceLog|null}
     */
    public function recordAttendanceDay(Organization $org, User $user, array $input): array
    {
        return DB::transaction(function () use ($org, $user, $input) {
            $student = DrivingStudent::query()
                ->where('organization_id', $org->id)
                ->whereKey($input['student_id'])
                ->lockForUpdate()
                ->firstOrFail();
            $this->assertBranchAccess($user, $student->branch_id);
            $date = Carbon::parse($input['date'])->toDateString();
            $inAt = $this->attendanceMoment($date, $input['check_in'] ?? null);
            if (! $inAt) {
                throw ValidationException::withMessages(['check_in' => ['Set a check-in time.']]);
            }
            $outAt = $this->attendanceMoment($date, $input['check_out'] ?? null);
            if ($outAt && $outAt->lte($inAt)) {
                throw ValidationException::withMessages(['check_out' => ['Check-out must be after check-in.']]);
            }

            $verification = $input['verification'] ?? 'none';
            $existing = DrivingAttendanceLog::query()
                ->where('organization_id', $org->id)
                ->where('student_id', $student->id)
                ->whereDate('recorded_at', $date)
                ->orderBy('recorded_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            $existingIn = $existing->firstWhere('direction', 'in');
            $existingOut = $existing->reverse()->firstWhere('direction', 'out');

            $submittedMark = $input['mark'] ?? null;
            if ($verification === 'none') {
                $mark = null;
            } elseif (trim((string) $submittedMark) !== '') {
                $mark = $this->attendanceMark($verification, $submittedMark);
            } elseif ($existingIn && $existingIn->verification === $verification && $existingIn->mark) {
                // Keeping the existing signature/thumb when only the times change.
                $mark = $existingIn->mark;
            } else {
                $mark = $this->attendanceMark($verification, null);
            }

            $in = $this->upsertAttendanceLog($org, $user, $student, $existingIn, 'in', $inAt, $verification, $mark);
            $out = null;
            if ($outAt) {
                $out = $this->upsertAttendanceLog($org, $user, $student, $existingOut, 'out', $outAt, 'none', null);
            } elseif ($existingOut) {
                $existingOut->delete();
                $this->audit->log($user, 'delete', 'driving_attendance_logs', (int) $existingOut->id, $existingOut->getAttributes(), null, request());
            }

            return [
                'in' => $in->load('student:id,full_name,student_number'),
                'out' => $out?->load('student:id,full_name,student_number'),
            ];
        });
    }

    protected function attendanceMoment(string $date, ?string $time): ?Carbon
    {
        $time = trim((string) $time);
        if ($time === '') {
            return null;
        }

        return Carbon::parse($date.' '.$time);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function upsertAttendanceLog(
        Organization $org,
        User $user,
        DrivingStudent $student,
        ?DrivingAttendanceLog $existing,
        string $direction,
        Carbon $when,
        string $verification,
        ?string $mark,
    ): DrivingAttendanceLog {
        $attributes = [
            'organization_id' => $org->id,
            'branch_id' => $student->branch_id,
            'student_id' => $student->id,
            'direction' => $direction,
            'recorded_at' => $when->toDateTimeString(),
            'verification' => $verification,
            'mark' => $mark,
            'recorded_by' => $user->id,
        ];

        if ($existing) {
            $old = $existing->getAttributes();
            $existing->update($attributes);
            $this->audit->logModel($user, 'update', $existing, $old, $attributes);

            return $existing->fresh();
        }

        $log = DrivingAttendanceLog::query()->create($attributes);
        $this->audit->logModel($user, 'create', $log, null, [
            'student_id' => $student->id,
            'direction' => $direction,
            'verification' => $verification,
            'recorded_at' => $when->toDateTimeString(),
        ]);

        return $log;
    }

    protected function attendanceMark(string $verification, mixed $mark): ?string
    {
        if ($verification === 'none') {
            return null;
        }
        $mark = trim((string) $mark);
        if ($mark === '' || ! preg_match('#^data:image/(png|jpeg);base64,[A-Za-z0-9+/=]+$#', $mark)) {
            throw ValidationException::withMessages([
                'mark' => ['Draw a signature or thumb mark before saving this attendance.'],
            ]);
        }

        return $mark;
    }

    public function maskDocument(?string $number): ?string
    {
        if ($number === null || $number === '') {
            return null;
        }
        $tail = substr($number, -4);

        return str_repeat('•', max(0, strlen($number) - 4)).$tail;
    }
}
