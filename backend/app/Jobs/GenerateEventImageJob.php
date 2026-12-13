<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\ImageGenerationJob;
use App\Services\Images\ImageGenerationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Generates one promotional image for an event. The record's status is the source of truth:
 * process() marks it processing/completed or failed; transient generator errors retry with
 * backoff and failed() marks the record failed once attempts are exhausted.
 */
class GenerateEventImageJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** Seconds between attempts — generation is slow, so back off generously. */
    public array $backoff = [60, 300, 900];

    /** Image generation can take minutes on local hardware. */
    public int $timeout = 960;

    public function __construct(
        public string $imageGenerationJobId
    ) {}

    public function handle(ImageGenerationService $service): void
    {
        $job = ImageGenerationJob::withoutGlobalScopes()->find($this->imageGenerationJobId);
        if (! $job || $job->status === 'completed') {
            return;
        }

        $service->process($job);
    }

    public function failed(\Throwable $e): void
    {
        $job = ImageGenerationJob::withoutGlobalScopes()->find($this->imageGenerationJobId);
        if ($job && $job->status !== 'completed') {
            $job->forceFill([
                'status' => 'failed',
                'active_key' => null,
                'last_error' => mb_strimwidth('Generation failed after '.$job->attempts.' attempt(s): '.$e->getMessage(), 0, 1000, '…'),
                'failed_at' => now(),
            ])->save();
        }
    }
}
