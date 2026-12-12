<?php

declare(strict_types=1);

namespace Tests\Authorization;

use App\Models\Event;
use App\Models\EventWorkerAssignment;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Organizer;
use App\Models\OrganizerUser;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The order-status API shows money only to those who handle it: the buyer, and staff who verify payments or take
 * cash. Staff who only scan tickets or collect food see the order without prices, totals, payment state or the
 * history notes that name it, and get the handover yes/no the worker terminal gives them instead.
 */
class OrderStatusPayloadAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private const MONEY_AND_PAYMENT_PATHS = [
        'data.status', 'data.status_label', 'data.totals', 'data.modification',
        'data.items.0.unit_minor', 'data.items.0.line_total_minor', 'data.items.0.currency',
        'data.history.0.status', 'data.history.0.note',
    ];

    private Organizer $organizer;

    private Event $event;

    private User $buyer;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organizer = Organizer::create(['name' => 'Harbour Fry Club', 'slug' => 'harbour-fry-club']);
        $this->event = Event::create([
            'organizer_id' => $this->organizer->id, 'slug' => 'harbour-fry', 'title' => 'Harbour Fry',
            'date_str' => 'Sunday', 'time_str' => '12:00 PM', 'venue_name' => 'Pier', 'venue_address' => 'Kingston',
            'organizer_name' => $this->organizer->name, 'organizer_phone' => '+18765550000',
            'event_date_iso' => now()->addMonth()->toDateString(), 'currency' => 'USD',
            'advance_order_deadline' => now()->addWeek(), 'status' => 'published',
        ]);
        $this->buyer = $this->user('buyer@example.test', 'attendee');
        $this->order = Order::withoutGlobalScopes()->create([
            'organizer_id' => $this->organizer->id, 'event_id' => $this->event->id, 'user_id' => $this->buyer->id,
            'order_number' => 'ORD-STATUS1', 'ticket_code' => 'SFF-STATUS1', 'customer_name' => 'Ada Buyer',
            'email' => $this->buyer->email, 'customer_phone' => '+18765550111', 'method' => 'cash', 'status' => 'awaiting_payment',
            'currency' => 'USD', 'subtotal_minor' => 2500, 'total_minor' => 2500, 'amount_paid_minor' => 0,
            'secure_ticket_token' => Order::generateSecureTicketToken(),
        ]);
        OrderItem::create([
            'order_id' => $this->order->id, 'name' => 'Fried Fish', 'category' => 'food', 'quantity' => 1, 'base_price' => 25,
            'unit_price_minor' => 2500, 'line_total_minor' => 2500, 'currency' => 'USD',
        ]);
        // Paying the order writes a history row whose note names the payment change.
        $this->order->update(['status' => 'paid', 'amount_paid_minor' => 2500]);
    }

    private function user(string $email, ?string $role): User
    {
        $user = User::create(['name' => $email, 'email' => $email, 'password' => bcrypt('password'), 'status' => 'active']);
        if ($role !== null) {
            UserRole::create(['user_id' => $user->id, 'role' => $role, 'is_active' => true, 'assigned_at' => now()]);
        }

        return $user;
    }

    private function member(string $membershipRole): User
    {
        $user = $this->user(uniqid('member').'@example.test', 'event_host');
        OrganizerUser::create(['organizer_id' => $this->organizer->id, 'user_id' => $user->id, 'role' => $membershipRole, 'is_active' => true]);

        return $user;
    }

    private function staff(string $workerRole): User
    {
        $user = $this->user(uniqid('staff').'@example.test', null);
        EventWorkerAssignment::create([
            'organizer_id' => $this->organizer->id, 'event_id' => $this->event->id, 'user_id' => $user->id,
            'worker_role' => $workerRole, 'status' => 'active', 'is_active' => true,
            'starts_at' => now()->subHour(), 'expires_at' => now()->addHours(6),
        ]);

        return $user;
    }

    private function orderStatusFor(User $user): TestResponse
    {
        return $this->actingAs($user)->getJson(route('api.orders.status', $this->order->id))->assertOk();
    }

    private function assertFullPayload(TestResponse $response, string $who): void
    {
        $response->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.totals.total_minor', 2500)
            ->assertJsonPath('data.items.0.unit_minor', 2500);
        $this->assertNotNull($response->json('data.history.0.note'), "{$who}: history note");
    }

    private function assertStaffPayload(TestResponse $response, string $who): void
    {
        foreach (self::MONEY_AND_PAYMENT_PATHS as $path) {
            $this->assertNull($response->json($path), "{$who}: {$path}");
        }
        $response->assertJsonPath('data.order_number', 'ORD-STATUS1')
            ->assertJsonPath('data.items.0.name', 'Fried Fish')
            ->assertJsonPath('data.cleared_for_handover', true);
    }

    public function test_buyer_sees_prices_totals_and_payment_state(): void
    {
        $this->assertFullPayload($this->orderStatusFor($this->buyer), 'buyer');
    }

    public function test_event_owner_and_payment_clerk_see_prices_totals_and_payment_state(): void
    {
        $this->assertFullPayload($this->orderStatusFor($this->member('event_owner')), 'event owner');
        $this->assertFullPayload($this->orderStatusFor($this->staff('payment_clerk')), 'payment clerk');
    }

    public function test_ticket_checker_and_food_staff_see_the_order_without_money_or_payment_state(): void
    {
        $this->assertStaffPayload($this->orderStatusFor($this->staff('ticket_checker')), 'ticket checker');
        $this->assertStaffPayload($this->orderStatusFor($this->staff('food_station_worker')), 'food station worker');
        $this->assertStaffPayload($this->orderStatusFor($this->member('food_collector')), 'food collector member');
    }

    public function test_food_staff_are_told_an_unpaid_order_is_not_cleared_for_handover(): void
    {
        $this->order->update(['status' => 'awaiting_payment', 'amount_paid_minor' => 0]);

        $this->orderStatusFor($this->staff('food_station_worker'))->assertJsonPath('data.cleared_for_handover', false);
    }

    public function test_the_live_stream_hides_money_from_food_staff_too(): void
    {
        $body = $this->actingAs($this->staff('food_station_worker'))
            ->get(route('api.orders.stream', $this->order->id))
            ->assertOk()
            ->streamedContent();

        $this->assertStringContainsString('"cleared_for_handover":true', $body);
        $this->assertStringNotContainsString('total_minor', $body);
        $this->assertStringNotContainsString('unit_minor', $body);
        $this->assertStringNotContainsString('"status":"paid"', $body);
    }
}
