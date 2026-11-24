<?php

namespace App\Policies;

use App\Enums\AccountType;
use App\Models\Event;
use App\Models\User;
use App\Support\AdminAuthorization;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Support\Facades\Gate;

class EventPolicy
{
    use HandlesAuthorization;

    /**
     * Determine if the user can view the event.
     */
    public function view(User $user, Event $event): bool
    {
        // Published events are viewable by all authenticated users
        if ($event->is_published) {
            return true;
        }

        // Unpublished events require host or admin access
        if ($user->hasRole(AccountType::SYSTEM_ADMIN)) {
            return true;
        }

        if ($user->hasRole(AccountType::ADMINISTRATOR)) {
            return AdminAuthorization::isActiveAdmin($user)
                && Gate::forUser($user)->allows(AdminAuthorization::EVENT_VIEW, $event);
        }

        if ($user->hasRole(AccountType::EVENT_HOST)) {
            return $event->organizer_id === $user->organizer_id;
        }

        return false;
    }

    /**
     * Determine if the user can update the event.
     */
    public function update(User $user, Event $event): bool
    {
        if ($user->hasRole(AccountType::SYSTEM_ADMIN)) {
            return true;
        }

        if ($user->hasRole(AccountType::ADMINISTRATOR)) {
            return AdminAuthorization::isActiveAdmin($user)
                && (bool) ($user->adminPermissions?->can_manage_events ?? false)
                && AdminAuthorization::organizerInScope($user, $event->organizer_id);
        }

        if ($user->hasRole(AccountType::EVENT_HOST)) {
            return $event->organizer_id === $user->organizer_id;
        }

        return false;
    }

    /**
     * Determine if the user can delete the event.
     */
    public function delete(User $user, Event $event): bool
    {
        // Only system administrators can delete events
        return $user->hasRole(AccountType::SYSTEM_ADMIN);
    }

    /**
     * Determine if the user can manage event staff.
     */
    public function manageStaff(User $user, Event $event): bool
    {
        if ($user->hasRole(AccountType::SYSTEM_ADMIN)) {
            return true;
        }

        if ($user->hasRole(AccountType::ADMINISTRATOR)) {
            return AdminAuthorization::isActiveAdmin($user)
                && (bool) ($user->adminPermissions?->can_manage_events ?? false)
                && AdminAuthorization::organizerInScope($user, $event->organizer_id);
        }

        if ($user->hasRole(AccountType::EVENT_HOST)) {
            return $event->organizer_id === $user->organizer_id;
        }

        return false;
    }

    /**
     * Determine if the user can view event reports.
     */
    public function viewReports(User $user, Event $event): bool
    {
        if ($user->hasRole(AccountType::SYSTEM_ADMIN)) {
            return true;
        }

        if ($user->hasRole(AccountType::ADMINISTRATOR)) {
            return AdminAuthorization::isActiveAdmin($user)
                && AdminAuthorization::organizerInScope($user, $event->organizer_id)
                && Gate::forUser($user)->allows(AdminAuthorization::REPORTS_VIEW);
        }

        if ($user->hasRole(AccountType::EVENT_HOST)) {
            return $event->organizer_id === $user->organizer_id;
        }

        return false;
    }

    /**
     * Determine if the user can change event prices.
     */
    public function changePrices(User $user, Event $event): bool
    {
        // Only event hosts and administrators can change prices
        if ($user->hasRole(AccountType::SYSTEM_ADMIN)) {
            return true;
        }

        if ($user->hasRole(AccountType::ADMINISTRATOR)) {
            return AdminAuthorization::isActiveAdmin($user)
                && (bool) ($user->adminPermissions?->can_manage_events ?? false)
                && AdminAuthorization::organizerInScope($user, $event->organizer_id);
        }

        if ($user->hasRole(AccountType::EVENT_HOST)) {
            return $event->organizer_id === $user->organizer_id;
        }

        // Workers cannot change prices (prohibited)
        return false;
    }
}
