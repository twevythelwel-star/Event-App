<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\Event;
use App\Models\Order;
use App\Models\User;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Fired when an order's kitchen/fulfillment status changes or portions are handed over,
 * keeping the live food order status board current.
 */
class FoodOrderStatusChanged implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public readonly Event $event,
        public readonly Order $order,
        public readonly User $actor,
        public readonly string $fulfillmentStatus,
        public readonly ?string $orderItemId = null,
        public readonly ?int $collectedDelta = null,
    ) {}

    /**
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        return [new Channel('live.event.'.$this->event->id)];
    }

    public function broadcastAs(): string
    {
        return 'food.status_changed';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'event_id' => $this->event->id,
            'order_id' => $this->order->id,
            'order_number' => $this->order->order_number,
            'fulfillment_status' => $this->fulfillmentStatus,
            'order_item_id' => $this->orderItemId,
            'collected_delta' => $this->collectedDelta,
            'changed_by' => $this->actor->name,
        ];
    }
}
