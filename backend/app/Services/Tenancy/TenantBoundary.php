<?php

declare(strict_types=1);

namespace App\Services\Tenancy;

use App\Enums\AccountType;
use App\Models\Event;
use App\Models\EventWorkerAssignment;
use App\Models\OrganizerUser;
use App\Models\User;
use App\Support\AdminAuthorization;

/**
 * The organizer boundary: whether someone may act inside an event's organizer at all. What they may do there is
 * decided afterwards by policies and services; this only keeps everyone else out.
 */
class TenantBoundary
{
    public function allowsEvent(User $user, Event $event): bool
    {
        $organizerId = (string) $event->organizer_id;
        if ($organizerId === '') {
            return false;
        }

        if ($user->hasRole(AccountType::SYSTEM_ADMIN)) {
            return true;
        }

        if ($user->hasRole(AccountType::ADMINISTRATOR) && AdminAuthorization::isActiveAdmin($user)) {
            return AdminAuthorization::organizerInScope($user, $organizerId);
        }

        return $this->isOrganizerMember($user, $organizerId) || $this->worksEvent($user, $event);
    }

    private function isOrganizerMember(User $user, string $organizerId): bool
    {
        return OrganizerUser::where('organizer_id', $organizerId)
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->exists();
    }

    private function worksEvent(User $user, Event $event): bool
    {
        $assignment = EventWorkerAssignment::where('user_id', $user->id)
            ->where('event_id', $event->id)
            ->first();

        return $assignment?->isCurrentlyActive() ?? false;
    }
}
