<?php

declare(strict_types=1);

namespace Tests\Unit\Models;

use App\Models\Event;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The event's own ordering and visibility rules, on an unsaved event (no database).
 */
class EventTest extends TestCase
{
    private function event(array $attributes): Event
    {
        return (new Event)->forceFill($attributes);
    }

    private function newYork(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable($time, new DateTimeZone('America/New_York'));
    }

    /** @param array<string, mixed> $attributes */
    private function foodEvent(array $attributes = []): Event
    {
        return $this->event($attributes + [
            'event_date_iso' => '2026-07-04', 'timezone' => 'America/New_York',
            'food_service_start_time' => '18:00', 'food_service_end_time' => '22:00',
        ]);
    }

    public function test_published_event_with_ordering_open_takes_orders_until_the_deadline(): void
    {
        $this->travelTo('2026-07-01 12:00:00');
        $event = $this->event(['status' => 'published', 'is_ordering_open' => true, 'advance_order_deadline' => Carbon::parse('2026-07-03 12:00:00')]);

        $this->assertTrue($event->isOrderingAllowed());

        $this->travelTo('2026-07-03 12:00:01');
        $this->assertFalse($event->isOrderingAllowed());
    }

    public function test_draft_or_closed_event_takes_no_orders(): void
    {
        $this->assertFalse($this->event(['status' => 'draft', 'is_ordering_open' => true])->isOrderingAllowed());
        $this->assertFalse($this->event(['status' => 'published', 'is_ordering_open' => false])->isOrderingAllowed());
    }

    public function test_only_published_non_private_events_are_publicly_viewable(): void
    {
        $this->assertTrue($this->event(['status' => 'published', 'visibility' => 'public'])->isPubliclyViewable());
        $this->assertTrue($this->event(['status' => 'published', 'visibility' => 'unlisted'])->isPubliclyViewable());
        $this->assertFalse($this->event(['status' => 'published', 'visibility' => 'private'])->isPubliclyViewable());
        $this->assertFalse($this->event(['status' => 'draft', 'visibility' => 'public'])->isPubliclyViewable());
    }

    public function test_food_preorders_close_at_the_ordering_deadline(): void
    {
        $event = $this->foodEvent(['food_ordering_mode' => 'preorder', 'advance_order_deadline' => Carbon::parse('2026-07-03 12:00:00', 'UTC')]);

        $this->assertSame(['open' => true, 'reason' => null], $event->foodOrderingState(new DateTimeImmutable('2026-07-03 11:59:59 UTC')));
        $this->assertSame(
            ['open' => false, 'reason' => 'Food preorders for this event have closed.'],
            $event->foodOrderingState(new DateTimeImmutable('2026-07-03 12:00:01 UTC')),
        );
    }

    public function test_event_day_food_is_sold_only_during_service_hours_in_the_event_timezone(): void
    {
        $event = $this->foodEvent(['food_ordering_mode' => 'event_day']);

        $this->assertSame(['open' => true, 'reason' => null], $event->foodOrderingState($this->newYork('2026-07-04 19:00')));
        $this->assertSame(
            ['open' => false, 'reason' => 'Food can be bought only during food service hours at the event.'],
            $event->foodOrderingState($this->newYork('2026-07-04 22:00')),
        );
    }

    public function test_food_service_running_past_midnight_stays_open_after_midnight(): void
    {
        $event = $this->foodEvent(['food_service_start_time' => '22:00', 'food_service_end_time' => '02:00']);

        $this->assertTrue($event->isDuringFoodService($this->newYork('2026-07-05 01:00')));
        $this->assertFalse($event->isDuringFoodService($this->newYork('2026-07-05 02:30')));
    }

    public function test_food_service_runs_on_every_day_of_a_multi_day_event(): void
    {
        $event = $this->foodEvent(['end_date_iso' => '2026-07-05', 'food_service_start_time' => '12:00', 'food_service_end_time' => '14:00']);

        $this->assertTrue($event->isDuringFoodService($this->newYork('2026-07-05 13:00')));
        $this->assertFalse($event->isDuringFoodService($this->newYork('2026-07-06 13:00')));
    }

    public function test_food_service_without_hours_is_never_running(): void
    {
        $event = $this->foodEvent(['food_service_end_time' => null]);

        $this->assertFalse($event->isDuringFoodService($this->newYork('2026-07-04 19:00')));
    }

    public function test_mixed_mode_food_is_open_before_the_deadline_or_during_service(): void
    {
        $event = $this->foodEvent(['food_ordering_mode' => 'both', 'advance_order_deadline' => Carbon::parse('2026-07-03 12:00:00', 'UTC')]);

        $this->assertTrue($event->foodOrderingState($this->newYork('2026-07-04 19:00'))['open']);
        $this->assertSame(
            ['open' => false, 'reason' => 'Food preorders have closed and food service is not open right now.'],
            $event->foodOrderingState($this->newYork('2026-07-04 12:00')),
        );
    }
}
