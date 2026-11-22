<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Driving\DrivingAttendanceLog;
use App\Models\Driving\DrivingEnrolment;
use App\Models\Driving\DrivingInvoice;
use App\Models\Driving\DrivingLesson;
use App\Models\Driving\DrivingNotification;
use App\Models\Driving\DrivingPayment;
use App\Models\Driving\DrivingRefund;
use App\Models\Driving\DrivingStaff;
use App\Models\Driving\DrivingStudent;
use App\Models\Driving\DrivingStudentDocument;
use App\Models\Employee;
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

class DrivingSchoolApiTest extends TestCase
{
    use RefreshesErpDatabase;

    protected function enableDriving(): array
    {
        $admin = User::query()->where('username', 'admin')->firstOrFail();
        $org = Organization::query()->whereKey($admin->organization_id)->firstOrFail();
        $modules = is_array($org->enabled_modules) ? $org->enabled_modules : [];
        $modules['driving'] = true;
        $org->update(['enabled_modules' => $modules]);

        return [$admin, $org->fresh()];
    }

    protected function branch(Organization $org, string $code, string $name): Branch
    {
        return Branch::query()->create([
            'organization_id' => $org->id,
            'branch_code' => $code,
            'branch_name' => $name,
            'branch_type' => 'retail',
            'is_active' => true,
        ]);
    }

    protected function branchUser(Organization $org, int $branchId, array $permissions = [
        'driving.students.view',
        'driving.students.create',
        'driving.fees.view',
        'driving.fees.create',
        'driving.branches.view',
    ]): User {
        $role = Role::query()->create([
            'role_name' => 'Driving role '.uniqid(),
            'scope' => 'branch',
            'organization_id' => $org->id,
            'is_active' => true,
        ]);
        $roleId = (int) $role->id;
        $permissionIds = Permission::query()
            ->whereIn('permission_code', $permissions)
            ->pluck('id')
            ->all();

        foreach ($permissionIds as $permissionId) {
            DB::table('role_permissions')->insertOrIgnore([
                'role_id' => $roleId,
                'permission_id' => $permissionId,
            ]);
        }

        Cache::forget('role_permission_ids:'.$roleId);

        return User::query()->create([
            'organization_id' => $org->id,
            'branch_id' => $branchId,
            'role_id' => $roleId,
            'username' => 'driving_'.uniqid(),
            'password' => Hash::make('password'),
            'full_name' => 'Driving Staff',
            'is_admin' => false,
            'is_super_admin' => false,
            'access_scope' => 'branch',
            'is_active' => true,
        ]);
    }

    protected function student(Organization $org, ?int $branchId, string $phone = '0711000001'): DrivingStudent
    {
        return DrivingStudent::query()->create([
            'organization_id' => $org->id,
            'branch_id' => $branchId,
            'student_number' => 'DS-'.uniqid(),
            'full_name' => 'Student '.$phone,
            'phone' => $phone,
            'registered_on' => now()->toDateString(),
            'status' => 'active',
        ]);
    }

    protected function course(Organization $org, string $code = 'B1', float $price = 1000): array
    {
        $this->postJson('/api/v1/driving-school/courses', [
            'code' => $code,
            'name' => 'Course '.$code,
            'price' => $price,
            'registration_fee' => 200,
            'practical_lessons' => 10,
            'theory_lessons' => 5,
        ])->assertCreated();

        return \App\Models\Driving\DrivingCourse::query()->where('organization_id', $org->id)->where('code', $code)->firstOrFail()->toArray();
    }

    public function test_driving_module_must_be_enabled_for_the_organisation(): void
    {
        $admin = User::query()->where('username', 'admin')->firstOrFail();
        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/driving-school/students')->assertForbidden();
        $this->getJson('/api/v1/driving-school/settings')->assertForbidden();
    }

    public function test_branch_limited_user_cannot_read_or_write_another_branch_student(): void
    {
        [$admin, $org] = $this->enableDriving();
        $other = $this->branch($org, 'BR2', 'Branch Two');
        $outsideStudent = $this->student($org, $other->id, '0722000001');

        $staff = $this->branchUser($org, (int) $admin->branch_id);
        Sanctum::actingAs($staff);

        $rows = collect($this->getJson('/api/v1/driving-school/students')->assertOk()->json('data'));
        $this->assertFalse($rows->contains(fn ($row) => (int) $row['id'] === (int) $outsideStudent->id));

        $this->getJson('/api/v1/driving-school/students/'.$outsideStudent->id)->assertForbidden();

        $this->postJson('/api/v1/driving-school/students', [
            'full_name' => 'Sneaky Student',
            'phone' => '0733000001',
            'branch_id' => $other->id,
        ])->assertCreated(); // forced back to the staff branch by branchIdForWrite

        $this->assertDatabaseHas('driving_students', [
            'phone' => '0733000001',
            'branch_id' => $admin->branch_id,
        ]);
    }

    public function test_non_admin_cannot_manage_master_data_or_settings(): void
    {
        [$admin, $org] = $this->enableDriving();
        $staff = $this->branchUser($org, (int) $admin->branch_id);
        Sanctum::actingAs($staff);

        $this->postJson('/api/v1/driving-school/courses', [
            'code' => 'X1',
            'name' => 'Blocked Course',
            'price' => 100,
        ])->assertForbidden();

        $this->postJson('/api/v1/driving-school/vehicles', [
            'registration_number' => 'KDA 000X',
        ])->assertForbidden();

        $this->postJson('/api/v1/driving-school/instructors', [
            'full_name' => 'Blocked Instructor',
        ])->assertForbidden();

        $this->putJson('/api/v1/driving-school/settings', [
            'reminder_hours' => 12,
        ])->assertForbidden();
    }

    public function test_duplicate_keys_and_input_bounds_are_rejected(): void
    {
        [$admin, $org] = $this->enableDriving();
        Sanctum::actingAs($admin);

        $this->course($org, 'DUP');
        $this->postJson('/api/v1/driving-school/courses', [
            'code' => 'DUP',
            'name' => 'Duplicate',
            'price' => 100,
        ])->assertStatus(422)->assertJsonValidationErrors('code');

        $this->postJson('/api/v1/driving-school/students', [
            'full_name' => 'Phone One',
            'phone' => '0755000001',
        ])->assertCreated();
        $this->postJson('/api/v1/driving-school/students', [
            'full_name' => 'Phone Two',
            'phone' => '0755000001',
        ])->assertStatus(422)->assertJsonValidationErrors('phone');

        $this->getJson('/api/v1/driving-school/lessons?from=not-a-date')->assertStatus(422);
        $this->getJson('/api/v1/driving-school/reports?report=profit')->assertStatus(422);
    }

    public function test_assessments_validate_score_enrolment_ownership_and_feature_gate(): void
    {
        [$admin, $org] = $this->enableDriving();
        Sanctum::actingAs($admin);

        $course = $this->course($org, 'AS1');
        $first = $this->postJson('/api/v1/driving-school/students', [
            'full_name' => 'Assessed One',
            'phone' => '0766000001',
            'course_id' => $course['id'],
        ])->assertCreated()->json('data');
        $second = $this->postJson('/api/v1/driving-school/students', [
            'full_name' => 'Assessed Two',
            'phone' => '0766000002',
            'course_id' => $course['id'],
        ])->assertCreated()->json('data');

        $secondEnrolment = DrivingEnrolment::query()->where('student_id', $second['id'])->firstOrFail();

        $this->postJson('/api/v1/driving-school/assessments', [
            'student_id' => $first['id'],
            'kind' => 'theory',
            'title' => 'Too high',
            'score' => 120,
            'max_score' => 100,
            'assessed_on' => now()->toDateString(),
        ])->assertStatus(422)->assertJsonValidationErrors('score');

        $this->postJson('/api/v1/driving-school/assessments', [
            'student_id' => $first['id'],
            'enrolment_id' => $secondEnrolment->id,
            'kind' => 'theory',
            'title' => 'Wrong owner',
            'score' => 60,
            'max_score' => 100,
            'assessed_on' => now()->toDateString(),
        ])->assertStatus(422)->assertJsonValidationErrors('enrolment_id');

        $this->postJson('/api/v1/driving-school/assessments', [
            'student_id' => $first['id'],
            'kind' => 'theory',
            'title' => 'Valid',
            'score' => 60,
            'max_score' => 100,
            'assessed_on' => now()->toDateString(),
        ])->assertCreated();

        $settings = $org->fresh()->module_settings;
        $settings['driving']['features'] = ['assessments' => false];
        $org->update(['module_settings' => $settings]);

        $this->getJson('/api/v1/driving-school/assessments')->assertForbidden();
    }

    public function test_fees_money_path_is_branch_scoped_and_recomputes_outstanding(): void
    {
        [$admin, $org] = $this->enableDriving();
        $hq = (int) $admin->branch_id;
        $other = $this->branch($org, 'BR3', 'Branch Three');
        Sanctum::actingAs($admin);

        $course = $this->course($org, 'FEE', 1000);
        $student = $this->postJson('/api/v1/driving-school/students', [
            'full_name' => 'Fee Student',
            'phone' => '0777000001',
            'course_id' => $course['id'],
        ])->assertCreated()->json('data');

        $invoices = collect($this->getJson('/api/v1/driving-school/invoices?student_id='.$student['id'])->assertOk()->json('data'));
        $this->assertCount(2, $invoices);
        $courseInvoice = $invoices->firstWhere('kind', 'course');
        $this->assertSame('1000.00', $courseInvoice['amount']);

        $payment = $this->postJson('/api/v1/driving-school/payments', [
            'invoice_id' => $courseInvoice['id'],
            'amount' => 400,
            'method' => 'cash',
            'reference' => 'RCPT-1',
        ])->assertCreated()->json('data');
        $this->assertEquals(600, $payment['outstanding']);

        $this->postJson('/api/v1/driving-school/payments', [
            'invoice_id' => $courseInvoice['id'],
            'amount' => 700,
            'method' => 'cash',
        ])->assertStatus(422)->assertJsonValidationErrors('amount');

        $branchStaff = $this->branchUser($org, (int) $other->id);
        Sanctum::actingAs($branchStaff);
        $this->postJson('/api/v1/driving-school/payments', [
            'invoice_id' => $courseInvoice['id'],
            'amount' => 100,
            'method' => 'cash',
        ])->assertForbidden();

        $hqStaff = $this->branchUser($org, $hq);
        Sanctum::actingAs($hqStaff);
        $this->postJson('/api/v1/driving-school/payments/'.$payment['id'].'/refunds', [
            'amount' => 100,
            'reason' => 'not authorised',
        ])->assertStatus(422)->assertJsonValidationErrors('amount');

        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/driving-school/payments/'.$payment['id'].'/refunds', [
            'amount' => 100,
            'reason' => 'Goodwill',
        ])->assertCreated();

        $invoice = DrivingInvoice::query()->findOrFail($courseInvoice['id']);
        $this->assertEquals(700, app(\App\Services\Driving\DrivingSchoolService::class)->invoiceOutstanding($invoice->fresh()));

        $this->postJson('/api/v1/driving-school/payments', [
            'invoice_id' => $invoice->id,
            'amount' => 700,
            'method' => 'mpesa',
        ])->assertCreated();
        $this->assertSame('paid', $invoice->fresh()->status);
    }

    public function test_lesson_progress_reschedule_conflicts_and_theory_gate(): void
    {
        [$admin, $org] = $this->enableDriving();
        Sanctum::actingAs($admin);

        $course = $this->course($org, 'LES');
        $student = $this->postJson('/api/v1/driving-school/students', [
            'full_name' => 'Lesson Student',
            'phone' => '0788000001',
            'course_id' => $course['id'],
        ])->assertCreated()->json('data');
        $enrolment = DrivingEnrolment::query()->where('student_id', $student['id'])->firstOrFail();

        $instructor = $this->postJson('/api/v1/driving-school/instructors', [
            'full_name' => 'Coach One',
        ])->assertCreated()->json('data');
        $vehicle = $this->postJson('/api/v1/driving-school/vehicles', [
            'registration_number' => 'KDA 111A',
        ])->assertCreated()->json('data');

        $day = now()->addDay()->setTime(9, 0);
        $first = $this->postJson('/api/v1/driving-school/lessons', [
            'student_id' => $student['id'],
            'instructor_id' => $instructor['id'],
            'vehicle_id' => $vehicle['id'],
            'lesson_type' => 'practical',
            'starts_at' => $day->toDateTimeString(),
            'duration_minutes' => 60,
        ])->assertCreated()->json('data');

        $this->assertEquals($enrolment->id, $first['enrolment_id']);

        $this->putJson('/api/v1/driving-school/lessons/'.$first['id'], ['status' => 'completed'])->assertOk();
        $this->assertSame(1, $enrolment->fresh()->lessons_completed);

        $second = $this->postJson('/api/v1/driving-school/lessons', [
            'student_id' => $student['id'],
            'instructor_id' => $instructor['id'],
            'vehicle_id' => $vehicle['id'],
            'lesson_type' => 'practical',
            'starts_at' => $day->copy()->setTime(10, 30)->toDateTimeString(),
            'duration_minutes' => 60,
        ])->assertCreated()->json('data');

        $this->putJson('/api/v1/driving-school/lessons/'.$second['id'], ['status' => 'completed'])->assertOk();
        $this->assertSame(2, $enrolment->fresh()->lessons_completed);
        $this->putJson('/api/v1/driving-school/lessons/'.$second['id'], ['status' => 'completed'])->assertOk();
        $this->assertSame(2, $enrolment->fresh()->lessons_completed);

        $this->putJson('/api/v1/driving-school/lessons/'.$second['id'], [
            'starts_at' => $day->copy()->setTime(9, 30)->toDateTimeString(),
            'duration_minutes' => 60,
        ])->assertStatus(422)->assertJsonValidationErrors('starts_at');

        $moved = $this->putJson('/api/v1/driving-school/lessons/'.$second['id'], [
            'starts_at' => $day->copy()->setTime(13, 0)->toDateTimeString(),
            'duration_minutes' => 90,
            'notes' => 'Moved later',
        ])->assertOk()->json('data');
        $this->assertSame('13:00:00', DrivingLesson::query()->findOrFail($moved['id'])->starts_at->format('H:i:s'));

        $this->putJson('/api/v1/driving-school/lessons/'.$second['id'], ['status' => 'cancelled'])->assertOk();
        $this->assertSame(1, $enrolment->fresh()->lessons_completed);

        $this->postJson('/api/v1/driving-school/lessons', [
            'student_id' => $student['id'],
            'instructor_id' => $instructor['id'],
            'lesson_type' => 'practical',
            'starts_at' => $day->copy()->setTime(15, 0)->toDateTimeString(),
        ])->assertStatus(422)->assertJsonValidationErrors('vehicle_id');

        $settings = $org->fresh()->module_settings;
        $settings['driving']['features'] = ['theory' => false];
        $org->update(['module_settings' => $settings]);
        $this->postJson('/api/v1/driving-school/lessons', [
            'student_id' => $student['id'],
            'instructor_id' => $instructor['id'],
            'lesson_type' => 'theory',
            'starts_at' => $day->copy()->setTime(17, 0)->toDateTimeString(),
        ])->assertForbidden();
    }

    public function test_vehicle_compliance_services_and_feature_gate(): void
    {
        [$admin, $org] = $this->enableDriving();
        Sanctum::actingAs($admin);

        $vehicle = $this->postJson('/api/v1/driving-school/vehicles', [
            'registration_number' => 'KDB 222B',
            'insurance_expires_on' => now()->subDay()->toDateString(),
            'inspection_expires_on' => now()->addMonths(3)->toDateString(),
        ])->assertCreated()->json('data');

        $rows = collect($this->getJson('/api/v1/driving-school/vehicles')->assertOk()->json('data'));
        $row = $rows->firstWhere('id', $vehicle['id']);
        $this->assertSame('overdue', $row['compliance']['state']);
        $this->assertTrue($row['compliance']['insurance_due']);
        $this->assertFalse($row['compliance']['inspection_due']);

        $this->postJson('/api/v1/driving-school/vehicles/'.$vehicle['id'].'/services', [
            'serviced_on' => now()->toDateString(),
            'odometer' => 42000,
            'cost' => 3500,
        ])->assertCreated();

        $services = $this->getJson('/api/v1/driving-school/vehicles/'.$vehicle['id'].'/services')->assertOk()->json('data');
        $this->assertCount(1, $services);

        $staff = $this->branchUser($org, (int) $admin->branch_id);
        Sanctum::actingAs($staff);
        $this->postJson('/api/v1/driving-school/vehicles/'.$vehicle['id'].'/services', [
            'serviced_on' => now()->toDateString(),
        ])->assertForbidden();

        $settings = $org->fresh()->module_settings;
        $settings['driving']['features'] = ['vehicles' => false];
        $org->update(['module_settings' => $settings]);
        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/driving-school/vehicles')->assertForbidden();
    }

    public function test_reminder_command_queues_once_per_lesson(): void
    {
        [$admin, $org] = $this->enableDriving();
        Sanctum::actingAs($admin);

        $settings = $org->module_settings;
        $settings['driving'] = array_replace($settings['driving'] ?? [], [
            'reminder_hours' => 48,
            'sms_enabled' => true,
        ]);
        $org->update(['module_settings' => $settings]);

        $student = $this->student($org, (int) $admin->branch_id);
        $instructor = $this->postJson('/api/v1/driving-school/instructors', [
            'full_name' => 'Reminder Coach',
        ])->assertCreated()->json('data');

        $lesson = DrivingLesson::query()->create([
            'organization_id' => $org->id,
            'branch_id' => $admin->branch_id,
            'student_id' => $student->id,
            'instructor_id' => $instructor['id'],
            'lesson_type' => 'theory',
            'starts_at' => now()->addHours(2),
            'ends_at' => now()->addHours(3),
            'status' => 'scheduled',
        ]);

        $this->artisan('erp:send-driving-reminders')->assertExitCode(0);
        $this->artisan('erp:send-driving-reminders')->assertExitCode(0);

        $this->assertSame(1, DrivingNotification::query()
            ->where('organization_id', $org->id)
            ->where('template', 'lesson_reminder')
            ->where('subject_type', 'lesson')
            ->where('subject_id', $lesson->id)
            ->count());
    }

    public function test_student_reminders_only_include_actions_due_today_or_overdue(): void
    {
        [$admin, $org] = $this->enableDriving();
        Sanctum::actingAs($admin);

        $lessonStudent = $this->student($org, (int) $admin->branch_id, '0712345001');
        $overdueStudent = $this->student($org, (int) $admin->branch_id, '0712345002');
        $quietStudent = $this->student($org, (int) $admin->branch_id, '0712345003');

        $instructor = $this->postJson('/api/v1/driving-school/instructors', [
            'full_name' => 'Reminder Instructor',
        ])->assertCreated()->json('data');

        DrivingLesson::query()->create([
            'organization_id' => $org->id,
            'branch_id' => $admin->branch_id,
            'student_id' => $lessonStudent->id,
            'instructor_id' => $instructor['id'],
            'lesson_type' => 'practical',
            'starts_at' => now()->startOfDay()->addHours(10),
            'ends_at' => now()->startOfDay()->addHours(11),
            'status' => 'scheduled',
        ]);

        DrivingInvoice::query()->create([
            'organization_id' => $org->id,
            'branch_id' => $admin->branch_id,
            'student_id' => $overdueStudent->id,
            'invoice_number' => 'INV-REM-'.uniqid(),
            'kind' => 'course',
            'amount' => 1500,
            'status' => 'open',
            'issued_on' => now()->subDays(20)->toDateString(),
        ]);

        $rows = collect($this->getJson('/api/v1/driving-school/students/reminders')->assertOk()->json('data'));

        $lessonRow = $rows->firstWhere('id', $lessonStudent->id);
        $this->assertNotNull($lessonRow);
        $this->assertContains('lesson_today', $lessonRow['reasons']);

        $overdueRow = $rows->firstWhere('id', $overdueStudent->id);
        $this->assertNotNull($overdueRow);
        $this->assertContains('overdue_payment', $overdueRow['reasons']);
        $this->assertEquals(1500, $overdueRow['detail']['overdue_outstanding']);
        $this->assertNull($rows->firstWhere('id', $quietStudent->id), 'Students without a due action are not listed.');

        $other = $this->branch($org, 'BRR', 'Branch Reminders');
        $staff = $this->branchUser($org, (int) $other->id);
        Sanctum::actingAs($staff);
        $this->assertCount(0, $this->getJson('/api/v1/driving-school/students/reminders')->assertOk()->json('data'));
    }

    public function test_org_wide_admin_gets_branch_picker_and_can_filter_records(): void
    {
        [$admin, $org] = $this->enableDriving();
        $other = $this->branch($org, 'BR5', 'Branch Five');
        Sanctum::actingAs($admin);

        $branches = collect($this->getJson('/api/v1/driving-school/branches')->assertOk()->json('data'));
        $this->assertTrue($branches->contains(fn ($row) => (int) $row['id'] === (int) $other->id));
        $this->assertTrue($branches->contains(fn ($row) => (int) $row['id'] === (int) $admin->branch_id));

        $course = $this->course($org, 'MB2');
        $this->assertNull($course['branch_id'], 'A course saved without a branch is shared by every branch.');

        $this->postJson('/api/v1/driving-school/students', [
            'full_name' => 'Other Branch Student',
            'phone' => '0792220001',
            'course_id' => $course['id'],
            'branch_id' => $other->id,
        ])->assertCreated();
        $this->student($org, (int) $admin->branch_id, '0792220002');

        $filtered = collect($this->getJson('/api/v1/driving-school/students?branch_id='.$other->id)->assertOk()->json('data'));
        $this->assertCount(1, $filtered);
        $this->assertSame((int) $other->id, (int) $filtered->first()['branch_id']);

        $this->postJson('/api/v1/driving-school/students', [
            'full_name' => 'Stray Branch Student',
            'phone' => '0792220003',
            'branch_id' => 999999,
        ])->assertForbidden();

        $staff = $this->branchUser($org, (int) $admin->branch_id);
        Sanctum::actingAs($staff);

        $ownBranches = collect($this->getJson('/api/v1/driving-school/branches')->assertOk()->json('data'));
        $this->assertCount(1, $ownBranches);
        $this->assertSame((int) $admin->branch_id, (int) $ownBranches->first()['id']);

        $forced = collect($this->getJson('/api/v1/driving-school/students?branch_id='.$other->id)->assertOk()->json('data'));
        $this->assertCount(1, $forced);
        $this->assertSame((int) $admin->branch_id, (int) $forced->first()['branch_id']);
    }

    public function test_branch_performance_lists_all_branches_for_org_wide_users_and_one_for_branch_staff(): void
    {
        [$admin, $org] = $this->enableDriving();
        $other = $this->branch($org, 'BPF', 'Performance Branch');
        $manager = Employee::query()->create([
            'organization_id' => $org->id,
            'branch_id' => $other->id,
            'employee_code' => 'EMP-BPF-1',
            'first_name' => 'Perf',
            'last_name' => 'Manager',
            'full_name' => 'Perf Manager',
            'employment_status' => 'active',
            'employment_type' => 'permanent',
            'is_active' => true,
        ]);
        $other->update(['manager_employee_id' => $manager->id]);
        $this->student($org, (int) $other->id, '0794440001');
        $this->student($org, (int) $other->id, '0794440002');

        Sanctum::actingAs($admin);

        $payload = $this->getJson('/api/v1/driving-school/branches/performance')->assertOk()->json('data');
        $rows = collect($payload['branches']);
        $row = $rows->firstWhere('id', (int) $other->id);

        $this->assertNotNull($row);
        $this->assertSame('Performance Branch', $row['name']);
        $this->assertSame('Perf Manager', $row['manager_name']);
        $this->assertSame(2, $row['active_students']);
        $this->assertSame(0.0, (float) $row['collected']);
        $this->assertGreaterThanOrEqual(2, $payload['totals']['active_students']);
        $this->assertSame(count($rows), $payload['totals']['branches']);

        $drivingManager = DrivingStaff::query()->create([
            'organization_id' => $org->id,
            'branch_id' => $other->id,
            'staff_number' => 'DRV-'.uniqid(),
            'full_name' => 'Driving Manager',
            'employment_status' => 'active',
            'is_active' => true,
        ]);
        $this->putJson('/api/v1/driving-school/branches/'.$other->id, [
            'manager_staff_id' => $drivingManager->id,
        ])->assertOk();
        $this->assertSame('Driving Manager', $other->fresh()->settings['manager_name'] ?? null);

        $withManager = collect($this->getJson('/api/v1/driving-school/branches/performance')->assertOk()->json('data.branches'))
            ->firstWhere('id', (int) $other->id);
        $this->assertSame('Driving Manager', $withManager['manager_name']);

        $staff = $this->branchUser($org, (int) $admin->branch_id, [
            'driving.branches.view',
            'driving.branches.edit',
            'driving.branches.create',
        ]);
        Sanctum::actingAs($staff);

        $ownRows = collect($this->getJson('/api/v1/driving-school/branches/performance')->assertOk()->json('data.branches'));
        $this->assertCount(1, $ownRows);
        $this->assertSame((int) $admin->branch_id, (int) $ownRows->first()['id']);

        $this->putJson('/api/v1/driving-school/branches/'.$other->id, ['branch_name' => 'Not allowed'])
            ->assertForbidden();
        $this->postJson('/api/v1/driving-school/branches', ['branch_name' => 'Another branch'])
            ->assertForbidden();
        $this->putJson('/api/v1/driving-school/branches/'.$admin->branch_id, ['branch_name' => 'Renamed HQ'])
            ->assertOk()
            ->assertJsonPath('branch_name', 'Renamed HQ');

        $outsider = $this->branchUser($org, (int) $admin->branch_id, ['driving.students.view']);
        Sanctum::actingAs($outsider);
        $this->getJson('/api/v1/driving-school/branches/performance')->assertForbidden();
    }

    public function test_cross_branch_instructor_is_refused_for_lessons_and_assessments(): void
    {
        [$admin, $org] = $this->enableDriving();
        $other = $this->branch($org, 'BR4', 'Branch Four');
        Sanctum::actingAs($admin);

        $course = $this->course($org, 'XB1');
        $hqInstructor = $this->postJson('/api/v1/driving-school/instructors', [
            'full_name' => 'HQ Coach',
        ])->assertCreated()->json('data');
        $otherInstructor = $this->postJson('/api/v1/driving-school/instructors', [
            'full_name' => 'Other Coach',
            'branch_id' => $other->id,
        ])->assertCreated()->json('data');
        $student = $this->postJson('/api/v1/driving-school/students', [
            'full_name' => 'Branch Four Student',
            'phone' => '0791110001',
            'course_id' => $course['id'],
            'branch_id' => $other->id,
        ])->assertCreated()->json('data');

        $this->postJson('/api/v1/driving-school/lessons', [
            'student_id' => $student['id'],
            'instructor_id' => $hqInstructor['id'],
            'lesson_type' => 'theory',
            'starts_at' => now()->addDay()->setTime(9, 0)->toDateTimeString(),
        ])->assertStatus(422)->assertJsonValidationErrors('instructor_id');

        $this->postJson('/api/v1/driving-school/assessments', [
            'student_id' => $student['id'],
            'instructor_id' => $hqInstructor['id'],
            'kind' => 'practical',
            'title' => 'Cross branch check',
            'score' => 60,
            'max_score' => 100,
            'assessed_on' => now()->toDateString(),
        ])->assertStatus(422)->assertJsonValidationErrors('instructor_id');

        $lesson = $this->postJson('/api/v1/driving-school/lessons', [
            'student_id' => $student['id'],
            'instructor_id' => $otherInstructor['id'],
            'lesson_type' => 'theory',
            'starts_at' => now()->addDay()->setTime(10, 0)->toDateTimeString(),
        ])->assertCreated()->json('data');
        $this->assertSame((int) $other->id, (int) $lesson['branch_id']);
    }

    public function test_payments_refunds_and_reminders_inherit_the_branch(): void
    {
        [$admin, $org] = $this->enableDriving();
        $other = $this->branch($org, 'BR6', 'Branch Six');
        Sanctum::actingAs($admin);

        $settings = $org->module_settings;
        $settings['driving'] = array_replace($settings['driving'] ?? [], [
            'reminder_hours' => 48,
            'sms_enabled' => true,
        ]);
        $org->update(['module_settings' => $settings]);
        $org = $org->fresh();

        $course = $this->course($org, 'AT1', 500);
        $student = $this->postJson('/api/v1/driving-school/students', [
            'full_name' => 'Branch Six Student',
            'phone' => '0793330001',
            'course_id' => $course['id'],
            'branch_id' => $other->id,
        ])->assertCreated()->json('data');

        $invoices = collect($this->getJson('/api/v1/driving-school/invoices?student_id='.$student['id'])->assertOk()->json('data'));
        $courseInvoice = $invoices->firstWhere('kind', 'course');
        $this->assertNotNull($courseInvoice);
        $this->assertSame((int) $other->id, (int) $courseInvoice['branch_id']);

        $payment = $this->postJson('/api/v1/driving-school/payments', [
            'invoice_id' => $courseInvoice['id'],
            'amount' => 200,
            'method' => 'cash',
        ])->assertCreated()->json('data');
        $this->assertSame((int) $other->id, (int) DrivingPayment::query()->findOrFail($payment['id'])->branch_id);

        $this->postJson('/api/v1/driving-school/payments/'.$payment['id'].'/refunds', [
            'amount' => 50,
            'reason' => 'Branch adjustment',
        ])->assertCreated();
        $this->assertSame((int) $other->id, (int) DrivingRefund::query()->latest('id')->firstOrFail()->branch_id);

        $instructor = $this->postJson('/api/v1/driving-school/instructors', [
            'full_name' => 'Branch Six Coach',
            'branch_id' => $other->id,
        ])->assertCreated()->json('data');
        $lesson = DrivingLesson::query()->create([
            'organization_id' => $org->id,
            'branch_id' => $other->id,
            'student_id' => $student['id'],
            'instructor_id' => $instructor['id'],
            'lesson_type' => 'theory',
            'starts_at' => now()->addHours(2),
            'ends_at' => now()->addHours(3),
            'status' => 'scheduled',
        ]);

        $this->artisan('erp:send-driving-reminders')->assertExitCode(0);
        $notice = DrivingNotification::query()
            ->where('organization_id', $org->id)
            ->where('subject_type', 'lesson')
            ->where('subject_id', $lesson->id)
            ->firstOrFail();
        $this->assertSame((int) $other->id, (int) $notice->branch_id);

        $dash = $this->getJson('/api/v1/driving-school/dashboard')->assertOk()->json('data');
        $branchRow = collect($dash['by_branch'] ?? [])->firstWhere('id', $other->id);
        $this->assertNotNull($branchRow);
        $this->assertSame(1, (int) $branchRow['active_students']);
        $this->assertEquals(150, (float) $branchRow['revenue_collected_today']);
    }

    public function test_staff_salaries_and_branch_scoping(): void
    {
        [$admin, $org] = $this->enableDriving();
        $other = $this->branch($org, 'BR2', 'Branch Two');
        $hrBranch = $this->branch($org, 'BRHR', 'HR Branch');
        Sanctum::actingAs($admin);

        $staff = $this->postJson('/api/v1/driving-school/staff', [
            'full_name' => 'Jane Instructor',
            'phone' => '0712000001',
            'job_title' => 'Instructor',
            'employment_type' => 'permanent',
            'hire_date' => now()->startOfMonth()->toDateString(),
            'base_salary' => 30000,
            'monthly_allowance' => 5000,
            'branch_id' => $hrBranch->id,
        ])->assertCreated()->json('data');
        $this->assertMatchesRegularExpression('/^DRV-\d{4}$/', (string) $staff['employee_code']);
        $this->assertDatabaseHas('driving_staff', [
            'id' => $staff['id'],
            'staff_number' => $staff['employee_code'],
        ]);
        $this->assertDatabaseMissing('employees', ['employee_code' => $staff['employee_code']]);

        $staffViewer = $this->branchUser($org, (int) $hrBranch->id, ['driving.staff.view']);
        Sanctum::actingAs($staffViewer);
        $staffView = $this->getJson('/api/v1/driving-school/staff')->assertOk();
        $staffViewRow = $staffView->json('data.0');
        $this->assertArrayNotHasKey('base_salary', $staffViewRow);
        $this->assertArrayNotHasKey('salary_due', $staffViewRow);
        $this->assertEquals(0, $staffView->json('summary.payroll_total'));
        Sanctum::actingAs($admin);

        $period = now()->format('Y-m');
        $scope = 'period='.$period.'&branch_id='.$hrBranch->id;
        $netPay = app(\App\Services\Payroll\KenyaStatutoryCalculator::class)
            ->calculateMonthly(35000, 0, 0, (int) $org->id)['net_pay'];
        $this->postJson('/api/v1/driving-school/staff/'.$staff['id'].'/salary-payments', [
            'period' => $period,
            'amount' => 10000,
        ])->assertStatus(422)->assertJsonValidationErrors('period');

        $run = $this->postJson('/api/v1/driving-school/payroll/generate', [
            'period' => $period,
        ])->assertCreated()->json('data');
        $this->assertSame('draft', $run['status']);
        $this->postJson('/api/v1/driving-school/payroll/runs/'.$run['id'].'/approve')
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        $list = $this->getJson('/api/v1/driving-school/staff?'.$scope)->assertOk()->json();
        $row = collect($list['data'])->firstWhere('id', $staff['id']);
        $this->assertEquals(35000, (float) $row['gross_pay']);
        $this->assertEquals($netPay, (float) $row['salary_due']);
        $this->assertEquals(0, (float) $row['paid_this_period']);
        $this->assertSame(1, (int) $list['summary']['staff_count']);
        $this->assertEquals($netPay, (float) $list['summary']['payroll_total']);

        $this->postJson('/api/v1/driving-school/staff/'.$staff['id'].'/salary-payments', [
            'period' => $period,
            'amount' => 10000,
            'method' => 'mpesa',
            'reference' => 'QKA123',
        ])->assertCreated();
        $this->postJson('/api/v1/driving-school/staff/'.$staff['id'].'/salary-payments', [
            'period' => $period,
            'amount' => $netPay,
        ])->assertStatus(422)->assertJsonValidationErrors('amount');

        $after = collect($this->getJson('/api/v1/driving-school/staff?'.$scope)->assertOk()->json('data'))
            ->firstWhere('id', $staff['id']);
        $this->assertEquals(10000, (float) $after['paid_this_period']);
        $this->assertEquals($netPay - 10000, (float) $after['balance_this_period']);

        $summary = $this->getJson('/api/v1/driving-school/payroll/summary?'.$scope)->assertOk()->json();
        $this->assertSame(1, (int) $summary['staff_count']);
        $this->assertSame(1, (int) $summary['active_staff_count']);
        $this->assertSame(1, (int) $summary['eligible_count']);
        $this->assertEquals(10000, (float) $summary['paid_total']);
        $this->assertEquals($netPay - 10000, (float) $summary['outstanding_total']);

        $payments = $this->getJson('/api/v1/driving-school/staff/'.$staff['id'].'/salary-payments?period='.$period)->assertOk()->json();
        $this->assertCount(1, $payments['data']);
        $paymentId = (int) $payments['data'][0]['id'];

        $outsider = $this->branchUser($org, (int) $other->id, ['driving.staff.view', 'driving.payroll.view']);
        Sanctum::actingAs($outsider);
        $this->assertCount(0, $this->getJson('/api/v1/driving-school/staff')->assertOk()->json('data'));
        $this->getJson('/api/v1/driving-school/staff/'.$staff['id'].'/salary-payments')->assertForbidden();
        $this->deleteJson('/api/v1/driving-school/salary-payments/'.$paymentId)->assertForbidden();

        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/driving-school/staff/'.$staff['id'].'/salary-payments', [
            'period' => $period,
            'amount' => $netPay - 10000,
        ])->assertCreated();
        $this->assertSame(
            'paid',
            $this->getJson('/api/v1/driving-school/payroll/summary?'.$scope)->assertOk()->json('run.status'),
        );
        $this->deleteJson('/api/v1/driving-school/salary-payments/'.$paymentId)->assertStatus(422);
        $this->deleteJson('/api/v1/driving-school/staff/'.$staff['id'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('staff');
    }

    public function test_staff_attendance_and_pay_adjustments_flow_into_the_salary_run(): void
    {
        [$admin, $org] = $this->enableDriving();
        $branch = $this->branch($org, 'BRPAY', 'Payroll Branch');
        Sanctum::actingAs($admin);

        $staff = $this->postJson('/api/v1/driving-school/staff', [
            'full_name' => 'Peter Mechanic',
            'phone' => '0712000011',
            'job_title' => 'Mechanic',
            'hire_date' => now()->startOfMonth()->toDateString(),
            'base_salary' => 30000,
            'monthly_allowance' => 0,
            'branch_id' => $branch->id,
        ])->assertCreated()->json('data');

        $today = now()->toDateString();
        $this->postJson('/api/v1/driving-school/staff/attendance', [
            'staff_id' => $staff['id'],
            'date' => $today,
            'status' => 'present',
            'check_in' => '08:00',
            'check_out' => '17:00',
            'overtime_hours' => 3,
        ])->assertCreated();

        $register = $this->getJson('/api/v1/driving-school/staff/attendance?date='.$today)
            ->assertOk()
            ->json();
        $row = collect($register['data'])->firstWhere('id', $staff['id']);
        $this->assertSame('present', $row['status']);
        $this->assertSame('08:00', $row['check_in']);
        $this->assertSame('17:00', $row['check_out']);
        $this->assertSame(9.0, (float) $row['hours_worked']);
        $this->assertSame('manual', $row['source']);
        $this->assertEquals(3, (float) $row['overtime_hours']);
        $this->assertSame(1, (int) $register['summary']['present']);
        $this->assertSame(1, (int) $register['month_summary'][0]['days_recorded']);

        $this->postJson('/api/v1/driving-school/staff/attendance/sync-devices', ['date' => $today])
            ->assertOk()
            ->assertJsonPath('events', 0);

        $otherDay = now()->startOfMonth()->addDay()->toDateString();
        $this->postJson('/api/v1/driving-school/staff/attendance/day', [
            'date' => $otherDay,
            'entries' => [[
                'staff_id' => $staff['id'],
                'status' => 'absent',
                'overtime_hours' => 5,
            ]],
        ])->assertOk()->assertJsonPath('saved', 1);

        $this->assertDatabaseHas('driving_staff_attendance', [
            'staff_id' => $staff['id'],
            'status' => 'absent',
            'overtime_hours' => 0,
        ]);

        $period = now()->format('Y-m');
        $this->postJson('/api/v1/driving-school/staff/'.$staff['id'].'/pay-items', [
            'period' => $period,
            'type' => 'overtime',
            'amount' => 4000,
            'hours' => 4,
            'description' => 'Weekend callouts',
        ])->assertCreated();
        $this->postJson('/api/v1/driving-school/staff/'.$staff['id'].'/pay-items', [
            'period' => $period,
            'type' => 'commission',
            'amount' => 2500,
        ])->assertCreated();
        $this->postJson('/api/v1/driving-school/staff/'.$staff['id'].'/pay-items', [
            'period' => $period,
            'type' => 'advance',
            'amount' => 1500,
        ])->assertCreated();
        $this->postJson('/api/v1/driving-school/staff/'.$staff['id'].'/pay-items', [
            'period' => $period,
            'type' => 'deduction',
            'amount' => 500,
            'description' => 'Uniform',
        ])->assertCreated();

        $items = $this->getJson('/api/v1/driving-school/staff/'.$staff['id'].'/pay-items?period='.$period)
            ->assertOk()
            ->json();
        $this->assertCount(4, $items['data']);
        $this->assertEquals(4000, (float) $items['summary']['overtime_pay']);
        $this->assertEquals(2500, (float) $items['summary']['commissions']);
        $this->assertEquals(1500, (float) $items['summary']['cash_advance']);
        $this->assertEquals(500, (float) $items['summary']['other_deductions']);
        $this->assertFalse($items['locked']);

        $run = $this->postJson('/api/v1/driving-school/payroll/generate', [
            'period' => $period,
        ])->assertCreated()->json('data');

        $expected = app(\App\Services\Payroll\KenyaStatutoryCalculator::class)
            ->calculateMonthly(36500, 2000, 0, (int) $org->id);
        $line = collect($this->getJson('/api/v1/driving-school/payroll/runs/'.$run['id'])->assertOk()->json('lines'))
            ->firstWhere('staff_id', (int) $staff['id']);
        $this->assertEquals(36500, (float) $line['gross_pay']);
        $this->assertEquals(4000, (float) $line['overtime_pay']);
        $this->assertEquals(2500, (float) $line['commissions']);
        $this->assertEquals(1500, (float) $line['cash_advance']);
        $this->assertEquals(500, (float) $line['other_deductions']);
        $this->assertEquals((float) $expected['net_pay'], (float) $line['net_pay']);
        $this->assertSame(2, (int) ($line['attendance']['days_recorded'] ?? 0));

        $this->postJson('/api/v1/driving-school/staff/'.$staff['id'].'/pay-items', [
            'period' => $period,
            'type' => 'bonus',
            'amount' => 1000,
        ])->assertStatus(422)->assertJsonValidationErrors('period');
        $this->postJson('/api/v1/driving-school/staff/attendance', [
            'staff_id' => $staff['id'],
            'date' => $today,
            'status' => 'leave',
        ])->assertStatus(422)->assertJsonValidationErrors('date');

        $viewer = $this->branchUser($org, (int) $branch->id, ['driving.staff.view']);
        Sanctum::actingAs($viewer);
        $this->getJson('/api/v1/driving-school/staff/attendance?date='.$today)->assertOk();
        $this->postJson('/api/v1/driving-school/staff/attendance', [
            'staff_id' => $staff['id'],
            'date' => $today,
            'status' => 'present',
        ])->assertForbidden();
        $this->getJson('/api/v1/driving-school/staff/'.$staff['id'].'/pay-items')->assertForbidden();
    }

    public function test_staff_endpoints_follow_role_permissions(): void
    {
        [$admin, $org] = $this->enableDriving();

        $viewer = $this->branchUser($org, (int) $admin->branch_id, ['driving.staff.view']);
        Sanctum::actingAs($viewer);
        $this->getJson('/api/v1/driving-school/staff')->assertOk();
        $this->postJson('/api/v1/driving-school/staff', [
            'full_name' => 'Blocked Staff',
        ])->assertForbidden();

        $noStaffAccess = $this->branchUser($org, (int) $admin->branch_id, ['driving.students.view']);
        Sanctum::actingAs($noStaffAccess);
        $this->getJson('/api/v1/driving-school/staff')->assertForbidden();
        $this->getJson('/api/v1/driving-school/branches')->assertForbidden();

        $branchPayrollCreator = $this->branchUser($org, (int) $admin->branch_id, ['driving.payroll.create']);
        Sanctum::actingAs($branchPayrollCreator);
        $this->postJson('/api/v1/driving-school/payroll/generate', [
            'period' => now()->format('Y-m'),
        ])->assertForbidden();

        $userViewer = $this->branchUser($org, (int) $admin->branch_id, ['driving.users.view']);
        Sanctum::actingAs($userViewer);
        $this->getJson('/api/v1/driving-school/users')->assertOk();
        $this->getJson('/api/v1/driving-school/branches')->assertOk();
        $this->getJson('/api/v1/driving-school/roles')->assertOk();
        $this->postJson('/api/v1/driving-school/users', [
            'username' => 'blocked_user',
            'full_name' => 'Blocked User',
            'password' => 'Password123!',
        ])->assertForbidden();
    }

    public function test_driving_roles_screen_only_exposes_driving_permissions(): void
    {
        [$admin, $org] = $this->enableDriving();
        Sanctum::actingAs($admin);

        $matrix = $this->getJson('/api/v1/driving-school/roles/permissions/matrix')->assertOk()->json();
        $codes = collect($matrix['permissions'] ?? [])->pluck('permission_code')->all();

        $this->assertNotEmpty($matrix['groups'] ?? []);
        foreach ($matrix['groups'] as $group) {
            $this->assertSame('driving', $group['module']);
        }
        foreach ($matrix['applications'] ?? [] as $application) {
            foreach ($application['modules'] as $module) {
                $this->assertSame('driving', $module['module']);
            }
        }
        $this->assertContains('driving.exams.bank', $codes);
        $this->assertFalse(collect($codes)->contains(
            fn ($code) => str_starts_with((string) $code, 'admin.'),
        ));

        $role = Role::query()->create([
            'role_name' => 'Driving examiner '.uniqid(),
            'scope' => 'branch',
            'organization_id' => $org->id,
            'is_active' => true,
        ]);
        $drivingId = (int) Permission::query()->where('permission_code', 'driving.exams.bank')->value('id');
        $adminId = (int) Permission::query()->where('permission_code', 'admin.roles.view')->value('id');

        $this->putJson('/api/v1/driving-school/roles/'.$role->id.'/permissions', [
            'permission_ids' => [$drivingId, $adminId],
        ])->assertOk();

        $saved = DB::table('role_permissions')
            ->where('role_id', $role->id)
            ->pluck('permission_id')
            ->map(fn ($v) => (int) $v)
            ->all();
        $this->assertContains($drivingId, $saved);
        $this->assertNotContains($adminId, $saved);

        $listedIds = collect($this->getJson('/api/v1/driving-school/roles?per_page=200')->assertOk()->json('data'))
            ->pluck('id')
            ->map(fn ($v) => (int) $v)
            ->all();
        $this->assertContains((int) $role->id, $listedIds);
    }

    public function test_driving_user_can_sign_in_with_web_and_manager_channels(): void
    {
        [$admin, $org] = $this->enableDriving();
        $user = $this->branchUser($org, (int) $admin->branch_id, ['driving.students.view']);
        $user->update(['login_channels' => ['backoffice', 'manager']]);

        $service = app(\App\Services\Auth\UserLoginChannelService::class);
        $fresh = $user->fresh();

        // No exception means the stored channels authorize both product sign-ins.
        $service->assertCanLogin($fresh, 'backoffice');
        $service->assertCanLogin($fresh, 'manager');

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $service->assertCanLogin($fresh, 'mobile');
    }

    public function test_legacy_driving_employee_rows_are_hidden_from_general_hr(): void
    {
        [$admin, $org] = $this->enableDriving();
        $legacy = Employee::query()->create([
            'organization_id' => $org->id,
            'employee_code' => 'DRV-9000',
            'first_name' => 'Legacy',
            'last_name' => 'Driving Staff',
            'full_name' => 'Legacy Driving Staff',
            'employment_status' => 'active',
            'employment_type' => 'permanent',
            'base_salary' => 25000,
            'is_active' => true,
            'is_driving_school_staff' => true,
            'created_at' => now(),
        ]);
        Sanctum::actingAs($admin);

        $employees = $this->getJson('/api/v1/employees?per_page=200')->assertOk()->json('data');
        $this->assertNotContains('DRV-9000', collect($employees)->pluck('employee_code')->all());
        $this->getJson('/api/v1/employees/'.$legacy->id)->assertNotFound();
    }

    public function test_certificate_is_issued_only_after_the_course_is_complete(): void
    {
        [$admin, $org] = $this->enableDriving();
        Sanctum::actingAs($admin);

        $student = $this->student($org, $admin->branch_id, '0744000001');
        $course = \App\Models\Driving\DrivingCourse::query()->create([
            'organization_id' => $org->id,
            'branch_id' => $admin->branch_id,
            'code' => 'CERT1',
            'name' => 'Certificate Course',
            'licence_category' => 'B',
            'price' => 5000,
            'registration_fee' => 0,
            'theory_lessons' => 2,
            'practical_lessons' => 3,
            'lesson_minutes' => 60,
            'is_active' => true,
        ]);
        $enrolment = \App\Models\Driving\DrivingEnrolment::query()->create([
            'organization_id' => $org->id,
            'branch_id' => $admin->branch_id,
            'student_id' => $student->id,
            'course_id' => $course->id,
            'status' => 'active',
            'enrolled_on' => now()->toDateString(),
            'price' => 5000,
            'registration_fee' => 0,
            'lessons_required' => 5,
            'lessons_completed' => 3,
        ]);

        $this->getJson('/api/v1/driving-school/students/'.$student->id)
            ->assertOk()
            ->assertJsonPath('data.certificate_ready', false);

        $this->get('/api/v1/driving-school/students/'.$student->id.'/certificate')
            ->assertStatus(422);

        $enrolment->update(['lessons_completed' => 5, 'status' => 'completed']);

        $this->getJson('/api/v1/driving-school/students/'.$student->id)
            ->assertOk()
            ->assertJsonPath('data.certificate_ready', true);

        $response = $this->get('/api/v1/driving-school/students/'.$student->id.'/certificate')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->assertStringStartsWith('%PDF', $response->getContent());
    }

    public function test_prepaid_lesson_credits_are_sold_consumed_and_restored(): void
    {
        [$admin, $org] = $this->enableDriving();
        Sanctum::actingAs($admin);

        $course = $this->course($org, 'CRD');
        $student = $this->postJson('/api/v1/driving-school/students', [
            'full_name' => 'Credit Student',
            'phone' => '0799000001',
            'course_id' => $course['id'],
        ])->assertCreated()->json('data');
        $instructor = $this->postJson('/api/v1/driving-school/instructors', [
            'full_name' => 'Coach Credits',
        ])->assertCreated()->json('data');
        $vehicle = $this->postJson('/api/v1/driving-school/vehicles', [
            'registration_number' => 'KDC 333C',
        ])->assertCreated()->json('data');

        $sale = $this->postJson('/api/v1/driving-school/students/'.$student['id'].'/credits', [
            'lesson_type' => 'practical',
            'quantity' => 2,
            'unit_price' => 500,
            'notes' => 'Top-up bundle',
        ])->assertCreated()->json();

        $this->assertSame(2, $sale['balances']['practical']);
        $this->assertSame(1000.0, (float) $sale['data']['invoice']['amount']);
        $invoice = DrivingInvoice::query()->findOrFail($sale['data']['invoice_id']);
        $this->assertSame('credits', $invoice->kind);
        $this->assertSame('1000.00', $invoice->amount);

        $profile = $this->getJson('/api/v1/driving-school/students/'.$student['id'])
            ->assertOk()
            ->assertJsonPath('data.credit_balances.practical', 2)
            ->json('data');
        $this->assertCount(1, $profile['credits']);
        $this->assertSame('purchase', $profile['credits'][0]['kind']);

        $lesson = $this->postJson('/api/v1/driving-school/lessons', [
            'student_id' => $student['id'],
            'instructor_id' => $instructor['id'],
            'vehicle_id' => $vehicle['id'],
            'lesson_type' => 'practical',
            'starts_at' => now()->addDay()->setTime(9, 0)->toDateTimeString(),
        ])->assertCreated()->json('data');

        $this->putJson('/api/v1/driving-school/lessons/'.$lesson['id'], ['status' => 'completed'])->assertOk();
        $this->putJson('/api/v1/driving-school/lessons/'.$lesson['id'], ['status' => 'completed'])->assertOk();

        $first = $this->getJson('/api/v1/driving-school/students/'.$student['id'].'/credits')->assertOk()->json('data');
        $this->assertSame(1, $first['balances']['practical']);
        $usage = collect($first['history'])->where('kind', 'usage');
        $this->assertCount(1, $usage);
        $this->assertSame(-1, (int) $usage->first()['quantity']);
        $this->assertSame($lesson['id'], (int) $usage->first()['lesson_id']);

        $this->putJson('/api/v1/driving-school/lessons/'.$lesson['id'], ['status' => 'scheduled'])->assertOk();
        $restored = $this->getJson('/api/v1/driving-school/students/'.$student['id'].'/credits')->assertOk()->json('data');
        $this->assertSame(2, $restored['balances']['practical']);
        $this->assertCount(0, collect($restored['history'])->where('kind', 'usage'));

        $theory = $this->postJson('/api/v1/driving-school/lessons', [
            'student_id' => $student['id'],
            'instructor_id' => $instructor['id'],
            'lesson_type' => 'theory',
            'starts_at' => now()->addDay()->setTime(11, 0)->toDateTimeString(),
        ])->assertCreated()->json('data');
        $this->putJson('/api/v1/driving-school/lessons/'.$theory['id'], ['status' => 'completed'])->assertOk();
        $afterTheory = $this->getJson('/api/v1/driving-school/students/'.$student['id'].'/credits')->assertOk()->json('data');
        $this->assertSame(0, $afterTheory['balances']['theory']);
        $this->assertCount(0, collect($afterTheory['history'])->where('kind', 'usage'));

        $this->postJson('/api/v1/driving-school/students/'.$student['id'].'/credits', [
            'lesson_type' => 'practical',
            'quantity' => 0,
        ])->assertStatus(422)->assertJsonValidationErrors('quantity');
    }

    public function test_messaging_settings_store_africas_talking_credentials_and_mask_them(): void
    {
        [$admin, $org] = $this->enableDriving();
        Sanctum::actingAs($admin);

        $initial = $this->getJson('/api/v1/driving-school/messaging')->assertOk()->json('data');
        $this->assertFalse($initial['status']['sms_ready']);
        $this->assertSame(0, $initial['queued_count']);

        $this->patchJson('/api/v1/driving-school/messaging', [
            'sms_enabled' => true,
            'africas_talking_username' => 'centrix',
            'africas_talking_api_key' => 'atsk_secret_123456',
            'africas_talking_sender_id' => 'CENTRIX',
            'email_enabled' => true,
            'email_from_name' => 'Centrix Driving',
            'email_from_address' => 'school@example.com',
        ])->assertOk()
            ->assertJsonPath('data.status.sms_ready', true)
            ->assertJsonPath('data.status.email_ready', true)
            ->assertJsonPath('data.settings.africas_talking_api_key', '••••3456')
            ->assertJsonPath('data.settings.sms_provider', 'africas_talking');

        $this->assertSame('atsk_secret_123456', $org->fresh()->module_settings['notifications']['africas_talking_api_key']);

        // A masked value round-tripped from the UI must not overwrite the stored key.
        $this->patchJson('/api/v1/driving-school/messaging', [
            'africas_talking_api_key' => '••••3456',
            'reminder_hours' => 12,
            'queue_reminders' => false,
        ])->assertOk()
            ->assertJsonPath('data.reminder_hours', 12)
            ->assertJsonPath('data.queue_reminders', false);
        $this->assertSame('atsk_secret_123456', $org->fresh()->module_settings['notifications']['africas_talking_api_key']);
        $this->assertSame(12, (int) $org->fresh()->module_settings['driving']['reminder_hours']);
    }

    public function test_test_sms_requires_credentials_and_sends_through_africas_talking(): void
    {
        [$admin, $org] = $this->enableDriving();
        Sanctum::actingAs($admin);

        $this->postJson('/api/v1/driving-school/messaging/test-sms', [
            'phone' => '0712000001',
        ])->assertStatus(422)->assertJsonValidationErrors('phone');

        $this->patchJson('/api/v1/driving-school/messaging', [
            'sms_enabled' => true,
            'africas_talking_username' => 'centrix',
            'africas_talking_api_key' => 'atsk_secret_123456',
            'africas_talking_sender_id' => 'CENTRIX',
        ])->assertOk();

        \Illuminate\Support\Facades\Http::fake([
            'api.africastalking.com/*' => \Illuminate\Support\Facades\Http::response(['SMSMessageData' => ['Message' => 'Sent']], 201),
        ]);

        $this->postJson('/api/v1/driving-school/messaging/test-sms', [
            'phone' => '0712000001',
            'message' => 'Hello from Centrix',
        ])->assertOk();

        \Illuminate\Support\Facades\Http::assertSent(function ($request) {
            return str_contains($request->url(), 'api.africastalking.com')
                && $request['to'] === '+254712000001'
                && $request['username'] === 'centrix'
                && $request['from'] === 'CENTRIX';
        });
    }

    public function test_outreach_messages_queue_and_dispatch_to_active_students(): void
    {
        [$admin, $org] = $this->enableDriving();
        Sanctum::actingAs($admin);

        $this->patchJson('/api/v1/driving-school/messaging', [
            'sms_enabled' => true,
            'africas_talking_username' => 'centrix',
            'africas_talking_api_key' => 'atsk_secret_123456',
            'africas_talking_sender_id' => 'CENTRIX',
        ])->assertOk();

        $first = $this->student($org, (int) $admin->branch_id, '0713000001');
        $second = $this->student($org, (int) $admin->branch_id, '0713000002');

        $queued = $this->postJson('/api/v1/driving-school/notifications', [
            'audience' => 'all_active',
            'message' => 'Practical lessons resume on Monday.',
        ])->assertOk()->json('data');
        $this->assertSame(2, (int) $queued['queued']);
        $this->assertSame(0, (int) $queued['sent']);

        $this->getJson('/api/v1/driving-school/messaging')->assertOk()->assertJsonPath('data.queued_count', 2);

        \Illuminate\Support\Facades\Http::fake([
            'api.africastalking.com/*' => \Illuminate\Support\Facades\Http::response(['SMSMessageData' => ['Message' => 'Sent']], 201),
        ]);

        $result = $this->postJson('/api/v1/driving-school/notifications/send-queued')->assertOk()->json('data');
        $this->assertSame(2, (int) $result['sent']);
        $this->assertSame(0, (int) $result['failed']);

        foreach ([$first, $second] as $student) {
            $notice = DrivingNotification::query()
                ->where('organization_id', $org->id)
                ->where('student_id', $student->id)
                ->where('template', 'outreach')
                ->firstOrFail();
            $this->assertSame('sent', $notice->status);
            $this->assertNotNull($notice->sent_at);
        }
    }

    public function test_dispatch_without_credentials_leaves_notices_queued(): void
    {
        [$admin, $org] = $this->enableDriving();
        Sanctum::actingAs($admin);

        $student = $this->student($org, (int) $admin->branch_id, '0714000001');

        $this->postJson('/api/v1/driving-school/notifications', [
            'student_id' => $student->id,
            'message' => 'Bring your logbook.',
        ])->assertOk();

        $this->postJson('/api/v1/driving-school/notifications/send-queued')
            ->assertStatus(422)
            ->assertJsonValidationErrors('messaging');

        $notice = DrivingNotification::query()->where('student_id', $student->id)->firstOrFail();
        $this->assertSame('queued', $notice->status);
        $this->assertNull($notice->sent_at);
    }

    public function test_bulk_reminders_send_immediately_to_selected_students(): void
    {
        [$admin, $org] = $this->enableDriving();
        Sanctum::actingAs($admin);

        $first = $this->student($org, (int) $admin->branch_id, '0715000001');
        $second = $this->student($org, (int) $admin->branch_id, '0715000002');
        $quiet = $this->student($org, (int) $admin->branch_id, '0715000003');
        $payload = [
            'messages' => [
                ['student_id' => $first->id, 'message' => 'Hi Faith, an overdue balance is due.'],
                ['student_id' => $second->id, 'message' => 'Hi James, an overdue balance is due.'],
            ],
        ];

        $this->postJson('/api/v1/driving-school/notifications/bulk-send', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('messaging');

        $this->patchJson('/api/v1/driving-school/messaging', [
            'sms_enabled' => true,
            'africas_talking_username' => 'centrix',
            'africas_talking_api_key' => 'atsk_secret_123456',
            'africas_talking_sender_id' => 'CENTRIX',
        ])->assertOk();

        \Illuminate\Support\Facades\Http::fake([
            'api.africastalking.com/*' => \Illuminate\Support\Facades\Http::response(['SMSMessageData' => ['Message' => 'Sent']], 201),
        ]);

        $this->postJson('/api/v1/driving-school/notifications/bulk-send', $payload)
            ->assertOk()
            ->assertJsonPath('data.sent', 2)
            ->assertJsonPath('data.failed', 0);

        foreach ([$first, $second] as $student) {
            $notice = DrivingNotification::query()
                ->where('organization_id', $org->id)
                ->where('student_id', $student->id)
                ->where('template', 'outreach')
                ->firstOrFail();
            $this->assertSame('sent', $notice->status);
            $this->assertNotNull($notice->sent_at);
        }

        $this->assertSame(0, DrivingNotification::query()->where('student_id', $quiet->id)->count());
        $this->getJson('/api/v1/driving-school/messaging')->assertOk()->assertJsonPath('data.queued_count', 0);
    }

    public function test_student_documents_can_be_uploaded_viewed_and_deleted(): void
    {
        [$admin, $org] = $this->enableDriving();
        Sanctum::actingAs($admin);
        Storage::fake('public');

        $student = $this->student($org, (int) $admin->branch_id, '0716000001');

        $created = $this->post('/api/v1/driving-school/students/'.$student->id.'/documents', [
            'document_type' => 'learner_permit',
            'title' => 'Learner permit copy',
            'notes' => 'Front and back',
            'file' => UploadedFile::fake()->create('permit.pdf', 80, 'application/pdf'),
        ])->assertCreated()
            ->assertJsonPath('data.title', 'Learner permit copy')
            ->assertJsonPath('data.document_type', 'learner_permit')
            ->json('data');

        Storage::disk('public')->assertExists($created['file_path']);

        $this->getJson('/api/v1/driving-school/students/'.$student->id.'/documents')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'Learner permit copy');

        $this->getJson('/api/v1/driving-school/students/'.$student->id)
            ->assertOk()
            ->assertJsonCount(1, 'data.documents');

        $this->get('/api/v1/driving-school/students/'.$student->id.'/documents/'.$created['id'].'/file')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->deleteJson('/api/v1/driving-school/students/'.$student->id.'/documents/'.$created['id'])
            ->assertOk();

        Storage::disk('public')->assertMissing($created['file_path']);
        $this->assertSame(0, DrivingStudentDocument::query()->where('student_id', $student->id)->count());
    }

    public function test_branch_staff_cannot_change_messaging_settings(): void
    {
        [$admin, $org] = $this->enableDriving();
        $staff = $this->branchUser($org, (int) $admin->branch_id, [
            'driving.outreach.view',
            'driving.outreach.create',
        ]);
        Sanctum::actingAs($staff);

        $this->getJson('/api/v1/driving-school/messaging')->assertOk();
        $this->patchJson('/api/v1/driving-school/messaging', ['sms_enabled' => true])->assertForbidden();
        $this->postJson('/api/v1/driving-school/messaging/test-sms', ['phone' => '0712000002'])->assertForbidden();
    }

    public function test_attendance_day_records_corrects_and_filters_history(): void
    {
        [$admin, $org] = $this->enableDriving();
        $student = $this->student($org, (int) $admin->branch_id, '0744000001');
        Sanctum::actingAs($admin);
        $today = now()->toDateString();

        $this->postJson('/api/v1/driving-school/attendance/day', [
            'student_id' => $student->id,
            'date' => $today,
            'check_in' => '08:15',
            'check_out' => '10:45',
            'verification' => 'none',
        ])->assertOk()
            ->assertJsonPath('in.direction', 'in')
            ->assertJsonPath('out.direction', 'out');

        $this->assertDatabaseHas('driving_attendance_logs', [
            'student_id' => $student->id,
            'direction' => 'in',
            'recorded_at' => $today.' 08:15:00',
        ]);
        $this->assertDatabaseHas('driving_attendance_logs', [
            'student_id' => $student->id,
            'direction' => 'out',
            'recorded_at' => $today.' 10:45:00',
        ]);

        $rows = $this->getJson('/api/v1/driving-school/attendance?date='.$today)->assertOk()->json('data');
        $this->assertCount(2, $rows);

        // Correcting the day reuses the punch rows instead of duplicating them.
        $this->postJson('/api/v1/driving-school/attendance/day', [
            'student_id' => $student->id,
            'date' => $today,
            'check_in' => '07:30',
        ])->assertOk()->assertJsonPath('out', null);

        $this->assertSame(1, DrivingAttendanceLog::query()->where('student_id', $student->id)->count());
        $this->assertDatabaseHas('driving_attendance_logs', [
            'student_id' => $student->id,
            'direction' => 'in',
            'recorded_at' => $today.' 07:30:00',
        ]);

        $this->postJson('/api/v1/driving-school/attendance/day', [
            'student_id' => $student->id,
            'date' => $today,
            'check_in' => '09:00',
            'check_out' => '08:00',
        ])->assertStatus(422)->assertJsonValidationErrors('check_out');

        $this->getJson('/api/v1/driving-school/attendance?from='.$today.'&to='.$today.'&q=0744')
            ->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/driving-school/attendance?from='.$today.'&to='.$today.'&q=no-such-student')
            ->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_attendance_day_is_branch_scoped_and_needs_create_permission(): void
    {
        [$admin, $org] = $this->enableDriving();
        $other = $this->branch($org, 'BR9', 'Branch Nine');
        $outside = $this->student($org, $other->id, '0744000002');
        $staff = $this->branchUser($org, (int) $admin->branch_id, [
            'driving.attendance.view',
            'driving.attendance.create',
        ]);
        Sanctum::actingAs($staff);

        $this->postJson('/api/v1/driving-school/attendance/day', [
            'student_id' => $outside->id,
            'date' => now()->toDateString(),
            'check_in' => '08:00',
        ])->assertForbidden();

        $viewer = $this->branchUser($org, (int) $admin->branch_id, ['driving.attendance.view']);
        Sanctum::actingAs($viewer);
        $this->postJson('/api/v1/driving-school/attendance/day', [
            'student_id' => $outside->id,
            'date' => now()->toDateString(),
            'check_in' => '08:00',
        ])->assertForbidden();
    }
}
