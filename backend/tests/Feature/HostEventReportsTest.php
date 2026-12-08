<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Order;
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
        $order = Order::withoutGlobalScopes()->where('organizer_id', 'org-kingston-youth')->whereNull('checked_in_at')->firstOrFail();
        $order->forceFill(['checked_in_at' => now(), 'checked_in_by' => $host->id])->save();

        $this->actingAs($host)->getJson("/api/v1/host/events/{$order->event_id}/reports/check-in")
            ->assertOk()
            ->assertJsonPath('recent_check_ins.0.order_number', $order->order_number)
            ->assertJsonPath('recent_check_ins.0.checked_in_by', $host->id);
    }
}
