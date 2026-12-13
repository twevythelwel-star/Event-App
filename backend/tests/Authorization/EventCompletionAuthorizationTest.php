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
 * Who may mark an event completed by hand (EventPolicy::complete, decision 0012): whoever may edit it. That is an
 * active owner or platform-admin member of its organizer, a system administrator, or a delegated administrator with
 * event management for an organizer in scope. Payment verifiers, event staff, other organizers' hosts and attendees
 * may not; on the host screens they get "not found", on the admin console "forbidden".
 */
class EventCompletionAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private Organizer $organizer;

    private Organizer $otherOrganizer;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->organizer = Organizer::create(['name' => 'Harbour Fry Club', 'slug' => 'harbour-fry-club']);
        $this->otherOrganizer = Organizer::create(['name' => 'Bayfront Org', 'slug' => 'bayfront']);
        // Started an hour ago with no end time: live, so only authorization decides.
        $this->event = Event::factory()->published()->create([
            'organizer_id' => $this->organizer->id, 'starts_at' => now()->subHour(), 'ends_at' => null, 'event_date_iso' => now()->toDateString(),
        ]);
    }

    private function user(?string $role, array $attributes = []): User
    {
        $user = User::create($attributes + ['name' => 'Someone', 'email' => uniqid('user').'@example.test', 'password' => bcrypt('password'), 'status' => 'active']);
        if ($role !== null) {
            UserRole::create(['user_id' => $user->id, 'role' => $role, 'is_active' => true, 'assigned_at' => now()]);
        }

        return $user;
    }

    private function member(Organizer $organizer, string $membershipRole): User
    {
        $user = $this->user('event_host');
        OrganizerUser::create(['organizer_id' => $organizer->id, 'user_id' => $user->id, 'role' => $membershipRole, 'is_active' => true]);

        return $user;
    }

    /** @param list<string> $organizers */
    private function delegatedAdmin(bool $canManageEvents, array $organizers): User
    {
        $admin = $this->user('admin');
        AdminPermission::create([
            'user_id' => $admin->id, 'scope' => 'assigned_events',
            'can_manage_events' => $canManageEvents, 'can_moderate_content' => true, 'can_support_orders' => true,
            'can_view_payments' => true, 'can_view_reports' => true, 'can_access_audit_logs' => true,
            'assigned_organizer_ids' => $organizers,
        ]);

        return $this->enrollTwoFactor($admin->fresh());
    }

    private function staff(): User
    {
        $worker = $this->user(null);
        EventWorkerAssignment::create([
            'organizer_id' => $this->organizer->id, 'event_id' => $this->event->id, 'user_id' => $worker->id,
            'worker_role' => 'event_supervisor', 'status' => 'active', 'is_active' => true,
            'starts_at' => now()->subHour(), 'expires_at' => now()->addHours(6),
        ]);

        return $worker;
    }

    private function systemAdmin(): User
    {
        return $this->enrollTwoFactor($this->user('system_admin', ['is_system_admin' => true]));
    }

    public function test_the_policy_allows_exactly_those_who_may_edit_the_event(): void
    {
        $accounts = [
            'owner member' => [$this->member($this->organizer, 'event_owner'), true],
            'platform admin member' => [$this->member($this->organizer, 'platform_admin'), true],
            'system administrator' => [$this->systemAdmin(), true],
            'delegated admin managing events in scope' => [$this->delegatedAdmin(true, [$this->organizer->id]), true],
            'delegated admin without event management' => [$this->delegatedAdmin(false, [$this->organizer->id]), false],
            'delegated admin out of scope' => [$this->delegatedAdmin(true, [$this->otherOrganizer->id]), false],
            'payment verifier member' => [$this->member($this->organizer, 'payment_verifier'), false],
            'event supervisor staff' => [$this->staff(), false],
            'another organizer\'s owner' => [$this->member($this->otherOrganizer, 'event_owner'), false],
            'attendee' => [$this->user('attendee'), false],
        ];

        foreach ($accounts as $who => [$user, $allowed]) {
            $this->assertSame($allowed, Gate::forUser($user)->allows('complete', $this->event), $who);
        }
    }

    public function test_hosts_who_do_not_manage_the_event_get_not_found_and_it_stays_open(): void
    {
        foreach ([$this->member($this->otherOrganizer, 'event_owner'), $this->member($this->organizer, 'payment_verifier'), $this->user('attendee')] as $user) {
            $this->actingAs($user)->post(route('events.complete', $this->event->id))->assertNotFound();
        }

        $this->assertNull($this->event->fresh()->completed_at);
    }

    public function test_a_system_administrator_completes_through_the_host_screens(): void
    {
        $this->actingAs($this->systemAdmin())->post(route('events.complete', $this->event->id))->assertSessionHas('status');

        $this->assertNotNull($this->event->fresh()->completed_at);
    }

    public function test_a_delegated_administrator_completes_only_with_event_management_in_scope(): void
    {
        $form = ['reason' => 'Host reported the event ended early', 'confirm' => '1'];

        foreach ([$this->delegatedAdmin(false, [$this->organizer->id]), $this->delegatedAdmin(true, [$this->otherOrganizer->id])] as $refused) {
            $this->actingAs($refused)->post(route('admin.console.events.complete', $this->event->id), $form)->assertForbidden();
        }
        $this->assertNull($this->event->fresh()->completed_at);

        $admin = $this->delegatedAdmin(true, [$this->organizer->id]);
        $this->actingAs($admin)->get(route('admin.console.events.show', $this->event->id))->assertOk()->assertSee('Mark completed');
        $this->actingAs($admin)->post(route('admin.console.events.complete', $this->event->id), ['confirm' => '1'])->assertSessionHasErrors('reason');
        $this->actingAs($admin)->post(route('admin.console.events.complete', $this->event->id), $form)->assertSessionHas('success');

        $this->assertNotNull($this->event->fresh()->completed_at);
        $this->assertDatabaseHas('security_audit_logs', ['action' => 'event_completed', 'target_id' => $this->event->id, 'user_id' => $admin->id]);
    }
}
