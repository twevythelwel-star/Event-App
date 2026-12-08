<?php

declare(strict_types=1);

namespace App\Services\Checkout;

use App\Models\Event;
use App\Models\OrderItem;
use App\Models\TicketHold;
use Illuminate\Support\Facades\DB;

/**
 * Sold and held ticket counts for a whole page of event cards in two grouped queries, instead of
 * the per-event soldByTier() plus per-tier heldByOthers() lookups TicketTierCatalog::sellable()
 * would otherwise run for every card. Display-only: purchases still re-check under the event row lock.
 *
 * @phpstan-type Stock array{sold: array<string, int>, held: array<string, int>}
 */
final class ListingStock
{
    /**
     * @param  iterable<Event>  $events
     * @return array<string, array{sold: array<string, int>, held: array<string, int>}> keyed by event id;
     *                                                                                  held counts exclude the viewer's own holds, matching TicketInventory::heldByOthers()
     */
    public static function forEvents(iterable $events, ?int $userId = null): array
    {
        $ids = collect($events)->filter()->unique('id')->map(fn ($e) => $e->id)->values()->all();
        if ($ids === []) {
            return [];
        }

        $soldRows = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereIn('orders.event_id', $ids)
            ->whereNull('orders.deleted_at')
            ->whereNotIn('orders.status', TicketPricing::RELEASED_STATUSES)
            ->whereNull('orders.inventory_released_at')
            ->whereNotNull('order_items.ticket_tier_id')
            ->groupBy('orders.event_id', 'order_items.ticket_tier_id')
            ->select('orders.event_id', 'order_items.ticket_tier_id', DB::raw('SUM(order_items.quantity) as sold'))
            ->toBase()->get();

        $sold = [];
        foreach ($soldRows as $row) {
            $sold[$row->event_id][(string) $row->ticket_tier_id] = (int) $row->sold;
        }

        $heldRows = TicketHold::active()->whereIn('event_id', $ids)
            ->selectRaw('event_id, ticket_tier_id, user_id, SUM(quantity) as qty')
            ->groupBy('event_id', 'ticket_tier_id', 'user_id')->toBase()->get();

        $held = [];
        foreach ($heldRows as $row) {
            // heldByOthers() counts rows whose user_id differs from the viewer's; SQL `!=` also drops NULLs.
            if ($userId !== null && ((int) $row->user_id === $userId || $row->user_id === null)) {
                continue;
            }
            $key = (string) $row->ticket_tier_id;
            $held[$row->event_id][$key] = ($held[$row->event_id][$key] ?? 0) + (int) $row->qty;
        }

        $out = [];
        foreach ($ids as $id) {
            $out[$id] = ['sold' => $sold[$id] ?? [], 'held' => $held[$id] ?? []];
        }

        return $out;
    }
}
