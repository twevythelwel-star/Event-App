<?php

namespace Tests\Payment;

use App\Models\Event;
use App\Models\Order;
use App\Models\OrderAdjustment;
use App\Models\OrderCharge;
use App\Models\Organizer;
use App\Models\OrganizerUser;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Year-end sales & tax summary across a host's events, with CSV export.
 */
class HostTaxSummaryTest extends TestCase
{
    use RefreshDatabase;

    private function host(Organizer $organizer): User
    {
        $user = User::create(['name' => 'Host', 'email' => uniqid('host').'@example.test', 'password' => bcrypt('password'), 'status' => 'active']);
        UserRole::create(['user_id' => $user->id, 'role' => 'event_host', 'is_active' => true, 'assigned_at' => now()]);
        OrganizerUser::create(['organizer_id' => $organizer->id, 'user_id' => $user->id, 'role' => 'event_owner', 'is_active' => true]);

        return $user;
    }

    private function sale(Organizer $organizer, string $date, int $totalMinor, int $taxMinor, string $status = 'paid'): Order
    {
        $this->travelTo(Carbon::parse($date));

        $event = Event::allTenants()->create([
            'organizer_id' => $organizer->id, 'slug' => uniqid('evt-'), 'title' => 'Tax Night',
            'date_str' => 'Saturday', 'time_str' => '6 PM', 'venue_name' => 'Hall', 'venue_address' => 'Main Street',
            'organizer_name' => $organizer->name, 'organizer_phone' => '+12025550123', 'currency' => 'USD',
            'advance_order_deadline' => now()->addWeek(), 'status' => 'published', 'is_ordering_open' => true,
        ]);
        $order = Order::allTenants()->create([
            'organizer_id' => $organizer->id, 'event_id' => $event->id,
            'ticket_code' => 'TAX-'.uniqid(), 'order_number' => 'ORD-'.uniqid(), 'customer_name' => 'Buyer',
            'customer_phone' => '+12025550123', 'method' => 'card', 'subtotal' => $totalMinor / 100, 'total_amount' => $totalMinor / 100,
            'amount_paid' => $totalMinor / 100, 'subtotal_minor' => $totalMinor, 'total_minor' => $totalMinor,
            'amount_paid_minor' => $totalMinor, 'currency' => 'USD', 'status' => $status,
            'secure_ticket_token' => 'tok_'.uniqid(),
        ]);
        OrderCharge::create(['order_id' => $order->id, 'kind' => 'tax', 'label' => 'Sales tax', 'rate_bp' => 700, 'basis_minor' => $totalMinor - $taxMinor, 'amount_minor' => $taxMinor, 'currency' => 'USD']);
        OrderCharge::create(['order_id' => $order->id, 'kind' => 'platform_fee', 'label' => 'Service fee', 'basis_minor' => 0, 'amount_minor' => 100, 'currency' => 'USD']);

        $this->travelBack();

        return $order;
    }

    public function test_host_sees_monthly_sales_tax_and_refunds_for_their_events_only(): void
    {
        $organizer = Organizer::create(['name' => 'Taxed Org', 'slug' => uniqid('o-')]);
        $other = Organizer::create(['name' => 'Other Org', 'slug' => uniqid('o-')]);
        $host = $this->host($organizer);

        $march = $this->sale($organizer, '2026-03-10 12:00', 10700, 700);
        $this->sale($organizer, '2026-03-20 12:00', 5350, 350);
        $this->sale($organizer, '2026-05-02 12:00', 9999, 999, 'awaiting_payment');  // not settled
        $this->sale($organizer, '2025-12-30 12:00', 2140, 140);                      // last year
        $this->sale($other, '2026-03-11 12:00', 99999, 9999);                        // someone else's
        OrderAdjustment::create([
            'order_id' => $march->id, 'organizer_id' => $organizer->id, 'type' => 'refund', 'amount_minor' => 2000,
            'currency' => 'USD', 'reason' => 'Partial refund', 'occurred_at' => Carbon::parse('2026-04-05 09:00'),
        ]);

        $this->actingAs($host)->get(route('host.tax-summary', ['year' => 2026]))
            ->assertOk()
            ->assertSee('Sales &amp; tax summary', false)
            ->assertSee('2 settled orders')
            ->assertSee('$160.50 gross')
            ->assertSee('$10.50 sales tax collected')
            ->assertSee('7%')
            ->assertDontSee('$999.99');

        $csv = $this->actingAs($host)->get(route('host.tax-summary.export', ['year' => 2026]))
            ->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename=tax-summary-2026.csv')
            ->streamedContent();

        // Month, orders, gross, tax, fees, refunds, net (minor units).
        $this->assertStringContainsString('March,2,16050,1050,200,0,14800', $csv);
        $this->assertStringContainsString('April,0,0,0,0,2000,-2000', $csv);
        $this->assertStringContainsString('Total,2,16050,1050,200,2000,12800', $csv);
        $this->assertStringContainsString('"Sales tax",7,15000,1050', $csv);
    }

    public function test_attendees_cannot_open_the_tax_summary(): void
    {
        $attendee = User::create(['name' => 'Fan', 'email' => 'fan-tax@example.test', 'password' => bcrypt('password'), 'status' => 'active']);
        UserRole::create(['user_id' => $attendee->id, 'role' => 'attendee', 'is_active' => true, 'assigned_at' => now()]);

        $this->actingAs($attendee)->get(route('host.tax-summary'))
            ->assertRedirect(route('host.apply'))
            ->assertSessionHas('error', 'You must apply and be approved as an Event Host to use this.');
        $this->actingAs($attendee)->get(route('host.tax-summary.export'))->assertRedirect(route('host.apply'));
        $this->actingAs($attendee)->getJson(route('host.tax-summary.export'))->assertForbidden();
    }
}
