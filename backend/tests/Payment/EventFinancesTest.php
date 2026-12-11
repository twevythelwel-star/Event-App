<?php

declare(strict_types=1);

namespace Tests\Payment;

use App\Models\Event;
use App\Models\EventExpense;
use App\Models\EventFinancialPlan;
use App\Models\OrderCharge;
use App\Models\User;
use Database\Seeders\DemoAccountsSeeder;
use Database\Seeders\FishFryEventsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Per-event finances: profitability calculator, expense tracking and the
 * profit & loss statement — all figures derived from real records.
 */
class EventFinancesTest extends TestCase
{
    use RefreshDatabase;

    private const EVENT = 'evt-kingston-harbour-fry';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([FishFryEventsSeeder::class, DemoAccountsSeeder::class]);
    }

    private function user(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }

    private function order(string $status = 'paid', int $totalMinor = 10000, string $currency = 'USD'): string
    {
        $event = Event::allTenants()->findOrFail(self::EVENT);
        $id = (string) Str::uuid();
        DB::table('orders')->insert([
            'id' => $id, 'organizer_id' => $event->organizer_id, 'event_id' => $event->id,
            'user_id' => $this->user('attendee@islandevents.example')->id,
            'ticket_code' => 'TCK-'.substr($id, 0, 8), 'order_number' => 'ORD-'.substr($id, 0, 8),
            'customer_name' => 'Test', 'customer_phone' => '555', 'email' => 'a@b.c',
            'method' => 'cash', 'subtotal' => '10.00', 'total_amount' => '10.00', 'amount_paid' => '10.00',
            'currency' => $currency, 'status' => $status, 'fulfillment_status' => 'unprepared',
            'total_minor' => $totalMinor, 'subtotal_minor' => $totalMinor, 'amount_paid_minor' => $status === 'paid' ? $totalMinor : 0,
            'refunded_minor' => 0,
            'secure_ticket_token' => 'tok_'.$id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    public function test_finances_page_loads_for_the_event_host(): void
    {
        $this->actingAs($this->user('host@islandevents.example'))
            ->get('/host/events/'.self::EVENT.'/finances')
            ->assertOk()
            ->assertSeeText('Profitability calculator')
            ->assertSeeText('Profit & loss')
            ->assertSeeText('Expenses');
    }

    public function test_other_users_cannot_open_event_finances(): void
    {
        $this->actingAs($this->user('attendee@islandevents.example'))
            ->get('/host/events/'.self::EVENT.'/finances')
            ->assertNotFound();
    }

    public function test_profitability_plan_saves_and_shows_break_even_and_loss_warning(): void
    {
        $host = $this->user('host@islandevents.example');

        $this->actingAs($host)->post('/host/events/'.self::EVENT.'/finances/plan', [
            'currency' => 'USD',
            'venue_cost' => '2000', 'staff_cost' => '800', 'marketing_cost' => '200',
            'expected_tickets' => '100', 'expected_ticket_revenue' => '5000',
        ])->assertRedirect();

        $plan = EventFinancialPlan::where('event_id', self::EVENT)->firstOrFail();
        $this->assertSame(300000, $plan->totalCostMinor());
        $this->assertSame(500000, $plan->expectedRevenueMinor());
        $this->assertSame(200000, $plan->expectedProfitMinor());
        $this->assertSame(60, $plan->breakEvenTickets()); // $3000 cost / $50 avg ticket

        $this->actingAs($host)->get('/host/events/'.self::EVENT.'/finances')
            ->assertSee('Expected profit')
            ->assertSee('Break-even tickets')
            ->assertDontSee('Loss projected');
    }

    public function test_another_users_invalid_plan_is_a_404_before_validation(): void
    {
        $this->actingAs($this->user('attendee@islandevents.example'))
            ->post('/host/events/'.self::EVENT.'/finances/plan', ['venue_cost' => 'lots'])
            ->assertNotFound();
        $this->actingAs($this->user('host@islandevents.example'))
            ->post('/host/events/'.self::EVENT.'/finances/plan', ['venue_cost' => 'lots'])
            ->assertSessionHasErrors(['currency', 'venue_cost']);
        $this->assertDatabaseMissing('event_financial_plans', ['event_id' => self::EVENT]);
    }

    public function test_loss_projected_warning_when_costs_exceed_revenue(): void
    {
        $host = $this->user('host@islandevents.example');
        $this->actingAs($host)->post('/host/events/'.self::EVENT.'/finances/plan', [
            'currency' => 'USD', 'venue_cost' => '9000', 'expected_ticket_revenue' => '1000',
        ])->assertRedirect();

        $this->actingAs($host)->get('/host/events/'.self::EVENT.'/finances')
            ->assertSee('Loss projected')
            ->assertSee('Projected loss');
    }

    public function test_expenses_record_and_paid_expenses_cannot_be_deleted(): void
    {
        $host = $this->user('host@islandevents.example');
        $url = '/host/events/'.self::EVENT.'/finances/expenses';

        $this->actingAs($host)->post($url, [
            'category' => 'venue', 'payee' => 'Harbour Hall', 'description' => 'Hall hire',
            'amount' => '1500.00', 'currency' => 'USD', 'expense_on' => now()->toDateString(), 'status' => 'paid',
        ])->assertRedirect();

        $expense = EventExpense::where('event_id', self::EVENT)->firstOrFail();
        $this->assertSame(150000, $expense->amount_minor);
        $this->assertDatabaseHas('security_audit_logs', ['action' => 'event_expense_recorded']);

        $this->actingAs($host)->delete('/host/events/'.self::EVENT."/finances/expenses/{$expense->id}")
            ->assertStatus(422);
        $this->assertDatabaseHas('event_expenses', ['id' => $expense->id]);

        // A planned expense can be removed.
        $this->actingAs($host)->post($url, [
            'category' => 'marketing', 'description' => 'Flyers', 'amount' => '50',
            'currency' => 'USD', 'expense_on' => now()->toDateString(), 'status' => 'planned',
        ]);
        $planned = EventExpense::where('event_id', self::EVENT)->where('status', 'planned')->firstOrFail();
        $this->actingAs($host)->delete('/host/events/'.self::EVENT."/finances/expenses/{$planned->id}")->assertRedirect();
        $this->assertDatabaseMissing('event_expenses', ['id' => $planned->id]);
    }

    public function test_profit_and_loss_uses_real_orders_charges_and_expenses(): void
    {
        $host = $this->user('host@islandevents.example');
        $orderId = $this->order('paid', 10000);
        OrderCharge::create([
            'order_id' => $orderId, 'currency' => 'USD', 'kind' => 'platform_fee',
            'label' => 'Platform fee', 'amount_minor' => 500,
        ]);
        DB::table('orders')->where('id', $orderId)->update(['refunded_minor' => 1000]);

        // A pending order must not count as revenue.
        $this->order('payment_submitted', 99900);

        EventExpense::create([
            'organizer_id' => Event::allTenants()->findOrFail(self::EVENT)->organizer_id,
            'event_id' => self::EVENT, 'category' => 'staff', 'description' => 'Wages',
            'amount_minor' => 2000, 'currency' => 'USD', 'expense_on' => now()->toDateString(), 'status' => 'paid',
        ]);

        // Net revenue = 10000 − 500 fee − 1000 refund = 8500; profit = 8500 − 2000 expense = 6500.
        $response = $this->actingAs($host)->get('/host/events/'.self::EVENT.'/finances')->assertOk();
        $response->assertSee('Net revenue')
            ->assertSee('Net profit')
            ->assertSee('$85.00')
            ->assertSee('$65.00');
    }

    public function test_pnl_export_returns_csv(): void
    {
        $host = $this->user('host@islandevents.example');
        $this->order('paid', 5000);

        $response = $this->actingAs($host)->get('/host/events/'.self::EVENT.'/finances/export');
        $response->assertOk();
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('content-type'));
        $csv = $response->streamedContent();
        $this->assertStringContainsString('Profit & loss', $csv);
        $this->assertStringContainsString('Expenses', $csv);
    }
}
