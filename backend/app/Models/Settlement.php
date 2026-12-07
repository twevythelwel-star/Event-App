<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Money;
use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One processor payment's settlement position: what was collected, which fees were taken,
 * what the organizer is owed, when it becomes eligible and which payout carried it.
 * Created once per succeeded payment and never recomputed afterwards — later fee or
 * schedule changes must not rewrite history.
 */
class Settlement extends Model
{
    use BelongsToTenant, HasUuids;

    public const PENDING = 'pending';       // recorded, still inside the payout delay

    public const PROCESSING = 'processing'; // eligible, batched into a payout awaiting transfer

    public const COMPLETED = 'completed';   // included in a completed payout

    public const CANCELLED = 'cancelled';   // payment was refunded or failed after recording

    protected $fillable = [
        'payment_id',
        'payout_id',
        'order_id',
        'organizer_id',
        'event_id',
        'status',
        'gross_amount_minor',
        'fees_minor',
        'net_amount_minor',
        'currency',
        'eligible_at',
        'expected_payout_at',
        'completed_at',
        'provider_settlement_reference',
        'metadata',
    ];

    protected $casts = [
        'gross_amount_minor' => 'integer',
        'fees_minor' => 'integer',
        'net_amount_minor' => 'integer',
        'eligible_at' => 'datetime',
        'expected_payout_at' => 'datetime',
        'completed_at' => 'datetime',
        'metadata' => 'array',
    ];

    /**
     * @return BelongsTo<Payment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    /**
     * @return BelongsTo<Payout, $this>
     */
    public function payout(): BelongsTo
    {
        return $this->belongsTo(Payout::class);
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class)->withoutGlobalScopes();
    }

    /**
     * @return BelongsTo<Organizer, $this>
     */
    public function organizer(): BelongsTo
    {
        return $this->belongsTo(Organizer::class);
    }

    /**
     * @return BelongsTo<Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class)->withoutGlobalScopes();
    }

    /**
     * @return HasMany<FeeBreakdown, $this>
     */
    public function feeBreakdowns(): HasMany
    {
        return $this->hasMany(FeeBreakdown::class);
    }

    public function gross(): Money
    {
        return Money::ofMinor((int) $this->gross_amount_minor, (string) $this->currency);
    }

    public function net(): Money
    {
        return Money::ofMinor((int) $this->net_amount_minor, (string) $this->currency);
    }
}
