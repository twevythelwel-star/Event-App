<?php

declare(strict_types=1);

namespace App\Services\AI;

/**
 * The arithmetic behind the sales forecast: how many tickets an event is likely to sell by the time it starts, and
 * how many food portions to expect. Rule-based and deterministic; the AI narrative only describes these figures.
 */
final class SalesProjection
{
    /** Share of a capacity assumed sold when there is no sales history to extrapolate from. */
    private const TYPICAL_SELL_THROUGH = 0.6;

    /** Share of attendees assumed to order food when no tickets have sold yet. */
    private const TYPICAL_FOOD_ATTACH_RATE = 0.35;

    private const MAX_FOOD_ATTACH_RATE = 0.8;

    /**
     * Tickets likely sold by the event, and how the figure was reached:
     *   capped             already at capacity
     *   velocity           last 7 days' order rate carried forward to the start, never above capacity or below sold
     *   heuristic          no recent sales: a typical sell-through of the capacity
     *   insufficient_data  no recent sales and no capacity: what has sold so far
     *
     * @return array{tickets: int, confidence: string}
     */
    public static function tickets(int $sold, ?int $capacity, int $ordersLast7Days, ?float $hoursToEvent): array
    {
        if ($capacity !== null && $sold >= $capacity) {
            return ['tickets' => $capacity, 'confidence' => 'capped'];
        }
        if ($hoursToEvent !== null && $hoursToEvent > 0 && $ordersLast7Days > 0) {
            $ordersPerHour = max(0.1, $ordersLast7Days / (7 * 24));
            $projected = (int) round($sold + $ordersPerHour * $hoursToEvent);
            if ($capacity !== null) {
                $projected = min($projected, $capacity);
            }

            return ['tickets' => max($sold, $projected), 'confidence' => 'velocity'];
        }
        if ($capacity !== null) {
            return ['tickets' => (int) round($capacity * self::TYPICAL_SELL_THROUGH), 'confidence' => 'heuristic'];
        }

        return ['tickets' => $sold, 'confidence' => 'insufficient_data'];
    }

    /**
     * Food portions likely ordered: the expected attendance (or projected tickets) times the attach rate seen so far,
     * lifted a little for late orders and capped, or a typical rate before any tickets sell. Never below what sold.
     */
    public static function foodPortions(int $portionsSold, int $ticketsSold, int $projectedTickets, ?int $expectedAttendance): int
    {
        $attendance = $expectedAttendance ?: $projectedTickets;
        $attachRate = $ticketsSold > 0
            ? min(self::MAX_FOOD_ATTACH_RATE, $portionsSold / max(1, $ticketsSold) * 1.15)
            : self::TYPICAL_FOOD_ATTACH_RATE;

        return max($portionsSold, (int) round($attendance * $attachRate));
    }
}
