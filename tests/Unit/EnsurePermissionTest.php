<?php

namespace Tests\Unit;

use App\Http\Middleware\EnsurePermission;
use App\Models\User;
use App\Services\Auth\UserPermissionService;
use App\Services\Erp\CapabilityGate;
use App\Services\Erp\ErpContext;
use Illuminate\Http\Request;
use Mockery;
use Tests\TestCase;

class EnsurePermissionTest extends TestCase
{
    public function test_individual_report_denial_blocks_broad_permission_alternatives(): void
    {
        [$request, $user, $gate] = $this->permissionContext();
        $this->mock(UserPermissionService::class, function ($mock) use ($user, $gate) {
            $mock->shouldReceive('hasExplicitUserPermissionDenial')
                ->once()
                ->with($user, 'reports.daily_sales.view', $gate)
                ->andReturnTrue();
            $mock->shouldNotReceive('hasPermission');
        });

        $nextCalled = false;
        $response = app(EnsurePermission::class)->handle(
            $request,
            function () use (&$nextCalled) {
                $nextCalled = true;

                return response()->json(['ok' => true]);
            },
            'reports.view|sales.view|reports.daily_sales.view',
        );

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('reports.daily_sales.view', $response->getData(true)['permission']);
        $this->assertFalse($nextCalled);
    }

    public function test_individual_report_grant_still_works_without_a_specific_denial(): void
    {
        [$request, $user, $gate] = $this->permissionContext();
        $this->mock(UserPermissionService::class, function ($mock) use ($user, $gate) {
            $mock->shouldReceive('hasExplicitUserPermissionDenial')
                ->once()
                ->with($user, 'reports.daily_sales.view', $gate)
                ->andReturnFalse();
            $mock->shouldReceive('hasPermission')
                ->once()
                ->with($user, 'reports.view', $gate)
                ->andReturnFalse();
            $mock->shouldReceive('hasPermission')
                ->once()
                ->with($user, 'reports.daily_sales.view', $gate)
                ->andReturnTrue();
        });

        $nextCalled = false;
        $response = app(EnsurePermission::class)->handle(
            $request,
            function () use (&$nextCalled) {
                $nextCalled = true;

                return response()->json(['ok' => true]);
            },
            'reports.view|reports.daily_sales.view',
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($nextCalled);
    }

    /** @return array{Request, User, CapabilityGate} */
    private function permissionContext(): array
    {
        $request = Request::create('/api/v1/reports/daily-sales', 'GET');
        $user = new User;
        $user->forceFill(['id' => 42, 'is_admin' => false, 'is_super_admin' => false]);
        $request->setUserResolver(static fn () => $user);
        $gate = Mockery::mock(CapabilityGate::class);

        $this->mock(ErpContext::class, function ($mock) use ($request, $gate) {
            $mock->shouldReceive('gateForRequest')->once()->with($request)->andReturn($gate);
        });

        return [$request, $user, $gate];
    }
}
