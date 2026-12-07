<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A customer-initiated request to refund (part of) a paid order. The organizer reviews it;
 * approval executes the refund — through the payment provider when the order was paid online,
 * or through the existing manual refund ledger otherwise.
 */
class RefundRequest extends Model
{
    use BelongsToTenant, HasUuids;

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const DENIED = 'denied';

    public const COMPLETED = 'completed';

    public const CANCELLED = 'cancelled';

    public const STATUSES = [self::PENDING, self::APPROVED, self::DENIED, self::COMPLETED, self::CANCELLED];

    /** Statuses that still count as "open" (block a second request for the same order). */
    public const OPEN = [self::PENDING, self::APPROVED];

    protected $fillable = [
        'order_id',
        'user_id',
        'organizer_id',
        'amount_minor',
        'currency',
        'reason',
        'status',
        'decision_reason',
        'reviewed_by',
        'reviewed_at',
        'provider_reference',
    ];

    protected $casts = [
        'amount_minor' => 'integer',
        'reviewed_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class)->withoutGlobalScopes();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Organizer, $this>
     */
    public function organizer(): BelongsTo
    {
        return $this->belongsTo(Organizer::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }
}
