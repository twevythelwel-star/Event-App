<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\AdmissionScanned;
use App\Models\Event;
use App\Models\NotificationLog;
use App\Models\Order;
use App\Models\Organizer;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\Notifications\NotificationService;
use App\Services\Notifications\WebPush\WebPushCrypto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Lock-screen Web Push: a buyer opts a browser in, then "Food ready" and gate admissions reach it encrypted and
 * VAPID-signed; gate alerts never go out by SMS or email, and a browser that unsubscribed is forgotten.
 */
class WebPushNotificationsTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = 'https://fcm.googleapis.com/fcm/send/device-token-123';

    private User $buyer;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        $vapid = WebPushCrypto::generateVapidKeys();
        config([
            'services.webpush.public_key' => $vapid['public'],
            'services.webpush.private_key' => $vapid['private'],
            'services.webpush.subject' => 'mailto:ops@eventbite.test',
        ]);

        $organizer = Organizer::create(['name' => 'Push Org', 'slug' => 'push-org', 'status' => 'active']);
        $event = Event::allTenants()->create([
            'organizer_id' => $organizer->id,
            'slug' => 'push-night',
            'title' => 'Push Night',
            'date_str' => 'Saturday, December 19, 2026',
            'time_str' => '6:00 PM - 11:00 PM',
            'venue_name' => 'Pier',
            'venue_address' => 'Kingston',
            'organizer_name' => 'Push Org',
            'organizer_phone' => '+18765550000',
            'advance_order_deadline' => now()->addDays(9),
            'currency' => 'USD',
            'status' => 'published',
        ]);
        $this->buyer = User::factory()->create(['status' => 'active']);
        $this->order = Order::withoutGlobalScopes()->create([
            'organizer_id' => $organizer->id,
            'event_id' => $event->id,
            'user_id' => $this->buyer->id,
            'order_number' => 'ORD-PUSH-1',
            'ticket_code' => 'EB-PUSH-1',
            'customer_name' => $this->buyer->name,
            'email' => $this->buyer->email,
            'customer_phone' => '+18765550111',
            'method' => 'cash',
            'status' => 'paid',
            'currency' => 'USD',
            'subtotal_minor' => 1500,
            'total_minor' => 1500,
            'amount_paid_minor' => 1500,
            'total_amount' => '15.00',
            'subtotal' => '15.00',
            'secure_ticket_token' => 'tok_push_0001',
        ]);
    }

    /** @return array{endpoint: string, keys: array{p256dh: string, auth: string}} */
    private function browserSubscription(string $endpoint = self::ENDPOINT): array
    {
        return [
            'endpoint' => $endpoint,
            'keys' => [
                'p256dh' => WebPushCrypto::generateVapidKeys()['public'],
                'auth' => WebPushCrypto::base64UrlEncode(random_bytes(16)),
            ],
        ];
    }

    public function test_a_buyer_opts_a_browser_in_and_out_and_only_real_push_services_are_accepted(): void
    {
        $this->actingAs($this->buyer)
            ->postJson(route('push.subscribe'), $this->browserSubscription())
            ->assertOk()
            ->assertJson(['subscribed' => true]);
        $this->assertSame(1, PushSubscription::where('user_id', $this->buyer->id)->count());

        // The server POSTs to the endpoint, so internal or arbitrary hosts are refused (SSRF).
        foreach (['https://169.254.169.254/latest', 'https://evil.test/push', 'https://fcm.googleapis.com.evil.test/x', 'http://fcm.googleapis.com/x'] as $bad) {
            $this->actingAs($this->buyer)
                ->postJson(route('push.subscribe'), $this->browserSubscription($bad))
                ->assertUnprocessable();
        }

        $this->actingAs($this->buyer)
            ->deleteJson(route('push.unsubscribe'), ['endpoint' => self::ENDPOINT])
            ->assertOk();
        $this->assertSame(0, PushSubscription::count());
    }

    public function test_food_ready_reaches_the_lock_screen_encrypted_and_vapid_signed(): void
    {
        $this->actingAs($this->buyer)->postJson(route('push.subscribe'), $this->browserSubscription())->assertOk();
        Http::fake([self::ENDPOINT => Http::response('', 201)]);

        NotificationService::notifyOrder($this->order, 'pickup_instructions');

        $log = NotificationLog::withoutGlobalScopes()->where('order_id', $this->order->id)->where('channel', 'web_push')->sole();
        $this->assertSame('sent', $log->status);
        $this->assertSame('Food ready for pickup', $log->title);

        Http::assertSent(function (Request $request): bool {
            return $request->url() === self::ENDPOINT
                && $request->hasHeader('Content-Encoding', 'aes128gcm')
                && $request->hasHeader('Urgency', 'high')
                && str_starts_with($request->header('Authorization')[0], 'vapid t=')
                && ! str_contains($request->body(), 'Food ready'); // the payload is encrypted, never plaintext
        });
        $this->assertNotNull(PushSubscription::sole()->last_sent_at);
    }

    public function test_a_gate_admission_is_a_push_only_alert_and_a_gone_browser_is_forgotten(): void
    {
        $this->actingAs($this->buyer)->postJson(route('push.subscribe'), $this->browserSubscription())->assertOk();
        Http::fake([self::ENDPOINT => Http::response('', 410)]);

        event(new AdmissionScanned($this->order->event, $this->order, User::factory()->create(), false));

        $logs = NotificationLog::withoutGlobalScopes()->where('order_id', $this->order->id)->where('trigger', 'gate_admitted')->get();
        $this->assertSame(['web_push'], $logs->pluck('channel')->all());
        $this->assertSame('failed', $logs->first()->status);
        $this->assertSame(0, PushSubscription::count());
    }
}
