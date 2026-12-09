<?php

declare(strict_types=1);

namespace App\Http\Resources\OrganizerApi;

use App\Models\Event;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An event in the organizer REST API.
 *
 * @mixin Event
 */
class ApiEventResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->id,
            'slug' => $this->slug,
            'title' => $this->title,
            'status' => $this->status,
            'starts_at' => $this->starts_at?->toIso8601String(),
            'ends_at' => $this->ends_at?->toIso8601String(),
            'timezone' => $this->timezone,
            'venue_name' => $this->venue_name,
            'venue_address' => $this->venue_address,
            'currency' => $this->currency,
            'ticket_types' => collect(is_array($this->ticket_tiers) ? $this->ticket_tiers : [])
                ->map(fn (array $tier) => ['id' => (string) ($tier['id'] ?? ''), 'name' => (string) ($tier['name'] ?? '')])
                ->values(),
            'url' => route('events.show', $this->id),
        ];
    }
}
