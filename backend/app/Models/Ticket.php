<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One individual admission credential within an order. Each ticket carries its own
 * tok_ token (stored as a SHA-256 hash plus an encrypted copy for QR delivery), so
 * a multi-ticket order can be admitted one person at a time and transferred
 * individually. Orders without ticket rows predate this model and are still
 * admitted through the order-level credential.
 */
class Ticket extends Model
{
    use HasUuids;

    protected $fillable = [
        'order_id',
        'order_item_id',
        'ticket_tier_id',
        'serial',
        'token_hash',
        'token_encrypted',
        'venue_seat_id',
        'restrictions',
        'holder_user_id',
        'holder_email',
        'holder_name',
        'transferred_at',
        'checked_in_at',
        'checked_in_by',
        'check_in_request_id',
    ];

    protected $casts = [
        'serial' => 'integer',
        'restrictions' => 'array',
        'checked_in_at' => 'datetime',
        'transferred_at' => 'datetime',
        'token_encrypted' => 'encrypted',
    ];

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    /**
     * @return BelongsTo<OrderItem, $this>
     */
    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class, 'order_item_id');
    }

    /**
     * @return BelongsTo<VenueSeat, $this>
     */
    public function venueSeat(): BelongsTo
    {
        return $this->belongsTo(VenueSeat::class, 'venue_seat_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function checkedInBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_in_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function holder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'holder_user_id');
    }

    /**
     * Tickets not currently listed for (or sold through) official resale: a listed ticket admits nobody.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeNotListedForResale(Builder $query): Builder
    {
        return $query->whereNotExists(fn ($sub) => $sub->selectRaw('1')
            ->from('ticket_resale_listings')
            ->whereColumn('ticket_resale_listings.ticket_id', 'tickets.id')
            ->whereIn('ticket_resale_listings.status', TicketResaleListing::BLOCKS_ADMISSION));
    }

    /** Whether this individual ticket has already been admitted. */
    public function isAdmitted(): bool
    {
        return $this->checked_in_at !== null;
    }

    /**
     * Look up a ticket by a raw tok_ token via its SHA-256 hash, mirroring the
     * order-level token lookup. Returns null when the token is not a ticket token.
     */
    public static function findByRawToken(string $rawToken): ?self
    {
        $clean = trim($rawToken);
        if (! str_starts_with($clean, 'tok_')) {
            return null;
        }

        return static::withoutGlobalScopes()
            ->where('token_hash', Order::hashTicketToken($clean))
            ->first();
    }

    /**
     * Look up a ticket by a 64-char SHA-256 hex hash, for offline-sync reconciliation.
     */
    public static function findByTokenHash(string $tokenHash): ?self
    {
        $hash = strtolower(trim($tokenHash));
        if (! preg_match('/^[a-f0-9]{64}$/', $hash)) {
            return null;
        }

        return static::withoutGlobalScopes()->where('token_hash', $hash)->first();
    }
}
