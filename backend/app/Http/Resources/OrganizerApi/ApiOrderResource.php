<?php

declare(strict_types=1);

namespace App\Http\Resources\OrganizerApi;

use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An order in the organizer REST API (amounts in minor units). Never exposes ticket tokens or payment details.
 *
 * @mixin Order
 */
class ApiOrderResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->id,
            'order_number' => $this->order_number,
            'event_id' => (string) $this->event_id,
            'status' => $this->status,
            'fulfillment_status' => $this->fulfillment_status,
            'customer_name' => $this->customer_name,
            'email' => $this->email,
            'phone' => $this->customer_phone,
            'payment_method' => $this->method,
            'currency' => $this->currency,
            'total_minor' => (int) $this->total_minor,
            'amount_paid_minor' => (int) $this->amount_paid_minor,
            'refunded_minor' => (int) $this->refunded_minor,
            'checked_in_at' => $this->checked_in_at?->toIso8601String(),
            'placed_at' => $this->created_at?->toIso8601String(),
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn (OrderItem $item) => [
                'name' => $item->name,
                'ticket_type_id' => $item->ticket_tier_id,
                'menu_item_id' => $item->menu_item_id,
                'quantity' => (int) $item->quantity,
                'unit_price_minor' => (int) $item->unit_price_minor,
            ])->values()),
        ];
    }
}
