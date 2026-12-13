<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\EventMedia;
use App\Models\EventPerformer;
use App\Models\EventSponsor;
use App\Models\LibraryPhoto;
use App\Models\MenuItem;
use App\Models\Organizer;
use App\Models\RestaurantMenuItem;
use App\Models\RestaurantPhoto;
use App\Services\EventManagementService;
use App\Services\MediaStorageService;
use App\Support\AdminAuthorization;
use App\Support\GeneratedFlyer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves uploaded flyers and menu photos from private storage.
 *
 * Anyone may see images of published events; images of draft, unpublished or cancelled events are only
 * served to accounts that can manage that event. Everything else is a plain 404 so unpublished events
 * cannot be discovered by probing ids.
 */
class MediaController extends Controller
{
    public function __construct(
        protected EventManagementService $events
    ) {}

    public function flyer(Request $request, string $eventId): Response
    {
        $event = Event::withoutGlobalScopes()->find($eventId);
        if (! $event || ! MediaStorageService::isStoredPath($event->flyer_path) || ! $this->canView($request, $event, ! $event->flyerIsPublic())) {
            abort(404);
        }

        [$path, $mime] = $this->pick($request, $event->flyer_variants, $event->flyer_path, $event->flyer_mime_type, $event->flyer_thumbnail_path);

        if (! Storage::disk(MediaStorageService::diskName())->exists($path)) {
            return response(GeneratedFlyer::svg($event), 200, [
                'Content-Type' => 'image/svg+xml',
                'X-Content-Type-Options' => 'nosniff',
                'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'",
                'Cache-Control' => 'private, no-store',
            ]);
        }

        return $this->serve($path, $mime, $this->isPublic($event, ! $event->flyerIsPublic()));
    }

    public function menuPhoto(Request $request, string $itemId): Response
    {
        $item = MenuItem::withoutGlobalScopes()->whereNull('deleted_at')->find($itemId);
        $event = $item?->event_id ? Event::withoutGlobalScopes()->find($item->event_id) : null;
        if (! $item || ! $event || ! MediaStorageService::isStoredPath($item->image_path) || ! $this->canView($request, $event, $item->imageIsHidden())) {
            abort(404);
        }

        [$path, $mime] = $this->pick($request, $item->image_variants, $item->image_path, null, null);

        return $this->serve($path, $mime, $this->isPublic($event, $item->imageIsHidden()));
    }

    public function eventMedia(Request $request, string $mediaId): Response
    {
        $media = EventMedia::find($mediaId);
        $event = $media?->event_id ? Event::withoutGlobalScopes()->find($media->event_id) : null;
        if (! $media || ! $event || ! $this->canView($request, $event, ! $media->publiclyVisible())) {
            abort(404);
        }

        // Uploaded before formats were recorded: the single-path WebP columns stand in for the variant map.
        $variants = $media->variants ?: array_filter([
            'small' => $media->small_thumbnail_path ? ['webp' => $media->small_thumbnail_path] : null,
            'medium' => ($media->medium_thumbnail_path ?? $media->thumbnail_path) ? ['webp' => $media->medium_thumbnail_path ?? $media->thumbnail_path] : null,
            'large' => ($media->large_thumbnail_path ?? $media->thumbnail_path) ? ['webp' => $media->large_thumbnail_path ?? $media->thumbnail_path] : null,
        ]);
        [$path, $mime] = $this->pick($request, $variants, $media->original_path, $media->mime_type, $media->thumbnail_path);

        return $this->serve($path, $mime, $this->isPublic($event, ! $media->publiclyVisible()));
    }

    public function sponsorLogo(Request $request, string $sponsorId): Response
    {
        $sponsor = EventSponsor::find($sponsorId);
        $event = $sponsor ? Event::withoutGlobalScopes()->find($sponsor->event_id) : null;
        if (! $sponsor || ! $event || ! MediaStorageService::isStoredPath($sponsor->logo_path) || ! $this->canView($request, $event)) {
            abort(404);
        }
        [$path, $mime] = $this->pick($request, $sponsor->logo_variants, $sponsor->logo_path, null, null);

        return $this->serve($path, $mime, $this->isPublic($event, false));
    }

    public function performerPhoto(Request $request, string $performerId): Response
    {
        $performer = EventPerformer::find($performerId);
        $event = $performer ? Event::withoutGlobalScopes()->find($performer->event_id) : null;
        if (! $performer || ! $event || ! MediaStorageService::isStoredPath($performer->photo_path) || ! $this->canView($request, $event)) {
            abort(404);
        }
        [$path, $mime] = $this->pick($request, $performer->photo_variants, $performer->photo_path, null, null);

        return $this->serve($path, $mime, $this->isPublic($event, false));
    }

    /**
     * A restaurant gallery photo: public while the profile is published and the organizer is active;
     * managers of the organizer can always see it (e.g. while the profile is a draft).
     */
    public function restaurantPhoto(Request $request, string $photoId): Response
    {
        $photo = RestaurantPhoto::find($photoId);
        if (! $photo || ! $photo->is_active || ! MediaStorageService::isStoredPath($photo->path)) {
            abort(404);
        }
        $organizer = $photo->organizer;
        $public = $organizer?->status === 'active' && $organizer->restaurantProfile?->is_published !== false;
        if (! $public && ! $this->canManageOrganizer($request, $organizer)) {
            abort(404);
        }
        [$path, $mime] = $this->pick($request, $photo->variants, $photo->path, $photo->mime_type, null);

        return $this->serve($path, $mime, $public);
    }

    /** A photo on a restaurant menu item, under the same visibility rules as gallery photos. */
    public function restaurantMenuPhoto(Request $request, string $itemId): Response
    {
        $item = RestaurantMenuItem::find($itemId);
        if (! $item || ! $item->is_active || ! MediaStorageService::isStoredPath($item->photo_path)) {
            abort(404);
        }
        $organizer = $item->organizer;
        $public = $organizer?->status === 'active' && $organizer->restaurantProfile?->is_published !== false;
        if (! $public && ! $this->canManageOrganizer($request, $organizer)) {
            abort(404);
        }
        [$path, $mime] = $this->pick($request, $item->photo_variants, $item->photo_path, null, null);

        return $this->serve($path, $mime, $public);
    }

    /** Whether the signed-in user may manage this organizer's records. */
    private function canManageOrganizer(Request $request, ?Organizer $organizer): bool
    {
        $user = $request->user();
        if ($user === null || $organizer === null) {
            return false;
        }

        $ids = $this->events->manageableOrganizerIds($user);

        return $ids === null || $ids->contains((string) $organizer->id);
    }

    /**
     * The file for ?variant=small|medium|large|thumbnail and ?format=webp|avif; anything else is the original.
     * A missing format falls back to WebP, and a missing size to the original, so a link never breaks.
     *
     * @return array{0: string, 1: ?string} path and MIME type
     */
    /**
     * A photo from the event photography library: public once approved (with its rights covered); before that only
     * the administrators who manage the library may see it, to review it.
     */
    public function libraryPhoto(Request $request, string $photoId): Response
    {
        $photo = LibraryPhoto::find($photoId);
        if (! $photo || ! MediaStorageService::isStoredPath($photo->path)) {
            abort(404);
        }
        $public = $photo->isUsable();
        if (! $public && ! ($request->user()?->can(AdminAuthorization::PHOTO_LIBRARY_MANAGE))) {
            abort(404);
        }
        [$path, $mime] = $this->pick($request, $photo->variants, $photo->path, $photo->mime, null);

        return $this->serve($path, $mime, $public);
    }

    private function pick(Request $request, ?array $variants, string $original, ?string $originalMime, ?string $thumbnail): array
    {
        $variant = (string) $request->query('variant', 'original');
        if ($variant === 'thumbnail') {
            $variant = 'medium';
        }
        if (! array_key_exists($variant, MediaStorageService::SIZES)) {
            return [$original, $originalMime];
        }
        $format = $request->query('format') === 'avif' ? 'avif' : 'webp';
        $disk = Storage::disk(MediaStorageService::diskName());
        $candidates = array_filter([
            $variants[$variant][$format] ?? null,
            $variants[$variant]['webp'] ?? null,
            $variant === 'medium' ? $thumbnail : null,
        ]);
        foreach ($candidates as $path) {
            if (is_string($path) && $disk->exists($path)) {
                return [$path, str_ends_with($path, '.avif') ? 'image/avif' : 'image/webp'];
            }
        }

        return [$original, $originalMime];
    }

    /**
     * Published events' images are public. Unpublished events' images, and images an administrator hid, are only
     * served to accounts that manage the event (and administrators), so they can still see what was taken down.
     */
    private function canView(Request $request, Event $event, bool $hidden = false): bool
    {
        if ($event->status === 'published' && ! $hidden) {
            return true;
        }

        $user = $request->user();
        if ($user === null) {
            return false;
        }

        // The event's managers, and administrators allowed to oversee it (so they can review what they moderate).
        return $this->events->eventsQuery($user)->whereKey($event->id)->exists()
            || Gate::forUser($user)->allows(AdminAuthorization::EVENT_VIEW, $event);
    }

    private function isPublic(Event $event, bool $hidden): bool
    {
        return $event->status === 'published' && ! $hidden;
    }

    private function serve(string $path, ?string $mime, bool $isPublic): Response
    {
        $disk = Storage::disk(MediaStorageService::diskName());
        if (! $disk->exists($path)) {
            abort(404);
        }

        // Unpublished or hidden images must never be stored by a browser or CDN. A public image whose link carries the
        // version of its stored file (?v=, as every page link does) never changes at that URL, so a CDN in front of
        // the application may keep it for a year; an unversioned link is cached briefly (config/media.php).
        $versioned = request()->filled('v');
        $cache = ! $isPublic ? 'private, no-store'
            : ($versioned ? 'public, max-age='.(int) config('media.public_max_age', 31536000).', immutable'
                : 'public, max-age='.(int) config('media.unversioned_max_age', 300));

        return $disk->response($path, null, [
            'Content-Type' => $mime ?: $disk->mimeType($path),
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'",
            'Cache-Control' => $cache,
        ]);
    }
}
