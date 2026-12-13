<?php

declare(strict_types=1);

namespace App\Services\Checkout;

use App\Models\Event;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Ticket;
use App\Models\TicketResaleListing;
use App\Models\User;
use App\Models\WaitlistEntry;
use App\Services\Events\EventPurchaseEligibility;
use App\Services\Notifications\NotificationService;
use App\Services\OrderPlacementException;
use App\Services\RefundRequestService;
use App\Support\TicketLifecycle;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Official face-value resale. A ticket holder who can no longer go lists one ticket; it is never sold on the open
 * market, only offered to the next person on the event's waitlist, at the official price. Once their order is paid
 * the seller's ticket is void and a refund of its face value is requested for the seller.
 *
 * Inventory: offering a listed ticket hands its seat back to the tier (stock +1, and it stops counting as sold to
 * the seller), then the waitlist hold reserves it for the buyer, whose order takes it like any other seat. If the
 * offer lapses the seat goes back to the seller's listing, unless it was sold meanwhile, which settles the listing.
 * Every step runs with the event row locked, the same lock checkout takes.
 */
final class TicketResaleService
{
    public function __construct(private readonly RefundRequestService $refunds) {}

    /** Why this ticket can't be listed by this user, or null when it can. */
    public function ineligibilityReason(User $seller, Ticket $ticket): ?string
    {
        $order = Order::withoutGlobalScopes()->whereNull('deleted_at')->find($ticket->order_id);
        $event = $order ? Event::withoutGlobalScopes()->find($order->event_id) : null;

        return match (true) {
            ! $order || ! $event || (int) $order->user_id !== (int) $seller->id => 'Only the buyer of this ticket can resell it.',
            $ticket->holder_user_id !== null && (int) $ticket->holder_user_id !== (int) $seller->id => 'This ticket was passed to someone else.',
            ! $event->waitlist_enabled => 'This event does not offer official resale.',
            ! in_array($order->status, ['paid', 'confirmed'], true) || $order->token_revoked_at !== null => 'Only paid, valid tickets can be resold.',
            $ticket->checked_in_at !== null => 'This ticket was already used at the gate.',
            TicketLifecycle::eventIsOver($event) => 'This event is over.',
            $ticket->ticket_tier_id === null => 'Only admission tickets can be resold.',
            TicketResaleListing::blocksAdmission((string) $ticket->id) => 'This ticket is already listed for resale.',
            default => null,
        };
    }

    public function list(User $seller, Ticket $ticket): TicketResaleListing
    {
        return DB::transaction(function () use ($seller, $ticket) {
            $order = Order::withoutGlobalScopes()->lockForUpdate()->findOrFail($ticket->order_id);
            // A resale is a new sale: none once the event is cancelled or over (decision 0014).
            if (($event = Event::withoutGlobalScopes()->find($order->event_id)) !== null) {
                EventPurchaseEligibility::ensureOpen($event);
            }
            $locked = Ticket::withoutGlobalScopes()->lockForUpdate()->findOrFail($ticket->id);
            if (($why = $this->ineligibilityReason($seller, $locked)) !== null) {
                throw new OrderPlacementException($why);
            }
            // Face value is what the seller paid for this ticket, never a price they choose.
            $faceValue = (int) OrderItem::query()->whereKey($locked->order_item_id)->value('unit_price_minor');

            $listing = TicketResaleListing::create([
                'organizer_id' => $order->organizer_id,
                'event_id' => $order->event_id,
                'ticket_id' => $locked->id,
                'seller_order_id' => $order->id,
                'seller_user_id' => $seller->id,
                'ticket_tier_id' => (string) $locked->ticket_tier_id,
                'face_value_minor' => max(0, $faceValue),
                'currency' => (string) $order->currency,
                'status' => TicketResaleListing::LISTED,
            ]);

            DB::afterCommit(fn () => NotificationService::notifyOrder($order, 'resale_listed',
                ['face_value_minor' => $listing->face_value_minor], 'resale-'.$listing->id));

            return $listing;
        });
    }

    /** The seller takes a listing back while nobody has been offered it yet. */
    public function cancel(User $seller, TicketResaleListing $listing): void
    {
        DB::transaction(function () use ($seller, $listing) {
            $locked = TicketResaleListing::lockForUpdate()->findOrFail($listing->id);
            if ((int) $locked->seller_user_id !== (int) $seller->id) {
                throw new OrderPlacementException('This listing belongs to another account.');
            }
            if ($locked->status !== TicketResaleListing::LISTED) {
                throw new OrderPlacementException('This ticket is already being bought by someone on the waitlist.');
            }
            $locked->forceFill(['status' => TicketResaleListing::CANCELLED])->save();
        });
    }

    /**
     * Hands up to $needed listed tickets of a tier to a waiting buyer's offer. Called by WaitlistService with the
     * event row locked; the seats go back into $tiers (the caller saves them) and come off $sold.
     *
     * @param  array<int, mixed>  $tiers
     * @param  array<string, int>  $sold
     * @return int seats handed over (0 when there are not enough listed to cover $needed)
     */
    public function offerToWaitlist(string $eventId, string $tierId, int $needed, WaitlistEntry $entry, Carbon $expires, array &$tiers, array &$sold): int
    {
        if ($needed <= 0) {
            return 0;
        }
        $listings = TicketResaleListing::where('event_id', $eventId)->where('ticket_tier_id', $tierId)
            ->where('status', TicketResaleListing::LISTED)->where('seller_user_id', '!=', $entry->user_id)
            ->orderBy('created_at')->limit($needed)->lockForUpdate()->get();
        if ($listings->count() < $needed) {
            return 0;
        }
        foreach ($listings as $listing) {
            $listing->forceFill(['status' => TicketResaleListing::OFFERED, 'waitlist_entry_id' => $entry->id, 'offer_expires_at' => $expires])->save();
        }
        $this->adjustStock($tiers, $tierId, $needed);
        $sold[$tierId] = max(0, (int) ($sold[$tierId] ?? 0) - $needed);

        return $needed;
    }

    /** The buyer's order took their waitlist offer: its resale seats now wait for that order to be paid. */
    public function claimForOrder(Order $buyerOrder, int $buyerId): void
    {
        $entryIds = WaitlistEntry::where('event_id', $buyerOrder->event_id)->where('user_id', $buyerId)
            ->whereIn('status', ['waiting', 'offered'])->pluck('id');
        if ($entryIds->isEmpty()) {
            return;
        }
        TicketResaleListing::whereIn('waitlist_entry_id', $entryIds)->where('status', TicketResaleListing::OFFERED)
            ->update(['status' => TicketResaleListing::PENDING, 'buyer_order_id' => $buyerOrder->id]);
    }

    /**
     * Settles offers and pending sales: a paid buyer order completes the sale (seller refund requested); a lapsed
     * offer or released buyer order puts the seat back on the seller's listing if it is still free. Called with
     * the event row locked ($tiers is saved by the caller when this returns true).
     *
     * @param  array<int, mixed>  $tiers
     * @return bool whether $tiers changed
     */
    public function reconcile(Event $locked, array &$tiers): bool
    {
        $changed = false;
        $open = TicketResaleListing::where('event_id', $locked->id)
            ->whereIn('status', [TicketResaleListing::OFFERED, TicketResaleListing::PENDING])->lockForUpdate()->get();

        foreach ($open as $listing) {
            $buyerOrder = $listing->buyer_order_id
                ? Order::withoutGlobalScopes()->find($listing->buyer_order_id)
                : null;

            if ($buyerOrder && in_array($buyerOrder->status, ['paid', 'confirmed'], true)) {
                $this->complete($listing, $buyerOrder);

                continue;
            }

            $lapsed = $listing->status === TicketResaleListing::OFFERED
                ? ($listing->offer_expires_at === null || $listing->offer_expires_at->lte(now())
                    || ! WaitlistEntry::whereKey($listing->waitlist_entry_id)->whereIn('status', ['offered', 'waiting'])->exists())
                : ($buyerOrder === null || in_array($buyerOrder->status, TicketPricing::RELEASED_STATUSES, true) || $buyerOrder->inventory_released_at !== null);
            if (! $lapsed) {
                continue;
            }

            $tier = collect($tiers)->first(fn ($t) => (string) ($t['id'] ?? '') === $listing->ticket_tier_id);
            $free = $tier ? TicketInventory::availableFor($locked, $tier, null) : null;
            if ($free !== null && $free < 1) {
                // The seat went to another buyer meanwhile: the seller's ticket has been resold after all.
                $this->complete($listing, null);

                continue;
            }
            $listing->forceFill(['status' => TicketResaleListing::LISTED, 'waitlist_entry_id' => null,
                'buyer_order_id' => null, 'offer_expires_at' => null])->save();
            $this->adjustStock($tiers, $listing->ticket_tier_id, -1);
            $changed = true;
        }

        return $changed;
    }

    /** Settle a sale: the listing is sold, and the seller is refunded the face value (through a refund request). */
    private function complete(TicketResaleListing $listing, ?Order $buyerOrder): void
    {
        $listing->forceFill(['status' => TicketResaleListing::SOLD, 'sold_at' => now(), 'buyer_order_id' => $buyerOrder?->id])->save();

        $sellerOrder = Order::withoutGlobalScopes()->find($listing->seller_order_id);
        $seller = User::find($listing->seller_user_id);
        if (! $sellerOrder || ! $seller) {
            return;
        }
        if ($listing->face_value_minor > 0) {
            try {
                $amount = min($listing->face_value_minor, $this->refunds->refundableMinor($sellerOrder));
                $request = $this->refunds->request($seller, $sellerOrder, $amount > 0 ? $amount : null,
                    'Official face-value resale: ticket sold to the event waitlist.');
                $listing->forceFill(['refund_request_id' => $request->id])->save();
            } catch (Throwable $e) {
                // The sale stands; the organizer sees the sold listing and can refund by hand.
                Log::warning('resale.refund_request_failed', ['listing_id' => $listing->id, 'error' => $e->getMessage()]);
            }
        }
        DB::afterCommit(fn () => NotificationService::notifyOrder($sellerOrder, 'resale_sold',
            ['face_value_minor' => $listing->face_value_minor], 'resale-sold-'.$listing->id));
    }

    /** @param  array<int, mixed>  $tiers */
    private function adjustStock(array &$tiers, string $tierId, int $delta): void
    {
        foreach ($tiers as $index => $tier) {
            if ((string) ($tier['id'] ?? '') !== $tierId) {
                continue;
            }
            $key = TicketTierCatalog::availabilityKey($tier);
            if ($key !== null) {
                $tiers[$index][$key] = max(0, (int) $tier[$key] + $delta);
            }

            return;
        }
    }

    /**
     * The seller's view: which of their tickets on this order can be listed, and their listings.
     *
     * @return array{enabled: bool, eligible: list<array{ticket_id: string, serial: int, face_value_minor: int}>, listings: list<TicketResaleListing>}
     */
    public function summaryFor(Order $order, ?User $viewer): array
    {
        $event = Event::withoutGlobalScopes()->find($order->event_id);
        if (! $viewer || ! $event || ! $event->waitlist_enabled || (int) $order->user_id !== (int) $viewer->id) {
            return ['enabled' => false, 'eligible' => [], 'listings' => []];
        }
        $listings = TicketResaleListing::where('seller_order_id', $order->id)->where('status', '!=', TicketResaleListing::CANCELLED)
            ->latest()->get();
        $eligible = [];
        foreach (Ticket::withoutGlobalScopes()->where('order_id', $order->id)->orderBy('serial')->get() as $ticket) {
            if ($this->ineligibilityReason($viewer, $ticket) === null) {
                $eligible[] = ['ticket_id' => (string) $ticket->id, 'serial' => (int) $ticket->serial,
                    'face_value_minor' => (int) OrderItem::query()->whereKey($ticket->order_item_id)->value('unit_price_minor')];
            }
        }

        return ['enabled' => true, 'eligible' => $eligible, 'listings' => $listings->all()];
    }
}
