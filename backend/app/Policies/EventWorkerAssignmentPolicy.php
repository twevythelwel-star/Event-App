<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\AccountType;
use App\Models\Event;
use App\Models\EventWorkerAssignment;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Support\Facades\Gate;

/**
 * Who may see and change a worker assignment. Hosts and administrators are decided by EventPolicy::manageStaff on the
 * assignment's event, so organizer membership and delegated-admin scope apply here exactly as on the event itself.
 * The worker the assignment is for may also see it, and accept or decline it while it is pending.
 */
class EventWorkerAssignmentPolicy
{
    use HandlesAuthorization;

    public function view(User $user, EventWorkerAssignment $assignment): bool
    {
        return $this->isAssignedWorker($user, $assignment) || $this->managesStaffFor($user, $assignment->event_id);
    }

    public function create(User $user, Event $event): bool
    {
        return Gate::forUser($user)->allows('manageStaff', $event);
    }

    public function update(User $user, EventWorkerAssignment $assignment): bool
    {
        if ($this->isAssignedWorker($user, $assignment)
            && in_array($assignment->status, ['pending_acceptance', 'pending_invite'], true)) {
            return true;
        }

        return $this->managesStaffFor($user, $assignment->event_id);
    }

    /**
     * Only system administrators delete; hosts revoke instead, which keeps the audit trail.
     */
    public function delete(User $user, EventWorkerAssignment $assignment): bool
    {
        return $user->hasRole(AccountType::SYSTEM_ADMIN);
    }

    public function revoke(User $user, EventWorkerAssignment $assignment): bool
    {
        return $this->managesStaffFor($user, $assignment->event_id);
    }

    public function manageForEvent(User $user, string $eventId): bool
    {
        return $this->managesStaffFor($user, $eventId);
    }

    private function isAssignedWorker(User $user, EventWorkerAssignment $assignment): bool
    {
        return (string) $assignment->user_id === (string) $user->id;
    }

    /**
     * The event is looked up across tenants so the decision rests on EventPolicy, not on which organizer is active;
     * an assignment whose event no longer exists is refused.
     */
    private function managesStaffFor(User $user, ?string $eventId): bool
    {
        $event = $eventId !== null ? Event::withoutGlobalScopes()->find($eventId) : null;

        return $event !== null && Gate::forUser($user)->allows('manageStaff', $event);
    }
}
