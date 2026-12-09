<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Enums\AccountType;
use App\Models\Event;
use App\Models\Organizer;
use App\Models\OrganizerUser;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The events a user may edit: the one place that decides it.
 *
 * Only organizer members whose role can manage event configuration (event owners, platform admins) and
 * System Administrators may edit; payment verifiers, collectors and assigned event staff may not.
 * Every lookup is scoped to the user's organizers, so another organizer's event behaves as not found.
 */
final class ManageableEvents
{
    /**
     * Organizer ids whose events this user may edit, or null for every organizer (System Administrators).
     *
     * @return Collection<int, string>|null
     */
    public function organizerIds(User $user): ?Collection
    {
        if ($user->hasRole(AccountType::SYSTEM_ADMIN)) {
            return null;
        }

        return OrganizerUser::where('user_id', $user->id)
            ->where('is_active', true)
            ->get()
            ->filter(fn (OrganizerUser $membership): bool => $membership->role->canManageEventConfiguration())
            ->pluck('organizer_id')
            ->values();
    }

    /** @return Builder<Event> */
    public function query(User $user): Builder
    {
        $query = Event::withoutGlobalScopes()
            ->with(['menuItems' => fn ($q) => $q->withoutGlobalScopes()->whereNull('deleted_at')->orderBy('sort_order')])
            ->orderBy('advance_order_deadline');

        $organizers = $this->organizerIds($user);

        return $organizers === null ? $query : $query->whereIn('organizer_id', $organizers);
    }

    /** @throws ModelNotFoundException when the event does not exist or the user may not edit it */
    public function find(User $user, string $eventId): Event
    {
        $event = $this->query($user)->whereKey($eventId)->first();
        if (! $event) {
            throw (new ModelNotFoundException('Event not found.'))->setModel(Event::class);
        }

        return $event;
    }

    /**
     * The organizer a new event belongs to: the active organizer when the user may manage it, otherwise the
     * user's only manageable organizer. A System Administrator acts for the organizer they switched into, or
     * the one they chose on the form, which must exist. Null when that is not clear (no organizer, or several
     * and none chosen).
     */
    public function organizerForNewEvent(User $user, ?string $activeOrganizerId, ?string $chosenOrganizerId = null): ?string
    {
        $manageable = $this->organizerIds($user);
        if ($manageable === null) {
            if ($activeOrganizerId !== null) {
                return $activeOrganizerId;
            }

            return $chosenOrganizerId !== null && $chosenOrganizerId !== '' && Organizer::whereKey($chosenOrganizerId)->exists() ? $chosenOrganizerId : null;
        }
        if ($activeOrganizerId !== null && $manageable->contains($activeOrganizerId)) {
            return $activeOrganizerId;
        }

        return $manageable->count() === 1 ? (string) $manageable->first() : null;
    }

    /** The event a create form with this key already made for the organizer, so a retried submission finds it. */
    public function createdWithKey(?string $organizerId, ?string $creationKey): ?Event
    {
        if (! $organizerId || ! $creationKey || ! Str::isUuid($creationKey)) {
            return null;
        }

        return Event::withoutGlobalScopes()->where('organizer_id', $organizerId)->where('creation_key', $creationKey)->first();
    }
}
