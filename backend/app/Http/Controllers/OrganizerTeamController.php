<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\AccountType;
use App\Enums\TenantRole;
use App\Models\Organizer;
use App\Models\OrganizerUser;
use App\Models\User;
use App\Models\UserRole;
use App\Services\AuditLogService;
use App\Services\Organizers\OwnedOrganizer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Persistent Organizer Team & Co-Host workspace memberships.
 *
 * Complements temporary event-day Staff Claim Codes with standing organizer roles
 * (Co-Host / Event Owner, Event Supervisor, Payment Verifier, Ticket Checker, Food Station Worker).
 */
class OrganizerTeamController extends Controller
{
    /** Stored when no default station is chosen (organizer_users.station_assignment is NOT NULL, default 'all'). */
    public const ALL_STATIONS = 'all';

    /** @return array<string, string> */
    public static function assignableRoles(): array
    {
        return [
            TenantRole::EVENT_OWNER->value => 'Co-Host / Organizer Owner (full access)',
            TenantRole::EVENT_SUPERVISOR->value => 'Event Supervisor (staff, gates, cash & kitchen)',
            TenantRole::PAYMENT_VERIFIER->value => 'Finance & Payment Verifier (transfers & cash)',
            TenantRole::TICKET_CHECKER->value => 'Gate Ticket Checker',
            TenantRole::FOOD_STATION_WORKER->value => 'Food Station Coordinator',
        ];
    }

    public function store(Request $request): RedirectResponse
    {
        $organizer = $this->ownedOrganizer($request->user());

        $data = $request->validate([
            'email' => ['required', 'email', 'max:190'],
            'role' => ['required', Rule::in(array_keys(self::assignableRoles()))],
            'station_assignment' => ['nullable', 'string', 'max:120'],
        ]);

        $email = strtolower(trim((string) $data['email']));
        $targetUser = User::whereRaw('LOWER(email) = ?', [$email])->first();
        if (! $targetUser || $targetUser->status === 'deactivated') {
            return redirect(route('settings.show').'#team')
                ->withErrors(['team_email' => 'No active EventBite account was found for '.$email.'. Ask them to create a free account first.']);
        }

        $role = TenantRole::from((string) $data['role']);
        $station = trim((string) ($data['station_assignment'] ?? '')) ?: self::ALL_STATIONS;

        $member = DB::transaction(function () use ($organizer, $targetUser, $role, $station, $request): OrganizerUser {
            $organizer = $this->lockOrganizerForTeamMutation($organizer);
            $member = OrganizerUser::updateOrCreate(
                [
                    'organizer_id' => $organizer->id,
                    'user_id' => $targetUser->id,
                ],
                [
                    'role' => $role->value,
                    'station_assignment' => $station,
                    'is_active' => true,
                ]
            );

            // Staff roles are scoped by the organizer membership itself; only an owner needs the host account type.
            if ($role === TenantRole::EVENT_OWNER) {
                UserRole::firstOrCreate([
                    'user_id' => $targetUser->id,
                    'role' => AccountType::EVENT_HOST->value,
                ]);
            }

            AuditLogService::log(
                action: 'organizer_team_member_added',
                targetEntity: 'organizer_users',
                targetId: (string) $member->id,
                details: "Added {$targetUser->email} to organizer '{$organizer->name}' as {$role->value}.",
                actor: $request->user(),
                organizerId: (string) $organizer->id,
            );

            return $member;
        });

        return redirect(route('settings.show').'#team')
            ->with('status', "{$targetUser->name} ({$targetUser->email}) now has {$role->label()} access on {$organizer->name}.");
    }

    public function update(Request $request, OrganizerUser $member): RedirectResponse
    {
        $organizer = $this->ownedOrganizer($request->user());
        abort_unless((string) $member->organizer_id === (string) $organizer->id, 404);

        $data = $request->validate([
            'role' => ['required', Rule::in(array_keys(self::assignableRoles()))],
            'station_assignment' => ['nullable', 'string', 'max:120'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        return DB::transaction(function () use ($request, $organizer, $member, $data): RedirectResponse {
            $organizer = $this->lockOrganizerForTeamMutation($organizer);
            $member = OrganizerUser::where('organizer_id', $organizer->id)->lockForUpdate()->findOrFail($member->id);
            $newRole = TenantRole::from((string) $data['role']);
            $newActive = $request->has('is_active') ? $request->boolean('is_active') : (bool) $member->is_active;

            if ($member->role === TenantRole::EVENT_OWNER && ($newRole !== TenantRole::EVENT_OWNER || ! $newActive)
                && $this->activeOwnerCount($organizer) <= 1) {
                return redirect(route('settings.show').'#team')
                    ->withErrors(['team_email' => 'An organizer must keep at least one active Owner / Co-Host.']);
            }

            $member->fill([
                'role' => $newRole->value,
                'station_assignment' => trim((string) ($data['station_assignment'] ?? '')) ?: self::ALL_STATIONS,
                'is_active' => $newActive,
            ])->save();

            if ($newActive && $newRole === TenantRole::EVENT_OWNER) {
                UserRole::firstOrCreate([
                    'user_id' => $member->user_id,
                    'role' => AccountType::EVENT_HOST->value,
                ]);
            }

            AuditLogService::log(
                action: 'organizer_team_member_updated',
                targetEntity: 'organizer_users',
                targetId: (string) $member->id,
                details: "Updated team member #{$member->user_id} on '{$organizer->name}' to role={$newRole->value}, active=".($newActive ? 'true' : 'false').'.',
                actor: $request->user(),
                organizerId: (string) $organizer->id,
            );

            return redirect(route('settings.show').'#team')
                ->with('status', 'Team member permissions updated.');
        });
    }

    public function destroy(Request $request, OrganizerUser $member): RedirectResponse
    {
        $organizer = $this->ownedOrganizer($request->user());
        abort_unless((string) $member->organizer_id === (string) $organizer->id, 404);

        return DB::transaction(function () use ($request, $organizer, $member): RedirectResponse {
            $organizer = $this->lockOrganizerForTeamMutation($organizer);
            $member = OrganizerUser::where('organizer_id', $organizer->id)->lockForUpdate()->findOrFail($member->id);
            if ($member->role === TenantRole::EVENT_OWNER && $member->is_active && $this->activeOwnerCount($organizer) <= 1) {
                return redirect(route('settings.show').'#team')
                    ->withErrors(['team_email' => 'You cannot remove the last active Owner / Co-Host from an organizer.']);
            }

            $email = $member->user->email ?? ('user #'.$member->user_id);
            $memberId = (string) $member->id;
            $member->delete();

            AuditLogService::log(
                action: 'organizer_team_member_removed',
                targetEntity: 'organizer_users',
                targetId: $memberId,
                details: "Removed {$email} from organizer '{$organizer->name}'.",
                actor: $request->user(),
                organizerId: (string) $organizer->id,
            );

            return redirect(route('settings.show').'#team')
                ->with('status', "Removed {$email} from {$organizer->name}.");
        });
    }

    private function activeOwnerCount(Organizer $organizer): int
    {
        return OrganizerUser::where('organizer_id', $organizer->id)
            ->where('role', TenantRole::EVENT_OWNER->value)
            ->where('is_active', true)
            ->count();
    }

    private function lockOrganizerForTeamMutation(Organizer $organizer): Organizer
    {
        return Organizer::whereKey($organizer->id)->lockForUpdate()->firstOrFail();
    }

    private function ownedOrganizer(?User $user): Organizer
    {
        abort_unless($user?->hasRole(AccountType::EVENT_HOST), 403);

        $organizerId = OwnedOrganizer::idFor($user);

        abort_if($organizerId === null, 403, 'Only an organizer owner can manage team access.');

        return Organizer::findOrFail($organizerId);
    }
}
