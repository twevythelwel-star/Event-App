<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\TicketRestrictionEvaluator;
use Tests\TestCase;

/**
 * Per-ticket entry conditions. They fail closed: a condition the gate cannot evaluate refuses admission.
 */
class TicketRestrictionEvaluatorTest extends TestCase
{
    private function window(?string $start, ?string $end): array
    {
        return ['type' => 'time_window', 'value' => array_filter(['start' => $start, 'end' => $end])];
    }

    public function test_ticket_inside_its_entry_window_passes(): void
    {
        $this->travelTo('2026-06-01 19:00:00');

        $this->assertNull(TicketRestrictionEvaluator::failureReason($this->window('2026-06-01 18:00:00', '2026-06-01 23:00:00')));
    }

    public function test_ticket_before_its_entry_window_is_refused_with_the_opening_time(): void
    {
        $this->travelTo('2026-06-01 17:00:00');

        $reason = TicketRestrictionEvaluator::failureReason($this->window('2026-06-01 18:00:00', null));

        $this->assertStringContainsString('not valid for admission yet', (string) $reason);
        $this->assertStringContainsString('opens Mon 1 Jun 2026, 6:00 PM.', (string) $reason);
    }

    public function test_ticket_after_its_entry_window_is_refused_with_the_closing_time(): void
    {
        $this->travelTo('2026-06-02 00:30:00');

        $reason = TicketRestrictionEvaluator::failureReason($this->window(null, '2026-06-01 23:00:00'));

        $this->assertStringContainsString('admission window has closed (it ended Mon 1 Jun 2026, 11:00 PM).', (string) $reason);
    }

    public function test_unparseable_window_bounds_do_not_block_admission(): void
    {
        $this->travelTo('2026-06-01 19:00:00');

        $this->assertNull(TicketRestrictionEvaluator::failureReason($this->window('not a date', null)));
    }

    public function test_condition_the_gate_cannot_check_refuses_admission(): void
    {
        $this->assertSame(
            TicketRestrictionEvaluator::UNSUPPORTED_REASON,
            TicketRestrictionEvaluator::failureReason(['type' => 'age_restriction', 'value' => 21]),
        );
    }

    public function test_stored_list_reports_its_first_failing_condition(): void
    {
        $this->travelTo('2026-06-01 19:00:00');

        $reason = TicketRestrictionEvaluator::firstFailure([
            'not a restriction',
            ['value' => 'no type'],
            $this->window('2026-06-01 18:00:00', null),
            ['type' => 'max_uses', 'value' => 1],
            $this->window(null, '2026-06-01 10:00:00'),
        ]);

        $this->assertSame(TicketRestrictionEvaluator::UNSUPPORTED_REASON, $reason);
    }

    public function test_ticket_without_restrictions_passes(): void
    {
        $this->assertNull(TicketRestrictionEvaluator::firstFailure(null));
        $this->assertNull(TicketRestrictionEvaluator::firstFailure([]));
    }
}
