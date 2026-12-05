<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Order;

/**
 * Who may open an online or hybrid event's livestream / meeting link.
 *
 * The link is a credential: ticket pages never print it. They link to a join
 * route that re-checks this rule on every click and only then redirects to
 * the stream, so refunding, cancelling or revoking a ticket cuts off online
 * access just as it does gate admission.
 */
class OnlineEventAccess
{
    /** Order statuses whose holders may join (matches "settled" on the ticket page). */
    public const SETTLED_STATUSES = ['paid', 'partially_refunded'];

    /** Whether the order's event has a joinable online component at all. */
    public static function eventIsOnline(Order $order): bool
    {
        $event = $order->event;

        return $event !== null
            && in_array($event->event_format, ['virtual', 'hybrid'], true)
            && filled($event->virtual_url);
    }

    /** Why the order may not join right now, or null when it may. */
    public static function denialReason(Order $order): ?string
    {
        if (! self::eventIsOnline($order)) {
            return 'This event has no online access link.';
        }
        if ($order->isTicketRevoked()) {
            return 'This ticket is no longer valid, so online access is closed.';
        }
        if (! in_array($order->status, self::SETTLED_STATUSES, true)) {
            return 'Online access unlocks once your payment is confirmed.';
        }
        if (TicketLifecycle::eventIsOver($order->event)) {
            return 'This event has ended; online access is closed.';
        }

        return null;
    }
}
