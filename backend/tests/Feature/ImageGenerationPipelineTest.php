<?php

namespace Tests\Feature;

use App\Jobs\GenerateEventImageJob;
use App\Models\Event;
use App\Models\ImageGenerationJob;
use App\Models\MenuItem;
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

    /**
     * Writes a real, colourful 800x600 JPEG to the requested output path: a pattern of bright blocks fixed by
     * $pattern (by default, by the path), so the same pattern is the same picture and different ones differ.
     */
    private function writeJpeg(string $path, ?int $pattern = null, int $quality = 90): string
    {
        @mkdir(dirname($path), 0775, true);
        mt_srand($pattern ?? crc32($path));
        $img = imagecreatetruecolor(800, 600);
        for ($block = 0; $block < 40; $block++) {
            [$x, $y] = [mt_rand(0, 700), mt_rand(0, 500)];
            imagefilledrectangle($img, $x, $y, $x + mt_rand(60, 300), $y + mt_rand(60, 250), imagecolorallocate($img, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255)));
        }
        mt_srand();
        imagejpeg($img, $path, $quality);
        imagedestroy($img);

        return $path;
    }

    /** Writes a flat grey 800x600 JPEG: the dull, empty picture the checks must turn away. */
    private function writeGreyJpeg(string $path): string
    {
        @mkdir(dirname($path), 0775, true);
        $img = imagecreatetruecolor(800, 600);
        imagefill($img, 0, 0, imagecolorallocate($img, 128, 128, 128));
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
        // A vibrant scene of its own city and light; the title stays out so it is never painted as lettering.
        $this->assertStringContainsString('Vibrant joyful photo', $job->prompt);
        $this->assertStringContainsString('in Kingston', $job->prompt);
        $this->assertStringNotContainsString('Generated Night', $job->prompt);
        $this->assertGreaterThan(0, $job->params['seed']);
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

    public function test_each_event_gets_its_own_seed_and_a_brief_from_its_own_menu(): void
    {
        $first = $this->event(['photo_subject' => 'jamaican_fish_fry', 'start_time' => '20:00']);
        $second = $this->event(['photo_subject' => 'jamaican_fish_fry', 'start_time' => '20:00']);
        MenuItem::withoutGlobalScopes()->create([
            'organizer_id' => $this->organizer->id, 'event_id' => $first->id, 'name' => 'Escovitch Fish (2)',
            'category' => 'Mains', 'pricing_type' => 'fixed', 'price_usd' => 10, 'price_jmd' => 0,
        ]);

        $seeds = [];
        $this->fakeGenerator(function ($prompt, $params) use (&$seeds) {
            $seeds[] = $params['seed'];

            return $this->writeJpeg($params['output_path']);
        });

        $service = app(ImageGenerationService::class);
        $firstJob = $service->request($first, 'flyer', $this->admin);
        $secondJob = $service->request($second, 'flyer', $this->admin);

        $this->assertCount(2, array_unique($seeds), 'sd-cli would otherwise draw the same picture for both');
        $this->assertStringContainsString('seaside Jamaican fish fry', $firstJob->prompt);
        $this->assertStringContainsString('a delicious plate of escovitch fish in the foreground', $firstJob->prompt);
        $this->assertStringContainsString('at night', $firstJob->prompt);
        $this->assertNotSame($firstJob->prompt, $secondJob->prompt);

        // Regenerating an event draws a new picture rather than repeating the last seed.
        $this->assertNotSame($firstJob->params['seed'], $service->request($first->fresh(), 'flyer', $this->admin)->params['seed']);
    }

    public function test_a_known_food_type_is_described_by_sight_rather_than_by_name(): void
    {
        config(['image_generation.dish_looks.escovitch_fish' => 'a whole crispy fried red snapper topped with pickled onions']);
        $event = $this->event(['photo_subject' => 'jamaican_fish_fry']);
        MenuItem::withoutGlobalScopes()->create([
            'organizer_id' => $this->organizer->id, 'event_id' => $event->id, 'name' => 'Escovitch Fish Plate',
            'category' => 'Mains', 'pricing_type' => 'fixed', 'price_usd' => 10, 'price_jmd' => 0,
            'image_url' => '/images/escovitch_fish.jpg',
        ]);

        $prompt = app(ImageGenerationService::class)->promptFor($event);

        $this->assertStringContainsString('with a whole crispy fried red snapper topped with pickled onions in the foreground. Happy', $prompt);
        $this->assertStringNotContainsStringIgnoringCase('escovitch', $prompt);
    }

    public function test_an_image_identical_to_another_events_image_is_refused(): void
    {
        $taken = $this->event();
        $other = $this->event();
        $this->fakeGenerator(fn ($prompt, $params) => $this->writeJpeg($params['output_path'], 7));

        $service = app(ImageGenerationService::class);
        $this->assertSame('completed', $service->request($taken, 'flyer', $this->admin)->fresh()->status);

        $refused = $service->request($other, 'flyer', $this->admin)->fresh();
        $this->assertSame('failed', $refused->status);
        $this->assertStringContainsString('identical to another event', (string) $refused->last_error);
        $this->assertNull($other->fresh()->flyer_path);
        $this->assertNotNull($taken->fresh()->flyer_generation_meta['content_sha1'] ?? null);
    }

    public function test_an_image_that_looks_like_another_events_image_is_redrawn_with_a_new_seed(): void
    {
        $taken = $this->event();
        $other = $this->event();
        $seeds = [];
        $this->fakeGenerator(function ($prompt, $params) use (&$seeds) {
            $seeds[] = $params['seed'];

            // The first draw for the second event is the first event's picture, re-encoded: a lookalike, not a copy.
            return count($seeds) === 2
                ? $this->writeJpeg($params['output_path'], 1, 55)
                : $this->writeJpeg($params['output_path'], count($seeds));
        });

        $service = app(ImageGenerationService::class);
        $service->request($taken, 'flyer', $this->admin);
        $job = $service->request($other, 'flyer', $this->admin)->fresh();

        $this->assertSame('completed', $job->status);
        $this->assertCount(3, $seeds);
        $this->assertNotSame($seeds[1], $seeds[2], 'a redraw needs a new seed to come out different');
        $meta = $other->fresh()->flyer_generation_meta;
        $this->assertSame(2, $meta['tries']);
        $this->assertStringContainsString("looks like the image of event {$taken->id}", $meta['rejections'][0]);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $meta['perceptual_hash']);
    }

    public function test_a_dull_image_is_redrawn_and_the_job_fails_when_every_try_is_dull(): void
    {
        config(['image_generation.checks.max_tries' => 3]);
        $event = $this->event();
        $draws = 0;
        $this->fakeGenerator(function ($prompt, $params) use (&$draws) {
            $draws++;

            return $this->writeGreyJpeg($params['output_path']);
        });

        $job = app(ImageGenerationService::class)->request($event, 'flyer', $this->admin)->fresh();

        $this->assertSame(3, $draws);
        $this->assertSame('failed', $job->status);
        $this->assertStringContainsString('too grey', (string) $job->last_error);
        $this->assertStringContainsString('Gave up after 3 tries', (string) $job->last_error);
        $this->assertNull($event->fresh()->flyer_path);
    }

    public function test_the_brief_shows_what_happens_at_the_event(): void
    {
        $event = $this->event(['tagline' => 'Steel pan, reggae and Caribbean food vendors']);

        $prompt = app(ImageGenerationService::class)->promptFor($event);

        $this->assertStringContainsString('with a steel pan band playing shiny steel drums and a live reggae band playing on a small stage', $prompt);
        $this->assertStringNotContainsString('vendor stalls', $prompt, 'only the first two activities join the brief');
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
