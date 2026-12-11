<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\UpdateHostSettingsRequest;
use App\Models\Event;
use App\Models\Organizer;
use App\Services\AuditLogService;
use App\Services\Organizers\HostSettingsUpdater;
use App\Services\Organizers\OwnedOrganizer;
use App\Support\UploadedImage;
use App\Traits\RespondsToSettingsPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Settings → Host, for an owner of an organizer: event defaults, payment instructions and refund policy,
 * operating rules, the public storefront profile and its logo. Anyone else is refused (403).
 */
class HostSettingsController extends Controller
{
    use RespondsToSettingsPage;

    public function __construct(private readonly HostSettingsUpdater $hostSettings) {}

    /**
     * Update Event Host event defaults and payment policies.
     */
    public function updateHostSettings(UpdateHostSettingsRequest $request): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        $tenantId = OwnedOrganizer::idFor($user);
        if ($tenantId === null) {
            abort(403, 'Only an owner of an organizer can change its event defaults and payment instructions.');
        }

        $validated = $request->validated();

        $saved = $this->hostSettings->save($tenantId, $validated, $user);

        return $this->respond($request, 'Event defaults and payment settings were saved. Existing orders are not changed.', [
            'event_defaults' => $saved['event_defaults'],
            'payment_policies' => $saved['payment_policies'],
        ], '#host');
    }

    /**
     * Upload the organizer's storefront logo. Verified and re-encoded the same way
     * as a profile photo, then saved to branding.logo_url on the owned organizer.
     */
    public function uploadOrganizerLogo(Request $request): JsonResponse|RedirectResponse
    {
        $request->validate(['logo' => ['required', 'image', 'mimes:jpeg,png,webp', 'max:2048']]);
        $user = $request->user();
        $organizerId = OwnedOrganizer::idFor($user);
        if ($organizerId === null) {
            abort(403, 'Only an owner of an organizer can change its public page.');
        }

        $image = UploadedImage::reencode($request->file('logo'), 512);
        if (is_string($image)) {
            return $this->respondError($request, $image);
        }

        $organizer = Organizer::findOrFail($organizerId);
        $path = "organizer-logos/{$organizer->id}/".Str::uuid().".{$image['ext']}";
        Storage::disk('public')->put($path, $image['bytes']);
        self::deleteManagedOrganizerLogo($organizer);

        $organizer->branding = array_merge((array) ($organizer->branding ?? []), ['logo_url' => Storage::disk('public')->url($path)]);
        $organizer->save();

        AuditLogService::log(
            action: 'organizer_logo_updated',
            targetEntity: 'organizers',
            targetId: (string) $organizer->id,
            details: 'Host uploaded a new storefront logo.',
            actor: $user
        );

        return $this->respond($request, 'Your organizer logo was updated.', ['logo_url' => $organizer->branding['logo_url']], '#storefront');
    }

    /** Remove the organizer's storefront logo; the page falls back to the initial. */
    public function removeOrganizerLogo(Request $request): JsonResponse|RedirectResponse
    {
        $organizerId = OwnedOrganizer::idFor($request->user());
        if ($organizerId === null) {
            abort(403, 'Only an owner of an organizer can change its public page.');
        }

        $organizer = Organizer::findOrFail($organizerId);
        self::deleteManagedOrganizerLogo($organizer);
        $branding = (array) ($organizer->branding ?? []);
        unset($branding['logo_url']);
        $organizer->branding = $branding === [] ? null : $branding;
        $organizer->save();

        return $this->respond($request, 'Your organizer logo was removed.', [], '#storefront');
    }

    private static function deleteManagedOrganizerLogo(Organizer $organizer): void
    {
        $url = (string) ($organizer->branding['logo_url'] ?? '');
        $marker = '/storage/organizer-logos/';
        $pos = strpos($url, $marker);
        if ($pos !== false) {
            Storage::disk('public')->delete('organizer-logos/'.substr($url, $pos + strlen($marker)));
        }
    }
}
