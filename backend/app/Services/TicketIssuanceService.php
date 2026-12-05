<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Ticket;
use App\Support\TicketRestrictionEvaluator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Issues individual Ticket credentials for an order's ticket lines.
 *
 * Each unit of a ticket OrderItem becomes one Ticket row with its own tok_ token:
 * only the SHA-256 hash and an encrypted copy of the raw token are persisted. The
 * method is idempotent per order item — re-running it for an order that already
 * has ticket rows creates nothing, so it is safe to call from every order-creation
 * path (checkout and complimentary issuance).
 */
class TicketIssuanceService
{
    /**
     * Create ticket rows for every ticket line on the order. Returns the number of
     * tickets issued by this call (0 when the order already has them or has no
     * ticket lines).
     */
    public function issueForOrder(Order $order): int
    {
        $ticketLines = OrderItem::withoutGlobalScopes()
            ->where('order_id', $order->id)
            ->where('line_type', OrderItem::TICKET)
            ->get();

        if ($ticketLines->isEmpty()) {
            return 0;
        }

        $tiersById = collect(is_array($order->event?->ticket_tiers) ? $order->event->ticket_tiers : [])
            ->filter(fn ($tier) => is_array($tier) && isset($tier['id']))
            ->keyBy(fn ($tier) => (string) $tier['id']);

        return DB::transaction(function () use ($order, $ticketLines, $tiersById) {
            $issued = 0;

            foreach ($ticketLines as $line) {
                $existing = Ticket::withoutGlobalScopes()
                    ->where('order_item_id', $line->id)
                    ->count();
                $needed = max(0, (int) $line->quantity - $existing);
                $restrictions = $this->restrictionsForTier($tiersById->get((string) $line->ticket_tier_id));

                for ($serial = $existing + 1; $serial <= (int) $line->quantity; $serial++) {
                    $token = Order::generateSecureTicketToken();
                    Ticket::create([
                        'order_id' => $order->id,
                        'order_item_id' => $line->id,
                        'ticket_tier_id' => $line->ticket_tier_id,
                        'serial' => $serial,
                        'token_hash' => Order::hashTicketToken($token),
                        'token_encrypted' => $token,
                        'restrictions' => $restrictions,
                    ]);
                    $issued++;
                }
            }

            return $issued;
        });
    }

    /**
     * The admission restrictions frozen onto each ticket of this tier. Currently the
     * tier's timed-entry window (entryStartIso/entryEndIso set by the host); more
     * restriction types can be appended here without touching the gate.
     *
     * @param  array<string, mixed>|null  $tier
     * @return list<array{type: string, value: array{start?: string, end?: string}}>|null
     */
    private function restrictionsForTier(?array $tier): ?array
    {
        if (! $tier) {
            return null;
        }
        $start = $tier['entryStartIso'] ?? $tier['entry_start_iso'] ?? null;
        $end = $tier['entryEndIso'] ?? $tier['entry_end_iso'] ?? null;
        if (empty($start) && empty($end)) {
            return null;
        }

        return [[
            'type' => 'time_window',
            'value' => array_filter(['start' => $start, 'end' => $end]),
        ]];
    }

    /**
     * Admit up to `$limit` still-unadmitted tickets on an order (partial group check-in
     * when part of a party arrives first). Returns the number of tickets admitted now.
     */
    public function admitUpTo(Order $order, int $limit, int $verifierId, ?string $requestId = null): int
    {
        if ($limit <= 0) {
            return 0;
        }

        $ids = Ticket::withoutGlobalScopes()
            ->where('order_id', $order->id)
            ->whereNull('checked_in_at')
            ->where(fn ($q) => $q->whereNull('holder_user_id')->orWhere('holder_user_id', $order->user_id))
            ->orderBy('serial')
            ->limit($limit)
            ->lockForUpdate()
            ->pluck('id');

        if ($ids->isEmpty()) {
            return 0;
        }

        return Ticket::withoutGlobalScopes()
            ->whereIn('id', $ids->all())
            ->update([
                'checked_in_at' => now(),
                'checked_in_by' => $verifierId,
                'check_in_request_id' => $requestId,
                'updated_at' => now(),
            ]);
    }

    /**
     * Admit outstanding tickets whose own restrictions currently pass (timed-entry
     * windows written at issuance). Tickets outside their window stay valid for a
     * later scan. When $limit is null every admittable ticket is admitted; otherwise
     * at most $limit of the earliest-serial admittable tickets are admitted.
     */
    public function admitAdmittable(Order $order, ?int $limit, int $verifierId, ?string $requestId = null): int
    {
        $ids = $this->outstandingTickets($order)
            ->filter(fn (Ticket $ticket) => self::passesRestrictions($ticket->restrictions))
            ->when($limit !== null, fn ($collection) => $collection->take($limit))
            ->pluck('id');

        if ($ids->isEmpty()) {
            return 0;
        }

        return Ticket::withoutGlobalScopes()
            ->whereIn('id', $ids->all())
            ->update([
                'checked_in_at' => now(),
                'checked_in_by' => $verifierId,
                'check_in_request_id' => $requestId,
                'updated_at' => now(),
            ]);
    }

    /** Outstanding tickets that currently satisfy their own restrictions. */
    public function admittableOutstandingCount(Order $order): int
    {
        return $this->outstandingTickets($order)
            ->filter(fn (Ticket $ticket) => self::passesRestrictions($ticket->restrictions))
            ->count();
    }

    /** @return Collection<int, Ticket> */
    private function outstandingTickets(Order $order): Collection
    {
        return Ticket::withoutGlobalScopes()
            ->where('order_id', $order->id)
            ->whereNull('checked_in_at')
            ->where(fn ($q) => $q->whereNull('holder_user_id')->orWhere('holder_user_id', $order->user_id))
            ->orderBy('serial')
            ->get(['id', 'restrictions']);
    }

    /** Whether every restriction on the ticket currently passes. */
    private static function passesRestrictions(mixed $restrictions): bool
    {
        if (! is_array($restrictions)) {
            return true;
        }
        foreach ($restrictions as $restriction) {
            if (is_array($restriction) && isset($restriction['type'], $restriction['value'])
                && TicketRestrictionEvaluator::failureReason($restriction) !== null) {
                return false;
            }
        }

        return true;
    }

    /**
     * Admit every still-unadmitted ticket on an order (group/order-level scan or
     * manual verification). Returns the number of tickets admitted.
     */
    public function admitAllOutstanding(Order $order, int $verifierId, ?string $requestId = null): int
    {
        return Ticket::withoutGlobalScopes()
            ->where('order_id', $order->id)
            ->whereNull('checked_in_at')
            // Tickets already transferred to someone else are no longer admitted by
            // this order's group credential — only their new holder's QR gets them in.
            ->where(fn ($q) => $q->whereNull('holder_user_id')->orWhere('holder_user_id', $order->user_id))
            ->update([
                'checked_in_at' => now(),
                'checked_in_by' => $verifierId,
                'check_in_request_id' => $requestId,
                'updated_at' => now(),
            ]);
    }

    /**
     * Count tickets still awaiting admission on an order. Orders without ticket
     * rows report 0 outstanding (they are admitted through the order credential).
     */
    public function outstandingCount(Order $order): int
    {
        return Ticket::withoutGlobalScopes()
            ->where('order_id', $order->id)
            ->whereNull('checked_in_at')
            // Tickets held by someone else no longer count against this order.
            ->where(fn ($q) => $q->whereNull('holder_user_id')->orWhere('holder_user_id', $order->user_id))
            ->count();
    }

    /** Whether the order has per-ticket credentials at all. */
    public function orderHasTickets(Order $order): bool
    {
        return Ticket::withoutGlobalScopes()->where('order_id', $order->id)->exists();
    }
}
