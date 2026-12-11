<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\AccountType;
use App\Enums\TenantRole;
use App\Events\AdmissionScanned;
use App\Events\OrderStatusUpdated;
use App\Models\Event;
use App\Models\Order;
use App\Models\Organizer;
use App\Models\OrganizerApiKey;
use App\Models\OrganizerUser;
use App\Models\OrganizerWebhook;
use App\Models\OrganizerWebhookDelivery;
use App\Models\User;
use App\Models\UserRole;
use App\Services\Integrations\OrganizerWebhookService;
use App\Services\TicketIssuanceService;
use App\Support\OutboundUrlGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Organizer integrations: a read-only REST API scoped to the key's organizer, and HMAC-signed webhooks that can
 * only reach public https endpoints.
 */
class OrganizerIntegrationsTest extends TestCase
{
    use RefreshDatabase;

    private const HOOK_URL = 'https://hooks.partner.example/eventbite';

    private Organizer $organizer;

    private User $owner;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        OutboundUrlGuard::resolveUsing(fn (string $host) => match ($host) {
            'hooks.partner.example' => ['93.184.216.34'],
            'sneaky.partner.example' => ['10.0.0.7'],
            default => [],
        });

        [$this->organizer, $this->owner] = $this->organizerWithOwner('north');
        $this->event = $this->eventFor($this->organizer, 'north-fest');
    }

    protected function tearDown(): void
    {
        OutboundUrlGuard::resolveUsing(null);
        parent::tearDown();
    }

    /** @return array{0: Organizer, 1: User} */
    private function organizerWithOwner(string $slug): array
    {
        $organizer = Organizer::create(['name' => ucfirst($slug).' Org', 'slug' => $slug, 'status' => 'active']);
        $owner = User::factory()->create(['status' => 'active']);
        UserRole::create(['user_id' => $owner->id, 'role' => AccountType::EVENT_HOST->value]);
        OrganizerUser::create(['organizer_id' => $organizer->id, 'user_id' => $owner->id,
            'role' => TenantRole::EVENT_OWNER->value, 'is_active' => true]);

        return [$organizer, $owner];
    }

    private function eventFor(Organizer $organizer, string $slug): Event
    {
        return Event::allTenants()->create([
            'organizer_id' => $organizer->id, 'slug' => $slug, 'title' => ucwords(str_replace('-', ' ', $slug)),
            'date_str' => 'Saturday, December 19, 2026', 'time_str' => '6:00 PM - 11:00 PM',
            'starts_at' => now()->addDays(10)->setTime(18, 0), 'ends_at' => now()->addDays(10)->setTime(23, 0),
            'venue_name' => 'Pier', 'venue_address' => 'Kingston', 'organizer_name' => $organizer->name,
            'organizer_phone' => '+18765550000', 'advance_order_deadline' => now()->addDays(9),
            'currency' => 'USD', 'status' => 'published',
        ]);
    }

    private function orderFor(Event $event, string $status = 'pending'): Order
    {
        return Order::withoutGlobalScopes()->create([
            'organizer_id' => $event->organizer_id, 'event_id' => $event->id, 'order_number' => 'ORD-'.random_int(100000, 999999),
            'ticket_code' => 'SFF-'.strtoupper(bin2hex(random_bytes(4))), 'customer_name' => 'Ada Buyer', 'email' => 'ada@example.test',
            'customer_phone' => '+18765550111', 'method' => 'cash', 'status' => $status, 'currency' => 'USD',
            'subtotal_minor' => 2500, 'subtotal' => '25.00', 'total_minor' => 2500, 'total_amount' => '25.00',
            'amount_paid_minor' => 0, 'secure_ticket_token' => 'tok_'.bin2hex(random_bytes(14)),
        ]);
    }

    private function apiKey(): string
    {
        $this->actingAs($this->owner)->post(route('settings.host.api-keys.store'), ['name' => 'CRM sync'])
            ->assertSessionHas('api_key_token');

        return (string) session('api_key_token');
    }

    public function test_an_api_key_reads_only_its_own_organizers_data_and_stops_working_once_revoked(): void
    {
        $token = $this->apiKey();
        $this->assertStringStartsWith('ebk_', $token);
        $order = $this->orderFor($this->event, 'paid');
        $this->orderFor($this->event, 'paid');
        $this->orderFor($this->event, 'paid');
        [$otherOrganizer] = $this->organizerWithOwner('south');
        $otherEvent = $this->eventFor($otherOrganizer, 'south-fest');
        $otherOrder = $this->orderFor($otherEvent, 'paid');

        $this->getJson('/api/organizer/v1/events')->assertUnauthorized();
        $this->getJson('/api/organizer/v1/events', ['Authorization' => 'Bearer ebk_wrong'])->assertUnauthorized();

        $auth = ['Authorization' => 'Bearer '.$token];
        $this->getJson('/api/organizer/v1/events', $auth)->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->event->id);
        $this->getJson("/api/organizer/v1/events/{$this->event->id}/orders", $auth)->assertOk()
            ->assertJsonPath('data.0.order_number', $order->order_number)
            ->assertJsonMissingPath('data.0.secure_ticket_token');
        $this->getJson("/api/organizer/v1/events/{$this->event->id}/orders?updated_since=not-a-date", $auth)
            ->assertUnprocessable()->assertJsonValidationErrors('updated_since');
        $this->getJson("/api/organizer/v1/events/{$this->event->id}/orders?per_page=1", $auth)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.per_page', 1)->assertJsonPath('meta.total', 3);
        $this->getJson("/api/organizer/v1/events/{$otherEvent->id}/orders", $auth)->assertNotFound();
        $this->getJson("/api/organizer/v1/orders/{$otherOrder->id}", $auth)->assertNotFound();

        $order->load('items');
        app(TicketIssuanceService::class)->issueForOrder($order);
        $this->getJson("/api/organizer/v1/events/{$this->event->id}/attendees", $auth)->assertOk();

        $keyId = OrganizerApiKey::sole()->id;
        $this->actingAs($this->owner)->delete(route('settings.host.api-keys.revoke', $keyId))->assertSessionHas('status');
        $this->getJson('/api/organizer/v1/events', $auth)->assertUnauthorized();
    }

    public function test_paid_orders_and_gate_scans_reach_the_endpoint_signed_with_the_webhook_secret(): void
    {
        $this->actingAs($this->owner)->post(route('settings.host.webhooks.store'), [
            'url' => self::HOOK_URL, 'events' => ['order.paid', 'ticket.checked_in'],
        ])->assertSessionHas('webhook_secret');
        $secret = (string) session('webhook_secret');
        Http::fake([self::HOOK_URL => Http::response('', 204)]);

        $order = $this->orderFor($this->event);
        $order->forceFill(['status' => 'paid'])->save();
        event(new OrderStatusUpdated($order, 'pending'));
        event(new AdmissionScanned($this->event, $order, $this->owner, false));

        Http::assertSentCount(2);
        Http::assertSent(function (Request $request) use ($secret, $order): bool {
            preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', (string) $request->header('X-EventBite-Signature')[0], $m);

            return $request->header('X-EventBite-Event')[0] === 'order.paid'
                && $m !== []
                && hash_equals(hash_hmac('sha256', $m[1].'.'.$request->body(), $secret), $m[2])
                && $request['data']['order_id'] === $order->id;
        });
        $this->assertSame(2, OrganizerWebhookDelivery::where('status', 'delivered')->count());
    }

    public function test_developer_settings_validate_input_and_refuse_non_owners_before_validating(): void
    {
        $this->actingAs($this->owner)->post(route('settings.host.api-keys.store'), ['name' => str_repeat('k', 81)])
            ->assertSessionHasErrors('name');
        $this->actingAs($this->owner)->post(route('settings.host.webhooks.store'), [
            'url' => 'not a url', 'events' => ['order.nonsense'],
        ])->assertSessionHasErrors(['url' => 'Use a full https:// address.', 'events.0']);
        $this->actingAs($this->owner)->post(route('settings.host.webhooks.store'), ['url' => self::HOOK_URL])
            ->assertSessionHasErrors('events');

        $supervisor = User::factory()->create(['status' => 'active']);
        UserRole::create(['user_id' => $supervisor->id, 'role' => AccountType::EVENT_HOST->value]);
        OrganizerUser::create(['organizer_id' => $this->organizer->id, 'user_id' => $supervisor->id,
            'role' => TenantRole::EVENT_SUPERVISOR->value, 'is_active' => true]);
        $this->actingAs($supervisor)->post(route('settings.host.api-keys.store'), [])->assertForbidden();
        $this->actingAs($supervisor)->post(route('settings.host.webhooks.store'), [])->assertForbidden();

        $attendee = User::factory()->create(['status' => 'active']);
        $this->actingAs($attendee)->post(route('settings.host.api-keys.store'), [])->assertForbidden();

        $this->assertSame(0, OrganizerApiKey::count());
        $this->assertSame(0, OrganizerWebhook::count());
    }

    public function test_private_addresses_are_refused_and_a_failing_endpoint_is_retried_then_switched_off(): void
    {
        $this->actingAs($this->owner)->post(route('settings.host.webhooks.store'), [
            'url' => 'https://sneaky.partner.example/hook', 'events' => ['order.paid'],
        ])->assertSessionHasErrors('webhook_url');
        $this->actingAs($this->owner)->post(route('settings.host.webhooks.store'), [
            'url' => 'http://hooks.partner.example/plain', 'events' => ['order.paid'],
        ])->assertSessionHasErrors('url');
        $this->assertSame(0, OrganizerWebhook::count());

        $webhook = app(OrganizerWebhookService::class)->register($this->organizer->id, $this->owner, self::HOOK_URL, ['order.paid'])['webhook'];
        Http::fake([self::HOOK_URL => Http::response('nope', 500)]);

        for ($i = 0; $i < OrganizerWebhookService::DISABLE_AFTER_FAILURES; $i++) {
            app(OrganizerWebhookService::class)->dispatch($this->organizer->id, 'order.paid', ['n' => $i]);
        }

        $delivery = OrganizerWebhookDelivery::oldest()->first();
        $this->assertSame('pending', $delivery->status, 'a failed delivery waits for its retry');
        $this->assertSame(500, $delivery->response_status);
        $this->assertFalse($webhook->fresh()->is_active);
        $this->assertNotNull($webhook->fresh()->disabled_at);
    }
}
