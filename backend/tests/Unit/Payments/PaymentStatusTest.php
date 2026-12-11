<?php

declare(strict_types=1);

namespace Tests\Unit\Payments;

use App\Payments\PaymentStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Payment states decide whether a ticket can be admitted and what a refund leaves behind, so the settled set, the
 * processor's allowed moves and the post-refund state are checked here directly.
 */
class PaymentStatusTest extends TestCase
{
    /** @return array<string, array{string, bool}> */
    public static function settlementCases(): array
    {
        return [
            'paid' => ['paid', true],
            'legacy confirmed' => ['confirmed', true],
            'paid then partly refunded' => ['partially_refunded', true],
            'partly paid' => ['partially_paid', false],
            'processing' => ['processing', false],
            'transfer submitted' => ['payment_submitted', false],
            'awaiting payment' => ['awaiting_payment', false],
            'fully refunded' => ['refunded', false],
        ];
    }

    #[DataProvider('settlementCases')]
    public function test_only_fully_paid_states_count_as_settled(string $status, bool $settled): void
    {
        $this->assertSame($settled, PaymentStatus::isSettled($status));
    }

    public function test_a_missing_status_is_not_settled(): void
    {
        $this->assertFalse(PaymentStatus::isSettled(null));
    }

    /** @return array<string, array{string, string, bool}> */
    public static function processorMoves(): array
    {
        return [
            'awaiting to paid' => ['awaiting_payment', 'paid', true],
            'awaiting to processing' => ['awaiting_payment', 'processing', true],
            'processing to failed' => ['processing', 'failed', true],
            'failed to retry' => ['failed', 'awaiting_payment', true],
            'paid stays paid' => ['paid', 'paid', true],
            'paid cannot fail afterwards' => ['paid', 'failed', false],
            'paid cannot reopen' => ['paid', 'awaiting_payment', false],
            'processor cannot part-pay' => ['awaiting_payment', 'partially_paid', false],
            'processor cannot refund' => ['paid', 'refunded', false],
            'manual states are not the processor\'s' => ['payment_submitted', 'paid', false],
            'unknown state' => ['on_hold', 'paid', false],
        ];
    }

    #[DataProvider('processorMoves')]
    public function test_processor_may_only_make_its_own_confirmed_moves(string $from, string $to, bool $allowed): void
    {
        $this->assertSame($allowed, PaymentStatus::canProcessorMove($from, $to));
    }

    public function test_refunding_everything_received_marks_the_order_refunded(): void
    {
        $this->assertSame('refunded', PaymentStatus::afterRefund('paid', 5000, 5000));
    }

    public function test_refunding_more_than_received_still_marks_the_order_refunded(): void
    {
        $this->assertSame('refunded', PaymentStatus::afterRefund('paid', 5000, 6000));
    }

    public function test_partial_refund_of_a_paid_order_marks_it_partially_refunded(): void
    {
        $this->assertSame('partially_refunded', PaymentStatus::afterRefund('paid', 5000, 1000));
    }

    public function test_partial_refund_of_a_partly_paid_order_keeps_it_unsettled(): void
    {
        $status = PaymentStatus::afterRefund('partially_paid', 3000, 1000);

        $this->assertSame('partially_paid', $status);
        $this->assertFalse(PaymentStatus::isSettled($status));
    }

    public function test_label_falls_back_to_title_case_for_an_unknown_status(): void
    {
        $this->assertSame('Awaiting verification', PaymentStatus::label('under_verification'));
        $this->assertSame('On Hold', PaymentStatus::label('on_hold'));
    }
}
