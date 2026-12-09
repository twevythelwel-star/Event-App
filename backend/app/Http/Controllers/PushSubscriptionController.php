<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\StorePushSubscriptionRequest;
use App\Models\PushSubscription;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lock-screen notification opt-in: the browser hands over its Push API subscription, or withdraws it.
 */
class PushSubscriptionController extends Controller
{
    /** Save (or move to this account) the browser's subscription. */
    public function store(StorePushSubscriptionRequest $request): JsonResponse
    {
        $endpoint = trim((string) $request->validated('endpoint'));

        // An endpoint belongs to one browser profile: whoever signs in on it now owns its alerts.
        PushSubscription::updateOrCreate(
            ['endpoint_hash' => PushSubscription::hashEndpoint($endpoint)],
            [
                'user_id' => $request->user()->id,
                'endpoint' => $endpoint,
                'public_key' => (string) $request->validated('keys.p256dh'),
                'auth_token' => (string) $request->validated('keys.auth'),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 255) ?: null,
            ],
        );

        return response()->json(['subscribed' => true]);
    }

    /** Forget this browser's subscription (the user turned alerts off here). */
    public function destroy(Request $request): JsonResponse
    {
        $request->validate(['endpoint' => ['required', 'string', 'max:1000']]);

        PushSubscription::where('user_id', $request->user()->id)
            ->where('endpoint_hash', PushSubscription::hashEndpoint((string) $request->input('endpoint')))
            ->delete();

        return response()->json(['subscribed' => false]);
    }
}
