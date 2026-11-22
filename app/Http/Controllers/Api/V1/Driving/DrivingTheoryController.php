<?php

namespace App\Http\Controllers\Api\V1\Driving;

use App\Http\Controllers\Controller;
use App\Models\Driving\DrivingCompletionApproval;
use App\Models\Driving\DrivingCourse;
use App\Models\Driving\DrivingCourseResource;
use App\Models\Driving\DrivingCurriculumModule;
use App\Models\Driving\DrivingCurriculumTemplate;
use App\Models\Driving\DrivingCurriculumTopic;
use App\Models\Driving\DrivingCurriculumUnit;
use App\Models\Driving\DrivingEnrolment;
use App\Models\Driving\DrivingInstructor;
use App\Models\Driving\DrivingQuestion;
use App\Models\Driving\DrivingStudent;
use App\Models\Driving\DrivingTheoryAssessment;
use App\Models\Driving\DrivingTheoryAttendance;
use App\Models\Driving\DrivingTheoryAttempt;
use App\Models\Driving\DrivingTheoryAttemptAnswer;
use App\Models\Driving\DrivingTheorySession;
use App\Models\Driving\DrivingTopicProgress;
use App\Models\Organization;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Driving\DrivingSchoolService;
use App\Services\Erp\CapabilityGate;
use App\Support\OrganizationPublicStorage;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DrivingTheoryController extends Controller
{
    public function __construct(
        protected DrivingSchoolService $driving,
        protected AuditLogger $audit,
    ) {}

    /* ------------------------------------------------------------------ */
    /* Course catalogue                                                    */
    /* ------------------------------------------------------------------ */

    public function catalogue(Request $request)
    {
        $org = $this->organization($request);
        $query = $this->driving->scopedShared(
            DrivingCourse::query()->with(['instructors:id,full_name', 'packages:id,course_id,name,price']),
            $request->user(),
            $request,
        );

        $status = (string) $request->input('status', 'all');
        if ($status === 'archived') {
            $query->whereNotNull('archived_at');
        } else {
            $query->whereNull('archived_at');
            if ($status === 'active') {
                $query->where('is_active', true);
            } elseif ($status === 'inactive') {
                $query->where('is_active', false);
            }
        }
        if ($category = trim((string) $request->input('category', ''))) {
            $query->where('category', $category);
        }
        if ($licence = trim((string) $request->input('licence_category', ''))) {
            $query->where('licence_category', $licence);
        }
        if ($q = trim((string) $request->input('q', ''))) {
            $query->where(function ($inner) use ($q) {
                $inner->where('name', 'like', "%{$q}%")
                    ->orWhere('code', 'like', "%{$q}%")
                    ->orWhere('category', 'like', "%{$q}%")
                    ->orWhere('licence_category', 'like', "%{$q}%");
            });
        }

        $allIds = (clone $query)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $stats = $this->catalogueStats($allIds);
        $totalCourses = count($allIds);

        $page = $query->orderBy('name')->paginate(min(max((int) $request->input('per_page', 24), 1), 100));
        $courses = $page->getCollection();
        $courses->each(function (DrivingCourse $course) use ($stats) {
            $course->setAttribute('stats', $stats[(int) $course->id] ?? $this->emptyCourseStats());
        });

        $kpis = [
            'total_courses' => $totalCourses,
            'active_learners' => array_sum(array_column($stats, 'active_learners')),
            'theory_in_progress' => array_sum(array_column($stats, 'theory_in_progress')),
            'ready_for_practical' => array_sum(array_column($stats, 'ready_for_practical')),
        ];

        $categories = DrivingCourse::query()
            ->where('organization_id', $org->id)
            ->whereNull('archived_at')
            ->whereNotNull('category')
            ->distinct()
            ->orderBy('category')
            ->pluck('category')
            ->values();

        return response()->json([
            ...$page->toArray(),
            'kpis' => $kpis,
            'categories' => $categories,
        ]);
    }

    public function showCourse(Request $request, DrivingCourse $course)
    {
        $this->owns($request, (int) $course->organization_id, $course->branch_id);
        $course->load([
            'packages',
            'instructors:id,full_name,phone,status',
            'curriculumTemplates' => fn ($query) => $query->with(['modules.units.topics'])->orderByDesc('is_active')->orderBy('id'),
        ]);

        $stats = $this->catalogueStats([(int) $course->id])[(int) $course->id] ?? $this->emptyCourseStats();
        $topicIds = $course->curriculumTemplates->flatMap(fn ($template) => $template->modules->flatMap(
            fn ($module) => $module->units->flatMap(fn ($unit) => $unit->topics->pluck('id'))
        ))->all();

        $upcoming = DrivingTheorySession::query()
            ->where('organization_id', $course->organization_id)
            ->where('course_id', $course->id)
            ->where('starts_at', '>=', now()->subHours(2))
            ->orderBy('starts_at')
            ->limit(6)
            ->with(['instructor:id,full_name', 'topic:id,name', 'module:id,name'])
            ->get();

        $assessmentAvg = DrivingTheoryAttempt::query()
            ->join('driving_theory_assessments as a', 'a.id', '=', 'driving_theory_attempts.assessment_id')
            ->where('a.course_id', $course->id)
            ->whereNotNull('driving_theory_attempts.submitted_at')
            ->avg('driving_theory_attempts.percentage');

        $course->setAttribute('stats', [
            ...$stats,
            'syllabus_topics' => count($topicIds),
            'modules' => $course->curriculumTemplates->sum(fn ($template) => $template->modules->count()),
            'average_assessment_score' => $assessmentAvg !== null ? round((float) $assessmentAvg, 1) : 0.0,
            'upcoming_sessions' => $upcoming,
            'materials' => DrivingCourseResource::query()->where('course_id', $course->id)->where('is_active', true)->count(),
        ]);

        return response()->json(['data' => $course]);
    }

    protected function catalogueStats(array $courseIds): array
    {
        if (! $courseIds) {
            return [];
        }

        $topicTotals = DB::table('driving_curriculum_topics as t')
            ->join('driving_curriculum_units as u', 'u.id', '=', 't.unit_id')
            ->join('driving_curriculum_modules as m', 'm.id', '=', 'u.module_id')
            ->join('driving_curriculum_templates as tpl', 'tpl.id', '=', 'm.template_id')
            ->whereIn('tpl.course_id', $courseIds)
            ->groupBy('tpl.course_id')
            ->select('tpl.course_id', DB::raw('count(t.id) as total'))
            ->pluck('total', 'tpl.course_id');

        $enrolments = DrivingEnrolment::query()
            ->whereIn('course_id', $courseIds)
            ->get(['id', 'course_id', 'student_id', 'status']);

        $completedTopics = DB::table('driving_topic_progress')
            ->whereIn('enrolment_id', $enrolments->pluck('id')->all())
            ->where('status', 'completed')
            ->groupBy('enrolment_id')
            ->select('enrolment_id', DB::raw('count(*) as done'))
            ->pluck('done', 'enrolment_id');

        $approved = DB::table('driving_completion_approvals as ca')
            ->join('driving_enrolments as e', 'e.id', '=', 'ca.enrolment_id')
            ->whereIn('e.course_id', $courseIds)
            ->where('ca.status', 'approved')
            ->groupBy('e.course_id')
            ->select('e.course_id', DB::raw('count(distinct e.student_id) as ready'))
            ->pluck('ready', 'e.course_id');

        $stats = [];
        foreach ($courseIds as $courseId) {
            $courseEnrolments = $enrolments->where('course_id', $courseId);
            $total = (int) ($topicTotals[$courseId] ?? 0);
            $inProgress = 0;
            $completedStudents = 0;
            $percentSum = 0.0;

            foreach ($courseEnrolments->unique('student_id') as $enrolment) {
                $done = (int) ($completedTopics[$enrolment->id] ?? 0);
                $percent = $total > 0 ? min(100, (int) round(($done / $total) * 100)) : 0;
                $percentSum += $percent;
                if ($percent > 0 && $percent < 100) {
                    $inProgress++;
                }
                if ($percent >= 100) {
                    $completedStudents++;
                }
            }

            $learners = $courseEnrolments->unique('student_id')->count();
            $stats[$courseId] = [
                'enrolled_students' => $learners,
                'active_learners' => $courseEnrolments->where('status', 'active')->unique('student_id')->count(),
                'theory_in_progress' => $inProgress,
                'completed_theory' => $completedStudents,
                'ready_for_practical' => (int) ($approved[$courseId] ?? 0),
                'average_theory_completion' => $learners > 0 ? (int) round($percentSum / $learners) : 0,
                'syllabus_topics' => $total,
                'completion_rate' => $learners > 0 ? (int) round(($completedStudents / $learners) * 100) : 0,
            ];
        }

        return $stats;
    }

    protected function emptyCourseStats(): array
    {
        return [
            'enrolled_students' => 0,
            'active_learners' => 0,
            'theory_in_progress' => 0,
            'completed_theory' => 0,
            'ready_for_practical' => 0,
            'average_theory_completion' => 0,
            'syllabus_topics' => 0,
            'completion_rate' => 0,
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Syllabus                                                            */
    /* ------------------------------------------------------------------ */

    public function curriculum(Request $request, DrivingCourse $course)
    {
        $this->owns($request, (int) $course->organization_id, $course->branch_id);
        $template = $this->templateForCourse($course);
        $template->load(['modules.units.topics']);
        $template->modules->each(function (DrivingCurriculumModule $module) {
            $module->setAttribute('theory_minutes', $module->units->sum(fn ($unit) => $unit->topics->sum('theory_minutes')));
            $module->setAttribute('practical_minutes', $module->units->sum(fn ($unit) => $unit->topics->sum('practical_minutes')));
            $module->setAttribute('topic_count', $module->units->sum(fn ($unit) => $unit->topics->count()));
        });

        return response()->json([
            'data' => [
                'template' => $template->only(['id', 'course_id', 'name', 'description', 'is_active']),
                'modules' => $template->modules,
                'materials' => DrivingCourseResource::query()
                    ->where('course_id', $course->id)
                    ->where('is_active', true)
                    ->orderBy('sort_order')
                    ->get(),
            ],
        ]);
    }

    public function storeModule(Request $request, DrivingCourse $course)
    {
        $this->owns($request, (int) $course->organization_id, $course->branch_id);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);
        $template = $this->templateForCourse($course);
        $module = DrivingCurriculumModule::query()->create([
            ...$data,
            'organization_id' => $course->organization_id,
            'template_id' => $template->id,
            'sort_order' => (int) DrivingCurriculumModule::query()->where('template_id', $template->id)->max('sort_order') + 1,
        ]);
        $this->audit->logModel($request->user(), 'create', $module);

        return response()->json(['data' => $module], 201);
    }

    public function updateModule(Request $request, DrivingCurriculumModule $module)
    {
        $this->ownsModule($request, $module);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:2000'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ]);
        $old = $module->getAttributes();
        $module->update($data);
        $this->audit->logModel($request->user(), 'update', $module, $old);

        return response()->json(['data' => $module->fresh()]);
    }

    public function destroyModule(Request $request, DrivingCurriculumModule $module)
    {
        $this->ownsModule($request, $module);
        $this->audit->logModel($request->user(), 'delete', $module);
        $module->delete();

        return response()->json(['data' => true]);
    }

    public function storeUnit(Request $request, DrivingCurriculumModule $module)
    {
        $this->ownsModule($request, $module);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);
        $unit = DrivingCurriculumUnit::query()->create([
            ...$data,
            'organization_id' => $module->organization_id,
            'module_id' => $module->id,
            'sort_order' => (int) DrivingCurriculumUnit::query()->where('module_id', $module->id)->max('sort_order') + 1,
        ]);
        $this->audit->logModel($request->user(), 'create', $unit);

        return response()->json(['data' => $unit], 201);
    }

    public function updateUnit(Request $request, DrivingCurriculumUnit $unit)
    {
        $this->ownsUnit($request, $unit);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:2000'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ]);
        $old = $unit->getAttributes();
        $unit->update($data);
        $this->audit->logModel($request->user(), 'update', $unit, $old);

        return response()->json(['data' => $unit->fresh()]);
    }

    public function destroyUnit(Request $request, DrivingCurriculumUnit $unit)
    {
        $this->ownsUnit($request, $unit);
        $this->audit->logModel($request->user(), 'delete', $unit);
        $unit->delete();

        return response()->json(['data' => true]);
    }

    public function storeTopic(Request $request, DrivingCurriculumUnit $unit)
    {
        $this->ownsUnit($request, $unit);
        $data = $this->topicPayload($request);
        $topic = DrivingCurriculumTopic::query()->create([
            ...$data,
            'organization_id' => $unit->organization_id,
            'unit_id' => $unit->id,
            'sort_order' => $data['sort_order'] ?? (int) DrivingCurriculumTopic::query()->where('unit_id', $unit->id)->max('sort_order') + 1,
        ]);
        $this->audit->logModel($request->user(), 'create', $topic);

        return response()->json(['data' => $topic], 201);
    }

    public function updateTopic(Request $request, DrivingCurriculumTopic $topic)
    {
        $this->ownsTopic($request, $topic);
        $data = $this->topicPayload($request, true);
        $old = $topic->getAttributes();
        $topic->update($data);
        $this->audit->logModel($request->user(), 'update', $topic, $old);

        return response()->json(['data' => $topic->fresh()]);
    }

    public function destroyTopic(Request $request, DrivingCurriculumTopic $topic)
    {
        $this->ownsTopic($request, $topic);
        $this->audit->logModel($request->user(), 'delete', $topic);
        $topic->delete();

        return response()->json(['data' => true]);
    }

    public function reorderCurriculum(Request $request, DrivingCourse $course)
    {
        $this->owns($request, (int) $course->organization_id, $course->branch_id);
        $data = $request->validate([
            'modules' => ['required', 'array'],
            'modules.*.id' => ['required', 'integer'],
            'modules.*.sort_order' => ['nullable', 'integer'],
            'modules.*.units' => ['nullable', 'array'],
            'modules.*.units.*.id' => ['required', 'integer'],
            'modules.*.units.*.sort_order' => ['nullable', 'integer'],
            'modules.*.units.*.topics' => ['nullable', 'array'],
            'modules.*.units.*.topics.*.id' => ['required', 'integer'],
            'modules.*.units.*.topics.*.sort_order' => ['nullable', 'integer'],
        ]);
        $template = $this->templateForCourse($course);

        DB::transaction(function () use ($data, $template) {
            foreach (array_values($data['modules']) as $moduleIndex => $moduleRow) {
                $module = DrivingCurriculumModule::query()
                    ->where('template_id', $template->id)
                    ->findOrFail((int) $moduleRow['id']);
                $module->update(['sort_order' => $moduleRow['sort_order'] ?? $moduleIndex]);
                foreach (array_values($moduleRow['units'] ?? []) as $unitIndex => $unitRow) {
                    $unit = DrivingCurriculumUnit::query()
                        ->where('module_id', $module->id)
                        ->findOrFail((int) $unitRow['id']);
                    $unit->update(['sort_order' => $unitRow['sort_order'] ?? $unitIndex]);
                    foreach (array_values($unitRow['topics'] ?? []) as $topicIndex => $topicRow) {
                        $topic = DrivingCurriculumTopic::query()
                            ->where('unit_id', $unit->id)
                            ->findOrFail((int) $topicRow['id']);
                        $topic->update(['sort_order' => $topicRow['sort_order'] ?? $topicIndex]);
                    }
                }
            }
        });

        return response()->json(['data' => true]);
    }

    protected function topicPayload(Request $request, bool $partial = false): array
    {
        return $request->validate([
            'name' => [$partial ? 'sometimes' : 'required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:5000'],
            'objectives' => ['nullable', 'string', 'max:5000'],
            'duration_minutes' => ['nullable', 'integer', 'min:0', 'max:6000'],
            'theory_minutes' => ['nullable', 'integer', 'min:0', 'max:6000'],
            'practical_minutes' => ['nullable', 'integer', 'min:0', 'max:6000'],
            'training_method' => ['nullable', 'string', 'max:40'],
            'instructor_notes' => ['nullable', 'string', 'max:5000'],
            'assessment_requirement' => ['nullable', 'string', 'max:200'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ]);
    }

    protected function templateForCourse(DrivingCourse $course): DrivingCurriculumTemplate
    {
        $template = DrivingCurriculumTemplate::query()
            ->where('course_id', $course->id)
            ->where('is_active', true)
            ->orderByDesc('id')
            ->first();

        return $template ?? DrivingCurriculumTemplate::query()->create([
            'organization_id' => $course->organization_id,
            'course_id' => $course->id,
            'name' => $course->name.' curriculum',
            'is_active' => true,
        ]);
    }

    /* ------------------------------------------------------------------ */
    /* Theory sessions and attendance                                      */
    /* ------------------------------------------------------------------ */

    public function sessions(Request $request)
    {
        $this->organization($request);
        $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);
        $from = $request->input('from') ? Carbon::parse($request->input('from'))->startOfDay() : now()->startOfWeek();
        $to = $request->input('to') ? Carbon::parse($request->input('to'))->endOfDay() : (clone $from)->endOfWeek();

        $query = $this->driving->scoped(DrivingTheorySession::query(), $request->user(), $request)
            ->with(['course:id,code,name', 'instructor:id,full_name', 'module:id,name', 'unit:id,name', 'topic:id,name'])
            ->withCount(['students', 'attendance'])
            ->whereBetween('starts_at', [$from, $to]);

        foreach (['course_id', 'instructor_id'] as $field) {
            if ($id = (int) $request->input($field)) {
                $query->where($field, $id);
            }
        }
        if ($status = $request->input('status')) {
            $query->where('status', $status);
        }

        $sessions = $query->orderBy('starts_at')->get();
        $sessions->each(fn (DrivingTheorySession $session) => $this->appendAttendanceSummary($session));

        return response()->json([
            'data' => $sessions,
            'range' => ['from' => $from->toDateTimeString(), 'to' => $to->toDateTimeString()],
        ]);
    }

    public function showSession(Request $request, DrivingTheorySession $session)
    {
        $this->ownsSession($request, $session);
        $session->load([
            'course:id,code,name',
            'instructor:id,full_name',
            'module:id,name',
            'unit:id,name',
            'topic:id,name,duration_minutes',
            'students:id,student_number,full_name,phone',
            'attendance.student:id,student_number,full_name',
            'attendance.recorder:id,full_name',
        ]);
        $this->appendAttendanceSummary($session);

        $attendance = $session->attendance->keyBy('student_id');
        $session->students->each(function (DrivingStudent $student) use ($attendance) {
            $record = $attendance->get($student->id);
            $student->setAttribute('attendance_status', $record?->status);
            $student->setAttribute('attendance_notes', $record?->notes);
        });

        return response()->json(['data' => $session]);
    }

    public function storeSession(Request $request)
    {
        $org = $this->organization($request);
        $data = $this->sessionPayload($request);
        $branchId = $this->driving->requireBranchId($request->user(), $data['branch_id'] ?? null, $request);
        $course = $this->findCourse($request, (int) $data['course_id']);
        $this->assertSessionFree($data, $branchId, null);

        $students = $data['student_ids'] ?? [];
        unset($data['student_ids'], $data['branch_id']);
        $session = DrivingTheorySession::query()->create([
            ...$data,
            'organization_id' => $org->id,
            'branch_id' => $branchId,
            'status' => $data['status'] ?? 'scheduled',
            'created_by' => $request->user()->id,
        ]);
        $this->attachStudents($session, $course, $students);
        $this->audit->logModel($request->user(), 'create', $session);

        return response()->json(['data' => $session->fresh()->load('course:id,code,name', 'instructor:id,full_name')], 201);
    }

    public function updateSession(Request $request, DrivingTheorySession $session)
    {
        $this->ownsSession($request, $session);
        $data = $this->sessionPayload($request, true);
        $branchId = array_key_exists('branch_id', $data)
            ? $this->driving->requireBranchId($request->user(), $data['branch_id'], $request)
            : (int) $session->branch_id;
        $course = $this->findCourse($request, (int) ($data['course_id'] ?? $session->course_id));
        $this->assertSessionFree([...$session->only(['starts_at', 'ends_at', 'instructor_id', 'classroom', 'status']), ...$data], $branchId, $session);

        $students = $data['student_ids'] ?? null;
        unset($data['student_ids'], $data['branch_id']);
        $old = $session->getAttributes();
        $session->update([...$data, 'branch_id' => $branchId]);
        if ($students !== null) {
            $this->attachStudents($session, $course, $students, true);
        }
        if (($data['status'] ?? null) === 'completed') {
            $this->markTopicCompletedForAttendance($session);
        }
        $this->audit->logModel($request->user(), 'update', $session, $old);

        return response()->json(['data' => $session->fresh()->load('course:id,code,name', 'instructor:id,full_name')]);
    }

    public function updateSessionStatus(Request $request, DrivingTheorySession $session)
    {
        $this->ownsSession($request, $session);
        $data = $request->validate([
            'status' => ['required', Rule::in(['scheduled', 'in_progress', 'completed', 'cancelled'])],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);
        $old = $session->getAttributes();
        $session->update($data);
        if ($data['status'] === 'completed') {
            $this->markTopicCompletedForAttendance($session);
        }
        $this->audit->logModel($request->user(), 'update', $session, $old);

        return response()->json(['data' => $session->fresh()]);
    }

    public function destroySession(Request $request, DrivingTheorySession $session)
    {
        $this->ownsSession($request, $session);
        $this->audit->logModel($request->user(), 'delete', $session);
        $session->delete();

        return response()->json(['data' => true]);
    }

    public function saveAttendance(Request $request, DrivingTheorySession $session)
    {
        $this->ownsSession($request, $session);
        $data = $request->validate([
            'records' => ['required', 'array', 'min:1'],
            'records.*.student_id' => ['required', 'integer'],
            'records.*.status' => ['required', Rule::in(['present', 'absent', 'late', 'excused'])],
            'records.*.notes' => ['nullable', 'string', 'max:500'],
        ]);

        $studentIds = collect($data['records'])->pluck('student_id')->map(fn ($id) => (int) $id)->unique()->values();
        $valid = DrivingStudent::query()
            ->where('organization_id', $session->organization_id)
            ->whereIn('id', $studentIds)
            ->pluck('id')
            ->all();
        $enrolments = DrivingEnrolment::query()
            ->where('course_id', $session->course_id)
            ->whereIn('student_id', $valid)
            ->get()
            ->keyBy('student_id');

        $now = now();
        DB::transaction(function () use ($data, $session, $valid, $enrolments, $now, $request) {
            foreach ($data['records'] as $row) {
                $studentId = (int) $row['student_id'];
                if (! in_array($studentId, $valid, true)) {
                    continue;
                }
                DB::table('driving_theory_session_students')->updateOrInsert(
                    ['session_id' => $session->id, 'student_id' => $studentId],
                    [
                        'organization_id' => $session->organization_id,
                        'enrolment_id' => $enrolments->get($studentId)?->id,
                        'updated_at' => $now,
                        'created_at' => $now,
                    ],
                );
                DrivingTheoryAttendance::query()->updateOrCreate(
                    ['session_id' => $session->id, 'student_id' => $studentId],
                    [
                        'organization_id' => $session->organization_id,
                        'status' => $row['status'],
                        'notes' => $row['notes'] ?? null,
                        'recorded_by' => $request->user()->id,
                        'recorded_at' => $now,
                    ],
                );
            }
        });

        if ($session->topic_id) {
            $this->updateTopicProgressFromAttendance($session, $data['records'], $enrolments, (int) $request->user()->id);
        }

        $session->refresh()->load('attendance.student:id,student_number,full_name', 'attendance.recorder:id,full_name');
        $this->appendAttendanceSummary($session);

        return response()->json(['data' => $session]);
    }

    protected function updateTopicProgressFromAttendance(DrivingTheorySession $session, array $records, $enrolments, int $userId): void
    {
        $sessionCompleted = $session->status === 'completed';
        foreach ($records as $row) {
            if (! in_array($row['status'], ['present', 'late'], true)) {
                continue;
            }
            $enrolment = $enrolments->get((int) $row['student_id']);
            if (! $enrolment) {
                continue;
            }
            DrivingTopicProgress::query()->updateOrCreate(
                ['enrolment_id' => $enrolment->id, 'topic_id' => $session->topic_id],
                [
                    'organization_id' => $session->organization_id,
                    'status' => $sessionCompleted ? 'completed' : 'in_progress',
                    'completed_at' => $sessionCompleted ? now() : null,
                    'completed_by' => $sessionCompleted ? $userId : null,
                ],
            );
        }
    }

    protected function markTopicCompletedForAttendance(DrivingTheorySession $session): void
    {
        if (! $session->topic_id) {
            return;
        }
        $enrolments = DrivingEnrolment::query()
            ->where('course_id', $session->course_id)
            ->whereIn('student_id', $session->attendance()->whereIn('status', ['present', 'late'])->pluck('student_id'))
            ->get();
        foreach ($enrolments as $enrolment) {
            DrivingTopicProgress::query()->updateOrCreate(
                ['enrolment_id' => $enrolment->id, 'topic_id' => $session->topic_id],
                [
                    'organization_id' => $session->organization_id,
                    'status' => 'completed',
                    'completed_at' => now(),
                ],
            );
        }
    }

    protected function appendAttendanceSummary(DrivingTheorySession $session): void
    {
        $counts = $session->attendance->countBy('status');
        $session->setAttribute('attendance_summary', [
            'present' => (int) ($counts['present'] ?? 0),
            'absent' => (int) ($counts['absent'] ?? 0),
            'late' => (int) ($counts['late'] ?? 0),
            'excused' => (int) ($counts['excused'] ?? 0),
        ]);
    }

    protected function sessionPayload(Request $request, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'course_id' => [$required, 'integer'],
            'module_id' => ['nullable', 'integer'],
            'unit_id' => ['nullable', 'integer'],
            'topic_id' => ['nullable', 'integer'],
            'instructor_id' => ['nullable', 'integer'],
            'classroom' => ['nullable', 'string', 'max:80'],
            'group_name' => ['nullable', 'string', 'max:80'],
            'branch_id' => ['nullable', 'integer'],
            'starts_at' => [$required, 'date'],
            'ends_at' => [$required, 'date', 'after:starts_at'],
            'capacity' => ['nullable', 'integer', 'min:1', 'max:500'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'status' => ['nullable', Rule::in(['scheduled', 'in_progress', 'completed', 'cancelled'])],
            'student_ids' => ['nullable', 'array'],
            'student_ids.*' => ['integer'],
        ]);
    }

    protected function assertSessionFree(array $data, int $branchId, ?DrivingTheorySession $ignore): void
    {
        $starts = Carbon::parse($data['starts_at']);
        $ends = Carbon::parse($data['ends_at']);
        $status = $data['status'] ?? 'scheduled';
        if ($status === 'cancelled') {
            return;
        }

        $base = DrivingTheorySession::query()
            ->when($ignore, fn ($query) => $query->whereKeyNot($ignore->id))
            ->where('status', '!=', 'cancelled')
            ->where('starts_at', '<', $ends)
            ->where('ends_at', '>', $starts);

        if (! empty($data['instructor_id'])) {
            $clash = (clone $base)->where('instructor_id', (int) $data['instructor_id'])->first();
            if ($clash) {
                throw ValidationException::withMessages(['instructor_id' => ['This instructor already has a session during that time.']]);
            }
        }

        $classroom = trim((string) ($data['classroom'] ?? ''));
        if ($classroom !== '') {
            $clash = (clone $base)
                ->where('branch_id', $branchId)
                ->where('classroom', $classroom)
                ->first();
            if ($clash) {
                throw ValidationException::withMessages(['classroom' => ['This classroom is already booked during that time.']]);
            }
        }
    }

    protected function attachStudents(DrivingTheorySession $session, DrivingCourse $course, array $studentIds, bool $replace = false): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $studentIds))));
        if ($replace) {
            $session->students()->detach();
        }
        if (! $ids) {
            return;
        }
        $valid = DrivingStudent::query()
            ->where('organization_id', $session->organization_id)
            ->whereIn('id', $ids)
            ->pluck('id')
            ->all();
        $enrolments = DrivingEnrolment::query()
            ->where('course_id', $course->id)
            ->whereIn('student_id', $valid)
            ->get()
            ->keyBy('student_id');
        $now = now();
        foreach ($valid as $studentId) {
            DB::table('driving_theory_session_students')->updateOrInsert(
                ['session_id' => $session->id, 'student_id' => $studentId],
                [
                    'organization_id' => $session->organization_id,
                    'enrolment_id' => $enrolments->get($studentId)?->id,
                    'updated_at' => $now,
                    'created_at' => $now,
                ],
            );
        }
    }

    /* ------------------------------------------------------------------ */
    /* Topic progress, student progress and completion                     */
    /* ------------------------------------------------------------------ */

    public function updateTopicProgress(Request $request, DrivingEnrolment $enrolment, DrivingCurriculumTopic $topic)
    {
        $this->ownsEnrolment($request, $enrolment);
        $data = $request->validate([
            'status' => ['required', Rule::in(['not_started', 'in_progress', 'completed', 'needs_revision'])],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);
        $this->assertTopicInCourse($topic, (int) $enrolment->course_id);

        $progress = DrivingTopicProgress::query()->updateOrCreate(
            ['enrolment_id' => $enrolment->id, 'topic_id' => $topic->id],
            [
                'organization_id' => $enrolment->organization_id,
                'status' => $data['status'],
                'completed_at' => $data['status'] === 'completed' ? now() : null,
                'completed_by' => $data['status'] === 'completed' ? $request->user()->id : null,
                'notes' => $data['notes'] ?? null,
            ],
        );
        $this->audit->logModel($request->user(), 'update', $progress);

        return response()->json(['data' => $progress]);
    }

    public function studentProgress(Request $request, DrivingStudent $student)
    {
        $this->owns($request, (int) $student->organization_id, $student->branch_id);
        $student->load(['enrolments.course:id,code,name,category,licence_category', 'enrolments.package:id,name']);

        $enrolmentIds = $student->enrolments->pluck('id')->all();
        $progress = DrivingTopicProgress::query()
            ->whereIn('enrolment_id', $enrolmentIds)
            ->get()
            ->groupBy('enrolment_id');
        $attempts = DrivingTheoryAttempt::query()
            ->where('student_id', $student->id)
            ->with(['assessment:id,course_id,name,type,pass_mark,total_marks', 'answers.question:id,topic_id,question,type,correct_answer,explanation'])
            ->orderByDesc('submitted_at')
            ->get();

        $attendance = DrivingTheoryAttendance::query()
            ->where('student_id', $student->id)
            ->selectRaw('count(*) as total, sum(case when status in ("present","late") then 1 else 0 end) as attended')
            ->first();

        $enrolments = $student->enrolments->map(function (DrivingEnrolment $enrolment) use ($progress, $attempts, $student) {
            $topicIds = $this->topicIdsForCourse((int) $enrolment->course_id);
            $rows = $progress->get($enrolment->id, collect())->keyBy('topic_id');
            $completed = $rows->where('status', 'completed')->keys()->intersect($topicIds)->count();
            $revision = $rows->where('status', 'needs_revision')->keys()->intersect($topicIds)->values();
            $enrolmentAttempts = $attempts->where('assessment.course_id', $enrolment->course_id)->values();
            $average = $enrolmentAttempts->whereNotNull('submitted_at')->avg('percentage');
            $attended = DrivingTheoryAttendance::query()
                ->join('driving_theory_sessions as s', 's.id', '=', 'driving_theory_attendance.session_id')
                ->where('driving_theory_attendance.student_id', $student->id)
                ->where('s.course_id', $enrolment->course_id)
                ->selectRaw('count(*) as total, sum(case when driving_theory_attendance.status in ("present","late") then 1 else 0 end) as attended')
                ->first();
            $attendancePercent = ($attended && (int) $attended->total > 0)
                ? (int) round(((int) $attended->attended / (int) $attended->total) * 100)
                : 0;
            $approval = DrivingCompletionApproval::query()->where('enrolment_id', $enrolment->id)->first();

            return [
                'id' => $enrolment->id,
                'course_id' => $enrolment->course_id,
                'course' => $enrolment->course,
                'package' => $enrolment->package,
                'status' => $enrolment->status,
                'enrolled_on' => $enrolment->enrolled_on?->toDateString(),
                'total_topics' => count($topicIds),
                'completed_topics' => $completed,
                'pending_topics' => max(0, count($topicIds) - $completed),
                'completion_percent' => count($topicIds) > 0 ? (int) round(($completed / count($topicIds)) * 100) : 0,
                'theory_attendance_percent' => $attendancePercent,
                'assessment_attempts' => $enrolmentAttempts,
                'average_score' => $average !== null ? round((float) $average, 1) : 0.0,
                'failed_assessments' => $enrolmentAttempts->where('passed', false)->count(),
                'revision_topics' => $revision,
                'approval' => $approval,
            ];
        });

        return response()->json([
            'data' => [
                'student' => $student,
                'enrolments' => $enrolments,
                'theory_attendance' => [
                    'total' => (int) ($attendance->total ?? 0),
                    'attended' => (int) ($attendance->attended ?? 0),
                    'percent' => ($attendance && (int) $attendance->total > 0)
                        ? (int) round(((int) $attendance->attended / (int) $attendance->total) * 100)
                        : 0,
                ],
                'attempts' => $attempts,
            ],
        ]);
    }

    public function completion(Request $request, DrivingEnrolment $enrolment)
    {
        $this->ownsEnrolment($request, $enrolment);

        return response()->json(['data' => $this->completionPayload($enrolment)]);
    }

    public function storeCompletion(Request $request, DrivingEnrolment $enrolment)
    {
        $this->ownsEnrolment($request, $enrolment);
        $data = $request->validate([
            'status' => ['required', Rule::in(['pending', 'approved', 'rejected'])],
            'notes' => ['nullable', 'string', 'max:2000'],
            'prerequisites_met' => ['nullable', 'boolean'],
        ]);
        $payload = $this->completionPayload($enrolment);
        $checklist = $payload['checklist'];

        if ($data['status'] === 'approved') {
            $blocking = collect($payload['checklist'])
                ->filter(fn ($row) => $row['key'] !== 'prerequisites' && ! $row['satisfied'])
                ->pluck('label')
                ->all();
            if ($enrolment->course?->prerequisites && ! ($data['prerequisites_met'] ?? false)) {
                $blocking[] = 'Course prerequisites';
            }
            if ($blocking) {
                throw ValidationException::withMessages([
                    'status' => ['Cannot approve practical eligibility until these are met: '.implode(', ', $blocking).'.'],
                ]);
            }
        }

        $approval = DrivingCompletionApproval::query()->updateOrCreate(
            ['enrolment_id' => $enrolment->id],
            [
                'organization_id' => $enrolment->organization_id,
                'status' => $data['status'],
                'checklist' => $checklist,
                'notes' => $data['notes'] ?? null,
                'approved_by' => $data['status'] === 'approved' ? $request->user()->id : null,
                'approved_on' => $data['status'] === 'approved' ? now() : null,
            ],
        );
        $this->audit->logModel($request->user(), 'update', $approval);

        return response()->json(['data' => $this->completionPayload($enrolment->fresh())]);
    }

    protected function completionPayload(DrivingEnrolment $enrolment): array
    {
        $enrolment->loadMissing('course:id,name,code,prerequisites,attendance_requirement_percent,assessment_requirements', 'student:id,student_number,full_name');
        $course = $enrolment->course;
        $topicIds = $this->topicIdsForCourse((int) $enrolment->course_id);
        $completedTopics = DrivingTopicProgress::query()
            ->where('enrolment_id', $enrolment->id)
            ->where('status', 'completed')
            ->whereIn('topic_id', $topicIds)
            ->pluck('topic_id');
        $revisionTopics = DrivingTopicProgress::query()
            ->where('enrolment_id', $enrolment->id)
            ->where('status', 'needs_revision')
            ->whereIn('topic_id', $topicIds)
            ->count();

        $attendance = DrivingTheoryAttendance::query()
            ->join('driving_theory_sessions as s', 's.id', '=', 'driving_theory_attendance.session_id')
            ->where('driving_theory_attendance.student_id', $enrolment->student_id)
            ->where('s.course_id', $enrolment->course_id)
            ->selectRaw('count(*) as total, sum(case when driving_theory_attendance.status in ("present","late") then 1 else 0 end) as attended')
            ->first();
        $attendancePercent = ($attendance && (int) $attendance->total > 0)
            ? (int) round(((int) $attendance->attended / (int) $attendance->total) * 100)
            : null;
        $attendanceRequired = (int) ($course?->attendance_requirement_percent ?? 0);

        $requirements = is_array($course?->assessment_requirements) ? $course->assessment_requirements : [];
        $requiredAssessments = (int) ($requirements['required_passed_assessments'] ?? 0);
        $requiredAverage = (float) ($requirements['minimum_average_score'] ?? 0);
        $passed = DrivingTheoryAttempt::query()
            ->where('student_id', $enrolment->student_id)
            ->whereHas('assessment', fn ($query) => $query->where('course_id', $enrolment->course_id))
            ->where('passed', true)
            ->distinct('assessment_id')
            ->count('assessment_id');
        $average = DrivingTheoryAttempt::query()
            ->where('student_id', $enrolment->student_id)
            ->whereHas('assessment', fn ($query) => $query->where('course_id', $enrolment->course_id))
            ->whereNotNull('submitted_at')
            ->avg('percentage');

        $approval = DrivingCompletionApproval::query()
            ->where('enrolment_id', $enrolment->id)
            ->with('approver:id,full_name')
            ->first();

        $checklist = [
            [
                'key' => 'topics',
                'label' => 'Required syllabus topics completed',
                'metric' => $completedTopics->count().'/'.count($topicIds),
                'percent' => count($topicIds) > 0 ? (int) round(($completedTopics->count() / count($topicIds)) * 100) : 0,
                'satisfied' => count($topicIds) > 0 && $completedTopics->count() >= count($topicIds),
            ],
            [
                'key' => 'attendance',
                'label' => 'Required theory attendance achieved',
                'metric' => $attendancePercent !== null ? $attendancePercent.'%' : 'No attendance yet',
                'required' => $attendanceRequired.'%',
                'satisfied' => $attendanceRequired === 0 || ($attendancePercent !== null && $attendancePercent >= $attendanceRequired),
            ],
            [
                'key' => 'assessments',
                'label' => 'Required assessments passed',
                'metric' => $passed.' passed'.($requiredAssessments > 0 ? ' of '.$requiredAssessments.' required' : ''),
                'satisfied' => $passed >= $requiredAssessments
                    && ($average === null || (float) $average >= $requiredAverage),
            ],
            [
                'key' => 'revision',
                'label' => 'Outstanding revision completed',
                'metric' => $revisionTopics.' topic(s) flagged',
                'satisfied' => $revisionTopics === 0,
            ],
            [
                'key' => 'prerequisites',
                'label' => 'Course prerequisites met',
                'metric' => $course?->prerequisites ?: 'No course prerequisites',
                'satisfied' => ! $course?->prerequisites,
                'requires_confirmation' => (bool) $course?->prerequisites,
            ],
        ];

        return [
            'enrolment' => $enrolment->only(['id', 'student_id', 'course_id', 'status', 'enrolled_on']),
            'student' => $enrolment->student,
            'course' => $course,
            'checklist' => $checklist,
            'eligible' => collect($checklist)->every(fn ($row) => $row['satisfied']),
            'approval' => $approval,
            'requirements' => [
                'attendance_percent' => $attendancePercent,
                'attendance_required' => $attendanceRequired,
                'average_score' => $average !== null ? round((float) $average, 1) : null,
                'assessments_passed' => $passed,
                'required_assessments' => $requiredAssessments,
            ],
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Question bank                                                       */
    /* ------------------------------------------------------------------ */

    public function questions(Request $request)
    {
        $this->organization($request);
        $query = $this->driving->scoped(DrivingQuestion::query(), $request->user(), $request, 'branch_id')
            ->with(['course:id,name,code', 'module:id,name', 'topic:id,name'])
            ->orderByDesc('id');
        if ($courseId = (int) $request->input('course_id')) {
            $query->where('course_id', $courseId);
        }
        if ($topicId = (int) $request->input('topic_id')) {
            $query->where('topic_id', $topicId);
        }
        if ($type = $request->input('type')) {
            $query->where('type', $type);
        }
        if ($difficulty = $request->input('difficulty')) {
            $query->where('difficulty', $difficulty);
        }
        if ($q = trim((string) $request->input('q', ''))) {
            $query->where('question', 'like', "%{$q}%");
        }

        return response()->json($query->paginate(min(max((int) $request->input('per_page', 25), 1), 100)));
    }

    public function storeQuestion(Request $request)
    {
        $org = $this->organization($request);
        $data = $this->questionPayload($request);
        if (! empty($data['course_id'])) {
            $this->findCourse($request, (int) $data['course_id']);
        }
        $question = DrivingQuestion::query()->create([
            ...$data,
            'organization_id' => $org->id,
            'correct_answer' => $this->wrapAnswer($data['correct_answer'] ?? null),
            'is_active' => $data['is_active'] ?? true,
        ]);
        $this->audit->logModel($request->user(), 'create', $question);

        return response()->json(['data' => $question], 201);
    }

    public function updateQuestion(Request $request, DrivingQuestion $question)
    {
        $this->owns($request, (int) $question->organization_id, $question->course?->branch_id);
        $data = $this->questionPayload($request, true);
        if (array_key_exists('correct_answer', $data)) {
            $data['correct_answer'] = $this->wrapAnswer($data['correct_answer']);
        }
        $old = $question->getAttributes();
        $question->update($data);
        $this->audit->logModel($request->user(), 'update', $question, $old);

        return response()->json(['data' => $question->fresh()]);
    }

    public function destroyQuestion(Request $request, DrivingQuestion $question)
    {
        $this->owns($request, (int) $question->organization_id, $question->course?->branch_id);
        $this->audit->logModel($request->user(), 'delete', $question);
        $question->delete();

        return response()->json(['data' => true]);
    }

    protected function questionPayload(Request $request, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'course_id' => ['nullable', 'integer'],
            'module_id' => ['nullable', 'integer'],
            'topic_id' => ['nullable', 'integer'],
            'question' => [$required, 'string', 'max:5000'],
            'type' => ['nullable', Rule::in(['multiple_choice', 'true_false', 'single_answer', 'multiple_answer', 'image', 'scenario'])],
            'options' => ['nullable', 'array'],
            'correct_answer' => ['nullable'],
            'explanation' => ['nullable', 'string', 'max:5000'],
            'difficulty' => ['nullable', Rule::in(['easy', 'medium', 'hard'])],
            'marks' => ['nullable', 'numeric', 'min:0.01', 'max:100'],
            'image_url' => ['nullable', 'string', 'max:500'],
            'category' => ['nullable', 'string', 'max:80'],
            'tags' => ['nullable', 'array'],
            'tags.*' => ['string', 'max:40'],
            'licence_category' => ['nullable', 'string', 'max:10'],
            'is_active' => ['nullable', 'boolean'],
        ]);
    }

    protected function wrapAnswer(mixed $answer): ?array
    {
        if ($answer === null) {
            return null;
        }

        return is_array($answer) ? array_values($answer) : [$answer];
    }

    /* ------------------------------------------------------------------ */
    /* Theory assessments                                                  */
    /* ------------------------------------------------------------------ */

    public function theoryAssessments(Request $request)
    {
        $this->organization($request);
        $query = $this->driving->scoped(DrivingTheoryAssessment::query(), $request->user(), $request)
            ->with(['course:id,code,name'])
            ->withCount('questions')
            ->withCount('attempts')
            ->withCount(['attempts as passed_attempts_count' => fn ($query) => $query->where('passed', true)])
            ->orderByDesc('id');
        if ($courseId = (int) $request->input('course_id')) {
            $query->where('course_id', $courseId);
        }
        if ($type = $request->input('type')) {
            $query->where('type', $type);
        }

        return response()->json($query->paginate(min(max((int) $request->input('per_page', 25), 1), 100)));
    }

    public function showTheoryAssessment(Request $request, DrivingTheoryAssessment $assessment)
    {
        $this->owns($request, (int) $assessment->organization_id, $assessment->branch_id);

        return response()->json([
            'data' => $assessment->load([
                'course:id,code,name',
                'questions:id,question,type,options,correct_answer,explanation,difficulty,marks,topic_id,image_url,category,tags,licence_category',
                'questions.topic:id,name',
            ]),
        ]);
    }

    public function storeTheoryAssessment(Request $request)
    {
        $org = $this->organization($request);
        $data = $this->assessmentPayload($request);
        $this->findCourse($request, (int) $data['course_id']);
        $assessment = DrivingTheoryAssessment::query()->create([
            ...$data,
            'organization_id' => $org->id,
            'branch_id' => $this->driving->branchIdForShared($request->user(), $data, $request),
            'is_active' => $data['is_active'] ?? true,
        ]);
        if (! empty($data['question_ids'])) {
            $this->applyAssessmentQuestions($assessment, $data['question_ids']);
        }
        $this->audit->logModel($request->user(), 'create', $assessment);

        return response()->json(['data' => $assessment->load('questions')], 201);
    }

    public function updateTheoryAssessment(Request $request, DrivingTheoryAssessment $assessment)
    {
        $this->owns($request, (int) $assessment->organization_id, $assessment->branch_id);
        $data = $this->assessmentPayload($request, true);
        $questionIds = $data['question_ids'] ?? null;
        unset($data['question_ids']);
        $old = $assessment->getAttributes();
        $assessment->update($data);
        if ($questionIds !== null) {
            $this->applyAssessmentQuestions($assessment, $questionIds);
        }
        $this->audit->logModel($request->user(), 'update', $assessment, $old);

        return response()->json(['data' => $assessment->fresh()->load('questions')]);
    }

    public function destroyTheoryAssessment(Request $request, DrivingTheoryAssessment $assessment)
    {
        $this->owns($request, (int) $assessment->organization_id, $assessment->branch_id);
        $this->audit->logModel($request->user(), 'delete', $assessment);
        $assessment->delete();

        return response()->json(['data' => true]);
    }

    public function syncAssessmentQuestions(Request $request, DrivingTheoryAssessment $assessment)
    {
        $this->owns($request, (int) $assessment->organization_id, $assessment->branch_id);
        $data = $request->validate([
            'question_ids' => ['required', 'array'],
            'question_ids.*' => ['integer'],
        ]);
        $this->applyAssessmentQuestions($assessment, $data['question_ids']);
        $assessment->refresh();

        return response()->json(['data' => $assessment->load('questions')]);
    }

    protected function applyAssessmentQuestions(DrivingTheoryAssessment $assessment, array $ids): void
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $valid = DrivingQuestion::query()
            ->where('organization_id', $assessment->organization_id)
            ->where(function ($query) use ($assessment) {
                $query->where('course_id', $assessment->course_id)->orWhereNull('course_id');
            })
            ->whereIn('id', $ids)
            ->pluck('id')
            ->all();
        $payload = [];
        foreach ($ids as $index => $id) {
            if (in_array($id, $valid, true)) {
                $payload[$id] = ['sort_order' => $index, 'marks' => null];
            }
        }
        $assessment->questions()->sync($payload);
    }

    public function assessmentResults(Request $request, DrivingTheoryAssessment $assessment)
    {
        $this->owns($request, (int) $assessment->organization_id, $assessment->branch_id);
        $attempts = $assessment->attempts()
            ->with(['student:id,student_number,full_name', 'answers.question:id,question,topic_id,correct_answer'])
            ->orderByDesc('submitted_at')
            ->orderByDesc('id')
            ->get();
        $submitted = $attempts->whereNotNull('submitted_at');
        $passed = $submitted->where('passed', true)->count();
        $topicGaps = $attempts->flatMap(fn ($attempt) => $attempt->answers->where('is_correct', false)->pluck('question.topic_id'))
            ->filter()
            ->countBy()
            ->sortDesc();

        return response()->json([
            'data' => $attempts,
            'summary' => [
                'attempts' => $attempts->count(),
                'submitted' => $submitted->count(),
                'passed' => $passed,
                'failed' => $submitted->count() - $passed,
                'pass_rate' => $submitted->count() > 0 ? (int) round(($passed / $submitted->count()) * 100) : 0,
                'average_percentage' => $submitted->count() > 0 ? round((float) $submitted->avg('percentage'), 1) : 0.0,
                'topics_requiring_revision' => $topicGaps,
            ],
        ]);
    }

    public function storeAttempt(Request $request, DrivingTheoryAssessment $assessment)
    {
        $this->owns($request, (int) $assessment->organization_id, $assessment->branch_id);
        $data = $request->validate([
            'student_id' => ['required', 'integer'],
            'enrolment_id' => ['nullable', 'integer'],
            'started_at' => ['nullable', 'date'],
            'submitted_at' => ['nullable', 'date'],
            'duration_seconds' => ['nullable', 'integer', 'min:0'],
            'override' => ['nullable', 'boolean'],
            'score' => ['nullable', 'numeric', 'min:0'],
            'answers' => ['nullable', 'array'],
            'answers.*.question_id' => ['required_with:answers', 'integer'],
            'answers.*.answer' => ['nullable'],
        ]);
        $student = DrivingStudent::query()
            ->where('organization_id', $assessment->organization_id)
            ->findOrFail((int) $data['student_id']);
        $this->driving->assertBranchAccess($request->user(), $student->branch_id);

        $attemptsCount = DrivingTheoryAttempt::query()
            ->where('assessment_id', $assessment->id)
            ->where('student_id', $student->id)
            ->count();
        $limit = (int) $assessment->attempt_limit;
        if ($limit > 0 && $attemptsCount >= $limit && ! ($data['override'] ?? false)) {
            throw ValidationException::withMessages([
                'student_id' => ["This learner has used all {$limit} allowed attempt(s). An authorised staff member can override to record a retake."],
            ]);
        }

        $assessment->load('questions');
        $answers = collect($data['answers'] ?? [])->keyBy('question_id');
        $maxScore = 0.0;
        $score = 0.0;
        $rows = [];

        foreach ($assessment->questions as $question) {
            $marks = (float) ($question->pivot->marks ?? $question->marks);
            $maxScore += $marks;
            $given = $answers->get($question->id);
            $answer = $given['answer'] ?? null;
            $correct = $assessment->auto_mark
                ? $this->answersMatch($answer, $question->correct_answer)
                : null;
            $awarded = $assessment->auto_mark ? ($correct ? $marks : 0) : 0;
            if ($correct) {
                $score += $marks;
            }
            $rows[] = [
                'organization_id' => $assessment->organization_id,
                'question_id' => $question->id,
                'answer' => $this->wrapAnswer($answer),
                'is_correct' => $correct,
                'marks_awarded' => $awarded,
            ];
        }

        if (! $assessment->auto_mark) {
            $score = (float) ($data['score'] ?? 0);
        }

        $round = (int) DrivingTheoryAttempt::query()
            ->where('assessment_id', $assessment->id)
            ->where('student_id', $student->id)
            ->max('attempt_number') + 1;
        $percentage = $maxScore > 0 ? round(($score / $maxScore) * 100, 2) : 0.0;
        $attempt = DrivingTheoryAttempt::query()->create([
            'organization_id' => $assessment->organization_id,
            'assessment_id' => $assessment->id,
            'student_id' => $student->id,
            'enrolment_id' => $data['enrolment_id'] ?? null,
            'attempt_number' => $round,
            'started_at' => $data['started_at'] ?? now(),
            'submitted_at' => $data['submitted_at'] ?? now(),
            'score' => min($score, $maxScore),
            'max_score' => $maxScore,
            'percentage' => $percentage,
            'passed' => $percentage >= (float) $assessment->pass_mark,
            'duration_seconds' => $data['duration_seconds'] ?? null,
            'recorded_by' => $request->user()->id,
        ]);

        foreach ($rows as $row) {
            DrivingTheoryAttemptAnswer::query()->create(['attempt_id' => $attempt->id, ...$row]);
        }

        if ($attempt->enrolment_id) {
            $this->flagRevisionTopics((int) $attempt->enrolment_id, $assessment, $rows);
        }
        $this->audit->logModel($request->user(), 'create', $attempt);

        return response()->json([
            'data' => $attempt->load('answers.question:id,question,topic_id,correct_answer,explanation'),
            'topics_requiring_revision' => collect($rows)->where('is_correct', false)->pluck('question_id'),
        ], 201);
    }

    public function attempts(Request $request)
    {
        $org = $this->organization($request);
        $query = DrivingTheoryAttempt::query()
            ->where('organization_id', $org->id)
            ->with([
                'assessment:id,name,type,pass_mark,course_id',
                'assessment.course:id,name',
                'student:id,student_number,full_name,branch_id',
            ]);

        if (($branchId = $this->driving->branchFilterId($request->user(), $request)) !== null) {
            $query->whereHas('student', fn ($inner) => $inner->where('branch_id', $branchId));
        }
        if ($assessmentId = (int) $request->input('assessment_id', 0)) {
            $query->where('assessment_id', $assessmentId);
        }
        if ($studentId = (int) $request->input('student_id', 0)) {
            $query->where('student_id', $studentId);
        }
        if ($from = $request->input('from')) {
            $query->whereDate('submitted_at', '>=', $from);
        }
        if ($to = $request->input('to')) {
            $query->whereDate('submitted_at', '<=', $to);
        }

        return response()->json([
            'data' => $query->orderByDesc('submitted_at')->orderByDesc('id')->limit(500)->get(),
        ]);
    }

    public function showAttempt(Request $request, DrivingTheoryAttempt $attempt)
    {
        $this->owns($request, (int) $attempt->organization_id, $attempt->assessment?->branch_id);

        return response()->json([
            'data' => $attempt->load([
                'assessment:id,name,course_id,pass_mark,total_marks,type',
                'student:id,student_number,full_name',
                'answers.question:id,question,type,options,correct_answer,explanation,topic_id,marks',
                'answers.question.topic:id,name',
            ]),
        ]);
    }

    protected function flagRevisionTopics(int $enrolmentId, DrivingTheoryAssessment $assessment, array $rows): void
    {
        $enrolment = DrivingEnrolment::query()->find($enrolmentId);
        if (! $enrolment) {
            return;
        }
        $questionIds = collect($rows)->where('is_correct', false)->pluck('question_id')->all();
        $topicIds = DrivingQuestion::query()->whereIn('id', $questionIds)->whereNotNull('topic_id')->pluck('topic_id')->unique();
        foreach ($topicIds as $topicId) {
            $existing = DrivingTopicProgress::query()
                ->where('enrolment_id', $enrolmentId)
                ->where('topic_id', $topicId)
                ->first();
            if ($existing?->status === 'completed') {
                continue;
            }
            DrivingTopicProgress::query()->updateOrCreate(
                ['enrolment_id' => $enrolmentId, 'topic_id' => $topicId],
                ['organization_id' => $enrolment->organization_id, 'status' => 'needs_revision'],
            );
        }
    }

    protected function answersMatch(mixed $given, mixed $correct): bool
    {
        $normalize = function (mixed $value): array {
            $values = is_array($value) ? $value : ($value === null ? [] : [$value]);
            $values = array_map(function ($item) {
                if (is_bool($item)) {
                    return $item ? 'true' : 'false';
                }

                return strtolower(trim((string) $item));
            }, $values);
            $values = array_values(array_filter($values, fn ($item) => $item !== ''));
            sort($values);

            return $values;
        };

        $left = $normalize($given);
        $right = $normalize($correct);

        return $left !== [] && $left === $right;
    }

    protected function assessmentPayload(Request $request, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'course_id' => [$required, 'integer'],
            'name' => [$required, 'string', 'max:160'],
            'type' => ['nullable', Rule::in(['quiz', 'unit', 'module', 'mock', 'final', 'revision'])],
            'total_marks' => ['nullable', 'numeric', 'min:0'],
            'pass_mark' => ['nullable', 'numeric', 'min:0'],
            'duration_minutes' => ['nullable', 'integer', 'min:1', 'max:600'],
            'question_count' => ['nullable', 'integer', 'min:1', 'max:500'],
            'randomize_questions' => ['nullable', 'boolean'],
            'shuffle_answers' => ['nullable', 'boolean'],
            'attempt_limit' => ['nullable', 'integer', 'min:0', 'max:20'],
            'auto_mark' => ['nullable', 'boolean'],
            'retake_rules' => ['nullable', 'string', 'max:500'],
            'available_from' => ['nullable', 'date'],
            'available_to' => ['nullable', 'date', 'after_or_equal:available_from'],
            'instructions' => ['nullable', 'string', 'max:5000'],
            'is_active' => ['nullable', 'boolean'],
            'question_ids' => ['nullable', 'array'],
            'question_ids.*' => ['integer'],
        ]);
    }

    /* ------------------------------------------------------------------ */
    /* Learning materials                                                  */
    /* ------------------------------------------------------------------ */

    public function materials(Request $request)
    {
        $org = $this->organization($request);
        $query = DrivingCourseResource::query()
            ->where('organization_id', $org->id)
            ->with(['course:id,code,name', 'module:id,name', 'unit:id,name', 'topic:id,name'])
            ->orderBy('course_id')
            ->orderBy('sort_order')
            ->orderBy('id');
        if (($branchId = $this->driving->branchFilterId($request->user(), $request)) !== null) {
            $query->whereHas('course', fn ($course) => $course->where(function ($scope) use ($branchId) {
                $scope->where('branch_id', $branchId)->orWhereNull('branch_id');
            }));
        }
        if ($courseId = (int) $request->input('course_id')) {
            $query->where('course_id', $courseId);
        }
        if ($moduleId = (int) $request->input('module_id')) {
            $query->where('module_id', $moduleId);
        }
        if ($topicId = (int) $request->input('topic_id')) {
            $query->where('topic_id', $topicId);
        }
        if ($kind = $request->input('kind')) {
            $query->where('kind', $kind);
        }
        if ($q = trim((string) $request->input('q', ''))) {
            $query->where('title', 'like', "%{$q}%");
        }
        if (! $request->boolean('include_archived')) {
            $query->where('is_active', true);
        }

        $rows = $query->get()->each(fn (DrivingCourseResource $resource) => $this->appendFileUrl($resource));

        return response()->json(['data' => $rows]);
    }

    public function storeMaterial(Request $request)
    {
        $org = $this->organization($request);
        $data = $request->validate([
            'course_id' => ['required', 'integer'],
            'module_id' => ['nullable', 'integer'],
            'unit_id' => ['nullable', 'integer'],
            'topic_id' => ['nullable', 'integer'],
            'kind' => ['required', Rule::in(['material', 'road_sign', 'video', 'quiz', 'presentation', 'notes', 'image', 'pdf'])],
            'title' => ['required', 'string', 'max:200'],
            'summary' => ['nullable', 'string', 'max:500'],
            'body' => ['nullable', 'string', 'max:20000'],
            'url' => ['nullable', 'string', 'max:500'],
            'duration_minutes' => ['nullable', 'integer', 'min:1', 'max:600'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:999'],
            'file' => ['nullable', 'file', 'max:51200', 'mimes:pdf,jpeg,jpg,png,webp,mp4,mov,ppt,pptx,doc,docx,txt'],
        ]);
        $course = $this->findCourse($request, (int) $data['course_id']);
        $file = $request->file('file');
        $path = $file ? $file->store(OrganizationPublicStorage::path($org, 'driving', 'materials', (string) $course->id), 'public') : null;
        $resource = DrivingCourseResource::query()->create([
            ...collect($data)->except('file')->all(),
            'organization_id' => $org->id,
            'file_path' => $path,
            'mime_type' => $file?->getMimeType(),
            'file_size' => $file?->getSize(),
            'sort_order' => $data['sort_order'] ?? 0,
            'is_active' => true,
        ]);
        $this->appendFileUrl($resource);
        $this->audit->logModel($request->user(), 'create', $resource);

        return response()->json(['data' => $resource], 201);
    }

    public function updateMaterial(Request $request, DrivingCourseResource $resource)
    {
        $this->owns($request, (int) $resource->organization_id, $resource->course?->branch_id);
        $data = $request->validate([
            'module_id' => ['nullable', 'integer'],
            'unit_id' => ['nullable', 'integer'],
            'topic_id' => ['nullable', 'integer'],
            'kind' => ['nullable', Rule::in(['material', 'road_sign', 'video', 'quiz', 'presentation', 'notes', 'image', 'pdf'])],
            'title' => ['sometimes', 'string', 'max:200'],
            'summary' => ['nullable', 'string', 'max:500'],
            'body' => ['nullable', 'string', 'max:20000'],
            'url' => ['nullable', 'string', 'max:500'],
            'duration_minutes' => ['nullable', 'integer', 'min:1', 'max:600'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:999'],
            'is_active' => ['nullable', 'boolean'],
            'file' => ['nullable', 'file', 'max:51200', 'mimes:pdf,jpeg,jpg,png,webp,mp4,mov,ppt,pptx,doc,docx,txt'],
        ]);
        $file = $request->file('file');
        if ($file) {
            if ($resource->file_path) {
                Storage::disk('public')->delete($resource->file_path);
            }
            $data['file_path'] = $file->store(
                OrganizationPublicStorage::path($resource->organization_id, 'driving', 'materials', (string) $resource->course_id),
                'public',
            );
            $data['mime_type'] = $file->getMimeType();
            $data['file_size'] = $file->getSize();
        }
        unset($data['file']);
        $old = $resource->getAttributes();
        $resource->update($data);
        $this->audit->logModel($request->user(), 'update', $resource, $old);
        $resource->refresh();
        $this->appendFileUrl($resource);

        return response()->json(['data' => $resource]);
    }

    public function archiveMaterial(Request $request, DrivingCourseResource $resource)
    {
        $this->owns($request, (int) $resource->organization_id, $resource->course?->branch_id);
        $data = $request->validate(['archived' => ['required', 'boolean']]);
        $resource->update(['is_active' => ! $data['archived']]);
        $this->audit->logModel($request->user(), $data['archived'] ? 'archive' : 'restore', $resource);

        return response()->json(['data' => $resource->fresh()]);
    }

    protected function appendFileUrl(DrivingCourseResource $resource): void
    {
        $resource->setAttribute(
            'file_url',
            $resource->file_path ? Storage::disk('public')->url($resource->file_path) : null,
        );
    }

    /* ------------------------------------------------------------------ */
    /* Theory reports                                                      */
    /* ------------------------------------------------------------------ */

    public function reports(Request $request)
    {
        $org = $this->organization($request);
        $report = (string) $request->input('report', 'course_performance');
        $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);
        $from = $request->input('from') ? Carbon::parse($request->input('from'))->startOfDay() : null;
        $to = $request->input('to') ? Carbon::parse($request->input('to'))->endOfDay() : null;
        $courseId = (int) $request->input('course_id') ?: null;
        $branchId = $this->driving->branchFilterId($request->user(), $request);
        $instructorId = (int) $request->input('instructor_id') ?: null;

        [$header, $rows, $summary] = $this->reportData($org, $report, compact('from', 'to', 'courseId', 'branchId', 'instructorId'));

        if ($request->input('format') === 'csv') {
            return $this->csv("theory-{$report}.csv", $header, $rows);
        }

        return response()->json([
            'data' => $rows,
            'header' => $header,
            'summary' => $summary,
            'report' => $report,
        ]);
    }

    protected function reportData(Organization $org, string $report, array $filters): array
    {
        ['from' => $from, 'to' => $to, 'courseId' => $courseId, 'branchId' => $branchId, 'instructorId' => $instructorId] = $filters;
        $orgId = (int) $org->id;

        $courses = DrivingCourse::query()
            ->where('organization_id', $orgId)
            ->when($courseId, fn ($query) => $query->whereKey($courseId))
            ->when($branchId, fn ($query) => $query->where(fn ($inner) => $inner->where('branch_id', $branchId)->orWhereNull('branch_id')))
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'branch_id']);

        return match ($report) {
            'enrollment' => $this->reportEnrollment($courses, $from, $to),
            'completion' => $this->reportCompletion($courses, $branchId),
            'attendance' => $this->reportAttendance($courses, $from, $to, $instructorId),
            'student_progress' => $this->reportStudentProgress($courses, $branchId),
            'assessment_results' => $this->reportAssessmentResults($courses, $from, $to),
            'pass_fail' => $this->reportPassFail($courses, $from, $to),
            'failed_topics' => $this->reportFailedTopics($courses, $from, $to),
            'retake_history' => $this->reportRetakeHistory($courses),
            'instructor_workload' => $this->reportInstructorWorkload($orgId, $from, $to),
            'ready_for_practical' => $this->reportReadyForPractical($courses),
            default => $this->reportCoursePerformance($courses),
        };
    }

    protected function reportEnrollment($courses, ?Carbon $from, ?Carbon $to): array
    {
        $ids = $courses->pluck('id')->all();
        $rows = DrivingEnrolment::query()
            ->whereIn('course_id', $ids)
            ->when($from, fn ($query) => $query->where('enrolled_on', '>=', $from->toDateString()))
            ->when($to, fn ($query) => $query->where('enrolled_on', '<=', $to->toDateString()))
            ->selectRaw('course_id, count(*) as enrolments, sum(case when status = "active" then 1 else 0 end) as active, sum(case when status = "completed" then 1 else 0 end) as completed')
            ->groupBy('course_id')
            ->get()
            ->keyBy('course_id');

        $data = $courses->map(function ($course) use ($rows) {
            $row = $rows->get($course->id);

            return [
                'course' => $course->name,
                'code' => $course->code,
                'enrolments' => (int) ($row->enrolments ?? 0),
                'active' => (int) ($row->active ?? 0),
                'completed' => (int) ($row->completed ?? 0),
            ];
        })->values()->all();

        return [
            ['Course', 'Code', 'Enrolments', 'Active', 'Completed'],
            $data,
            [
                'enrolments' => array_sum(array_column($data, 'enrolments')),
                'active' => array_sum(array_column($data, 'active')),
                'completed' => array_sum(array_column($data, 'completed')),
            ],
        ];
    }

    protected function reportCompletion($courses, ?int $branchId): array
    {
        $ids = $courses->pluck('id')->all();
        $approved = DB::table('driving_completion_approvals as ca')
            ->join('driving_enrolments as e', 'e.id', '=', 'ca.enrolment_id')
            ->whereIn('e.course_id', $ids)
            ->where('ca.status', 'approved')
            ->groupBy('e.course_id')
            ->select('e.course_id', DB::raw('count(*) as approved'))
            ->pluck('approved', 'e.course_id');
        $students = DrivingEnrolment::query()
            ->whereIn('course_id', $ids)
            ->when($branchId, fn ($query) => $query->where('branch_id', $branchId))
            ->selectRaw('course_id, count(distinct student_id) as learners, sum(case when status = "completed" then 1 else 0 end) as completed')
            ->groupBy('course_id')
            ->get()
            ->keyBy('course_id');

        $data = $courses->map(function ($course) use ($approved, $students) {
            $row = $students->get($course->id);
            $learners = (int) ($row->learners ?? 0);
            $ready = (int) ($approved[$course->id] ?? 0);

            return [
                'course' => $course->name,
                'learners' => $learners,
                'completed' => (int) ($row->completed ?? 0),
                'ready_for_practical' => $ready,
                'completion_rate' => $learners > 0 ? (int) round(($ready / $learners) * 100) : 0,
            ];
        })->values()->all();

        return [
            ['Course', 'Learners', 'Completed enrolments', 'Ready for practical', 'Approval rate %'],
            $data,
            ['learners' => array_sum(array_column($data, 'learners')), 'ready' => array_sum(array_column($data, 'ready_for_practical'))],
        ];
    }

    protected function reportAttendance($courses, ?Carbon $from, ?Carbon $to, ?int $instructorId): array
    {
        $ids = $courses->pluck('id')->all();
        $rows = DrivingTheorySession::query()
            ->whereIn('course_id', $ids)
            ->when($from, fn ($query) => $query->where('starts_at', '>=', $from))
            ->when($to, fn ($query) => $query->where('starts_at', '<=', $to))
            ->when($instructorId, fn ($query) => $query->where('instructor_id', $instructorId))
            ->with('course:id,name')
            ->withCount([
                'attendance as present_count' => fn ($query) => $query->whereIn('status', ['present', 'late']),
                'attendance as absent_count' => fn ($query) => $query->where('status', 'absent'),
                'attendance as excused_count' => fn ($query) => $query->where('status', 'excused'),
            ])
            ->orderBy('starts_at')
            ->get();

        $data = $rows->map(fn (DrivingTheorySession $session) => [
            'date' => $session->starts_at?->toDateTimeString(),
            'course' => $session->course?->name,
            'present' => $session->present_count,
            'absent' => $session->absent_count,
            'excused' => $session->excused_count,
            'attendance_percent' => ($session->present_count + $session->absent_count + $session->excused_count) > 0
                ? (int) round(($session->present_count / ($session->present_count + $session->absent_count + $session->excused_count)) * 100)
                : 0,
        ])->all();

        return [
            ['Date', 'Course', 'Present', 'Absent', 'Excused', 'Attendance %'],
            $data,
            ['sessions' => count($data)],
        ];
    }

    protected function reportStudentProgress($courses, ?int $branchId): array
    {
        $ids = $courses->pluck('id')->all();
        $enrolments = DrivingEnrolment::query()
            ->whereIn('course_id', $ids)
            ->when($branchId, fn ($query) => $query->where('branch_id', $branchId))
            ->with(['student:id,student_number,full_name', 'course:id,name'])
            ->get();

        $totals = DB::table('driving_curriculum_topics as t')
            ->join('driving_curriculum_units as u', 'u.id', '=', 't.unit_id')
            ->join('driving_curriculum_modules as m', 'm.id', '=', 'u.module_id')
            ->join('driving_curriculum_templates as tpl', 'tpl.id', '=', 'm.template_id')
            ->whereIn('tpl.course_id', $ids)
            ->groupBy('tpl.course_id')
            ->select('tpl.course_id', DB::raw('count(t.id) as total'))
            ->pluck('total', 'tpl.course_id');
        $done = DB::table('driving_topic_progress')
            ->whereIn('enrolment_id', $enrolments->pluck('id')->all())
            ->where('status', 'completed')
            ->groupBy('enrolment_id')
            ->select('enrolment_id', DB::raw('count(*) as done'))
            ->pluck('done', 'enrolment_id');

        $data = $enrolments->map(function (DrivingEnrolment $enrolment) use ($totals, $done) {
            $total = (int) ($totals[$enrolment->course_id] ?? 0);
            $completed = (int) ($done[$enrolment->id] ?? 0);

            return [
                'student_number' => $enrolment->student?->student_number,
                'student' => $enrolment->student?->full_name,
                'course' => $enrolment->course?->name,
                'completed_topics' => $completed,
                'total_topics' => $total,
                'completion_percent' => $total > 0 ? (int) round(($completed / $total) * 100) : 0,
            ];
        })->values()->all();

        return [
            ['Student number', 'Student', 'Course', 'Completed topics', 'Total topics', 'Completion %'],
            $data,
            ['learners' => count($data)],
        ];
    }

    protected function reportAssessmentResults($courses, ?Carbon $from, ?Carbon $to): array
    {
        $ids = $courses->pluck('id')->all();
        $attempts = DrivingTheoryAttempt::query()
            ->whereHas('assessment', fn ($query) => $query->whereIn('course_id', $ids))
            ->when($from, fn ($query) => $query->where('submitted_at', '>=', $from))
            ->when($to, fn ($query) => $query->where('submitted_at', '<=', $to))
            ->with(['assessment:id,name,pass_mark', 'student:id,student_number,full_name'])
            ->orderByDesc('submitted_at')
            ->get();

        $data = $attempts->map(fn (DrivingTheoryAttempt $attempt) => [
            'student_number' => $attempt->student?->student_number,
            'student' => $attempt->student?->full_name,
            'assessment' => $attempt->assessment?->name,
            'attempt' => $attempt->attempt_number,
            'score' => (float) $attempt->score,
            'max_score' => (float) $attempt->max_score,
            'percentage' => (float) $attempt->percentage,
            'passed' => $attempt->passed ? 'Yes' : 'No',
            'submitted_at' => $attempt->submitted_at?->toDateTimeString(),
        ])->all();

        return [
            ['Student number', 'Student', 'Assessment', 'Attempt', 'Score', 'Max', 'Percentage', 'Passed', 'Submitted'],
            $data,
            ['attempts' => count($data), 'passed' => $attempts->where('passed', true)->count()],
        ];
    }

    protected function reportPassFail($courses, ?Carbon $from, ?Carbon $to): array
    {
        $ids = $courses->pluck('id')->all();
        $assessments = DrivingTheoryAssessment::query()
            ->whereIn('course_id', $ids)
            ->withCount([
                'attempts as total_attempts' => fn ($query) => $query->when($from, fn ($inner) => $inner->where('submitted_at', '>=', $from))->when($to, fn ($inner) => $inner->where('submitted_at', '<=', $to)),
                'attempts as passed_attempts' => fn ($query) => $query->where('passed', true)->when($from, fn ($inner) => $inner->where('submitted_at', '>=', $from))->when($to, fn ($inner) => $inner->where('submitted_at', '<=', $to)),
            ])
            ->with('course:id,name')
            ->get();

        $data = $assessments->map(fn (DrivingTheoryAssessment $assessment) => [
            'assessment' => $assessment->name,
            'course' => $assessment->course?->name,
            'attempts' => $assessment->total_attempts,
            'passed' => $assessment->passed_attempts,
            'failed' => $assessment->total_attempts - $assessment->passed_attempts,
            'pass_rate' => $assessment->total_attempts > 0 ? (int) round(($assessment->passed_attempts / $assessment->total_attempts) * 100) : 0,
        ])->all();

        return [
            ['Assessment', 'Course', 'Attempts', 'Passed', 'Failed', 'Pass rate %'],
            $data,
            ['attempts' => array_sum(array_column($data, 'attempts'))],
        ];
    }

    protected function reportFailedTopics($courses, ?Carbon $from, ?Carbon $to): array
    {
        $ids = $courses->pluck('id')->all();
        $rows = DrivingTheoryAttemptAnswer::query()
            ->join('driving_theory_attempts as a', 'a.id', '=', 'driving_theory_attempt_answers.attempt_id')
            ->join('driving_question_bank as q', 'q.id', '=', 'driving_theory_attempt_answers.question_id')
            ->join('driving_theory_assessments as ta', 'ta.id', '=', 'a.assessment_id')
            ->leftJoin('driving_curriculum_topics as t', 't.id', '=', 'q.topic_id')
            ->whereIn('ta.course_id', $ids)
            ->where('driving_theory_attempt_answers.is_correct', false)
            ->when($from, fn ($query) => $query->where('a.submitted_at', '>=', $from))
            ->when($to, fn ($query) => $query->where('a.submitted_at', '<=', $to))
            ->groupBy('q.topic_id', 't.name', 'ta.course_id')
            ->select('ta.course_id', 't.name as topic', DB::raw('count(*) as misses'))
            ->orderByDesc('misses')
            ->get();

        $courseNames = $courses->pluck('name', 'id');
        $data = $rows->map(fn ($row) => [
            'topic' => $row->topic ?: 'Unmapped question',
            'course' => $courseNames[$row->course_id] ?? null,
            'misses' => (int) $row->misses,
        ])->all();

        return [
            ['Topic', 'Course', 'Incorrect answers'],
            $data,
            ['topics' => count($data)],
        ];
    }

    protected function reportRetakeHistory($courses): array
    {
        $ids = $courses->pluck('id')->all();
        $attempts = DrivingTheoryAttempt::query()
            ->whereHas('assessment', fn ($query) => $query->whereIn('course_id', $ids))
            ->where('attempt_number', '>', 1)
            ->with(['student:id,student_number,full_name', 'assessment:id,name'])
            ->orderByDesc('submitted_at')
            ->get()
            ->groupBy(fn ($attempt) => $attempt->student_id.'-'.$attempt->assessment_id);

        $data = $attempts->map(function ($group) {
            $latest = $group->first();

            return [
                'student_number' => $latest->student?->student_number,
                'student' => $latest->student?->full_name,
                'assessment' => $latest->assessment?->name,
                'attempts' => $group->count() + 1,
                'latest_attempt' => $latest->attempt_number,
                'latest_percentage' => (float) $latest->percentage,
                'passed' => $latest->passed ? 'Yes' : 'No',
            ];
        })->values()->all();

        return [
            ['Student number', 'Student', 'Assessment', 'Attempts', 'Latest attempt', 'Latest %', 'Passed'],
            $data,
            ['retakes' => count($data)],
        ];
    }

    protected function reportInstructorWorkload(int $orgId, ?Carbon $from, ?Carbon $to): array
    {
        $rows = DrivingTheorySession::query()
            ->where('organization_id', $orgId)
            ->whereNotNull('instructor_id')
            ->when($from, fn ($query) => $query->where('starts_at', '>=', $from))
            ->when($to, fn ($query) => $query->where('starts_at', '<=', $to))
            ->with('instructor:id,full_name')
            ->get()
            ->groupBy('instructor_id');

        $data = $rows->map(function ($sessions) {
            $instructor = $sessions->first()->instructor;
            $minutes = $sessions->sum(fn ($session) => $session->starts_at->diffInMinutes($session->ends_at));

            return [
                'instructor' => $instructor?->full_name,
                'sessions' => $sessions->count(),
                'completed' => $sessions->where('status', 'completed')->count(),
                'hours' => round($minutes / 60, 1),
                'learners' => $sessions->sum('capacity'),
            ];
        })->values()->all();

        return [
            ['Instructor', 'Sessions', 'Completed', 'Hours', 'Capacity'],
            $data,
            ['instructors' => count($data)],
        ];
    }

    protected function reportReadyForPractical($courses): array
    {
        $ids = $courses->pluck('id')->all();
        $rows = DrivingCompletionApproval::query()
            ->where('status', 'approved')
            ->whereHas('enrolment', fn ($query) => $query->whereIn('course_id', $ids))
            ->with(['enrolment.student:id,student_number,full_name', 'enrolment.course:id,name', 'approver:id,full_name'])
            ->orderByDesc('approved_on')
            ->get();

        $data = $rows->map(fn (DrivingCompletionApproval $approval) => [
            'student_number' => $approval->enrolment?->student?->student_number,
            'student' => $approval->enrolment?->student?->full_name,
            'course' => $approval->enrolment?->course?->name,
            'approved_on' => $approval->approved_on?->toDateTimeString(),
            'approved_by' => $approval->approver?->full_name,
        ])->all();

        return [
            ['Student number', 'Student', 'Course', 'Approved on', 'Approved by'],
            $data,
            ['students' => count($data)],
        ];
    }

    protected function reportCoursePerformance($courses): array
    {
        $ids = $courses->pluck('id')->all();
        $stats = $this->catalogueStats($ids);
        $avgScores = DrivingTheoryAttempt::query()
            ->join('driving_theory_assessments as a', 'a.id', '=', 'driving_theory_attempts.assessment_id')
            ->whereIn('a.course_id', $ids)
            ->whereNotNull('driving_theory_attempts.submitted_at')
            ->groupBy('a.course_id')
            ->select('a.course_id', DB::raw('avg(driving_theory_attempts.percentage) as avg_score'))
            ->pluck('avg_score', 'a.course_id');

        $data = $courses->map(function ($course) use ($stats, $avgScores) {
            $row = $stats[(int) $course->id] ?? $this->emptyCourseStats();

            return [
                'course' => $course->name,
                'code' => $course->code,
                'learners' => $row['enrolled_students'],
                'average_theory_completion' => $row['average_theory_completion'],
                'average_assessment_score' => round((float) ($avgScores[$course->id] ?? 0), 1),
                'ready_for_practical' => $row['ready_for_practical'],
                'completion_rate' => $row['completion_rate'],
            ];
        })->values()->all();

        return [
            ['Course', 'Code', 'Learners', 'Avg theory completion %', 'Avg assessment score', 'Ready for practical', 'Completion rate %'],
            $data,
            ['courses' => count($data)],
        ];
    }

    protected function csv(string $filename, array $header, iterable $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($header, $rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, $header);
            foreach ($rows as $row) {
                fputcsv($out, array_values(is_array($row) ? $row : (array) $row));
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    /* ------------------------------------------------------------------ */
    /* Scoping helpers                                                     */
    /* ------------------------------------------------------------------ */

    protected function organization(Request $request): Organization
    {
        /** @var User $user */
        $user = $request->user();
        $user->loadMissing('organization');
        $org = $user->organization;
        abort_unless($org, 403, 'No organisation is signed in.');
        abort_unless(app(CapabilityGate::class)->forOrganization($org)->enabled('driving'), 403, 'Driving School is not enabled for this organisation.');

        return $org;
    }

    protected function owns(Request $request, int $organizationId, ?int $branchId = null): void
    {
        abort_unless((int) $this->organization($request)->id === $organizationId, 404);
        $this->driving->assertBranchAccess($request->user(), $branchId);
    }

    protected function findCourse(Request $request, int $courseId): DrivingCourse
    {
        $course = DrivingCourse::query()->findOrFail($courseId);
        $this->owns($request, (int) $course->organization_id, $course->branch_id);

        return $course;
    }

    protected function ownsModule(Request $request, DrivingCurriculumModule $module): void
    {
        $this->owns($request, (int) $module->organization_id, $module->template?->course?->branch_id);
    }

    protected function ownsUnit(Request $request, DrivingCurriculumUnit $unit): void
    {
        $this->owns($request, (int) $unit->organization_id, $unit->module?->template?->course?->branch_id);
    }

    protected function ownsTopic(Request $request, DrivingCurriculumTopic $topic): void
    {
        $this->owns($request, (int) $topic->organization_id, $topic->unit?->module?->template?->course?->branch_id);
    }

    protected function ownsSession(Request $request, DrivingTheorySession $session): void
    {
        $this->owns($request, (int) $session->organization_id, $session->branch_id);
    }

    protected function ownsEnrolment(Request $request, DrivingEnrolment $enrolment): void
    {
        $this->owns($request, (int) $enrolment->organization_id, $enrolment->branch_id);
    }

    protected function topicIdsForCourse(int $courseId): array
    {
        return DrivingCurriculumTopic::query()
            ->join('driving_curriculum_units as u', 'u.id', '=', 'driving_curriculum_topics.unit_id')
            ->join('driving_curriculum_modules as m', 'm.id', '=', 'u.module_id')
            ->join('driving_curriculum_templates as tpl', 'tpl.id', '=', 'm.template_id')
            ->where('tpl.course_id', $courseId)
            ->pluck('driving_curriculum_topics.id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    protected function assertTopicInCourse(DrivingCurriculumTopic $topic, int $courseId): void
    {
        $matches = DrivingCurriculumTopic::query()
            ->join('driving_curriculum_units as u', 'u.id', '=', 'driving_curriculum_topics.unit_id')
            ->join('driving_curriculum_modules as m', 'm.id', '=', 'u.module_id')
            ->join('driving_curriculum_templates as tpl', 'tpl.id', '=', 'm.template_id')
            ->where('tpl.course_id', $courseId)
            ->where('driving_curriculum_topics.id', $topic->id)
            ->exists();
        abort_unless($matches, 422, 'That topic does not belong to the learner\'s course.');
    }
}
