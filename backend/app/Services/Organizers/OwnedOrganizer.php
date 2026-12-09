<?php

declare(strict_types=1);

namespace App\Services\Organizers;

use App\Enums\TenantRole;
use App\Models\OrganizerUser;
use App\Models\User;
use App\Services\TenantContext;

/**
 * Which organizer a signed-in owner is managing from Settings: the current tenant if they own it, otherwise their
 * only owned organizer. Null when they own none, or several and none is selected.
 */
final class OwnedOrganizer
{
    public static function idFor(?User $user): ?string
    {
        if ($user === null) {
            return null;
        }
        $owned = OrganizerUser::where('user_id', $user->id)->where('is_active', true)
            ->where('role', TenantRole::EVENT_OWNER->value)->pluck('organizer_id');
        $tenantId = TenantContext::id();
        if ($tenantId !== null && $owned->contains($tenantId)) {
            return (string) $tenantId;
        }

        return $owned->count() === 1 ? (string) $owned->first() : null;
    }
}
