<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\AccountType;
use App\Http\Requests\ChangePasswordRequest;
use App\Http\Requests\UpdateHostSettingsRequest;
use App\Http\Requests\UpdatePersonalProfileRequest;
use App\Http\Requests\UpdatePlatformSettingsRequest;
use App\Models\AccountSetting;
use App\Models\Event;
use App\Models\HostEventSetting;
use App\Models\HostOperationalRule;
use App\Models\HostPaymentPolicy;
use App\Models\Order;
use App\Models\Organizer;
use App\Models\OrganizerApiKey;
use App\Models\OrganizerUser;
use App\Models\OrganizerWebhook;
use App\Models\SecurityAuditLog;
use App\Models\SupportRequest;
use App\Models\SystemPlatformSetting;
use App\Models\User;
use App\Models\UserIdentity;
use App\Services\AccountSettingsService;
use App\Services\AuditLogService;
use App\Services\Organizers\OwnedOrganizer;
use App\Services\Payments\StripeConnectService;
use App\Services\SocialAuthService;
use App\Support\Currency;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AccountSettingsController extends Controller
{
    /**
     * Get settings visible to current authenticated user.
     */
    public function show(Request $request): JsonResponse|View
    {
        $user = $request->user();
        $settings = AccountSettingsService::getSettingsForUser($user);

        if ($request->wantsJson()) {
            return response()->json($settings);
        }

        // A host who owns an organizer edits that organizer's saved defaults, payment instructions and refund policy.
        $organizerId = $user->hasRole(AccountType::EVENT_HOST) ? self::ownedOrganizerId($user) : null;

        $walletOrders = Order::withoutGlobalScopes()
            ->where(function ($q) use ($user) {
                $q->where('user_id', $user->id);
                if (! empty($user->email_verified_at) && ! empty($user->email)) {
                    $q->orWhere(function ($sub) use ($user) {
                        $sub->whereNull('user_id')->where('email', $user->email);
                    });
                }
                if (! empty($user->phone_verified_at) && ! empty($user->phone)) {
                    $q->orWhere(function ($sub) use ($user) {
                        $sub->whereNull('user_id')->where('customer_phone', $user->phone);
                    });
                }
            })
            ->with([
                'items.menuItem' => fn ($q) => $q->withoutGlobalScopes(),
                'event' => fn ($q) => $q->withoutGlobalScopes(),
            ])
            ->orderByDesc('created_at')
            ->get();

        // Developers (API keys and webhooks) is for organizer owners only.
        $ownerOrganizerId = OwnedOrganizer::idFor($user);

        return view('dashboards.settings', [
            'settings' => $settings,
            'user' => $user,
            // Sign-in methods: linked providers, plus the ones that can be linked right now.
            'linkedProviders' => UserIdentity::where('user_id', $user->id)->pluck('created_at', 'provider'),
            'linkableProviders' => array_values(array_filter(SocialAuthService::PROVIDERS, fn (string $provider) => SocialAuthService::providerEnabled($provider))),
            'walletOrders' => $walletOrders,
            'hostOrganizer' => $organizerId ? Organizer::find($organizerId) : null,
            'hostDefaults' => $organizerId ? HostEventSetting::firstOrNew(['organizer_id' => $organizerId]) : null,
            'hostPolicy' => $organizerId ? HostPaymentPolicy::firstOrNew(['organizer_id' => $organizerId]) : null,
            'hostRule' => $organizerId ? HostOperationalRule::firstOrNew(['organizer_id' => $organizerId]) : null,
            'teamMembers' => $organizerId
                ? OrganizerUser::where('organizer_id', $organizerId)
                    ->with('user:id,name,email,status')
                    ->orderByDesc('is_active')
                    ->orderBy('id')
                    ->get()
                : collect(),
            'stripeConfigured' => app(StripeConnectService::class)->configured(),
            'canManageIntegrations' => $ownerOrganizerId !== null && $user->hasRole(AccountType::EVENT_HOST),
            'apiKeys' => $ownerOrganizerId
                ? OrganizerApiKey::where('organizer_id', $ownerOrganizerId)->latest()->get()
                : collect(),
            'webhooks' => $ownerOrganizerId
                ? OrganizerWebhook::where('organizer_id', $ownerOrganizerId)
                    ->with(['deliveries' => fn ($q) => $q->latest()->limit(5)])->latest()->get()
                : collect(),
            // Activity history: the user's own security audit trail, newest first.
            'activity' => SecurityAuditLog::where('user_id', $user->id)
                ->latest('created_at')->limit(15)->get(['action', 'details', 'outcome', 'created_at']),
            // Payment information: methods this account has actually used at checkout.
            'paymentMethodsUsed' => Order::allTenants()->where('user_id', $user->id)
                ->whereNotNull('method')->distinct()->orderBy('method')->pluck('method'),
            'notificationPrefs' => AccountSettingsService::notificationPreferences($user),
            'notificationMeta' => AccountSettingsService::NOTIFICATION_KEYS,
            'supportRequests' => SupportRequest::where('user_id', $user->id)
                ->latest('created_at')->limit(10)->get(),
        ]);
    }

    /**
     * Update personal profile information.
     */
    public function updateProfile(UpdatePersonalProfileRequest $request): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        $validated = $request->validated();

        $user->name = $validated['name'];
        $newEmail = strtolower($validated['email']);
        if ($newEmail !== $user->email) {
            // A new address must be re-verified; otherwise email-matched lookups
            // (e.g. guest-order ticket retrieval) could be claimed by someone else's address.
            $user->email = $newEmail;
            $user->email_verified_at = null;
        }
        if (isset($validated['phone'])) {
            $newPhone = trim((string) $validated['phone']);
            if ($newPhone !== (string) $user->phone) {
                $user->phone = $newPhone;
                $user->phone_verified_at = null;
            }
        }
        if (array_key_exists('avatar_url', $validated)) {
            $user->avatar_url = $validated['avatar_url'];
        }
        if (isset($validated['preferred_display_currency'])) {
            $user->preferred_display_currency = $validated['preferred_display_currency'];
        }
        $user->save();

        AuditLogService::log(
            action: 'profile_updated',
            targetEntity: 'users',
            targetId: (string) $user->id,
            details: "User updated profile name to '{$user->name}' and email to '{$user->email}'.",
            actor: $user
        );

        return $this->respond($request, 'Your profile was saved.', [
            'profile' => [
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'avatar_url' => $user->avatar_url,
                'preferred_display_currency' => $user->preferred_display_currency,
            ],
        ], '#profile');
    }

    /**
     * Change user password.
     */
    public function updatePassword(ChangePasswordRequest $request): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        $validated = $request->validated();

        if (! Hash::check($validated['current_password'], (string) $user->password)) {
            if ($request->wantsJson()) {
                return response()->json(['error' => 'Current password does not match.'], 422);
            }

            return redirect(route('settings.show').'#security')->withErrors(['current_password' => 'Your current password is not correct.']);
        }

        $user->password = Hash::make($validated['new_password']);
        $user->save();

        // A new password must not leave old sessions alive on other devices.
        self::revokeSessionsExceptCurrent($request, $user);

        AuditLogService::log(
            action: 'password_rotated',
            targetEntity: 'users',
            targetId: (string) $user->id,
            details: "User {$user->email} rotated password and signed out other sessions.",
            actor: $user
        );

        return $this->respond($request, 'Your password was changed and other devices were signed out.', [], '#security');
    }

    /**
     * Update Attendee preferred display currency.
     * Invariant: Never changes currency charged for an order.
     */
    public function updateDisplayCurrency(Request $request): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'currency' => ['required', 'string', Rule::in(Currency::supportedCodes())],
        ]);

        $result = AccountSettingsService::updateAttendeeDisplayCurrency($request->user(), $validated['currency']);

        return $this->respond($request, 'Your display currency was saved.', $result, '#profile');
    }

    /**
     * Update Event Host event defaults and payment policies.
     */
    public function updateHostSettings(UpdateHostSettingsRequest $request): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        $tenantId = self::ownedOrganizerId($user);
        if ($tenantId === null) {
            abort(403, 'Only an owner of an organizer can change its event defaults and payment instructions.');
        }

        $validated = $request->validated();

        $eventDefaults = AccountSettingsService::updateHostEventDefaults($tenantId, $validated, $user);

        // Update payment policies
        $policies = HostPaymentPolicy::firstOrNew(['organizer_id' => $tenantId]);
        if (isset($validated['enable_card'])) {
            $policies->enable_card = (bool) $validated['enable_card'];
        }
        if (isset($validated['enable_cash'])) {
            $policies->enable_cash = (bool) $validated['enable_cash'];
        }
        if (isset($validated['enable_zelle'])) {
            $policies->enable_zelle = (bool) $validated['enable_zelle'];
        }
        if (isset($validated['enable_cashapp'])) {
            $policies->enable_cashapp = (bool) $validated['enable_cashapp'];
        }
        if (isset($validated['enable_bank'])) {
            $policies->enable_bank = (bool) $validated['enable_bank'];
        }
        if (isset($validated['zelle_instructions'])) {
            $policies->zelle_instructions = $validated['zelle_instructions'];
        }
        if (isset($validated['cash_app_instructions'])) {
            $policies->cash_app_instructions = $validated['cash_app_instructions'];
        }
        if (isset($validated['zelle_handle'])) {
            $policies->zelle_handle = $validated['zelle_handle'];
        }
        if (isset($validated['cashapp_handle'])) {
            $policies->cashapp_handle = $validated['cashapp_handle'];
        }
        if (! array_key_exists('enable_zelle', $validated) && (filled($policies->zelle_handle) || filled($policies->zelle_instructions))) {
            $policies->enable_zelle = true;
        }
        if (! array_key_exists('enable_cashapp', $validated) && (filled($policies->cashapp_handle) || filled($policies->cash_app_instructions))) {
            $policies->enable_cashapp = true;
        }
        if (! array_key_exists('enable_bank', $validated) && filled($policies->bank_transfer_instructions)) {
            $policies->enable_bank = true;
        }
        if (isset($validated['bank_transfer_instructions'])) {
            $policies->bank_transfer_instructions = $validated['bank_transfer_instructions'];
        }
        if (isset($validated['require_transfer_reference'])) {
            $policies->require_transfer_reference = (bool) $validated['require_transfer_reference'];
        }
        if (isset($validated['require_sender_name'])) {
            $policies->require_sender_name = (bool) $validated['require_sender_name'];
        }
        if (isset($validated['require_receipt_snapshot'])) {
            $policies->require_receipt_snapshot = (bool) $validated['require_receipt_snapshot'];
        }
        if (isset($validated['partial_payments_enabled'])) {
            $policies->partial_payments_enabled = (bool) $validated['partial_payments_enabled'];
        }
        if (isset($validated['deposit_percentage'])) {
            $policies->deposit_percentage = (int) $validated['deposit_percentage'];
        }
        if (isset($validated['refund_policy_deadline_hours'])) {
            $policies->refund_policy_deadline_hours = (int) $validated['refund_policy_deadline_hours'];
        }
        if (isset($validated['refund_policy_notes'])) {
            $policies->refund_policy_notes = $validated['refund_policy_notes'];
        }
        foreach ([
            'refund_policy_mode', 'host_cancellation_policy', 'postponement_policy',
            'weather_cancellation_policy', 'food_order_cancellation_deadline_hours',
            'food_order_modification_deadline_hours',
        ] as $field) {
            if (array_key_exists($field, $validated)) {
                $policies->{$field} = $validated[$field];
            }
        }
        $policies->save();

        $ruleAttributes = [];
        foreach (['food_prep_buffer_percent', 'max_event_capacity', 'max_per_item_portions'] as $intField) {
            if (isset($validated[$intField])) {
                $ruleAttributes[$intField] = (int) $validated[$intField];
            }
        }
        foreach (['enforce_anti_duplicate_redemption', 'allow_partial_collection'] as $boolField) {
            if (isset($validated[$boolField])) {
                $ruleAttributes[$boolField] = (bool) $validated[$boolField];
            }
        }
        if (isset($validated['stations'])) {
            $ruleAttributes['stations'] = array_values(array_filter(array_map('trim', explode(',', (string) $validated['stations']))));
        }
        if ($ruleAttributes !== []) {
            HostOperationalRule::updateOrCreate(['organizer_id' => $tenantId], $ruleAttributes);
        }

        // Public storefront profile: bio + social links shown on /organizers/{slug}.
        if (array_key_exists('organizer_bio', $validated) || collect($validated)->keys()->contains(fn ($k) => str_starts_with((string) $k, 'organizer_') && $k !== 'organizer_bio')) {
            $social = [];
            foreach (['website', 'instagram', 'facebook', 'x', 'tiktok', 'youtube'] as $network) {
                $key = 'organizer_'.$network;
                if (array_key_exists($key, $validated)) {
                    $url = trim((string) ($validated[$key] ?? ''));
                    if ($url !== '') {
                        $social[$network] = preg_match('#^https?://#i', $url) ? $url : 'https://'.ltrim($url, '/');
                    }
                }
            }
            $profile = [];
            if (array_key_exists('organizer_bio', $validated)) {
                $profile['bio'] = trim((string) ($validated['organizer_bio'] ?? '')) ?: null;
            }
            $profile['social_links'] = $social === [] ? null : $social;
            Organizer::whereKey($tenantId)->update($profile);
        }

        // Storefront branding lives in the branding column beside private keys, so merge rather than replace.
        if (array_key_exists('organizer_tagline', $validated) || array_key_exists('organizer_accent', $validated)) {
            $organizer = Organizer::findOrFail($tenantId);
            $branding = (array) ($organizer->branding ?? []);
            foreach (['organizer_tagline' => 'tagline', 'organizer_accent' => 'accent'] as $input => $key) {
                if (array_key_exists($input, $validated)) {
                    $value = trim((string) ($validated[$input] ?? ''));
                    if ($value === '') {
                        unset($branding[$key]);
                    } else {
                        $branding[$key] = $key === 'accent' ? strtolower($value) : $value;
                    }
                }
            }
            $organizer->branding = $branding === [] ? null : $branding;
            $organizer->save();
        }

        AuditLogService::log(
            action: 'host_payment_policy_updated',
            targetEntity: 'host_payment_policies',
            targetId: (string) $policies->id,
            details: 'Host updated payment instructions and refund policy. Existing orders keep the terms they were placed under.',
            actor: $user
        );

        return $this->respond($request, 'Event defaults and payment settings were saved. Existing orders are not changed.', [
            'event_defaults' => $eventDefaults,
            'payment_policies' => $policies,
        ], '#host');
    }

    /**
     * Save notification preferences. Transactional order updates are locked on;
     * marketing is opt-in. Enforcement lives in the notification send paths.
     */
    public function updateNotifications(Request $request): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'notifications' => ['nullable', 'array'],
            'notifications.event_reminders' => ['nullable', 'boolean'],
            'notifications.waitlist_alerts' => ['nullable', 'boolean'],
            'notifications.marketing' => ['nullable', 'boolean'],
        ]);

        AccountSettingsService::saveNotificationPreferences($request->user(), $validated['notifications'] ?? []);

        return $this->respond($request, 'Your notification preferences were saved.', [], '#notifications');
    }

    /**
     * Sign out every session except this one ("sign out other devices").
     */
    public function revokeOtherSessions(Request $request): JsonResponse|RedirectResponse
    {
        $count = self::revokeSessionsExceptCurrent($request, $request->user());

        AuditLogService::log(
            action: 'sessions_revoked',
            targetEntity: 'users',
            targetId: (string) $request->user()->id,
            details: "User signed out {$count} other session(s).",
            actor: $request->user()
        );

        return $this->respond($request, $count > 0
            ? "Signed out {$count} other session".($count === 1 ? '' : 's').'.'
            : 'There were no other sessions to sign out.', [], '#security');
    }

    /**
     * Self-service account closure. Refused for administrators and for hosts whose
     * organizers still have published upcoming events — closing then would strand
     * ticket holders. The account is deactivated (not deleted): orders, tickets and
     * audit history are preserved as required records.
     */
    public function deactivateAccount(Request $request): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        $data = $request->validate(['confirm' => ['required', 'string']]);

        if ($data['confirm'] !== 'DELETE') {
            return $this->respondError($request, 'Type DELETE exactly to confirm account closure.');
        }

        if ($user->hasRole(AccountType::SYSTEM_ADMIN) || $user->hasRole(AccountType::ADMINISTRATOR)) {
            return $this->respondError($request, 'Administrator accounts are closed through the platform admin process, not self-service.');
        }

        // Hosts with live events cannot vanish: attendees hold tickets and pending orders.
        $organizerIds = OrganizerUser::where('user_id', $user->id)->where('is_active', true)->pluck('organizer_id');
        $hasLiveEvents = $organizerIds->isNotEmpty() && Event::withoutGlobalScopes()
            ->whereIn('organizer_id', $organizerIds)
            ->where('status', 'published')
            ->where(function ($q) {
                $q->whereNull('ends_at')->orWhere('ends_at', '>=', now());
            })->exists();
        if ($hasLiveEvents) {
            return $this->respondError($request, 'You still have published events with attendees. Cancel or complete them before closing your account.');
        }

        $user->status = 'deactivated';
        $user->save();

        AuditLogService::log(
            action: 'account_deactivated',
            targetEntity: 'users',
            targetId: (string) $user->id,
            details: "User {$user->email} deactivated their own account.",
            actor: $user
        );

        auth()->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('status', 'Your account has been closed. You can contact support to reactivate it.');
    }

    /**
     * Upload a profile photo. The image is verified by content (not the browser's
     * claimed type), downscaled to at most 512px, and stored on the public disk
     * under avatars/. External avatar URLs remain supported via the profile form.
     */
    public function uploadAvatar(Request $request): JsonResponse|RedirectResponse
    {
        $request->validate(['avatar' => ['required', 'image', 'mimes:jpeg,png,webp', 'max:2048']]);
        $user = $request->user();

        $image = self::reencodeImage($request->file('avatar'), 512);
        if (is_string($image)) {
            return $this->respondError($request, $image);
        }
        ['bytes' => $bytes, 'ext' => $ext] = $image;

        $path = "avatars/{$user->id}/".Str::uuid().".{$ext}";
        Storage::disk('public')->put($path, $bytes);

        self::deleteManagedAvatar($user);
        $user->avatar_url = Storage::disk('public')->url($path);
        $user->save();

        AuditLogService::log(
            action: 'avatar_updated',
            targetEntity: 'users',
            targetId: (string) $user->id,
            details: 'User uploaded a new profile photo.',
            actor: $user
        );

        return $this->respond($request, 'Your photo was updated.', ['avatar_url' => $user->avatar_url], '#profile');
    }

    /** Remove an uploaded photo (external avatar URLs are cleared via the profile form). */
    public function removeAvatar(Request $request): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        self::deleteManagedAvatar($user);
        if ($user->avatar_url !== null) {
            $user->avatar_url = null;
            $user->save();
        }

        AuditLogService::log(
            action: 'avatar_removed',
            targetEntity: 'users',
            targetId: (string) $user->id,
            details: 'User removed their profile photo.',
            actor: $user
        );

        return $this->respond($request, 'Your photo was removed.', ['avatar_url' => null], '#profile');
    }

    /**
     * Upload the organizer's storefront logo. Verified and re-encoded the same way
     * as a profile photo, then saved to branding.logo_url on the owned organizer.
     */
    public function uploadOrganizerLogo(Request $request): JsonResponse|RedirectResponse
    {
        $request->validate(['logo' => ['required', 'image', 'mimes:jpeg,png,webp', 'max:2048']]);
        $user = $request->user();
        $organizerId = self::ownedOrganizerId($user);
        if ($organizerId === null) {
            abort(403, 'Only an owner of an organizer can change its public page.');
        }

        $image = self::reencodeImage($request->file('logo'), 512);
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
        $organizerId = self::ownedOrganizerId($request->user());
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

    /** Launch Stripe Connect Express onboarding (or refresh status if already connected). */
    public function connectStripe(Request $request, StripeConnectService $stripe): RedirectResponse
    {
        $organizerId = self::ownedOrganizerId($request->user());
        abort_if($organizerId === null, 403, 'Only an owner of an organizer can connect Stripe payouts.');

        $organizer = Organizer::findOrFail($organizerId);
        if (! $stripe->configured()) {
            return redirect(route('settings.show').'#payments')
                ->withErrors(['stripe' => 'Stripe credentials are not configured on this platform yet.']);
        }

        try {
            $url = $stripe->createOnboardingLink(
                $organizer,
                route('settings.host.stripe.return'),
                route('settings.show').'#payments',
            );
        } catch (\Throwable $e) {
            report($e);

            return redirect(route('settings.show').'#payments')
                ->withErrors(['stripe' => 'Could not start Stripe Connect onboarding. Please try again shortly.']);
        }

        return redirect()->away($url);
    }

    /** Return target from Stripe Connect Express onboarding: refreshes capabilities and enables card switch if ready. */
    public function returnFromStripe(Request $request, StripeConnectService $stripe): RedirectResponse
    {
        $organizerId = self::ownedOrganizerId($request->user());
        abort_if($organizerId === null, 403);

        $organizer = Organizer::findOrFail($organizerId);
        if ($stripe->configured() && $organizer->stripe_account_id) {
            try {
                $status = $stripe->refreshConnectStatus($organizer);
                if ($status === 'enabled') {
                    $policy = HostPaymentPolicy::firstOrNew(['organizer_id' => $organizer->id]);
                    $policy->enable_card = true;
                    $policy->save();
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return redirect(route('settings.show').'#payments')
            ->with('status', 'Stripe Connect status updated.');
    }

    /**
     * Verify an uploaded image by its content, downscale it to $maxEdge pixels
     * (never upscaling) and re-encode it, which drops metadata and any payload.
     *
     * @return array{bytes: string, ext: string}|string The image, or a message for the user.
     */
    private static function reencodeImage(UploadedFile $file, int $maxEdge): array|string
    {
        $info = @getimagesize($file->getRealPath());
        $extensions = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
        if ($info === false || ! isset($extensions[$info[2]])) {
            return 'Upload a JPEG, PNG or WebP image.';
        }

        $source = @imagecreatefromstring((string) file_get_contents($file->getRealPath()));
        if ($source === false) {
            return 'The image could not be read.';
        }

        $scale = min(1, $maxEdge / max(imagesx($source), imagesy($source)));
        $w = max(1, (int) round(imagesx($source) * $scale));
        $h = max(1, (int) round(imagesy($source) * $scale));
        $resized = imagecreatetruecolor($w, $h);
        if ($info[2] === IMAGETYPE_PNG || $info[2] === IMAGETYPE_WEBP) {
            imagealphablending($resized, false);
            imagesavealpha($resized, true);
        }
        imagecopyresampled($resized, $source, 0, 0, 0, 0, $w, $h, imagesx($source), imagesy($source));

        ob_start();
        match ($info[2]) {
            IMAGETYPE_JPEG => imagejpeg($resized, null, 85),
            IMAGETYPE_PNG => imagepng($resized, null, 6),
            default => imagewebp($resized, null, 85),
        };
        $bytes = (string) ob_get_clean();
        imagedestroy($source);
        imagedestroy($resized);

        return ['bytes' => $bytes, 'ext' => $extensions[$info[2]]];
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

    private static function deleteManagedAvatar(User $user): void
    {
        $url = (string) $user->avatar_url;
        $marker = '/storage/avatars/';
        $pos = strpos($url, $marker);
        if ($pos === false) {
            return;
        }
        $path = 'avatars/'.substr($url, $pos + strlen($marker));
        Storage::disk('public')->delete($path);
    }

    /**
     * Submit a general support request. Stored for the admin console inbox;
     * the requester sees status and the admin's reply in Settings.
     */
    public function submitSupportRequest(Request $request): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'category' => ['required', Rule::in(['general', 'billing', 'account', 'event', 'privacy', 'other'])],
            'subject' => ['required', 'string', 'min:4', 'max:160'],
            'message' => ['required', 'string', 'min:10', 'max:4000'],
        ]);

        $ticket = SupportRequest::create($data + ['user_id' => $request->user()->id]);

        AuditLogService::log(
            action: 'support_request_submitted',
            targetEntity: 'support_requests',
            targetId: (string) $ticket->id,
            details: "User submitted support request '{$ticket->subject}' ({$ticket->category}).",
            actor: $request->user()
        );

        return $this->respond($request, 'Your request was sent. You can follow its status below.', [], '#support');
    }

    /**
     * GDPR self-service export: a JSON download of everything this account owns —
     * profile, orders, settings and support history. Audited before streaming.
     */
    public function exportAccountData(Request $request): StreamedResponse|JsonResponse|RedirectResponse
    {
        $user = $request->user();

        AuditLogService::log(
            action: 'account_data_exported',
            targetEntity: 'users',
            targetId: (string) $user->id,
            details: 'User downloaded a copy of their account data.',
            actor: $user
        );

        if ($request->wantsJson()) {
            return response()->json(self::buildExportPayload($user));
        }

        $payload = json_encode(self::buildExportPayload($user), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $filename = 'eventbite-account-export-'.now()->format('Ymd-His').'.json';

        return response()->streamDownload(function () use ($payload) {
            echo $payload;
        }, $filename, ['Content-Type' => 'application/json']);
    }

    /** The export document. Only the user's own records; sensitive settings are excluded. */
    private static function buildExportPayload(User $user): array
    {
        return [
            'exported_at' => now()->toIso8601String(),
            'format' => 'eventbite-account-export/v1',
            'account' => [
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'avatar_url' => $user->avatar_url,
                'preferred_display_currency' => $user->preferred_display_currency,
                'status' => $user->status,
                'email_verified_at' => $user->email_verified_at?->toIso8601String(),
                'created_at' => $user->created_at?->toIso8601String(),
            ],
            'orders' => Order::allTenants()->where('user_id', $user->id)
                ->with(['event' => fn ($q) => $q->allTenants()->select('id', 'title')])
                ->latest('created_at')->get()
                ->map(fn ($o) => [
                    'order_number' => $o->order_number,
                    'ticket_code' => $o->ticket_code,
                    'event' => $o->event?->title,
                    'customer_name' => $o->customer_name,
                    'email' => $o->email,
                    'method' => $o->method,
                    'status' => $o->status,
                    'fulfillment_status' => $o->fulfillment_status,
                    'currency' => $o->currency,
                    'subtotal_minor' => $o->subtotal_minor,
                    'discount_minor' => $o->discount_minor,
                    'fees_minor' => $o->fees_minor,
                    'tax_minor' => $o->tax_minor,
                    'total_minor' => $o->total_minor,
                    'amount_paid_minor' => $o->amount_paid_minor,
                    'refunded_minor' => $o->refunded_minor,
                    'created_at' => $o->created_at?->toIso8601String(),
                ])->all(),
            'settings' => AccountSetting::where('user_id', $user->id)
                ->where('is_sensitive', false)->get(['category', 'setting_key', 'setting_value'])
                ->map(fn ($s) => ['category' => $s->category, 'key' => $s->setting_key, 'value' => $s->setting_value])->all(),
            'notification_preferences' => AccountSettingsService::notificationPreferences($user),
            'support_requests' => SupportRequest::where('user_id', $user->id)
                ->latest('created_at')->get(['category', 'subject', 'message', 'status', 'admin_response', 'created_at', 'responded_at'])
                ->map(fn ($r) => $r->toArray())->all(),
            'security_events' => SecurityAuditLog::where('user_id', $user->id)
                ->latest('created_at')->limit(200)->get(['action', 'details', 'outcome', 'created_at'])
                ->map(fn ($l) => $l->toArray())->all(),
        ];
    }

    /** Delete every session row for the user except the current one. Returns rows removed. */
    private static function revokeSessionsExceptCurrent(Request $request, User $user): int
    {
        try {
            return DB::table('sessions')
                ->where('user_id', $user->id)
                ->where('id', '!=', $request->session()->getId())
                ->delete();
        } catch (\Throwable) {
            return 0; // non-database session drivers have no rows to revoke
        }
    }

    private function respondError(Request $request, string $message): JsonResponse|RedirectResponse
    {
        if ($request->wantsJson()) {
            return response()->json(['success' => false, 'error' => $message], 422);
        }

        return redirect(route('settings.show').'#privacy')->withErrors(['account' => $message]);
    }

    /**
     * Update System Administrator platform settings.
     */
    public function updatePlatformSettings(UpdatePlatformSettingsRequest $request): JsonResponse
    {
        $sys = SystemPlatformSetting::firstOrNew([]);
        $sys->fill($request->validated());
        $sys->save();

        AuditLogService::log(
            action: 'platform_settings_updated',
            targetEntity: 'system_platform_settings',
            targetId: (string) $sys->id,
            details: 'System Administrator updated platform configuration.',
            actor: $request->user()
        );

        return response()->json([
            'success' => true,
            'message' => 'Platform settings updated successfully.',
            'platform_settings' => $sys,
        ]);
    }

    /**
     * JSON for API clients; for the settings page, back to the section that was saved with a message.
     *
     * @param  array<string, mixed>  $payload
     */
    private function respond(Request $request, string $message, array $payload = [], string $anchor = ''): JsonResponse|RedirectResponse
    {
        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'message' => $message] + $payload);
        }

        return redirect(route('settings.show').$anchor)->with('status', $message);
    }

    /** The organizer this host owns: the active tenant if they own it, otherwise their only owned organizer. */
    private static function ownedOrganizerId(User $user): ?string
    {
        return OwnedOrganizer::idFor($user);
    }
}
