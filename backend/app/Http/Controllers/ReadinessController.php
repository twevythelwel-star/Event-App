<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Readiness;
use Illuminate\Http\JsonResponse;

/**
 * Readiness probe for load balancers and uptime monitors: 200 while the
 * instance can serve traffic ("ok" or "degraded"), 503 when the database
 * or cache is unreachable. Liveness stays at /up.
 */
class ReadinessController extends Controller
{
    public function __invoke(Readiness $readiness): JsonResponse
    {
        $report = $readiness->report();

        return response()->json($report, $report['status'] === 'down' ? 503 : 200, [
            'Cache-Control' => 'no-store',
        ]);
    }
}
