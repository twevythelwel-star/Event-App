<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\StoreOrderRequest;
use App\Models\Event;
use App\Payments\PaymentMethods;
use App\Services\OrderPlacementService;
use App\Services\Payments\StripeConnectService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class OrderController extends Controller
{
    public function __construct(
        protected OrderPlacementService $orderService
    ) {}

    /**
     * Authenticated Checkout: place a ticket and/or food order.
     * API callers get JSON; the Blade order form gets a redirect with flash feedback.
     */
    public function store(StoreOrderRequest $request, string $eventSlug): JsonResponse|RedirectResponse
    {
        $wantsJson = $request->expectsJson();
        $event = Event::where('slug', $eventSlug)->first();
        if (! $event) {
            return $wantsJson
                ? response()->json(['error' => 'Event not found.'], 404)
                : redirect()->route('events.index')->with('error', 'That event is no longer available.');
        }

        $data = $request->validated();
        $method = (string) ($data['method'] ?? '');
        if ($method !== 'free' && ! in_array($method, array_column(PaymentMethods::availableFor($event), 'value'), true)) {
            $message = 'That payment method is not available for this event.';
            if ($wantsJson) {
                return response()->json(['error' => $message], 422);
            }

            return back()->withInput()->with('error', $message);
        }

        $result = $this->orderService->placeOrder($event, $data, $request->user());

        if (! $result['success']) {
            $status = $result['status_code'] ?? 422;
            if ($wantsJson) {
                return response()->json(['error' => $result['error']], $status);
            }

            // Keep what the customer entered and show why it failed (sold out, ordering closed, ...).
            return back()->withInput()->with('error', $result['error']);
        }

        $order = $result['order'];

        if (PaymentMethods::isProcessor($method)) {
            try {
                $intent = app(StripeConnectService::class)->createPaymentIntent($order, $method);
            } catch (\Throwable $exception) {
                report($exception);
                $message = 'Your order was placed, but card payment could not be started. Retry with the same checkout key.';

                return $wantsJson
                    ? response()->json(['error' => $message, 'order_number' => $order->order_number], 503)
                    : redirect()->route('tickets.show', $order)->with('error', $message);
            }

            return $wantsJson
                ? response()->json([
                    'message' => 'Order submitted successfully.',
                    'order_number' => $order->order_number,
                    'ticket_code' => $order->ticket_code,
                    'total_amount' => $order->total_amount,
                    'currency' => $order->currency,
                    'status' => $order->status,
                    'fulfillment_status' => $order->fulfillment_status,
                    'payment' => ['provider' => 'stripe', 'client_secret' => $intent['client_secret']],
                ], 201)
                : redirect()->route('tickets.pay-card', $order);
        }

        if (! $wantsJson) {
            return redirect()->route('attendee.dashboard')->with('success',
                "Order {$order->order_number} placed. Your ticket code is {$order->ticket_code}. "
                .($order->method === 'cash'
                    ? 'Pay cash at pickup; staff will mark it paid.'
                    : 'It shows Pending until the organizer confirms your payment.'));
        }

        // Never return secure_ticket_token here: it is the QR credential and must only be
        // issued through the paid-ticket views. The full order model is likewise withheld.
        return response()->json([
            'message' => 'Order submitted successfully.',
            'order_number' => $order->order_number,
            'ticket_code' => $order->ticket_code,
            'total_amount' => $order->total_amount,
            'currency' => $order->currency,
            'status' => $order->status,
            'fulfillment_status' => $order->fulfillment_status,
        ], 201);
    }

    /**
     * Retrieve Order Details securely via token or code + phone, with IDOR protection.
     */
    public function retrieve(Request $request): JsonResponse
    {
        $identifier = $request->input('identifier') ?? $request->input('ticket_code') ?? $request->input('order_number');
        $phoneOrToken = $request->input('phone') ?? $request->input('token');

        if (! $identifier) {
            return response()->json(['error' => 'An order number, ticket code, or token is required.'], 422);
        }

        $result = $this->orderService->retrieveOrderSecurely($identifier, $phoneOrToken, $request->user());

        if (! $result['success']) {
            $status = $result['status_code'] ?? 403;

            return response()->json(['error' => $result['error']], $status);
        }

        return response()->json([
            'order' => $result['order'],
        ]);
    }
}
