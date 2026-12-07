<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Immutable ledger entry for every point movement: positive earns, negative spends/expirations.
 */
class RewardTransaction extends Model
{
    use HasUuids;

    public const TYPE_PURCHASE = 'purchase';

    public const TYPE_ATTENDANCE = 'attendance';

    public const TYPE_REFERRAL = 'referral';

    public const TYPE_EARLY_PURCHASE = 'early_purchase';

    public const TYPE_CAMPAIGN = 'campaign';

    public const TYPE_REDEMPTION = 'redemption';

    public const TYPE_EXPIRATION = 'expiration';

    public const TYPE_ADJUSTMENT = 'adjustment';

    public const TYPES = [
        self::TYPE_PURCHASE,
        self::TYPE_ATTENDANCE,
        self::TYPE_REFERRAL,
        self::TYPE_EARLY_PURCHASE,
        self::TYPE_CAMPAIGN,
        self::TYPE_REDEMPTION,
        self::TYPE_EXPIRATION,
        self::TYPE_ADJUSTMENT,
    ];

    protected $fillable = [
        'user_id',
        'points',
        'type',
        'reference_id',
        'campaign_id',
        'reward_id',
        'description',
        'created_by',
    ];

    protected $casts = [
        'points' => 'integer',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<RewardCampaign, $this>
     */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(RewardCampaign::class, 'campaign_id');
    }

    /**
     * @return BelongsTo<Reward, $this>
     */
    public function reward(): BelongsTo
    {
        return $this->belongsTo(Reward::class, 'reward_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
