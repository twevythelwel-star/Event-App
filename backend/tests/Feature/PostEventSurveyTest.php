<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\AccountType;
use App\Enums\TenantRole;
use App\Models\DiscountCode;
use App\Models\Event;
use App\Models\EventSurveyResponse;
use App\Models\NotificationLog;
use App\Models\Order;
use App\Models\Organizer;
use App\Models\OrganizerUser;
use App\Models\User;
use App\Models\UserRole;
use App\Services\Surveys\PostEventSurveyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * Post-event NPS: asked once per settled order after the event ends, answered through a signed link (guests too),
 * rewarded with a one-use code for the organizer's next event, and summarised for the host.
 */
class PostEventSurveyTest extends TestCase
{
    use RefreshDatabase;

    private Organizer $organizer;

    private Event $pastEvent;

    private Event $nextEvent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->organizer = Organizer::create(['name' => 'Bayfront Org', 'slug' => 'bayfront', 'status' => 'active']);
        $this->pastEvent = $this->event('past-party', now()->subHours(8), now()->subHours(4));
        $this->nextEvent = $this->event('next-party', now()->addDays(20), now()->addDays(20)->addHours(5));
    }

    private function event(string $slug, $starts, $ends): Event
    {
        return Event::allTenants()->create([
            'organizer_id' => $this->organizer->id, 'slug' => $slug, 'title' => ucwords(str_replace('-', ' ', $slug)),
            'date_str' => 'Saturday', 'time_str' => '6 PM', 'starts_at' => $starts, 'ends_at' => $ends,
            'venue_name' => 'Pier', 'venue_address' => 'Kingston', 'organizer_name' => 'Bayfront Org',
            'organizer_phone' => '+18765550000', 'advance_order_deadline' => $starts, 'currency' => 'USD', 'status' => 'published',
        ]);
    }

    private function order(string $status = 'paid', ?User $user = null): Order
    {
        return Order::withoutGlobalScopes()->create([
            'organizer_id' => $this->organizer->id, 'event_id' => $this->pastEvent->id, 'user_id' => $user?->id,
            'order_number' => 'ORD-'.random_int(100000, 999999), 'ticket_code' => 'SFF-'.strtoupper(bin2hex(random_bytes(4))),
            'customer_name' => 'Guest Buyer', 'email' => 'guest@example.test', 'customer_phone' => '+18765550111',
            'method' => 'cash', 'status' => $status, 'currency' => 'USD', 'subtotal_minor' => 2500, 'subtotal' => '25.00',
            'total_minor' => 2500, 'total_amount' => '25.00', 'amount_paid_minor' => 2500,
            'secure_ticket_token' => 'tok_'.bin2hex(random_bytes(14)),
        ]);
    }

    public function test_settled_buyers_of_an_ended_event_are_surveyed_once_and_unpaid_orders_are_not(): void
    {
        $paid = $this->order('paid');
        $pending = $this->order('pending');

        $this->artisan('surveys:send-post-event')->assertSuccessful();
        $this->artisan('surveys:send-post-event')->assertSuccessful();

        $this->assertNotNull($paid->fresh()->survey_requested_at);
        $this->assertNull($pending->fresh()->survey_requested_at);
        $logs = NotificationLog::where('order_id', $paid->id)->where('trigger', 'post_event_survey')->get();
        $this->assertGreaterThan(0, $logs->count());
        $this->assertSame($logs->count(), $logs->unique('channel')->count(), 'one message per channel, not one per run');
        $this->assertSame(0, NotificationLog::where('order_id', $pending->id)->count());
    }

    public function test_a_guest_answers_through_the_signed_link_and_gets_one_comeback_code_for_the_next_event(): void
    {
        $order = $this->order('paid');
        $url = app(PostEventSurveyService::class)->surveyUrl($order);

        $this->get(route('surveys.show', $order->id))->assertForbidden();
        $page = $this->get($url)->assertOk()->assertSee('How likely are you to recommend');
        preg_match('/action="([^"]+)"/', html_entity_decode((string) $page->getContent()), $m);

        $this->post($m[1], ['score' => 9, 'comment' => 'Great jerk chicken'])->assertRedirect();
        $this->post($m[1], ['score' => 2])->assertRedirect();

        $response = EventSurveyResponse::sole();
        $this->assertSame(9, $response->score, 'the first answer stands');
        $code = DiscountCode::sole();
        $this->assertSame($this->nextEvent->id, $code->event_id);
        $this->assertSame(1, $code->max_uses);
        $this->assertSame(10, $code->amount);
        $this->get($url)->assertOk()->assertSee($code->code)->assertSee('Next Party');
    }

    public function test_an_out_of_range_score_is_refused_and_an_ineligible_order_answers_404_before_validation(): void
    {
        $order = $this->order('paid');
        $storeUrl = URL::temporarySignedRoute('surveys.store', now()->addHour(), ['order' => $order->id]);

        $this->post($storeUrl, ['score' => 11])->assertSessionHasErrors('score');
        $this->post($storeUrl, ['comment' => str_repeat('x', 1001)])->assertSessionHasErrors(['score', 'comment']);
        $this->assertSame(0, EventSurveyResponse::count());

        $pending = $this->order('pending');
        $this->post(URL::temporarySignedRoute('surveys.store', now()->addHour(), ['order' => $pending->id]), ['score' => 99])
            ->assertNotFound();
    }

    public function test_the_host_sees_the_net_promoter_score_and_comments(): void
    {
        $service = app(PostEventSurveyService::class);
        foreach ([10, 9, 8, 3] as $score) {
            $service->respond($this->order('paid'), $score, $score === 3 ? 'Lines were too long' : null);
        }
        $this->assertSame(25, PostEventSurveyService::summaryFor($this->pastEvent)['nps']);

        $host = User::factory()->create(['status' => 'active']);
        UserRole::create(['user_id' => $host->id, 'role' => AccountType::EVENT_HOST->value]);
        OrganizerUser::create(['organizer_id' => $this->organizer->id, 'user_id' => $host->id,
            'role' => TenantRole::EVENT_OWNER->value, 'is_active' => true]);

        $this->actingAs($host)->get(route('host.events.reviews', $this->pastEvent->id))
            ->assertOk()->assertSee('Net Promoter Score')->assertSee('+25')->assertSee('Lines were too long');
    }
}
