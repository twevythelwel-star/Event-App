<?php

declare(strict_types=1);

namespace App\Services\Host;

use App\Enums\AccountType;
use App\Models\OrganizerUser;
use App\Models\User;
use App\Services\TenantContext;

/**
 * Which organizers the host dashboard reports on for one user.
 *
 * With a tenant context the dashboard shows that organizer only. Without one, a host sees all of their own
 * organizers, never the whole platform; only a system administrator sees everything ($organizerIds null).
 */
final readonly class HostDashboardScope
{
    /**
     * @param  list<string>|null  $organizerIds  null means every organizer (system administrators only)
     */
    public function __construct(
        public ?array $organizerIds,
        public ?string $tenantId,
        public ?OrganizerUser $membership,
    ) {}

    /**
     * The scope for $user, or null when the current tenant is an organizer $user may not see.
     */
    public static function for(User $user): ?self
    {
        $tenantId = TenantContext::id();
        $isSystemAdmin = $user->hasRole(AccountType::SYSTEM_ADMIN);

        if ($tenantId) {
            $membership = self::activeMembership($user, $tenantId);
            if (! $membership && ! $isSystemAdmin) {
                return null;
            }

            return new self([$tenantId], $tenantId, $membership);
        }

        if ($isSystemAdmin) {
            return new self(null, null, null);
        }

        /** @var list<string> $organizerIds */
        $organizerIds = OrganizerUser::where('user_id', $user->id)
            ->where('is_active', true)
            ->pluck('organizer_id')
            ->toArray();

        // A host with exactly one organizer works in that organizer's context (operational rules, role).
        if (count($organizerIds) === 1) {
            return new self($organizerIds, $organizerIds[0], self::activeMembership($user, $organizerIds[0]));
        }

        return new self($organizerIds, null, null);
    }

    private static function activeMembership(User $user, string $organizerId): ?OrganizerUser
    {
        return OrganizerUser::where('organizer_id', $organizerId)
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->first();
    }
}
