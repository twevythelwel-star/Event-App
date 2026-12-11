<?php

namespace Tests\Feature;

use App\Models\CashPayment;
use App\Models\Event;
use App\Models\HandoverAuditLog;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Services\OrderPlacementService;
use App\Services\TenantContext;
use Database\Seeders\DemoAccountsSeeder;
use Database\Seeders\DemoOrdersSeeder;
use Database\Seeders\FishFryEventsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderOperationsApiTest extends TestCase
{
    use RefreshDatabase;

    private Order $otherOrganizerOrder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([FishFryEventsSeeder::class, DemoAccountsSeeder::class, DemoOrdersSeeder::class]);

        // An order at an event the demo host does not own
        $hellshire = TenantContext::withoutTenantScope(fn () => Event::where('organizer_id', 'org-hellshire-fishers')->with('menuItems')->firstOrFail());
        $result = TenantContext::withoutTenantScope(fn () => app(OrderPlacementService::class)->placeOrder($hellshire, [
            'customer_name' => 'Other Guest',
            'customer_phone' => '+1 876 555 0300',
            'method' => 'bank',
            'currency' => 'JMD',
            'payment_reference' => 'JN-0001',
            'sender_name' => 'Other Guest',
            'items' => [['menu_item_id' => $hellshire->menuItems->firstWhere('pricing_type', 'fixed')->id, 'quantity' => 1]],
        ], $this->user('attendee')));
        $this->otherOrganizerOrder = $result['order'];
    }

    private function user(string $who): User
    {
        return User::where('email', "{$who}@islandevents.example")->firstOrFail();
    }

    private function kingstonOrder(string $status): Order
    {
        return Order::withoutGlobalScopes()->where('event_id', 'evt-kingston-harbour-fry')->where('status', $status)->with('items')->firstOrFail();
    }

    public function test_host_lists_only_their_own_organizers_orders(): void
    {
        $orders = collect($this->actingAs($this->user('host'))->getJson('/api/v1/operations/orders')->assertOk()->json('data'));

        $this->assertCount(4, $orders);
        $this->assertTrue($orders->every(fn ($o) => $o['organizerId'] === 'org-kingston-youth'));
        $this->assertSame('South Florida Jamaican Fish Fry', $orders->first()['eventTitle']);
        $this->assertTrue($orders->first()['capabilities']['verify']);
        $this->assertArrayNotHasKey('secureTicketToken', $orders->first());
    }

    public function test_attendee_has_no_operable_orders(): void
    {
        $this->actingAs($this->user('attendee'))->getJson('/api/v1/operations/orders')->assertOk()->assertJsonCount(0, 'data');

        $order = $this->kingstonOrder('payment_submitted');
        $this->actingAs($this->user('attendee'))
            ->postJson("/api/v1/operations/orders/{$order->id}/payment", ['status' => 'paid'])
            ->assertNotFound();
    }

    public function test_host_cannot_touch_another_organizers_order(): void
    {
        $this->actingAs($this->user('host'))
            ->postJson("/api/v1/operations/orders/{$this->otherOrganizerOrder->id}/payment", ['status' => 'paid'])
            ->assertNotFound();

        $this->actingAs($this->user('host'))
            ->postJson('/api/v1/operations/lookup', ['code' => $this->otherOrganizerOrder->ticket_code])
            ->assertNotFound();

        $this->assertSame('payment_submitted', $this->otherOrganizerOrder->fresh()->status);
    }

    public function test_host_verifies_payment_and_it_is_audited(): void
    {
        $order = $this->kingstonOrder('payment_submitted');

        $response = $this->actingAs($this->user('host'))
            ->postJson("/api/v1/operations/orders/{$order->id}/payment", ['status' => 'paid', 'notes' => 'Matched NCB statement'])
            ->assertOk()
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.verifiedBy', 'Demo Event Host');
        $this->assertEquals((float) $order->total_amount, $response->json('data.amountPaid'));

        $this->assertDatabaseHas('security_audit_logs', ['action' => 'order_payment_status_changed', 'target_id' => $order->id]);
    }

    public function test_malformed_operations_are_refused_field_by_field_before_anything_changes(): void
    {
        $order = $this->kingstonOrder('payment_submitted');
        $host = $this->user('host');
        $receiptsBefore = CashPayment::withoutGlobalScopes()->count();
        $base = "/api/v1/operations/orders/{$order->id}";

        $this->actingAs($host)->postJson('/api/v1/operations/lookup', [])->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->actingAs($host)->postJson("{$base}/payment", ['status' => 'settled'])->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->actingAs($host)->postJson("{$base}/fulfillment", [])->assertUnprocessable()->assertJsonValidationErrors('fulfillment_status');
        $this->actingAs($host)->postJson("{$base}/items/{$order->items->first()->id}/handover", ['quantity_delta' => 0])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('quantity_delta');
        $this->actingAs($host)->postJson("{$base}/refund", ['amount' => 5, 'reason' => 'Changed plans'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('refund_reference');
        $this->actingAs($host)->postJson('/api/v1/operations/cash', ['amount' => 0])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['amount', 'event_id']);
        // A record outside the tenant is refused before its input is looked at (tenant:record runs first)
        $this->actingAs($host)->postJson('/api/v1/operations/cash/unknown-receipt/reverse', [])->assertNotFound();
        $this->actingAs($host)->postJson('/api/v1/operations/cancellation-requests/unknown-request/review', ['decision' => 'maybe'])
            ->assertNotFound();

        $this->assertSame('payment_submitted', $order->fresh()->status);
        $this->assertSame($receiptsBefore, CashPayment::withoutGlobalScopes()->count());
    }

    public function test_payment_rules_are_enforced(): void
    {
        $order = $this->kingstonOrder('payment_submitted');
        $host = $this->user('host');

        $this->actingAs($host)->postJson("/api/v1/operations/orders/{$order->id}/payment", ['status' => 'partially_paid', 'amount_paid' => $order->total_amount])
            ->assertStatus(422);
        $this->actingAs($host)->postJson("/api/v1/operations/orders/{$order->id}/payment", ['status' => 'rejected'])
            ->assertStatus(422);
        $this->actingAs($host)->postJson("/api/v1/operations/orders/{$order->id}/payment", ['status' => 'refunded'])
            ->assertStatus(422);

        $this->actingAs($host)->postJson("/api/v1/operations/orders/{$order->id}/payment", ['status' => 'partially_paid', 'amount_paid' => 5])
            ->assertOk()
            ->assertJsonPath('data.status', 'partially_paid')
            ->assertJsonPath('data.amountPaid', 5);
    }

    public function test_staff_member_can_scan_and_hand_over_but_not_verify_or_see_payment_details(): void
    {
        $staff = $this->user('staff');
        $paid = $this->kingstonOrder('paid');

        $lookup = $this->actingAs($staff)->postJson('/api/v1/operations/lookup', ['code' => strtolower($paid->ticket_code)])
            ->assertOk()
            ->assertJsonPath('data.id', $paid->id)
            ->assertJsonPath('data.capabilities.verify', false)
            ->assertJsonPath('data.capabilities.collect', true);
        foreach (['paymentReference', 'senderName', 'customerPhone', 'email', 'refunds', 'refundDetails', 'cancellation', 'secureTicketToken'] as $hiddenField) {
            $this->assertArrayNotHasKey($hiddenField, $lookup->json('data'), "{$hiddenField} must be withheld from non-verifying staff");
        }

        $pending = $this->kingstonOrder('payment_submitted');
        $this->actingAs($staff)->postJson("/api/v1/operations/orders/{$pending->id}/payment", ['status' => 'paid'])
            ->assertForbidden();
    }

    public function test_handover_tracks_portions_audits_and_closes_the_order(): void
    {
        $staff = $this->user('staff');
        $order = $this->kingstonOrder('paid');
        $chicken = $order->items->firstWhere('name', 'Jerk Chicken Meal');
        $escovitch = $order->items->firstWhere('menu_item_id', 'kgn-escovitch');

        $handover = $this->actingAs($staff)->postJson("/api/v1/operations/orders/{$order->id}/items/{$chicken->id}/handover", ['quantity_delta' => 1, 'station' => 'mains', 'staff_name' => 'Someone Else'])
            ->assertOk()
            ->assertJsonPath('data.allHandedOver', false)
            ->assertJsonPath('audit.quantityCollected', 1)
            ->assertJsonPath('audit.remainingQuantity', 1)
            ->assertJsonPath('audit.staffName', 'Demo Food Station Staff');
        $chickenLine = collect($handover->json('data.items'))->firstWhere('id', $chicken->id);
        $this->assertSame(1, $chickenLine['fulfilledQuantity']);
        $this->assertSame(1, $chickenLine['remainingQuantity']);
        $this->assertSame('paid', $chickenLine['paymentStatus']);
        $this->assertSame('partlyCollected', $chickenLine['pickupStatus']);

        // Over-collecting and unexplained reversals are refused
        $this->actingAs($staff)->postJson("/api/v1/operations/orders/{$order->id}/items/{$chicken->id}/handover", ['quantity_delta' => 5])
            ->assertStatus(422);
        $this->actingAs($staff)->postJson("/api/v1/operations/orders/{$order->id}/items/{$chicken->id}/handover", ['quantity_delta' => -1, 'action_type' => 'reversal'])
            ->assertStatus(422);

        $this->actingAs($staff)->postJson("/api/v1/operations/orders/{$order->id}/items/{$chicken->id}/handover", ['quantity_delta' => 1]);
        $this->actingAs($staff)->postJson("/api/v1/operations/orders/{$order->id}/items/{$escovitch->id}/handover", ['quantity_delta' => 1])
            ->assertOk()
            ->assertJsonPath('data.allHandedOver', true)
            ->assertJsonPath('data.fulfillmentStatus', 'collected');

        $this->assertSame(3, HandoverAuditLog::withoutGlobalScopes()->where('order_id', $order->id)->count());
        $this->assertNotNull($order->fresh()->closed_at);
    }

    public function test_unpaid_orders_need_a_reasoned_supervisor_override(): void
    {
        $host = $this->user('host');
        $order = $this->kingstonOrder('payment_submitted');
        $item = $order->items->first();

        $this->actingAs($host)->postJson("/api/v1/operations/orders/{$order->id}/items/{$item->id}/handover", ['quantity_delta' => 1])
            ->assertStatus(422);
        $this->actingAs($host)->postJson("/api/v1/operations/orders/{$order->id}/close")
            ->assertStatus(422);

        $this->actingAs($host)->postJson("/api/v1/operations/orders/{$order->id}/items/{$item->id}/handover", [
            'quantity_delta' => 1,
            'action_type' => 'supervisor_override',
            'override_reason' => 'Bank app outage; transfer screenshot shown',
            'supervisor_name' => 'Demo Event Host',
        ])->assertOk()->assertJsonPath('audit.actionType', 'supervisor_override');
    }

    public function test_cash_order_authorized_unpaid_can_be_closed(): void
    {
        $order = Order::withoutGlobalScopes()->where('event_id', 'evt-kingston-harbour-fry')->where('method', 'cash')->firstOrFail();

        $this->actingAs($this->user('host'))->postJson("/api/v1/operations/orders/{$order->id}/close", ['station' => 'all'])
            ->assertOk()
            ->assertJsonPath('data.allHandedOver', true);
    }

    public function test_fulfillment_status_updates_and_cannot_skip_handover(): void
    {
        $order = $this->kingstonOrder('payment_submitted');
        $host = $this->user('host');

        $this->actingAs($host)->postJson("/api/v1/operations/orders/{$order->id}/fulfillment", ['fulfillment_status' => 'preparing'])
            ->assertOk()
            ->assertJsonPath('data.fulfillmentStatus', 'preparing');
        $this->actingAs($host)->postJson("/api/v1/operations/orders/{$order->id}/fulfillment", ['fulfillment_status' => 'collected'])
            ->assertStatus(422);
    }

    public function test_fulfillment_status_cannot_move_backwards_and_updates_item_preparation(): void
    {
        $order = $this->kingstonOrder('payment_submitted');
        $host = $this->user('host');

        $this->actingAs($host)->postJson("/api/v1/operations/orders/{$order->id}/fulfillment", ['fulfillment_status' => 'preparing'])
            ->assertOk();
        $this->assertSame('preparing', $order->items()->firstOrFail()->fresh()->preparation_status);

        $this->actingAs($host)->postJson("/api/v1/operations/orders/{$order->id}/fulfillment", ['fulfillment_status' => 'accepted'])
            ->assertUnprocessable()
            ->assertJsonPath('error', 'Fulfillment cannot move from preparing to accepted.');
        $this->assertSame('preparing', $order->fresh()->fulfillment_status);
    }

    public function test_repeated_collection_of_an_already_collected_portion_is_rejected(): void
    {
        $order = $this->kingstonOrder('paid');
        $item = $order->items->firstWhere('name', 'Jerk Chicken Meal');
        $staff = $this->user('staff');

        $this->actingAs($staff)->postJson("/api/v1/operations/orders/{$order->id}/items/{$item->id}/handover", ['quantity_delta' => (int) $item->quantity])
            ->assertOk();
        $this->actingAs($staff)->postJson("/api/v1/operations/orders/{$order->id}/items/{$item->id}/handover", ['quantity_delta' => 1])
            ->assertUnprocessable();

        $this->assertSame((int) $item->quantity, (int) $item->fresh()->collected_quantity);
        $this->assertSame(1, HandoverAuditLog::withoutGlobalScopes()->where('order_id', $order->id)->count());
    }

    public function test_food_close_does_not_mark_ticket_lines_as_collected(): void
    {
        $order = $this->kingstonOrder('paid');
        $ticketLine = OrderItem::create([
            'order_id' => $order->id,
            'ticket_tier_id' => 'test-ga',
            'name' => 'General Admission',
            'category' => 'Tickets',
            'pricing_type' => 'fixed',
            'base_price' => 10,
            'final_item_price' => 10,
            'currency' => $order->currency,
            'quantity' => 1,
            'collected_quantity' => 0,
            'line_type' => OrderItem::TICKET,
        ]);
        $host = $this->user('host');

        $this->actingAs($host)->postJson("/api/v1/operations/orders/{$order->id}/items/{$ticketLine->id}/handover", ['quantity_delta' => 1])
            ->assertUnprocessable();
        $this->actingAs($host)->postJson("/api/v1/operations/orders/{$order->id}/close", ['station' => 'all'])
            ->assertOk()
            ->assertJsonPath('data.allHandedOver', true);

        $this->assertSame(0, (int) $ticketLine->fresh()->collected_quantity);
    }
}
