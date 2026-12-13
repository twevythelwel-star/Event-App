<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A host-run rewards campaign: attendees earn bonus points for engaging with
 * the host's event (signups, check-ins, purchases) during the campaign window.
 */
class RewardCampaign extends Model
{
    use HasUuids;

    protected $fillable = [
        'host_id',
        'organizer_id',
        'event_id',
        'name',
        'description',
        'points_reward',
        'start_date',
        'end_date',
        'is_active',
    ];

    protected $casts = [
        'points_reward' => 'integer',
        'start_date' => 'date',
        'end_date' => 'date',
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
     * @return BelongsTo<Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    /**
     * @return HasMany<Reward, $this>
     */
    public function rewards(): HasMany
    {
        return $this->hasMany(Reward::class, 'campaign_id');
    }

    /**
     * @return HasMany<RewardTransaction, $this>
     */
    public function transactions(): HasMany
    {
        return $this->hasMany(RewardTransaction::class, 'campaign_id');
    }

    /**
     * @return HasMany<RewardRedemption, $this>
     */
    public function redemptions(): HasMany
    {
        return $this->hasMany(RewardRedemption::class, 'campaign_id');
    }

    /**
     * Whether the campaign is currently inside its active window.
     */
    public function isLive(): bool
    {
        if (! $this->is_active) {
            return false;
        }
        $today = now()->toDateString();
        if ($this->start_date && $this->start_date->toDateString() > $today) {
            return false;
        }
        if ($this->end_date && $this->end_date->toDateString() < $today) {
            return false;
        }

        return true;
    }

    /**
     * Point-earning campaigns whose window covers the given moment.
     *
     * @return Collection<int, self>
     */
    public static function liveForEvent(?string $eventId = null): Collection
    {
        $today = now()->toDateString();

        return self::query()
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('start_date')->orWhere('start_date', '<=', $today))
            ->where(fn ($q) => $q->whereNull('end_date')->orWhere('end_date', '>=', $today))
            // Global campaigns always apply; event-scoped ones only to their event (a restaurant
            // order has no event, so it can only earn global campaign bonuses).
            ->where(fn ($w) => $w->whereNull('event_id')->when($eventId, fn ($q) => $q->orWhere('event_id', $eventId)))
            ->get();
    }
}
