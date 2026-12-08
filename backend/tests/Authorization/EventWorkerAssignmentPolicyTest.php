<?php

declare(strict_types=1);

namespace Tests\Authorization;

use App\Models\AdminPermission;
use App\Models\Event;
use App\Models\EventWorkerAssignment;
use App\Models\Organizer;
use App\Models\OrganizerUser;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/**
 * Hosts and administrators are judged by EventPolicy::manageStaff on the assignment's event; the worker it names may
 * see it and answer it while it is pending. Regression: host checks once compared against a users.organizer_id column
 * that does not exist (always refused), and any delegated administrator was allowed regardless of scope.
 */
class EventWorkerAssignmentPolicyTest extends TestCase
{
    use RefreshDatabase;

    private Organizer $organizer;

    private Event $event;

    private User $worker;

    private EventWorkerAssignment $assignment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organizer = Organizer::create(['name' => 'Harbour Fry Club', 'slug' => 'harbour-fry-club']);
        $this->event = $this->eventFor($this->organizer, 'harbour-fry');
        $this->worker = $this->user('worker@example.test', null);
        $this->assignment = EventWorkerAssignment::create([
            'organizer_id' => $this->organizer->id,
            'event_id' => $this->event->id,
            'user_id' => $this->worker->id,
            'worker_role' => 'ticket_checker',
            'status' => 'pending_acceptance',
        ]);
    }

    private function eventFor(Organizer $organizer, string $slug): Event
    {
        return Event::create([
            'organizer_id' => $organizer->id,
            'slug' => $slug,
            'title' => $slug,
            'date_str' => 'Sunday',
            'time_str' => '12:00 PM',
            'venue_name' => 'Pier',
            'venue_address' => 'Kingston',
            'organizer_name' => $organizer->name,
            'organizer_phone' => '+18765550000',
            'advance_order_deadline' => now()->addWeek(),
            'status' => 'published',
        ]);
    }

    private function user(string $email, ?string $role): User
    {
        $user = User::create(['name' => $email, 'email' => $email, 'password' => bcrypt('password'), 'status' => 'active']);
        if ($role !== null) {
            UserRole::create(['user_id' => $user->id, 'role' => $role, 'is_active' => true, 'assigned_at' => now()]);
        }

        return $user;
    }

    private function hostOf(Organizer $organizer): User
    {
        $host = $this->user(uniqid('host').'@example.test', 'event_host');
        OrganizerUser::create(['organizer_id' => $organizer->id, 'user_id' => $host->id, 'role' => 'event_owner', 'is_active' => true]);

        return $host;
    }

    /** @param list<string> $organizers */
    private function delegatedAdmin(bool $canManageEvents, array $organizers): User
    {
        $admin = $this->user(uniqid('admin').'@example.test', 'admin');
        AdminPermission::create([
            'user_id' => $admin->id,
            'scope' => 'assigned_events',
            'can_manage_events' => $canManageEvents,
            'can_moderate_content' => false,
            'can_support_orders' => false,
            'can_view_payments' => false,
            'can_view_reports' => false,
            'can_access_audit_logs' => false,
            'assigned_organizer_ids' => $organizers,
        ]);

        return $admin->fresh();
    }

    private function assertManages(User $user, bool $expected, string $who): void
    {
        $gate = Gate::forUser($user);
        $this->assertSame($expected, $gate->allows('view', $this->assignment), "{$who}: view");
        $this->assertSame($expected, $gate->allows('create', [EventWorkerAssignment::class, $this->event]), "{$who}: create");
        $this->assertSame($expected, $gate->allows('update', $this->assignment), "{$who}: update");
        $this->assertSame($expected, $gate->allows('revoke', $this->assignment), "{$who}: revoke");
        $this->assertSame($expected, $gate->allows('manageForEvent', [EventWorkerAssignment::class, $this->event->id]), "{$who}: manageForEvent");
    }

    public function test_host_of_the_events_organizer_manages_its_assignments(): void
    {
        $this->assertManages($this->hostOf($this->organizer), true, 'own host');
    }

    public function test_host_of_another_organizer_is_refused(): void
    {
        $this->assertManages($this->hostOf(Organizer::create(['name' => 'Other', 'slug' => 'other'])), false, 'other host');
    }

    public function test_delegated_administrator_needs_event_management_and_the_organizer_in_scope(): void
    {
        $other = Organizer::create(['name' => 'Other', 'slug' => 'other']);

        $this->assertManages($this->delegatedAdmin(true, [$this->organizer->id]), true, 'scoped admin');
        $this->assertManages($this->delegatedAdmin(true, [$other->id]), false, 'admin scoped elsewhere');
        $this->assertManages($this->delegatedAdmin(false, [$this->organizer->id]), false, 'admin without event management');
    }

    public function test_system_administrator_manages_and_alone_may_delete(): void
    {
        $root = $this->user('root@example.test', 'system_admin');

        $this->assertManages($root, true, 'system admin');
        $this->assertTrue(Gate::forUser($root)->allows('delete', $this->assignment));
        $this->assertFalse(Gate::forUser($this->hostOf($this->organizer))->allows('delete', $this->assignment));
    }

    public function test_assigned_worker_sees_and_answers_a_pending_assignment_but_cannot_revoke_it(): void
    {
        $gate = Gate::forUser($this->worker);

        $this->assertTrue($gate->allows('view', $this->assignment));
        $this->assertTrue($gate->allows('update', $this->assignment));
        $this->assertFalse($gate->allows('revoke', $this->assignment));

        $this->assignment->update(['status' => 'active']);
        $this->assertFalse($gate->allows('update', $this->assignment->fresh()));
    }

    public function test_attendee_with_no_link_to_the_event_is_refused(): void
    {
        $this->assertManages($this->user('attendee@example.test', 'attendee'), false, 'attendee');
    }

    public function test_assignment_without_an_event_is_refused_to_hosts(): void
    {
        $this->assignment->update(['event_id' => null]);

        $this->assertFalse(Gate::forUser($this->hostOf($this->organizer))->allows('revoke', $this->assignment->fresh()));
    }
}
