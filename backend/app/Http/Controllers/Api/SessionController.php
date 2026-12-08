<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Exceptions\SecurityException;
use App\Http\Controllers\Controller;
use App\Models\NotificationLog;
use App\Models\Order;
use App\Models\OrganizerUser;
use App\Models\User;
use App\Services\AuthenticationService;
use App\Services\ReferralService;
use App\Services\TwoFactorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

/**
 * Cookie-session authentication for the single-page app (served same-origin through the Vite proxy).
 */
class SessionController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return response()->json(['user' => $this->serializeUser($request->user())]);
    }

    public function store(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ]);

        $result = AuthenticationService::login($credentials['email'], $credentials['password']);

        if (! $result['success']) {
            return response()->json(['error' => $result['error']], 422);
        }

        // The session API has no TOTP challenge step; enrolled accounts must use the web login.
        if (app(TwoFactorService::class)->isEnrolled($result['user'])) {
            return response()->json([
                'error' => 'Two-factor verification is required. Sign in through the web login page.',
                'two_factor_required' => true,
            ], 403);
        }

        Auth::login($result['user']);
        $request->session()->regenerate();

        return response()->json(['user' => $this->serializeUser($result['user'])]);
    }

    public function register(Request $request): JsonResponse
    {
        // The mandatory policies are always accepted one by one; there is no way to register without them.
        $policyRule = ['required', 'accepted'];

        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:32'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'password_confirmation' => ['required', 'string'],
            'agree_terms' => ['sometimes', 'accepted'],
            'referral_code' => ['nullable', 'string', 'max:24'],
            'accept_platform_terms' => $policyRule,
            'accept_food_safety_disclaimer' => $policyRule,
            'accept_alcohol_policy' => $policyRule,
            'accept_host_responsibility' => ['nullable', 'boolean'],
            'enforce_policy_acknowledgements' => ['nullable', 'boolean'],
        ]);

        if (
            empty($data['agree_terms'])
            && ! empty($data['accept_platform_terms'])
            && ! empty($data['accept_food_safety_disclaimer'])
            && ! empty($data['accept_alcohol_policy'])
        ) {
            $data['agree_terms'] = true;
        }

        try {
            $result = AuthenticationService::register($data);
        } catch (\InvalidArgumentException|SecurityException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        $user = $result['user'] ?? User::where('email', strtolower(trim($data['email'])))->firstOrFail();

        // Attach a referral code when one was supplied; invalid/self codes are ignored.
        if (! empty($data['referral_code'])) {
            try {
                app(ReferralService::class)->attachToNewUser($user, $data['referral_code']);
            } catch (\Throwable $e) {
                Log::warning('referrals.attach_failed', [
                    'user_id' => $user->id, 'error' => $e->getMessage(),
                ]);
            }
        }

        Auth::login($user);
        $request->session()->regenerate();

        return response()->json(['user' => $this->serializeUser($user)], 201);
    }

    public function destroy(Request $request): JsonResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['user' => null]);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['error' => 'Unauthenticated.'], 401);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'email' => ['sometimes', 'required', 'string', 'email', 'max:255', Rule::unique('users')->ignore($user->id)],
            'phone' => ['nullable', 'string', 'max:32'],
            'avatar_url' => ['nullable', 'string', 'max:512'],
            'bio' => ['nullable', 'string', 'max:500'],
            'marketing_preferences' => ['nullable', 'array'],
        ]);

        if (isset($validated['name'])) {
            $user->name = trim($validated['name']);
        }
        if (isset($validated['email'])) {
            $newEmail = strtolower(trim($validated['email']));
            if ($newEmail !== $user->email) {
                // New addresses must be re-verified (see AccountSettingsController::updateProfile).
                $user->email = $newEmail;
                $user->email_verified_at = null;
            }
        }
        if (array_key_exists('phone', $validated)) {
            $newPhone = $validated['phone'] !== null ? trim((string) $validated['phone']) : null;
            if ($newPhone !== $user->phone) {
                $user->phone = $newPhone;
                $user->phone_verified_at = null;
            }
        }
        if (array_key_exists('avatar_url', $validated)) {
            $user->avatar_url = $validated['avatar_url'];
        }
        if (array_key_exists('bio', $validated)) {
            $user->bio = $validated['bio'];
        }
        if (array_key_exists('marketing_preferences', $validated)) {
            $user->marketing_preferences = $validated['marketing_preferences'];
        }

        $user->save();

        return response()->json([
            'user' => $this->serializeUser($user),
            'message' => 'Profile updated successfully.',
        ]);
    }

    public function updatePassword(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['error' => 'Unauthenticated.'], 401);
        }

        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        if (! Hash::check($validated['current_password'], $user->password)) {
            return response()->json([
                'error' => 'Current password does not match records.',
            ], 422);
        }

        $user->password = Hash::make($validated['password']);
        $user->save();

        // A password change must invalidate every other session — otherwise a stolen
        // session survives the rotation (the Blade settings path does the same).
        try {
            DB::table('sessions')
                ->where('user_id', $user->id)
                ->where('id', '!=', $request->session()->getId())
                ->delete();
        } catch (\Throwable) {
            // non-database session drivers have no rows to revoke
        }

        return response()->json([
            'success' => true,
            'message' => 'Password updated successfully.',
        ]);
    }

    public function notifications(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['error' => 'Unauthenticated.'], 401);
        }

        $userEmail = ! empty($user->email_verified_at) ? strtolower(trim($user->email)) : '';
        $userPhone = ! empty($user->phone_verified_at) ? preg_replace('/[^\d]/', '', $user->phone ?? '') : '';

        $logs = NotificationLog::where(function ($q) use ($userEmail, $userPhone, $user) {
            $q->whereIn('order_id', Order::where('user_id', $user->id)->pluck('id'));
            if ($userEmail !== '') {
                $q->orWhere('recipient', $userEmail);
            }
            if ($userPhone !== '') {
                $q->orWhere('recipient', $userPhone);
            }
        })
            ->orderBy('created_at', 'desc')
            ->take(50)
            ->get();

        $unreadCount = $logs->whereNull('read_at')->count();

        return response()->json([
            'data' => $logs,
            'unread_count' => $unreadCount,
        ]);
    }

    public function markNotificationRead(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['error' => 'Unauthenticated.'], 401);
        }

        $userEmail = ! empty($user->email_verified_at) ? strtolower(trim($user->email)) : '';
        $userPhone = ! empty($user->phone_verified_at) ? preg_replace('/[^\d]/', '', $user->phone ?? '') : '';

        $log = NotificationLog::where('id', $id)
            ->where(function ($q) use ($userEmail, $userPhone, $user) {
                $q->whereIn('order_id', Order::where('user_id', $user->id)->pluck('id'));
                if ($userEmail !== '') {
                    $q->orWhere('recipient', $userEmail);
                }
                if ($userPhone !== '') {
                    $q->orWhere('recipient', $userPhone);
                }
            })
            ->first();

        if ($log && ! $log->read_at) {
            $log->update(['read_at' => now()]);
        }

        return response()->json(['success' => true]);
    }

    public function markAllNotificationsRead(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['error' => 'Unauthenticated.'], 401);
        }

        $userEmail = ! empty($user->email_verified_at) ? strtolower(trim($user->email)) : '';
        $userPhone = ! empty($user->phone_verified_at) ? preg_replace('/[^\d]/', '', $user->phone ?? '') : '';

        NotificationLog::where(function ($q) use ($userEmail, $userPhone, $user) {
            $q->whereIn('order_id', Order::where('user_id', $user->id)->pluck('id'));
            if ($userEmail !== '') {
                $q->orWhere('recipient', $userEmail);
            }
            if ($userPhone !== '') {
                $q->orWhere('recipient', $userPhone);
            }
        })
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json(['success' => true]);
    }

    private function serializeUser(?User $user): ?array
    {
        if (! $user) {
            return null;
        }

        $ordersCount = Order::where('user_id', $user->id)->count();
        $paidCount = Order::where('user_id', $user->id)->where('status', 'paid')->count();
        $membershipStatus = $paidCount > 0 ? 'Verified Passholder' : ($user->email_verified_at ? 'Verified Member' : 'Standard Member');

        $userEmail = strtolower(trim($user->email));
        $userPhone = preg_replace('/[^\d]/', '', $user->phone ?? '');

        $unreadCount = NotificationLog::where(function ($q) use ($userEmail, $userPhone, $user) {
            $q->where('recipient', $userEmail);
            if ($userPhone) {
                $q->orWhere('recipient', $userPhone);
            }
            $q->orWhereIn('order_id', Order::where('user_id', $user->id)->pluck('id'));
        })->whereNull('read_at')->count();

        return [
            'id' => $user->id,
            'name' => $user->name,
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'email' => $user->email,
            'phone' => $user->phone,
            'avatar_url' => $user->avatar_url,
            'bio' => $user->bio,
            'marketing_preferences' => $user->marketing_preferences,
            'membership_status' => $membershipStatus,
            'member_since' => $user->created_at ? $user->created_at->format('M Y') : 'Oct 2026',
            'orders_count' => $ordersCount,
            'unread_notifications_count' => $unreadCount,
            'roles' => $user->getAuthorizedRoles(),
            'activeRole' => $user->getActiveRole()->value,
            // Organizers the user is an active member of (hosts, verifiers, collectors)
            'organizerIds' => OrganizerUser::where('user_id', $user->id)->where('is_active', true)->pluck('organizer_id')->values(),
        ];
    }
}
