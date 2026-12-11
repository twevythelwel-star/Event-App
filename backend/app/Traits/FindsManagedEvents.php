<?php

declare(strict_types=1);

namespace App\Traits;

use App\Models\Event;
use App\Services\Events\ManageableEvents;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;

/**
 * The authorization boundary of the host's event screens: an event is reachable only when the signed-in user may
 * manage it (their organizer's event, or any event for a System Administrator, ManageableEvents). Anyone else gets
 * "not found", the same as for an event that does not exist.
 */
trait FindsManagedEvents
{
    protected function managedEvent(Request $request, string $id): Event
    {
        $user = $request->user();
        if (! $user) {
            abort(404);
        }

        return app(ManageableEvents::class)->find($user, $id);
    }

    protected function canManageEvent(Request $request, Event $event): bool
    {
        if (! $request->user()) {
            return false;
        }

        try {
            $this->managedEvent($request, (string) $event->id);

            return true;
        } catch (ModelNotFoundException) {
            return false;
        }
    }
}
