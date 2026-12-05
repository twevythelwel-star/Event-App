<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\SecurityAuditLog;
use App\Models\User;
use App\Models\UserIdentity;
use Illuminate\Support\Str;
use Laravel\Socialite\Contracts\User as SocialiteUser;

/**
 * Sign-in with Google/Apple via Socialite.
 *
 * Accounts keep their existing credentials: a social identity attaches to the
 * account that owns the same email. Brand-new emails cannot be provisioned
 * silently because registration requires explicit policy acceptances, so the
 * verified profile waits in the session until the normal register form is
 * completed — register() then links the identity.
 */
class SocialAuthService
{
    public const PROVIDERS = ['google', 'apple'];

    public static function providerEnabled(string $provider): bool
    {
        return in_array($provider, self::PROVIDERS, true)
            && filled(config("services.{$provider}.client_id"))
            && filled(config("services.{$provider}.client_secret"));
    }

    /**
     * Resolve the local user for a verified provider profile.
     *
     * @return array{user: ?User, pending: ?array{provider: string, provider_id: string, email: ?string, name: ?string}}
     */
    public static function resolve(SocialiteUser $socialUser, string $provider): array
    {
        $providerId = (string) $socialUser->getId();
        $email = $socialUser->getEmail() ? strtolower(trim((string) $socialUser->getEmail())) : null;

        $identity = UserIdentity::where('provider', $provider)->where('provider_id', $providerId)->first();
        if ($identity) {
            return ['user' => $identity->user, 'pending' => null];
        }

        // Attach to the existing account owning this email. Provider-verified
        // emails count as ownership proof; unverified ones never link.
        if ($email !== null && self::emailIsVerified($socialUser)) {
            $user = User::where('email', $email)->first();
            if ($user) {
                self::link($user, $provider, $providerId, $email);
                if ($user->email_verified_at === null) {
                    $user->forceFill(['email_verified_at' => now()])->save();
                }

                return ['user' => $user, 'pending' => null];
            }

            return [
                'user' => null,
                'pending' => [
                    'provider' => $provider,
                    'provider_id' => $providerId,
                    'email' => $email,
                    'name' => $socialUser->getName() ?: null,
                ],
            ];
        }

        return ['user' => null, 'pending' => null];
    }

    /** Attach a pending social identity after the register form completes. */
    public static function attachPending(User $user, array $pending): void
    {
        if (($pending['provider'] ?? null) && ($pending['provider_id'] ?? null)) {
            self::link($user, (string) $pending['provider'], (string) $pending['provider_id'], $pending['email'] ?? null);
        }
    }

    public static function link(User $user, string $provider, string $providerId, ?string $email): void
    {
        UserIdentity::updateOrCreate(
            ['provider' => $provider, 'provider_id' => $providerId],
            ['user_id' => $user->id, 'email' => $email]
        );
    }

    private static function emailIsVerified(SocialiteUser $socialUser): bool
    {
        $raw = $socialUser->user ?? [];

        // Google exposes email_verified; Apple only returns emails it controls.
        return ! array_key_exists('email_verified', $raw) || (bool) ($raw['email_verified'] ?? true);
    }

    /** Audit + role resolution shared by social and magic-link sign-ins. */
    public static function completeLogin(User $user, string $method): string
    {
        $activeRole = $user->getActiveRole();
        $redirectRoute = ContextSwitchingService::getDashboardRouteForRole($activeRole);

        SecurityAuditLog::create([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'actor_role' => $activeRole->value,
            'action' => 'user_logged_in',
            'target_entity' => 'users',
            'target_id' => (string) $user->id,
            'ip_address' => request()->ip() ?? '127.0.0.1',
            'user_agent' => request()->userAgent() ?? 'WebBrowser/1.0',
            'details' => "User {$user->email} signed in via {$method} into {$activeRole->value} dashboard.",
            'is_pii_access' => false,
            'created_at' => now(),
        ]);

        return $redirectRoute;
    }

    public static function pendingKey(): string
    {
        return 'auth.social_pending';
    }
}
