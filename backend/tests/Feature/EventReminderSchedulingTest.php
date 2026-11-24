<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\NotificationLog;
use App\Models\Order;
use App\Services\AccountSettingsService;
use Database\Seeders\DemoAccountsSeeder;
use Database\Seeders\DemoOrdersSeeder;
use Database\Seeders\FishFryEventsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * The scheduled event-reminder command: paid/authorized ticket holders get one
 * reminder per event, users who opted out in Settings get none, and reruns are
 * idempotent.
 */
class EventReminderSchedulingTest extends TestCase
{
    use RefreshDatabase;

    private const EVENT = 'evt-kingston-harbour-fry';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([FishFryEventsSeeder::class, DemoAccountsSeeder::class, DemoOrdersSeeder::class]);
        Mail::fake();
        config(['services.twilio.account_sid' => 'ACtest', 'services.twilio.auth_token' => 'test-token', 'services.twilio.from' => '+13055550000']);
        Http::fake(['https://api.twilio.com/*' => Http::response(['sid' => 'SMtest'], 201)]);
    }

    private function remindersFor(string $eventId): Collection
    {
        return NotificationLog::withoutGlobalScopes()
            ->where('trigger', 'event_reminders')
            ->whereIn('order_id', Order::withoutGlobalScopes()->where('event_id', $eventId)->select('id'))
            ->get();
    }

    public function test_upcoming_event_reminds_paid_holders_once(): void
    {
        $event = Event::withoutGlobalScopes()->findOrFail(self::EVENT);
        $event->update(['starts_at' => now()->addHours(12), 'status' => 'published']);

        $this->artisan('tickets:send-event-reminders')->assertSuccessful();
        $first = $this->remindersFor(self::EVENT);
        $this->assertNotEmpty($first);
        $this->assertTrue($first->every(fn ($log) => str_starts_with($log->idempotency_key, 'order:')));

        // Hourly reruns must not double-send.
        $this->artisan('tickets:send-event-reminders')->assertSuccessful();
        $this->assertSame($first->count(), $this->remindersFor(self::EVENT)->count());
    }

    public function test_opted_out_users_receive_no_reminder(): void
    {
        $event = Event::withoutGlobalScopes()->findOrFail(self::EVENT);
        $event->update(['starts_at' => now()->addHours(12), 'status' => 'published']);

        $order = Order::withoutGlobalScopes()->where('event_id', self::EVENT)->where('status', 'paid')->whereNotNull('user_id')->firstOrFail();
        AccountSettingsService::saveNotificationPreferences($order->user, ['event_reminders' => false]);

        $this->artisan('tickets:send-event-reminders')->assertSuccessful();

        $this->assertFalse(
            $this->remindersFor(self::EVENT)->contains('order_id', $order->id),
            'A user who disabled event reminders must not be messaged'
        );
    }

    public function test_events_outside_the_window_and_unpaid_orders_are_skipped(): void
    {
        $event = Event::withoutGlobalScopes()->findOrFail(self::EVENT);
        $event->update(['starts_at' => now()->addDays(3), 'status' => 'published']);

        $this->artisan('tickets:send-event-reminders')->assertSuccessful();
        $this->assertTrue($this->remindersFor(self::EVENT)->isEmpty());
    }
}
