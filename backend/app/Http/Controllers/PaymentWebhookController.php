<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Payments\StripeConnectService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Stripe webhook endpoint. Signature-verified against STRIPE_WEBHOOK_SECRET before anything is
 * parsed or applied; the raw body is what gets verified (never a re-encoded payload).
 * Exempt from CSRF (providers cannot send a token) via the api/webhooks route group.
 */
class PaymentWebhookController extends Controller
{
    public function __construct(private readonly StripeConnectService $stripe) {}

    public function __invoke(Request $request): JsonResponse
    {
        $payload = $request->getContent();
        if (! $this->stripe->verifyWebhookSignature($payload, $request->header('Stripe-Signature'))) {
            return response()->json(['error' => 'Invalid signature.'], 400);
        }

        $event = json_decode($payload, true);
        if (! is_array($event)) {
            return response()->json(['error' => 'Invalid payload.'], 400);
        }

        try {
            $result = $this->stripe->handleWebhookEvent($event);
        } catch (\Throwable $e) {
            // 500 asks Stripe to retry; the payment_webhook_events row records the failure.
            return response()->json(['error' => 'Event could not be applied.'], 500);
        }

        return response()->json(['received' => true, 'result' => $result]);
    }
}
