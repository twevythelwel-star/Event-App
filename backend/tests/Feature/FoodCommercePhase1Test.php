<?php

namespace Tests\Feature;

use App\Events\OrderStatusUpdated;
use App\Models\Event;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderModification;
use App\Models\Organizer;
use App\Models\PickupWindow;
use App\Models\User;
use App\Services\OrderModificationService;
use App\Services\OrderPlacementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event as EventFacade;
use Tests\TestCase;

/**
 * Phase 1 food commerce: pickup windows as addressable slots, real-time order status with history,
 * ingredient-level customizations and dietary flags, and pre-cutoff order modification.
 */
class FoodCommercePhase1Test extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    private User $buyer;

    private MenuItem $rice;

    private MenuItem $chicken;

    protected function setUp(): void
    {
        parent::setUp();

        $organizer = Organizer::create(['name' => 'Phase One Kitchen', 'slug' => 'phase-one-kitchen']);
        $this->event = Event::allTenants()->create([
            'organizer_id' => $organizer->id,
            'slug' => 'phase-one-feast',
            'title' => 'Phase One Feast',
            'date_str' => 'Sunday, November 24, 2026',
            'time_str' => '6:00 PM – 11:00 PM',
            'event_date_iso' => now()->addDays(10)->toDateString(),
            'start_time' => '18:00',
            'end_time' => '23:00',
            'timezone' => 'America/New_York',
            'currency' => 'USD',
            'venue_name' => 'Test Hall',
            'venue_address' => '1 Test Ave, Miami, FL 33101, United States',
            'organizer_name' => 'Phase One Kitchen',
            'organizer_phone' => '+13055550100',
            'advance_order_deadline' => now()->addDays(5),
            'status' => 'published',
            'is_ordering_open' => true,
            'food_pickup_windows' => [
                ['start' => '18:00', 'end' => '19:00', 'max_orders' => 2],
                ['start' => '19:00', 'end' => '20:00', 'max_orders' => null],
            ],
            'ticket_tiers' => [],
        ]);
        $this->rice = MenuItem::allTenants()->create([
            'organizer_id' => $organizer->id, 'event_id' => $this->event->id, 'name' => 'Rice and Peas',
            'category' => 'Rice and Grains', 'pricing_type' => 'fixed', 'price_usd' => '4.00', 'price_jmd' => 0,
            'currency' => 'USD', 'available_stock' => 50, 'is_active' => true,
        ]);
        $this->chicken = MenuItem::allTenants()->create([
            'organizer_id' => $organizer->id, 'event_id' => $this->event->id, 'name' => 'Jerk Chicken',
            'category' => 'Poultry', 'pricing_type' => 'fixed', 'price_usd' => '12.00', 'price_jmd' => 0,
            'currency' => 'USD', 'available_stock' => 20, 'is_active' => true,
            'ingredients' => 'Chicken, scallion, thyme, scotch bonnet',
        ]);
        $this->buyer = User::create(['name' => 'Phase Buyer', 'email' => 'phase@example.test', 'phone' => '+13055550123', 'password' => bcrypt('password'), 'status' => 'active']);
    }

    private function place(array $items, array $extra = [], ?User $user = null): array
    {
        return app(OrderPlacementService::class)->placeOrder(Event::allTenants()->findOrFail($this->event->id), array_merge([
            'customer_name' => 'Phase Buyer', 'customer_phone' => '+1 305 555 0123', 'method' => 'cash', 'items' => $items,
        ], $extra), $user ?? $this->buyer);
    }

    // ---- Pickup windows ------------------------------------------------------------------------------------

    public function test_pickup_windows_are_listed_with_capacity_and_orders_link_the_slot(): void
    {
        $this->actingAs($this->buyer);
        $response = $this->getJson("/api/v1/events/{$this->event->id}/pickup-windows");
        $response->assertOk();
        $windows = collect($response->json('data'));
        $this->assertCount(2, $windows);
        $this->assertSame('18:00-19:00', $windows[0]['key']);
        $this->assertSame(2, $windows[0]['max_orders']);
        $this->assertNull($windows[1]['remaining'], 'An uncapped window reports no remaining count.');

        $result = $this->place([['menu_item_id' => $this->rice->id, 'quantity' => 1]],
            ['food' => ['pickup_window' => '18:00-19:00']]);
        $this->assertTrue($result['success'], $result['error'] ?? '');
        $this->assertSame('18:00-19:00', $result['order']->pickup_window);
        $this->assertNotNull($result['order']->pickup_window_id, 'The order links the pickup_windows row.');

        $slot = PickupWindow::withoutGlobalScopes()->where('event_id', $this->event->id)->where('key', '18:00-19:00')->firstOrFail();
        $this->assertSame($slot->id, $result['order']->pickup_window_id);
        $this->assertSame(1, $slot->ordersPlaced());

        $after = $this->getJson("/api/v1/events/{$this->event->id}/pickup-windows")->json('data');
        $this->assertSame(1, $after[0]['orders_placed']);
        $this->assertSame(1, $after[0]['remaining']);
    }

    public function test_a_full_pickup_window_rejects_new_orders_but_frees_cancelled_slots(): void
    {
        $this->place([['menu_item_id' => $this->rice->id, 'quantity' => 1]], ['food' => ['pickup_window' => '18:00-19:00']]);
        $second = $this->place([['menu_item_id' => $this->rice->id, 'quantity' => 1]], ['food' => ['pickup_window' => '18:00-19:00']], User::create([
            'name' => 'Other', 'email' => 'other@example.test', 'phone' => '+13055550999', 'password' => bcrypt('x'), 'status' => 'active',
        ]));
        $this->assertTrue($second['success'], $second['error'] ?? '');

        $third = $this->place([['menu_item_id' => $this->rice->id, 'quantity' => 1]], ['food' => ['pickup_window' => '18:00-19:00']], User::create([
            'name' => 'Third', 'email' => 'third@example.test', 'phone' => '+13055550888', 'password' => bcrypt('x'), 'status' => 'active',
        ]));
        $this->assertFalse($third['success']);
        $this->assertStringContainsString('is full', $third['error']);

        // Cancelling one order frees its slot.
        $first = Order::withoutGlobalScopes()->where('pickup_window', '18:00-19:00')->firstOrFail();
        $first->update(['status' => 'cancelled']);
        $fourth = $this->place([['menu_item_id' => $this->rice->id, 'quantity' => 1]], ['food' => ['pickup_window' => '18:00-19:00']], User::create([
            'name' => 'Fourth', 'email' => 'fourth@example.test', 'phone' => '+13055550777', 'password' => bcrypt('x'), 'status' => 'active',
        ]));
        $this->assertTrue($fourth['success'], $fourth['error'] ?? '');
    }

    // ---- Order status + history ----------------------------------------------------------------------------

    public function test_order_status_endpoint_returns_state_history_and_blocks_other_customers(): void
    {
        $result = $this->place([['menu_item_id' => $this->rice->id, 'quantity' => 2]],
            ['food' => ['pickup_window' => '19:00-20:00'], 'dietary_requirements' => ['vegetarian']]);
        $this->assertTrue($result['success'], $result['error'] ?? '');
        $order = $result['order'];

        $this->actingAs($this->buyer);
        $response = $this->getJson("/api/v1/orders/{$order->id}/status");
        $response->assertOk();
        $data = $response->json('data');
        $this->assertSame($order->order_number, $data['order_number']);
        $this->assertSame('19:00-20:00', $data['pickup_window']['key']);
        $this->assertSame(['vegetarian'], $data['dietary_requirements']);
        $this->assertSame(2, $data['items'][0]['quantity']);
        $this->assertNotEmpty($data['history'], 'Placement writes a status history row.');
        $this->assertStringContainsString('placed', strtolower((string) $data['history'][0]['note']));

        // Someone else's order is a 404, not a 403.
        $other = User::create(['name' => 'Nosy', 'email' => 'nosy@example.test', 'phone' => '+13055550666', 'password' => bcrypt('x'), 'status' => 'active']);
        $this->actingAs($other);
        $this->getJson("/api/v1/orders/{$order->id}/status")->assertNotFound();
    }

    public function test_order_stream_endpoint_sends_the_status_as_a_server_sent_event_and_blocks_other_customers(): void
    {
        $order = $this->place([['menu_item_id' => $this->rice->id, 'quantity' => 1]],
            ['food' => ['pickup_window' => '19:00-20:00']])['order'];

        $this->actingAs($this->buyer);
        $response = $this->get(route('api.orders.stream', $order));
        $response->assertOk();
        $this->assertStringStartsWith('text/event-stream', (string) $response->headers->get('Content-Type'));
        $body = $response->streamedContent();
        $this->assertStringContainsString("event: order.status\n", $body);
        $this->assertMatchesRegularExpression('/^data: (.+)$/m', $body);
        preg_match('/^data: (.+)$/m', $body, $matches);
        $this->assertSame($order->order_number, json_decode($matches[1], true)['order_number']);

        $other = User::create(['name' => 'Nosy', 'email' => 'nosy@example.test', 'phone' => '+13055550666', 'password' => bcrypt('x'), 'status' => 'active']);
        $this->actingAs($other);
        $this->get(route('api.orders.stream', $order))->assertNotFound();
    }

    public function test_fulfillment_changes_write_history_and_dispatch_the_status_event(): void
    {
        EventFacade::fake([OrderStatusUpdated::class]);
        $order = $this->place([['menu_item_id' => $this->rice->id, 'quantity' => 1]],
            ['food' => ['pickup_window' => '19:00-20:00']])['order'];

        $order->update(['fulfillment_status' => 'accepted']);
        EventFacade::assertDispatched(OrderStatusUpdated::class);

        $order->update(['fulfillment_status' => 'preparing']);
        $history = $order->statusHistory()->get();
        $this->assertGreaterThanOrEqual(3, $history->count(), 'placed + two fulfillment changes');
        $this->assertSame('preparing', $history->last()->fulfillment_status);
        $this->assertStringContainsString('fulfillment', $history->last()->note);
    }

    // ---- Customizations -------------------------------------------------------------------------------------

    public function test_ingredient_removals_and_dietary_flags_are_stored_and_validated(): void
    {
        $result = $this->place([['menu_item_id' => $this->chicken->id, 'quantity' => 1,
            'removed_ingredients' => ['scotch bonnet', 'THYME']]],
            ['food' => ['pickup_window' => '19:00-20:00'], 'dietary_requirements' => ['gluten_free', 'not_a_tag']]);
        $this->assertTrue($result['success'], $result['error'] ?? '');
        $order = $result['order'];

        // Removals keep the dish's own ingredient casing and land in the line's frozen customizations.
        $line = $order->items->firstWhere('menu_item_id', $this->chicken->id);
        $this->assertSame(['scotch bonnet', 'thyme'], array_map('mb_strtolower', $line->customizations['removed_ingredients']));
        $this->assertContains('No scotch bonnet', $line->selected_options_summary);

        // Unknown dietary tags are dropped; known ones are stored on the order.
        $this->assertSame(['gluten_free'], $order->dietary_requirements);

        // An ingredient that isn't on the dish is refused, not silently dropped.
        $bad = $this->place([['menu_item_id' => $this->chicken->id, 'quantity' => 1,
            'removed_ingredients' => ['pineapple']]],
            ['food' => ['pickup_window' => '19:00-20:00']]);
        $this->assertFalse($bad['success']);
        $this->assertStringContainsString("isn't an ingredient", $bad['error']);

        // A dish with no ingredient list can't take removals.
        $bad2 = $this->place([['menu_item_id' => $this->rice->id, 'quantity' => 1,
            'removed_ingredients' => ['anything']]],
            ['food' => ['pickup_window' => '19:00-20:00']]);
        $this->assertFalse($bad2['success']);
        $this->assertStringContainsString('no ingredient list', $bad2['error']);
    }

    // ---- Order modification ---------------------------------------------------------------------------------

    public function test_an_order_can_be_modified_before_the_cutoff_with_repriced_totals_and_audit(): void
    {
        $result = $this->place([
            ['menu_item_id' => $this->chicken->id, 'quantity' => 1],
            ['menu_item_id' => $this->rice->id, 'quantity' => 2],
        ], ['food' => ['pickup_window' => '19:00-20:00']]);
        $this->assertTrue($result['success'], $result['error'] ?? '');
        $order = $result['order'];
        $this->assertSame(2000, (int) $order->subtotal_minor);
        $this->assertSame(19, (int) $this->chicken->fresh()->available_stock);
        $this->assertSame(48, (int) $this->rice->fresh()->available_stock);

        $this->actingAs($this->buyer);
        $line = $order->items->firstWhere('menu_item_id', $this->chicken->id);
        $riceLine = $order->items->firstWhere('menu_item_id', $this->rice->id);

        $response = $this->patchJson("/api/v1/orders/{$order->id}", [
            'items' => [
                ['order_item_id' => $line->id, 'quantity' => 2, 'removed_ingredients' => ['scotch bonnet']],
                ['order_item_id' => $riceLine->id, 'quantity' => 1],
            ],
            'pickup_window' => '18:00-19:00',
            'dietary_requirements' => ['vegan'],
        ]);
        $response->assertOk();

        $order->refresh();
        // 2 × 12.00 chicken + 1 × 4.00 rice
        $this->assertSame(2800, (int) $order->subtotal_minor);
        $this->assertSame('18:00-19:00', $order->pickup_window);
        $this->assertSame(['vegan'], $order->dietary_requirements);
        $this->assertSame(['scotch bonnet'], array_map('mb_strtolower', $order->items->firstWhere('menu_item_id', $this->chicken->id)->customizations['removed_ingredients']));

        // Stock followed the change: one more chicken reserved, one rice returned.
        $this->assertSame(18, (int) $this->chicken->fresh()->available_stock);
        $this->assertSame(49, (int) $this->rice->fresh()->available_stock);

        // The modification is audited with before/after totals.
        $mod = OrderModification::where('order_id', $order->id)->firstOrFail();
        $this->assertSame(2000, (int) $mod->subtotal_before_minor);
        $this->assertSame(2800, (int) $mod->subtotal_after_minor);
        $this->assertSame($this->buyer->id, (int) $mod->user_id);
        $this->assertNotEmpty($mod->changes);
    }

    public function test_modification_is_refused_after_the_cutoff_or_once_preparation_starts(): void
    {
        $order = $this->place([['menu_item_id' => $this->rice->id, 'quantity' => 1]],
            ['food' => ['pickup_window' => '19:00-20:00']])['order'];
        $this->actingAs($this->buyer);

        // Past the cutoff: a huge deadline pushes it into the past.
        $this->event->update(['food_order_modification_deadline_hours' => 24 * 60]);
        $info = app(OrderModificationService::class)->modificationInfo($order->fresh(['items', 'event']));
        $this->assertFalse($info['allowed']);
        $this->assertStringContainsString('deadline', $info['reason']);

        $this->patchJson("/api/v1/orders/{$order->id}", [
            'items' => [['order_item_id' => $order->items->first()->id, 'quantity' => 5]],
        ])->assertStatus(422);

        // Back inside the window, but the kitchen has started: refused too.
        $this->event->update(['food_order_modification_deadline_hours' => 24]);
        $order->update(['fulfillment_status' => 'preparing']);
        $blocked = $this->patchJson("/api/v1/orders/{$order->id}", [
            'items' => [['order_item_id' => $order->items->first()->id, 'quantity' => 5]],
        ]);
        $blocked->assertStatus(422);
        $this->assertSame(1, (int) $order->items->first()->fresh()->quantity, 'A refused modification changes nothing.');
    }

    public function test_adding_and_removing_dishes_and_moving_windows_reprices_the_order(): void
    {
        $order = $this->place([['menu_item_id' => $this->rice->id, 'quantity' => 1]],
            ['food' => ['pickup_window' => '19:00-20:00']])['order'];
        $this->actingAs($this->buyer);

        // Swap rice for two chickens and move to the capped window.
        $response = $this->patchJson("/api/v1/orders/{$order->id}", [
            'items' => [
                ['menu_item_id' => $this->chicken->id, 'quantity' => 2],
            ],
            'pickup_window' => '18:00-19:00',
        ]);
        $response->assertOk();
        $order->refresh();
        $this->assertSame(1, $order->items->count(), 'The old line was replaced by the submitted set.');
        $this->assertSame($this->chicken->id, $order->items->first()->menu_item_id);
        $this->assertSame(2400, (int) $order->subtotal_minor);
        $this->assertSame(18, (int) $this->chicken->fresh()->available_stock);
        $this->assertSame(50, (int) $this->rice->fresh()->available_stock, 'Removed dish stock returned.');
    }

    public function test_ticket_page_shows_food_status_and_streams_live_updates_to_the_buyer_only(): void
    {
        $result = $this->place([['menu_item_id' => $this->rice->id, 'quantity' => 1]], ['food' => ['pickup_window' => '19:00-20:00']]);
        $this->assertTrue($result['success'], $result['error'] ?? '');
        $order = $result['order'];

        $this->actingAs($this->buyer)->get(route('tickets.show', $order))
            ->assertOk()
            ->assertSee('Your food')
            ->assertSee(json_encode(route('tickets.stream', $order)), false);

        $order->forceFill(['fulfillment_status' => 'ready_for_pickup'])->save();
        $stream = $this->actingAs($this->buyer)->get(route('tickets.stream', $order));
        $stream->assertOk()->assertHeader('Content-Type', 'text/event-stream; charset=UTF-8');
        $body = $stream->streamedContent();
        $this->assertStringContainsString('event: order.status', $body);
        $this->assertStringContainsString('"fulfillment_status":"ready_for_pickup"', $body);
        $this->assertStringContainsString('"fulfillment_label":"Ready for pickup"', $body);

        $other = User::create(['name' => 'Nosy', 'email' => 'nosy-stream@example.test', 'phone' => '+13055550667', 'password' => bcrypt('x'), 'status' => 'active']);
        $this->actingAs($other)->get(route('tickets.stream', $order))->assertNotFound();
    }
}
