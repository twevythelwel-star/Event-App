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
 * Fired when a ticket is successfully admitted at the gate. Drives the live admission
 * counter on the command center; broadcast is a no-op when BROADCAST_CONNECTION=null
 * and the dashboard falls back to short-interval polling.
 */
class AdmissionScanned implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public readonly Event $event,
        public readonly Order $order,
        public readonly User $verifier,
        public readonly bool $manual = false,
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
        return 'admission.scanned';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'event_id' => $this->event->id,
            'order_number' => $this->order->order_number,
            'ticket_code' => $this->order->ticket_code,
            'customer_name' => $this->order->customer_name,
            'checked_in_at' => $this->order->checked_in_at?->toIso8601String(),
            'scanned_by' => $this->verifier->name,
            'manual' => $this->manual,
        ];
    }
}
