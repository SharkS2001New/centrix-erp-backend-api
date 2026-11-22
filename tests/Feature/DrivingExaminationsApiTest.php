<?php

namespace Tests\Feature;

use App\Models\Driving\DrivingExamBooking;
use App\Models\Driving\DrivingInvoice;
use App\Models\Driving\DrivingStudent;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class DrivingExaminationsApiTest extends TestCase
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

    protected function student(): DrivingStudent
    {
        return DrivingStudent::query()->create([
            'organization_id' => $this->org->id,
            'student_number' => 'DS-'.uniqid(),
            'full_name' => 'Learner '.uniqid(),
            'phone' => '0711'.rand(100000, 999999),
            'registered_on' => now()->toDateString(),
            'status' => 'active',
        ]);
    }

    public function test_scheduling_assigns_reference_attempt_and_licence_category(): void
    {
        $student = $this->student();
        $payload = [
            'student_id' => $student->id,
            'kind' => 'practical',
            'scheduled_on' => now()->addDays(3)->toDateString(),
            'scheduled_time' => '09:00',
            'location' => 'Nairobi circuit',
            'examiner' => 'J. Otieno',
            'licence_category' => 'B',
        ];

        $first = $this->postJson('/api/v1/driving-school/exams', $payload)->assertCreated()->json('data');
        $this->assertStringStartsWith('EXM-', $first['reference']);
        $this->assertSame(1, $first['attempt_number']);
        $this->assertSame('B', $first['licence_category']);
        $this->assertSame('scheduled', $first['status']);

        $this->patchJson("/api/v1/driving-school/exams/{$first['id']}", ['status' => 'failed'])->assertOk();

        $retake = $this->postJson('/api/v1/driving-school/exams', $payload)->assertCreated()->json('data');
        $this->assertSame(2, $retake['attempt_number']);
    }

    public function test_scheduling_requires_override_reason_when_eligibility_fails(): void
    {
        $student = $this->student();
        $payload = [
            'student_id' => $student->id,
            'kind' => 'theory',
            'scheduled_on' => now()->addDay()->toDateString(),
            'eligibility' => [
                ['key' => 'fees', 'label' => 'Outstanding fees', 'passed' => false, 'detail' => 'KSh 4,000 owed'],
            ],
        ];

        $this->postJson('/api/v1/driving-school/exams', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('override_reason');

        $this->postJson('/api/v1/driving-school/exams', [
            ...$payload,
            'override_reason' => 'Approved by branch manager pending payment plan.',
        ])->assertCreated()->assertJsonPath('data.override_reason', 'Approved by branch manager pending payment plan.');
    }

    public function test_practical_result_and_student_notification_are_recorded(): void
    {
        $student = $this->student();
        $booking = $this->postJson('/api/v1/driving-school/exams', [
            'student_id' => $student->id,
            'kind' => 'practical',
            'scheduled_on' => now()->addDay()->toDateString(),
        ])->assertCreated()->json('data');

        $this->patchJson("/api/v1/driving-school/exams/{$booking['id']}", [
            'status' => 'failed',
            'score' => 61,
            'practical' => [
                ['skill' => 'Hill start', 'result' => 'fail'],
                ['skill' => 'Parking', 'result' => 'needs_improvement'],
                ['skill' => 'Mirror use', 'result' => 'pass'],
            ],
            'recommendations' => 'Book two hill-start lessons before the retake.',
            'retake_recommended' => true,
            'notify' => true,
        ])->assertOk()
            ->assertJsonPath('data.retake_recommended', true)
            ->assertJsonCount(3, 'data.practical');

        $this->assertNotNull(DrivingExamBooking::query()->find($booking['id'])->notified_at);
        $this->assertGreaterThanOrEqual(1, DB::table('driving_notifications')->where('student_id', $student->id)->count());
    }

    public function test_retake_fee_uses_exam_settings_and_creates_an_invoice(): void
    {
        $this->putJson('/api/v1/driving-school/exam-settings', [
            'pass_mark' => 75,
            'attempt_limit' => 2,
            'retake_fee' => 1500,
            'eligibility' => ['fees' => true],
            'practical_template' => ['Pre-drive checks', 'Hill start'],
        ])->assertOk()
            ->assertJsonPath('data.pass_mark', 75)
            ->assertJsonPath('data.eligibility.fees', true)
            ->assertJsonCount(2, 'data.practical_template');

        $student = $this->student();
        $booking = $this->postJson('/api/v1/driving-school/exams', [
            'student_id' => $student->id,
            'kind' => 'theory',
            'scheduled_on' => now()->addDay()->toDateString(),
        ])->assertCreated()->json('data');
        $this->patchJson("/api/v1/driving-school/exams/{$booking['id']}", ['status' => 'failed'])->assertOk();

        $invoice = $this->postJson("/api/v1/driving-school/exams/{$booking['id']}/retake-fee")
            ->assertCreated()
            ->json('data');

        $this->assertSame('exam_retake', $invoice['kind']);
        $this->assertSame('1500.00', $invoice['amount']);
        $this->assertSame(1, DrivingInvoice::query()->where('student_id', $student->id)->where('kind', 'exam_retake')->count());
    }

    public function test_exam_type_fees_are_invoiced_and_payment_status_is_reported(): void
    {
        $this->putJson('/api/v1/driving-school/exam-settings', [
            'pass_mark' => 70,
            'attempt_limit' => 2,
            'retake_fee' => 1500,
            'theory_fee' => 0,
            'practical_fee' => 2500,
            'mock_fee' => 0,
            'practical_template' => ['Hill start'],
        ])->assertOk()
            ->assertJsonPath('data.theory_fee', 0)
            ->assertJsonPath('data.practical_fee', 2500)
            ->assertJsonPath('data.mock_fee', 0);

        $student = $this->student();
        $free = $this->postJson('/api/v1/driving-school/exams', [
            'student_id' => $student->id,
            'kind' => 'theory',
            'scheduled_on' => now()->addDay()->toDateString(),
        ])->assertCreated()->json('data');
        $this->assertSame('free', $free['payment_status']);
        $this->assertSame(0, DrivingInvoice::query()->where('student_id', $student->id)->count());

        $paid = $this->postJson('/api/v1/driving-school/exams', [
            'student_id' => $student->id,
            'kind' => 'practical',
            'scheduled_on' => now()->addDays(2)->toDateString(),
        ])->assertCreated()->json('data');
        $this->assertSame('outstanding', $paid['payment_status']);
        $this->assertSame('2500.00', $paid['fee_amount']);

        $invoice = DrivingInvoice::query()->findOrFail($paid['invoice_id']);
        $this->assertSame('exam_fee', $invoice->kind);
        $this->assertSame('2500.00', $invoice->amount);

        $this->postJson('/api/v1/driving-school/payments', [
            'invoice_id' => $invoice->id,
            'amount' => 2500,
            'method' => 'cash',
            'received_on' => now()->toDateString(),
        ])->assertCreated();

        $this->assertSame('paid', DrivingExamBooking::query()->findOrFail($paid['id'])->payment_status);
    }

    public function test_draft_exam_is_invoiced_only_when_it_is_scheduled(): void
    {
        $this->putJson('/api/v1/driving-school/exam-settings', [
            'theory_fee' => 800,
        ])->assertOk();

        $student = $this->student();
        $draft = $this->postJson('/api/v1/driving-school/exams', [
            'student_id' => $student->id,
            'kind' => 'theory',
            'status' => 'draft',
            'scheduled_on' => now()->addDay()->toDateString(),
        ])->assertCreated()->json('data');
        $this->assertSame('free', $draft['payment_status']);
        $this->assertSame(0, DrivingInvoice::query()->where('student_id', $student->id)->count());

        $scheduled = $this->patchJson("/api/v1/driving-school/exams/{$draft['id']}", ['status' => 'scheduled'])
            ->assertOk()
            ->json('data');
        $this->assertSame('outstanding', $scheduled['payment_status']);
        $this->assertSame(1, DrivingInvoice::query()->where('student_id', $student->id)->where('kind', 'exam_fee')->count());
    }

    public function test_question_bank_accepts_tags_and_licence_category(): void
    {
        $question = $this->postJson('/api/v1/driving-school/theory/questions', [
            'question' => 'What does a flashing amber light mean?',
            'type' => 'multiple_choice',
            'options' => ['Proceed with caution', 'Stop'],
            'correct_answer' => ['Proceed with caution'],
            'tags' => ['signals', 'road signs'],
            'licence_category' => 'B',
        ])->assertCreated()->json('data');

        $this->assertSame(['signals', 'road signs'], $question['tags']);
        $this->assertSame('B', $question['licence_category']);
    }
}
