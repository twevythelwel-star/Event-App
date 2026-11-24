<?php

namespace Database\Factories;

use App\Models\Event;
use App\Models\Organizer;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Event>
 */
class EventFactory extends Factory
{
    protected $model = Event::class;

    /**
     * Define the model's default state: a draft event with every NOT NULL column filled.
     * Tests override status/visibility/dates as needed.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $startsAt = now()->addWeeks(2);

        return [
            'organizer_id' => Organizer::factory(),
            'slug' => fake()->unique()->slug(3).'-'.Str::lower(Str::random(6)),
            'title' => fake()->sentence(4),
            'tagline' => fake()->sentence(8),
            'date_str' => $startsAt->format('l, F j, Y'),
            'time_str' => '6:00 PM - 11:00 PM',
            'event_date_iso' => $startsAt->toDateString(),
            'timezone' => 'America/New_York',
            'currency' => 'USD',
            'status' => 'draft',
            'visibility' => 'public',
            'venue_name' => fake()->company().' Hall',
            'venue_address' => fake()->streetAddress().', Miami, FL 33101, United States',
            'city' => 'Miami',
            'state_code' => 'FL',
            'country_code' => 'US',
            'organizer_name' => fake()->company(),
            'organizer_phone' => '+1 305 555 0100',
            'advance_order_deadline' => $startsAt->copy()->subDay(),
            'is_ordering_open' => true,
        ];
    }

    /**
     * A published, publicly visible event.
     */
    public function published(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'published',
            'visibility' => 'public',
        ]);
    }
}
