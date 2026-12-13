<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Exceptions\EventClosedForPurchasesException;
use App\Models\Order;
use App\Payments\PaymentMethods;
use App\Services\AuditLogService;
use App\Services\Checkout\CustomerPaymentService;
use App\Services\Checkout\PaymentOptions;
use App\Services\Checkout\StockReturnService;
use App\Services\GuestOrderService;
use App\Services\Notifications\NotificationService;
use App\Services\OrderPlacementException;
use App\Services\Payments\StripeConnectService;
use App\Services\RefundRequestService;
use App\Support\OrderDocuments;
use App\Support\OrderStatusStream;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Guest order pages reached through the private tracking link emailed at checkout
 * (gtok_… token; only its SHA-256 hash is stored). No session or account needed —
 * the token is the credential, so every action re-validates it and unknown or
 * expired tokens simply 404.
 */
class GuestOrderController extends Controller
{
    public function __construct(private readonly GuestOrderService $guestOrders) {}

    /** Order status, items and receipt summary for the guest. */
    public function show(Request $request, Order $order, string $token): View
    {
        $order = $this->authorize($order, $token);
        $order->load([
            'items.menuItem' => fn ($q) => $q->withoutGlobalScopes(),
            'charges',
            'event' => fn ($q) => $q->withoutGlobalScopes()->with('mediaItems'),
        ]);

        return view('guest.order-tracking', [
            'joinUrl' => route('guest.orders.join', ['order' => $order->id, 'token' => $token]),
            'order' => $order,
            'event' => $order->event,
            'canCancel' => $this->canCancel($order),
            'instructions' => $order->event ? PaymentOptions::instructionsFor($order->event, (string) $order->method) : null,
            'paymentHandle' => $order->event ? PaymentOptions::handleFor($order->event, (string) $order->method) : null,
        ]);
    }

    /** The guest's digital ticket/QR page — same view signed-in buyers see. */
    public function ticket(Request $request, Order $order, string $token): View
    {
        $order = $this->authorize($order, $token);
        $order->load([
            'items.menuItem' => fn ($q) => $q->withoutGlobalScopes(),
            'charges',
            'tickets.orderItem',
            'tickets.venueSeat',
            'event' => fn ($q) => $q->withoutGlobalScopes()->with('mediaItems'),
        ]);

        return view('checkout.ticket', [
            'order' => $order,
            'event' => $order->event,
            'instructions' => $order->event ? PaymentOptions::instructionsFor($order->event, (string) $order->method) : null,
            'paymentHandle' => $order->event ? PaymentOptions::handleFor($order->event, (string) $order->method) : null,
            'payUrl' => PaymentMethods::isProcessor((string) $order->method)
                ? route('guest.orders.pay', ['order' => $order->id, 'token' => $token]) : null,
            'statusUrl' => PaymentMethods::isProcessor((string) $order->method)
                ? route('guest.orders.payment-status', ['order' => $order->id, 'token' => $token]) : null,
            'invoiceUrl' => route('guest.orders.invoice', ['order' => $order->id, 'token' => $token]),
            'printPassesUrl' => route('guest.orders.print-passes', ['order' => $order->id, 'token' => $token]),
            'streamUrl' => route('guest.orders.stream', ['order' => $order->id, 'token' => $token]),
            'joinUrl' => route('guest.orders.join', ['order' => $order->id, 'token' => $token]),
            'refundUrl' => in_array($order->status, ['paid', 'partially_refunded'], true)
                ? route('guest.orders.refund-request', ['order' => $order->id, 'token' => $token]) : null,
        ]);
    }

    /** Printable tax invoice & receipt for a guest order. */
    public function invoice(Request $request, Order $order, string $token): View|SymfonyResponse
    {
        $order = $this->authorize($order, $token);
        if ($request->query('format') === 'pdf') {
            return OrderDocuments::invoicePdf($order);
        }
        $order->load(['items', 'charges', 'event' => fn ($q) => $q->withoutGlobalScopes()]);

        return view('checkout.invoice', [
            'order' => $order,
            'event' => $order->event,
            'backUrl' => route('guest.orders.ticket', ['order' => $order->id, 'token' => $token]),
        ]);
    }

    /** Printable A4/Letter multi-pass sheet for a guest order. */
    public function printPasses(Request $request, Order $order, string $token): View|SymfonyResponse
    {
        $order = $this->authorize($order, $token);
        $order->load(['tickets.orderItem', 'tickets.venueSeat', 'event' => fn ($q) => $q->withoutGlobalScopes()]);

        if ($request->query('format') === 'pdf' && OrderDocuments::passesArePrintable($order, $order->event)) {
            return OrderDocuments::passesPdf($order, false, null);
        }

        return view('checkout.print-passes', [
            'order' => $order,
            'event' => $order->event,
            'isTicketRecipientOnly' => false,
            'backUrl' => route('guest.orders.ticket', ['order' => $order->id, 'token' => $token]),
        ]);
    }

    /** Server-Sent Events status stream for live kitchen / payment updates on guest orders. */
    public function statusStream(Request $request, Order $order, string $token): StreamedResponse
    {
        return OrderStatusStream::response($this->authorize($order, $token));
    }

    /** Guest card-pay page: same Stripe PaymentIntent flow as the signed-in checkout. */
    public function payCard(Request $request, Order $order, string $token): View|RedirectResponse
    {
        $order = $this->authorize($order, $token);

        if (in_array($order->status, ['paid', 'partially_refunded'], true)
            || ! PaymentMethods::isProcessor((string) $order->method)) {
            return redirect()->route('guest.orders.ticket', ['order' => $order->id, 'token' => $token]);
        }

        try {
            $intent = app(StripeConnectService::class)
                ->createPaymentIntent($order, (string) $order->method);
        } catch (EventClosedForPurchasesException $e) {
            return redirect()->route('guest.orders.show', ['order' => $order->id, 'token' => $token])
                ->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return redirect()->route('guest.orders.show', ['order' => $order->id, 'token' => $token])
                ->with('error', 'Card payment is not available right now.');
        }

        $order->loadMissing(['items.menuItem' => fn ($q) => $q->withoutGlobalScopes()]);

        return view('checkout.card-pay', [
            'order' => $order,
            'event' => $order->event,
            'clientSecret' => $intent['client_secret'],
            'publishableKey' => app(StripeConnectService::class)->publishableKey(),
            'statusUrl' => route('guest.orders.payment-status', ['order' => $order->id, 'token' => $token]),
            'returnUrl' => route('guest.orders.ticket', ['order' => $order->id, 'token' => $token]),
        ]);
    }

    /** Token-protected poll target for the guest card-pay page. */
    public function paymentStatus(Request $request, Order $order, string $token): JsonResponse
    {
        $order = $this->authorize($order, $token);
        $order->refresh();

        return response()->json([
            'status' => $order->status,
            'paid' => in_array($order->status, ['paid', 'partially_refunded'], true),
            'amount_paid_minor' => (int) $order->amount_paid_minor,
            'total_minor' => (int) $order->total_minor,
            'currency' => $order->currency,
        ]);
    }

    /** Guests may cancel their own order while it is still unpaid and unsubmitted. */
    public function cancel(Request $request, Order $order, string $token): RedirectResponse
    {
        $authorized = $this->authorize($order, $token);
        abort_unless($this->canCancel($authorized), 404);

        DB::transaction(function () use ($authorized) {
            $locked = Order::withoutGlobalScopes()->whereKey($authorized->id)->lockForUpdate()->firstOrFail();
            abort_unless($this->canCancel($locked), 404);

            // Same stock return the host-side cancellation approval performs for unpaid orders.
            app(StockReturnService::class)->returnForRefund($locked);
            $locked->status = 'cancelled';
            $locked->closed_at = now();
            $locked->save();

            AuditLogService::log(
                action: 'guest_order_cancelled',
                targetEntity: 'orders',
                targetId: (string) $locked->id,
                details: "Guest self-cancelled unpaid order {$locked->order_number} via tracking link.",
                actor: null,
                organizerId: (string) $locked->organizer_id,
                eventId: $locked->event_id ? (string) $locked->event_id : null,
                actorRole: 'guest',
            );
        });

        return redirect()->route('guest.orders.show', ['order' => $order->id, 'token' => $token])
            ->with('success', 'Your order was cancelled and any reserved tickets or food returned to stock.');
    }

    /** Submit a payment reference for a guest order awaiting one (bank/app transfer reference). */
    public function submitReference(Request $request, Order $order, string $token, CustomerPaymentService $payments): RedirectResponse
    {
        $order = $this->authorize($order, $token);
        $data = $request->validate([
            'payment_reference' => ['required', 'string', 'min:3', 'max:100'],
            'sender_name' => ['nullable', 'string', 'max:120'],
        ], ['payment_reference.required' => 'Enter the reference from your bank or app.']);

        try {
            // CustomerPaymentService keys off the order's contact details for guests (no user account).
            $payments->submitGuestReference($order, $data['payment_reference'], $data['sender_name'] ?? null);
        } catch (OrderPlacementException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Thanks. Your order now shows Confirmation submitted until the organizer checks the payment.');
    }

    /** Guest refund request form — same view signed-in buyers see, token-gated. */
    public function refundRequest(Request $request, Order $order, string $token, RefundRequestService $refunds): View
    {
        $order = $this->authorize($order, $token);
        $order->loadMissing('event');

        return view('attendee.refund-request', [
            'order' => $order,
            'event' => $order->event,
            'refundableMinor' => $refunds->refundableMinor($order),
            'ineligibility' => $refunds->ineligibilityReason($order),
            'requests' => $refunds->requestsForOrder($order),
            'refundStoreAction' => route('guest.orders.refund-request.store', ['order' => $order->id, 'token' => $token]),
            'backUrl' => route('guest.orders.ticket', ['order' => $order->id, 'token' => $token]),
            'guestToken' => $token,
        ]);
    }

    /** Submit a guest refund request; the organizer reviews it like any other. */
    public function storeRefundRequest(Request $request, Order $order, string $token, RefundRequestService $refunds): RedirectResponse
    {
        $order = $this->authorize($order, $token);
        $data = $request->validate([
            'amount_minor' => ['nullable', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        try {
            $refundRequest = $refunds->requestForGuest(
                $order,
                isset($data['amount_minor']) ? (int) $data['amount_minor'] : null,
                (string) $data['reason']
            );
        } catch (OrderPlacementException $e) {
            return back()->withInput()->withErrors(['refund' => $e->getMessage()]);
        }

        NotificationService::notifyOrder(
            $order, 'refund_requested', ['reference' => 'RR-'.strtoupper(substr((string) $refundRequest->id, 0, 8))]
        );

        return redirect()->route('guest.orders.refund-request', ['order' => $order->id, 'token' => $token])
            ->with('success', 'Your refund request was sent to the organizer.');
    }

    /** 404 unless the token is valid — never confirm an order exists to a guesser. */
    private function authorize(Order $order, string $token): Order
    {
        $found = $this->guestOrders->findForToken((string) $order->id, $token);
        abort_unless($found !== null, 404);

        return $found;
    }

    /**
     * Guests can self-cancel only before any money moved: still awaiting payment,
     * nothing paid. Anything further along goes through the organizer/cancellation
     * policy (which needs an account to request).
     */
    private function canCancel(Order $order): bool
    {
        return $order->is_guest_order
            && $order->status === 'awaiting_payment'
            && (int) $order->amount_paid_minor === 0
            && $order->checked_in_at === null;
    }
}
