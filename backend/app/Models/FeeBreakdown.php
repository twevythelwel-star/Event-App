<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Money;
use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One itemised fee line behind a settlement: the platform fee, the payment processor's fee
 * and any currency conversion fee, each frozen at settlement time so the host can always
 * see exactly how the net amount was reached.
 */
class FeeBreakdown extends Model
{
    use BelongsToTenant, HasUuids;

    public const PLATFORM_FEE = 'platform_fee';

    public const PAYMENT_PROCESSING_FEE = 'payment_processing_fee';

    public const CURRENCY_CONVERSION_FEE = 'currency_conversion_fee';

    public const OTHER = 'other';

    public const CATEGORIES = [
        self::PLATFORM_FEE,
        self::PAYMENT_PROCESSING_FEE,
        self::CURRENCY_CONVERSION_FEE,
        self::OTHER,
    ];

    protected $fillable = [
        'settlement_id',
        'payment_id',
        'organizer_id',
        'category',
        'label',
        'basis_minor',
        'rate_bp',
        'amount_minor',
        'currency',
    ];

    protected $casts = [
        'basis_minor' => 'integer',
        'rate_bp' => 'integer',
        'amount_minor' => 'integer',
    ];

    /**
     * @return BelongsTo<Settlement, $this>
     */
    public function settlement(): BelongsTo
    {
        return $this->belongsTo(Settlement::class);
    }

    /**
     * @return BelongsTo<Payment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function amount(): Money
    {
        return Money::ofMinor((int) $this->amount_minor, (string) $this->currency);
    }
}
