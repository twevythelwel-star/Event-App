<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Ingredient;
use App\Models\IngredientStockMovement;
use App\Models\MenuItem;
use App\Models\MenuItemIngredient;
use App\Models\User;
use App\Services\Food\FoodDemandService;
use App\Services\Inventory\IngredientStockService;
use Database\Seeders\DemoAccountsSeeder;
use Database\Seeders\FishFryEventsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Ingredient inventory: stock ledger, recipes, auto-deduction on sale,
 * waste tracking, low-stock alerts and the predictive demand forecast.
 */
class FoodInventoryTest extends TestCase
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

    private function host(): User
    {
        return $this->user('host@islandevents.example');
    }

    private function event(): Event
    {
        return Event::allTenants()->findOrFail(self::EVENT);
    }

    private function menuItem(): MenuItem
    {
        return MenuItem::withoutGlobalScopes()->where('event_id', self::EVENT)->firstOrFail();
    }

    private function ingredient(array $over = []): Ingredient
    {
        $event = $this->event();

        return Ingredient::create($over + [
            'organizer_id' => $event->organizer_id,
            'event_id' => $event->id,
            'name' => 'Chicken thigh',
            'unit' => 'g',
            'stock_quantity' => 5000,
            'low_stock_threshold' => 1000,
            'unit_cost_minor' => 250, // $2.50 per kg-unit placeholder
            'currency' => 'USD',
        ]);
    }

    public function test_inventory_page_loads_for_host_and_404s_for_others(): void
    {
        $this->actingAs($this->host())
            ->get('/host/events/'.self::EVENT.'/inventory')
            ->assertOk()
            ->assertSeeText('Predicted food demand')
            ->assertSeeText('Stock ledger');

        $this->actingAs($this->user('attendee@islandevents.example'))
            ->get('/host/events/'.self::EVENT.'/inventory')
            ->assertNotFound();
    }

    public function test_ingredient_stock_movements_are_ledgered(): void
    {
        $host = $this->host();
        $ing = $this->ingredient();
        $url = '/host/events/'.self::EVENT."/inventory/ingredients/{$ing->id}/movement";

        $this->actingAs($host)->post($url, ['kind' => 'purchase', 'quantity' => '2000'])->assertRedirect();
        $this->assertSame(7000.0, (float) $ing->fresh()->stock_quantity);

        $this->actingAs($host)->post($url, ['kind' => 'waste', 'quantity' => '500', 'note' => 'Spoiled'])->assertRedirect();
        $this->assertSame(6500.0, (float) $ing->fresh()->stock_quantity);

        $this->assertSame(2, IngredientStockMovement::where('ingredient_id', $ing->id)->count());
        $this->assertTrue(IngredientStockMovement::where('ingredient_id', $ing->id)->where('reason', 'waste')->exists());
    }

    public function test_recipe_deducts_ingredients_on_sale_and_restores_on_refund(): void
    {
        $ing = $this->ingredient(['stock_quantity' => 1000]);
        $item = $this->menuItem();
        MenuItemIngredient::create([
            'menu_item_id' => $item->id, 'ingredient_id' => $ing->id,
            'quantity_per_unit' => 250, // 250g per meal
        ]);

        $svc = app(IngredientStockService::class);
        $svc->consumeForUnits($item, 3);
        $this->assertSame(250.0, (float) $ing->fresh()->stock_quantity);
        $this->assertDatabaseHas('ingredient_stock_movements', [
            'ingredient_id' => $ing->id, 'reason' => 'order_sale', 'delta' => -750,
        ]);

        // Now below the 1000g threshold → low stock surfaces.
        $this->assertTrue($ing->fresh()->isLow());

        $svc->restoreForUnits($item, 1);
        $this->assertSame(500.0, (float) $ing->fresh()->stock_quantity);
        $this->assertDatabaseHas('ingredient_stock_movements', [
            'ingredient_id' => $ing->id, 'reason' => 'refund_return', 'delta' => 250,
        ]);
    }

    public function test_recipe_links_are_event_scoped(): void
    {
        $host = $this->host();
        $ing = $this->ingredient();
        $item = $this->menuItem();

        // Foreign ingredient id (different event) must be rejected with 422.
        $otherEvent = Event::allTenants()->where('id', '!=', self::EVENT)->firstOrFail();
        $foreign = Ingredient::create([
            'organizer_id' => $otherEvent->organizer_id, 'event_id' => $otherEvent->id,
            'name' => 'Foreign', 'unit' => 'g', 'stock_quantity' => 0,
        ]);

        $this->actingAs($host)->post('/host/events/'.self::EVENT.'/inventory/recipes', [
            'menu_item_id' => $item->id, 'ingredient_id' => $foreign->id, 'quantity_per_unit' => 10,
        ])->assertStatus(422);

        $this->actingAs($host)->post('/host/events/'.self::EVENT.'/inventory/recipes', [
            'menu_item_id' => $item->id, 'ingredient_id' => $ing->id,
            'quantity_per_unit' => 100, 'substitute_ingredient_id' => $ing->id,
        ])->assertSessionHasErrors(); // substitute cannot equal ingredient

        $this->actingAs($host)->post('/host/events/'.self::EVENT.'/inventory/recipes', [
            'menu_item_id' => $item->id, 'ingredient_id' => $ing->id, 'quantity_per_unit' => 100,
        ])->assertRedirect();
        $this->assertDatabaseHas('menu_item_ingredients', [
            'menu_item_id' => $item->id, 'ingredient_id' => $ing->id, 'quantity_per_unit' => 100,
        ]);
    }

    public function test_demand_forecast_uses_real_order_lines(): void
    {
        $event = $this->event();
        $item = $this->menuItem();
        $orderId = (string) Str::uuid();
        DB::table('orders')->insert([
            'id' => $orderId, 'organizer_id' => $event->organizer_id, 'event_id' => $event->id,
            'user_id' => $this->user('attendee@islandevents.example')->id,
            'ticket_code' => 'TCK-DEM1', 'order_number' => 'ORD-DEM1',
            'customer_name' => 'Test', 'customer_phone' => '555', 'email' => 'a@b.c',
            'method' => 'cash', 'subtotal' => '10.00', 'total_amount' => '10.00', 'amount_paid' => '10.00',
            'currency' => 'USD', 'status' => 'paid', 'fulfillment_status' => 'unprepared',
            'total_minor' => 1000, 'subtotal_minor' => 1000, 'amount_paid_minor' => 1000, 'refunded_minor' => 0,
            'secure_ticket_token' => 'tok_'.$orderId, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('order_items')->insert([
            'id' => (string) Str::uuid(), 'order_id' => $orderId, 'menu_item_id' => $item->id,
            'name' => $item->name, 'quantity' => 4, 'collected_quantity' => 1,
            'base_price' => '5.00', 'final_item_price' => '20.00', 'options_total_extra' => '0.00',
            'unit_price_minor' => 500, 'line_total_minor' => 2000, 'currency' => 'USD',
            'line_type' => 'item', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $rows = app(FoodDemandService::class)->forEvent($event);
        $row = collect($rows)->firstWhere('item.id', $item->id);
        $this->assertNotNull($row);
        $this->assertSame(4, $row['sold']);
        $this->assertSame(3, $row['uncollected']);
        $this->assertContains($row['confidence'], ['low', 'medium', 'high']);
        $this->assertIsArray($row['range']);
    }
}
