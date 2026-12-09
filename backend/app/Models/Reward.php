<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A redeemable reward in the catalog: a platform reward (host_id null) or a
 * host/organizer-specific one. Types: discount, perk, merchandise.
 */
class Reward extends Model
{
    use HasUuids;

    public const TYPE_DISCOUNT = 'discount';

    public const TYPE_PERK = 'perk';

    public const TYPE_MERCHANDISE = 'merchandise';

    protected $fillable = [
        'host_id',
        'organizer_id',
        'campaign_id',
        'name',
        'description',
        'type',
        'points_cost',
        'inventory',
        'is_active',
    ];

    protected $casts = [
        'points_cost' => 'integer',
        'inventory' => 'integer',
        'is_active' => 'boolean',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function host(): BelongsTo
    {
        return $this->belongsTo(User::class, 'host_id');
    }

    /**
     * @return BelongsTo<RewardCampaign, $this>
     */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(RewardCampaign::class, 'campaign_id');
    }

    /**
     * @return HasMany<RewardRedemption, $this>
     */
    public function redemptions(): HasMany
    {
        return $this->hasMany(RewardRedemption::class, 'reward_id');
    }

    /**
     * The active catalog: platform rewards plus every host/organizer reward.
     * Host rewards are discoverable by all attendees; hosts manage their own
     * rewards through the campaign tools.
     *
     * @return Collection<int, self>
     */
    public static function catalogFor(User $user): Collection
    {
        return self::query()
            ->where('is_active', true)
            ->orderBy('points_cost')
            ->get();
    }

    public function hasStock(): bool
    {
        return $this->inventory === null || $this->inventory > 0;
    }
}
