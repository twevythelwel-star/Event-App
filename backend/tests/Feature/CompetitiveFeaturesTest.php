<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\EventWidget;
use App\Models\Order;
use App\Models\Organizer;
use App\Models\OrganizerUser;
use App\Models\PaymentWebhookEvent;
use App\Models\RefundRequest;
use App\Models\User;
use App\Models\UserRole;
use App\Services\Payments\StripeConnectService;
use App\Services\Wallet\GoogleWalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Coverage for the competitive feature set: Stripe webhook signature/idempotency,
 * refund requests end-to-end, embeddable widgets + analytics, faceted search,
 * and Google Wallet gating.
 */
class CompetitiveFeaturesTest extends TestCase
{
    use RefreshDatabase;

    private Organizer $organizer;

    private Event $event;

    private User $host;

    private User $buyer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organizer = Organizer::create(['name' => 'Comp Org', 'slug' => 'comp-org']);
        $this->event = Event::allTenants()->create([
            'organizer_id' => $this->organizer->id,
            'slug' => 'comp-night',
            'title' => 'Competitive Night',
            'category' => 'Music',
            'city' => 'Kingston',
            'state_code' => 'JM',
            'date_str' => now()->addMonth()->format('l, F j, Y'),
            'time_str' => '7:00 PM - 11:00 PM',
            'event_date_iso' => now()->addMonth()->toDateString(),
            'start_time' => '19:00',
            'currency' => 'USD',
            'venue_name' => 'Pier',
            'venue_address' => 'Kingston',
            'organizer_name' => 'Comp Org',
            'organizer_phone' => '+18765550000',
            'advance_order_deadline' => now()->addWeek(),
            'status' => 'published',
            'visibility' => 'public',
            'is_ordering_open' => true,
            'ticket_tiers' => [
                ['id' => 'tier-ga', 'name' => 'General Admission', 'priceUSD' => 15, 'availableStock' => 10, 'maxPerCustomer' => 6],
            ],
        ]);

        $this->host = User::create(['name' => 'Comp Host', 'email' => 'comp-host@example.test', 'password' => bcrypt('password'), 'status' => 'active']);
        UserRole::create(['user_id' => $this->host->id, 'role' => 'event_host', 'is_active' => true, 'assigned_at' => now()]);
        OrganizerUser::create(['organizer_id' => $this->organizer->id, 'user_id' => $this->host->id, 'role' => 'event_owner', 'is_active' => true]);

        $this->buyer = User::create(['name' => 'Comp Buyer', 'email' => 'comp-buyer@example.test', 'password' => bcrypt('password'), 'status' => 'active']);
    }

    private function paidOrder(): Order
    {
        return Order::allTenants()->create([
            'organizer_id' => $this->organizer->id,
            'event_id' => $this->event->id,
            'user_id' => $this->buyer->id,
            'ticket_code' => 'TCK'.uniqid(),
            'order_number' => 'EB-TEST-'.uniqid(),
            'customer_name' => 'Comp Buyer',
            'customer_phone' => '+18765550140',
            'email' => $this->buyer->email,
            'method' => 'card',
            'subtotal' => 15,
            'total_amount' => 15,
            'amount_paid' => 15,
            'subtotal_minor' => 1500,
            'total_minor' => 1500,
            'amount_paid_minor' => 1500,
            'refunded_minor' => 0,
            'currency' => 'USD',
            'status' => 'paid',
            'fulfillment_status' => 'fulfilled',
            'secure_ticket_token' => 'tok_'.uniqid(),
            'verified_at' => now(),
        ]);
    }

    // ---------------------------------------------------------------
    // Stripe webhook: signature verification + idempotent application
    // ---------------------------------------------------------------

    public function test_webhook_signature_rejects_bad_signature(): void
    {
        config()->set('payments.stripe.webhook_secret', 'whsec_test');
        $payload = '{"id":"evt_1","type":"payment_intent.succeeded"}';
        $t = time();
        $sig = hash_hmac('sha256', $t.'.'.$payload, 'whsec_test');

        $this->postJson('/api/webhooks/stripe', json_decode($payload, true), [
            'Stripe-Signature' => 't='.$t.',v1='.$sig,
        ])->assertOk();

        $this->postJson('/api/webhooks/stripe', json_decode($payload, true), [
            'Stripe-Signature' => 't='.$t.',v1=deadbeef',
        ])->assertStatus(400);
    }

    public function test_webhook_event_is_idempotent(): void
    {
        $service = app(StripeConnectService::class);
        $event = ['id' => 'evt_dup_1', 'type' => 'unknown.type', 'data' => ['object' => []]];

        $this->assertSame('ignored', $service->handleWebhookEvent($event));
        $this->assertSame('duplicate', $service->handleWebhookEvent($event));
        $this->assertSame(1, PaymentWebhookEvent::where('event_id', 'evt_dup_1')->count());
    }

    // ---------------------------------------------------------------
    // Refund requests: customer request → host approval → refund
    // ---------------------------------------------------------------

    public function test_customer_can_request_and_host_can_deny_refund(): void
    {
        $order = $this->paidOrder();

        $this->actingAs($this->buyer)
            ->post(route('tickets.refund-request.store', $order), [
                'reason' => 'Plans changed, cannot attend.',
            ])->assertRedirect();

        $request = RefundRequest::where('order_id', $order->id)->first();
        $this->assertNotNull($request);
        $this->assertSame(RefundRequest::PENDING, $request->status);
        $this->assertSame(1500, (int) $request->amount_minor);

        // A second open request is blocked.
        $this->actingAs($this->buyer)
            ->post(route('tickets.refund-request.store', $order), ['reason' => 'Please refund me now.'])
            ->assertSessionHasErrors();

        $this->actingAs($this->host)
            ->post(route('host.refund-requests.review', $request), [
                'decision' => 'denied',
                'reason' => 'Event is non-refundable per policy.',
            ])->assertRedirect();

        $this->assertSame(RefundRequest::DENIED, $request->fresh()->status);
    }

    public function test_refund_request_page_requires_ownership(): void
    {
        $order = $this->paidOrder();
        $other = User::create(['name' => 'Other', 'email' => 'other@example.test', 'password' => bcrypt('password'), 'status' => 'active']);

        $this->actingAs($other)->get(route('tickets.refund-request', $order))->assertNotFound();
        $this->actingAs($this->buyer)->get(route('tickets.refund-request', $order))->assertOk();
    }

    // ---------------------------------------------------------------
    // Widgets: public embed + track + host manage
    // ---------------------------------------------------------------

    public function test_widget_embed_renders_and_tracks(): void
    {
        $widget = EventWidget::create([
            'event_id' => $this->event->id,
            'type' => 'event_card',
            'config' => ['theme' => 'dark', 'accent' => '#7c3aed'],
            'is_active' => true,
        ]);

        $this->get(route('widgets.embed', $this->event->id))->assertOk()->assertSee($this->event->title);

        $this->postJson(route('widgets.track', $this->event->id), ['type' => 'impression'])->assertOk();
        $this->assertDatabaseHas('widget_events', ['event_id' => $this->event->id, 'widget_id' => $widget->id, 'type' => 'impression']);
        // Regression: the relationship once looked for widget_events.event_widget_id, a column that does not exist.
        $this->assertSame(['embed_view', 'impression'], $widget->events()->pluck('type')->sort()->values()->all());
        $this->assertTrue($widget->events()->with('widget')->first()?->widget?->is($widget) === true);
    }

    public function test_widget_embed_404s_for_unpublished_event(): void
    {
        $this->event->forceFill(['status' => 'draft'])->save();
        $this->get(route('widgets.embed', $this->event->id))->assertNotFound();
    }

    public function test_host_widget_page_requires_membership(): void
    {
        $stranger = User::create(['name' => 'Stranger', 'email' => 'stranger@example.test', 'password' => bcrypt('password'), 'status' => 'active']);
        UserRole::create(['user_id' => $stranger->id, 'role' => 'event_host', 'is_active' => true, 'assigned_at' => now()]);

        // Unauthorized organizers get "not found" (existence is not confirmed).
        $this->actingAs($stranger)->get(route('host.events.widget', $this->event->id))->assertNotFound();
        $this->actingAs($this->host)->get(route('host.events.widget', $this->event->id))->assertOk();
    }

    // ---------------------------------------------------------------
    // Faceted search
    // ---------------------------------------------------------------

    public function test_faceted_search_filters_by_category_and_logs(): void
    {
        Event::allTenants()->create([
            'organizer_id' => $this->organizer->id,
            'slug' => 'comp-sports',
            'title' => 'Sports Day',
            'category' => 'Sports',
            'city' => 'Kingston',
            'state_code' => 'JM',
            'date_str' => now()->addMonth()->addDay()->format('l, F j, Y'),
            'time_str' => '10:00 AM - 4:00 PM',
            'event_date_iso' => now()->addMonth()->addDay()->toDateString(),
            'currency' => 'USD',
            'venue_name' => 'Field',
            'venue_address' => 'Kingston',
            'organizer_phone' => '+18765550000',
            'advance_order_deadline' => now()->addWeek(),
            'organizer_name' => 'Comp Org',
            'status' => 'published',
            'visibility' => 'public',
            'is_ordering_open' => false,
            'ticket_tiers' => [],
        ]);

        $response = $this->get('/events?category=music');
        $response->assertOk();
        $response->assertSee('Competitive Night')->assertDontSee('Sports Day');

        $this->assertDatabaseHas('search_logs', ['results_count' => 1]);
    }

    public function test_search_suggest_endpoint(): void
    {
        $this->getJson('/events/suggest?q=comp')->assertOk()
            ->assertJsonPath('events.0.title', 'Competitive Night');
        $this->getJson('/events/suggest?q=x')->assertStatus(422); // below min length
    }

    // ---------------------------------------------------------------
    // Google Wallet gating
    // ---------------------------------------------------------------

    public function test_google_wallet_button_hidden_when_not_configured(): void
    {
        config()->set('services.google_wallet.issuer_id', null);
        config()->set('services.google_wallet.service_account', null);

        $order = $this->paidOrder();
        $service = app(GoogleWalletService::class);
        $this->assertFalse($service->configured());
        $this->assertNotNull($service->refusal($order, $this->buyer));
    }
}
