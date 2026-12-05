<?php

declare(strict_types=1);

namespace App\Services\Checkout;

use App\Models\Event;
use App\Models\Order;
use App\Models\Ticket;
use App\Models\TicketTransfer;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\OrderPlacementException;
use App\Support\TicketLifecycle;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Passing tickets to someone else, securely:
 * - only the order's owner can start a transfer, only for a paid order not yet used at the gate, before the event;
 * - the recipient must sign in with the email the transfer was sent to, and accepts with a one-time link (only a
 *   hash of its token is stored);
 * - on acceptance the order moves to the recipient and its ticket QR token is replaced, so the old QR code (a
 *   screenshot the sender kept, for example) no longer gets anyone in.
 */
final class TicketTransferService
{
    public const HOURS = 72;

    /**
     * @param  string|null  $ticketId  When set, only that individual ticket moves;
     *                                 the rest of the order stays with the sender.
     * @return array{transfer: TicketTransfer, link: string} the transfer and the link to give the recipient
     */
    public function start(User $owner, Order $order, string $email, ?string $message = null, ?string $ticketId = null): array
    {
        $email = mb_strtolower(trim($email));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new OrderPlacementException('Enter the email address of the person receiving the tickets.');
        }
        if ((int) $order->user_id !== (int) $owner->id) {
            throw new OrderPlacementException('Only the ticket holder can transfer these tickets.');
        }
        if ($email === mb_strtolower((string) $owner->email)) {
            throw new OrderPlacementException('These tickets are already yours.');
        }
        $this->assertTransferable($order);

        $ticket = null;
        if ($ticketId !== null) {
            $ticket = Ticket::withoutGlobalScopes()
                ->where('order_id', $order->id)->whereKey($ticketId)->first();
            if (! $ticket) {
                throw new OrderPlacementException('That ticket is not part of this order.');
            }
            if ($ticket->isAdmitted()) {
                throw new OrderPlacementException('That ticket has already been used at the gate.');
            }
            if ($ticket->holder_user_id !== null && (int) $ticket->holder_user_id !== (int) $owner->id) {
                throw new OrderPlacementException('That ticket was already transferred to someone else.');
            }
        }

        $pendingQuery = TicketTransfer::where('order_id', $order->id)
            ->where('status', 'pending')->where('expires_at', '>', now());
        if ($ticket !== null) {
            // A pending whole-order transfer blocks everything; a pending ticket
            // transfer only blocks that same ticket (or a new whole-order offer).
            $pendingQuery->where(fn ($q) => $q->whereNull('ticket_id')->orWhere('ticket_id', $ticket->id));
        }
        if ($pendingQuery->exists()) {
            throw new OrderPlacementException($ticket === null
                ? 'A transfer of these tickets is already waiting to be accepted. Cancel it first.'
                : 'A transfer of that ticket is already waiting to be accepted. Cancel it first.');
        }

        $token = Str::random(48);
        $transfer = TicketTransfer::create([
            'order_id' => $order->id, 'ticket_id' => $ticket?->id, 'from_user_id' => $owner->id, 'to_email' => $email,
            'message' => filled($message) ? mb_substr(trim($message), 0, 500) : null,
            'token_hash' => hash('sha256', $token), 'status' => 'pending', 'expires_at' => now()->addHours(self::HOURS),
        ]);
        $this->audit($owner, $order, 'ticket_transfer_started',
            $ticket === null
                ? "Transfer of {$order->ticket_code} offered to {$email}."
                : "Transfer of ticket #{$ticket->serial} ({$order->ticket_code}) offered to {$email}.",
            $ticket);

        return ['transfer' => $transfer, 'link' => route('tickets.transfer.accept', ['token' => $token])];
    }

    public function cancel(User $owner, string $transferId): void
    {
        $transfer = TicketTransfer::where('from_user_id', $owner->id)->where('status', 'pending')->findOrFail($transferId);
        $transfer->forceFill(['status' => 'cancelled'])->save();
    }

    public function findByToken(string $token): ?TicketTransfer
    {
        return TicketTransfer::where('token_hash', hash('sha256', $token))->first();
    }

    public function accept(User $recipient, string $token): Order
    {
        return DB::transaction(function () use ($recipient, $token) {
            $transfer = TicketTransfer::where('token_hash', hash('sha256', $token))->lockForUpdate()->first();
            if (! $transfer || ! $transfer->isOpen()) {
                throw new OrderPlacementException('This transfer link has expired, was cancelled or was already used.');
            }
            if (mb_strtolower((string) $recipient->email) !== $transfer->to_email) {
                throw new OrderPlacementException("This transfer was sent to {$transfer->to_email}. Sign in with that email address to accept it.");
            }
            $order = Order::withoutGlobalScopes()->whereKey($transfer->order_id)->lockForUpdate()->firstOrFail();
            if ((int) $order->user_id !== (int) $transfer->from_user_id) {
                throw new OrderPlacementException('These tickets have changed hands since the transfer was offered.');
            }
            $this->assertTransferable($order);

            // Individual ticket transfer: only that ticket changes hands — its QR
            // token rotates so the sender's copy dies, and the order itself stays put.
            if ($transfer->ticket_id !== null) {
                $ticket = Ticket::withoutGlobalScopes()
                    ->where('order_id', $order->id)->whereKey($transfer->ticket_id)->lockForUpdate()->first();
                if (! $ticket || $ticket->isAdmitted()) {
                    throw new OrderPlacementException('That ticket is no longer available to transfer.');
                }

                $newTicketToken = Order::generateSecureTicketToken();
                $ticket->forceFill([
                    'token_hash' => Order::hashTicketToken($newTicketToken),
                    'token_encrypted' => $newTicketToken,
                    'holder_user_id' => $recipient->id,
                    'holder_email' => mb_strtolower((string) $recipient->email),
                    'holder_name' => $recipient->name,
                    'transferred_at' => now(),
                ])->save();
                $transfer->forceFill(['status' => 'accepted', 'to_user_id' => $recipient->id, 'accepted_at' => now()])->save();
                $this->audit($recipient, $order, 'ticket_transfer_accepted',
                    "Ticket #{$ticket->serial} ({$order->ticket_code}) transferred to {$recipient->email}.", $ticket);

                return $order;
            }

            $newToken = Order::generateSecureTicketToken();
            $order->forceFill([
                'user_id' => $recipient->id,
                'customer_name' => $recipient->name,
                'email' => $recipient->email,
                // The recipient's phone only: keeping the sender's would still let the sender open the ticket and its new QR.
                'customer_phone' => (string) ($recipient->phone ?? ''),
                // A new 256-bit QR token + hash: the sender's copy of the old QR code stops working immediately.
                'secure_ticket_token' => $newToken,
                'secure_ticket_token_hash' => Order::hashTicketToken($newToken),
                'token_version' => max(1, (int) $order->token_version) + 1,
                'token_reissued_at' => now(),
            ])->save();

            // Per-ticket credentials rotate with the order token, so the sender's
            // individual QR screenshots die too. Tickets already admitted, or held
            // by a third party from an earlier individual transfer, keep theirs.
            Ticket::withoutGlobalScopes()->where('order_id', $order->id)
                ->whereNull('checked_in_at')
                ->where(fn ($q) => $q->whereNull('holder_user_id')->orWhere('holder_user_id', $transfer->from_user_id))
                ->get()->each(function (Ticket $t) use ($recipient) {
                    $ticketToken = Order::generateSecureTicketToken();
                    $t->forceFill([
                        'token_hash' => Order::hashTicketToken($ticketToken),
                        'token_encrypted' => $ticketToken,
                        'holder_user_id' => $recipient->id,
                        'holder_email' => mb_strtolower((string) $recipient->email),
                        'holder_name' => $recipient->name,
                        'transferred_at' => now(),
                    ])->save();
                });

            $transfer->forceFill(['status' => 'accepted', 'to_user_id' => $recipient->id, 'accepted_at' => now()])->save();
            $this->audit($recipient, $order, 'ticket_transfer_accepted', "Tickets {$order->ticket_code} transferred to {$recipient->email}.");

            return $order;
        });
    }

    public function assertTransferable(Order $order): void
    {
        $event = Event::withoutGlobalScopes()->find($order->event_id);
        if (! $event || ! $event->allow_ticket_transfers) {
            throw new OrderPlacementException('The host does not allow ticket transfers for this event.');
        }
        if (TicketLifecycle::eventIsOver($event)) {
            throw new OrderPlacementException('This event is over; its tickets are keepsakes now and can’t be transferred.');
        }
        if (! in_array($order->status, ['paid', 'partially_refunded'], true)) {
            throw new OrderPlacementException('Only paid tickets can be transferred.');
        }
        if ($order->checked_in_at) {
            throw new OrderPlacementException('These tickets have already been used at the gate.');
        }
        if ($event->ends_at && $event->ends_at->isPast()) {
            throw new OrderPlacementException('This event is over.');
        }
    }

    private function audit(User $actor, Order $order, string $action, string $details, ?Ticket $ticket = null): void
    {
        AuditLogService::log(action: $action, targetEntity: $ticket !== null ? 'tickets' : 'orders',
            targetId: (string) ($ticket?->id ?? $order->id), details: $details,
            actor: $actor, organizerId: (string) $order->organizer_id, eventId: (string) $order->event_id);
    }
}
