<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gates Agent Management routes behind the agents-enabled setting.
 */
class EnsureAgentsEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! agentsEnabled()) {
            abort(403, 'Agent management is disabled. Enable it in Settings (agents-enabled).');
        }

        return $next($request);
    }
}
