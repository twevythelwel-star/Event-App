<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Models\Event;
use App\Models\EventMedia;
use App\Models\MenuItem;
use App\Models\SecurityAuditLog;
use App\Models\User;
use App\Services\MediaStorageService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/**
 * Event media management: flyers, gallery photos and menu item photos.
 *
 * Same authorization boundary as the rest of event editing (every lookup goes
 * through ManageableEvents::find, scoped to organizers the user may manage)
 * and the same audit trail. Store/variant/delete work is delegated to MediaStorageService.
 */
class EventMediaService
{
    public function __construct(
        protected ManageableEvents $events,
        protected MediaStorageService $media,
    ) {}

    public function uploadFlyer(User $user, string $eventId, UploadedFile $file, ?string $altText = null, int $positionX = 50, int $positionY = 50, ?array $crop = null): Event
    {
        $event = $this->events->find($user, $eventId);
        // Host uploads are organizer-supplied artwork by definition.
        $stored = $this->storeFlyer($event, $file, $altText, $positionX, $positionY, $crop, 'approved', 'organizer_supplied');

        $this->audit($user, 'event_flyer_uploaded', 'events', $event->id, "Flyer uploaded for '{$event->title}' ({$stored['width']}x{$stored['height']}, {$stored['size']} bytes).");

        return $this->events->find($user, $eventId);
    }

    /**
     * Attaches artwork prepared for the event outside the host's own upload (for example platform-generated
     * promotional art). It is stored like an upload but stays private ('pending') until the host approves it
     * on their event page; the caller authorizes who may attach.
     */
    public function attachFlyer(User $actor, Event $event, UploadedFile $file, ?string $altText = null, int $positionX = 50, int $positionY = 50, ?array $crop = null, string $provenance = 'unknown', ?array $generationMeta = null): Event
    {
        $stored = $this->storeFlyer($event, $file, $altText, $positionX, $positionY, $crop, 'pending', $provenance, null, null, null, $generationMeta);

        $this->audit($actor, 'event_flyer_attached', 'events', $event->id, "Flyer attached for '{$event->title}' pending host approval ({$stored['width']}x{$stored['height']}, {$stored['size']} bytes).");

        return $event->fresh();
    }

    /**
     * The host's decision on a flyer that was attached for their event and is still pending: approve shows it
     * publicly, reject removes it and every stored variant.
     */
    public function reviewFlyer(User $user, string $eventId, string $decision): Event
    {
        $event = $this->events->find($user, $eventId);
        if (! $event->flyerIsPending()) {
            throw new \InvalidArgumentException('There is no flyer waiting for your approval.');
        }

        if ($decision === 'reject') {
            $this->clearFlyer($event);
            $this->audit($user, 'event_flyer_rejected', 'events', $event->id, "Pending flyer rejected and removed from '{$event->title}'.");
        } else {
            $event->forceFill(['flyer_moderation_status' => 'approved'])->save();
            $this->audit($user, 'event_flyer_approved', 'events', $event->id, "Flyer approved by the host for '{$event->title}'.");
        }

        return $this->events->find($user, $eventId);
    }

    /** Stores the file, makes its variants and points the event at them with the given moderation status. */
    private function storeFlyer(Event $event, UploadedFile $file, ?string $altText, int $positionX, int $positionY, ?array $crop, string $moderationStatus, string $provenance = 'unknown', ?string $provenanceDetail = null, ?string $sourceUrl = null, ?string $licence = null, ?array $generationMeta = null): array
    {
        $stored = $this->media->storeImage($file, $event->organizer_id, 'flyers');
        try {
            // Small, medium and large, in WebP (and AVIF where supported); the original is kept untouched.
            $variants = $this->media->createVariants($stored['path'], $event->organizer_id, 'flyers', $crop);
        } catch (\Throwable $e) {
            $this->media->delete($stored['path']);
            throw $e;
        }

        $previous = $event->flyer_path;
        $previousThumbnail = $event->flyer_thumbnail_path;
        $previousVariants = $event->flyer_variants;

        $event->fill([
            'flyer_path' => $stored['path'],
            'flyer_thumbnail_path' => $variants['medium']['webp'],
            'flyer_variants' => $variants,
            // A new upload is reviewed afresh; an administrator who hid the old one does not hide this one.
            'flyer_moderation_status' => $moderationStatus,
            'flyer_mime_type' => $stored['mime'],
            'flyer_size_bytes' => $stored['size'],
            'flyer_width' => $stored['width'],
            'flyer_height' => $stored['height'],
            'flyer_alt_text' => $altText ?: ($event->title.' event flyer'),
            'flyer_position_x' => max(0, min(100, $positionX)),
            'flyer_position_y' => max(0, min(100, $positionY)),
            'is_flyer_public' => $event->status === 'published',
            'flyer_provenance' => array_key_exists($provenance, EventMedia::PROVENANCE) ? $provenance : 'unknown',
            'flyer_provenance_detail' => $provenanceDetail,
            'flyer_source_url' => $sourceUrl,
            'flyer_licence' => $licence,
            'flyer_generation_meta' => $generationMeta,
        ])->save();

        // Clean up previous files
        $this->media->delete($previous);
        $this->media->delete($previousThumbnail);
        $this->media->deleteVariants($previousVariants);

        return $stored;
    }

    /** Empties the event's flyer columns and deletes every stored file behind them. */
    private function clearFlyer(Event $event): void
    {
        $previous = $event->flyer_path;
        $previousThumbnail = $event->flyer_thumbnail_path;
        $previousVariants = $event->flyer_variants;

        $event->fill([
            'flyer_path' => null,
            'flyer_thumbnail_path' => null,
            'flyer_variants' => null,
            'flyer_mime_type' => null,
            'flyer_size_bytes' => null,
            'flyer_width' => null,
            'flyer_height' => null,
            'is_flyer_public' => false,
            'flyer_provenance' => null,
            'flyer_provenance_detail' => null,
            'flyer_source_url' => null,
            'flyer_licence' => null,
            'flyer_generation_meta' => null,
        ])->save();
        $this->media->delete($previous);
        $this->media->delete($previousThumbnail);
        $this->media->deleteVariants($previousVariants);
    }

    public function removeFlyer(User $user, string $eventId): Event
    {
        $event = $this->events->find($user, $eventId);
        $this->clearFlyer($event);

        $this->audit($user, 'event_flyer_removed', 'events', $event->id, "Flyer removed from '{$event->title}'.");

        return $this->events->find($user, $eventId);
    }

    public function uploadEventMedia(
        User $user,
        string $eventId,
        UploadedFile $file,
        string $mediaType,
        string $altText,
        int $positionX = 50,
        int $positionY = 50,
        ?array $crop = null
    ): Event {
        $event = $this->events->find($user, $eventId);
        // Host uploads are organizer-supplied artwork by definition.
        $media = $this->storeEventMedia($event, $file, $mediaType, $altText, $positionX, $positionY, $crop, 'approved', $user->id, 'organizer_supplied');
        $this->audit($user, 'event_media_uploaded', 'event_media', $media->id, "{$media->media_type} image uploaded for '{$event->title}' ({$media->width}x{$media->height}).");

        return $this->events->find($user, $eventId);
    }

    /**
     * Attaches a photo prepared for the event outside the host's own upload (for example platform-generated
     * artwork). It is stored like an upload but stays private ('pending') until the host approves it on their
     * event page; the caller authorizes who may attach.
     */
    public function attachEventMedia(User $actor, Event $event, UploadedFile $file, string $mediaType, string $altText, int $positionX = 50, int $positionY = 50, ?array $crop = null, string $provenance = 'unknown', ?array $generationMeta = null): EventMedia
    {
        $media = $this->storeEventMedia($event, $file, $mediaType, $altText, $positionX, $positionY, $crop, 'pending', $actor->id, $provenance, $generationMeta);
        $this->audit($actor, 'event_media_attached', 'event_media', $media->id, "{$mediaType} image attached for '{$event->title}' pending host approval.");

        return $media;
    }

    /**
     * The host's decision on a photo that was attached for their event and is still pending: approve shows it
     * publicly, reject removes it and every stored variant.
     */
    public function reviewEventMedia(User $user, string $eventId, string $mediaId, string $decision): Event
    {
        $event = $this->events->find($user, $eventId);
        $media = $event->mediaItems()->whereKey($mediaId)->firstOrFail();
        if (! $media->isPending()) {
            throw new \InvalidArgumentException('That photo is not waiting for your approval.');
        }

        if ($decision === 'reject') {
            $this->deleteEventMediaFiles($media);
            $media->delete();
            $this->audit($user, 'event_media_rejected', 'event_media', $media->id, "Pending {$media->media_type} photo rejected and removed from '{$event->title}'.");
        } else {
            $media->forceFill(['moderation_status' => 'approved'])->save();
            $this->audit($user, 'event_media_approved', 'event_media', $media->id, "{$media->media_type} photo approved by the host for '{$event->title}'.");
        }

        return $this->events->find($user, $eventId);
    }

    /** Validates, stores and records one event photo with the given moderation status. */
    private function storeEventMedia(Event $event, UploadedFile $file, string $mediaType, string $altText, int $positionX, int $positionY, ?array $crop, string $moderationStatus, ?int $uploadedBy, string $provenance = 'unknown', ?array $generationMeta = null): EventMedia
    {
        if (! in_array($mediaType, EventMedia::TYPES, true)) {
            throw new \InvalidArgumentException('Unsupported event media type.');
        }
        if ($event->mediaItems()->where('media_type', $mediaType)->count() >= ($mediaType === 'gallery' ? 12 : 8)) {
            throw new \InvalidArgumentException('This event has reached its image limit for that category.');
        }
        $altText = trim($altText);
        if (mb_strlen($altText) < 2) {
            throw new \InvalidArgumentException('Describe the photo for people who cannot see it (alt text).');
        }
        $stored = $this->media->storeImage($file, $event->organizer_id, 'event-media');
        try {
            $variants = $this->media->createVariants($stored['path'], $event->organizer_id, 'event-media', $crop);
        } catch (\Throwable $e) {
            $this->media->delete($stored['path']);
            throw $e;
        }

        return $event->mediaItems()->create([
            'media_type' => $mediaType,
            'original_path' => $stored['path'],
            // The older single-path columns point at the WebP variants; `variants` holds every size and format.
            'thumbnail_path' => $variants['medium']['webp'],
            'small_thumbnail_path' => $variants['small']['webp'],
            'medium_thumbnail_path' => $variants['medium']['webp'],
            'large_thumbnail_path' => $variants['large']['webp'],
            'variants' => $variants,
            'uploaded_by' => $uploadedBy,
            'moderation_status' => $moderationStatus,
            'provenance' => array_key_exists($provenance, EventMedia::PROVENANCE) ? $provenance : 'unknown',
            'generation_meta' => $generationMeta,
            'mime_type' => $stored['mime'],
            'size_bytes' => $stored['size'],
            'width' => $stored['width'],
            'height' => $stored['height'],
            'alt_text' => $altText,
            'position_x' => max(0, min(100, $positionX)),
            'position_y' => max(0, min(100, $positionY)),
            'sort_order' => (int) $event->mediaItems()->where('media_type', $mediaType)->max('sort_order') + 1,
            'crop_x' => $crop['x'] ?? null,
            'crop_y' => $crop['y'] ?? null,
            'crop_width' => $crop['width'] ?? null,
            'crop_height' => $crop['height'] ?? null,
        ]);
    }

    /** Deletes every stored file behind an event media row (original, sized copies and variants). */
    private function deleteEventMediaFiles(EventMedia $media): void
    {
        $this->media->delete($media->original_path);
        $this->media->delete($media->thumbnail_path);
        $this->media->delete($media->small_thumbnail_path);
        $this->media->delete($media->medium_thumbnail_path);
        $this->media->delete($media->large_thumbnail_path);
        $this->media->deleteVariants($media->variants);
    }

    /** Changes a photo's alt text and focal point; the stored files are untouched. */
    public function updateEventMedia(User $user, string $eventId, string $mediaId, string $altText, int $positionX, int $positionY): Event
    {
        $event = $this->events->find($user, $eventId);
        $media = $event->mediaItems()->whereKey($mediaId)->firstOrFail();
        $altText = trim($altText);
        if (mb_strlen($altText) < 2) {
            throw new \InvalidArgumentException('Describe the photo for people who cannot see it (alt text).');
        }
        $media->fill([
            'alt_text' => mb_substr($altText, 0, 250),
            'position_x' => max(0, min(100, $positionX)),
            'position_y' => max(0, min(100, $positionY)),
        ])->save();
        $this->audit($user, 'event_media_updated', 'event_media', $media->id, "Photo details changed on '{$event->title}'.");

        return $this->events->find($user, $eventId);
    }

    public function removeEventMedia(User $user, string $eventId, string $mediaId): Event
    {
        $event = $this->events->find($user, $eventId);
        $media = $event->mediaItems()->whereKey($mediaId)->firstOrFail();
        $this->deleteEventMediaFiles($media);
        $media->delete();
        $this->audit($user, 'event_media_removed', 'event_media', $mediaId, "{$media->media_type} image removed from '{$event->title}'.");

        return $this->events->find($user, $eventId);
    }

    public function uploadMenuPhoto(User $user, string $eventId, string $itemId, UploadedFile $file, ?string $altText = null): Event
    {
        $event = $this->events->find($user, $eventId);
        $item = $this->findMenuItem($event, $itemId);
        $stored = $this->media->storeImage($file, $event->organizer_id, 'menu');
        try {
            $variants = $this->media->createVariants($stored['path'], $event->organizer_id, 'menu');
        } catch (\Throwable $e) {
            $this->media->delete($stored['path']);
            throw $e;
        }
        $previous = $item->image_path;
        $previousVariants = $item->image_variants;

        $item->image_path = $stored['path'];
        // Version the URL so browsers fetch the new photo instead of a cached one
        $item->image_url = "/api/v1/media/menu/{$item->id}/photo?v=".substr(sha1($stored['path']), 0, 10);
        $item->image_variants = $variants;
        $item->image_width = min(65535, $stored['width']);
        $item->image_height = min(65535, $stored['height']);
        $item->image_moderation_status = 'approved';
        if ($altText !== null && trim($altText) !== '') {
            $item->image_alt_text = mb_substr(trim($altText), 0, 250);
        }
        $item->save();
        $this->media->delete($previous);
        $this->media->deleteVariants($previousVariants);

        $this->audit($user, 'menu_photo_uploaded', 'menu_items', $item->id, "Photo uploaded for '{$item->name}' on '{$event->title}'.");

        return $this->events->find($user, $eventId);
    }

    /** Removes an item's uploaded photo (and the stored file); the card then shows no photo. */
    public function removeMenuPhoto(User $user, string $eventId, string $itemId): Event
    {
        $event = $this->events->find($user, $eventId);
        $item = $this->findMenuItem($event, $itemId);
        $previous = $item->image_path;
        $previousVariants = $item->image_variants;
        $item->fill(['image_path' => null, 'image_url' => null, 'image_variants' => null, 'image_width' => null, 'image_height' => null,
            'image_is_illustrative' => false, 'image_position' => null])->save();
        $this->media->delete($previous);
        $this->media->deleteVariants($previousVariants);
        $this->audit($user, 'menu_photo_removed', 'menu_items', $item->id, "Photo removed from '{$item->name}' on '{$event->title}'.");

        return $this->events->find($user, $eventId);
    }

    private function findMenuItem(Event $event, string $itemId): MenuItem
    {
        $item = MenuItem::withoutGlobalScopes()->where('event_id', $event->id)->whereKey($itemId)->first();
        if (! $item) {
            throw (new ModelNotFoundException('Menu item not found.'))->setModel(MenuItem::class);
        }

        return $item;
    }

    private function audit(User $user, string $action, string $entity, string $targetId, string $details): void
    {
        SecurityAuditLog::create([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'actor_role' => $user->getActiveRole()->value,
            'action' => $action,
            'target_entity' => $entity,
            'target_id' => $targetId,
            'ip_address' => request()->ip() ?? '127.0.0.1',
            'user_agent' => request()->userAgent() ?? 'api',
            'details' => $details,
            'is_pii_access' => false,
            'created_at' => now(),
        ]);
    }
}
