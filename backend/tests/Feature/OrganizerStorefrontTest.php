<?php

namespace Tests\Feature;

use App\Enums\AccountType;
use App\Models\Event;
use App\Models\EventReview;
use App\Models\Organizer;
use App\Models\OrganizerFollow;
use App\Models\OrganizerUser;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrganizerStorefrontTest extends TestCase
{
    use RefreshDatabase;

    private function organizer(array $attributes = []): Organizer
    {
        return Organizer::create(array_merge([
            'name' => 'Test Promoter', 'slug' => 'test-promoter', 'status' => 'active',
        ], $attributes));
    }

    private function event(Organizer $organizer, array $attributes = []): Event
    {
        return Event::allTenants()->create(array_merge([
            'organizer_id' => $organizer->id,
            'slug' => 'storefront-event-'.fake()->unique()->numberBetween(1000, 9999),
            'title' => 'Storefront Event',
            'date_str' => 'Saturday, December 5, 2026',
            'time_str' => '6:00 PM',
            'venue_name' => 'Hall',
            'venue_address' => 'Kingston',
            'organizer_name' => $organizer->name,
            'organizer_phone' => '+18765550000',
            'advance_order_deadline' => now()->addWeek(),
            'status' => 'published',
            'visibility' => 'public',
        ], $attributes));
    }

    public function test_storefront_lists_published_public_events(): void
    {
        $organizer = $this->organizer();
        $this->event($organizer);
        $this->event($organizer, ['status' => 'draft']);
        $this->event($organizer, ['visibility' => 'private']);

        $this->get('/organizers/test-promoter')
            ->assertOk()
            ->assertSee('Test Promoter')
            ->assertSee('Storefront Event')
            ->assertSee('Follow');
    }

    public function test_unknown_or_inactive_organizer_is_not_found(): void
    {
        $this->get('/organizers/does-not-exist')->assertNotFound();
        $this->organizer(['slug' => 'suspended-org', 'status' => 'suspended']);
        $this->get('/organizers/suspended-org')->assertNotFound();
    }

    public function test_storefront_shows_profile_followers_social_links_and_reviews(): void
    {
        $organizer = $this->organizer([
            'bio' => 'We throw the best parties in Kingston.',
            'social_links' => ['instagram' => 'instagram.com/testpromoter', 'website' => 'https://testpromoter.example'],
        ]);
        $follower = User::create(['name' => 'Fan', 'email' => 'fan@example.test', 'password' => bcrypt('x'), 'status' => 'active']);
        $reviewer = User::create(['name' => 'Reviewer', 'email' => 'rev@example.test', 'password' => bcrypt('x'), 'status' => 'active']);
        OrganizerFollow::create(['user_id' => $follower->id, 'organizer_id' => $organizer->id]);
        $event = $this->event($organizer);
        EventReview::create([
            'event_id' => $event->id, 'user_id' => $reviewer->id,
            'rating' => 5, 'title' => 'Amazing night', 'body' => 'Best event all year.', 'is_visible' => true,
        ]);

        $this->get('/organizers/test-promoter')
            ->assertOk()
            ->assertSee('We throw the best parties in Kingston.')
            ->assertSee('1 follower')
            ->assertSee('★ 5.0')
            ->assertSee('Best event all year.')
            ->assertSee('https://instagram.com/testpromoter')
            ->assertSee('https://testpromoter.example');
    }

    public function test_storefront_only_lists_upcoming_events(): void
    {
        $organizer = $this->organizer();
        $this->event($organizer, ['title' => 'Past Event', 'event_date_iso' => now()->subWeek()->toDateString()]);
        $this->event($organizer, ['title' => 'Future Event', 'event_date_iso' => now()->addWeek()->toDateString()]);

        $this->get('/organizers/test-promoter')
            ->assertOk()
            ->assertSee('Future Event')
            ->assertDontSee('Past Event');
    }

    public function test_host_settings_save_storefront_profile(): void
    {
        $organizer = $this->organizer();
        $host = User::create(['name' => 'Host', 'email' => 'host@example.test', 'password' => bcrypt('x'), 'status' => 'active']);
        UserRole::create(['user_id' => $host->id, 'role' => AccountType::EVENT_HOST->value, 'is_active' => true, 'assigned_at' => now()]);
        OrganizerUser::create(['organizer_id' => $organizer->id, 'user_id' => $host->id, 'role' => 'event_owner', 'is_active' => true]);

        $this->actingAs($host)->post('/settings/host', [
            'organizer_bio' => 'Family-run sound system rentals.',
            'organizer_instagram' => 'instagram.com/promoter',
        ])->assertRedirect()->assertSessionHas('status');

        $organizer->refresh();
        $this->assertSame('Family-run sound system rentals.', $organizer->bio);
        $this->assertSame(['instagram' => 'https://instagram.com/promoter'], $organizer->social_links);

        $this->get('/organizers/test-promoter')->assertSee('Family-run sound system rentals.');
    }
}
