<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Enums\EventLifecycle;
use App\Exceptions\EventClosedForPurchasesException;
use App\Models\Event;
use App\Support\DirectoryListing;
use Carbon\CarbonInterface;

/**
 * The one rule for whether an event can still take money (decision 0014).
 *
 * An event is closed to purchases once it is cancelled or over: completed by the scheduler, a host or an
 * administrator, past its resolved end, or, when no end can be resolved, past its last day. Every purchase
 * entry point asks this class, through EnsureEventOpenForPurchases on the route and again in the order, payment,
 * waitlist, modification and resale services, so a hidden button is never the only thing in the way.
 *
 * A directory listing (decision 0015) is refused the same way: EventBite lists it from public information and sells
 * nothing for it until its organizer claims it and sets up tickets as a host.
 *
 * It only says no to new money for the event. Refunds, cancellations, admin corrections, payment references for
 * orders already placed and Stripe webhooks for payments already started never ask it.
 */
final class EventPurchaseEligibility
{
    public const CLOSED_MESSAGE = 'This event has ended. Purchases and food orders are no longer available. You can still explore the event, view photos, and read reviews.';

    public const CANCELLED_MESSAGE = 'This event was cancelled. Purchases and food orders are no longer available.';

    public static function isClosed(Event $event, ?CarbonInterface $now = null): bool
    {
        $now ??= now();
        if ($event->status === 'cancelled' || DirectoryListing::is($event)) {
            return true;
        }

        if (EventLifecycle::of($event, $now) === EventLifecycle::COMPLETED) {
            return true;
        }

        // The resolved end, when there is one, already decided above; only an event with no end falls back to its date.
        return EventLifecycle::endsAt($event) === null && EventLifecycle::hasEnded($event, $now);
    }

    /** @throws EventClosedForPurchasesException when the event is cancelled, over or a directory listing */
    public static function ensureOpen(Event $event): void
    {
        if (self::isClosed($event)) {
            throw new EventClosedForPurchasesException(self::messageFor($event));
        }
    }

    /** Why the event takes no purchases: the directory notice, the cancellation notice, or the ended notice. */
    public static function messageFor(Event $event): string
    {
        if (DirectoryListing::is($event)) {
            return DirectoryListing::PURCHASE_MESSAGE;
        }

        return $event->status === 'cancelled' ? self::CANCELLED_MESSAGE : self::CLOSED_MESSAGE;
    }
}
