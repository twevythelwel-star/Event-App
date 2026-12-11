<?php

declare(strict_types=1);

namespace App\Services\Food;

/**
 * The kitchen's progress on a food order (orders.fulfillment_status) and the only moves allowed between steps:
 *
 *   unprepared → accepted → preparing → ready_for_pickup → collected
 *
 * A kitchen may skip "accepted" and start preparing straight away. Nothing moves backwards, and a collected order is
 * final. Staying on the same step is always allowed (a repeated tap is not an error).
 */
final class FoodFulfillmentFlow
{
    public const STATUSES = ['unprepared', 'accepted', 'preparing', 'ready_for_pickup', 'collected'];

    /** @var array<string, list<string>> */
    private const TRANSITIONS = [
        'unprepared' => ['accepted', 'preparing'],
        'accepted' => ['preparing'],
        'preparing' => ['ready_for_pickup'],
        'ready_for_pickup' => ['collected'],
        'collected' => [],
    ];

    public static function canMove(string $from, string $to): bool
    {
        return $from === $to || in_array($to, self::TRANSITIONS[$from] ?? [], true);
    }

    /**
     * The preparation status the order's food lines take when the order reaches this step, or null when the lines
     * keep their own status (an order that is still unprepared, or collected portion by portion at handover).
     */
    public static function preparationStatusFor(string $status): ?string
    {
        return match ($status) {
            'accepted' => 'accepted',
            'preparing' => 'preparing',
            'ready_for_pickup' => 'ready',
            default => null,
        };
    }
}
