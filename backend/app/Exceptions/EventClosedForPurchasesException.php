<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Services\OrderPlacementException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * A purchase was attempted on an event that is cancelled or over (decision 0014).
 *
 * It is an OrderPlacementException, so every checkout, waitlist, resale and modification flow that already shows
 * an order problem to the buyer shows this one too. Anywhere it is not caught, JSON callers get a 409 and pages go
 * back to the event with the notice.
 */
class EventClosedForPurchasesException extends OrderPlacementException
{
    public function render(Request $request): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['error' => $this->getMessage(), 'code' => 'event_closed'], 409);
        }

        return back()->with('error', $this->getMessage());
    }
}
