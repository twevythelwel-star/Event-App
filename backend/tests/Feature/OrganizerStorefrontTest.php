<?php

namespace Tests\Feature;

use App\Enums\AccountType;
use App\Enums\HostVerificationStatus;
use App\Models\Event;
use App\Models\EventReview;
use App\Models\HostIdentityVerification;
use App\Models\Organizer;
use App\Models\OrganizerFollow;
use App\Models\OrganizerUser;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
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

    public function test_storefront_separates_upcoming_and_past_events_even_with_a_long_history(): void
    {
        $organizer = $this->organizer();
        for ($week = 2; $week <= 50; $week++) {
            $this->event($organizer, ['title' => "Archive Night {$week}", 'event_date_iso' => now()->subWeeks($week)->toDateString()]);
        }
        $this->event($organizer, ['title' => 'Last Week Party', 'event_date_iso' => now()->subWeek()->toDateString()]);
        $this->event($organizer, ['title' => 'Future Event', 'event_date_iso' => now()->addWeek()->toDateString()]);

        $html = $this->get('/organizers/test-promoter')
            ->assertOk()
            ->assertSee('Upcoming events')
            ->assertSee('Future Event')
            ->assertSee('Past events')
            ->assertSee('Last Week Party')
            ->assertDontSee('Archive Night 50')
            ->getContent();

        // The past event is listed below the upcoming grid, newest first, not as a bookable card.
        $this->assertLessThan(strpos($html, 'Last Week Party'), strpos($html, 'Future Event'));
        $this->assertLessThan(strpos($html, 'Archive Night 2<'), strpos($html, 'Last Week Party'));
    }

    public function test_verified_badge_requires_an_owner_with_an_approved_unexpired_id(): void
    {
        $organizer = $this->organizer();
        $owner = User::create(['name' => 'Owner', 'email' => 'owner@example.test', 'password' => bcrypt('x'), 'status' => 'active']);
        OrganizerUser::create(['organizer_id' => $organizer->id, 'user_id' => $owner->id, 'role' => 'event_owner', 'is_active' => true]);
        $verification = HostIdentityVerification::forceCreate([
            'user_id' => $owner->id, 'status' => HostVerificationStatus::PENDING_REVIEW->value,
            'document_expires_at' => now()->addYear()->toDateString(),
        ]);

        $this->get('/organizers/test-promoter')->assertOk()->assertDontSee('Verified organizer');

        $verification->forceFill(['status' => HostVerificationStatus::APPROVED->value])->save();
        $this->get('/organizers/test-promoter')->assertOk()->assertSee('✓ Verified organizer');

        $verification->forceFill(['document_expires_at' => now()->subDay()->toDateString()])->save();
        $this->get('/organizers/test-promoter')->assertOk()->assertDontSee('Verified organizer');
    }

    public function test_reviews_show_a_rating_breakdown_beyond_the_first_three(): void
    {
        $organizer = $this->organizer();
        $event = $this->event($organizer);
        foreach ([5, 5, 4, 3, 1] as $index => $rating) {
            $reviewer = User::create(['name' => "Reviewer {$index}", 'email' => "rev{$index}@example.test", 'password' => bcrypt('x'), 'status' => 'active']);
            EventReview::create([
                'event_id' => $event->id, 'user_id' => $reviewer->id, 'rating' => $rating,
                'body' => "Review body {$index}", 'is_visible' => true,
            ]);
        }
        $hiddenReviewer = User::create(['name' => 'Hidden', 'email' => 'hidden@example.test', 'password' => bcrypt('x'), 'status' => 'active']);
        EventReview::create(['event_id' => $event->id, 'user_id' => $hiddenReviewer->id, 'rating' => 1, 'body' => 'Moderated away', 'is_visible' => false]);

        $this->get('/organizers/test-promoter')
            ->assertOk()
            ->assertSee('Reviews &amp; ratings', false)
            ->assertSee('3.6')
            ->assertSee('2 reviews with 5 stars')
            ->assertSee('1 review with 1 star')
            ->assertSee('Review body 0')
            ->assertSee('Review body 4')
            ->assertDontSee('Moderated away');
    }

    public function test_followers_see_unfollow_and_everyone_gets_calendar_subscription_links(): void
    {
        $organizer = $this->organizer();
        $fan = User::create(['name' => 'Fan', 'email' => 'fan@example.test', 'password' => bcrypt('x'), 'status' => 'active']);
        $feed = route('calendar.organizer.feed', $organizer->id);
        $webcal = preg_replace('#^https?://#', 'webcal://', $feed);

        $this->get('/organizers/test-promoter')
            ->assertOk()
            ->assertSee($webcal)
            ->assertSee('https://calendar.google.com/calendar/r?cid='.urlencode($webcal))
            ->assertSee($feed);

        $this->actingAs($fan)->post(route('organizers.follow.toggle', $organizer->id))->assertRedirect();
        $this->actingAs($fan)->get('/organizers/test-promoter')->assertSee('Following ✓ · Unfollow')->assertSee('aria-pressed="true"', false);

        $this->actingAs($fan)->post(route('organizers.follow.toggle', $organizer->id))->assertRedirect();
        $this->assertFalse(OrganizerFollow::where('user_id', $fan->id)->where('organizer_id', $organizer->id)->exists());
    }

    public function test_host_sets_storefront_branding_and_logo(): void
    {
        Storage::fake('public');
        $organizer = $this->organizer(['branding' => ['contact_phone' => '+18765551234']]);
        $host = User::create(['name' => 'Host', 'email' => 'host@example.test', 'password' => bcrypt('x'), 'status' => 'active']);
        UserRole::create(['user_id' => $host->id, 'role' => AccountType::EVENT_HOST->value, 'is_active' => true, 'assigned_at' => now()]);
        OrganizerUser::create(['organizer_id' => $organizer->id, 'user_id' => $host->id, 'role' => 'event_owner', 'is_active' => true]);

        $this->actingAs($host)->post('/settings/host', ['organizer_accent' => 'red; background:url(x)'])
            ->assertSessionHasErrors('organizer_accent');

        $this->actingAs($host)->post('/settings/host', [
            'organizer_tagline' => 'Sound system culture since 2009',
            'organizer_accent' => '#7C3AED',
        ])->assertRedirect()->assertSessionHas('status');

        $this->actingAs($host)->post(route('settings.host.logo.upload'), [
            'logo' => UploadedFile::fake()->image('logo.png', 900, 900),
        ])->assertRedirect()->assertSessionHas('status');

        $organizer->refresh();
        $this->assertSame('+18765551234', $organizer->branding['contact_phone']);
        $this->assertSame('#7c3aed', $organizer->branding['accent']);
        $logoPath = 'organizer-logos/'.$organizer->id.'/'.basename($organizer->branding['logo_url']);
        Storage::disk('public')->assertExists($logoPath);
        $this->assertSame([512, 512], array_slice(getimagesizefromstring(Storage::disk('public')->get($logoPath)), 0, 2));

        $this->get('/organizers/test-promoter')
            ->assertOk()
            ->assertSee('Sound system culture since 2009')
            ->assertSee('data-brand-accent="#7c3aed"', false)
            ->assertSee($organizer->branding['logo_url']);

        $this->actingAs($host)->delete(route('settings.host.logo.remove'))->assertRedirect();
        Storage::disk('public')->assertMissing($logoPath);
        $this->assertArrayNotHasKey('logo_url', $organizer->fresh()->branding);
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
