<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\SanctumTokenResolver;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureMobileOrganizationAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = SanctumTokenResolver::fromRequest($request);
        $loginChannel = (string) ($token?->login_channel ?? '');
        if (! in_array($loginChannel, ['mobile', 'centrix_as_mobile'], true)) {
            return $next($request);
        }

        $user = $request->user() ?? $token?->tokenable;
        if (! $user instanceof User || ! (bool) $user->is_admin) {
            return response()->json([
                'message' => 'Organization administrator access required.',
                'code' => 'mobile_admin_required',
            ], 403);
        }

        return $next($request);
    }
}
