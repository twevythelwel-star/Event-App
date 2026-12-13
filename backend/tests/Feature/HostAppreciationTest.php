<?php

namespace Tests\Feature;

use App\Models\AccountSetting;
use App\Models\Event;
use App\Models\NotificationLog;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Organizer;
use App\Models\OrganizerUser;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Host Appreciation: personalized thank-you messages to attendees through the existing
 * notification pipeline — audiences (all / ticket buyers / food buyers / selected), public
 * feed posts, and consent/ preference enforcement.
 */
class HostAppreciationTest extends TestCase
{
    use RefreshDatabase;

    private Organizer $organizer;

    private User $host;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        $this->organizer = Organizer::create(['name' => 'Thanks Org', 'slug' => uniqid('org-')]);
        $this->host = User::create(['name' => 'Host', 'email' => uniqid('host').'@example.test', 'password' => bcrypt('password'), 'status' => 'active']);
        UserRole::create(['user_id' => $this->host->id, 'role' => 'event_host', 'is_active' => true, 'assigned_at' => now()]);
        OrganizerUser::create(['organizer_id' => $this->organizer->id, 'user_id' => $this->host->id, 'role' => 'event_owner', 'is_active' => true]);
        $this->event = Event::allTenants()->create([
            'organizer_id' => $this->organizer->id,
            'slug' => uniqid('evt-'),
            'title' => 'Thank You Night',
            'date_str' => 'Saturday, November 28, 2026',
            'time_str' => '6:00 PM - 11:00 PM',
            'venue_name' => 'Pier',
            'venue_address' => 'Kingston',
            'organizer_name' => $this->organizer->name,
            'organizer_phone' => '+18765550000',
            'advance_order_deadline' => now()->addWeek(),
            'status' => 'published',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addHours(4),
        ]);
    }

    private function buyer(bool $optedIn = true): User
    {
        $user = User::create(['name' => 'Fan '.uniqid(), 'email' => uniqid('fan').'@example.test', 'password' => bcrypt('password'), 'status' => 'active']);
        AccountSetting::updateOrCreate(
            ['user_id' => $user->id, 'setting_key' => 'marketing'],
            ['category' => 'notifications', 'setting_value' => $optedIn ? '1' : '0', 'is_sensitive' => false]
        );

        return $user;
    }

    private function makeOrder(array $overrides = []): Order
    {
        static $i = 0;
        $i++;

        return Order::allTenants()->create(array_merge([
            'organizer_id' => $this->organizer->id,
            'event_id' => $this->event->id,
            'ticket_code' => 'TCK'.$i.uniqid(),
            'order_number' => 'ORD'.$i.uniqid(),
            'customer_name' => 'Guest '.$i,
            'customer_phone' => '+1 876 555 0101',
            'email' => uniqid('order').'@example.test',
            'method' => 'cash',
            'subtotal' => 1000,
            'total_amount' => 1000,
            'amount_paid' => 1000,
            'currency' => 'USD',
            'status' => 'paid',
            'secure_ticket_token' => 'tok_'.uniqid(),
        ], $overrides));
    }

    private function addItem(Order $order, string $lineType): void
    {
        OrderItem::create([
            'order_id' => $order->id,
            'name' => $lineType === OrderItem::TICKET ? 'General Admission' : 'Jerk chicken',
            'category' => $lineType === OrderItem::TICKET ? 'Tickets' : 'Mains',
            'line_type' => $lineType,
            'quantity' => 1,
            'base_price' => 10,
            'final_item_price' => 10,
            'unit_price_minor' => 1000,
            'line_total_minor' => 1000,
            'currency' => 'USD',
        ]);
    }

    private function appreciationLogs(): Collection
    {
        return NotificationLog::withoutGlobalScopes()->where('trigger', 'host_appreciation')->get();
    }

    private function clearAppreciationLogs(): void
    {
        NotificationLog::withoutGlobalScopes()->where('trigger', 'host_appreciation')->delete();
    }

    public function test_thank_you_goes_to_all_eligible_with_consent_and_personalization(): void
    {
        $optedIn = $this->buyer(true);
        $optedOut = $this->buyer(false);
        $orderA = $this->makeOrder(['user_id' => $optedIn->id, 'customer_name' => 'Ada Lovelace', 'email' => $optedIn->email]);
        $orderB = $this->makeOrder(['user_id' => $optedOut->id, 'customer_name' => 'Bob Ray', 'email' => $optedOut->email]);
        $guestOrder = $this->makeOrder(['is_guest_order' => true, 'user_id' => null]);
        $cancelled = $this->makeOrder(['status' => 'cancelled']);

        $this->actingAs($this->host)->post(route('host.events.communication.appreciation', $this->event->id), [
            'body' => 'Thank you {name} for coming!',
            'audience' => 'all',
        ])->assertRedirect();

        $logs = $this->appreciationLogs();
        // Only the opted-in account order is messaged (email + SMS channels); guest and opted-out are skipped.
        $this->assertSame(2, $logs->count());
        $this->assertTrue($logs->every(fn ($l) => $l->order_id === $orderA->id));
        $this->assertStringContainsString('Ada', $logs->first()->message);
        $this->assertStringNotContainsString('{name}', $logs->first()->message);
        $this->assertNotContains($orderB->id, $logs->pluck('order_id')->all());
        $this->assertNotContains($guestOrder->id, $logs->pluck('order_id')->all());
        $this->assertNotContains($cancelled->id, $logs->pluck('order_id')->all());
        $this->assertDatabaseHas('security_audit_logs', ['action' => 'host_appreciation_sent', 'event_id' => $this->event->id]);
    }

    public function test_audiences_split_ticket_and_food_purchasers_and_selected_orders(): void
    {
        $buyer = $this->buyer(true);
        $ticketOnly = $this->makeOrder(['user_id' => $buyer->id, 'email' => $buyer->email]);
        $this->addItem($ticketOnly, OrderItem::TICKET);
        $foodOnly = $this->makeOrder(['user_id' => $buyer->id, 'email' => $buyer->email]);
        $this->addItem($foodOnly, OrderItem::ITEM);
        $mixed = $this->makeOrder(['user_id' => $buyer->id, 'email' => $buyer->email]);
        $this->addItem($mixed, OrderItem::TICKET);
        $this->addItem($mixed, OrderItem::PACKAGE);

        // Ticket purchasers: ticket-only + mixed, not food-only.
        $this->actingAs($this->host)->post(route('host.events.communication.appreciation', $this->event->id), [
            'body' => 'Thanks for the tickets!', 'audience' => 'ticket_buyers',
        ]);
        $orderIds = $this->appreciationLogs()->pluck('order_id')->unique()->sort()->values()->all();
        $this->assertEqualsCanonicalizing([$ticketOnly->id, $mixed->id], $orderIds);
        $this->clearAppreciationLogs();

        // Food purchasers: food-only + mixed.
        $this->actingAs($this->host)->post(route('host.events.communication.appreciation', $this->event->id), [
            'body' => 'Thanks for the food!', 'audience' => 'food_buyers',
        ]);
        $orderIds = $this->appreciationLogs()->pluck('order_id')->unique()->sort()->values()->all();
        $this->assertEqualsCanonicalizing([$foodOnly->id, $mixed->id], $orderIds);
        $this->clearAppreciationLogs();

        // Individual selection reaches exactly that order.
        $this->actingAs($this->host)->post(route('host.events.communication.appreciation', $this->event->id), [
            'body' => 'A personal note', 'audience' => 'selected', 'order_ids' => [$foodOnly->id],
        ]);
        $this->assertTrue($this->appreciationLogs()->every(fn ($l) => $l->order_id === $foodOnly->id));
    }

    public function test_public_appreciation_posts_to_feed_and_audience_none_is_allowed(): void
    {
        $this->actingAs($this->host)->post(route('host.events.communication.appreciation', $this->event->id), [
            'body' => 'Thank you all for an unforgettable night!',
            'audience' => 'none',
            'post_public' => '1',
        ])->assertRedirect();

        $this->assertDatabaseHas('event_feed_posts', [
            'event_id' => $this->event->id,
            'kind' => 'appreciation',
        ]);
        $this->assertSame(0, $this->appreciationLogs()->count(), 'public-only sends no private messages');

        // Neither audience nor public post is rejected.
        $this->actingAs($this->host)->post(route('host.events.communication.appreciation', $this->event->id), [
            'body' => 'Thanks', 'audience' => 'none',
        ])->assertSessionHas('error');
    }

    public function test_only_the_event_host_can_send_thank_yous(): void
    {
        $other = Organizer::create(['name' => 'Other Org', 'slug' => uniqid('o-')]);
        $outsider = User::create(['name' => 'Outsider', 'email' => uniqid('out').'@example.test', 'password' => bcrypt('password'), 'status' => 'active']);
        UserRole::create(['user_id' => $outsider->id, 'role' => 'event_host', 'is_active' => true, 'assigned_at' => now()]);
        OrganizerUser::create(['organizer_id' => $other->id, 'user_id' => $outsider->id, 'role' => 'event_owner', 'is_active' => true]);

        $this->actingAs($outsider)->post(route('host.events.communication.appreciation', $this->event->id), [
            'body' => 'Thanks', 'audience' => 'all',
        ])->assertNotFound();
        $this->assertSame(0, $this->appreciationLogs()->count());
    }
}
