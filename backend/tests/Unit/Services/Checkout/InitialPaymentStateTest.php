<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Checkout;

use App\Models\Event;
use App\Services\Checkout\InitialPaymentState;
use App\Services\OrderPlacementException;
use Tests\TestCase;

/**
 * The state a new order starts in. Manual transfer methods also check the host's stored payment policy; that path
 * is covered by tests/Payment/TransferReferenceEnforcementTest.
 */
class InitialPaymentStateTest extends TestCase
{
    private function decide(string $method, int $totalMinor, string $reference = '', string $sender = ''): array
    {
        return (new InitialPaymentState)->decide(new Event, $method, $totalMinor, 'USD', $reference, $sender);
    }

    public function test_zero_total_is_settled_at_once_as_free_whatever_method_was_chosen(): void
    {
        $this->assertSame(
            ['method' => 'free', 'is_free' => true, 'status' => 'paid', 'authorized_unpaid' => false],
            $this->decide('card', 0),
        );
    }

    public function test_paid_cart_asking_to_be_free_is_refused_with_the_amount_due(): void
    {
        $this->expectException(OrderPlacementException::class);
        $this->expectExceptionMessage('Your total is no longer free ($12.50).');

        $this->decide('free', 1250);
    }

    public function test_cash_order_waits_for_staff_to_record_the_payment(): void
    {
        $this->assertSame(
            ['method' => 'cash', 'is_free' => false, 'status' => 'awaiting_payment', 'authorized_unpaid' => true],
            $this->decide('cash', 2000),
        );
    }

    public function test_card_order_is_never_marked_paid_on_submission(): void
    {
        $this->assertSame(
            ['method' => 'card', 'is_free' => false, 'status' => 'awaiting_payment', 'authorized_unpaid' => false],
            $this->decide('card', 2000),
        );
    }
}
