<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Order;
use App\Models\User;
use App\Services\StaffPerformanceService;
use Database\Seeders\DemoAccountsSeeder;
use Database\Seeders\DemoOrdersSeeder;
use Database\Seeders\FishFryEventsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StaffPerformanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_scans_by_a_member_without_a_worker_assignment_are_counted(): void
    {
        $this->seed([FishFryEventsSeeder::class, DemoAccountsSeeder::class, DemoOrdersSeeder::class]);
        $scanner = User::where('email', 'host@islandevents.example')->firstOrFail();
        $order = Order::withoutGlobalScopes()->whereNull('checked_in_at')->firstOrFail();
        $order->forceFill(['checked_in_at' => now(), 'checked_in_by' => $scanner->id])->save();
        $event = Event::withoutGlobalScopes()->findOrFail($order->event_id);

        $staff = collect(app(StaffPerformanceService::class)->performanceForEvent($event)['staff']);

        $row = $staff->first(fn (array $member) => (string) $member['user_id'] === (string) $scanner->id);
        $this->assertNotNull($row);
        $this->assertSame(1, $row['scans']);
    }
}
