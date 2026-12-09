<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order;
use App\Models\OrganizerUser;
use App\Models\Reward;
use App\Models\RewardCampaign;
use App\Models\RewardRedemption;
use App\Models\RewardTransaction;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reward catalog, redemption, and host campaign management.
 */
class RewardService
{
    /**
     * The redeemable catalog visible to a user: platform rewards plus rewards
     * created by hosts (host-scoped rewards are visible platform-wide so
     * attendees discover them; hosts manage their own via the campaign tools).
     *
     * @return Collection<int, Reward>
     */
    public function catalog(User $user): Collection
    {
        return Reward::catalogFor($user)->filter(fn (Reward $r) => $r->hasStock())->values();
    }

    /**
     * Redeem a reward for a user, spending points atomically.
     *
     * @return array{success: bool, redemption?: RewardRedemption, error?: string}
     */
    public function redeem(User $user, Reward $reward, ?Order $order = null): array
    {
        if (! $reward->is_active || ! $reward->hasStock()) {
            return ['success' => false, 'error' => 'This reward is not available.'];
        }

        $minPoints = (int) config('rewards.min_redemption_points', 1);
        $points = app(PointsService::class);

        if ($points->balance($user) < $reward->points_cost || $reward->points_cost < $minPoints) {
            return ['success' => false, 'error' => 'Insufficient points for this reward.'];
        }

        try {
            $redemption = DB::transaction(function () use ($user, $reward, $order, $points) {
                // Re-check stock under lock to prevent overselling limited rewards.
                $locked = Reward::where('id', $reward->id)->lockForUpdate()->first();
                if (! $locked || ! $locked->is_active || ! $locked->hasStock()) {
                    throw new \DomainException('This reward is not available.');
                }

                if ($locked->inventory !== null) {
                    $locked->decrement('inventory');
                }

                $points->spend($user, (int) $locked->points_cost, RewardTransaction::TYPE_REDEMPTION, $locked->id, [
                    'reward_id' => $locked->id,
                    'campaign_id' => $locked->campaign_id,
                    'description' => "Redeemed reward: {$locked->name}",
                ]);

                return RewardRedemption::create([
                    'user_id' => $user->id,
                    'reward_id' => $locked->id,
                    'order_id' => $order?->id,
                    'campaign_id' => $locked->campaign_id,
                    'points_spent' => (int) $locked->points_cost,
                    'status' => RewardRedemption::STATUS_COMPLETED,
                    'redeemed_at' => now(),
                ]);
            });
        } catch (\DomainException $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        } catch (\InvalidArgumentException $e) {
            return ['success' => false, 'error' => 'Insufficient points for this reward.'];
        }

        return ['success' => true, 'redemption' => $redemption];
    }

    /**
     * A user's redemption history, newest first.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, RewardRedemption>
     */
    public function historyFor(User $user, int $limit = 50): \Illuminate\Database\Eloquent\Collection
    {
        return RewardRedemption::where('user_id', $user->id)
            ->with('reward')
            ->orderByDesc('redeemed_at')
            ->limit($limit)
            ->get();
    }

    // ------------------------------------------------------------------
    // Host campaign management
    // ------------------------------------------------------------------

    /**
     * Create a reward campaign owned by a host.
     */
    public function createCampaign(User $host, array $data): RewardCampaign
    {
        return RewardCampaign::create([
            'host_id' => $host->id,
            'organizer_id' => $data['organizer_id'] ?? null,
            'event_id' => $data['event_id'] ?? null,
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'points_reward' => (int) $data['points_reward'],
            'start_date' => $data['start_date'] ?? null,
            'end_date' => $data['end_date'] ?? null,
            'is_active' => (bool) ($data['is_active'] ?? true),
        ]);
    }

    /**
     * Update a campaign the host owns.
     */
    public function updateCampaign(RewardCampaign $campaign, array $data): RewardCampaign
    {
        $campaign->fill(array_intersect_key($data, array_flip([
            'name', 'description', 'points_reward', 'start_date', 'end_date', 'is_active',
            'organizer_id', 'event_id',
        ])));
        if (isset($data['points_reward'])) {
            $campaign->points_reward = (int) $data['points_reward'];
        }
        $campaign->save();

        return $campaign;
    }

    /**
     * Campaigns a host manages: their own plus campaigns attached to events they organize.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, RewardCampaign>
     */
    public function campaignsForHost(User $host): \Illuminate\Database\Eloquent\Collection
    {
        $organizerIds = OrganizerUser::where('user_id', $host->id)
            ->where('is_active', true)
            ->pluck('organizer_id')
            ->all();

        return RewardCampaign::withCount(['transactions', 'redemptions'])
            ->where(function ($q) use ($host, $organizerIds) {
                $q->where('host_id', $host->id);
                if ($organizerIds) {
                    $q->orWhereIn('organizer_id', $organizerIds);
                }
            })
            ->orderByDesc('created_at')
            ->get();
    }

    /**
     * Performance analytics for one campaign.
     *
     * @return array<string, mixed>
     */
    public function campaignAnalytics(RewardCampaign $campaign): array
    {
        $transactions = $campaign->transactions()
            ->selectRaw('type, COUNT(*) as entries, SUM(points) as points')
            ->groupBy('type')
            ->get()
            ->keyBy('type');

        $participants = (int) $campaign->transactions()->distinct()->count('user_id');
        $pointsAwarded = (int) $campaign->transactions()->where('points', '>', 0)->sum('points');
        $pointsSpent = abs((int) $campaign->transactions()->where('points', '<', 0)->sum('points'));
        $redemptions = $campaign->redemptions()->count();
        $completed = $campaign->redemptions()->where('status', '!=', RewardRedemption::STATUS_CANCELLED)->count();

        return [
            'campaign' => $campaign,
            'is_live' => $campaign->isLive(),
            'participants' => $participants,
            'points_awarded' => $pointsAwarded,
            'points_redeemed' => $pointsSpent,
            'redemptions' => $redemptions,
            'redemptions_completed' => $completed,
            'by_type' => $transactions,
        ];
    }

    /**
     * Create a host-specific reward (optionally tied to a campaign).
     */
    public function createReward(User $host, array $data): Reward
    {
        return Reward::create([
            'host_id' => $host->id,
            'organizer_id' => $data['organizer_id'] ?? null,
            'campaign_id' => $data['campaign_id'] ?? null,
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'type' => $data['type'] ?? Reward::TYPE_PERK,
            'points_cost' => (int) $data['points_cost'],
            'inventory' => $data['inventory'] ?? null,
            'is_active' => (bool) ($data['is_active'] ?? true),
        ]);
    }
}
