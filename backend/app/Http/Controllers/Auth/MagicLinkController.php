<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\AuthenticationService;
use App\Services\SocialAuthService;
use App\Services\TwoFactorService;
use App\Support\AuthEmails;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class MagicLinkController extends Controller
{
    /**
     * Email a single-use sign-in link. Always answers generically so the
     * endpoint cannot be used to enumerate accounts.
     */
    public function send(Request $request): RedirectResponse
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:190']]);
        $email = strtolower(trim((string) $data['email']));

        $token = AuthenticationService::createMagicLoginToken($email);
        if ($token !== null) {
            AuthEmails::sendMagicLoginLink($email, $token);
        }

        return redirect()->route('login')->with('status', 'If an account exists for that email, a sign-in link is on its way. It expires in 15 minutes.');
    }

    /**
     * Consume the emailed token and sign the account in.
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

        // Same second-factor gate as password sign-in.
        if (app(TwoFactorService::class)->isEnrolled($user)) {
            $request->session()->put('two_factor.pending_user_id', $user->id);
            $request->session()->put('two_factor.remember', false);
            $request->session()->put('two_factor.redirect_route', SocialAuthService::completeLogin($user, 'email link'));

            return redirect()->route('two-factor.challenge');
        }

        auth()->login($user);
        $request->session()->regenerate();

        return redirect()->intended(route(SocialAuthService::completeLogin($user, 'email link')));
    }
}
