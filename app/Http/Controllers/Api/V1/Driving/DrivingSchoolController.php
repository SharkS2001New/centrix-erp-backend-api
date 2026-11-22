<?php

namespace App\Http\Controllers\Api\V1\Driving;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Driving\DrivingAssessment;
use App\Models\Driving\DrivingAttendanceLog;
use App\Models\Driving\DrivingCourse;
use App\Models\Driving\DrivingCourseResource;
use App\Models\Driving\DrivingCurriculumTemplate;
use App\Models\Driving\DrivingEnrolment;
use App\Models\Driving\DrivingExamBooking;
use App\Models\Driving\DrivingExamSetting;
use App\Models\Driving\DrivingExpense;
use App\Models\Driving\DrivingFuelLog;
use App\Models\Driving\DrivingInstructor;
use App\Models\Driving\DrivingInvoice;
use App\Models\Driving\DrivingLesson;
use App\Models\Driving\DrivingLessonCredit;
use App\Models\Driving\DrivingNotification;
use App\Models\Driving\DrivingPayment;
use App\Models\Driving\DrivingSkillRating;
use App\Models\Driving\DrivingStaff;
use App\Models\Driving\DrivingStaffAttendance;
use App\Models\Driving\DrivingStaffPayItem;
use App\Models\Driving\DrivingStudent;
use App\Models\Driving\DrivingStudentDocument;
use App\Models\Driving\DrivingVehicle;
use App\Models\Driving\DrivingVehicleService;
use App\Models\Organization;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Driving\DrivingCertificateService;
use App\Services\Driving\DrivingSchoolService;
use App\Services\Erp\CapabilityGate;
use App\Services\Mpesa\MpesaSettingsResolver;
use App\Services\Notifications\AfricasTalkingSmsService;
use App\Services\Notifications\NotificationSettingsResolver;
use App\Services\Notifications\OrganizationMailSender;
use App\Support\OrganizationPublicStorage;
use App\Support\StoredPublicFile;
use App\Support\UploadedImageProcessor;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DrivingSchoolController extends Controller
{
    public function __construct(
        protected DrivingSchoolService $driving,
        protected AuditLogger $audit,
    ) {}

    public function dashboard(Request $request)
    {
        $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);
        $org = $this->organization($request);

        return response()->json([
            'data' => $this->driving->dashboard($request->user(), $request, $org->id),
        ]);
    }

    public function branches(Request $request)
    {
        $org = $this->organization($request);

        return response()->json([
            'data' => $this->driving->branches($request->user(), $org->id)
                ->map(fn ($branch) => $branch->only([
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
                ]))
                ->values(),
        ]);
    }

    public function branchPerformance(Request $request)
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);
        $org = $this->organization($request);
        $from = $validated['from'] ?? now()->startOfMonth()->toDateString();
        $to = $validated['to'] ?? now()->toDateString();

        return response()->json([
            'data' => $this->driving->branchPerformance($request->user(), $org->id, $from, $to),
        ]);
    }

    public function students(Request $request)
    {
        $this->organization($request);
        $query = $this->driving->scoped(DrivingStudent::query(), $request->user(), $request);
        if ($q = trim((string) $request->input('q', ''))) {
            $query->where(function ($inner) use ($q) {
                $inner->where('full_name', 'like', "%{$q}%")
                    ->orWhere('phone', 'like', "%{$q}%")
                    ->orWhere('student_number', 'like', "%{$q}%");
            });
        }
        if ($status = $request->input('status')) {
            $query->where('status', $status);
        }
        if ($courseId = (int) $request->input('course_id')) {
            $query->whereHas('enrolments', function ($inner) use ($courseId) {
                $inner->where('course_id', $courseId)->where('status', 'active');
            });
        }
        $lean = $request->boolean('lean');
        $query->with([
            'enrolments' => fn ($inner) => $inner->orderByDesc('id'),
            'enrolments.course:id,code,name,licence_category',
            'enrolments.package:id,name',
        ])->orderByDesc('id');
        if ($request->input('format') === 'csv') {
            return $this->csv('students.csv', ['Number', 'Name', 'Phone', 'Status', 'Registered'], $query->get()->map(fn ($row) => [
                $row->student_number, $row->full_name, $row->phone, $row->status, optional($row->registered_on)->toDateString(),
            ]));
        }
        $page = $query->paginate(min(max((int) $request->input('per_page', 25), 1), 100));
        if ($lean) {
            $page->getCollection()->transform(function (DrivingStudent $student) {
                $student->id_document_number = $this->driving->maskDocument($student->id_document_number);

                return $student;
            });

            return response()->json($page);
        }

        $balances = $this->driving->studentBalancesForIds(
            $page->getCollection()->map(fn (DrivingStudent $student) => (int) $student->id)->all()
        );
        $page->getCollection()->transform(function (DrivingStudent $student) use ($balances) {
            $student->id_document_number = $this->driving->maskDocument($student->id_document_number);
            $student->setAttribute('outstanding', $balances[(int) $student->id] ?? 0.0);

            return $student;
        });

        return response()->json($page);
    }

    /**
     * Active students who genuinely need an outreach reminder today:
     * a lesson scheduled for today, an overdue balance, or a learner permit
     * that has expired (or expires within two weeks).
     */
    public function studentReminders(Request $request)
    {
        $this->organization($request);
        $students = $this->driving->scoped(DrivingStudent::query(), $request->user(), $request)
            ->where('status', 'active')
            ->orderBy('full_name')
            ->get(['id', 'full_name', 'phone', 'student_number', 'branch_id', 'learner_permit_expires_on']);

        $ids = $students->map(fn (DrivingStudent $student) => (int) $student->id)->all();
        if ($ids === []) {
            return response()->json(['data' => []]);
        }

        $balances = $this->driving->studentBalancesForIds($ids);

        $todayLessons = DrivingLesson::query()
            ->whereIn('student_id', $ids)
            ->whereBetween('starts_at', [now()->startOfDay(), now()->endOfDay()])
            ->whereIn('status', ['scheduled', 'confirmed', 'in_progress'])
            ->orderBy('starts_at')
            ->get(['student_id', 'starts_at', 'lesson_type'])
            ->groupBy('student_id');

        $overdueInvoices = DrivingInvoice::query()
            ->whereIn('student_id', $ids)
            ->where('status', 'open')
            ->whereDate('issued_on', '<=', now()->subDays(14)->toDateString())
            ->selectRaw('student_id, MIN(issued_on) as oldest_issued_on')
            ->groupBy('student_id')
            ->get()
            ->keyBy('student_id');

        $today = now()->startOfDay();
        $rows = [];
        foreach ($students as $student) {
            $id = (int) $student->id;
            $lesson = ($todayLessons[$id] ?? collect())->first();
            $outstanding = round((float) ($balances[$id] ?? 0), 2);
            $overdue = $overdueInvoices[$id] ?? null;
            $permitDays = $student->learner_permit_expires_on
                ? (int) $today->diffInDays($student->learner_permit_expires_on->copy()->startOfDay(), false)
                : null;

            $reasons = [];
            if ($lesson) {
                $reasons[] = 'lesson_today';
            }
            if ($outstanding > 0 && $overdue) {
                $reasons[] = 'overdue_payment';
            }
            if ($permitDays !== null && $permitDays <= 14) {
                $reasons[] = $permitDays < 0 ? 'permit_expired' : 'permit_expiring';
            }
            if ($reasons === []) {
                continue;
            }

            $rows[] = [
                'id' => $id,
                'full_name' => $student->full_name,
                'phone' => $student->phone,
                'student_number' => $student->student_number,
                'branch_id' => $student->branch_id,
                'reasons' => $reasons,
                'detail' => [
                    'lesson_at' => $lesson?->starts_at?->toIso8601String(),
                    'lesson_type' => $lesson?->lesson_type,
                    'overdue_outstanding' => $overdue ? $outstanding : 0.0,
                    'oldest_invoice_on' => $overdue ? Carbon::parse($overdue->oldest_issued_on)->toDateString() : null,
                    'permit_expires_on' => $student->learner_permit_expires_on?->toDateString(),
                    'permit_days' => $permitDays,
                ],
            ];
        }

        usort($rows, function (array $a, array $b) {
            $rank = fn (array $row) => match (true) {
                in_array('lesson_today', $row['reasons'], true) => 0,
                in_array('permit_expired', $row['reasons'], true) => 1,
                in_array('overdue_payment', $row['reasons'], true) => 2,
                default => 3,
            };

            return [$rank($a), $a['full_name']] <=> [$rank($b), $b['full_name']];
        });

        return response()->json(['data' => $rows]);
    }

    public function showStudent(Request $request, DrivingStudent $student)
    {
        $this->findStudent($request, $student);
        $student->load([
            'preferredInstructor:id,full_name',
            'enrolments.course:id,code,name',
            'enrolments.package:id,name,price,theory_lessons,practical_lessons',
            'lessons.instructor:id,full_name',
            'lessons.vehicle:id,registration_number',
            'invoices.payments.refunds',
            'assessments.instructor:id,full_name',
            'attendanceLogs' => fn ($query) => $query->latest('recorded_at')->limit(20),
            'credits' => fn ($query) => $query->with('invoice:id,invoice_number,amount,status')->latest('id')->limit(20),
            'documents' => fn ($query) => $query->latest('id'),
        ]);
        $outstanding = $this->driving->invoiceOutstandingsById($student->invoices);
        $student->invoices->each(function (DrivingInvoice $invoice) use ($outstanding) {
            $invoice->setAttribute('outstanding', $outstanding[(int) $invoice->id] ?? 0.0);
        });
        $student->setAttribute('outstanding', $this->driving->studentBalance($student->id));
        $student->setAttribute(
            'certificate_ready',
            app(DrivingCertificateService::class)->isComplete($student),
        );
        $student->setAttribute('credit_balances', $this->driving->creditBalances((int) $student->id));
        $student->setAttribute(
            'skill_ratings',
            DrivingSkillRating::query()
                ->where('student_id', $student->id)
                ->with(['instructor:id,full_name', 'lesson:id,starts_at,lesson_type'])
                ->latest('rated_on')
                ->limit(40)
                ->get(),
        );

        return response()->json(['data' => $student]);
    }

    public function studentDocuments(Request $request, DrivingStudent $student)
    {
        $this->findStudent($request, $student);

        return response()->json(['data' => $student->documents()->latest('id')->get()]);
    }

    public function storeStudentDocument(Request $request, DrivingStudent $student)
    {
        $org = $this->organization($request);
        $this->findStudent($request, $student);
        $data = $request->validate([
            'document_type' => ['nullable', Rule::in(['national_id', 'learner_permit', 'passport_photo', 'medical_report', 'certificate', 'other'])],
            'title' => ['required', 'string', 'max:200'],
            'notes' => ['nullable', 'string', 'max:500'],
            'file' => ['required', 'file', 'max:10240', 'mimes:pdf,jpeg,jpg,png,webp,doc,docx'],
        ]);

        $file = $request->file('file');
        $directory = OrganizationPublicStorage::path(
            $org,
            'driving',
            'students',
            (string) $student->id,
            'documents',
        );
        $processor = UploadedImageProcessor::forDocument();
        if ($processor->isProcessableImage($file)) {
            $stored = $processor->storePublicImage($file, $directory);
            $path = $stored['path'];
            $fileName = $stored['file_name'];
            $mimeType = $stored['mime_type'];
            $fileSize = $stored['size'];
        } else {
            $path = $file->store($directory, 'public');
            $fileName = $file->getClientOriginalName();
            $mimeType = $file->getMimeType();
            $fileSize = $file->getSize();
        }

        $document = DrivingStudentDocument::query()->create([
            'organization_id' => $org->id,
            'branch_id' => $student->branch_id,
            'student_id' => $student->id,
            'document_type' => $data['document_type'] ?? 'other',
            'title' => $data['title'],
            'notes' => $data['notes'] ?? null,
            'file_path' => $path,
            'file_name' => $fileName,
            'mime_type' => $mimeType,
            'file_size' => $fileSize,
            'uploaded_by' => $request->user()?->id,
        ]);
        $this->audit->logModel($request->user(), 'create', $document);

        return response()->json(['data' => $document], 201);
    }

    public function deleteStudentDocument(Request $request, DrivingStudent $student, int $document)
    {
        $this->findStudent($request, $student);
        $record = $student->documents()->findOrFail($document);
        Storage::disk('public')->delete($record->file_path);
        $this->audit->logModel($request->user(), 'delete', $record);
        $record->delete();

        return response()->json(['message' => 'Document deleted.']);
    }

    public function studentDocumentFile(Request $request, DrivingStudent $student, int $document)
    {
        $this->findStudent($request, $student);
        $record = $student->documents()->findOrFail($document);
        if (! StoredPublicFile::exists($record->file_path)) {
            abort(Response::HTTP_NOT_FOUND);
        }

        return StoredPublicFile::response($record->file_path, $record->mime_type ?: 'application/octet-stream', [
            'Content-Disposition' => 'inline; filename="'.$record->file_name.'"',
        ]);
    }

    public function studentCredits(Request $request, DrivingStudent $student)
    {
        $this->findStudent($request, $student);
        $history = DrivingLessonCredit::query()
            ->where('student_id', $student->id)
            ->with('invoice:id,invoice_number,amount,status')
            ->latest('id')
            ->limit(100)
            ->get();

        return response()->json([
            'data' => [
                'balances' => $this->driving->creditBalances((int) $student->id),
                'history' => $history,
            ],
        ]);
    }

    public function sellCredits(Request $request, DrivingStudent $student)
    {
        $org = $this->organization($request);
        $this->featureEnabled($org, 'fees');
        $this->findStudent($request, $student);
        $data = $request->validate([
            'lesson_type' => ['required', Rule::in(['theory', 'practical'])],
            'quantity' => ['required', 'integer', 'min:1', 'max:50'],
            'unit_price' => ['nullable', 'numeric', 'min:0'],
            'purchased_on' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $credit = $this->driving->sellCredits($org, $request->user(), $student, $data);

        return response()->json([
            'data' => $credit,
            'balances' => $this->driving->creditBalances((int) $student->id),
            'message' => 'Lesson credits recorded.',
        ], 201);
    }

    public function certificate(Request $request, DrivingStudent $student)
    {
        $this->findStudent($request, $student);
        $organization = $this->organization($request);

        $document = app(DrivingCertificateService::class)->buildForStudent($student, $organization);

        return response($document['binary'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$document['filename'].'"',
            'Cache-Control' => 'private, max-age=0, must-revalidate',
        ]);
    }

    public function storeStudent(Request $request)
    {
        $org = $this->organization($request);
        $data = $request->validate([
            'full_name' => ['required', 'string', 'max:160'],
            'phone' => ['required', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:160'],
            'id_document_type' => ['nullable', 'string', 'max:40'],
            'id_document_number' => ['nullable', 'string', 'max:80'],
            'learner_permit_number' => ['nullable', 'string', 'max:60'],
            'learner_permit_expires_on' => ['nullable', 'date'],
            'date_of_birth' => ['nullable', 'date'],
            'address' => ['nullable', 'string', 'max:255'],
            'emergency_name' => ['nullable', 'string', 'max:160'],
            'emergency_phone' => ['nullable', 'string', 'max:40'],
            'branch_id' => ['nullable', 'integer'],
            'preferred_instructor_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::in(['active', 'inactive', 'completed', 'suspended'])],
            'notes' => ['nullable', 'string', 'max:2000'],
            'registered_on' => ['nullable', 'date'],
            'course_id' => ['nullable', 'integer', 'required_with:package_id'],
            'package_id' => ['nullable', 'integer'],
        ]);
        $courseId = $data['course_id'] ?? null;
        $packageId = $data['package_id'] ?? null;
        unset($data['course_id'], $data['package_id']);
        $student = DB::transaction(function () use ($request, $org, $data, $courseId, $packageId) {
            $this->driving->lockOrganization($org->id);
            $this->driving->assertNoDuplicateStudent($org->id, $data['phone']);
            $student = DrivingStudent::query()->create([
                ...$data,
                'organization_id' => $org->id,
                'branch_id' => $this->driving->requireBranchId($request->user(), isset($data['branch_id']) ? (int) $data['branch_id'] : null, $request),
                'student_number' => $this->driving->nextNumber(DrivingStudent::class, $org->id, 'student_number', 'DS-'),
                'registered_on' => $data['registered_on'] ?? now()->toDateString(),
                'status' => $data['status'] ?? 'active',
            ]);
            $this->audit->logModel($request->user(), 'create', $student);
            $this->driving->queueNotice($org->id, $student->id, 'student_registration', 'Student '.$student->student_number.' was registered. The message is queued, not sent.');
            if ($courseId) {
                $this->driving->enrol($org, $request->user(), [
                    'student_id' => $student->id,
                    'course_id' => $courseId,
                    'package_id' => $packageId,
                    'enrolled_on' => $student->registered_on instanceof \DateTimeInterface
                        ? $student->registered_on->format('Y-m-d')
                        : (string) $student->registered_on,
                ]);
            }

            return $student->load(['enrolments.course:id,code,name', 'enrolments.package:id,name']);
        });

        return response()->json(['data' => $student], 201);
    }

    public function updateStudent(Request $request, DrivingStudent $student)
    {
        $this->findStudent($request, $student);
        $data = $request->validate([
            'full_name' => ['sometimes', 'string', 'max:160'],
            'phone' => ['sometimes', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:160'],
            'id_document_type' => ['nullable', 'string', 'max:40'],
            'id_document_number' => ['nullable', 'string', 'max:80'],
            'learner_permit_number' => ['nullable', 'string', 'max:60'],
            'learner_permit_expires_on' => ['nullable', 'date'],
            'date_of_birth' => ['nullable', 'date'],
            'address' => ['nullable', 'string', 'max:255'],
            'emergency_name' => ['nullable', 'string', 'max:160'],
            'emergency_phone' => ['nullable', 'string', 'max:40'],
            'branch_id' => ['nullable', 'integer'],
            'preferred_instructor_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::in(['active', 'inactive', 'completed', 'suspended'])],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        if (isset($data['phone'])) {
            $this->driving->assertNoDuplicateStudent($student->organization_id, $data['phone'], $student->id);
        }
        if (array_key_exists('branch_id', $data)) {
            $data['branch_id'] = $this->driving->branchIdForWrite(
                $request->user(),
                $data['branch_id'] !== null ? (int) $data['branch_id'] : null,
                $request,
            );
        }
        $old = $student->getAttributes();
        $student->update($data);
        $this->audit->logModel($request->user(), 'update', $student, $old);

        return response()->json(['data' => $student->fresh()]);
    }

    public function courses(Request $request)
    {
        $this->organization($request);
        $query = $this->driving->scopedShared(DrivingCourse::query()->with('packages'), $request->user(), $request);

        return response()->json($query->orderBy('name')->paginate(100));
    }

    public function storeCourse(Request $request)
    {
        $org = $this->organization($request);
        $data = $request->validate($this->courseRules($org->id));
        $instructorIds = $this->validInstructorIds($request, $org->id, $data['instructor_ids'] ?? []);
        $templateName = $data['curriculum_template'] ?? null;
        unset($data['instructor_ids'], $data['curriculum_template']);
        $course = DrivingCourse::query()->create([
            ...$data,
            'organization_id' => $org->id,
            'branch_id' => $this->driving->branchIdForShared($request->user(), $data, $request),
            'is_active' => $data['is_active'] ?? true,
            'currency' => strtoupper($data['currency'] ?? 'KES'),
        ]);
        $this->audit->logModel($request->user(), 'create', $course);
        if ($instructorIds) {
            $course->instructors()->sync($this->instructorPivot($org->id, $instructorIds));
        }
        if ($templateName !== null && trim((string) $templateName) !== '') {
            $template = DrivingCurriculumTemplate::query()->create([
                'organization_id' => $org->id,
                'course_id' => $course->id,
                'name' => trim((string) $templateName),
                'is_active' => true,
            ]);
            $this->audit->logModel($request->user(), 'create', $template);
        }
        $package = $this->driving->openPackage($course, [
            'name' => 'Standard',
            'price' => $course->price,
            'registration_fee' => $course->registration_fee,
            'practical_lessons' => $course->practical_lessons,
            'theory_lessons' => $course->theory_lessons,
        ]);
        $this->audit->logModel($request->user(), 'create', $package);

        return response()->json(['data' => $course->load('packages', 'instructors:id,full_name')], 201);
    }

    public function updateCourse(Request $request, DrivingCourse $course)
    {
        $this->owns($request, (int) $course->organization_id, $course->branch_id);
        $data = $request->validate($this->courseRules((int) $course->organization_id, (int) $course->id));
        $instructorIds = array_key_exists('instructor_ids', $data)
            ? $this->validInstructorIds($request, (int) $course->organization_id, $data['instructor_ids'] ?? [])
            : null;
        $templateName = $data['curriculum_template'] ?? null;
        unset($data['instructor_ids'], $data['curriculum_template']);
        if (array_key_exists('branch_id', $data)) {
            $data['branch_id'] = $this->driving->branchIdForShared($request->user(), $data, $request);
        }
        if (isset($data['currency'])) {
            $data['currency'] = strtoupper($data['currency']);
        }
        $old = $course->getAttributes();
        $course->update($data);
        $this->audit->logModel($request->user(), 'update', $course, $old);
        if ($instructorIds !== null) {
            $course->instructors()->sync($this->instructorPivot((int) $course->organization_id, $instructorIds));
        }
        if ($templateName !== null && trim((string) $templateName) !== '') {
            $template = $course->curriculumTemplates()->firstOrCreate(
                ['name' => trim((string) $templateName)],
                ['organization_id' => $course->organization_id, 'is_active' => true],
            );
            $course->curriculumTemplates()->whereKeyNot($template->id)->update(['is_active' => false]);
        }

        return response()->json(['data' => $course->fresh()->load('instructors:id,full_name')]);
    }

    public function archiveCourse(Request $request, DrivingCourse $course)
    {
        $this->owns($request, (int) $course->organization_id, $course->branch_id);
        $data = $request->validate(['archived' => ['required', 'boolean']]);
        $old = $course->getAttributes();
        $course->update([
            'archived_at' => $data['archived'] ? now() : null,
            'is_active' => $data['archived'] ? false : $course->is_active,
        ]);
        $this->audit->logModel($request->user(), $data['archived'] ? 'archive' : 'restore', $course, $old);

        return response()->json(['data' => $course->fresh()]);
    }

    protected function courseRules(int $organizationId, ?int $ignoreId = null): array
    {
        $required = $ignoreId === null ? 'required' : 'sometimes';

        return [
            'code' => [$required, 'string', 'max:40', Rule::unique('driving_courses', 'code')->where('organization_id', $organizationId)->ignore($ignoreId)],
            'name' => [$required, 'string', 'max:160'],
            'licence_category' => ['nullable', 'string', 'max:80'],
            'category' => ['nullable', 'string', 'max:80'],
            'subcategory' => ['nullable', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:2000'],
            'image_url' => ['nullable', 'string', 'max:500'],
            'theory_lessons' => ['nullable', 'integer', 'min:0', 'max:500'],
            'practical_lessons' => ['nullable', 'integer', 'min:0', 'max:500'],
            'lesson_minutes' => ['nullable', 'integer', 'min:15', 'max:480'],
            'duration_weeks' => ['nullable', 'integer', 'min:0', 'max:520'],
            'theory_hours' => ['nullable', 'numeric', 'min:0', 'max:5000'],
            'practical_hours' => ['nullable', 'numeric', 'min:0', 'max:5000'],
            'attendance_requirement_percent' => ['nullable', 'integer', 'min:0', 'max:100'],
            'assessment_requirements' => ['nullable', 'array'],
            'prerequisites' => ['nullable', 'string', 'max:2000'],
            'certificate_enabled' => ['nullable', 'boolean'],
            'certificate_title' => ['nullable', 'string', 'max:160'],
            'currency' => ['nullable', 'string', 'size:3'],
            'price' => [$required, 'numeric', 'min:0'],
            'registration_fee' => ['nullable', 'numeric', 'min:0'],
            'instalment_count' => ['nullable', 'integer', 'min:1', 'max:36'],
            'branch_id' => ['nullable', 'integer'],
            'is_active' => ['nullable', 'boolean'],
            'instructor_ids' => ['nullable', 'array'],
            'instructor_ids.*' => ['integer'],
            'curriculum_template' => ['nullable', 'string', 'max:160'],
        ];
    }

    protected function instructorPivot(int $organizationId, array $ids): array
    {
        $payload = [];
        foreach ($ids as $id) {
            $payload[(int) $id] = ['organization_id' => $organizationId];
        }

        return $payload;
    }

    protected function validInstructorIds(Request $request, int $organizationId, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (! $ids) {
            return [];
        }
        $valid = DrivingInstructor::query()
            ->where('organization_id', $organizationId)
            ->whereIn('id', $ids)
            ->where(function ($query) use ($request) {
                $branchId = app(\App\Services\Auth\UserAccessService::class)->branchId($request->user());
                if ($branchId !== null) {
                    $query->where(function ($inner) use ($branchId) {
                        $inner->where('branch_id', $branchId)->orWhereNull('branch_id');
                    });
                }
            })
            ->pluck('id')
            ->all();

        return array_values(array_map('intval', $valid));
    }

    public function storePackage(Request $request, DrivingCourse $course)
    {
        $this->owns($request, (int) $course->organization_id, $course->branch_id);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160', Rule::unique('driving_course_packages', 'name')->where('course_id', $course->id)],
            'price' => ['required', 'numeric', 'min:0'],
            'registration_fee' => ['nullable', 'numeric', 'min:0'],
            'practical_lessons' => ['nullable', 'integer', 'min:0', 'max:500'],
            'theory_lessons' => ['nullable', 'integer', 'min:0', 'max:500'],
        ]);
        $package = $this->driving->openPackage($course, $data);
        $this->audit->logModel($request->user(), 'create', $package);

        return response()->json(['data' => $package], 201);
    }

    public function courseResources(Request $request, DrivingCourse $course)
    {
        $this->owns($request, (int) $course->organization_id, $course->branch_id);

        return response()->json([
            'data' => DrivingCourseResource::query()
                ->where('course_id', $course->id)
                ->orderBy('kind')
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get(),
        ]);
    }

    public function storeCourseResource(Request $request, DrivingCourse $course)
    {
        $this->owns($request, (int) $course->organization_id, $course->branch_id);
        $data = $request->validate([
            'kind' => ['required', Rule::in(['material', 'road_sign', 'video', 'quiz'])],
            'title' => ['required', 'string', 'max:200'],
            'summary' => ['nullable', 'string', 'max:500'],
            'body' => ['nullable', 'string', 'max:20000'],
            'url' => ['nullable', 'url', 'max:500'],
            'duration_minutes' => ['nullable', 'integer', 'min:1', 'max:600'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:999'],
        ]);
        $resource = DrivingCourseResource::query()->create([
            ...$data,
            'organization_id' => $course->organization_id,
            'course_id' => $course->id,
            'sort_order' => $data['sort_order'] ?? 0,
            'is_active' => true,
        ]);
        $this->audit->logModel($request->user(), 'create', $resource);

        return response()->json(['data' => $resource], 201);
    }

    public function destroyCourseResource(Request $request, DrivingCourseResource $resource)
    {
        $this->owns($request, (int) $resource->organization_id, $resource->course?->branch_id);
        $this->audit->logModel($request->user(), 'delete', $resource);
        if ($resource->file_path) {
            \Illuminate\Support\Facades\Storage::disk('public')->delete($resource->file_path);
        }
        $resource->delete();

        return response()->json(['data' => true]);
    }

    public function enrol(Request $request)
    {        $org = $this->organization($request);
        $data = $request->validate([
            'student_id' => ['required', 'integer'],
            'course_id' => ['required', 'integer'],
            'package_id' => ['nullable', 'integer'],
            'enrolled_on' => ['nullable', 'date'],
        ]);

        return response()->json(['data' => $this->driving->enrol($org, $request->user(), $data)], 201);
    }

    public function instructors(Request $request)
    {
        $this->organization($request);
        $page = $this->driving->scoped(DrivingInstructor::query(), $request->user(), $request)->orderBy('full_name')->paginate(100);
        $page->getCollection()->transform(function (DrivingInstructor $instructor) {
            $window = DrivingLesson::query()
                ->where('instructor_id', $instructor->id)
                ->where('starts_at', '>=', now()->subDays(30)->startOfDay());
            $total = (clone $window)->count();
            $completed = (clone $window)->where('status', 'completed')->count();
            $rating = DrivingSkillRating::query()->where('instructor_id', $instructor->id)->avg('overall');
            $instructor->setAttribute('stats', [
                'lessons_30d' => $total,
                'completed_30d' => $completed,
                'completion_rate' => $total > 0 ? (int) round(($completed / $total) * 100) : 0,
                'rating' => $rating !== null ? round((float) $rating / 20, 1) : null,
            ]);

            return $instructor;
        });

        return response()->json($page);
    }

    public function storeInstructor(Request $request)
    {
        $org = $this->organization($request);
        $data = $request->validate([
            'full_name' => ['required', 'string', 'max:160'],
            'phone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email'],
            'licence_info' => ['nullable', 'string', 'max:255'],
            'licence_expires_on' => ['nullable', 'date'],
            'branch_id' => ['nullable', 'integer'],
            'lesson_pay' => ['nullable', 'numeric', 'min:0'],
            'status' => ['nullable', Rule::in(['active', 'inactive'])],
            'user_id' => ['nullable', 'integer'],
        ]);
        $instructor = DB::transaction(function () use ($request, $org, $data) {
            $this->driving->lockOrganization($org->id);

            return DrivingInstructor::query()->create([
                ...$data,
                'organization_id' => $org->id,
                'branch_id' => $this->driving->requireBranchId($request->user(), isset($data['branch_id']) ? (int) $data['branch_id'] : null, $request),
                'instructor_number' => $this->driving->nextNumber(DrivingInstructor::class, $org->id, 'instructor_number', 'INS-'),
                'status' => $data['status'] ?? 'active',
                'lesson_pay' => $data['lesson_pay'] ?? 0,
            ]);
        });
        $this->audit->logModel($request->user(), 'create', $instructor);

        return response()->json(['data' => $instructor], 201);
    }

    public function updateInstructor(Request $request, DrivingInstructor $instructor)
    {
        $this->owns($request, (int) $instructor->organization_id, $instructor->branch_id);
        $data = $request->validate([
            'full_name' => ['sometimes', 'string', 'max:160'],
            'phone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email'],
            'licence_info' => ['nullable', 'string', 'max:255'],
            'licence_expires_on' => ['nullable', 'date'],
            'branch_id' => ['nullable', 'integer'],
            'lesson_pay' => ['nullable', 'numeric', 'min:0'],
            'status' => ['nullable', Rule::in(['active', 'inactive'])],
            'user_id' => ['nullable', 'integer'],
        ]);
        if (array_key_exists('branch_id', $data)) {
            $data['branch_id'] = $this->driving->branchIdForWrite(
                $request->user(),
                $data['branch_id'] !== null ? (int) $data['branch_id'] : null,
                $request,
            );
        }
        $old = $instructor->getAttributes();
        $instructor->update($data);
        $this->audit->logModel($request->user(), 'update', $instructor, $old);

        return response()->json(['data' => $instructor->fresh()]);
    }

    public function showInstructor(Request $request, DrivingInstructor $instructor)
    {
        $this->owns($request, (int) $instructor->organization_id, $instructor->branch_id);
        $lessons = $this->driving->scoped(DrivingLesson::query(), $request->user(), $request)
            ->where('instructor_id', $instructor->id);
        $todayLessons = (clone $lessons)
            ->whereBetween('starts_at', [now()->startOfDay(), now()->endOfDay()])
            ->with(['student:id,full_name,student_number', 'vehicle:id,registration_number'])
            ->orderBy('starts_at')
            ->get();
        $window = (clone $lessons)->where('starts_at', '>=', now()->subDays(30)->startOfDay());
        $total = (clone $window)->count();
        $completed = (clone $window)->where('status', 'completed')->count();
        $noShows = (clone $window)->where('status', 'no_show')->count();
        $studentStats = (clone $lessons)
            ->selectRaw('student_id, count(*) as lessons, sum(case when status = "completed" then 1 else 0 end) as completed, max(starts_at) as last_lesson')
            ->groupBy('student_id')
            ->get()
            ->keyBy('student_id');
        $preferredIds = DrivingStudent::query()
            ->where('preferred_instructor_id', $instructor->id)
            ->pluck('id');
        $studentIds = $studentStats->keys()->merge($preferredIds)->unique()->values();
        $assignedStudents = DrivingStudent::query()
            ->whereIn('id', $studentIds)
            ->with(['enrolments.course:id,name'])
            ->orderBy('full_name')
            ->get(['id', 'student_number', 'full_name', 'phone', 'status'])
            ->map(fn (DrivingStudent $student) => [
                'id' => $student->id,
                'student_number' => $student->student_number,
                'full_name' => $student->full_name,
                'phone' => $student->phone,
                'status' => $student->status,
                'course' => optional($student->enrolments->first())->course?->name,
                'lessons' => (int) ($studentStats[$student->id]->lessons ?? 0),
                'completed' => (int) ($studentStats[$student->id]->completed ?? 0),
                'last_lesson' => $studentStats[$student->id]->last_lesson ?? null,
                'preferred' => $preferredIds->contains($student->id),
            ])->values()->all();

        return response()->json([
            'data' => [
                ...$instructor->toArray(),
                'stats' => [
                    'lessons_30d' => $total,
                    'completed_30d' => $completed,
                    'no_shows_30d' => $noShows,
                    'completion_rate' => $total > 0 ? (int) round(($completed / $total) * 100) : 0,
                    'students_30d' => (clone $window)->distinct()->count('student_id'),
                    'upcoming_lessons' => (clone $lessons)
                        ->where('starts_at', '>=', now())
                        ->whereNotIn('status', ['cancelled', 'completed', 'no_show'])
                        ->count(),
                    'earnings_30d' => round($completed * (float) $instructor->lesson_pay, 2),
                ],
                'today_lessons' => $todayLessons,
                'students' => $assignedStudents,
                'skill_summary' => $this->skillSummary($instructor->id),
                'recent_lessons' => (clone $lessons)
                    ->with(['student:id,full_name,student_number', 'vehicle:id,registration_number'])
                    ->orderByDesc('starts_at')
                    ->limit(30)
                    ->get(),
            ],
        ]);
    }

    public function vehicles(Request $request)
    {
        $org = $this->organization($request);
        $this->featureEnabled($org, 'vehicles');
        $query = $this->driving->scoped(DrivingVehicle::query(), $request->user(), $request);
        if ($status = $request->input('status')) {
            $query->where('status', $status);
        }
        $page = $query->orderBy('registration_number')->paginate(min(max((int) $request->input('per_page', 100), 1), 100));
        $page->getCollection()->transform(function (DrivingVehicle $vehicle) {
            $vehicle->setAttribute('compliance', $this->driving->vehicleCompliance($vehicle));
            $lastLesson = DrivingLesson::query()
                ->where('vehicle_id', $vehicle->id)
                ->whereNotNull('instructor_id')
                ->with('instructor:id,full_name')
                ->latest('starts_at')
                ->first();
            $vehicle->setAttribute('last_instructor', $lastLesson?->instructor?->full_name);
            $vehicle->setAttribute('last_lesson_at', $lastLesson?->starts_at);
            $vehicle->setAttribute('fuel_cost_12m', round((float) DrivingFuelLog::query()
                ->where('vehicle_id', $vehicle->id)
                ->where('filled_on', '>=', now()->subYear()->toDateString())
                ->sum('cost'), 2));

            return $vehicle;
        });

        return response()->json($page);
    }

    public function showVehicle(Request $request, DrivingVehicle $vehicle)
    {
        $this->owns($request, (int) $vehicle->organization_id, $vehicle->branch_id);
        $lessons = $this->driving->scoped(DrivingLesson::query(), $request->user(), $request)
            ->where('vehicle_id', $vehicle->id);
        $window = (clone $lessons)->where('starts_at', '>=', now()->subDays(30)->startOfDay());
        $services = $vehicle->services()->orderByDesc('serviced_on')->limit(50)->get();
        $instructors = (clone $lessons)
            ->whereNotNull('instructor_id')
            ->selectRaw('instructor_id, count(*) as lessons, max(starts_at) as last_lesson')
            ->groupBy('instructor_id')
            ->with('instructor:id,full_name,instructor_number')
            ->orderByDesc('lessons')
            ->get()
            ->map(fn (DrivingLesson $row) => [
                'instructor_id' => $row->instructor_id,
                'instructor' => $row->instructor,
                'lessons' => (int) $row->lessons,
                'last_lesson' => $row->last_lesson,
            ])->all();

        $fuelLogs = DrivingFuelLog::query()
            ->where('vehicle_id', $vehicle->id)
            ->orderByDesc('filled_on')
            ->orderByDesc('id')
            ->limit(60)
            ->get();
        $fuelTrend = DrivingFuelLog::query()
            ->where('vehicle_id', $vehicle->id)
            ->where('filled_on', '>=', now()->subMonths(6)->startOfMonth()->toDateString())
            ->selectRaw("DATE_FORMAT(filled_on, '%Y-%m') as month, sum(cost) as cost, sum(litres) as litres")
            ->groupBy('month')
            ->orderBy('month')
            ->get()
            ->map(fn ($row) => [
                'month' => $row->month,
                'cost' => round((float) $row->cost, 2),
                'litres' => round((float) $row->litres, 2),
            ])
            ->values()
            ->all();

        return response()->json([
            'data' => [
                ...$vehicle->toArray(),
                'compliance' => $this->driving->vehicleCompliance($vehicle),
                'stats' => [
                    'lessons_30d' => (clone $window)->count(),
                    'completed_30d' => (clone $window)->where('status', 'completed')->count(),
                    'service_cost_12m' => round((float) $vehicle->services()->where('serviced_on', '>=', now()->subYear()->toDateString())->sum('cost'), 2),
                    'service_count' => $services->count(),
                    'last_service_on' => optional($services->first())->serviced_on?->toDateString(),
                    'last_odometer' => max((int) $vehicle->odometer, (int) ($services->max('odometer') ?? 0)),
                    'fuel_cost_12m' => round((float) DrivingFuelLog::query()
                        ->where('vehicle_id', $vehicle->id)
                        ->where('filled_on', '>=', now()->subYear()->toDateString())
                        ->sum('cost'), 2),
                    'fuel_litres_12m' => round((float) DrivingFuelLog::query()
                        ->where('vehicle_id', $vehicle->id)
                        ->where('filled_on', '>=', now()->subYear()->toDateString())
                        ->sum('litres'), 2),
                ],
                'services' => $services,
                'fuel_logs' => $fuelLogs,
                'fuel_trend' => $fuelTrend,
                'instructors' => $instructors,
                'recent_lessons' => (clone $lessons)
                    ->with(['student:id,full_name,student_number', 'instructor:id,full_name'])
                    ->orderByDesc('starts_at')
                    ->limit(30)
                    ->get(),
            ],
        ]);
    }

    public function storeVehicle(Request $request)
    {
        $org = $this->organization($request);
        $this->featureEnabled($org, 'vehicles');
        $data = $request->validate([
            'registration_number' => ['required', 'string', 'max:40', Rule::unique('driving_vehicles', 'registration_number')->where('organization_id', $org->id)],
            'make' => ['nullable', 'string', 'max:80'],
            'model' => ['nullable', 'string', 'max:80'],
            'year' => ['nullable', 'integer', 'min:1980', 'max:2100'],
            'category' => ['nullable', 'string', 'max:80'],
            'transmission' => ['nullable', Rule::in(['manual', 'automatic'])],
            'branch_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::in(['available', 'in_use', 'maintenance', 'inactive'])],
            'insurance_expires_on' => ['nullable', 'date'],
            'inspection_expires_on' => ['nullable', 'date'],
            'odometer' => ['nullable', 'integer', 'min:0'],
            'maintenance_notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $vehicle = DrivingVehicle::query()->create([
            ...$data,
            'organization_id' => $org->id,
            'branch_id' => $this->driving->requireBranchId($request->user(), isset($data['branch_id']) ? (int) $data['branch_id'] : null, $request),
            'status' => $data['status'] ?? 'available',
            'transmission' => $data['transmission'] ?? 'manual',
        ]);
        $this->audit->logModel($request->user(), 'create', $vehicle);

        return response()->json(['data' => $vehicle], 201);
    }

    public function updateVehicle(Request $request, DrivingVehicle $vehicle)
    {
        $this->owns($request, (int) $vehicle->organization_id, $vehicle->branch_id);
        $this->featureEnabled($this->organization($request), 'vehicles');
        $data = $request->validate([
            'registration_number' => ['sometimes', 'string', 'max:40', Rule::unique('driving_vehicles', 'registration_number')->where('organization_id', $vehicle->organization_id)->ignore($vehicle->id)],
            'make' => ['nullable', 'string', 'max:80'],
            'model' => ['nullable', 'string', 'max:80'],
            'year' => ['nullable', 'integer', 'min:1980', 'max:2100'],
            'category' => ['nullable', 'string', 'max:80'],
            'transmission' => ['nullable', Rule::in(['manual', 'automatic'])],
            'branch_id' => ['nullable', 'integer'],
            'status' => ['sometimes', Rule::in(['available', 'in_use', 'maintenance', 'inactive'])],
            'odometer' => ['nullable', 'integer', 'min:0'],
            'insurance_expires_on' => ['nullable', 'date'],
            'inspection_expires_on' => ['nullable', 'date'],
            'maintenance_notes' => ['nullable', 'string', 'max:2000'],
        ]);
        if (array_key_exists('branch_id', $data)) {
            $data['branch_id'] = $this->driving->branchIdForWrite(
                $request->user(),
                $data['branch_id'] !== null ? (int) $data['branch_id'] : null,
                $request,
            );
        }
        $old = $vehicle->getAttributes();
        $vehicle->update($data);
        $this->audit->logModel($request->user(), 'update', $vehicle, $old);

        return response()->json(['data' => $vehicle->fresh()]);
    }

    public function vehicleServices(Request $request, DrivingVehicle $vehicle)
    {
        $this->owns($request, (int) $vehicle->organization_id, $vehicle->branch_id);
        $this->featureEnabled($this->organization($request), 'vehicles');

        return response()->json([
            'data' => $vehicle->services()->orderByDesc('serviced_on')->orderByDesc('id')->get(),
        ]);
    }

    public function storeService(Request $request, DrivingVehicle $vehicle)
    {
        $this->owns($request, (int) $vehicle->organization_id, $vehicle->branch_id);
        $this->featureEnabled($this->organization($request), 'vehicles');
        $data = $request->validate([
            'serviced_on' => ['required', 'date'],
            'odometer' => ['nullable', 'integer', 'min:0'],
            'cost' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $service = DrivingVehicleService::query()->create([
            ...$data,
            'organization_id' => $vehicle->organization_id,
            'branch_id' => $vehicle->branch_id,
            'vehicle_id' => $vehicle->id,
            'cost' => $data['cost'] ?? 0,
        ]);
        if (isset($data['odometer'])) {
            $vehicle->update(['odometer' => $data['odometer']]);
        }
        $this->audit->logModel($request->user(), 'create', $service);

        return response()->json(['data' => $service], 201);
    }

    public function storeFuelLog(Request $request, DrivingVehicle $vehicle)
    {
        $this->owns($request, (int) $vehicle->organization_id, $vehicle->branch_id);
        $this->featureEnabled($this->organization($request), 'vehicles');
        $data = $request->validate([
            'filled_on' => ['required', 'date'],
            'litres' => ['required', 'numeric', 'min:0.01', 'max:1000'],
            'cost' => ['required', 'numeric', 'min:0'],
            'odometer' => ['nullable', 'integer', 'min:0', 'max:9999999'],
            'station' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);
        $log = DrivingFuelLog::query()->create([
            ...$data,
            'organization_id' => $vehicle->organization_id,
            'branch_id' => $vehicle->branch_id,
            'vehicle_id' => $vehicle->id,
            'recorded_by' => $request->user()->id,
        ]);
        if (isset($data['odometer']) && (int) $data['odometer'] > (int) $vehicle->odometer) {
            $vehicle->update(['odometer' => (int) $data['odometer']]);
        }
        $this->audit->logModel($request->user(), 'create', $log);

        return response()->json(['data' => $log], 201);
    }

    public function destroyFuelLog(Request $request, DrivingFuelLog $fuelLog)
    {
        $this->owns($request, (int) $fuelLog->organization_id, $fuelLog->branch_id);
        $this->featureEnabled($this->organization($request), 'vehicles');
        $old = $fuelLog->getAttributes();
        $fuelLog->delete();
        $this->audit->log($request->user(), 'delete', 'driving_fuel_logs', (int) $fuelLog->id, $old, null, $request);

        return response()->json(['message' => 'Fuel log removed.']);
    }

    public function attendance(Request $request)
    {
        $this->organization($request);
        $request->validate([
            'date' => ['nullable', 'date'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $fromDay = Carbon::parse($request->input('from') ?: $request->input('date') ?: now())->toDateString();
        $toDay = Carbon::parse($request->input('to') ?: $fromDay)->toDateString();
        if ($toDay < $fromDay) {
            throw ValidationException::withMessages(['to' => ['The end date must be on or after the start date.']]);
        }
        if (Carbon::parse($fromDay)->diffInDays(Carbon::parse($toDay)) > 92) {
            throw ValidationException::withMessages(['to' => ['Choose a date range of 92 days or less.']]);
        }

        $query = $this->driving->scoped(
            DrivingAttendanceLog::query()->with('student:id,full_name,student_number,phone'),
            $request->user(),
            $request,
        )
            ->whereDate('recorded_at', '>=', $fromDay)
            ->whereDate('recorded_at', '<=', $toDay);

        if ($q = trim((string) $request->input('q', ''))) {
            $query->whereHas('student', function ($inner) use ($q) {
                $inner->where('full_name', 'like', "%{$q}%")
                    ->orWhere('phone', 'like', "%{$q}%")
                    ->orWhere('student_number', 'like', "%{$q}%");
            });
        }

        $logs = $query->orderBy('recorded_at')->orderBy('id')->get();

        return response()->json(['date' => $fromDay, 'from' => $fromDay, 'to' => $toDay, 'data' => $logs]);
    }

    public function storeAttendance(Request $request)
    {
        $org = $this->organization($request);
        $data = $request->validate([
            'student_id' => ['required', 'integer'],
            'direction' => ['required', Rule::in(['in', 'out'])],
            'verification' => ['nullable', Rule::in(['none', 'signature', 'thumb'])],
            'mark' => ['nullable', 'string', 'max:150000'],
            'recorded_at' => ['nullable', 'date'],
        ]);

        return response()->json([
            'data' => $this->driving->recordAttendance($org, $request->user(), $data),
        ], 201);
    }

    public function storeAttendanceDay(Request $request)
    {
        $org = $this->organization($request);
        $data = $request->validate([
            'student_id' => ['required', 'integer'],
            'date' => ['required', 'date', 'before_or_equal:today'],
            'check_in' => ['required', 'date_format:H:i'],
            'check_out' => ['nullable', 'date_format:H:i'],
            'verification' => ['nullable', Rule::in(['none', 'signature', 'thumb'])],
            'mark' => ['nullable', 'string', 'max:150000'],
        ]);

        return response()->json($this->driving->recordAttendanceDay($org, $request->user(), $data));
    }

    public function lessons(Request $request)
    {
        $this->organization($request);
        $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);
        $query = $this->driving->scoped(DrivingLesson::query()->with(['student:id,full_name', 'instructor:id,full_name', 'vehicle:id,registration_number']), $request->user(), $request);
        if ($from = $request->input('from')) {
            $query->where('starts_at', '>=', Carbon::parse($from)->startOfDay());
        }
        if ($to = $request->input('to')) {
            $query->where('starts_at', '<=', Carbon::parse($to)->endOfDay());
        }
        $instructor = DrivingInstructor::query()->where('user_id', $request->user()->id)->where('organization_id', $this->organization($request)->id)->first();
        if ($instructor && ! $request->user()->is_admin && ! $request->user()->is_super_admin) {
            $query->where('instructor_id', $instructor->id);
        }

        return response()->json($query->orderBy('starts_at')->paginate(100));
    }

    public function storeLesson(Request $request)
    {
        $org = $this->organization($request);
        $data = $request->validate([
            'student_id' => ['required', 'integer'],
            'instructor_id' => ['required', 'integer'],
            'vehicle_id' => ['nullable', 'integer'],
            'enrolment_id' => ['nullable', 'integer'],
            'lesson_type' => ['required', Rule::in(['theory', 'practical'])],
            'starts_at' => ['required', 'date'],
            'duration_minutes' => ['nullable', 'integer', 'min:15', 'max:480'],
            'location' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        if ($data['lesson_type'] === 'theory') {
            $this->featureEnabled($org, 'theory');
        }
        $start = Carbon::parse($data['starts_at']);
        $data['starts_at'] = $start->toDateTimeString();
        $data['ends_at'] = $start->copy()->addMinutes((int) ($data['duration_minutes'] ?? 60))->toDateTimeString();

        return response()->json(['data' => $this->driving->bookLesson($org, $request->user(), $data)], 201);
    }

    public function updateLesson(Request $request, DrivingLesson $lesson)
    {
        $this->owns($request, (int) $lesson->organization_id, $lesson->branch_id);
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(['scheduled', 'confirmed', 'in_progress', 'completed', 'cancelled', 'no_show'])],
            'attendance' => ['nullable', Rule::in(['present', 'absent', 'late', 'excused'])],
            'outcome' => ['nullable', 'string', 'max:40'],
            'feedback' => ['nullable', 'string', 'max:2000'],
            'starts_at' => ['sometimes', 'date'],
            'duration_minutes' => ['sometimes', 'integer', 'min:15', 'max:480'],
            'instructor_id' => ['sometimes', 'integer'],
            'vehicle_id' => ['sometimes', 'nullable', 'integer'],
            'location' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'start_odometer' => ['nullable', 'integer', 'min:0', 'max:9999999'],
            'end_odometer' => ['nullable', 'integer', 'min:0', 'max:9999999'],
            'skills' => ['nullable', 'array'],
            'skills.vehicle_control' => ['nullable', 'integer', 'min:1', 'max:5'],
            'skills.observation' => ['nullable', 'integer', 'min:1', 'max:5'],
            'skills.manoeuvres' => ['nullable', 'integer', 'min:1', 'max:5'],
            'skills.road_craft' => ['nullable', 'integer', 'min:1', 'max:5'],
            'skills.confidence' => ['nullable', 'integer', 'min:1', 'max:5'],
            'skills.notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $scheduleKeys = ['starts_at', 'duration_minutes', 'instructor_id', 'vehicle_id', 'location', 'notes'];
        if (array_intersect_key($data, array_flip($scheduleKeys)) !== []) {
            $org = $this->organization($request);
            $start = Carbon::parse($data['starts_at'] ?? $lesson->starts_at);
            $duration = (int) ($data['duration_minutes'] ?? max(1, $lesson->starts_at->diffInMinutes($lesson->ends_at)));
            $lesson = $this->driving->bookLesson($org, $request->user(), [
                'student_id' => $lesson->student_id,
                'instructor_id' => $data['instructor_id'] ?? $lesson->instructor_id,
                'vehicle_id' => array_key_exists('vehicle_id', $data) ? $data['vehicle_id'] : $lesson->vehicle_id,
                'enrolment_id' => $lesson->enrolment_id,
                'lesson_type' => $lesson->lesson_type,
                'starts_at' => $start->toDateTimeString(),
                'ends_at' => $start->copy()->addMinutes($duration)->toDateTimeString(),
                'location' => $data['location'] ?? $lesson->location,
                'notes' => $data['notes'] ?? $lesson->notes,
                'status' => $lesson->status,
            ], (int) $lesson->id);
        }

        $statusKeys = ['status', 'attendance', 'outcome', 'feedback', 'start_odometer', 'end_odometer', 'skills'];
        if (array_intersect_key($data, array_flip($statusKeys)) !== []) {
            $lesson = $this->driving->completeLesson($lesson, $request->user(), $data);
        }

        return response()->json(['data' => $lesson->fresh(['student:id,full_name', 'instructor:id,full_name', 'vehicle:id,registration_number'])]);
    }

    public function assessments(Request $request)
    {
        $org = $this->organization($request);
        $this->featureEnabled($org, 'assessments');
        $query = $this->driving->scopedViaStudent(
            DrivingAssessment::query()->with(['student:id,student_number,full_name', 'instructor:id,full_name']),
            $request->user(),
            $request,
        );

        return response()->json($query->latest('assessed_on')->paginate(50));
    }

    public function exams(Request $request)
    {
        $org = $this->organization($request);
        $this->featureEnabled($org, 'assessments');
        $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'status' => ['nullable', 'string', 'max:20'],
            'kind' => ['nullable', Rule::in(['theory', 'practical', 'mock'])],
            'student_id' => ['nullable', 'integer'],
        ]);
        $base = $this->driving->scopedViaStudent(
            DrivingExamBooking::query()->with([
                'student:id,student_number,full_name,branch_id',
                'enrolment:id,course_id,package_id,course:id,code,name,licence_category',
                'instructor:id,full_name',
                'invoice:id,invoice_number,status,amount',
            ]),
            $request->user(),
            $request,
        );
        if ($from = $request->input('from')) {
            $base->whereDate('scheduled_on', '>=', $from);
        }
        if ($to = $request->input('to')) {
            $base->whereDate('scheduled_on', '<=', $to);
        }
        if ($status = $request->input('status')) {
            if ($status === 'scheduled') {
                $base->whereIn('status', ['scheduled', 'booked']);
            } else {
                $base->where('status', $status);
            }
        }
        if ($kind = $request->input('kind')) {
            $base->where('kind', $kind);
        }
        if ($studentId = (int) $request->input('student_id')) {
            $base->where('student_id', $studentId);
        }
        $upcoming = (clone $base)
            ->where('scheduled_on', '>=', now()->toDateString())
            ->whereIn('status', ['draft', 'scheduled', 'booked', 'in_progress'])
            ->orderBy('scheduled_on')
            ->orderBy('scheduled_time')
            ->limit(200)
            ->get();
        $recent = (clone $base)
            ->where(function ($query) {
                $query->where('scheduled_on', '<', now()->toDateString())
                    ->orWhereNotIn('status', ['draft', 'scheduled', 'booked', 'in_progress']);
            })
            ->orderByDesc('scheduled_on')
            ->limit(200)
            ->get();

        return response()->json(['data' => ['upcoming' => $upcoming, 'recent' => $recent]]);
    }

    public function storeExamBooking(Request $request)
    {
        $org = $this->organization($request);
        $this->featureEnabled($org, 'assessments');
        $data = $request->validate([
            'student_id' => ['required', 'integer'],
            'enrolment_id' => ['nullable', 'integer'],
            'instructor_id' => ['nullable', 'integer'],
            'kind' => ['required', Rule::in(['theory', 'practical', 'mock'])],
            'status' => ['nullable', Rule::in(['draft', 'scheduled'])],
            'scheduled_on' => ['required', 'date', 'after_or_equal:today'],
            'scheduled_time' => ['nullable', 'string', 'max:10'],
            'location' => ['nullable', 'string', 'max:160'],
            'licence_category' => ['nullable', 'string', 'max:10'],
            'examiner' => ['nullable', 'string', 'max:120'],
            'eligibility' => ['nullable', 'array'],
            'override_reason' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);
        $student = $this->findStudent($request, DrivingStudent::query()->where('organization_id', $org->id)->whereKey($data['student_id'])->firstOrFail());
        if (! empty($data['enrolment_id'])) {
            $ownsEnrolment = DrivingEnrolment::query()
                ->where('organization_id', $org->id)
                ->where('student_id', $student->id)
                ->whereKey($data['enrolment_id'])
                ->exists();
            if (! $ownsEnrolment) {
                throw ValidationException::withMessages([
                    'enrolment_id' => ['Choose an enrolment that belongs to this student.'],
                ]);
            }
        }
        if (! empty($data['instructor_id'])) {
            $instructor = DrivingInstructor::query()
                ->where('organization_id', $org->id)
                ->whereKey($data['instructor_id'])
                ->first();
            if (! $instructor) {
                throw ValidationException::withMessages([
                    'instructor_id' => ['Choose an instructor from this school.'],
                ]);
            }
        }
        $this->assertExamEligibility($data['eligibility'] ?? [], $data['override_reason'] ?? null);
        $previousAttempts = (int) DrivingExamBooking::query()
            ->where('organization_id', $org->id)
            ->where('student_id', $student->id)
            ->where('kind', $data['kind'])
            ->whereNotIn('status', ['draft', 'cancelled'])
            ->max('attempt_number');
        $licenceCategory = $data['licence_category']
            ?? ($data['enrolment_id'] ?? null
                ? DrivingEnrolment::query()->whereKey($data['enrolment_id'])->with('course:id,licence_category')->first()?->course?->licence_category
                : null);
        $attemptNumber = $previousAttempts + 1;
        $isDraft = ($data['status'] ?? 'scheduled') === 'draft';
        $fee = $isDraft ? 0.0 : $this->examFeeFor($org, $data['kind'], $attemptNumber);
        $booking = DB::transaction(function () use ($data, $org, $request, $student, $licenceCategory, $attemptNumber, $fee) {
            $booking = DrivingExamBooking::query()->create([
                ...$data,
                'licence_category' => $licenceCategory,
                'organization_id' => $org->id,
                'branch_id' => $student->branch_id,
                'status' => $data['status'] ?? 'scheduled',
                'attempt_number' => $attemptNumber,
                'created_by' => $request->user()->id,
                'fee_amount' => $fee,
            ]);
            $booking->update(['reference' => 'EXM-'.str_pad((string) $booking->id, 6, '0', STR_PAD_LEFT)]);
            $this->invoiceExamFee($org, $request, $booking, $fee, $data['kind'], $attemptNumber);

            return $booking;
        });
        $this->audit->logModel($request->user(), 'create', $booking);

        return response()->json([
            'data' => $booking->load(['student:id,student_number,full_name', 'enrolment.course:id,name,licence_category', 'instructor:id,full_name', 'invoice:id,invoice_number,status,amount']),
            'message' => $booking->status === 'draft' ? 'Examination saved as a draft.' : 'Examination scheduled.',
        ], 201);
    }

    protected function invoiceExamFee(Organization $org, Request $request, DrivingExamBooking $booking, float $fee, string $kind, int $attemptNumber): ?DrivingInvoice
    {
        if ($fee <= 0) {
            return null;
        }
        $invoice = $this->driving->createInvoice($org, $request->user(), [
            'student_id' => (int) $booking->student_id,
            'enrolment_id' => $booking->enrolment_id ? (int) $booking->enrolment_id : null,
            'branch_id' => $booking->branch_id ? (int) $booking->branch_id : null,
            'kind' => 'exam_fee',
            'amount' => $fee,
            'issued_on' => now()->toDateString(),
            'notes' => sprintf(
                '%s examination fee · attempt %d · reference %s',
                ucfirst($kind),
                $attemptNumber,
                $booking->reference ?: 'n/a',
            ),
        ]);
        $booking->forceFill(['fee_amount' => $fee, 'invoice_id' => $invoice->id])->save();

        return $invoice;
    }

    public function updateExamBooking(Request $request, DrivingExamBooking $examBooking)
    {
        $examBooking->loadMissing('student');
        $org = $this->organization($request);
        $this->featureEnabled($org, 'assessments');
        $studentBranch = $examBooking->branch_id ?? $examBooking->student?->branch_id;
        $this->owns($request, (int) $examBooking->organization_id, $studentBranch);
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(['draft', 'scheduled', 'booked', 'in_progress', 'completed', 'passed', 'failed', 'absent', 'cancelled'])],
            'score' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'scheduled_on' => ['sometimes', 'date'],
            'scheduled_time' => ['nullable', 'string', 'max:10'],
            'location' => ['nullable', 'string', 'max:160'],
            'licence_category' => ['nullable', 'string', 'max:10'],
            'examiner' => ['nullable', 'string', 'max:120'],
            'instructor_id' => ['nullable', 'integer'],
            'practical' => ['nullable', 'array'],
            'recommendations' => ['nullable', 'string', 'max:5000'],
            'retake_recommended' => ['nullable', 'boolean'],
            'eligibility' => ['nullable', 'array'],
            'override_reason' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:500'],
            'notify' => ['nullable', 'boolean'],
        ]);
        if (! empty($data['instructor_id'])) {
            $ownsInstructor = DrivingInstructor::query()
                ->where('organization_id', $org->id)
                ->whereKey($data['instructor_id'])
                ->exists();
            if (! $ownsInstructor) {
                throw ValidationException::withMessages([
                    'instructor_id' => ['Choose an instructor from this school.'],
                ]);
            }
        }
        $this->assertExamEligibility(
            $data['eligibility'] ?? [],
            $data['override_reason'] ?? $examBooking->override_reason,
        );
        if (array_key_exists('status', $data)) {
            if ($data['status'] === 'in_progress' && ! $examBooking->started_at) {
                $data['started_at'] = now();
            }
            if (in_array($data['status'], ['completed', 'passed', 'failed', 'absent'], true)) {
                $data['completed_at'] = now();
            }
        }
        if ($request->boolean('notify')) {
            $message = sprintf(
                'Your %s examination on %s%s has been updated. Reference %s.',
                ucfirst((string) $examBooking->kind),
                $examBooking->scheduled_on?->format('d M Y') ?? now()->format('d M Y'),
                $examBooking->scheduled_time ? ' at '.$examBooking->scheduled_time : '',
                $examBooking->reference ?: 'n/a',
            );
            $this->driving->queueNotice(
                (int) $org->id,
                (int) $examBooking->student_id,
                'exam',
                $message,
                'driving_exam_booking',
                (int) $examBooking->id,
                $examBooking->branch_id ? (int) $examBooking->branch_id : null,
            );
            $data['notified_at'] = now();
        }
        unset($data['notify']);
        $wasDraft = $examBooking->status === 'draft';
        $old = $examBooking->only(array_keys($data));
        $examBooking->update($data);
        if ($wasDraft && ! in_array($examBooking->status, ['draft', 'cancelled'], true) && ! $examBooking->invoice_id) {
            $fee = $this->examFeeFor($org, (string) $examBooking->kind, (int) $examBooking->attempt_number);
            $this->invoiceExamFee($org, $request, $examBooking, $fee, (string) $examBooking->kind, (int) $examBooking->attempt_number);
        }
        $this->audit->logModel($request->user(), 'update', $examBooking, $old);

        return response()->json([
            'data' => $examBooking->fresh([
                'student:id,student_number,full_name',
                'enrolment.course:id,name,licence_category',
                'instructor:id,full_name',
                'invoice:id,invoice_number,status,amount',
            ]),
        ]);
    }

    public function examSettings(Request $request)
    {
        $org = $this->organization($request);
        $this->featureEnabled($org, 'assessments');

        return response()->json(['data' => $this->examSettingsPayload($org)]);
    }

    public function updateExamSettings(Request $request)
    {
        $org = $this->organization($request);
        $this->featureEnabled($org, 'assessments');
        $data = $request->validate([
            'pass_mark' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'attempt_limit' => ['nullable', 'integer', 'min:0', 'max:20'],
            'retake_fee' => ['nullable', 'numeric', 'min:0'],
            'theory_fee' => ['nullable', 'numeric', 'min:0'],
            'practical_fee' => ['nullable', 'numeric', 'min:0'],
            'mock_fee' => ['nullable', 'numeric', 'min:0'],
            'eligibility' => ['nullable', 'array'],
            'notifications' => ['nullable', 'array'],
            'practical_template' => ['nullable', 'array'],
            'practical_template.*' => ['string', 'max:120'],
        ]);
        $defaults = $this->examSettingsDefaults();
        $settings = DrivingExamSetting::query()->firstOrNew(['organization_id' => $org->id]);
        $settings->fill([
            'pass_mark' => $data['pass_mark'] ?? $defaults['pass_mark'],
            'attempt_limit' => $data['attempt_limit'] ?? $defaults['attempt_limit'],
            'retake_fee' => $data['retake_fee'] ?? $defaults['retake_fee'],
            'theory_fee' => $data['theory_fee'] ?? $defaults['theory_fee'],
            'practical_fee' => $data['practical_fee'] ?? $defaults['practical_fee'],
            'mock_fee' => $data['mock_fee'] ?? $defaults['mock_fee'],
            'eligibility' => array_merge($defaults['eligibility'], $data['eligibility'] ?? []),
            'notifications' => array_merge($defaults['notifications'], $data['notifications'] ?? []),
            'practical_template' => array_values($data['practical_template'] ?? $defaults['practical_template']),
        ]);
        $settings->save();
        $this->audit->logModel($request->user(), 'update', $settings);

        return response()->json([
            'data' => $this->examSettingsPayload($org),
            'message' => 'Examination settings saved.',
        ]);
    }

    public function raiseExamRetakeFee(Request $request, DrivingExamBooking $examBooking)
    {
        $org = $this->organization($request);
        $this->featureEnabled($org, 'assessments');
        $this->featureEnabled($org, 'fees');
        $examBooking->loadMissing('student');
        $this->owns($request, (int) $examBooking->organization_id, $examBooking->branch_id ?? $examBooking->student?->branch_id);
        if ($examBooking->status === 'passed') {
            throw ValidationException::withMessages([
                'status' => ['A passed examination does not require a retake fee.'],
            ]);
        }
        $data = $request->validate(['amount' => ['nullable', 'numeric', 'min:0.01']]);
        $settings = $this->examSettingsPayload($org);
        $amount = (float) ($data['amount'] ?? $settings['retake_fee']);
        if ($amount <= 0) {
            throw ValidationException::withMessages([
                'amount' => ['Set a retake fee in Examination settings or enter an amount.'],
            ]);
        }
        $invoice = $this->driving->createInvoice($org, $request->user(), [
            'student_id' => (int) $examBooking->student_id,
            'enrolment_id' => $examBooking->enrolment_id ? (int) $examBooking->enrolment_id : null,
            'branch_id' => $examBooking->branch_id ? (int) $examBooking->branch_id : null,
            'kind' => 'exam_retake',
            'amount' => $amount,
            'issued_on' => now()->toDateString(),
            'notes' => sprintf(
                'Retake fee · %s examination · attempt %d · reference %s',
                ucfirst((string) $examBooking->kind),
                (int) $examBooking->attempt_number,
                $examBooking->reference ?: 'n/a',
            ),
        ]);
        $examBooking->forceFill([
            'fee_amount' => $amount,
            'invoice_id' => $invoice->id,
        ])->save();
        $this->audit->logModel($request->user(), 'create', $invoice);

        return response()->json([
            'data' => $invoice->load('student:id,student_number,full_name'),
            'message' => 'Retake fee added to the learner\'s invoices.',
        ], 201);
    }

    protected function assertExamEligibility(array $eligibility, ?string $overrideReason): void
    {
        $failed = collect($eligibility)->contains(
            fn ($row) => is_array($row) && array_key_exists('passed', $row) && ! $row['passed'],
        );
        if ($failed && trim((string) $overrideReason) === '') {
            throw ValidationException::withMessages([
                'override_reason' => ['This learner is not eligible for the examination. Record an authorisation reason to override.'],
            ]);
        }
    }

    protected function examSettingsDefaults(): array
    {
        return [
            'pass_mark' => 70,
            'attempt_limit' => 1,
            'retake_fee' => 0,
            'theory_fee' => 0,
            'practical_fee' => 0,
            'mock_fee' => 0,
            'eligibility' => [
                'enrolment' => true,
                'theory_progress' => false,
                'practical_progress' => false,
                'attendance' => false,
                'fees' => false,
                'documents' => false,
            ],
            'notifications' => [
                'on_schedule' => true,
                'remind_before' => true,
                'on_result' => true,
            ],
            'practical_template' => [
                'Pre-drive checks',
                'Vehicle controls',
                'Moving off and stopping',
                'Steering and road position',
                'Observation and mirror use',
                'Junctions and roundabouts',
                'Parking',
                'Hill start',
                'Emergency stop',
            ],
        ];
    }

    protected function examSettingsPayload(Organization $org): array
    {
        $defaults = $this->examSettingsDefaults();
        $settings = DrivingExamSetting::query()->where('organization_id', $org->id)->first();
        if (! $settings) {
            return [...$defaults, 'saved' => false];
        }

        return [
            'pass_mark' => (float) $settings->pass_mark,
            'attempt_limit' => (int) $settings->attempt_limit,
            'retake_fee' => (float) $settings->retake_fee,
            'theory_fee' => (float) $settings->theory_fee,
            'practical_fee' => (float) $settings->practical_fee,
            'mock_fee' => (float) $settings->mock_fee,
            'eligibility' => array_merge($defaults['eligibility'], $settings->eligibility ?? []),
            'notifications' => array_merge($defaults['notifications'], $settings->notifications ?? []),
            'practical_template' => array_values($settings->practical_template ?: $defaults['practical_template']),
            'saved' => true,
        ];
    }

    public function storeAssessment(Request $request)
    {
        $org = $this->organization($request);
        $this->featureEnabled($org, 'assessments');
        $data = $request->validate([
            'student_id' => ['required', 'integer'],
            'enrolment_id' => ['nullable', 'integer'],
            'instructor_id' => ['nullable', 'integer'],
            'kind' => ['required', Rule::in(['theory', 'practical', 'mock'])],
            'title' => ['required', 'string', 'max:160'],
            'score' => ['required', 'numeric', 'min:0'],
            'max_score' => ['nullable', 'numeric', 'min:1', 'max:1000'],
            'comments' => ['nullable', 'string', 'max:2000'],
            'assessed_on' => ['required', 'date'],
        ]);
        $max = (float) ($data['max_score'] ?? 100);
        if ((float) $data['score'] > $max) {
            throw ValidationException::withMessages([
                'score' => ['The score cannot be higher than the maximum score.'],
            ]);
        }
        $student = $this->findStudent($request, DrivingStudent::query()->where('organization_id', $org->id)->whereKey($data['student_id'])->firstOrFail());
        if (! empty($data['enrolment_id'])) {
            $ownsEnrolment = DrivingEnrolment::query()
                ->where('organization_id', $org->id)
                ->where('student_id', $student->id)
                ->whereKey($data['enrolment_id'])
                ->exists();
            if (! $ownsEnrolment) {
                throw ValidationException::withMessages([
                    'enrolment_id' => ['Choose an enrolment that belongs to this student.'],
                ]);
            }
        }
        if (! empty($data['instructor_id'])) {
            $instructor = DrivingInstructor::query()
                ->where('organization_id', $org->id)
                ->whereKey($data['instructor_id'])
                ->first();
            if (! $instructor) {
                throw ValidationException::withMessages([
                    'instructor_id' => ['Choose an instructor from this school.'],
                ]);
            }
            if ($instructor->branch_id && $student->branch_id && (int) $instructor->branch_id !== (int) $student->branch_id) {
                throw ValidationException::withMessages([
                    'instructor_id' => ['The instructor belongs to a different branch from the student.'],
                ]);
            }
        }
        $assessment = DrivingAssessment::query()->create([
            ...$data,
            'organization_id' => $org->id,
            'branch_id' => $student->branch_id,
            'max_score' => $max,
            'passed' => (float) $data['score'] >= ($max * 0.5),
            'official_exam' => false,
        ]);
        $this->audit->logModel($request->user(), 'create', $assessment);

        return response()->json([
            'data' => $assessment->load(['student:id,student_number,full_name', 'instructor:id,full_name']),
            'message' => 'Saved as a school assessment. This is not an official licensing result.',
        ], 201);
    }

    public function invoices(Request $request)
    {
        $org = $this->organization($request);
        $this->featureEnabled($org, 'fees');
        $query = $this->driving->scoped(
            DrivingInvoice::query()->with([
                'student:id,student_number,full_name,phone,email,id_document_number',
                'latestPayment',
            ]),
            $request->user(),
            $request,
        );
        if ($status = $request->input('status')) {
            $query->where('status', $status);
        }
        if ($studentId = (int) $request->input('student_id')) {
            $query->where('student_id', $studentId);
        }
        $page = $query->latest('id')->paginate(min(max((int) $request->input('per_page', 50), 1), 100));
        $outstanding = $this->driving->invoiceOutstandingsById($page->getCollection());
        $page->getCollection()->transform(function (DrivingInvoice $invoice) use ($outstanding) {
            $invoice->setAttribute('outstanding', $outstanding[(int) $invoice->id] ?? 0.0);

            return $invoice;
        });

        return response()->json($page);
    }

    public function feesOverview(Request $request)
    {
        $org = $this->organization($request);
        $this->featureEnabled($org, 'fees');

        return response()->json([
            'data' => $this->driving->feesOverview($request->user(), $request, (int) $org->id),
        ]);
    }

    public function storeInvoice(Request $request)
    {
        $org = $this->organization($request);
        $this->featureEnabled($org, 'fees');
        $data = $request->validate([
            'student_id' => ['required', 'integer'],
            'enrolment_id' => ['nullable', 'integer'],
            'kind' => ['nullable', 'string', 'max:30'],
            'amount' => ['required', 'numeric', 'min:0'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'issued_on' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $student = $this->findStudent($request, DrivingStudent::query()->where('organization_id', $org->id)->whereKey($data['student_id'])->firstOrFail());
        $data['branch_id'] = $student->branch_id;

        return response()->json(['data' => $this->driving->createInvoice($org, $request->user(), $data)], 201);
    }

    public function storePayment(Request $request)
    {
        $org = $this->organization($request);
        $this->featureEnabled($org, 'fees');
        $data = $request->validate([
            'invoice_id' => ['required', 'integer'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'method' => ['required', Rule::in(['cash', 'bank', 'card', 'mpesa'])],
            'reference' => ['nullable', 'string', 'max:80'],
            'received_on' => ['nullable', 'date'],
        ]);
        $payment = $this->driving->takePayment($org, $request->user(), $data);
        $payment->load([
            'student:id,student_number,full_name,phone,email,id_document_number',
            'invoice:id,invoice_number,kind,amount,discount,status,student_id',
        ]);
        $payment->setAttribute(
            'outstanding',
            $payment->invoice ? $this->driving->invoiceOutstanding($payment->invoice) : 0,
        );

        return response()->json([
            'data' => $payment,
            'message' => $data['method'] === 'mpesa'
                ? 'Receipt recorded. It is not a Safaricom-confirmed M-Pesa payment until a configured callback matches it.'
                : 'Payment recorded.',
        ], 201);
    }

    public function storeRefund(Request $request, DrivingPayment $payment)
    {
        $org = $this->organization($request);
        $this->featureEnabled($org, 'fees');
        $payment->loadMissing('invoice');
        $this->owns($request, (int) $payment->organization_id, $payment->invoice?->branch_id);
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'reason' => ['required', 'string', 'max:255'],
        ]);

        return response()->json([
            'data' => $this->driving->refund($org, $request->user(), $payment, (float) $data['amount'], $data['reason']),
        ], 201);
    }

    public function expenses(Request $request)
    {
        $org = $this->organization($request);
        $this->featureEnabled($org, 'expenses');
        $query = $this->driving->scoped(DrivingExpense::query(), $request->user(), $request);
        if ($request->input('format') === 'csv') {
            return $this->csv('expenses.csv', ['Date', 'Category', 'Amount', 'Method'], $query->orderByDesc('spent_on')->get()->map(fn ($row) => [
                optional($row->spent_on)->toDateString(), $row->category, $row->amount, $row->method,
            ]));
        }

        return response()->json($query->orderByDesc('spent_on')->paginate(50));
    }

    public function storeExpense(Request $request)
    {
        $org = $this->organization($request);
        $this->featureEnabled($org, 'expenses');
        $data = $request->validate([
            'category' => ['required', 'string', 'max:80'],
            'amount' => ['required', 'numeric', 'min:0'],
            'spent_on' => ['required', 'date'],
            'branch_id' => ['nullable', 'integer'],
            'supplier' => ['nullable', 'string', 'max:160'],
            'method' => ['nullable', Rule::in(['cash', 'bank', 'card', 'mpesa'])],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);
        $expense = DrivingExpense::query()->create([
            ...$data,
            'organization_id' => $org->id,
            'branch_id' => $this->driving->requireBranchId($request->user(), isset($data['branch_id']) ? (int) $data['branch_id'] : null, $request),
            'method' => $data['method'] ?? 'cash',
            'recorded_by' => $request->user()->id,
            'status' => 'recorded',
        ]);
        $this->audit->logModel($request->user(), 'create', $expense);

        return response()->json(['data' => $expense], 201);
    }

    public function reports(Request $request)
    {
        $org = $this->organization($request);
        $validated = $request->validate([
            'report' => ['nullable', Rule::in([
                'revenue', 'enrolments', 'outstanding', 'lessons', 'vehicles', 'expenses',
                'course_performance', 'instructor_performance', 'lesson_attendance',
                'completions', 'exams', 'vehicle_utilisation', 'branch_comparison', 'fuel',
            ])],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);
        $report = $validated['report'] ?? 'revenue';
        $from = $validated['from'] ?? now()->startOfMonth()->toDateString();
        $to = $validated['to'] ?? now()->toDateString();
        $rows = match ($report) {
            'enrolments' => $this->driving->scoped(DrivingStudent::query()->with('branch:id,branch_name'), $request->user(), $request)
                ->whereBetween('registered_on', [$from, $to])
                ->orderBy('registered_on')
                ->get(['id', 'branch_id', 'student_number', 'full_name', 'registered_on', 'status']),
            'outstanding' => $this->driving->scoped(DrivingInvoice::query()->with('branch:id,branch_name'), $request->user(), $request)
                ->where('status', 'open')
                ->get()
                ->map(function (DrivingInvoice $invoice) {
                    $invoice->setAttribute('outstanding', $this->driving->invoiceOutstanding($invoice));
                    $age = $invoice->issued_on ? (int) $invoice->issued_on->startOfDay()->diffInDays(now()->startOfDay()) : 0;
                    $invoice->setAttribute('age_days', $age);
                    $invoice->setAttribute('age_bucket', $age <= 30 ? '0–30 days' : ($age <= 60 ? '31–60 days' : '60+ days'));

                    return $invoice;
                }),
            'lessons' => $this->driving->scoped(DrivingLesson::query()->with('branch:id,branch_name'), $request->user(), $request)
                ->whereBetween('starts_at', [Carbon::parse($from)->startOfDay(), Carbon::parse($to)->endOfDay()])
                ->get(['id', 'branch_id', 'lesson_type', 'status', 'starts_at', 'attendance']),
            'vehicles' => $this->driving->scoped(DrivingVehicle::query()->with('branch:id,branch_name'), $request->user(), $request)->get(),
            'expenses' => $this->driving->scoped(DrivingExpense::query()->with('branch:id,branch_name'), $request->user(), $request)
                ->whereBetween('spent_on', [$from, $to])
                ->get(),
            'course_performance' => $this->driving->scoped(DrivingEnrolment::query()->with('course:id,name,code'), $request->user(), $request)
                ->whereBetween('enrolled_on', [$from, $to])
                ->get()
                ->groupBy('course_id')
                ->map(function ($group) {
                    $course = $group->first()->course;
                    $progress = $group->avg(fn (DrivingEnrolment $row) => (int) $row->lessons_required > 0
                        ? min(100, ((int) $row->lessons_completed / (int) $row->lessons_required) * 100)
                        : 0);

                    return [
                        'course' => $course->name ?? 'Course',
                        'code' => $course->code ?? '',
                        'enrolments' => $group->count(),
                        'active' => $group->where('status', 'active')->count(),
                        'completed' => $group->where('status', 'completed')->count(),
                        'avg_progress' => (int) round($progress),
                        'revenue' => round((float) $group->sum('price'), 2),
                    ];
                })
                ->sortByDesc('enrolments')
                ->values(),
            'instructor_performance' => $this->driving->scoped(DrivingLesson::query(), $request->user(), $request)
                ->whereBetween('starts_at', [Carbon::parse($from)->startOfDay(), Carbon::parse($to)->endOfDay()])
                ->selectRaw("instructor_id, count(*) as lessons, sum(case when status = 'completed' then 1 else 0 end) as completed, sum(case when status = 'no_show' then 1 else 0 end) as no_shows")
                ->groupBy('instructor_id')
                ->with('instructor:id,instructor_number,full_name,lesson_pay')
                ->get()
                ->map(function ($row) {
                    $total = (int) $row->lessons;
                    $completed = (int) $row->completed;

                    return [
                        'instructor' => $row->instructor?->full_name ?? 'Instructor',
                        'number' => $row->instructor?->instructor_number ?? '',
                        'lessons' => $total,
                        'completed' => $completed,
                        'no_shows' => (int) $row->no_shows,
                        'completion_rate' => $total > 0 ? (int) round(($completed / $total) * 100) : 0,
                        'earnings' => round($completed * (float) ($row->instructor?->lesson_pay ?? 0), 2),
                    ];
                })
                ->sortByDesc('completed')
                ->values(),
            'lesson_attendance' => $this->driving->scoped(DrivingLesson::query()->with(['branch:id,branch_name', 'instructor:id,full_name']), $request->user(), $request)
                ->whereBetween('starts_at', [Carbon::parse($from)->startOfDay(), Carbon::parse($to)->endOfDay()])
                ->whereNotNull('attendance')
                ->orderByDesc('starts_at')
                ->get()
                ->map(fn (DrivingLesson $row) => [
                    'branch' => $row->branch?->branch_name ?? 'Unassigned',
                    'starts_at' => $row->starts_at?->toDateTimeString(),
                    'instructor' => $row->instructor?->full_name ?? 'Instructor',
                    'type' => $row->lesson_type,
                    'attendance' => $row->attendance,
                    'status' => $row->status,
                ]),
            'completions' => $this->driving->scoped(DrivingEnrolment::query()->with(['branch:id,branch_name', 'student:id,student_number,full_name,branch_id', 'course:id,name']), $request->user(), $request)
                ->where('status', 'completed')
                ->whereBetween('updated_at', [Carbon::parse($from)->startOfDay(), Carbon::parse($to)->endOfDay()])
                ->get()
                ->map(fn (DrivingEnrolment $row) => [
                    'branch' => $row->branch?->branch_name ?? 'Unassigned',
                    'student_number' => $row->student?->student_number ?? '',
                    'student' => $row->student?->full_name ?? 'Student',
                    'course' => $row->course?->name ?? 'Course',
                    'enrolled_on' => $row->enrolled_on?->toDateString(),
                    'completed_on' => $row->updated_at?->toDateString(),
                ]),
            'exams' => $this->driving->scopedViaStudent(DrivingAssessment::query()->with(['student:id,student_number,full_name']), $request->user(), $request)
                ->whereBetween('assessed_on', [$from, $to])
                ->orderByDesc('assessed_on')
                ->get()
                ->map(fn (DrivingAssessment $row) => [
                    'student_number' => $row->student?->student_number ?? '',
                    'student' => $row->student?->full_name ?? 'Student',
                    'kind' => $row->kind,
                    'title' => $row->title,
                    'score' => (float) $row->score,
                    'max_score' => (float) $row->max_score,
                    'result' => $row->passed ? 'passed' : 'failed',
                    'official' => $row->official_exam ? 'yes' : 'no',
                    'assessed_on' => $row->assessed_on?->toDateString(),
                ]),
            'vehicle_utilisation' => $this->driving->scoped(DrivingVehicle::query()->with('branch:id,branch_name'), $request->user(), $request)
                ->orderBy('registration_number')
                ->get()
                ->map(function (DrivingVehicle $vehicle) use ($from, $to) {
                    $lessons = DrivingLesson::query()
                        ->where('organization_id', $vehicle->organization_id)
                        ->where('vehicle_id', $vehicle->id)
                        ->whereBetween('starts_at', [Carbon::parse($from)->startOfDay(), Carbon::parse($to)->endOfDay()]);
                    $total = (clone $lessons)->count();
                    $completed = (clone $lessons)->where('status', 'completed')->count();
                    $serviceCost = (float) DrivingVehicleService::query()
                        ->where('organization_id', $vehicle->organization_id)
                        ->where('vehicle_id', $vehicle->id)
                        ->whereBetween('serviced_on', [$from, $to])
                        ->sum('cost');

                    return [
                        'branch' => $vehicle->branch?->branch_name ?? 'Unassigned',
                        'registration_number' => $vehicle->registration_number,
                        'make' => $vehicle->make ?? '',
                        'model' => $vehicle->model ?? '',
                        'status' => $vehicle->status,
                        'lessons' => $total,
                        'completed' => $completed,
                        'utilisation' => $total > 0 ? (int) round(($completed / $total) * 100) : 0,
                        'service_cost' => round($serviceCost, 2),
                    ];
                }),
            'branch_comparison' => $this->driving->branchComparison($request->user(), $org->id, $from, $to),
            'fuel' => $this->driving->scoped(DrivingFuelLog::query()->with(['vehicle:id,registration_number', 'branch:id,branch_name']), $request->user(), $request)
                ->whereBetween('filled_on', [$from, $to])
                ->orderBy('filled_on')
                ->get()
                ->map(fn (DrivingFuelLog $row) => [
                    'branch' => $row->branch?->branch_name ?? 'Unassigned',
                    'filled_on' => $row->filled_on?->toDateString(),
                    'registration_number' => $row->vehicle?->registration_number ?? '',
                    'litres' => (float) $row->litres,
                    'cost' => (float) $row->cost,
                    'odometer' => $row->odometer,
                    'station' => $row->station,
                ]),
            default => $this->driving->scopedPayments($request->user(), $request)
                ->with('branch:id,branch_name')
                ->whereBetween('received_on', [$from, $to])
                ->orderBy('received_on')
                ->get(),
        };

        if ($request->input('format') === 'csv') {
            return $this->csv(
                'driving-'.$report.'.csv',
                $this->reportHeader($report),
                $rows->map(fn ($row) => $this->reportRow($report, $row)),
            );
        }

        return response()->json([
            'report' => $report,
            'from' => $from,
            'to' => $to,
            'note' => 'Collected amounts are receipts, not profit. Expenses are listed separately.',
            'data' => $rows,
        ]);
    }

    public function notifications(Request $request)
    {
        $this->organization($request);
        $query = $this->driving->scopedViaStudent(
            DrivingNotification::query()->with('student:id,full_name,student_number'),
            $request->user(),
            $request,
        );

        return response()->json($query->latest('id')->paginate(50));
    }

    public function settings(Request $request)
    {
        $org = $this->organization($request);
        $settings = is_array($org->module_settings) ? ($org->module_settings['driving'] ?? []) : [];
        $notificationSettings = NotificationSettingsResolver::forOrganization($org);
        $monthStart = now()->startOfMonth()->toDateString();
        $monthEnd = now()->endOfMonth()->toDateString();

        return response()->json(['data' => [
            ...$settings,
            'school_name' => trim((string) ($settings['school_name'] ?? '')) ?: (string) $org->org_name,
            'organization' => [
                'id' => (int) $org->id,
                'name' => (string) $org->org_name,
                'code' => (string) $org->company_code,
                'email' => $org->org_email,
                'phone' => $org->primary_tel,
                'secondary_phone' => $org->secondary_tel,
                'address' => $org->org_address,
                'pin' => $org->org_pin,
                'vat_regno' => $org->vat_regno,
                'primary_color' => Organization::normalizePrimaryColor($org->primary_color),
                'has_logo' => Organization::logoIsStoredFile($org->logo),
            ],
            'counts' => [
                'branches' => Branch::query()->where('organization_id', $org->id)->where('is_active', true)->count(),
                'staff' => DrivingStaff::query()->where('organization_id', $org->id)->where('is_active', true)->count(),
                'students' => DrivingStudent::query()->where('organization_id', $org->id)->where('status', 'active')->count(),
                'vehicles' => DrivingVehicle::query()->where('organization_id', $org->id)->where('status', '!=', 'inactive')->count(),
                'instructors' => DrivingInstructor::query()->where('organization_id', $org->id)->where('status', '!=', 'inactive')->count(),
            ],
            'messaging_status' => NotificationSettingsResolver::describe($notificationSettings, $org),
            'queued_messages' => $this->driving->queuedNoticeCount(
                $org,
                $this->driving->branchFilterId($request->user(), $request),
            ),
            'mpesa_status' => MpesaSettingsResolver::describe(MpesaSettingsResolver::forOrganization($org)),
            'payroll_snapshot' => [
                'period' => now()->format('Y-m'),
                'staff' => DrivingStaff::query()->where('organization_id', $org->id)->where('is_active', true)->count(),
                'attendance_records' => DrivingStaffAttendance::query()
                    ->where('organization_id', $org->id)
                    ->whereBetween('work_date', [$monthStart, $monthEnd])
                    ->count(),
                'pay_items' => DrivingStaffPayItem::query()
                    ->where('organization_id', $org->id)
                    ->whereDate('period', $monthStart)
                    ->count(),
            ],
        ]]);
    }

    public function messagingSettings(Request $request)
    {
        return response()->json([
            'data' => $this->messagingPayload(
                $this->organization($request),
                $this->driving->branchFilterId($request->user(), $request),
            ),
        ]);
    }

    public function updateMessagingSettings(Request $request)
    {
        $org = $this->organization($request);
        $data = $request->validate([
            'sms_enabled' => ['sometimes', 'boolean'],
            'africas_talking_username' => ['sometimes', 'nullable', 'string', 'max:120'],
            'africas_talking_api_key' => ['sometimes', 'nullable', 'string', 'max:250'],
            'africas_talking_sender_id' => ['sometimes', 'nullable', 'string', 'max:20'],
            'email_enabled' => ['sometimes', 'boolean'],
            'email_from_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'email_from_address' => ['sometimes', 'nullable', 'email', 'max:250'],
            'smtp_enabled' => ['sometimes', 'boolean'],
            'smtp_host' => ['sometimes', 'nullable', 'string', 'max:200'],
            'smtp_port' => ['sometimes', 'integer', 'min:1', 'max:65535'],
            'smtp_username' => ['sometimes', 'nullable', 'string', 'max:200'],
            'smtp_password' => ['sometimes', 'nullable', 'string', 'max:250'],
            'smtp_encryption' => ['sometimes', 'in:tls,ssl,none'],
            'reminder_hours' => ['sometimes', 'integer', 'min:1', 'max:168'],
            'queue_reminders' => ['sometimes', 'boolean'],
        ]);

        $current = is_array($org->module_settings['notifications'] ?? null)
            ? $org->module_settings['notifications']
            : [];
        $notificationInput = array_intersect_key(
            $data,
            array_flip(array_keys(NotificationSettingsResolver::defaults())),
        );
        $merged = NotificationSettingsResolver::mergeStored($current, $notificationInput);
        // The driving module only delivers SMS through Africa's Talking.
        $merged['notifications']['sms_provider'] = 'africas_talking';
        $org->putModuleSettingsSection('notifications', $merged['notifications']);

        if (array_key_exists('reminder_hours', $data) || array_key_exists('queue_reminders', $data)) {
            $drivingSettings = is_array($org->module_settings['driving'] ?? null)
                ? $org->module_settings['driving']
                : [];
            if (array_key_exists('reminder_hours', $data)) {
                $drivingSettings['reminder_hours'] = (int) $data['reminder_hours'];
            }
            if (array_key_exists('queue_reminders', $data)) {
                $drivingSettings['sms_enabled'] = (bool) $data['queue_reminders'];
            }
            $org->putModuleSettingsSection('driving', $drivingSettings);
        }
        $this->audit->log(
            $request->user(),
            'update',
            'organizations',
            $org->id,
            null,
            ['messaging_settings' => array_keys($data)],
            $request,
        );

        return response()->json([
            'data' => $this->messagingPayload(
                $org->fresh(),
                $this->driving->branchFilterId($request->user(), $request),
            ),
            'message' => 'Messaging settings saved.',
        ]);
    }

    public function testMessagingSms(Request $request)
    {
        $org = $this->organization($request);
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:30'],
            'message' => ['nullable', 'string', 'max:480'],
        ]);

        if (! $this->driving->messagingReady($org)) {
            throw ValidationException::withMessages([
                'phone' => "Save the Africa's Talking username, API key and sender ID before sending a test.",
            ]);
        }

        $message = trim((string) ($data['message'] ?? ''));
        if ($message === '') {
            $message = "CentrixERP test SMS from {$org->org_name}.";
        }

        $sent = app(AfricasTalkingSmsService::class)->send($org, $data['phone'], $message);
        if (! $sent) {
            throw ValidationException::withMessages([
                'phone' => "Africa's Talking rejected the message. Check the API key, sender ID and phone number.",
            ]);
        }

        return response()->json(['message' => 'Test SMS sent.']);
    }

    public function testMessagingEmail(Request $request)
    {
        $org = $this->organization($request);
        $data = $request->validate([
            'email' => ['required', 'email', 'max:250'],
        ]);

        $body = "This is a test email from {$org->org_name} (CentrixERP) sent "
            .now()->format('D d M Y H:i').'. If you received it, email delivery is configured correctly.';

        $sent = app(OrganizationMailSender::class)
            ->sendRaw($org, $data['email'], 'CentrixERP test email', $body);

        if (! $sent) {
            throw ValidationException::withMessages([
                'email' => 'Email could not be sent. Check the From address, SMTP host and credentials.',
            ]);
        }

        return response()->json(['message' => 'Test email sent.']);
    }

    public function sendQueuedNotifications(Request $request)
    {
        $org = $this->organization($request);

        if (! $this->driving->messagingReady($org)) {
            throw ValidationException::withMessages([
                'messaging' => "Configure Africa's Talking in Settings → SMS & email first.",
            ]);
        }

        $branchId = $this->driving->branchFilterId($request->user(), $request);
        $queued = $this->driving->queuedNoticeCount($org, $branchId);
        if ($queued === 0) {
            return response()->json([
                'data' => ['sent' => 0, 'failed' => 0],
                'message' => 'Nothing is waiting to be sent.',
            ]);
        }

        $result = $this->driving->dispatchQueuedNotices($org, 50, $branchId);

        return response()->json([
            'data' => $result,
            'message' => "Sent {$result['sent']} message(s); {$result['failed']} failed.",
        ]);
    }

    public function queueNotification(Request $request)
    {
        $org = $this->organization($request);
        $data = $request->validate([
            'student_id' => ['nullable', 'integer'],
            'message' => ['required', 'string', 'max:480'],
            'send_now' => ['sometimes', 'boolean'],
            'audience' => ['sometimes', Rule::in(['student', 'all_active'])],
        ]);

        $audience = $data['audience'] ?? (isset($data['student_id']) ? 'student' : 'all_active');
        $query = $this->driving->scoped(DrivingStudent::query(), $request->user(), $request);

        if ($audience === 'student') {
            if (empty($data['student_id'])) {
                throw ValidationException::withMessages(['student_id' => 'Choose a student.']);
            }
            $students = $query->whereKey($data['student_id'])->get();
            if ($students->isEmpty()) {
                throw ValidationException::withMessages(['student_id' => 'Student not found on this branch.']);
            }
        } else {
            $students = $query->where('status', 'active')->orderBy('id')->get();
        }

        if ($students->isEmpty()) {
            throw ValidationException::withMessages(['message' => 'There are no active students to message.']);
        }

        $queued = [];
        foreach ($students as $student) {
            $queued[] = $this->driving->queueNotice(
                (int) $org->id,
                (int) $student->id,
                'outreach',
                $data['message'],
            );
        }

        $sent = 0;
        $failed = 0;
        if ($request->boolean('send_now') && $this->driving->messagingReady($org)) {
            foreach ($queued as $notice) {
                $this->driving->dispatchNotice($org, $notice) ? $sent++ : $failed++;
            }
        }

        return response()->json([
            'data' => ['queued' => count($queued), 'sent' => $sent, 'failed' => $failed],
            'message' => $sent > 0
                ? "Queued ".count($queued)." message(s); {$sent} sent now, {$failed} failed."
                : "Queued ".count($queued)." message(s). Send them from Outreach once Africa's Talking is configured.",
        ]);
    }

    public function sendBulkNotifications(Request $request)
    {
        $org = $this->organization($request);
        $data = $request->validate([
            'messages' => ['required', 'array', 'min:1', 'max:200'],
            'messages.*.student_id' => ['required', 'integer', 'distinct'],
            'messages.*.message' => ['required', 'string', 'max:480'],
        ]);

        if (! $this->driving->messagingReady($org)) {
            throw ValidationException::withMessages([
                'messaging' => "Configure Africa's Talking in Settings → SMS & email first.",
            ]);
        }

        $studentIds = collect($data['messages'])->pluck('student_id')->map(fn ($id) => (int) $id);
        $students = $this->driving->scoped(DrivingStudent::query(), $request->user(), $request)
            ->whereIn('id', $studentIds)
            ->get()
            ->keyBy('id');

        if ($students->count() !== $studentIds->count()) {
            throw ValidationException::withMessages([
                'messages' => 'One or more selected students are not available on this branch.',
            ]);
        }

        $sent = 0;
        $failed = 0;
        foreach ($data['messages'] as $row) {
            $student = $students->get((int) $row['student_id']);
            $notice = $this->driving->queueNotice(
                (int) $org->id,
                (int) $student->id,
                'outreach',
                $row['message'],
            );
            $this->driving->dispatchNotice($org, $notice) ? $sent++ : $failed++;
        }

        return response()->json([
            'data' => ['sent' => $sent, 'failed' => $failed],
            'message' => "Sent {$sent} message(s); {$failed} failed.",
        ]);
    }

    public function sendNotification(Request $request, int $notification)
    {
        $org = $this->organization($request);
        $notice = $this->driving->scopedViaStudent(
            DrivingNotification::query()->with('student:id,phone'),
            $request->user(),
            $request,
        )->findOrFail($notification);
        abort_unless((int) $notice->organization_id === (int) $org->id, 404);

        if (! $this->driving->messagingReady($org)) {
            throw ValidationException::withMessages([
                'messaging' => "Configure Africa's Talking in Settings → SMS & email first.",
            ]);
        }

        if (! $this->driving->dispatchNotice($org, $notice)) {
            throw ValidationException::withMessages([
                'notification' => "This message could not be sent. Check the student's phone number and the Africa's Talking configuration.",
            ]);
        }

        return response()->json([
            'data' => $notice->fresh()->load('student:id,full_name,student_number'),
            'message' => 'SMS sent.',
        ]);
    }

    /** @return array<string, mixed> */
    protected function messagingPayload(Organization $org, ?int $branchId = null): array
    {
        $settings = NotificationSettingsResolver::forOrganization($org);
        $driving = is_array($org->module_settings) ? ($org->module_settings['driving'] ?? []) : [];

        return [
            'settings' => NotificationSettingsResolver::maskForClient($settings),
            'status' => NotificationSettingsResolver::describe($settings, $org),
            'mail_from' => NotificationSettingsResolver::mailFrom($org, $settings),
            'reminder_hours' => (int) ($driving['reminder_hours'] ?? 24),
            'queue_reminders' => ($driving['sms_enabled'] ?? true) !== false,
            'queued_count' => $this->driving->queuedNoticeCount($org, $branchId),
        ];
    }

    public function updateSettings(Request $request)
    {
        $org = $this->organization($request);
        $data = $request->validate([
            'school_name' => ['nullable', 'string', 'max:160'],
            'reminder_hours' => ['nullable', 'integer', 'min:1', 'max:168'],
            'sms_enabled' => ['nullable', 'boolean'],
            'mpesa_enabled' => ['nullable', 'boolean'],
            'mpesa_paybill' => ['nullable', 'string', 'max:40'],
            'mpesa_shortcode' => ['nullable', 'string', 'max:40'],
            'mpesa_environment' => ['nullable', Rule::in(['sandbox', 'production'])],
            'features' => ['nullable', 'array'],
            'features.vehicles' => ['nullable', 'boolean'],
            'features.assessments' => ['nullable', 'boolean'],
            'features.fees' => ['nullable', 'boolean'],
            'features.expenses' => ['nullable', 'boolean'],
            'features.theory' => ['nullable', 'boolean'],
        ]);
        $current = is_array($org->module_settings) ? ($org->module_settings['driving'] ?? []) : [];
        $org->putModuleSettingsSection('driving', array_replace($current, $data));
        $this->audit->log($request->user(), 'update', 'organizations', $org->id, null, ['driving' => $data], $request);

        return response()->json([
            'data' => $data,
            'message' => 'Settings saved.',
        ]);
    }

    protected function organization(Request $request): Organization
    {
        /** @var User $user */
        $user = $request->user();
        $user->loadMissing('organization');
        $org = $user->organization;
        abort_unless($org, 403, 'No organisation is signed in.');
        $enabled = app(CapabilityGate::class)->forOrganization($org)->enabled('driving');
        abort_unless($enabled, 403, 'Driving School is not enabled for this organisation.');

        return $org;
    }

    protected function featureEnabled(Organization $org, string $feature): void
    {
        $settings = is_array($org->module_settings) ? ($org->module_settings['driving'] ?? []) : [];
        $features = is_array($settings['features'] ?? null) ? $settings['features'] : [];
        abort_unless(($features[$feature] ?? true) !== false, 403, 'This driving-school tool is turned off for the organisation.');
    }

    protected function feesEnabled(Organization $org): bool
    {
        $settings = is_array($org->module_settings) ? ($org->module_settings['driving'] ?? []) : [];
        $features = is_array($settings['features'] ?? null) ? $settings['features'] : [];

        return ($features['fees'] ?? true) !== false;
    }

    /**
     * Fee charged when a first attempt is scheduled. Retakes use the retake-fee flow instead.
     */
    protected function examFeeFor(Organization $org, string $kind, int $attemptNumber): float
    {
        if ($attemptNumber > 1 || ! $this->feesEnabled($org)) {
            return 0.0;
        }
        $settings = $this->examSettingsPayload($org);
        $fee = match ($kind) {
            'practical' => $settings['practical_fee'],
            'mock' => $settings['mock_fee'],
            default => $settings['theory_fee'],
        };

        return round((float) $fee, 2);
    }

    protected function owns(Request $request, int $organizationId, ?int $branchId = null): void
    {
        abort_unless((int) $this->organization($request)->id === $organizationId, 404);
        $this->driving->assertBranchAccess($request->user(), $branchId);
    }

    protected function findStudent(Request $request, DrivingStudent $student): DrivingStudent
    {
        $this->owns($request, (int) $student->organization_id, $student->branch_id);

        return $student;
    }

    /**
     * @return array{average: float|null, ratings: int, breakdown: array<string, float>}
     */
    protected function skillSummary(int $instructorId): array
    {
        $row = DrivingSkillRating::query()
            ->where('instructor_id', $instructorId)
            ->selectRaw('count(*) as ratings, avg(overall) as overall, avg(vehicle_control) as vehicle_control, avg(observation) as observation, avg(manoeuvres) as manoeuvres, avg(road_craft) as road_craft, avg(confidence) as confidence')
            ->first();
        $ratings = (int) ($row->ratings ?? 0);

        return [
            'average' => $ratings > 0 ? round((float) $row->overall / 20, 1) : null,
            'ratings' => $ratings,
            'breakdown' => [
                'vehicle_control' => round((float) ($row->vehicle_control ?? 0), 1),
                'observation' => round((float) ($row->observation ?? 0), 1),
                'manoeuvres' => round((float) ($row->manoeuvres ?? 0), 1),
                'road_craft' => round((float) ($row->road_craft ?? 0), 1),
                'confidence' => round((float) ($row->confidence ?? 0), 1),
            ],
        ];
    }

    protected function reportHeader(string $report): array
    {
        return match ($report) {
            'enrolments' => ['Branch', 'Registered', 'Number', 'Student', 'Status'],
            'outstanding' => ['Branch', 'Invoice', 'Outstanding', 'Status', 'Age (days)', 'Age bucket'],
            'lessons' => ['Branch', 'Starts', 'Type', 'Attendance', 'Status'],
            'vehicles' => ['Branch', 'Registration', 'Make', 'Model', 'Status', 'Insurance expires', 'Inspection expires'],
            'expenses' => ['Branch', 'Date', 'Category', 'Amount', 'Supplier'],
            'course_performance' => ['Course', 'Code', 'Enrolments', 'Active', 'Completed', 'Avg progress %', 'Revenue'],
            'instructor_performance' => ['Instructor', 'Number', 'Lessons', 'Completed', 'No-shows', 'Completion %', 'Earnings'],
            'lesson_attendance' => ['Branch', 'Starts', 'Instructor', 'Type', 'Attendance', 'Status'],
            'completions' => ['Branch', 'Student number', 'Student', 'Course', 'Enrolled', 'Completed'],
            'exams' => ['Student number', 'Student', 'Kind', 'Title', 'Score', 'Max score', 'Result', 'Official', 'Date'],
            'vehicle_utilisation' => ['Branch', 'Registration', 'Make', 'Model', 'Status', 'Lessons', 'Completed', 'Utilisation %', 'Service cost'],
            'branch_comparison' => ['Branch', 'Active students', 'Enrolments', 'Lessons', 'Collected', 'Outstanding'],
            'fuel' => ['Branch', 'Date', 'Vehicle', 'Litres', 'Cost', 'Odometer', 'Station'],
            default => ['Branch', 'Date', 'Amount', 'Method', 'Reference'],
        };
    }

    protected function reportRow(string $report, mixed $row): array
    {
        if (is_array($row)) {
            return array_values($row);
        }
        $branch = $row->branch?->branch_name ?? 'Unassigned';

        return match ($report) {
            'enrolments' => [$branch, $row->registered_on?->toDateString(), $row->student_number, $row->full_name, $row->status],
            'outstanding' => [$branch, $row->invoice_number, $row->outstanding, $row->status, $row->age_days, $row->age_bucket],
            'lessons' => [$branch, $row->starts_at?->toDateTimeString(), $row->lesson_type, $row->attendance, $row->status],
            'vehicles' => [$branch, $row->registration_number, $row->make, $row->model, $row->status, $row->insurance_expires_on?->toDateString(), $row->inspection_expires_on?->toDateString()],
            'expenses' => [$branch, $row->spent_on?->toDateString(), $row->category, $row->amount, $row->supplier],
            default => [$branch, $row->received_on?->toDateString(), $row->amount, $row->method, $row->reference],
        };
    }

    protected function csv(string $filename, array $header, iterable $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($header, $rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, $header);
            foreach ($rows as $row) {
                fputcsv($out, is_array($row) ? $row : (array) $row);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }
}
