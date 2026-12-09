<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\EventWorkerRole;
use App\Models\EventWorkerAssignment;
use App\Models\User;
use App\Services\EventManagementService;
use App\Services\EventWorkerService;
use App\Services\StaffClaimCodeService;
use Database\Seeders\DemoAccountsSeeder;
use Database\Seeders\FishFryEventsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A staff claim code is spent only when the assignment it was used for is actually made.
 */
class StaffClaimCodeAssignmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_failed_assignment_leaves_the_claim_code_usable(): void
    {
        $this->seed([FishFryEventsSeeder::class, DemoAccountsSeeder::class]);
        $host = User::where('email', 'host@islandevents.example')->firstOrFail();
        $event = app(EventManagementService::class)->eventsQuery($host)->firstOrFail();
        $worker = User::factory()->create(['status' => 'active']);
        $code = StaffClaimCodeService::generateCode($worker);
        $statusBefore = $code['claim_code']->fresh()->status;

        EventWorkerAssignment::creating(function (): void {
            throw new \RuntimeException('The assignment could not be saved.');
        });

        try {
            EventWorkerService::createAssignmentFromClaimCode($host, $event, $code['plain_code'], EventWorkerRole::TICKET_CHECKER,
                now()->addDay()->format('Y-m-d 14:00:00'), now()->addDay()->format('Y-m-d 23:00:00'));
            $this->fail('The assignment should not have been created.');
        } catch (\RuntimeException $e) {
            $this->assertSame('The assignment could not be saved.', $e->getMessage());
        }

        $this->assertSame($statusBefore, $code['claim_code']->fresh()->status);
        $this->assertSame(0, EventWorkerAssignment::where('user_id', $worker->id)->count());
    }
}
