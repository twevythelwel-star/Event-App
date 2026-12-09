<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\AdmissionScanned;
use App\Events\OrderStatusUpdated;
use App\Services\Integrations\OrganizerWebhookService;

/**
 * Turns order and gate moments into the organizer's outbound webhook events (order.paid, order.refunded,
 * order.cancelled, order.ready_for_pickup, ticket.checked_in). Delivery itself is queued and never throws.
 */
class ForwardOrderEventsToWebhooks
{
    public function __construct(private readonly OrganizerWebhookService $webhooks) {}

    public function handleOrderStatusUpdated(OrderStatusUpdated $event): void
    {
        $order = $event->order;
        if (! $order->organizer_id) {
            return;
        }

        $statusChanged = $event->previousStatus !== null && $order->status !== $event->previousStatus;
        $type = match (true) {
            $statusChanged && in_array($order->status, ['paid', 'confirmed'], true)
                && ! in_array($event->previousStatus, ['paid', 'confirmed'], true) => 'order.paid',
            $statusChanged && $order->status === 'refunded' => 'order.refunded',
            $statusChanged && in_array($order->status, ['cancelled', 'expired'], true) => 'order.cancelled',
            $order->fulfillment_status === 'ready_for_pickup'
                && $event->previousFulfillmentStatus !== 'ready_for_pickup' && $event->previousFulfillmentStatus !== null => 'order.ready_for_pickup',
            default => null,
        };
        if ($type !== null) {
            $this->webhooks->dispatch((string) $order->organizer_id, $type, OrganizerWebhookService::orderData($order));
        }
    }

    public function handleAdmissionScanned(AdmissionScanned $event): void
    {
        $order = $event->order;
        if (! $order->organizer_id) {
            return;
        }
        $this->webhooks->dispatch((string) $order->organizer_id, 'ticket.checked_in', OrganizerWebhookService::orderData($order) + [
            'checked_in_at' => now()->toIso8601String(),
            'manual' => $event->manual,
        ]);
    }
}
