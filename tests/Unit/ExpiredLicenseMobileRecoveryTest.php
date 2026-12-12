<?php

namespace Tests\Unit;

use App\Http\Middleware\EnsureOrganizationLicenseActive;
use App\Models\Organization;
use App\Models\User;
use App\Services\Auth\UserLoginChannelService;
use App\Services\Platform\OrganizationLicenseService;
use App\Support\SanctumTokenResolver;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Mockery;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class ExpiredLicenseMobileRecoveryTest extends TestCase
{
    public function test_centrix_as_mobile_can_reach_capabilities_and_admin_payment_recovery(): void
    {
        foreach ([
            ['/api/v1/erp/capabilities', false, []],
            ['/api/v1/erp/organization/billing', true, ['payment_options' => '1']],
            ['/api/v1/erp/organization/licence/stk', true, []],
            ['/api/v1/erp/organization/licence/status', true, []],
        ] as [$path, $isAdmin, $query]) {
            $request = $this->request($path, $isAdmin, $query, UserLoginChannelService::CENTRIX_AS_MOBILE);
            $middleware = new EnsureOrganizationLicenseActive($this->expiredLicenses());
            $reachedController = false;

            $response = $middleware->handle($request, function () use (&$reachedController): Response {
                $reachedController = true;

                return response()->json(['reached' => true]);
            });

            $this->assertTrue($reachedController, $path);
            $this->assertSame(200, $response->getStatusCode(), $path);
        }
    }

    public function test_expired_payment_recovery_is_not_available_to_other_channels_or_non_admins(): void
    {
        foreach ([
            [
                '/api/v1/erp/capabilities',
                true,
                [],
                UserLoginChannelService::BACKOFFICE,
            ],
            [
                '/api/v1/erp/organization/billing',
                false,
                ['payment_options' => '1'],
                UserLoginChannelService::CENTRIX_AS_MOBILE,
            ],
            [
                '/api/v1/erp/organization/billing',
                true,
                [],
                UserLoginChannelService::CENTRIX_AS_MOBILE,
            ],
        ] as [$path, $isAdmin, $query, $channel]) {
            $request = $this->request($path, $isAdmin, $query, $channel);
            $middleware = new EnsureOrganizationLicenseActive($this->expiredLicenses());

            try {
                $middleware->handle($request, fn (): Response => response()->noContent());
                $this->fail("Expected expired licence gate for {$path}.");
            } catch (HttpResponseException $exception) {
                $this->assertSame(403, $exception->getResponse()->getStatusCode());
                $this->assertSame(
                    'organization_license_expired',
                    json_decode($exception->getResponse()->getContent(), true)['code'],
                );
            }
        }
    }

    private function request(
        string $path,
        bool $isAdmin,
        array $query,
        ?string $loginChannel,
    ): Request {
        $organization = new Organization;
        $user = new User;
        $user->is_admin = $isAdmin;
        $user->is_super_admin = false;
        $user->setRelation('organization', $organization);

        $request = Request::create($path, 'GET', $query);
        $request->setUserResolver(fn () => $user);
        if ($loginChannel !== null) {
            $token = new PersonalAccessToken;
            $token->login_channel = $loginChannel;
            $request->attributes->set(SanctumTokenResolver::ATTR, $token);
        }

        return $request;
    }

    private function expiredLicenses(): OrganizationLicenseService
    {
        $license = ['status' => 'expired'];
        $licenses = Mockery::mock(OrganizationLicenseService::class);
        $licenses->shouldReceive('resolveForOrganization')->once()->andReturn($license);
        $licenses->shouldReceive('accessMode')->once()->with($license)->andReturn('expired');
        $licenses
            ->shouldReceive('blocksUnpaidAccess')
            ->with($license)
            ->zeroOrMoreTimes()
            ->andReturnTrue();

        return $licenses;
    }
}
