<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\SyncsMinorUnits;
use App\Support\Currency;
use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CashPayment extends Model
{
    use BelongsToTenant, HasFactory, HasUuids, SyncsMinorUnits;

    protected $fillable = [
        'organizer_id',
        'event_id',
        'order_id',
        'transaction_type',
        'receipt_number',
        'customer_name',
        'customer_phone',
        'event_name',
        'order_number',
        'ticket_code',
        'amount',
        'amount_minor',
        'currency',
        'received_at',
        'received_by',
        'received_by_user_id',
        'notes',
        'original_record_id',
        'reversal_of_id',
        'reversal_reason',
        'reversal_authorized_by',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'amount_minor' => 'integer',
        'received_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    /**
     * @return BelongsTo<self, $this>
     */
    public function originalRecord(): BelongsTo
    {
        return $this->belongsTo(self::class, 'original_record_id');
    }

    /**
     * Check if this cash record is a reversal.
     */
    public function isReversal(): bool
    {
        return $this->transaction_type === 'reversal';
    }

    /** @return array<string, string> */
    protected function minorUnitPairs(): array
    {
        return ['amount' => 'amount_minor'];
    }

    protected function minorUnitCurrency(): string
    {
        return (string) ($this->currency ?: Currency::defaultCode());
    }
}
