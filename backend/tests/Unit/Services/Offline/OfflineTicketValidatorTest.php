<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Offline;

use App\Services\Offline\OfflineTicketValidator;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * How a scanner with no connection decides on a ticket from its signed manifest entry, and its local warnings.
 */
class OfflineTicketValidatorTest extends TestCase
{
    private function evaluate(array $entry): array
    {
        return (new OfflineTicketValidator)->evaluateEntry($entry, new DateTimeImmutable('2026-06-01 20:00:00'));
    }

    public function test_eligible_unused_ticket_is_admitted(): void
    {
        $this->assertSame(['result' => 'admit', 'reason' => null], $this->evaluate(['eligible' => true]));
    }

    public function test_revoked_ticket_is_rejected_even_if_otherwise_eligible(): void
    {
        $this->assertSame(
            ['result' => 'reject', 'reason' => 'Ticket has been revoked.'],
            $this->evaluate(['eligible' => true, 'revoked' => true, 'admitted' => true]),
        );
    }

    public function test_ticket_not_in_an_admittable_state_is_rejected(): void
    {
        $this->assertSame(
            ['result' => 'reject', 'reason' => 'Ticket is not in an admittable state.'],
            $this->evaluate(['eligible' => false]),
        );
    }

    public function test_already_admitted_ticket_is_reported_as_a_duplicate_with_its_time(): void
    {
        $this->assertSame(
            ['result' => 'duplicate', 'reason' => 'Ticket was already admitted at 19:42.'],
            $this->evaluate(['eligible' => true, 'admitted' => true, 'admitted_at' => '19:42']),
        );
        $this->assertSame(
            ['result' => 'duplicate', 'reason' => 'Ticket was already admitted.'],
            $this->evaluate(['eligible' => true, 'admitted' => true]),
        );
    }

    public function test_no_capacity_warning_without_an_expected_attendance(): void
    {
        $validator = new OfflineTicketValidator;

        $this->assertNull($validator->capacityWarning(null, 500, 10));
        $this->assertNull($validator->capacityWarning(0, 500, 10));
    }

    public function test_capacity_warning_only_once_admissions_exceed_expected_attendance(): void
    {
        $validator = new OfflineTicketValidator;

        $this->assertNull($validator->capacityWarning(100, 90, 10));
        $this->assertSame(
            'Offline admissions (11 local + 90 confirmed) exceed expected attendance (100). Escalate to a supervisor.',
            $validator->capacityWarning(100, 90, 11),
        );
    }

    public function test_sync_retries_back_off_exponentially_up_to_five_minutes(): void
    {
        $validator = new OfflineTicketValidator;

        $this->assertSame(
            [5, 5, 10, 20, 160, 300, 300],
            array_map(fn (int $attempt) => $validator->nextRetryDelaySeconds($attempt), [-1, 0, 1, 2, 5, 6, 50]),
        );
    }
}
