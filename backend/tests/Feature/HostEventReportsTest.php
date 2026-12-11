<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Ticket;
use App\Models\User;
use Database\Seeders\DemoAccountsSeeder;
use Database\Seeders\DemoOrdersSeeder;
use Database\Seeders\FishFryEventsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HostEventReportsTest extends TestCase
{
    use RefreshDatabase;

    /** Regression: the report selected a non-existent orders.checked_by column and failed with a SQL error. */
    public function test_check_in_report_lists_who_checked_each_order_in(): void
    {
        $this->seed([FishFryEventsSeeder::class, DemoAccountsSeeder::class, DemoOrdersSeeder::class]);
        $host = User::where('email', 'host@islandevents.example')->firstOrFail();
        $order = Order::withoutGlobalScopes()->where('organizer_id', 'org-kingston-youth')->whereNull('checked_in_at')->whereDoesntHave('tickets')->firstOrFail();
        $order->forceFill(['checked_in_at' => now(), 'checked_in_by' => $host->id])->save();

        $this->actingAs($host)->getJson("/api/v1/host/events/{$order->event_id}/reports/check-in")
            ->assertOk()
            ->assertJsonPath('recent_check_ins.0.order_number', $order->order_number)
            ->assertJsonPath('recent_check_ins.0.checked_in_by', $host->id);
    }

    public function test_check_in_report_counts_individually_scanned_tickets_before_the_whole_order_is_checked_in(): void
    {
        $this->seed([FishFryEventsSeeder::class, DemoAccountsSeeder::class, DemoOrdersSeeder::class]);
        $host = User::where('email', 'host@islandevents.example')->firstOrFail();
        $order = Order::withoutGlobalScopes()->where('organizer_id', 'org-kingston-youth')->whereNull('checked_in_at')->firstOrFail();
        $line = OrderItem::create([
            'order_id' => $order->id,
            'ticket_tier_id' => 'report-ga',
            'name' => 'General Admission',
            'category' => 'Tickets',
            'pricing_type' => 'fixed',
            'base_price' => '10.00',
            'unit_price_minor' => 1000,
            'currency' => $order->currency,
            'quantity' => 2,
            'line_type' => OrderItem::TICKET,
        ]);
        $token = Order::generateSecureTicketToken();
        Ticket::create([
            'order_id' => $order->id,
            'order_item_id' => $line->id,
            'ticket_tier_id' => 'report-ga',
            'serial' => 1,
            'token_hash' => Order::hashTicketToken($token),
            'token_encrypted' => $token,
            'checked_in_at' => now(),
            'checked_in_by' => $host->id,
        ]);

        $this->actingAs($host)->getJson("/api/v1/host/events/{$order->event_id}/reports/check-in")
            ->assertOk()
            ->assertJsonPath('check_ins.total_tickets', 2)
            ->assertJsonPath('check_ins.checked_in', 1)
            ->assertJsonPath('check_ins.pending_check_in', 1)
            ->assertJsonPath('recent_check_ins.0.ticket_serial', 1)
            ->assertJsonPath('recent_check_ins.0.admission_scope', 'individual');
    }

    public function test_financial_report_keeps_each_order_currency_separate(): void
    {
        $this->seed([FishFryEventsSeeder::class, DemoAccountsSeeder::class, DemoOrdersSeeder::class]);
        $host = User::where('email', 'host@islandevents.example')->firstOrFail();
        $usdOrder = Order::withoutGlobalScopes()->where('organizer_id', 'org-kingston-youth')->firstOrFail();
        $event = $usdOrder->event()->withoutGlobalScopes()->firstOrFail();
        $event->forceFill(['currency' => 'USD'])->save();
        $jmdOrder = Order::withoutGlobalScopes()->create([
            'organizer_id' => $usdOrder->organizer_id,
            'event_id' => $usdOrder->event_id,
            'user_id' => $usdOrder->user_id,
            'ticket_code' => 'SFF-REPORTJMD',
            'order_number' => 'ORD-REPORTJMD',
            'customer_name' => 'JMD Report Guest',
            'customer_phone' => '+18765550199',
            'method' => 'bank',
            'subtotal_minor' => 2000,
            'total_minor' => 2200,
            'amount_paid_minor' => 2200,
            'currency' => 'JMD',
            'status' => 'paid',
            'secure_ticket_token' => Order::generateSecureTicketToken(),
        ]);

        $this->actingAs($host)->getJson("/api/v1/host/events/{$usdOrder->event_id}/reports/financial")
            ->assertOk()
            ->assertJsonPath('currency', 'USD')
            ->assertJsonPath('currency_breakdown.USD.currency', 'USD')
            ->assertJsonPath('currency_breakdown.JMD.currency', 'JMD')
            ->assertJsonPath('currency_breakdown.JMD.orders.total_orders', 1)
            ->assertJsonPath('currency_breakdown.JMD.financials.gross_sales', 22);
    }
}
