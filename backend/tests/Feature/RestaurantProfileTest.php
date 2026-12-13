<?php

namespace Tests\Feature;

use App\Models\Organizer;
use App\Models\RestaurantMenuItem;
use App\Models\RestaurantPhoto;
use App\Models\RestaurantProfile;
use App\Models\RestaurantPromotion;
use App\Models\User;
use Database\Seeders\DemoAccountsSeeder;
use Database\Seeders\FishFryEventsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class RestaurantProfileTest extends TestCase
{
    use RefreshDatabase;

    private Organizer $organizer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([FishFryEventsSeeder::class, DemoAccountsSeeder::class]);
        $this->organizer = Organizer::findOrFail('org-kingston-youth');
        $this->organizer->forceFill(['business_type' => 'established_restaurant'])->save();
    }

    private function user(string $who): User
    {
        return User::where('email', "{$who}@islandevents.example")->firstOrFail();
    }

    private function host(): User
    {
        return $this->user('host');
    }

    public function test_host_manages_profile_menu_promotions_and_photos(): void
    {
        $organizer = $this->organizer;

        $this->actingAs($this->host())->get(route('host.restaurant', $organizer->id))->assertOk();

        $this->actingAs($this->host())->post(route('host.restaurant.profile', $organizer->id), [
            'tagline' => 'Jerk everything, done right',
            'story' => 'Three generations of Sunday cooks.',
            'cuisine_focus' => 'Jamaican',
            'year_established' => 1998,
            'hours' => [
                'fri' => ['open' => '11:00', 'close' => '22:00'],
                'sat' => ['open' => '11:00', 'close' => '22:00'],
                'sun' => ['closed' => '1'],
            ],
            'street_address' => '12 Harbour St',
            'city' => 'Kingston',
            'region' => 'Kingston',
            'show_address' => '1',
            'ordering_modes' => ['pickup', 'delivery'],
            'pickup_instructions' => 'Side door, ask for the fry station',
            'is_published' => '1',
        ])->assertRedirect();

        $profile = RestaurantProfile::where('organizer_id', $organizer->id)->firstOrFail();
        $this->assertSame('Jerk everything, done right', $profile->tagline);
        $this->assertSame(['pickup', 'delivery'], $profile->orderingModes());
        $this->assertTrue($profile->show_address);
        $this->assertSame(['open' => '11:00', 'close' => '22:00'], $profile->hoursFor('fri'));
        $this->assertNull($profile->hoursFor('mon'));
        $this->assertSame(['closed' => true], $profile->hours['sun']);

        $this->actingAs($this->host())->post(route('host.restaurant.menu.store', $organizer->id), [
            'name' => 'Jerk chicken', 'price' => '14.50', 'category' => 'Mains',
            'portion_size' => '1 lb', 'dietary_tags' => ['spicy'],
        ])->assertRedirect();
        $item = RestaurantMenuItem::where('organizer_id', $organizer->id)->firstOrFail();
        $this->assertSame(1450, $item->price_minor);
        $this->assertSame(['spicy'], $item->dietary_tags);

        $this->actingAs($this->host())->post(route('host.restaurant.promotions.store', $organizer->id), [
            'title' => 'Friday fish fry', 'promo_label' => 'Special', 'starts_on' => now()->subDay()->toDateString(),
        ])->assertRedirect();
        $this->assertTrue(RestaurantPromotion::where('organizer_id', $organizer->id)->firstOrFail()->isCurrent());

        $this->actingAs($this->host())->post(route('host.restaurant.photos.store', $organizer->id), [
            'photo' => UploadedFile::fake()->image('dish.jpg', 1200, 800), 'caption' => 'The fry', 'kind' => 'dish',
        ])->assertRedirect();
        $photo = RestaurantPhoto::where('organizer_id', $organizer->id)->firstOrFail();
        $this->assertTrue($photo->hasFile());
        $this->assertNotEmpty($photo->variants);
    }

    public function test_public_page_shows_restaurant_sections_and_respects_address_privacy(): void
    {
        $organizer = $this->organizer;
        $slug = $organizer->slug;

        // Before a profile exists the page is the plain organizer storefront.
        $this->get(route('organizers.show', $slug))->assertOk()->assertDontSee('Our story');

        RestaurantProfile::create([
            'organizer_id' => $organizer->id, 'story' => 'Family recipes since 1998.', 'cuisine_focus' => 'Jamaican',
            'city' => 'Kingston', 'region' => 'St Andrew', 'street_address' => '12 Harbour St',
            'show_address' => false, 'ordering_modes' => ['pickup'], 'is_published' => true,
        ]);
        RestaurantMenuItem::create([
            'organizer_id' => $organizer->id, 'name' => 'Ackee & saltfish', 'price_minor' => 1800,
            'currency' => 'JMD', 'category' => 'Mains', 'is_active' => true,
        ]);
        RestaurantPromotion::create([
            'organizer_id' => $organizer->id, 'title' => 'Lunch combo', 'promo_label' => 'Deal', 'is_active' => true,
        ]);

        $this->get(route('organizers.show', $slug))
            ->assertOk()
            ->assertSee('Our story')
            ->assertSee('Family recipes since 1998.')
            ->assertSee('Ackee')
            ->assertSee('Lunch combo')
            ->assertSee('Kingston')
            ->assertDontSee('12 Harbour St');

        // Opting in publishes the street address.
        $organizer->restaurantProfile->update(['show_address' => true]);
        $this->get(route('organizers.show', $slug))->assertSee('12 Harbour St');

        // Unpublishing hides every restaurant section again.
        $organizer->restaurantProfile->update(['is_published' => false]);
        $this->get(route('organizers.show', $slug))->assertDontSee('Our story')->assertDontSee('Ackee');
    }

    public function test_home_based_business_never_shows_street_address_by_default(): void
    {
        $this->organizer->forceFill(['business_type' => 'home_based_food'])->save();
        RestaurantProfile::create([
            'organizer_id' => $this->organizer->id, 'city' => 'Spanish Town', 'region' => 'St Catherine',
            'street_address' => '9 Rose Lane', 'show_address' => false, 'is_published' => true,
        ]);

        $this->get(route('organizers.show', $this->organizer->slug))
            ->assertOk()
            ->assertSee('Spanish Town')
            ->assertSee('home-based', false)
            ->assertDontSee('9 Rose Lane');
    }

    public function test_only_managing_hosts_of_food_businesses_reach_restaurant_tools(): void
    {
        $organizer = $this->organizer;

        // A non-host account never reaches the page (account-type middleware redirects them).
        $this->actingAs($this->user('attendee'))->get(route('host.restaurant', $organizer->id))->assertRedirect();

        // An organizer without a declared food business type has no restaurant profile.
        $organizer->forceFill(['business_type' => null])->save();
        $this->actingAs($this->host())->get(route('host.restaurant', $organizer->id))->assertNotFound();
    }
}
