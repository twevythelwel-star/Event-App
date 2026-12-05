<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\HostPaymentPolicy;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Organizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Host-defined registration questions and digital waivers captured at checkout
 * and frozen onto the order for the ticket page and host records.
 */
class RegistrationIntakeTest extends TestCase
{
    use RefreshDatabase;

    private Organizer $organizer;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organizer = Organizer::create(['name' => 'Intake Org', 'slug' => 'intake-org']);
        $this->event = Event::allTenants()->create([
            'organizer_id' => $this->organizer->id,
            'slug' => 'intake-night',
            'title' => 'Intake Night',
            'date_str' => 'Saturday, December 5, 2026',
            'time_str' => '6:00 PM - 11:00 PM',
            'currency' => 'JMD',
            'venue_name' => 'Montego Bay Pier',
            'venue_address' => 'Montego Bay',
            'organizer_name' => 'Intake Org',
            'organizer_phone' => '+18765550000',
            'advance_order_deadline' => now()->addWeek(),
            'status' => 'published',
            'is_ordering_open' => true,
            'packaging_fee_jmd' => 100,
            'ticket_tiers' => [
                ['id' => 'tier-ga', 'name' => 'General Admission', 'price_jmd' => 2000, 'quantity_available' => 50, 'max_per_order' => 4],
            ],
            'registration_questions' => [
                ['id' => 'q1', 'label' => 'T-shirt size', 'type' => 'select', 'required' => true, 'options' => ['S', 'M', 'L', 'XL']],
                ['id' => 'q2', 'label' => 'Anything we should know?', 'type' => 'textarea', 'required' => false],
            ],
            'waiver_text' => 'I understand this event involves loud music and I accept the risks.',
        ]);
        MenuItem::allTenants()->create([
            'organizer_id' => $this->organizer->id, 'event_id' => $this->event->id, 'name' => 'Escovitch Fish',
            'category' => 'Mains', 'pricing_type' => 'fixed', 'price_jmd' => 1500,
            'available_stock' => 10, 'is_active' => true,
        ]);
        HostPaymentPolicy::create([
            'organizer_id' => $this->organizer->id,
            'enable_cash' => true,
        ]);
    }

    private function fillGuestCart(): void
    {
        $this->post(route('guest.checkout.save', $this->event), [
            'tiers' => ['tier-ga' => 1],
            'items' => [],
            'guest_name' => 'Guest Buyer',
            'guest_email' => 'guest@example.test',
            'guest_phone' => '+18765550999',
            'method' => 'cash',
        ])->assertRedirect(route('guest.checkout.review', $this->event));
    }

    public function test_review_page_shows_questions_and_waiver(): void
    {
        $this->fillGuestCart();

        $this->get(route('guest.checkout.review', $this->event))->assertOk()
            ->assertSee('T-shirt size')
            ->assertSee('Anything we should know?')
            ->assertSee('I understand this event involves loud music');
    }

    public function test_required_answer_and_waiver_are_enforced(): void
    {
        $this->fillGuestCart();

        // Missing required answer and waiver acceptance: no order is placed.
        $this->post(route('guest.checkout.place', $this->event), ['quoted_total_minor' => 200000])
            ->assertRedirect(route('guest.checkout.review', $this->event));
        $this->assertSame(0, Order::allTenants()->count());

        // Answer present but waiver still unchecked: still blocked.
        $this->post(route('guest.checkout.place', $this->event), [
            'quoted_total_minor' => 200000,
            'answers' => ['q1' => 'M'],
        ])->assertRedirect(route('guest.checkout.review', $this->event));
        $this->assertSame(0, Order::allTenants()->count());
    }

    public function test_answers_and_waiver_acceptance_are_frozen_on_the_order(): void
    {
        $this->fillGuestCart();

        $response = $this->post(route('guest.checkout.place', $this->event), [
            'quoted_total_minor' => 200000,
            'answers' => ['q1' => 'L', 'q2' => 'Nut allergy'],
            'waiver_accepted' => '1',
        ]);

        $order = Order::allTenants()->sole();
        $this->assertNotNull($order->waiver_accepted_at);
        $this->assertSame([
            ['id' => 'q1', 'label' => 'T-shirt size', 'answer' => 'L'],
            ['id' => 'q2', 'label' => 'Anything we should know?', 'answer' => 'Nut allergy'],
        ], $order->registration_answers);

        // The ticket page shows the answers and waiver status to the holder.
        $location = (string) $response->headers->get('Location');
        $token = preg_match('/gtok_[a-f0-9]{64}/', $location, $m) ? $m[0] : null;
        $this->assertNotNull($token);
        $this->get(route('guest.orders.ticket', ['order' => $order->id, 'token' => $token]))->assertOk()
            ->assertSee('T-shirt size')->assertSee('Nut allergy')
            ->assertSee('Waiver accepted');
    }

    public function test_optional_blank_answer_is_not_stored(): void
    {
        $this->fillGuestCart();

        $this->post(route('guest.checkout.place', $this->event), [
            'quoted_total_minor' => 200000,
            'answers' => ['q1' => 'S', 'q2' => '   '],
            'waiver_accepted' => '1',
        ]);

        $order = Order::allTenants()->sole();
        $this->assertSame([['id' => 'q1', 'label' => 'T-shirt size', 'answer' => 'S']], $order->registration_answers);
    }

    public function test_unknown_question_ids_are_dropped(): void
    {
        $this->fillGuestCart();

        $this->post(route('guest.checkout.place', $this->event), [
            'quoted_total_minor' => 200000,
            'answers' => ['q1' => 'M', 'q99' => 'injected'],
            'waiver_accepted' => '1',
        ]);

        $order = Order::allTenants()->sole();
        $this->assertCount(1, $order->registration_answers);
        $this->assertSame('q1', $order->registration_answers[0]['id']);
    }

    public function test_events_without_intake_place_orders_normally(): void
    {
        $this->event->forceFill(['registration_questions' => null, 'waiver_text' => null])->save();
        $this->fillGuestCart();

        $this->post(route('guest.checkout.place', $this->event), ['quoted_total_minor' => 200000]);

        $order = Order::allTenants()->sole();
        $this->assertNull($order->registration_answers);
        $this->assertNull($order->waiver_accepted_at);
    }
}
