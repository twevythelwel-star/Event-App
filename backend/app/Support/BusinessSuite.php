<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Organizer;
use App\Models\User;
use App\Services\EventManagementService;
use Illuminate\Support\Collection;

/**
 * Business Suite entitlement: which of a host's organizers have the pro
 * business-management tier enabled. Billing attaches to this flag later.
 */
final class BusinessSuite
{
    /** @return Collection<int, Organizer> organizers the user can manage that have Suite enabled */
    public static function enabledOrganizers(User $user): Collection
    {
        $ids = app(EventManagementService::class)->manageableOrganizerIds($user);
        if ($ids === null) {
            // System admin sees everything; only enabled organizers count for the hub.
            return Organizer::where('business_suite_enabled', true)->get();
        }

        return Organizer::whereIn('id', $ids)->where('business_suite_enabled', true)->get();
    }

    public static function enabledForOrganizer(?string $organizerId): bool
    {
        return $organizerId !== null
            && (bool) Organizer::whereKey($organizerId)->value('business_suite_enabled');
    }
}
