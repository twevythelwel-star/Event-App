<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\AccountType;
use App\Http\Requests\ChangePasswordRequest;
use App\Models\Event;
use App\Models\OrganizerUser;
use App\Models\User;
use App\Services\AuditLogService;
use App\Traits\RespondsToSettingsPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Settings → Security and Privacy: changing the password, signing out other devices, and closing the account.
 */
class AccountSecurityController extends Controller
{
    use RespondsToSettingsPage;

    /**
     * Change user password.
     */
    public function updatePassword(ChangePasswordRequest $request): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        $validated = $request->validated();

        if (! Hash::check($validated['current_password'], (string) $user->password)) {
            if ($request->wantsJson()) {
                return response()->json(['error' => 'Current password does not match.'], 422);
            }

            return redirect(route('settings.show').'#security')->withErrors(['current_password' => 'Your current password is not correct.']);
        }

        $user->password = Hash::make($validated['new_password']);
        $user->save();

        // A new password must not leave old sessions alive on other devices.
        self::revokeSessionsExceptCurrent($request, $user);

        AuditLogService::log(
            action: 'password_rotated',
            targetEntity: 'users',
            targetId: (string) $user->id,
            details: "User {$user->email} rotated password and signed out other sessions.",
            actor: $user
        );

        return $this->respond($request, 'Your password was changed and other devices were signed out.', [], '#security');
    }

    /**
     * Sign out every session except this one ("sign out other devices").
     */
    public function revokeOtherSessions(Request $request): JsonResponse|RedirectResponse
    {
        $count = self::revokeSessionsExceptCurrent($request, $request->user());

        AuditLogService::log(
            action: 'sessions_revoked',
            targetEntity: 'users',
            targetId: (string) $request->user()->id,
            details: "User signed out {$count} other session(s).",
            actor: $request->user()
        );

        return $this->respond($request, $count > 0
            ? "Signed out {$count} other session".($count === 1 ? '' : 's').'.'
            : 'There were no other sessions to sign out.', [], '#security');
    }

    /**
     * Self-service account closure. Refused for administrators and for hosts whose
     * organizers still have published upcoming events — closing then would strand
     * ticket holders. The account is deactivated (not deleted): orders, tickets and
     * audit history are preserved as required records.
     */
    public function deactivateAccount(Request $request): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        $data = $request->validate(['confirm' => ['required', 'string']]);

        if ($data['confirm'] !== 'DELETE') {
            return $this->respondError($request, 'Type DELETE exactly to confirm account closure.');
        }

        if ($user->hasRole(AccountType::SYSTEM_ADMIN) || $user->hasRole(AccountType::ADMINISTRATOR)) {
            return $this->respondError($request, 'Administrator accounts are closed through the platform admin process, not self-service.');
        }

        // Hosts with live events cannot vanish: attendees hold tickets and pending orders.
        $organizerIds = OrganizerUser::where('user_id', $user->id)->where('is_active', true)->pluck('organizer_id');
        $hasLiveEvents = $organizerIds->isNotEmpty() && Event::withoutGlobalScopes()
            ->whereIn('organizer_id', $organizerIds)
            ->where('status', 'published')
            ->where(function ($q) {
                $q->whereNull('ends_at')->orWhere('ends_at', '>=', now());
            })->exists();
        if ($hasLiveEvents) {
            return $this->respondError($request, 'You still have published events with attendees. Cancel or complete them before closing your account.');
        }

        $user->status = 'deactivated';
        $user->save();

        AuditLogService::log(
            action: 'account_deactivated',
            targetEntity: 'users',
            targetId: (string) $user->id,
            details: "User {$user->email} deactivated their own account.",
            actor: $user
        );

        auth()->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('status', 'Your account has been closed. You can contact support to reactivate it.');
    }

    /** Delete every session row for the user except the current one. Returns rows removed. */
    private static function revokeSessionsExceptCurrent(Request $request, User $user): int
    {
        try {
            return DB::table('sessions')
                ->where('user_id', $user->id)
                ->where('id', '!=', $request->session()->getId())
                ->delete();
        } catch (\Throwable) {
            return 0; // non-database session drivers have no rows to revoke
        }
    }
}
