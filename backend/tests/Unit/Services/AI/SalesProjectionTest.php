<?php

declare(strict_types=1);

namespace Tests\Unit\Services\AI;

use App\Services\AI\SalesProjection;
use PHPUnit\Framework\TestCase;

class SalesProjectionTest extends TestCase
{
    public function test_sold_out_event_projects_its_capacity(): void
    {
        $this->assertSame(['tickets' => 100, 'confidence' => 'capped'], SalesProjection::tickets(100, 100, 50, 24.0));
        $this->assertSame(['tickets' => 100, 'confidence' => 'capped'], SalesProjection::tickets(120, 100, 50, 24.0));
    }

    public function test_recent_order_rate_is_carried_forward_to_the_start(): void
    {
        // 168 orders in 7 days is one an hour; 24 hours to go adds 24.
        $this->assertSame(['tickets' => 34, 'confidence' => 'velocity'], SalesProjection::tickets(10, null, 168, 24.0));
    }

    public function test_velocity_projection_never_exceeds_capacity(): void
    {
        $this->assertSame(['tickets' => 20, 'confidence' => 'velocity'], SalesProjection::tickets(10, 20, 168, 24.0));
    }

    public function test_a_trickle_of_orders_is_treated_as_at_least_one_order_per_ten_hours(): void
    {
        // One order in a week is below the 0.1 an hour floor, so 50 hours adds 5.
        $this->assertSame(['tickets' => 5, 'confidence' => 'velocity'], SalesProjection::tickets(0, null, 1, 50.0));
    }

    public function test_no_recent_sales_assumes_a_typical_sixty_percent_sell_through(): void
    {
        $this->assertSame(['tickets' => 120, 'confidence' => 'heuristic'], SalesProjection::tickets(0, 200, 0, 24.0));
    }

    public function test_an_event_already_started_falls_back_to_the_heuristic(): void
    {
        $this->assertSame(['tickets' => 120, 'confidence' => 'heuristic'], SalesProjection::tickets(40, 200, 30, 0.0));
    }

    public function test_without_sales_or_capacity_the_projection_is_what_has_sold(): void
    {
        $this->assertSame(['tickets' => 7, 'confidence' => 'insufficient_data'], SalesProjection::tickets(7, null, 0, null));
    }

    public function test_food_before_any_ticket_sales_assumes_a_typical_attach_rate(): void
    {
        $this->assertSame(70, SalesProjection::foodPortions(0, 0, 150, 200));
    }

    public function test_food_uses_the_observed_attach_rate_on_projected_tickets(): void
    {
        // 8 portions over 20 tickets is 0.4, lifted to 0.46 for late orders; 0.46 × 100 is 46.
        $this->assertSame(46, SalesProjection::foodPortions(8, 20, 100, null));
    }

    public function test_food_attach_rate_is_capped_at_eighty_percent(): void
    {
        $this->assertSame(40, SalesProjection::foodPortions(30, 20, 60, 50));
    }

    public function test_food_projection_is_never_below_portions_already_sold(): void
    {
        $this->assertSame(90, SalesProjection::foodPortions(90, 100, 100, null));
    }
}
