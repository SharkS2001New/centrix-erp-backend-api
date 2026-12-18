<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\PlatformSubscription;
use App\Models\Role;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class SpaFoundationApiTest extends TestCase
{
    use RefreshesErpDatabase;

    protected User $admin;

    protected Organization $organization;

    protected Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->organization = Organization::query()->create([
            'company_code' => 'SPA'.uniqid(),
            'org_name' => 'SPA Test Organization',
            'org_email' => 'spa-test-'.uniqid().'@example.test',
            'primary_tel' => '0700000000',
            'org_address' => 'Test Address',
            'deployment_profile' => 'spa',
            'is_active' => true,
        ]);
        PlatformSubscription::query()->firstOrCreate(
            ['organization_id' => $this->organization->id],
            [
                'status' => 'active',
                'seat_count' => 5,
                'current_period_start' => now()->toDateString(),
                'current_period_end' => now()->addYear()->toDateString(),
                'is_trial' => false,
            ],
        );
        $this->branch = Branch::query()->create([
            'organization_id' => $this->organization->id,
            'branch_code' => 'SPA1',
            'branch_name' => 'Main SPA',
            'branch_type' => 'retail',
            'is_active' => true,
        ]);
        $adminRole = Role::query()->create([
            'role_name' => 'SPA Administrator '.uniqid(),
            'scope' => 'org',
            'organization_id' => $this->organization->id,
            'is_active' => true,
        ]);
        $this->admin = User::query()->create([
            'organization_id' => $this->organization->id,
            'branch_id' => $this->branch->id,
            'role_id' => $adminRole->id,
            'username' => 'spa_admin_'.uniqid(),
            'password' => Hash::make('password'),
            'full_name' => 'SPA Administrator',
            'is_admin' => true,
            'is_super_admin' => false,
            'access_scope' => 'org',
            'is_active' => true,
        ]);
        $spaPermissionIds = Permission::query()
            ->where('permission_code', 'like', 'spa.%')
            ->pluck('id')
            ->all();
        DB::table('role_permissions')->insertOrIgnore(array_map(
            fn ($permissionId) => ['role_id' => $adminRole->id, 'permission_id' => $permissionId],
            $spaPermissionIds,
        ));
        Cache::forget('role_permission_ids:'.$adminRole->id);
        $modules = is_array($this->organization->enabled_modules) ? $this->organization->enabled_modules : [];
        $modules['spa'] = true;
        $this->organization->update(['enabled_modules' => $modules]);
        Sanctum::actingAs($this->admin);
    }

    public function test_spa_permissions_are_registered_and_assignable(): void
    {
        foreach ([
            'spa.services.view',
            'spa.services.create',
            'spa.services.edit',
            'spa.resources.view',
            'spa.resources.create',
            'spa.resources.edit',
            'spa.appointments.view',
            'spa.appointments.create',
            'spa.appointments.edit',
            'spa.staff.edit',
            'spa.queue.view',
            'spa.queue.create',
            'spa.queue.edit',
            'spa.client_care.view',
            'spa.client_care.edit',
            'spa.client_consents.view',
            'spa.client_consents.create',
        ] as $code) {
            $this->assertDatabaseHas('permissions', ['permission_code' => $code]);
        }

        $role = Role::query()->create([
            'role_name' => 'SPA assigned role '.uniqid(),
            'scope' => 'branch',
            'organization_id' => $this->organization->id,
            'is_active' => true,
        ]);
        $permission = Permission::query()->where('permission_code', 'spa.appointments.view')->firstOrFail();
        DB::table('role_permissions')->insertOrIgnore([
            'role_id' => $role->id,
            'permission_id' => $permission->id,
        ]);
        $this->assertDatabaseHas('role_permissions', [
            'role_id' => $role->id,
            'permission_id' => $permission->id,
        ]);
    }

    public function test_client_care_history_and_consent_withdrawals_are_recorded_separately(): void
    {
        $client = $this->postJson('/api/v1/spa/clients', [
            'name' => 'Amina Client',
            'phone' => '0700000024',
        ])->assertCreated()->json('data');
        $clientId = (int) $client['id'];

        $this->putJson("/api/v1/spa/clients/{$clientId}/care", [
            'formula' => '6/1 + 7/1',
            'allergies' => 'Fragrance',
            'notes' => 'Use a patch test before colouring.',
            'patch_tested' => true,
        ])->assertOk();
        $this->putJson("/api/v1/spa/clients/{$clientId}/care", [
            'formula' => '6/1 + 7/1',
            'allergies' => 'Fragrance',
            'notes' => 'Use a patch test before colouring.',
            'patch_tested' => true,
        ])->assertOk();
        $this->putJson("/api/v1/spa/clients/{$clientId}/care", [
            'formula' => '7/1',
            'allergies' => 'Fragrance',
            'notes' => 'Updated formula.',
            'patch_tested' => true,
        ])->assertOk();

        $this->getJson('/api/v1/spa/clients')
            ->assertOk()
            ->assertJsonMissingPath('data.0.formula')
            ->assertJsonMissingPath('data.0.allergies');
        $this->getJson("/api/v1/spa/clients/{$clientId}/care")
            ->assertOk()
            ->assertJsonPath('data.formula', '7/1')
            ->assertJsonCount(2, 'data.history');

        $this->postJson("/api/v1/spa/clients/{$clientId}/consents", [
            'type' => 'marketing',
            'consented' => true,
            'disclosure' => 'I agree to receive promotional marketing messages.',
            'capture_method' => 'written',
        ])->assertCreated()->assertJsonPath('data.consented', true);
        $this->postJson("/api/v1/spa/clients/{$clientId}/consents", [
            'type' => 'marketing',
            'consented' => false,
            'disclosure' => 'Client withdrew marketing consent.',
            'capture_method' => 'verbal',
        ])->assertCreated()->assertJsonPath('data.consented', false);

        $this->getJson("/api/v1/spa/clients/{$clientId}/consents")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.consented', false)
            ->assertJsonPath('data.1.consented', true);
    }

    public function test_general_appointment_permission_does_not_expose_client_care_records(): void
    {
        $client = $this->postJson('/api/v1/spa/clients', [
            'name' => 'Private Care Client',
            'phone' => '0700000025',
        ])->assertCreated()->json('data');
        $role = Role::query()->create([
            'role_name' => 'SPA Reception '.uniqid(),
            'scope' => 'branch',
            'organization_id' => $this->organization->id,
            'is_active' => true,
        ]);
        $user = User::query()->create([
            'organization_id' => $this->organization->id,
            'branch_id' => $this->branch->id,
            'role_id' => $role->id,
            'username' => 'spa_reception_'.uniqid(),
            'password' => Hash::make('password'),
            'full_name' => 'SPA Reception',
            'is_admin' => false,
            'is_super_admin' => false,
            'access_scope' => 'branch',
            'is_active' => true,
        ]);
        $permission = Permission::query()
            ->where('permission_code', 'spa.appointments.view')
            ->firstOrFail();
        DB::table('role_permissions')->insert([
            'role_id' => $role->id,
            'permission_id' => $permission->id,
        ]);
        Cache::forget('role_permission_ids:'.$role->id);
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/spa/clients')->assertOk();
        $this->getJson('/api/v1/spa/clients/'.$client['id'].'/care')->assertForbidden();
        $this->getJson('/api/v1/spa/clients/'.$client['id'].'/consents')->assertForbidden();
    }

    public function test_spa_profile_accepts_one_business_type_for_the_tenant(): void
    {
        $this->putJson('/api/v1/spa/profile', [
            'business_types' => ['salon'],
        ])->assertOk()
            ->assertJsonPath('data.business_types', ['salon'])
            ->assertJsonPath('data.primary_view', 'calendar');

        $this->putJson('/api/v1/spa/profile', [
            'business_types' => ['salon', 'kinyozi'],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('business_types');

        $this->getJson('/api/v1/spa/profile')
            ->assertOk()
            ->assertJsonPath('data.business_types', ['salon']);
    }

    public function test_service_resource_crud_and_queue_status_contract(): void
    {
        $client = $this->postJson('/api/v1/spa/clients', [
            'name' => 'Amina Client',
            'phone' => '0700000002',
        ])->assertCreated()->json('data');

        $service = $this->postJson('/api/v1/spa/services', [
            'branch_id' => $this->branch->id,
            'name' => 'Deep tissue',
            'category' => 'Massage',
            'price' => 2500,
            'duration_minutes' => 75,
            'active' => true,
            'commission_percent' => 12.5,
            'combo' => true,
        ])->assertCreated()->json('data');

        $this->assertSame('Deep tissue', $service['name']);
        $this->assertSame('Massage', $service['category']);
        $this->assertEquals(2500, $service['price']);
        $this->assertSame(12.5, $service['commission']);
        $this->assertTrue($service['combo']);
        $this->assertSame([], $service['staff_ids']);

        $resource = $this->postJson('/api/v1/spa/resources', [
            'branch_id' => $this->branch->id,
            'name' => 'Room 1',
            'type' => 'room',
            'status' => 'active',
        ])->assertCreated()->json('data');

        $serviceUpdate = $this->patchJson('/api/v1/spa/services/'.$service['id'], [
            'price' => 2800,
            'duration_minutes' => 90,
        ])->assertOk();
        $this->assertEquals(2800, $serviceUpdate->json('data.price'));
        $this->patchJson('/api/v1/spa/services/'.$service['id'], ['active' => false])
            ->assertOk()->assertJsonPath('data.active', false);
        $this->patchJson('/api/v1/spa/services/'.$service['id'], ['active' => true])
            ->assertOk()->assertJsonPath('data.active', true);

        $queue = $this->postJson('/api/v1/spa/queue', [
            'branch_id' => $this->branch->id,
            'customer_name' => 'Walk In',
            'customer_phone' => '0700000001',
            'customer_num' => (int) $client['id'],
            'service_id' => $service['id'],
            'resource_id' => $resource['id'],
        ])->assertCreated()->json('data');

        $this->assertSame('waiting', $queue['status']);
        $this->assertStringStartsWith('W', $queue['queue_number']);
        $this->assertSame('Amina Client', $queue['customer_name']);
        $this->assertSame((int) $client['id'], $queue['customer_num']);

        $this->postJson('/api/v1/spa/queue', [
            'branch_id' => $this->branch->id,
            'customer_name' => 'Foreign client',
            'customer_num' => 999999,
        ])->assertUnprocessable()->assertJsonValidationErrors('customer_num');

        $this->patchJson('/api/v1/spa/queue/'.$queue['id'].'/status', ['status' => 'serving'])
            ->assertOk()->assertJsonPath('data.status', 'serving');
        $this->patchJson('/api/v1/spa/queue/'.$queue['id'].'/status', ['status' => 'completed'])
            ->assertOk()->assertJsonPath('data.status', 'completed');

        $this->getJson('/api/v1/spa/services?branch_id='.$this->branch->id)
            ->assertOk()->assertJsonStructure(['data', 'current_page', 'per_page', 'total']);
        $this->getJson('/api/v1/spa/resources?branch_id='.$this->branch->id)
            ->assertOk()->assertJsonStructure(['data', 'current_page', 'per_page', 'total']);
        $this->getJson('/api/v1/spa/queue?branch_id='.$this->branch->id)
            ->assertOk()->assertJsonStructure(['data', 'current_page', 'per_page', 'total']);

        $nextQueueEntry = $this->postJson('/api/v1/spa/queue', [
            'branch_id' => $this->branch->id,
            'customer_name' => 'Second Walk In',
        ])->assertCreated()->json('data');
        $this->assertNotSame($queue['queue_number'], $nextQueueEntry['queue_number']);
        $this->deleteJson('/api/v1/spa/resources/'.$resource['id'])
            ->assertOk()
            ->assertJsonPath('data.status', 'inactive');
    }

    public function test_appointment_conflict_and_status_contract(): void
    {
        $client = $this->postJson('/api/v1/spa/clients', [
            'name' => 'Amina Client',
            'phone' => '0700000003',
        ])->assertCreated()->json('data');

        $service = $this->postJson('/api/v1/spa/services', [
            'branch_id' => $this->branch->id,
            'name' => 'Haircut',
            'category' => 'Barber',
            'duration_minutes' => 30,
        ])->assertCreated()->json('data');
        $resource = $this->postJson('/api/v1/spa/resources', [
            'branch_id' => $this->branch->id,
            'name' => 'Chair 1',
            'type' => 'chair',
        ])->assertCreated()->json('data');

        $first = $this->postJson('/api/v1/spa/appointments', [
            'branch_id' => $this->branch->id,
            'customer_name' => 'Amina',
            'customer_num' => (int) $client['id'],
            'service_id' => $service['id'],
            'resource_id' => $resource['id'],
            'starts_at' => '2026-12-01 10:00:00',
        ])->assertCreated()->json('data');

        $this->assertSame('Amina Client', $first['customer_name']);
        $this->assertSame((int) $client['id'], $first['customer_num']);
        $this->assertSame('Haircut', $first['service_name']);
        $this->assertSame('Chair 1', $first['resource_name']);
        $this->assertSame(30, $first['duration_minutes']);

        $this->postJson('/api/v1/spa/appointments', [
            'branch_id' => $this->branch->id,
            'customer_name' => 'Juma',
            'service_id' => $service['id'],
            'resource_id' => $resource['id'],
            'starts_at' => '2026-12-01 10:15:00',
        ])->assertUnprocessable()->assertJsonValidationErrors('starts_at');

        $this->patchJson('/api/v1/spa/appointments/'.$first['id'].'/status', ['status' => 'cancelled'])
            ->assertOk()->assertJsonPath('data.status', 'cancelled');

        $this->postJson('/api/v1/spa/appointments', [
            'branch_id' => $this->branch->id,
            'customer_name' => 'Juma',
            'service_id' => $service['id'],
            'resource_id' => $resource['id'],
            'starts_at' => '2026-12-01 10:15:00',
        ])->assertCreated();

        $this->patchJson('/api/v1/spa/appointments/'.$first['id'].'/status', [
            'status' => 'scheduled',
        ])->assertUnprocessable()->assertJsonValidationErrors('starts_at');
    }

    public function test_appointment_check_in_creates_one_queue_entry_and_queue_status_updates_the_booking(): void
    {
        $service = $this->postJson('/api/v1/spa/services', [
            'branch_id' => $this->branch->id,
            'name' => 'Check-in service',
            'duration_minutes' => 30,
        ])->assertCreated()->json('data');
        $appointment = $this->postJson('/api/v1/spa/appointments', [
            'branch_id' => $this->branch->id,
            'customer_name' => 'Amina',
            'service_id' => $service['id'],
            'starts_at' => now()->addHour()->toDateTimeString(),
        ])->assertCreated()->json('data');

        $checkedIn = $this->patchJson('/api/v1/spa/appointments/'.$appointment['id'].'/status', [
            'status' => 'checked_in',
        ])->assertOk()
            ->assertJsonPath('data.status', 'checked_in')
            ->assertJsonPath('data.queue_entry.appointment_id', $appointment['id'])
            ->json('data');
        $queueId = $checkedIn['queue_entry']['id'];

        $this->patchJson('/api/v1/spa/appointments/'.$appointment['id'].'/status', [
            'status' => 'checked_in',
        ])->assertOk()->assertJsonPath('data.queue_entry.id', $queueId);

        $this->patchJson('/api/v1/spa/queue/'.$queueId.'/status', ['status' => 'serving'])
            ->assertOk()->assertJsonPath('data.appointment_status', 'in_progress');
        $this->patchJson('/api/v1/spa/queue/'.$queueId.'/status', ['status' => 'completed'])
            ->assertOk();

        $this->getJson('/api/v1/spa/appointments?branch_id='.$this->branch->id)
            ->assertOk()
            ->assertJsonPath('data.0.status', 'completed');
    }

    public function test_appointment_can_be_rescheduled_with_its_existing_inactive_service(): void
    {
        $service = $this->postJson('/api/v1/spa/services', [
            'branch_id' => $this->branch->id,
            'name' => 'Legacy service',
            'duration_minutes' => 30,
        ])->assertCreated()->json('data');
        $appointment = $this->postJson('/api/v1/spa/appointments', [
            'branch_id' => $this->branch->id,
            'customer_name' => 'Amina',
            'service_id' => $service['id'],
            'starts_at' => now()->addDays(3)->setTime(10, 0)->toDateTimeString(),
        ])->assertCreated()->json('data');

        $this->patchJson('/api/v1/spa/services/'.$service['id'], ['active' => false])
            ->assertOk();
        $rescheduledStart = now()->addDays(4)->setTime(11, 0);
        $this->patchJson('/api/v1/spa/appointments/'.$appointment['id'], [
            'service_id' => $service['id'],
            'starts_at' => $rescheduledStart->toDateTimeString(),
        ])->assertOk()
            ->assertJsonPath('data.service_id', $service['id'])
            ->assertJsonPath('data.starts_at', $rescheduledStart->toIso8601String());
    }

    public function test_service_restricts_bookings_to_assigned_staff(): void
    {
        $assignedStaffId = DB::table('employees')->insertGetId([
            'organization_id' => $this->organization->id,
            'branch_id' => $this->branch->id,
            'employee_code' => 'SPA-ASSIGNED-'.uniqid(),
            'full_name' => 'Assigned Technician',
            'employment_status' => 'active',
            'is_active' => true,
        ]);
        $otherStaffId = DB::table('employees')->insertGetId([
            'organization_id' => $this->organization->id,
            'branch_id' => $this->branch->id,
            'employee_code' => 'SPA-OTHER-'.uniqid(),
            'full_name' => 'Other Technician',
            'employment_status' => 'active',
            'is_active' => true,
        ]);
        $service = $this->postJson('/api/v1/spa/services', [
            'branch_id' => $this->branch->id,
            'name' => 'Nail art',
            'category' => 'Nails',
            'duration_minutes' => 60,
            'staff_ids' => [$assignedStaffId],
        ])->assertCreated()->json('data');

        $payload = [
            'branch_id' => $this->branch->id,
            'customer_name' => 'Amina',
            'service_id' => $service['id'],
            'starts_at' => '2026-12-01 10:00:00',
        ];
        $this->postJson('/api/v1/spa/appointments', [...$payload, 'staff_id' => $otherStaffId])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('staff_id');
        $this->postJson('/api/v1/spa/appointments', [...$payload, 'staff_id' => $assignedStaffId])
            ->assertCreated();
    }

    public function test_staff_schedule_blocks_bookings_outside_hours_and_during_breaks(): void
    {
        $staffId = DB::table('employees')->insertGetId([
            'organization_id' => $this->organization->id,
            'branch_id' => $this->branch->id,
            'employee_code' => 'SPA-SCHEDULE-'.uniqid(),
            'full_name' => 'Scheduled Technician',
            'employment_status' => 'active',
            'is_active' => true,
        ]);
        $schedule = [];
        for ($day = 0; $day < 7; $day++) {
            $schedule[] = [
                'day_of_week' => $day,
                'is_working' => $day >= 1 && $day <= 5,
                'start_time' => '09:00',
                'end_time' => '17:00',
                'break_start' => '12:00',
                'break_end' => '13:00',
            ];
        }

        $this->putJson('/api/v1/spa/staff/'.$staffId.'/schedule', [
            'branch_id' => $this->branch->id,
            'schedule' => $schedule,
        ])->assertOk()->assertJsonPath('data.configured', true);

        $appointmentStart = now()->next(Carbon::TUESDAY)->setTime(10, 0);
        $service = $this->postJson('/api/v1/spa/services', [
            'branch_id' => $this->branch->id,
            'name' => 'Scheduled haircut',
            'duration_minutes' => 30,
        ])->assertCreated()->json('data');
        $booking = [
            'branch_id' => $this->branch->id,
            'customer_name' => 'Amina',
            'service_id' => $service['id'],
            'staff_id' => $staffId,
        ];

        $this->postJson('/api/v1/spa/appointments', [
            ...$booking,
            'starts_at' => $appointmentStart->toDateTimeString(),
        ])->assertCreated();

        $conflictingSchedule = array_map(
            fn (array $day) => $day['day_of_week'] === Carbon::TUESDAY
                ? [...$day, 'start_time' => '10:15']
                : $day,
            $schedule,
        );
        $this->putJson('/api/v1/spa/staff/'.$staffId.'/schedule', [
            'branch_id' => $this->branch->id,
            'schedule' => $conflictingSchedule,
        ])->assertUnprocessable()->assertJsonValidationErrors('schedule');

        $this->postJson('/api/v1/spa/appointments', [
            ...$booking,
            'starts_at' => '2026-12-01 12:15:00',
        ])->assertUnprocessable()->assertJsonValidationErrors('starts_at');
        $this->postJson('/api/v1/spa/appointments', [
            ...$booking,
            'starts_at' => '2026-12-01 08:30:00',
        ])->assertUnprocessable()->assertJsonValidationErrors('starts_at');
        $this->postJson('/api/v1/spa/appointments', [
            ...$booking,
            'starts_at' => '2026-12-06 10:00:00',
        ])->assertUnprocessable()->assertJsonValidationErrors('starts_at');
    }

    public function test_queue_reorder_persists_position_and_returns_wait_estimates(): void
    {
        $service = $this->postJson('/api/v1/spa/services', [
            'branch_id' => $this->branch->id,
            'name' => 'Queue service',
            'duration_minutes' => 25,
        ])->assertCreated()->json('data');
        $first = $this->postJson('/api/v1/spa/queue', [
            'branch_id' => $this->branch->id,
            'customer_name' => 'First',
            'service_id' => $service['id'],
        ])->assertCreated()->json('data');
        $second = $this->postJson('/api/v1/spa/queue', [
            'branch_id' => $this->branch->id,
            'customer_name' => 'Second',
            'service_id' => $service['id'],
        ])->assertCreated()->json('data');

        $this->postJson('/api/v1/spa/queue/reorder', [
            'branch_id' => $this->branch->id,
            'order' => [$second['id'], $first['id']],
        ])->assertOk();

        $this->getJson('/api/v1/spa/queue?branch_id='.$this->branch->id)
            ->assertOk()
            ->assertJsonPath('data.0.id', $second['id'])
            ->assertJsonPath('data.0.position', 1)
            ->assertJsonPath('data.0.estimated_wait_minutes', 0)
            ->assertJsonPath('data.1.id', $first['id'])
            ->assertJsonPath('data.1.position', 2)
            ->assertJsonPath('data.1.estimated_wait_minutes', 25);

        $this->postJson('/api/v1/spa/queue/reorder', [
            'branch_id' => $this->branch->id,
            'order' => [$first['id']],
        ])->assertUnprocessable()->assertJsonValidationErrors('order');
    }

    public function test_assigned_staff_are_notified_for_walk_ins_and_upcoming_appointments(): void
    {
        $staffId = DB::table('employees')->insertGetId([
            'organization_id' => $this->organization->id,
            'branch_id' => $this->branch->id,
            'user_id' => $this->admin->id,
            'employee_code' => 'SPA-NOTIFY-'.uniqid(),
            'full_name' => 'Notified Technician',
            'employment_status' => 'active',
            'is_active' => true,
        ]);
        $service = $this->postJson('/api/v1/spa/services', [
            'branch_id' => $this->branch->id,
            'name' => 'Notification service',
            'duration_minutes' => 30,
        ])->assertCreated()->json('data');

        $this->postJson('/api/v1/spa/queue', [
            'branch_id' => $this->branch->id,
            'customer_name' => 'Walk In',
            'service_id' => $service['id'],
            'staff_id' => $staffId,
        ])->assertCreated();
        $this->assertDatabaseHas('in_app_notifications', [
            'user_id' => $this->admin->id,
            'type' => 'spa_activity',
            'title' => 'New walk-in assigned',
        ]);

        $appointment = $this->postJson('/api/v1/spa/appointments', [
            'branch_id' => $this->branch->id,
            'customer_name' => 'Booked Client',
            'service_id' => $service['id'],
            'staff_id' => $staffId,
            'starts_at' => now()->addMinutes(15)->toDateTimeString(),
        ])->assertCreated()->json('data');

        $this->artisan('erp:send-spa-appointment-reminders')->assertExitCode(0);
        $this->assertDatabaseHas('in_app_notifications', [
            'user_id' => $this->admin->id,
            'type' => 'spa_reminder',
            'title' => 'Upcoming appointment',
        ]);
        $this->assertNotNull(DB::table('spa_appointments')->value('reminder_sent_at'));

        $this->patchJson('/api/v1/spa/appointments/'.$appointment['id'], [
            'starts_at' => now()->addMinutes(20)->toDateTimeString(),
        ])->assertOk();
        $this->assertDatabaseHas('spa_appointments', [
            'id' => $appointment['id'],
            'reminder_sent_at' => null,
        ]);
        $this->artisan('erp:send-spa-appointment-reminders')->assertExitCode(0);
        $this->assertSame(2, DB::table('in_app_notifications')
            ->where('user_id', $this->admin->id)
            ->where('type', 'spa_reminder')
            ->count());
    }

    public function test_tenant_and_branch_isolation(): void
    {
        $otherOrg = Organization::query()->create([
            'company_code' => 'SPAOTHER'.uniqid(),
            'org_name' => 'Other SPA',
            'org_email' => 'spa.other.'.uniqid().'@example.test',
            'primary_tel' => '0700000001',
            'org_address' => 'Other Address',
            'is_active' => true,
        ]);
        $otherBranch = Branch::query()->create([
            'organization_id' => $otherOrg->id,
            'branch_code' => 'OTHER',
            'branch_name' => 'Other Branch',
            'branch_type' => 'retail',
            'is_active' => true,
        ]);

        $foreign = DB::table('spa_services')->insertGetId([
            'organization_id' => $otherOrg->id,
            'branch_id' => $otherBranch->id,
            'name' => 'Foreign',
            'category' => 'General',
            'price' => 100,
            'duration_minutes' => 30,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->getJson('/api/v1/spa/services')->assertOk()
            ->assertJsonMissing(['id' => $foreign]);

        $secondBranch = Branch::query()->create([
            'organization_id' => $this->organization->id,
            'branch_code' => 'SECOND',
            'branch_name' => 'Second Branch',
            'branch_type' => 'retail',
            'is_active' => true,
        ]);
        $ownStaffId = DB::table('employees')->insertGetId([
            'organization_id' => $this->organization->id,
            'branch_id' => $this->branch->id,
            'employee_code' => 'SPA-STAFF-'.uniqid(),
            'full_name' => 'Amina Therapist',
            'middle_name' => 'M',
            'job_title' => 'Therapist',
            'phone' => '0712345678',
            'base_salary' => 38500,
            'employment_status' => 'active',
            'is_active' => true,
        ]);
        DB::table('employees')->insert([
            'organization_id' => $this->organization->id,
            'branch_id' => $secondBranch->id,
            'employee_code' => 'SPA-STAFF-'.uniqid(),
            'full_name' => 'Other Therapist',
            'employment_status' => 'active',
            'is_active' => true,
        ]);

        $this->getJson('/api/v1/spa/staff?branch_id='.$this->branch->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $ownStaffId)
            ->assertJsonPath('data.0.full_name', 'Amina Therapist')
            ->assertJsonPath('data.0.middle_name', 'M')
            ->assertJsonPath('data.0.job_title', 'Therapist')
            ->assertJsonPath('data.0.phone', '0712345678')
            ->assertJsonPath('data.0.base_salary', 38500)
            ->assertJsonPath('data.0.shift_id', null);

        $branchUser = $this->branchUser(
            $this->organization,
            (int) $this->branch->id,
            ['spa.services.view', 'spa.services.create', 'spa.resources.view', 'spa.appointments.view', 'spa.queue.view'],
        );
        Sanctum::actingAs($branchUser);

        $this->getJson('/api/v1/spa/services?branch_id='.$secondBranch->id)
            ->assertForbidden();
        $this->postJson('/api/v1/spa/services', [
            'branch_id' => $secondBranch->id,
            'name' => 'Forbidden',
            'duration_minutes' => 30,
        ])->assertForbidden();
    }

    public function test_spa_shop_can_list_products_without_the_inventory_module(): void
    {
        $this->organization->forceFill([
            'deployment_profile' => 'spa_kinyozi',
            'enabled_modules' => config('erp.profiles.spa_kinyozi.modules'),
        ])->save();

        $this->getJson('/api/v1/products')->assertOk();
        $this->getJson('/api/v1/vats')->assertOk();

        $this->getJson('/api/v1/current-stock')
            ->assertForbidden()
            ->assertJsonPath('message', 'This feature is not enabled for your organization.');
    }

    protected function branchUser(Organization $organization, int $branchId, array $permissions): User
    {
        $role = Role::query()->create([
            'role_name' => 'SPA branch role '.uniqid(),
            'scope' => 'branch',
            'organization_id' => $organization->id,
            'is_active' => true,
        ]);
        foreach (Permission::query()->whereIn('permission_code', $permissions)->pluck('id') as $permissionId) {
            DB::table('role_permissions')->insertOrIgnore([
                'role_id' => $role->id,
                'permission_id' => $permissionId,
            ]);
        }
        Cache::forget('role_permission_ids:'.$role->id);

        return User::query()->create([
            'organization_id' => $organization->id,
            'branch_id' => $branchId,
            'role_id' => $role->id,
            'username' => 'spa_branch_'.uniqid(),
            'password' => Hash::make('password'),
            'full_name' => 'SPA Branch Staff',
            'is_admin' => false,
            'is_super_admin' => false,
            'access_scope' => 'branch',
            'is_active' => true,
        ]);
    }
}
