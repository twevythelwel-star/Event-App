<?php

declare(strict_types=1);

namespace Tests\Unit\Models;

use App\Enums\EventWorkerRole;
use App\Models\EventWorkerAssignment;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Whether a staff assignment is live right now, which gates every permission it carries (unsaved model, no database).
 */
class EventWorkerAssignmentTest extends TestCase
{
    private function assignment(array $attributes = []): EventWorkerAssignment
    {
        return (new EventWorkerAssignment)->forceFill($attributes + [
            'worker_role' => EventWorkerRole::TICKET_CHECKER,
            'status' => 'accepted',
            'is_active' => true,
            'starts_at' => Carbon::parse('2026-06-01 09:00:00'),
            'expires_at' => Carbon::parse('2026-06-01 23:00:00'),
        ]);
    }

    public function test_accepted_assignment_within_its_hours_can_use_its_role(): void
    {
        $this->travelTo('2026-06-01 12:00:00');

        $this->assertTrue($this->assignment()->isCurrentlyActive());
        $this->assertTrue($this->assignment()->canPerform('scan_qr_tickets'));
    }

    public function test_assignment_outside_its_hours_can_do_nothing(): void
    {
        $this->travelTo('2026-06-01 08:59:59');
        $this->assertFalse($this->assignment()->canPerform('scan_qr_tickets'));

        $this->travelTo('2026-06-01 23:00:01');
        $this->assertFalse($this->assignment()->canPerform('scan_qr_tickets'));
    }

    public function test_switched_off_assignment_can_do_nothing(): void
    {
        $this->travelTo('2026-06-01 12:00:00');

        $this->assertFalse($this->assignment(['is_active' => false])->canPerform('scan_qr_tickets'));
        $this->assertFalse($this->assignment(['revoked_at' => Carbon::parse('2026-06-01 10:00:00')])->canPerform('scan_qr_tickets'));
    }

    public function test_assignment_not_yet_accepted_or_since_ended_can_do_nothing(): void
    {
        $this->travelTo('2026-06-01 12:00:00');

        foreach (['pending_acceptance', 'pending_invite', 'declined', 'revoked', 'expired', 'suspended'] as $status) {
            $this->assertFalse($this->assignment(['status' => $status])->isCurrentlyActive(), $status);
        }
    }

    public function test_assignment_without_hours_is_live_until_switched_off(): void
    {
        $this->travelTo('2030-01-01 00:00:00');

        $this->assertTrue($this->assignment(['starts_at' => null, 'expires_at' => null])->isCurrentlyActive());
    }
}
