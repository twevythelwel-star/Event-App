<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Organizer;
use App\Models\ReferralCode;
use App\Models\Reward;
use App\Models\RewardCampaign;
use App\Models\RewardTransaction;
use App\Models\User;
use App\Models\UserRole;
use App\Services\PointsService;
use App\Services\ReferralService;
use App\Services\RewardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * EVENTBITE Rewards System (Phase 3): points ledger, referrals, redemption,
 * and host reward campaigns.
 */
class RewardsSystemTest extends TestCase
{
    use RefreshDatabase;

    private Organizer $organizer;

    private int $orderSeq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->organizer = Organizer::create(['name' => 'Rewards Org', 'slug' => 'rewards-org']);
    }

    private function user(string $role = 'attendee'): User
    {
        $user = User::factory()->create(['status' => 'active']);
        UserRole::create(['user_id' => $user->id, 'role' => $role, 'is_active' => true, 'assigned_at' => now()]);

        return $user;
    }

    private function host(): User
    {
        return $this->user('event_host');
    }

    /**
     * A minimal paid order owned by the given user.
     */
    private function orderFor(User $user, int $totalMinor = 10000, string $status = 'paid', ?\DateTimeInterface $createdAt = null): Order
    {
        $this->orderSeq++;

        $order = Order::withoutGlobalScopes()->create([
            'organizer_id' => $this->organizer->id,
            'event_id' => null,
            'user_id' => $user->id,
            'ticket_code' => 'SFF-TEST'.str_pad((string) $this->orderSeq, 4, '0', STR_PAD_LEFT),
            'order_number' => 'ORD-TEST-'.str_pad((string) $this->orderSeq, 6, '0', STR_PAD_LEFT),
            'customer_name' => $user->name,
            'customer_phone' => '+18765550100',
            'email' => $user->email,
            'method' => 'cash',
            'subtotal' => $totalMinor / 100,
            'total_amount' => $totalMinor / 100,
            'amount_paid' => $status === 'paid' ? $totalMinor / 100 : 0,
            'subtotal_minor' => $totalMinor,
            'total_minor' => $totalMinor,
            'amount_paid_minor' => $status === 'paid' ? $totalMinor : 0,
            'currency' => 'USD',
            'status' => $status,
            'fulfillment_status' => 'unprepared',
            'authorized_unpaid' => false,
            'secure_ticket_token' => 'tok_'.Str::random(20),
            'all_handed_over' => false,
        ]);

        if ($createdAt) {
            $order->created_at = $createdAt;
            $order->save();
        }

        return $order->fresh(['user', 'event']);
    }

    // ---------------------------------------------------------------
    // PointsService
    // ---------------------------------------------------------------

    public function test_points_are_awarded_and_balance_tracked(): void
    {
        $user = $this->user();
        $points = app(PointsService::class);

        $this->assertSame(0, $points->balance($user));

        $entry = $points->award($user, 100, RewardTransaction::TYPE_PURCHASE, 'ref-1', ['description' => 'Test award']);
        $this->assertNotNull($entry);
        $this->assertSame(100, $points->balance($user->fresh()));
        $this->assertSame(100, $points->lifetimePoints($user->fresh()));
        $this->assertDatabaseHas('reward_transactions', [
            'user_id' => $user->id,
            'points' => 100,
            'type' => 'purchase',
            'reference_id' => 'ref-1',
        ]);
    }

    public function test_duplicate_award_with_same_reference_is_idempotent(): void
    {
        $user = $this->user();
        $points = app(PointsService::class);

        $points->award($user, 50, RewardTransaction::TYPE_ATTENDANCE, 'order-1');
        $second = $points->award($user, 50, RewardTransaction::TYPE_ATTENDANCE, 'order-1');

        $this->assertNull($second);
        $this->assertSame(50, $points->balance($user->fresh()));
        $this->assertSame(1, RewardTransaction::where('user_id', $user->id)->count());
    }

    public function test_spend_deducts_balance_and_rejects_overdraft(): void
    {
        $user = $this->user();
        $points = app(PointsService::class);
        $points->award($user, 40, RewardTransaction::TYPE_PURCHASE, 'ref-x');

        $points->spend($user, 25, RewardTransaction::TYPE_REDEMPTION, 'reward-1');
        $this->assertSame(15, $points->balance($user->fresh()));

        $this->expectException(\DomainException::class);
        $points->spend($user, 100, RewardTransaction::TYPE_REDEMPTION, 'reward-2');
    }

    public function test_award_for_order_grants_purchase_points_per_currency_unit(): void
    {
        config(['rewards.points_per_currency_unit' => 1]);
        $user = $this->user();
        $order = $this->orderFor($user, 10000); // $100.00 → 100 points

        app(PointsService::class)->awardForOrder($order);

        $this->assertSame(100, app(PointsService::class)->balance($user->fresh()));
        $this->assertDatabaseHas('reward_transactions', [
            'user_id' => $user->id,
            'type' => 'purchase',
            'reference_id' => (string) $order->id,
        ]);
    }

    public function test_award_for_order_is_idempotent_and_skips_guest_orders(): void
    {
        config(['rewards.points_per_currency_unit' => 1, 'rewards.early_purchase_points' => 0]);
        $user = $this->user();
        $order = $this->orderFor($user, 5000);
        $points = app(PointsService::class);

        $points->awardForOrder($order);
        $points->awardForOrder($order); // retried hook

        $this->assertSame(50, $points->balance($user->fresh()));

        // Guest order (no user) earns nothing and does not error.
        $guestOwner = $this->user();
        $guest = $this->orderFor($guestOwner, 5000);
        $guest->user_id = null;
        $guest->save();
        $points->awardForOrder($guest->fresh());
        $this->assertSame(0, RewardTransaction::where('reference_id', (string) $guest->id)->count());
    }

    public function test_attendance_points_awarded_once_per_order(): void
    {
        config(['rewards.attendance_points' => 50]);
        $user = $this->user();
        $order = $this->orderFor($user, 1000);
        $points = app(PointsService::class);

        $points->awardForAttendance($order);
        $points->awardForAttendance($order);

        $this->assertSame(50, $points->balance($user->fresh()));
        $this->assertDatabaseHas('reward_transactions', [
            'user_id' => $user->id,
            'type' => 'attendance',
            'reference_id' => (string) $order->id,
        ]);
    }

    public function test_live_campaign_awards_bonus_points_on_purchase_and_attendance(): void
    {
        $host = $this->host();
        $user = $this->user();
        $campaign = RewardCampaign::create([
            'host_id' => $host->id,
            'name' => 'Launch Bonus',
            'points_reward' => 75,
            'start_date' => now()->subDay()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
            'is_active' => true,
        ]);

        $order = $this->orderFor($user, 2000);
        $points = app(PointsService::class);
        $points->awardForOrder($order);
        $points->awardForAttendance($order);

        // purchase (20) + campaign on purchase (75) + attendance (50) + campaign on attendance (75) = 220
        $this->assertSame(220, $points->balance($user->fresh()));
        $this->assertSame(2, RewardTransaction::where('user_id', $user->id)->where('type', 'campaign')->count());
    }

    public function test_expired_campaign_awards_nothing(): void
    {
        $host = $this->host();
        RewardCampaign::create([
            'host_id' => $host->id,
            'name' => 'Old Campaign',
            'points_reward' => 500,
            'start_date' => now()->subDays(10)->toDateString(),
            'end_date' => now()->subDays(5)->toDateString(),
            'is_active' => true,
        ]);

        $user = $this->user();
        $order = $this->orderFor($user, 2000);
        app(PointsService::class)->awardForOrder($order);

        $this->assertSame(20, app(PointsService::class)->balance($user->fresh()));
    }

    // ---------------------------------------------------------------
    // ReferralService
    // ---------------------------------------------------------------

    public function test_referral_code_is_generated_once_and_unique(): void
    {
        $user = $this->user();
        $service = app(ReferralService::class);

        $code1 = $service->codeStringFor($user);
        $code2 = $service->codeStringFor($user->fresh());

        $this->assertSame($code1, $code2);
        $this->assertSame(1, ReferralCode::where('user_id', $user->id)->count());
        $this->assertTrue(ReferralCode::findActive($code1) !== null);
    }

    public function test_referral_attach_rejects_self_and_invalid_codes(): void
    {
        $referrer = $this->user();
        $service = app(ReferralService::class);
        $code = $service->codeStringFor($referrer);

        // Self-referral is refused.
        $this->assertFalse($service->attachToNewUser($referrer, $code));
        $this->assertNull($referrer->fresh()->referred_by_user_id);

        // Unknown code is refused.
        $newUser = $this->user();
        $this->assertFalse($service->attachToNewUser($newUser, 'NOPE1234'));
        $this->assertNull($newUser->fresh()->referred_by_user_id);
    }

    public function test_referral_converts_on_first_paid_order_rewarding_both_sides(): void
    {
        config([
            'rewards.referral_referrer_points' => 250,
            'rewards.referral_referee_points' => 100,
            'rewards.points_per_currency_unit' => 0,
            'rewards.early_purchase_points' => 0,
        ]);

        $referrer = $this->user();
        $service = app(ReferralService::class);
        $code = $service->codeStringFor($referrer);

        $referee = $this->user();
        $this->assertTrue($service->attachToNewUser($referee, $code));
        $this->assertSame((int) $referrer->id, (int) $referee->fresh()->referred_by_user_id);
        $this->assertSame(1, (int) ReferralCode::where('user_id', $referrer->id)->value('uses_count'));

        $order = $this->orderFor($referee, 5000);
        app(PointsService::class)->awardForOrder($order);

        $this->assertSame(250, app(PointsService::class)->balance($referrer->fresh()));
        $this->assertSame(100, app(PointsService::class)->balance($referee->fresh()));
        $this->assertSame(1, ReferralCode::where('user_id', $referrer->id)->value('rewards_given'));

        // Second paid order does not re-award.
        $order2 = $this->orderFor($referee, 5000);
        app(PointsService::class)->awardForOrder($order2);
        $this->assertSame(250, app(PointsService::class)->balance($referrer->fresh()));
    }

    public function test_referral_requires_a_paid_order_to_convert(): void
    {
        config(['rewards.points_per_currency_unit' => 0, 'rewards.early_purchase_points' => 0]);
        $referrer = $this->user();
        $service = app(ReferralService::class);
        $referee = $this->user();
        $service->attachToNewUser($referee, $service->codeStringFor($referrer));

        // An unpaid order is not 'paid', so no conversion happens even if the hook runs.
        $order = $this->orderFor($referee, 5000, 'awaiting_payment');
        app(PointsService::class)->awardForOrder($order);

        $this->assertSame(0, app(PointsService::class)->balance($referrer->fresh()));
        $this->assertSame(0, app(PointsService::class)->balance($referee->fresh()));
    }

    // ---------------------------------------------------------------
    // RewardService redemption
    // ---------------------------------------------------------------

    public function test_reward_redemption_spends_points_and_records_history(): void
    {
        $user = $this->user();
        $points = app(PointsService::class);
        $points->award($user, 300, RewardTransaction::TYPE_PURCHASE, 'seed');

        $reward = Reward::create([
            'name' => 'Free T-Shirt',
            'type' => 'merchandise',
            'points_cost' => 250,
            'inventory' => 10,
            'is_active' => true,
        ]);

        $result = app(RewardService::class)->redeem($user, $reward);

        $this->assertTrue($result['success']);
        $this->assertSame(50, $points->balance($user->fresh()));
        $this->assertDatabaseHas('reward_redemptions', [
            'user_id' => $user->id,
            'reward_id' => $reward->id,
            'points_spent' => 250,
            'status' => 'completed',
        ]);
        $this->assertSame(9, (int) $reward->fresh()->inventory);
    }

    public function test_redemption_rejects_insufficient_points_and_out_of_stock(): void
    {
        $user = $this->user();
        app(PointsService::class)->award($user, 100, RewardTransaction::TYPE_PURCHASE, 'seed');

        $reward = Reward::create(['name' => 'VIP Upgrade', 'type' => 'perk', 'points_cost' => 500, 'is_active' => true]);
        $result = app(RewardService::class)->redeem($user, $reward);
        $this->assertFalse($result['success']);
        $this->assertSame(100, app(PointsService::class)->balance($user->fresh()));

        $soldOut = Reward::create(['name' => 'Gone', 'type' => 'perk', 'points_cost' => 10, 'inventory' => 0, 'is_active' => true]);
        $result = app(RewardService::class)->redeem($user, $soldOut);
        $this->assertFalse($result['success']);
    }

    // ---------------------------------------------------------------
    // API endpoints & authorization
    // ---------------------------------------------------------------

    public function test_points_endpoint_only_shows_own_data(): void
    {
        $user = $this->user();
        $other = $this->user();
        app(PointsService::class)->award($user, 120, RewardTransaction::TYPE_PURCHASE, 'mine');
        app(PointsService::class)->award($other, 999, RewardTransaction::TYPE_PURCHASE, 'theirs');

        $this->actingAs($user)->getJson('/api/v1/rewards/points')
            ->assertOk()
            ->assertJsonPath('balance', 120)
            ->assertJsonCount(1, 'transactions');
    }

    public function test_catalog_and_redemption_endpoints(): void
    {
        $user = $this->user();
        app(PointsService::class)->award($user, 200, RewardTransaction::TYPE_PURCHASE, 'seed');
        $reward = Reward::create(['name' => 'Discount', 'type' => 'discount', 'points_cost' => 100, 'is_active' => true]);

        $this->actingAs($user)->getJson('/api/v1/rewards/catalog')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->actingAs($user)->postJson("/api/v1/rewards/redeem/{$reward->id}")
            ->assertCreated()
            ->assertJsonPath('balance', 100);

        $this->assertDatabaseHas('reward_redemptions', ['user_id' => $user->id, 'reward_id' => $reward->id]);
    }

    public function test_referral_dashboard_endpoint(): void
    {
        $user = $this->user();
        $this->actingAs($user)->getJson('/api/v1/referrals')
            ->assertOk()
            ->assertJsonStructure(['data' => ['code', 'signups', 'converted', 'points_earned']]);
    }

    public function test_host_campaign_crud_and_authorization(): void
    {
        $host = $this->host();
        $attendee = $this->user();

        // Attendees cannot create campaigns.
        $this->actingAs($attendee)->postJson('/api/v1/host/reward-campaigns', [
            'name' => 'Nope', 'points_reward' => 10,
        ])->assertForbidden();

        // Asking for the campaigns page as JSON gets a JSON 403, not a server error.
        $this->actingAs($attendee)->getJson(route('host.reward-campaigns'))
            ->assertForbidden()
            ->assertJson(['error' => 'Forbidden']);

        // Host can create, list, update, and view analytics.
        $create = $this->actingAs($host)->postJson('/api/v1/host/reward-campaigns', [
            'name' => 'Host Bonus',
            'description' => 'Earn for checking in',
            'points_reward' => 60,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDays(30)->toDateString(),
        ])->assertCreated();

        $campaignId = $create->json('data.id');
        $this->assertNotEmpty($campaignId);

        $this->actingAs($host)->getJson('/api/v1/host/reward-campaigns')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->actingAs($host)->patchJson("/api/v1/host/reward-campaigns/{$campaignId}", [
            'points_reward' => 80,
            'is_active' => false,
        ])->assertOk()->assertJsonPath('data.points_reward', 80);

        $this->actingAs($host)->getJson("/api/v1/host/reward-campaigns/{$campaignId}/analytics")
            ->assertOk()
            ->assertJsonPath('data.campaign.id', $campaignId);

        // Another host cannot see or modify it.
        $otherHost = $this->host();
        $this->actingAs($otherHost)->patchJson("/api/v1/host/reward-campaigns/{$campaignId}", ['name' => 'Hijack'])
            ->assertNotFound();
        $this->actingAs($otherHost)->getJson("/api/v1/host/reward-campaigns/{$campaignId}/analytics")
            ->assertNotFound();
    }

    public function test_host_reward_creation_and_ownership(): void
    {
        $host = $this->host();
        $attendee = $this->user();

        $this->actingAs($attendee)->postJson('/api/v1/host/rewards', [
            'name' => 'Nope', 'type' => 'perk', 'points_cost' => 10,
        ])->assertForbidden();

        $this->actingAs($host)->postJson('/api/v1/host/rewards', [
            'name' => 'Backstage Pass',
            'type' => 'perk',
            'points_cost' => 500,
            'inventory' => 25,
        ])->assertCreated()->assertJsonPath('data.points_cost', 500);

        $this->actingAs($host)->getJson('/api/v1/host/rewards')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_invalid_campaign_and_reward_input_is_refused_the_standard_laravel_way(): void
    {
        $host = $this->host();

        $this->actingAs($host)->postJson('/api/v1/host/reward-campaigns', [
            'points_reward' => 0, 'start_date' => '2026-12-10', 'end_date' => '2026-12-01',
        ])->assertUnprocessable()->assertJsonValidationErrors(['name', 'points_reward', 'end_date']);
        $this->actingAs($host)->from('/host/reward-campaigns')->post('/host/reward-campaigns', ['points_reward' => 10])
            ->assertRedirect('/host/reward-campaigns')
            ->assertSessionHasErrors('name');
        $this->actingAs($host)->postJson('/api/v1/host/rewards', ['name' => 'Pass', 'type' => 'voucher', 'points_cost' => 10])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('type');
        $this->assertSame(0, RewardCampaign::count());
        $this->assertSame(0, Reward::count());
    }

    public function test_a_campaign_update_validates_only_the_fields_sent(): void
    {
        $host = $this->host();
        $campaignId = $this->actingAs($host)->postJson('/api/v1/host/reward-campaigns', ['name' => 'Bonus', 'points_reward' => 50])
            ->assertCreated()
            ->json('data.id');

        $this->actingAs($host)->patchJson("/api/v1/host/reward-campaigns/{$campaignId}", ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.name', 'Bonus');
        $this->actingAs($host)->patchJson("/api/v1/host/reward-campaigns/{$campaignId}", ['name' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('name');
    }

    public function test_rewards_pages_render_for_authorized_users(): void
    {
        $attendee = $this->user();
        $this->actingAs($attendee)->get('/rewards')->assertOk();

        $host = $this->host();
        $this->actingAs($host)->get('/host/reward-campaigns')->assertOk();

        // Attendees are redirected away from host tools.
        $this->actingAs($attendee)->get('/host/reward-campaigns')->assertRedirect();
    }
}
