<?php

declare(strict_types=1);

namespace App\Http\Resources\OrganizerApi;

use App\Models\Ticket;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One admission ticket (an attendee) in the organizer REST API. Never exposes the ticket's QR token.
 *
 * @mixin Ticket
 */
class ApiAttendeeResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $order = $this->order;
        $holder = $this->holder;

        return [
            'ticket_id' => (string) $this->id,
            'order_id' => (string) $this->order_id,
            'order_number' => $order?->order_number,
            'serial' => (int) $this->serial,
            'ticket_type_id' => $this->ticket_tier_id,
            'name' => $holder?->name ?? $order?->customer_name,
            'email' => $holder?->email ?? $order?->email,
            'order_status' => $order?->status,
            'checked_in' => $this->checked_in_at !== null,
            'checked_in_at' => $this->checked_in_at?->toIso8601String(),
        ];
    }
}
