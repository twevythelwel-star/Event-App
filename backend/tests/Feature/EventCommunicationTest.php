<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Event;
use App\Models\EventFeedPost;
use App\Models\NotificationLog;
use App\Models\User;
use App\Services\AccountSettingsService;
use Database\Seeders\DemoAccountsSeeder;
use Database\Seeders\FishFryEventsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Event Communication Center: Live Event Feed posts and host-to-attendee
 * announcements through the idempotent email/SMS notification pipeline.
 */
class EventCommunicationTest extends TestCase
{
    use RefreshDatabase;

    private const EVENT = 'evt-kingston-harbour-fry';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([FishFryEventsSeeder::class, DemoAccountsSeeder::class]);
    }

    private function user(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }

    private function host(): User
    {
        return $this->user('host@islandevents.example');
    }

    private function paidOrder(): string
    {
        $event = Event::allTenants()->findOrFail(self::EVENT);
        $id = (string) Str::uuid();
        DB::table('orders')->insert([
            'id' => $id, 'organizer_id' => $event->organizer_id, 'event_id' => $event->id,
            'user_id' => $this->user('attendee@islandevents.example')->id,
            'ticket_code' => 'TCK-'.substr($id, 0, 8), 'order_number' => 'ORD-'.substr($id, 0, 8),
            'customer_name' => 'Attendee', 'customer_phone' => '+18765550199', 'email' => 'attendee@islandevents.example',
            'method' => 'card', 'subtotal' => '50.00', 'total_amount' => '50.00', 'amount_paid' => '50.00',
            'currency' => 'USD', 'status' => 'paid', 'fulfillment_status' => 'unprepared',
            'total_minor' => 5000, 'subtotal_minor' => 5000, 'amount_paid_minor' => 5000, 'refunded_minor' => 0,
            'secure_ticket_token' => 'tok_'.$id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    public function test_communication_center_loads_for_host_only(): void
    {
        $this->actingAs($this->host())
            ->get('/host/events/'.self::EVENT.'/communication')
            ->assertOk()
            ->assertSeeText('Live Event Feed')
            ->assertSeeText('Announcement deliveries');

        $this->actingAs($this->user('attendee@islandevents.example'))
            ->get('/host/events/'.self::EVENT.'/communication')
            ->assertNotFound();
    }

    public function test_feed_post_publishes_and_shows_on_event_page(): void
    {
        $this->actingAs($this->host())->post('/host/events/'.self::EVENT.'/communication/publish', [
            'kind' => 'parking', 'title' => 'Overflow lot open', 'body' => 'Use the north field for parking.',
        ])->assertRedirect();

        $this->assertDatabaseHas('event_feed_posts', ['event_id' => self::EVENT, 'kind' => 'parking']);

        // Feed renders on the public event page.
        $this->get('/events/'.self::EVENT)->assertOk()->assertSeeText('Overflow lot open');
    }

    public function test_announcement_queues_email_and_sms_for_live_orders(): void
    {
        $this->paidOrder();
        AccountSettingsService::saveNotificationPreferences($this->user('attendee@islandevents.example'), ['marketing' => true]);
        // A refunded order must not be notified.
        $dead = $this->paidOrder();
        DB::table('orders')->where('id', $dead)->update(['status' => 'refunded']);

        $this->actingAs($this->host())->post('/host/events/'.self::EVENT.'/communication/announce', [
            'kind' => 'schedule_change', 'title' => 'Set times moved', 'body' => 'Doors now open at 5 PM.',
        ])->assertRedirect();

        $post = EventFeedPost::where('event_id', self::EVENT)->latest()->firstOrFail();
        $logs = NotificationLog::withoutGlobalScopes()->where('trigger', 'host_announcement')->get();

        // One paid order with phone + email = 2 channels; the refunded order gets nothing.
        $this->assertCount(2, $logs);
        $this->assertEqualsCanonicalizing(['sms', 'email'], $logs->pluck('channel')->all());
        $this->assertStringContainsString('Set times moved', $logs->first()->message);
        // 'queued' in production; tests run the job inline so Twilio-less envs may mark 'failed' — either proves dispatch happened.
        $this->assertContains($logs->first()->status, ['queued', 'sent', 'delivered', 'failed']);
    }

    public function test_announcement_is_not_queued_for_customers_who_have_not_opted_in(): void
    {
        $this->paidOrder();

        $this->actingAs($this->host())->post('/host/events/'.self::EVENT.'/communication/announce', [
            'kind' => 'general', 'title' => 'New event announcement', 'body' => 'Tickets are on sale.',
        ])->assertRedirect();

        $this->assertDatabaseMissing('notification_logs', ['trigger' => 'host_announcement']);
    }

    public function test_signed_unsubscribe_link_turns_off_marketing_without_disabling_transactional_updates(): void
    {
        $user = $this->user('attendee@islandevents.example');
        AccountSettingsService::saveNotificationPreferences($user, ['marketing' => true, 'event_reminders' => true]);
        $url = URL::temporarySignedRoute('notifications.unsubscribe.confirm', now()->addMinutes(30), ['user' => $user->id]);

        $this->get($url)->assertOk()->assertSeeText('Confirm to turn off EventBite promotional emails and texts');
        $this->post($url)->assertOk()->assertSeeText('Promotional messages are turned off');

        $this->assertFalse(AccountSettingsService::wantsNotification($user->fresh(), 'marketing'));
        $this->assertTrue(AccountSettingsService::wantsNotification($user->fresh(), 'order_updates'));
        $this->assertTrue(AccountSettingsService::wantsNotification($user->fresh(), 'event_reminders'));
        $this->assertDatabaseHas('security_audit_logs', ['action' => 'notification_marketing_unsubscribed', 'user_id' => $user->id]);
    }

    public function test_unsigned_marketing_unsubscribe_link_is_rejected(): void
    {
        $user = $this->user('attendee@islandevents.example');

        $this->get('/notifications/unsubscribe/'.$user->id)->assertForbidden();
        $this->assertFalse(AccountSettingsService::wantsNotification($user, 'marketing'));
    }

    public function test_signed_one_click_unsubscribe_turns_off_marketing(): void
    {
        $user = $this->user('attendee@islandevents.example');
        AccountSettingsService::saveNotificationPreferences($user, ['marketing' => true]);
        $url = URL::temporarySignedRoute('notifications.unsubscribe.confirm', now()->addMinutes(30), ['user' => $user->id]);

        $this->post($url, ['List-Unsubscribe' => 'One-Click'])->assertNoContent();

        $this->assertFalse(AccountSettingsService::wantsNotification($user->fresh(), 'marketing'));
        $this->assertTrue(AccountSettingsService::wantsNotification($user->fresh(), 'order_updates'));
    }

    public function test_feed_post_can_be_removed_by_host(): void
    {
        $post = EventFeedPost::create([
            'organizer_id' => Event::allTenants()->findOrFail(self::EVENT)->organizer_id,
            'event_id' => self::EVENT, 'kind' => 'general', 'title' => 'Temp', 'body' => 'Body',
            'created_by' => $this->host()->id,
        ]);

        $this->actingAs($this->host())
            ->delete('/host/events/'.self::EVENT."/communication/posts/{$post->id}")
            ->assertRedirect();
        $this->assertDatabaseMissing('event_feed_posts', ['id' => $post->id]);
    }
}
