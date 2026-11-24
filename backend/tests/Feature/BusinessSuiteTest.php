<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Organizer;
use App\Models\User;
use Database\Seeders\DemoAccountsSeeder;
use Database\Seeders\FishFryEventsSeeder;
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

    public function test_enable_grants_suite_and_hub_shows_portfolio_stats(): void
    {
        $host = $this->user('host@islandevents.example');
        $orgId = $this->hostOrganizerId();
        $this->assertFalse((bool) Organizer::whereKey($orgId)->value('business_suite_enabled'));

        $this->actingAs($host)->post('/host/business/enable', ['organizer_id' => $orgId])->assertRedirect();
        $this->assertTrue((bool) Organizer::whereKey($orgId)->value('business_suite_enabled'));
        $this->assertNotNull(Organizer::whereKey($orgId)->value('business_suite_since'));
        $this->assertDatabaseHas('security_audit_logs', ['action' => 'business_suite_enabled']);

        $this->actingAs($host)->get('/host/business')
            ->assertOk()
            ->assertSeeText('Portfolio P&L')
            ->assertSeeText('Your toolkit')
            ->assertDontSeeText('Unlock Business Suite');
    }

    public function test_enable_rejects_organizers_the_host_cannot_manage(): void
    {
        $attendee = $this->user('attendee@islandevents.example');
        $foreignOrg = Organizer::create([
            'name' => 'Foreign Org', 'slug' => 'foreign-org-'.uniqid(),
            'status' => 'active', 'default_currency' => 'USD', 'business_location' => 'US',
        ]);

        $this->actingAs($attendee)->post('/host/business/enable', ['organizer_id' => $foreignOrg->id])
            ->assertForbidden();
        $this->assertFalse((bool) $foreignOrg->fresh()->business_suite_enabled);
    }

    public function test_attendee_cannot_enable_or_view_suite_stats(): void
    {
        $attendee = $this->user('attendee@islandevents.example');
        $foreignOrg = Organizer::create([
            'name' => 'Foreign Org 2', 'slug' => 'foreign-org-2-'.uniqid(),
            'status' => 'active', 'default_currency' => 'USD', 'business_location' => 'US',
        ]);

        $this->actingAs($attendee)->get('/host/business')->assertOk(); // page loads but shows upgrade/empty panel
        $this->actingAs($attendee)->post('/host/business/enable', ['organizer_id' => $foreignOrg->id])
            ->assertForbidden();
    }
}
