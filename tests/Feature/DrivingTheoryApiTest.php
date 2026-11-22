<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Driving\DrivingCourse;
use App\Models\Driving\DrivingEnrolment;
use App\Models\Driving\DrivingInstructor;
use App\Models\Driving\DrivingStudent;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class DrivingTheoryApiTest extends TestCase
{
    use RefreshesErpDatabase;

    protected User $admin;

    protected Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::query()->where('username', 'admin')->firstOrFail();
        $this->org = Organization::query()->whereKey($this->admin->organization_id)->firstOrFail();
        $modules = is_array($this->org->enabled_modules) ? $this->org->enabled_modules : [];
        $modules['driving'] = true;
        $this->org->update(['enabled_modules' => $modules]);
        $this->org->refresh();
        Sanctum::actingAs($this->admin);
    }

    protected function branch(string $code = 'BR1', string $name = 'Main Branch'): Branch
    {
        return Branch::query()->create([
            'organization_id' => $this->org->id,
            'branch_code' => $code.uniqid(),
            'branch_name' => $name,
            'branch_type' => 'retail',
            'is_active' => true,
        ]);
    }

    protected function instructor(?Branch $branch = null): DrivingInstructor
    {
        return DrivingInstructor::query()->create([
            'organization_id' => $this->org->id,
            'branch_id' => $branch?->id,
            'instructor_number' => 'INS-'.uniqid(),
            'full_name' => 'Instructor '.uniqid(),
            'phone' => '0700'.rand(100000, 999999),
            'status' => 'active',
        ]);
    }

    protected function student(?Branch $branch = null): DrivingStudent
    {
        return DrivingStudent::query()->create([
            'organization_id' => $this->org->id,
            'branch_id' => $branch?->id,
            'student_number' => 'DS-'.uniqid(),
            'full_name' => 'Learner '.uniqid(),
            'phone' => '0711'.rand(100000, 999999),
            'registered_on' => now()->toDateString(),
            'status' => 'active',
        ]);
    }

    protected function course(array $overrides = []): DrivingCourse
    {
        $this->postJson('/api/v1/driving-school/courses', [
            'code' => 'B'.uniqid(),
            'name' => 'Light vehicle '.uniqid(),
            'price' => 30000,
            'registration_fee' => 1000,
            'category' => 'Motor vehicle',
            'licence_category' => 'B',
            'currency' => 'KES',
            'duration_weeks' => 6,
            'theory_hours' => 20,
            'practical_hours' => 30,
            'attendance_requirement_percent' => 0,
            ...$overrides,
        ])->assertCreated();

        return DrivingCourse::query()
            ->where('organization_id', $this->org->id)
            ->latest('id')
            ->firstOrFail();
    }

    protected function curriculum(DrivingCourse $course, string $topicName = 'Road signs'): array
    {
        $module = $this->postJson("/api/v1/driving-school/theory/courses/{$course->id}/curriculum/modules", [
            'name' => 'Module one',
        ])->assertCreated()->json('data');
        $unit = $this->postJson("/api/v1/driving-school/theory/curriculum/modules/{$module['id']}/units", [
            'name' => 'Unit one',
        ])->assertCreated()->json('data');
        $topic = $this->postJson("/api/v1/driving-school/theory/curriculum/units/{$unit['id']}/topics", [
            'name' => $topicName,
            'duration_minutes' => 60,
            'theory_minutes' => 45,
        ])->assertCreated()->json('data');

        return compact('module', 'unit', 'topic');
    }

    protected function enrol(DrivingCourse $course, DrivingStudent $student): DrivingEnrolment
    {
        $this->postJson('/api/v1/driving-school/enrolments', [
            'student_id' => $student->id,
            'course_id' => $course->id,
        ])->assertCreated();

        return DrivingEnrolment::query()
            ->where('student_id', $student->id)
            ->where('course_id', $course->id)
            ->firstOrFail();
    }

    public function test_catalogue_returns_kpis_and_course_stats(): void
    {
        $branch = $this->branch();
        $course = $this->course(['branch_id' => $branch->id]);
        $student = $this->student($branch);
        $this->enrol($course, $student);
        $this->curriculum($course);

        $response = $this->getJson('/api/v1/driving-school/theory/catalogue')
            ->assertOk()
            ->json();

        $this->assertGreaterThanOrEqual(1, $response['kpis']['total_courses']);
        $row = collect($response['data'])->firstWhere('id', $course->id);
        $this->assertNotNull($row);
        $this->assertSame(1, $row['stats']['enrolled_students']);
        $this->assertSame(1, $row['stats']['syllabus_topics']);
        $this->assertContains('Motor vehicle', $response['categories']);
    }

    public function test_course_can_be_created_with_instructors_and_archived(): void
    {
        $instructor = $this->instructor();
        $course = $this->course(['instructor_ids' => [$instructor->id], 'curriculum_template' => 'NTSA curriculum']);

        $this->assertTrue($course->instructors()->whereKey($instructor->id)->exists());
        $this->assertTrue($course->curriculumTemplates()->where('name', 'NTSA curriculum')->exists());

        $this->postJson("/api/v1/driving-school/courses/{$course->id}/archive", ['archived' => true])
            ->assertOk();
        $this->assertNotNull($course->fresh()->archived_at);

        $this->getJson('/api/v1/driving-school/theory/catalogue?status=archived')
            ->assertOk()
            ->assertJsonFragment(['id' => $course->id]);
    }

    public function test_curriculum_crud_and_reorder(): void
    {
        $course = $this->course();
        $one = $this->curriculum($course, 'Topic A');
        $secondModule = $this->postJson("/api/v1/driving-school/theory/courses/{$course->id}/curriculum/modules", [
            'name' => 'Module two',
        ])->assertCreated()->json('data');

        $this->putJson("/api/v1/driving-school/theory/curriculum/topics/{$one['topic']['id']}", [
            'name' => 'Topic A revised',
            'practical_minutes' => 20,
        ])->assertOk()->assertJsonPath('data.name', 'Topic A revised');

        $this->postJson("/api/v1/driving-school/theory/courses/{$course->id}/curriculum/reorder", [
            'modules' => [
                ['id' => $secondModule['id'], 'units' => []],
                ['id' => $one['module']['id'], 'units' => [
                    ['id' => $one['unit']['id'], 'topics' => [['id' => $one['topic']['id']]]],
                ]],
            ],
        ])->assertOk();

        $curriculum = $this->getJson("/api/v1/driving-school/theory/courses/{$course->id}/curriculum")
            ->assertOk()
            ->json('data');
        $this->assertSame('Module two', $curriculum['modules'][0]['name']);

        $this->deleteJson("/api/v1/driving-school/theory/curriculum/modules/{$secondModule['id']}")
            ->assertOk();
        $this->assertDatabaseMissing('driving_curriculum_modules', ['id' => $secondModule['id']]);
    }

    public function test_topic_progress_drives_student_progress_and_completion(): void
    {
        $course = $this->course();
        $student = $this->student();
        $enrolment = $this->enrol($course, $student);
        $curriculum = $this->curriculum($course);

        $this->putJson("/api/v1/driving-school/theory/enrolments/{$enrolment->id}/topics/{$curriculum['topic']['id']}", [
            'status' => 'completed',
        ])->assertOk();

        $progress = $this->getJson("/api/v1/driving-school/theory/students/{$student->id}/progress")
            ->assertOk()
            ->json('data');
        $this->assertSame(100, $progress['enrolments'][0]['completion_percent']);

        $completion = $this->getJson("/api/v1/driving-school/theory/enrolments/{$enrolment->id}/completion")
            ->assertOk()
            ->json('data');
        $this->assertTrue($completion['eligible']);

        $this->postJson("/api/v1/driving-school/theory/enrolments/{$enrolment->id}/completion", [
            'status' => 'approved',
        ])->assertOk()->assertJsonPath('data.approval.status', 'approved');

        $this->assertDatabaseHas('driving_completion_approvals', [
            'enrolment_id' => $enrolment->id,
            'status' => 'approved',
        ]);
    }

    public function test_completion_approval_is_blocked_when_requirements_missing(): void
    {
        $course = $this->course(['attendance_requirement_percent' => 80]);
        $student = $this->student();
        $enrolment = $this->enrol($course, $student);

        $this->postJson("/api/v1/driving-school/theory/enrolments/{$enrolment->id}/completion", [
            'status' => 'approved',
        ])->assertStatus(422);

        $this->assertDatabaseMissing('driving_completion_approvals', [
            'enrolment_id' => $enrolment->id,
            'status' => 'approved',
        ]);
    }

    public function test_theory_sessions_prevent_conflicts_and_attendance_completes_topics(): void
    {
        $branch = $this->branch();
        $course = $this->course(['branch_id' => $branch->id]);
        $student = $this->student($branch);
        $enrolment = $this->enrol($course, $student);
        $curriculum = $this->curriculum($course);
        $instructor = $this->instructor($branch);

        $payload = [
            'course_id' => $course->id,
            'branch_id' => $branch->id,
            'topic_id' => $curriculum['topic']['id'],
            'instructor_id' => $instructor->id,
            'classroom' => 'Room 1',
            'starts_at' => now()->addDay()->setTime(9, 0)->toDateTimeString(),
            'ends_at' => now()->addDay()->setTime(11, 0)->toDateTimeString(),
            'student_ids' => [$student->id],
        ];

        $sessionId = $this->postJson('/api/v1/driving-school/theory/sessions', $payload)
            ->assertCreated()
            ->json('data.id');

        $this->postJson('/api/v1/driving-school/theory/sessions', [
            ...$payload,
            'classroom' => 'Room 2',
            'starts_at' => now()->addDay()->setTime(10, 0)->toDateTimeString(),
            'ends_at' => now()->addDay()->setTime(12, 0)->toDateTimeString(),
        ])->assertStatus(422);

        $this->postJson("/api/v1/driving-school/theory/sessions/{$sessionId}/attendance", [
            'records' => [['student_id' => $student->id, 'status' => 'present']],
        ])->assertOk()->assertJsonPath('data.attendance_summary.present', 1);

        $this->patchJson("/api/v1/driving-school/theory/sessions/{$sessionId}/status", ['status' => 'completed'])
            ->assertOk();

        $this->assertDatabaseHas('driving_topic_progress', [
            'enrolment_id' => $enrolment->id,
            'topic_id' => $curriculum['topic']['id'],
            'status' => 'completed',
        ]);
    }

    public function test_assessment_attempt_is_auto_marked_and_attempt_limit_applies(): void
    {
        $course = $this->course();
        $student = $this->student();
        $enrolment = $this->enrol($course, $student);
        $curriculum = $this->curriculum($course);

        $questionId = $this->postJson('/api/v1/driving-school/theory/questions', [
            'course_id' => $course->id,
            'topic_id' => $curriculum['topic']['id'],
            'question' => 'A red traffic light means stop.',
            'type' => 'true_false',
            'options' => ['True', 'False'],
            'correct_answer' => ['True'],
            'marks' => 10,
        ])->assertCreated()->json('data.id');

        $assessmentId = $this->postJson('/api/v1/driving-school/theory/assessments', [
            'course_id' => $course->id,
            'name' => 'Mock theory',
            'type' => 'mock',
            'pass_mark' => 50,
            'attempt_limit' => 1,
            'question_ids' => [$questionId],
        ])->assertCreated()->json('data.id');

        $this->getJson("/api/v1/driving-school/theory/assessments/{$assessmentId}")
            ->assertOk()
            ->assertJsonPath('data.name', 'Mock theory')
            ->assertJsonCount(1, 'data.questions')
            ->assertJsonPath('data.questions.0.id', $questionId);

        $this->postJson("/api/v1/driving-school/theory/assessments/{$assessmentId}/attempts", [
            'student_id' => $student->id,
            'enrolment_id' => $enrolment->id,
            'answers' => [['question_id' => $questionId, 'answer' => ['True']]],
        ])->assertCreated()
            ->assertJsonPath('data.passed', true)
            ->assertJsonPath('data.percentage', '100.00');

        $this->postJson("/api/v1/driving-school/theory/assessments/{$assessmentId}/attempts", [
            'student_id' => $student->id,
            'enrolment_id' => $enrolment->id,
            'answers' => [['question_id' => $questionId, 'answer' => ['False']]],
        ])->assertStatus(422);

        $results = $this->getJson("/api/v1/driving-school/theory/assessments/{$assessmentId}/results")
            ->assertOk()
            ->json();
        $this->assertSame(1, $results['summary']['attempts']);
        $this->assertSame(1, $results['summary']['passed']);

        $this->getJson('/api/v1/driving-school/theory/assessments')
            ->assertOk()
            ->assertJsonPath('data.0.attempts_count', 1)
            ->assertJsonPath('data.0.passed_attempts_count', 1);

        $this->getJson('/api/v1/driving-school/theory/attempts')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.student_id', $student->id)
            ->assertJsonPath('data.0.assessment.name', 'Mock theory');
    }

    public function test_materials_upload_archive_and_report_export(): void
    {
        Storage::fake('public');
        $course = $this->course();

        $material = $this->post('/api/v1/driving-school/theory/materials', [
            'course_id' => $course->id,
            'kind' => 'pdf',
            'title' => 'Highway code',
            'file' => UploadedFile::fake()->create('highway.pdf', 120, 'application/pdf'),
        ])->assertCreated()->json('data');

        $this->assertNotNull($material['file_path']);
        Storage::disk('public')->assertExists($material['file_path']);

        $this->patchJson("/api/v1/driving-school/theory/materials/{$material['id']}/archive", ['archived' => true])
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        $this->get('/api/v1/driving-school/theory/reports?report=course_performance&format=csv')
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');
    }

    public function test_branch_staff_cannot_open_course_from_another_branch(): void
    {
        $ownBranch = $this->branch('OWN', 'Own branch');
        $otherBranch = $this->branch('OTH', 'Other branch');
        $course = $this->course(['branch_id' => $otherBranch->id]);

        $role = Role::query()->create([
            'role_name' => 'Theory viewer '.uniqid(),
            'scope' => 'branch',
            'organization_id' => $this->org->id,
            'is_active' => true,
        ]);
        foreach (Permission::query()->whereIn('permission_code', ['driving.courses.view'])->pluck('id') as $permissionId) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $role->id, 'permission_id' => $permissionId]);
        }
        Cache::forget('role_permission_ids:'.$role->id);
        $staff = User::query()->create([
            'organization_id' => $this->org->id,
            'branch_id' => $ownBranch->id,
            'role_id' => $role->id,
            'username' => 'theory_'.uniqid(),
            'password' => Hash::make('password'),
            'full_name' => 'Theory staff',
            'is_admin' => false,
            'is_super_admin' => false,
            'access_scope' => 'branch',
            'is_active' => true,
        ]);
        Sanctum::actingAs($staff);

        $this->getJson("/api/v1/driving-school/theory/courses/{$course->id}")->assertForbidden();
        $this->getJson("/api/v1/driving-school/theory/catalogue")
            ->assertOk()
            ->assertJsonMissing(['id' => $course->id]);
    }
}
