<?php

declare(strict_types=1);

namespace Tests\Tickets;

use App\Support\TicketRestrictionEvaluator;
use Tests\TestCase;

/**
 * Entry restrictions fail closed: a restriction the gate cannot evaluate refuses admission instead of waving the
 * guest through. Only time_window is evaluated today.
 */
class TicketRestrictionEvaluatorTest extends TestCase
{
    public function test_an_open_entry_window_admits_and_a_future_one_refuses(): void
    {
        $open = ['type' => 'time_window', 'value' => ['start' => now()->subHour()->toIso8601String(), 'end' => now()->addHour()->toIso8601String()]];
        $future = ['type' => 'time_window', 'value' => ['start' => now()->addHour()->toIso8601String()]];

        $this->assertNull(TicketRestrictionEvaluator::failureReason($open));
        $this->assertStringContainsString('not valid for admission yet', (string) TicketRestrictionEvaluator::failureReason($future));
    }

    public function test_a_restriction_the_gate_cannot_evaluate_refuses_entry(): void
    {
        foreach ([['type' => 'max_uses', 'value' => 1], ['type' => 'age_restriction', 'value' => 18], ['type' => 'vip_only']] as $restriction) {
            $this->assertSame(TicketRestrictionEvaluator::UNSUPPORTED_REASON, TicketRestrictionEvaluator::failureReason($restriction), $restriction['type']);
        }
    }

    public function test_the_first_failing_restriction_in_a_list_is_reported_and_entries_without_a_type_are_ignored(): void
    {
        $restrictions = [
            'not a restriction',
            ['value' => 'no type'],
            ['type' => 'time_window', 'value' => ['end' => now()->addHour()->toIso8601String()]],
            ['type' => 'age_restriction'],
        ];

        $this->assertSame(TicketRestrictionEvaluator::UNSUPPORTED_REASON, TicketRestrictionEvaluator::firstFailure($restrictions));
        $this->assertNull(TicketRestrictionEvaluator::firstFailure(array_slice($restrictions, 0, 3)));
        $this->assertNull(TicketRestrictionEvaluator::firstFailure(null));
    }
}
