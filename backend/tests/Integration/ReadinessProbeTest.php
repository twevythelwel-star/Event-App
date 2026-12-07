<?php

namespace Tests\Integration;

use App\Support\Readiness;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * /health/ready: database and cache decide up/down; the scheduler heartbeat
 * and queue health only mark the instance degraded.
 */
class ReadinessProbeTest extends TestCase
{
    use RefreshDatabase;

    public function test_ready_when_dependencies_answer_and_the_scheduler_is_beating(): void
    {
        Readiness::beat();

        $this->getJson(route('health.ready'))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson([
                'status' => 'ok',
                'checks' => ['database' => 'ok', 'cache' => 'ok', 'queue' => config('queue.default') === 'database' ? 'ok' : 'external', 'scheduler' => 'ok'],
            ]);
    }

    public function test_a_stopped_scheduler_or_failing_queue_degrades_but_keeps_the_instance_in_rotation(): void
    {
        Readiness::beat();
        $this->travel(10)->minutes();

        $this->getJson(route('health.ready'))
            ->assertOk()
            ->assertJsonPath('status', 'degraded')
            ->assertJsonPath('checks.scheduler', 'stale');

        Readiness::beat();
        foreach (range(1, 20) as $i) {
            DB::table('failed_jobs')->insert([
                'uuid' => "failed-{$i}", 'connection' => 'database', 'queue' => 'default',
                'payload' => '{}', 'exception' => 'boom', 'failed_at' => now(),
            ]);
        }

        $this->getJson(route('health.ready'))
            ->assertOk()
            ->assertJsonPath('status', 'degraded')
            ->assertJsonPath('checks.queue', 'failing')
            ->assertDontSee('boom');
    }

    public function test_an_unreachable_database_takes_the_instance_down(): void
    {
        DB::partialMock()->shouldReceive('select')->with('select 1')->andThrow(new \RuntimeException('connection refused'));

        $this->getJson(route('health.ready'))
            ->assertStatus(503)
            ->assertJsonPath('status', 'down')
            ->assertJsonPath('checks.database', 'unreachable');
    }
}
