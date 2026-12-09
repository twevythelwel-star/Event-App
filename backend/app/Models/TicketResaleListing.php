<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One ticket offered through official face-value resale (see TicketResaleService).
 *
 * @property string $id
 * @property string $event_id
 * @property string $ticket_id
 * @property string $seller_order_id
 * @property int $seller_user_id
 * @property string $ticket_tier_id
 * @property int $face_value_minor
 * @property string $currency
 * @property string $status
 * @property ?string $waitlist_entry_id
 * @property ?string $buyer_order_id
 */
class TicketResaleListing extends Model
{
    use HasUuids;

    public const LISTED = 'listed';

    public const OFFERED = 'offered';

    public const PENDING = 'pending';

    public const SOLD = 'sold';

    public const CANCELLED = 'cancelled';

    /** While in one of these states the seller's ticket admits nobody. */
    public const BLOCKS_ADMISSION = [self::LISTED, self::OFFERED, self::PENDING, self::SOLD];

    /** In these states the seat is released to the waitlist buyer, so it no longer counts as sold to the seller. */
    public const RELEASES_SEAT = [self::OFFERED, self::PENDING, self::SOLD];

    protected $fillable = [
        'organizer_id', 'event_id', 'ticket_id', 'seller_order_id', 'seller_user_id', 'ticket_tier_id',
        'face_value_minor', 'currency', 'status', 'waitlist_entry_id', 'buyer_order_id', 'offer_expires_at',
        'sold_at', 'refund_request_id',
    ];

    protected $casts = [
        'face_value_minor' => 'integer',
        'seller_user_id' => 'integer',
        'offer_expires_at' => 'datetime',
        'sold_at' => 'datetime',
    ];

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', self::BLOCKS_ADMISSION);
    }

    public static function blocksAdmission(string $ticketId): bool
    {
        return self::where('ticket_id', $ticketId)->whereIn('status', self::BLOCKS_ADMISSION)->exists();
    }

    /**
     * @return BelongsTo<Ticket, $this>
     */
    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class)->withoutGlobalScopes();
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function sellerOrder(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'seller_order_id')->withoutGlobalScopes();
    }
}
