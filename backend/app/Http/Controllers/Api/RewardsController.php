<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\AccountType;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\OrganizerUser;
use App\Models\Reward;
use App\Models\RewardCampaign;
use App\Models\RewardTransaction;
use App\Services\PointsService;
use App\Services\RewardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Loyalty points, reward catalog/redemption, and host reward-campaign tools.
 * All endpoints are behind auth+active; users only ever see their own balance,
 * ledger, and redemptions.
 */
class RewardsController extends Controller
{
    // ---------------------------------------------------------------
    // Attendee endpoints
    // ---------------------------------------------------------------

    /**
     * The caller's points balance, lifetime total, and recent ledger entries.
     */
    public function points(Request $request): JsonResponse
    {
        $user = $request->user();
        $points = app(PointsService::class);

        $transactions = RewardTransaction::where('user_id', $user->id)
            ->orderByDesc('created_at')
            ->limit(50)
            ->get()
            ->map(fn (RewardTransaction $t) => [
                'id' => $t->id,
                'points' => $t->points,
                'type' => $t->type,
                'description' => $t->description,
                'created_at' => $t->created_at?->toIso8601String(),
            ]);

        return response()->json([
            'balance' => $points->balance($user),
            'lifetime_points' => $points->lifetimePoints($user),
            'transactions' => $transactions,
        ]);
    }

    /**
     * Rewards the caller can redeem.
     */
    public function catalog(Request $request): JsonResponse
    {
        $rewards = app(RewardService::class)->catalog($request->user())
            ->map(fn (Reward $r) => $this->serializeReward($r));

        return response()->json(['data' => $rewards]);
    }

    /**
     * The caller's redemption history.
     */
    public function redemptions(Request $request): JsonResponse
    {
        $history = app(RewardService::class)->historyFor($request->user())
            ->map(fn ($r) => [
                'id' => $r->id,
                'reward' => $r->reward ? $this->serializeReward($r->reward) : null,
                'points_spent' => $r->points_spent,
                'status' => $r->status,
                'redeemed_at' => $r->redeemed_at?->toIso8601String(),
            ]);

        return response()->json(['data' => $history]);
    }

    /**
     * Redeem a catalog reward with the caller's points.
     */
    public function redeem(Request $request, string $rewardId): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        $reward = Reward::where('id', $rewardId)->where('is_active', true)->first();

        if (! $reward) {
            return response()->json(['error' => 'Reward not found.'], 404);
        }

        $result = app(RewardService::class)->redeem($user, $reward);

        if (! $result['success']) {
            if ($request->wantsJson()) {
                return response()->json(['error' => $result['error']], 422);
            }

            return back()->withErrors(['reward' => $result['error']]);
        }

        if (! $request->wantsJson()) {
            return back()->with('success', "Reward redeemed! {$result['redemption']->points_spent} points spent.");
        }

        return response()->json([
            'success' => true,
            'redemption' => [
                'id' => $result['redemption']->id,
                'points_spent' => $result['redemption']->points_spent,
                'redeemed_at' => $result['redemption']->redeemed_at?->toIso8601String(),
            ],
            'balance' => app(PointsService::class)->balance($user->fresh()),
        ], 201);
    }

    // ---------------------------------------------------------------
    // Host campaign endpoints
    // ---------------------------------------------------------------

    /**
     * List the campaigns the host manages, with performance counts.
     */
    public function campaigns(Request $request): JsonResponse
    {
        $campaigns = app(RewardService::class)->campaignsForHost($request->user())
            ->map(fn (RewardCampaign $c) => $this->serializeCampaign($c));

        return response()->json(['data' => $campaigns]);
    }

    /**
     * Create a reward campaign (and optionally its first reward).
     */
    public function storeCampaign(Request $request): JsonResponse|RedirectResponse
    {
        $validator = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            'points_reward' => ['required', 'integer', 'min:1', 'max:1000000'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'is_active' => ['nullable', 'boolean'],
            'organizer_id' => ['nullable', 'string', 'max:100'],
            'event_id' => ['nullable', 'string', 'max:100'],
        ]);

        if ($validator->fails()) {
            if ($request->wantsJson()) {
                return response()->json(['errors' => $validator->errors()], 422);
            }

            return back()->withErrors($validator->errors());
        }

        $this->assertHost($request);
        $validated = $this->authorizeTenantScope($request, $validator->validated());

        $campaign = app(RewardService::class)->createCampaign($request->user(), $validated);

        if (! $request->wantsJson()) {
            return redirect()->route('host.reward-campaigns')->with('success', 'Campaign created.');
        }

        return response()->json(['data' => $this->serializeCampaign($campaign)], 201);
    }

    /**
     * Update a campaign owned by the host.
     */
    public function updateCampaign(Request $request, string $campaignId): JsonResponse|RedirectResponse
    {
        $campaign = $this->findOwnedCampaign($request, $campaignId);
        if (! $campaign) {
            return response()->json(['error' => 'Campaign not found.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            'points_reward' => ['sometimes', 'required', 'integer', 'min:1', 'max:1000000'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'is_active' => ['nullable', 'boolean'],
            'organizer_id' => ['nullable', 'string', 'max:100'],
            'event_id' => ['nullable', 'string', 'max:100'],
        ]);

        if ($validator->fails()) {
            if ($request->wantsJson()) {
                return response()->json(['errors' => $validator->errors()], 422);
            }

            return back()->withErrors($validator->errors());
        }

        $validated = $this->authorizeTenantScope($request, $validator->validated());
        $campaign = app(RewardService::class)->updateCampaign($campaign, $validated);

        if (! $request->wantsJson()) {
            return redirect()->route('host.reward-campaigns')->with('success', 'Campaign updated.');
        }

        return response()->json(['data' => $this->serializeCampaign($campaign->fresh())]);
    }

    /**
     * Campaign performance analytics.
     */
    public function campaignAnalytics(Request $request, string $campaignId): JsonResponse
    {
        $campaign = $this->findOwnedCampaign($request, $campaignId);
        if (! $campaign) {
            return response()->json(['error' => 'Campaign not found.'], 404);
        }

        return response()->json(['data' => app(RewardService::class)->campaignAnalytics($campaign)]);
    }

    /**
     * List rewards the host created.
     */
    public function hostRewards(Request $request): JsonResponse
    {
        $rewards = Reward::where('host_id', $request->user()->id)
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (Reward $r) => $this->serializeReward($r));

        return response()->json(['data' => $rewards]);
    }

    /**
     * Create a host-specific reward.
     */
    public function storeReward(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            'type' => ['required', 'string', 'in:discount,perk,merchandise'],
            'points_cost' => ['required', 'integer', 'min:1', 'max:1000000'],
            'inventory' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
            'campaign_id' => ['nullable', 'uuid'],
            'organizer_id' => ['nullable', 'string', 'max:100'],
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $this->assertHost($request);

        $data = $this->authorizeTenantScope($request, $validator->validated());
        if (! empty($data['campaign_id'])) {
            // The campaign must belong to this host.
            $owned = RewardCampaign::where('id', $data['campaign_id'])
                ->where(function ($q) use ($request) {
                    $q->where('host_id', $request->user()->id)
                        ->orWhereIn('organizer_id', OrganizerUser::where('user_id', $request->user()->id)->where('is_active', true)->pluck('organizer_id'));
                })
                ->exists();
            if (! $owned) {
                return response()->json(['error' => 'Campaign not found.'], 404);
            }
        }

        $reward = app(RewardService::class)->createReward($request->user(), $data);

        return response()->json(['data' => $this->serializeReward($reward)], 201);
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    /**
     * Hosts (and system admins) may manage campaigns. Others get 403.
     */
    private function assertHost(Request $request): void
    {
        $user = $request->user();
        abort_unless(
            $user->hasRole(AccountType::EVENT_HOST) || $user->hasRole(AccountType::SYSTEM_ADMIN),
            403,
            'Only event hosts can manage reward campaigns.'
        );
    }

    /**
     * Verify that any submitted organizer_id or event_id belongs to an organizer the caller manages.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function authorizeTenantScope(Request $request, array $data): array
    {
        $user = $request->user();
        $isAdmin = $user->hasRole(AccountType::SYSTEM_ADMIN);
        $allowedOrganizers = $isAdmin
            ? null
            : OrganizerUser::where('user_id', $user->id)
                ->where('is_active', true)
                ->pluck('organizer_id')
                ->map(fn ($id) => (string) $id)
                ->all();

        if (! empty($data['organizer_id']) && ! $isAdmin) {
            abort_unless(
                in_array((string) $data['organizer_id'], $allowedOrganizers, true),
                403,
                'You do not belong to the selected organizer.'
            );
        }

        if (! empty($data['event_id'])) {
            $event = Event::withoutGlobalScopes()->find($data['event_id']);
            abort_unless($event !== null, 404, 'Event not found.');

            if (! $isAdmin) {
                abort_unless(
                    in_array((string) $event->organizer_id, $allowedOrganizers, true),
                    403,
                    'You do not manage the selected event.'
                );
            }

            if (! empty($data['organizer_id'])) {
                abort_unless(
                    (string) $data['organizer_id'] === (string) $event->organizer_id,
                    422,
                    'The selected event does not belong to the selected organizer.'
                );
            } else {
                $data['organizer_id'] = (string) $event->organizer_id;
            }
        }

        return $data;
    }

    /**
     * Find a campaign the user may manage (their own, or one in an organizer they belong to).
     */
    private function findOwnedCampaign(Request $request, string $campaignId): ?RewardCampaign
    {
        $user = $request->user();
        $organizerIds = OrganizerUser::where('user_id', $user->id)
            ->where('is_active', true)
            ->pluck('organizer_id')
            ->all();

        return RewardCampaign::where('id', $campaignId)
            ->where(function ($q) use ($user, $organizerIds) {
                $q->where('host_id', $user->id);
                if ($organizerIds) {
                    $q->orWhereIn('organizer_id', $organizerIds);
                }
            })
            ->first();
    }

    private function serializeReward(Reward $r): array
    {
        return [
            'id' => $r->id,
            'name' => $r->name,
            'description' => $r->description,
            'type' => $r->type,
            'points_cost' => $r->points_cost,
            'inventory' => $r->inventory,
            'is_active' => (bool) $r->is_active,
            'campaign_id' => $r->campaign_id,
            'host_id' => $r->host_id,
        ];
    }

    private function serializeCampaign(RewardCampaign $c): array
    {
        return [
            'id' => $c->id,
            'name' => $c->name,
            'description' => $c->description,
            'points_reward' => $c->points_reward,
            'start_date' => $c->start_date?->toDateString(),
            'end_date' => $c->end_date?->toDateString(),
            'is_active' => (bool) $c->is_active,
            'is_live' => $c->isLive(),
            'event_id' => $c->event_id,
            'transactions_count' => $c->transactions_count ?? null,
            'redemptions_count' => $c->redemptions_count ?? null,
        ];
    }
}
