<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\GenerateEventImageJob;
use App\Models\Event;
use App\Models\ImageGenerationJob;
use App\Services\Images\ImageGenerationService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Queue promotional-image generation in controlled batches. Each event+kind gets at most one
 * active job (deduplicated by active_key), work runs through the queue with retries, and every
 * outcome is recorded on image_generation_jobs. Never generates inline for a whole catalogue —
 * --sync is for small dev batches only.
 */
class GenerateEventImages extends Command
{
    protected $signature = 'events:generate-images
        {--kind=flyer : flyer | gallery | cover}
        {--event= : Limit to one event (id or slug)}
        {--limit=100 : Maximum events to queue}
        {--batch=10 : Jobs dispatched per batch}
        {--sync : Run generation inline instead of queueing (dev only)}
        {--status : Show generation job counts and recent failures instead of queueing}';

    protected $description = 'Queue AI promotional-image generation for events in controlled batches';

    public function handle(ImageGenerationService $service): int
    {
        if ($this->option('status')) {
            return $this->showStatus();
        }

        $kind = (string) $this->option('kind');
        if (! array_key_exists($kind, ImageGenerationService::KIND_MEDIA_TYPE)) {
            $this->error("Unknown kind '{$kind}'. Use flyer, gallery or cover.");

            return self::FAILURE;
        }

        $limit = max(1, (int) $this->option('limit'));
        $batchSize = max(1, (int) $this->option('batch'));
        $batchId = (string) Str::uuid();
        $sync = (bool) $this->option('sync');

        $queued = 0;
        $skipped = 0;
        $processed = 0;

        $this->eventsQuery($kind)->chunkById(200, function ($events) use ($service, $kind, $limit, $batchSize, $batchId, $sync, &$queued, &$skipped, &$processed): bool {
            foreach ($events as $event) {
                if ($queued + $skipped >= $limit) {
                    return false;
                }
                $job = $service->request($event, $kind, null, $batchId, dispatch: ! $sync);
                if (! $job->wasRecentlyCreated) {
                    $skipped++; // already queued or processing — duplicate prevention

                    continue;
                }
                $queued++;
                if ($sync) {
                    (new GenerateEventImageJob($job->id))->handle($service);
                    $processed++;
                }
                // Controlled batches: pause between dispatch groups so the queue worker stays responsive.
                if (! $sync && $queued % $batchSize === 0) {
                    usleep(50_000);
                }
            }

            return $queued + $skipped < $limit;
        });

        $this->info("Batch {$batchId}: {$queued} job(s) queued".($sync ? ", {$processed} processed inline" : '').", {$skipped} already in flight.");
        $this->line('Track progress on image_generation_jobs or rerun with --status.');

        return self::SUCCESS;
    }

    /** Events missing the requested image, newest first; a single event can be targeted with --event. */
    private function eventsQuery(string $kind)
    {
        if ($ref = $this->option('event')) {
            return Event::query()->where(fn ($q) => $q->where('id', $ref)->orWhere('slug', $ref));
        }

        $query = Event::query()->where('status', 'published');

        return match ($kind) {
            'flyer' => $query->whereNull('flyer_path'),
            'gallery' => $query->whereDoesntHave('mediaItems', fn ($q) => $q->where('media_type', 'gallery')),
            'cover' => $query->whereDoesntHave('mediaItems', fn ($q) => $q->where('media_type', 'cover')),
            default => $query,
        };
    }

    private function showStatus(): int
    {
        $counts = ImageGenerationJob::withoutGlobalScopes()
            ->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        $this->info('Image generation jobs');
        foreach (ImageGenerationJob::STATUSES as $status => $label) {
            $this->line(sprintf('  %-12s %d', $label, (int) ($counts[$status] ?? 0)));
        }

        $recent = ImageGenerationJob::withoutGlobalScopes()->with('event:id,title')->latest('failed_at')->limit(10)->get();
        $failures = $recent->where('status', 'failed');
        if ($failures->isNotEmpty()) {
            $this->newLine();
            $this->warn('Recent failures:');
            foreach ($failures as $job) {
                $this->line("  {$job->event?->title} ({$job->kind}): ".mb_strimwidth((string) $job->last_error, 0, 120, '…'));
            }
        }

        return self::SUCCESS;
    }
}
