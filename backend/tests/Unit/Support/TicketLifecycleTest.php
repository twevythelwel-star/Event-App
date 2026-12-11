<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Models\Event;
use App\Models\Order;
use App\Support\TicketLifecycle;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * When an event counts as over (which also closes admission at the gate) and the state a held ticket shows.
 */
class TicketLifecycleTest extends TestCase
{
    private function event(array $attributes): Event
    {
        return (new Event)->forceFill($attributes);
    }

    private function order(string $status, ?Event $event, array $attributes = []): Order
    {
        $order = (new Order)->forceFill(['status' => $status] + $attributes);
        $order->setRelation('event', $event);

        return $order;
    }

    public function test_event_with_an_end_is_over_three_hours_after_it(): void
    {
        $event = $this->event(['ends_at' => Carbon::parse('2026-06-01 23:00:00', 'UTC')]);

        $this->assertSame('2026-06-02 02:00:01', TicketLifecycle::overAt($event)?->format('Y-m-d H:i:s'));
    }

    public function test_event_with_only_a_start_is_over_fifteen_hours_after_it(): void
    {
        $event = $this->event(['starts_at' => Carbon::parse('2026-06-01 18:00:00', 'UTC')]);

        $this->assertSame('2026-06-02 09:00:01', TicketLifecycle::overAt($event)?->format('Y-m-d H:i:s'));
    }

    public function test_event_with_only_a_date_is_over_at_six_the_next_morning_local_time(): void
    {
        $event = $this->event(['event_date_iso' => '2026-06-01', 'timezone' => 'America/Chicago']);

        $over = TicketLifecycle::overAt($event);

        $this->assertSame('2026-06-02 06:00:00 America/Chicago', $over?->format('Y-m-d H:i:s e'));
    }

    public function test_event_without_any_date_is_never_over(): void
    {
        $this->assertNull(TicketLifecycle::overAt($this->event([])));
        $this->assertFalse(TicketLifecycle::eventIsOver(null));
    }

    public function test_paid_ticket_for_an_upcoming_event_is_active(): void
    {
        $this->travelTo('2026-06-01 12:00:00');
        $event = $this->event(['ends_at' => Carbon::parse('2026-06-01 23:00:00')]);

        $this->assertSame('active', TicketLifecycle::stateOf($this->order('paid', $event)));
        $this->assertSame('upcoming', TicketLifecycle::stateOf($this->order('awaiting_payment', $event)));
    }

    public function test_paid_ticket_becomes_a_keepsake_once_the_event_is_over(): void
    {
        $this->travelTo('2026-06-02 02:00:01');
        $order = $this->order('paid', $this->event(['ends_at' => Carbon::parse('2026-06-01 23:00:00')]));

        $this->assertSame('past', TicketLifecycle::stateOf($order));
        $this->assertTrue(TicketLifecycle::isKeepsake($order));
    }

    public function test_refunded_cancelled_and_revoked_tickets_never_show_as_active(): void
    {
        $this->travelTo('2026-06-01 12:00:00');
        $event = $this->event(['ends_at' => Carbon::parse('2026-06-01 23:00:00')]);

        $this->assertSame('refunded', TicketLifecycle::stateOf($this->order('refunded', $event)));
        $this->assertSame('cancelled', TicketLifecycle::stateOf($this->order('expired', $event)));
        $this->assertSame('cancelled', TicketLifecycle::stateOf($this->order('paid', $event, ['token_revoked_at' => Carbon::now()])));
    }
}
