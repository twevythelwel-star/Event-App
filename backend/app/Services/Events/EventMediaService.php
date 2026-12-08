<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Models\Event;
use App\Models\EventMedia;
use App\Models\MenuItem;
use App\Models\SecurityAuditLog;
use App\Models\User;
use App\Services\EventManagementService;
use App\Services\MediaStorageService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/**
 * Event media management: flyers, gallery photos and menu item photos.
 *
 * Extracted from EventManagementService — same authorization boundary (every lookup goes
 * through EventManagementService::findEvent, scoped to organizers the user may manage)
 * and the same audit trail. Store/variant/delete work is delegated to MediaStorageService.
 */
class EventMediaService
{
    public function __construct(
        protected EventManagementService $events,
        protected MediaStorageService $media,
    ) {}

    public function uploadFlyer(User $user, string $eventId, UploadedFile $file, ?string $altText = null, int $positionX = 50, int $positionY = 50, ?array $crop = null): Event
    {
        $event = $this->events->findEvent($user, $eventId);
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
            'flyer_moderation_status' => 'approved',
            'flyer_mime_type' => $stored['mime'],
            'flyer_size_bytes' => $stored['size'],
            'flyer_width' => $stored['width'],
            'flyer_height' => $stored['height'],
            'flyer_alt_text' => $altText ?: ($event->title.' event flyer'),
            'flyer_position_x' => max(0, min(100, $positionX)),
            'flyer_position_y' => max(0, min(100, $positionY)),
            'is_flyer_public' => $event->status === 'published',
        ])->save();

        // Clean up previous files
        $this->media->delete($previous);
        $this->media->delete($previousThumbnail);
        $this->media->deleteVariants($previousVariants);

        $this->audit($user, 'event_flyer_uploaded', 'events', $event->id, "Flyer uploaded for '{$event->title}' ({$stored['width']}x{$stored['height']}, {$stored['size']} bytes).");

        return $this->events->findEvent($user, $eventId);
    }

    public function removeFlyer(User $user, string $eventId): Event
    {
        $event = $this->events->findEvent($user, $eventId);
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
        ])->save();
        $this->media->delete($previous);
        $this->media->delete($previousThumbnail);
        $this->media->deleteVariants($previousVariants);

        $this->audit($user, 'event_flyer_removed', 'events', $event->id, "Flyer removed from '{$event->title}'.");

        return $this->events->findEvent($user, $eventId);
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
        $event = $this->events->findEvent($user, $eventId);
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

        $media = $event->mediaItems()->create([
            'media_type' => $mediaType,
            'original_path' => $stored['path'],
            // The older single-path columns point at the WebP variants; `variants` holds every size and format.
            'thumbnail_path' => $variants['medium']['webp'],
            'small_thumbnail_path' => $variants['small']['webp'],
            'medium_thumbnail_path' => $variants['medium']['webp'],
            'large_thumbnail_path' => $variants['large']['webp'],
            'variants' => $variants,
            'uploaded_by' => $user->id,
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
        $this->audit($user, 'event_media_uploaded', 'event_media', $media->id, "{$mediaType} image uploaded for '{$event->title}' ({$stored['width']}x{$stored['height']}).");

        return $this->events->findEvent($user, $eventId);
    }

    /** Changes a photo's alt text and focal point; the stored files are untouched. */
    public function updateEventMedia(User $user, string $eventId, string $mediaId, string $altText, int $positionX, int $positionY): Event
    {
        $event = $this->events->findEvent($user, $eventId);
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

        return $this->events->findEvent($user, $eventId);
    }

    public function removeEventMedia(User $user, string $eventId, string $mediaId): Event
    {
        $event = $this->events->findEvent($user, $eventId);
        $media = $event->mediaItems()->whereKey($mediaId)->firstOrFail();
        $this->media->delete($media->original_path);
        $this->media->delete($media->thumbnail_path);
        $this->media->delete($media->small_thumbnail_path);
        $this->media->delete($media->medium_thumbnail_path);
        $this->media->delete($media->large_thumbnail_path);
        $this->media->deleteVariants($media->variants);
        $media->delete();
        $this->audit($user, 'event_media_removed', 'event_media', $mediaId, "{$media->media_type} image removed from '{$event->title}'.");

        return $this->events->findEvent($user, $eventId);
    }

    public function uploadMenuPhoto(User $user, string $eventId, string $itemId, UploadedFile $file, ?string $altText = null): Event
    {
        $event = $this->events->findEvent($user, $eventId);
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

        return $this->events->findEvent($user, $eventId);
    }

    /** Removes an item's uploaded photo (and the stored file); the card then shows no photo. */
    public function removeMenuPhoto(User $user, string $eventId, string $itemId): Event
    {
        $event = $this->events->findEvent($user, $eventId);
        $item = $this->findMenuItem($event, $itemId);
        $previous = $item->image_path;
        $previousVariants = $item->image_variants;
        $item->fill(['image_path' => null, 'image_url' => null, 'image_variants' => null, 'image_width' => null, 'image_height' => null,
            'image_is_illustrative' => false, 'image_position' => null])->save();
        $this->media->delete($previous);
        $this->media->deleteVariants($previousVariants);
        $this->audit($user, 'menu_photo_removed', 'menu_items', $item->id, "Photo removed from '{$item->name}' on '{$event->title}'.");

        return $this->events->findEvent($user, $eventId);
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
