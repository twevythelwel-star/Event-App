<?php

declare(strict_types=1);

namespace Tests\Unit\Models;

use App\Models\Order;
use App\Models\OrderItem;
use App\Support\TicketTokenCipher;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Ticket eligibility and credential storage on an unsaved order (no database): whether the ticket may be admitted,
 * how many people it admits, and that a raw admission token is only ever kept as its hash.
 */
class OrderTest extends TestCase
{
    protected function tearDown(): void
    {
        TicketTokenCipher::forgetAll();

        parent::tearDown();
    }

    private function order(array $attributes): Order
    {
        return (new Order)->forceFill($attributes);
    }

    public function test_paid_order_with_a_live_credential_is_admissible(): void
    {
        $this->assertTrue($this->order(['status' => 'paid'])->isSettledForAdmission());
        $this->assertTrue($this->order(['status' => 'partially_refunded'])->isSettledForAdmission());
    }

    public function test_unsettled_order_is_not_admissible(): void
    {
        $this->assertFalse($this->order(['status' => 'partially_paid'])->isSettledForAdmission());
        $this->assertFalse($this->order(['status' => 'payment_submitted'])->isSettledForAdmission());
    }

    public function test_revoked_credential_is_not_admissible_even_when_paid(): void
    {
        $order = $this->order(['status' => 'paid', 'token_revoked_at' => Carbon::parse('2026-06-01 12:00:00')]);

        $this->assertTrue($order->isTicketRevoked());
        $this->assertFalse($order->isSettledForAdmission());
    }

    public function test_terminal_order_status_revokes_the_ticket(): void
    {
        foreach (['refunded', 'rejected', 'cancelled', 'expired'] as $status) {
            $this->assertTrue($this->order(['status' => $status])->isTicketRevoked(), $status);
        }
        $this->assertFalse($this->order(['status' => 'paid'])->isTicketRevoked());
    }

    public function test_admission_pass_covers_every_ticket_line_and_ignores_food(): void
    {
        $order = $this->order(['status' => 'paid']);
        $order->setRelation('items', new Collection([
            (new OrderItem)->forceFill(['line_type' => OrderItem::TICKET, 'name' => 'General', 'quantity' => 2]),
            (new OrderItem)->forceFill(['line_type' => OrderItem::TICKET, 'name' => 'VIP', 'quantity' => 1]),
            (new OrderItem)->forceFill(['line_type' => OrderItem::ITEM, 'category' => 'mains', 'name' => 'Jerk chicken', 'quantity' => 3]),
        ]));

        $this->assertSame(['ticket_quantity' => 3, 'ticket_summary' => '2 × General, 1 × VIP'], $order->ticketAdmissionSummary());
    }

    public function test_order_without_ticket_lines_admits_one_person(): void
    {
        $order = $this->order(['status' => 'paid']);
        $order->setRelation('items', new Collection);

        $this->assertSame(['ticket_quantity' => 1, 'ticket_summary' => '1 × Event Admission'], $order->ticketAdmissionSummary());
    }

    public function test_assigned_raw_token_is_stored_only_as_its_hash(): void
    {
        $token = 'tok_'.str_repeat('d', 64);
        $hash = hash('sha256', $token);
        $order = $this->order(['status' => 'paid']);

        $order->secure_ticket_token = $token;

        $stored = $order->getAttributes();
        $this->assertSame('sha256:'.$hash, $stored['secure_ticket_token']);
        $this->assertSame($hash, $stored['secure_ticket_token_hash']);
        $this->assertStringNotContainsString($token, (string) $stored['encrypted_qr_payload']);
        $this->assertSame($token, TicketTokenCipher::decrypt($stored['encrypted_qr_payload'], $hash));
    }

    public function test_revoked_order_gets_no_lookup_hash_or_deliverable_token(): void
    {
        $order = $this->order(['status' => 'paid', 'token_revoked_at' => Carbon::parse('2026-06-01 12:00:00')]);

        $order->secure_ticket_token = 'tok_'.str_repeat('e', 64);

        $stored = $order->getAttributes();
        $this->assertArrayNotHasKey('secure_ticket_token_hash', $stored);
        $this->assertArrayNotHasKey('encrypted_qr_payload', $stored);
    }
}
