<?php

namespace Tests\Tickets;

use App\Models\Event;
use App\Models\EventWorkerAssignment;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Organizer;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Checkout\TicketTransferService;
use App\Services\EventWorkerService;
use App\Services\GuestOrderService;
use App\Services\TicketIssuanceService;
use App\Services\TicketVerificationService;
use App\Support\OrderDocuments;
use App\Support\TicketRestrictionEvaluator;
use App\Support\TicketTheme;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Individual ticket credentials: each unit of a ticket order line gets its own
 * tok_ token, admits exactly one guest, and the order-level credential still works
 * as a whole-order pass that admits every outstanding ticket.
 */
class IndividualTicketCheckInTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    private User $checker;

    protected function setUp(): void
    {
        parent::setUp();

        $organizer = Organizer::create(['name' => 'Ticket Org', 'slug' => 'ticket-org']);
        $this->event = Event::allTenants()->create([
            'organizer_id' => $organizer->id,
            'slug' => 'ticket-night',
            'title' => 'Ticket Night',
            'date_str' => 'Saturday, November 28, 2026',
            'time_str' => '6:00 PM - 11:00 PM',
            'venue_name' => 'Pier',
            'venue_address' => 'Kingston',
            'organizer_name' => 'Ticket Org',
            'organizer_phone' => '+18765550000',
            'advance_order_deadline' => now()->addWeek(),
            'status' => 'published',
        ]);

        $this->checker = User::create(['name' => 'Ticket Checker', 'email' => 'checker@example.test', 'password' => bcrypt('password'), 'status' => 'active']);
        EventWorkerAssignment::create([
            'organizer_id' => $organizer->id,
            'event_id' => $this->event->id,
            'user_id' => $this->checker->id,
            'worker_role' => 'ticket_checker',
            'status' => 'active',
            'is_active' => true,
        ]);
    }

    /**
     * A paid order with one ticket line of the given quantity, plus its issued
     * individual Ticket credentials. Returns [order, rawOrderToken, tickets].
     *
     * @return array{0: Order, 1: string, 2: Collection<int, Ticket>}
     */
    private function ticketedOrder(int $quantity = 2, string $code = 'TKT', ?int $ownerId = null): array
    {
        $rawOrderToken = Order::generateSecureTicketToken();
        $order = Order::allTenants()->create([
            'organizer_id' => $this->event->organizer_id,
            'event_id' => $this->event->id,
            'user_id' => $ownerId,
            'ticket_code' => $code,
            'order_number' => "ORD-{$code}",
            'customer_name' => 'Group Guest',
            'customer_phone' => '+1 876 555 0101',
            'method' => 'bank',
            'subtotal' => 4000,
            'total_amount' => 4000,
            'amount_paid' => 4000,
            'currency' => 'JMD',
            'status' => 'paid',
            'secure_ticket_token' => $rawOrderToken,
        ]);

        $line = new OrderItem([
            'order_id' => $order->id,
            'ticket_tier_id' => 'ga',
            'name' => 'General Admission',
            'category' => 'Tickets',
            'pricing_type' => 'fixed',
            'base_price' => '20.00',
            'final_item_price' => '20.00',
            'unit_price_minor' => 2000,
            'currency' => 'JMD',
            'quantity' => $quantity,
            'line_type' => OrderItem::TICKET,
        ]);
        $line->id = (string) Str::uuid();
        $line->save();

        app(TicketIssuanceService::class)->issueForOrder($order);

        return [$order, $rawOrderToken, Ticket::withoutGlobalScopes()->where('order_id', $order->id)->orderBy('serial')->get()];
    }

    private function scan(string $code, ?string $requestId = null)
    {
        return $this->actingAs($this->checker)->postJson("/worker/events/{$this->event->id}/scan", array_filter([
            'ticket_code' => $code, 'scan_request_id' => $requestId,
        ], fn ($value) => $value !== null));
    }

    public function test_each_ticket_unit_gets_its_own_credential(): void
    {
        [, , $tickets] = $this->ticketedOrder(3);

        $this->assertCount(3, $tickets);
        $this->assertSame([1, 2, 3], $tickets->pluck('serial')->all());
        $this->assertSame(3, $tickets->pluck('token_hash')->unique()->count());
        foreach ($tickets as $ticket) {
            $this->assertMatchesRegularExpression('/^tok_[a-f0-9]{64}$/', (string) $ticket->token_encrypted);
            $this->assertSame(Order::hashTicketToken((string) $ticket->token_encrypted), $ticket->token_hash);
        }
    }

    public function test_issuance_is_idempotent(): void
    {
        [$order] = $this->ticketedOrder(2);

        $this->assertSame(0, app(TicketIssuanceService::class)->issueForOrder($order->fresh()));
        $this->assertSame(2, Ticket::withoutGlobalScopes()->where('order_id', $order->id)->count());
    }

    public function test_individual_tickets_admit_one_at_a_time(): void
    {
        [$order, , $tickets] = $this->ticketedOrder(2);

        $first = $this->scan((string) $tickets[0]->token_encrypted)
            ->assertOk()
            ->assertJson(['success' => true, 'valid' => true, 'already_admitted' => false]);
        $this->assertSame('ticket', $first->json('ticket.admission_scope'));
        $this->assertSame(1, $first->json('ticket.tickets_remaining'));

        $this->assertNotNull($tickets[0]->fresh()->checked_in_at);
        $this->assertNull($tickets[1]->fresh()->checked_in_at);
        // The order credential stays open until the last ticket is admitted.
        $this->assertNull($order->fresh()->checked_in_at);

        $second = $this->scan((string) $tickets[1]->token_encrypted)->assertOk();
        $this->assertTrue($second->json('success'));
        $this->assertSame(0, $second->json('ticket.tickets_remaining'));

        $order->refresh();
        $this->assertNotNull($order->checked_in_at);
        $this->assertSame($this->checker->id, (int) $order->checked_in_by);
    }

    public function test_duplicate_scan_of_same_ticket_is_refused(): void
    {
        [, , $tickets] = $this->ticketedOrder(2);

        $this->scan((string) $tickets[0]->token_encrypted)->assertOk()->assertJson(['success' => true]);
        $this->scan((string) $tickets[0]->token_encrypted)
            ->assertOk()
            ->assertJson(['success' => false, 'already_admitted' => true, 'reason_code' => 'already_admitted']);
        // The sibling ticket is untouched and still admissible.
        $this->assertNull($tickets[1]->fresh()->checked_in_at);
    }

    public function test_order_level_credential_admits_all_outstanding_tickets(): void
    {
        [$order, $rawOrderToken, $tickets] = $this->ticketedOrder(3);

        // One individual ticket admitted first, then the group credential finishes the rest.
        $this->scan((string) $tickets[0]->token_encrypted)->assertOk()->assertJson(['success' => true]);

        $this->scan($rawOrderToken)->assertOk()->assertJson(['success' => true]);

        $this->assertSame(3, Ticket::withoutGlobalScopes()->where('order_id', $order->id)->whereNotNull('checked_in_at')->count());
        $this->assertNotNull($order->fresh()->checked_in_at);
    }

    public function test_unpaid_order_tickets_are_refused(): void
    {
        $rawOrderToken = Order::generateSecureTicketToken();
        $order = Order::allTenants()->create([
            'organizer_id' => $this->event->organizer_id,
            'event_id' => $this->event->id,
            'ticket_code' => 'UNPAID',
            'order_number' => 'ORD-UNPAID',
            'customer_name' => 'Guest',
            'customer_phone' => '+1 876 555 0101',
            'method' => 'bank',
            'subtotal' => 2000,
            'total_amount' => 2000,
            'amount_paid' => 0,
            'currency' => 'JMD',
            'status' => 'awaiting_payment',
            'secure_ticket_token' => $rawOrderToken,
        ]);
        $line = new OrderItem([
            'order_id' => $order->id, 'ticket_tier_id' => 'ga', 'name' => 'GA', 'category' => 'Tickets',
            'pricing_type' => 'fixed', 'base_price' => '20.00', 'final_item_price' => '20.00',
            'unit_price_minor' => 2000, 'currency' => 'JMD', 'quantity' => 1, 'line_type' => OrderItem::TICKET,
        ]);
        $line->id = (string) Str::uuid();
        $line->save();
        app(TicketIssuanceService::class)->issueForOrder($order);
        $ticket = Ticket::withoutGlobalScopes()->where('order_id', $order->id)->firstOrFail();

        $this->scan((string) $ticket->token_encrypted)
            ->assertOk()
            ->assertJson(['success' => false, 'reason_code' => 'payment_pending']);
        $this->assertNull($ticket->fresh()->checked_in_at);
    }

    public function test_offline_hash_verification_admits_single_ticket(): void
    {
        [, , $tickets] = $this->ticketedOrder(2);
        $hash = Order::hashTicketToken((string) $tickets[0]->token_encrypted);

        $result = app(TicketVerificationService::class)->verifyTicketByHash($hash, $this->event, $this->checker);

        $this->assertTrue($result['success']);
        $this->assertSame('ticket', $result['ticket']['admission_scope'] ?? null);
        $this->assertNotNull($tickets[0]->fresh()->checked_in_at);
        $this->assertNull($tickets[1]->fresh()->checked_in_at);
        $this->assertNull(Ticket::withoutGlobalScopes()->where('order_id', $tickets[0]->order_id)->first()->order->fresh()->checked_in_at);
    }

    public function test_group_credential_admits_part_of_a_party_and_keeps_the_rest_valid(): void
    {
        [$order, $rawOrderToken, $tickets] = $this->ticketedOrder(5, 'GRP');

        $this->actingAs($this->checker)->postJson("/worker/events/{$this->event->id}/scan", [
            'ticket_code' => $rawOrderToken, 'admit_quantity' => 2,
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('ticket.admitted_now', 2)
            ->assertJsonPath('ticket.tickets_remaining', 3);

        $this->assertSame(2, Ticket::withoutGlobalScopes()->where('order_id', $order->id)->whereNotNull('checked_in_at')->count());
        $this->assertNull($order->fresh()->checked_in_at, 'The order stays open while tickets remain.');

        // A remaining guest still gets in on their own ticket QR...
        $this->scan((string) $tickets[4]->token_encrypted)->assertOk()->assertJsonPath('success', true);

        // ...and the group QR admits whoever is left, then completes the order.
        $this->scan($rawOrderToken)->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('ticket.admitted_now', 2)
            ->assertJsonPath('ticket.tickets_remaining', 0);
        $this->assertNotNull($order->fresh()->checked_in_at);

        $this->scan($rawOrderToken)->assertJsonPath('success', false)->assertJsonPath('already_admitted', true);
    }

    public function test_timed_entry_slot_is_enforced_at_the_gate(): void
    {
        $this->event->forceFill(['ticket_tiers' => [[
            'id' => 'ga', 'name' => 'GA 8pm entry', 'priceUSD' => 20,
            'entryStartIso' => now()->addHours(2)->toIso8601String(),
            'entryEndIso' => now()->addHours(3)->toIso8601String(),
        ]]])->save();
        [, $rawOrderToken, $tickets] = $this->ticketedOrder(2, 'SLOT');

        $this->assertSame('time_window', $tickets[0]->restrictions[0]['type'] ?? null);
        $this->scan((string) $tickets[0]->token_encrypted)
            ->assertJsonPath('success', false)
            ->assertJsonPath('reason_code', 'entry_window');
        $this->scan($rawOrderToken)->assertJsonPath('success', false);
        $this->assertNull($tickets[0]->fresh()->checked_in_at);

        $this->travel(150)->minutes();
        $this->scan((string) $tickets[0]->token_encrypted)->assertJsonPath('success', true);
    }

    public function test_an_entry_condition_the_gate_cannot_check_refuses_entry_on_every_scan_path(): void
    {
        // Order-level condition: neither a ticket QR nor the group QR gets in.
        [$order, $rawOrderToken, $tickets] = $this->ticketedOrder(2, 'AGE');
        $order->addTicketRestriction('age_restriction', 18);
        $order->save();

        $this->scan((string) $tickets[0]->token_encrypted)
            ->assertJsonPath('success', false)
            ->assertJsonPath('reason_code', 'entry_window')
            ->assertJsonPath('rejection_reason', TicketRestrictionEvaluator::UNSUPPORTED_REASON);
        $this->scan($rawOrderToken)->assertJsonPath('success', false);

        // Ticket-level condition stored without a value, checked offline by hash.
        [, , $limited] = $this->ticketedOrder(1, 'USE');
        $limited[0]->forceFill(['restrictions' => [['type' => 'max_uses']]])->save();
        $result = app(TicketVerificationService::class)
            ->verifyTicketByHash(Order::hashTicketToken((string) $limited[0]->token_encrypted), $this->event, $this->checker);

        $this->assertFalse($result['success']);
        $this->assertSame(0, Ticket::withoutGlobalScopes()->whereIn('id', [$tickets[0]->id, $tickets[1]->id, $limited[0]->id])->whereNotNull('checked_in_at')->count());
    }

    public function test_worker_service_unit_scan_matches_online_path(): void
    {
        [, , $tickets] = $this->ticketedOrder(2);

        $result = EventWorkerService::scanAndValidateTicketUnit($this->checker, $tickets[0], (string) $this->event->id);

        $this->assertTrue($result['success']);
        $this->assertSame('ticket', $result['ticket']['admission_scope'] ?? null);
        $this->assertNotNull($tickets[0]->fresh()->checked_in_at);
    }

    private function user(string $email): User
    {
        return User::create(['name' => 'Test Person', 'email' => $email, 'password' => bcrypt('password'), 'status' => 'active']);
    }

    public function test_buyers_download_pdf_tickets_with_one_code_per_ticket_and_a_pdf_invoice(): void
    {
        $owner = $this->user('pdf-owner@example.test');
        [$order, , $tickets] = $this->ticketedOrder(3, 'PDF1', $owner->id);

        $passes = $this->actingAs($owner)->get(route('tickets.print-passes', ['order' => $order, 'format' => 'pdf']))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertDownload('tickets-PDF1.pdf');
        $this->assertStringStartsWith('%PDF-', $passes->getContent());

        $invoice = $this->actingAs($owner)->get(route('tickets.invoice', ['order' => $order, 'format' => 'pdf']))
            ->assertOk()
            ->assertDownload('INV-PDF1.pdf');
        $this->assertStringStartsWith('%PDF-', $invoice->getContent());

        // Each page carries that ticket's own credential, never the whole-order code.
        $html = view('checkout.pdf-passes', [
            'order' => $order->fresh()->load('tickets.orderItem', 'tickets.venueSeat'), 'event' => $this->event,
            'tickets' => OrderDocuments::printableTickets($order->fresh()->load('tickets.orderItem', 'tickets.venueSeat'), false, $owner->id),
        ])->render();
        foreach ($tickets as $ticket) {
            $this->assertStringContainsString(OrderDocuments::qrDataUri((string) $ticket->token_encrypted, 220), $html);
        }
        $this->assertStringNotContainsString(OrderDocuments::qrDataUri((string) $order->secure_ticket_token, 220), $html);
        // Printed passes carry the same event theme as the digital pass.
        $this->assertSame($tickets->count(), substr_count($html, 'data-theme="'.TicketTheme::for($this->event)->key.'"'));

        $stranger = $this->user('pdf-stranger@example.test');
        $this->actingAs($stranger)->get(route('tickets.print-passes', ['order' => $order, 'format' => 'pdf']))->assertNotFound();
        $this->actingAs($stranger)->get(route('tickets.invoice', ['order' => $order, 'format' => 'pdf']))->assertNotFound();
    }

    public function test_guests_get_pdfs_by_link_and_refunded_orders_get_no_printable_passes(): void
    {
        [$order] = $this->ticketedOrder(1, 'PDF2');
        $order->forceFill(['is_guest_order' => true])->save();
        $token = app(GuestOrderService::class)->issueAccessToken($order);

        $this->get(route('guest.orders.print-passes', ['order' => $order->id, 'token' => $token, 'format' => 'pdf']))
            ->assertOk()->assertDownload('tickets-PDF2.pdf');
        $this->get(route('guest.orders.invoice', ['order' => $order->id, 'token' => $token, 'format' => 'pdf']))
            ->assertOk()->assertDownload('INV-PDF2.pdf');
        $this->get(route('guest.orders.invoice', ['order' => $order->id, 'token' => 'gtok_wrong', 'format' => 'pdf']))
            ->assertNotFound();

        $order->forceFill(['status' => 'refunded'])->save();
        $this->get(route('guest.orders.print-passes', ['order' => $order->id, 'token' => $token, 'format' => 'pdf']))
            ->assertOk()
            ->assertHeader('Content-Type', 'text/html; charset=UTF-8')
            ->assertSee('Passes are not active for printing');
        $this->get(route('guest.orders.invoice', ['order' => $order->id, 'token' => $token, 'format' => 'pdf']))
            ->assertOk()->assertDownload('INV-PDF2.pdf');
    }

    private function acceptToken(string $link): string
    {
        return basename($link);
    }

    public function test_individual_ticket_transfer_rotates_only_that_ticket(): void
    {
        $owner = $this->user('owner@example.test');
        [$order, , $tickets] = $this->ticketedOrder(2, 'TRF1', $owner->id);
        $recipient = $this->user('recipient@example.test');
        $oldToken = (string) $tickets[0]->token_encrypted;
        $siblingToken = (string) $tickets[1]->token_encrypted;

        $result = app(TicketTransferService::class)
            ->start($owner, $order, 'recipient@example.test', null, $tickets[0]->id);
        app(TicketTransferService::class)
            ->accept($recipient, $this->acceptToken($result['link']));

        $moved = $tickets[0]->fresh();
        $this->assertNotSame($oldToken, (string) $moved->token_encrypted);
        $this->assertSame($recipient->id, (int) $moved->holder_user_id);
        $this->assertSame('recipient@example.test', $moved->holder_email);
        $this->assertNull($tickets[1]->fresh()->holder_user_id);
        $this->assertSame($siblingToken, (string) $tickets[1]->fresh()->token_encrypted);
        $this->assertSame($owner->id, (int) $order->fresh()->user_id);

        // The sender's screenshot of the old QR is dead; the recipient's new one admits.
        $this->scan($oldToken)->assertJson(['success' => false]);
        $scan = EventWorkerService::scanAndValidateTicketUnit($this->checker, $moved, (string) $this->event->id);
        $this->assertTrue($scan['success']);
    }

    public function test_whole_order_transfer_rotates_order_and_ticket_tokens(): void
    {
        $owner = $this->user('owner2@example.test');
        [$order, $rawOrderToken, $tickets] = $this->ticketedOrder(2, 'TRF2', $owner->id);
        $recipient = $this->user('recipient2@example.test');
        $oldTicketTokens = $tickets->map(fn ($t) => (string) $t->token_encrypted)->all();

        $result = app(TicketTransferService::class)
            ->start($owner, $order, 'recipient2@example.test');
        app(TicketTransferService::class)
            ->accept($recipient, $this->acceptToken($result['link']));

        $order->refresh();
        $this->assertSame($recipient->id, (int) $order->user_id);
        foreach ($tickets->map->fresh() as $i => $t) {
            $this->assertNotSame($oldTicketTokens[$i], (string) $t->token_encrypted);
            $this->assertSame($recipient->id, (int) $t->holder_user_id);
        }
        $this->assertNull($order->checked_in_at);
    }

    public function test_group_credential_skips_ticket_transferred_to_someone_else(): void
    {
        $owner = $this->user('owner3@example.test');
        [$order, $rawOrderToken, $tickets] = $this->ticketedOrder(2, 'TRF3', $owner->id);
        $recipient = $this->user('recipient3@example.test');

        $result = app(TicketTransferService::class)
            ->start($owner, $order, 'recipient3@example.test', null, $tickets[0]->id);
        app(TicketTransferService::class)
            ->accept($recipient, $this->acceptToken($result['link']));

        // The order-level QR admits only the ticket still held by the buyer.
        $this->scan($rawOrderToken)->assertOk()->assertJson(['success' => true]);

        $this->assertNotNull($tickets[1]->fresh()->checked_in_at);
        $this->assertNull($tickets[0]->fresh()->checked_in_at);
        $this->assertNotNull($order->fresh()->checked_in_at);
    }
}
