<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ReferralService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Referral program endpoints: the caller's code, signup/conversion stats, and
 * the list of users who joined through their code.
 */
class ReferralController extends Controller
{
    /**
     * The caller's referral dashboard.
     */
    public function dashboard(Request $request): JsonResponse
    {
        return response()->json([
            'data' => app(ReferralService::class)->dashboardFor($request->user()),
        ]);
    }

    /**
     * Re-fetch (or lazily create) the caller's referral code.
     */
    public function code(Request $request): JsonResponse
    {
        $service = app(ReferralService::class);

        return response()->json([
            'data' => [
                'code' => $service->codeStringFor($request->user()),
            ],
        ]);
    }
}
