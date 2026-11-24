<?php

namespace App\Http\Middleware;

use App\Services\Erp\ErpContext;
use App\Services\Erp\FloatSessionValidator;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTillFloatWorkflowEnabled
{
    public function __construct(protected ErpContext $erp) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $gate = $this->erp->gateForRequest($request);
        if (! $gate->enabled('sales.pos') && ! FloatSessionValidator::forUser($user)->tillFloatEnabled()) {
            return response()->json([
                'message' => 'Till operations are not enabled for this organization.',
            ], 403);
        }

        $request->attributes->set('erp_gate', $gate);

        return $next($request);
    }
}
