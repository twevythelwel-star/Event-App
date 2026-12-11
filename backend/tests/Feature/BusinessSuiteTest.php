<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Organizer;
use App\Models\User;
use App\Models\UserRole;
use Database\Seeders\DemoAccountsSeeder;
use Database\Seeders\FishFryEventsSeeder;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Business Suite: entitlement flag, portfolio hub and self-serve enable.
 */
class BusinessSuiteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([FishFryEventsSeeder::class, DemoAccountsSeeder::class]);
    }

    private function user(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }

    private function hostOrganizerId(): string
    {
        return Event::allTenants()->firstOrFail()->organizer_id;
    }

    public function test_business_suite_page_shows_upgrade_panel_when_disabled(): void
    {
        $this->actingAs($this->user('host@islandevents.example'))
            ->get('/host/business')
            ->assertOk()
            ->assertSeeText('Unlock Business Suite')
            ->assertSeeText('Business Analytics');
    }

    public function test_organizer_cannot_grant_their_own_premium_entitlement(): void
    {
        $host = $this->user('host@islandevents.example');
        $orgId = $this->hostOrganizerId();
        $this->assertFalse((bool) Organizer::whereKey($orgId)->value('business_suite_enabled'));

        $this->actingAs($host)->post('/host/business/enable', ['organizer_id' => $orgId])->assertNotFound();
        $this->assertFalse((bool) Organizer::whereKey($orgId)->value('business_suite_enabled'));

        $this->actingAs($host)->get('/host/business')
            ->assertOk()
            ->assertSeeText('Unlock Business Suite')
            ->assertSeeText('Subscription checkout is not available yet');
    }

    public function test_business_suite_entitlement_is_not_mass_assignable(): void
    {
        // Outside production Eloquent refuses unfillable attributes outright; in production they are dropped.
        try {
            Organizer::create([
                'name' => 'Unentitled Organizer', 'slug' => 'unentitled-organizer', 'status' => 'active',
                'default_currency' => 'USD', 'business_location' => 'US',
                'business_suite_enabled' => true, 'business_suite_since' => now(),
            ]);
            $this->fail('The business suite entitlement must not be mass assignable.');
        } catch (MassAssignmentException $e) {
            $this->assertStringContainsString('business_suite_enabled', $e->getMessage());
        }
        $this->assertFalse(Organizer::where('slug', 'unentitled-organizer')->exists());
        $this->assertSame(0, Organizer::where('business_suite_enabled', true)->count());
    }

    public function test_only_a_two_factor_system_admin_can_grant_and_revoke_the_entitlement(): void
    {
        $host = $this->user('host@islandevents.example');
        $organizerId = $this->hostOrganizerId();
        $admin = User::create([
            'name' => 'Platform Owner', 'email' => 'platform-owner@example.test', 'password' => bcrypt('password'),
            'status' => 'active', 'is_system_admin' => true,
        ]);
        UserRole::create(['user_id' => $admin->id, 'role' => 'system_admin', 'is_active' => true, 'assigned_at' => now()]);
        $admin = $this->enrollTwoFactor($admin);
        $delegatedAdmin = $this->enrollTwoFactor($this->user('admin@islandevents.example'));

        $this->actingAs($host)->post('/admin/console/organizers/'.$organizerId.'/business-suite', ['enabled' => '1', 'reason' => 'Active paid subscription'])->assertForbidden();
        $this->actingAs($delegatedAdmin)->get('/admin/console/business-suite')->assertForbidden();
        $this->actingAs($admin)->get('/admin/console/business-suite')->assertOk()->assertSeeText('does not charge or verify a subscription');
        $this->actingAs($admin)->post('/admin/console/organizers/'.$organizerId.'/business-suite', ['enabled' => '1'])->assertSessionHasErrors(['reason']);
        $this->assertFalse((bool) Organizer::whereKey($organizerId)->value('business_suite_enabled'));
        $this->actingAs($admin)->from('/admin/console/events')->post('/admin/console/organizers/'.$organizerId.'/business-suite', [
            'enabled' => '1', 'reason' => 'Active paid subscription',
        ])->assertRedirect('/admin/console/events');

        $this->assertTrue((bool) Organizer::whereKey($organizerId)->value('business_suite_enabled'));
        $this->assertNotNull(Organizer::whereKey($organizerId)->value('business_suite_since'));
        $this->assertDatabaseHas('security_audit_logs', ['action' => 'business_suite_entitlement_granted', 'target_id' => $organizerId]);

        $this->actingAs($admin)->from('/admin/console/events')->post('/admin/console/organizers/'.$organizerId.'/business-suite', [
            'enabled' => '0', 'reason' => 'Subscription ended',
        ])->assertRedirect('/admin/console/events');
        $this->assertFalse((bool) Organizer::whereKey($organizerId)->value('business_suite_enabled'));
        $this->assertDatabaseHas('security_audit_logs', ['action' => 'business_suite_entitlement_revoked', 'target_id' => $organizerId]);
    }

    public function test_attendee_cannot_enable_or_view_suite_stats(): void
    {
        $attendee = $this->user('attendee@islandevents.example');
        $foreignOrg = Organizer::create([
            'name' => 'Foreign Org 2', 'slug' => 'foreign-org-2-'.uniqid(),
            'status' => 'active', 'default_currency' => 'USD', 'business_location' => 'US',
        ]);

        $this->actingAs($attendee)->get('/host/business')->assertOk(); // page loads but shows upgrade/empty panel
        $this->actingAs($attendee)->post('/host/business/enable', ['organizer_id' => $foreignOrg->id])->assertNotFound();
    }
}
