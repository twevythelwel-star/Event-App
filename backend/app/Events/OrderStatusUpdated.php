<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\Order;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * An order's payment or fulfillment status changed (placed → paid/confirmed → preparing →
 * ready → picked up). Clients poll GET /api/v1/orders/{id}/status for the current state and its
 * history; this event drives the customer notification and any future broadcast channel.
 */
class OrderStatusUpdated
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly Order $order,
        public readonly ?string $previousStatus = null,
        public readonly ?string $previousFulfillmentStatus = null,
    ) {}
}
