<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Illuminate\Routing\Middleware\ThrottleRequests;

/**
 * Per-route rate limiting.
 *
 * The stock ThrottleRequests keys every `throttle:N,1` route to the same
 * bucket per user id (signed in) or domain|ip (guest), so ordinary browsing
 * consumes the budget of sensitive endpoints such as order placement.
 * Including the route URI gives each route its own bucket while keeping the
 * same per-identity semantics.
 */
class RouteAwareThrottleRequests extends ThrottleRequests
{
    protected function resolveRequestSignature($request)
    {
        $route = $request->route();
        $scope = $route ? $route->uri() : $request->path();

        if ($user = $request->user()) {
            return sha1('u|'.$user->getAuthIdentifier().'|'.$scope);
        }

        return sha1('g|'.$request->ip().'|'.$scope);
    }
}
