<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\AccountType;
use App\Http\Requests\UpdatePersonalProfileRequest;
use App\Models\HostEventSetting;
use App\Models\HostOperationalRule;
use App\Models\HostPaymentPolicy;
use App\Models\Order;
use App\Models\Organizer;
use App\Models\OrganizerApiKey;
use App\Models\OrganizerUser;
use App\Models\OrganizerWebhook;
use App\Models\PasskeyCredential;
use App\Models\SecurityAuditLog;
use App\Models\SupportRequest;
use App\Models\User;
use App\Models\UserIdentity;
use App\Services\AccountSettingsService;
use App\Services\AuditLogService;
use App\Services\Organizers\OwnedOrganizer;
use App\Services\Payments\StripeConnectService;
use App\Services\SocialAuthService;
use App\Support\Currency;
use App\Traits\RespondsToSettingsPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Settings: the page itself and the personal preferences on it (profile, display currency, notifications), and
 * support requests. Security, the profile photo, host settings, Stripe payouts and the data export have their
 * own controllers.
 */
class AccountSettingsController extends Controller
{
    use RespondsToSettingsPage;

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
        $organizerId = $user->hasRole(AccountType::EVENT_HOST) ? OwnedOrganizer::idFor($user) : null;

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
            'passkeys' => PasskeyCredential::where('user_id', $user->id)->latest()->get(),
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
}
