<?php

namespace Tests\Feature;

use App\Enums\EventWorkerRole;
use App\Models\Event;
use App\Models\EventWorkerAssignment;
use App\Models\HostOperationalRule;
use App\Models\LiveAlert;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Organizer;
use App\Models\OrganizerUser;
use App\Models\StaffActivityLog;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Phase 2 — Live Event Command Center: snapshot aggregation, staff performance,
 * analytics, alerts, CSV export and authorization.
 */
class LiveEventCenterTest extends TestCase
{
    use RefreshDatabase;

    private function makeHost(Organizer $organizer): User
    {
        $user = User::create(['name' => 'Host', 'email' => uniqid('host').'@example.test', 'password' => bcrypt('password'), 'status' => 'active']);
        UserRole::create(['user_id' => $user->id, 'role' => 'event_host', 'is_active' => true, 'assigned_at' => now()]);
        OrganizerUser::create(['organizer_id' => $organizer->id, 'user_id' => $user->id, 'role' => 'event_owner', 'is_active' => true]);

        return $user;
    }

    private function makeEvent(Organizer $organizer, array $overrides = []): Event
    {
        return Event::allTenants()->create(array_merge([
            'organizer_id' => $organizer->id,
            'slug' => uniqid('evt-'),
            'title' => 'Live Night',
            'date_str' => 'Saturday, November 28, 2026',
            'time_str' => '6:00 PM - 11:00 PM',
            'venue_name' => 'Pier',
            'venue_address' => 'Kingston',
            'organizer_name' => $organizer->name,
            'organizer_phone' => '+18765550000',
            'advance_order_deadline' => now()->addWeek(),
            'status' => 'published',
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addHours(4),
        ], $overrides));
    }

    private function makeOrder(Event $event, Organizer $organizer, array $overrides = []): Order
    {
        static $i = 0;
        $i++;

        // checked_in_at / checked_in_by are not mass-assignable; apply them after create.
        $checkIn = [];
        foreach (['checked_in_at', 'checked_in_by'] as $key) {
            if (array_key_exists($key, $overrides)) {
                $checkIn[$key] = $overrides[$key];
                unset($overrides[$key]);
            }
        }

        $order = Order::allTenants()->create(array_merge([
            'organizer_id' => $organizer->id,
            'event_id' => $event->id,
            'ticket_code' => 'TCK'.$i.uniqid(),
            'order_number' => 'ORD'.$i.uniqid(),
            'customer_name' => 'Guest '.$i,
            'customer_phone' => '+1 876 555 0101',
            'method' => 'cash',
            'subtotal' => 1000,
            'total_amount' => 1000,
            'amount_paid' => 1000,
            'currency' => 'USD',
            'status' => 'paid',
            'fulfillment_status' => 'unprepared',
            'secure_ticket_token' => 'tok_test_'.uniqid(),
        ], $overrides));

        if ($checkIn !== []) {
            $order->forceFill($checkIn)->save();
        }

        return $order->fresh() ?? $order;
    }

    private function makeTicketItem(Order $order, int $qty = 1): OrderItem
    {
        return OrderItem::create([
            'order_id' => $order->id,
            'name' => 'General Admission',
            'category' => 'Tickets',
            'line_type' => OrderItem::TICKET,
            'quantity' => $qty,
            'collected_quantity' => 0,
            'base_price' => 100,
            'final_item_price' => 100,
            'unit_price_minor' => 10000,
            'line_total_minor' => 10000 * $qty,
            'currency' => 'USD',
        ]);
    }

    private function makeFoodItem(Order $order, MenuItem $menu, int $qty = 2, int $collected = 0): OrderItem
    {
        return OrderItem::create([
            'order_id' => $order->id,
            'menu_item_id' => $menu->id,
            'name' => $menu->name,
            'category' => 'Mains',
            'line_type' => OrderItem::ITEM,
            'quantity' => $qty,
            'collected_quantity' => $collected,
            'base_price' => 10,
            'final_item_price' => 10,
            'unit_price_minor' => 1000,
            'line_total_minor' => 1000 * $qty,
            'currency' => 'USD',
        ]);
    }

    public function test_overview_requires_host_role(): void
    {
        $attendee = User::create(['name' => 'Attendee', 'email' => uniqid('att').'@example.test', 'password' => bcrypt('p'), 'status' => 'active']);
        UserRole::create(['user_id' => $attendee->id, 'role' => 'attendee', 'is_active' => true, 'assigned_at' => now()]);

        $this->actingAs($attendee)->getJson('/api/v1/host/live/overview')->assertForbidden();
    }

    public function test_snapshot_returns_admission_food_sales_and_capacity(): void
    {
        $organizer = Organizer::create(['name' => 'Live Org', 'slug' => uniqid('org-')]);
        $host = $this->makeHost($organizer);
        $event = $this->makeEvent($organizer);

        // Capacity of 10 via the host operational rule.
        HostOperationalRule::create([
            'organizer_id' => $organizer->id,
            'max_event_capacity' => 10,
        ]);

        $menu = MenuItem::create([
            'organizer_id' => $organizer->id,
            'event_id' => $event->id,
            'name' => 'Jerk Chicken',
            'category' => 'Mains',
            'price_usd' => 10,
            'is_active' => true,
        ]);

        // Two checked-in orders (one party of 2, one of 1) and one pending order.
        $o1 = $this->makeOrder($event, $organizer, ['checked_in_at' => now(), 'checked_in_by' => $host->id]);
        $this->makeTicketItem($o1, 2);
        $this->makeFoodItem($o1, $menu, 2, 1);

        $o2 = $this->makeOrder($event, $organizer, ['checked_in_at' => now()->subMinutes(5), 'checked_in_by' => $host->id]);
        $this->makeTicketItem($o2, 1);

        $this->makeOrder($event, $organizer); // not checked in

        $res = $this->actingAs($host)->getJson("/api/v1/host/live/events/{$event->id}");
        $res->assertOk()
            ->assertJsonPath('event.id', $event->id)
            ->assertJsonPath('admission.orders_scanned', 2)
            ->assertJsonPath('admission.guests_admitted', 3)
            ->assertJsonPath('capacity.capacity', 10)
            ->assertJsonPath('capacity.admitted', 3)
            ->assertJsonPath('capacity.percent', 30)
            ->assertJsonPath('food_board.total_portions', 2)
            ->assertJsonPath('food_board.collected_portions', 1)
            ->assertJsonPath('sales.pending_payment_orders', 0);

        // Food item row present with remaining portion.
        $this->assertSame('Jerk Chicken', $res->json('food_board.items.0.name'));
        $this->assertSame(1, $res->json('food_board.items.0.remaining'));
    }

    public function test_snapshot_forbidden_for_other_organizer(): void
    {
        $mine = Organizer::create(['name' => 'Mine', 'slug' => uniqid('m-')]);
        $theirs = Organizer::create(['name' => 'Theirs', 'slug' => uniqid('t-')]);
        $host = $this->makeHost($mine);
        $foreignEvent = $this->makeEvent($theirs);

        $this->actingAs($host)->getJson("/api/v1/host/live/events/{$foreignEvent->id}")->assertNotFound();
    }

    public function test_staff_performance_leaderboard(): void
    {
        $organizer = Organizer::create(['name' => 'Staff Org', 'slug' => uniqid('s-')]);
        $host = $this->makeHost($organizer);
        $event = $this->makeEvent($organizer);

        $worker = User::create(['name' => 'Scanner Sam', 'email' => uniqid('w').'@example.test', 'password' => bcrypt('p'), 'status' => 'active']);
        EventWorkerAssignment::create([
            'organizer_id' => $organizer->id,
            'event_id' => $event->id,
            'user_id' => $worker->id,
            'worker_role' => EventWorkerRole::TICKET_CHECKER->value,
            'status' => 'active',
            'is_active' => true,
            'starts_at' => now()->subHour(),
            'last_active_at' => now(),
        ]);

        // Worker scanned two tickets.
        foreach ([1, 2] as $n) {
            $o = $this->makeOrder($event, $organizer, ['checked_in_at' => now()->subMinutes($n), 'checked_in_by' => $worker->id]);
            $this->makeTicketItem($o, 1);
        }

        StaffActivityLog::create([
            'organizer_id' => $organizer->id,
            'event_id' => $event->id,
            'user_id' => $worker->id,
            'action' => 'ticket_scan',
        ]);

        $res = $this->actingAs($host)->getJson("/api/v1/host/live/events/{$event->id}/staff");
        $res->assertOk();

        $staff = collect($res->json('staff'));
        $sam = $staff->firstWhere('user_id', $worker->id);
        $this->assertNotNull($sam);
        $this->assertSame(2, $sam['scans']);
        $this->assertSame('ticket_checker', $sam['role']);
        $this->assertSame(1, $sam['rank']); // only scanner, top of leaderboard
    }

    public function test_alerts_generated_for_capacity_and_coverage(): void
    {
        $organizer = Organizer::create(['name' => 'Alert Org', 'slug' => uniqid('a-')]);
        $host = $this->makeHost($organizer);
        $event = $this->makeEvent($organizer);

        HostOperationalRule::create([
            'organizer_id' => $organizer->id,
            'max_event_capacity' => 2,
        ]);

        // Admit 2 guests (capacity) — should raise capacity_full/critical alert.
        $o = $this->makeOrder($event, $organizer, ['checked_in_at' => now(), 'checked_in_by' => $host->id]);
        $this->makeTicketItem($o, 2);

        // No active scanners during the live window — staff coverage alert.
        $snapshot = $this->actingAs($host)->getJson("/api/v1/host/live/events/{$event->id}");
        $snapshot->assertOk();

        $types = collect($snapshot->json('alerts'))->pluck('type');
        $this->assertTrue($types->contains(fn ($t) => str_starts_with($t, 'capacity_')), 'Expected a capacity alert, got: '.$types->implode(','));
        $this->assertTrue($types->contains('staff_no_scanners'));

        // Alert persisted.
        $this->assertTrue(LiveAlert::where('event_id', $event->id)->whereNull('resolved_at')->exists());
    }

    public function test_analytics_endpoint(): void
    {
        $organizer = Organizer::create(['name' => 'Analytics Org', 'slug' => uniqid('an-')]);
        $host = $this->makeHost($organizer);
        $event = $this->makeEvent($organizer);

        $menu = MenuItem::create([
            'organizer_id' => $organizer->id,
            'event_id' => $event->id,
            'name' => 'Curry Goat',
            'category' => 'Mains',
            'price_usd' => 12,
            'is_active' => true,
        ]);

        $o = $this->makeOrder($event, $organizer);
        $this->makeTicketItem($o, 1);
        $this->makeFoodItem($o, $menu, 3, 1);

        $res = $this->actingAs($host)->getJson("/api/v1/host/live/events/{$event->id}/analytics");
        $res->assertOk()
            ->assertJsonPath('event_id', $event->id)
            ->assertJsonPath('food_forecast.ordered_portions', 3)
            ->assertJsonPath('food_forecast.collected_portions', 1)
            ->assertJsonPath('food_forecast.remaining_portions', 2)
            ->assertJsonStructure(['sales', 'peak_hours', 'food_forecast', 'check_in_velocity', 'demographics']);
    }

    public function test_csv_export(): void
    {
        $organizer = Organizer::create(['name' => 'Export Org', 'slug' => uniqid('e-')]);
        $host = $this->makeHost($organizer);
        $event = $this->makeEvent($organizer);
        $o = $this->makeOrder($event, $organizer);
        $this->makeTicketItem($o, 1);

        $res = $this->actingAs($host)->get("/api/v1/host/live/events/{$event->id}/export?format=csv");
        $res->assertOk();
        $this->assertStringContainsString('text/csv', (string) $res->headers->get('content-type'));
        $this->assertStringContainsString('Order Number', $res->streamedContent());
        $this->assertStringContainsString($o->order_number, $res->streamedContent());
    }

    public function test_pdf_export_returns_printable_html(): void
    {
        $organizer = Organizer::create(['name' => 'Pdf Org', 'slug' => uniqid('p-')]);
        $host = $this->makeHost($organizer);
        $event = $this->makeEvent($organizer);

        $res = $this->actingAs($host)->get("/api/v1/host/live/events/{$event->id}/export?format=pdf");
        $res->assertOk();
        $this->assertStringContainsString('Live Report', $res->getContent());
        $this->assertStringContainsString($event->title, $res->getContent());
    }

    public function test_live_pages_render_for_host(): void
    {
        $organizer = Organizer::create(['name' => 'Page Org', 'slug' => uniqid('pg-')]);
        $host = $this->makeHost($organizer);
        $this->makeEvent($organizer);

        $this->actingAs($host)->get('/host/live')->assertOk();
        $this->actingAs($host)->get('/host/live/staff')->assertOk();
    }

    public function test_staff_activity_logging_requires_capability(): void
    {
        $organizer = Organizer::create(['name' => 'Log Org', 'slug' => uniqid('l-')]);
        $host = $this->makeHost($organizer);
        $event = $this->makeEvent($organizer);

        // Host (event owner) can log.
        $this->actingAs($host)->postJson("/api/v1/host/live/events/{$event->id}/staff/activity", [
            'action' => 'note',
            'meta' => ['text' => 'Gate A open'],
        ])->assertOk();

        $this->assertDatabaseHas('staff_activity_logs', ['event_id' => $event->id, 'action' => 'note']);

        // A user with no capability is refused.
        $rando = User::create(['name' => 'Rando', 'email' => uniqid('r').'@example.test', 'password' => bcrypt('p'), 'status' => 'active']);
        $this->actingAs($rando)->postJson("/api/v1/host/live/events/{$event->id}/staff/activity", [
            'action' => 'ticket_scan',
        ])->assertNotFound(); // tenant boundary: existence is not confirmed
    }
}
