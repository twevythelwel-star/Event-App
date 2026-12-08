<?php

declare(strict_types=1);

namespace Tests\Authorization;

use App\Models\AdminPermission;
use App\Models\Event;
use App\Models\MenuItem;
use App\Models\Organizer;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Administrators who are not members of an event's organizer manage its food menu on EventPolicy::update terms:
 * system administrators everywhere, delegated administrators only with event management for that organizer.
 * Regression: the fallback once read a users.role column that does not exist, so every administrator was refused.
 */
class MenuManagementAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private Organizer $organizer;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organizer = Organizer::create(['name' => 'Harbour Fry Club', 'slug' => 'harbour-fry-club']);
        $this->event = Event::create([
            'organizer_id' => $this->organizer->id,
            'slug' => 'harbour-fry',
            'title' => 'Harbour Fry',
            'date_str' => 'Sunday',
            'time_str' => '12:00 PM',
            'venue_name' => 'Pier',
            'venue_address' => 'Kingston',
            'organizer_name' => 'Harbour Fry Club',
            'organizer_phone' => '+18765550000',
            'advance_order_deadline' => now()->addWeek(),
            'status' => 'published',
        ]);
    }

    private function user(string $email, string $role): User
    {
        $user = User::create(['name' => $email, 'email' => $email, 'password' => bcrypt('password'), 'status' => 'active']);
        UserRole::create(['user_id' => $user->id, 'role' => $role, 'is_active' => true, 'assigned_at' => now()]);

        return $user;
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

    private function addMenuItem(User $user): TestResponse
    {
        return $this->actingAs($user)->postJson("/events/{$this->event->slug}/menu", [
            'name' => 'Escovitch Fish',
            'category' => 'Mains',
            'pricing_type' => 'fixed',
            'price_usd' => 15,
            'price_jmd' => 2200,
        ]);
    }

    public function test_system_administrator_adds_a_menu_item_to_an_organizer_they_do_not_belong_to(): void
    {
        $this->addMenuItem($this->user('root@example.test', 'system_admin'))->assertCreated();

        $this->assertSame(['Escovitch Fish'], MenuItem::withoutGlobalScopes()->where('event_id', $this->event->id)->pluck('name')->all());
    }

    public function test_delegated_administrator_with_event_management_for_the_organizer_adds_a_menu_item(): void
    {
        $this->addMenuItem($this->delegatedAdmin(true, [$this->organizer->id]))->assertCreated();

        $this->assertSame(1, MenuItem::withoutGlobalScopes()->where('event_id', $this->event->id)->count());
    }

    public function test_delegated_administrator_without_event_management_is_refused_with_403(): void
    {
        $this->addMenuItem($this->delegatedAdmin(false, [$this->organizer->id]))->assertForbidden();

        $this->assertSame(0, MenuItem::withoutGlobalScopes()->count());
    }

    public function test_delegated_administrator_scoped_to_another_organizer_gets_404(): void
    {
        $other = Organizer::create(['name' => 'Other Club', 'slug' => 'other-club']);

        $this->addMenuItem($this->delegatedAdmin(true, [$other->id]))->assertNotFound();

        $this->assertSame(0, MenuItem::withoutGlobalScopes()->count());
    }
}
