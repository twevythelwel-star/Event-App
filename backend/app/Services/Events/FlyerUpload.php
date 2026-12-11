<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Models\Event;
use Illuminate\Http\Request;

/**
 * Stores the request's flyer through the media service: checked, re-encoded (dropping EXIF and anything
 * appended), kept as the untouched original plus responsive variants, on the private disk under the event's
 * organizer. The host's alt text, focal point and optional crop (percent) come from the same form.
 * Used by the event form (create and edit) and the flyer upload endpoint.
 */
final class FlyerUpload
{
    public function __construct(private readonly EventMediaService $media) {}

    /** @return string|null why the flyer could not be used, or null when it was stored (or none was sent) */
    public function store(Request $request, Event $event): ?string
    {
        if (! $request->hasFile('flyer')) {
            return null;
        }
        $crop = null;
        $cropFields = ['x' => 'flyer_crop_x', 'y' => 'flyer_crop_y', 'width' => 'flyer_crop_width', 'height' => 'flyer_crop_height'];
        if (collect($cropFields)->every(fn ($field) => is_numeric($request->input($field)))) {
            $crop = array_map(fn ($field) => max(0, min(100, (int) $request->input($field))), $cropFields);
            if ($crop['width'] < 10 || $crop['height'] < 10 || ($crop['x'] === 0 && $crop['y'] === 0 && $crop['width'] === 100 && $crop['height'] === 100)) {
                $crop = null;
            }
        }

        try {
            $this->media->uploadFlyer(
                $request->user(), $event->id, $request->file('flyer'),
                $request->input('flyer_alt_text') ?: $event->flyer_alt_text,
                (int) ($request->input('flyer_position_x', $event->flyer_position_x ?? 50)),
                (int) ($request->input('flyer_position_y', $event->flyer_position_y ?? 50)),
                $crop,
            );
        } catch (\InvalidArgumentException $e) {
            return $e->getMessage();
        }

        return null;
    }
}
