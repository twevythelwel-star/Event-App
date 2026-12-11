<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Models\User;
use Database\Seeders\DemoAccountsSeeder;
use Database\Seeders\DemoOrdersSeeder;
use Database\Seeders\FishFryEventsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The AI Event Co-pilot: every endpoint answers for the event's own host,
 * 404s for anyone else, and degrades to deterministic heuristics when no AI
 * provider key is configured (the default in tests).
 */
class AICoPilotApiTest extends TestCase
{
    use RefreshDatabase;

    private const EVENT = 'evt-kingston-harbour-fry';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([FishFryEventsSeeder::class, DemoAccountsSeeder::class, DemoOrdersSeeder::class]);
        // Deterministic mode: no provider key unless a test opts in.
        config(['ai.provider' => 'null', 'ai.enabled' => true]);
    }

    private function user(string $who): User
    {
        return User::where('email', "{$who}@islandevents.example")->firstOrFail();
    }

    public function test_the_status_endpoint_reports_the_provider(): void
    {
        $this->actingAs($this->user('host'))->getJson('/api/v1/ai/status')
            ->assertOk()
            ->assertJsonPath('ai_available', false)
            ->assertJsonPath('provider', 'none')
            ->assertJsonPath('features.sales_forecasting', true);
    }

    public function test_guests_cannot_use_the_copilot(): void
    {
        $this->getJson('/api/v1/ai/status')->assertUnauthorized();
        $this->postJson('/api/v1/ai/event-assist', ['prompt' => 'a night market'])->assertUnauthorized();
    }

    public function test_event_assist_returns_heuristic_suggestions_without_ai(): void
    {
        $response = $this->actingAs($this->user('host'))
            ->postJson('/api/v1/ai/event-assist', [
                'prompt' => 'A family-friendly fish fry and live reggae night in Kingston',
                'city' => 'Kingston',
                'expected_attendance' => 200,
            ])
            ->assertOk()
            ->assertJsonPath('data.ai_enhanced', false);

        $data = $response->json('data');
        $this->assertNotEmpty($data['title']);
        $this->assertNotEmpty($data['description']);
        $this->assertContains($data['category'], ['food', 'music', 'community']);
        $this->assertArrayHasKey('suggested_ticket_price', $data['pricing']);
        $this->assertNotEmpty($data['marketing_copy']['social_caption']);
    }

    public function test_event_assist_validates_the_prompt(): void
    {
        $this->actingAs($this->user('host'))
            ->postJson('/api/v1/ai/event-assist', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('prompt');
    }

    public function test_event_scoped_endpoints_are_host_only(): void
    {
        // The demo attendee may not see another organizer's event analytics.
        $this->actingAs($this->user('attendee'))
            ->getJson('/api/v1/ai/events/'.self::EVENT.'/sales-forecast')
            ->assertNotFound();
        $this->actingAs($this->user('attendee'))
            ->getJson('/api/v1/ai/events/'.self::EVENT.'/report')
            ->assertNotFound();

        app('auth')->forgetGuards();
        $this->getJson('/api/v1/ai/events/'.self::EVENT.'/operations')->assertUnauthorized();
    }

    public function test_the_host_gets_sales_forecast_operations_and_report(): void
    {
        $host = $this->actingAs($this->user('host'));

        $host->getJson('/api/v1/ai/events/'.self::EVENT.'/sales-forecast')
            ->assertOk()
            ->assertJsonPath('data.event_id', self::EVENT)
            ->assertJsonStructure(['data' => ['tickets' => ['sold', 'projected_final'], 'food', 'pricing_recommendations']]);

        $host->getJson('/api/v1/ai/events/'.self::EVENT.'/operations')
            ->assertOk()
            ->assertJsonPath('data.event_id', self::EVENT)
            ->assertJsonStructure(['data' => ['bottlenecks', 'insights', 'staffing']]);

        $host->getJson('/api/v1/ai/events/'.self::EVENT.'/report')
            ->assertOk()
            ->assertJsonPath('data.event_id', self::EVENT)
            ->assertJsonStructure(['data' => ['financial' => ['gross_sales'], 'attendance', 'food', 'recommendations']]);

        $host->getJson('/api/v1/ai/events/'.self::EVENT.'/schedule-conflicts')
            ->assertOk()
            ->assertJsonPath('data.event_id', self::EVENT);

        $host->getJson('/api/v1/ai/events/'.self::EVENT.'/performer-order')
            ->assertOk()
            ->assertJsonPath('data.event_id', self::EVENT);
    }

    public function test_schedule_optimization_builds_a_timeline(): void
    {
        $this->actingAs($this->user('host'))
            ->postJson('/api/v1/ai/events/'.self::EVENT.'/schedule', [
                'activities' => [
                    ['title' => 'Doors open', 'kind' => 'activity', 'duration_minutes' => 30],
                    ['title' => 'Live band', 'kind' => 'performance', 'duration_minutes' => 60],
                    ['title' => 'DJ set', 'kind' => 'dj_set', 'duration_minutes' => 60],
                    ['title' => 'Headline act', 'kind' => 'performance', 'duration_minutes' => 45],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.event_id', self::EVENT)
            ->assertJsonCount(5, 'data.schedule') // 4 acts + the auto-inserted intermission break
            ->assertJsonStructure(['data' => ['schedule' => [['starts_at', 'ends_at', 'starts_local', 'kind']], 'run_of_show', 'conflicts']]);
    }

    public function test_schedule_optimization_validates_activities(): void
    {
        $this->actingAs($this->user('host'))
            ->postJson('/api/v1/ai/events/'.self::EVENT.'/schedule', ['activities' => []])
            ->assertUnprocessable();
    }

    public function test_schedule_optimization_for_an_event_the_user_does_not_manage_is_a_404_before_validation(): void
    {
        $this->actingAs($this->user('attendee'))
            ->postJson('/api/v1/ai/events/'.self::EVENT.'/schedule', ['activities' => []])
            ->assertNotFound();
    }

    public function test_marketing_copy_for_an_existing_event(): void
    {
        $this->actingAs($this->user('host'))
            ->postJson('/api/v1/ai/events/'.self::EVENT.'/marketing-copy', ['audience' => 'families'])
            ->assertOk()
            ->assertJsonPath('data.ai_enhanced', false)
            ->assertJsonStructure(['data' => ['social_caption', 'email_subject']]);
    }

    public function test_ai_responses_are_used_when_a_provider_is_configured(): void
    {
        config(['ai.provider' => 'openai', 'ai.openai.api_key' => 'test-key', 'ai.cache_ttl' => 0]);
        Http::fake([
            'api.openai.com/*' => Http::response([
                'choices' => [['message' => ['content' => json_encode([
                    'title' => 'AI Title', 'tagline' => 'AI tagline', 'description' => 'AI description',
                    'category' => 'music', 'venue_type' => 'park',
                ])]]],
            ], 200),
        ]);

        $this->actingAs($this->user('host'))
            ->postJson('/api/v1/ai/event-assist', ['prompt' => 'a soca concert'])
            ->assertOk()
            ->assertJsonPath('data.title', 'AI Title')
            ->assertJsonPath('data.ai_enhanced', true);

        Http::assertSent(fn ($request) => str_contains($request->url(), 'chat/completions'));
    }

    public function test_provider_failure_falls_back_to_heuristics(): void
    {
        config(['ai.provider' => 'openai', 'ai.openai.api_key' => 'test-key', 'ai.cache_ttl' => 0]);
        Http::fake(['api.openai.com/*' => Http::response('upstream exploded', 500)]);

        $this->actingAs($this->user('host'))
            ->postJson('/api/v1/ai/event-assist', ['prompt' => 'a soca concert'])
            ->assertOk()
            ->assertJsonPath('data.ai_enhanced', false)
            ->assertJsonStructure(['data' => ['title', 'description', 'pricing']]);
    }

    public function test_event_assist_is_rate_limited(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->actingAs($this->user('host'))
                ->postJson('/api/v1/ai/event-assist', ['prompt' => "event idea number {$i}"])
                ->assertOk();
        }
        $this->actingAs($this->user('host'))
            ->postJson('/api/v1/ai/event-assist', ['prompt' => 'one too many'])
            ->assertStatus(429);
    }

    public function test_the_copilot_page_loads_for_a_host(): void
    {
        $this->actingAs($this->user('host'))
            ->get('/host/ai-copilot')
            ->assertOk()
            ->assertSee('AI Event Co-pilot');
    }
}
