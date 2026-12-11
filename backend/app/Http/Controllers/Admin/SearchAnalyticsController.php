<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Discovery\EventSearchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Discovery search analytics for administrators (inside the admin console's permission-scoped routes).
 */
class SearchAnalyticsController extends Controller
{
    /** Search analytics for administrators: top terms, zero-result queries, totals. */
    public function index(Request $request): JsonResponse
    {
        $days = min(365, max(1, (int) $request->query('days', 30)));

        return response()->json(app(EventSearchService::class)->analytics($days));
    }
}
