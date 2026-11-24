<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order;
use App\Models\ReferralCode;
use App\Models\RewardTransaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Referral tracking: each user gets one shareable code; a referred user's first
 * paid order converts the referral and rewards both sides, subject to
 * anti-fraud checks (self-referral, repeat conversion, per-window cap).
 */
class ReferralService
{
    /**
     * Get (creating if needed) the user's referral code record.
     */
    public function codeFor(User $user): ReferralCode
    {
        return ReferralCode::firstOrCreate(
            ['user_id' => $user->id],
            [
                'code' => ReferralCode::generateCode(),
                'uses_count' => 0,
                'rewards_given' => 0,
                'is_active' => true,
            ]
        );
    }

    /**
     * The user's referral code string, generating the record lazily.
     */
    public function codeStringFor(User $user): string
    {
        return $this->codeFor($user)->code;
    }

    /**
     * Validate a referral code and attach it to a newly registered user.
     * Returns true when the code was accepted; false when invalid/self/duplicate
     * (registration must never fail because of a bad referral code).
     */
    public function attachToNewUser(User $user, ?string $code): bool
    {
        if (! $code) {
            return false;
        }

        $referral = ReferralCode::findActive($code);
        if (! $referral) {
            return false;
        }

        // Fraud prevention: no self-referral.
        if ((int) $referral->user_id === (int) $user->id) {
            return false;
        }

        // A user can only ever be referred once.
        if ($user->referred_by_user_id !== null) {
            return false;
        }

        $user->referred_by_user_id = $referral->user_id;
        $user->referred_by_code = $referral->code;
        $user->save();

        $referral->recordUse();

        return true;
    }

    /**
     * Called when a user's order becomes paid. If this is the user's first paid
     * order and they were referred, convert the referral and award points to
     * both sides (subject to fraud checks). Safe to call repeatedly.
     */
    public function maybeConvertReferral(User $user, Order $order): void
    {
        if (! $user->referred_by_user_id) {
            return;
        }

        // Only the referee's first paid order converts.
        if (! config('rewards.referral_conversion_requires_paid_order', true)) {
            return;
        }

        $paidOrders = Order::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->where('status', 'paid')
            ->count();

        if ($paidOrders !== 1) {
            return;
        }

        $this->convert($user, $order);
    }

    /**
     * Award referral points to referrer and referee. Idempotent per referee user.
     */
    public function convert(User $referee, Order $order): bool
    {
        $referrerId = $referee->referred_by_user_id;
        if (! $referrerId) {
            return false;
        }

        $referrer = User::find($referrerId);
        if (! $referrer || $referrer->trashed()) {
            return false;
        }

        // Self-referral guard (defensive; attach already blocks it).
        if ((int) $referrer->id === (int) $referee->id) {
            return false;
        }

        $points = app(PointsService::class);
        $referrerPoints = (int) config('rewards.referral_referrer_points', 250);
        $refereePoints = (int) config('rewards.referral_referee_points', 100);

        return DB::transaction(function () use ($referrer, $referee, $points, $referrerPoints, $refereePoints) {
            // Idempotency: one conversion per referee, keyed on the referee's user id.
            $already = RewardTransaction::where('type', RewardTransaction::TYPE_REFERRAL)
                ->where('reference_id', (string) $referee->id.':referrer')
                ->exists();
            if ($already) {
                return false;
            }

            // Fraud cap: max rewarded conversions per referrer per rolling window.
            $maxPerWindow = (int) config('rewards.referral_max_rewards_per_window', 20);
            $windowDays = (int) config('rewards.referral_window_days', 30);
            if ($maxPerWindow > 0) {
                $recent = RewardTransaction::where('user_id', $referrer->id)
                    ->where('type', RewardTransaction::TYPE_REFERRAL)
                    ->where('points', '>', 0)
                    ->where('description', 'like', 'Referral reward%')
                    ->where('created_at', '>=', now()->subDays($windowDays))
                    ->count();
                if ($recent >= $maxPerWindow) {
                    return false;
                }
            }

            $points->award($referrer, $referrerPoints, RewardTransaction::TYPE_REFERRAL, $referee->id.':referrer', [
                'description' => "Referral reward: {$referee->name} made their first purchase",
            ]);
            $points->award($referee, $refereePoints, RewardTransaction::TYPE_REFERRAL, $referee->id.':referee', [
                'description' => 'Welcome bonus for joining via referral',
            ]);

            $referralCode = ReferralCode::where('user_id', $referrer->id)->first();
            $referralCode?->recordReward();

            return true;
        });
    }

    /**
     * Dashboard data for the referral UI: code, counts, and recent conversions.
     *
     * @return array<string, mixed>
     */
    public function dashboardFor(User $user): array
    {
        $code = $this->codeFor($user);

        $referred = User::where('referred_by_user_id', $user->id)
            ->orderByDesc('created_at')
            ->limit(50)
            ->get(['id', 'name', 'email', 'created_at', 'referred_by_code']);

        $convertedIds = RewardTransaction::where('type', RewardTransaction::TYPE_REFERRAL)
            ->where('reference_id', 'like', '%:referrer')
            ->where('user_id', $user->id)
            ->pluck('reference_id')
            ->map(fn ($ref) => (int) explode(':', (string) $ref)[0])
            ->all();

        $convertedCount = count(array_intersect($convertedIds, $referred->pluck('id')->map(fn ($id) => (int) $id)->all()));

        $pointsEarned = (int) RewardTransaction::where('user_id', $user->id)
            ->where('type', RewardTransaction::TYPE_REFERRAL)
            ->where('points', '>', 0)
            ->sum('points');

        return [
            'code' => $code->code,
            'is_active' => (bool) $code->is_active,
            'signups' => $code->uses_count,
            'rewards_given' => $code->rewards_given,
            'converted' => $convertedCount,
            'points_earned' => $pointsEarned,
            'referred_users' => $referred,
        ];
    }
}
