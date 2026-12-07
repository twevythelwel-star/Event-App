<?php

declare(strict_types=1);

namespace Tests\Authorization;

use App\Models\Event;
use App\Models\EventWorkerAssignment;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Models\UserRole;
use App\Policies\EventWorkerPolicy;
use Database\Seeders\DemoAccountsSeeder;
use Database\Seeders\DemoOrdersSeeder;
use Database\Seeders\FishFryEventsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Regression: EventWorkerPolicy::collectFoodItem read a "station" attribute menu items do not have, so it
 * always saw "all" and let a single-station worker collect any item. A station is the item's category.
 */
class FoodStationAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private const EVENT = 'evt-kingston-harbour-fry';

    private OrderItem $item;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([FishFryEventsSeeder::class, DemoAccountsSeeder::class, DemoOrdersSeeder::class]);

        $this->item = OrderItem::whereHas('order', fn ($q) => $q->withoutGlobalScopes()->where('event_id', self::EVENT))
            ->whereNotNull('menu_item_id')
            ->whereNotNull('category')
            ->firstOrFail();
        $this->order = Order::withoutGlobalScopes()->findOrFail($this->item->order_id);
    }

    public function test_a_station_worker_collects_only_their_stations_items(): void
    {
        $policy = new EventWorkerPolicy;

        $this->assertTrue($policy->collectFoodItem($this->worker((string) $this->item->category), $this->item, $this->order));
        $this->assertFalse($policy->collectFoodItem($this->worker('Desserts-only'), $this->item, $this->order));
        $this->assertTrue($policy->collectFoodItem($this->worker('all'), $this->item, $this->order));
    }

    public function test_station_matching_ignores_case(): void
    {
        $this->assertTrue($this->item->isServedAt(strtoupper((string) $this->item->category)));
        $this->assertFalse($this->item->isServedAt('not-a-station'));
    }

    private function worker(string $station): User
    {
        $event = Event::allTenants()->findOrFail(self::EVENT);
        $user = User::create(['name' => "Worker {$station}", 'email' => uniqid('station-').'@example.test', 'password' => bcrypt('x'), 'status' => 'active']);
        UserRole::create(['user_id' => $user->id, 'role' => 'attendee', 'is_active' => true, 'assigned_at' => now()]);
        EventWorkerAssignment::create([
            'organizer_id' => $event->organizer_id, 'event_id' => $event->id, 'user_id' => $user->id,
            'worker_role' => 'food_station_worker', 'station_assignment' => $station, 'status' => 'active', 'is_active' => true,
            'starts_at' => now()->subHour(), 'expires_at' => now()->addDay(),
        ]);

        return $user;
    }
}
