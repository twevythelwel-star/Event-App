<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\Event;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Fired once per threshold crossing (80% / 95% / 100%) when admitted guests approach
 * or exceed the event capacity tracked by LiveEventService.
 */
class CapacityThresholdReached implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public readonly Event $event,
        public readonly int $admittedGuests,
        public readonly int $capacity,
        public readonly int $percent,
        public readonly string $level, // 'warning' | 'critical' | 'full'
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
        return 'capacity.threshold_reached';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'event_id' => $this->event->id,
            'admitted_guests' => $this->admittedGuests,
            'capacity' => $this->capacity,
            'percent' => $this->percent,
            'level' => $this->level,
        ];
    }
}
