<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\OrderStatusUpdated;
use App\Models\Event;
use App\Models\TicketResaleListing;
use App\Services\Checkout\TicketResaleService;
use Illuminate\Support\Facades\DB;

/**
 * When a waitlist buyer's order for resale seats is paid (or falls through), settle those listings right away
 * rather than waiting for the next waitlist run: the seller's refund is requested, or the seat goes back on sale.
 */
class SettleTicketResale
{
    public function __construct(private readonly TicketResaleService $resale) {}

    public function handle(OrderStatusUpdated $event): void
    {
        $order = $event->order;
        if ($order->status === $event->previousStatus
            || ! TicketResaleListing::where('buyer_order_id', $order->id)->where('status', TicketResaleListing::PENDING)->exists()) {
            return;
        }

        DB::transaction(function () use ($order): void {
            $locked = Event::withoutGlobalScopes()->whereKey($order->event_id)->lockForUpdate()->first();
            if (! $locked) {
                return;
            }
            $tiers = is_array($locked->ticket_tiers) ? $locked->ticket_tiers : [];
            if ($this->resale->reconcile($locked, $tiers)) {
                $locked->forceFill(['ticket_tiers' => $tiers])->save();
            }
        });
    }
}
