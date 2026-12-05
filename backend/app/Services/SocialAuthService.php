<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\SecurityAuditLog;
use App\Models\User;
use App\Models\UserIdentity;
use App\Support\AuthEmails;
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
     * The account is only resolved here: a new identity for an existing account is
     * returned as `link` and attached by applyLink() once sign-in fully completes
     * (after the two-factor step when the account has one), so a failed or
     * abandoned second factor never leaves a new way into the account behind.
     *
     * @return array{user: ?User, pending: ?array{provider: string, provider_id: string, email: ?string, name: ?string}, link: ?array{provider: string, provider_id: string, email: ?string}}
     */
    public static function resolve(SocialiteUser $socialUser, string $provider): array
    {
        $providerId = (string) $socialUser->getId();
        $email = $socialUser->getEmail() ? strtolower(trim((string) $socialUser->getEmail())) : null;

        $identity = UserIdentity::where('provider', $provider)->where('provider_id', $providerId)->first();
        if ($identity) {
            return ['user' => $identity->user, 'pending' => null, 'link' => null];
        }

        // Attach to the existing account owning this email. Provider-verified
        // emails count as ownership proof; unverified ones never link.
        if ($email !== null && self::emailIsVerified($socialUser)) {
            $user = User::where('email', $email)->first();
            if ($user) {
                return [
                    'user' => $user,
                    'pending' => null,
                    'link' => ['provider' => $provider, 'provider_id' => $providerId, 'email' => $email, 'email_verified' => true],
                ];
            }

            return [
                'link' => null,
                'user' => null,
                'pending' => [
                    'provider' => $provider,
                    'provider_id' => $providerId,
                    'email' => $email,
                    'name' => $socialUser->getName() ?: null,
                ],
            ];
        }

        return ['user' => null, 'pending' => null, 'link' => null];
    }

    /**
     * Attach a provider identity to a fully signed-in account, then audit it and
     * email the account owner so an unexpected link is noticed. A matching provider
     * email also counts as proof of the account email.
     *
     * @param  array{provider: string, provider_id: string, email: ?string, email_verified?: bool}  $link
     */
    public static function applyLink(User $user, array $link): bool
    {
        $provider = (string) ($link['provider'] ?? '');
        $providerId = (string) ($link['provider_id'] ?? '');
        if (! in_array($provider, self::PROVIDERS, true) || $providerId === '') {
            return false;
        }

        $existing = UserIdentity::where('provider', $provider)->where('provider_id', $providerId)->first();
        if ($existing && $existing->user_id !== $user->id) {
            return false;
        }
        if ($existing) {
            return true;
        }

        $email = isset($link['email']) ? strtolower((string) $link['email']) : null;
        self::link($user, $provider, $providerId, $email);
        if ($user->email_verified_at === null && ($link['email_verified'] ?? false) === true && $email !== null && $email === strtolower((string) $user->email)) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        AuditLogService::log(
            action: 'social_identity_linked',
            targetEntity: 'users',
            targetId: (string) $user->id,
            details: 'Linked '.self::label($provider).' sign-in to the account.',
            actor: $user,
        );
        AuthEmails::sendSignInMethodChanged($user, self::label($provider), true);

        return true;
    }

    /** Detach a provider from the account (the caller has re-checked the password). */
    public static function unlink(User $user, string $provider): bool
    {
        $deleted = UserIdentity::where('user_id', $user->id)->where('provider', $provider)->delete();
        if ($deleted === 0) {
            return false;
        }

        AuditLogService::log(
            action: 'social_identity_unlinked',
            targetEntity: 'users',
            targetId: (string) $user->id,
            details: 'Removed '.self::label($provider).' sign-in from the account.',
            actor: $user,
        );
        AuthEmails::sendSignInMethodChanged($user, self::label($provider), false);

        return true;
    }

    public static function label(string $provider): string
    {
        return match ($provider) {
            'google' => 'Google',
            'apple' => 'Apple',
            default => ucfirst($provider),
        };
    }

    /** Session key holding the signed-in user id that asked to link a provider. */
    public static function linkIntentKey(): string
    {
        return 'auth.social_link_user_id';
    }

    /** The dashboard route for the user's active role, without recording a sign-in. */
    public static function dashboardRouteFor(User $user): string
    {
        return ContextSwitchingService::getDashboardRouteForRole($user->getActiveRole());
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

    public static function emailIsVerified(SocialiteUser $socialUser): bool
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
