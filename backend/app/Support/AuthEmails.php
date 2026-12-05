<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Branded transactional account-security emails (verification, password reset).
 * Failures are logged, never thrown into the auth flow — the UI keeps its
 * enumeration-safe generic responses either way.
 */
class AuthEmails
{
    public static function sendVerification(User $user): void
    {
        try {
            Mail::send('emails.verify-email', [
                'user' => $user,
                'verifyUrl' => route('verification.verify', [
                    'id' => $user->id,
                    'hash' => sha1($user->email),
                ]),
            ], function ($message) use ($user) {
                $message->to($user->email)->subject('Verify your EventBite email address');
            });
        } catch (\Throwable $e) {
            Log::warning('Verification email failed', ['user_id' => $user->id, 'error' => $e->getMessage()]);
        }
    }

    /** Tell the account owner a social sign-in was added or removed, so an unexpected change is noticed. */
    public static function sendSignInMethodChanged(User $user, string $providerLabel, bool $linked): void
    {
        try {
            Mail::send('emails.sign-in-method-changed', [
                'user' => $user,
                'providerLabel' => $providerLabel,
                'linked' => $linked,
                'settingsUrl' => route('settings.show').'#security',
            ], function ($message) use ($user, $providerLabel, $linked) {
                $message->to($user->email)->subject($linked
                    ? "{$providerLabel} sign-in was added to your EventBite account"
                    : "{$providerLabel} sign-in was removed from your EventBite account");
            });
        } catch (\Throwable $e) {
            Log::warning('Sign-in method email failed', ['user_id' => $user->id, 'error' => $e->getMessage()]);
        }
    }

    public static function sendMagicLoginLink(string $email, string $plainToken): void
    {
        try {
            Mail::send('emails.magic-login', [
                'email' => $email,
                'loginUrl' => route('magic-login.verify', ['email' => $email, 'token' => $plainToken]),
            ], function ($message) use ($email) {
                $message->to($email)->subject('Your EventBite sign-in link');
            });
        } catch (\Throwable $e) {
            Log::warning('Magic login email failed', ['error' => $e->getMessage()]);
        }
    }

    public static function sendPasswordReset(string $email, string $plainToken): void
    {
        try {
            $user = User::where('email', strtolower(trim($email)))->first();
            Mail::send('emails.password-reset', [
                'user' => $user,
                'resetUrl' => route('password.reset', ['token' => $plainToken, 'email' => $email]),
            ], function ($message) use ($email) {
                $message->to($email)->subject('Reset your EventBite password');
            });
        } catch (\Throwable $e) {
            Log::warning('Password reset email failed', ['error' => $e->getMessage()]);
        }
    }
}
