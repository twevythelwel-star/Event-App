<?php

namespace Tests\TenantIsolation;

use App\Models\CancellationRequest;
use App\Models\Event;
use App\Models\Order;
use App\Models\OrderCharge;
use App\Models\Organizer;
use App\Models\OrganizerUser;
use App\Models\Payment;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The host dashboard only ever counts events and orders from organizers the host belongs to, and reads them in a
 * fixed number of queries however many there are.
 */
class HostDashboardIsolationTest extends TestCase
{
    use RefreshDatabase;

    private function organizerWithEvent(string $slug, int $orders, int $events = 1): Organizer
    {
        $organizer = Organizer::create(['name' => ucfirst($slug), 'slug' => $slug]);
        for ($e = 1; $e <= $events; $e++) {
            $this->eventWithOrders($organizer, $e === 1 ? $slug : "{$slug}{$e}", $orders);
        }

        return $organizer;
    }

    private function eventWithOrders(Organizer $organizer, string $slug, int $orders): void
    {
        $event = Event::allTenants()->create([
            'organizer_id' => $organizer->id,
            'slug' => "{$slug}-night",
            'title' => ucfirst($slug).' Night',
            'date_str' => 'Saturday, November 28, 2026',
            'time_str' => '6:00 PM - 11:00 PM',
            'venue_name' => 'Pier',
            'venue_address' => 'Kingston',
            'organizer_name' => ucfirst($slug),
            'organizer_phone' => '+18765550000',
            'advance_order_deadline' => now()->addWeek(),
            'status' => 'published',
        ]);
        for ($i = 1; $i <= $orders; $i++) {
            Order::allTenants()->create([
                'organizer_id' => $organizer->id,
                'event_id' => $event->id,
                'ticket_code' => strtoupper($slug)."-{$i}",
                'order_number' => 'ORD-'.strtoupper($slug)."-{$i}",
                'customer_name' => "{$slug} guest {$i}",
                'customer_phone' => '+1 876 555 0101',
                'method' => 'cash',
                'subtotal' => 1000,
                'total_amount' => 1000,
                'amount_paid' => 1000,
                'currency' => 'JMD',
                'status' => 'paid',
                'secure_ticket_token' => "tok_{$slug}_{$i}",
            ]);
        }
    }

    /** @return Collection<int, Order> the organizer's orders, by order number */
    private function ordersOf(Organizer $organizer): Collection
    {
        return Order::withoutGlobalScopes()->where('organizer_id', $organizer->id)->orderBy('order_number')->get();
    }

    private function charge(Order $order, string $kind, int $amountMinor): void
    {
        OrderCharge::create(['order_id' => $order->id, 'currency' => $order->currency, 'kind' => $kind, 'label' => $kind, 'amount_minor' => $amountMinor]);
    }

    private function dashboardQueryCount(User $host): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($host)->getJson('/host/dashboard')->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }

    private function host(Organizer ...$organizers): User
    {
        $user = User::create(['name' => 'Host', 'email' => uniqid('host').'@example.test', 'password' => bcrypt('password'), 'status' => 'active']);
        UserRole::create(['user_id' => $user->id, 'role' => 'event_host', 'is_active' => true, 'assigned_at' => now()]);
        foreach ($organizers as $organizer) {
            OrganizerUser::create(['organizer_id' => $organizer->id, 'user_id' => $user->id, 'role' => 'event_owner', 'is_active' => true]);
        }

        return $user;
    }

    public function test_host_sees_only_their_own_organizer(): void
    {
        $mine = $this->organizerWithEvent('mine', 2);
        $this->organizerWithEvent('theirs', 3);

        $this->actingAs($this->host($mine))->getJson('/host/dashboard')
            ->assertOk()
            ->assertJson(['organizer_id' => $mine->id, 'total_events' => 1, 'total_orders' => 2, 'verified_payments_jmd' => 2000])
            ->assertJsonMissing(['customer_name' => 'theirs guest 1']);
    }

    public function test_host_of_two_organizers_sees_both_and_no_others(): void
    {
        $a = $this->organizerWithEvent('alpha', 1);
        $b = $this->organizerWithEvent('bravo', 2);
        $this->organizerWithEvent('charlie', 4);

        $this->actingAs($this->host($a, $b))->getJson('/host/dashboard')
            ->assertOk()
            ->assertJson(['total_events' => 2, 'total_orders' => 3]);
    }

    public function test_host_without_an_organizer_sees_nothing(): void
    {
        $this->organizerWithEvent('someone', 2);

        $this->actingAs($this->host())->getJson('/host/dashboard')
            ->assertOk()
            ->assertJson(['total_events' => 0, 'total_orders' => 0, 'cash_receipts_total' => 0]);
    }

    public function test_chart_data_aggregates_daily_orders_and_period_breakdowns_stay_within_100_percent(): void
    {
        $mine = $this->organizerWithEvent('charts', 2);
        Order::withoutGlobalScopes()->where('organizer_id', $mine->id)->firstOrFail()
            ->forceFill(['created_at' => now()->subDays(30)])->save();
        $host = $this->host($mine);

        $dashboard = $this->actingAs($host)->getJson('/host/dashboard?days=7')->assertOk()->json();
        $this->assertSame(1, $dashboard['total_orders']);
        $this->assertLessThanOrEqual(100, collect($dashboard['order_status_breakdown'])->sum('percent'));
        $this->assertLessThanOrEqual(100, collect($dashboard['payment_method_breakdown'])->sum('percent'));

        $chart = $this->actingAs($host)->getJson('/host/dashboard/chart-data?days=7')->assertOk()->json();
        $this->assertSame(1, collect($chart['series'])->sum('orders'));
        $this->assertSame(100000, collect($chart['series'])->sum('revenue_minor'));
        $this->assertSame('JMD', $chart['currency']);
    }

    public function test_the_number_of_queries_does_not_grow_with_events_and_orders(): void
    {
        $small = $this->host($this->organizerWithEvent('small', 1));
        $large = $this->host($this->organizerWithEvent('large', 8, events: 6));
        // Within one test the application keeps PolicyCatalog's per-user memo between requests, so compare repeat visits.
        $this->dashboardQueryCount($small);
        $this->dashboardQueryCount($large);

        $smallCount = $this->dashboardQueryCount($small);
        $largeCount = $this->dashboardQueryCount($large);

        $this->assertSame($smallCount, $largeCount);
    }

    public function test_fees_and_taxes_are_the_charges_on_the_hosts_own_orders(): void
    {
        $mine = $this->organizerWithEvent('usd', 2);
        $theirs = $this->organizerWithEvent('other', 1);
        Order::withoutGlobalScopes()->update(['currency' => 'USD']);
        [$first, $second] = $this->ordersOf($mine);
        $this->charge($first, 'platform_fee', 500);
        $this->charge($second, 'host_fee', 250);
        $this->charge($first, 'tax', 700);
        $this->charge($this->ordersOf($theirs)->first(), 'platform_fee', 9900);

        $dashboard = $this->actingAs($this->host($mine))->getJson('/host/dashboard')->assertOk()->json();

        $this->assertEqualsWithDelta(7.5, $dashboard['fees_usd'], 0.001);
        $this->assertEqualsWithDelta(7.0, $dashboard['taxes_usd'], 0.001);
        $this->assertEqualsWithDelta(1985.5, $dashboard['net_usd'], 0.001);
    }

    public function test_cancellations_paid_through_a_provider_are_flagged(): void
    {
        $mine = $this->organizerWithEvent('cancel', 2);
        $host = $this->host($mine);
        [$providerPaid, $paidInCash] = $this->ordersOf($mine);
        foreach ([$providerPaid, $paidInCash] as $order) {
            CancellationRequest::create(['order_id' => $order->id, 'organizer_id' => $mine->id, 'requested_by' => $host->id, 'status' => 'pending', 'requested_at' => now()]);
        }
        Payment::create(['order_id' => $providerPaid->id, 'organizer_id' => $mine->id, 'provider' => 'stripe', 'method' => 'card', 'status' => Payment::SUCCEEDED,
            'amount_minor' => $providerPaid->total_minor, 'amount_received_minor' => $providerPaid->total_minor, 'currency' => $providerPaid->currency,
            'idempotency_key' => (string) Str::uuid(), 'provider_reference' => 'pi_dashboard_cancel']);

        $this->actingAs($host)->getJson('/host/dashboard')
            ->assertOk()
            ->assertJsonPath('cancellation_provider_paid', [(string) $providerPaid->id]);
    }
}
