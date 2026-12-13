<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\EventComplianceEvidence;
use App\Models\ImageReport;
use App\Models\SecurityAuditLog;
use App\Models\User;
use App\Models\UserRole;
use Database\Seeders\DemoAccountsSeeder;
use Database\Seeders\FishFryEventsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The administrator event management & moderation section: lifecycle views (upcoming, past, cancelled,
 * removed), the review queues (reported, pending verification, requiring review), search, and the
 * remove/restore actions.
 */
class AdminEventManagementTest extends TestCase
{
    use RefreshDatabase;

    private const EVENT = 'evt-kingston-harbour-fry';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([FishFryEventsSeeder::class, DemoAccountsSeeder::class]);
        Event::allTenants()->whereKey(self::EVENT)->update(['status' => 'published', 'event_date_iso' => now()->addDays(10)->toDateString()]);
    }

    private function user(string $who): User
    {
        return User::where('email', "{$who}@islandevents.example")->firstOrFail();
    }

    private function admin(): User
    {
        $user = User::create(['name' => 'Root Admin', 'email' => 'root@islandevents.example', 'password' => bcrypt('password'), 'status' => 'active', 'is_system_admin' => true]);
        UserRole::create(['user_id' => $user->id, 'role' => 'system_admin', 'is_active' => true, 'assigned_at' => now()]);

        return $user;
    }

    private function event(): Event
    {
        return Event::allTenants()->withTrashed()->whereKey(self::EVENT)->firstOrFail();
    }

    public function test_the_management_views_slice_events_by_lifecycle_and_queue(): void
    {
        $admin = $this->admin();
        $index = route('admin.console.events.index');

        // All events lists everything; upcoming holds future non-cancelled events.
        $this->actingAs($admin)->get($index)->assertOk()->assertSee('All events')->assertSee('Upcoming')->assertSee('Reported');
        $this->actingAs($admin)->get($index.'?view=upcoming')->assertOk()->assertSee($this->event()->title);

        // A past event leaves the upcoming view and appears under Past.
        Event::allTenants()->whereKey(self::EVENT)->update(['event_date_iso' => now()->subDays(3)->toDateString()]);
        $this->actingAs($admin)->get($index.'?view=upcoming')->assertDontSee($this->event()->title);
        $this->actingAs($admin)->get($index.'?view=past')->assertSee($this->event()->title);

        // Cancelled events have their own view.
        Event::allTenants()->whereKey(self::EVENT)->update(['status' => 'cancelled', 'event_date_iso' => now()->addDays(5)->toDateString()]);
        $this->actingAs($admin)->get($index.'?view=cancelled')->assertSee($this->event()->title);
        $this->actingAs($admin)->get($index.'?view=upcoming')->assertDontSee($this->event()->title);
        Event::allTenants()->whereKey(self::EVENT)->update(['status' => 'published']);

        // Removed events only appear under Removed.
        $title = $this->event()->title;
        $this->event()->delete();
        $this->actingAs($admin)->get($index)->assertDontSee($title);
        $this->actingAs($admin)->get($index.'?view=removed')->assertSee($title);
        $this->event()->restore();

        // A pending image report puts the event under Reported and Requiring review.
        ImageReport::create(['reporter_id' => $this->user('attendee')->id, 'event_id' => self::EVENT, 'kind' => 'flyer', 'reason' => 'Inappropriate image', 'status' => 'pending_review']);
        $this->actingAs($admin)->get($index.'?view=reported')->assertSee($this->event()->title);
        $this->actingAs($admin)->get($index.'?view=review')->assertSee($this->event()->title);
        ImageReport::query()->delete();

        // Evidence waiting for verification lands under Pending verification.
        EventComplianceEvidence::create(['event_id' => self::EVENT, 'item_key' => 'food-permit', 'item_title' => 'Food permit', 'status' => 'pending_verification', 'submitted_by' => $this->user('host')->id, 'submitted_at' => now()]);
        $this->actingAs($admin)->get($index.'?view=pending_verification')->assertSee($this->event()->title);

        // Search still works inside a view.
        $this->actingAs($admin)->get($index.'?view=upcoming&q=fish')->assertSee($this->event()->title);
        $this->actingAs($admin)->get($index.'?view=upcoming&q=nothing-matches')
            ->assertDontSee(route('admin.console.events.show', self::EVENT), false);
    }

    public function test_an_administrator_can_remove_and_restore_an_event(): void
    {
        $admin = $this->admin();

        // Hosts cannot remove events through the admin action.
        $this->actingAs($this->user('host'))->post(route('admin.console.events.remove', self::EVENT), [
            'category' => 'policy_violation', 'reason' => 'Not mine to remove', 'confirm' => '1',
        ])->assertForbidden();

        // A removal needs a category and a written explanation; "Other" needs more justification.
        $this->actingAs($admin)->post(route('admin.console.events.remove', self::EVENT), ['reason' => 'Missing category', 'confirm' => '1'])
            ->assertSessionHasErrors('category');
        $this->actingAs($admin)->post(route('admin.console.events.remove', self::EVENT), [
            'category' => 'other', 'reason' => 'Does not fit the list', 'confirm' => '1',
        ])->assertSessionHasErrors('other_justification');
        $this->assertNull($this->event()->fresh()->deleted_at, 'Failed validation must not remove the event.');

        $this->actingAs($admin)->post(route('admin.console.events.remove', self::EVENT), [
            'category' => 'fraudulent_listing',
            'reason' => 'The listing advertises performers who never agreed to appear',
            'confirm' => '1',
        ])->assertRedirect(route('admin.console.events.index', ['view' => 'removed']));
        $this->assertSoftDeleted('events', ['id' => self::EVENT]);

        // The removal record: category, explanation, administrator, time, event and previous status.
        $removed = Event::allTenants()->withTrashed()->findOrFail(self::EVENT);
        $this->assertSame('fraudulent_listing', $removed->removal_category);
        $this->assertSame('published', $removed->status_before_removal);
        $this->assertSame((string) $admin->id, (string) $removed->removed_by);
        $this->assertNotNull($removed->removed_at);
        $this->assertSame('The listing advertises performers who never agreed to appear', $removed->removal_explanation);
        $this->assertDatabaseHas('security_audit_logs', ['action' => 'event_removed', 'target_id' => self::EVENT]);

        // The immutable audit entry carries the administrator, justification, time, previous and new status.
        $removalAudit = SecurityAuditLog::where('action', 'event_removed')->where('target_id', self::EVENT)->latest('created_at')->firstOrFail();
        $this->assertSame((string) $admin->id, (string) $removalAudit->user_id);
        $this->assertNotNull($removalAudit->created_at);
        $this->assertStringContainsString('Fraudulent or misleading listing', $removalAudit->details);
        $this->assertStringContainsString('Previous status: published', $removalAudit->details);
        $this->assertStringContainsString('New status: removed', $removalAudit->details);
        $this->assertStringContainsString('never agreed to appear', $removalAudit->details);

        // The public page is gone; the admin can still inspect it under Removed.
        auth()->logout();
        $this->get(route('events.show', self::EVENT))->assertNotFound();
        $this->actingAs($admin)->get(route('admin.console.events.show', self::EVENT))
            ->assertOk()->assertSee('This event was removed')->assertSee('Restore event');

        $this->actingAs($admin)->post(route('admin.console.events.restore', self::EVENT), ['reason' => 'Removal was a mistake; host complied', 'confirm' => '1'])
            ->assertRedirect(route('admin.console.events.show', self::EVENT));
        $restored = $this->event()->fresh();
        $this->assertNull($restored->deleted_at);
        $this->assertNull($restored->removal_category, 'The removal record is cleared on restore; the audit log keeps it.');
        $this->assertDatabaseHas('security_audit_logs', ['action' => 'event_restored', 'target_id' => self::EVENT]);

        // Restoration is itself an audited event: who, when, previous and new status.
        $restoreAudit = SecurityAuditLog::where('action', 'event_restored')->where('target_id', self::EVENT)->latest('created_at')->firstOrFail();
        $this->assertSame((string) $admin->id, (string) $restoreAudit->user_id);
        $this->assertStringContainsString('Previous status: removed', $restoreAudit->details);
        $this->assertStringContainsString('New status: published', $restoreAudit->details);
        auth()->logout();
        $this->get(route('events.show', self::EVENT))->assertOk();
    }

    public function test_removed_events_take_no_moderation_actions_until_restored(): void
    {
        $admin = $this->admin();
        $this->event()->delete();

        $this->actingAs($admin)->get(route('admin.console.events.show', self::EVENT))
            ->assertOk()->assertDontSee('Unpublish', false)->assertSee('Restore event');
    }
}
