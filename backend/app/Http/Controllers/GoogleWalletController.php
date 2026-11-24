<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\OrderPlacementService;
use App\Services\Wallet\GoogleWalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** "Save to Google Wallet": hands the ticket holder the signed save link (JSON or redirect). */
class GoogleWalletController extends Controller
{
    public function __construct(
        private readonly OrderPlacementService $orders,
        private readonly GoogleWalletService $wallet,
    ) {}

    /** JSON: the save URL for this order's pass (used by the ticket page button / API clients). */
    public function saveUrl(Request $request, Order $order): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        abort_unless($this->orders->isUserAuthorizedForOrder($order, $user), 404);

        if (($refusal = $this->wallet->refusal($order, $user)) !== null) {
            if ($request->wantsJson()) {
                return response()->json(['error' => $refusal], 422);
            }

            return redirect()->route('tickets.show', $order)->with('error', $refusal);
        }

        try {
            $pass = $this->wallet->passFor($order, $user);
            $url = $this->wallet->saveUrlFor($order, $user);
            $this->wallet->recordIssued($pass, $order);
        } catch (\Throwable $e) {
            report($e);

            return $request->wantsJson()
                ? response()->json(['error' => 'Google Wallet is not available right now.'], 503)
                : redirect()->route('tickets.show', $order)->with('error', 'Google Wallet is not available right now.');
        }

        if ($request->wantsJson()) {
            return response()->json(['save_url' => $url, 'object_id' => $pass->object_id]);
        }

        return redirect()->away($url);
    }
}
