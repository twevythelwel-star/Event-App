<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Event;
use App\Models\Order;
use App\Models\RewardCampaign;
use App\Models\RewardTransaction;
use App\Models\User;
use App\Models\UserPoints;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Loyalty points ledger. Every balance change goes through award()/spend() so
 * the user_points row and the reward_transactions ledger stay consistent.
 * Awards are idempotent per (user, type, reference_id) via the ledger's unique
 * index — safe to call from payment/check-in hooks that may fire twice.
 */
class PointsService
{
    /**
     * The user's current spendable balance, applying lazy expiration when configured.
     */
    public function balance(User $user): int
    {
        $this->expireIfNeeded($user);

        return (int) ($user->points()->value('points_balance') ?? 0);
    }

    /**
     * The user's all-time earned points.
     */
    public function lifetimePoints(User $user): int
    {
        return (int) ($user->points()->value('lifetime_points') ?? 0);
    }

    /**
     * Ensure a user_points row exists and return it.
     */
    public function accountFor(User $user): UserPoints
    {
        return UserPoints::firstOrCreate(
            ['user_id' => $user->id],
            ['points_balance' => 0, 'lifetime_points' => 0]
        );
    }

    /**
     * Award points to a user. Returns the ledger entry, or null when the award
     * was a duplicate (same type + reference already recorded) or non-positive.
     *
     * @param  array{campaign_id?: string|null, reward_id?: string|null, description?: string|null, created_by?: int|null}  $meta
     */
    public function award(User $user, int $points, string $type, ?string $referenceId = null, array $meta = []): ?RewardTransaction
    {
        if ($points <= 0 || ! in_array($type, RewardTransaction::TYPES, true)) {
            return null;
        }

        return DB::transaction(function () use ($user, $points, $type, $referenceId, $meta) {
            // Idempotency: the unique (user_id, type, reference_id) index guards
            // against double-awards from retried hooks.
            if ($referenceId !== null) {
                $existing = RewardTransaction::where('user_id', $user->id)
                    ->where('type', $type)
                    ->where('reference_id', $referenceId)
                    ->first();
                if ($existing) {
                    return null;
                }
            }

            $account = UserPoints::where('user_id', $user->id)->lockForUpdate()->first()
                ?? $this->accountFor($user);

            $account->points_balance = (int) $account->points_balance + $points;
            $account->lifetime_points = (int) $account->lifetime_points + $points;
            $this->applyExpiryWindow($account);
            $account->save();

            return RewardTransaction::create([
                'user_id' => $user->id,
                'points' => $points,
                'type' => $type,
                'reference_id' => $referenceId,
                'campaign_id' => $meta['campaign_id'] ?? null,
                'reward_id' => $meta['reward_id'] ?? null,
                'description' => $meta['description'] ?? null,
                'created_by' => $meta['created_by'] ?? null,
            ]);
        });
    }

    /**
     * Spend points (redemption). Throws when the balance is insufficient.
     * Returns the negative ledger entry.
     */
    public function spend(User $user, int $points, string $type, ?string $referenceId = null, array $meta = []): RewardTransaction
    {
        if ($points <= 0) {
            throw new \InvalidArgumentException('Points must be positive.');
        }

        return DB::transaction(function () use ($user, $points, $type, $referenceId, $meta) {
            $this->expireIfNeeded($user);

            $account = UserPoints::where('user_id', $user->id)->lockForUpdate()->first()
                ?? $this->accountFor($user);

            if ((int) $account->points_balance < $points) {
                throw new \DomainException('Insufficient points balance.');
            }

            $account->points_balance = (int) $account->points_balance - $points;
            $account->save();

            return RewardTransaction::create([
                'user_id' => $user->id,
                'points' => -$points,
                'type' => $type,
                'reference_id' => $referenceId,
                'campaign_id' => $meta['campaign_id'] ?? null,
                'reward_id' => $meta['reward_id'] ?? null,
                'description' => $meta['description'] ?? null,
                'created_by' => $meta['created_by'] ?? null,
            ]);
        });
    }

    /**
     * Award purchase points for an order that just became paid, plus early-bird
     * bonus points and live campaign bonuses. Idempotent per order.
     */
    public function awardForOrder(Order $order): void
    {
        $user = $order->user;
        if (! $user) {
            return;
        }

        $rate = (float) config('rewards.points_per_currency_unit', 1);
        if ($rate > 0 && (int) $order->total_minor > 0) {
            $major = Money::ofMinor((int) $order->total_minor, $order->currency ?: 'USD')->toMajorNumber();
            $points = (int) floor($major * $rate);
            $this->award($user, $points, RewardTransaction::TYPE_PURCHASE, (string) $order->id, [
                'description' => "Purchase points for order {$order->order_number}",
            ]);
        }

        // Early-purchase bonus: order placed inside the configured window before the event.
        $windowHours = (int) config('rewards.early_purchase_window_hours', 72);
        $bonus = (int) config('rewards.early_purchase_points', 25);
        if ($bonus > 0 && $windowHours > 0 && $order->created_at && $this->isEarlyPurchase($order, $windowHours)) {
            $this->award($user, $bonus, RewardTransaction::TYPE_EARLY_PURCHASE, (string) $order->id, [
                'description' => "Early purchase bonus for order {$order->order_number}",
            ]);
        }

        // Live host campaigns scoped to this order's event. The campaign id is
        // part of the reference so multiple campaigns can each award once.
        foreach (RewardCampaign::liveForEvent($order->event_id ? (string) $order->event_id : null) as $campaign) {
            $this->award($user, (int) $campaign->points_reward, RewardTransaction::TYPE_CAMPAIGN, $order->id.':'.$campaign->id, [
                'campaign_id' => $campaign->id,
                'description' => "Campaign bonus: {$campaign->name}",
            ]);
        }

        // A referred user's first paid order converts the referral.
        app(ReferralService::class)->maybeConvertReferral($user, $order);
    }

    /**
     * Award attendance points when a ticket is admitted at the gate. Idempotent per order.
     */
    public function awardForAttendance(Order $order): void
    {
        $user = $order->user;
        if (! $user) {
            return;
        }

        $points = (int) config('rewards.attendance_points', 50);
        if ($points <= 0) {
            return;
        }

        $this->award($user, $points, RewardTransaction::TYPE_ATTENDANCE, (string) $order->id, [
            'description' => "Attendance points for event check-in ({$order->order_number})",
        ]);

        foreach (RewardCampaign::liveForEvent($order->event_id ? (string) $order->event_id : null) as $campaign) {
            $this->award($user, (int) $campaign->points_reward, RewardTransaction::TYPE_CAMPAIGN, $order->id.':'.$campaign->id.':attendance', [
                'campaign_id' => $campaign->id,
                'description' => "Campaign bonus: {$campaign->name}",
            ]);
        }
    }

    /**
     * Whether the order was placed early enough before the event to qualify.
     */
    private function isEarlyPurchase(Order $order, int $windowHours): bool
    {
        $event = $order->event;
        if (! $event) {
            return false;
        }

        $startsAt = $event->starts_at ?? ($event->event_date_iso ? Carbon::parse($event->event_date_iso) : null);
        if (! $startsAt) {
            return false;
        }

        return $order->created_at !== null
            && $order->created_at->lessThanOrEqualTo($startsAt->copy()->subHours($windowHours));
    }

    /**
     * Lazily expire points when REWARDS_POINTS_EXPIRY_DAYS is configured.
     * Points expire FIFO against the oldest unexpired earn entries.
     */
    public function expireIfNeeded(User $user): void
    {
        $days = config('rewards.points_expiry_days');
        if ($days === null) {
            return;
        }

        $account = $user->points;
        if (! $account || (int) $account->points_balance <= 0) {
            return;
        }

        DB::transaction(function () use ($user, $days) {
            $locked = UserPoints::where('user_id', $user->id)->lockForUpdate()->first();
            if (! $locked || (int) $locked->points_balance <= 0) {
                return;
            }

            // Points earned more than $days ago are expired. Approximation:
            // expire the oldest positive ledger entries until balance matches
            // the sum of still-valid entries.
            $cutoff = now()->subDays((int) $days);
            $validEarned = (int) RewardTransaction::where('user_id', $user->id)
                ->where('points', '>', 0)
                ->where('created_at', '>', $cutoff)
                ->sum('points');
            $spent = (int) RewardTransaction::where('user_id', $user->id)
                ->where('points', '<', 0)
                ->where('type', '!=', RewardTransaction::TYPE_EXPIRATION)
                ->sum('points'); // negative

            // Balance should not exceed what unexpired earns minus spends allow.
            $maxValid = max(0, $validEarned + $spent);
            $toExpire = (int) $locked->points_balance - $maxValid;
            if ($toExpire <= 0) {
                return;
            }

            $locked->points_balance = $maxValid;
            if ($locked->points_expire_at === null) {
                $locked->points_expire_at = $cutoff;
            }
            $locked->save();

            RewardTransaction::create([
                'user_id' => $user->id,
                'points' => -$toExpire,
                'type' => RewardTransaction::TYPE_EXPIRATION,
                'description' => "Points expired after {$days} days",
            ]);
        });
    }

    /**
     * Refresh the rolling expiry window when new points are earned.
     */
    private function applyExpiryWindow(UserPoints $account): void
    {
        $days = config('rewards.points_expiry_days');
        if ($days !== null && $account->points_expire_at === null) {
            $account->points_expire_at = now()->addDays((int) $days);
        }
    }
}
