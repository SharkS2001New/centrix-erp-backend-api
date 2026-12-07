<?php

namespace Tests\Feature;

use App\Models\AttendanceBranchPremises;
use App\Models\AttendanceMobileDevice;
use App\Models\Employee;
use App\Models\Organization;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class CompanyMobileAttendanceTest extends TestCase
{
    use RefreshesErpDatabase;

    /** @return array{0: Organization, 1: User} */
    protected function enableCompanyMobileAttendance(): array
    {
        $org = Organization::where('company_code', 'DEMO')->firstOrFail();
        $admin = User::where('organization_id', $org->id)->firstOrFail();
        $settings = $org->module_settings ?? [];
        $settings['hr_payroll']['attendance_capture_mode'] = 'company_mobile';
        $settings['hr_payroll']['company_premises_latitude'] = -1.2921;
        $settings['hr_payroll']['company_premises_longitude'] = 36.8219;
        $org->update(['module_settings' => $settings]);

        AttendanceBranchPremises::query()->updateOrCreate(
            [
                'organization_id' => $org->id,
                'branch_id' => $admin->branch_id,
            ],
            [
                'latitude' => -1.2921,
                'longitude' => 36.8219,
                'radius_metres' => 5,
                'updated_by' => $admin->id,
            ],
        );

        return [$org, $admin];
    }

    /** @return array{pairing_code: string, device_secret: string} */
    protected function registerAndClaimDevice(User $admin, string $deviceIdentifier): array
    {
        Sanctum::actingAs($admin);

        $register = $this->postJson('/api/v1/attendance-mobile-devices', [
            'device_identifier' => $deviceIdentifier,
            'branch_id' => $admin->branch_id,
            'platform' => 'android',
        ])->assertCreated();

        $pairingCode = $register->json('pairing_code');
        $this->assertNotEmpty($pairingCode);

        $claim = $this->postJson('/api/v1/company-mobile-attendance/claim', [
            'company_code' => 'DEMO',
            'device_identifier' => $deviceIdentifier,
            'pairing_code' => $pairingCode,
        ])->assertOk();

        $secret = $claim->json('device_secret');
        $this->assertNotEmpty($secret);

        return [
            'pairing_code' => $pairingCode,
            'device_secret' => $secret,
        ];
    }

    public function test_device_status_requires_registration_for_attendance_phone(): void
    {
        $this->enableCompanyMobileAttendance();

        $this->getJson('/api/v1/company-mobile-attendance/device-status?company_code=DEMO&device_identifier=android:test-device')
            ->assertOk()
            ->assertJsonPath('feature_enabled', true)
            ->assertJsonPath('device_registered', false)
            ->assertJsonPath('attendance_phone', false)
            ->assertJsonPath('claim_required', false);
    }

    public function test_device_status_matches_registration_without_platform_prefix(): void
    {
        [, $admin] = $this->enableCompanyMobileAttendance();

        Sanctum::actingAs($admin);

        $this->postJson('/api/v1/attendance-mobile-devices', [
                'device_identifier' => 'ap3a.240905.015.a2',
                'branch_id' => $admin->branch_id,
                'platform' => 'android',
            ])
            ->assertCreated()
            ->assertJsonPath('pairing_pending', true)
            ->assertJsonStructure(['pairing_code', 'pairing_code_expires_at']);

        $this->getJson('/api/v1/company-mobile-attendance/device-status?company_code=DEMO&device_identifier=android:ap3a.240905.015.a2')
            ->assertOk()
            ->assertJsonPath('device_registered', true)
            ->assertJsonPath('claim_required', true)
            ->assertJsonPath('attendance_phone', false)
            ->assertJsonPath('pairing_pending', true);
    }

    public function test_claim_issues_secret_and_unlocks_attendance_phone(): void
    {
        [, $admin] = $this->enableCompanyMobileAttendance();
        $this->registerAndClaimDevice($admin, 'android:claim-test-device-01');

        $this->getJson('/api/v1/company-mobile-attendance/device-status?company_code=DEMO&device_identifier=android:claim-test-device-01')
            ->assertOk()
            ->assertJsonPath('device_registered', true)
            ->assertJsonPath('secret_bound', true)
            ->assertJsonPath('claim_required', false)
            ->assertJsonPath('attendance_phone', true);

        $device = AttendanceMobileDevice::query()
            ->where('device_identifier', 'android:claim-test-device-01')
            ->firstOrFail();
        $this->assertNotNull($device->device_secret_hash);
        $this->assertNull($device->pairing_code_hash);
    }

    public function test_employee_search_requires_secret_after_claim(): void
    {
        [, $admin] = $this->enableCompanyMobileAttendance();
        $claimed = $this->registerAndClaimDevice($admin, 'android:search-secret-device');

        $this->getJson('/api/v1/company-mobile-attendance/employees?company_code=DEMO&device_identifier=android:search-secret-device&q=stephen')
            ->assertStatus(422)
            ->assertJsonPath('message', 'Device secret is required for this attendance phone.');

        $this->withHeader('X-Device-Secret', 'totally-wrong-secret')
            ->getJson('/api/v1/company-mobile-attendance/employees?company_code=DEMO&device_identifier=android:search-secret-device&q=stephen')
            ->assertStatus(422)
            ->assertJsonPath('message', 'Device secret is invalid for this attendance phone.');

        $this->withHeader('X-Device-Secret', $claimed['device_secret'])
            ->getJson('/api/v1/company-mobile-attendance/employees?company_code=DEMO&device_identifier=android:search-secret-device&q=stephen')
            ->assertOk();
    }

    public function test_employee_search_blocked_until_pairing_claimed(): void
    {
        [, $admin] = $this->enableCompanyMobileAttendance();

        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/attendance-mobile-devices', [
            'device_identifier' => 'android:pending-pair-device',
            'branch_id' => $admin->branch_id,
            'platform' => 'android',
        ])->assertCreated();

        $this->getJson('/api/v1/company-mobile-attendance/employees?company_code=DEMO&device_identifier=android:pending-pair-device&q=stephen')
            ->assertStatus(422)
            ->assertJsonPath('message', 'Complete device pairing on this phone before marking attendance.');
    }

    public function test_employee_search_requires_three_characters(): void
    {
        [, $admin] = $this->enableCompanyMobileAttendance();
        $claimed = $this->registerAndClaimDevice($admin, 'android:search-test-device');

        $this->withHeader('X-Device-Secret', $claimed['device_secret'])
            ->getJson('/api/v1/company-mobile-attendance/employees?company_code=DEMO&device_identifier=android:search-test-device&q=ab')
            ->assertStatus(422)
            ->assertJsonPath('message', 'Enter at least 3 characters to search employees.');
    }

    public function test_employee_search_finds_active_employee_case_insensitively(): void
    {
        [$org, $admin] = $this->enableCompanyMobileAttendance();
        $claimed = $this->registerAndClaimDevice($admin, 'android:search-test-device');

        $departmentId = Employee::query()->where('organization_id', $org->id)->value('department_id');
        $positionId = Employee::query()->where('organization_id', $org->id)->value('position_id');

        Employee::query()->create([
            'organization_id' => $org->id,
            'branch_id' => $admin->branch_id,
            'department_id' => $departmentId,
            'position_id' => $positionId,
            'employee_code' => 'EMP#STEPHEN',
            'payroll_number' => 'EMP#STEPHEN',
            'first_name' => 'Stephen',
            'last_name' => 'Kariuki',
            'full_name' => 'Stephen Kariuki',
            'employment_status' => 'active',
            'employment_type' => 'permanent',
            'pay_frequency' => 'monthly',
            'hire_date' => now()->toDateString(),
            'base_salary' => 45000,
            'country' => 'Kenya',
            'is_active' => true,
        ]);

        $this->withHeader('X-Device-Secret', $claimed['device_secret'])
            ->getJson('/api/v1/company-mobile-attendance/employees?company_code=DEMO&device_identifier=android:search-test-device&q=stephen')
            ->assertOk()
            ->assertJsonPath('data.0.full_name', 'Stephen Kariuki');
    }

    public function test_employee_search_matches_name_prefix_when_query_is_misspelled(): void
    {
        [$org, $admin] = $this->enableCompanyMobileAttendance();
        $claimed = $this->registerAndClaimDevice($admin, 'android:search-test-device');

        $departmentId = Employee::query()->where('organization_id', $org->id)->value('department_id');
        $positionId = Employee::query()->where('organization_id', $org->id)->value('position_id');

        Employee::query()->create([
            'organization_id' => $org->id,
            'branch_id' => $admin->branch_id,
            'department_id' => $departmentId,
            'position_id' => $positionId,
            'employee_code' => 'EMP#STEPHEN',
            'payroll_number' => 'EMP#STEPHEN',
            'first_name' => 'Stephen',
            'last_name' => 'Kariuki',
            'full_name' => 'Stephen Kariuki',
            'employment_status' => 'active',
            'employment_type' => 'permanent',
            'pay_frequency' => 'monthly',
            'hire_date' => now()->toDateString(),
            'base_salary' => 45000,
            'country' => 'Kenya',
            'is_active' => true,
        ]);

        $this->withHeader('X-Device-Secret', $claimed['device_secret'])
            ->getJson('/api/v1/company-mobile-attendance/employees?company_code=DEMO&device_identifier=android:search-test-device&q=karuku')
            ->assertOk()
            ->assertJsonPath('data.0.full_name', 'Stephen Kariuki');
    }

    public function test_legacy_unbound_device_still_works_without_secret(): void
    {
        [, $admin] = $this->enableCompanyMobileAttendance();

        AttendanceMobileDevice::query()->create([
            'organization_id' => $admin->organization_id,
            'branch_id' => $admin->branch_id,
            'device_identifier' => 'android:legacy-unbound-01',
            'platform' => 'android',
            'is_active' => true,
            'registered_by' => $admin->id,
        ]);

        $this->getJson('/api/v1/company-mobile-attendance/device-status?company_code=DEMO&device_identifier=android:legacy-unbound-01')
            ->assertOk()
            ->assertJsonPath('attendance_phone', true)
            ->assertJsonPath('secret_bound', false)
            ->assertJsonPath('claim_required', false);

        $this->getJson('/api/v1/company-mobile-attendance/employees?company_code=DEMO&device_identifier=android:legacy-unbound-01&q=ab')
            ->assertStatus(422)
            ->assertJsonPath('message', 'Enter at least 3 characters to search employees.');
    }

    public function test_reissue_pairing_invalidates_existing_secret(): void
    {
        [, $admin] = $this->enableCompanyMobileAttendance();
        $claimed = $this->registerAndClaimDevice($admin, 'android:reissue-device-01');

        $device = AttendanceMobileDevice::query()
            ->where('device_identifier', 'android:reissue-device-01')
            ->firstOrFail();

        Sanctum::actingAs($admin);
        $reissue = $this->postJson("/api/v1/attendance-mobile-devices/{$device->id}/reissue-pairing")
            ->assertOk();

        $this->assertNotEmpty($reissue->json('pairing_code'));

        $this->withHeader('X-Device-Secret', $claimed['device_secret'])
            ->getJson('/api/v1/company-mobile-attendance/employees?company_code=DEMO&device_identifier=android:reissue-device-01&q=abc')
            ->assertStatus(422)
            ->assertJsonPath('message', 'Complete device pairing on this phone before marking attendance.');
    }
}
