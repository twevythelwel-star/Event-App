<?php

declare(strict_types=1);

namespace App\Services\Images;

use App\Jobs\GenerateEventImageJob;
use App\Models\Event;
use App\Models\EventActivity;
use App\Models\EventMedia;
use App\Models\ImageGenerationJob;
use App\Models\MenuItem;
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
 * process() generates the file, validates it like any upload, redraws it with a new seed while it
 * looks like another event's image or reads dull (ImageInspector, image_generation.checks), attaches it
 * through EventMediaService as 'pending' provenance ai_generated, and records the outcome.
 */
class ImageGenerationService
{
    /** Image kinds the pipeline can produce, mapped to the event media type used on attach. */
    public const KIND_MEDIA_TYPE = ['flyer' => 'flyer', 'gallery' => 'gallery', 'cover' => 'cover'];

    public function __construct(
        protected EventMediaService $media,
        protected ImageGenerator $generator,
        protected ImageInspector $inspector,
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
            'sampling_method' => (string) config('image_generation.sd_cli.sampling_method', ''),
            'scheduler' => (string) config('image_generation.sd_cli.scheduler', ''),
            'seed' => $this->seedFor($event, $kind),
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

    /**
     * The photographic brief for an event: its subject's scene, its city, the light at its start time, what
     * happens there and a dish from its own menu, so each event gets a brief of its own
     * (config/image_generation.php).
     */
    public function promptFor(Event $event, string $kind = 'flyer'): string
    {
        $scenes = (array) config('image_generation.subject_scenes', []);
        $scene = (string) ($scenes[(string) $event->photo_subject] ?? $scenes['default'] ?? 'a lively outdoor festival');

        $dish = $this->signatureDishFor($event);
        $activities = $this->activitiesFor($event);

        return strtr((string) config('image_generation.prompt_template'), [
            '{scene}' => $scene,
            '{city}' => (string) ($event->city ?: 'an American city'),
            '{light}' => $this->lightFor($event),
            '{activities}' => $activities === [] ? '' : ', with '.implode(' and ', $activities),
            '{food}' => $dish === null ? '' : ", with {$dish} in the foreground",
            // Older custom templates may still name these.
            '{title}' => (string) $event->title,
            '{category}' => (string) ($event->category ?? 'event'),
            '{venue}' => (string) ($event->venue_name ?? 'the venue'),
        ]);
    }

    /**
     * The first dish on the event's menu as the phrase that sits in the foreground: described by sight when
     * its food type is in image_generation.dish_looks, otherwise "a delicious plate of" its name.
     * Only one dish: SD 1.5 blends several into a single implausible heap.
     */
    private function signatureDishFor(Event $event): ?string
    {
        $item = MenuItem::withoutGlobalScopes()->where('event_id', $event->id)->whereNull('deleted_at')
            ->orderBy('sort_order')->orderBy('id')->first();

        if ($item === null) {
            return null;
        }

        $foodType = pathinfo((string) parse_url((string) $item->image_url, PHP_URL_PATH), PATHINFO_FILENAME);
        $look = config("image_generation.dish_looks.{$foodType}");

        if (is_string($look) && $look !== '') {
            return $look;
        }

        $name = strtolower(trim((string) preg_replace('/\s*\(.*?\)|^add-on:\s*/i', '', (string) $item->name)));

        return $name === '' ? null : "a delicious plate of {$name}";
    }

    /**
     * Up to two scenes of what happens at the event: the image_generation.activity_looks words found in its
     * tagline, summary, category, public activities and performer roles, in the order they appear there.
     *
     * @return list<string>
     */
    private function activitiesFor(Event $event): array
    {
        $text = implode(' . ', array_filter([
            (string) $event->tagline,
            (string) $event->summary,
            (string) $event->category,
            ...$event->activities()->where('is_public', true)->get(['title', 'kind'])
                ->map(fn (EventActivity $activity): string => $activity->title.' '.$activity->kind)->all(),
            ...$event->performers()->pluck('role')->map(fn (mixed $role): string => (string) $role)->all(),
        ]));

        $found = [];
        foreach ((array) config('image_generation.activity_looks', []) as $word => $look) {
            if (preg_match('/(?<![\p{L}])'.preg_quote((string) $word, '/').'(?![\p{L}])/iu', $text, $match, PREG_OFFSET_CAPTURE) === 1) {
                $found[(string) $look] = min($found[(string) $look] ?? PHP_INT_MAX, $match[0][1]);
            }
        }
        asort($found);

        return array_slice(array_keys($found), 0, 2);
    }

    /** The light the event happens in, from its start time: daytime events stay sunny, evening ones glow. */
    private function lightFor(Event $event): string
    {
        $hour = (int) substr((string) ($event->start_time ?? ''), 0, 2);
        if ($event->start_time === null || $event->start_time === '') {
            return 'golden hour sunshine';
        }

        return match (true) {
            $hour < 12 => 'bright sunny morning light',
            $hour < 16 => 'brilliant afternoon sunshine and blue sky',
            $hour < 19 => 'warm golden hour sunset glow',
            default => 'glowing string lights and colourful stage lights at night',
        };
    }

    /**
     * A stable seed per event and kind. sd-cli otherwise seeds every run alike, so two events with
     * similar briefs could come out as the same picture.
     */
    public function seedFor(Event $event, string $kind = 'flyer'): int
    {
        return (int) (crc32($event->id.':'.$kind.':'.ImageGenerationJob::withoutGlobalScopes()
            ->where('event_id', $event->id)->where('kind', $kind)->count()) & 0x7FFFFFFF) ?: 1;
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
            $maxTries = max(1, (int) config('image_generation.checks.max_tries', 3));
            $firstSeed = (int) ($job->params['seed'] ?? 0);
            $rejections = [];

            for ($try = 1; ; $try++) {
                $seed = $try === 1 ? $firstSeed : $this->retrySeed($firstSeed, $try);
                $output = $this->generator->generate($job->prompt, [
                    'output_path' => $workDir.'/'.$job->id.'.png',
                    'width' => $job->params['width'] ?? null,
                    'height' => $job->params['height'] ?? null,
                    'steps' => $job->params['steps'] ?? null,
                    'cfg_scale' => $job->params['cfg_scale'] ?? null,
                    'seed' => $seed,
                    'sampling_method' => $job->params['sampling_method'] ?? null,
                    'scheduler' => $job->params['scheduler'] ?? null,
                    'negative_prompt' => $job->negative_prompt,
                    'model' => $job->model,
                ]);

                $this->validateGeneratedFile($output);
                $inspection = [];
                $problem = $this->problemWithLooks($event, $output, $inspection);
                if ($problem === null) {
                    break;
                }

                $rejections[] = "Try {$try}: {$problem}";
                @unlink($output);
                if ($try >= $maxTries) {
                    throw new \InvalidArgumentException(implode(' ', $rejections)." Gave up after {$try} tries.");
                }
            }

            $this->attach($job, $event, $output, $inspection + ['seed' => $seed, 'tries' => $try, 'rejections' => $rejections]);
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

    /**
     * Why the picture cannot be this event's, or null when it can: it must not be identical to or look like
     * another event's image (perceptual hash), and must not read dull, dark, grey or flat. The readings are
     * left in $inspection so they are kept with the image.
     *
     * @param  array<string, mixed>  $inspection
     */
    private function problemWithLooks(Event $event, string $path, array &$inspection): ?string
    {
        $bytes = (string) file_get_contents($path);
        $sha1 = sha1($bytes);
        $hash = $this->inspector->perceptualHash($bytes);
        $vibrancy = $this->inspector->vibrancy($bytes);
        $inspection = ['perceptual_hash' => $hash, 'vibrancy' => $vibrancy];

        $flyerTaken = Event::withoutGlobalScopes()->whereKeyNot($event->id)
            ->where('flyer_generation_meta->content_sha1', $sha1)->exists();
        $mediaTaken = EventMedia::query()->where('event_id', '!=', $event->id)
            ->where('generation_meta->content_sha1', $sha1)->exists();
        if ($flyerTaken || $mediaTaken) {
            return 'identical to another event\'s image.';
        }

        $similarDistance = (int) config('image_generation.checks.similar_distance', 10);
        foreach ($this->otherEventHashes($event) as $otherEventId => $otherHashes) {
            foreach ($otherHashes as $otherHash) {
                $distance = $this->inspector->distance($hash, $otherHash);
                if ($distance <= $similarDistance) {
                    return "looks like the image of event {$otherEventId} ({$distance} of 64 bits apart).";
                }
            }
        }

        $checks = (array) config('image_generation.checks', []);
        $dull = array_filter([
            $vibrancy['brightness'] < (float) ($checks['min_brightness'] ?? 70) ? "too dark (brightness {$vibrancy['brightness']})" : null,
            $vibrancy['colourfulness'] < (float) ($checks['min_colourfulness'] ?? 55) ? "too grey (colourfulness {$vibrancy['colourfulness']})" : null,
            $vibrancy['contrast'] < (float) ($checks['min_contrast'] ?? 35) ? "too flat or empty (contrast {$vibrancy['contrast']})" : null,
        ]);

        return $dull === [] ? null : 'dull: '.implode(', ', $dull).'.';
    }

    /**
     * The perceptual hashes of every other event's flyer and generated media, keyed by event. A flyer stored
     * before hashes were recorded (or uploaded by its host) is hashed from its stored file.
     *
     * @return array<string, list<string>>
     */
    private function otherEventHashes(Event $event): array
    {
        $disk = Storage::disk(MediaStorageService::diskName());
        $hashes = [];

        $flyers = Event::withoutGlobalScopes()->whereKeyNot($event->id)->whereNotNull('flyer_path')
            ->get(['id', 'flyer_path', 'flyer_generation_meta']);
        foreach ($flyers as $other) {
            $hash = $other->flyer_generation_meta['perceptual_hash'] ?? null;
            if (! is_string($hash) && $disk->exists((string) $other->flyer_path)) {
                try {
                    $hash = $this->inspector->perceptualHash((string) $disk->get((string) $other->flyer_path));
                } catch (\InvalidArgumentException) {
                    $hash = null;
                }
            }
            if (is_string($hash)) {
                $hashes[(string) $other->id][] = $hash;
            }
        }

        $media = EventMedia::query()->where('event_id', '!=', $event->id)->whereNotNull('generation_meta')
            ->get(['event_id', 'generation_meta']);
        foreach ($media as $item) {
            $hash = $item->generation_meta['perceptual_hash'] ?? null;
            if (is_string($hash)) {
                $hashes[(string) $item->event_id][] = $hash;
            }
        }

        return $hashes;
    }

    /** A fresh seed for a redraw, so the next try is a different picture rather than the same one again. */
    private function retrySeed(int $firstSeed, int $try): int
    {
        return (($firstSeed + $try * 104_729) & 0x7FFFFFFF) ?: 1;
    }

    /**
     * Attach the validated file through the normal pending-approval path, labelled AI-generated.
     *
     * @param  array<string, mixed>  $inspection  the perceptual hash, vibrancy, seed and tries behind the picture
     */
    private function attach(ImageGenerationJob $job, Event $event, string $path, array $inspection = []): void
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
            'content_sha1' => (string) sha1_file($path),
            'generated_at' => now()->toIso8601String(),
        ] + $inspection;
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
