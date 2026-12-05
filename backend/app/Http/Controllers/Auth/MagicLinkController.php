<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\AuthenticationService;
use App\Services\SocialAuthService;
use App\Services\TwoFactorService;
use App\Support\AuthEmails;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

class MagicLinkController extends Controller
{
    /** Sign-in links one email address can receive per window, whoever asks. */
    private const LINKS_PER_EMAIL = 3;

    private const EMAIL_WINDOW_SECONDS = 900;

    /**
     * Email a single-use sign-in link. Always answers generically so the
     * endpoint cannot be used to enumerate accounts, and caps links per address
     * so nobody can flood an inbox from many IPs.
     */
    public function send(Request $request): RedirectResponse
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:190']]);
        $email = strtolower(trim((string) $data['email']));
        $limiterKey = 'magic-link:'.hash('sha256', $email);

        if (! RateLimiter::tooManyAttempts($limiterKey, self::LINKS_PER_EMAIL)) {
            RateLimiter::hit($limiterKey, self::EMAIL_WINDOW_SECONDS);
            $token = AuthenticationService::createMagicLoginToken($email);
            if ($token !== null) {
                AuthEmails::sendMagicLoginLink($email, $token);
            }
        }

        return redirect()->route('login')->with('status', 'If an account exists for that email, a sign-in link is on its way. It expires in 15 minutes.');
    }

    /**
     * The emailed link only shows a confirm button. Mail scanners and link
     * previews follow GET links automatically; consuming on GET would let them
     * burn (or use) the link before the person clicks.
     */
    public function confirm(Request $request): View|RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:190'],
            'token' => ['required', 'string', 'size:64'],
        ]);

        return view('auth.magic-link-confirm', ['email' => $data['email'], 'token' => $data['token']]);
    }

    /**
     * Consume the token and sign the account in.
     */
    public function verify(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:190'],
            'token' => ['required', 'string', 'size:64'],
        ]);

        $user = AuthenticationService::consumeMagicLoginToken((string) $data['email'], (string) $data['token']);
        if ($user === null) {
            return redirect()->route('login')->with('error', 'That sign-in link is invalid or has expired. Request a new one.');
        }

        // Opening the link proves the inbox belongs to the account holder.
        if ($user->email_verified_at === null) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        // Same second-factor gate as password sign-in.
        $twoFactor = app(TwoFactorService::class);
        if ($twoFactor->isEnrolled($user)) {
            $twoFactor->beginChallenge($request, $user, false, SocialAuthService::dashboardRouteFor($user));

            return redirect()->route('two-factor.challenge');
        }

        auth()->login($user);
        $request->session()->regenerate();

        return redirect()->intended(route(SocialAuthService::completeLogin($user, 'email link')));
    }
}
