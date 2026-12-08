<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A ticket holder passing their order's tickets to someone else. Only a hash of the acceptance token is stored. */
class TicketTransfer extends Model
{
    use HasUuids;

    protected $fillable = ['order_id', 'ticket_id', 'from_user_id', 'to_email', 'to_user_id', 'token_hash', 'status', 'expires_at', 'accepted_at', 'message'];

    protected $casts = ['expires_at' => 'datetime', 'accepted_at' => 'datetime'];

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class)->withoutGlobalScopes();
    }

    /**
     * Null means the transfer covers the whole order (the original behavior).
     *
     * @return BelongsTo<Ticket, $this>
     */
    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class, 'ticket_id');
    }

    public function isTicketScoped(): bool
    {
        return $this->ticket_id !== null;
    }

    public function isOpen(): bool
    {
        return $this->status === 'pending' && $this->expires_at->isFuture();
    }
}
