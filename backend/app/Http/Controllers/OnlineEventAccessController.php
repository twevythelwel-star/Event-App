<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\Ticket;
use App\Services\AuditLogService;
use App\Services\GuestOrderService;
use App\Services\OrderPlacementService;
use App\Support\OnlineEventAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Protected join links for online and hybrid events. Ticket pages link here
 * instead of printing the stream URL; each click re-checks the ticket
 * (OnlineEventAccess) before redirecting, and the redirect is not cached and
 * sends no referrer.
 */
class OnlineEventAccessController extends Controller
{
    public function __construct(
        private readonly OrderPlacementService $orders,
        private readonly GuestOrderService $guestOrders,
    ) {}

    /** Signed-in buyer, or someone holding a ticket transferred from this order. */
    public function member(Request $request, Order $order): RedirectResponse
    {
        $viewer = $request->user();
        $mayView = $this->orders->isUserAuthorizedForOrder($order, $viewer)
            || Ticket::withoutGlobalScopes()->where('order_id', $order->id)->where('holder_user_id', $viewer->id)->exists();
        // Someone else's order is "not found", not "forbidden".
        abort_unless($mayView, 404);

        return $this->join($order, route('tickets.show', $order), "user {$viewer->email}");
    }

    /** Guest buyer with the private order link. */
    public function guest(Order $order, string $token): RedirectResponse
    {
        $found = $this->guestOrders->findForToken((string) $order->id, $token);
        abort_unless($found !== null, 404);

        return $this->join($found, route('guest.orders.ticket', ['order' => $found->id, 'token' => $token]), 'guest order link');
    }

    private function join(Order $order, string $ticketUrl, string $actorLabel): RedirectResponse
    {
        $order->loadMissing(['event' => fn ($query) => $query->withoutGlobalScopes()]);

        if ($reason = OnlineEventAccess::denialReason($order)) {
            return redirect()->to($ticketUrl)->with('error', $reason);
        }

        AuditLogService::log(
            action: 'online_event_joined',
            targetEntity: 'orders',
            targetId: (string) $order->id,
            details: "Online access link opened for order #{$order->order_number} by {$actorLabel}.",
            actor: request()->user(),
            organizerId: (string) $order->organizer_id,
            eventId: (string) $order->event_id
        );

        return redirect()->away((string) $order->event->virtual_url)->withHeaders([
            'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }
}
