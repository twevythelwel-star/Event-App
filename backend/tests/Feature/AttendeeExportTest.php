<?php

namespace Tests\Feature;

use App\Models\DataExportLog;
use App\Models\Event;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Organizer;
use App\Models\OrganizerUser;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * GDPR attendee data export: authorization, formats, filters, anonymization and audit logging.
 */
class AttendeeExportTest extends TestCase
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
            'title' => 'Export Night',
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

        $checkIn = [];
        foreach (['checked_in_at', 'checked_in_by', 'created_at'] as $key) {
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
            'email' => 'guest'.$i.'@example.test',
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

    private function makeTicketItem(Order $order, string $name = 'General Admission', int $qty = 1): OrderItem
    {
        return OrderItem::create([
            'order_id' => $order->id,
            'name' => $name,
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

    public function test_export_requires_authentication(): void
    {
        $organizer = Organizer::create(['name' => 'Org', 'slug' => uniqid('o-')]);
        $event = $this->makeEvent($organizer);

        $this->get("/api/v1/host/events/{$event->id}/attendees/export")->assertUnauthorized();
    }

    public function test_export_forbidden_for_attendee_role(): void
    {
        $attendee = User::create(['name' => 'Attendee', 'email' => uniqid('att').'@example.test', 'password' => bcrypt('p'), 'status' => 'active']);
        UserRole::create(['user_id' => $attendee->id, 'role' => 'attendee', 'is_active' => true, 'assigned_at' => now()]);

        $organizer = Organizer::create(['name' => 'Org', 'slug' => uniqid('o-')]);
        $event = $this->makeEvent($organizer);

        $this->actingAs($attendee)->get("/api/v1/host/events/{$event->id}/attendees/export")->assertNotFound();
    }

    public function test_export_forbidden_for_other_organizer(): void
    {
        $mine = Organizer::create(['name' => 'Mine', 'slug' => uniqid('m-')]);
        $theirs = Organizer::create(['name' => 'Theirs', 'slug' => uniqid('t-')]);
        $host = $this->makeHost($mine);
        $foreignEvent = $this->makeEvent($theirs);

        $this->actingAs($host)->get("/api/v1/host/events/{$foreignEvent->id}/attendees/export")->assertNotFound();
    }

    public function test_csv_export_contains_attendee_data_and_writes_audit_log(): void
    {
        $organizer = Organizer::create(['name' => 'CSV Org', 'slug' => uniqid('c-')]);
        $host = $this->makeHost($organizer);
        $event = $this->makeEvent($organizer);

        $order = $this->makeOrder($event, $organizer, [
            'customer_name' => 'Jane Attendee',
            'email' => 'jane@example.test',
            'customer_phone' => '+1 876 555 9999',
            'checked_in_at' => now(),
        ]);
        $this->makeTicketItem($order, 'VIP Entry', 2);

        $menu = MenuItem::create([
            'organizer_id' => $organizer->id,
            'event_id' => $event->id,
            'name' => 'Jerk Chicken',
            'category' => 'Mains',
            'price_usd' => 10,
            'is_active' => true,
        ]);
        OrderItem::create([
            'order_id' => $order->id,
            'menu_item_id' => $menu->id,
            'name' => 'Jerk Chicken',
            'category' => 'Mains',
            'line_type' => OrderItem::ITEM,
            'quantity' => 2,
            'collected_quantity' => 0,
            'base_price' => 10,
            'final_item_price' => 10,
            'unit_price_minor' => 1000,
            'line_total_minor' => 2000,
            'currency' => 'USD',
        ]);

        $res = $this->actingAs($host)->get("/api/v1/host/events/{$event->id}/attendees/export?format=csv");
        $res->assertOk();
        $this->assertStringContainsString('text/csv', (string) $res->headers->get('Content-Type'));

        $content = $res->streamedContent();
        $this->assertStringContainsString('Customer Name', $content);
        $this->assertStringContainsString('Jane Attendee', $content);
        $this->assertStringContainsString('jane@example.test', $content);
        $this->assertStringContainsString('VIP Entry', $content);
        $this->assertStringContainsString('Jerk Chicken', $content);
        $this->assertStringContainsString('attended', $content);

        $log = DataExportLog::where('event_id', $event->id)->sole();
        $this->assertSame('csv', $log->format);
        $this->assertSame((string) $host->id, (string) $log->user_id);
        $this->assertSame(1, $log->row_count);
        $this->assertFalse($log->anonymized);
        $this->assertSame('completed', $log->status);
    }

    public function test_json_export_returns_attendee_objects(): void
    {
        $organizer = Organizer::create(['name' => 'JSON Org', 'slug' => uniqid('j-')]);
        $host = $this->makeHost($organizer);
        $event = $this->makeEvent($organizer);

        $order = $this->makeOrder($event, $organizer);
        $this->makeTicketItem($order, 'General Admission');

        $res = $this->actingAs($host)->get("/api/v1/host/events/{$event->id}/attendees/export?format=json");
        $res->assertOk();
        $this->assertStringContainsString('application/json', (string) $res->headers->get('Content-Type'));

        $payload = json_decode($res->streamedContent(), true);
        $this->assertSame($event->id, $payload['meta']['event']['id']);
        $this->assertSame(1, $payload['count']);
        $this->assertSame($order->order_number, $payload['attendees'][0]['order_number']);
        $this->assertSame('General Admission', $payload['attendees'][0]['ticket_types']);

        $this->assertSame('json', DataExportLog::where('event_id', $event->id)->sole()->format);
    }

    public function test_pdf_export_returns_printable_html_report(): void
    {
        $organizer = Organizer::create(['name' => 'PDF Org', 'slug' => uniqid('p-')]);
        $host = $this->makeHost($organizer);
        $event = $this->makeEvent($organizer);

        $order = $this->makeOrder($event, $organizer, ['customer_name' => 'Pdf Person']);
        $this->makeTicketItem($order);

        $res = $this->actingAs($host)->get("/api/v1/host/events/{$event->id}/attendees/export?format=pdf");
        $res->assertOk();
        $this->assertStringContainsString('text/html', (string) $res->headers->get('Content-Type'));
        $this->assertStringContainsString('Pdf Person', $res->getContent());

        $this->assertSame('pdf', DataExportLog::where('event_id', $event->id)->sole()->format);
    }

    public function test_filters_by_ticket_type_status_attendance_and_date_range(): void
    {
        $organizer = Organizer::create(['name' => 'Filter Org', 'slug' => uniqid('f-')]);
        $host = $this->makeHost($organizer);
        $event = $this->makeEvent($organizer);

        // VIP attended order.
        $vip = $this->makeOrder($event, $organizer, ['customer_name' => 'Vip Guest', 'checked_in_at' => now()]);
        $this->makeTicketItem($vip, 'VIP Entry');

        // GA not-attended, refunded order.
        $ga = $this->makeOrder($event, $organizer, ['customer_name' => 'Ga Guest', 'status' => 'refunded']);
        $this->makeTicketItem($ga, 'General Admission');

        // Old order outside the date range.
        $old = $this->makeOrder($event, $organizer, ['customer_name' => 'Old Guest', 'created_at' => now()->subDays(30)]);
        $this->makeTicketItem($old, 'General Admission');

        $url = "/api/v1/host/events/{$event->id}/attendees/export?format=json";

        // Ticket type filter.
        $res = $this->actingAs($host)->get($url.'&ticket_type='.urlencode('VIP Entry'));
        $payload = json_decode($res->streamedContent(), true);
        $this->assertSame(1, $payload['count']);
        $this->assertSame('Vip Guest', $payload['attendees'][0]['customer_name']);

        // Attendance filter.
        $res = $this->actingAs($host)->get($url.'&attendance=attended');
        $payload = json_decode($res->streamedContent(), true);
        $this->assertSame(1, $payload['count']);
        $this->assertSame('attended', $payload['attendees'][0]['attendance_status']);

        $res = $this->actingAs($host)->get($url.'&attendance=not_attended');
        $payload = json_decode($res->streamedContent(), true);
        $this->assertSame(2, $payload['count']);

        // Status filter.
        $res = $this->actingAs($host)->get($url.'&status=refunded');
        $payload = json_decode($res->streamedContent(), true);
        $this->assertSame(1, $payload['count']);
        $this->assertSame('cancelled', $payload['attendees'][0]['attendance_status']);

        // Date range excludes the 30-day-old order.
        $res = $this->actingAs($host)->get($url.'&date_from='.now()->subDays(7)->toDateString().'&date_to='.now()->toDateString());
        $payload = json_decode($res->streamedContent(), true);
        $this->assertSame(2, $payload['count']);

        // Invalid filter value is rejected.
        $this->actingAs($host)->getJson($url.'&status=bogus')->assertJsonValidationErrors('status');
    }

    public function test_anonymize_pseudonymizes_contact_fields(): void
    {
        $organizer = Organizer::create(['name' => 'Anon Org', 'slug' => uniqid('a-')]);
        $host = $this->makeHost($organizer);
        $event = $this->makeEvent($organizer);

        $order = $this->makeOrder($event, $organizer, [
            'customer_name' => 'Secret Person',
            'email' => 'secret@example.test',
            'customer_phone' => '+1 876 555 1234',
        ]);
        $this->makeTicketItem($order);

        $res = $this->actingAs($host)->get("/api/v1/host/events/{$event->id}/attendees/export?format=json&anonymize=1");
        $payload = json_decode($res->streamedContent(), true);
        $attendee = $payload['attendees'][0];

        $this->assertStringNotContainsString('Secret Person', $attendee['customer_name']);
        $this->assertStringNotContainsString('secret@example.test', $attendee['email']);
        $this->assertStringContainsString('@anonymized.invalid', $attendee['email']);
        $this->assertStringNotContainsString('876 555 1234', $attendee['phone']);
        // Order/ticket identifiers remain for reconciliation.
        $this->assertSame($order->order_number, $attendee['order_number']);
        $this->assertSame($order->ticket_code, $attendee['ticket_code']);

        $log = DataExportLog::where('event_id', $event->id)->sole();
        $this->assertTrue($log->anonymized);
    }

    public function test_export_page_renders_for_host(): void
    {
        $organizer = Organizer::create(['name' => 'Page Org', 'slug' => uniqid('pg-')]);
        $host = $this->makeHost($organizer);
        $event = $this->makeEvent($organizer);

        $order = $this->makeOrder($event, $organizer);
        $this->makeTicketItem($order, 'VIP Entry');

        $res = $this->actingAs($host)->get("/host/events/{$event->id}/attendees/export");
        $res->assertOk();
        $res->assertSee('Attendee Data Export');
        $res->assertSee('VIP Entry');
    }

    public function test_export_page_forbidden_for_other_organizer(): void
    {
        $mine = Organizer::create(['name' => 'Mine', 'slug' => uniqid('m-')]);
        $theirs = Organizer::create(['name' => 'Theirs', 'slug' => uniqid('t-')]);
        $host = $this->makeHost($mine);
        $foreignEvent = $this->makeEvent($theirs);

        $this->actingAs($host)->get("/host/events/{$foreignEvent->id}/attendees/export")->assertNotFound();
    }
}
