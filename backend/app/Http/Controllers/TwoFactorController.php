<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\AccountType;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\SocialAuthService;
use App\Services\TwoFactorService;
use App\Support\QrCode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;

/**
 * Authenticator-app two-factor sign-in (TOTP/RFC 6238).
 *
 * Enrollment lives under Settings: a pending secret is kept in the session until the
 * user proves their app works by submitting a valid code. Sign-in challenges run on a
 * short-lived "pending" session value written by AuthController after the password
 * check passes — the user is NOT authenticated until the code verifies.
 */
class TwoFactorController extends Controller
{
    public function __construct(private readonly TwoFactorService $twoFactor) {}

    /** Settings page: QR + manual key when enrolling, status + disable when enrolled. */
    public function showSetup(Request $request): View|RedirectResponse
    {
        $user = $request->user();
        abort_unless($user !== null, 403);

        if ($this->twoFactor->isEnrolled($user)) {
            return view('settings.two-factor', [
                'enrolled' => true,
                'enrolledAt' => $user->two_factor_confirmed_at,
                'recoveryCodesRemaining' => $this->twoFactor->remainingRecoveryCodes($user),
                // Plain codes exist only in this one flashed response, right after they are made.
                'newRecoveryCodes' => $request->session()->get('two_factor_new_recovery_codes'),
            ]);
        }

        $secret = $request->session()->get('two_factor.setup_secret');
        if (! is_string($secret) || $secret === '') {
            $secret = $this->twoFactor->generateSecret();
            $request->session()->put('two_factor.setup_secret', $secret);
        }

        return view('settings.two-factor', [
            'enrolled' => false,
            'secret' => $secret,
            'qrSvg' => QrCode::svg(
                $this->twoFactor->provisioningUri($user, $secret),
                200,
                'Two-factor setup QR code'
            ),
        ]);
    }

    /** Confirm enrollment: the submitted code must verify against the pending secret. */
    public function confirmSetup(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user !== null, 403);

        $secret = $request->session()->get('two_factor.setup_secret');
        abort_unless(is_string($secret) && $secret !== '', 404);

        $data = $request->validate(['code' => ['required', 'string', 'max:12']]);

        if (! $this->twoFactor->verify($secret, $data['code'])) {
            return back()->withErrors(['code' => 'That code did not match. Check your authenticator app and try again.']);
        }

        $user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_confirmed_at' => now(),
        ])->save();
        $request->session()->forget('two_factor.setup_secret');
        $codes = $this->twoFactor->generateRecoveryCodes($user);

        AuditLogService::log(
            action: 'two_factor_enabled',
            targetEntity: 'users',
            targetId: (string) $user->id,
            details: 'User enabled authenticator-app two-factor sign-in and received recovery codes.',
            actor: $user,
        );

        return redirect()->route('two-factor.setup')
            ->with('two_factor_new_recovery_codes', $codes)
            ->with('success', 'Two-factor sign-in is on. Save your recovery codes now — they are shown only once.');
    }

    /** Replace all recovery codes — requires the password, like turning 2FA off. */
    public function regenerateRecoveryCodes(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user !== null && $this->twoFactor->isEnrolled($user), 403);

        $data = $request->validate(['current_password' => ['required', 'string']]);
        if (! Hash::check($data['current_password'], (string) $user->password)) {
            return back()->withErrors(['current_password' => 'Password does not match.']);
        }

        $codes = $this->twoFactor->generateRecoveryCodes($user);

        AuditLogService::log(
            action: 'two_factor_recovery_codes_regenerated',
            targetEntity: 'users',
            targetId: (string) $user->id,
            details: 'User replaced their two-factor recovery codes; the old ones no longer work.',
            actor: $user,
        );

        return redirect()->route('two-factor.setup')
            ->with('two_factor_new_recovery_codes', $codes)
            ->with('success', 'New recovery codes are ready. The old ones no longer work.');
    }

    /** Disable 2FA — requires the account password so a hijacked session cannot strip it. */
    public function disable(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user !== null, 403);

        $data = $request->validate(['current_password' => ['required', 'string']]);

        if (! Hash::check($data['current_password'], (string) $user->password)) {
            return back()->withErrors(['current_password' => 'Password does not match.']);
        }

        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_recovery_codes' => null,
        ])->save();

        AuditLogService::log(
            action: 'two_factor_disabled',
            targetEntity: 'users',
            targetId: (string) $user->id,
            details: 'User disabled two-factor sign-in.',
            actor: $user,
        );

        return redirect()->route('settings.show')
            ->with('success', 'Two-factor sign-in is off.');
    }

    /** Sign-in challenge form (reached after a correct password, before full login). */
    public function showChallenge(Request $request): View|RedirectResponse
    {
        if (! $this->twoFactor->challengeIsFresh($request)) {
            $this->twoFactor->clearChallenge($request);

            return redirect()->route('login');
        }

        return view('auth.two-factor-challenge');
    }

    /** Verify the challenge code, then complete the login that the first factor started. */
    public function verifyChallenge(Request $request): RedirectResponse
    {
        $pendingId = $request->session()->get('two_factor.pending_user_id');
        $user = $pendingId ? User::find($pendingId) : null;

        if (! $user || ! $this->twoFactor->challengeIsFresh($request) || $user->isSuspended() || $user->isDeactivated()) {
            $this->twoFactor->clearChallenge($request);

            return redirect()->route('login')->with('error', 'Your sign-in timed out. Please sign in again.');
        }

        $data = $request->validate(['code' => ['required', 'string', 'max:32']]);

        if (! $this->twoFactor->verifyForUser($user, $data['code'])) {
            $failures = (int) $request->session()->get('two_factor.failures', 0) + 1;
            AuditLogService::log(
                action: 'two_factor_challenge_failed',
                targetEntity: 'users',
                targetId: (string) $user->id,
                details: "Invalid or reused two-factor code during sign-in (attempt {$failures}).",
                actor: null,
            );

            if ($failures >= TwoFactorService::MAX_CHALLENGE_FAILURES) {
                $this->twoFactor->clearChallenge($request);

                return redirect()->route('login')->with('error', 'Too many incorrect codes. Please sign in again.');
            }
            $request->session()->put('two_factor.failures', $failures);

            return back()->withErrors(['code' => 'That code is not valid. Check your authenticator app and try again.']);
        }

        $remember = (bool) $request->session()->get('two_factor.remember', false);
        $redirectRoute = (string) $request->session()->get('two_factor.redirect_route', 'attendee.dashboard');
        $pendingLink = $request->session()->get('two_factor.pending_link');
        $this->twoFactor->clearChallenge($request);

        auth()->login($user, $remember);
        $request->session()->regenerate();

        // A social identity found during this sign-in attaches only now that both factors passed.
        if (is_array($pendingLink)) {
            SocialAuthService::applyLink($user, $pendingLink);
        }

        AuditLogService::log(
            action: 'two_factor_challenge_passed',
            targetEntity: 'users',
            targetId: (string) $user->id,
            details: 'Two-factor code accepted; sign-in completed.',
            actor: $user,
        );

        // Same rule as AuthController::login - an intended URL is only honored when this
        // account's roles allow it (e.g. an attendee must not be bounced into /admin).
        $intendedUrl = $request->session()->get('url.intended');
        $defaultRoute = route($redirectRoute);
        if ($intendedUrl) {
            $authorized = ! (str_contains($intendedUrl, '/host/') && ! $user->hasRole(AccountType::EVENT_HOST) && ! $user->hasRole(AccountType::SYSTEM_ADMIN))
                && ! (str_contains($intendedUrl, '/admin/') && ! $user->hasRole(AccountType::ADMINISTRATOR) && ! $user->hasRole(AccountType::SYSTEM_ADMIN))
                && ! (str_contains($intendedUrl, '/system-admin/') && ! $user->hasRole(AccountType::SYSTEM_ADMIN));
            if (! $authorized) {
                $request->session()->forget('url.intended');

                return redirect()->to($defaultRoute);
            }
        }

        return redirect()->intended($defaultRoute);
    }
}
