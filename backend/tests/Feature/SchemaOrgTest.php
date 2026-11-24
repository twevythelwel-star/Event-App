<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Event;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SchemaOrgTest extends TestCase
{
    use RefreshDatabase;

    public function test_event_page_has_schema_markup()
    {
        $this->withoutExceptionHandling();

        $event = Event::factory()->create([
            'status' => 'published',
            'visibility' => 'public',
            'title' => 'Test Event',
        ]);

        $response = $this->get(route('events.show', $event->id));
        $response->assertStatus(200);
        $response->assertSee('application/ld+json');
        // JSON-LD is emitted raw inside <script>; assertSee escapes by default, so match literally.
        $response->assertSee('"@context": "https:\/\/schema.org"', false);
        $response->assertSee('"@type": "Event"', false);
        $response->assertSee('"name": "Test Event"', false);
    }

    public function test_homepage_has_organization_schema()
    {
        $response = $this->get(route('home'));
        $response->assertStatus(200);
        $response->assertSee('application/ld+json');
        $response->assertSee('"@type": "Organization"', false);
    }

    public function test_schema_includes_event_required_fields()
    {
        $this->withoutExceptionHandling();

        $event = Event::factory()->create([
            'status' => 'published',
            'visibility' => 'public',
            'title' => 'Test Event',
            'venue_name' => 'Test Venue',
            'city' => 'New York',
            'state_code' => 'NY',
        ]);

        $response = $this->get(route('events.show', $event->id));
        $response->assertSee('"location"', false);
        $response->assertSee('"@type": "Place"', false);
        $response->assertSee('"name": "Test Venue"', false);
        $response->assertSee('"addressLocality": "New York"', false);
        $response->assertSee('"addressRegion": "NY"', false);
    }

    public function test_schema_includes_offer_if_tiers_exist()
    {
        $this->withoutExceptionHandling();

        $event = Event::factory()->create([
            'status' => 'published',
            'visibility' => 'public',
            'ticket_tiers' => [
                ['id' => 'ga', 'name' => 'General Admission', 'price_usd' => 25.00, 'availableStock' => 100],
            ],
        ]);

        $response = $this->get(route('events.show', $event->id));
        // Smoke test: the schema service must not error and offers should render for priced tiers.
        $response->assertStatus(200);
        $response->assertSee('"@type": "Offer"', false);
    }
}
