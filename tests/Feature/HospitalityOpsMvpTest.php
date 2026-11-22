<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureOrganizationLicenseActive;
use App\Models\Branch;
use App\Models\HospitalityReservation;
use App\Models\HospitalityRoom;
use App\Models\HospitalityRoomType;
use App\Models\Organization;
use App\Models\User;
use App\Services\Hospitality\HospitalityServices;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class HospitalityOpsMvpTest extends TestCase
{
    use RefreshesErpDatabase;

    protected User $user;

    protected Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([EnsureOrganizationLicenseActive::class]);
        $this->user = User::where('username', 'admin')->firstOrFail();
        $this->org = Organization::query()->findOrFail($this->user->organization_id);
        $modules = $this->org->enabled_modules ?? [];
        $modules['hospitality'] = true;
        $modules['hospitality.backend'] = true;
        $modules['hospitality.dashboard'] = true;
        $modules['hospitality.reports'] = true;
        $this->org->forceFill(['enabled_modules' => $modules])->save();

        $settings = $this->org->module_settings ?? [];
        $hospitality = is_array($settings['hospitality'] ?? null) ? $settings['hospitality'] : [];
        $hospitality['services'] = array_merge(HospitalityServices::DEFAULTS, [
            'rooms' => true,
            'reservations' => true,
            'front_desk' => true,
            'folios' => true,
            'housekeeping' => true,
            'night_audit' => true,
            'room_charge' => true,
        ]);
        $this->org->putModuleSettingsSection('hospitality', $hospitality);

        Sanctum::actingAs($this->user);
    }

    public function test_reservation_check_in_folio_night_audit_checkout_flow(): void
    {
        $type = HospitalityRoomType::query()->create([
            'organization_id' => $this->org->id,
            'code' => 'STD'.random_int(10, 99),
            'name' => 'Standard',
            'base_rate' => 5000,
            'max_occupancy' => 2,
            'is_active' => true,
        ]);
        $room = HospitalityRoom::query()->create([
            'organization_id' => $this->org->id,
            'room_type_id' => $type->id,
            'room_number' => 'T'.random_int(100, 999),
            'floor' => '1',
            'status' => 'vacant',
            'is_active' => true,
        ]);

        $arrival = now()->toDateString();
        $departure = now()->addDay()->toDateString();

        $res = $this->postJson('/api/v1/hospitality/reservations', [
            'guest_name' => 'Test Guest',
            'room_type_id' => $type->id,
            'room_id' => $room->id,
            'arrival_date' => $arrival,
            'departure_date' => $departure,
            'deposit_amount' => 0,
        ])->assertCreated();

        $reservationId = (int) $res->json('reservation.id');
        $this->assertGreaterThan(0, $reservationId);

        $checkIn = $this->postJson('/api/v1/hospitality/front-desk/check-in', [
            'reservation_id' => $reservationId,
            'room_id' => $room->id,
        ])->assertCreated();

        $folioId = (int) $checkIn->json('folio.id');
        $this->assertGreaterThan(0, $folioId);
        $this->assertSame('occupied', $room->fresh()->status);

        $preview = $this->getJson('/api/v1/hospitality/night-audit/preview')
            ->assertOk()
            ->json();
        $this->assertGreaterThanOrEqual(1, (int) ($preview['rooms_count'] ?? 0));
        $this->assertArrayHasKey('manager_flash', $preview);
        $this->assertNotEmpty($preview['manager_flash']['rows'] ?? []);

        $this->postJson('/api/v1/hospitality/night-audit/run', [
            'business_date' => now()->toDateString(),
        ])->assertOk()
            ->assertJsonPath('rooms_posted', 1)
            ->assertJsonStructure(['manager_flash' => ['columns', 'rows']]);

        $folio = $this->getJson("/api/v1/hospitality/folios/{$folioId}")
            ->assertOk()
            ->json('folio');
        $this->assertGreaterThan(0, (float) $folio['balance']);

        $this->postJson("/api/v1/hospitality/folios/{$folioId}/payments", [
            'method_code' => 'CASH',
            'amount' => (float) $folio['balance'],
        ])->assertOk();

        $this->postJson("/api/v1/hospitality/front-desk/folios/{$folioId}/check-out", [])
            ->assertOk();

        $this->assertSame('dirty', $room->fresh()->status);
        $this->assertSame('checked_out', $folioId ? $this->getJson("/api/v1/hospitality/folios/{$folioId}")->json('folio.status') : null);

        $this->getJson('/api/v1/hospitality/dashboard')->assertOk()
            ->assertJsonStructure([
                'rooms',
                'kpis',
                'from_date',
                'to_date',
                'arrivals_today',
                'departures_today',
                'arrivals',
                'departures',
                'open_folios',
                'open_folios_list',
                'fnb_today',
                'fnb_by_outlet',
                'open_checks',
            ]);

        $range = $this->getJson('/api/v1/hospitality/dashboard?from_date=2020-01-01&to_date=2020-01-07')
            ->assertOk()
            ->json();
        $this->assertSame('2020-01-01', $range['from_date']);
        $this->assertSame('2020-01-07', $range['to_date']);
        $this->assertSame(7, (int) $range['period_days']);

        $this->getJson('/api/v1/reports/hospitality-occupancy')->assertOk();
    }

    public function test_dashboard_accepts_from_and_to_date_filters(): void
    {
        $today = $this->getJson('/api/v1/hospitality/dashboard')
            ->assertOk()
            ->json();
        $this->assertSame(now()->toDateString(), $today['from_date']);
        $this->assertSame(now()->toDateString(), $today['to_date']);
        $this->assertSame(1, (int) $today['period_days']);

        $range = $this->getJson('/api/v1/hospitality/dashboard?from_date=2024-06-01&to_date=2024-06-10')
            ->assertOk()
            ->json();
        $this->assertSame('2024-06-01', $range['from_date']);
        $this->assertSame('2024-06-10', $range['to_date']);
        $this->assertSame(10, (int) $range['period_days']);
        $this->assertArrayHasKey('kpis', $range);
        $this->assertArrayHasKey('fnb_today', $range);
    }

    public function test_global_branch_filter_scopes_hospitality_reservations_dashboard_and_reports(): void
    {
        $branchA = Branch::query()->create([
            'organization_id' => $this->org->id,
            'branch_code' => 'HOSP-A-'.uniqid(),
            'branch_name' => 'Hospitality A',
            'is_active' => true,
        ]);
        $branchB = Branch::query()->create([
            'organization_id' => $this->org->id,
            'branch_code' => 'HOSP-B-'.uniqid(),
            'branch_name' => 'Hospitality B',
            'is_active' => true,
        ]);
        $type = HospitalityRoomType::query()->create([
            'organization_id' => $this->org->id,
            'code' => 'BR'.random_int(100, 999),
            'name' => 'Branch room',
            'base_rate' => 100,
            'max_occupancy' => 2,
            'is_active' => true,
        ]);

        foreach ([[$branchA, 'A'], [$branchB, 'B']] as [$branch, $suffix]) {
            $room = HospitalityRoom::query()->create([
                'organization_id' => $this->org->id,
                'branch_id' => $branch->id,
                'room_type_id' => $type->id,
                'room_number' => 'BR-'.$suffix,
                'status' => 'vacant',
                'is_active' => true,
            ]);
            HospitalityReservation::query()->create([
                'organization_id' => $this->org->id,
                'branch_id' => $branch->id,
                'room_type_id' => $type->id,
                'room_id' => $room->id,
                'confirmation_code' => 'HOSP-'.$suffix.'-'.uniqid(),
                'guest_name' => 'Guest '.$suffix,
                'arrival_date' => now()->toDateString(),
                'departure_date' => now()->addDay()->toDateString(),
                'status' => 'booked',
            ]);
        }

        $reservations = $this->getJson('/api/v1/hospitality/reservations?branch_id='.$branchA->id)
            ->assertOk()
            ->json('data');
        $this->assertCount(1, $reservations);
        $this->assertSame('Guest A', $reservations[0]['guest_name']);

        $dashboard = $this->getJson('/api/v1/hospitality/dashboard?branch_id='.$branchA->id)
            ->assertOk()
            ->json();
        $this->assertSame(1, $dashboard['rooms']['total']);
        $this->assertSame(1, $dashboard['arrivals_today']);

        $reportRows = $this->getJson('/api/v1/reports/hospitality-occupancy?branch_id='.$branchA->id)
            ->assertOk()
            ->json('data');
        $this->assertCount(1, $reportRows);
        $this->assertSame('BR-A', $reportRows[0]['room_number']);

        $managerFlashRows = $this->getJson('/api/v1/reports/hospitality-manager-flash?branch_id='.$branchA->id)
            ->assertOk()
            ->json('data');
        $this->assertCount(1, $managerFlashRows);

        $this->user->forceFill([
            'access_scope' => 'branch',
            'branch_id' => $branchA->id,
            'is_admin' => false,
        ])->save();
        Sanctum::actingAs($this->user);

        $limitedUserReservations = $this->getJson('/api/v1/hospitality/reservations?branch_id='.$branchB->id)
            ->assertOk()
            ->json('data');
        $this->assertCount(1, $limitedUserReservations);
        $this->assertSame('Guest A', $limitedUserReservations[0]['guest_name']);
    }

    public function test_front_desk_check_in_without_folios_occupies_room(): void
    {
        $settings = $this->org->module_settings ?? [];
        $hospitality = is_array($settings['hospitality'] ?? null) ? $settings['hospitality'] : [];
        $hospitality['services'] = array_merge(HospitalityServices::DEFAULTS, [
            'rooms' => true,
            'reservations' => true,
            'front_desk' => true,
            'folios' => false,
            'room_charge' => false,
            'night_audit' => false,
        ]);
        $this->org->putModuleSettingsSection('hospitality', $hospitality);

        $type = HospitalityRoomType::query()->create([
            'organization_id' => $this->org->id,
            'code' => 'PAY'.random_int(10, 99),
            'name' => 'Pay Now',
            'base_rate' => 3000,
            'max_occupancy' => 2,
            'is_active' => true,
        ]);
        $room = HospitalityRoom::query()->create([
            'organization_id' => $this->org->id,
            'room_type_id' => $type->id,
            'room_number' => 'P'.random_int(100, 999),
            'floor' => '1',
            'status' => 'vacant',
            'is_active' => true,
        ]);

        $checkIn = $this->postJson('/api/v1/hospitality/front-desk/check-in', [
            'guest_name' => 'Cash Guest',
            'guest_phone' => '0700000000',
            'room_id' => $room->id,
        ])->assertCreated();

        $this->assertNull($checkIn->json('folio'));
        $this->assertSame('Cash Guest', $checkIn->json('occupancy.guest_name'));
        $this->assertSame('occupied', $room->fresh()->status);
        $this->assertSame('Cash Guest', $room->fresh()->guest_name);

        $inHouse = $this->getJson('/api/v1/hospitality/front-desk/in-house')->assertOk()->json('data');
        $this->assertTrue(collect($inHouse)->contains(fn ($row) => ($row['room_id'] ?? null) == $room->id));

        $this->postJson("/api/v1/hospitality/front-desk/rooms/{$room->id}/check-out", [])
            ->assertOk();

        $fresh = $room->fresh();
        $this->assertSame('dirty', $fresh->status);
        $this->assertNull($fresh->guest_name);
    }

    public function test_pos_room_sale_occupies_until_checkout_then_releases(): void
    {
        $modules = $this->org->enabled_modules ?? [];
        $modules['hospitality.bar_pos'] = true;
        $this->org->forceFill(['enabled_modules' => $modules])->save();

        $settings = $this->org->module_settings ?? [];
        $hospitality = is_array($settings['hospitality'] ?? null) ? $settings['hospitality'] : [];
        $hospitality['services'] = array_merge(HospitalityServices::DEFAULTS, [
            'rooms' => true,
            'front_desk' => true,
            'folios' => false,
            'table_pos' => false,
            'room_charge' => false,
        ]);
        $this->org->putModuleSettingsSection('hospitality', $hospitality);

        $type = HospitalityRoomType::query()->create([
            'organization_id' => $this->org->id,
            'code' => 'POS'.random_int(10, 99),
            'name' => 'POS Twin',
            'base_rate' => 4500,
            'max_occupancy' => 2,
            'is_active' => true,
        ]);
        $room = HospitalityRoom::query()->create([
            'organization_id' => $this->org->id,
            'room_type_id' => $type->id,
            'room_number' => 'R'.random_int(100, 999),
            'floor' => '2',
            'status' => 'vacant',
            'is_active' => true,
        ]);

        $rooms = $this->getJson('/api/v1/hospitality/pos/rooms')->assertOk()->json('data');
        $this->assertTrue(collect($rooms)->contains(fn ($r) => (int) $r['id'] === (int) $room->id));

        $checkout = now()->addDays(2)->setTime(10, 0)->toIso8601String();
        $checkId = (int) $this->postJson('/api/v1/hospitality/pos/checks', [
            'room_id' => $room->id,
            'nights' => 2,
            'checkout_at' => $checkout,
            'guest_name' => 'Walk-in Guest',
        ])
            ->assertCreated()
            ->assertJsonPath('check.guest_name', 'Walk-in Guest')
            ->json('check.id');

        $this->assertSame('occupied', $room->fresh()->status);

        $afterAdd = collect($this->getJson('/api/v1/hospitality/pos/rooms')->assertOk()->json('data'));
        $this->assertFalse($afterAdd->contains(fn ($r) => (int) $r['id'] === (int) $room->id));

        $this->postJson("/api/v1/hospitality/pos/checks/{$checkId}/settle", [
            'payments' => [['method_code' => 'CASH', 'amount' => 9000]],
        ])->assertOk();

        $fresh = $room->fresh();
        $this->assertSame('occupied', $fresh->status);
        $this->assertSame('Walk-in Guest', $fresh->guest_name);
        $this->assertNotNull($fresh->expected_checkout_at);

        $listed = collect($this->getJson('/api/v1/hospitality/rooms?per_page=200')->assertOk()->json('data'));
        $row = $listed->first(fn ($r) => (int) $r['id'] === (int) $room->id);
        $this->assertSame('pos_room_sale', $row['occupancy_source'] ?? null);
        $this->assertFalse($row['pos_sellable'] ?? true);

        $this->putJson("/api/v1/hospitality/rooms/{$room->id}", ['status' => 'vacant'])
            ->assertUnprocessable();

        $inHouse = collect($this->getJson('/api/v1/hospitality/front-desk/in-house')->assertOk()->json('data'));
        $this->assertTrue($inHouse->contains(fn ($r) => (int) ($r['room_id'] ?? 0) === (int) $room->id));

        $released = app(\App\Services\Hospitality\HospitalityPosRoomSaleService::class)
            ->releaseExpiredStays(now()->addDays(3));
        $this->assertGreaterThanOrEqual(1, $released['released']);
        $this->assertSame('vacant', $room->fresh()->status);
        $this->assertNull($room->fresh()->guest_name);

        $afterRelease = collect($this->getJson('/api/v1/hospitality/pos/rooms')->assertOk()->json('data'));
        $this->assertTrue($afterRelease->contains(fn ($r) => (int) $r['id'] === (int) $room->id));
    }

    public function test_removing_unpaid_pos_room_stay_makes_room_sellable_again(): void
    {
        $modules = $this->org->enabled_modules ?? [];
        $modules['hospitality.bar_pos'] = true;
        $this->org->forceFill(['enabled_modules' => $modules])->save();

        $settings = $this->org->module_settings ?? [];
        $hospitality = is_array($settings['hospitality'] ?? null) ? $settings['hospitality'] : [];
        $hospitality['services'] = array_merge(HospitalityServices::DEFAULTS, [
            'rooms' => true,
            'front_desk' => true,
            'folios' => false,
            'table_pos' => false,
            'room_charge' => false,
        ]);
        $this->org->putModuleSettingsSection('hospitality', $hospitality);

        $type = HospitalityRoomType::query()->create([
            'organization_id' => $this->org->id,
            'code' => 'CXL'.random_int(10, 99),
            'name' => 'Cancel Twin',
            'base_rate' => 3200,
            'max_occupancy' => 2,
            'is_active' => true,
        ]);
        $room = HospitalityRoom::query()->create([
            'organization_id' => $this->org->id,
            'room_type_id' => $type->id,
            'room_number' => 'C'.random_int(100, 999),
            'floor' => '1',
            'status' => 'vacant',
            'is_active' => true,
        ]);

        $checkout = now()->addDays(1)->setTime(10, 0)->toIso8601String();
        $opened = $this->postJson('/api/v1/hospitality/pos/checks', [
            'room_id' => $room->id,
            'nights' => 1,
            'checkout_at' => $checkout,
            'guest_name' => 'Walk-in',
        ])->assertCreated()->json('check');

        $this->assertSame('occupied', $room->fresh()->status);
        $this->assertSame((int) $opened['id'], (int) $room->fresh()->sold_check_id);

        $lineId = (int) ($opened['lines'][0]['id'] ?? 0);
        $this->assertGreaterThan(0, $lineId);

        $this->deleteJson("/api/v1/hospitality/pos/checks/{$opened['id']}/lines/{$lineId}")
            ->assertOk();

        $this->assertSame('vacant', $room->fresh()->status);
        $this->assertNull($room->fresh()->sold_check_id);

        $afterRemove = collect($this->getJson('/api/v1/hospitality/pos/rooms')->assertOk()->json('data'));
        $this->assertTrue($afterRemove->contains(fn ($r) => (int) $r['id'] === (int) $room->id));
    }

    public function test_backoffice_bulk_creates_vacant_rooms_and_rejects_occupied_status(): void
    {
        $type = HospitalityRoomType::query()->create([
            'organization_id' => $this->org->id,
            'code' => 'BLK'.random_int(10, 99),
            'name' => 'Bulk',
            'base_rate' => 2500,
            'max_occupancy' => 2,
            'is_active' => true,
        ]);
        $start = 'B'.random_int(200, 700);

        $created = $this->postJson('/api/v1/hospitality/rooms/bulk', [
            'room_type_id' => $type->id,
            'start_number' => $start,
            'count' => 3,
            'floor' => '3',
        ])->assertCreated()->json('data');

        $this->assertCount(3, $created);
        $this->assertSame('vacant', $created[0]['status']);
        $this->assertTrue($created[0]['pos_sellable']);

        $this->postJson('/api/v1/hospitality/rooms', [
            'room_type_id' => $type->id,
            'room_number' => 'OCC'.random_int(100, 999),
            'status' => 'occupied',
        ])->assertUnprocessable();
    }

    public function test_eod_cashier_report_includes_pos_room_sales_by_cashier(): void
    {
        $modules = $this->org->enabled_modules ?? [];
        $modules['hospitality.bar_pos'] = true;
        $this->org->forceFill(['enabled_modules' => $modules])->save();

        $settings = $this->org->module_settings ?? [];
        $hospitality = is_array($settings['hospitality'] ?? null) ? $settings['hospitality'] : [];
        $hospitality['services'] = array_merge(HospitalityServices::DEFAULTS, [
            'rooms' => true,
            'front_desk' => true,
            'folios' => false,
            'table_pos' => false,
            'room_charge' => false,
        ]);
        $this->org->putModuleSettingsSection('hospitality', $hospitality);

        $type = HospitalityRoomType::query()->create([
            'organization_id' => $this->org->id,
            'code' => 'EOD'.random_int(10, 99),
            'name' => 'EOD Twin',
            'base_rate' => 5000,
            'max_occupancy' => 2,
            'is_active' => true,
        ]);
        $room = HospitalityRoom::query()->create([
            'organization_id' => $this->org->id,
            'room_type_id' => $type->id,
            'room_number' => 'E'.random_int(100, 999),
            'floor' => '1',
            'status' => 'vacant',
            'is_active' => true,
        ]);

        $checkout = now()->addDays(2)->setTime(10, 0)->toIso8601String();
        $checkId = (int) $this->postJson('/api/v1/hospitality/pos/checks', [
            'room_id' => $room->id,
            'nights' => 2,
            'checkout_at' => $checkout,
            'guest_name' => 'EOD Guest',
        ])->assertCreated()->json('check.id');

        $this->postJson("/api/v1/hospitality/pos/checks/{$checkId}/settle", [
            'payments' => [['method_code' => 'CASH', 'amount' => 10000]],
        ])->assertOk();

        $today = now()->toDateString();
        $service = app(\App\Services\Hospitality\HospitalityReportService::class);
        $eod = $service->run($this->org, 'hospitality-eod-cashier', $today, $today);

        $this->assertNotEmpty($eod['columns']);
        $keys = array_column($eod['columns'], 'key');
        $this->assertContains('room_sales', $keys);
        $this->assertContains('room_nights', $keys);
        $this->assertContains('room_stays', $keys);

        $cashierRow = collect($eod['rows'])->first(fn ($row) => (int) ($row['cashier_id'] ?? 0) === (int) $this->user->id);
        $this->assertNotNull($cashierRow, 'Settling cashier should appear on EOD report.');
        $this->assertSame(10000.0, (float) $cashierRow['room_sales']);
        $this->assertSame(2.0, (float) $cashierRow['room_nights']);
        $this->assertSame(1, (int) $cashierRow['room_stays']);
        $this->assertSame(1, (int) $cashierRow['room_checks']);
        $this->assertSame(0.0, (float) $cashierRow['fnb_sales']);

        $this->getJson('/api/v1/reports/hospitality-eod-cashier?from='.$today.'&to='.$today)
            ->assertOk()
            ->assertJsonPath('data.0.room_sales', 10000)
            ->assertJsonPath('data.0.room_nights', 2);

        $this->getJson('/api/v1/reports/hospitality-eod-report?sale_date='.$today)
            ->assertOk()
            ->assertJsonPath('summary.room_sales', 10000)
            ->assertJsonPath('summary.room_nights', 2)
            ->assertJsonPath('summary.transactions', 1)
            ->assertJsonStructure([
                'summary',
                'payments',
                'payment_lines',
                'cashiers',
            ]);
    }
}
