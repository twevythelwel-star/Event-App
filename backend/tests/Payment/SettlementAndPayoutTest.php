<?php

declare(strict_types=1);

namespace Tests\Payment;

use App\Models\Event;
use App\Models\FeeBreakdown;
use App\Models\Order;
use App\Models\Organizer;
use App\Models\OrganizerUser;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\Settlement;
use App\Models\User;
use App\Models\UserRole;
use App\Services\PayoutService;
use App\Services\SettlementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Settlement & payout transparency: fee math, lifecycle transitions, payout batching,
 * host authorization and the settlements dashboard.
 */
class SettlementAndPayoutTest extends TestCase
{
    use RefreshDatabase;

    private function makeHost(Organizer $organizer, ?string $email = null): User
    {
        $user = User::create(['name' => 'Host', 'email' => $email ?? uniqid('host').'@example.test', 'password' => bcrypt('password'), 'status' => 'active']);
        UserRole::create(['user_id' => $user->id, 'role' => 'event_host', 'is_active' => true, 'assigned_at' => now()]);
        OrganizerUser::create(['organizer_id' => $organizer->id, 'user_id' => $user->id, 'role' => 'event_owner', 'is_active' => true]);

        return $user;
    }

    private function makeAttendee(): User
    {
        $user = User::create(['name' => 'Guest', 'email' => uniqid('guest').'@example.test', 'password' => bcrypt('password'), 'status' => 'active']);
        UserRole::create(['user_id' => $user->id, 'role' => 'attendee', 'is_active' => true, 'assigned_at' => now()]);

        return $user;
    }

    private function makeOrder(Organizer $organizer, int $totalMinor = 10000): Order
    {
        $event = Event::allTenants()->create([
            'organizer_id' => $organizer->id, 'slug' => uniqid('evt-'), 'title' => 'Settlement Night',
            'date_str' => 'Saturday', 'time_str' => '6 PM', 'venue_name' => 'Hall', 'venue_address' => 'Main Street',
            'organizer_name' => $organizer->name, 'organizer_phone' => '+12025550123', 'currency' => 'USD',
            'advance_order_deadline' => now()->addWeek(),
            'status' => 'published', 'is_ordering_open' => true,
        ]);

        return Order::allTenants()->create([
            'organizer_id' => $organizer->id, 'event_id' => $event->id,
            'ticket_code' => 'SET-'.uniqid(), 'order_number' => 'ORD-'.uniqid(), 'customer_name' => 'Test Guest',
            'customer_phone' => '+12025550123', 'method' => 'card', 'subtotal' => 100, 'total_amount' => 100,
            'amount_paid' => 100, 'subtotal_minor' => $totalMinor, 'total_minor' => $totalMinor,
            'amount_paid_minor' => $totalMinor, 'currency' => 'USD', 'status' => 'paid',
            'secure_ticket_token' => 'tok_'.uniqid(),
        ]);
    }

    private function makePayment(Order $order, array $overrides = []): Payment
    {
        return Payment::create(array_merge([
            'order_id' => $order->id,
            'organizer_id' => $order->organizer_id,
            'provider' => 'stripe',
            'method' => 'card',
            'status' => Payment::SUCCEEDED,
            'amount_minor' => (int) $order->total_minor,
            'amount_received_minor' => (int) $order->total_minor,
            'currency' => 'USD',
            'idempotency_key' => (string) Str::uuid(),
            'provider_reference' => 'pi_'.uniqid(),
            'succeeded_at' => now(),
        ], $overrides));
    }

    public function test_succeeded_processor_payment_records_settlement_with_itemised_fees(): void
    {
        $organizer = Organizer::create(['name' => 'Settle Org', 'slug' => uniqid('o-')]);
        $order = $this->makeOrder($organizer, 10000); // $100.00
        $payment = $this->makePayment($order);

        $settlement = app(SettlementService::class)->recordForPayment($payment);

        $this->assertNotNull($settlement);
        $this->assertSame(Settlement::PENDING, $settlement->status);
        $this->assertSame($order->id, $settlement->order_id);
        $this->assertSame($organizer->id, $settlement->organizer_id);
        $this->assertSame($order->event_id, $settlement->event_id);
        $this->assertSame(10000, $settlement->gross_amount_minor);

        // Default fees: 5% platform (500) + 2.9% processing (290) + 30 fixed = 820; net 9180.
        $this->assertSame(820, $settlement->fees_minor);
        $this->assertSame(9180, $settlement->net_amount_minor);
        $this->assertSame('USD', $settlement->currency);
        $this->assertNotNull($settlement->eligible_at);
        $this->assertNotNull($settlement->expected_payout_at);

        $categories = $settlement->feeBreakdowns()->pluck('category')->sort()->values()->all();
        $this->assertSame([FeeBreakdown::PAYMENT_PROCESSING_FEE, FeeBreakdown::PLATFORM_FEE], $categories);
        $this->assertSame(820, (int) $settlement->feeBreakdowns()->sum('amount_minor'));
    }

    public function test_settlement_recording_is_idempotent_and_ignores_non_settleable_payments(): void
    {
        $organizer = Organizer::create(['name' => 'Settle Org', 'slug' => uniqid('o-')]);
        $order = $this->makeOrder($organizer);
        $payment = $this->makePayment($order);
        $service = app(SettlementService::class);

        $first = $service->recordForPayment($payment);
        $second = $service->recordForPayment($payment->fresh());

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Settlement::withoutGlobalScopes()->count());
        $this->assertSame(2, FeeBreakdown::withoutGlobalScopes()->count());

        // Pending payments and non-processor providers never settle.
        $pending = $this->makePayment($order, ['status' => Payment::PROCESSING, 'provider_reference' => 'pi_pending']);
        $this->assertNull($service->recordForPayment($pending));

        $cashOrder = $this->makeOrder($organizer);
        $manual = $this->makePayment($cashOrder, ['provider' => 'manual', 'provider_reference' => 'manual_1']);
        $this->assertNull($service->recordForPayment($manual));
    }

    public function test_release_eligible_and_payout_batching_grouped_by_currency(): void
    {
        config(['payments.settlement.payout_delay_days' => 0, 'payments.settlement.payout_schedule' => 'weekly']);
        $organizer = Organizer::create(['name' => 'Batch Org', 'slug' => uniqid('o-')]);
        $other = Organizer::create(['name' => 'Other Org', 'slug' => uniqid('o-')]);

        $service = app(SettlementService::class);
        $service->recordForPayment($this->makePayment($this->makeOrder($organizer, 10000)));
        $service->recordForPayment($this->makePayment($this->makeOrder($organizer, 5000)));
        $service->recordForPayment($this->makePayment($this->makeOrder($other, 7000)));

        $this->assertSame(3, $service->releaseEligible());
        $this->assertSame(3, Settlement::withoutGlobalScopes()->where('status', Settlement::PROCESSING)->count());
        $this->assertSame(0, $service->releaseEligible()); // idempotent

        $result = app(PayoutService::class)->generateDue();
        $this->assertSame(2, $result['created']);   // one per organizer
        $this->assertSame(3, $result['settlements']);

        $payouts = Payout::withoutGlobalScopes()->get();
        $this->assertSame(2, $payouts->count());
        $main = $payouts->firstWhere('organizer_id', $organizer->id);
        $this->assertSame(Payout::SCHEDULED, $main->status);
        $this->assertSame(15000, $main->gross_minor);
        // $100 order nets 9180, $50 order nets 4575 → payout net 13755.
        $this->assertSame(13755, $main->net_minor);
        $this->assertSame(1245, $main->fees_minor);
        $this->assertSame(2, $main->settlements()->count());
        $this->assertNotNull(Settlement::withoutGlobalScopes()->where('payout_id', $main->id)->first()->payout_id);

        // Running the generator again must not double-batch.
        $this->assertSame(['created' => 0, 'settlements' => 0], app(PayoutService::class)->generateDue());
    }

    public function test_payout_completion_marks_settlements_and_is_idempotent(): void
    {
        Notification::fake();
        config(['payments.settlement.payout_delay_days' => 0]);
        $organizer = Organizer::create(['name' => 'Done Org', 'slug' => uniqid('o-')]);
        $this->makeHost($organizer);
        app(SettlementService::class)->recordForPayment($this->makePayment($this->makeOrder($organizer, 10000)));
        app(SettlementService::class)->releaseEligible();
        app(PayoutService::class)->generateDue();

        $payout = Payout::withoutGlobalScopes()->firstOrFail();
        $completed = app(PayoutService::class)->markCompleted($payout, 'po_stripe_123');

        $this->assertSame(Payout::COMPLETED, $completed->status);
        $this->assertSame('po_stripe_123', $completed->provider_reference);
        $this->assertSame(Settlement::COMPLETED, Settlement::withoutGlobalScopes()->firstOrFail()->status);
        $this->assertNotNull(Settlement::withoutGlobalScopes()->firstOrFail()->completed_at);

        // A repeated provider confirmation changes nothing and does not re-notify.
        $again = app(PayoutService::class)->markCompleted($payout->fresh());
        $this->assertSame(Payout::COMPLETED, $again->status);
    }

    public function test_failed_payout_records_reason_and_keeps_settlements_processing(): void
    {
        Notification::fake();
        config(['payments.settlement.payout_delay_days' => 0]);
        $organizer = Organizer::create(['name' => 'Fail Org', 'slug' => uniqid('o-')]);
        app(SettlementService::class)->recordForPayment($this->makePayment($this->makeOrder($organizer, 10000)));
        app(SettlementService::class)->releaseEligible();
        app(PayoutService::class)->generateDue();

        $payout = Payout::withoutGlobalScopes()->firstOrFail();
        $failed = app(PayoutService::class)->markFailed($payout, 'Bank account rejected the transfer.');

        $this->assertSame(Payout::FAILED, $failed->status);
        $this->assertSame('Bank account rejected the transfer.', $failed->failure_reason);
        // Funds are not lost: the settlement stays attached and processing for the next run.
        $this->assertSame(Settlement::PROCESSING, Settlement::withoutGlobalScopes()->firstOrFail()->status);
    }

    public function test_summary_is_scoped_per_currency_and_never_mixes_organizers(): void
    {
        config(['payments.settlement.payout_delay_days' => 0]);
        $organizer = Organizer::create(['name' => 'Sum Org', 'slug' => uniqid('o-')]);
        $other = Organizer::create(['name' => 'Sum Other', 'slug' => uniqid('o-')]);
        $service = app(SettlementService::class);
        $service->recordForPayment($this->makePayment($this->makeOrder($organizer, 10000)));
        $service->recordForPayment($this->makePayment($this->makeOrder($other, 5000)));

        $all = app(PayoutService::class)->summaryForOrganizers(null);
        $this->assertCount(1, $all);
        $this->assertSame('USD', $all[0]['currency']);
        // $100 order nets 9180, $50 order nets 4575 → 13755 pending across both organizers.
        $this->assertSame(13755, $all[0]['pending_minor']);

        $scoped = app(PayoutService::class)->summaryForOrganizers([$organizer->id]);
        $this->assertSame(9180, $scoped[0]['pending_minor']);

        // An empty organizer list matches nothing — never "all tenants".
        $this->assertSame([], app(PayoutService::class)->summaryForOrganizers([]));
    }

    public function test_host_api_returns_settlements_and_rejects_attendees_and_foreign_organizers(): void
    {
        $organizer = Organizer::create(['name' => 'Api Org', 'slug' => uniqid('o-')]);
        $other = Organizer::create(['name' => 'Foreign Org', 'slug' => uniqid('o-')]);
        $host = $this->makeHost($organizer);
        $service = app(SettlementService::class);
        $service->recordForPayment($this->makePayment($this->makeOrder($organizer, 10000)));
        $foreign = $service->recordForPayment($this->makePayment($this->makeOrder($other, 5000)));

        $attendee = $this->makeAttendee();
        $this->actingAs($attendee)->getJson('/api/v1/host/settlements')->assertForbidden();

        $response = $this->actingAs($host)->getJson('/api/v1/host/settlements')->assertOk();
        $data = $response->json();
        $this->assertCount(1, $data['settlements']);
        $this->assertSame(9180, $data['settlements'][0]['net_minor']);
        $this->assertSame('weekly', $data['payout_schedule']['frequency']);

        // Detail endpoint: own settlement ok with its fee breakdown; a foreign settlement is not found (tenant boundary).
        $ownId = $data['settlements'][0]['id'];
        $detail = $this->actingAs($host)->getJson("/api/v1/host/settlements/{$ownId}")->assertOk()->json('settlement');
        $this->assertCount(2, $detail['fee_breakdown']); // platform fee + processing fee (USD needs no conversion)
        $this->assertSame(820, array_sum(array_column($detail['fee_breakdown'], 'amount_minor')));
        $this->actingAs($host)->getJson("/api/v1/host/settlements/{$foreign->id}")->assertNotFound();
    }

    public function test_settlements_page_renders_for_host_and_blocks_attendees(): void
    {
        $organizer = Organizer::create(['name' => 'Page Org', 'slug' => uniqid('o-')]);
        $host = $this->makeHost($organizer);
        app(SettlementService::class)->recordForPayment($this->makePayment($this->makeOrder($organizer, 10000)));

        $this->actingAs($host)->get('/host/settlements')->assertOk()->assertSee('Settlements & payouts');

        $attendee = $this->makeAttendee();
        $response = $this->actingAs($attendee)->get('/host/settlements');
        $this->assertContains($response->status(), [302, 403]);
    }
}
