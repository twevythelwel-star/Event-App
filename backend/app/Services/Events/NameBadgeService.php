<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Models\Event;
use App\Models\Order;
use App\Models\Ticket;
use App\Support\QrCode;
use Illuminate\Support\Facades\URL;

/**
 * Printable name badges. A badge's QR is a signed "who is this" link (name, event and ticket type), never the
 * admission token: a photo of a badge must not get anyone through the gate.
 */
final class NameBadgeService
{
    /** Order states whose tickets get a badge. */
    public const BADGE_STATUSES = ['paid', 'partially_refunded', 'confirmed', 'completed'];

    public const MAX_PER_SHEET = 500;

    /**
     * Badges for an event, or for one order of it (the kiosk prints just the guest who checked in).
     *
     * @return list<array{name: string, tier: string, serial: int, order_number: string, qr: string}>
     */
    public function badges(Event $event, ?Order $order = null): array
    {
        $tiers = collect(is_array($event->ticket_tiers) ? $event->ticket_tiers : [])
            ->mapWithKeys(fn (array $tier) => [(string) ($tier['id'] ?? '') => (string) ($tier['name'] ?? 'Guest')]);

        return Ticket::withoutGlobalScopes()
            ->whereIn('order_id', Order::withoutGlobalScopes()->select('id')->whereNull('deleted_at')
                ->where('event_id', $event->id)->whereIn('status', self::BADGE_STATUSES)
                ->when($order !== null, fn ($q) => $q->whereKey($order->id)))
            ->with(['order' => fn ($q) => $q->withoutGlobalScopes(), 'holder:id,name'])
            ->orderBy('order_id')->orderBy('serial')
            ->limit(self::MAX_PER_SHEET)->get()
            ->map(fn (Ticket $ticket) => [
                'name' => (string) ($ticket->holder?->name ?? $ticket->order?->customer_name ?? 'Guest'),
                'tier' => $tiers->get((string) $ticket->ticket_tier_id, 'Guest'),
                'serial' => (int) $ticket->serial,
                'order_number' => (string) $ticket->order?->order_number,
                'qr' => QrCode::svg($this->verifyUrl($ticket), 110, 'Badge QR code'),
            ])->values()->all();
    }

    public function verifyUrl(Ticket $ticket): string
    {
        return URL::signedRoute('badges.verify', ['ticket' => $ticket->id]);
    }
}
