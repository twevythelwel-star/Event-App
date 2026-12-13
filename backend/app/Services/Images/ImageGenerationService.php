<?php

declare(strict_types=1);

namespace App\Services\Images;

use App\Jobs\GenerateEventImageJob;
use App\Models\Event;
use App\Models\EventMedia;
use App\Models\ImageGenerationJob;
use App\Models\User;
use App\Services\Events\EventMediaService;
use App\Services\MediaStorageService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Queued promotional-image generation. request() records an ImageGenerationJob (deduplicated by
 * active_key so the same event+kind is never queued twice) and dispatches GenerateEventImageJob;
 * process() generates the file, validates it like any upload, attaches it through
 * EventMediaService as 'pending' provenance ai_generated, and records the outcome.
 */
class ImageGenerationService
{
    /** Image kinds the pipeline can produce, mapped to the event media type used on attach. */
    public const KIND_MEDIA_TYPE = ['flyer' => 'flyer', 'gallery' => 'gallery', 'cover' => 'cover'];

    public function __construct(
        protected EventMediaService $media,
        protected ImageGenerator $generator,
    ) {}

    /**
     * Queue generation for an event. Returns the existing active job when one is already
     * queued/processing for the same kind — duplicate requests are impossible by construction.
     */
    public function request(Event $event, string $kind = 'flyer', ?User $actor = null, ?string $batchId = null, bool $dispatch = true): ImageGenerationJob
    {
        if (! array_key_exists($kind, self::KIND_MEDIA_TYPE)) {
            throw new \InvalidArgumentException("Unsupported generation kind '{$kind}'.");
        }

        $existing = ImageGenerationJob::withoutGlobalScopes()
            ->where('event_id', $event->id)->where('kind', $kind)->active()->latest()->first();
        if ($existing) {
            return $existing;
        }

        $prompt = $this->promptFor($event, $kind);
        $params = [
            'width' => (int) config('image_generation.sd_cli.width', 1024),
            'height' => (int) config('image_generation.sd_cli.height', 768),
            'steps' => (int) config('image_generation.sd_cli.steps', 20),
            'cfg_scale' => (float) config('image_generation.sd_cli.cfg_scale', 7),
            'negative_prompt' => (string) config('image_generation.sd_cli.negative_prompt', ''),
            'model' => (string) config('image_generation.sd_cli.model', ''),
        ];

        try {
            $job = ImageGenerationJob::create([
                'organizer_id' => $event->organizer_id,
                'event_id' => $event->id,
                'kind' => $kind,
                'status' => 'queued',
                'active_key' => $event->id.':'.$kind,
                'batch_id' => $batchId,
                'prompt' => $prompt,
                'negative_prompt' => $params['negative_prompt'],
                'model' => basename((string) $params['model']),
                'params' => $params,
                'requested_by' => $actor?->id,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Lost a race with a concurrent request: the winner's job is the one to return.
            return ImageGenerationJob::withoutGlobalScopes()
                ->where('event_id', $event->id)->where('kind', $kind)->active()->latest()->firstOrFail();
        }

        if ($dispatch) {
            GenerateEventImageJob::dispatch($job->id);
        }

        return $job;
    }

    /** The photographic brief for an event, from the configured template. */
    public function promptFor(Event $event, string $kind = 'flyer'): string
    {
        return strtr((string) config('image_generation.prompt_template'), [
            '{title}' => (string) $event->title,
            '{category}' => (string) ($event->category ?? 'event'),
            '{venue}' => (string) ($event->venue_name ?? 'the venue'),
            '{city}' => (string) ($event->city ?? ''),
        ]);
    }

    /**
     * Run one queued job to completion. Validation and configuration problems mark the job failed
     * permanently; transient generator errors are rethrown so the queue retries with backoff.
     */
    public function process(ImageGenerationJob $job): void
    {
        $job->loadMissing('event');
        $event = $job->event;
        if (! $event) {
            $this->markFailed($job, 'The target event no longer exists.');

            return;
        }

        $job->forceFill(['status' => 'processing', 'started_at' => now(), 'attempts' => $job->attempts + 1])->save();

        try {
            $workDir = storage_path('app/'.(string) config('image_generation.work_dir', 'image-generation'));
            $output = $this->generator->generate($job->prompt, [
                'output_path' => $workDir.'/'.$job->id.'.png',
                'width' => $job->params['width'] ?? null,
                'height' => $job->params['height'] ?? null,
                'steps' => $job->params['steps'] ?? null,
                'cfg_scale' => $job->params['cfg_scale'] ?? null,
                'negative_prompt' => $job->negative_prompt,
                'model' => $job->model,
            ]);

            $this->validateGeneratedFile($output);
            $this->attach($job, $event, $output);
            $this->assertStored($job->fresh());

            $job->forceFill([
                'status' => 'completed',
                'active_key' => null,
                'completed_at' => now(),
                'last_error' => null,
            ])->save();
        } catch (\InvalidArgumentException $e) {
            // Bad output or bad request: retrying cannot fix it.
            @unlink($output ?? '');
            $this->markFailed($job, $e->getMessage());
        } catch (\Throwable $e) {
            $job->forceFill(['last_error' => mb_strimwidth($e->getMessage(), 0, 1000, '…')])->save();
            throw $e;
        }
    }

    /** The generated file must be a real, correctly sized image — same rules as an upload. */
    private function validateGeneratedFile(string $path): void
    {
        if (! is_file($path) || filesize($path) === 0) {
            throw new \InvalidArgumentException('The generator produced no file.');
        }
        if (filesize($path) > MediaStorageService::MAX_BYTES) {
            throw new \InvalidArgumentException('The generated image exceeds the 5 MB storage limit.');
        }
        $info = @getimagesize($path);
        if ($info === false || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            throw new \InvalidArgumentException('The generated file is not a JPEG, PNG or WebP image.');
        }
        [$width, $height] = $info;
        // Flyers need 300x200 minimum; gallery/cover media 200x200 (MediaStorageService enforces again on store).
        $min = $width >= 300 && $height >= 200 ? null : 'The generated image is too small (minimum 300x200 for flyers, 200x200 for photos).';
        if ($min !== null && ($width < 200 || $height < 200)) {
            throw new \InvalidArgumentException($min);
        }
        if ($width > 4500 || $height > 4500) {
            throw new \InvalidArgumentException("The generated image is {$width}x{$height}px; the maximum is 4500x4500px.");
        }
    }

    /** Attach the validated file through the normal pending-approval path, labelled AI-generated. */
    private function attach(ImageGenerationJob $job, Event $event, string $path): void
    {
        $actor = $job->requester ?? User::where('is_system_admin', true)->orderBy('id')->first();
        if (! $actor) {
            throw new \InvalidArgumentException('No user account is available to own the generated image.');
        }

        $file = new UploadedFile($path, $job->id.'.png', 'image/png', null, true);
        $meta = [
            'job_id' => (string) $job->id,
            'prompt' => $job->prompt,
            'model' => $job->model,
            'params' => $job->params,
            'generated_at' => now()->toIso8601String(),
        ];
        $alt = 'AI-generated promotional artwork — '.Str::limit($event->title, 80);

        if ($job->kind === 'flyer') {
            $this->media->attachFlyer($actor, $event, $file, $alt, 50, 50, null, 'ai_generated', $meta);
            $job->forceFill(['result_type' => 'flyer', 'result_id' => (string) $event->id, 'output_path' => $path])->save();

            return;
        }

        $media = $this->media->attachEventMedia($actor, $event, $file, $job->kind, $alt, 50, 50, null, 'ai_generated', $meta);
        $job->forceFill(['result_type' => 'event_media', 'result_id' => (string) $media->id, 'output_path' => $path])->save();
    }

    /** After attach, prove the stored original (and its variants) really exist before calling it done. */
    private function assertStored(ImageGenerationJob $job): void
    {
        $disk = Storage::disk(MediaStorageService::diskName());
        if ($job->result_type === 'flyer') {
            $event = Event::withoutGlobalScopes()->findOrFail($job->result_id ?? $job->event_id);
            if (! $event->flyer_path || ! $disk->exists($event->flyer_path)) {
                throw new \RuntimeException('Flyer attach reported success but the stored file is missing.');
            }

            return;
        }
        $media = EventMedia::find($job->result_id);
        if (! $media || ! $disk->exists($media->original_path)) {
            throw new \RuntimeException('Media attach reported success but the stored file is missing.');
        }
    }

    private function markFailed(ImageGenerationJob $job, string $reason): void
    {
        $job->forceFill([
            'status' => 'failed',
            'active_key' => null,
            'last_error' => mb_strimwidth($reason, 0, 1000, '…'),
            'failed_at' => now(),
        ])->save();
    }
}
