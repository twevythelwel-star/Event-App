<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\UploadFlyerRequest;
use App\Services\Events\EventMediaService;
use App\Services\Events\FlyerUpload;
use App\Traits\FindsManagedEvents;
use Illuminate\Http\Request;

/**
 * An event's promotional flyer: upload (through FlyerUpload) and removal, for events the user manages.
 */
class EventFlyerController extends Controller
{
    use FindsManagedEvents;

    /**
     * Upload an event flyer with tenant-scoped isolation.
     */
    public function uploadFlyer(UploadFlyerRequest $request, string $id): mixed
    {
        $event = $this->managedEvent($request, $id);
        $problem = app(FlyerUpload::class)->store($request, $event);
        $event->refresh();

        if ($request->wantsJson()) {
            return $problem !== null
                ? response()->json(['success' => false, 'error' => $problem], 422)
                : response()->json([
                    'success' => true,
                    'message' => 'Flyer uploaded successfully',
                    'flyer_path' => $event->flyer_path,
                    'flyer_url' => $event->display_image_url,
                    'event' => $event,
                ]);
        }

        return $problem !== null ? back()->with('error', $problem) : back()->with('status', 'Flyer uploaded successfully.');
    }

    /**
     * Remove the promotional flyer from the event.
     */
    public function removeFlyer(Request $request, string $id): mixed
    {
        $event = $this->managedEvent($request, $id);
        // The same removal as the API: the original and every variant are deleted, and the change is audited.
        $event = app(EventMediaService::class)->removeFlyer($request->user(), $event->id);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Flyer removed successfully',
                'event' => $event,
            ]);
        }

        return back()->with('status', 'Flyer removed successfully.');
    }

    /** The host approves or rejects a flyer that was attached for their event and is awaiting review. */
    public function review(Request $request, string $id): mixed
    {
        $data = $request->validate(['decision' => ['required', 'in:approve,reject']]);
        try {
            app(EventMediaService::class)->reviewFlyer($request->user(), $id, $data['decision']);
        } catch (\Throwable) {
            return back()->with('error', 'That flyer could not be reviewed.');
        }

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'message' => 'Flyer reviewed.']);
        }

        return back()->with('status', $data['decision'] === 'approve'
            ? 'Flyer approved. It is now your event\'s cover image.'
            : 'Flyer rejected and removed.');
    }
}
