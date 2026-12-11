<?php

declare(strict_types=1);

namespace App\Services\Food;

use App\Models\Event;
use App\Models\MenuItem;
use App\Models\OrderItem;
use Illuminate\Support\Facades\DB;

/**
 * Predictive food demand: estimates remaining meals per menu item from real
 * sales velocity and ticket sell-through. Estimates are ranges with an
 * explicit confidence label — they never reserve or promise stock; the hard
 * gate stays MenuItem::available_stock at checkout.
 */
final class FoodDemandService
{
    private const SETTLED = ['paid', 'partially_refunded', 'confirmed'];

    /** @return array<int, array<string, mixed>> one row per active food menu item */
    public function forEvent(Event $event): array
    {
        $items = MenuItem::withoutGlobalScopes()
            ->where('event_id', $event->id)->where('is_active', true)
            ->where('pricing_type', '!=', 'package')->get();
        if ($items->isEmpty()) {
            return [];
        }

        // Units sold per menu item across settled orders (component + item lines).
        $sold = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.event_id', $event->id)
            ->whereIn('orders.status', self::SETTLED)
            ->whereIn('order_items.menu_item_id', $items->pluck('id'))
            ->where('order_items.line_type', '!=', 'package')
            ->groupBy('order_items.menu_item_id')
            ->selectRaw('order_items.menu_item_id as mid, SUM(order_items.quantity) as units, SUM(CASE WHEN order_items.quantity > order_items.collected_quantity THEN order_items.quantity - order_items.collected_quantity ELSE 0 END) as uncollected')
            ->toBase()->get()->keyBy('mid');

        $paidOrders = (int) DB::table('orders')->where('event_id', $event->id)
            ->whereIn('status', self::SETTLED)->count();
        $foodOrders = (int) DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.event_id', $event->id)
            ->whereIn('orders.status', self::SETTLED)
            ->whereNotNull('order_items.menu_item_id')
            ->where('order_items.line_type', '!=', 'package')
            ->distinct()->count('orders.id');

        // Remaining demand driver: tickets still expected to sell.
        $capacity = $this->ticketCapacity($event);
        $ticketsSold = $this->ticketsSold($event);
        $remainingBuyers = $capacity !== null ? max(0, $capacity - $ticketsSold) : null;

        $attachRate = $paidOrders > 0 ? min(0.9, $foodOrders / max(1, $paidOrders)) : 0.35;
        $confidence = $paidOrders >= 10 ? 'high' : ($paidOrders >= 3 ? 'medium' : 'low');
        // Uncertainty band widens as data thins out.
        $band = match ($confidence) {
            'high' => 0.20, 'medium' => 0.35, default => 0.50
        };

        $rows = [];
        $itemShareTotal = max(1, $sold->sum(fn ($r) => (int) $r->units));
        foreach ($items as $item) {
            $row = $sold->get($item->id);
            $unitsSold = (int) ($row->units ?? 0);
            $share = $unitsSold > 0 ? $unitsSold / $itemShareTotal : 1.0 / max(1, $items->count());
            // Expected additional buyers who will order food and pick this item.
            $expectedExtraBuyers = $remainingBuyers !== null ? $remainingBuyers * $attachRate * $share : null;
            $point = $expectedExtraBuyers !== null ? (int) round($expectedExtraBuyers) : 0;
            $low = $expectedExtraBuyers !== null ? (int) floor($expectedExtraBuyers * (1 - $band)) : 0;
            $high = $expectedExtraBuyers !== null ? (int) ceil($expectedExtraBuyers * (1 + $band)) : 0;

            $rows[] = [
                'item' => $item,
                'sold' => $unitsSold,
                'uncollected' => (int) ($row->uncollected ?? 0),
                'attach_rate' => $attachRate,
                'expected_extra' => $point,
                'range' => [$low, $high],
                'confidence' => $confidence,
                'basis' => 'Settled order quantities and ticketed capacity; forecast is an estimate for host review and does not reserve stock.',
                'capacity' => $capacity,
                'tickets_sold' => $ticketsSold,
                'remaining_buyers' => $remainingBuyers,
            ];
        }

        usort($rows, fn ($a, $b) => $b['sold'] <=> $a['sold']);

        return $rows;
    }

    private function ticketCapacity(Event $event): ?int
    {
        $tiers = is_array($event->ticket_tiers) ? $event->ticket_tiers : [];
        $total = 0;
        foreach ($tiers as $tier) {
            $qty = $tier['quantity'] ?? $tier['available'] ?? null;
            if ($qty !== null) {
                $total += (int) $qty;
            }
        }

        return $total > 0 ? $total : ($event->expected_attendance ?: null);
    }

    private function ticketsSold(Event $event): int
    {
        return (int) DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.event_id', $event->id)
            ->whereIn('orders.status', self::SETTLED)
            ->whereNotNull('order_items.ticket_tier_id')
            ->sum('order_items.quantity');
    }
}
