<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\RefundRequest;
use App\Services\Notifications\NotificationService;
use App\Services\OrderPlacementException;
use App\Services\OrderPlacementService;
use App\Services\RefundRequestService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Customer-facing refund requests: the attendee asks for money back on their own paid
 * order, tracks the request's status, and can cancel it while still pending. Organizers
 * review requests from the host dashboard (decision executes the refund).
 */
class RefundRequestController extends Controller
{
    public function __construct(
        private readonly RefundRequestService $refunds,
        private readonly OrderPlacementService $orders,
    ) {}

    /** The refund request form + this order's request history. */
    public function create(Request $request, Order $order): View|RedirectResponse
    {
        abort_unless($this->orders->isUserAuthorizedForOrder($order, $request->user()), 404);
        $order->loadMissing('event');

        return view('attendee.refund-request', [
            'order' => $order,
            'event' => $order->event,
            'refundableMinor' => $this->refunds->refundableMinor($order),
            'ineligibility' => $this->refunds->ineligibilityReason($order),
            'requests' => $this->refunds->requestsForOrder($order),
        ]);
    }

    public function store(Request $request, Order $order): RedirectResponse
    {
        abort_unless($this->orders->isUserAuthorizedForOrder($order, $request->user()), 404);
        $data = $request->validate([
            'amount_minor' => ['nullable', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        try {
            $refundRequest = $this->refunds->request(
                $request->user(),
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

        return redirect()->route('tickets.refund-request', $order)
            ->with('success', 'Your refund request was sent to the organizer.');
    }

    /** The attendee's own refund requests across orders (status tracking). */
    public function index(Request $request): View
    {
        $user = $request->user();
        $requests = RefundRequest::with(['order.event' => fn ($q) => $q->withoutGlobalScopes()])
            ->where('user_id', $user->id)
            ->latest('created_at')
            ->paginate(20);

        return view('attendee.refund-requests', ['requests' => $requests]);
    }

    public function cancel(Request $request, RefundRequest $refundRequest): RedirectResponse
    {
        try {
            $this->refunds->cancel($request->user(), $refundRequest);
        } catch (OrderPlacementException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Your refund request was cancelled.');
    }

    /** Organizer review: approve (executes the refund) or deny with a reason. */
    public function review(Request $request, RefundRequest $refundRequest): RedirectResponse
    {
        $data = $request->validate([
            'decision' => ['required', 'in:approved,denied'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'amount_minor' => ['nullable', 'integer', 'min:1'],
        ]);

        try {
            $this->refunds->review(
                $request->user(),
                $refundRequest,
                (string) $data['decision'],
                (string) $data['reason'],
                isset($data['amount_minor']) ? (int) $data['amount_minor'] : null
            );
        } catch (OrderPlacementException $e) {
            return back()->with('error', $e->getMessage());
        } catch (HttpExceptionInterface $e) {
            // An authorization refusal is an answer, not a failed refund: it must reach the client as such.
            throw $e;
        } catch (\Throwable $e) {
            report($e);

            return back()->with('error', 'The refund could not be completed. Please try again or refund manually from the operations desk.');
        }

        return back()->with('success', $data['decision'] === 'approved'
            ? 'Refund approved and processed.'
            : 'Refund request denied.');
    }
}
