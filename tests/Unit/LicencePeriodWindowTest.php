<?php

namespace Tests\Unit;

use App\Models\PlatformPlan;
use App\Models\PlatformSubscription;
use App\Services\Platform\OrganizationLicenseService;
use Carbon\Carbon;
use Tests\TestCase;

class LicencePeriodWindowTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_licence_opens_and_closes_on_the_hour(): void
    {
        $service = app(OrganizationLicenseService::class);
        $sub = new PlatformSubscription([
            'status' => 'active',
            'current_period_start' => '2026-10-10 14:00:00',
            'current_period_end' => '2026-10-10 15:00:00',
        ]);

        Carbon::setTestNow('2026-10-10 13:30:00');
        $before = $service->periodWindow($sub);
        $this->assertSame('scheduled', $before['status']);

        Carbon::setTestNow('2026-10-10 14:30:00');
        $open = $service->periodWindow($sub);
        $this->assertSame('active', $open['status']);
        $this->assertGreaterThan(0, $open['seconds_remaining']);

        Carbon::setTestNow('2026-10-10 15:00:00');
        $closed = $service->periodWindow($sub);
        $this->assertSame('expired', $closed['status']);
        $this->assertLessThanOrEqual(0, $closed['seconds_remaining']);
    }

    public function test_restoring_a_revoked_licence_follows_the_end_hour(): void
    {
        $service = app(OrganizationLicenseService::class);
        $sub = new PlatformSubscription([
            'status' => 'cancelled',
            'is_trial' => false,
            'current_period_end' => '2026-10-10 18:00:00',
        ]);

        Carbon::setTestNow('2026-10-10 17:00:00');
        $this->assertSame('active', $service->restoredStatus($sub));

        Carbon::setTestNow('2026-10-10 18:00:00');
        $this->assertSame('expired', $service->restoredStatus($sub));
    }

    public function test_plan_grace_period_keeps_access_until_its_exact_end(): void
    {
        $service = app(OrganizationLicenseService::class);
        $plan = new PlatformPlan(['grace_period_days' => 3]);
        $sub = new PlatformSubscription([
            'status' => 'active',
            'is_trial' => false,
            'current_period_end' => '2026-10-10 15:00:00',
        ]);
        $sub->setRelation('plan', $plan);

        Carbon::setTestNow('2026-10-10 15:00:00');
        $atDueTime = $service->periodWindow($sub);
        $this->assertSame('past_due', $atDueTime['status']);
        $this->assertTrue($atDueTime['in_grace_period']);

        Carbon::setTestNow('2026-10-11 15:00:00');
        $duringGrace = $service->periodWindow($sub);
        $this->assertLessThan(0, $duringGrace['days_remaining']);
        $this->assertTrue(Carbon::parse($duringGrace['grace_ends_at'])->equalTo(
            Carbon::parse('2026-10-13 15:00:00'),
        ));
        $this->assertFalse($service->isExpired($duringGrace));

        Carbon::setTestNow('2026-10-13 15:00:00');
        $afterGrace = $service->periodWindow($sub);
        $this->assertSame('expired', $afterGrace['status']);
        $this->assertFalse($afterGrace['in_grace_period']);
        $this->assertTrue($service->isExpired($afterGrace));
    }

    public function test_plan_grace_period_does_not_apply_to_cancelled_subscriptions(): void
    {
        $service = app(OrganizationLicenseService::class);
        $plan = new PlatformPlan(['grace_period_days' => 3]);
        $sub = new PlatformSubscription([
            'status' => 'cancelled',
            'is_trial' => false,
            'current_period_end' => '2026-10-10 15:00:00',
        ]);
        $sub->setRelation('plan', $plan);

        Carbon::setTestNow('2026-10-11 10:00:00');
        $window = $service->periodWindow($sub);

        $this->assertSame('expired', $window['status']);
        $this->assertFalse($window['in_grace_period']);
    }
}
