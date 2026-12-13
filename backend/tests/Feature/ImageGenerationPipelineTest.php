<?php

namespace Tests\Feature;

use App\Jobs\GenerateEventImageJob;
use App\Models\Event;
use App\Models\ImageGenerationJob;
use App\Models\Organizer;
use App\Models\User;
use App\Services\Images\ImageGenerationService;
use App\Services\Images\ImageGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The queued image-generation pipeline: dedupe, prompt building, storage validation,
 * pending host-approval attach with AI provenance, retries and failure tracking.
 */
class ImageGenerationPipelineTest extends TestCase
{
    use RefreshDatabase;

    private Organizer $organizer;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->organizer = Organizer::create(['name' => 'Gen Org', 'slug' => uniqid('org-')]);
        $this->admin = User::create(['name' => 'Root', 'email' => uniqid('root').'@example.test', 'password' => bcrypt('p'), 'status' => 'active', 'is_system_admin' => true]);
    }

    private function event(array $overrides = []): Event
    {
        return Event::allTenants()->create(array_merge([
            'organizer_id' => $this->organizer->id,
            'slug' => uniqid('evt-'),
            'title' => 'Generated Night',
            'category' => 'festival',
            'date_str' => 'Saturday, November 28, 2026',
            'time_str' => '6:00 PM - 11:00 PM',
            'venue_name' => 'Pier',
            'venue_address' => 'Kingston',
            'city' => 'Kingston',
            'organizer_name' => $this->organizer->name,
            'organizer_phone' => '+18765550000',
            'advance_order_deadline' => now()->addWeek(),
            'status' => 'published',
        ], $overrides));
    }

    /** Binds a fake generator; $impl receives (prompt, params) and must write params['output_path']. */
    private function fakeGenerator(\Closure $impl): void
    {
        $this->app->instance(ImageGenerator::class, new class($impl) implements ImageGenerator
        {
            public function __construct(private \Closure $impl) {}

            public function generate(string $prompt, array $params = []): string
            {
                return ($this->impl)($prompt, $params);
            }
        });
    }

    /** Writes a real 800x600 JPEG to the requested output path. */
    private function writeJpeg(string $path): string
    {
        @mkdir(dirname($path), 0775, true);
        $img = imagecreatetruecolor(800, 600);
        imagefill($img, 0, 0, imagecolorallocate($img, 20, 40, 80));
        imagejpeg($img, $path, 90);
        imagedestroy($img);

        return $path;
    }

    public function test_request_is_deduplicated_and_processing_attaches_pending_ai_flyer(): void
    {
        $event = $this->event();
        $service = app(ImageGenerationService::class);

        $this->fakeGenerator(fn ($prompt, $params) => $this->writeJpeg($params['output_path']));

        // Two requests before processing return the same job — no duplicate work.
        $job = $service->request($event, 'flyer', $this->admin, dispatch: false);
        $again = $service->request($event, 'flyer', $this->admin, dispatch: false);
        $this->assertSame($job->id, $again->id);
        $this->assertSame(1, ImageGenerationJob::withoutGlobalScopes()->count());
        $this->assertSame('queued', $job->status);
        $this->assertStringContainsString('Generated Night', $job->prompt);
        $this->assertSame($event->id.':flyer', $job->active_key);

        GenerateEventImageJob::dispatchSync($job->id);

        $job->refresh();
        $this->assertSame('completed', $job->status);
        $this->assertNull($job->active_key);
        $this->assertSame('flyer', $job->result_type);
        $this->assertSame((string) $event->id, $job->result_id);

        // The flyer is attached pending host approval, labelled AI-generated with generation metadata.
        $event->refresh();
        $this->assertNotNull($event->flyer_path);
        $this->assertSame('pending', $event->flyer_moderation_status);
        $this->assertSame('ai_generated', $event->flyer_provenance);
        $this->assertSame($job->id, $event->flyer_generation_meta['job_id']);

        // Stored variants exist for responsive delivery (Core Web Vitals).
        $this->assertNotEmpty($event->flyer_variants['medium']['webp'] ?? null);

        // A completed job frees the slot: regenerating queues a fresh job.
        $regen = $service->request($event->fresh(), 'flyer', $this->admin, dispatch: false);
        $this->assertNotSame($job->id, $regen->id);
        $this->assertSame('queued', $regen->status);
    }

    public function test_transient_failures_retry_and_permanent_failures_are_tracked(): void
    {
        $event = $this->event();

        // Transient generator error: process rethrows for the queue, error recorded, slot stays active.
        $this->fakeGenerator(fn () => throw new \RuntimeException('GPU out of memory'));
        $service = app(ImageGenerationService::class);
        $job = $service->request($event, 'flyer', $this->admin, dispatch: false);
        try {
            $service->process($job);
            $this->fail('Expected the generator error to propagate for retry.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('GPU out of memory', $e->getMessage());
        }
        $job->refresh();
        $this->assertSame('processing', $job->status);
        $this->assertSame(1, $job->attempts);
        $this->assertStringContainsString('GPU out of memory', (string) $job->last_error);

        // Exhausted retries: failed() marks the record failed and frees the dedupe slot.
        (new GenerateEventImageJob($job->id))->failed(new \RuntimeException('still OOM'));
        $job->refresh();
        $this->assertSame('failed', $job->status);
        $this->assertNull($job->active_key);
        $this->assertNotNull($job->failed_at);

        // Invalid generator output is a permanent failure — no retry can fix it.
        $this->fakeGenerator(function ($p, $params) {
            file_put_contents($params['output_path'], 'not an image');

            return $params['output_path'];
        });
        $service = app(ImageGenerationService::class);
        $bad = $service->request($event, 'flyer', $this->admin, dispatch: false);
        $service->process($bad);
        $this->assertSame('failed', $bad->fresh()->status);
        $this->assertStringContainsString('not a JPEG', (string) $bad->fresh()->last_error);
    }

    public function test_command_queues_missing_flyers_in_batches_and_skips_existing(): void
    {
        $this->event();
        $this->event();
        $withFlyer = $this->event(['flyer_path' => 'tenants/x/flyers/existing.jpg']);

        $this->fakeGenerator(fn ($prompt, $params) => $this->writeJpeg($params['output_path']));

        $this->artisan('events:generate-images', ['--kind' => 'flyer', '--sync' => true, '--limit' => 10])
            ->expectsOutputToContain('job(s) queued')
            ->assertSuccessful();

        $jobs = ImageGenerationJob::withoutGlobalScopes()->get();
        $this->assertCount(2, $jobs);
        $this->assertTrue($jobs->every(fn ($j) => $j->status === 'completed' && $j->result_type === 'flyer'));
        $this->assertFalse($jobs->contains('event_id', $withFlyer->id), 'events that already have a flyer are not regenerated');
    }

    public function test_gallery_kind_attaches_pending_event_media(): void
    {
        $event = $this->event();
        $this->fakeGenerator(fn ($prompt, $params) => $this->writeJpeg($params['output_path']));

        $job = app(ImageGenerationService::class)->request($event, 'gallery', $this->admin);
        $this->assertSame('completed', $job->fresh()->status);
        $this->assertSame('event_media', $job->fresh()->result_type);

        $media = $event->mediaItems()->sole();
        $this->assertSame('gallery', $media->media_type);
        $this->assertSame('pending', $media->moderation_status);
        $this->assertSame('ai_generated', $media->provenance);
    }
}
