<?php

namespace App\Http\Middleware;

use App\Services\Auth\UserPermissionService;
use App\Services\Erp\ErpContext;
use App\Services\Auth\UserLoginChannelService;
use App\Support\SanctumTokenResolver;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePermission
{
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $service = app(UserPermissionService::class);
        $gate = app(ErpContext::class)->gateForRequest($request);
        $codes = str_contains($permission, '|')
            ? array_map('trim', explode('|', $permission))
            : [$permission];

        foreach ($codes as $code) {
            if ($service->hasPermission($user, $code, $gate)) {
                return $next($request);
            }
            $mobileCardPermission = match ($code) {
                'catalogue.products.create' => 'centrix_as_mobile.products_card.create',
                'catalogue.products.edit' => 'centrix_as_mobile.products_card.edit',
                'catalogue.products.delete' => 'centrix_as_mobile.products_card.delete',
                default => null,
            };
            if ($mobileCardPermission !== null) {
                $token = SanctumTokenResolver::fromRequest($request);
                if (
                    $token !== null
                    && $token->login_channel === UserLoginChannelService::CENTRIX_AS_MOBILE
                    && $service->hasPermission($user, $mobileCardPermission, $gate)
                ) {
                    return $next($request);
                }
            }
        }

        return response()->json([
            'message' => 'You do not have permission to perform this action.',
            'permission' => $permission,
        ], 403);
    }
}
