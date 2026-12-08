<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\OrderStatusUpdated;
use App\Services\Notifications\NotificationService;

/**
 * Message the customer when their order reaches a fulfillment milestone. The notification service
 * dedupes per (order, trigger, channel, suffix), so repeating a status never sends twice.
 */
class SendOrderStatusNotification
{
    /**
     * Fulfillment statuses worth a customer message, mapped to a short stage label.
     * ready_for_pickup is not listed: updateFulfillmentStatus already sends the
     * "pickup_instructions" message for that milestone.
     */
    private const MILESTONES = [
        'accepted' => 'confirmed',
        'preparing' => 'preparing',
        'collected' => 'picked_up',
    ];

    public function handle(OrderStatusUpdated $event): void
    {
        $order = $event->order;
        $stage = self::MILESTONES[$order->fulfillment_status ?? ''] ?? null;
        if ($stage === null) {
            return;
        }
        // Only message once per stage: the same stage reached again (e.g. reopened then re-ready)
        // is not news. The suffix makes each milestone its own idempotent message.
        NotificationService::notifyOrder($order, 'order_status_update', [
            'stage' => $stage,
            'fulfillment_status' => $order->fulfillment_status,
        ], $stage);
    }
}
