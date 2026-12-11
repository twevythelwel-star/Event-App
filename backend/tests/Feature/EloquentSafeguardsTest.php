<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Event;
use App\Support\EloquentSafeguards;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\MissingAttributeException;
use Illuminate\Database\LazyLoadingViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Eloquent's safety checks per environment (EloquentSafeguards): strict outside production, logging N+1 lazy loads
 * in production. Also the catalog API as a guard against N+1 queries: its query count does not grow with its events.
 */
class EloquentSafeguardsTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        EloquentSafeguards::configure(isProduction: false);

        parent::tearDown();
    }

    /** @return Collection<int, Event> */
    private function events(): Collection
    {
        Event::factory()->published()->count(2)->create();

        return Event::allTenants()->get();
    }

    public function test_outside_production_n_plus_one_lazy_loads_missing_and_unfillable_attributes_throw(): void
    {
        $events = $this->events();

        // A model from a multi-row query may not lazy load: that is one query per row.
        $this->assertThrows(fn () => $events->first()->menuItems, LazyLoadingViolationException::class);
        // A single model still may.
        $this->assertCount(0, Event::allTenants()->firstOrFail()->menuItems);

        $this->assertThrows(fn () => Event::allTenants()->select('id')->firstOrFail()->title, MissingAttributeException::class);
        $this->assertThrows(fn () => new Event(['title' => 'Fish fry', 'not_a_column' => true]), MassAssignmentException::class);
    }

    public function test_production_keeps_serving_and_logs_n_plus_one_lazy_loads(): void
    {
        $events = $this->events();
        EloquentSafeguards::configure(isProduction: true);
        Log::spy();

        $this->assertCount(0, $events->first()->menuItems);
        Log::shouldHaveReceived('warning')->once()->with('eloquent.lazy_loading', ['model' => Event::class, 'relation' => 'menuItems']);

        $this->assertNull(Event::allTenants()->select('id')->firstOrFail()->title);
        $this->assertSame(['title' => 'Fish fry'], (new Event(['title' => 'Fish fry', 'not_a_column' => true]))->getAttributes());
    }

    public function test_the_event_catalog_runs_the_same_queries_for_two_events_as_for_six(): void
    {
        $this->getJson(route('api.events.index'))->assertOk(); // warm per-request caches

        Event::factory()->published()->count(2)->create();
        $withTwo = $this->countQueries(fn () => $this->getJson(route('api.events.index'))->assertOk()->assertJsonCount(2, 'data'));

        Event::factory()->published()->count(4)->create();
        $withSix = $this->countQueries(fn () => $this->getJson(route('api.events.index'))->assertOk()->assertJsonCount(6, 'data'));

        $this->assertSame($withTwo, $withSix, 'Each event must not add queries (N+1).');
    }

    private function countQueries(callable $request): int
    {
        $count = 0;
        DB::listen(function () use (&$count): void {
            $count++;
        });
        $request();

        return $count;
    }
}
