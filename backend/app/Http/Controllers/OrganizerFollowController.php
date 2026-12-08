<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Organizer;
use App\Models\OrganizerFollow;
use App\Services\AuditLogService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Follow/unfollow an organizer. One follow per user per organizer. */
class OrganizerFollowController extends Controller
{
    public function toggle(Request $request, string $organizer): RedirectResponse
    {
        $organizerModel = Organizer::findOrFail($organizer);
        $user = $request->user();

        $existing = OrganizerFollow::where('user_id', $user->id)->where('organizer_id', $organizerModel->id)->first();
        if ($existing) {
            $existing->delete();
            $message = "You will no longer hear about new events from {$organizerModel->name}.";
        } else {
            OrganizerFollow::create(['user_id' => $user->id, 'organizer_id' => $organizerModel->id]);
            $message = "Following {$organizerModel->name} — you'll be emailed when they publish a new event.";
        }

        AuditLogService::log(
            action: $existing ? 'organizer_unfollowed' : 'organizer_followed',
            targetEntity: 'organizers',
            targetId: (string) $organizerModel->id,
            details: "User {$user->email} ".($existing ? 'unfollowed' : 'followed')." organizer {$organizerModel->name}.",
            actor: $user
        );

        return redirect()->back()->with('status', $message);
    }
}
