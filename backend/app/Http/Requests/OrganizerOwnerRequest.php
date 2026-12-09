<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\AccountType;
use App\Models\User;
use App\Services\Organizers\OwnedOrganizer;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A Settings → Developers form that only an organizer owner may send. authorize() refuses exactly as the controller
 * does for its other actions: 403 for someone who is not a host, 403 with an explanation for a host who owns no
 * (or no selected) organizer. The resolved organizer is kept for the controller.
 */
abstract class OrganizerOwnerRequest extends FormRequest
{
    private ?string $ownedOrganizerId = null;

    /** The organizer the signed-in owner manages, or a 403 when they are not an organizer owner. */
    public static function ownedOrganizerIdOrFail(?User $user): string
    {
        abort_unless($user?->hasRole(AccountType::EVENT_HOST), 403);
        $organizerId = OwnedOrganizer::idFor($user);
        abort_if($organizerId === null, 403, 'Only an organizer owner can manage API keys and webhooks.');

        return $organizerId;
    }

    public function authorize(): bool
    {
        $this->ownedOrganizerId = self::ownedOrganizerIdOrFail($this->user());

        return true;
    }

    public function organizerId(): string
    {
        return $this->ownedOrganizerId ?? self::ownedOrganizerIdOrFail($this->user());
    }
}
